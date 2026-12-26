# redirect-manage

Changes or deletes one plain URL redirect in the Redirection plugin. Listing and creating stay in `redirect-list` and `redirect-create` (`class-wpcmcp-redirect-abilities.php`).

- Module: `wp-control-mcp/modules/redirect-manage/`, class `WPCMCP_Redirect_Manage`
- Capability: `manage_options`. No service role capability is granted.
- Not covered: conditional redirects (refused), creating redirects, bulk changes, groups, imports and logs. Title, group and position are kept as they are.

## Abilities

| Ability | Input | Output |
|---|---|---|
| `grenada-wp-control/redirect-update` | `id`: integer, minimum 1, required. At least one of `source` (string, 1 to 2000 characters), `target` (string, 1 to 2000 characters), `code` (301, 302, 303, 307 or 308) and `enabled` (boolean). Plus the guard fields `dry_run`, `confirm` and `expected_state_hash`. | Guard result: `applied`, `dry_run`, `state_hash`, `checkpoint_id`, `audit_request_id`, `before`, `after` |
| `grenada-wp-control/redirect-delete` | `id`: integer, minimum 1, required. Plus the guard fields. | Same as redirect-update. Marked `destructive`. |

## Two calls: dry run, then confirm

1. Call with `dry_run: true`. The response has the redirect's `state_hash` and its `before` state.
2. Call with `confirm: true` and that `expected_state_hash`. If the redirect changed in between, the call fails with `wpcmcp_edit_conflict` (409) and nothing is written.

The hash covers one redirect, not the whole list, so take a fresh one for each redirect.

## State

`before`, `after` and `state_hash` describe one redirect: `exists`, `id`, `url`, `target_url`, `title`, `status`, `match_type`, `action_type`, `action_code`, `group_id`, `position`, `regex`, `flag_trailing`, `flag_case`, `flag_query` and `log_exclude`.

`exists` is false when the redirect is not in Redirection, for example after a delete. Hits and last access are left out, because they change on every visit and would make every write look stale.

## Update

- Only the fields you pass change. Everything else is kept, including the hit count.
- `source` is checked with the redirect's regex flag. A plain source must start with a single `/`. A regex must compile.
- `target` must be a path or an http or https URL.
- The duplicate check runs only when the source changes, and it skips the redirect itself. Changing only `enabled` is never refused as a duplicate of itself.
- The loop check runs when the result is enabled and the source, target or enabled state changed. Disabling a rule is never refused for a loop.
- Redirection's update route ignores the status, so `enabled` is sent through its bulk enable and disable routes. When other fields change in the same call, a rule is disabled before they are stored and enabled after.
- After the write, the rule is read back and compared with what was sent. A source may be stored URL-decoded. A source that Redirection stores as a different URL, such as `/a%2520b`, fails and is rolled back. The ID is not compared. If the two differ, the redirect is restored to its state before the write, under the same ID.

## Delete

- Sends one bulk delete for the ID. Then it confirms that the rule is gone and that every other rule is still there.
- If the check fails and the rule is gone, it is recreated from the state read before the delete. The new rule has a new ID, and `restore_info.id_changes` maps the old ID to the new one.
- The recreated rule keeps its title, status, position, flags, logging option and hit count. Its last access time is lost, because the list gives only a formatted date.
- If the recreated rule does not match the old one, it is left in place and not deleted again. `restore_info.restore_error.redirect_id` gives its ID so that a person can check it.

## Errors

| Code | Status | When |
|---|---|---|
| `wpcmcp_redirection_unavailable` | 503 | Redirection is not active. Same error as redirect-list. |
| `wpcmcp_redirect_no_changes` | 400 | redirect-update was called with none of `source`, `target`, `code` or `enabled` |
| `wpcmcp_redirect_not_found` | 404 | No redirect has this ID |
| `wpcmcp_redirect_unsupported` | 422 | The redirect is conditional (`match_type` or `action_type` is not `url`) |
| `wpcmcp_redirect_invalid_source` | 400 | The source is not a valid path or regex |
| `wpcmcp_redirect_invalid_target` | 400 | The target is not a path or an http or https URL |
| `wpcmcp_redirect_duplicate` | 409 | The new source would duplicate another rule. Data has `existing_id` and `existing_status`. |
| `wpcmcp_redirect_loop` | 409 | The enabled rule would form a loop. Data has `cycle_path`. |
| `wpcmcp_redirection_unexpected_schema` | 502 | The redirect list could not be read as expected |
| `wpcmcp_edit_conflict` | 409 | `expected_state_hash` does not match the current state |
| `wpcmcp_confirmation_required`, `wpcmcp_state_hash_required` | 400 | `confirm` or `expected_state_hash` is missing |
| `wpcmcp_write_failed` | 500 | The write or its check failed. Data has `cause`, `rolled_back`, `checkpoint_id`, `audit_request_id`, and `restore_info` when a restore ran. |
| `ability_invalid_input`, `ability_invalid_permissions` | from the Abilities API | Input outside the schema, or a missing capability |

`rolled_back` is true only when the rule is back as it was and every other rule is still there.

Causes inside `wpcmcp_write_failed`:

- `wpcmcp_redirect_delete_failed` (502): Redirection did not remove the rule.
- `wpcmcp_redirect_verification_failed` (500): the stored rule does not match what was sent, or another rule is missing after a delete.
- Errors from Redirection's REST API pass through with Redirection's own code.

`restore_info` is present only when a restore ran:

- `id_changes`: the old ID mapped to the new one, for a recreated rule. Empty when nothing was created.
- `restore_error` (only when a restore step failed): `code`, `message`, and `redirect_id` (0 when no rule was created). A restore step fails when the recreate call fails, when the recreated rule does not match, when the rollback request fails, or when the read before the rollback fails.

## Behaviour on a real site

None of this has been run against a real Redirection install. The module and the fake in its test were compared with the source of Redirection 5.10.1. The status and position rules below are the same in 5.3.10 and 5.5.2.

- Update is `POST /redirection/v1/redirect/{id}`. It answers with `item`, not with the list that the documentation describes. The module relies on neither, and reads the rule back with the list.
- Update never changes the status. It keeps the hit count, and it drops `match_data.options` when they are not sent.
- Create reads `position` 0 as "last in the group". A recreated rule that was at position 0 is moved back with an update.
- Create accepts `hits`, which is how a recreated rule keeps its count.
- Delete is `POST /redirection/v1/bulk/redirect/delete` with `items`. Enable and disable use the same form.
- The documentation does not describe `match_data.source.flag_*` or `action_data.url`. The source uses these names in requests and in the list.

## Limits

- Only plain URL redirects are handled: `match_type` and `action_type` are both `url`, with or without the regex flag.
- A recreated rule gets a new ID and has no last access time.
- When a flag is missing from the list response, the module uses the defaults that redirect-create uses: `flag_trailing` true, `flag_case` false, `flag_query` exact.
- The duplicate and loop checks are the ones in `WPCMCP_Redirect_Support`, and they share its limits.
- A failed restore can leave the change in place. The response then has `rolled_back: false` and `restore_info.restore_error`.

## Tests

`tests/acceptance/R01-redirect-manage-test.php` runs 67 checks against the in-memory WordPress stubs in `tests/lib/wp-stubs.php`, and an in-file fake of Redirection's REST routes that follows the 5.10.1 source. Those checks show the module's logic. They do not run WordPress or Redirection.
