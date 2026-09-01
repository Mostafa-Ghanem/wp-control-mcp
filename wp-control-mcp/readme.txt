=== Grenada WP Control ===
Contributors: mostafa-ghanem
Requires at least: 6.9
Requires PHP: 7.4
Stable tag: 0.2.0-phase1
License: GPLv2 or later

Minimal read-only WordPress MCP control plane built on the official WordPress MCP Adapter.

== Description ==

Phase 1 exposes exactly four read-only abilities:

* Get site info
* List pages
* Get page
* Get site health

Requires the official mcp-adapter plugin and native WordPress authentication.

== Installation ==

1. Install and activate official WordPress mcp-adapter 0.6.1+.
2. Install and activate Grenada WP Control.
3. Create a dedicated WordPress service user with edit_pages.
4. Create an Application Password for that service user.
5. Test /wp-json/wp-control-mcp/mcp using the MCP initialize/session flow.

== Changelog ==

= 0.2.0-phase1 =
* Rebuilt Phase 1 as four read-only, typed WordPress Abilities.
* Uses official HttpTransport custom MCP server.
* Uses native WordPress authentication.
* Removes Phase 2+ write, Elementor-write, snapshot, audit, and custom token behavior from the active Phase 1 package.
