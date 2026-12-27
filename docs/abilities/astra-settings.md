# astra-settings

Provides `astra-settings-get` and `astra-settings-update` for a finite set of Astra theme controls stored in the `astra-settings` option. Both callbacks require `manage_options`, `edit_theme_options`, an active Astra template (including child themes), and a supported Astra 4.x release from 4.14.5 up to but not including 5.0.0. The implementation requires Astra's `Astra_Theme_Options::refresh()` API and uses `astra_clear_all_assets_cache()` for CSS cache invalidation when that function is available. The reviewed control definitions are based on [Astra 4.14.5 theme options](https://themes.svn.wordpress.org/astra/4.14.5/inc/core/class-astra-theme-options.php).

The supported controls are `body-font-family`, `headings-font-family`, `body-font-weight`, `headings-font-weight`, `font-size-body`, `font-size-h1` through `font-size-h6`, `body-font-extras.line-height`, `headings-font-extras.line-height`, `ast-site-content-layout`, `site-content-width`, `site-sidebar-layout`, `single-page-sidebar-layout`, `single-post-sidebar-layout`, and `archive-post-sidebar-layout`. Responsive font sizes accept only `desktop`, `tablet`, and `mobile` values and their `-unit` companions. Sizes are 1 to 200 in px, 0.1 to 20 in em and rem, and 0.1 to 25 in vw, checked against the unit that the device has after the write. `site-sidebar-layout` does not take `default`, which only the page, post and archive layouts have. Line heights are ratios, and are refused while Astra has a px or rem unit for them. Font weights, container layouts, sidebar layouts, units, text lengths, numeric ranges, and line heights use closed validators. These rules apply to writes: other values that Astra already stores are read and restored as they are. A setting that Astra does not store reads as `null` (it uses the theme default). Arbitrary Customizer keys, CSS, JavaScript, and HTML are rejected. Legacy `body-line-height` and `headings-line-height` values can appear as read fallbacks; writes use the mapped nested `*-font-extras.line-height` controls.

Call the update ability with `dry_run: true`, then apply with `confirm: true` and the returned `state_hash`. The hash includes a fingerprint of the full option so concurrent edits to unrelated siblings make the confirmation stale. Astra merges its defaults per top-level key only, so the first write into a font group starts from Astra's defaults for that group, and undo removes the group again. Writes merge into a fresh option read, verify the full result, refresh Astra's in-process options, and invalidate generated assets where supported. Checkpoints retain exact presence and values only for managed paths; rollback merges those paths into the fresh option and preserves all unrelated top-level and nested siblings. Both apply and restore refresh Astra and invalidate generated CSS.

The checkpoint resource is `astra_settings:site`. Guardrails treat Astra settings as site-wide and include public post types and current front/posts page IDs. Restore rechecks both capabilities, active theme and supported version, option shape, and snapshot values. Public checkpoint responses include managed field names and a state hash, not private option values. The local acceptance test exercises option merging, absence restoration, cache invalidation, capability checks, and theme checks; a rendered-CSS check on a disposable Astra or Astra-child installation remains an integration check.

## Read

```json
{}
```

## Update

```json
{
  "settings": {
    "body-font-family": "Arial",
    "font-size-body": {
      "desktop": 16,
      "desktop-unit": "px",
      "tablet": 18,
      "tablet-unit": "rem"
    },
    "ast-site-content-layout": "normal-width-container"
  },
  "dry_run": true
}
```
