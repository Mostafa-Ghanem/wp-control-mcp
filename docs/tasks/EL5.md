# EL5: elementor-edit on published pages

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.4 | 6 | Claude Sonnet 5.6 Medium | EL4, PV1, CP1 | Required | `task/EL5` |

> **Sensitive: live content.** Claude Opus reviews every line before the merge. If a rule here cannot be met, stop and ask; do not weaken it.

## Goal

Allow the same batch on a live page, with stricter rules. Start only after the EL4 staging check has passed.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- Published, private and scheduled posts need `confirm_live: true` in addition to `confirm`, and the publish permission of the post type. Without it: `wpcmcp_elementor_live_confirmation_required`. The dry run says that the page is live and gives its URL.
- Allow at most 20 operations on a live page. A `delete` that removes more than half of the elements also needs `confirm_large_delete: true`.
- After the save, and inside the guard's `verify`, render the page through the method that PV1 uses. Nothing rendered, or a new element missing: restore the old tree.
- Return `cache_purge_suggested: { "post_ids": [ … ] }` when a page cache is active, so the client calls `cache-purge`. Do not purge here.
- Library templates (`elementor_library`) that are published affect many pages: count as live, and return `affects: "template"`. Their guardrail target gets the area `templates` too.
- The status can change between dry run and write: it is part of the state, so a stale hash refuses it. Test that.

## Do not

- No change of the post status.
- No weaker checks for drafts.
- No autosave or staged copy.

## Files you own

- `wp-control-mcp/modules/elementor-edit/**`
- `docs/abilities/elementor-edit.md`
- `tests/acceptance/EL5-elementor-edit-live-test.php` (new)
- `tests/staging/phase9/EL5.sh` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://github.com/elementor/elementor/blob/4.4.4/core/base/document.php>

## Acceptance criteria

- `EL4` tests pass, except the one line that said published pages are refused; replace it with the new rule.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/EL5-elementor-edit-live-test.php` from this list before the code, and commit it while it fails. Cover every line:

- Published page without `confirm_live`: refused, nothing saved.
- Draft published after the dry run: conflict.
- Render fails after the save: exact old tree, `rolled_back`.
- 21 operations on a live page: refused. 50 on a draft: works.
- Large delete without the extra confirmation: refused.
- User without `publish_pages`: refused on a live page.
- A guardrail on `front_page` or `templates`: refused.
- Published header template: `affects` is there.

## Staging check

On a published staging test page: edit, purge, check without a login, restore, purge, check again.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh EL5
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh EL5   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
