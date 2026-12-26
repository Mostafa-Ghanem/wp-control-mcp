<?php
/** X03: SQL is one statement at a time, read-only calls use a read-only transaction, and output is bounded. */

$x03_root = rtrim( sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'wpcmcp-x03-' . getmypid();
if ( ! is_dir( $x03_root ) ) {
	mkdir( $x03_root, 0700, true );
}
if ( ! defined( 'WPCMCP_ALLOW_CODE_EXECUTION' ) ) {
	define( 'WPCMCP_ALLOW_CODE_EXECUTION', true );
}
if ( ! defined( 'WPCMCP_CODE_LOG' ) ) {
	define( 'WPCMCP_CODE_LOG', $x03_root . DIRECTORY_SEPARATOR . 'code-gate.log' );
}
if ( ! defined( 'WPCMCP_BACKUP_DIR' ) ) {
	define( 'WPCMCP_BACKUP_DIR', $x03_root . DIRECTORY_SEPARATOR . 'backups' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

require_once __DIR__ . '/../lib/harness.php';

if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() {
		return (object) array(
			'ID'        => 7,
			'roles'     => array( 'administrator' ),
			'caps'      => array( 'wpcmcp_execute_code' => true, 'manage_options' => true ),
			'allcaps'   => array( 'wpcmcp_execute_code' => true, 'manage_options' => true ),
			'user_pass' => 'x03-test-password',
			'user_login' => 'x03-admin',
		);
	}
}
if ( ! function_exists( 'get_users' ) ) {
	function get_users( $args = array() ) {
		return array( 7 );
	}
}
if ( ! function_exists( 'get_site_option' ) ) {
	function get_site_option( $name, $default = false ) {
		return get_option( $name, $default );
	}
}
if ( ! function_exists( 'wp_verify_nonce' ) ) {
	function wp_verify_nonce( $nonce, $action = -1 ) {
		return 'x03-valid-nonce' === $nonce ? 1 : false;
	}
}
if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) {
		return 'x03-test-salt';
	}
}
if ( ! function_exists( 'wp_check_password' ) ) {
	function wp_check_password( $password, $hash, $user_id = 0 ) {
		return hash_equals( (string) $hash, (string) $password );
	}
}
if ( ! function_exists( 'wp_mail' ) ) {
	function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
		return true;
	}
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir( $time = null, $create_dir = true, $refresh_cache = false ) {
		return array( 'basedir' => ABSPATH, 'baseurl' => 'https://example.test/uploads', 'error' => false );
	}
}
if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return false;
	}
}

final class X03_SQL_DB {
	public $last_error = '';
	public $last_result = array();
	public $num_rows = 0;
	public $queries = array();
	public $rows = array();
	public $engines = array( 'wp_posts' => 'InnoDB', 'wp_legacy' => 'MyISAM' );
	public $read_only = false;
	public $read_only_writes = 0;
	public $fail_sql = false;
	public $count = 7;

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		foreach ( $args as $arg ) {
			$replacement = is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'";
			$query = preg_replace( '/%[sd]/', $replacement, $query, 1 );
		}
		return $query;
	}

	public function query( $sql ) {
		$this->queries[]  = $sql;
		$this->last_error = '';
		$this->last_result = array();
		$this->num_rows = 0;
		if ( 1 === preg_match( '/\A\s*START\s+TRANSACTION\s+READ\s+ONLY\s*\z/i', $sql ) ) {
			$this->read_only = true;
			return 0;
		}
		if ( 1 === preg_match( '/\A\s*ROLLBACK\s*\z/i', $sql ) ) {
			$this->read_only = false;
			return true;
		}
		if ( $this->read_only && 1 === preg_match( '/\b(?:INSERT|UPDATE|DELETE|REPLACE)\b/i', $sql ) ) {
			$this->read_only_writes++;
			$this->last_error = 'read only transaction rejected x03-db-password';
			return false;
		}
		if ( $this->fail_sql || false !== stripos( $sql, 'FAIL_SQL' ) ) {
			$this->last_error = 'database rejected x03-db-password';
			return false;
		}
		if ( 1 === preg_match( '/\ASHOW\s+TABLE\s+STATUS\s+WHERE\s+Name\s*=\s*\'([^\']+)\'/i', $sql, $match ) ) {
			$name = stripslashes( $match[1] );
			$this->last_result = isset( $this->engines[ $name ] ) ? array( (object) array( 'Name' => $name, 'Engine' => $this->engines[ $name ], 'Rows' => 12 ) ) : array();
			$this->num_rows = count( $this->last_result );
			return $this->num_rows;
		}
		if ( 1 === preg_match( '/\A\s*SELECT\s+COUNT\(\*\)/i', $sql ) ) {
			$this->last_result = array( (object) array( 'matching_rows' => $this->count ) );
			$this->num_rows = 1;
			return 1;
		}
		$this->last_result = $this->rows;
		$this->num_rows = count( $this->last_result );
		return $this->num_rows;
	}

	public function get_results( $sql = null, $output = OBJECT ) {
		if ( null === $sql ) {
			return $this->last_result;
		}
		return false === $this->query( $sql ) ? null : $this->last_result;
	}
}

$GLOBALS['wps']['user'] = 7;
$GLOBALS['wps']['caps'] = array( 'wpcmcp_execute_code', 'manage_options' );
$GLOBALS['wps']['options']['admin_email'] = 'admin@example.test';
$GLOBALS['wpdb'] = new X03_SQL_DB();
ini_set( 'error_log', WPCMCP_CODE_LOG . '.php-error.log' );

load_module( 'code-gate' );
check( 'the SQL test administrator can open the code gate', is_array( WPCMCP_Code_Gate::open_window( 'x03-test-password', 'x03-valid-nonce', 30 ) ) );
load_module( 'code-sql' );
manifest_check( 'code-sql' );

function x03_query_input( $sql, $extra = array() ) {
	return array_merge(
		array(
			'sql'                   => $sql,
			'confirm'               => true,
			'expected_code_sha256'  => hash( 'sha256', $sql ),
		),
		$extra
	);
}

function x03_assert_refused( $label, $sql, $extra = array() ) {
	$result = call( 'code-query-sql', x03_query_input( $sql, $extra ) );
	check( $label, is_wp_error( $result ), $result );
}

x03_assert_refused( 'a second SQL statement is refused', 'SELECT 1; DROP TABLE x' );
x03_assert_refused( 'an executable comment cannot hide a second statement', 'SELECT 1 /*!50000 ; DROP TABLE x */' );

$db = $GLOBALS['wpdb'];
$db->queries = array();
$cte = 'WITH target AS (UPDATE wp_posts SET post_title = "changed") SELECT 1';
$cte_result = call( 'code-query-sql', x03_query_input( $cte ) );
check( 'the database rejects a write in a CTE inside a read-only transaction', is_array( $cte_result ) && 'failed' === $cte_result['exit_state'] && 1 === $db->read_only_writes && in_array( 'ROLLBACK', $db->queries, true ), $cte_result );

$update_without_where = call( 'code-run-sql', array( 'sql' => 'UPDATE wp_posts SET post_title = "changed"', 'dry_run' => true ) );
check( 'UPDATE without WHERE is refused unless all_rows is true', is_wp_error( $update_without_where ), $update_without_where );

$myisam_sql = 'UPDATE wp_legacy SET post_title = "changed" WHERE ID = 8';
$myisam = call( 'code-run-sql', array( 'sql' => $myisam_sql, 'dry_run' => true ) );
check( 'MyISAM dry run identifies a non-rollbackable statement', is_array( $myisam ) && 'UPDATE' === $myisam['statement_type'] && false === $myisam['rollbackable'] && 'MyISAM' === $myisam['table_engines'][0]['engine'] && 7 === $myisam['matching_rows'], $myisam );

$ddl_sql = 'ALTER TABLE wp_posts ADD COLUMN x03_test INT';
$ddl = call( 'code-run-sql', array( 'sql' => $ddl_sql, 'dry_run' => true ) );
check( 'DDL dry run says not transactional', is_array( $ddl ) && 'ALTER' === $ddl['statement_type'] && 'not transactional' === $ddl['transactionality'], $ddl );

$db->fail_sql = true;
$sql_error = call( 'code-query-sql', x03_query_input( 'SELECT FAIL_SQL' ) );
$db->fail_sql = false;
$sql_error_json = is_array( $sql_error ) ? json_encode( $sql_error ) : '';
check( 'SQL errors are reported without database credentials', is_array( $sql_error ) && 'failed' === $sql_error['exit_state'] && false === strpos( $sql_error_json, 'x03-db-password' ) && false !== strpos( $sql_error_json, 'withheld' ), $sql_error );

$db->rows = array(
	(object) array( 'user_login' => 'alice', 'user_pass' => 'x03-password-hash', 'user_activation_key' => 'x03-activation-secret', 'session_tokens' => 'x03-session-secret', 'meta_key' => 'session_tokens', 'meta_value' => 'x03-meta-session-secret' ),
);
$masked = call( 'code-query-sql', x03_query_input( 'SELECT * FROM wp_users' ) );
$masked_json = is_array( $masked ) ? json_encode( $masked ) : '';
check( 'password, activation key, and session token columns are masked', is_array( $masked ) && false === strpos( $masked_json, 'x03-password-hash' ) && false === strpos( $masked_json, 'x03-activation-secret' ) && false === strpos( $masked_json, 'x03-session-secret' ) && false === strpos( $masked_json, 'x03-meta-session-secret' ), $masked );

$db->rows = array();
for ( $i = 0; $i < 520; $i++ ) {
	$db->rows[] = (object) array( 'id' => $i, 'payload' => str_repeat( 'z', 600 ) );
}
$bounded = call( 'code-query-sql', x03_query_input( 'SELECT * FROM wp_posts' ) );
$bounded_rows_json = is_array( $bounded ) && isset( $bounded['result']['rows'] ) ? json_encode( $bounded['result']['rows'] ) : '';
check( 'query results stay within 500 rows and 256 KB', is_array( $bounded ) && count( $bounded['result']['rows'] ) <= 500 && strlen( $bounded_rows_json ) <= 262144 && true === $bounded['result']['truncated'], is_array( $bounded ) ? $bounded['result'] : $bounded );

finish();
