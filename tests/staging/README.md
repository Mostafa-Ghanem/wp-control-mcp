# H01 staging smoke test

`smoke.sh` checks the plugin over HTTP against a WordPress staging site. It initializes both MCP servers, verifies the frozen `/mcp` server returns 43 tools and `/meta` returns its three meta-tools, searches for an ability, reads its schemas, creates and reads a draft, updates it with the version from that read, and checks that a stale update is rejected. It also makes one unauthenticated request and expects the server to forbid it.

The script permits `localhost`, `127.0.0.1`, or exact hostnames listed in `STAGING_HOSTS`. The list accepts comma or whitespace separators and does not accept wildcards. It checks the host before its first HTTP request and does not follow redirects.

Set the credentials in the shell environment. Keep the Application Password out of command output and tracked files.

```bash
export SITE_URL=https://staging.example.test
export STAGING_HOSTS=staging.example.test
export WP_USER=staging-editor
export WP_APP_PASSWORD='your WordPress Application Password'
bash tests/staging/smoke.sh
```

The service user needs `edit_pages` to use these MCP servers and must be allowed to create, edit, and delete its draft page. The script force-deletes only the draft it created through the WordPress REST API from an EXIT trap. A cleanup failure makes the command fail, including when another smoke check already failed.

## Acceptance cases

1. **Live or unlisted host:** set `SITE_URL` to a hostname absent from `STAGING_HOSTS`; the script exits before calling curl.
2. **Wrong password:** use an allowed staging host and an invalid `WP_APP_PASSWORD`; the script exits with an HTTP 401 message that points to `WP_USER` and `WP_APP_PASSWORD` without printing either value.
3. **Run twice:** run the script twice with the same staging credentials. Both runs should report the same checks, and each temporary draft should be permanently deleted before the command exits.

```bash
bash tests/staging/smoke.sh
bash tests/staging/smoke.sh
```

## Playground

`blueprint.json` installs and activates the WordPress MCP Adapter and activates the local plugin. It requires mounting `wp-control-mcp/` into Playground at `/wordpress/wp-content/plugins/wp-control-mcp`, for example:

```bash
npx @wp-playground/cli@latest server \
  --blueprint=tests/staging/blueprint.json \
  --mount-before-install="$(pwd)/wp-control-mcp:/wordpress/wp-content/plugins/wp-control-mcp"
```

The CLI may download a PHP build and WordPress. Run this only after the coordinator approves the disk space. The H01 implementation does not launch Playground or download those files.

## MCP Adapter documentation note

The pinned MCP Adapter v0.7.4 guide documents the adapter-created default server at `/wp-json/mcp/mcp-adapter-default-server`, with its three `mcp-adapter-*` tools. This plugin creates two custom servers instead: `/wp-json/wp-control-mcp/mcp` has the existing 43 direct tools, and `/wp-json/wp-control-mcp/meta` has `tools-search`, `tools-get-schemas`, and `tools-execute`. The smoke test follows the documented HTTP session flow: initialize, send the initialized notification, include `Mcp-Session-Id` on later calls, then close the session.

## Phase 9 staging harness (H02)

`tests/staging/phase9/` provides a shared runner (`run.sh <ID>`) and helper library (`lib.sh`) for Phase 9 staging checks. Every script validates `SITE_URL` against `STAGING_HOSTS` (plus `localhost` and `127.0.0.1`) before issuing any HTTP request, reads credentials only from the environment, never follows redirects, and force-deletes any temporary draft it created in an `EXIT` trap.

```bash
export SITE_URL=https://technoprint-egypt.com/wp
export STAGING_HOSTS=technoprint-egypt.com
export WP_USER=staging-service
export WP_APP_PASSWORD='service-user-application-password'
# Optional, for dual-role checks (H02, SC1):
export WP_ADMIN_USER=staging-admin
export WP_ADMIN_APP_PASSWORD='admin-user-application-password'

bash tests/staging/phase9/run.sh H02
bash tests/staging/phase9/run.sh E03
bash tests/staging/phase9/run.sh C04
bash tests/staging/phase9/run.sh V03
bash tests/staging/phase9/run.sh SC1
```

| Check | Purpose |
|---|---|
| `H02` | Read-only probe as service user and administrator; writes sanitized `tests/staging/elementor/site-evidence.json` separating `seen`, `refused`, and `absent` native Elementor abilities, `unfiltered_html`, versions, and LiteSpeed Cache / WP Rocket status. |
| `E03` | Updates a heading on an Elementor draft containing an HTML widget (`<script>` and `<iframe>`), verifies the HTML widget survives byte for byte, checks page render, restores the checkpoint, and verifies before/after `_elementor_data` SHA-256 equality. |
| `C04` | Verifies `wordpress-update-page` still updates normal draft content, refuses `content` on an Elementor draft with `wpcmcp_use_elementor_tools`, and still permits `title` updates on Elementor drafts. |
| `V03` | Updates a widget on an Elementor draft and restores it using `checkpoint-restore` with only `checkpoint_id`. |
| `SC1` | Calls `site-context-get` as service user and administrator and verifies both responses stay at or under 2048 bytes. |

### Elementor 4.4.4 documentation note

Elementor Core 4.4.4 (`modules/mcp/module.php`) registers `elementor/get-structure` and `elementor/get-widget-schema` (singular), alongside `elementor/list-widget-schemas`, rather than `elementor/get-page-structure` or `elementor/get-widget-schemas`. `H02.sh` probes both spellings so the evidence file accurately reflects what the target staging version (e.g. Elementor 4.1.4 + Pro 4.1.1) exposes.

