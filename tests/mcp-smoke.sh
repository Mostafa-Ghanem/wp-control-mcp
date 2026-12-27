#!/usr/bin/env bash
set -euo pipefail
: "${SITE_URL:?Set SITE_URL, e.g. https://example.com}"
: "${WP_USER:?Set WP_USER to the dedicated WordPress service user}"
: "${WP_APP_PASSWORD:?Set WP_APP_PASSWORD to that user's Application Password}"
ENDPOINT="${SITE_URL%/}/wp-json/wp-control-mcp/mcp"
TMP_HEADERS="$(mktemp)"
trap 'rm -f "$TMP_HEADERS"' EXIT
INITIALIZE='{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"grenada-phase1-smoke","version":"1.0.0"}}}'
INIT_BODY="$(curl -fsS -D "$TMP_HEADERS" --user "$WP_USER:$WP_APP_PASSWORD" -H 'Content-Type: application/json' -H 'Accept: application/json, text/event-stream' -X POST "$ENDPOINT" --data-binary "$INITIALIZE")"
SESSION_ID="$(awk 'BEGIN{IGNORECASE=1} /^Mcp-Session-Id:/ {gsub("\r","",$2); print $2}' "$TMP_HEADERS" | tail -1)"
if [[ -z "$SESSION_ID" ]]; then echo "FAIL: initialize did not return Mcp-Session-Id" >&2; echo "$INIT_BODY" >&2; exit 1; fi
curl -fsS --user "$WP_USER:$WP_APP_PASSWORD" -H 'Content-Type: application/json' -H "Mcp-Session-Id: $SESSION_ID" -X POST "$ENDPOINT" --data-binary '{"jsonrpc":"2.0","method":"notifications/initialized"}' >/dev/null
TOOLS_BODY="$(curl -fsS --user "$WP_USER:$WP_APP_PASSWORD" -H 'Content-Type: application/json' -H "Mcp-Session-Id: $SESSION_ID" -X POST "$ENDPOINT" --data-binary '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}')"
for tool in grenada-wp-control-wordpress-get-site-info grenada-wp-control-wordpress-list-pages grenada-wp-control-wordpress-get-page grenada-wp-control-wordpress-get-site-health; do printf '%s' "$TOOLS_BODY" | grep -q "$tool" || { echo "FAIL: tools/list missing $tool" >&2; echo "$TOOLS_BODY" >&2; exit 1; }; done
CALL_BODY="$(curl -fsS --user "$WP_USER:$WP_APP_PASSWORD" -H 'Content-Type: application/json' -H "Mcp-Session-Id: $SESSION_ID" -X POST "$ENDPOINT" --data-binary '{"jsonrpc":"2.0","id":3,"method":"tools/call","params":{"name":"grenada-wp-control-wordpress-get-site-info","arguments":{}}}')"
printf '%s' "$CALL_BODY" | grep -q '"result"' || { echo "FAIL: tools/call did not return a result" >&2; echo "$CALL_BODY" >&2; exit 1; }
curl -fsS --user "$WP_USER:$WP_APP_PASSWORD" -H "Mcp-Session-Id: $SESSION_ID" -X DELETE "$ENDPOINT" >/dev/null || true
echo "PASS: initialize + session + tools/list + tools/call"
echo "$CALL_BODY"
