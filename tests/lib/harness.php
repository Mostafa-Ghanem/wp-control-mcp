<?php
/** Assertions and loaders shared by tests/acceptance/*-test.php. Set WPCMCP_PLUGIN_DIR to test another copy of the plugin. */
require_once __DIR__ . '/wp-stubs.php';
define( 'WPT_PLUGIN', rtrim( getenv( 'WPCMCP_PLUGIN_DIR' ) ?: dirname( __DIR__, 2 ) . '/wp-control-mcp', '/\\' ) );
define( 'WPT_PREFIX', 'grenada-wp-control/' );
$GLOBALS['wpt'] = array( 0, 0 );

function check( $label, $ok, $got = null ) {
	if ( true === $ok ) { $GLOBALS['wpt'][0]++; return; }
	$GLOBALS['wpt'][1]++; echo "FAIL: $label" . ( null === $got ? '' : ' | got ' . substr( json_encode( is_wp_error( $got ) ? array( $got->get_error_code(), $got->get_error_message(), $got->get_error_data() ) : $got ), 0, 400 ) ) . "\n";
}
function code( $r ) { return is_wp_error( $r ) ? $r->get_error_code() : ''; }
function err( $r, $key ) { $d = is_wp_error( $r ) ? $r->get_error_data() : null; return is_array( $d ) && isset( $d[ $key ] ) ? $d[ $key ] : null; }
function finish() { printf( "%s: %d passed, %d failed\n", basename( $_SERVER['SCRIPT_NAME'] ), $GLOBALS['wpt'][0], $GLOBALS['wpt'][1] ); exit( $GLOBALS['wpt'][1] || ! $GLOBALS['wpt'][0] ? 1 : 0 ); }
/** Load a plugin file, or stop with a readable failure when it does not exist yet. */
function need( $relative ) { $f = WPT_PLUGIN . '/' . $relative; if ( ! is_file( $f ) ) { echo "FAIL: not implemented yet: $relative\n"; exit( 1 ); } require_once $f; }
function load_foundation() { foreach ( array( 'roles', 'audit', 'state-checkpoint', 'guard', 'module-registry' ) as $f ) { need( "includes/class-wpcmcp-$f.php" ); } WPCMCP_State_Checkpoint::register_post_type(); }
/** Load one module the way the plugin does and register its abilities. */
function load_module( $slug ) {
	load_foundation(); need( "modules/$slug/module.php" );
	$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
	check( "module $slug loads", true === $r, $r );
	WPCMCP_Module_Registry::register_abilities(); WPCMCP_Module_Registry::boot();
}
function call( $name, $input = array() ) { return wp_has_ability( WPT_PREFIX . $name ) ? wp_get_ability( WPT_PREFIX . $name )->execute( $input ) : new WP_Error( 'test_ability_missing', $name ); }
function audits() { $o = array(); foreach ( $GLOBALS['wps']['posts'] as $p ) { if ( 'wpcmcp_audit' === $p->post_type ) { $o[] = json_decode( $p->post_content, true ); } } return $o; }
function last_audit( $key ) { $a = audits(); $e = end( $a ); return $e && isset( $e[ $key ] ) ? $e[ $key ] : null; }
function manifest_check( $slug ) {
	$f = dirname( __DIR__ ) . "/manifest/$slug.txt"; $want = is_file( $f ) ? preg_split( '/\s+/', trim( file_get_contents( $f ) ), -1, PREG_SPLIT_NO_EMPTY ) : array();
	$have = array_map( static function ( $n ) { return substr( $n, strlen( WPT_PREFIX ) ); }, array_keys( WPCMCP_Module_Registry::definitions() ) ); sort( $want ); sort( $have );
	check( "tests/manifest/$slug.txt lists exactly this module's abilities", $want === $have, $have );
}
