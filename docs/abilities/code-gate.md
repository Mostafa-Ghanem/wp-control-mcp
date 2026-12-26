# Code Execution Gate (`code-gate`)

Module path: `wp-control-mcp/modules/code-gate/`
Class: `WPCMCP_Code_Gate`
Execution capability: `wpcmcp_execute_code` (never included in `service_caps`; grant it explicitly to one named administrator)

## Ability

| Ability | Mode | Purpose |
|---|---|---|
| `grenada-wp-control/code-status` | `read` | Return the open/closed state of the wp-config constant, administrator capability, and password-confirmed window, plus whether a prior call has an unknown outcome. |

`code-status` is available when the execution locks are closed to a user who passes its `manage_options` permission. It returns no username, user ID, password, code, code hash, IP address, log location, or other secret. The service role does not have `manage_options` or `wpcmcp_execute_code`.

## Four Locks

All four are required for a call that runs code:

1. `WPCMCP_ALLOW_CODE_EXECUTION` must be defined as boolean `true` in `wp-config.php`. The module never reads a similarly named option and has no tool that can define it.
2. The current user must be an administrator with both `wpcmcp_execute_code` and `manage_options`. The capability must be granted to that account itself (`wp user add-cap <user> wpcmcp_execute_code`), not to a role, and no other user of the site may hold it; a second holder closes the lock for both. The window is bound to the user who opened it. A multisite user must also be a super administrator.
3. The administrator opens a 15 to 60 minute window under Tools → Code Execution Gate with a valid nonce and the account password. Opening the window emails the site administrator. A close button deletes it immediately. The stored window is signed with the WordPress authentication salt and cannot be opened by editing an option alone.
4. Each execution call must pass strict `confirm: true` and `expected_code_sha256` matching the full code string's SHA-256, returned by `run( ..., array( 'dry_run' => true ), ... )`. A dry run needs locks 1 to 3. It wins over `confirm`, and only a clear false (`false`, `0`, `"false"`) turns it off.

The refusal error includes a `lock` field naming the closed lock. Refusals create private code-gate audit records before returning. Code status remains available while a lock is closed.

## Hook for Later Execution Tools

X01 does not register a code runner or an execution ability. Later PHP, SQL, and WP-CLI abilities must use `WPCMCP_Code_Gate::CAPABILITY` as their ability capability. The `map_meta_cap` and `user_has_cap` filters make that permission fail while any of the first three site-wide locks is closed (a multisite super administrator skips `user_has_cap`, so `map_meta_cap` adds `do_not_allow`), which removes the ability from meta tools search and denies its REST run permission. The `wp_register_ability_args` filter also sets `public`, `show_in_rest`, and `mcp.public` to false for every `grenada-wp-control/code-*` ability except `code-status` while the gate is closed. Keep these new abilities out of `WPCMCP_Abilities::tool_names()`, the frozen default MCP server list. Each callback must call `WPCMCP_Code_Gate::run()`; it rechecks the site-wide locks, per-call confirmation and hash, audit and log readiness, and the backup rule immediately before invoking the trusted runner.

The `$runner` argument is trusted plugin code, never a value from ability input. It can be a callback or a descriptor:

```php
array(
    'callback'  => $trusted_callback,
    'read_only' => true, // only if the module itself proves this call cannot write
)
```

Only a runner descriptor with literal boolean `read_only => true` bypasses the backup check. A write runner needs `WPCMCP_Backup::latest_verified( 900 )` to return a recent backup. This does not replace the runner's own validation or authorization.

## Audit and Output

Before a callback runs, the gate writes a private `wpcmcp_audit` entry and appends a JSON line to the absolute `WPCMCP_CODE_LOG` file outside `ABSPATH`, `WP_CONTENT_DIR`, uploads, and the document root. It also calls `error_log()`. If the audit or external log cannot be written, the callback is not called. `WPCMCP_CODE_LOG` must name a writable location whose parent directory already exists; the file is made mode `0600` where the platform supports Unix file modes.

Started and finished entries contain the full code, code SHA-256, current user ID and login, remote IP, timestamp, exit state, and up to the first 64 KB of output. Output is masked before it is returned or logged. The values of `DB_PASSWORD`, the WordPress keys and salts (also those kept in the database) and the application password of the current request are redacted wherever they appear, as plain text and in JSON, HTML, URL, slashed and base64 form. Text after one of those names is redacted too, and so is anything that looks like an application password: six groups of four characters, or 24 letters and digits in both cases. Code that changes a secret in another way, for example by reversing it, still gets it out: this protects against accidents, not against the person who may run code. The full code remains in the protected audit record as required by the execution log contract.

If a runner throws or its finish record cannot be verified, the started record remains and `code-status` reports `unknown outcome`. The gate blocks another call while that marker remains so an ambiguous write is not retried silently. The named administrator reads the started record and then clears the marker with the Acknowledge button under Tools → Code Execution Gate; that is audited as well.

Only one call runs at a time, guarded by a lock on `WPCMCP_CODE_LOG` + `.lock`; a second one gets `wpcmcp_code_busy`. While a call is running, `code-status` also reports `unknown outcome`.

The code must be valid UTF-8. The full code also goes to `error_log()`, as the task requires: make sure the PHP error log, or `WP_DEBUG_LOG`, is not a file that the web server delivers.

## Tests and Limits

`tests/acceptance/X01-code-gate-test.php` uses the in-memory WordPress stubs. It checks each lock, stale backups, audit failure, runner interruption, service-role denial, output masking, and the visibility permission hook. It has not been run on a real WordPress site; window UI, email delivery, ability REST discovery, filesystem permissions, and execution against a real database are not verified on a live installation.

## Official WordPress Documentation

- [Security APIs](https://developer.wordpress.org/apis/security/) recommends validating untrusted data, relying on WordPress APIs, and escaping output. This gate applies nonce and password checks to the window form.
- [`add_submenu_page()`](https://developer.wordpress.org/reference/functions/add_submenu_page/) uses a capability to decide whether to show a menu entry and says the callback must check permissions too. The render callback repeats the administrator and custom-capability check.
- [`wp_check_password()`](https://developer.wordpress.org/reference/functions/wp_check_password/) checks a plaintext password against a stored hash. It can be replaced or filtered by plugins, so it follows the site's password behavior.
- [`wp_mail()`](https://developer.wordpress.org/reference/functions/wp_mail/) returning true means the mail method accepted the request, not that the administrator received it. The gate treats false as failure and does not open the window; a true result is not a delivery guarantee.
- [`wp_register_ability_args`](https://developer.wordpress.org/apis/abilities-api/hooks/#wp_register_ability_args) lets the gate remove later execution abilities from REST and MCP discovery before the Abilities API registers them. The REST list is controlled by `show_in_rest`; execution permission checks alone do not hide a listed ability.

The official documentation does not specify this four-lock workflow, backup age, code runner contract, or output masking. Those requirements come from X01; no direct conflict was found.
