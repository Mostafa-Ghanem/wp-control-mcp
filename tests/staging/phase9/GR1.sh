#!/usr/bin/env bash
# GR1 staging check: a front page rule refuses six tools and one bridged Elementor write, and the page stays the same.
#
# No ability can set a rule. Before the run, the site owner adds it to wp-config.php on the staging site:
#   define( 'WPCMCP_GUARDRAILS', '[{"id":"gr1-staging","type":"front_page","note":"GR1 staging check"}]' );
# and enables the Elementor provider under Settings > External Ability Profiles. Remove the line after the run.
#
# Every write uses a stale version or dry_run, so a broken guardrail cannot change the page.
# Needs tests/staging/phase9/lib.sh (H02).
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
[[ -f "$SCRIPT_DIR/lib.sh" ]] || { echo "FAIL: $SCRIPT_DIR/lib.sh is missing (task H02)." >&2; exit 2; }
source "$SCRIPT_DIR/lib.sh"

META_SESSION="$(p9_initialize "$META_URL" "gr1-meta" service)"

p9_tools_execute "$META_SESSION" 2 "grenada-wp-control/guardrail-list" '{}' "$P9_TMP_DIR/list.body" service
p9_assert_exec_ok "$P9_TMP_DIR/list.body" "guardrail-list"
RULE_TYPE="$(p9_json_read "$P9_TMP_DIR/list.body" exec-first data.rules.0.type)" || p9_fail "No guardrail rule is set; see the header of this script."
[[ "$RULE_TYPE" == "front_page" ]] || p9_fail "The first rule must be the front_page rule, got $RULE_TYPE."

p9_tools_execute "$META_SESSION" 3 "grenada-wp-control/site-context-get" '{}' "$P9_TMP_DIR/context.body" service
FRONT_ID="$(p9_json_read "$P9_TMP_DIR/context.body" exec-first data.front_page_id)" || p9_fail "site-context-get did not return front_page_id."
[[ "$FRONT_ID" =~ ^[1-9][0-9]*$ ]] || p9_fail "The staging site has no static front page."

page_hash() {
	local body="$P9_TMP_DIR/page-$1.body"
	p9_tools_execute "$META_SESSION" "$1" "grenada-wp-control/wordpress-get-page" "$(printf '{"page_id":%s}' "$FRONT_ID")" "$body" service
	p9_assert_exec_ok "$body" "wordpress-get-page"
	p9_json_read "$body" exec-first data | "$PYTHON" -c 'import hashlib,sys; print(hashlib.sha256(sys.stdin.buffer.read()).hexdigest())'
}

expect_blocked() {
	local request_id="$1" name="$2" arguments="$3" body="$P9_TMP_DIR/blocked-$1.body" payload code
	payload="$("$PYTHON" -c 'import json,sys; print(json.dumps({"calls":[{"name":sys.argv[1],"arguments":json.loads(sys.argv[2]),"confirm":True}]}))' "$name" "$arguments")"
	p9_mcp_call "$META_URL" "$META_SESSION" "$request_id" "grenada-wp-control-tools-execute" "$payload" "$body" "tools-execute $name" service yes
	code="$(p9_json_read "$body" exec-first error.code)" || p9_fail "$name was not refused."
	[[ "$code" == "wpcmcp_guardrail_blocked" ]] || p9_fail "$name returned $code instead of wpcmcp_guardrail_blocked."
	echo "PASS: $name refused"
}

BEFORE="$(page_hash 4)"
STALE='1970-01-01 00:00:00'
expect_blocked 10 "grenada-wp-control/wordpress-update-page" "$(printf '{"page_id":%s,"title":"GR1","expected_modified_gmt":"%s","confirm_live":true}' "$FRONT_ID" "$STALE")"
expect_blocked 11 "grenada-wp-control/content-update" "$(printf '{"post_id":%s,"title":"GR1","dry_run":true}' "$FRONT_ID")"
expect_blocked 12 "grenada-wp-control/elementor-update-widget" "$(printf '{"page_id":%s,"widget_id":"gr1none","settings_patch":{"title":"GR1"},"expected_modified_gmt":"%s","dry_run":true}' "$FRONT_ID" "$STALE")"
expect_blocked 13 "grenada-wp-control/content-set-status" "$(printf '{"post_id":%s,"status":"draft","dry_run":true}' "$FRONT_ID")"
expect_blocked 14 "grenada-wp-control/seo-update-meta" "$(printf '{"page_id":%s,"title":"GR1","confirm":true,"expected_modified_gmt":"%s","expected_seo_hash":"%064d"}' "$FRONT_ID" "$STALE" 0)"
expect_blocked 15 "grenada-wp-control/wordpress-trash-page" "$(printf '{"page_id":%s,"confirm":true,"expected_modified_gmt":"%s"}' "$FRONT_ID" "$STALE")"
expect_blocked 16 "elementor/manage-site-parts" "$(printf '{"operations":[{"action":"update","post_id":%s,"conditions":[]}]}' "$FRONT_ID")"

AFTER="$(page_hash 20)"
[[ "$BEFORE" == "$AFTER" ]] || p9_fail "The front page changed: $BEFORE -> $AFTER."
echo "PASS: front page unchanged ($AFTER)"
echo "PASS: GR1 staging check passed. Now remove WPCMCP_GUARDRAILS from wp-config.php."
