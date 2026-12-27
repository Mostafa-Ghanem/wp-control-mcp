# Database Backup (`backup`)

Module path: `wp-control-mcp/modules/backup/`
Class: `WPCMCP_Backup`
Capability: `wpcmcp_manage_backups` (never included in `service_caps`; an administrator must grant it explicitly). See [who may use it](../SECURITY.md#capabilities-that-an-administrator-grants).

## Abilities

| Ability | Mode | Purpose |
|---|---|---|
| `grenada-wp-control/backup-create` | `write` | Start a chunked database backup of all tables matching `$wpdb->prefix`. Requires `confirm: true`. Supports `dry_run: true`. |
| `grenada-wp-control/backup-status` | `read` | Return status and per-table integrity metadata for a backup job. Advances `queued`/`running` jobs by up to 15 seconds. |
| `grenada-wp-control/backup-list` | `read` | List recent backup job summaries. |

None of these abilities accept filesystem paths from input, and none return file paths, URLs, SQL dumps, or table contents.

## Storage & HTTP Exposure Check

- If `WPCMCP_BACKUP_DIR` is defined, it must be an absolute path outside `ABSPATH`, `WP_CONTENT_DIR`, the uploads folder and the document root (otherwise `wpcmcp_backup_dir_unsafe`). The path is checked as written and with its links followed.
- Otherwise, a random subfolder (`wpcmcp-backups-<32 hex>`) is created inside `wp_upload_dir()['basedir']` with Apache `.htaccess` deny rules, `index.php`, and `web.config`, plus a warning for nginx.
- Before writing database data to an uploads subfolder, a test file with the name and format of a backup file is fetched over HTTP. Three results are possible:
  - Its content comes back: every file in the backup folder is deleted, earlier backups too, because they were reachable as well. The error is `wpcmcp_backup_http_exposed`.
  - A 4xx answer: the backup starts.
  - Anything else (another status, a redirect that does not end in 4xx, no connection): no backup starts and nothing is deleted. The error is `wpcmcp_backup_http_unchecked`. A server that cannot reach its own address needs `WPCMCP_BACKUP_DIR`.
- Each backup has its own folder with a random ID. Folders have mode 0700 and files 0600, so other accounts on a shared server cannot read them. On Windows these modes have no effect.

## What is not in a backup

- **The Google access token.** The transients of the `google-auth` module (`_transient_wpcmcp_gtok_*` and their timeouts) are left out of every options table. The manifest names them in `omitted_options`. They are not counted as rows.
- Triggers, stored routines and events. Views are stored as their definition only (`type: view`).
- Everything else is a full copy. It contains password hashes, session tokens, e-mail addresses and API keys that plugins keep in options. Handle the folder as a secret.

## Integrity & Consistency

- Tables are read in the order of the primary key, also when it has several columns, so rows added or deleted meanwhile do not shift the position. A table without a usable key is read with `OFFSET` in a fixed order. In that case, writes during the dump can still make it miss or repeat a row.
- Generated columns are left out of the `INSERT` lists. Columns are named in the queries, so invisible columns are included.
- Any database error fails the backup. `$wpdb` returns an empty list for a failed query, which would otherwise look like the end of the table.
- Only one process works on backups at a time (`backup.lock`). A step that is killed is continued by cron after a minute, and the rows it wrote after the last saved position are cut off first.
- One step stops at the first chance after 15 seconds. A single query, or reading back one very large file, can take longer.
- A database connection that does not use utf8mb4 gives a warning, because emoji are then read as question marks.
- `NULL`, `''`, binary/blob/non-UTF-8 bytes (hex literals), 4-byte UTF-8 emoji, and zero dates (`0000-00-00`) are preserved.
- Each table is a `.sql.gz` file with a `-- WPCMCP_ROWS:<count>` footer. Each row is one line. The file consists of several gzip pieces: read it with `gunzip` or `gzopen()`. PHP's `gzdecode()` returns only the first piece.
- `manifest.json` records version metadata, table prefix, `CREATE TABLE` DDL, SHA-256 hash, bytes, row count, engine, `transactional`, `writes_detected`, and `generated_columns`.
- Free space is checked first (`>= 2 * estimated_bytes`). When the free space cannot be read, the backup is refused with `wpcmcp_backup_space_unknown`. Write failures remove partial backup directories and mark the job `failed`.
- Each file is read back after it is written: its SHA-256 hash, and the number of rows really in it. A backup is marked `verified` when every file passed and the manifest was read back. This does not prove that the SQL can be restored.
- Multi-step `$wpdb` dumps cannot hold a single SQL transaction across requests or non-transactional tables, so `consistent_snapshot` is always `false` with an explicit `consistency_warning`.

## PHP Helpers

- `WPCMCP_Backup::verify( $id )` — returns `true` or `WP_Error`. Checks the manifest against the hash in the job, then every hash and row count.
- `WPCMCP_Backup::latest_verified( $max_age = 3600 )` — returns the latest verified backup summary within `$max_age` seconds, or `null`. It passes over a backup whose files are missing or have another size. The age counts from the end of the backup, so the first tables are older.

Old backups are never deleted by this module. The list keeps the newest 50, and the files of older ones stay on the disk.

## Tests

`tests/acceptance/B01-backup-test.php` uses an in-memory `$wpdb` and real files in a temporary folder. It has not been run on a real MySQL or MariaDB server, and no dump has been restored.
