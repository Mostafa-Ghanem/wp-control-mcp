# File Backup and Retention (`backup-files`)

Module path: `wp-control-mcp/modules/backup-files/`  
Class: `WPCMCP_Backup_Files`  
Capability: `wpcmcp_manage_backups` (not added to `service_caps`; an administrator must grant it explicitly). See [who may use it](../SECURITY.md#capabilities-that-an-administrator-grants).

## Abilities

| Ability | Mode | Purpose |
|---|---|---|
| `grenada-wp-control/backup-files-create` | `write` | Add selected WordPress files to a verified database backup, in steps. Requires `confirm: true` unless `dry_run: true`. |
| `grenada-wp-control/backup-prune` | `write` | Delete older backups, database dump and files together, keeping the requested number, the newest verified backup and the newest one with files. Requires a dry-run state hash and confirmation. |

`backup-files-create` accepts `parts`: `plugins`, `themes`, `mu-plugins`, `uploads`, and `config`. If omitted, all five are included. `id` names the backup to add files to; without it the newest verified database backup is used, so run `backup-create` first. While the status is `running`, call it again with the same `id`; the original parts stay fixed. A backup takes one set of files. When a file backup fails, its archives are removed, the database backup stays as it was, and the files can be added again. Each step is limited to 15 seconds and schedules a continuation when work remains.

## Storage and access

Archives are stored in the folder of the database backup, `<backup-id>/`, inside the protected folder of `backup-create`. Files have mode 0600. The steps use the lock of `backup-create` (`backup.lock`), so only one backup step of any kind runs at a time. If `WPCMCP_BACKUP_DIR` is set, the configured absolute directory outside the web root is used instead. The file backup does not create the protected uploads folder on its own. It probes an uploads archive URL before writing; a reachable file causes the contents of the backup folder to be deleted, while an uncertain HTTP result refuses the backup without deleting anything.

`wp-config.php` is taken from the WordPress folder, or from one level above it when that folder is not another WordPress, as WordPress itself does. The archive can contain it, including the database password and salts. Treat the backup folder as a secret. The module never returns archive contents or file paths supplied by a caller.

## Archive layout and integrity

Each unit writes one zip archive, with entry names relative to the selected part, such as `plugins/example/example.php` or `config/wp-config.php`. `ZipArchive` is used when available; WordPress PclZip is the fallback. A job is split into units of up to 200 files or 256 MiB and resumed through cron or another `backup-files-create` call.

There is one manifest per backup. The section `files` of `manifest.json` records the parts, the archives with SHA-256 and number of entries, skipped and changed files, totals, and whether the file backup is `complete`. The entries of each archive, with size and modification time, are in `unit-NNNN.json`, whose hash is in the manifest. The hash in the job of `backup-create` is updated with it, so `WPCMCP_Backup::verify()` keeps working. A file that changes while it is read is listed in `changed`; files larger than 2 GiB are listed as `too_large` and are not archived. Skipped links, cache folders, and backup folders are listed. Links and junctions inside a part are not followed, also when they stay in the site. The path to the site may contain links. A part that is itself a link is archived when it ends inside the WordPress or content folder, otherwise it is listed as `outside_site`. Folders named `cache` or `caches` are skipped in uploads only, because plugins keep code in folders with that name.

`complete` is false when something was left out that should be there: `too_large`, `unreadable`, `unsafe_name`, `changed_while_reading`, `vanished`, `too_deep`, `timed_out`, `outside_site` or `missing`. A changed file is noticed by its size or its time in whole seconds.

A step that the server kills is tried again with one file per archive. After three times that file is listed as `timed_out`. Ten steps in a row without a finished archive fail the file backup. One file is never split, so the archive of a large file can take longer than 15 seconds.

`WPCMCP_Backup_Files::verify( $id )` checks the manifest hash, every list of entries, every archive's size and SHA-256, and the zip start and end records with the number of entries. `WPCMCP_Backup::verify( $id )` checks the tables. Verification does not extract or restore an archive.

## Retention

`backup-prune` works on whole backups and defaults to keeping the newest five finished ones. Only verified and failed backups count; queued and running ones are never pruned. The newest verified backup whose files are really there is kept even when it falls outside the requested count, and so is the newest backup that has files. Backups that dropped out of the list of 50 are included. Backups in another storage folder, from before `WPCMCP_BACKUP_DIR` was changed, are left alone and must be deleted by hand. A deleted backup cannot be brought back. A dry run returns `state_hash`, `kept`, `deleted`, and `protected_verified`; send that hash with `confirm: true` to apply the plan.

## Tests

`tests/acceptance/B02-backup-files-test.php` uses temporary files and the in-memory WordPress stubs. Its PclZip stand-in writes real zip files but does not exercise WordPress's shipped PclZip library. No real WordPress site or production file tree was used.
