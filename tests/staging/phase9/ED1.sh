#!/usr/bin/env bash
# ED1 staging check: take the state of a draft, change it by hand in the editor, restore, compare hashes.
# ED1 has no abilities, so this runs PHP on the staging server with WP-CLI.
# Needs: STAGING_HOSTS, WP_PATH (the staging WordPress), WP_USER (service user), ED1_POST_ID (a draft that uses
# containers, a repeater such as an icon list, and a global color). Run it in a terminal: it waits for your edit.
set -euo pipefail

: "${STAGING_HOSTS:?Set STAGING_HOSTS to the allowed staging hostnames}"
: "${WP_PATH:?Set WP_PATH to the staging WordPress directory}"
: "${WP_USER:?Set WP_USER to the service user}"
: "${ED1_POST_ID:?Set ED1_POST_ID to a draft built with Elementor}"
case "$ED1_POST_ID" in *[!0-9]*) echo "FAIL: ED1_POST_ID must be a number." >&2; exit 2 ;; esac
WP="${WP_BIN:-wp}"

# The host check comes before anything else runs on the site.
host="$("$WP" --path="$WP_PATH" option get home | sed -E 's#^[a-z]+://([^/:]+).*#\1#' | tr '[:upper:]' '[:lower:]')"
allowed=' '"$(printf '%s' "$STAGING_HOSTS" | tr ',[:upper:]' ' [:lower:]')"' '
case "$allowed" in *" $host "*) ;; *) echo "FAIL: the site host is not in STAGING_HOSTS." >&2; exit 2 ;; esac
[ -t 0 ] || { echo "FAIL: run this in a terminal; it waits for a manual edit." >&2; exit 2; }

run() { "$WP" --path="$WP_PATH" --user="$WP_USER" eval "$1"; }
fatal='if ( is_wp_error( $s ) ) { WP_CLI::error( $s->get_error_code() ); }'

out="$(run "\$s = WPCMCP_Elementor_Document::state( $ED1_POST_ID ); $fatal
if ( 'draft' !== \$s['status'] ) { WP_CLI::error( 'not a draft' ); }
\$cp = WPCMCP_State_Checkpoint::create( 'elementor_document', '$ED1_POST_ID', 'ed1-staging', \$s ); if ( is_wp_error( \$cp ) ) { WP_CLI::error( \$cp->get_error_code() ); }
\$v = \$s; unset( \$v['modified_gmt'] ); echo \$cp . ' ' . WPCMCP_Guard::state_hash( \$v );")"
read -r checkpoint before <<<"$out"
echo "Checkpoint $checkpoint, hash before: $before"
run "echo 'versions: WP ' . get_bloginfo( 'version' ) . ', Elementor ' . ELEMENTOR_VERSION . ', unfiltered_html: ' . ( current_user_can( 'unfiltered_html' ) ? 'yes' : 'no' ) . PHP_EOL;"

read -r -p "Change the draft in the Elementor editor, save it, close the editor, then press Enter. " _

after="$(run "\$s = WPCMCP_State_Checkpoint::load( $checkpoint, 'elementor_document', $ED1_POST_ID ); $fatal
\$r = WPCMCP_Elementor_Document::restore( $ED1_POST_ID, \$s ); if ( is_wp_error( \$r ) ) { WP_CLI::error( \$r->get_error_code() ); }
\$s = WPCMCP_Elementor_Document::state( $ED1_POST_ID ); $fatal
\$v = \$s; unset( \$v['modified_gmt'] ); echo WPCMCP_Guard::state_hash( \$v );")"
echo "Hash after restore:  $after"

if [ "$before" = "$after" ]; then
	echo "PASS: ED1 staging check"
else
	echo "FAIL: the hashes differ" >&2
	exit 1
fi
