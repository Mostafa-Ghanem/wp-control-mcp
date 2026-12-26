# search-console

Read-only Google Search Console reports for one property: clicks, impressions, CTR and position; sitemaps; the index status of one URL; and the list of properties the service account can read.

- Module: `wp-control-mcp/modules/search-console/`, class `WPCMCP_Search_Console`
- Uses `WPCMCP_Google_Auth::request()` from `google-auth` (G01) for the token, the host allowlist and error redaction.
- Capability: `wpcmcp_view_insights`, granted to the service role.
- Scope: `https://www.googleapis.com/auth/webmasters.readonly` only.
- Not covered: sitemap submit, indexing requests, search appearance, hour and branded-classification dimensions, aggregation type, performance scope, the sitemap index parameter, and the AMP and rich-results parts of URL inspection.

## Abilities

| Ability | Mode | Input | Output |
|---|---|---|---|
| `grenada-wp-control/gsc-site-list` | `read` | `{}` | `sites[]`: `property`, `permission_level` |
| `grenada-wp-control/gsc-search-analytics` | `read` | see below | `rows[]` and the date range, notes |
| `grenada-wp-control/gsc-sitemap-list` | `read` | `property` | `sitemaps[]` |
| `grenada-wp-control/gsc-url-inspect` | `read` | `property`, `url`, `language_code` | `index_status`, `notes` |

### Properties

`property` is written as Search Console lists it:

- a URL-prefix property ending in `/`, for example `https://www.example.com/` or `https://example.com/blog/`;
- a domain property, `sc-domain:example.com`.

Anything else is refused before a request is sent. Use `gsc-site-list` to find the exact string. The property is put in the path once, percent-encoded once.

### gsc-search-analytics input

| Field | Rule |
|---|---|
| `property` | Required. See above. |
| `start_date`, `end_date` | Required. `YYYY-MM-DD` in Pacific time, both days included. `end_date` before `start_date` is refused. |
| `dimensions` | Up to five of `date`, `query`, `page`, `country`, `device`, each once. Empty means one total row. |
| `type` | `web` (default), `image`, `video`, `news`, `discover`, `googleNews`, `webMultimodal`. |
| `data_state` | `final` (default), `all`, `hourly_all`. |
| `row_limit` | 1 to 1000, default 100. |
| `start_row` | 0 or more, default 0. |
| `filters` | Up to 10, all must match. Each has `dimension` (`query`, `page`, `country` or `device`), `operator` (`equals` by default, `notEquals`, `contains`, `notContains`, `includingRegex`, `excludingRegex`) and `expression` (1 to 4096 characters). |

### gsc-search-analytics output

- `property`, `type`, `data_state`, `dimensions`, `row_limit`, `start_row`.
- `date_range`: `start_date`, `end_date`, `time_zone` = `Pacific time (America/Los_Angeles)`.
- `rows[]`: `keys` (in the order of `dimensions`), `clicks`, `impressions`, `ctr` (0 to 1), `position`. `position` is `null` for `discover` and `googleNews`, where Google does not report it.
- `next_start_row`: `start_row + row_limit` when a grouped request returned a full page; otherwise `null`.
- `incomplete_data_from`: the first date (or hour) still being processed, Pacific time, when Google reports it; otherwise `null`.
- `notes`: Google returns the top rows, not all rows; rows are sorted by clicks, highest first (by date when grouped by date); dates are Pacific time.

## Error codes

Every refusal below happens before any request is sent.

| Code | Status | When |
|---|---|---|
| `wpcmcp_gsc_property_invalid` | 400 | Not a URL-prefix property ending in `/`, nor `sc-domain:` followed by a domain. |
| `wpcmcp_gsc_date_invalid` | 400 | Not a real date in `YYYY-MM-DD` form. |
| `wpcmcp_gsc_date_range_invalid` | 400 | `end_date` is before `start_date`. |
| `wpcmcp_gsc_dimension_invalid` | 400 | Unknown dimension, a dimension used twice, or more than five. |
| `wpcmcp_gsc_filter_invalid` | 400 | Unknown filter dimension or operator, empty expression, or expression over 4096 characters. |
| `wpcmcp_gsc_type_invalid`, `wpcmcp_gsc_data_state_invalid` | 400 | Value outside the allowed list. |
| `wpcmcp_gsc_row_limit_invalid`, `wpcmcp_gsc_start_row_invalid` | 400 | Out of range. |
| `wpcmcp_gsc_url_invalid` | 400 | URL is not absolute http or https, has credentials, or is not under the property. |
| `wpcmcp_gsc_language_invalid` | 400 | `language_code` is not shaped like a BCP-47 code. |
| `wpcmcp_gsc_forbidden` | 403 | Google refused access. The message tells the user to add the service account email to the property in Search Console. |
| `wpcmcp_gsc_rate_limited` | 429 | Google rate limit. `retry_after` (seconds) is set only if G01 passes it on; see the known gap. Not retried. |
| `wpcmcp_gsc_auth_missing` | 503 | The `google-auth` module is not loaded. |
| other codes | as sent | Passed on unchanged from `WPCMCP_Google_Auth::request()`, which has already redacted them. |

## Behaviour

- An empty result is an empty list (`rows`, `sitemaps` or `sites`), not an error.
- A 403 can also come from a quota or from an API that is not enabled. The module does not see Google's reason, so the message is the same for all of them.
- URL inspection reports the version in Google's index. It is not a live test of the page.
- No ability sends a sitemap, a deletion or an indexing request. The only POST requests are `searchAnalytics/query` and `urlInspection/index:inspect`.

## Known gap: `retry_after`

`WPCMCP_Google_Auth::request()` (G01) does not pass the response headers of an error response on. So the Retry-After header of a 429 never reaches this module, and `retry_after` is `null` in practice. The module passes the value through as soon as G01 includes it in the error data. The acceptance test "429: passed on with retry_after" fails until then.

## Differences from the official documentation

- `rowLimit`: Google accepts 1 to 25,000, with a default of 1,000. This module accepts 1 to 1000 (as the task asks) with a default of 100 (chosen here to keep responses small).
- Dimensions: Google also accepts `searchAppearance`, `hour` and `brandedClassification`. The task lists five, so only those five are offered.
- Filters: Google also accepts `brandedClassification` and `filterLists`. Not offered.
- `aggregationType`, the performance `scope` (for example `generativeAi`) and the deprecated `searchType` are not offered.
- `sites/{siteUrl}/sitemaps` also takes a `sitemapIndex` parameter. Not offered.
- URL inspection also returns `ampResult`, `mobileUsabilityResult` (deprecated) and `richResultsResult`. Not returned.
- URL-prefix properties must end in `/`. The URL inspection page says so; this module applies the rule to every ability.
- Google's error page lists 429 as `rateLimitExceeded` and does not say that a Retry-After header is sent, so `retry_after` may be absent even after the G01 change.

Official pages checked: searchanalytics/query, urlInspection.index/inspect, sitemaps/list, sites/list, the standard error messages page, the UrlInspectionResult resource, and the API reference index.

## Tests

`tests/acceptance/G02-search-console-test.php` runs the real `WPCMCP_Google_Auth` with a generated RSA service-account key. Only `wp_remote_request()` and the transients are stubbed. It checks the six cases in the task, the output notes, the request options, URL inspection, sitemaps, sites, the token scope, and that every request is a read.

This proves the plugin logic against stubs. It has not been run against a live WordPress site or against Google's servers, and it has not been run on PHP 7.4.
