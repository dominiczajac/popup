<?php

namespace Tickloom\Popups;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Statistics {
    private const META = '_tickloom_popup_totals';
    public const EVENTS = array( 'view', 'click', 'signup' );
    private const TOKEN_SECONDS = 120;
    private const TOKEN_PATTERN = '/^([1-9][0-9]{0,9})\.([0-9a-f]{32})([0-9a-f]{32})$/D';

    private static function group( array $config ): string {
        return hash( 'sha256', $config['message_html'] . "\x00" . ( $config['message_variant'] ?? '' ) );
    }

    private static function signature( int $id, array $config, string $arm, int $slot, string $nonce ): string {
        return substr( hash_hmac( 'sha256', $id . '|' . self::group( $config ) . '|' . $arm . '|' . $slot . '|' . $nonce, wp_salt( 'nonce' ) ), 0, 32 );
    }

    public static function decision( int $id, array $config, string $preferred, int $now ): array {
        $arm = 'a';
        if ( ! empty( $config['message_variant'] ) ) {
            $arm = in_array( $preferred, array( 'a', 'b' ), true ) ? $preferred : ( random_int( 0, 1 ) ? 'a' : 'b' );
        }
        $slot = intdiv( $now, self::TOKEN_SECONDS );
        $nonce = bin2hex( random_bytes( 16 ) );
        return array( 'variant' => $arm, 'experiment' => ! empty( $config['message_variant'] ),
            'token' => $slot . '.' . $nonce . self::signature( $id, $config, $arm, $slot, $nonce ) );
    }

    public static function totals( int $id, array $config ): array {
        $empty = array_fill_keys( array( 'a', 'b' ), array_fill_keys( self::EVENTS, 0 ) );
        $entry = get_post_meta( $id, self::META, true );
        return ( $entry['group'] ?? '' ) === self::group( $config ) && is_array( $entry['counts'] ?? null ) ? $entry['counts'] : $empty;
    }

    public static function record( int $id, string $event, string $arm, string $token ): bool {
        if ( ! in_array( $event, self::EVENTS, true ) || ! in_array( $arm, array( 'a', 'b' ), true )
            || ! preg_match( self::TOKEN_PATTERN, $token, $parts ) ) {
            return false;
        }
        $now = time();
        $slot = intdiv( $now, self::TOKEN_SECONDS );
        $sent_slot = (int) $parts[1];
        if ( $sent_slot < $slot - 1 || $sent_slot > $slot ) {
            return false;
        }
        $preflight = Repository::published( $id );
        if ( empty( $preflight['measure_popup'] ) || 'active' !== Schedule::state( $preflight, $now )
            || ! hash_equals( self::signature( $id, $preflight, $arm, $sent_slot, $parts[2] ), $parts[3] ) ) {
            return false;
        }
        if ( ! Public_Events::allowed( 'statistics', $id, $now ) ) {
            return false;
        }
        try {
            return (bool) Repository::locked( $id, static function () use ( $id, $event, $arm, $token, $now, $sent_slot, $parts ): int {
                $config = Repository::published( $id );
                if ( empty( $config['measure_popup'] ) || 'active' !== Schedule::state( $config, $now )
                    || ! hash_equals( self::signature( $id, $config, $arm, $sent_slot, $parts[2] ), $parts[3] )
                    || Public_Events::ticket_used( 'statistics', $id, $event, $token )
                    || ! Public_Events::consume( 'statistics', $id, $now )
                    || ! Public_Events::consume_ticket( 'statistics', $id, $event, $token, self::TOKEN_SECONDS * 2 ) ) {
                    return 0;
                }
                $totals = self::totals( $id, $config );
                $totals[ $arm ][ $event ] = (int) ( $totals[ $arm ][ $event ] ?? 0 ) + 1;
                return (int) (bool) update_post_meta( $id, self::META, array( 'group' => self::group( $config ), 'counts' => $totals ) );
            }, 1 );
        } catch ( \RuntimeException $error ) {
            return false;
        }
    }

    public static function collect( \WP_REST_Request $request ): \WP_REST_Response {
        $id = Config::id( $request->get_url_params()['id'] ?? null );
        if ( ! $id || strlen( $request->get_body() ) > 256 || ! Leads::same_site( $request->get_header( 'origin' ) ) ) {
            return new \WP_REST_Response( null, 400 );
        }
        $body = $request->get_json_params();
        $event = $body['event'] ?? null;
        $arm = $body['variant'] ?? null;
        $token = $body['token'] ?? null;
        if ( ! is_string( $event ) || 'signup' === $event || ! is_string( $arm ) || ! is_string( $token ) ) {
            return new \WP_REST_Response( null, 400 );
        }
        if ( ! Public_Events::allowed( 'statistics', $id, time() ) ) {
            return new \WP_REST_Response( null, 429 );
        }
        return new \WP_REST_Response( null, self::record( $id, $event, $arm, $token ) ? 204 : 409 );
    }
}
