# audit-read

Read-only access to the audit log of guarded writes and to the checkpoint records that can undo them. Metadata only.

- Module: `wp-control-mcp/modules/audit-read/`, class `WPCMCP_Audit_Read`
- Capability: `wpcmcp_view_audit`, granted to the service role.
- Not covered: undoing a checkpoint (V02), and any write. Entries and checkpoints are never deleted by this module.

## Abilities

| Ability | Input | Output |
|---|---|---|
| `grenada-wp-control/audit-list` | optional filters and paging, below | `items[]`, `page`, `per_page`, `has_more` |
| `grenada-wp-control/checkpoint-list` | optional filters and paging, below | `items[]`, `page`, `per_page`, `has_more` |

Both are read-only. Paging: `page` (1 to 1000000, default 1) and `per_page` (1 to 100, default 20).

## audit-list

Filters (all given filters must match):

| Field | Meaning |
|---|---|
| `ability` | Ability name as the log stores it, without the prefix, e.g. `menu-item-save`. Exact match. |
| `status` | Exact status, e.g. `success`, `failed`, `rolled_back`. |
| `resource_type` | e.g. `page`, `menu`, `media`. Exact match. |
| `resource_id` | Resource ID as text. Exact match. |
| `date_from`, `date_to` | `YYYY-MM-DD`, inclusive. Compared with the UTC day of the entry. |

Each item has these fields, always present:

`post_id`, `corrupt`, `request_id`, `timestamp`, `actor_user_id`, `ability_name`, `operation_type`, `resource_type`, `resource_id`, `before_hash`, `after_hash`, `status`, `error`, `checkpoint_id`.

- `request_id` is the value that a guarded write returns as `audit_request_id`.
- `checkpoint_id` is null when the write made no checkpoint.
- `error` is an error code. Some older abilities log the WordPress message instead, which can hold SQL or a server path. Such text is returned as `wpcmcp_error_text_withheld`.
- The log stores hashes of the state, never the state itself. The output does not add any content.

## checkpoint-list

Filters: `type` (one of the six post type names below), `resource_type`, `resource_id`. Exact matches.

Each item has these fields, always present:

`checkpoint_id`, `type`, `corrupt`, `resource_type`, `resource_id`, `ability_name`, `created_at`, `restore_resource_type`, `restorable`.

`created_at` is the post's GMT creation time in ISO 8601. `restore_resource_type` is the type accepted by `checkpoint-restore` (for example, `elementor` for `wpcmcp_checkpoint`, while `resource_type` remains `page`), and `restorable` is `true` only when the record can be decoded and a complete restorer exists for its type.

Where each type keeps its metadata. A field the writer does not store is null.

| `type` (post type) | Written by | Metadata read from | `resource_type` | `resource_id` | `ability_name` |
|---|---|---|---|---|---|
| `wpcmcp_state_cp` | `class-wpcmcp-state-checkpoint.php` | `_wpcmcp_state` | payload `resource_type` | payload `resource_id` | payload `ability` |
| `wpcmcp_content_cp` | `class-wpcmcp-content-checkpoint.php` | `_wpcmcp_content_snapshot` | payload `resource_type` | payload `resource_id` | payload `ability_name` |
| `wpcmcp_code_cp` | `class-wpcmcp-code-checkpoint.php` | post meta `_wpcmcp_resource_type`, `_wpcmcp_resource_id` | meta | meta | null |
| `wpcmcp_checkpoint` (Elementor) | `class-wpcmcp-elementor-checkpoint.php` | `_wpcmcp_snapshot` | `page` | payload `page_id` | payload `ability_name` |
| `wpcmcp_seo_ckpt` | `class-wpcmcp-seo-abilities.php` | `_wpcmcp_snapshot` | `page` | payload `page_id` | null |
| `wpcmcp_redir_cp` | `class-wpcmcp-redirect-support.php` | `_wpcmcp_snapshot` | `redirect` | null | payload `ability_name` |

`resource_id` of a code checkpoint is the plugin file, theme file or option name that the write ability was given, e.g. `demo/demo.php`. It is relative to the plugins or themes folder, never a full server path, and the audit log holds the same value.

Never returned, for any type: the saved state, code, Elementor elements, SEO values, redirect URLs, or the stored code body (`post_content` of `wpcmcp_code_cp`, which is base64). From a payload, only the keys in the table are copied out. The keys that its writer always sets, and the saved data itself, are checked for presence, which decides `corrupt`. `corrupt: false` does not prove that a restore will work.

Only private checkpoint posts are listed. That is the status the writers use.

## Corrupt entries

- An audit entry is corrupt when its content is not a JSON object, or when it lacks `id`, `timestamp`, `ability_name` or `status`, which every write sets, or when `timestamp` is not a date. A corrupt entry is returned with `corrupt: true`. Its other fields are null, except `timestamp`, which falls back to the post's GMT time. `post_id` always identifies the row.
- A checkpoint is corrupt when its payload is not a JSON object, or lacks the keys that its writer always sets or its saved data. It is returned with `corrupt: true` and null fields, except a `resource_type` that its post type fixes (`page` or `redirect`).
- A code checkpoint with no resource type, resource ID or content hash is returned with `corrupt: true`. The missing field is null, and the other one is returned if it was stored.
- A corrupt row skips the filters that it cannot answer, and is listed and flagged rather than hidden. Facts that are known still filter it: the post time against the date range, the checkpoint type, and any resource field that is not null. So a filtered result can hold rows with `corrupt: true`; check that field first.

## Order and paging

- Newest first: by post ID, descending. IDs grow with each write.
- `has_more` is true when at least one more row follows the page. No total is counted.
- Paging is by offset. Rows written while you page can shift the later pages.

## Errors

| Code | Status | When |
|---|---|---|
| `wpcmcp_audit_date_invalid` | 400 | A date is not a real calendar date in `YYYY-MM-DD` form. |
| `wpcmcp_audit_date_range` | 400 | `date_from` is later than `date_to`. |
| `wpcmcp_checkpoint_type_invalid` | 400 | `type` is not one of the six. The Abilities API rejects this first. |
| `ability_invalid_input` | from the Abilities API | A value is out of range, too long, or not in the list. |
| `ability_invalid_permissions` | from the Abilities API | The caller lacks `wpcmcp_view_audit`. |

## Behaviour on a real site (not verified)

These points come from the official `get_posts()` reference, read on the date of the task. They have not been checked on a live site.

- `WP_Query` in WordPress 6.9 applies `read_private_posts` only when `perm` is given or a single post is asked for. This module names the status `private` and gives no `perm`, so the service role sees the rows. `wpcmcp_view_audit` is therefore the only gate. This was read in the source, not seen on a site.
- The audit and checkpoint post types use the capability type `wpcmcp_record`, which no role holds. With the earlier type `post`, XML-RPC `wp.getPosts` and `wp.editPost` would have let any user with the matching post capabilities, including the service role, read and change audit entries and read saved code without `wpcmcp_view_audit`.
- The `WP_Query` reference page did not load during the check. The rule that `offset` takes precedence over `paged` comes from `docs/project-map.md` and was not checked against the page. This module does not pass `offset`.

## Limits

- Filters scan from the newest row until the page is full. A selective filter over a long log can read the whole log.
- Each checkpoint payload is decoded to read its few metadata keys, so a row costs about as much as its payload. Code checkpoints load their stored body into memory with the rest of the post, but it is never copied to the output.
- The `ability` filter matches the stored name only. A name with the prefix matches nothing.

## Tests

`tests/acceptance/A01-audit-read-test.php` runs its checks against the in-memory WordPress stubs in `tests/lib/wp-stubs.php`. Checkpoints, and most audit entries, come from the real writer classes. Entries with a chosen timestamp or broken content are written by hand. The checks show the module's logic. They do not run WordPress.
