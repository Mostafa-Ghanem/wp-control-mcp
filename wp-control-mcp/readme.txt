=== Grenada WP Control ===
Contributors: grenada
Tags: mcp, abilities, wordpress, diagnostics
Requires at least: 6.9
Requires PHP: 7.4
Requires Plugins: mcp-adapter
Stable tag: 1.0.0
License: GPLv2 or later

Authenticated WordPress diagnostics and controlled site operations through the WordPress Abilities API and the official WordPress MCP Adapter.

== Description ==

Grenada WP Control provides two MCP endpoints. The original endpoint keeps its compatibility tool list stable. The meta endpoint searches the permission-filtered ability catalog, returns schemas, and executes calls. WordPress authentication and the capability checks on each ability protect both endpoints.

Features include content, menus, redirects, SEO, revisions, Elementor and WPML tools; supported form entry reads and Contact Form 7 edits; audit and checkpoint restore; performance and security diagnostics; verified database and file backups; and read-only Google Search Console, GA4 and Semrush reports. Optional external ability profiles can expose allowlisted provider tools.

Writes use strict confirmation and current state checks where supported. Guarded writes create checkpoints, verify their result, and record audit metadata. Backup restore replaces the database and selected files with an older snapshot and may lose later site activity. Test restores on staging.

== Requirements ==

* WordPress 6.9 or newer
* PHP 7.4 or newer
* The official WordPress MCP Adapter plugin

Some abilities require optional providers such as Elementor, Redirection, WPML, WooCommerce, Contact Form 7, Gravity Forms, Fluent Forms, or WPForms. Availability depends on the provider API and the authenticated user's capabilities.

== Security ==

Use a dedicated WordPress account over HTTPS. Clients sign in with an Application Password or with OAuth 2.1 in the browser. OAuth connections have the scopes read, write and danger, and are managed under Settings > OAuth Clients. The service role does not receive `manage_options`, `wpcmcp_execute_code`, or `wpcmcp_manage_backups`. Higher-risk operations require capabilities granted separately by an administrator.

The code execution tools for PHP, SQL and WP-CLI require four locks: a boolean `WPCMCP_ALLOW_CODE_EXECUTION` constant in `wp-config.php`; one named administrator with a directly granted execution capability and `manage_options`; a password-confirmed admin window; and per-call confirmation with the exact dry-run SHA-256. Write runners also require a verified database backup no older than 15 minutes. PHP execution is arbitrary code running with WordPress process privileges; it is not sandboxed. The gate's risky-call report is advisory.

These locks do not cover managed plugins. `plugin-update-managed-file` writes PHP into a managed plugin and `plugin-activate` runs it. Both need `wpcmcp_manage_extensions`, which the service role has. Deny that capability to the account when this is not wanted.

Database restore cannot undo implicit-commit SQL, writes to MyISAM tables, external messages and payments, server-level changes, or edits after the backup. Rotate secrets that were sent outside the site.

== Uninstall ==

Uninstall removes this plugin's non-backup options, service role, planned tasks, audit entries, private checkpoint records, and all wpcmcp_ capabilities granted to users and roles. The service account, managed plugins and child themes stay. It keeps backup files and backup metadata by default. Define `WPCMCP_DELETE_BACKUPS_ON_UNINSTALL` as boolean `true` in `wp-config.php` to remove plugin-managed backup files during uninstall.

== Changelog ==

= 1.0.0 =
* Release the complete ability catalog and document endpoints, safeguards, integrations, and uninstall behavior.
* Publish versioned plugin metadata and retain backups by default when uninstalling.

== Upgrade Notice ==

= 1.0.0 =
Review the release security notes before enabling code execution or restoring a backup.
