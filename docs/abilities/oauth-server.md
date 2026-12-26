# OAuth server

The `oauth-server` module lets an AI client sign in through a browser and receive scoped bearer and refresh tokens for the existing MCP endpoints. It does not add an MCP ability.

## Endpoints

The RFC 8414 authorization-server metadata document is served at `/.well-known/oauth-authorization-server` with the WordPress home path appended when the site is installed in a subdirectory. It advertises the issuer, authorization, token and revocation endpoints, `authorization_code` and `refresh_token` grants, `code` responses, public clients, and PKCE `S256`.

The browser authorization endpoint uses the WordPress login page when the user is not signed in. After login it shows the client name, client host and requested scopes. Consent POSTs require a WordPress nonce; the page sends `X-Frame-Options: DENY`, a `frame-ancestors 'none'` CSP, `Referrer-Policy: no-referrer` and no-cache headers.

The token endpoint accepts only authorization-code and refresh-token grants. The revocation endpoint follows RFC 7009 and returns success for unknown tokens. Dynamic registration uses the RFC 7591 endpoint only when an administrator enables it in **Settings → OAuth Clients**.

## Clients and redirects

An administrator can register a client ID, display name, exact redirect URIs and allowed scopes in **Settings → OAuth Clients**. The server also accepts an HTTPS Client ID Metadata Document URL. Metadata requests are limited to 5 KB, must return JSON with the same `client_id`, do not follow redirects, and are refused when any resolved address is private, special-use, loopback or otherwise unsafe. The checked public address is pinned for the HTTP request, and proxy routing is refused.

Redirect URIs must use HTTPS, except for `http://127.0.0.1` and `http://[::1]` loopback addresses. Redirects must match the registered string exactly; only a loopback port can differ. The server rejects an unregistered redirect in the browser and never sends an error redirect to it.

## Tokens

Authorization codes are 256-bit random values stored by SHA-256 hash, expire after 60 seconds and are accepted once. PKCE with `S256` is mandatory. The token request must include the same exact redirect URI, and the code is bound to its client ID, redirect URI, challenge, scopes, resource and signed-in WordPress user. A replay revokes the tokens issued from that code.

Access tokens are issued by `oauth-resource`, last one hour and are bound to the requested MCP endpoint URL or the exact pair of `/mcp` and `/meta` URLs. Refresh tokens are random 256-bit values stored by hash and rotate on every use; each successful rotation extends the family lifetime by 30 days. Reusing a rotated refresh token revokes the whole token family, including active access tokens. Refresh grants cannot add scopes or resources.

The scope ceiling is `read`, `write` or `danger`; an omitted scope defaults to `read`, and `danger` is never added implicitly. WordPress capability checks still apply after the scope check.

## Connections and cleanup

The same settings page lists active connections and lets an administrator revoke a family. Expired authorization-server records and O01 bearer-token options are removed by an hourly WordPress cron task. Cleanup scans bounded batches of non-autoloaded options.

The module has been tested with this repository's WordPress stubs. It has not been tested against a live WordPress site or a real AI client.
