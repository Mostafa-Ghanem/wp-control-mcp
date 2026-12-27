# Theme Builder

`grenada-wp-control/site-part-list` reads Elementor Pro Theme Builder templates of type `header`, `footer`, `single`, and `archive`. Each item includes its ID, title, type, WordPress status, stored Elementor display conditions, and a `winner` value. `winner` is `true` or `false` when Elementor's conditions manager can resolve the current request; it is `null` when the request does not match the supplied URL or Elementor cannot resolve that location. Draft templates are included in the listing but are not treated as conflicts.

The ability reports `same_conditions` warnings when two or more published templates of the same type have identical stored conditions. Elementor conditions can include or exclude locations and can be extended by other plugins; the module preserves those values and does not try to interpret custom conditions itself.

The external bridge profile `elementor` enables `elementor/manage-site-parts` as a confirmed write. It accepts only condition updates for existing supported templates. Before execution it records the template type, status, and current conditions for each affected ID. If Elementor's ability reports a failure after changing conditions, the profile sends the saved conditions back through Elementor's own ability so Elementor can rebuild its conditions cache. Delete operations are refused because Elementor's MCP delete action permanently deletes the template.

The `elementor` profile also holds the native V4 schema reads and writes, described in [external-bridge.md](external-bridge.md). The `manage-site-parts` entry is unchanged: its guardrail target comes from the guardrails module, and its checkpoints are still kept under the ability name.

Elementor Pro is required. The list and bridge do not create templates or edit layout content. The winner indicator is available only for Elementor's current request context. The provided URL is a context check; the module does not simulate an arbitrary WordPress query.

The referenced Elementor Core 4.4.4 module source constructs the core MCP registry and the no-Pro feature discovery classes, but it does not contain the Pro `manage-site-parts` implementation. The official Theme Conditions guide documents include/exclude rules and condition registration; it does not document the Pro MCP operation schema or a general arbitrary-URL winner API.
