# rollback

Restores one WordPress revision or a saved checkpoint. Both abilities are guarded writes: call with `dry_run: true`, then pass the returned `state_hash` with `confirm: true`. Each applied restore first creates a checkpoint of the current state, so the restore itself can be undone.

## `revision-restore`

Input: `post_id`, `revision_id`, and the guard fields. The revision must belong to the editable post, page or custom post and revisions must be enabled for its type. `wp_restore_post_revision()` restores the fields WordPress has stored in that revision. The response includes `not_restored`: `terms`, `thumbnail`, `SEO meta`, and `comments` (`thumbnail` is left out when Elementor changed it from the revision).

- Text goes back exactly as it is stored in the revision, also when the user has no `unfiltered_html`. The client never sends text.
- Meta that WordPress keeps with revisions, such as footnotes, is restored and is part of the checkpoint.
- During the write no revision of this post is pruned, so the oldest one can be restored on a site that limits revisions.
- Content in Trash is refused: restore it first.

For an Elementor page, the selected revision must also have `_elementor_data`. The ability parses that saved revision data, saves it through the Elementor document, restores the page settings, and regenerates the page CSS. The checkpoint created before the write includes the Elementor elements and page settings, so `checkpoint-restore` can undo the revision restore.

## `checkpoint-restore`

Input: `checkpoint_id`, optional `resource_type` and `resource_id`, and the guard fields. When `resource_type` or `resource_id` is omitted, it is read from the checkpoint record and returned in the dry run and confirm responses. When supplied by the caller, it must still match the stored record exactly. Supported resources are:

- `content`: a `wpcmcp_state_cp` content state, including the checkpoints created by `revision-restore`.
- `menu`: a `wpcmcp_state_cp` menu state. It uses the menu restorer registered by the menus module.
- `page` or `media`: a `wpcmcp_state_cp` state or a legacy `wpcmcp_content_cp` checkpoint.
- `elementor`: a `wpcmcp_state_cp` Elementor state or a legacy `wpcmcp_checkpoint` Elementor checkpoint, for both `page` and `elementor_library` posts (requiring `edit_post` on the object). The exact saved tree is written back even when a save hook of another plugin throws.

Any other type works when its module registers a restorer on `wpcmcp_checkpoint_restorers`. A restorer may provide an optional `public` callback (`fn( $state )`) to shape `before` and `after` for the client. It may also provide an optional `verify` callback (`fn( $after, $checkpoint_state, $before )`) that decides whether the restore worked, for a type whose restore leaves some fields as they are now. Without it, `same( $after, $checkpoint_state )` decides. A rollback always uses `same`. For any type outside the built-in set (`content`, `menu`, `page`, `media`, `elementor`, `contact-form-7-form`) without a `public` callback, `before` and `after` return only `array( 'state_hash' => ... )`.

The answer has `not_restored`, the list of what this checkpoint does not hold, and `restore_info`, facts from the restorer. For a menu these are `id_changes` (deleted items come back with a new ID) and `status_unknown`. Elementor data and revisioned meta are never returned; `before` and `after` hold `elementor_hash` and `revision_meta_hash` instead (unless overridden by a restorer `public` callback). The `state_hash` for these resources must come from `dry_run`.

When the array that a restorer's `restore` returns has `css_regenerated: true` or `cache_purge_suggested: "all"`, they become fields of the answer instead of part of `restore_info`. `elementor_kit` does this: its restore changes the whole site, so purge all page caches after it.

Permissions are always checked on the resolved target before any state, type, ID, or hash is returned to the caller.

The checkpoint to restore is kept while the present state is saved, also when it is the oldest of the 10 that are kept.

Permissions: the user must be able to edit the resource (`wpcmcp_manage_menus` for a menu). A restore that publishes content also needs the publish permission of its type, and one that moves it into or out of Trash needs `delete_post`.

A checkpoint never holds a password. A restore that would make password-protected content private is refused, because WordPress removes the password. If content lost its password in another way, restoring an older checkpoint brings it back **without** a password: check this before you restore a published state.

The checkpoint must belong to the supplied resource, and `resource_id` must be the plain ID. Corrupt, missing, mismatched and unsupported checkpoints are refused before any content is changed. External bridge checkpoints are refused with `wpcmcp_external_checkpoint_unsupported`: their state checkpoint does not store the original arguments needed by the bridge restore callback.

## Errors

| Code | Meaning |
|---|---|
| `wpcmcp_revision_parent_not_found` | The post that owned the revision has been deleted. |
| `wpcmcp_revision_not_found` | The revision is missing, belongs to another post, or revisions are disabled. |
| `wpcmcp_revision_elementor_data_missing`, `wpcmcp_revision_elementor_data_corrupt` | The Elementor revision has no usable document data. |
| `wpcmcp_revision_elementor_mismatch` | The revision was built with Elementor, but the content is not now. |
| `wpcmcp_content_trashed` | The content is in Trash. |
| `wpcmcp_publish_forbidden`, `wpcmcp_content_delete_forbidden` | The restore would publish the content, or move it into or out of Trash, and the user may not do that. |
| `wpcmcp_checkpoint_removes_password` | The restore would remove the password of the content. |
| `wpcmcp_checkpoint_resource_invalid` | `resource_id` is not a plain number. |
| `wpcmcp_checkpoint_not_found`, `wpcmcp_state_checkpoint_corrupt`, `wpcmcp_content_checkpoint_corrupt`, `wpcmcp_checkpoint_corrupt` | The checkpoint is missing or its stored data is invalid. |
| `wpcmcp_state_checkpoint_mismatch`, `wpcmcp_content_checkpoint_mismatch`, `wpcmcp_checkpoint_resource_mismatch` | The checkpoint does not belong to the supplied resource. |
| `wpcmcp_checkpoint_type_unsupported`, `wpcmcp_checkpoint_not_restorable`, `wpcmcp_checkpoint_restorer_missing`, `wpcmcp_external_checkpoint_unsupported` | No supported restorer can safely apply this checkpoint. |
| `wpcmcp_confirmation_required`, `wpcmcp_state_hash_required`, `wpcmcp_edit_conflict`, `wpcmcp_checkpoint_failed`, `wpcmcp_write_failed` | Shared guarded write errors; see `docs/project-map.md`. |

## Official WordPress references

[`wp_restore_post_revision()`](https://developer.wordpress.org/reference/functions/wp_restore_post_revision/) copies the fields returned by WordPress's revision field list, updates the parent post, and fires `wp_restore_post_revision`. [`wp_get_post_revisions()`](https://developer.wordpress.org/reference/functions/wp_get_post_revisions/) returns revision objects or IDs for the selected post. These behaviors match this task; the explicit list of fields not restored is included above and in the ability response.
