# elementor-kit

One ability: `elementor-update-kit`. It changes global colors and fonts that already exist in the active Elementor kit.

- Mode `write`, capability `edit_theme_options`, plus Elementor's own `is_editable_by_current_user()` on the kit. The service role does not have it, so use an administrator connection.
- `confirm_sitewide: true` is required, for a dry run too. A write also needs `confirm: true` and `expected_state_hash` from a dry run.

## Input

- `colors`: `id`, `value` (`#RGB`, `#RRGGBB` or `#RRGGBBAA`), optional `title`.
- `typography`: `id` and at least one of `title`, `font_family`, `font_weight`, `text_transform`, `font_style`, `font_size`, `line_height`, `letter_spacing` (each size also with `_tablet` and `_mobile`, as `{ "size": 1.5, "unit": "em" }`).
- 1 to 20 changes in total, each ID once per list.

| Size | Units | Range |
|---|---|---|
| `font_size` | px, em, rem, vw | 0 to 1000 |
| `line_height` | px, em, rem | 0 to 1000 |
| `letter_spacing` | px, em, rem | -100 to 100 |

Font names: letters, digits, spaces and hyphens, at most 80 characters. No font is uploaded or checked. Titles are plain text, at most 100 characters.

Only IDs in `system_colors`, `custom_colors`, `system_typography` and `custom_typography` are accepted. An unknown ID is refused and the valid ones are listed (`valid_ids`). Nothing can be added, removed or reordered.

## What is written

The full raw `_elementor_page_settings` of the kit, with only the given fields changed, through `Kit::save()`. `post_status` and the other post fields are never sent, so the site name, description, logo and icon options are not written. A system list that is not stored yet is taken whole from the kit, so its other defaults stay. A font item with another type than `custom` is set to `custom` (shown as field `type`), because Elementor ignores its fields otherwise.

Elementor filters all settings on save for a user without `unfiltered_html`. When the stored value then differs, the exact settings are written again, and the CSS is rebuilt.

## Answer

`changes` (old and new), `references` (published Elementor documents that use a changed ID; up to 500 documents are searched, then `more: true`, and the count is then only of those searched), `before` and `after` with colors and typography only, `checkpoint`, `css_regenerated`, `cache_purge_suggested: "all"`. Elementor clears the CSS of the whole site after a kit save, so purge all page caches.

## Undo

`checkpoint-restore` with the checkpoint ID puts back the raw settings exactly, including removing a list or the whole meta that did not exist before. Its answer has `css_regenerated: true` and `cache_purge_suggested: "all"`: purge all caches after it too.

## Refused when

The active kit is not the one of the dry run, the kit is locked by an editor, it has a newer autosave, or a guardrail covers area `kit` (also for the restore).

## Limits

- No V4 variables or global classes.
- Only checked with stubs until `tests/staging/phase9/KT1.sh` has run on a real site.
- Custom CSS units (`custom`) and the line height units `lh` and `rlh` that Elementor 4.4.4 offers are not accepted.
