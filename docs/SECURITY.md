# Security model

Grenada WP Control exposes WordPress abilities over the MCP Adapter. WordPress authentication is required, and both MCP endpoints require an authenticated user with `edit_pages`. Every ability also checks its own capability and any object-level permissions. Use a dedicated service account over HTTPS.

A client signs in with a WordPress Application Password or through the OAuth 2.1 server of this plugin. OAuth tokens are stored as hashes, end after an hour, and are limited to the scopes `read`, `write` and `danger` and to this site's MCP endpoints. An administrator sees and revokes connections under **Settings → OAuth Clients**. An Application Password has no scope limit: it can do everything its account can.

The `grenada_mcp_service` role is created for MCP access. It does not receive `manage_options`, `edit_theme_options`, `unfiltered_html`, `wpcmcp_execute_code`, or `wpcmcp_manage_backups`. Backup, code execution, sensitive form reads, and other administrator operations require separate capabilities. External ability providers are disabled until an administrator enables them.

## Capabilities that an administrator grants

Activation adds no `wpcmcp_*` capability to the `administrator` role. An administrator who calls a tool without its capability gets `ability_invalid_permissions`. On a single site `manage_options` does not replace it; a super administrator of a multisite network passes every capability check.

`wpcmcp_manage_backups` is left out on purpose. It allows full copies of the database and files, which use disk space and hold password hashes and personal data, and together with `manage_options` it opens `backup-restore`, which replaces the whole database. A grant to the role would give this to the MCP connections of every administrator. Grant it to the one account that makes backups:

```sh
wp user add-cap ADMIN-USER wpcmcp_manage_backups
```

`wpcmcp_view_audit` belongs to the service role. It only reads audit entries and checkpoint metadata, so an administrator who needs the audit tools can be given it the same way. `wp user remove-cap` takes a capability back, and uninstall removes them all.

## Controlled writes

Where an ability uses the shared guard, the caller must provide strict confirmation and the hash from a fresh read or dry run. The guard checkpoints the old state, applies the change, reads and verifies the result, and writes an audit record. A failed write attempts restoration and reports whether it succeeded. Checkpoints cover only the resource state named by the ability. Provider-specific operations use the extra confirmations described in their ability documentation.

Audit records and checkpoints are private WordPress posts. Audit entries contain request and actor metadata plus state hashes, not the saved content. Entries of code execution are the exception: they hold the full code and up to 64 KB of masked output. Some provider-specific audit records hash their input and output. The audit and checkpoint types use a capability type unavailable to the service role, so the role cannot edit those posts through ordinary post APIs.

Backup restore is a whole-database replacement plus selected file parts, not a transaction. It makes a current safety backup first and refuses multisite restores. All OAuth clients must connect again afterwards. Passwords of the time of the backup are valid again. Restoring an older backup can lose orders, form entries, comments, and edits made since that backup. Test it on staging.

## Code execution rule

The `code-run-*` and `code-query-sql` tools, for PHP, SQL and local WP-CLI, work only when all four locks are open:

1. `WPCMCP_ALLOW_CODE_EXECUTION` is defined as the boolean `true` in `wp-config.php`. The plugin has no tool that defines it.
2. The caller is an administrator with `manage_options` and `wpcmcp_execute_code`. The execution capability must be granted directly to one named user, not to a role, and no other user on the site may hold it. On multisite the user must also be a super administrator.
3. That administrator opens a 15-to-60-minute window from **Tools → Code Execution Gate** using a valid nonce and the account password. Opening the window emails the site administrator. The administrator can close it immediately.
4. Each call passes `confirm: true` and the SHA-256 from a dry run of the exact code or command.

Dry runs need the first three locks and do not run submitted code. A write runner also requires a verified database backup no older than 15 minutes. Read-only runners can skip the backup requirement when the plugin proves the specific runner is read-only. The gate rechecks the locks, confirmation, hash, audit readiness, and backup immediately before a write runner starts. Code-run ability visibility is closed while a site-wide lock is closed; the status tool remains available to an administrator.

The PHP tool is arbitrary code execution with the privileges of the WordPress process. It is not a sandbox. Its risky-call scan reports names but does not block execution. SQL and WP-CLI have narrower input rules, but they can still change the site or cause external effects. Never grant the execution capability to the MCP service role or a shared role.

## Managed plugins run PHP without these locks

`plugin-update-managed-file` writes any PHP that parses into the main file of an inactive `grenada-managed-*` plugin, and `plugin-activate` runs it. The checks are a syntax check, the expected hash, a checkpoint and `confirm: true`, not a review of what the code does. Both abilities need `wpcmcp_manage_extensions`, and **the service role has it**. Treat the credentials of the service account like those of someone who may install plugins.

When that is not wanted, deny the capability to the account itself; the role gets it back at every request:

```sh
wp eval 'get_user_by( "login", "SERVICE-USER" )->add_cap( "wpcmcp_manage_extensions", false );'
```

An OAuth connection needs the `danger` scope for these two abilities, so a `read` or `write` connection cannot use them.

## What a backup cannot undo

Restoring a backup cannot reverse SQL statements that implicitly commit, writes to MyISAM tables, emails, messages, webhooks, payments, refunds, actions sent to another service, server settings, cron jobs, or data belonging to another site in the same hosting account. It also cannot restore backups or logs deleted from the same server. Changes made after the backup may be lost, and secrets sent elsewhere must be changed separately.

## Uninstall

Uninstall removes non-backup plugin options, the service role, planned tasks, audit entries, private checkpoint records, and every `wpcmcp_*` capability granted to a user or role, so a later install starts with the code locks closed. The service account, managed plugins and child themes, and the file `WPCMCP_CODE_LOG` stay. Revoke the Application Password of the account. Backup archives and job metadata are retained by default. Define `WPCMCP_DELETE_BACKUPS_ON_UNINSTALL` as boolean `true` in `wp-config.php` to opt into removing the plugin-managed backups. In external storage only the backups that this site made are deleted. Nothing is deleted while a restore is unfinished.

## Verification limits

The acceptance tests use in-memory WordPress stubs. They check the plugin's logic but do not prove WordPress core, provider, database, or filesystem behavior on a live site. No live or staging site was used for this release task.
