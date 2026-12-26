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

function wpcmcp_link_fake_http( $method, $url, $args ) {
	$GLOBALS['wpcmcp_link_requests'][] = array( 'method' => $method, 'url' => $url, 'args' => $args );
	$key = $method . ' ' . $url;
	if ( isset( $GLOBALS['wpcmcp_link_responses'][ $key ] ) ) { return $GLOBALS['wpcmcp_link_responses'][ $key ]; }
	return array( 'response' => array( 'code' => 200 ), 'headers' => array(), 'body' => '' );
}
function wpcmcp_link_reset_fixture() {
	wps_reset();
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
for ( $i = 0; $i < 2001; $i++ ) { $content .= '<a href="https://8.8.8.8/cap-' . $i . '">item</a>'; }
$scan_id = wpcmcp_link_scan( array( 9 => $content ) );
WPCMCP_Link_Check::run_step( $scan_id );
check( 'one cron step checks at most 20 URLs', 20 === count( $GLOBALS['wpcmcp_link_requests'] ), $GLOBALS['wpcmcp_link_requests'] );
$timeouts = array_filter( $GLOBALS['wpcmcp_link_requests'], static function ( $request ) { return 5 !== ( $request['args']['timeout'] ?? 0 ) || 0 !== ( $request['args']['redirection'] ?? -1 ); } );
check( 'each request has a five-second timeout and manual redirect handling', 0 === count( $timeouts ), $timeouts );
$status = call( 'link-scan-status', array( 'scan_id' => $scan_id ) );
check( 'one scan is capped at 2,000 unique URLs', 2000 === ( $status['total'] ?? 0 ), $status );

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

finish();
