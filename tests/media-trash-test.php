<?php
/**
 * Behavioural stub tests for media-list-missing-alt, media-update-alt, wordpress-trash-page and wordpress-restore-page.
 * Run: php tests/media-trash-test.php. EMPTY_TRASH_DAYS is a constant, so each value runs in its own process.
 */
error_reporting( E_ALL );
$scenario = isset( $argv[1] ) ? $argv[1] : '';
if ( '' === $scenario ) {
	$bad = 0;
	foreach ( array( 'days30', 'days0', 'undefined' ) as $name ) {
		passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . $name, $code );
		$bad += 0 === $code ? 0 : 1;
	}
	exit( $bad ? 1 : 0 );
}
define( 'ABSPATH', __DIR__ );
if ( 'days30' === $scenario ) { define( 'EMPTY_TRASH_DAYS', 30 ); }
if ( 'days0' === $scenario ) { define( 'EMPTY_TRASH_DAYS', 0 ); }

class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code, $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function __( $s ) { return $s; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wp_generate_uuid4() { return 'uuid'; }
function wp_slash( $v ) { return addslashes( $v ); }
function get_current_user_id() { return 7; }
function current_user_can( $cap ) { return ! in_array( $cap, $GLOBALS['denied'], true ); }
function current_time() { return '2026-02-02 00:00:00'; }
function get_post( $id ) { return isset( $GLOBALS['posts'][ $id ] ) ? clone $GLOBALS['posts'][ $id ] : null; }
function get_post_field( $f, $id ) { return $GLOBALS['posts'][ $id ]->$f; }
function get_post_mime_type( $id ) { return 'image/png'; }
function wp_get_attachment_url( $id ) { return "https://example.com/$id.png"; }
function wp_attachment_is_image( $id ) { return 5000 !== $id; }
function metadata_exists( $t, $id, $k ) { return isset( $GLOBALS['meta'][ $id ][ $k ] ); }
function get_post_meta( $id, $k ) { return $GLOBALS['meta'][ $id ][ $k ] ?? ''; }
function update_post_meta( $id, $k, $v ) { if ( $GLOBALS['drop_meta'] === $k ) { return false; } $GLOBALS['meta'][ $id ][ $k ] = is_string( $v ) ? stripslashes( $v ) : (string) $v; return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['meta'][ $id ][ $k ] ); return true; }
function wp_insert_post( $p ) {
	/* Core removes the slashes from what it is given. */
	if ( isset( $p['post_content'] ) ) { $p['post_content'] = stripslashes( $p['post_content'] ); }
	if ( $GLOBALS['fail_checkpoint'] && 'wpcmcp_content_cp' === $p['post_type'] ) { return new WP_Error( 'insert_failed', 'x' ); }
	$id = ++$GLOBALS['next']; $GLOBALS['posts'][ $id ] = (object) ( $p + array( 'ID' => $id ) ); return $id;
}
function wp_update_post( $p ) {
	if ( $GLOBALS['fail_touch'] > 0 ) { $GLOBALS['fail_touch']--; return new WP_Error( 'touch_failed', 'x' ); }
	foreach ( $p as $k => $v ) { $GLOBALS['posts'][ $p['ID'] ]->$k = $v; }
	$GLOBALS['posts'][ $p['ID'] ]->post_modified_gmt = '2026-02-02 00:00:00'; return $p['ID'];
}
function wp_delete_post( $id ) { $GLOBALS['deleted'][] = $id; unset( $GLOBALS['posts'][ $id ] ); return true; }
function wp_trash_post( $id ) {
	$GLOBALS['trash_calls']++;
	if ( ! defined( 'EMPTY_TRASH_DAYS' ) || ! EMPTY_TRASH_DAYS ) { return wp_delete_post( $id ); } // Core deletes permanently here.
	if ( 'refuse' === $GLOBALS['trash_mode'] ) { return false; }
	update_post_meta( $id, '_wp_trash_meta_status', $GLOBALS['posts'][ $id ]->post_status );
	update_post_meta( $id, '_wp_trash_meta_time', 123 );
	wp_update_post( array( 'ID' => $id, 'post_status' => 'half' === $GLOBALS['trash_mode'] ? 'pending' : 'trash' ) );
	return get_post( $id );
}
function wp_untrash_post( $id ) {
	delete_post_meta( $id, '_wp_trash_meta_status' ); delete_post_meta( $id, '_wp_trash_meta_time' );
	wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ); return get_post( $id );
}
/** Core semantics: 'offset' wins over 'paged'. */
function get_posts( $q ) {
	$found = array();
	foreach ( $GLOBALS['posts'] as $p ) { if ( 'attachment' === $p->post_type && '' === get_post_meta( $p->ID, '_wp_attachment_image_alt' ) ) { $found[] = $p; } }
	$offset = $q['offset'] ?? ( ( $q['paged'] ?? 1 ) - 1 ) * $q['posts_per_page'];
	return array_slice( $found, $offset, $q['posts_per_page'] );
}
foreach ( array( 'audit', 'page-support', 'content-checkpoint', 'media-abilities', 'page-lifecycle-abilities' ) as $f ) { require dirname( __DIR__ ) . "/wp-control-mcp/includes/class-wpcmcp-$f.php"; }

const OLD = '2026-01-01 00:00:00';
const ALT = '_wp_attachment_image_alt';
function reset_state() {
	$GLOBALS['posts'] = array();
	foreach ( array( 5 => array( 'page', 'publish' ), 9 => array( 'post', 'publish' ), 20 => array( 'attachment', 'inherit' ) ) as $id => $d ) {
		$GLOBALS['posts'][ $id ] = (object) array( 'ID' => $id, 'post_type' => $d[0], 'post_status' => $d[1], 'post_title' => "t$id", 'post_name' => "n$id", 'post_parent' => 0, 'post_content' => 'c', 'post_modified_gmt' => OLD );
	}
	$GLOBALS['meta'] = array(); $GLOBALS['denied'] = array(); $GLOBALS['next'] = 100; $GLOBALS['deleted'] = array(); $GLOBALS['trash_calls'] = 0;
	$GLOBALS['trash_mode'] = ''; $GLOBALS['drop_meta'] = ''; $GLOBALS['fail_touch'] = 0; $GLOBALS['fail_checkpoint'] = false;
}
$passed = 0; $failed = 0;
function check( $label, $ok ) { global $passed, $failed; if ( $ok ) { $passed++; } else { $failed++; echo "FAIL: $label\n"; } }
function code( $r ) { return is_wp_error( $r ) ? $r->get_error_code() : ''; }
function trash( $o = array() ) { return WPCMCP_Page_Lifecycle_Abilities::trash_page( $o + array( 'page_id' => 5, 'confirm' => true, 'expected_modified_gmt' => OLD ) ); }
function restore( $o = array() ) { return WPCMCP_Page_Lifecycle_Abilities::restore_page( $o + array( 'page_id' => 5, 'confirm' => true, 'expected_modified_gmt' => $GLOBALS['posts'][5]->post_modified_gmt ) ); }
function alt( $o = array() ) { return WPCMCP_Media_Abilities::update_alt( $o + array( 'media_id' => 20, 'alt_text' => 'New', 'confirm' => true, 'expected_modified_gmt' => OLD ) ); }
function audit() { $f = array( 'status' => '' ); foreach ( $GLOBALS['posts'] as $p ) { if ( 'wpcmcp_audit' === $p->post_type ) { $f = json_decode( $p->post_content, true ); } } return $f; }

reset_state();
if ( 'days30' !== $scenario ) {
	check( 'trash refused', 'wpcmcp_trash_disabled' === code( trash() ) );
	$GLOBALS['posts'][5]->post_status = 'trash';
	check( 'restore refused', 'wpcmcp_trash_disabled' === code( restore() ) );
	check( 'nothing deleted and core never called', 0 === $GLOBALS['trash_calls'] && array() === $GLOBALS['deleted'] && isset( $GLOBALS['posts'][5] ) );
} else {
	foreach ( array( false, 'true', 1, null ) as $c ) { check( 'trash needs strict confirm', 'wpcmcp_confirmation_required' === code( trash( array( 'confirm' => $c ) ) ) ); }
	check( 'trash needs version', 'wpcmcp_page_version_required' === code( trash( array( 'expected_modified_gmt' => '' ) ) ) );
	check( 'trash refuses stale version', 'wpcmcp_edit_conflict' === code( trash( array( 'expected_modified_gmt' => '2020-01-01 00:00:00' ) ) ) );
	check( 'trash refuses posts', 'wpcmcp_page_not_found' === code( trash( array( 'page_id' => 9 ) ) ) );
	$denied = array( 'delete_post' ); check( 'trash needs delete_post', 'wpcmcp_page_delete_forbidden' === code( trash() ) );
	$denied = array( 'edit_post' ); check( 'trash needs edit_post', 'wpcmcp_forbidden' === code( trash() ) );
	$denied = array(); check( 'restore refuses a live page', 'wpcmcp_page_not_trashed' === code( restore() ) );
	$fail_checkpoint = true; check( 'no checkpoint, no trash', 'insert_failed' === code( trash() ) );
	$fail_checkpoint = false; check( 'refusals never reached core', 0 === $trash_calls );

	$r = trash();
	check( 'trash succeeds', ! is_wp_error( $r ) && 'trash' === $r['status'] && 'trash' === $posts[5]->post_status && array() === $deleted );
	check( 'trash output matches schema', array_keys( $r ) === WPCMCP_Page_Lifecycle_Abilities::output_schema()['required'] );
	check( 'trash audited with checkpoint', 'success' === audit()['status'] && $r['checkpoint_id'] === audit()['checkpoint_id'] );
	check( 'second trash refused', 'wpcmcp_page_already_trashed' === code( trash() ) );
	check( 'restore refuses stale version', 'wpcmcp_edit_conflict' === code( restore( array( 'expected_modified_gmt' => OLD ) ) ) );
	$denied = array( 'delete_post' ); check( 'restore needs delete_post', 'wpcmcp_page_restore_forbidden' === code( restore() ) );
	$denied = array(); $r = restore();
	check( 'restore succeeds as draft', ! is_wp_error( $r ) && 'draft' === $r['status'] && 'success' === audit()['status'] );

	reset_state(); $trash_mode = 'refuse'; $r = trash();
	check( 'refused trash reported and audited', 'wpcmcp_page_lifecycle_failed' === code( $r ) && 'publish' === $posts[5]->post_status && 'failed' === audit()['status'] );
	reset_state(); $trash_mode = 'half'; $r = trash();
	check( 'wrong status rolls back to publish', 'wpcmcp_page_lifecycle_failed' === code( $r ) && 'publish' === $posts[5]->post_status && ! metadata_exists( 'post', 5, '_wp_trash_meta_status' ) && 'rolled_back' === audit()['status'] );

	reset_state();
	for ( $i = 1000; $i < 1007; $i++ ) { $posts[ $i ] = clone $posts[20]; $posts[ $i ]->ID = $i; }
	$meta[1003][ ALT ] = 'has alt'; $seen = array(); $page = 0;
	do { $l = WPCMCP_Media_Abilities::list_missing_alt( array( 'page' => ++$page, 'per_page' => 2 ) ); $seen = array_merge( $seen, array_column( $l['items'], 'id' ) ); } while ( $l['has_more'] && $page < 20 );
	check( 'paging returns every image exactly once', array( 20, 1000, 1001, 1002, 1004, 1005, 1006 ) === $seen );
	check( 'has_more ends on the last page', 4 === $page );

	reset_state();
	foreach ( array( false, 'true', 1 ) as $c ) { check( 'alt needs strict confirm', 'wpcmcp_confirmation_required' === code( alt( array( 'confirm' => $c ) ) ) ); }
	check( 'alt needs version', 'wpcmcp_media_version_required' === code( alt( array( 'expected_modified_gmt' => '' ) ) ) );
	check( 'alt refuses stale version', 'wpcmcp_media_edit_conflict' === code( alt( array( 'expected_modified_gmt' => '2020-01-01 00:00:00' ) ) ) );
	check( 'alt refuses non-attachments', 'wpcmcp_media_not_found' === code( alt( array( 'media_id' => 5 ) ) ) );
	$denied = array( 'edit_post' ); check( 'alt needs edit_post', 'wpcmcp_media_forbidden' === code( alt() ) );
	$denied = array(); check( 'refusals write nothing', array() === $meta );
	$r = alt( array( 'alt_text' => 'It\'s "new" \\ ok' ) );
	check( 'alt saved exactly', ! is_wp_error( $r ) && 'It\'s "new" \\ ok' === $meta[20][ ALT ] && $r['checkpoint_id'] > 0 && 'success' === audit()['status'] );
	check( 'alt moves the version', OLD !== $r['modified_gmt'] );
	check( 'alt output matches schema', array_keys( $r ) === WPCMCP_Media_Abilities::update_alt_output_schema()['required'] );
	reset_state(); $drop_meta = ALT; $r = alt();
	check( 'dropped alt write reported', 'wpcmcp_media_alt_update_failed' === code( $r ) && 'rolled_back' === audit()['status'] );
	reset_state(); $meta[20][ ALT ] = 'Before'; $fail_touch = 1; $r = alt();
	check( 'failed timestamp restores old alt', 'wpcmcp_media_alt_update_failed' === code( $r ) && 'Before' === $meta[20][ ALT ] && 'rolled_back' === audit()['status'] );
	reset_state(); $fail_touch = 2; $r = alt();
	check( 'failed rollback reported honestly', 'failed' === audit()['status'] );
}
echo "media-trash [$scenario]: $passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
