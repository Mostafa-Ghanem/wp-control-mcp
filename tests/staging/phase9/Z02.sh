#!/usr/bin/env bash
# Z02 staging check: verify release 1.1.0 endpoints and run the Phase 9 staging suite on the final commit.
# Usage:
#   SITE_URL=... STAGING_HOSTS=... WP_USER=... WP_APP_PASSWORD=... \
#   [WP_ADMIN_USER=... WP_ADMIN_APP_PASSWORD=... WP_ADMIN_PASSWORD=...] \
#   bash tests/staging/phase9/run.sh Z02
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

# 2. Run the Phase 9 staging checks in wave order (skip admin-password scripts when WP_ADMIN_PASSWORD is unset).
SUITE=(H02 E03 C04 V03 SC1 GR1 CP1 AD2 ED1 AD1 EL1 EL2 MU1 PV1 EL3 EL4 EL5)
ADMIN_PW_SUITE=(GR2 AD3)
ADMIN_ONLY_SUITE=(KT1)

passed=0
skipped=0

for id in "${SUITE[@]}"; do
	echo "=== Running Phase 9 staging check: $id ==="
	bash "$SCRIPT_DIR/run.sh" "$id"
	passed=$((passed + 1))
done

if [[ -n "${WP_ADMIN_USER:-}" && -n "${WP_ADMIN_APP_PASSWORD:-}" ]]; then
	for id in "${ADMIN_ONLY_SUITE[@]}"; do
		echo "=== Running Phase 9 staging check: $id ==="
		bash "$SCRIPT_DIR/run.sh" "$id"
		passed=$((passed + 1))
	done
else
	echo "SKIP: ${ADMIN_ONLY_SUITE[*]} (set WP_ADMIN_USER and WP_ADMIN_APP_PASSWORD to run)"
	skipped=$((skipped + ${#ADMIN_ONLY_SUITE[@]}))
fi

if [[ -n "${WP_ADMIN_USER:-}" && -n "${WP_ADMIN_APP_PASSWORD:-}" && -n "${WP_ADMIN_PASSWORD:-}" ]]; then
	for id in "${ADMIN_PW_SUITE[@]}"; do
		echo "=== Running Phase 9 staging check: $id ==="
		bash "$SCRIPT_DIR/run.sh" "$id"
		passed=$((passed + 1))
	done
else
	echo "SKIP: ${ADMIN_PW_SUITE[*]} (set WP_ADMIN_USER, WP_ADMIN_APP_PASSWORD, and WP_ADMIN_PASSWORD to run)"
	skipped=$((skipped + ${#ADMIN_PW_SUITE[@]}))
fi

echo "PASS: Z02 staging suite completed ($passed passed, $skipped skipped)"
