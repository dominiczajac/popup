<?php

namespace Tickloom\Popups;

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
    exit;
}

function tickloom_popups_remove_site_data(): void {
    wp_clear_scheduled_hook( 'tickloom_popups_prune_subscriptions' );
    wp_clear_scheduled_hook( 'tickloom_popups_continue_pruning_subscriptions' );
    $settings = get_option( 'tickloom_popups_settings', array() );
    if ( true !== ( $settings['cleanup'] ?? false ) ) {
        return;
    }
    global $wpdb;
    require_once __DIR__ . '/includes/admin-review-state.php';
    Review_State::clean( 'tickloom-popups' );
    foreach ( array( 'tickloom_popup_lead', 'tickloom_popup' ) as $type ) {
        register_post_type( $type, array( 'public' => false ) );
        $last = 0;
        do {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Read the next owned batch, including trashed records, during opt-in uninstall.
            $ids = $wpdb->get_col( $wpdb->prepare(
                "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s AND ID > %d ORDER BY ID ASC LIMIT 100",
                $type, $last
            ) );
            foreach ( $ids as $id ) {
                $last = (int) $id;
                if ( 'tickloom_popup' === $type ) {
                    delete_transient( 'tickloom_popups_leads_' . $last );
                }
                wp_delete_post( $last, true );
            }
        } while ( count( $ids ) === 100 );
        unregister_post_type( $type );
    }
    foreach ( wp_roles()->role_objects as $role ) {
        $role->remove_cap( 'manage_tickloom_popups' );
    }
    delete_option( 'tickloom_popups_settings' );
    delete_option( 'tickloom_popups_presets' );
}

( static function (): void {
    if ( ! is_multisite() ) {
        tickloom_popups_remove_site_data();
        return;
    }
    for ( $offset = 0; ; $offset += 100 ) {
        $sites = get_sites( array( 'fields' => 'ids', 'number' => 100, 'offset' => $offset, 'orderby' => 'id', 'order' => 'ASC' ) );
        foreach ( $sites as $site ) {
            if ( ! switch_to_blog( (int) $site ) ) {
                continue;
            }
            try {
                tickloom_popups_remove_site_data();
            } finally {
                restore_current_blog();
            }
        }
        if ( count( $sites ) < 100 ) {
            break;
        }
    }
} )();
