# EL1: elementor-widget-schema: one discovery tool

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.3 | 4 | Gemini Neon Medium | ED1 | Not required | `task/EL1` |

## Goal

An agent must know which widgets it may add and which settings they take, without raw control stacks of 100 KB and more.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- Module `elementor-widget-schema`, ability of the same name, mode `read`, capability `edit_pages`. Input: optional `names` (1 to 10), `include_advanced` (default false), `search`.
- Without `names`: a compact list of `name`, `title`, `category`, `writable` (from `WPCMCP_Elementor_Policy`), and the container.
- With `names`: per widget its content controls as `key`, `type`, `label`, `options`, `default`, `responsive`, repeater fields one level deep, and a small valid `example`. Style controls only with `include_advanced`. Leave out sections, tabs, headings, notices, deprecated and blocked keys, and keys that the policy refuses.
- Read from `\Elementor\Plugin::$instance->widgets_manager` and `get_controls()`. Atomic `e-*` widgets: list them as `writable: false` with `use: "elementor/get-widget-schemas"`.
- Limits: 16 KB per widget, 48 KB per answer. When something was left out, set `truncated` and name the missing keys.

## Do not

- Do not call `elementor/*` abilities.
- No markup, icon SVGs or default images in the answer.

## Files you own

- `wp-control-mcp/modules/elementor-widget-schema/**` (new)
- `docs/abilities/elementor-widget-schema.md` (replace the F03 stub)
- `tests/acceptance/EL1-elementor-widget-schema-test.php` (new)
- `tests/staging/phase9/EL1.sh` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://github.com/elementor/elementor/blob/4.4.4/includes/managers/widgets.php>
- <https://github.com/elementor/elementor/blob/4.4.4/includes/base/controls-stack.php>

## Acceptance criteria

- Every `example` passes `WPCMCP_Elementor_Policy::check_settings()` in the test.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/EL1-elementor-widget-schema-test.php` from this list before the code, and commit it while it fails. Cover every line:

- List: known widgets and the right `writable`.
- Unknown name: in `not_found`, others still answered.
- 11 names: refused.
- A widget with 400 controls: under the limit, `truncated` true.
- A widget whose `get_controls()` throws: reported for that widget only.
- Blocked keys (`custom_css`, `__dynamic__`) are never listed.
- Elementor inactive: `wpcmcp_elementor_unavailable`.

## Staging check

Record the size of the list and of `heading`, `image-box` and `icon-list` on staging.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh EL1
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh EL1   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
