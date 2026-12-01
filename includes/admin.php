<?php

namespace Tickloom\Popups;

use InvalidArgumentException;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Admin {
    private static array $submitted = array();
    private static string $error = '';
    private const SAVE = 'tickloom_popups_save';

    public static function register(): void {
        add_action( 'admin_menu', array( self::class, 'menu' ) );
        add_action( 'admin_post_tickloom_popups_manage', array( self::class, 'manage' ) );
        add_action( 'admin_post_tickloom_popups_preview', array( self::class, 'preview' ) );
        add_action( 'admin_post_tickloom_popups_settings', array( self::class, 'save_settings' ) );
        add_action( 'admin_init', array( self::class, 'privacy' ) );
    }

    private static function url( array $params = array() ): string {
        return add_query_arg( array( 'page' => SLUG ) + $params, admin_url( 'admin.php' ) );
    }

    private static function settings_url(): string {
        return add_query_arg( 'page', SLUG . '-settings', admin_url( 'admin.php' ) );
    }

    public static function menu(): void {
        $screen = add_menu_page( __( 'Tickloom Popups', 'tickloom-popups' ), __( 'Tickloom popups', 'tickloom-popups' ),
            CAPABILITY, SLUG, array( self::class, 'render' ), 'dashicons-format-status' );
        add_submenu_page( SLUG, __( 'Popup settings', 'tickloom-popups' ), __( 'Settings', 'tickloom-popups' ),
            CAPABILITY, SLUG . '-settings', array( self::class, 'settings' ) );
        add_action( 'load-' . $screen, static function (): void {
            if ( self::is_post() ) {
                self::save();
            }
            if ( null !== self::edit_id() && current_user_can( 'upload_files' ) ) {
                wp_enqueue_media();
                wp_enqueue_script( SLUG . '-admin', plugins_url( 'assets/admin.js', FILE ), array( 'media-views', 'wp-i18n' ), VERSION, true );
                wp_set_script_translations( SLUG . '-admin', SLUG, dirname( FILE ) . '/languages' );
            }
        } );
    }

    private static function edit_id(): ?int {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only editor navigation after WordPress checks the screen capability.
        if ( ! isset( $_GET['edit'] ) ) {
            return null;
        }
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Validate a bounded canonical integer.
        $id = is_string( $_GET['edit'] ) ? wp_unslash( $_GET['edit'] ) : '';
        return '0' === $id ? 0 : ( Config::id( $id ) ?: -1 );
    }

    private static function access(): void {
        if ( ! current_user_can( CAPABILITY ) ) {
            wp_die( esc_html__( 'You are not allowed to manage popups.', 'tickloom-popups' ), '', array( 'response' => 403 ) );
        }
    }

    private static function is_post(): bool {
        return isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) );
    }

    private static function post(): void {
        self::access();
        if ( ! self::is_post() ) {
            wp_die( esc_html__( 'Submit the popup form to make changes.', 'tickloom-popups' ), '', array( 'response' => 405 ) );
        }
    }

    /** Read only known scalar fields after the caller has checked its action nonce. */
    private static function input( array $keys ): array {
        $data = array();
        foreach ( $keys as $key ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Every caller verified the nonce before reading the form.
            if ( ! isset( $_POST[ $key ] ) ) {
                continue;
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Bound raw bytes before unslashing and per-field validation.
            if ( ! is_string( $_POST[ $key ] ) || strlen( $_POST[ $key ] ) > 40000 ) {
                throw new InvalidArgumentException( esc_html__( 'A field has an invalid value or exceeds its length limit.', 'tickloom-popups' ) );
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Config validates each field according to type before use.
            $data[ $key ] = wp_unslash( $_POST[ $key ] );
        }
        return $data;
    }

    private static function form_input(): array {
        return self::input( array( 'id', 'revision', 'name', 'status', 'kind', 'public_heading', 'message_html', 'media_id',
            'cta_label', 'cta_url', 'new_tab', 'coupon_code', 'preset', 'size', 'accent', 'schedule', 'start', 'end', 'start_fold', 'end_fold', 'paused',
            'targeting_controls', 'device_mobile', 'device_tablet', 'device_desktop', 'display_scope', 'include_rules', 'exclude_rules',
            'closing_controls', 'close_label', 'hide_close', 'close_after', 'countdown_id' ) );
    }

    private static function identity( array $input, string $key ): int {
        $raw = $input[ $key ] ?? '';
        if ( '0' === $raw ) {
            return 0;
        }
        $id = Config::id( $raw );
        if ( ! $id ) {
            throw new InvalidArgumentException( esc_html__( 'The popup reference is invalid.', 'tickloom-popups' ) );
        }
        return $id;
    }

    private static function save(): void {
        self::post();
        check_admin_referer( self::SAVE );
        try {
            self::$submitted = self::form_input();
            $id = self::identity( self::$submitted, 'id' );
            if ( $id !== self::edit_id() ) {
                throw new InvalidArgumentException( esc_html__( 'The popup reference is invalid.', 'tickloom-popups' ) );
            }
            $revision = self::identity( self::$submitted, 'revision' );
            $name = sanitize_text_field( Config::field( self::$submitted, 'name', 160 ) );
            if ( '' === $name ) {
                throw new InvalidArgumentException( esc_html__( 'Enter a private administrative name.', 'tickloom-popups' ) );
            }
            $status = Config::choice( self::$submitted, 'status', array( 'draft', 'publish' ), 'draft' );
            $id = Repository::save( $id, $revision, $name, $status, self::$submitted );
        } catch ( InvalidArgumentException | RuntimeException $error ) {
            status_header( 422 );
            self::$error = $error->getMessage();
            return;
        }
        wp_safe_redirect( self::url( array( 'edit' => $id, 'saved' => '1' ) ) );
        exit;
    }

    public static function manage(): void {
        self::post();
        check_admin_referer( 'tickloom_popups_manage' );
        try {
            $input = self::input( array( 'id', 'revision', 'operation' ) );
            $id = self::identity( $input, 'id' );
            $revision = self::identity( $input, 'revision' );
            $operation = Config::choice( $input, 'operation', array( 'duplicate', 'trash', 'restore' ), '' );
            $new_id = Repository::manage( $id, $revision, $operation );
        } catch ( InvalidArgumentException | RuntimeException $error ) {
            wp_die( esc_html( $error->getMessage() ), '', array( 'response' => 422, 'back_link' => true ) );
        }
        wp_safe_redirect( self::url( $new_id ? array( 'edit' => $new_id ) : array() ) );
        exit;
    }

    public static function preview(): void {
        self::post();
        check_admin_referer( self::SAVE );
        try {
            $input = self::form_input();
            $id = self::identity( $input, 'id' );
            $post = $id ? Repository::get( $id ) : null;
            if ( $id && ( ! $post || 'trash' === $post->post_status ) ) {
                throw new InvalidArgumentException( esc_html__( 'The popup reference is invalid.', 'tickloom-popups' ) );
            }
            $config = Config::from_form( $input, $id ? Repository::config( $id ) : array() );
        } catch ( InvalidArgumentException $error ) {
            wp_die( esc_html( $error->getMessage() ), '', array( 'response' => 422, 'back_link' => true ) );
        }
        nocache_headers();
        header( 'X-Robots-Tag: noindex' );
        header( "Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src http: https:; frame-ancestors 'self'; base-uri 'none'" );
        Frontend::assets();
        ?>
        <!doctype html>
        <html <?php language_attributes(); ?>>
        <head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?php esc_html_e( 'Unsaved popup preview', 'tickloom-popups' ); ?></title>
        <?php wp_print_styles( array( SLUG ) ); ?></head>
        <body><main>
            <h1><?php esc_html_e( 'Unsaved popup preview', 'tickloom-popups' ); ?></h1>
            <button type="button" class="tickloom-popup-action" data-tickloom-popup-preview><?php esc_html_e( 'Open preview', 'tickloom-popups' ); ?></button>
        </main>
        <?php Frontend::markup( Config::presentation( $config ) ); wp_print_scripts( array( SLUG ) ); ?>
        </body></html>
        <?php
        exit;
    }

    public static function privacy(): void {
        wp_add_privacy_policy_content( 'Tickloom Popups', wpautop( esc_html__(
            'Opening a popup sends its ID, a one-time request token, the page context and the screen size category to this website. The request omits cookies. Tickloom Popups does not record visits, collect submissions or store visitor identifiers. Your hosting service may keep standard access logs.',
            'tickloom-popups'
        ) ) );
    }

    public static function render(): void {
        self::access();
        $id = self::edit_id();
        $post = $id > 0 ? Repository::get( $id ) : null;
        if ( $id && ( ! $post || 'trash' === $post->post_status ) ) {
            wp_die( esc_html__( 'The popup reference is invalid.', 'tickloom-popups' ), '', array( 'response' => 404 ) );
        }
        ?>
        <div class="wrap"><h1><?php esc_html_e( 'Tickloom Popups', 'tickloom-popups' ); ?></h1>
        <?php if ( null === $id ) : ?>
            <p><a class="button button-primary" href="<?php echo esc_url( self::url( array( 'edit' => 0 ) ) ); ?>"><?php esc_html_e( 'Add popup', 'tickloom-popups' ); ?></a></p>
            <?php self::listing(); ?>
        <?php else : ?>
            <p><a href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Back to popups', 'tickloom-popups' ); ?></a></p>
            <?php self::editor( $post ); ?>
        <?php endif; ?>
        </div>
        <?php
    }

    private static function states(): array {
        return array( 'draft' => __( 'Draft', 'tickloom-popups' ), 'publish' => __( 'Published', 'tickloom-popups' ),
            'trash' => __( 'Trash', 'tickloom-popups' ), 'active' => __( 'Active', 'tickloom-popups' ), 'scheduled' => __( 'Scheduled', 'tickloom-popups' ),
            'ended' => __( 'Ended', 'tickloom-popups' ), 'paused' => __( 'Paused', 'tickloom-popups' ), 'unavailable' => __( 'Unavailable', 'tickloom-popups' ) );
    }

    private static function listing(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Read-only pagination and canonical integer validation.
        $page = max( 1, Config::id( isset( $_GET['paged'] ) && is_string( $_GET['paged'] ) ? wp_unslash( $_GET['paged'] ) : '' ) );
        $query = new \WP_Query( array( 'post_type' => Repository::TYPE, 'post_status' => array( 'draft', 'publish', 'trash' ),
            'posts_per_page' => 20, 'paged' => $page, 'update_post_term_cache' => false ) );
        $states = self::states();
        $now = time();
        ?>
        <table class="widefat striped"><thead><tr>
            <th scope="col"><?php esc_html_e( 'Popup name', 'tickloom-popups' ); ?></th>
            <th scope="col"><?php esc_html_e( 'Status', 'tickloom-popups' ); ?></th>
            <th scope="col"><?php esc_html_e( 'Schedule state', 'tickloom-popups' ); ?></th>
            <th scope="col"><?php esc_html_e( 'Actions', 'tickloom-popups' ); ?></th>
        </tr></thead><tbody>
        <?php if ( ! $query->posts ) : ?><tr><td colspan="4"><?php esc_html_e( 'Create your first popup to see it here.', 'tickloom-popups' ); ?></td></tr><?php endif; ?>
        <?php foreach ( $query->posts as $post ) :
            $config = Repository::config( $post->ID );
            $state = $config && 'publish' === $post->post_status ? Schedule::state( $config, $now ) : 'unavailable';
            ?>
            <tr data-popup-id="<?php echo esc_attr( (string) $post->ID ); ?>">
                <th scope="row"><?php echo esc_html( $post->post_title ); ?></th>
                <td><?php echo esc_html( $states[ $post->post_status ] ); ?></td>
                <td><?php echo esc_html( $states[ $state ] ); ?></td>
                <td><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                    <input type="hidden" name="action" value="tickloom_popups_manage">
                    <input type="hidden" name="id" value="<?php echo esc_attr( (string) $post->ID ); ?>">
                    <input type="hidden" name="revision" value="<?php echo esc_attr( (string) ( $config['config_revision'] ?? 0 ) ); ?>">
                    <?php
                    // The list repeats forms, so use a nonce field without a DOM ID.
                    printf( '<input type="hidden" name="_wpnonce" value="%s">', esc_attr( wp_create_nonce( 'tickloom_popups_manage' ) ) );
                    if ( 'trash' === $post->post_status ) :
                        ?>
                        <button class="button button-small" name="operation" value="restore"><?php esc_html_e( 'Restore as draft', 'tickloom-popups' ); ?></button>
                    <?php else : ?>
                        <a class="button button-small" href="<?php echo esc_url( self::url( array( 'edit' => $post->ID ) ) ); ?>"><?php esc_html_e( 'Edit', 'tickloom-popups' ); ?></a>
                        <button class="button button-small" name="operation" value="duplicate"><?php esc_html_e( 'Duplicate', 'tickloom-popups' ); ?></button>
                        <button class="button button-small" name="operation" value="trash"><?php esc_html_e( 'Move to trash', 'tickloom-popups' ); ?></button>
                    <?php endif; ?>
                </form></td>
            </tr>
        <?php endforeach; ?>
        </tbody></table>
        <?php if ( $query->max_num_pages > 1 ) : ?>
            <p>
            <?php if ( $page > 1 ) : ?><a href="<?php echo esc_url( self::url( array( 'paged' => $page - 1 ) ) ); ?>"><?php esc_html_e( 'Previous page', 'tickloom-popups' ); ?></a><?php endif; ?>
            <?php if ( $page < $query->max_num_pages ) : ?><a href="<?php echo esc_url( self::url( array( 'paged' => $page + 1 ) ) ); ?>"><?php esc_html_e( 'Next page', 'tickloom-popups' ); ?></a><?php endif; ?>
            </p>
        <?php endif;
    }

    private static function editor( ?\WP_Post $post ): void {
        $id = $post->ID ?? 0;
        $config = $id ? Repository::config( $id ) : array();
        $saved_schedule = $config['schedule'] ?? array( 'mode' => 'always', 'timezone' => wp_timezone_string(), 'start' => 0, 'end' => 0 );
        list( $start, $start_fold ) = Schedule::form_boundary( $saved_schedule['start'], $saved_schedule['timezone'] );
        list( $end, $end_fold ) = Schedule::form_boundary( $saved_schedule['end'], $saved_schedule['timezone'] );
        $fields = self::$submitted + array(
            'name' => $post->post_title ?? '', 'status' => $post->post_status ?? 'draft', 'schedule' => $saved_schedule['mode'],
            'start' => $start, 'end' => $end, 'start_fold' => $start_fold, 'end_fold' => $end_fold,
            'media_id' => empty( $config['media_id'] ) ? '' : (string) $config['media_id'],
            'revision' => (string) ( $config['config_revision'] ?? 0 ),
            'paused' => self::$submitted ? '' : ( ! empty( $config['paused'] ) ? '1' : '' ),
            'new_tab' => self::$submitted ? '' : ( ! empty( $config['new_tab'] ) ? '1' : '' ),
            'hide_close' => self::$submitted ? '' : ( ! empty( $config['hide_close'] ) ? '1' : '' ),
        ) + $config;
        $value = static fn( string $key, string $default = '' ): string => (string) ( $fields[ $key ] ?? $default );
        $states = self::states();
        $fold = array( '' => __( 'Unambiguous time', 'tickloom-popups' ), 'first' => __( 'First occurrence', 'tickloom-popups' ), 'second' => __( 'Second occurrence', 'tickloom-popups' ) );
        ?>
        <?php if ( self::$error ) : ?>
            <div class="notice notice-error" role="alert"><p><?php echo esc_html( self::$error ); ?></p></div>
        <?php
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only success notice.
        elseif ( isset( $_GET['saved'] ) && '1' === $_GET['saved'] ) : ?>
            <div class="notice notice-success"><p><?php esc_html_e( 'Popup saved.', 'tickloom-popups' ); ?></p></div>
        <?php endif; ?>
        <h2><?php echo esc_html( $id ? __( 'Edit popup', 'tickloom-popups' ) : __( 'New popup', 'tickloom-popups' ) ); ?></h2>
        <form id="tickloom-popup-editor" method="post" action="<?php echo esc_url( self::url( array( 'edit' => $id ) ) ); ?>">
            <?php wp_nonce_field( self::SAVE ); ?>
            <input type="hidden" name="id" value="<?php echo esc_attr( (string) $id ); ?>">
            <input type="hidden" name="revision" value="<?php echo esc_attr( $value( 'revision' ) ); ?>">
            <table class="form-table"><tbody>
                <?php
                self::field( 'name', __( 'Administrative name', 'tickloom-popups' ), $value( 'name' ), 160, 'text', true );
                self::select( 'kind', __( 'Content type', 'tickloom-popups' ), $value( 'kind', 'offer' ), array( 'offer' => __( 'Offer', 'tickloom-popups' ), 'coupon' => __( 'Coupon', 'tickloom-popups' ) ) );
                self::field( 'public_heading', __( 'Public heading', 'tickloom-popups' ), $value( 'public_heading' ), 160, 'text', true );
                ?>
                <tr><th scope="row"><label for="tickloom_popup_message"><?php esc_html_e( 'Message', 'tickloom-popups' ); ?></label></th><td>
                    <?php wp_editor( Config::message( $value( 'message_html' ) ), 'tickloom_popup_message', array(
                        'textarea_name' => 'message_html', 'textarea_rows' => 6, 'media_buttons' => false, 'teeny' => true, 'quicktags' => false,
                        'tinymce' => array( 'toolbar1' => 'bold,italic,bullist,numlist,link,unlink,undo,redo', 'toolbar2' => '' ),
                    ) ); ?>
                </td></tr>
                <tr><th scope="row"><label for="tickloom-popup-media"><?php esc_html_e( 'Image ID', 'tickloom-popups' ); ?></label></th><td>
                    <input id="tickloom-popup-media" name="media_id" inputmode="numeric" value="<?php echo esc_attr( $value( 'media_id' ) ); ?>">
                    <?php if ( current_user_can( 'upload_files' ) ) : ?>
                        <button class="button" type="button" data-tickloom-popup-image><?php esc_html_e( 'Choose image', 'tickloom-popups' ); ?></button>
                    <?php endif; ?>
                    <p class="description"><?php esc_html_e( 'Use a public Media Library image and set its alternative text in the library. Clear the ID to remove the image.', 'tickloom-popups' ); ?></p>
                </td></tr>
                <?php
                self::field( 'coupon_code', __( 'Coupon code', 'tickloom-popups' ), $value( 'coupon_code' ), 128 );
                self::field( 'cta_label', __( 'Button label', 'tickloom-popups' ), $value( 'cta_label' ), 120 );
                self::field( 'cta_url', __( 'Button address', 'tickloom-popups' ), $value( 'cta_url' ), 2048 );
                self::checkbox( 'new_tab', __( 'Open the button link in a new tab', 'tickloom-popups' ), $value( 'new_tab' ) );
                self::select( 'preset', __( 'Layout preset', 'tickloom-popups' ), $value( 'preset', 'simple' ), array( 'simple' => __( 'Simple', 'tickloom-popups' ), 'image' => __( 'Image and text', 'tickloom-popups' ), 'coupon' => __( 'Coupon', 'tickloom-popups' ) ) );
                self::select( 'size', __( 'Size', 'tickloom-popups' ), $value( 'size', 'standard' ), array( 'compact' => __( 'Compact', 'tickloom-popups' ), 'standard' => __( 'Standard', 'tickloom-popups' ), 'wide' => __( 'Wide', 'tickloom-popups' ) ) );
                self::field( 'accent', __( 'Accent color (HEX)', 'tickloom-popups' ), $value( 'accent' ), 7 );
                ?>
            </tbody></table>
            <?php self::targeting( $config ); ?>
            <h2><?php esc_html_e( 'Closing', 'tickloom-popups' ); ?></h2>
            <input type="hidden" name="closing_controls" value="1">
            <table class="form-table"><tbody>
                <?php
                self::field( 'close_label', __( 'Close button label', 'tickloom-popups' ), $value( 'close_label' ), Config::CLOSE_LABEL_LIMIT );
                self::checkbox( 'hide_close', __( 'Hide the close button', 'tickloom-popups' ), $value( 'hide_close' ) );
                ?>
                <tr><th scope="row"><label for="tickloom-popup-close-after"><?php esc_html_e( 'Close after (seconds)', 'tickloom-popups' ); ?></label></th><td>
                    <input type="number" id="tickloom-popup-close-after" name="close_after" min="0" max="<?php echo esc_attr( (string) Config::CLOSE_LIMIT ); ?>"
                        step="1" value="<?php echo esc_attr( $value( 'close_after', '0' ) ); ?>" aria-describedby="tickloom-popup-close-help">
                    <p class="description" id="tickloom-popup-close-help"><?php esc_html_e( 'The delay starts when the offer appears. Use 0 to turn off this delay. Visitors can press Esc or click or tap outside the popup to close it.', 'tickloom-popups' ); ?></p>
                </td></tr>
                <?php
                $timer_id = $value( 'countdown_id' );
                $timers = array( '' => __( 'No linked timer', 'tickloom-popups' ) ) + Countdown::choices( $timer_id );
                if ( '' !== $timer_id && ! isset( $timers[ $timer_id ] ) ) {
                    $timers[ $timer_id ] = sprintf( /* translators: %s: saved timer ID. */ __( 'Unavailable timer (%s)', 'tickloom-popups' ), $timer_id );
                }
                self::select( 'countdown_id', __( 'Close at the end of this Tickloom timer', 'tickloom-popups' ), $timer_id, $timers );
                ?>
            </tbody></table>
            <p class="description"><?php esc_html_e( 'A linked timer closes the popup at its deadline and prevents later openings. If a delay is also set, the earlier event closes it. An unavailable timer is ignored until it is available again.', 'tickloom-popups' ); ?></p>
            <?php if ( ! Countdown::available() ) : ?>
                <p class="description"><?php esc_html_e( 'Activate Tickloom Countdown Timers to choose a timer.', 'tickloom-popups' ); ?></p>
            <?php endif; ?>
            <h2><?php esc_html_e( 'Schedule and status', 'tickloom-popups' ); ?></h2>
            <p><?php echo esc_html( sprintf( /* translators: %s: saved time zone. */ __( 'Time zone %s. Leave a date empty for an open start or end.', 'tickloom-popups' ), $saved_schedule['timezone'] ) ); ?></p>
            <table class="form-table"><tbody>
                <?php
                self::select( 'schedule', __( 'Schedule', 'tickloom-popups' ), $value( 'schedule' ), array( 'always' => __( 'Always', 'tickloom-popups' ), 'range' => __( 'Date range', 'tickloom-popups' ) ) );
                self::field( 'start', __( 'Start', 'tickloom-popups' ), $value( 'start' ), 16, 'datetime-local' );
                self::select( 'start_fold', __( 'If the start occurs twice', 'tickloom-popups' ), $value( 'start_fold' ), $fold );
                self::field( 'end', __( 'End', 'tickloom-popups' ), $value( 'end' ), 16, 'datetime-local' );
                self::select( 'end_fold', __( 'If the end occurs twice', 'tickloom-popups' ), $value( 'end_fold' ), $fold );
                self::select( 'status', __( 'Status', 'tickloom-popups' ), $value( 'status' ), array_intersect_key( $states, array( 'draft' => true, 'publish' => true ) ) );
                self::checkbox( 'paused', __( 'Pause this popup', 'tickloom-popups' ), $value( 'paused' ) );
                ?>
            </tbody></table>
            <p>
                <button class="button button-primary" type="submit"><?php esc_html_e( 'Save popup', 'tickloom-popups' ); ?></button>
                <button class="button" type="submit" name="action" value="tickloom_popups_preview" formnovalidate
                    formaction="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" formtarget="_blank"><?php esc_html_e( 'Preview unsaved popup (new tab)', 'tickloom-popups' ); ?></button>
            </p>
        </form>
        <?php if ( $id ) : ?>
            <h2><?php esc_html_e( 'Embed links', 'tickloom-popups' ); ?></h2>
            <p><?php esc_html_e( 'Use the ID in the Popup button block. Paste the direct link into a Promo Bars button or place the shortcode next to a countdown. Choose a destination that loads Popups.', 'tickloom-popups' ); ?></p>
            <p><label for="tickloom-popup-shortcode"><?php esc_html_e( 'Shortcode', 'tickloom-popups' ); ?></label>
                <input id="tickloom-popup-shortcode" class="large-text code" readonly value="<?php
                    echo esc_attr( '[tickloom_popup_button id="' . $id . '" label="' . __( 'View offer', 'tickloom-popups' ) . '" fallback_url="' . home_url( '/' ) . '"]' );
                ?>"></p>
            <p><label for="tickloom-popup-link"><?php esc_html_e( 'Direct link', 'tickloom-popups' ); ?></label>
                <input id="tickloom-popup-link" class="large-text code" readonly value="<?php echo esc_attr( home_url( '/' ) . '#tickloom-popup-' . $id ); ?>"></p>
        <?php endif;
    }

    private static function targeting( array $config ): void {
        $settings = Targeting::settings( $config );
        $devices = array( 'mobile' => __( 'Mobile', 'tickloom-popups' ), 'tablet' => __( 'Tablet', 'tickloom-popups' ), 'desktop' => __( 'Desktop', 'tickloom-popups' ) );
        ?>
        <h2><?php esc_html_e( 'Display rules', 'tickloom-popups' ); ?></h2>
        <input type="hidden" name="targeting_controls" value="1">
        <table class="form-table"><tbody>
            <tr><th scope="row" id="tickloom-popup-device-label"><?php esc_html_e( 'Devices', 'tickloom-popups' ); ?></th><td>
                <fieldset aria-labelledby="tickloom-popup-device-label">
                    <?php foreach ( $devices as $device => $label ) :
                        $key = 'device_' . $device;
                        $value = self::$submitted ? ( self::$submitted[ $key ] ?? '' ) : ( in_array( $device, $settings['devices'], true ) ? '1' : '' );
                        ?>
                        <label><input type="checkbox" name="<?php echo esc_attr( $key ); ?>" value="1" <?php checked( '1', $value ); ?>> <?php echo esc_html( $label ); ?></label>
                    <?php endforeach; ?>
                </fieldset>
                <p class="description"><?php esc_html_e( 'Device types use viewport width. Leaving all boxes unchecked shows the popup on all devices.', 'tickloom-popups' ); ?></p>
            </td></tr>
            <?php self::select( 'display_scope', __( 'Display on', 'tickloom-popups' ), self::$submitted['display_scope'] ?? $settings['display_scope'], array(
                'site' => __( 'Entire site', 'tickloom-popups' ), 'posts' => __( 'All posts', 'tickloom-popups' ),
                'pages' => __( 'All pages', 'tickloom-popups' ), 'homepage' => __( 'Homepage', 'tickloom-popups' ),
            ) ); ?>
            <?php foreach ( array( 'include_rules' => __( 'Include rules', 'tickloom-popups' ), 'exclude_rules' => __( 'Exclude rules', 'tickloom-popups' ) ) as $key => $label ) : ?>
                <tr><th scope="row"><label for="tickloom-popup-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th><td>
                    <textarea id="tickloom-popup-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>"
                        class="large-text code" rows="3" maxlength="<?php echo esc_attr( (string) Targeting::RULE_LIMIT ); ?>"
                        aria-describedby="tickloom-popup-rules-help"><?php
                            echo esc_textarea( self::$submitted[ $key ] ?? Targeting::rules_text( $settings[ $key ] ) );
                        ?></textarea>
                </td></tr>
            <?php endforeach; ?>
        </tbody></table>
        <p class="description" id="tickloom-popup-rules-help"><?php esc_html_e( 'Use one rule per line, for example 123, exact /offers, or prefix /shop. Includes add exceptions to the selected scope. With Entire site selected, includes limit display to matching entries. Exclusions take precedence.', 'tickloom-popups' ); ?></p>
        <?php
    }

    private static function field( string $key, string $label, string $value, int $max, string $type = 'text', bool $required = false ): void {
        ?>
        <tr><th scope="row"><label for="tickloom-popup-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th><td>
            <input class="regular-text" id="tickloom-popup-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>"
                type="<?php echo esc_attr( $type ); ?>" value="<?php echo esc_attr( $value ); ?>" maxlength="<?php echo esc_attr( (string) $max ); ?>" <?php echo $required ? 'required' : ''; ?>>
        </td></tr>
        <?php
    }

    private static function select( string $key, string $label, string $value, array $choices ): void {
        ?>
        <tr><th scope="row"><label for="tickloom-popup-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label></th><td>
            <select id="tickloom-popup-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>">
                <?php foreach ( $choices as $option => $name ) : ?>
                    <option value="<?php echo esc_attr( $option ); ?>" <?php selected( $value, $option ); ?>><?php echo esc_html( $name ); ?></option>
                <?php endforeach; ?>
            </select>
        </td></tr>
        <?php
    }

    private static function checkbox( string $key, string $label, string $value ): void {
        ?>
        <tr><th scope="row"><?php echo esc_html( $label ); ?></th><td>
            <label><input type="checkbox" name="<?php echo esc_attr( $key ); ?>" value="1" <?php checked( $value, '1' ); ?>> <?php echo esc_html( $label ); ?></label>
        </td></tr>
        <?php
    }

    public static function settings(): void {
        self::access();
        $settings = get_option( SETTINGS, array() );
        ?>
        <div class="wrap"><h1><?php esc_html_e( 'Popup settings', 'tickloom-popups' ); ?></h1>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'tickloom_popups_settings' ); ?>
                <input type="hidden" name="action" value="tickloom_popups_settings">
                <table class="form-table"><tbody>
                    <?php
                    self::select( 'scope', __( 'Load on', 'tickloom-popups' ), $settings['scope'] ?? 'all',
                        array( 'all' => __( 'All public pages', 'tickloom-popups' ), 'selected' => __( 'Selected posts and pages', 'tickloom-popups' ) ) );
                    self::field( 'ids', __( 'Public post or page IDs, separated by commas', 'tickloom-popups' ), implode( ', ', (array) ( $settings['ids'] ?? array() ) ), 4000 );
                    if ( current_user_can( 'manage_options' ) ) {
                        self::checkbox( 'cleanup', __( 'Remove popup data when this plugin is deleted', 'tickloom-popups' ), ! empty( $settings['cleanup'] ) ? '1' : '' );
                    }
                    ?>
                </tbody></table>
                <p><?php esc_html_e( 'When you change where Popups loads, refresh the cached HTML pages affected by the change.', 'tickloom-popups' ); ?></p>
                <?php submit_button(); ?>
            </form>
        </div>
        <?php
    }

    public static function save_settings(): void {
        self::post();
        check_admin_referer( 'tickloom_popups_settings' );
        try {
            $input = self::input( array( 'scope', 'ids', 'cleanup' ) );
            $scope = Config::choice( $input, 'scope', array( 'all', 'selected' ), 'all' );
            $raw = trim( Config::field( $input, 'ids', 4000 ) );
            $ids = array();
            if ( 'selected' === $scope && '' !== $raw ) {
                foreach ( explode( ',', $raw ) as $value ) {
                    $id = Config::id( trim( $value ) );
                    $post = $id ? get_post( $id ) : null;
                    if ( ! $post || ! is_post_publicly_viewable( $post ) || '' !== $post->post_password || ! in_array( $post->post_type, array( 'post', 'page' ), true ) ) {
                        throw new InvalidArgumentException( esc_html__( 'Enter valid IDs of public posts or pages.', 'tickloom-popups' ) );
                    }
                    $ids[] = $id;
                }
            }
            $previous = get_option( SETTINGS, array() );
            $cleanup = current_user_can( 'manage_options' ) ? '1' === Config::choice( $input, 'cleanup', array( '', '1' ), '' ) : true === ( $previous['cleanup'] ?? false );
            update_option( SETTINGS, array( 'scope' => $scope, 'ids' => array_values( array_unique( $ids ) ), 'cleanup' => $cleanup ), false );
        } catch ( InvalidArgumentException $error ) {
            wp_die( esc_html( $error->getMessage() ), '', array( 'response' => 422, 'back_link' => true ) );
        }
        wp_safe_redirect( self::settings_url() );
        exit;
    }
}
