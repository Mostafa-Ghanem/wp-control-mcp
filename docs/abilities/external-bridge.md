# External ability bridge

The external bridge lets the meta-tools call exact WordPress Abilities API names listed in a local provider profile. A provider is disabled by default. An administrator can enable an installed provider from **Settings → External Ability Profiles**; the form requires an administrator capability and a nonce. The option is `wpcmcp_external_profiles` and defaults to an empty list.

M02 ships the `core` profile with these read abilities:

- `core/get-site-info`
- `core/content-query`
- `core/users-query`

The bridge checks that the exact ability is registered, the provider is enabled, and the exact name appears in its profile. Other registered abilities from the same provider remain unavailable. The profile's mode controls discovery and batching; the bridged plugin's annotations do not override it. The bridge still calls the original ability, so its input validation and permission callback remain in force.

Each provider file under `modules/external-bridge/profiles/` returns a map from full ability name to an entry with `mode`, `note`, `state`, and `restore`. `state` and `restore` are both `null` for non-reversible writes. When both are callables, `state( $arguments )` returns an array snapshot and `restore( $before, $arguments )` restores it; the write runs through `WPCMCP_Guard` and creates a checkpoint. `note`, `state` and `restore` may be left out. An entry with only one of the two callbacks, or with a callback that does not exist, hides the ability.

A provider is a profile file, not a namespace. `woocommerce.php` and `woocommerce-sensitive.php` can both hold `woocommerce/*` names and are enabled separately. If two enabled files name the same ability, the stricter mode wins.

`state` and `restore` get the input after WordPress applied its defaults. The checkpoint stores only what `state` returns, so include the IDs that a later restore needs. `before` and `after` are sent to the client: never put secrets in the state.

## Restorable checkpoints, guardrail targets and result checks

A write entry with `state` and `restore` may also hold:

| Key | Contract |
|---|---|
| `resource` | `fn( $input )` returning `array( 'type' => …, 'id' => … )` or `WP_Error`. The checkpoint is kept under that type and ID, so `checkpoint-restore` can restore it and each resource keeps its own newest 10. The type needs a registered restorer with `read`, `restore` and `public`, otherwise the write is refused before anything runs. `before` and `after` in the answer are the restorer's `public` view, and its `same` callback judges a rollback. |
| `targets` | `fn( $input )` in the format of `wpcmcp_guardrail_targets`. The bridge adds it to that filter for every installed profile, enabled or not. `null` means unknown, and a guardrail then refuses. |
| `verify` | `fn( $result, $before, $after, $input )` returning `true` or `WP_Error`. An error restores the state. `operation_errors` in its error data reaches the client. |

`targets` also works on an entry without `state`. An uncallable key, or `resource` or `verify` without `state` and `restore`, hides the ability. An entry without these keys behaves and answers as before.

## Elementor V4 editing (profile `elementor`)

| Ability | Mode |
|---|---|
| `elementor/list-widget-schemas`, `elementor/get-widget-schemas` | read |
| `elementor/build-composition`, `elementor/manage-elements` | write, restorable |
| `elementor/manage-site-parts` | write, see [theme-builder.md](theme-builder.md) |

**These four V4 names and their input and output shapes are verified from the Elementor 4.4.4 source only. Live verification on 4.4.4 is still pending**; the staging site runs Elementor 4.1.4, and H02 has not run there. A name that the site does not register stays hidden.

Both writes need the `elementor-document` module, a `post_id` of a page or `elementor_library` post, and these rules:

- The post is a **draft**. On a published page Elementor stages the change in an autosave, which the other Elementor tools then refuse. The kit (global styles) is refused, also as a draft.
- The document is built with Elementor, not locked and without newer staged changes (as for any Elementor document state).
- Element types are `e-*` names without `html`, `shortcode`, `script`, `form`, `code`, `embed`, `component`, `template`, `input`, `textarea`, `select`, `checkbox`, `radio` or `submit` in them, or a type that `WPCMCP_Elementor_Policy` allows. So many V3 and Pro widgets are refused, also ones that Elementor itself would accept.
- `manage-elements` may delete or move any element, but updates or duplicates only the allowed types, including everything inside a duplicated element.
- Text may hold simple inline markup. Other tags, event handlers, script or data URLs, registered shortcodes, dynamic tags and custom attributes are refused. `xml_structure` may hold no comments, CDATA or declarations.
- The native `dry_run` of `build-composition` is refused: the guarded write would report it as applied and use up a checkpoint.

The checkpoint holds the whole document. After the write the bridge compares it with that state. A failed operation in `manage-elements`, a staged save, a change of status, title or page settings, or a change or loss of an element that was not asked for restores the document and returns `wpcmcp_write_failed`. The last case covers Elementor's save filter for users without `unfiltered_html`. Because one failed operation fails the whole call, nothing of it is kept. Operations are judged in order: a move counts for a later `duplicate` or `delete`.

Elementor's own revision (`undo_revision_id` in `result`) is not used for the rollback.

For a bridged write or danger ability, the client puts `confirm: true` at the call level, beside `arguments`:

```json
{
  "name": "provider/update-item",
  "arguments": { "id": 12, "title": "Updated title" },
  "confirm": true
}
```

The input and the ability's own permission are checked before the state is read. A refused call touches nothing, returns `ability_invalid_permissions` and is audited as `denied`.

The bridge audits non-reversible writes as `started` and then `success` or `failed`. Reversible writes use the guard's success or rollback audit after the initial `started` entry. Non-reversible write results include `reversible: false`; guarded results include `reversible: true` and the guard's checkpoint and state details. A `danger` tool must be the only call in its batch.

M02 does not install Elementor or WooCommerce profiles; those profiles belong to T01 and WC1.

## Abilities whose permission depends on their arguments

`tools-search` and `tools-get-schemas` ask the permission callback without real arguments. An ability that checks an object ID then answers no for everyone and is hidden, although `tools-execute` would accept it. Set `'permission_needs_input' => true` in its profile entry to list it without asking. Only the exact value `true` counts, and the default stays hidden.

The flag shows the name, description and schemas to every user of the meta-tools, also to one who may not use the ability. It changes nothing in `tools-execute`, which always checks the permission with the real arguments. Use it only after reading the permission callback. By their source, `woocommerce/product-update`, `product-term-update` and `product-review-reply` need it. No profile shipped by M02 does.

## Limits

- `core/get-site-info` needs `manage_options` in WordPress, and the MCP service role does not have it. The service user therefore does not see that ability and gets `ability_invalid_permissions` when calling it.
- `core/content-query` and `core/users-query` exist from WordPress 7.2.
- Without `resource`, a checkpoint is kept per ability name, not per object, and only the newest 10 are kept. `reversible: true` then means only that a failed write is rolled back; the checkpoint cannot be restored later.
- A non-reversible write that returns an error may still have changed something.
