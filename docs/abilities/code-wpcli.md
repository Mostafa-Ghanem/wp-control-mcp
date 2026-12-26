# Run WP-CLI

`code-run-wpcli` runs one local WP-CLI command. Supply `arguments` as a list of strings, one per argument; do not join them into a shell command line. The runner passes the configured `WPCMCP_WPCLI_PATH` and the argument list directly to `proc_open()` as an array, then adds the fixed WordPress `--path` and `--no-color` options. It runs from the WordPress root and stops the process after 60 seconds.

The runner refuses `--ssh`, `--http`, `--require`, `--exec`, `--alias`, `--path`, and `--config` options, `@` aliases, and the interactive `shell` and `server` commands. A literal argument containing shell punctuation such as `; rm -rf /` remains one argument and is not interpreted by a shell.

The short read-only list that can run without a recent backup is `cli info`, `cli version`, `comment list`, `config get`, `core version`, `db prefix`, `db size`, `db tables`, `media list`, `menu list`, `option get`, `plugin list`, `post list`, `term list`, `theme list`, and `user list`. All other commands need a verified backup no more than 15 minutes old. `eval`, `eval-file`, and `db query` are not read-only for this gate. They use the same X01 execution locks and per-call hash confirmation as PHP and SQL execution.

The dry run returns the SHA-256 of the JSON argument list. Set `confirm` to `true` and send that matching `expected_code_sha256` to execute it. Arguments are logged in full by the code gate; output is masked for known secrets and capped by the shared gate at 64 KB. A timed-out process is terminated, and the finished audit records `exit_state: timeout`.

This runner is not a sandbox. Commands have the rights of the site's PHP process. The result lists effects that a site restore cannot undo:

- Emails, messages, webhooks, payments, refunds, and actions performed through external services.
- Visitor edits made after a backup that is later restored.
- Files outside the backup, deleted backups or logs, server settings, scheduled jobs, and other sites in the hosting account.
- Secrets printed or sent away; those secrets must be changed.
- SQL statements that cause an implicit commit, including `ALTER`, `DROP`, and `TRUNCATE`, and changes to MyISAM tables.

WP-CLI execution is unavailable when `proc_open` is disabled or `WPCMCP_WPCLI_PATH` is missing or empty. The module does not search for or download a WP-CLI binary.

## Documentation notes

The official WP-CLI command index describes `wp eval` as arbitrary PHP execution, and its global parameters include remote `--ssh` and `--http` plus code-loading `--require` and `--exec`. The official PHP manual documents array commands for `proc_open()` from PHP 7.4 and says they start directly without a shell. This implementation follows that array behavior and adds the task's local-only restrictions and the X01 gate.
