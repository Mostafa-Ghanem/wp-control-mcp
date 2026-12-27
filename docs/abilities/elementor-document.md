# elementor-document

No abilities. Two classes that other Elementor tasks use. Task: [docs/tasks/ED1.md](../tasks/ED1.md).

## `WPCMCP_Elementor_Document`

| Method | Result |
|---|---|
| `state( $post_id )` | `id`, `post_type`, `status`, `title`, `modified_gmt`, `elements`, `page_settings`, `template`, `edit_mode`, or a `WP_Error` |
| `restore( $post_id, $state )` | `true` or `WP_Error` |
| `same( $now, $before )` | everything except `modified_gmt` |
| `public_view( $state )` | `state_hash`, `status`, `title`, `element_count`, `template`. Never settings |

`state()` holds settings. Do not return it to a client. Replace `before` and `after` of `run_write()` with `public_view()`.

`page_settings`, `template` (`_wp_page_template`) and `edit_mode` are `null` when the meta does not exist. A restore then removes it.

`state()` errors: `wpcmcp_page_not_found` (404, only `page` and `elementor_library`), `wpcmcp_forbidden` (403, no `edit_post`), `wpcmcp_elementor_document_forbidden`, `wpcmcp_not_elementor_page` (404), `wpcmcp_content_locked` (409), `wpcmcp_elementor_staged_changes` (409, a newer autosave of any user), `wpcmcp_elementor_data_invalid` (500, stored JSON cannot be read).

`restore()` writes elements with `save_exact( …, true )`, then page settings and the two meta keys, then CSS. It does not change the status or the title. It does not check the lock or autosaves, because it also rolls back half-done writes. Pass only a state that `state()` returned: it is written without any filter.

## Checkpoint restorer `elementor_document`

`read`, `restore`, `same`, `public`. `checkpoint-restore` works with it. Because `same()` compares status and title, a restore of a document whose status or title changed since the checkpoint is rolled back and reported as `wpcmcp_write_failed`. The status stays as it is.

## `WPCMCP_Elementor_Policy`

- `widget_allowed( $type )`: `container` or an allowed `widgetType`. The filter `wpcmcp_elementor_allowed_widgets` can only remove entries. A filter that throws or returns no array allows nothing.
- `check_settings( $type, $settings )`: returns the settings as filtered by `sanitize_settings_patch()`, or a `WP_Error`. Use the returned value. It also refuses `custom_attributes` (when not empty), `custom_css`, `__dynamic__`, a bad `_element_id`, unsafe links and media IDs that are not attachments. It does not check the widget type. `__globals__` is refused by `sanitize_settings_patch()`, so pass only the settings that the client sends, not whole stored settings.
- `check_tree( $elements, $current = array() )`: 500 elements, depth 12, 1 MB of JSON, unique IDs, children only in containers. Pass the present tree as `$current`: elements that are unchanged (same ID and same data, children not counted) are not checked against the widget list. Without `$current`, every element is new. It does not check settings: pass every client value through `check_settings()`.

## Not tested on a real site

Only stubs so far. The staging script is `tests/staging/phase9/ED1.sh`.
