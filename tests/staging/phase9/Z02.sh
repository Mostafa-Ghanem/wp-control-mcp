#!/usr/bin/env bash
# Z02 staging check: verify the release 1.1.0 endpoints and run every Phase 9 staging check on the final commit.
#   SITE_URL=... STAGING_HOSTS=... WP_USER=... WP_APP_PASSWORD=... bash tests/staging/phase9/run.sh Z02
# Some checks need more variables; needs() below lists them, and each script explains its own. A check without its
# variables is skipped, and then the suite does not pass. Run it in a terminal: some checks wait while you look.
set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
source "$SCRIPT_DIR/lib.sh"

# 1. Verify /mcp stays frozen at 43 tools and /meta exposes the 3 meta tools.
MCP_SESSION="$(p9_initialize "$MCP_URL" "z02-mcp" service)"
META_SESSION="$(p9_initialize "$META_URL" "z02-meta" service)"

MCP_LIST="$P9_TMP_DIR/mcp-tools.body"
META_LIST="$P9_TMP_DIR/meta-tools.body"
p9_tools_list "$MCP_URL" "$MCP_SESSION" 2 "$MCP_LIST" "z02 /mcp tools/list" service
p9_tools_list "$META_URL" "$META_SESSION" 3 "$META_LIST" "z02 /meta tools/list" service

MCP_COUNT="$(p9_json_read "$MCP_LIST" tools-list-names | wc -l | tr -d '[:space:]')"
META_COUNT="$(p9_json_read "$META_LIST" tools-list-names | wc -l | tr -d '[:space:]')"
[[ "$MCP_COUNT" -eq 43 ]] || p9_fail "/mcp returned $MCP_COUNT tools instead of 43."
[[ "$META_COUNT" -eq 3 ]] || p9_fail "/meta returned $META_COUNT tools instead of 3."
echo "PASS: /mcp frozen at 43 tools and /meta has 3 tools"

# 2. Run the Phase 9 staging checks in wave order. One that fails does not stop the others.
SUITE=(H02 E03 C04 V03 SC1 GR1 CP1 AD2 ED1 AD1 EL1 GR2 EL2 MU1 PV1 EL3 KT1 AD3 EL4 EL5)

needs() { # check ID; prints the variables it needs besides those of lib.sh
	case "$1" in
		AD1|AD2|GR2) echo "WP_ADMIN_USER WP_ADMIN_PASSWORD" ;;
		AD3) echo "WP_ADMIN_USER WP_ADMIN_PASSWORD WP_ADMIN_APP_PASSWORD" ;;
		KT1) echo "WP_ADMIN_USER WP_ADMIN_APP_PASSWORD KT1_COLOR_ID KT1_PAGE_URLS" ;;
		ED1) echo "WP_PATH ED1_POST_ID" ;;
		EL2) echo "EL2_SOURCE_ID" ;;
		PV1) echo "PV1_PUBLISHED_ID" ;;
		EL4) echo "EL4_SOURCE_ID EL4_IMAGE_ID EL4_IMAGE_URL" ;;
		EL5) echo "EL5_SOURCE_ID" ;;
	esac
}

passed=0
failed=""
skipped=""
for id in "${SUITE[@]}"; do
	missing=""
	for name in $(needs "$id"); do
		[[ -n "${!name:-}" ]] || missing="$missing $name"
	done
	if [[ -n "$missing" ]]; then
		echo "SKIP: $id (set$missing)"
		skipped="$skipped $id"
		continue
	fi
	echo "=== Running Phase 9 staging check: $id ==="
	if bash "$SCRIPT_DIR/run.sh" "$id"; then
		passed=$((passed + 1))
	else
		failed="$failed $id"
	fi
done

[[ -z "$skipped" ]] || echo "INCOMPLETE: skipped$skipped"
[[ -z "$failed" ]] || p9_fail "$passed passed, failed:$failed"
[[ -z "$skipped" ]] || exit 1
echo "PASS: Z02 staging suite completed, all $passed checks passed"
