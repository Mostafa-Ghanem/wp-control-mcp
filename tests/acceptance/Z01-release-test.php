<?php
/** Acceptance checks for the Z01 release documentation and default uninstall policy. */
require_once dirname( __DIR__ ) . '/lib/harness.php';

if ( ! function_exists( 'remove_role' ) ) {
	function remove_role( $role ) { unset( $GLOBALS['wps_roles'][ $role ] ); }
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir() { return array( 'basedir' => $GLOBALS['z01_uploads'] ); }
}

final class Z01_Test_DB {
	public $options = 'wp_options';

	public function esc_like( $value ) { return addcslashes( $value, '_%\\' ); }
	public function prepare( $query, $value ) { return array( $query, $value ); }
	public function get_col( $prepared ) {
		$prefix = str_replace( '\\', '', rtrim( $prepared[1], '%' ) );
		return array_values( array_filter( array_keys( $GLOBALS['wps']['options'] ), static function ( $name ) use ( $prefix ) {
			return 0 === strpos( $name, $prefix );
		} ) );
	}
}

$root   = dirname( __DIR__, 2 );
$readme = file_get_contents( $root . '/README.md' );
$want   = array();
foreach ( glob( dirname( __DIR__ ) . '/manifest/*.txt' ) as $manifest ) {
	foreach ( preg_split( '/\s+/', trim( file_get_contents( $manifest ) ), -1, PREG_SPLIT_NO_EMPTY ) as $name ) {
		$want[] = 'grenada-wp-control/' . $name;
	}
}
sort( $want );
preg_match_all( '/`(grenada-wp-control\/[a-z0-9-]+)`/', (string) $readme, $matches );
$listed = $matches[1];
$unique = array_values( array_unique( $listed ) );
sort( $unique );
check( 'README ability names match every manifest', $want === $unique, array( 'missing' => array_values( array_diff( $want, $unique ) ), 'extra' => array_values( array_diff( $unique, $want ) ) ) );
check( 'README lists each manifest ability once', count( $want ) === count( $listed ), count( $listed ) );

$uploads = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wpcmcp-z01-' . bin2hex( random_bytes( 6 ) );
$folder  = 'wpcmcp-backups-' . str_repeat( 'a', 32 );
mkdir( $uploads . DIRECTORY_SEPARATOR . $folder, 0700, true );
file_put_contents( $uploads . DIRECTORY_SEPARATOR . $folder . DIRECTORY_SEPARATOR . 'backup-marker', 'retained' );
$GLOBALS['z01_uploads'] = $uploads;
$GLOBALS['wps']['options'] = array(
	'wpcmcp_code_gate_window'          => 'private',
	'wpcmcp_oauth_token_test'           => 'private',
	'_transient_wpcmcp_gtok_test'       => 'private',
	'_transient_timeout_wpcmcp_gtok_test' => time() + 60,
	'wpcmcp_external_profiles'          => array( 'core' ),
	'wpcmcp_backup_folder'              => $folder,
	'wpcmcp_backup_index'               => array( str_repeat( 'b', 32 ) ),
	'wpcmcp_backup_job_' . str_repeat( 'b', 32 ) => array( 'status' => 'verified' ),
	'wpcmcp_files_job_' . str_repeat( 'b', 32 )  => array( 'status' => 'complete' ),
	'other_plugin_option'               => 'preserve',
);
$GLOBALS['wpdb'] = new Z01_Test_DB();
add_role( 'grenada_mcp_service', 'Grenada MCP Service', array( 'edit_pages' => true ) );
wps_post( 501, array( 'post_type' => 'wpcmcp_audit', 'post_status' => 'private' ) );
wps_post( 502, array( 'post_type' => 'wpcmcp_state_cp', 'post_status' => 'private' ) );
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) { define( 'WP_UNINSTALL_PLUGIN', true ); }
require WPT_PLUGIN . '/uninstall.php';

$remaining = array_keys( $GLOBALS['wps']['options'] );
sort( $remaining );
$expected = array( 'other_plugin_option', 'wpcmcp_backup_folder', 'wpcmcp_backup_index', 'wpcmcp_backup_job_' . str_repeat( 'b', 32 ), 'wpcmcp_files_job_' . str_repeat( 'b', 32 ) );
sort( $expected );
check( 'uninstall clears plugin options and preserves backup metadata by default', $expected === $remaining, $remaining );
check( 'uninstall removes the service role', null === get_role( 'grenada_mcp_service' ) );
check( 'uninstall removes private audit and checkpoint posts', ! isset( $GLOBALS['wps']['posts'][501], $GLOBALS['wps']['posts'][502] ) );
check( 'uninstall retains backup files by default', 'retained' === file_get_contents( $uploads . DIRECTORY_SEPARATOR . $folder . DIRECTORY_SEPARATOR . 'backup-marker' ) );

$remove_tree = static function ( $path ) use ( &$remove_tree ) {
	if ( is_link( $path ) || is_file( $path ) ) { @unlink( $path ); return; }
	if ( is_dir( $path ) ) { foreach ( scandir( $path ) as $entry ) { if ( '.' !== $entry && '..' !== $entry ) { $remove_tree( $path . DIRECTORY_SEPARATOR . $entry ); } } @rmdir( $path ); }
};
$remove_tree( $uploads );
finish();
