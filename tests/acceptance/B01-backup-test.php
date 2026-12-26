<?php
/**
 * Acceptance tests for B01: Database backup.
 *
 * Uses an in-memory $wpdb stub and temp directories on disk.
 * Proves plugin logic only; does not prove behaviour on real WordPress/MySQL.
 */
require_once dirname( __DIR__ ) . '/lib/harness.php';

if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir() {
		$base = isset( $GLOBALS['b01_uploads'] ) ? $GLOBALS['b01_uploads'] : sys_get_temp_dir() . '/wpcmcp-b01-missing';
		return array(
			'path'    => $base,
			'url'     => 'https://example.test/wp-content/uploads',
			'subdir'  => '',
			'basedir' => $base,
			'baseurl' => 'https://example.test/wp-content/uploads',
			'error'   => ! empty( $GLOBALS['b01_upload_error'] ) ? $GLOBALS['b01_upload_error'] : false,
		);
	}
}
if ( ! function_exists( 'wp_mkdir_p' ) ) {
	function wp_mkdir_p( $target ) {
		if ( is_dir( $target ) ) {
			return true;
		}
		return @mkdir( $target, 0700, true );
	}
}
if ( ! function_exists( 'wp_schedule_single_event' ) ) {
	function wp_schedule_single_event( $timestamp, $hook, $args = array() ) {
		$GLOBALS['b01_cron'][] = array(
			'timestamp' => $timestamp,
			'hook'      => $hook,
			'args'      => $args,
		);
		return true;
	}
}
if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		$GLOBALS['b01_http_calls'][] = $url;
		if ( isset( $GLOBALS['b01_http_response'] ) ) {
			return is_callable( $GLOBALS['b01_http_response'] ) ? call_user_func( $GLOBALS['b01_http_response'], $url, $args ) : $GLOBALS['b01_http_response'];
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
		return 'version' === $show ? '6.9' : 'Test Site';
	}
}
if ( ! function_exists( 'wp_delete_file' ) ) {
	function wp_delete_file( $file ) {
		if ( is_string( $file ) && is_file( $file ) ) {
			@unlink( $file );
		}
	}
}

/**
 * Minimal in-memory $wpdb stub for backup SQL generation and chunked reading.
 */
class B01_Fake_WPDB {
	public $prefix = 'wp_';
	public $tables = array();
	public $on_select = null;
	public $queries = array();

	public function esc_like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$i = 0;
		return preg_replace_callback(
			'/%[sd]/',
			static function ( $m ) use ( &$i, $args ) {
				$val = isset( $args[ $i ] ) ? $args[ $i ] : '';
				$i++;
				if ( '%d' === $m[0] ) {
					return (string) (int) $val;
				}
				return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), (string) $val ) . "'";
			},
			$query
		);
	}

	public function db_version() {
		return '8.0.36';
	}

	public function get_col( $query ) {
		$this->queries[] = $query;
		if ( preg_match( "/^SHOW TABLES LIKE '(.+)'$/", $query, $m ) ) {
			$like   = stripslashes( $m[1] );
			$prefix = strtr( rtrim( $like, '%' ), array( '\\\\' => '\\', '\\_' => '_', '\\%' => '%' ) );
			$out    = array();
			foreach ( array_keys( $this->tables ) as $name ) {
				if ( 0 === strpos( $name, $prefix ) ) {
					$out[] = $name;
				}
			}
			sort( $out );
			return $out;
		}
		return array();
	}

	public function get_row( $query, $output = 'OBJECT' ) {
		$this->queries[] = $query;
		if ( preg_match( '/^SHOW CREATE TABLE `([^`]+)`$/', $query, $m ) && isset( $this->tables[ $m[1] ] ) ) {
			$row = array(
				'Table'        => $m[1],
				'Create Table' => $this->tables[ $m[1] ]['create'],
			);
			return 'ARRAY_A' === $output ? $row : (object) $row;
		}
		return null;
	}

	public function get_var( $query ) {
		$this->queries[] = $query;
		if ( preg_match( '/^SELECT COUNT\(\*\) FROM `([^`]+)`$/', $query, $m ) && isset( $this->tables[ $m[1] ] ) ) {
			return (string) count( $this->tables[ $m[1] ]['rows'] );
		}
		return null;
	}

	public function get_results( $query, $output = 'OBJECT' ) {
		$this->queries[] = $query;
		if ( preg_match( "/^SHOW TABLE STATUS LIKE '(.+)'$/", $query, $m ) ) {
			$like   = stripslashes( $m[1] );
			$prefix = strtr( rtrim( $like, '%' ), array( '\\\\' => '\\', '\\_' => '_', '\\%' => '%' ) );
			$out    = array();
			foreach ( $this->tables as $name => $t ) {
				if ( 0 === strpos( $name, $prefix ) ) {
					$out[] = array(
						'Name'         => $name,
						'Engine'       => isset( $t['engine'] ) ? $t['engine'] : 'InnoDB',
						'Data_length'  => isset( $t['data_length'] ) ? $t['data_length'] : 1024,
						'Index_length' => isset( $t['index_length'] ) ? $t['index_length'] : 0,
						'Rows'         => count( $t['rows'] ),
					);
				}
			}
			return 'ARRAY_A' === $output ? $out : array_map( static function ( $r ) { return (object) $r; }, $out );
		}
		if ( preg_match( '/^SHOW FULL COLUMNS FROM `([^`]+)`$/', $query, $m ) && isset( $this->tables[ $m[1] ] ) ) {
			$cols = $this->tables[ $m[1] ]['columns'];
			return 'ARRAY_A' === $output ? $cols : array_map( static function ( $r ) { return (object) $r; }, $cols );
		}
		if ( preg_match( '/^SELECT \* FROM `([^`]+)`(?: WHERE `([^`]+)` > (.+?))?(?: ORDER BY `([^`]+)` ASC)? LIMIT (\d+)(?: OFFSET (\d+))?$/', $query, $m ) ) {
			$name = $m[1];
			if ( ! isset( $this->tables[ $name ] ) ) {
				return array();
			}
			$rows   = $this->tables[ $name ]['rows'];
			$pk     = $m[2];
			$after  = $m[3];
			$order  = $m[4];
			$limit  = (int) $m[5];
			$offset = isset( $m[6] ) && '' !== $m[6] ? (int) $m[6] : 0;

			if ( is_callable( $this->on_select ) ) {
				call_user_func( $this->on_select, $name, $this );
				$rows = $this->tables[ $name ]['rows'];
			}

			if ( '' !== $order ) {
				usort(
					$rows,
					static function ( $a, $b ) use ( $order ) {
						$va = $a[ $order ];
						$vb = $b[ $order ];
						if ( is_numeric( $va ) && is_numeric( $vb ) ) {
							return $va - $vb;
						}
						return strcmp( (string) $va, (string) $vb );
					}
				);
			}
			if ( '' !== $pk ) {
				$cmp = trim( $after, "'" );
				$rows = array_values(
					array_filter(
						$rows,
						static function ( $r ) use ( $pk, $cmp, $after ) {
							if ( "'" === $after[0] ) {
								return strcmp( (string) $r[ $pk ], $cmp ) > 0;
							}
							return $r[ $pk ] > (int) $cmp;
						}
					)
				);
			}
			$slice = array_slice( $rows, $offset, $limit );
			return 'ARRAY_A' === $output ? $slice : array_map( static function ( $r ) { return (object) $r; }, $slice );
		}
		return array();
	}
}

function b01_rmdir( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, RecursiveDirectoryIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $items as $item ) {
		$item->isDir() ? @rmdir( $item->getPathname() ) : @unlink( $item->getPathname() );
	}
	@rmdir( $dir );
}

function b01_find_backup_dir( $root ) {
	$dirs = array();
	foreach ( scandir( $root ) as $entry ) {
		if ( '.' === $entry[0] ) {
			continue;
		}
		$p = $root . '/' . $entry;
		if ( is_dir( $p ) && is_file( $p . '/manifest.json' ) ) {
			$dirs[] = $p;
		}
	}
	return $dirs ? $dirs[0] : '';
}

$b01_root = sys_get_temp_dir() . '/wpcmcp-b01-' . bin2hex( random_bytes( 6 ) );
$b01_uploads = $b01_root . '/uploads';
wp_mkdir_p( $b01_uploads );
$GLOBALS['b01_uploads'] = $b01_uploads;
$GLOBALS['b01_cron'] = array();
$GLOBALS['b01_http_calls'] = array();
$GLOBALS['b01_http_response'] = array( 'response' => array( 'code' => 403 ), 'body' => 'Forbidden' );

register_shutdown_function(
	static function () use ( $b01_root ) {
		b01_rmdir( $b01_root );
	}
);

load_module( 'backup' );
manifest_check( 'backup' );

// Capability must never be in service_caps.
check(
	'wpcmcp_manage_backups is never in service_caps',
	! in_array( 'wpcmcp_manage_backups', WPCMCP_Module_Registry::service_caps(), true ),
	WPCMCP_Module_Registry::service_caps()
);

$b01_bin = "\x00\x01\x02\xff\xfe\x1a\r\n'\"\\";
$b01_emoji = "Hello 🚀🔥 مرحبا 'quote' \\slash\\";
$b01_zero_date = '0000-00-00';

$GLOBALS['wpdb'] = new B01_Fake_WPDB();
$GLOBALS['wpdb']->tables = array(
	'wp_items' => array(
		'engine' => 'InnoDB',
		'data_length' => 4096,
		'create' => "CREATE TABLE `wp_items` (`id` int NOT NULL, `nullable_col` text NULL, `empty_col` varchar(64) NOT NULL, `bin_col` blob NULL, `emoji_col` text NULL, `dt_col` date NOT NULL, `gen_col` varchar(64) GENERATED ALWAYS AS (`empty_col`) VIRTUAL, PRIMARY KEY (`id`)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
		'columns' => array(
			array( 'Field' => 'id', 'Type' => 'int', 'Null' => 'NO', 'Key' => 'PRI', 'Extra' => '' ),
			array( 'Field' => 'nullable_col', 'Type' => 'text', 'Null' => 'YES', 'Key' => '', 'Extra' => '' ),
			array( 'Field' => 'empty_col', 'Type' => 'varchar(64)', 'Null' => 'NO', 'Key' => '', 'Extra' => '' ),
			array( 'Field' => 'bin_col', 'Type' => 'blob', 'Null' => 'YES', 'Key' => '', 'Extra' => '' ),
			array( 'Field' => 'emoji_col', 'Type' => 'text', 'Null' => 'YES', 'Key' => '', 'Extra' => '' ),
			array( 'Field' => 'dt_col', 'Type' => 'date', 'Null' => 'NO', 'Key' => '', 'Extra' => '' ),
			array( 'Field' => 'gen_col', 'Type' => 'varchar(64)', 'Null' => 'YES', 'Key' => '', 'Extra' => 'VIRTUAL GENERATED' ),
		),
		'rows' => array(
			array(
				'id'           => 1,
				'nullable_col' => null,
				'empty_col'    => '',
				'bin_col'      => $b01_bin,
				'emoji_col'    => $b01_emoji,
				'dt_col'       => $b01_zero_date,
				'gen_col'      => 'ignored',
			),
			array(
				'id'           => 2,
				'nullable_col' => 'value',
				'empty_col'    => 'nonempty',
				'bin_col'      => '',
				'emoji_col'    => 'plain',
				'dt_col'       => '2026-12-26',
				'gen_col'      => 'ignored',
			),
		),
	),
	'wp_logs' => array(
		'engine' => 'MyISAM',
		'data_length' => 2048,
		'create' => 'CREATE TABLE `wp_logs` (`id` int NOT NULL, `msg` text, PRIMARY KEY (`id`)) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4',
		'columns' => array(
			array( 'Field' => 'id', 'Type' => 'int', 'Null' => 'NO', 'Key' => 'PRI', 'Extra' => '' ),
			array( 'Field' => 'msg', 'Type' => 'text', 'Null' => 'YES', 'Key' => '', 'Extra' => '' ),
		),
		'rows' => array(
			array( 'id' => 1, 'msg' => 'start' ),
		),
	),
	'other_table' => array(
		'engine' => 'InnoDB',
		'data_length' => 1024,
		'create' => 'CREATE TABLE `other_table` (`id` int NOT NULL, PRIMARY KEY (`id`)) ENGINE=InnoDB',
		'columns' => array(
			array( 'Field' => 'id', 'Type' => 'int', 'Null' => 'NO', 'Key' => 'PRI', 'Extra' => '' ),
		),
		'rows' => array( array( 'id' => 99 ) ),
	),
);

// 1. Without the capability: refused.
$GLOBALS['wps']['denied'] = array( 'wpcmcp_manage_backups' );
check( 'backup-create refused without cap', 'ability_invalid_permissions' === code( call( 'backup-create', array( 'confirm' => true ) ) ) );
check( 'backup-status refused without cap', 'ability_invalid_permissions' === code( call( 'backup-status', array() ) ) );
check( 'backup-list refused without cap', 'ability_invalid_permissions' === code( call( 'backup-list', array() ) ) );
$GLOBALS['wps']['denied'] = array();

// 2. Path from input: not possible.
$bad_path = call( 'backup-create', array( 'confirm' => true, 'path' => '/tmp/evil' ) );
check( 'backup-create rejects path input', 'ability_invalid_input' === code( $bad_path ), $bad_path );
$bad_dir = call( 'backup-create', array( 'confirm' => true, 'dir' => '/tmp/evil' ) );
check( 'backup-create rejects dir input', 'ability_invalid_input' === code( $bad_dir ), $bad_dir );
$bad_id = call( 'backup-status', array( 'id' => '../../etc/passwd' ) );
check( 'backup-status rejects traversal id', is_wp_error( $bad_id ), $bad_id );

// Confirm required.
$no_confirm = call( 'backup-create', array() );
check( 'backup-create requires confirm=true', 'wpcmcp_confirmation_required' === code( $no_confirm ), $no_confirm );

// 3. Round trip of a table with NULL, '', binary bytes, emoji, 0000-00-00, generated column.
// Also simulate a row written while dumping wp_logs (non-transactional).
$b01_injected = false;
$GLOBALS['wpdb']->on_select = static function ( $table, $wpdb ) use ( &$b01_injected ) {
	if ( 'wp_logs' === $table && ! $b01_injected ) {
		$b01_injected = true;
		$wpdb->tables['wp_logs']['rows'][] = array( 'id' => 2, 'msg' => 'written-during-dump' );
	}
};

$created = call( 'backup-create', array( 'confirm' => true ) );
check( 'backup-create succeeds', ! is_wp_error( $created ), $created );
check( 'backup-create verified status', is_array( $created ) && 'verified' === $created['status'], $created );
check( 'consistent_snapshot is false', is_array( $created ) && false === $created['consistent_snapshot'], $created );
check( 'consistency_warning mentions not a single moment', is_array( $created ) && false !== stripos( $created['consistency_warning'], 'single' ), $created );
check( 'only site prefix tables dumped (2 not 3)', is_array( $created ) && 2 === $created['tables_total'], $created );
check( 'uploads storage emits nginx warning', is_array( $created ) && ! empty( $created['warnings'] ), $created );
check( 'no path leaked in backup-create output', is_array( $created ) && ! isset( $created['path'] ) && ! isset( $created['dir'] ), $created );

$backup_id = is_array( $created ) ? $created['id'] : '';
$status = call( 'backup-status', array( 'id' => $backup_id ) );
check( 'backup-status returns verified', is_array( $status ) && 'verified' === $status['status'], $status );
$logs_meta = null;
if ( is_array( $status ) && isset( $status['tables'] ) ) {
	foreach ( $status['tables'] as $t ) {
		if ( 'wp_logs' === $t['name'] ) {
			$logs_meta = $t;
		}
	}
}
check( 'non-transactional table marked non-transactional', is_array( $logs_meta ) && false === $logs_meta['transactional'], $logs_meta );
check( 'writes_detected flagged on concurrent insert', is_array( $logs_meta ) && true === $logs_meta['writes_detected'], $logs_meta );

// Inspect actual gzip dump on disk to confirm NULL, '', binary, emoji, zero date, generated column.
$storage_dir = '';
foreach ( scandir( $b01_uploads ) as $entry ) {
	if ( '.' !== $entry[0] && is_dir( $b01_uploads . '/' . $entry ) ) {
		$storage_dir = $b01_uploads . '/' . $entry;
		break;
	}
}
check( 'uploads folder has .htaccess deny rules', '' !== $storage_dir && is_file( $storage_dir . '/.htaccess' ) && false !== strpos( file_get_contents( $storage_dir . '/.htaccess' ), 'Require all denied' ) );
check( 'uploads folder has index.php', '' !== $storage_dir && is_file( $storage_dir . '/index.php' ) );

$b01_dir = '' !== $storage_dir ? b01_find_backup_dir( $storage_dir ) : '';
check( 'manifest.json exists on disk', '' !== $b01_dir && is_file( $b01_dir . '/manifest.json' ) );
$manifest = '' !== $b01_dir ? json_decode( file_get_contents( $b01_dir . '/manifest.json' ), true ) : array();
check( 'manifest excludes non-prefix table', isset( $manifest['tables']['wp_items'], $manifest['tables']['wp_logs'] ) && ! isset( $manifest['tables']['other_table'] ), $manifest );

$items_gz = isset( $manifest['tables']['wp_items']['file'] ) ? $b01_dir . '/' . $manifest['tables']['wp_items']['file'] : '';
$items_sql = is_file( $items_gz ) ? gzdecode( file_get_contents( $items_gz ) ) : '';
check( 'SQL contains NULL literal', false !== strpos( $items_sql, 'NULL' ), $items_sql );
check( 'SQL contains empty string literal', false !== strpos( $items_sql, "''" ), $items_sql );
check( 'SQL contains hex binary bytes', false !== strpos( $items_sql, '0x' . bin2hex( $b01_bin ) ), $items_sql );
check( 'SQL contains emoji utf8mb4', false !== strpos( $items_sql, '🚀🔥' ), $items_sql );
check( 'SQL contains zero date 0000-00-00', false !== strpos( $items_sql, "'0000-00-00'" ), $items_sql );
check( 'SQL excludes generated column from INSERT list', false === strpos( $items_sql, '(`id`, `nullable_col`, `empty_col`, `bin_col`, `emoji_col`, `dt_col`, `gen_col`)' ) && false !== strpos( $items_sql, '(`id`, `nullable_col`, `empty_col`, `bin_col`, `emoji_col`, `dt_col`)' ), $items_sql );

check( 'verify() succeeds on intact backup', true === WPCMCP_Backup::verify( $backup_id ) );
$latest = WPCMCP_Backup::latest_verified( 3600 );
check( 'latest_verified() returns recent verified backup', is_array( $latest ) && $latest['id'] === $backup_id, $latest );

// 4. Damaged file: verify fails.
$orig_gz = file_get_contents( $items_gz );
file_put_contents( $items_gz, substr( $orig_gz, 0, -4 ) . 'XXXX' );
$damaged = WPCMCP_Backup::verify( $backup_id );
check( 'verify() fails on damaged file', is_wp_error( $damaged ), $damaged );
file_put_contents( $items_gz, $orig_gz );

// 5. Interrupted after table 3 of 5: continues, final hashes correct.
$GLOBALS['wpdb']->on_select = null;
$GLOBALS['wpdb']->tables = array();
for ( $i = 1; $i <= 5; $i++ ) {
	$tname = "wp_t{$i}";
	$GLOBALS['wpdb']->tables[ $tname ] = array(
		'engine' => 'InnoDB',
		'data_length' => 1024,
		'create' => "CREATE TABLE `{$tname}` (`id` int NOT NULL, `v` text, PRIMARY KEY (`id`)) ENGINE=InnoDB",
		'columns' => array(
			array( 'Field' => 'id', 'Type' => 'int', 'Null' => 'NO', 'Key' => 'PRI', 'Extra' => '' ),
			array( 'Field' => 'v', 'Type' => 'text', 'Null' => 'YES', 'Key' => '', 'Extra' => '' ),
		),
		'rows' => array(
			array( 'id' => 1, 'v' => "row-{$i}-1" ),
			array( 'id' => 2, 'v' => "row-{$i}-2" ),
		),
	);
}

$yield_once = true;
add_filter(
	'wpcmcp_backup_should_yield',
	static function ( $yield, $tables_done ) use ( &$yield_once ) {
		if ( $yield_once && $tables_done >= 3 ) {
			$yield_once = false;
			return true;
		}
		return false;
	},
	10,
	2
);
$GLOBALS['b01_cron'] = array();
$partial = call( 'backup-create', array( 'confirm' => true ) );
check( 'interrupted backup returns running', is_array( $partial ) && 'running' === $partial['status'], $partial );
check( 'interrupted after 3 of 5 tables', is_array( $partial ) && 3 === $partial['tables_done'] && 5 === $partial['tables_total'], $partial );
check( 'cron continuation scheduled', ! empty( $GLOBALS['b01_cron'] ) && 'wpcmcp_backup_continue' === $GLOBALS['b01_cron'][0]['hook'], $GLOBALS['b01_cron'] );

$continued = call( 'backup-status', array( 'id' => $partial['id'] ) );
check( 'backup-status continues and verifies', is_array( $continued ) && 'verified' === $continued['status'] && 5 === $continued['tables_done'], $continued );
check( 'continued backup verify() passes', true === WPCMCP_Backup::verify( $partial['id'] ) );
remove_all_filters( 'wpcmcp_backup_should_yield' );

// 6. Disk full: insufficient space refused before dump.
add_filter( 'wpcmcp_backup_free_space', static function () { return 100; } );
$low_space = call( 'backup-create', array( 'confirm' => true ) );
check( 'insufficient free space refused', 'wpcmcp_backup_insufficient_space' === code( $low_space ), $low_space );
remove_all_filters( 'wpcmcp_backup_free_space' );

// Disk full mid-write: partial files removed, status failed.
$GLOBALS['b01_fail_write'] = true;
add_filter(
	'wpcmcp_backup_force_write_error',
	static function () {
		return ! empty( $GLOBALS['b01_fail_write'] );
	}
);
$before_dirs = array_filter( glob( $storage_dir . '/*' ), 'is_dir' );
$mid_fail = call( 'backup-create', array( 'confirm' => true ) );
$after_dirs = array_filter( glob( $storage_dir . '/*' ), 'is_dir' );
check( 'mid-dump disk full fails', is_wp_error( $mid_fail ), $mid_fail );
check( 'mid-dump disk full leaves no partial backup dir', count( $after_dirs ) === count( $before_dirs ), array( $before_dirs, $after_dirs ) );
remove_all_filters( 'wpcmcp_backup_force_write_error' );
$GLOBALS['b01_fail_write'] = false;

$list = call( 'backup-list', array() );
check( 'backup-list returns backups', is_array( $list ) && ! empty( $list['backups'] ), $list );
$has_failed = false;
if ( is_array( $list ) && isset( $list['backups'] ) ) {
	foreach ( $list['backups'] as $b ) {
		if ( 'failed' === $b['status'] ) {
			$has_failed = true;
		}
	}
}
check( 'failed backup recorded in backup-list', $has_failed, $list );

// 7. HTTP exposure check: if reachable (HTTP 200), delete backup files and fail.
$GLOBALS['b01_http_response'] = static function ( $url ) {
	return array( 'response' => array( 'code' => 200 ), 'body' => 'exposed' );
};
$exposed = call( 'backup-create', array( 'confirm' => true ) );
check( 'HTTP-exposed backup fails', 'wpcmcp_backup_http_exposed' === code( $exposed ), $exposed );
$GLOBALS['b01_http_response'] = array( 'response' => array( 'code' => 403 ), 'body' => 'Forbidden' );

finish();
