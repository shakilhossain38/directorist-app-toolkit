<?php

namespace DirectoristAppToolkit\Controller\iFrame_Login;

use Firebase\JWT\Key;
use \Firebase\JWT\JWT;
class LoginController {

	public function __construct() {
		add_action( 'init', array( $this, 'authenticate' ) );
	}

	public function authenticate() {
		if ( isset( $_GET['_dapp_token'] ) ) {
			$token        = sanitize_text_field( $_GET['_dapp_token'] );
			$user         = $this->validate_token( $token );
			$redirect_url = home_url( '/' );

			if ( $user ) {
				$redirect_url = remove_query_arg( '_dapp_token' );

				wp_set_auth_cookie( $user->ID, true );

				$device = isset( $_SERVER['HTTP_X_DIRECTORIST_CHECKOUT_DEVICE'] )
					? wp_unslash( $_SERVER['HTTP_X_DIRECTORIST_CHECKOUT_DEVICE'] )
					: '';
				if ( is_string( $device ) && preg_match( '/^[a-f0-9]{32}$/D', $device ) ) {
					setcookie( 'directorist_app_checkout_device', $device, [
						'expires'  => time() + 20 * MINUTE_IN_SECONDS,
						'path'     => COOKIEPATH ?: '/',
						'secure'   => is_ssl(),
						'httponly' => true,
						'samesite' => 'Lax',
					] );
				}
				wp_safe_redirect( $redirect_url );

				exit;
			} else {
				wp_safe_redirect( $redirect_url );

				exit;
			}
		}
	}

	protected function validate_token( $token ) {
		$secret_key = defined( 'JWT_AUTH_SECRET_KEY' ) ? JWT_AUTH_SECRET_KEY : false;
	
		try {
			$decoded = JWT::decode( $token, new Key( $secret_key, 'HS256' ) );
			$user_id = $decoded->data->user->id;
			$user    = get_user_by( 'ID', $user_id );
	
			if ( $user ) {
				return $user;
			} else {
				return false;
			}
		} catch ( \Exception $e ) {
			return false;
		}
	}
}
