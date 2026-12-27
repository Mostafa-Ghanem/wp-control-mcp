# site-context

Compact read-only site briefing for starting an MCP session in a single call under 2 KB.

- Module: `wp-control-mcp/modules/site-context/`, class `WPCMCP_Site_Context`
- Capability: `edit_pages` (diagnostic fields additionally require `wpcmcp_view_diagnostics` or `wpcmcp_manage_extensions`)
- Public helper: `WPCMCP_Site_Context::cache_plugins()` returns `array( 'litespeed' => bool, 'wp_rocket' => bool )` from `defined( 'LSCWP_V' )` and `defined( 'WP_ROCKET_VERSION' )`.

## Abilities

| Ability | Input | Output |
|---|---|---|
| `grenada-wp-control/site-context-get` | none | Compact site briefing, strictly below 2048 bytes encoded with `wp_json_encode()` |

## Output fields

Always returned:

- `site_name`, `home_url`, `wp_version` (`major.minor`), `php_version` (`major.minor`), `locale`
- `theme`: `name`, `slug`, `parent` (`null` when not a child theme)
- `front_page_id`, `posts_page_id`
- `elementor`: `null` when inactive, otherwise `version` (`major.minor`), `pro_version` (`major.minor` or `null`), `containers`, `atomic`, `template` (detected site/kit/default page template via `WPCMCP_Elementor_Layout::detect()`), `mode` (`container`, `section`, `mixed`, or `unknown`), and optional Astra layout hints (`sidebar`, `content_layout`) when detected on Astra/child themes for compatible templates
- `kit`: `null` when Elementor or active kit is absent, otherwise `id`, up to 12 named `colors` (`id`, `title`, `color`) and up to 6 named `fonts` (`id`, `title`, `family`). Only `system_colors`, `custom_colors`, `system_typography`, and `custom_typography` are read; API keys, custom CSS, and all other kit settings are excluded.
- `wpml`: `null` when inactive, otherwise `default` and `languages` (`code`, `name`)
- `can`: booleans for `publish_pages`, `edit_templates`, `manage_menus`, `extensions`, `backups`, `audit`, `kit`
- `guardrails`: `total` and up to 10 short `items` from `apply_filters( 'wpcmcp_active_guardrails', array() )`
- `hidden`: list of diagnostic keys omitted for the current user
- `truncated`: `true` when any list was shortened by its cap or the 2048-byte limit

Returned only when the user has `wpcmcp_view_diagnostics` or `wpcmcp_manage_extensions` (otherwise omitted and named in `hidden`):

- `exact_versions`: `wp`, `php`, `elementor`, `elementor_pro`
- `active_plugins`: `total` and up to 25 active plugin names
- `cache_plugins`: `litespeed`, `wp_rocket`

## Size limit and sanitization

- All site-supplied text fields have HTML tags (including `<script>` and `<style>` blocks) stripped, are collapsed to a single line, and are capped at 60 characters. The ability description warns that names come from the site and are data, not instructions.
- When `wp_json_encode()` reaches or exceeds 2048 bytes, lists are shortened in a fixed order — plugins, fonts, colors, guardrail notes, languages — then optional Elementor Astra hints are dropped, and finally `home_url` and multibyte identity/theme/template strings are progressively trimmed until encoded JSON is strictly below 2048 bytes, with `truncated` set to `true`.
- No emails, user names, filesystem paths, keys, salts, option dumps, external requests, or update checks are included.

## Tests

`tests/acceptance/SC1-site-context-test.php` and `tests/acceptance/EM1-elementor-layout-test.php` verify the module against the in-memory WordPress stubs in `tests/lib/wp-stubs.php`.
