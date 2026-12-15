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

    private const REVIEW_PROMPT = 'tickloom_popups_review_prompt';

    private const REVIEW_SLUG = 'tickloom-popups';
    private const REVIEW_OPTIONS = array(
        'tickloom-countdown-timers' => 'tickloom_ect_review_prompt',
        'tickloom-notification-promo-bars' => 'tickloom_pb_review_prompt',
        'tickloom-popups' => 'tickloom_popups_review_prompt',
    );

    public static function register_review(): void {
        add_action( 'admin_post_' . self::REVIEW_PROMPT, array( self::class, 'review_response' ) );
        add_filter( 'tickloom_review_prompt_plugins', array( self::class, 'register_review_plugin' ) );
        add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_review' ) );
        add_action( 'admin_notices', array( self::class, 'review' ) );
    }

    /** Active versions of the plugins opt into the shared election without a dependency. */
    public static function register_review_plugin( array $plugins ): array {
        $plugins[ self::REVIEW_SLUG ] = true;
        return $plugins;
    }

    private static function review_state( $preference ): array {
        $preference = is_string( $preference ) || is_int( $preference ) ? (string) $preference : '';
        $dismissed = 'dismissed' === $preference || str_starts_with( $preference, 'dismissed:' );
        $timestamp = $dismissed ? substr( $preference, 10 ) : $preference;
        return array( $dismissed, ctype_digit( $timestamp ) ? (int) $timestamp : 0 );
    }

    private static function show_review(): bool {
        if ( ! current_user_can( 'manage_options' ) || is_network_admin() || is_user_admin() ) {
            return false;
        }
        $participating = apply_filters( 'tickloom_review_prompt_plugins', array() );
        $user = get_current_user_id();
        $now = time();
        $first = '';
        foreach ( self::REVIEW_OPTIONS as $slug => $key ) {
            list( $dismissed, $until ) = self::review_state( get_user_option( $key, $user ) );
            // Snoozing one notice pauses the whole suite, including on the next admin page.
            if ( $until > $now ) {
                return false;
            }
            if ( '' === $first && ! $dismissed && ! empty( $participating[ $slug ] ) ) {
                $first = $slug;
            }
        }
        return self::REVIEW_SLUG === $first;
    }

    public static function enqueue_review(): void {
        if ( self::show_review() ) {
            wp_enqueue_style( self::REVIEW_PROMPT, plugins_url( 'assets/admin-review.css', FILE ), array(), VERSION );
            wp_enqueue_script( self::REVIEW_PROMPT, plugins_url( 'assets/admin-review.js', FILE ), array(), VERSION, true );
        }
    }

    /** Only the current administrator's preference is saved; nothing is sent to the directory. */
    public static function review_response(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You cannot change this preference.', 'tickloom-popups' ), '', array( 'response' => 403 ) );
        }
        if ( 'POST' !== sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
            wp_die( esc_html__( 'Use the review form to change this preference.', 'tickloom-popups' ), '', array( 'response' => 405 ) );
        }
        check_admin_referer( self::REVIEW_PROMPT );
        $choice = isset( $_POST['review_choice'] ) && is_string( $_POST['review_choice'] ) ? sanitize_key( wp_unslash( $_POST['review_choice'] ) ) : '';
        if ( ! in_array( $choice, array( 'rate', 'later', 'already', 'close' ), true ) ) {
            wp_die( esc_html__( 'Choose a review reminder action.', 'tickloom-popups' ), '', array( 'response' => 400 ) );
        }
        $user = get_current_user_id();
        $previous = get_user_option( self::REVIEW_PROMPT, $user );
        list( $dismissed ) = self::review_state( $previous );
        $until = (string) ( time() + 30 * DAY_IN_SECONDS );
        $next = $dismissed ? $previous : ( 'rate' === $choice ? 'dismissed:' . $until : $until );
        $saved = $next === $previous || update_user_option( $user, self::REVIEW_PROMPT, $next );
        // A repeated submission can race with the first write.
        if ( ! $saved && $next !== get_user_option( self::REVIEW_PROMPT, $user ) ) {
            wp_die( esc_html__( 'The review preference could not be saved.', 'tickloom-popups' ), '', array( 'response' => 500 ) );
        }
        if ( isset( $_POST['review_response'] ) && 'json' === $_POST['review_response'] ) {
            wp_send_json_success();
        }
        wp_safe_redirect( wp_get_referer() ?: add_query_arg( 'page', 'tickloom-popups', admin_url( 'admin.php' ) ), 303 );
        exit;
    }

    public static function review(): void {
        if ( ! self::show_review() ) {
            return;
        }
        ?>
        <section class="notice notice-info tickloom-review-notice" aria-labelledby="tickloom-review-heading" data-tickloom-review>
            <span class="tickloom-review-stars" aria-hidden="true">☆☆☆☆☆</span>
            <h2 id="tickloom-review-heading"><?php echo esc_html( sprintf(
                /* translators: %s: name of the Tickloom plugin. */
                __( 'Share your experience with %s', 'tickloom-popups' ), 'Tickloom Popups'
            ) ); ?></h2>
            <p><?php esc_html_e( 'Your honest review on WordPress.org helps others decide if this plugin is right for them.', 'tickloom-popups' ); ?></p>
            <form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
                <input type="hidden" name="action" value="<?php echo esc_attr( self::REVIEW_PROMPT ); ?>">
                <?php wp_nonce_field( self::REVIEW_PROMPT ); ?>
                <a class="button button-primary" data-tickloom-review-link href="https://wordpress.org/support/plugin/tickloom-popups/reviews/#new-post" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Rate plugin', 'tickloom-popups' ); ?></a>
                <button class="button" type="submit" name="review_choice" value="later"><?php esc_html_e( 'Remind me later', 'tickloom-popups' ); ?></button>
                <button class="button" type="submit" name="review_choice" value="already"><?php esc_html_e( 'Already rated', 'tickloom-popups' ); ?></button>
                <button class="button-link tickloom-review-close" type="submit" name="review_choice" value="close" aria-label="<?php esc_attr_e( 'Dismiss review notice', 'tickloom-popups' ); ?>"><span aria-hidden="true">&times;</span></button>
            </form>
            <p class="description" data-tickloom-review-error role="status" data-message="<?php esc_attr_e( 'The review preference could not be saved. Please try again.', 'tickloom-popups' ); ?>"></p>
        </section>
        <?php
    }
}
