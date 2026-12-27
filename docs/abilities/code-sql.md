# SQL (`code-sql`)

Module path: `wp-control-mcp/modules/code-sql/`
Class: `WPCMCP_Code_SQL`
Capability: `wpcmcp_execute_code` (same gate capability for both tools; never granted to the MCP service role)

## Abilities

| Ability | Mode | Purpose |
|---|---|---|
| `grenada-wp-control/code-query-sql` | `read` | Run one read-only SQL statement through the X01 code execution gate. |
| `grenada-wp-control/code-run-sql` | `danger` | Preview or run one SQL statement through the X01 code execution gate. |

The query ability accepts only `SELECT`, `SHOW`, `DESCRIBE`, and `EXPLAIN`. A `WITH` query is accepted only when its outer statement is one of those read statements. Before starting `START TRANSACTION READ ONLY`, it checks `@@session.in_transaction` (MariaDB) or, where that variable does not exist (MySQL), whether a savepoint survives; it refuses to run when the state is unknown or another transaction is already active, because MariaDB says starting a transaction can implicitly commit an existing one. It then attempts `ROLLBACK` after the query. The reader refuses SQL comments, multiple statements, `INTO OUTFILE`, `INTO DUMPFILE`, `LOAD_FILE`, `SLEEP`, `BENCHMARK`, `GET_LOCK` (also with a quoted name), and `SELECT INTO`.

Both abilities use the same `wpcmcp_execute_code` capability. The reader can access password hashes, so it is available only to the named administrator while the X01 gate is open. It is not granted to the MCP service role. Output columns named `user_pass`, `user_activation_key`, or `session_tokens` are masked. A query that references one of those fields masks its result row so an alias cannot bypass the protection. Usermeta values are also masked when returned from a usermeta table. When `SELECT *` reads one of these tables and a `UNION` or a column list could give the secret columns other names, a row without the real column names is masked as a whole. This protects against accidents: a person who may write can still copy a hash into another table first.

## Confirmation and dry run

Every call passes the exact SQL text to `WPCMCP_Code_Gate::run()`. To execute it, send `confirm: true` and the `expected_code_sha256` returned by a dry run of that exact string. The gate also checks the wp-config constant, the named administrator capability, the open password-confirmed window, and the required recent verified backup for writes.

For write dry runs, the module reports the statement type, referenced table engines, whether a rollback can be assumed, and the number of rows matching an `UPDATE` or `DELETE` filter when it can calculate that count safely. `UPDATE` and `DELETE` without `WHERE` are refused unless `all_rows: true` is present in both the preview and execution request. The explicit flag is still subject to the per-call SQL hash confirmation. Only a real `WHERE` keyword counts, not a variable, column, or alias of that name.

`code-run-sql` refuses statements that hide another one from this check (`PREPARE`, `EXECUTE`, `SET STATEMENT`, `ANALYZE UPDATE` and the like). It also refuses statements that change the connection, because WordPress writes the audit log over the same one: transaction control, `LOCK TABLES`, `FLUSH TABLES WITH READ LOCK`, `BACKUP`, `USE`, and every `SET` except a single `SET GLOBAL`, `SET PERSIST`, or `SET PASSWORD`.

DDL is reported as `not transactional`, including on InnoDB, because statements such as `ALTER`, `DROP`, and `TRUNCATE` can implicitly commit and are not restored by transaction rollback. A MyISAM write is reported as non-rollbackable. Unknown table engines, and tables that the preview cannot identify, are also treated as non-rollbackable. `rollbackable: true` only means that the server undoes a statement that fails halfway: a successful call is committed at once and can only be undone from a backup. Triggers and foreign keys can change tables that the preview does not list. A write dry-run uses read-only metadata queries and does not execute the submitted statement.

Result rows are capped at 500 and serialized result data at 256 KiB. A `SELECT` without its own `LIMIT` stops at the server after 501 rows; with a larger `LIMIT`, PHP still loads all of those rows first. `insert_id` is given only for `INSERT` and `REPLACE`, and `affected_rows` is null when WordPress does not count them. SQL errors are returned as a generic message; database error details and the submitted query are not copied into the response error. The code gate logs the SQL text and a short result summary, while the response data stays out of the external code log.

## What cannot be rolled back

Restoring a verified backup does not undo:

- `ALTER`, `DROP`, `TRUNCATE`, or writes to MyISAM tables; those changes need a backup restore.
- Emails, messages, webhooks, payments, refunds, and actions sent to another service API.
- Orders, form entries, comments, and visitor edits made after the backup; restoring an older copy loses them.
- Files absent from the backup, server settings, cron jobs, and other sites in the same hosting account.
- Backups or logs deleted from the same server.
- Secrets that SQL printed or sent elsewhere; those secrets need to be changed.

The MariaDB implicit-commit list also includes administrative and transaction-control statements such as `GRANT`, `REVOKE`, `LOCK TABLES`, `FLUSH`, and `SET autocommit = 1`. The preview conservatively reports known administrative statement types as non-transactional. MariaDB documents exceptions for `CREATE` and `DROP TEMPORARY TABLE`; this module still reports them as non-transactional because those table changes cannot themselves be rolled back.

## Official documentation and differences

- [WordPress `$wpdb` class](https://developer.wordpress.org/reference/classes/wpdb/) documents the global database API, raw query handling, result retrieval, and the need to prepare untrusted SQL values. This ability intentionally accepts administrator-supplied SQL because the X01 execution gate is its authorization boundary; table names used for metadata lookup are prepared separately.
- [MariaDB SQL statements that cause an implicit commit](https://mariadb.com/docs/server/reference/sql-statements/transactions/sql-statements-that-cause-an-implicit-commit) lists DDL and several administrative statements that commit before running. X03 requires DDL to be reported as not transactional and MyISAM changes as non-rollbackable; the module applies the same warning to other known implicit-commit statement types. There is no direct contradiction. Temporary-table exceptions in MariaDB concern implicit commits, not whether the table change itself can be rolled back.

## Verification limits

`tests/acceptance/X03-code-sql-test.php` uses the in-memory WordPress stubs and a fake `$wpdb`. It checks statement boundaries, comments, the read-only transaction around a CTE write attempt, the gate path, row-count preview, MyISAM and DDL warnings, output limits, and secret masking. The fake answers for MySQL's missing variable and for savepoints follow the documented behaviour. No real WordPress, MySQL, or MariaDB site was available for this task, so SQL-mode parsing, server-specific CTE behavior, engine metadata, and transaction enforcement were not tested against a live database.
