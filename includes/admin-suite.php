<?php
/** Editor tabs and local, administrator-facing links to companion plugins. */
namespace Tickloom\Popups;
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once __DIR__ . '/admin-review-state.php';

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
            'tickloom-signups' => array( 'Tickloom Signups', 'tickloom-signups.php', 'tickloom-signups',
                is_callable( array( '\Tickloom\Signups\Settings', 'capability' ) ) ? \Tickloom\Signups\Settings::capability() : 'manage_options' ),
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
                    $hint = '';
                    if ( $active && current_user_can( $capability ) ) {
                        $url = add_query_arg( 'page', $menu, admin_url( 'admin.php' ) );
                        /* translators: %s: companion plugin name. */
                        $action = sprintf( __( 'Open %s', 'tickloom-popups' ), $name );
                        $hint = __( 'Click the banner to open.', 'tickloom-popups' );
                    } elseif ( $installed && current_user_can( 'activate_plugins' ) ) {
                        $url = add_query_arg( 's', $name, is_multisite() ? network_admin_url( 'plugins.php' ) : admin_url( 'plugins.php' ) );
                        /* translators: %s: companion plugin name. */
                        $action = sprintf( __( 'Manage %s in WordPress', 'tickloom-popups' ), $name );
                        $hint = __( 'Click the banner to manage activation.', 'tickloom-popups' );
                    } elseif ( ! $installed && current_user_can( 'install_plugins' ) ) {
                        $admin = is_multisite() ? network_admin_url( 'update.php' ) : admin_url( 'update.php' );
                        $url = wp_nonce_url( add_query_arg( array( 'action' => 'install-plugin', 'plugin' => $slug ), $admin ), 'install-plugin_' . $slug );
                        /* translators: %s: companion plugin name. */
                        $action = sprintf( __( 'Install %s', 'tickloom-popups' ), $name );
                        $hint = __( 'Click the banner to install.', 'tickloom-popups' );
                    }
                    $status = $active ? __( 'Active', 'tickloom-popups' ) : __( 'Inactive', 'tickloom-popups' );
                    ?>
                    <div class="tickloom-companion">
                        <a class="tickloom-companion-link" href="<?php echo esc_url( $url ); ?>" aria-label="<?php echo esc_attr( $action ); ?>" title="<?php echo esc_attr( $action ); ?>" referrerpolicy="no-referrer">
                            <img src="<?php echo esc_url( plugins_url( $asset, FILE ) ); ?>" alt="" decoding="async" loading="lazy" width="640" height="640">
                        </a>
                        <div class="tickloom-companion-info">
                            <strong><?php echo esc_html( $name ); ?></strong>
                            <span class="tickloom-companion-status <?php echo $active ? 'tickloom-companion-status--active' : 'tickloom-companion-status--inactive'; ?>"><?php echo esc_html( $status ); ?></span>
                            <?php if ( '' !== $hint ) : ?><span class="tickloom-companion-hint"><?php echo esc_html( $hint ); ?></span><?php endif; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php
    }

    private const REVIEW_ACTION = 'tickloom_popups_review_prompt_v2';
    private const REVIEW_SLUG = 'tickloom-popups';
    private const REVIEW_MENU = 'tickloom-popups';

    private static function review_state(): Review_State {
        return new Review_State( 'tickloom_popups_review_prompt' );
    }

    private static function can_review(): bool {
        return current_user_can( 'manage_options' ) && current_user_can( CAPABILITY ) && ! is_network_admin() && ! is_user_admin();
    }

    private static function method(): string {
        return isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
    }

    public static function register_review(): void {
        add_action( 'admin_post_' . self::REVIEW_ACTION, array( self::class, 'review_response' ) );
    }

    /** Scoped by the plugin's menu callback. Loading assets does not consume a card. */
    public static function enqueue_review( bool $primary ): void {
        if ( $primary && self::can_review() ) {
            wp_enqueue_style( self::REVIEW_ACTION, plugins_url( 'assets/admin-review.css', FILE ), array(), VERSION );
            wp_enqueue_script( self::REVIEW_ACTION, plugins_url( 'assets/admin-review.js', FILE ), array(), VERSION, true );
        }
    }

    /** Only called after a successful, authorized save. Opening the editor is not enough. */
    public static function note_publication( int $id ): void {
        if ( ! self::can_review() || ! self::review_state()->needs_use() ) {
            return;
        }
        $post = Repository::get( $id );
        $config = 'publish' === ( $post->post_status ?? '' ) ? Repository::config( $id ) : array();
        if ( $config && empty( $config['paused'] ) ) {
            self::review_state()->observe( $id );
        }
    }

    private static function campaign_is_live( int $id, int $now ): bool {
        $post = Repository::get( $id );
        $config = 'publish' === ( $post->post_status ?? '' ) ? Repository::config( $id ) : array();
        if ( ! $config || 'active' !== Schedule::state( $config, $now ) ) {
            return false;
        }
        $deadline = Countdown::offer_deadline( $config );
        return null === $deadline || $deadline > $now;
    }

    /** Only the current administrator's preference is saved. The review form is never checked remotely. */
    public static function review_response(): void {
        if ( ! self::can_review() ) {
            wp_die( esc_html__( 'You cannot change this preference.', 'tickloom-popups' ), '', array( 'response' => 403 ) );
        }
        if ( 'POST' !== self::method() ) {
            wp_die( esc_html__( 'Use the review form to change this preference.', 'tickloom-popups' ), '', array( 'response' => 405 ) );
        }
        check_admin_referer( self::REVIEW_ACTION );
        $choice = isset( $_POST['review_choice'] ) && is_string( $_POST['review_choice'] ) ? sanitize_key( wp_unslash( $_POST['review_choice'] ) ) : '';
        if ( ! in_array( $choice, array( 'rate', 'later', 'already', 'dismiss' ), true ) ) {
            wp_die( esc_html__( 'Choose a review reminder action.', 'tickloom-popups' ), '', array( 'response' => 400 ) );
        }
        $saved = self::review_state()->respond( $choice );
        if ( 'rate' === $choice ) {
            // Explicit navigation must remain available even if this host could not save the opt-out.
            header( 'Referrer-Policy: no-referrer' );
            // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Fixed official HTTPS review URL; no request value can change the host or slug.
            wp_redirect( 'https://wordpress.org/support/plugin/' . self::REVIEW_SLUG . '/reviews/#new-post', 303 );
            exit;
        }
        if ( ! $saved ) {
            wp_die( esc_html__( 'The review preference could not be saved. Please try again.', 'tickloom-popups' ), '', array( 'response' => 503, 'back_link' => true ) );
        }
        wp_safe_redirect( add_query_arg( array( 'page' => self::REVIEW_MENU, 'tickloom-review-saved' => '1' ), admin_url( 'admin.php' ) ) . '#tickloom-review-links', 303 );
        exit;
    }

    private static function review_fields(): void {
        ?>
        <input type="hidden" name="action" value="<?php echo esc_attr( self::REVIEW_ACTION ); ?>">
        <input type="hidden" name="_wpnonce" value="<?php echo esc_attr( wp_create_nonce( self::REVIEW_ACTION ) ); ?>">
        <?php
    }

    public static function review(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only screen selection. Never reserve a card on an action redirect, editor, or preview.
        if ( ! self::can_review() || 'GET' !== self::method() || array_diff( array_keys( $_GET ), array( 'page', 'paged' ) ) ) {
            return;
        }
        $display = self::review_state()->visit( self::campaign_is_live(...) );
        if ( ! $display ) {
            return;
        }
        ?>
        <section class="tickloom-review-card" aria-labelledby="tickloom-review-heading" data-tickloom-review-card>
            <h2 id="tickloom-review-heading"><?php echo esc_html( sprintf(
                /* translators: %s: name of the Tickloom plugin. */
                __( 'Have you used %s on your site?', 'tickloom-popups' ), 'Tickloom Popups'
            ) ); ?></h2>
            <p><?php esc_html_e( 'Share an honest review on WordPress.org. Tell others what you used it for and what could be better.', 'tickloom-popups' ); ?></p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php self::review_fields(); ?>
                <button class="button" type="submit" name="review_choice" value="rate"><?php esc_html_e( 'Write a review', 'tickloom-popups' ); ?></button>
                <button class="button" type="submit" name="review_choice" value="already"><?php esc_html_e( 'Already reviewed', 'tickloom-popups' ); ?></button>
                <?php if ( 1 === $display ) : ?>
                    <button class="button" type="submit" name="review_choice" value="later"><?php esc_html_e( 'Remind me later', 'tickloom-popups' ); ?></button>
                <?php endif; ?>
                <button class="button" type="submit" name="review_choice" value="dismiss"><?php esc_html_e( 'Don\'t ask again', 'tickloom-popups' ); ?></button>
            </form>
        </section>
        <?php
    }

    public static function review_links(): void {
        if ( ! self::can_review() ) {
            return;
        }
        ?>
        <footer id="tickloom-review-links" class="tickloom-review-links" aria-label="<?php esc_attr_e( 'Plugin reviews', 'tickloom-popups' ); ?>">
            <?php // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only status message after returning from the form. ?>
            <?php if ( isset( $_GET['tickloom-review-saved'] ) && '1' === $_GET['tickloom-review-saved'] ) : ?>
                <p role="status"><?php esc_html_e( 'Review preference saved.', 'tickloom-popups' ); ?></p>
            <?php endif; ?>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <?php self::review_fields(); ?>
                <button class="button-link" type="submit" name="review_choice" value="rate"><?php esc_html_e( 'Write a review', 'tickloom-popups' ); ?></button>
                <button class="button-link" type="submit" name="review_choice" value="already"><?php esc_html_e( 'Already reviewed', 'tickloom-popups' ); ?></button>
            </form>
        </footer>
        <?php
    }
}
