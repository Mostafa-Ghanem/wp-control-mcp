# elementor-page-create

Module `elementor-page-create` registers one write ability, `grenada-wp-control/elementor-page-create`, reached via `/wp-json/wp-control-mcp/meta`. Task: [docs/tasks/EL3.md](../tasks/EL3.md).

## `elementor-page-create`

Creates a draft `page` initialized for Elementor with site-matched or explicit page template, optional approved Astra layout hints (on Astra/child themes in `auto` mode), optional `hide_title`, optional starter container, and optional WPML language.

- **Mode:** `write`
- **Capabilities:** ability capability `edit_pages`; checks the `page` post type's `create_posts` capability, and `edit_post` on `parent_id` when provided.
- **Guardrails:** registers `grenada-wp-control/elementor-page-create` on `wpcmcp_guardrail_targets` with post type `page` (and uses `resource_type: content-create`, `resource_id: page:<sha256(title)>` so Layer 2 also enforces `post_type: page`).
- **Always draft:** no `status`, `content`, or `elements` input. Never copies arbitrary meta, document contents, IDs, or page styling.

### Input

Built with `WPCMCP_Guard::write_schema()` (`confirm`, `dry_run`, `expected_state_hash`, `additionalProperties: false`):

| Field | Type | Required | Notes |
|---|---|---|---|
| `title` | string | Yes | Stored via `wp_slash()` so quotes, backslashes, and Arabic are preserved. |
| `slug` | string | No | Cleaned with `sanitize_title()`. Non-empty input that cleans to empty is refused (`wpcmcp_slug_invalid`, 400). |
| `parent_id` | integer | No | `0` for none; otherwise must be an existing `page` not in Trash (`wpcmcp_parent_not_found`, 400) that the user can edit (`wpcmcp_parent_forbidden`, 403). |
| `template` | string | No | `auto` (default), `default`, `elementor_theme`, `elementor_header_footer`, or `elementor_canvas`. When omitted or `auto`, resolves the site convention via `WPCMCP_Elementor_Layout::detect()` (strict majority of at least 3 of up to 24 recent published builder pages, else active kit `default_page_template`, else `default`). Pass `template: "default"` explicitly if you rely on the previous pre-v1.2.0 default regardless of site convention. Explicit templates skip auto-detection. |
| `hide_title` | boolean | No | Defaults to `false`. When `true`, saves `hide_title: "yes"` in Elementor page settings. |
| `starter` | string | No | `none` (default) or `container` (one empty container with a server-made 7-char hex ID, saved via `WPCMCP_Elementor_Support::save_exact()`). Never silently inserts a tree when `none`. Refused when Elementor's container feature is off (`wpcmcp_elementor_container_inactive`, 409), as it is by default on sites first installed before Elementor 3.16. |
| `language` | string | No | Active WPML language code. Refused without WPML (`wpcmcp_wpml_inactive`, 409) or with an unknown code (`wpcmcp_wpml_language_unknown`, 400). |

### Guarded state & output

- **Guarded state:** object containing `matching_ids` (sorted `page` post IDs matching the cleaned title across all statuses), resolved `template`, and approved `layout_hints` (Astra meta map when applicable). Resolving inside the guarded read binds the final template and approved layout hints to `expected_state_hash` along with title collision state, so either a title collision or a convention change between `dry_run` and `confirm` returns `wpcmcp_edit_conflict` (409). The newly created draft never joins the published sample.
- **Layout detection (`WPCMCP_Elementor_Layout::detect( $language = '' )`):** samples at most 24 recent published Elementor pages (`fields: ids`, `no_found_rows: true`, `has_password: false`, `suppress_filters: true`, `orderby: date DESC, ID DESC`, batched `update_meta_cache`), excluding `page_on_front` and `page_for_posts`. When WPML is active and `$language` is given, checks matching-language pages first with a single bounded sitewide fallback without mutating global locale/language state. Recognizes only templates registered by the active theme/Elementor (`wp_get_theme()->get_page_templates()`) or the known fallback (`default`, `elementor_theme`, `elementor_header_footer`, `elementor_canvas`). On Astra and Astra child themes with a compatible template (not `elementor_canvas`, `elementor_header_footer`, or `elementor_theme`), computes separate strict majorities of verified safe values for `site-sidebar-layout` and `ast-site-content-layout` (or legacy `site-content-layout`). Reports `mode` (`container`, `section`, `mixed`, `unknown`) from Elementor runtime container availability and bounded top-level `_elementor_data` inspection.
- **Initialization & verification:** inserts the draft with `wp_insert_post()`, sets WPML language if requested, calls `$document->set_is_built_with_elementor( true )` and `$document->save( array( 'settings' => ... ) )`, writes approved `layout_hints` post meta if any, optionally saves the starter container with `WPCMCP_Elementor_Support::save_exact()`, then verifies `_elementor_edit_mode` (`builder`), `_elementor_template_type`, `_elementor_version`, `_wp_page_template`, approved `layout_hints`, `hide_title` (if requested), starter elements (if requested), WPML language (if requested), and `WPCMCP_Elementor_Document::state()`.
- **Rollback:** on any failure in `apply` or `verify`, permanently deletes only the draft created by this call (`wp_delete_post( $created_id, true )`) without touching any other post. This includes a draft left behind when another plugin's hook throws inside `wp_insert_post()`.
- **Output:** `applied`, `dry_run`, `state_hash`, `checkpoint_id`, `audit_request_id`, `before`, `after`, `page_id`, `status`, `edit_url`, `elementor_editor_url`, `template`, `template_source` (`explicit`, `site_pages`, `kit`, `default`), `layout_mode` (`container`, `section`, `mixed`, `unknown`), `layout_hints`, `hide_title`, `starter`, `language` (plus optional `checkpoint` from `WPCMCP_Checkpoint_Info`). On `applied: true`, `state_hash` is replaced with `WPCMCP_Guard::state_hash( WPCMCP_Elementor_Document::state( $page_id ) )` so `elementor-edit` can start without another dry run.

## Differences from Elementor 4.4.4 `Create_Page_Ability`

- Elementor's `elementor/create-page` accepts arbitrary Elementor-supported `post_type`, makes `title` optional (defaulting to `"Elementor Draft"`), omits `slug`, `parent_id`, `starter`, and WPML `language`, does not call `wp_slash()` on `wp_insert_post()`, and skips `$document->save()` when `template === 'default'` and `hide_title === false` (leaving `_elementor_template_type`, `_elementor_version`, and `_wp_page_template` unset).
- `elementor-page-create` restricts to `page`, requires `title`, always calls `$document->save( array( 'settings' => ... ) )` with `template` so all four meta keys are stored and verified, adds `slug`, `parent_id`, `starter`, WPML `language`, guarded write/rollback, guardrails, and returns the `WPCMCP_Elementor_Document::state()` hash.

## Not tested on a real site

Only stubs so far. The staging script is `tests/staging/phase9/EL3.sh`.
