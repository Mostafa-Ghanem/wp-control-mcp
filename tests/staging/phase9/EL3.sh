#!/usr/bin/env bash
# EL3 staging check: create one Elementor draft page per template, verify meta/URLs/starter/conflict,
# and clean up all created drafts via lib.sh trap.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "$SCRIPT_DIR/lib.sh"

META_SESSION="$(p9_initialize "$META_URL" "el3-meta" service)"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)-$$"
REQ=10

create_for_template() {
	local tpl="$1" starter="$2" hide="$3"
	local title="EL3 staging ${tpl} ${STAMP}"
	local dry_file="$P9_TMP_DIR/el3-dry-${tpl}.body"
	local apply_file="$P9_TMP_DIR/el3-apply-${tpl}.body"
	local rest_file="$P9_TMP_DIR/el3-rest-${tpl}.body"
	local args="" state_hash="" page_id="" returned_tpl="" editor_url="" doc_hash=""

	args="$("$PYTHON" - "$title" "$tpl" "$starter" "$hide" <<'PY'
import json, sys
print(json.dumps({
    "title": sys.argv[1],
    "template": sys.argv[2],
    "starter": sys.argv[3],
    "hide_title": sys.argv[4] == "true",
    "dry_run": True,
}))
PY
)"
	p9_tools_execute "$META_SESSION" "$REQ" "grenada-wp-control/elementor-page-create" "$args" "$dry_file" service
	REQ=$((REQ + 1))
	p9_assert_exec_ok "$dry_file" "elementor-page-create dry_run ($tpl)"
	state_hash="$(p9_json_read "$dry_file" exec-first data.state_hash)" || p9_fail "dry_run ($tpl) missing state_hash."

	args="$("$PYTHON" - "$title" "$tpl" "$starter" "$hide" "$state_hash" <<'PY'
import json, sys
print(json.dumps({
    "title": sys.argv[1],
    "template": sys.argv[2],
    "starter": sys.argv[3],
    "hide_title": sys.argv[4] == "true",
    "confirm": True,
    "expected_state_hash": sys.argv[5],
}))
PY
)"
	p9_tools_execute "$META_SESSION" "$REQ" "grenada-wp-control/elementor-page-create" "$args" "$apply_file" service
	REQ=$((REQ + 1))
	p9_assert_exec_ok "$apply_file" "elementor-page-create confirm ($tpl)"

	page_id="$(p9_json_read "$apply_file" exec-first data.page_id)" || p9_fail "confirm ($tpl) missing page_id."
	[[ "$page_id" =~ ^[0-9]+$ && "$page_id" -gt 0 ]] || p9_fail "confirm ($tpl) returned invalid page_id '$page_id'."
	p9_register_draft "$page_id"

	returned_tpl="$(p9_json_read "$apply_file" exec-first data.template)" || p9_fail "confirm ($tpl) missing template."
	[[ "$returned_tpl" == "$tpl" ]] || p9_fail "confirm ($tpl) returned template '$returned_tpl'."
	editor_url="$(p9_json_read "$apply_file" exec-first data.elementor_editor_url)" || p9_fail "confirm ($tpl) missing elementor_editor_url."
	doc_hash="$(p9_json_read "$apply_file" exec-first data.state_hash)" || p9_fail "confirm ($tpl) missing document state_hash."
	[[ -n "$doc_hash" && "$doc_hash" != "$state_hash" ]] || p9_fail "confirm ($tpl) did not return a document state_hash."

	local status=""
	status="$(p9_get_wp_rest "/wp-json/wp/v2/pages/${page_id}?context=edit" "$rest_file" service)"
	p9_check_http_status "$status" "GET draft page $page_id" service
	local wp_status=""
	wp_status="$(p9_json_read "$rest_file" raw-get status)" || p9_fail "REST read for $page_id missing status."
	[[ "$wp_status" == "draft" ]] || p9_fail "Page $page_id status is '$wp_status', expected 'draft'."

	echo "PASS: created draft $page_id for template=$tpl starter=$starter hide_title=$hide editor=$editor_url"
}

create_for_template "default" "none" "false"
create_for_template "elementor_theme" "none" "true"
create_for_template "elementor_header_footer" "container" "false"
create_for_template "elementor_canvas" "container" "true"

# Verify duplicate title with stale dry_run hash returns wpcmcp_edit_conflict.
CONFLICT_TITLE="EL3 conflict ${STAMP}"
p9_tools_execute "$META_SESSION" "$REQ" "grenada-wp-control/elementor-page-create" "$(printf '{"title":"%s","dry_run":true}' "$CONFLICT_TITLE")" "$P9_TMP_DIR/conflict-dry.body" service
REQ=$((REQ + 1))
p9_assert_exec_ok "$P9_TMP_DIR/conflict-dry.body" "conflict dry_run"
OLD_HASH="$(p9_json_read "$P9_TMP_DIR/conflict-dry.body" exec-first data.state_hash)"

p9_tools_execute "$META_SESSION" "$REQ" "grenada-wp-control/elementor-page-create" "$(printf '{"title":"%s","confirm":true,"expected_state_hash":"%s"}' "$CONFLICT_TITLE" "$OLD_HASH")" "$P9_TMP_DIR/conflict-first.body" service
REQ=$((REQ + 1))
p9_assert_exec_ok "$P9_TMP_DIR/conflict-first.body" "conflict first create"
CONFLICT_ID="$(p9_json_read "$P9_TMP_DIR/conflict-first.body" exec-first data.page_id)"
p9_register_draft "$CONFLICT_ID"

p9_tools_execute "$META_SESSION" "$REQ" "grenada-wp-control/elementor-page-create" "$(printf '{"title":"%s","confirm":true,"expected_state_hash":"%s"}' "$CONFLICT_TITLE" "$OLD_HASH")" "$P9_TMP_DIR/conflict-second.body" service yes
ERR_CODE="$(p9_json_read "$P9_TMP_DIR/conflict-second.body" exec-first error.code)" || p9_fail "Expected wpcmcp_edit_conflict on stale hash."
[[ "$ERR_CODE" == "wpcmcp_edit_conflict" ]] || p9_fail "Expected wpcmcp_edit_conflict, got '$ERR_CODE'."
echo "PASS: stale hash returned wpcmcp_edit_conflict"

echo "PASS: EL3 staging check passed"
