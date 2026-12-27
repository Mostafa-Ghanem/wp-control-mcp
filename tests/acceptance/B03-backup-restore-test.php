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
define( 'B03_SAFETY', str_repeat( 'b', 24 ) );
require_once dirname( __DIR__ ) . '/lib/harness.php';

function wp_upload_dir( $time = null, $create = true ) { return array( 'path' => B03_UPLOADS, 'url' => 'https://example.test/wp-content/uploads', 'subdir' => '', 'basedir' => B03_UPLOADS, 'baseurl' => 'https://example.test/wp-content/uploads', 'error' => false ); }
function site_url( $path = '' ) { return 'https://example.test' . $path; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function get_theme_root() { return WP_CONTENT_DIR . '/themes'; }
function WP_Filesystem() { return true; }
function wp_cache_flush() { return true; }
/* No answer unless a test sets one. The callback sees the site as a visitor would during the restore. */
function wp_remote_get( $url, $args = array() ) { return isset( $GLOBALS['b03_http'] ) ? call_user_func( $GLOBALS['b03_http'], $url, $args ) : new WP_Error( 'http_request_failed', 'No loopback in this test.' ); }
function wp_remote_retrieve_response_code( $r ) { return is_array( $r ) ? $r['response']['code'] : ''; }
function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? $r['body'] : ''; }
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
	public $log = array(); public $options = array(); public $backup_options = array(); public $views = array(); public $kill_create_at = 0; public $creates = 0; public $on_insert = null; public $on_rename = null; public $renames = 0; public $fail_rename_at = 0; public $fail_old_drop = false; public $drop_in_maintenance = null;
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
		$this->last_error = ''; $this->log[] = $sql;
		if ( preg_match( '/^CREATE\\s+(?:.*?\\s+)?(?:TABLE|VIEW)\\s+`([A-Za-z0-9_]+)`/i', $sql, $m ) ) { 
			if ( ++$this->creates === $this->kill_create_at ) { throw new RuntimeException( 'simulated process kill during import' ); }
			if ( false !== strpos( $sql, 'CONSTRAINT `' ) ) { $this->last_error = 'errno 121: duplicate constraint name'; return false; }
			if ( false !== stripos( $sql, 'VIEW `' ) ) { $this->views[ $m[1] ] = $sql; }
			$this->tables[ $m[1] ] = true; $this->rows[ $m[1] ] = 0;
			if ( substr( $m[1], -20 ) === substr( hash( 'sha256', 'wp_options' ), 0, 20 ) ) { $this->options[ $m[1] ] = $this->backup_options; }
			return true;
		}
		if ( preg_match( '/^DELETE FROM `([^`]+)` WHERE (.+)$/', $sql, $m ) ) { $this->options[ $m[1] ] = array_diff_key( $this->options[ $m[1] ] ?? array(), $this->like( $m[1], $m[2] ) ); return 1; }
		if ( preg_match( '/^INSERT INTO `([A-Za-z0-9_]+)`/i', $sql, $m ) ) { ++$this->insert_count; if ( $this->on_insert ) { call_user_func( $this->on_insert, $this->insert_count ); } if ( $this->fail_insert_at === $this->insert_count ) { $this->last_error = 'forced insert failure'; return false; } $n = $m[1]; if ( ! isset( $this->tables[ $n ] ) ) { return false; } ++$this->rows[ $n ]; return 1; }
		if ( preg_match( '/^RENAME TABLE (.+)$/i', $sql, $m ) ) {
			preg_match_all( '/`([A-Za-z0-9_]+)` TO `([A-Za-z0-9_]+)`/', $m[1], $all, PREG_SET_ORDER );
			if ( ++$this->renames === $this->fail_rename_at ) { $this->last_error = 'forced rename failure'; return false; }
			$sources = array_column( $all, 1 );
			foreach ( $all as $p ) { if ( ! isset( $this->tables[ $p[1] ] ) || ( isset( $this->tables[ $p[2] ] ) && ! in_array( $p[2], $sources, true ) ) ) { return false; } }
			$move = array(); foreach ( $all as $p ) { $move[ $p[2] ] = array( $this->rows[ $p[1] ], $this->post_rows[ $p[1] ] ?? array(), $this->post_meta[ $p[1] ] ?? array(), $this->options[ $p[1] ] ?? array(), $this->views[ $p[1] ] ?? null ); }
			foreach ( $all as $p ) { unset( $this->tables[ $p[1] ], $this->rows[ $p[1] ], $this->post_rows[ $p[1] ], $this->post_meta[ $p[1] ], $this->options[ $p[1] ], $this->views[ $p[1] ] ); }
			foreach ( $move as $n => $v ) { $this->tables[ $n ] = true; $this->rows[ $n ] = $v[0]; $this->post_rows[ $n ] = $v[1]; $this->post_meta[ $n ] = $v[2]; $this->options[ $n ] = $v[3]; if ( $v[4] ) { $this->views[ $n ] = $v[4]; } }
			if ( $this->on_rename ) { call_user_func( $this->on_rename, $this->renames ); }
			if ( $this->kill_after_rename ) { $this->kill_after_rename = false; throw new RuntimeException( 'simulated process kill after rename' ); } return 0;
		}
		if ( preg_match( '/^DROP (?:TABLE|VIEW) IF EXISTS (.+)$/i', $sql, $m ) ) { preg_match_all( '/`([A-Za-z0-9_]+)`/', $m[1], $names );
			if ( 0 === strpos( $names[1][0], 'wpcmcp_o_' ) ) { $this->drop_in_maintenance = is_file( ABSPATH . '.maintenance' ); if ( $this->fail_old_drop ) { return false; } }
			foreach ( $names[1] as $n ) { unset( $this->tables[ $n ], $this->rows[ $n ], $this->post_rows[ $n ], $this->post_meta[ $n ] ); } return 0; }
		return 0;
	}
	private function like( $table, $where ) { preg_match_all( "/option_name LIKE '([^']+)%'/", $where, $m ); $out = array(); foreach ( $this->options[ $table ] ?? array() as $k => $v ) { foreach ( $m[1] as $p ) { if ( 0 === strpos( $k, stripslashes( stripslashes( $p ) ) ) ) { $out[ $k ] = $v; } } } return $out; }
	public function get_results( $sql, $mode = null ) {
		$this->last_error = '';
		if ( preg_match( '/SELECT option_name, option_value, autoload FROM `([^`]+)` WHERE (.+)$/', $sql, $m ) ) { $out = array(); foreach ( $this->like( $m[1], $m[2] ) as $k => $v ) { $out[] = array( 'option_name' => $k, 'option_value' => $v, 'autoload' => 'no' ); } return $out; }
		if ( preg_match( '/SELECT ID, post_type FROM `([^`]+)` WHERE ID IN \\(([\\d, ]+)\\)/', $sql, $m ) ) { $ids = array_map( 'intval', explode( ',', $m[2] ) ); return array_values( array_filter( $this->post_rows[ $m[1] ] ?? array(), static function ( $r ) use ( $ids ) { return in_array( (int) $r['ID'], $ids, true ); } ) ); }
		if ( 0 === strpos( $sql, 'SHOW TABLE STATUS' ) ) { $out = array(); foreach ( $this->tables as $n => $v ) { if ( 0 === strpos( $n, 'wp_' ) ) { $out[] = array( 'Name' => $n, 'Engine' => 'InnoDB', 'Comment' => '' ); } } return $out; }
		if ( preg_match( '/SELECT \\* FROM `([^`]+)` WHERE post_type IN \\(([^)]+)\\)(?: AND ID > (\\d+))?/', $sql, $m ) ) {
			$types = array_map( static function ( $t ) { return trim( $t, " '" ); }, explode( ',', $m[2] ) ); $after = (int) ( $m[3] ?? 0 );
			$found = array_filter( $this->post_rows[ $m[1] ] ?? array(), static function ( $r ) use ( $types, $after ) { return in_array( $r['post_type'], $types, true ) && (int) $r['ID'] > $after; } );
			usort( $found, static function ( $a, $b ) { return (int) $a['ID'] - (int) $b['ID']; } ); return $found;
		}
		if ( preg_match( '/SELECT meta_key, meta_value FROM `([^`]+)` WHERE post_id ?= ?(\\d+)/', $sql, $m ) ) { return array_values( array_filter( $this->post_meta[ $m[1] ] ?? array(), static function ( $r ) use ( $m ) { return (int) $r['post_id'] === (int) $m[2]; } ) ); }
		return array();
	}
	public function get_var( $sql ) {
		if ( 'SELECT 1' === $sql ) { return $this->health_fail ? false : 1; }
		if ( preg_match( '/SELECT COUNT\\(\\*\\) FROM `([^`]+)`/', $sql, $m ) ) {
			if ( isset( $this->views[ $m[1] ] ) ) { preg_match( '/ from `([^`]+)`/', $this->views[ $m[1] ], $v ); return $this->rows[ $v[1] ] ?? null; }
			return $this->rows[ $m[1] ] ?? null;
		}
		if ( preg_match( '/SHOW TABLES LIKE \'([^\']+)\'/i', $sql, $m ) ) { $name = str_replace( '\\_', '_', $m[1] ); return isset( $this->tables[ $name ] ) ? $name : null; }
		if ( preg_match( '/SELECT option_value FROM `([^`]+)` WHERE option_name=\'(home|siteurl)\'/i', $sql, $m ) ) { return ! isset( $this->tables[ $m[1] ] ) ? null : ( 'wp_options' === $m[1] ? 'https://example.test' : $this->backup_url ); }
		if ( preg_match( '/SELECT ID FROM `([^`]+)` WHERE post_type=/i', $sql ) ) { return false; }
		return null;
	}
	public function insert( $table, $data ) { if ( ! isset( $this->tables[ $table ] ) ) { return false; } ++$this->rows[ $table ]; if ( isset( $data['option_name'] ) ) { $this->options[ $table ][ $data['option_name'] ] = $data['option_value']; return 1; } $this->insert_id = isset( $data['ID'] ) ? (int) $data['ID'] : $this->insert_id + 1; if ( isset( $data['post_type'] ) ) { $data['ID'] = $this->insert_id; $this->post_rows[ $table ][] = $data; } if ( isset( $data['meta_key'] ) ) { $this->post_meta[ $table ][] = $data; } return 1; }
}

function b03_work_root() { return B03_UPLOADS . '/' . B03_FOLDER; }
function b03_journal( $id = B03_ID ) { $raw = @file_get_contents( b03_work_root() . '/.restore-' . $id . '.json' ); return false === $raw ? null : json_decode( $raw, true ); }
function b03_remove( $p ) { if ( ! is_string( $p ) || '' === $p ) { return; } if ( is_dir( $p ) && ! is_link( $p ) ) { foreach ( scandir( $p ) as $x ) { if ( '.' !== $x && '..' !== $x ) { b03_remove( $p . DIRECTORY_SEPARATOR . $x ); } } @rmdir( $p ); } else { @unlink( $p ); } }
function b03_write( $p, $v ) { if ( ! is_dir( dirname( $p ) ) ) { mkdir( dirname( $p ), 0700, true ); } file_put_contents( $p, $v ); }
function b03_zip_write( $p, $entries, $bad_crc = false ) { $l = ''; $c = ''; foreach ( $entries as $n => $v ) { $crc = $bad_crc ? 1 : crc32( $v ); $len = strlen( $v ); $nl = strlen( $n ); $off = strlen( $l ); $l .= pack( 'VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0x21, $crc, $len, $len, $nl, 0 ) . $n . $v; $c .= pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 0, 0, 0x21, $crc, $len, $len, $nl, 0, 0, 0, 0, 0, $off ) . $n; } $num = count( $entries ); file_put_contents( $p, $l . $c . pack( 'VvvvvVVv', 0x06054b50, 0, 0, $num, $num, strlen( $c ), strlen( $l ), 0 ) ); }

function b03_reset( $unsafe = false, $opt = array() ) {
	b03_remove( B03_BASE ); wps_reset(); unset( $GLOBALS['b03_http'] ); $GLOBALS['wpdb'] = new B03_Fake_WPDB();
	foreach ( array( WP_PLUGIN_DIR, WP_CONTENT_DIR . '/themes', WPMU_PLUGIN_DIR, B03_UPLOADS, B03_UPLOADS . '/' . B03_FOLDER ) as $p ) { if ( ! is_dir( $p ) ) { mkdir( $p, 0700, true ); } }
	b03_write( WP_PLUGIN_DIR . '/demo/old.php', 'old plugin file' ); b03_write( WP_CONTENT_DIR . '/themes/demo/style.css', 'old theme file' ); b03_write( WPMU_PLUGIN_DIR . '/old.php', 'old mu plugin file' ); b03_write( B03_UPLOADS . '/current.png', 'old upload' ); b03_write( ABSPATH . 'wp-config.php', '<?php $old_config = true;' );
	b03_backup( B03_SAFETY ); return b03_backup( B03_ID, $unsafe, $opt );
}
/* Writes one complete backup. $opt: 'ddl' name => CREATE statement, 'views' name => CREATE statement, 'config' text, 'bad_crc', 'skipped' for plugins. */
function b03_backup( $id, $unsafe = false, $opt = array() ) {
	$dir = B03_UPLOADS . '/' . B03_FOLDER . '/' . $id; mkdir( $dir, 0700, true ); $tables = array();
	foreach ( array( 'wp_options', 'wp_posts', 'wp_postmeta', 'wp_comments' ) as $name ) { $file = 't-' . substr( hash( 'sha256', $name ), 0, 16 ) . '.sql.gz'; $dump = "-- WPCMCP_TABLE:$name\nSET NAMES utf8mb4;\nSET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO';\nSET SESSION foreign_key_checks = 0;\nCREATE TABLE `$name` (id int);\nINSERT INTO `$name` (id) VALUES (1);\n-- WPCMCP_ROWS:1\n"; $gz = gzencode( $dump ); b03_write( $dir . '/' . $file, $gz ); $tables[ $name ] = array( 'type' => 'table', 'file' => $file, 'sha256' => hash( 'sha256', $gz ), 'bytes' => strlen( $gz ), 'rows' => 1, 'create_sql' => $opt['ddl'][ $name ] ?? "CREATE TABLE `$name` (id int)" ); }
	foreach ( $opt['views'] ?? array() as $name => $ddl ) { $file = 't-' . substr( hash( 'sha256', $name ), 0, 16 ) . '.sql.gz'; $gz = gzencode( "-- WPCMCP_TABLE:$name\n$ddl;\n-- WPCMCP_ROWS:0\n" ); b03_write( $dir . '/' . $file, $gz ); $tables[ $name ] = array( 'type' => 'view', 'file' => $file, 'sha256' => hash( 'sha256', $gz ), 'bytes' => strlen( $gz ), 'rows' => 0, 'create_sql' => $ddl ); }
	$members = array( 'plugins' => $unsafe ? 'plugins/../../x.php' : 'plugins/demo/new.php', 'themes' => 'themes/demo/style.css', 'mu-plugins' => 'mu-plugins/new.php', 'uploads' => 'uploads/2026/new.png', 'config' => 'config/wp-config.php' ); $bodies = array( 'plugins' => 'new plugin file', 'themes' => 'new theme file', 'mu-plugins' => 'new mu plugin file', 'uploads' => 'new upload', 'config' => $opt['config'] ?? '<?php $new_config = true;' ); $archives = array(); $records = array();
	foreach ( array_keys( $members ) as $i => $part ) { $archive = $part . '-0001.zip'; b03_zip_write( $dir . '/' . $archive, array( $members[ $part ] => $bodies[ $part ] ), ! empty( $opt['bad_crc'] ) ); $unit = array( 'unit' => $i + 1, 'part' => $part, 'archive' => $archive, 'archive_sha256' => hash_file( 'sha256', $dir . '/' . $archive ), 'archive_bytes' => filesize( $dir . '/' . $archive ), 'entries' => array( array( 'name' => $members[ $part ], 'bytes' => strlen( $bodies[ $part ] ), 'mtime' => time() ) ), 'skipped' => 'plugins' === $part ? ( $opt['skipped'] ?? array() ) : array(), 'changed' => array() ); $unit_raw = json_encode( $unit, JSON_UNESCAPED_SLASHES ); $record_file = sprintf( 'unit-%04d.json', $i + 1 ); b03_write( $dir . '/' . $record_file, $unit_raw ); $archives[] = array( 'file' => $archive, 'part' => $part, 'sha256' => hash_file( 'sha256', $dir . '/' . $archive ), 'bytes' => filesize( $dir . '/' . $archive ), 'entries' => 1 ); $records[] = array( 'file' => $record_file, 'sha256' => hash( 'sha256', $unit_raw ) ); }
	$manifest = array( 'version' => '1.0', 'id' => $id, 'table_prefix' => 'wp_', 'tables' => $tables, 'files' => array( 'version' => '1.0', 'parts' => array_keys( $members ), 'complete' => true, 'archives' => $archives, 'records' => $records ) );
	$raw = json_encode( $manifest, JSON_UNESCAPED_SLASHES ); b03_write( $dir . '/manifest.json', $raw ); $GLOBALS['wps']['options']['wpcmcp_backup_folder'] = B03_FOLDER;
	$GLOBALS['wps']['options'][ 'wpcmcp_backup_job_' . $id ] = array( 'id' => $id, 'status' => 'verified', 'verified_at' => gmdate( 'c' ), 'created_at' => gmdate( 'c' ), 'manifest_sha256' => hash( 'sha256', $raw ) );
	$GLOBALS['wps']['options'][ 'wpcmcp_files_job_' . $id ] = array( 'id' => $id, 'status' => 'verified', 'manifest_sha256' => hash( 'sha256', $raw ), 'complete' => true ); return array( $dir, $manifest );
}
function b03_ready_state( $dir, $parts = array( 'plugins', 'uploads' ), $more = array() ) { $work = b03_work_root(); if ( ! is_dir( $work ) ) { mkdir( $work, 0700, true ); } $v = array( 'version' => 1, 'backup_id' => B03_ID, 'parts' => $parts, 'phase' => 'ready', 'protection_backup_id' => B03_SAFETY, 'protected_at' => time(), 'touched_at' => time(), 'manifest_sha256' => hash_file( 'sha256', $dir . '/manifest.json' ), 'created_at' => gmdate( 'c' ) ); $v = $more + $v; file_put_contents( $work . '/.restore-' . B03_ID . '.json', json_encode( $v, JSON_UNESCAPED_SLASHES ) ); }
function b03_rehash_manifest( $dir, $manifest ) { $raw = json_encode( $manifest, JSON_UNESCAPED_SLASHES ); file_put_contents( $dir . '/manifest.json', $raw ); $hash = hash( 'sha256', $raw ); $GLOBALS['wps']['options']['wpcmcp_backup_job_' . B03_ID]['manifest_sha256'] = $hash; $GLOBALS['wps']['options']['wpcmcp_files_job_' . B03_ID]['manifest_sha256'] = $hash; }
function b03_call( $parts = array( 'plugins', 'uploads' ) ) { $input = array( 'backup_id' => B03_ID, 'confirm' => true, 'confirm_text' => 'example.test' ); if ( null !== $parts ) { $input['parts'] = $parts; } return call( 'backup-restore', $input ); }


/* The recovery script in its own process, as `wp eval-file --skip-plugins` runs it: no plugin is loaded. */
if ( isset( $argv[1] ) && 'standalone' === $argv[1] ) { define( 'WP_CLI', true ); $GLOBALS['wpdb'] = new B03_Fake_WPDB(); echo class_exists( 'WPCMCP_Backup_Restore', false ) ? 'loaded early ' : ''; include $argv[2]; echo class_exists( 'WPCMCP_Backup_Restore', false ) ? ' own class' : ''; exit( 0 ); }

register_shutdown_function( static function () { b03_remove( B03_BASE ); } );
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

/* ---------- Review of B03 ---------- */

function b03_live_is_old() { return array( 'wp_options' => 1, 'wp_posts' => 2, 'wp_postmeta' => 1 ) === $GLOBALS['wpdb']->rows && 'old plugin file' === @file_get_contents( WP_PLUGIN_DIR . '/demo/old.php' ) && 'old upload' === @file_get_contents( B03_UPLOADS . '/current.png' ); }
function b03_private( $method, ...$args ) { $m = new ReflectionMethod( 'WPCMCP_Backup_Restore', $method ); if ( PHP_VERSION_ID < 80100 ) { $m->setAccessible( true ); } return $m->invoke( null, ...$args ); }
function b03_kill( $parts = array( 'plugins', 'uploads' ) ) { try { b03_call( $parts ); } catch ( Throwable $e ) { return true; } return false; }

// The safety backup.
list( $dir ) = b03_reset(); b03_ready_state( $dir, array( 'plugins', 'uploads' ), array( 'phase' => 'protecting' ) ); $r = b03_call();
check( 'a safety backup that cron has finished is accepted', is_array( $r ) && 'restored' === $r['status'], $r );
list( $dir ) = b03_reset(); b03_ready_state( $dir, array( 'plugins', 'uploads' ), array( 'phase' => 'protecting' ) ); $GLOBALS['wps']['options'][ 'wpcmcp_backup_job_' . B03_SAFETY ]['status'] = 'failed'; $r = b03_call();
check( 'a failed safety backup is given up, so the next call makes a new one', 'wpcmcp_restore_protection_failed' === code( $r ) && '' === b03_journal()['protection_backup_id'] && b03_live_is_old(), b03_journal() );
list( $dir ) = b03_reset(); b03_ready_state( $dir, array( 'plugins', 'uploads' ), array( 'protected_at' => time() - 86400 ) ); $r = b03_call();
check( 'a safety backup of yesterday is not the present state', 'wpcmcp_restore_protection_failed' === code( $r ) && b03_live_is_old(), $r );
list( $dir ) = b03_reset(); b03_ready_state( $dir, array( 'plugins', 'uploads' ), array( 'phase' => 'protecting', 'touched_at' => time() - 86400 ) ); $r = b03_call();
check( 'a safety backup started yesterday is not used either', 'wpcmcp_restore_protection_failed' === code( $r ) && b03_live_is_old(), $r );
list( $dir ) = b03_reset(); b03_ready_state( $dir ); b03_remove( b03_work_root() . '/' . B03_SAFETY ); $r = b03_call();
check( 'no restore when the safety backup is gone', is_wp_error( $r ) && b03_live_is_old(), $r );
list( $dir ) = b03_reset(); b03_ready_state( $dir, array( 'themes' ) ); $r = b03_call();
check( 'the parts can still be changed before the swap', is_array( $r ) && 'restored' === $r['status'], $r );
list( $dir ) = b03_reset(); b03_ready_state( $dir ); file_put_contents( b03_work_root() . '/.restore-' . str_repeat( 'd', 24 ) . '.json', json_encode( array( 'phase' => 'swap_started', 'backup_id' => str_repeat( 'd', 24 ), 'parts' => array( 'plugins' ) ) ) ); $r = b03_call();
check( 'an unfinished restore of another backup blocks this one', 'wpcmcp_restore_recovery_needed' === code( $r ) && b03_live_is_old(), $r );

// Other sites.
list( $dir ) = b03_reset(); b03_ready_state( $dir ); foreach ( array( 'wp_shop_options', 'wp_shop_posts', 'wp_shop_postmeta' ) as $t ) { $GLOBALS['wpdb']->tables[ $t ] = true; $GLOBALS['wpdb']->rows[ $t ] = 5; } $r = b03_call();
check( 'tables of another site under the same prefix are not touched', 'wpcmcp_restore_shared_prefix' === code( $r ) && 5 === ( $GLOBALS['wpdb']->rows['wp_shop_posts'] ?? null ), $r );
list( $dir ) = b03_reset( false, array( 'config' => "<?php\ndefine( 'DB_PASSWORD', 'before' );" ) ); b03_ready_state( $dir, array( 'config' ) ); file_put_contents( ABSPATH . 'wp-config.php', "<?php\n// define( 'DB_PASSWORD', 'before' );\ndefine('DB_PASSWORD','rotated');" ); $r = b03_call( array( 'config' ) );
check( 'a wp-config.php with other database settings is refused', 'wpcmcp_restore_config_mismatch' === code( $r ) && false !== strpos( file_get_contents( ABSPATH . 'wp-config.php' ), 'rotated' ) && false === strpos( json_encode( $r->get_error_message() ), 'before' ), $r );

// Import.
$ddl = array( 'wp_comments' => 'CREATE TABLE `wp_comments` (id int, CONSTRAINT `fk_wp_comments_post` FOREIGN KEY (`id`) REFERENCES `wp_posts` (`ID`))' );
$view = array( 'wp_recent' => 'CREATE ALGORITHM=UNDEFINED DEFINER=`u`@`localhost` SQL SECURITY DEFINER VIEW `wp_recent` AS select `wp_posts`.`ID` AS `ID` from `wp_posts`' );
list( $dir ) = b03_reset( false, array( 'ddl' => $ddl, 'views' => $view ) ); b03_ready_state( $dir ); $r = b03_call(); $log = $GLOBALS['wpdb']->log;
check( 'a table with a named foreign key and a view are restored', is_array( $r ) && 'restored' === $r['status'] && isset( $GLOBALS['wpdb']->tables['wp_recent'] ), $r );
check( 'the view reads the restored tables, not the temporary ones', false !== strpos( $GLOBALS['wpdb']->views['wp_recent'] ?? '', 'from `wp_posts`' ), $GLOBALS['wpdb']->views );
$at = static function ( $re ) use ( $log ) { foreach ( $log as $i => $q ) { if ( preg_match( $re, $q ) ) { return $i; } } return -1; };
check( 'ID 0, zero dates and foreign keys: the session is set before the import', $at( '/^SET SESSION sql_mode = .NO_AUTO_VALUE_ON_ZERO/' ) > -1 && $at( '/^SET SESSION foreign_key_checks = 0/' ) > -1 && $at( '/^SET SESSION foreign_key_checks = 0/' ) < $at( '/^CREATE/' ), $log );
check( 'and put back before the swap', $at( '/^SET SESSION foreign_key_checks = 1/' ) > $at( '/^INSERT/' ) && $at( '/^SET SESSION foreign_key_checks = 1/' ) < $at( '/^RENAME/' ) );
list( $dir ) = b03_reset( false, array( 'bad_crc' => true ) ); b03_ready_state( $dir ); $r = b03_call();
check( 'a file with another checksum than its archive says is refused', 'wpcmcp_restore_extract_failed' === code( $r ) && b03_live_is_old(), $r );

// What is carried over into the restored database.
list( $dir ) = b03_reset(); b03_ready_state( $dir ); $db = $GLOBALS['wpdb'];
foreach ( array( 'wpcmcp_content_cp', 'wpcmcp_code_cp', 'wpcmcp_checkpoint', 'wpcmcp_seo_ckpt', 'wpcmcp_redir_cp' ) as $i => $type ) { $db->post_rows['wp_posts'][] = array( 'ID' => 80 + $i, 'post_type' => $type, 'post_content' => '', 'post_date_gmt' => '2026-12-02 00:00:00' ); $db->post_meta['wp_postmeta'][] = array( 'post_id' => 80 + $i, 'meta_key' => '_state', 'meta_value' => $type ); }
$db->options['wp_options'] = array( 'wpcmcp_backup_folder' => B03_FOLDER, 'wpcmcp_backup_job_' . B03_SAFETY => 'verified', 'wpcmcp_files_job_' . B03_SAFETY => 'verified', 'wpcmcp_backup_index' => 'both', 'blogname' => 'now' );
$db->backup_options = array( 'wpcmcp_backup_job_' . B03_ID => 'running', 'wpcmcp_backup_index' => 'one', 'blogname' => 'then', 'wpcmcp_oauth_token_x' => 'revoked later', 'wpcmcp_oauth_refresh_x' => 'r', 'wpcmcp_oauth_family_x' => 'f', 'wpcmcp_oauth_families' => 'f', 'wpcmcp_oauth_code_x' => 'c', 'wpcmcp_oauth_clients' => 'clients' );
$r = b03_call(); $ids = array_column( $db->post_rows['wp_posts'], 'post_type', 'ID' ); $o = $db->options['wp_options'];
check( 'all kinds of checkpoints are kept', is_array( $r ) && 'wpcmcp_state_cp' === ( $ids[71] ?? '' ) && 'wpcmcp_content_cp' === ( $ids[80] ?? '' ) && 'wpcmcp_code_cp' === ( $ids[81] ?? '' ) && 'wpcmcp_checkpoint' === ( $ids[82] ?? '' ) && 'wpcmcp_seo_ckpt' === ( $ids[83] ?? '' ) && 'wpcmcp_redir_cp' === ( $ids[84] ?? '' ), $ids );
check( 'with the ID that the audit log names, and their data', 'wpcmcp_audit' === ( $ids[70] ?? '' ) && array( 71, 80, 81, 82, 83, 84 ) === array_column( $db->post_meta['wp_postmeta'], 'post_id' ), $db->post_meta['wp_postmeta'] );
check( 'the safety backup stays known to the restored site', 'verified' === ( $o[ 'wpcmcp_backup_job_' . B03_SAFETY ] ?? '' ) && 'verified' === ( $o[ 'wpcmcp_files_job_' . B03_SAFETY ] ?? '' ) && 'both' === $o['wpcmcp_backup_index'] && B03_FOLDER === $o['wpcmcp_backup_folder'] && ! isset( $o[ 'wpcmcp_backup_job_' . B03_ID ] ), $o );
check( 'access tokens from the backup do not work again', ! preg_grep( '/oauth_(token|refresh|family|families|code)/', array_keys( $o ) ) && 'clients' === $o['wpcmcp_oauth_clients'] && 'then' === $o['blogname'], $o );

// Files.
$other = B03_UPLOADS . '/wpcmcp-backups-' . str_repeat( 'd', 32 ); list( $dir ) = b03_reset(); b03_ready_state( $dir ); b03_write( $other . '/keep.txt', 'older backups' ); $r = b03_call();
check( 'another backup folder in uploads is not deleted', is_array( $r ) && 'older backups' === @file_get_contents( $other . '/keep.txt' ), $r );
list( $dir ) = b03_reset( false, array( 'skipped' => array( array( 'path' => 'plugins/linked', 'reason' => 'symlink' ) ) ) ); b03_ready_state( $dir ); mkdir( B03_BASE . '/shared' );
if ( @symlink( B03_BASE . '/shared', WP_PLUGIN_DIR . '/linked' ) ) { $r = b03_call(); check( 'a linked plugin that the backup left out stays linked', is_array( $r ) && is_link( WP_PLUGIN_DIR . '/linked' ) && is_dir( B03_BASE . '/shared' ), $r ); } else { echo "SKIP: links cannot be made on this computer\n"; }
list( $dir ) = b03_reset(); mkdir( B03_BASE . '/old' ); b03_write( B03_BASE . '/old/photo.png', 'only copy' );
$ok_files = b03_private( 'rollback_files', array( 'uploads' => array( 'target' => B03_BASE . '/gone', 'stage' => B03_BASE . '/stage', 'old' => B03_BASE . '/old', 'was_present' => true, 'preserve' => array( B03_FOLDER ), 'preserve_root' => B03_UPLOADS . '/' . B03_FOLDER, 'preserve_name' => B03_FOLDER, 'old_names' => array( 'photo.png' ), 'new_names' => array() ) ) );
check( 'a file that could not be moved back is not deleted', false === $ok_files && 'only copy' === @file_get_contents( B03_BASE . '/old/photo.png' ) );

// Maintenance mode, the health check over HTTP, and the end.
list( $dir ) = b03_reset(); b03_ready_state( $dir, array( 'plugins', 'config' ) ); $seen = array();
$GLOBALS['b03_http'] = static function ( $url, $args ) use ( &$seen ) {
	$seen['plain'] = glob( ABSPATH . '{,.}wpcmcp*', GLOB_BRACE ); $seen['old'] = array_values( array_filter( scandir( ABSPATH ), static function ( $n ) { return 0 === strpos( $n, '.wpcmcp-' ); } ) );
	$run = static function ( $server ) { $keep = $_SERVER; $_SERVER = $server + $_SERVER; include ABSPATH . '.maintenance'; $_SERVER = $keep; return $upgrading; };
	$seen['visitor'] = $run( array() ); $seen['check'] = $run( array( 'HTTP_' . strtoupper( str_replace( '-', '_', key( $args['headers'] ) ) ) => current( $args['headers'] ) ) );
	$seen['text'] = file_get_contents( ABSPATH . '.maintenance' ); $seen['key'] = current( $args['headers'] );
	return array( 'response' => array( 'code' => 200 ), 'body' => 'ok' );
};
$r = b03_call( array( 'plugins', 'config' ) );
check( 'the restored site is loaded once over HTTP', is_array( $r ) && 'passed' === ( $r['http_check'] ?? '' ), $r );
check( 'visitors see maintenance mode, the check does not', $seen && abs( time() - $seen['visitor'] ) < 60 && 0 === $seen['check'] && false === strpos( $seen['text'], $seen['key'] ), $seen );
check( 'maintenance mode does not end by itself after 10 minutes', $seen && 1 === preg_match( '/time\(\)/', $seen['text'] ), $seen );
check( 'the previous wp-config.php is never readable as text', $seen && 1 === count( $seen['old'] ) && '.php' === substr( $seen['old'][0], -4 ), $seen );
list( $dir ) = b03_reset(); b03_ready_state( $dir ); $GLOBALS['b03_http'] = static function () { return array( 'response' => array( 'code' => 500 ), 'body' => '' ); }; $r = b03_call();
check( 'a restored site that crashes is swapped back', 'wpcmcp_restore_health_failed' === code( $r ) && b03_live_is_old() && ! is_file( ABSPATH . '.maintenance' ), $r );
check( 'a restore that was rolled back is in the audit log', 'rolled_back' === last_audit( 'status' ) && 'backup-restore' === last_audit( 'ability_name' ), last_audit( 'status' ) );
list( $dir ) = b03_reset(); b03_ready_state( $dir ); $GLOBALS['b03_http'] = static function () { return array( 'response' => array( 'code' => 503 ), 'body' => '' ); }; $r = b03_call();
check( 'a maintenance page from a proxy does not undo a good restore', is_array( $r ) && 'unavailable' === $r['http_check'], $r );
list( $dir ) = b03_reset(); b03_ready_state( $dir ); $GLOBALS['wpdb']->fail_old_drop = true; $r = b03_call();
check( 'a healthy site is online even when the cleanup fails', is_array( $r ) && 'restored' === $r['status'] && true === $r['cleanup_pending'] && ! is_file( ABSPATH . '.maintenance' ) && false === $GLOBALS['wpdb']->drop_in_maintenance, $r );
$GLOBALS['wpdb']->fail_old_drop = false; $r = WPCMCP_Backup_Restore::recover();
check( 'and the recovery command finishes the cleanup', array( B03_ID ) === $r && ! preg_grep( '/^wpcmcp_/', array_keys( $GLOBALS['wpdb']->tables ) ) && isset( $GLOBALS['wpdb']->tables['wp_comments'] ) && null === b03_journal(), $r );
list( $dir ) = b03_reset(); b03_ready_state( $dir ); $GLOBALS['wpdb']->on_insert = static function ( $n ) { if ( 4 === $n ) { file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = 1; // core' ); } }; $r = b03_call();
check( 'an update that starts meanwhile stops the restore and keeps its own maintenance file', 'wpcmcp_restore_maintenance_failed' === code( $r ) && b03_live_is_old() && is_file( ABSPATH . '.maintenance' ), $r );
check( 'and no temporary table with site data is left', ! preg_grep( '/^wpcmcp_/', array_keys( $GLOBALS['wpdb']->tables ) ), $GLOBALS['wpdb']->tables );
list( $dir ) = b03_reset(); b03_ready_state( $dir ); $GLOBALS['wpdb']->fail_rename_at = 2; $GLOBALS['wpdb']->on_rename = static function ( $n ) { if ( 1 === $n ) { foreach ( scandir( WP_CONTENT_DIR ) as $x ) { if ( preg_match( '/^\.wpcmcp-stage-.*-plugins$/', $x ) ) { b03_remove( WP_CONTENT_DIR . '/' . $x ); } } } }; $r = b03_call();
check( 'a rollback that failed is not reported as done', 'wpcmcp_restore_recovery_needed' === code( $r ) && is_file( ABSPATH . '.maintenance' ), $r );
$r = WPCMCP_Backup_Restore::recover(); check( 'and can be repeated', is_array( $r ) && b03_live_is_old() && ! is_file( ABSPATH . '.maintenance' ), $r );

// A killed process.
list( $dir ) = b03_reset(); b03_ready_state( $dir ); $GLOBALS['wpdb']->kill_create_at = 4; $killed = b03_kill(); $GLOBALS['wpdb']->tables['wp_comments'] = true; $GLOBALS['wpdb']->rows['wp_comments'] = 9; file_put_contents( ABSPATH . '.maintenance', '<?php $upgrading = 1; // core' ); $r = WPCMCP_Backup_Restore::recover();
check( 'recovery after a killed import leaves a table made since then alone', $killed && is_array( $r ) && 9 === ( $GLOBALS['wpdb']->rows['wp_comments'] ?? null ) && ! preg_grep( '/^wpcmcp_/', array_keys( $GLOBALS['wpdb']->tables ) ), array( $r, $GLOBALS['wpdb']->rows ) );
check( 'and the maintenance file of an update too', is_file( ABSPATH . '.maintenance' ) );
list( $dir ) = b03_reset(); b03_ready_state( $dir ); $GLOBALS['wpdb']->kill_after_rename = true; b03_kill(); $j = b03_journal(); $script = b03_work_root() . '/restore-recovery.php';
check( 'the journal and the recovery script are in the protected backup folder', is_array( $j ) && is_file( $script ), $j );
$j = is_array( $j ) ? $j : array( 'files_map' => array( 'plugins' => array( 'target' => 'x', 'old' => 'y' ) ) ); @rename( $j['files_map']['plugins']['target'], $j['files_map']['plugins']['old'] );
define( 'WP_CLI', true ); ob_start(); $ran = is_file( $script ) && false !== include $script; $out = ob_get_clean();
check( 'the script brings the site back while the plugins folder is moved away', $ran && b03_live_is_old() && ! is_file( ABSPATH . '.maintenance' ) && ! is_file( $script ), $out );
list( $dir ) = b03_reset(); b03_ready_state( $dir ); $GLOBALS['wpdb']->kill_after_rename = true; b03_kill();
@unlink( b03_work_root() . '/.restore-' . B03_ID . '.json' ); $out = is_file( $script ) ? shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' standalone ' . escapeshellarg( $script ) ) : '';
check( 'the script needs no loaded plugin', false !== strpos( (string) $out, 'No unfinished restore' ) && false !== strpos( (string) $out, ' own class' ) && false === strpos( (string) $out, 'loaded early' ), $out );
list( $dir ) = b03_reset(); b03_ready_state( $dir ); $r = b03_call();
check( 'the recovery command runs without plugins and shows no folder name', is_array( $r ) && false !== strpos( $r['recovery_command'], 'wp eval-file' ) && false !== strpos( $r['recovery_command'], '--skip-plugins' ) && false !== strpos( $r['recovery_command'], 'restore-recovery.php' ) && false === strpos( json_encode( $r ), B03_FOLDER ), $r );
check( 'nothing is left after a restore', ! preg_grep( '/^\.wpcmcp/', scandir( WP_CONTENT_DIR ) ) && null === b03_journal() && ! is_file( $script ) && ! preg_grep( '/^\.restore-stage/', scandir( b03_work_root() ) ) );

finish();
