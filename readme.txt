=== Tickloom Popups ===
Tags: popup, lightbox, image, marketing, exit intent
Requires at least: 6.4
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.6.2
License: GPL-3.0-only
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Show WordPress lightbox popups on exit intent, scroll, delay or link click, with optional live countdowns.

== Description ==

Create a lightbox with formatted text, links and images from the Media Library in one content editor. Set the popup, border and close button colors. Choose a colored or blurred backdrop. Fit the popup to its content or set its width, height and padding in pixels.

A popup can open from a button or direct link, after a set number of seconds, after scrolling, or when the mouse leaves through the top of the browser viewport. The browser requests the current popup from the site at the time of opening. Use a single date range or make the popup available at any time.

Choose where each popup can open by device and by page or post. Customize or hide the close button, set an optional closing delay, or pick a Tickloom timer whose deadline closes the popup.

== Installation ==

1. Install and activate Tickloom Popups. In multisite, activate it separately on each site.
2. Open Tickloom Popups, select Add popup and enter a popup name.
3. Write the content or choose Add image to insert an image. Set the appearance and display rules, then save. Use Pause this popup under Schedule and status to stop it from appearing.
4. Under Opening, enable a delay or exit intent for automatic display. For manual opening, use a Popup button block or copy the shortcode from Embed codes.
5. Visit a page that matches the display rules. Use Preview unsaved popup in the editor to inspect unpublished content and appearance privately.

== Frequently Asked Questions ==

= Can I override the popup appearance with CSS? =

Use Custom CSS under Appearance. Enter one supported declaration per line. These styles override the corresponding appearance settings for that popup, including in its unsaved preview.

= Can I show a countdown inside a popup? =

Paste the Website Shortcode from Tickloom Countdown Timers into the popup’s content. The Tickloom and legacy countdown shortcodes render a live timer in the popup and its preview. Other shortcode tags appear as text.

= How do I open an offer from Promo Bars or alongside a countdown? =

Paste a public page address ending in #tickloom-popup-123 into the Promo Bars button URL, replacing 123 with the popup ID. Place the Popup button block or shortcode next to a Countdown Timers block. To use the timer's deadline as an upper limit, select it under Appearance in the popup editor.

= How do automatic triggers work? =

Under Opening, set the delay in seconds or the scroll distance in pixels from the top of the page. Enter 0 to disable either trigger. Exit intent detects a mouse leaving through the top of the browser viewport on a visible page. Triggers can work together. The first to display a popup wins, with at most one automatic opening during a page visit. Schedules, display rules, automatic display limits and linked timer deadlines still apply. The plugin does not interrupt an active form field or another modal.

Mobile exit intent uses a quick upward scroll on touch devices after the visitor has moved down the page. It does not intercept navigation.

= Can I target users or WooCommerce shoppers? =

Display rules can select logged-out visitors, logged-in visitors or a WordPress role. With WooCommerce, target countries using your existing local geolocation or proxy configuration. Use a cart product rule for upsells or pair a non-empty cart rule with exit intent for an on-site cart reminder. Login and cart rules read the existing session only when needed. The plugin does not send cart recovery emails.

= How do I limit automatic displays? =

Under Opening, set Automatic display limit and choose Day, Week or Month. The limit applies per popup and browser over a rolling period of 24 hours, 7 days or 30 days. An opening counts when the modal is shown. Manual openings and the admin preview are separate. Use 0 for no extra limit. Automatic openings with a limit require browser local storage and cross-tab synchronization through Web Locks.

= How do I set display rules and closing behavior? =

Choose Mobile, Tablet, or Desktop in the popup's Display rules. The breakpoints are 768 and 1024 pixels. Select Entire site, All posts, All pages or Homepage and add optional include and exclude rules by post or page ID, exact path or path prefix. Exclusions take precedence. For a popup that inherited the previous global list of selected pages, the editor shows the restriction and lets you remove it per popup.

The closing delay starts when the popup appears. A linked timer closes an open popup at its deadline and prevents later openings. When both are set, the earlier event takes priority. If the timer becomes unavailable, the popup uses its own schedule and closing delay. Use Background close and Esc close to let visitors dismiss the popup by clicking the backdrop or pressing Esc. The close button stays available when both the Esc key and automatic closing are unavailable.

= What happens without JavaScript? =

The button is a real link to its fallback destination. The link still works when Popups assets are unavailable on a page. An email link leads to the public webpage.

= How do I configure page caching? =

Keep page cache enabled. Bypass caching for the REST resolver under /wp-json/tickloom-popups/v1/popups/ or the corresponding rest_route query parameter. Keep the Popups script and stylesheet available on destinations. Refresh cached HTML after upgrading, changing display rules or automatic opening settings, or adding an embedded trigger. Cached markup only provides trigger hints. The resolver checks current eligibility again before opening.

= What happens to a popup I created in an earlier version? =

Saved headings and Media Library images appear in the content editor. Existing popup links and display rules still work. Add any offer text or links that you want to keep directly in the content editor.

= What does the plugin store? =

The browser sends the requested popup ID, an ephemeral request token, the page context and the screen size category to the same site, with cookies omitted. Automatic openings also send the trigger type, plus the elapsed time for timed openings or the scroll distance for scroll-based openings. An automatic display limit stores opening times per popup in the browser’s local storage and sends none of those times to the server. Expired entries older than 30 days are removed when the next limit is checked. The plugin does not keep visitor identifiers. The hosting service may retain regular access logs. Deactivation retains campaign data. Enable the deletion option in Settings to remove owned data during uninstall.

= How do I collect email addresses? =

Enable the form under Email subscriptions in the popup editor and enter a consent statement. Subscribers must check the consent box before submitting. WordPress stores the email, popup reference, consent text and time. Administrators can export a CSV from Popup settings. WordPress personal data tools can export and erase local subscriptions.

An optional HTTPS webhook sends new subscriptions as JSON to a service you configure. The CSV includes the delivery status. Defining `TICKLOOM_POPUPS_WEBHOOK_SECRET` in wp-config.php adds an `X-Tickloom-Signature` header with the HMAC-SHA256 of the JSON body. Update your privacy policy and handle erasure separately at any service that receives addresses.

= How do I measure a popup or compare two messages? =

Enable Statistics and A/B test in the popup editor. It counts displays, clicks on content links and new subscriptions. Add variant B to compare its content with the main message. Totals are stored locally. The browser keeps an experiment variant for the current tab without cookies. Editing either message starts a new set of counts. The counts measure events, with no attempt to identify unique people.

= Can I target campaign links with UTM parameters? =

Use the Display rules tab to match any combination of utm_source, utm_medium and utm_campaign. All nonempty values must match the current page URL, irrespective of letter case. Values are not carried to other pages or stored by Tickloom.

= Can I embed a form I already use? =

In Integrations, pick a published Contact Form 7 or WPForms form that you can edit. Tickloom loads it on the same site only when the campaign appears. The form provider keeps its own fields, consent, spam checks and submission processing. A successful submission can keep the provider confirmation, close the campaign or show a public code. WPForms should use a message confirmation for the Tickloom action. Tickloom does not receive submitted form fields. Native form provider integrations may contact third-party services as configured separately.

= How do weekly windows work? =

Choose Weekly in Schedule and status. Select the local weekdays and the opening and closing times. An equal or earlier closing time means the window ends the next day. Date-range bounds can additionally limit the weekly windows. Empty weekday selection means every day.

== Changelog ==

= 0.6.2 =
* Show one dismissible review prompt across the WordPress admin.

= 0.6.1 =
* Show companion plugin status and add an optional review reminder.

= 0.6.0 =
* Add a visual editor for A/B creative, UTM rules and weekly windows.
* Embed selected Contact Form 7 or WPForms forms with a post-submit action.

= 0.5.1 =
* Add editor tabs and official companion installs from sidebar banners.

= 0.5.0 =
* Add opt-in subscriptions and webhooks, local statistics and A/B testing, mobile exit intent and role, country and cart rules.

= 0.4.9 =
* Add a per-popup CSS editor with syntax highlighting and scoped appearance overrides.

= 0.4.8 =
* Group close button colors with its other settings. Set the button background opacity, border width and border color.

= 0.4.7 =
* Keep popups open on repeated Escape presses when Esc close is disabled.

= 0.4.6 =
* Remove the outline around an embedded timer and offer a blurred popup backdrop.
* Set the popup close button position and switch backdrop and Esc dismissal on or off independently.

= 0.4.5 =
* Place the Media Library image picker in the Visual and Code formatting toolbars.

= 0.4.4 =
* Keep embedded countdown digits updating with reduced motion enabled and retain the configured timer background.

= 0.4.3 =
* Open a popup after the visitor scrolls a configurable distance from the top of the page.
* Set the popup corner radius in pixels, including 0 for square corners.
* Manage display rules in each popup editor.

= 0.4.2 =
* Limit automatic openings per popup and browser over a rolling day, week or month.

= 0.4.1 =
* Use the pause checkbox to control visibility when saving. Previously saved drafts start paused in the editor.
* Add the image picker to the content editor toolbar and display Tickloom timer shortcodes inside popups.

= 0.4.0 =
* Open popups after a configurable delay or when the mouse leaves at the top of the viewport.
* Verify automatic triggers against the current publication, schedule, display rules and countdown deadline.

= 0.3.0 =
* Unify the editor layout with Promo Bars and use Tickloom Popups as the English and Polish menu name.
* Move text, links and images into a single content editor and simplify the dialog to a lightbox.
* Add color pickers with HEX inputs, backdrop opacity, automatic image sizing, custom pixel dimensions and padding.

= 0.2.0 =
* Target individual popups by device and by post or page, with include and exclude rules.
* Customize or hide the close button, set an automatic closing delay, or close at a saved Tickloom timer deadline.

= 0.1.2 =
* Validate the final CTA URL length when expanding site-relative links.

= 0.1.1 =
* Reopen offers when visitors click the current popup fragment again.
* Validate the message length after normalizing links.

= 0.1.0 =
* Add click-triggered offers and coupons, date schedules, native dialogs, and link integration with Tickloom plugins.
