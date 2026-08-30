=== WP Control MCP ===
Contributors: mostafa-ghanem
Tags: mcp, ai, abilities, elementor, automation, audit
Requires at least: 6.9
Requires PHP: 7.4
Stable tag: 0.1.0
License: GPLv2 or later

Secure MCP-ready WordPress control abilities with audit logging, snapshots, rollback and targeted Elementor editing.

== Description ==

WP Control MCP registers production-oriented WordPress Abilities and exposes them through the official WordPress MCP Adapter.

Phase 1 abilities:
* health-check
* list-content
* get-content
* update-content
* get-elementor-tree
* update-elementor-settings
* list-snapshots
* restore-snapshot
* list-audit-log

Write operations automatically create safety snapshots and log an audit event.

== Requirements ==

* WordPress 6.9+
* PHP 7.4+
* Official WordPress MCP Adapter plugin
* HTTPS strongly recommended

== Installation ==

1. Install and activate the official MCP Adapter plugin.
2. Upload and activate WP Control MCP.
3. Open Tools > WP Control MCP.
4. Generate a token for a dedicated service user.
5. Configure your MCP client to use the displayed custom endpoint `/wp-json/wp-control-mcp/mcp` and Bearer token.

== Security ==

The plugin never provides arbitrary PHP eval, arbitrary shell execution, or unrestricted filesystem tools. Its Bearer token is accepted only on /wp-json/mcp/* and /wp-json/wp-control/* routes.
