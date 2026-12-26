<?php
/** Acceptance check for the explicit backup deletion opt-in. */
require_once dirname( __DIR__ ) . '/lib/harness.php';

if ( ! function_exists( 'remove_role' ) ) {
	function remove_role( $role ) { unset( $GLOBALS['wps_roles'][ $role ] ); }
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir() { return array( 'basedir' => $GLOBALS['z01_uploads'] ); }
}

final class Z01_Backup_Test_DB {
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

$backup_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wpcmcp-z01-backups-' . bin2hex( random_bytes( 6 ) );
$id   = str_repeat( 'c', 32 );
mkdir( $backup_root . DIRECTORY_SEPARATOR . $id, 0700, true );
mkdir( $backup_root . DIRECTORY_SEPARATOR . 'unrelated', 0700, true );
file_put_contents( $backup_root . DIRECTORY_SEPARATOR . $id . DIRECTORY_SEPARATOR . 'manifest.json', '{}' );
file_put_contents( $backup_root . DIRECTORY_SEPARATOR . 'unrelated' . DIRECTORY_SEPARATOR . 'keep.txt', 'keep' );
$GLOBALS['z01_uploads'] = sys_get_temp_dir();
$GLOBALS['wpdb']        = new Z01_Backup_Test_DB();
$GLOBALS['wps']['options'] = array(
	'wpcmcp_backup_folder' => 'wpcmcp-backups-' . str_repeat( 'd', 32 ),
	'wpcmcp_backup_index'  => array( $id ),
	'wpcmcp_backup_job_' . $id => array( 'status' => 'verified' ),
	'wpcmcp_files_job_' . $id  => array( 'status' => 'complete' ),
	'wpcmcp_oauth_clients'     => array(),
);
define( 'WP_UNINSTALL_PLUGIN', true );
define( 'WPCMCP_BACKUP_DIR', $backup_root );
define( 'WPCMCP_DELETE_BACKUPS_ON_UNINSTALL', true );
require WPT_PLUGIN . '/uninstall.php';

check( 'backup deletion opt-in removes saved backup directories', ! file_exists( $backup_root . DIRECTORY_SEPARATOR . $id ) );
check( 'backup deletion leaves unrelated files in external storage alone', 'keep' === file_get_contents( $backup_root . DIRECTORY_SEPARATOR . 'unrelated' . DIRECTORY_SEPARATOR . 'keep.txt' ) );
check( 'backup deletion opt-in clears backup metadata', empty( $GLOBALS['wps']['options'] ) );

$remove_tree = static function ( $path ) use ( &$remove_tree ) {
	if ( is_link( $path ) || is_file( $path ) ) { @unlink( $path ); return; }
	if ( is_dir( $path ) ) { foreach ( scandir( $path ) as $entry ) { if ( '.' !== $entry && '..' !== $entry ) { $remove_tree( $path . DIRECTORY_SEPARATOR . $entry ); } } @rmdir( $path ); }
};
$remove_tree( $backup_root );
finish();
