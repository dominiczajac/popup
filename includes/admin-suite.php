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
            'tickloom-countdown-timers' => 'Tickloom Countdown Timers',
            'tickloom-notification-promo-bars' => 'Tickloom Notification & Promo Bars',
            'tickloom-popups' => 'Tickloom Popups',
        );
        unset( $plugins['tickloom-popups'] );
        ?>
        <section class="tickloom-companions" aria-labelledby="tickloom-companions-title">
            <h2 id="tickloom-companions-title"><?php echo esc_html( __( 'Other Tickloom plugins', 'tickloom-popups' ) ); ?></h2>
            <div class="tickloom-companions-list">
            <?php foreach ( $plugins as $slug => $name ) :
                $file = $slug . '/' . ( 'tickloom-countdown-timers' === $slug ? 'email-countdown-timer' : $slug ) . '.php';
                $status = '';
                if ( function_exists( 'is_plugin_active' ) && is_plugin_active( $file ) ) {
                    $status = __( 'Active', 'tickloom-popups' );
                } elseif ( defined( 'WP_PLUGIN_DIR' ) && is_file( WP_PLUGIN_DIR . '/' . $file ) ) {
                    $status = __( 'Installed', 'tickloom-popups' );
                }
                $asset = 'assets/companions/' . $slug . '.webp';
                $url = 'https://downloads.wordpress.org/plugin/' . $slug . '.latest-stable.zip';
                ?>
                <a class="tickloom-companion" href="<?php echo esc_url( $url ); ?>" referrerpolicy="no-referrer">
                    <?php if ( is_file( dirname( FILE ) . '/' . $asset ) ) : ?>
                        <img src="<?php echo esc_url( plugins_url( $asset, FILE ) ); ?>" alt="" decoding="async" loading="lazy" width="640" height="640">
                    <?php endif; ?>
                    <span class="tickloom-companion-info">
                        <strong><?php echo esc_html( $name ); ?></strong>
                        <span class="tickloom-companion-action"><?php echo esc_html( __( 'Download ZIP', 'tickloom-popups' ) ); ?></span>
                        <?php if ( '' !== $status ) : ?><span class="tickloom-companion-status"><?php echo esc_html( $status ); ?></span><?php endif; ?>
                    </span>
                </a>
            <?php endforeach; ?>
            </div>
        </section>
        <?php
    }
}
