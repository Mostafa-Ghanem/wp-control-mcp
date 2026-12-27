<?php

defined( 'ABSPATH' ) || exit;

/** Runs one confirmed PHP snippet through the X01 code execution gate. */
final class WPCMCP_Code_PHP {
	const MAX_CODE_BYTES       = 262144;
	const MAX_OUTPUT_BYTES     = 65536;
	const MAX_EXECUTION_SECONDS = 5;
	const MAX_MEMORY_BYTES     = 134217728;
	/* Read past the limit, so that a secret at the cut is complete when it is masked. The end of the read part may still hold half of one. */
	const OUTPUT_MARGIN        = 8192;
	const UNSAFE_TAIL          = 2048;
	const OUTPUT_MARKER        = "\n[output truncated]";

	private static $active_run         = null;
	private static $last_execution     = null;
	private static $shutdown_registered = false;

	/** The PHP ability. Snippets run with the full permissions of the WordPress process. */
	public static function abilities() {
		return array(
			array(
				'name'          => 'code-run-php',
				'label'         => 'Run PHP',
				'description'   => 'Runs one PHP snippet with the full permissions of the WordPress process. This is arbitrary code execution, not a sandbox. The dry-run risk list is informational. Dry-run first, then confirm the exact SHA-256 and keep a current verified backup. A snippet that calls exit or stops with a fatal error ends the request, so the answer is empty: it did run, so do not repeat it; its end and output are in the audit log.',
				'mode'          => 'danger',
				'capability'    => WPCMCP_Code_Gate::CAPABILITY,
				'callback'      => array( __CLASS__, 'run_php' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'code'                  => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_CODE_BYTES, 'description' => 'PHP statements without opening or closing PHP tags.' ),
						'dry_run'               => array( 'type' => 'boolean' ),
						'confirm'               => array( 'type' => 'boolean', 'description' => 'Must be true to run PHP.' ),
						'expected_code_sha256'  => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ),
					),
					'required'             => array( 'code' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'dry_run'               => array( 'type' => 'boolean' ),
						'expected_code_sha256'  => array( 'type' => 'string' ),
						'code_sha256'           => array( 'type' => 'string' ),
						'syntax_valid'          => array( 'type' => 'boolean' ),
						'syntax_error'          => array( 'type' => 'string' ),
						'risky_calls'           => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
						'run_id'                => array( 'type' => 'string' ),
						'exit_state'            => array( 'type' => 'string', 'enum' => array( 'dry_run', 'success', 'failed', 'exited', 'fatal' ) ),
						'output'                => array( 'type' => 'string' ),
						'output_truncated'      => array( 'type' => 'boolean' ),
						'return_value'          => array( 'type' => array( 'string', 'number', 'integer', 'boolean', 'object', 'array', 'null' ) ),
						'return_value_available' => array( 'type' => 'boolean' ),
						'return_value_too_large' => array( 'type' => 'boolean' ),
						'error_code'            => array( 'type' => 'string' ),
						'read_only'             => array( 'type' => 'boolean' ),
						'time_limit_seconds'    => array( 'type' => 'integer' ),
						'memory_limit_bytes'    => array( 'type' => 'integer' ),
						'rollback_limits'       => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
					),
					'required'             => array( 'dry_run', 'syntax_valid', 'syntax_error', 'risky_calls', 'exit_state', 'output', 'output_truncated', 'return_value', 'return_value_available', 'error_code', 'read_only', 'rollback_limits' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'php', 'code', 'execute', 'snippet', 'danger' ),
				'destructive'   => true,
				'idempotent'    => false,
			),
		);
	}

	/** Preflight a snippet and run it only through the X01 gate. */
	public static function run_php( $input ) {
		if ( is_object( $input ) ) {
			$input = (array) $input;
		}
		if ( ! is_array( $input ) || ! isset( $input['code'] ) || ! is_string( $input['code'] ) ) {
			return new WP_Error( 'wpcmcp_code_input_invalid', 'The PHP code request is invalid.', array( 'status' => 400 ) );
		}

		$code = $input['code'];
		if ( '' === $code || strlen( $code ) > self::MAX_CODE_BYTES || 1 !== preg_match( '//u', $code ) ) {
			return new WP_Error( 'wpcmcp_code_input_invalid', 'The PHP code request is invalid.', array( 'status' => 400 ) );
		}

		if ( ! function_exists( 'token_get_all' ) ) {
			return new WP_Error( 'wpcmcp_php_runtime_unavailable', 'The PHP tokenizer extension is missing, so the syntax cannot be checked; the snippet was not run.', array( 'status' => 500 ) );
		}

		$hash      = hash( 'sha256', $code );
		$preflight = self::preflight( $code );
		if ( is_wp_error( $preflight ) ) {
			return $preflight;
		}
		$dry_run = self::is_dry_run( $input );

		if ( ! $dry_run && ! $preflight['syntax_valid'] ) {
			$gate_result = WPCMCP_Code_Gate::run(
				'php',
				$code,
				$input,
				array( 'read_only' => true, 'callback' => array( __CLASS__, 'reject_syntax_error' ) )
			);
			if ( is_wp_error( $gate_result ) ) { return $gate_result; }
			return new WP_Error(
				'wpcmcp_php_syntax_error',
				'The PHP snippet has a syntax error near line ' . $preflight['syntax_line'] . '.',
				array( 'status' => 400, 'line' => $preflight['syntax_line'] )
			);
		}

		if ( ! $dry_run && ( ! function_exists( 'register_shutdown_function' ) || ! function_exists( 'ini_set' ) ) ) {
			return new WP_Error( 'wpcmcp_php_runtime_unavailable', 'Required PHP runtime controls are unavailable; the snippet was not run.', array( 'status' => 500 ) );
		}

		self::$last_execution = null;
		$gate_result = WPCMCP_Code_Gate::run(
			'php',
			$code,
			$input,
			array(
				'read_only' => false,
				'callback'  => array( __CLASS__, 'execute_for_gate' ),
			)
		);
		if ( is_wp_error( $gate_result ) ) {
			return $gate_result;
		}

		if ( ! empty( $gate_result['dry_run'] ) ) {
			return array(
				'dry_run'                => true,
				'expected_code_sha256'   => $hash,
				'syntax_valid'           => $preflight['syntax_valid'],
				'syntax_error'           => $preflight['syntax_error'],
				'risky_calls'            => $preflight['risky_calls'],
				'exit_state'             => 'dry_run',
				'output'                 => '',
				'output_truncated'       => false,
				'return_value'           => null,
				'return_value_available' => false,
				'error_code'             => '',
				'read_only'              => false,
				'time_limit_seconds'     => self::MAX_EXECUTION_SECONDS,
				'memory_limit_bytes'     => self::MAX_MEMORY_BYTES,
				'rollback_limits'        => self::rollback_limits(),
			);
		}

		if ( ! is_array( self::$last_execution ) ) {
			return new WP_Error( 'wpcmcp_php_result_missing', 'The PHP runner ended without a result.', array( 'status' => 500 ) );
		}

		$execution    = self::$last_execution;
		$return_value = self::safe_return_value( $execution['return_value'] );
		$result       = array(
			'dry_run'                => false,
			'expected_code_sha256'   => $hash,
			'code_sha256'            => $gate_result['code_sha256'],
			'syntax_valid'           => true,
			'syntax_error'           => '',
			'risky_calls'            => $preflight['risky_calls'],
			'run_id'                 => $gate_result['run_id'],
			'exit_state'             => $gate_result['exit_state'],
			'output'                 => $gate_result['output'],
			'output_truncated'       => ! empty( $execution['output_truncated'] ),
			'return_value'           => $return_value['value'],
			'return_value_available' => $return_value['available'],
			'return_value_too_large' => ! empty( $execution['return_value_too_large'] ),
			'error_code'             => $execution['error_code'],
			'read_only'              => false,
			'time_limit_seconds'     => isset( $execution['time_limit_seconds'] ) ? $execution['time_limit_seconds'] : self::MAX_EXECUTION_SECONDS,
			'memory_limit_bytes'     => isset( $execution['memory_limit_bytes'] ) ? $execution['memory_limit_bytes'] : self::MAX_MEMORY_BYTES,
			'rollback_limits'        => self::rollback_limits(),
		);
		return $result;
	}

	/** Gate callback for a parse error. It never evaluates the supplied source. */
	public static function reject_syntax_error( $kind, $code, $input ) {
		return new WP_Error( 'wpcmcp_php_syntax_error', 'The PHP snippet has a syntax error; it was not run.', array( 'status' => 400 ) );
	}

	/** Trusted callback used only by WPCMCP_Code_Gate::run(). */
	public static function execute_for_gate( $kind, $code, $input ) {
		$execution = self::execute_snippet( $code );
		if ( is_wp_error( $execution ) ) {
			self::$last_execution = $execution;
			return $execution;
		}
		$output = self::gate_output( $execution['output'], ! empty( $execution['output_truncated'] ) );
		$execution['output_truncated'] = $output['truncated'];
		self::$last_execution = $execution;
		return array( 'output' => $output['output'], 'exit_state' => $execution['exit_state'] );
	}

	/** Parse before execution and return the calls worth reviewing to an administrator. */
	private static function preflight( $code ) {
		$source = "<?php\n" . $code;
		try {
			$tokens = token_get_all( $source, TOKEN_PARSE );
		} catch ( Throwable $e ) {
			$line   = max( 1, (int) $e->getLine() - 1 );
			$tokens = array();
			try {
				$tokens = token_get_all( $source );
			} catch ( Throwable $ignored ) {
				$tokens = array();
			}
			return array(
				'syntax_valid' => false,
				'syntax_error' => 'Syntax error near line ' . $line . '.',
				'syntax_line'  => $line,
				'risky_calls'  => self::risky_calls( $tokens ),
			);
		}

		foreach ( $tokens as $token ) {
			if ( is_array( $token ) && T_INLINE_HTML === $token[0] && '' !== trim( $token[1] ) ) {
				return array(
					'syntax_valid' => false,
					'syntax_error' => 'PHP snippets must not contain opening or closing PHP tags.',
					'syntax_line'  => isset( $token[2] ) ? max( 1, (int) $token[2] - 1 ) : 1,
					'risky_calls'  => self::risky_calls( $tokens ),
				);
			}
			if ( is_array( $token ) && T_CLOSE_TAG === $token[0] ) {
				return array(
					'syntax_valid' => false,
					'syntax_error' => 'PHP snippets must not contain opening or closing PHP tags.',
					'syntax_line'  => isset( $token[2] ) ? max( 1, (int) $token[2] - 1 ) : 1,
					'risky_calls'  => self::risky_calls( $tokens ),
				);
			}
		}

		return array(
			'syntax_valid' => true,
			'syntax_error' => '',
			'syntax_line'  => 0,
			'risky_calls'  => self::risky_calls( $tokens ),
		);
	}

	private static function risky_calls( $tokens ) {
		$risky = array(
			'add_user_meta', 'assert', 'call_user_func', 'call_user_func_array', 'chmod', 'copy', 'curl_exec', 'curl_init', 'delete', 'delete_option', 'die', 'dl', 'eval', 'exec', 'exit', 'file_get_contents',
			'file_put_contents', 'fopen', 'fputs', 'fread', 'fsockopen', 'fwrite', 'getenv', 'glob', 'include', 'include_once', 'insert', 'ini_alter', 'ini_set', 'mail', 'mkdir', 'mysqli_multi_query',
			'mysqli_query', 'ob_end_clean', 'ob_end_flush', 'ob_get_clean', 'ob_get_contents', 'ob_start', 'opendir', 'pcntl_exec', 'popen', 'proc_open', 'passthru', 'putenv', 'query',
			'readfile', 'register_shutdown_function', 'rename', 'replace', 'require', 'require_once', 'restore_error_handler', 'rmdir', 'scandir', 'set_error_handler', 'set_time_limit',
			'set_role', 'shell_exec', 'stream_socket_client', 'switch_theme', 'symlink', 'system', 'touch', 'unlink', 'unserialize', 'update', 'update_option', 'update_user_meta',
			'activate_plugin', 'add_cap', 'deactivate_plugins', 'delete_plugins', 'move_uploaded_file', 'wp_create_user', 'wp_delete_post', 'wp_delete_user', 'wp_insert_post', 'wp_insert_user', 'wp_mail', 'wp_remote_get', 'wp_remote_post', 'wp_remote_request', 'wp_set_current_user', 'wp_set_password', 'wp_update_post', 'wp_update_user',
		);
		$found   = array();
		$special = array(
			'T_EVAL'         => 'eval',
			'T_EXIT'         => 'exit',
			'T_INCLUDE'      => 'include',
			'T_INCLUDE_ONCE' => 'include_once',
			'T_REQUIRE'      => 'require',
			'T_REQUIRE_ONCE' => 'require_once',
		);
		$name_ids = array( T_STRING );
		foreach ( array( 'T_NAME_FULLY_QUALIFIED', 'T_NAME_QUALIFIED', 'T_NAME_RELATIVE' ) as $constant ) {
			if ( defined( $constant ) ) { $name_ids[] = constant( $constant ); }
		}

		foreach ( $tokens as $index => $token ) {
			if ( '`' === $token ) {
				$found['shell_exec'] = true; // The backtick operator.
			}
			if ( is_array( $token ) && T_VARIABLE === $token[0] && self::next_significant_is_call( $tokens, $index ) ) {
				$found['variable function call'] = true;
			}
			if ( ! is_array( $token ) ) { continue; }
			$token_id = $token[0];
			$name     = '';
			if ( T_EXIT === $token_id ) {
				$name = strtolower( trim( $token[1] ) );
				if ( ! in_array( $name, array( 'exit', 'die' ), true ) ) { $name = 'exit'; }
			} elseif ( isset( $special[ token_name( $token_id ) ] ) ) {
				$name = $special[ token_name( $token_id ) ];
			} elseif ( in_array( $token_id, $name_ids, true ) ) {
				$parts = explode( '\\', strtolower( ltrim( $token[1], '\\' ) ) );
				$name  = end( $parts );
				if ( ! in_array( $name, $risky, true ) || ! self::next_significant_is_call( $tokens, $index ) ) {
					$name = '';
				}
			}
			if ( '' !== $name && in_array( $name, $risky, true ) ) {
				$found[ $name ] = true;
			}
		}
		$names = array_keys( $found );
		sort( $names, SORT_STRING );
		return $names;
	}

	private static function next_significant_is_call( $tokens, $index ) {
		$count = count( $tokens );
		for ( $i = $index + 1; $i < $count; $i++ ) {
			$token = $tokens[ $i ];
			if ( is_array( $token ) && in_array( $token[0], array( T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true ) ) { continue; }
			return '(' === ( is_array( $token ) ? $token[1] : $token );
		}
		return false;
	}

	private static function is_dry_run( $input ) {
		return isset( $input['dry_run'] ) && ! in_array( $input['dry_run'], array( false, 0, '0', 'false', 'FALSE', '' ), true );
	}

	private static function execute_snippet( $code ) {
		if ( null !== self::$active_run ) {
			return new WP_Error( 'wpcmcp_php_busy', 'A PHP snippet is already running.', array( 'status' => 409 ) );
		}

		$previous_error = error_get_last();
		$active         = array(
			'base_buffer_level' => ob_get_level(),
			'output'            => '',
			'output_truncated'  => false,
			'old_time_limit'    => (string) ini_get( 'max_execution_time' ),
			'old_memory_limit'  => (string) ini_get( 'memory_limit' ),
			'previous_error'    => is_array( $previous_error ) ? $previous_error : null,
			'code'              => $code,
			'user_id'           => get_current_user_id(),
			'blog_id'           => function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 0,
			'run_id'            => self::active_gate_run_id(),
			'running'           => true,
		);
		self::$active_run = $active;

		if ( ! self::$shutdown_registered ) {
			register_shutdown_function( array( __CLASS__, 'handle_shutdown' ) );
			self::$shutdown_registered = true;
		}
		$limits = self::apply_runtime_limits();
		if ( is_wp_error( $limits ) ) {
			self::restore_runtime_limits();
			self::$active_run = null;
			return array( 'output' => '', 'exit_state' => 'failed', 'error_code' => 'wpcmcp_php_limits_unavailable', 'return_value' => null );
		}

		if ( ! ob_start( array( __CLASS__, 'capture_output' ), 4096 ) ) {
			self::restore_runtime_limits();
			self::$active_run = null;
			return array( 'output' => '', 'exit_state' => 'failed', 'error_code' => 'wpcmcp_php_output_buffer_failed', 'return_value' => null );
		}

		$return_value           = null;
		$return_value_too_large = false;
		$error_code             = '';
		$exit_state             = 'success';
		try {
			$runner = Closure::bind( static function () use ( $code ) {
				return eval( $code );
			}, null, null );
			if ( ! ( $runner instanceof Closure ) ) {
				$exit_state = 'failed';
				$error_code = 'wpcmcp_php_runner_unavailable';
			} else {
				// The value can be an object with its own code, so it is encoded and released in here, where output and exceptions are caught.
				$value        = $runner();
				$return_value = wp_json_encode( $value, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE );
				$value        = null;
				if ( ! is_string( $return_value ) || strlen( $return_value ) > self::MAX_OUTPUT_BYTES ) {
					$return_value_too_large = is_string( $return_value );
					$return_value           = null;
				}
			}
		} catch ( Throwable $e ) {
			$return_value = null;
			$return_value_too_large = false;
			$exit_state = 'failed';
			$error_code = $e instanceof ParseError ? 'wpcmcp_php_parse_error' : 'wpcmcp_php_exception';
			$e          = null;
		}

		self::close_output_buffers();
		$output = self::$active_run['output'];
		$output_truncated = ! empty( self::$active_run['output_truncated'] );
		self::restore_runtime_limits();
		self::restore_identity();
		self::$active_run = null;

		return array(
			'output'                 => $output,
			'output_truncated'       => $output_truncated,
			'exit_state'             => $exit_state,
			'error_code'             => $error_code,
			'return_value'           => $return_value,
			'return_value_too_large' => $return_value_too_large,
			'time_limit_seconds'     => $limits['time_limit_seconds'],
			'memory_limit_bytes'     => $limits['memory_limit_bytes'],
		);
	}

	/** Output handler: retain only a bounded prefix and suppress direct response output. */
	public static function capture_output( $chunk, $phase = '' ) {
		if ( null === self::$active_run || ! is_array( self::$active_run ) ) {
			return '';
		}
		$chunk = (string) $chunk;
		$used  = strlen( self::$active_run['output'] );
		$limit = self::MAX_OUTPUT_BYTES + self::OUTPUT_MARGIN;
		$room  = max( 0, $limit - $used );
		if ( strlen( $chunk ) > $room ) {
			self::$active_run['output'] = substr( self::$active_run['output'] . $chunk, 0, $limit );
			self::$active_run['output_truncated'] = true;
		} elseif ( '' !== $chunk ) {
			self::$active_run['output'] .= $chunk;
		}
		return '';
	}

	/** Finalize output and make exit/fatal paths visible in the normal private audit stream. */
	public static function handle_shutdown() {
		if ( null === self::$active_run || ! is_array( self::$active_run ) || empty( self::$active_run['running'] ) ) {
			return;
		}

		self::$active_run['running'] = false;
		// Read it first: after a memory error the old limit can be too low to set, and that warning would replace the fatal error.
		$error = error_get_last();
		self::restore_runtime_limits();
		// The snippet may have used up the memory, and it is not freed yet. The record needs some of its own.
		$limit = self::memory_limit_bytes( ini_get( 'memory_limit' ) );
		if ( $limit > 0 ) {
			@ini_set( 'memory_limit', (string) max( $limit, memory_get_usage( true ) + 67108864 ) );
		}
		$fatal  = self::is_new_fatal_error( $error, self::$active_run['previous_error'] );
		self::close_output_buffers();
		$output = self::gate_output( self::$active_run['output'], self::$active_run['output_truncated'] );
		self::restore_identity();

		$message = $fatal && isset( $error['message'] ) ? self::gate_output( $error['message'], false )['output'] : '';
		if ( self::write_shutdown_audit( self::$active_run, $fatal, $output['output'], $message ) ) {
			$active = get_option( WPCMCP_Code_Gate::OPT_ACTIVE, null );
			if ( is_array( $active ) && isset( $active['run_id'] ) && $active['run_id'] === self::$active_run['run_id'] ) {
				delete_option( WPCMCP_Code_Gate::OPT_ACTIVE );
			}
		}
		self::$active_run = null;
	}

	/** The end of the run is logged for the user who started it, and the request goes on as that user, on that site. */
	private static function restore_identity() {
		if ( get_current_user_id() !== self::$active_run['user_id'] ) {
			wp_set_current_user( self::$active_run['user_id'] );
		}
		if ( function_exists( 'get_current_blog_id' ) && function_exists( 'switch_to_blog' ) && get_current_blog_id() !== self::$active_run['blog_id'] ) {
			switch_to_blog( self::$active_run['blog_id'] );
		}
	}

	private static function close_output_buffers() {
		if ( null === self::$active_run || ! is_array( self::$active_run ) ) { return; }
		$base = (int) self::$active_run['base_buffer_level'];
		while ( ob_get_level() > $base ) {
			if ( ! @ob_end_flush() ) { break; }
		}
	}

	/** Mask the secrets first and cut afterwards. */
	private static function gate_output( $output, $truncated ) {
		$encoded = json_encode( (string) $output, JSON_INVALID_UTF8_SUBSTITUTE );
		$decoded = is_string( $encoded ) ? json_decode( $encoded ) : null;
		$output  = is_string( $decoded ) ? WPCMCP_Code_Gate::mask_output( $decoded ) : '';
		if ( $truncated ) {
			$output = substr( $output, 0, -self::UNSAFE_TAIL );
		}
		if ( $truncated || strlen( $output ) > self::MAX_OUTPUT_BYTES ) {
			$max = max( 0, self::MAX_OUTPUT_BYTES - strlen( self::OUTPUT_MARKER ) );
			$output = self::utf8_prefix( $output, $max ) . self::OUTPUT_MARKER;
			$truncated = true;
		}
		return array( 'output' => $output, 'truncated' => (bool) $truncated );
	}

	private static function utf8_prefix( $text, $bytes ) {
		$prefix = substr( (string) $text, 0, max( 0, (int) $bytes ) );
		while ( '' !== $prefix && 1 !== preg_match( '//u', $prefix ) ) { $prefix = substr( $prefix, 0, -1 ); }
		return $prefix;
	}

	private static function apply_runtime_limits() {
		$current_time   = max( 0, (int) ini_get( 'max_execution_time' ) );
		$current_memory = self::memory_limit_bytes( ini_get( 'memory_limit' ) );
		$time_limit     = self::MAX_EXECUTION_SECONDS;
		if ( $current_time > 0 ) { $time_limit = min( $time_limit, $current_time ); }
		$memory_limit = self::MAX_MEMORY_BYTES;
		if ( $current_memory > 0 ) { $memory_limit = min( $memory_limit, $current_memory ); }

		$set_time   = @ini_set( 'max_execution_time', (string) $time_limit );
		$set_memory = @ini_set( 'memory_limit', (string) $memory_limit );
		if ( false === $set_time || false === $set_memory || (int) ini_get( 'max_execution_time' ) !== $time_limit || self::memory_limit_bytes( ini_get( 'memory_limit' ) ) !== $memory_limit ) {
			return new WP_Error( 'wpcmcp_php_limits_unavailable', 'Required PHP runtime limits could not be set.', array( 'status' => 500 ) );
		}
		return array( 'time_limit_seconds' => $time_limit, 'memory_limit_bytes' => $memory_limit );
	}

	private static function restore_runtime_limits() {
		if ( null === self::$active_run || ! is_array( self::$active_run ) ) { return; }
		@ini_set( 'max_execution_time', self::$active_run['old_time_limit'] );
		@ini_set( 'memory_limit', self::$active_run['old_memory_limit'] );
	}

	private static function memory_limit_bytes( $limit ) {
		$limit = trim( (string) $limit );
		if ( '' === $limit || '-1' === $limit ) { return -1; }
		$unit  = strtolower( substr( $limit, -1 ) );
		$value = (float) $limit;
		$scale = array( 'k' => 1024, 'm' => 1048576, 'g' => 1073741824, 't' => 1099511627776 );
		if ( isset( $scale[ $unit ] ) ) { $value *= $scale[ $unit ]; }
		return (int) $value;
	}

	private static function active_gate_run_id() {
		$active = get_option( WPCMCP_Code_Gate::OPT_ACTIVE, null );
		return is_array( $active ) && isset( $active['run_id'] ) && is_string( $active['run_id'] ) ? $active['run_id'] : '';
	}

	private static function is_new_fatal_error( $error, $previous ) {
		if ( ! is_array( $error ) || ( is_array( $previous ) && $error === $previous ) ) { return false; }
		$fatal_types = array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR );
		return isset( $error['type'] ) && in_array( $error['type'], $fatal_types, true );
	}

	/**
	 * Write the "finished" record that the gate can no longer write, in the same form and to the same places: the audit
	 * and the log outside the web root. The gate has no public method for it, so this runs in its scope.
	 */
	private static function write_shutdown_audit( $run, $fatal, $output, $message ) {
		$record = Closure::bind(
			static function () use ( $run, $fatal, $output, $message ) {
				$entry = self::event_entry( 'finished', $run['run_id'], 'php', $run['code'], hash( 'sha256', $run['code'] ), $fatal ? 'fatal' : 'exited', $output, false );
				$entry['status'] = $fatal ? 'failed' : 'finished';
				$entry['error']  = $fatal ? 'wpcmcp_php_fatal' : '';
				if ( $fatal ) {
					$entry['fatal_message'] = $message;
				}
				return self::record_event( $entry );
			},
			null,
			WPCMCP_Code_Gate::class
		);
		try {
			return true === $record();
		} catch ( Throwable $e ) {
			return false; // The marker stays, so code-status reports an unknown outcome.
		}
	}

	private static function safe_return_value( $encoded ) {
		if ( ! is_string( $encoded ) ) { return array( 'value' => null, 'available' => false ); }
		$masked = WPCMCP_Code_Gate::mask_output( $encoded );
		$decoded = json_decode( $masked, true );
		if ( JSON_ERROR_NONE !== json_last_error() ) { return array( 'value' => null, 'available' => false ); }
		return array( 'value' => $decoded, 'available' => true );
	}

	private static function rollback_limits() {
		return array(
			'PHP cannot undo emails, messages, webhooks, payments, refunds, or changes made through an external API.',
			'Visitor orders, form entries, comments, and edits made after a backup can be lost when that backup is restored.',
			'Secrets printed or sent away must be changed; a backup cannot recall them.',
			'Files outside the backup, deleted backups or logs, server settings, cron jobs, and other sites in the hosting account are not restored.',
			'SQL DDL and MyISAM changes may not roll back as a single statement; restore them from a backup.',
		);
	}
}
