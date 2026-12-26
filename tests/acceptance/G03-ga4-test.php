<?php
/**
 * G03: GA4 reports (runReport and runRealtimeReport). Checks the property ID, the limits that are checked before any
 * request, relative dates, Google's 403 and 429 answers, and the thresholding, sampling and (other) row flags.
 * Task: docs/tasks/G03.md
 */
require __DIR__ . '/../lib/harness.php';

$mode = isset( $argv[1] ) ? $argv[1] : 'all';

/* The helpers below are not in tests/lib/wp-stubs.php. The G01 test defines the same HTTP and transient helpers in its own file. */
$GLOBALS['g03_calls']      = array();
$GLOBALS['g03_answer']     = null;
$GLOBALS['g03_transients'] = array();

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		return array_key_exists( $key, $GLOBALS['g03_transients'] ) ? $GLOBALS['g03_transients'][ $key ] : false;
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['g03_transients'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $key ) {
		unset( $GLOBALS['g03_transients'][ $key ] );
		return true;
	}
}
if ( ! function_exists( 'wp_remote_request' ) ) {
	function wp_remote_request( $url, $args = array() ) {
		$GLOBALS['g03_calls'][] = array( 'url' => $url, 'args' => $args );
		if ( 'https://oauth2.googleapis.com/token' === $url ) {
			return g03_http( 200, array( 'access_token' => 'ya29.G03-TEST-TOKEN', 'expires_in' => 3600, 'token_type' => 'Bearer' ) );
		}
		if ( is_callable( $GLOBALS['g03_answer'] ) ) {
			return call_user_func( $GLOBALS['g03_answer'], $url, $args );
		}
		return new WP_Error( 'http_request_failed', 'No answer configured.' );
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return is_array( $response ) && isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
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

function g03_http( $status, $body ) {
	return array(
		'response' => array( 'code' => (int) $status ),
		'headers'  => array(),
		'body'     => is_string( $body ) ? $body : json_encode( $body ),
	);
}

/** An answer for every request to Google's API that has this status and body (the token endpoint is answered separately). */
function g03_answer( $status, $body ) {
	return function ( $url, $args ) use ( $status, $body ) {
		return g03_http( $status, $body );
	};
}

function g03_reset_runtime() {
	$GLOBALS['g03_calls']      = array();
	$GLOBALS['g03_answer']     = null;
	$GLOBALS['g03_transients'] = array();
}

/** Requests that went to the GA4 Data API, not to the token endpoint. */
function g03_api_calls() {
	return array_values(
		array_filter(
			$GLOBALS['g03_calls'],
			static function ( $call ) {
				return 'https://oauth2.googleapis.com/token' !== $call['url'];
			}
		)
	);
}

function g03_api_urls() {
	return array_map(
		static function ( $call ) {
			return $call['url'];
		},
		g03_api_calls()
	);
}

/** The decoded JSON body that the Nth request to the Data API carried, or null. */
function g03_sent_body( $index = 0 ) {
	$calls = g03_api_calls();
	if ( ! isset( $calls[ $index ]['args']['body'] ) ) {
		return null;
	}
	$decoded = json_decode( (string) $calls[ $index ]['args']['body'], true );
	return is_array( $decoded ) ? $decoded : null;
}

/** True only when the result is a refusal with one of these codes and no request went to Google. */
function g03_refused( $result, $codes ) {
	return is_wp_error( $result ) && in_array( $result->get_error_code(), $codes, true ) && array() === $GLOBALS['g03_calls'];
}

/** Walks nested arrays; returns null when a key is missing or the value is not an array (for example a WP_Error). */
function g03_path( $value, $keys ) {
	foreach ( $keys as $key ) {
		if ( ! is_array( $value ) || ! array_key_exists( $key, $value ) ) {
			return null;
		}
		$value = $value[ $key ];
	}
	return $value;
}

function g03_input( $base, $changes ) {
	foreach ( $changes as $key => $value ) {
		if ( null === $value ) {
			unset( $base[ $key ] );
		} else {
			$base[ $key ] = $value;
		}
	}
	return $base;
}

/** A valid runReport input. Keys in $changes replace or add to it; a null value removes the key. */
function g03_report( $changes = array() ) {
	return g03_input( array( 'start_date' => '7daysAgo', 'end_date' => 'yesterday', 'metrics' => array( 'activeUsers' ) ), $changes );
}

/** A valid runRealtimeReport input. */
function g03_realtime( $changes = array() ) {
	return g03_input( array( 'metrics' => array( 'activeUsers' ) ), $changes );
}

function g03_quota( $per_day_remaining = 199999 ) {
	return array(
		'tokensPerDay'                          => array( 'consumed' => 1, 'remaining' => $per_day_remaining ),
		'tokensPerHour'                         => array( 'consumed' => 1, 'remaining' => 39999 ),
		'concurrentRequests'                    => array( 'consumed' => 0, 'remaining' => 10 ),
		'serverErrorsPerProjectPerHour'         => array( 'consumed' => 0, 'remaining' => 10 ),
		'potentiallyThresholdedRequestsPerHour' => array( 'consumed' => 0, 'remaining' => 120 ),
		'tokensPerProjectPerHour'               => array( 'consumed' => 1, 'remaining' => 13999 ),
	);
}

function g03_report_json( $changes = array() ) {
	$report = array(
		'dimensionHeaders' => array( array( 'name' => 'country' ) ),
		'metricHeaders'    => array( array( 'name' => 'activeUsers', 'type' => 'TYPE_INTEGER' ) ),
		'rows'             => array(
			array( 'dimensionValues' => array( array( 'value' => 'United States' ) ), 'metricValues' => array( array( 'value' => '4820' ) ) ),
			array( 'dimensionValues' => array( array( 'value' => '(other)' ) ), 'metricValues' => array( array( 'value' => '310' ) ) ),
		),
		'rowCount'         => 175,
		'metadata'         => array( 'currencyCode' => 'USD', 'timeZone' => 'America/Los_Angeles' ),
		'propertyQuota'    => g03_quota(),
		'kind'             => 'analyticsData#runReport',
	);
	return g03_input( $report, $changes );
}

function g03_realtime_json() {
	return array(
		'dimensionHeaders' => array( array( 'name' => 'country' ) ),
		'metricHeaders'    => array( array( 'name' => 'activeUsers', 'type' => 'TYPE_INTEGER' ) ),
		'rows'             => array(
			array( 'dimensionValues' => array( array( 'value' => 'Germany' ) ), 'metricValues' => array( array( 'value' => '12' ) ) ),
		),
		'rowCount'         => 1,
		'propertyQuota'    => g03_quota(),
		'kind'             => 'analyticsData#runRealtimeReport',
	);
}

/** A temporary RSA private key in PEM form, or null when OpenSSL cannot make one. */
function g03_generate_keypair() {
	if ( ! function_exists( 'openssl_pkey_new' ) ) {
		return null;
	}
	$config = array(
		'private_key_bits' => 2048,
		'private_key_type' => OPENSSL_KEYTYPE_RSA,
	);
	$res = openssl_pkey_new( $config );
	if ( false === $res ) {
		// Windows PHP without php.ini may need the OpenSSL config file that ships with PHP.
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
	$options = isset( $config['config'] ) ? array( 'config' => $config['config'] ) : array();
	if ( ! openssl_pkey_export( $res, $private, null, $options ) ) {
		return null;
	}
	return is_string( $private ) && '' !== $private ? $private : null;
}

function g03_make_temp_dir() {
	$dir = rtrim( sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'wpcmcp-g03-' . uniqid( '', true );
	if ( ! mkdir( $dir, 0700, true ) && ! is_dir( $dir ) ) {
		echo "FAIL: could not create temp directory\n";
		exit( 1 );
	}
	return $dir;
}

function g03_cleanup_dir( $dir ) {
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
			g03_cleanup_dir( $path );
		} else {
			@unlink( $path );
		}
	}
	@rmdir( $dir );
}

/** Runs this file again in a new PHP process, with OpenSSL switched on when this PHP build ships it as a DLL. */
function g03_run_self( $sub_mode ) {
	$ext_dir = dirname( PHP_BINARY ) . DIRECTORY_SEPARATOR . 'ext';
	$flags   = is_file( $ext_dir . DIRECTORY_SEPARATOR . 'php_openssl.dll' ) ? ' -d ' . escapeshellarg( 'extension_dir=' . $ext_dir ) . ' -d extension=openssl' : '';
	$out     = array();
	$rc      = 0;
	exec( escapeshellarg( PHP_BINARY ) . $flags . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $sub_mode ) . ' 2>&1', $out, $rc );
	return array( $rc, implode( "\n", $out ) );
}

/** Loads the modules this test uses. Without the GA4 module the checks that need it fail; the file does not stop. */
function g03_load() {
	load_module( 'google-auth' );
	if ( is_file( WPT_PLUGIN . '/modules/ga4/module.php' ) ) {
		load_module( 'ga4' );
	} else {
		check( 'module ga4 exists (modules/ga4/module.php)', false );
	}
}

/* PHP here has no php.ini, so OpenSSL is off unless it is given on the command line. The service-account JWT needs it. */
if ( 'all' === $mode && ! extension_loaded( 'openssl' ) && is_file( dirname( PHP_BINARY ) . DIRECTORY_SEPARATOR . 'ext' . DIRECTORY_SEPARATOR . 'php_openssl.dll' ) ) {
	list( $rc, $text ) = g03_run_self( 'all' );
	echo $text . "\n";
	exit( $rc );
}

/* Subprocess modes: a constant can be defined only once per PHP process, so each value gets its own run. */
if ( 'property-invalid' === $mode ) {
	define( 'WPCMCP_GA4_PROPERTY_ID', 'UA-123456' );
	g03_load();
	$run = call( 'ga4-run-report', g03_report() );
	$rt  = call( 'ga4-realtime', g03_realtime() );
	check( 'a property ID that is not a number is refused by ga4-run-report, with no request', g03_refused( $run, array( 'wpcmcp_ga4_property_invalid' ) ), $run );
	check( 'a property ID that is not a number is refused by ga4-realtime, with no request', g03_refused( $rt, array( 'wpcmcp_ga4_property_invalid' ) ), $rt );
	check( 'the refused property ID is not echoed back', g03_refused( $run, array( 'wpcmcp_ga4_property_invalid' ) ) && false === strpos( serialize( array( $run, $rt ) ), 'UA-123456' ) );
	finish();
}

if ( 'property-missing' === $mode ) {
	g03_load();
	$run = call( 'ga4-run-report', g03_report() );
	$rt  = call( 'ga4-realtime', g03_realtime() );
	check( 'a missing WPCMCP_GA4_PROPERTY_ID is refused by ga4-run-report, with no request', g03_refused( $run, array( 'wpcmcp_ga4_not_configured' ) ), $run );
	check( 'a missing WPCMCP_GA4_PROPERTY_ID is refused by ga4-realtime, with no request', g03_refused( $rt, array( 'wpcmcp_ga4_not_configured' ) ), $rt );
	finish();
}

if ( 'all' !== $mode ) {
	echo "FAIL: unknown mode $mode\n";
	exit( 1 );
}

/* Main run: the service-account key file and a property ID are set for every check below. */
$private_key = g03_generate_keypair();
check( 'a temporary RSA key can be generated (needs OpenSSL)', is_string( $private_key ), 'openssl' );
if ( ! is_string( $private_key ) ) {
	finish();
}
$dir      = g03_make_temp_dir();
$email    = 'ga4-reader@example-proj.iam.gserviceaccount.com';
$key_file = $dir . DIRECTORY_SEPARATOR . 'service-account.json';
file_put_contents( $key_file, json_encode( array( 'type' => 'service_account', 'client_email' => $email, 'private_key' => $private_key ) ) );
@chmod( $key_file, 0600 );
define( 'WPCMCP_GOOGLE_KEY_FILE', $key_file );
define( 'WPCMCP_GA4_PROPERTY_ID', '123456789' );
g03_load();

/* 1. Registration: two read abilities behind the view-insights capability, listed in the manifest. */
$names = array();
foreach ( array_keys( WPCMCP_Module_Registry::definitions() ) as $full_name ) {
	if ( 0 === strpos( $full_name, WPT_PREFIX . 'ga4-' ) ) {
		$names[] = substr( $full_name, strlen( WPT_PREFIX ) );
	}
}
sort( $names );
check( 'the ga4 module registers exactly ga4-realtime and ga4-run-report', array( 'ga4-realtime', 'ga4-run-report' ) === $names, $names );
$manifest_file = dirname( __DIR__ ) . '/manifest/ga4.txt';
$manifest      = is_file( $manifest_file ) ? preg_split( '/\s+/', trim( (string) file_get_contents( $manifest_file ) ), -1, PREG_SPLIT_NO_EMPTY ) : array();
sort( $manifest );
check( 'tests/manifest/ga4.txt names the two abilities', array( 'ga4-realtime', 'ga4-run-report' ) === $manifest, $manifest );
$defs = WPCMCP_Module_Registry::definitions();
foreach ( array( 'ga4-run-report', 'ga4-realtime' ) as $ability_name ) {
	$def = isset( $defs[ WPT_PREFIX . $ability_name ] ) ? $defs[ WPT_PREFIX . $ability_name ] : array();
	check( "$ability_name is read mode", 'read' === g03_path( $def, array( 'mode' ) ) );
	check( "$ability_name needs wpcmcp_view_insights", 'wpcmcp_view_insights' === g03_path( $def, array( 'capability' ) ) );
}
$GLOBALS['wps']['denied'] = array( 'wpcmcp_view_insights' );
check( 'a user without wpcmcp_view_insights is refused by ga4-run-report', 'ability_invalid_permissions' === code( call( 'ga4-run-report', g03_report() ) ) );
check( 'a user without wpcmcp_view_insights is refused by ga4-realtime', 'ability_invalid_permissions' === code( call( 'ga4-realtime', g03_realtime() ) ) );
$GLOBALS['wps']['denied'] = array();

/* 2. Read only, one host: no admin API, no access report, no user export; the Data API host is the only one named. */
$source     = '';
$module_dir = WPT_PLUGIN . '/modules/ga4';
foreach ( is_dir( $module_dir ) ? scandir( $module_dir ) : array() as $file ) {
	if ( '.php' === substr( $file, -4 ) ) {
		$source .= (string) file_get_contents( $module_dir . '/' . $file );
	}
}
check( 'the module has no admin API, no access report and no user export', '' !== $source && ! preg_match( '/analyticsadmin|runAccessReport|userDeletion|searchUserActivity|user_activity/i', $source ) );
/* The Data API host, and the read-only scope URL (an identifier, not a host that is called). Nothing else is named. */
preg_match_all( '#https://([a-z0-9.-]+)#i', $source, $hosts );
$named_hosts = array_values( array_unique( $hosts[1] ) );
sort( $named_hosts );
check(
	'the module names only the Data API host and the read-only scope URL',
	'' !== $source && array( 'analyticsdata.googleapis.com', 'www.googleapis.com' ) === $named_hosts && substr_count( $source, 'www.googleapis.com' ) === substr_count( $source, "'https://www.googleapis.com/auth/analytics.readonly'" ),
	$hosts[1]
);

/* 3. Property ID: a constant that is not a number is refused, and a number becomes properties/<id>. */
foreach ( array( 'UA-123456', 'abc', '12 34', '123/../456', '0', '0123', '-5', '1.5', 1.5, '', ' 123', "123\n", 'properties/123', '12345678901234567890', null ) as $bad_id ) {
	$resource = class_exists( 'WPCMCP_GA4' ) ? WPCMCP_GA4::property_resource( $bad_id ) : null;
	check( 'property ID ' . json_encode( $bad_id ) . ' is refused', 'wpcmcp_ga4_property_invalid' === code( $resource ), $resource );
}
check( 'a numeric string becomes properties/<id>', class_exists( 'WPCMCP_GA4' ) && 'properties/123456789' === WPCMCP_GA4::property_resource( '123456789' ) );
check( 'a numeric integer becomes properties/<id>', class_exists( 'WPCMCP_GA4' ) && 'properties/123456789' === WPCMCP_GA4::property_resource( 123456789 ) );

/* 4. Limits: nine dimensions, ten metrics and 1,000 rows at most. Too many is refused before the request. */
$nine           = array( 'date', 'country', 'city', 'pagePath', 'deviceCategory', 'sessionSource', 'sessionMedium', 'landingPage', 'browser' );
$ten            = array_merge( $nine, array( 'eventName' ) );
$eleven_metrics = array( 'activeUsers', 'sessions', 'eventCount', 'screenPageViews', 'newUsers', 'totalUsers', 'bounceRate', 'averageSessionDuration', 'conversions', 'totalRevenue', 'engagedSessions' );

g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 200, g03_report_json() );
$nine_ok               = call( 'ga4-run-report', g03_report( array( 'dimensions' => $nine ) ) );
check( 'nine dimensions are accepted', ! is_wp_error( $nine_ok ), $nine_ok );

g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 200, g03_report_json() );
$ten_call              = call( 'ga4-run-report', g03_report( array( 'dimensions' => $ten ) ) );
check( 'ten dimensions are refused before any request', g03_refused( $ten_call, array( 'ability_invalid_input', 'wpcmcp_ga4_too_many_dimensions' ) ), $ten_call );
$ten_direct = class_exists( 'WPCMCP_GA4' ) ? WPCMCP_GA4::run_report( g03_report( array( 'dimensions' => $ten ) ) ) : null;
check( 'the module refuses ten dimensions with its own code, before any request', 'wpcmcp_ga4_too_many_dimensions' === code( $ten_direct ) && array() === $GLOBALS['g03_calls'], $ten_direct );

g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 200, g03_report_json() );
$eleven_call           = call( 'ga4-run-report', g03_report( array( 'metrics' => $eleven_metrics ) ) );
check( 'eleven metrics are refused before any request', g03_refused( $eleven_call, array( 'ability_invalid_input', 'wpcmcp_ga4_too_many_metrics' ) ), $eleven_call );
$eleven_direct = class_exists( 'WPCMCP_GA4' ) ? WPCMCP_GA4::run_report( g03_report( array( 'metrics' => $eleven_metrics ) ) ) : null;
check( 'the module refuses eleven metrics with its own code', 'wpcmcp_ga4_too_many_metrics' === code( $eleven_direct ), $eleven_direct );

g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 200, g03_report_json() );
$limit_ok              = call( 'ga4-run-report', g03_report( array( 'limit' => 1000 ) ) );
check( 'limit 1000 is accepted', ! is_wp_error( $limit_ok ), $limit_ok );
check( 'limit 1000 is sent as the string "1000"', '1000' === g03_path( g03_sent_body( 0 ), array( 'limit' ) ), g03_sent_body( 0 ) );

g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 200, g03_report_json() );
call( 'ga4-run-report', g03_report() );
check( 'without a limit the request asks for 100 rows', '100' === g03_path( g03_sent_body( 0 ), array( 'limit' ) ), g03_sent_body( 0 ) );

g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 200, g03_report_json() );
$over_limit            = call( 'ga4-run-report', g03_report( array( 'limit' => 1001 ) ) );
check( 'limit 1001 is refused before any request', g03_refused( $over_limit, array( 'ability_invalid_input', 'wpcmcp_ga4_limit_invalid' ) ), $over_limit );
$over_direct = class_exists( 'WPCMCP_GA4' ) ? WPCMCP_GA4::run_report( g03_report( array( 'limit' => 1001 ) ) ) : null;
check( 'the module refuses limit 1001 with its own code', 'wpcmcp_ga4_limit_invalid' === code( $over_direct ), $over_direct );

/* Names that are not GA4 API names are refused before any request. */
$bad_names = array(
	'a metric with a space and a semicolon is refused' => g03_report( array( 'metrics' => array( 'activeUsers; DROP' ) ) ),
	'a repeated dimension is refused'                  => g03_report( array( 'dimensions' => array( 'country', 'country' ) ) ),
	'a dimension name with a space is refused'         => g03_report( array( 'dimensions' => array( 'bad name' ) ) ),
);
foreach ( $bad_names as $label => $input ) {
	g03_reset_runtime();
	$GLOBALS['g03_answer'] = g03_answer( 200, g03_report_json() );
	$name_res              = call( 'ga4-run-report', $input );
	check( $label, g03_refused( $name_res, array( 'ability_invalid_input', 'wpcmcp_ga4_name_invalid' ) ), $name_res );
}

/* 5. Dates: relative dates such as 7daysAgo are accepted; anything else, or a start after the end, is refused. */
$accepted_dates = array( array( '7daysAgo', 'yesterday' ), array( 'today', 'today' ), array( '2026-01-01', '2026-01-31' ), array( '1daysAgo', 'today' ) );
foreach ( $accepted_dates as $pair ) {
	g03_reset_runtime();
	$GLOBALS['g03_answer'] = g03_answer( 200, g03_report_json() );
	$date_ok               = call( 'ga4-run-report', g03_report( array( 'start_date' => $pair[0], 'end_date' => $pair[1] ) ) );
	check( "dates {$pair[0]} to {$pair[1]} are accepted", ! is_wp_error( $date_ok ), $date_ok );
}
g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 200, g03_report_json() );
call( 'ga4-run-report', g03_report() );
check( '7daysAgo to yesterday is sent as the date range', array( array( 'startDate' => '7daysAgo', 'endDate' => 'yesterday' ) ) === g03_path( g03_sent_body( 0 ), array( 'dateRanges' ) ), g03_sent_body( 0 ) );

$refused_dates = array( array( 'last week', 'yesterday' ), array( '7daysAgo', '' ), array( '2026-02-30', 'today' ), array( '2026-1-1', 'today' ), array( '-1daysAgo', 'today' ), array( 'daysAgo', 'today' ), array( '2026-03-01', '2026-02-01' ) );
foreach ( $refused_dates as $pair ) {
	g03_reset_runtime();
	$GLOBALS['g03_answer'] = g03_answer( 200, g03_report_json() );
	$date_bad              = call( 'ga4-run-report', g03_report( array( 'start_date' => $pair[0], 'end_date' => $pair[1] ) ) );
	check( "dates {$pair[0]} to {$pair[1]} are refused before any request", g03_refused( $date_bad, array( 'ability_invalid_input', 'wpcmcp_ga4_date_invalid' ) ), $date_bad );
}

/* 6. Results: rows, GA4's own data-quality flags (only when GA4 sets them), the remaining quota, and the request body. */
g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer(
	200,
	g03_report_json(
		array(
			'metadata' => array(
				'currencyCode'           => 'USD',
				'timeZone'               => 'America/Los_Angeles',
				'dataLossFromOtherRow'   => true,
				'subjectToThresholding'  => true,
				'samplingMetadatas'      => array( array( 'samplesReadCount' => '500', 'samplingSpaceSize' => '10000' ) ),
			),
		)
	)
);
$flagged = call( 'ga4-run-report', g03_report( array( 'dimensions' => array( 'country' ), 'metrics' => array( 'activeUsers' ), 'limit' => 50 ) ) );
check( 'a flagged report comes back and matches the output schema', ! is_wp_error( $flagged ) && 'ability_invalid_output' !== code( $flagged ), $flagged );
check( 'row_count is the total GA4 reports, not the rows returned', 175 === g03_path( $flagged, array( 'row_count' ) ), $flagged );
check( 'rows keep their dimension and metric values in order', array( 'United States' ) === g03_path( $flagged, array( 'rows', 0, 'dimensions' ) ) && array( '4820' ) === g03_path( $flagged, array( 'rows', 0, 'metrics' ) ), $flagged );
check( 'the (other) row is returned as a row', array( '(other)' ) === g03_path( $flagged, array( 'rows', 1, 'dimensions' ) ), $flagged );
check( '(other) row data loss is reported because GA4 says so', true === g03_path( $flagged, array( 'data_quality', 'other_row_data_loss' ) ), $flagged );
check( 'thresholding is reported because GA4 says so', true === g03_path( $flagged, array( 'data_quality', 'thresholded' ) ), $flagged );
check( 'sampling is reported with the counts GA4 gave', true === g03_path( $flagged, array( 'data_quality', 'sampled' ) ) && array( array( 'samples_read_count' => '500', 'sampling_space_size' => '10000' ) ) === g03_path( $flagged, array( 'data_quality', 'sampling' ) ), $flagged );
check( 'currency and time zone are passed on', 'USD' === g03_path( $flagged, array( 'currency_code' ) ) && 'America/Los_Angeles' === g03_path( $flagged, array( 'time_zone' ) ), $flagged );
check( 'the remaining property quota is passed on', 199999 === g03_path( $flagged, array( 'property_quota', 'tokens_per_day', 'remaining' ) ) && 13999 === g03_path( $flagged, array( 'property_quota', 'tokens_per_project_per_hour', 'remaining' ) ), $flagged );
$sent = g03_sent_body( 0 );
check( 'the request sends dimensions, metrics, the limit and returnPropertyQuota', array( array( 'name' => 'country' ) ) === g03_path( $sent, array( 'dimensions' ) ) && array( array( 'name' => 'activeUsers' ) ) === g03_path( $sent, array( 'metrics' ) ) && '50' === g03_path( $sent, array( 'limit' ) ) && true === g03_path( $sent, array( 'returnPropertyQuota' ) ), $sent );

g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 200, g03_report_json() );
$quiet                 = call( 'ga4-run-report', g03_report() );
check( 'nothing is reported that GA4 did not report', ! is_wp_error( $quiet ) && false === g03_path( $quiet, array( 'data_quality', 'thresholded' ) ) && false === g03_path( $quiet, array( 'data_quality', 'sampled' ) ) && array() === g03_path( $quiet, array( 'data_quality', 'sampling' ) ) && false === g03_path( $quiet, array( 'data_quality', 'other_row_data_loss' ) ) && null === g03_path( $quiet, array( 'data_quality', 'empty_reason' ) ), $quiet );

g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 200, g03_report_json( array( 'propertyQuota' => g03_quota( 0 ) ) ) );
$used                  = call( 'ga4-run-report', g03_report() );
check( 'a used-up daily quota is passed on as remaining 0, not hidden', 0 === g03_path( $used, array( 'property_quota', 'tokens_per_day', 'remaining' ) ), $used );

/* JSON made from protocol buffers may leave out a field whose value is 0. */
g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 200, g03_report_json( array( 'propertyQuota' => array( 'tokensPerDay' => array( 'consumed' => 200000 ), 'concurrentRequests' => array( 'remaining' => 10 ) ) ) ) );
$omitted               = call( 'ga4-run-report', g03_report() );
check( 'a quota field that Google left out counts as 0, so a used-up quota is not hidden', array( 'tokens_per_day' => array( 'consumed' => 200000, 'remaining' => 0 ), 'concurrent_requests' => array( 'consumed' => 0, 'remaining' => 10 ) ) === g03_path( $omitted, array( 'property_quota' ) ), $omitted );

g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 200, g03_report_json( array( 'rows' => array(), 'rowCount' => 0, 'metadata' => array( 'emptyReason' => 'NO_DATA_FOR_RANGE' ) ) ) );
$empty                 = call( 'ga4-run-report', g03_report() );
check( 'an empty report gives the reason GA4 gave', ! is_wp_error( $empty ) && 'NO_DATA_FOR_RANGE' === g03_path( $empty, array( 'data_quality', 'empty_reason' ) ) && array() === g03_path( $empty, array( 'rows' ) ), $empty );

g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 200, 'this is not JSON' );
$not_json              = call( 'ga4-run-report', g03_report() );
check( 'an answer that is not JSON is an error, not an empty report', 'wpcmcp_ga4_bad_response' === code( $not_json ), $not_json );

/* 7. Google's errors. 403 names the service account to add; 429 passes the quota message on; nothing is retried in a loop. */
$leak = 'ya29.G03-LEAK-CHECK';
g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 403, array( 'error' => array( 'code' => 403, 'message' => 'User does not have sufficient permissions for this property. ' . $leak, 'status' => 'PERMISSION_DENIED' ) ) );
$denied                = call( 'ga4-run-report', g03_report() );
check( 'a 403 is reported as access denied', 'wpcmcp_ga4_access_denied' === code( $denied ), $denied );
check( 'a 403 names the service account email to add', is_wp_error( $denied ) && false !== strpos( $denied->get_error_message(), $email ), $denied );
check( 'a 403 keeps status 403', 403 === err( $denied, 'status' ), $denied );
check( 'a 403 is not retried', 1 === count( g03_api_calls() ), count( g03_api_calls() ) );
$denied_dump = serialize( $denied );
check( 'the 403 answer holds no token, no private key and no key path', 'wpcmcp_ga4_access_denied' === code( $denied ) && false === strpos( $denied_dump, $leak ) && false === strpos( $denied_dump, 'PRIVATE KEY' ) && false === strpos( $denied_dump, $key_file ), $denied );

g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 429, array( 'error' => array( 'code' => 429, 'message' => 'Exhausted concurrent requests quota.', 'status' => 'RESOURCE_EXHAUSTED' ) ) );
$quota_out             = call( 'ga4-run-report', g03_report() );
check( 'a 429 is reported as the quota used up', 'wpcmcp_ga4_quota_exhausted' === code( $quota_out ), $quota_out );
check( 'a 429 passes on what Google said', is_wp_error( $quota_out ) && false !== strpos( $quota_out->get_error_message(), 'Exhausted concurrent requests quota' ), $quota_out );
check( 'a 429 keeps status 429 and is not retried in a loop', 429 === err( $quota_out, 'status' ) && 1 === count( g03_api_calls() ), $quota_out );

g03_reset_runtime();
$GLOBALS['g03_answer'] = static function () {
	$answer            = g03_http( 429, array( 'error' => array( 'code' => 429, 'message' => 'Exhausted.', 'status' => 'RESOURCE_EXHAUSTED' ) ) );
	$answer['headers'] = array( 'retry-after' => '30' );
	return $answer;
};
foreach ( array( 'ga4-run-report' => g03_report(), 'ga4-realtime' => g03_realtime() ) as $ability_name => $input ) {
	$wait = call( $ability_name, $input );
	check( "$ability_name: a 429 passes on retry_after from the Retry-After header", 'wpcmcp_ga4_quota_exhausted' === code( $wait ) && 30 === err( $wait, 'retry_after' ), $wait );
}
$quota_data = is_wp_error( $quota_out ) ? $quota_out->get_error_data() : array();
check( 'retry_after is null when Google sent no Retry-After', array_key_exists( 'retry_after', $quota_data ) && null === $quota_data['retry_after'], $quota_data );

g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 400, array( 'error' => array( 'code' => 400, 'message' => 'Invalid date range in request.', 'status' => 'INVALID_ARGUMENT' ) ) );
$bad_request           = call( 'ga4-run-report', g03_report() );
check( 'a 400 from Google is passed on with its message', is_wp_error( $bad_request ) && false !== strpos( $bad_request->get_error_message(), 'Invalid date range' ) && 400 === err( $bad_request, 'status' ), $bad_request );

/* 8. Realtime: same property, limits and errors; no metadata, so no thresholding, sampling or (other) flags. */
g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 200, g03_realtime_json() );
$realtime              = call( 'ga4-realtime', g03_realtime( array( 'dimensions' => array( 'country' ), 'limit' => 20 ) ) );
check( 'ga4-realtime returns the rows and the row count', ! is_wp_error( $realtime ) && 1 === g03_path( $realtime, array( 'row_count' ) ) && array( 'Germany' ) === g03_path( $realtime, array( 'rows', 0, 'dimensions' ) ), $realtime );
check( 'ga4-realtime passes the property quota on', 199999 === g03_path( $realtime, array( 'property_quota', 'tokens_per_day', 'remaining' ) ), $realtime );
check( 'ga4-realtime has no data-quality block, because GA4 sends none for realtime', is_array( $realtime ) && ! array_key_exists( 'data_quality', $realtime ), $realtime );
check( 'ga4-realtime calls runRealtimeReport for the configured property only', array( 'https://analyticsdata.googleapis.com/v1beta/properties/123456789:runRealtimeReport' ) === g03_api_urls(), g03_api_urls() );
$realtime_sent = g03_sent_body( 0 );
check( 'ga4-realtime sends no date range, a 20-row limit and returnPropertyQuota', ! array_key_exists( 'dateRanges', (array) $realtime_sent ) && '20' === g03_path( $realtime_sent, array( 'limit' ) ) && true === g03_path( $realtime_sent, array( 'returnPropertyQuota' ) ), $realtime_sent );

g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 200, g03_realtime_json() );
check( 'ga4-realtime refuses ten dimensions before any request', g03_refused( call( 'ga4-realtime', g03_realtime( array( 'dimensions' => $ten ) ) ), array( 'ability_invalid_input', 'wpcmcp_ga4_too_many_dimensions' ) ) );

g03_reset_runtime();
$GLOBALS['g03_answer'] = g03_answer( 403, array( 'error' => array( 'code' => 403, 'message' => 'No access to this property.', 'status' => 'PERMISSION_DENIED' ) ) );
$realtime_denied       = call( 'ga4-realtime', g03_realtime() );
check( 'ga4-realtime 403 names the service account email too', 'wpcmcp_ga4_access_denied' === code( $realtime_denied ) && is_wp_error( $realtime_denied ) && false !== strpos( $realtime_denied->get_error_message(), $email ), $realtime_denied );

/* 9. Reads write nothing to the audit log. */
check( 'reads write no audit entries', ! is_wp_error( $quiet ) && array() === audits(), audits() );

/* 10. The property ID constant, checked in their own processes. */
foreach ( array( 'property-invalid', 'property-missing' ) as $sub_mode ) {
	list( $sub_rc, $sub_text ) = g03_run_self( $sub_mode );
	check( "subprocess $sub_mode passed", 0 === $sub_rc );
	if ( 0 !== $sub_rc ) {
		echo $sub_text . "\n";
	}
}

g03_cleanup_dir( $dir );
finish();
