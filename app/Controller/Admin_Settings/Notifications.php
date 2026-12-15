<?php

namespace DirectoristAppToolkit\Controller\Admin_Settings;

use DirectoristAppToolkit\Controller\Notification\Broadcast;
use DirectoristAppToolkit\Controller\Notification\Recipient_Groups;
use WP_Error;

defined( 'ABSPATH' ) || exit;

class Notifications {
    const TAB = 'notifications';
    const SEND_ACTION = 'directorist_app_toolkit_send_notification';
    const CREATE_GROUP_ACTION = 'directorist_app_toolkit_create_notification_group';
    const DELETE_GROUP_ACTION = 'directorist_app_toolkit_delete_notification_group';
    const PREVIEW_ACTION = 'directorist_app_toolkit_preview_notification';
    const STATUS_ACTION = 'directorist_app_toolkit_notification_status';
    const SEARCH_ACTION = 'directorist_app_toolkit_search_notification_users';
    const ERROR_TRANSIENT = 'directorist_app_notification_error_';

    public function __construct() {
        add_action( 'admin_post_' . self::CREATE_GROUP_ACTION, [ $this, 'handle_create_group' ] );
        add_action( 'admin_post_' . self::DELETE_GROUP_ACTION, [ $this, 'handle_delete_group' ] );
        add_action( 'wp_ajax_' . self::PREVIEW_ACTION, [ $this, 'preview_audience' ] );
        add_action( 'admin_post_' . self::SEND_ACTION, [ $this, 'handle_send' ] );
        add_action( 'wp_ajax_' . self::STATUS_ACTION, [ $this, 'get_status' ] );
        add_action( 'wp_ajax_' . self::SEARCH_ACTION, [ $this, 'search_users' ] );
    }

    public static function can_send() {
        return current_user_can( 'manage_options' );
    }

    public function enqueue_assets( $version ) {
        $handle = 'directorist-app-toolkit-admin-notifications';
        wp_enqueue_script( $handle, DIRECTORIST_APP_TOOLKIT_URL . 'assets/admin/js/notifications.js', [ 'jquery' ], $version, true );
        wp_localize_script( $handle, 'directoristAppToolkitNotifications', [
            'ajaxUrl' => admin_url( 'admin-ajax.php' ),
            'action'  => self::SEARCH_ACTION,
            'nonce'   => wp_create_nonce( self::SEARCH_ACTION ),
            'statusAction' => self::STATUS_ACTION,
            'statusNonce' => wp_create_nonce( self::STATUS_ACTION ),
            'previewAction' => self::PREVIEW_ACTION,
            'deleteGroup' => __( 'Remove this group from the available audiences?', 'directorist-app-toolkit' ),
            'requestError' => __( 'The request failed. Please try again.', 'directorist-app-toolkit' ),
            'remove'  => __( 'Remove', 'directorist-app-toolkit' ),
            'none'    => __( 'No matching users.', 'directorist-app-toolkit' ),
            'error'   => __( 'Could not search for users. Try again.', 'directorist-app-toolkit' ),
            'selectUser' => __( 'Choose at least one user.', 'directorist-app-toolkit' ),
            'selectRole' => __( 'Choose at least one WordPress role.', 'directorist-app-toolkit' ),
            'matches' => __( 'Matching users available.', 'directorist-app-toolkit' ),
        ] );
    }

    public function handle_send() {
        if ( ! self::can_send() ) {
            wp_die( esc_html__( 'You do not have permission to send app notifications.', 'directorist-app-toolkit' ), '', [ 'response' => 403 ] );
        }
        check_admin_referer( self::SEND_ACTION );

        $message = $this->message();
        $audience = $this->audience();

        if ( is_wp_error( $message ) || is_wp_error( $audience ) ) {
            $error = is_wp_error( $message ) ? $message : $audience;
            $this->finish( $error->get_error_message() );
        }

        $result = Broadcast::queue(
            $message['title'],
            $message['body'],
            $audience['type'],
            $audience['users'],
            $audience['roles'],
            sanitize_text_field( $this->posted_string( 'previous_id' ) ),
            $audience['label']
        );

        if ( is_wp_error( $result ) ) {
            $this->finish( $result->get_error_message() );
        }

        $this->finish( '', '', $result );
    }

    private function message() {
        $title = sanitize_text_field( $this->posted_string( 'notification_title' ) );
        $body = sanitize_textarea_field( $this->posted_string( 'notification_body' ) );
        if ( '' === $title || '' === $body || strlen( $title ) + strlen( $body ) > 2800 ) {
            return new WP_Error( 'broadcast_invalid_message', __( 'Enter a title and message. Shorten the text if it exceeds the push size limit.', 'directorist-app-toolkit' ) );
        }

        return [ 'title' => $title, 'body' => $body ];
    }

    private function audience() {
        $type = sanitize_key( $this->posted_string( 'audience' ) );
        $users = [];
        $roles = [];
        $label = __( 'All users', 'directorist-app-toolkit' );

        switch ( $type ) {
            case 'selected':
                $users = array_filter( wp_parse_id_list( $this->posted_string( 'recipient_ids' ) ) );
                $label = __( 'Selected users', 'directorist-app-toolkit' );
                break;
            case 'custom_group':
                $group = Recipient_Groups::get( absint( $this->posted_string( 'group_id' ) ) );
                $users = $group ? Recipient_Groups::members( $group->ID ) : [];
                $type = 'selected';
                $label = $group ? $group->post_title : '';
                break;
            case 'groups':
                $available = wp_roles()->get_names();
                $requested = isset( $_POST['roles'] ) && is_array( $_POST['roles'] ) ? wp_unslash( $_POST['roles'] ) : [];
                $roles = array_values( array_intersect( array_keys( $available ), array_filter( $requested, 'is_string' ) ) );
                $label = implode( ', ', array_map( 'translate_user_role', array_intersect_key( $available, array_flip( $roles ) ) ) );
                break;
        }

        $query = Broadcast::audience_query( $type, $users, $roles );
        return is_wp_error( $query ) ? $query : compact( 'type', 'users', 'roles', 'label', 'query' );
    }

    public function preview_audience() {
        if ( ! self::can_send() ) {
            wp_send_json_error( null, 403 );
        }
        check_ajax_referer( self::SEND_ACTION, '_wpnonce' );

        $message = $this->message();
        $audience = $this->audience();
        if ( is_wp_error( $message ) || is_wp_error( $audience ) ) {
            $error = is_wp_error( $message ) ? $message : $audience;
            wp_send_json_error( $error->get_error_message(), 400 );
        }

        $count = Broadcast::count_recipients( $audience['query'] );
        if ( ! $count ) {
            wp_send_json_error( __( 'No users matched the selected audience.', 'directorist-app-toolkit' ), 400 );
        }

        wp_send_json_success( [
            'title' => $message['title'],
            'body' => $message['body'],
            'summary' => sprintf(
                /* translators: %s: formatted number of recipient accounts. */
                _n( '%s recipient account', '%s recipient accounts', $count, 'directorist-app-toolkit' ),
                number_format_i18n( $count )
            ),
            'confirm' => sprintf(
                /* translators: %s: formatted number of recipient accounts. */
                _n( 'Send this notification to %s account?', 'Send this notification to %s accounts?', $count, 'directorist-app-toolkit' ),
                number_format_i18n( $count )
            ),
        ] );
    }

    public function handle_create_group() {
        if ( ! self::can_send() ) {
            wp_die( esc_html__( 'You do not have permission to create notification groups.', 'directorist-app-toolkit' ), '', [ 'response' => 403 ] );
        }
        check_admin_referer( self::CREATE_GROUP_ACTION, 'save_group_nonce' );

        $id = absint( $this->posted_string( 'group_id' ) );
        $result = Recipient_Groups::save(
            $id,
            sanitize_text_field( $this->posted_string( 'group_name' ) ),
            array_filter( wp_parse_id_list( $this->posted_string( 'recipient_ids' ) ) )
        );
        $this->finish(
            is_wp_error( $result ) ? $result->get_error_message() : '',
            is_wp_error( $result ) ? '' : __( 'Notification group saved.', 'directorist-app-toolkit' )
        );
    }

    public function handle_delete_group() {
        if ( ! self::can_send() ) {
            wp_die( esc_html__( 'You do not have permission to remove notification groups.', 'directorist-app-toolkit' ), '', [ 'response' => 403 ] );
        }

        $id = absint( $this->posted_string( 'group_id' ) );
        check_admin_referer( self::DELETE_GROUP_ACTION . '_' . $id, 'delete_group_nonce' );

        if ( Recipient_Groups::trash( $id ) ) {
            $this->finish( '', __( 'Notification group removed.', 'directorist-app-toolkit' ) );
        }

        $this->finish( __( 'The notification group could not be removed.', 'directorist-app-toolkit' ) );
    }

    private function page_url( $args = [] ) {
        return add_query_arg( $args + [
            'post_type' => 'at_biz_dir',
            'page'      => AppSettings::PAGE_SLUG,
            'tab'       => self::TAB,
        ], admin_url( 'edit.php' ) );
    }

    private function finish( $error, $success = '', $sent_id = '' ) {
        if ( $error || $success || $sent_id ) {
            set_transient( self::ERROR_TRANSIENT . get_current_user_id(), [
                'error' => $error,
                'success' => $success,
                'sent_id' => $sent_id,
            ], MINUTE_IN_SECONDS );
        }

        wp_safe_redirect( $this->page_url() );
        exit;
    }

    public function get_status() {
        if ( ! self::can_send() ) {
            wp_send_json_error( null, 403 );
        }
        check_ajax_referer( self::STATUS_ACTION, 'nonce' );

        $job = Broadcast::latest();
        wp_send_json_success( [
            'id'      => $job['id'] ?? '',
            'title'   => $job['title'] ?? '',
            'message' => $job ? $this->status_message( $job ) : '',
            'pending' => 'queued' === ( $job['status'] ?? '' ),
        ] );
    }

    public function search_users() {
        if ( ! self::can_send() ) {
            wp_send_json_error( null, 403 );
        }
        check_ajax_referer( self::SEARCH_ACTION, 'nonce' );

        $term = sanitize_text_field( $this->posted_string( 'term' ) );
        $term = trim( str_replace( '*', '', $term ) );
        if ( strlen( $term ) < 2 || strlen( $term ) > 400 ) {
            wp_send_json_success( [] );
        }

        $users = get_users( [
            'blog_id'        => get_current_blog_id(),
            'search'         => '*' . $term . '*',
            'search_columns' => [ 'user_login', 'user_email', 'display_name' ],
            'fields'         => [ 'ID', 'display_name', 'user_login' ],
            'number'         => 20,
            'orderby'        => 'display_name',
        ] );

        $results = [];
        foreach ( $users as $user ) {
            $results[] = [
                'id'    => (int) $user->ID,
                'label' => sprintf( '%s (%s)', $user->display_name, $user->user_login ),
            ];
        }
        wp_send_json_success( $results );
    }

    public function render_panel( $is_active ) {
        $job = Broadcast::latest();
        $error_key = self::ERROR_TRANSIENT . get_current_user_id();
        $notice = $is_active ? get_transient( $error_key ) : null;
        if ( $notice ) {
            delete_transient( $error_key );
        }
        $error = is_string( $notice ) ? $notice : ( $notice['error'] ?? '' );
        $success = $notice['success'] ?? '';
        $show_status = $job && ( 'queued' === $job['status'] || $job['id'] === ( $notice['sent_id'] ?? '' ) );
        $groups = Recipient_Groups::all();
        ?>
        <section class="directorist-app-toolkit-tab-panel<?php echo $is_active ? ' is-active' : ''; ?>" data-tab-panel="<?php echo esc_attr( self::TAB ); ?>">
            <div class="directorist-app-toolkit-card">
                <div class="directorist-app-toolkit-card__header">
                    <div>
                        <h2><?php esc_html_e( 'Send App Notification', 'directorist-app-toolkit' ); ?></h2>
                        <p><?php esc_html_e( 'Recipients get an inbox entry. Devices registered to their accounts also receive a push.', 'directorist-app-toolkit' ); ?></p>
                        <?php if ( $error ) : ?>
                            <div class="notice notice-error inline"><p><?php echo esc_html( $error ); ?></p></div>
                        <?php endif; ?>
                        <?php if ( $success ) : ?>
                            <div class="notice notice-success inline"><p><?php echo esc_html( $success ); ?></p></div>
                        <?php endif; ?>
                        <?php if ( $show_status ) : ?>
                            <?php $this->render_status( $job ); ?>
                        <?php endif; ?>
                    </div>
                </div>
                <?php $this->render_form( $job['id'] ?? '', $groups ); ?>
            </div>
            <?php $this->render_groups( $groups ); ?>
            <?php $this->render_history(); ?>
        </section>
        <?php
    }

    private function status_message( $job ) {
        $messages = [
            'queued'      => __( 'Latest send is queued or in progress. Another notification can be queued now.', 'directorist-app-toolkit' ),
            'complete'    => __( 'Latest send finished.', 'directorist-app-toolkit' ),
            'interrupted' => __( 'Latest send was interrupted by a scheduling error.', 'directorist-app-toolkit' ),
        ];

        return $messages[ $job['status'] ];
    }

    private function render_status( $job ) {
        ?>
        <div id="directorist-notification-status" class="notice notice-info inline"
            data-pending="<?php echo 'queued' === $job['status'] ? '1' : '0'; ?>" aria-live="polite">
            <p><strong><?php echo esc_html( $job['title'] ); ?></strong></p>
            <p data-status-message><?php echo esc_html( $this->status_message( $job ) ); ?></p>
        </div>
        <?php
    }

    private function render_form( $previous_id, $groups ) {
        ?>
        <form id="directorist-app-notification-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr( self::SEND_ACTION ); ?>">
            <input type="hidden" name="previous_id" value="<?php echo esc_attr( $previous_id ); ?>">
            <?php wp_nonce_field( self::SEND_ACTION ); ?>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="directorist-notification-title"><?php esc_html_e( 'Title', 'directorist-app-toolkit' ); ?></label></th>
                    <td><input type="text" class="regular-text" id="directorist-notification-title" name="notification_title" required maxlength="120"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="directorist-notification-body"><?php esc_html_e( 'Message', 'directorist-app-toolkit' ); ?></label></th>
                    <td><textarea id="directorist-notification-body" name="notification_body" class="large-text" required maxlength="600" rows="4"></textarea></td>
                </tr>
                <tr>
                    <th scope="row"><label for="directorist-notification-audience"><?php esc_html_e( 'Audience', 'directorist-app-toolkit' ); ?></label></th>
                    <td>
                        <select id="directorist-notification-audience" name="audience" required>
                            <option value=""><?php esc_html_e( 'Choose an audience', 'directorist-app-toolkit' ); ?></option>
                            <option value="all"><?php esc_html_e( 'All users', 'directorist-app-toolkit' ); ?></option>
                            <option value="selected"><?php esc_html_e( 'Selected users', 'directorist-app-toolkit' ); ?></option>
                            <?php if ( $groups ) : ?>
                                <option value="custom_group"><?php esc_html_e( 'Saved group', 'directorist-app-toolkit' ); ?></option>
                            <?php endif; ?>
                            <option value="groups"><?php esc_html_e( 'Groups by WordPress role', 'directorist-app-toolkit' ); ?></option>
                        </select>
                    </td>
                </tr>
                <tr data-notification-audience="selected" hidden>
                    <th scope="row"><label for="directorist-notification-user-search"><?php esc_html_e( 'Find users', 'directorist-app-toolkit' ); ?></label></th>
                    <td><?php $this->render_user_picker( 'directorist-notification-user' ); ?></td>
                </tr>
                <?php if ( $groups ) : ?>
                    <tr data-notification-audience="custom_group" hidden>
                        <th scope="row"><label for="directorist-notification-group"><?php esc_html_e( 'Saved group', 'directorist-app-toolkit' ); ?></label></th>
                        <td>
                            <select id="directorist-notification-group" name="group_id" required disabled>
                                <option value=""><?php esc_html_e( 'Choose a group', 'directorist-app-toolkit' ); ?></option>
                                <?php foreach ( $groups as $group ) : ?>
                                    <option value="<?php echo esc_attr( $group->ID ); ?>"><?php echo esc_html( $group->post_title ); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </td>
                    </tr>
                <?php endif; ?>
                <tr data-notification-audience="groups" hidden>
                    <th scope="row"><?php esc_html_e( 'WordPress roles', 'directorist-app-toolkit' ); ?></th>
                    <td>
                        <fieldset>
                            <legend class="screen-reader-text"><?php esc_html_e( 'WordPress roles', 'directorist-app-toolkit' ); ?></legend>
                            <?php foreach ( wp_roles()->get_names() as $role => $label ) : ?>
                                <label><input type="checkbox" name="roles[]" value="<?php echo esc_attr( $role ); ?>"> <?php echo esc_html( translate_user_role( $label ) ); ?></label><br>
                            <?php endforeach; ?>
                        </fieldset>
                        <p id="directorist-notification-role-feedback" class="description" role="status"></p>
                    </td>
                </tr>
            </table>
            <?php $this->render_preview(); ?>
            <div class="directorist-app-toolkit-card__footer directorist-notification-actions">
                <button class="button" type="button" data-preview-notification><?php esc_html_e( 'Preview', 'directorist-app-toolkit' ); ?></button>
                <button class="button button-primary" type="submit"><?php esc_html_e( 'Send Notification', 'directorist-app-toolkit' ); ?></button>
            </div>
        </form>
        <?php
    }

    private function render_preview() {
        ?>
        <div class="directorist-notification-tools">
            <div class="directorist-notification-preview" data-notification-preview hidden>
                <h3><?php esc_html_e( 'Notification preview', 'directorist-app-toolkit' ); ?></h3>
                <strong data-preview-title></strong>
                <p data-preview-body></p>
                <p class="description" data-preview-audience></p>
            </div>
            <p role="status" data-notification-feedback></p>
        </div>
        <?php
    }

    private function render_groups( $groups ) {
        $id = isset( $_GET['edit_notification_group'] ) && is_string( $_GET['edit_notification_group'] ) ? absint( $_GET['edit_notification_group'] ) : 0;
        $editing = Recipient_Groups::get( $id );
        $members = $editing ? Recipient_Groups::members( $editing->ID ) : [];
        $users = $members ? get_users( [
            'include' => $members,
            'fields'  => [ 'ID', 'display_name', 'user_login' ],
            'orderby' => 'display_name',
        ] ) : [];
        ?>
        <div class="directorist-app-toolkit-card directorist-notification-groups">
            <div class="directorist-app-toolkit-card__header">
                <h2><?php esc_html_e( 'Notification Groups', 'directorist-app-toolkit' ); ?></h2>
            </div>
            <?php if ( $groups ) : ?>
                <div class="directorist-notification-table">
                    <table class="widefat striped">
                        <thead><tr>
                            <th scope="col"><?php esc_html_e( 'Group name', 'directorist-app-toolkit' ); ?></th>
                            <th scope="col"><?php esc_html_e( 'Actions', 'directorist-app-toolkit' ); ?></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ( $groups as $group ) : ?>
                            <tr>
                                <td><?php echo esc_html( $group->post_title ); ?></td>
                                <td>
                                    <div class="directorist-notification-group-actions">
                                        <a class="button" href="<?php echo esc_url( $this->page_url( [ 'edit_notification_group' => $group->ID ] ) ); ?>"><?php esc_html_e( 'Edit', 'directorist-app-toolkit' ); ?></a>
                                        <form method="post" data-delete-notification-group action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                                            <input type="hidden" name="action" value="<?php echo esc_attr( self::DELETE_GROUP_ACTION ); ?>">
                                            <input type="hidden" name="group_id" value="<?php echo esc_attr( $group->ID ); ?>">
                                            <?php wp_nonce_field( self::DELETE_GROUP_ACTION . '_' . $group->ID, 'delete_group_nonce', false ); ?>
                                            <button class="button" type="submit"><?php esc_html_e( 'Remove', 'directorist-app-toolkit' ); ?></button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <form id="directorist-notification-group-form" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <h3 class="directorist-notification-editor-title"><?php
                    echo $editing ? esc_html__( 'Edit Group', 'directorist-app-toolkit' ) : esc_html__( 'Create Group', 'directorist-app-toolkit' );
                ?></h3>
                <input type="hidden" name="action" value="<?php echo esc_attr( self::CREATE_GROUP_ACTION ); ?>">
                <input type="hidden" name="group_id" value="<?php echo esc_attr( $editing->ID ?? 0 ); ?>">
                <?php wp_nonce_field( self::CREATE_GROUP_ACTION, 'save_group_nonce' ); ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="directorist-notification-group-name"><?php esc_html_e( 'Group name', 'directorist-app-toolkit' ); ?></label></th>
                        <td><input type="text" id="directorist-notification-group-name" name="group_name" class="regular-text" value="<?php echo esc_attr( $editing->post_title ?? '' ); ?>" required maxlength="80"></td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="directorist-group-member-search"><?php esc_html_e( 'Members', 'directorist-app-toolkit' ); ?></label></th>
                        <td><?php $this->render_user_picker( 'directorist-group-member', $users ); ?></td>
                    </tr>
                </table>
                <div class="directorist-app-toolkit-card__footer directorist-notification-actions">
                    <?php if ( $editing ) : ?>
                        <a class="button" href="<?php echo esc_url( $this->page_url() ); ?>"><?php esc_html_e( 'Cancel', 'directorist-app-toolkit' ); ?></a>
                    <?php endif; ?>
                    <button class="button button-primary" type="submit"><?php
                        echo $editing ? esc_html__( 'Save Changes', 'directorist-app-toolkit' ) : esc_html__( 'Create Group', 'directorist-app-toolkit' );
                    ?></button>
                </div>
            </form>
        </div>
        <?php
    }

    private function render_history() {
        $per_page = 10;
        $page = isset( $_GET['notification_history_page'] ) && is_string( $_GET['notification_history_page'] ) ? max( 1, absint( $_GET['notification_history_page'] ) ) : 1;
        $offset = min( $page - 1, intdiv( PHP_INT_MAX, $per_page ) ) * $per_page;
        $jobs = Broadcast::history( $per_page + 1, $offset );
        $statuses = [
            'queued'      => __( 'Queued or in progress', 'directorist-app-toolkit' ),
            'complete'    => __( 'Finished', 'directorist-app-toolkit' ),
            'interrupted' => __( 'Interrupted', 'directorist-app-toolkit' ),
        ];
        $headings = [
            __( 'Notification', 'directorist-app-toolkit' ),
            __( 'Queued at', 'directorist-app-toolkit' ),
            __( 'Sent by', 'directorist-app-toolkit' ),
            __( 'Audience', 'directorist-app-toolkit' ),
            __( 'Recipient accounts', 'directorist-app-toolkit' ),
            __( 'Status', 'directorist-app-toolkit' ),
            __( 'Inbox entries', 'directorist-app-toolkit' ),
            __( 'Pushes accepted by Firebase', 'directorist-app-toolkit' ),
            __( 'Inbox errors', 'directorist-app-toolkit' ),
            __( 'Push errors', 'directorist-app-toolkit' ),
        ];
        ?>
        <div class="directorist-app-toolkit-card directorist-notification-groups">
            <div class="directorist-app-toolkit-card__header">
                <h2><?php esc_html_e( 'Send History', 'directorist-app-toolkit' ); ?></h2>
            </div>
            <div class="directorist-notification-table">
                <?php if ( $jobs ) : ?>
                    <table class="widefat striped">
                        <thead><tr>
                            <?php foreach ( $headings as $heading ) : ?>
                                <th scope="col"><?php echo esc_html( $heading ); ?></th>
                            <?php endforeach; ?>
                        </tr></thead>
                        <tbody>
                        <?php foreach ( array_slice( $jobs, 0, $per_page ) as $job ) : ?>
                            <?php
                            $sender = empty( $job['sender_id'] ) ? false : get_userdata( $job['sender_id'] );
                            $queued_at = empty( $job['queued_at'] ) ? '—' : get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $job['queued_at'] ), get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );
                            ?>
                            <tr>
                                <td><?php echo esc_html( $job['title'] ?? '—' ); ?></td>
                                <td><?php echo esc_html( $queued_at ); ?></td>
                                <td><?php echo esc_html( $sender ? $sender->display_name : '—' ); ?></td>
                                <td><?php echo esc_html( $job['audience'] ?? '—' ); ?></td>
                                <td><?php echo isset( $job['recipients'] ) ? esc_html( number_format_i18n( $job['recipients'] ) ) : '—'; ?></td>
                                <td><?php echo esc_html( $statuses[ $job['status'] ?? '' ] ?? '—' ); ?></td>
                                <?php foreach ( [ 'saved', 'accepted', 'save_errors', 'push_errors' ] as $key ) : ?>
                                    <td><?php echo isset( $job[ $key ] ) ? esc_html( number_format_i18n( $job[ $key ] ) ) : '—'; ?></td>
                                <?php endforeach; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php else : ?>
                    <p><?php esc_html_e( 'No sends to show on this page.', 'directorist-app-toolkit' ); ?></p>
                <?php endif; ?>
            </div>
            <?php if ( $page > 1 || count( $jobs ) > $per_page ) : ?>
                <div class="directorist-app-toolkit-card__footer directorist-notification-actions">
                    <?php if ( $page > 1 ) : ?>
                        <a class="button" href="<?php echo esc_url( $this->page_url( [ 'notification_history_page' => $page - 1 ] ) ); ?>"><?php esc_html_e( 'Previous', 'directorist-app-toolkit' ); ?></a>
                    <?php endif; ?>
                    <?php if ( count( $jobs ) > $per_page ) : ?>
                        <a class="button" href="<?php echo esc_url( $this->page_url( [ 'notification_history_page' => $page + 1 ] ) ); ?>"><?php esc_html_e( 'Next', 'directorist-app-toolkit' ); ?></a>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_user_picker( $id, $users = [] ) {
        ?>
        <div data-notification-user-picker>
            <div class="directorist-notification-user-picker">
                <input id="<?php echo esc_attr( $id . '-search' ); ?>" type="search" class="regular-text" autocomplete="off" maxlength="100"
                    role="combobox" aria-autocomplete="list" aria-expanded="false"
                    aria-controls="<?php echo esc_attr( $id . '-results' ); ?>" aria-describedby="<?php echo esc_attr( $id . '-hint' ); ?>">
                <ul id="<?php echo esc_attr( $id . '-results' ); ?>" role="listbox" aria-label="<?php esc_attr_e( 'Matching users', 'directorist-app-toolkit' ); ?>" hidden></ul>
            </div>
            <p id="<?php echo esc_attr( $id . '-hint' ); ?>" class="description"><?php esc_html_e( 'Search by name, username, or email.', 'directorist-app-toolkit' ); ?></p>
            <p data-user-feedback class="description" role="status"></p>
            <ul data-selected-users aria-label="<?php esc_attr_e( 'Selected users', 'directorist-app-toolkit' ); ?>">
                <?php foreach ( $users as $user ) : ?>
                    <li data-user-id="<?php echo esc_attr( $user->ID ); ?>"><?php echo esc_html( $user->display_name . ' (' . $user->user_login . ')' ); ?></li>
                <?php endforeach; ?>
            </ul>
            <input type="hidden" name="recipient_ids" value="<?php echo esc_attr( implode( ',', wp_list_pluck( $users, 'ID' ) ) ); ?>">
        </div>
        <?php
    }

    private function posted_string( $key ) {
        return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
    }
}
