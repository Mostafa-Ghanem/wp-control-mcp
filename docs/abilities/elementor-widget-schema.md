# elementor-widget-schema

Compact read-only discovery tool for Elementor widgets, containers, and control schemas. Task: [docs/tasks/EL1.md](../tasks/EL1.md).

- Module: `wp-control-mcp/modules/elementor-widget-schema/`, class `WPCMCP_Elementor_Widget_Schema`
- Capability: `edit_pages`
- Mode: `read` (idempotent)

## Abilities

| Ability | Input | Output |
|---|---|---|
| `grenada-wp-control/elementor-widget-schema` | optional `names` (1-10 strings), `include_advanced` (bool, default `false`), `search` (string) | Compact widget list (`mode: "list"`) or filtered control schemas and valid examples (`mode: "detail"`), capped at 16 KB per widget and 48 KB per answer |

## Behavior

- **List mode (no `names`):** returns `container` (from `\Elementor\Plugin::$instance->elements_manager`) and all registered widgets from `\Elementor\Plugin::$instance->widgets_manager->get_widget_types()`, each with `name`, `title`, `category`, and `writable` (from `WPCMCP_Elementor_Policy::widget_allowed()`, see Write policy). Atomic `e-*` widgets are marked `writable: false` with `use: "elementor/get-widget-schemas"`. Optional `search` filters by `name`, `title`, or `category`.
- **Detail mode (`names` provided, 1 to 10):** returns each found widget's content controls (`key`, `type`, `label`, `responsive`, optional `options`, `default`, and 1-level repeater `fields`) plus a small `example` validated against `WPCMCP_Elementor_Policy::check_settings()`.
  - Style and advanced controls are included only when `include_advanced` is `true`.
  - Structural controls (`section`, `tabs`, `tab`, `heading`, `raw_html`, `deprecated_notice`, `alert`, `divider`, `notice`, `popover_toggle`, `button`), deprecated controls, responsive device-suffix duplicates, blocked keys (`custom_css`, `__dynamic__`, `__globals__`, `custom_attributes`, secret/code keys), and any key refused by `WPCMCP_Elementor_Policy::check_settings()` are omitted.
  - No HTML markup, icon SVGs, or default placeholder image URLs are returned.
  - Unknown widget names are reported in `not_found` while known widgets are still answered.
  - If a widget's `get_controls()` throws, an error is reported on that widget entry only (without leaking exception details), and other widgets are still answered.
- **Size limits:** 16 KB (`16384` bytes) per widget and 48 KB (`49152` bytes) per response. When controls or widgets are omitted to fit the budget, `truncated` is set to `true` and missing keys are listed in `omitted_keys`.
- **Errors:** returns `wpcmcp_elementor_unavailable` (HTTP 503) when Elementor's `widgets_manager` is not available, and refuses requests with more than 10 names (HTTP 400).
- Does not call any `elementor/*` abilities.

## Write policy

`WPCMCP_Elementor_Policy` is the one source for `writable`, for the control hints of reviewed types and for both write paths (`elementor-edit` and `elementor-update-widget`).

- `nav-menu` is writable while it is installed, and the `wpcmcp_elementor_allowed_widgets` filter can remove it. Only reviewed keys that are also controls of the installed widget are listed and written: `menu` (the slug of an existing menu), `layout`, `align_items`, `pointer` and the `animation_*` keys, `dropdown`, `full_width`, `text_align`, `toggle`, `toggle_align`, menu, dropdown and toggle colors, typography (`menu_typography_*`, `dropdown_typography_*`), menu and dropdown spacing sliders, `_margin`, `_padding` and `_css_classes`.
- Option values are limited to those that the installed version of the widget offers.
- The bridged native Elementor writes ([external-bridge](external-bridge.md)) refuse `nav-menu`, because they do not enforce this list.
- Another widget with its own data source needs its own reviewed list before it is writable.
- `html`, `shortcode`, `form`, `template`, `global` and code widgets stay not writable.

## New keys in elementor-update-widget

A key that the widget has stored keeps the previous patch contract (except the listed `nav-menu` keys, which are always validated). A key that is not stored yet is accepted when the widget type is writable and the installed control has a validator: `text`, `textarea`, `wysiwyg`, `select`, `choose`, `visual_choice`, `switcher`, `popover_toggle`, `number`, `slider`, `dimensions`, `color`, `font`, `url` and `media`. Code, raw HTML, repeater, gallery and icon controls cannot be added.

| Error | Meaning |
|---|---|
| `wpcmcp_elementor_setting_not_present` | the new key names no control that may be added |
| `wpcmcp_elementor_setting_invalid` | the value is not allowed for the control |
| `wpcmcp_elementor_setting_unsafe`, `wpcmcp_elementor_setting_blocked` | scripts, frames, embeds, event handlers, executable links, custom attributes |

Stored values that the patch does not name, including script or iframe HTML, are saved byte for byte and come back exactly on rollback.

## Tests

- Stub acceptance test: `tests/acceptance/EL1-elementor-widget-schema-test.php`
- Staging check: `tests/staging/phase9/EL1.sh` (not yet run on a real site)
