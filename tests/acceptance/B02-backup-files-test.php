<?php
/**
 * Acceptance tests for B02: File backup and retention (backup-files-create and backup-prune).
 *
 * Uses temp folders on disk, the stubs of tests/lib, and a test-only stand-in for WordPress's PclZip. It proves plugin logic
 * only: not behaviour on a real WordPress, and not the real PclZip library. The ZipArchive engine is checked by running this
 * file again in a child PHP process that has the zip extension loaded, when this process does not have it.
 */

// The zip-engine pass runs first, in a child process, because this process may not have the zip extension.
$b02_child_status = null;
if ( ! class_exists( 'ZipArchive' ) && ! getenv( 'WPCMCP_B02_CHILD' ) ) {
	putenv( 'WPCMCP_B02_CHILD=1' );
	passthru( escapeshellarg( PHP_BINARY ) . ' -d extension=zip ' . escapeshellarg( __FILE__ ), $b02_child_status );
}

define( 'B02_BASE', str_replace( '\\', '/', sys_get_temp_dir() ) . '/wpcmcp-b02-' . bin2hex( random_bytes( 6 ) ) );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', B02_BASE . '/site/' );
}
if ( ! defined( 'WP_CONTENT_DIR' ) ) {
	define( 'WP_CONTENT_DIR', B02_BASE . '/site/wp-content' );
}
if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
	define( 'WP_PLUGIN_DIR', WP_CONTENT_DIR . '/plugins' );
}
if ( ! defined( 'WPMU_PLUGIN_DIR' ) ) {
	define( 'WPMU_PLUGIN_DIR', WP_CONTENT_DIR . '/mu-plugins' );
}
define( 'B02_UPLOADS', WP_CONTENT_DIR . '/uploads' );
define( 'B02_FOLDER', 'wpcmcp-backups-' . str_repeat( 'c', 32 ) );
define( 'B02_OUTSIDE', B02_BASE . '/outside' );

require_once dirname( __DIR__ ) . '/lib/harness.php';
register_shutdown_function( static function () { b02_rrmdir( B02_BASE ); } );

/* WordPress functions that the stubs do not have. Same shapes as in B01's test. */
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir() {
		return array(
			'path'    => B02_UPLOADS,
			'url'     => 'https://example.test/wp-content/uploads',
			'subdir'  => '',
			'basedir' => B02_UPLOADS,
			'baseurl' => 'https://example.test/wp-content/uploads',
			'error'   => false,
		);
	}
}
if ( ! function_exists( 'wp_mkdir_p' ) ) {
	function wp_mkdir_p( $target ) {
		return is_dir( $target ) || @mkdir( $target, 0700, true );
	}
}
if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
		$GLOBALS['b02_cron'][] = array( 'timestamp' => $timestamp, 'hook' => $hook, 'args' => $args );
		return true;
	}
}
if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook, $args = array() ) {
		$GLOBALS['b02_cron'] = array_values( array_filter( $GLOBALS['b02_cron'], static function ( $e ) use ( $hook, $args ) { return $e['hook'] !== $hook || $e['args'] !== $args; } ) );
	}
}
if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		$GLOBALS['b02_http_calls'][] = $url;
		if ( is_callable( $GLOBALS['b02_http'] ) ) {
			return call_user_func( $GLOBALS['b02_http'], $url, $args );
		}
		return array( 'response' => array( 'code' => 403 ), 'body' => 'Forbidden' );
	}
}
if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) {
	function wp_remote_retrieve_response_code( $response ) {
		return is_array( $response ) && isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0;
	}
}
if ( ! function_exists( 'wp_remote_retrieve_body' ) ) {
	function wp_remote_retrieve_body( $response ) {
		return is_array( $response ) && isset( $response['body'] ) ? (string) $response['body'] : '';
	}
}
if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( $show = '' ) {
		return '6.9';
	}
}
if ( ! function_exists( 'get_theme_root' ) ) {
	function get_theme_root() {
		return WP_CONTENT_DIR . '/themes';
	}
}

/*
 * A stand-in for WordPress's PclZip (wp-admin/includes/class-pclzip.php), which is not available here. It writes real zip
 * files with stored entries and uses PclZip's REMOVE_PATH and ADD_PATH rules for entry names. It proves our calls, not PclZip.
 */
if ( ! class_exists( 'PclZip' ) ) {
	define( 'PCLZIP_OPT_REMOVE_PATH', 'pclzip-remove-path' );
	define( 'PCLZIP_OPT_ADD_PATH', 'pclzip-add-path' );
	class PclZip {
		private $archive;
		public function __construct( $archive ) {
			$this->archive = $archive;
		}
		public function create( $files, ...$options ) {
			$remove = '';
			$add    = '';
			for ( $i = 0; $i + 1 < count( $options ); $i += 2 ) {
				if ( PCLZIP_OPT_REMOVE_PATH === $options[ $i ] ) {
					$remove = rtrim( (string) $options[ $i + 1 ], '/' );
				}
				if ( PCLZIP_OPT_ADD_PATH === $options[ $i ] ) {
					$add = rtrim( (string) $options[ $i + 1 ], '/' );
				}
			}
			$entries = array();
			$headers = array();
			foreach ( $files as $file ) {
				if ( ! is_file( $file ) || 0 !== strpos( $file, $remove . '/' ) ) {
					return 0;
				}
				$name             = $add . substr( $file, strlen( $remove ) );
				$entries[ $name ] = file_get_contents( $file );
				$headers[]        = array( 'filename' => $name, 'status' => 'ok', 'size' => strlen( $entries[ $name ] ) );
			}
			b02_zip_write( $this->archive, $entries );
			return $headers;
		}
		public function errorCode() {
			return 0;
		}
		public function errorInfo( $full = false ) {
			return '';
		}
	}
}

/* ---------- Helpers ---------- */

function b02_write( $path, $data ) {
	if ( ! is_dir( dirname( $path ) ) ) {
		mkdir( dirname( $path ), 0777, true );
	}
	file_put_contents( $path, $data );
}

function b02_rrmdir( $path ) {
	if ( is_dir( $path ) && ! is_link( $path ) ) {
		foreach ( scandir( $path ) as $entry ) {
			if ( '.' !== $entry && '..' !== $entry ) {
				b02_rrmdir( $path . '/' . $entry );
			}
		}
		@rmdir( $path );
		return;
	}
	// A directory junction is not a link for PHP: unlink() fails on it and rmdir() removes the junction, not its target.
	if ( ! @unlink( $path ) ) {
		@rmdir( $path );
	}
}

/* A symlink where the system allows it, otherwise a directory junction (which needs no privilege on Windows). */
function b02_link( $link, $target ) {
	if ( @symlink( $target, $link ) ) {
		return true;
	}
	exec( 'cmd /c mklink /J ' . escapeshellarg( str_replace( '/', '\\', $link ) ) . ' ' . escapeshellarg( str_replace( '/', '\\', $target ) ) );
	return file_exists( $link );
}

/* Builds the site: wp-config.php beside ABSPATH, one plugin, one theme, one mu-plugin, uploads, a cache, and a backup folder. */
function b02_site() {
	b02_write( ABSPATH . 'wp-config.php', "<?php\ndefine( 'DB_PASSWORD', 'b02-secret-value' );\n" );
	b02_write( WP_PLUGIN_DIR . '/demo/demo.php', "<?php\n// demo plugin\n" );
	b02_write( WP_PLUGIN_DIR . '/demo/readme.txt', "readme version one\n" );
	b02_write( WP_CONTENT_DIR . '/themes/theme1/style.css', "/* theme one */\n" );
	b02_write( WPMU_PLUGIN_DIR . '/mu-loader.php', "<?php\n// mu\n" );
	b02_write( B02_UPLOADS . '/2026/01/pic.jpg', str_repeat( 'J', 1000 ) );
	b02_write( B02_UPLOADS . '/cache/thumb.tmp', 'cached' );
	// What backup-create writes: a folder with deny rules and a database dump. Its content must never be archived.
	b02_write( B02_UPLOADS . '/' . B02_FOLDER . '/t-old.sql.gz', 'old database backup' );
	b02_write( B02_UPLOADS . '/' . B02_FOLDER . '/.htaccess', "Require all denied\n" );
}

/* Empties the site and the stubs before a scenario. Seam filters are removed by name, not all filters. */
function b02_reset() {
	b02_filters_clear();
	b02_rrmdir( B02_BASE );
	wps_reset();
	$GLOBALS['b02_cron']       = array();
	$GLOBALS['b02_http']       = null;
	$GLOBALS['b02_http_calls'] = array();
	b02_site();
	$GLOBALS['wps']['options']['wpcmcp_backup_folder'] = B02_FOLDER;
	b02_db_backup( str_repeat( 'd', 24 ) );
}

/* A database backup as backup-create leaves it: a folder with one table file and a manifest, a job and an index entry. */
function b02_db_backup( $id, $status = 'verified', $verified_at = null ) {
	$job = array( 'id' => $id, 'status' => $status, 'created_at' => gmdate( 'c' ), 'updated_at' => gmdate( 'c' ), 'verified_at' => '', 'storage_type' => 'uploads', 'warnings' => array(), 'tables' => array( array( 'name' => 'wp_options' ) ), 'tables_done' => 1, 'total_rows' => 0, 'total_bytes' => 0, 'consistent_snapshot' => false, 'manifest_sha256' => '', 'error' => '' );
	if ( 'verified' === $status ) {
		$gz = gzencode( "-- WPCMCP_ROWS:0\n" );
		$file = 't-' . str_repeat( 'b', 16 ) . '.sql.gz';
		b02_write( b02_dir( $id ) . '/' . $file, $gz );
		$raw = json_encode( array( 'id' => $id, 'table_prefix' => 'wp_', 'tables' => array( 'wp_options' => array( 'file' => $file, 'sha256' => hash( 'sha256', $gz ), 'rows' => 0, 'bytes' => strlen( $gz ) ) ) ) );
		b02_write( b02_dir( $id ) . '/manifest.json', $raw );
		$job['manifest_sha256'] = hash( 'sha256', $raw );
		$job['verified_at']     = null === $verified_at ? gmdate( 'c' ) : $verified_at;
	}
	$GLOBALS['wps']['options'][ 'wpcmcp_backup_job_' . $id ] = $job;
	$GLOBALS['wps']['options']['wpcmcp_backup_index'][]      = $id;
	return $id;
}

function b02_db_job( $id ) {
	return get_option( 'wpcmcp_backup_job_' . $id, null );
}

function b02_manifest( $id ) {
	return json_decode( (string) @file_get_contents( b02_dir( $id ) . '/manifest.json' ), true );
}

function b02_filters_clear() {
	foreach ( array( 'wpcmcp_backup_files_engine', 'wpcmcp_backup_files_size', 'wpcmcp_backup_files_before_read', 'wpcmcp_backup_files_force_write_error', 'wpcmcp_backup_files_should_yield' ) as $hook ) {
		remove_all_filters( $hook );
	}
}

function b02_create( $input ) {
	return call( 'backup-files-create', $input );
}

function b02_prune( $input ) {
	return call( 'backup-prune', $input );
}

function b02_job( $id ) {
	return get_option( 'wpcmcp_files_job_' . $id, null );
}

function b02_dir( $id ) {
	return B02_UPLOADS . '/' . B02_FOLDER . '/' . $id;
}

/* Names of every entry in every archive of a backup, sorted. An unreadable archive gives a marker that fails the checks. */
function b02_names( $id ) {
	$names = array();
	foreach ( glob( b02_dir( $id ) . '/*.zip' ) as $zip ) {
		$read = b02_zip_read( $zip );
		if ( false === $read ) {
			return array( 'unreadable ' . basename( $zip ) );
		}
		$names = array_merge( $names, array_keys( $read ) );
	}
	sort( $names );
	return $names;
}

function b02_listed( $items, $path, $reasons ) {
	foreach ( is_array( $items ) ? $items : array() as $item ) {
		if ( isset( $item['path'], $item['reason'] ) && $path === $item['path'] && in_array( $item['reason'], $reasons, true ) ) {
			return true;
		}
	}
	return false;
}

function b02_any( $names, $needle ) {
	foreach ( $names as $name ) {
		if ( false !== strpos( $name, $needle ) ) {
			return true;
		}
	}
	return false;
}

/* No absolute path, no parent reference, no backslash, no drive letter. */
function b02_safe_names( $names ) {
	foreach ( $names as $name ) {
		if ( '/' === substr( $name, 0, 1 ) || false !== strpos( $name, '..' ) || false !== strpos( $name, '\\' ) || false !== strpos( $name, ':' ) ) {
			return false;
		}
	}
	return true;
}

function b02_cron_has( $hook, $id ) {
	foreach ( $GLOBALS['b02_cron'] as $event ) {
		if ( $hook === $event['hook'] && array( $id ) === $event['args'] ) {
			return true;
		}
	}
	return false;
}

/* Reads a zip file that has stored or deflated entries, and checks each CRC. Returns name => content, or false. */
function b02_zip_read( $path ) {
	$data = file_get_contents( $path );
	if ( false === $data || 0 !== strncmp( $data, "PK\x03\x04", 4 ) ) {
		return false;
	}
	$eocd = strrpos( $data, "PK\x05\x06" );
	if ( false === $eocd || strlen( $data ) < $eocd + 22 ) {
		return false;
	}
	$end   = unpack( 'vdisk/vcddisk/vdiskentries/ventries/Vsize/Voffset/vclen', substr( $data, $eocd + 4, 18 ) );
	$files = array();
	$pos   = (int) $end['offset'];
	for ( $i = 0; $i < (int) $end['entries']; $i++ ) {
		if ( "PK\x01\x02" !== substr( $data, $pos, 4 ) ) {
			return false;
		}
		$h    = unpack( 'vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/vxlen/vclen/vdisk/viattr/Veattr/Voffset', substr( $data, $pos + 4, 42 ) );
		$name = substr( $data, $pos + 46, (int) $h['nlen'] );
		$pos += 46 + (int) $h['nlen'] + (int) $h['xlen'] + (int) $h['clen'];
		if ( "PK\x03\x04" !== substr( $data, (int) $h['offset'], 4 ) ) {
			return false;
		}
		$l    = unpack( 'vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/vxlen', substr( $data, (int) $h['offset'] + 4, 26 ) );
		$raw  = substr( $data, (int) $h['offset'] + 30 + (int) $l['nlen'] + (int) $l['xlen'], (int) $h['csize'] );
		if ( 0 === (int) $h['method'] ) {
			$body = $raw;
		} elseif ( 8 === (int) $h['method'] ) {
			$body = @gzinflate( $raw );
		} else {
			return false;
		}
		if ( false === $body || strlen( $body ) !== (int) $h['usize'] || crc32( $body ) !== (int) $h['crc'] ) {
			return false;
		}
		$files[ $name ] = $body;
	}
	return $files;
}

/* Writes a zip with stored entries: name => content. Used by the PclZip stand-in only. */
function b02_zip_write( $path, $entries ) {
	$local   = '';
	$central = '';
	foreach ( $entries as $name => $content ) {
		$crc = crc32( $content );
		$len = strlen( $content );
		$nl  = strlen( $name );
		$off = strlen( $local );
		// Local header: signature, version, flags, method, time, date, crc, sizes, name length, extra length.
		$local   .= pack( 'V' . 'vvvvv' . 'VVV' . 'vv', 0x04034b50, 20, 0, 0, 0, 0x21, $crc, $len, $len, $nl, 0 ) . $name . $content;
		// Central header: signature, made by, needed, flags, method, time, date, crc, sizes, name, extra, comment, disk, attributes, offset.
		$central .= pack( 'V' . 'vvvvvv' . 'VVV' . 'vvvvv' . 'VV', 0x02014b50, 20, 20, 0, 0, 0, 0x21, $crc, $len, $len, $nl, 0, 0, 0, 0, 0, $off ) . $name;
	}
	$count = count( $entries );
	// End of central directory: signature, disk numbers, entry counts, sizes, offset, comment length.
	file_put_contents( $path, $local . $central . pack( 'V' . 'vvvv' . 'VV' . 'v', 0x06054b50, 0, 0, $count, $count, strlen( $central ), strlen( $local ), 0 ) );
}

function b02_same_set( $a, $b ) {
	$a = array_values( (array) $a );
	$b = array_values( (array) $b );
	sort( $a );
	sort( $b );
	return $a === $b;
}

/* ---------- Setup ---------- */

b02_reset();
load_module( 'backup-files' );
need( 'modules/backup/class-wpcmcp-backup.php' );
check( 'both abilities are registered', wp_has_ability( WPT_PREFIX . 'backup-files-create' ) && wp_has_ability( WPT_PREFIX . 'backup-prune' ) );
manifest_check( 'backup-files' );

/* ---------- Test case 1: symlink to a folder outside the site ---------- */

b02_reset();
$outside = B02_OUTSIDE . '/etc-like';
b02_write( $outside . '/secret.txt', 'outside secret' );
$linked = WP_PLUGIN_DIR . '/evil';
$made   = b02_link( $linked, $outside );
check( 'symlink: test setup has a link to a folder outside the site', $made && is_file( $linked . '/secret.txt' ) );
$r = b02_create( array( 'confirm' => true, 'parts' => array( 'plugins', 'uploads' ) ) );
check( 'symlink: the backup finishes', is_array( $r ) && 'verified' === $r['status'], $r );
$names = b02_names( is_array( $r ) ? $r['id'] : '' );
check( 'symlink: the target is not archived', ! b02_any( $names, 'secret.txt' ) && ! b02_any( $names, 'evil/' ), $names );
check( 'symlink: the regular plugin file is archived', in_array( 'plugins/demo/demo.php', $names, true ), $names );
check( 'symlink: the link is listed as skipped', is_array( $r ) && b02_listed( $r['skipped'], 'plugins/evil', array( 'symlink', 'outside_site' ) ), is_array( $r ) ? $r['skipped'] : $r );
check( 'symlink: the cache folder is listed as skipped', is_array( $r ) && b02_listed( $r['skipped'], 'uploads/cache', array( 'cache' ) ), is_array( $r ) ? $r['skipped'] : $r );
check( 'symlink: the backup folder is not archived and is listed as skipped', is_array( $r ) && ! b02_any( $names, 'wpcmcp-backups-' ) && b02_listed( $r['skipped'], 'uploads/' . B02_FOLDER, array( 'backup_folder' ) ), is_array( $r ) ? $r['skipped'] : $r );
check( 'symlink: archive names are relative, with no parent reference', b02_safe_names( $names ), $names );

/* ---------- Test case 2: file changed while it is read ---------- */

b02_reset();
$GLOBALS['b02_changed_once'] = false;
add_filter( 'wpcmcp_backup_files_before_read', static function ( $value, $paths ) {
	foreach ( $paths as $path ) {
		if ( 'readme.txt' === basename( $path ) && ! $GLOBALS['b02_changed_once'] ) {
			$GLOBALS['b02_changed_once'] = true;
			file_put_contents( $path, "readme version two, written while the backup reads it\n" );
		}
	}
	return $value;
}, 10, 2 );
$r = b02_create( array( 'confirm' => true, 'parts' => array( 'plugins' ) ) );
check( 'changed: the test changed the file while the archive was written', $GLOBALS['b02_changed_once'] );
check( 'changed: the backup finishes', is_array( $r ) && 'verified' === $r['status'], $r );
check( 'changed: the file is flagged', is_array( $r ) && b02_listed( $r['changed'], 'plugins/demo/readme.txt', array( 'changed_while_reading' ) ), is_array( $r ) ? $r['changed'] : $r );
check( 'changed: the backup is not complete and counts the change', is_array( $r ) && false === $r['complete'] && $r['changed_total'] >= 1, $r );
b02_filters_clear();

/* ---------- Test case 3: keep 2 of 5, the newest verified backup survives ---------- */

b02_reset();
unset( $GLOBALS['wps']['options']['wpcmcp_backup_index'], $GLOBALS['wps']['options'][ 'wpcmcp_backup_job_' . str_repeat( 'd', 24 ) ] );
$ids = array();
for ( $n = 1; $n <= 5; $n++ ) {
	$ids[ $n ] = b02_db_backup( str_repeat( (string) $n, 24 ), $n >= 4 ? 'failed' : 'verified' );
}
$dry = b02_prune( array( 'keep' => 2, 'dry_run' => true ) );
check( 'retention: dry run deletes the two oldest and keeps the newest verified one', is_array( $dry ) && b02_same_set( $dry['deleted'], array( $ids[1], $ids[2] ) ) && ( $dry['protected_verified'] ?? '' ) === $ids[3] && b02_same_set( $dry['kept'], array( $ids[3], $ids[4], $ids[5] ) ), $dry );
check( 'retention: dry run deletes nothing', is_dir( b02_dir( $ids[1] ) ) && is_dir( b02_dir( $ids[2] ) ) );
$no_confirm = b02_prune( array( 'keep' => 2, 'expected_state_hash' => is_array( $dry ) ? $dry['state_hash'] : '' ) );
check( 'retention: without confirm nothing is deleted', 'wpcmcp_confirmation_required' === code( $no_confirm ) && is_dir( b02_dir( $ids[1] ) ), $no_confirm );
$stale = b02_prune( array( 'keep' => 2, 'confirm' => true, 'expected_state_hash' => str_repeat( '0', 64 ) ) );
check( 'retention: a stale state hash is refused and deletes nothing', 'wpcmcp_edit_conflict' === code( $stale ) && is_dir( b02_dir( $ids[2] ) ), $stale );
$done = b02_prune( array( 'keep' => 2, 'confirm' => true, 'expected_state_hash' => is_array( $dry ) ? $dry['state_hash'] : '' ) );
check( 'retention: the confirmed prune runs', is_array( $done ) && true === $done['applied'], $done );
check( 'retention: backups 1 and 2 are deleted, with their records', ! is_dir( b02_dir( $ids[1] ) ) && ! is_dir( b02_dir( $ids[2] ) ) && null === b02_db_job( $ids[1] ) && null === b02_db_job( $ids[2] ) );
check( 'retention: the newest verified backup survives and still verifies', is_dir( b02_dir( $ids[3] ) ) && true === WPCMCP_Backup::verify( $ids[3] ) );
$index = get_option( 'wpcmcp_backup_index', array() );
check( 'retention: the index keeps the survivors and drops the deleted ones', in_array( $ids[3], $index, true ) && in_array( $ids[4], $index, true ) && in_array( $ids[5], $index, true ) && ! in_array( $ids[1], $index, true ) && ! in_array( $ids[2], $index, true ), $index );

/* ---------- Test case 4: no zip extension, so the PclZip path is used ---------- */

b02_reset();
add_filter( 'wpcmcp_backup_files_engine', static function () { return 'pclzip'; } );
$r = b02_create( array( 'confirm' => true, 'parts' => array( 'plugins', 'mu-plugins' ) ) );
check( 'pclzip: the backup is verified with PclZip', is_array( $r ) && 'verified' === $r['status'] && 'pclzip' === $r['engine'], $r );
$names = b02_names( is_array( $r ) ? $r['id'] : '' );
check( 'pclzip: entries are named by part and relative to it', in_array( 'plugins/demo/demo.php', $names, true ) && in_array( 'mu-plugins/mu-loader.php', $names, true ), $names );
check( 'pclzip: every archive reads back', count( $names ) > 0 && ! b02_any( $names, 'unreadable' ), $names );
check( 'pclzip: the manifest verifies', is_array( $r ) && true === WPCMCP_Backup_Files::verify( $r['id'] ) );
b02_filters_clear();
$probe = b02_create( array( 'dry_run' => true, 'parts' => array( 'plugins' ) ) );
$want  = class_exists( 'ZipArchive' ) ? 'zip' : 'pclzip';
check( 'pclzip: the engine chosen without a filter is zip when ZipArchive exists, otherwise PclZip', is_array( $probe ) && $want === $probe['engine'], $probe );

/* ---------- Test case 5: a file over 2 GB is reported, not cut ---------- */

b02_reset();
add_filter( 'wpcmcp_backup_files_size', static function ( $size, $path ) {
	if ( 'readme.txt' === basename( $path ) ) {
		return 2147483649; // 2 GB + 1 byte, as the size of the real file.
	}
	if ( 'pic.jpg' === basename( $path ) ) {
		return 2147483648; // Exactly 2 GB is not over the limit.
	}
	return $size;
}, 10, 2 );
$r     = b02_create( array( 'confirm' => true, 'parts' => array( 'plugins', 'uploads' ) ) );
$names = b02_names( is_array( $r ) ? $r['id'] : '' );
check( 'too large: the file over 2 GB is listed as skipped', is_array( $r ) && b02_listed( $r['skipped'], 'plugins/demo/readme.txt', array( 'too_large' ) ), is_array( $r ) ? $r['skipped'] : $r );
check( 'too large: no part of that file is in an archive', ! in_array( 'plugins/demo/readme.txt', $names, true ) && ! b02_any( $names, 'readme' ), $names );
check( 'too large: the backup is not complete and counts it', is_array( $r ) && false === $r['complete'] && 1 === $r['too_large_total'], $r );
check( 'too large: a file of exactly 2 GB is still archived', in_array( 'uploads/2026/01/pic.jpg', $names, true ), $names );
b02_filters_clear();

/* ---------- More cases: entry names, capability, confirmation, dry run ---------- */

b02_reset();
check( 'names: a relative path becomes a part-prefixed entry name', 'plugins/demo/demo.php' === WPCMCP_Backup_Files::entry_name( 'plugins', 'demo/demo.php' ) );
foreach ( array( '../x.php', 'a/../../x.php', '/etc/passwd', 'a\\b.php', "a\0b.php", './x.php', '', 'a//b.php' ) as $bad ) {
	check( 'names: refused ' . json_encode( $bad ), is_wp_error( WPCMCP_Backup_Files::entry_name( 'plugins', $bad ) ) );
}
check( 'names: a part that is not on the list is refused', is_wp_error( WPCMCP_Backup_Files::entry_name( '../etc', 'x.php' ) ) );

b02_reset();
$GLOBALS['wps']['denied'] = array( 'wpcmcp_manage_backups' );
check( 'capability: the static method refuses without wpcmcp_manage_backups', 'wpcmcp_forbidden' === code( WPCMCP_Backup_Files::create( array( 'confirm' => true, 'parts' => array( 'plugins' ) ) ) ) );
check( 'capability: the ability refuses without wpcmcp_manage_backups', 'ability_invalid_permissions' === code( b02_create( array( 'confirm' => true, 'parts' => array( 'plugins' ) ) ) ) );
check( 'capability: the prune ability refuses too', 'ability_invalid_permissions' === code( b02_prune( array( 'keep' => 2, 'dry_run' => true ) ) ) );
$GLOBALS['wps']['denied'] = array();

b02_reset();
$no_confirm = b02_create( array( 'parts' => array( 'plugins' ) ) );
check( 'confirm: a write without confirm is refused', 'wpcmcp_confirmation_required' === code( $no_confirm ), $no_confirm );
$d = b02_create( array( 'dry_run' => true, 'parts' => array( 'plugins', 'uploads' ) ) );
check( 'dry run: reports the work and writes nothing', is_array( $d ) && true === $d['dry_run'] && 'dry_run' === $d['status'] && $d['files_total'] > 0 && $d['bytes_total'] > 0, $d );
check( 'dry run: no job, no archive', null === b02_job( str_repeat( 'd', 24 ) ) && array() === glob( B02_UPLOADS . '/' . B02_FOLDER . '/*/*.zip' ) );

b02_reset();
unset( $GLOBALS['wps']['options']['wpcmcp_backup_folder'] );
$r = b02_create( array( 'confirm' => true, 'parts' => array( 'plugins' ) ) );
check( 'folder: refused when no database backup has created the protected folder', 'wpcmcp_files_backup_folder_missing' === code( $r ) && array() === glob( B02_UPLOADS . '/' . B02_FOLDER . '/*/*.zip' ), $r );

/* ---------- HTTP check of the folder, as backup-create does ---------- */

b02_reset();
$GLOBALS['b02_http'] = static function ( $url ) {
	$name = basename( (string) parse_url( $url, PHP_URL_PATH ) );
	$file = B02_UPLOADS . '/' . B02_FOLDER . '/' . $name;
	return is_file( $file ) ? array( 'response' => array( 'code' => 200 ), 'body' => (string) file_get_contents( $file ) ) : array( 'response' => array( 'code' => 404 ), 'body' => '' );
};
$r = b02_create( array( 'confirm' => true, 'parts' => array( 'plugins' ) ) );
check( 'http: a probe file that comes back is refused', 'wpcmcp_files_http_exposed' === code( $r ), $r );
check( 'http: the files in the backup folder are deleted, as backup-create does', ! is_file( B02_UPLOADS . '/' . B02_FOLDER . '/t-old.sql.gz' ) && array() === glob( B02_UPLOADS . '/' . B02_FOLDER . '/*/*.zip' ) );

b02_reset();
$GLOBALS['b02_http'] = static function () { return new WP_Error( 'http_request_failed', 'no connection' ); };
$r = b02_create( array( 'confirm' => true, 'parts' => array( 'plugins' ) ) );
check( 'http: a probe that cannot be made is refused, and nothing is deleted', 'wpcmcp_files_http_unchecked' === code( $r ) && is_file( B02_UPLOADS . '/' . B02_FOLDER . '/t-old.sql.gz' ), $r );
$GLOBALS['b02_http'] = static function () { return array( 'response' => array( 'code' => 500 ), 'body' => '' ); };
$r = b02_create( array( 'confirm' => true, 'parts' => array( 'plugins' ) ) );
check( 'http: a server error on the probe is refused too', 'wpcmcp_files_http_unchecked' === code( $r ), $r );

/* ---------- Steps: a backup can stop after one unit and be continued ---------- */

b02_reset();
$GLOBALS['b02_yields'] = 0;
add_filter( 'wpcmcp_backup_files_should_yield', static function ( $yield ) {
	$GLOBALS['b02_yields']++;
	return 1 === $GLOBALS['b02_yields'];
}, 10, 3 );
$parts = array( 'plugins', 'themes', 'mu-plugins', 'uploads', 'config' );
$first = b02_create( array( 'confirm' => true, 'parts' => $parts ) );
check( 'resume: the first call stops after one unit, still running', is_array( $first ) && 'running' === $first['status'], $first );
check( 'resume: cron is asked to continue the backup', is_array( $first ) && b02_cron_has( 'wpcmcp_backup_files_continue', $first['id'] ), $GLOBALS['b02_cron'] );
b02_filters_clear();
$second = b02_create( array( 'confirm' => true, 'id' => is_array( $first ) ? $first['id'] : '' ) );
check( 'resume: the next call finishes the backup', is_array( $second ) && 'verified' === $second['status'], $second );
check( 'resume: cron is no longer asked to continue it', is_array( $first ) && ! b02_cron_has( 'wpcmcp_backup_files_continue', $first['id'] ) );
$resumed = is_array( $first ) ? b02_names( $first['id'] ) : array();
$ref_id  = b02_db_backup( str_repeat( 'e', 24 ) );
$ref     = b02_create( array( 'confirm' => true, 'parts' => $parts ) );
$whole   = is_array( $ref ) ? b02_names( $ref['id'] ) : array();
check( 'resume: the same entries as a backup that was not interrupted', $resumed === $whole && count( $resumed ) > 0, array( $resumed, $whole ) );
check( 'resume: no entry is archived twice', count( $resumed ) === count( array_unique( $resumed ) ), $resumed );
check( 'resume: every part is present', in_array( 'config/wp-config.php', $resumed, true ) && in_array( 'themes/theme1/style.css', $resumed, true ) && in_array( 'mu-plugins/mu-loader.php', $resumed, true ) && in_array( 'uploads/2026/01/pic.jpg', $resumed, true ), $resumed );

/* ---------- Verify, and a changed archive ---------- */

b02_reset();
$r = b02_create( array( 'confirm' => true, 'parts' => array( 'plugins', 'config' ) ) );
check( 'verify: a finished backup verifies', is_array( $r ) && true === WPCMCP_Backup_Files::verify( $r['id'] ), $r );
$manifest = is_array( $r ) && is_file( b02_dir( $r['id'] ) . '/manifest.json' ) ? json_decode( (string) file_get_contents( b02_dir( $r['id'] ) . '/manifest.json' ), true ) : null;
check( 'verify: the manifest lists the archives, the skipped items and the completeness', is_array( $manifest ) && isset( $manifest['files']['archives'], $manifest['files']['skipped'], $manifest['files']['complete'], $manifest['files']['engine'] ) && count( $manifest['files']['archives'] ) >= 1, $manifest );
if ( is_array( $r ) ) {
	$zips = glob( b02_dir( $r['id'] ) . '/*.zip' );
	file_put_contents( $zips[0], 'x', FILE_APPEND );
	check( 'verify: an archive that changed after it was written is refused', is_wp_error( WPCMCP_Backup_Files::verify( $r['id'] ) ), WPCMCP_Backup_Files::verify( $r['id'] ) );
}

/* ---------- Review: one backup, one manifest ---------- */

b02_reset();
$db = str_repeat( 'd', 24 );
$r  = b02_create( array( 'confirm' => true, 'parts' => array( 'plugins', 'config' ) ) );
check( 'same manifest: the files are added to the newest verified database backup', is_array( $r ) && $db === $r['id'] && 'verified' === $r['status'], $r );
$m = b02_manifest( $db );
check( 'same manifest: it holds the tables and the files', isset( $m['tables']['wp_options'], $m['files']['archives'][0]['sha256'] ), $m );
check( 'same manifest: the database backup still verifies', true === WPCMCP_Backup::verify( $db ) && $db === ( WPCMCP_Backup::latest_verified( 900 )['id'] ?? '' ), WPCMCP_Backup::verify( $db ) );
check( 'same manifest: a second set of files is refused', 'wpcmcp_files_already_added' === code( b02_create( array( 'confirm' => true ) ) ) && true === WPCMCP_Backup_Files::verify( $db ) );
check( 'same manifest: an unknown backup is refused', 'wpcmcp_files_not_found' === code( b02_create( array( 'confirm' => true, 'id' => str_repeat( '9', 24 ) ) ) ) );
if ( '\\' !== DIRECTORY_SEPARATOR ) {
	foreach ( glob( b02_dir( $db ) . '/*.zip' ) as $zip ) {
		check( 'archive: other accounts cannot read it', 0600 === ( fileperms( $zip ) & 0777 ) );
	}
}

b02_reset();
$before = file_get_contents( b02_dir( $db ) . '/manifest.json' );
add_filter( 'wpcmcp_backup_files_force_write_error', static function () { return true; } );
$r = b02_create( array( 'confirm' => true, 'parts' => array( 'plugins' ) ) );
b02_filters_clear();
check( 'failure: the database backup is untouched and still verifies', 'wpcmcp_files_write_failed' === code( $r ) && $before === file_get_contents( b02_dir( $db ) . '/manifest.json' ) && true === WPCMCP_Backup::verify( $db ), $r );
check( 'failure: nothing of the file backup is left', array( 'manifest.json', 't-' . str_repeat( 'b', 16 ) . '.sql.gz' ) === array_values( array_diff( scandir( b02_dir( $db ) ), array( '.', '..' ) ) ), scandir( b02_dir( $db ) ) );
$r = b02_create( array( 'confirm' => true, 'parts' => array( 'plugins' ) ) );
check( 'failure: the files can be added again', is_array( $r ) && 'verified' === $r['status'], $r );

// Killed after the manifest was replaced and before the database job got its new hash.
$fjob = b02_job( $db );
$fjob['status'] = 'running';
$GLOBALS['wps']['options'][ 'wpcmcp_files_job_' . $db ] = $fjob;
$djob = b02_db_job( $db );
$djob['manifest_sha256'] = hash( 'sha256', $before );
$GLOBALS['wps']['options'][ 'wpcmcp_backup_job_' . $db ] = $djob;
WPCMCP_Backup_Files::cron_continue( $db );
check( 'killed in the last step: cron repairs the backup', 'verified' === b02_job( $db )['status'] && true === WPCMCP_Backup::verify( $db ) && true === WPCMCP_Backup_Files::verify( $db ), b02_job( $db ) );

// Killed there twice: the second time after the newer hash was saved and before the newer manifest was written.
$fjob           = b02_job( $db );
$fjob['status'] = 'running';
$GLOBALS['wps']['options'][ 'wpcmcp_files_job_' . $db ] = $fjob;
$GLOBALS['wps']['options'][ 'wpcmcp_backup_job_' . $db ] = $djob;
add_filter( 'wpcmcp_backup_files_force_manifest_kill', static function () { throw new RuntimeException( 'killed' ); } );
try {
	WPCMCP_Backup_Files::cron_continue( $db );
	check( 'killed twice: test setup', false );
} catch ( RuntimeException $e ) {
	check( 'killed twice: the database backup still verifies', true === WPCMCP_Backup::verify( $db ), WPCMCP_Backup::verify( $db ) );
}
remove_all_filters( 'wpcmcp_backup_files_force_manifest_kill' );
WPCMCP_Backup_Files::cron_continue( $db );
check( 'killed twice: cron finishes the backup', 'verified' === b02_job( $db )['status'] && true === WPCMCP_Backup_Files::verify( $db ), b02_job( $db ) );

/* ---------- Review: nothing is left out in silence ---------- */

b02_reset();
b02_write( WP_PLUGIN_DIR . '/demo/src/Cache/Store.php', '<?php // code' );
b02_write( B02_UPLOADS . '/2026/photo..jpg', 'dots' );
b02_write( B02_UPLOADS . '/wpcmcp-backups-' . str_repeat( 'a', 32 ) . '/t-older.sql.gz', 'older dump' );
$r     = b02_create( array( 'confirm' => true, 'parts' => array( 'plugins', 'uploads' ) ) );
$names = b02_names( $db );
check( 'cache: a source folder named Cache in a plugin is archived', in_array( 'plugins/demo/src/Cache/Store.php', $names, true ), $names );
check( 'names: a file name with two dots is archived', in_array( 'uploads/2026/photo..jpg', $names, true ) && true === $r['complete'], $names );
check( 'backup folder: one that is no longer in use is skipped too', ! b02_any( $names, 't-older' ), $names );

// The site is reached through a link, as on hosts where /home is one.
b02_reset();
rename( B02_BASE . '/site', B02_BASE . '/real-site' );
check( 'linked parent: test setup', b02_link( B02_BASE . '/site', B02_BASE . '/real-site' ) );
$r     = b02_create( array( 'confirm' => true ) );
$names = b02_names( $db );
check( 'linked parent: every part is archived', in_array( 'plugins/demo/demo.php', $names, true ) && in_array( 'config/wp-config.php', $names, true ) && in_array( 'uploads/2026/01/pic.jpg', $names, true ), array( $names, $r ) );

b02_reset();
b02_rrmdir( WP_PLUGIN_DIR );
b02_write( B02_OUTSIDE . '/plugins/secret.txt', 'outside' );
b02_link( WP_PLUGIN_DIR, B02_OUTSIDE . '/plugins' );
unlink( ABSPATH . 'wp-config.php' );
$r = b02_create( array( 'confirm' => true, 'parts' => array( 'plugins', 'config' ) ) );
check( 'linked part: a part that leaves the site is listed, and the backup is not complete', is_array( $r ) && false === $r['complete'] && b02_listed( $r['skipped'], 'plugins', array( 'outside_site' ) ) && ! b02_any( b02_names( $db ), 'secret' ), $r );
check( 'missing part: wp-config.php that is not there is listed', is_array( $r ) && b02_listed( $r['skipped'], 'config', array( 'missing' ) ), $r );

// wp-config.php one level above WordPress, by the rule of wp-load.php. A real WordPress folder always has wp-settings.php.
$above = dirname( ABSPATH ) . '/wp-config.php';
b02_reset();
b02_write( ABSPATH . 'wp-settings.php', '<?php' );
rename( ABSPATH . 'wp-config.php', $above );
$r = b02_create( array( 'confirm' => true ) );
check( 'config above WordPress: it is archived and the backup is complete', is_array( $r ) && true === $r['complete'] && in_array( 'config/wp-config.php', b02_names( $db ), true ), $r );
b02_reset();
b02_write( ABSPATH . 'wp-settings.php', '<?php' );
b02_write( $above, '<?php // above' );
$r = b02_create( array( 'confirm' => true, 'parts' => array( 'config' ) ) );
$m = json_decode( (string) @file_get_contents( b02_dir( $db ) . '/unit-0001.json' ), true );
check( 'config above WordPress: the one beside WordPress goes first', is_array( $r ) && filesize( ABSPATH . 'wp-config.php' ) === ( $m['entries'][0]['bytes'] ?? 0 ), $m );
b02_reset();
b02_write( ABSPATH . 'wp-settings.php', '<?php' );
unlink( ABSPATH . 'wp-config.php' );
b02_write( $above, '<?php // of another WordPress' );
b02_write( dirname( ABSPATH ) . '/wp-settings.php', '<?php' );
$r = b02_create( array( 'confirm' => true, 'parts' => array( 'config' ) ) );
check( 'config above WordPress: the one of another WordPress there is not taken', is_array( $r ) && false === $r['complete'] && b02_listed( $r['skipped'], 'config', array( 'missing' ) ) && ! b02_any( b02_names( $db ), 'wp-config' ), $r );
@unlink( $above );
@unlink( dirname( ABSPATH ) . '/wp-settings.php' );

/* ---------- Review: a step that is always killed does not repeat for ever ---------- */

foreach ( array( 1, 3 ) as $attempts ) {
	b02_reset();
	b02_write( WP_CONTENT_DIR . '/themes/theme1/a.css', 'first' );
	add_filter( 'wpcmcp_backup_files_should_yield', static function () { return true; } );
	b02_create( array( 'confirm' => true, 'parts' => array( 'themes', 'plugins' ) ) );
	$fjob = b02_job( $db );
	$fjob['attempts'] = $attempts;
	$GLOBALS['wps']['options'][ 'wpcmcp_files_job_' . $db ] = $fjob;
	WPCMCP_Backup_Files::cron_continue( $db );
	$unit = json_decode( (string) @file_get_contents( b02_dir( $db ) . '/unit-0002.json' ), true );
	b02_filters_clear();
	if ( 1 === $attempts ) {
		check( 'killed once: the next archive has one file', is_array( $unit ) && array( 'themes/theme1/a.css' ) === array_column( $unit['entries'], 'name' ), $unit );
	} else {
		check( 'killed three times: the file is listed and passed over', is_array( $unit ) && array() === $unit['entries'] && b02_listed( $unit['skipped'], 'themes/theme1/a.css', array( 'timed_out' ) ), $unit );
		$r = b02_create( array( 'confirm' => true, 'id' => $db ) );
		check( 'killed three times: the rest is archived and the backup is not complete', is_array( $r ) && 'verified' === $r['status'] && false === $r['complete'] && in_array( 'themes/theme1/style.css', b02_names( $db ), true ), $r );
	}
}
b02_reset();
add_filter( 'wpcmcp_backup_files_should_yield', static function () { return true; } );
b02_create( array( 'confirm' => true, 'parts' => array( 'themes', 'plugins' ) ) );
b02_filters_clear();
$fjob = b02_job( $db );
$fjob['starts'] = 10;
$GLOBALS['wps']['options'][ 'wpcmcp_files_job_' . $db ] = $fjob;
WPCMCP_Backup_Files::cron_continue( $db );
check( 'no progress in ten steps: the file backup fails and the database backup stays', 'failed' === b02_job( $db )['status'] && true === WPCMCP_Backup::verify( $db ), b02_job( $db ) );

/* ---------- Review: retention ---------- */

b02_reset();
b02_create( array( 'confirm' => true, 'parts' => array( 'plugins' ) ) );
$newer = array( b02_db_backup( str_repeat( '1', 24 ) ), b02_db_backup( str_repeat( '2', 24 ) ), b02_db_backup( str_repeat( '3', 24 ) ) );
$plan  = b02_prune( array( 'keep' => 1, 'dry_run' => true ) );
check( 'retention: the newest backup with files is kept as well', is_array( $plan ) && b02_same_set( $plan['kept'], array( $db, $newer[2] ) ) && b02_same_set( $plan['deleted'], array( $newer[0], $newer[1] ) ), $plan );
// backup-create lists only its newest 50 backups. The files of the others are still on the disk.
$index = $GLOBALS['wps']['options']['wpcmcp_backup_index'];
$GLOBALS['wps']['options']['wpcmcp_backup_index'] = array_values( array_diff( $index, array( $newer[0] ) ) );
$unlisted = b02_prune( array( 'keep' => 1, 'dry_run' => true ) );
check( 'retention: a backup that dropped out of the list is deleted too', is_array( $unlisted ) && in_array( $newer[0], $unlisted['deleted'], true ), $unlisted );
$GLOBALS['wps']['options']['wpcmcp_backup_index'] = $index;
// The files of the newest one are gone, so it is not the newest verified backup any more.
b02_rrmdir( b02_dir( $newer[2] ) );
$plan = b02_prune( array( 'keep' => 1, 'dry_run' => true ) );
check( 'retention: a backup whose files are gone does not count as the newest verified one', is_array( $plan ) && in_array( $newer[1], $plan['kept'], true ) && $newer[1] === $plan['protected_verified'], $plan );
$busy = fopen( B02_UPLOADS . '/' . B02_FOLDER . '/backup.lock', 'c' );
flock( $busy, LOCK_EX );
$r = b02_prune( array( 'keep' => 1, 'confirm' => true, 'expected_state_hash' => $plan['state_hash'] ) );
fclose( $busy );
check( 'retention: nothing is deleted while a backup step runs', is_wp_error( $r ) && is_dir( b02_dir( $newer[0] ) ), $r );
// A link in a backup folder is removed, not followed.
b02_write( B02_OUTSIDE . '/keep.txt', 'keep' );
b02_link( b02_dir( $newer[0] ) . '/link', B02_OUTSIDE );
$r = b02_prune( array( 'keep' => 1, 'confirm' => true, 'expected_state_hash' => $plan['state_hash'] ) );
check( 'retention: deleting does not follow a link', is_array( $r ) && ! is_dir( b02_dir( $newer[0] ) ) && is_file( B02_OUTSIDE . '/keep.txt' ), $r );
$GLOBALS['wps']['options'][ 'wpcmcp_backup_job_' . $db ]['storage_type'] = 'external';
$plan = b02_prune( array( 'keep' => 1, 'dry_run' => true ) );
check( 'retention: a backup in another storage folder is left alone', is_array( $plan ) && ! in_array( $db, $plan['deleted'], true ) && ! in_array( $db, $plan['kept'], true ), $plan );

/* ---------- Static rules for the module file, which verify.sh does not scan because it is exempt ---------- */

$module_src = (string) file_get_contents( WPT_PLUGIN . '/modules/backup-files/class-wpcmcp-backup-files.php' );
check( 'static: no eval, exec, shell_exec, system or passthru call', 0 === preg_match( '/\b(eval|shell_exec|exec|passthru|system)\s*\(/', $module_src ) );
check( 'static: no direct SQL write through $wpdb', 0 === preg_match( '/\$wpdb->(query|insert|update|delete)\s*\(/', $module_src ) );
check( 'static: no Elementor data write', 0 === preg_match( '/update_post_meta\s*\([^,]+,[[:space:]]*[\'"_]_elementor_data/', $module_src ) );
$exempt = (string) file_get_contents( dirname( __DIR__ ) . '/verify.d/exempt/backup-files.txt' );
check( 'static: the file is exempt from the write scan, with a reason', 1 === preg_match( '#^wp-control-mcp/modules/backup-files/class-wpcmcp-backup-files\.php\s+\S#m', $exempt ) );

/* ---------- The zip-engine pass in the child process ---------- */

if ( null !== $b02_child_status ) {
	check( 'zip engine: the same checks pass with the zip extension loaded', 0 === $b02_child_status, $b02_child_status );
}

finish();
