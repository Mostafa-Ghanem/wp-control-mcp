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
$x04_paths = array( 'relative-path' => 'php', 'batch-path' => $x04_root . DIRECTORY_SEPARATOR . 'wp.bat', 'absent-path' => $x04_root . DIRECTORY_SEPARATOR . 'no-such-wp' );
if ( 'batch-path' === $x04_phase ) {
	file_put_contents( $x04_paths['batch-path'], "@echo off\r\n" );
}
if ( 'missing-path' !== $x04_phase && ! defined( 'WPCMCP_WPCLI_PATH' ) ) {
	define( 'WPCMCP_WPCLI_PATH', isset( $x04_paths[ $x04_phase ] ) ? $x04_paths[ $x04_phase ] : PHP_BINARY );
}
define( 'X04_SMTP_PASSWORD', 'smtp/value-1234' ); // A secret of another plugin in wp-config.php.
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
need( 'modules/code-sql/class-wpcmcp-code-sql.php' );
load_module( 'code-wpcli' );
manifest_check( 'code-wpcli' );
x04_open_window();

if ( '' !== $x04_phase ) {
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

	$unavailable = array(
		'a binary name without a path (it would be searched for)' => array( 'relative-path' ),
		'a batch file, which cmd.exe would run'                   => array( 'batch-path' ),
		'a binary that does not exist'                            => array( 'absent-path' ),
		'a host without proc_terminate'                           => array( 'no-terminate', '-d', 'disable_functions=proc_terminate' ),
	);
	if ( '\\' !== DIRECTORY_SEPARATOR ) {
		unset( $unavailable['a batch file, which cmd.exe would run'] ); // There is no cmd.exe, so .bat is a name like any other.
	}
	foreach ( $unavailable as $label => $phase ) {
		$name    = array_shift( $phase );
		$process = proc_open( array_merge( array( PHP_BINARY ), $phase, array( __FILE__, $name ) ), array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $phase_pipes );
		$text    = stream_get_contents( $phase_pipes[1] );
		check( $label . ' is refused', 0 === proc_close( $process ), $text );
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

	foreach ( array(
		'config get with another config file runs that file' => array( 'config', 'get', 'DB_NAME', '--config-file=/tmp/x.php' ),
		'media list is not a WP-CLI command'                 => array( 'media', 'list' ),
	) as $label => $arguments ) {
		$result = call( 'code-run-wpcli', x04_input( $arguments ) );
		check( $label . ', so it needs a backup', 'wpcmcp_code_backup_required' === code( $result ), $result );
	}
	foreach ( array( array( 'db', 'cli', '--execute=DELETE FROM wp_posts' ), array( 'db', 'connect' ), array( 'post', 'list', '--fields=ID,post_password' ), array( 'plugin', 'list', '--prompt' ), array( 'eval-file', '-' ), array( 'eval-file', 'php://stdin' ) ) as $arguments ) {
		$result = call( 'code-run-wpcli', x04_input( $arguments ) );
		check( implode( ' ', $arguments ) . ' is refused', 'wpcmcp_wpcli_argument_refused' === code( $result ), $result );
	}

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

	// Another plugin's secret, and password hashes, have no name next to them that the gate knows.
	$result = call( 'code-run-wpcli', x04_input( array( '-r', 'echo "[", $argv[1], "]", json_encode( $argv[1] );', X04_SMTP_PASSWORD ) ) );
	check( 'a secret constant of another plugin is masked', is_array( $result ) && 0 === strpos( $result['output'], '[[REDACTED]]"[REDACTED]"' ), $result );
	$hashes = array( '$P$B' . str_repeat( 'a', 30 ), '$wp$2y$10$' . str_repeat( 'b', 53 ), '$2y$10$' . str_repeat( 'c', 53 ) );
	$result = call( 'code-run-wpcli', x04_input( array_merge( array( '-r', 'echo implode( " ", array_slice( $argv, 1, 3 ) );' ), $hashes ) ) );
	check( 'password hashes are masked', is_array( $result ) && 0 === strpos( $result['output'], '[REDACTED] [REDACTED] [REDACTED]' ) && false === strpos( $result['output'], 'bbbb' ), $result );
	$mask = new ReflectionMethod( 'WPCMCP_Code_WPCLI', 'mask_config_value' );
	if ( PHP_VERSION_ID < 80100 ) { $mask->setAccessible( true ); }
	check( 'config get of a secret name shows nothing of a value this process does not know', '[REDACTED]' === $mask->invoke( null, array( 'config', 'get', 'OTHER_API_KEY' ), "abc\n" ) && "utf8\n" === $mask->invoke( null, array( 'config', 'get', 'DB_CHARSET' ), "utf8\n" ) );

	// The variables of the host that change how WP-CLI reads its arguments do not reach it.
	putenv( 'WP_CLI_STRICT_ARGS_MODE=1' );
	$result = call( 'code-run-wpcli', x04_input( array( '-r', 'echo var_export( getenv( "WP_CLI_STRICT_ARGS_MODE" ), true );', 'x' ) ) );
	check( 'strict argument mode cannot hide the fixed --path', is_array( $result ) && 'false' === $result['output'] && '1' === getenv( 'WP_CLI_STRICT_ARGS_MODE' ), $result );
	putenv( 'WP_CLI_STRICT_ARGS_MODE' );

	// The gate keeps 64 KB, so what the caller must know may not be at the end of a long output.
	$result = call( 'code-run-wpcli', x04_input( array( '-r', 'echo str_repeat( "x", 200000 ); fwrite( STDERR, "Error: it failed" ); exit( 1 );', 'x' ) ) );
	check( 'a long output keeps the error message and says it was cut', is_array( $result ) && 'failed' === $result['exit_state'] && false !== strpos( $result['output'], 'Error: it failed' ) && false !== strpos( $result['output'], 'truncated' ), is_array( $result ) ? array( strlen( $result['output'] ), substr( $result['output'], -60 ) ) : $result );

	// db query has the statement rules of code-run-sql.
	foreach ( array(
		'DELETE without WHERE'   => array( 'db', 'query', 'DELETE FROM wp_posts' ),
		'two statements'         => array( 'db', 'query', 'SELECT 1; DROP TABLE wp_posts' ),
		'SQL in an option'       => array( 'db', 'query', '--execute=DELETE FROM wp_posts' ),
		'a client shell command' => array( 'db', 'query', '\\! id' ),
		'a client source file'   => array( 'db', 'query', 'source /tmp/x.sql' ),
		'no statement'           => array( 'db', 'query' ),
		'a global option first'  => array( '--user=1', 'db', 'query', 'DELETE FROM wp_posts' ),
	) as $label => $arguments ) {
		$result = call( 'code-run-wpcli', x04_input( $arguments ) );
		check( "db query refuses $label", 'wpcmcp_wpcli_sql_refused' === code( $result ), $result );
	}

	// eval-file: the file is the code.
	$eval_file = $x04_root . DIRECTORY_SEPARATOR . 'eval-me.php';
	file_put_contents( $eval_file, '<?php echo "first version";' );
	$dry = call( 'code-run-wpcli', array( 'arguments' => array( 'eval-file', $eval_file ), 'dry_run' => true ) );
	file_put_contents( $eval_file, '<?php echo "second version";' );
	$confirmed = array( 'arguments' => array( 'eval-file', $eval_file ), 'confirm' => true, 'expected_code_sha256' => is_array( $dry ) ? $dry['expected_code_sha256'] : '' );
	$result    = call( 'code-run-wpcli', $confirmed );
	check( 'a changed eval-file does not run with the old confirmation', 'wpcmcp_code_lock_closed' === code( $result ) && 'per_call_confirmation' === err( $result, 'lock' ), $result );
	file_put_contents( $eval_file, '<?php echo "first version";' );
	$result = call( 'code-run-wpcli', $confirmed );
	$logged = array_filter( audits(), static function ( $entry ) {
		return isset( $entry['event'], $entry['code'] ) && 'started' === $entry['event'] && false !== strpos( (string) json_encode( json_decode( $entry['code'], true ) ), 'first version' );
	} );
	check( 'the content of the eval-file is in the log', is_array( $result ) && 1 === count( $logged ), $result );
	$result = call( 'code-run-wpcli', x04_input( array( 'eval-file', $x04_root . DIRECTORY_SEPARATOR . 'absent.php' ) ) );
	check( 'an eval-file that cannot be read is refused', 'wpcmcp_wpcli_file_unreadable' === code( $result ), $result );

	foreach ( array(
		'eval'      => array( 'eval', 'echo "x04-eval-source";' ),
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
		'eval-file' => array( 'eval-file', $eval_file ),
		'db query'  => array( 'db', 'query', 'SELECT 1;' ),
	) as $label => $arguments ) {
		$locked = WPCMCP_Code_WPCLI::run( x04_input( $arguments ) );
		check( "$label is blocked by the same closed gate as PHP and SQL", 'wpcmcp_code_lock_closed' === code( $locked ), $locked );
	}
	x04_open_window();

	$marker = $x04_root . DIRECTORY_SEPARATOR . 'timeout-heartbeat.txt';
	$heartbeat_script = '$m = ' . var_export( $marker, true ) . '; while ( true ) { file_put_contents( $m, (string) microtime( true ) ); usleep( 100000 ); }';
	// The heartbeat comes from a child of the command, as mysql is a child of "wp db query".
	$timeout_script = '$c = proc_open( array( PHP_BINARY, "-r", ' . var_export( $heartbeat_script, true ) . ' ), array(), $p ); sleep( 300 );';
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
	check( 'the child of the timed-out command was running', '' !== $heartbeat );
	check( 'timed-out process has stopped writing its heartbeat', is_array( $timed ) && 'timeout' === $timed['exit_state'] && ! $still_running, $timed );
	check( 'timeout is recorded in the finished audit event', $timeout_audited, $timed );
	finish();
}

finish();
