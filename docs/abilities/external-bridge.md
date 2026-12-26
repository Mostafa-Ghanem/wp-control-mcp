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
- A checkpoint is kept per ability name, not per object, and only the newest 10 are kept. `reversible: true` means that a failed write is rolled back. Restoring such a checkpoint later needs a restorer (V02).
- A non-reversible write that returns an error may still have changed something.
