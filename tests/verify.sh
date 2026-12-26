#!/usr/bin/env bash
set -euo pipefail
PHP="${PHP:-php}"
PYTHON="${PYTHON:-python3}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PLUGIN="$ROOT/wp-control-mcp"
ACTIVE_FILES=("$PLUGIN/wp-control-mcp.php" "$PLUGIN/includes/class-wpcmcp-abilities.php" "$PLUGIN/includes/class-wpcmcp-plugin.php" "$PLUGIN/includes/class-wpcmcp-audit.php" "$PLUGIN/includes/class-wpcmcp-elementor-checkpoint.php" "$PLUGIN/includes/class-wpcmcp-page-support.php" "$PLUGIN/includes/class-wpcmcp-read-abilities.php" "$PLUGIN/includes/class-wpcmcp-write-abilities.php" "$PLUGIN/includes/class-wpcmcp-elementor-support.php" "$PLUGIN/includes/class-wpcmcp-elementor-read-abilities.php" "$PLUGIN/includes/class-wpcmcp-elementor-write-abilities.php" "$PLUGIN/includes/class-wpcmcp-diagnostic-support.php" "$PLUGIN/includes/class-wpcmcp-diagnostic-abilities.php" "$PLUGIN/includes/class-wpcmcp-content-checkpoint.php" "$PLUGIN/includes/class-wpcmcp-media-abilities.php" "$PLUGIN/includes/class-wpcmcp-page-lifecycle-abilities.php" "$PLUGIN/includes/class-wpcmcp-seo-abilities.php" "$PLUGIN/includes/class-wpcmcp-redirect-support.php" "$PLUGIN/includes/class-wpcmcp-redirect-abilities.php" "$PLUGIN/includes/class-wpcmcp-user-enum-guard.php" "$PLUGIN/includes/class-wpcmcp-user-enum-abilities.php")
while IFS= read -r -d '' file; do "$PHP" -l "$file" >/dev/null; done < <(find "$PLUGIN" -type f -name '*.php' -print0)
grep -q "Requires at least: 6.9" "$PLUGIN/wp-control-mcp.php"
grep -q "Requires Plugins: mcp-adapter" "$PLUGIN/wp-control-mcp.php"
grep -q "HttpTransport::class" "$PLUGIN/includes/class-wpcmcp-plugin.php"
for ability in wordpress-get-site-info wordpress-list-pages wordpress-get-page wordpress-get-site-health wordpress-create-page wordpress-update-page wordpress-publish-page elementor-get-page-structure elementor-get-widget-tree elementor-get-site-settings elementor-update-widget elementor-regenerate-css elementor-clear-cache media-list-missing-alt media-update-alt wordpress-trash-page wordpress-restore-page; do grep -q "grenada-wp-control/$ability" "$PLUGIN/includes/class-wpcmcp-abilities.php"; done
# SEO and user-enumeration names live in their own classes.
ability_count="$(grep -oh "grenada-wp-control/[a-z-]*" "$PLUGIN/includes/class-wpcmcp-abilities.php" "$PLUGIN/includes/class-wpcmcp-seo-abilities.php" "$PLUGIN/includes/class-wpcmcp-user-enum-abilities.php" | sort -u | wc -l | tr -d ' ')"
test "$ability_count" = "43"
grep -q "confirm_live" "$PLUGIN/includes/class-wpcmcp-elementor-write-abilities.php"
grep -q "expected_modified_gmt" "$PLUGIN/includes/class-wpcmcp-elementor-write-abilities.php"
grep -q "dry_run" "$PLUGIN/includes/class-wpcmcp-elementor-write-abilities.php"
grep -q "WPCMCP_Elementor_Checkpoint::create" "$PLUGIN/includes/class-wpcmcp-elementor-write-abilities.php"
grep -q "WPCMCP_Elementor_Checkpoint::restore" "$PLUGIN/includes/class-wpcmcp-elementor-write-abilities.php"
grep -q "document->save" "$PLUGIN/includes/class-wpcmcp-elementor-checkpoint.php"
grep -q "document->save" "$PLUGIN/includes/class-wpcmcp-elementor-write-abilities.php"
grep -q "elementor/get-page-structure" "$PLUGIN/includes/class-wpcmcp-elementor-support.php"
grep -q "wp_get_ability" "$PLUGIN/includes/class-wpcmcp-elementor-support.php"
grep -q "checkpoint_id" "$PLUGIN/includes/class-wpcmcp-audit.php"
if grep -nE "update_post_meta\\s*\\([^,]+,[[:space:]]*['_\"]_elementor_data" "${ACTIVE_FILES[@]}"; then echo "Direct Elementor data write found" >&2; exit 1; fi
if grep -nE '\b(eval|shell_exec|exec|passthru|system)\s*\(' "${ACTIVE_FILES[@]}"; then echo "Forbidden arbitrary execution primitive found" >&2; exit 1; fi
if grep -nE '\b(file_put_contents|fopen|unlink|rename)\s*\(' "${ACTIVE_FILES[@]}"; then echo "Forbidden direct filesystem write primitive found" >&2; exit 1; fi
if grep -nE '\$wpdb->(query|insert|update|delete)\s*\(' "${ACTIVE_FILES[@]}"; then echo "Direct SQL write found" >&2; exit 1; fi
echo "Grenada WP Control Phase 4 safe Elementor write static verification passed."

grep -Fq "'\$\$type' === \$key" "$PLUGIN/includes/class-wpcmcp-elementor-write-abilities.php"
grep -q "wpcmcp_elementor_setting_not_present" "$PLUGIN/includes/class-wpcmcp-elementor-write-abilities.php"


grep -q "MANAGED_PREFIX = 'grenada-managed-'" "$PLUGIN/includes/class-wpcmcp-plugin-theme-support.php"
grep -q "token_get_all( \$code, TOKEN_PARSE )" "$PLUGIN/includes/class-wpcmcp-plugin-theme-support.php"
grep -q "WP_Filesystem" "$PLUGIN/includes/class-wpcmcp-plugin-theme-support.php"
grep -q "activate_plugin" "$PLUGIN/includes/class-wpcmcp-plugin-theme-abilities.php"
grep -q "deactivate_plugins" "$PLUGIN/includes/class-wpcmcp-plugin-theme-abilities.php"
grep -q "plugin-create-managed" "$PLUGIN/includes/class-wpcmcp-abilities.php"
grep -q "theme-get-active" "$PLUGIN/includes/class-wpcmcp-abilities.php"
if grep -nE "php_code|source_code|arbitrary_php|run_any_shell|write_any_file" "$PLUGIN/includes/class-wpcmcp-plugin-theme-abilities.php" "$PLUGIN/includes/class-wpcmcp-plugin-theme-support.php"; then echo "Unsafe generic code input found" >&2; exit 1; fi
echo "Grenada WP Control Phase 5 managed lifecycle static verification passed."

grep -q "CAP_MANAGE_EXTENSIONS = 'wpcmcp_manage_extensions'" "$PLUGIN/includes/class-wpcmcp-roles.php"
grep -q "Grenada MCP Service" "$PLUGIN/includes/class-wpcmcp-roles.php"
grep -q "static function() use (\$capability)" "$PLUGIN/includes/class-wpcmcp-abilities.php"
grep -q "WPCMCP_Roles::CAP_MANAGE_EXTENSIONS" "$PLUGIN/includes/class-wpcmcp-abilities.php"
if grep -q "permission_callback'=>static function(){return current_user_can('edit_pages');}" "$PLUGIN/includes/class-wpcmcp-abilities.php"; then echo "Global edit_pages permission callback remains" >&2; exit 1; fi
echo "Grenada WP Control Phase 5 capability isolation verification passed."

grep -q "0.6.1-phase6-diagnostics" "$PLUGIN/wp-control-mcp.php"
grep -q "plugin-update-managed-file" "$PLUGIN/includes/class-wpcmcp-abilities.php"
grep -q "theme-create-child-theme" "$PLUGIN/includes/class-wpcmcp-abilities.php"
grep -q "theme-update-managed-file" "$PLUGIN/includes/class-wpcmcp-abilities.php"
grep -q "expected_sha256" "$PLUGIN/includes/class-wpcmcp-managed-code-support.php"
grep -q "WPCMCP_Code_Checkpoint::create" "$PLUGIN/includes/class-wpcmcp-managed-code-abilities.php"
grep -q "atomic_write" "$PLUGIN/includes/class-wpcmcp-managed-code-abilities.php"
grep -q "wpcmcp_managed_plugin_active" "$PLUGIN/includes/class-wpcmcp-managed-code-abilities.php"
if grep -nE "execute_arbitrary_php|run_any_shell_command|write_any_file|execute_any_sql" "$PLUGIN/includes/class-wpcmcp-abilities.php"; then echo "Generic dangerous ability found" >&2; exit 1; fi
for pt in $(grep -ohE "const POST_TYPE\s*=\s*'[a-z_]+'" "$PLUGIN/includes/"*.php | sed -E "s/.*'([a-z_]+)'/\1/"); do test "${#pt}" -le 20 || { echo "Post type name too long: $pt" >&2; exit 1; }; done
echo "Grenada WP Control Phase 5 managed-code static verification passed."


grep -q "CAP_VIEW_DIAGNOSTICS = 'wpcmcp_view_diagnostics'" "$PLUGIN/includes/class-wpcmcp-roles.php"
for ability in performance-run-audit performance-check-autoloaded-options performance-check-cron performance-check-object-cache debug-get-wp-debug-status security-run-audit security-check-debug-exposure security-check-file-permissions; do grep -q "grenada-wp-control/$ability" "$PLUGIN/includes/class-wpcmcp-abilities.php"; done
grep -q "WPCMCP_Roles::CAP_VIEW_DIAGNOSTICS" "$PLUGIN/includes/class-wpcmcp-abilities.php"
grep -q "site_status_autoloaded_options_size_limit" "$PLUGIN/includes/class-wpcmcp-diagnostic-support.php"
grep -q "wp_load_alloptions" "$PLUGIN/includes/class-wpcmcp-diagnostic-support.php"
grep -q "get_option( 'cron'" "$PLUGIN/includes/class-wpcmcp-diagnostic-support.php"
grep -q "wp_using_ext_object_cache" "$PLUGIN/includes/class-wpcmcp-diagnostic-support.php"
if grep -nE 'update_option|delete_option|add_option|wp_cache_flush|wp_clear_scheduled_hook|wp_unschedule|chmod|file_put_contents|fopen|unlink|rename|\$wpdb->(query|insert|update|delete)' "$PLUGIN/includes/class-wpcmcp-diagnostic-support.php" "$PLUGIN/includes/class-wpcmcp-diagnostic-abilities.php"; then echo "Phase 6 diagnostics contain a write primitive" >&2; exit 1; fi
if grep -nE "debug.log.*content|file_get_contents|readfile" "$PLUGIN/includes/class-wpcmcp-diagnostic-support.php" "$PLUGIN/includes/class-wpcmcp-diagnostic-abilities.php"; then echo "Phase 6 diagnostics expose log/file contents" >&2; exit 1; fi
grep -Fq "( \$d['wp_debug'] && \$d['wp_debug_display'] ) || \$d['php_display_errors']" "$PLUGIN/includes/class-wpcmcp-diagnostic-support.php"
echo "Grenada WP Control Phase 6 read-only diagnostics static verification passed."

"$PHP" "$ROOT/tests/test-seo-abilities.php"
"$PHP" "$ROOT/tests/media-trash-test.php"
"$PHP" "$ROOT/tests/redirects-test.php"
"$PHP" "$ROOT/tests/user-enum-test.php"
"$PYTHON" "$ROOT/tests/phase7-media-trash-test.py"
echo "Grenada WP Control Phase 7 tests passed."
