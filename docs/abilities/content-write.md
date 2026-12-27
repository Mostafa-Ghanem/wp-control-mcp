# content-write

Creates, updates, publishes, trashes and restores posts and custom post types. Pages are refused with `wpcmcp_use_page_tools`; use the page abilities. Nothing here deletes an item permanently, except that a failed `content-create` removes the draft it just made.

Every write needs `confirm: true` and `expected_state_hash`. Take the hash from `content-get`, or from a `dry_run` of the same ability (for `content-create` only from `dry_run`). See "Writes" in `docs/project-map.md` for the order of checks and the shared error codes.

| Ability | Input | Needs, besides `edit_post` |
|---|---|---|
| `content-create` | `post_type`, `title`, optional fields below | `create_posts` of the type |
| `content-update` | `post_id`, one or more fields below | |
| `content-set-status` | `post_id`, `status`, `date` (only with `future`) | `publish_posts` of the type for `publish`, `private`, `future` |
| `content-trash` | `post_id` | `delete_post` |
| `content-restore` | `post_id` | `delete_post` |

Fields: `title`, `content`, `excerpt`, `slug`, `parent_id`, `template`, `featured_media_id`, `terms` (taxonomy => list of term IDs; replaces the terms of each taxonomy given). A field that is left out does not change.

The answer has `applied`, `dry_run`, `state_hash`, `checkpoint_id`, `audit_request_id`, `before`, `after`, `post_id` and `content_filtered`. `content-set-status` adds `password_removed`.

## Behaviour to know

- **Create** always makes a draft. `status` is not in the schema. Its state is the list of IDs with the same type and title, so sending the same create twice gives `wpcmcp_edit_conflict`.
- **Filtered text.** Without `unfiltered_html`, WordPress removes some markup from new text. The write succeeds and `content_filtered` is true. Title, content and excerpt that were not sent are written back exactly as stored; a normal WordPress save would filter those too and strip an administrator's embeds.
- **Slugs.** WordPress cleans a slug and may add a number. Read the stored one in `after.slug`.
- **Schedule.** `date` is `YYYY-MM-DD HH:MM:SS` in the site timezone, at least two minutes ahead.
- **Publish** on an item dated in the future publishes it now, with the present date. WordPress alone would schedule it.
- **Private removes the post password**, because WordPress does. `password_removed` says so, also in a dry run. No checkpoint holds the password, so a later rollback cannot bring it back.
- **Trash** is refused when `EMPTY_TRASH_DAYS` is 0, because WordPress would delete the item for good.
- **Restore** gives a draft, as WordPress does since 5.6. If the site filters `wp_untrash_post_status` to the old status, a public status is used only when the user has `publish_posts`.
- Items in Trash cannot be updated or given a status. Restore them first.
- **Older page tools.** `wordpress-update-page` also refuses `content` on pages with `_elementor_data` (`wpcmcp_use_elementor_tools`, 409), and both `wordpress-update-page` and `wordpress-publish-page` refuse active post locks (`wpcmcp_content_locked`, 409).

## What the service role gets

This module adds `publish_posts`, `delete_posts`, `delete_others_posts`, `delete_published_posts` and `delete_private_posts` to the service role. The abilities here never delete an existing item for good. The capabilities themselves are wider than the abilities: WordPress also uses them for media and for every custom type with the `post` capability type, and its own REST API (`DELETE /wp/v2/posts/<id>?force=true`) deletes for good with them. Keep the credentials of the service user as safe as those of an editor. A custom type with its own capabilities is not covered until the site grants them.

## Errors

| Code | Status | Meaning |
|---|---|---|
| `wpcmcp_content_not_found` | 404 | no such item, or an internal type |
| `wpcmcp_post_type_not_allowed` | 403 | create: unknown or internal type |
| `wpcmcp_forbidden`, `wpcmcp_publish_forbidden`, `wpcmcp_content_delete_forbidden`, `wpcmcp_terms_forbidden`, `wpcmcp_parent_forbidden` | 403 | a capability is missing |
| `wpcmcp_use_page_tools`, `wpcmcp_use_elementor_tools` | 409 | a page, or `content` for an item built with Elementor |
| `wpcmcp_content_trashed`, `wpcmcp_content_already_trashed`, `wpcmcp_content_not_trashed`, `wpcmcp_trash_disabled` | 409 | wrong state for this ability |
| `wpcmcp_title_required`, `wpcmcp_content_update_empty`, `wpcmcp_content_date_invalid`, `wpcmcp_content_status_invalid`, `wpcmcp_parent_not_found`, `wpcmcp_parent_cycle`, `wpcmcp_invalid_template`, `wpcmcp_featured_media_invalid`, `wpcmcp_content_taxonomy_invalid`, `wpcmcp_term_not_found` | 400 | bad input; nothing was written |

## Rollback

A failed write restores title, content, excerpt, slug, status, dates, parent, template, thumbnail, terms, WordPress's Trash notes and the comments that Trash hid. `modified_gmt` always changes.

`content_state()` has no local date and no password. The write keeps both in memory for the length of the request, so its own rollback is exact, also for a draft that never had a date (GMT date `0000-00-00 00:00:00`).

For V02: checkpoints have `resource_type` `content` and the post ID as `resource_id`. `WPCMCP_Content_Write::restore_state( $id, $state )` and `same_state( $now, $state )` work on a stored checkpoint; the local date is then worked out from the GMT date. Checkpoints of `content-create` have the type `content-create` and hold only a list of IDs, so they cannot be restored.
