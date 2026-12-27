#!/usr/bin/env bash
# SC1 staging check: call site-context-get with the service user and with an administrator;
# record and verify the UTF-8 byte size of both (<= 2048 bytes).
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "$SCRIPT_DIR/lib.sh"

run_sc1_for_role() {
	local role="$1"
	local meta_session="" body_file="" bytes=""
	meta_session="$(p9_initialize "$META_URL" "sc1-meta" "$role")"
	body_file="$P9_TMP_DIR/sc1-$role.body"
	p9_tools_execute "$meta_session" 2 "grenada-wp-control/site-context-get" '{}' "$body_file" "$role"
	p9_assert_exec_ok "$body_file" "site-context-get ($role)"
	bytes="$("$PYTHON" - "$body_file" "$role" <<'PY'
import json
import sys

path, role = sys.argv[1], sys.argv[2]
with open(path, encoding="utf-8") as fh:
    doc = json.load(fh)
res = doc.get("result", {})
data = res.get("structuredContent") or json.loads("\n".join(p.get("text", "") for p in res.get("content", []) if p.get("type") == "text"))
results = data.get("results", [])
if not results or results[0].get("status") != "ok":
    print(f"FAIL: site-context-get failed for {role}", file=sys.stderr)
    sys.exit(1)
payload = results[0].get("data")
if not isinstance(payload, dict) or not payload:
    print(f"FAIL: site-context-get for {role} did not return a non-empty data object", file=sys.stderr)
    sys.exit(1)
encoded = json.dumps(payload, separators=(",", ":"), ensure_ascii=False).encode("utf-8")
size = len(encoded)
if size > 2048:
    print(f"FAIL: site-context-get for {role} exceeded 2048 bytes ({size} bytes)", file=sys.stderr)
    sys.exit(1)
print(size)
PY
)"
	echo "PASS: site-context-get ($role) returned $bytes bytes (<= 2048)"
}

run_sc1_for_role service

if [[ -n "${WP_ADMIN_USER:-}" && -n "${WP_ADMIN_APP_PASSWORD:-}" ]]; then
	run_sc1_for_role admin
else
	echo "NOTE: WP_ADMIN_USER / WP_ADMIN_APP_PASSWORD not set; administrator byte size not checked."
fi

echo "PASS: SC1 staging check completed"
