# wpml-strings

Guarded read and write access to WPML String Translation entries. Module `wp-control-mcp/modules/wpml-strings/`, classes `WPCMCP_WPML_Strings` and `WPCMCP_WPML_Strings_Adapter`. Requires WPML (`ICL_SITEPRESS_VERSION`), WPML String Translation (`WPML_ST_VERSION` >= 3.0.0 and < 5.0.0), `manage_options`, and `wpml_manage_string_translation`.

## Abilities

| Ability | MCP tool name | Capabilities | Input |
|---|---|---|---|
| `wpml-strings-search` | `grenada-wp-control-wpml-strings-search` | `manage_options`, `wpml_manage_string_translation` | Optional `domain`, `context`, `name`, `source_language`, `text`, `target_language`, `per_page` (1–50, default 20), `cursor` |
| `wpml-string-translate` | `grenada-wp-control-wpml-string-translate` | `manage_options`, `wpml_manage_string_translation` | `string_id`, `language`, `value`, optional `status`, plus guarded-write fields (`dry_run`, `confirm`, `expected_state_hash`) |

### wpml-strings-search

Runs prepared read-only queries against `icl_strings` (and optionally `icl_string_translations` when `target_language` is set) using `$wpdb->esc_like()` for literal substring matching, stable `id ASC` ordering, bounded scans (`per_page` default 20, max 50), and continuation cursors (`id:<last_id>`).

### wpml-string-translate

Translates one registered `string_id` into one active target `language` (rejecting the source language and HTML/markup tags). Preserves bounded UTF-8 plain text including punctuation, whitespace, and placeholders. Identical writes succeed as no-ops. Writes fail closed before mutation if the native write API (`icl_add_string_translation`) or, for newly added translations, native single-translation deletion is unavailable.

## Checkpoints, rollback, and guardrails

- Checkpoint resource type: `wpml_string_translation`, resource ID: `<string_id>:<language>`.
- Captures translation existence, value, status, and a `source_fingerprint`.
- Public checkpoint views redact raw translation values and expose `value_hash` and `value_length`.
- A manual restore returns the stored value exactly, also when it holds markup or is longer than this tool writes. A translation row without a value (waiting for a translator) is refused before writing, because it could not be restored.
- Manual restores via `checkpoint-restore` recheck permissions, WPML/ST availability, active language, and `source_fingerprint`.
- Guardrails treat string translations as site-wide (`site => true`) and fail closed on malformed or ambiguous resource IDs.

## Staging verification note

The acceptance suite (`tests/acceptance/V130-T3-wpml-strings-test.php`) runs against in-memory WordPress and WPML String Translation stubs. Before enabling writes on production, verify native authorization and single-translation add/update/delete behavior against the licensed WPML String Translation add-on on staging.
