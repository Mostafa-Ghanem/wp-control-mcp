# rollback

Restores one WordPress revision or a saved checkpoint. Both abilities are guarded writes: call with `dry_run: true`, then pass the returned `state_hash` with `confirm: true`. Each applied restore first creates a checkpoint of the current state, so the restore itself can be undone.

## `revision-restore`

Input: `post_id`, `revision_id`, and the guard fields. The revision must belong to the editable post, page or custom post and revisions must be enabled for its type. `wp_restore_post_revision()` restores the fields WordPress has stored in that revision. The response includes `not_restored`: `terms`, `thumbnail`, `SEO meta`, and `comments`.

For an Elementor page, the selected revision must also have `_elementor_data`. The ability parses that saved revision data, saves it through the Elementor document, and regenerates the page CSS. The checkpoint created before the write includes the full Elementor document data, so `checkpoint-restore` can undo the revision restore.

## `checkpoint-restore`

Input: `checkpoint_id`, the exact `resource_type` and `resource_id` stored with it, and the guard fields. Supported resources are:

- `content`: a `wpcmcp_state_cp` content state, including the checkpoints created by `revision-restore`.
- `menu`: a `wpcmcp_state_cp` menu state. It uses the menu restorer registered by the menus module.
- `page` or `media`: a `wpcmcp_state_cp` state or a legacy `wpcmcp_content_cp` checkpoint.
- `elementor`: a `wpcmcp_state_cp` Elementor state or a legacy `wpcmcp_checkpoint` Elementor checkpoint.

The checkpoint must belong to the supplied resource. Corrupt, missing, mismatched and unsupported checkpoints are refused before any content is changed. External bridge checkpoints are refused with `wpcmcp_external_checkpoint_unsupported`: their state checkpoint does not store the original arguments needed by the bridge restore callback.

## Errors

| Code | Meaning |
|---|---|
| `wpcmcp_revision_parent_not_found` | The post that owned the revision has been deleted. |
| `wpcmcp_revision_not_found` | The revision is missing, belongs to another post, or revisions are disabled. |
| `wpcmcp_revision_elementor_data_missing`, `wpcmcp_revision_elementor_data_corrupt` | The Elementor revision has no usable document data. |
| `wpcmcp_checkpoint_not_found`, `wpcmcp_state_checkpoint_corrupt`, `wpcmcp_content_checkpoint_corrupt`, `wpcmcp_checkpoint_corrupt` | The checkpoint is missing or its stored data is invalid. |
| `wpcmcp_state_checkpoint_mismatch`, `wpcmcp_content_checkpoint_mismatch`, `wpcmcp_checkpoint_resource_mismatch` | The checkpoint does not belong to the supplied resource. |
| `wpcmcp_checkpoint_type_unsupported`, `wpcmcp_checkpoint_not_restorable`, `wpcmcp_checkpoint_restorer_missing`, `wpcmcp_external_checkpoint_unsupported` | No supported restorer can safely apply this checkpoint. |
| `wpcmcp_confirmation_required`, `wpcmcp_state_hash_required`, `wpcmcp_edit_conflict`, `wpcmcp_checkpoint_failed`, `wpcmcp_write_failed` | Shared guarded write errors; see `docs/project-map.md`. |

## Official WordPress references

[`wp_restore_post_revision()`](https://developer.wordpress.org/reference/functions/wp_restore_post_revision/) copies the fields returned by WordPress's revision field list, updates the parent post, and fires `wp_restore_post_revision`. [`wp_get_post_revisions()`](https://developer.wordpress.org/reference/functions/wp_get_post_revisions/) returns revision objects or IDs for the selected post. These behaviors match this task; the explicit list of fields not restored is included above and in the ability response.
