# Phase 9 plan: safe Elementor authoring, guardrails and wp-admin tools

Written 2026-12-27 on `phase8/integration` at `5da2f2f`. It covers phases 0 to 4 of the EMCP comparison review, which the owner approved. 22 tasks, one file each in [docs/tasks/](../tasks/). How the code works: [project-map.md](../project-map.md).

**Start only after `task/staging-polish` (P01) is merged into `phase8/integration`.** P01 delivers `elementor_library` support, `page-duplicate`, `media-list`, `elementor-get-widget` and `confirm_recipient` on form widgets. No task here builds those again.

## Goal

An agent can build and change Elementor pages, and:

1. nothing else on the page changes,
2. one call brings back the exact start,
3. the owner's rules hold on every path of this plugin,
4. the owner sees and controls it in wp-admin.

## Decisions

| Decision | Why |
|---|---|
| Repair the present writer before building new ones (phase 0) | Elementor filters the whole tree on save for users without `unfiltered_html`. Reproduced with stubs: a heading change removed a script and an iframe from another widget and returned `verified`. |
| Guardrails wrap every ability through `wp_register_ability_args`, with a second check in `run_write()` | Older tools, backups, code tools and some bridged writes do not use `run_write()`. |
| Guardrails fail closed | A rule with holes is worse than none, because people trust it. |
| V4 (atomic) layouts through Elementor's own abilities, V3 and containers through ours | Elementor 4.4.4 already has `build-composition` and `manage-elements`. |
| One batch tool instead of six single tools | One hash, one checkpoint. Only 10 checkpoints are kept, so single edits would lose the original. |
| `/mcp` stays frozen | Its 43 tools get only an optional output field. All new tools are on `/meta`. |
| A purge is maintenance, not a guarded write | It has no state to restore. |
| Kit changes need `edit_theme_options` | The service role does not have it, so no new capability is needed. |

## Tasks

11 for Gemini Neon Medium, 11 for Claude Sonnet 5.6 Medium. 14 need a line-by-line review by Claude Opus. In a wave, no two tasks own the same file; a script checked this.

| Wave | Task | What | Phase | Model | Needs | Opus review |
|---|---|---|---|---|---|---|
| 1 | [F03](../tasks/F03.md) | Scaffold: shared files that every later task would otherwise edit | 0 | Gemini Neon | P01 merged | **Yes** |
| 2 | [E03](../tasks/E03.md) | Repair Elementor writes: keep the whole tree, exact rollback, dynamic tags, lock | 0 | Claude Sonnet 5.6 | F03 | **Yes** |
| 2 | [C04](../tasks/C04.md) | wordpress-update-page: do not overwrite Elementor content | 0 | Gemini Neon | F03 | No |
| 2 | [V03](../tasks/V03.md) | Checkpoint contract: every write says how to undo it, restore by ID | 0 | Gemini Neon | F03 | **Yes** |
| 2 | [SC1](../tasks/SC1.md) | site-context-get: one small site briefing | 1 | Gemini Neon | F03 | No |
| 2 | [H02](../tasks/H02.md) | Staging proof for Elementor and an inventory of native abilities | 0 | Gemini Neon | F03 | No |
| 3 | [GR1](../tasks/GR1.md) | Guardrail engine: rules that refuse writes | 1 | Claude Sonnet 5.6 | V03, E03, C04 | **Yes** |
| 3 | [CP1](../tasks/CP1.md) | Cache purge for LiteSpeed Cache and WP Rocket | 2 | Gemini Neon | SC1 | No |
| 3 | [AD2](../tasks/AD2.md) | wp-admin: read-only audit log and checkpoint viewer | 2 | Claude Sonnet 5.6 | V03 | No |
| 3 | [ED1](../tasks/ED1.md) | Shared Elementor document state, exact restore and widget policy | 3 | Claude Sonnet 5.6 | E03, V03 | **Yes** |
| 4 | [GR2](../tasks/GR2.md) | wp-admin page for guardrails and the managed-code switch | 1 | Claude Sonnet 5.6 | GR1 | **Yes** |
| 4 | [AD1](../tasks/AD1.md) | wp-admin: setup guide and health check | 2 | Gemini Neon | SC1, GR1, CP1 | No |
| 4 | [EL1](../tasks/EL1.md) | elementor-widget-schema: one discovery tool | 3 | Gemini Neon | ED1 | No |
| 4 | [EL2](../tasks/EL2.md) | External bridge: checkpoints that can be restored, native Elementor V4 editing | 3 | Claude Sonnet 5.6 | ED1, GR1, H02 | **Yes** |
| 4 | [MU1](../tasks/MU1.md) | media-upload: safe image upload | 3 | Claude Sonnet 5.6 | GR1 | **Yes** |
| 4 | [PV1](../tasks/PV1.md) | elementor-preview-check: does the page really render? | 3 | Gemini Neon | ED1 | No |
| 5 | [EL3](../tasks/EL3.md) | elementor-page-create: a draft that opens in Elementor | 3 | Gemini Neon | ED1, GR1 | **Yes** |
| 5 | [EL4](../tasks/EL4.md) | elementor-edit: change a draft with one batch | 3 | Claude Sonnet 5.6 | ED1, GR1, EL1 | **Yes** |
| 6 | [EL5](../tasks/EL5.md) | elementor-edit on published pages | 4 | Claude Sonnet 5.6 | EL4, PV1, CP1 | **Yes** |
| 6 | [KT1](../tasks/KT1.md) | elementor-update-kit: change existing global colors and fonts | 4 | Claude Sonnet 5.6 | ED1, GR1, V03 | **Yes** |
| 6 | [AD3](../tasks/AD3.md) | wp-admin: give or take the backup and audit capabilities | 4 | Claude Sonnet 5.6 | AD1, AD2, GR2 | **Yes** |
| 7 | [Z02](../tasks/Z02.md) | Release: README, versions, security notes, clean-up | 4 | Gemini Neon | all tasks above | **Yes** |

"Phase" is the phase of the review verdict. Some tasks start in an earlier wave than their phase suggests, because they touch nothing that is unfinished.

## Gates

| Gate | Condition | Blocks |
|---|---|---|
| A | P01 merged, then F03 merged | everything else |
| B | E03, C04 and V03 merged; their staging checks run by H02 passed as the **service user** | merging ED1, EL2, EL3, EL4 |
| C | GR1 merged | wave 4. Every new write must register its guardrail target |
| D | EL4 staging check passed: 30 elements, saved again in the editor, restored exactly | EL5 and KT1 |
| E | All staging checks passed on the final commit | Z02 merge |

Work on a task may start when its "Needs" are merged. A gate that needs staging can wait for access, but then nothing behind it is merged. "Passes with stubs" does not open gates B, D or E.

## Frozen names

F03 creates the manifest, the doc stub and the README line for each. Do not rename them later: that would need a shared file.

| Module | Task | Abilities |
|---|---|---|
| `checkpoint-info` | V03 | none |
| `site-context` | SC1 | `site-context-get` |
| `guardrails` | GR1 | `guardrail-list` |
| `guardrails-admin` | GR2 | none |
| `cache-purge` | CP1 | `cache-purge`, `cache-purge-all` |
| `audit-viewer` | AD2 | none |
| `admin-setup` | AD1 | none |
| `elementor-document` | ED1 | none |
| `elementor-widget-schema` | EL1 | `elementor-widget-schema` |
| `media-upload` | MU1 | `media-upload` |
| `elementor-preview` | PV1 | `elementor-preview-check` |
| `elementor-page-create` | EL3 | `elementor-page-create` |
| `elementor-edit` | EL4 | `elementor-edit` |
| `elementor-kit` | KT1 | `elementor-update-kit` |
| `admin-capabilities` | AD3 | none |

## Shared contracts

Later tasks use exactly these. A change needs the coordinator.

| Contract | Built by | Used by |
|---|---|---|
| `WPCMCP_Page_Support::lock_conflict( $post_id )` → `true` or 409 `wpcmcp_content_locked` | F03 | E03, C04, ED1, KT1 |
| `WPCMCP_Elementor_Support::save_exact( $post_id, $elements, $restoring = false )`; `true` only to put back a checkpoint | E03 | ED1, EL3, EL4 |
| `WPCMCP_Elementor_Write_Abilities::sanitize_settings_patch( $patch, $widget_type )` | E03 | ED1 |
| `WPCMCP_Checkpoint_Info::describe( $checkpoint_id )` and the output field `checkpoint` | V03 | GR1, AD2 |
| Optional `public` callback in a checkpoint restorer | V03 | ED1, EL2, KT1 |
| Optional `verify` callback in a checkpoint restorer, `fn( $after, $checkpoint_state, $before )`, for a restore that leaves some fields as they are now | ED1 review | ED1 |
| `WPCMCP_Site_Context::cache_plugins()` | SC1 | CP1, AD1, EL5 |
| Filter `wpcmcp_active_guardrails` | SC1 reads, GR1 fills | |
| Filter `wpcmcp_guardrail_targets`: name → `fn( $input )` → `posts`, `types`, `areas`, or null | GR1 | CP1, EL2, EL3, EL4, MU1, KT1 |
| `WPCMCP_Guardrails::rules()`, `save()`, `managed_code_blocked()` | GR1 | GR2, AD1 |
| `WPCMCP_Elementor_Document` and `WPCMCP_Elementor_Policy` | ED1 | EL1, EL2, EL3, EL4, EL5 |

CP1 is in the same wave as GR1. It adds its filter entry without needing GR1's code: a filter that nobody applies does nothing. GR1's test that walks all abilities runs again after both are merged.

## File ownership

Paths are inside `wp-control-mcp/` unless they start with `docs/`, `tests/` or are `README.md`. Each task also owns its acceptance test and, from wave 3 on, its `tests/staging/phase9/<ID>.sh`.

| Task | Files |
|---|---|
| F03 | `README.md`, `docs/project-map.md`, `tests/lib/wp-stubs.php`, `tests/acceptance/O01-oauth-resource-test.php`, `includes/class-wpcmcp-page-support.php`, `tests/manifest/<slug>.txt` |
| E03 | `includes/class-wpcmcp-elementor-support.php`, `includes/class-wpcmcp-elementor-write-abilities.php`, `includes/class-wpcmcp-elementor-checkpoint.php` |
| C04 | `includes/class-wpcmcp-write-abilities.php`, `docs/abilities/content-write.md` |
| V03 | `modules/checkpoint-info/**`, `modules/rollback/**`, `modules/audit-read/**`, `docs/abilities/checkpoint-info.md`, `docs/abilities/rollback.md`, `docs/abilities/audit-read.md` |
| SC1 | `modules/site-context/**`, `docs/abilities/site-context.md`, `modules/meta-tools/class-wpcmcp-meta-tools.php` |
| H02 | `tests/staging/phase9/**`, `tests/staging/elementor/site-evidence.json`, `tests/staging/README.md`, `docs/elementor-comparison.md` |
| GR1 | `modules/guardrails/**`, `docs/abilities/guardrails.md`, `includes/class-wpcmcp-guard.php` |
| CP1 | `modules/cache-purge/**`, `docs/abilities/cache-purge.md` |
| AD2 | `modules/audit-viewer/**`, `docs/abilities/audit-viewer.md` |
| ED1 | `modules/elementor-document/**`, `docs/abilities/elementor-document.md` |
| GR2 | `modules/guardrails-admin/**`, `docs/abilities/guardrails-admin.md` |
| AD1 | `modules/admin-setup/**`, `docs/abilities/admin-setup.md` |
| EL1 | `modules/elementor-widget-schema/**`, `docs/abilities/elementor-widget-schema.md` |
| EL2 | `modules/external-bridge/**`, `docs/abilities/external-bridge.md`, `docs/abilities/theme-builder.md` |
| MU1 | `modules/media-upload/**`, `docs/abilities/media-upload.md` |
| PV1 | `modules/elementor-preview/**`, `docs/abilities/elementor-preview.md` |
| EL3 | `modules/elementor-page-create/**`, `docs/abilities/elementor-page-create.md` |
| EL4 | `modules/elementor-edit/**`, `docs/abilities/elementor-edit.md` |
| EL5 | `modules/elementor-edit/**`, `docs/abilities/elementor-edit.md` |
| KT1 | `modules/elementor-kit/**`, `docs/abilities/elementor-kit.md` |
| AD3 | `modules/admin-capabilities/**`, `docs/abilities/admin-capabilities.md` |
| Z02 | `README.md`, `readme.txt`, `wp-control-mcp.php`, `uninstall.php`, `docs/SECURITY.md`, `docs/project-map.md`, `docs/playbook-elementor.md`, `tests/acceptance/Z01-release-test.php`, `tests/verify.d/00-legacy.sh` |

Files that appear twice belong to tasks in different waves, and the later one starts from the merged result.

## How a wave runs

1. Workers branch `task/<ID>` from `origin/phase8/integration` after the "Needs" are merged. Nobody pushes to `main`.
2. First commit: the failing test from the "Test cases" list. Then the code.
3. The reviewer checks that the tests cover the whole list, because the same worker writes both.
4. The coordinator merges one branch at a time and runs `tests/verify.sh` after each merge.
5. A worker who needs a file that another task owns stops and asks.
6. A finding of the Opus review goes back to the same worker.

## Rules that are easy to get wrong here

- New modules must work when another module is missing, and must not call another module's class while loading.
- `run_write()` returns the full `before` and `after`. For Elementor and kit data, replace them with the public view before you answer.
- Do not add keys to the result of `run_write()`: several modules return it under a strict output schema.
- The static verifier forbids `fopen()`, `file_put_contents()`, `unlink()`, `rename()`, direct SQL writes and a literal `update_post_meta( …, '_elementor_data'`. Ask for no exemption.
- wp-admin functions (`wp_check_post_lock()`, `wp_handle_sideload()`, image and file functions) are not loaded in REST. Load the file from `ABSPATH . 'wp-admin/includes/'`, or avoid them.
- Text for tests: use Arabic, quotes and backslashes.
- PHP 7.4 syntax.

## Not in this plan

Saving and applying templates, our own writer for Theme Builder conditions, a restore button in wp-admin, an MCP Resource for the site context, SVG upload, V4 variables and classes, and an AI chat in wp-admin.

## Risks that stay

- Guardrails cover this plugin's paths and other plugins' registered abilities. They do not cover wp-admin, core REST, WP-CLI or a plugin's own code.
- Elementor changes its data format between versions. The exact comparison then refuses the write instead of damaging the page.
- Elementor Pro is closed source. What it registers is known only after H02.
- A restored page does not undo purged caches, sent emails or visitor actions.
