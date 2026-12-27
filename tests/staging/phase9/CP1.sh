#!/usr/bin/env bash
set -euo pipefail

: "${SITE_URL:?Set SITE_URL to the staging WordPress URL}"
: "${WP_USER:?Set WP_USER to a WordPress user allowed to edit and publish pages}"
: "${WP_APP_PASSWORD:?Set WP_APP_PASSWORD to the WordPress Application Password}"
PYTHON="${PYTHON:-python3}"

if ! "$PYTHON" - "$SITE_URL" "${STAGING_HOSTS:-}" <<'PY'
import re
import sys
from urllib.parse import urlsplit

try:
    parsed = urlsplit(sys.argv[1])
    host = (parsed.hostname or "").lower().rstrip(".")
    if parsed.scheme not in ("http", "https") or not host or parsed.username or parsed.password or parsed.query or parsed.fragment:
        raise ValueError("invalid site URL")

    allowed = {"localhost", "127.0.0.1"}
    for item in re.split(r"[\s,]+", sys.argv[2].strip()):
        candidate = item.lower().rstrip(".")
        if candidate and re.fullmatch(r"[a-z0-9.-]+", candidate) and ".." not in candidate and not candidate.startswith(".") and not candidate.endswith("."):
            allowed.add(candidate)
    if host not in allowed:
        raise ValueError("host is not allowlisted")
except Exception:
    sys.exit(1)
PY
then
	echo "FAIL: SITE_URL host is not localhost, 127.0.0.1, or an exact hostname in STAGING_HOSTS." >&2
	exit 2
fi

CURL_BIN="${CURL_BIN:-curl}"
AUTH="$WP_USER:$WP_APP_PASSWORD"
BASE_URL="${SITE_URL%/}"
MCP_URL="$BASE_URL/wp-json/wp-control-mcp/mcp"
META_URL="$BASE_URL/wp-json/wp-control-mcp/meta"
TMP_DIR="$(mktemp -d)"
MCP_SESSION=""
META_SESSION=""
PAGE_ID=""
PAGE_URL=""

fail() {
	echo "FAIL: $*" >&2
	exit 1
}

http_post() {
	local endpoint="$1" session="$2" payload="$3" body="$4" headers="$5" label="$6" status
	local -a args=("$CURL_BIN" --silent --show-error --output "$body" --write-out '%{http_code}' --header 'Content-Type: application/json' --header 'Accept: application/json, text/event-stream' --request POST --user "$AUTH")
	if [[ -n "$session" ]]; then args+=(--header "Mcp-Session-Id: $session"); fi
	if [[ -n "$headers" ]]; then args+=(--dump-header "$headers"); fi
	args+=(--data-binary "$payload" "$endpoint")
	if ! status="$("${args[@]}")"; then
		printf 'FAIL: request to %s failed before an HTTP response.\n' "$label" >&2
		return 1
	fi
	printf '%s' "$status"
}

close_session() {
	local endpoint="$1" session="$2"
	if [[ -n "$session" ]]; then
		"$CURL_BIN" --silent --output /dev/null --user "$AUTH" --header "Mcp-Session-Id: $session" --request DELETE "$endpoint" >/dev/null 2>&1 || true
	fi
}

cleanup() {
	local exit_status=$?
	trap - EXIT INT TERM
	if [[ -n "$PAGE_ID" ]]; then
		"$CURL_BIN" --silent --output /dev/null --user "$AUTH" --request DELETE "$BASE_URL/wp-json/wp/v2/pages/$PAGE_ID?force=true" || true
		echo "INFO: cleaned up temporary page $PAGE_ID"
	fi
	close_session "$META_URL" "$META_SESSION"
	close_session "$MCP_URL" "$MCP_SESSION"
	rm -rf -- "$TMP_DIR"
	exit "$exit_status"
}

trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

initialize_session() {
	local endpoint="$1" label="$2" body="$3" headers="$4" payload status session
	payload='{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"wpcmcp-cp1-staging","version":"1.0.0"}}}'
	status="$(http_post "$endpoint" "" "$payload" "$body" "$headers" "$label initialize")" || return 1
	[[ "$status" == 2?? ]] || fail "$label initialize returned HTTP $status."
	session="$(awk 'BEGIN { IGNORECASE = 1 } /^Mcp-Session-Id:/ { gsub("\r", "", $2); value = $2 } END { print value }' "$headers")"
	[[ -n "$session" ]] || fail "$label initialize did not return Mcp-Session-Id."
	status="$(http_post "$endpoint" "$session" '{"jsonrpc":"2.0","method":"notifications/initialized"}' "$TMP_DIR/$label-initialized.body" "" "$label initialized")" || return 1
	[[ "$status" == 202 || "$status" == 200 ]] || fail "$label initialized returned HTTP $status."
	printf '%s' "$session"
}

call_tool() {
	local endpoint="$1" session="$2" req_id="$3" tool="$4" args="$5" body="$6" label="$7" payload status
	payload="$(printf '{"jsonrpc":"2.0","id":%s,"method":"tools/call","params":{"name":"%s","arguments":%s}}' "$req_id" "$tool" "$args")"
	status="$(http_post "$endpoint" "$session" "$payload" "$body" "" "$label")" || return 1
	[[ "$status" == 2?? ]] || fail "$label returned HTTP $status."
}

print_cache_headers() {
	local header_file="$1" label="$2"
	echo "--- Cache headers ($label) ---"
	grep -iE '^(HTTP/|x-litespeed-cache|x-litespeed-tag|x-litespeed-purge|x-rocket|cache-control|age|x-cache|cf-cache-status|vary):' "$header_file" || true
}

MCP_SESSION="$(initialize_session "$MCP_URL" mcp "$TMP_DIR/mcp-init.body" "$TMP_DIR/mcp-init.headers")" || exit 1
META_SESSION="$(initialize_session "$META_URL" meta "$TMP_DIR/meta-init.body" "$TMP_DIR/meta-init.headers")" || exit 1

STAMP="$(date -u +%Y%m%dT%H%M%SZ)-$$"
MARKER_BEFORE="CP1-BEFORE-$STAMP"
MARKER_AFTER="CP1-AFTER-$STAMP"

# 1. Create and publish a temporary test page.
CREATE_BODY="$TMP_DIR/create.json"
status="$("$CURL_BIN" --silent --show-error --output "$CREATE_BODY" --write-out '%{http_code}' --user "$AUTH" --header 'Content-Type: application/json' --request POST --data-binary "{\"title\":\"CP1 Cache Purge Test $STAMP\",\"content\":\"<p>$MARKER_BEFORE</p>\",\"status\":\"publish\"}" "$BASE_URL/wp-json/wp/v2/pages")"
[[ "$status" == 201 ]] || fail "creating temporary published page returned HTTP $status."

read -r PAGE_ID PAGE_URL < <("$PYTHON" - "$CREATE_BODY" <<'PY'
import json, sys
data = json.load(open(sys.argv[1], encoding="utf-8"))
print(data["id"], data["link"])
PY
)
[[ -n "$PAGE_ID" && -n "$PAGE_URL" ]] || fail "could not read created page id or link."
echo "PASS: created published test page $PAGE_ID ($PAGE_URL)"

# 2. Request page anonymously before edit to warm the cache and record headers.
"$CURL_BIN" --silent --show-error --dump-header "$TMP_DIR/before.headers" --output "$TMP_DIR/before.html" "$PAGE_URL"
print_cache_headers "$TMP_DIR/before.headers" "before edit"
grep -q "$MARKER_BEFORE" "$TMP_DIR/before.html" || fail "initial anonymous request did not contain $MARKER_BEFORE"
echo "PASS: initial anonymous request returned original marker"

# 3. Edit the published page with new content.
"$CURL_BIN" --silent --show-error --output "$TMP_DIR/edit.json" --write-out '%{http_code}' --user "$AUTH" --header 'Content-Type: application/json' --request POST --data-binary "{\"content\":\"<p>$MARKER_AFTER</p>\"}" "$BASE_URL/wp-json/wp/v2/pages/$PAGE_ID" >/dev/null
echo "PASS: updated published page with $MARKER_AFTER"

# 4. Request anonymously before purge to observe cached response headers.
"$CURL_BIN" --silent --show-error --dump-header "$TMP_DIR/pre-purge.headers" --output "$TMP_DIR/pre-purge.html" "$PAGE_URL"
print_cache_headers "$TMP_DIR/pre-purge.headers" "after edit, before purge"

# 5. Purge via /meta tools-execute -> grenada-wp-control/cache-purge.
PURGE_ARGS="$(printf '{"calls":[{"name":"grenada-wp-control/cache-purge","arguments":{"post_ids":[%s],"confirm":true}}]}' "$PAGE_ID")"
call_tool "$META_URL" "$META_SESSION" 2 grenada-wp-control-tools-execute "$PURGE_ARGS" "$TMP_DIR/purge.body" '/meta cache-purge'
"$PYTHON" - "$TMP_DIR/purge.body" <<'PY'
import json, sys
raw = open(sys.argv[1], encoding="utf-8").read().strip()
try:
    doc = json.loads(raw)
except json.JSONDecodeError:
    lines = [l[5:].strip() for l in raw.splitlines() if l.startswith("data:")]
    doc = json.loads(lines[-1])
res = doc.get("result", {})
if res.get("isError"):
    sys.exit("FAIL: cache-purge tool returned error")
print("PASS: cache-purge executed:", res.get("structuredContent") or res.get("content"))
PY

# 6. Request page anonymously after purge and verify the new text appears.
"$CURL_BIN" --silent --show-error --dump-header "$TMP_DIR/after.headers" --output "$TMP_DIR/after.html" "$PAGE_URL"
print_cache_headers "$TMP_DIR/after.headers" "after purge"
grep -q "$MARKER_AFTER" "$TMP_DIR/after.html" || fail "anonymous request after purge did not contain $MARKER_AFTER"
echo "PASS: anonymous request after purge returned updated marker"
