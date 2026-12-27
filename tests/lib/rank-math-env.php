<?php
/**
 * Shared environment for RM1-RM3: WordPress functions the shared stubs lack, and a get_post_meta() that behaves like
 * core (single=false returns a list), so duplicate rows can be told apart from one array value.
 */
$lib     = __DIR__;
$stubs   = str_replace( 'function get_post_meta(', 'function rm_stub_get_post_meta(', file_get_contents( "$lib/wp-stubs.php" ), $swapped );
$harness = str_replace( "require_once __DIR__ . '/wp-stubs.php';", '', file_get_contents( "$lib/harness.php" ), $cut );
if ( 1 !== $swapped || 1 !== $cut ) { echo "FAIL: tests/lib changed; update tests/lib/rank-math-env.php\n"; exit( 1 ); }
$harness = str_replace( '__DIR__', var_export( $lib, true ), $harness );
eval( '?>' . $stubs );
eval( '?>' . $harness );

/* $GLOBALS['dupes'][id][key] adds extra rows. */
$GLOBALS['dupes'] = array();
function get_post_meta( $id, $key = '', $single = false ) {
	$has = isset( $GLOBALS['wps']['meta'][ $id ][ $key ] );
	if ( $single ) { return $has ? $GLOBALS['wps']['meta'][ $id ][ $key ] : ''; }
	$rows = $has ? array( $GLOBALS['wps']['meta'][ $id ][ $key ] ) : array();
	return isset( $GLOBALS['dupes'][ $id ][ $key ] ) ? array_merge( $rows, $GLOBALS['dupes'][ $id ][ $key ] ) : $rows;
}
function wp_check_invalid_utf8( $t ) { return 1 === preg_match( '//u', (string) $t ) ? (string) $t : ''; }
function wp_strip_all_tags( $t ) { return trim( strip_tags( (string) $t ) ); }
function wp_parse_url( $u ) { return (array) parse_url( (string) $u ); }
function sanitize_meta( $k, $v ) { return $v; }
function wp_get_attachment_url( $id ) { return 'https://example.test/wp-content/uploads/img-' . (int) $id . '.jpg'; }
function add_option( $k, $v ) { if ( array_key_exists( $k, $GLOBALS['wps']['options'] ) ) { return false; } $GLOBALS['wps']['options'][ $k ] = $v; return true; }
function url_to_postid( $url ) { $path = trim( (string) parse_url( $url, PHP_URL_PATH ), '/' ); foreach ( $GLOBALS['wps']['posts'] as $p ) { if ( $p->post_name === $path ) { return $p->ID; } } return 0; }
function rm_arr( $r ) { return is_array( $r ) ? $r : array(); }
