# header-read

Read-only answer to one question: what draws the site header?

- Module: `wp-control-mcp/modules/header-read/`, class `WPCMCP_Header_Read`
- Capability: `wpcmcp_manage_menus`, granted to the service role, as for `menus-read`. It does not grant `edit_theme_options`.
- Not covered: changing an Elementor header (T01), changing menu items (N02), and reading template files or `header.php`.

## Abilities

| Ability | Input | Output |
|---|---|---|
| `grenada-wp-control/header-get` | none | `source`, `items[]`, `menus_used[]`, `notes[]` |

## Output

- `source`: `elementor`, `block` or `classic`. See "How the source is chosen".
- `items[]`: `id`, `title`, `status`, `edit_with`.
  - For `elementor`: every Elementor header template that is not in the trash. `id` is the post ID as a string. `status` is the post status, so a draft is listed with `status` `draft`. `title` is empty for an unpublished template that the user cannot edit.
  - For `block`: every header template part of the active theme. `id` is the part ID, such as `twentytwentyfive//header`. `status` is the part's status.
  - For `classic`: empty. The header is not stored as an item.
- `edit_with`: `elementor-theme-builder` for Elementor items, `site-editor` for block parts.
- `menus_used[]`: for `classic` only. The menus assigned to registered theme locations, one entry per menu, with `id`, `name`, `slug` and `locations` (in registration order). Other sources return an empty list.
- `notes[]`: plain sentences for the client. The conditions of each live Elementor header, whether other pages use the header of the theme, drafts, published headers that are never shown, and other facts about the site are explained here.

## How the source is chosen

1. `elementor`: Elementor Pro is active (`ELEMENTOR_PRO_VERSION` is defined) and at least one `elementor_library` post with `_elementor_template_type` = `header` has status `publish` and at least one `include/...` value in `_elementor_conditions`.
2. `block`: otherwise, when `wp_is_block_theme()` is true. The module asks for header parts with `get_block_templates( array( 'area' => 'header' ), 'wp_template_part' )`.
3. `classic`: otherwise.

A draft header, or a published header with no conditions or only `exclude/...` conditions, does not make the source `elementor`. The module says so in `notes`.

## Behaviour on a real site

These points come from the official pages named in `docs/tasks/N03.md` and from the function listings on developer.wordpress.org. They have not been checked on a live site.

- `get_block_templates()` has existed since WordPress 5.8.0. `wp_is_block_theme()` has existed since 5.9.0. The plugin requires 6.9, so both are present.
- The objects returned by `get_block_templates()` have the public properties `id`, `slug`, `title`, `status`, `area` and `source` (class `WP_Block_Template`).
- The function's source listing limits results to the active theme. Without a `wp_id` argument it also limits results to status `publish`. So a draft customised header part is not listed, and `status` for block items is normally `publish`.
- `wp_is_block_theme()` returns false and logs a `_doing_it_wrong` notice when the theme directories are not registered yet. The module calls it only while a request is handled.
- The Elementor meta keys are not documented, so they were checked in the source. `_elementor_template_type` and the post type `elementor_library` are in Elementor 4.4.4 (`core/base/document.php`, `includes/template-library/sources/local.php`). `_elementor_conditions` belongs to Elementor Pro. It was checked in PRO Elements 4.4.2, a public GPL build of the Pro code (`modules/theme-builder/classes/conditions-manager.php`), not in the Elementor Pro package itself. It is a list of strings such as `include/general` or `exclude/singular/page/12`, and only a published template with a matching include is shown.
- Elementor Pro reads the conditions from the option `elementor_pro_theme_builder_conditions`, a cache that it rebuilds from the meta. The module reads the meta. If something wrote the meta without Elementor, the two can differ.
- The Elementor page does not mention block themes. The module gives an active Elementor header precedence over a block theme, in the order the task lists them. This is unverified on a block theme.

## Limits

- The module reads stored templates. It does not render the site and does not test a header's conditions against a page.
- For `classic`, the header is in `header.php`. WordPress does not store that file, and the module cannot tell which menu locations the header shows.
- Menus inside an Elementor header, and the menu of a Navigation block, are not read.
- For `block`, when more than one header part exists, all of them are listed. The module does not parse page templates to find the one in use.
- `id` is always a string, because Elementor IDs are numbers and block part IDs are names.

## Tests

`tests/acceptance/N03-header-read-test.php` runs 35 checks against the in-memory WordPress stubs in `tests/lib/wp-stubs.php`. The test file defines `get_block_templates()` and `wp_is_block_theme()` itself, because the stubs do not have them. `ELEMENTOR_PRO_VERSION` cannot be undefined in one PHP process, so the Elementor-free cases run first in the file. These checks show the module's logic. They do not run WordPress.
