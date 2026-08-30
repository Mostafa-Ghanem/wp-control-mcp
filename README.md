# WP Control MCP

Production-oriented WordPress control layer built on WordPress 6.9+ Abilities API and the official WordPress MCP Adapter.

## Phase 1
- Bearer/API-key authentication scoped only to WP Control routes.
- Content list/read/update with optimistic concurrency.
- Elementor tree read and targeted settings update with SHA-256 checksum protection.
- Automatic pre-write snapshots and rollback.
- Audit log with request IDs and payload hashes.
- Health/readiness endpoint and admin token rotation/revocation.

## Requirements
- WordPress 6.9+
- PHP 7.4+
- Official WordPress MCP Adapter 0.6.1+

## Install
1. Install and activate the official MCP Adapter.
2. Upload the `wp-control-mcp.zip` release asset and activate it.
3. Open **Tools → WP Control MCP** and generate a token for a dedicated service user.
4. Connect Composio Custom MCP to `https://YOUR-SITE/wp-json/wp-control-mcp/mcp`.
5. Authenticate with `Authorization: Bearer <token>` or `X-WP-Control-Key: <token>`.
6. Run `wp-control-health-check`, then test read tools before writes.

No arbitrary PHP eval, shell execution, raw SQL, or unrestricted filesystem writes are exposed in Phase 1.
