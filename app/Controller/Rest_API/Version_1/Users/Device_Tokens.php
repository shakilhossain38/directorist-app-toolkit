<?php
/**
 * App Device Tokens REST Controller.
 *
 * @package DirectoristAppToolkit\\Controller\\Rest_API\\Version_1
 * @version 2.0.0
 */

namespace DirectoristAppToolkit\Controller\Rest_API\Version_1\Users;

use DirectoristAppToolkit\Controller\Rest_API\Version_1\Helper\Rest_Base;
use \WP_Error;
use \WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Device token controller.
 */
class Device_Tokens extends Rest_Base {
	private const SCHEMA_VERSION = '2';
	private const SCHEMA_OPTION = 'directorist_app_device_tokens_schema';

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'directorist_app_device_tokens';
	}

	public static function maybe_install() {
		if ( self::SCHEMA_VERSION === get_option( self::SCHEMA_OPTION ) ) {
			return;
		}

		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table = self::table_name();
		$charset = $wpdb->get_charset_collate();
		$sql = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL,
			device_id char(32) NOT NULL,
			token text NOT NULL,
			token_hash char(64) NOT NULL,
			platform varchar(16) NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY device_id (device_id),
			UNIQUE KEY token_hash (token_hash),
			KEY user_id (user_id)
		) {$charset};";

		dbDelta( $sql );
		$installed = $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
		);
		if ( $installed === $table ) {
			update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
		}
	}

	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/devices',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'register_device' ],
				'permission_callback' => [ $this, 'check_user' ],
			]
		);

		register_rest_route(
			$this->namespace,
			'/devices/(?P<device_id>[a-fA-F0-9]{32})',
			[
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => [ $this, 'unregister_device' ],
				'permission_callback' => [ $this, 'check_user' ],
			]
		);
	}

	public function check_user() {
		return get_current_user_id() > 0;
	}

	public function register_device( $request ) {
		global $wpdb;

		$device_id = strtolower( (string) $request->get_param( 'device_id' ) );
		$token = trim( (string) $request->get_param( 'token' ) );
		$platform = sanitize_key( $request->get_param( 'platform' ) );

		if ( ! preg_match( '/^[a-f0-9]{32}$/', $device_id )
			|| '' === $token || strlen( $token ) > 4096
			|| ! in_array( $platform, [ 'android', 'ios' ], true ) ) {
			return new WP_Error(
				'directorist_app_invalid_device',
				__( 'Invalid device registration.', 'directorist-app-toolkit' ),
				[ 'status' => 400 ]
			);
		}

		$user_id    = get_current_user_id();
		$token_hash = hash_hmac( 'sha256', $token, wp_salt( 'auth' ) );
		$table      = self::table_name();
		$device     = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT user_id FROM {$table} WHERE device_id = %s LIMIT 1",
				$device_id
			)
		);
		$existing   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT user_id, device_id FROM {$table} WHERE token_hash = %s LIMIT 1",
				$token_hash
			)
		);

		if ( $device && (int) $device->user_id !== $user_id ) {
			return new WP_Error(
				'directorist_app_device_conflict',
				__( 'This device is already registered to another account.', 'directorist-app-toolkit' ),
				[ 'status' => 409 ]
			);
		}

		if ( $existing && ( (int) $existing->user_id !== $user_id || $existing->device_id !== $device_id ) ) {
			return new WP_Error(
				'directorist_app_device_conflict',
				__( 'This device token is already registered.', 'directorist-app-toolkit' ),
				[ 'status' => 409 ]
			);
		}

		$encrypted_token = $this->encrypt_token( $token );

		if ( is_wp_error( $encrypted_token ) ) {
			return $encrypted_token;
		}

		$saved = $wpdb->replace(
			$table,
			[
				'user_id'    => $user_id,
				'device_id'  => $device_id,
				'token'      => $encrypted_token,
				'token_hash' => $token_hash,
				'platform'   => $platform,
				'updated_at' => current_time( 'mysql', true ),
			],
			[ '%d', '%s', '%s', '%s', '%s', '%s' ]
		);

		if ( false === $saved ) {
			return new WP_Error(
				'directorist_app_device_save_failed',
				__( 'Could not save device registration.', 'directorist-app-toolkit' ),
				[ 'status' => 500 ]
			);
		}

		return [ 'registered' => true ];
	}

	/**
	 * Encrypt an FCM token before storing it.
	 *
	 * @param string $token FCM registration token.
	 * @return string|WP_Error
	 */
	private function encrypt_token( $token ) {
		if ( ! function_exists( 'openssl_encrypt' ) ) {
			return new WP_Error(
				'directorist_app_encryption_unavailable',
				__( 'Secure device registration is unavailable.', 'directorist-app-toolkit' ),
				[ 'status' => 500 ]
			);
		}

		$key   = hash( 'sha256', wp_salt( 'auth' ), true );
		$nonce = random_bytes( 12 );
		$tag   = '';
		$data  = openssl_encrypt( $token, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag );

		if ( false === $data ) {
			return new WP_Error(
				'directorist_app_encryption_failed',
				__( 'Could not secure device registration.', 'directorist-app-toolkit' ),
				[ 'status' => 500 ]
			);
		}

		return base64_encode( $nonce . $tag . $data );
	}

	public function unregister_device( $request ) {
		global $wpdb;

		$wpdb->delete(
			self::table_name(),
			[
				'device_id' => strtolower( $request['device_id'] ),
				'user_id'   => get_current_user_id(),
			],
			[ '%s', '%d' ]
		);

		return [ 'registered' => false ];
	}
}
