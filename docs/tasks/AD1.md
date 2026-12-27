# AD1: wp-admin: setup guide and health check

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.2 | 4 | Gemini Neon Medium | SC1, GR1, CP1 | Not required | `task/AD1` |

## Goal

A site owner connects a client and sees what is wrong without the docs or a terminal.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- Module `admin-setup`, no abilities. Page **Settings → MCP Setup**, `manage_options`.
- Guide in four steps: requirements, service account (is there a user with the role `grenada_mcp_service`?), connection (both endpoint URLs, OAuth or Application Password, a copyable client configuration with placeholders), first call (`site-context-get`). Link to the OAuth, external profiles, guardrails, code gate and audit pages when they exist.
- Health check with status `good`, `warning` or `problem`, and one sentence on what to do. Local checks: WordPress and PHP versions, MCP Adapter, Abilities API, HTTPS, `WPCMCP_Module_Registry::errors()`, permalinks, Application Passwords available, OAuth module, revisions enabled, `EMPTY_TRASH_DAYS`, two page caches at once, managed code allowed for the service account, corrupt guardrails, the code gate open.
- Live check only on a button with a nonce: `wp_remote_get()` to this site's own `/mcp` and `/meta` URLs from `rest_url()`, timeout 5, no redirects, no credentials. An answer 401 or 403 is good. Also request the OAuth metadata URL and expect 200 with JSON. A loopback failure is a warning, not a problem.
- Add the local checks to core's Site Health with `site_status_tests`, as one test.

## Do not

- Never show or create a password, token or key.
- No changes from this page: only links to the pages that change things.
- Never send the site URL to an outside service.

## Files you own

- `wp-control-mcp/modules/admin-setup/**` (new)
- `docs/abilities/admin-setup.md` (replace the F03 stub)
- `tests/acceptance/AD1-admin-setup-test.php` (new)
- `tests/staging/phase9/AD1.sh` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://developer.wordpress.org/reference/hooks/site_status_tests/>
- <https://developer.wordpress.org/reference/functions/wp_remote_get/>

## Acceptance criteria

- Every other module may be missing: the page still opens.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/AD1-admin-setup-test.php` from this list before the code, and commit it while it fails. Cover every line:

- Without the capability: nothing rendered.
- Live check without a nonce: no request made.
- 401 from both endpoints: good. 200 without a login: problem. Timeout: warning.
- A redirect to another host is not followed.
- Both cache plugins active: warning.
- No service user: the step says what to do.
- The page contains no Application Password, token or key.
- Module errors are shown and escaped.

## Staging check

Open the page on staging, run the live check, follow the guide with a new client.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh AD1
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh AD1   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
