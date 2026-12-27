# Rank Math modules, redirections and 404 log

Module `rank-math-operations`. All tools need Rank Math active (and Yoast SEO inactive), `manage_options` and the Rank Math capability below. No capability is granted automatically, so the MCP service role cannot use them until an administrator grants both.

| Tool | Extra capability | Notes |
| --- | --- | --- |
| `rank-math-modules-list` | none | `slug`, `available`, `active`, `writable` |
| `rank-math-module-set` | per module | `module`, boolean `active` |
| `rank-math-redirections-list` | `rank_math_redirections` | paginated, at most 50 per page |
| `rank-math-redirection-create` / `-update` / `-delete` | `rank_math_redirections` | module `redirections` active |
| `rank-math-404-list` | `rank_math_404_monitor` | module `404-monitor` active |

These are separate from `redirect-list`, `redirect-create` and `redirect-manage`, which use the Redirection plugin.

Writes use the usual flow: `dry_run=true`, then `confirm=true` with `expected_state_hash`. Each write makes a checkpoint, verifies, compensates on failure and audits. `checkpoint-restore` undoes it.

## Modules

`sitemap` (`rank_math_sitemap`), `local-seo` (`rank_math_titles`), `redirections` (`rank_math_redirections`), `rich-snippet` (`rank_math_general`), `404-monitor` (`rank_math_404_monitor`), `image-seo` (`rank_math_general`). Changes run Rank Math's own `Helper::update_modules()` and `rank_math/module_changed`. Activation can create tables. Deactivation and restore never drop tables or data. Other modules are left as they are. Whether the module is effective shows on the next request.

## Rank Math setup not finished

Until a site connects to a Rank Math account or skips that step in wp-admin, Rank Math loads its settings but creates no module manager (`rank_math()->manager` is null) and runs no feature, on any request. The tools then create the native manager for the current request, so modules can be read and changed, and return `setup_pending: true`. Changes are stored, but no sitemap, redirection, 404 log or meta output works on the site until the setup is connected or skipped. The tools never change the setup themselves.

## Redirections

- `source` and `destination` are exact site paths (a same-origin URL is also accepted as destination). No query, fragment or dot segments. At most 180 bytes.
- Codes 301 and 302; status `active` or `inactive`. Delete moves to Rank Math's trash.
- Refused: paths starting with `wp-`, `xmlrpc.php`, `index.php`, `.well-known`, `oauth`, anything containing `mcp`, the front page as source, duplicates, loops, a matching pattern redirection, records with several or pattern sources, more than 1000 redirections.
- Refused while the Redirection plugin is active and has a pattern rule, already redirects the source or the destination, or cannot be read.
- Percent-encoded sources are stored decoded, the form Rank Math compares. A path that Rank Math cannot store exactly (with `<`, `>` or outer spaces) is refused.
- Restore keeps the record ID. It is refused when someone else changed the record since, and fails with `wpcmcp_rank_math_redirect_expired` once Rank Math has emptied the trash. Hit counts and timestamps are ignored. A checkpoint made by `checkpoint-restore` itself (to undo a restore) holds no intent, so restoring it overwrites the current record: check the `dry_run` first.

## 404 log

Read only. Returns `path` (no query or fragment, address-like segments masked), `hits` and `last_seen`. No referrers, user agents or IP data.

## Guardrails

The area `seo` covers these writes and all SEO writes. Redirections also count as area `redirects` and as the content at both ends. A module or settings write is site-wide: any post, front page or post type rule refuses it. Other modules add resources through `apply_filters( 'wpcmcp_guardrail_resource_targets', $targets, $type, $id )`, which returns `array( 'posts', 'types', 'areas', 'site' )` or null (refused under scoped rules).

## Limits

The lock serializes MCP writes only; wp-admin does not take it. Verified against stubs; the Rank Math native calls (redirection model, cache purge, log query, module lifecycle, table presence) still need the staging run.
