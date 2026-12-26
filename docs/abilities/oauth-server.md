# OAuth server

The `oauth-server` module lets an AI client sign in through a browser and receive scoped bearer and refresh tokens for the existing MCP endpoints. It does not add an MCP ability.

## Endpoints

The RFC 8414 authorization-server metadata document is served at `/.well-known/oauth-authorization-server` with the WordPress home path appended when the site is installed in a subdirectory. It advertises the issuer, authorization, token and revocation endpoints, `authorization_code` and `refresh_token` grants, `code` responses, public clients, and PKCE `S256`.

The browser authorization endpoint uses the WordPress login page when the user is not signed in. The sign-in comes first, so a visitor cannot make the site fetch a client document. After login it shows the client name, the client host, the host that receives the access, and the requested scopes. The `form-action` policy names the address of the client, because browsers also apply it to the redirect after the form. Consent POSTs require a WordPress nonce; the page sends `X-Frame-Options: DENY`, a `frame-ancestors 'none'` CSP, `Referrer-Policy: no-referrer` and no-cache headers.

The token endpoint accepts only authorization-code and refresh-token grants. Token and revocation requests are read from the form body only, never from the URL. The revocation endpoint follows RFC 7009 and returns success for unknown tokens, and 503 when a known connection could not be revoked. After 20 failed token requests in a clock minute from one IP address, that address gets 429; clients of a hosted AI service can share one address. Dynamic registration uses the RFC 7591 endpoint only when an administrator enables it in **Settings → OAuth Clients**, for at most 100 clients.

## Clients and redirects

An administrator can register a client ID, display name, exact redirect URIs and allowed scopes in **Settings → OAuth Clients**, and remove a client there, which also ends its connections. The server also accepts an HTTPS Client ID Metadata Document URL. Metadata requests are limited to 5 KB, must return JSON with the same `client_id`, do not follow redirects, and are refused when any resolved address is private, special-use, loopback or otherwise unsafe. The checked public address is pinned for the HTTP request, and proxy routing is refused.

Redirect URIs must use HTTPS, except for the loopback addresses `http://127.0.0.1`, `http://[::1]` and `http://localhost`. OAuth 2.1 does not recommend `localhost`, but the MCP specification allows it and desktop clients register it. One of these names never matches another. Redirects must match the registered string exactly; only a loopback port can differ. Addresses and grants in a metadata document that this server does not support are left out; at least one supported address must remain. A document without `scope` gets `read` only: to allow more, register that client ID as an administrator. The server rejects an unregistered redirect in the browser and never sends an error redirect to it.

## Tokens

Authorization codes are 256-bit random values stored by SHA-256 hash, expire after 60 seconds and are accepted once. PKCE with `S256` is mandatory. The token request must include the same exact redirect URI, and the code is bound to its client ID, redirect URI, challenge, scopes, resource and signed-in WordPress user. A replay revokes the tokens issued from that code.

Every use of a code or refresh token holds a named database lock (`GET_LOCK`) and reads the record again under it, so two requests at the same time cannot both succeed. Without that lock no token is issued (503).

Access tokens are issued by `oauth-resource`, last one hour and are bound to the requested MCP endpoint URL or the exact pair of `/mcp` and `/meta` URLs. Refresh tokens are random 256-bit values stored by hash and rotate on every use; each successful rotation extends the family lifetime by 30 days. Reusing a rotated refresh token revokes the whole token family, including active access tokens. Refresh grants cannot add scopes or resources. A refresh may ask for a narrower access token; the connection keeps its scopes. Reuse of an old refresh token is noticed for 30 days after it was issued; after that it is only refused.

The scope ceiling is `read`, `write` or `danger`; an omitted scope defaults to `read`, and `danger` is never added implicitly. WordPress capability checks still apply after the scope check.

## Connections and cleanup

The same settings page lists active connections and lets an administrator revoke a family. Expired authorization-server records and O01 bearer-token options are removed by an hourly WordPress cron task. Cleanup scans up to 20 batches of non-autoloaded options for each kind of record.

The module has been tested with this repository's WordPress stubs. It has not been tested against a live WordPress site or a real AI client.
