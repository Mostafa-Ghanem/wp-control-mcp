#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PLUGIN="$ROOT/wp-control-mcp"
ACTIVE_FILES=("$PLUGIN/wp-control-mcp.php" "$PLUGIN/includes/class-wpcmcp-abilities.php" "$PLUGIN/includes/class-wpcmcp-plugin.php" "$PLUGIN/includes/class-wpcmcp-audit.php" "$PLUGIN/includes/class-wpcmcp-page-support.php" "$PLUGIN/includes/class-wpcmcp-read-abilities.php" "$PLUGIN/includes/class-wpcmcp-write-abilities.php" "$PLUGIN/includes/class-wpcmcp-elementor-support.php" "$PLUGIN/includes/class-wpcmcp-elementor-read-abilities.php")
while IFS= read -r -d '' file; do php -l "$file" >/dev/null; done < <(find "$PLUGIN" -type f -name '*.php' -print0)
grep -q "Requires at least: 6.9" "$PLUGIN/wp-control-mcp.php"
grep -q "Requires Plugins: mcp-adapter" "$PLUGIN/wp-control-mcp.php"
grep -q "0.4.0-phase4-read" "$PLUGIN/wp-control-mcp.php"
grep -q "HttpTransport::class" "$PLUGIN/includes/class-wpcmcp-plugin.php"
for ability in wordpress-get-site-info wordpress-list-pages wordpress-get-page wordpress-get-site-health wordpress-create-page wordpress-update-page wordpress-publish-page elementor-get-page-structure elementor-get-widget-tree elementor-get-site-settings; do grep -q "grenada-wp-control/$ability" "$PLUGIN/includes/class-wpcmcp-abilities.php"; done
ability_count="$(grep -o "grenada-wp-control/[a-z-]*" "$PLUGIN/includes/class-wpcmcp-abilities.php" | sort -u | wc -l | tr -d ' ')"
test "$ability_count" = "10"
grep -q "confirm=true" "$PLUGIN/includes/class-wpcmcp-write-abilities.php"
grep -q "expected_modified_gmt" "$PLUGIN/includes/class-wpcmcp-write-abilities.php"
grep -q "class WPCMCP_Audit" "$PLUGIN/includes/class-wpcmcp-audit.php"
if grep -nE '\b(eval|shell_exec|exec|passthru|system)\s*\(' "${ACTIVE_FILES[@]}"; then echo "Forbidden arbitrary execution primitive found" >&2; exit 1; fi
if grep -nE '\b(file_put_contents|fopen|unlink|rename)\s*\(' "${ACTIVE_FILES[@]}"; then echo "Forbidden direct filesystem write primitive found" >&2; exit 1; fi
if grep -nE '\$wpdb->(query|insert|update|delete)\s*\(' "${ACTIVE_FILES[@]}"; then echo "Direct SQL write found" >&2; exit 1; fi
echo "Grenada WP Control Phase 4 read-only static verification passed."
