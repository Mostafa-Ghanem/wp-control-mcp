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
	}
}

class WPT_O01_Request {
	private $route;
	private $method;
	private $json;
	public function __construct( $route, $method, $json ) { $this->route = $route; $this->method = $method; $this->json = $json; }
	public function get_route() { return $this->route; }
	public function get_method() { return $this->method; }
	public function get_json_params() { return $this->json; }
}

function oauth_request( $uri, $authorization = null, $redirect_authorization = null ) {
	$_SERVER['REQUEST_URI'] = $uri;
	unset( $_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] );
	if ( null !== $authorization ) { $_SERVER['HTTP_AUTHORIZATION'] = $authorization; }
	if ( null !== $redirect_authorization ) { $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = $redirect_authorization; }
	$_GET = array();
}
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
check( 'no token receives 401 with the metadata URL', is_wp_error( $missing ) && 401 === err( $missing, 'status' ) && false !== strpos( $missing->get_error_data()['headers']['WWW-Authenticate'] ?? '', $metadata_url ), $missing );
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

finish();
