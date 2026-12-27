# Elementor authoring playbook

The shortest safe sequence to build and publish a new Elementor page through `/wp-json/wp-control-mcp/meta` (using `tools-execute`). Every write uses `dry_run: true` first to obtain `expected_state_hash`, then applies with `confirm: true`.

## Order of calls

1. **`site-context-get`** — Read once at the start of the session to check Elementor/Pro versions, container mode, active kit colors/fonts, active guardrails, permissions, and cache plugins. Measured stub size: **590 bytes** (default) to **881 bytes** (100 plugins), hard-capped at **2048 bytes**.
2. **`elementor-widget-schema`** — Inspect the allowed widget types and their setting keys/defaults before composing operations.
3. **`elementor-page-create`** — Create an empty Elementor draft (`dry_run: true`, then `confirm: true` + `expected_state_hash`). Never overwrites an existing page.
4. **`media-upload`** *(when images are needed)* — Upload JPEG, PNG, WebP, or still GIF images (inline `data_base64` up to 256 KB, or one-time ticket POST to `/wp-json/wp-control-mcp/v1/media-upload` up to 10 MB). Returns `attachment.id` and `attachment.url` after re-encoding and EXIF stripping.
5. **`elementor-edit`** — Apply the page layout in one batch of 1 to 50 operations (`add`, `update`, `move`, `duplicate`, `delete`) using `ref`/`@ref` for new elements (`dry_run: true`, then `confirm: true` + `expected_state_hash`). One hash, one checkpoint, one save. Measured stub size: a 50-operation batch response stays under **8192 bytes (8 KB)**.
6. **`elementor-preview-check`** — Render the draft inside WordPress (`Frontend::get_builder_content()`) and verify every element renders without PHP errors before publishing.
7. **Publish (`wordpress-publish-page` or `content-set-status`)** — Publish only after preview checks pass (`dry_run: true`, then `confirm: true` + `expected_state_hash`).
8. **`cache-purge`** *(when LiteSpeed Cache or WP Rocket is active)* — Purge the published `post_ids` (or `cache-purge-all` after editing a shared template or kit).

## Editing a live page and rolling back

- **Live edits:** `elementor-edit` on a `publish`, `private`, or `future` document requires `confirm_live: true`, publish capability, at most 20 operations, and `confirm_large_delete: true` if deleting more than half of existing elements. It renders after saving and rolls back automatically if rendering fails; if `cache_purge_suggested` is returned, call `cache-purge` (including after a rollback).
- **Undo:** Call `checkpoint-restore` with the returned `checkpoint_id` to put back the exact prior tree and regenerate CSS.
- **Global colors/fonts:** Use `elementor-update-kit` with an administrator connection (`edit_theme_options`) and `confirm_sitewide: true`, followed by `cache-purge-all`.
