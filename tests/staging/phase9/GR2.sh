#!/usr/bin/env bash
# GR2 staging check: add the front page rule in wp-admin, try an MCP write, remove the rule with the password.
# wp-admin does not accept application passwords, so it also needs the account password of an administrator.
#   SITE_URL=... STAGING_HOSTS=... WP_USER=... WP_APP_PASSWORD=... WP_ADMIN_USER=... WP_ADMIN_PASSWORD=... \
#   bash tests/staging/phase9/GR2.sh
# The site must have a static front page and no front page rule. The write is a dry run, so the page cannot change.
# Needs tests/staging/phase9/lib.sh (H02).
set -euo pipefail

: "${WP_ADMIN_USER:?Set WP_ADMIN_USER to a staging administrator}"
: "${WP_ADMIN_PASSWORD:?Set WP_ADMIN_PASSWORD to the account password}"

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
[[ -f "$SCRIPT_DIR/lib.sh" ]] || { echo "FAIL: $SCRIPT_DIR/lib.sh is missing (task H02)." >&2; exit 2; }
# lib.sh refuses any host that is not localhost or listed in STAGING_HOSTS, before anything is sent.
source "$SCRIPT_DIR/lib.sh"

PAGE="$BASE_URL/wp-admin/options-general.php?page=wpcmcp-guardrails"
POST_URL="$BASE_URL/wp-admin/admin-post.php"
JAR="$P9_TMP_DIR/jar"
HTML="$P9_TMP_DIR/guardrails.html"
ADDED=""

get() { "$CURL_BIN" --silent --show-error --cookie "$JAR" --cookie-jar "$JAR" "$@"; }

load_page() {
	local status
	status="$(get --output "$HTML" --write-out '%{http_code}' "$PAGE")"
	[[ "$status" == 200 ]] || p9_fail "The guardrails page returned HTTP $status."
	grep -q 'MCP Guardrails' "$HTML" || p9_fail "The guardrails page is not shown."
	grep -Eqi 'Fatal error|There has been a critical error' "$HTML" && p9_fail "The guardrails page has a PHP error."
	return 0
}

# The value of a hidden field. Every form of the page carries the same nonce and state.
hidden() { grep -oE "name=\"$1\" value=\"[a-f0-9]+\"" "$HTML" | head -n 1 | sed -E 's/.*value="([a-f0-9]+)"/\1/'; }

# Prints the result code of the redirect.
submit() {
	get --output /dev/null --write-out '%{redirect_url}' --data-urlencode 'action=wpcmcp_guardrails' \
		--data-urlencode "_wpnonce=$(hidden _wpnonce)" --data-urlencode "state=$(hidden state)" "$@" "$POST_URL" \
		| sed -E 's/.*wpcmcp_result=([a-z_]+).*/\1/'
}

# The ID of the front page rule that has a remove form.
rule_id() { grep -oE 'name="rule_id" value="[A-Za-z0-9_-]+"' "$HTML" | tail -n 1 | sed -E 's/.*value="([^"]+)"/\1/'; }

# The password goes through stdin, so it does not appear in the process list.
remove_rule() {
	local id="$1"
	printf '%s' "$WP_ADMIN_PASSWORD" | submit --data-urlencode 'op=remove' --data-urlencode "rule_id=$id" --data-urlencode 'password@-'
}

gr2_cleanup() {
	local status=$?
	if [[ -n "$ADDED" ]]; then
		# A subshell, so that a failing page load still reaches p9_cleanup.
		( load_page && [[ "$(remove_rule "$ADDED")" == removed ]] ) || echo "FAIL: remove the front page rule by hand on $PAGE" >&2
	fi
	(exit "$status")
	p9_cleanup
}
trap gr2_cleanup EXIT

printf '%s' "$WP_ADMIN_PASSWORD" | get --cookie 'wordpress_test_cookie=WP%20Cookie%20check' --output /dev/null \
	--data-urlencode "log=$WP_ADMIN_USER" --data-urlencode 'pwd@-' --data 'testcookie=1' "$BASE_URL/wp-login.php"

load_page
result="$(submit --data-urlencode 'op=protect_front')"
# "exists" means that the site already has a front page rule, which this check must not remove.
[[ "$result" == added ]] || p9_fail "Adding the front page rule returned '$result'."
load_page
# Stored rules come after the locked ones, so the last remove form belongs to the new rule.
ADDED="$(rule_id)"
[[ -n "$ADDED" ]] || p9_fail "The new rule has no remove form."
echo "PASS: front page rule added in wp-admin"

META_SESSION="$(p9_initialize "$META_URL" "gr2-meta" service)"
p9_tools_execute "$META_SESSION" 2 "grenada-wp-control/site-context-get" '{}' "$P9_TMP_DIR/context.body" service
FRONT_ID="$(p9_json_read "$P9_TMP_DIR/context.body" exec-first data.front_page_id)" || p9_fail "site-context-get did not return front_page_id."
[[ "$FRONT_ID" =~ ^[1-9][0-9]*$ ]] || p9_fail "The staging site has no static front page."

p9_tools_execute "$META_SESSION" 3 "grenada-wp-control/content-update" "$(printf '{"post_id":%s,"title":"GR2","dry_run":true}' "$FRONT_ID")" "$P9_TMP_DIR/write.body" service yes
grep -q 'wpcmcp_guardrail_blocked' "$P9_TMP_DIR/write.body" || p9_fail "The MCP write was not refused by the guardrail."
echo "PASS: MCP write refused"

load_page
result="$(submit --data-urlencode 'op=remove' --data-urlencode "rule_id=$ADDED" --data-urlencode 'password=not-the-password')"
[[ "$result" == password ]] || p9_fail "A wrong password returned '$result'."
echo "PASS: removal with a wrong password refused"

load_page
result="$(remove_rule "$ADDED")"
[[ "$result" == removed ]] || p9_fail "Removing the rule with the password returned '$result'."
ADDED=""
echo "PASS: rule removed with the password"
echo "PASS: GR2 staging check passed. By hand: open the page with the profile language set to Arabic."
