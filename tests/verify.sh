#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PLUGIN="$ROOT/wp-control-mcp"
ACTIVE_FILES=("$PLUGIN/wp-control-mcp.php" "$PLUGIN/includes/class-wpcmcp-abilities.php" "$PLUGIN/includes/class-wpcmcp-plugin.php")
while IFS= read -r -d '' file; do php -l "$file" >/dev/null; done < <(find "$PLUGIN" -type f -name '*.php' -print0)
grep -q "Requires at least: 6.9" "$PLUGIN/wp-control-mcp.php"
grep -q "Requires Plugins: mcp-adapter" "$PLUGIN/wp-control-mcp.php"
grep -q "HttpTransport::class" "$PLUGIN/includes/class-wpcmcp-plugin.php"
grep -q "mcp_adapter_init" "$PLUGIN/includes/class-wpcmcp-plugin.php"
for ability in wordpress-get-site-info wordpress-list-pages wordpress-get-page wordpress-get-site-health; do grep -q "grenada-wp-control/$ability" "$PLUGIN/includes/class-wpcmcp-abilities.php"; done
ability_count="$(grep -o "grenada-wp-control/wordpress-[a-z-]*" "$PLUGIN/includes/class-wpcmcp-abilities.php" | sort -u | wc -l | tr -d ' ')"
test "$ability_count" = "4"
if grep -nE '\b(eval|shell_exec|exec|passthru|system)\s*\(' "${ACTIVE_FILES[@]}"; then echo "Forbidden arbitrary execution primitive found" >&2; exit 1; fi
if grep -nE '\b(wp_update_post|wp_insert_post|update_option|delete_option|file_put_contents|fopen|unlink|rename)\s*\(' "${ACTIVE_FILES[@]}"; then echo "Phase 1 active code contains a write primitive" >&2; exit 1; fi
echo "Grenada WP Control Phase 1 static verification passed."
