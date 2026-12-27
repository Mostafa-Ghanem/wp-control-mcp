# AD2: wp-admin: read-only audit log and checkpoint viewer

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.2 | 3 | Claude Sonnet 5.6 Medium | V03 | Not required | `task/AD2` |

## Goal

The owner sees what agents changed without SSH or an MCP client.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- Module `audit-viewer`, no abilities. Page **Tools → MCP Audit Log**, visible with `manage_options` or `wpcmcp_view_audit`.
- Use `WPCMCP_Audit_Read::list_audit()` and `list_checkpoints()`; do not query the posts again. Check the capability again in the render method.
- Two tabs: writes (time in the site's zone, user, ability, resource, status, error code, checkpoint) and checkpoints (type, resource, `restorable`). Filters by ability, status, resource and date with GET. 20 per page, previous and next links.
- For a restorable checkpoint show the exact MCP call (`checkpoint-restore` with its ID) to copy. No restore button.
- CSV export of the filtered writes, at most 5000 rows, through `admin-post.php` with a nonce and the same capability. Put `'` before a cell that starts with `=`, `+`, `-`, `@`, a tab or a carriage return. Send `Content-Disposition: attachment`, `nosniff` and no-cache headers.
- Escape every value: log text comes from clients. Works in RTL.

## Do not

- No write, delete or restore on this page.
- Never show saved content, code or the output of code runs.
- No outside scripts, fonts or styles.

## Files you own

- `wp-control-mcp/modules/audit-viewer/**` (new)
- `docs/abilities/audit-viewer.md` (replace the F03 stub)
- `tests/acceptance/AD2-audit-viewer-test.php` (new)
- `tests/staging/phase9/AD2.sh` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://developer.wordpress.org/apis/security/escaping/>
- <https://developer.wordpress.org/reference/functions/add_management_page/>

## Acceptance criteria

- The static verifier forbids `fopen()`: build each CSV line as a string and `echo` it.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/AD2-audit-viewer-test.php` from this list before the code, and commit it while it fails. Cover every line:

- User without both capabilities: no menu, and a direct call renders nothing.
- Ability name, resource and error with `<script>`: escaped on the page.
- A cell `=HYPERLINK(...)`: neutralized in the CSV; quotes and newlines are quoted correctly.
- Export without a nonce, or without the capability: refused.
- A corrupt entry is shown as corrupt.
- Checkpoint without a restorer: no restore call shown.
- A user with only `wpcmcp_view_audit` can open it.
- Filters stay in the page links.

## Staging check

Open both tabs in Arabic and English with real entries. Open the CSV in a spreadsheet.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh AD2
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh AD2   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
