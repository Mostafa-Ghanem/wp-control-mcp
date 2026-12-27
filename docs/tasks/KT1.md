# KT1: elementor-update-kit: change existing global colors and fonts

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.4 | 6 | Claude Sonnet 5.6 Medium | ED1, GR1, V03 | Required | `task/KT1` |

> **Sensitive: site-wide design.** Claude Opus reviews every line before the merge. If a rule here cannot be met, stop and ask; do not weaken it.

## Goal

Change brand colors and fonts for the whole site, with an exact way back. `Kit::save()` replaces all settings, so a partial payload would erase the rest of the kit.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- Module `elementor-kit`, ability `elementor-update-kit`, mode `write`, capability `edit_theme_options`. The service role does not have it: this needs an administrator connection. Also check `is_editable_by_current_user()` on the kit.
- Input: `colors` (`id`, `value` as `#RGB`, `#RRGGBB` or `#RRGGBBAA`, optional `title`) and `typography` (`id`, optional `title`, `font_family`, `font_weight`, `font_size`, `line_height`, `letter_spacing` with units and tablet/mobile, `text_transform`, `font_style`), at most 20 changes, plus `confirm_sitewide: true`.
- Only IDs that exist in `system_colors`, `custom_colors`, `system_typography` or `custom_typography`. No new IDs, no deletes, no reordering. An unknown ID is refused and the valid ones are listed.
- Never touched: every other kit key, among them custom CSS, site name, logo, layout and breakpoints. Never send `post_status`: with `publish`, Elementor also writes the site name, description, logo and icon to WordPress options.
- Merge: read the raw `_elementor_page_settings` of the active kit. If a system list is not stored yet, take the full list from the kit's `get_settings()`. Change only the given fields by `_id`, then save the **full** settings with `$kit->save( array( 'settings' => $full ) )`. Re-read, and if filtering changed other keys, put the exact values back through a constant key, as in `save_exact()`.
- State and checkpoint type `elementor_kit`: kit ID and the full raw settings, with a restorer. `public`: only colors and typography. Refuse when the active kit changed since the dry run, when it has a newer autosave, or when it is locked.
- Verify that all other keys are identical and that the CSS of the kit was regenerated. Elementor clears the CSS of the whole site after a kit save; say so in the answer, with `cache_purge_suggested: "all"`.
- The dry run returns old and new values, and how many published Elementor documents refer to the changed IDs (search up to 500, then `more: true`).
- Register the guardrail target: area `kit`.

## Do not

- No new capability and no change to roles.
- No V4 variables or global classes.
- No font upload, and no check of the font name against an outside service. Allow letters, digits, spaces and hyphens, at most 80 characters.

## Files you own

- `wp-control-mcp/modules/elementor-kit/**` (new)
- `docs/abilities/elementor-kit.md` (replace the F03 stub)
- `tests/acceptance/KT1-elementor-kit-test.php` (new)
- `tests/staging/phase9/KT1.sh` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://github.com/elementor/elementor/blob/4.4.4/core/kits/documents/kit.php>
- <https://github.com/elementor/elementor/blob/4.4.4/core/kits/documents/tabs/global-colors.php>
- <https://github.com/elementor/elementor/blob/4.4.4/core/kits/documents/tabs/global-typography.php>
- <https://github.com/elementor/elementor/blob/4.4.4/core/kits/documents/tabs/settings-site-identity.php>

## Acceptance criteria

- After a change and a restore, the raw kit settings are identical to the start (same SHA-256).
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/KT1-elementor-kit-test.php` from this list before the code, and commit it while it fails. Cover every line:

- One color changed: every other key identical, also `custom_css` with `<` and quotes for a user without `unfiltered_html`.
- System colors not stored yet: the other three defaults are still there afterwards.
- Unknown ID: refused, valid IDs listed.
- `red`, `rgb(...)`, `#12`, `url(...)`: refused. Font name with `;` or quotes: refused.
- Two changes for the same ID: refused.
- Save fails, verify fails: exact old settings.
- Site name, logo and icon options: never written.
- The service role: `ability_invalid_permissions`.
- Another kit became active: conflict.
- Without `confirm_sitewide`: refused.
- A guardrail on `kit`: refused.
- Restore by checkpoint ID: works, and the answer has no other kit settings.

## Staging check

Change one custom color on staging, look at two pages, restore, compare the hash of `_elementor_page_settings`.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh KT1
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh KT1   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
