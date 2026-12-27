<?php
/**
 * P01 review: what WordPress does on save and the plain stubs do not. Saving filters the title, content and excerpt for a
 * user without unfiltered_html, and a draft without a slug keeps an empty one.
 */
$stubs = file_get_contents( __DIR__ . '/../lib/wp-stubs.php' );
$stubs = str_replace( 'function wp_insert_post(', 'function p01_plain_insert(', $stubs, $swapped );
if ( 1 !== $swapped ) { echo "FAIL: wp-stubs.php changed; update this test\n"; exit( 1 ); }
$copy = tempnam( sys_get_temp_dir(), 'p01' );
file_put_contents( $copy, $stubs );
require $copy;
unlink( $copy );
$harness = str_replace( array( "require_once __DIR__ . '/wp-stubs.php';", '__DIR__' ), array( '', var_export( dirname( __DIR__ ) . '/lib', true ) ), file_get_contents( __DIR__ . '/../lib/harness.php' ) );
$copy = tempnam( sys_get_temp_dir(), 'p01' );
file_put_contents( $copy, $harness );
require $copy;
unlink( $copy );

/* Stands in for wp_filter_kses(): removes scripts and encodes a bare ampersand. */
function p01_kses( $text ) { return preg_replace( '/&(?!amp;|lt;|gt;)/', '&amp;', preg_replace( '#<(script|iframe)[^>]*>.*?</\1>#s', '', (string) $text ) ); }
function sanitize_post_field( $field, $value, $post_id, $context = 'display' ) { return p01_kses( $value ); }
function wp_encode_emoji( $text ) { return (string) $text; }
function sanitize_title( $value ) { return strtolower( trim( preg_replace( '/[^A-Za-z0-9%]+/', '-', (string) $value ), '-' ) ); }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . $path; }
function get_post_custom_keys( $id ) { return isset( $GLOBALS['wps']['meta'][ $id ] ) ? array_keys( $GLOBALS['wps']['meta'][ $id ] ) : false; }
function get_post_mime_type( $id ) { return 'image/jpeg'; }
function wp_get_attachment_url( $id ) { return ''; }
function wp_get_attachment_metadata( $id ) { return false; }
function wp_insert_post( $p, $wp_error = false ) {
	if ( 0 === strpos( $p['post_type'], 'wpcmcp_' ) ) { return p01_plain_insert( $p, $wp_error ); }
	foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $field ) { $p[ $field ] = sanitize_post_field( $field, $p[ $field ], 0, 'db' ); }
	$data = $p + array( 'post_name' => '' );
	return p01_plain_insert( apply_filters( 'wp_insert_post_data', $data, $p, $p, false ), $wp_error );
}

load_foundation();
foreach ( array( 'page-duplicate', 'media-read' ) as $slug ) {
	need( "modules/$slug/module.php" );
	check( "module $slug loads", true === WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" ) );
}
WPCMCP_Module_Registry::register_abilities();
WPCMCP_Module_Registry::boot();

function p01_copy( $input ) {
	$dry = call( 'page-duplicate', $input + array( 'dry_run' => true ) );
	return is_wp_error( $dry ) ? $dry : call( 'page-duplicate', $input + array( 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
}
function p01_new( $result ) { return is_wp_error( $result ) ? null : get_post( $result['new_post_id'] ); }

wps_post( 10, array( 'post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Draft without a slug', 'post_name' => '', 'post_content' => 'x' ) );
$result = p01_copy( array( 'source_id' => 10 ) );
check( 'a draft without a slug can be duplicated', p01_new( $result ) && '' === p01_new( $result )->post_name, $result );

$content = '<p>A & B</p><script>track("a\\\\b")</script><iframe src="https://example.test"></iframe>';
wps_post( 11, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'أسئلة & <em>أجوبة</em>', 'post_name' => 'q-a', 'post_content' => $content ) );
$result = p01_copy( array( 'source_id' => 11 ) );
check( 'a title with markup and an ampersand is copied exactly', p01_new( $result ) && 'أسئلة & <em>أجوبة</em>' === p01_new( $result )->post_title, $result );
check( 'content with an embed is copied exactly', p01_new( $result ) && $content === p01_new( $result )->post_content, $result );

$result = p01_copy( array( 'source_id' => 11, 'title' => 'Tom & Jerry' ) );
check( 'a new title is stored as WordPress filters it, with exact content', p01_new( $result ) && 'Tom &amp; Jerry' === p01_new( $result )->post_title && $content === p01_new( $result )->post_content, $result );

wps_post( 12, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Members', 'post_name' => 'members', 'post_password' => 'let\\me "in"' ) );
$result = p01_copy( array( 'source_id' => 12 ) );
check( 'the copy of a protected page stays protected', p01_new( $result ) && 'let\\me "in"' === p01_new( $result )->post_password, $result );
check( 'the password is not in the answer', ! is_wp_error( $result ) && false === strpos( wp_json_encode( $result ), 'let' ), $result );

$dry = call( 'page-duplicate', array( 'source_id' => 12, 'dry_run' => true ) );
check( 'a dry run returns no Elementor editor URL', ! is_wp_error( $dry ) && '' === $dry['elementor_editor_url'], $dry );
check( 'a copy without Elementor data returns no Elementor editor URL', ! is_wp_error( $result ) && '' === $result['elementor_editor_url'] && '' !== $result['edit_url'], $result );

wps_post( 13, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Kit' ) );
update_post_meta( 13, '_elementor_template_type', 'kit' );
check( 'the Elementor site kit cannot be duplicated', 'wpcmcp_duplicate_source_not_found' === code( call( 'page-duplicate', array( 'source_id' => 13, 'dry_run' => true ) ) ) );

$media = WPCMCP_Media_Read::list_media( array( 'search' => 'a' . str_repeat( 'ب', 199 ) ) );
check( 'a long Arabic media search is not cut inside a character', ! is_wp_error( $media ) && 'a' . str_repeat( 'ب', 199 ) === $GLOBALS['wps']['last_query']['s'], $GLOBALS['wps']['last_query'] );

finish();
