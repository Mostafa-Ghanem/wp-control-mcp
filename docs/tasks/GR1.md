# GR1: Guardrail engine: rules that refuse writes

| Phase | Wave | Model | Needs first | Opus line-by-line review | Branch |
|---|---|---|---|---|---|
| 9.1 | 3 | Claude Sonnet 5.6 Medium | V03, E03, C04 | Required | `task/GR1` |

> **Sensitive: security, permissions.** Claude Opus reviews every line before the merge. If a rule here cannot be met, stop and ask; do not weaken it.

## Goal

The owner sets rules such as "never change the front page" or "no kit writes". They must hold for every write path: `/mcp`, `/meta`, bridged abilities and restores. `run_write()` alone misses the older tools, backups, code tools and non-reversible bridge writes.

Read `docs/project-map.md` and `docs/plans/phase9-plan.md` first. They have the module format, the guarded write, the test helpers, the frozen names and the working rules.

## Do

- Module `guardrails`, class `WPCMCP_Guardrails`. Rule: `id`, `type` (`ability`, `post`, `front_page`, `post_type`, `area`), `value`, `note`, `locked`. Areas: `kit`, `templates`, `menus`, `redirects`, `plugins`. A `post` or `front_page` rule also covers its WPML translations.
- Sources: the option `wpcmcp_guardrails` (`version`, `rules`, `managed_code` = `allow` or `block`) and the constant `WPCMCP_GUARDRAILS` in `wp-config.php` (array or JSON). Constant rules have `locked: true` and cannot be removed anywhere. Public `rules()`, `save( $rules, $managed_code )`, `managed_code_blocked()`. `save()` needs `manage_options`, validates everything and audits. No ability calls it.
- **Layer 1:** in `boot()`, a filter on `wp_register_ability_args` at `PHP_INT_MAX` wraps `execute_callback` of every ability of every plugin. Reads and `meta` tools pass. Everything else resolves its targets and is refused when a rule matches. For an args array with a custom `ability_class`, wrap `permission_callback` as well, because the class may not use `execute_callback`.
- Mode: for our abilities, the module definition or the registered annotations. For others, the mode in a bridge profile file (enabled or not); `core/get-*` and `core/*-query` are reads; anything else counts as a write. Never trust another plugin's `readonly`.
- **Targets:** a map from ability name to `fn( $input )` returning `array( 'posts' => int[], 'types' => string[], 'areas' => string[] )`, or null for unknown. Collect it with the filter `wpcmcp_guardrail_targets`, so later modules add their own. Ship entries for every present write: all legacy tools, P01's `page-duplicate`, content, terms, WPML (source and translation), SEO, media, menus, forms, redirects (the post behind the source URL), `revision-restore`, `checkpoint-restore` (through `WPCMCP_Checkpoint_Info::describe()`), the WooCommerce profiles and `elementor/manage-site-parts` (area `templates`). Revisions and autosaves resolve to their parent. A create resolves to its post type.
- **Fail closed:** when any `post`, `front_page`, `post_type` or `area` rule exists and the target is null, the ability has no entry, or its resolver throws, refuse with `wpcmcp_guardrail_unresolved`. A corrupt option or constant refuses every write with `wpcmcp_guardrails_corrupt` until an administrator repairs it.
- **Layer 2:** in `WPCMCP_Guard::run_write()`, before the first `read`, also for `dry_run`: `$allowed = apply_filters( 'wpcmcp_guard_write_allowed', true, $spec );` and return it if it is a `WP_Error`. The module checks the resolved `resource_type` and `resource_id` there.
- While any rule exists, refuse for everyone the tools that could go around it: `code-run-*`, `code-query-sql` when it writes, `backup-restore`, `plugin-create-managed`, `plugin-update-managed-file`, `plugin-activate`. With `managed_code` = `block`, refuse the last three for users with the service role even without rules. The default is `allow`, as today. `theme-update-managed-file` writes only `style.css` and `theme.json`; it needs no block.
- Refusal: `wpcmcp_guardrail_blocked`, 403, with `rule_id` and `note`. Audit it with status `denied`.
- Ability `guardrail-list`, mode `read`, capability `edit_pages`: rules, `locked`, `managed_code`, and the plain limits listed below. Fill `wpcmcp_active_guardrails` for SC1.

## Do not

- No ability that creates, changes or removes a rule.
- No bypass flag, not for administrators either: they change the rule in wp-admin.
- Do not claim more than it does. It does not cover wp-admin, core REST (`/wp/v2`), WP-CLI, other plugins' own code, or a direct database change. Say so in `guardrail-list` and the docs.

## Files you own

- `wp-control-mcp/modules/guardrails/**` (new)
- `docs/abilities/guardrails.md` (replace the F03 stub)
- `wp-control-mcp/includes/class-wpcmcp-guard.php` (only the one filter call)
- `tests/acceptance/GR1-guardrails-test.php` (new)
- `tests/staging/phase9/GR1.sh` (new)

## Official documentation

Read these before you write code. Report any difference from this task.

- <https://developer.wordpress.org/apis/abilities-api/hooks/>
- <https://github.com/WordPress/wordpress-develop/blob/7.0/src/wp-includes/abilities-api/class-wp-ability.php>

## Acceptance criteria

- A test loads the whole plugin, walks every registered ability whose mode is not `read` or `meta`, and fails when one has neither a target entry nor a place in the blocked list. Later modules cannot forget it.
- With no rules, no behaviour changes and all earlier tests pass.
- `bash tests/verify.sh` passes, and no file outside your list changed.

## Test cases

Write `tests/acceptance/GR1-guardrails-test.php` from this list before the code, and commit it while it fails. Cover every line:

- Front page rule: refused through `wordpress-update-page`, `content-update`, `elementor-update-widget`, `content-set-status`, `seo-update-meta`, `wordpress-trash-page`, `checkpoint-restore`, `revision-restore` and a bridged write.
- A batch in `tools-execute`: the blocked call returns the guardrail code.
- The front page changes in the settings: the rule follows it.
- A write to the WPML translation of a protected page: refused. Another page: works.
- `post_type` rule on `page`: create is refused.
- External write without a target entry: `unresolved` when a rule exists, works when none does.
- A resolver that throws: refused.
- Corrupt option, corrupt constant: every write refused, reads work.
- A locked rule stays after `save()` without it.
- `save()` without `manage_options`: refused, nothing stored.
- Any rule: `code-run-php`, `backup-restore` and `plugin-activate` are refused.
- `managed_code` = `block`: refused for the service role, works for an administrator.
- Dry run of a blocked write: refused.
- Each refusal is audited as `denied` with the rule ID.
- A permission failure stays `ability_invalid_permissions` and does not reveal a rule.

## Staging check

Protect the staging front page, try six different tools and one bridged Elementor write, compare the page hash, then remove the rule.

## Commands

```bash
export PHP=C:/php/php.exe PYTHON=python
bash tests/acceptance/run.sh GR1
bash tests/verify.sh
git diff --stat origin/phase8/integration...HEAD
bash tests/staging/phase9/run.sh GR1   # only with staging credentials
```

## Report

- Commit hash, and the output of the commands above, unedited.
- The first test run, showing the failures before the code.
- What was tested only with stubs, what was seen on a real site (with versions), and what was not tested.
- Differences between the official documentation and this task.
