# FO1: Read forms and entries

| Phase | Wave | Model | Needs first | Branch |
|---|---|---|---|---|
| 12 | 6 | Claude Haiku (max) | M02 | `task/FO1` |

> **Sensitive: personal data.** Claude Opus reviews every line before the merge. If a rule here cannot be met, stop and ask; do not weaken it.

## Goal

List forms and read entries for the form plugin the owner chooses.

Read `docs/project-map.md` first. It has the module format, the guarded write, the test helpers and the working rules.

## Do

- Module `forms-read` with one adapter file per plugin. First: Elementor Pro submissions, and Contact Form 7 forms (it stores no entries). Add WPForms or Gravity Forms if the owner uses them.
- Abilities `form-list`, `form-entry-list`, `form-entry-get`. Capability `manage_options`: entries are personal data.

## Do not

- No export of all entries in one call: 50 per page.
- No direct table reads when the plugin has an API; say so where it does not.

## Files you own

- `wp-control-mcp/modules/forms-read/**` (new)
- `tests/manifest/forms-read.txt`
- `docs/abilities/forms-read.md` (new)
- `tests/acceptance/FO1-forms-read-test.php` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://elementor.com/help/form-submissions/>
- <https://contactform7.com/docs/>
- <https://wpforms.com/developers/>

## Acceptance criteria

- List views hide field values; only `form-entry-get` shows them and it is audited.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/FO1-forms-read-test.php` from this list before the code, and commit it while it fails. Cover every line:

- No form plugin: clear error.
- List output contains no email address from the test data.
- Reading an entry writes an audit entry without the values.
- Service user without `manage_options`: refused.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh FO1
bash tests/verify.sh
git diff --stat phase8/integration...HEAD
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
