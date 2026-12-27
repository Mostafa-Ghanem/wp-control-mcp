# elementor-edit

Change one Elementor **draft** with a batch of 1 to 50 operations: one state hash, one checkpoint, one save. Mode `write`, capability `edit_pages` (and `edit_post` for the page). Module: `modules/elementor-edit/`.

## Use

1. Call with `post_id`, `operations`, `dry_run: true`. The answer has `state_hash` and `plan` (counts, existing IDs that change, warnings).
2. Call again with `confirm: true` and `expected_state_hash`.
3. The answer has a new `state_hash`. The next batch can use it without a dry run.

A page of 30 elements needs these two calls after the page exists. To undo a batch, call `checkpoint-restore` with its `checkpoint_id`.

Widget names and settings: `elementor-widget-schema`.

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

## Refused

Posts that are not drafts (`wpcmcp_elementor_draft_only`), the kit, a locked page, a newer autosave, a page not built with Elementor, a guardrail on the post. No page settings, no raw tree, no "replace all".

## Answer

`applied`, `dry_run`, `state_hash`, `checkpoint_id`, `checkpoint`, `audit_request_id`, `css_regenerated`, `element_count`, `id_map` (ref to ID), `changed_ids` (added, updated, moved, copied and deleted; at most 200, with `changed_total` and `changed_truncated`), `plan` (dry run only), `before` and `after`. `before` and `after` never hold settings; their `title` and `template` are cut to 80 characters.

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
| `wpcmcp_edit_conflict` | the page changed: read the hash again |
| `wpcmcp_write_failed` | save, check or CSS failed; `rolled_back` says whether the old tree is back |

## Differences from Elementor's documentation

The data-structure pages show 7 or 8 character IDs; this module makes 7 hex characters, as the editor does. In 4.4.4 `Document::save()` filters the data with kses for users without `unfiltered_html`; `save_exact()` writes the planned tree when the stored one differs.

## Limits

Tested with stubs only until `tests/staging/phase9/EL4.sh` has run on a real site.
