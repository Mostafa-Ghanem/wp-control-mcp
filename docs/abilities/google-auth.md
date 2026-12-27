# google-auth

Service-account authentication helper for Google Search Console and GA4 read-only modules.

- Module: `wp-control-mcp/modules/google-auth/`, class `WPCMCP_Google_Auth`
- Capability: `wpcmcp_view_insights`, granted to the service role.
- Not covered: no key upload via MCP/option/admin form, no user OAuth consent flow, no Google PHP library.

## Abilities

| Ability | Mode | Input | Output |
|---|---|---|---|
| `grenada-wp-control/google-connection-status` | `read` | `{}` | `configured`, `service_email`, `scopes`, `last_error` |

`last_error` is the problem that stops the connection now, or else the last error of an earlier call (kept for one day, cleared by a successful request).

This module registers no other abilities. It never returns the key file path, private key, JWT assertion, or OAuth access token.

## Configuration

Define the service-account JSON file path in `wp-config.php`:

```php
define( 'WPCMCP_GOOGLE_KEY_FILE', '/secure/path/outside/webroot/service-account.json' );
```

Refused key files:

- Missing, empty, or non-string constant, or path containing null bytes.
- Missing, unreadable, or non-file path.
- A relative path.
- Any path inside `ABSPATH`, `WP_CONTENT_DIR`, the plugin folders, the uploads folder, or `$_SERVER['DOCUMENT_ROOT']`. Both the path as written and the path after `realpath()` are checked, because the web server also serves a link inside the web root that points outside it.
- World-readable files on POSIX systems (`fileperms() & 0004 !== 0`). Skipped on Windows because POSIX mode bits are not meaningful there.
- Non-JSON files, JSON with `type !== 'service_account'`, missing `client_email`, or missing PEM `private_key`.

## PHP helper API

### `WPCMCP_Google_Auth::request( $method, $url, $body = null, $scope = '' )`

- Requires HTTPS, port unset or `443`, no URL userinfo, no backslashes/control characters, and an exact host match in:
  - `searchconsole.googleapis.com`
  - `www.googleapis.com`
  - `analyticsdata.googleapis.com`
  - `oauth2.googleapis.com`
- Requires read-only scopes only:
  - `https://www.googleapis.com/auth/webmasters.readonly`
  - `https://www.googleapis.com/auth/analytics.readonly`
- Signs an RS256 JWT with `openssl_sign()` (`aud`: `https://oauth2.googleapis.com/token`, lifetime: 3600s) and exchanges it via `grant_type=urn:ietf:params:oauth:grant-type:jwt-bearer`.
- Caches access tokens in a transient keyed by `client_email` and normalized scope until 5 minutes (300s) before expiry.
- Sends requests via `wp_remote_request()` with `redirection => 0`, `sslverify => true`, and `timeout => 15`.
- On HTTP `401`, deletes the cached token, refreshes once, and retries once. Persistent `401` fails without looping.
- Parses Google error responses (`error.code` / `error.message` or OAuth `error` / `error_description`) and redacts tokens (also the one that was replaced), JWTs, private keys, and key paths from the message and from `google_code` before returning `WP_Error`. A redirect answer is an error.

## Error codes

| Code | Status | When |
|---|---|---|
| `wpcmcp_google_not_configured` | 503 | `WPCMCP_GOOGLE_KEY_FILE` is not defined or empty. |
| `wpcmcp_google_key_in_webroot` | 500 | Resolved key file path is inside the web root. |
| `wpcmcp_google_key_permissions` | 500 | Key file is world-readable on POSIX systems. |
| `wpcmcp_google_key_unreadable` | 500 | Key file cannot be read. |
| `wpcmcp_google_key_invalid` | 500 | Key file is not a valid service-account JSON or private key cannot be loaded. |
| `wpcmcp_google_openssl_missing` | 500 | PHP OpenSSL extension is not loaded. |
| `wpcmcp_google_host_not_allowed` | 400 | URL is invalid, non-HTTPS, has userinfo/non-443 port, or host is not allowlisted. |
| `wpcmcp_google_scope_not_allowed` | 400 | Scope is empty or not in the read-only allowlist. |
| `wpcmcp_google_method_invalid` | 400 | HTTP method is not allowed. |
| `wpcmcp_google_api_error` | HTTP status, 502 for a redirect | Google returned a status outside 200-299 (redacted message; `google_code` and `retry_after` in the error data. `retry_after` is the Retry-After header in seconds, or null). |
| `wpcmcp_google_request_failed` / `wpcmcp_google_token_request_failed` | 502 | Transport error from `wp_remote_request()`. |

## Notes vs. official documentation

- Google's OAuth 2.0 service-account documentation recommends using official Google client libraries where possible; this task explicitly forbids bundling the Google PHP library and requires manual RS256 JWT signing with `openssl_sign()`.
- Google's token endpoint accepts `https://oauth2.googleapis.com/token` (used here) and `https://www.googleapis.com/oauth2/v4/token`.
- WordPress `wp_remote_request()` defaults to `timeout => 5` and `redirection => 5`; this module explicitly sets `timeout => 15`, `redirection => 0`, and `sslverify => true` so bearer tokens and JWT assertions are never forwarded on redirects.

## Where the token is kept

The access token is a WordPress transient, so it is in the options table (or the object cache) for up to 55 minutes, unencrypted. Anyone who can read the database can use it for reading until it expires. A database backup contains it too. The private key is never stored there.

## Tests

`tests/acceptance/G01-google-auth-test.php` runs against in-memory WordPress HTTP and transient stubs in `tests/lib/wp-stubs.php` (plus local stubs defined in the test file). It has not been run against a live WordPress site or live Google API endpoints.
