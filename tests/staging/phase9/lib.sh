#!/usr/bin/env bash
# Shared helper library for Phase 9 staging verification scripts.
# Sourced by tests/staging/phase9/<ID>.sh; do not execute directly.

set -euo pipefail

if [[ -z "${PYTHON:-}" ]]; then
	if command -v python3 >/dev/null 2>&1 && python3 --version >/dev/null 2>&1; then
		PYTHON="python3"
	elif command -v python >/dev/null 2>&1 && python --version >/dev/null 2>&1; then
		PYTHON="python"
	else
		echo "FAIL: python3 or python is required." >&2
		exit 2
	fi
fi

CURL_BIN="${CURL_BIN:-curl}"

p9_fail() {
	echo "FAIL: $*" >&2
	exit 1
}

p9_validate_env_and_host() {
	if [[ -z "${SITE_URL:-}" ]]; then
		echo "FAIL: SITE_URL is required in the environment (staging WordPress URL)." >&2
		exit 2
	fi
	if [[ -z "${WP_USER:-}" ]]; then
		echo "FAIL: WP_USER is required in the environment (WordPress username)." >&2
		exit 2
	fi
	if [[ -z "${WP_APP_PASSWORD:-}" ]]; then
		echo "FAIL: WP_APP_PASSWORD is required in the environment (WordPress Application Password)." >&2
		exit 2
	fi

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
}

p9_validate_env_and_host

BASE_URL="${SITE_URL%/}"
MCP_URL="$BASE_URL/wp-json/wp-control-mcp/mcp"
META_URL="$BASE_URL/wp-json/wp-control-mcp/meta"
P9_TMP_DIR="$(mktemp -d)"
P9_DRAFTS_FILE="$P9_TMP_DIR/created_drafts.txt"
P9_SESSIONS_FILE="$P9_TMP_DIR/sessions.txt"
: > "$P9_DRAFTS_FILE"
: > "$P9_SESSIONS_FILE"

p9_auth_for_role() {
	local role="${1:-service}"
	if [[ "$role" == "admin" ]]; then
		[[ -n "${WP_ADMIN_USER:-}" && -n "${WP_ADMIN_APP_PASSWORD:-}" ]] || p9_fail "WP_ADMIN_USER and WP_ADMIN_APP_PASSWORD are required for admin requests."
		printf '%s:%s' "$WP_ADMIN_USER" "$WP_ADMIN_APP_PASSWORD"
	else
		printf '%s:%s' "$WP_USER" "$WP_APP_PASSWORD"
	fi
}

# Never passes -L/--location so redirects are never followed.
p9_http_request() {
	local method="$1" url="$2" body_file="$3" headers_file="${4:-}" session_id="${5:-}" payload="${6:-}" role="${7:-service}"
	local status auth=""
	local -a args=(
		"$CURL_BIN"
		--silent
		--show-error
		--output "$body_file"
		--write-out '%{http_code}'
		--request "$method"
	)
	if [[ "$role" != "none" ]]; then
		auth="$(p9_auth_for_role "$role")"
		args+=(--user "$auth")
	fi
	if [[ -n "$payload" ]]; then
		args+=(--header 'Content-Type: application/json' --header 'Accept: application/json, text/event-stream' --data-binary "$payload")
	else
		args+=(--header 'Accept: application/json')
	fi
	if [[ -n "$session_id" ]]; then
		args+=(--header "Mcp-Session-Id: $session_id")
	fi
	if [[ -n "$headers_file" ]]; then
		args+=(--dump-header "$headers_file")
	fi
	args+=("$url")

	if ! status="$("${args[@]}")"; then
		printf 'FAIL: HTTP %s request failed before receiving a status code.\n' "$method" >&2
		return 1
	fi
	printf '%s' "$status"
}

p9_check_http_status() {
	local status="$1" label="$2" role="${3:-service}"
	case "$status" in
		2??) return 0 ;;
		401)
			if [[ "$role" == "admin" ]]; then
				p9_fail "WordPress rejected the Application Password during $label (HTTP 401); check WP_ADMIN_USER and WP_ADMIN_APP_PASSWORD."
			else
				p9_fail "WordPress rejected the Application Password during $label (HTTP 401); check WP_USER and WP_APP_PASSWORD."
			fi
			;;
		403) p9_fail "The authenticated WordPress user is forbidden from $label (HTTP 403)." ;;
		*) p9_fail "$label returned unexpected HTTP $status." ;;
	esac
}

p9_assert_mcp_ok() {
	local body_file="$1" label="$2"
	if ! "$PYTHON" - "$body_file" "$label" <<'PY'
import json
import sys

path, label = sys.argv[1], sys.argv[2]
try:
    with open(path, encoding="utf-8") as fh:
        raw = fh.read().strip()
    try:
        doc = json.loads(raw)
    except json.JSONDecodeError:
        lines = [l[5:].strip() for l in raw.splitlines() if l.startswith("data:")]
        if not lines:
            raise
        doc = json.loads(lines[-1])
except Exception:
    print(f"FAIL: {label} did not return valid JSON.", file=sys.stderr)
    sys.exit(1)

if not isinstance(doc, dict):
    print(f"FAIL: {label} returned an unexpected JSON shape.", file=sys.stderr)
    sys.exit(1)
if "error" in doc and doc["error"] is not None:
    err = doc["error"]
    msg = err.get("message") if isinstance(err, dict) else str(err)
    print(f"FAIL: {label} returned a JSON-RPC error: {msg}", file=sys.stderr)
    sys.exit(1)
res = doc.get("result")
if not isinstance(res, dict):
    print(f"FAIL: {label} did not include a result object.", file=sys.stderr)
    sys.exit(1)
if res.get("isError"):
    print(f"FAIL: {label} returned isError=true.", file=sys.stderr)
    sys.exit(1)
PY
	then
		exit 1
	fi
}

p9_assert_exec_ok() {
	local body_file="$1" label="$2"
	p9_assert_mcp_ok "$body_file" "$label"
	local exec_status=""
	exec_status="$(p9_json_read "$body_file" exec-first status)" || p9_fail "$label did not return a tools-execute result."
	[[ "$exec_status" == "ok" ]] || p9_fail "$label returned tools-execute status '$exec_status' instead of 'ok'."
}

p9_record_session() {
	local endpoint="$1" session_id="$2" role="${3:-service}"
	printf '%s|%s|%s\n' "$endpoint" "$session_id" "$role" >> "$P9_SESSIONS_FILE"
}

p9_close_session() {
	local endpoint="$1" session_id="$2" role="${3:-service}"
	if [[ -n "$session_id" ]]; then
		local auth=""
		auth="$(p9_auth_for_role "$role")" || return 0
		"$CURL_BIN" --silent --output /dev/null --user "$auth" --header "Mcp-Session-Id: $session_id" --request DELETE "$endpoint" >/dev/null 2>&1 || true
	fi
}

p9_initialize() {
	local endpoint="$1" label="$2" role="${3:-service}"
	local body="$P9_TMP_DIR/init-${label}-${role}-$$.body"
	local headers="$P9_TMP_DIR/init-${label}-${role}-$$.headers"
	local payload='{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"wpcmcp-phase9-staging","version":"1.0.0"}}}'
	local status="" session=""

	status="$(p9_http_request POST "$endpoint" "$body" "$headers" "" "$payload" "$role")" || return 1
	p9_check_http_status "$status" "$label initialize" "$role"
	session="$(awk 'BEGIN { IGNORECASE = 1 } /^Mcp-Session-Id:/ { gsub("\r", "", $2); value = $2 } END { print value }' "$headers")"
	[[ -n "$session" ]] || p9_fail "$label initialize did not return Mcp-Session-Id."

	p9_record_session "$endpoint" "$session" "$role"

	status="$(p9_http_request POST "$endpoint" "$P9_TMP_DIR/initialized-${label}-${role}-$$.body" "" "$session" '{"jsonrpc":"2.0","method":"notifications/initialized"}' "$role")" || return 1
	[[ "$status" == 200 || "$status" == 202 ]] || p9_fail "$label initialized notification returned HTTP $status."

	printf '%s' "$session"
}

p9_mcp_call() {
	local endpoint="$1" session="$2" request_id="$3" tool_name="$4" arguments="$5" body_file="$6" label="$7" role="${8:-service}" allow_error="${9:-no}"
	local payload="" status=""
	payload="$(printf '{"jsonrpc":"2.0","id":%s,"method":"tools/call","params":{"name":"%s","arguments":%s}}' "$request_id" "$tool_name" "$arguments")"
	status="$(p9_http_request POST "$endpoint" "$body_file" "" "$session" "$payload" "$role")" || return 1
	p9_check_http_status "$status" "$label" "$role"
	if [[ "$allow_error" != "yes" ]]; then
		p9_assert_mcp_ok "$body_file" "$label"
	fi
}

p9_tools_list() {
	local endpoint="$1" session="$2" request_id="$3" body_file="$4" label="$5" role="${6:-service}"
	local payload="" status=""
	payload="$(printf '{"jsonrpc":"2.0","id":%s,"method":"tools/list","params":{}}' "$request_id")"
	status="$(p9_http_request POST "$endpoint" "$body_file" "" "$session" "$payload" "$role")" || return 1
	p9_check_http_status "$status" "$label" "$role"
	p9_assert_mcp_ok "$body_file" "$label"
}

p9_tools_execute() {
	local meta_session="$1" request_id="$2" ability_name="$3" arguments_json="$4" body_file="$5" role="${6:-service}" allow_error="${7:-no}"
	local exec_args=""
	exec_args="$("$PYTHON" - "$ability_name" "$arguments_json" <<'PY'
import json
import sys
name = sys.argv[1]
args = json.loads(sys.argv[2])
print(json.dumps({"calls": [{"name": name, "arguments": args}]}))
PY
)"
	p9_mcp_call "$META_URL" "$meta_session" "$request_id" "grenada-wp-control-tools-execute" "$exec_args" "$body_file" "tools-execute $ability_name" "$role" "$allow_error"
}

p9_json_read() {
	local file_path="$1" mode="$2"
	shift 2
	"$PYTHON" - "$file_path" "$mode" "$@" <<'PY'
import json
import sys

path, mode, *args = sys.argv[1:]

def load_doc(p):
    with open(p, encoding="utf-8") as fh:
        raw = fh.read().strip()
    try:
        return json.loads(raw)
    except json.JSONDecodeError:
        data_lines = [line[5:].strip() for line in raw.splitlines() if line.startswith("data:")]
        if data_lines:
            return json.loads(data_lines[-1])
        raise

def unwrap_mcp(doc):
    if not isinstance(doc, dict):
        raise ValueError("unexpected response shape")
    if "error" in doc:
        return doc
    result = doc.get("result")
    if not isinstance(result, dict):
        return doc
    if isinstance(result.get("structuredContent"), dict):
        return result["structuredContent"]
    texts = [part.get("text", "") for part in result.get("content", []) if isinstance(part, dict) and part.get("type") == "text"]
    if texts:
        joined = "\n".join(texts)
        try:
            return json.loads(joined)
        except json.JSONDecodeError:
            return {"text": joined, "isError": bool(result.get("isError"))}
    return result

def get_path(obj, dotted):
    cur = obj
    for part in dotted.split("."):
        if isinstance(cur, list):
            cur = cur[int(part)]
        elif isinstance(cur, dict) and part in cur:
            cur = cur[part]
        else:
            return None
    return cur

doc = load_doc(path)
if mode == "raw-get":
    val = get_path(doc, args[0])
    if val is None:
        sys.exit(1)
    print(json.dumps(val) if isinstance(val, (dict, list, bool)) else val)
elif mode == "mcp-get":
    data = unwrap_mcp(doc)
    val = get_path(data, args[0])
    if val is None:
        sys.exit(1)
    print(json.dumps(val) if isinstance(val, (dict, list, bool)) else val)
elif mode == "mcp-json":
    data = unwrap_mcp(doc)
    print(json.dumps(data))
elif mode == "exec-first":
    data = unwrap_mcp(doc)
    results = data.get("results", []) if isinstance(data, dict) else []
    if not results or not isinstance(results[0], dict):
        sys.exit(1)
    first = results[0]
    if args:
        val = get_path(first, args[0])
        if val is None:
            sys.exit(1)
        print(json.dumps(val) if isinstance(val, (dict, list, bool)) else val)
    else:
        print(json.dumps(first))
elif mode == "tools-list-names":
    tools = doc.get("result", {}).get("tools", []) if isinstance(doc, dict) else []
    for t in tools:
        if isinstance(t, dict) and t.get("name"):
            print(t["name"])
else:
    print("FAIL: unknown p9_json_read mode: " + mode, file=sys.stderr)
    sys.exit(2)
PY
}

p9_register_draft() {
	local page_id="$1"
	printf '%s\n' "$page_id" >> "$P9_DRAFTS_FILE"
}

p9_duplicate_source_draft() {
	local meta_session="$1" source_id="$2" req_base="${3:-20}" role="${4:-service}"
	local dry_file="$P9_TMP_DIR/dup-dry-${source_id}-$$.body"
	local apply_file="$P9_TMP_DIR/dup-apply-${source_id}-$$.body"
	local state_hash="" new_id=""

	p9_tools_execute "$meta_session" "$req_base" "grenada-wp-control/page-duplicate" "$(printf '{"source_id":%s,"dry_run":true}' "$source_id")" "$dry_file" "$role"
	p9_assert_exec_ok "$dry_file" "page-duplicate dry_run"
	state_hash="$(p9_json_read "$dry_file" exec-first data.state_hash)" || p9_fail "page-duplicate dry_run did not return data.state_hash."

	p9_tools_execute "$meta_session" "$((req_base + 1))" "grenada-wp-control/page-duplicate" "$(printf '{"source_id":%s,"confirm":true,"expected_state_hash":"%s"}' "$source_id" "$state_hash")" "$apply_file" "$role"
	p9_assert_exec_ok "$apply_file" "page-duplicate confirm"
	new_id="$(p9_json_read "$apply_file" exec-first data.new_post_id)" || p9_fail "page-duplicate did not return data.new_post_id."
	[[ "$new_id" =~ ^[0-9]+$ ]] || p9_fail "page-duplicate returned an invalid new_post_id."
	p9_register_draft "$new_id"
	printf '%s' "$new_id"
}

p9_create_draft() {
	local title="$1" content="${2:-Temporary Phase 9 staging draft.}" default_extra='{}'
	local extra_json="${3:-$default_extra}" role="${4:-service}"
	local payload="" body="" status="" page_id=""
	body="$P9_TMP_DIR/create-draft-$$-$RANDOM.body"
	payload="$("$PYTHON" - "$title" "$content" "$extra_json" <<'PY'
import json
import sys
title, content, extra_raw = sys.argv[1], sys.argv[2], sys.argv[3]
obj = {"title": title, "content": content, "status": "draft"}
extra = json.loads(extra_raw) if extra_raw.strip() else {}
if isinstance(extra, dict):
    obj.update(extra)
print(json.dumps(obj))
PY
)"
	status="$(p9_http_request POST "$BASE_URL/wp-json/wp/v2/pages" "$body" "" "" "$payload" "$role")" || return 1
	p9_check_http_status "$status" "create temporary draft" "$role"
	page_id="$(p9_json_read "$body" raw-get id)" || p9_fail "create temporary draft did not return a page ID."
	[[ "$page_id" =~ ^[0-9]+$ ]] || p9_fail "create temporary draft returned an invalid page ID."
	p9_register_draft "$page_id"
	printf '%s' "$page_id"
}

p9_check_deleted_draft() {
	local body_file="$1" page_id="$2"
	"$PYTHON" - "$body_file" "$page_id" <<'PY'
import json
import sys
try:
    with open(sys.argv[1], encoding="utf-8") as fh:
        data = json.load(fh)
    ok = data.get("deleted") is True and int(data.get("previous", {}).get("id", 0)) == int(sys.argv[2])
except Exception:
    ok = False
sys.exit(0 if ok else 1)
PY
}

p9_delete_draft() {
	local page_id="$1" role="${2:-service}"
	local body="$P9_TMP_DIR/delete-draft-${page_id}.body"
	local status=""
	status="$(p9_http_request DELETE "$BASE_URL/wp-json/wp/v2/pages/${page_id}?force=true" "$body" "" "" "" "$role")" || return 1
	[[ "$status" == 200 ]] && p9_check_deleted_draft "$body" "$page_id"
}

p9_get_wp_rest() {
	local path="$1" body_file="$2" role="${3:-service}" headers_file="${4:-}"
	p9_http_request GET "$BASE_URL$path" "$body_file" "$headers_file" "" "" "$role"
}

p9_cleanup() {
	local exit_status=$?
	trap - EXIT INT TERM

	if [[ -f "$P9_DRAFTS_FILE" ]]; then
		local page_id=""
		while IFS= read -r page_id || [[ -n "$page_id" ]]; do
			[[ -n "$page_id" ]] || continue
			if p9_delete_draft "$page_id" service; then
				echo "PASS: temporary draft $page_id permanently deleted"
			else
				echo "FAIL: could not confirm permanent deletion of temporary draft $page_id." >&2
				if [[ "$exit_status" -eq 0 ]]; then exit_status=1; fi
			fi
		done < "$P9_DRAFTS_FILE"
	fi

	if [[ -f "$P9_SESSIONS_FILE" ]]; then
		local endpoint="" sid="" role=""
		while IFS='|' read -r endpoint sid role || [[ -n "$endpoint" ]]; do
			[[ -n "$endpoint" && -n "$sid" ]] || continue
			p9_close_session "$endpoint" "$sid" "${role:-service}"
		done < "$P9_SESSIONS_FILE"
	fi

	rm -rf -- "$P9_TMP_DIR"
	exit "$exit_status"
}

trap p9_cleanup EXIT
trap 'exit 130' INT
trap 'exit 143' TERM
