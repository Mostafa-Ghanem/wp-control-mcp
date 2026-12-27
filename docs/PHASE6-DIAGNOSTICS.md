# Phase 6 — Performance / Debug / Security Diagnostics

Status: **Slice 1 implementation**

Branch: `phase6/performance-debug-security`
Base: Phase 5 completion commit `ec399f53f1eec34ed8f5204b7a62ce06ceedd6a0`
Target version: `0.6.1-phase6-diagnostics`

## Scope

Phase 6 follows the project roadmap rule: **diagnostics before automated fixes**. This slice is read-only. It does not flush caches, modify cron, optimize the database, change debug settings, harden login, edit files, or write SQL.

### Tools added

Performance:
- `performance-run-audit`
- `performance-check-autoloaded-options`
- `performance-check-cron`
- `performance-check-object-cache`

Debug:
- `debug-get-wp-debug-status`

Security:
- `security-run-audit`
- `security-check-debug-exposure`
- `security-check-file-permissions`

Expected total MCP tools after this slice: **34**.

## Privacy / safety boundaries

- Autoload diagnostics expose option names and byte sizes only; option values are never returned.
- Debug diagnostics do not read or return debug-log contents and do not expose log paths.
- File-permission diagnostics return normalized modes/booleans only and do not expose absolute paths.
- Security audit returns booleans, counts, and named signals; it does not return administrator emails, password data, tokens, or secrets.
- All Phase 6 tools require the custom `wpcmcp_view_diagnostics` capability.
- No new standard WordPress administrator/plugin-management capabilities are granted.
- No Phase 6 automated fixes are included in Slice 1.

## Validation target

1. PHP syntax clean for all plugin PHP files.
2. `tests/verify.sh` passes with tool count 34.
3. No generic RCE, shell, filesystem writer, direct SQL write, cache flush, cron mutation, or debug-setting mutation is introduced by the diagnostic classes.
4. Deploy exact tested HEAD only.
5. Production health remains `ready`.
6. Execute all eight new tools through Composio and capture real WordPress results.
7. Keep Phase 5 managed test plugin/theme inactive.
