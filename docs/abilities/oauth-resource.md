# OAuth protected resource

The `oauth-resource` module protects the existing `/wp-json/wp-control-mcp/mcp` and `/wp-json/wp-control-mcp/meta` endpoints with bearer access tokens while leaving WordPress Application Password authentication available.

Protected Resource Metadata is served at `/.well-known/oauth-protected-resource`. It lists the MCP endpoint URLs and the supported `read`, `write`, and `danger` scopes, and advertises the same-site authorization server issuer that O02 implements at `/.well-known/oauth-authorization-server`.

Tokens are 32 cryptographically random bytes represented as 64 lowercase hexadecimal characters. WordPress stores a SHA-256 hash in a non-autoloaded option name and stores only the associated user ID, client ID, scope list, resource URL or URLs, and expiry time in that option. Tokens expire after one hour. Revocation deletes the hashed option. An absent, malformed, expired, revoked, unknown, deleted-user, or wrong-resource token receives the same generic 401 body and a `WWW-Authenticate` challenge naming the metadata URL.

The internal interface for the OAuth server module is `WPCMCP_OAuth_Resource::issue_token( $user_id, $client_id, $scopes, $resource )` and `WPCMCP_OAuth_Resource::revoke_token( $token )`. A null scope defaults to `read`. Scopes form a ceiling: `read` allows read abilities, `write` allows read and write abilities, and `danger` allows all three modes. The `danger` scope is never added by default. A token may name one exact endpoint URL or both exact URLs; it cannot be used at an endpoint that was not requested. Existing WordPress capability checks still decide what the token's user may do.

The MCP Adapter's `tools/call` request is checked before its handler runs. This is the fallback that returns a JSON-RPC 403 `insufficient_scope` response on WordPress 6.9 and 7.0, where the Abilities API does not provide `wp_ability_permission_result`. WordPress 7.1 and later also use that ability permission filter, so direct ability permission checks receive the same structured error. The fallback inspects the requested tool and the nested `tools-execute` calls before dispatch, preventing a denied write from running as part of a mixed batch.

The module reads `HTTP_AUTHORIZATION` and `REDIRECT_HTTP_AUTHORIZATION`. If the host removes the header before PHP receives it, configure header forwarding. For Apache with `mod_rewrite`, add this before the standard WordPress rewrite rules:

```apache
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
```

For Nginx using FastCGI, pass the header in the PHP location:

```nginx
fastcgi_param HTTP_AUTHORIZATION $http_authorization;
```

Tokens in query strings are ignored. A bearer token does not authenticate requests to any other REST route.
