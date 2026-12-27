<?php
/** F01: the whole plugin still loads, and the registered abilities equal tests/manifest/*.txt. Replaces the hard-coded count in verify.sh. */
require __DIR__ . '/../lib/harness.php';
need( 'includes/class-wpcmcp-module-registry.php' );
require WPT_PLUGIN . '/wp-control-mcp.php';
add_role( 'administrator', 'Administrator', array( 'manage_options' => true ) );
do_action( 'init' ); do_action( 'wp_abilities_api_categories_init' ); do_action( 'wp_abilities_api_init' );
$read = static function ( $f ) { return preg_split( '/\s+/', trim( file_get_contents( $f ) ), -1, PREG_SPLIT_NO_EMPTY ); }; $dir = dirname( __DIR__ ) . '/manifest';
$legacy = $read( "$dir/legacy.txt" ); $want = $legacy;
foreach ( glob( WPT_PLUGIN . '/modules/*/module.php' ) as $f ) { $slug = basename( dirname( $f ) ); check( "tests/manifest/$slug.txt exists", is_file( "$dir/$slug.txt" ) ); if ( is_file( "$dir/$slug.txt" ) ) { $want = array_merge( $want, $read( "$dir/$slug.txt" ) ); } }
$short = static function ( $names ) { $n = array_map( static function ( $x ) { return substr( $x, strlen( WPT_PREFIX ) ); }, $names ); sort( $n ); return $n; };
sort( $want ); sort( $legacy );
check( 'registered abilities match the manifests', $want === $short( array_keys( wp_get_abilities() ) ), array_values( array_merge( array_diff( $want, $short( array_keys( wp_get_abilities() ) ) ), array_diff( $short( array_keys( wp_get_abilities() ) ), $want ) ) ) );
check( 'the existing endpoint still lists only the 43 legacy tools', $legacy === $short( WPCMCP_Abilities::tool_names() ) );
check( 'no module failed to load', array() === WPCMCP_Module_Registry::errors(), array_keys( WPCMCP_Module_Registry::errors() ) );
check( 'nothing was registered twice or badly', array() === $GLOBALS['wps']['wrong'], $GLOBALS['wps']['wrong'] );
foreach ( array_keys( $GLOBALS['wps']['post_types'] ) as $t ) { check( "post type $t is at most 20 characters", strlen( $t ) <= 20 ); }
check( 'state checkpoint post type is registered', post_type_exists( 'wpcmcp_state_cp' ) );
$role = get_role( WPCMCP_Roles::ROLE );
foreach ( WPCMCP_Module_Registry::service_caps() as $cap ) { check( "the service role has $cap", $role->has_cap( $cap ) ); }
foreach ( array( 'manage_options', 'edit_theme_options', 'unfiltered_html', 'wpcmcp_execute_code', 'wpcmcp_manage_backups' ) as $cap ) { check( "the service role does not have $cap", ! $role->has_cap( $cap ) ); }
/* Opt-in by design: B01 says an administrator grants wpcmcp_manage_backups. A role grant would open it to every administrator connection. */
check( 'loading the plugin adds no capability to the administrator role', array( 'manage_options' => true ) === get_role( 'administrator' )->capabilities, get_role( 'administrator' )->capabilities );
finish();
