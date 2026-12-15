<?php

namespace DirectoristAppToolkit\Controller\Notification\Order_Notification;

use Directorist\Order\Mutation;
use DirectoristAppToolkit\Controller\Notification\Helper\Fcm_Sender;
use DirectoristAppToolkit\Controller\Notification\Helper\Notifications_Repository;
use DirectoristAppToolkit\Helper\App_Settings;

defined( 'ABSPATH' ) || exit;

class Init {
	private const DEFERRED_PUSH = 'directorist_app_checkout_confirmation_push';

	private $checkout_notification_id = 0;

	private $native_checkout_device = '';

	private $payment_activity_notices = [];

	public function __construct() {
		add_action( 'directorist_order_activity_after_commit', [ $this, 'on_order_activity' ], 10, 4 );
		add_action( 'directorist_checkout_payment_initiated', [ $this, 'on_checkout_payment_initiated' ], 10, 3 );
		add_action( 'after_schedule_package_expiration', [ $this, 'on_expiration_scheduled' ] );
		add_action( 'directorist_package_expiry_warning', [ $this, 'on_expiry_warning' ] );
		add_action( self::DEFERRED_PUSH, [ $this, 'send_deferred_push' ], 10, 3 );
		add_filter( 'rest_request_before_callbacks', [ $this, 'capture_native_checkout_device' ], 10, 3 );
		add_filter( 'rest_post_dispatch', [ $this, 'include_checkout_notification' ], 10, 3 );
		add_action( 'directorist_payment_receipt_before_order_details', [ $this, 'render_checkout_confirmation' ] );
	}

	public function on_checkout_payment_initiated( $order, $checkout_type, $request ) {
		$order_id = $order->get_id();
		$gateway  = (string) $request->get_param( 'payment_gateway' );

		if ( class_exists( Mutation::class ) && Mutation::in_transaction() ) {
			Mutation::defer_until_commit( 'app_order_pending:' . $order_id, function () use ( $order_id, $gateway ) {
				$this->notify_pending_order( $order_id, $gateway );
			} );
			return;
		}

		$this->notify_pending_order( $order_id, $gateway );
	}

	private function notify_pending_order( $order_id, $gateway ) {
		$order = directorist_order_repository()->get_by_id( $order_id );
		if ( ! $order || 'pending' !== $order->status || ! $order->user_id ) {
			return;
		}

		// A retry can initiate another payment for the same order.
		$key = 'directorist_app_order_placed_' . $order_id;
		if ( ! add_option( $key, 1, '', false ) ) {
			return;
		}

		$id = $this->deliver(
			(int) $order->user_id,
			'order_pending_payment',
			__( 'Order placed', 'directorist-app-toolkit' ),
			/* translators: %d: order number. */
			sprintf( __( 'Order #%d is awaiting payment confirmation.', 'directorist-app-toolkit' ), $order_id ),
			[ 'order_id' => (string) $order_id ]
		);

		if ( ! $id ) {
			delete_option( $key );
			return;
		}

		if ( 'bank_transfer' === $gateway || App_Settings::get_setting( 'app_notify_admin_online_orders', false ) ) {
			$this->notify_order_admins(
				$order_id,
				(int) $order->user_id,
				'admin_order_placed',
				__( 'New order placed', 'directorist-app-toolkit' ),
				/* translators: %d: order number. */
				sprintf( __( 'Order #%d was placed and is awaiting payment confirmation.', 'directorist-app-toolkit' ), $order_id )
			);
		}
	}

	public function on_order_activity( $activity_id, $order_id, $activity_type, $data ) {
		if ( ! empty( $data['imported'] ) ) {
			return;
		}

		$order_status_types = [
			'paid'      => 'payment_confirmed',
			'pending'   => 'order_pending_payment',
			'refunded'  => 'order_refunded',
			'failed'    => 'payment_failed',
			'cancelled' => 'order_cancelled',
			'unpaid'    => 'order_unpaid',
			'expired'   => 'order_expired',
		];
		$status             = $data['new_status'] ?? '';

		if ( 'order_status_updated' === $activity_type ) {
			$type = $order_status_types[ $status ] ?? '';
			// Payment and refund activities dispatch before the order transition they cause.
			$already_notified = ( $this->payment_activity_notices[ $order_id ] ?? '' ) === $status;
			unset( $this->payment_activity_notices[ $order_id ] );
			if ( ! $type || $already_notified ) {
				return;
			}
		} elseif ( 'payment_status_updated' === $activity_type && 'failed' === $status ) {
			$type = 'payment_failed';
		} elseif ( in_array( $activity_type, [ 'refund_added', 'refund_updated' ], true ) && 'paid' === $status ) {
			$type = 'refund_issued';
		} else {
			return;
		}

		$order = directorist_order_repository()->get_by_id( $order_id );
		if ( ! $order || ! $order->user_id ) {
			return;
		}

		$messages = [
			'payment_confirmed' => [
				__( 'Payment confirmed', 'directorist-app-toolkit' ),
				/* translators: %d: order number. */
				__( 'Payment for order #%d was confirmed.', 'directorist-app-toolkit' ),
			],
			'payment_failed' => [
				__( 'Payment failed', 'directorist-app-toolkit' ),
				/* translators: %d: order number. */
				__( 'Payment for order #%d failed.', 'directorist-app-toolkit' ),
			],
			'refund_issued' => [
				__( 'Refund issued', 'directorist-app-toolkit' ),
				/* translators: %d: order number. */
				__( 'A refund was issued for order #%d.', 'directorist-app-toolkit' ),
			],
			'order_pending_payment' => [
				__( 'Order pending', 'directorist-app-toolkit' ),
				/* translators: %d: order number. */
				__( 'Order #%d is awaiting payment confirmation.', 'directorist-app-toolkit' ),
			],
			'order_refunded' => [
				__( 'Order marked refunded', 'directorist-app-toolkit' ),
				/* translators: %d: order number. */
				__( 'Order #%d was marked refunded.', 'directorist-app-toolkit' ),
			],
			'order_cancelled' => [
				__( 'Order cancelled', 'directorist-app-toolkit' ),
				/* translators: %d: order number. */
				__( 'Order #%d was cancelled.', 'directorist-app-toolkit' ),
			],
			'order_unpaid' => [
				__( 'Order unpaid', 'directorist-app-toolkit' ),
				/* translators: %d: order number. */
				__( 'Payment is outstanding for order #%d.', 'directorist-app-toolkit' ),
			],
			'order_expired' => [
				__( 'Order expired', 'directorist-app-toolkit' ),
				/* translators: %d: order number. */
				__( 'Order #%d has expired.', 'directorist-app-toolkit' ),
			],
		];
		[ $title, $template ] = $messages[ $type ];
		$device = 'payment_confirmed' === $type ? $this->get_checkout_device( (int) $order->user_id ) : '';

		$notification_id = $this->deliver(
			(int) $order->user_id,
			$type,
			$title,
			sprintf( $template, $order_id ),
			[ 'order_id' => (string) $order_id ],
			$device
		);

		if ( $notification_id && 'order_status_updated' !== $activity_type ) {
			if ( 'refund_issued' === $type && 'refunded' === $order->status ) {
				$this->payment_activity_notices[ $order_id ] = 'refunded';
			} elseif ( 'payment_failed' === $type && 'failed' === $order->status ) {
				$this->payment_activity_notices[ $order_id ] = 'failed';
			}
		}

		if ( 'payment_confirmed' === $type ) {
			$this->notify_admins_of_payment( $order_id, (int) $order->user_id );
		}
	}

	private function notify_admins_of_payment( $order_id, $buyer_id ) {
		$payment = directorist_payment_repository()->get_last_payment( $order_id );
		if ( ! $payment || 'paid' !== $payment->status || (float) $payment->amount <= 0 ) {
			return;
		}

		$this->notify_order_admins(
			$order_id,
			$buyer_id,
			'admin_payment_received',
			__( 'Payment received', 'directorist-app-toolkit' ),
			/* translators: %d: order number. */
			sprintf( __( 'A payment was received for order #%d.', 'directorist-app-toolkit' ), $order_id )
		);
	}

	private function notify_order_admins( $order_id, $buyer_id, $type, $title, $body ) {
		$admins = get_users( [ 'role' => 'administrator', 'exclude' => [ $buyer_id ], 'fields' => 'ID' ] );
		foreach ( $admins as $admin_id ) {
			if ( ! user_can( $admin_id, 'manage_options' ) ) {
				continue;
			}

			$this->deliver(
				(int) $admin_id,
				$type,
				$title,
				$body,
				[ 'order_id' => (string) $order_id ]
			);
		}
	}

	public function on_expiration_scheduled( $package ) {
		$end = $package->get_current_period_end();
		if ( $end && $end->getTimestamp() - 3 * DAY_IN_SECONDS <= time() ) {
			$this->on_expiry_warning( [ 'package_id' => $package->get_id() ] );
		}
	}

	public function on_expiry_warning( $args ) {
		$package_id = absint( $args['package_id'] ?? 0 );
		if ( ! $package_id || ! function_exists( 'directorist_user_package_repository' ) ) {
			return;
		}

		$package = directorist_user_package_repository()->get_by_id( $package_id );
		if ( ! $package || 'active' !== $package->status || empty( $package->current_period_end ) ) {
			return;
		}
		$end = current_time( 'mysql' );
		if ( $package->current_period_end <= $end ) {
			return;
		}

		$plan = directorist_get_pricing_plan_by_id( $package->plan_id );
		if ( ! $plan || empty( $plan->title ) ) {
			return;
		}

		$key = 'directorist_app_renewal_' . md5( $package_id . ':' . $package->current_period_end );
		if ( get_transient( $key ) ) {
			return;
		}
		$id = $this->deliver(
			(int) $package->user_id,
			'plan_renewal_due',
			__( 'Plan renewal reminder', 'directorist-app-toolkit' ),
			/* translators: %s: plan name. */
			sprintf( __( 'The current period for your “%s” plan is ending soon.', 'directorist-app-toolkit' ), $plan->title ),
			[ 'plan_id' => (string) $package->plan_id ]
		);
		if ( $id ) {
			set_transient( $key, 1, 4 * DAY_IN_SECONDS );
		}
	}

	private function deliver( $user_id, $type, $title, $body, $data, $device = '' ) {
		if ( ! $user_id ) {
			return 0;
		}
		$data += [
			'type'       => $type,
			'action'     => 'navigateToPaymentNotification',
			'to_user_id' => (string) $user_id,
		];
		$id = Notifications_Repository::create(
			[
				'user_id'   => $user_id,
				'type'      => $type,
				'title'     => $title,
				'body'      => $body,
				'data'      => $data,
				'font_icon' => 'far fa-credit-card',
			]
		);
		if ( is_wp_error( $id ) ) {
			error_log( '[Directorist App Toolkit] Could not save a payment notification.' );
			return 0;
		}

		$data['notification_id'] = (string) $id;
		$sender = new Fcm_Sender();
		if ( $device && wp_schedule_single_event( time() + 45, self::DEFERRED_PUSH, [ $user_id, $id, $device ] ) ) {
			$this->checkout_notification_id = $id;
			set_transient( self::receipt_key( $user_id, $data['order_id'], $device ), $id, 2 * MINUTE_IN_SECONDS );
			set_transient( self::checkout_key( $user_id, $id, $device ), 'pending', 2 * MINUTE_IN_SECONDS );
			$sender->send_to_user( $user_id, $title, $body, $data, $device );
		} else {
			$sender->send_to_user( $user_id, $title, $body, $data );
		}

		return $id;
	}

	private function get_checkout_device( $user_id ) {
		if ( $user_id !== get_current_user_id() ) {
			return '';
		}

		// A background server callback has neither the app request header nor its WebView cookie.
		$device = $this->native_checkout_device ?: ( isset( $_COOKIE['directorist_app_checkout_device'] ) ? wp_unslash( $_COOKIE['directorist_app_checkout_device'] ) : '' );
		return is_string( $device ) && preg_match( '/^[a-f0-9]{32}$/D', $device ) ? $device : '';
	}

	public function capture_native_checkout_device( $response, $handler, $request ) {
		if ( $this->is_native_checkout( $request ) ) {
			$this->native_checkout_device = $request->get_header( 'X-Directorist-Checkout-Device' );
		}
		return $response;
	}

	private function is_native_checkout( $request ) {
		return 'POST' === $request->get_method()
			&& preg_match( '#^/directorist-app-toolkit/v1/in-app-purchases/plans/\d+/purchase$#D', $request->get_route() );
	}

	public function include_checkout_notification( $response, $server, $request ) {
		if ( $this->checkout_notification_id && $response->get_status() < 300 && $this->is_native_checkout( $request ) ) {
			$data = $response->get_data();
			if ( is_array( $data ) ) {
				$data['checkout_notification_id'] = $this->checkout_notification_id;
				$response->set_data( $data );
			}
		}
		return $response;
	}

	public function render_checkout_confirmation( $order ) {
		$user_id = get_current_user_id();
		$device  = $this->get_checkout_device( $user_id );
		if ( ! $device || $user_id !== $order->get_user_id() ) {
			return;
		}
		$paid = 'paid' === $order->get_status();
		$id   = $paid ? get_transient( self::receipt_key( $user_id, $order->get_id(), $device ) ) : 0;
		printf( '<span hidden data-directorist-checkout-result="%s:%d"></span>', $paid ? 'paid' : 'pending', $id );
	}

	public static function acknowledge( $user_id, $id, $device ) {
		$key = self::checkout_key( $user_id, $id, $device );
		if ( 'pending' === get_transient( $key ) ) {
			set_transient( $key, 'displayed', DAY_IN_SECONDS );
		}
	}

	public function send_deferred_push( $user_id, $id, $device ) {
		$key = self::checkout_key( $user_id, $id, $device );
		if ( 'displayed' === get_transient( $key ) ) {
			delete_transient( $key );
			return;
		}
		delete_transient( $key );

		$item = Notifications_Repository::get_item_for_user( $user_id, $id );
		if ( ! is_wp_error( $item ) ) {
			( new Fcm_Sender() )->send_to_user(
				$user_id, $item['title'], $item['body'], $item['data'] + [ 'notification_id' => (string) $id ], '', $device
			);
		}
	}

	private static function receipt_key( $user_id, $order_id, $device ) {
		return 'directorist_app_receipt_' . md5( "$user_id:$order_id:$device" );
	}

	private static function checkout_key( $user_id, $id, $device ) {
		return 'directorist_app_checkout_' . md5( "$user_id:$id:$device" );
	}
}
