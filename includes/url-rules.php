<?php
/** Parse same-site URL rules without requesting their destinations. */

namespace Tickloom\Popups;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Url_Rules {
    public const MAX_REGEX = 8;

    public static function path( string $raw ): ?string {
        $value = rawurldecode( $raw );
        if ( strlen( $value ) > 1024 || ! str_starts_with( $value, '/' ) || str_starts_with( $value, '//' )
            || str_contains( $value, '\\' ) || preg_match( '~[?#\x00-\x1f\x7f]|(?:^|/)\.{1,2}(?:/|$)~', $value )
            || 1 !== preg_match( '//u', $value ) ) {
            return null;
        }
        return rtrim( preg_replace( '~/+~', '/', $value ), '/' ) ?: '/';
    }

    public static function lines( string $raw ): ?array {
        return preg_split( '/\R/u', $raw ) ?: null;
    }

    private static function port( array $url ): ?int {
        $port = $url['port'] ?? null;
        return $port === ( 'https' === strtolower( $url['scheme'] ?? '' ) ? 443 : 80 ) ? null : $port;
    }

    public static function line( string $line, callable $normalize ): ?array {
        $id = filter_var( $line, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
        if ( false !== $id ) {
            return array( 'id', $id );
        }
        if ( preg_match( '/^(exact|prefix|regex)\s+(.+)$/D', $line, $match ) ) {
            $value = trim( $match[2] );
            if ( 'regex' === $match[1] ) {
                return null !== self::regex_matches( $value, '/' ) ? array( 'regex', $value ) : null;
            }
            $path = $normalize( $value );
            return null === $path ? null : array( $match[1], $path );
        }
        if ( str_starts_with( $line, '/' ) ) {
            $path = $normalize( $line );
            return null === $path ? null : array( 'exact', $path );
        }
        if ( strlen( $line ) > 2048 || ! preg_match( '~^https?://~i', $line ) ) {
            return null;
        }
        $url = wp_parse_url( $line );
        $home = wp_parse_url( home_url( '/' ) );
        if ( empty( $url['host'] ) || empty( $home['host'] ) || isset( $url['user'] ) || isset( $url['pass'] )
            || 0 !== strcasecmp( $url['host'], $home['host'] ) || self::port( $url ) !== self::port( $home ) ) {
            return null;
        }
        $path = $normalize( $url['path'] ?? '/' );
        $home_path = $normalize( $home['path'] ?? '/' );
        if ( null === $path ) {
            return null;
        }
        // Plain WordPress permalinks still target the post rather than the site's root path.
        if ( $path === $home_path || rtrim( $home_path ?? '/', '/' ) . '/index.php' === $path ) {
            wp_parse_str( $url['query'] ?? '', $query );
            foreach ( array( 'p', 'page_id' ) as $key ) {
                if ( array_key_exists( $key, $query ) ) {
                    $id = is_string( $query[ $key ] ) ? filter_var( $query[ $key ], FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) ) : false;
                    return false !== $id ? array( 'id', $id ) : null;
                }
            }
        }
        return array( 'exact', $path );
    }

    public static function text( array $rule ): string {
        if ( 'id' === $rule[0] ) {
            return (string) $rule[1];
        }
        return $rule[0] . ' ' . ( 'regex' === $rule[0] ? $rule[1] : str_replace( '%', '%25', $rule[1] ) );
    }

    public static function regex_allowed( $pattern ): bool {
        // No embedded options, special engine directives, recursion, lookarounds or backreferences.
        return is_string( $pattern ) && '' !== $pattern && strlen( $pattern ) <= 240
            && ! preg_match( '~[\x00-\x1f\x7f\x7e]|\(\*|\(\?(?!:)|\\\\(?:[1-9]|[gk])~', $pattern );
    }

    /** Null denotes an invalid rule, unrecognized path or exhausted work budget. */
    public static function regex_matches( string $pattern, ?string $path ): ?bool {
        if ( null === $path || strlen( $path ) > 1024 || ! self::regex_allowed( $pattern ) ) {
            return null;
        }
        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid admin patterns are reported as field errors, not logged or printed by PCRE.
        $result = @preg_match( '~(*NO_JIT)(*LIMIT_MATCH=2000)(*LIMIT_DEPTH=200)(?:' . $pattern . ')~uD', $path );
        return false === $result ? null : 1 === $result;
    }

    public static function matches( array $rules, ?string $path, int $id, bool $excluding = false ): bool {
        $folded_path = null;
        foreach ( $rules as list( $kind, $value ) ) {
            if ( 'id' === $kind ) {
                if ( $value === $id ) {
                    return true;
                }
                continue;
            }
            if ( null === $path && $excluding ) {
                // No reliable path is available to rule out an exclusion.
                return true;
            }
            if ( 'regex' === $kind ) {
                $match = self::regex_matches( $value, $path );
                // Uncertain exclusions should not expose an offer outside its intended pages.
                if ( true === $match || ( $excluding && null === $match ) ) {
                    return true;
                }
            } elseif ( null !== $path ) {
                // WordPress can resolve slugs through a case-insensitive database collation.
                // Honor equivalent exclusions without expanding existing include rules.
                $candidate = $excluding ? $folded_path ??= self::fold( $path ) : $path;
                $value = $excluding ? self::fold( $value ) : $value;
                if ( $value === $candidate || ( 'prefix' === $kind && ( '/' === $value || str_starts_with( $candidate, $value . '/' ) ) ) ) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function fold( string $value ): string {
        return function_exists( 'mb_strtolower' ) ? mb_strtolower( $value, 'UTF-8' ) : strtolower( $value );
    }
}
