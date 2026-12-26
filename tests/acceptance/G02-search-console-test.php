<?php
/**
 * G02: Search Console reads. Property encoding, refusals before any request, Google error mapping, read-only use.
 * The token exchange and the API calls go through the real WPCMCP_Google_Auth (G01) with a generated service-account key.
 * Only wp_remote_request() and the transients are stubbed. This proves the plugin logic, not Google's servers.
 */
require __DIR__ . '/../lib/harness.php';

/* The PHP on Windows may not load openssl by itself. The test then runs again with it, as G01 does. */
if ( ! extension_loaded( 'openssl' ) ) {
	$ext_dir = dirname( PHP_BINARY ) . DIRECTORY_SEPARATOR . 'ext';
	if ( ! isset( $argv[1] ) && is_file( $ext_dir . DIRECTORY_SEPARATOR . 'php_openssl.dll' ) ) {
		passthru( escapeshellarg( PHP_BINARY ) . ' -d extension_dir=' . escapeshellarg( $ext_dir ) . ' -d extension=openssl ' . escapeshellarg( __FILE__ ) . ' again', $rc );
		exit( $rc );
	}
	echo "FAIL: this test needs the openssl extension\n";
	exit( 1 );
}

const G02_TOKEN_URL   = 'https://oauth2.googleapis.com/token';
const G02_SITES_URL   = 'https://www.googleapis.com/webmasters/v3/sites';
const G02_INSPECT_URL = 'https://searchconsole.googleapis.com/v1/urlInspection/index:inspect';
const G02_SCOPE       = 'https://www.googleapis.com/auth/webmasters.readonly';
const G02_EMAIL       = 'gsc-reader@example-project.iam.gserviceaccount.com';

/* In-memory HTTP and transient stubs (not in tests/lib/wp-stubs.php). Each test file runs in its own process. */
$GLOBALS['g02_calls']      = array(); // every request since the last g02_reset(), token requests included
$GLOBALS['g02_all']        = array(); // every request in this file, for the read-only check
$GLOBALS['g02_api']        = null;    // callable( $url, $args ) for every request except the token endpoint
$GLOBALS['g02_transients'] = array();

function g02_reset() {
	$GLOBALS['g02_calls']      = array();
	$GLOBALS['g02_api']        = null;
	$GLOBALS['g02_transients'] = array();
	wps_reset();
}

function g02_response( $status, $body, $headers = array() ) {
	return array(
		'response' => array( 'code' => (int) $status ),
		'body'     => is_string( $body ) ? $body : json_encode( $body ),
		'headers'  => $headers,
	);
}

/** Every answer from the API is this one fixed response. */
function g02_api_fixed( $body, $status = 200, $headers = array() ) {
	$GLOBALS['g02_api'] = static function () use ( $body, $status, $headers ) {
		return g02_response( $status, $body, $headers );
	};
}

function g02_api_calls() {
	$out = array();
	foreach ( $GLOBALS['g02_calls'] as $call ) {
		if ( 0 !== strpos( $call['url'], G02_TOKEN_URL ) ) {
			$out[] = $call;
		}
	}
	return $out;
}

/** Decoded JSON body of the Nth API request since the last reset, or an empty array. */
function g02_body_of( $index = 0 ) {
	$calls = g02_api_calls();
	return isset( $calls[ $index ]['args']['body'] ) ? (array) json_decode( (string) $calls[ $index ]['args']['body'], true ) : array();
}

/** Call a static method of the module directly, so the module's own checks run without the ability schema in front. */
function g02_direct( $method, $input ) {
	return class_exists( 'WPCMCP_Search_Console' ) ? call_user_func( array( 'WPCMCP_Search_Console', $method ), $input ) : new WP_Error( 'test_class_missing', $method );
}

function g02_query_input( $extra = array() ) {
	return array_merge( array( 'property' => 'https://www.example.com/', 'start_date' => '2026-11-01', 'end_date' => '2026-11-30' ), $extra );
}

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		return isset( $GLOBALS['g02_transients'][ $key ] ) ? $GLOBALS['g02_transients'][ $key ] : false;
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['g02_transients'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $key ) {
		unset( $GLOBALS['g02_transients'][ $key ] );
		return true;
	}
}
if ( ! function_exists( 'wp_remote_request' ) ) {
	function wp_remote_request( $url, $args = array() ) {
		$method                 = isset( $args['method'] ) ? $args['method'] : 'GET';
		$GLOBALS['g02_calls'][] = array( 'url' => $url, 'args' => $args );
		$GLOBALS['g02_all'][]   = array( 'method' => $method, 'url' => $url );
		if ( 0 === strpos( $url, G02_TOKEN_URL ) ) {
			return g02_response( 200, array( 'access_token' => 'ya29.g02-test-token', 'expires_in' => 3600, 'token_type' => 'Bearer' ) );
		}
		return is_callable( $GLOBALS['g02_api'] ) ? call_user_func( $GLOBALS['g02_api'], $url, $args ) : new WP_Error( 'http_request_failed', 'No stub handler configured.' );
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
		return is_array( $response ) && isset( $response['headers'] ) && is_array( $response['headers'] ) ? $response['headers'] : array();
	}
}

function g02_temp_dir() {
	$dir = rtrim( sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'wpcmcp-g02-' . uniqid( '', true );
	if ( ! mkdir( $dir, 0700, true ) && ! is_dir( $dir ) ) {
		echo "FAIL: could not create temp directory\n";
		exit( 1 );
	}
	return $dir;
}

function g02_keypair() {
	$config = array(
		'private_key_bits' => 2048,
		'private_key_type' => OPENSSL_KEYTYPE_RSA,
	);
	$res    = openssl_pkey_new( $config );
	if ( false === $res ) {
		// Windows OpenSSL can need an explicit config file when no php.ini is loaded.
		foreach ( array( dirname( PHP_BINARY ) . '/extras/ssl/openssl.cnf', dirname( PHP_BINARY ) . '/openssl.cnf' ) as $cnf ) {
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
	$private = '';
	$export  = isset( $config['config'] ) ? array( 'config' => $config['config'] ) : array();
	return openssl_pkey_export( $res, $private, null, $export ) ? $private : null;
}

function g02_b64url_decode( $data ) {
	$pad = strlen( $data ) % 4;
	if ( $pad > 0 ) {
		$data .= str_repeat( '=', 4 - $pad );
	}
	return base64_decode( strtr( $data, '-_', '+/' ), true );
}

function g02_cleanup_dir( $dir ) {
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
			g02_cleanup_dir( $path );
		} else {
			@unlink( $path );
		}
	}
	@rmdir( $dir );
}

/* The key file lives in a new folder under the system temp dir: outside the web root and outside tests/lib (the stubs' ABSPATH). */
$g02_dir     = g02_temp_dir();
$g02_key     = $g02_dir . DIRECTORY_SEPARATOR . 'service-account.json';
$g02_private = g02_keypair();
if ( null === $g02_private ) {
	echo "FAIL: this PHP cannot create an RSA test key (openssl)\n";
	exit( 1 );
}
file_put_contents( $g02_key, json_encode( array( 'type' => 'service_account', 'client_email' => G02_EMAIL, 'private_key' => $g02_private ) ) );
@chmod( $g02_key, 0600 );
define( 'WPCMCP_GOOGLE_KEY_FILE', $g02_key );

/* The module is loaded before google-auth so that manifest_check() sees only this module's abilities. */
if ( is_file( WPT_PLUGIN . '/modules/search-console/module.php' ) ) {
	load_module( 'search-console' );
	manifest_check( 'search-console' );
} else {
	check( 'search-console module exists', false );
}
load_module( 'google-auth' );

/* 1. Abilities: four reads, each guarded by wpcmcp_view_insights and marked read-only. */
g02_reset();
$gsc = array();
foreach ( WPCMCP_Module_Registry::definitions() as $name => $definition ) {
	if ( 0 === strpos( $name, WPT_PREFIX . 'gsc-' ) ) {
		$gsc[ $name ] = $definition;
	}
}
$names = array_keys( $gsc );
$want  = array_map( static function ( $n ) { return WPT_PREFIX . $n; }, array( 'gsc-site-list', 'gsc-search-analytics', 'gsc-sitemap-list', 'gsc-url-inspect' ) );
sort( $names );
sort( $want );
check( 'the module registers exactly the four gsc abilities', $names === $want, $names );
foreach ( $gsc as $name => $definition ) {
	$meta = wp_has_ability( $name ) ? wp_get_ability( $name )->get_meta() : array();
	check( "$name is a read ability guarded by wpcmcp_view_insights", 'read' === $definition['mode'] && 'wpcmcp_view_insights' === $definition['capability'], $definition['mode'] );
	check( "$name is marked read-only", true === ( $meta['annotations']['readonly'] ?? false ), $meta );
}
g02_reset();
$GLOBALS['wps']['denied'] = array( 'wpcmcp_view_insights' );
$r = call( 'gsc-site-list' );
check( 'without wpcmcp_view_insights the ability refuses and nothing is sent', is_wp_error( $r ) && array() === g02_api_calls(), $r );

/* Test 1: the property is encoded exactly once in the path. */
g02_reset();
g02_api_fixed( '{"responseAggregationType":"byProperty"}' );
call( 'gsc-search-analytics', g02_query_input() );
$urls = array_map( static function ( $c ) { return $c['url']; }, g02_api_calls() );
check( 'URL-prefix property is encoded once in the analytics path', array( G02_SITES_URL . '/https%3A%2F%2Fwww.example.com%2F/searchAnalytics/query' ) === $urls, $urls );
check( 'the analytics request is a POST', 'POST' === ( g02_api_calls()[0]['args']['method'] ?? null ), g02_api_calls() );

g02_reset();
g02_api_fixed( '{"responseAggregationType":"byProperty"}' );
call( 'gsc-search-analytics', g02_query_input( array( 'property' => 'sc-domain:example.com' ) ) );
$urls = array_map( static function ( $c ) { return $c['url']; }, g02_api_calls() );
check( 'domain property sc-domain:example.com is encoded once', array( G02_SITES_URL . '/sc-domain%3Aexample.com/searchAnalytics/query' ) === $urls, $urls );

g02_reset();
g02_api_fixed( '{"responseAggregationType":"byProperty"}' );
call( 'gsc-search-analytics', g02_query_input( array( 'property' => 'https://example.com/blog/' ) ) );
$urls = array_map( static function ( $c ) { return $c['url']; }, g02_api_calls() );
check( 'a URL-prefix property with a path is encoded once', array( G02_SITES_URL . '/https%3A%2F%2Fexample.com%2Fblog%2F/searchAnalytics/query' ) === $urls, $urls );

g02_reset();
g02_api_fixed( '{}' );
call( 'gsc-sitemap-list', array( 'property' => 'https://www.example.com/' ) );
$urls = array_map( static function ( $c ) { return $c['url']; }, g02_api_calls() );
check( 'sitemap path uses the same single encoding', array( G02_SITES_URL . '/https%3A%2F%2Fwww.example.com%2F/sitemaps' ) === $urls, $urls );
check( 'the sitemap list is a GET', 'GET' === ( g02_api_calls()[0]['args']['method'] ?? null ), g02_api_calls() );

/* Test 2: an invalid dimension is refused before any request. */
g02_reset();
g02_api_fixed( '{}' );
$r1 = call( 'gsc-search-analytics', g02_query_input( array( 'dimensions' => array( 'bogus' ) ) ) );
$r2 = g02_direct( 'search_analytics', g02_query_input( array( 'dimensions' => array( 'bogus' ) ) ) );
$r3 = g02_direct( 'search_analytics', g02_query_input( array( 'dimensions' => array( 'query', 'query' ) ) ) );
check( 'an invalid dimension is refused by the ability', is_wp_error( $r1 ), $r1 );
check( 'an invalid dimension is refused by the module with wpcmcp_gsc_dimension_invalid', 'wpcmcp_gsc_dimension_invalid' === code( $r2 ), $r2 );
check( 'a repeated dimension is refused by the module', 'wpcmcp_gsc_dimension_invalid' === code( $r3 ), $r3 );
check( 'no request was sent for an invalid dimension', array() === g02_api_calls(), g02_api_calls() );

/* Test 3: an end date before the start date is refused before any request. */
g02_reset();
g02_api_fixed( '{}' );
$r1 = g02_direct( 'search_analytics', g02_query_input( array( 'start_date' => '2026-03-10', 'end_date' => '2026-03-01' ) ) );
$r2 = call( 'gsc-search-analytics', g02_query_input( array( 'start_date' => '2026-03-10', 'end_date' => '2026-03-01' ) ) );
$r3 = g02_direct( 'search_analytics', g02_query_input( array( 'start_date' => '2026-02-30' ) ) );
check( 'end date before start date is refused with wpcmcp_gsc_date_range_invalid', 'wpcmcp_gsc_date_range_invalid' === code( $r1 ), $r1 );
check( 'the ability refuses the reversed range too', is_wp_error( $r2 ), $r2 );
check( 'an impossible date such as 2026-02-30 is refused with wpcmcp_gsc_date_invalid', 'wpcmcp_gsc_date_invalid' === code( $r3 ), $r3 );
check( 'no request was sent for a bad date range', array() === g02_api_calls(), g02_api_calls() );

/* Test 4: 403 tells the user to add the service account email to the property. */
g02_reset();
g02_api_fixed( '{"error":{"code":403,"message":"User does not have sufficient permission for this resource.","status":"PERMISSION_DENIED"}}', 403 );
$r   = call( 'gsc-sitemap-list', array( 'property' => 'https://www.example.com/' ) );
$msg = is_wp_error( $r ) ? $r->get_error_message() : '';
check( '403 gives wpcmcp_gsc_forbidden', 'wpcmcp_gsc_forbidden' === code( $r ), $r );
check( '403 keeps status 403', 403 === err( $r, 'status' ), $r );
check( '403 tells the user to add the service account email to the property', false !== stripos( $msg, G02_EMAIL ) && false !== stripos( $msg, 'add' ) && false !== stripos( $msg, 'property' ), $msg );
check( '403 message holds no token, JWT or private key', 1 !== preg_match( '/ya29\.|eyJ|PRIVATE KEY/', $msg ), $msg );

check( '403 also gives the reason from Google', false !== strpos( $msg, 'User does not have sufficient permission' ), $msg );
g02_reset();
g02_api_fixed( '{"error":{"code":403,"message":"Search Console API has not been used in project 1 before or it is disabled. ya29.g02-test-token"}}', 403 );
$r   = call( 'gsc-site-list' );
$msg = is_wp_error( $r ) ? $r->get_error_message() : '';
check( '403 because the API is off: the reason is visible, the token is not', 'wpcmcp_gsc_forbidden' === code( $r ) && false !== strpos( $msg, 'it is disabled' ) && false === strpos( $msg, 'ya29.' ), $msg );

/* Test 5: 429 is passed on with retry_after, and the request is not repeated. */
g02_reset();
g02_api_fixed( '{"error":{"code":429,"message":"Too many requests have been sent within a given time span.","status":"RESOURCE_EXHAUSTED"}}', 429, array( 'retry-after' => '30' ) );
$r = call( 'gsc-search-analytics', g02_query_input() );
check( '429 gives wpcmcp_gsc_rate_limited', 'wpcmcp_gsc_rate_limited' === code( $r ), $r );
check( '429 keeps status 429', 429 === err( $r, 'status' ), $r );
check( '429 passes on retry_after from the Retry-After header', 30 === err( $r, 'retry_after' ), $r );
check( '429 is not retried: exactly one API request', 1 === count( g02_api_calls() ), count( g02_api_calls() ) );

/* Test 6: an empty result is an empty list, not an error. */
g02_reset();
g02_api_fixed( '{"responseAggregationType":"byProperty"}' );
$r = call( 'gsc-search-analytics', g02_query_input( array( 'dimensions' => array( 'query' ) ) ) );
check( 'an empty analytics result is not an error', ! is_wp_error( $r ), $r );
check( 'an empty analytics result has no rows and no next page', is_array( $r ) && array() === $r['rows'] && null === $r['next_start_row'], $r );
g02_reset();
g02_api_fixed( '{}' );
$s = call( 'gsc-sitemap-list', array( 'property' => 'https://www.example.com/' ) );
check( 'no sitemaps is an empty list, not an error', ! is_wp_error( $s ) && array() === $s['sitemaps'], $s );
$t = call( 'gsc-site-list' );
check( 'no sites is an empty list, not an error', ! is_wp_error( $t ) && array() === $t['sites'], $t );

foreach ( array( 'a web page' => '<html>Sign in</html>', 'nothing' => '' ) as $what => $body ) {
	g02_reset();
	g02_api_fixed( $body );
	$r = call( 'gsc-search-analytics', g02_query_input() );
	check( "an answer with status 200 that holds $what is an error, not an empty result", 'wpcmcp_gsc_response_invalid' === code( $r ), $r );
}

/* Acceptance: the output says Google returns top rows, not all rows, and gives the date range in Pacific time. */
g02_reset();
g02_api_fixed( '{"rows":[{"keys":["cats"],"clicks":5,"impressions":40,"ctr":0.125,"position":3.5}],"responseAggregationType":"byProperty"}' );
$r     = call( 'gsc-search-analytics', g02_query_input( array( 'dimensions' => array( 'query' ) ) ) );
$notes = is_array( $r ) ? implode( ' ', $r['notes'] ) : '';
check( 'output says Google returns top rows, not all rows', false !== stripos( $notes, 'top rows' ) && false !== stripos( $notes, 'not all rows' ), $notes );
check( 'output gives the date range in Pacific time', is_array( $r ) && 'Pacific time (America/Los_Angeles)' === $r['date_range']['time_zone'] && '2026-11-01' === $r['date_range']['start_date'] && '2026-11-30' === $r['date_range']['end_date'], $r );
check( 'output holds no token', false === strpos( json_encode( $r ), 'ya29.' ), $r );

/* Request body: options reach Google, defaults are applied, and the filter group is one "and" group. */
g02_reset();
g02_api_fixed( '{"rows":[{"keys":["q one","https://www.example.com/a"],"clicks":5,"impressions":100,"ctr":0.05,"position":3.2},{"keys":["q two","https://www.example.com/b"],"clicks":1,"impressions":9,"ctr":0.1111}],"responseAggregationType":"byPage","metadata":{"first_incomplete_date":"2026-11-29"}}' );
$r = call(
	'gsc-search-analytics',
	g02_query_input(
		array(
			'dimensions'   => array( 'query', 'page' ),
			'type'         => 'discover',
			'data_state'   => 'all',
			'row_limit'    => 2,
			'start_row'    => 4,
			'filters'      => array( array( 'dimension' => 'country', 'operator' => 'equals', 'expression' => 'EGY' ) ),
		)
	)
);
$b = g02_body_of();
check( 'request body carries type, dataState, rowLimit, startRow and dimensions', 'discover' === ( $b['type'] ?? null ) && 'all' === ( $b['dataState'] ?? null ) && 2 === ( $b['rowLimit'] ?? null ) && 4 === ( $b['startRow'] ?? null ) && array( 'query', 'page' ) === ( $b['dimensions'] ?? null ), $b );
check( 'filters become one and-group', array( array( 'groupType' => 'and', 'filters' => array( array( 'dimension' => 'country', 'operator' => 'equals', 'expression' => 'EGY' ) ) ) ) === ( $b['dimensionFilterGroups'] ?? null ), $b );
check( 'rows map to keys, clicks, impressions, ctr and position', is_array( $r ) && array( 'keys' => array( 'q one', 'https://www.example.com/a' ), 'clicks' => 5, 'impressions' => 100, 'ctr' => 0.05, 'position' => 3.2 ) === ( $r['rows'][0] ?? null ), $r );
check( 'a row without position (discover) gives null position', is_array( $r ) && array_key_exists( 1, $r['rows'] ) && null === $r['rows'][1]['position'], $r );
check( 'a full page of rows sets next_start_row to start_row + row_limit', is_array( $r ) && 6 === $r['next_start_row'], $r );
check( 'incomplete data date comes from the response metadata', is_array( $r ) && '2026-11-29' === $r['incomplete_data_from'], $r );

g02_reset();
g02_api_fixed( '{"responseAggregationType":"byProperty"}' );
call( 'gsc-search-analytics', g02_query_input() );
$b = g02_body_of();
check( 'defaults: web, final, 100 rows, start at 0, no dimensions, no filter group', 'web' === ( $b['type'] ?? null ) && 'final' === ( $b['dataState'] ?? null ) && 100 === ( $b['rowLimit'] ?? null ) && 0 === ( $b['startRow'] ?? null ) && array() === ( $b['dimensions'] ?? null ) && ! array_key_exists( 'dimensionFilterGroups', $b ), $b );

/* Refusals before any request: limits, filters and properties. */
g02_reset();
g02_api_fixed( '{}' );
check( 'row_limit 1001 is refused by the module', 'wpcmcp_gsc_row_limit_invalid' === code( g02_direct( 'search_analytics', g02_query_input( array( 'row_limit' => 1001 ) ) ) ) );
check( 'row_limit 0 is refused by the module', 'wpcmcp_gsc_row_limit_invalid' === code( g02_direct( 'search_analytics', g02_query_input( array( 'row_limit' => 0 ) ) ) ) );
check( 'a negative start_row is refused by the module', 'wpcmcp_gsc_start_row_invalid' === code( g02_direct( 'search_analytics', g02_query_input( array( 'start_row' => -1 ) ) ) ) );
check( 'a filter on an unknown dimension is refused', 'wpcmcp_gsc_filter_invalid' === code( g02_direct( 'search_analytics', g02_query_input( array( 'filters' => array( array( 'dimension' => 'bogus', 'expression' => 'x' ) ) ) ) ) ) );
check( 'a filter with an unknown operator is refused', 'wpcmcp_gsc_filter_invalid' === code( g02_direct( 'search_analytics', g02_query_input( array( 'filters' => array( array( 'dimension' => 'query', 'operator' => 'like', 'expression' => 'x' ) ) ) ) ) ) );
check( 'a filter with an empty expression is refused', 'wpcmcp_gsc_filter_invalid' === code( g02_direct( 'search_analytics', g02_query_input( array( 'filters' => array( array( 'dimension' => 'query', 'expression' => '' ) ) ) ) ) ) );
check( 'a filter expression over 4096 characters is refused', 'wpcmcp_gsc_filter_invalid' === code( g02_direct( 'search_analytics', g02_query_input( array( 'filters' => array( array( 'dimension' => 'query', 'expression' => str_repeat( 'a', 4097 ) ) ) ) ) ) ) );
foreach ( array( 'example.com', 'ftp://example.com/', 'https://user:pw@example.com/', 'https://example.com/?x=1', 'https://www.example.com', 'sc-creator-profile:tiktok.com/user/x', 'sc-domain:' ) as $bad ) {
	$r = g02_direct( 'search_analytics', g02_query_input( array( 'property' => $bad ) ) );
	check( "property refused before any request: $bad", 'wpcmcp_gsc_property_invalid' === code( $r ), $r );
}
check( 'no request was sent for any refused input', array() === g02_api_calls(), g02_api_calls() );

/* URL inspection: POST to index:inspect, the property stays unencoded in the body, and the index status is mapped. */
g02_reset();
g02_api_fixed( '{"inspectionResult":{"inspectionResultLink":"https://search.google.com/search-console/inspect?resource_id=x","indexStatusResult":{"verdict":"PASS","coverageState":"Submitted and indexed","robotsTxtState":"ALLOWED","indexingState":"INDEXING_ALLOWED","lastCrawlTime":"2026-12-20T10:00:00Z","pageFetchState":"SUCCESSFUL","googleCanonical":"https://www.example.com/a","userCanonical":"https://www.example.com/a","crawledAs":"DESKTOP","sitemap":["https://www.example.com/sitemap.xml"],"referringUrls":[]}}}' );
$r     = call( 'gsc-url-inspect', array( 'property' => 'https://www.example.com/', 'url' => 'https://www.example.com/a', 'language_code' => 'ar' ) );
$calls = g02_api_calls();
check( 'URL inspection is one POST to index:inspect', 1 === count( $calls ) && G02_INSPECT_URL === ( $calls[0]['url'] ?? null ) && 'POST' === ( $calls[0]['args']['method'] ?? null ), $calls );
$b = g02_body_of();
check( 'URL inspection body carries inspectionUrl, siteUrl unencoded, and languageCode', 'https://www.example.com/' === ( $b['siteUrl'] ?? null ) && 'https://www.example.com/a' === ( $b['inspectionUrl'] ?? null ) && 'ar' === ( $b['languageCode'] ?? null ), $b );
check( 'URL inspection maps the index status', is_array( $r ) && 'PASS' === $r['index_status']['verdict'] && 'Submitted and indexed' === $r['index_status']['coverage_state'] && array( 'https://www.example.com/sitemap.xml' ) === $r['index_status']['sitemaps'], $r );
check( 'URL inspection says it shows the Google index version, not a live test', is_array( $r ) && false !== stripos( implode( ' ', $r['notes'] ), 'live' ), $r );
check( 'URL inspection output holds no token', false === strpos( json_encode( $r ), 'ya29.' ), $r );
check( 'URL inspection refuses a non-http URL before any request', 'wpcmcp_gsc_url_invalid' === code( g02_direct( 'url_inspect', array( 'property' => 'https://www.example.com/', 'url' => 'ftp://www.example.com/a' ) ) ) );

/* Sitemaps: Google's long counts arrive as strings and come out as integers. */
g02_reset();
g02_api_fixed( '{"sitemap":[{"path":"https://www.example.com/sitemap.xml","lastSubmitted":"2026-12-01T00:00:00.000Z","isPending":false,"isSitemapsIndex":true,"type":"sitemap","lastDownloaded":"2026-12-02T00:00:00.000Z","warnings":"2","errors":"0","contents":[{"type":"web","submitted":"120","indexed":"118"}]}]}' );
$r = call( 'gsc-sitemap-list', array( 'property' => 'https://www.example.com/' ) );
$s = is_array( $r ) && isset( $r['sitemaps'][0] ) ? $r['sitemaps'][0] : array();
check( 'sitemap entries map to snake_case with integer counts', 'https://www.example.com/sitemap.xml' === ( $s['path'] ?? null ) && true === ( $s['is_index'] ?? null ) && 2 === ( $s['warnings'] ?? null ) && 0 === ( $s['errors'] ?? null ) && 120 === ( $s['contents'][0]['submitted'] ?? null ) && 118 === ( $s['contents'][0]['indexed'] ?? null ), $r );

/* Sites: the list of properties with their permission level. */
g02_reset();
g02_api_fixed( '{"siteEntry":[{"siteUrl":"https://www.example.com/","permissionLevel":"siteOwner"},{"siteUrl":"sc-domain:example.com","permissionLevel":"siteFullUser"}]}' );
$r = call( 'gsc-site-list' );
check( 'sites map to property and permission_level', is_array( $r ) && array( array( 'property' => 'https://www.example.com/', 'permission_level' => 'siteOwner' ), array( 'property' => 'sc-domain:example.com', 'permission_level' => 'siteFullUser' ) ) === $r['sites'], $r );
$c = g02_api_calls();
check( 'the site list is one GET to the sites endpoint', 1 === count( $c ) && G02_SITES_URL === ( $c[0]['url'] ?? null ) && 'GET' === ( $c[0]['args']['method'] ?? null ), $c );

/* Scope: the token asked for is the read-only scope, and nothing else. */
g02_reset();
g02_api_fixed( '{"responseAggregationType":"byProperty"}' );
call( 'gsc-site-list' );
$scope = '';
foreach ( $GLOBALS['g02_calls'] as $c ) {
	if ( 0 === strpos( $c['url'], G02_TOKEN_URL ) ) {
		parse_str( (string) $c['args']['body'], $form );
		$parts = explode( '.', (string) ( $form['assertion'] ?? '' ) );
		if ( 3 === count( $parts ) ) {
			$claims = json_decode( (string) g02_b64url_decode( $parts[1] ), true );
			$scope  = is_array( $claims ) ? (string) ( $claims['scope'] ?? '' ) : '';
		}
		break;
	}
}
check( 'the token is requested for the read-only webmasters scope only', G02_SCOPE === $scope, $scope );

/* Read-only across the whole file: only GET sites and sitemaps, and POST searchAnalytics/query and index:inspect. */
$not_read    = array();
$sites_base  = '#^' . preg_quote( G02_SITES_URL, '#' ) . '/[^/]+/';
$sitemaps_re = $sites_base . 'sitemaps$#';
$analytics_re = $sites_base . 'searchAnalytics/query$#';
foreach ( $GLOBALS['g02_all'] as $c ) {
	if ( 0 === strpos( $c['url'], G02_TOKEN_URL ) ) {
		continue;
	}
	$get  = 'GET' === $c['method'] && ( G02_SITES_URL === $c['url'] || 1 === preg_match( $sitemaps_re, $c['url'] ) );
	$post = 'POST' === $c['method'] && ( G02_INSPECT_URL === $c['url'] || 1 === preg_match( $analytics_re, $c['url'] ) );
	if ( ! $get && ! $post ) {
		$not_read[] = $c['method'] . ' ' . $c['url'];
	}
}
check( 'every request sent is a read: no submit, delete or indexing request', array() === $not_read, $not_read );
check( 'the file made requests, so the read-only check is not empty', count( $GLOBALS['g02_all'] ) > 10, count( $GLOBALS['g02_all'] ) );

g02_cleanup_dir( $g02_dir );
finish();
