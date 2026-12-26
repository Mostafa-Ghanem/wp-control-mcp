<?php
/** X04: WP-CLI is an argument-array process behind the shared code gate. */
$x04_phase = isset( $argv[1] ) ? (string) $argv[1] : '';
$x04_root  = rtrim( sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'wpcmcp-x04-' . getmypid();
if ( ! is_dir( $x04_root ) ) {
	mkdir( $x04_root, 0700, true );
}
if ( ! defined( 'WPCMCP_ALLOW_CODE_EXECUTION' ) ) {
	define( 'WPCMCP_ALLOW_CODE_EXECUTION', true );
}
if ( ! defined( 'WPCMCP_CODE_LOG' ) ) {
	define( 'WPCMCP_CODE_LOG', $x04_root . DIRECTORY_SEPARATOR . 'code-gate.log' );
}
if ( ! defined( 'WPCMCP_BACKUP_DIR' ) ) {
	define( 'WPCMCP_BACKUP_DIR', $x04_root . DIRECTORY_SEPARATOR . 'backups' );
}
if ( 'missing-path' !== $x04_phase && ! defined( 'WPCMCP_WPCLI_PATH' ) ) {
	define( 'WPCMCP_WPCLI_PATH', PHP_BINARY );
}
if ( ! defined( 'DB_PASSWORD' ) ) {
	define( 'DB_PASSWORD', 'x04-database-password-value' );
}

require_once __DIR__ . '/../lib/harness.php';

if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() {
		return (object) array(
			'ID'       => get_current_user_id(),
			'roles'    => array( 'administrator' ),
			'caps'     => array( 'wpcmcp_execute_code' => true ),
			'allcaps'  => array( 'manage_options' => true, 'wpcmcp_execute_code' => true ),
			'user_login' => 'x04-admin',
		);
	}
}
if ( ! function_exists( 'get_users' ) ) {
	function get_users( $args = array() ) {
		return isset( $args['capability'] ) && 'wpcmcp_execute_code' === $args['capability'] ? array( get_current_user_id() ) : array();
	}
}
if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) {
		return 'x04-only-test-salt';
	}
}
if ( ! function_exists( 'get_site_option' ) ) {
	function get_site_option( $name, $default = false ) {
		return get_option( $name, $default );
	}
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir( $time = null, $create_dir = true, $refresh_cache = false ) {
		return array( 'basedir' => sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'wpcmcp-x04-uploads', 'error' => false );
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

function x04_open_window() {
	$now = time();
	$window = array(
		'user_id'    => get_current_user_id(),
		'opened_at'  => $now,
		'expires_at' => $now + 1800,
		'nonce'      => 'x04-test-window',
	);
	$payload = $window['user_id'] . '|' . $window['opened_at'] . '|' . $window['expires_at'] . '|' . $window['nonce'];
	$window['signature'] = hash_hmac( 'sha256', $payload, wp_salt( 'auth' ) );
	update_option( 'wpcmcp_code_gate_window', $window );
}

function x04_code( $arguments ) {
	return wp_json_encode( $arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
}

function x04_input( $arguments, $extra = array() ) {
	return array_merge(
		array(
			'arguments'             => $arguments,
			'confirm'               => true,
			'expected_code_sha256' => hash( 'sha256', x04_code( $arguments ) ),
		),
		$extra
	);
}

function x04_write_backup() {
	$id = str_repeat( 'c', 24 );
	$dir = WPCMCP_BACKUP_DIR . DIRECTORY_SEPARATOR . $id;
	if ( ! is_dir( $dir ) ) {
		mkdir( $dir, 0700, true );
	}
	$file_name = 't-' . str_repeat( 'd', 16 ) . '.sql.gz';
	$bytes = gzencode( "-- WPCMCP_ROWS:0\n" );
	file_put_contents( $dir . DIRECTORY_SEPARATOR . $file_name, $bytes );
	$manifest = array(
		'id'     => $id,
		'tables' => array(
			'wp_empty' => array(
				'file'   => $file_name,
				'sha256' => hash( 'sha256', $bytes ),
				'rows'   => 0,
				'bytes'  => strlen( $bytes ),
			),
		),
	);
	$raw = wp_json_encode( $manifest );
	file_put_contents( $dir . DIRECTORY_SEPARATOR . 'manifest.json', $raw );
	$GLOBALS['wps']['options']['wpcmcp_backup_index'] = array( $id );
	$GLOBALS['wps']['options'][ 'wpcmcp_backup_job_' . $id ] = array(
		'id'                  => $id,
		'status'              => 'verified',
		'created_at'          => gmdate( 'c' ),
		'verified_at'         => gmdate( 'c' ),
		'manifest_sha256'     => hash( 'sha256', $raw ),
		'tables'              => array( array( 'name' => 'wp_empty' ) ),
		'tables_done'         => 1,
		'total_rows'          => 0,
		'total_bytes'         => strlen( $bytes ),
		'consistent_snapshot' => false,
		'storage_type'        => 'external',
		'error'               => '',
	);
}

function x04_remove_tree( $path ) {
	if ( ! is_dir( $path ) ) {
		if ( is_file( $path ) ) {
			@unlink( $path );
		}
		return;
	}
	$items = scandir( $path );
	foreach ( $items as $item ) {
		if ( '.' !== $item && '..' !== $item ) {
			x04_remove_tree( $path . DIRECTORY_SEPARATOR . $item );
		}
	}
	@rmdir( $path );
}

register_shutdown_function( static function () use ( $x04_root ) { x04_remove_tree( $x04_root ); } );
ini_set( 'error_log', WPCMCP_CODE_LOG . '.php-error.log' );

need( 'modules/code-gate/class-wpcmcp-code-gate.php' );
need( 'modules/backup/class-wpcmcp-backup.php' );
load_module( 'code-wpcli' );
manifest_check( 'code-wpcli' );
x04_open_window();

if ( 'missing-path' === $x04_phase || 'proc-disabled' === $x04_phase ) {
	$error = call( 'code-run-wpcli', array( 'arguments' => array( 'core', 'version' ) ) );
	check( 'unavailable WP-CLI prerequisites return a clear error', 'wpcmcp_wpcli_unavailable' === code( $error ), $error );
	finish();
}

if ( '' === $x04_phase ) {
	$missing_command = array( PHP_BINARY, __FILE__, 'missing-path' );
	$missing_pipes = array();
	$missing_process = proc_open( $missing_command, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $missing_pipes );
	if ( is_resource( $missing_process ) ) {
		fclose( $missing_pipes[0] );
		$missing_output = stream_get_contents( $missing_pipes[1] ) . stream_get_contents( $missing_pipes[2] );
		fclose( $missing_pipes[1] );
		fclose( $missing_pipes[2] );
		$missing_exit = proc_close( $missing_process );
		check( 'missing binary constant returns wpcmcp_wpcli_unavailable', 0 === $missing_exit && false !== strpos( $missing_output, '0 failed' ), $missing_output );
	} else {
		check( 'missing binary constant subprocess starts', false );
	}

	$disabled_command = array( PHP_BINARY, '-d', 'disable_functions=proc_open', __FILE__, 'proc-disabled' );
	$disabled_pipes = array();
	$disabled_process = proc_open( $disabled_command, array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $disabled_pipes );
	if ( is_resource( $disabled_process ) ) {
		fclose( $disabled_pipes[0] );
		$disabled_output = stream_get_contents( $disabled_pipes[1] ) . stream_get_contents( $disabled_pipes[2] );
		fclose( $disabled_pipes[1] );
		fclose( $disabled_pipes[2] );
		$disabled_exit = proc_close( $disabled_process );
		check( 'disabled proc_open returns wpcmcp_wpcli_unavailable', 0 === $disabled_exit && false !== strpos( $disabled_output, '0 failed' ), $disabled_output );
	} else {
		check( 'disabled proc_open subprocess starts', false );
	}

	$refused_require = call( 'code-run-wpcli', x04_input( array( 'plugin', 'list', '--require=/tmp/x.php' ) ) );
	$refused_exec = call( 'code-run-wpcli', x04_input( array( 'plugin', 'list', '--exec=echo bad' ) ) );
	$refused_ssh = call( 'code-run-wpcli', x04_input( array( '--ssh=prod', 'plugin', 'list' ) ) );
	$refused_http = call( 'code-run-wpcli', x04_input( array( '--http=https://example.test', 'plugin', 'list' ) ) );
	$refused_alias = call( 'code-run-wpcli', x04_input( array( '@prod', 'plugin', 'list' ) ) );
	$refused_shell = call( 'code-run-wpcli', x04_input( array( '--user=7', 'shell' ) ) );
	$refused_server = call( 'code-run-wpcli', x04_input( array( '--user=7', 'server' ) ) );
	check( '--require is refused', 'wpcmcp_wpcli_argument_refused' === code( $refused_require ), $refused_require );
	check( '--exec is refused', 'wpcmcp_wpcli_argument_refused' === code( $refused_exec ), $refused_exec );
	check( '--ssh is refused', 'wpcmcp_wpcli_argument_refused' === code( $refused_ssh ), $refused_ssh );
	check( '--http is refused', 'wpcmcp_wpcli_argument_refused' === code( $refused_http ), $refused_http );
	check( 'aliases beginning with @ are refused', 'wpcmcp_wpcli_argument_refused' === code( $refused_alias ), $refused_alias );
	check( 'shell is refused after global arguments', 'wpcmcp_wpcli_argument_refused' === code( $refused_shell ), $refused_shell );
	check( 'server is refused after global arguments', 'wpcmcp_wpcli_argument_refused' === code( $refused_server ), $refused_server );

	$unbacked_write = call( 'code-run-wpcli', x04_input( array( 'option', 'update', 'home', 'https://example.test' ) ) );
	check( 'commands outside the read-only list require a recent backup', 'wpcmcp_code_backup_required' === code( $unbacked_write ), $unbacked_write );
	$read_only = call( 'code-run-wpcli', x04_input( array( 'config', 'get', 'DB_PASSWORD' ) ) );
	check( 'config get is on the short read-only list', is_array( $read_only ) && ! empty( $read_only['read_only'] ), $read_only );

	x04_write_backup();
	$backup_check = WPCMCP_Backup::latest_verified( 900 );
	check( 'test backup fixture is recognized as recent and verified', is_array( $backup_check ), $backup_check );
	$argument = '; rm -rf /';
	$script = 'echo json_encode( array_slice( $argv, 1 ) );';
	$result = call( 'code-run-wpcli', x04_input( array( '-r', $script, $argument ) ) );
	$received = is_array( $result ) ? json_decode( $result['output'], true ) : null;
	check( 'an argument containing shell metacharacters arrives as one text argument', is_array( $received ) && in_array( $argument, $received, true ), $result );
	check( 'the ability result lists effects that cannot be rolled back', is_array( $result ) && ! empty( $result['cannot_rollback'] ), $result );

	$secret_script = 'echo "DB_PASSWORD=' . DB_PASSWORD . '";';
	$masked = call( 'code-run-wpcli', x04_input( array( '-r', $secret_script, 'config', 'get', 'DB_PASSWORD' ) ) );
	check( 'config get password output is masked', is_array( $masked ) && false === strpos( $masked['output'], DB_PASSWORD ) && false !== strpos( $masked['output'], '[REDACTED]' ), $masked );

	foreach ( array(
		'eval'      => array( 'eval', 'echo "x04-eval-source";' ),
		'eval-file' => array( 'eval-file', '/tmp/x04-eval-file.php' ),
		'db query'  => array( 'db', 'query', 'SELECT "x04-db-query";' ),
	) as $label => $arguments ) {
		$logged = call( 'code-run-wpcli', x04_input( $arguments ) );
		$logs = audits();
		$full_input_logged = false;
		foreach ( $logs as $entry ) {
			if ( isset( $entry['source'], $entry['code'] ) && 'code-gate' === $entry['source'] && x04_code( $arguments ) === $entry['code'] ) {
				$full_input_logged = true;
			}
		}
		check( "$label content is logged in full", $full_input_logged, $logged );
	}

	delete_option( 'wpcmcp_code_gate_window' );
	foreach ( array(
		'eval'      => array( 'eval', 'echo "locked";' ),
		'eval-file' => array( 'eval-file', '/tmp/x04-locked.php' ),
		'db query'  => array( 'db', 'query', 'SELECT 1;' ),
	) as $label => $arguments ) {
		$locked = WPCMCP_Code_WPCLI::run( x04_input( $arguments ) );
		check( "$label is blocked by the same closed gate as PHP and SQL", 'wpcmcp_code_lock_closed' === code( $locked ), $locked );
	}
	x04_open_window();

	$marker = $x04_root . DIRECTORY_SEPARATOR . 'timeout-heartbeat.txt';
	$timeout_script = '$m = ' . var_export( $marker, true ) . '; while ( true ) { file_put_contents( $m, (string) microtime( true ) ); usleep( 100000 ); }';
	$timed = call( 'code-run-wpcli', x04_input( array( '-r', $timeout_script, 'x04-test-command' ) ) );
	$heartbeat = is_file( $marker ) ? file_get_contents( $marker ) : '';
	usleep( 250000 );
	$still_running = is_file( $marker ) && $heartbeat !== file_get_contents( $marker );
	$timeout_audited = false;
	foreach ( audits() as $entry ) {
		if ( is_array( $timed ) && isset( $entry['source'], $entry['event'], $entry['run_id'], $entry['exit_state'], $timed['run_id'] ) && 'code-gate' === $entry['source'] && 'finished' === $entry['event'] && $entry['run_id'] === $timed['run_id'] && 'timeout' === $entry['exit_state'] ) {
			$timeout_audited = true;
		}
	}
	check( 'timed-out process has stopped writing its heartbeat', is_array( $timed ) && 'timeout' === $timed['exit_state'] && ! $still_running, $timed );
	check( 'timeout is recorded in the finished audit event', $timeout_audited, $timed );
	finish();
}

finish();
