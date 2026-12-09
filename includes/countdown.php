<?php

namespace Tickloom\Popups;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Read saved timers for popup deadlines and embedded countdowns. */
final class Countdown {
    public static function available(): bool {
        return class_exists( '\\Email_Countdown_Timer_Config', false )
            && is_callable( array( '\\Email_Countdown_Timer_Config', 'id' ) )
            && is_callable( array( '\\Email_Countdown_Timer_Config', 'normalize' ) )
            && is_callable( array( '\\Email_Countdown_Timer_Config', 'deadline' ) );
    }

    private static function timers(): array {
        $timers = self::available() ? get_option( 'easy_countdown_timers', array() ) : array();
        return is_array( $timers ) ? $timers : array();
    }

    private static function timestamp( string $id, $timer ): int {
        if ( '' === $id || strlen( $id ) > 200 || ! is_array( $timer ) || \Email_Countdown_Timer_Config::id( $id ) !== $id ) {
            return 0;
        }
        if ( in_array( $timer['schedule_mode'] ?? '', array( 'evergreen', 'shipping' ), true ) ) {
            return 0;
        }
        try {
            $config = \Email_Countdown_Timer_Config::normalize( $timer );
            return max( 0, \Email_Countdown_Timer_Config::deadline( $config ) );
        } catch ( \Throwable $error ) {
            // Invalid legacy records and incompatible installations have no usable deadline.
            return 0;
        }
    }

    public static function deadline( string $id ): int {
        return '' === $id ? 0 : self::timestamp( $id, self::timers()[ $id ] ?? null );
    }

    public static function shared_deadline( string $id ): int {
        return is_callable( array( '\\Email_Countdown_Timer_Campaign', 'deadline' ) )
            ? \Email_Countdown_Timer_Campaign::deadline( $id ) : 0;
    }

    /** Null leaves an ordinary offer open; zero means a required campaign is unavailable. */
    public static function offer_deadline( array $config ): ?int {
        $id = $config['countdown_id'] ?? '';
        return empty( $config['shared_timer'] ) ? ( self::deadline( $id ) ?: null ) : self::shared_deadline( $id );
    }

    public static function choices( string $selected ): array {
        $choices = array();
        foreach ( self::timers() as $id => $timer ) {
            $id = (string) $id;
            if ( ( ! empty( $timer['archived'] ) && $id !== $selected ) || ! self::timestamp( $id, $timer ) ) {
                continue;
            }
            $name = $timer['campaign_name'] ?? '';
            $choices[ $id ] = is_string( $name ) && '' !== $name ? $name : $id;
        }
        return $choices;
    }

    public static function render_shortcodes( string $message ): string {
        if ( ! str_contains( $message, '[' ) || ! self::available()
            || ! is_callable( array( '\Email_Countdown_Timer_Frame', 'url' ) ) ) {
            return $message;
        }
        $parts = wp_html_split( $message );
        $pattern = '/' . get_shortcode_regex( array( 'tickloom_timer', 'ecd_timer' ) ) . '/s';
        // At most 4,000 extra bytes on top of the stored message keep it within the browser's limit.
        $remaining = 4000;
        $timers = self::timers();
        $embeds = array();
        foreach ( $parts as $index => $part ) {
            if ( $index % 2 ) {
                continue;
            }
            $parts[ $index ] = preg_replace_callback( $pattern, static function ( array $match ) use ( $timers, &$remaining, &$embeds ): string {
                if ( '[' === $match[1] && ']' === $match[6] ) {
                    return substr( $match[0], 1, -1 );
                }
                $atts = shortcode_parse_atts( html_entity_decode( $match[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
                $id = $atts['id'] ?? '';
                if ( ! is_string( $id ) || strlen( $id ) > 200 ) {
                    return $match[0];
                }
                $embed = $embeds[ $id ] ??= self::shortcode_frame( $id, $timers[ $id ] ?? null );
                $added = max( 0, strlen( $embed ) - strlen( $match[0] ) );
                if ( '' === $embed || $added > $remaining ) {
                    return $match[0];
                }
                $remaining -= $added;
                return $embed;
            }, $part );
        }
        return implode( '', $parts );
    }

    private static function shortcode_frame( string $id, $timer ): string {
        if ( ! self::timestamp( $id, $timer ) || ! empty( $timer['archived'] ) ) {
            return '';
        }
        try {
            $config = \Email_Countdown_Timer_Config::normalize( $timer );
            $size = ( new \Email_Countdown_Timer_Renderer() )->measure( $config, \Email_Countdown_Timer_Config::deadline( $config ), time() );
        } catch ( \Throwable $error ) {
            return '';
        }
        $width = (int) $size['width'];
        $height = (int) $size['height'];
        if ( $width < 1 || $height < 1 ) {
            return '';
        }
        $frame = '\\Email_Countdown_Timer_Frame';
        // The companion's transparent frame supports instant digit updates in reduced-motion mode.
        $transparent = is_callable( array( $frame, 'transparent_url' ) );
        $url = $transparent ? $frame::transparent_url( $id ) : $frame::url( $id );
        $style = "aspect-ratio:$width/$height";
        $background = $transparent ? sanitize_hex_color( $config['bg'] ?? '' ) : '';
        if ( $background ) {
            $style .= ';background-color:' . $background;
        }
        return sprintf(
            '<iframe class="tickloom-popup-timer" src="%s" title="%s" width="%d" height="%d" style="%s" loading="lazy" sandbox="allow-scripts" referrerpolicy="no-referrer" tabindex="-1"></iframe>',
            esc_url( wp_make_link_relative( $url ) ),
            esc_attr__( 'Countdown timer', 'tickloom-popups' ),
            $width, $height, esc_attr( $style )
        );
    }

    public static function from_form( array $input, array $previous ): string {
        $existing = $previous['countdown_id'] ?? '';
        $id = Config::field( $input, 'countdown_id', 200, $existing );
        if ( '' !== $id && $id !== $existing && ! self::deadline( $id ) ) {
            throw new InvalidArgumentException( esc_html__( 'Choose an available Tickloom timer.', 'tickloom-popups' ) );
        }
        return $id;
    }
}
