# Popup page rules

Accept one full same-site URL or a bounded path regex per line in the existing include/exclude fields. Existing IDs, exact paths, prefix rules, page scopes, UTM rules and legacy limits retain their behavior. A matching exclusion still wins. The server continues to match against the signed page context.

This PR is independent of the review-prompt PR.
