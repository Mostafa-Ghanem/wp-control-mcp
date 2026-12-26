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

## Phase 7 — Redirects (Redirection plugin)

- `grenada-wp-control/redirect-list` — read-only paged listing via Redirection's internal REST API (`/redirection/v1/redirect`), returning `items`, `total`, `page`, `per_page`, and a SHA-256 `state_hash`.
- `grenada-wp-control/redirect-create` — creates a redirect rule with `confirm=true` (or `dry_run=true`), optional `expected_state_hash` concurrency guard, duplicate and loop/cycle prevention, private checkpoint (`wpcmcp_redir_cp`), post-create verification, and audit log entry.

Requires `manage_options` and an active Redirection plugin. Redirection's REST API is documented as unstable and redirect items do not expose `modified_gmt`, so `state_hash` / `expected_state_hash` is used instead.
