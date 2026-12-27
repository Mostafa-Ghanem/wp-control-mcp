#!/usr/bin/env bash
# AD1 staging check: Settings > MCP Setup page, live loopback check, and Site Health on a real site. Read-only.
# wp-admin does not accept application passwords, so this logs in with an account password.
#   SITE_URL=... WP_ADMIN_USER=... WP_ADMIN_PASSWORD=... STAGING_HOSTS=... bash tests/staging/phase9/AD1.sh
set -euo pipefail

: "${SITE_URL:?Set SITE_URL to the staging WordPress URL}"
: "${WP_ADMIN_USER:?Set WP_ADMIN_USER to a staging administrator with manage_options}"
: "${WP_ADMIN_PASSWORD:?Set WP_ADMIN_PASSWORD to the account password}"
PYTHON="${PYTHON:-python3}"
CURL_BIN="${CURL_BIN:-curl}"

if ! "$PYTHON" - "$SITE_URL" "${STAGING_HOSTS:-}" <<'PY'
import re, sys
from urllib.parse import urlsplit
url = urlsplit(sys.argv[1])
host = (url.hostname or "").lower()
allowed = {"localhost", "127.0.0.1"} | {h.lower() for h in re.split(r"[\s,]+", sys.argv[2].strip()) if h}
sys.exit(0 if url.scheme in ("http", "https") and not url.username and host in allowed else 1)
PY
then
	echo "FAIL: SITE_URL host is not localhost, 127.0.0.1, or an exact hostname in STAGING_HOSTS." >&2
	exit 2
fi

BASE="${SITE_URL%/}"
TMP="$(mktemp -d)"
trap 'rm -rf -- "$TMP"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }
get() { "$CURL_BIN" --silent --show-error --cookie "$TMP/jar" --cookie-jar "$TMP/jar" "$@"; }

# The password goes through stdin, so it does not appear in the process list.
printf '%s' "$WP_ADMIN_PASSWORD" | get --cookie 'wordpress_test_cookie=WP%20Cookie%20check' --output /dev/null \
	--data-urlencode "log=$WP_ADMIN_USER" --data-urlencode 'pwd@-' --data 'testcookie=1' "$BASE/wp-login.php"

PAGE="$BASE/wp-admin/options-general.php?page=wpcmcp-setup"
status="$(get --output "$TMP/setup.html" --write-out '%{http_code}' "$PAGE")"
[ "$status" = 200 ] || fail "MCP Setup page returned HTTP $status"
grep -q 'MCP Setup' "$TMP/setup.html" || fail "MCP Setup page title missing"
grep -q 'wp-control-mcp/meta' "$TMP/setup.html" || fail "/meta endpoint URL missing"
grep -q 'wp-control-mcp/mcp' "$TMP/setup.html" || fail "/mcp endpoint URL missing"
grep -q 'site-context-get' "$TMP/setup.html" || fail "first call example missing"
grep -Eqi 'Fatal error|There has been a critical error' "$TMP/setup.html" && fail "MCP Setup page has a PHP error"
echo "PASS: Settings > MCP Setup page renders"

# Posting without a nonce must not run the live check.
status="$(get --output "$TMP/nononce.html" --write-out '%{http_code}' --data 'wpcmcp_live_check=1' "$PAGE")"
[ "$status" = 200 ] || fail "live check without nonce returned HTTP $status"
grep -q 'could not be verified' "$TMP/nononce.html" || fail "missing nonce warning not shown"
echo "PASS: live check without nonce is refused"

nonce="$(grep -oE 'name="_wpnonce" value="[a-f0-9]+"' "$TMP/setup.html" | head -n 1 | sed -E 's/.*value="([a-f0-9]+)"/\1/')"
[ -n "$nonce" ] || fail "no live check nonce found on the setup page"
status="$(get --output "$TMP/live.html" --write-out '%{http_code}' --data "wpcmcp_live_check=1&_wpnonce=$nonce" "$PAGE")"
[ "$status" = 200 ] || fail "live check POST returned HTTP $status"
grep -q 'Live check: /mcp endpoint' "$TMP/live.html" || fail "live /mcp result missing"
grep -q 'Live check: /meta endpoint' "$TMP/live.html" || fail "live /meta result missing"
grep -q 'Live check: OAuth metadata' "$TMP/live.html" || fail "live OAuth metadata result missing"
grep -Eqi 'Fatal error|There has been a critical error' "$TMP/live.html" && fail "live check page has a PHP error"
echo "PASS: live endpoint check runs with nonce"

echo "By hand: open Tools > Site Health to confirm the Grenada WP Control MCP Setup test appears, and follow the 4-step guide with a fresh MCP client."
