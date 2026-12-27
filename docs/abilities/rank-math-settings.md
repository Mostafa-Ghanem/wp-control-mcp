# rank-math-settings

Provides `rank-math-settings-get` and `rank-math-settings-update` for Rank Math's global sitemap, titles and Local SEO, and general settings. The adapter supports the installed Rank Math release's effective setting map and writes only a fixed native option for the selected group. Both callbacks validate their inputs directly as well as through the ability schema.

## Access and guarded updates

Both abilities require `manage_options` and the Rank Math group capability: `rank_math_sitemap`, `rank_math_titles`, or `rank_math_general`. Sitemap settings require the Sitemap module. Local SEO, Image SEO, and 404 Monitor fields require their matching module; 404 Monitor fields also require `rank_math_404_monitor`. The module does not grant capabilities.

An update accepts one non-empty typed patch for one group. Call with `dry_run: true`, then call with `confirm: true` and the returned `state_hash`. Writes use the guarded write path, create a private `rank_math_settings` checkpoint, patch the latest native option map, run Rank Math's settings invalidation action, and verify the changed values and untouched option siblings. Manual checkpoint restore rechecks capabilities and feature availability, restores only fields owned by this version of the adapter, preserves other current option values, verifies key presence and values, and clears the stored rewrite rules when a permalink behavior changes, so WordPress rebuilds them on the next request with the new settings. Writes to the same group run one at a time.

A group-wide guardrail mapping targets public post types, the configured front/posts pages, and the `seo` area. It counts as a site-wide change, so a rule on any single page or post also applies. Unknown settings groups fail closed. Sibling edits are included in the write's state hash so a stale confirmation fails, while restore leaves sibling values outside the adapter contract alone.

## Read input

```json
{ "group": "sitemap", "probe_sitemap": false }
```

`group` is required and must be `sitemap`, `titles`, or `general`. `probe_sitemap` is optional, boolean, and applies only to `sitemap`. The response includes the group option's existence, a fresh state hash, a bounded supported settings view, and webmaster verification presence flags. Sitemap reads also list registered provider types and taxonomies, their configured inclusion separately from eligibility, and a router-derived index URL. Titles reads report whether a static front page is configured and recommend the page's on-page SEO fields for that page.

When requested, the sitemap probe makes a read-only request to the exact site origin with a three-second timeout, no redirects, and a 256 KiB response bound. It parses XML with network access disabled and rejects DTD/entity declarations. Probe status is separate from option storage and may be `valid`, `invalid_xml`, `inconclusive`, `unavailable`, or `not_requested`; it observes an index, child sitemap entries, and URL entries without fetching child sitemaps.

## Update fields

| Group | Fields |
|---|---|
| `sitemap` | `items_per_page` (integer 1–5000), `include_images`, `include_featured_image`, and `post_types` / `taxonomies` objects mapping eligible registered slugs to booleans. Provider fields map to Rank Math's `pt_<slug>_sitemap` and `tax_<slug>_sitemap` keys. Filtered or unsupported providers cannot be enabled. |
| `titles` | `knowledgegraph_type` (`person` or `company`), bounded names, `email`, absolute HTTP(S) `url`, person `phone`, company `phone_numbers` using the installed native type choices, `local_address` parts (`address`, `locality`, `region`, `postalcode`, `country`), native `local_business_type`, `logo_attachment_id`, homepage title/description, `robots_global`, `advanced_robots_global`, and supported `pt_<slug>_{title,description,custom_robots,robots,advanced_robots}` fields. Template variables are preserved as text. |
| `general` | Breadcrumb toggles, current native separator choice, bounded breadcrumb labels/formats and HTTP(S) home link; Image SEO toggles/formats; permalink behavior and attachment redirect URL; nofollow toggles and exact hostname lists; external new-window behavior; allowlisted `webmaster_verification` tokens (`google`, `bing`, `baidu`, `yandex`, `pinterest`, `norton`); and, with the 404 Monitor capability, mode, bounded log limit, query suppression, and bounded exact path exclusions. |

A supported field can be set even when Rank Math has not stored it yet; restore then removes it again. Text fields refuse HTML markup, which Rank Math would strip. `404_monitor_excludes` replaces the exact-match rows only and keeps pattern rows made in the Rank Math editor; paths are stored without outer slashes and with non-ASCII bytes percent-encoded, the form the monitor compares.

Unknown keys, nested keys, types, enum values, and dynamic post type slugs are rejected. A patch to global robots that includes `noindex` needs `allow_sitewide_noindex: true`. Changing `strip_category_base` or `attachment_redirect_urls` needs `acknowledge_permalink_change: true`. Changing the attachment redirect destination also needs that acknowledgement while attachment redirects are active. Robot directives reject duplicates and the `index` plus `noindex` combination. Per-type robots fields require that type's custom robots setting to be on. Logo URLs are derived from an image attachment; clients provide only its ID. Verification token values are never returned, and audit records contain state hashes only.

`setup_pending: true` means that Rank Math still waits for its setup; see [rank-math-operations](rank-math-operations.md#rank-math-setup-not-finished).

## Checkpoints and limits

Use `checkpoint-restore` with the checkpoint ID returned by an applied update to undo it. The private snapshot holds exact managed values and whether each key existed. The public checkpoint view reports managed field names, verification presence flags, and a state hash only.

This adapter has been checked against the source of Rank Math 1.0.285, the RM4 stubs and the project's verification suite. A real Rank Math admin and sitemap before/update/restore check is still needed for each supported production release and Free/Pro configuration. No sitemap child request is made, and a valid but empty sitemap does not mean that included content has indexable entries.
