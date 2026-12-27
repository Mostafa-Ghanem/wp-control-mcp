=== Grenada WP Control ===
Contributors: grenada
Tags: mcp, abilities, wordpress, diagnostics
Requires at least: 6.9
Requires PHP: 7.4
Requires Plugins: mcp-adapter
Stable tag: 1.4.0
License: GPLv2 or later

Authenticated WordPress diagnostics and controlled site operations through the WordPress Abilities API and the official WordPress MCP Adapter.

== Description ==

Grenada WP Control provides two MCP endpoints. The original endpoint keeps its compatibility tool list stable. The meta endpoint searches the permission-filtered ability catalog, returns schemas, and executes calls. WordPress authentication and the capability checks on each ability protect both endpoints.

Features include content, menus, redirects, SEO, revisions, Elementor authoring and kit updates, WPML tools, compact site-context briefings, safe image uploads, LiteSpeed Cache and WP Rocket cache purges, write guardrails, wp-admin setup/audit/capability pages, supported form entry reads and Contact Form 7 edits, audit and checkpoint restore, performance and security diagnostics, verified database and file backups, and read-only Google Search Console, GA4 and Semrush reports. Optional external ability profiles can expose allowlisted provider tools.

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

Uninstall removes this plugin's non-backup options (including guardrails and media upload tickets), transients (including the purge-all lock), service role, planned tasks, audit entries, private checkpoint records, `_wpcmcp_source_sha256` attachment meta, password-try user meta, and all wpcmcp_ capabilities granted to users and roles. The service account, managed plugins and child themes stay. It keeps backup files and backup metadata by default. Define `WPCMCP_DELETE_BACKUPS_ON_UNINSTALL` as boolean `true` in `wp-config.php` to remove plugin-managed backup files during uninstall.

== Changelog ==

= 1.4.0 =
* Add `rank-math-seo-audit`, a read-only list of published items with a missing title, description or focus keyword, or noindex, with paging and an optional WPML or Polylang language.
* Add `rank-math-indexnow-submit`, which sends 1 to 20 of the site's own URLs or posts to IndexNow through Rank Math. It cannot be undone.
* Add FAQPage and Product to the schema types of the SEO content tools.
* Switch four more Rank Math modules: llms.txt, Instant Indexing, WooCommerce and ACF.
* Add Rank Math settings for opening hours, coordinates, price range, about and contact pages, llms.txt and the virtual robots.txt. A robots.txt rule that blocks the whole site needs its own acknowledgement, and edits are refused while a physical robots.txt file exists.

= 1.3.1 =
* Fix the Rank Math module, sitemap, redirection and 404 tools on sites where the Rank Math setup was never connected or skipped. Rank Math creates no module manager in that state, so every module was reported as unavailable.
* Report that state as `setup_pending`: changes are stored, but Rank Math runs none of its features until its setup is connected or skipped in wp-admin.

= 1.3.0 =
* Add guarded site settings (title, tagline, site icon, front page) and Astra settings (fonts, sizes, line heights, container and sidebar layouts; Astra 4.14.5 or a later 4.x release).
* Add WPML String Translation search and translation, and WPML menu translation reads and links.
* Edit the settings of existing Elementor sections and columns, add reviewed new keys in `elementor-update-widget`, and support the `nav-menu` widget.
* Load the Rank Math modules for REST requests, so that its tools work over MCP.

= 1.2.0 =
* Add Rank Math support: extended on-page fields (robots, social, schema, primary term), module activation, redirections, the 404 log and global sitemap, titles and general settings, all through the guarded write path.
* Match new Elementor pages to the template and layout that the site already uses, and add an optional preflight to `elementor-preview-check`, `elementor-edit` and `wordpress-publish-page`.
* Add the `seo` guardrail area and update checks against GitHub releases (set `WPCMCP_GITHUB_TOKEN` for a private repository).

= 1.1.0 =
* Add safe Elementor authoring (`elementor-widget-schema`, `elementor-page-create`, `elementor-edit` for drafts and live pages, `elementor-preview-check`, and administrator-only `elementor-update-kit`) with exact tree preservation and rollback.
* Add fail-closed write guardrails (`guardrail-list`, `WPCMCP_GUARDRAILS`, Settings > MCP Guardrails), compact `site-context-get` briefing, safe `media-upload`, and LiteSpeed Cache / WP Rocket `cache-purge` and `cache-purge-all`.
* Add wp-admin pages for Setup, Audit Log, Guardrails, and Capabilities, and extend uninstall cleanup to remove tickets, guardrails, purge locks, scheduled cleanup hooks, and plugin post/user meta.

= 1.0.0 =
* Release the complete ability catalog and document endpoints, safeguards, integrations, and uninstall behavior.
* Publish versioned plugin metadata and retain backups by default when uninstalling.

== Upgrade Notice ==

= 1.4.0 =
Saving any schema, including FAQPage, on a WooCommerce product stops Rank Math's automatic product schema for it. Send `type: none` to bring the automatic one back.

= 1.3.1 =
When the Rank Math tools return `setup_pending: true`, open Rank Math in wp-admin and connect or skip its setup. Until then its sitemap, redirections and meta output stay off.

= 1.3.0 =
The new site and Astra settings tools need `manage_options`, which the service role does not have. Existing guardrails for the front page, pages and post types also block them.

= 1.2.0 =
New Elementor pages now follow the site's usual template when no template is given; send `template: default` to keep the old choice.

= 1.1.0 =
Review Settings > MCP Guardrails, Settings > MCP Capabilities, and docs/SECURITY.md before enabling live Elementor edits or global kit updates.

= 1.0.0 =
Review the release security notes before enabling code execution or restoring a backup.
