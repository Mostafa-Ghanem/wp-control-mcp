# elementor-page-create

Module `elementor-page-create` registers one write ability, `grenada-wp-control/elementor-page-create`, reached via `/wp-json/wp-control-mcp/meta`. Task: [docs/tasks/EL3.md](../tasks/EL3.md).

## `elementor-page-create`

Creates a draft `page` initialized for Elementor with the requested page template, optional `hide_title`, optional starter container, and optional WPML language.

- **Mode:** `write`
- **Capabilities:** ability capability `edit_pages`; checks the `page` post type's `create_posts` capability, and `edit_post` on `parent_id` when provided.
- **Guardrails:** registers `grenada-wp-control/elementor-page-create` on `wpcmcp_guardrail_targets` with post type `page` (and uses `resource_type: content-create`, `resource_id: page:<sha256(title)>` so Layer 2 also enforces `post_type: page`).
- **Always draft:** no `status`, `content`, or `elements` input; no theme-specific meta.

### Input

Built with `WPCMCP_Guard::write_schema()` (`confirm`, `dry_run`, `expected_state_hash`, `additionalProperties: false`):

| Field | Type | Required | Notes |
|---|---|---|---|
| `title` | string | Yes | Stored via `wp_slash()` so quotes, backslashes, and Arabic are preserved. |
| `slug` | string | No | Cleaned with `sanitize_title()`. Non-empty input that cleans to empty is refused (`wpcmcp_slug_invalid`, 400). |
| `parent_id` | integer | No | `0` for none; otherwise must be an existing `page` not in Trash (`wpcmcp_parent_not_found`, 400) that the user can edit (`wpcmcp_parent_forbidden`, 403). |
| `template` | string | No | `default` (default), `elementor_theme`, `elementor_header_footer`, or `elementor_canvas`. |
| `hide_title` | boolean | No | Defaults to `false`. When `true`, saves `hide_title: "yes"` in Elementor page settings. |
| `starter` | string | No | `none` (default) or `container` (one empty container with a server-made 7-char hex ID, saved via `WPCMCP_Elementor_Support::save_exact()`). Refused when Elementor's container feature is off (`wpcmcp_elementor_container_inactive`, 409), as it is by default on sites first installed before Elementor 3.16. |
| `language` | string | No | Active WPML language code. Refused without WPML (`wpcmcp_wpml_inactive`, 409) or with an unknown code (`wpcmcp_wpml_language_unknown`, 400). |

### Guarded state & output

- **Guarded state:** sorted list of `page` post IDs matching the cleaned title across all statuses (same pattern as `content-create`), so repeating a call with the old `expected_state_hash` returns `wpcmcp_edit_conflict` (409).
- **Initialization & verification:** inserts the draft with `wp_insert_post()`, sets WPML language if requested, calls `$document->set_is_built_with_elementor( true )` and `$document->save( array( 'settings' => ... ) )`, optionally saves the starter container with `WPCMCP_Elementor_Support::save_exact()`, then verifies `_elementor_edit_mode` (`builder`), `_elementor_template_type`, `_elementor_version`, `_wp_page_template`, `hide_title` (if requested), starter elements (if requested), WPML language (if requested), and `WPCMCP_Elementor_Document::state()`.
- **Rollback:** on any failure in `apply` or `verify`, permanently deletes only the draft created by this call (`wp_delete_post( $created_id, true )`) without touching any other post. This includes a draft left behind when another plugin's hook throws inside `wp_insert_post()`.
- **Output:** `applied`, `dry_run`, `state_hash`, `checkpoint_id`, `audit_request_id`, `before`, `after`, `page_id`, `status`, `edit_url`, `elementor_editor_url`, `template`, `hide_title`, `starter`, `language` (plus optional `checkpoint` from `WPCMCP_Checkpoint_Info`). On `applied: true`, `state_hash` is replaced with `WPCMCP_Guard::state_hash( WPCMCP_Elementor_Document::state( $page_id ) )` so `elementor-edit` can start without another dry run.

## Differences from Elementor 4.4.4 `Create_Page_Ability`

- Elementor's `elementor/create-page` accepts arbitrary Elementor-supported `post_type`, makes `title` optional (defaulting to `"Elementor Draft"`), omits `slug`, `parent_id`, `starter`, and WPML `language`, does not call `wp_slash()` on `wp_insert_post()`, and skips `$document->save()` when `template === 'default'` and `hide_title === false` (leaving `_elementor_template_type`, `_elementor_version`, and `_wp_page_template` unset).
- `elementor-page-create` restricts to `page`, requires `title`, always calls `$document->save( array( 'settings' => ... ) )` with `template` so all four meta keys are stored and verified, adds `slug`, `parent_id`, `starter`, WPML `language`, guarded write/rollback, guardrails, and returns the `WPCMCP_Elementor_Document::state()` hash.

## Not tested on a real site

Only stubs so far. The staging script is `tests/staging/phase9/EL3.sh`.
