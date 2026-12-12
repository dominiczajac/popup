<?php

namespace Tickloom\Popups;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Optional capability-checked companion API for the Countdown editor. */
final class Shared_Campaign {
    public const UNICODE_DRAFT_NAMES = true;

    public static function can_create(): bool {
        return current_user_can( CAPABILITY ) && current_user_can( 'manage_options' );
    }

    public static function draft( string $timer, string $name ): int {
        $name = sanitize_text_field( $name );
        if ( ! self::can_create() || Countdown::shared_deadline( $timer ) <= time() || ! preg_match( '/\A.{1,160}\z/us', $name ) ) {
            throw new \InvalidArgumentException();
        }
        return Repository::save( 0, 0, $name, 'draft', array(
            'message_html' => '[tickloom_timer id="' . $timer . '"]',
            'paused' => '1',
            'countdown_id' => $timer,
            'shared_timer' => '1',
        ) );
    }

    public static function choices( string $timer ): array {
        if ( ! self::can_create() ) {
            return array();
        }
        $choices = array();
        foreach ( get_posts( array( 'post_type' => Repository::TYPE, 'post_status' => array( 'draft', 'publish' ), 'numberposts' => 100 ) ) as $post ) {
            if ( self::uses_deadline( (int) $post->ID, $timer ) ) {
                $choices[ $post->ID ] = $post->post_title;
            }
        }
        return $choices;
    }

    public static function uses_deadline( int $id, string $timer ): bool {
        return self::can_create() && (bool) Repository::get( $id ) && self::matches( Repository::config( $id ), $timer )
            && 'trash' !== get_post_status( $id );
    }

    private static function matches( array $config, string $timer ): bool {
        return ! empty( $config['shared_timer'] ) && '' !== $timer && $timer === ( $config['countdown_id'] ?? '' );
    }

    /** Legacy URL contract for prior Promo Bars versions, which did not send page context. */
    public static function offer_url( int $id, string $timer ): string {
        $config = Repository::published( $id );
        return self::matches( $config, $timer ) && 'active' === Schedule::state( $config, time() )
            ? home_url( '/#tickloom-popup-' . $id ) : '';
    }

    /** A companion can hide an ineligible link. The popup resolver still decides whether to open it. */
    public static function offer_on_page( int $id, string $timer, string $page, array $utm ): bool {
        if ( ! Config::id( $id ) || '' === $page || strlen( $page ) > 3100 ) {
            return false;
        }
        $config = Repository::published( $id );
        $now = time();
        return self::matches( $config, $timer ) && Countdown::shared_deadline( $timer ) > $now
            && 'active' === Schedule::state( $config, $now )
            && Targeting::allows_page( Targeting::settings( $config ), $page )
            && Targeting::matches_utm( $config['utm'] ?? array(), $utm );
    }

    public static function edit_url( int $id ): string {
        return self::can_create() && Repository::get( $id ) ? add_query_arg( array( 'page' => SLUG, 'edit' => $id ), admin_url( 'admin.php' ) ) : '';
    }

    public static function discard_new_draft( int $id, string $timer ): void {
        if ( ! self::can_create() ) {
            return;
        }
        try {
            Repository::locked( $id, static function () use ( $id, $timer ): int {
                $post = Repository::get( $id );
                $config = Repository::config( $id );
                if ( $post && 'draft' === $post->post_status && 1 === ( $config['config_revision'] ?? 0 ) && self::matches( $config, $timer ) ) {
                    wp_delete_post( $id, true );
                }
                return 0;
            } );
        } catch ( \RuntimeException $exception ) {
            // An editor has already locked this draft. Leave it intact.
        }
    }
}
