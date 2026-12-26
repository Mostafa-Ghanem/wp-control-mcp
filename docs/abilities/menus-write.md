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

`menu-item-save.item` accepts these optional fields: `id`, `title`, `url`, `type`, `object`, `object_id`, `parent_id`, `position`, `target`, `classes`, `description`, `attr_title`, and `xfn`.

- A new custom link needs `title` and `url`. A page or term link needs `type`, `object` and `object_id`, also when an existing item changes its type. The object must exist and its type must be offered in menus. Without a `title` the item follows the title of its page or term.
- Omitted fields keep their stored value. A field sent back exactly as `menu-get` returned it counts as unchanged, so an inherited title stays inherited.
- Text, class names and URLs are cleaned as WordPress cleans them for the calling user. `Shop & more` is stored as `Shop &amp; more`, and `example.com` becomes `http://example.com`. `url` is ignored for page and term links.
- `javascript:`, `data:`, `vbscript:` and every other scheme that WordPress does not allow are refused, also when hidden with control characters or entities.
- New items are published and go last unless `position` is given. A `position` in use does not move the other items; use `menu-reorder` for that.
- `menu-location-assign` replaces the menu that had the location. That menu is not named in the result.

## What is preserved

`menu_state()` holds display values: descriptions cut to 200 words, curly quotes, titles taken from the page. Writing them back would damage the menu. The module therefore reads and writes the stored values, and puts back what core changes on a save: a status other than `draft` or `publish`, position 0, and old class names. The HTML filters are off during the save itself, because the service user's filters would strip an administrator's markup from an item that is only moved. New text is cleaned before that.

Each write is verified against the stored values of every item in the menu.

## Rollback

A failed write restores items, order, parents, statuses and the locations of this menu. A location that the write took from another menu goes back to that menu. Other locations are not touched. An item that must be recreated gets a new ID, returned under `restore_info.id_changes`.

The `menu` restorer on `wpcmcp_checkpoint_restorers` does the same from a checkpoint (V02). The stored values and the locations are kept in the meta `_wpcmcp_menu_context` of the checkpoint post and are deleted with it. A restore also removes items that were added after the checkpoint. If no context is found, the display values are used, and an item that must be recreated becomes a draft and is listed in `status_unknown`.

## Errors

| Code | Status | When |
|---|---|---|
| `wpcmcp_menu_not_found`, `wpcmcp_menu_item_not_found` | 404 | the menu, or the item in this menu, does not exist |
| `wpcmcp_menu_exists` | 409 | a menu with this name exists |
| `wpcmcp_menu_name_required`, `wpcmcp_menu_item_required`, `_title_required`, `_url_required`, `_object_required` | 400 | a needed field is missing |
| `wpcmcp_menu_item_url_unsafe` | 400 | the URL scheme is not allowed |
| `wpcmcp_menu_item_object_not_found` | 400 | the page, term or type does not exist or is not offered in menus |
| `wpcmcp_menu_parent_not_found`, `wpcmcp_menu_item_cycle` | 400 | the parent is not in this menu, or is below the item |
| `wpcmcp_menu_reorder_items_mismatch`, `_items_invalid`, `_positions_invalid`, `_cycle` | 400 | the list is not the full menu with positions 1..n and no cycle |
| `wpcmcp_menu_location_unregistered` | 400 | the theme does not register the location |

The guard's own codes (`wpcmcp_confirmation_required`, `wpcmcp_edit_conflict`, `wpcmcp_write_failed` and others) also apply.

## Limits

- Core returns no items for a menu without published items. Deleting the last published item of a menu that still has drafts therefore fails its check and is rolled back.
- A status change alone does not change `state_hash`.
- After a restore gave an item a new ID, older checkpoints still name the old ID and create the item again.
- Tested against in-memory stubs written from the WordPress 6.9 source, not on a real site.

This module does not provide a menu-delete ability or block navigation operations.

## WordPress reference notes

`wp_create_nav_menu()` expects its menu name to be pre-slashed. `wp_update_nav_menu_item()` accepts an item ID of `0` for a new item and returns the item ID or `WP_Error`; for new items it saves `publish` only when `menu-item-status` is exactly `publish`, otherwise it saves `draft`. On an update it saves every status but `draft` as `publish`. This module publishes new items and puts back any other status.

`set_theme_mod()` writes the active theme's modification option and returns a boolean. The write verifies the location by reading it back, since `false` can mean the option already had the requested value.

The REST handbook describes `/wp/v2/menu-items` fields including status and the full set of CRUD endpoints. N02 exposes separate guarded MCP abilities instead of REST routes, uses `parent_id` and `position` inside its input, and has no menu-delete operation. Status is preserved internally rather than accepted as a caller-controlled field.
