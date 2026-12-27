# GR2: wp-admin page for guardrails and the managed-code switch

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.1 | 4 | Claude Sonnet 5.6 Medium | GR1 | Required | `task/GR2` |

> **Sensitive: security, permissions.** Claude Opus reviews every line before the merge. If a rule here cannot be met, stop and ask; do not weaken it.

## Goal

The owner adds and removes rules without a terminal, and can stop the service account from running PHP through managed plugins.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- Module `guardrails-admin`, no abilities. Page **Settings → MCP Guardrails**, `manage_options`.
- List the rules with type, target (post title and link), note and `locked`. Locked rules have no controls and say that they come from `wp-config.php`.
- Add a rule: type, value, note (at most 200 characters). Post by ID with the title shown after saving; abilities from a list of registered writes; post types and areas from lists. One click for "Protect the front page".
- Switch: "Block PHP through managed plugins for the service account" (`managed_code`). Explain what it blocks, and what still works.
- Save through `admin-post.php` with a nonce and `WPCMCP_Guardrails::save()`. Removing a rule, or allowing managed code again, also needs the account password (same check as the code gate, with slashes handled) and at most 5 wrong tries in 15 minutes per user. Adding a rule needs no password.
- If the configuration is corrupt, show the error and a reset form that needs the password. Show a ready `define( 'WPCMCP_GUARDRAILS', … )` line for `wp-config.php`.
- Show the limits from GR1 on the page.

## Do not

- No REST route or ability for saving.
- No storage of its own: only `WPCMCP_Guardrails`.
- Never log or echo a password.

## Files you own

- `wp-control-mcp/modules/guardrails-admin/**` (new)
- `docs/abilities/guardrails-admin.md` (replace the F03 stub)
- `tests/acceptance/GR2-guardrails-admin-test.php` (new)
- `tests/staging/phase9/GR2.sh` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://developer.wordpress.org/apis/security/nonces/>
- <https://developer.wordpress.org/reference/functions/wp_check_password/>

## Acceptance criteria

- Saving two forms from two tabs does not silently drop a rule: send the hash of the loaded rules and refuse when it changed.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/GR2-guardrails-admin-test.php` from this list before the code, and commit it while it fails. Cover every line:

- No capability or no nonce: refused, nothing stored.
- Remove a rule without a password or with a wrong one: refused; the sixth try is refused for 15 minutes.
- A posted removal of a locked rule: ignored and reported.
- Post ID that does not exist, unknown type or area: refused.
- Note with HTML: escaped.
- Stale form: refused, the rules stay.
- The switch changes `managed_code_blocked()`.
- Corrupt configuration: the page still opens, and the reset needs the password.
- The generated `define` line gives the same rules when parsed.

## Staging check

Add the front page rule in wp-admin, try an MCP write, remove the rule with the password.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh GR2
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh GR2   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
