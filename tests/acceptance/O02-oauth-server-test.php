<?php
/** O02: browser authorization, one-time codes, refresh-token rotation and safe client discovery. */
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
if ( ! function_exists( 'wp_verify_nonce' ) ) {
	function wp_verify_nonce( $nonce, $action = -1 ) { return 'valid-oauth-consent' === $nonce ? 1 : false; }
}
if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		$GLOBALS['oauth_http_requests'][] = $url;
		return array( 'response' => array( 'code' => 200 ), 'headers' => array( 'content-type' => 'application/json' ), 'body' => '{}' );
	}
}
/** Named locks, and the one query shape that the cleanups use. */
class WPT_O02_WPDB {
	public $options = 'wp_options';
	public $locks = array();
	public $refuse_locks = false;
	public $before_lock = null;
	public function esc_like( $value ) { return addcslashes( $value, '_%\\' ); }
	public function prepare( $query, ...$args ) {
		return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
	}
	public function get_var( $query ) {
		if ( preg_match( "/GET_LOCK\( '([^']+)'/", $query, $m ) ) {
			if ( $this->before_lock ) { // What another request does just before this one gets the lock.
				$other = $this->before_lock;
				$this->before_lock = null;
				$other();
			}
			if ( $this->refuse_locks || isset( $this->locks[ $m[1] ] ) || strlen( $m[1] ) > 64 ) { return '0'; }
			$this->locks[ $m[1] ] = true;
			return '1';
		}
		if ( preg_match( "/RELEASE_LOCK\( '([^']+)'/", $query, $m ) ) { unset( $this->locks[ $m[1] ] ); return '1'; }
		return null;
	}
	public function get_col( $query ) {
		preg_match( "/LIKE '([^']*)%'/", $query, $like );
		preg_match( "/option_name > '([^']*)'/", $query, $after );
		preg_match( '/LIMIT (\d+)/', $query, $limit );
		$prefix = isset( $like[1] ) ? stripslashes( $like[1] ) : '';
		$names  = array_values( array_filter( array_keys( $GLOBALS['wps']['options'] ), static function ( $name ) use ( $prefix, $after ) {
			return 0 === strpos( $name, $prefix ) && ( ! isset( $after[1] ) || strcmp( $name, $after[1] ) > 0 );
		} ) );
		if ( isset( $after[1] ) ) { sort( $names, SORT_STRING ); }
		return array_slice( $names, 0, isset( $limit[1] ) ? (int) $limit[1] : null );
	}
}
$GLOBALS['wpdb'] = new WPT_O02_WPDB();

$o02_phase = isset( $argv[1] ) ? (string) $argv[1] : '';
if ( ! function_exists( 'is_user_logged_in' ) ) { function is_user_logged_in() { return ! empty( $GLOBALS['wps']['user'] ); } }
if ( ! function_exists( 'wp_create_nonce' ) ) { function wp_create_nonce( $action = -1 ) { return 'valid-oauth-consent'; } }
if ( ! function_exists( 'wp_http_validate_url' ) ) { function wp_http_validate_url( $url ) { return $url; } }
if ( ! function_exists( 'wp_login_url' ) ) { function wp_login_url( $target = '' ) { return 'https://example.test/wp-login.php?redirect_to=' . rawurlencode( $target ); } }
if ( ! function_exists( 'wp_safe_redirect' ) ) { function wp_safe_redirect( $url ) { echo 'LOGIN ' . $url; return true; } }
if ( 'plain-permalinks' === $o02_phase || 'plain-login' === $o02_phase ) {
	function rest_url( $path = '' ) { return 'https://example.test/index.php?rest_route=/' . $path; }
} elseif ( ! function_exists( 'rest_url' ) ) {
	function rest_url( $path = '' ) { return 'https://example.test/wp-json/' . $path; }
}
if ( ! function_exists( 'esc_attr' ) ) { function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); } }
if ( ! function_exists( 'esc_url' ) ) { function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES ); } }
// Enough of cURL for the address check to get as far as the addresses.
if ( ! function_exists( 'curl_init' ) ) { function curl_init() { return null; } }
if ( ! function_exists( 'curl_exec' ) ) { function curl_exec( $handle ) { return false; } }
foreach ( array( 'CURLOPT_PROXY' => 10004, 'CURLOPT_FOLLOWLOCATION' => 52, 'CURLOPT_RESOLVE' => 10203 ) as $name => $value ) {
	if ( ! defined( $name ) ) { define( $name, $value ); }
}
class WPT_O02_Request {
	public $query = array(), $form = array(), $json = null;
	public function get_params() { return array_merge( $this->query, $this->form, (array) $this->json ); }
	public function get_body_params() { return $this->form; }
	public function get_json_params() { return $this->json; }
	public function get_header( $name ) { return null === $this->json ? 'application/x-www-form-urlencoded' : 'application/json'; }
	public function get_body() { return http_build_query( $this->form ); }
}

load_module( 'oauth-resource' );
load_module( 'oauth-server' );
WPCMCP_OAuth_Server::boot();
manifest_check( 'oauth-server' );

$GLOBALS['oauth_users'] = array( 7 => (object) array( 'ID' => 7, 'roles' => array( 'administrator' ) ) );
$GLOBALS['oauth_http_requests'] = array();
$GLOBALS['wps']['user'] = 7;
$mcp = WPCMCP_OAuth_Resource::endpoint_url( 'mcp' );
$meta = WPCMCP_OAuth_Resource::endpoint_url( 'meta' );
$client_id = 'o02-acceptance-client';
$redirect_uri = 'https://client.example/oauth/callback';
$GLOBALS['wps']['options'][ WPCMCP_OAuth_Server::CLIENTS_OPTION ] = array(
	$client_id => array(
		'client_id'     => $client_id,
		'client_name'   => 'O02 Acceptance Client',
		'redirect_uris' => array( $redirect_uri ),
		'scopes'        => array( 'read', 'write', 'danger' ),
	),
);

if ( '' !== $o02_phase ) {
	$params = o02_authorization_params();
	$route  = 'other-route' === $o02_phase || 'plain-permalinks' === $o02_phase ? '/wp/v2/posts' : '/wp-control-mcp/v1/oauth/authorize';
	$_GET   = $params;
	$_SERVER['REQUEST_METHOD'] = 'GET';
	$_SERVER['QUERY_STRING']   = http_build_query( $params );
	$_SERVER['REQUEST_URI']    = false !== strpos( $o02_phase, 'plain' ) ? '/index.php?rest_route=' . rawurlencode( $route ) . '&' . http_build_query( $params ) : parse_url( rest_url( ltrim( $route, '/' ) ), PHP_URL_PATH ) . '?' . http_build_query( $params );
	if ( false !== strpos( $o02_phase, 'login' ) ) {
		$GLOBALS['wps']['user'] = 0;
	}
	if ( 'login-fetch' === $o02_phase ) {
		$_GET['client_id'] = 'https://public.example/client.json';
		WPCMCP_OAuth_Server::$lookup = static function () { echo 'LOOKUP '; return array(); };
	}
	WPCMCP_OAuth_Server::maybe_serve_request( (object) array( 'query_vars' => array( 'rest_route' => $route ) ) );
	echo '#CONTINUED';
	exit;
}
function o02_phase( $name ) {
	$process = proc_open( array( PHP_BINARY, __FILE__, $name ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	$text    = stream_get_contents( $pipes[1] );
	proc_close( $process );
	return $text;
}

$metadata_document = WPCMCP_OAuth_Server::metadata_document();
check( 'authorization metadata advertises code, refresh, PKCE S256 and the same-site issuer', home_url( '/' ) === ( $metadata_document['issuer'] ?? null ) && array( 'code' ) === ( $metadata_document['response_types_supported'] ?? null ) && array( 'authorization_code', 'refresh_token' ) === ( $metadata_document['grant_types_supported'] ?? null ) && array( 'S256' ) === ( $metadata_document['code_challenge_methods_supported'] ?? null ) );
$GLOBALS['wps_home'] = 'https://example.test/wp';
check( 'the server metadata of a site in a subdirectory is at the root of the host (RFC 8414)', 'https://example.test/.well-known/oauth-authorization-server/wp' === WPCMCP_OAuth_Server::metadata_url(), WPCMCP_OAuth_Server::metadata_url() );
unset( $GLOBALS['wps_home'] );
check( 'dynamic registration is disabled by default', ! isset( $metadata_document['registration_endpoint'] ) && is_wp_error( WPCMCP_OAuth_Server::register_dynamic_client( array() ) ) );

$loopback_client = WPCMCP_OAuth_Server::save_admin_client( 'o02-loopback-client', 'Loopback Client', array( 'http://127.0.0.1:43111/oauth/callback' ), array( 'read' ) );
$loopback_params = o02_authorization_params();
$loopback_params['client_id'] = 'o02-loopback-client';
$loopback_params['redirect_uri'] = 'http://127.0.0.1:51422/oauth/callback';
$loopback_params['scope'] = 'read';
check( 'registered loopback redirect may use a different port only', true === $loopback_client && is_array( WPCMCP_OAuth_Server::validate_authorization_request( $loopback_params ) ) );
$loopback_params['redirect_uri'] = 'http://127.0.0.1:51422/other-path';
check( 'loopback redirect path still has to match exactly', is_wp_error( WPCMCP_OAuth_Server::validate_authorization_request( $loopback_params ) ) );

$GLOBALS['wps']['options'][ WPCMCP_OAuth_Server::DYNAMIC_OPTION ] = '1';
$dynamic_client = WPCMCP_OAuth_Server::register_dynamic_client( array(
	'client_name'                => 'Dynamic Acceptance Client',
	'redirect_uris'              => array( 'https://dynamic.example/oauth/callback' ),
	'response_types'             => array( 'code' ),
	'grant_types'                => array( 'authorization_code', 'refresh_token' ),
	'token_endpoint_auth_method' => 'none',
	'scope'                      => 'read',
) );
check( 'administrator enabled optional RFC 7591 registration works for a public code client', is_array( $dynamic_client ) && ! empty( $dynamic_client['client_id'] ) );
unset( $GLOBALS['wps']['options'][ WPCMCP_OAuth_Server::DYNAMIC_OPTION ] );

function o02_challenge( $verifier ) {
	return rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' );
}
function o02_authorization_params( $resource = null ) {
	$verifier = 'o02-test-verifier-with-enough-entropy-1234567890';
	return array(
		'response_type'         => 'code',
		'client_id'             => 'o02-acceptance-client',
		'redirect_uri'          => 'https://client.example/oauth/callback',
		'scope'                 => 'read write',
		'state'                 => 'state-for-this-test',
		'code_challenge'        => o02_challenge( $verifier ),
		'code_challenge_method' => 'S256',
		'resource'              => null === $resource ? WPCMCP_OAuth_Resource::endpoint_url( 'mcp' ) : $resource,
	);
}
function o02_issue_code( $resource = null ) {
	$params = o02_authorization_params( $resource );
	$params['decision'] = 'approve';
	$params['_wpnonce'] = 'valid-oauth-consent';
	$result = WPCMCP_OAuth_Server::complete_consent( $params, 7 );
	if ( is_wp_error( $result ) || empty( $result['redirect'] ) ) { return ''; }
	$query = array();
	parse_str( (string) parse_url( $result['redirect'], PHP_URL_QUERY ), $query );
	return isset( $query['code'] ) ? $query['code'] : '';
}
function o02_token_from_code( $code, $resource = null ) {
	$verifier = 'o02-test-verifier-with-enough-entropy-1234567890';
	return WPCMCP_OAuth_Server::token( array(
		'grant_type'    => 'authorization_code',
		'client_id'     => 'o02-acceptance-client',
		'code'          => $code,
		'redirect_uri'  => 'https://client.example/oauth/callback',
		'code_verifier' => $verifier,
		'resource'      => null === $resource ? WPCMCP_OAuth_Resource::endpoint_url( 'mcp' ) : $resource,
	) );
}

$missing_pkce = o02_authorization_params();
unset( $missing_pkce['code_challenge'] );
check( 'authorization without PKCE is refused', is_wp_error( WPCMCP_OAuth_Server::validate_authorization_request( $missing_pkce ) ) );
$plain_pkce = o02_authorization_params();
$plain_pkce['code_challenge_method'] = 'plain';
check( 'plain PKCE is refused', is_wp_error( WPCMCP_OAuth_Server::validate_authorization_request( $plain_pkce ) ) );

$bad_redirect = o02_authorization_params();
$bad_redirect['redirect_uri'] = 'https://attacker.example/callback';
$bad_redirect_result = WPCMCP_OAuth_Server::validate_authorization_request( $bad_redirect );
check( 'unknown redirect is an error page result without a client redirect', is_wp_error( $bad_redirect_result ) && ! is_array( $bad_redirect_result ), $bad_redirect_result );

$no_nonce = o02_authorization_params();
$no_nonce['decision'] = 'approve';
unset( $no_nonce['_wpnonce'] );
check( 'consent without a nonce is refused', is_wp_error( WPCMCP_OAuth_Server::complete_consent( $no_nonce, 7 ) ) );

$wrong_resource_code = o02_issue_code( $meta );
$wrong_resource = o02_token_from_code( $wrong_resource_code, $mcp );
check( 'token exchange with a different resource is refused', is_wp_error( $wrong_resource ), $wrong_resource );

$redirect_bound_code = o02_issue_code();
$missing_redirect = WPCMCP_OAuth_Server::token( array(
	'grant_type'    => 'authorization_code',
	'client_id'     => $client_id,
	'code'          => $redirect_bound_code,
	'code_verifier' => 'o02-test-verifier-with-enough-entropy-1234567890',
	'resource'      => $mcp,
) );
$redirect_bound_success = o02_token_from_code( $redirect_bound_code );
check( 'authorization code exchange requires the exact redirect URI', is_wp_error( $missing_redirect ) && is_array( $redirect_bound_success ) && ! empty( $redirect_bound_success['access_token'] ) );

$bound_code = o02_issue_code();
$wrong_verifier = WPCMCP_OAuth_Server::token( array(
	'grant_type'    => 'authorization_code',
	'client_id'     => $client_id,
	'code'          => $bound_code,
	'redirect_uri'  => $redirect_uri,
	'code_verifier' => 'different-code-verifier-value-123456789012345678',
	'resource'      => $mcp,
) );
$wrong_code_client = WPCMCP_OAuth_Server::token( array(
	'grant_type'    => 'authorization_code',
	'client_id'     => 'another-client',
	'code'          => $bound_code,
	'redirect_uri'  => $redirect_uri,
	'code_verifier' => 'o02-test-verifier-with-enough-entropy-1234567890',
	'resource'      => $mcp,
) );
$bound_success = o02_token_from_code( $bound_code );
check( 'authorization code rejects a different PKCE verifier', is_wp_error( $wrong_verifier ), $wrong_verifier );
check( 'authorization code rejects a different client', is_wp_error( $wrong_code_client ), $wrong_code_client );
check( 'a valid verifier and client can still redeem after invalid exchanges', is_array( $bound_success ) && ! empty( $bound_success['access_token'] ) );

$one_time_code = o02_issue_code();
$one_time_record = get_option( WPCMCP_OAuth_Server::CODE_PREFIX . hash( 'sha256', $one_time_code ), false );
$first_tokens = o02_token_from_code( $one_time_code );
$GLOBALS['wps']['options'][ WPCMCP_OAuth_Server::CODE_PREFIX . hash( 'sha256', $one_time_code ) ]['expires_at'] = time() - 1;
$replay = o02_token_from_code( $one_time_code );
$first_access_option = WPCMCP_OAuth_Resource::TOKEN_OPTION_PREFIX . hash( 'sha256', $first_tokens['access_token'] ?? '' );
check( 'authorization code is refused on replay', is_wp_error( $replay ), $replay );
check( 'authorization code replay revokes the tokens already issued from it', false === get_option( $first_access_option, false ) );
check( 'authorization codes expire after sixty seconds', is_array( $one_time_record ) && $one_time_record['expires_at'] <= time() + 60 && $one_time_record['expires_at'] > time() - 1 );

$refresh_code = o02_issue_code();
$initial_tokens = o02_token_from_code( $refresh_code );
$refreshed_tokens = WPCMCP_OAuth_Server::token( array(
	'grant_type'    => 'refresh_token',
	'client_id'     => $client_id,
	'refresh_token' => $initial_tokens['refresh_token'] ?? '',
	'resource'      => $mcp,
) );
$reused_refresh = WPCMCP_OAuth_Server::token( array(
	'grant_type'    => 'refresh_token',
	'client_id'     => $client_id,
	'refresh_token' => $initial_tokens['refresh_token'] ?? '',
	'resource'      => $mcp,
) );
$initial_access_option = WPCMCP_OAuth_Resource::TOKEN_OPTION_PREFIX . hash( 'sha256', $initial_tokens['access_token'] ?? '' );
$refreshed_access_option = WPCMCP_OAuth_Resource::TOKEN_OPTION_PREFIX . hash( 'sha256', $refreshed_tokens['access_token'] ?? '' );
$latest_refresh = WPCMCP_OAuth_Server::token( array(
	'grant_type'    => 'refresh_token',
	'client_id'     => $client_id,
	'refresh_token' => $refreshed_tokens['refresh_token'] ?? '',
	'resource'      => $mcp,
) );
check( 'refresh token rotation returns a replacement token', is_array( $refreshed_tokens ) && ! empty( $refreshed_tokens['refresh_token'] ) );
check( 'reusing an old refresh token is refused', is_wp_error( $reused_refresh ), $reused_refresh );
check( 'refresh token reuse revokes the whole family', false === get_option( $initial_access_option, false ) && false === get_option( $refreshed_access_option, false ) && is_wp_error( $latest_refresh ) );

foreach ( array( 'https://127.0.0.1/private-client.json', 'https://169.254.169.254/latest/meta-data', 'https://[::1]/private-client.json' ) as $private_client_id ) {
	WPCMCP_OAuth_Server::resolve_client( $private_client_id );
}
check( 'private client metadata address is rejected before any HTTP request', array() === $GLOBALS['oauth_http_requests'], $GLOBALS['oauth_http_requests'] );

$expired_access = WPCMCP_OAuth_Resource::issue_token( 7, 'cleanup-client', array( 'read' ), $mcp );
$expired_access_hash = hash( 'sha256', $expired_access['access_token'] );
$expired_access_option = WPCMCP_OAuth_Resource::TOKEN_OPTION_PREFIX . $expired_access_hash;
$GLOBALS['wps']['options'][ $expired_access_option ]['expires_at'] = time() - 1;
$cleaned = WPCMCP_OAuth_Resource::cleanup_expired_tokens();
check( 'expired non-autoloaded OAuth resource token options are cleaned up', $cleaned >= 1 && false === get_option( $expired_access_option, false ) );

// ---- Review: the browser page.
$page = o02_phase( 'page' );
check( 'the consent page is shown and WordPress does not add a REST answer to it', false !== strpos( $page, 'O02 Acceptance Client' ) && false === strpos( $page, '#CONTINUED' ), substr( $page, -200 ) );
check( 'the consent page names the host that gets the code', false !== strpos( $page, 'client.example' ), $page );
check( 'another route is left alone', '#CONTINUED' === o02_phase( 'other-route' ) );
check( 'with plain permalinks another route is left alone', '#CONTINUED' === o02_phase( 'plain-permalinks' ) );
$login = o02_phase( 'plain-login' );
$target = array();
parse_str( (string) parse_url( substr( $login, 6 ), PHP_URL_QUERY ), $target );
$target = $target['redirect_to'] ?? '';
check( 'the sign-in returns to a complete request, also with plain permalinks', 0 === strpos( $login, 'LOGIN ' ) && 1 === substr_count( $target, '?' ) && 1 === substr_count( $target, 'rest_route=' ) && false !== strpos( $target, 'code_challenge=' ), $login );
$login = o02_phase( 'login-fetch' );
check( 'a visitor who is not signed in cannot make the site fetch an address', 0 === strpos( $login, 'LOGIN ' ), $login );
$policy = new ReflectionMethod( 'WPCMCP_OAuth_Server', 'content_security_policy' );
if ( PHP_VERSION_ID < 80100 ) { $policy->setAccessible( true ); }
check( 'the browser may follow the redirect after the consent form', false !== strpos( $policy->invoke( null, 'https://client.example/oauth/callback' ), "form-action 'self' https://client.example;" ) && false !== strpos( $policy->invoke( null, 'http://127.0.0.1:5000/cb' ), "form-action 'self' http://127.0.0.1:5000;" ) && false !== strpos( $policy->invoke( null, '' ), "form-action 'self';" ) );
check( 'the page still cannot be framed', false !== strpos( $policy->invoke( null, 'https://client.example/cb' ), "frame-ancestors 'none'" ) );

// A registered client may have several redirect hosts: the page must show the one that is used.
$two_hosts = o02_authorization_params();
WPCMCP_OAuth_Server::save_admin_client( 'o02-two-hosts', 'Two Hosts', array( 'https://trusted.example/cb', 'https://other.example/cb' ), array( 'read' ) );
$two_hosts = array_merge( $two_hosts, array( 'client_id' => 'o02-two-hosts', 'scope' => 'read', 'redirect_uri' => 'https://other.example/cb' ) );
$render = new ReflectionMethod( 'WPCMCP_OAuth_Server', 'render_consent_page' );
if ( PHP_VERSION_ID < 80100 ) { $render->setAccessible( true ); }
ob_start();
@$render->invoke( null, WPCMCP_OAuth_Server::validate_authorization_request( $two_hosts ) );
$html = ob_get_clean();
check( 'the page shows the redirect host that is used, not the first one', false !== strpos( $html, '<strong>other.example</strong>' ) && false === strpos( $html, 'trusted.example' ), $html );

// ---- Review: redirect addresses.
WPCMCP_OAuth_Server::save_admin_client( 'o02-localhost', 'Local', array( 'http://localhost/callback' ), array( 'read' ) );
$local = array_merge( o02_authorization_params(), array( 'client_id' => 'o02-localhost', 'scope' => 'read' ) );
foreach ( array(
	'http://localhost:53000/callback'      => true,
	'http://127.0.0.1:53000/callback'      => false,
	'http://localhost:53000/callback?'     => false,
	'http://localhost:53000/callback?x=1'  => false,
	'http://localhost.evil.example/callback' => false,
	'http://localhost:1@evil.example/callback' => false,
	'https://localhost:53000/callback'     => false,
) as $uri => $allowed ) {
	$result = WPCMCP_OAuth_Server::validate_authorization_request( array_merge( $local, array( 'redirect_uri' => $uri ) ) );
	check( 'redirect ' . $uri . ( $allowed ? ' is accepted' : ' is refused' ), $allowed === is_array( $result ), $result );
}

// ---- Review: metadata documents. The addresses are really checked now.
$GLOBALS['oauth_http_requests'] = array();
WPCMCP_OAuth_Server::$lookup = static function ( $host, $type ) {
	$ips = array( 'public.example' => '93.184.216.34', 'private.example' => '10.0.0.5' );
	return DNS_A === $type && isset( $ips[ $host ] ) ? array( array( 'ip' => $ips[ $host ] ) ) : array();
};
WPCMCP_OAuth_Server::resolve_client( 'https://private.example/client.json' );
WPCMCP_OAuth_Server::resolve_client( 'https://127.0.0.1/client.json' );
check( 'a name that points to a private address is not fetched', array() === $GLOBALS['oauth_http_requests'], $GLOBALS['oauth_http_requests'] );
WPCMCP_OAuth_Server::resolve_client( 'https://public.example/client.json' );
check( 'a public address is fetched', array( 'https://public.example/client.json' ) === $GLOBALS['oauth_http_requests'], $GLOBALS['oauth_http_requests'] );
$document = array(
	'client_id'     => 'https://public.example/client.json',
	'client_name'   => 'Desktop app',
	'redirect_uris' => array( 'myapp://callback', 'https://public.example/cb' ),
	'grant_types'   => array( 'authorization_code', 'refresh_token', 'urn:ietf:params:oauth:grant-type:jwt-bearer' ),
);
$normalize = new ReflectionMethod( 'WPCMCP_OAuth_Server', 'normalize_client_metadata' );
if ( PHP_VERSION_ID < 80100 ) { $normalize->setAccessible( true ); }
$result = $normalize->invoke( null, $document, 'https://public.example/client.json' );
check( 'an unsupported redirect or grant in a document is left out, not a reason to refuse the client', is_array( $result ) && array( 'https://public.example/cb' ) === $result['redirect_uris'] && array( 'authorization_code', 'refresh_token' ) === $result['grant_types'], $result );
$document['redirect_uris'] = array( 'myapp://callback' );
check( 'a document without any supported redirect is refused', is_wp_error( $normalize->invoke( null, $document, 'https://public.example/client.json' ) ) );

// ---- Review: two requests at the same time.
$db = $GLOBALS['wpdb'];
$_SERVER['REMOTE_ADDR'] = '203.0.113.10'; // The refusals below must not reach the limit.
$refresh = static function ( $token, $extra = array() ) use ( $client_id, $mcp ) {
	return WPCMCP_OAuth_Server::token( array_merge( array( 'grant_type' => 'refresh_token', 'client_id' => $client_id, 'refresh_token' => $token, 'resource' => $mcp ), $extra ) );
};
$alive = static function ( $tokens ) {
	return is_array( $tokens ) && false !== get_option( WPCMCP_OAuth_Resource::TOKEN_OPTION_PREFIX . hash( 'sha256', $tokens['access_token'] ), false );
};
$code  = o02_issue_code();
$other = null;
$db->before_lock = static function () use ( $code, &$other ) { $other = o02_token_from_code( $code ); };
$mine  = o02_token_from_code( $code );
check( 'a code redeemed by another request in the meantime gives no second token', is_array( $other ) && is_wp_error( $mine ) && ! $alive( $other ), array( $other, $mine ) );
$first = o02_token_from_code( o02_issue_code() );
$other = null;
$db->before_lock = static function () use ( $refresh, $first, &$other ) { $other = $refresh( $first['refresh_token'] ); };
$mine  = $refresh( $first['refresh_token'] );
check( 'a refresh token used by another request in the meantime revokes the family', is_array( $other ) && is_wp_error( $mine ) && ! $alive( $other ) && is_wp_error( $refresh( $other['refresh_token'] ) ), array( $other, $mine ) );
$code = o02_issue_code();
$db->refuse_locks = true;
$busy = o02_token_from_code( $code );
$db->refuse_locks = false;
check( 'without the database lock no token is issued, and the code stays valid', is_wp_error( $busy ) && 503 === err( $busy, 'status' ) && is_array( o02_token_from_code( $code ) ), $busy );
$held = o02_token_from_code( o02_issue_code() );
$db->refuse_locks = true;
$result = WPCMCP_OAuth_Server::revoke( array( 'token' => $held['refresh_token'] ) );
$db->refuse_locks = false;
check( 'a revocation that could not be done is not reported as done', is_wp_error( $result ) && 503 === err( $result, 'status' ), $result );
check( 'a revoked refresh token ends the whole connection', array() === WPCMCP_OAuth_Server::revoke( array( 'token' => $held['refresh_token'] ) ) && ! $alive( $held ) && is_wp_error( $refresh( $held['refresh_token'] ) ) );

// ---- Review: refresh tokens.
$_SERVER['REMOTE_ADDR'] = '203.0.113.11';
$tokens = o02_token_from_code( o02_issue_code() );
$narrow = $refresh( $tokens['refresh_token'], array( 'scope' => 'read' ) );
$wide   = is_array( $narrow ) ? $refresh( $narrow['refresh_token'] ) : $narrow;
check( 'a narrower access token does not narrow the connection', is_array( $narrow ) && 'read' === $narrow['scope'] && is_array( $wide ) && 'read write' === $wide['scope'], $wide );
check( 'a refresh cannot add a scope', is_wp_error( $refresh( $wide['refresh_token'] ?? '', array( 'scope' => 'read write danger' ) ) ) );
$last = $wide;
for ( $i = 0; $i < 1005 && is_array( $last ); $i++ ) {
	foreach ( array_keys( $GLOBALS['wps']['options'] ) as $name ) { // An hour passes between two rotations.
		if ( 0 === strpos( $name, WPCMCP_OAuth_Server::FAMILY_PREFIX ) && ! empty( $GLOBALS['wps']['options'][ $name ]['access_hashes'] ) ) {
			$GLOBALS['wps']['options'][ $name ]['access_hashes'] = array_fill_keys( array_keys( $GLOBALS['wps']['options'][ $name ]['access_hashes'] ), time() - 1 );
		}
	}
	$last = $refresh( $last['refresh_token'] );
}
check( 'a connection does not end after a thousand rotations', is_array( $last ), array( $i, $last ) );

// ---- Review: the endpoints read the body only.
$request = new WPT_O02_Request();
$request->query = array( 'grant_type' => 'refresh_token', 'client_id' => $client_id, 'refresh_token' => is_array( $last ) ? $last['refresh_token'] : '', 'resource' => $mcp );
$result = WPCMCP_OAuth_Server::token( $request );
check( 'a token request with its secrets in the URL is refused', is_wp_error( $result ) && 'unsupported_grant_type' === code( $result ), $result );
$request->form  = $request->query;
$request->query = array();
check( 'the same request as a form works', is_array( $last ) && is_array( WPCMCP_OAuth_Server::token( $request ) ) );

// ---- Review: clients and cleanup.
$tokens = o02_token_from_code( o02_issue_code() );
$removed = is_callable( array( 'WPCMCP_OAuth_Server', 'remove_client' ) ) ? WPCMCP_OAuth_Server::remove_client( $client_id ) : null;
check( 'removing a client ends its connections', true === $removed && ! $alive( $tokens ) && is_wp_error( $refresh( $tokens['refresh_token'] ) ) && is_wp_error( WPCMCP_OAuth_Server::resolve_client( $client_id ) ), $removed );
$GLOBALS['wps']['options'][ WPCMCP_OAuth_Server::DYNAMIC_OPTION ] = '1';
for ( $i = 0; $i < 150; $i++ ) {
	$dynamic = WPCMCP_OAuth_Server::register_dynamic_client( array( 'client_name' => 'D', 'redirect_uris' => array( 'https://d.example/cb' ), 'token_endpoint_auth_method' => 'none' ) );
}
check( 'the number of dynamic clients is limited', is_wp_error( $dynamic ) && count( get_option( WPCMCP_OAuth_Server::CLIENTS_OPTION ) ) < 120 && true === WPCMCP_OAuth_Server::save_admin_client( 'o02-admin-after', 'Admin', array( 'https://a.example/cb' ), array( 'read' ) ), $dynamic );
unset( $GLOBALS['wps']['options'][ WPCMCP_OAuth_Server::DYNAMIC_OPTION ] );
for ( $i = 0; $i < 700; $i++ ) {
	$GLOBALS['wps']['options'][ WPCMCP_OAuth_Server::REFRESH_PREFIX . sprintf( '%064x', $i ) ] = array( 'expires_at' => time() + ( $i < 650 ? 1000 : -1 ) );
	$GLOBALS['wps']['options'][ WPCMCP_OAuth_Resource::TOKEN_OPTION_PREFIX . sprintf( '%064x', $i ) ] = array( 'expires_at' => time() + ( $i < 650 ? 1000 : -1 ) );
}
WPCMCP_OAuth_Server::cleanup_expired();
check( 'the cleanup reaches expired records behind many valid ones', false === get_option( WPCMCP_OAuth_Server::REFRESH_PREFIX . sprintf( '%064x', 699 ), false ) && false !== get_option( WPCMCP_OAuth_Server::REFRESH_PREFIX . sprintf( '%064x', 5 ), false ) );
check( 'so does the cleanup of access tokens', false === get_option( WPCMCP_OAuth_Resource::TOKEN_OPTION_PREFIX . sprintf( '%064x', 699 ), false ) && false !== get_option( WPCMCP_OAuth_Resource::TOKEN_OPTION_PREFIX . sprintf( '%064x', 5 ), false ) );

$_SERVER['REMOTE_ADDR'] = '203.0.113.91';
for ( $attempt = 0; $attempt < 20; $attempt++ ) {
	WPCMCP_OAuth_Server::token( array( 'grant_type' => 'unsupported_grant_type' ) );
}
$limited = WPCMCP_OAuth_Server::token( array( 'grant_type' => 'unsupported_grant_type' ) );
check( 'failed token requests are rate limited after twenty attempts in a minute', is_wp_error( $limited ) && 429 === err( $limited, 'status' ), $limited );

finish();
