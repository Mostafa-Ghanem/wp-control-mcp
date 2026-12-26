# Database Backup (`backup`)

Module path: `wp-control-mcp/modules/backup/`
Class: `WPCMCP_Backup`
Capability: `wpcmcp_manage_backups` (never included in `service_caps`; an administrator must grant it explicitly)

## Abilities

| Ability | Mode | Purpose |
|---|---|---|
| `grenada-wp-control/backup-create` | `write` | Start a chunked database backup of all tables matching `$wpdb->prefix`. Requires `confirm: true`. Supports `dry_run: true`. |
| `grenada-wp-control/backup-status` | `read` | Return status and per-table integrity metadata for a backup job. Advances `queued`/`running` jobs by up to 15 seconds. |
| `grenada-wp-control/backup-list` | `read` | List recent backup job summaries. |

None of these abilities accept filesystem paths from input, and none return file paths, URLs, SQL dumps, or table contents.

## Storage & HTTP Exposure Check

- If `WPCMCP_BACKUP_DIR` is defined, it must be outside `ABSPATH` (otherwise backups fail with `wpcmcp_backup_dir_unsafe`).
- Otherwise, a random subfolder (`wpcmcp-backups-<32 hex>`) is created inside `wp_upload_dir()['basedir']` with Apache `.htaccess` deny rules, `index.php`, and `web.config`, plus a warning for nginx.
- Before writing database data to an uploads subfolder, a random probe file is fetched over HTTP. If reachable (HTTP 200 or probe token returned), backup files are deleted and the job fails with `wpcmcp_backup_http_exposed`.

## Integrity & Consistency

- Tables are dumped in primary-key chunks (read-only `$wpdb` queries), excluding generated columns from `INSERT` column lists.
- `NULL`, `''`, binary/blob/non-UTF-8 bytes (hex literals), 4-byte UTF-8 emoji, and zero dates (`0000-00-00`) are preserved.
- Each table is written to a single-member `.sql.gz` file with a `-- WPCMCP_ROWS:<count>` footer.
- `manifest.json` records version metadata, table prefix, `CREATE TABLE` DDL, SHA-256 hash, bytes, row count, engine, `transactional`, `writes_detected`, and `generated_columns`.
- Free space is checked first (`>= 2 * estimated_bytes`). Write failures remove partial backup directories and mark the job `failed`.
- A backup is marked `verified` only after `WPCMCP_Backup::verify( $id )` reads back every file, validates its SHA-256 hash, decompresses it, and confirms its row count footer.
- Multi-step `$wpdb` dumps cannot hold a single SQL transaction across requests or non-transactional tables, so `consistent_snapshot` is always `false` with an explicit `consistency_warning`.

## PHP Helpers

- `WPCMCP_Backup::verify( $id )` — returns `true` or `WP_Error`.
- `WPCMCP_Backup::latest_verified( $max_age = 3600 )` — returns the latest verified backup summary within `$max_age` seconds, or `null`.
