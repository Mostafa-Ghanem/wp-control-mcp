# WooCommerce sensitive abilities

The `woocommerce-sensitive` provider is a separate administrator opt-in from WC1's `woocommerce` provider. It exposes only the four read queries and nine danger actions in the profile. WooCommerce must register each exact ability name; an absent ability is not listed.

## Access and auditing

The four queries return order or customer data and are audited on every execution. If the audit entry of a successful query cannot be written, the data is not returned. A refused permission is audited once, as `denied`. Audit records retain hashes of input and output rather than their content. The original WooCommerce permission callback still decides whether a call is allowed. `permission_needs_input` only lets abilities with object-specific permission checks appear in discovery.

Every action is mode `danger`, so it requires the meta-tools call-level `confirm: true` and must be the only item in its batch. Both success results and action errors include `reversible: false`. The profile adds a second, effect-specific confirmation field:

| Ability | Additional confirmation |
| --- | --- |
| `order-create` | `confirm_customer_id`, equal to the customer ID or `guest` |
| `order-update`, `order-update-status`, `order-add-note` | `confirm_order_number`, equal to the current order number |
| `order-add-note` with `customer_note: true` | also `confirm_email_address`, because WooCommerce emails the note |
| `order-send-email` | `confirm_email_address`, equal to the current billing email address |
| `order-refund-create` | `confirm_order_number` and `confirm_amount`, equal to the order number and exact amount |
| `payment-gateway-update` | `confirm_gateway_id`, equal to the gateway ID |
| `settings-update` | `confirm_group_id`, equal to the `group` field |
| `customer-update` | `confirm_customer_id`, equal to the customer ID |

The profile's extra fields are published in `tools-get-schemas`, validated before execution, and removed before the original WooCommerce ability receives its input. `order-update-status` also accepts `dry_run: true` (still with `confirm: true`, like every danger call); its preview compares the requested status to the current order and reports whether a standard WooCommerce status may send an email without calling the status ability. Extension-specific status email behavior cannot be inferred by this preview.

## Refunds

An omitted `refund_payment` is explicitly sent as `false`, which keeps the request in record-only mode; `refund_payment: true` asks the payment gateway to return money. `amount` is always required here, also together with `line_items`, because the confirmation repeats it. The amount and `confirm_amount` must be the same number before any rounding.

The profile reads the order through `wc_get_order()` and checks `get_remaining_refund_amount()` immediately before the claim and the ability call. It refuses an order and amount that match a refund of the last ten minutes, or a claim made in that time. Claims are hashed entries in the option `wpcmcp_wc2_refund_claims`. A named database lock (`GET_LOCK`) guards reading and saving them, so only one of two simultaneous requests gets the claim. (`add_option()` alone cannot do this: on a race it overwrites the row and returns true.) If the lock or the save fails, the refund is refused. Each new claim removes the expired ones.

`allow_repeat: true` skips only the duplicate check, and starts a new ten minutes. WooCommerce 11.4.0 has its own duplicate check for the same time: a second identical refund also needs its `allow_duplicate_of` field, set to the ID of the first refund.

The claim stays after an error, also after a definite refusal, which favors avoiding a duplicate payment over a fast retry.

A refund error that is not a clear refusal (a gateway error, an exception, an invalid answer, an incomplete or lost refund) has `outcome: "unknown"` and `retry: false` in its data and says so in its message. The bridge never retries. Clear refusals are HTTP status 4xx errors and WooCommerce's failed lock.

Changing an order to the status `refunded` makes WooCommerce record a refund of the whole remaining amount. `order-update-status` therefore refuses that status while an amount is left; use `order-refund-create`.

## WooCommerce and HPOS assumptions

Order reads and refund checks use WooCommerce CRUD/query APIs. No order data is read from `wp_posts` or `wp_postmeta`, so the code path is compatible with HPOS when the registered WooCommerce ability uses those APIs. This acceptance suite only uses in-memory stubs, with the input fields of the WooCommerce 11.4.0 source; no WooCommerce site or gateway was available for a real-site check.

The coordinator specified WooCommerce 9.x for the compatibility target. WC1 documents its native ability names as WooCommerce 11.4.0 names, and the official abilities catalog describes a developer preview whose names and schemas may change. This profile therefore stays hidden unless a store registers the requested names; availability on WooCommerce 9.x has not been verified.

## Sources and differences

- [WooCommerce abilities](https://developer.woocommerce.com/docs/features/mcp/abilities/) lists order, refund, customer, payment-gateway and settings abilities, says the connected user's permissions are checked, and warns that the ability catalog and annotations can change.
- [HPOS extension recipe book](https://developer.woocommerce.com/docs/features/orders/high-performance-order-storage/recipe-book/) recommends WooCommerce order CRUD APIs such as `wc_get_order()` for compatibility with both legacy order storage and HPOS.
- The official pages do not specify WC2's repeated effect confirmations, ten-minute duplicate rule, `allow_repeat`, dry-run preview, or non-retry behavior. Those are local profile safeguards.
