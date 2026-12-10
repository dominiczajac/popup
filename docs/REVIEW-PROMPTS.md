# Review prompts across Tickloom

The three plugins share a site-specific WordPress user preference containing only the last automatic card timestamp and whether the administrator has explicitly confirmed a review. Each plugin holds its own usage, display and response state. Nothing is reported to Tickloom or queried from WordPress.org. The only external navigation is the administrator's **Write a review** action. The disclosure does not ask for a rating or screen for sentiment.

## Schedule and eligibility

- **Countdown Timers** starts the seven-day clock after the administrator copies an embed from a saved timer. Loading an editor or its automatic preview does not qualify.
- **Popups** and **Notification & Promo Bars** require a successful save of a published, unpaused campaign and a later visit to the plugin's main screen while that campaign is active. Unsaved previews, drafts, paused campaigns and the post-save reload do not qualify. Existing installations are not backdated or qualified by updating the plugin.
- An automatic card is consumed on display. A plugin gets one initial card and, only if requested on that card, one reminder no sooner than 30 days after the request. The site-wide interval starts when a card is displayed and is 30 days by default, or 14 days after an administrator chooses **Already reviewed** for any member. The shorter interval never overrides an individual reminder or opt-out.
- **Write a review** mutes the plugin and opens its official review form. This does not confirm a review. The two review actions remain in the footer and work without JavaScript.

## Updating in stages

The new versions preserve legacy per-plugin `dismissed` and `dismissed:<timestamp>` values as permanent opt-outs. Any unexpired timestamp in a legacy preference, including a plain numeric value, continues to hold off the whole suite, but does not confirm a review. The legacy values are left unchanged.

An older version does not read the new clock, so its old global admin notice can still appear during a mixed-version rollout. The new versions use the shared budget with one another and never elect an older plugin. Update all active Tickloom plugins together for the new limit to apply to every automatic card.

## Maintenance and verification

`php tests/admin-review.php` checks the same state contract in each repository. Keep the three independent copies of `includes/admin-review-state.php` compatible (only the PHP class names differ). The server reserves a card under a shared, per-user/per-site MySQL or MariaDB session lock, then marks the plugin slot consumed immediately before rendering. If the lock cannot be acquired, no card is shown. On a site that declares SQLite, no automatic cards are rendered, but both manual actions remain available. The WordPress.org destination always opens after an explicit click, even if a database write cannot save the local opt-out.

The footer uses native, nonce-protected WordPress form buttons styled as links. This works without JavaScript and prevents a link prefetch from muting a plugin or recording a declaration. With uninstall cleanup enabled, the plugin removes its own preferences. The last installed member removes the shared clock.
