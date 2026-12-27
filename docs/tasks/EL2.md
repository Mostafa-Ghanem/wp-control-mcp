# EL2: External bridge: checkpoints that can be restored, native Elementor V4 editing

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.3 | 4 | Claude Sonnet 5.6 Medium | ED1, GR1, H02 | Required | `task/EL2` |

> **Sensitive: permissions, data integrity.** Claude Opus reviews every line before the merge. If a rule here cannot be met, stop and ask; do not weaken it.

## Goal

Elementor's own abilities build V4 (atomic) layouts, so we do not rebuild that. But a bridged write saves its checkpoint as `external` with the ability name as ID: it cannot be restored later, and 10 are shared by all pages.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- A profile entry may have `resource`: `fn( $input )` returning `array( 'type' => …, 'id' => … )` or `WP_Error`. With it, `execute_guarded()` uses that type and ID, and the checkpoint works with `checkpoint-restore`. Without it, nothing changes. An invalid value refuses the write.
- A profile entry may have `targets` (the format of GR1). The bridge adds these to `wpcmcp_guardrail_targets`.
- The bridge returns the full `before` and `after`. With `resource`, pass them through the restorer's `public` callback.
- In `profiles/elementor.php` add `elementor/list-widget-schemas` and `elementor/get-widget-schemas` (read), and `elementor/build-composition` and `elementor/manage-elements` (write). Both writes use `resource` = `elementor_document` and the post ID, `state` and `restore` from `WPCMCP_Elementor_Document`, and `targets` = that post.
- `pre_execute` for both writes: post type `page` or `elementor_library`, **status `draft` only** (on published pages Elementor stages the change in an autosave, and our writers then refuse the page), and no custom HTML, shortcode, script or form elements in the input. Refuse with a clear reason.
- `manage-elements` reports errors per operation while others are saved. If any operation failed, treat the write as failed and restore.
- Use only the names that H02 saw on staging. If one is missing there, leave it out and report it.

## Do not

- Do not add `create-page`, `publish-document`, `clear-cache`, `manage-classes`, `manage-global-variable`, `manage-experiments` or `update-page-settings`.
- Do not change the entry of `elementor/manage-site-parts`, except to add `targets`.
- No change to the WooCommerce profiles.

## Files you own

- `wp-control-mcp/modules/external-bridge/**` (without the WooCommerce profiles)
- `docs/abilities/external-bridge.md`
- `docs/abilities/theme-builder.md`
- `tests/acceptance/EL2-bridge-restore-targets-test.php` (new)
- `tests/staging/phase9/EL2.sh` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://github.com/elementor/elementor/blob/4.4.4/modules/mcp/abilities/manage-elements-ability.php>
- <https://github.com/elementor/elementor/blob/4.4.4/modules/mcp/abilities/build-composition-ability.php>
- <https://github.com/elementor/elementor/blob/4.4.4/modules/mcp/abilities/utils/document-mutation-save.php>

## Acceptance criteria

- `M02`, `T01`, `WC1` and `WC2` tests pass unchanged.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/EL2-bridge-restore-targets-test.php` from this list before the code, and commit it while it fails. Cover every line:

- Bridged write with `resource`: the checkpoint is found under `elementor_document` and restored by ID.
- 11 writes on page A and 1 on page B: the checkpoint of page B is still there.
- Entry without `resource`: same behaviour and same answer as before.
- Published page: refused before the native ability runs.
- One of three operations fails: everything is restored, `rolled_back` true.
- HTML widget in `build-composition` XML, also with odd case: refused.
- A guardrail on the page: refused.
- `before` and `after` contain no settings.
- The native ability throws: restored and audited.

## Staging check

With the profile enabled: build a small V4 draft, change it, restore it by checkpoint ID, open it in the editor.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh EL2
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh EL2   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
