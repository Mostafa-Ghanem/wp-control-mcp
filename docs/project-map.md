# Project map

Read this and your task file. You should not need to read the rest of the repo.

## What it is

A WordPress plugin (`wp-control-mcp/`) that registers abilities with the WordPress Abilities API. The official MCP Adapter plugin turns them into MCP tools. Needs WordPress 6.9 and PHP 7.4 or later. Ability names start with `grenada-wp-control/`; the MCP tool name has `-` instead of `/`.

| Endpoint | Tools | Status |
|---|---|---|
| `/wp-json/wp-control-mcp/mcp` | the 43 abilities up to Phase 7, one tool each | frozen, so that existing connections keep working |
| `/wp-json/wp-control-mcp/meta` | `tools-search`, `tools-get-schemas`, `tools-execute` | built in M01; every new ability is reached here |

## Key files

| File | What it holds |
|---|---|
| `wp-control-mcp.php` | loads every class file, in order |
| `includes/class-wpcmcp-plugin.php` | hooks; `register_mcp_server()` creates the `/mcp` server |
| `includes/class-wpcmcp-abilities.php` | names and registration of the older abilities. Do not add to it |
| `includes/class-wpcmcp-roles.php` | role `grenada_mcp_service` and its capabilities |
| `includes/class-wpcmcp-audit.php` | `WPCMCP_Audit::log()`; entries are private posts of type `wpcmcp_audit` with hashes, not content |
| `includes/class-wpcmcp-page-support.php` | `load_editable_page()`, conflict check, `lock_conflict()`, page schemas |
| `includes/class-wpcmcp-content-checkpoint.php` | checkpoints for media alt text and page trash |
| `includes/class-wpcmcp-code-checkpoint.php`, `-elementor-checkpoint.php` | checkpoints for managed files and Elementor data |
| `includes/class-wpcmcp-elementor-*.php` | Elementor read, write and helpers |
| `includes/class-wpcmcp-redirect-support.php` | Redirection plugin API, loop and duplicate checks |
| `includes/class-wpcmcp-seo-abilities.php` | Yoast and Rank Math meta for pages |
| `modules/<slug>/` | **all new work goes here** (after F01) |
| `modules/checkpoint-info/` | Phase 9 (V03): checkpoint description and output contract |
| `modules/site-context/` | Phase 9 (SC1): `site-context-get` and cache plugin detection |
| `modules/guardrails/`, `modules/guardrails-admin/` | Phase 9 (GR1, GR2): write guardrail engine and wp-admin settings |
| `modules/cache-purge/` | Phase 9 (CP1): LiteSpeed Cache and WP Rocket cache purge |
| `modules/audit-viewer/`, `modules/admin-setup/`, `modules/admin-capabilities/` | Phase 9 (AD2, AD1, AD3): wp-admin audit/checkpoint viewer, setup guide, capability toggles |
| `modules/elementor-document/`, `-widget-schema/`, `-preview/`, `-page-create/`, `-edit/`, `-kit/` | Phase 9 (ED1, EL1, PV1, EL3, EL4/EL5, KT1): Elementor document state, schema, preview, authoring, and kit updates |
| `modules/media-upload/` | Phase 9 (MU1): safe image upload |

`WPCMCP_Page_Support::lock_conflict( $post_id )` checks `_edit_lock` (`time:user_id`) using the `wp_check_post_lock_window` filter (default 150s) without calling wp-admin's `wp_check_post_lock()`. It refuses active locks for any user (including the current user) with HTTP 409 `wpcmcp_content_locked` and `retry_after`, and returns `true` when unlocked, expired, or malformed. It never sets or deletes a lock.

## Foundation contract (built by F01, used by every later task)

### A module

`modules/<slug>/module.php` returns an array and does nothing else:

```php
<?php
defined( 'ABSPATH' ) || exit;
return array(
	'slug'         => 'menus-read',                               // same as the folder name
	'files'        => array( 'class-wpcmcp-menus-read.php' ),     // loaded in this order
	'abilities'    => array( 'WPCMCP_Menus_Read', 'abilities' ),  // returns the list of definitions
	'service_caps' => array( 'wpcmcp_manage_menus' ),             // optional; from the allowlist in the registry
	'boot'         => array( 'WPCMCP_Menus_Read', 'boot' ),       // optional; add hooks here
);
```

One definition:

```php
array(
	'name'          => 'menu-get',        // without the prefix: lowercase words joined by "-", at least two
	'label'         => 'Get Menu',
	'description'   => 'What it does, what it needs, what to call first.',
	'mode'          => 'read',            // read | write | danger ("meta" only in meta-tools)
	'capability'    => 'wpcmcp_manage_menus',
	'callback'      => array( __CLASS__, 'get_menu' ),
	'input_schema'  => array( 'type' => 'object', 'properties' => array( /* … */ ), 'required' => array(), 'additionalProperties' => false ),
	'output_schema' => array( /* … */ ),
	'keywords'      => array( 'navigation', 'header' ),  // optional, for tools-search
	'destructive'   => false,             // optional
	'idempotent'    => true,              // optional
)
```

The registry refuses the whole module when a definition has no capability, no callable callback, a bad or duplicate name, or is `write` or `danger` without `confirm` in its schema. `danger` abilities are hidden from REST and from other MCP servers.

`WPCMCP_Module_Registry`: `load_all( $dir )`, `load_module( $dir )` (true or `WP_Error`), `register_abilities()`, `boot()`, `definitions()` (full name => definition), `errors()` (slug => `WP_Error`), `service_caps()`, `reset()` (tests only).

### Writes: always `WPCMCP_Guard::run_write()`

```php
return WPCMCP_Guard::run_write( array(
	'ability'       => 'menu-item-save',
	'operation'     => 'update',
	'resource_type' => 'menu',
	'resource_id'   => (string) $menu_id,
	'input'         => $input,
	'read'          => function () { … },          // state array, or WP_Error for "not found" or "forbidden"
	'apply'         => function ( $before ) { … }, // true or WP_Error
	'verify'        => function ( $after, $before ) { … }, // true or WP_Error
	'restore'       => function ( $before ) { … }, // true, WP_Error, or an array of facts for the client, e.g. id_changes
	'same'          => function ( $now, $before ) { … }, // optional bool; replaces the hash check after restore
) );
```

Order: strict `confirm === true` → `expected_state_hash` present → `read` → hash compared → checkpoint → `apply` → `read` → `verify` → audit. After a failure: `restore`, read again, compare the hash, audit `rolled_back` or `failed`. `dry_run: true` stops after `read` and wins over `confirm`.

- Build the input schema with `WPCMCP_Guard::write_schema( $properties, $required )`. It adds `confirm`, `dry_run`, `expected_state_hash`.
- `WPCMCP_Guard::state_hash( $state )`: SHA-256; key order does not matter, list order and types do.
- Success returns `applied, dry_run, state_hash, checkpoint_id, audit_request_id, before, after`. Pick what the client needs.
- Check object permissions (`edit_post` and so on) inside `read`.
- Give `same` when a correct restore cannot be identical: a post gets a new `modified_gmt`, and a recreated menu item or redirect gets a new ID. Compare everything else. An array returned by `restore` reaches the client as `restore_info`.

| Error code | Status | Extra data |
|---|---|---|
| `wpcmcp_confirmation_required`, `wpcmcp_state_hash_required` | 400 | |
| `wpcmcp_edit_conflict` | 409 | `current_state_hash` |
| `wpcmcp_checkpoint_failed` | 500 | nothing was written |
| `wpcmcp_write_failed` | 500 | `cause`, `rolled_back`, `restore_info`, `checkpoint_id`, `audit_request_id` |

`WPCMCP_State_Checkpoint`: `create( $type, $id, $ability, $state )`, `load( $checkpoint_id, $type, $id )`. Post type `wpcmcp_state_cp`; the payload is JSON in meta `_wpcmcp_state` with `resource_type`, `resource_id`, `ability`, `created_at`, `state`. Ten are kept per resource. Errors: `wpcmcp_state_checkpoint_missing`, `_mismatch`, `_corrupt`.

To let `checkpoint-restore` (V02) undo your type later, add to the filter `wpcmcp_checkpoint_restorers`: `$list['menu'] = array( 'read' => fn( $id ), 'restore' => fn( $id, $state ), 'same' => fn( $now, $state ), 'public' => fn( $state ) )` (written as closures for PHP 7.4). The optional `public` callback returns a sanitized view for `before` and `after` (used by Elementor, kit, and bridged restores so raw trees or settings are never returned). The optional `verify` (`fn( $after, $state, $before )`) replaces `same` as the check after a restore. When `restore` returns an array of facts, `css_regenerated` and `cache_purge_suggested` become fields of the answer.

### Phase 9 filters and external-bridge profile keys

- `wpcmcp_guardrail_targets`: maps full ability name → `fn( $input )` → `array( 'posts' => int[], 'types' => string[], 'areas' => string[] )` or `null` (unknown target; fails closed when any scoped guardrail is active).
- `wpcmcp_guard_write_allowed`: second-layer guardrail check inside `WPCMCP_Guard::run_write()`, returning `true` or `WP_Error` before any checkpoint or write runs.
- `wpcmcp_active_guardrails`: returns short summary items of active guardrail rules for `site-context-get`.
- External-bridge profile entries (`modules/external-bridge/profiles/*.php`) may also define `resource` (`fn( $input )` returning `array( 'type' => string, 'id' => string )` or `WP_Error`, storing restorable checkpoints under that type/ID using the registered restorer's `public` view) and `targets` (`fn( $input )`, registered automatically on `wpcmcp_guardrail_targets`).

## Rules that are easy to get wrong

- `update_post_meta()`, `wp_insert_post()` and `wp_update_post()` remove slashes. Pass `wp_slash( $value )`, or backslashes and quotes are lost.
- Post type names have at most 20 characters. A longer one fails without an error.
- `wp_trash_post()` deletes for good when `EMPTY_TRASH_DAYS` is 0.
- `offset` beats `paged` in `WP_Query`.
- `wp_get_ability()` raises a notice for unknown names. Check `wp_has_ability()` first.
- Return `WP_Error( 'wpcmcp_…', message, array( 'status' => … ) )`. Never put passwords, keys, file paths or exception messages in it.
- An ability's `annotations` are hints for the client. They protect nothing.
- PHP 7.4: no `match`, enums, named arguments, constructor promotion, `str_contains()` or union types.

## Tests

Windows, in Git Bash, from the repo root:

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh N01        # one task
bash tests/acceptance/run.sh            # all acceptance tests, in parallel
bash tests/verify.sh                    # everything, before you report
```

| File | Purpose |
|---|---|
| `tests/lib/wp-stubs.php` | in-memory WordPress. `$GLOBALS['wps']` holds posts, meta, options, menus; `denied` lists refused capabilities (`edit_post:12` for one item) |
| `tests/lib/harness.php` | `load_module( 'slug' )`, `call( 'menu-get', $input )`, `check( label, bool, got )`, `code( $error )`, `err( $error, key )`, `audits()`, `last_audit( key )`, `manifest_check( 'slug' )`, `finish()` |
| `tests/acceptance/<ID>-<name>-test.php` | one per task |
| `tests/manifest/<slug>.txt` | ability names of one module, one per line. `F02-manifest-test.php` compares all manifests with what is registered; nothing else counts abilities |

Need a WordPress function that is missing from the stubs? Define it in your own test file. Do not edit `tests/lib/`.

PHP has no php.ini here. For openssl, zip or mbstring: `C:/php/php.exe -d extension_dir=C:/php/ext -d extension=openssl -d extension=zip -d extension=mbstring file.php`.

The stubs prove our logic, not WordPress itself. There is no local WordPress. In your report, separate "passes with stubs" from "seen on a real site".

## Working rules

- Branch `task/<ID>` from `phase8/integration`. Push only your branch. Never push to `main`.
- Edit only the files your task owns. If you need another file, stop and ask the coordinator.
- Never touch technoprint-egypt.com or any live site, and never commit credentials.
- The disk is nearly full: no large downloads, no `npm install`, no Docker images.
- Documentation of a module goes in `docs/abilities/<slug>.md`. The README is closed until Z02.
