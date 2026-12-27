#!/usr/bin/env bash
# AD3 staging check: give and take back wpcmcp_view_audit in wp-admin, with an MCP call before and after.
# The acting administrator gives it to their own account, so that one Application Password shows the effect.
# wp-admin does not accept application passwords, so it needs the account password too.
#   SITE_URL=... STAGING_HOSTS=... WP_USER=... WP_APP_PASSWORD=... WP_ADMIN_USER=... WP_ADMIN_PASSWORD=... \
#   WP_ADMIN_APP_PASSWORD=... bash tests/staging/phase9/AD3.sh
# The administrator must not have the capability before, neither directly nor from a role.
# Needs tests/staging/phase9/lib.sh (H02).
set -euo pipefail

: "${WP_ADMIN_USER:?Set WP_ADMIN_USER to a staging administrator}"
: "${WP_ADMIN_PASSWORD:?Set WP_ADMIN_PASSWORD to the account password}"
: "${WP_ADMIN_APP_PASSWORD:?Set WP_ADMIN_APP_PASSWORD to an Application Password of the same user}"

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
[[ -f "$SCRIPT_DIR/lib.sh" ]] || { echo "FAIL: $SCRIPT_DIR/lib.sh is missing (task H02)." >&2; exit 2; }
# lib.sh refuses any host that is not localhost or listed in STAGING_HOSTS, before anything is sent.
source "$SCRIPT_DIR/lib.sh"

PAGE="$BASE_URL/wp-admin/options-general.php?page=wpcmcp-capabilities"
POST_URL="$BASE_URL/wp-admin/admin-post.php"
CAP="wpcmcp_view_audit"
JAR="$P9_TMP_DIR/jar"
HTML="$P9_TMP_DIR/capabilities.html"
GRANTED=""

get() { "$CURL_BIN" --silent --show-error --cookie "$JAR" --cookie-jar "$JAR" "$@"; }

load_page() {
	local status
	status="$(get --output "$HTML" --write-out '%{http_code}' "$PAGE")"
	[[ "$status" == 200 ]] || p9_fail "The capabilities page returned HTTP $status."
	grep -q 'MCP Capabilities' "$HTML" || p9_fail "The capabilities page is not shown."
	grep -Eqi 'Fatal error|There has been a critical error' "$HTML" && p9_fail "The capabilities page has a PHP error."
	return 0
}

# change <grant|revoke> <password>. The password goes through stdin, so it is not in the process list. Prints the result code.
change() {
	local op="$1" password="$2" nonce
	load_page
	nonce="$(grep -oE 'name="_wpnonce" value="[a-f0-9]+"' "$HTML" | head -n 1 | sed -E 's/.*value="([a-f0-9]+)"/\1/')"
	printf '%s' "$password" | get --output /dev/null --write-out '%{redirect_url}' \
		--data-urlencode 'action=wpcmcp_capabilities' --data-urlencode "_wpnonce=$nonce" \
		--data-urlencode "op=$op" --data-urlencode "capability=$CAP" --data-urlencode "user_id=$USER_ID" \
		--data-urlencode "confirm=$op:$CAP:$USER_ID" --data-urlencode 'password@-' "$POST_URL" \
		| sed -E 's/.*wpcmcp_result=([a-z_]+).*/\1/'
}

# Prints "ok" or what the meta tool answered for audit-list, called as the administrator.
audit_call() {
	local file="$P9_TMP_DIR/audit-$1.body"
	p9_tools_execute "$META_SESSION" "$1" "grenada-wp-control/audit-list" '{"per_page":20}' "$file" admin yes
	p9_json_read "$file" exec-first status || echo "no-result"
}

ad3_cleanup() {
	local status=$?
	if [[ -n "$GRANTED" ]]; then
		# A subshell, so that a failure still reaches p9_cleanup.
		( [[ "$(change revoke "$WP_ADMIN_PASSWORD")" == revoked* ]] ) || echo "FAIL: take $CAP back by hand on $PAGE" >&2
	fi
	(exit "$status")
	p9_cleanup
}
trap ad3_cleanup EXIT

p9_get_wp_rest '/wp-json/wp/v2/users/me' "$P9_TMP_DIR/me.body" admin >/dev/null
USER_ID="$(p9_json_read "$P9_TMP_DIR/me.body" raw-get id)" || p9_fail "Could not read the administrator's user ID."

printf '%s' "$WP_ADMIN_PASSWORD" | get --cookie 'wordpress_test_cookie=WP%20Cookie%20check' --output /dev/null \
	--data-urlencode "log=$WP_ADMIN_USER" --data-urlencode 'pwd@-' --data 'testcookie=1' "$BASE_URL/wp-login.php"

META_SESSION="$(p9_initialize "$META_URL" "ad3-meta" admin)"
load_page
grep -q "value=\"grant:$CAP:$USER_ID\"" "$HTML" || p9_fail "The page offers no grant of $CAP for user $USER_ID (already held, from a role, or not an administrator)."

[[ "$(audit_call 2)" != ok ]] || p9_fail "audit-list works before the grant."
echo "PASS: MCP audit-list refused before the grant"

result="$(change grant 'not-the-password')"
[[ "$result" == password ]] || p9_fail "A wrong password returned '$result'."
echo "PASS: grant with a wrong password refused"

GRANTED=1
result="$(change grant "$WP_ADMIN_PASSWORD")"
[[ "$result" == granted ]] || p9_fail "The grant returned '$result'."
echo "PASS: $CAP given in wp-admin, both emails handed to the mailer"

[[ "$(audit_call 3)" == ok ]] || p9_fail "audit-list does not work after the grant."
grep -q 'grant_capability' "$P9_TMP_DIR/audit-3.body" || p9_fail "The audit log has no grant_capability entry."
echo "PASS: the same Application Password reads the audit log at once, with the grant entry"

result="$(change revoke "$WP_ADMIN_PASSWORD")"
[[ "$result" == revoked ]] || p9_fail "The removal returned '$result'."
GRANTED=""
echo "PASS: $CAP taken back"

[[ "$(audit_call 4)" != ok ]] || p9_fail "audit-list still works after the removal."
echo "PASS: MCP audit-list refused after the removal"
echo "By hand: check the two emails for each change, the entries under Tools > MCP Audit Log, and the page in Arabic."
