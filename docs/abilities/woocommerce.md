# WooCommerce abilities

The external bridge profile exposes twelve WooCommerce abilities from the 11.4.0 source: five read queries and seven writes. WooCommerce must be active and register the exact ability name. An administrator must also enable the separate `woocommerce` provider under **Settings → External Ability Profiles**. With WooCommerce inactive, the bridge has no WooCommerce tools to list.

WooCommerce describes its MCP implementation as a developer preview, and says names, schemas and integration details may change. The profile is an explicit allowlist, so a name missing from a store is not bridged. Check the store's registered abilities after a WooCommerce update.

## Profile

| Mode | Ability names |
| --- | --- |
| Read | `woocommerce/products-query`, `woocommerce/product-terms-query`, `woocommerce/product-attributes-query`, `woocommerce/product-reviews-query`, `woocommerce/coupons-query` |
| Write | `woocommerce/product-create`, `woocommerce/product-update`, `woocommerce/product-term-create`, `woocommerce/product-term-update`, `woocommerce/product-review-reply`, `woocommerce/coupon-create`, `woocommerce/coupon-update` |

Every write requires the bridge's strict `confirm: true` call-level field and is audited. Only `product-update` has a state and restorer. The other writes are non-reversible: a failed ability call can still have made a change.

`product-update` snapshots with `wc_get_product()` and uses WooCommerce getters and setters to restore the fields it can safely track. A price change snapshots both prices and both sale dates. A stock change snapshots stock management, quantity and status. A product update to dimensions, image galleries or category, tag and brand assignments snapshots the complete related getter group. Product type changes, variation edits, attributes, grouped-product membership, external-product links, extension fields and other fields outside the restore map are refused before WooCommerce runs. This keeps the bridge's rollback claim limited to fields it can restore.

## Permissions

The profile sets `permission_needs_input` to `true` for `product-update`, `product-term-create`, `product-term-update`, `product-terms-query`, `product-review-reply` and `coupon-update`. Their WooCommerce permission callbacks read IDs or a taxonomy from the input, so checking them with no arguments can hide a usable ability from discovery. The flag affects listing only. The bridge still checks each ability's original callback with the real input before execution.

## Scope

This profile has no order, customer, payment, setting, shipping, tax, delete or product-attribute-write abilities. WooCommerce's broader catalog includes abilities outside this profile, including `product-review-update`; their absence is intentional for this task.

## Sources and verification

- [WooCommerce MCP integration](https://developer.woocommerce.com/docs/features/mcp/)
- [WooCommerce abilities catalog](https://developer.woocommerce.com/docs/features/mcp/abilities/)
- [WooCommerce REST API documentation](https://woocommerce.github.io/woocommerce-rest-api-docs/)
- [WooCommerce 11.4.0 product update source](https://github.com/woocommerce/woocommerce/blob/11.4.0/plugins/woocommerce/src/Internal/Abilities/Domain/ProductUpdate.php)
- [WooCommerce 11.4.0 ability source directory](https://github.com/woocommerce/woocommerce/tree/11.4.0/plugins/woocommerce/src/Internal/Abilities/Domain)

The acceptance test uses WordPress and WooCommerce stubs modeled on WooCommerce 11.4.0. No real WooCommerce site was available for an end-to-end check.
