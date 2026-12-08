<?php

namespace Tickloom\Popups;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Read-only documentation. No diagnostics, data collection or settings changes. */
final class Troubleshooting {
    public static function guide(): void {
        ?>
        <div class="tickloom-popup-help">
            <section class="tickloom-popup-admin-card" aria-labelledby="tickloom-popup-help-start">
                <h2 id="tickloom-popup-help-start"><?php esc_html_e( 'Start here', 'tickloom-popups' ); ?></h2>
                <ol>
                    <li><?php esc_html_e( 'Open the public page while logged out in a private window. If a display limit is in place, start a new private session for a clean test. A private window does not bypass page or CDN caching.', 'tickloom-popups' ); ?></li>
                    <li><?php esc_html_e( 'Check that the popup is active, not paused, and in its scheduled window. Check the WordPress time zone and the popup’s page, device, UTM and audience rules. Test with the intended device, campaign URL and, if required, a matching account.', 'tickloom-popups' ); ?></li>
                    <li><?php esc_html_e( 'For automatic openings, test the configured delay or scroll distance. Desktop exit intent detects the pointer leaving through the top. Mobile exit intent uses a quick upward scroll after reading further down the page. A linked timer that has ended can prevent the popup from opening.', 'tickloom-popups' ); ?></li>
                    <li><?php esc_html_e( 'A popup’s direct link needs a public page that loads Tickloom Popups. The link still follows the popup’s display rules and schedule.', 'tickloom-popups' ); ?></li>
                    <li><?php esc_html_e( 'If a form or timer is missing, verify that Contact Form 7, WPForms or Tickloom Countdown Timers is active as appropriate. Confirm the selected form is published and works outside the popup, or test the same timer shortcode on a normal page.', 'tickloom-popups' ); ?></li>
                </ol>
            </section>
            <section class="tickloom-popup-admin-card" aria-labelledby="tickloom-popup-help-server">
                <h2 id="tickloom-popup-help-server"><?php esc_html_e( 'Server and WordPress', 'tickloom-popups' ); ?></h2>
                <?php if ( current_user_can( 'view_site_health_checks' ) ) : ?>
                    <p><a href="<?php echo esc_url( admin_url( 'site-health.php' ) ); ?>"><?php esc_html_e( 'Open Site Health', 'tickloom-popups' ); ?></a></p>
                <?php endif; ?>
                <p><?php esc_html_e( 'Check Tools → Site Health for REST API or loopback errors. Reproduce the issue with the browser’s Network panel open. A 403 can come from WordPress or a firewall. A 404 can point to the wrong route or rewrites. For a 5xx response, check the hosting or PHP error log.', 'tickloom-popups' ); ?></p>
                <p><?php esc_html_e( 'Use the failing request’s time and path to locate its entry in your WordPress, hosting or firewall logs. Do not disable REST protection or firewall rules across the entire site.', 'tickloom-popups' ); ?></p>
            </section>
            <section class="tickloom-popup-admin-card" aria-labelledby="tickloom-popup-help-optimization">
                <h2 id="tickloom-popup-help-optimization"><?php esc_html_e( 'WP Rocket, FlyingPress and LiteSpeed Cache', 'tickloom-popups' ); ?></h2>
                <p><?php esc_html_e( 'In the browser’s Network panel, confirm that the popup script loads. If the optimizer delays it until the first interaction, the opening delay or scroll trigger may start late. If a form alone is affected, also check the form host and frame scripts.', 'tickloom-popups' ); ?></p>
                <ul>
                    <li><code><?php echo esc_html( 'tickloom-popups/assets/popup.js' ); ?></code></li>
                    <li><code><?php echo esc_html( 'tickloom-popups/assets/popup.css' ); ?></code></li>
                    <li><code><?php echo esc_html( 'tickloom-popups/assets/form-host.js' ); ?></code></li>
                    <li><code><?php echo esc_html( 'tickloom-popups/assets/form-frame.js' ); ?></code></li>
                </ul>
                <p><?php esc_html_e( 'If the test confirms a timing conflict, exclude only the affected script from the responsible optimization, such as delay, deferred loading or combining. Purge the page and host cache, then retest while logged out. Leave other optimizations enabled.', 'tickloom-popups' ); ?></p>
                <p><?php esc_html_e( 'If the popup opens without styles, confirm the popup stylesheet was loaded. If unused-CSS removal dropped its styles, preserve only the plugin’s stylesheet or affected selectors.', 'tickloom-popups' ); ?></p>
            </section>
            <section class="tickloom-popup-admin-card" aria-labelledby="tickloom-popup-help-cloudflare">
                <h2 id="tickloom-popup-help-cloudflare"><?php esc_html_e( 'Cloudflare', 'tickloom-popups' ); ?></h2>
                <p><?php esc_html_e( 'If a Cache Rule overrides the plugin’s no-store headers, bypass the cache only for the affected Tickloom requests on this hostname. Preserve the full query string, including the REST route, popup request parameters and any UTM tags used for targeting.', 'tickloom-popups' ); ?></p>
                <p><?php esc_html_e( 'The addresses below use this site’s REST URL format. The number 123 stands for a popup ID. Match actual requests from the Network panel, not every WordPress REST route.', 'tickloom-popups' ); ?></p>
                <ul>
                    <?php foreach ( array( 'resolve', 'subscribe', 'measure' ) as $action ) : ?>
                        <li><code><?php echo esc_html( rest_url( SLUG . '/v1/popups/123/' . $action ) ); ?></code></li>
                    <?php endforeach; ?>
                </ul>
                <p><?php esc_html_e( 'When account-based rules or a form are enabled, check the matching viewer or form-frame request too. Leave those requests uncached, and never cache subscription or measurement submissions.', 'tickloom-popups' ); ?></p>
                <ul>
                    <li><code><?php echo esc_html( 'admin-ajax.php?action=tickloom_popups_viewer' ); ?></code></li>
                    <li><code><?php echo esc_html( 'tickloom_popups_form' ); ?></code></li>
                </ul>
                <p><?php esc_html_e( 'A Cloudflare challenge points to a security rule. A 403 alone does not identify its source. Check Cloudflare Security Events or ask your host to identify the request before changing a rule. Keep any exception limited to the confirmed request and leave protection enabled elsewhere.', 'tickloom-popups' ); ?></p>
            </section>
        </div>
        <?php
    }
}
