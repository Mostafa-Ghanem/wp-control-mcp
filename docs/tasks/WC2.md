# WC2: Orders, refunds and store settings

| Phase | Wave | Model | Needs first | Branch |
|---|---|---|---|---|
| 12 | 7 | GPT Luna (max) | WC1, B01 | `task/WC2` |

> **Sensitive: payments.** Claude Opus reviews every line before the merge. If a rule here cannot be met, stop and ask; do not weaken it.

## Goal

The WooCommerce actions that move money or reach customers.

Read `docs/project-map.md` first. It has the module format, the guarded write, the test helpers and the working rules.

## Do

- Add as `read`: `orders-query`, `order-notes-query`, `order-refunds-query`, `customers-query`; these return personal data, so audit each call.
- Add to the profile as `danger`: `order-create`, `order-update`, `order-update-status`, `order-add-note`, `order-send-email`, `order-refund-create`, `payment-gateway-update`, `settings-update`, `customer-update`.
- Each needs an extra field that repeats the effect: order number and amount for a refund, the address for an email, the gateway ID for a gateway.
- Refunds: default to recording only; `refund_payment: true` calls the gateway. Read the remaining amount again directly before the call, and refuse a second refund with the same order and amount within 10 minutes unless `allow_repeat: true`.

## Do not

- No order or product delete.
- No reading of gateway secrets; mask them.

## Files you own

- `wp-control-mcp/modules/external-bridge/profiles/woocommerce-sensitive.php` (new)
- `docs/abilities/woocommerce-sensitive.md` (new)
- `tests/acceptance/WC2-woocommerce-sensitive-test.php` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://developer.woocommerce.com/docs/features/mcp/abilities/>
- <https://developer.woocommerce.com/docs/features/orders/high-performance-order-storage/recipe-book/>

## Acceptance criteria

- Off unless an administrator enables this profile separately from WC1.
- Every answer says `reversible: false` for refunds, emails and status changes.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/WC2-woocommerce-sensitive-test.php` from this list before the code, and commit it while it fails. Cover every line:

- HPOS on and off: `orders-query` works.
- Refund above the remaining amount: refused.
- Repeated request after a timeout: refused as a repeat.
- Status change that would send an email: the dry run says so.
- Gateway answer unknown: reported as unknown, never retried.
- Amount in the confirmation differs by 0.01: refused.
- Shop manager without the capability: refused.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh WC2
bash tests/verify.sh
git diff --stat phase8/integration...HEAD
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
- Sandbox gateway only.
