<?php

namespace DirectoristAppToolkit\Controller\Notification;

use WP_Error;

defined( 'ABSPATH' ) || exit;

class Recipient_Groups {
    const POST_TYPE = 'datk_push_group';

    public function __construct() {
        add_action( 'init', [ $this, 'register_post_type' ] );
    }

    public function register_post_type() {
        register_post_type( self::POST_TYPE, [
            'public'       => false,
            'rewrite'      => false,
            'supports'     => [ 'title' ],
            'map_meta_cap' => false,
            'capabilities' => array_fill_keys( [
                'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts',
                'publish_posts', 'read_private_posts', 'delete_posts', 'create_posts',
            ], 'manage_options' ),
        ] );
    }

    public static function create( $name, $user_ids ) {
        return self::save( 0, $name, $user_ids );
    }

    public static function save( $id, $name, $user_ids ) {
        if ( $id && ! self::get( $id ) ) {
            return new WP_Error( 'notification_group_not_found', __( 'This notification group could not be found.', 'directorist-app-toolkit' ) );
        }

        if ( '' === $name || strlen( $name ) > 320 || ! $user_ids ) {
            return new WP_Error( 'invalid_notification_group', __( 'Enter a group name and choose at least one user.', 'directorist-app-toolkit' ) );
        }

        $members = Broadcast::get_recipients( [ 'include' => $user_ids ] );
        if ( ! $members ) {
            return new WP_Error( 'empty_notification_group', __( 'Choose at least one user from this site.', 'directorist-app-toolkit' ) );
        }

        $fields = [
            'post_title'   => wp_slash( $name ),
            'post_content' => implode( ',', $members ),
        ];
        if ( $id ) {
            return wp_update_post( $fields + [ 'ID' => $id ], true );
        }

        return wp_insert_post( $fields + [
            'post_type'   => self::POST_TYPE,
            'post_status' => 'private',
        ], true );
    }

    public static function all() {
        return get_posts( [
            'post_type'      => self::POST_TYPE,
            'post_status'    => 'private',
            'posts_per_page' => -1,
            'orderby'        => 'title',
            'order'          => 'ASC',
        ] );
    }

    public static function get( $id ) {
        $group = $id ? get_post( $id ) : null;
        return $group && self::POST_TYPE === $group->post_type && 'private' === $group->post_status ? $group : null;
    }

    public static function members( $id ) {
        $group = self::get( $id );
        return $group ? wp_parse_id_list( $group->post_content ) : [];
    }

    public static function trash( $id ) {
        // Keep a recoverable record even on sites that disable the WordPress trash.
        return self::get( $id ) && wp_update_post( [ 'ID' => $id, 'post_status' => 'trash' ] );
    }
}
