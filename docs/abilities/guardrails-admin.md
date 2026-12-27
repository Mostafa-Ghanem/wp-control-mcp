# guardrails-admin

The wp-admin page **Settings → MCP Guardrails**. Module `modules/guardrails-admin/`, class `WPCMCP_Guardrails_Admin`. No abilities and no REST route. It needs `manage_options`.

Rules are read and stored only through `WPCMCP_Guardrails` (see [guardrails.md](guardrails.md)).

## What the page does

- Lists the rules: type, target (post title and edit link), note. Rules from `wp-config.php` are locked and have no controls.
- Adds a rule: type, value, note of at most 200 characters. A post must exist and must not be a revision. Abilities, post types and areas come from lists. "Protect the front page" is one click.
- Switch "Block PHP through managed plugins for the service account" (`managed_code`). It does not cover `code-run-php` and the other code tools.
- Shows a `define( 'WPCMCP_GUARDRAILS', … )` line with the rules in force, and the limits of the guardrails.
- Corrupt configuration: shows the error and a reset. The reset deletes the stored rules and leaves managed code blocked. It cannot repair a broken constant.

## Saving

Every change is a POST to `admin-post.php` (`action=wpcmcp_guardrails`) with a nonce. Each form carries a hash of the rules it showed; if they changed since, nothing is saved.

Removing a rule, allowing managed code again and the reset need the account password. Each user gets at most 5 wrong passwords in 15 minutes; after that even the right one is refused until the oldest try is 15 minutes old. The tries are kept in the user meta `_wpcmcp_guardrails_pw_tries` as a time and a random value, never the password. Refusals are audited.

## Limits

- The hash check covers forms loaded before another save. Two saves running in the same instant are not locked against each other.
- The ability list holds what the guardrails themselves treat as a write (`WPCMCP_Guardrails::is_write()`). A read is not offered, because a rule on it would refuse nothing.
