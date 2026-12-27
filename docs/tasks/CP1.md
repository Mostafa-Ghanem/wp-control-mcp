# CP1: Cache purge for LiteSpeed Cache and WP Rocket

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.2 | 3 | Gemini Neon Medium | SC1 | Not required | `task/CP1` |

## Goal

After an edit, visitors can still get the old page from the page cache. A purge has no state to restore, so it is audited maintenance, not a guarded write.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- Module `cache-purge`, ability `cache-purge`, mode `write`, capability `edit_pages`. Input: `post_ids` and/or `urls` (together 1 to 20), `confirm`, `dry_run`. Each post needs `edit_post`. A URL must resolve with `url_to_postid()` to a post the user can edit, or be the home URL; anything else is refused.
- Ability `cache-purge-all`, mode `write`, capability `manage_options`, `confirm`, at most once in 5 minutes per site (transient `wpcmcp_purge_all_lock`). The service role cannot call it.
- URLs: only this site's hosts, plus the hosts of active WPML languages. Compare the host exactly after `wp_parse_url()`. No user info, port, wildcard or fragment. For a post, add the URL of each WPML translation the user can edit.
- LiteSpeed: `do_action( 'litespeed_purge_post', $id )`, `do_action( 'litespeed_purge_url', $url )`, `do_action( 'litespeed_purge_all' )`. WP Rocket, each behind `function_exists()`: `rocket_clean_post( $id )`, `rocket_clean_files( $urls )`, `rocket_clean_domain()`.
- `litespeed_purge_all` also clears generated CSS/JS, the object cache and OPcache. Say so in the description of `cache-purge-all`.
- Answer per provider: `requested`, `not_active` or `failed`, plus the URLs. LiteSpeed sends the purge in response headers, so never say `purged`. When both plugins are active, return `warnings: ["two_page_caches"]`.
- Audit with operation `maintenance`. Return `checkpoint_id: 0` or leave it out. Refuse without `confirm: true`. The dry run lists the URLs and providers.
- Register targets on `wpcmcp_guardrail_targets`: no posts, types or areas. A purge changes no content, so rules on content do not block it.

## Do not

- No HTTP requests to the site, and no deleting of cache files ourselves.
- No Cloudflare or other CDN.
- No automatic purge inside other abilities.

## Files you own

- `wp-control-mcp/modules/cache-purge/**` (new)
- `docs/abilities/cache-purge.md` (replace the F03 stub)
- `tests/acceptance/CP1-cache-purge-test.php` (new)
- `tests/staging/phase9/CP1.sh` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://docs.litespeedtech.com/lscache/lscwp/api/>
- <https://github.com/wp-media/wp-rocket/blob/develop/inc/common/purge.php>
- <https://github.com/wp-media/wp-rocket/blob/develop/inc/functions/files.php>

## Acceptance criteria

- Works with one, both or no cache plugin. With none, it returns `not_active` and no error.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/CP1-cache-purge-test.php` from this list before the code, and commit it while it fails. Cover every line:

- Both plugins: both are called with the right IDs and URLs, and the warning is there.
- None active: no fatal error.
- Foreign host, `//evil.test`, `https://site.test@evil.test`, another port: refused, nothing called.
- 21 targets: refused.
- One post of three is not editable: refused before any purge.
- WPML translation on its own domain: included.
- `rocket_clean_post` throws: `failed`, the other provider still runs, audited.
- `cache-purge-all` twice: the second is refused with `retry_after`.
- Without `confirm`: nothing called. The service role cannot call `cache-purge-all`.

## Staging check

Edit a published staging test page, request it without a login, purge, request it again: the new text must appear. Record the cache headers.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh CP1
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh CP1   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
