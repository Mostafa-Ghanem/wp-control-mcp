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
if ( ! function_exists( 'add_option' ) ) {
	function add_option( $name, $value, $deprecated = '', $autoload = 'yes' ) {
		if ( array_key_exists( $name, $GLOBALS['wps']['options'] ) ) {
			return false;
		}
		$GLOBALS['wps']['options'][ $name ] = $value;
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
	public $in_transaction = false;
	public $read_only_writes = 0;
	public $fail_sql = false;
	public $count = 7;
	public $insert_id = 555; // Left over from the audit entry that the gate wrote before the statement.
	public $mysql = false;   // MySQL has no @@in_transaction.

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
			$this->in_transaction = true;
			return 0;
		}
		if ( 0 === strpos( $sql, 'SAVEPOINT' ) ) {
			return 0;
		}
		if ( 0 === strpos( $sql, 'RELEASE SAVEPOINT' ) ) {
			// Outside a transaction the savepoint is gone at once.
			$this->last_error = $this->in_transaction ? '' : 'SAVEPOINT wpcmcp_probe does not exist';
			return $this->in_transaction ? 0 : false;
		}
		if ( 1 === preg_match( '/\A\s*ROLLBACK\s*\z/i', $sql ) ) {
			$this->read_only = false;
			$this->in_transaction = false;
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

	public function get_var( $sql = null, $column = 0, $row = 0 ) {
		$this->queries[] = $sql;
		if ( $this->mysql ) {
			$this->last_error = "Unknown system variable 'in_transaction'";
			return null;
		}
		return $this->in_transaction ? '1' : '0';
	}
}

final class WPCMCP_Backup {
	public static function latest_verified( $max_age ) {
		return array( 'id' => 'x03-test-backup' );
	}
}

$GLOBALS['wps']['user'] = 7;
$GLOBALS['wps']['caps'] = array( 'wpcmcp_execute_code', 'manage_options' );
$GLOBALS['wps']['options']['admin_email'] = 'admin@example.test';
$GLOBALS['wpdb'] = new X03_SQL_DB();
ini_set( 'error_log', WPCMCP_CODE_LOG . '.php-error.log' );

need( 'modules/code-gate/class-wpcmcp-code-gate.php' );
WPCMCP_Code_Gate::boot();
check( 'the SQL test administrator can open the code gate', is_array( WPCMCP_Code_Gate::open_window( 'x03-test-password', 'x03-valid-nonce', 30 ) ) );
load_module( 'code-sql' );
manifest_check( 'code-sql' );
$sql_definitions = WPCMCP_Module_Registry::definitions();
check( 'both SQL abilities use the execution gate capability', isset( $sql_definitions[ WPT_PREFIX . 'code-query-sql' ], $sql_definitions[ WPT_PREFIX . 'code-run-sql' ] ) && 'wpcmcp_execute_code' === $sql_definitions[ WPT_PREFIX . 'code-query-sql' ]['capability'] && 'wpcmcp_execute_code' === $sql_definitions[ WPT_PREFIX . 'code-run-sql' ]['capability'] && 'danger' === $sql_definitions[ WPT_PREFIX . 'code-run-sql' ]['mode'] );
check( 'the SQL module does not grant execution to the service role', ! in_array( 'wpcmcp_execute_code', WPCMCP_Module_Registry::service_caps(), true ) );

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
foreach ( array(
	'SELECT 1 INTO OUTFILE "/tmp/x03"',
	'SELECT 1 INTO DUMPFILE "/tmp/x03"',
	'SELECT LOAD_FILE("/etc/passwd")',
	'SELECT SLEEP(1)',
	'SELECT BENCHMARK(2, 1 + 1)',
	'SELECT GET_LOCK("x03", 1)',
) as $unsafe_sql ) {
	x03_assert_refused( 'the read tool refuses file, delay, and lock functions', $unsafe_sql );
}

$db = $GLOBALS['wpdb'];
$db->queries = array();
$db->in_transaction = true;
$active_transaction = call( 'code-query-sql', x03_query_input( 'SELECT 1' ) );
$db->in_transaction = false;
check( 'an active caller transaction is left intact instead of being implicitly committed', is_array( $active_transaction ) && 'failed' === $active_transaction['exit_state'] && ! in_array( 'START TRANSACTION READ ONLY', $db->queries, true ) && ! in_array( 'ROLLBACK', $db->queries, true ), $active_transaction );

$db->queries = array();
$cte = 'WITH target AS (UPDATE wp_posts SET post_title = "changed") SELECT 1';
$cte_result = call( 'code-query-sql', x03_query_input( $cte ) );
check( 'the database rejects a write in a CTE inside a read-only transaction', is_array( $cte_result ) && 'failed' === $cte_result['exit_state'] && 1 === $db->read_only_writes && in_array( 'ROLLBACK', $db->queries, true ), $cte_result );

$update_without_where = call( 'code-run-sql', array( 'sql' => 'UPDATE wp_posts SET post_title = "changed"', 'dry_run' => true ) );
check( 'UPDATE without WHERE is refused unless all_rows is true', is_wp_error( $update_without_where ), $update_without_where );
$all_rows_sql = 'UPDATE wp_posts SET post_title = "changed"';
$all_rows_preview = call( 'code-run-sql', array( 'sql' => $all_rows_sql, 'dry_run' => true, 'all_rows' => true ) );
check( 'all_rows true permits an explicit whole-table dry run', is_array( $all_rows_preview ) && 7 === $all_rows_preview['matching_rows'], $all_rows_preview );

$myisam_sql = 'UPDATE wp_legacy SET post_title = "changed" WHERE ID = 8';
$myisam = call( 'code-run-sql', array( 'sql' => $myisam_sql, 'dry_run' => true ) );
check( 'MyISAM dry run identifies a non-rollbackable statement', is_array( $myisam ) && 'UPDATE' === $myisam['statement_type'] && false === $myisam['rollbackable'] && 'MyISAM' === $myisam['table_engines'][0]['engine'] && 7 === $myisam['matching_rows'], $myisam );

$ddl_sql = 'ALTER TABLE wp_posts ADD COLUMN x03_test INT';
$ddl = call( 'code-run-sql', array( 'sql' => $ddl_sql, 'dry_run' => true ) );
check( 'DDL dry run says not transactional', is_array( $ddl ) && 'ALTER' === $ddl['statement_type'] && 'not transactional' === $ddl['transactionality'], $ddl );

$write_sql = 'UPDATE wp_posts SET post_title = "confirmed" WHERE ID = 8';
$write = call( 'code-run-sql', x03_query_input( $write_sql ) );
$sql_audits = audits();
$last_sql_audit = end( $sql_audits );
check( 'a confirmed write passes through the gate and returns its run id', is_array( $write ) && 'success' === $write['exit_state'] && false === $write['read_only'] && is_array( $last_sql_audit ) && 'sql' === $last_sql_audit['kind'], $write );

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
$db->rows = array( (object) array( 'secret_alias' => 'x03-aliased-password-hash' ) );
$aliased = call( 'code-query-sql', x03_query_input( 'SELECT user_pass AS secret_alias FROM wp_users' ) );
$aliased_json = is_array( $aliased ) ? json_encode( $aliased ) : '';
check( 'aliases cannot expose a sensitive source column', is_array( $aliased ) && false === strpos( $aliased_json, 'x03-aliased-password-hash' ), $aliased );

$db->rows = array();
for ( $i = 0; $i < 520; $i++ ) {
	$db->rows[] = (object) array( 'id' => $i, 'payload' => str_repeat( 'z', 600 ) );
}
$bounded = call( 'code-query-sql', x03_query_input( 'SELECT * FROM wp_posts' ) );
$bounded_rows_json = is_array( $bounded ) && isset( $bounded['result']['rows'] ) ? json_encode( $bounded['result']['rows'] ) : '';
$bounded_result_json = is_array( $bounded ) && isset( $bounded['result'] ) ? json_encode( $bounded['result'] ) : '';
check( 'query results stay within 500 rows and 256 KB', is_array( $bounded ) && count( $bounded['result']['rows'] ) <= 500 && strlen( $bounded_rows_json ) <= 262144 && strlen( $bounded_result_json ) <= 262144 && true === $bounded['result']['truncated'], is_array( $bounded ) ? $bounded['result'] : $bounded );


/* Review: other ways to write the same thing, MySQL, and answers that promise too much. */
function x03_run( $sql, $extra = array() ) { return call( 'code-run-sql', x03_query_input( $sql, $extra ) ); }
function x03_dry( $sql, $extra = array() ) { return call( 'code-run-sql', array_merge( array( 'sql' => $sql, 'dry_run' => true ), $extra ) ); }
function x03_code( $result ) { return is_wp_error( $result ) ? $result->get_error_code() : ''; }

$db->rows = array();
$x03_bad = array();
foreach ( array( 'SELECT `SLEEP`(5)', 'SELECT `benchmark` (2, 1)', 'SELECT "LOAD_FILE"("/etc/passwd")', 'SELECT `GET_LOCK`("x", 1)' ) as $sql ) {
	$result = call( 'code-query-sql', x03_query_input( $sql ) );
	if ( 'wpcmcp_code_sql_read_feature_forbidden' !== x03_code( $result ) ) { $x03_bad[ $sql ] = $result; }
}
check( 'quoting the name of a forbidden function does not hide it', array() === $x03_bad, $x03_bad );

$x03_bad = array();
foreach ( array(
	'UPDATE wp_posts SET post_title = @where',
	'UPDATE wp_posts SET wp_posts.where = 1',
	"UPDATE wp_posts \xC3\xA9where SET post_title = 1",
	'UPDATE wp_posts 1where SET post_title = 1',
) as $sql ) {
	$result = x03_dry( $sql );
	if ( 'wpcmcp_code_sql_where_required' !== x03_code( $result ) ) { $x03_bad[ $sql ] = $result; }
}
check( 'a variable, column, or alias with "where" in its name is not a WHERE clause', array() === $x03_bad, $x03_bad );

$x03_bad = array();
$db->queries = array();
foreach ( array(
	"EXECUTE IMMEDIATE 'DELETE FROM wp_posts'",
	"PREPARE s FROM 'DELETE FROM wp_posts'",
	'ANALYZE UPDATE wp_posts SET post_title = 1',
	'ANALYZE FORMAT=JSON DELETE FROM wp_posts',
	'SET STATEMENT max_statement_time = 1 FOR DELETE FROM wp_posts',
	'BEGIN', 'START TRANSACTION', 'COMMIT', 'ROLLBACK', 'XA START "x"',
	'SET autocommit = 0', 'SET SESSION sql_log_bin = 0', 'SET GLOBAL max_connections = 5, autocommit = 0',
	'LOCK TABLES wp_posts READ', 'FLUSH TABLES WITH READ LOCK', 'USE other_database',
) as $sql ) {
	$result = x03_run( $sql );
	if ( 'wpcmcp_code_sql_statement_forbidden' !== x03_code( $result ) ) { $x03_bad[ $sql ] = $result; }
}
check( 'statements that hide another one, or would change the connection of the audit log, are refused', array() === $x03_bad && array() === $db->queries, $x03_bad );
$x03_ok = array( x03_run( 'SET GLOBAL max_connections = 50' ), x03_run( 'ANALYZE TABLE wp_posts' ), x03_run( 'FLUSH TABLES' ) );
check( 'server settings and table maintenance still run', array( 'success', 'success', 'success' ) === array_column( array_filter( $x03_ok, 'is_array' ), 'exit_state' ), $x03_ok );

$db->mysql = true;
$db->queries = array();
$x03_mysql = call( 'code-query-sql', x03_query_input( 'SELECT 1' ) );
check( 'the read tool works on MySQL, which has no in_transaction variable', is_array( $x03_mysql ) && 'success' === $x03_mysql['exit_state'] && in_array( 'START TRANSACTION READ ONLY', $db->queries, true ), $x03_mysql );
$db->queries = array();
$db->in_transaction = true;
$x03_mysql = call( 'code-query-sql', x03_query_input( 'SELECT 1' ) );
$db->in_transaction = false;
$db->mysql = false;
check( 'an active transaction on MySQL is found, left intact, and named in the error', is_array( $x03_mysql ) && 'failed' === $x03_mysql['exit_state'] && ! in_array( 'START TRANSACTION READ ONLY', $db->queries, true ) && false !== strpos( $x03_mysql['result']['error'], 'already active' ), $x03_mysql );

$x03_bad = array();
foreach ( array(
	'SELECT 1, 2, 3 UNION ALL SELECT * FROM wp_users',
	'WITH t (a, b, c) AS (SELECT * FROM wp_users) SELECT * FROM t',
	'SELECT * FROM (SELECT * FROM wp_users) AS t (a, b, c)',
	'SELECT 1, 2, 3 UNION TABLE wp_users',
	"SELECT 1 AS 'user_pass', 2, 3 UNION SELECT * FROM wp_users",
	'SELECT 1, 2, 3, 4 UNION SELECT * FROM wp_usermeta',
	"SELECT 1 AS 'meta_key', 2 AS 'meta_value', 3, 4 UNION SELECT * FROM wp_usermeta",
) as $sql ) {
	$db->rows = array( (object) array( 'a' => 'alice', 'b' => 'x03-renamed-secret' ) );
	if ( false !== strpos( $sql, "'user_pass'" ) ) { $db->rows = array( (object) array( 'user_pass' => 1, 'b' => 'x03-renamed-secret' ) ); }
	if ( false !== strpos( $sql, "'meta_key'" ) ) { $db->rows = array( (object) array( 'meta_key' => 1, 'meta_value' => 2, 'b' => 'x03-renamed-secret' ) ); }
	foreach ( array( call( 'code-query-sql', x03_query_input( $sql ) ), x03_run( $sql ) ) as $result ) {
		if ( ! is_array( $result ) || false !== strpos( json_encode( $result ), 'x03-renamed-secret' ) ) { $x03_bad[ $sql ] = $result; }
	}
}
check( 'secret columns stay masked when a UNION or a column list renames them', array() === $x03_bad, $x03_bad );
$db->rows = array( (object) array( 'user_login' => 'alice', 'user_pass' => 'x03-hash' ) );
$x03_plain = call( 'code-query-sql', x03_query_input( 'SELECT u.* FROM wp_users u JOIN wp_posts p ON p.post_author = u.ID' ) );
check( 'an ordinary users query still shows the other columns', is_array( $x03_plain ) && 'alice' === $x03_plain['result']['rows'][0]['user_login'] && '[REDACTED]' === $x03_plain['result']['rows'][0]['user_pass'], $x03_plain );

$db->rows = array();
$db->queries = array();
call( 'code-query-sql', x03_query_input( 'SELECT * FROM wp_posts' ) );
$x03_limit = array_search( 'SET SESSION sql_select_limit = 501', $db->queries, true );
$x03_query = array_search( 'SELECT * FROM wp_posts', $db->queries, true );
$x03_reset = array_search( 'SET SESSION sql_select_limit = DEFAULT', $db->queries, true );
check( 'the server stops after 501 rows, so a large table does not fill the PHP memory', false !== $x03_limit && $x03_limit < $x03_query && $x03_query < $x03_reset, $db->queries );
$db->queries = array();
x03_run( 'SELECT * FROM wp_posts INTO OUTFILE "/tmp/x03"' );
check( 'the row limit does not cut a SELECT ... INTO', in_array( 'SELECT * FROM wp_posts INTO OUTFILE "/tmp/x03"', $db->queries, true ) && array() === preg_grep( '/sql_select_limit/', $db->queries ), $db->queries );

$x03_bad = array();
foreach ( array(
	'UPDATE wp_posts p, wp_legacy l SET l.x = 1 WHERE p.ID = l.ID',
	'UPDATE wp_posts AS p, wp_legacy AS l SET l.x = 1 WHERE p.ID = l.ID',
	'DELETE p, l FROM wp_posts p, wp_legacy l WHERE p.ID = l.ID',
	'UPDATE wp_posts p JOIN (wp_legacy l, wp_posts q) SET l.x = 1 WHERE p.ID = l.ID',
) as $sql ) {
	$result = x03_dry( $sql );
	if ( ! is_array( $result ) || false !== $result['rollbackable'] ) { $x03_bad[ $sql ] = $result; }
}
check( 'a MyISAM table behind an alias or in parentheses is not reported as rollbackable', array() === $x03_bad, $x03_bad );
$x03_insert = x03_dry( 'INSERT wp_legacy VALUES (1)' );
check( 'INSERT without INTO still names its table', is_array( $x03_insert ) && 'MyISAM' === ( $x03_insert['table_engines'][0]['engine'] ?? '' ), $x03_insert );
$x03_inno = x03_dry( 'UPDATE wp_posts p SET p.post_title = 1 WHERE p.ID = 8' );
check( 'an InnoDB dry run says that a finished statement is final', is_array( $x03_inno ) && true === $x03_inno['rollbackable'] && false !== strpos( implode( ' ', $x03_inno['warnings'] ), 'committed at once' ), $x03_inno );

$x03_update = x03_run( 'UPDATE wp_posts SET post_title = 1 WHERE ID = 9' );
$x03_added  = x03_run( 'INSERT INTO wp_posts (ID) VALUES (9)' );
check( 'insert_id is given for an INSERT and not left over from another query', is_array( $x03_update ) && null === $x03_update['result']['insert_id'] && 555 === $x03_added['result']['insert_id'], $x03_update );
$x03_cte = x03_run( 'WITH t AS (SELECT 1 AS id) UPDATE wp_posts JOIN t ON t.id = wp_posts.ID SET post_title = 1 WHERE t.id = 1' );
check( 'affected_rows is null when WordPress does not count them', is_array( $x03_cte ) && null === $x03_cte['result']['affected_rows'], $x03_cte );
$db->fail_sql = true;
$x03_failed = x03_run( 'UPDATE wp_legacy SET x = 1 WHERE ID > 1' );
$db->fail_sql = false;
check( 'a failed write says that a MyISAM table may be partly changed', is_array( $x03_failed ) && 'failed' === $x03_failed['exit_state'] && false !== strpos( $x03_failed['result']['error'], 'part of the change' ), $x03_failed );

finish();
