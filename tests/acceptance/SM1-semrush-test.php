<?php
/**
 * SM1: Semrush reports (domain overview, organic keywords, API units).
 * No request leaves this test: wp_remote_get() and the transients are in-memory stubs defined below.
 * The key below is a fake for tests only.
 */
require __DIR__ . '/../lib/harness.php';

define( 'SM1_KEY', 'SM1-TEST-KEY-7f3a9c' );
define( 'SM1_OVERVIEW_COLUMNS', 'Db,Dn,Rk,Or,Ot,Oc,Ad,At,Ac,Sh,Sv' );
define( 'SM1_KEYWORD_COLUMNS', 'Ph,Po,Pp,Pd,Nq,Cp,Ur,Tr,Tc,Co,Nr' );
define( 'SM1_OVERVIEW_HEADER', 'Database;Domain;Rank;Organic Keywords;Organic Traffic;Organic Cost;Adwords Keywords;Adwords Traffic;Adwords Cost;PLA keywords;PLA uniques' );
define( 'SM1_KEYWORD_HEADER', 'Keyword;Position;Previous Position;Position Difference;Search Volume;CPC;Url;Traffic (%);Traffic Cost (%);Competition;Number of Results' );

/* Stub state. sm1_http holds replies in order; an empty queue gives a WP_Error. */
$GLOBALS['sm1_http']       = array();
$GLOBALS['sm1_http_calls'] = array();
$GLOBALS['sm1_all_urls']   = array();
$GLOBALS['sm1_transients'] = array();
$GLOBALS['sm1_clock']      = 0;

function sm1_now() { return time() + (int) $GLOBALS['sm1_clock']; }

if ( ! function_exists( 'get_transient' ) ) {
	function get_transient( $key ) {
		if ( ! isset( $GLOBALS['sm1_transients'][ $key ] ) ) {
			return false;
		}
		$entry = $GLOBALS['sm1_transients'][ $key ];
		if ( $entry['expires'] <= sm1_now() ) {
			unset( $GLOBALS['sm1_transients'][ $key ] );
			return false;
		}
		return $entry['value'];
	}
}
if ( ! function_exists( 'set_transient' ) ) {
	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['sm1_transients'][ $key ] = array(
			'value'   => $value,
			'expires' => sm1_now() + (int) $expiration,
		);
		return true;
	}
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $key ) {
		unset( $GLOBALS['sm1_transients'][ $key ] );
		return true;
	}
}
if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		$GLOBALS['sm1_http_calls'][] = array( 'url' => $url, 'args' => $args );
		$GLOBALS['sm1_all_urls'][]   = array( 'url' => $url, 'args' => $args );
		if ( empty( $GLOBALS['sm1_http'] ) ) {
			return new WP_Error( 'sm1_no_reply', 'No reply is queued in this test.' );
		}
		return array_shift( $GLOBALS['sm1_http'] );
	}
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return is_array( $response ) && isset( $response['body'] ) ? (string) $response['body'] : '';
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return is_array( $response ) && isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
	}
}

function sm1_reply( $code, $body ) {
	return array( 'response' => array( 'code' => $code, 'message' => 'stub' ), 'body' => $body );
}
/* Starts a new state: no usage today, no cache, no clock offset, no queued replies, no calls logged. */
function sm1_fresh( $replies = array() ) {
	delete_option( 'wpcmcp_semrush_usage' );
	$GLOBALS['sm1_transients'] = array();
	$GLOBALS['sm1_clock']      = 0;
	$GLOBALS['sm1_http']       = $replies;
	$GLOBALS['sm1_http_calls'] = array();
}
function sm1_queue( $reply ) { $GLOBALS['sm1_http'][] = $reply; }
function sm1_calls() { return count( $GLOBALS['sm1_http_calls'] ); }
function sm1_last_url() {
	$calls = $GLOBALS['sm1_http_calls'];
	return $calls ? $calls[ count( $calls ) - 1 ]['url'] : '';
}
function sm1_query( $url ) {
	$out = array();
	parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $out );
	return $out;
}
/* True when the key appears anywhere in the value, including the private fields of a WP_Error. */
function sm1_leaks( $value ) { return false !== strpos( print_r( $value, true ), SM1_KEY ); }
function sm1_message( $r ) { return is_wp_error( $r ) ? $r->get_error_message() : ''; }
function sm1_organic_csv( $rows ) {
	$lines = array( SM1_KEYWORD_HEADER );
	for ( $i = 1; $i <= $rows; $i++ ) {
		$lines[] = "kw $i;$i;$i;0;100;0.5;https://example.test/$i;1.5;2.5;0.1;10";
	}
	return implode( "\n", $lines ) . "\n";
}

/* 1. Module, abilities, permission, and no key through a tool. */
load_module( 'semrush' );

$defs = WPCMCP_Module_Registry::definitions();
foreach ( array( 'semrush-domain-overview', 'semrush-organic-keywords', 'semrush-units' ) as $id ) {
	check( "$id is registered", wp_has_ability( WPT_PREFIX . $id ) );
	check( "$id is read-only under wpcmcp_view_insights", isset( $defs[ WPT_PREFIX . $id ] ) && 'read' === $defs[ WPT_PREFIX . $id ]['mode'] && 'wpcmcp_view_insights' === $defs[ WPT_PREFIX . $id ]['capability'] );
}
check( 'the module asks only for wpcmcp_view_insights', array( 'wpcmcp_view_insights' ) === WPCMCP_Module_Registry::service_caps() );

$GLOBALS['wps']['denied'] = array( 'wpcmcp_view_insights' );
check( 'without the capability the units ability is refused', 'ability_invalid_permissions' === code( call( 'semrush-units', array() ) ) );
$GLOBALS['wps']['denied'] = array();

$r = call( 'semrush-domain-overview', array( 'domain' => 'example.com', 'key' => 'SM1-LEAK' ) );
check( 'a key in the input is refused: no key through a tool', 'ability_invalid_input' === code( $r ), $r );

/* 2. No key configured yet. Nothing may be sent, and dry runs still work. */
check( 'no key: the units ability says it is not configured', 'wpcmcp_semrush_not_configured' === code( call( 'semrush-units', array() ) ) );
check( 'no key: a live organic call says so and sends nothing', 'wpcmcp_semrush_not_configured' === code( call( 'semrush-organic-keywords', array( 'domain' => 'example.com' ) ) ) && 0 === sm1_calls() );

$d = call( 'semrush-domain-overview', array( 'domain' => 'example.com', 'dry_run' => true ) );
check( 'dry run of the overview estimates 10 units for each of the default 10 rows', is_array( $d ) && true === $d['dry_run'] && 100 === $d['estimated_units'] && array() === $d['rows'], $d );
check( 'the daily limit defaults to 1000 units when the constant is not set', is_array( $d ) && 1000 === $d['daily_units_limit'], $d );

$d = call( 'semrush-organic-keywords', array( 'domain' => 'example.com', 'limit' => 20, 'dry_run' => true ) );
check( 'dry run of 20 organic rows estimates 200 units and sends nothing', is_array( $d ) && 200 === $d['estimated_units'] && 'us' === $d['database'] && 20 === $d['limit'] && 0 === sm1_calls(), $d );

/* 3. Key and a daily limit of 100 units for the live tests. */
define( 'WPCMCP_SEMRUSH_KEY', ' ' . SM1_KEY . "\n" ); // Spaces around the key, as after a careless paste.
define( 'WPCMCP_SEMRUSH_DAILY_UNITS', 100 );

/* A. Answers that are empty, refused, failed, or unreadable. */
sm1_fresh( array( sm1_reply( 200, 'ERROR 50 :: NOTHING FOUND' ) ) );
$r = call( 'semrush-organic-keywords', array( 'domain' => 'nothing.example' ) );
check( 'ERROR 50 NOTHING FOUND is an empty result, not an error', is_array( $r ) && array() === $r['rows'] && 0 === $r['units_used'] && 0 === $r['daily_units_used'], $r );

sm1_queue( sm1_reply( 200, 'ERROR 50 :: NOTHING FOUND' ) );
$r = call( 'semrush-domain-overview', array( 'domain' => 'nothing.example' ) );
check( 'ERROR 50 NOTHING FOUND on the overview is an empty result too', is_array( $r ) && array() === $r['rows'], $r );

sm1_queue( sm1_reply( 200, 'ERROR 132 :: NOT ENOUGH API UNITS' ) );
sm1_queue( sm1_reply( 200, 'ERROR 132 :: NOT ENOUGH API UNITS' ) );
$before = sm1_calls();
$r1     = call( 'semrush-organic-keywords', array( 'domain' => 'units.example' ) );
$r2     = call( 'semrush-organic-keywords', array( 'domain' => 'units.example' ) );
check( 'ERROR 132 gives a clear message about the API units', 'wpcmcp_semrush_units_exhausted' === code( $r1 ) && false !== strpos( sm1_message( $r1 ), 'API units' ), $r1 );
check( 'ERROR 132 is not cached: the identical second call goes out again', 'wpcmcp_semrush_units_exhausted' === code( $r2 ) && 2 === sm1_calls() - $before );
check( 'ERROR 132 leaks no key', ! sm1_leaks( $r1 ) && ! sm1_leaks( $r2 ) );

sm1_queue( sm1_reply( 200, 'ERROR 10 :: WRONG PARAMETER' ) );
$r = call( 'semrush-organic-keywords', array( 'domain' => 'other.example' ) );
check( 'any other ERROR line is an error, even with HTTP 200', 'wpcmcp_semrush_error' === code( $r ) && 10 === err( $r, 'semrush_code' ) && ! sm1_leaks( $r ), $r );

sm1_queue( new WP_Error( 'http_request_failed', 'cURL error 28: timed out for https://api.semrush.com/?type=domain_organic&key=' . SM1_KEY . '&domain=fail.example' ) );
$r = call( 'semrush-organic-keywords', array( 'domain' => 'fail.example' ) );
check( 'an HTTP failure gives the unreachable code', 'wpcmcp_semrush_unreachable' === code( $r ), $r );
check( 'HTTP failure: the message has no key', ! sm1_leaks( $r ) );

sm1_fresh();
sm1_queue( sm1_reply( 500, 'gateway said ' . SM1_KEY ) );
$r = call( 'semrush-organic-keywords', array( 'domain' => 'http.example' ) );
check( 'an HTTP 500 gives its status and not the body', 'wpcmcp_semrush_http_error' === code( $r ) && 500 === err( $r, 'http_status' ) && ! sm1_leaks( $r ), $r );

sm1_queue( sm1_reply( 200, "Keyword;Position\nfoo;1\n" ) );
$r = call( 'semrush-organic-keywords', array( 'domain' => 'short.example' ) );
check( 'a CSV line with the wrong number of fields is refused', 'wpcmcp_semrush_bad_answer' === code( $r ) && ! sm1_leaks( $r ), $r );

sm1_fresh();
sm1_queue( sm1_reply( 200, '' ) );
$r = call( 'semrush-organic-keywords', array( 'domain' => 'empty.example' ) );
check( 'an empty answer is refused', 'wpcmcp_semrush_bad_answer' === code( $r ), $r );

sm1_fresh();
$quoted = SM1_KEYWORD_HEADER . "\n" . '"a;b";1;2;3;4;0.5;"https://example.test/a";1;2;0.1;5' . "\n";
sm1_queue( sm1_reply( 200, $quoted ) );
$r = call( 'semrush-organic-keywords', array( 'domain' => 'quoted.example', 'limit' => 1 ) );
check( 'a quoted field with a semicolon stays one field, and 10 units are charged', is_array( $r ) && 1 === count( $r['rows'] ) && 'a;b' === $r['rows'][0]['keyword'] && 10 === $r['units_used'] && 10 === $r['daily_units_used'], $r );

/* A2. Units that Semrush may have charged count against the daily limit, even when no rows can be returned. */
function sm1_used() {
	$r = call( 'semrush-domain-overview', array( 'domain' => 'usage.example', 'dry_run' => true ) );
	return is_array( $r ) ? $r['daily_units_used'] : null;
}
$cases = array(
	'an unreadable HTTP 200 answer'      => array( sm1_reply( 200, "Keyword;Position\nfoo;1\n" ), 60 ),
	'a timeout after sending'            => array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), 60 ),
	'a failed name lookup (never sent)'  => array( new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' ), 0 ),
	'an ERROR 132 answer'                => array( sm1_reply( 200, 'ERROR 132 :: NOT ENOUGH API UNITS' ), 0 ),
	'an ERROR 50 answer'                 => array( sm1_reply( 200, 'ERROR 50 :: NOTHING FOUND' ), 0 ),
	'an HTTP 403 answer'                 => array( sm1_reply( 403, 'no' ), 0 ),
	'a readable answer with fewer rows'  => array( sm1_reply( 200, sm1_organic_csv( 2 ) ), 20 ),
);
foreach ( $cases as $what => $case ) {
	sm1_fresh( array( $case[0] ) );
	call( 'semrush-organic-keywords', array( 'domain' => 'charge.example', 'limit' => 6 ) );
	check( "$what counts {$case[1]} units", $case[1] === sm1_used(), sm1_used() );
}
sm1_fresh( array( sm1_reply( 200, "a;b\n1;2\n" ), sm1_reply( 200, "a;b\n1;2\n" ) ) );
call( 'semrush-organic-keywords', array( 'domain' => 'charge.example', 'limit' => 6 ) );
$r = call( 'semrush-organic-keywords', array( 'domain' => 'charge.example', 'limit' => 6 ) );
check( 'repeated unreadable answers reach the daily limit', 'wpcmcp_semrush_daily_limit' === code( $r ) && 1 === sm1_calls(), $r );

/* B. Cache, 24 hours, and the daily limit. */
sm1_fresh( array( sm1_reply( 200, sm1_organic_csv( 3 ) ) ) );
$first = call( 'semrush-organic-keywords', array( 'domain' => 'cache.example', 'limit' => 5 ) );
check( 'a live answer costs 10 units per row returned', is_array( $first ) && false === $first['cached'] && 3 === count( $first['rows'] ) && 30 === $first['units_used'] && 30 === $first['daily_units_used'] && 50 === $first['estimated_units'] && true === $first['allowed'] && ! sm1_leaks( $first ), $first );

$second = call( 'semrush-organic-keywords', array( 'domain' => 'cache.example', 'limit' => 5 ) );
check( 'the identical second call comes from cache: no units, no request', is_array( $first ) && is_array( $second ) && true === $second['cached'] && 0 === $second['units_used'] && 30 === $second['daily_units_used'] && 1 === sm1_calls() && $second['rows'] === $first['rows'], $second );

$dry = call( 'semrush-organic-keywords', array( 'domain' => 'cache.example', 'limit' => 5, 'dry_run' => true ) );
check( 'a dry run of a cached answer estimates 0 units', is_array( $dry ) && true === $dry['cached'] && 0 === $dry['estimated_units'] && true === $dry['allowed'] && array() === $dry['rows'], $dry );
check( 'the cache holds no key', ! sm1_leaks( $GLOBALS['sm1_transients'] ) );

$GLOBALS['sm1_clock'] = 86401;
sm1_queue( sm1_reply( 200, sm1_organic_csv( 2 ) ) );
$after = call( 'semrush-organic-keywords', array( 'domain' => 'cache.example', 'limit' => 5 ) );
check( 'after 24 hours the answer is fetched again', is_array( $after ) && false === $after['cached'] && 2 === count( $after['rows'] ) && 20 === $after['units_used'] && 50 === $after['daily_units_used'] && 2 === sm1_calls(), $after );

$before  = sm1_calls();
$refused = call( 'semrush-organic-keywords', array( 'domain' => 'limit.example', 'limit' => 10 ) );
check( 'a call that could exceed the daily limit is refused before it is sent', 'wpcmcp_semrush_daily_limit' === code( $refused ) && 0 === sm1_calls() - $before, $refused );

$probe = call( 'semrush-organic-keywords', array( 'domain' => 'limit.example', 'limit' => 10, 'dry_run' => true ) );
check( 'the dry run says the call would be refused, with today\'s usage and the limit', is_array( $probe ) && false === $probe['allowed'] && 50 === $probe['daily_units_used'] && 100 === $probe['daily_units_limit'], $probe );

sm1_queue( sm1_reply( 200, sm1_organic_csv( 5 ) ) );
$edge = call( 'semrush-organic-keywords', array( 'domain' => 'limit.example', 'limit' => 5 ) );
check( 'a call that reaches the daily limit exactly is allowed', is_array( $edge ) && 50 === $edge['units_used'] && 100 === $edge['daily_units_used'], $edge );

$before = sm1_calls();
$stop   = call( 'semrush-organic-keywords', array( 'domain' => 'next.example', 'limit' => 1 ) );
check( 'at the daily limit, a further call is refused', 'wpcmcp_semrush_daily_limit' === code( $stop ) && 0 === sm1_calls() - $before, $stop );

$cached_at_limit = call( 'semrush-organic-keywords', array( 'domain' => 'cache.example', 'limit' => 5 ) );
check( 'a cached answer is still served at the daily limit, since it costs nothing', is_array( $cached_at_limit ) && true === $cached_at_limit['cached'] && 0 === $cached_at_limit['units_used'] && 100 === $cached_at_limit['daily_units_used'] && 2 === count( $cached_at_limit['rows'] ), $cached_at_limit );

update_option( 'wpcmcp_semrush_usage', array( 'day' => '2000-01-01', 'units' => 100 ) );
sm1_queue( sm1_reply( 200, sm1_organic_csv( 1 ) ) );
$new_day = call( 'semrush-organic-keywords', array( 'domain' => 'newday.example', 'limit' => 10 ) );
check( 'the daily count starts again on a new UTC day', is_array( $new_day ) && 10 === $new_day['daily_units_used'] && 100 === $new_day['daily_units_limit'], $new_day );

/* C. Input: domain, database and limit. */
sm1_fresh();
$bad_domains = array( 'example.com/path', 'example .com', ' example.com', 'example.com ', 'https://example.com', 'example.com:443', 'example.com?x=1', 'example.com#top', 'exa mple.com', 'localhost', '-bad.example', 'bad..example' );
foreach ( $bad_domains as $bad ) {
	$r = call( 'semrush-organic-keywords', array( 'domain' => $bad ) );
	check( 'a value that is not a bare domain is refused: ' . json_encode( $bad ), 'wpcmcp_semrush_domain_invalid' === code( $r ), $r );
}
$r = call( 'semrush-domain-overview', array( 'domain' => 'example.com/path' ) );
check( 'the overview refuses a domain with a path', 'wpcmcp_semrush_domain_invalid' === code( $r ), $r );
$r = call( 'semrush-organic-keywords', array( 'domain' => str_repeat( 'a', 250 ) . '.com' ) );
check( 'a domain longer than 253 characters is refused, by the schema or by the module', is_wp_error( $r ) && in_array( code( $r ), array( 'ability_invalid_input', 'wpcmcp_semrush_domain_invalid' ), true ), $r );
check( 'refused domains send no request', 0 === sm1_calls() );

sm1_fresh( array( sm1_reply( 200, sm1_organic_csv( 1 ) ) ) );
$r = call( 'semrush-organic-keywords', array( 'domain' => 'MiXed.Example.COM', 'limit' => 1 ) );
check( 'a domain in capitals is sent in lower case', is_array( $r ) && 'mixed.example.com' === sm1_query( sm1_last_url() )['domain'], sm1_query( sm1_last_url() ) );

sm1_fresh( array( sm1_reply( 200, sm1_organic_csv( 1 ) ) ) );
$r = call( 'semrush-organic-keywords', array( 'domain' => 'defaults.example' ) );
$q = sm1_query( sm1_last_url() );
check( 'defaults: domain_organic, database us, 10 rows, the keyword columns, escaped, with the key', is_array( $r ) && 'us' === $r['database'] && 10 === $r['limit'] && 'domain_organic' === $q['type'] && '10' === $q['display_limit'] && 'us' === $q['database'] && SM1_KEYWORD_COLUMNS === $q['export_columns'] && '1' === $q['export_escape'] && SM1_KEY === $q['key'] && 'defaults.example' === $q['domain'], $q );

$r = call( 'semrush-organic-keywords', array( 'domain' => 'defaults.example', 'limit' => 100, 'dry_run' => true ) );
check( 'limit 100 is accepted: it is estimated at 1000 units and is above the limit', is_array( $r ) && 1000 === $r['estimated_units'] && false === $r['allowed'], $r );

foreach ( array( 101, 0, '10' ) as $bad_limit ) {
	$r = call( 'semrush-organic-keywords', array( 'domain' => 'example.com', 'limit' => $bad_limit ) );
	check( 'limit ' . json_encode( $bad_limit ) . ' is refused', 'ability_invalid_input' === code( $r ), $r );
}

$r = call( 'semrush-organic-keywords', array( 'domain' => 'example.com', 'database' => 'usa' ) );
check( 'a database code of three letters is refused', is_wp_error( $r ), $r );
$r = call( 'semrush-organic-keywords', array( 'domain' => 'example.com', 'database' => 'U1' ) );
check( 'a database code with a digit is refused', 'wpcmcp_semrush_database_invalid' === code( $r ), $r );

sm1_fresh( array( sm1_reply( 200, sm1_organic_csv( 1 ) ) ) );
$r = call( 'semrush-organic-keywords', array( 'domain' => 'uk.example', 'database' => 'UK' ) );
check( 'database UK is accepted and sent as uk', is_array( $r ) && 'uk' === sm1_query( sm1_last_url() )['database'] && 'uk' === $r['database'], $r );

/* E. Domain overview. */
sm1_fresh( array( sm1_reply( 200, SM1_OVERVIEW_HEADER . "\nus;overview.example;1234;56;7890;123.45;1;2;3.5;0;0\nuk;overview.example;2222;10;300;5;0;0;0;0;0\n" ) ) );
$r = call( 'semrush-domain-overview', array( 'domain' => 'overview.example' ) );
$q = sm1_query( sm1_last_url() );
check( 'the overview asks domain_ranks with the row limit and the overview columns, for all databases', is_array( $r ) && 'domain_ranks' === $q['type'] && '10' === $q['display_limit'] && SM1_OVERVIEW_COLUMNS === $q['export_columns'] && ! isset( $q['database'] ) && 'overview.example' === $q['domain'], $q );
check( 'overview rows are typed: numbers as numbers, the database as text, 20 units', is_array( $r ) && 2 === count( $r['rows'] ) && 'us' === $r['rows'][0]['database'] && 1234 === $r['rows'][0]['rank'] && 123.45 === $r['rows'][0]['organic_cost'] && 2222 === $r['rows'][1]['rank'] && 20 === $r['units_used'], $r );

$r = call( 'semrush-domain-overview', array( 'domain' => 'overview.example', 'limit' => 100, 'dry_run' => true ) );
check( 'overview dry run of 100 rows estimates 1000 units and is not allowed today', is_array( $r ) && 1000 === $r['estimated_units'] && false === $r['allowed'], $r );

/* D. API units balance. */
sm1_fresh( array( sm1_reply( 200, '1,000' ) ) );
$u = call( 'semrush-units', array() );
check( 'units: the balance is read from the answer, with the daily figures and no units spent', is_array( $u ) && 1000 === $u['balance'] && 0 === $u['daily_units_used'] && 100 === $u['daily_units_limit'] && 100 === $u['daily_units_remaining'] && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}\z/', $u['day'] ) && ! sm1_leaks( $u ), $u );
$parts = parse_url( sm1_last_url() );
check( 'units asks the balance endpoint over https, with the key only in the query', is_array( $parts ) && 'https' === $parts['scheme'] && 'www.semrush.com' === $parts['host'] && '/users/countapiunits.html' === $parts['path'] && SM1_KEY === sm1_query( sm1_last_url() )['key'] );

sm1_queue( sm1_reply( 200, 'ERROR 403 :: FORBIDDEN' ) );
$r = call( 'semrush-units', array() );
check( 'units: an ERROR answer is an error and leaks no key', 'wpcmcp_semrush_error' === code( $r ) && ! sm1_leaks( $r ), $r );

sm1_queue( sm1_reply( 200, 'abc' ) );
$r = call( 'semrush-units', array() );
check( 'units: an answer that is not a number is refused', 'wpcmcp_semrush_bad_answer' === code( $r ), $r );

/* Every request in the whole run: https only, no redirects, and only the two Semrush hosts. */
$all_https = count( $GLOBALS['sm1_all_urls'] ) > 0;
foreach ( $GLOBALS['sm1_all_urls'] as $c ) {
	$known_host = 0 === strpos( $c['url'], 'https://api.semrush.com/?' ) || 0 === strpos( $c['url'], 'https://www.semrush.com/users/countapiunits.html?' );
	if ( ! $known_host || ! isset( $c['args']['redirection'] ) || 0 !== $c['args']['redirection'] ) {
		$all_https = false;
	}
}
check( 'every request goes to a known Semrush https address, with redirects off, so the key is not sent elsewhere', $all_https );

manifest_check( 'semrush' );
finish();
