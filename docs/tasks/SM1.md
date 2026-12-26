# SM1: Semrush reports

| Phase | Wave | Model | Needs first | Branch |
|---|---|---|---|---|
| 12 | 5 | Claude Haiku (max) | F01 | `task/SM1` |

> **Sensitive: security (secrets).** Claude Opus reviews every line before the merge. If a rule here cannot be met, stop and ask; do not weaken it.

## Goal

Domain overview, organic keywords and backlink summary from Semrush.

Read `docs/project-map.md` first. It has the module format, the guarded write, the test helpers and the working rules.

## Do

- Module `semrush`, abilities `semrush-domain-overview`, `semrush-organic-keywords`, `semrush-units`. Capability `wpcmcp_view_insights`. API v3; the key comes from the constant `WPCMCP_SEMRUSH_KEY`.
- Every call costs API units: `dry_run` shows the estimate, `limit` defaults to 10 and is at most 100, answers are cached for 24 hours, and a daily unit limit (constant `WPCMCP_SEMRUSH_DAILY_UNITS`, default 1,000) stops further calls.
- Parse the CSV answer; an answer starting with `ERROR` is an error even with HTTP 200.

## Do not

- No key through a tool.
- No position tracking projects.

## Files you own

- `wp-control-mcp/modules/semrush/**` (new)
- `tests/manifest/semrush.txt`
- `docs/abilities/semrush.md` (new)
- `tests/acceptance/SM1-semrush-test.php` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://developer.semrush.com/api/v3/get-started/quick-start/>
- <https://developer.semrush.com/api/v3/seo/overview-reports/>
- <https://developer.semrush.com/api/v3/seo/domain-reports/>
- <https://developer.semrush.com/api/v3/get-started/api-units-balance/>

## Acceptance criteria

- The key is in the URL, so it must be removed from every error and log.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/SM1-semrush-test.php` from this list before the code, and commit it while it fails. Cover every line:

- `ERROR 50 :: NOTHING FOUND`: empty result.
- `ERROR 132`-style balance error: clear message.
- HTTP failure: the message has no key.
- Second identical call: from cache, no units.
- Daily limit reached: refused.
- Domain with a path or a space: refused.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh SM1
bash tests/verify.sh
git diff --stat phase8/integration...HEAD
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
