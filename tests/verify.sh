#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PLUGIN="$ROOT/wp-control-mcp"
while IFS= read -r -d '' f; do php -l "$f" >/dev/null; done < <(find "$PLUGIN" -type f -name '*.php' -print0)
grep -q "Requires at least: 6.9" "$PLUGIN/wp-control-mcp.php"
grep -q "Requires Plugins: mcp-adapter" "$PLUGIN/wp-control-mcp.php"
grep -q "permission_callback" "$PLUGIN/includes/class-wpcmcp-plugin.php"
grep -q "create_post_snapshot" "$PLUGIN/includes/class-wpcmcp-abilities.php"
grep -q "expected_checksum" "$PLUGIN/includes/class-wpcmcp-abilities.php"
grep -q "expected_modified_gmt" "$PLUGIN/includes/class-wpcmcp-abilities.php"
grep -q "wp-control-mcp-server" "$PLUGIN/includes/class-wpcmcp-plugin.php"
grep -q "HttpTransport::class" "$PLUGIN/includes/class-wpcmcp-plugin.php"
grep -q "is_wp_control_route" "$PLUGIN/includes/class-wpcmcp-auth.php"
if grep -R -nE '\beval\s*\(|shell_exec\s*\(|exec\s*\(|passthru\s*\(|system\s*\(' "$PLUGIN" --include='*.php'; then echo "Forbidden arbitrary execution primitive found" >&2; exit 1; fi
echo "WP Control MCP verification passed."
