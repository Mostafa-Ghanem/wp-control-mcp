# wpml-write

Creates translation drafts and links existing posts to a WPML translation group. Module `wp-control-mcp/modules/wpml-write/`, class `WPCMCP_WPML_Write`. Needs WPML (`ICL_SITEPRESS_VERSION` must be defined), edit rights on the source and target posts, and Trash enabled for draft creation so a failed link can be rolled back.

## Abilities

| Ability | MCP tool name | Capability | Input |
|---|---|---|---|
| `wpml-translation-create` | `grenada-wp-control-wpml-translation-create` | `edit_posts` | `original_post_id`, `language_code`; optional `title` |
| `wpml-translation-link` | `grenada-wp-control-wpml-translation-link` | `edit_posts` | `original_post_id`, `translation_post_id`, `language_code` |

Both abilities are guarded writes. Call `wpml-translation-get` first and pass its `state_hash` as `expected_state_hash`, with `confirm: true`. `dry_run: true` returns the source group's current state and hash.

### wpml-translation-create

Creates a draft of the original post's post type through C02's `WPCMCP_Content_Write::create()` path, then links it with `wpml_set_element_language_details`. The title defaults to the original title; the body is empty, and no Elementor data is copied. If WPML does not verify the new group member, the draft is moved to Trash and the source group's state is checked for rollback.

### wpml-translation-link

Links an existing, editable post of the same post type when it has no WPML group of its own. A post already assigned to a group is refused so its existing translation relations are not moved. It does not modify the post's content.

## Errors

| Code | Status | When |
|---|---|---|
| `wpcmcp_wpml_inactive` | 409 | WPML is not active |
| `wpcmcp_wpml_languages_unavailable` | 503 | WPML did not return active languages |
| `wpcmcp_wpml_language_unknown` | 400 | The requested language is not active |
| `wpcmcp_wpml_language_exists` | 409 | The group already has a translation in that language |
| `wpcmcp_wpml_same_language` | 409 | The requested language is the original's language |
| `wpcmcp_wpml_post_group_conflict` | 409 | The existing post is already assigned to a WPML group |
| `wpcmcp_wpml_post_type_mismatch` | 400 | The source and existing post types differ |
| `wpcmcp_wpml_translation_trashed` | 409 | The existing translation post is in Trash |
| `wpcmcp_trash_disabled` | 409 | Draft creation cannot guarantee rollback because Trash is disabled |
| `wpcmcp_write_failed` | 500 | The WPML group update failed verification; error data includes `cause` and `rolled_back` |

## WPML hooks

The implementation uses `wpml_set_element_language_details` as a write action with the source's `trid`, target `language_code`, and source `source_language_code`. It checks the linked element with `wpml_element_language_details` and reads the group with the W01 filters. WPML also documents `wpml_copy_post_to_language` as a filter that duplicates a post; this module does not call it because the draft must remain empty. `wpml_object_id` is a lookup filter, not a post creation or linking action.

The acceptance suite uses WordPress and WPML stubs. These writes have not been verified on a real WPML site.
