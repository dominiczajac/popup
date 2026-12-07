<?php

namespace Tickloom\Popups;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Targeting {
    public const UTM_KEYS = array( 'utm_source', 'utm_medium', 'utm_campaign' );

    public static function utm_value( $value ): string {
        return is_string( $value ) && preg_match( '/^[a-zA-Z0-9][a-zA-Z0-9_.~ -]{0,99}$/D', $value ) ? strtolower( $value ) : '';
    }

    public static function utm_input( array $input, array $previous ): array {
        $rules = array();
        foreach ( self::UTM_KEYS as $key ) {
            $value = $input[ $key ] ?? ( $previous[ $key ] ?? '' );
            $value = is_string( $value ) ? trim( $value ) : '';
            if ( '' !== $value ) {
                $normalized = self::utm_value( $value );
                if ( '' === $normalized ) {
                    throw new \InvalidArgumentException( esc_html__( 'Use up to 100 letters, numbers, spaces, dots, underscores or hyphens in each UTM value.', 'tickloom-popups' ) );
                }
                $rules[ $key ] = $normalized;
            }
        }
        return $rules;
    }

    public static function matches_utm( array $rules, array $query ): bool {
        foreach ( $rules as $key => $expected ) {
            if ( ! in_array( $key, self::UTM_KEYS, true ) || '' === $expected || $expected !== self::utm_value( $query[ $key ] ?? null ) ) {
                return false;
            }
        }
        return true;
    }

    public const DEVICES = array( 'mobile', 'tablet', 'desktop' );
    public const SCOPES = array( 'site', 'posts', 'pages', 'homepage' );
    public const RULE_LIMIT = 8192;
    private const DEFAULTS = array(
        'devices' => self::DEVICES, 'display_scope' => 'site',
        'include_rules' => array(), 'exclude_rules' => array(),
    );

    public static function settings( array $config ): array {
        $targeting = $config['targeting'] ?? self::DEFAULTS;
        if ( is_array( $targeting ) && ! array_key_exists( 'legacy_page_ids', $targeting ) ) {
            $legacy = isset( $config['config_revision'] ) ? get_option( SETTINGS, array() ) : array();
            $targeting['legacy_page_ids'] = 'selected' === ( $legacy['scope'] ?? '' )
                ? array_values( array_filter( (array) ( $legacy['ids'] ?? array() ), 'is_int' ) )
                : null;
        }
        return $targeting;
    }

    public static function from_form( array $input, array $previous ): array {
        $settings = self::settings( $previous );
        if ( ! isset( $input['targeting_controls'] ) ) {
            return $settings;
        }
        $devices = array();
        foreach ( self::DEVICES as $device ) {
            if ( '1' === Config::choice( $input, 'device_' . $device, array( '', '1' ), '' ) ) {
                $devices[] = $device;
            }
        }
        return array(
            'devices' => $devices ?: self::DEVICES,
            'display_scope' => Config::choice( $input, 'display_scope', self::SCOPES, 'site' ),
            'include_rules' => self::rules( $input, 'include_rules' ),
            'exclude_rules' => self::rules( $input, 'exclude_rules' ),
            'legacy_page_ids' => '1' === Config::choice( $input, 'remove_legacy_page_limit', array( '', '1' ), '' )
                ? null : $settings['legacy_page_ids'],
            'viewer_role' => self::role( Config::field( $input, 'viewer_role', 65, $settings['viewer_role'] ?? '' ) ),
            'countries' => self::countries( Config::field( $input, 'countries', 160, implode( ', ', $settings['countries'] ?? array() ) ) ),
            'cart_required' => '1' === Config::choice( $input, 'cart_required', array( '', '1' ),
                ! isset( $input['cart_controls'] ) && ! empty( $settings['cart_required'] ) ? '1' : '' ),
            'cart_product' => Config::integer( $input, 'cart_product', 0, 9007199254740991, 0, $settings['cart_product'] ?? null ),
        );
    }

    private static function role( string $role ): string {
        if ( ! preg_match( '/^(?:|guest|member|role:[a-z0-9_-]{1,60})$/D', $role ) ) {
            throw new InvalidArgumentException( esc_html__( 'Choose a WordPress audience.', 'tickloom-popups' ) );
        }
        return $role;
    }

    private static function countries( string $value ): array {
        $codes = preg_split( '/[\s,]+/', strtoupper( $value ), -1, PREG_SPLIT_NO_EMPTY );
        if ( array_filter( $codes, static fn( $code ) => ! preg_match( '/^[A-Z]{2}$/D', $code ) ) ) {
            throw new InvalidArgumentException( esc_html__( 'Enter two-letter country codes, separated by commas.', 'tickloom-popups' ) );
        }
        return array_values( array_unique( $codes ) );
    }

    public static function needs_viewer( array $config ): bool {
        $settings = self::settings( $config );
        return ! empty( $settings['viewer_role'] ) || ! empty( $settings['cart_required'] ) || ! empty( $settings['cart_product'] );
    }

    public static function country_matches( array $config ): bool {
        $countries = self::settings( $config )['countries'] ?? array();
        if ( ! $countries ) {
            return true;
        }
        if ( ! class_exists( '\WC_Geolocation' ) ) {
            return false;
        }
        // Use the store's configured local geolocation or proxy headers without API fallbacks.
        $location = \WC_Geolocation::geolocate_ip( '', false, false );
        return in_array( $location['country'] ?? '', $countries, true );
    }

    public static function viewer_matches( array $config ): bool {
        $settings = self::settings( $config );
        $role = $settings['viewer_role'] ?? '';
        if ( 'guest' === $role && is_user_logged_in() || 'member' === $role && ! is_user_logged_in()
            || str_starts_with( $role, 'role:' ) && ! in_array( substr( $role, 5 ), wp_get_current_user()->roles, true ) ) {
            return false;
        }
        $product = (int) ( $settings['cart_product'] ?? 0 );
        if ( empty( $settings['cart_required'] ) && ! $product ) {
            return true;
        }
        if ( ! function_exists( 'wc_load_cart' ) || ! did_action( 'woocommerce_init' ) ) {
            return false;
        }
        wc_load_cart();
        $cart = WC()->cart;
        if ( ! $cart || $cart->is_empty() ) {
            return false;
        }
        if ( ! $product ) {
            return true;
        }
        foreach ( $cart->get_cart() as $item ) {
            if ( $product === (int) ( $item['product_id'] ?? 0 ) || $product === (int) ( $item['variation_id'] ?? 0 ) ) {
                return true;
            }
        }
        return false;
    }

    private static function path( string $raw ): ?string {
        $path = rawurldecode( $raw );
        if ( strlen( $path ) > 1024 || ! str_starts_with( $path, '/' ) || str_starts_with( $path, '//' )
            || str_contains( $path, '\\' ) || preg_match( '~[?#\x00-\x1f\x7f]|(?:^|/)\.{1,2}(?:/|$)~', $path )
            || 1 !== preg_match( '//u', $path ) ) {
            return null;
        }
        return rtrim( preg_replace( '~/+~', '/', $path ), '/' ) ?: '/';
    }

    public static function rules_text( array $rules ): string {
        return implode( "\n", array_map(
            static fn( $rule ) => 'id' === $rule[0] ? (string) $rule[1] : $rule[0] . ' ' . str_replace( '%', '%25', $rule[1] ),
            $rules
        ) );
    }

    private static function rules( array $input, string $key ): array {
        $raw = Config::field( $input, $key, self::RULE_LIMIT );
        $rules = array();
        foreach ( preg_split( '/\R/u', $raw ) as $line ) {
            $line = trim( $line );
            if ( '' === $line ) {
                continue;
            }
            $id = Config::id( $line );
            if ( $id ) {
                $rules[] = array( 'id', $id );
                continue;
            }
            if ( ! preg_match( '/^(exact|prefix)\s+(.+)$/D', $line, $match ) || null === ( $path = self::path( trim( $match[2] ) ) ) ) {
                throw new InvalidArgumentException( esc_html__( 'Enter a post or page ID, or use exact or prefix followed by a path beginning with /.', 'tickloom-popups' ) );
            }
            $rules[] = array( $match[1], $path );
        }
        if ( strlen( self::rules_text( $rules ) ) > self::RULE_LIMIT ) {
            throw new InvalidArgumentException( esc_html__( 'Keep each set of display rules within 8,192 bytes.', 'tickloom-popups' ) );
        }
        return $rules;
    }

    public static function valid( $settings ): bool {
        if ( ! is_array( $settings ) || ! in_array( $settings['display_scope'] ?? null, self::SCOPES, true )
            || ! is_array( $settings['devices'] ?? null ) || array_values( $settings['devices'] ) !== $settings['devices']
            || ! $settings['devices'] || count( $settings['devices'] ) > count( self::DEVICES ) ) {
            return false;
        }
        try {
            self::role( Config::field( $settings, 'viewer_role', 65 ) );
            $codes = $settings['countries'] ?? array();
            if ( ! is_array( $codes ) || count( $codes ) > 64 || array_filter( $codes, static fn( $code ) => ! is_string( $code ) )
                || self::countries( implode( ',', $codes ) ) !== $codes
                || ! is_bool( $settings['cart_required'] ?? false )
                || ! is_int( $settings['cart_product'] ?? 0 ) || ( $settings['cart_product'] ?? 0 ) < 0
                || ( $settings['cart_product'] ?? 0 ) > 9007199254740991 ) {
                return false;
            }
        } catch ( InvalidArgumentException $error ) {
            return false;
        }
        foreach ( $settings['devices'] as $device ) {
            if ( ! in_array( $device, self::DEVICES, true ) ) {
                return false;
            }
        }
        if ( count( array_unique( $settings['devices'] ) ) !== count( $settings['devices'] ) ) {
            return false;
        }
        $legacy = $settings['legacy_page_ids'] ?? null;
        if ( null !== $legacy && ( ! is_array( $legacy ) || array_values( $legacy ) !== $legacy
            || array_filter( $legacy, static fn( $id ) => ! is_int( $id ) || $id < 1 ) ) ) {
            return false;
        }
        foreach ( array( 'include_rules', 'exclude_rules' ) as $key ) {
            if ( ! is_array( $settings[ $key ] ?? null ) || count( $settings[ $key ] ) > 4096 || array_values( $settings[ $key ] ) !== $settings[ $key ] ) {
                return false;
            }
            foreach ( $settings[ $key ] as $rule ) {
                if ( ! is_array( $rule ) || array( 0, 1 ) !== array_keys( $rule ) ) {
                    return false;
                }
                list( $kind, $value ) = $rule;
                if ( 'id' === $kind ? ! is_int( $value ) || ! Config::id( $value ) :
                    ! in_array( $kind, array( 'exact', 'prefix' ), true ) || ! is_string( $value ) || $value !== self::path( str_replace( '%', '%25', $value ) ) ) {
                    return false;
                }
            }
            if ( strlen( self::rules_text( $settings[ $key ] ) ) > self::RULE_LIMIT ) {
                return false;
            }
        }
        return true;
    }

    /** Put the public WordPress query context in cached HTML without campaign data. */
    public static function page_token(): string {
        global $wp;
        $post = is_singular() ? get_queried_object() : null;
        $public = $post instanceof \WP_Post && 'publish' === $post->post_status
            && '' === $post->post_password && is_post_publicly_viewable( $post );
        $home_path = wp_parse_url( home_url( '/' ), PHP_URL_PATH );
        $path = self::path( trailingslashit( $home_path ?: '/' ) . ltrim( (string) ( $wp->request ?? '' ), '/' ) );
        $body = wp_json_encode( array( $public ? $post->ID : 0, $public ? $post->post_type : '', is_front_page(), $path ),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_AMP );
        return hash_hmac( 'sha256', 'tickloom-popups-page|' . $body, wp_salt( 'auth' ) ) . '.' . $body;
    }

    private static function page( string $token ): array {
        $parts = explode( '.', $token, 2 );
        if ( 2 !== count( $parts ) || ! hash_equals( hash_hmac( 'sha256', 'tickloom-popups-page|' . $parts[1], wp_salt( 'auth' ) ), $parts[0] ) ) {
            return array();
        }
        return json_decode( $parts[1], true ) ?: array();
    }

    private static function matches( array $rules, ?string $path, int $id ): bool {
        foreach ( $rules as list( $kind, $value ) ) {
            if ( 'id' === $kind ? $value === $id : ( null !== $path &&
                ( $value === $path || ( 'prefix' === $kind && ( '/' === $value || str_starts_with( $path, $value . '/' ) ) ) ) ) ) {
                return true;
            }
        }
        return false;
    }

    public static function allows( array $config, string $device, string $token ): bool {
        $settings = self::settings( $config );
        if ( count( $settings['devices'] ) !== count( self::DEVICES ) && ! in_array( $device, $settings['devices'], true ) ) {
            return false;
        }
        return self::allows_page( $settings, $token );
    }

    public static function allows_page( array $settings, string $token ): bool {
        $include = $settings['include_rules'];
        $exclude = $settings['exclude_rules'];
        $scope = $settings['display_scope'];
        $legacy = $settings['legacy_page_ids'] ?? null;
        if ( 'site' === $scope && ! $include && ! $exclude && null === $legacy ) {
            return true;
        }
        $page = self::page( $token );
        if ( ! $page ) {
            return false;
        }
        list( $id, $type, $home, $path ) = $page;
        if ( null !== $legacy && ! in_array( $id, $legacy, true ) ) {
            return false;
        }
        $matches_scope = match ( $scope ) {
            'site' => ! $include,
            'posts' => 'post' === $type,
            'pages' => 'page' === $type,
            'homepage' => $home,
        };
        return ! self::matches( $exclude, $path, $id ) && ( $matches_scope || self::matches( $include, $path, $id ) );
    }
}
