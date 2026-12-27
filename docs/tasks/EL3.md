# EL3: elementor-page-create: a draft that opens in Elementor

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.3 | 5 | Gemini Neon Medium | ED1, GR1 | Required | `task/EL3` |

> **Sensitive: page creation, data integrity.** Claude Opus reviews every line before the merge. If a rule here cannot be met, stop and ask; do not weaken it.

## Goal

Create a draft page that Elementor opens at once, with the right page template.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- Module `elementor-page-create`, ability of the same name, mode `write`, capability `edit_pages`, guarded like `content-create`: the state is the list of posts with the same title, so a repeated call is noticed.
- Input: `title`, `slug`, `parent_id`, `template` (`default`, `elementor_theme`, `elementor_header_footer`, `elementor_canvas`), `hide_title`, `starter` (`none` or `container`), `language` (a WPML code).
- Create the draft with `wp_insert_post()`, then through the Elementor document: `set_is_built_with_elementor( true )`, and the page settings `template` and `hide_title`. Check after saving that `_elementor_edit_mode`, `_elementor_template_type`, `_elementor_version` and `_wp_page_template` are stored.
- The starter is one empty container with a server-made ID, saved with `save_exact()`.
- Return the ID, `edit_url`, the Elementor editor URL, the template, and `state_hash` from `WPCMCP_Elementor_Document::state()`, so that `elementor-edit` can start without another dry run.
- With WPML: set the language only when it is active. An unknown code is refused before anything is created. Without WPML, `language` is refused.
- On a failure delete only the draft this call made. Register the guardrail target: post type `page`.

## Do not

- Always a draft; no status input.
- No copying: that is P01's `page-duplicate`.
- No content or elements input: that is `elementor-edit`.
- No theme-specific meta.

## Files you own

- `wp-control-mcp/modules/elementor-page-create/**` (new)
- `docs/abilities/elementor-page-create.md` (replace the F03 stub)
- `tests/acceptance/EL3-elementor-page-create-test.php` (new)
- `tests/staging/phase9/EL3.sh` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://github.com/elementor/elementor/blob/4.4.4/modules/mcp/abilities/create-page-ability.php>
- <https://github.com/elementor/elementor/blob/4.4.4/modules/page-templates/module.php>

## Acceptance criteria

- The user needs `create_posts` of the type `page` and, for a parent, `edit_post` on it.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/EL3-elementor-page-create-test.php` from this list before the code, and commit it while it fails. Cover every line:

- Each template value: the right meta.
- Elementor save fails: the draft is gone, no other post touched.
- Same title again with the old hash: `wpcmcp_edit_conflict`.
- Unknown template or language, parent in Trash: refused, nothing created.
- Dry run creates nothing.
- The returned `state_hash` equals the hash in the next `elementor-edit` dry run (test it against `WPCMCP_Elementor_Document`).
- A guardrail on type `page`: refused.
- Title with quotes, a backslash and Arabic: stored exactly.

## Staging check

Create one page per template, open each in the editor and look at the front end.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh EL3
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh EL3   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
