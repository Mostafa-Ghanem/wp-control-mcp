#!/usr/bin/env bash
# EL5 staging check: on a published copy of a page: edit, purge, check without a login, restore, purge, check again.
# Needs: SITE_URL, WP_USER, WP_APP_PASSWORD, STAGING_HOSTS, EL5_SOURCE_ID (a page built with Elementor that uses
# containers; it is only copied). The copy is public while the check runs and is deleted at the end.
set -euo pipefail

: "${EL5_SOURCE_ID:?Set EL5_SOURCE_ID to a page built with Elementor}"
case "$EL5_SOURCE_ID" in *[!0-9]*) echo "FAIL: the ID must be a number." >&2; exit 2 ;; esac

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "$SCRIPT_DIR/lib.sh"

session="$(p9_initialize "$META_URL" "el5-meta" service)"
post_id="$(p9_duplicate_source_draft "$session" "$EL5_SOURCE_ID" 20)"
status="$(p9_http_request POST "$BASE_URL/wp-json/wp/v2/pages/$post_id" "$P9_TMP_DIR/publish.body" "" "" '{"status":"publish"}' service)"
p9_check_http_status "$status" "publish the test page" service
echo "Published test page: $post_id"

marker="el5-marker-$$-$RANDOM"
ops="[{\"op\":\"add\",\"parent_id\":\"document\",\"position\":0,\"element\":{\"type\":\"container\",\"children\":[{\"type\":\"heading\",\"settings\":{\"title\":\"$marker\"}}]}}]"

run() { # request id, ability, extra JSON fields, output file, allow error
	local args
	args="$("$PYTHON" -c 'import json,sys; a=json.loads(sys.argv[1]); print(json.dumps(a))' "$3")"
	p9_tools_execute "$session" "$1" "grenada-wp-control/$2" "$args" "$4" service "${5:-no}"
	[[ "${5:-no}" == yes ]] || p9_assert_exec_ok "$4" "$2 request $1"
}
edit() { run "$1" elementor-edit "{\"post_id\":$post_id,\"operations\":$ops$2}" "$3" "${4:-no}"; }
field() { p9_json_read "$1" exec-first "data.$2" || p9_fail "missing $2"; }

purge() { # request id
	run "$1" cache-purge "{\"post_ids\":[$post_id],\"confirm\":true}" "$P9_TMP_DIR/purge.body" yes
	echo "Purge: $(p9_json_read "$P9_TMP_DIR/purge.body" exec-first || echo 'no result')"
}

page_has_marker() { # url; without a login
	local code
	code="$("$CURL_BIN" --silent --show-error --output "$P9_TMP_DIR/page.html" --write-out '%{http_code}' "$1")"
	[[ "$code" == 200 ]] || p9_fail "the public page returned HTTP $code"
	grep -qF -- "$marker" "$P9_TMP_DIR/page.html"
}

edit 30 ',"dry_run":true' "$P9_TMP_DIR/dry.body"
[[ "$(field "$P9_TMP_DIR/dry.body" live)" == true ]] || p9_fail "the dry run does not say that the page is live"
url="$(field "$P9_TMP_DIR/dry.body" url)"
[[ "$url" == "$BASE_URL/"* ]] || p9_fail "the URL of the page is not on SITE_URL"
hash="$(field "$P9_TMP_DIR/dry.body" state_hash)"
before_count="$(field "$P9_TMP_DIR/dry.body" before.element_count)"
! page_has_marker "$url" || p9_fail "the marker is on the page before the edit"

edit 31 ",\"confirm\":true,\"expected_state_hash\":\"$hash\"" "$P9_TMP_DIR/refused.body" yes
grep -q "wpcmcp_elementor_live_confirmation_required" "$P9_TMP_DIR/refused.body" || p9_fail "a live page was not refused without confirm_live"
echo "PASS: refused without confirm_live"

edit 32 ",\"confirm\":true,\"confirm_live\":true,\"expected_state_hash\":\"$hash\"" "$P9_TMP_DIR/apply.body"
checkpoint="$(field "$P9_TMP_DIR/apply.body" checkpoint_id)"
echo "PASS: applied and rendered; checkpoint $checkpoint; suggested purge: $(p9_json_read "$P9_TMP_DIR/apply.body" exec-first data.cache_purge_suggested || echo none)"

purge 33
page_has_marker "$url" || p9_fail "the change is not visible without a login"
echo "PASS: the change is visible without a login"

run 40 checkpoint-restore "{\"checkpoint_id\":$checkpoint,\"dry_run\":true}" "$P9_TMP_DIR/rdry.body"
run 41 checkpoint-restore "{\"checkpoint_id\":$checkpoint,\"confirm\":true,\"expected_state_hash\":\"$(field "$P9_TMP_DIR/rdry.body" state_hash)\"}" "$P9_TMP_DIR/restore.body"
[[ "$(field "$P9_TMP_DIR/restore.body" after.element_count)" == "$before_count" ]] || p9_fail "the element count after the restore is wrong"

purge 42
! page_has_marker "$url" || p9_fail "the marker is still visible after the restore"
echo "PASS: EL5 staging check completed"
