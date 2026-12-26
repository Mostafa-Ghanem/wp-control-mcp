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
class WPT_O02_WPDB {
	public $options = 'wp_options';
	public function esc_like( $value ) { return addcslashes( $value, '_%\\' ); }
	public function prepare( $query, ...$args ) { return $query; }
	public function get_col( $query ) {
		return array_values( array_filter( array_keys( $GLOBALS['wps']['options'] ), static function ( $name ) { return 0 === strpos( $name, WPCMCP_OAuth_Resource::TOKEN_OPTION_PREFIX ); } ) );
	}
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

$metadata_document = WPCMCP_OAuth_Server::metadata_document();
check( 'authorization metadata advertises code, refresh, PKCE S256 and the same-site issuer', home_url( '/' ) === ( $metadata_document['issuer'] ?? null ) && array( 'code' ) === ( $metadata_document['response_types_supported'] ?? null ) && array( 'authorization_code', 'refresh_token' ) === ( $metadata_document['grant_types_supported'] ?? null ) && array( 'S256' ) === ( $metadata_document['code_challenge_methods_supported'] ?? null ) );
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
$GLOBALS['wpdb'] = new WPT_O02_WPDB();
$cleaned = WPCMCP_OAuth_Resource::cleanup_expired_tokens();
check( 'expired non-autoloaded OAuth resource token options are cleaned up', $cleaned >= 1 && false === get_option( $expired_access_option, false ) );
unset( $GLOBALS['wpdb'] );

$_SERVER['REMOTE_ADDR'] = '203.0.113.91';
for ( $attempt = 0; $attempt < 20; $attempt++ ) {
	WPCMCP_OAuth_Server::token( array( 'grant_type' => 'unsupported_grant_type' ) );
}
$limited = WPCMCP_OAuth_Server::token( array( 'grant_type' => 'unsupported_grant_type' ) );
check( 'failed token requests are rate limited after twenty attempts in a minute', is_wp_error( $limited ) && 429 === err( $limited, 'status' ), $limited );

finish();
