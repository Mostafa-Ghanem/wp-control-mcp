# File Backup and Retention (`backup-files`)

Module path: `wp-control-mcp/modules/backup-files/`  
Class: `WPCMCP_Backup_Files`  
Capability: `wpcmcp_manage_backups` (not added to `service_caps`; an administrator must grant it explicitly)

## Abilities

| Ability | Mode | Purpose |
|---|---|---|
| `grenada-wp-control/backup-files-create` | `write` | Start or continue a chunked archive of selected WordPress files. Requires `confirm: true` unless `dry_run: true`. |
| `grenada-wp-control/backup-prune` | `write` | Delete older file-backup jobs, keeping the requested number and the newest verified backup. Requires a dry-run state hash and confirmation. |

`backup-files-create` accepts `parts`: `plugins`, `themes`, `mu-plugins`, `uploads`, and `config`. If omitted, all five are included. The `id` from a running job resumes that job; its original parts stay fixed. Each step is limited to 15 seconds and schedules a continuation when work remains.

## Storage and access

Archives are stored in the protected folder created by `backup-create`, under `files-<random-id>/`. If `WPCMCP_BACKUP_DIR` is set, the configured absolute directory outside the web root is used instead. The file backup does not create the protected uploads folder on its own. It probes an uploads archive URL before writing; a reachable file causes the contents of the backup folder to be deleted, while an uncertain HTTP result refuses the backup without deleting anything.

The archive can contain `wp-config.php`, including the database password and salts. Treat the backup folder as a secret. The module never returns archive contents or file paths supplied by a caller.

## Archive layout and integrity

Each unit writes one zip archive, with entry names relative to the selected part, such as `plugins/example/example.php` or `config/wp-config.php`. `ZipArchive` is used when available; WordPress PclZip is the fallback. A job is split into units of up to 200 files or 256 MiB and resumed through cron or another `backup-files-create` call.

The manifest records the parts, archive names and SHA-256 hashes, entry sizes and modification times, skipped and changed files, byte and file totals, and whether the backup is complete. A file that changes while it is read is listed in `changed`; files larger than 2 GiB are listed as `too_large` and are not archived. Skipped links, cache folders, and the protected backup folder are listed. Symlinks and junctions are not followed. Cache directory names `cache` and `caches` are skipped at any depth.

`WPCMCP_Backup_Files::verify( $id )` checks the manifest hash, every archive's size and SHA-256, and the zip start and end records. Verification does not extract or restore an archive.

## Retention

`backup-prune` defaults to keeping the newest five finished jobs. Only verified and failed jobs count; queued and running jobs are never pruned. The newest verified backup is kept even when it falls outside the requested count. A dry run returns `state_hash`, `kept`, `deleted`, and `protected_verified`; send that hash with `confirm: true` to apply the plan.

## Tests

`tests/acceptance/B02-backup-files-test.php` uses temporary files and the in-memory WordPress stubs. Its PclZip stand-in writes real zip files but does not exercise WordPress's shipped PclZip library. No real WordPress site or production file tree was used.
