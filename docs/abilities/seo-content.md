# seo-content

Reads and writes the SEO title, meta description and canonical URL of every item that `content-read` serves: posts, pages, products and custom post types. Module `wp-control-mcp/modules/seo-content/`, class `WPCMCP_SEO_Content`, task S01. The page tools `seo-get-meta` and `seo-update-meta` are unchanged and still cover pages only.

## Abilities

The two content tools need `edit_posts`; `rank-math-seo-audit` needs `manage_options` (see below). All are reached through the meta endpoint, as every new ability is (see `docs/project-map.md`).

| Ability | Mode | Input | Output |
|---|---|---|---|
| `grenada-wp-control/seo-content-get` | read | `post_id` (required) | `post_id`, `post_type`, `seo_plugin` (`yoast` or `rank_math`), `title`, `description`, `canonical`, `state_hash` |
| `grenada-wp-control/seo-content-update` | write | `post_id` (required); at least one of `title`, `description`, `canonical`; `confirm`, `expected_state_hash`, `dry_run` | the fields above, plus `applied`, `dry_run`, `updated_fields`, `checkpoint_id`, `audit_request_id` |

- Read the state with `seo-content-get`. To write, send its `state_hash` back as `expected_state_hash`, with `confirm: true`.
- `dry_run: true` returns the current state and hash and writes nothing. It wins over `confirm`, so `expected_state_hash` is not needed. It still validates the fields you send. With no fields it returns `wpcmcp_no_changes`; use `seo-content-get` to read the state alone.
- `updated_fields` lists the fields whose stored value changed. A field that already has the requested value is neither written nor listed. If every field already has its value, the call still makes a checkpoint and an audit entry, and `updated_fields` is empty.

## rank-math-seo-audit

A read-only list of SEO flags for published items. Class `WPCMCP_Rank_Math_SEO_Audit`, task T3 of v1.4.0. Needs Rank Math, `manage_options`, and `rank_math_onpage_general`, `rank_math_onpage_advanced` and `rank_math_onpage_snippet`.

| Input | Meaning |
|---|---|
| `page` | from 1, default 1 |
| `per_page` | 1–50, default 20 |
| `post_type` | one public, viewable post type (not attachments, nor types that Rank Math excludes, such as Elementor templates). Default: all of them |
| `language` | a WPML or Polylang language code. Refused without one of those plugins |
| `only_issues` | default `false`. `true` keeps items with a missing title, description or focus keyword, or noindex |

Output: `{page, per_page, has_more, items}`; each item is `{id, post_type, missing_title, missing_description, missing_focus_keyword, noindex, canonical_set, schema_type}`.

- Only published items without a password, ordered by ID. All filters apply before paging. There is no total count.
- `missing_*` and `canonical_set` look at the item's own stored value. An item with a missing title may still get one from the site's template.
- `noindex` is the item's robots value if it has one, else the post type's custom robots setting, else the global one. It is `true` everywhere while the site is hidden from search engines, and for the WooCommerce cart, checkout and account pages while Rank Math's WooCommerce module is on. Changes made by other code through the `rank_math/frontend/robots` filter are not seen.
- `schema_type` is the stored entry marked primary, else the first stored one, else `null`. Default and block schemas are not stored, so they give `null`. Entries this plugin writes are not marked primary.
- With `language`, only items assigned to that language are listed, so a post type that the language plugin does not translate gives nothing. Without it, all languages are listed.
- A page costs two database queries (one for IDs, one for their SEO meta). It reads no content, writes nothing, makes no audit entry and no network call.

## Items and fields

- **Items.** The same rule as `content-read`. The type must be one that `WPCMCP_Content_Read::allowed()` serves: it has `show_ui` or is public, and it is not an attachment, revision or nav menu item, and its name does not start with `wp_` or `wpcmcp_`. The user needs the type's `edit_posts` capability (`edit_products` for products) and `edit_post` on the item. The service role does not have WooCommerce's product capabilities or the `rank_math_onpage_*` capabilities, so the site must grant them. A missing item and an unserved type get the same 404.
- **Keys.** Yoast: `_yoast_wpseo_title`, `_yoast_wpseo_metadesc`, `_yoast_wpseo_canonical`. Rank Math: `rank_math_title`, `rank_math_description`, `rank_math_canonical_url`. They come from `WPCMCP_SEO_Abilities::META_KEYS`.
- **Field capabilities.** The page tool's rules. Rank Math canonical needs `rank_math_onpage_advanced`; the other Rank Math fields need `rank_math_onpage_general`. Yoast canonical needs `wpseo_edit_advanced_metadata` or `wpseo_manage_options` while Yoast's `disableadvanced_meta` option is on. The same applies when the option is unset or Yoast's options class is missing. A refused field gives `wpcmcp_seo_field_forbidden`, and nothing is written.
- **Text.** Title and description: HTML tags and line breaks are removed, and whitespace is collapsed. `%variables%` are kept, because `sanitize_text_field()` would corrupt them. With Rank Math, tags written as entities (`&lt;img&gt;`) are removed too, as Rank Math's own REST route does. The page tool does not do this. Limits: title 500 characters, description 1000, canonical 2000.
- **Canonical.** An absolute http or https URL with no whitespace, which `esc_url_raw()` returns unchanged.
- **Sanitizer.** Yoast registers one for its keys; it can change a value, for example `%C3` to `%c3` in a URL, and the answer has the stored value. Rank Math registers none. After these checks, the `sanitize_meta()` filters for the key run, with this item's post type as the object subtype (the page tool passes `page`). A value that comes out empty is refused with `wpcmcp_seo_value_rejected`.
- **Empty string.** Deletes the override, as in the page tool. A key that did not exist stays absent.

## Writes

Every write goes through `WPCMCP_Guard::run_write()`. The order is: `confirm`, `expected_state_hash`, read, compare the hash, checkpoint, write the changed fields, read, verify the stored values, audit.

- If verification fails, the touched fields go back to their earlier values. A key that did not exist is deleted again. The audit entry is `rolled_back` when the restored state matches the earlier one, and `failed` otherwise. The call returns `wpcmcp_write_failed` with `cause: wpcmcp_seo_verification_failed`.
- Checkpoints use resource type `content_seo` and the item's ID. `checkpoint-restore` (V02) can undo these writes, with the same access, lock and field capability checks.

## Errors

| Code | Status | When |
|---|---|---|
| `wpcmcp_content_not_found` | 404 | a missing item, or an item of a type that is not served. Both give the same reply |
| `wpcmcp_forbidden` | 403 | the type's `edit_posts` capability or `edit_post` on the item is missing |
| `wpcmcp_seo_plugin_conflict` | 409 | Yoast and Rank Math are both active |
| `wpcmcp_seo_plugin_inactive` | 409 | neither is active |
| `wpcmcp_seo_field_forbidden` | 403 | the user lacks the capability for that field (see above). Nothing is written |
| `wpcmcp_seo_invalid_value` | 400 | a field is not a string, is too long, or has no usable text after cleanup |
| `wpcmcp_seo_invalid_canonical` | 400 | the canonical URL is not an absolute http or https URL |
| `wpcmcp_seo_value_rejected` | 400 | the sanitizer emptied the value |
| `wpcmcp_no_changes` | 400 | no `title`, `description` or `canonical` was given |
| `wpcmcp_confirmation_required` | 400 | `confirm` is not `true`. Not checked on a dry run |
| `wpcmcp_state_hash_required` | 400 | `expected_state_hash` is missing or empty. Not checked on a dry run |
| `wpcmcp_edit_conflict` | 409 | the SEO values changed after the hash was read. `current_state_hash` is in the data |
| `wpcmcp_checkpoint_failed` | 500 | the checkpoint could not be stored. Nothing was written |
| `wpcmcp_write_failed` | 500 | a write, read-back or verification step failed. `cause` names the step, for example `wpcmcp_seo_verification_failed`. `rolled_back` says whether the earlier values are back |
| `ability_invalid_input` | 400 | input does not match the schema (from WordPress) |
| `ability_invalid_permissions` | — | the user lacks `edit_posts` (from WordPress) |

## state_hash

The state is the SEO plugin's name and the three values. A missing key is `null` and an empty value is `''`, and the hash tells them apart. After a rollback, a missing row counts as equal to an earlier empty one, because Yoast deletes a row instead of storing `''`. Every other difference makes `rolled_back` false.

Only the SEO fields are in the state. Saving the post in the editor does not change the hash unless an SEO value changes.

## Checked against the plugins

The developer documentation of both plugins leaves most of this out, so it was compared with the source of Yoast SEO 29.1 and Rank Math 1.0.285. Nothing was run on a real site.

- **Yoast indexables.** `Indexable_Post_Meta_Watcher` listens to `added_post_meta`, `updated_post_meta` and `deleted_post_meta` for keys that start with `_yoast_wpseo_`, and rebuilds the item's indexable when the request ends. The writes here fire these actions. The S01 criterion still needs a check on staging.
- **Yoast values.** `WPSEO_Meta::sanitize_post_meta()` is registered with `register_meta()` for every post type, so `sanitize_meta()` and `update_post_meta()` both run it. It removes percent codes such as `%da` from text, but not from Yoast's own `%%date%%`.
- **Rank Math.** The keys and the `rank_math_onpage_general` and `rank_math_onpage_advanced` capabilities are the ones in `Rest_Helper::can_edit_meta_key()`.
- When an item's own Rank Math description is empty, Rank Math falls back to a per-type setting. Deleting the override therefore shows the per-type text, not nothing.

## Tests

- `bash tests/acceptance/run.sh S01`: runs once per SEO plugin set (Yoast only, Rank Math only, both, none), on the in-memory WordPress stubs. The checks are 56, 59, 8 and 8. The fake SEO plugins follow the source named above.
- `bash tests/acceptance/run.sh RM1 RM6`: the schema builders, and the audit, whose SQL runs against SQLite (`pdo_sqlite`).
- `bash tests/verify.sh`: `F02-manifest-test.php` checks the ability names against `tests/manifest/seo-content.txt`.
- Not seen on a real site: real Yoast and Rank Math versions, the indexable update, and PHP 7.4 (the CI matrix includes it; the local PHP is 8.4).

Stub tests show the logic. They do not show behaviour on a real WordPress site. The stub counts `maxLength` in bytes, not characters, so for non-ASCII text its schema check differs from a real site.

## Further on-page fields

`seo-content-update` and `seo-update-meta` (pages) also take the fields below. An omitted field is kept. The stated empty value removes the override, so the site default applies again. Reads return configured overrides under `overrides`; a field that is not listed is inherited. An inherited value does not guarantee indexing.

| Field | Clear with | Rank Math capability |
| --- | --- | --- |
| `focus_keyword` (up to 5, no commas) | `[]` | `rank_math_onpage_general` |
| `pillar_content` (boolean) | `false` | `rank_math_onpage_general` |
| `primary_term` `{taxonomy, term_id}` | `term_id: 0` | `rank_math_onpage_general` |
| `robots` (`index`/`noindex`, `nofollow`, `noarchive`, `nosnippet`, `noimageindex`) | `[]` | `rank_math_onpage_advanced` |
| `advanced_robots` (`max-snippet`, `max-video-preview`, `max-image-preview`) | `{}` | `rank_math_onpage_advanced` |
| `breadcrumb_title` | `""` | `rank_math_onpage_advanced` |
| `open_graph` `{title, description, image_id}` | `""` / `0` | `rank_math_onpage_social` |
| `twitter` (also `use_facebook`, `card_type`) | `""` / `0` / `use_facebook: true` | `rank_math_onpage_social` |
| `schema` `{type, ...}` (`Article`, `BlogPosting`, `NewsArticle`, `WebPage`, `Service`, `FAQPage`, `Product`) | `type: "none"` | `rank_math_onpage_snippet`, module `rich-snippet` |

- Every applicable capability is checked, also in a mixed patch. Fields you may not edit are left out of reads; the version token does not change with permissions.
- The primary taxonomy must be the one in Rank Math's Titles settings for the post type, and the term must be assigned. Image URLs come from an image attachment.
- One schema entry is owned by this plugin. Editor-made schemas and site defaults are not changed; a type the editor already uses is refused.

### FAQPage and Product

Both take only the fields listed here. All text is stored as plain text: tags and line breaks are removed.

| Type | Fields (all required) |
| --- | --- |
| `FAQPage` | `questions`: 1–20 of `{question, answer}`, up to 250 and 1500 characters |
| `Product` | `name` (200), `description` (1000), `sku` (100), `brand` (200), `price` (string, up to 12 digits and two decimals, such as `"19.90"`), `currency` (ISO 4217, uppercase), `availability` (`InStock`, `OutOfStock`, `PreOrder`, `BackOrder`, `Discontinued`), `image_id` (an image attachment you may read) |

- Stored as `rank_math_schema_FAQPage` (`mainEntity` of `Question` with `acceptedAnswer`) and `rank_math_schema_Product` (`brand`, `image` as an `ImageObject`, `offers` with a schema.org availability URI). Rank Math prints a FAQ as part of the WebPage node, and turns the WebPage of a Product into an `ItemPage`.
- A duplicate is refused with `wpcmcp_seo_schema_conflict`: an editor-made entry of the same type, a Rank Math FAQ block in the content (for `FAQPage`), or a saved `WooCommerceProduct` or `EDDProduct` entry (for `Product`). A FAQ block inside a synced pattern is not detected.
- **WooCommerce products.** Once any schema is saved on a product, Rank Math stops printing its automatic WooCommerce product schema for it. This also holds for `FAQPage`, `Article` and the other types: the page then has no Product node unless the saved entry is a `Product`. The saved `Product` has only the fields above (no ratings, GTIN or variants). `type: "none"` brings the automatic one back.
- Rank Math replaces `%variables%` in stored schema text when it prints it, so text with two `%` signs may be changed.

- Yoast SEO supports `robots` only (with its advanced-field permission). Every other field above is refused with `wpcmcp_seo_field_unsupported`.
- Keys with more than one row are refused (`wpcmcp_seo_ambiguous_meta`), and a post open in the editor is refused.
- `seo_hash` and `state_hash` are unchanged while no further override exists.
- New page checkpoints are state checkpoints of type `page_seo` (`content_seo` for content) and can be restored with `checkpoint-restore`, which rechecks access, provider, lock and capabilities. Older `wpcmcp_seo_ckpt` records stay. A checkpoint without the new fields leaves them as they are.
- Still to verify on staging: the Twitter inherit value, social image keys, schema storage and rendered JSON-LD, and the Yoast robots round-trip, against the installed releases.
