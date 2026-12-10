<?php

namespace DirectoristAppToolkit\Controller\Notification\Listing_Notification;

use Directorist\Order\Mutation;
use DirectoristAppToolkit\Controller\Notification\Helper\Fcm_Sender;
use DirectoristAppToolkit\Controller\Notification\Helper\Notifications_Repository;
use WP_Post;

defined( 'ABSPATH' ) || exit;

class Init {
	public function __construct() {
		add_action( 'transition_post_status', [ $this, 'on_status_transition' ], 10, 3 );
		add_action( 'atbdp_listing_rejected', [ $this, 'on_rejected' ] );
		add_action( 'atbdp_status_updated_to_renewal', [ $this, 'on_expiring' ] );
		add_filter( 'directorist_listing_report_delivery', [ $this, 'on_report' ], 10, 3 );
	}

	public function on_status_transition( $new_status, $old_status, WP_Post $post ) {
		if ( ATBDP_POST_TYPE !== $post->post_type || $new_status === $old_status ) {
			return;
		}

		if ( 'pending' === $old_status && 'publish' === $new_status ) {
			$this->notify_owner( $post->ID, 'listing_approved', 'publish' );
		} elseif ( 'publish' === $old_status && 'pending' === $new_status ) {
			$this->notify_owner( $post->ID, 'listing_pending_review', 'pending' );
		} elseif ( 'draft' === $new_status && in_array( $old_status, [ 'publish', 'pending' ], true ) ) {
			$this->notify_owner( $post->ID, 'listing_drafted', 'draft' );
		} elseif ( 'expired' === $new_status ) {
			$this->notify_owner( $post->ID, 'listing_expired', 'expired' );
		}
	}

	public function on_rejected( $listing_id ) {
		$this->notify_owner( $listing_id, 'listing_rejected', 'rejected' );
	}

	public function on_expiring( $listing_id ) {
		$expires = get_post_meta( $listing_id, '_expiry_date', true );
		if ( ! is_string( $expires ) || $expires <= current_time( 'mysql' ) ) {
			return;
		}

		$this->notify_owner( $listing_id, 'listing_expiring', 'publish' );
	}

	public function on_report( $delivered, $listing_id, $message ) {
		$listing = $this->get_listing( $listing_id );
		if ( ! $listing || '' === trim( $message ) ) {
			return $delivered;
		}

		$admins = get_users( [ 'role' => 'administrator' ] );
		$title  = sprintf(
			/* translators: %s: listing title. */
			__( 'Listing reported: %s', 'directorist-app-toolkit' ),
			get_the_title( $listing )
		);

		foreach ( $admins as $admin ) {
			if ( user_can( $admin, 'manage_options' ) &&
				$this->deliver(
					$admin->ID,
					$listing->ID,
					'listing_reported',
					$title,
					$message,
					__( 'A listing was reported. Open the app to review it.', 'directorist-app-toolkit' ),
					'navigateToSingleListingScreen'
				) ) {
				$delivered = true;
			}
		}

		return $delivered;
	}

	private function notify_owner( $listing_id, $type, $expected_status ) {
		$deliver = function () use ( $listing_id, $type, $expected_status ) {
			$listing = $this->get_listing( $listing_id );
			if ( ! $listing || $expected_status !== $listing->post_status ) {
				return;
			}

			$messages = [
				'listing_approved' => [
					__( 'Listing approved', 'directorist-app-toolkit' ),
					/* translators: %s: listing title. */
					__( 'Your listing “%s” is now published.', 'directorist-app-toolkit' ),
				],
				'listing_pending_review' => [
					__( 'Listing pending review', 'directorist-app-toolkit' ),
					/* translators: %s: listing title. */
					__( 'Your listing “%s” was moved back to pending review.', 'directorist-app-toolkit' ),
				],
				'listing_drafted' => [
					__( 'Listing moved to draft', 'directorist-app-toolkit' ),
					/* translators: %s: listing title. */
					__( 'Your listing “%s” was moved to draft.', 'directorist-app-toolkit' ),
				],
				'listing_rejected' => [
					__( 'Listing rejected', 'directorist-app-toolkit' ),
					/* translators: %s: listing title. */
					__( 'Your listing “%s” was rejected.', 'directorist-app-toolkit' ),
				],
				'listing_expiring' => [
					__( 'Listing expiring soon', 'directorist-app-toolkit' ),
					/* translators: %s: listing title. */
					__( 'Your listing “%s” is expiring soon.', 'directorist-app-toolkit' ),
				],
				'listing_expired'  => [
					__( 'Listing expired', 'directorist-app-toolkit' ),
					/* translators: %s: listing title. */
					__( 'Your listing “%s” has expired.', 'directorist-app-toolkit' ),
				],
			];
			[ $title, $template ] = $messages[ $type ];
			$push_body = sprintf( $template, get_the_title( $listing ) );
			$body      = $push_body;

			if ( 'listing_rejected' === $type ) {
				$reason = get_post_meta( $listing->ID, '_listing_rejection_reason', true );
				if ( is_string( $reason ) && '' !== trim( $reason ) ) {
					$body .= "\n" . $reason;
				}
			}

			$this->deliver(
				$listing->post_author,
				$listing->ID,
				$type,
				$title,
				$body,
				$push_body,
				'listing_approved' === $type
					? 'navigateToSingleListingScreen'
					: 'navigateToMyListings'
			);
		};

		if ( class_exists( Mutation::class ) && Mutation::in_transaction() ) {
			Mutation::defer_until_commit( "$type:$listing_id", $deliver );
			return;
		}

		$deliver();
	}

	private function get_listing( $id ) {
		$id      = absint( $id );
		$listing = $id ? get_post( $id ) : null;
		return $listing && ATBDP_POST_TYPE === $listing->post_type ? $listing : null;
	}

	private function deliver( $recipient_id, $listing_id, $type, $title, $body, $push_body, $action ) {
		$recipient_id = absint( $recipient_id );
		if ( ! $recipient_id ) {
			return false;
		}

		$data = [
			'type'       => $type,
			'action'     => $action,
			'listing_id' => (string) $listing_id,
			'to_user_id' => (string) $recipient_id,
		];
		$id   = Notifications_Repository::create(
			[
				'user_id'   => $recipient_id,
				'type'      => $type,
				'title'     => $title,
				'body'      => $body,
				'data'      => $data,
				'font_icon' => 'listing_reported' === $type ? 'fas fa-flag' : 'far fa-bell',
			]
		);
		if ( is_wp_error( $id ) ) {
			error_log( '[Directorist App Toolkit] Could not save a listing notification.' );
			return false;
		}

		$data['notification_id'] = (string) $id;
		( new Fcm_Sender() )->send_to_user( $recipient_id, $title, $push_body, $data );
		return true;
	}
}
