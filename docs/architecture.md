# Architecture and integration

A lightbox opens from a click, an exact popup fragment, a delay or mouse exit intent. It is an independent plugin. A private post stores the administrative name and publication status. A single versioned post-meta array stores the popup configuration and its revision. Protected editor actions serialize changes with a database lock. The public query reads one ID and observes publication and complete configuration in a single lookup.

The HTML loader contains localized controls, a same-origin REST template and the signed WordPress page context. The resolver checks each popup's device and page rules before sending its presentation. The browser uses viewport widths of 768 and 1024 pixels and opens a native dialog after the first response. The opaque request token correlates a response with its request. The browser uses storage only when an automatic display limit applies.

Schedules use an inclusive start and exclusive end in UTC. The stored editing time zone preserves the local interpretation after changes to WordPress settings. Ambiguous times require an explicit occurrence.

The content editor stores a bounded HTML fragment. The resolver revalidates Media Library image references before emitting image URLs and dimensions, and the browser builds the lightbox after opening. Version-one metadata is converted on read and written in the current format on the next save. Old headings and images are included in the editable content. The resolver offers inert compatibility fields for older cached front-end scripts.

## Companion plugins inspected

- Promo Bars 0.4.11, commit 419afe23fc8203e1ce5b0d663fcaeff088f410ed. Its CTA validator and resolver preserve an HTTP or HTTPS fragment for a popup link. The popup button shortcode can also provide a fallback address.
- Countdown Timers 12.9.10, commit 918a808a69f1e357de144d5148b693c83f08389f. An adjacent button uses the standard block or shortcode. The optional closing integration reads the selected campaign through the renderer's config adapter. It uses the companion plugin's deadline parser on each resolve and falls back to the popup's own schedule and closing delay if the campaign or companion is unavailable.

## Automatic opening

A private post-meta marker indexes popups configured for automatic opening. The HTML loader lists eligible IDs and their trigger settings, without content. The resolver reads the current saved configuration before opening, so a pause, expiry or disabled trigger takes effect behind full-page caching. Refresh HTML caches after adding or changing triggers or widening display rules to load the new hints. Pages with no automatic candidates make no automatic frontend requests.

Timed triggers measure elapsed time from navigation and wait for a visible page. A passive scroll listener is installed only where scroll-triggered candidates exist and measures the vertical offset in CSS pixels from the top of the page. The resolver compares that distance with the current saved threshold. Exit intent listens for a mouse leaving the top edge of the viewport. The browser shows at most one automatic popup per page visit. An optional frequency limit checks the current resolver settings and stores only automatic opening timestamps in browser local storage. A site-scoped Web Lock serializes the check and reservation across tabs. The browser releases the reservation if the dialog was not shown. Capped automatic openings are suppressed when storage or Web Locks are unavailable.

## Page cache

Bypass caching for this plugin's resolver on both pretty and plain REST routes. Preserve the script when optimizing JavaScript and keep its scoped styles for dynamically created dialog markup. Whole-page HTML can stay cached while responses are looked up on demand. Refresh affected HTML after changing a popup's rules or triggers.
