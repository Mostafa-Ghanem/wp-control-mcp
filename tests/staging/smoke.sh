#!/usr/bin/env bash
set -euo pipefail

: "${SITE_URL:?Set SITE_URL to the staging WordPress URL}"
: "${WP_USER:?Set WP_USER to a WordPress user allowed to edit pages}"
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

fail() {
	echo "FAIL: $*" >&2
	exit 1
}

http_post() {
	local endpoint="$1" session="$2" payload="$3" body="$4" headers="$5" label="$6" authenticated="${7:-yes}" status
	local -a args=("$CURL_BIN" --silent --show-error --output "$body" --write-out '%{http_code}' --header 'Content-Type: application/json' --header 'Accept: application/json, text/event-stream' --request POST)
	if [[ "$authenticated" == yes ]]; then args+=(--user "$AUTH"); fi
	if [[ -n "$session" ]]; then args+=(--header "Mcp-Session-Id: $session"); fi
	if [[ -n "$headers" ]]; then args+=(--dump-header "$headers"); fi
	args+=(--data-binary "$payload" "$endpoint")
	if ! status="$("${args[@]}")"; then
		printf 'FAIL: request to %s failed before an HTTP response.\n' "$label" >&2
		return 1
	fi
	printf '%s' "$status"
}

http_delete() {
	local endpoint="$1" body="$2" status
	if ! status="$("$CURL_BIN" --silent --show-error --output "$body" --write-out '%{http_code}' --user "$AUTH" --request DELETE "$endpoint")"; then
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

check_deleted_draft() {
	"$PYTHON" -c '
import json
import sys

try:
    with open(sys.argv[1], encoding="utf-8") as response_file:
        response = json.load(response_file)
    valid = response.get("deleted") is True and int(response.get("previous", {}).get("id", 0)) == int(sys.argv[2])
except Exception:
    valid = False
sys.exit(0 if valid else 1)
' "$1" "$2"
}

cleanup() {
	local exit_status=$? delete_status
	trap - EXIT INT TERM
	if [[ -n "$PAGE_ID" ]]; then
		if delete_status="$(http_delete "$BASE_URL/wp-json/wp/v2/pages/$PAGE_ID?force=true" "$TMP_DIR/delete.body")" && [[ "$delete_status" == 200 ]] && check_deleted_draft "$TMP_DIR/delete.body" "$PAGE_ID"; then
			echo "PASS: temporary draft permanently deleted"
		else
			echo "FAIL: could not confirm permanent deletion of the temporary draft." >&2
			if [[ "$exit_status" -eq 0 ]]; then exit_status=1; fi
		fi
	fi
	close_session "$META_URL" "$META_SESSION"
	close_session "$MCP_URL" "$MCP_SESSION"
	rm -rf -- "$TMP_DIR"
	exit "$exit_status"
}

trap cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

json_check() {
	local action="$1" body="$2"
	shift 2
	"$PYTHON" - "$action" "$body" "$@" <<'PY'
import json
import sys

action, path, *args = sys.argv[1:]

def fail(message):
    print("FAIL: " + message, file=sys.stderr)
    sys.exit(1)

def load_json(file_path):
    try:
        with open(file_path, encoding="utf-8") as response_file:
            raw = response_file.read().strip()
        try:
            return json.loads(raw)
        except json.JSONDecodeError:
            data_lines = [line[5:].strip() for line in raw.splitlines() if line.startswith("data:")]
            if data_lines:
                return json.loads(data_lines[-1])
            raise
    except Exception:
        fail("the server response was not valid JSON")

def content_data(document, allow_error=False):
    if not isinstance(document, dict):
        fail("the server response had an unexpected shape")
    if "error" in document:
        if allow_error:
            return document
        fail("the server returned a JSON-RPC error")
    result = document.get("result")
    if not isinstance(result, dict):
        fail("the server response did not contain a result")
    if result.get("isError") and not allow_error:
        fail("the tool call returned an error")
    if isinstance(result.get("structuredContent"), dict):
        return result["structuredContent"]
    texts = [part.get("text", "") for part in result.get("content", []) if isinstance(part, dict) and part.get("type") == "text"]
    if texts:
        try:
            return json.loads("\n".join(texts))
        except json.JSONDecodeError:
            if allow_error:
                return {"text": "\n".join(texts), "isError": bool(result.get("isError"))}
            fail("the tool result did not contain JSON")
    if allow_error:
        return result
    fail("the tool result was empty")

document = load_json(path)
if action == "list":
    data = document.get("result", {}) if isinstance(document, dict) else {}
    tools = data.get("tools", []) if isinstance(data, dict) else []
    expected = int(args[0])
    if not isinstance(tools, list) or len(tools) != expected:
        fail("tools/list returned a different number of tools")
    if args[1] == "meta":
        names = {tool.get("name") for tool in tools if isinstance(tool, dict)}
        wanted = {
            "grenada-wp-control-tools-search",
            "grenada-wp-control-tools-get-schemas",
            "grenada-wp-control-tools-execute",
        }
        if names != wanted:
            fail("/meta tools/list did not return the expected tools")
elif action == "search":
    data = content_data(document)
    names = {item.get("name") for item in data.get("items", []) if isinstance(item, dict)}
    if "grenada-wp-control/wordpress-get-page" not in names:
        fail("tools-search did not find wordpress-get-page")
elif action == "schemas":
    data = content_data(document)
    schemas = {item.get("name"): item for item in data.get("items", []) if isinstance(item, dict)}
    wanted = {
        "grenada-wp-control/wordpress-create-page",
        "grenada-wp-control/wordpress-get-page",
        "grenada-wp-control/wordpress-update-page",
    }
    if set(schemas) != wanted or data.get("not_found"):
        fail("tools-get-schemas did not return the create, read, and update schemas")
    update_properties = schemas["grenada-wp-control/wordpress-update-page"].get("input_schema", {}).get("properties", {})
    if "expected_modified_gmt" not in update_properties:
        fail("the update schema omitted the stale-write guard")
elif action == "page-id":
    data = content_data(document)
    page = data.get("page", {})
    page_id = page.get("id") if isinstance(page, dict) else None
    if not isinstance(page_id, int) or page_id < 1:
        fail("create-page did not return a page ID")
    print(page_id)
elif action == "created-draft":
    data = content_data(document)
    page = data.get("page", {})
    if not isinstance(page, dict) or page.get("status") != "draft":
        fail("create-page did not create a draft")
elif action == "page-read":
    data = content_data(document)
    expected_id = int(args[0])
    if data.get("id") != expected_id or data.get("status") != "draft" or not data.get("modified_gmt"):
        fail("get-page did not return the expected editable draft")
    print(data["modified_gmt"])
elif action == "success":
    content_data(document)
elif action == "stale":
    data = content_data(document, allow_error=True)
    results = data.get("results", []) if isinstance(data, dict) else []
    errors = [item.get("error", {}) for item in results if isinstance(item, dict) and item.get("status") == "error"]
    if not any(error.get("code") == "wpcmcp_edit_conflict" for error in errors if isinstance(error, dict)):
        fail("the stale write was not rejected with wpcmcp_edit_conflict")
else:
    fail("unknown response check")
PY
}

request_body() {
	local request_id="$1" tool_name="$2" arguments="$3"
	printf '{"jsonrpc":"2.0","id":%s,"method":"tools/call","params":{"name":"%s","arguments":%s}}' "$request_id" "$tool_name" "$arguments"
}

call_tool() {
	local endpoint="$1" session="$2" request_id="$3" tool_name="$4" arguments="$5" body="$6" label="$7" payload status
	payload="$(request_body "$request_id" "$tool_name" "$arguments")"
	if ! status="$(http_post "$endpoint" "$session" "$payload" "$body" "" "$label")"; then return 1; fi
	case "$status" in
		2??) ;;
		401) fail "WordPress rejected the Application Password during $label (HTTP 401); check WP_USER and WP_APP_PASSWORD." ;;
		403) fail "the authenticated WordPress user is forbidden from $label (HTTP 403); check its edit_pages capability." ;;
		*) fail "$label returned HTTP $status." ;;
	esac
}

initialize_session() {
	local endpoint="$1" label="$2" body="$3" headers="$4" payload status session
	payload='{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"wpcmcp-h01-staging-smoke","version":"1.0.0"}}}'
	if ! status="$(http_post "$endpoint" "" "$payload" "$body" "$headers" "$label initialize")"; then return 1; fi
	case "$status" in
		2??) ;;
		401) fail "WordPress rejected the Application Password during $label initialize (HTTP 401); check WP_USER and WP_APP_PASSWORD." ;;
		403) fail "the authenticated WordPress user is forbidden from $label (HTTP 403); check its edit_pages capability." ;;
		*) fail "$label initialize returned HTTP $status." ;;
	esac
	session="$(awk 'BEGIN { IGNORECASE = 1 } /^Mcp-Session-Id:/ { gsub("\r", "", $2); value = $2 } END { print value }' "$headers")"
	[[ -n "$session" ]] || fail "$label initialize did not return Mcp-Session-Id."
	status="$(http_post "$endpoint" "$session" '{"jsonrpc":"2.0","method":"notifications/initialized"}' "$TMP_DIR/$label-initialized.body" "" "$label initialized notification")" || return 1
	[[ "$status" == 202 || "$status" == 200 ]] || fail "$label initialized notification returned HTTP $status."
	printf '%s' "$session"
}

MCP_SESSION="$(initialize_session "$MCP_URL" mcp "$TMP_DIR/mcp-init.body" "$TMP_DIR/mcp-init.headers")" || exit 1
META_SESSION="$(initialize_session "$META_URL" meta "$TMP_DIR/meta-init.body" "$TMP_DIR/meta-init.headers")" || exit 1

status="$(http_post "$MCP_URL" "$MCP_SESSION" '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}' "$TMP_DIR/mcp-tools.body" "" '/mcp tools/list')" || exit 1
[[ "$status" == 200 ]] || fail "/mcp tools/list returned HTTP $status."
json_check list "$TMP_DIR/mcp-tools.body" 43 mcp || exit 1
echo "PASS: /mcp tools/list returned 43 tools"

status="$(http_post "$META_URL" "$META_SESSION" '{"jsonrpc":"2.0","id":2,"method":"tools/list","params":{}}' "$TMP_DIR/meta-tools.body" "" '/meta tools/list')" || exit 1
[[ "$status" == 200 ]] || fail "/meta tools/list returned HTTP $status."
json_check list "$TMP_DIR/meta-tools.body" 3 meta || exit 1
echo "PASS: /meta tools/list returned 3 tools"

call_tool "$META_URL" "$META_SESSION" 3 grenada-wp-control-tools-search '{"query":"wordpress get page","limit":20}' "$TMP_DIR/search.body" '/meta tools-search'
json_check search "$TMP_DIR/search.body" || exit 1
echo "PASS: tools-search found wordpress-get-page"

call_tool "$META_URL" "$META_SESSION" 4 grenada-wp-control-tools-get-schemas '{"names":["grenada-wp-control/wordpress-create-page","grenada-wp-control/wordpress-get-page","grenada-wp-control/wordpress-update-page"]}' "$TMP_DIR/schemas.body" '/meta tools-get-schemas'
json_check schemas "$TMP_DIR/schemas.body" || exit 1
echo "PASS: tools-get-schemas returned create, read, and update schemas"

TITLE="H01 staging smoke $(date -u +%Y%m%dT%H%M%SZ)-$$"
CREATE_ARGS="$(printf '{"title":"%s","content":"Temporary H01 staging smoke draft."}' "$TITLE")"
call_tool "$MCP_URL" "$MCP_SESSION" 5 grenada-wp-control-wordpress-create-page "$CREATE_ARGS" "$TMP_DIR/create.body" '/mcp draft create'
PAGE_ID="$(json_check page-id "$TMP_DIR/create.body")" || exit 1
json_check created-draft "$TMP_DIR/create.body" || exit 1
echo "PASS: created a temporary draft"

READ_ARGS="$(printf '{"page_id":%s}' "$PAGE_ID")"
call_tool "$MCP_URL" "$MCP_SESSION" 6 grenada-wp-control-wordpress-get-page "$READ_ARGS" "$TMP_DIR/read.body" '/mcp draft read'
EXPECTED_MODIFIED_GMT="$(json_check page-read "$TMP_DIR/read.body" "$PAGE_ID")" || exit 1
echo "PASS: read the temporary draft and its version"

# WordPress stores modified_gmt with second precision. Cross a second boundary so the next read is stale.
sleep 2
UPDATE_ARGS="$(printf '{"page_id":%s,"title":"%s updated","expected_modified_gmt":"%s"}' "$PAGE_ID" "$TITLE" "$EXPECTED_MODIFIED_GMT")"
call_tool "$MCP_URL" "$MCP_SESSION" 7 grenada-wp-control-wordpress-update-page "$UPDATE_ARGS" "$TMP_DIR/update.body" '/mcp guarded draft update'
json_check success "$TMP_DIR/update.body" || exit 1
echo "PASS: guarded draft update succeeded with its freshly read version"

STALE_ARGS="$(printf '{"calls":[{"name":"grenada-wp-control/wordpress-update-page","arguments":{"page_id":%s,"title":"%s stale update","expected_modified_gmt":"%s"}}]}' "$PAGE_ID" "$TITLE" "$EXPECTED_MODIFIED_GMT")"
call_tool "$META_URL" "$META_SESSION" 8 grenada-wp-control-tools-execute "$STALE_ARGS" "$TMP_DIR/stale.body" '/meta stale write check'
json_check stale "$TMP_DIR/stale.body" || exit 1
echo "PASS: stale write returned wpcmcp_edit_conflict"

UNAUTH_INIT='{"jsonrpc":"2.0","id":9,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"wpcmcp-h01-forbidden-check","version":"1.0.0"}}}'
if ! status="$(http_post "$MCP_URL" "" "$UNAUTH_INIT" "$TMP_DIR/unauth-init.body" "$TMP_DIR/unauth-init.headers" 'unauthenticated MCP initialize' no)"; then exit 1; fi
case "$status" in
	401|403)
		echo "PASS: unauthenticated user was forbidden from /mcp"
		;;
	2??)
		UNAUTH_SESSION="$(awk 'BEGIN { IGNORECASE = 1 } /^Mcp-Session-Id:/ { gsub("\r", "", $2); value = $2 } END { print value }' "$TMP_DIR/unauth-init.headers")"
		[[ -n "$UNAUTH_SESSION" ]] || fail "anonymous initialize returned no MCP session to check permissions."
		status="$(http_post "$MCP_URL" "$UNAUTH_SESSION" '{"jsonrpc":"2.0","id":10,"method":"tools/call","params":{"name":"grenada-wp-control-wordpress-get-site-info","arguments":{}}}' "$TMP_DIR/unauth-call.body" "" 'unauthenticated /mcp tool call' no)" || exit 1
		[[ "$status" == 401 || "$status" == 403 ]] || fail "an unauthenticated user reached /mcp tool execution (HTTP $status)."
		echo "PASS: unauthenticated user was forbidden from /mcp"
		;;
	*)
		fail "unauthenticated MCP initialize returned unexpected HTTP $status."
		;;
esac

echo "PASS: H01 staging smoke checks completed"
