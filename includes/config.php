<?php

namespace Tickloom\Popups;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Config {
    public const SCHEMA = 2;
    public const COLORS = array(
        'background' => '#ffffff',
        'backdrop' => '#0c152a',
        'border' => '#dcdcde',
        'close_background' => '#f0f3f9',
        'close_color' => '#172033',
        'close_border_color' => '#dcdcde',
    );
    public const DIMENSIONS = array(
        'width' => array( 160, 2560, 544 ),
        'height' => array( 0, 2560, 0 ),
        'padding' => array( 0, 160, 20 ),
        'border_radius' => array( 0, 100, 12 ),
        'backdrop_opacity' => array( 0, 100, 74 ),
        'backdrop_blur' => array( 1, 24, 8 ),
        'close_background_opacity' => array( 0, 100, 100 ),
        'close_border_width' => array( 0, 12, 0 ),
    );
    public const BACKDROP_EFFECTS = array( 'color', 'blur' );
    public const CLOSE_X = array( 'left', 'center', 'right' );
    public const CLOSE_Y = array( 'top', 'bottom' );
    public const CLOSE_LIMIT = 86400;
    public const OPEN_LIMIT = 86400;
    public const SCROLL_LIMIT = 99999;
    public const VIEW_LIMIT = 100;
    public const VIEW_PERIODS = array( 'day' => 86400, 'week' => 604800, 'month' => 2592000 );
    private const ADDED_DEFAULTS = array(
        'open_after' => 0, 'scroll_after' => 0, 'cart_add_product' => 0, 'woo_coupon_id' => 0, 'display_style' => 'modal',
        'shared_timer' => false,
        'hide_for_subscribers' => false,
        'exit_intent' => false, 'view_limit' => 0, 'view_period' => 'week',
        'border_radius' => self::DIMENSIONS['border_radius'][2],
        'backdrop_effect' => 'color', 'backdrop_blur' => self::DIMENSIONS['backdrop_blur'][2],
        'background_close' => true, 'esc_close' => true, 'close_x' => 'right', 'close_y' => 'top',
        'close_background_opacity' => self::DIMENSIONS['close_background_opacity'][2],
        'close_border_width' => self::DIMENSIONS['close_border_width'][2],
        'close_border_color' => self::COLORS['close_border_color'],
        'custom_css' => array(),
    );
    public const CLOSE_LABEL_LIMIT = 40;
    public const MESSAGE_LIMIT = 10000;
    private const URL_LIMIT = 2048;

    public static function id( $value ): int {
        if ( ! is_int( $value ) && ( ! is_string( $value ) || strlen( $value ) > 19 || ! preg_match( '/^[1-9][0-9]*$/D', $value ) ) ) {
            return 0;
        }
        $id = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1, 'max_range' => min( PHP_INT_MAX, 9007199254740991 ) ) ) );
        return false === $id ? 0 : $id;
    }

    public static function field( array $input, string $name, int $max, string $default = '' ): string {
        $value = array_key_exists( $name, $input ) ? $input[ $name ] : $default;
        if ( ! is_string( $value ) || strlen( $value ) > $max * 4 || ! preg_match( '//u', $value ) || preg_match_all( '/./us', $value ) > $max ) {
            throw new InvalidArgumentException( esc_html__( 'A field has an invalid value or exceeds its length limit.', 'tickloom-popups' ) );
        }
        return $value;
    }

    public static function choice( array $input, string $name, array $choices, string $default ): string {
        $value = self::field( $input, $name, 24, $default );
        if ( ! in_array( $value, $choices, true ) ) {
            throw new InvalidArgumentException( esc_html__( 'Choose one of the available settings.', 'tickloom-popups' ) );
        }
        return $value;
    }

    public static function url( string $value ): string {
        $value = trim( $value );
        if ( '' === $value || strlen( $value ) > self::URL_LIMIT || preg_match( '/[\x00-\x20\x7f\\\\]/', $value ) ) {
            return '';
        }
        if ( '/' === $value[0] && ! str_starts_with( $value, '//' ) ) {
            $value = home_url( $value );
        }
        $parts = wp_parse_url( $value );
        if ( ! preg_match( '~^https?://~i', $value ) || ! is_array( $parts ) || empty( $parts['host'] ) || isset( $parts['user'] ) ) {
            return '';
        }
        $url = esc_url_raw( $value, array( 'http', 'https' ) );
        return strlen( $url ) <= self::URL_LIMIT ? $url : '';
    }

    public static function message( string $html ): string {
        $safe = wp_kses(
            $html,
            array(
                'p' => array(), 'br' => array(), 'strong' => array(), 'b' => array(), 'em' => array(), 'i' => array(),
                'h2' => array(), 'h3' => array(), 'h4' => array(), 'ul' => array(), 'ol' => array(), 'li' => array(),
                'blockquote' => array(), 'a' => array( 'href' => true ),
                'img' => array( 'class' => true, 'alt' => true ),
            ),
            array( 'http', 'https' )
        );
        $tags = new \WP_HTML_Tag_Processor( $safe );
        while ( $tags->next_tag() ) {
            if ( 'A' === $tags->get_tag() ) {
                $href = $tags->get_attribute( 'href' );
                $url = is_string( $href ) ? self::url( $href ) : '';
                if ( $url ) {
                    $tags->set_attribute( 'href', $url );
                } else {
                    $tags->remove_attribute( 'href' );
                }
            } elseif ( 'IMG' === $tags->get_tag() ) {
                $class = $tags->get_attribute( 'class' );
                $id = is_string( $class ) && preg_match( '/(?:^|\s)wp-image-([1-9][0-9]{0,18})(?=\s|$)/', $class, $match )
                    ? self::id( $match[1] ) : 0;
                $image = self::media( $id );
                if ( ! $image ) {
                    if ( $id ) {
                        $tags->set_attribute( 'class', 'wp-image-' . $id );
                    } else {
                        $tags->remove_attribute( 'class' );
                    }
                    $tags->set_attribute( 'hidden', true );
                    continue;
                }
                $alt = $tags->get_attribute( 'alt' );
                $tags->set_attribute( 'class', 'tickloom-popup-image wp-image-' . $id );
                $tags->set_attribute( 'src', $image['src'] );
                $tags->set_attribute( 'width', (string) $image['width'] );
                $tags->set_attribute( 'height', (string) $image['height'] );
                $tags->set_attribute( 'alt', is_string( $alt ) ? sanitize_text_field( $alt ) : $image['alt'] );
                $tags->set_attribute( 'decoding', 'async' );
                $tags->set_attribute( 'referrerpolicy', 'no-referrer' );
            }
        }
        return $tags->get_updated_html();
    }

    public static function media( int $id ): array {
        if ( ! $id ) {
            return array();
        }
        $image = get_post( $id );
        if ( ! $image || 'attachment' !== $image->post_type || ! in_array( $image->post_status, array( 'inherit', 'publish' ), true )
            || '' !== $image->post_password || ! in_array( $image->post_mime_type, array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif' ), true ) ) {
            return array();
        }
        if ( $image->post_parent ) {
            $parent = get_post( $image->post_parent );
            if ( ! $parent || 'publish' !== $parent->post_status || '' !== $parent->post_password || ! is_post_publicly_viewable( $parent ) ) {
                return array();
            }
        }
        $src = wp_get_attachment_image_src( $id, 'full' );
        $url = $src ? self::url( $src[0] ) : '';
        if ( ! $url || $src[1] < 1 || $src[2] < 1 || $src[1] > 16000 || $src[2] > 16000 ) {
            return array();
        }
        $alt = get_post_meta( $id, '_wp_attachment_image_alt', true );
        return array( 'src' => $url, 'width' => (int) $src[1], 'height' => (int) $src[2],
            'alt' => is_string( $alt ) && strlen( $alt ) <= 2048 ? sanitize_text_field( $alt ) : '' );
    }

    private static function color( string $raw, string $fallback ): string {
        $raw = trim( $raw );
        if ( '' === $raw ) {
            return $fallback;
        }
        $hex = sanitize_hex_color( str_starts_with( $raw, '#' ) ? $raw : '#' . $raw );
        if ( ! $hex ) {
            throw new InvalidArgumentException( esc_html__( 'Use hexadecimal colors in the format #123456.', 'tickloom-popups' ) );
        }
        return strtolower( $hex );
    }

    public static function integer( array $input, string $key, int $min, int $max, int $default, ?int $previous = null ): int {
        $raw = self::field( $input, $key, max( 5, strlen( (string) $max ) ), (string) ( $previous ?? $default ) );
        $value = '' === $raw ? $default : filter_var( $raw, FILTER_VALIDATE_INT, array( 'options' => array(
            'min_range' => $min, 'max_range' => $max,
        ) ) );
        if ( false === $value ) {
            throw new InvalidArgumentException( esc_html( sprintf(
                /* translators: 1: minimum value, 2: maximum value. */
                __( 'Enter a whole number from %1$d to %2$d.', 'tickloom-popups' ), $min, $max
            ) ) );
        }
        return $value;
    }

    public static function from_form( array $input, array $previous ): array {
        $colors = array();
        foreach ( self::COLORS as $key => $default ) {
            $colors[ $key ] = self::color( self::field( $input, $key, 12, $previous[ $key ] ?? $default ), $default );
        }
        $dimensions = array();
        foreach ( self::DIMENSIONS as $key => list( $min, $max, $default ) ) {
            $dimensions[ $key ] = self::integer( $input, $key, $min, $max, $default, $previous[ $key ] ?? null );
        }
        $message = self::message( self::field( $input, 'message_html', self::MESSAGE_LIMIT ) );
        self::field( array( 'message_html' => $message ), 'message_html', self::MESSAGE_LIMIT );
        $collect = '1' === self::choice( $input, 'collect_email', array( '', '1' ),
            ! isset( $input['lead_controls'] ) && ! empty( $previous['collect_email'] ) ? '1' : '' );
        $consent = sanitize_text_field( self::field( $input, 'lead_consent', 600, $previous['lead_consent'] ?? '' ) );
        $measure = '1' === self::choice( $input, 'measure_popup', array( '', '1' ),
            ! isset( $input['statistics_controls'] ) && ! empty( $previous['measure_popup'] ) ? '1' : '' );
        $variant = self::message( self::field( $input, 'message_variant', self::MESSAGE_LIMIT, $previous['message_variant'] ?? '' ) );
        self::field( array( 'message_variant' => $variant ), 'message_variant', self::MESSAGE_LIMIT );
        if ( $collect && '' === $consent ) {
            throw new InvalidArgumentException( esc_html__( 'Enter a consent statement to collect email addresses.', 'tickloom-popups' ) );
        }
        $coupon = self::integer( $input, 'woo_coupon_id', 0, 9007199254740991, 0, $previous['woo_coupon_id'] ?? null );
        if ( $coupon && $coupon !== ( $previous['woo_coupon_id'] ?? 0 )
            && ( ! Woo_Coupon::available() || ! Woo_Coupon::valid_id( $coupon ) || ! current_user_can( 'edit_post', $coupon ) ) ) {
            throw new InvalidArgumentException( esc_html__( 'Choose a published WooCommerce coupon you can edit.', 'tickloom-popups' ) );
        }
        $timer = Countdown::from_form( $input, $previous );
        $shared = '1' === self::choice( $input, 'shared_timer', array( '', '1' ), empty( $previous['shared_timer'] ) ? '' : '1' );
        if ( $shared && ( '' === $timer || ( ( empty( $previous['shared_timer'] ) || $timer !== ( $previous['countdown_id'] ?? '' ) )
            && ! Countdown::shared_deadline( $timer ) ) ) ) {
            throw new InvalidArgumentException( esc_html__( 'Choose an active fixed Tickloom timer for the shared deadline.', 'tickloom-popups' ) );
        }
        return array(
            'schema_version' => self::SCHEMA,
            'config_revision' => ( $previous['config_revision'] ?? 0 ) + 1,
            'paused' => '1' === self::choice( $input, 'paused', array( '', '1' ), '' ),
            'message_html' => $message,
            'collect_email' => $collect,
            'lead_consent' => $consent,
            'measure_popup' => $measure,
            'external_form' => Forms::input( $input, $previous['external_form'] ?? array() ),
            'hide_for_subscribers' => isset( $input['subscriber_controls'] ) && Forms::signups_available()
                ? '1' === self::choice( $input, 'hide_for_subscribers', array( '', '1' ), '' ) : ! empty( $previous['hide_for_subscribers'] ),
            'utm' => Targeting::utm_input( $input, $previous['utm'] ?? array() ),
            'message_variant' => $variant,
            'custom_css' => array_key_exists( 'custom_css', $input )
                ? Custom_CSS::parse( self::field( $input, 'custom_css', Custom_CSS::LIMIT ) )
                : ( $previous['custom_css'] ?? array() ),
            'size_mode' => self::choice( $input, 'size_mode', array( 'auto', 'fixed' ), $previous['size_mode'] ?? 'auto' ),
            'display_style' => self::choice( $input, 'display_style', array( 'modal', 'panel' ), $previous['display_style'] ?? 'modal' ),
            'backdrop_effect' => self::choice( $input, 'backdrop_effect', self::BACKDROP_EFFECTS, $previous['backdrop_effect'] ?? 'color' ),
            'close_label' => sanitize_text_field( self::field( $input, 'close_label', self::CLOSE_LABEL_LIMIT, $previous['close_label'] ?? '' ) ),
            'hide_close' => '1' === self::choice( $input, 'hide_close', array( '', '1' ),
                ! isset( $input['closing_controls'] ) && ! empty( $previous['hide_close'] ) ? '1' : '' ),
            'background_close' => self::dismissal_checkbox( $input, $previous, 'background_close' ),
            'esc_close' => self::dismissal_checkbox( $input, $previous, 'esc_close' ),
            'close_x' => self::choice( $input, 'close_x', self::CLOSE_X, $previous['close_x'] ?? 'right' ),
            'close_y' => self::choice( $input, 'close_y', self::CLOSE_Y, $previous['close_y'] ?? 'top' ),
            'close_after' => self::integer( $input, 'close_after', 0, self::CLOSE_LIMIT, 0, $previous['close_after'] ?? null ),
            'open_after' => self::integer( $input, 'open_after', 0, self::OPEN_LIMIT, 0, $previous['open_after'] ?? null ),
            'scroll_after' => self::integer( $input, 'scroll_after', 0, self::SCROLL_LIMIT, 0, $previous['scroll_after'] ?? null ),
            'cart_add_product' => self::integer( $input, 'cart_add_product', 0, 9007199254740991, 0, $previous['cart_add_product'] ?? null ),
            'woo_coupon_id' => $coupon,
            'view_limit' => self::integer( $input, 'view_limit', 0, self::VIEW_LIMIT, 0, $previous['view_limit'] ?? null ),
            'view_period' => self::choice( $input, 'view_period', array_keys( self::VIEW_PERIODS ), $previous['view_period'] ?? 'week' ),
            'exit_intent' => '1' === self::choice( $input, 'exit_intent', array( '', '1' ),
                ! isset( $input['opening_controls'] ) && ! empty( $previous['exit_intent'] ) ? '1' : '' ),
            'mobile_exit' => '1' === self::choice( $input, 'mobile_exit', array( '', '1' ),
                ! isset( $input['opening_controls'] ) && ! empty( $previous['mobile_exit'] ) ? '1' : '' ),
            'countdown_id' => $timer,
            'shared_timer' => $shared,
            'targeting' => Targeting::from_form( $input, $previous ),
            'schedule' => Schedule::from_form( $input, $previous['schedule']['timezone'] ?? wp_timezone_string() ),
        ) + $colors + $dimensions;
    }

    private static function dismissal_checkbox( array $input, array $previous, string $key ): bool {
        $checked = ! isset( $input['dismissal_controls'] ) && ( $previous[ $key ] ?? true );
        return '1' === self::choice( $input, $key, array( '', '1' ), $checked ? '1' : '' );
    }

    /** Read version-one metadata without rewriting it until the next successful save. */
    public static function stored( $value ): array {
        if ( is_array( $value ) && 1 === ( $value['schema_version'] ?? null ) ) {
            $heading = is_string( $value['public_heading'] ?? null ) ? $value['public_heading'] : '';
            $message = is_string( $value['message_html'] ?? null ) ? $value['message_html'] : '';
            $media = self::id( $value['media_id'] ?? 0 );
            $accent = is_string( $value['accent'] ?? null ) ? sanitize_hex_color( $value['accent'] ) : '';
            $value = array(
                'schema_version' => self::SCHEMA,
                'size_mode' => 'fixed',
                'width' => array( 'compact' => 384, 'wide' => 768 )[ is_string( $value['size'] ?? null ) ? $value['size'] : '' ] ?? self::DIMENSIONS['width'][2],
                'border' => $accent ?: '#3858a1',
                'message_html' => ( $heading ? '<h2>' . esc_html( $heading ) . '</h2>' : '' )
                    . ( $media ? '<p><img class="wp-image-' . $media . '"></p>' : '' ) . $message,
            ) + array_intersect_key( $value, array_flip( array(
                'config_revision', 'paused', 'schedule', 'targeting', 'close_label', 'hide_close', 'close_after', 'countdown_id',
            ) ) ) + self::COLORS + array_map( static fn( array $limits ): int => $limits[2], self::DIMENSIONS );
        }
        if ( ! self::valid( $value ) ) {
            return array();
        }
        $value['targeting'] = Targeting::settings( $value );
        return $value + self::ADDED_DEFAULTS;
    }

    public static function valid( $value ): bool {
        if ( ! is_array( $value ) ) {
            return false;
        }
        $value += self::ADDED_DEFAULTS;
        if ( self::SCHEMA !== ( $value['schema_version'] ?? null )
            || ! is_int( $value['config_revision'] ?? null ) || $value['config_revision'] < 1
            || ! is_bool( $value['paused'] ?? null ) || ! Schedule::valid( $value['schedule'] ?? null )
            || ! Custom_CSS::valid( $value['custom_css'] )
            || ! in_array( $value['size_mode'] ?? null, array( 'auto', 'fixed' ), true )
            || ! in_array( $value['display_style'], array( 'modal', 'panel' ), true )
            || ! is_bool( $value['shared_timer'] )
            || ! in_array( $value['backdrop_effect'], self::BACKDROP_EFFECTS, true )
            || ! in_array( $value['close_x'], self::CLOSE_X, true ) || ! in_array( $value['close_y'], self::CLOSE_Y, true )
            || ! is_bool( $value['background_close'] ) || ! is_bool( $value['esc_close'] )
            || ! Targeting::valid( Targeting::settings( $value ) )
            || ! is_int( $value['open_after'] ) || $value['open_after'] < 0 || $value['open_after'] > self::OPEN_LIMIT
            || ! is_int( $value['scroll_after'] ) || $value['scroll_after'] < 0 || $value['scroll_after'] > self::SCROLL_LIMIT
            || ! is_int( $value['cart_add_product'] ) || $value['cart_add_product'] < 0 || $value['cart_add_product'] > 9007199254740991
            || ! is_int( $value['woo_coupon_id'] ) || $value['woo_coupon_id'] < 0 || $value['woo_coupon_id'] > 9007199254740991
            || ! is_bool( $value['exit_intent'] )
            || ! is_int( $value['view_limit'] ) || $value['view_limit'] < 0 || $value['view_limit'] > self::VIEW_LIMIT
            || ! in_array( $value['view_period'], array_keys( self::VIEW_PERIODS ), true )
            || ! is_bool( $value['hide_close'] ?? false ) || ! is_int( $value['close_after'] ?? 0 )
            || ( $value['close_after'] ?? 0 ) < 0 || ( $value['close_after'] ?? 0 ) > self::CLOSE_LIMIT ) {
            return false;
        }
        if ( ! Forms::valid( $value['external_form'] ?? array() ) || ! is_bool( $value['hide_for_subscribers'] ) ) return false;
        if ( isset( $value['utm'] ) && ( ! is_array( $value['utm'] ) || ! Targeting::matches_utm( $value['utm'], $value['utm'] ) ) ) {
            return false;
        }
        foreach ( self::COLORS as $key => $default ) {
            if ( ! is_string( $value[ $key ] ?? null ) || ! sanitize_hex_color( $value[ $key ] ) ) {
                return false;
            }
        }
        foreach ( self::DIMENSIONS as $key => list( $min, $max ) ) {
            if ( ! is_int( $value[ $key ] ?? null ) || $value[ $key ] < $min || $value[ $key ] > $max ) {
                return false;
            }
        }
        try {
            if ( ! isset( $value['message_html'] ) ) {
                return false;
            }
            self::field( $value, 'message_html', self::MESSAGE_LIMIT );
            self::field( $value, 'close_label', self::CLOSE_LABEL_LIMIT );
            self::field( $value, 'countdown_id', 200 );
            self::field( $value, 'message_variant', self::MESSAGE_LIMIT );
            if ( ! is_bool( $value['measure_popup'] ?? false ) || ! is_bool( $value['mobile_exit'] ?? false ) ) {
                return false;
            }
            $consent = self::field( $value, 'lead_consent', 600 );
            if ( ! is_bool( $value['collect_email'] ?? false ) || ( ! empty( $value['collect_email'] ) && '' === $consent ) ) {
                return false;
            }
        } catch ( InvalidArgumentException $error ) {
            return false;
        }
        return true;
    }

    private static function foreground( string $background ): string {
        $hex = substr( $background, 1 );
        if ( 3 === strlen( $hex ) ) {
            $hex = preg_replace( '/(.)/', '$1$1', $hex );
        }
        $channels = array_map( static function ( string $pair ): float {
            $channel = hexdec( $pair ) / 255;
            return $channel <= 0.04045 ? $channel / 12.92 : pow( ( $channel + 0.055 ) / 1.055, 2.4 );
        }, str_split( $hex, 2 ) );
        return $channels[0] * 0.2126 + $channels[1] * 0.7152 + $channels[2] * 0.0722 >= 0.179 ? '#000000' : '#ffffff';
    }

    public static function presentation( array $value ): array {
        $value += self::ADDED_DEFAULTS;
        $presentation = array(
            'message' => Countdown::render_shortcodes( self::message( $value['message_html'] ) ),
            'sizeMode' => $value['size_mode'],
            'width' => $value['width'],
            'height' => $value['height'],
            'padding' => $value['padding'],
            'borderRadius' => $value['border_radius'] ?? self::DIMENSIONS['border_radius'][2],
            'backdropOpacity' => $value['backdrop_opacity'],
            'backdropEffect' => $value['backdrop_effect'],
            'backdropBlur' => $value['backdrop_blur'],
            'background' => $value['background'],
            'foreground' => self::foreground( $value['background'] ),
            'backdrop' => $value['backdrop'],
            'border' => $value['border'],
            'closeBackground' => $value['close_background'],
            'closeBackgroundOpacity' => $value['close_background_opacity'],
            'closeColor' => $value['close_color'],
            'closeBorderWidth' => $value['close_border_width'],
            'closeBorderColor' => $value['close_border_color'],
            'closeLabel' => sanitize_text_field( $value['close_label'] ?? '' ),
            'hideClose' => $value['hide_close'] ?? false,
            'backgroundClose' => $value['background_close'],
            'escClose' => $value['esc_close'],
            'closeX' => $value['close_x'],
            'closeY' => $value['close_y'],
            'closeAfter' => $value['close_after'] ?? 0,
        );
        if ( ! empty( $value['view_limit'] ) ) {
            $presentation['frequency'] = array( 'limit' => $value['view_limit'], 'seconds' => self::VIEW_PERIODS[ $value['view_period'] ] );
        }
        if ( 'panel' === $value['display_style'] ) {
            $presentation['displayStyle'] = 'panel';
        }
        if ( $value['custom_css'] ) {
            $styles = $value['custom_css'];
            if ( isset( $styles['background-color'] ) && ! isset( $styles['color'] ) ) {
                $styles['color'] = self::foreground( $styles['background-color'] );
            }
            $presentation['customCss'] = $styles;
        }
        return $presentation;
    }
}
