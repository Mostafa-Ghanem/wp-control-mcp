# Meta-tools

The `/wp-json/wp-control-mcp/meta` MCP server exposes three tools for the abilities owned by Grenada WP Control:

1. `grenada-wp-control/tools-search` finds tools the current user can access. An empty query lists all accessible abilities by name. Every word of the query must match in the name, label, keywords or description, in any script. Results are ranked by the weakest of those matches, in that order; names break ties.
2. `grenada-wp-control/tools-get-schemas` returns complete input and output schemas for up to 20 names. Unknown, foreign, and permission-denied names appear in `not_found`.
3. `grenada-wp-control/tools-execute` executes 1 to 20 calls in order. Each call contains a full ability name and that ability's own `arguments`. Its permission, validation, confirmation, and audit rules remain in force.

Each tool and the HTTP transport require a logged-in user with `edit_pages`. A batch is not a transaction: successful calls are not rolled back when a later call fails. By default, later calls are skipped after the first execution error; set `stop_on_error` to `false` to continue. Any other accepted value stops the batch. A `danger` ability must be called alone. Unknown names and multi-call danger batches are checked before execution, so no call in such a batch runs.

Execution results retain the ability's WordPress error `code`, `message`, and `data`, including state-conflict details such as `current_state_hash`. A refused call with `ability_invalid_permissions` is also written to the private audit log with status `denied`. Thrown exceptions are returned with a generic message; their internal exception text is not sent to the client. This includes the exceptions that WordPress 7.0 and later catch themselves (`ability_callback_exception`), which are returned as `wpcmcp_tool_exception`.

The three meta-tools do not list or execute themselves. The module only exposes `grenada-wp-control/*` abilities. Older abilities get mode `read` when their `annotations.readonly` is true and `write` otherwise; module abilities use `wpcmcp.mode`.

These tools are registered on a second MCP server. The existing `/wp-json/wp-control-mcp/mcp` endpoint is not changed.
