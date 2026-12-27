# admin-setup

Read-only wp-admin setup guide, local health check, on-demand loopback check, and core Site Health integration.

- **Module:** `wp-control-mcp/modules/admin-setup/`
- **Abilities:** none (`tests/manifest/admin-setup.txt` is empty)
- **Page:** **Settings → MCP Setup** (`options-general.php?page=wpcmcp-setup`)
- **Capability:** `manage_options`

## What it provides

1. **Four-step setup guide**
   - **Requirements:** WordPress 6.9+, PHP 7.4+, Abilities API, official WordPress MCP Adapter, HTTPS, pretty permalinks.
   - **Service account:** checks whether a user with the `grenada_mcp_service` role exists and explains how to create one when missing.
   - **Connection:** displays both `/wp-json/wp-control-mcp/meta` and `/wp-json/wp-control-mcp/mcp` URLs from `rest_url()`, the OAuth protected resource metadata URL, and a copyable client configuration snippet using placeholders only.
   - **First call:** shows a sample `grenada-wp-control/site-context-get` call for `/meta`.
   - **Related pages:** links to OAuth Clients, External Profiles, MCP Guardrails, Code Execution Gate, and MCP Audit Log when those modules are loaded.

2. **Local health checks** (`good`, `warning`, or `problem` with one sentence on what to do)
   - WordPress and PHP versions
   - MCP Adapter active
   - Abilities API available
   - HTTPS enabled
   - `WPCMCP_Module_Registry::errors()` (escaped)
   - Pretty permalinks enabled
   - Application Passwords available
   - OAuth modules active
   - Post revisions enabled (`WP_POST_REVISIONS`)
   - Trash retention (`EMPTY_TRASH_DAYS`)
   - Two page cache plugins active at once (via `WPCMCP_Site_Context::cache_plugins()` when available)
   - Managed plugin code allowed for the service account (via `WPCMCP_Guardrails::managed_code_blocked()` when available)
   - Corrupt guardrails configuration (via `WPCMCP_Guardrails::rules()` when available)
   - Code execution gate window open (via `WPCMCP_Code_Gate` when available)

3. **On-demand live check**
   - Runs only on a POST submit with a valid nonce (`wpcmcp_setup_live_check`).
   - Sends unauthenticated `wp_remote_get()` requests to this site's own `/mcp`, `/meta`, and OAuth metadata URLs with `timeout => 5`, `redirection => 0` (redirects are never followed), and no credentials.
   - `/mcp` and `/meta`: HTTP 401 or 403 is `good`; HTTP 2xx without authentication is `problem`; redirects or loopback errors/timeouts are `warning`.
   - OAuth metadata: HTTP 200 with valid JSON is `good`; loopback failures or redirects are `warning`.

4. **Core Site Health**
   - Registers one direct test (`wpcmcp_setup_health`) on `site_status_tests` using only the local checks (no HTTP calls).
   - Maps `problem` → `critical`, `warning` → `recommended`, and all-good → `good`.

## Safety rules

- Works even when every other module is missing.
- Strictly read-only: makes no database writes and changes no settings.
- Never shows or creates a password, token, or key.
- Never sends the site URL to an external service.
