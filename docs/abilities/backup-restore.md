# Backup restore

`backup-restore` restores every database table from a verified `backup-create` archive and the file parts selected from a complete `backup-files-create` archive. It requires `wpcmcp_manage_backups`, `manage_options`, `confirm: true`, the backup ID and `confirm_text` equal to the current site host. It refuses a backup whose table prefix, `home` URL or `siteurl` URL does not match the current site.

Before touching the selected backup, the ability creates and verifies a full database and file backup of the current site. Database and file jobs are bounded by their backup modules; repeat the restore call with the same `backup_id` and `parts` while the result is `protecting`. No database import, extraction, maintenance mode or live swap starts until that safety backup is complete.

Database dumps are verified, imported into temporary tables, and checked against their recorded row counts. The backup's `home` and `siteurl` are checked in the temporary options table. One `RENAME TABLE` statement moves every current prefixed table aside and installs the temporary tables. MariaDB treats `RENAME TABLE` as an implicit commit, so the operation does not rely on a transaction: the old tables remain until the restored site passes a count and URL health check. Audit and state checkpoint posts created since the target backup are copied into the restored posts and postmeta tables.

Selected file archives and unit records are verified again while the backup lock is held. Zip central directory paths, duplicate names, links and member sizes are checked before `unzip_file()` extracts into sibling staging folders. WordPress `WP_Filesystem()` must initialize. The protected backup folder is carried into restored uploads when backup storage is inside uploads. The prior file folders stay available until health passes.

Restore progress is stored in a mode-0600 journal under the system temporary directory, outside the database and outside the site. A failed health check swaps the old tables and folders back. If PHP is killed during a swap, maintenance mode remains enabled; run:

```sh
wp eval 'WPCMCP_Backup_Restore::recover();'
```

The recovery command inspects the journal, reverses a completed table swap and any completed file moves, then removes maintenance mode. Do not delete the journal or the old folders before recovery completes.

**Data loss:** everything written after the selected backup is lost, including orders, form entries and comments. Restore first on staging. The local acceptance suite uses WordPress and database stubs; no staging or real-site restore has been run for B03 because no staging access was supplied.

## Official reference notes

- MariaDB lists `RENAME TABLE` among statements that implicitly commit. B03 uses a recorded compensating rename and retains the old tables through the health check instead of relying on transaction rollback.
- WordPress documents that `unzip_file()` uses the filesystem abstraction after `WP_Filesystem()` has been initialized, and can use ZipArchive or fall back to PclZip. B03 validates archive member paths before calling it and checks the extracted entry sizes afterward.
