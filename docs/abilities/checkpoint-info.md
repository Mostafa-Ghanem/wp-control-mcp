# checkpoint-info

Shared checkpoint metadata contract. Registers no abilities; instead, it inspects any checkpoint post and attaches an optional `checkpoint` object to ability results and write errors that carry `checkpoint_id`.

- Module: `wp-control-mcp/modules/checkpoint-info/`, class `WPCMCP_Checkpoint_Info`
- Abilities: none.

## `WPCMCP_Checkpoint_Info::describe( $checkpoint_id )`

Returns:

```php
array(
	'id'            => (int) $checkpoint_id,
	'resource_type' => ?string, // type accepted by checkpoint-restore (e.g. 'elementor' for wpcmcp_checkpoint)
	'resource_id'   => ?string,
	'restorable'    => bool,
)
```

Covers all six checkpoint post types (`wpcmcp_state_cp`, `wpcmcp_content_cp`, `wpcmcp_code_cp`, `wpcmcp_checkpoint`, `wpcmcp_seo_ckpt`, `wpcmcp_redir_cp`):

| Post type | `resource_type` | `resource_id` | `restorable` |
|---|---|---|---|
| `wpcmcp_state_cp` | payload `resource_type` | payload `resource_id` | `true` only when payload decodes, passes type checks, is not `external`, and a complete restorer (`read`, `restore`, `same`) is registered on `wpcmcp_checkpoint_restorers` |
| `wpcmcp_content_cp` | stored `page` or `media` | stored numeric ID | `true` only when meta and snapshot match, state is valid, and a complete restorer exists |
| `wpcmcp_checkpoint` | `elementor` | stored `page_id` | `true` only when meta and snapshot match and a complete restorer exists for `elementor` |
| `wpcmcp_code_cp` | meta `_wpcmcp_resource_type` | meta `_wpcmcp_resource_id` | always `false` |
| `wpcmcp_seo_ckpt` | `seo` | payload `page_id` | always `false` |
| `wpcmcp_redir_cp` | `redirect` | `null` | always `false` |

Deleted, non-private, unknown, or corrupt checkpoints return `resource_type: null`, `resource_id: null`, and `restorable: false` without throwing. Saved content, code, Elementor elements, SEO values, and redirect URLs are never returned.

## Ability output and error contract

During `WPCMCP_Checkpoint_Info::boot()`, the module hooks `wp_register_ability_args` at priority `20` for abilities whose name starts with `grenada-wp-control/` and whose `output_schema.properties` includes `checkpoint_id`:

- Adds an optional `checkpoint` object property to `output_schema.properties`. It is never added to `required`, so dry runs (`checkpoint_id: 0`) and `/mcp` required outputs stay unchanged.
- Wraps `execute_callback`:
  - When an array result has `checkpoint_id > 0`, adds `'checkpoint' => WPCMCP_Checkpoint_Info::describe( $checkpoint_id )`.
  - When `checkpoint_id` is `0` (for example a dry run), no `checkpoint` key is added.
  - When a `WP_Error` result has array error data with `checkpoint_id > 0`, adds `'checkpoint'` to the error data.
- Abilities without `checkpoint_id` and abilities belonging to other plugins are left untouched.

## Official WordPress reference

[`wp_register_ability_args`](https://developer.wordpress.org/apis/abilities-api/hooks/) filters `( array $args, string $name )` before an ability is registered with `wp_register_ability()`. This matches the hook signature used here.

## Tests

`tests/acceptance/V03-checkpoint-contract-test.php` tests `describe()`, ability wrapping, dry runs, write errors, restore by ID, permission checks, restorer `public` callbacks, and `elementor_library` restore against the in-memory WordPress stubs.
