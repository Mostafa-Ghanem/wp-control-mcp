<?php
/** Acceptance check for the explicit backup deletion opt-in. */
require_once dirname( __DIR__ ) . '/lib/harness.php';

if ( ! function_exists( 'remove_role' ) ) {
	function remove_role( $role ) { unset( $GLOBALS['wps_roles'][ $role ] ); }
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir() { return array( 'basedir' => $GLOBALS['z01_uploads'] ); }
}

function get_users( $args = array() ) { return array(); }
function wp_delete_file( $file ) { return @unlink( $file ); }
function wp_unschedule_hook( $hook ) { return 0; }
function wp_roles() { return (object) array( 'roles' => array() ); }

final class Z01_Backup_Test_DB {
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

$backup_root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wpcmcp-z01-backups-' . bin2hex( random_bytes( 6 ) );
$id      = str_repeat( 'c', 24 ); // backup-create makes 24 characters: bin2hex( random_bytes( 12 ) ).
$foreign = str_repeat( 'e', 24 );
mkdir( $backup_root . DIRECTORY_SEPARATOR . $id, 0700, true );
mkdir( $backup_root . DIRECTORY_SEPARATOR . 'unrelated', 0700, true );
file_put_contents( $backup_root . DIRECTORY_SEPARATOR . $id . DIRECTORY_SEPARATOR . 'manifest.json', '{}' );
file_put_contents( $backup_root . DIRECTORY_SEPARATOR . 'unrelated' . DIRECTORY_SEPARATOR . 'keep.txt', 'keep' );
mkdir( $backup_root . '/' . $foreign, 0700, true );
file_put_contents( $backup_root . '/' . $foreign . '/manifest.json', '{}' );
$GLOBALS['z01_uploads'] = $backup_root . '-uploads';
$old_folder = $GLOBALS['z01_uploads'] . '/wpcmcp-backups-' . str_repeat( 'd', 32 );
mkdir( $old_folder . '/' . $id, 0700, true );
file_put_contents( $old_folder . '/' . $id . '/t-1.sql.gz', 'dump' );
foreach ( array( 'backup.lock', 'restore-recovery.php', '.restore-' . $id . '.json.lock', '.restore-' . $foreign . '.json.lock' ) as $name ) { file_put_contents( $backup_root . '/' . $name, '' ); }
$journal = $backup_root . '/.restore-' . $id . '.json';
file_put_contents( $journal, json_encode( array( 'phase' => 'swap_started', 'backup_id' => $id, 'swap_map' => array( 'wp_posts' => array() ) ) ) );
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
check( 'an unfinished restore keeps its backups and its recovery script', is_dir( $backup_root . '/' . $id ) && is_file( $journal ) && is_file( $backup_root . '/restore-recovery.php' ) && isset( $GLOBALS['wps']['options'][ 'wpcmcp_backup_job_' . $id ] ) );
file_put_contents( $journal, json_encode( array( 'phase' => 'protecting', 'backup_id' => $id ) ) );
require WPT_PLUGIN . '/uninstall.php';

check( 'a backup of another site in the same external folder is kept', is_file( $backup_root . '/' . $foreign . '/manifest.json' ) && is_file( $backup_root . '/.restore-' . $foreign . '.json.lock' ) );
check( 'backups made in uploads before WPCMCP_BACKUP_DIR was set are removed too', ! file_exists( $old_folder ) );
check( 'the journal and its lock are removed', ! file_exists( $journal ) && ! file_exists( $journal . '.lock' ) );
check( 'backup deletion opt-in removes saved backup directories', ! file_exists( $backup_root . DIRECTORY_SEPARATOR . $id ) );
check( 'backup deletion leaves unrelated files in external storage alone', 'keep' === file_get_contents( $backup_root . DIRECTORY_SEPARATOR . 'unrelated' . DIRECTORY_SEPARATOR . 'keep.txt' ) );
check( 'backup deletion opt-in clears backup metadata', empty( $GLOBALS['wps']['options'] ) );

$remove_tree = static function ( $path ) use ( &$remove_tree ) {
	if ( is_link( $path ) || is_file( $path ) ) { @unlink( $path ); return; }
	if ( is_dir( $path ) ) { foreach ( scandir( $path ) as $entry ) { if ( '.' !== $entry && '..' !== $entry ) { $remove_tree( $path . DIRECTORY_SEPARATOR . $entry ); } } @rmdir( $path ); }
};
$remove_tree( $backup_root );
$remove_tree( $GLOBALS['z01_uploads'] );
finish();
