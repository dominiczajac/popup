<?php

namespace Tickloom\Popups;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Forms {
    private const PROVIDERS = array( 'cf7' => array( 'wpcf7_contact_form', 'contact-form-7' ), 'wpforms' => array( 'wpforms', 'wpforms' ), 'signups' => array( 'tickloom_signup_form', 'tickloom_signup' ) );
    public const FIELDS = array( 'form_choice', 'form_action', 'form_code', 'subscriber_controls', 'hide_for_subscribers' );

    public static function register(): void {
        add_action( 'template_redirect', array( self::class, 'frame' ), 0 );
    }

    public static function is_frame(): bool {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public frame routing. The renderer verifies the campaign and signed selection.
        return isset( $_GET['tickloom_pb_form'] ) || isset( $_GET['tickloom_popups_form'] );
    }

    public static function signups_available(): bool {
        return defined( 'TICKLOOM_SIGNUPS_VERSION' ) && is_callable( array( '\Tickloom\Signups\Frontend', 'render' ) );
    }

    private static function available( string $provider ): bool {
        if ( 'signups' === $provider ) return self::signups_available();
        return 'cf7' === $provider ? class_exists( '\WPCF7_ContactForm' ) : ( 'wpforms' === $provider && function_exists( 'wpforms' ) );
    }

    private static function can_edit( string $provider, int $id ): bool {
        if ( 'signups' === $provider ) return current_user_can( \Tickloom\Signups\Settings::capability() );
        if ( 'cf7' === $provider ) return current_user_can( 'wpcf7_edit_contact_form', $id );
        return function_exists( 'wpforms_current_user_can' ) && wpforms_current_user_can( 'edit_form_single', $id );
    }

    private static function find( string $provider, int $id ): ?\WP_Post {
        if ( $id < 1 || ! isset( self::PROVIDERS[ $provider ] ) || ! self::available( $provider ) ) return null;
        if ( 'signups' === $provider && ! \Tickloom\Signups\Forms::published( $id ) ) return null;
        $post = get_post( $id );
        return $post && self::PROVIDERS[ $provider ][0] === $post->post_type && 'publish' === $post->post_status && '' === $post->post_password ? $post : null;
    }

    private static function key( array $settings ): string {
        return ( $settings['provider'] ?? '' ) . ':' . ( $settings['id'] ?? 0 );
    }

    public static function input( array $input, array $previous ): array {
        if ( ! array_key_exists( 'form_choice', $input ) ) return $previous;
        $choice = $input['form_choice'];
        if ( '' === $choice ) return array();
        if ( ! is_string( $choice ) || ! preg_match( '/^(cf7|wpforms|signups):([1-9][0-9]{0,15})$/D', $choice, $parts ) ) {
            throw new \InvalidArgumentException( esc_html__( 'Choose an existing contact form.', 'tickloom-popups' ) );
        }
        $id = (int) $parts[2];
        if ( $choice !== self::key( $previous ) && ( ! self::find( $parts[1], $id ) || ! self::can_edit( $parts[1], $id ) ) ) {
            throw new \InvalidArgumentException( esc_html__( 'Choose a published form that you can edit.', 'tickloom-popups' ) );
        }
        $action = 'signups' === $parts[1] ? 'none' : ( $input['form_action'] ?? 'none' );
        $code = sanitize_text_field( is_string( $input['form_code'] ?? null ) ? $input['form_code'] : '' );
        $settings = array( 'provider' => $parts[1], 'id' => $id, 'action' => $action, 'code' => 'code' === $action ? $code : '' );
        if ( ! self::valid( $settings ) ) {
            throw new \InvalidArgumentException( esc_html__( 'Choose a completion action and enter a public code of up to 100 bytes if needed.', 'tickloom-popups' ) );
        }
        return $settings;
    }

    public static function valid( $settings ): bool {
        return array() === $settings || ( is_array( $settings ) && is_string( $settings['provider'] ?? null )
            && isset( self::PROVIDERS[ $settings['provider'] ] ) && is_int( $settings['id'] ?? null ) && $settings['id'] > 0
            && in_array( $settings['action'] ?? null, array( 'none', 'close', 'code' ), true ) && is_string( $settings['code'] ?? null )
            && strlen( $settings['code'] ) <= 100 && ( 'code' !== $settings['action'] || '' !== $settings['code'] ) );
    }

    public static function fields( array $saved, array $input ): void {
        $choices = array( '' => __( 'None', 'tickloom-popups' ) );
        foreach ( self::PROVIDERS as $provider => list( $type, $shortcode ) ) {
            if ( ! self::available( $provider ) ) continue;
            // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Bounded list of existing forms in a private admin screen.
            $posts = get_posts( array( 'post_type' => $type, 'post_status' => 'publish', 'posts_per_page' => 100, 'orderby' => 'title', 'order' => 'ASC' ) );
            foreach ( $posts as $post ) {
                if ( '' === $post->post_password && self::can_edit( $provider, $post->ID ) ) {
                    $names = array( 'cf7' => 'Contact Form 7', 'wpforms' => 'WPForms', 'signups' => 'Tickloom Signups' );
                    $choices[ $provider . ':' . $post->ID ] = $names[ $provider ] . ' — ' . $post->post_title . ' (#' . $post->ID . ')';
                }
            }
        }
        $selected = $input['form_choice'] ?? ( $saved ? self::key( $saved ) : '' );
        if ( '' !== $selected && ! isset( $choices[ $selected ] ) ) $choices[ $selected ] = __( 'Previously selected form', 'tickloom-popups' );
        ?>
        <section class="tickloom-form-settings">
            <h2><?php esc_html_e( 'Existing contact form', 'tickloom-popups' ); ?></h2>
            <p><label for="tickloom-form-choice"><?php esc_html_e( 'Choose a form', 'tickloom-popups' ); ?></label>
                <select id="tickloom-form-choice" name="form_choice">
                    <?php foreach ( $choices as $key => $label ) : ?><option value="<?php echo esc_attr( $key ); ?>" <?php selected( $key, $selected ); ?>><?php echo esc_html( $label ); ?></option><?php endforeach; ?>
                </select></p>
            <div data-tickloom-external-success>
            <p><label for="tickloom-form-action"><?php esc_html_e( 'After successful submission', 'tickloom-popups' ); ?></label>
                <select id="tickloom-form-action" name="form_action">
                    <?php foreach ( array( 'none' => __( 'Keep the form confirmation', 'tickloom-popups' ), 'close' => __( 'Close this campaign', 'tickloom-popups' ), 'code' => __( 'Show a public code', 'tickloom-popups' ) ) as $key => $label ) : ?>
                        <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $key, $input['form_action'] ?? ( $saved['action'] ?? 'none' ) ); ?>><?php echo esc_html( $label ); ?></option>
                    <?php endforeach; ?>
                </select></p>
            <p><label for="tickloom-form-code"><?php esc_html_e( 'Public code to show', 'tickloom-popups' ); ?></label>
                <input id="tickloom-form-code" name="form_code" maxlength="100" value="<?php echo esc_attr( $input['form_code'] ?? ( $saved['code'] ?? '' ) ); ?>"></p>
            <p class="description"><?php esc_html_e( 'The existing form handles fields, consent and submissions. Tickloom does not receive submitted fields. Choose a message confirmation for WPForms to use Tickloom’s completion action. Do not enter secret or single-use codes.', 'tickloom-popups' ); ?></p>
            </div>
            <?php if ( self::signups_available() ) : ?>
                <p class="description" data-tickloom-signups-success><?php esc_html_e( 'A Tickloom Signups form uses its own confirmation and closing settings.', 'tickloom-popups' ); ?></p>
            <?php endif; ?>
        </section>
        <?php
    }

    private static function sign( int $campaign, array $config, int $slot ): string {
        return hash_hmac( 'sha256', SLUG . '|' . get_current_blog_id() . '|' . $campaign . '|' . ( $config['config_revision'] ?? 0 ) . '|' . self::key( $config['external_form'] ) . '|' . $slot, wp_salt( 'nonce' ) );
    }

    public static function offer( int $campaign, array $config ): array {
        $form = $config['external_form'] ?? array();
        if ( ! $form || ! self::find( $form['provider'], $form['id'] ) ) return array();
        $slot = intdiv( time(), 3600 );
        $offer = array( 'url' => wp_make_link_relative( add_query_arg( array( 'tickloom_popups_form' => $campaign,
            'form_key' => $slot . '.' . self::sign( $campaign, $config, $slot ) ), home_url( '/' ) ) ), 'action' => $form['action'], 'code' => $form['code'],
             'title' => __( 'Contact form', 'tickloom-popups' ), 'codeLabel' => __( 'Your code', 'tickloom-popups' ) );
        if ( 'signups' === $form['provider'] ) {
            $offer['title'] = __( 'Signup form', 'tickloom-popups' );
            $offer['provider'] = 'signups';
            $offer['formId'] = $form['id'];
            $offer['source'] = array( 'type' => 'popup', 'id' => $campaign );
        }
        return $offer;
    }

    public static function frame(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Opaque signed access token is checked below; the form provider handles submissions.
        if ( ! isset( $_GET['tickloom_popups_form'] ) ) return;
        // phpcs:disable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput -- Values are unslashed and validated with bounded anchored patterns before lookup.
        $id = is_string( $_GET['tickloom_popups_form'] ) ? wp_unslash( $_GET['tickloom_popups_form'] ) : '';
        $token = isset( $_GET['form_key'] ) && is_string( $_GET['form_key'] ) ? wp_unslash( $_GET['form_key'] ) : '';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput
        $campaign = preg_match( '/^[1-9][0-9]{0,15}$/D', $id ) ? (int) $id : 0;
        $config = array();
        if ( $campaign && preg_match( '/^([0-9]{1,10})\.([0-9a-f]{64})$/D', $token, $parts ) ) {
            $slot = intdiv( time(), 3600 );
            if ( (int) $parts[1] >= $slot - 1 && (int) $parts[1] <= $slot ) {
                $config = Repository::published( $campaign );
            }
        }
        $form = $config['external_form'] ?? array();
        if ( ! $form || 'active' !== Schedule::state( $config, time() ) || ! hash_equals( self::sign( $campaign, $config, (int) $parts[1] ), $parts[2] )
            || ! self::find( $form['provider'], $form['id'] ) || ! shortcode_exists( self::PROVIDERS[ $form['provider'] ][1] ) ) {
            wp_die( esc_html__( 'This contact form is unavailable.', 'tickloom-popups' ), '', array( 'response' => 404 ) );
        }
        nocache_headers();
        header( 'X-Robots-Tag: noindex, nofollow' );
        header( 'X-Frame-Options: SAMEORIGIN' );
        header( "Content-Security-Policy: frame-ancestors 'self'; base-uri 'self'; object-src 'none'" );
        $sent = false;
        if ( 'wpforms' === $form['provider'] ) {
            add_action( 'wpforms_frontend_output_success', static function () use ( &$sent ): void { $sent = true; } );
        }
        // Provider names are constants and the ID belongs to an approved provider post type.
        $markup = 'signups' === $form['provider']
            ? \Tickloom\Signups\Frontend::render( $form['id'], 'popup', $campaign )
            : do_shortcode( '[' . self::PROVIDERS[ $form['provider'] ][1] . ' id="' . (int) $form['id'] . '"]' );
        wp_enqueue_style( SLUG . '-form-frame', plugins_url( 'assets/form-frame.css', FILE ), array(), VERSION );
        wp_enqueue_script( SLUG . '-form-frame', plugins_url( 'assets/form-frame.js', FILE ), 'wpforms' === $form['provider'] ? array( 'jquery' ) : array(), VERSION, true );
        ?>
        <!doctype html><html <?php language_attributes(); ?>><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">
        <title><?php esc_html_e( 'Contact form', 'tickloom-popups' ); ?></title><?php wp_head(); ?></head><body>
        <main id="tickloom-form-frame" data-provider="<?php echo esc_attr( $form['provider'] ); ?>" data-form="<?php echo esc_attr( (string) $form['id'] ); ?>" data-tickloom-source="<?php echo esc_attr( 'popup:' . $campaign ); ?>" <?php if ( $sent ) { echo 'data-sent'; } ?>>
            <?php echo $markup; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The selected native form must render its own trusted form controls and attributes. ?>
        </main><?php wp_footer(); ?></body></html>
        <?php
        exit;
    }
}
