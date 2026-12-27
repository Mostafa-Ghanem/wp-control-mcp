#!/usr/bin/env bash
# KT1 staging check: change one custom global color, look at two pages, restore, compare the state hash.
#
# The state hash of elementor-update-kit covers the kit ID and the raw _elementor_page_settings, so equal hashes mean the
# stored settings are back. Needs an administrator: WP_ADMIN_USER and WP_ADMIN_APP_PASSWORD, next to the variables of
# lib.sh. Also KT1_COLOR_ID (the _id of a custom color, see elementor-get-site-settings) and KT1_PAGE_URLS (two URLs
# of pages that use it). Run it in a terminal: it waits while you look.
set -euo pipefail

: "${KT1_COLOR_ID:?Set KT1_COLOR_ID to the _id of one custom global color}"
: "${KT1_PAGE_URLS:?Set KT1_PAGE_URLS to two page URLs that use the color, separated by a space}"
[[ "$KT1_COLOR_ID" =~ ^[A-Za-z0-9_-]+$ ]] || { echo "FAIL: KT1_COLOR_ID is not a valid ID." >&2; exit 2; }
[ -t 0 ] || { echo "FAIL: run this in a terminal; it waits for you to look at the pages." >&2; exit 2; }

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "$SCRIPT_DIR/lib.sh"

session="$(p9_initialize "$META_URL" "kt1-meta" admin)"
ability="grenada-wp-control/elementor-update-kit"
change="\"colors\":[{\"id\":\"$KT1_COLOR_ID\",\"value\":\"#FF00AA\"}],\"confirm_sitewide\":true"

kit() {
	local request_id="$1" arguments="$2" body="$3" label="$4"
	p9_tools_execute "$session" "$request_id" "$5" "$arguments" "$body" admin
	p9_assert_exec_ok "$body" "$label"
}

dry="$P9_TMP_DIR/kt1-dry.body"
kit 2 "{$change,\"dry_run\":true}" "$dry" "dry run" "$ability"
before="$(p9_json_read "$dry" exec-first data.state_hash)" || p9_fail "dry run returned no state_hash."
echo "State hash before: $before"
echo "Change: $(p9_json_read "$dry" exec-first data.changes)"
echo "Referring documents: $(p9_json_read "$dry" exec-first data.references)"

apply="$P9_TMP_DIR/kt1-apply.body"
kit 3 "{$change,\"confirm\":true,\"expected_state_hash\":\"$before\"}" "$apply" "apply" "$ability"
checkpoint="$(p9_json_read "$apply" exec-first data.checkpoint_id)" || p9_fail "apply returned no checkpoint_id."
echo "Applied. Checkpoint: $checkpoint. Purge the page cache, then look at:"
printf '  %s\n' $KT1_PAGE_URLS
read -r -p "Is the new color shown and is everything else as before? Press Enter to restore. " _

rdry="$P9_TMP_DIR/kt1-restore-dry.body"
kit 4 "{\"checkpoint_id\":$checkpoint,\"dry_run\":true}" "$rdry" "restore dry run" "grenada-wp-control/checkpoint-restore"
current="$(p9_json_read "$rdry" exec-first data.state_hash)" || p9_fail "restore dry run returned no state_hash."
restore="$P9_TMP_DIR/kt1-restore.body"
kit 5 "{\"checkpoint_id\":$checkpoint,\"confirm\":true,\"expected_state_hash\":\"$current\"}" "$restore" "restore" "grenada-wp-control/checkpoint-restore"

after_body="$P9_TMP_DIR/kt1-after.body"
kit 6 "{$change,\"dry_run\":true}" "$after_body" "dry run after restore" "$ability"
after="$(p9_json_read "$after_body" exec-first data.state_hash)" || p9_fail "dry run after restore returned no state_hash."
echo "State hash after restore: $after"
[[ "$before" == "$after" ]] || p9_fail "the kit settings differ after the restore."
read -r -p "Purge the cache and look at both pages again. Is the old color back? Press Enter. " _
echo "PASS: KT1 staging check (hashes equal)"
