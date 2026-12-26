# WooCommerce sensitive abilities

The `woocommerce-sensitive` provider is a separate administrator opt-in from WC1's `woocommerce` provider. It exposes only the four read queries and nine danger actions in the profile. WooCommerce must register each exact ability name; an absent ability is not listed.

## Access and auditing

The four queries return order or customer data and are audited on every execution. Audit records retain hashes of input and output rather than their content. The original WooCommerce permission callback still decides whether a call is allowed. `permission_needs_input` only lets abilities with object-specific permission checks appear in discovery.

Every action is mode `danger`, so it requires the meta-tools call-level `confirm: true` and must be the only item in its batch. Both success results and action errors include `reversible: false`. The profile adds a second, effect-specific confirmation field:

| Ability | Additional confirmation |
| --- | --- |
| `order-create` | `confirm_customer_id`, equal to the customer ID or `guest` |
| `order-update`, `order-update-status`, `order-add-note` | `confirm_order_number`, equal to the current order number |
| `order-send-email` | `confirm_email_address`, equal to the current billing email address |
| `order-refund-create` | `confirm_order_number` and `confirm_amount`, equal to the order number and exact amount |
| `payment-gateway-update` | `confirm_gateway_id`, equal to the gateway ID |
| `settings-update` | `confirm_group_id`, equal to the settings group ID |
| `customer-update` | `confirm_customer_id`, equal to the customer ID |

The profile's extra fields are published in `tools-get-schemas`, validated before execution, and removed before the original WooCommerce ability receives its input. `order-update-status` also accepts `dry_run: true`; its preview compares the requested status to the current order and reports whether a standard WooCommerce status may send an email without calling the status ability. Extension-specific status email behavior cannot be inferred by this preview.

## Refunds

An omitted `refund_payment` is explicitly sent as `false`, which keeps the request in record-only mode; `refund_payment: true` is passed to the WooCommerce ability to ask the payment gateway to return money. The profile reads the order through `wc_get_order()` and checks `get_remaining_refund_amount()` immediately before calling the ability. It also refuses a matching order and amount seen in a refund within the last ten minutes, or in a hashed WordPress option marker written before execution. The option insert is atomic, so two simultaneous first requests cannot both pass the duplicate check. `allow_repeat: true` bypasses that duplicate check only; the remaining amount and confirmation checks still apply.

The ten-minute marker is retained if execution times out or returns an uncertain failure. A bucketed option insert provides an atomic claim for concurrent requests in the same ten-minute window; the current and immediately preceding buckets are checked to cover the window boundary. This can also block a retry after a definite failure until the ten minutes expire, which favors avoiding a duplicate payment over fast retry. An unknown gateway result is returned as-is and this bridge never retries it. The profile does not expose gateway settings or secrets.

## WooCommerce and HPOS assumptions

Order reads and refund checks use WooCommerce CRUD/query APIs. No order data is read from `wp_posts` or `wp_postmeta`, so the code path is compatible with HPOS when the registered WooCommerce ability uses those APIs. This acceptance suite only uses in-memory stubs; no WooCommerce site or gateway was available for a real-site check.

The coordinator specified WooCommerce 9.x for the compatibility target. WC1 documents its native ability names as WooCommerce 11.4.0 names, and the official abilities catalog describes a developer preview whose names and schemas may change. This profile therefore stays hidden unless a store registers the requested names; availability on WooCommerce 9.x has not been verified.

## Sources and differences

- [WooCommerce abilities](https://developer.woocommerce.com/docs/features/mcp/abilities/) lists order, refund, customer, payment-gateway and settings abilities, says the connected user's permissions are checked, and warns that the ability catalog and annotations can change.
- [HPOS extension recipe book](https://developer.woocommerce.com/docs/features/orders/high-performance-order-storage/recipe-book/) recommends WooCommerce order CRUD APIs such as `wc_get_order()` for compatibility with both legacy order storage and HPOS.
- The official pages do not specify WC2's repeated effect confirmations, ten-minute duplicate rule, `allow_repeat`, dry-run preview, or non-retry behavior. Those are local profile safeguards.
