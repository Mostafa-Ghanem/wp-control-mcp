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
function wp_clear_scheduled_hook( $hook, $args = array() ) {
	$GLOBALS['b01_cron'] = array_values( array_filter( $GLOBALS['b01_cron'], static function ( $e ) use ( $hook, $args ) { return $e['hook'] !== $hook || $e['args'] !== $args; } ) );
}
function wp_cache_delete( $key, $group = '' ) { $GLOBALS['b01_cache_deleted'][] = "$group:$key"; return true; }
/* All pieces of a gzip file. gzdecode() reads only the first one. */
function b01_gunzip( $path ) { $h = gzopen( $path, 'rb' ); $out = ''; while ( ! gzeof( $h ) ) { $out .= gzread( $h, 65536 ); } gzclose( $h ); return $out; }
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
	public $charset = 'utf8mb4';
	/* As in WordPress: set when a query fails, emptied by the next query. A failed read returns an empty list. */
	public $last_error = '';
	public $fail = '';

	private function failed( $query ) {
		$this->queries[]  = $query;
		$this->last_error = '' !== $this->fail && preg_match( $this->fail, $query ) ? 'Lost connection' : '';
		return '' !== $this->last_error;
	}

	/* The WHERE conditions the module writes: > = NOT LIKE, AND, OR and brackets. Returns a function of a row. */
	private static function condition( $sql ) {
		preg_match_all( "/`[^`]+`|'(?:[^'\\\\]|\\\\.)*'|0x[0-9a-f]+|-?\d+|NOT LIKE|AND|OR|[()>=]/s", $sql, $m );
		$t       = $m[0];
		$i       = 0;
		$literal = static function ( $x ) { return "'" === $x[0] ? stripslashes( substr( $x, 1, -1 ) ) : ( 0 === strpos( $x, '0x' ) ? hex2bin( substr( $x, 2 ) ) : $x ); };
		$either  = null;
		$single  = static function () use ( &$t, &$i, &$either, $literal ) {
			if ( '(' === $t[ $i ] ) { $i++; $f = $either(); $i++; return $f; }
			$col = trim( $t[ $i++ ], '`' ); $op = $t[ $i++ ]; $val = $literal( $t[ $i++ ] );
			return static function ( $r ) use ( $col, $op, $val ) {
				if ( 'NOT LIKE' === $op ) { return 0 !== strpos( $r[ $col ], strtr( rtrim( $val, '%' ), array( '\\_' => '_' ) ) ); }
				$c = self::compare( (string) $r[ $col ], $val );
				return '=' === $op ? 0 === $c : $c > 0;
			};
		};
		$all     = static function () use ( &$t, &$i, $single ) {
			$fs = array( $single() ); while ( isset( $t[ $i ] ) && 'AND' === $t[ $i ] ) { $i++; $fs[] = $single(); }
			return static function ( $r ) use ( $fs ) { foreach ( $fs as $f ) { if ( ! $f( $r ) ) { return false; } } return true; };
		};
		$either  = static function () use ( &$t, &$i, $all ) {
			$fs = array( $all() ); while ( isset( $t[ $i ] ) && 'OR' === $t[ $i ] ) { $i++; $fs[] = $all(); }
			return static function ( $r ) use ( $fs ) { foreach ( $fs as $f ) { if ( $f( $r ) ) { return true; } } return false; };
		};
		return $either();
	}

	/* Whole numbers by length first, so numbers above PHP_INT_MAX compare correctly. */
	private static function compare( $a, $b ) {
		return ctype_digit( $a ) && ctype_digit( $b ) ? ( strlen( $a ) - strlen( $b ) ?: strcmp( $a, $b ) ) : strcmp( $a, $b );
	}

	private function select( $query ) {
		if ( ! preg_match( '/^SELECT (`.+?`) FROM `([^`]+)`(?: WHERE (.+?))?(?: ORDER BY (`[^()\']+`))? LIMIT (\d+)(?: OFFSET (\d+))?$/s', $query, $m ) ) { return null; }
		if ( is_callable( $this->on_select ) ) { call_user_func( $this->on_select, $m[2], $this ); }
		$rows = $this->tables[ $m[2] ]['rows'];
		if ( '' !== $m[3] ) { $rows = array_values( array_filter( $rows, self::condition( $m[3] ) ) ); }
		if ( '' !== $m[4] ) {
			$order = explode( '`, `', trim( $m[4], '`' ) );
			usort( $rows, static function ( $a, $b ) use ( $order ) { foreach ( $order as $c ) { $d = self::compare( (string) $a[ $c ], (string) $b[ $c ] ); if ( $d ) { return $d; } } return 0; } );
		} elseif ( isset( $m[6] ) ) {
			$rows = array_reverse( $rows ); // Without ORDER BY the order is not defined.
		}
		$want = array_flip( explode( '`, `', trim( $m[1], '`' ) ) );
		return array_map( static function ( $r ) use ( $want ) { return array_intersect_key( $r, $want ); }, array_slice( $rows, isset( $m[6] ) ? (int) $m[6] : 0, (int) $m[5] ) );
	}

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
		if ( $this->failed( $query ) ) { return null; }
		if ( preg_match( '/^SHOW CREATE TABLE `([^`]+)`$/', $query, $m ) && isset( $this->tables[ $m[1] ] ) ) {
			$row = array(
				'Table'        => $m[1],
				'Create Table' => $this->tables[ $m[1] ]['create'],
			);
			if ( ! empty( $this->tables[ $m[1] ]['view'] ) ) {
				$row = array( 'View' => $m[1], 'Create View' => $this->tables[ $m[1] ]['create'] );
			}
			return 'ARRAY_A' === $output ? $row : (object) $row;
		}
		return null;
	}

	public function get_var( $query ) {
		if ( $this->failed( $query ) ) { return null; }
		if ( preg_match( '/^SELECT COUNT\(\*\) FROM `([^`]+)`(?: WHERE (.+))?$/s', $query, $m ) && isset( $this->tables[ $m[1] ] ) ) {
			if ( isset( $m[2] ) ) { return (string) count( array_filter( $this->tables[ $m[1] ]['rows'], self::condition( $m[2] ) ) ); }
			return (string) count( $this->tables[ $m[1] ]['rows'] );
		}
		return null;
	}

	public function get_results( $query, $output = 'OBJECT' ) {
		if ( $this->failed( $query ) ) { return array(); }
		$selected = $this->select( $query );
		if ( null !== $selected ) { return $selected; }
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
						'Comment'      => ! empty( $t['view'] ) ? 'VIEW' : '',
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

// Run with a folder as argument: says whether WPCMCP_BACKUP_DIR accepts it.
if ( isset( $argv[1] ) ) {
	define( 'WPCMCP_BACKUP_DIR', $argv[1] );
	$GLOBALS['wpdb'] = new B01_Fake_WPDB();
	$GLOBALS['wpdb']->tables = array( 'wp_a' => array( 'create' => 'CREATE TABLE `wp_a` (x)', 'columns' => array( array( 'Field' => 'id', 'Type' => 'int', 'Key' => 'PRI', 'Extra' => '' ) ), 'rows' => array( array( 'id' => '1' ) ) ) );
	$r = call( 'backup-create', array( 'dry_run' => true ) );
	echo 'dir-check ' . ( 'wpcmcp_backup_dir_unsafe' === code( $r ) ? 'refused' : ( is_array( $r ) ? 'accepted' : code( $r ) ) ) . "\n";
	exit( 0 );
}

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
$items_sql = is_file( $items_gz ) ? b01_gunzip( $items_gz ) : '';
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

// 7. The Google access token of G01 is a transient. It is left out of the dump, and nothing else is.
$b01_cols = static function ( $types, $pk = array( 'id' ), $extra = array() ) {
	$out = array();
	foreach ( $types as $name => $type ) {
		$out[] = array( 'Field' => $name, 'Type' => $type, 'Null' => 'YES', 'Key' => in_array( $name, $pk, true ) ? 'PRI' : '', 'Extra' => isset( $extra[ $name ] ) ? $extra[ $name ] : '' );
	}
	return $out;
};
$b01_table = static function ( $name, $columns, $rows, $more = array() ) {
	return $more + array( 'engine' => 'InnoDB', 'data_length' => 1024, 'create' => "CREATE TABLE `$name` (x)", 'columns' => $columns, 'rows' => $rows );
};
/* Backs up the given tables and returns the result, the manifest and the text of each file. */
$b01_run = static function ( $tables ) use ( &$storage_dir ) {
	$GLOBALS['wpdb']->tables = $tables;
	$r   = call( 'backup-create', array( 'confirm' => true ) );
	$out = array( 'result' => $r, 'manifest' => null, 'sql' => array(), 'dir' => '' );
	if ( is_array( $r ) && 'verified' === $r['status'] ) {
		$out['dir']      = $storage_dir . '/' . $r['id'];
		$out['manifest'] = json_decode( file_get_contents( $out['dir'] . '/manifest.json' ), true );
		foreach ( $out['manifest']['tables'] as $name => $t ) { $out['sql'][ $name ] = b01_gunzip( $out['dir'] . '/' . $t['file'] ); }
	}
	return $out;
};
/* The value lists of the INSERT lines. */
$b01_values = static function ( $sql ) { preg_match_all( '/^INSERT INTO .*? VALUES \((.*)\);$/m', (string) $sql, $m ); return $m[1]; };

need( 'modules/google-auth/class-wpcmcp-google-auth.php' );
$b01_token = 'ya29.B01-SECRET-TOKEN';
$b01_key   = WPCMCP_Google_Auth::TOKEN_KEY_PREFIX . 'abc123';
$b01_options = array(
	array( 'option_id' => '1', 'option_name' => 'siteurl', 'option_value' => 'https://example.test' ),
	array( 'option_id' => '2', 'option_name' => '_transient_timeout_' . $b01_key, 'option_value' => '1800000000' ),
	array( 'option_id' => '3', 'option_name' => '_transient_' . $b01_key, 'option_value' => serialize( array( 'access_token' => $b01_token ) ) ),
	array( 'option_id' => '4', 'option_name' => '_transient_other', 'option_value' => 'kept' ),
	array( 'option_id' => '5', 'option_name' => 'xtransient_wpcmcp_gtok_', 'option_value' => 'kept too' ),
);
$b01_opt_cols = $b01_cols( array( 'option_id' => 'bigint unsigned', 'option_name' => 'varchar(191)', 'option_value' => 'longtext' ), array( 'option_id' ) );
$b = $b01_run( array( 'wp_options' => $b01_table( 'wp_options', $b01_opt_cols, $b01_options ), 'wp_2_options' => $b01_table( 'wp_2_options', $b01_opt_cols, $b01_options ) ) );
$b01_all = implode( '', $b['sql'] );
check( 'the Google access token is not in the dump of any site of the network', 2 === count( $b['sql'] ) && false === strpos( $b01_all, $b01_token ) && false === strpos( $b01_all, $b01_key ), $b );
check( 'only the token rows are left out, and that is not reported as a write', 3 === ( $b['manifest']['tables']['wp_options']['rows'] ?? 0 ) && false === $b['manifest']['tables']['wp_options']['writes_detected'] && false !== strpos( $b01_all, '_transient_other' ) && false !== strpos( $b01_all, 'xtransient_wpcmcp_gtok_' ), $b['manifest'] );
check( 'the manifest says what was left out', in_array( '_transient_' . WPCMCP_Google_Auth::TOKEN_KEY_PREFIX, $b['manifest']['omitted_options'] ?? array(), true ), $b['manifest'] );

// 8. Complete: MySQL 8 defaults, invisible columns, BIT, views, large keys, composite keys and no key.
$b = $b01_run( array( 'wp_a' => $b01_table( 'wp_a', $b01_cols( array( 'id' => 'int', 'made' => 'timestamp', 'flag' => 'bit(8)', 'place' => 'linestring', 'txt' => 'text' ), array( 'id' ), array( 'made' => 'DEFAULT_GENERATED on update CURRENT_TIMESTAMP' ) ), array( array( 'id' => '0', 'made' => '2026-01-01 00:00:00', 'flag' => '5', 'place' => "\0\1\2", 'txt' => "a\0é" ) ) ) ) );
check( 'a column with DEFAULT_GENERATED is dumped, BIT stays a number, geometry is hex, NUL in text is escaped', array( "'0', '2026-01-01 00:00:00', 5, 0x000102, 'a\\0é'" ) === $b01_values( $b['sql']['wp_a'] ?? '' ), $b['sql'] );
check( 'the file sets the character set and keeps ID 0', false !== strpos( $b['sql']['wp_a'] ?? '', "SET NAMES utf8mb4;\n" ) && false !== strpos( $b['sql']['wp_a'] ?? '', 'NO_AUTO_VALUE_ON_ZERO' ) );
check( 'columns are named in the query, so invisible ones are read', (bool) preg_grep( '/^SELECT `id`, `made`.* FROM `wp_a`/', $GLOBALS['wpdb']->queries ) );
$b = $b01_run( array( 'wp_v' => $b01_table( 'wp_v', $b01_cols( array( 'id' => 'int' ), array() ), array( array( 'id' => '1' ) ), array( 'view' => true, 'create' => 'CREATE VIEW `wp_v` AS SELECT 1' ) ) ) );
check( 'a view is stored as its definition, without rows', false !== strpos( $b['sql']['wp_v'] ?? '', 'CREATE VIEW' ) && array() === $b01_values( $b['sql']['wp_v'] ?? '' ) && 'view' === ( $b['manifest']['tables']['wp_v']['type'] ?? '' ), $b['result'] );

$pairs = array(); $big = array(); $bins = array(); $plain = array();
for ( $n = 0; $n < 1203; $n++ ) {
	$pairs[] = array( 'object_id' => (string) intdiv( $n, 7 ), 'term_id' => (string) ( $n % 7 ) );
	$big[]   = array( 'id' => '184467440737095' . sprintf( '%05d', $n ) );
	$bins[]  = array( 'k' => "\xff" . pack( 'n', $n ) );
	$plain[] = array( 'a' => "v$n", 'b' => (string) ( $n % 3 ) );
}
$deleted = false;
$GLOBALS['wpdb']->on_select = static function ( $table, $wpdb ) use ( &$deleted ) {
	static $calls = 0;
	if ( 'wp_rel' === $table && 2 === ++$calls && ! $deleted ) { $deleted = true; array_shift( $wpdb->tables['wp_rel']['rows'] ); }
};
$b = $b01_run( array(
	'wp_rel'  => $b01_table( 'wp_rel', $b01_cols( array( 'object_id' => 'bigint', 'term_id' => 'bigint' ), array( 'object_id', 'term_id' ) ), $pairs ),
	'wp_big'  => $b01_table( 'wp_big', $b01_cols( array( 'id' => 'bigint unsigned' ) ), $big ),
	'wp_bin'  => $b01_table( 'wp_bin', $b01_cols( array( 'k' => 'varbinary(8)' ), array( 'k' ) ), $bins ),
	'wp_none' => $b01_table( 'wp_none', $b01_cols( array( 'a' => 'varchar(9)', 'b' => 'int' ), array() ), $plain ),
) );
$GLOBALS['wpdb']->on_select = null;
$full = static function ( $name ) use ( &$b, $b01_values ) { $v = $b01_values( $b['sql'][ $name ] ?? '' ); return array( count( $v ), count( array_unique( $v ) ) ); };
check( 'a composite key: a row deleted meanwhile does not make another row disappear', array( 1203, 1203 ) === $full( 'wp_rel' ), $full( 'wp_rel' ) );
check( 'BIGINT UNSIGNED keys above the PHP limit: every row once', array( 1203, 1203 ) === $full( 'wp_big' ), $full( 'wp_big' ) );
check( 'binary keys: every row once', array( 1203, 1203 ) === $full( 'wp_bin' ), $full( 'wp_bin' ) );
check( 'no key: every row once, in a fixed order', array( 1203, 1203 ) === $full( 'wp_none' ) && ! preg_grep( '/FROM `wp_none` LIMIT/', $GLOBALS['wpdb']->queries ), $full( 'wp_none' ) );

// 9. A failed query looks like the end of a table. It must fail the backup, not shorten it.
$b01_two = array( 'wp_a' => $b01_table( 'wp_a', $b01_cols( array( 'id' => 'int', 'v' => 'longtext' ) ), array_map( static function ( $n ) { return array( 'id' => (string) $n, 'v' => "row $n" ); }, range( 1, 700 ) ) ) );
foreach ( array( 'rows' => '/^SELECT .* WHERE .*`id` >/', 'count' => '/^SELECT COUNT/', 'columns' => '/^SHOW FULL/', 'structure' => '/^SHOW CREATE/', 'table list' => '/^SHOW TABLE/' ) as $what => $fail ) {
	$GLOBALS['wpdb']->fail = $fail;
	$b = $b01_run( $b01_two );
	check( "a database error while reading the $what fails the backup", 'wpcmcp_backup_read_failed' === code( $b['result'] ), $b['result'] );
}
$GLOBALS['wpdb']->fail = '';
check( 'a site without tables is an error, not an empty backup', is_wp_error( $b01_run( array() )['result'] ) );

// 10. A step that is killed after it wrote rows: they are not in the file twice.
$kill = 3;
$GLOBALS['wpdb']->on_select = static function () use ( &$kill ) { if ( 0 === --$kill ) { throw new RuntimeException( 'killed' ); } };
$GLOBALS['wpdb']->tables = $b01_two;
$GLOBALS['b01_cron'] = array();
try { WPCMCP_Backup::create( array( 'confirm' => true ) ); } catch ( RuntimeException $e ) { unset( $e ); }
$GLOBALS['wpdb']->on_select = null;
check( 'a killed step is still planned in cron', 1 === count( $GLOBALS['b01_cron'] ), $GLOBALS['b01_cron'] );
$r   = call( 'backup-status', array() );
$sql = is_array( $r ) && 'verified' === $r['status'] ? b01_gunzip( glob( $storage_dir . '/' . $r['id'] . '/t-*.gz' )[0] ) : '';
check( 'after a killed step every row is in the file once', 700 === count( $b01_values( $sql ) ) && 700 === count( array_unique( $b01_values( $sql ) ) ), array( $r['status'] ?? $r, count( $b01_values( $sql ) ) ) );
check( 'a finished backup leaves no cron event', array() === $GLOBALS['b01_cron'], $GLOBALS['b01_cron'] );

// The same in the middle of a table: the first step ends in time, the second is killed after it wrote rows.
$GLOBALS['wpdb']->tables['wp_a']['rows'] = array_map( static function ( $n ) { return array( 'id' => (string) $n, 'v' => "row $n" ); }, range( 1, 1500 ) );
$n = 0;
$GLOBALS['wpdb']->on_select = static function () use ( &$n ) { if ( 2 === ++$n ) { usleep( 1050000 ); } };
$r = call( 'backup-create', array( 'confirm' => true, 'max_seconds' => 1 ) );
$n = 0;
$GLOBALS['wpdb']->on_select = static function () use ( &$n ) { if ( 2 === ++$n ) { throw new RuntimeException( 'killed' ); } };
$part = glob( $storage_dir . '/' . ( $r['id'] ?? 'x' ) . '/*.part' );
$size = $part ? filesize( $part[0] ) : 0;
try { WPCMCP_Backup::cron_continue( $r['id'] ); } catch ( RuntimeException $e ) { unset( $e ); }
clearstatcache();
$grew = $part && filesize( $part[0] ) > $size;
$GLOBALS['wpdb']->on_select = null;
$r   = call( 'backup-status', array( 'id' => $r['id'] ) );
$sql = is_array( $r ) && 'verified' === $r['status'] ? b01_gunzip( glob( $storage_dir . '/' . $r['id'] . '/t-*.gz' )[0] ) : '';
check( 'rows written by a killed step in the middle of a table are not in the file twice', $grew && 1500 === count( $b01_values( $sql ) ) && 1500 === count( array_unique( $b01_values( $sql ) ) ), array( $grew, $r['status'] ?? $r, count( $b01_values( $sql ) ) ) );

$GLOBALS['wpdb']->tables = $b01_two;

// 11. Cron and backup-status at the same time: only one of them writes.
$yields = 1;
add_filter( 'wpcmcp_backup_should_yield', static function () use ( &$yields ) { return $yields-- > 0; } );
$r    = call( 'backup-create', array( 'confirm' => true ) );
$lock = fopen( $storage_dir . '/backup.lock', 'c' );
flock( $lock, LOCK_EX );
$n = count( $GLOBALS['wpdb']->queries );
$s = call( 'backup-status', array( 'id' => $r['id'] ) );
check( 'while another process works, status only reports', 'running' === ( $s['status'] ?? '' ) && $n === count( $GLOBALS['wpdb']->queries ), $s );
flock( $lock, LOCK_UN ); fclose( $lock );
WPCMCP_Backup::cron_continue( $r['id'] );
$s = call( 'backup-status', array( 'id' => $r['id'] ) );
check( 'cron finishes it, and reads the job again from the database', 'verified' === ( $s['status'] ?? '' ) && in_array( 'options:wpcmcp_backup_job_' . $r['id'], $GLOBALS['b01_cache_deleted'] ?? array(), true ), $s );
remove_all_filters( 'wpcmcp_backup_should_yield' );

// 12. verify() counts the rows in the file, and the manifest cannot be swapped.
$dir  = $storage_dir . '/' . $r['id'];
$man  = file_get_contents( $dir . '/manifest.json' );
$meta = json_decode( $man, true );
$file = $dir . '/' . $meta['tables']['wp_a']['file'];
$good = file_get_contents( $file );
$cut  = preg_replace( '/^INSERT .*\n/m', '', b01_gunzip( $file ), 1 );
file_put_contents( $file, gzencode( $cut ) );
$meta['tables']['wp_a']['sha256'] = hash_file( 'sha256', $file ); $meta['tables']['wp_a']['bytes'] = strlen( file_get_contents( $file ) );
file_put_contents( $dir . '/manifest.json', json_encode( $meta ) );
check( 'verify() refuses a manifest that is not the one that was written', 'wpcmcp_backup_manifest_corrupt' === code( WPCMCP_Backup::verify( $r['id'] ) ) );
$job = get_option( 'wpcmcp_backup_job_' . $r['id'] ); $keep = $job;
$job['manifest_sha256'] = hash_file( 'sha256', $dir . '/manifest.json' );
update_option( 'wpcmcp_backup_job_' . $r['id'], $job );
check( 'verify() counts the rows, not only the footer', 'wpcmcp_backup_count_mismatch' === code( WPCMCP_Backup::verify( $r['id'] ) ) );
update_option( 'wpcmcp_backup_job_' . $r['id'], $keep );
file_put_contents( $dir . '/manifest.json', $man ); file_put_contents( $file, $good );
check( 'the restored files verify again', true === WPCMCP_Backup::verify( $r['id'] ) );
unlink( $file );
$latest = WPCMCP_Backup::latest_verified( 3600 );
check( 'latest_verified() passes over a backup whose file is gone', ! is_array( $latest ) || $latest['id'] !== $r['id'], $latest );

// 13. Private files. Mode bits mean nothing on Windows.
if ( '/' === DIRECTORY_SEPARATOR ) {
	check( 'other accounts cannot read the backup', 0700 === ( fileperms( $dir ) & 0777 ) && 0600 === ( fileperms( $dir . '/manifest.json' ) & 0777 ) );
}

// 14. HTTP check: the content of the test file comes back, or the answer is unclear.
$b01_dirs = static function () use ( &$storage_dir ) { return count( array_filter( glob( $storage_dir . '/*' ), 'is_dir' ) ); };
$had = $b01_dirs();
foreach ( array( 'a page with status 200' => array( 'response' => array( 'code' => 200 ), 'body' => 'Welcome' ), 'a redirect' => array( 'response' => array( 'code' => 301 ), 'body' => '' ), 'a server error' => array( 'response' => array( 'code' => 503 ), 'body' => '' ), 'no connection' => new WP_Error( 'http_request_failed', 'x' ) ) as $what => $answer ) {
	$GLOBALS['b01_http_response'] = $answer;
	$x = call( 'backup-create', array( 'confirm' => true ) );
	check( "HTTP check, $what: refused, and earlier backups stay", 'wpcmcp_backup_http_unchecked' === code( $x ) && $had > 0 && $had === $b01_dirs(), array( $x, $had, $b01_dirs() ) );
}
foreach ( array( 'as stored' => false, 'unpacked by the HTTP client' => true ) as $what => $unpack ) {
	wp_mkdir_p( $storage_dir . '/' . str_repeat( 'a', 24 ) );
	$GLOBALS['b01_http_response'] = static function ( $url ) use ( $storage_dir, $unpack ) {
		$raw = file_get_contents( $storage_dir . '/' . basename( $url ) );
		return array( 'response' => array( 'code' => 200 ), 'body' => $unpack ? gzdecode( $raw ) : $raw );
	};
	$x = call( 'backup-create', array( 'confirm' => true ) );
	check( "HTTP check, the test file comes back $what: fails and deletes the files", 'wpcmcp_backup_http_exposed' === code( $x ) && 0 === $b01_dirs(), $x );
}
check( 'the test file has the name of a backup file', 1 === preg_match( '#/t-[a-f0-9]{16}\.sql\.gz$#', end( $GLOBALS['b01_http_calls'] ) ), end( $GLOBALS['b01_http_calls'] ) );
$GLOBALS['b01_http_response'] = array( 'response' => array( 'code' => 403 ), 'body' => 'Forbidden' );

// 15. The configured folder. A constant can be set once, so each case has its own process.
if ( ! isset( $argv[1] ) ) {
	$link = $b01_root . '/link-to-web';
	if ( ! @symlink( dirname( rtrim( ABSPATH, '/' ) ), $link ) ) { exec( 'mklink /J ' . escapeshellarg( str_replace( '/', '\\', $link ) ) . ' ' . escapeshellarg( str_replace( '/', '\\', dirname( rtrim( ABSPATH, '/' ) ) ) ) ); }
	$web = rtrim( ABSPATH, '/' );
	foreach ( array(
		'the web root itself'               => array( $web, 'refused' ),
		'a folder in the web root'          => array( $web . '/b01-backups', 'refused' ),
		'a folder reached with ..'          => array( $b01_root . '/../' . basename( $b01_root ) . '/link-to-web/' . basename( $web ) . '/b01-backups', 'refused' ),
		'a link that leads to the web root' => array( $link . '/' . basename( $web ) . '/b01-backups', 'refused' ),
		'a relative path'                   => array( 'b01-backups', 'refused' ),
		'a folder next to the web root'     => array( $b01_root . '/outside', 'accepted' ),
	) as $what => $case ) {
		$out = array();
		exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( $case[0] ) . ' 2>&1', $out );
		check( "WPCMCP_BACKUP_DIR, $what: {$case[1]}", 'dir-check ' . $case[1] === end( $out ), $out );
	}
	@rmdir( $link ) || @unlink( $link );
}

// 16. The verifier exemption covers file writes only. The other rules of 00-legacy.sh still hold for this file.
$src = file_get_contents( WPT_PLUGIN . '/modules/backup/class-wpcmcp-backup.php' );
check( 'no program execution and no SQL write in the exempt file', ! preg_match( '/\b(eval|shell_exec|exec|passthru|system|proc_open|popen)\s*\(/', $src ) && ! preg_match( '/\$wpdb->(query|insert|update|delete|replace)\s*\(/', $src ) && false === strpos( $src, '_elementor_data' ) );

finish();
