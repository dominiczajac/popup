<?php

namespace Tickloom\Popups;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Schedule {
    public static function occurrences( string $value, DateTimeZone $zone ): array {
        $utc = new DateTimeZone( 'UTC' );
        $wall = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $value, $utc );
        if ( ! $wall || $wall->format( 'Y-m-d\TH:i' ) !== $value ) {
            throw new InvalidArgumentException( esc_html__( 'Enter a valid local date and time.', 'tickloom-popups' ) );
        }
        $stamp = $wall->getTimestamp();
        $transitions = $zone->getTransitions( $stamp - 172800, $stamp + 172800 );
        $offsets = $transitions ? array_unique( array_column( $transitions, 'offset' ) ) : array( $zone->getOffset( $wall ) );
        $matches = array();
        foreach ( $offsets as $offset ) {
            $candidate = $stamp - $offset;
            if ( $candidate > 0 && ( new DateTimeImmutable( '@' . $candidate ) )->setTimezone( $zone )->format( 'Y-m-d\TH:i' ) === $value ) {
                $matches[] = $candidate;
            }
        }
        sort( $matches, SORT_NUMERIC );
        return $matches;
    }

    private static function boundary( string $value, string $fold, DateTimeZone $zone ): int {
        if ( '' === $value ) {
            return 0;
        }
        $matches = self::occurrences( $value, $zone );
        if ( ! $matches ) {
            throw new InvalidArgumentException( esc_html__( 'This local time does not exist. Choose another time.', 'tickloom-popups' ) );
        }
        if ( count( $matches ) > 1 && '' === $fold ) {
            throw new InvalidArgumentException( esc_html__( 'This time occurs twice. Choose the first or second occurrence.', 'tickloom-popups' ) );
        }
        return 'second' === $fold ? end( $matches ) : $matches[0];
    }

    public static function from_form( array $input, string $timezone ): array {
        $mode = Config::choice( $input, 'schedule', array( 'always', 'range' ), 'always' );
        $zone = new DateTimeZone( $timezone );
        $start = $end = 0;
        if ( 'range' === $mode ) {
            $start = self::boundary( Config::field( $input, 'start', 16 ), Config::choice( $input, 'start_fold', array( '', 'first', 'second' ), '' ), $zone );
            $end = self::boundary( Config::field( $input, 'end', 16 ), Config::choice( $input, 'end_fold', array( '', 'first', 'second' ), '' ), $zone );
            if ( $start && $end && $start >= $end ) {
                throw new InvalidArgumentException( esc_html__( 'Start must be before end.', 'tickloom-popups' ) );
            }
        }
        return array( 'mode' => $mode, 'timezone' => $zone->getName(), 'start' => $start, 'end' => $end );
    }

    public static function valid( $schedule ): bool {
        return is_array( $schedule ) && in_array( $schedule['mode'] ?? null, array( 'always', 'range' ), true )
            && is_string( $schedule['timezone'] ?? null ) && is_int( $schedule['start'] ?? null ) && is_int( $schedule['end'] ?? null )
            && $schedule['start'] >= 0 && $schedule['end'] >= 0
            && ( 'range' === $schedule['mode'] || ( 0 === $schedule['start'] && 0 === $schedule['end'] ) )
            && ( ! $schedule['start'] || ! $schedule['end'] || $schedule['start'] < $schedule['end'] );
    }

    public static function state( array $config, int $now ): string {
        if ( ! empty( $config['paused'] ) ) {
            return 'paused';
        }
        $start = $config['schedule']['start'];
        $end = $config['schedule']['end'];
        if ( $end && $now >= $end ) {
            return 'ended';
        }
        return $start && $now < $start ? 'scheduled' : 'active';
    }

    public static function form_boundary( int $stamp, string $timezone ): array {
        if ( ! $stamp ) {
            return array( '', '' );
        }
        $zone = new DateTimeZone( $timezone );
        $value = ( new DateTimeImmutable( '@' . $stamp ) )->setTimezone( $zone )->format( 'Y-m-d\TH:i' );
        $matches = self::occurrences( $value, $zone );
        return array( $value, count( $matches ) > 1 ? ( $stamp === $matches[0] ? 'first' : 'second' ) : '' );
    }
}
