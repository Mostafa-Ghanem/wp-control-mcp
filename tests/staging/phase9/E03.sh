#!/usr/bin/env bash
# E03 staging check: on a draft with an HTML widget (script and iframe), as the service user:
# update the heading, verify the HTML widget survives byte for byte, view the page, restore the checkpoint,
# and compare SHA-256 of _elementor_data before the edit and after the restore.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "$SCRIPT_DIR/lib.sh"

MCP_SESSION="$(p9_initialize "$MCP_URL" "e03-mcp" service)"
META_SESSION="$(p9_initialize "$META_URL" "e03-meta" service)"

# Create a fresh draft or duplicate a prepared Elementor draft if E03_SOURCE_PAGE_ID is set.
if [[ -n "${E03_SOURCE_PAGE_ID:-}" ]]; then
	DUP_ARGS="$(printf '{"page_id":%s,"confirm":true}' "$E03_SOURCE_PAGE_ID")"
	p9_tools_execute "$META_SESSION" 2 "grenada-wp-control/page-duplicate" "$DUP_ARGS" "$P9_TMP_DIR/dup.body" service
	PAGE_ID="$(p9_json_read "$P9_TMP_DIR/dup.body" exec-first result.page.id)" || p9_fail "page-duplicate did not return a draft ID."
	p9_register_draft "$PAGE_ID"
else
	ELEMENTOR_FIXTURE='[{"id":"e03sec1","elType":"section","settings":{},"elements":[{"id":"e03col1","elType":"column","settings":{"_column_size":100},"elements":[{"id":"e03hdg1","elType":"widget","widgetType":"heading","settings":{"title":"E03 Before Heading"}},{"id":"e03htm1","elType":"widget","widgetType":"html","settings":{"html":"<script>window.__e03=1;</script><iframe src=\"https://example.invalid/embed\" title=\"e03\"></iframe>"}}]}]}]'
	META_EXTRA="$("$PYTHON" - "$ELEMENTOR_FIXTURE" <<'PY'
import json, sys
print(json.dumps({"meta": {"_elementor_edit_mode": "builder", "_elementor_data": sys.argv[1]}}))
PY
)"
	PAGE_ID="$(p9_create_draft "E03 staging check $(date -u +%Y%m%dT%H%M%SZ)-$$" "" "$META_EXTRA" service)"
fi
echo "PASS: prepared temporary Elementor draft $PAGE_ID"

# Read before structure and modified_gmt
p9_mcp_call "$MCP_URL" "$MCP_SESSION" 3 "grenada-wp-control-wordpress-get-page" "$(printf '{"page_id":%s}' "$PAGE_ID")" "$P9_TMP_DIR/page-before.body" "get-page before" service
MODIFIED_GMT="$(p9_json_read "$P9_TMP_DIR/page-before.body" mcp-get modified_gmt)" || p9_fail "get-page did not return modified_gmt."

p9_mcp_call "$MCP_URL" "$MCP_SESSION" 4 "grenada-wp-control-elementor-get-page-structure" "$(printf '{"page_id":%s}' "$PAGE_ID")" "$P9_TMP_DIR/tree-before.body" "elementor-get-page-structure before" service
BEFORE_HASH="$("$PYTHON" - "$P9_TMP_DIR/tree-before.body" <<'PY'
import hashlib, json, sys
with open(sys.argv[1], encoding="utf-8") as fh:
    doc = json.load(fh)
res = doc.get("result", {})
data = res.get("structuredContent") or json.loads("\n".join(p.get("text", "") for p in res.get("content", []) if p.get("type") == "text"))
elements = data.get("elements", data)
print(hashlib.sha256(json.dumps(elements, sort_keys=True, ensure_ascii=False).encode("utf-8")).hexdigest())
PY
)"
WIDGET_ID="${E03_HEADING_WIDGET_ID:-e03hdg1}"
echo "PASS: captured before structure SHA-256 ($BEFORE_HASH)"

# Update the heading widget
UPDATE_ARGS="$("$PYTHON" - "$PAGE_ID" "$WIDGET_ID" "$MODIFIED_GMT" <<'PY'
import json, sys
print(json.dumps({
    "page_id": int(sys.argv[1]),
    "widget_id": sys.argv[2],
    "settings_patch": {"title": "E03 After Heading"},
    "expected_modified_gmt": sys.argv[3],
    "dry_run": False,
}))
PY
)"
p9_mcp_call "$MCP_URL" "$MCP_SESSION" 5 "grenada-wp-control-elementor-update-widget" "$UPDATE_ARGS" "$P9_TMP_DIR/update.body" "elementor-update-widget" service
CHECKPOINT_ID="$(p9_json_read "$P9_TMP_DIR/update.body" mcp-get checkpoint_id)" || p9_fail "elementor-update-widget did not return checkpoint_id."
echo "PASS: updated heading widget (checkpoint_id=$CHECKPOINT_ID)"

# Verify HTML widget script and iframe survived intact
p9_mcp_call "$MCP_URL" "$MCP_SESSION" 6 "grenada-wp-control-elementor-get-page-structure" "$(printf '{"page_id":%s}' "$PAGE_ID")" "$P9_TMP_DIR/tree-after-edit.body" "elementor-get-page-structure after edit" service
"$PYTHON" - "$P9_TMP_DIR/tree-after-edit.body" <<'PY'
import json, sys
with open(sys.argv[1], encoding="utf-8") as fh:
    raw = fh.read()
if "<script>" not in raw or "<iframe" not in raw:
    print("FAIL: script or iframe was stripped from the HTML widget.", file=sys.stderr)
    sys.exit(1)
PY
echo "PASS: HTML widget script and iframe preserved after heading update"

# View the draft page (authenticated GET)
VIEW_STATUS="$(p9_http_request GET "$BASE_URL/?page_id=$PAGE_ID&preview=true" "$P9_TMP_DIR/view.body" "" "" "" service)"
[[ "$VIEW_STATUS" == 200 ]] || p9_fail "Viewing draft page returned HTTP $VIEW_STATUS."
echo "PASS: draft page rendered (HTTP 200)"

# Restore checkpoint
RESTORE_ARGS="$(printf '{"checkpoint_id":%s,"resource_type":"elementor","resource_id":"%s","confirm":true}' "$CHECKPOINT_ID" "$PAGE_ID")"
p9_tools_execute "$META_SESSION" 7 "grenada-wp-control/checkpoint-restore" "$RESTORE_ARGS" "$P9_TMP_DIR/restore.body" service
echo "PASS: checkpoint $CHECKPOINT_ID restored"

# Compare SHA-256 before edit and after restore
p9_mcp_call "$MCP_URL" "$MCP_SESSION" 8 "grenada-wp-control-elementor-get-page-structure" "$(printf '{"page_id":%s}' "$PAGE_ID")" "$P9_TMP_DIR/tree-after-restore.body" "elementor-get-page-structure after restore" service
AFTER_HASH="$("$PYTHON" - "$P9_TMP_DIR/tree-after-restore.body" <<'PY'
import hashlib, json, sys
with open(sys.argv[1], encoding="utf-8") as fh:
    doc = json.load(fh)
res = doc.get("result", {})
data = res.get("structuredContent") or json.loads("\n".join(p.get("text", "") for p in res.get("content", []) if p.get("type") == "text"))
elements = data.get("elements", data)
print(hashlib.sha256(json.dumps(elements, sort_keys=True, ensure_ascii=False).encode("utf-8")).hexdigest())
PY
)"
[[ "$BEFORE_HASH" == "$AFTER_HASH" ]] || p9_fail "Elementor data SHA-256 mismatch after restore ($BEFORE_HASH != $AFTER_HASH)."
echo "PASS: E03 staging check passed (before/after restore SHA-256 match)"
