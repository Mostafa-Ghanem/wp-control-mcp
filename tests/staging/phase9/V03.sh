#!/usr/bin/env bash
# V03 staging check: update a widget on a draft, then restore with only checkpoint_id.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "$SCRIPT_DIR/lib.sh"

MCP_SESSION="$(p9_initialize "$MCP_URL" "v03-mcp" service)"
META_SESSION="$(p9_initialize "$META_URL" "v03-meta" service)"

if [[ -n "${V03_SOURCE_PAGE_ID:-}" ]]; then
	p9_tools_execute "$META_SESSION" 2 "grenada-wp-control/page-duplicate" "$(printf '{"page_id":%s,"confirm":true}' "$V03_SOURCE_PAGE_ID")" "$P9_TMP_DIR/dup.body" service
	p9_assert_exec_ok "$P9_TMP_DIR/dup.body" "page-duplicate"
	PAGE_ID="$(p9_json_read "$P9_TMP_DIR/dup.body" exec-first result.page.id)" || p9_fail "page-duplicate did not return a draft ID."
	p9_register_draft "$PAGE_ID"
else
	ELEMENTOR_FIXTURE='[{"id":"v03sec1","elType":"section","settings":{},"elements":[{"id":"v03col1","elType":"column","settings":{"_column_size":100},"elements":[{"id":"v03hdg1","elType":"widget","widgetType":"heading","settings":{"title":"V03 Original"}}]}]}]'
	META_EXTRA="$("$PYTHON" - "$ELEMENTOR_FIXTURE" <<'PY'
import json, sys
print(json.dumps({"meta": {"_elementor_edit_mode": "builder", "_elementor_data": sys.argv[1]}}))
PY
)"
	PAGE_ID="$(p9_create_draft "V03 staging check $(date -u +%Y%m%dT%H%M%SZ)-$$" "" "$META_EXTRA" service)"
fi

p9_mcp_call "$MCP_URL" "$MCP_SESSION" 3 "grenada-wp-control-wordpress-get-page" "$(printf '{"page_id":%s}' "$PAGE_ID")" "$P9_TMP_DIR/page.body" "get-page" service
MODIFIED_GMT="$(p9_json_read "$P9_TMP_DIR/page.body" mcp-get modified_gmt)" || p9_fail "get-page did not return modified_gmt."
WIDGET_ID="${V03_WIDGET_ID:-v03hdg1}"

UPDATE_ARGS="$(printf '{"page_id":%s,"widget_id":"%s","settings_patch":{"title":"V03 Updated"},"expected_modified_gmt":"%s","dry_run":false}' "$PAGE_ID" "$WIDGET_ID" "$MODIFIED_GMT")"
p9_mcp_call "$MCP_URL" "$MCP_SESSION" 4 "grenada-wp-control-elementor-update-widget" "$UPDATE_ARGS" "$P9_TMP_DIR/update.body" "elementor-update-widget" service

CHECKPOINT_ID="$(p9_json_read "$P9_TMP_DIR/update.body" mcp-get checkpoint_id)" || p9_fail "elementor-update-widget did not return checkpoint_id."
CP_TYPE="$(p9_json_read "$P9_TMP_DIR/update.body" mcp-get checkpoint.resource_type)" || p9_fail "elementor-update-widget did not return checkpoint.resource_type."
[[ "$CP_TYPE" == "elementor" ]] || p9_fail "Expected checkpoint.resource_type=elementor, got $CP_TYPE."
echo "PASS: widget updated with checkpoint_id=$CHECKPOINT_ID (resource_type=$CP_TYPE)"

# Dry-run restore by checkpoint_id only to get state_hash
p9_tools_execute "$META_SESSION" 5 "grenada-wp-control/checkpoint-restore" "$(printf '{"checkpoint_id":%s,"dry_run":true}' "$CHECKPOINT_ID")" "$P9_TMP_DIR/restore-dry.body" service
p9_assert_exec_ok "$P9_TMP_DIR/restore-dry.body" "checkpoint-restore dry_run"
RESTORE_STATE_HASH="$(p9_json_read "$P9_TMP_DIR/restore-dry.body" exec-first result.state_hash)" || p9_fail "checkpoint-restore dry_run did not return state_hash."

# Confirmed restore by checkpoint_id only + expected_state_hash from dry_run
p9_tools_execute "$META_SESSION" 6 "grenada-wp-control/checkpoint-restore" "$(printf '{"checkpoint_id":%s,"confirm":true,"expected_state_hash":"%s"}' "$CHECKPOINT_ID" "$RESTORE_STATE_HASH")" "$P9_TMP_DIR/restore.body" service
p9_assert_exec_ok "$P9_TMP_DIR/restore.body" "checkpoint-restore confirm"
APPLIED="$(p9_json_read "$P9_TMP_DIR/restore.body" exec-first result.applied)" || p9_fail "checkpoint-restore did not return applied flag."
[[ "$APPLIED" == "true" ]] || p9_fail "checkpoint-restore returned applied=$APPLIED."
echo "PASS: V03 staging check passed (restored with checkpoint_id=$CHECKPOINT_ID only)"
