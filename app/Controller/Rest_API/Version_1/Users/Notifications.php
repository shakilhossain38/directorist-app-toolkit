<?php
/**
 * User notification list REST controller.
 *
 * @package DirectoristAppToolkit\Controller\Rest_API\Version_1\Users
 */

namespace DirectoristAppToolkit\Controller\Rest_API\Version_1\Users;

use DirectoristAppToolkit\Controller\Notification\Helper\Notifications_Repository;
use DirectoristAppToolkit\Controller\Notification\Order_Notification\Init as Order_Notification;
use DirectoristAppToolkit\Controller\Rest_API\Version_1\Helper\Rest_Base;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Returns only the authenticated user's notifications.
 */
class Notifications extends Rest_Base {
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/notifications',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_items' ],
				'permission_callback' => [ $this, 'check_user' ],
				'args'                => [
					'page_size'  => [
						'default'           => 10,
						'sanitize_callback' => 'absint',
					],
					'before_id'  => [
						'default'           => 0,
						'sanitize_callback' => 'absint',
					],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/notifications/(?P<notification_id>\d+)',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_item' ],
				'permission_callback' => [ $this, 'check_user' ],
			]
		);

		register_rest_route(
			$this->namespace,
			'/notifications/(?P<notification_id>\d+)',
			[
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => [ $this, 'update_item' ],
				'permission_callback' => [ $this, 'check_user' ],
				'args'                => [
					'seen' => [
						'type'              => 'boolean',
						'required'          => true,
						'sanitize_callback' => 'rest_sanitize_boolean',
					],
				],
			]
		);

		register_rest_route(
			$this->namespace,
			'/notifications',
			[
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => [ $this, 'delete_all' ],
				'permission_callback' => [ $this, 'check_user' ],
			]
		);

		register_rest_route(
			$this->namespace,
			'/notifications/(?P<notification_id>\d+)',
			[
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => [ $this, 'delete_item' ],
				'permission_callback' => [ $this, 'check_user' ],
			]
		);

		register_rest_route(
			$this->namespace,
			'/notifications/read-all',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'mark_all_read' ],
				'permission_callback' => [ $this, 'check_user' ],
			]
		);

		register_rest_route(
			$this->namespace,
			'/notifications/(?P<notification_id>\d+)/checkout-confirmation',
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'acknowledge_checkout' ],
				'permission_callback' => [ $this, 'check_user' ],
				'args'                => [
					'device_id' => [
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[a-f0-9]{32}$',
					],
				],
			]
		);
	}

	/**
	 * Require an authenticated WordPress user.
	 *
	 * @return bool
	 */
	public function check_user() {
		return get_current_user_id() > 0;
	}

	public function acknowledge_checkout( $request ) {
		Order_Notification::acknowledge(
			get_current_user_id(),
			absint( $request['notification_id'] ),
			$request['device_id']
		);
		return new \WP_REST_Response( null, 204 );
	}

	/** Load the private inbox record after a push is opened. */
	public function get_item( $request ) {
		$params = $request->get_url_params();
		$item   = Notifications_Repository::get_item_for_user(
			get_current_user_id(),
			$params['notification_id']
		);
		if ( is_wp_error( $item ) ) {
			return $item;
		}

		$response = rest_ensure_response( $item );
		$response->header( 'Cache-Control', 'private, no-store' );

		return $response;
	}

	/** Delete one notification belonging to the authenticated user. */
	public function delete_item( $request ) {
		$params = $request->get_url_params();
		return $this->delete_notifications( absint( $params['notification_id'] ) );
	}

	/** Delete all inbox notifications belonging to the authenticated user. */
	public function delete_all() {
		return $this->delete_notifications();
	}

	private function delete_notifications( $notification_id = null ) {
		$user_id = get_current_user_id();
		$deleted = Notifications_Repository::delete_for_user(
			$user_id,
			$notification_id
		);
		if ( is_wp_error( $deleted ) ) {
			return $deleted;
		}

		return [
			'deleted_count' => $deleted,
			'unseen_count'  => Notifications_Repository::get_unseen_count( $user_id ),
		];
	}

	/**
	 * Fetch a page of notifications for the current user.
	 *
	 * @param \WP_REST_Request $request Request parameters.
	 * @return array|\WP_Error
	 */
	public function get_items( $request ) {
		$user_id = get_current_user_id();
		$page_size = min( 50, max( 1, absint( $request->get_param( 'page_size' ) ) ) );
		$before_id = absint( $request->get_param( 'before_id' ) );
		$result = Notifications_Repository::get_for_user(
			$user_id,
			$page_size,
			$before_id
		);
		if ( is_wp_error( $result ) ) {
			return new \WP_Error(
				$result->get_error_code(),
				$result->get_error_message(),
				[ 'status' => 500 ]
			);
		}

		$result['page_size'] = $page_size;
		return $result;
	}

	/**
	 * Update read state for one notification owned by the current user.
	 *
	 * @param \WP_REST_Request $request Request parameters.
	 * @return array|\WP_Error
	 */
	public function update_item( $request ) {
		$seen = $request->get_param( 'seen' );
		$result = Notifications_Repository::set_seen(
			get_current_user_id(),
			$request->get_param( 'notification_id' ),
			$seen
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return [
			'success'         => true,
			'notification_id' => (string) absint( $request->get_param( 'notification_id' ) ),
			'seen'            => rest_sanitize_boolean( $seen ),
			'unseen_count'    => $result,
		];
	}

	/**
	 * Mark all notifications belonging to the current user as read.
	 *
	 * @return array|\WP_Error
	 */
	public function mark_all_read() {
		$updated = Notifications_Repository::mark_all_seen( get_current_user_id() );
		if ( is_wp_error( $updated ) ) {
			return $updated;
		}

		return [
			'success'        => true,
			'updated_count'  => $updated,
			'unseen_count'   => Notifications_Repository::get_unseen_count(
				get_current_user_id()
			),
		];
	}
}
