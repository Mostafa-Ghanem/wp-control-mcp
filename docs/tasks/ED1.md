# ED1: Shared Elementor document state, exact restore and widget policy

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.3 | 3 | Claude Sonnet 5.6 Medium | E03, V03 | Required | `task/ED1` |

> **Sensitive: data integrity, stored markup.** Claude Opus reviews every line before the merge. If a rule here cannot be met, stop and ask; do not weaken it.

## Goal

EL2, EL3, EL4 and EL5 all need the same three things: the full state of a document, an exact restore, and one list of what may be written. Build them once.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- Module `elementor-document`, no abilities. Class `WPCMCP_Elementor_Document`.
- `state( $post_id )`: `WP_Error`, or an array with `id`, `post_type`, `status`, `title`, `modified_gmt`, `elements`, `page_settings`, `template`, `edit_mode`. Post types `page` and `elementor_library`, with `edit_post`. An autosave newer than the document gives `wpcmcp_elementor_staged_changes`, and a lock gives `wpcmcp_content_locked`.
- `restore( $post_id, $state )`: elements through `WPCMCP_Elementor_Support::save_exact( $post_id, $elements, true )`, then page settings and template meta exactly, then CSS. It never changes the status. `same( $now, $before )`: everything except `modified_gmt`.
- `public_view( $state )`: `state_hash`, status, title, number of elements, template. Never settings.
- Register the type `elementor_document` on `wpcmcp_checkpoint_restorers` with `read`, `restore`, `same` and `public`.
- Class `WPCMCP_Elementor_Policy`: `widget_allowed( $type )`, `check_settings( $type, $settings )`, `check_tree( $elements )`. V1 allows `container` and these widgets: `heading`, `text-editor`, `image`, `button`, `icon`, `icon-box`, `image-box`, `icon-list`, `divider`, `spacer`, `counter`, `progress`, `testimonial`, `tabs`, `accordion`, `toggle`, `alert`, `social-icons`, `image-gallery`, `image-carousel`, `star-rating`, `video`. The filter `wpcmcp_elementor_allowed_widgets` may only remove entries.
- `check_settings()` runs `sanitize_settings_patch()` and also refuses `custom_attributes`, `custom_css`, `__dynamic__`, `_element_id` with invalid characters, URLs other than http, https, mailto, tel, `#` or a relative path, and media IDs that are not attachments.
- `check_tree()` limits: 500 elements, depth 12, 1 MB of JSON, unique IDs, children only in containers. Elements that are already on the page are not checked against the widget list; only new or changed ones are.

## Do not

- Never add `html`, `shortcode`, `form`, `global`, `template`, `wp-widget-*`, `code-highlight` or any atomic `e-*` type to the list.
- No writes to `_elementor_data` outside `save_exact()`.

## Files you own

- `wp-control-mcp/modules/elementor-document/**` (new)
- `docs/abilities/elementor-document.md` (replace the F03 stub)
- `tests/acceptance/ED1-elementor-document-test.php` (new)
- `tests/staging/phase9/ED1.sh` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://github.com/elementor/elementor/blob/4.4.4/core/base/document.php>
- <https://github.com/elementor/elementor/blob/4.4.4/core/settings/page/manager.php>
- <https://developers.elementor.com/docs/data-structure/>

## Acceptance criteria

- State, restore and state again give the same hash apart from `modified_gmt`, without `unfiltered_html`.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/ED1-elementor-document-test.php` from this list before the code, and commit it while it fails. Cover every line:

- Page settings and template restored exactly; a key that was not there is removed.
- A document with an HTML widget: exact after the restore.
- `public_view()` never contains settings, also through `checkpoint-restore`.
- The filter tries to add `html`: still refused.
- `javascript:`, `data:` and a mixed-case scheme in a link: refused, also nested in a repeater.
- 501 elements, depth 13, duplicate ID, a child in a widget: refused.
- Lock, autosave, no `edit_post`: refused.
- Restore of a document that was published in the meantime: the status stays published.

## Staging check

State, change by hand in the editor, restore, compare hashes on a draft that uses containers, a repeater and a global color.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh ED1
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh ED1   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
