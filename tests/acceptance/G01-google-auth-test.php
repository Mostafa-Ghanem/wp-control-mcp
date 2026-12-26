<?php
/** G01: Google service-account authentication and request boundaries. */
require __DIR__ . '/../lib/harness.php';

/* In-memory HTTP and transient stubs (not present in tests/lib/wp-stubs.php). */
$GLOBALS['g01_http_calls']   = array();
$GLOBALS['g01_http_handler'] = null;
$GLOBALS['g01_transients']   = array();

function g01_reset_runtime() {
	$GLOBALS['g01_http_calls']   = array();
	$GLOBALS['g01_http_handler'] = null;
	$GLOBALS['g01_transients']   = array();
}

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		if ( ! isset( $GLOBALS['g01_transients'][ $key ] ) ) {
			return false;
		}
		$entry = $GLOBALS['g01_transients'][ $key ];
		if ( $entry['expires'] > 0 && $entry['expires'] <= time() ) {
			unset( $GLOBALS['g01_transients'][ $key ] );
			return false;
		}
		return $entry['value'];
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['g01_transients'][ $key ] = array(
			'value'   => $value,
			'expires' => $expiration > 0 ? time() + (int) $expiration : 0,
		);
		return true;
	}
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $key ) {
		unset( $GLOBALS['g01_transients'][ $key ] );
		return true;
	}
}
if ( ! function_exists( 'wp_remote_request' ) ) {
	function wp_remote_request( $url, $args = array() ) {
		$GLOBALS['g01_http_calls'][] = array( 'url' => $url, 'args' => $args );
		if ( is_callable( $GLOBALS['g01_http_handler'] ) ) {
			return call_user_func( $GLOBALS['g01_http_handler'], $url, $args );
		}
		return new WP_Error( 'http_request_failed', 'No stub handler configured.' );
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return is_array( $response ) && isset( $response['response']['code'] ) ? (int) $response['response']['code'] : '';
	}
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return is_array( $response ) && isset( $response['body'] ) ? (string) $response['body'] : '';
	}
}
if ( ! function_exists( 'wp_remote_retrieve_headers' ) ) {
	function wp_remote_retrieve_headers( $response ) {
		return is_array( $response ) && isset( $response['headers'] ) ? $response['headers'] : array(); // As in WordPress: an array or an object.
	}
}

function g01_b64url_decode( $data ) {
	$pad = strlen( $data ) % 4;
	if ( $pad > 0 ) {
		$data .= str_repeat( '=', 4 - $pad );
	}
	return base64_decode( strtr( $data, '-_', '+/' ), true );
}

function g01_make_temp_dir() {
	$dir = rtrim( sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'wpcmcp-g01-' . uniqid( '', true );
	if ( ! mkdir( $dir, 0700, true ) && ! is_dir( $dir ) ) {
		echo "FAIL: could not create temp directory\n";
		exit( 1 );
	}
	return $dir;
}

function g01_cleanup_dir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$items = scandir( $dir );
	foreach ( is_array( $items ) ? $items : array() as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}
		$path = $dir . DIRECTORY_SEPARATOR . $item;
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			g01_cleanup_dir( $path );
		} else {
			@unlink( $path );
		}
	}
	@rmdir( $dir );
}

function g01_generate_keypair() {
	$config = array(
		'private_key_bits' => 2048,
		'private_key_type' => OPENSSL_KEYTYPE_RSA,
	);
	$res = openssl_pkey_new( $config );
	if ( false === $res ) {
		// Windows OpenSSL sometimes needs explicit config path when no php.ini is loaded.
		$candidates = array(
			dirname( PHP_BINARY ) . '/extras/ssl/openssl.cnf',
			dirname( PHP_BINARY ) . '/openssl.cnf',
		);
		foreach ( $candidates as $cnf ) {
			if ( is_file( $cnf ) ) {
				$config['config'] = $cnf;
				$res              = openssl_pkey_new( $config );
				if ( false !== $res ) {
					break;
				}
			}
		}
	}
	if ( false === $res ) {
		return null;
	}
	$private_key = '';
	if ( ! openssl_pkey_export( $res, $private_key, null, isset( $config['config'] ) ? array( 'config' => $config['config'] ) : array() ) ) {
		return null;
	}
	$details = openssl_pkey_get_details( $res );
	if ( ! is_array( $details ) || empty( $details['key'] ) ) {
		return null;
	}
	return array(
		'private' => $private_key,
		'public'  => $details['key'],
	);
}

/* Subprocess modes let one test file cover both openssl-present and openssl-missing runs cleanly. */
$mode = isset( $argv[1] ) ? $argv[1] : 'all';

if ( 'key-in-webroot' === $mode ) {
	load_module( 'google-auth' );
	$bad_key = ABSPATH . 'g01-webroot-key.json';
	file_put_contents( $bad_key, json_encode( array( 'type' => 'service_account', 'client_email' => 'bot@proj.iam.gserviceaccount.com', 'private_key' => "-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----\n" ) ) );
	define( 'WPCMCP_GOOGLE_KEY_FILE', $bad_key );
	$res = WPCMCP_Google_Auth::load_service_account();
	@unlink( $bad_key );
	check( 'key file in web root is refused', is_wp_error( $res ) && 'wpcmcp_google_key_in_webroot' === code( $res ), $res );
	$status = call( 'google-connection-status', array() );
	check( 'status reports not configured for webroot key', is_array( $status ) && false === $status['configured'] && null === $status['service_email'], $status );
	$encoded = wp_json_encode( array( $res, $status ) );
	check( 'key path never leaks in webroot error or status', false === strpos( $encoded, 'g01-webroot-key.json' ) && false === strpos( $encoded, 'BEGIN PRIVATE KEY' ) );
	finish();
}

if ( 'openssl-missing' === $mode ) {
	load_module( 'google-auth' );
	check( 'openssl extension is actually absent in subprocess', ! extension_loaded( 'openssl' ) );
	$dir = g01_make_temp_dir();
	$key = $dir . DIRECTORY_SEPARATOR . 'sa.json';
	file_put_contents( $key, json_encode( array( 'type' => 'service_account', 'client_email' => 'bot@proj.iam.gserviceaccount.com', 'private_key' => "-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----\n" ) ) );
	chmod( $key, 0600 );
	define( 'WPCMCP_GOOGLE_KEY_FILE', $key );
	$res = WPCMCP_Google_Auth::get_access_token( 'https://www.googleapis.com/auth/webmasters.readonly' );
	g01_cleanup_dir( $dir );
	check( 'missing openssl returns clear error', is_wp_error( $res ) && 'wpcmcp_google_openssl_missing' === code( $res ), $res );
	finish();
}

if ( 'invalid-json' === $mode ) {
	load_module( 'google-auth' );
	$dir = g01_make_temp_dir();
	$key = $dir . DIRECTORY_SEPARATOR . 'bad.json';
	file_put_contents( $key, json_encode( array( 'type' => 'authorized_user', 'client_id' => 'x' ) ) );
	chmod( $key, 0600 );
	define( 'WPCMCP_GOOGLE_KEY_FILE', $key );
	$res = WPCMCP_Google_Auth::load_service_account();
	g01_cleanup_dir( $dir );
	check( 'non-service-account JSON is refused', is_wp_error( $res ) && 'wpcmcp_google_key_invalid' === code( $res ), $res );
	finish();
}

/* Paths: a link inside the web root is served by the web server even when the file it points to is elsewhere. */
if ( in_array( $mode, array( 'linked-key', 'dotdot-key', 'relative-key', 'world-readable-key' ), true ) ) {
	load_module( 'google-auth' );
	$dir = g01_make_temp_dir();
	$key = $dir . DIRECTORY_SEPARATOR . 'sa.json';
	file_put_contents( $key, json_encode( array( 'type' => 'service_account', 'client_email' => 'bot@proj.iam.gserviceaccount.com', 'private_key' => "-----BEGIN PRIVATE KEY-----\nabc\n-----END PRIVATE KEY-----\n" ) ) );
	chmod( $key, 'world-readable-key' === $mode ? 0644 : 0600 );
	$link = ABSPATH . 'g01-link-' . getmypid();
	$want = '';
	$path = $key;
	if ( 'linked-key' === $mode ) {
		if ( ! @symlink( $dir, $link ) ) { exec( 'mklink /J ' . escapeshellarg( str_replace( '/', '\\', $link ) ) . ' ' . escapeshellarg( $dir ) ); }
		check( 'the link into the key folder works', is_file( $link . '/sa.json' ) );
		$path = $link . '/sa.json';
		$want = 'wpcmcp_google_key_in_webroot';
	} elseif ( 'relative-key' === $mode ) {
		chdir( $dir );
		$path = 'sa.json';
		$want = 'wpcmcp_google_key_invalid';
	} elseif ( 'dotdot-key' === $mode ) {
		// define( ..., __DIR__ . '/../keys/x.json' ) starts with the web root as text, but is outside it.
		$up   = dirname( ABSPATH ) . '/g01-keys-' . getmypid();
		mkdir( $up, 0700 );
		rename( $key, $up . '/sa.json' );
		$path = ABSPATH . '../' . basename( $up ) . '/sa.json';
	} else {
		$want = 'wpcmcp_google_key_permissions';
	}
	define( 'WPCMCP_GOOGLE_KEY_FILE', $path );
	$res = WPCMCP_Google_Auth::load_service_account();
	if ( isset( $up ) ) { g01_cleanup_dir( $up ); }
	if ( 'linked-key' === $mode && ! @rmdir( $link ) ) { @unlink( $link ); }
	g01_cleanup_dir( $dir );
	check( "$mode gives " . ( $want ? $want : 'an account' ), '' === $want ? ! is_wp_error( $res ) : $want === code( $res ), is_wp_error( $res ) ? $res : 'accepted' );
	finish();
}

/* Primary run: load module and verify manifest + basic boundaries. */
load_module( 'google-auth' );
manifest_check( 'google-auth' );

/* Security: only google-connection-status ability exists, read-only. */
$defs = WPCMCP_Module_Registry::definitions();
check( 'only google-connection-status is registered', array_keys( $defs ) === array( WPT_PREFIX . 'google-connection-status' ), array_keys( $defs ) );
check( 'google-connection-status is read mode', 'read' === $defs[ WPT_PREFIX . 'google-connection-status' ]['mode'] );

/* Unconfigured status check. */
set_transient( 'wpcmcp_google_last_error', 'wpcmcp_google_api_error: old', 100 );
$status = call( 'google-connection-status', array() );
check( 'a missing constant is reported instead of an older error', 0 === strpos( (string) $status['last_error'], 'wpcmcp_google_not_configured' ), $status );
$status = call( 'google-connection-status', array() );
check( 'unconfigured status has expected shape', is_array( $status ) && false === $status['configured'] && null === $status['service_email'] && is_array( $status['scopes'] ), $status );

/* Capability check. */
$GLOBALS['wps']['denied'] = array( 'wpcmcp_view_insights' );
$denied = call( 'google-connection-status', array() );
check( 'google-connection-status denies user without capability', 'ability_invalid_permissions' === code( $denied ), $denied );
$GLOBALS['wps']['denied'] = array();

/* Host allowlist and scheme/port/userinfo enforcement. */
$bad_urls = array(
	'https://evil.example/v1/data',
	'http://searchconsole.googleapis.com/webmasters/v3/sites',
	'https://searchconsole.googleapis.com.evil.example/path',
	'https://user:pass@searchconsole.googleapis.com/webmasters/v3/sites',
	'https://searchconsole.googleapis.com:8443/webmasters/v3/sites',
	'https://evil.example\@searchconsole.googleapis.com/path',
);
foreach ( $bad_urls as $bad_url ) {
	$r = WPCMCP_Google_Auth::request( 'GET', $bad_url, null, 'https://www.googleapis.com/auth/webmasters.readonly' );
	check( "disallowed URL refused: $bad_url", is_wp_error( $r ) && 'wpcmcp_google_host_not_allowed' === code( $r ), $r );
}

/* Scope allowlist: read-only only. */
$bad_scope = WPCMCP_Google_Auth::request(
	'GET',
	'https://searchconsole.googleapis.com/webmasters/v3/sites',
	null,
	'https://www.googleapis.com/auth/webmasters'
);
check( 'non-readonly scope is refused', is_wp_error( $bad_scope ) && 'wpcmcp_google_scope_not_allowed' === code( $bad_scope ), $bad_scope );

/* Key file in web root (isolated subprocess because constant can only be defined once). */
$self = escapeshellarg( __FILE__ );
$php  = escapeshellarg( PHP_BINARY );
$out  = array();
$rc   = 0;
exec( "$php $self key-in-webroot 2>&1", $out, $rc );
check( 'subprocess key-in-webroot passed', 0 === $rc, implode( "\n", $out ) );

/* Non-service-account JSON (isolated subprocess). */
$out = array();
$rc  = 0;
exec( "$php $self invalid-json 2>&1", $out, $rc );
check( 'subprocess invalid-json passed', 0 === $rc, implode( "\n", $out ) );

foreach ( array( 'linked-key', 'dotdot-key', 'relative-key', 'world-readable-key' ) as $path_mode ) {
	if ( 'world-readable-key' === $path_mode && '\\' === DIRECTORY_SEPARATOR ) { continue; } // No POSIX mode bits on Windows.
	$out = array();
	$rc  = 0;
	exec( "$php $self $path_mode 2>&1", $out, $rc );
	check( "subprocess $path_mode passed", 0 === $rc, implode( "\n", $out ) );
}

/* Missing openssl check (isolated subprocess with -n). A PHP with openssl compiled in cannot run it. */
$out = array();
$rc  = 0;
exec( "$php -n -r \"exit( extension_loaded( 'openssl' ) ? 1 : 0 );\"", $out, $rc );
if ( 0 === $rc ) {
	exec( "$php -n $self openssl-missing 2>&1", $out, $rc );
	check( 'subprocess openssl-missing passed', 0 === $rc, implode( "\n", $out ) );
} else {
	echo "NOTE: openssl is compiled into this PHP, so the openssl-missing check was not run\n";
}

/* OpenSSL-dependent crypto/token/refresh/error tests. */
if ( ! extension_loaded( 'openssl' ) ) {
	$ext_dll = dirname( PHP_BINARY ) . DIRECTORY_SEPARATOR . 'ext' . DIRECTORY_SEPARATOR . 'php_openssl.dll';
	if ( is_file( $ext_dll ) && 'all' === $mode ) {
		$ext_dir = escapeshellarg( dirname( PHP_BINARY ) . DIRECTORY_SEPARATOR . 'ext' );
		$out     = array();
		$rc      = 0;
		exec( "$php -d extension_dir=$ext_dir -d extension=openssl $self openssl-suite 2>&1", $out, $rc );
		check( 'subprocess openssl-suite passed', 0 === $rc, implode( "\n", $out ) );
		finish();
	}
	check( 'openssl extension available for crypto suite', false, 'run with -d extension_dir=C:/php/ext -d extension=openssl' );
	finish();
}

$pair = g01_generate_keypair();
check( 'generated temporary RSA test key pair', is_array( $pair ), $pair );
if ( ! is_array( $pair ) ) {
	finish();
}

$dir      = g01_make_temp_dir();
$key_file = $dir . DIRECTORY_SEPARATOR . 'service-account.json';
$email    = 'mcp-reader@example-proj.iam.gserviceaccount.com';
$sa_data  = array(
	'type'         => 'service_account',
	'client_email' => $email,
	'private_key'  => $pair['private'],
);
file_put_contents( $key_file, json_encode( $sa_data ) );
@chmod( $key_file, 0600 );
define( 'WPCMCP_GOOGLE_KEY_FILE', $key_file );

/* 1. JWT header, claims, and RS256 signature verify with public key. */
$scope = 'https://www.googleapis.com/auth/webmasters.readonly';
$now   = 1700000000;
$jwt   = WPCMCP_Google_Auth::build_jwt( $sa_data, $scope, $now );
check( 'build_jwt returns 3-part JWT string', is_string( $jwt ) && 2 === substr_count( $jwt, '.' ), $jwt );
if ( is_string( $jwt ) ) {
	list( $h64, $p64, $s64 ) = explode( '.', $jwt );
	$header  = json_decode( g01_b64url_decode( $h64 ), true );
	$payload = json_decode( g01_b64url_decode( $p64 ), true );
	$sig     = g01_b64url_decode( $s64 );
	check( 'JWT header is RS256 JWT', array( 'alg' => 'RS256', 'typ' => 'JWT' ) === $header, $header );
	check( 'JWT iss matches service account email', isset( $payload['iss'] ) && $email === $payload['iss'], $payload );
	check( 'JWT scope matches requested scope', isset( $payload['scope'] ) && $scope === $payload['scope'], $payload );
	check( 'JWT aud is oauth2 token endpoint', isset( $payload['aud'] ) && 'https://oauth2.googleapis.com/token' === $payload['aud'], $payload );
	check( 'JWT iat and exp span 3600s', isset( $payload['iat'], $payload['exp'] ) && $now === $payload['iat'] && ( $now + 3600 ) === $payload['exp'], $payload );
	$verified = openssl_verify( "$h64.$p64", $sig, $pair['public'], OPENSSL_ALGO_SHA256 );
	check( 'JWT RS256 signature verifies with public key', 1 === $verified, $verified );
}

/* Status reports configured with email and allowed scopes, no secrets. */
$status = call( 'google-connection-status', array() );
check( 'configured status reports email and scopes', is_array( $status ) && true === $status['configured'] && $email === $status['service_email'] && in_array( $scope, $status['scopes'], true ), $status );
$status_json = wp_json_encode( $status );
check( 'status never leaks private key or key path', false === strpos( $status_json, 'PRIVATE KEY' ) && false === strpos( $status_json, 'service-account.json' ) );

/* 2. Token reused until near expiry; refreshed on one 401, not in a loop. */
g01_reset_runtime();
$token_counter = 0;
$api_counter   = 0;
$secret_tok_1  = 'ya29.TEST_SECRET_TOKEN_ONE';
$secret_tok_2  = 'ya29.TEST_SECRET_TOKEN_TWO';
$GLOBALS['g01_http_handler'] = function ( $url, $args ) use ( &$token_counter, &$api_counter, $secret_tok_1, $secret_tok_2 ) {
	if ( 'https://oauth2.googleapis.com/token' === $url ) {
		$token_counter++;
		$tok = 1 === $token_counter ? $secret_tok_1 : $secret_tok_2;
		return array(
			'response' => array( 'code' => 200 ),
			'headers'  => array( 'content-type' => 'application/json' ),
			'body'     => json_encode( array( 'access_token' => $tok, 'expires_in' => 3600, 'token_type' => 'Bearer' ) ),
		);
	}
	$api_counter++;
	return array(
		'response' => array( 'code' => 200 ),
		'headers'  => array( 'content-type' => 'application/json' ),
		'body'     => json_encode( array( 'ok' => true ) ),
	);
};

$r1 = WPCMCP_Google_Auth::request( 'GET', 'https://searchconsole.googleapis.com/webmasters/v3/sites', null, $scope );
$r2 = WPCMCP_Google_Auth::request( 'GET', 'https://searchconsole.googleapis.com/webmasters/v3/sites', null, $scope );
check( 'first two API calls succeed', ! is_wp_error( $r1 ) && ! is_wp_error( $r2 ), array( $r1, $r2 ) );
check( 'token is exchanged once and reused from transient', 1 === $token_counter && 2 === $api_counter, array( $token_counter, $api_counter ) );
check( 'API request disables redirects and verifies SSL', 0 === $GLOBALS['g01_http_calls'][1]['args']['redirection'] && true === $GLOBALS['g01_http_calls'][1]['args']['sslverify'] );

/* Token within 5 minutes of expiry triggers refresh. */
foreach ( array_keys( $GLOBALS['g01_transients'] ) as $tkey ) {
	if ( 0 === strpos( $tkey, 'wpcmcp_gtok_' ) ) {
		$GLOBALS['g01_transients'][ $tkey ]['value']['expires_at'] = time() + 200; // < 300s buffer
	}
}
$r3 = WPCMCP_Google_Auth::request( 'GET', 'https://searchconsole.googleapis.com/webmasters/v3/sites', null, $scope );
check( 'token within 5 min of expiry is refreshed', ! is_wp_error( $r3 ) && 2 === $token_counter, array( $r3, $token_counter ) );

/* Single 401 refreshes token once and succeeds on retry. */
g01_reset_runtime();
$token_counter = 0;
$api_counter   = 0;
$GLOBALS['g01_http_handler'] = function ( $url, $args ) use ( &$token_counter, &$api_counter, $secret_tok_1, $secret_tok_2 ) {
	if ( 'https://oauth2.googleapis.com/token' === $url ) {
		$token_counter++;
		$tok = 1 === $token_counter ? $secret_tok_1 : $secret_tok_2;
		return array(
			'response' => array( 'code' => 200 ),
			'headers'  => array(),
			'body'     => json_encode( array( 'access_token' => $tok, 'expires_in' => 3600, 'token_type' => 'Bearer' ) ),
		);
	}
	$api_counter++;
	if ( 1 === $api_counter ) {
		return array(
			'response' => array( 'code' => 401 ),
			'headers'  => array(),
			'body'     => json_encode( array( 'error' => array( 'code' => 401, 'message' => 'Invalid credentials' ) ) ),
		);
	}
	return array(
		'response' => array( 'code' => 200 ),
		'headers'  => array(),
		'body'     => json_encode( array( 'retried' => true ) ),
	);
};
$r401 = WPCMCP_Google_Auth::request( 'GET', 'https://searchconsole.googleapis.com/webmasters/v3/sites', null, $scope );
check( '401 triggers one token refresh and retries once', ! is_wp_error( $r401 ) && 2 === $token_counter && 2 === $api_counter, array( $r401, $token_counter, $api_counter ) );

/* Persistent 401 does NOT loop. */
g01_reset_runtime();
$token_counter = 0;
$api_counter   = 0;
$GLOBALS['g01_http_handler'] = function ( $url, $args ) use ( &$token_counter, &$api_counter, $secret_tok_1, $secret_tok_2 ) {
	if ( 'https://oauth2.googleapis.com/token' === $url ) {
		$token_counter++;
		$tok = 1 === $token_counter ? $secret_tok_1 : $secret_tok_2;
		return array(
			'response' => array( 'code' => 200 ),
			'headers'  => array(),
			'body'     => json_encode( array( 'access_token' => $tok, 'expires_in' => 3600, 'token_type' => 'Bearer' ) ),
		);
	}
	$api_counter++;
	return array(
		'response' => array( 'code' => 401 ),
		'headers'  => array(),
		'body'     => json_encode( array( 'error' => array( 'code' => 401, 'message' => "Rejected $secret_tok_2" ) ) ),
	);
};
$r401_loop = WPCMCP_Google_Auth::request( 'GET', 'https://searchconsole.googleapis.com/webmasters/v3/sites', null, $scope );
check( 'persistent 401 fails after single retry without looping', is_wp_error( $r401_loop ) && 2 === $token_counter && 2 === $api_counter, array( $token_counter, $api_counter ) );

/* 3. Google error body: code and message returned without the token. */
g01_reset_runtime();
$leaked_tok = 'ya29.NEVER_LEAK_ME_TOKEN_XYZ';
$GLOBALS['g01_http_handler'] = function ( $url, $args ) use ( $leaked_tok ) {
	if ( 'https://oauth2.googleapis.com/token' === $url ) {
		return array(
			'response' => array( 'code' => 200 ),
			'headers'  => array(),
			'body'     => json_encode( array( 'access_token' => $leaked_tok, 'expires_in' => 3600, 'token_type' => 'Bearer' ) ),
		);
	}
	return array(
		'response' => array( 'code' => 403 ),
		'headers'  => array(),
		'body'     => json_encode( array(
			'error' => array(
				'code'    => 403,
				'message' => "User lacks permission with token $leaked_tok",
			),
		) ),
	);
};
$rerr = WPCMCP_Google_Auth::request( 'POST', 'https://analyticsdata.googleapis.com/v1beta/properties/123:runReport', array( 'limit' => 1 ), 'https://www.googleapis.com/auth/analytics.readonly' );
check( 'Google error returns code and message', is_wp_error( $rerr ) && 403 === err( $rerr, 'google_code' ) && false !== strpos( $rerr->get_error_message(), 'User lacks permission' ), $rerr );
$err_dump = wp_json_encode( array( $rerr->get_error_code(), $rerr->get_error_message(), $rerr->get_error_data(), call( 'google-connection-status', array() ), audits() ) );
check( 'token never appears in error, status, or audit', false === strpos( $err_dump, $leaked_tok ) && false === strpos( $err_dump, 'PRIVATE KEY' ) );

/* Secrets in every field Google controls: first and second token, JWT, error code. */
function g01_answers( $token_answers, $api_answers ) {
	g01_reset_runtime();
	$GLOBALS['g01_http_handler'] = function ( $url, $args ) use ( &$token_answers, &$api_answers ) {
		$next = 'https://oauth2.googleapis.com/token' === $url ? array_shift( $token_answers ) : array_shift( $api_answers );
		$body = is_callable( $next[1] ) ? call_user_func( $next[1], $args ) : $next[1];
		return array( 'response' => array( 'code' => $next[0] ), 'headers' => array(), 'body' => json_encode( $body ) );
	};
	return WPCMCP_Google_Auth::request( 'GET', 'https://searchconsole.googleapis.com/webmasters/v3/sites', null, 'https://www.googleapis.com/auth/webmasters.readonly' );
}
function g01_dump( $r ) { return json_encode( array( $r->get_error_code(), $r->get_error_message(), $r->get_error_data(), $GLOBALS['g01_transients']['wpcmcp_google_last_error'] ?? null, call( 'google-connection-status', array() ), audits() ) ); }
$tok = function ( $t ) { return array( 200, array( 'access_token' => $t, 'expires_in' => 3600 ) ); };

$r = g01_answers( array( $tok( 'opaque-first-token' ), $tok( 'opaque-second-token' ) ), array( array( 401, array() ), array( 401, array( 'error' => array( 'code' => 401, 'message' => 'Old opaque-first-token, new opaque-second-token' ) ) ) ) );
check( 'after a refresh neither token is in the error', is_wp_error( $r ) && false === strpos( g01_dump( $r ), 'opaque-' ), $r );
$r = g01_answers( array( $tok( 'opaque-first-token' ) ), array( array( 400, array( 'error' => array( 'code' => 'bad opaque-first-token', 'message' => 'Bad' ) ) ) ) );
check( 'the token is not in google_code', is_wp_error( $r ) && false === strpos( g01_dump( $r ), 'opaque-' ), $r );
$sent = '';
$r = g01_answers( array( array( 400, function ( $args ) use ( &$sent ) { parse_str( $args['body'], $p ); $sent = $p['assertion']; return array( 'error' => "invalid_grant $sent", 'error_description' => "Bad assertion $sent" ); } ) ), array() );
check( 'the JWT is not in the error, the code or the status', '' !== $sent && is_wp_error( $r ) && 0 === strpos( (string) err( $r, 'google_code' ), 'invalid_grant' ) && false === strpos( g01_dump( $r ), substr( $sent, 0, 40 ) ), $r );
$r = g01_answers( array( $tok( 'opaque-first-token' ) ), array( array( 403, array( 'error' => array( 'code' => 403, 'message' => 'x' . str_repeat( "\u{0635}", 400 ) ) ) ) ) );
check( 'a long message in Arabic is cut on a character, so the reply is valid JSON', is_wp_error( $r ) && 1 === preg_match( '/^.{300}$/us', $r->get_error_message() ) && false !== g01_dump( $r ), strlen( $r->get_error_message() ) );
$r = g01_answers( array( $tok( 'opaque-first-token' ) ), array( array( 302, array() ) ) );
check( 'a redirect answer is an error, not a result', is_wp_error( $r ) && 302 === err( $r, 'google_code' ) && 502 === err( $r, 'status' ), $r );

/* Retry-After reaches the caller as seconds. WordPress gives the headers as an object that ignores case. */
class G01_Headers implements ArrayAccess {
	private $all;
	public function __construct( $all ) { $this->all = array_change_key_case( $all ); }
	#[\ReturnTypeWillChange]
	public function offsetExists( $k ) { return isset( $this->all[ strtolower( $k ) ] ); }
	#[\ReturnTypeWillChange]
	public function offsetGet( $k ) { return $this->all[ strtolower( $k ) ] ?? null; }
	#[\ReturnTypeWillChange]
	public function offsetSet( $k, $v ) {}
	#[\ReturnTypeWillChange]
	public function offsetUnset( $k ) {}
}
$retry = static function ( $status, $headers, $token_status = 200 ) {
	g01_reset_runtime();
	$GLOBALS['g01_http_handler'] = static function ( $url ) use ( $status, $headers, $token_status ) {
		$is_token = 'https://oauth2.googleapis.com/token' === $url;
		if ( $is_token && 200 === $token_status ) { return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => '{"access_token":"opaque-first-token","expires_in":3600}' ); }
		return array( 'response' => array( 'code' => $is_token ? $token_status : $status ), 'headers' => $headers, 'body' => '{"error":{"code":429,"message":"Slow down"}}' );
	};
	$r = WPCMCP_Google_Auth::request( 'GET', 'https://searchconsole.googleapis.com/webmasters/v3/sites', null, 'https://www.googleapis.com/auth/webmasters.readonly' );
	return is_wp_error( $r ) && array_key_exists( 'retry_after', $r->get_error_data() ) ? $r->get_error_data()['retry_after'] : 'missing';
};
check( 'Retry-After in seconds is passed on', 30 === $retry( 429, array( 'retry-after' => '30' ) ) );
check( 'Retry-After is read from the header object of WordPress', 45 === $retry( 503, new G01_Headers( array( 'Retry-After' => '45' ) ) ) );
check( 'Retry-After of the token request is passed on', 12 === $retry( 200, array( 'retry-after' => '12' ), 429 ) );
$seconds = $retry( 429, array( 'retry-after' => gmdate( 'D, d M Y H:i:s', time() + 120 ) . ' GMT' ) );
check( 'Retry-After as a date becomes seconds', is_int( $seconds ) && $seconds >= 110 && $seconds <= 120, $seconds );
check( 'a date in the past becomes 0', 0 === $retry( 429, array( 'retry-after' => 'Wed, 21 Oct 2015 07:28:00 GMT' ) ) );
check( 'no Retry-After gives null', null === $retry( 429, array() ) );
foreach ( array( '-5', 'opaque-first-token', '99999999999999999999', '' ) as $bad ) {
	check( "an unusable Retry-After gives null: '$bad'", null === $retry( 429, array( 'retry-after' => $bad ) ) );
}

/* The status names the present problem, not an older one. */
set_transient( 'wpcmcp_google_last_error', 'wpcmcp_google_api_error: old', 100 );
unlink( $key_file );
$status = call( 'google-connection-status', array() );
check( 'a missing key file is reported instead of an older error', false === $status['configured'] && 0 === strpos( (string) $status['last_error'], 'wpcmcp_google_key_unreadable' ), $status );

g01_cleanup_dir( $dir );
finish();
