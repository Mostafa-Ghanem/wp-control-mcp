# Grenada WP Control MCP

**Release 1.4.0** is a WordPress plugin that exposes site diagnostics and controlled site operations through the WordPress Abilities API and the official WordPress MCP Adapter.

Requires WordPress 6.9 or newer, PHP 7.4 or newer, and the official `mcp-adapter` plugin. Third-party providers such as Elementor, Redirection, WPML, WooCommerce, and form plugins are optional; their tools appear only when their supported APIs are available and the current user has permission.

## Installation & Quick Start

1. **Download the release ZIP:** grab `wp-control-mcp.zip` from [GitHub Releases (v1.4.0)](https://github.com/Mostafa-Ghanem/wp-control-mcp/releases/tag/v1.4.0).
2. **Install the required MCP Adapter:** install and activate the official WordPress MCP Adapter (`mcp-adapter`) plugin. WordPress enforces this dependency via `Requires Plugins: mcp-adapter` before activation.
3. **Upload and activate Grenada WP Control:** in WordPress Admin, go to **Plugins → Add New → Upload Plugin**, upload `wp-control-mcp.zip`, and click **Activate**.
4. **Verify readiness:** open **Settings → MCP Setup** to run the built-in health checks, create a dedicated user with the `grenada_mcp_service` role if needed, and copy your site's endpoint URLs.
5. **Connect your MCP client:** point your client over HTTPS to `/wp-json/wp-control-mcp/meta` (recommended for the full ability catalog) or `/wp-json/wp-control-mcp/mcp` (frozen compatibility list), and authenticate with either:
   - **OAuth 2.1** — register the client under **Settings → OAuth Clients** (requires pretty permalinks and HTTPS), or
   - **Application Password** — generated on the dedicated service account's WordPress profile.
6. **Optional administration pages:**
   - **Settings → MCP Guardrails** — configure fail-closed write guardrails (protect specific pages, post types, or abilities) and control managed plugin code writes.
   - **Tools → MCP Audit Log** — inspect write audit records, restorable checkpoints, and CSV exports (read-only).
   - **Settings → MCP Capabilities** — grant or revoke `wpcmcp_manage_backups` and `wpcmcp_view_audit` on an administrator account.

## MCP endpoints

- `/wp-json/wp-control-mcp/mcp` is the frozen compatibility server for the original MCP connections. Its tool list stays fixed so existing clients keep their current names.
- `/wp-json/wp-control-mcp/meta` provides discovery and execution for the newer ability catalog. Start with search, request schemas for the returned names, then execute schema-compliant calls. The catalog is filtered by the authenticated user's permissions.

WordPress handles authentication and capability checks. Use a dedicated WordPress service account and HTTPS. A client signs in in one of two ways:

- **Application Password** of the service account. It has no scope limit; only the capabilities of the account count.
- **OAuth 2.1** in the browser, with PKCE and the scopes `read`, `write` and `danger`. Clients are registered, and connections revoked, under **Settings → OAuth Clients**. This needs pretty permalinks and HTTPS. See [oauth-server](docs/abilities/oauth-server.md) and [oauth-resource](docs/abilities/oauth-resource.md).

Each ability applies its own permission checks in addition to the endpoint's authenticated `edit_pages` requirement.

## Capabilities

- Read and manage pages, posts, custom post types, taxonomies, terms, revisions, and supported Elementor content, including batch Elementor authoring (`elementor-page-create`, `elementor-edit`), widget schema discovery (`elementor-widget-schema`), server-side preview checks (`elementor-preview-check`), and administrator-only global kit color/typography updates (`elementor-update-kit`). See [docs/playbook-elementor.md](docs/playbook-elementor.md).
- Start a session with a compact site briefing (`site-context-get`), upload re-encoded metadata-stripped images (`media-upload`), and purge LiteSpeed Cache or WP Rocket page caches (`cache-purge`; `cache-purge-all` for administrators).
- Enforce fail-closed write guardrails (`guardrail-list`, **Settings → MCP Guardrails**, and `WPCMCP_GUARDRAILS`), review audit logs and checkpoints (**Tools → MCP Audit Log**), check connection readiness (**Settings → MCP Setup**), and grant or revoke backup/audit capabilities (**Settings → MCP Capabilities**).
- Duplicate editable pages and eligible posts into drafts, list media attachments, and read one Elementor widget without returning a full page tree.
- Inspect menus and header sources, manage supported redirects, scan links, and read or update supported SEO metadata.
- Read WPML translation groups and create or link translation drafts.
- Read supported form definitions and entries, and create or update Contact Form 7 forms.
- Review audit entries and checkpoints, restore supported revisions and checkpoints, update media alt text, and use page lifecycle tools.
- Run diagnostics for performance and security, manage the supported child themes and inactive managed plugins, and restrict anonymous user enumeration.
- Create verified database and file backups, inspect backup jobs, prune old backups, and restore a complete database plus selected file parts.
- Read Google Search Console, GA4, and Semrush reports. Optional profiles expose allowlisted abilities of WordPress core, Elementor and WooCommerce. Each is off until an administrator enables it under **Settings → External Ability Profiles**. See [external-bridge](docs/abilities/external-bridge.md), [woocommerce](docs/abilities/woocommerce.md) and [woocommerce-sensitive](docs/abilities/woocommerce-sensitive.md) (orders, refunds, customers and settings).

The complete registered ability inventory is listed below and comes from `tests/manifest/*.txt`. Each ability name is shown once.

The abilities of other plugins that a profile exposes are not in that list; they are in the documents of the profiles.

## Constants for wp-config.php

| Constant | Purpose |
|---|---|
| `WPCMCP_BACKUP_DIR` | Absolute backup folder outside the web root. Without it, a protected folder in uploads is used. |
| `WPCMCP_ALLOW_CODE_EXECUTION` | Boolean `true` opens the first lock of code execution. |
| `WPCMCP_CODE_LOG` | Absolute log file outside the web root. Code execution refuses to run without it. |
| `WPCMCP_WPCLI_PATH` | Full path of the WP-CLI program for `code-run-wpcli`. |
| `WPCMCP_GOOGLE_KEY_FILE` | Service account key file for Search Console and GA4, outside the web root. |
| `WPCMCP_SEMRUSH_KEY` | Semrush API key. |
| `WPCMCP_SEMRUSH_DAILY_UNITS` | Most Semrush units per day. Default 1000. |
| `WPCMCP_DELETE_BACKUPS_ON_UNINSTALL` | Boolean `true` deletes the backups on uninstall. |
| `WPCMCP_GUARDRAILS` | JSON string or PHP array of locked write-guardrail rules (or object with `rules` and `managed_code`). Rules from this constant cannot be removed in wp-admin. |
| `WPCMCP_GITHUB_TOKEN` | Read-only GitHub token for plugin update checks. Needed only when the release repository is private. |

## Write and restore behavior

Where an ability uses the shared write guard, it requires strict confirmation and a fresh state hash, checkpoints the prior state, verifies the result, and writes an audit record. Other abilities use their documented provider-specific confirmation fields. A dry run previews the current state when that ability supports one. Check the ability schema before calling it.

Checkpoint restore covers only the state documented for that ability. It does not undo effects outside that state. The backup restore operation replaces the database and selected file parts with an older snapshot; later orders, form entries, comments, and edits can be lost. It refuses network installs, makes a fresh safety backup first, and disconnects all OAuth clients. Restore on staging first.

The page trash and restore tools refuse when `EMPTY_TRASH_DAYS` is zero or unavailable. With Trash disabled, `wp_trash_post()` permanently deletes a page. Since WordPress 5.6, `wp_untrash_post()` restores a page to draft by default unless a site filter changes its status.

## Code execution

The `code-run-*` and `code-query-sql` tools, for PHP, SQL and local WP-CLI, work only behind four locks:

1. `WPCMCP_ALLOW_CODE_EXECUTION` must be the boolean `true` constant in `wp-config.php`.
2. Exactly one named administrator may hold the `wpcmcp_execute_code` capability directly on that account. The account must also have `manage_options`; on multisite it must be a super administrator. The MCP service role does not receive these capabilities.
3. The administrator must open a password-confirmed execution window in **Tools → Code Execution Gate**. The window lasts from 15 to 60 minutes, sends an email to the site administrator, and can be closed immediately.
4. Each execution must pass `confirm: true` and the SHA-256 returned by a dry run for the exact submitted code or command.

The gate also requires a verified database backup no older than 15 minutes before a write runner starts. It rechecks the locks and backup immediately before execution. The PHP tool runs arbitrary PHP with the privileges of the WordPress process; it is not a sandbox. Reported risky PHP calls are warnings and do not block execution.

**The locks do not cover managed plugins.** `plugin-update-managed-file` writes any PHP that parses into the main file of an inactive `grenada-managed-*` plugin, and `plugin-activate` runs it. Both need only `wpcmcp_manage_extensions`, which the service role has, and `confirm: true`. Whoever controls the service account can therefore run PHP on the site. To prevent that, take the capability away from the account itself, because the role gets it back at every request: `wp eval 'get_user_by( "login", "SERVICE-USER" )->add_cap( "wpcmcp_manage_extensions", false );'`. An OAuth client needs the `danger` scope for these two tools.

The gate writes the full code and up to 64 KB of its output to a private audit entry, `WPCMCP_CODE_LOG` and the PHP error log. Known secrets are masked.

Execution is not a transaction. A backup restore cannot undo SQL changes that implicitly commit, writes to MyISAM tables, messages or webhooks sent to other services, payments or refunds, server settings, data on other sites, or changes made after the backup. Secrets sent elsewhere must be rotated separately.

## Uninstall and backups

Uninstall removes this plugin's non-backup options (including guardrails and media-upload tickets), transients (including the purge-all lock), service role, planned tasks (including `wpcmcp_media_upload_cleanup`), audit entries, private checkpoint records, `_wpcmcp_source_sha256` attachment meta, password-try user meta (`_wpcmcp_guardrails_pw_tries`, `_wpcmcp_capability_pw_tries`), and every `wpcmcp_*` capability granted to a user or role. On a network it does so on every site. The service account itself, managed plugins and child themes, and the file `WPCMCP_CODE_LOG` stay; delete them by hand. Backup files and their job metadata are retained by default. To delete plugin-managed backups when uninstalling, define this constant as boolean `true` in `wp-config.php`:

```php
define( 'WPCMCP_DELETE_BACKUPS_ON_UNINSTALL', true );
```

It removes the protected folder in uploads, and in `WPCMCP_BACKUP_DIR` only the backups that this site made, so another site can use the same folder. Nothing is deleted while a restore is unfinished; run its recovery command first. If something cannot be deleted, the list of backups stays.

## Local verification

Run `bash tests/verify.sh` from the repository root. The acceptance suite uses in-memory WordPress stubs; it checks plugin logic and does not prove behavior on a real WordPress site. Answer sizes measured with the stubs: `site-context-get` 662 bytes on a small site and 1890 bytes on one with 100 plugins, 40 colors and 20 languages (limit 2048 bytes); `elementor-edit` 5045 bytes for the largest answer to 50 operations. The Phase 9 tools, backup restore and external integrations have not been validated on a live or staging site as part of this release; the staging checks of `tests/staging/phase9/` (`run.sh Z02` runs all of them) are still to be run.

## Changelog

### 1.4.0
- `rank-math-seo-audit`: a read-only list of published items with a missing title, description or focus keyword, or noindex, with paging and an optional WPML or Polylang language.
- `rank-math-indexnow-submit`: send 1 to 20 of the site's own URLs or posts to IndexNow through Rank Math. It cannot be undone.
- FAQPage and Product schema in `seo-content-*`. Any schema saved on a WooCommerce product replaces Rank Math's automatic product schema for it.
- `rank-math-module-set` also switches `llms-txt`, `instant-indexing`, `woocommerce` and `acf`.
- `rank-math-settings-*`: opening hours, coordinates, price range, about and contact pages, llms.txt, and the virtual robots.txt. A rule that blocks the whole site needs `acknowledge_robots_block_all: true`, and edits are refused while a physical robots.txt file exists.

### 1.3.1
- Fix the Rank Math module, sitemap, redirection and 404 tools on sites where the Rank Math setup was never connected or skipped; Rank Math creates no module manager in that state.
- These tools now return `setup_pending`. When it is true, changes are stored but Rank Math runs none of its features until its setup is connected or skipped in wp-admin.

### 1.3.0
- Site settings: `site-settings-get` and `site-settings-update` for the title, tagline, site icon and front page.
- Astra 4.14.5 and later 4.x releases: `astra-settings-get` and `astra-settings-update` for fonts, font sizes, line heights, container and sidebar layouts, also with a child theme.
- WPML: `wpml-strings-search` and `wpml-string-translate` for String Translation, `wpml-menu-translations-get` and `wpml-menu-link` for menus.
- Elementor: settings of existing sections and columns, reviewed new keys in `elementor-update-widget`, and the `nav-menu` widget.
- Rank Math modules now load for REST requests, so its tools also work over MCP.

### 1.2.0
- Rank Math: extended on-page fields in `seo-get-meta`, `seo-update-meta` and `seo-content-*` (robots, social, schema, primary term), module activation, redirections, the 404 log, and global sitemap, titles and general settings (`rank-math-settings-get`, `rank-math-settings-update`).
- Elementor: `elementor-page-create` follows the template and layout the site already uses (send `template: default` for the old choice), and `elementor-preview-check`, `elementor-edit` and `wordpress-publish-page` have an optional preflight.
- A `seo` guardrail area, and plugin updates from GitHub releases (`WPCMCP_GITHUB_TOKEN` for a private repository).

### 1.1.0
- Safe Elementor authoring: exact tree preservation without `unfiltered_html`, `elementor-widget-schema`, `elementor-page-create`, `elementor-edit` (draft and live with render check), `elementor-preview-check`, and administrator-only `elementor-update-kit`.
- Fail-closed write guardrails (`guardrail-list`, `WPCMCP_GUARDRAILS`, **Settings → MCP Guardrails** with managed-code switch), compact `site-context-get` briefing, safe `media-upload`, and LiteSpeed Cache / WP Rocket `cache-purge` and `cache-purge-all`.
- wp-admin pages: **Tools → MCP Audit Log** and **Settings → MCP Setup** (both read-only), and **Settings → MCP Capabilities** to give or take back the backup and audit capabilities, plus full uninstall cleanup of tickets, guardrails, purge lock, cron hooks, and metadata.

### 1.0.0
- Initial release of the frozen `/mcp` compatibility server, `/meta` discovery and execution server, OAuth 2.1, backups, code execution gate, and external ability bridge.

## Notes on the older abilities

- **Pages:** creating makes a draft, updating never publishes, and publishing is a separate tool. A change to a published page also needs `confirm_live: true`.
- **Managed plugins and child themes:** only `grenada-managed-*`, only the main plugin file, `style.css` and `theme.json`, and only while the plugin is inactive. Every write needs `expected_sha256`.
- **SEO meta:** exactly one of Yoast SEO and Rank Math must be active. The service user needs `rank_math_onpage_general` and `rank_math_onpage_advanced`, or `wpseo_edit_advanced_metadata` for the Yoast canonical URL. An empty string removes the value.
- **Redirects:** need `manage_options` and the Redirection plugin. A rule that could make a loop is refused, so anchor regular expressions with `^` and `$`. Sites with more than 5,000 redirects are refused.
- **User enumeration:** off until enabled. It blocks anonymous requests to `/wp/v2/users` and the core users sitemap. It does not cover author archives (`/?author=N`), oEmbed author names, or the author sitemaps of Yoast SEO and Rank Math, and it stops when this plugin is deactivated.

## Ability inventory

### [admin-capabilities](docs/abilities/admin-capabilities.md)
- wp-admin page (**Settings → MCP Capabilities**); no abilities.

### [admin-setup](docs/abilities/admin-setup.md)
- wp-admin page (**Settings → MCP Setup**) and Site Health check; no abilities.

### [astra-settings](docs/abilities/astra-settings.md)
- `grenada-wp-control/astra-settings-get`
- `grenada-wp-control/astra-settings-update`

### [audit-read](docs/abilities/audit-read.md)
- `grenada-wp-control/audit-list`
- `grenada-wp-control/checkpoint-list`

### [audit-viewer](docs/abilities/audit-viewer.md)
- wp-admin page (**Tools → MCP Audit Log**); no abilities.

### [backup-files](docs/abilities/backup-files.md)
- `grenada-wp-control/backup-files-create`
- `grenada-wp-control/backup-prune`

### [backup-restore](docs/abilities/backup-restore.md)
- `grenada-wp-control/backup-restore`

### [backup](docs/abilities/backup.md)
- `grenada-wp-control/backup-create`
- `grenada-wp-control/backup-list`
- `grenada-wp-control/backup-status`

### [cache-purge](docs/abilities/cache-purge.md)
- `grenada-wp-control/cache-purge`
- `grenada-wp-control/cache-purge-all`

### [checkpoint-info](docs/abilities/checkpoint-info.md)
- Shared checkpoint metadata and output contract; no abilities.

### [code-gate](docs/abilities/code-gate.md)
- `grenada-wp-control/code-status`

### [code-php](docs/abilities/code-php.md)
- `grenada-wp-control/code-run-php`

### [code-sql](docs/abilities/code-sql.md)
- `grenada-wp-control/code-query-sql`
- `grenada-wp-control/code-run-sql`

### [code-wpcli](docs/abilities/code-wpcli.md)
- `grenada-wp-control/code-run-wpcli`

### [content-read](docs/abilities/content-read.md)
- `grenada-wp-control/content-get`
- `grenada-wp-control/content-list`
- `grenada-wp-control/post-type-list`

### [content-write](docs/abilities/content-write.md)
- `grenada-wp-control/content-create`
- `grenada-wp-control/content-restore`
- `grenada-wp-control/content-set-status`
- `grenada-wp-control/content-trash`
- `grenada-wp-control/content-update`

### [elementor-document](docs/abilities/elementor-document.md)
- Shared Elementor document state, exact restore and widget policy; no abilities.

### [elementor-edit](docs/abilities/elementor-edit.md)
- `grenada-wp-control/elementor-edit`

### [elementor-kit](docs/abilities/elementor-kit.md)
- `grenada-wp-control/elementor-update-kit`

### [elementor-page-create](docs/abilities/elementor-page-create.md)
- `grenada-wp-control/elementor-page-create`

### [elementor-preview](docs/abilities/elementor-preview.md)
- `grenada-wp-control/elementor-preview-check`

### [elementor-widget-read](docs/abilities/elementor-widget-read.md)
- `grenada-wp-control/elementor-get-widget`

### [elementor-widget-schema](docs/abilities/elementor-widget-schema.md)
- `grenada-wp-control/elementor-widget-schema`

### [forms-read](docs/abilities/forms-read.md)
- `grenada-wp-control/form-entry-get`
- `grenada-wp-control/form-entry-list`
- `grenada-wp-control/form-list`

### [forms-write](docs/abilities/forms-write.md)
- `grenada-wp-control/form-create`
- `grenada-wp-control/form-update`

### [ga4](docs/abilities/ga4.md)
- `grenada-wp-control/ga4-run-report`
- `grenada-wp-control/ga4-realtime`

### [google-auth](docs/abilities/google-auth.md)
- `grenada-wp-control/google-connection-status`

### [guardrails-admin](docs/abilities/guardrails-admin.md)
- wp-admin page (**Settings → MCP Guardrails**); no abilities.

### [guardrails](docs/abilities/guardrails.md)
- `grenada-wp-control/guardrail-list`

### [header-read](docs/abilities/header-read.md)
- `grenada-wp-control/header-get`

### Legacy compatibility server ([Elementor widget updates](docs/abilities/elementor-widget-update.md))
- `grenada-wp-control/debug-get-wp-debug-status`
- `grenada-wp-control/elementor-clear-cache`
- `grenada-wp-control/elementor-get-page-structure`
- `grenada-wp-control/elementor-get-site-settings`
- `grenada-wp-control/elementor-get-widget-tree`
- `grenada-wp-control/elementor-regenerate-css`
- `grenada-wp-control/elementor-update-widget`
- `grenada-wp-control/media-list-missing-alt`
- `grenada-wp-control/media-update-alt`
- `grenada-wp-control/performance-check-autoloaded-options`
- `grenada-wp-control/performance-check-cron`
- `grenada-wp-control/performance-check-object-cache`
- `grenada-wp-control/performance-run-audit`
- `grenada-wp-control/plugin-activate`
- `grenada-wp-control/plugin-create-managed`
- `grenada-wp-control/plugin-deactivate`
- `grenada-wp-control/plugin-get-info`
- `grenada-wp-control/plugin-list`
- `grenada-wp-control/plugin-run-tests`
- `grenada-wp-control/plugin-update-managed-file`
- `grenada-wp-control/redirect-create`
- `grenada-wp-control/redirect-list`
- `grenada-wp-control/security-check-debug-exposure`
- `grenada-wp-control/security-check-file-permissions`
- `grenada-wp-control/security-restrict-user-enumeration`
- `grenada-wp-control/security-run-audit`
- `grenada-wp-control/seo-get-meta`
- `grenada-wp-control/seo-update-meta`
- `grenada-wp-control/theme-check-template-errors`
- `grenada-wp-control/theme-create-child-theme`
- `grenada-wp-control/theme-get-active`
- `grenada-wp-control/theme-get-managed-file`
- `grenada-wp-control/theme-list`
- `grenada-wp-control/theme-update-managed-file`
- `grenada-wp-control/wordpress-create-page`
- `grenada-wp-control/wordpress-get-page`
- `grenada-wp-control/wordpress-get-site-health`
- `grenada-wp-control/wordpress-get-site-info`
- `grenada-wp-control/wordpress-list-pages`
- `grenada-wp-control/wordpress-publish-page`
- `grenada-wp-control/wordpress-restore-page`
- `grenada-wp-control/wordpress-trash-page`
- `grenada-wp-control/wordpress-update-page`

### [link-check](docs/abilities/link-check.md)
- `grenada-wp-control/link-scan-start`
- `grenada-wp-control/link-scan-status`
- `grenada-wp-control/link-scan-results`

### [menus-read](docs/abilities/menus-read.md)
- `grenada-wp-control/menu-get`
- `grenada-wp-control/menu-list`
- `grenada-wp-control/menu-location-list`

### [menus-write](docs/abilities/menus-write.md)
- `grenada-wp-control/menu-create`
- `grenada-wp-control/menu-item-save`
- `grenada-wp-control/menu-item-delete`
- `grenada-wp-control/menu-reorder`
- `grenada-wp-control/menu-location-assign`

### [media-read](docs/abilities/media-read.md)
- `grenada-wp-control/media-list`

### [media-upload](docs/abilities/media-upload.md)
- `grenada-wp-control/media-upload`

### [meta-tools](docs/abilities/meta-tools.md)
- `grenada-wp-control/tools-execute`
- `grenada-wp-control/tools-get-schemas`
- `grenada-wp-control/tools-search`

### [page-duplicate](docs/abilities/page-duplicate.md)
- `grenada-wp-control/page-duplicate`

### [rank-math-operations](docs/abilities/rank-math-operations.md)
- `grenada-wp-control/rank-math-modules-list`
- `grenada-wp-control/rank-math-module-set`
- `grenada-wp-control/rank-math-indexnow-submit`
- `grenada-wp-control/rank-math-redirections-list`
- `grenada-wp-control/rank-math-redirection-create`
- `grenada-wp-control/rank-math-redirection-update`
- `grenada-wp-control/rank-math-redirection-delete`
- `grenada-wp-control/rank-math-404-list`

### [rank-math-settings](docs/abilities/rank-math-settings.md)
- `grenada-wp-control/rank-math-settings-get`
- `grenada-wp-control/rank-math-settings-update`

### [redirect-manage](docs/abilities/redirect-manage.md)
- `grenada-wp-control/redirect-update`
- `grenada-wp-control/redirect-delete`

### [revisions-read](docs/abilities/revisions-read.md)
- `grenada-wp-control/revision-diff`
- `grenada-wp-control/revision-list`

### [rollback](docs/abilities/rollback.md)
- `grenada-wp-control/checkpoint-restore`
- `grenada-wp-control/revision-restore`

### [search-console](docs/abilities/search-console.md)
- `grenada-wp-control/gsc-site-list`
- `grenada-wp-control/gsc-search-analytics`
- `grenada-wp-control/gsc-sitemap-list`
- `grenada-wp-control/gsc-url-inspect`

### [semrush](docs/abilities/semrush.md)
- `grenada-wp-control/semrush-domain-overview`
- `grenada-wp-control/semrush-organic-keywords`
- `grenada-wp-control/semrush-units`

### [seo-content](docs/abilities/seo-content.md)
- `grenada-wp-control/seo-content-get`
- `grenada-wp-control/seo-content-update`
- `grenada-wp-control/rank-math-seo-audit`

### [site-context](docs/abilities/site-context.md)
- `grenada-wp-control/site-context-get`

### [site-settings](docs/abilities/site-settings.md)
- `grenada-wp-control/site-settings-get`
- `grenada-wp-control/site-settings-update`

### [terms](docs/abilities/terms.md)
- `grenada-wp-control/taxonomy-list`
- `grenada-wp-control/term-list`
- `grenada-wp-control/term-create`
- `grenada-wp-control/content-set-terms`

### [theme-builder](docs/abilities/theme-builder.md)
- `grenada-wp-control/site-part-list`

### [wpml-menus](docs/abilities/wpml-menus.md)
- `grenada-wp-control/wpml-menu-translations-get`
- `grenada-wp-control/wpml-menu-link`

### [wpml-read](docs/abilities/wpml-read.md)
- `grenada-wp-control/wpml-language-list`
- `grenada-wp-control/wpml-translation-get`

### [wpml-strings](docs/abilities/wpml-strings.md)
- `grenada-wp-control/wpml-strings-search`
- `grenada-wp-control/wpml-string-translate`

### [wpml-write](docs/abilities/wpml-write.md)
- `grenada-wp-control/wpml-translation-create`
- `grenada-wp-control/wpml-translation-link`
