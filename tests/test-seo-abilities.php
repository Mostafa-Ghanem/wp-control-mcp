<?php
/**
 * Stubbed unit tests for seo-get-meta / seo-update-meta. No WordPress needed:
 *   php tests/test-seo-abilities.php
 *
 * SEO plugin detection uses constants, so each scenario runs in its own PHP process.
 */

$scenario = isset( $argv[1] ) ? $argv[1] : '';

if ( '' === $scenario ) {
	$failed = 0;
	foreach ( array( 'none', 'both', 'yoast', 'rank_math' ) as $name ) {
		passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . $name, $code );
		$failed += 0 === $code ? 0 : 1;
	}
	echo $failed ? "SEO ability tests FAILED\n" : "SEO ability tests passed\n";
	exit( $failed ? 1 : 0 );
}

define( 'ABSPATH', __DIR__ . '/' );
if ( 'yoast' === $scenario || 'both' === $scenario ) { define( 'WPSEO_VERSION', '29.0' ); }
if ( 'rank_math' === $scenario || 'both' === $scenario ) { define( 'RANK_MATH_VERSION', '1.0.285' ); }

class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code, $message = '', $data = array() ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
class WPSEO_Options {
	public static function get( $key, $default = null ) { return $GLOBALS['yoast_restrict_advanced']; }
}

function is_wp_error( $v ) { return $v instanceof WP_Error; }
function __( $t ) { return $t; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $v ) { return trim( preg_replace( '/%[a-f0-9]{2}/i', '', strip_tags( (string) $v ) ) ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function wp_strip_all_tags( $v ) { return trim( strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $v ) ) ); }
function wp_check_invalid_utf8( $v ) { return 1 === preg_match( '//u', $v ) ? $v : ''; }
function wp_parse_url( $v ) { return parse_url( $v ); }
function esc_url_raw( $v ) { return str_replace( array( '"', '<', '>' ), '', $v ); }
function wp_slash( $v ) { return is_string( $v ) ? addslashes( $v ) : $v; }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wp_generate_uuid4() { static $n = 0; return 'uuid-' . ( ++$n ); }
function get_current_user_id() { return 7; }
function current_user_can( $cap, $id = null ) { return ! in_array( $cap, $GLOBALS['denied'], true ); }
function add_action( $hook ) { $GLOBALS['hooks'][] = $hook; }
function register_post_type() {}
function wp_register_ability( $name, $args ) { $GLOBALS['abilities'][ $name ] = $args; }
function get_post( $id ) { return isset( $GLOBALS['posts'][ $id ] ) ? $GLOBALS['posts'][ $id ] : null; }
function sanitize_meta( $key, $value ) { return $GLOBALS['sanitizer'] ? call_user_func( $GLOBALS['sanitizer'], $key, $value ) : $value; }
function metadata_exists( $type, $id, $key ) { return isset( $GLOBALS['meta'][ $id ][ $key ] ); }
function get_post_meta( $id, $key ) { return isset( $GLOBALS['meta'][ $id ][ $key ] ) ? $GLOBALS['meta'][ $id ][ $key ] : ''; }
function update_post_meta( $id, $key, $value ) {
	$value = is_string( $value ) ? stripslashes( $value ) : $value;
	if ( $GLOBALS['corrupt_key'] === $key && $GLOBALS['corrupt_times'] > 0 ) { $GLOBALS['corrupt_times']--; $value = 'corrupted'; }
	$GLOBALS['meta'][ $id ][ $key ] = $value;
}
function delete_post_meta( $id, $key ) { unset( $GLOBALS['meta'][ $id ][ $key ] ); }
function wp_insert_post( $arr ) {
	$id = ++$GLOBALS['next_id'];
	$GLOBALS['posts'][ $id ] = (object) ( $arr + array( 'ID' => $id, 'post_content' => '' ) );
	return $id;
}
function get_posts( $q ) {
	$ids = array();
	foreach ( $GLOBALS['posts'] as $id => $p ) {
		if ( $p->post_type === $q['post_type'] && get_post_meta( $id, $q['meta_key'] ) === $q['meta_value'] ) { $ids[] = $id; }
	}
	rsort( $ids );
	return $ids;
}
function wp_delete_post( $id ) { unset( $GLOBALS['posts'][ $id ], $GLOBALS['meta'][ $id ] ); }
function apply_filters( $hook, $value = null ) { return $value; }
function add_filter() {}
function current_time() { return gmdate( 'Y-m-d H:i:s' ); }
function get_object_taxonomies() { return array(); }

$inc = dirname( __DIR__ ) . '/wp-control-mcp/includes/';
require $inc . 'class-wpcmcp-audit.php';
require $inc . 'class-wpcmcp-page-support.php';
require $inc . 'class-wpcmcp-state-checkpoint.php';
require $inc . 'class-wpcmcp-guard.php';
require $inc . 'class-wpcmcp-rank-math-onpage.php';
require $inc . 'class-wpcmcp-seo-abilities.php';
require $inc . 'class-wpcmcp-user-enum-abilities.php';
require $inc . 'class-wpcmcp-abilities.php';

function reset_state() {
	$GLOBALS['posts'] = array(
		5 => (object) array( 'ID' => 5, 'post_type' => 'page', 'post_status' => 'publish', 'post_modified_gmt' => '2026-01-01 00:00:00' ),
		6 => (object) array( 'ID' => 6, 'post_type' => 'post', 'post_status' => 'publish', 'post_modified_gmt' => '2026-01-01 00:00:00' ),
	);
	$GLOBALS['meta'] = array();
	$GLOBALS['next_id'] = 100;
	$GLOBALS['denied'] = array();
	$GLOBALS['sanitizer'] = null;
	$GLOBALS['corrupt_key'] = '';
	$GLOBALS['corrupt_times'] = 0;
	$GLOBALS['yoast_restrict_advanced'] = true;
}

$tests = 0;
$failures = 0;
function ok( $condition, $label ) {
	global $tests, $failures;
	$tests++;
	if ( ! $condition ) { $failures++; echo "  FAIL: $label\n"; }
}
function code( $r ) { return is_wp_error( $r ) ? $r->get_error_code() : 'not-an-error'; }
function get_state( $id = 5 ) { return WPCMCP_SEO_Abilities::get_meta( array( 'page_id' => $id ) ); }
function update( $fields, $override = array() ) {
	$s = get_state();
	return WPCMCP_SEO_Abilities::update_meta( $override + $fields + array( 'page_id' => 5, 'confirm' => true, 'expected_modified_gmt' => $s['modified_gmt'], 'expected_seo_hash' => $s['seo_hash'] ) );
}
function count_type( $type ) { return count( array_filter( $GLOBALS['posts'], static function ( $p ) use ( $type ) { return $p->post_type === $type; } ) ); }
function last_audit() {
	$found = null;
	foreach ( $GLOBALS['posts'] as $p ) { if ( 'wpcmcp_audit' === $p->post_type ) { $found = json_decode( stripslashes( $p->post_content ), true ); } }
	return $found;
}

reset_state();

if ( 'none' === $scenario || 'both' === $scenario ) {
	$expected = 'none' === $scenario ? 'wpcmcp_seo_plugin_inactive' : 'wpcmcp_seo_plugin_conflict';
	ok( $expected === code( get_state() ), 'get reports ' . $expected );
	$r = WPCMCP_SEO_Abilities::update_meta( array( 'page_id' => 5, 'title' => 'x', 'confirm' => true, 'expected_modified_gmt' => 'x', 'expected_seo_hash' => 'x' ) );
	ok( $expected === code( $r ), 'update reports ' . $expected );
	ok( array() === $GLOBALS['meta'], 'nothing written' );
} else {
	$keys = WPCMCP_SEO_Abilities::META_KEYS[ $scenario ];

	$s = get_state();
	ok( $scenario === $s['seo_plugin'] && '' === $s['title'] && '' === $s['description'] && '' === $s['canonical'], 'empty page read' );
	ok( 64 === strlen( $s['seo_hash'] ), 'hash returned' );
	ok( array_keys( $s ) === WPCMCP_SEO_Abilities::get_output_schema()['required'], 'get output matches schema' );
	ok( 'wpcmcp_page_not_found' === code( get_state( 6 ) ), 'posts are refused' );
	$GLOBALS['denied'] = array( 'edit_post' );
	ok( 'wpcmcp_forbidden' === code( get_state() ), 'per-page capability checked' );
	reset_state();

	ok( 'wpcmcp_confirmation_required' === code( update( array( 'title' => 'T' ), array( 'confirm' => false ) ) ), 'confirm required' );
	ok( 'wpcmcp_confirmation_required' === code( update( array( 'title' => 'T' ), array( 'confirm' => 'false' ) ) ), 'string confirm refused' );
	ok( 'wpcmcp_seo_version_required' === code( update( array( 'title' => 'T' ), array( 'expected_modified_gmt' => '' ) ) ), 'modified_gmt required' );
	ok( 'wpcmcp_seo_version_required' === code( update( array( 'title' => 'T' ), array( 'expected_seo_hash' => '' ) ) ), 'seo hash required' );
	ok( 'wpcmcp_edit_conflict' === code( update( array( 'title' => 'T' ), array( 'expected_modified_gmt' => '2000-01-01 00:00:00' ) ) ), 'stale page refused' );
	$stale = get_state();
	$GLOBALS['meta'][5][ $keys['title'] ] = 'someone else';
	ok( 'wpcmcp_seo_edit_conflict' === code( update( array( 'title' => 'T' ), array( 'expected_seo_hash' => $stale['seo_hash'] ) ) ), 'stale SEO values refused' );
	ok( 'someone else' === get_post_meta( 5, $keys['title'] ), 'stale write did not apply' );
	ok( 'wpcmcp_no_changes' === code( update( array() ) ), 'no fields' );
	foreach ( array( '/relative', 'javascript:alert(1)', 'ftp://example.com/', 'https://exa mple.com/', 'https://example.com/"x' ) as $bad ) {
		ok( 'wpcmcp_seo_invalid_canonical' === code( update( array( 'canonical' => $bad ) ) ), "bad canonical $bad" );
	}
	ok( 'wpcmcp_seo_invalid_value' === code( update( array( 'title' => str_repeat( 'a', 501 ) ) ) ), 'title too long' );
	ok( 'wpcmcp_seo_invalid_value' === code( update( array( 'title' => array( 'x' ) ) ) ), 'non-string title' );
	ok( 'wpcmcp_seo_invalid_value' === code( update( array( 'title' => '<b></b>' ) ) ), 'markup-only title does not clear' );
	ok( 0 === count_type( 'wpcmcp_state_cp' ), 'rejected calls create no checkpoint' );

	reset_state();
	$title = 'My %date% %%category%% "quoted" \\ title';
	$r = update( array( 'title' => $title, 'description' => "Line one\nline two <b>bold</b>", 'canonical' => 'https://example.com/a?b=1&c=2' ) );
	ok( ! is_wp_error( $r ) && array( 'title', 'description', 'canonical' ) === $r['updated_fields'], 'all fields updated' );
	ok( $title === get_post_meta( 5, $keys['title'] ), 'variables, quotes and backslash survive' );
	ok( 'Line one line two bold' === get_post_meta( 5, $keys['description'] ), 'description flattened and stripped' );
	ok( 'https://example.com/a?b=1&c=2' === get_post_meta( 5, $keys['canonical'] ), 'canonical stored in ' . $keys['canonical'] );
	ok( array_keys( $r ) === WPCMCP_SEO_Abilities::update_output_schema()['required'], 'update output matches schema' );
	ok( 1 === count_type( 'wpcmcp_state_cp' ) && $r['checkpoint_id'] > 0, 'checkpoint created' );
	$audit = last_audit();
	ok( 'success' === $audit['status'] && $audit['id'] === $r['audit_request_id'] && $audit['checkpoint_id'] === $r['checkpoint_id'], 'success audited' );
	ok( false === strpos( json_encode( $audit ), 'example.com' ), 'audit holds hashes only' );

	$again = update( array( 'title' => $title ) );
	ok( ! is_wp_error( $again ) && array() === $again['updated_fields'] && 0 === $again['checkpoint_id'], 'same value is a no-op' );

	$r = update( array( 'canonical' => '' ) );
	ok( ! is_wp_error( $r ) && ! metadata_exists( 'post', 5, $keys['canonical'] ), 'empty string deletes override' );
	ok( $title === get_post_meta( 5, $keys['title'] ), 'omitted fields untouched' );

	// Verification failure on the second field restores both.
	$GLOBALS['corrupt_key'] = $keys['description'];
	$GLOBALS['corrupt_times'] = 1;
	$r = update( array( 'title' => 'New', 'description' => 'New desc' ) );
	ok( 'wpcmcp_seo_verification_failed' === code( $r ) && true === $r->get_error_data()['rolled_back'], 'verification failure reported' );
	ok( $title === get_post_meta( 5, $keys['title'] ) && 'Line one line two bold' === get_post_meta( 5, $keys['description'] ), 'previous values restored' );
	ok( 'rolled_back' === last_audit()['status'], 'rollback audited' );

	$GLOBALS['corrupt_times'] = 2;
	$r = update( array( 'description' => 'Other' ) );
	ok( false === $r->get_error_data()['rolled_back'] && 'failed' === last_audit()['status'], 'failed rollback is reported honestly' );

	// The SEO plugin's sanitizer is authoritative.
	reset_state();
	$GLOBALS['sanitizer'] = static function ( $key, $value ) { return strtoupper( $value ); };
	$r = update( array( 'title' => 'abc' ) );
	ok( ! is_wp_error( $r ) && 'ABC' === $r['title'], 'plugin normalisation is not treated as failure' );
	$GLOBALS['sanitizer'] = static function () { return ''; };
	ok( 'wpcmcp_seo_value_rejected' === code( update( array( 'title' => 'zzz' ) ) ) && 'ABC' === get_post_meta( 5, $keys['title'] ), 'rejected value leaves old one' );

	reset_state();
	for ( $i = 0; $i < 12; $i++ ) { update( array( 'title' => "v$i" ) ); }
	ok( 10 === count_type( 'wpcmcp_state_cp' ), 'checkpoints pruned to 10' );

	// Field capabilities.
	reset_state();
	if ( 'yoast' === $scenario ) {
		$GLOBALS['denied'] = array( 'wpseo_edit_advanced_metadata', 'wpseo_manage_options' );
		ok( 'wpcmcp_seo_field_forbidden' === code( update( array( 'title' => 'T', 'canonical' => 'https://example.com/' ) ) ), 'canonical needs advanced cap' );
		ok( array() === $GLOBALS['meta'], 'no partial write' );
		ok( ! is_wp_error( update( array( 'title' => 'T' ) ) ), 'title only needs edit_post' );
		$GLOBALS['yoast_restrict_advanced'] = false;
		ok( ! is_wp_error( update( array( 'canonical' => 'https://example.com/' ) ) ), 'restriction off allows canonical' );
	} else {
		$GLOBALS['denied'] = array( 'rank_math_onpage_advanced' );
		ok( 'wpcmcp_seo_field_forbidden' === code( update( array( 'canonical' => 'https://example.com/' ) ) ), 'canonical needs onpage_advanced' );
		ok( ! is_wp_error( update( array( 'title' => 'T' ) ) ), 'title allowed with onpage_general' );
		$GLOBALS['denied'] = array( 'rank_math_onpage_general' );
		ok( 'wpcmcp_seo_field_forbidden' === code( update( array( 'description' => 'D' ) ) ), 'description needs onpage_general' );
	}

	// Registration.
	WPCMCP_SEO_Abilities::register_abilities();
	ok( array_keys( $GLOBALS['abilities'] ) === WPCMCP_SEO_Abilities::tool_names(), 'both abilities registered' );
	ok( array() === array_diff( WPCMCP_SEO_Abilities::tool_names(), WPCMCP_Abilities::tool_names() ), 'exposed on the MCP server' );
	ok( 43 === count( WPCMCP_Abilities::tool_names() ) && 43 === count( array_unique( WPCMCP_Abilities::tool_names() ) ), '34 existing + 9 Phase 7 tools, no repeats' );
}

echo "  [$scenario] $tests assertions, $failures failed\n";
exit( $failures ? 1 : 0 );
