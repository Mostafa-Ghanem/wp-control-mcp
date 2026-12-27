#!/usr/bin/env bash
# C04 staging check: wordpress-update-page refuses content on an Elementor page with wpcmcp_use_elementor_tools
# while still allowing title updates and normal non-Elementor page content updates.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "$SCRIPT_DIR/lib.sh"

MCP_SESSION="$(p9_initialize "$MCP_URL" "c04-mcp" service)"
META_SESSION="$(p9_initialize "$META_URL" "c04-meta" service)"

# 1. Normal draft page: content update still succeeds.
NORMAL_ID="$(p9_create_draft "C04 normal draft $(date -u +%Y%m%dT%H%M%SZ)-$$" "Initial body" "{}" service)"
p9_mcp_call "$MCP_URL" "$MCP_SESSION" 2 "grenada-wp-control-wordpress-get-page" "$(printf '{"page_id":%s}' "$NORMAL_ID")" "$P9_TMP_DIR/normal-read.body" "get normal draft" service
NORMAL_MOD="$(p9_json_read "$P9_TMP_DIR/normal-read.body" mcp-get modified_gmt)" || p9_fail "get-page did not return modified_gmt for normal draft."

UPDATE_NORMAL="$(printf '{"page_id":%s,"content":"Updated body","expected_modified_gmt":"%s"}' "$NORMAL_ID" "$NORMAL_MOD")"
p9_mcp_call "$MCP_URL" "$MCP_SESSION" 3 "grenada-wp-control-wordpress-update-page" "$UPDATE_NORMAL" "$P9_TMP_DIR/normal-update.body" "update normal draft" service
echo "PASS: normal draft content update succeeded"

# 2. Elementor draft page: content update refused with wpcmcp_use_elementor_tools; title-only update succeeds.
if [[ -n "${C04_SOURCE_PAGE_ID:-}" ]]; then
	p9_tools_execute "$META_SESSION" 4 "grenada-wp-control/page-duplicate" "$(printf '{"page_id":%s,"confirm":true}' "$C04_SOURCE_PAGE_ID")" "$P9_TMP_DIR/dup.body" service
	p9_assert_exec_ok "$P9_TMP_DIR/dup.body" "page-duplicate"
	EL_ID="$(p9_json_read "$P9_TMP_DIR/dup.body" exec-first result.page.id)" || p9_fail "page-duplicate did not return a draft ID."
	p9_register_draft "$EL_ID"
else
	META_EXTRA='{"meta":{"_elementor_edit_mode":"builder","_elementor_data":"[{\"id\":\"c04sec\",\"elType\":\"section\",\"settings\":{},\"elements\":[]}]"}}'
	EL_ID="$(p9_create_draft "C04 elementor draft $(date -u +%Y%m%dT%H%M%SZ)-$$" "" "$META_EXTRA" service)"
fi

p9_mcp_call "$MCP_URL" "$MCP_SESSION" 5 "grenada-wp-control-wordpress-get-page" "$(printf '{"page_id":%s}' "$EL_ID")" "$P9_TMP_DIR/el-read.body" "get elementor draft" service
EL_MOD="$(p9_json_read "$P9_TMP_DIR/el-read.body" mcp-get modified_gmt)" || p9_fail "get-page did not return modified_gmt for Elementor draft."

REFUSED_ARGS="$(printf '{"page_id":%s,"content":"Should be refused","expected_modified_gmt":"%s"}' "$EL_ID" "$EL_MOD")"
p9_tools_execute "$META_SESSION" 6 "grenada-wp-control/wordpress-update-page" "$REFUSED_ARGS" "$P9_TMP_DIR/el-refused.body" service yes
ERR_CODE="$(p9_json_read "$P9_TMP_DIR/el-refused.body" exec-first error.code)" || p9_fail "Expected wpcmcp_use_elementor_tools error on Elementor page content update."
[[ "$ERR_CODE" == "wpcmcp_use_elementor_tools" ]] || p9_fail "Expected wpcmcp_use_elementor_tools, got $ERR_CODE."
echo "PASS: Elementor draft content update refused with wpcmcp_use_elementor_tools"

TITLE_ARGS="$(printf '{"page_id":%s,"title":"C04 title updated","expected_modified_gmt":"%s"}' "$EL_ID" "$EL_MOD")"
p9_mcp_call "$MCP_URL" "$MCP_SESSION" 7 "grenada-wp-control-wordpress-update-page" "$TITLE_ARGS" "$P9_TMP_DIR/el-title.body" "update elementor draft title" service
echo "PASS: C04 staging check passed"
