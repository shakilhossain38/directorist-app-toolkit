<?php

namespace DirectoristAppToolkit\Helper;

defined( 'ABSPATH' ) || exit;

class In_App_Purchase {
    const APPLE_ACCOUNT_META = '_directorist_app_iap_apple_account_token';

    public static function get_account_token( $user_id ) {
        $token = get_user_meta( $user_id, self::APPLE_ACCOUNT_META, true );

        if ( ! is_string( $token ) || ! preg_match( '/^[a-f0-9-]{36}$/i', $token ) ) {
            $token = wp_generate_uuid4();
            update_user_meta( $user_id, self::APPLE_ACCOUNT_META, $token );
        }

        return strtolower( $token );
    }

    public static function decimal_to_nanos( $amount ) {
        $amount = trim( (string) $amount );

        if ( ! preg_match( '/^(\d+)(?:\.(\d{1,9}))?$/', $amount, $matches ) ) {
            return new \WP_Error( 'directorist_app_iap_invalid_amount', __( 'The configured plan price is invalid.', 'directorist-app-toolkit' ) );
        }

        $fraction = isset( $matches[2] ) ? str_pad( $matches[2], 9, '0' ) : '000000000';

        return ( (int) $matches[1] * 1000000000 ) + (int) $fraction;
    }

    public static function amounts_match( $expected, $actual ) {
        $expected_nanos = self::decimal_to_nanos( $expected );

        return ! is_wp_error( $expected_nanos ) && (int) $expected_nanos === (int) $actual;
    }

    public static function transaction_key( $transaction_id ) {
        return 'directorist_app_iap_tx_' . hash( 'sha256', 'apple|' . $transaction_id );
    }

    public static function get_transaction( $transaction_id ) {
        global $wpdb;

        // The purchase lock protects the database row, so read it without an option cache.
        $key   = self::transaction_key( $transaction_id );
        $value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $key ) );
        if ( $wpdb->last_error ) {
            throw new \RuntimeException( __( 'The purchase record could not be read.', 'directorist-app-toolkit' ), 503 );
        }

        return null === $value ? null : maybe_unserialize( $value );
    }

    public static function claim_transaction( $transaction_id, array $record ) {
        global $wpdb;

        return 1 === $wpdb->insert(
            $wpdb->options,
            [
                'option_name'  => self::transaction_key( $transaction_id ),
                'option_value' => maybe_serialize( $record ),
                'autoload'     => 'no',
            ]
        );
    }

    public static function update_transaction( $transaction_id, array $record ) {
        global $wpdb;

        return 1 === $wpdb->update(
            $wpdb->options,
            [ 'option_value' => maybe_serialize( $record ) ],
            [ 'option_name' => self::transaction_key( $transaction_id ) ]
        );
    }

    public static function lock_transaction( $transaction_id ) {
        global $wpdb;

        $lock = self::transaction_lock_name( $transaction_id );
        return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', $lock ) );
    }

    public static function unlock_transaction( $transaction_id ) {
        global $wpdb;

        $lock = self::transaction_lock_name( $transaction_id );
        $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
    }

    private static function transaction_lock_name( $transaction_id ) {
        global $wpdb;

        return 'directorist_iap_' . md5( DB_NAME . ':' . $wpdb->prefix . ':' . $transaction_id );
    }
}
