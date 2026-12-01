=== Tickloom Popups ===
Tags: popup, coupon, offers, marketing
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.1.2
License: GPL-3.0-only
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Open an offer or a coupon in a WordPress popup from a link, block, or promo bar.

== Description ==

Create an offer or a coupon with a public heading, formatted message, optional Media Library image and one optional button. Use a single date range or make the popup available at any time.

A popup opens from a deliberate action such as a button click or navigation to a link with its popup fragment. The browser requests the current offer from the site when opening the popup. Visitors can copy the coupon or select it manually.

== Installation ==

1. Install and activate Tickloom Popups. In multisite, activate it separately on each site.
2. Open Tickloom popups, select Add popup and enter an administrative name and public heading.
3. Choose Offer or Coupon. For a coupon, enter its code. Choose Published under Schedule and status and save.
4. Insert the Popup button block with the popup ID, button label and a fallback address. You can also copy the shortcode from Embed links.
5. Visit the page and open the popup. Use Preview unsaved popup in the editor to test unpublished changes privately.

== Frequently Asked Questions ==

= How do I open an offer from Promo Bars or alongside a countdown? =

Paste a public page address ending in #tickloom-popup-123 into the Promo Bars button URL, replacing 123 with the popup ID. Place the Popup button block or shortcode next to a Countdown Timers block. Each popup uses its own schedule.

= What happens without JavaScript? =

The button is a real link to its fallback destination. The link still works when Popups assets are unavailable on a page. An email link leads to the public webpage.

= How do I configure page caching? =

Keep page cache enabled. Bypass caching for the REST resolver under /wp-json/tickloom-popups/v1/popups/ or the corresponding rest_route query parameter. Keep the Popups script and stylesheet available on destinations. Refresh cached HTML after changing Load on or adding an embedded trigger.

= Does my coupon stop working after the popup ends? =

The schedule controls display. Set the coupon expiry separately in the system that redeems it.

= What does the plugin store? =

The browser sends the requested popup ID and an ephemeral request token to the same site, with cookies omitted. The plugin does not track visits or keep visitor identifiers. The hosting service may retain regular access logs. Deactivation retains campaign data. Enable the deletion option in Settings to remove owned data during uninstall.

== Changelog ==

= 0.1.2 =
* Validate the final CTA URL length when expanding site-relative links.

= 0.1.1 =
* Reopen offers when visitors click the current popup fragment again.
* Validate the message length after normalizing links.

= 0.1.0 =
* Add click-triggered offers and coupons, date schedules, native dialogs, and link integration with Tickloom plugins.
