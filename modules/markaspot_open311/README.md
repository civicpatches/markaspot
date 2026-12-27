# Mark-a-Spot Open311

This module implements the GeoReport v2 (Open311) API for Drupal, enabling service request management through a standardized REST interface.

## Overview

The module provides REST resources that expose Drupal nodes as GeoReport v2 service requests and taxonomy terms as services.

- **Format Support**: JSON (`.json`) and XML (`.xml`) via URL suffix
- **Specification**: [GeoReport v2](http://wiki.open311.org/GeoReport_v2/)

## API Endpoints

### GET /georeport/v2/requests.json

Retrieve service requests with optional filtering.

**Parameters:**

| Parameter | Type | Description |
|-----------|------|-------------|
| `id` | string | Filter by `service_request_id`; accepts one ID or a comma-separated list of up to 100 IDs |
| `limit` | int | Maximum results to return |
| `offset` | int | Pagination offset |
| `cursor` | string | Optional keyset cursor from `meta.next_cursor` |
| `status` | string | Filter by status (comma-separated) |
| `service_code` | string | Filter by category code |
| `start_date` | string | Filter by date range start |
| `end_date` | string | Filter by date range end |
| `bbox` | string | Bounding box filter: `minLng,minLat,maxLng,maxLat` |
| `q` | string | Text search in title/body/address |
| `sort` | string | Sort field with optional direction prefix (see below) |
| `extensions` | bool | Enable Mark-a-Spot extensions (includes `meta.total`) |
| `group_filter` | bool | Filter by user's organisation membership (see below) |

### GET /georeport/v2/requests/{id}.json

Retrieve a single service request by ID.

### POST /georeport/v2/requests.json

Create a new service request.

### GET /georeport/v2/services.json

List available service categories.

### GET /georeport/v2/points.json

List the positions of all public reports of a jurisdiction, or of those that
match a search, see [Map points](#map-points).

## Configuration

Configure at: `/admin/config/services/markaspot-open311`

### Status Configuration

Map taxonomy terms to Open311 status values (open/closed).

### Field Access

Configure which fields are exposed via API for different access levels:
- **Public**: Unauthenticated requests
- **User**: Authenticated users
- **Manager**: Users with manager permissions

### Group Integration

When the Group module is installed, enable organisation-based filtering:

- **Enable Group Filtering**: Allow `group_filter` parameter
- **Group Type**: Specify which group type to filter by (default: `organisation`)

## Group-Based Filtering

Filter service requests by user's group membership. Requires:

1. [Group module](https://www.drupal.org/project/group) installed
2. Group type configured (e.g., `organisation`)
3. Service requests assigned to groups via `group_node:service_request` plugin
4. Users as members of organisation groups

### Usage

```
GET /georeport/v2/requests.json?group_filter=1
```

**Behavior:**

| User Type | Result |
|-----------|--------|
| Anonymous | Parameter ignored, returns public requests |
| Authenticated (no groups) | Returns empty result |
| Authenticated (member of orgs) | Returns requests in user's organisations |
| Super-admin (uid 1) | Returns all requests across all organisations |

### Permission Model

Group module controls view/edit permissions:

| Group Role | View | Edit |
|------------|------|------|
| Member | All in group | All in group |
| Outsider | All in group | Own only |
| Anonymous | Published only | None |

Configure group permissions at: `/admin/group/types/manage/[type]/permissions`

## Sorting

> **Note:** The Open311 GeoReport v2 standard does not define a sort parameter.
> This is a Mark-a-Spot extension for enhanced usability.

The `sort` parameter supports JSON:API style sorting with a `-` prefix for descending order.

### Supported Sort Fields

| Parameter Value | Entity Field | Description |
|-----------------|--------------|-------------|
| `created` | `created` | Creation date (ascending) |
| `-created` | `created` | Creation date (descending, default) |
| `updated` | `changed` | Last modified date (ascending) |
| `-updated` | `changed` | Last modified date (descending) |
| `status` | `field_status` | Status taxonomy term (ascending) |
| `-status` | `field_status` | Status taxonomy term (descending) |
| `service_code` | `field_category` | Category taxonomy term (ascending) |
| `-service_code` | `field_category` | Category taxonomy term (descending) |
| `nid` | `nid` | Numeric node ID (ascending) |
| `-nid` | `nid` | Numeric node ID (descending) |
| `request_id` | `request_id` | Request ID string (ascending) |
| `-request_id` | `request_id` | Request ID string (descending) |

### nid vs request_id

Use `nid` for proper numeric sorting of request IDs:

- `request_id` is a string (e.g., "47-2026") and sorts alphabetically: 1, 10, 11, 2, 3...
- `nid` is a numeric integer and sorts correctly: 1, 2, 3, 10, 11...

**Recommendation:** Use `sort=-nid` or `sort=nid` when sorting by ID.

### Examples

```
GET /georeport/v2/requests.json?sort=-created     # Newest first (default)
GET /georeport/v2/requests.json?sort=created      # Oldest first
GET /georeport/v2/requests.json?sort=-updated     # Recently updated first
GET /georeport/v2/requests.json?sort=-nid         # Highest ID first (numeric)
GET /georeport/v2/requests.json?sort=nid          # Lowest ID first (numeric)
```

### Backward Compatibility (Deprecated)

The legacy `sort=DESC` and `sort=ASC` values are still supported for backward
compatibility and default to sorting by `created` date. New implementations
should use the JSON:API style format above.

```
GET /georeport/v2/requests.json?sort=DESC  # Deprecated, same as sort=-created
GET /georeport/v2/requests.json?sort=ASC   # Deprecated, same as sort=created
```

## Mark-a-Spot Extensions

Enable with `extensions=true&meta=true` to get:

```json
{
  "requests": [...],
  "meta": {
    "total": 1234,
    "limit": 20,
    "offset": 0,
    "next_cursor": "eyJ2IjoxLCJmaWVsZCI6ImNyZWF0ZWQiLCJkaXJlY3Rpb24iOiJBU0MiLCJ2YWx1ZSI6MTc3Nzc3Nzc3NywibmlkIjo0Mn0"
  }
}
```

`limit`, `offset`, and `page` stay backwards compatible. New clients that
need stable paging while requests are edited can pass the returned
`meta.next_cursor` as `cursor` on the next request. Cursor pagination is not
available with the text-search `q` parameter; keep using offset pagination for
search result pages.

### Omitting permission flags

List reads with an API key can add `permissions=false`. The response then leaves
out `extended_attributes.markaspot.permissions` and `editable`, and Drupal skips
three entity access checks per report. The set of returned reports and all other
fields stay the same. Requests without an API key ignore the parameter. The
presence of a key decides, so send either a session or a key, not both. If the
key account may escalate or delegate, `permissions` still carries those two
flags.

```
GET /georeport/v2/requests.json?extensions=summary&permissions=false
```

### Map points

`GET /georeport/v2/points.json` returns the positions of all public reports of a
jurisdiction in one compact response, for maps that would otherwise page through
the request list. It is not part of Open311 and only exists as JSON.

| Parameter | Type | Description |
|-----------|------|-------------|
| `jurisdiction_id` | string | Required, ID or slug. Without it the response is a 400 |
| `langcode` | string | Language of the names, negotiated like in the request list |
| `q` | string | Optional text search, see below. Empty means all reports |

All other parameters are ignored.

```json
{
  "total": 1250,
  "complete": true,
  "categories": { "12": { "name": "Litter", "color": "#5A7D2B", "icon": "i-lucide-trash" } },
  "statuses": { "3": { "name": "In progress", "color": "#E0A100", "icon": "i-lucide-clock", "state": "open" } },
  "points": [ ["42-2026", 52.37403, 4.88969, 12, 3, 1767225600] ]
}
```

- A point holds the request ID, latitude, longitude, category, status and
  creation time (Unix), newest first. Category and status are `null` when the
  report has none. The request list treats a report without a status as open.
- Names, colors, icons and states equal those of the request list with
  `extensions=summary`. A value the term does not have is an empty string. The
  name of a category that no longer exists is `null`.
- Only published reports with a position are included, whatever the key account
  may read elsewhere. The values come from the default translation of a report.
- Above 10,000 points, `complete` is `false`, `points` is empty and `total` still
  holds the number of reports, also with `q`. Use the request list in that case.
- The endpoint accepts API keys only. A session, with or without a key, and
  anonymous requests get a 403. The key account needs the permissions
  `restful get georeport_request_index_resource` and `access open311 extension`
  (or `access open311 advanced properties`).
- Jurisdiction scope and workspace visibility are those of the request list.
  Responses are never cached (`private, no-store`).
- The rate limits are fixed and separate from those of the request list: 600
  requests per minute and key account, and 60 with `q`. All visitors of a site
  usually share one key account, so limit each visitor in front of the API.

With `q` the response has the same shape and holds the matching reports only;
`total` is their number.

- The search covers title, body, request ID, street (`address_line1`) and postal
  code of published translations, whatever the key account may see. It never
  covers e-mail addresses.
- Only reports the response without `q` contains can match. All matches are
  returned.
- An input that equals the ID of such a report returns that report only.
- Input without a word of at least three letters or digits matches nothing. A
  `q` that is not a single UTF-8 string is a 400.
- When the search fails, takes longer than 10 seconds or is not available, the
  response is a 503. Request IDs are found without Search API as well.

## Dependencies

- Drupal Core REST
- Mark-a-Spot Core

### Optional

- Group module (for organisation filtering)
- Group Node module (gnode)

## Development

### Service

The main processing service is `markaspot_open311.processor`:

```php
$processor = \Drupal::service('markaspot_open311.processor');
$query = $processor->createNodeQuery($parameters, $user);
```

### Hooks

- `hook_markaspot_open311_request_alter(&$request, $node)` - Modify API response
- `hook_markaspot_open311_create_alter(&$values, $request_data)` - Modify node creation

### Credential-restricted list filters

An integration can tag a service that implements
`RestrictedListFilterInterface` with `markaspot_open311.restricted_list_filter`.
The service selects a fixed entity field and normalizes values for its named
query parameter. GeoReport applies the resulting equality condition to the
existing collection query, with its normal access restrictions.

Grant a registered parameter to a named API key config entity in
`markaspot_open311.restricted_list_filters`:

```yaml
grants:
  integration_key:
    - field_integration_status
```

Grants use the ID of the credential Drupal authenticated. They apply even
when credentials share an account, and they do not grant field serialization
or access to additional reports.
Use a separate API credential for any proxy that attaches its key to public
requests. A shared key represents the same caller to Drupal.

## Changelog

See CHANGELOG.md for version history.
