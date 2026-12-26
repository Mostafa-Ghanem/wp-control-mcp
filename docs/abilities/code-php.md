# Run PHP

`grenada-wp-control/code-run-php` runs one PHP snippet in the current WordPress request. The snippet has every permission available to the WordPress process, including access to site data, PHP functions, files, network calls, and loaded plugins. It is arbitrary code execution. It is not a sandbox, and the reported risky calls do not block anything.

## Call sequence

1. Call `code-status` and confirm that every X01 lock is open for the named administrator.
2. Call `code-run-php` with `code` and `dry_run: true`. PHP statements must not include `<?php` or `?>` tags. The tool parses with `token_get_all( $source, TOKEN_PARSE )`, returns `expected_code_sha256`, whether the syntax is valid, and unique risky call names it found. A dry run does not execute the code.
3. Keep a verified backup from the last 15 minutes. X01 enforces this for every PHP run because the tool cannot prove that arbitrary code is read-only.
4. Submit the exact same `code`, `confirm: true`, and the dry-run hash as `expected_code_sha256`. X01 rechecks the locks and hash before it starts the runner.

Syntax errors are refused before the runner starts. Normal output is captured separately from the `return_value`. Output is capped at 64 KB, ends with `[output truncated]` when more text was produced, and sets `output_truncated: true`. Known WordPress secrets are masked in output and in JSON-safe return values. Runtime exceptions return a generic error code without the exception message. The runner applies a five-second execution limit and a 128 MB memory limit for the snippet; PHP code can change its own runtime settings, so these limits do not create a sandbox. Snippets are limited to 256 KB of source.

The X01 audit keeps the submitted source and its hash. The code is not queued or stored for later execution. A normal run gets X01 `started` and `finished` records. `exit()` and fatal runtime errors stop the PHP request, so a normal tool response cannot resume; X02's shutdown handler writes a private final audit record and clears the active marker only after that record verifies.

## Effects that cannot be rolled back

Restoring a backup cannot undo:

- emails, messages, or webhooks that were sent;
- payments, refunds, or changes made in another service through an API;
- visitor orders, form entries, comments, and edits made after the backup, which can be lost;
- secrets printed or sent away, which must be changed;
- files outside the backup, backups or logs deleted on the same server, server settings, cron jobs, or other sites in the hosting account;
- a single SQL DDL operation or a MyISAM change, which may need restoration from the backup.

The ability response includes this list under `rollback_limits` so it stays visible when the tool is called.

## Source notes

PHP documents `token_get_all()` as a Zend lexical scanner and `TOKEN_PARSE` as the flag that recognizes reserved words in context. The WordPress security guidance says to validate untrusted input and rely on WordPress APIs where possible. Neither document describes a safe sandbox for arbitrary PHP; this ability follows the task's gate and confirmation requirements and makes no sandbox claim.

The acceptance suite runs against the repository's WordPress stubs. No real WordPress site was used for this implementation.
