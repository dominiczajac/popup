=== Tickloom Popups ===
Tags: popup, exit intent, popup builder, email optin, lightbox
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.12.0
License: GPL-3.0-only
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Show the right offer at the right moment. Free, self-hosted popups with exit intent, targeting and local A/B testing.

== Description ==

Invite signups, highlight a relevant deal or remind shoppers what is in their cart. Build the popup in WordPress and preview it before publishing.

**Free now and always.** Tickloom Popups is free and open source. No Pro upgrade, subscription or Tickloom account. Exit intent, advanced display rules, scheduling and A/B testing are included.

= What you can do with Tickloom Popups =

* **Give visitors a reason to stay.** Open a popup on desktop or mobile exit intent, after a delay or after readers scroll far enough. Set a frequency limit so the prompt does not keep getting in their way.
* **Keep offers relevant.** Combine page, device, UTM and WordPress audience rules with weekly time windows, so different visitors can see the right offer at the right time.
* **Learn what works without sending analytics away.** Compare two headlines, images or offers with local A/B testing. Opt in to aggregate displays, link clicks and signups from the built-in form.
* **Make the cart more useful.** Offer a relevant add-on when a selected WooCommerce product is in the cart, or pair a nonempty-cart rule with exit intent for an on-site reminder.
* **Turn interest into signups.** Use the built-in consent form and export a CSV, send signups to an optional HTTPS webhook, or embed a Contact Form 7 or WPForms form you already use.
* **Make the deadline clear.** Add a live timer from Tickloom Countdown Timers and close the popup at its deadline. Your WordPress site serves the timer.
* **Match your site without code.** Add text, links and Media Library images, then adjust the size, colors, backdrop and close button in the tabbed editor. Save a named preset to reuse the design and content. Open by block, shortcode or link.

= Lightweight and under your control =

The deferred script and stylesheet total about 12 KiB gzipped, before images or integrations. Your site serves popup content when needed. Keep full-page caching on and measure Core Web Vitals with your own theme, assets and triggers.

WordPress permissions protect campaign editing. Counters, frequency limits and email collection are optional. See the FAQ for browser storage, subscriptions and integrations.

= Build a campaign with the free Tickloom plugins =

* Use [Tickloom Notification & Promo Bars](https://wordpress.org/plugins/tickloom-notification-promo-bars/) to open the details from a bar's button.
* Use [Tickloom Countdown Timers](https://wordpress.org/plugins/tickloom-countdown-timers/) for a clear, self-hosted deadline on your site or in email.
* Embed a published [Tickloom Signups](https://wordpress.org/plugins/tickloom-signups/) form to grow your mailing list.
* All three companions are optional.

== Installation ==

1. Install and activate Tickloom Popups from Plugins > Add New.
2. Open Tickloom Popups > Add popup. Write your message, add an image and preview it.
3. Choose an automatic trigger under Display rules, or use the Popup button block, shortcode or direct link.
4. Save and test a matching page on the devices you target. Pause a popup in Schedule without deleting it.

== Frequently Asked Questions ==

= Can the popup and a promo bar share one deadline? =

Use the **Shared campaign deadline** form in the editor of a saved fixed Countdown timer. Edit and activate the linked drafts separately. The popup uses the original date and stays unavailable when the timer expires, is archived, is deleted or Countdown is inactive. Popups without that requirement keep their existing behavior.

= Can I show an offer without a modal? =

In Appearance, choose **Compact corner panel**. It stays out of the way on larger screens, appears within the content on small screens and gives visitors a way to reopen a dismissed offer. The same schedule, targeting and optional measurement apply.

= Can shoppers apply a WooCommerce discount from a popup? =

In the WooCommerce tab, pick an existing, published coupon you intend to promote publicly. The shopper clicks **Apply discount** to ask WooCommerce to apply it to their cart. Opening the popup does not change the cart. WooCommerce checks expiry, contents and other restrictions and the popup reports the result.

= How do I send popup events to GA4? =
Open **Settings**, enable the optional data layer, and clear affected page caches. The popup pushes `tickloom_popup_view`, `tickloom_popup_click`, `tickloom_popup_close`, and `tickloom_popup_subscribe` after a successful built-in form submission. Each event includes `tickloom_plugin`, `tickloom_id`, and `tickloom_variant`, without the email address. In Google Tag Manager, create Custom Event triggers for these exact names and Data Layer Variables for the three parameters, then map them to GA4 events. Require analytics consent in GTM before GA4 fires. Tickloom does not load Google Analytics or send data to Google by itself.

= How do I open a popup? =

In Display rules, set a delay in seconds or a scroll distance in pixels from the top of the page. Use 0 to turn either off. Desktop exit intent detects a pointer leaving the top edge. The mobile option uses a quick upward scroll after reading further down. It does not intercept the Back button. The first eligible automatic trigger wins. Use a block, shortcode or direct link to open on demand.

= How do I stop the same popup opening repeatedly? =

Set Automatic display limit to count automatic openings in this browser over a rolling 24 hours, 7 days or 30 days. Manual openings and previews are separate. Use 0 for no extra limit. A capped popup does not open automatically if browser storage or Web Locks is unavailable.

= How do I show a popup on one page, device or campaign link? =

Choose a site area and include or exclude individual pages by ID, exact path or path prefix. Exclusions win. Choose devices by viewport width, or leave all unchecked for all devices. Fill in utm_source, utm_medium or utm_campaign to match the current URL. All filled values must match, ignoring case. Tickloom does not save them or carry them to other pages.

= Can I schedule a popup overnight or on selected days? =

Choose a date range or Weekly in Schedule. Set days and hours in the saved time zone. A closing time equal to or earlier than the opening time means the window ends the next day. Date bounds can limit the weekly schedule. No weekday selection means every day.

= Why is my popup not appearing? =

Check that it is not paused and that the trigger, schedule, page, device, audience, URL and any linked timer all allow it. Try a manual link or a fresh browser session to rule out the frequency limit. Refresh affected cached pages and check that your optimizer has not delayed or removed the popup assets. A working preview does not mean a public page matches the rules.

= Can I keep page caching on? =

Yes. Exclude /wp-json/tickloom-popups/v1/popups/ and its equivalent rest_route URL from caching. For add-to-cart campaigns, also exclude the `admin-ajax.php?action=tickloom_popups_viewer` request. Keep the script and scoped CSS available. Refresh affected cached pages after an upgrade or after changing trigger or display rules. The live resolver still checks whether the popup can open.

= Can I show an offer based on a WooCommerce cart? =

In the WooCommerce tab, target a nonempty cart or an individual product or variation. Pair it with a relevant upsell, or use exit intent for an on-site reminder. This does not send abandoned-cart emails. Optional country rules use your site's existing local geolocation or proxy configuration. Unknown countries do not match.

= How do I show an accessory after a customer adds a WooCommerce product? =

Create a popup and add a link to the accessory in Content. In the WooCommerce tab, enter the main product ID in **Open after adding WooCommerce product or variation ID**, then save the popup. Add the main product on your site to test it. A parent product ID includes its variations; a variation ID matches only that variation. The popup opens only after WooCommerce confirms the add, and the same operation cannot open it twice. It still respects the schedule, page and device rules, and the automatic display limit. Clear affected page caches after creating or changing this campaign. No add-to-cart attempt, old cart contents or failed add opens it.

= Can I embed a form I already use? =

Under Integrations, pick a published Contact Form 7 or WPForms form you can edit. Tickloom loads it on the same site when the popup appears. Keep the provider confirmation, close the popup or show a public code after successful submission. Use a message confirmation for the Tickloom action with WPForms. Tickloom does not receive submitted fields. Do not enter secret or single-use codes.

= Can I collect email addresses without another form plugin? =

Enable Email subscriptions under Integrations and write the consent statement visitors must actively accept. WordPress stores their email, popup reference, consent text and submission time. Administrators can export a CSV. WordPress privacy tools support export and erasure. If you configure a webhook, disclose the recipient and handle erasure there separately. Set TICKLOOM_POPUPS_WEBHOOK_SECRET in wp-config.php if the receiving service verifies the X-Tickloom-Signature HMAC.

= How do I tell which popup message works better? =

In A/B Test, turn on aggregate measurement and add variant B to compare another message, image or link against the original. The variant stays consistent for the current browser tab. Totals count events, not unique people. Editing either message starts a new set of counts.

= Can I show a countdown inside a popup or open it from a promo bar? =

Paste the Website Shortcode from Tickloom Countdown Timers into the popup content. Link a supported timer in Integrations to close the popup at its deadline and prevent it opening afterward. If there is also a closing delay, the earlier event takes priority. To open it from Promo Bars, use the direct popup link from Embed codes as the bar's button URL on an eligible public page.

= Can I customize closing, sizing and CSS? =

In Appearance, fit the popup to its content or set dimensions and padding. Choose colors, a blur, close button placement and whether clicking the backdrop or pressing Escape closes it. Custom CSS accepts supported declarations only. The close button remains available when both Escape and automatic closing are unavailable.

= What happens without JavaScript? Can I use a popup in email? =

A button with a fallback destination remains a real link without JavaScript. An email link takes the reader to a public webpage. It does not run the popup inside the email.

= Does Tickloom Popups support GDPR and ePrivacy compliance? =

A same-site request checks the popup, page, viewport and applicable URL or trigger information. It normally omits cookies, but audience or cart rules may need your existing site session. Add-to-cart campaigns keep a product ID and one-time receipt in the WooCommerce session. The receipt is valid for 60 seconds, and expired entries are removed on the next cart or popup request or when the session expires; no separate tracking cookie is set. Frequency limits keep opening times in browser storage, and an A/B variant is kept in the current tab. Local statistics are aggregate. Anonymous event limits use aggregate counters by default, without recording visitor IP addresses. The optional data layer can feed GA4 only through your tag manager; require analytics consent there. Tickloom does not assign visitor identities or send analytics to its developers.

Optional signups store emails and consent in WordPress. Use its export and erasure tools. In Settings, choose local subscription retention in days, or 0 for manual deletion. Disclose any webhook and manage data in providers and exports separately. Enable opt-in uninstall cleanup to remove local plugin data; deactivation retains it. No plugin alone ensures compliance.

= Does it work on WordPress Multisite? =

Yes. Activate it separately on each site rather than network-wide.

== Screenshots ==

1. Create a popup in the tabbed editor and preview it before you publish.
2. Choose when and where a popup appears with triggers and display rules.
3. Connect a countdown or form from the Integrations tab.
4. See a popup live on a WordPress page.

== Changelog ==

= 0.12.0 =
* Preview unsaved edits with a ticking countdown, find variant results under A/B Test and open or install Signups from the sidebar.
* Embed a published Tickloom Signups form and use its confirmation settings.
* Optionally skip automatic opens for visitors who signed up in this browser.

= 0.11.0 =
* Target or exclude popup pages with same-site URLs and regular expressions, one per line.

= 0.10.1 =
* Let current Promo Bars versions check a linked popup's page and UTM rules before showing its automatic button.

= 0.10.0 =
* Put cart, geolocation and discount settings in a dedicated WooCommerce tab.
* Let a shopper apply a published WooCommerce coupon from a popup and see the result.
* Save the selected cart trigger product from the popup editor.
* Add a compact, non-modal panel that visitors can dismiss and open again.
* Use the original fixed Countdown deadline for companion campaign drafts.

= 0.9.0 =
* Open a relevant popup after WooCommerce confirms a selected product was added to the cart, including classic and block add-to-cart paths.

= 0.8.0 =
* Add optional data layer events for popup views, link clicks, closes and successful subscriptions, with GA4 setup guidance.

= 0.7.1 =
* Add optional cleanup for expired local subscriptions.
* Bound anonymous signup and statistics traffic, reject repeated event tickets, and continue retention cleanup in small batches.
* Explain benefits on the Plugins screen.

= 0.7.0 =
* Save and reuse named content and appearance presets without publishing the popup. Rules, schedules and integrations are excluded.

= 0.6.2 =
* Add a dismissible admin review reminder.

= 0.6.0 =
* Add a visual editor for A/B creative, UTM rules and weekly windows.
* Embed selected Contact Form 7 or WPForms forms with a post-submit action.

[Complete release history](https://github.com/dominiczajac/popup/blob/341443c9e655716cddf9be4ea3f23498dad7c105/readme.txt#changelog)
