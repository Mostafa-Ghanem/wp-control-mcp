# WC1: WooCommerce through its own abilities

| Phase | Wave | Model | Needs first | Branch |
|---|---|---|---|---|
| 12 | 6 | Claude Haiku (max) | M02 | `task/WC1` |

## Goal

Products, terms, reviews and coupons with WooCommerce's abilities behind our confirm and audit. WooCommerce 11.4 ships about 50 of them.

Read `docs/project-map.md` first. It has the module format, the guarded write, the test helpers and the working rules.

## Do

- Bridge profile `woocommerce.php`. Read: `products-query`, `product-terms-query`, `product-attributes-query`, `product-reviews-query`, `coupons-query`. Write: `product-create`, `product-update`, `product-term-create`, `product-term-update`, `coupon-create`, `coupon-update`, `product-review-reply`.
- Give `product-update` a `state` and `restore` using `wc_get_product()` for the fields it changes.

## Do not

- No orders, customers, payments, settings, shipping or taxes (WC2), and no deletes.
- Do not write our own product code.

## Files you own

- `wp-control-mcp/modules/external-bridge/profiles/woocommerce.php` (new)
- `docs/abilities/woocommerce.md` (new)
- `tests/acceptance/WC1-woocommerce-test.php` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://developer.woocommerce.com/docs/features/mcp/>
- <https://developer.woocommerce.com/docs/features/mcp/abilities/>
- <https://woocommerce.github.io/woocommerce-rest-api-docs/>

## Acceptance criteria

- A name that WooCommerce does not register is reported by a check, not ignored: its MCP support is a developer preview and names may change.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/WC1-woocommerce-test.php` from this list before the code, and commit it while it fails. Cover every line:

- Price change, then failure: old price back, including the sale dates.
- Order abilities are not found.
- WooCommerce inactive: nothing listed.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh WC1
bash tests/verify.sh
git diff --stat phase8/integration...HEAD
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
- WooCommerce version and the list of ability names found.
