# Mark-a-Spot Nuxt

This module provides integration with Nuxt.js for a decoupled front-end experience in Mark-a-Spot.

## Features

- JSON API endpoints for Nuxt.js front-end
- Configuration sharing between Drupal and Nuxt
- Authentication handling for decoupled front-end
- Form mode settings for Nuxt integration

## Integration

This module works with:

- Mark-a-Spot service request system
- JSON API module
- Nuxt.js front-end application
- Configuration management

## Technical Notes

- Provides custom endpoints for Nuxt.js integration
- Implements settings controllers for configuration sharing
- Handles authentication and authorization for API access
- Enables progressive web app capabilities

## Map points of the report list

`GET /jsonapi/node/service_request?mapPoints=1` answers with the position of
every report the same list request would find page by page. It takes the same
filters as the list and returns plain JSON (`application/json`):

```json
{
  "complete": true,
  "total": 539,
  "withoutPosition": 3,
  "points": [["112-2026", 50.12345, 7.12345, 12, 3, 1766650000, 1]]
}
```

A point holds, in this order: request ID, latitude, longitude, category term ID,
status term ID, creation time and published flag (0 or 1). A category or status
that is not set is `null`. The values are those of the original language. `total`
counts all reports found, `withoutPosition` those of them without a position.

- Only the exact value `1` switches the answer, and only for this collection.
  Other values and other resource types keep the usual JSON:API answer.
- Visibility is that of the list: same query, same filter checks. Two kinds of
  reports are left out: those without a jurisdiction, and drafts the account
  only finds through a published translation.
- Sort, page, sparse fieldsets and includes have no effect. A filter the list
  rejects is rejected here as well.
- Above 10,000 reports there are no points instead of a subset: `complete` is
  `false`, `total` and `withoutPosition` are `null`, `points` is empty. Narrow
  the filter to get an answer.
- The answer is never cached (`Cache-Control: private, no-store`).

| Status | Reason |
|---|---|
| 400 | Combined with `resourceVersion`, or a malformed parameter |
| 403 | Not signed in |
| 403 | No view access to `field_category`, `field_status` or `field_geolocation` for reports in general; a right limited to own reports, or to the reports of the account's jurisdictions, is not enough |
| 403 | The site lacks one of these fields, `request_id` or `field_jurisdiction` |
| 403 | A jurisdiction among the reports found has no operations dashboard in its tier. Platform administrators are exempt |
| 403 | A filter the list refuses as well |

## Correlation logging

The module requires Monolog and configures every channel to write JSON lines to
`php://stderr`, alongside all enabled Drupal loggers, including dblog, ECA and
syslog. Drupal log lines still reach Drush's console logger during CLI commands
such as `drush deploy`.
No site services file is required. Defaults are registered before site service
overrides, so a site can replace `monolog.channel_handlers` and
`monolog.logger.processors` in its own services YAML.
Sites importing configuration must also include `monolog` in the source
`core.extension` module list. Update hook `markaspot_nuxt_update_11921()` enables
it in active configuration, but a later configuration import must retain it.

`X-Request-Id` accepts a UUID v4. Invalid or missing values are replaced. Main
requests, subrequests, early HTTP bootstrap logs and response headers use the
same correlation ID. An outer middleware refreshes the header on Internal Page
Cache hits. Entries outside an HTTP request use a null ID; the bootstrap
fallback is disabled for CLI. This UUID is separate from the report number
also named `request_id` elsewhere in the application.

Each stderr line contains only `timestamp`, `service`, `request_id`, `channel`,
`level` and `message`. Context, exceptions and request metadata are never dumped.
Only numeric/boolean operational placeholders (counts, limits, timing, status,
codes, attempts and sizes), the validated correlation UUID and exception code
locations (`%type`, `%function`, `%file`, `%line`) are substituted unchanged.
Exception messages and backtraces remain redacted. Other placeholder values
are replaced with `[redacted]`. Message templates must not contain literal
request bodies or personal data; common
credential, URL, address and IP patterns receive additional redaction. Dblog
keeps its existing message template and variables, plus `@correlation_id` for
lookup. Context uses `correlation_id` and `@correlation_id`, preserving existing
report-number keys; the JSON field remains `request_id`. Messages are capped at
16 KiB, followed by `…[truncated]` when shortened. JSON escaping is also bounded
so that even control characters keep the complete line below 64 KiB.

Collect stderr with the container runtime or cluster log collector. This module
does not configure PHP-FPM stream forwarding, log rotation or retention.
