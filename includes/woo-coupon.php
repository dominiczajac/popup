<?php

namespace Tickloom\Popups;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Reuse published WooCommerce coupons and WooCommerce's own validation. */
final class Woo_Coupon {
    public static function available(): bool {
        return function_exists( 'wc_coupons_enabled' ) && wc_coupons_enabled();
    }

    public static function valid_id( int $id ): bool {
        return $id > 0 && 'shop_coupon' === get_post_type( $id ) && 'publish' === get_post_status( $id );
    }

    public static function choices( int $current ): array {
        if ( ! self::available() || ! current_user_can( 'edit_shop_coupons' ) ) {
            return array();
        }
        $ids = get_posts( array(
            'post_type' => 'shop_coupon',
            'post_status' => 'publish',
            'numberposts' => 100,
            'fields' => 'ids',
            'orderby' => 'title',
            'order' => 'ASC',
        ) );
        if ( self::valid_id( $current ) && ! in_array( $current, $ids, true ) ) {
            $ids[] = $current;
        }
        $choices = array();
        foreach ( $ids as $id ) {
            if ( current_user_can( 'edit_post', $id ) ) {
                $choices[ $id ] = get_post_field( 'post_title', $id );
            }
        }
        return $choices;
    }

    public static function offer( int $id ): array {
        if ( ! self::available() || ! self::valid_id( $id ) ) {
            return array();
        }
        $code = ( new \WC_Coupon( $id ) )->get_code();
        if ( ! is_string( $code ) || '' === $code || strlen( $code ) > 200 ) {
            return array();
        }
        return array(
            'code' => $code,
            'module' => wp_make_link_relative( add_query_arg( 'ver', VERSION, plugins_url( 'assets/woo-coupon.js', FILE ) ) ),
            'cart' => wp_make_link_relative( rest_url( 'wc/store/v1/cart' ) ),
            'apply' => wp_make_link_relative( rest_url( 'wc/store/v1/cart/apply-coupon' ) ),
            'label' => __( 'Apply discount', 'tickloom-popups' ),
            'pending' => __( 'Applying discount…', 'tickloom-popups' ),
            'applied' => __( 'Discount applied to your cart.', 'tickloom-popups' ),
            'already' => __( 'This discount is already applied.', 'tickloom-popups' ),
            'rejected' => __( 'This discount is not available for your cart.', 'tickloom-popups' ),
            'unavailable' => __( 'Your cart could not be reached. Please try again.', 'tickloom-popups' ),
        );
    }
}
