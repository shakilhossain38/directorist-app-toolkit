<?php

namespace DirectoristAppToolkit\Controller\Notification\Helper;

use DirectoristAppToolkit\Controller\Rest_API\Version_1\Users\Device_Tokens;
use Firebase\JWT\JWT;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Sends user-targeted pushes through Firebase Cloud Messaging HTTP v1.
 */
class Fcm_Sender {
	/**
	 * Send a push to every registered device for a WordPress user.
	 *
	 * @param int    $user_id User to notify.
	 * @param string $title   Notification title.
	 * @param string $body    Notification body.
	 * @param array  $data    Custom string data for app navigation.
	 * @param string $excluded_device Optional installation to skip.
	 * @return array|WP_Error
	 */
	public function send_to_user( $user_id, $title, $body, $data = [], $excluded_device = '' ) {
		global $wpdb;

		$user_id = absint( $user_id );
		if ( ! $user_id ) {
			$this->log_delivery( 'error', 'Invalid recipient.' );
			return new WP_Error( 'directorist_fcm_invalid_user', __( 'A recipient is required.', 'directorist-app-toolkit' ) );
		}

		if ( ! $this->push_is_enabled( $user_id, $data ) ) {
			return [ 'sent' => 0, 'failed' => 0 ];
		}

		$table = Device_Tokens::table_name();
		if ( $excluded_device ) {
			$query = $wpdb->prepare( "SELECT id, token FROM {$table} WHERE user_id = %d AND device_id <> %s", $user_id, $excluded_device );
		} else {
			$query = $wpdb->prepare( "SELECT id, token FROM {$table} WHERE user_id = %d", $user_id );
		}
		$devices = $wpdb->get_results( $query );

		if ( empty( $devices ) ) {
			$this->log_delivery( 'warning', 'No registered devices.', [ 'user_id' => $user_id ] );
			return [ 'sent' => 0, 'failed' => 0 ];
		}

		$credentials = $this->get_credentials();
		if ( is_wp_error( $credentials ) ) {
			$this->log_delivery( 'error', 'Firebase credentials unavailable.', [ 'user_id' => $user_id, 'error' => $credentials->get_error_code() ] );
			return $credentials;
		}

		$access_token = $this->get_access_token( $credentials );
		if ( is_wp_error( $access_token ) ) {
			$this->log_delivery( 'error', 'OAuth access token request failed.', [ 'user_id' => $user_id, 'error' => $access_token->get_error_code() ] );
			return $access_token;
		}

		$sent   = 0;
		$failed = 0;
		$payload_data = [];
		foreach ( $data as $key => $value ) {
			if ( is_scalar( $value ) || null === $value ) {
				$payload_data[ sanitize_key( $key ) ] = (string) $value;
			}
		}

		$url = sprintf(
			'https://fcm.googleapis.com/v1/projects/%s/messages:send',
			rawurlencode( $credentials['project_id'] )
		);

		foreach ( $devices as $device ) {
			$token = $this->decrypt_token( $device->token );
			if ( is_wp_error( $token ) ) {
				++$failed;
				$this->log_delivery( 'error', 'Device token could not be decrypted.', [ 'user_id' => $user_id, 'device_id' => absint( $device->id ), 'error' => $token->get_error_code() ] );
				continue;
			}

			$response = wp_remote_post(
				$url,
				[
					'timeout' => 15,
					'headers' => [
						'Authorization' => 'Bearer ' . $access_token,
						'Content-Type'  => 'application/json; charset=utf-8',
					],
					'body'    => wp_json_encode(
						[
							'message' => [
								'token'        => $token,
								'notification' => [
									'title' => sanitize_text_field( $title ),
									'body'  => sanitize_text_field( $body ),
								],
								'data'         => $payload_data,
								'android'      => [ 'priority' => 'high' ],
								'apns'         => [
									'headers' => [ 'apns-priority' => '10' ],
									'payload' => [ 'aps' => [ 'sound' => 'default' ] ],
								],
							],
						]
					),
				]
			);

			if ( is_wp_error( $response ) ) {
				++$failed;
				$this->log_delivery( 'error', 'FCM request failed.', [ 'user_id' => $user_id, 'device_id' => absint( $device->id ), 'error' => $response->get_error_code() ] );
				continue;
			}

			$status = wp_remote_retrieve_response_code( $response );
			if ( $status >= 200 && $status < 300 ) {
				++$sent;
				continue;
			}

			++$failed;
			$response_body = json_decode( wp_remote_retrieve_body( $response ), true );
			$error_status  = isset( $response_body['error']['status'] ) ? $response_body['error']['status'] : '';
			$this->log_delivery( 'error', 'FCM rejected the message.', [ 'user_id' => $user_id, 'device_id' => absint( $device->id ), 'http_status' => absint( $status ), 'error' => sanitize_key( $error_status ) ] );
			if ( 'UNREGISTERED' === $error_status ) {
				$wpdb->delete(
					Device_Tokens::table_name(),
					[ 'id' => absint( $device->id ), 'user_id' => $user_id ],
					[ '%d', '%d' ]
				);
			}
		}

		$this->log_delivery( $failed ? 'warning' : 'info', 'FCM delivery request completed.', [ 'user_id' => $user_id, 'devices' => count( $devices ), 'accepted' => $sent, 'failed' => $failed ] );
		return [ 'sent' => $sent, 'failed' => $failed ];
	}

	private function push_is_enabled( $user_id, $data ) {
		$type   = $data['type'] ?? '';
		$action = $data['action'] ?? '';

		if ( 'navigateToPaymentNotification' === $action ) {
			$key = 'enable_order_notification';
		} elseif ( 'navigateToMessageScreen' === $action && 'listing_reported' !== $type ) {
			$key = 'enable_message_notification';
		} elseif ( is_string( $type ) && 0 === strpos( $type, 'listing_' ) ) {
			$key = 'enable_listing_notification';
		} else {
			return true;
		}

		$value = get_user_meta( $user_id, $key, true );
		return ! in_array( $value, [ '0', 0, false, 'false', 'off', 'no' ], true );
	}

	/**
	 * Write redacted delivery diagnostics to the PHP error log.
	 *
	 * Never include service account data, device tokens, message contents, or
	 * notification payloads in delivery logs.
	 *
	 * @param string $level   Log level.
	 * @param string $message Short diagnostic message.
	 * @param array  $context Safe diagnostic metadata.
	 * @return void
	 */
	private function log_delivery( $level, $message, $context = [] ) {
		$context = array_intersect_key(
			$context,
			array_flip( [ 'user_id', 'device_id', 'devices', 'accepted', 'failed', 'http_status', 'error' ] )
		);
		error_log(
			sprintf(
				'[Directorist App Toolkit FCM] %s: %s %s',
				sanitize_key( $level ),
				sanitize_text_field( $message ),
				wp_json_encode( $context )
			)
		);
	}

	/**
	 * Read and validate the configured Firebase service account.
	 *
	 * @return array|WP_Error
	 */
	private function get_credentials() {
		$raw = directorist_app_toolkit_get_setting( 'app_firebase_service_account_json', '' );
		$credentials = json_decode( (string) $raw, true );

		if ( ! is_array( $credentials )
			|| empty( $credentials['client_email'] )
			|| empty( $credentials['private_key'] )
			|| empty( $credentials['project_id'] ) ) {
			return new WP_Error(
				'directorist_fcm_credentials_missing',
				__( 'Configure a valid Firebase service account JSON in App Settings.', 'directorist-app-toolkit' )
			);
		}

		return $credentials;
	}

	/**
	 * Exchange a signed service-account assertion for a short-lived OAuth token.
	 *
	 * @param array $credentials Firebase service account fields.
	 * @return string|WP_Error
	 */
	private function get_access_token( $credentials ) {
		$cache_key = 'directorist_fcm_oauth_' . substr(
			hash( 'sha256', $credentials['client_email'] . $credentials['project_id'] ),
			0,
			32
		);
		$cached = get_transient( $cache_key );
		if ( is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$token_uri = ! empty( $credentials['token_uri'] ) ? $credentials['token_uri'] : 'https://oauth2.googleapis.com/token';
		$token_uri_parts = wp_parse_url( $token_uri );
		if ( 'https' !== wp_parse_url( $token_uri, PHP_URL_SCHEME )
			|| empty( $token_uri_parts['host'] )
			|| 'oauth2.googleapis.com' !== strtolower( $token_uri_parts['host'] )
			|| '/token' !== ( isset( $token_uri_parts['path'] ) ? $token_uri_parts['path'] : '' ) ) {
			return new WP_Error( 'directorist_fcm_invalid_token_uri', __( 'Firebase token URL must be the Google OAuth token endpoint.', 'directorist-app-toolkit' ) );
		}

		$now = time();
		try {
			$assertion = JWT::encode(
				[
					'iss'   => $credentials['client_email'],
					'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
					'aud'   => $token_uri,
					'iat'   => $now,
					'exp'   => $now + 3600,
				],
				$credentials['private_key'],
				'RS256'
			);
		} catch ( \Throwable $exception ) {
			return new WP_Error( 'directorist_fcm_assertion_failed', __( 'Could not create Firebase OAuth credentials.', 'directorist-app-toolkit' ) );
		}

		$response = wp_remote_post(
			$token_uri,
			[
				'timeout' => 15,
				'headers' => [ 'Content-Type' => 'application/x-www-form-urlencoded' ],
				'body'    => [
					'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
					'assertion'  => $assertion,
				],
			]
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'directorist_fcm_oauth_request_failed', __( 'Could not reach Google OAuth.', 'directorist-app-toolkit' ) );
		}

		$response_body = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( wp_remote_retrieve_response_code( $response ) < 200
			|| wp_remote_retrieve_response_code( $response ) >= 300
			|| empty( $response_body['access_token'] ) ) {
			$this->log_delivery(
				'error',
				'Google OAuth rejected the service account.',
				[
					'http_status' => absint( wp_remote_retrieve_response_code( $response ) ),
					'error'       => isset( $response_body['error'] ) ? sanitize_key( $response_body['error'] ) : 'oauth_rejected',
				]
			);
			return new WP_Error( 'directorist_fcm_oauth_rejected', __( 'Google rejected the Firebase service account credentials.', 'directorist-app-toolkit' ) );
		}

		$expires_in = ! empty( $response_body['expires_in'] ) ? absint( $response_body['expires_in'] ) : 3600;
		set_transient( $cache_key, $response_body['access_token'], max( 60, min( $expires_in - 60, 3300 ) ) );

		return $response_body['access_token'];
	}

	/**
	 * Decrypt a token stored by the device registration endpoint.
	 *
	 * @param string $stored_token Encrypted database value.
	 * @return string|WP_Error
	 */
	private function decrypt_token( $stored_token ) {
		$payload = base64_decode( $stored_token, true );
		if ( false === $payload || strlen( $payload ) <= 28 || ! function_exists( 'openssl_decrypt' ) ) {
			return new WP_Error( 'directorist_fcm_token_unreadable', __( 'A registered device token could not be read.', 'directorist-app-toolkit' ) );
		}

		$nonce = substr( $payload, 0, 12 );
		$tag   = substr( $payload, 12, 16 );
		$data  = substr( $payload, 28 );
		$key   = hash( 'sha256', wp_salt( 'auth' ), true );
		$token = openssl_decrypt( $data, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag );

		if ( false === $token || '' === $token ) {
			return new WP_Error( 'directorist_fcm_token_decryption_failed', __( 'A registered device token could not be decrypted.', 'directorist-app-toolkit' ) );
		}

		return $token;
	}
}
