<?php
/**
 * Plugin Name: Tickloom Popups
 * Description: Turn interest into signups and highlight timely offers with targeted popups. Use your forms, images or a live countdown without editing your theme.
 * Version: 0.11.0
 * Requires at least: 6.4
 * Requires PHP: 8.1
 * License: GPL-3.0-only
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Text Domain: tickloom-popups
 */

namespace Tickloom\Popups;

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

const VERSION = '0.11.0';
const FILE = __FILE__;
const SLUG = 'tickloom-popups';
const CAPABILITY = 'manage_tickloom_popups';
const SETTINGS = 'tickloom_popups_settings';

require_once __DIR__ . '/includes/schedule.php';
require_once __DIR__ . '/includes/targeting.php';
require_once __DIR__ . '/includes/cart-trigger.php';
require_once __DIR__ . '/includes/woo-coupon.php';
require_once __DIR__ . '/includes/countdown.php';
require_once __DIR__ . '/includes/shared-campaign.php';
require_once __DIR__ . '/includes/custom-css.php';
require_once __DIR__ . '/includes/config.php';
require_once __DIR__ . '/includes/repository.php';
require_once __DIR__ . '/includes/public-events.php';
require_once __DIR__ . '/includes/leads.php';
require_once __DIR__ . '/includes/statistics.php';
require_once __DIR__ . '/includes/forms.php';
require_once __DIR__ . '/includes/frontend.php';

register_activation_hook( FILE, static function ( bool $network_wide ): void {
    if ( $network_wide ) {
        wp_die( esc_html__( 'Activate Tickloom Popups separately on each site.', 'tickloom-popups' ) );
    }
    get_role( 'administrator' )?->add_cap( CAPABILITY );
    if ( Leads::retention_days() > 0 ) {
        Leads::schedule_retention();
    }
} );
register_deactivation_hook( FILE, array( Leads::class, 'clear_retention' ) );

add_action( 'init', static function (): void {
    // phpcs:ignore PluginCheck.CodeAnalysis.DiscouragedFunctions.load_plugin_textdomainFound -- Bundled translations support independent ZIP installs.
    load_plugin_textdomain( SLUG, false, dirname( plugin_basename( FILE ) ) . '/languages' );
    Repository::register();
    Frontend::register_block();
} );

Frontend::register();
Cart_Trigger::register();
Forms::register();
Leads::setup();
if ( is_admin() ) {
    require_once __DIR__ . '/includes/admin.php';
    Admin::register();
}
