<?php

namespace Tickloom\Popups;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Short-lived WooCommerce session receipts for confirmed add-to-cart operations. */
final class Cart_Trigger {
    private const KEY = 'tickloom_popups_cart_receipts';
    private const TTL = 60;

    public static function register(): void {
        add_action( 'woocommerce_add_to_cart', array( self::class, 'record' ), 10, 4 );
    }

    private static function session( bool $load = false ) {
        if ( ! function_exists( 'WC' ) || ! did_action( 'woocommerce_init' ) ) {
            return null;
        }
        if ( $load && ! ( WC()->session ?? null ) && function_exists( 'wc_load_cart' ) ) {
            wc_load_cart();
        }
        return WC()->session ?? null;
    }

    private static function receipts(): array {
        $session = self::session( true );
        if ( ! $session ) return array();
        $saved = $session->get( self::KEY, array() );
        if ( ! is_array( $saved ) ) return array();
        $now = time();
        $valid = array_values( array_filter( $saved, static function ( $item ) use ( $now ): bool {
            return is_array( $item ) && isset( $item['token'], $item['product'], $item['variation'], $item['time'] )
                && is_string( $item['token'] ) && 1 === preg_match( '/^[0-9a-f]{32}$/D', $item['token'] )
                && is_int( $item['product'] ) && $item['product'] > 0
                && is_int( $item['variation'] ) && $item['variation'] >= 0
                && is_int( $item['time'] ) && $item['time'] <= $now && $item['time'] > $now - self::TTL;
        } ) );
        if ( count( $valid ) !== count( $saved ) ) $session->set( self::KEY, $valid );
        return $valid;
    }

    public static function record( $cart_item_key, $product_id, $quantity, $variation_id = 0 ): void {
        $session = self::session();
        $product = Config::id( $product_id );
        if ( ! $session || ! $product ) return;
        $variation = Config::id( $variation_id );
        $receipts = self::receipts();
        $receipts[] = array( 'token' => bin2hex( random_bytes( 16 ) ), 'product' => $product,
            'variation' => $variation, 'time' => time() );
        $session->set( self::KEY, array_slice( $receipts, -5 ) );
    }

    public static function peek(): array {
        return array_map( static fn( array $item ): array => array(
            'token' => $item['token'], 'product' => $item['product'], 'variation' => $item['variation'],
        ), self::receipts() );
    }

    public static function matches( int $chosen_product, string $token ): bool {
        if ( ! $chosen_product || ! preg_match( '/^[0-9a-f]{32}$/D', $token ) ) return false;
        foreach ( self::receipts() as $item ) {
            if ( $item['token'] === $token && ( $item['product'] === $chosen_product || $item['variation'] === $chosen_product ) ) {
                return true;
            }
        }
        return false;
    }

    public static function consume( string $token ): bool {
        $session = self::session( true );
        if ( ! $session ) return false;
        $receipts = self::receipts();
        foreach ( $receipts as $index => $item ) {
            if ( $item['token'] === $token ) {
                unset( $receipts[ $index ] );
                $session->set( self::KEY, array_values( $receipts ) );
                return true;
            }
        }
        return false;
    }

    /** A signed, rotating proof lets an already-open popup revalidate without replaying its receipt. */
    public static function refresh_proof( int $popup_id, int $product_id, string $receipt ): string {
        $session = self::session( true );
        if ( ! $session || ! $popup_id || ! $product_id || ! preg_match( '/^[0-9a-f]{32}$/D', $receipt ) ) return '';
        $expires = time() + 300;
        $message = implode( '|', array( $popup_id, $product_id, $receipt, $expires, $session->get_customer_id() ) );
        return $expires . '.' . hash_hmac( 'sha256', $message, wp_salt( 'auth' ) );
    }

    public static function verifies_refresh( int $popup_id, int $product_id, string $receipt, string $proof ): bool {
        $session = self::session( true );
        if ( ! $session || ! $popup_id || ! $product_id || ! preg_match( '/^[0-9a-f]{32}$/D', $receipt )
            || ! preg_match( '/^([0-9]{10,12})\.([0-9a-f]{64})$/D', $proof, $matches ) ) return false;
        $expires = (int) $matches[1];
        if ( $expires < time() || $expires > time() + 300 ) return false;
        $message = implode( '|', array( $popup_id, $product_id, $receipt, $expires, $session->get_customer_id() ) );
        return hash_equals( hash_hmac( 'sha256', $message, wp_salt( 'auth' ) ), $matches[2] );
    }
}
