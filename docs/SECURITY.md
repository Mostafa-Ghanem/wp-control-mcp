# Security model — Phase 1

Phase 1 is intentionally read-only.

- Authentication is native WordPress authentication. For remote HTTPS use, use a dedicated service user's Application Password.
- The MCP transport requires an authenticated user with `edit_pages`.
- Every ability also requires `edit_pages`; `wordpress-get-page` additionally checks `edit_post` for the requested page.
- No normal WordPress password is stored by this plugin.
- No API token, secret, or credential is stored by this plugin.
- No write operation, raw SQL, arbitrary PHP, shell execution, or unrestricted filesystem operation is exposed.
- The MCP server is a custom server containing exactly four explicit read-only ability-backed tools.
- Cloudflare is not required for Phase 1 and must not contain WordPress business logic.

Later write phases must add audit logging, checkpoints, validation, and rollback before write abilities are enabled.
