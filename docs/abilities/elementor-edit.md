# elementor-edit

Change one Elementor page or template, draft or live, with a batch of 1 to 50 operations: one state hash, one checkpoint, one save. Mode `write`, capability `edit_pages` (and `edit_post` for the page). Module: `modules/elementor-edit/`.

## Use

1. Call with `post_id`, `operations`, `dry_run: true`. The answer has `state_hash` and `plan` (counts, existing IDs that change, warnings). Set `require_preflight: true` to render and inspect the exact planned candidate during the dry run.
2. Call again with `confirm: true` and `expected_state_hash`.
3. The answer has a new `state_hash`. The next batch can use it without a dry run.

A page of 30 elements needs these two calls after the page exists. To undo a batch, call `checkpoint-restore` with its `checkpoint_id`.

## Required preflight and publication

`require_preflight: true` opts an edit into strict preflight. A dry run reports the planned candidate's `preflight`. On apply, the same check runs after write permissions, lock, live confirmations, guardrails and state validation, but before the first content mutation. If it fails or is inconclusive, no content is changed and no checkpoint is created. After a successful save, the stored tree is rendered and checked again; a failed or inconclusive post-save check uses the existing guarded rollback and returns `wpcmcp_write_failed` with `cause: wpcmcp_preflight_post_save_failed` and `rolled_back`.

The preflight hash is under `preflight.elementor_hash`; on a successful apply it matches the returned post-save `state_hash`. To publish an Elementor draft, use `wordpress-publish-page` with `confirm: true`, the current `expected_modified_gmt`, `require_preflight: true`, and `expected_elementor_hash` copied from a fresh passing `elementor-preview-check` result. The publish ability rechecks the Elementor hash before and after rendering and rechecks the page version and lock before changing status. A missing/stale hash, failed check or inconclusive check blocks publication. If a transition error returns after a hook changes the post status, the error data includes `actual_status`. Publishing a non-Elementor page keeps the existing contract when `require_preflight` is omitted; strict preflight is only available for Elementor pages.

`expected_template` and `expected_sidebar` can be supplied to `elementor-preview-check`, `elementor-edit` or strict publication to require supported layout evidence. See [elementor-preview](elementor-preview.md) for status values, checked enums and preflight limits. The report is a bounded content/layout check and does not render the full theme or client-side scripts.

Widget names and settings: `elementor-widget-schema`.

## Live documents

Documents with status `publish`, `private` or `future` are live. The dry run says so (`live: true`, `url`, a warning in `plan.warnings`). Drafts have `live: false` and none of the rules below. No operation changes the status.

- Applying needs `confirm_live: true` besides `confirm: true` (only the boolean `true` counts).
- The user needs the publish permission of the post type, for the dry run too: `publish_pages` for pages, `publish_posts` for `elementor_library`. The service role has `publish_pages` but **not** `publish_posts`, so it cannot change live templates.
- At most 20 operations.
- When the deletes of one batch together remove more than half of the elements that were on the page, `confirm_large_delete: true` is also needed. Elements added by the same batch do not count.
- After the save the page is rendered inside WordPress (`Frontend::get_builder_content()`, as `elementor-preview-check` does). When no element of the new tree renders, or a new or copied element is missing, the old tree is put back: `wpcmcp_write_failed` with `rolled_back` and `cause` `wpcmcp_elementor_render_failed` or `_render_missing`. An exception during the render counts as a failed render. A post password does not block the check.
- A published library template is shown on many pages: the answer has `affects: "template"`, and guardrails treat it as area `templates`.
- With LiteSpeed Cache or WP Rocket active, an applied batch returns `cache_purge_suggested: {post_ids: [..]}`, and so do the data of a `wpcmcp_write_failed` error. Nothing is purged here: call `cache-purge`. For a template, the pages that show it are not listed; use `cache-purge-all`.

The status is part of `state_hash`: a page published after the dry run gives `wpcmcp_edit_conflict`.

### What the render check does not prove

- The new tree is live from the save until the check ends. When the check fails, visitors may have seen it, and a page cache may have stored it: purge after a `rolled_back` answer too.
- Without `unfiltered_html`, `Document::save()` stores a kses-filtered tree for a moment before the exact tree is written.
- It renders the post content as the current user, not the theme, scripts, styles or layout. Display conditions can differ for visitors.
- A new or copied widget that renders nothing (empty text, a list with no posts, a hidden condition) is rolled back. So is a batch that leaves nothing on the page.
- A page with a "Read More" widget is rendered only up to that point outside a single-page view, so a new element after it is rolled back.
- A PHP fatal error during the render (memory, a broken plugin) cannot be caught: the new tree stays. Use `checkpoint-restore`.

## Operations

Applied in order to a copy of the tree. All or nothing: any invalid operation refuses the batch before a checkpoint is made. Errors carry `operation_index`, **counted from 1**.

| `op` | Fields | Notes |
|---|---|---|
| `add` | `parent_id`, `position`, `element` | `element` is `{type, settings?, children?, ref?}`. `type` is `container` or an allowed widget. |
| `update` | `element_id`, `settings`, `unset` | `settings` is merged (lists are replaced, an empty `{}` changes no stored object); new keys are allowed. `unset` removes keys. |
| `move` | `element_id`, `parent_id`, `position` | `position` counts after the element is taken out of its old place. |
| `duplicate` | `element_id` | The copy follows the original. Every element in it gets a new ID. |
| `delete` | `element_id`, `expected_descendants` | The number of elements inside, at any depth. A wrong number is refused and `descendants` says the right one. |

- `parent_id` is `"document"`, an element ID or `@ref`. `position` is 0 to the number of children.
- `ref` (1 to 32 letters, digits, `-`, `_`; at most 60 in a batch) names a new element. Later operations use `@ref`.
- The server makes all IDs (7 hex characters). A client ID is refused.

## Where an element may go

| Parent | May hold |
|---|---|
| document | container, legacy section |
| container | container, widget |
| legacy section | column |
| legacy column | widget. An inner section stays where it is: it can only be duplicated or deleted. |
| widget | nothing. The direct children of a widget (nested tabs) cannot be changed; what is inside them can. |

A widget at the document root is refused: put it in a container.

## What may be written

- `add` and `update`: only the types of `WPCMCP_Elementor_Policy` (the list of `elementor-document.md`), and only settings that pass its `check_settings()`. Text with a `<script` tag is refused. A stored dynamic value cannot be changed inside; it can be replaced with a plain value or removed.
- Other widgets already on the page: `move`, `delete`, `duplicate`.
- `duplicate` refuses an element that is, or holds, an `html`, `shortcode`, `form`, `global`, `template`, `code-highlight`, `wp-widget-*` or atomic `e-*` widget.
- Atomic `e-*` elements cannot be named by any operation. A container that holds one can be moved or deleted.

## Legacy section and column settings

`update` also takes an existing legacy `section` or `column`. Only settings change: ID, children, their order and the hierarchy stay. Sections and columns still cannot be added, and `duplicate`, `delete` and `move` keep their rules. Every key in `settings` and `unset` must be in the list below, and the value after the merge must be valid.

| Keys | Element | Values |
|---|---|---|
| `layout`, `content_width`, `gap`, `gap_columns_custom`, `height`, `height_inner`, `custom_height`, `custom_height_inner`, `column_position`, `content_position`, `overflow`, `stretch_section`, `reverse_order_tablet`, `reverse_order_mobile` | section | Elementor's option values; sliders are `{unit, size}` |
| `structure` | section | a preset for the present number of columns: `10`, `20` to `22`, `30` to `34`, `40` to `100`. It does not change column widths |
| `_inline_size` (1 to 100), `content_position`, `align`, `space_between_widgets` | column | |
| `background_background`, `background_color`, `background_color_b`, the two color stops, gradient type, angle and position, `background_image`, `background_position`, `background_attachment`, `background_repeat`, `background_size` | both | colors are hex, `rgb()` or `hsl()`; an image is `{id, url}` of an attachment |
| `margin`, `padding`, `z_index` | both | `{unit, top, right, bottom, left, isLinked}`; at most 5000 px or 100 em/rem |
| `hide_desktop`, `hide_tablet`, `hide_mobile` and the other breakpoints | both | `""` or `hidden-<device>` |
| `css_classes` | both | letters, digits, `-`, `_` and spaces |

Responsive suffixes (`_tablet`, `_mobile` and the other breakpoints) are taken for spacing, sizes, heights, alignment and the background image. `_column_size`, custom CSS and custom attributes are not writable.

## nav-menu

The `nav-menu` widget can be added and updated, with the reviewed keys of [elementor-widget-schema](elementor-widget-schema.md) only, while the widget is installed.

## Refused

Other statuses such as `pending` or `trash` (`wpcmcp_elementor_status_refused`), the kit, a locked page, a newer autosave, a page not built with Elementor, a guardrail on the post. No page settings, no raw tree, no "replace all".

## Answer

`applied`, `dry_run`, `state_hash`, `checkpoint_id`, `checkpoint`, `audit_request_id`, `css_regenerated`, `element_count`, `live`, `url` (live only), `affects` (published templates), `cache_purge_suggested`, `id_map` (ref to ID), `changed_ids` (added, updated, moved, copied and deleted; at most 200, with `changed_total` and `changed_truncated`), optional `preflight`, `plan` (dry run only), `before` and `after`. `before` and `after` never hold settings; their `title` and `template` are cut to 80 characters.

In a dry run `changed_ids` lists only elements that already exist, because new IDs are made again on apply. The source of a `duplicate` does not change and is not listed.

## Errors

| Code | Meaning |
|---|---|
| `wpcmcp_elementor_operation_invalid` | unknown operation or field, or nothing to do |
| `wpcmcp_elementor_element_not_found`, `wpcmcp_elementor_id_not_unique` | the ID names no element, or more than one |
| `wpcmcp_elementor_ref_unknown`, `wpcmcp_elementor_ref_invalid` | `@ref` not defined yet; bad or repeated `ref` |
| `wpcmcp_elementor_client_id` | a new element came with an ID |
| `wpcmcp_elementor_parent_invalid`, `wpcmcp_elementor_move_into_self`, `wpcmcp_elementor_widget_child`, `wpcmcp_elementor_position_invalid` | the place is not possible |
| `wpcmcp_elementor_descendants_mismatch` | wrong `expected_descendants` |
| `wpcmcp_elementor_widget_not_allowed`, `wpcmcp_elementor_duplicate_refused`, `wpcmcp_elementor_atomic` | this type cannot be written that way |
| `wpcmcp_elementor_setting_blocked`, `wpcmcp_elementor_setting_unsafe` | a setting is refused |
| `wpcmcp_elementor_patch_invalid`, `_patch_too_large`, `_patch_too_deep` | `settings` is not an object, over 64 KB, or over 12 levels |
| `wpcmcp_elementor_tree_invalid`, `wpcmcp_elementor_tree_too_large` | over 500 elements, 12 levels or 1 MB |
| `wpcmcp_publish_forbidden` | live document, no publish permission |
| `wpcmcp_elementor_live_confirmation_required` | live document, no `confirm_live: true` |
| `wpcmcp_elementor_live_operations_limit` | over 20 operations on a live document |
| `wpcmcp_elementor_large_delete_confirmation_required` | over half deleted, no `confirm_large_delete: true`; `operation_index` is the delete that passed half |
| `wpcmcp_elementor_render_unavailable` | Elementor cannot render, so nothing was saved |
| `wpcmcp_elementor_preflight_failed` | the planned candidate failed a required preflight, so no content was changed |
| `wpcmcp_preflight_post_save_failed` | the stored result failed a required preflight; it is reported as the `cause` of `wpcmcp_write_failed` and the guard attempts rollback |
| `wpcmcp_edit_conflict` | the page changed: read the hash again |
| `wpcmcp_write_failed` | save, check or CSS failed; `rolled_back` says whether the old tree is back |

## Differences from Elementor's documentation

The data-structure pages show 7 or 8 character IDs; this module makes 7 hex characters, as the editor does. In 4.4.4 `Document::save()` filters the data with kses for users without `unfiltered_html`; `save_exact()` writes the planned tree when the stored one differs.

## Limits

Tested with stubs only until `tests/staging/phase9/EL4.sh` and `EL5.sh` have run on a real site.
