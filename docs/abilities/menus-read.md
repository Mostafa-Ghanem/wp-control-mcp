# menus-read

Read-only access to classic navigation menus and theme menu locations.

- Module: `wp-control-mcp/modules/menus-read/`, class `WPCMCP_Menus_Read`
- Capability: `wpcmcp_manage_menus`, granted to the service role. It does not grant `edit_theme_options`.
- Not covered: writes (N02), block-theme navigation (N03).

## Abilities

| Ability | Input | Output |
|---|---|---|
| `grenada-wp-control/menu-list` | none | `items[]`: `id`, `name`, `slug`, `count`, `locations` |
| `grenada-wp-control/menu-location-list` | none | `items[]`: `location`, `label`, `menu_id` (0 when nothing is assigned) |
| `grenada-wp-control/menu-get` | `menu_id`: integer, minimum 1, required | `menu`: `id`, `name`, `slug`, `locations`; `items[]`; `state_hash` |

`menu-list` includes empty menus. `locations` lists the theme locations a menu is assigned to.

## Menu items

Each item from `menu-get` has these fields, in this order:

`id`, `title`, `url`, `type`, `object`, `object_id`, `parent_id` (0 at the top level), `position`, `target`, `classes`, `description`, `attr_title`, `xfn`, `invalid`.

- Items are sorted by `position`, then by `id`.
- `position` is the stored `menu_order`.
- `classes` drops empty class names.
- `invalid` is true when core marks the item as broken: its page, term or post type is gone, or its page is in the trash. Visitors do not see such an item, but it is still part of the menu.

## state_hash

`state_hash` is `WPCMCP_Guard::state_hash()` of `WPCMCP_Menus_Read::menu_state( $menu_id )`. It changes when any returned field changes, including the menu's locations. Guarded menu writes (N02) compare it with `expected_state_hash`.

## Errors

| Code | Status | When |
|---|---|---|
| `wpcmcp_menu_not_found` | 404 | No menu has this ID |
| `wpcmcp_menus_unavailable` | 500 | The menu list could not be read |
| `ability_invalid_input` | from the Abilities API | `menu_id` is missing or not a positive integer |
| `ability_invalid_permissions` | from the Abilities API | The caller lacks `wpcmcp_manage_menus` |

## Behaviour on a real site

These points come from the official source listing of `wp_get_nav_menu_items()` on developer.wordpress.org. They have not been checked on a live site.

- Core removes invalid items unless `is_admin()` is true, and REST and MCP requests are not admin requests. The module clears core's mark with a `wp_setup_nav_menu_item` filter during its own read, so these items are returned with `invalid: true`. Other reads are not affected.
- Core returns no items when the menu's `count` is 0, and `count` includes published items only. A menu that has only draft items therefore reads as empty.
- The default `output` is `ARRAY_A`, and with it core renumbers `menu_order` as 1..n. This module passes `'output' => 'OBJECT'` so that `position` is the stored value.
- `wp_get_nav_menu_object()` also matches a menu by slug or name. The module checks that the term ID matches the ID that was asked for.

## Limits

- `menu-location-list` lists only the locations the active theme registers. A menu's `locations` comes from all current assignments, so it can include a location that the theme no longer registers.
- The field names differ from core's REST `menu-locations` endpoint, which uses `name`, `description` and `menu`. The names here follow the acceptance test.

## Tests

`tests/acceptance/N01-menus-read-test.php` runs 20 checks against the in-memory WordPress stubs in `tests/lib/wp-stubs.php`. Those checks show the module's logic. They do not run WordPress.
