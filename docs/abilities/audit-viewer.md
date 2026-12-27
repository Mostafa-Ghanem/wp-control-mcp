# audit-viewer

No abilities. A read-only wp-admin page, **Tools → MCP Audit Log**, for people with `manage_options` or `wpcmcp_view_audit`. Without one of them there is no menu, the page prints nothing and the export is refused. Task: docs/tasks/AD2.md

All data comes from `WPCMCP_Audit_Read::list_audit()` and `list_checkpoints()` (see [audit-read.md](audit-read.md)). It is metadata only: saved content, code and code output are never shown. The page writes, deletes and restores nothing.

| Tab | Columns | Filters (GET) |
|---|---|---|
| Writes | time, user, ability, resource, status, error code, checkpoint | ability, status, resource type, resource ID, from and to date |
| Checkpoints | ID, time, type, resource, ability, restorable, restore call | checkpoint type, resource type, resource ID |

- 20 entries per page, with previous and next links that keep the filters.
- Times are shown in the site's time zone. The **date filters are UTC days**, because that is what `list_audit()` filters by. A write just after local midnight can therefore belong to the previous day in the filter.
- Filter values must match exactly; the ability name has no prefix, e.g. `menu-item-save`.
- A broken audit entry is shown as corrupt.

## Restore call

A restorable checkpoint shows the arguments for the MCP tool `grenada-wp-control-tools-execute` on `/meta`:

```json
{"calls":[{"name":"grenada-wp-control/checkpoint-restore","arguments":{"checkpoint_id":123,"dry_run":true}}]}
```

It is a dry run. To apply it, send `"confirm": true` instead of `"dry_run": true`, and `"expected_state_hash"` with the `state_hash` that the dry run returned.

## CSV export

`admin-post.php?action=wpcmcp_audit_export`, with a nonce and the same capability. It exports the writes that match the filters, at most 5000 rows, newest first, as UTF-8 with a byte order mark. Every cell is quoted, and a cell that starts with `=`, `+`, `-`, `@`, a tab or a carriage return gets a leading `'`.

`list_audit()` returns at most 100 entries at a time and scans from the newest entry each time, so a full export of a large log takes longer than one page view.
