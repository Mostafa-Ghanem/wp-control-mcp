#!/usr/bin/env bash
# EL2 staging check: add V4 elements to a draft, change them, restore by checkpoint ID, open it in the editor.
# Needs Elementor with the V4 MCP abilities, and the "elementor" profile enabled in Settings > External Ability Profiles.
# Needs: SITE_URL, STAGING_HOSTS, WP_USER, WP_APP_PASSWORD, EL2_SOURCE_ID (a page built with Elementor; it is duplicated
# and not changed). In a terminal it waits, so that you can open the draft before it is deleted.
set -euo pipefail

: "${EL2_SOURCE_ID:?Set EL2_SOURCE_ID to a page that is built with Elementor}"
case "$EL2_SOURCE_ID" in *[!0-9]*) echo "FAIL: EL2_SOURCE_ID must be a number." >&2; exit 2 ;; esac

source "$(cd "$(dirname "$0")" && pwd)/lib.sh"

session="$(p9_initialize "$META_URL" el2)"
draft="$(p9_duplicate_source_draft "$session" "$EL2_SOURCE_ID" 20)"
body="$P9_TMP_DIR/el2.body"

# $1 request ID, $2 ability, $3 arguments as JSON. Bridged writes take confirm beside the arguments.
el2_write() {
	local payload
	payload="$(printf '{"calls":[{"name":"%s","arguments":%s,"confirm":true}]}' "$2" "$3")"
	p9_mcp_call "$META_URL" "$session" "$1" "grenada-wp-control-tools-execute" "$payload" "$body" "$2"
	p9_assert_exec_ok "$body" "$2"
}
read_field() { p9_json_read "$body" exec-first "$1" || p9_fail "the response has no $1."; }

xml='<e-div-block configuration-id=\"el2-box\"><e-heading configuration-id=\"el2-title\"></e-heading></e-div-block>'
el2_write 30 elementor/build-composition "$(printf '{"post_id":%s,"xml_structure":"%s"}' "$draft" "$xml")"
checkpoint="$(read_field data.checkpoint_id)"
count_before="$(read_field data.before.element_count)"
element="$(read_field data.result.root_element_ids.0)"
echo "PASS: built on draft $draft, checkpoint $checkpoint, elements before: $count_before"

el2_write 31 elementor/manage-elements "$(printf '{"post_id":%s,"operations":[{"action":"update","element_id":"%s","style":"padding: 24px;"}]}' "$draft" "$element")"
echo "PASS: changed element $element"

p9_tools_execute "$session" 32 grenada-wp-control/checkpoint-restore "$(printf '{"checkpoint_id":%s,"dry_run":true}' "$checkpoint")" "$body"
p9_assert_exec_ok "$body" "checkpoint-restore dry_run"
hash="$(read_field data.state_hash)"
p9_tools_execute "$session" 33 grenada-wp-control/checkpoint-restore "$(printf '{"checkpoint_id":%s,"confirm":true,"expected_state_hash":"%s"}' "$checkpoint" "$hash")" "$body"
p9_assert_exec_ok "$body" "checkpoint-restore"
count_after="$(read_field data.after.element_count)"
[[ "$count_after" == "$count_before" ]] || p9_fail "after the restore the draft has $count_after elements, not $count_before."
echo "PASS: restored by checkpoint ID, elements: $count_after"

if [ -t 0 ]; then
	read -r -p "Open $BASE_URL/wp-admin/post.php?post=$draft&action=elementor, check that it loads, then press Enter. " _
else
	echo "NOT CHECKED: the editor was not opened (no terminal)."
fi
echo "PASS: EL2 staging check"
