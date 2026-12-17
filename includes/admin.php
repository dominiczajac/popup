<?php

namespace Tickloom\Popups;

use InvalidArgumentException;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/admin-suite.php';
require_once __DIR__ . '/admin-design-preview.php';
require_once __DIR__ . '/presets.php';

final class Admin {
    private static array $submitted = array();
    private static string $error = '';
    private const SAVE = 'tickloom_popups_save';
    private const PRESETS = 'tickloom_popups_presets';

    public static function register(): void {
        Admin_Suite::register_review();
        add_action( 'wp_ajax_' . self::PRESETS, array( self::class, 'preset_request' ) );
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

    private static function troubleshooting_url(): string {
        return add_query_arg( 'page', SLUG . '-troubleshooting', admin_url( 'admin.php' ) );
    }

    public static function menu(): void {
        $screen = add_menu_page( __( 'Tickloom Popups', 'tickloom-popups' ), __( 'Tickloom Popups', 'tickloom-popups' ),
            CAPABILITY, SLUG, array( self::class, 'render' ), 'dashicons-screenoptions' );
        add_submenu_page( SLUG, __( 'Tickloom Popups', 'tickloom-popups' ), __( 'Popups', 'tickloom-popups' ),
            CAPABILITY, SLUG, array( self::class, 'render' ) );
        $settings = add_submenu_page( SLUG, __( 'Popup settings', 'tickloom-popups' ), __( 'Settings', 'tickloom-popups' ),
            CAPABILITY, SLUG . '-settings', array( self::class, 'settings' ) );
        $troubleshooting = add_submenu_page( SLUG, __( 'Troubleshooting', 'tickloom-popups' ), __( 'Troubleshooting', 'tickloom-popups' ),
            CAPABILITY, SLUG . '-troubleshooting', array( self::class, 'troubleshooting' ) );
        add_action( 'load-' . $screen, static function (): void {
            if ( self::is_post() ) {
                self::save();
            }
            wp_enqueue_style( SLUG . '-admin', plugins_url( 'assets/admin.css', FILE ), array(), VERSION );
            $primary = null === self::edit_id();
            Admin_Suite::enqueue_review( $primary );
            if ( ! $primary ) {
                $css_editor = wp_enqueue_code_editor( array(
                    'type' => 'text/css',
                    'codemirror' => array(
                        'lint' => false,
                        'mode' => array( 'name' => 'css', 'inline' => true ),
                        'screenReaderLabel' => __( 'Popup style declarations', 'tickloom-popups' ),
                    ),
                ) );
                if ( $css_editor ) {
                    wp_add_inline_script( 'code-editor',
                        'document.addEventListener("DOMContentLoaded", function () {'
                        . ' const field = document.getElementById("tickloom-popup-css");'
                        . ' if (field) { field.tickloomPopupCodeEditor = wp.codeEditor.initialize(field, ' . wp_json_encode( $css_editor, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . ').codemirror;'
                        . ' field.tickloomPopupCodeEditor.getInputField().setAttribute("aria-describedby", "tickloom-popup-css-help"); }'
                        . ' }, {once: true});'
                    );
                }
                $dependencies = array();
                if ( current_user_can( 'upload_files' ) ) {
                    wp_enqueue_media();
                    $dependencies = array( 'jquery', 'media-editor', 'quicktags' );
                }
                wp_enqueue_script( SLUG . '-admin-tabs', plugins_url( 'assets/admin-tabs.js', FILE ), array(), VERSION, true );
                wp_enqueue_script( SLUG . '-admin', plugins_url( 'assets/admin.js', FILE ), $dependencies, VERSION, true );
                wp_enqueue_script( SLUG . '-admin-presets', plugins_url( 'assets/admin-presets.js', FILE ), array( SLUG . '-admin' ), VERSION, true );
                Design_Preview::assets();
                wp_localize_script( SLUG . '-admin-presets', 'tickloomPopupPresetL10n', array(
                    'nameRequired' => __( 'Enter a preset name.', 'tickloom-popups' ),
                    'removeConfirm' => __( 'Remove this preset?', 'tickloom-popups' ),
                    'saved' => __( 'Preset saved.', 'tickloom-popups' ),
                    'applied' => __( 'Preset applied.', 'tickloom-popups' ),
                    'removed' => __( 'Preset removed.', 'tickloom-popups' ),
                    'requestError' => __( 'The preset request failed. Try again.', 'tickloom-popups' ),
                ) );
                if ( $dependencies ) {
                    wp_localize_script( SLUG . '-admin', 'tickloomPopupImageL10n', array(
                        'add' => __( 'Add image', 'tickloom-popups' ),
                        'title' => __( 'Select a public image', 'tickloom-popups' ),
                        'insert' => __( 'Insert image', 'tickloom-popups' ),
                    ) );
                }
            }
        } );
        foreach ( array( $settings, $troubleshooting ) as $page ) {
            if ( $page ) {
                add_action( 'load-' . $page, static function (): void {
                    wp_enqueue_style( SLUG . '-admin', plugins_url( 'assets/admin.css', FILE ), array(), VERSION );
                } );
            }
        }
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
        return self::input( array_merge(
            array( 'id', 'revision', 'name', 'status', 'message_html', 'lead_controls', 'collect_email', 'lead_consent',
                'statistics_controls', 'measure_popup', 'message_variant', 'custom_css', 'size_mode', 'display_style', 'backdrop_effect', 'schedule', 'weekly_from', 'weekly_to', 'weekly_day_1', 'weekly_day_2', 'weekly_day_3', 'weekly_day_4', 'weekly_day_5', 'weekly_day_6', 'weekly_day_7', 'start', 'end', 'start_fold', 'end_fold', 'paused',
                'targeting_controls', 'device_mobile', 'device_tablet', 'device_desktop', 'display_scope', 'include_rules', 'exclude_rules', 'remove_legacy_page_limit',
                'viewer_role', 'countries', 'cart_controls', 'cart_required', 'cart_product', 'cart_add_product', 'woo_coupon_id', 'mobile_exit',
                'closing_controls', 'close_label', 'hide_close', 'dismissal_controls', 'background_close', 'esc_close', 'close_x', 'close_y',
                'close_after', 'countdown_id', 'shared_timer', 'opening_controls', 'open_after', 'scroll_after',
                'exit_intent', 'view_limit', 'view_period' ),
            Targeting::UTM_KEYS,
            Forms::FIELDS,
            array_keys( Config::COLORS ),
            array_keys( Config::DIMENSIONS )
        ) );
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
            // An editor opened before the update may still submit the old status field.
            $legacy_status = Config::choice( self::$submitted, 'status', array( '', 'draft', 'publish' ), '' );
            if ( 'draft' === $legacy_status || ( '' === $legacy_status && ! isset( self::$submitted['paused'] ) ) ) {
                self::$submitted['paused'] = '1';
            }
            self::$submitted['paused'] ??= '';
            $name = sanitize_text_field( Config::field( self::$submitted, 'name', 160 ) );
            if ( '' === $name ) {
                throw new InvalidArgumentException( esc_html__( 'Enter a popup name.', 'tickloom-popups' ) );
            }
            $id = Repository::save( $id, $revision, $name, 'publish', self::$submitted );
        } catch ( InvalidArgumentException | RuntimeException $error ) {
            status_header( 422 );
            self::$error = $error->getMessage();
            return;
        }
        Admin_Suite::note_publication( $id );
        wp_safe_redirect( self::url( array( 'edit' => $id, 'saved' => '1' ) ) );
        exit;
    }

    public static function preset_request(): void {
        self::post();
        if ( false === check_ajax_referer( self::PRESETS, 'nonce', false ) ) {
            wp_send_json_error( array( 'message' => __( 'Reload the popup editor and try again.', 'tickloom-popups' ) ), 403 );
        }
        try {
            $request = self::input( array( 'preset_operation', 'preset_id' ) );
            $operation = Config::choice( $request, 'preset_operation', array( 'save', 'apply', 'remove' ), '' );
            if ( 'save' === $operation ) {
                $id = Presets::save( self::input( array_merge( array( 'preset_name' ), Presets::fields() ) ) );
                wp_send_json_success( array( 'id' => $id, 'names' => Presets::names() ) );
            }
            $id = Config::field( $request, 'preset_id', 64 );
            if ( ! preg_match( '/\A[a-f0-9]{64}\z/', $id ) ) {
                throw new InvalidArgumentException( esc_html__( 'Choose a saved preset.', 'tickloom-popups' ) );
            }
            if ( 'apply' === $operation ) {
                wp_send_json_success( array( 'fields' => Presets::load( $id ) ) );
            }
            Presets::remove( $id );
            wp_send_json_success( array( 'names' => Presets::names() ) );
        } catch ( InvalidArgumentException | RuntimeException $error ) {
            wp_send_json_error( array( 'message' => html_entity_decode( $error->getMessage(), ENT_QUOTES, 'UTF-8' ) ), 422 );
        }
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
        wp_safe_redirect( self::url( $new_id ? array( 'edit' => $new_id ) : array( 'updated' => '1' ) ) );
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
        $embedded = 'embedded' === Design_Preview::choice( 'tickloom_preview_kind', array( 'tab', 'embedded' ) );
        if ( $embedded ) {
            $clock_nonce = Design_Preview::headers();
            Design_Preview::assets();
            if ( 'b' === Design_Preview::choice( 'tickloom_preview_variant', array( 'a', 'b' ) ) && ! empty( $config['message_variant'] ) ) {
                $config['message_html'] = $config['message_variant'];
            }
        } else {
            nocache_headers();
            header( 'X-Robots-Tag: noindex' );
            header( "Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src http: https:; frame-src 'self'; frame-ancestors 'self'; base-uri 'none'" );
        }
        $presentation = Config::presentation( $config );
        $clocks = array();
        if ( $embedded && str_contains( $presentation['message'], '<iframe' ) ) {
            $tags = new \WP_HTML_Tag_Processor( $presentation['message'] );
            while ( count( $clocks ) < 8 && $tags->next_tag( array( 'tag_name' => 'iframe', 'class_name' => 'tickloom-popup-timer' ) ) ) {
                $src = (string) $tags->get_attribute( 'src' );
                wp_parse_str( (string) wp_parse_url( $src, PHP_URL_QUERY ), $query );
                if ( is_string( $query['ecd'] ?? null ) ) {
                    $clocks[ $src ] ??= Design_Preview::clock( $query['ecd'], $clock_nonce );
                }
            }
        }
        Frontend::assets();
        ?>
        <!doctype html>
        <html <?php language_attributes(); ?>>
        <head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?php esc_html_e( 'Unsaved popup preview', 'tickloom-popups' ); ?></title>
        <?php $embedded ? Design_Preview::print_styles( array( SLUG ) ) : wp_print_styles( array( SLUG ) ); ?></head>
        <body<?php if ( $embedded ) : ?> class="tickloom-preview-document" data-tickloom-preview-document data-preview-clocks="<?php echo esc_attr( wp_json_encode( $clocks ) ); ?>"<?php endif; ?>>
        <?php if ( $embedded ) : ?><header class="tickloom-preview-document-header"><?php esc_html_e( 'Example site header', 'tickloom-popups' ); ?></header><?php endif; ?>
        <main<?php if ( $embedded ) : ?> class="tickloom-preview-document-main"<?php endif; ?>>
            <h1><?php esc_html_e( 'Unsaved popup preview', 'tickloom-popups' ); ?></h1>
            <button type="button" class="tickloom-popup-action" data-tickloom-popup-preview><?php esc_html_e( 'Open preview', 'tickloom-popups' ); ?></button>
        </main>
        <?php
        Frontend::markup( $presentation );
        $embedded ? Design_Preview::print_scripts( array( SLUG ) ) : wp_scripts()->do_items( array( SLUG ) );
        ?>
        </body></html>
        <?php
        exit;
    }

    public static function privacy(): void {
        wp_add_privacy_policy_content( 'Tickloom Popups', wpautop( esc_html__(
            'Opening a popup sends its ID, a one-time request token, the page context and the screen size category to this website. An automatic opening also sends the trigger type, plus the elapsed time for timed openings or the scroll distance for scroll-based openings. Ordinary resolver requests omit cookies. WooCommerce add-to-cart campaigns use the existing WooCommerce session to verify a successful add. A receipt in that session holds the product and variation IDs, is valid for 60 seconds, and is consumed on a matching popup. Expired receipts are removed on the next cart or popup request; an inactive session can retain them until that request or session expiry. If an automatic display limit is enabled, the browser stores timestamps locally for this site and popup. The limit uses timestamps from the last 30 days. Older entries are removed when the browser next checks a limit. The timestamps are not sent to the server. Tickloom Popups does not assign visitor identifiers. Your hosting service may keep standard access logs.',
            'tickloom-popups'
        ) ) . wpautop( esc_html__(
            'If you enable email subscriptions, Tickloom Popups stores the email address, popup, consent statement and submission time on this site. WordPress privacy tools can export or erase local subscriptions. Administrators can configure scheduled local retention and export CSV files. If you connect a webhook, disclose that recipient and handle requests and retention there separately. These tools do not erase past exports or backups.',
            'tickloom-popups'
        ) ) . wpautop( esc_html__(
            'Optional aggregate statistics count popup displays, content link clicks and successful subscriptions. They are stored per popup and variant, with no visitor identifiers, cookies or event histories. In an A/B test, browser session storage keeps the same variant for the current tab.',
            'tickloom-popups'
        ) ) . wpautop( esc_html__(
            'If enabled, the analytics data layer adds popup view, link click, close and successful subscription events with the popup ID and variant to the page. It does not include email addresses. A site-installed tag manager may send these events to third parties, subject to your consent configuration.',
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
        <div class="wrap tickloom-popup-admin">
            <header class="tickloom-popup-admin-header">
                <h1><?php esc_html_e( 'Tickloom Popups', 'tickloom-popups' ); ?></h1>
                <nav aria-label="<?php esc_attr_e( 'Popup navigation', 'tickloom-popups' ); ?>">
                    <?php if ( null !== $id ) : ?>
                        <a href="<?php echo esc_url( self::url() ); ?>"><?php esc_html_e( 'Back to popups', 'tickloom-popups' ); ?></a>
                    <?php endif; ?>
                    <a class="button<?php echo null === $id ? ' button-primary' : ''; ?>" href="<?php echo esc_url( self::url( array( 'edit' => 0 ) ) ); ?>"><?php esc_html_e( 'Add popup', 'tickloom-popups' ); ?></a>
                </nav>
            </header>
            <?php self::page_tabs( 'popups' ); ?>
            <?php if ( null === $id ) : ?>
                <?php Admin_Suite::review(); ?>
                <section class="tickloom-popup-admin-card"><h2><?php esc_html_e( 'Popups', 'tickloom-popups' ); ?></h2><?php self::listing(); ?></section>
                <?php Admin_Suite::review_links(); ?>
            <?php else : ?>
                <?php self::editor( $post ); ?>
            <?php endif; ?>
        </div>
        <?php
    }

    private static function page_tabs( string $current ): void {
        $pages = array(
            'popups' => array( self::url(), __( 'Popups', 'tickloom-popups' ) ),
            'settings' => array( self::settings_url(), __( 'Settings', 'tickloom-popups' ) ),
            'troubleshooting' => array( self::troubleshooting_url(), __( 'Troubleshooting', 'tickloom-popups' ) ),
        );
        ?>
        <nav class="nav-tab-wrapper tickloom-popup-page-tabs" aria-label="<?php esc_attr_e( 'Tickloom Popups sections', 'tickloom-popups' ); ?>">
            <?php foreach ( $pages as $key => list( $url, $label ) ) : ?>
                <a class="<?php echo esc_attr( $key === $current ? 'nav-tab nav-tab-active' : 'nav-tab' ); ?>" href="<?php echo esc_url( $url ); ?>"<?php if ( $key === $current ) : ?> aria-current="page"<?php endif; ?>><?php echo esc_html( $label ); ?></a>
            <?php endforeach; ?>
        </nav>
        <?php
    }

    public static function troubleshooting(): void {
        self::access();
        require_once __DIR__ . '/troubleshooting.php';
        ?>
        <div class="wrap tickloom-popup-admin">
            <header class="tickloom-popup-admin-header"><h1><?php esc_html_e( 'Troubleshooting', 'tickloom-popups' ); ?></h1></header>
            <?php self::page_tabs( 'troubleshooting' ); ?>
            <?php Troubleshooting::guide(); ?>
        </div>
        <?php
    }

    private static function states(): array {
        return array( 'trash' => __( 'Trash', 'tickloom-popups' ), 'active' => __( 'Active', 'tickloom-popups' ), 'scheduled' => __( 'Scheduled', 'tickloom-popups' ),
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
            <th scope="col"><?php esc_html_e( 'Actions', 'tickloom-popups' ); ?></th>
        </tr></thead><tbody>
        <?php if ( ! $query->posts ) : ?><tr><td colspan="3"><?php esc_html_e( 'Create your first popup to see it here.', 'tickloom-popups' ); ?></td></tr><?php endif; ?>
        <?php foreach ( $query->posts as $post ) :
            $config = Repository::config( $post->ID );
            $state = match ( $post->post_status ) {
                'trash' => 'trash',
                'draft' => 'paused',
                default => $config ? Schedule::state( $config, $now ) : 'unavailable',
            };
            ?>
            <tr data-popup-id="<?php echo esc_attr( (string) $post->ID ); ?>">
                <th scope="row"><?php echo esc_html( $post->post_title ); ?></th>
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
                        <button class="button button-small" name="operation" value="restore"><?php esc_html_e( 'Restore paused', 'tickloom-popups' ); ?></button>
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
        $schedule = $config['schedule'] ?? array( 'mode' => 'always', 'timezone' => wp_timezone_string(), 'start' => 0, 'end' => 0 );
        list( $start, $start_fold ) = Schedule::form_boundary( $schedule['start'], $schedule['timezone'] );
        list( $end, $end_fold ) = Schedule::form_boundary( $schedule['end'], $schedule['timezone'] );
        $weekly = $schedule['weekly'] ?? array();
        $day_values = array();
        foreach ( $weekly['days'] ?? array() as $day ) {
            $day_values[ 'weekly_day_' . $day ] = self::$submitted ? '' : '1';
        }
        $fields = self::$submitted + $day_values + array(
            'weekly_from' => $weekly['from'] ?? '', 'weekly_to' => $weekly['to'] ?? '',
            'name' => $post->post_title ?? '', 'schedule' => $schedule['mode'],
            'custom_css' => Custom_CSS::text( $config['custom_css'] ?? array() ),
            'start' => $start, 'end' => $end, 'start_fold' => $start_fold, 'end_fold' => $end_fold,
            'revision' => (string) ( $config['config_revision'] ?? 0 ),
            'paused' => ! empty( $config['paused'] ) || 'draft' === ( $post->post_status ?? '' ) ? '1' : '',
            'exit_intent' => self::$submitted ? '' : ( ! empty( $config['exit_intent'] ) ? '1' : '' ),
            'mobile_exit' => self::$submitted ? '' : ( ! empty( $config['mobile_exit'] ) ? '1' : '' ),
            'collect_email' => ! isset( self::$submitted['lead_controls'] ) && ! empty( $config['collect_email'] ) ? '1' : '',
            'measure_popup' => ! isset( self::$submitted['statistics_controls'] ) && ! empty( $config['measure_popup'] ) ? '1' : '',
            'hide_close' => self::$submitted ? '' : ( ! empty( $config['hide_close'] ) ? '1' : '' ),
            'background_close' => ! isset( self::$submitted['dismissal_controls'] ) && ( $config['background_close'] ?? true ) ? '1' : '',
            'esc_close' => ! isset( self::$submitted['dismissal_controls'] ) && ( $config['esc_close'] ?? true ) ? '1' : '',
        ) + $config;
        $value = static fn( string $key, string $default = '' ): string => (string) ( $fields[ $key ] ?? $default );
        ?>
        <?php if ( self::$error ) : ?>
            <div class="notice notice-error" role="alert"><p><?php echo esc_html( self::$error ); ?></p></div>
        <?php
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only success notice.
        elseif ( isset( $_GET['saved'] ) && '1' === $_GET['saved'] ) : ?>
            <div class="notice notice-success"><p><?php esc_html_e( 'Popup saved.', 'tickloom-popups' ); ?></p></div>
        <?php endif; ?>
        <div class="tickloom-popup-admin-grid">
            <form id="tickloom-popup-editor" method="post" action="<?php echo esc_url( self::url( array( 'edit' => $id ) ) ); ?>">
                <?php wp_nonce_field( self::SAVE ); ?>
                <input type="hidden" name="id" value="<?php echo esc_attr( (string) $id ); ?>">
                <input type="hidden" name="revision" value="<?php echo esc_attr( $value( 'revision' ) ); ?>">
                <?php self::preset_picker(); ?>
                <?php Admin_Suite::tabs( array(
                    'tickloom-panel-general' => __( 'General', 'tickloom-popups' ),
                    'tickloom-panel-appearance' => __( 'Appearance', 'tickloom-popups' ),
                    'tickloom-panel-rules' => __( 'Display rules', 'tickloom-popups' ),
                    'tickloom-panel-schedule' => __( 'Schedule', 'tickloom-popups' ),
                    'tickloom-panel-integrations' => __( 'Integrations', 'tickloom-popups' ),
                    'tickloom-panel-results' => __( 'A/B Test', 'tickloom-popups' ),
                    'tickloom-panel-woocommerce' => __( 'WooCommerce', 'tickloom-popups' ),
                ) ); ?>
                <div id="tickloom-panel-general" data-tickloom-panel>
                <section class="tickloom-popup-admin-card">
                    <h2><?php echo esc_html( $id ? __( 'Edit popup', 'tickloom-popups' ) : __( 'New popup', 'tickloom-popups' ) ); ?></h2>
                    <?php self::field( 'name', __( 'Popup name', 'tickloom-popups' ), $value( 'name' ), 160, 'text', true ); ?>
                    <p class="description"><?php esc_html_e( 'The name appears only in the administration area.', 'tickloom-popups' ); ?></p>
                    <p><label for="tickloom_popup_message"><?php esc_html_e( 'Content', 'tickloom-popups' ); ?></label></p>
                    <?php self::content_editor( $value( 'message_html' ) ); ?>
                </section>
                </div>
                <div id="tickloom-panel-appearance" data-tickloom-panel>
                <?php self::appearance( $value ); ?>
                </div>
                <div id="tickloom-panel-rules" data-tickloom-panel>
                <section class="tickloom-popup-admin-card">
                    <h2><?php esc_html_e( 'Opening', 'tickloom-popups' ); ?></h2>
                    <input type="hidden" name="opening_controls" value="1">
                    <div class="tickloom-popup-fields">
                        <?php
                        self::number( 'open_after', __( 'Open after (seconds)', 'tickloom-popups' ), $value, Config::OPEN_LIMIT );
                        self::number( 'scroll_after', __( 'Open after scrolling (px)', 'tickloom-popups' ), $value, Config::SCROLL_LIMIT );
                        ?>
                    </div>
                    <p class="description"><?php esc_html_e( 'The delay starts when the page loads. Scroll distance is measured from the top of the page. Enter 0 to disable either trigger.', 'tickloom-popups' ); ?></p>
                    <?php self::checkbox( 'exit_intent', __( 'Open on exit intent', 'tickloom-popups' ), $value( 'exit_intent' ) ); ?>
                    <?php self::checkbox( 'mobile_exit', __( 'Open on mobile exit intent', 'tickloom-popups' ), $value( 'mobile_exit' ) ); ?>
                    <?php if ( Forms::signups_available() ) : ?>
                        <input type="hidden" name="subscriber_controls" value="1">
                        <?php self::checkbox( 'hide_for_subscribers', __( 'Skip automatic opening for subscribers in this browser', 'tickloom-popups' ), isset( self::$submitted['subscriber_controls'] ) ? ( self::$submitted['hide_for_subscribers'] ?? '' ) : ( ! empty( $config['hide_for_subscribers'] ) ? '1' : '' ) ); ?>
                    <?php endif; ?>
                    <p class="description"><?php esc_html_e( 'Mobile exit intent uses a quick upward scroll after reading further down the page. It does not intercept the browser’s Back button.', 'tickloom-popups' ); ?></p>
                    <p class="description"><?php esc_html_e( 'Exit intent detects a mouse leaving through the top of the browser viewport. The first trigger to show a popup wins. Automatic opening is limited to once per page visit.', 'tickloom-popups' ); ?></p>
                    <div class="tickloom-popup-fields">
                        <?php
                        self::number( 'view_limit', __( 'Automatic display limit', 'tickloom-popups' ), $value, Config::VIEW_LIMIT );
                        self::select( 'view_period', __( 'Limit period', 'tickloom-popups' ), $value( 'view_period', 'week' ), array(
                            'day' => __( 'Day', 'tickloom-popups' ),
                            'week' => __( 'Week', 'tickloom-popups' ),
                            'month' => __( 'Month', 'tickloom-popups' ),
                        ) );
                        ?>
                    </div>
                    <p class="description"><?php esc_html_e( 'Use 0 for no extra limit. The limit counts automatic openings in this browser over the previous 24 hours, 7 days or 30 days. Manual opening is separate.', 'tickloom-popups' ); ?></p>
                </section>
                <?php self::targeting( $config ); ?>
                </div>
                <div id="tickloom-panel-schedule" data-tickloom-panel>
                    <?php self::schedule( $value, $schedule['timezone'] ); ?>
                </div>
                <div id="tickloom-panel-integrations" data-tickloom-panel>
                    <section class="tickloom-popup-admin-card"><h2><?php esc_html_e( 'Integrations', 'tickloom-popups' ); ?></h2>
                        <?php
                        $timer_id = $value( 'countdown_id' );
                        $timers = array( '' => __( 'No linked timer', 'tickloom-popups' ) ) + Countdown::choices( $timer_id );
                        if ( '' !== $timer_id && ! isset( $timers[ $timer_id ] ) ) {
                            $timers[ $timer_id ] = sprintf( /* translators: %s: saved timer ID. */ __( 'Unavailable timer (%s)', 'tickloom-popups' ), $timer_id );
                        }
                        self::select( 'countdown_id', __( 'Close at the end of this Tickloom timer', 'tickloom-popups' ), $timer_id, $timers );
                        ?>
                        <p class="description"><?php esc_html_e( 'A linked timer closes the popup at its deadline and prevents later openings. If a delay is also set, the earlier event closes it.', 'tickloom-popups' ); ?></p>
                        <?php if ( is_callable( array( '\\Email_Countdown_Timer_Campaign', 'deadline' ) ) || '1' === $value( 'shared_timer' ) ) : ?>
                            <input type="hidden" name="shared_timer" value="">
                            <?php self::checkbox( 'shared_timer', __( 'Require the shared campaign deadline', 'tickloom-popups' ), $value( 'shared_timer' ) ); ?>
                            <p class="description"><?php esc_html_e( 'Use a fixed deadline. With this enabled, the offer stays hidden if the timer is archived, removed or unavailable.', 'tickloom-popups' ); ?></p>
                        <?php endif; ?>
                        <?php if ( ! Countdown::available() ) : ?>
                            <p class="description"><?php esc_html_e( 'Activate Tickloom Countdown Timers to choose a timer.', 'tickloom-popups' ); ?></p>
                        <?php endif; ?>
                    </section>
                <section class="tickloom-popup-admin-card">
                    <h2><?php esc_html_e( 'Email subscriptions', 'tickloom-popups' ); ?></h2>
                    <input type="hidden" name="lead_controls" value="1">
                    <?php self::checkbox( 'collect_email', __( 'Collect email addresses with this popup', 'tickloom-popups' ), $value( 'collect_email' ) ); ?>
                    <?php self::field( 'lead_consent', __( 'Consent statement', 'tickloom-popups' ), $value( 'lead_consent' ), 600 ); ?>
                    <p class="description"><?php esc_html_e( 'Describe what visitors will receive. They must actively accept this statement to subscribe.', 'tickloom-popups' ); ?></p>
                </section>
                <section class="tickloom-popup-admin-card"><?php Forms::fields( $config['external_form'] ?? array(), self::$submitted ?? array() ); ?></section>
                </div>
                <div id="tickloom-panel-results" data-tickloom-panel>
                <section class="tickloom-popup-admin-card">
                    <h2><?php esc_html_e( 'Statistics and A/B test', 'tickloom-popups' ); ?></h2>
                    <input type="hidden" name="statistics_controls" value="1">
                    <?php self::checkbox( 'measure_popup', __( 'Count popup displays, link clicks and subscriptions', 'tickloom-popups' ), $value( 'measure_popup' ) ); ?>
                    <p><label for="tickloom-popup-variant"><?php esc_html_e( 'Variant B creative (optional)', 'tickloom-popups' ); ?></label></p>
                    <?php wp_editor( $value( 'message_variant' ), 'tickloom-popup-variant', array( 'textarea_name' => 'message_variant', 'textarea_rows' => 5, 'media_buttons' => true, 'teeny' => true ) ); ?>
                    <p class="description"><?php esc_html_e( 'Try a different headline, link or image. Both variants use the same targeting and schedule.', 'tickloom-popups' ); ?></p>
                    <p class="description"><?php esc_html_e( 'Leave blank to count the main popup only. With statistics on, variant B is shown to roughly half of visitors. Changing the content starts a new set of counts.', 'tickloom-popups' ); ?></p>
                    <?php if ( $id && ! empty( $config['measure_popup'] ) ) : ?>
                        <?php self::statistics_summary( $id, $config ); ?>
                    <?php endif; ?>
                </section>
                </div>
                <div id="tickloom-panel-woocommerce" data-tickloom-panel>
                    <?php self::woocommerce( $config, $value ); ?>
                </div>
                <div class="tickloom-popup-preset-actions">
                    <button class="button button-primary" type="submit"><?php esc_html_e( 'Save popup', 'tickloom-popups' ); ?></button>
                    <div class="tickloom-popup-preset-actions" data-tickloom-popup-preset-save hidden>
                        <button class="button" type="button" id="tickloom-popup-save-preset"><?php esc_html_e( 'Save as preset', 'tickloom-popups' ); ?></button>
                        <label for="tickloom-popup-preset-name"><?php esc_html_e( 'Preset name', 'tickloom-popups' ); ?></label>
                        <input type="text" id="tickloom-popup-preset-name" maxlength="<?php echo esc_attr( (string) Presets::NAME_LIMIT ); ?>">
                    </div>
                </div>
            </form>
            <aside>
                <section class="tickloom-popup-admin-card">
                    <?php Design_Preview::panel( 'tickloom-popup-editor', array( array( 'action', 'tickloom_popups_preview' ), array( 'tickloom_preview_kind', 'embedded' ) ), array(
                        'tickloom_preview_variant' => array( __( 'Variant', 'tickloom-popups' ), array(
                            'a' => __( 'Variant A', 'tickloom-popups' ),
                            'b' => __( 'Variant B', 'tickloom-popups' ),
                        ) ),
                    ) ); ?>
                    <p class="description"><?php esc_html_e( 'The live preview opens on an example page and loads images from this site. Use the separate tab to check external images.', 'tickloom-popups' ); ?></p>
                    <button class="button" type="submit" form="tickloom-popup-editor" name="action" value="tickloom_popups_preview" formnovalidate
                        formaction="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" formtarget="_blank"><?php esc_html_e( 'Preview unsaved popup (new tab)', 'tickloom-popups' ); ?></button>
                </section>
                <?php Admin_Suite::companions(); ?>
                <?php if ( $id ) : ?>
                    <section class="tickloom-popup-admin-card">
                        <h2><?php esc_html_e( 'Embed codes', 'tickloom-popups' ); ?></h2>
                        <p><?php esc_html_e( 'Use the ID in the Popup button block. Paste the direct link into a Promo Bars button or place the shortcode next to a countdown. Choose a destination that loads Popups.', 'tickloom-popups' ); ?></p>
                        <p><label for="tickloom-popup-shortcode"><?php esc_html_e( 'Shortcode', 'tickloom-popups' ); ?></label>
                            <input id="tickloom-popup-shortcode" class="large-text code" readonly value="<?php
                                echo esc_attr( '[tickloom_popup_button id="' . $id . '" label="' . __( 'Open popup', 'tickloom-popups' ) . '" fallback_url="' . home_url( '/' ) . '"]' );
                            ?>"></p>
                        <p><label for="tickloom-popup-link"><?php esc_html_e( 'Direct link', 'tickloom-popups' ); ?></label>
                            <input id="tickloom-popup-link" class="large-text code" readonly value="<?php echo esc_attr( home_url( '/' ) . '#tickloom-popup-' . $id ); ?>"></p>
                    </section>
                <?php endif; ?>
            </aside>
        </div>
        <?php
    }

    private static function statistics_summary( int $id, array $config ): void {
        $rows = Statistics::totals( $id, $config );
        ?>
        <table class="widefat striped">
            <thead><tr>
                <th scope="col"><?php esc_html_e( 'Variant', 'tickloom-popups' ); ?></th>
                <th scope="col"><?php esc_html_e( 'Displays', 'tickloom-popups' ); ?></th>
                <th scope="col"><?php esc_html_e( 'Link clicks', 'tickloom-popups' ); ?></th>
                <th scope="col"><?php esc_html_e( 'Subscriptions', 'tickloom-popups' ); ?></th>
            </tr></thead>
            <tbody>
                <?php foreach ( $rows as $variant => $counts ) : ?>
                    <?php if ( 'b' === $variant && empty( $config['message_variant'] ) ) continue; ?>
                    <tr><th scope="row"><?php echo esc_html( strtoupper( $variant ) ); ?></th>
                        <?php foreach ( Statistics::EVENTS as $event ) : ?>
                            <td><?php echo esc_html( number_format_i18n( (int) ( $counts[ $event ] ?? 0 ) ) ); ?></td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    private static function preset_picker(): void {
        ?>
        <section class="tickloom-popup-admin-card" data-tickloom-popup-presets hidden
            data-endpoint="<?php echo esc_url( admin_url( 'admin-ajax.php' ) ); ?>"
            data-nonce="<?php echo esc_attr( wp_create_nonce( self::PRESETS ) ); ?>"
            data-fields="<?php echo esc_attr( wp_json_encode( Presets::fields() ) ); ?>">
            <h2><?php esc_html_e( 'Custom presets', 'tickloom-popups' ); ?></h2>
            <div class="tickloom-popup-preset-actions">
                <label for="tickloom-popup-preset"><?php esc_html_e( 'Saved preset', 'tickloom-popups' ); ?></label>
                <select id="tickloom-popup-preset">
                    <option value=""><?php esc_html_e( 'Choose a preset', 'tickloom-popups' ); ?></option>
                    <?php foreach ( Presets::names() as $id => $name ) : ?>
                        <option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $name ); ?></option>
                    <?php endforeach; ?>
                </select>
                <button class="button" type="button" id="tickloom-popup-apply-preset"><?php esc_html_e( 'Apply preset', 'tickloom-popups' ); ?></button>
                <button class="button" type="button" id="tickloom-popup-remove-preset"><?php esc_html_e( 'Remove preset', 'tickloom-popups' ); ?></button>
            </div>
            <p class="description"><?php esc_html_e( 'Save the current look and main content as a preset without saving the popup. Applying one replaces only those fields. Timer shortcodes, rules, schedules and integrations are not copied.', 'tickloom-popups' ); ?></p>
            <p id="tickloom-popup-preset-status" role="status" aria-live="polite"></p>
        </section>
        <?php
    }

    private static function content_editor( string $message ): void {
        $image = current_user_can( 'upload_files' ) ? ',tickloom_popup_image' : '';
        wp_editor( Config::message( $message ), 'tickloom_popup_message', array(
            'textarea_name' => 'message_html', 'textarea_rows' => 7, 'media_buttons' => false,
            'tinymce' => array(
                'toolbar1' => 'formatselect,bold,italic,bullist,numlist,link,unlink' . $image . ',undo,redo',
                'toolbar2' => '', 'block_formats' => 'Paragraph=p;Heading 2=h2;Heading 3=h3;Heading 4=h4;Quote=blockquote',
                'valid_elements' => 'p,br,strong,b,em,i,h2,h3,h4,blockquote,ul,ol,li,a[href],img[class|src|alt|width|height]',
            ),
            'quicktags' => array( 'buttons' => 'strong,em,link,ul,ol,li,block,close' . $image ),
        ) );
        if ( Countdown::available() ) {
            ?>
            <p class="description"><?php esc_html_e( 'Paste a Tickloom Countdown Timers shortcode into the content to show a live timer.', 'tickloom-popups' ); ?></p>
            <?php
        }
    }

    private static function appearance( callable $value ): void {
        ?>
        <section class="tickloom-popup-admin-card">
            <h2><?php esc_html_e( 'Appearance', 'tickloom-popups' ); ?></h2>
            <?php self::select( 'display_style', __( 'Display style', 'tickloom-popups' ), $value( 'display_style', 'modal' ), array(
                'modal' => __( 'Centered popup', 'tickloom-popups' ),
                'panel' => __( 'Compact corner panel', 'tickloom-popups' ),
            ) ); ?>
            <p class="description"><?php esc_html_e( 'A compact panel keeps the page usable and has a close button. On small screens it appears in the content so it does not cover navigation. Visitors can open it again after closing it.', 'tickloom-popups' ); ?></p>
            <h3><?php esc_html_e( 'Colors', 'tickloom-popups' ); ?></h3>
            <div class="tickloom-popup-fields">
                <?php
                $labels = array(
                    'background' => __( 'Background color', 'tickloom-popups' ),
                    'border' => __( 'Border color', 'tickloom-popups' ),
                );
                foreach ( $labels as $key => $label ) {
                    self::color_picker( $key, $label, $value( $key, Config::COLORS[ $key ] ) );
                }
                ?>
            </div>
            <h3><?php esc_html_e( 'Backdrop', 'tickloom-popups' ); ?></h3>
            <?php self::select( 'backdrop_effect', __( 'Backdrop effect', 'tickloom-popups' ), $value( 'backdrop_effect', 'color' ), array(
                'color' => __( 'Dim with a color', 'tickloom-popups' ), 'blur' => __( 'Blur the page', 'tickloom-popups' ),
            ) ); ?>
            <div class="tickloom-popup-fields" data-tickloom-backdrop="color">
                <?php
                self::color_picker( 'backdrop', __( 'Backdrop color', 'tickloom-popups' ), $value( 'backdrop', Config::COLORS['backdrop'] ) );
                self::number( 'backdrop_opacity', __( 'Backdrop opacity (%)', 'tickloom-popups' ), $value );
                ?>
            </div>
            <div class="tickloom-popup-fields" data-tickloom-backdrop="blur">
                <?php self::number( 'backdrop_blur', __( 'Backdrop blur (px)', 'tickloom-popups' ), $value ); ?>
            </div>
            <h3><?php esc_html_e( 'Size', 'tickloom-popups' ); ?></h3>
            <div data-tickloom-size>
                <?php self::select( 'size_mode', __( 'Size mode', 'tickloom-popups' ), $value( 'size_mode', 'auto' ), array(
                    'auto' => __( 'Auto (fit to content)', 'tickloom-popups' ), 'fixed' => __( 'Custom (pixels)', 'tickloom-popups' ),
                ) ); ?>
                <div class="tickloom-popup-fields" data-tickloom-fixed>
                    <?php
                    self::number( 'width', __( 'Width (px)', 'tickloom-popups' ), $value );
                    self::number( 'height', __( 'Height (px)', 'tickloom-popups' ), $value );
                    ?>
                </div>
                <p class="description"><?php esc_html_e( 'Auto uses the image width or fits the text. Custom dimensions include padding and border. Set height to 0 to fit the content. The popup adapts to smaller screens.', 'tickloom-popups' ); ?></p>
                <div class="tickloom-popup-fields">
                    <?php
                    self::number( 'padding', __( 'Padding (px)', 'tickloom-popups' ), $value );
                    self::number( 'border_radius', __( 'Corner radius (px)', 'tickloom-popups' ), $value );
                    ?>
                </div>
            </div>
            <h3 id="tickloom-popup-close-title"><?php esc_html_e( 'Close button', 'tickloom-popups' ); ?></h3>
            <input type="hidden" name="closing_controls" value="1">
            <input type="hidden" name="dismissal_controls" value="1">
            <div class="tickloom-popup-fields" role="group" aria-labelledby="tickloom-popup-close-title">
                <?php
                self::field( 'close_label', __( 'Close button label', 'tickloom-popups' ), $value( 'close_label' ), Config::CLOSE_LABEL_LIMIT );
                self::checkbox( 'hide_close', __( 'Hide close button', 'tickloom-popups' ), $value( 'hide_close' ) );
                self::select( 'close_x', __( 'Close button horizontal position', 'tickloom-popups' ), $value( 'close_x', 'right' ), array(
                    'left' => __( 'Left', 'tickloom-popups' ), 'center' => __( 'Center', 'tickloom-popups' ), 'right' => __( 'Right', 'tickloom-popups' ),
                ) );
                self::select( 'close_y', __( 'Close button vertical position', 'tickloom-popups' ), $value( 'close_y', 'top' ), array(
                    'top' => __( 'Top', 'tickloom-popups' ), 'bottom' => __( 'Bottom', 'tickloom-popups' ),
                ) );
                $close_colors = array(
                    'close_background' => __( 'Close button background', 'tickloom-popups' ),
                    'close_color' => __( 'Close button text color', 'tickloom-popups' ),
                    'close_border_color' => __( 'Close button border color', 'tickloom-popups' ),
                );
                foreach ( $close_colors as $key => $label ) {
                    self::color_picker( $key, $label, $value( $key, Config::COLORS[ $key ] ) );
                }
                self::number( 'close_border_width', __( 'Close button border width (px)', 'tickloom-popups' ), $value );
                self::number( 'close_background_opacity', __( 'Close button background opacity (%)', 'tickloom-popups' ), $value );
                self::checkbox( 'background_close', __( 'Background close', 'tickloom-popups' ), $value( 'background_close' ) );
                self::checkbox( 'esc_close', __( 'Esc close', 'tickloom-popups' ), $value( 'esc_close' ) );
                self::number( 'close_after', __( 'Close after (seconds)', 'tickloom-popups' ), $value );
                ?>
            </div>
            <p class="description"><?php esc_html_e( 'Background close lets visitors close the popup by clicking or tapping outside it. Use 0 to turn off the closing delay.', 'tickloom-popups' ); ?></p>
            <p class="description"><?php esc_html_e( 'The close button stays available when both the Esc key and automatic closing are unavailable.', 'tickloom-popups' ); ?></p>
            <h3><?php esc_html_e( 'Custom CSS', 'tickloom-popups' ); ?></h3>
            <label for="tickloom-popup-css"><?php esc_html_e( 'Popup style declarations', 'tickloom-popups' ); ?></label>
            <textarea id="tickloom-popup-css" name="custom_css" class="large-text code" dir="ltr" rows="5"
                maxlength="<?php echo esc_attr( (string) Custom_CSS::LIMIT ); ?>" aria-describedby="tickloom-popup-css-help"><?php
                    echo esc_textarea( $value( 'custom_css' ) );
                ?></textarea>
            <p id="tickloom-popup-css-help" class="description">
                <strong><?php esc_html_e( 'Custom CSS overrides the corresponding appearance settings for this popup.', 'tickloom-popups' ); ?></strong>
                <?php esc_html_e( 'Enter one supported declaration per line.', 'tickloom-popups' ); ?>
                <code>border-radius: 12px;</code><br>
                <code><?php echo esc_html( implode( ', ', Custom_CSS::properties() ) ); ?></code>
            </p>
        </section>
        <?php
    }

    private static function targeting( array $config ): void {
        $settings = Targeting::settings( $config );
        $devices = array( 'mobile' => __( 'Mobile', 'tickloom-popups' ), 'tablet' => __( 'Tablet', 'tickloom-popups' ), 'desktop' => __( 'Desktop', 'tickloom-popups' ) );
        ?>
        <section class="tickloom-popup-admin-card">
            <h2><?php esc_html_e( 'Display rules', 'tickloom-popups' ); ?></h2>
            <input type="hidden" name="targeting_controls" value="1">
            <?php self::select( 'display_scope', __( 'Display on', 'tickloom-popups' ), self::$submitted['display_scope'] ?? $settings['display_scope'], array(
                'site' => __( 'Entire site', 'tickloom-popups' ), 'posts' => __( 'All posts', 'tickloom-popups' ),
                'pages' => __( 'All pages', 'tickloom-popups' ), 'homepage' => __( 'Homepage', 'tickloom-popups' ),
            ) ); ?>
            <?php foreach ( array( 'include_rules' => __( 'Include rules', 'tickloom-popups' ), 'exclude_rules' => __( 'Exclude rules', 'tickloom-popups' ) ) as $key => $label ) : ?>
                <p><label class="tickloom-popup-field"><span><?php echo esc_html( $label ); ?></span>
                    <textarea name="<?php echo esc_attr( $key ); ?>" class="large-text code" rows="3"
                        maxlength="<?php echo esc_attr( (string) Targeting::RULE_LIMIT ); ?>" aria-describedby="tickloom-popup-rules-help"><?php
                            echo esc_textarea( self::$submitted[ $key ] ?? Targeting::rules_text( $settings[ $key ] ) );
                        ?></textarea>
                </label></p>
            <?php endforeach; ?>
            <p class="description" id="tickloom-popup-rules-help"><?php esc_html_e( 'Use one rule per line. Examples: 123, exact /offers, prefix /shop, a full URL from this site, or regex ^/offers/[a-z-]+$. A URL is saved as an exact path, without tracking parameters or fragments. Includes add exceptions to the selected scope. With Entire site selected, includes limit display to matching entries. Exclusions take precedence.', 'tickloom-popups' ); ?></p>
            <?php if ( null !== $settings['legacy_page_ids'] ) : ?>
                <p class="description"><?php
                    echo esc_html( $settings['legacy_page_ids'] ? sprintf(
                        /* translators: %s: comma-separated post and page IDs. */
                        __( 'This popup is also limited to your previously selected IDs: %s.', 'tickloom-popups' ),
                        implode( ', ', $settings['legacy_page_ids'] )
                    ) : __( 'Your previous global setting selected no pages, so it blocks this popup.', 'tickloom-popups' ) );
                ?></p>
                <?php self::checkbox( 'remove_legacy_page_limit', __( 'Use only the display rules above', 'tickloom-popups' ), self::$submitted['remove_legacy_page_limit'] ?? '' ); ?>
            <?php endif; ?>
            <?php foreach ( Targeting::UTM_KEYS as $key ) { self::field( $key, $key, self::$submitted[ $key ] ?? ( $config['utm'][ $key ] ?? '' ), 100 ); } ?>
            <p class="description"><?php esc_html_e( 'Optional UTM targeting. All filled values must match the current URL. Matches are case-insensitive. Empty fields do not restrict display.', 'tickloom-popups' ); ?></p>
            <fieldset class="tickloom-popup-devices">
                <legend><?php esc_html_e( 'Devices', 'tickloom-popups' ); ?></legend>
                <?php foreach ( $devices as $device => $label ) :
                    $key = 'device_' . $device;
                    $value = self::$submitted ? ( self::$submitted[ $key ] ?? '' ) : ( in_array( $device, $settings['devices'], true ) ? '1' : '' );
                    self::checkbox( $key, $label, $value );
                endforeach; ?>
            </fieldset>
            <p class="description"><?php esc_html_e( 'Device types use viewport width. Leaving all boxes unchecked shows the popup on all devices.', 'tickloom-popups' ); ?></p>
            <?php
            $roles = array( '' => __( 'Everyone', 'tickloom-popups' ), 'guest' => __( 'Logged-out visitors', 'tickloom-popups' ), 'member' => __( 'Any logged-in user', 'tickloom-popups' ) );
            foreach ( wp_roles()->get_names() as $slug => $label ) {
                if ( preg_match( '/^[a-z0-9_-]{1,60}$/D', $slug ) ) {
                    $roles[ 'role:' . $slug ] = translate_user_role( $label );
                }
            }
            self::select( 'viewer_role', __( 'WordPress audience', 'tickloom-popups' ), self::$submitted['viewer_role'] ?? ( $settings['viewer_role'] ?? '' ), $roles );
            ?>
        </section>
        <?php
    }

    private static function woocommerce( array $config, callable $value ): void {
        $settings = Targeting::settings( $config );
        $active = function_exists( 'WC' );
        ?>
        <section class="tickloom-popup-admin-card">
            <h2><?php esc_html_e( 'WooCommerce', 'tickloom-popups' ); ?></h2>
            <?php if ( ! $active ) : ?>
                <p class="description"><?php esc_html_e( 'Activate WooCommerce to use cart rules, geolocation and discount buttons.', 'tickloom-popups' ); ?></p>
            <?php endif; ?>
            <?php if ( $active || (int) $value( 'cart_add_product', '0' ) > 0 ) : ?>
                <h3><?php esc_html_e( 'Add-to-cart trigger', 'tickloom-popups' ); ?></h3>
                <?php self::number( 'cart_add_product', __( 'Open after adding WooCommerce product or variation ID', 'tickloom-popups' ), $value, 9007199254740991 ); ?>
                <p class="description"><?php esc_html_e( 'Enter 0 to disable. A parent product ID matches that product and its variations; a variation ID matches only that variation. The popup opens only after WooCommerce confirms the add. Add a link to the accessory in Content.', 'tickloom-popups' ); ?></p>
            <?php endif; ?>
            <?php if ( $active || ! empty( $settings['cart_required'] ) || ! empty( $settings['cart_product'] ) ) : ?>
                <h3><?php esc_html_e( 'Cart rules', 'tickloom-popups' ); ?></h3>
                <input type="hidden" name="cart_controls" value="1">
                <?php self::checkbox( 'cart_required', __( 'Only show with items in the WooCommerce cart', 'tickloom-popups' ),
                    self::$submitted['cart_required'] ?? ( ! isset( self::$submitted['cart_controls'] ) && ! empty( $settings['cart_required'] ) ? '1' : '' ) ); ?>
                <?php self::field( 'cart_product', __( 'Cart product or variation ID', 'tickloom-popups' ),
                    self::$submitted['cart_product'] ?? (string) ( $settings['cart_product'] ?? 0 ), 16, 'number' ); ?>
                <p class="description"><?php esc_html_e( 'Use a specific product for an upsell. Combine the non-empty cart rule with exit intent to show a reminder before a visitor leaves. Use 0 for any product.', 'tickloom-popups' ); ?></p>
            <?php endif; ?>
            <?php if ( class_exists( '\WC_Geolocation' ) || ! empty( $settings['countries'] ) ) : ?>
                <h3><?php esc_html_e( 'Geolocation', 'tickloom-popups' ); ?></h3>
                <?php self::field( 'countries', __( 'Countries', 'tickloom-popups' ), self::$submitted['countries'] ?? implode( ', ', $settings['countries'] ?? array() ), 160 ); ?>
                <p class="description"><?php esc_html_e( 'Optional two-letter country codes, separated by commas. Uses your store’s configured local geolocation or proxy headers. Visitors with an unknown country do not match.', 'tickloom-popups' ); ?></p>
            <?php endif; ?>
            <?php if ( Woo_Coupon::available() || (int) $value( 'woo_coupon_id', '0' ) > 0 ) : ?>
                <h3><?php esc_html_e( 'Discount button', 'tickloom-popups' ); ?></h3>
                <?php
                $coupon_id = (int) $value( 'woo_coupon_id', '0' );
                $coupons = array( 0 => __( 'No discount button', 'tickloom-popups' ) ) + Woo_Coupon::choices( $coupon_id );
                if ( $coupon_id > 0 && ! isset( $coupons[ $coupon_id ] ) ) {
                    $coupons[ $coupon_id ] = __( 'Current coupon is unavailable', 'tickloom-popups' );
                }
                self::select( 'woo_coupon_id', __( 'WooCommerce coupon', 'tickloom-popups' ), (string) $coupon_id, $coupons );
                ?>
                <p class="description"><?php esc_html_e( 'Choose a public promotion coupon from the first 100 published coupons you can edit. Visitors must click Apply discount. WooCommerce checks eligibility and applies the coupon to their cart.', 'tickloom-popups' ); ?></p>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function schedule( callable $value, string $timezone ): void {
        $fold = array( '' => __( 'Unambiguous time', 'tickloom-popups' ), 'first' => __( 'First occurrence', 'tickloom-popups' ), 'second' => __( 'Second occurrence', 'tickloom-popups' ) );
        ?>
        <section class="tickloom-popup-admin-card">
            <h2><?php esc_html_e( 'Schedule and status', 'tickloom-popups' ); ?></h2>
            <div class="tickloom-popup-fields">
                <?php
                self::select( 'schedule', __( 'Schedule', 'tickloom-popups' ), $value( 'schedule' ), array( 'always' => __( 'Always', 'tickloom-popups' ), 'range' => __( 'One date range', 'tickloom-popups' ), 'weekly' => __( 'Weekly', 'tickloom-popups' ) ) );
                ?>
            </div>
            <p class="description"><?php echo esc_html( sprintf( /* translators: %s: saved time zone. */ __( 'Date range time zone: %s', 'tickloom-popups' ), $timezone ) ); ?></p>
            <div class="tickloom-popup-fields">
                <?php
                self::field( 'start', __( 'Start', 'tickloom-popups' ), $value( 'start' ), 16, 'datetime-local' );
                self::select( 'start_fold', __( 'Start if the hour repeats', 'tickloom-popups' ), $value( 'start_fold' ), $fold );
                self::field( 'end', __( 'End', 'tickloom-popups' ), $value( 'end' ), 16, 'datetime-local' );
                self::select( 'end_fold', __( 'End if the hour repeats', 'tickloom-popups' ), $value( 'end_fold' ), $fold );
                ?>
            </div>
            <p class="description"><?php esc_html_e( 'Leave a date empty for an open start or end.', 'tickloom-popups' ); ?></p>
            <fieldset class="tickloom-popup-devices"><legend><?php esc_html_e( 'Days of the week for weekly windows', 'tickloom-popups' ); ?></legend>
                <?php global $wp_locale; for ( $day = 1; $day <= 7; $day++ ) {
                    self::checkbox( 'weekly_day_' . $day, $wp_locale->get_weekday( $day % 7 ), $value( 'weekly_day_' . $day ) );
                } ?>
            </fieldset>
            <div class="tickloom-popup-fields">
                <?php self::field( 'weekly_from', __( 'Weekly opening time', 'tickloom-popups' ), $value( 'weekly_from' ), 5, 'time' ); ?>
                <?php self::field( 'weekly_to', __( 'Weekly closing time', 'tickloom-popups' ), $value( 'weekly_to' ), 5, 'time' ); ?>
            </div>
            <p class="description"><?php esc_html_e( 'No days selected means every day. Empty times mean midnight. If closing is at or before opening, the window closes the next day.', 'tickloom-popups' ); ?></p>
            <input type="hidden" name="paused" value="">
            <?php self::checkbox( 'paused', __( 'Pause this popup', 'tickloom-popups' ), $value( 'paused' ) ); ?>
        </section>
        <?php
    }

    private static function field( string $key, string $label, string $value, int $max, string $type = 'text', bool $required = false ): void {
        ?>
        <label class="tickloom-popup-field"><span><?php echo esc_html( $label ); ?></span>
            <input id="tickloom-popup-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>"
                type="<?php echo esc_attr( $type ); ?>" value="<?php echo esc_attr( $value ); ?>" maxlength="<?php echo esc_attr( (string) $max ); ?>" <?php echo $required ? 'required' : ''; ?>>
        </label>
        <?php
    }

    private static function number( string $key, string $label, callable $value, int $maximum = Config::CLOSE_LIMIT ): void {
        list( $min, $max, $default ) = Config::DIMENSIONS[ $key ] ?? array( 0, $maximum, 0 );
        ?>
        <label class="tickloom-popup-field"><span><?php echo esc_html( $label ); ?></span>
            <input id="tickloom-popup-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" type="number" step="1"
                min="<?php echo esc_attr( (string) $min ); ?>" max="<?php echo esc_attr( (string) $max ); ?>" value="<?php echo esc_attr( $value( $key, (string) $default ) ); ?>">
        </label>
        <?php
    }

    private static function color_picker( string $key, string $label, string $value ): void {
        $id = 'tickloom-popup-color-' . $key;
        ?>
        <div class="tickloom-popup-color" data-tickloom-color>
            <label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( sprintf( /* translators: %s: color role. */ __( '%s HEX', 'tickloom-popups' ), $label ) ); ?></label>
            <input type="text" id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $value ); ?>" maxlength="7" spellcheck="false">
            <label hidden data-tickloom-picker>
                <span class="screen-reader-text"><?php echo esc_html( sprintf( /* translators: %s: color role. */ __( 'Choose %s', 'tickloom-popups' ), $label ) ); ?></span>
                <input type="color" value="<?php echo esc_attr( Config::COLORS[ $key ] ); ?>">
            </label>
        </div>
        <?php
    }

    private static function select( string $key, string $label, string $value, array $choices ): void {
        ?>
        <label class="tickloom-popup-field"><span><?php echo esc_html( $label ); ?></span>
            <select id="tickloom-popup-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>">
                <?php foreach ( $choices as $option => $name ) : ?>
                    <option value="<?php echo esc_attr( $option ); ?>" <?php selected( $value, $option ); ?>><?php echo esc_html( $name ); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php
    }

    private static function checkbox( string $key, string $label, string $value ): void {
        ?>
        <label class="tickloom-popup-checkbox"><input type="checkbox" name="<?php echo esc_attr( $key ); ?>" value="1" <?php checked( $value, '1' ); ?>> <?php echo esc_html( $label ); ?></label>
        <?php
    }

    public static function settings(): void {
        self::access();
        $settings = get_option( SETTINGS, array() );
        ?>
        <div class="wrap tickloom-popup-admin"><header class="tickloom-popup-admin-header"><h1><?php esc_html_e( 'Popup settings', 'tickloom-popups' ); ?></h1></header>
            <?php self::page_tabs( 'settings' ); ?>
            <form class="tickloom-popup-admin-card" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php wp_nonce_field( 'tickloom_popups_settings' ); ?>
                <input type="hidden" name="action" value="tickloom_popups_settings">
                <input type="hidden" name="settings_revision" value="<?php echo esc_attr( (string) max( 0, (int) ( $settings['revision'] ?? 0 ) ) ); ?>">
                <p><?php esc_html_e( 'Set display rules in each popup editor.', 'tickloom-popups' ); ?></p>
                <?php if ( current_user_can( 'manage_options' ) ) : ?>
                    <?php self::field( 'lead_webhook', __( 'Subscription webhook URL', 'tickloom-popups' ), (string) ( $settings['lead_webhook'] ?? '' ), 2048, 'url' ); ?>
                    <p class="description"><?php esc_html_e( 'Optional HTTPS destination for new subscriptions. Leave empty to store them only in WordPress.', 'tickloom-popups' ); ?></p>
                    <label class="tickloom-popup-field"><span><?php esc_html_e( 'Local subscription retention (days)', 'tickloom-popups' ); ?></span>
                        <input id="tickloom-popup-lead-retention" name="lead_retention_days" type="number" step="1" min="0"
                            max="<?php echo esc_attr( (string) Leads::RETENTION_MAX_DAYS ); ?>" value="<?php echo esc_attr( (string) Leads::retention_days() ); ?>"
                            aria-describedby="tickloom-popup-lead-retention-help">
                    </label>
                    <p class="description" id="tickloom-popup-lead-retention-help"><?php esc_html_e( 'Use 0 for manual deletion only. A positive value lets WordPress scheduled tasks permanently remove older subscriptions, including existing records. It does not remove copies from mailing services, webhooks, exports or backups.', 'tickloom-popups' ); ?></p>
                    <?php self::checkbox( 'cleanup', __( 'Remove popup data when this plugin is deleted', 'tickloom-popups' ), ! empty( $settings['cleanup'] ) ? '1' : '' ); ?>
                    <?php self::checkbox( 'datalayer', __( 'Push popup views, link clicks, closes and successful subscriptions to dataLayer', 'tickloom-popups' ), ! empty( $settings['datalayer'] ) ? '1' : '' ); ?>
                    <p class="description"><?php esc_html_e( 'Off by default. In Google Tag Manager, create Custom Event triggers for tickloom_popup_view, tickloom_popup_click, tickloom_popup_close and tickloom_popup_subscribe. Map tickloom_id and tickloom_variant to GA4 event parameters. Require analytics consent in GTM before firing GA4. This plugin does not load Google Analytics or include email addresses in events.', 'tickloom-popups' ); ?></p>
                    <?php submit_button(); ?>
                <?php endif; ?>
            </form>
            <?php if ( current_user_can( 'manage_options' ) ) : ?>
                <p><a class="button" href="<?php echo esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=tickloom_popups_export_leads' ), 'tickloom_popups_export_leads' ) ); ?>"><?php esc_html_e( 'Export subscriptions as CSV', 'tickloom-popups' ); ?></a></p>
            <?php endif; ?>
        </div>
        <?php
    }

    public static function save_settings(): void {
        self::post();
        check_admin_referer( 'tickloom_popups_settings' );
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to manage popups.', 'tickloom-popups' ), '', array( 'response' => 403 ) );
        }
        try {
            $input = self::input( array( 'cleanup', 'datalayer', 'lead_webhook', 'lead_retention_days', 'settings_revision' ) );
            $settings = (array) get_option( SETTINGS, array() );
            $revision = max( 0, (int) ( $settings['revision'] ?? 0 ) );
            $submitted_revision = Config::field( $input, 'settings_revision', 10 );
            if ( ! ctype_digit( $submitted_revision ) || (string) $revision !== $submitted_revision ) {
                wp_die( esc_html__( 'The settings changed in another tab. Reload and try again.', 'tickloom-popups' ), '', array( 'response' => 409, 'back_link' => true ) );
            }
            $settings['cleanup'] = '1' === Config::choice( $input, 'cleanup', array( '', '1' ), '' );
            $settings['datalayer'] = '1' === Config::choice( $input, 'datalayer', array( '', '1' ), '' );
            $settings['revision'] = $revision + 1;
            if ( isset( $input['lead_webhook'] ) ) {
                $raw = Config::field( $input, 'lead_webhook', 2048 );
                $safe = Leads::webhook_url( $raw );
                if ( '' !== $raw && ( '' === $safe || ! wp_http_validate_url( $safe ) ) ) {
                    throw new InvalidArgumentException( esc_html__( 'Enter a public HTTPS webhook URL.', 'tickloom-popups' ) );
                }
                $settings['lead_webhook'] = $safe;
            }
            if ( isset( $input['lead_retention_days'] ) ) {
                $raw_days = Config::field( $input, 'lead_retention_days', 4 );
                $days = preg_match( '/^(?:0|[1-9][0-9]{0,3})$/D', $raw_days ) ? (int) $raw_days : -1;
                if ( $days < 0 || $days > Leads::RETENTION_MAX_DAYS ) {
                    throw new InvalidArgumentException( esc_html__( 'Enter a whole number between 0 and 3650 for subscription retention.', 'tickloom-popups' ) );
                }
                if ( $days > 0 && ! Leads::schedule_retention() ) {
                    throw new InvalidArgumentException( esc_html__( 'WordPress could not schedule subscription cleanup. Check scheduled tasks and try again.', 'tickloom-popups' ) );
                }
                $settings['lead_retention_days'] = $days;
            }
            update_option( SETTINGS, $settings, false );
            if ( isset( $input['lead_retention_days'] ) && 0 === Leads::retention_days() ) {
                Leads::clear_retention();
            }
        } catch ( InvalidArgumentException $error ) {
            wp_die( esc_html( $error->getMessage() ), '', array( 'response' => 422, 'back_link' => true ) );
        }
        wp_safe_redirect( self::settings_url() );
        exit;
    }
}
