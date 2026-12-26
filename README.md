# Grenada WP Control MCP

Production-oriented WordPress MCP plugin built on the official WordPress MCP Adapter and Abilities API.

## Phase 4 — Elementor Read

Endpoint: `/wp-json/wp-control-mcp/mcp`

The server preserves the seven Phase 3 WordPress abilities and adds three read-only Elementor abilities:

- `grenada-wp-control/wordpress-get-site-info`
- `grenada-wp-control/wordpress-list-pages`
- `grenada-wp-control/wordpress-get-page`
- `grenada-wp-control/wordpress-get-site-health`
- `grenada-wp-control/wordpress-create-page`
- `grenada-wp-control/wordpress-update-page`
- `grenada-wp-control/wordpress-publish-page`

Safe-write rules:

- Create is draft-only.
- Update cannot change publication status. Updating a page that is already published additionally requires `confirm_live=true` and a fresh `expected_modified_gmt`.
- Publish is a separate tool and requires `confirm=true`, `publish_pages`, and a fresh `expected_modified_gmt`.
- Optimistic concurrency protection rejects stale writes with HTTP 409-style `WP_Error` metadata.
- Every successful or failed page write emits a private audit entry containing actor, ability, target, timestamp, status, request ID, and before/after hashes. Secrets and raw page content are not written into audit logs.
- No arbitrary PHP/shell/filesystem/SQL execution tools are exposed.

Authentication is delegated to WordPress (Application Passwords work over HTTPS). The MCP transport also requires an authenticated user with `edit_pages`; publish additionally requires `publish_pages`.


### Elementor read-only abilities

- `grenada-wp-control/elementor-get-page-structure`
- `grenada-wp-control/elementor-get-widget-tree`
- `grenada-wp-control/elementor-get-site-settings`

Elementor data is normalized and recursively redacted for secret-like setting keys. This phase does not write `_elementor_data`.

## Phase 5 — Managed plugins and child themes (26 tools)

Lifecycle: `plugin-list`, `plugin-get-info`, `plugin-create-managed`, `plugin-run-tests`, `plugin-activate`, `plugin-deactivate`, `theme-list`, `theme-get-active`.

Managed code: `plugin-update-managed-file`, `theme-create-child-theme`, `theme-get-managed-file`, `theme-update-managed-file`, `theme-check-template-errors`.

Rules: only `grenada-managed-*` plugins/themes; only the plugin main PHP file and theme `style.css`/`theme.json`; plugin must be inactive before its source changes; every write requires `expected_sha256`, `confirm=true`, passes a preflight (PHP tokenizer / JSON), checkpoints the old source, writes atomically, re-reads and verifies the hash, rolls back on failure, and audits hashes only. Nothing auto-activates and no arbitrary PHP/shell/SQL/path writer exists. All extension tools require the custom `wpcmcp_manage_extensions` capability.

## Phase 7 — SEO meta

`seo-get-meta` and `seo-update-meta` read and write a page's SEO title, meta description and canonical URL in Rank Math or Yoast SEO (exactly one must be active). Updates require `confirm=true`, plus `expected_modified_gmt` and `expected_seo_hash` from `seo-get-meta`; an empty string removes the override. The service user needs `rank_math_onpage_general` (title, description) and `rank_math_onpage_advanced` (canonical) on Rank Math, or `wpseo_edit_advanced_metadata` for the Yoast canonical while Yoast restricts advanced settings.

## Phase 7 — Media alt text and page lifecycle

- `grenada-wp-control/media-list-missing-alt` lists image attachments whose alt text is missing or empty, with bounded pagination.
- `grenada-wp-control/media-update-alt` updates one image attachment. It requires `confirm=true`, a fresh `expected_modified_gmt`, image edit permission, a content checkpoint, write verification, and an audit entry.
- `grenada-wp-control/wordpress-trash-page` and `grenada-wp-control/wordpress-restore-page` require `confirm=true`, a fresh `expected_modified_gmt`, page delete permission, a checkpoint, verification, and an audit entry. Both refuse when `EMPTY_TRASH_DAYS` is zero or unavailable.
- WordPress documents `alt_text` on media records and supports normal collection pagination, but it does not define a missing-alt query parameter. The list ability filters attachment metadata itself using the WordPress API. [Media REST API](https://developer.wordpress.org/rest-api/reference/media/)
- WordPress documents that `wp_trash_post()` permanently deletes a page when Trash is disabled. For pages, `wp_untrash_post()` restores to draft by default since WordPress 5.6, unless a site filter changes that status. [wp_trash_post()](https://developer.wordpress.org/reference/functions/wp_trash_post/) · [wp_untrash_post()](https://developer.wordpress.org/reference/functions/wp_untrash_post/)

## Phase 7 — Redirects (Redirection plugin)

- `grenada-wp-control/redirect-list` — read-only paged listing via Redirection's internal REST API (`/redirection/v1/redirect`), returning `items`, `total`, `page`, `per_page`, and a SHA-256 `state_hash`.
- `grenada-wp-control/redirect-create` — creates a redirect rule with `confirm=true` (or `dry_run=true`) and a fresh `expected_state_hash` from `redirect-list` or `dry_run`, duplicate and loop prevention (including regex rules, query flags and encoded URLs; a loop that cannot be ruled out is refused, so anchor regex sources with `^` and `$`; broad patterns such as `^/(.*)\.html$` may be refused when other regex rules exist), private checkpoint (`wpcmcp_redir_cp`), post-create verification with removal of the new rule on mismatch, and an audit log entry. Sites with more than 5,000 redirects are refused.

Requires `manage_options` and an active Redirection plugin. Redirection's REST API is documented as unstable and redirect items do not expose `modified_gmt`, so `state_hash` / `expected_state_hash` is used instead.

## Phase 7 — Restrict user enumeration

`grenada-wp-control/security-restrict-user-enumeration` (requires `wpcmcp_manage_security`). Off until enabled.

1. Call with `dry_run=true` to read the current state and `modified_gmt`.
2. Call with `confirm=true` and `expected_modified_gmt` to enable. Pass `enabled=false` as well to undo.

While enabled, anonymous requests to `/wp/v2/users` and everything below it return 401, and anonymous requests for the core users sitemap return 404. Logged-in requests to both are untouched, so the block editor keeps working. Anonymous `_embed` requests no longer include post author details. Each change is checkpointed, verified, rolled back on failure, and audited.

Not covered: author archives (`/?author=N`), oEmbed author names, and the author sitemaps of Yoast or Rank Math. Protection stops if this plugin is deactivated.

### Phase 7 tests

`bash tests/verify.sh` runs the static checks and every Phase 7 test. `PHP=/path/to/php` and `PYTHON=/path/to/python` override the interpreters.
