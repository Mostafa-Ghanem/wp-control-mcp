# Grenada WP Control — Phase 1 Minimal MCP

This branch is the clean Phase 1 implementation from the project handoff. It intentionally exposes **four read-only abilities only** on a custom server built with the official `WordPress/mcp-adapter`.

## Requirements

- WordPress 6.9+
- PHP 7.4+
- Official `WordPress/mcp-adapter` 0.6.1+
- HTTPS
- A dedicated WordPress service user with `edit_pages`
- A WordPress Application Password for that user

## MCP endpoint

```text
https://YOUR-SITE/wp-json/wp-control-mcp/mcp
```

The HTTP transport uses the MCP session lifecycle: `initialize` → capture `Mcp-Session-Id` → `notifications/initialized` → `tools/list` / `tools/call`.

## Phase 1 abilities

WordPress ability names:

```text
grenada-wp-control/wordpress-get-site-info
grenada-wp-control/wordpress-list-pages
grenada-wp-control/wordpress-get-page
grenada-wp-control/wordpress-get-site-health
```

The MCP Adapter sanitizes `/` to `-`, so the corresponding MCP tool names are:

```text
grenada-wp-control-wordpress-get-site-info
grenada-wp-control-wordpress-list-pages
grenada-wp-control-wordpress-get-page
grenada-wp-control-wordpress-get-site-health
```

## Security

Phase 1 has no write tools, arbitrary PHP execution, shell execution, raw SQL, unrestricted filesystem access, custom bearer-token store, or custom REST control API.

Authentication is delegated to WordPress. For remote HTTPS testing and Composio, use a dedicated service user's **Application Password**, not the user's normal WordPress password.

## Verification

Static verification:

```bash
bash tests/verify.sh
```

End-to-end MCP smoke test after deployment:

```bash
SITE_URL=https://example.com \
WP_USER=service-user \
WP_APP_PASSWORD='xxxx xxxx xxxx xxxx xxxx xxxx' \
bash tests/mcp-smoke.sh
```

The smoke test verifies a real `initialize`, session establishment, `tools/list`, and a real `tools/call`.
