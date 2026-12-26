# revisions-read

Lists the saved revisions of one item, and compares two of them, or one with the current version. Module `wp-control-mcp/modules/revisions-read/`, class `WPCMCP_Revisions_Read`, task V01. Read only: it has no writes.

## Abilities

Both are `read` mode and need `edit_posts`. They also need `edit_post` on the item. They are reached through the meta endpoint, as the other Phase 8 abilities are (see `docs/project-map.md`).

| Ability | Input | Output |
|---|---|---|
| `grenada-wp-control/revision-list` | `post_id` (required); `page` (default 1); `per_page` (default 20, at most 100) | `post_id`, `revisions_enabled`, `items`: `id`, `date_gmt`, `author_id`, `title`, `autosave`, `elementor_data`; `total`, `page`, `per_page` |
| `grenada-wp-control/revision-diff` | `post_id` (required); `from_revision_id` (required); `to_revision_id` (optional; leave it out to compare with the current version) | `post_id`, `from_revision_id`, `from_autosave`, `to_revision_id` (null for the current version), `to_autosave`, `fields`: `name`, `changed`, `lines`, `truncated`, `total_lines` |

## Which revisions appear

- **Order and content.** The list comes from WordPress's `wp_get_post_revisions()`. It is newest first, by date and then ID. Autosaves are in it, as WordPress stores them as revisions, and each one has `autosave: true`. WordPress decides this with `wp_is_post_autosave()`: the revision's name holds the item's ID followed by `-autosave`, for example `1-autosave-v1`.
- **Paging.** WordPress keeps every revision unless the site limits them, and each can hold a full copy of the Elementor data. Only the IDs are read for the whole item, and only the revisions of the requested page are loaded.
- **Revisions off.** When `wp_revisions_enabled()` is false for the item's type, `revisions_enabled` is false and `items` is empty. A diff that names a revision of such an item is refused, so a revision left in the database cannot be read this way.
- **Items.** An item is served when `WPCMCP_Content_Read::allowed()` says so (the same types as `content-get`). Its revisions are checked with `edit_post` on the item.

## The diff

- **Fields.** `title`, `excerpt` and `content` are always compared. `elementor_data` is added when either side has its own `_elementor_data`. Elementor data is one long line of JSON, so it is pretty-printed before the comparison. The current version's Elementor data is read from the item.
- **Lines.** `-` marks a line that was removed, `+` a line that was added, and a leading space a line of context. Two lines of context are shown around each change. `@@` marks a gap of unchanged lines.
- **Limits.** Each field gives at most 200 lines. When lines were cut, `truncated` is true, and `total_lines` gives the full count before the cut. The comparison is line by line, using a longest-common-subsequence table, except when the changed part has more than 250,000 line pairs. Then that part is shown as all removed followed by all added, which is correct but not minimal.
- **Omitted `to_revision_id`.** The current version is compared. Its title, excerpt, content and Elementor data are read from the item itself.

## Errors

| Code | Status | When |
|---|---|---|
| `wpcmcp_content_not_found` | 404 | the item does not exist, or its type is not served. A revision ID is not an item, so it gets this too |
| `wpcmcp_forbidden` | 403 | the user lacks `edit_post` on the item |
| `wpcmcp_revision_not_found` | 404 | the revision does not exist, is not a revision, belongs to another item, or revisions are off for the item. All of these give the same reply, so the caller cannot tell which applies |
| `ability_invalid_input` | 400 | input does not match the schema (from WordPress) |
| `ability_invalid_permissions` | — | the user lacks `edit_posts` (from WordPress) |

## What is never returned

- **The password.** Revisions copy only the title, content and excerpt (WordPress's `_wp_post_revision_fields()`). This module never returns `post_password`.
- **Custom fields.** None are returned, except `_elementor_data` inside a diff when either side has it.

## Differences from the official documentation

These were found while reading the pages listed in `docs/tasks/V01.md`.

- **`wp_text_diff()` is not used.** Its page says it returns HTML, meant for displaying the changes on the admin screen. The output here is plain text lines, which an MCP client can read. The line limit and the `@@` gap marker are this module's own.
- **Autosaves are in `wp_get_post_revisions()`.** The official page does not say whether autosaves are included. The query it runs has no filter that removes them, so the module labels them rather than hiding them.

## Tests

- `bash tests/acceptance/run.sh V01`: 42 checks, on the in-memory WordPress stubs. The stubs have no revision functions, so the test defines `wp_get_post_revisions()`, `wp_revisions_enabled()`, `wp_is_post_autosave()` and `post_type_supports()`, following core for the cases used.
- `bash tests/verify.sh`: `F02-manifest-test.php` checks that the two ability names match `tests/manifest/revisions-read.txt`.

These tests show the logic. They do not show behaviour on a real WordPress site, and this module has not been run on one.
