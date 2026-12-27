# EL4: elementor-edit: change a draft with one batch

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.3 | 5 | Claude Sonnet 5.6 Medium | ED1, GR1, EL1 | Required | `task/EL4` |

> **Sensitive: data integrity, stored markup.** Claude Opus reviews every line before the merge. If a rule here cannot be met, stop and ask; do not weaken it.

## Goal

Single-element tools need two calls per element, and only 10 checkpoints are kept, so after a long build the original is lost. One batch means one hash, one checkpoint, one save.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- Module `elementor-edit`, ability of the same name, mode `write`, capability `edit_pages`, through `WPCMCP_Guard::run_write()` with type `elementor_document`. `read`, `restore` and `same` come from `WPCMCP_Elementor_Document`.
- Input: `post_id`, `operations` (1 to 50), guard fields. Only posts with status `draft` in v1: otherwise `wpcmcp_elementor_draft_only`.
- Operations, applied in order to a copy of the tree: `add` (`parent_id` or `document`, `position`, `element` with `type`, `settings`, `children`, optional `ref`), `update` (`element_id`, `settings` merged, `unset` keys), `move` (`element_id`, `parent_id`, `position`), `duplicate`, `delete` (`element_id`, `expected_descendants`). A later operation may use `@ref` instead of an ID.
- Unlike `elementor-update-widget`, `update` may add new keys, but only on allowed widget types and through `WPCMCP_Elementor_Policy::check_settings()`. Check the merged settings too: a patch must not change the inside of a stored dynamic value (`$$type: dynamic`), as `elementor-update-widget` does. On other widgets that are already on the page: `move`, `delete` and `duplicate` only. Duplicating a form or HTML widget is refused.
- The server makes the IDs: 7 hex characters, unique in the tree. A client ID is refused. `duplicate` gives new IDs to every descendant.
- All or nothing. Any invalid operation refuses the batch before the checkpoint, with `operation_index` and a code. Refuse a move into itself or its descendant, a widget as parent, and a second element with the same ID. `delete` must state the right number of descendants.
- The dry run plans the full batch and returns `state_hash` and a `plan`: counts, IDs that change, warnings. After the write: new `state_hash` (the next batch needs no dry run), `id_map` for the refs, changed IDs, number of elements, `checkpoint_id`, `css_regenerated`. Replace the `before` and `after` of the guard with `public_view()`.
- Verify that the saved tree equals the planned tree exactly. Untouched elements must be identical.
- Register the guardrail target: the post.

## Do not

- No published pages (EL5), no atomic `e-*` elements (EL2 has the native abilities), no page settings, no kit.
- No raw tree input, and no `replace all`.

## Files you own

- `wp-control-mcp/modules/elementor-edit/**` (new)
- `docs/abilities/elementor-edit.md` (replace the F03 stub)
- `tests/acceptance/EL4-elementor-edit-test.php` (new)
- `tests/staging/phase9/EL4.sh` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://developers.elementor.com/docs/data-structure/>
- <https://github.com/elementor/elementor/blob/4.4.4/core/base/document.php>

## Acceptance criteria

- A page of 30 elements needs at most 2 calls after the page exists, and one restore returns the exact start.
- The answer to a batch of 50 stays under 8 KB.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/EL4-elementor-edit-test.php` from this list before the code, and commit it while it fails. Cover every line:

- Build a hero (container, heading, text, button) in one batch with refs.
- Operation 7 of 10 is invalid: nothing changed, no checkpoint, index 7 returned.
- Move into its own descendant: refused.
- `delete` with a wrong `expected_descendants`: refused, and the right number is returned.
- Two batches with the hash from the first answer: both applied.
- Stale hash: `wpcmcp_edit_conflict`.
- HTML widget elsewhere on the page: byte for byte the same after the batch, without `unfiltered_html`.
- `add` of `html`, `shortcode`, `form` and `e-heading`: refused.
- Script in a heading: filtered or refused, never stored.
- Save, verify or CSS fails: exact old tree.
- Duplicate of a nested container: all IDs new, settings equal.
- Published page, lock, autosave: refused.
- `position` below 0 or past the end: refused.
- An unknown `@ref`, or one used before its `add`: refused.
- `before` and `after` contain no settings.

## Staging check

Build a 30-element draft with an uploaded image, run `elementor-preview-check`, open it in the editor and save there, edit again, restore the first checkpoint.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh EL4
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh EL4   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
