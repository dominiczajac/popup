<?php

namespace Tickloom\Popups;

use InvalidArgumentException;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Presets contain an explicit, reusable subset of editor fields, never a campaign. */
final class Presets {
    public const OPTION = 'tickloom_popups_presets';
    public const NAME_LIMIT = 80;
    private const LIMIT = 30;

    public static function fields(): array {
        return array_merge( array( 'message_html', 'custom_css', 'size_mode', 'display_style', 'backdrop_effect', 'close_label', 'hide_close', 'close_x', 'close_y' ),
            array_keys( Config::COLORS ), array_keys( Config::DIMENSIONS ) );
    }

    private static function name( array $input ): string {
        $name = Config::field( $input, 'preset_name', self::NAME_LIMIT );
        if ( strlen( $name ) > self::NAME_LIMIT ) {
            throw new InvalidArgumentException( esc_html__( 'A field has an invalid value or exceeds its length limit.', 'tickloom-popups' ) );
        }
        return trim( preg_replace( '/\s+/u', ' ', sanitize_text_field( $name ) ) );
    }

    private static function key( string $name ): string {
        // The same site can have editors using different interface locales.
        $base = remove_accents( $name, 'en_US' );
        return hash( 'sha256', function_exists( 'mb_strtolower' ) ? mb_strtolower( $base, 'UTF-8' ) : strtolower( $base ) );
    }

    private static function records(): array {
        $raw = get_option( self::OPTION, array() );
        $records = array();
        if ( ! is_array( $raw ) ) {
            return $records;
        }
        foreach ( array_slice( $raw, 0, self::LIMIT, true ) as $id => $entry ) {
            if ( ! is_string( $id ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $id ) || ! is_array( $entry )
                || ! is_string( $entry['name'] ?? null ) || ! is_array( $entry['fields'] ?? null ) ) {
                continue;
            }
            try {
                $name = self::name( array( 'preset_name' => $entry['name'] ) );
                if ( '' !== $name && self::key( $name ) === $id ) {
                    $records[ $id ] = array( 'name' => $name, 'fields' => $entry['fields'] );
                }
            } catch ( InvalidArgumentException $error ) {
                continue;
            }
        }
        return $records;
    }

    /** Keep only safe HTML plus public Media Library references, never a resolved image URL. */
    private static function reusable_message( string $html ): string {
        $parts = wp_html_split( $html );
        $timers = '/' . get_shortcode_regex( array( 'tickloom_timer', 'ecd_timer' ) ) . '/s';
        foreach ( $parts as $index => $part ) {
            if ( 0 === $index % 2 ) {
                // Inactive/escaped timer shortcodes are omitted as well as live ones.
                $parts[ $index ] = preg_replace( $timers, '', $part ) ?? '';
                continue;
            }
            $tag = new \WP_HTML_Tag_Processor( $part );
            if ( ! $tag->next_tag( 'IMG' ) ) {
                continue;
            }
            $class = $tag->get_attribute( 'class' );
            $alt = $tag->get_attribute( 'alt' );
            // Config::message() writes the canonical class and src only for a public attachment.
            $parts[ $index ] = is_string( $class ) && preg_match( '/\Atickloom-popup-image wp-image-([1-9][0-9]{0,18})\z/', $class, $match )
                && is_string( $tag->get_attribute( 'src' ) )
                ? '<img class="wp-image-' . esc_attr( $match[1] ) . '" alt="' . esc_attr( is_string( $alt ) ? $alt : '' ) . '">'
                : '';
        }
        return implode( '', $parts );
    }

    /** Validate through the normal popup editor, without passing its excluded fields. */
    private static function snapshot( array $input ): array {
        $keys = array_flip( self::fields() );
        $config = Config::from_form( array_intersect_key( $input, $keys ), array() );
        $fields = array_intersect_key( $config, $keys );
        $fields['message_html'] = self::reusable_message( $config['message_html'] );
        $fields['custom_css'] = Custom_CSS::text( $config['custom_css'] );
        $fields['hide_close'] = $config['hide_close'] ? '1' : '';
        return array_map( static fn( $value ): string => (string) $value, $fields );
    }

    /** The zero slot is reserved for preset writes. Real popup IDs are always positive. */
    private static function locked( callable $work ): int {
        return Repository::locked( 0, static function () use ( $work ): int {
            wp_cache_delete( self::OPTION, 'options' );
            wp_cache_delete( 'notoptions', 'options' );
            return $work();
        }, 1 );
    }

    public static function names(): array {
        return array_map( static fn( array $entry ): string => $entry['name'], self::records() );
    }

    public static function save( array $input ): string {
        $name = self::name( $input );
        if ( '' === $name ) {
            throw new InvalidArgumentException( esc_html__( 'Enter a preset name.', 'tickloom-popups' ) );
        }
        $id = self::key( $name );
        $fields = self::snapshot( $input );
        self::locked( static function () use ( $id, $name, $fields ): int {
            $records = self::records();
            if ( isset( $records[ $id ] ) ) {
                throw new InvalidArgumentException( esc_html__( 'A preset with this name already exists.', 'tickloom-popups' ) );
            }
            if ( count( $records ) >= self::LIMIT ) {
                throw new InvalidArgumentException( esc_html__( 'Remove a preset before saving another one.', 'tickloom-popups' ) );
            }
            $records[ $id ] = array( 'name' => $name, 'fields' => $fields );
            self::write( $records );
            return 1;
        } );
        return $id;
    }

    public static function load( string $id ): array {
        $entry = self::records()[ $id ] ?? null;
        if ( ! $entry ) {
            throw new InvalidArgumentException( esc_html__( 'This preset is no longer available.', 'tickloom-popups' ) );
        }
        $fields = self::snapshot( $entry['fields'] );
        // Resolve current public media from the stored reference before updating the editor.
        $fields['message_html'] = Config::message( $fields['message_html'] );
        return $fields;
    }

    public static function remove( string $id ): void {
        self::locked( static function () use ( $id ): int {
            $records = self::records();
            if ( ! isset( $records[ $id ] ) ) {
                throw new InvalidArgumentException( esc_html__( 'This preset is no longer available.', 'tickloom-popups' ) );
            }
            unset( $records[ $id ] );
            self::write( $records );
            return 1;
        } );
    }

    private static function write( array $records ): void {
        if ( ! update_option( self::OPTION, $records, false ) ) {
            throw new RuntimeException( esc_html__( 'WordPress could not update the presets. Try again.', 'tickloom-popups' ) );
        }
    }
}
