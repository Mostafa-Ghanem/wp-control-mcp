<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Code_WPCLI {
	const MAX_ARGUMENTS = 64;
	const MAX_ARGUMENT_BYTES = 8192;
	const MAX_INPUT_BYTES = 65536;
	const MAX_CAPTURE_BYTES = 131072;
	const TIMEOUT_SECONDS = 60;

	private static $read_only_commands = array(
		'cli info',
		'cli version',
		'comment list',
		'config get',
		'core version',
		'db prefix',
		'db size',
		'db tables',
		'media list',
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
	'Visitor edits made after a backup can be lost when that backup is restored.',
	'Files outside the backup, deleted backups or logs, server settings, scheduled jobs, and other sites in the hosting account are outside the site restore.',
	'Secrets printed or sent away must be changed even if the site is restored.',
	'Single SQL statements that cause an implicit commit, including ALTER, DROP, and TRUNCATE, and changes to MyISAM tables cannot be rolled back as a transaction.',
	);

	public static function abilities() {
		return array(
			array(
				'name'          => 'code-run-wpcli',
				'label'         => 'Run WP-CLI Command',
				'description'   => 'Runs one local WP-CLI command as an argument list through the code execution gate. Commands run with the site PHP process rights; they are not sandboxed. eval, eval-file, and db query require a recent verified backup and are logged in full.',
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
		if ( ! function_exists( 'proc_open' ) || ! defined( 'WPCMCP_WPCLI_PATH' ) || ! is_string( WPCMCP_WPCLI_PATH ) || '' === trim( WPCMCP_WPCLI_PATH ) ) {
			return self::error( 'wpcmcp_wpcli_unavailable', 'WP-CLI execution is unavailable because the host has not enabled proc_open or configured WPCMCP_WPCLI_PATH.', 503 );
		}
		if ( ! class_exists( 'WPCMCP_Code_Gate' ) || ! is_callable( array( 'WPCMCP_Code_Gate', 'run' ) ) ) {
			return self::error( 'wpcmcp_code_gate_unavailable', 'The code execution gate is unavailable, so WP-CLI was not started.', 500 );
		}

		$code = wp_json_encode( $arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $code ) ) {
			return self::error( 'wpcmcp_wpcli_arguments_invalid', 'The WP-CLI arguments could not be encoded safely.', 400 );
		}
		$read_only = self::is_read_only( $arguments );
		$runner = array(
			'read_only' => $read_only,
			'callback'  => static function ( $kind, $code, $gate_input ) use ( $arguments ) {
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

			if ( preg_match( '/\A--(?:ssh(?:-args)?|http|require|exec|alias|path|config)(?:=|\z)/i', $argument ) || '--' === $argument || 0 === strpos( $argument, '@' ) ) {
				return self::error( 'wpcmcp_wpcli_argument_refused', 'Remote targets, aliases, executable file options, and path overrides are not allowed.', 400 );
			}
		}

		foreach ( $arguments as $argument ) {
			if ( in_array( strtolower( $argument ), array( 'shell', 'server' ), true ) ) {
				return self::error( 'wpcmcp_wpcli_argument_refused', 'Interactive WP-CLI shell and server commands are not allowed.', 400 );
			}
		}
		return $arguments;
	}

	private static function is_read_only( $arguments ) {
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
		try {
			$process = @proc_open( $command, $descriptors, $pipes, ABSPATH, null, $options );
		} catch ( Throwable $e ) {
			fclose( $stdout );
			fclose( $stderr );
			return self::error( 'wpcmcp_wpcli_process_failed', 'WP-CLI could not be started.', 500 );
		}
		if ( ! is_resource( $process ) ) {
			fclose( $stdout );
			fclose( $stderr );
			return self::error( 'wpcmcp_wpcli_process_failed', 'WP-CLI could not be started.', 500 );
		}

		if ( isset( $pipes[0] ) && is_resource( $pipes[0] ) ) {
			fclose( $pipes[0] );
		}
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
			if ( self::output_size( $stdout ) + self::output_size( $stderr ) > self::MAX_CAPTURE_BYTES * 4 ) {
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
		$output = self::read_capture( $stdout, $truncated ) . self::read_capture( $stderr, $truncated );
		fclose( $stdout );
		fclose( $stderr );
		if ( $truncated ) {
			$output .= "\n[WP-CLI output truncated]";
		}
		if ( $output_limit_hit ) {
			$output .= "\n[WP-CLI stopped after exceeding the output capture limit]";
		}
		if ( $timed_out ) {
			$output .= "\n[WP-CLI timed out after 60 seconds]";
			return array( 'output' => $output, 'exit_state' => 'timeout' );
		}
		return array(
			'output'     => $output,
			'exit_state' => 0 === $exit_code ? 'success' : 'failed',
		);
	}

	private static function output_size( $stream ) {
		$stat = is_resource( $stream ) ? fstat( $stream ) : false;
		return is_array( $stat ) && isset( $stat['size'] ) ? (int) $stat['size'] : 0;
	}

	private static function read_capture( $stream, &$truncated ) {
		if ( ! is_resource( $stream ) || ! rewind( $stream ) ) {
			return '';
		}
		$output = '';
		while ( ! feof( $stream ) ) {
			$chunk = fread( $stream, 8192 );
			if ( ! is_string( $chunk ) || '' === $chunk ) {
				break;
			}
			$remaining = self::MAX_CAPTURE_BYTES - strlen( $output );
			if ( $remaining > 0 ) {
				$output .= substr( $chunk, 0, $remaining );
			}
			if ( strlen( $chunk ) > $remaining ) {
				$truncated = true;
			}
		}
		return $output;
	}

	private static function terminate_process( $process ) {
		@proc_terminate( $process );
		$deadline = microtime( true ) + 1;
		while ( microtime( true ) < $deadline ) {
			$status = proc_get_status( $process );
			if ( ! is_array( $status ) || empty( $status['running'] ) ) {
				return;
			}
			usleep( 20000 );
		}
		@proc_terminate( $process, 9 );
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
