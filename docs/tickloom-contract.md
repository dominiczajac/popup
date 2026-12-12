# Tickloom integration contract

## Signups v1

| Surface | Producer | Consumer |
| --- | --- | --- |
| document event tickloom:signup | Signups | Popups, Promo Bars |
| data-tickloom-source with popup:id or bar:id | Popups, Promo Bars | Signups |
| localStorage key tickloom.subscriber | Signups | Popups, Promo Bars |
| action tickloom_signups_subscribed | Signups | Other WordPress code |

The document event contains formId, status, code, source, and closeContainer. The optional message and hasAction fields let companion interfaces retain visible downloads and codes. Accepted signup statuses are ok and pending_confirmation. Source types include block, shortcode, popup and bar. The event and optional analytics data layer carry no names or email addresses.

A same-origin redirectUrl can accompany a successful submission. The companion hosting the frame checks the target origin and performs the navigation on the containing page.

The browser marker has version 1, an at timestamp in milliseconds, and a list of form IDs. It indicates that the browser submitted a signup the destination accepted, including requests awaiting confirmation. It is browser-local and is not authentication or proof of a subscription.

A companion may hide optional campaigns for that browser. Popups use the marker for automatic triggers. A frame relays only its own validated signup event to the parent from the same origin. On pages without a compatible companion, the shortcode and block work independently.

The PHP action receives the local log ID and an array with form_id, status and source. Integrations detect installed classes or version constants at runtime.

## Planned v2 surfaces

| Surface | Producer | Consumer |
| --- | --- | --- |
| localStorage key tickloom.deadline.{timer_id} | Signups, Countdown Timers | Countdown Timers, Popups, Promo Bars |
| URL parameter tlk with an opaque deadline ID | Email service | Countdown Timers |
| function tickloom_countdown_personal_deadline | Countdown Timers | Signups |

Countdown Timers owns the personal deadline and its expiry behavior. The v2 surfaces become available when the personal-deadline integration is implemented.
