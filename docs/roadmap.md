# Roadmap: phase 8 onwards

Written 2026-12-26 on top of `phase7/seo-content`. How the code works: [project-map.md](project-map.md). One file per task: [tasks/](tasks/).

## Decisions that shape the plan

**1. New abilities go behind three meta-tools, on a new endpoint.** The MCP Adapter (0.7.4) already has discover, get-info and execute tools on its default server. They are not enough for us:

| | Adapter's tools | Ours (M01) |
|---|---|---|
| Find a tool | lists every public ability of every plugin, no search | search, only what this user may run |
| Schemas | one per call | up to 20 per call |
| Execute | one per call | up to 20, in order, stops at the first error |
| Errors | message only | code, status and data, so the client gets `current_state_hash` and can retry |
| Refused calls | not logged by us | audited |

The new endpoint is `/wp-json/wp-control-mcp/meta`. The present endpoint keeps its 43 tools, so existing connections do not change. Permission, confirm and audit live inside each ability, not in the meta-tool, so the adapter's default server and the REST API cannot get around them. `danger` abilities are hidden from both.

**2. The foundation comes first (F01).** Each later task adds its own folder, manifest, test and doc file. Nobody edits the plugin loader, the ability list or `verify.sh` again.

**3. Do not rebuild what other plugins already ship.** Read in their source code on 2026-12-26, not yet run on a site:

| Plugin | Already offers | So we |
|---|---|---|
| Elementor 4.4.4 | about 38 abilities: page structure, elements, classes, variables, components, publish, preview, revisions, cache | compare on staging (E02), then keep only what adds safety |
| Elementor Pro 4.3 and later | Theme Builder parts, popups, form submissions, WooCommerce pages | wrap them (T01, FO1) |
| WooCommerce 11.4 | about 50 abilities: products, orders, refunds, coupons, taxes, shipping, settings. Marked developer preview | wrap them (WC1, WC2) |
| WordPress 7.2 | `core/content-query`, `core/users-query`, `core/settings-get`, read only | keep our own reads: we support 6.9 and need a version hash for writes |

M02 is the bridge: exact names, off by default, with our confirm and audit.

**4. A defect to fix now (E01).** Since Elementor 4.3, `elementor/get-page-structure` returns no settings. Our code uses it as the full page, so on such a site (when Elementor's MCP is on) our Elementor reads show empty settings and `elementor-update-widget` refuses every change. It does not damage pages. The acceptance test reproduces it on the present code.

## Waves

Tasks in the same wave can run at the same time: a script checked that no two of them own the same file. Start a wave when the tasks in its "Needs" column are merged; there is no need to wait for the whole wave before.

| Wave | Task | What | Phase | Model | Needs | Sensitive |
|---|---|---|---|---|---|---|
| 0 | [F01](tasks/F01.md) | Foundation: module registry, guarded writes, state checkpoints, test runner | 8 | Luna | - | permissions |
| 1 | [M01](tasks/M01.md) | Meta-tools: search, get schemas, execute | 8 | Luna | F01 | permissions |
| 1 | [E01](tasks/E01.md) | Fix Elementor reads and widget updates for Elementor 4.3 and later | 8 | Haiku | F01 |  |
| 1 | [N01](tasks/N01.md) | Read menus and menu locations | 8 | Haiku | F01 |  |
| 1 | [C01](tasks/C01.md) | Read posts and custom post types | 8 | Haiku | F01 |  |
| 1 | [W01](tasks/W01.md) | Read WPML languages and translations | 8 | Haiku | F01 |  |
| 2 | [M02](tasks/M02.md) | Guarded bridge to abilities of other plugins | 8 | Luna | M01 | permissions |
| 2 | [N02](tasks/N02.md) | Change menus | 8 | Luna | N01 |  |
| 2 | [N03](tasks/N03.md) | Read where the site header comes from | 8 | Haiku | N01 |  |
| 2 | [C02](tasks/C02.md) | Create, update, publish, trash and restore posts and custom posts | 8 | Luna | C01 |  |
| 2 | [C03](tasks/C03.md) | Read and assign terms | 8 | Haiku | C01 |  |
| 2 | [R01](tasks/R01.md) | Update and delete redirects | 8 | Haiku | F01 |  |
| 2 | [S01](tasks/S01.md) | SEO meta for posts, products and custom posts | 8 | Haiku | C01 |  |
| 2 | [A01](tasks/A01.md) | Read the audit log and checkpoints | 8 | Haiku | F01 |  |
| 2 | [E02](tasks/E02.md) | Test Elementor abilities on a real 4.4.4 site and compare with Elementor's MCP | 8 | Luna | E01 |  |
| 2 | [H01](tasks/H01.md) | Smoke tests on a real WordPress | 8 | Haiku | M01 |  |
| 3 | [W02](tasks/W02.md) | Link and create WPML translations | 8 | Luna | W01, C02 |  |
| 3 | [V01](tasks/V01.md) | Read revisions | 9 | Haiku | C01 |  |
| 3 | [L01](tasks/L01.md) | Find broken links | 9 | Luna | C01 | security (server-side requests) |
| 3 | [G01](tasks/G01.md) | Google service-account sign-in and secret storage | 9 | Luna | F01 | security (secrets) |
| 3 | [B01](tasks/B01.md) | Database backup | 10 | Luna | F01 | security (full database copy) |
| 4 | [V02](tasks/V02.md) | Roll content back to a revision or checkpoint | 9 | Luna | V01, C02, A01 |  |
| 4 | [G02](tasks/G02.md) | Search Console reports | 9 | Haiku | G01 |  |
| 4 | [B02](tasks/B02.md) | File backup and retention | 10 | Haiku | B01 | security (file access) |
| 4 | [X01](tasks/X01.md) | Gate for free code execution | 11 | Luna | B01, M01 | security, code execution |
| 5 | [B03](tasks/B03.md) | Restore | 10 | Luna | B02 | security, data loss |
| 5 | [X02](tasks/X02.md) | Run PHP | 11 | Luna | X01 | code execution |
| 5 | [X03](tasks/X03.md) | Run SQL | 11 | Luna | X01 | code execution |
| 5 | [X04](tasks/X04.md) | Run WP-CLI | 11 | Luna | X01 | code execution |
| 5 | [G03](tasks/G03.md) | GA4 reports | 12 | Haiku | G01 |  |
| 5 | [SM1](tasks/SM1.md) | Semrush reports | 12 | Haiku | F01 | security (secrets) |
| 6 | [T01](tasks/T01.md) | Theme Builder templates through Elementor Pro | 12 | Haiku | M02, E02 |  |
| 6 | [FO1](tasks/FO1.md) | Read forms and entries | 12 | Haiku | M02 | personal data |
| 6 | [WC1](tasks/WC1.md) | WooCommerce through its own abilities | 12 | Haiku | M02 |  |
| 6 | [O01](tasks/O01.md) | OAuth 2.1: protect the MCP endpoint with tokens | 13 | Luna | M01 | security, permissions |
| 7 | [FO2](tasks/FO2.md) | Create and change forms | 12 | Luna | FO1, C02 | personal data |
| 7 | [WC2](tasks/WC2.md) | Orders, refunds and store settings | 12 | Luna | WC1, B01 | payments |
| 7 | [O02](tasks/O02.md) | OAuth 2.1: sign-in, consent and tokens | 13 | Luna | O01 | security, permissions |
| 8 | [Z01](tasks/Z01.md) | Release: README, version, clean-up | 13 | Haiku | O02, WC2, FO2, T01, X02, X03, X04, B03, V02, G02 |  |
Models: Luna = GPT Luna, Haiku = Claude Haiku, both at max effort. Every merge is reviewed by Claude Opus.

### How a wave runs

1. When phase 7 is final, the coordinator creates `phase8/integration` from it and merges `phase8/plan`.
2. F01 alone. Nothing else starts before it is merged: wave 1 depends on its exact contract.
3. Workers branch `task/<ID>` from `phase8/integration`. Opus reviews; the coordinator merges and runs `tests/verify.sh`.
4. From wave 2 on, the worker first commits the test file from the "Test cases" list, failing, and then the code. Opus checks that the tests cover the whole list, because the same worker writes both.
5. At the end of each phase: smoke test on staging (H01), then update the README (short form of Z01).

Suggested first round after F01: M01 on Luna, and E01, N01, C01, W01 on four Haiku workers.

### Tests that exist now

Seven files for waves 0 and 1, in `tests/acceptance/`. All fail on the present code. They were also run against a throwaway implementation, which is not in the repo, to prove that they can pass: 186 checks, all passed. `tests/verify.sh` does not call them until F01 connects them, so the present checks stay green.

## Phases

| Phase | Content | Tasks |
|---|---|---|
| 8 | Foundation, meta-tools, Elementor check, menus and header, posts, custom types, WPML, SEO and redirect gaps, audit log | F01, M01, M02, E01, E02, N01-N03, C01-C03, W01, W02, R01, S01, A01, H01 |
| 9 | Revisions and rollback, broken links, Search Console | V01, V02, L01, G01, G02 |
| 10 | Backup and restore | B01-B03 |
| 11 | Free code execution | X01-X04 |
| 12 | Theme Builder, Forms, WooCommerce, GA4, Semrush | T01, FO1, FO2, WC1, WC2, G03, SM1 |
| 13 | OAuth 2.1, release | O01, O02, Z01 |

Backup comes before code execution because every code run that writes needs a fresh, checked backup.

## Free code execution

This replaces the earlier rule "no arbitrary PHP, SQL or shell". Four locks, all needed:

1. A constant in `wp-config.php`. No MCP tool can set it.
2. The capability `wpcmcp_execute_code`, given to one named administrator. The MCP service user never gets it, so this needs a separate connection with that administrator's own Application Password.
3. A time window of 15 to 60 minutes, opened by hand in wp-admin with the password.
4. In each call, `confirm: true` and the hash of the exact code from a dry run.

Every run is logged before it starts and after it ends, with the full code, also to a file outside the web root. A database backup less than 15 minutes old is required, except for calls that are provably read-only.

This is not a sandbox. PHP that runs inside WordPress can do anything the site can do, including deleting the log and the backups on the same server. The locks decide who can run code and when, not what the code does.

### What cannot be undone

A restore brings back the database, and the files that were in the backup. It does not bring back or undo:

- emails, messages and webhooks that were sent
- payments and refunds, and anything done in another service through its API
- orders, form entries, comments and edits made by visitors between the backup and the restore: they are **lost**
- files that were not in the backup, and backups or logs deleted on the same server
- secrets that the code printed or sent away; they must be changed
- server settings, cron jobs and other sites in the same hosting account
- a single SQL statement on its own: `ALTER`, `DROP`, `TRUNCATE` and MyISAM tables cannot be rolled back, only restored from the backup

## What the owner needs to decide or provide

| Needed for | What | Without it |
|---|---|---|
| **E02, H01, and proof for every phase** | A staging WordPress: shell or WP-CLI, HTTPS, Elementor and Elementor Pro 4.4.4, MCP Adapter 0.7.4, an administrator and an MCP service user | Everything is proven with stubs only |
| W02 | WPML licence active on staging | WPML writes stay unproven |
| WC1, WC2 | WooCommerce on staging, and a payment gateway in test mode | WC2 cannot be finished |
| G02 | Google Cloud project with the Search Console API on, a service account, its email added to the property, the key file on the server | Code can be written, not proven |
| G03 | The same service account added to the GA4 property as Viewer, and the property ID | Same |
| SM1 | Semrush API key and API units (they cost money), and a daily limit | Same |

Decisions, with my recommendation:

1. **Service user may edit posts.** C01 and C02 give the MCP service role the normal post capabilities; today it can edit pages only. Recommended: yes.
2. **Product SEO, new categories, redirects, form entries and WooCommerce** need capabilities the service role does not have. Recommended: connect those tasks with a separate user, and do not widen the service role.
3. **Which form plugin do your sites use?** The plan covers Elementor Pro forms and Contact Form 7. WPForms or Gravity Forms would be an extra adapter.
4. **Where do backups go?** The plan keeps them on the same server, outside the web root. That does not protect against losing the server. Recommended: keep the host's own backups on, and add remote storage later.
5. **OAuth: build it or use an existing service?** The plan builds a small server in the plugin (O01, O02), the largest security risk in the plan. Application Passwords keep working, so this can wait. Recommended: do it last.
6. **Playground for local tests.** Each PHP build is about 62 MB, plus WordPress. With 2.5 GB free I left it out; staging is the better proof.
