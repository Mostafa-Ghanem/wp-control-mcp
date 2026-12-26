# Elementor MCP comparison (E02)

## Evidence and limits

This is a source and in-memory-stub comparison. No local staging WordPress site with Elementor and Elementor Pro 4.4.4 was available, and E02 says not to use a live site. No real plugin inventory, `wp ability list`, REST ability list, Elementor editor session, page HTML, CSS output, or screenshots were captured. The machine-readable stub results are in [`tests/staging/elementor/offline-output.json`](../tests/staging/elementor/offline-output.json); its performance numbers describe this PHP process only.

| Evidence | Status | Source or result |
|---|---|---|
| Our six ability names and descriptions | Read in local source; not seen on a site | `wp-control-mcp/includes/class-wpcmcp-abilities.php` |
| Elementor Core 4.4.4 registry | Read in source; not seen on a site | [`modules/mcp/module.php` at 4.4.4](https://github.com/elementor/elementor/blob/4.4.4/modules/mcp/module.php) |
| Atomic Builder MCP reference | Read in source; not seen on a site | [`docs/atomic-builder/mcp`](https://github.com/elementor/elementor/tree/4.4.4/docs/atomic-builder/mcp) |
| Elementor Pro 4.4.4 changelog | Read in source; no Pro ability list seen on a site | [Elementor Pro changelog](https://elementor.com/pro/changelog/) |
| Site versions and registered abilities | Not tested | No staging WordPress site was available locally; no live host was contacted |
| Before/after editor screenshots | Not captured | Requires the unrun staging editor checks |

The official Core module builds its registry only when the MCP Adapter, the WordPress Abilities API, and Elementor MCP exposure are available. Revision management is conditional on the revision snapshots experiment. A source registry therefore does not prove what a particular site exposed.

## Local abilities and recommendation

Each row is marked as source-only. The recommendation is a source-based direction for a later bridge decision; no ability was removed or changed in E02.

| Local ability | Local behavior | Elementor MCP overlap from 4.4.4 source | Recommendation | Evidence |
|---|---|---|---|---|
| `grenada-wp-control/elementor-get-page-structure` | Full normalized, redacted tree from the Elementor document | `elementor/get-structure` defaults to a skeleton. `include_content` can request content for a selected subtree and includes V4 settings plus mapped V3 settings. | Keep | Local code and official source only; site unobserved |
| `grenada-wp-control/elementor-get-widget-tree` | Flattened widget and Atomic-element view with settings, parent, path, responsive keys, and global references | `elementor/get-structure` returns a nested structure; `list-widget-schemas` lists widget types, not a flattened page tree. | Keep | Local code and official source only; site unobserved |
| `grenada-wp-control/elementor-get-site-settings` | Redacted active-Kit settings, responsive keys, and global references | Core exposes separate global class, global variable, and default-style abilities/resources; the reviewed source does not show a full active-Kit settings read. | Keep | Local code and official source only; site unobserved |
| `grenada-wp-control/elementor-update-widget` | Guarded patch of one existing widget, with a checkpoint, verification, CSS regeneration, audit, and rollback | `elementor/manage-elements` updates Atomic elements and the V3 widgets returned by `list-widget-schemas`; other V3 nodes can be rejected. It also has staged-change handling. | Replace through M02 for supported targets; preserve a fallback for unsupported V3 widgets until site coverage is known | Local and official source only; stub comparison passed; site unobserved |
| `grenada-wp-control/elementor-regenerate-css` | Regenerates CSS for one page | `elementor/manage-elements` clears Elementor's site CSS cache after a successful save; this is not the same operation or scope. | Keep | Local code and official source only; site unobserved |
| `grenada-wp-control/elementor-clear-cache` | Removes generated CSS and element cache for one page | `elementor/clear-cache` calls Elementor's site-wide `files_manager->clear_cache()`. | Keep | Local code and official source only; site unobserved |

### Elementor Core source inventory

The 4.4.4 `Module::get_core_abilities()` source constructs these Core ability classes (the list is conditional on runtime registration and exposure):

```text
Get_Structure_Ability, Update_Settings_Ability, Create_Page_Ability,
Create_Preview_Link_Ability, Publish_Document_Ability,
Style_Best_Practices_Ability, Wordpress_Best_Practices_Ability,
Manage_Variable_Ability, Manage_Classes_Ability, Manage_Default_Styles_Ability,
Get_Default_Styles_Ability, Reorder_Classes_Ability, Manage_Variable_Guide_Ability,
Get_Widget_Schema_Ability, List_Widget_Schemas_Ability, List_Dynamic_Tags_Ability,
Build_Composition_Ability, Manage_Elements_Ability, Global_Classes_Resource_Ability,
List_Assets_Ability, Find_Icons_Ability, Global_Variables_Resource_Ability,
Interactions_Schema_Resource_Ability, List_Resources_Ability, Read_Resource_Ability,
List_Components_Ability, Manage_Component_Ability, List_Posts_Ability,
Get_System_Info_Ability, Enable_Agent_Ready_Ability, Agent_Ready_Scan_Ability,
Clear_Cache_Ability, Get_License_Status_Ability, List_Experiments_Ability,
Manage_Experiments_Ability, Upload_Media_Ability, Request_Media_Upload_Ability
```

`Manage_Revisions_Ability` is appended only when `e_mcp_revision_snapshots` is active. Core source therefore covers the expected create-page, structure, element, class, variable, component, publish, preview, revisions, and cache areas, and also includes additional settings, schema, resource, asset, icon, system, experiment, and media abilities.

The module source also names `Manage_Site_Parts_Pro_Features_Discovery_Ability` and `Manage_Form_Submissions_Pro_Features_Discovery_Ability` for installations without Pro; it returns no such discovery abilities when Pro is active. Elementor Pro's 4.4.0 changelog says MCP gained Popup trigger/advanced-rule management and form-submission management, and its 4.4.4 entry is a Menu Cart security fix. The public changelog does not provide the Pro plugin's exact registered ability IDs, so those must be captured with `wp ability list` on the target site. The task's site-parts expectation is not confirmed by the public 4.4.4 Pro changelog.

## Comparison checks

| Check | Result | Evidence level |
|---|---|---|
| Update the same V3 widget through our write and a documented-behavior `elementor/manage-elements` stub, then compare saved trees | Passed: saved trees match and unrelated fixture settings/references remain | In-memory stubs; not an invocation of Elementor MCP |
| Our write after a staged change, including `dry_run` | Passed: E01 returns `wpcmcp_elementor_staged_changes` before saving | In-memory stubs; Elementor's staged flow not run |
| Published page confirmation | Passed: stubbed published page refuses without `confirm_live` and accepts it when true | In-memory stubs; site publish flow untested |
| Atomic widget with nested `$$type` values | Passed: nested type markers remain after updating one value | In-memory stubs; no Atomic Editor/runtime validation |
| Page with 240 elements | Read succeeded; elapsed time and PHP peak-memory delta recorded in the raw output | In-memory stubs; not a site performance measurement |
| Update retains all other data and the Elementor editor opens the result | Other fixture data was retained by the stubs; editor open was not tested | Stubs for data; site/editor untested |
| Global classes and variables survive a real update | Not tested on a site | No site was available |
| Elementor MCP staged changes and ours | E01 refuses a page with a staged autosave; Elementor MCP behavior was read in source only | Stub for our refusal; source for Elementor; no site run |
| HTML output after CSS regeneration | Not tested on a site | No frontend render or generated CSS was available |

## Source differences from E02

- The Core registry contains more abilities than the task's expected summary lists. The inventory above is the exact class list constructed in the 4.4.4 source, with revisions called out as conditional.
- The 4.4.4 structure ability is a skeleton by default, but it also has `include_content=true` for a selected `element_id`. It returns V4 content and settings for mapped V3 widgets; other V3 nodes remain context-only. This is narrower than a blanket claim that Elementor's structure ability never returns settings.
- `manage-elements` is not an unrestricted replacement for every legacy widget. The source documents supported V3 targets through `list-widget-schemas`, errors for other V3 update targets, and staged saves. That is why the recommendation is conditional on target support.
- Core source has Pro-feature discovery classes for site parts and submissions only when Pro is absent. Public Pro 4.4.4 changelog confirms popup rules and submissions but does not publish exact Pro ability IDs or confirm a site-parts ability name.
- The requested live registration list, version output, editor checks, CSS/HTML comparison, and screenshots are absent because no staging site was available and E02 forbids live-site access.

## Re-running the offline acceptance checks

From the repository root, run the PHP stub comparison directly:

```bash
export PHP=C:/php/php.exe
"$PHP" tests/staging/elementor/offline-comparison.php
```

`tests/acceptance/run.sh E02` applies only if an `E02-*-test.php` exists under `tests/acceptance/`. E02 owns `tests/staging/elementor/**`, so the required offline acceptance cases live and run from that staging directory instead. The site-only report template is [`site-evidence.json`](../tests/staging/elementor/site-evidence.json); it records the live checks as not run and contains no credentials.
