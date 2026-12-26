# FO2: Create and change forms

| Phase | Wave | Model | Needs first | Branch |
|---|---|---|---|---|
| 12 | 7 | GPT Luna (max) | FO1, C02 | `task/FO2` |

> **Sensitive: personal data.** Claude Opus reviews every line before the merge. If a rule here cannot be met, stop and ask; do not weaken it.

## Goal

Create a form and change its fields and mail settings.

Read `docs/project-map.md` first. It has the module format, the guarded write, the test helpers and the working rules.

## Do

- Module `forms-write`, abilities `form-create`, `form-update`, first for Contact Form 7 through its own classes. For Elementor forms, use Elementor's abilities through the bridge.
- State is the complete form definition. Show recipient changes separately in `dry_run`.

## Do not

- No change of payment settings or API keys in forms.
- No form delete.

## Files you own

- `wp-control-mcp/modules/forms-write/**` (new)
- `tests/manifest/forms-write.txt`
- `docs/abilities/forms-write.md` (new)
- `tests/acceptance/FO2-forms-write-test.php` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://contactform7.com/docs/>

## Acceptance criteria

- A recipient change needs `confirm_recipient` equal to the new address, because it redirects customer data.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/FO2-forms-write-test.php` from this list before the code, and commit it while it fails. Cover every line:

- Create, read back, update one field: the others are unchanged.
- Mail header injection in a subject or address: refused.
- Recipient changed without `confirm_recipient`: refused.
- Failure restores the definition.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh FO2
bash tests/verify.sh
git diff --stat phase8/integration...HEAD
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
