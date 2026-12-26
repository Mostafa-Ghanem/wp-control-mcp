# Security model

Grenada WP Control exposes WordPress abilities over the MCP Adapter. WordPress authentication is required, and both MCP endpoints require an authenticated user with `edit_pages`. Every ability also checks its own capability and any object-level permissions. Use a dedicated service account over HTTPS; WordPress Application Passwords are supported.

The `grenada_mcp_service` role is created for MCP access. It does not receive `manage_options`, `edit_theme_options`, `unfiltered_html`, `wpcmcp_execute_code`, or `wpcmcp_manage_backups`. Backup, code execution, sensitive form reads, and other administrator operations require separate capabilities. External ability providers are disabled until an administrator enables them.

## Controlled writes

Where an ability uses the shared guard, the caller must provide strict confirmation and the hash from a fresh read or dry run. The guard checkpoints the old state, applies the change, reads and verifies the result, and writes an audit record. A failed write attempts restoration and reports whether it succeeded. Checkpoints cover only the resource state named by the ability. Provider-specific operations use the extra confirmations described in their ability documentation.

Audit records and checkpoints are private WordPress posts. Audit entries contain request and actor metadata plus state hashes, not the saved content. Some provider-specific audit records hash their input and output. The audit and checkpoint types use a capability type unavailable to the service role, so the role cannot edit those posts through ordinary post APIs.

Backup restore is a whole-database replacement plus selected file parts, not a transaction. It makes a current safety backup first and refuses multisite restores. Restoring an older backup can lose orders, form entries, comments, and edits made since that backup. Test it on staging.

## Code execution rule

PHP, SQL, and local WP-CLI execution are available only when all four locks are open:

1. `WPCMCP_ALLOW_CODE_EXECUTION` is defined as the boolean `true` in `wp-config.php`. The plugin has no tool that defines it.
2. The caller is an administrator with `manage_options` and `wpcmcp_execute_code`. The execution capability must be granted directly to one named user, not to a role, and no other user on the site may hold it. On multisite the user must also be a super administrator.
3. That administrator opens a 15-to-60-minute window from **Tools → Code Execution Gate** using a valid nonce and the account password. Opening the window emails the site administrator. The administrator can close it immediately.
4. Each call passes `confirm: true` and the SHA-256 from a dry run of the exact code or command.

Dry runs need the first three locks and do not run submitted code. A write runner also requires a verified database backup no older than 15 minutes. Read-only runners can skip the backup requirement when the plugin proves the specific runner is read-only. The gate rechecks the locks, confirmation, hash, audit readiness, and backup immediately before a write runner starts. Code-run ability visibility is closed while a site-wide lock is closed; the status tool remains available to an administrator.

The PHP tool is arbitrary code execution with the privileges of the WordPress process. It is not a sandbox. Its risky-call scan reports names but does not block execution. SQL and WP-CLI have narrower input rules, but they can still change the site or cause external effects. Never grant the execution capability to the MCP service role or a shared role.

## What a backup cannot undo

Restoring a backup cannot reverse SQL statements that implicitly commit, writes to MyISAM tables, emails, messages, webhooks, payments, refunds, actions sent to another service, server settings, cron jobs, or data belonging to another site in the same hosting account. It also cannot restore backups or logs deleted from the same server. Changes made after the backup may be lost, and secrets sent elsewhere must be changed separately.

## Uninstall

Uninstall removes non-backup plugin options, the service role, audit entries, and private checkpoint records. Backup archives and job metadata are retained by default. Define `WPCMCP_DELETE_BACKUPS_ON_UNINSTALL` as boolean `true` in `wp-config.php` to opt into removing the plugin-managed backups. If external backup storage is configured, deletion is limited to the plugin's backup-ID folders and its known restore helper files.

## Verification limits

The acceptance tests use in-memory WordPress stubs. They check the plugin's logic but do not prove WordPress core, provider, database, or filesystem behavior on a live site. No live or staging site was used for this release task.
