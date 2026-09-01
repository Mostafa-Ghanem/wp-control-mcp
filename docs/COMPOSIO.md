# Composio connection — Phase 1

## Prerequisites

1. Install and activate official `WordPress/mcp-adapter` 0.6.1+.
2. Install and activate this Phase 1 plugin.
3. Create a dedicated WordPress service user with `edit_pages`.
4. Create a WordPress **Application Password** for that service user.
5. Confirm the endpoint answers MCP `initialize` before adding any Cloudflare compatibility proxy.

## Direct endpoint

```text
https://YOUR-SITE/wp-json/wp-control-mcp/mcp
```

Use WordPress Application Password Basic Authentication over HTTPS. Do **not** use the user's normal WordPress password.

## Required MCP HTTP flow

1. POST `initialize` without `Mcp-Session-Id`.
2. Capture the `Mcp-Session-Id` response header.
3. POST `notifications/initialized` with that header.
4. POST `tools/list` with that header.
5. POST `tools/call` with that header.
6. DELETE the session when finished.

`tests/mcp-smoke.sh` implements this flow.

## Expected Phase 1 tools

```text
grenada-wp-control-wordpress-get-site-info
grenada-wp-control-wordpress-list-pages
grenada-wp-control-wordpress-get-page
grenada-wp-control-wordpress-get-site-health
```

Only after direct endpoint validation should this server be added to **Composio → Add Custom MCP**. Add a Cloudflare compatibility layer only if Composio fails for a confirmed protocol/auth discovery incompatibility.
