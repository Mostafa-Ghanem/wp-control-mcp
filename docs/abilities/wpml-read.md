# wpml-read

Read-only access to WPML languages and translation groups. Module `wp-control-mcp/modules/wpml-read/`, class `WPCMCP_WPML_Read`. Needs WPML (`ICL_SITEPRESS_VERSION` must be defined). Polylang is not supported.

## Abilities

| Ability | MCP tool name | Capability | Input |
|---|---|---|---|
| `wpml-language-list` | `grenada-wp-control-wpml-language-list` | `edit_posts` | none |
| `wpml-translation-get` | `grenada-wp-control-wpml-translation-get` | `edit_posts` | `post_id` (integer, required) |

Both are read-only. Call `wpml-language-list` first: its codes are the ones `wpml-translation-get` uses.

### wpml-language-list

Returns `default_language` (or null) and `items`, in WPML's order. Each item has `code`, `native_name` and `is_default`.

### wpml-translation-get

- `element`: the post's `post_id`, WordPress `post_type`, WPML `language` and `trid` (its translation group).
- `translations`: one entry per translation in the group, in WPML's order: `language`, `post_id`, `title`, `status`, `is_original`, `editable`. `title` is empty when `editable` is false. `status` is null when the post no longer exists.
- `missing_languages`: the active WPML languages that have no entry in the group.
- `state_hash`: the hash of `translation_state()` (see below).

## Errors

| Code | Status | When |
|---|---|---|
| `wpcmcp_wpml_inactive` | 409 | WPML is not active |
| `wpcmcp_content_not_found` | 404 | the post does not exist |
| `wpcmcp_forbidden` | 403 | the user cannot edit the post |
| `wpcmcp_wpml_untracked` | 409 | WPML gives the post no translation group, or the post is missing from its own group |

## translation_state()

`WPCMCP_WPML_Read::translation_state( $post_id )` returns the state that `state_hash` covers, or a `WP_Error` with the codes above. wpml-write (W02) uses it as the `read` callback of a guarded write.

The state covers the group: the post's own `post_id`, `post_type`, `language` and `trid`, and each translation's `language`, `post_id` and `is_original`, sorted by language. Titles, statuses and post content are not part of it, so ordinary edits do not count as changes. A write that depends on content must add that content itself.

## WPML filters used

- `wpml_active_languages`, with `skip_missing => 0`
- `wpml_default_language`
- `wpml_element_type` (post type to WPML element type, for example `post_page`)
- `wpml_element_trid`
- `wpml_get_element_translations`

Nothing is written, and no WPML table is read.

## Limits that are not yet proven

- The acceptance test `tests/acceptance/W01-wpml-read-test.php` runs against stubs only. Nothing here has run on a site with WPML.
- The WPML documentation says `wpml_active_languages` works only after the `wp` action, once `$wp_query` exists. This has not been checked for REST requests, which carry the MCP calls.
- The WPML documentation says that on the front end, `wpml_get_element_translations` returns only published translations. If an MCP request counts as front end, a draft translation would appear in `missing_languages` and be absent from `translations`. This has not been checked on a site.
