<?php

namespace DirectoristAppToolkit\Controller\Rest_API\Version_1\In_App_Purchase;

use DirectoristPricingPlan\App\Services\ListingPlanAssignmentService;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

class Plan_Compatibility {
    public function __construct() {
        add_filter( 'directorist_rest_user_order_response_data', [ $this, 'prepare_user_orders' ], 10, 2 );
        add_filter( 'directorist_rest_response', [ $this, 'assign_selected_plan' ], 10, 3 );
    }

    public function prepare_user_orders( array $response, WP_REST_Request $request ): array {
        if ( 'GET' !== $request->get_method() || ! preg_match( '#^/directorist/v[12]/orders$#D', $request->get_route() )
            || 'directorist' !== ( $response['order_type'] ?? '' ) || ! is_array( $response['data'] ?? null ) ) {
            return $response;
        }

        $status = $request->get_param( 'status' );
        $status = is_string( $status ) ? sanitize_key( $status ) : '';
        $orders = [];

        foreach ( $response['data'] as $item ) {
            if ( ! is_array( $item ) && ! is_object( $item ) ) {
                continue;
            }

            $order        = (object) $item;
            $order_status = strtolower( trim( (string) ( $order->status ?? '' ) ) );
            if ( '' !== $status && $status !== $order_status ) {
                continue;
            }

            if ( 'pricing_plan' === ( $order->ref_type ?? '' ) && ! empty( $order->ref ) && function_exists( 'directorist_get_pricing_plan_by_id' ) ) {
                $plan = directorist_get_pricing_plan_by_id( (int) $order->ref );
                if ( $plan ) {
                    $this->add_remaining_quota( $order, $plan, $order_status );
                }
            }

            $orders[] = is_array( $item ) ? (array) $order : $order;
        }

        $response['data'] = $orders;
        return $response;
    }

    private function add_remaining_quota( object $order, object $plan, string $order_status ): void {
        if ( 'pay_per_listing' === ( $plan->type ?? '' ) ) {
            // A paid order covers one listing until the provider assigns it.
            $available = 'paid' === $order_status && empty( $order->listing_id );
            $featured  = ! empty( $order->is_featured_listing ) || ! empty( $plan->is_featured );

            $order->remaining_listings          = (int) $available;
            $order->remaining_featured_listings = (int) ( $available && $featured );
            return;
        }

        $order->remaining_listings = (int) apply_filters(
            'directorist_rest_legacy_order_remaining_listings',
            $order->remaining_listings ?? 0,
            $order
        );
        $order->remaining_featured_listings = (int) apply_filters(
            'directorist_rest_legacy_order_remaining_featured_listings',
            $order->remaining_featured_listings ?? 0,
            $order
        );
    }

    public function assign_selected_plan( $response, $context, WP_REST_Request $request ) {
        if ( 'create_listing_item' !== $context || '/directorist/v2/listings' !== $request->get_route()
            || ! ( $response instanceof WP_REST_Response ) || 201 !== $response->get_status()
            || ! function_exists( 'directorist_pricing_plans_singleton' )
            || ! function_exists( 'directorist_get_listing_package' ) || ! class_exists( ListingPlanAssignmentService::class ) ) {
            return $response;
        }

        $data       = $response->get_data();
        $listing_id = absint( $data['id'] ?? 0 );
        $plan_id    = absint( $request->get_param( 'plan' ) );
        $user_id    = get_current_user_id();

        if ( ! $listing_id || ! $plan_id || ! $user_id || ! empty( $response->get_links()['redirect'] ) ) {
            return $response;
        }

        $package = directorist_get_listing_package( $listing_id );
        if ( $package && $plan_id === (int) $package->plan_id ) {
            return $response;
        }

        try {
            $service = directorist_pricing_plans_singleton( ListingPlanAssignmentService::class );
            $result  = $service->assign( $listing_id, $plan_id, $user_id );

            if ( ! empty( $result['requires_payment'] ) ) {
                $data['need_payment'] = true;
                if ( ! empty( $result['redirect_url'] ) ) {
                    $data['redirect_url'] = $result['redirect_url'];
                }
            }
        } catch ( \Exception $exception ) {
            $data['plan_assignment_error'] = __( 'The listing was saved, but the selected plan could not be assigned.', 'directorist-app-toolkit' );
        }

        $response->set_data( $data );
        return $response;
    }
}
