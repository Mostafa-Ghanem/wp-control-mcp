# elementor-preview

Checks whether an Elementor page or `elementor_library` template actually renders inside WordPress, without returning raw HTML or making unauthenticated preview links.

- Module: `wp-control-mcp/modules/elementor-preview/`, class `WPCMCP_Elementor_Preview`
- Capability: `edit_pages` (plus per-object `edit_post` and Elementor's `is_editable_by_current_user()`)
- Mode: `read` (non-destructive; the normal preview may generate the page CSS file when missing, which is reported in `css.generated`; opt-in preflight isolates CSS enqueue/print from the live document)

## Ability

| Ability | Mode | Capability | Input | Output |
|---|---|---|---|---|
| `grenada-wp-control/elementor-preview-check` | `read` | `edit_pages` | `post_id` (int, required), `expect_ids` (string[], max 50), `expect_text` (string[], max 10), `check_live` (bool, default `false`), `preflight` (bool, default `false`), `expected_template` (optional enum), `expected_sidebar` (optional enum) | `post_id`, `status`, `rendered`, `error_code`, `html_bytes`, `elements_in_tree`, `elements_in_html`, `missing`, `expected_text`, `images_without_alt`, `missing_attachments`, `empty_links`, `headings`, `css`, `php_warnings`, `edit_url`, `preview_url`, `limitations`, `live`, optional `preflight` |

## Behavior and safety

- **In-process render:** calls `\Elementor\Plugin::$instance->frontend->get_builder_content( $post_id, true )` directly inside WordPress. Works on drafts without HTTP requests or login cookies.
- **State isolation:** saves and restores global `$post` and Elementor's current document in `finally`, discards stray output via output buffering, and counts PHP warnings/notices/deprecations via a scoped error handler.
- **Render exceptions:** if a widget throws while rendering, the ability returns a structured result with `rendered: false`, `error_code: "wpcmcp_elementor_render_exception"`, and restores global `$post` and Elementor's current document without leaking exception messages or file paths.
- **No HTML in output:** raw HTML is never returned; all lists are capped and the response is kept under 8 KB.
- **Checks performed:**
  - `missing`: element IDs from the Elementor tree (plus `expect_ids`) that are absent from `data-id` attributes or are widgets that rendered empty.
  - `expected_text`: case-insensitive match after stripping `<script>`/`<style>`/tags and decoding HTML entities (works with Arabic and UTF-8 entities).
  - `images_without_alt`: `<img>` elements with missing or empty `alt`.
  - `missing_attachments`: attachment IDs referenced in tree settings or `wp-image-<id>` classes whose post is missing, not an `attachment`, or trashed.
  - `empty_links`: `<a>` elements with empty/`#`/`javascript:` `href` or no accessible text/label/image.
  - `headings`: document-order heading levels (`h1`–`h6`), whether they are in order (`in_order`), and any skipped-level or multiple-`h1` issues.
  - `css`: whether the post CSS exists (`exists`) and whether rendering generated it (`generated`).
- **Human links and scope:** returns `edit_url` and the standard WordPress `preview_url` (`get_preview_post_link()`, never a public preview link), plus `limitations` noting that theme header/footer, client-side scripts, and visual layout are not covered.
- **Live check (`check_live: true`):**
  - Refused on non-published posts (`wpcmcp_preview_not_published`, HTTP 400).
  - Performs one `wp_safe_remote_get()` to `get_permalink( $post_id )` with `timeout: 8`, `redirection: 0`, and `limit_response_size: 1048576` (1 MB).
  - Reports HTTP status, whether a redirect occurred (`redirected`, `redirect_location`, never followed), LiteSpeed / WP Rocket cache headers, and `expected_text` matches.

## Opt-in quick preflight

Set `preflight: true` to add a compact `preflight` object to the normal preview result. Omitting it preserves the existing preview response. The report contains an overall `status` (`pass`, `fail` or `inconclusive`), a stable `code`, the checked `elementor_hash`, per-check statuses, capped counts, asset counters, and detected layout hints. It never contains rendered HTML, fetched asset bodies, PHP messages or paths.

- The preflight substitutes the checked post's candidate tree in Elementor's in-process renderer, requires evidence that Elementor used that tree, and intercepts the CSS object so this render cannot enqueue or print CSS for the live document. While it renders, Elementor's element cache of this post is neither read nor written. It restores the post global, Elementor document stack, output buffer, scoped handlers and filters after the render.
- Checks cover render completion, PHP warnings/notices/deprecations and the 512 KiB inspection bound, expected visible widget IDs (allowing intentional spacer/divider/icon emptiness), CSS mode/existence, eligible asset references, and available layout evidence. CSS that Elementor has not built yet, or that belongs to the tree before the planned edit, passes with the code `wpcmcp_preflight_css_pending`. A render that exceeds its 3 second measured budget is inconclusive.
- Asset inspection reads at most 512 KiB of rendered HTML and probes no more than five eligible assets, with a 3 second aggregate and 0.6 second per-request timeout. Relative references resolve against the checked page. Each probe is a safe HTTP GET with a 1 KiB `Range`, no redirects, and exact page origin plus approved WordPress static paths. External and unsupported references are counted as skipped; failed responses and obvious content-type mismatches are reported without returning bodies. References beyond the budget, or probes that get no answer, make the `assets` check inconclusive but do not lower the overall status; only an observed blocked asset fails it.
- `expected_template` accepts `default`, `elementor_theme`, `elementor_header_footer` or `elementor_canvas`. `expected_sidebar` accepts `default`, `no-sidebar`, `left-sidebar`, `right-sidebar`, `both-sidebars`, `narrow-left-sidebar` or `narrow-right-sidebar`. A supplied expectation that cannot be checked is inconclusive; a mismatch fails. When `WPCMCP_Elementor_Layout::detect()` is available, the preflight of a page also compares the convention found on the site's pages or in the Elementor kit, in the page's own language, with the page. A page set to `default` counts as the kit's default template, and a sidebar is compared only for templates that show one.
- A strict edit or publish treats both `fail` and `inconclusive` as a refusal. A passing preflight still does not cover client-side scripts or prove the full theme output; use the returned authorized `preview_url` for a full-theme inspection.

## Tests

- Stub acceptance tests: `tests/acceptance/PV1-elementor-preview-test.php`
- Stub acceptance tests: `tests/acceptance/PV2-elementor-preflight-test.php`
- Staging check: `tests/staging/phase9/PV1.sh`
