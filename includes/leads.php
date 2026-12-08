<?php

namespace Tickloom\Popups;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Leads {
    public const TYPE = 'tickloom_popup_lead';
    public const RETENTION_HOOK = 'tickloom_popups_prune_subscriptions';
    public const RETENTION_CONTINUE_HOOK = 'tickloom_popups_continue_pruning_subscriptions';
    public const RETENTION_MAX_DAYS = 3650;
    private const RETENTION_BATCH = 200;
    private const SLOT_SECONDS = 300;
    private const TOKEN_PATTERN = '/^([1-9][0-9]{0,9})\.([0-9a-f]{32})([0-9a-f]{32})$/D';

    public static function register(): void {
        register_post_type( self::TYPE, array(
            'public' => false, 'show_ui' => false, 'show_in_rest' => false,
            'exclude_from_search' => true, 'query_var' => false, 'rewrite' => false, 'can_export' => false,
            'capabilities' => array_fill_keys( array( 'edit_post', 'read_post', 'delete_post', 'create_posts',
                'edit_posts', 'delete_posts', 'publish_posts' ), 'do_not_allow' ),
        ) );
    }

    public static function setup(): void {
        add_action( 'init', array( self::class, 'register' ) );
        add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
        add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
        add_action( 'admin_post_tickloom_popups_export_leads', array( self::class, 'csv' ) );
        add_action( self::RETENTION_HOOK, array( self::class, 'prune' ) );
        add_action( self::RETENTION_CONTINUE_HOOK, array( self::class, 'prune' ) );
    }

    public static function retention_days(): int {
        $settings = get_option( SETTINGS, array() );
        $value = $settings['lead_retention_days'] ?? 0;
        return is_int( $value ) && $value > 0 && $value <= self::RETENTION_MAX_DAYS ? $value : 0;
    }

    public static function schedule_retention(): bool {
        return false !== wp_next_scheduled( self::RETENTION_HOOK )
            || true === wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', self::RETENTION_HOOK );
    }

    public static function clear_retention(): void {
        wp_clear_scheduled_hook( self::RETENTION_HOOK );
        wp_clear_scheduled_hook( self::RETENTION_CONTINUE_HOOK );
    }

    /** Delete one bounded batch and continue soon only while productive expired work remains. */
    public static function prune(): void {
        $days = self::retention_days();
        if ( ! $days ) {
            wp_clear_scheduled_hook( self::RETENTION_CONTINUE_HOOK );
            return;
        }
        $ids = get_posts( array(
            'post_type' => self::TYPE,
            'post_status' => 'private',
            'fields' => 'ids',
            'numberposts' => self::RETENTION_BATCH,
            'orderby' => 'ID',
            'order' => 'ASC',
            'date_query' => array( array(
                'column' => 'post_date_gmt',
                'before' => gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS ),
            ) ),
            'update_post_meta_cache' => false,
            'update_post_term_cache' => false,
        ) );
        $deleted = 0;
        foreach ( $ids as $id ) {
            if ( wp_delete_post( $id, true ) ) {
                ++$deleted;
            }
        }
        if ( self::RETENTION_BATCH === count( $ids ) && $deleted > 0 ) {
            if ( false === wp_next_scheduled( self::RETENTION_CONTINUE_HOOK ) ) {
                wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::RETENTION_CONTINUE_HOOK );
            }
        } else {
            wp_clear_scheduled_hook( self::RETENTION_CONTINUE_HOOK );
        }
    }

    public static function webhook_url( string $value ): string {
        return '' !== $value && str_starts_with( $value, 'https://' ) ? Config::url( $value ) : '';
    }

    private static function webhook(): string {
        return self::webhook_url( (string) ( get_option( SETTINGS, array() )['lead_webhook'] ?? '' ) );
    }

    public static function available( array $config, int $now ): bool {
        if ( empty( $config['collect_email'] ) || 'active' !== Schedule::state( $config, $now ) ) {
            return false;
        }
        $deadline = Countdown::deadline( $config['countdown_id'] ?? '' );
        return ! $deadline || $deadline > $now;
    }

    private static function signature( int $id, array $config, int $slot, string $nonce, string $webhook ): string {
        return substr( hash_hmac( 'sha256', $id . '|' . $config['config_revision'] . '|' . $slot . '|' . $nonce . '|' . $webhook, wp_salt( 'nonce' ) ), 0, 32 );
    }

    public static function form( int $id, array $config, int $now ): array {
        $webhook = self::webhook();
        $host = $webhook ? wp_parse_url( $webhook, PHP_URL_HOST ) : '';
        $slot = intdiv( $now, self::SLOT_SECONDS );
        $nonce = bin2hex( random_bytes( 16 ) );
        return array(
            'consent' => $config['lead_consent'],
            'provider' => $host ? sprintf( /* translators: %s: webhook hostname. */
                __( 'Your email address will also be sent to %s.', 'tickloom-popups' ), $host ) : '',
            'token' => $slot . '.' . $nonce . self::signature( $id, $config, $slot, $nonce, $webhook ),
        );
    }

    public static function markup( array $form ): string {
        $privacy = get_privacy_policy_url();
        ob_start();
        ?>
        <form class="tickloom-popup-subscription">
            <label><?php esc_html_e( 'Email address', 'tickloom-popups' ); ?><input name="email" type="email" maxlength="254" autocomplete="email" required></label>
            <label><input name="consent" type="checkbox" required> <?php echo esc_html( $form['consent'] ); ?></label>
            <?php if ( $form['provider'] ) : ?><p><?php echo esc_html( $form['provider'] ); ?></p><?php endif; ?>
            <?php if ( $privacy ) : ?><a href="<?php echo esc_url( $privacy ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy policy', 'tickloom-popups' ); ?></a><?php endif; ?>
            <input name="website" type="text" hidden tabindex="-1" autocomplete="off">
            <button type="submit" class="tickloom-popup-action"><?php esc_html_e( 'Subscribe', 'tickloom-popups' ); ?></button>
            <p role="status"></p>
        </form>
        <?php
        return (string) ob_get_clean();
    }

    /** A companion bar can display a form using its own display rules. */
    public static function embedded_form( int $id ): array {
        $config = Repository::published( $id );
        $now = time();
        if ( ! $config || ! self::available( $config, $now ) || Targeting::needs_viewer( $config ) || ! Targeting::country_matches( $config ) ) {
            return array();
        }
        return self::form( $id, $config, $now ) + array(
            'url' => wp_make_link_relative( rest_url( SLUG . '/v1/popups/' . $id . '/subscribe' ) ),
            'privacyUrl' => get_privacy_policy_url(),
            'email' => __( 'Email address', 'tickloom-popups' ),
            'submit' => __( 'Subscribe', 'tickloom-popups' ),
            'accepted' => __( 'Thank you for subscribing.', 'tickloom-popups' ),
            'error' => __( 'Could not save your subscription. Please try again.', 'tickloom-popups' ),
            'privacy' => __( 'Privacy policy', 'tickloom-popups' ),
        );
    }

    public static function same_site( string $origin ): bool {
        $site = wp_parse_url( home_url( '/' ) );
        if ( ! is_array( $site ) || empty( $site['scheme'] ) || empty( $site['host'] ) ) {
            return false;
        }
        $port = $site['port'] ?? ( 'https' === $site['scheme'] ? 443 : 80 );
        $default = 'https' === $site['scheme'] ? 443 : 80;
        return strtolower( $origin ) === strtolower( $site['scheme'] . '://' . $site['host'] . ( $default === $port ? '' : ':' . $port ) );
    }

    public static function submit( \WP_REST_Request $request ): \WP_REST_Response {
        $id = Config::id( $request->get_url_params()['id'] ?? null );
        if ( ! $id || ! self::same_site( $request->get_header( 'origin' ) ) || strlen( $request->get_body() ) > 2048 ) {
            return new \WP_REST_Response( array( 'accepted' => false ), 400 );
        }
        $body = $request->get_json_params();
        $email = $body['email'] ?? null;
        $token = $body['token'] ?? null;
        if ( ! is_string( $email ) || strlen( $email ) > 254 || ! is_email( $email )
            || ! is_string( $token ) || ! preg_match( self::TOKEN_PATTERN, $token, $parts )
            || true !== ( $body['consent'] ?? null ) ) {
            return new \WP_REST_Response( array( 'accepted' => false ), 400 );
        }
        // Silently discard likely bot submissions. A honeypot does not collect personal data.
        if ( '' !== ( $body['website'] ?? '' ) ) {
            return new \WP_REST_Response( array( 'accepted' => true ), 200 );
        }
        $now = time();
        $slot = intdiv( $now, self::SLOT_SECONDS );
        $sent_slot = (int) $parts[1];
        if ( $sent_slot < $slot - 1 || $sent_slot > $slot ) {
            return new \WP_REST_Response( array( 'accepted' => false ), 409 );
        }
        $preflight = Repository::published( $id );
        $preflight_webhook = self::webhook();
        if ( ! $preflight || ! hash_equals( self::signature( $id, $preflight, $sent_slot, $parts[2], $preflight_webhook ), $parts[3] ) ) {
            return new \WP_REST_Response( array( 'accepted' => false ), 409 );
        }
        if ( ! Public_Events::allowed( 'lead', $id, $now ) ) {
            return new \WP_REST_Response( array( 'accepted' => false ), 429 );
        }
        $consent = '';
        $webhook = '';
        try {
            $lead = Repository::locked( $id, static function () use ( $id, $email, $now, $sent_slot, $parts, $request, &$consent, &$webhook ): int {
                $config = Repository::published( $id );
                $webhook = self::webhook();
                if ( ! $config || ! self::available( $config, $now ) || ! Targeting::country_matches( $config )
                    || ( Targeting::needs_viewer( $config ) && ( ! Frontend::has_viewer( $request ) || ! Targeting::viewer_matches( $config ) ) )
                    || ! hash_equals( self::signature( $id, $config, $sent_slot, $parts[2], $webhook ), $parts[3] ) ) {
                    return -1;
                }
                if ( Public_Events::ticket_used( 'lead', $id, 'subscribe', $parts[0] ) ) {
                    return 0;
                }
                if ( ! Public_Events::consume( 'lead', $id, $now ) ) {
                    return -2;
                }
                if ( get_posts( array( 'post_type' => self::TYPE, 'post_status' => 'private', 'post_parent' => $id,
                    'title' => $email, 'numberposts' => 1, 'fields' => 'ids' ) ) ) {
                    return Public_Events::consume_ticket( 'lead', $id, 'subscribe', $parts[0], self::SLOT_SECONDS * 2 ) ? 0 : -3;
                }
                $consent = $config['lead_consent'];
                $lead = wp_insert_post( array( 'post_type' => self::TYPE, 'post_status' => 'private', 'post_parent' => $id,
                    'post_name' => wp_generate_uuid4(), 'post_title' => wp_slash( $email ),
                    'post_content' => wp_slash( $consent ) ), true );
                if ( is_wp_error( $lead ) || ! $lead ) {
                    return -3;
                }
                if ( ! Public_Events::consume_ticket( 'lead', $id, 'subscribe', $parts[0], self::SLOT_SECONDS * 2 ) ) {
                    wp_delete_post( $lead, true );
                    return -3;
                }
                return $lead;
            } );
        } catch ( \RuntimeException $error ) {
            $lead = -2;
        }
        if ( $lead < 0 ) {
            $status = array( -1 => 409, -2 => 429, -3 => 503 )[ $lead ];
            return new \WP_REST_Response( array( 'accepted' => false ), $status );
        }
        if ( $lead > 0 && is_array( $body['statistics'] ?? null ) ) {
            $stats = $body['statistics'];
            if ( is_string( $stats['variant'] ?? null ) && is_string( $stats['token'] ?? null ) ) {
                Statistics::record( $id, 'signup', $stats['variant'], $stats['token'] );
            }
        }
        if ( $lead > 0 && $webhook ) {
            $content = wp_json_encode( array( 'event' => 'signup', 'popup_id' => $id, 'email' => $email,
                'consent' => $consent, 'recorded_at' => gmdate( DATE_ATOM, $now ) ) );
            $headers = array( 'Content-Type' => 'application/json' );
            if ( defined( 'TICKLOOM_POPUPS_WEBHOOK_SECRET' ) && TICKLOOM_POPUPS_WEBHOOK_SECRET ) {
                $headers['X-Tickloom-Signature'] = hash_hmac( 'sha256', $content, TICKLOOM_POPUPS_WEBHOOK_SECRET );
            }
            // Optional, administrator-configured integration. The local record is usable even if delivery fails.
            $result = wp_safe_remote_post( $webhook, array( 'headers' => $headers, 'body' => $content, 'timeout' => 3,
                'redirection' => 0, 'limit_response_size' => 1024 ) );
            $status = wp_remote_retrieve_response_code( $result );
            update_post_meta( $lead, '_tickloom_webhook_delivered', $status >= 200 && $status < 300 ? '1' : '0' );
        }
        return new \WP_REST_Response( array( 'accepted' => true ), 200 );
    }

    public static function exporters( array $exporters ): array {
        $exporters[ SLUG ] = array( 'exporter_friendly_name' => __( 'Tickloom Popups subscriptions', 'tickloom-popups' ),
            'callback' => array( self::class, 'export_personal' ) );
        return $exporters;
    }

    public static function erasers( array $erasers ): array {
        $erasers[ SLUG ] = array( 'eraser_friendly_name' => __( 'Tickloom Popups subscriptions', 'tickloom-popups' ),
            'callback' => array( self::class, 'erase_personal' ) );
        return $erasers;
    }

    private static function records( array $query ): array {
        return get_posts( $query + array( 'post_type' => self::TYPE, 'post_status' => 'private', 'numberposts' => 50,
            'order' => 'ASC', 'orderby' => 'ID', 'update_post_term_cache' => false ) );
    }

    public static function export_personal( string $email, int $page = 1 ): array {
        $posts = self::records( array( 'title' => $email, 'paged' => $page ) );
        $data = array();
        foreach ( $posts as $lead ) {
            $data[] = array( 'group_id' => SLUG, 'group_label' => __( 'Tickloom Popups subscriptions', 'tickloom-popups' ),
                'item_id' => SLUG . '-' . $lead->ID, 'data' => array(
                    array( 'name' => __( 'Email', 'tickloom-popups' ), 'value' => $lead->post_title ),
                    array( 'name' => __( 'Popup ID', 'tickloom-popups' ), 'value' => $lead->post_parent ),
                    array( 'name' => __( 'Consent', 'tickloom-popups' ), 'value' => $lead->post_content ),
                    array( 'name' => __( 'Date recorded (UTC)', 'tickloom-popups' ), 'value' => $lead->post_date_gmt ),
                ) );
        }
        return array( 'data' => $data, 'done' => count( $posts ) < 50 );
    }

    public static function erase_personal( string $email, int $page = 1 ): array {
        // Deletion shifts later rows forward, so every privacy callback must read the first remaining batch.
        unset( $page );
        $posts = self::records( array( 'title' => $email ) );
        $removed = 0;
        foreach ( $posts as $lead ) {
            if ( wp_delete_post( $lead->ID, true ) ) {
                ++$removed;
            }
        }
        $retained = $removed < count( $posts );
        return array( 'items_removed' => $removed > 0, 'items_retained' => $retained,
            'messages' => $retained ? array( __( 'Some subscriptions could not be deleted.', 'tickloom-popups' ) ) : array(),
            'done' => count( $posts ) < 50 || 0 === $removed );
    }

    public static function csv(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You cannot export subscriptions.', 'tickloom-popups' ), '', array( 'response' => 403 ) );
        }
        check_admin_referer( 'tickloom_popups_export_leads' );
        nocache_headers();
        header( 'Content-Type: text/csv; charset=UTF-8' );
        header( 'Content-Disposition: attachment; filename="tickloom-popup-subscriptions.csv"' );
        header( 'X-Content-Type-Options: nosniff' );
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- This is a streamed HTTP response, not a local file.
        $output = fopen( 'php://output', 'w' );
        fputcsv( $output, array( 'email', 'popup_id', 'consent', 'recorded_at_utc', 'webhook_delivered' ), ',', '"', '' );
        for ( $page = 1; ; ++$page ) {
            $posts = self::records( array( 'paged' => $page ) );
            foreach ( $posts as $lead ) {
                $safe = static fn( string $value ): string => preg_match( '/^[\s=+@-]/', $value ) ? "'" . $value : $value;
                fputcsv( $output, array( $safe( $lead->post_title ), $lead->post_parent, $safe( $lead->post_content ),
                    $lead->post_date_gmt, get_post_meta( $lead->ID, '_tickloom_webhook_delivered', true ) ), ',', '"', '' );
            }
            if ( count( $posts ) < 50 ) {
                break;
            }
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the response stream.
        fclose( $output );
        exit;
    }
}
