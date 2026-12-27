<?php
/** O01: bind bearer access tokens to the MCP endpoints and enforce their scopes. */
require __DIR__ . '/../lib/harness.php';

if ( ! function_exists( 'add_option' ) ) {
	function add_option( $name, $value, $deprecated = '', $autoload = 'yes' ) {
		if ( array_key_exists( $name, $GLOBALS['wps']['options'] ) ) { return false; }
		$GLOBALS['wps']['options'][ $name ] = $value;
		return true;
	}
}
if ( ! function_exists( 'get_userdata' ) ) {
	function get_userdata( $user_id ) {
		return isset( $GLOBALS['oauth_users'][ (int) $user_id ] ) ? $GLOBALS['oauth_users'][ (int) $user_id ] : false;
	}
}
if ( ! class_exists( 'WP_REST_Response' ) ) {
	class WP_REST_Response {
		public $data;
		public $status;
		public $headers;
		public function __construct( $data = null, $status = 200, $headers = array() ) { $this->data = $data; $this->status = $status; $this->headers = $headers; }
		public function get_data() { return $this->data; }
		public function get_status() { return $this->status; }
		public function get_headers() { return $this->headers; }
		public function header( $key, $value, $replace = true ) { $this->headers[ $key ] = $value; }
	}
}

class WPT_O01_Request {
	private $route;
	private $method;
	private $json;
	private $type;
	public function __construct( $route, $method, $json, $type = 'application/json' ) { $this->route = $route; $this->method = $method; $this->json = $json; $this->type = $type; }
	public function get_body() { return json_encode( $this->json ); }
	public function get_route() { return $this->route; }
	public function get_method() { return $this->method; }
	/** Like WordPress: null unless the content type is JSON. The MCP Adapter reads the raw body either way. */
	public function get_json_params() { return 'application/json' === $this->type ? $this->json : null; }
}

/** WordPress 6.5+: true once rest_api_loaded() has defined REST_REQUEST. */
function wp_is_serving_rest_request() { return ! empty( $GLOBALS['oauth_serving'] ); }
/** The real rest_url() is a fatal error before $wp_rewrite exists, and plugins may ask for the user before that. */
function rest_url( $path = '' ) {
	if ( ! empty( $GLOBALS['oauth_too_early'] ) ) { throw new Error( 'Call to a member function using_index_permalinks() on null' ); }
	return home_url( '/wp-json/' . ltrim( $path, '/' ) );
}
/** Set the request the way WP::parse_request() does: $_POST wins over $_GET, and $_GET over the URL. */
function oauth_request( $uri, $authorization = null, $redirect_authorization = null, $post = array() ) {
	$GLOBALS['oauth_serving'] = true;
	$path  = (string) parse_url( $uri, PHP_URL_PATH );
	parse_str( (string) parse_url( $uri, PHP_URL_QUERY ), $get );
	$route = 0 === strpos( $path, '/wp-json/' ) ? substr( $path, 8 ) : null;
	$route = isset( $post['rest_route'] ) ? $post['rest_route'] : ( isset( $get['rest_route'] ) ? $get['rest_route'] : $route );
	$GLOBALS['wp'] = (object) array( 'query_vars' => null === $route ? array() : array( 'rest_route' => $route ) );
	$_POST = $post;
	$_SERVER['REQUEST_URI'] = $uri;
	unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
	if ( null !== $authorization ) { $_SERVER['HTTP_AUTHORIZATION'] = $authorization; }
	if ( null !== $redirect_authorization ) { $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = $redirect_authorization; }
	$_GET = $get;
}
/** What WordPress sends: rest_convert_error_to_response() keeps code, message, data and status, and drops data['headers']. */
function oauth_sent( $result ) {
	$response = is_wp_error( $result ) ? new WP_REST_Response( array( 'code' => $result->get_error_code(), 'message' => $result->get_error_message(), 'data' => $result->get_error_data() ), $result->get_error_data()['status'] ) : $result;
	return apply_filters( 'rest_post_dispatch', $response, null, null );
}
function oauth_challenge( $result ) { return oauth_sent( $result )->get_headers()['WWW-Authenticate'] ?? ''; }
function oauth_option_for_client( $client_id ) {
	foreach ( $GLOBALS['wps']['options'] as $name => $record ) {
		if ( is_array( $record ) && isset( $record['client_id'] ) && $client_id === $record['client_id'] ) { return $name; }
	}
	return '';
}
function oauth_unauthorized_message() {
	$error = WPCMCP_OAuth_Resource::rest_authentication_errors( null );
	return is_wp_error( $error ) ? $error->get_error_message() : '';
}

load_module( 'oauth-resource' );
manifest_check( 'oauth-resource' );
if ( isset( $argv[1] ) && 'serve' === $argv[1] ) {
	$_SERVER['REQUEST_URI'] = $argv[2]; $_SERVER['REQUEST_METHOD'] = $argv[3];
	if ( isset( $argv[4] ) ) { $GLOBALS['wps_home'] = $argv[4]; }
	WPCMCP_OAuth_Resource::maybe_serve_metadata( null );
	echo 'not served'; exit;
}
$GLOBALS['oauth_users'] = array( 7 => (object) array( 'ID' => 7, 'roles' => array( 'administrator' ) ) );
$GLOBALS['wps']['user'] = 0;
$mcp  = home_url( '/wp-json/wp-control-mcp/mcp' );
$meta = home_url( '/wp-json/wp-control-mcp/meta' );
$metadata_url = home_url( '/.well-known/oauth-protected-resource' );

/* The resource metadata describes both endpoint-specific audiences and the supported scopes. */
$metadata = WPCMCP_OAuth_Resource::metadata_document();
check( 'protected-resource metadata names the MCP endpoints', isset( $metadata['resource_endpoints'] ) && array( $mcp, $meta ) === $metadata['resource_endpoints'], $metadata );
check( 'protected-resource metadata advertises the same-site authorization server', array( home_url( '/' ) ) === ( $metadata['authorization_servers'] ?? null ), $metadata );
check( 'protected-resource metadata advertises read, write, and danger scopes', array( 'read', 'write', 'danger' ) === ( $metadata['scopes_supported'] ?? null ), $metadata );
check( 'metadata endpoint URL is at the required well-known path', $metadata_url === WPCMCP_OAuth_Resource::metadata_url(), WPCMCP_OAuth_Resource::metadata_url() );

/* No token and invalid tokens share one generic 401 body and the same metadata challenge. */
oauth_request( '/wp-json/wp-control-mcp/mcp' );
check( 'no token does not authenticate', false === WPCMCP_OAuth_Resource::determine_current_user( false ) );
$missing = WPCMCP_OAuth_Resource::rest_authentication_errors( null );
check( 'no token receives 401 with the metadata URL', is_wp_error( $missing ) && 401 === err( $missing, 'status' ) && false !== strpos( oauth_challenge( $missing ), $metadata_url ), $missing );
$generic_body = is_wp_error( $missing ) ? $missing->get_error_message() : '';

$wrong_resource = WPCMCP_OAuth_Resource::issue_token( 7, 'wrong-resource-client', array( 'read' ), $meta );
check( 'token is 256-bit random material with a one-hour lifetime', is_array( $wrong_resource ) && preg_match( '/\A[a-f0-9]{64}\z/', $wrong_resource['access_token'] ) && 3600 === $wrong_resource['expires_in'], $wrong_resource );
check( 'database stores only token hashes, never a usable bearer token', is_array( $wrong_resource ) && false === strpos( serialize( $GLOBALS['wps']['options'] ), $wrong_resource['access_token'] ) && '' !== oauth_option_for_client( 'wrong-resource-client' ), $GLOBALS['wps']['options'] );
oauth_request( '/wp-json/wp-control-mcp/mcp', 'Bearer ' . ( $wrong_resource['access_token'] ?? '' ) );
check( 'a /meta token is refused on /mcp', false === WPCMCP_OAuth_Resource::determine_current_user( false ) );
check( 'wrong-resource token returns the same generic 401 body', $generic_body === oauth_unauthorized_message() );
oauth_request( '/wp-json/wp-control-mcp/meta?access_token=' . ( $wrong_resource['access_token'] ?? '' ) );
$_GET['access_token'] = $wrong_resource['access_token'] ?? '';
check( 'query-string token is ignored', false === WPCMCP_OAuth_Resource::determine_current_user( false ) );

/* Resource Indicators may request both endpoint URLs; neither endpoint accepts a token for only the other. */
$both = WPCMCP_OAuth_Resource::issue_token( 7, 'both-client', array( 'read' ), array( $mcp, $meta ) );
oauth_request( '/wp-json/wp-control-mcp/meta', null, 'Bearer ' . ( $both['access_token'] ?? '' ) );
check( 'the redirected Authorization header is accepted on /meta', 7 === WPCMCP_OAuth_Resource::determine_current_user( false ) );
oauth_request( '/wp-json/wp-control-mcp/mcp', 'Bearer ' . ( $both['access_token'] ?? '' ) );
check( 'a token requested for both endpoint URLs works on /mcp', 7 === WPCMCP_OAuth_Resource::determine_current_user( false ) );

/* Expired, revoked, unknown, and deleted-user tokens are all refused with the generic 401 body. */
$expired = WPCMCP_OAuth_Resource::issue_token( 7, 'expired-client', array( 'read' ), $mcp );
$expired_key = oauth_option_for_client( 'expired-client' );
if ( '' !== $expired_key ) { $GLOBALS['wps']['options'][ $expired_key ]['expires_at'] = time() - 1; }
oauth_request( '/wp-json/wp-control-mcp/mcp', 'Bearer ' . ( $expired['access_token'] ?? '' ) );
check( 'expired token is refused', false === WPCMCP_OAuth_Resource::determine_current_user( false ) && $generic_body === oauth_unauthorized_message() );

$revoked = WPCMCP_OAuth_Resource::issue_token( 7, 'revoked-client', array( 'read' ), $mcp );
check( 'token revocation succeeds', is_array( $revoked ) && true === WPCMCP_OAuth_Resource::revoke_token( $revoked['access_token'] ), $revoked );
oauth_request( '/wp-json/wp-control-mcp/mcp', 'Bearer ' . ( $revoked['access_token'] ?? '' ) );
check( 'revoked token is refused', false === WPCMCP_OAuth_Resource::determine_current_user( false ) && $generic_body === oauth_unauthorized_message() );

oauth_request( '/wp-json/wp-control-mcp/mcp', 'Bearer ' . str_repeat( '0', 64 ) );
check( 'unknown token is refused with the generic 401 body', false === WPCMCP_OAuth_Resource::determine_current_user( false ) && $generic_body === oauth_unauthorized_message() );

$deleted = WPCMCP_OAuth_Resource::issue_token( 7, 'deleted-client', array( 'read' ), $mcp );
unset( $GLOBALS['oauth_users'][7] );
oauth_request( '/wp-json/wp-control-mcp/mcp', 'Bearer ' . ( $deleted['access_token'] ?? '' ) );
check( 'deleted user token is refused', false === WPCMCP_OAuth_Resource::determine_current_user( false ) && $generic_body === oauth_unauthorized_message() );
$GLOBALS['oauth_users'][7] = (object) array( 'ID' => 7, 'roles' => array( 'administrator' ) );

/* Scopes add a mode ceiling, while the ability's existing user capability check remains authoritative. */
wp_register_ability( WPT_PREFIX . 'oauth-write-test', array(
	'label' => 'OAuth write test', 'description' => 'Test ability.', 'category' => 'grenada-wp-control',
	'input_schema' => array( 'type' => 'object' ), 'execute_callback' => static function () { $GLOBALS['oauth_write_ran'] = true; return array(); },
	'permission_callback' => static function () { return current_user_can( 'edit_posts' ); },
	'meta' => array( 'wpcmcp' => array( 'mode' => 'write' ) ),
) );
$read_token = WPCMCP_OAuth_Resource::issue_token( 7, 'read-client', array( 'read' ), $meta );
oauth_request( '/wp-json/wp-control-mcp/meta', 'Bearer ' . ( $read_token['access_token'] ?? '' ) );
WPCMCP_OAuth_Resource::determine_current_user( false );
$write_request = new WPT_O01_Request( '/wp-control-mcp/meta', 'POST', array(
	'id' => 31,
	'method' => 'tools/call',
	'params' => array(
		'name' => 'grenada-wp-control-tools-execute',
		'arguments' => array( 'calls' => array( array( 'name' => WPT_PREFIX . 'oauth-write-test', 'arguments' => array() ) ) ),
	),
) );
$GLOBALS['oauth_write_ran'] = false;
$scope_response = WPCMCP_OAuth_Resource::rest_pre_dispatch( null, null, $write_request );
check( 'read scope calling write returns 403 insufficient_scope', $scope_response instanceof WP_REST_Response && 403 === $scope_response->get_status() && 'insufficient_scope' === ( $scope_response->get_data()['error']['data']['error'] ?? '' ), $scope_response );
check( 'scope response preserves its JSON-RPC request id', $scope_response instanceof WP_REST_Response && 31 === ( $scope_response->get_data()['id'] ?? 0 ), $scope_response );
check( 'insufficient_scope challenge names the write scope', $scope_response instanceof WP_REST_Response && false !== strpos( $scope_response->get_headers()['WWW-Authenticate'] ?? '', 'scope="write"' ), $scope_response );
check( 'scope refusal happens before a write callback runs', false === $GLOBALS['oauth_write_ran'] );

$write_token = WPCMCP_OAuth_Resource::issue_token( 7, 'write-client', array( 'write' ), $meta );
oauth_request( '/wp-json/wp-control-mcp/meta', 'Bearer ' . ( $write_token['access_token'] ?? '' ) );
WPCMCP_OAuth_Resource::determine_current_user( false );
$GLOBALS['wps']['caps'] = array();
$GLOBALS['wps']['user'] = 7;
$denied = wp_get_ability( WPT_PREFIX . 'oauth-write-test' )->check_permissions();
check( 'lowered WordPress capability still blocks a token with a sufficient scope', false === $denied, $denied );
$GLOBALS['wps']['caps'] = null;

/* Bearer tokens are ignored on other REST routes; existing Application Password auth is unchanged. */
oauth_request( '/wp-json/wp-control-mcp/mcp', 'Basic dXNlcjpwYXNz' );
check( 'existing Application Password user remains authenticated', 7 === WPCMCP_OAuth_Resource::determine_current_user( 7 ) );
oauth_request( '/wp-json/wp/v2/users', 'Bearer ' . ( $both['access_token'] ?? '' ) );
check( 'Bearer token never authenticates on another REST route', false === WPCMCP_OAuth_Resource::determine_current_user( false ) );

$default_token = WPCMCP_OAuth_Resource::issue_token( 7, 'default-client', null, $mcp );
check( 'danger is not included in default scopes', is_array( $default_token ) && array( 'read' ) === ( $default_token['scope'] ?? null ), $default_token );


/* ---- Only the route WordPress will dispatch counts, not the URL. ---- */
$danger = WPCMCP_OAuth_Resource::issue_token( 7, 'route-client', array( 'read', 'write', 'danger' ), array( $mcp, $meta ) );
$bearer = 'Bearer ' . $danger['access_token'];
oauth_request( '/wp-json/wp-control-mcp/mcp', $bearer, null, array( 'rest_route' => '/wp/v2/users' ) );
check( 'a posted rest_route cannot take the token to another route', false === WPCMCP_OAuth_Resource::determine_current_user( false ) );
oauth_request( '/wp-json/wp-control-mcp/mcp?rest_route=/wp/v2/users', $bearer );
check( 'a rest_route in the URL cannot take the token to another route', false === WPCMCP_OAuth_Resource::determine_current_user( false ) );
oauth_request( '/index.php?rest_route=/wp-control-mcp/mcp', $bearer );
check( 'the endpoint works through the rest_route parameter', 7 === WPCMCP_OAuth_Resource::determine_current_user( false ) );
oauth_request( '/wp-json/wp-control-mcp/mcp/', $bearer );
check( 'the endpoint works with a trailing slash', 7 === WPCMCP_OAuth_Resource::determine_current_user( false ) );
foreach ( array( '/wp-json/wp-control-mcp/mcp/x', '/wp-json/batch/v1', '/wp-json/wp-abilities/v1/abilities', '/wp-admin/admin-ajax.php' ) as $uri ) {
	oauth_request( $uri, $bearer );
	check( "the token does not sign in on $uri", false === WPCMCP_OAuth_Resource::determine_current_user( false ) );
	check( "other routes keep their own errors: $uri", null === WPCMCP_OAuth_Resource::rest_authentication_errors( null ) );
}
oauth_request( '/wp-json/wp-control-mcp/mcp', $bearer );
$GLOBALS['oauth_serving'] = false; $GLOBALS['oauth_too_early'] = true;
try { $early = WPCMCP_OAuth_Resource::determine_current_user( false ); } catch ( Throwable $e ) { $early = $e->getMessage(); }
$GLOBALS['oauth_too_early'] = false;
check( 'a user lookup before the REST request starts is harmless and gives no user', false === $early, $early );
check( 'a user found before the REST request starts is kept', 3 === WPCMCP_OAuth_Resource::determine_current_user( 3 ) );

/* ---- The challenge really leaves the server. ---- */
$GLOBALS['wps']['user'] = 0;
oauth_request( '/wp-json/wp-control-mcp/meta' );
WPCMCP_OAuth_Resource::determine_current_user( false );
$none = WPCMCP_OAuth_Resource::rest_authentication_errors( null );
check( 'the 401 for /meta names the metadata of /meta', false !== strpos( oauth_challenge( $none ), 'resource_metadata="' . $metadata_url . '/wp-json/wp-control-mcp/meta"' ), oauth_challenge( $none ) );
check( 'a request without a token gets no error code', false === strpos( oauth_challenge( $none ), 'error=' ), oauth_challenge( $none ) );
$bodies = array( json_encode( oauth_sent( $none )->get_data() ) ); $challenges = array();
$gone = WPCMCP_OAuth_Resource::issue_token( 7, 'gone', array( 'read' ), $meta ); WPCMCP_OAuth_Resource::revoke_token( $gone['access_token'] );
$old  = WPCMCP_OAuth_Resource::issue_token( 7, 'old', array( 'read' ), $meta ); $GLOBALS['wps']['options'][ oauth_option_for_client( 'old' ) ]['expires_at'] = time();
$else = WPCMCP_OAuth_Resource::issue_token( 7, 'else', array( 'read' ), $mcp );
foreach ( array( $gone['access_token'], $old['access_token'], $else['access_token'], str_repeat( 'a', 64 ), 'short', '' ) as $token ) {
	oauth_request( '/wp-json/wp-control-mcp/meta', 'Bearer ' . $token );
	WPCMCP_OAuth_Resource::determine_current_user( false );
	$sent = oauth_sent( WPCMCP_OAuth_Resource::rest_authentication_errors( null ) );
	$bodies[] = json_encode( $sent->get_data() ); $challenges[] = $sent->get_headers()['WWW-Authenticate'] ?? '';
}
check( 'every refused token gives the same body', 1 === count( array_unique( $bodies ) ), $bodies );
check( 'every refused token gives the same invalid_token challenge', 1 === count( array_unique( $challenges ) ) && false !== strpos( $challenges[0], 'error="invalid_token"' ), $challenges );
$GLOBALS['wps']['user'] = 7;
check( 'an invalid token is refused even when another login exists', 401 === err( WPCMCP_OAuth_Resource::rest_authentication_errors( null ), 'status' ) );
$GLOBALS['wps']['user'] = 0;
oauth_request( '/wp-json/wp-control-mcp/mcp' );
WPCMCP_OAuth_Resource::determine_current_user( false );
$blocked = new WP_Error( 'blocked_by_firewall', 'x', array( 'status' => 429 ) );
check( 'an error of another plugin is kept', $blocked === WPCMCP_OAuth_Resource::rest_authentication_errors( $blocked ) );
$app = new WP_Error( 'incorrect_password', 'x', array( 'status' => 401 ) );
check( 'a wrong Application Password also gets the challenge', $app === WPCMCP_OAuth_Resource::rest_authentication_errors( $app ) && false !== strpos( oauth_challenge( $app ), $metadata_url ), oauth_challenge( $app ) );
oauth_request( '/wp-json/wp/v2/users' );
check( 'other routes get no challenge', '' === oauth_challenge( $app ) );

/* ---- Metadata: "resource" is what clients send back as the token audience. ---- */
$at = static function ( $uri, $method = 'GET', $home = 'https://example.test' ) { return shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' serve ' . escapeshellarg( $uri ) . ' ' . $method . ' ' . escapeshellarg( $home ) ); };
foreach ( array( '' => $mcp, '/wp-json/wp-control-mcp/mcp' => $mcp, '/wp-json/wp-control-mcp/meta' => $meta ) as $suffix => $resource ) {
	$doc = json_decode( (string) $at( '/.well-known/oauth-protected-resource' . $suffix ), true );
	check( "metadata at '$suffix' names one endpoint as resource", $resource === ( $doc['resource'] ?? null ), $doc );
	check( "a token can be issued for the resource at '$suffix'", is_array( WPCMCP_OAuth_Resource::issue_token( 7, 'c', null, $doc['resource'] ?? '' ) ) );
}
check( 'metadata of another path is not served', 'not served' === $at( '/.well-known/oauth-protected-resource/wp-json/wp/v2/users' ) );
check( 'metadata refuses POST', false !== strpos( (string) $at( '/.well-known/oauth-protected-resource', 'POST' ), 'method_not_allowed' ) );
check( 'metadata allows HEAD', false === strpos( (string) $at( '/.well-known/oauth-protected-resource', 'HEAD' ), 'method_not_allowed' ) );

/* ---- A site in a subdirectory: RFC 9728 section 3 puts the well-known path directly after the host. ---- */
foreach ( array( 'https://example.test/wp' => 'https://example.test', 'https://example.test:8443/a/b' => 'https://example.test:8443' ) as $home => $origin ) {
	$GLOBALS['wps_home'] = $home; $base = (string) parse_url( $home, PHP_URL_PATH );
	check( "$home: the root document is at the root of the host", $origin . '/.well-known/oauth-protected-resource' === WPCMCP_OAuth_Resource::metadata_url(), WPCMCP_OAuth_Resource::metadata_url() );
	foreach ( array( 'mcp', 'meta' ) as $name ) {
		$path = '/.well-known/oauth-protected-resource' . $base . '/wp-json/wp-control-mcp/' . $name;
		check( "$home: metadata_url( $name ) has the subdirectory once, after the well-known path", $origin . $path === WPCMCP_OAuth_Resource::metadata_url( $name ), WPCMCP_OAuth_Resource::metadata_url( $name ) );
		$doc = json_decode( (string) $at( $path, 'GET', $home ), true );
		check( "$home: that address serves the document of $name", $home . '/wp-json/wp-control-mcp/' . $name === ( $doc['resource'] ?? null ), $doc );
	}
}
$GLOBALS['wps_home'] = 'https://example.test/wp';
oauth_request( '/wp-json/wp-control-mcp/mcp' );
WPCMCP_OAuth_Resource::determine_current_user( false );
$sub = oauth_challenge( WPCMCP_OAuth_Resource::rest_authentication_errors( null ) );
check( 'the 401 of a site in a subdirectory names that address', false !== strpos( $sub, 'resource_metadata="https://example.test/.well-known/oauth-protected-resource/wp/wp-json/wp-control-mcp/mcp"' ), $sub );
unset( $GLOBALS['wps_home'] );

/* ---- Scopes. ---- */
function oauth_as( $scopes ) {
	$t = WPCMCP_OAuth_Resource::issue_token( 7, 'scope-client', $scopes, array( $GLOBALS['mcp'], $GLOBALS['meta'] ) );
	oauth_request( '/wp-json/wp-control-mcp/meta', 'Bearer ' . $t['access_token'] );
	$GLOBALS['wps']['user'] = WPCMCP_OAuth_Resource::determine_current_user( false );
}
/** Register as WordPress does: wp_register_ability() runs wp_register_ability_args itself. */
function oauth_ability( $name, $meta ) {
	wp_register_ability( $name, array(
		'label' => 'x', 'description' => 'x', 'category' => 'x', 'input_schema' => array( 'type' => 'object' ),
		'execute_callback' => static function () { return array(); }, 'permission_callback' => static function () { return current_user_can( 'edit_posts' ); }, 'meta' => $meta,
	) );
}
function oauth_allowed( $name ) { return true === wp_get_ability( $name )->check_permissions( array() ); }
function oauth_dispatch( $name, $type = 'application/json' ) {
	$body = array( 'jsonrpc' => '2.0', 'id' => 5, 'method' => 'tools/call', 'params' => array( 'name' => str_replace( '/', '-', $name ), 'arguments' => array() ) );
	if ( false === strpos( $name, WPT_PREFIX ) ) { $body['params'] = array( 'name' => 'grenada-wp-control-tools-execute', 'arguments' => array( 'calls' => array( array( 'name' => $name, 'arguments' => array() ) ) ) ); }
	return WPCMCP_OAuth_Resource::rest_pre_dispatch( null, null, new WPT_O01_Request( '/wp-control-mcp/meta', 'POST', $body, $type ) );
}
$mode = static function ( $m ) { return array( 'wpcmcp' => array( 'mode' => $m ) ); };
foreach ( array( 'read', 'write', 'danger' ) as $m ) { oauth_ability( WPT_PREFIX . "scope-$m", $mode( $m ) ); }
oauth_ability( WPT_PREFIX . 'plugin-activate', array( 'annotations' => array( 'readonly' => false, 'destructive' => false ) ) );
oauth_ability( WPT_PREFIX . 'plugin-update-managed-file', array( 'annotations' => array( 'readonly' => false, 'destructive' => false ) ) );
oauth_ability( 'other-plugin/unknown', array( 'annotations' => array( 'readonly' => true ) ) );
oauth_ability( 'other-plugin/claims-meta', $mode( 'meta' ) );
$rank = array( 'read' => 0, 'write' => 1, 'danger' => 2 );
foreach ( array( array( 'read' ), array( 'write' ), array( 'read', 'write' ), array( 'danger' ) ) as $scopes ) {
	oauth_as( $scopes ); $top = max( array_map( static function ( $s ) use ( $rank ) { return $rank[ $s ]; }, $scopes ) );
	foreach ( $rank as $m => $n ) {
		$name = WPT_PREFIX . "scope-$m"; $want = $n <= $top; $label = implode( '+', $scopes ) . " and a $m ability";
		check( "permission check: $label", $want === oauth_allowed( $name ) );
		foreach ( array( 'application/json', 'text/plain' ) as $type ) { $r = oauth_dispatch( $name, $type ); check( "dispatch as $type: $label", $want === ( null === $r ) && ( $want || 403 === $r->get_status() ), $r ); }
	}
}
oauth_as( array( 'read', 'write' ) );
foreach ( array( WPT_PREFIX . 'plugin-activate', WPT_PREFIX . 'plugin-update-managed-file', 'other-plugin/unknown', 'other-plugin/claims-meta' ) as $name ) {
	check( "$name needs danger in the permission check", ! oauth_allowed( $name ) );
	check( "$name needs danger at dispatch", oauth_dispatch( $name ) instanceof WP_REST_Response );
}
check( 'an unknown tool is left to the MCP Adapter', null === oauth_dispatch( WPT_PREFIX . 'no-such-tool' ) );
$GLOBALS['wps']['denied'] = array( 'edit_posts' );
oauth_as( array( 'danger' ) );
check( 'the scope never adds a capability', ! oauth_allowed( WPT_PREFIX . 'scope-read' ) );
$GLOBALS['wps']['denied'] = array();
oauth_request( '/wp-json/wp-control-mcp/meta', 'Basic dXNlcjpwYXNz' );
check( 'an Application Password user is kept', 7 === WPCMCP_OAuth_Resource::determine_current_user( 7 ) );
check( 'an Application Password has no scope limit', oauth_allowed( WPT_PREFIX . 'scope-danger' ) && null === oauth_dispatch( WPT_PREFIX . 'scope-danger' ) );

finish();
