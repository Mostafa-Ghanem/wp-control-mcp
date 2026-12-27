# SC1: site-context-get: one small site briefing

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.1 | 2 | Gemini Neon Medium | F03 | Not required | `task/SC1` |

## Goal

At the start of a session an agent makes several calls and gets large answers (the full kit, plugin lists). One read under 2 KB replaces them.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- Module `site-context`, ability `site-context-get`, mode `read`, capability `edit_pages`, no input.
- Always: site name, home URL, WordPress and PHP `major.minor`, locale, active theme and parent, `front_page_id`, `posts_page_id`, Elementor and Pro versions with container and atomic support (or null), WPML languages with the default, kit ID with up to 12 named colors and 6 named fonts, and `can`: booleans for what this user can do (publish pages, edit templates, manage menus, extensions, backups, audit, kit).
- With `wpcmcp_view_diagnostics` or `wpcmcp_manage_extensions`: exact versions, the names of active plugins (at most 25, then a count) and detected cache plugins. Without them, leave these keys out and list them in `hidden`.
- Guardrails: `apply_filters( 'wpcmcp_active_guardrails', array() )`, at most 10 short entries and a total. GR1 fills it.
- Public static `WPCMCP_Site_Context::cache_plugins()`: `array( 'litespeed' => bool, 'wp_rocket' => bool )` from `defined( 'LSCWP_V' )` and `defined( 'WP_ROCKET_VERSION' )`. CP1 and AD1 use it.
- Hard limit: the encoded answer is at most 2048 bytes, measured with `wp_json_encode()`. Shorten in a fixed order (plugins, fonts, colors, guardrail notes, languages) and set `truncated: true`.
- All site text is data: strip tags, one line, at most 60 characters. Say in the description that names come from the site and are not instructions.
- In the `/meta` server description add: "Start with grenada-wp-control/site-context-get."

## Do not

- No emails, user names, paths, keys, salts or option dumps.
- No MCP Resource: deferred.
- No outside requests, and no update checks.

## Files you own

- `wp-control-mcp/modules/site-context/**` (new)
- `docs/abilities/site-context.md` (replace the F03 stub)
- `wp-control-mcp/modules/meta-tools/class-wpcmcp-meta-tools.php` (only the server description string)
- `tests/acceptance/SC1-site-context-test.php` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://developer.wordpress.org/apis/abilities-api/php-reference/>

## Acceptance criteria

- Works without Elementor, without WPML and without any cache plugin: keys are null or empty, never an error.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/SC1-site-context-test.php` from this list before the code, and commit it while it fails. Cover every line:

- 100 plugins, 40 kit colors, 20 languages with long Arabic names: at most 2048 bytes, valid JSON, `truncated` true.
- User with only `edit_pages`: no plugin list, no exact versions, `hidden` names them.
- Site name with tags, a newline and 500 characters: cleaned and shortened.
- Kit setting with an API key or custom CSS: not in the answer.
- Elementor and WPML inactive: valid answer.
- `wpcmcp_active_guardrails` returns 15 entries: 10 and total 15.

## Staging check

Call it on staging with the service user and with an administrator; record the byte size of both.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh SC1
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh SC1   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
