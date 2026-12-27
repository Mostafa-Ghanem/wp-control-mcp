<?php
/** X02: PHP snippets are pre-parsed, bounded, and still pass through X01's gate. */
$x02_phase = isset( $argv[1] ) ? (string) $argv[1] : '';
$x02_result_path = isset( $argv[2] ) ? (string) $argv[2] : '';
$x02_root = 'child' === $x02_phase && isset( $argv[4] ) ? (string) $argv[4] : rtrim( sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'wpcmcp-x02-' . getmypid();
if ( ! is_dir( $x02_root ) ) {
	mkdir( $x02_root, 0700, true );
}
if ( ! defined( 'WPCMCP_ALLOW_CODE_EXECUTION' ) ) {
	define( 'WPCMCP_ALLOW_CODE_EXECUTION', 'lock-constant' !== $x02_phase && 'lock-constant' !== $x02_result_path );
}
if ( ! defined( 'WPCMCP_CODE_LOG' ) ) {
	define( 'WPCMCP_CODE_LOG', $x02_root . DIRECTORY_SEPARATOR . 'code-gate.log' );
}
if ( ! defined( 'WPCMCP_BACKUP_DIR' ) ) {
	define( 'WPCMCP_BACKUP_DIR', $x02_root . DIRECTORY_SEPARATOR . 'backups' );
}
if ( ! defined( 'DB_PASSWORD' ) ) {
	define( 'DB_PASSWORD', 'x02-db-password-secret' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
	define( 'AUTH_KEY', 'x02-auth-key-secret' );
}

require_once __DIR__ . '/../lib/harness.php';
ini_set( 'error_log', WPCMCP_CODE_LOG . '.php-error.log' );

if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() {
		$id   = get_current_user_id();
		$data = isset( $GLOBALS['wps']['x02_users'][ $id ] ) ? $GLOBALS['wps']['x02_users'][ $id ] : array();
		return (object) array(
			'ID'         => $id,
			'roles'      => isset( $data['roles'] ) ? $data['roles'] : array(),
			'caps'       => isset( $data['direct'] ) ? array_fill_keys( $data['direct'], true ) : array(),
			'allcaps'    => isset( $data['caps'] ) ? array_fill_keys( $data['caps'], true ) : array(),
			'user_pass'  => isset( $data['password'] ) ? $data['password'] : '',
			'user_login' => isset( $data['login'] ) ? $data['login'] : 'x02-admin',
		);
	}
}
if ( ! function_exists( 'get_users' ) ) {
	function get_users( $args = array() ) {
		$out = array();
		foreach ( $GLOBALS['wps']['x02_users'] as $id => $data ) {
			if ( in_array( $args['capability'], $data['caps'], true ) ) {
				$out[] = (string) $id;
			}
		}
		return array_slice( $out, 0, $args['number'] );
	}
}
if ( ! function_exists( 'get_site_option' ) ) {
	function get_site_option( $name, $default = false ) { return get_option( $name, $default ); }
}
if ( ! function_exists( 'wp_verify_nonce' ) ) {
	function wp_verify_nonce( $nonce, $action = -1 ) { return 'x02-valid-nonce' === $nonce && 'wpcmcp-code-gate-window' === $action ? 1 : false; }
}
if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) { return 'x02-only-test-salt'; }
}
if ( ! function_exists( 'wp_check_password' ) ) {
	function wp_check_password( $password, $hash, $user_id = 0 ) { return hash_equals( (string) $hash, (string) $password ); }
}
if ( ! function_exists( 'wp_mail' ) ) {
	function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) { return true; }
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir( $time = null, $create_dir = true, $refresh_cache = false ) { return array( 'basedir' => $GLOBALS['x02_root'] . DIRECTORY_SEPARATOR . 'uploads', 'baseurl' => 'https://example.test/uploads', 'error' => false ); }
}
if ( ! function_exists( 'add_option' ) ) {
	function add_option( $name, $value, $deprecated = '', $autoload = 'yes' ) {
		if ( array_key_exists( $name, $GLOBALS['wps']['options'] ) ) { return false; }
		$GLOBALS['wps']['options'][ $name ] = $value;
		return true;
	}
}
if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() { return ! empty( $GLOBALS['wps']['x02_multisite'] ); }
}
if ( ! function_exists( 'is_super_admin' ) ) {
	function is_super_admin( $user_id = false ) { return ! empty( $GLOBALS['wps']['x02_super_admins'][ $user_id ? $user_id : get_current_user_id() ] ); }
}
if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $display = true ) { return '<input type="hidden" name="' . esc_attr( $name ) . '" value="x02-valid-nonce">'; }
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
}
if ( ! function_exists( 'add_submenu_page' ) ) {
	function add_submenu_page( $parent, $page_title, $menu_title, $capability, $slug, $callback = '' ) { return $slug; }
}

if ( ! function_exists( 'wp_set_current_user' ) ) {
	function wp_set_current_user( $id, $name = '' ) { $GLOBALS['wps']['user'] = (int) $id; return wp_get_current_user(); }
}

function x02_set_user( $id = 7, $roles = array( 'administrator' ), $caps = array( 'manage_options', 'wpcmcp_execute_code' ), $direct = null ) {
	$GLOBALS['wps']['user']    = $id;
	$GLOBALS['wps']['caps']    = null;
	$GLOBALS['wps']['denied']  = array();
	$GLOBALS['wps']['x02_users'][ $id ] = array(
		'roles'    => $roles,
		'caps'     => $caps,
		'direct'   => null === $direct ? $caps : $direct,
		'password' => 'x02-correct-password',
		'login'    => 'x02-user-' . $id,
	);
	$GLOBALS['wps']['options']['admin_email'] = 'site-admin@example.test';
	$GLOBALS['x02_root'] = $GLOBALS['x02_root'] ?? dirname( WPCMCP_CODE_LOG );
	if ( ! is_dir( wp_upload_dir()['basedir'] ) ) { mkdir( wp_upload_dir()['basedir'], 0700, true ); }
	$_SERVER['REMOTE_ADDR'] = '192.0.2.8';
}

function x02_open_window() {
	return WPCMCP_Code_Gate::handle_admin_request(
		array(
			'wpcmcp_code_gate_action' => 'open',
			'_wpnonce'                => 'x02-valid-nonce',
			'password'                => 'x02-correct-password',
			'minutes'                 => 30,
		)
	);
}

function x02_write_backup( $age_seconds = 0 ) {
	$id  = substr( hash( 'sha256', uniqid( 'x02-', true ) ), 0, 24 );
	$dir = WPCMCP_BACKUP_DIR . DIRECTORY_SEPARATOR . $id;
	if ( ! is_dir( $dir ) ) { mkdir( $dir, 0700, true ); }
	$file_name = 't-' . substr( hash( 'sha256', $id ), 0, 16 ) . '.sql.gz';
	$bytes     = gzencode( "-- WPCMCP_ROWS:0\n" );
	file_put_contents( $dir . DIRECTORY_SEPARATOR . $file_name, $bytes );
	$manifest = array( 'id' => $id, 'tables' => array( 'wp_empty' => array( 'file' => $file_name, 'sha256' => hash( 'sha256', $bytes ), 'rows' => 0, 'bytes' => strlen( $bytes ) ) ) );
	$raw = wp_json_encode( $manifest );
	file_put_contents( $dir . DIRECTORY_SEPARATOR . 'manifest.json', $raw );
	$GLOBALS['wps']['options']['wpcmcp_backup_index'] = array( $id );
	$GLOBALS['wps']['options'][ 'wpcmcp_backup_job_' . $id ] = array(
		'id'                  => $id,
		'status'              => 'verified',
		'created_at'          => gmdate( 'c', time() - $age_seconds ),
		'verified_at'         => gmdate( 'c', time() - $age_seconds ),
		'manifest_sha256'     => hash( 'sha256', $raw ),
		'tables'              => array( array( 'name' => 'wp_empty' ) ),
		'tables_done'         => 1,
		'total_rows'          => 0,
		'total_bytes'         => strlen( $bytes ),
		'consistent_snapshot' => false,
		'storage_type'        => 'external',
		'error'               => '',
	);
	return $id;
}

function x02_input( $code, $extra = array() ) {
	return array_merge( array( 'code' => $code, 'confirm' => true, 'expected_code_sha256' => hash( 'sha256', $code ) ), $extra );
}

function x02_direct_call( $input ) {
	$name = WPT_PREFIX . 'code-run-php';
	$defs = WPCMCP_Module_Registry::definitions();
	return isset( $defs[ $name ]['callback'] ) ? call_user_func( $defs[ $name ]['callback'], $input ) : new WP_Error( 'test_ability_missing', 'code-run-php' );
}

function x02_code_logs() {
	$out = array();
	foreach ( audits() as $entry ) {
		if ( isset( $entry['source'] ) && 'code-gate' === $entry['source'] ) { $out[] = $entry; }
	}
	return $out;
}

function x02_child( $mode, $options = array() ) {
	$path = $GLOBALS['x02_root'] . DIRECTORY_SEPARATOR . 'child-' . $mode . '.json';
	$child_root = $GLOBALS['x02_root'] . DIRECTORY_SEPARATOR . 'child-root-' . $mode;
	$process = proc_open(
		array_merge( array( PHP_BINARY ), $options, array( realpath( __FILE__ ), 'child', $mode, $path, $child_root ) ),
		array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
		$pipes
	);
	if ( ! is_resource( $process ) ) { return array( 'exit' => -1, 'data' => null, 'text' => '' ); }
	fclose( $pipes[0] );
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$exit = proc_close( $process );
	$data = is_file( $path ) ? json_decode( file_get_contents( $path ), true ) : null;
	$log  = $child_root . DIRECTORY_SEPARATOR . 'code-gate.log';
	$log  = is_file( $log ) ? file_get_contents( $log ) : ''; // Also there when PHP died before the child could report.
	x02_remove_tree( $child_root );
	return array( 'exit' => $exit, 'data' => $data, 'log' => $log, 'text' => $stdout . $stderr );
}

function x02_remove_tree( $path ) {
	if ( ! is_dir( $path ) ) { if ( is_file( $path ) ) { @unlink( $path ); } return; }
	foreach ( scandir( $path ) as $item ) {
		if ( '.' === $item || '..' === $item ) { continue; }
		x02_remove_tree( $path . DIRECTORY_SEPARATOR . $item );
	}
	@rmdir( $path );
}

if ( 'child' !== $x02_phase ) {
	register_shutdown_function( static function () use ( $x02_root ) { x02_remove_tree( $x02_root ); } );
}
x02_set_user();
need( 'modules/code-gate/class-wpcmcp-code-gate.php' );
WPCMCP_Code_Gate::boot();
need( 'modules/backup/class-wpcmcp-backup.php' );
load_module( 'code-php' );
manifest_check( 'code-php' );

if ( 'child' === $x02_phase ) {
	if ( in_array( $x02_result_path, array( 'exit', 'fatal', 'loop', 'exit-large', 'exit-user', 'memory', 'memory-deep', 'memory-raised' ), true ) ) {
		$mode = $x02_result_path;
		$path = isset( $argv[3] ) ? (string) $argv[3] : '';
		x02_open_window();
		x02_write_backup();
		register_shutdown_function(
			static function () use ( $path ) {
				register_shutdown_function(
					static function () use ( $path ) {
						file_put_contents( $path, wp_json_encode( array( 'audits' => audits(), 'active' => get_option( WPCMCP_Code_Gate::OPT_ACTIVE, null ), 'log' => (string) file_get_contents( WPCMCP_CODE_LOG ) ) ) );
					}
				);
			}
		);
		$codes = array(
			'exit-large' => 'echo DB_PASSWORD, str_repeat( "x", 70000 ); exit;',
			'memory'     => 'echo str_repeat( "m", 70000 ); global $x02_fill; $x02_fill = array_fill( 0, 600000, 0 ); for ( $i = 0; true; $i++ ) { $x02_fill[ $i ] = str_repeat( "z", 200 ); }', // Fills the last page and, being global, still holds it at shutdown.
			'memory-deep' => 'echo str_repeat( "m", 70000 ); $o = null; while ( true ) { $n = new stdClass(); $n->p = $o; $o = $n; }',
			'memory-raised' => 'ini_set( "memory_limit", "256M" ); $GLOBALS["x02_fill"] = str_repeat( "z", 160000000 ); trigger_error( "fatal detail", E_USER_ERROR );',
			'exit-user'  => 'wp_set_current_user( 99 ); exit;',
		);
		$code = isset( $codes[ $mode ] ) ? $codes[ $mode ] : ( 'exit' === $mode ? 'echo "before-exit"; exit;' : ( 'fatal' === $mode ? 'trigger_error("fatal detail", E_USER_ERROR);' : 'while ( true ) { }' ) );
		x02_direct_call( x02_input( $code ) );
		exit( 3 );
	}

	x02_open_window();
	if ( 'lock-constant' === $x02_result_path ) {
		$GLOBALS['wps']['options']['WPCMCP_ALLOW_CODE_EXECUTION'] = true;
		$result = x02_direct_call( x02_input( 'return 1;' ) );
		$data   = array( 'code' => code( $result ), 'lock' => err( $result, 'lock' ) );
		file_put_contents( isset( $argv[3] ) ? $argv[3] : '', wp_json_encode( $data ) );
		exit( 0 );
	}
	if ( 'lock-capability' === $x02_result_path ) {
		x02_set_user( 7, array( 'administrator' ), array( 'manage_options' ) );
		$result = x02_direct_call( x02_input( 'return 1;' ) );
		$data   = array( 'code' => code( $result ), 'lock' => err( $result, 'lock' ) );
		file_put_contents( isset( $argv[3] ) ? $argv[3] : '', wp_json_encode( $data ) );
		exit( 0 );
	}
	exit( 4 );
}

if ( 'lock-constant' === $x02_phase ) {
	$GLOBALS['wps']['options']['WPCMCP_ALLOW_CODE_EXECUTION'] = true;
	$result = x02_direct_call( x02_input( 'return 1;' ) );
	check( 'database option cannot open X01 constant lock through PHP tool', 'wpcmcp_code_lock_closed' === code( $result ) && 'wp_config_constant' === err( $result, 'lock' ), $result );
	finish();
}

if ( 'child' === $x02_phase ) { finish(); }

// The actual module callback is used for every X01 gate case below.
$code = 'return "gate";';
$closed = x02_child( 'lock-constant' );
check( 'X01 constant lock is enforced through code-run-php', is_array( $closed['data'] ) && 'wpcmcp_code_lock_closed' === $closed['data']['code'] && 'wp_config_constant' === $closed['data']['lock'], $closed );
$capability = x02_child( 'lock-capability' );
check( 'X01 named administrator capability lock is enforced through code-run-php', is_array( $capability['data'] ) && 'wpcmcp_code_lock_closed' === $capability['data']['code'] && 'administrator_capability' === $capability['data']['lock'], $capability );

x02_open_window();
$window = get_option( WPCMCP_Code_Gate::OPT_WINDOW );
delete_option( WPCMCP_Code_Gate::OPT_WINDOW );
$result = x02_direct_call( x02_input( $code ) );
check( 'X01 admin-window lock is enforced through code-run-php', 'wpcmcp_code_lock_closed' === code( $result ) && 'admin_window' === err( $result, 'lock' ), $result );
x02_open_window();
$window = get_option( WPCMCP_Code_Gate::OPT_WINDOW );
$window['expires_at'] = time() - 1;
$window['signature'] = hash_hmac( 'sha256', $window['user_id'] . '|' . $window['opened_at'] . '|' . $window['expires_at'] . '|' . $window['nonce'], wp_salt( 'auth' ) );
update_option( WPCMCP_Code_Gate::OPT_WINDOW, $window );
$result = x02_direct_call( x02_input( $code ) );
check( 'X01 expired admin window is enforced through code-run-php', 'wpcmcp_code_lock_closed' === code( $result ) && 'admin_window' === err( $result, 'lock' ), $result );
x02_open_window();

x02_set_user( 7, array( 'administrator' ), array( 'manage_options', 'wpcmcp_execute_code' ), array( 'manage_options' ) );
$role_grant = x02_direct_call( x02_input( $code ) );
check( 'X01 capability granted by the administrator role does not open the PHP gate', 'wpcmcp_code_lock_closed' === code( $role_grant ) && 'administrator_capability' === err( $role_grant, 'lock' ), $role_grant );
x02_set_user();
x02_open_window();
$GLOBALS['wps']['x02_users'][8] = array( 'roles' => array( 'administrator' ), 'caps' => array( 'manage_options', 'wpcmcp_execute_code' ), 'direct' => array( 'manage_options', 'wpcmcp_execute_code' ), 'password' => 'x02-correct-password', 'login' => 'x02-user-8' );
$two_holders = x02_direct_call( x02_input( $code ) );
unset( $GLOBALS['wps']['x02_users'][8] );
check( 'X01 refuses PHP when another administrator holds the execution capability', 'wpcmcp_code_lock_closed' === code( $two_holders ) && 'administrator_capability' === err( $two_holders, 'lock' ), $two_holders );

$dry = x02_direct_call( x02_input( 'exec("not run"); return 8;', array( 'dry_run' => true ) ) );
check( 'dry run returns hash, syntax status, and risky calls without execution', is_array( $dry ) && true === $dry['dry_run'] && hash( 'sha256', 'exec("not run"); return 8;' ) === $dry['expected_code_sha256'] && true === $dry['syntax_valid'] && in_array( 'exec', $dry['risky_calls'], true ), $dry );
$GLOBALS['x02_dry_side_effect'] = 0;
foreach ( array( true, 1, '1' ) as $dry_value ) {
	$dry_form = x02_direct_call( x02_input( '$GLOBALS["x02_dry_side_effect"]++; return 1;', array( 'dry_run' => $dry_value ) ) );
	check( 'X01 dry_run form ' . json_encode( $dry_value ) . ' does not execute PHP', is_array( $dry_form ) && true === $dry_form['dry_run'] && 0 === $GLOBALS['x02_dry_side_effect'], $dry_form );
}
$bad_hash = x02_direct_call( x02_input( $code, array( 'expected_code_sha256' => hash( 'sha256', 'other code' ) ) ) );
check( 'X01 per-call code hash is enforced through code-run-php', 'wpcmcp_code_lock_closed' === code( $bad_hash ) && 'per_call_confirmation' === err( $bad_hash, 'lock' ), $bad_hash );
$unconfirmed = x02_direct_call( array( 'code' => $code, 'expected_code_sha256' => hash( 'sha256', $code ) ) );
check( 'X01 requires confirm=true through code-run-php', 'wpcmcp_code_lock_closed' === code( $unconfirmed ) && 'per_call_confirmation' === err( $unconfirmed, 'lock' ), $unconfirmed );

x02_set_user();
x02_open_window();
x02_write_backup();
$GLOBALS['wps']['x02_multisite'] = true;
$GLOBALS['wps']['x02_super_admins'][7] = false;
$multisite_denied = x02_direct_call( x02_input( $code ) );
check( 'X01 blocks a non-super-administrator on multisite through code-run-php', 'wpcmcp_code_lock_closed' === code( $multisite_denied ) && 'administrator_capability' === err( $multisite_denied, 'lock' ), $multisite_denied );
$GLOBALS['wps']['x02_super_admins'][7] = true;
$multisite_allowed = x02_direct_call( x02_input( 'return "multisite";' ) );
check( 'X01 allows a super-administrator on multisite through code-run-php', is_array( $multisite_allowed ) && 'multisite' === $multisite_allowed['return_value'], $multisite_allowed );
$GLOBALS['wps']['x02_multisite'] = false;
unset( $GLOBALS['wps']['x02_super_admins'][7] );

$GLOBALS['wps']['options']['wpcmcp_backup_index'] = array();
$no_backup = x02_direct_call( x02_input( $code ) );
check( 'X01 requires a recent verified backup for arbitrary PHP', 'wpcmcp_code_backup_required' === code( $no_backup ), $no_backup );
x02_write_backup( 16 * 60 );
$old_backup = x02_direct_call( x02_input( $code ) );
check( 'X01 refuses a 16-minute-old backup for arbitrary PHP', 'wpcmcp_code_backup_required' === code( $old_backup ), $old_backup );
x02_write_backup();

$GLOBALS['x02_side_effect'] = 0;
$GLOBALS['wps']['fail_insert'] = 'wpcmcp_audit';
$audit_failure = x02_direct_call( x02_input( '$GLOBALS["x02_side_effect"]++; return 1;' ) );
$GLOBALS['wps']['fail_insert'] = '';
check( 'X01 refuses execution when its started audit cannot be written', 'wpcmcp_code_audit_failed' === code( $audit_failure ) && 0 === $GLOBALS['x02_side_effect'], $audit_failure );

x02_set_user( 7, array( 'grenada_mcp_service' ), array( 'manage_options', 'wpcmcp_execute_code' ) );
$service = x02_direct_call( x02_input( $code ) );
check( 'X01 refuses the service user through code-run-php', 'wpcmcp_code_lock_closed' === code( $service ) && 'administrator_capability' === err( $service, 'lock' ), $service );
x02_set_user();
x02_open_window();
x02_write_backup();

$printed = 'echo "separate"; return array( "answer" => 42 );';
$result = call( 'code-run-php', x02_input( $printed ) );
check( 'PHP return value and captured output are separate', is_array( $result ) && 'separate' === $result['output'] && array( 'answer' => 42 ) === $result['return_value'] && 'success' === $result['exit_state'], $result );
$logs = x02_code_logs();
check( 'successful run has started and finished gate audit entries', count( $logs ) >= 2 && 'started' === $logs[ count( $logs ) - 2 ]['event'] && 'finished' === $logs[ count( $logs ) - 1 ]['event'], $logs );

$GLOBALS['x02_syntax_side_effect'] = 0;
$syntax = '$GLOBALS["x02_syntax_side_effect"]++; if (';
$before_logs = count( x02_code_logs() );
$syntax_result = call( 'code-run-php', x02_input( $syntax ) );
$syntax_logs = x02_code_logs();
check( 'syntax error is rejected by a non-executing X01 runner callback', 'wpcmcp_php_syntax_error' === code( $syntax_result ) && 0 === $GLOBALS['x02_syntax_side_effect'] && ( $before_logs + 2 ) === count( $syntax_logs ) && 'started' === $syntax_logs[ count( $syntax_logs ) - 2 ]['event'] && 'finished' === $syntax_logs[ count( $syntax_logs ) - 1 ]['event'], $syntax_result );
$syntax_dry = call( 'code-run-php', x02_input( $syntax, array( 'dry_run' => true ) ) );
check( 'syntax error is reported by dry run', is_array( $syntax_dry ) && false === $syntax_dry['syntax_valid'] && false !== strpos( $syntax_dry['syntax_error'], 'line' ), $syntax_dry );

$exception = call( 'code-run-php', x02_input( 'echo "before-exception"; throw new RuntimeException("private detail");' ) );
check( 'Throwable is caught and becomes a finished failed run', is_array( $exception ) && 'failed' === $exception['exit_state'] && 'before-exception' === $exception['output'] && 'wpcmcp_php_exception' === $exception['error_code'], $exception );
check( 'exception message does not reach the client', false === strpos( json_encode( $exception ), 'private detail' ), $exception );

$large = call( 'code-run-php', x02_input( 'echo str_repeat("x", 70000);' ) );
check( 'output above 64 KB is bounded and says it was truncated', is_array( $large ) && strlen( $large['output'] ) <= 65536 && true === $large['output_truncated'] && false !== strpos( $large['output'], '[output truncated]' ), is_array( $large ) ? array( strlen( $large['output'] ), $large['output_truncated'] ?? null, substr( $large['output'], -24 ) ) : $large );
$secret = call( 'code-run-php', x02_input( 'echo DB_PASSWORD;' ) );
check( 'printed DB_PASSWORD is masked before it reaches the result', is_array( $secret ) && false === strpos( $secret['output'], DB_PASSWORD ) && false !== strpos( $secret['output'], '[REDACTED]' ), $secret );

$exit = x02_child( 'exit' );
$exit_audits = is_array( $exit['data'] ) && isset( $exit['data']['audits'] ) ? $exit['data']['audits'] : array();
$exit_statuses = array_column( $exit_audits, 'status' );
check( 'exit leaves a finished audit entry and clears the active marker', in_array( 'finished', $exit_statuses, true ) && is_array( $exit['data'] ) && array_key_exists( 'active', $exit['data'] ) && null === $exit['data']['active'], array( 'exit' => $exit['exit'], 'statuses' => $exit_statuses, 'active' => $exit['data']['active'] ?? 'missing', 'last' => $exit_audits ? end( $exit_audits ) : null, 'text' => $exit['text'] ) );
$fatal = x02_child( 'fatal' );
$fatal_statuses = is_array( $fatal['data'] ) && isset( $fatal['data']['audits'] ) ? array_column( $fatal['data']['audits'], 'status' ) : array();
check( 'fatal error is recorded by the shutdown handler', in_array( 'failed', $fatal_statuses, true ) && is_array( $fatal['data'] ) && array_key_exists( 'active', $fatal['data'] ) && null === $fatal['data']['active'], array( 'exit' => $fatal['exit'], 'statuses' => $fatal_statuses, 'active' => $fatal['data']['active'] ?? 'missing', 'last_error' => isset( $fatal['data']['audits'] ) ? end( $fatal['data']['audits'] )['error'] : null, 'text' => $fatal['text'] ) );
$loop = x02_child( 'loop' );
$loop_statuses = is_array( $loop['data'] ) && isset( $loop['data']['audits'] ) ? array_column( $loop['data']['audits'], 'status' ) : array();
check( 'time limit stops an endless loop and the shutdown handler records it', in_array( 'failed', $loop_statuses, true ) && is_array( $loop['data'] ) && array_key_exists( 'active', $loop['data'] ) && null === $loop['data']['active'], array( 'exit' => $loop['exit'], 'statuses' => $loop_statuses, 'active' => $loop['data']['active'] ?? 'missing', 'last_error' => isset( $loop['data']['audits'] ) ? end( $loop['data']['audits'] )['error'] : null, 'text' => $loop['text'] ) );

check( 'service role is not granted code execution by module registration', ! in_array( 'wpcmcp_execute_code', WPCMCP_Module_Registry::service_caps(), true ) );

/* Review: the record of a call that ends the request, secrets at the cut, and code that runs after the snippet. */
function x02_last_event( $entries ) {
	$out = array();
	foreach ( (array) $entries as $entry ) { if ( isset( $entry['event'] ) && 'finished' === $entry['event'] ) { $out = $entry; } }
	return $out;
}
function x02_log_events( $child ) {
	return array_map( static function ( $line ) { return json_decode( $line, true ); }, array_filter( explode( "\n", (string) ( $child['data']['log'] ?? '' ) ) ) );
}
$x02_last = x02_last_event( $exit_audits );
check( 'the audit entry after exit holds the run ID, code, user, exit state, and output, like any finished call', 'exited' === ( $x02_last['exit_state'] ?? '' ) && 'before-exit' === ( $x02_last['output'] ?? '' ) && 'echo "before-exit"; exit;' === ( $x02_last['code'] ?? '' ) && 'php' === ( $x02_last['kind'] ?? '' ) && '192.0.2.8' === ( $x02_last['ip'] ?? '' ) && ! empty( $x02_last['run_id'] ), $x02_last );
$x02_log = x02_last_event( x02_log_events( $exit ) );
check( 'the end after exit is also in the log file outside the web root', 'exited' === ( $x02_log['exit_state'] ?? '' ) && ( $x02_last['run_id'] ?? 1 ) === ( $x02_log['run_id'] ?? 2 ), $x02_log );
$x02_last = x02_last_event( $fatal['data']['audits'] ?? array() );
check( 'a fatal error is recorded with its message', 'fatal' === ( $x02_last['exit_state'] ?? '' ) && false !== strpos( $x02_last['fatal_message'] ?? '', 'fatal detail' ), $x02_last );
$x02_large = x02_child( 'exit-large' );
$x02_last  = x02_last_event( $x02_large['data']['audits'] ?? array() );
check( 'output before exit is masked, cut to 64 KB, and says so', strlen( $x02_last['output'] ?? '' ) > 60000 && strlen( $x02_last['output'] ) <= 65536 && 0 === strpos( $x02_last['output'], '[REDACTED]xxx' ) && false !== strpos( $x02_last['output'], '[output truncated]' ), array( strlen( $x02_last['output'] ?? '' ), substr( $x02_last['output'] ?? '', 0, 40 ) ) );
$x02_user = x02_child( 'exit-user' );
$x02_last = x02_last_event( $x02_user['data']['audits'] ?? array() );
check( 'the end is recorded for the administrator who sent the code, also when the snippet switches the user and exits', 7 === ( $x02_last['user_id'] ?? 0 ) && 7 === ( $x02_last['actor_user_id'] ?? 0 ), $x02_last );

// A finite limit, as on a normal host: the used memory is then above the limit that the plugin restores.
$x02_limit = array( '-d', 'memory_limit=128M' );
// Some PHP builds end the process on a memory error without calling any shutdown function. Nothing can write the end then.
$x02_probe = proc_open( array_merge( array( PHP_BINARY ), $x02_limit, array( '-r', 'register_shutdown_function( static function () { echo "shutdown-ran"; } ); $a = str_repeat( "x", 200000000 );' ) ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $x02_pipes );
$x02_survives = false !== strpos( stream_get_contents( $x02_pipes[1] ), 'shutdown-ran' );
proc_close( $x02_probe );
$x02_events = static function ( $child ) {
	return array_map( static function ( $line ) { $entry = json_decode( $line, true ); return ( $entry['event'] ?? '' ) . ':' . ( $entry['exit_state'] ?? '' ); }, array_values( array_filter( explode( "\n", $child['log'] ) ) ) );
};

$x02_memory = x02_child( 'memory', $x02_limit );
$x02_last   = x02_last_event( $x02_memory['data']['audits'] ?? array() );
if ( ! $x02_survives ) {
	// Only the started record is left. The marker stays with it, so the gate reports an unknown outcome (tested in X01).
	check( 'when PHP dies on a memory error, the started record stays and no end is invented', null === $x02_memory['data'] && array( 'started:running' ) === $x02_events( $x02_memory ), array( substr( $x02_memory['text'], -300 ), $x02_events( $x02_memory ) ) );
} else {
	check( 'a snippet that uses up the memory still leaves a full record', 'fatal' === ( $x02_last['exit_state'] ?? '' ) && false !== strpos( $x02_last['fatal_message'] ?? '', 'memory' ) && array_key_exists( 'active', (array) $x02_memory['data'] ) && null === $x02_memory['data']['active'], array( substr( $x02_memory['text'], -300 ), array_diff_key( $x02_last, array( 'output' => 1 ) ) ) );
}
$x02_raised = x02_last_event( x02_child( 'memory-raised', $x02_limit )['data']['audits'] ?? array() );
check( 'a fatal error is recorded as fatal when the snippet holds more memory than the limit that is restored', 'fatal' === ( $x02_raised['exit_state'] ?? '' ) && false !== strpos( $x02_raised['fatal_message'] ?? '', 'fatal detail' ), $x02_raised );
// PHP can overflow its own stack when it frees a very deep structure. The run may then have no end, but never a wrong one.
$x02_deep = $x02_events( x02_child( 'memory-deep', $x02_limit ) );
check( 'a memory error in a deep structure is never recorded as a normal end', in_array( $x02_deep, array( array( 'started:running' ), array( 'started:running', 'finished:fatal' ) ), true ), $x02_deep );

$x02_switched = call( 'code-run-php', x02_input( 'wp_set_current_user( 99 ); return get_current_user_id();' ) );
$x02_logs = x02_code_logs();
check( 'a snippet that switches the user does not change who is logged, or who the request goes on as', is_array( $x02_switched ) && 99 === $x02_switched['return_value'] && 7 === get_current_user_id() && 7 === end( $x02_logs )['user_id'], array( get_current_user_id(), end( $x02_logs ) ) );
$GLOBALS['wps']['user'] = 7;

$x02_bad = array();
foreach ( array( 65536 - 12, 65536 - 19 - 12, 65536 - 19 - 5 ) as $before ) {
	$result = call( 'code-run-php', x02_input( 'echo str_repeat( "-", ' . $before . ' ), DB_PASSWORD, str_repeat( "-", 90000 );' ) );
	if ( ! is_array( $result ) || false !== strpos( $result['output'], 'x02' ) || true !== $result['output_truncated'] || strlen( $result['output'] ) > 65536 ) { $x02_bad[ $before ] = is_array( $result ) ? substr( $result['output'], -60 ) : $result; }
}
$result = call( 'code-run-php', x02_input( 'echo str_repeat( DB_PASSWORD . " ", 9000 );' ) );
if ( ! is_array( $result ) || false !== strpos( $result['output'], 'x02' ) ) { $x02_bad['many'] = is_array( $result ) ? substr( $result['output'], -60 ) : $result; }
check( 'the cut does not leave the first part of a secret unmasked', array() === $x02_bad, $x02_bad );

$x02_object = 'return new class implements JsonSerializable { #[ReturnTypeWillChange]
public function jsonSerialize() { echo "from-json"; %s return array( "ok" => 1 ); } public function __destruct() { echo "from-destruct"; } };';
ob_start();
try { $result = call( 'code-run-php', x02_input( sprintf( $x02_object, '' ) ) ); } catch ( Throwable $e ) { $result = get_class( $e ); }
$x02_leak = ob_get_clean();
check( 'code of the returned object runs while the output is captured', is_array( $result ) && array( 'ok' => 1 ) === $result['return_value'] && 'from-jsonfrom-destruct' === $result['output'] && '' === $x02_leak, array( $result, $x02_leak ) );
ob_start();
try { $result = call( 'code-run-php', x02_input( sprintf( $x02_object, 'throw new RuntimeException( "private detail" );' ) ) ); } catch ( Throwable $e ) { $result = get_class( $e ); }
ob_end_clean();
check( 'an exception of the returned object is caught like one of the snippet', is_array( $result ) && 'failed' === $result['exit_state'] && 'wpcmcp_php_exception' === $result['error_code'] && false === $result['return_value_available'], $result );

$result = call( 'code-run-php', x02_input( 'return str_repeat( "y", 70000 );' ) );
check( 'a return value over 64 KB is left out and says so', is_array( $result ) && 'success' === $result['exit_state'] && null === $result['return_value'] && false === $result['return_value_available'] && true === ( $result['return_value_too_large'] ?? null ), is_array( $result ) ? array_diff_key( $result, array( 'return_value' => 1 ) ) : $result );

$result = call( 'code-run-php', x02_input( '$f = "phpinfo"; $f(); $x = `ls`; wp_create_user( 1, 2 ); $wpdb->delete( "t", array() ); exit;', array( 'dry_run' => true ) ) );
check( 'the risk list names exit, backticks, variable functions, new users, and database deletes', is_array( $result ) && array() === array_diff( array( 'exit', 'shell_exec', 'variable function call', 'wp_create_user', 'delete' ), $result['risky_calls'] ), $result );

finish();
