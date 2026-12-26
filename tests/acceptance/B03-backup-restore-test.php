<?php
/** B03 restore acceptance tests with the in-memory WordPress stubs and a fake wpdb. */
define( 'B03_BASE', str_replace( '\\', '/', sys_get_temp_dir() ) . '/wpcmcp-b03-' . bin2hex( random_bytes( 5 ) ) );
define( 'ABSPATH', B03_BASE . '/site/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );
define( 'WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins' );
define( 'WPMU_PLUGIN_DIR', WP_CONTENT_DIR . '/mu-plugins' );
define( 'B03_UPLOADS', WP_CONTENT_DIR . '/uploads' );
define( 'B03_FOLDER', 'wpcmcp-backups-' . str_repeat( 'c', 32 ) );
define( 'B03_ID', str_repeat( 'a', 24 ) );
require_once dirname( __DIR__ ) . '/lib/harness.php';

function wp_upload_dir( $time = null, $create = true ) { return array( 'path' => B03_UPLOADS, 'url' => 'https://example.test/wp-content/uploads', 'subdir' => '', 'basedir' => B03_UPLOADS, 'baseurl' => 'https://example.test/wp-content/uploads', 'error' => false ); }
function site_url( $path = '' ) { return 'https://example.test' . $path; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function get_theme_root() { return WP_CONTENT_DIR . '/themes'; }
function WP_Filesystem() { return true; }
function wp_cache_flush() { return true; }
function unzip_file( $archive, $to ) {
	$data = file_get_contents( $archive ); $pos = 0;
	while ( $pos + 30 <= strlen( $data ) && "PK\x03\x04" === substr( $data, $pos, 4 ) ) {
		$h = unpack( 'vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/vxlen', substr( $data, $pos + 4, 26 ) );
		$name = substr( $data, $pos + 30, $h['nlen'] ); $raw = substr( $data, $pos + 30 + $h['nlen'] + $h['xlen'], $h['csize'] );
		if ( 0 !== (int) $h['method'] ) { return new WP_Error( 'test_unzip_method', 'Unsupported test compression.' ); }
		$path = rtrim( $to, '/\\' ) . DIRECTORY_SEPARATOR . str_replace( '/', DIRECTORY_SEPARATOR, $name );
		if ( ! is_dir( dirname( $path ) ) && ! mkdir( dirname( $path ), 0700, true ) ) { return new WP_Error( 'test_unzip_dir', 'Could not create directory.' ); }
		file_put_contents( $path, $raw ); $pos += 30 + $h['nlen'] + $h['xlen'] + $h['csize'];
	}
	return true;
}

final class B03_Fake_WPDB {
	public $prefix = 'wp_'; public $last_error = ''; public $insert_id = 0; public $tables; public $rows; public $post_rows; public $post_meta;
	public $fail_insert_at = 0; public $insert_count = 0; public $health_fail = false; public $kill_after_rename = false; public $backup_url = 'https://example.test';
	public function __construct() {
		$this->tables = array_fill_keys( array( 'wp_options', 'wp_posts', 'wp_postmeta' ), true );
		$this->rows = array( 'wp_options' => 1, 'wp_posts' => 2, 'wp_postmeta' => 1 );
		$this->post_rows = array( 'wp_posts' => array(
			array( 'ID' => 70, 'post_type' => 'wpcmcp_audit', 'post_content' => 'audit-current', 'post_date_gmt' => '2026-12-01 00:00:00', 'post_title' => 'audit', 'post_status' => 'private' ),
			array( 'ID' => 71, 'post_type' => 'wpcmcp_state_cp', 'post_content' => 'checkpoint-current', 'post_date_gmt' => '2026-12-02 00:00:00', 'post_title' => 'checkpoint', 'post_status' => 'private' ),
		) );
		$this->post_meta = array( 'wp_postmeta' => array( array( 'post_id' => 71, 'meta_key' => '_wpcmcp_state', 'meta_value' => '{"state":"present"}' ) ) );
	}
	public function esc_like( $s ) { return addcslashes( $s, '_%\\' ); }
	public function prepare( $q, ...$args ) { foreach ( $args as $v ) { $r = is_int( $v ) ? (string) $v : "'" . addslashes( (string) $v ) . "'"; $q = preg_replace( '/%[sd]/', $r, $q, 1 ); } return $q; }
	public function query( $sql ) {
		$this->last_error = '';
		if ( preg_match( '/^CREATE\\s+(?:.*?\\s+)?(?:TABLE|VIEW)\\s+`([A-Za-z0-9_]+)`/i', $sql, $m ) ) { $this->tables[ $m[1] ] = true; $this->rows[ $m[1] ] = 0; return 0; }
		if ( preg_match( '/^INSERT INTO `([A-Za-z0-9_]+)`/i', $sql, $m ) ) { ++$this->insert_count; if ( $this->fail_insert_at === $this->insert_count ) { $this->last_error = 'forced insert failure'; return false; } $n = $m[1]; if ( ! isset( $this->tables[ $n ] ) ) { return false; } ++$this->rows[ $n ]; return 1; }
		if ( preg_match( '/^RENAME TABLE (.+)$/i', $sql, $m ) ) {
			preg_match_all( '/`([A-Za-z0-9_]+)` TO `([A-Za-z0-9_]+)`/', $m[1], $all, PREG_SET_ORDER );
			$sources = array_column( $all, 1 );
			foreach ( $all as $p ) { if ( ! isset( $this->tables[ $p[1] ] ) || ( isset( $this->tables[ $p[2] ] ) && ! in_array( $p[2], $sources, true ) ) ) { return false; } }
			$move = array(); foreach ( $all as $p ) { $move[ $p[2] ] = array( $this->rows[ $p[1] ], $this->post_rows[ $p[1] ] ?? array(), $this->post_meta[ $p[1] ] ?? array() ); }
			foreach ( $all as $p ) { unset( $this->tables[ $p[1] ], $this->rows[ $p[1] ], $this->post_rows[ $p[1] ], $this->post_meta[ $p[1] ] ); }
			foreach ( $move as $n => $v ) { $this->tables[ $n ] = true; $this->rows[ $n ] = $v[0]; $this->post_rows[ $n ] = $v[1]; $this->post_meta[ $n ] = $v[2]; }
			if ( $this->kill_after_rename ) { $this->kill_after_rename = false; throw new RuntimeException( 'simulated process kill after rename' ); } return 0;
		}
		if ( preg_match( '/^DROP (?:TABLE|VIEW) IF EXISTS (.+)$/i', $sql, $m ) ) { preg_match_all( '/`([A-Za-z0-9_]+)`/', $m[1], $names ); foreach ( $names[1] as $n ) { unset( $this->tables[ $n ], $this->rows[ $n ], $this->post_rows[ $n ], $this->post_meta[ $n ] ); } return 0; }
		return 0;
	}
	public function get_results( $sql, $mode = null ) {
		if ( 0 === strpos( $sql, 'SHOW TABLE STATUS' ) ) { $out = array(); foreach ( $this->tables as $n => $v ) { if ( 0 === strpos( $n, 'wp_' ) ) { $out[] = array( 'Name' => $n, 'Engine' => 'InnoDB', 'Comment' => '' ); } } return $out; }
		if ( preg_match( '/SELECT \\* FROM `([^`]+)` WHERE post_type IN/', $sql, $m ) ) { return $this->post_rows[ $m[1] ] ?? array(); }
		if ( preg_match( '/SELECT meta_key, meta_value FROM `([^`]+)` WHERE post_id=(\\d+)/', $sql, $m ) ) { return array_values( array_filter( $this->post_meta[ $m[1] ] ?? array(), static function ( $r ) use ( $m ) { return (int) $r['post_id'] === (int) $m[2]; } ) ); }
		return array();
	}
	public function get_var( $sql ) {
		if ( 'SELECT 1' === $sql ) { return $this->health_fail ? false : 1; }
		if ( preg_match( '/SELECT COUNT\\(\\*\\) FROM `([^`]+)`/', $sql, $m ) ) { return $this->rows[ $m[1] ] ?? null; }
		if ( preg_match( '/SHOW TABLES LIKE \'([^\']+)\'/i', $sql, $m ) ) { $name = str_replace( '\\_', '_', $m[1] ); return isset( $this->tables[ $name ] ) ? $name : null; }
		if ( preg_match( '/SELECT option_value FROM `([^`]+)` WHERE option_name=\'(home|siteurl)\'/i', $sql, $m ) ) { return isset( $this->tables[ $m[1] ] ) ? $this->backup_url : null; }
		if ( preg_match( '/SELECT ID FROM `([^`]+)` WHERE post_type=/i', $sql ) ) { return false; }
		return null;
	}
	public function insert( $table, $data ) { if ( ! isset( $this->tables[ $table ] ) ) { return false; } ++$this->insert_id; ++$this->rows[ $table ]; if ( isset( $data['post_type'] ) ) { $data['ID'] = $this->insert_id; $this->post_rows[ $table ][] = $data; } if ( isset( $data['meta_key'] ) ) { $this->post_meta[ $table ][] = $data; } return 1; }
}

function b03_work_root() { return sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wpcmcp-restore-' . substr( hash( 'sha256', ABSPATH ), 0, 20 ); }
function b03_remove( $p ) { if ( ! is_string( $p ) || '' === $p ) { return; } if ( is_dir( $p ) && ! is_link( $p ) ) { foreach ( scandir( $p ) as $x ) { if ( '.' !== $x && '..' !== $x ) { b03_remove( $p . DIRECTORY_SEPARATOR . $x ); } } @rmdir( $p ); } else { @unlink( $p ); } }
function b03_write( $p, $v ) { if ( ! is_dir( dirname( $p ) ) ) { mkdir( dirname( $p ), 0700, true ); } file_put_contents( $p, $v ); }
function b03_zip_write( $p, $entries ) { $l = ''; $c = ''; foreach ( $entries as $n => $v ) { $crc = crc32( $v ); $len = strlen( $v ); $nl = strlen( $n ); $off = strlen( $l ); $l .= pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0x21, $crc, $len, $len, $nl, 0 ) . $n . $v; $c .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0x21, $crc, $len, $len, $nl, 0, 0, 0, 0, 0, $off ) . $n; } $num = count( $entries ); file_put_contents( $p, $l . $c . pack( 'VvvvvVVv', 0x06054b50, 0, 0, $num, $num, strlen( $c ), strlen( $l ), 0 ) ); }

function b03_reset( $unsafe = false ) {
	b03_remove( B03_BASE ); b03_remove( b03_work_root() ); wps_reset(); $GLOBALS['wpdb'] = new B03_Fake_WPDB();
	foreach ( array( WP_PLUGIN_DIR, WP_CONTENT_DIR . '/themes', WPMU_PLUGIN_DIR, B03_UPLOADS, B03_UPLOADS . '/' . B03_FOLDER ) as $p ) { if ( ! is_dir( $p ) ) { mkdir( $p, 0700, true ); } }
	b03_write( WP_PLUGIN_DIR . '/demo/old.php', 'old plugin file' ); b03_write( WP_CONTENT_DIR . '/themes/demo/style.css', 'old theme file' ); b03_write( WPMU_PLUGIN_DIR . '/old.php', 'old mu plugin file' ); b03_write( B03_UPLOADS . '/current.png', 'old upload' ); b03_write( ABSPATH . 'wp-config.php', '<?php $old_config = true;' ); $dir = B03_UPLOADS . '/' . B03_FOLDER . '/' . B03_ID; mkdir( $dir, 0700, true ); $tables = array();
	foreach ( array( 'wp_options', 'wp_posts', 'wp_postmeta', 'wp_comments' ) as $name ) { $file = 't-' . substr( hash( 'sha256', $name ), 0, 16 ) . '.sql.gz'; $dump = "-- WPCMCP_TABLE:$name\nSET NAMES utf8mb4;\nSET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\nSET SESSION foreign_key_checks = 0;\nCREATE TABLE `$name` (id int);\nINSERT INTO `$name` (id) VALUES (1);\n-- WPCMCP_ROWS:1\n"; $gz = gzencode( $dump ); b03_write( $dir . '/' . $file, $gz ); $tables[ $name ] = array( 'type' => 'table', 'file' => $file, 'sha256' => hash( 'sha256', $gz ), 'bytes' => strlen( $gz ), 'rows' => 1, 'create_sql' => "CREATE TABLE `$name` (id int)" ); }
	$members = array( 'plugins' => $unsafe ? 'plugins/../../x.php' : 'plugins/demo/new.php', 'themes' => 'themes/demo/style.css', 'mu-plugins' => 'mu-plugins/new.php', 'uploads' => 'uploads/2026/new.png', 'config' => 'config/wp-config.php' ); $bodies = array( 'plugins' => 'new plugin file', 'themes' => 'new theme file', 'mu-plugins' => 'new mu plugin file', 'uploads' => 'new upload', 'config' => '<?php $new_config = true;' ); $archives = array(); $records = array();
	foreach ( array_keys( $members ) as $i => $part ) { $archive = $part . '-0001.zip'; b03_zip_write( $dir . '/' . $archive, array( $members[ $part ] => $bodies[ $part ] ) ); $unit = array( 'unit' => $i + 1, 'part' => $part, 'archive' => $archive, 'archive_sha256' => hash_file( 'sha256', $dir . '/' . $archive ), 'archive_bytes' => filesize( $dir . '/' . $archive ), 'entries' => array( array( 'name' => $members[ $part ], 'bytes' => strlen( $bodies[ $part ] ), 'mtime' => time() ) ), 'skipped' => array(), 'changed' => array() ); $unit_raw = json_encode( $unit, JSON_UNESCAPED_SLASHES ); $record_file = sprintf( 'unit-%04d.json', $i + 1 ); b03_write( $dir . '/' . $record_file, $unit_raw ); $archives[] = array( 'file' => $archive, 'part' => $part, 'sha256' => hash_file( 'sha256', $dir . '/' . $archive ), 'bytes' => filesize( $dir . '/' . $archive ), 'entries' => 1 ); $records[] = array( 'file' => $record_file, 'sha256' => hash( 'sha256', $unit_raw ) ); }
	$manifest = array( 'version' => '1.0', 'id' => B03_ID, 'table_prefix' => 'wp_', 'tables' => $tables, 'files' => array( 'version' => '1.0', 'parts' => array_keys( $members ), 'complete' => true, 'archives' => $archives, 'records' => $records ) );
	$raw = json_encode( $manifest, JSON_UNESCAPED_SLASHES ); b03_write( $dir . '/manifest.json', $raw ); $GLOBALS['wps']['options']['wpcmcp_backup_folder'] = B03_FOLDER;
	$GLOBALS['wps']['options']['wpcmcp_backup_job_' . B03_ID] = array( 'id' => B03_ID, 'status' => 'verified', 'manifest_sha256' => hash( 'sha256', $raw ) );
	$GLOBALS['wps']['options']['wpcmcp_files_job_' . B03_ID] = array( 'id' => B03_ID, 'status' => 'verified', 'manifest_sha256' => hash( 'sha256', $raw ), 'complete' => true ); return array( $dir, $manifest );
}
function b03_ready_state( $dir, $parts = array( 'plugins', 'uploads' ) ) { $work = b03_work_root(); if ( ! is_dir( $work ) ) { mkdir( $work, 0700, true ); } $v = array( 'version' => 1, 'backup_id' => B03_ID, 'parts' => $parts, 'phase' => 'ready', 'protection_backup_id' => str_repeat( 'b', 24 ), 'manifest_sha256' => hash_file( 'sha256', $dir . '/manifest.json' ), 'created_at' => gmdate( 'c' ) ); file_put_contents( $work . '/.restore-' . B03_ID . '.json', json_encode( $v, JSON_UNESCAPED_SLASHES ) ); }
function b03_rehash_manifest( $dir, $manifest ) { $raw = json_encode( $manifest, JSON_UNESCAPED_SLASHES ); file_put_contents( $dir . '/manifest.json', $raw ); $hash = hash( 'sha256', $raw ); $GLOBALS['wps']['options']['wpcmcp_backup_job_' . B03_ID]['manifest_sha256'] = $hash; $GLOBALS['wps']['options']['wpcmcp_files_job_' . B03_ID]['manifest_sha256'] = $hash; }
function b03_call( $parts = array( 'plugins', 'uploads' ) ) { $input = array( 'backup_id' => B03_ID, 'confirm' => true, 'confirm_text' => 'example.test' ); if ( null !== $parts ) { $input['parts'] = $parts; } return call( 'backup-restore', $input ); }

register_shutdown_function( static function () { b03_remove( B03_BASE ); b03_remove( b03_work_root() ); } );
load_foundation(); need( 'modules/backup/class-wpcmcp-backup.php' ); need( 'modules/backup-files/class-wpcmcp-backup-files.php' ); need( 'modules/backup-restore/module.php' );
$loaded = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/backup-restore' ); check( 'backup-restore module loads', true === $loaded, $loaded ); WPCMCP_Module_Registry::register_abilities();
check( 'restore manifest lists exactly backup-restore', 'backup-restore' === trim( file_get_contents( dirname( __DIR__ ) . '/manifest/backup-restore.txt' ) ) && array( WPT_PREFIX . 'backup-restore' ) === array_keys( WPCMCP_Module_Registry::definitions() ) );

b03_reset();
$wrong = call( 'backup-restore', array( 'backup_id' => B03_ID, 'parts' => array( 'plugins' ), 'confirm' => true, 'confirm_text' => 'other.test' ) );
check( 'wrong host confirmation is refused', 'wpcmcp_restore_host_mismatch' === code( $wrong ) && ! is_file( ABSPATH . '.maintenance' ) );
$no_confirm = call( 'backup-restore', array( 'backup_id' => B03_ID, 'parts' => array( 'plugins' ), 'confirm' => false, 'confirm_text' => 'example.test' ) );
check( 'confirmation must be the boolean true', 'wpcmcp_confirmation_required' === code( $no_confirm ) && ! is_file( ABSPATH . '.maintenance' ), $no_confirm );
$GLOBALS['wps']['denied'][] = 'manage_options'; $denied = b03_call();
check( 'restore requires both backup and administrator capabilities', 'wpcmcp_forbidden' === code( $denied ) && ! is_file( ABSPATH . '.maintenance' ) );

list( $dir ) = b03_reset(); b03_ready_state( $dir ); file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = 1;' );
$maintenance = b03_call(); check( 'restore refuses an existing maintenance file', 'wpcmcp_restore_maintenance_active' === code( $maintenance ) && array( 'wp_options' => 1, 'wp_posts' => 2, 'wp_postmeta' => 1 ) === $GLOBALS['wpdb']->rows );

list( $dir, $manifest ) = b03_reset(); file_put_contents( $dir . '/' . $manifest['tables']['wp_comments']['file'], 'damaged' );
$damaged = b03_call(); check( 'damaged backup is refused before maintenance', 'wpcmcp_restore_backup_invalid' === code( $damaged ) && ! is_file( ABSPATH . '.maintenance' ) );

list( $dir, $manifest ) = b03_reset(); $manifest['table_prefix'] = 'other_'; b03_rehash_manifest( $dir, $manifest );
$prefix = b03_call(); check( 'different table prefix is refused before maintenance', 'wpcmcp_restore_prefix_mismatch' === code( $prefix ) && ! is_file( ABSPATH . '.maintenance' ) );

list( $dir ) = b03_reset(); b03_ready_state( $dir ); $GLOBALS['wpdb']->backup_url = 'https://other.test';
$site = b03_call(); check( 'different home and site URL is refused before maintenance', 'wpcmcp_restore_site_mismatch' === code( $site ) && ! is_file( ABSPATH . '.maintenance' ) );

list( $dir ) = b03_reset(); b03_ready_state( $dir ); $GLOBALS['wpdb']->fail_insert_at = 4; $failed = b03_call();
check( 'import fails at table four', 'wpcmcp_restore_import_failed' === code( $failed ), $failed );
check( 'failed import leaves live tables unchanged and removes temp tables', array( 'wp_options' => 1, 'wp_posts' => 2, 'wp_postmeta' => 1 ) === $GLOBALS['wpdb']->rows && ! array_filter( array_keys( $GLOBALS['wpdb']->tables ), static function ( $n ) { return 0 === strpos( $n, 'wpcmcp_n_' ); } ) && ! is_file( ABSPATH . '.maintenance' ) );

list( $dir ) = b03_reset( true ); b03_ready_state( $dir ); $unsafe = b03_call();
check( 'zip entry ../../x.php is refused before maintenance', 'wpcmcp_restore_archive_unsafe' === code( $unsafe ) && ! is_file( ABSPATH . '.maintenance' ) && ! file_exists( B03_BASE . '/x.php' ), $unsafe );

list( $dir ) = b03_reset(); b03_ready_state( $dir ); $GLOBALS['wpdb']->health_fail = true; $health = b03_call();
check( 'health check failure is reported after swap', 'wpcmcp_restore_health_failed' === code( $health ), $health );
check( 'health failure swaps old tables and folders back', array( 'wp_options' => 1, 'wp_posts' => 2, 'wp_postmeta' => 1 ) === $GLOBALS['wpdb']->rows && is_file( WP_PLUGIN_DIR . '/demo/old.php' ) && ! is_file( WP_PLUGIN_DIR . '/demo/new.php' ) && is_file( B03_UPLOADS . '/current.png' ) && ! is_file( B03_UPLOADS . '/2026/new.png' ) && is_dir( B03_UPLOADS . '/' . B03_FOLDER ) && ! is_file( ABSPATH . '.maintenance' ), array( $GLOBALS['wpdb']->rows, is_file( WP_PLUGIN_DIR . '/demo/old.php' ), is_file( WP_PLUGIN_DIR . '/demo/new.php' ), is_file( B03_UPLOADS . '/current.png' ), is_file( B03_UPLOADS . '/2026/new.png' ), is_file( B03_UPLOADS . '/' . B03_FOLDER ), is_file( ABSPATH . '.maintenance' ) ) );

list( $dir ) = b03_reset(); b03_ready_state( $dir ); $ok = b03_call();
check( 'restore passes counts and returns data loss notice', is_array( $ok ) && 'restored' === $ok['status'] && 3 === $ok['tables_before'] && 4 === $ok['tables_after'] && false !== strpos( $ok['data_loss_notice'], 'orders, form entries and comments' ), $ok );
check( 'restored uploads replace old files and retain protected backup storage', is_file( B03_UPLOADS . '/2026/new.png' ) && ! is_file( B03_UPLOADS . '/current.png' ) && is_dir( B03_UPLOADS . '/' . B03_FOLDER . '/' . B03_ID ) );
$types = array_column( $GLOBALS['wpdb']->post_rows['wp_posts'] ?? array(), 'post_type' );
check( 'audit log and checkpoints survive restore', in_array( 'wpcmcp_audit', $types, true ) && in_array( 'wpcmcp_state_cp', $types, true ) && count( $GLOBALS['wpdb']->post_meta['wp_postmeta'] ?? array() ) >= 1 );

list( $dir ) = b03_reset(); b03_ready_state( $dir, array( 'plugins', 'themes', 'mu-plugins', 'uploads', 'config' ) ); $all_parts = b03_call( null );
check( 'omitted parts restores every file part including wp-config', is_array( $all_parts ) && 'restored' === $all_parts['status'] && is_file( WP_PLUGIN_DIR . '/demo/new.php' ) && is_file( WP_CONTENT_DIR . '/themes/demo/style.css' ) && 'new theme file' === file_get_contents( WP_CONTENT_DIR . '/themes/demo/style.css' ) && is_file( WPMU_PLUGIN_DIR . '/new.php' ) && 'new mu plugin file' === file_get_contents( WPMU_PLUGIN_DIR . '/new.php' ) && 'new upload' === file_get_contents( B03_UPLOADS . '/2026/new.png' ) && '<?php $new_config = true;' === file_get_contents( ABSPATH . 'wp-config.php' ) && is_dir( B03_UPLOADS . '/' . B03_FOLDER . '/' . B03_ID ), $all_parts );

list( $dir ) = b03_reset(); b03_ready_state( $dir ); $GLOBALS['wpdb']->kill_after_rename = true; $thrown = false;
try { b03_call(); } catch ( Throwable $e ) { $thrown = true; }
check( 'kill during swap leaves maintenance enabled', $thrown && is_file( ABSPATH . '.maintenance' ) );
$recover = WPCMCP_Backup_Restore::recover();
check( 'documented recovery command reverses the interrupted swap', is_array( $recover ) && in_array( B03_ID, $recover, true ) && array( 'wp_options' => 1, 'wp_posts' => 2, 'wp_postmeta' => 1 ) === $GLOBALS['wpdb']->rows && ! isset( $GLOBALS['wpdb']->tables['wp_comments'] ) && ! is_file( ABSPATH . '.maintenance' ) && is_file( WP_PLUGIN_DIR . '/demo/old.php' ), array( $recover, $GLOBALS['wpdb']->rows, is_file( ABSPATH . '.maintenance' ), is_file( WP_PLUGIN_DIR . '/demo/old.php' ) ) );

finish();
