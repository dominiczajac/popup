<?php

namespace Tickloom\Popups;

use InvalidArgumentException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Custom_CSS {
    public const LIMIT = 2048;
    private const HEX = '#(?:[0-9a-f]{3}|[0-9a-f]{6})';
    private const RULES = array(
        'background-color' => self::HEX,
        'color' => self::HEX,
        'border-color' => self::HEX,
        'border-radius' => '(?:0|(?:[1-9][0-9]?|100)px)',
        'border-width' => '(?:0|(?:[1-9]|1[0-2])px)',
        'border-style' => '(?:none|solid|dashed|dotted)',
        'font-size' => '(?:1[2-9]|2[0-9]|3[0-2])px',
        'font-weight' => '[4-8]00',
        'letter-spacing' => '(?:0|[1-3]px)',
        'text-align' => '(?:start|center|end|left|right)',
        'text-transform' => '(?:none|uppercase|lowercase|capitalize)',
        'padding-block' => '(?:0|(?:[1-9]|1[0-9]|2[0-4])px)',
        'padding-inline' => '(?:0|(?:[1-9]|1[0-9]|2[0-4])px)',
    );

    public static function parse( string $raw ): array {
        if ( strlen( $raw ) > self::LIMIT ) {
            throw new InvalidArgumentException( esc_html__( 'Keep custom CSS within 2,048 bytes.', 'tickloom-popups' ) );
        }
        $rules = array();
        foreach ( preg_split( '/[;\r\n]+/', $raw ) as $line ) {
            $line = trim( $line );
            if ( '' === $line ) {
                continue;
            }
            if ( ! preg_match( '/\A([a-z-]+)[ \t]*:[ \t]*(.+)\z/i', $line, $parts )
                || ! self::allows( strtolower( $parts[1] ), trim( $parts[2] ) ) ) {
                throw new InvalidArgumentException( esc_html__( 'Enter supported CSS declarations with valid values. Selectors, URLs and positioning rules are unavailable.', 'tickloom-popups' ) );
            }
            $rules[ strtolower( $parts[1] ) ] = strtolower( trim( $parts[2] ) );
        }
        return $rules;
    }

    private static function allows( $name, $value ): bool {
        return isset( self::RULES[ $name ] ) && is_string( $value )
            && 1 === preg_match( '/\A(?:' . self::RULES[ $name ] . ')\z/i', $value );
    }

    public static function valid( $rules ): bool {
        if ( ! is_array( $rules ) ) {
            return false;
        }
        foreach ( $rules as $name => $value ) {
            if ( ! self::allows( $name, $value ) ) {
                return false;
            }
        }
        return true;
    }

    public static function text( array $rules ): string {
        $lines = array();
        foreach ( $rules as $name => $value ) {
            $lines[] = $name . ': ' . $value . ';';
        }
        return implode( "\n", $lines );
    }

    public static function properties(): array {
        return array_keys( self::RULES );
    }
}
