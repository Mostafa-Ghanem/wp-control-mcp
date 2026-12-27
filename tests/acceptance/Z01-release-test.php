<?php
/** Acceptance checks for the Z01 release documentation and default uninstall policy. */
require_once dirname( __DIR__ ) . '/lib/harness.php';

if ( ! function_exists( 'remove_role' ) ) {
	function remove_role( $role ) { unset( $GLOBALS['wps_roles'][ $role ] ); }
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir() { return array( 'basedir' => $GLOBALS['z01_uploads'] ); }
}
if ( ! function_exists( 'delete_transient' ) ) {
	function delete_transient( $transient ) {
		unset( $GLOBALS['wps']['options'][ '_transient_' . $transient ], $GLOBALS['wps']['options'][ '_transient_timeout_' . $transient ] );
		return true;
	}
}
if ( ! function_exists( 'delete_metadata' ) ) {
	function delete_metadata( $meta_type, $object_id, $meta_key, $meta_value = '', $delete_all = false ) {
		if ( $delete_all && 'post' === $meta_type ) {
			foreach ( array_keys( $GLOBALS['wps']['meta'] ) as $pid ) {
				unset( $GLOBALS['wps']['meta'][ $pid ][ $meta_key ] );
			}
		}
		return true;
	}
}

/* A user with capabilities that an administrator granted directly. */
final class Z01_User {
	public $caps;
	public function __construct( $caps ) { $this->caps = $caps; }
	public function remove_cap( $cap ) { unset( $this->caps[ $cap ] ); }
}
function get_users( $args = array() ) { return $GLOBALS['z01_users']; }
function wp_unschedule_hook( $hook ) { $GLOBALS['z01_unscheduled'][] = $hook; return 1; }
function wp_roles() { return (object) array( 'roles' => array_map( static function ( $r ) { return array( 'capabilities' => $r->capabilities ); }, $GLOBALS['wps_roles'] ) ); }
function is_multisite() { return ! empty( $GLOBALS['z01_sites'] ); }
function get_sites( $args = array() ) { return $GLOBALS['z01_sites']; }
function switch_to_blog( $id ) { $GLOBALS['z01_home'] = $GLOBALS['wps']['options']; $GLOBALS['wps']['options'] = $GLOBALS['z01_site_options'][ $id ]; $GLOBALS['z01_now'] = $id; }
function restore_current_blog() { $GLOBALS['z01_site_options'][ $GLOBALS['z01_now'] ] = $GLOBALS['wps']['options']; $GLOBALS['wps']['options'] = $GLOBALS['z01_home']; }

final class Z01_Test_DB {
	public $options = 'wp_options';
	public function get_blog_prefix() { return 'wp_'; }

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
$orphan_manifests = array();
foreach ( glob( dirname( __DIR__ ) . '/manifest/*.txt' ) as $manifest ) {
	$slug = basename( $manifest, '.txt' );
	if ( 'legacy' !== $slug && ! is_dir( WPT_PLUGIN . '/modules/' . $slug ) ) {
		$orphan_manifests[] = $slug;
	}
	foreach ( preg_split( '/\s+/', trim( file_get_contents( $manifest ) ), -1, PREG_SPLIT_NO_EMPTY ) as $name ) {
		$want[] = 'grenada-wp-control/' . $name;
	}
}
check( 'every manifest belongs to legacy or an existing module', array() === $orphan_manifests, $orphan_manifests );
sort( $want );
preg_match_all( '/`(grenada-wp-control\/[a-z0-9-]+)`/', (string) $readme, $matches );
$listed = $matches[1];
$unique = array_values( array_unique( $listed ) );
sort( $unique );
check( 'README ability names match every manifest', $want === $unique, array( 'missing' => array_values( array_diff( $want, $unique ) ), 'extra' => array_values( array_diff( $unique, $want ) ) ) );
check( 'README lists each manifest ability once', count( $want ) === count( $listed ), count( $listed ) );
check( 'README has no Not built yet placeholder', false === strpos( $readme, 'Not built yet' ) );
foreach ( glob( $root . '/docs/abilities/*.md' ) as $doc ) {
	check( 'README links to ' . basename( $doc ), false !== strpos( $readme, '(docs/abilities/' . basename( $doc ) . ')' ) );
	check( basename( $doc ) . ' has no Not built yet placeholder', false === strpos( (string) file_get_contents( $doc ), 'Not built yet' ) );
}
$docs = array( 'README.md' => $readme, 'readme.txt' => file_get_contents( WPT_PLUGIN . '/readme.txt' ), 'SECURITY.md' => file_get_contents( $root . '/docs/SECURITY.md' ) );
foreach ( $docs as $name => $text ) {
	check( $name . ' describes the OAuth sign-in', false !== strpos( $text, 'OAuth' ) );
	check( $name . ' says that managed plugins run PHP without the four locks', false !== strpos( $text, 'plugin-update-managed-file' ) && false !== strpos( $text, 'wpcmcp_manage_extensions' ) );
}
$constants = array( 'WPCMCP_ALLOW_CODE_EXECUTION', 'WPCMCP_CODE_LOG', 'WPCMCP_WPCLI_PATH', 'WPCMCP_BACKUP_DIR', 'WPCMCP_GOOGLE_KEY_FILE', 'WPCMCP_SEMRUSH_KEY', 'WPCMCP_SEMRUSH_DAILY_UNITS', 'WPCMCP_DELETE_BACKUPS_ON_UNINSTALL', 'WPCMCP_GUARDRAILS' );
check( 'README lists every wp-config.php constant', array() === array_filter( $constants, static function ( $c ) use ( $readme ) { return false === strpos( $readme, '| `' . $c . '`' ); } ) );
$main = file_get_contents( WPT_PLUGIN . '/wp-control-mcp.php' );
preg_match( '/^ \* Version: (\S+)$/m', str_replace( "\r", '', $main ), $header );
preg_match( "/define\('WPCMCP_VERSION','([^']+)'\)/", $main, $constant );
preg_match( '/^Stable tag: (\S+)$/m', str_replace( "\r", '', $docs['readme.txt'] ), $stable );
check( 'the version is the same everywhere', isset( $header[1], $constant[1], $stable[1] ) && $header[1] === $constant[1] && $header[1] === $stable[1] && false !== strpos( $readme, 'Release ' . $header[1] ), array( $header, $constant, $stable ) );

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
add_role( 'administrator', 'Administrator', array( 'manage_options' => true, 'wpcmcp_manage_backups' => true ) );
$GLOBALS['z01_users']       = array( new Z01_User( array( 'administrator' => true, 'wpcmcp_execute_code' => true, 'wpcmcp_manage_backups' => true ) ) );
$GLOBALS['z01_unscheduled'] = array();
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
check( 'uninstall takes back capabilities granted to a user, so a new install starts with the code locks closed', array( 'administrator' => true ) === $GLOBALS['z01_users'][0]->caps, $GLOBALS['z01_users'][0]->caps );
check( 'and those granted to another role', array( 'manage_options' => true ) === get_role( 'administrator' )->capabilities );
$hooks = array( 'wpcmcp_backup_continue', 'wpcmcp_backup_files_continue', 'wpcmcp_link_check_step', 'wpcmcp_oauth_server_cleanup', 'wpcmcp_media_upload_cleanup' );
check( 'uninstall removes the planned tasks', array() === array_diff( $hooks, $GLOBALS['z01_unscheduled'] ), $GLOBALS['z01_unscheduled'] );
check( 'uninstall removes private audit and checkpoint posts', ! isset( $GLOBALS['wps']['posts'][501], $GLOBALS['wps']['posts'][502] ) );
check( 'uninstall retains backup files by default', 'retained' === file_get_contents( $uploads . DIRECTORY_SEPARATOR . $folder . DIRECTORY_SEPARATOR . 'backup-marker' ) );
$GLOBALS['z01_sites']        = array( 1, 2 );
$GLOBALS['z01_site_options'] = array( 1 => array( 'wpcmcp_oauth_clients' => 1, 'blogname' => 'one' ), 2 => array( 'wpcmcp_oauth_clients' => 1, 'blogname' => 'two' ) );
require WPT_PLUGIN . '/uninstall.php';
check( 'every site of a network is cleaned', array( 1 => array( 'blogname' => 'one' ), 2 => array( 'blogname' => 'two' ) ) === $GLOBALS['z01_site_options'], $GLOBALS['z01_site_options'] );

$remove_tree = static function ( $path ) use ( &$remove_tree ) {
	if ( is_link( $path ) || is_file( $path ) ) { @unlink( $path ); return; }
	if ( is_dir( $path ) ) { foreach ( scandir( $path ) as $entry ) { if ( '.' !== $entry && '..' !== $entry ) { $remove_tree( $path . DIRECTORY_SEPARATOR . $entry ); } } @rmdir( $path ); }
};
$remove_tree( $uploads );
finish();
