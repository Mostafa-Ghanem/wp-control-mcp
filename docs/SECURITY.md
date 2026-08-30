# Security model

Token authentication is scoped only to WP Control routes (`wp-control-mcp` and `wp-control/v1`), including sites using a custom REST prefix or `?rest_route=`. Tokens map to one WordPress user and normal WordPress capabilities plus per-object checks still apply.

Every supported write creates a snapshot before mutation. Elementor writes use SHA-256 optimistic concurrency; content writes can use `post_modified_gmt`. Restore creates a new pre-restore snapshot. Audit logs store action metadata and payload hashes rather than raw mutation payloads.

Phase 1 deliberately excludes arbitrary PHP evaluation, arbitrary shell commands, raw SQL execution, and unrestricted filesystem writes. Use HTTPS and a dedicated least-privilege service user.
