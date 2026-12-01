<?php

namespace Tickloom\Popups;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Config {
    public const SCHEMA = 1;
    public const PRESETS = array( 'simple', 'image', 'coupon' );
    public const SIZES = array( 'compact', 'standard', 'wide' );
    public const CLOSE_LIMIT = 86400;
    public const CLOSE_LABEL_LIMIT = 40;
    private const MESSAGE_LIMIT = 5000;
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
            array( 'p' => array(), 'br' => array(), 'strong' => array(), 'b' => array(), 'em' => array(), 'i' => array(),
                'ul' => array(), 'ol' => array(), 'li' => array(), 'a' => array( 'href' => true ) ),
            array( 'http', 'https' )
        );
        $links = new \WP_HTML_Tag_Processor( $safe );
        while ( $links->next_tag( 'a' ) ) {
            $href = $links->get_attribute( 'href' );
            if ( ! is_string( $href ) ) {
                continue;
            }
            $url = self::url( $href );
            if ( $url ) {
                $links->set_attribute( 'href', $url );
            } else {
                $links->remove_attribute( 'href' );
            }
        }
        return $links->get_updated_html();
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
        $src = wp_get_attachment_image_src( $id, 'medium_large' );
        $url = $src ? self::url( $src[0] ) : '';
        if ( ! $url || $src[1] < 1 || $src[2] < 1 || $src[1] > 2560 || $src[2] > 2560 ) {
            return array();
        }
        $alt = get_post_meta( $id, '_wp_attachment_image_alt', true );
        return array( 'src' => $url, 'width' => (int) $src[1], 'height' => (int) $src[2],
            'alt' => is_string( $alt ) && strlen( $alt ) <= 2048 ? sanitize_text_field( $alt ) : '' );
    }

    public static function from_form( array $input, array $previous ): array {
        $kind = self::choice( $input, 'kind', array( 'offer', 'coupon' ), 'offer' );
        $heading = sanitize_text_field( self::field( $input, 'public_heading', 160 ) );
        $code = 'coupon' === $kind ? sanitize_text_field( self::field( $input, 'coupon_code', 128 ) ) : '';
        if ( '' === $heading || ( 'coupon' === $kind && '' === $code ) ) {
            throw new InvalidArgumentException( esc_html__( 'Enter a public heading and a code for coupon popups.', 'tickloom-popups' ) );
        }
        $label = sanitize_text_field( self::field( $input, 'cta_label', 120 ) );
        $raw_url = trim( self::field( $input, 'cta_url', self::URL_LIMIT ) );
        $url = self::url( $raw_url );
        if ( ( '' !== $raw_url && ! $url ) || ( ( '' === $label ) !== ( '' === $url ) ) ) {
            throw new InvalidArgumentException( esc_html__( 'Enter both a button label and a valid HTTP or HTTPS address, or leave both empty.', 'tickloom-popups' ) );
        }
        $raw_media = self::field( $input, 'media_id', 19 );
        $media = self::id( $raw_media );
        if ( '' !== $raw_media && ( ! $media || ! self::media( $media ) ) ) {
            throw new InvalidArgumentException( esc_html__( 'Select a public image from the Media Library with valid dimensions.', 'tickloom-popups' ) );
        }
        $accent = self::field( $input, 'accent', 7 );
        if ( '' !== $accent && ! sanitize_hex_color( $accent ) ) {
            throw new InvalidArgumentException( esc_html__( 'Enter a valid HEX accent color.', 'tickloom-popups' ) );
        }
        $message = self::message( self::field( $input, 'message_html', self::MESSAGE_LIMIT ) );
        self::field( array( 'message_html' => $message ), 'message_html', self::MESSAGE_LIMIT );
        $close_delay = Config::field( $input, 'close_after', 5, (string) ( $previous['close_after'] ?? 0 ) );
        $seconds = '' === $close_delay ? 0 : filter_var( $close_delay, FILTER_VALIDATE_INT, array( 'options' => array(
            'min_range' => 0, 'max_range' => self::CLOSE_LIMIT,
        ) ) );
        if ( false === $seconds ) {
            throw new InvalidArgumentException( esc_html__( 'Enter a whole number from 0 to 86400 for automatic closing.', 'tickloom-popups' ) );
        }
        return array(
            'schema_version' => self::SCHEMA,
            'config_revision' => ( $previous['config_revision'] ?? 0 ) + 1,
            'paused' => '1' === self::choice( $input, 'paused', array( '', '1' ), '' ),
            'kind' => $kind,
            'public_heading' => $heading,
            'message_html' => $message,
            'media_id' => $media,
            'cta_label' => $label,
            'cta_url' => $url,
            'new_tab' => '1' === self::choice( $input, 'new_tab', array( '', '1' ), '' ),
            'coupon_code' => $code,
            'preset' => self::choice( $input, 'preset', self::PRESETS, 'simple' ),
            'size' => self::choice( $input, 'size', self::SIZES, 'standard' ),
            'accent' => $accent,
            'close_label' => sanitize_text_field( self::field( $input, 'close_label', self::CLOSE_LABEL_LIMIT, $previous['close_label'] ?? '' ) ),
            'hide_close' => '1' === self::choice( $input, 'hide_close', array( '', '1' ),
                ! isset( $input['closing_controls'] ) && ! empty( $previous['hide_close'] ) ? '1' : '' ),
            'close_after' => $seconds,
            'countdown_id' => Countdown::from_form( $input, $previous ),
            'targeting' => Targeting::from_form( $input, $previous ),
            'schedule' => Schedule::from_form( $input, $previous['schedule']['timezone'] ?? wp_timezone_string() ),
        );
    }

    public static function valid( $value ): bool {
        if ( ! is_array( $value ) || self::SCHEMA !== ( $value['schema_version'] ?? null )
            || ! is_int( $value['config_revision'] ?? null ) || $value['config_revision'] < 1
            || ! is_bool( $value['paused'] ?? null ) || ! is_bool( $value['new_tab'] ?? null )
            || ! is_int( $value['media_id'] ?? null ) || $value['media_id'] < 0
            || ! in_array( $value['kind'] ?? null, array( 'offer', 'coupon' ), true )
            || ! in_array( $value['preset'] ?? null, self::PRESETS, true )
            || ! in_array( $value['size'] ?? null, self::SIZES, true ) || ! Schedule::valid( $value['schedule'] ?? null )
            || ! Targeting::valid( Targeting::settings( $value ) )
            || ! is_bool( $value['hide_close'] ?? false ) || ! is_int( $value['close_after'] ?? 0 )
            || ( $value['close_after'] ?? 0 ) < 0 || ( $value['close_after'] ?? 0 ) > self::CLOSE_LIMIT ) {
            return false;
        }
        try {
            foreach ( array( 'public_heading' => 160, 'message_html' => self::MESSAGE_LIMIT, 'cta_label' => 120, 'cta_url' => self::URL_LIMIT, 'coupon_code' => 128, 'accent' => 7 ) as $key => $limit ) {
                if ( ! array_key_exists( $key, $value ) ) {
                    return false;
                }
                self::field( $value, $key, $limit );
            }
            self::field( $value, 'close_label', self::CLOSE_LABEL_LIMIT );
            self::field( $value, 'countdown_id', 200 );
        } catch ( InvalidArgumentException $error ) {
            return false;
        }
        return '' !== trim( $value['public_heading'] ) && ( 'offer' === $value['kind'] || '' !== trim( $value['coupon_code'] ) )
            && ( '' === $value['accent'] || (bool) sanitize_hex_color( $value['accent'] ) )
            && ( ( '' === $value['cta_label'] && '' === $value['cta_url'] ) || ( '' !== $value['cta_label'] && '' !== self::url( $value['cta_url'] ) ) );
    }

    public static function presentation( array $value ): array {
        return array(
            'heading' => sanitize_text_field( $value['public_heading'] ),
            'message' => self::message( $value['message_html'] ),
            'image' => self::media( $value['media_id'] ) ?: null,
            'ctaLabel' => sanitize_text_field( $value['cta_label'] ),
            'ctaUrl' => self::url( $value['cta_url'] ),
            'newTab' => $value['new_tab'],
            'coupon' => 'coupon' === $value['kind'] ? sanitize_text_field( $value['coupon_code'] ) : '',
            'preset' => $value['preset'],
            'size' => $value['size'],
            'accent' => $value['accent'],
            'closeLabel' => sanitize_text_field( $value['close_label'] ?? '' ),
            'hideClose' => $value['hide_close'] ?? false,
            'closeAfter' => $value['close_after'] ?? 0,
        );
    }
}
