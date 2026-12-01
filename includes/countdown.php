<?php

namespace Tickloom\Popups;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Read the renderer's saved deadline without modifying the companion plugin. */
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

    public static function from_form( array $input, array $previous ): string {
        $existing = $previous['countdown_id'] ?? '';
        $id = Config::field( $input, 'countdown_id', 200, $existing );
        if ( '' !== $id && $id !== $existing && ! self::deadline( $id ) ) {
            throw new InvalidArgumentException( esc_html__( 'Choose an available Tickloom timer.', 'tickloom-popups' ) );
        }
        return $id;
    }
}
