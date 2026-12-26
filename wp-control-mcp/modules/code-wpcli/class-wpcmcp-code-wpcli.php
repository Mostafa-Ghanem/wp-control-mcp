<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Code_WPCLI {
	const MAX_ARGUMENTS = 64;
	const MAX_ARGUMENT_BYTES = 8192;
	const MAX_INPUT_BYTES = 65536;
	const MAX_CAPTURE_BYTES = 131072;
	const MAX_WRITTEN_BYTES = 16777216;
	const MAX_ERROR_BYTES = 16384;
	const MAX_FILE_BYTES = 262144;
	const TIMEOUT_SECONDS = 60;

	/* Host variables that change how WP-CLI reads its arguments: strict mode would ignore the --path at the end. */
	const HIDDEN_VARIABLES = array( 'WP_CLI_STRICT_ARGS_MODE', 'WP_CLI_AUTOCORRECT', 'WP_CLI_RUNTIME_ALIAS', 'WP_CLI_SSH_RUN' );

	const SECRET_NAME = '/pass|pwd|secret|salt|token|credential|(?:api|auth|private|access|license|logged_in|nonce|encryption)_?key/i';

	private static $running = null;

	private static $read_only_commands = array(
		'cli info',
		'cli version',
		'comment list',
		'config get',
		'core version',
		'db prefix',
		'db size',
		'db tables',
		'menu list',
		'option get',
		'plugin list',
		'post list',
		'term list',
		'theme list',
		'user list',
	);

	private static $cannot_rollback = array(
		'Emails, messages, webhooks, payments, refunds, and actions performed through external services cannot be undone by restoring this site.',
		'Orders, form entries, comments and visitor edits made after a backup can be lost when that backup is restored.',
		'Files outside the backup, deleted backups or logs, server settings, scheduled jobs, and other sites in the hosting account are outside the site restore.',
		'Secrets printed or sent away must be changed even if the site is restored.',
		'Single SQL statements that cause an implicit commit, including ALTER, DROP, and TRUNCATE, and changes to MyISAM tables cannot be rolled back as a transaction.',
	);

	public static function abilities() {
		return array(
			array(
				'name'          => 'code-run-wpcli',
				'label'         => 'Run WP-CLI Command',
				'description'   => 'Runs one local WP-CLI command as an argument list through the code execution gate. Commands run with the site PHP process rights; they are not sandboxed. eval, eval-file, and db query require a recent verified backup and are logged in full, eval-file with the content of the file. db query takes one SQL statement under the rules of code-run-sql.',
				'mode'          => 'danger',
				'capability'    => 'wpcmcp_execute_code',
				'callback'      => array( __CLASS__, 'run' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'arguments'             => array(
							'type'        => 'array',
							'minItems'    => 1,
							'maxItems'    => self::MAX_ARGUMENTS,
							'description' => 'WP-CLI arguments, one string per argument, without a shell command line.',
							'items'       => array( 'type' => 'string', 'maxLength' => self::MAX_ARGUMENT_BYTES ),
						),
						'confirm'               => array( 'type' => 'boolean', 'description' => 'Set true to run the command after matching the dry-run hash.' ),
						'dry_run'               => array( 'type' => 'boolean', 'description' => 'Return the argument hash without running the command. Wins over confirm.' ),
						'expected_code_sha256' => array( 'type' => 'string', 'description' => 'SHA-256 from the matching dry run.' ),
					),
					'required'             => array( 'arguments' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'dry_run'               => array( 'type' => 'boolean' ),
						'expected_code_sha256' => array( 'type' => 'string' ),
						'run_id'                => array( 'type' => 'string' ),
						'kind'                  => array( 'type' => 'string', 'enum' => array( 'wp-cli' ) ),
						'code_sha256'           => array( 'type' => 'string' ),
						'exit_state'            => array( 'type' => 'string', 'enum' => array( 'success', 'failed', 'timeout' ) ),
						'output'                => array( 'type' => 'string' ),
						'read_only'             => array( 'type' => 'boolean' ),
						'cannot_rollback'       => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
					),
					'required'             => array( 'dry_run', 'read_only', 'cannot_rollback' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'wp-cli', 'command', 'execution', 'danger', 'code' ),
				'destructive'   => true,
				'idempotent'    => false,
			),
		);
	}

	/** Run one argument-array command through the shared code gate. */
	public static function run( $input ) {
		if ( is_object( $input ) ) {
			$input = (array) $input;
		}
		if ( ! is_array( $input ) || ! isset( $input['arguments'] ) ) {
			return self::error( 'wpcmcp_wpcli_arguments_invalid', 'Provide WP-CLI arguments as a list of strings.', 400 );
		}

		$arguments = self::validate_arguments( $input['arguments'] );
		if ( is_wp_error( $arguments ) ) {
			return $arguments;
		}
		if ( ! self::available() ) {
			return self::error( 'wpcmcp_wpcli_unavailable', 'WP-CLI execution is unavailable: the host must allow proc_open, proc_get_status, proc_terminate and proc_close, and WPCMCP_WPCLI_PATH must be the full path of the WP-CLI program.', 503 );
		}
		if ( ! class_exists( 'WPCMCP_Code_Gate' ) || ! is_callable( array( 'WPCMCP_Code_Gate', 'run' ) ) ) {
			return self::error( 'wpcmcp_code_gate_unavailable', 'The code execution gate is unavailable, so WP-CLI was not started.', 500 );
		}

		$words    = self::positional_arguments( $arguments );
		$command  = strtolower( implode( ' ', array_slice( $words, 0, 2 ) ) );
		$file     = null;
		$contents = null;
		if ( 'db query' === $command ) {
			$allowed = self::check_sql( $arguments, $words );
			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}
		} elseif ( isset( $words[0] ) && 'eval-file' === strtolower( $words[0] ) ) {
			$file     = isset( $words[1] ) ? $words[1] : '';
			$contents = self::read_eval_file( $file );
			if ( is_wp_error( $contents ) ) {
				return $contents;
			}
		}

		// The file is the code of eval-file: the log and the confirmed hash must cover its content, not only its name.
		$code = wp_json_encode( null === $file ? $arguments : array( 'arguments' => $arguments, 'eval_file' => $contents ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $code ) ) {
			return self::error( 'wpcmcp_wpcli_arguments_invalid', 'The WP-CLI arguments could not be encoded safely.', 400 );
		}
		$read_only = self::is_read_only( $arguments );
		$runner = array(
			'read_only' => $read_only,
			'callback'  => static function ( $kind, $code, $gate_input ) use ( $arguments, $file, $contents ) {
				if ( null !== $file && self::read_eval_file( $file ) !== $contents ) {
					return self::error( 'wpcmcp_wpcli_file_changed', 'The file changed after it was checked, so it was not run.', 409 );
				}
				return self::execute( $arguments );
			},
		);
		$result = WPCMCP_Code_Gate::run( 'wp-cli', $code, $input, $runner );
		if ( is_array( $result ) ) {
			$result['dry_run']         = isset( $input['dry_run'] ) && ! in_array( $input['dry_run'], array( false, 0, '0', 'false', 'FALSE', '' ), true );
			$result['read_only']       = $read_only;
			$result['cannot_rollback'] = self::$cannot_rollback;
		}
		return $result;
	}

	/** Check the argument list without interpreting or joining it as a command line. */
	private static function validate_arguments( $arguments ) {
		if ( ! is_array( $arguments ) || empty( $arguments ) || count( $arguments ) > self::MAX_ARGUMENTS || array_keys( $arguments ) !== range( 0, count( $arguments ) - 1 ) ) {
			return self::error( 'wpcmcp_wpcli_arguments_invalid', 'Provide between one and 64 WP-CLI arguments as a list of strings.', 400 );
		}

		$total_bytes = 0;
		foreach ( $arguments as $argument ) {
			if ( ! is_string( $argument ) || '' === $argument || strlen( $argument ) > self::MAX_ARGUMENT_BYTES || false !== strpos( $argument, "\0" ) || 1 !== preg_match( '//u', $argument ) ) {
				return self::error( 'wpcmcp_wpcli_arguments_invalid', 'Each WP-CLI argument must be a non-empty, valid UTF-8 string of at most 8192 bytes.', 400 );
			}
			$total_bytes += strlen( $argument );
			if ( $total_bytes > self::MAX_INPUT_BYTES ) {
				return self::error( 'wpcmcp_wpcli_arguments_invalid', 'The WP-CLI argument list is too large.', 400 );
			}

			if ( preg_match( '/\A--(?:ssh(?:-args)?|http|require|exec|alias|path|config|prompt)(?:=|\z)/i', $argument ) || '--' === $argument || 0 === strpos( $argument, '@' ) ) {
				return self::error( 'wpcmcp_wpcli_argument_refused', 'Remote targets, aliases, prompts, executable file options, and path overrides are not allowed.', 400 );
			}
			if ( preg_match( '/\A--fields?=(?:.*,)?\s*(?:user_pass|user_activation_key|post_password)\s*(?:,|\z)/is', $argument ) ) {
				return self::error( 'wpcmcp_wpcli_argument_refused', 'Password fields cannot be listed.', 400 );
			}
		}

		foreach ( $arguments as $argument ) {
			if ( in_array( strtolower( $argument ), array( 'shell', 'server' ), true ) ) {
				return self::error( 'wpcmcp_wpcli_argument_refused', 'Interactive WP-CLI shell and server commands are not allowed.', 400 );
			}
		}
		$words = array_map( 'strtolower', self::positional_arguments( $arguments ) );
		if ( isset( $words[1] ) && 'db' === $words[0] && in_array( $words[1], array( 'cli', 'connect' ), true ) ) {
			return self::error( 'wpcmcp_wpcli_argument_refused', 'The interactive database client is not allowed.', 400 );
		}
		if ( isset( $words[0] ) && 'eval-file' === $words[0] && ( ! isset( $words[1] ) || '-' === $words[1] || false !== strpos( $words[1], '://' ) || 0 === strpos( $words[1], 'phar:' ) ) ) {
			return self::error( 'wpcmcp_wpcli_argument_refused', 'eval-file needs the name of a local file.', 400 );
		}
		return $arguments;
	}

	private static function available() {
		foreach ( array( 'proc_open', 'proc_get_status', 'proc_terminate', 'proc_close' ) as $function ) {
			if ( ! function_exists( $function ) ) {
				return false;
			}
		}
		$path = defined( 'WPCMCP_WPCLI_PATH' ) ? WPCMCP_WPCLI_PATH : '';
		// A bare name would be searched for in PATH. A batch file goes through cmd.exe, which reads the arguments as a command line.
		if ( ! is_string( $path ) || ! self::is_absolute( $path ) || ( '\\' === DIRECTORY_SEPARATOR && preg_match( '/\.(?:bat|cmd)[\s.]*\z/i', $path ) ) ) {
			return false;
		}
		return @is_file( $path ) || '' !== (string) ini_get( 'open_basedir' ); // With open_basedir PHP cannot look, but may start it.
	}

	private static function is_absolute( $path ) {
		return 1 === preg_match( '\\' === DIRECTORY_SEPARATOR ? '~\A(?:[A-Za-z]:[\\\\/]|\\\\\\\\)~' : '~\A/~', $path );
	}

	/** The arguments that are not options, as WP-CLI itself separates them. */
	private static function positional_arguments( $arguments ) {
		return array_values( array_filter( $arguments, static function ( $argument ) {
			return ! preg_match( '/\A(?:--[^=]+(?:=|\z)|-[a-zA-Z](?:=|\z))/', $argument );
		} ) );
	}

	/** db query runs SQL, so it gets the statement rules of code-run-sql. Its dry run checks them and writes nothing. */
	private static function check_sql( $arguments, $words ) {
		if ( ! class_exists( 'WPCMCP_Code_SQL' ) ) {
			return self::error( 'wpcmcp_code_gate_unavailable', 'The SQL rules are unavailable, so db query was not started.', 500 );
		}
		foreach ( $arguments as $argument ) {
			// Every other option goes to the mysql client, which can take SQL, commands and files from it.
			if ( ! in_array( $argument, $words, true ) && ! preg_match( '/\A--(?:(?:skip-plugins|skip-themes|skip-packages|quiet|debug|allow-root|skip-column-names)\z|(?:url|user|skip-plugins|skip-themes)=)/', $argument ) ) {
				return self::error( 'wpcmcp_wpcli_sql_refused', 'db query accepts one SQL statement and no options of the database client.', 400 );
			}
		}
		// The mysql client runs these itself: they start programs or read files.
		if ( 3 !== count( $words ) || false !== strpos( $words[2], '\\' ) || preg_match( '/^\s*(?:source|system|tee|notee|pager|nopager|edit|connect|delimiter|query_attributes)\b/im', $words[2] ) ) {
			return self::error( 'wpcmcp_wpcli_sql_refused', 'db query accepts one SQL statement, without backslashes and without commands of the database client.', 400 );
		}
		$check = WPCMCP_Code_SQL::run_sql( array( 'sql' => $words[2], 'dry_run' => true ) );
		$refusals = array( 'wpcmcp_code_sql_invalid', 'wpcmcp_code_sql_comment_forbidden', 'wpcmcp_code_sql_single_statement_required', 'wpcmcp_code_sql_statement_forbidden', 'wpcmcp_code_sql_where_required' );
		// Closed locks are reported by the gate, and a failed preview says nothing about the statement.
		return is_wp_error( $check ) && in_array( $check->get_error_code(), $refusals, true )
			? self::error( 'wpcmcp_wpcli_sql_refused', 'db query follows the rules of code-run-sql: ' . $check->get_error_message(), 400 )
			: true;
	}

	private static function read_eval_file( $file ) {
		$path     = self::is_absolute( $file ) ? $file : ABSPATH . $file;
		$contents = @is_file( $path ) ? @file_get_contents( $path, false, null, 0, self::MAX_FILE_BYTES + 1 ) : false;
		if ( ! is_string( $contents ) || strlen( $contents ) > self::MAX_FILE_BYTES || 1 !== preg_match( '//u', $contents ) ) {
			return self::error( 'wpcmcp_wpcli_file_unreadable', 'The eval-file cannot be logged in full: it must be a readable UTF-8 file of at most 256 KB.', 400 );
		}
		return $contents;
	}

	private static function is_read_only( $arguments ) {
		foreach ( $arguments as $argument ) {
			if ( 0 === stripos( $argument, '--config-file' ) ) {
				return false; // WP-CLI runs that file as PHP.
			}
		}
		$command = strtolower( $arguments[0] );
		if ( isset( $arguments[1] ) ) {
			$command .= ' ' . strtolower( $arguments[1] );
		}
		return in_array( $command, self::$read_only_commands, true );
	}

	/** Start WP-CLI with argv directly; no shell command string is constructed. */
	private static function execute( $arguments ) {
		$command = array_merge(
			array( WPCMCP_WPCLI_PATH ),
			$arguments,
			array( '--path=' . rtrim( ABSPATH, '/\\' ), '--no-color' )
		);
		$stdout = tmpfile();
		$stderr = tmpfile();
		if ( ! is_resource( $stdout ) || ! is_resource( $stderr ) ) {
			if ( is_resource( $stdout ) ) {
				fclose( $stdout );
			}
			if ( is_resource( $stderr ) ) {
				fclose( $stderr );
			}
			return self::error( 'wpcmcp_wpcli_process_failed', 'WP-CLI output could not be captured.', 500 );
		}
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => $stdout,
			2 => $stderr,
		);
		$pipes = array();
		$options = '\\' === DIRECTORY_SEPARATOR ? array( 'bypass_shell' => true ) : null;
		$hidden = self::hide_variables();
		try {
			$process = @proc_open( $command, $descriptors, $pipes, ABSPATH, null, $options );
		} catch ( Throwable $e ) {
			$process = false;
		} finally {
			foreach ( $hidden as $name => $value ) {
				putenv( $name . '=' . $value );
			}
		}
		if ( ! is_resource( $process ) ) {
			fclose( $stdout );
			fclose( $stderr );
			return self::error( 'wpcmcp_wpcli_process_failed', 'WP-CLI could not be started.', 500 );
		}

		if ( isset( $pipes[0] ) && is_resource( $pipes[0] ) ) {
			fclose( $pipes[0] );
		}
		// The request must outlive the command. If it still ends early, the command must not go on without it.
		$time_limit = (int) ini_get( 'max_execution_time' );
		if ( $time_limit > 0 && function_exists( 'set_time_limit' ) ) {
			@set_time_limit( self::TIMEOUT_SECONDS + 30 );
		}
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		self::$running = $process;
		register_shutdown_function( array( __CLASS__, 'stop_running' ) );
		$truncated = false;
		$timed_out = false;
		$output_limit_hit = false;
		$exit_code = -1;
		$deadline = microtime( true ) + self::TIMEOUT_SECONDS;
		while ( true ) {
			$status = proc_get_status( $process );
			if ( ! is_array( $status ) || empty( $status['running'] ) ) {
				if ( is_array( $status ) && isset( $status['exitcode'] ) ) {
					$exit_code = (int) $status['exitcode'];
				}
				break;
			}
			if ( microtime( true ) >= $deadline ) {
				$timed_out = true;
				self::terminate_process( $process );
				break;
			}
			if ( self::output_size( $stdout ) + self::output_size( $stderr ) > self::MAX_WRITTEN_BYTES ) {
				$output_limit_hit = true;
				self::terminate_process( $process );
				break;
			}
			usleep( 20000 );
		}

		if ( $timed_out ) {
			$status = proc_get_status( $process );
			if ( is_array( $status ) && isset( $status['exitcode'] ) ) {
				$exit_code = (int) $status['exitcode'];
			}
		}
		$closed_code = proc_close( $process );
		if ( $exit_code < 0 && is_int( $closed_code ) ) {
			$exit_code = $closed_code;
		}
		self::$running = null;
		if ( $time_limit > 0 && function_exists( 'set_time_limit' ) ) {
			@set_time_limit( $time_limit );
		}
		$output = self::mask_config_value( $arguments, self::read_capture( $stdout, $truncated ) );
		$errors = self::read_capture( $stderr, $truncated );
		fclose( $stdout );
		fclose( $stderr );

		// The gate keeps the first 64 KB. Leave room there for the error output and for the notes below.
		if ( strlen( $errors ) > self::MAX_ERROR_BYTES ) {
			$errors    = substr( $errors, 0, self::MAX_ERROR_BYTES );
			$truncated = true;
		}
		$room = WPCMCP_Code_Gate::MAX_OUTPUT - strlen( $errors ) - 256;
		if ( strlen( $output ) > $room ) {
			$output    = substr( $output, 0, $room );
			$truncated = true;
		}
		$output .= $truncated && '' !== $errors ? "\n" . $errors : $errors;
		if ( $truncated ) {
			$output .= "\n[WP-CLI output truncated]";
		}
		if ( $output_limit_hit ) {
			$output .= "\n[WP-CLI was stopped because it wrote more than 16 MB of output]";
		}
		if ( $timed_out ) {
			$output .= "\n[WP-CLI timed out after 60 seconds]";
		}
		return array(
			'output'     => $output,
			'exit_state' => $timed_out ? 'timeout' : ( 0 === $exit_code && ! $output_limit_hit ? 'success' : 'failed' ),
		);
	}

	/** Take the variables away for the moment of the start. The request's own environment stays as it was. */
	private static function hide_variables() {
		$hidden = array();
		if ( function_exists( 'putenv' ) ) {
			foreach ( self::HIDDEN_VARIABLES as $name ) {
				$value = getenv( $name );
				if ( is_string( $value ) ) {
					$hidden[ $name ] = $value;
					putenv( $name );
				}
			}
		}
		return $hidden;
	}

	/** Runs at the end of the request, also after a fatal error or the time limit of PHP. */
	public static function stop_running() {
		if ( is_resource( self::$running ) ) {
			self::terminate_process( self::$running );
			self::$running = null;
		}
	}

	/** config get prints a value without its name, so the gate cannot recognize it. */
	private static function mask_config_value( $arguments, $output ) {
		$words = self::positional_arguments( $arguments );
		$asked = isset( $words[2] ) && 'config get' === strtolower( $words[0] . ' ' . $words[1] ) ? $words[2] : '';
		return '' !== $asked && '' !== trim( $output ) && preg_match( self::SECRET_NAME, $asked ) ? '[REDACTED]' : $output;
	}

	/** Secrets that the gate does not know: constants of other plugins in wp-config.php, and password hashes. */
	private static function mask_secrets( $output ) {
		$constants = get_defined_constants( true );
		$forms     = array();
		foreach ( isset( $constants['user'] ) ? $constants['user'] : array() as $name => $value ) {
			if ( is_string( $value ) && strlen( $value ) >= 6 && preg_match( self::SECRET_NAME, $name ) ) {
				foreach ( array( $value, addslashes( $value ), substr( (string) json_encode( $value ), 1, -1 ), substr( (string) json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ), 1, -1 ) ) as $form ) {
					if ( '' !== $form ) {
						$forms[ $form ] = '[REDACTED]';
					}
				}
			}
		}
		$output = strtr( WPCMCP_Code_Gate::mask_output( $output ), $forms );
		$char   = '(?:[.0-9A-Za-z]|\\\\?\/)';
		return (string) preg_replace( '/\$[PH]\$' . $char . '{31}|\$(?:wp\$)?2[axy]\$[0-9]{2}\$' . $char . '{53}|\$argon2(?:id|i|d)\$[^\s"\',]+/', '[REDACTED]', $output );
	}

	private static function output_size( $stream ) {
		$stat = is_resource( $stream ) ? fstat( $stream ) : false;
		return is_array( $stat ) && isset( $stat['size'] ) ? (int) $stat['size'] : 0;
	}

	/** The start of the output, masked before anything is cut, so that no half secret stays visible. */
	private static function read_capture( $stream, &$truncated ) {
		if ( ! is_resource( $stream ) || ! rewind( $stream ) ) {
			return '';
		}
		$raw = (string) stream_get_contents( $stream, self::MAX_CAPTURE_BYTES + 1 );
		$cut = strlen( $raw ) > self::MAX_CAPTURE_BYTES;
		$raw = self::mask_secrets( $raw );
		if ( $cut ) {
			$truncated = true;
			$raw       = substr( $raw, 0, -1024 ); // A secret may have been cut in two here.
		}
		return $raw;
	}

	/** End the command and the programs it started, such as the mysql client of "db query". */
	private static function terminate_process( $process ) {
		$status = proc_get_status( $process );
		if ( ! is_array( $status ) || empty( $status['running'] ) ) {
			return;
		}
		$pid      = (int) $status['pid'];
		$children = array();
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			self::run_tool( array( getenv( 'SystemRoot' ) . '\\System32\\taskkill.exe', '/F', '/T', '/PID', (string) $pid ) );
		} else {
			$children = self::descendants( $pid );
		}
		@proc_terminate( $process );
		$deadline = microtime( true ) + 1;
		do {
			usleep( 20000 );
			$status  = proc_get_status( $process );
			$running = is_array( $status ) && ! empty( $status['running'] );
			$children += $running ? self::descendants( $pid ) : array();
		} while ( $running && microtime( true ) < $deadline );
		if ( $running ) {
			@proc_terminate( $process, 9 );
		}
		foreach ( $children as $child => $started ) {
			$now = self::process_stat( $child );
			if ( ! $now || $now['started'] !== $started ) {
				continue; // Ended; the number may belong to another program now.
			}
			if ( function_exists( 'posix_kill' ) ) {
				@posix_kill( $child, 9 );
			} else {
				self::run_tool( array( '/bin/kill', '-9', (string) $child ) );
			}
		}
	}

	/** Process ID => start time of everything below one process. Empty where the host has no readable /proc. */
	private static function descendants( $pid ) {
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			return array();
		}
		$all = array();
		foreach ( (array) @scandir( '/proc' ) as $name ) {
			$stat = is_string( $name ) && ctype_digit( $name ) ? self::process_stat( (int) $name ) : null;
			if ( $stat ) {
				$all[ (int) $name ] = $stat;
			}
		}
		$found   = array();
		$parents = array( $pid );
		while ( $parents ) {
			$parent = array_pop( $parents );
			foreach ( $all as $child => $stat ) {
				if ( $stat['parent'] === $parent && ! isset( $found[ $child ] ) ) {
					$found[ $child ] = $stat['started'];
					$parents[]       = $child;
				}
			}
		}
		return $found;
	}

	private static function process_stat( $pid ) {
		$line = @file_get_contents( '/proc/' . (int) $pid . '/stat' );
		$end  = is_string( $line ) ? strrpos( $line, ')' ) : false; // The name before it may contain spaces.
		$rest = false === $end ? array() : explode( ' ', trim( substr( $line, $end + 1 ) ) );
		return isset( $rest[19] ) ? array( 'parent' => (int) $rest[1], 'started' => $rest[19] ) : null;
	}

	private static function run_tool( $command ) {
		$null = '\\' === DIRECTORY_SEPARATOR ? 'NUL' : '/dev/null';
		$tool = @proc_open( $command, array( array( 'file', $null, 'r' ), array( 'file', $null, 'w' ), array( 'file', $null, 'w' ) ), $pipes );
		if ( is_resource( $tool ) ) {
			proc_close( $tool );
		}
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
