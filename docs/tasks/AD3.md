# AD3: wp-admin: give or take the backup and audit capabilities

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.4 | 6 | Claude Sonnet 5.6 Medium | AD1, AD2, GR2 | Required | `task/AD3` |

> **Sensitive: security, permissions.** Claude Opus reviews every line before the merge. If a rule here cannot be met, stop and ask; do not weaken it.

## Goal

Today an administrator needs WP-CLI to get `wpcmcp_manage_backups` or `wpcmcp_view_audit`. Offer it in wp-admin without making it easy to misuse.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- Module `admin-capabilities`, no abilities. Page **Settings → MCP Capabilities**, `manage_options`; on multisite also a super administrator.
- A fixed list in the code: `wpcmcp_manage_backups` and `wpcmcp_view_audit`. Nothing from the request may name another capability.
- The target is one existing user of this site with the role `administrator`. Refuse a user who has the role `grenada_mcp_service`, also next to another role. Grant with `$user->add_cap()` and take back with `$user->remove_cap()`, on the user only, never on a role.
- Explain what each one allows. Backups: a full copy of the database with personal data and password hashes. Show where a capability comes from; one that comes from a role cannot be switched here.
- Each change needs a nonce, the acting user's password (as in GR2, with at most 5 wrong tries in 15 minutes per user) and a confirmation that names the user and the capability.
- After the change, read the user again and verify. Audit with operation `grant_capability` or `revoke_capability`, the capability and the target user ID. Email the site administrator and the target user: who, what, when, and where to undo it. A failed email is shown and audited, and does not undo a removal; a grant whose audit entry cannot be stored is taken back.
- Say that existing OAuth connections and Application Passwords of that user get the capability at once.

## Do not

- Never `wpcmcp_execute_code`: list it as "only by WP-CLI, see the code gate".
- No REST route, no ability, no bulk action.
- No password in logs, emails, URLs or redirects.

## Files you own

- `wp-control-mcp/modules/admin-capabilities/**` (new)
- `docs/abilities/admin-capabilities.md` (replace the F03 stub)
- `tests/acceptance/AD3-admin-capabilities-test.php` (new)
- `tests/staging/phase9/AD3.sh` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://developer.wordpress.org/reference/classes/wp_user/add_cap/>
- <https://developer.wordpress.org/reference/functions/wp_mail/>

## Acceptance criteria

- The rate limit and the password check cannot be avoided with two parallel requests that each count from zero.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/AD3-admin-capabilities-test.php` from this list before the code, and commit it while it fails. Cover every line:

- Posted capability `wpcmcp_execute_code`, `manage_options` or an array: refused, nothing changed.
- Target is the service user, an editor, an unknown user, a user of another site: refused.
- No nonce, no capability, wrong password: refused. The sixth try: refused although the password is right.
- Password with a quote and a backslash: accepted.
- Grant, then the audit entry fails: taken back.
- Email fails: reported and audited.
- Capability from a role: no switch, and a posted removal is refused.
- User name with HTML: escaped on the page and plain in the email.
- Multisite without super administrator: refused.
- Each change makes exactly one audit entry without the password.

## Staging check

Grant and take back the audit capability on staging. Check the email, the audit entry and an MCP call before and after.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh AD3
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh AD3   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
