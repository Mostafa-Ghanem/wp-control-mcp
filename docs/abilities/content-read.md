# content-read

Reads posts and custom post types: which types a user may edit, the items of one type, and one item in full with its `state_hash`. Module `wp-control-mcp/modules/content-read/`, class `WPCMCP_Content_Read`, task C01. It has no writes; C02 and C03 use its `content_state()`.

## Abilities

All three are `read` mode, need `edit_posts`, and are reached through the meta endpoint once M01 is merged (see `docs/project-map.md`).

| Ability | Input | Output |
|---|---|---|
| `grenada-wp-control/post-type-list` | none | `items`: `name`, `label`, `public`, `hierarchical`, `taxonomies` |
| `grenada-wp-control/content-list` | `post_type` (required); `status` (`any` by default, or `publish`, `future`, `draft`, `pending`, `private`, `trash`); `page` (default 1); `per_page` (default 20, at most 100) | `items`: `id`, `title`, `status`, `slug`, `post_type`, `permalink`, `modified_gmt`; `total`, `page`, `per_page` |
| `grenada-wp-control/content-get` | `post_id` (required) | `post`: the state fields below plus `permalink` and `password_protected`; `state_hash` |

Items are sorted by date, newest first, then by ID. The list holds the items of every language: SQL filters from plugins such as WPML are switched off for it. `content-list` returns summaries; call `content-get` for one item in full.

## Which types and items appear

- **Types.** A type is served when it has `show_ui` or is `public`, and it is not `attachment`, `revision` or `nav_menu_item`, and its name does not start with `wp_` or `wpcmcp_`. A type is listed only if the user holds its `edit_posts` capability (for pages that is `edit_pages`).
- **Items.** Each item is checked with `edit_post`. Items the user cannot edit are left out of lists and refused on read.
- **Paging.** A page can hold fewer than `per_page` items because the per-item check runs after the query. `total` counts every matching item before that check, so it can include items the user cannot see. Checking every item first would mean reading the whole table on each call.

## Errors

| Code | Status | When |
|---|---|---|
| `wpcmcp_post_type_not_allowed` | 403 | `content-list` with a type that is not served, including a type that does not exist |
| `wpcmcp_forbidden` | 403 | the type or the item is not editable by this user |
| `wpcmcp_content_not_found` | 404 | `content-get` for a missing item, or for an item of a type that is not served. Both give the same reply, so the caller cannot tell which exists |
| `ability_invalid_input` | 400 | input does not match the schema (from WordPress) |
| `ability_invalid_permissions` | — | the user lacks `edit_posts` (from WordPress) |

## Fields

- `content` is the raw `post_content`, not rendered.
- `terms` maps each taxonomy of the type to its term IDs, sorted. A type with no taxonomies gives `[]`.
- `template` is an empty string for the default page template.
- `featured_media_id` is `0` when there is no thumbnail.
- `elementor_enabled` is true when `_elementor_data` exists, the same rule that `WPCMCP_Page_Support::page_details()` uses.
- `password_protected` is a boolean. The password is never returned.
- Custom fields (post meta) are never returned, because they often hold keys.

## state_hash and content_state()

`content_state( WP_Post $post )` returns the fields a content write may change. `state_hash` is `WPCMCP_Guard::state_hash()` of that array, so the hash changes whenever one of them changes.

The state holds `id`, `post_type`, `title`, `content`, `excerpt`, `slug`, `status`, `date_gmt`, `modified_gmt`, `parent_id`, `author_id`, `template`, `featured_media_id`, `elementor_enabled` and `terms`.

It deliberately leaves out:

- the password and `password_protected`. Checkpoints store this array, and a checkpoint must never hold a password. A restore keeps the password that is on the post;
- `permalink`, which is derived from the other fields;
- custom fields.

`modified_gmt` is in the state, so every save changes the hash. A write that restores a post therefore needs a `same` callback that ignores `modified_gmt`.

## Tests

- `bash tests/acceptance/run.sh C01`: 30 checks, on the in-memory WordPress stubs.
- `bash tests/verify.sh`: `F02-manifest-test.php` checks that the three ability names match `tests/manifest/content-read.txt`.

Stub tests show the logic. They do not show behaviour on a real WordPress site.
