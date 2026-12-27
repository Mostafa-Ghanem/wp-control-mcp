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
- `translations`: one entry per translation in the group, in WPML's order, followed by any unpublished ones that WPML left out: `language`, `post_id`, `title`, `status`, `is_original`, `editable`. `title` is empty when `editable` is false. `status` is null when the post no longer exists.
- `missing_languages`: the active WPML languages that have no entry in the group.
- `state_hash`: the hash of `translation_state()` (see below).

## Errors

| Code | Status | When |
|---|---|---|
| `wpcmcp_wpml_inactive` | 409 | WPML is not active |
| `wpcmcp_content_not_found` | 404 | the post does not exist |
| `wpcmcp_forbidden` | 403 | the user cannot edit the post |
| `wpcmcp_wpml_languages_unavailable` | 503 | WPML returned no active languages |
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
- `wpml_object_id` and `wpml_element_language_details`, for posts that the previous filter leaves out

Nothing is written, and no WPML table is read.

## Limits that are not yet proven

- The acceptance test `tests/acceptance/W01-wpml-read-test.php` runs against stubs only. Nothing here has run on a site with WPML.
- The WPML documentation says to call `wpml_active_languages` after the `wp` action, because it needs the global `$wp_query`. A REST request, which carries the MCP calls, never reaches `wp`, although WordPress creates `$wp_query` earlier. If WPML returns no languages, the abilities fail with `wpcmcp_wpml_languages_unavailable` instead of reporting that nothing is missing.
- The WPML documentation says that on the front end `wpml_get_element_translations` leaves out drafts and other unpublished posts. The module therefore looks up the post itself and every absent language with `wpml_object_id` and `wpml_element_language_details`, and accepts a post only when its group ID matches. The documentation does not say whether those two filters include drafts, so check on a real site that a draft translation is not listed in `missing_languages` before relying on it for writes.
