#!/usr/bin/env bash
set -euo pipefail
: "${SITE_URL:?Set SITE_URL}"
: "${WP_USER:?Set WP_USER}"
: "${WP_APP_PASSWORD:?Set WP_APP_PASSWORD}"
MCP_URL="${SITE_URL%/}/wp-json/wp-control-mcp/mcp"
AUTH="$WP_USER:$WP_APP_PASSWORD"
TMP="$(mktemp -d)"; trap 'rm -rf "$TMP"' EXIT
curl -sS -D "$TMP/h" -o "$TMP/init" --user "$AUTH" -H 'Content-Type: application/json' -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"phase3-smoke","version":"1.0"}}}' "$MCP_URL"
SESSION="$(awk 'BEGIN{IGNORECASE=1}/^Mcp-Session-Id:/{gsub("\r",""); print $2}' "$TMP/h")"; test -n "$SESSION"
HDR=(-H 'Content-Type: application/json' -H "Mcp-Session-Id: $SESSION")
curl -sS --user "$AUTH" "${HDR[@]}" -d '{"jsonrpc":"2.0","method":"notifications/initialized"}' "$MCP_URL" >/dev/null
curl -sS --user "$AUTH" "${HDR[@]}" -d '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' "$MCP_URL" > "$TMP/tools"
for tool in wordpress-create-page wordpress-update-page wordpress-publish-page; do grep -q "grenada-wp-control-$tool" "$TMP/tools"; done
TITLE="Grenada MCP Phase 3 Smoke $(date +%s)"
printf '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"grenada-wp-control-wordpress-create-page","arguments":{"title":"%s","content":"Automated Phase 3 draft smoke test."}}}' "$TITLE" > "$TMP/create.json"
curl -sS --user "$AUTH" "${HDR[@]}" --data-binary @"$TMP/create.json" "$MCP_URL" > "$TMP/create.out"
grep -q '"draft"' "$TMP/create.out"
echo "Phase 3 MCP draft-create smoke passed. Publish is intentionally not executed by this script."
curl -sS -X DELETE --user "$AUTH" -H "Mcp-Session-Id: $SESSION" "$MCP_URL" >/dev/null || true
