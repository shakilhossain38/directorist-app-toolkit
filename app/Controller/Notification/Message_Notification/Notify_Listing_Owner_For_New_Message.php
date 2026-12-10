<?php

namespace DirectoristAppToolkit\Controller\Notification\Message_Notification;

use DirectoristAppToolkit\Controller\Notification\Helper\Fcm_Sender;
use DirectoristAppToolkit\Controller\Notification\Helper\Notifications_Repository;
use DirectoristAppToolkit\Controller\Notification\Helper\Route_Helper;

defined( 'ABSPATH' ) || exit;

class Notify_Listing_Owner_For_New_Message {
	use Route_Helper;

	public function __construct() {
		add_filter(
			'directorist_listing_contact_owner_delivery',
			[ $this, 'deliver_web_contact' ],
			10,
			2
		);
		add_action(
			'directorist_email_on_send_contact_message_to_listing_owner',
			[ $this, 'send_legacy_web_notification' ]
		);
		add_action(
			'directorist_rest_listings_execute_action',
			[ $this, 'send_rest_notification' ],
			10,
		3
		);
	}

	/** Report successful delivery once the message is in the owner's inbox. */
	public function deliver_web_contact( $delivered, $contact ) {
		return $this->send_notification( $contact ) || $delivered;
	}

	/** Support sites on Directorist versions that only fire the email hook. */
	public function send_legacy_web_notification( $contact ) {
		if ( empty( $contact['contact_delivery_dispatched'] ) ) {
			$this->send_notification( $contact );
		}
	}

	/**
	 * Handle the contact action used by the mobile app REST API.
	 *
	 * @param string          $action   Listing action name.
	 * @param \WP_REST_Request $request  REST request.
	 * @param bool            $creating Whether the action is being created.
	 * @return void
	 */
	public function send_rest_notification( $action, $request, $creating ) {
		if ( 'contact' !== $action || ! $request instanceof \WP_REST_Request ) {
			return;
		}

		$listing_id = absint( $request->get_param( 'listing_id' ) );
		if ( ! $listing_id ) {
			$listing_id = absint( $request->get_url_params()['listing_id'] ?? 0 );
		}

		$owner_id = absint( get_post_field( 'post_author', $listing_id ) );
		$owner    = $owner_id ? get_userdata( $owner_id ) : false;
		if ( ! $owner ) {
			error_log( '[Directorist App Toolkit FCM] REST contact action has no listing owner.' );
			return;
		}

		$this->send_notification(
			[
				'to_email'        => $owner->user_email,
				'listing_author'  => $owner,
				'listing_id'      => $listing_id,
				'sender_name'     => $request->get_param( 'name' ),
				'from_email'      => $request->get_param( 'email' ),
				'contact_message' => $request->get_param( 'message' ),
			]
		);
	}

	/**
	 * Keep the existing in-app notification record and send an FCM push.
	 *
	 * @param array $action_args Directorist contact-message details.
	 * @return bool Whether the notification was stored in the owner's inbox.
	 */
	public function send_notification( $action_args = [] ) {
		$action_args = is_array( $action_args ) ? $action_args : [];
		error_log( '[Directorist App Toolkit FCM] Contact-message notification hook reached.' );
		$email       = ! empty( $action_args['to_email'] ) ? sanitize_email( $action_args['to_email'] ) : '';
		$recipient   = ! empty( $action_args['listing_author'] ) && $action_args['listing_author'] instanceof \WP_User
			? $action_args['listing_author']
			: ( $email ? get_user_by( 'email', $email ) : false );

		if ( ! $recipient || empty( $recipient->ID ) ) {
			error_log( '[Directorist App Toolkit FCM] Contact-message recipient could not be resolved.' );
			return false;
		}

		$recipient_id = absint( $recipient->ID );
		$email        = $email ? $email : sanitize_email( $recipient->user_email );
		$sender_name  = ! empty( $action_args['sender_name'] )
			? sanitize_text_field( $action_args['sender_name'] )
			: __( 'Someone', 'directorist-app-toolkit' );
		$sender_email = ! empty( $action_args['from_email'] ) ? sanitize_email( $action_args['from_email'] ) : '';
		$sender       = $sender_email ? get_user_by( 'email', $sender_email ) : false;
		$sender_id    = $sender && ! empty( $sender->ID ) ? absint( $sender->ID ) : 0;
		$listing_id   = ! empty( $action_args['listing_id'] ) ? absint( $action_args['listing_id'] ) : 0;
		$listing_title = $listing_id ? get_the_title( $listing_id ) : '';
		$message      = ! empty( $action_args['contact_message'] )
			? sanitize_textarea_field( $action_args['contact_message'] )
			: ( ! empty( $_POST['atbdp-contact-message'] )
				? sanitize_textarea_field( wp_unslash( $_POST['atbdp-contact-message'] ) )
				: '' );

		$sender_avatar = '';
		if ( $sender_id ) {
			$avatar_id = get_user_meta( $sender_id, 'pro_pic', true );
			$sender_avatar = $avatar_id ? (string) wp_get_attachment_url( $avatar_id ) : '';
		}

		$title = sprintf(
			/* translators: %s: sender name */
			__( 'A message from %s', 'directorist-app-toolkit' ),
			$sender_name
		);
		$push_body = $listing_title
			? sprintf(
				/* translators: %s: listing title */
				__( 'You received a message about %s.', 'directorist-app-toolkit' ),
				$listing_title
			)
			: __( 'You received a new message.', 'directorist-app-toolkit' );

		$data = [
			'type'                    => 'messageNotificaton',
			'action'                  => 'navigateToMessageScreen',
			'from_user_id'            => (string) $sender_id,
			'sender_name'             => $sender_name,
			'to_user_id'              => (string) $recipient_id,
			'listing_id'              => (string) $listing_id,
			'from_user_avater_src'    => $sender_avatar,
			'to_user_avater_src'      => get_avatar_url( $recipient_id ),
			'message'                 => $message,
		];

		$notification_id = Notifications_Repository::create(
			[
				'user_id'    => $recipient_id,
				'type'       => $data['type'],
				'title'      => $title,
				'body'       => $push_body,
				'data'       => array_merge( $data, [ 'sender_email' => $sender_email ] ),
				'image_icon' => $sender_avatar,
				'font_icon'  => $sender_avatar ? '' : 'fas fa-user',
			]
		);
		$stored = ! is_wp_error( $notification_id );
		if ( ! $stored ) {
			error_log( '[Directorist App Toolkit FCM] Could not save notification record to WordPress.' );
		} else {
			error_log( '[Directorist App Toolkit FCM] Notification record saved to WordPress.' );
			$data['notification_id'] = (string) $notification_id;
		}

		// Keep Firestore in sync until the mobile app switches to the REST API.
		$this->save_legacy_notification( $email, $title, $data, $sender_avatar );

		$result = ( new Fcm_Sender() )->send_to_user( $recipient_id, $title, $push_body, $data );
		if ( is_wp_error( $result ) ) {
			do_action( 'directorist_app_toolkit_fcm_delivery_error', $result, $recipient_id, $data );
			return $stored;
		}

		do_action( 'directorist_app_toolkit_fcm_delivery_result', $result, $recipient_id, $data );
		return $stored;
	}

	/**
	 * Preserve the notification document read by the existing app notification list.
	 *
	 * @param string $email         Recipient email.
	 * @param string $title         Notification title.
	 * @param array  $data          Notification navigation data.
	 * @param string $sender_avatar Sender avatar URL.
	 * @return void
	 */
	private function save_legacy_notification( $email, $title, $data, $sender_avatar ) {
		$topic = $this->get_topic_id( $email );
		$fields = [
			'fields' => [
				'title'         => [ 'stringValue' => $title ],
				'data'          => [ 'mapValue' => [ 'fields' => $this->to_firestore_fields( $data ) ] ],
				'topic'         => [ 'stringValue' => $topic ],
				'seen'          => [ 'booleanValue' => false ],
				'to_email'      => [ 'stringValue' => $email ],
				'send_to_admin' => [ 'booleanValue' => true ],
				'date_created'  => [ 'stringValue' => $this->get_current_time() ],
			],
		];

		if ( $sender_avatar ) {
			$fields['fields']['image_icon'] = [ 'stringValue' => $sender_avatar ];
		} else {
			$fields['fields']['fontIcon'] = [ 'stringValue' => 'fas fa-user' ];
		}

		wp_remote_post( $this->get_route( $topic ), self::get_route_args( $fields ) );
	}

	/**
	 * Convert flat values to the Firestore REST field format.
	 *
	 * @param array $data Notification data.
	 * @return array
	 */
	private function to_firestore_fields( $data ) {
		$fields = [];
		foreach ( $data as $key => $value ) {
			$fields[ $key ] = [ 'stringValue' => (string) $value ];
		}

		return $fields;
	}
}
