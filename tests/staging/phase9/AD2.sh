#!/usr/bin/env bash
# AD2 staging check: the audit log page and its CSV export on a real site. Read-only.
# wp-admin does not accept application passwords, so this logs in with an account password.
#   SITE_URL=... WP_ADMIN_USER=... WP_ADMIN_PASSWORD=... STAGING_HOSTS=... bash tests/staging/phase9/AD2.sh
set -euo pipefail

: "${SITE_URL:?Set SITE_URL to the staging WordPress URL}"
: "${WP_ADMIN_USER:?Set WP_ADMIN_USER to a staging user with manage_options or wpcmcp_view_audit}"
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

PAGE="$BASE/wp-admin/tools.php?page=wpcmcp-audit-log"
for tab in writes checkpoints; do
	status="$(get --output "$TMP/$tab.html" --write-out '%{http_code}' "$PAGE&tab=$tab")"
	[ "$status" = 200 ] || fail "$tab tab returned HTTP $status"
	grep -q 'MCP Audit Log' "$TMP/$tab.html" || fail "$tab tab does not show the page"
	grep -Eqi 'Fatal error|There has been a critical error' "$TMP/$tab.html" && fail "$tab tab has a PHP error"
	echo "PASS: $tab tab"
done

status="$(get --output "$TMP/refused" --write-out '%{http_code}' "$BASE/wp-admin/admin-post.php?action=wpcmcp_audit_export")"
[ "$status" = 403 ] || fail "export without a nonce returned HTTP $status"
echo "PASS: export without a nonce is refused"

nonce="$(grep -oE 'name="_wpnonce" value="[a-f0-9]+"' "$TMP/writes.html" | head -n 1 | sed -E 's/.*value="([a-f0-9]+)"/\1/')"
[ -n "$nonce" ] || fail "no export nonce on the writes tab"
get --dump-header "$TMP/headers" --output "$TMP/audit.csv" "$BASE/wp-admin/admin-post.php?action=wpcmcp_audit_export&_wpnonce=$nonce"
for header in '^content-type: text/csv' '^content-disposition: attachment' '^x-content-type-options: nosniff' '^cache-control: .*no-store'; do
	grep -qi "$header" "$TMP/headers" || fail "export header missing: $header"
done
head -n 1 "$TMP/audit.csv" | grep -q '"time","user","ability"' || fail "export has no header row"
echo "PASS: CSV export ($(($(wc -l < "$TMP/audit.csv") - 1)) lines of data)"

echo "By hand: open both tabs with the profile language set to Arabic and to English, and open a CSV export in a spreadsheet."
