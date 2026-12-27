#!/usr/bin/env bash
# EL1 staging check: record the UTF-8 byte sizes of the widget list and of
# heading, image-box, and icon-list schemas on staging, and verify budget limits.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "$SCRIPT_DIR/lib.sh"

meta_session="$(p9_initialize "$META_URL" "el1-meta" service)"

list_body="$P9_TMP_DIR/el1-list.body"
p9_tools_execute "$meta_session" 2 "grenada-wp-control/elementor-widget-schema" '{}' "$list_body" service
p9_assert_exec_ok "$list_body" "elementor-widget-schema list"

detail_body="$P9_TMP_DIR/el1-detail.body"
p9_tools_execute "$meta_session" 3 "grenada-wp-control/elementor-widget-schema" '{"names":["heading","image-box","icon-list"]}' "$detail_body" service
p9_assert_exec_ok "$detail_body" "elementor-widget-schema detail (heading, image-box, icon-list)"

"$PYTHON" - "$list_body" "$detail_body" <<'PY'
import json
import sys

def extract_payload(path, label):
    with open(path, encoding="utf-8") as fh:
        doc = json.load(fh)
    res = doc.get("result", {})
    data = res.get("structuredContent") or json.loads(
        "\n".join(p.get("text", "") for p in res.get("content", []) if p.get("type") == "text")
    )
    results = data.get("results", [])
    if not results or results[0].get("status") != "ok":
        print(f"FAIL: {label} returned error: {results}", file=sys.stderr)
        sys.exit(1)
    payload = results[0].get("data")
    if not isinstance(payload, dict):
        print(f"FAIL: {label} did not return a data object", file=sys.stderr)
        sys.exit(1)
    return payload

def byte_len(obj):
    return len(json.dumps(obj, separators=(",", ":"), ensure_ascii=False).encode("utf-8"))

list_payload = extract_payload(sys.argv[1], "list")
list_bytes = byte_len(list_payload)
if list_bytes > 49152:
    print(f"FAIL: list exceeded 48 KB ({list_bytes} bytes)", file=sys.stderr)
    sys.exit(1)
print(f"PASS: list size = {list_bytes} bytes ({len(list_payload.get('widgets', []))} widgets, truncated={list_payload.get('truncated')})")

detail_payload = extract_payload(sys.argv[2], "detail")
detail_bytes = byte_len(detail_payload)
if detail_bytes > 49152:
    print(f"FAIL: detail answer exceeded 48 KB ({detail_bytes} bytes)", file=sys.stderr)
    sys.exit(1)
print(f"PASS: detail total size = {detail_bytes} bytes (truncated={detail_payload.get('truncated')})")

by_name = {w["name"]: w for w in detail_payload.get("widgets", []) if isinstance(w, dict) and "name" in w}
for name in ("heading", "image-box", "icon-list"):
    if name not in by_name:
        print(f"FAIL: expected widget '{name}' missing from detail response", file=sys.stderr)
        sys.exit(1)
    w = by_name[name]
    wb = byte_len(w)
    if wb > 16384:
        print(f"FAIL: widget '{name}' exceeded 16 KB ({wb} bytes)", file=sys.stderr)
        sys.exit(1)
    print(f"PASS: {name} size = {wb} bytes ({len(w.get('controls', []))} controls, truncated={w.get('truncated')})")
PY

echo "PASS: EL1 staging check completed"
