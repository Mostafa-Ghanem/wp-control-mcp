# admin-capabilities

The wp-admin page **Settings → MCP Capabilities**. Module `modules/admin-capabilities/`, class `WPCMCP_Admin_Capabilities`. No abilities, no REST route, no bulk action. It needs `manage_options`; on multisite also a super administrator.

## What it can change

| Capability | What it allows |
|---|---|
| `wpcmcp_manage_backups` | Make, verify and restore backups. A backup is a full copy of the database, with personal data and password hashes; a file backup also holds `wp-config.php`. |
| `wpcmcp_view_audit` | Read the audit log and the checkpoint list. |

The list is fixed in the code. `wpcmcp_execute_code` is shown, but only WP-CLI gives it (see the code gate).

The target is one user of this site with the role `administrator` and without `grenada_mcp_service`. The capability is stored on the user, never on a role. It cannot be switched when it comes from a role or from other code, or when the target is a multisite super administrator, who has it anyway.

**A change works at once** for the existing OAuth connections and Application Passwords of that user.

## Making a change

Each change is a POST to `admin-post.php` (`action=wpcmcp_capabilities`) with a nonce, a ticked confirmation that names the user and the capability, and the password of the acting user. Each user gets at most 5 wrong passwords in 15 minutes; after that even the right one is refused until the oldest try is 15 minutes old. The tries are in the user meta `_wpcmcp_capability_pw_tries` as a time and a random value, never the password. A count that does not hold the try just stored came from an old cache, so that request is refused. They are counted apart from the tries of the guardrails page.

Then the user is read again and checked.

## Audit and email

One audit entry per change: operation `grant_capability` or `revoke_capability`, resource type `user_capability`, resource ID `<user ID>:<capability>`. A refused password is audited as `denied`.

The site administrator (`admin_email`) and the target user each get a plain-text email: who, what, when, and where to undo it.

| Failure | Result |
|---|---|
| The audit entry of a grant cannot be stored | The grant is taken back. No email. |
| The audit entry of a removal cannot be stored | The removal stays; the page says so. |
| Several of these at once | Each one is shown. |
| An email cannot be sent | The change stays; the page says so, and a second audit entry `email_capability` with status `failed` is written. |

`wp_mail()` returning true means that the message was handed to the mailer, not that it arrived.

## Undo by WP-CLI

`wp user remove-cap <user> <capability>`
