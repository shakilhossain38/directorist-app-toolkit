<?php

namespace DirectoristAppToolkit\Controller\Notification;

use DirectoristAppToolkit\Controller\Notification\Helper\Fcm_Sender;
use DirectoristAppToolkit\Controller\Notification\Helper\Notifications_Repository;
use WP_Error;
use WP_User_Query;

defined( 'ABSPATH' ) || exit;

class Broadcast {
	const OPTION = 'directorist_app_notification_broadcast';
	private const LATEST_OPTION = 'directorist_app_notification_latest_broadcast';
	private const JOB_OPTION_PREFIX = 'directorist_app_notification_broadcast_job_';
	const CRON_HOOK = 'directorist_app_toolkit_process_broadcast';

	public function __construct() {
		add_action( self::CRON_HOOK, [ $this, 'process' ], 10, 1 );
	}

	public static function latest() {
		$id = get_option( self::LATEST_OPTION, '' );
		return $id ? get_option( self::JOB_OPTION_PREFIX . $id, [] ) : get_option( self::OPTION, [] );
	}

	public static function history( $limit, $offset ) {
		global $wpdb;

		$rows = $wpdb->get_col( $wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options}
			WHERE option_name LIKE %s OR option_name = %s
			ORDER BY option_id DESC LIMIT %d OFFSET %d",
			$wpdb->esc_like( self::JOB_OPTION_PREFIX ) . '%',
			self::OPTION,
			$limit,
			$offset
		) );

		return array_map( 'maybe_unserialize', $rows );
	}

	public static function audience_query( $audience, $user_ids, $roles ) {
		switch ( $audience ) {
			case 'all':
				return [];
			case 'selected':
				if ( $user_ids ) {
					return [ 'include' => $user_ids ];
				}
				break;
			case 'groups':
				if ( $roles ) {
					return [ 'role__in' => $roles ];
				}
				break;
		}

		return new WP_Error( 'broadcast_invalid_audience', __( 'Choose an audience and select the applicable users, group, or roles.', 'directorist-app-toolkit' ) );
	}

	public static function count_recipients( $args, $last = PHP_INT_MAX ) {
		$query = self::query_recipients( $args + [ 'number' => 1, 'count_total' => true ], 0, $last );
		return (int) $query->get_total();
	}

	public static function get_recipients( $args = [], $after = 0, $last = PHP_INT_MAX ) {
		return self::query_recipients( $args, $after, $last )->get_results();
	}

	private static function query_recipients( $args, $after, $last ) {
		global $wpdb;

		$query = new WP_User_Query();
		$limit_ids = static function ( $current ) use ( $query, $wpdb, $after, $last ) {
			if ( $current === $query ) {
				$current->query_where .= $wpdb->prepare( " AND {$wpdb->users}.ID > %d AND {$wpdb->users}.ID <= %d", $after, $last );
			}
		};

		add_action( 'pre_user_query', $limit_ids );
		try {
			$query->prepare_query( $args + [
				'blog_id'     => get_current_blog_id(),
				'fields'      => 'ID',
				'orderby'     => 'ID',
				'order'       => 'ASC',
				'count_total' => false,
			] );
			$query->query();
			return $query;
		} finally {
			remove_action( 'pre_user_query', $limit_ids );
		}
	}

	public static function queue( $title, $body, $audience, $user_ids, $roles, $previous_id, $audience_label = '' ) {
		$args = self::audience_query( $audience, $user_ids, $roles );
		if ( is_wp_error( $args ) ) {
			return $args;
		}

		if ( ! self::lock( 'queue' ) ) {
			return new WP_Error( 'broadcast_busy', __( 'A notification is being processed. Refresh and try again.', 'directorist-app-toolkit' ) );
		}

		try {
			$previous = self::latest();
			if ( ( $previous['id'] ?? '' ) !== $previous_id ) {
				return new WP_Error( 'broadcast_changed', __( 'The notification queue has changed. Refresh before sending.', 'directorist-app-toolkit' ) );
			}

			$last = self::get_recipients( $args + [ 'number' => 1, 'order' => 'DESC' ] );
			if ( ! $last ) {
				return new WP_Error( 'broadcast_empty', __( 'No users matched the selected audience.', 'directorist-app-toolkit' ) );
			}

			$job = [
				'id'         => wp_generate_uuid4(),
				'title'      => $title,
				'body'       => $body,
				'audience'   => $audience_label,
				'sender_id'  => get_current_user_id(),
				'queued_at'  => time(),
				'recipients' => self::count_recipients( $args, (int) reset( $last ) ),
				'query'      => $args,
				'last'       => (int) reset( $last ),
				'cursor'     => 0,
				'status'     => 'queued',
				'saved'      => 0,
				'accepted'   => 0,
				'push_errors' => 0,
				'save_errors' => 0,
			];

			$id = $job['id'];
			$job_option = self::JOB_OPTION_PREFIX . $id;
			if ( ! add_option( $job_option, $job, '', false ) ) {
				return new WP_Error( 'broadcast_store_failed', __( 'Could not save the notification to the queue.', 'directorist-app-toolkit' ) );
			}

			if ( ! self::schedule( $id, 0 ) || ! update_option( self::LATEST_OPTION, $id, false ) ) {
				wp_clear_scheduled_hook( self::CRON_HOOK, [ $id ] );
				delete_option( $job_option );
				return new WP_Error( 'broadcast_schedule_failed', __( 'Could not schedule this notification.', 'directorist-app-toolkit' ) );
			}

		} finally {
			self::unlock( 'queue' );
		}

		// Start a non-blocking cron request now that the job is persisted.
		if ( ! ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) && ! ( defined( 'ALTERNATE_WP_CRON' ) && ALTERNATE_WP_CRON ) ) {
			spawn_cron();
		}

		return $id;
	}

	public function process( $id ) {
		if ( ! self::lock( $id ) ) {
			self::schedule( $id, 30 );
			return;
		}

		try {
			$job_option = self::JOB_OPTION_PREFIX . $id;
			$job = get_option( $job_option, [] );
			if ( ! $job ) {
				// A send queued before the queue supported multiple jobs.
				$job_option = self::OPTION;
				$job = get_option( $job_option, [] );
			}

			if ( $id !== ( $job['id'] ?? '' ) || 'queued' !== $job['status'] ) {
				return;
			}

			// Schedule the next pass before any HTTP calls so a timed-out worker can resume.
			if ( ! self::schedule( $id, 30 ) ) {
				$job['status'] = 'interrupted';
				update_option( $job_option, $job, false );
				return;
			}

			$sender = new Fcm_Sender();
			$deadline = microtime( true ) + 8;
			$recipients = self::get_recipients( $job['query'] + [ 'number' => 10 ], $job['cursor'], $job['last'] );
			foreach ( $recipients as $recipient ) {
				if ( microtime( true ) >= $deadline ) {
					break;
				}

				$user_id = (int) $recipient;
				$data = [
					'type'       => 'admin_announcement',
					'action'     => 'navigateToNotificationScreen',
					'to_user_id' => (string) $user_id,
				];
				$notification_id = Notifications_Repository::create(
					[
						'user_id'      => $user_id,
						'type'         => $data['type'],
						'title'        => $job['title'],
						'body'         => $job['body'],
						'data'         => $data,
						'font_icon'    => 'fas fa-bullhorn',
						'broadcast_id' => $id,
					]
				);

				$job['cursor'] = $user_id;
				++$job[ is_wp_error( $notification_id ) ? 'save_errors' : 'saved' ];
				// Once the inbox entry exists, checkpoint before push so a retry cannot re-send it.
				if ( ! update_option( $job_option, $job, false ) ) {
					return;
				}
				if ( is_wp_error( $notification_id ) ) {
					continue;
				}

				$data['notification_id'] = (string) $notification_id;
				$result = $sender->send_to_user( $user_id, $job['title'], $job['body'], $data );
				$job['accepted'] += is_wp_error( $result ) ? 0 : $result['sent'];
				$job['push_errors'] += is_wp_error( $result ) ? 1 : $result['failed'];
				update_option( $job_option, $job, false );
			}

			if ( ! $recipients || $job['cursor'] >= $job['last'] ) {
				$job['status'] = 'complete';
				update_option( $job_option, $job, false );
				wp_clear_scheduled_hook( self::CRON_HOOK, [ $id ] );
			}
		} finally {
			self::unlock( $id );
		}
	}

	private static function schedule( $id, $delay ) {
		$args = [ $id ];
		if ( ! wp_next_scheduled( self::CRON_HOOK, $args ) ) {
			wp_schedule_single_event( time() + $delay, self::CRON_HOOK, $args );
		}
		return (bool) wp_next_scheduled( self::CRON_HOOK, $args );
	}

	private static function lock_name( $key ) {
		global $wpdb;
		return 'directorist_broadcast_' . md5( DB_NAME . ':' . $wpdb->prefix . ':' . $key );
	}

	private static function lock( $key ) {
		global $wpdb;
		return 1 === (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 0)', self::lock_name( $key ) ) );
	}

	private static function unlock( $key ) {
		global $wpdb;
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', self::lock_name( $key ) ) );
	}
}
