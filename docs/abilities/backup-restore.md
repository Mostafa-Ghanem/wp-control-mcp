# Backup restore

Module path: `wp-control-mcp/modules/backup-restore/`  
Class: `WPCMCP_Backup_Restore`  
Ability: `grenada-wp-control/backup-restore` (mode `danger`)

Restores every database table of a verified `backup-create` backup and the chosen file parts of its complete `backup-files-create` archives. It needs `wpcmcp_manage_backups`, `manage_options`, `confirm: true`, the backup ID, and `confirm_text` equal to the host name of the site. `parts` defaults to all five. The database is always restored as a whole. A backup without files cannot be restored.

**Data loss:** everything written after the selected backup is lost, including orders, form entries and comments. Passwords and logins of that time are valid again. Restore on staging first.

## What is refused

- A backup that is damaged, or whose table prefix, `home` or `siteurl` is not that of this site.
- A network of sites, and a database where another site has its tables under a longer prefix (`wp_shop_` beside `wp_`). The backup and the restore would include that site.
- A `wp-config.php` with other database settings than the site uses now, for example after the password was changed. Leave `config` out of `parts`.
- A site that is already in maintenance mode, or that has an unfinished restore of any backup.

## Steps

1. **Safety backup.** A full backup of the present site, database and all parts. It takes several calls: repeat the call with the same `backup_id` while `status` is `protecting`. The parts may still be changed. A safety backup older than 15 minutes, one that nobody continued for 30 minutes, or one that failed is made again.
2. **Import.** The tables are made beside the live ones, with the session settings of the dump, and their rows are counted. Foreign keys get a new name, because the live table still uses the old one.
3. **Staging.** Archive paths, sizes and checksums are checked. Links that the backup lists are made again when they are still there. Folders and `wp-config.php` get the permissions of the live ones.
4. **Swap.** Maintenance mode, then one `RENAME TABLE` for all tables, then the folders. `wp-config.php` is replaced in one step. Every `wpcmcp-backups-*` folder in uploads stays where it is.
5. **Carried over.** The audit log, all kinds of checkpoints with their IDs, and the list of backups come from the present site. OAuth access tokens, refresh tokens and codes are removed, so that a token revoked after the backup does not work again: **all OAuth clients must connect again.**
6. **Health check.** Row counts, `home` and `siteurl`, and one request to the front page that passes maintenance mode. The answer 500 means the restored site crashes. No answer or any other refusal gives `http_check: unavailable`: look at the site yourself.
7. **End.** After a failed check the previous tables and folders are put back. Otherwise the site goes online and the previous ones are deleted. `cleanup_pending: true` means that some are left; run the recovery command.

If a step before the swap fails, the live site has not been touched.

The last call does steps 2 to 7 at once and can take minutes. It continues when the client or a proxy gives up. **After a broken connection, look for `backup-restore` in the audit log before calling again,** because another call starts another restore.

## Recovery

The journal (`.restore-<id>.json`, mode 0600) and a recovery script are in the protected backup folder, outside the database. When the process is killed during the swap, maintenance mode stays on, without the 10-minute limit of WordPress. Run this in the WordPress folder:

```sh
wp eval-file wp-content/uploads/wpcmcp-backups-*/restore-recovery.php --skip-plugins --skip-themes
```

With `WPCMCP_BACKUP_DIR`, the script is in that folder. It works while the plugins folder is moved away or another version of this plugin is in place. It undoes an unfinished restore, or finishes the cleanup of a good one, and can be run again. Do not delete the journal, `.wpcmcp-old-*` or tables named `wpcmcp_o_*` before that.

## Limits

- Tables made after the backup are removed. They are in the safety backup.
- Triggers are not in the dump and are lost.
- Cache folders in uploads are not in the backup and are gone afterwards.
- A part that is a mount point of its own cannot be renamed. The restore then rolls back.
- WordPress refuses to write text that does not fit the character set of a table. A table with mixed character sets can therefore stop the import, before the swap.

## Tests

`tests/acceptance/B03-backup-restore-test.php` uses WordPress stubs and a simulated database. **No restore has been run on a real or staging site, with a real MySQL or MariaDB, or with real WP-CLI.** The task requires a full restore on staging, with counts before and after, before this ability is used.

## Official reference notes

- MariaDB lists `RENAME TABLE` among the statements that commit implicitly. The restore uses a recorded rename in the other direction instead of a transaction.
- `unzip_file()` needs `WP_Filesystem()` first and can use ZipArchive or PclZip. Paths are checked before, sizes and checksums afterwards.
- WordPress ignores a `.maintenance` file older than 10 minutes (`wp_is_maintenance_mode()`). WP-CLI always passes maintenance mode, and `--skip-plugins` does not skip mu-plugins.
