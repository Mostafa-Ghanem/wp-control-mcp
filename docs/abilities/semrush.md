# semrush

Semrush API v3 reports: domain overview, organic keywords, and the API units balance.

- Module: `wp-control-mcp/modules/semrush/`, class `WPCMCP_Semrush`
- Capability: `wpcmcp_view_insights`
- Not covered: position tracking projects, backlink data, the Semrush v4 API.

## Abilities

| Ability | Mode | Input | Output |
|---|---|---|---|
| `grenada-wp-control/semrush-domain-overview` | `read` | `domain` (required), `limit` (1 to 100, default 10), `dry_run` | `rows`, one per database: `database`, `domain`, `rank`, `organic_keywords`, `organic_traffic`, `organic_cost`, `adwords_keywords`, `adwords_traffic`, `adwords_cost`, `pla_keywords`, `pla_uniques`. Plus the common fields. |
| `grenada-wp-control/semrush-organic-keywords` | `read` | `domain` (required), `database` (two letters, default `us`), `limit` (1 to 100, default 10), `dry_run` | `rows`: `keyword`, `position`, `previous_position`, `position_difference`, `search_volume`, `cpc`, `url`, `traffic_percent`, `traffic_cost_percent`, `competition`, `number_of_results`. Plus `database` and the common fields. |
| `grenada-wp-control/semrush-units` | `read` | `{}` | `balance`, `daily_units_used`, `daily_units_limit`, `daily_units_remaining`, `day` |

Common fields: `domain`, `limit`, `dry_run`, `cached`, `allowed`, `estimated_units`, `units_used`, `daily_units_used`, `daily_units_limit`, `rows`.

Numbers in `rows` are numbers, and a value Semrush left empty is `null`. The key is not an input of any ability, so a `key` field is refused.

## Cost control

- Semrush charges 10 API units per row returned. A request with no data (`ERROR 50 :: NOTHING FOUND`) costs nothing.
- `limit` caps the rows. Before a live call, the module reserves `10 × limit` units against the daily limit. If the reservation does not fit, the call is refused and no request is sent. After a readable answer, only the units for the rows returned stay counted. An `ERROR` answer, an HTTP status other than 200, or a request that never left the site gives the whole reservation back. A timeout or an unreadable answer keeps it, because Semrush may have charged for it.
- `dry_run: true` sends nothing and does not need the key. It returns `estimated_units` (`10 × limit`, or `0` for a cached answer), `allowed` (whether a live call would be accepted now), and today's usage.
- Answers are cached for 24 hours per report, domain, database and limit. A cache hit costs no units and is served even when the daily limit is reached.
- The daily count is for the UTC day and is stored in the option `wpcmcp_semrush_usage`.
- `semrush-units` reads the balance from Semrush. This costs no API units.

## Configuration

Define these in `wp-config.php`:

```php
define( 'WPCMCP_SEMRUSH_KEY', 'your-semrush-api-key' );
define( 'WPCMCP_SEMRUSH_DAILY_UNITS', 1000 ); // optional, default 1000
```

- Without `WPCMCP_SEMRUSH_KEY`, every live call returns `wpcmcp_semrush_not_configured`. Dry runs still work.
- A `WPCMCP_SEMRUSH_DAILY_UNITS` that is not a number, or is negative, allows no live calls.
- The key is sent only in the query string of an HTTPS request, with redirects off (`redirection => 0`).
- No error, cache entry or output holds the key or the URL. The text of a failed HTTP request is not passed on, because it can contain the URL. Only the HTTP status and Semrush's error number are returned.
- WordPress passes the full URL, with the key, to its own `http_api_debug` hook. A plugin that records outgoing requests (such as Query Monitor or an HTTP logger) can therefore see or store the key. This module cannot prevent that, so do not log HTTP requests on a site that uses it.
- Spaces and line breaks around the key are removed.

## Error codes

| Code | Status | When |
|---|---|---|
| `wpcmcp_semrush_not_configured` | 503 | `WPCMCP_SEMRUSH_KEY` is not defined or is empty. |
| `wpcmcp_semrush_domain_invalid` | 400 | The domain has a scheme, path, port or space, or is not a bare host name. A domain longer than 253 characters is refused by the schema. |
| `wpcmcp_semrush_database_invalid` | 400 | The database code is not two letters. |
| `wpcmcp_semrush_daily_limit` | 429 | The call would take today's usage past the daily limit. Nothing was sent. |
| `wpcmcp_semrush_units_exhausted` | 402 | Semrush answered `ERROR 132`: not enough API units. |
| `wpcmcp_semrush_error` | 502 | Semrush answered `ERROR n` for any n other than 50 and 132. `data.semrush_code` holds n. |
| `wpcmcp_semrush_http_error` | 502 | The HTTP status is not 200. `data.http_status` holds it. |
| `wpcmcp_semrush_unreachable` | 502 | The request failed before any answer came back. `data.not_sent` is `true` when it never left the site and cost nothing. |
| `wpcmcp_semrush_bad_answer` | 502 | The answer is empty, has the wrong number of fields, or (for units) is not a number. |

Values outside the input schema (for example `limit` 101, or a `key` field) are refused with `ability_invalid_input` before the module runs.

## Notes on the Semrush documentation

These differ from the task or the documentation, and were checked against Semrush's pages:

- The v3 Overview Reports and Domain Reports pages say their v3 endpoints are deprecated, and recommend the v4 Domain Analytics API for new integrations. This module uses v3, as the task asks.
- Semrush documents the balance check as `http://www.semrush.com/users/countapiunits.html`. This module uses `https://`, so the key is never sent in clear text.
- The domain overview uses the all-databases report (`domain_ranks`), so `limit` counts databases. The one-database report (`domain_rank`) is not used, because its columns were not verified.

## Not covered

- Backlink summary. The task's goal mentions it, but its list of abilities does not include one, so none was added.
- Position tracking projects, as the task excludes them.
- The daily check is best-effort under concurrency: two calls that start at the same moment can both pass it before either saves its reservation.
