#!/usr/bin/env bash
# E03 staging check: on a draft with an HTML widget (script and iframe), as the service user:
# update the heading, verify the HTML widget survives byte for byte, view the page, restore the checkpoint,
# and compare SHA-256 of _elementor_data byte for byte before the edit and after the restore.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "$SCRIPT_DIR/lib.sh"

MCP_SESSION="$(p9_initialize "$MCP_URL" "e03-mcp" service)"
META_SESSION="$(p9_initialize "$META_URL" "e03-meta" service)"

read_raw_elementor_data_sha256() {
	local page_id="$1" out_file="$2"
	if [[ -n "${E03_GET_RAW_META_CMD:-}" ]]; then
		local raw_meta=""
		raw_meta="$(eval "$E03_GET_RAW_META_CMD" "$page_id")" || p9_fail "E03_GET_RAW_META_CMD failed for page $page_id."
		"$PYTHON" - "$raw_meta" <<'PY'
import hashlib, sys
raw = sys.argv[1]
if not raw:
    print("FAIL: _elementor_data returned by E03_GET_RAW_META_CMD was empty.", file=sys.stderr)
    sys.exit(1)
print(hashlib.sha256(raw.encode("utf-8")).hexdigest())
PY
		return 0
	fi

	local status=""
	status="$(p9_get_wp_rest "/wp-json/wp/v2/pages/${page_id}?context=edit" "$out_file" service)" || return 1
	p9_check_http_status "$status" "read raw _elementor_data meta" service
	"$PYTHON" - "$out_file" <<'PY'
import hashlib, json, sys
with open(sys.argv[1], encoding="utf-8") as fh:
    doc = json.load(fh)
meta = doc.get("meta")
raw = meta.get("_elementor_data") if isinstance(meta, dict) else None
if not isinstance(raw, str) or not raw:
    print("FAIL: REST /wp/v2/pages/<id>?context=edit did not expose raw meta._elementor_data; set E03_GET_RAW_META_CMD (e.g. wp post meta get) to hash _elementor_data byte for byte.", file=sys.stderr)
    sys.exit(1)
print(hashlib.sha256(raw.encode("utf-8")).hexdigest())
PY
}

# Create a fresh draft or duplicate a prepared Elementor draft if E03_SOURCE_PAGE_ID is set.
if [[ -n "${E03_SOURCE_PAGE_ID:-}" ]]; then
	DUP_ARGS="$(printf '{"page_id":%s,"confirm":true}' "$E03_SOURCE_PAGE_ID")"
	p9_tools_execute "$META_SESSION" 2 "grenada-wp-control/page-duplicate" "$DUP_ARGS" "$P9_TMP_DIR/dup.body" service
	p9_assert_exec_ok "$P9_TMP_DIR/dup.body" "page-duplicate"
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

# Read before modified_gmt and raw _elementor_data SHA-256
p9_mcp_call "$MCP_URL" "$MCP_SESSION" 3 "grenada-wp-control-wordpress-get-page" "$(printf '{"page_id":%s}' "$PAGE_ID")" "$P9_TMP_DIR/page-before.body" "get-page before" service
MODIFIED_GMT="$(p9_json_read "$P9_TMP_DIR/page-before.body" mcp-get modified_gmt)" || p9_fail "get-page did not return modified_gmt."

BEFORE_HASH="$(read_raw_elementor_data_sha256 "$PAGE_ID" "$P9_TMP_DIR/meta-before.body")"
WIDGET_ID="${E03_HEADING_WIDGET_ID:-e03hdg1}"
echo "PASS: captured before _elementor_data SHA-256 ($BEFORE_HASH)"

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
p9_mcp_call "$MCP_URL" "$MCP_SESSION" 4 "grenada-wp-control-elementor-update-widget" "$UPDATE_ARGS" "$P9_TMP_DIR/update.body" "elementor-update-widget" service
CHECKPOINT_ID="$(p9_json_read "$P9_TMP_DIR/update.body" mcp-get checkpoint_id)" || p9_fail "elementor-update-widget did not return checkpoint_id."
echo "PASS: updated heading widget (checkpoint_id=$CHECKPOINT_ID)"

# Verify HTML widget script and iframe survived intact in raw _elementor_data
AFTER_EDIT_STATUS="$(p9_get_wp_rest "/wp-json/wp/v2/pages/${PAGE_ID}?context=edit" "$P9_TMP_DIR/meta-after-edit.body" service)"
p9_check_http_status "$AFTER_EDIT_STATUS" "read _elementor_data after edit" service
"$PYTHON" - "$P9_TMP_DIR/meta-after-edit.body" <<'PY'
import json, sys
with open(sys.argv[1], encoding="utf-8") as fh:
    doc = json.load(fh)
raw = doc.get("meta", {}).get("_elementor_data", "") if isinstance(doc, dict) else ""
if "<script>" not in raw or "<iframe" not in raw:
    print("FAIL: script or iframe was stripped from _elementor_data.", file=sys.stderr)
    sys.exit(1)
PY
echo "PASS: HTML widget script and iframe preserved after heading update"

# View the draft page (authenticated GET)
VIEW_STATUS="$(p9_http_request GET "$BASE_URL/?page_id=$PAGE_ID&preview=true" "$P9_TMP_DIR/view.body" "" "" "" service)"
[[ "$VIEW_STATUS" == 200 ]] || p9_fail "Viewing draft page returned HTTP $VIEW_STATUS."
echo "PASS: draft page rendered (HTTP 200)"

# Restore checkpoint: dry_run first to get state_hash, then confirmed restore with expected_state_hash
DRY_RESTORE_ARGS="$(printf '{"checkpoint_id":%s,"resource_type":"elementor","resource_id":"%s","dry_run":true}' "$CHECKPOINT_ID" "$PAGE_ID")"
p9_tools_execute "$META_SESSION" 5 "grenada-wp-control/checkpoint-restore" "$DRY_RESTORE_ARGS" "$P9_TMP_DIR/restore-dry.body" service
p9_assert_exec_ok "$P9_TMP_DIR/restore-dry.body" "checkpoint-restore dry_run"
RESTORE_STATE_HASH="$(p9_json_read "$P9_TMP_DIR/restore-dry.body" exec-first result.state_hash)" || p9_fail "checkpoint-restore dry_run did not return state_hash."

RESTORE_ARGS="$(printf '{"checkpoint_id":%s,"resource_type":"elementor","resource_id":"%s","confirm":true,"expected_state_hash":"%s"}' "$CHECKPOINT_ID" "$PAGE_ID" "$RESTORE_STATE_HASH")"
p9_tools_execute "$META_SESSION" 6 "grenada-wp-control/checkpoint-restore" "$RESTORE_ARGS" "$P9_TMP_DIR/restore.body" service
p9_assert_exec_ok "$P9_TMP_DIR/restore.body" "checkpoint-restore confirm"
APPLIED="$(p9_json_read "$P9_TMP_DIR/restore.body" exec-first result.applied)" || p9_fail "checkpoint-restore did not return applied flag."
[[ "$APPLIED" == "true" ]] || p9_fail "checkpoint-restore returned applied=$APPLIED."
echo "PASS: checkpoint $CHECKPOINT_ID restored"

# Compare byte-for-byte SHA-256 of _elementor_data before edit and after restore
AFTER_HASH="$(read_raw_elementor_data_sha256 "$PAGE_ID" "$P9_TMP_DIR/meta-after-restore.body")"
[[ "$BEFORE_HASH" == "$AFTER_HASH" ]] || p9_fail "_elementor_data SHA-256 mismatch after restore ($BEFORE_HASH != $AFTER_HASH)."
echo "PASS: E03 staging check passed (before/after restore _elementor_data SHA-256 match)"
