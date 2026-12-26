# ga4

Google Analytics 4 reports through the Data API: traffic, conversions and real-time users. Read only.

- Module: `wp-control-mcp/modules/ga4/`, class `WPCMCP_GA4`
- Capability: `wpcmcp_view_insights`, granted to the service role.
- Uses the connection from [google-auth](google-auth.md): the service account key file is set by `WPCMCP_GOOGLE_KEY_FILE`, and every request goes through `WPCMCP_Google_Auth::request()` with `https://www.googleapis.com/auth/analytics.readonly`.
- Not covered: no admin API (no property, stream or user administration, no access reports), no user-level export, no writes.

## Configuration

Two constants in `wp-config.php`:

```php
define( 'WPCMCP_GOOGLE_KEY_FILE', '/secure/path/outside/webroot/service-account.json' ); // see google-auth
define( 'WPCMCP_GA4_PROPERTY_ID', '123456789' );                                       // a number, no "properties/" prefix
```

Add the service account email (the `client_email` in the key file) to the GA4 property as a **Viewer**: Admin, then Property access management. Without that, GA4 answers 403 and the error names the email to add.

## Abilities

| Ability | Mode | Input | Output |
|---|---|---|---|
| `grenada-wp-control/ga4-run-report` | `read` | `start_date`, `end_date`, `metrics`, optional `dimensions`, `limit` | `dimension_headers`, `metric_headers`, `rows`, `row_count`, `data_quality`, `currency_code`, `time_zone`, `property_quota` |
| `grenada-wp-control/ga4-realtime` | `read` | `metrics`, optional `dimensions`, `limit` | `dimension_headers`, `metric_headers`, `rows`, `row_count`, `property_quota` |

### Input

- `start_date`, `end_date`: `YYYY-MM-DD`, `today`, `yesterday`, or `NdaysAgo` such as `7daysAgo` (N is one to five digits). GA4 reads relative dates in the property's reporting time zone. When both are `YYYY-MM-DD` dates, `start_date` must not be after `end_date`. The module does not compare relative dates.
- `dimensions`: up to 9 GA4 names, such as `country`, `date`, `sessionSource`, or custom ones such as `customEvent:param`. Optional. Each name at most once.
- `metrics`: one to 10 GA4 names, such as `activeUsers`, `sessions`, `eventCount`. Each name at most once.
- `limit`: whole number from 1 to 1000. Default 100. `row_count` is the total number of rows GA4 has for the query, even when fewer are returned.

`ga4-realtime` covers GA4's default realtime window, the last 30 minutes. The module sends no `minuteRanges`, and the input has no window parameter.

### Limits

| Limit | Value | Where it is checked |
|---|---|---|
| Dimensions per request | 9 | Schema, then the module, before any request |
| Metrics per request | 10 | Schema, then the module, before any request |
| Rows per request | 1000 (task limit; GA4 allows 250,000) | Schema, then the module, before any request |
| Date ranges per request | 1 | Always one |

A request over a limit is refused and nothing is sent to Google.

### Output

`rows` is a list of `{ "dimensions": [...], "metrics": [...] }`, values in the order of the headers. Values are strings, as GA4 sends them.

GA4's responses can also carry `totals`, `maximums` and `minimums`. The module does not return them.

`data_quality` is GA4's own signal, copied only when GA4 sets it. Nothing is inferred:

| Field | Set when |
|---|---|
| `thresholded` | GA4 sets `subjectToThresholding`: the report was subject to thresholding, so GA4 may have withheld some data |
| `sampled`, `sampling` | GA4 sends `samplingMetadatas`: `sampling` has one entry for each item, with `samples_read_count` and `sampling_space_size` |
| `other_row_data_loss` | GA4 sets `dataLossFromOtherRow`: some data was rolled into the `(other)` row |
| `empty_reason` | GA4 sends `emptyReason` |
| `data_truncation` | GA4 sends `dataTruncationReasons` (type and message) |

`property_quota` holds the remaining quota buckets GA4 reports for the property, as `consumed` and `remaining`: `tokens_per_day`, `tokens_per_hour`, `concurrent_requests`, `server_errors_per_project_per_hour`, `potentially_thresholded_requests_per_hour`, `tokens_per_project_per_hour`. A bucket at `remaining: 0` is passed on as it is. If Google leaves one of the two fields out of a bucket, it is returned as 0.

`ga4-realtime` has no `data_quality` block: GA4's realtime response has no metadata, so no thresholding, sampling or (other) flag exists to report.

## Error codes

| Code | Status | When |
|---|---|---|
| `wpcmcp_ga4_not_configured` | 503 | `WPCMCP_GA4_PROPERTY_ID` is not defined. |
| `wpcmcp_ga4_property_invalid` | 500 | The property ID is not a positive whole number without leading zeros. The value is not echoed. |
| `wpcmcp_ga4_too_many_dimensions` | 400 | More than 9 dimensions. |
| `wpcmcp_ga4_too_many_metrics` | 400 | More than 10 metrics. |
| `wpcmcp_ga4_metric_required` | 400 | No metric. |
| `wpcmcp_ga4_limit_invalid` | 400 | `limit` is not a whole number from 1 to 1000. |
| `wpcmcp_ga4_name_invalid` | 400 | A dimension or metric name is not a GA4 API name, or is repeated. |
| `wpcmcp_ga4_date_invalid` | 400 | A date is not in an accepted format, or `start_date` is after `end_date`. |
| `wpcmcp_ga4_access_denied` | 403 | Google answered 403. The message names the service account email to add as a Viewer. |
| `wpcmcp_ga4_quota_exhausted` | 429 | Google answered 429. The message passes on what Google said. `retry_after` is the number of seconds from Google's Retry-After header, or null when Google sent none. Nothing is retried. |
| `wpcmcp_ga4_bad_response` | 502 | Google answered without JSON. |
| `wpcmcp_ga4_auth_missing` | 503 | The google-auth module is not loaded. |
| `wpcmcp_google_*` | as in google-auth | Any other Google answer or transport error, passed on by google-auth with its redaction. |

The module does not echo an invalid property ID. The errors it builds do not contain the access token, the private key or the key path. The 403 test checks the serialized error for these. Google's own messages pass through google-auth's redaction.

## Differences from the official documentation

Read: the `runReport`, `runRealtimeReport` and basics pages, the Data API quota and error pages, and the `DateRange` and response metadata reference pages.

- **Dimensions:** the basics page says dimensions are optional for `runReport` requests, and in another place says a report needs at least one dimension. The module follows the first statement: it sends no `dimensions` key when none are asked for. If GA4 refuses a request without dimensions, its 400 is passed on. Not tested against the live API.
- **Dimension count:** up to nine dimensions per request, as the basics page says. Matches.
- **Metrics:** the 10-metric limit comes from the task. The pages read do not state a metric count limit.
- **Rows:** the task caps rows at 1000. GA4's default is 10,000 rows, and the maximum is 250,000 rows per request. The module's default of 100 is its own choice.
- **Relative dates:** the `DateRange` page gives `NdaysAgo` without stating a maximum for N. The module accepts one to five digits.
- **Realtime metadata:** the realtime response has no `metadata` object, so realtime cannot report thresholding, sampling or (other) rows. The task asks for those flags; they are returned only by `ga4-run-report`.
- **Quota and retries:** the quotas and errors pages recommend exponential backoff with jitter and retry limits. The module does not retry. It passes the 429 on, as the task asks, and the caller decides when to try again.
- **Limit type:** the API's `limit` is an int64, which JSON carries as a string. The module sends it as a string. Paging with `offset` is not offered.

## Tests

`tests/acceptance/G03-ga4-test.php` runs against the in-memory WordPress stubs, plus the HTTP and transient stubs defined in the test file. It covers the property ID, the limits and names, relative dates, the data-quality flags, the quota, the 403 and 429 answers, realtime, and the capability. It has not been run against a live WordPress site or against the live GA4 Data API.
