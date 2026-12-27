# cache-purge

Audited page-cache purge maintenance abilities for LiteSpeed Cache and WP Rocket. A purge has no state to restore, so it is audited with operation `maintenance` (`checkpoint_id: 0`) rather than wrapped in `WPCMCP_Guard::run_write()`.

- Module: `wp-control-mcp/modules/cache-purge/`, class `WPCMCP_Cache_Purge`
- Capabilities: `edit_pages` for `cache-purge`, `manage_options` for `cache-purge-all` (the `grenada_mcp_service` role does not hold `manage_options` and cannot call `cache-purge-all`)
- Cache plugin detection: delegates to `WPCMCP_Site_Context::cache_plugins()` when loaded, falling back to `defined( 'LSCWP_V' )` and `defined( 'WP_ROCKET_VERSION' )`
- Guardrails: registers both abilities on `wpcmcp_guardrail_targets` with empty `posts`, `types`, and `areas` so content-protection rules do not block cache purges

## Abilities

| Ability | Mode | Capability | Input | Output |
|---|---|---|---|---|
| `grenada-wp-control/cache-purge` | `write` | `edit_pages` | `post_ids` (int[]), `urls` (string[]) — 1 to 20 total; `confirm` (bool), `dry_run` (bool) | `dry_run`, `providers` (`litespeed`, `wp_rocket`), `post_ids`, `urls`, `warnings`, `audit_request_id`, `checkpoint_id` |
| `grenada-wp-control/cache-purge-all` | `write` | `manage_options` | `confirm` (bool), `dry_run` (bool) | `dry_run`, `providers` (`litespeed`, `wp_rocket`), `urls`, `warnings`, `audit_request_id`, `checkpoint_id` |

## Validation and safety

- **Confirmation:** both abilities refuse requests without `confirm: true` (`wpcmcp_confirmation_required`, HTTP 400), unless `dry_run: true` is set.
- **Target limit:** `cache-purge` requires between 1 and 20 combined targets (`post_ids` + `urls`). All targets are validated before any purge runs; if any post is missing or not editable (`edit_post`), the entire request is refused before any provider is called.
- **URL allowlist:** URLs must use `http` or `https`, have no user info, no explicit port, no wildcard (`*`), and no fragment (`#`). Their host (parsed via `wp_parse_url()`) must match this site's host (`home_url` / `site_url`) or an active WPML language host. Each URL must either be an allowed home URL or resolve via `url_to_postid()` to a post the current user can edit.
- **WPML translations:** for each requested post ID, when WPML is active (`ICL_SITEPRESS_VERSION`), the URL of every translation in the same translation group that the current user can edit is resolved via `wpml_permalink` and added to the purge URLs.
- **Rate limit:** `cache-purge-all` is limited to once every 5 minutes per site via the transient `wpcmcp_purge_all_lock`. Subsequent calls within the window fail with `wpcmcp_rate_limited` (HTTP 429) and `retry_after` seconds.

## Providers and status values

- **LiteSpeed Cache:** triggers `do_action( 'litespeed_purge_post', $id )`, `do_action( 'litespeed_purge_url', $url )`, and `do_action( 'litespeed_purge_all' )`. Note that `litespeed_purge_all` also clears generated CSS/JS, the object cache, and OPcache. Because LiteSpeed emits purge directives in response headers, provider status is reported as `requested` (never `purged`), `not_active`, `failed`, or `would_request` (on `dry_run`).
- **WP Rocket:** calls `rocket_clean_post( $id )`, `rocket_clean_files( $urls )`, and `rocket_clean_domain()` behind `function_exists()` checks. Note that WP Rocket's `rocket_clean_files()` purges each URL path recursively.
- **Fault isolation:** each provider runs in its own `try/catch ( Throwable )` block; if one provider throws, it is reported as `failed` without leaking internal exception details, the other provider still runs, and the outcome is audited.
- **Two page caches:** when both LiteSpeed Cache and WP Rocket are active, `warnings` includes `"two_page_caches"`.
- **Scope:** no outbound HTTP requests, no direct cache-file deletion, no CDN purge, and no automatic purge inside other abilities.

## Tests

- Stub acceptance tests: `tests/acceptance/CP1-cache-purge-test.php`
- Staging check: `tests/staging/phase9/CP1.sh`
