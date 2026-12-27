# OAuth protected resource

The `oauth-resource` module protects the existing `/wp-json/wp-control-mcp/mcp` and `/wp-json/wp-control-mcp/meta` endpoints with bearer access tokens while leaving WordPress Application Password authentication available.

Protected Resource Metadata is served at `/.well-known/oauth-protected-resource` followed by the path of the endpoint, for example `/.well-known/oauth-protected-resource/wp-json/wp-control-mcp/meta`. That is the address in the 401 challenge. The address without a path describes `/mcp`. `resource` is always one exact endpoint URL, because clients send it back as the audience of the token they request. The documents also list both endpoints (`resource_endpoints`, our own addition), the scopes `read`, `write` and `danger`, and the same-site authorization server that O02 implements; until O02 is installed that server does not exist. Pretty permalinks are required, and a web server that answers `/.well-known/` itself (often for certificate renewal) must pass these addresses to WordPress.

### A site in a subdirectory

RFC 9728 (section 3) and RFC 8414 put the well-known path directly after the host. A site at `https://example.com/wp/` therefore names `https://example.com/.well-known/oauth-protected-resource/wp/wp-json/wp-control-mcp/mcp`, and its server metadata is at `https://example.com/.well-known/oauth-authorization-server/wp`. Those addresses are outside `/wp/`, so the web server must send them to the WordPress in `/wp/`, also when another site runs at the root. Without this they return 404 and an OAuth client cannot find the sign-in; Application Passwords are not affected. For Apache, put this in the `.htaccess` of the document root, before the rules of WordPress:

```apache
RewriteEngine On
RewriteRule ^\.well-known/oauth-(protected-resource|authorization-server)/wp(/|$) /wp/index.php [L]
```

This must be an internal rewrite, as above, because the plugin compares the address that the client asked for. Check that both addresses return JSON. The rule was not tested on a real server.

Tokens are 32 cryptographically random bytes represented as 64 lowercase hexadecimal characters. WordPress stores a SHA-256 hash in a non-autoloaded option name and stores only the associated user ID, client ID, scope list, resource URL or URLs, and expiry time in that option. Tokens expire after one hour. Revocation deletes the hashed option. An absent, malformed, expired, revoked, unknown, deleted-user, or wrong-resource token receives the same generic 401 body and a `WWW-Authenticate` challenge naming the metadata URL. When a token was sent, the challenge also has `error="invalid_token"`. Expired tokens are refused, but their options are not cleaned up yet.

The internal interface for the OAuth server module is `WPCMCP_OAuth_Resource::issue_token( $user_id, $client_id, $scopes, $resource )` and `WPCMCP_OAuth_Resource::revoke_token( $token )`. A null scope defaults to `read`. Scopes form a ceiling: `read` allows read abilities, `write` allows read and write abilities, and `danger` allows all three modes. The `danger` scope is never added by default. A token may name one exact endpoint URL or both exact URLs; it cannot be used at an endpoint that was not requested. Existing WordPress capability checks still decide what the token's user may do.

Scopes are checked twice. Before the MCP Adapter runs a `tools/call`, the requested tool and the nested `tools-execute` calls are read from the raw request body, and a missing scope gives a JSON-RPC 403 `insufficient_scope` response, so a mixed batch does not run in part. In addition, the permission callback of every registered ability is wrapped, so no other way to run an ability during the request goes around the scope.

The mode comes from the module definition, from the annotations of older abilities, or from the bridge profile of another plugin's ability. An older ability that is marked destructive needs `danger`, and so do `plugin-activate` and `plugin-update-managed-file`, because they put PHP code live. `tools-search` shows these older abilities as `write`. A registered ability without a known mode needs `danger`. Application Passwords have no scope limit.

The module reads `HTTP_AUTHORIZATION` and `REDIRECT_HTTP_AUTHORIZATION`. If the host removes the header before PHP receives it, configure header forwarding. For Apache with `mod_rewrite`, add this before the standard WordPress rewrite rules:

```apache
RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]
```

For Nginx using FastCGI, pass the header in the PHP location:

```nginx
fastcgi_param HTTP_AUTHORIZATION $http_authorization;
```

Tokens in query strings are ignored. A bearer token does not authenticate requests to any other REST route. The route that WordPress runs decides, not the URL: a `rest_route` parameter can replace the route in the URL.
