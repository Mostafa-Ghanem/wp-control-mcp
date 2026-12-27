# elementor-preview

Checks whether an Elementor page or `elementor_library` template actually renders inside WordPress, without returning raw HTML or making unauthenticated preview links.

- Module: `wp-control-mcp/modules/elementor-preview/`, class `WPCMCP_Elementor_Preview`
- Capability: `edit_pages` (plus per-object `edit_post` and Elementor's `is_editable_by_current_user()`)
- Mode: `read` (non-destructive; the only allowed side effect is Elementor generating the page CSS file when missing, which is reported in `css.generated`)

## Ability

| Ability | Mode | Capability | Input | Output |
|---|---|---|---|---|
| `grenada-wp-control/elementor-preview-check` | `read` | `edit_pages` | `post_id` (int, required), `expect_ids` (string[], max 50), `expect_text` (string[], max 10), `check_live` (bool, default `false`) | `post_id`, `status`, `rendered`, `error_code`, `html_bytes`, `elements_in_tree`, `elements_in_html`, `missing`, `expected_text`, `images_without_alt`, `missing_attachments`, `empty_links`, `headings`, `css`, `php_warnings`, `edit_url`, `preview_url`, `limitations`, `live` |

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

## Tests

- Stub acceptance tests: `tests/acceptance/PV1-elementor-preview-test.php`
- Staging check: `tests/staging/phase9/PV1.sh`
