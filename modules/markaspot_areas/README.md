# Mark-a-Spot Areas

Optional Drupal module providing geographic area-based organisation assignment
with versioned GeoJSON area sets, deterministic topology validation, simulation,
and immutable decision auditing.

## Standalone Operation

`markaspot_areas` has no hard dependency on `markaspot_nuxt`. It can be used
directly through Drupal's admin UI at `/admin/config/markaspot/areas` as well as
through the cookie-authenticated JSON API under `/api/areas/`.

When `markaspot_nuxt` is installed, API availability is governed by
`FeatureScopeResolver::isAreasEnabledForRoot()` (enterprise/self-hosted or
enterprise showcase stacks with `organisations` enabled; root jurisdictions may
opt out via `features.areas = false` in `field_nuxt_config`). Without
`markaspot_nuxt`, API access follows `markaspot_operating_mode`
(`self_hosted` enabled, `saas` disabled; when unset, disabled if
`markaspot_fastmap` is installed).

## Permissions

Four independent permissions are defined (no global bypass):

- `view markaspot areas` — view working area sets and run simulations.
- `edit markaspot areas` — save drafts and validate/apply GeoJSON imports.
- `publish markaspot areas` — publish drafts and restore historical revisions as
  drafts.
- `view markaspot areas decisions` — inspect recorded routing decisions on
  accessible `service_request` reports.

In addition to the Drupal permission, every account must hold an explicit
individual admin group role (`<jur_bundle>-tenant_admin`, `<jur_bundle>-admin`,
`jur-tenant_admin`, or `jur-admin`) on the verified root jurisdiction.

## HTTP API Endpoints

All endpoints require cookie session authentication (`_auth: ['cookie']`),
`_format: json`, and return `Cache-Control: private, no-store, max-age=0`,
`Pragma: no-cache`, `Vary: Cookie`, `X-Accel-Expires: 0`, and
`X-Content-Type-Options: nosniff`. Every `POST` and `PUT` endpoint requires the
`X-CSRF-Token` request header.

| Method & Path | Permission | Content-Type | Max Body |
|---|---|---|---|
| `GET /api/areas/{root}` | `view \| edit \| publish` | — | — |
| `PUT /api/areas/{root}/draft` | `edit` | `application/json` | 4 MiB |
| `POST /api/areas/{root}/validate` | `view \| edit \| publish` | `application/json` | 16 KiB |
| `POST /api/areas/{root}/publish` | `publish` | `application/json` | 16 KiB |
| `POST /api/areas/{root}/simulate` | `view` | `application/json` | 16 KiB |
| `GET /api/areas/{root}/revisions` | `view \| edit \| publish` | — | — |
| `GET /api/areas/{root}/revisions/{id}` | `view \| edit \| publish` | — | — |
| `POST /api/areas/{root}/revisions/{id}/restore` | `publish` | `application/json` | 16 KiB |
| `POST /api/areas/{root}/import/validate` | `edit` | `application/geo+json` | 2 MiB |
| `POST /api/areas/{root}/import/apply` | `edit` | `application/geo+json` | 2 MiB |
| `GET /api/areas/decisions/{report_uuid}` | `view decisions` | — | — |

The `/import/validate` and `/import/apply` endpoints read raw GeoJSON bytes from
the request body and receive canonical JSON options in a single unpadded
base64url `X-Areas-Import-Meta` header (maximum 4096 encoded ASCII bytes).

## Reverse Proxy / Nginx Rules (Standalone Self-Hosted)

The PHP controller caps `php://input` stream reads after authentication, CSRF,
entitlement, flood, and lock checks. To prevent Nginx from buffering oversized
or malformed requests before they reach PHP-FPM, configure these rules while
keeping `map` directives in the top-level `http {}` context and keeping a single
`fastcgi_pass` block for PHP execution:

```nginx
# Top-level http {} context (evaluated on Nginx-normalized $uri):
map $uri $areas_api_route {
    default "";
    "~*^/(?:index\.php/)?(?:[a-z]{2}(?:-[a-z]{2,4})?/)?api/areas/[1-9][0-9]{0,9}/import/(?:validate|apply)\z" import;
    "~*^/(?:index\.php/)?(?:[a-z]{2}(?:-[a-z]{2,4})?/)?api/areas/[1-9][0-9]{0,9}/draft\z" draft;
    "~*^/(?:index\.php/)?(?:[a-z]{2}(?:-[a-z]{2,4})?/)?api/areas(?:/|$)" other;
}

# Case-sensitive exhaustive method allowlist.
map $request_method $areas_api_method {
    default reject;
    "~^(?:GET|HEAD)\z" read;
    "~^(?:POST|PUT)\z" write;
}

# Strict Content-Type allowlists for POST/PUT (using $http_content_type so
# duplicate or underscore-variant headers fail closed with 415 before PHP-FPM).
map $http_content_type $areas_api_ct_json_ok {
    default 0;
    "~*^application/json(?:\s*;\s*charset=utf-8)?\z" 1;
}

map $http_content_type $areas_api_ct_geojson_ok {
    default 0;
    "~*^application/geo\+json(?:\s*;\s*charset=utf-8)?\z" 1;
}

map "$areas_api_route:$areas_api_method" $areas_api_ct_ok {
    default 0;
    import:write $areas_api_ct_geojson_ok;
    draft:write $areas_api_ct_json_ok;
    other:write $areas_api_ct_json_ok;
}

map $http_transfer_encoding $areas_api_has_te {
    default 1;
    "" 0;
}

map $http_content_length $areas_api_missing_cl {
    default 0;
    "" 1;
}

map $http_content_length $areas_api_read_cl_bad {
    default 1;
    "" 0;
    "0" 0;
}

# Exact pre-buffering decimal Content-Length caps (no leading zeros; fail-closed:
# 0 = within limit, 1 = rejected):
#   other:  <= 16384 bytes (16 KiB)
#   import: <= 2097152 bytes (2 MiB)
#   draft:  <= 4194304 bytes (4 MiB)
map $http_content_length $areas_api_len_over_16k {
    default 1;
    "~^(?:0|[1-9][0-9]{0,3}|1[0-5][0-9]{3}|16[0-2][0-9]{2}|163[0-7][0-9]|1638[0-4])\z" 0;
}

map $http_content_length $areas_api_len_over_2m {
    default 1;
    "~^(?:0|[1-9][0-9]{0,5}|1[0-9]{6}|20[0-8][0-9]{4}|209[0-6][0-9]{3}|20970[0-9]{2}|20971[0-4][0-9]|209715[0-2])\z" 0;
}

map $http_content_length $areas_api_len_over_4m {
    default 1;
    "~^(?:0|[1-9][0-9]{0,5}|[1-3][0-9]{6}|40[0-9]{5}|41[0-8][0-9]{4}|419[0-3][0-9]{3}|4194[0-2][0-9]{2}|419430[0-4])\z" 0;
}

map $areas_api_route $areas_api_len_over {
    default 1;
    import $areas_api_len_over_2m;
    draft $areas_api_len_over_4m;
    other $areas_api_len_over_16k;
}

# Sentinel decision map (evaluated only when $areas_api_route is non-empty;
# 0 = allow, 489..493 = reject; fail-closed default 490).
map "$areas_api_method:$areas_api_has_te:$areas_api_read_cl_bad:$areas_api_ct_ok:$areas_api_missing_cl:$areas_api_len_over" $areas_api_guard {
    default 490;
    "~^reject:" 491;
    "~^read:0:0:" 0;
    "~^read:" 490;
    "~^write:[^:]*:[^:]*:0:" 489;
    "~^write:1:" 492;
    "~^write:0:[^:]*:1:1:" 492;
    "~^write:0:[^:]*:1:0:1\z" 493;
    "~^write:0:[^:]*:1:0:0\z" 0;
}
```

Inside the `server {}` block (using unassigned sentinel codes `489..493`, strictly
outside Nginx's internal `494..499` codes including `494 Request Header Or Cookie
Too Large`, so responses outside `/api/areas/` remain untouched; wire `$no_cache`
into both `fastcgi_cache_bypass` and `fastcgi_no_cache` in your single
`fastcgi_pass` block):

```nginx
set $areas_api_reject 0;
if ($areas_api_route != "") {
    set $no_cache 1;
    set $areas_api_reject $areas_api_guard;
}
if ($areas_api_reject = 491) {
    return 491;
}
if ($areas_api_reject = 490) {
    return 490;
}
if ($areas_api_reject = 489) {
    return 489;
}
if ($areas_api_reject = 492) {
    return 492;
}
if ($areas_api_reject = 493) {
    return 493;
}

error_page 489 =415 @areas_415;
error_page 490 =400 @areas_400;
error_page 491 =405 @areas_405;
error_page 492 =411 @areas_411;
error_page 493 =413 @areas_413;

location @areas_400 {
    types { }
    default_type application/json;
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Cache-Control "private, no-store, max-age=0" always;
    add_header Vary "Cookie" always;
    return 400 '{"error":"Request body is not allowed for this method.","code":"body_not_allowed"}';
}

location @areas_405 {
    types { }
    default_type application/json;
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Cache-Control "private, no-store, max-age=0" always;
    add_header Vary "Cookie" always;
    add_header Allow "GET, HEAD, POST, PUT" always;
    return 405 '{"error":"Method not allowed.","code":"method_not_allowed"}';
}

location @areas_411 {
    types { }
    default_type application/json;
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Cache-Control "private, no-store, max-age=0" always;
    add_header Vary "Cookie" always;
    return 411 '{"error":"Content-Length header is required.","code":"length_required"}';
}

location @areas_413 {
    types { }
    default_type application/json;
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Cache-Control "private, no-store, max-age=0" always;
    add_header Vary "Cookie" always;
    return 413 '{"error":"Request body exceeds the maximum allowed size.","code":"payload_too_large"}';
}

location @areas_415 {
    types { }
    default_type application/json;
    add_header X-Frame-Options "SAMEORIGIN" always;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Cache-Control "private, no-store, max-age=0" always;
    add_header Vary "Cookie" always;
    return 415 '{"error":"Unsupported media type.","code":"unsupported_media_type"}';
}

# Inside your single PHP-FPM location block (e.g. location ~ ^/(index|update)\.php(/|$)):
# fastcgi_cache_bypass $no_cache $http_x_no_cache;
# fastcgi_no_cache $no_cache $http_x_no_cache;
```
