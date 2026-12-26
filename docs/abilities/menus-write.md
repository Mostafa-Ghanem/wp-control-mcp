# Classic menu writes

The `menus-write` module adds five guarded writes to the `grenada-wp-control/` namespace:

| Ability | Input fields | Effect |
|---|---|---|
| `menu-create` | `name` | Creates an empty classic menu. Use `dry_run` to read the empty-state hash before confirming. |
| `menu-item-save` | `menu_id`, `item` | Adds an item when `item.id` is absent; updates the supplied fields when it is present. |
| `menu-item-delete` | `menu_id`, `item_id` | Deletes one item. Its direct children move to its parent. |
| `menu-reorder` | `menu_id`, full `items` list | Replaces every current item's position and parent. IDs must match the menu exactly and the parent graph must be acyclic. |
| `menu-location-assign` | `menu_id`, registered `location` | Assigns the menu to a theme location. |

For existing menus, get `menu_id` and `state_hash` from `menu-get`. Each write also requires `confirm: true` and the matching `expected_state_hash`; `dry_run: true` returns the current menu and hash without writing. The writes use `WPCMCP_Guard::run_write()` with `WPCMCP_Menus_Read::menu_state()` as the guarded state.

`menu-item-save.item` accepts these optional fields: `id`, `title`, `url`, `type`, `object`, `object_id`, `parent_id`, `position`, `target`, `classes`, `description`, `attr_title`, and `xfn`. New custom links need a `title` and `url`; post type and taxonomy links also need `object` and `object_id`. `javascript:` and `data:` URLs are refused. Updates send every current field to `wp_update_nav_menu_item()`, since WordPress fills omitted arguments with defaults. The current post status is read separately and passed back during saves and restores because `menu_state()` does not contain it.

A failed write restores the whole menu, including item fields, order, parent links, item statuses, and the full theme location mapping. Statuses and the full location mapping are kept in a private, bounded per-menu restore context keyed by the menu state hash, since those values are not part of `menu_state()`. When a deleted item must be recreated, its new ID is returned under `restore_info.id_changes`. The `menu` checkpoint restorer is registered on `wpcmcp_checkpoint_restorers` for V02.

This module does not provide a menu-delete ability or block navigation operations.

## WordPress reference notes

`wp_create_nav_menu()` expects its menu name to be pre-slashed. `wp_update_nav_menu_item()` accepts an item ID of `0` for a new item and returns the item ID or `WP_Error`; for new items it saves `publish` only when `menu-item-status` is exactly `publish`, otherwise it saves `draft`. This module sets new items to `publish` and preserves existing statuses for updates and immediate rollback.

`set_theme_mod()` writes the active theme's modification option and returns a boolean. The write verifies the location by reading it back, since `false` can mean the option already had the requested value.

The REST handbook describes `/wp/v2/menu-items` fields including status and the full set of CRUD endpoints. N02 exposes separate guarded MCP abilities instead of REST routes, uses `parent_id` and `position` inside its input, and has no menu-delete operation. Status is preserved internally rather than accepted as a caller-controlled field.
