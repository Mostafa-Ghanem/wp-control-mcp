# guardrails

Rules of the site owner that refuse writes. Module `modules/guardrails/`, class `WPCMCP_Guardrails`.

## guardrail-list

Read. Capability `edit_pages`. Returns `rules` (`id`, `type`, `value`, `note`, `locked`), `managed_code`, `corrupt` and `limits`. No ability creates, changes or removes a rule, and there is no bypass, not for administrators either.

## Rules

| `type` | `value` | Refuses writes that touch |
|---|---|---|
| `ability` | ability name; a name without `/` means `grenada-wp-control/…` | that ability |
| `post` | post ID | that post, its revisions and its WPML translations |
| `front_page` | none | the page that `page_on_front` names at the time of the call, and its translations |
| `post_type` | post type name | any post of that type, and creating one |
| `area` | `kit`, `templates`, `menus`, `redirects`, `plugins` | that area |

`templates` covers `elementor_library` (also creating one), `wp_template` and `wp_template_part`; the active Elementor Kit counts as `kit` only.

## Where rules come from

The option `wpcmcp_guardrails` (`version` 1, `rules`, `managed_code`) and the constant `WPCMCP_GUARDRAILS` in `wp-config.php`. The constant holds a list of rules, or an object with `rules` and `managed_code`, as an array or a JSON string. A rule needs `type`; `value` and `note` as the table says; `id` is optional. Constant rules are `locked` and cannot be removed anywhere.

```php
define( 'WPCMCP_GUARDRAILS', '[{"type":"front_page","note":"The owner edits this by hand."}]' );
```

PHP: `WPCMCP_Guardrails::rules()` (a `WP_Error` when corrupt), `save( $rules, $managed_code )` (needs `manage_options`, stores nothing unless all is valid, audits), `managed_code_blocked()`.

A corrupt option or constant refuses every write with `wpcmcp_guardrails_corrupt`. Saving valid rules repairs the option; a corrupt constant is repaired in `wp-config.php`.

## What is refused

- Layer 1 wraps every registered ability, of every plugin. Layer 2 checks again in `WPCMCP_Guard::run_write()`, also for a dry run.
- `wpcmcp_guardrail_blocked` (403, `rule_id`, `note`): a rule matches.
- `wpcmcp_guardrail_unresolved` (403, `rule_id`, `note`): a post, front page, post type or area rule exists and what the write would change is not known. This includes writes of other plugins without a target entry, regex redirects, redirect changes while Redirection is unavailable, Elementor Pro form writes, and restores of checkpoint types that do not name a post, menu or kit.
- While any rule exists: `code-run-php`, `code-run-sql`, `code-run-wpcli`, `code-query-sql` when it is not plainly one reading statement, `backup-restore`, `plugin-create-managed`, `plugin-update-managed-file`, `plugin-activate`.
- With `managed_code` = `block`: the last three for users with the service role, even without rules. `rule_id` is `managed_code`. The default is `allow`.

Every refusal is audited with status `denied`, the rule ID as the resource, and the ability name.

For another plugin's ability, its `readonly` annotation is not trusted: only the bridge profile files, `core/get-*` and `core/*-query` count as reads.

## Adding a target entry (later modules)

```php
add_filter( 'wpcmcp_guardrail_targets', function ( $map ) {
	$map['grenada-wp-control/example-write'] = function ( $input ) {
		return array( 'posts' => array( (int) $input['post_id'] ) ); // also 'types', 'areas'; null = unknown
	};
	return $map;
} );
```

## Limits

- Not covered: wp-admin, the core REST API (`/wp/v2`), WP-CLI, other plugins' own code, a direct database change.
- Reads are never refused.
- A post rule does not protect what the page shows from elsewhere (templates, global widgets, menus, the kit, theme files, media alt text). `theme-update-managed-file` is not blocked.
- A redirect is tied to a post only when WordPress `url_to_postid()` recognizes the source URL, or the URL is the home page or a WPML language home such as `/ar/`.
- `front_page` uses `page_on_front` even when the site shows latest posts, if an old value is still stored.
- An ability with a custom `ability_class` that uses neither `execute_callback` nor `permission_callback` cannot be wrapped. For a custom class refused in `permission_callback`, WordPress reports `ability_invalid_permissions` instead of the guardrail code.
