# Run WP-CLI

`code-run-wpcli` runs one local WP-CLI command. Supply `arguments` as a list of strings, one per argument; do not join them into a shell command line. The runner passes the configured `WPCMCP_WPCLI_PATH` and the argument list directly to `proc_open()` as an array, then adds the fixed WordPress `--path` and `--no-color` options. It runs from the WordPress root and stops the process after 60 seconds, together with the programs it started (such as the `mysql` client).

`WPCMCP_WPCLI_PATH` must be the full path of the program. A bare name such as `wp` is refused, because the system would search for it, and so is a `.bat` or `.cmd` file on Windows, because `cmd.exe` would read the arguments as a command line. `proc_open`, `proc_get_status`, `proc_terminate` and `proc_close` must all be allowed.

The runner refuses `--ssh`, `--http`, `--require`, `--exec`, `--alias`, `--path`, `--config`, and `--prompt` options, `@` aliases, the interactive `shell`, `server`, `db cli` and `db connect` commands, and password fields in `--field` or `--fields`. The words `shell` and `server` are refused as any argument. A literal argument containing shell punctuation such as `; rm -rf /` remains one argument and is not interpreted by a shell.

The short read-only list that can run without a recent backup is `cli info`, `cli version`, `comment list`, `config get`, `core version`, `db prefix`, `db size`, `db tables`, `menu list`, `option get`, `plugin list`, `post list`, `term list`, `theme list`, and `user list`. All other commands, and `config get` with `--config-file` (WP-CLI runs that file), need a verified backup no more than 15 minutes old. `eval`, `eval-file`, and `db query` are not read-only for this gate. They use the same X01 execution locks and per-call hash confirmation as PHP and SQL execution.

`db query` takes exactly one SQL statement under the rules of `code-run-sql`: no comments, no second statement, and no `UPDATE` or `DELETE` without `WHERE`. Backslashes, commands of the `mysql` client (`source`, `system`, `\!`) and options of that client are refused with `wpcmcp_wpcli_sql_refused`. Use `code-run-sql` for `all_rows`.

For `eval-file` the content of the file is part of the logged and hashed text. If the file changes after the dry run, the old hash no longer works. The file must be local, readable, UTF-8 and at most 256 KB. Files that it includes, and SQL files given to `db import`, are not in the log.

The dry run returns the SHA-256 of the JSON argument list (for `eval-file`: of the list and the file content). Set `confirm` to `true` and send that matching `expected_code_sha256` to execute it. Arguments are logged in full by the code gate; so do not put a password in them. Output is capped at 64 KB; the error output (up to 16 KB) and the notes about a timeout or cut output always stay visible. A command that writes more than 16 MB is stopped.

Masked in the output: the secrets the gate knows, the value of every constant whose name looks like a secret, password hashes, and the whole answer of `config get` for such a name. A secret stored in an option (for example the settings of an SMTP plugin, through `option get`) is **not** recognized.

 A timed-out process is terminated, and the finished audit records `exit_state: timeout`.

This runner is not a sandbox. Commands have the rights of the site's PHP process. The result lists effects that a site restore cannot undo:

- Emails, messages, webhooks, payments, refunds, and actions performed through external services.
- Orders, form entries, comments and visitor edits made after a backup that is later restored.
- Files outside the backup, deleted backups or logs, server settings, scheduled jobs, and other sites in the hosting account.
- Secrets printed or sent away; those secrets must be changed.
- SQL statements that cause an implicit commit, including `ALTER`, `DROP`, and `TRUNCATE`, and changes to MyISAM tables.

WP-CLI execution is unavailable when `proc_open` is disabled or `WPCMCP_WPCLI_PATH` is missing or empty. The module does not search for or download a WP-CLI binary.

Limits to know:

- WP-CLI still reads the host's own `wp-cli.yml` and global configuration. The host owner can set `ssh` or `require` there.
- Ending the child processes on Linux needs a readable `/proc`. A program that detaches itself from WP-CLI, or a command that finishes normally and leaves a background program, is not stopped.
- If the web server kills the PHP process itself, nothing can stop WP-CLI. The run then stays open in the gate as an unknown outcome. The server's request limit should be above 60 seconds.

## Documentation notes

The official WP-CLI command index describes `wp eval` as arbitrary PHP execution, and its global parameters include remote `--ssh` and `--http` plus code-loading `--require` and `--exec`. The official PHP manual documents array commands for `proc_open()` from PHP 7.4 and says they start directly without a shell. This implementation follows that array behavior and adds the task's local-only restrictions and the X01 gate.
