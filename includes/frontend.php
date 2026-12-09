<?php

namespace Tickloom\Popups;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Frontend {
    private const API = SLUG . '/v1';
    private const PATH = '/popups/';

    public static function register(): void {
        add_action( 'rest_api_init', array( self::class, 'routes' ) );
        add_filter( 'rest_post_dispatch', array( self::class, 'headers' ), 10, 3 );
        add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
        add_action( 'wp_footer', array( self::class, 'bootstrap' ) );
        add_action( 'wp_ajax_tickloom_popups_viewer', array( self::class, 'viewer_nonce' ) );
        add_action( 'wp_ajax_nopriv_tickloom_popups_viewer', array( self::class, 'viewer_nonce' ) );
        add_shortcode( 'tickloom_popup_button', array( self::class, 'button' ) );
    }

    public static function register_block(): void {
        wp_register_script( SLUG . '-button', plugins_url( 'assets/block.js', FILE ),
            array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n' ), VERSION, true );
        wp_set_script_translations( SLUG . '-button', SLUG, dirname( FILE ) . '/languages' );
        register_block_type( dirname( FILE ) . '/blocks/popup-button', array( 'render_callback' => array( self::class, 'block' ) ) );
    }

    public static function block( array $attributes ): string {
        return self::button( array(
            'id' => $attributes['popupId'] ?? '',
            'label' => $attributes['label'] ?? '',
            'fallback_url' => $attributes['fallbackUrl'] ?? '',
        ) );
    }

    public static function button( $attributes ): string {
        $attributes = shortcode_atts( array( 'id' => '', 'label' => '', 'fallback_url' => '' ), (array) $attributes );
        $id = Config::id( $attributes['id'] );
        $url = is_string( $attributes['fallback_url'] ) ? Config::url( $attributes['fallback_url'] ) : '';
        $label = is_string( $attributes['label'] ) && strlen( $attributes['label'] ) <= 640 ? sanitize_text_field( $attributes['label'] ) : '';
        if ( ! $id || ! $url || '' === $label ) {
            return '';
        }
        return sprintf( '<a class="tickloom-popup-trigger" href="%s" data-tickloom-popup="%d">%s</a>', esc_url( $url ), $id, esc_html( $label ) );
    }

    private static function supported(): bool {
        if ( Forms::is_frame() ) return false;
        if ( is_feed() || is_embed() || is_preview() || is_404() || is_trackback() || is_robots() || is_favicon() ) {
            return false;
        }
        $post = is_singular() ? get_queried_object() : null;
        if ( $post instanceof \WP_Post && ( ! is_post_publicly_viewable( $post ) || '' !== $post->post_password ) ) {
            return false;
        }
        return true;
    }

    public static function enqueue(): void {
        if ( self::supported() ) {
            self::assets();
        }
    }

    public static function assets(): void {
        wp_enqueue_style( SLUG, plugins_url( 'assets/popup.css', FILE ), array(), VERSION );
        $settings = (array) get_option( SETTINGS, array() );
        $layer = ! is_admin() && ! empty( $settings['datalayer'] ) ? SLUG . '-datalayer' : '';
        if ( $layer ) {
            wp_enqueue_script( $layer, plugins_url( 'assets/datalayer.js', FILE ), array(), VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
        }
        wp_enqueue_script( SLUG, plugins_url( 'assets/popup.js', FILE ), $layer ? array( $layer ) : array(), VERSION, array( 'in_footer' => true, 'strategy' => 'defer' ) );
    }

    public static function bootstrap(): void {
        if ( self::supported() ) {
            self::markup();
        }
    }

    public static function markup( ?array $preview = null ): void {
        $labels = array(
            'popup' => __( 'Popup', 'tickloom-popups' ),
            'loading' => __( 'Loading popup…', 'tickloom-popups' ),
            'unavailable' => __( 'This popup is currently unavailable.', 'tickloom-popups' ),
            'error' => __( 'The popup could not be loaded. Try again or close this window.', 'tickloom-popups' ),
            'close' => __( 'Close', 'tickloom-popups' ),
            'retry' => __( 'Try again', 'tickloom-popups' ),
            'reopen' => __( 'Open offer again', 'tickloom-popups' ),
            'subscribed' => __( 'Thank you for subscribing.', 'tickloom-popups' ),
            'subscribeError' => __( 'Could not save your subscription. Please try again.', 'tickloom-popups' ),
        );
        $page = null === $preview ? Targeting::page_token() : '';
        $automatic = null === $preview ? Repository::automatic( $page ) : array();
        printf(
            '<div id="tickloom-popup-root" hidden data-copy="%s" data-resolver="%s" data-page="%s" data-preview="%s" data-automatic="%s" data-frequency-scope="%s" data-viewer="%s" data-form-module="%s" data-cart-module="%s"></div>',
            esc_attr( wp_json_encode( $labels ) ),
            null === $preview ? esc_url( wp_make_link_relative( rest_url( self::API . self::PATH . '0/resolve' ) ) ) : '',
            esc_attr( $page ),
            null === $preview ? '' : esc_attr( wp_json_encode( $preview ) ),
            $automatic ? esc_attr( wp_json_encode( $automatic ) ) : '',
            null === $preview ? esc_attr( wp_make_link_relative( home_url( '/' ) ) ) : '',
            null === $preview ? esc_url( wp_make_link_relative( admin_url( 'admin-ajax.php?action=tickloom_popups_viewer' ) ) ) : '',
            esc_url( add_query_arg( 'ver', VERSION, plugins_url( 'assets/form-host.js', FILE ) ) ),
            null === $preview ? esc_url( add_query_arg( 'ver', VERSION, plugins_url( 'assets/cart-trigger.js', FILE ) ) ) : ''
        );
    }

    public static function viewer_nonce(): void {
        nocache_headers();
        header( 'Cache-Control: private, no-store, max-age=0' );
        $data = array( 'nonce' => wp_create_nonce( 'wp_rest' ) );
        $cart_header = isset( $_SERVER['HTTP_X_TICKLOOM_CART'] ) && is_string( $_SERVER['HTTP_X_TICKLOOM_CART'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_TICKLOOM_CART'] ) ) : '';
        $fetch_site = isset( $_SERVER['HTTP_SEC_FETCH_SITE'] ) && is_string( $_SERVER['HTTP_SEC_FETCH_SITE'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_FETCH_SITE'] ) ) : '';
        $origin = isset( $_SERVER['HTTP_ORIGIN'] ) && is_string( $_SERVER['HTTP_ORIGIN'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) ) : '';
        if ( '1' === $cart_header && in_array( $fetch_site, array( '', 'none', 'same-origin' ), true )
            && ( '' === $origin || Leads::same_site( $origin ) ) ) {
            $data['cartReceipts'] = Cart_Trigger::peek();
        }
        wp_send_json( $data );
    }

    public static function has_viewer( \WP_REST_Request $request ): bool {
        $origin = $request->get_header( 'origin' );
        $nonce = $request->get_header( 'x_wp_nonce' );
        return ( ! $origin || Leads::same_site( $origin ) ) && $nonce && (bool) wp_verify_nonce( $nonce, 'wp_rest' );
    }

    public static function routes(): void {
        register_rest_route( self::API, self::PATH . '(?P<id>[1-9][0-9]{0,18})/resolve', array(
            'methods' => \WP_REST_Server::READABLE,
            'callback' => array( self::class, 'resolve' ),
            'permission_callback' => '__return_true',
            'args' => array(
                'request_token' => array( 'required' => true, 'type' => 'string', 'pattern' => '^[0-9a-f]{32}$', 'maxLength' => 32 ),
                'device' => array( 'type' => 'string', 'enum' => Targeting::DEVICES ),
                'view' => array( 'type' => 'string', 'enum' => array( 'lightbox' ) ),
                'panel_support' => array( 'type' => 'string', 'enum' => array( '1' ) ),
                'measure' => array( 'type' => 'string', 'enum' => array( '1' ) ),
                'variant' => array( 'type' => 'string', 'enum' => array( 'a', 'b' ) ),
                'trigger' => array( 'type' => 'string', 'enum' => array( 'delay', 'exit', 'mobile_exit', 'scroll', 'cart_add' ) ),
                'cart_receipt' => array( 'type' => 'string', 'pattern' => '^[0-9a-f]{32}$', 'maxLength' => 32 ),
                'cart_refresh' => array( 'type' => 'string', 'pattern' => '^[0-9]{10,12}\.[0-9a-f]{64}$', 'maxLength' => 80 ),
                'cart_claim' => array( 'type' => 'string', 'enum' => array( '1' ) ),
                'cart_revision' => array( 'type' => 'integer', 'minimum' => 1 ),
                'viewer' => array( 'type' => 'string', 'enum' => array( '1' ) ),
                'viewer_support' => array( 'type' => 'string', 'enum' => array( '1' ) ),
                'elapsed' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => Config::OPEN_LIMIT ),
                'distance' => array( 'type' => 'integer', 'minimum' => 0, 'maximum' => Config::SCROLL_LIMIT ),
                'page_context' => array( 'type' => 'string', 'maxLength' => 3100 ),
            ) + array_fill_keys( Targeting::UTM_KEYS, array( 'type' => 'string', 'maxLength' => 100 ) ),
        ) );
        register_rest_route( self::API, self::PATH . '(?P<id>[1-9][0-9]{0,18})/subscribe', array(
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => array( Leads::class, 'submit' ),
            // The public form validates the site origin, signed configuration and consent.
            'permission_callback' => '__return_true',
        ) );
        register_rest_route( self::API, self::PATH . '(?P<id>[1-9][0-9]{0,18})/measure', array(
            'methods' => \WP_REST_Server::CREATABLE,
            'callback' => array( Statistics::class, 'collect' ),
            'permission_callback' => '__return_true',
        ) );
    }

    public static function headers( \WP_REST_Response $response, \WP_REST_Server $server, \WP_REST_Request $request ): \WP_REST_Response {
        if ( str_starts_with( $request->get_route(), '/' . self::API . self::PATH ) ) {
            $response->header( 'Cache-Control', 'private, no-store, max-age=0' );
            $response->header( 'X-Content-Type-Options', 'nosniff' );
        }
        return $response;
    }

    private static function legacy_message( string $message ): string {
        $limit = 10000;
        // The original client measures String.length, which counts supplementary characters twice.
        if ( strlen( $message ) <= $limit
            || preg_match_all( '/./us', $message ) + preg_match_all( '/[\x{10000}-\x{10FFFF}]/u', $message ) <= $limit ) {
            return $message;
        }
        return '<p>' . esc_html__( 'This page is using an older popup script. Refresh the page to load the full popup.', 'tickloom-popups' ) . '</p>';
    }

    public static function resolve( \WP_REST_Request $request ): \WP_REST_Response {
        $id = Config::id( $request->get_url_params()['id'] ?? null );
        $query = $request->get_query_params();
        $token = $query['request_token'] ?? null;
        if ( ! $id || ! is_string( $token ) || ! preg_match( '/^[0-9a-f]{32}$/D', $token ) ) {
            return new \WP_REST_Response( array( 'code' => 'tickloom_popups_bad_request' ), 400 );
        }
        $config = Repository::published( $id );
        $now_ms = (int) floor( microtime( true ) * 1000 );
        $now = intdiv( $now_ms, 1000 );
        $data = array(
            'schemaVersion' => 1,
            'state' => 'unavailable',
            'popupId' => $id,
            'requestToken' => $token,
            'serverNow' => $now,
            'validUntil' => $now + 60,
        );
        if ( $config ) {
            if ( 'panel' === $config['display_style'] && '1' !== ( $query['panel_support'] ?? '' ) ) {
                $data['dismiss'] = true;
                return new \WP_REST_Response( $data );
            }
            $device = is_string( $query['device'] ?? null ) ? $query['device'] : '';
            $page = is_string( $query['page_context'] ?? null ) && strlen( $query['page_context'] ) <= 3100 ? $query['page_context'] : '';
            $enabled = match ( $query['trigger'] ?? '' ) {
                'delay' => $config['open_after'] > 0 && (int) ( $query['elapsed'] ?? 0 ) >= $config['open_after'],
                'exit' => $config['exit_intent'],
                'mobile_exit' => ! empty( $config['mobile_exit'] ) && 'desktop' !== $device && '' !== $device,
                'scroll' => $config['scroll_after'] > 0 && (int) ( $query['distance'] ?? 0 ) >= $config['scroll_after'],
                'cart_add' => $config['cart_add_product'] > 0,
                default => true,
            };
            if ( ! $enabled || ! Targeting::allows( $config, $device, $page ) || ! Targeting::matches_utm( $config['utm'] ?? array(), $query ) ) {
                $data['dismiss'] = true;
                return new \WP_REST_Response( $data );
            }
            $shared = ! empty( $config['shared_timer'] );
            $deadline = $shared ? Countdown::shared_deadline( $config['countdown_id'] ) : Countdown::deadline( $config['countdown_id'] ?? '' );
            if ( ( $shared || $deadline ) && $deadline <= $now ) {
                $data['dismiss'] = true;
                return new \WP_REST_Response( $data );
            }
            if ( 'active' !== Schedule::state( $config, $now ) ) {
                return new \WP_REST_Response( $data );
            }
            if ( ! Targeting::country_matches( $config ) ) {
                $data['dismiss'] = true;
                return new \WP_REST_Response( $data );
            }
            if ( Targeting::needs_viewer( $config ) ) {
                if ( '1' !== ( $query['viewer'] ?? '' ) ) {
                    if ( '1' === ( $query['viewer_support'] ?? '' ) ) {
                        $data['viewerRequired'] = true;
                    } else {
                        $data['dismiss'] = true;
                    }
                    return new \WP_REST_Response( $data );
                }
                if ( ! self::has_viewer( $request ) || ! Targeting::viewer_matches( $config ) ) {
                    $data['dismiss'] = true;
                    return new \WP_REST_Response( $data );
                }
            }
            if ( 'cart_add' === ( $query['trigger'] ?? '' ) ) {
                $receipt = is_string( $query['cart_receipt'] ?? null ) ? $query['cart_receipt'] : '';
                $refresh = is_string( $query['cart_refresh'] ?? null ) ? $query['cart_refresh'] : '';
                if ( ! self::has_viewer( $request ) ) {
                    $data['dismiss'] = true;
                    return new \WP_REST_Response( $data );
                }
                if ( '' !== $refresh ) {
                    $authorized = Cart_Trigger::verifies_refresh( $id, $config['cart_add_product'], $receipt, $refresh );
                } else {
                    $authorized = Cart_Trigger::matches( $config['cart_add_product'], $receipt );
                    if ( $authorized && '1' === ( $query['cart_claim'] ?? '' ) ) {
                        $authorized = (int) ( $query['cart_revision'] ?? 0 ) === $config['config_revision']
                            && Cart_Trigger::consume( $receipt );
                    }
                }
                if ( ! $authorized ) {
                    $data['dismiss'] = true;
                    return new \WP_REST_Response( $data );
                }
                if ( '' !== $refresh || '1' === ( $query['cart_claim'] ?? '' ) ) {
                    $data['cartRefresh'] = Cart_Trigger::refresh_proof( $id, $config['cart_add_product'], $receipt );
                    if ( '' === $data['cartRefresh'] ) {
                        $data['dismiss'] = true;
                        return new \WP_REST_Response( $data );
                    }
                }
            }
            $data['state'] = 'active';
            $end = Schedule::active_end( $config, $now );
            if ( $end ) {
                $data['validUntil'] = min( $data['validUntil'], $end );
            }
            $data['devices'] = Targeting::settings( $config )['devices'];
            if ( $deadline ) {
                $data['countdownEndsAt'] = $deadline * 1000;
                $data['serverNowMs'] = $now_ms;
            }
            $data['revision'] = $config['config_revision'];
            if ( '1' === ( $query['measure'] ?? '' ) && ! empty( $config['measure_popup'] ) ) {
                $data['statistics'] = Statistics::decision( $id, $config, (string) ( $query['variant'] ?? '' ), $now );
                if ( 'b' === $data['statistics']['variant'] ) {
                    $config['message_html'] = $config['message_variant'];
                }
            }
            $data['presentation'] = Config::presentation( $config );
            if ( $shared ) {
                // Include the live deadline in the presentation signature so embedded timers reload after edits.
                $data['presentation']['sharedEnd'] = $deadline;
            }
            if ( 'lightbox' === ( $query['view'] ?? '' ) && ! empty( $config['woo_coupon_id'] ) ) {
                $coupon = Woo_Coupon::offer( $config['woo_coupon_id'] );
                if ( $coupon ) {
                    $data['presentation']['wooCoupon'] = $coupon;
                }
            }
            $form = 'lightbox' === ( $query['view'] ?? '' ) ? Forms::offer( $id, $config ) : array();
            if ( $form ) {
                $data['externalForm'] = $form;
            } elseif ( 'lightbox' === ( $query['view'] ?? '' ) && ! empty( $config['collect_email'] ) ) {
                $form = Leads::form( $id, $config, $now );
                $data['lead'] = array( 'html' => Leads::markup( $form ), 'token' => $form['token'] );
            }
            if ( 'lightbox' !== ( $query['view'] ?? '' ) ) {
                // Older cached pages still use the original v1 client. Give it compatible content and inert legacy fields.
                $data['presentation']['message'] = self::legacy_message( $data['presentation']['message'] );
                $data['presentation'] += array(
                    'heading' => __( 'Popup', 'tickloom-popups' ), 'image' => null, 'ctaLabel' => '', 'ctaUrl' => '',
                    'newTab' => false, 'coupon' => '', 'preset' => 'simple', 'size' => 'standard', 'accent' => '',
                );
            }
        }
        return new \WP_REST_Response( $data );
    }
}
