<?php
require __DIR__ . '/../lib/harness.php';

/* The test runner has no WordPress core, so these small doubles cover only the APIs used by this module. */
if ( ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
	class WP_HTML_Tag_Processor {
		private $tags = array();
		private $index = -1;
		private $tag = '';
		private $attributes = array();
		public function __construct( $html ) {
			preg_match_all( '/<([a-z][a-z0-9:-]*)\b([^>]*)>/i', (string) $html, $matches, PREG_SET_ORDER );
			foreach ( $matches as $match ) {
				$attributes = array();
				preg_match_all( '/([a-z_:][a-z0-9_.:-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $match[2], $found, PREG_SET_ORDER );
				foreach ( $found as $attribute ) {
					$value = isset( $attribute[2] ) && '' !== $attribute[2] ? $attribute[2] : ( isset( $attribute[3] ) && '' !== $attribute[3] ? $attribute[3] : ( isset( $attribute[4] ) ? $attribute[4] : '' ) );
					$attributes[ strtolower( $attribute[1] ) ] = html_entity_decode( $value, ENT_QUOTES );
				}
				$this->tags[] = array( 'tag' => strtoupper( $match[1] ), 'attributes' => $attributes );
			}
		}
		public function next_tag( $query = null ) {
			while ( ++$this->index < count( $this->tags ) ) {
				$tag = $this->tags[ $this->index ];
				if ( is_string( $query ) && strtoupper( $query ) !== $tag['tag'] ) { continue; }
				if ( is_array( $query ) && isset( $query['tag_name'] ) && strtoupper( $query['tag_name'] ) !== $tag['tag'] ) { continue; }
				$this->tag = $tag['tag'];
				$this->attributes = $tag['attributes'];
				return true;
			}
			return false;
		}
		public function get_tag() { return $this->tag; }
		public function get_attribute( $name ) { return isset( $this->attributes[ strtolower( $name ) ] ) ? $this->attributes[ strtolower( $name ) ] : null; }
	}
}
if ( ! class_exists( 'WPCMCP_Elementor_Support' ) ) {
	final class WPCMCP_Elementor_Support {
		public static $data = array();
		public static function get_raw_data( $post_id ) { return isset( self::$data[ $post_id ] ) ? self::$data[ $post_id ] : array(); }
	}
}
if ( ! function_exists( 'wp_http_validate_url' ) ) {
	function wp_http_validate_url( $url ) {
		$parts = parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || ! in_array( strtolower( $parts['scheme'] ), array( 'http', 'https' ), true ) ) { return false; }
		$host = trim( strtolower( $parts['host'] ), '[]' );
		$private = array( '127.0.0.1', '169.254.169.254', '10.0.0.1', '192.168.0.1', '172.16.0.1', '::1', 'fe80::1', 'fd00::1' );
		if ( in_array( $host, $private, true ) || 0 === strpos( $host, '10.' ) || 0 === strpos( $host, '127.' ) || 0 === strpos( $host, '169.254.' ) || 0 === strpos( $host, '192.168.' ) || 0 === strpos( $host, '172.16.' ) ) { return false; }
		return (string) $url;
	}
}
if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
		$GLOBALS['wpcmcp_link_scheduled'][] = array( 'hook' => $hook, 'args' => $args );
		return true;
	}
}
if ( ! function_exists( 'add_option' ) ) {
	function add_option( $option, $value, $deprecated = '', $autoload = 'yes' ) {
		if ( array_key_exists( $option, $GLOBALS['wps']['options'] ) ) { return false; }
		$GLOBALS['wps']['options'][ $option ] = $value;
		return true;
	}
}
if ( ! function_exists( 'url_to_postid' ) ) {
	function url_to_postid( $url ) { return isset( $GLOBALS['wpcmcp_link_post_ids'][ $url ] ) ? (int) $GLOBALS['wpcmcp_link_post_ids'][ $url ] : 0; }
}
if ( ! function_exists( 'wp_safe_remote_head' ) ) {
	function wp_safe_remote_head( $url, $args = array() ) { return wpcmcp_link_fake_http( 'HEAD', $url, $args ); }
}
if ( ! function_exists( 'wp_safe_remote_get' ) ) {
	function wp_safe_remote_get( $url, $args = array() ) { return wpcmcp_link_fake_http( 'GET', $url, $args ); }
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) { return isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0; }
}
if ( ! function_exists( 'wp_remote_retrieve_header' ) ) {
	function wp_remote_retrieve_header( $response, $name ) { $headers = isset( $response['headers'] ) ? $response['headers'] : array(); return isset( $headers[ strtolower( $name ) ] ) ? $headers[ strtolower( $name ) ] : ''; }
}

if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook, $args = array() ) {
		$GLOBALS['wpcmcp_link_scheduled'] = array_values( array_filter( $GLOBALS['wpcmcp_link_scheduled'], static function ( $e ) use ( $hook, $args ) { return $e['hook'] !== $hook || $e['args'] !== $args; } ) );
		return 1;
	}
}
/* The PHP here may have no cURL. The module needs only these names; the stub below records the options it sets. */
foreach ( array( 'CURLOPT_RESOLVE' => 10203, 'CURLOPT_PROXY' => 10004, 'CURLOPT_FOLLOWLOCATION' => 52 ) as $name => $value ) { if ( ! defined( $name ) ) { define( $name, $value ); } }
if ( ! function_exists( 'curl_init' ) ) {
	function curl_init() { return new stdClass(); }
	function curl_exec( $handle ) { return false; }
	function curl_setopt_array( $handle, $options ) { $handle->options = $options; return true; }
}

function wpcmcp_link_fake_http( $method, $url, $args ) {
	do_action( 'http_api_curl', curl_init(), $args, $url );
	$GLOBALS['wpcmcp_link_curl'][] = method_exists( 'WPCMCP_Link_Check', 'curl_options' ) ? WPCMCP_Link_Check::curl_options() : null;
	$GLOBALS['wpcmcp_link_requests'][] = array( 'method' => $method, 'url' => $url, 'args' => $args );
	$key = $method . ' ' . $url;
	if ( isset( $GLOBALS['wpcmcp_link_responses'][ $key ] ) ) { return $GLOBALS['wpcmcp_link_responses'][ $key ]; }
	return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => '' );
}
/* DNS answers for this test: host => list of addresses, or a missing host for a failed lookup. */
function wpcmcp_link_dns( $host, $type ) {
	$GLOBALS['wpcmcp_link_dns_calls'][] = $host;
	$out = array();
	foreach ( isset( $GLOBALS['wpcmcp_link_dns'][ $host ] ) ? $GLOBALS['wpcmcp_link_dns'][ $host ] : array() as $ip ) {
		$v6 = false !== strpos( $ip, ':' );
		if ( $type & ( $v6 ? DNS_AAAA : DNS_A ) ) { $out[] = $v6 ? array( 'ipv6' => $ip ) : array( 'ip' => $ip ); }
	}
	return $out;
}
function wpcmcp_link_reset_fixture() {
	wps_reset();
	$GLOBALS['wpcmcp_link_dns'] = array();
	$GLOBALS['wpcmcp_link_curl'] = array();
	if ( property_exists( 'WPCMCP_Link_Check', 'lookup' ) ) { WPCMCP_Link_Check::$lookup = 'wpcmcp_link_dns'; }
	$GLOBALS['wpcmcp_link_requests'] = array();
	$GLOBALS['wpcmcp_link_responses'] = array();
	$GLOBALS['wpcmcp_link_post_ids'] = array();
	$GLOBALS['wpcmcp_link_scheduled'] = array();
	WPCMCP_Elementor_Support::$data = array();
	register_post_type( 'post', array( 'public' => true, 'show_ui' => true ) );
	register_post_type( 'page', array( 'public' => true, 'show_ui' => true, 'hierarchical' => true ) );
}
function wpcmcp_link_scan( $content_by_id ) {
	foreach ( $content_by_id as $id => $content ) {
		wps_post( (int) $id, array( 'post_type' => 'post', 'post_status' => 'publish', 'post_content' => $content, 'post_title' => 'Post ' . $id ) );
	}
	$scan = call( 'link-scan-start' );
	check( 'scan starts', ! is_wp_error( $scan ) && isset( $scan['scan_id'] ), $scan );
	return is_wp_error( $scan ) ? '' : $scan['scan_id'];
}
function wpcmcp_link_run_to_end( $scan_id ) {
	for ( $i = 0; $i < 150; $i++ ) {
		$status = call( 'link-scan-status', array( 'scan_id' => $scan_id ) );
		if ( is_wp_error( $status ) || 'complete' === $status['status'] || 'failed' === $status['status'] ) { return $status; }
		WPCMCP_Link_Check::run_step( $scan_id );
	}
	return call( 'link-scan-status', array( 'scan_id' => $scan_id ) );
}
function wpcmcp_link_results( $scan_id ) { return call( 'link-scan-results', array( 'scan_id' => $scan_id ) ); }
function wpcmcp_link_item( $results, $url ) {
	if ( is_wp_error( $results ) || empty( $results['items'] ) ) { return null; }
	foreach ( $results['items'] as $item ) { if ( $url === $item['url'] ) { return $item; } }
	return null;
}
function wpcmcp_link_requests_for( $url ) {
	$count = 0;
	foreach ( $GLOBALS['wpcmcp_link_requests'] as $request ) { if ( $url === $request['url'] ) { $count++; } }
	return $count;
}

load_module( 'link-check' );
manifest_check( 'link-check' );

/* 404, 410, and an unresolvable DNS name are broken. */
wpcmcp_link_reset_fixture();
$missing = 'https://8.8.8.8/not-found';
$gone = 'https://8.8.8.8/gone';
$dns = 'https://dns-fail.test/not-found';
$GLOBALS['wpcmcp_link_responses'][ 'HEAD ' . $missing ] = array( 'response' => array( 'code' => 404 ), 'headers' => array() );
$GLOBALS['wpcmcp_link_responses'][ 'HEAD ' . $gone ] = array( 'response' => array( 'code' => 410 ), 'headers' => array() );
$GLOBALS['wpcmcp_link_responses'][ 'HEAD ' . $dns ] = new WP_Error( 'http_request_failed', 'cURL error 6: Could not resolve host' );
$scan_id = wpcmcp_link_scan( array( 1 => '<a href="' . $missing . '">missing</a><img src="' . $gone . '" />', 2 => '<a href="' . $dns . '">dns</a>' ) );
wpcmcp_link_run_to_end( $scan_id );
$results = wpcmcp_link_results( $scan_id );
check( '404 is broken', 'broken' === ( wpcmcp_link_item( $results, $missing )['status'] ?? '' ), $results );
check( '410 is broken', 'broken' === ( wpcmcp_link_item( $results, $gone )['status'] ?? '' ), $results );
check( 'DNS failure is broken', 'broken' === ( wpcmcp_link_item( $results, $dns )['status'] ?? '' ), $results );

/* A redirect is followed one hop at a time and the result reports its final URL. */
wpcmcp_link_reset_fixture();
$redirect = 'https://8.8.8.8/redirect';
$final = 'https://1.1.1.1/working';
$GLOBALS['wpcmcp_link_responses'][ 'HEAD ' . $redirect ] = array( 'response' => array( 'code' => 301 ), 'headers' => array( 'location' => $final ) );
$GLOBALS['wpcmcp_link_responses'][ 'HEAD ' . $final ] = array( 'response' => array( 'code' => 200 ), 'headers' => array() );
$scan_id = wpcmcp_link_scan( array( 3 => '<a href="' . $redirect . '">redirect</a>' ) );
wpcmcp_link_run_to_end( $scan_id );
$item = wpcmcp_link_item( wpcmcp_link_results( $scan_id ), $redirect );
check( 'working 301 is redirected with final URL', 'redirected' === ( $item['status'] ?? '' ) && $final === ( $item['final_url'] ?? '' ), $item );

/* Private, loopback, link-local, and IPv6 destinations are rejected, including a public redirect target. */
wpcmcp_link_reset_fixture();
$blocked = array( 'http://127.0.0.1', 'http://169.254.169.254', 'http://[::1]', 'http://192.168.0.1', 'http://172.16.0.1', 'http://[fe80::1]', 'http://[fd00::1]', 'http://[::ffff:10.0.0.1]', 'http://[64:ff9b::a00:1]', 'http://[2002:a00:1::]' );
$ssrf = 'https://8.8.8.8/redirect-private';
$private_target = 'http://10.0.0.1/private';
$GLOBALS['wpcmcp_link_responses'][ 'HEAD ' . $ssrf ] = array( 'response' => array( 'code' => 302 ), 'headers' => array( 'location' => $private_target ) );
$content = '';
foreach ( $blocked as $url ) { $content .= '<a href="' . $url . '">blocked</a>'; }
$content .= '<a href="' . $ssrf . '">redirect</a>';
$scan_id = wpcmcp_link_scan( array( 4 => $content ) );
wpcmcp_link_run_to_end( $scan_id );
$requests = array_map( static function ( $request ) { return $request['url']; }, $GLOBALS['wpcmcp_link_requests'] );
foreach ( $blocked as $url ) { check( 'private destination was never requested: ' . $url, ! in_array( $url, $requests, true ), $requests ); }
check( 'private redirect destination was never requested', ! in_array( $private_target, $requests, true ), $requests );

/* Non-web schemes and fragment-only anchors are ignored. */
wpcmcp_link_reset_fixture();
$scan_id = wpcmcp_link_scan( array( 5 => '<a href="mailto:person@example.test">mail</a><a href="tel:+123">call</a><a href="#section">anchor</a>' ) );
wpcmcp_link_run_to_end( $scan_id );
$results = wpcmcp_link_results( $scan_id );
check( 'mailto, tel, and #anchor are ignored', ! is_wp_error( $results ) && 0 === $results['total'] && 0 === count( $GLOBALS['wpcmcp_link_requests'] ), $results );

/* A timeout marks only that URL unknown, pauses the step, and resumes at the next URL. */
wpcmcp_link_reset_fixture();
$timeout = 'https://8.8.8.8/timeout';
$after = 'https://8.8.8.8/after-timeout';
$GLOBALS['wpcmcp_link_responses'][ 'HEAD ' . $timeout ] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
$GLOBALS['wpcmcp_link_responses'][ 'HEAD ' . $after ] = array( 'response' => array( 'code' => 200 ), 'headers' => array() );
$scan_id = wpcmcp_link_scan( array( 6 => '<a href="' . $timeout . '">slow</a><a href="' . $after . '">next</a>' ) );
WPCMCP_Link_Check::run_step( $scan_id );
check( 'timeout pauses after the current URL', 1 === count( $GLOBALS['wpcmcp_link_requests'] ) && $timeout === $GLOBALS['wpcmcp_link_requests'][0]['url'], $GLOBALS['wpcmcp_link_requests'] );
WPCMCP_Link_Check::run_step( $scan_id );
$results = wpcmcp_link_results( $scan_id );
check( 'scan resumes at the next URL after timeout', 1 === wpcmcp_link_requests_for( $timeout ) && 1 === wpcmcp_link_requests_for( $after ), $GLOBALS['wpcmcp_link_requests'] );
check( 'timeout is unknown and next URL is working', 'unknown' === ( wpcmcp_link_item( $results, $timeout )['status'] ?? '' ) && 'ok' === ( wpcmcp_link_item( $results, $after )['status'] ?? '' ), $results );

/* 429 and 503 must be unknown, not broken; a 405 falls back to a size-limited GET. */
wpcmcp_link_reset_fixture();
$rate_limited = 'https://8.8.8.8/rate-limited';
$unavailable = 'https://8.8.8.8/unavailable';
$head_only = 'https://8.8.8.8/head-not-supported';
$GLOBALS['wpcmcp_link_responses'][ 'HEAD ' . $rate_limited ] = array( 'response' => array( 'code' => 429 ), 'headers' => array() );
$GLOBALS['wpcmcp_link_responses'][ 'HEAD ' . $unavailable ] = array( 'response' => array( 'code' => 503 ), 'headers' => array() );
$GLOBALS['wpcmcp_link_responses'][ 'HEAD ' . $head_only ] = array( 'response' => array( 'code' => 405 ), 'headers' => array() );
$GLOBALS['wpcmcp_link_responses'][ 'GET ' . $head_only ] = array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => str_repeat( 'x', 5000 ) );
$scan_id = wpcmcp_link_scan( array( 7 => '<a href="' . $rate_limited . '">limited</a><a href="' . $unavailable . '">unavailable</a><a href="' . $head_only . '">get fallback</a>' ) );
wpcmcp_link_run_to_end( $scan_id );
$results = wpcmcp_link_results( $scan_id );
check( '429 is unknown', 'unknown' === ( wpcmcp_link_item( $results, $rate_limited )['status'] ?? '' ), $results );
check( '503 is unknown', 'unknown' === ( wpcmcp_link_item( $results, $unavailable )['status'] ?? '' ), $results );
$get_requests = array_values( array_filter( $GLOBALS['wpcmcp_link_requests'], static function ( $request ) use ( $head_only ) { return $head_only === $request['url'] && 'GET' === $request['method']; } ) );
check( '405 falls back to a GET limited to 4 KB', 1 === count( $get_requests ) && 4096 === ( $get_requests[0]['args']['limit_response_size'] ?? 0 ), $get_requests );

/* URL discovery checks internal posts and local files before sending an HTTP request. */
wpcmcp_link_reset_fixture();
$known_post = 'https://example.test/existing-post';
$known_file = 'https://example.test/wp-stubs.php';
$password_post = 'https://example.test/private-post';
$GLOBALS['wpcmcp_link_post_ids'][ $known_post ] = 99;
wps_post( 99, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
wps_post( 98, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_password' => 'secret' ) );
$GLOBALS['wpcmcp_link_post_ids'][ $password_post ] = 98;
$scan_id = wpcmcp_link_scan( array( 8 => '<a href="' . $known_post . '">post</a><a href="/existing-post">relative</a><a href="' . $password_post . '">password</a><img src="' . $known_file . '" />' ) );
wpcmcp_link_run_to_end( $scan_id );
check( 'internal post and file links are checked locally first', 0 === count( $GLOBALS['wpcmcp_link_requests'] ), $GLOBALS['wpcmcp_link_requests'] );
$results = wpcmcp_link_results( $scan_id );
check( 'relative URLs resolve against their post permalink', 'ok' === ( wpcmcp_link_item( $results, $known_post )['status'] ?? '' ), $results );
check( 'password protected content is not checked behind its gate', 'unknown' === ( wpcmcp_link_item( $results, $password_post )['status'] ?? '' ), $results );

/* Each cron step checks at most 20 URLs and applies the five-second timeout to each request. */
wpcmcp_link_reset_fixture();
$content = '';
for ( $i = 0; $i < 2001; $i++ ) { $content .= '<a href="https://8.8.' . ( $i % 200 ) . '.8/cap-' . $i . '">item</a>'; }
$scan_id = wpcmcp_link_scan( array( 9 => $content ) );
WPCMCP_Link_Check::run_step( $scan_id );
check( 'one cron step checks at most 20 URLs', 20 === count( $GLOBALS['wpcmcp_link_requests'] ), $GLOBALS['wpcmcp_link_requests'] );
$timeouts = array_filter( $GLOBALS['wpcmcp_link_requests'], static function ( $request ) { return 5 !== ( $request['args']['timeout'] ?? 0 ) || 0 !== ( $request['args']['redirection'] ?? -1 ); } );
check( 'each request has a five-second timeout and manual redirect handling', 0 === count( $timeouts ), $timeouts );
$status = call( 'link-scan-status', array( 'scan_id' => $scan_id ) );
check( 'one scan is capped at 2,000 unique URLs', 2000 === ( $status['total'] ?? 0 ), $status );
check( 'the status says that URLs over the cap were left out', true === ( $status['truncated'] ?? null ), $status );

/* One step sends at most two URLs to one host, and the rest follow in later steps. */
wpcmcp_link_reset_fixture();
$content = '';
for ( $i = 0; $i < 5; $i++ ) { $content .= '<a href="https://8.8.8.8/host-' . $i . '">a</a><a href="https://1.1.1.1/host-' . $i . '">b</a>'; }
$scan_id = wpcmcp_link_scan( array( 11 => $content ) );
$steps = array();
for ( $i = 0; $i < 3; $i++ ) {
	$GLOBALS['wpcmcp_link_requests'] = array();
	WPCMCP_Link_Check::run_step( $scan_id );
	$steps[] = array_count_values( array_map( static function ( $q ) { return parse_url( $q['url'], PHP_URL_HOST ); }, $GLOBALS['wpcmcp_link_requests'] ) );
}
check( 'a step checks at most 2 URLs per host', array( array( '8.8.8.8' => 2, '1.1.1.1' => 2 ), array( '8.8.8.8' => 2, '1.1.1.1' => 2 ), array( '8.8.8.8' => 1, '1.1.1.1' => 1 ) ) === $steps, $steps );
check( 'all URLs of the two hosts are checked in the end', 10 === wpcmcp_link_results( $scan_id )['total'] && 'complete' === call( 'link-scan-status', array( 'scan_id' => $scan_id ) )['status'] );

/* The limit also counts hosts reached through a redirect, and a waiting chain goes on without repeating its first hops. */
wpcmcp_link_reset_fixture();
$content = '';
for ( $i = 1; $i < 5; $i++ ) {
	$GLOBALS['wpcmcp_link_responses'][ "HEAD https://9.9.9.$i/go" ] = array( 'response' => array( 'code' => 302 ), 'headers' => array( 'location' => "https://1.1.1.1/t$i" ) );
	$content .= "<a href=\"https://9.9.9.$i/go\">x</a>";
}
$scan_id = wpcmcp_link_scan( array( 12 => $content ) );
WPCMCP_Link_Check::run_step( $scan_id );
$to = count( array_filter( $GLOBALS['wpcmcp_link_requests'], static function ( $q ) { return 0 === strpos( $q['url'], 'https://1.1.1.1/' ); } ) );
check( 'redirect targets count against the limit for their host', 2 === $to, $GLOBALS['wpcmcp_link_requests'] );
wpcmcp_link_run_to_end( $scan_id );
$item = wpcmcp_link_item( wpcmcp_link_results( $scan_id ), 'https://9.9.9.4/go' );
check( 'a waiting redirect chain is finished later without a repeated request', 8 === count( $GLOBALS['wpcmcp_link_requests'] ) && 'redirected' === ( $item['status'] ?? '' ) && 'https://1.1.1.1/t4' === ( $item['final_url'] ?? '' ), $GLOBALS['wpcmcp_link_requests'] );

/* DNS: the checked address is the one cURL connects to, so a second lookup cannot return another address. */
wpcmcp_link_reset_fixture();
$GLOBALS['wpcmcp_link_dns'] = array(
	'public.test'  => array( '2606:4700::1111', '93.184.216.34' ),
	'mixed.test'   => array( '93.184.216.34', '10.0.0.5' ),
	'mixed6.test'  => array( '93.184.216.34', '::1' ),
	'meta.test'    => array( '169.254.169.254' ),
);
$scan_id = wpcmcp_link_scan( array( 13 => '<a href="https://public.test/a">a</a><a href="http://mixed.test/">b</a><a href="http://mixed6.test/">c</a><a href="http://meta.test/">d</a><a href="http://nowhere.test/">e</a>' ) );
wpcmcp_link_run_to_end( $scan_id );
check( 'only the host whose every address is public is requested', array( 'https://public.test/a' ) === array_column( $GLOBALS['wpcmcp_link_requests'], 'url' ), $GLOBALS['wpcmcp_link_requests'] );
$options = isset( $GLOBALS['wpcmcp_link_curl'][0] ) ? $GLOBALS['wpcmcp_link_curl'][0] : null;
check( 'the connection is pinned to the checked address, without a proxy or automatic redirects', is_array( $options ) && array( 'public.test:443:93.184.216.34' ) === $options[ CURLOPT_RESOLVE ] && '' === $options[ CURLOPT_PROXY ] && false === $options[ CURLOPT_FOLLOWLOCATION ], $options );
check( 'no pin is left for requests of other code', method_exists( 'WPCMCP_Link_Check', 'curl_options' ) && null === WPCMCP_Link_Check::curl_options() );
check( 'the module listens to http_api_curl', has_filter( 'http_api_curl' ) );
$results = wpcmcp_link_results( $scan_id );
check( 'a host without an address is broken, a private one is unknown', 'broken' === ( wpcmcp_link_item( $results, 'http://nowhere.test/' )['status'] ?? '' ) && 'unknown' === ( wpcmcp_link_item( $results, 'http://meta.test/' )['status'] ?? '' ), $results );

/* Special addresses that PHP's own filters let through, other ports, schemes and spellings. */
wpcmcp_link_reset_fixture();
$special = array( '168.63.129.16', '100.100.100.200', '192.0.0.192', '::7f00:1', '::10.0.0.1', '::ffff:0:10.0.0.1', 'fec0::1', 'ff02::1', '100::1', '2001:db8::1', '2001:20::1', '3fff::1', '5f00::1', 'fd00:ec2::254' );
$content = '';
foreach ( $special as $i => $ip ) { $GLOBALS['wpcmcp_link_dns'][ "s$i.test" ] = array( $ip ); $content .= "<a href=\"http://s$i.test/\">x</a>"; }
$GLOBALS['wpcmcp_link_dns']['ports.test'] = array( '93.184.216.34' );
$GLOBALS['wpcmcp_link_dns']['ports.test.'] = array( '93.184.216.34' );
foreach ( array( 'http://ports.test:22/', 'http://ports.test:6379/', 'http://user:pw@ports.test/', 'http://ports.test./', 'http://2130706433/', 'http://0x7f.0.0.1/', 'http://127.1/', 'ftp://ports.test/', 'gopher://ports.test/', 'file:///etc/passwd' ) as $url ) { $content .= '<a href="' . $url . '">x</a>'; }
$GLOBALS['wpcmcp_link_responses']['HEAD https://8.8.8.8/to-user'] = array( 'response' => array( 'code' => 302 ), 'headers' => array( 'location' => 'http://a:b@10.0.0.1/' ) );
$GLOBALS['wpcmcp_link_responses']['HEAD https://8.8.8.8/to-file'] = array( 'response' => array( 'code' => 302 ), 'headers' => array( 'location' => 'file:///etc/passwd' ) );
$scan_id = wpcmcp_link_scan( array( 14 => $content . '<a href="https://8.8.8.8/to-user">x</a><a href="https://8.8.8.8/to-file">x</a>' ) );
wpcmcp_link_run_to_end( $scan_id );
check( 'special addresses, ports, schemes, credentials and number hosts are never requested', array( 'https://8.8.8.8/to-user', 'https://8.8.8.8/to-file' ) === array_column( $GLOBALS['wpcmcp_link_requests'], 'url' ), array_column( $GLOBALS['wpcmcp_link_requests'], 'url' ) );
$item = wpcmcp_link_item( wpcmcp_link_results( $scan_id ), 'https://8.8.8.8/to-user' );
check( 'a redirect with credentials is unknown and names the last page', 'unknown' === ( $item['status'] ?? '' ) && 'https://8.8.8.8/to-user' === ( $item['final_url'] ?? '' ), $item );

/* A process that dies in a step: the next step is already scheduled, and a URL that kills every step is given up. */
wpcmcp_link_reset_fixture();
$scan_id = wpcmcp_link_scan( array( 15 => '<a href="https://8.8.8.8/first">a</a><a href="https://1.1.1.1/kill">b</a><a href="https://9.9.9.9/last">c</a>' ) );
$GLOBALS['wpcmcp_link_scheduled'] = array();
$seen = null;
$GLOBALS['wps_hooks']['http_api_curl'][99][] = array( static function ( $h, $a, $url ) use ( &$seen ) { if ( 'https://1.1.1.1/kill' === $url ) { $seen = $GLOBALS['wpcmcp_link_scheduled']; } }, 3 );
WPCMCP_Link_Check::run_step( $scan_id );
check( 'the next step is scheduled before the requests, so a killed step does not end the scan', array( array( 'hook' => 'wpcmcp_link_check_step', 'args' => array( $scan_id ) ) ) === $seen, $seen );
unset( $GLOBALS['wps_hooks']['http_api_curl'][99] );
check( 'a finished scan leaves no scheduled step', 'complete' === call( 'link-scan-status', array( 'scan_id' => $scan_id ) )['status'] && array() === $GLOBALS['wpcmcp_link_scheduled'], $GLOBALS['wpcmcp_link_scheduled'] );

wpcmcp_link_reset_fixture();
$scan_id = wpcmcp_link_scan( array( 16 => '<a href="https://1.1.1.1/kill">b</a><a href="https://9.9.9.9/last">c</a>' ) );
/* The state after three steps that died on the first URL. */
$name = 'wpcmcp_link_scan_' . $scan_id;
if ( isset( $GLOBALS['wps']['options'][ $name ] ) ) {
	$kill = 'https://1.1.1.1/kill';
	$GLOBALS['wps']['options'][ $name ]['queue']       = array( array( 'url' => $kill, 'sources' => array( 16 => 'html' ), 'source_count' => 1 ) );
	$GLOBALS['wps']['options'][ $name ]['url_index']   = array( hash( 'sha256', $kill ) => 0 );
	$GLOBALS['wps']['options'][ $name ]['attempts']    = 3;
}
wpcmcp_link_run_to_end( $scan_id );
check( 'a URL that ended three steps is given up as unknown, and the scan goes on', 0 === wpcmcp_link_requests_for( 'https://1.1.1.1/kill' ) && 1 === wpcmcp_link_requests_for( 'https://9.9.9.9/last' ) && 'unknown' === ( wpcmcp_link_item( wpcmcp_link_results( $scan_id ), 'https://1.1.1.1/kill' )['status'] ?? '' ), $GLOBALS['wpcmcp_link_requests'] );

/* A scan that starts while another one is running is not lost. */
wpcmcp_link_reset_fixture();
$scan_id = wpcmcp_link_scan( array( 17 => '<a href="https://8.8.8.8/slow">a</a>' ) );
$before  = $GLOBALS['wps']['options'];
$second  = call( 'link-scan-start' );
$shared  = array();
foreach ( $before as $name => $value ) { if ( false !== strpos( $name, 'wpcmcp_link_scan' ) && is_array( $value ) && false !== strpos( json_encode( $value ), 'post_ids' ) ) { $shared[] = $name; } }
check( 'each scan has its own option, so a running step cannot overwrite another scan', array( 'wpcmcp_link_scan_' . $scan_id ) === $shared, $shared );

/* Password-protected content is behind a login: neither its links nor its title are read. */
wpcmcp_link_reset_fixture();
wps_post( 18, array( 'post_type' => 'post', 'post_status' => 'publish', 'post_password' => 'pw', 'post_content' => '<a href="https://8.8.8.8/secret">a</a>' ) );
$scan = call( 'link-scan-start' );
wpcmcp_link_run_to_end( $scan['scan_id'] );
check( 'links in password-protected content are not read', 0 === wpcmcp_link_results( $scan['scan_id'] )['total'] && array() === $GLOBALS['wpcmcp_link_requests'], $GLOBALS['wpcmcp_link_requests'] );
$scan_id = wpcmcp_link_scan( array( 19 => '<a href="https://8.8.8.8/later-private">a</a>' ) );
wpcmcp_link_run_to_end( $scan_id );
wps_post( 19, array( 'post_type' => 'post', 'post_status' => 'private', 'post_title' => 'Hidden title' ) );
check( 'a source that is no longer public is not named', false === strpos( json_encode( wpcmcp_link_results( $scan_id ) ), 'Hidden title' ) );

/* Cron has no user, so the support class refuses the Elementor document. The saved data is read instead. */
wpcmcp_link_reset_fixture();
wps_post( 20, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_content' => '' ) );
$GLOBALS['wps']['meta'][20]['_elementor_data'] = json_encode( array( array( 'settings' => array( 'link' => array( 'url' => 'https://8.8.8.8/from-elementor' ) ) ) ) );
WPCMCP_Elementor_Support::$data[20] = new WP_Error( 'wpcmcp_elementor_document_forbidden', 'no user' );
$scan = call( 'link-scan-start' );
wpcmcp_link_run_to_end( $scan['scan_id'] );
check( 'Elementor links are found when no user is signed in, as in cron', 1 === wpcmcp_link_requests_for( 'https://8.8.8.8/from-elementor' ), $GLOBALS['wpcmcp_link_requests'] );

/* A comma inside an image URL is part of the URL. */
wpcmcp_link_reset_fixture();
$scan_id = wpcmcp_link_scan( array( 21 => '<img srcset="https://8.8.8.8/w_300,c_fill/a.jpg 300w, https://1.1.1.1/b.jpg 2x,https://9.9.9.9/c.jpg 3x">' ) );
wpcmcp_link_run_to_end( $scan_id );
check( 'srcset URLs keep their commas', array( 'https://8.8.8.8/w_300,c_fill/a.jpg', 'https://1.1.1.1/b.jpg', 'https://9.9.9.9/c.jpg' ) === array_column( $GLOBALS['wpcmcp_link_requests'], 'url' ), array_column( $GLOBALS['wpcmcp_link_requests'], 'url' ) );

/* A host already in flight is deferred without advancing the scan cursor. */
wpcmcp_link_reset_fixture();
$locked_url = 'https://8.8.8.8/locked';
$scan_id = wpcmcp_link_scan( array( 10 => '<a href="' . $locked_url . '">locked</a>' ) );
$host_lock = 'wpcmcp_link_host_' . hash( 'sha256', '8.8.8.8' );
$GLOBALS['wps']['options'][ $host_lock ] = time();
WPCMCP_Link_Check::run_step( $scan_id );
check( 'a busy host is deferred without an HTTP request', 0 === count( $GLOBALS['wpcmcp_link_requests'] ), $GLOBALS['wpcmcp_link_requests'] );
unset( $GLOBALS['wps']['options'][ $host_lock ] );
WPCMCP_Link_Check::run_step( $scan_id );
check( 'a deferred URL is retried on the next step', 1 === wpcmcp_link_requests_for( $locked_url ), $GLOBALS['wpcmcp_link_requests'] );

/* Only the newest three scans are retained. */
wpcmcp_link_reset_fixture();
$first_scan = call( 'link-scan-start' );
call( 'link-scan-start' );
call( 'link-scan-start' );
$last_scan = call( 'link-scan-start' );
check( 'the oldest scan is removed after three newer scans', 'wpcmcp_link_scan_not_found' === code( call( 'link-scan-status', array( 'scan_id' => $first_scan['scan_id'] ) ) ) );
check( 'the newest scan is retained', 'complete' === ( call( 'link-scan-status', array( 'scan_id' => $last_scan['scan_id'] ) )['status'] ?? '' ) );

/* Elementor URL settings are read via WPCMCP_Elementor_Support, and sources are deduplicated by post. */
wpcmcp_link_reset_fixture();
$elementor_url = 'https://8.8.8.8/elementor-image';
$GLOBALS['wpcmcp_link_responses'][ 'HEAD ' . $elementor_url ] = array( 'response' => array( 'code' => 404 ), 'headers' => array() );
for ( $id = 100; $id < 150; $id++ ) {
	wps_post( $id, array( 'post_type' => 'post', 'post_status' => 'publish', 'post_content' => '<a href="' . $elementor_url . '">shared</a>', 'post_title' => 'Post ' . $id ) );
}
update_post_meta( 100, '_elementor_data', wp_json_encode( array( 'settings' => array( 'image' => array( 'url' => $elementor_url ) ) ) ) );
WPCMCP_Elementor_Support::$data[100] = array( array( 'settings' => array( 'image' => array( 'url' => $elementor_url ) ) ) );
$scan = call( 'link-scan-start' );
check( 'shared URL scan starts', ! is_wp_error( $scan ) && isset( $scan['scan_id'] ), $scan );
wpcmcp_link_run_to_end( $scan['scan_id'] );
$results = wpcmcp_link_results( $scan['scan_id'] );
$item = wpcmcp_link_item( $results, $elementor_url );
check( 'same URL in 50 posts is requested once', 1 === wpcmcp_link_requests_for( $elementor_url ), $GLOBALS['wpcmcp_link_requests'] );
check( 'same URL reports all 50 post sources', is_array( $item ) && 50 === count( $item['sources'] ), $item );
check( 'the number of sources is given', 50 === ( $item['source_count'] ?? 0 ), $item );

finish();
