# Popup page rules

Accept one full same-site URL or a bounded path regex per line in the existing include/exclude fields. Existing IDs, exact paths, prefix rules, page scopes, UTM rules and legacy limits retain their behavior. A matching exclusion still wins. The server continues to match against the signed page context.

This PR is independent of the review-prompt PR.

## Rule examples

Paste one entry per line in either field. An exclusion overrides an include and normally takes precedence over a selected display scope.

```text
https://shop.example.com/seasonal-offer/
/clearance
123
prefix /offers
regex ^/sale/[a-z-]+$
```

Full URLs are converted to paths on the current site. Queries and fragments are ignored, except for plain WordPress `?p=` and `?page_id=` permalinks. Regex rules are case-sensitive, use normalized decoded paths without trailing slashes, and support common grouping, alternatives, character classes and quantifiers. Exact and prefix exclusions also match case variants of the path. Each list accepts up to eight 240-byte regex patterns. The server bounds match work and does not execute PCRE directives or advanced constructs. An invalid rule blocks saving rather than changing the scope silently.
