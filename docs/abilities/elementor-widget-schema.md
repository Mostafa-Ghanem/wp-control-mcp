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

- **List mode (no `names`):** returns `container` (from `\Elementor\Plugin::$instance->elements_manager`) and all registered widgets from `\Elementor\Plugin::$instance->widgets_manager->get_widget_types()`, each with `name`, `title`, `category`, and `writable` (from `WPCMCP_Elementor_Policy::widget_allowed()`). Atomic `e-*` widgets are marked `writable: false` with `use: "elementor/get-widget-schemas"`. Optional `search` filters by `name`, `title`, or `category`.
- **Detail mode (`names` provided, 1 to 10):** returns each found widget's content controls (`key`, `type`, `label`, `responsive`, optional `options`, `default`, and 1-level repeater `fields`) plus a small `example` validated against `WPCMCP_Elementor_Policy::check_settings()`.
  - Style and advanced controls are included only when `include_advanced` is `true`.
  - Structural controls (`section`, `tabs`, `tab`, `heading`, `raw_html`, `deprecated_notice`, `alert`, `divider`, `notice`, `popover_toggle`, `button`), deprecated controls, responsive device-suffix duplicates, blocked keys (`custom_css`, `__dynamic__`, `__globals__`, `custom_attributes`, secret/code keys), and any key refused by `WPCMCP_Elementor_Policy::check_settings()` are omitted.
  - No HTML markup, icon SVGs, or default placeholder image URLs are returned.
  - Unknown widget names are reported in `not_found` while known widgets are still answered.
  - If a widget's `get_controls()` throws, an error is reported on that widget entry only (without leaking exception details), and other widgets are still answered.
- **Size limits:** 16 KB (`16384` bytes) per widget and 48 KB (`49152` bytes) per response. When controls or widgets are omitted to fit the budget, `truncated` is set to `true` and missing keys are listed in `omitted_keys`.
- **Errors:** returns `wpcmcp_elementor_unavailable` (HTTP 503) when Elementor's `widgets_manager` is not available, and refuses requests with more than 10 names (HTTP 400).
- Does not call any `elementor/*` abilities.

## Tests

- Stub acceptance test: `tests/acceptance/EL1-elementor-widget-schema-test.php`
- Staging check: `tests/staging/phase9/EL1.sh` (not yet run on a real site)
