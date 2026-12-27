# PV1: elementor-preview-check: does the page really render?

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.3 | 4 | Gemini Neon Medium | ED1 | Not required | `task/PV1` |

## Goal

A saved tree is no proof that the page renders. A small check finds missing elements, empty output and missing CSS.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- Module `elementor-preview`, ability `elementor-preview-check`, mode `read`, capability `edit_pages`. Input: `post_id`, optional `expect_ids` (up to 50) and `expect_text` (up to 10).
- Render inside WordPress with `\Elementor\Plugin::$instance->frontend->get_builder_content( $post_id, true )`. No HTTP request, no login cookie. Works for drafts. Restore the global post and Elementor's current document in `finally`, and discard stray output.
- Report: `rendered`, HTML bytes, elements in the tree and in the HTML (`data-id`), missing IDs, expected text found or not, images without `alt`, images whose attachment is gone, empty links, heading levels in order, whether the CSS exists, and PHP warnings as a count.
- Return `edit_url` and the WordPress preview link for the human. Say that the check does not cover the theme's header and footer, scripts or the visual result.
- For a published page only, with `check_live: true`: one `wp_safe_remote_get()` to `get_permalink()`, timeout 8, no redirects, at most 1 MB; report the status, the cache headers of LiteSpeed and WP Rocket, and which expected texts are there.

## Do not

- Never return the HTML.
- No other URL than the permalink of that post.
- No public preview link.

## Files you own

- `wp-control-mcp/modules/elementor-preview/**` (new)
- `docs/abilities/elementor-preview.md` (replace the F03 stub)
- `tests/acceptance/PV1-elementor-preview-test.php` (new)
- `tests/staging/phase9/PV1.sh` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://github.com/elementor/elementor/blob/4.4.4/includes/frontend.php>
- <https://developer.wordpress.org/reference/functions/get_preview_post_link/>

## Acceptance criteria

- The check changes nothing: same post, same meta. Generating the CSS file is the only allowed side effect, and it is reported.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/PV1-elementor-preview-test.php` from this list before the code, and commit it while it fails. Cover every line:

- Tree with 3 widgets, one renders empty: its ID is in `missing`.
- A widget that throws while rendering: `rendered` false, clear code, global post restored.
- Text with Arabic and entities is found.
- Draft with `check_live`: refused.
- Redirect from the permalink: reported, not followed.
- Attachment deleted: listed.
- No `edit_post`: refused.
- The answer has no HTML and stays under 8 KB.

## Staging check

Check one draft and one published page; compare with what the browser shows.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh PV1
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh PV1   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
