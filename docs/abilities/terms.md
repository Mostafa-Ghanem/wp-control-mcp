# terms

Lists taxonomies and terms, creates a term, and sets the terms of one content item. Module `wp-control-mcp/modules/terms/`, class `WPCMCP_Terms`, task C03. It uses `WPCMCP_Content_Read` (C01) to decide which content types and items are served, and for the state that `content-set-terms` checks, so `content-read` must be loaded with it.

## Abilities

All four need `edit_posts`, and are reached through the meta endpoint (see `docs/project-map.md`).

| Ability | Mode | Input | Output |
|---|---|---|---|
| `grenada-wp-control/taxonomy-list` | read | none | `items`: `name`, `label`, `hierarchical`, `object_types`, `can_assign`, `can_manage` |
| `grenada-wp-control/term-list` | read | `taxonomy` (required); `search`; `page` (default 1); `per_page` (default 20, at most 100) | `items`: `id`, `name`, `slug`, `parent_id`, `count`; `total`, `page`, `per_page` |
| `grenada-wp-control/term-create` | write | `taxonomy`, `name` (required); `slug`; `confirm`, `dry_run`, `expected_state_hash` | the guard's result (`applied`, `dry_run`, `state_hash`, `checkpoint_id`, `audit_request_id`, `before`, `after`) and `term_id` |
| `grenada-wp-control/content-set-terms` | write | `post_id`, `taxonomy`, `term_ids`, `mode` (all required); `confirm`, `dry_run`, `expected_state_hash` | the guard's result; `before` and `after` are content states |

`mode` is `replace` (`term_ids` becomes the complete list for that taxonomy) or `add` (`term_ids` is added to the terms the item already has). It is required, so a call cannot remove terms by leaving it out. An empty `term_ids` in replace mode removes every term of that taxonomy.

## Which taxonomies appear

- **Served.** A taxonomy is served when it has `show_ui` or is `public`, its name does not start with `wp_` or `wpcmcp_`, and at least one of its object types is a content type that `content-read` serves.
- **Listed.** `taxonomy-list` lists served taxonomies the user can assign (`assign_terms`) or manage (`manage_terms`). `object_types` names only the served content types. `can_assign` and `can_manage` say which of the two the user holds.
- **Used.** `term-list` needs assign or manage. `term-create` needs manage. `content-set-terms` needs assign, `assign_term` on each ID it is given (the check the REST API makes), and `edit_post` on the item. The taxonomy must be attached to the item's content type.

## Writes

- **`term-create`** refuses a name or slug that is already in use, before the guard runs, and the error data holds `existing_term_id`. Otherwise it goes through the guard. Its state is the name, the slug and the ID of any term that matches, so `expected_state_hash` must come from a `dry_run` call with the same input.
- **Stored name and slug.** WordPress filters a term name before it stores it: tags are removed and `&` becomes `&amp;`. `before.name` (also in a dry run) is the name as WordPress will store it. `after.name` and `after.slug` are read back from the stored term, so use those. A backslash in a name is kept.
- **What counts as in use.** The stored form of the name is compared without case, in the whole taxonomy. Without `slug`, the slug WordPress would make from the name counts too, so `C++` is refused when a term has the slug `c`; send your own `slug` to create it. WordPress itself would allow the same name under another parent, and would number a slug that is taken. This module refuses both and returns the ID.
- **`content-set-terms`** uses `WPCMCP_Content_Read::content_state()` as its state. Its `same` callback ignores `modified_gmt`, because restoring terms can leave that field changed. Verification compares the term IDs of the taxonomy with the IDs that were requested. Restore sets the earlier IDs back.
- **Term IDs are integers.** The schema refuses a numeric string. WordPress would look a string up as a name or slug and create a new term with that name if nothing matched.
- **Wrong taxonomy.** An ID that is not a term of the given taxonomy is refused with `wpcmcp_term_not_found`, whether it does not exist or belongs to another taxonomy. The module checks this itself, not only through `get_term()`.
- Repeated IDs are sent once.

## Categories and the service role

`term-create` needs the `manage_terms` capability of the taxonomy. For categories that is `manage_categories`, which the service role (`grenada_mcp_service`) does not have, so creating a category is refused. The service role does not have the `manage_*` capabilities of the built-in tags either. As shipped, `term-create` therefore works only for a custom taxonomy whose manage capability has been granted to the role.

## Terms are never deleted

This module has no term delete or merge. If `term-create` fails after WordPress has created the term, the term stays. The error reports it as `restore_info.created_term_id`, and `rolled_back` is `false`. If a hook of another plugin fails before WordPress returns the ID, the term is looked up by name and reported as `restore_info.existing_term_id`.

## Errors

| Code | Status | When |
|---|---|---|
| `wpcmcp_taxonomy_not_allowed` | 403 | the taxonomy is unknown, internal, or not served. A taxonomy the user cannot use is reported the same way |
| `wpcmcp_forbidden` | 403 | the user lacks `manage_terms` (create), `assign_terms` or `assign_term` on a given ID (set), either one (list), or `edit_post` on the item |
| `wpcmcp_content_not_found` | 404 | `content-set-terms` for a missing item, or for an item of a type that is not served. Both give the same reply |
| `wpcmcp_taxonomy_not_attached` | 400 | the taxonomy is not used by the item's content type |
| `wpcmcp_term_not_found` | 404 | a term ID is not a term of this taxonomy |
| `wpcmcp_term_exists` | 409 | the name or slug is in use; `existing_term_id` is in the data |
| `wpcmcp_term_name_required` | 400 | the name is blank after trimming |
| `wpcmcp_mode_invalid` | 400 | `mode` is neither `replace` nor `add` (WordPress refuses it first, from the schema) |
| `wpcmcp_terms_unavailable` | 500 | `term-list` could not read the terms |
| `wpcmcp_confirmation_required`, `wpcmcp_state_hash_required` | 400 | the guard: `confirm` is not true, or the hash is missing |
| `wpcmcp_edit_conflict` | 409 | the guard: the state changed after it was read; `current_state_hash` is in the data |
| `wpcmcp_write_failed` | 500 | the guard: the write failed. `cause` is `wpcmcp_term_insert_failed` or `wpcmcp_term_missing` for term-create, and `wpcmcp_terms_write_failed` or `wpcmcp_terms_mismatch` for content-set-terms. `rolled_back` says whether the earlier state was restored |
| `ability_invalid_input` | 400 | input does not match the schema (from WordPress) |
| `ability_invalid_permissions` | — | the user lacks `edit_posts` (from WordPress) |

## Not done

- No term delete, no merge, no description, and no parent for a new term. `term-create` makes a top-level term.

## Tests

- `bash tests/acceptance/run.sh C03`: 73 checks on the in-memory WordPress stubs. The stubs do not define the taxonomy and term functions, so `tests/acceptance/C03-terms-test.php` defines them. They follow WordPress where the module depends on it.
- `bash tests/verify.sh`: `F02-manifest-test.php` checks that the four ability names match `tests/manifest/terms.txt`.

The stub tests show the logic. They do not show behaviour on a real WordPress site, and they were run on PHP 8.4 only.
