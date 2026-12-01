# Initial architecture and integration

The first version opens offers and coupons from a click or an exact popup fragment. It is an independent plugin. A private post stores the administrative name and publication status. A single versioned post-meta array stores the popup configuration and its revision. Protected editor actions serialize changes with a database lock. The public query reads one ID and observes publication and complete configuration in a single lookup.

The HTML loader contains localized controls and a same-origin REST template. The resolver returns a public projection only for active campaigns. The browser checks the request token and monotonic deadline. It opens a native dialog and renders the same presentation in the authorized preview. The opaque token correlates a response with its request. It is not a credential. The browser does not use storage for visitors.

Schedules use an inclusive start and exclusive end in UTC. The stored editing time zone preserves the local interpretation after changes to WordPress settings. Ambiguous times require an explicit occurrence.

## Companion plugins inspected

- Promo Bars 0.4.11, commit 419afe23fc8203e1ce5b0d663fcaeff088f410ed. Its CTA validator and resolver preserve an HTTP or HTTPS fragment for a popup link. The popup button shortcode can also provide a fallback address.
- Countdown Timers 12.9.10, commit 918a808a69f1e357de144d5148b693c83f08389f. An adjacent button uses the standard block or shortcode. Countdown exposes renderer configuration classes and a deadline parser. A stable public authoritative deadline provider for this integration was not found. The popup uses its own schedule.

## Page cache

Bypass caching for this plugin's resolver on both pretty and plain REST routes. Preserve the script when optimizing JavaScript and keep its scoped styles for dynamically created dialog markup. Whole-page HTML can stay cached while responses are looked up on demand. Refresh affected HTML after changing the loader scope or editing a trigger.
