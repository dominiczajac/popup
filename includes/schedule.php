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
        $mode = Config::choice( $input, 'schedule', array( 'always', 'range', 'weekly' ), 'always' );
        $zone = new DateTimeZone( $timezone );
        $start = $end = 0;
        if ( 'always' !== $mode ) {
            $start = self::boundary( Config::field( $input, 'start', 16 ), Config::choice( $input, 'start_fold', array( '', 'first', 'second' ), '' ), $zone );
            $end = self::boundary( Config::field( $input, 'end', 16 ), Config::choice( $input, 'end_fold', array( '', 'first', 'second' ), '' ), $zone );
            if ( $start && $end && $start >= $end ) {
                throw new InvalidArgumentException( esc_html__( 'Start must be before end.', 'tickloom-popups' ) );
            }
        }
        $schedule = array( 'mode' => $mode, 'timezone' => $zone->getName(), 'start' => $start, 'end' => $end );
        if ( 'weekly' === $mode ) {
            $days = array_values( array_filter( range( 1, 7 ), static fn( $day ) => '1' === ( $input[ 'weekly_day_' . $day ] ?? '' ) ) );
            $schedule['weekly'] = array( 'days' => $days ?: range( 1, 7 ),
                'from' => Config::field( $input, 'weekly_from', 5 ) ?: '00:00', 'to' => Config::field( $input, 'weekly_to', 5 ) ?: '00:00' );
            if ( ! self::valid_weekly( $schedule['weekly'] ) ) {
                throw new InvalidArgumentException( esc_html__( 'Choose valid weekly opening and closing times.', 'tickloom-popups' ) );
            }
        }
        return $schedule;
    }

    public static function valid( $schedule ): bool {
        return is_array( $schedule ) && in_array( $schedule['mode'] ?? null, array( 'always', 'range', 'weekly' ), true )
            && is_string( $schedule['timezone'] ?? null ) && is_int( $schedule['start'] ?? null ) && is_int( $schedule['end'] ?? null )
            && $schedule['start'] >= 0 && $schedule['end'] >= 0
            && ( 'always' !== $schedule['mode'] || ( 0 === $schedule['start'] && 0 === $schedule['end'] ) )
            && ( 'weekly' !== $schedule['mode'] || self::valid_weekly( $schedule['weekly'] ?? null ) )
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
        if ( ( $start && $now < $start ) || ( 'weekly' === ( $config['schedule']['mode'] ?? 'range' ) && ! self::active_end( $config, $now ) ) ) {
            return 'scheduled';
        }
        return 'active';
    }

    private static function local_timestamp( string $local, DateTimeZone $zone, string $fold, bool $advance_gap = false ): int {
        $utc = new DateTimeZone( 'UTC' );
        $wall = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $local, $utc );
        if ( ! $wall || $wall->format( 'Y-m-d\TH:i' ) !== $local ) {
            throw new InvalidArgumentException( esc_html__( 'Enter a valid date and time for both schedule boundaries.', 'tickloom-popups' ) );
        }
        $timestamp = $wall->getTimestamp();
        $transitions = $zone->getTransitions( $timestamp - 172800, $timestamp + 172800 );
        $offsets = $transitions ? array_unique( array_column( $transitions, 'offset' ) ) : array( $zone->getOffset( $wall ) );
        $candidates = array();
        foreach ( $offsets as $offset ) {
            $candidate = $timestamp - $offset;
            if ( ( new DateTimeImmutable( '@' . $candidate ) )->setTimezone( $zone )->format( 'Y-m-d\TH:i' ) === $local ) {
                $candidates[] = $candidate;
            }
        }
        if ( ! $candidates ) {
            if ( $advance_gap && $transitions ) {
                $before = $transitions[0]['offset'];
                foreach ( array_slice( $transitions, 1 ) as $transition ) {
                    if ( $timestamp >= $transition['ts'] + $before && $timestamp < $transition['ts'] + $transition['offset'] ) {
                        return $transition['ts'];
                    }
                    $before = $transition['offset'];
                }
            }
            throw new InvalidArgumentException( esc_html__( 'This local time does not exist in the selected time zone. Choose another time.', 'tickloom-popups' ) );
        }
        return 'later' === $fold ? max( $candidates ) : min( $candidates );
    }

    private static function weekly_windows( array $campaign, int $from, int $days ): \Generator {
        $zone = new DateTimeZone( $campaign['timezone'] );
        $rule = $campaign['weekly'];
        $today = ( new DateTimeImmutable( '@' . $from ) )->setTimezone( $zone )->format( 'Y-m-d' );
        $date = new DateTimeImmutable( $today, new DateTimeZone( 'UTC' ) );
        $overnight = $rule['from'] >= $rule['to'];
        for ( $offset = -1; $offset <= $days; $offset++ ) {
            $day = $date->modify( $offset . ' days' );
            if ( ! in_array( (int) $day->format( 'N' ), $rule['days'], true ) ) {
                continue;
            }
            $closing = $overnight ? $day->modify( '+1 day' ) : $day;
            $start = max( $campaign['start'], self::local_timestamp( $day->format( 'Y-m-d' ) . 'T' . $rule['from'], $zone, 'earlier', true ) );
            $end = self::local_timestamp( $closing->format( 'Y-m-d' ) . 'T' . $rule['to'], $zone, 'later', true );
            $end = $campaign['end'] ? min( $end, $campaign['end'] ) : $end;
            if ( $end > $start && $from < $end ) {
                yield array( $start, $end );
            }
        }
    }

    private static function valid_weekly( $rule ): bool {
        return is_array( $rule ) && is_array( $rule['days'] ?? null ) && $rule['days']
            && $rule['days'] === array_values( array_unique( $rule['days'] ) )
            && ! array_filter( $rule['days'], static fn( $day ) => ! is_int( $day ) || $day < 1 || $day > 7 )
            && is_string( $rule['from'] ?? null ) && is_string( $rule['to'] ?? null )
            && preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $rule['from'] )
            && preg_match( '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $rule['to'] );
    }

    public static function active_end( array $config, int $now ): int {
        $schedule = $config['schedule'];
        if ( 'weekly' !== ( $schedule['mode'] ?? 'range' ) ) {
            return $schedule['end'];
        }
        foreach ( self::weekly_windows( $schedule, $now, 0 ) as list( $start, $end ) ) {
            return $start <= $now ? $end : 0;
        }
        return 0;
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
