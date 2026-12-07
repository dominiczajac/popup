<?php
/** Editor tabs and local, administrator-facing links to companion plugins. */
namespace Tickloom\Popups;
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

final class Admin_Suite {
    public static function tabs( array $tabs ): void {
        ?>
        <div class="tickloom-edit-tabs" data-tickloom-edit-tabs hidden>
            <div class="tickloom-edit-tabs-list" data-tickloom-tablist aria-label="<?php echo esc_attr( __( 'Editor sections', 'tickloom-popups' ) ); ?>">
                <?php foreach ( $tabs as $id => $label ) : ?>
                    <button id="<?php echo esc_attr( $id . '-tab' ); ?>" type="button" data-panel="<?php echo esc_attr( $id ); ?>" aria-controls="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></button>
                <?php endforeach; ?>
            </div>
            <button type="button" class="button" data-tickloom-show-all aria-pressed="false"><?php echo esc_html( __( 'Show all sections', 'tickloom-popups' ) ); ?></button>
        </div>
        <?php
    }

    public static function companions(): void {
        $plugins = array(
            'tickloom-countdown-timers' => array( 'Tickloom Countdown Timers', 'email-countdown-timer.php', 'tickloom-timers', 'manage_options' ),
            'tickloom-notification-promo-bars' => array( 'Tickloom Notification & Promo Bars', 'tickloom-notification-promo-bars.php', 'tickloom-notification-promo-bars', 'manage_tickloom_bars' ),
            'tickloom-popups' => array( 'Tickloom Popups', 'tickloom-popups.php', 'tickloom-popups', 'manage_tickloom_popups' ),
        );
        unset( $plugins['tickloom-popups'] );
        ?>
        <section class="tickloom-companions" aria-labelledby="tickloom-companions-title">
            <h2 id="tickloom-companions-title"><?php echo esc_html( __( 'Other Tickloom plugins', 'tickloom-popups' ) ); ?></h2>
            <div class="tickloom-companions-list">
                <?php foreach ( $plugins as $slug => list( $name, $entry, $menu, $capability ) ) :
                    $plugin = $slug . '/' . $entry;
                    $active = function_exists( 'is_plugin_active' ) && is_plugin_active( $plugin );
                    $installed = $active || ( defined( 'WP_PLUGIN_DIR' ) && is_file( WP_PLUGIN_DIR . '/' . $plugin ) );
                    $asset = 'assets/companions/' . $slug . '.webp';
                    $url = 'https://wordpress.org/plugins/' . $slug . '/';
                    /* translators: %s: companion plugin name. */
                    $action = sprintf( __( 'View %s on WordPress.org', 'tickloom-popups' ), $name );
                    if ( $active && current_user_can( $capability ) ) {
                        $url = add_query_arg( 'page', $menu, admin_url( 'admin.php' ) );
                        /* translators: %s: companion plugin name. */
                        $action = sprintf( __( 'Open %s', 'tickloom-popups' ), $name );
                    } elseif ( $installed && current_user_can( 'activate_plugins' ) ) {
                        $url = add_query_arg( 's', $name, is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) );
                        /* translators: %s: companion plugin name. */
                        $action = sprintf( __( 'Manage %s in WordPress', 'tickloom-popups' ), $name );
                    } elseif ( ! $installed && current_user_can( 'install_plugins' ) ) {
                        $admin = is_multisite() ? network_admin_url( 'update.php' ) : admin_url( 'update.php' );
                        $url = wp_nonce_url( add_query_arg( array( 'action' => 'install-plugin', 'plugin' => $slug ), $admin ), 'install-plugin_' . $slug );
                        /* translators: %s: companion plugin name. */
                        $action = sprintf( __( 'Install %s', 'tickloom-popups' ), $name );
                    }
                    $status = $active ? __( 'Active', 'tickloom-popups' ) : ( $installed ? __( 'Installed', 'tickloom-popups' ) : '' );
                    ?>
                    <div class="tickloom-companion">
                        <a class="tickloom-companion-link" href="<?php echo esc_url( $url ); ?>" aria-label="<?php echo esc_attr( $action ); ?>" title="<?php echo esc_attr( $action ); ?>" referrerpolicy="no-referrer">
                            <img src="<?php echo esc_url( plugins_url( $asset, FILE ) ); ?>" alt="" decoding="async" loading="lazy" width="640" height="640">
                        </a>
                        <span class="tickloom-companion-info">
                            <strong><?php echo esc_html( $name ); ?></strong>
                            <?php if ( '' !== $status ) : ?><span class="tickloom-companion-status"><?php echo esc_html( $status ); ?></span><?php endif; ?>
                        </span>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php
    }
}
