# site-settings

Provides `site-settings-get` and `site-settings-update` for six WordPress Core options: `blogname`, `blogdescription`, `site_icon`, `show_on_front`, `page_on_front`, and `page_for_posts`. Both abilities require `manage_options`. The module adds no service role capabilities.

The read response contains those six effective values and a state hash. Updates accept a non-empty partial `settings` map. Titles (250 characters) and taglines (500) must be plain text; the title cannot be empty. WordPress stores them HTML-escaped; both abilities take and return the plain text, so `Tom & Jerry` stays `Tom & Jerry`. `show_on_front` is `posts` or `page`. Page IDs and the site icon accept strict non-negative integers, where zero clears the reference. Every non-zero supplied page ID must identify a published page; every non-zero icon must identify a non-trashed image attachment. When front-page settings change, the effective reading configuration must have a published homepage in static mode and must not assign one page as both homepage and posts page.

Call the update ability with `dry_run: true`, then apply with `confirm: true` and the returned `state_hash`. Each write checkpoints the exact presence and value of all six options, reads them back, and restores them if a multi-option update fails. Page references are written around the front-page mode in an order that avoids temporarily enabling static mode without a valid homepage. An identical patch succeeds without changing options.

The checkpoint resource is `site_settings:site`. Guardrails treat it as site-wide and include public post types plus current and proposed homepage/posts-page IDs. The public checkpoint view returns field names and a state hash; the private snapshot retains exact values and option absence for restore. Restore rechecks `manage_options`, refuses to bring back a page or image that is no longer valid (one that is stale already and does not change is no obstacle; the automatic undo of a failed write always returns to the exact earlier state), and keeps site-wide rules in force for historic page assignments.

## Read

```json
{}
```

## Update

```json
{
  "settings": {
    "blogname": "Example Site",
    "show_on_front": "page",
    "page_on_front": 10,
    "page_for_posts": 11
  },
  "dry_run": true
}
```

Unknown fields, markup, string-encoded IDs, invalid media, unpublished pages, duplicate page assignments, and invalid static-front-page configuration are rejected by both the schema and callback validation.
