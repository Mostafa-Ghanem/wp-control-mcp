# wpml-menus

Guarded read and link access for WPML classic navigation menu translations. Module `wp-control-mcp/modules/wpml-menus/`, class `WPCMCP_WPML_Menus`. Requires WPML (`ICL_SITEPRESS_VERSION`), `edit_theme_options`, and `wpml_manage_navigation`.

## Abilities

| Ability | MCP tool name | Capabilities | Input |
|---|---|---|---|
| `wpml-menu-translations-get` | `grenada-wp-control-wpml-menu-translations-get` | `edit_theme_options`, `wpml_manage_navigation` | `menu_id` (classic `nav_menu` term ID) |
| `wpml-menu-link` | `grenada-wp-control-wpml-menu-link` | `edit_theme_options`, `wpml_manage_navigation` | `source_menu_id`, `menu_id`, `language`, optional `trid`, plus guarded-write fields (`dry_run`, `confirm`, `expected_state_hash`) |

### wpml-menu-translations-get

Resolves a real `nav_menu` term, converts its public `term_id` to `term_taxonomy_id`, and reads its WPML language, `source_language`, `trid`, group membership across active languages, `missing_languages`, and `state_hash`.

### wpml-menu-link

Links an existing standalone menu (or an unassigned menu when a native absence-restore hook is available) into the source menu's WPML translation group using `wpml_set_element_language_details` with `element_type => 'tax_nav_menu'` and `term_taxonomy_id`. Refuses self-linking, invalid languages, occupied target slots, `trid` assertion mismatches, and any menu that is already a member of a populated translation group, the source group included. Menus are read with all WPML languages on, and a group that WPML does not return is an error, not an empty group. Verifies both groups, sibling preservation, menu items, and theme locations after mutation. Identical writes succeed as no-ops.

## Checkpoints, rollback, and guardrails

- Checkpoint resource type: `wpml_menu_translation`, resource ID: `<source_menu_id>:<menu_id>`.
- Captures both groups, exact target prior assignment, and fingerprints of menu items and theme locations.
- Manual restores via `checkpoint-restore` recheck permissions, revalidate group membership, refuse occupied prior slots, and confirm menu items, theme locations and the other menus of the group are preserved. Only the assignment of the target menu goes back, so a link can be undone after later links or item edits.
- Guardrails guard both apply and manual restore under the `menus` area and fail closed on malformed resource IDs.

## Staging verification note

The acceptance suite (`tests/acceptance/V130-T3-wpml-menus-test.php`) runs against in-memory WordPress and WPML stubs. Before opening writes on production, verify the version-specific WPML menu permission, exact prior-state restoration, and translated menu rendering on the front end on licensed staging.
