# Elementor authoring playbook

The shortest safe sequence to build and publish a new Elementor page through `/wp-json/wp-control-mcp/meta` (using `tools-execute`). Steps 3 to 5 are guarded writes: call with `dry_run: true`, then send its `state_hash` back as `expected_state_hash` with `confirm: true`. Steps 7 and 8 confirm in their own way.

## Order of calls

1. **`site-context-get`** — Read once at the start of the session to check Elementor/Pro versions, container mode, active kit colors/fonts, active guardrails, permissions, and cache plugins. Measured with the test stubs: 662 bytes on a small site, 1890 bytes on one with 100 plugins, 40 colors and 20 languages. The limit is 2048 bytes.
2. **`elementor-widget-schema`** — Inspect the allowed widget types and their setting keys/defaults before composing operations.
3. **`elementor-page-create`** — Create an empty Elementor draft (`dry_run: true`, then `confirm: true` + `expected_state_hash`). Never overwrites an existing page. The answer to the confirmed call holds `page_id` and the `state_hash` for the first `elementor-edit`.
4. **`media-upload`** *(when images are needed)* — Upload JPEG, PNG, WebP, or still GIF images (inline `data_base64` up to 256 KB, or one-time ticket POST to `/wp-json/wp-control-mcp/v1/media-upload` up to 10 MB). Returns `attachment.id` and `attachment.url` after re-encoding and EXIF stripping.
5. **`elementor-edit`** — Apply the page layout in one batch of 1 to 50 operations (`add`, `update`, `move`, `duplicate`, `delete`) using `ref`/`@ref` for new elements (`dry_run: true`, then `confirm: true` + `expected_state_hash`). One hash, one checkpoint, one save. Measured with the test stubs: 5045 bytes for the largest answer to 50 operations.
6. **`elementor-preview-check`** — Render the draft inside WordPress (`Frontend::get_builder_content()`) before publishing. Continue only with `rendered: true`, an empty `missing` and `php_warnings: 0`.
7. **Publish with `wordpress-publish-page`** — Needs `confirm: true` and `expected_modified_gmt` from a fresh `wordpress-get-page`. It has no dry run and no state hash.
8. **`cache-purge`** *(when LiteSpeed Cache or WP Rocket is active)* — Purge the published `post_ids` with `confirm: true`; there is no state hash. After a change of a shared template or the kit use `cache-purge-all`, which needs an administrator connection.

## Editing a live page and rolling back

- **Live edits:** `elementor-edit` on a `publish`, `private`, or `future` document requires `confirm_live: true`, publish capability, at most 20 operations, and `confirm_large_delete: true` if deleting more than half of existing elements. It renders after saving and rolls back automatically if rendering fails; if `cache_purge_suggested` is returned, call `cache-purge` (including after a rollback).
- **Undo:** Call `checkpoint-restore` with the returned `checkpoint_id` to put back the exact prior tree and regenerate CSS.
- **Global colors/fonts:** Use `elementor-update-kit` with an administrator connection (`edit_theme_options`) and `confirm_sitewide: true`, followed by `cache-purge-all`.
