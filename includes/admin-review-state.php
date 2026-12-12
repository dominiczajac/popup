<?php
/** Site-local review preferences; the clock and confirmation are the only shared state. */

namespace Tickloom\Popups;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Review_State {
    private const CLOCK = 'tickloom_review_prompt_clock_v2';
    private const LEGACY = array(
        'tickloom-countdown-timers' => 'tickloom_ect_review_prompt',
        'tickloom-notification-promo-bars' => 'tickloom_pb_review_prompt',
        'tickloom-popups' => 'tickloom_popups_review_prompt',
    );

    public function __construct( private string $legacy_key ) {}

    private static function read( int $user, string $key, bool $fresh = false ): array {
        global $wpdb;
        $key = $wpdb->get_blog_prefix() . $key;
        if ( $fresh ) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Decisions inside the mutex must not reuse a read from before another tab acquired the lock.
            $raw = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id LIMIT 1", $user, $key ) );
            $value = maybe_unserialize( $raw );
        } else {
            $value = get_user_meta( $user, $key, true );
        }
        return is_array( $value ) ? $value : array();
    }

    private static function write( int $user, string $key, array $value ): bool {
        return (bool) update_user_option( $user, $key, $value ) || self::read( $user, $key, true ) === $value;
    }

    private function key(): string {
        return $this->legacy_key . '_v2';
    }

    private static function sqlite(): bool {
        return defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE;
    }

    /** Serialize automatic display decisions across all three plugins. */
    private static function locked( int $user, int $wait, callable $work ): mixed {
        if ( $user <= 0 || ! defined( 'DB_NAME' ) || self::sqlite() ) {
            return null;
        }
        global $wpdb;
        $key = 'tickloom_review_' . md5( DB_NAME . '|' . $wpdb->get_blog_prefix() . '|' . $user );
        $errors = $wpdb->suppress_errors( true );
        $owner = 0;
        try {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Session lock on the live connection, shared by the independent Tickloom plugins.
            $row = $wpdb->get_row( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d) AS acquired, CONNECTION_ID() AS owner_id', $key, $wait ), ARRAY_A );
            if ( '1' !== (string) ( $row['acquired'] ?? '' ) || empty( $row['owner_id'] ) ) {
                // Fail closed on contention or hosts without advisory locks.
                return null;
            }
            $owner = (int) $row['owner_id'];
            wp_cache_delete( $user, 'user_meta' );
            $result = $work( time() );
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Do not emit a card if a reconnect lost the reservation's original session.
            return '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT (CONNECTION_ID() = %d AND IS_USED_LOCK(%s) = CONNECTION_ID())', $owner, $key ) ) ? $result : null;
        } finally {
            if ( $owner ) {
                // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Never release a lock from a different session after reconnecting.
                $wpdb->get_var( $wpdb->prepare( 'SELECT IF(CONNECTION_ID() = %d, RELEASE_LOCK(%s), 0)', $owner, $key ) );
            }
            $wpdb->suppress_errors( $errors );
        }
    }

    private static function legacy_value( $value ): array {
        $value = is_string( $value ) || is_int( $value ) ? (string) $value : '';
        $dismissed = 'dismissed' === $value || str_starts_with( $value, 'dismissed:' );
        $timestamp = $dismissed ? substr( $value, 10 ) : $value;
        return array( $dismissed, ctype_digit( $timestamp ) ? (int) $timestamp : 0 );
    }

    private function muted( array $state, int $user ): bool {
        return ! empty( $state['preference'] ) || self::legacy_value( get_user_option( $this->legacy_key, $user ) )[0];
    }

    public function needs_use(): bool {
        if ( self::sqlite() ) {
            return false;
        }
        $user = get_current_user_id();
        $state = self::read( $user, $this->key() );
        return empty( $state['used_at'] ) && ! $this->muted( $state, $user );
    }

    /** Called only after a validated, explicit admin action. A saved campaign ID still needs a return visit. */
    public function observe( int $candidate = 0 ): bool {
        $user = get_current_user_id();
        if ( ! $this->needs_use() ) {
            return true;
        }
        return true === self::locked( $user, 1, function ( int $now ) use ( $user, $candidate ): bool {
            $key = $this->key();
            $state = self::read( $user, $key, true );
            if ( ! empty( $state['used_at'] ) || $this->muted( $state, $user ) ) {
                return true;
            }
            if ( $candidate > 0 ) {
                $state['candidate'] = $candidate;
            } else {
                $state['used_at'] = $now;
            }
            return self::write( $user, $key, $state );
        } );
    }

    private static function next_display( array $state, int $now ): int {
        $used = (int) ( $state['used_at'] ?? 0 );
        if ( ! $used || $used > $now - 7 * DAY_IN_SECONDS || ! empty( $state['preference'] ) ) {
            return 0;
        }
        $shown = (int) ( $state['shown'] ?? 0 );
        if ( 0 === $shown ) {
            return 1;
        }
        $remind = (int) ( $state['remind_at'] ?? 0 );
        return 1 === $shown && $remind && $remind <= $now ? 2 : 0;
    }

    /** Only the inline renderer may call this, immediately before emitting an automatic card. */
    public function visit( ?callable $is_live = null ): int {
        $user = get_current_user_id();
        $key = $this->key();
        $state = self::read( $user, $key );
        if ( ! self::next_display( $state, time() ) && ( ! $is_live || empty( $state['candidate'] ) || ! empty( $state['used_at'] ) ) ) {
            return 0;
        }
        return (int) self::locked( $user, 0, function ( int $now ) use ( $user, $key, $is_live ): int {
            $state = self::read( $user, $key, true );
            if ( $this->muted( $state, $user ) ) {
                return 0;
            }
            $candidate = (int) ( $state['candidate'] ?? 0 );
            if ( $is_live && $candidate > 0 && empty( $state['used_at'] ) && $is_live( $candidate, $now ) ) {
                unset( $state['candidate'] );
                $state['used_at'] = $now;
                self::write( $user, $key, $state );
                return 0;
            }
            $display = self::next_display( $state, $now );
            if ( ! $display ) {
                return 0;
            }
            foreach ( self::LEGACY as $legacy_key ) {
                if ( self::legacy_value( get_user_option( $legacy_key, $user ) )[1] > $now ) {
                    return 0;
                }
            }
            $clock = self::read( $user, self::CLOCK, true );
            $days = ! empty( $clock['confirmed'] ) ? 14 : 30;
            if ( (int) ( $clock['last_shown'] ?? 0 ) > $now - $days * DAY_IN_SECONDS ) {
                return 0;
            }
            $next = $state;
            $next['shown'] = $display;
            if ( ! self::write( $user, $key, $next ) ) {
                return 0;
            }
            $clock['last_shown'] = $now;
            if ( ! self::write( $user, self::CLOCK, $clock ) ) {
                self::write( $user, $key, $state );
                return 0;
            }
            return $display;
        } );
    }

    public function respond( string $choice ): bool {
        $user = get_current_user_id();
        $change = function ( int $now ) use ( $user, $choice ): bool {
            $key = $this->key();
            $state = self::read( $user, $key, true );
            if ( 'later' === $choice ) {
                // The initial card is the only offer of a reminder. A stale/repeated form cannot extend it.
                if ( 1 !== ( $state['shown'] ?? 0 ) || ! empty( $state['remind_at'] ) || $this->muted( $state, $user ) ) {
                    return true;
                }
                $state['remind_at'] = $now + 30 * DAY_IN_SECONDS;
            } else {
                $state['preference'] = 'already' === $choice || 'reviewed' === ( $state['preference'] ?? '' ) ? 'reviewed' : 'muted';
                unset( $state['candidate'] );
            }
            if ( ! self::write( $user, $key, $state ) ) {
                return false;
            }
            if ( 'already' === $choice ) {
                $clock = self::read( $user, self::CLOCK, true );
                if ( empty( $clock['confirmed'] ) ) {
                    $clock['confirmed'] = true;
                    return self::write( $user, self::CLOCK, $clock );
                }
            }
            return true;
        };
        // A declared SQLite site cannot render any automatic cards. Its manual, idempotent
        // write/confirm actions need no lock against an automatic clock update.
        if ( $user > 0 && self::sqlite() && 'later' !== $choice ) {
            return $change( time() );
        }
        return true === self::locked( $user, 1, $change );
    }

    /** Only used by the existing, opt-in per-site uninstall cleanup. */
    public static function clean( string $slug ): void {
        global $wpdb;
        $key = self::LEGACY[ $slug ];
        foreach ( array( $key, $key . '_v2' ) as $owned ) {
            delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . $owned, '', true );
        }
        if ( ! function_exists( 'get_plugins' ) ) {
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
        }
        // Inactive companions still own shared preferences. Do not reset them on one plugin's removal.
        foreach ( get_plugins() as $file => $plugin ) {
            $domain = $plugin['TextDomain'] ?? '';
            if ( $domain !== $slug && isset( self::LEGACY[ $domain ] ) && is_file( WP_PLUGIN_DIR . '/' . $file ) ) {
                return;
            }
        }
        delete_metadata( 'user', 0, $wpdb->get_blog_prefix() . self::CLOCK, '', true );
    }
}
