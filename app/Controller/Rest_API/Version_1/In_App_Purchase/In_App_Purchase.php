<?php

namespace DirectoristAppToolkit\Controller\Rest_API\Version_1\In_App_Purchase;

use DirectoristAppToolkit\Controller\Rest_API\Version_1\Helper\Rest_Base;
use DirectoristAppToolkit\Helper\Apple_Purchase_Verifier;
use DirectoristAppToolkit\Helper\App_Settings;
use DirectoristAppToolkit\Helper\In_App_Purchase as IAP_Helper;
use WP_Error;
use WP_REST_Request;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

class In_App_Purchase extends Rest_Base {
    protected $rest_base = 'in-app-purchases/plans';

    public function register_routes() {
        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/(?P<id>[\d]+)/eligibility',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [ $this, 'check_eligibility' ],
                'permission_callback' => [ $this, 'permissions_check' ],
                'args'                => $this->get_common_args(),
            ]
        );

        register_rest_route(
            $this->namespace,
            '/' . $this->rest_base . '/(?P<id>[\d]+)/purchase',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [ $this, 'purchase' ],
                'permission_callback' => [ $this, 'permissions_check' ],
                'args'                => $this->get_common_args(),
            ]
        );
    }

    public function permissions_check() {
        if ( is_user_logged_in() ) {
            return true;
        }

        return new WP_Error(
            'directorist_app_iap_authentication_required',
            __( 'Authentication is required to purchase a pricing plan.', 'directorist-app-toolkit' ),
            [ 'status' => rest_authorization_required_code() ]
        );
    }

    public function check_eligibility( WP_REST_Request $request ) {
        $context = $this->get_plan_context( $request );

        if ( is_wp_error( $context ) ) {
            return $context;
        }

        return rest_ensure_response(
            [
                'can_purchase'  => true,
                'plan_id'       => (int) $request['id'],
                'platform'      => 'apple',
                'order_type'    => $context['order_type'],
                'product_id'    => $context['product_id'],
                'price'         => (string) $context['expected_amount'],
                'currency'      => strtoupper( (string) $context['currency'] ),
                'account_token' => IAP_Helper::get_account_token( get_current_user_id() ),
            ]
        );
    }

    public function purchase( WP_REST_Request $request ) {
        $payment = $request->get_param( 'payment' );
        if ( ! is_array( $payment ) ) {
            return new WP_Error( 'directorist_app_iap_payment_required', __( 'A payment verification object is required.', 'directorist-app-toolkit' ), [ 'status' => 400 ] );
        }

        try {
            $verification = ( new Apple_Purchase_Verifier() )->verify( $payment, get_current_user_id() );
        } catch ( \Throwable $exception ) {
            return $this->exception_to_error( $exception );
        }

        if ( is_wp_error( $verification ) ) {
            return $verification;
        }

        $transaction_id = $verification['transaction_id'];
        if ( ! IAP_Helper::lock_transaction( $transaction_id ) ) {
            return new WP_Error( 'directorist_app_iap_transaction_busy', __( 'The purchase is being processed. Please try again.', 'directorist-app-toolkit' ), [ 'status' => 503 ] );
        }

        try {
            return $this->process_transaction( $request, $verification );
        } catch ( \Throwable $exception ) {
            return $this->exception_to_error( $exception, 500 );
        } finally {
            IAP_Helper::unlock_transaction( $transaction_id );
        }
    }

    private function process_transaction( WP_REST_Request $request, array $verification ) {
        $transaction_id = $verification['transaction_id'];
        $claim          = IAP_Helper::get_transaction( $transaction_id );
        $checkout       = [
            'listing_id'        => (int) $request->get_param( 'listing_id' ),
            'is_featured'       => (bool) $request->get_param( 'is_featured' ),
            'plan_reassignment' => '1' === (string) $request->get_param( 'plan_reassignment' ),
            'listing_renewal'   => '1' === (string) $request->get_param( 'listing_renewal' ),
        ];

        if ( null !== $claim ) {
            if ( ! is_array( $claim )
                || get_current_user_id() !== (int) ( $claim['user_id'] ?? 0 )
                || (int) $request['id'] !== (int) ( $claim['plan_id'] ?? 0 )
                || ( isset( $claim['checkout'] ) && $checkout !== $claim['checkout'] )
                || ( isset( $claim['context'] ) && ! hash_equals( (string) $claim['context']['product_id'], $verification['product_id'] ) )
                || ( isset( $claim['environment'] ) && $claim['environment'] !== $verification['environment'] )
            ) {
                return $this->transaction_already_used();
            }

            if ( isset( $claim['completed'] ) ) {
                return $this->purchase_response( $claim['order_type'], $claim['completed'] );
            }

            $existing = $this->find_directorist_payment( $claim, $transaction_id );
            if ( is_wp_error( $existing ) ) {
                return $existing;
            }
            if ( $existing ) {
                return $this->purchase_response( $claim['order_type'], $existing );
            }
        }

        // A saved checkout has already passed plan and listing validation.
        $context = $claim['context'] ?? $this->get_plan_context( $request );
        if ( is_wp_error( $context ) ) {
            return $context;
        }

        if ( ! hash_equals( (string) $context['product_id'], $verification['product_id'] ) ) {
            return new WP_Error( 'directorist_app_iap_apple_verification_failed', __( 'The Apple transaction product does not match this plan.', 'directorist-app-toolkit' ), [ 'status' => 422 ] );
        }

        $verification['amount']     = $verification['amount'] ?? (string) $context['expected_amount'];
        $verification['currency']   = $verification['currency'] ?? strtoupper( (string) $context['currency'] );
        $context['expected_amount'] = $verification['amount'];
        $context['currency']        = $verification['currency'];

        if ( null === $claim ) {
            $claim = $this->create_transaction_order( $request, $context, $checkout, $verification );
            if ( is_wp_error( $claim ) ) {
                return $claim;
            }
        }

        $pending = $claim['pending'] ?? [
            'order_type' => $claim['order_type'],
            'order_id'   => (int) $claim['order_id'],
        ];

        $completed = apply_filters( 'directorist_app_toolkit_iap_complete_order', null, $pending, $verification, $context, $request );
        if ( is_wp_error( $completed ) ) {
            return $completed;
        }
        if ( ! $completed ) {
            return new WP_Error( 'directorist_app_iap_order_not_completed', __( 'The purchase order could not be completed. Please try again.', 'directorist-app-toolkit' ), [ 'status' => 503 ] );
        }

        if ( 'directorist' === $claim['order_type'] && function_exists( 'directorist_order_repository' ) ) {
            $order = $this->find_directorist_payment( $claim, $transaction_id );
            if ( is_wp_error( $order ) ) {
                return $order;
            }
            if ( ! $order ) {
                return new WP_Error( 'directorist_app_iap_order_not_completed', __( 'The purchase order could not be completed. Please try again.', 'directorist-app-toolkit' ), [ 'status' => 503 ] );
            }
            $completed = $order;
        } else {
            $claim['completed'] = $completed;
            if ( ! IAP_Helper::update_transaction( $transaction_id, $claim ) ) {
                throw new \RuntimeException( __( 'The completed purchase could not be saved.', 'directorist-app-toolkit' ), 503 );
            }
        }

        return $this->purchase_response( $claim['order_type'], $completed );
    }

    private function create_transaction_order( WP_REST_Request $request, array $context, array $checkout, array $verification ) {
        $order_error = null;
        $create = function () use ( $request, $context, $checkout, $verification, &$order_error ) {
            $pending = apply_filters( 'directorist_app_toolkit_iap_create_pending_order', null, $context, $request );
            if ( is_wp_error( $pending ) ) {
                $order_error = $pending;
                throw new \RuntimeException( 'The provider did not create an order.' );
            }
            if ( ! is_array( $pending ) || empty( $pending['order_id'] ) ) {
                throw new \RuntimeException( __( 'The pricing-plan provider could not create a pending order.', 'directorist-app-toolkit' ), 500 );
            }

            $claim = [
                'user_id'        => get_current_user_id(),
                'plan_id'        => (int) $request['id'],
                'order_type'     => $context['order_type'],
                'order_id'       => (int) $pending['order_id'],
                'transaction_id' => $verification['transaction_id'],
                'environment'    => $verification['environment'],
                'created_at'     => current_time( 'mysql', true ),
                'checkout'       => $checkout,
                'context'        => $context,
                'pending'        => $pending,
            ];

            if ( ! IAP_Helper::claim_transaction( $claim['transaction_id'], $claim ) ) {
                throw new \RuntimeException( __( 'The purchase record could not be saved.', 'directorist-app-toolkit' ), 503 );
            }

            return $claim;
        };

        try {
            if ( 'directorist' === $context['order_type'] && class_exists( '\Directorist\Order\Mutation' ) ) {
                return \Directorist\Order\Mutation::run( $create );
            }

            return $create();
        } catch ( \Throwable $exception ) {
            return $order_error ?? $this->exception_to_error( $exception, 500 );
        }
    }

    private function find_directorist_payment( array $claim, $transaction_id ) {
        if ( 'directorist' !== $claim['order_type'] || ! function_exists( 'directorist_order_repository' ) ) {
            return null;
        }

        $repository = directorist_order_repository();
        $order      = $repository->single( (int) $claim['order_id'] );
        if ( ! $order || (int) $order->user_id !== (int) $claim['user_id'] || (int) $order->ref !== (int) $claim['plan_id'] ) {
            return $this->transaction_already_used();
        }

        foreach ( $order->payments as $payment ) {
            if ( 'apple_in_app_purchase' !== $payment->method || $transaction_id !== (string) $payment->transaction_id ) {
                continue;
            }
            if ( 'paid' === $payment->status && 'paid' === $order->status ) {
                return $order;
            }

            // Preserve the recorded payment and avoid charging the order twice.
            return new WP_Error( 'directorist_app_iap_order_requires_review', __( 'A payment was recorded for this order. Please contact support to check its status.', 'directorist-app-toolkit' ), [ 'status' => 409 ] );
        }

        if ( 'pending' !== $order->status && ! ( 'failed' === $order->status && ! isset( $claim['context'] ) ) ) {
            return $this->transaction_already_used();
        }

        return null;
    }

    private function transaction_already_used() {
        return new WP_Error( 'directorist_app_iap_transaction_already_used', __( 'This store transaction has already been used.', 'directorist-app-toolkit' ), [ 'status' => 409 ] );
    }

    private function purchase_response( $order_type, $order ) {
        return rest_ensure_response(
            [
                'order_type' => $order_type,
                'data'       => $order,
            ]
        );
    }

    private function get_plan_context( WP_REST_Request $request ) {
        try {
            $context = apply_filters(
                'directorist_app_toolkit_iap_plan_context',
                null,
                (int) $request['id'],
                $request
            );
        } catch ( \Throwable $exception ) {
            return $this->exception_to_error( $exception );
        }

        if ( is_wp_error( $context ) ) {
            return $context;
        }

        $required = [ 'order_type', 'product_id', 'expected_amount', 'currency' ];
        if ( ! is_array( $context ) || array_diff( $required, array_keys( $context ) ) ) {
            return new WP_Error( 'directorist_app_iap_plan_provider_unavailable', __( 'No compatible pricing-plan provider is available for this plan.', 'directorist-app-toolkit' ), [ 'status' => 404 ] );
        }

        if ( '' === trim( (string) $context['product_id'] ) || '' === trim( (string) $context['expected_amount'] ) ) {
            return new WP_Error( 'directorist_app_iap_plan_not_configured', __( 'This plan is not configured for the selected app store.', 'directorist-app-toolkit' ), [ 'status' => 422 ] );
        }

        $amount = IAP_Helper::decimal_to_nanos( $context['expected_amount'] );
        if ( is_wp_error( $amount ) || ! preg_match( '/^[A-Z]{3}$/', strtoupper( (string) $context['currency'] ) ) ) {
            return new WP_Error( 'directorist_app_iap_plan_price_invalid', __( 'This plan has an invalid app-store price or currency configuration.', 'directorist-app-toolkit' ), [ 'status' => 422 ] );
        }

        $configuration = $this->validate_apple_configuration();
        if ( is_wp_error( $configuration ) ) {
            return $configuration;
        }

        return $context;
    }

    private function validate_apple_configuration() {
        if ( '' === trim( (string) App_Settings::get_setting( 'app_iap_apple_bundle_id', '' ) ) ) {
            return new WP_Error( 'directorist_app_iap_apple_not_configured', __( 'Configure the Apple Bundle ID before accepting Apple purchases.', 'directorist-app-toolkit' ), [ 'status' => 503 ] );
        }

        if ( ! function_exists( 'openssl_verify' ) ) {
            return new WP_Error( 'directorist_app_iap_openssl_unavailable', __( 'The PHP OpenSSL extension is required to verify Apple purchases.', 'directorist-app-toolkit' ), [ 'status' => 503 ] );
        }

        return true;
    }

    private function get_common_args() {
        return [
            'id'          => [ 'type' => 'integer', 'minimum' => 1, 'required' => true ],
            'listing_id'  => [ 'type' => 'integer', 'minimum' => 0, 'default' => 0 ],
            'is_featured' => [ 'type' => 'boolean', 'default' => false ],
        ];
    }

    private function exception_to_error( \Throwable $exception, $fallback_status = 400 ) {
        $status = (int) $exception->getCode();
        if ( $status < 400 || $status > 599 ) {
            $status = $fallback_status;
        }

        return new WP_Error( 'directorist_app_iap_request_failed', $exception->getMessage(), [ 'status' => $status ] );
    }
}
