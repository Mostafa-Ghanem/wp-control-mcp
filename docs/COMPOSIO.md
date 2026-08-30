# Composio connection

1. Install WordPress MCP Adapter 0.6.1+ and WP Control MCP.
2. In **Tools → WP Control MCP**, generate/rotate a token for a dedicated service user.
3. Use Custom MCP URL: `https://YOUR-SITE/wp-json/wp-control-mcp/mcp`.
4. Configure Bearer auth or header `X-WP-Control-Key`.
5. Sync tools.
6. Call `wp-control-health-check` first.
7. Test `wp-control-list-content` and `wp-control-get-content`.
8. For writes, pass `expected_modified_gmt` or Elementor `expected_checksum` whenever available.
