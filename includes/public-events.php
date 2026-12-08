<?php

namespace Tickloom\Popups;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Short-lived, pseudonymous controls for anonymous signup and measurement traffic. */
final class Public_Events {
    private const DEFAULT_LIMITS = array(
        // Source limits default to the popup-wide limit so reverse proxies never collapse unrelated visitors.
        'lead' => array( 'global' => 30, 'source' => 30 ),
        'statistics' => array( 'global' => 300, 'source' => 300 ),
    );

    private static function limits( string $purpose, int $id ): array {
        $defaults = self::DEFAULT_LIMITS[ $purpose ] ?? array( 'global' => 60, 'source' => 10 );
        /**
         * Filter anonymous event limits per fixed one-minute window.
         *
         * @param array  $limits  Integer global and source limits.
         * @param string $purpose Either lead or statistics.
         * @param int    $id      Popup ID.
         */
        $limits = apply_filters( 'tickloom_popups_public_event_limits', $defaults, $purpose, $id );
        if ( ! is_array( $limits ) ) {
            return $defaults;
        }
        $global = filter_var( $limits['global'] ?? null, FILTER_VALIDATE_INT,
            array( 'options' => array( 'min_range' => 1, 'max_range' => 10000 ) ) );
        $source = filter_var( $limits['source'] ?? null, FILTER_VALIDATE_INT,
            array( 'options' => array( 'min_range' => 1, 'max_range' => 1000 ) ) );
        return false === $global || false === $source || $source > $global
            ? $defaults : array( 'global' => $global, 'source' => $source );
    }

    /** Hash the web-server peer with a daily key. Forwarding headers are intentionally ignored. */
    private static function source(): string {
        $address = isset( $_SERVER['REMOTE_ADDR'] ) && is_string( $_SERVER['REMOTE_ADDR'] )
            ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
        $packed = filter_var( $address, FILTER_VALIDATE_IP ) ? inet_pton( $address ) : false;
        $identity = false === $packed ? 'unknown' : bin2hex( $packed );
        return hash_hmac( 'sha256', 'tickloom-popups-source|' . $identity,
            wp_salt( 'nonce' ) . '|' . gmdate( 'Y-m-d' ) );
    }

    private static function rate_key( string $purpose, int $id, string $scope ): string {
        return 'tickloom_popups_rate_' . hash( 'sha256', $purpose . '|' . $id . '|' . $scope );
    }

    private static function count( string $key, int $minute ): int {
        $value = get_transient( $key );
        return is_array( $value ) && ( $value['minute'] ?? null ) === $minute
            ? max( 0, (int) ( $value['count'] ?? 0 ) ) : 0;
    }

    /** Drop request-local option results before the authoritative read under the popup lock. */
    private static function refresh( string $key ): void {
        if ( wp_using_ext_object_cache() ) {
            return;
        }
        $options = array( '_transient_' . $key, '_transient_timeout_' . $key );
        foreach ( $options as $option ) {
            wp_cache_delete( $option, 'options' );
        }
        $notoptions = wp_cache_get( 'notoptions', 'options' );
        if ( is_array( $notoptions ) ) {
            foreach ( $options as $option ) {
                unset( $notoptions[ $option ] );
            }
            wp_cache_set( 'notoptions', $notoptions, 'options' );
        }
    }

    /** Fast rejection before the popup lock. consume() remains the authoritative check. */
    public static function allowed( string $purpose, int $id, int $now ): bool {
        $limits = self::limits( $purpose, $id );
        $minute = intdiv( $now, 60 );
        if ( self::count( self::rate_key( $purpose, $id, 'global' ), $minute ) >= $limits['global'] ) {
            return false;
        }
        return $limits['source'] >= $limits['global']
            || self::count( self::rate_key( $purpose, $id, 'source|' . self::source() ), $minute ) < $limits['source'];
    }

    /** Call only while holding the popup lock so both counters advance atomically for that popup. */
    public static function consume( string $purpose, int $id, int $now ): bool {
        $limits = self::limits( $purpose, $id );
        $minute = intdiv( $now, 60 );
        $global_key = self::rate_key( $purpose, $id, 'global' );
        self::refresh( $global_key );
        $global = self::count( $global_key, $minute );
        if ( $global >= $limits['global'] ) {
            return false;
        }
        $expires = 120;
        if ( ! set_transient( $global_key, array( 'minute' => $minute, 'count' => $global + 1 ), $expires ) ) {
            return false;
        }
        if ( $limits['source'] >= $limits['global'] ) {
            return true;
        }
        $source_key = self::rate_key( $purpose, $id, 'source|' . self::source() );
        self::refresh( $source_key );
        $source = self::count( $source_key, $minute );
        return $source < $limits['source']
            && set_transient( $source_key, array( 'minute' => $minute, 'count' => $source + 1 ), $expires );
    }

    private static function ticket_key( string $purpose, int $id, string $event, string $ticket ): string {
        return 'tickloom_popups_once_' . hash_hmac( 'sha256', $purpose . '|' . $id . '|' . $event . '|' . $ticket, wp_salt( 'nonce' ) );
    }

    public static function ticket_used( string $purpose, int $id, string $event, string $ticket ): bool {
        return false !== get_transient( self::ticket_key( $purpose, $id, $event, $ticket ) );
    }

    /** Consume one purpose/event use of a signed ticket without retaining the ticket itself. */
    public static function consume_ticket( string $purpose, int $id, string $event, string $ticket, int $expires ): bool {
        $key = self::ticket_key( $purpose, $id, $event, $ticket );
        return false === get_transient( $key ) && set_transient( $key, '1', $expires );
    }
}
