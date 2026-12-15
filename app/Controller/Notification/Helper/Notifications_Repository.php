<?php

namespace DirectoristAppToolkit\Controller\Notification\Helper;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Stores and retrieves per-user notification records in WordPress.
 */
class Notifications_Repository {
	private const SCHEMA_VERSION = '2';
	private const SCHEMA_OPTION = 'directorist_app_notifications_schema';

	/**
	 * Get the notifications table name.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'directorist_app_notifications';
	}

	/**
	 * Create or update the notifications table.
	 *
	 * @return void
	 */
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
			broadcast_id char(36) DEFAULT NULL,
			type varchar(100) NOT NULL DEFAULT '',
			title text NOT NULL,
			body text NOT NULL,
			data longtext NOT NULL,
			image_icon text NOT NULL,
			font_icon varchar(191) NOT NULL DEFAULT '',
			font_icon_color varchar(32) NOT NULL DEFAULT '',
			seen tinyint(1) unsigned NOT NULL DEFAULT 0,
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY user_created (user_id, created_at),
			KEY user_seen (user_id, seen),
			UNIQUE KEY user_broadcast (user_id, broadcast_id)
		) {$charset};";

		dbDelta( $sql );
		$installed = $wpdb->get_var(
			$wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) )
		);
		$broadcast_index = $installed === $table ? $wpdb->get_var( "SHOW INDEX FROM {$table} WHERE Key_name = 'user_broadcast'" ) : null;
		if ( $broadcast_index ) {
			update_option( self::SCHEMA_OPTION, self::SCHEMA_VERSION, false );
		}
	}

	/**
	 * Save a notification for a WordPress user.
	 *
	 * @param array $notification Notification fields.
	 * @return int|WP_Error Inserted notification ID or error.
	 */
	public static function create( $notification ) {
		global $wpdb;

		$user_id = isset( $notification['user_id'] ) ? absint( $notification['user_id'] ) : 0;
		if ( ! $user_id ) {
			return new WP_Error(
				'directorist_app_notification_invalid_user',
				__( 'A notification recipient is required.', 'directorist-app-toolkit' )
			);
		}

		$broadcast_id = $notification['broadcast_id'] ?? null;
		if ( $broadcast_id ) {
			$table = self::table_name();
			$existing = $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$table} WHERE user_id = %d AND broadcast_id = %s",
				$user_id,
				$broadcast_id
			) );
			if ( $existing ) {
				return absint( $existing );
			}
		}

		$now = current_time( 'mysql', true );
		$values = [
			'user_id'         => $user_id,
			'type'            => isset( $notification['type'] ) ? sanitize_key( $notification['type'] ) : '',
			'title'           => isset( $notification['title'] ) ? sanitize_text_field( $notification['title'] ) : '',
			'body'            => isset( $notification['body'] ) ? sanitize_textarea_field( $notification['body'] ) : '',
			'data'            => wp_json_encode( isset( $notification['data'] ) && is_array( $notification['data'] ) ? $notification['data'] : [] ),
			'image_icon'      => isset( $notification['image_icon'] ) ? esc_url_raw( $notification['image_icon'] ) : '',
			'font_icon'       => isset( $notification['font_icon'] ) ? sanitize_text_field( $notification['font_icon'] ) : '',
			'font_icon_color' => isset( $notification['font_icon_color'] ) ? sanitize_hex_color( $notification['font_icon_color'] ) : '',
			'seen'            => 0,
			'created_at'      => $now,
			'updated_at'      => $now,
		];
		$formats = [ '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s' ];
		if ( $broadcast_id ) {
			$values['broadcast_id'] = $broadcast_id;
			$formats[] = '%s';
		}
		$saved = $wpdb->insert( self::table_name(), $values, $formats );

		if ( false === $saved ) {
			return new WP_Error(
				'directorist_app_notification_save_failed',
				__( 'Could not save the notification.', 'directorist-app-toolkit' )
			);
		}

		return absint( $wpdb->insert_id );
	}

	/**
	 * Get a user's notifications using an ID cursor.
	 *
	 * @param int $user_id User ID.
	 * @param int $page_size Number of records to return.
	 * @param int $before_id Return records older than this notification ID.
	 * @return array
	 */
	public static function get_for_user( $user_id, $page_size = 10, $before_id = 0 ) {
		global $wpdb;

		$table = self::table_name();
		$user_id = absint( $user_id );
		$page_size = min( 50, max( 1, absint( $page_size ) ) );
		$before_id = absint( $before_id );
		$query = "SELECT id, user_id, type, title, body, data, image_icon, font_icon,
			font_icon_color, seen, created_at FROM {$table} WHERE user_id = %d";
		$args = [ $user_id ];

		if ( $before_id ) {
			$query .= ' AND id < %d';
			$args[] = $before_id;
		}

		$query .= ' ORDER BY id DESC LIMIT %d';
		$args[] = $page_size + 1;
		$rows = $wpdb->get_results( $wpdb->prepare( $query, $args ), ARRAY_A );
		if ( ! empty( $wpdb->last_error ) ) {
			return new WP_Error(
				'directorist_app_notifications_query_failed',
				__( 'Could not retrieve notifications.', 'directorist-app-toolkit' )
			);
		}

		$has_more = count( $rows ) > $page_size;
		if ( $has_more ) {
			array_pop( $rows );
		}

		$items = [];
		foreach ( $rows as $row ) {
			$items[] = self::format_notification( $row );
		}
		$last_row = ! empty( $rows ) ? end( $rows ) : false;
		$unseen_count = self::get_unseen_count( $user_id );

		return [
			'notifications' => $items,
			'next_cursor'   => $has_more && $last_row ? (string) $last_row['id'] : '',
			'has_more'      => $has_more,
			'unseen_count'  => $unseen_count,
		];
	}

	/** Get a notification by ID, scoped to the recipient. */
	public static function get_item_for_user( $user_id, $notification_id ) {
		global $wpdb;

		$table = self::table_name();
		$row   = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE id = %d AND user_id = %d",
				absint( $notification_id ),
				absint( $user_id )
			),
			ARRAY_A
		);
		if ( ! empty( $wpdb->last_error ) ) {
			return new WP_Error(
				'directorist_app_notifications_query_failed',
				__( 'Could not retrieve notifications.', 'directorist-app-toolkit' ),
				[ 'status' => 500 ]
			);
		}
		if ( ! $row ) {
			return new WP_Error(
				'directorist_app_notification_not_found',
				__( 'Notification not found.', 'directorist-app-toolkit' ),
				[ 'status' => 404 ]
			);
		}

		return self::format_notification( $row );
	}

	private static function format_notification( $row ) {
		$data = json_decode( $row['data'], true );

		return [
			'id'              => (string) $row['id'],
			'title'           => $row['title'],
			'body'            => $row['body'],
			'image_icon'      => $row['image_icon'],
			'font_icon'       => $row['font_icon'],
			'font_icon_color' => $row['font_icon_color'],
			'seen'            => (bool) $row['seen'],
			'date_created'    => gmdate( DATE_ATOM, strtotime( $row['created_at'] . ' UTC' ) ),
			'data'            => is_array( $data ) ? $data : [],
		];
	}

	/**
	 * Get the number of unread notifications belonging to a user.
	 *
	 * @param int $user_id Notification owner.
	 * @return int
	 */
	public static function get_unseen_count( $user_id ) {
		global $wpdb;

		$table = self::table_name();
		$count = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$table} WHERE user_id = %d AND seen = 0",
				absint( $user_id )
			)
		);

		return absint( $count );
	}

	/**
	 * Delete one notification, or clear the inbox, for a single user.
	 *
	 * @param int      $user_id         Notification owner.
	 * @param int|null $notification_id A notification ID, or null for all.
	 * @return int|WP_Error Number of deleted records or error.
	 */
	public static function delete_for_user( $user_id, $notification_id = null ) {
		global $wpdb;

		$where   = [ 'user_id' => absint( $user_id ) ];
		$formats = [ '%d' ];

		if ( null !== $notification_id ) {
			$where['id'] = absint( $notification_id );
			$formats[]   = '%d';
		}

		$deleted = $wpdb->delete( self::table_name(), $where, $formats );
		if ( false === $deleted ) {
			return new WP_Error(
				'directorist_app_notifications_delete_failed',
				__( 'Could not delete notifications.', 'directorist-app-toolkit' ),
				[ 'status' => 500 ]
			);
		}

		return $deleted;
	}

	/**
	 * Set the read state for one notification owned by a user.
	 *
	 * @param int  $user_id         Notification owner.
	 * @param int  $notification_id Notification ID.
	 * @param bool $seen            Whether the notification is read.
	 * @return int|WP_Error The user's remaining unread count or error.
	 */
	public static function set_seen( $user_id, $notification_id, $seen ) {
		global $wpdb;

		$table = self::table_name();
		$user_id = absint( $user_id );
		$notification_id = absint( $notification_id );
		$exists = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT id FROM {$table} WHERE id = %d AND user_id = %d",
				$notification_id,
				$user_id
			)
		);

		if ( ! $exists ) {
			return new WP_Error(
				'directorist_app_notification_not_found',
				__( 'Notification not found.', 'directorist-app-toolkit' ),
				[ 'status' => 404 ]
			);
		}

		$updated = $wpdb->update(
			$table,
			[
				'seen'       => $seen ? 1 : 0,
				'updated_at' => current_time( 'mysql', true ),
			],
			[
				'id'      => $notification_id,
				'user_id' => $user_id,
			],
			[ '%d', '%s' ],
			[ '%d', '%d' ]
		);

		if ( false === $updated ) {
			return new WP_Error(
				'directorist_app_notification_update_failed',
				__( 'Could not update the notification.', 'directorist-app-toolkit' ),
				[ 'status' => 500 ]
			);
		}

		return self::get_unseen_count( $user_id );
	}

	/**
	 * Mark all notifications belonging to a user as read.
	 *
	 * @param int $user_id Notification owner.
	 * @return int|WP_Error Number of updated notifications or error.
	 */
	public static function mark_all_seen( $user_id ) {
		global $wpdb;

		$table = self::table_name();
		$updated = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET seen = 1, updated_at = %s
				WHERE user_id = %d AND seen = 0",
				current_time( 'mysql', true ),
				absint( $user_id )
			)
		);

		if ( false === $updated ) {
			return new WP_Error(
				'directorist_app_notifications_update_failed',
				__( 'Could not mark notifications as read.', 'directorist-app-toolkit' ),
				[ 'status' => 500 ]
			);
		}

		return absint( $updated );
	}
}
