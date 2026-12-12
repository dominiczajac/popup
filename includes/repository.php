<?php

namespace Tickloom\Popups;

use InvalidArgumentException;
use RuntimeException;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Repository {
    public const TYPE = 'tickloom_popup';
    public const META = '_tickloom_popups_config';
    private const AUTOMATIC_META = '_tickloom_popups_automatic';

    public static function register(): void {
        register_post_type( self::TYPE, array(
            'label' => __( 'Popups', 'tickloom-popups' ),
            'public' => false,
            'publicly_queryable' => false,
            'show_ui' => false,
            'show_in_rest' => false,
            'exclude_from_search' => true,
            'query_var' => false,
            'rewrite' => false,
            'can_export' => false,
            // Only the protected editor may change status and configuration.
            'capabilities' => array_fill_keys(
                array( 'edit_post', 'read_post', 'delete_post', 'create_posts', 'edit_posts', 'delete_posts', 'publish_posts' ),
                'do_not_allow'
            ),
        ) );
    }

    public static function get( int $id ): ?\WP_Post {
        $post = $id > 0 ? get_post( $id ) : null;
        return $post && self::TYPE === $post->post_type && in_array( $post->post_status, array( 'draft', 'publish', 'trash' ), true ) ? $post : null;
    }

    public static function config( int $id ): array {
        $config = get_post_meta( $id, self::META, true );
        return Config::stored( $config );
    }

    public static function published( int $id ): array {
        global $wpdb;
        // A single indexed lookup sees the current committed status and document together.
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Avoid stale decisions and read only the requested ID.
        $values = $wpdb->get_col( $wpdb->prepare(
            "SELECT m.meta_value FROM {$wpdb->posts} p JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.ID = %d AND p.post_type = %s AND p.post_status = 'publish' AND m.meta_key = %s LIMIT 2",
            $id, self::TYPE, self::META
        ) );
        if ( 1 !== count( $values ) || ! is_serialized( $values[0] ) ) {
            return array();
        }
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- Read the core-serialized array without allowing object instantiation.
        $config = unserialize( $values[0], array( 'allowed_classes' => false, 'max_depth' => 12 ) );
        return Config::stored( $config );
    }

    public static function automatic( string $page ): array {
        $ids = get_posts( array(
            'post_type' => self::TYPE,
            'post_status' => 'publish',
            // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Only the indexed automatic-opening marker is needed for discovery.
            'meta_key' => self::AUTOMATIC_META,
            'fields' => 'ids',
            'posts_per_page' => -1,
            'orderby' => 'ID',
            'order' => 'ASC',
            'cache_results' => false,
        ) );
        if ( ! $ids ) {
            return array();
        }
        update_meta_cache( 'post', $ids );
        $candidates = array();
        foreach ( $ids as $id ) {
            $config = self::config( (int) $id );
            if ( ! $config || ! self::has_automatic_trigger( $config ) ) {
                continue;
            }
            $settings = Targeting::settings( $config );
            if ( Targeting::allows_page( $settings, $page ) ) {
                $candidates[] = array( 'id' => (int) $id, 'after' => $config['open_after'],
                    'exit' => $config['exit_intent'], 'scroll' => $config['scroll_after'],
                    'cartAdd' => $config['cart_add_product'], 'devices' => $settings['devices'] )
                    + ( ! empty( $config['mobile_exit'] ) ? array( 'mobileExit' => true ) : array() )
                    + ( ! empty( $config['hide_for_subscribers'] ) && Forms::signups_available() ? array( 'hideForSubscribers' => true ) : array() );
            }
        }
        return $candidates;
    }

    public static function locked( int $id, callable $work, int $wait_seconds = 0 ): int {
        global $wpdb;
        $key = 'tickloom_popups_' . md5( DB_NAME . '|' . $wpdb->prefix . '|' . $id );
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- MySQL and MariaDB advisory locks are connection-scoped.
        if ( '1' !== (string) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $key, $wait_seconds ) ) ) {
            throw new RuntimeException( esc_html__( 'A popup is being updated or the database cannot lock edits. Reload and try again.', 'tickloom-popups' ) );
        }
        try {
            wp_cache_delete( $id, 'posts' );
            wp_cache_delete( $id, 'post_meta' );
            return $work();
        } finally {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Release the lock held by this database connection.
            $wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $key ) );
        }
    }

    private static function checked( int $id, int $revision ): \WP_Post {
        $post = self::get( $id );
        if ( ! $post || $revision !== ( self::config( $id )['config_revision'] ?? 0 ) ) {
            throw new RuntimeException( esc_html__( 'The popup changed since you opened it. Reload before trying again.', 'tickloom-popups' ) );
        }
        return $post;
    }

    public static function save( int $id, int $revision, string $title, string $status, array $input ): int {
        if ( ! $id ) {
            if ( 0 !== $revision ) {
                throw new InvalidArgumentException( esc_html__( 'The popup reference is invalid.', 'tickloom-popups' ) );
            }
            return self::create( $title, $status, Config::from_form( $input, array() ) );
        }
        return self::locked( $id, static function () use ( $id, $revision, $title, $status, $input ): int {
            $post = self::checked( $id, $revision );
            if ( 'trash' === $post->post_status ) {
                throw new InvalidArgumentException( esc_html__( 'Restore this popup from the trash before editing it.', 'tickloom-popups' ) );
            }
            $config = Config::from_form( $input, self::config( $id ) );
            // Withdrawing takes effect before new data is written. Publishing happens last.
            if ( ( 'publish' === $post->post_status || 'draft' === $status ) && ( $post->post_status !== $status || $post->post_title !== $title ) ) {
                self::update_post( $id, $title, $status );
            }
            self::write( $id, $config );
            if ( 'draft' === $post->post_status && 'publish' === $status ) {
                self::update_post( $id, $title, 'publish' );
            }
            return $id;
        } );
    }

    public static function manage( int $id, int $revision, string $operation ): int {
        return self::locked( $id, static function () use ( $id, $revision, $operation ): int {
            $post = self::checked( $id, $revision );
            $config = self::config( $id );
            if ( 'duplicate' === $operation && $config && 'trash' !== $post->post_status ) {
                $config['config_revision'] = 1;
                return self::create(
                    wp_html_excerpt( sprintf( /* translators: %s: source popup name. */ __( 'Copy of %s', 'tickloom-popups' ), $post->post_title ), 160 ),
                    'draft', $config
                );
            }
            if ( 'trash' === $operation && 'trash' !== $post->post_status ) {
                self::update_post( $id, $post->post_title, 'trash' );
            } elseif ( 'restore' === $operation && 'trash' === $post->post_status ) {
                self::update_post( $id, $post->post_title, 'draft' );
            } else {
                throw new InvalidArgumentException( esc_html__( 'This action is unavailable for the popup.', 'tickloom-popups' ) );
            }
            if ( $config ) {
                ++$config['config_revision'];
                self::write( $id, $config );
            }
            return 0;
        } );
    }

    private static function create( string $name, string $status, array $config ): int {
        $id = wp_insert_post( array( 'post_type' => self::TYPE, 'post_status' => 'draft', 'post_title' => wp_slash( $name ) ), true );
        if ( is_wp_error( $id ) || ! $id ) {
            throw new RuntimeException( esc_html__( 'The popup could not be created.', 'tickloom-popups' ) );
        }
        try {
            self::write( $id, $config );
            if ( 'publish' === $status ) {
                self::update_post( $id, $name, 'publish' );
            }
            return $id;
        } catch ( RuntimeException $error ) {
            wp_delete_post( $id, true );
            throw $error;
        }
    }

    private static function write( int $id, array $config ): void {
        $automatic = self::has_automatic_trigger( $config );
        // A leftover marker after a failed write is harmless: discovery checks the saved configuration.
        if ( ( $automatic && ! metadata_exists( 'post', $id, self::AUTOMATIC_META )
                && ! add_post_meta( $id, self::AUTOMATIC_META, '1', true ) )
            || ! update_post_meta( $id, self::META, wp_slash( $config ) ) ) {
            throw new RuntimeException( esc_html__( 'The popup configuration could not be saved.', 'tickloom-popups' ) );
        }
        if ( ! $automatic && metadata_exists( 'post', $id, self::AUTOMATIC_META ) ) {
            delete_post_meta( $id, self::AUTOMATIC_META );
        }
    }

    private static function has_automatic_trigger( array $config ): bool {
        return $config['open_after'] > 0 || $config['scroll_after'] > 0 || $config['cart_add_product'] > 0
            || $config['exit_intent'] || ! empty( $config['mobile_exit'] );
    }

    private static function update_post( int $id, string $title, string $status ): void {
        $result = wp_update_post( array( 'ID' => $id, 'post_title' => wp_slash( $title ), 'post_status' => $status ), true );
        if ( is_wp_error( $result ) || ! $result ) {
            throw new RuntimeException( esc_html__( 'The popup status could not be saved.', 'tickloom-popups' ) );
        }
    }
}
