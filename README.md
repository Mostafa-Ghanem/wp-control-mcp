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
