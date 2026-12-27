#!/usr/bin/env bash
# EL4 staging check: build 30 elements with an uploaded image on a throwaway copy, run elementor-preview-check,
# save in the editor by hand, edit again, then restore the first checkpoint. Run it in a terminal: it waits for you.
# Needs: SITE_URL, WP_USER, WP_APP_PASSWORD, STAGING_HOSTS, EL4_SOURCE_ID (a published or draft page built with
# Elementor that uses containers; it is only copied), EL4_IMAGE_ID and EL4_IMAGE_URL (an uploaded image).
set -euo pipefail

: "${EL4_SOURCE_ID:?Set EL4_SOURCE_ID to a page built with Elementor}"
: "${EL4_IMAGE_ID:?Set EL4_IMAGE_ID to an uploaded image}"
: "${EL4_IMAGE_URL:?Set EL4_IMAGE_URL to the URL of that image}"
case "$EL4_SOURCE_ID$EL4_IMAGE_ID" in *[!0-9]*) echo "FAIL: the IDs must be numbers." >&2; exit 2 ;; esac
[ -t 0 ] || { echo "FAIL: run this in a terminal; it waits for a manual edit." >&2; exit 2; }

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "$SCRIPT_DIR/lib.sh"

session="$(p9_initialize "$META_URL" "el4-meta" service)"
post_id="$(p9_duplicate_source_draft "$session" "$EL4_SOURCE_ID" 20)"
echo "Draft copy: $post_id"

# 1 container, 28 headings and 1 image: 30 new elements.
ops="$("$PYTHON" - "$EL4_IMAGE_ID" "$EL4_IMAGE_URL" <<'PY'
import json, sys
ops = [{"op": "add", "parent_id": "document", "position": 0, "element": {"type": "container", "ref": "root"}}]
for i in range(28):
    ops.append({"op": "add", "parent_id": "@root", "position": i, "element": {"type": "heading", "settings": {"title": "عنوان \"%d\" \\ x" % i}}})
ops.append({"op": "add", "parent_id": "@root", "position": 28, "element": {"type": "image", "ref": "img", "settings": {"image": {"id": int(sys.argv[1]), "url": sys.argv[2]}}}})
print(json.dumps(ops))
PY
)"

edit() { # request id, extra JSON fields, operations, output file
	local args
	args="$("$PYTHON" -c 'import json,sys; a={"post_id":int(sys.argv[1]),"operations":json.loads(sys.argv[3])}; a.update(json.loads(sys.argv[2])); print(json.dumps(a))' "$post_id" "$2" "$3")"
	p9_tools_execute "$session" "$1" "grenada-wp-control/elementor-edit" "$args" "$4" service
	p9_assert_exec_ok "$4" "elementor-edit request $1"
}
field() { p9_json_read "$1" exec-first "data.$2" || p9_fail "missing $2"; }

edit 30 '{"dry_run":true}' "$ops" "$P9_TMP_DIR/dry.body"
edit 31 "{\"confirm\":true,\"expected_state_hash\":\"$(field "$P9_TMP_DIR/dry.body" state_hash)\"}" "$ops" "$P9_TMP_DIR/apply.body"
checkpoint="$(field "$P9_TMP_DIR/apply.body" checkpoint_id)"
before_count="$(field "$P9_TMP_DIR/dry.body" before.element_count)"
echo "PASS: built; elements $(field "$P9_TMP_DIR/apply.body" element_count), checkpoint $checkpoint"

p9_tools_execute "$session" 32 "grenada-wp-control/elementor-preview-check" "{\"post_id\":$post_id}" "$P9_TMP_DIR/preview.body" service yes
echo "Preview check: $(p9_json_read "$P9_TMP_DIR/preview.body" exec-first || echo 'SKIPPED: not available')"

read -r -p "Open draft $post_id in the Elementor editor, check it, save, close the editor, then press Enter. " _
sleep 150 # The editor lock lasts this long.

second='[{"op":"add","parent_id":"document","position":0,"element":{"type":"container","children":[{"type":"heading","settings":{"title":"after the editor save"}}]}}]'
edit 40 '{"dry_run":true}' "$second" "$P9_TMP_DIR/dry2.body"
edit 41 "{\"confirm\":true,\"expected_state_hash\":\"$(field "$P9_TMP_DIR/dry2.body" state_hash)\"}" "$second" "$P9_TMP_DIR/apply2.body"
echo "PASS: edited again after the editor save"

p9_tools_execute "$session" 50 "grenada-wp-control/checkpoint-restore" "{\"checkpoint_id\":$checkpoint,\"dry_run\":true}" "$P9_TMP_DIR/rdry.body" service
p9_assert_exec_ok "$P9_TMP_DIR/rdry.body" "checkpoint-restore dry run"
p9_tools_execute "$session" 51 "grenada-wp-control/checkpoint-restore" "{\"checkpoint_id\":$checkpoint,\"confirm\":true,\"expected_state_hash\":\"$(field "$P9_TMP_DIR/rdry.body" state_hash)\"}" "$P9_TMP_DIR/restore.body" service
p9_assert_exec_ok "$P9_TMP_DIR/restore.body" "checkpoint-restore"
restored_count="$(field "$P9_TMP_DIR/restore.body" after.element_count)"
[[ "$restored_count" == "$before_count" ]] || p9_fail "element count after restore is $restored_count, expected $before_count"
echo "PASS: EL4 staging check completed (restore verified by checkpoint-restore)"
