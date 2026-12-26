<?php

defined( 'ABSPATH' ) || exit;

/** One SQL statement through the X01 code gate. */
final class WPCMCP_Code_SQL {
	const MAX_SQL_BYTES      = 65536;
	const MAX_RESULT_ROWS    = 500;
	const MAX_RESULT_BYTES   = 261120;
	const MAX_PREVIEW_TABLES = 100;

	private static $runner_payload = null;

	public static function abilities() {
		$schema = self::output_schema();
		return array(
			array(
				'name'          => 'code-query-sql',
				'label'         => 'Query SQL',
				'description'   => 'Run one SELECT, SHOW, DESCRIBE, or EXPLAIN statement through the code gate. Results are limited and password hashes, activation keys, and session tokens are masked. This tool can read password hashes; only a named administrator with the open code gate may use it.',
				'mode'          => 'read',
				'capability'    => 'wpcmcp_execute_code',
				'callback'      => array( __CLASS__, 'query_sql' ),
				'input_schema'  => self::input_schema(),
				'output_schema' => $schema,
				'keywords'      => array( 'code', 'database', 'query', 'read', 'sql' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'code-run-sql',
				'label'         => 'Run SQL',
				'description'   => 'Run one SQL statement through the code gate. A dry run reports its statement type and table engines; UPDATE and DELETE require WHERE unless all_rows is explicitly true.',
				'mode'          => 'danger',
				'capability'    => 'wpcmcp_execute_code',
				'callback'      => array( __CLASS__, 'run_sql' ),
				'input_schema'  => self::input_schema(),
				'output_schema' => $schema,
				'keywords'      => array( 'code', 'database', 'execute', 'sql', 'write' ),
				'destructive'   => true,
				'idempotent'    => false,
			),
		);
	}

	public static function query_sql( $input ) {
		return self::run_ability( $input, true );
	}

	public static function run_sql( $input ) {
		return self::run_ability( $input, false );
	}

	private static function input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'sql'                  => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_SQL_BYTES ),
				'confirm'              => array( 'type' => 'boolean', 'description' => 'Set to true to run the exact SQL whose SHA-256 was returned by a dry run.' ),
				'expected_code_sha256' => array( 'type' => 'string', 'pattern' => '^[a-f0-9]{64}$' ),
				'dry_run'              => array( 'type' => 'boolean' ),
				'all_rows'             => array( 'type' => 'boolean', 'description' => 'Required as true to allow an UPDATE or DELETE with no WHERE clause.' ),
			),
			'required'             => array( 'sql' ),
			'additionalProperties' => false,
		);
	}

	private static function output_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'dry_run'              => array( 'type' => 'boolean' ),
				'expected_code_sha256' => array( 'type' => 'string' ),
				'run_id'               => array( 'type' => 'string' ),
				'code_sha256'          => array( 'type' => 'string' ),
				'exit_state'           => array( 'type' => 'string' ),
				'read_only'            => array( 'type' => 'boolean' ),
				'statement_type'       => array( 'type' => 'string' ),
				'result'               => array(
					'type'                 => 'object',
					'properties'           => array(
						'rows'          => array( 'type' => 'array', 'items' => array( 'type' => 'object', 'additionalProperties' => true ) ),
						'row_count'     => array( 'type' => 'integer' ),
						'truncated'     => array( 'type' => 'boolean' ),
						'error'         => array( 'type' => 'string' ),
						'affected_rows' => array( 'type' => array( 'integer', 'null' ) ),
						'insert_id'     => array( 'type' => array( 'integer', 'null' ) ),
					),
					'additionalProperties' => false,
				),
				'table_engines'        => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'table'  => array( 'type' => 'string' ),
							'engine' => array( 'type' => 'string' ),
							'rows'   => array( 'type' => array( 'integer', 'null' ) ),
						),
						'required'             => array( 'table', 'engine', 'rows' ),
						'additionalProperties' => false,
					),
				),
				'transactionality'     => array( 'type' => 'string' ),
				'rollbackable'         => array( 'type' => 'boolean' ),
				'matching_rows'        => array( 'type' => array( 'integer', 'null' ) ),
				'warnings'             => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'rollback_limits'      => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
			),
			'additionalProperties' => false,
		);
	}

	private static function run_ability( $input, $read_only ) {
		if ( is_object( $input ) ) {
			$input = (array) $input;
		}
		if ( ! is_array( $input ) || ! isset( $input['sql'] ) || ! is_string( $input['sql'] ) ) {
			return self::error( 'wpcmcp_code_sql_invalid', 'The SQL request is invalid.', 400 );
		}

		$sql    = $input['sql'];
		$parsed = self::parse_sql( $sql );
		if ( is_wp_error( $parsed ) ) {
			return $parsed;
		}
		$type = $parsed['statement_type'];

		if ( $read_only ) {
			if ( ! in_array( $type, array( 'SELECT', 'SHOW', 'DESCRIBE', 'EXPLAIN' ), true ) ) {
				return self::error( 'wpcmcp_code_sql_read_only_required', 'The read tool accepts only SELECT, SHOW, DESCRIBE, and EXPLAIN statements.', 400 );
			}
			$unsafe = self::unsafe_read_feature( $parsed['tokens'] );
			if ( '' !== $unsafe ) {
				return self::error( 'wpcmcp_code_sql_read_feature_forbidden', 'The read tool refuses ' . $unsafe . '.', 400 );
			}
		} elseif ( self::is_forbidden_statement( $parsed ) ) {
			return self::error( 'wpcmcp_code_sql_statement_forbidden', 'This statement is refused: it runs another statement inside it, or it changes the transaction, locks, or settings of the connection that also writes the audit log. Send the statement itself; every call commits at once.', 400 );
		} elseif ( in_array( $type, array( 'UPDATE', 'DELETE' ), true ) && ! self::has_top_level_word( $parsed['tokens'], 'WHERE', $parsed['main_index'] ) && true !== ( isset( $input['all_rows'] ) ? $input['all_rows'] : null ) ) {
			return self::error( 'wpcmcp_code_sql_where_required', 'UPDATE and DELETE need a WHERE clause unless all_rows is true.', 400 );
		}

		self::$runner_payload = null;
		$runner = array(
			'read_only' => (bool) $read_only,
			'callback'  => static function ( $kind, $code, $run_input ) use ( $read_only, $parsed ) {
				try {
					self::$runner_payload = $read_only ? self::execute_read_query( $code, $parsed ) : self::execute_write_query( $code, $parsed );
				} catch ( Throwable $e ) {
					self::$runner_payload = self::failed_result();
				}
				$failed = is_array( self::$runner_payload ) && isset( self::$runner_payload['error'] );
				$summary = array(
					'statement_type' => $parsed['statement_type'],
					'row_count'      => isset( self::$runner_payload['row_count'] ) ? (int) self::$runner_payload['row_count'] : 0,
					'affected_rows'  => isset( self::$runner_payload['affected_rows'] ) ? self::$runner_payload['affected_rows'] : null,
					'truncated'      => ! empty( self::$runner_payload['truncated'] ),
					'error'          => (bool) $failed,
				);
				return array( 'output' => wp_json_encode( $summary ), 'exit_state' => $failed ? 'failed' : 'success' );
			},
		);
		$gate = WPCMCP_Code_Gate::run( 'sql', $sql, $input, $runner );
		if ( is_wp_error( $gate ) ) {
			return $gate;
		}

		if ( ! empty( $gate['dry_run'] ) ) {
			if ( $read_only ) {
				return array(
					'dry_run'              => true,
					'expected_code_sha256' => $gate['expected_code_sha256'],
					'read_only'            => true,
					'statement_type'       => $type,
				);
			}
			$preview = self::preview_write( $sql, $parsed );
			if ( is_wp_error( $preview ) ) {
				return $preview;
			}
			$preview['dry_run']              = true;
			$preview['expected_code_sha256'] = $gate['expected_code_sha256'];
			return $preview;
		}

		if ( ! is_array( self::$runner_payload ) ) {
			return self::error( 'wpcmcp_code_sql_result_missing', 'The SQL runner did not return a result.', 500 );
		}
		$result = array(
			'run_id'         => $gate['run_id'],
			'code_sha256'    => $gate['code_sha256'],
			'exit_state'     => $gate['exit_state'],
			'read_only'      => (bool) $read_only,
			'statement_type' => $type,
			'result'         => self::$runner_payload,
		);
		if ( ! $read_only ) {
			$result['rollback_limits'] = self::rollback_limits();
		}
		return $result;
	}

	private static function parse_sql( $sql ) {
		if ( '' === trim( $sql ) || strlen( $sql ) > self::MAX_SQL_BYTES || 1 !== preg_match( '//u', $sql ) ) {
			return self::error( 'wpcmcp_code_sql_invalid', 'The SQL request is invalid.', 400 );
		}

		$tokens = array();
		$length = strlen( $sql );
		$depth  = 0;
		for ( $i = 0; $i < $length; ) {
			$char = $sql[ $i ];
			if ( ctype_space( $char ) ) {
				$i++;
				continue;
			}
			if ( '/' === $char && isset( $sql[ $i + 1 ] ) && '*' === $sql[ $i + 1 ] ) {
				return self::error( 'wpcmcp_code_sql_comment_forbidden', 'SQL comments are not allowed.', 400 );
			}
			if ( '#' === $char ) {
				return self::error( 'wpcmcp_code_sql_comment_forbidden', 'SQL comments are not allowed.', 400 );
			}
			if ( '-' === $char && isset( $sql[ $i + 1 ], $sql[ $i + 2 ] ) && '-' === $sql[ $i + 1 ] && ord( $sql[ $i + 2 ] ) <= 32 ) {
				return self::error( 'wpcmcp_code_sql_comment_forbidden', 'SQL comments are not allowed.', 400 );
			}

			if ( in_array( $char, array( "'", '"', '`' ), true ) ) {
				$quote = $char;
				$start = $i;
				$i++;
				$closed = false;
				while ( $i < $length ) {
					if ( '\\' === $sql[ $i ] ) {
						return self::error( 'wpcmcp_code_sql_invalid', 'Backslash escapes are not accepted because SQL modes can parse them differently.', 400 );
					}
					if ( $quote === $sql[ $i ] ) {
						if ( $i + 1 < $length && $quote === $sql[ $i + 1 ] ) {
							$i += 2;
							continue;
						}
						$i++;
						$closed = true;
						break;
					}
					$i++;
				}
				if ( ! $closed ) {
					return self::error( 'wpcmcp_code_sql_invalid', 'The SQL request has an unterminated quoted value or identifier.', 400 );
				}
				$tokens[] = array(
					'type'  => '`' === $quote ? 'identifier' : 'literal',
					'value' => substr( $sql, $start + 1, $i - $start - 2 ),
					'start' => $start,
					'end'   => $i,
					'depth' => $depth,
				);
				continue;
			}

			// A name may start with a digit and hold any character above ASCII. Otherwise the end of such a name looks like a keyword.
			$name_length = strcspn( $sql, "\0\t\n\v\f\r !\"#%&'()*+,-./:;<=>?@[\\]^`{|}~", $i );
			if ( $name_length > 0 && ( ord( $char ) > 127 || ctype_alnum( $char ) || '_' === $char || '$' === $char ) ) {
				$start = $i;
				$i    += $name_length;
				// After a dot or an @ even a keyword is a name.
				$is_name  = $start > 0 && in_array( $sql[ $start - 1 ], array( '.', '@' ), true );
				$tokens[] = array( 'type' => $is_name ? 'identifier' : 'word', 'value' => substr( $sql, $start, $i - $start ), 'start' => $start, 'end' => $i, 'depth' => $depth );
				continue;
			}

			if ( ';' === $char ) {
				if ( '' !== trim( substr( $sql, $i + 1 ) ) ) {
					return self::error( 'wpcmcp_code_sql_single_statement_required', 'Only one SQL statement is allowed per call.', 400 );
				}
				$i++;
				continue;
			}
			if ( '(' === $char ) {
				$tokens[] = array( 'type' => 'symbol', 'value' => '(', 'start' => $i, 'end' => $i + 1, 'depth' => $depth );
				$depth++;
				$i++;
				continue;
			}
			if ( ')' === $char ) {
				$depth--;
				if ( $depth < 0 ) {
					return self::error( 'wpcmcp_code_sql_invalid', 'The SQL request has unbalanced parentheses.', 400 );
				}
				$tokens[] = array( 'type' => 'symbol', 'value' => ')', 'start' => $i, 'end' => $i + 1, 'depth' => $depth );
				$i++;
				continue;
			}
			$tokens[] = array( 'type' => 'symbol', 'value' => $char, 'start' => $i, 'end' => $i + 1, 'depth' => $depth );
			$i++;
		}
		if ( 0 !== $depth || empty( $tokens ) ) {
			return self::error( 'wpcmcp_code_sql_invalid', 'The SQL request is incomplete.', 400 );
		}

		$main_index = self::main_statement_index( $tokens );
		if ( null === $main_index || ! isset( $tokens[ $main_index ] ) || 'word' !== $tokens[ $main_index ]['type'] ) {
			return self::error( 'wpcmcp_code_sql_invalid', 'The SQL statement type could not be identified.', 400 );
		}
		return array(
			'tokens'         => $tokens,
			'main_index'     => $main_index,
			'statement_type' => strtoupper( $tokens[ $main_index ]['value'] ),
		);
	}

	private static function main_statement_index( $tokens ) {
		if ( ! isset( $tokens[0] ) || 'word' !== $tokens[0]['type'] || 'WITH' !== strtoupper( $tokens[0]['value'] ) ) {
			return 0;
		}
		$index = 1;
		if ( self::word_at( $tokens, $index, 'RECURSIVE' ) ) {
			$index++;
		}
		while ( isset( $tokens[ $index ] ) ) {
			if ( ! in_array( $tokens[ $index ]['type'], array( 'word', 'identifier' ), true ) ) {
				return null;
			}
			$index++;
			if ( self::symbol_at( $tokens, $index, '(' ) ) {
				$index = self::after_group( $tokens, $index );
				if ( null === $index ) {
					return null;
				}
			}
			if ( ! self::word_at( $tokens, $index, 'AS' ) ) {
				return null;
			}
			$index++;
			if ( self::word_at( $tokens, $index, 'NOT' ) && self::word_at( $tokens, $index + 1, 'MATERIALIZED' ) ) {
				$index += 2;
			} elseif ( self::word_at( $tokens, $index, 'MATERIALIZED' ) ) {
				$index++;
			}
			if ( ! self::symbol_at( $tokens, $index, '(' ) ) {
				return null;
			}
			$index = self::after_group( $tokens, $index );
			if ( null === $index ) {
				return null;
			}
			if ( self::symbol_at( $tokens, $index, ',' ) ) {
				$index++;
				continue;
			}
			return $index;
		}
		return null;
	}

	private static function after_group( $tokens, $index ) {
		if ( ! isset( $tokens[ $index ] ) || 'symbol' !== $tokens[ $index ]['type'] || '(' !== $tokens[ $index ]['value'] ) {
			return null;
		}
		$depth = 1;
		for ( $i = $index + 1, $count = count( $tokens ); $i < $count; $i++ ) {
			if ( 'symbol' !== $tokens[ $i ]['type'] ) {
				continue;
			}
			if ( '(' === $tokens[ $i ]['value'] ) {
				$depth++;
			} elseif ( ')' === $tokens[ $i ]['value'] ) {
				$depth--;
				if ( 0 === $depth ) {
					return $i + 1;
				}
			}
		}
		return null;
	}

	private static function word_at( $tokens, $index, $word ) {
		return isset( $tokens[ $index ] ) && 'word' === $tokens[ $index ]['type'] && strtoupper( $tokens[ $index ]['value'] ) === $word;
	}

	private static function symbol_at( $tokens, $index, $symbol ) {
		return isset( $tokens[ $index ] ) && 'symbol' === $tokens[ $index ]['type'] && $tokens[ $index ]['value'] === $symbol;
	}

	private static function has_top_level_word( $tokens, $word, $from_index = 0 ) {
		for ( $i = $from_index, $count = count( $tokens ); $i < $count; $i++ ) {
			if ( 0 === $tokens[ $i ]['depth'] && self::word_at( $tokens, $i, $word ) ) {
				return true;
			}
		}
		return false;
	}

	/** Statements that would get around the WHERE rule, or leave the connection in a state that loses the audit entries. */
	private static function is_forbidden_statement( $parsed ) {
		$tokens = $parsed['tokens'];
		$main   = $parsed['main_index'];
		$type   = $parsed['statement_type'];
		if ( in_array( $type, array( 'PREPARE', 'EXECUTE', 'DEALLOCATE', 'BEGIN', 'START', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'RELEASE', 'XA', 'LOCK', 'UNLOCK', 'BACKUP', 'USE' ), true ) ) {
			return true;
		}
		if ( 'SET' === $type ) {
			// One server setting only: a second assignment could be one of the session.
			$global = false;
			foreach ( array( 'GLOBAL', 'PERSIST', 'PERSIST_ONLY', 'PASSWORD' ) as $word ) {
				$global = $global || self::word_at( $tokens, $main + 1, $word );
			}
			foreach ( $tokens as $token ) {
				if ( 0 === $token['depth'] && 'symbol' === $token['type'] && ',' === $token['value'] ) {
					return true;
				}
			}
			return ! $global;
		}
		if ( 'FLUSH' === $type ) {
			return self::has_top_level_word( $tokens, 'LOCK', $main ) || self::has_top_level_word( $tokens, 'EXPORT', $main );
		}
		if ( in_array( $type, array( 'ANALYZE', 'EXPLAIN', 'DESCRIBE', 'DESC' ), true ) && self::has_top_level_word( $tokens, 'ANALYZE', $main ) ) {
			// ANALYZE UPDATE runs the update.
			foreach ( array( 'UPDATE', 'DELETE', 'INSERT', 'REPLACE' ) as $word ) {
				if ( self::has_top_level_word( $tokens, $word, $main ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function unsafe_read_feature( $tokens ) {
		$blocked = array( 'LOAD_FILE', 'SLEEP', 'BENCHMARK', 'GET_LOCK' );
		foreach ( $tokens as $index => $token ) {
			if ( 'symbol' === $token['type'] ) {
				continue;
			}
			$word = strtoupper( $token['value'] );
			// The server also runs a built-in function whose name is quoted.
			if ( in_array( $word, $blocked, true ) && ( 'word' === $token['type'] || self::symbol_at( $tokens, $index + 1, '(' ) ) ) {
				return $word;
			}
			if ( 'word' !== $token['type'] ) {
				continue;
			}
			if ( 'INTO' === $word ) {
				$destination = isset( $tokens[ $index + 1 ] ) && 'word' === $tokens[ $index + 1 ]['type'] ? strtoupper( $tokens[ $index + 1 ]['value'] ) : '';
				return in_array( $destination, array( 'OUTFILE', 'DUMPFILE' ), true ) ? 'INTO ' . $destination : 'SELECT INTO';
			}
		}
		return '';
	}

	private static function execute_read_query( $sql, $parsed ) {
		$result = self::with_read_only_transaction(
			static function () use ( $sql, $parsed ) {
				self::limit_rows( $parsed, true );
				try {
					$rows = self::get_results( $sql );
				} finally {
					self::limit_rows( $parsed, false );
				}
				if ( is_wp_error( $rows ) ) {
					return self::failed_result();
				}
				return self::bounded_result( $rows, $parsed['tokens'] );
			}
		);
		// These messages are our own and hold no database details.
		return is_wp_error( $result ) ? self::failed_result( $result->get_error_message() ) : $result;
	}

	/** Without a LIMIT of its own, let the server stop after one row more than the answer can hold. */
	private static function limit_rows( $parsed, $on ) {
		global $wpdb;
		// SELECT ... INTO sends its rows elsewhere; a limit would cut that copy without a word.
		if ( 'SELECT' === $parsed['statement_type'] && ! self::has_top_level_word( $parsed['tokens'], 'INTO', $parsed['main_index'] ) ) {
			$wpdb->query( 'SET SESSION sql_select_limit = ' . ( $on ? self::MAX_RESULT_ROWS + 1 : 'DEFAULT' ) );
		}
	}

	private static function execute_write_query( $sql, $parsed ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! is_callable( array( $wpdb, 'query' ) ) ) {
			return self::failed_result();
		}
		if ( property_exists( $wpdb, 'last_error' ) ) {
			$wpdb->last_error = '';
		}
		$previous_suppression = null;
		if ( is_callable( array( $wpdb, 'suppress_errors' ) ) ) {
			$previous_suppression = $wpdb->suppress_errors( true );
		}
		$failure = 'The SQL statement failed; database error details were withheld. On a MyISAM table, part of the change may remain.';
		$failed  = true;
		$rows    = array();
		try {
			self::limit_rows( $parsed, true );
			$affected  = $wpdb->query( $sql );
			$failed    = false === $affected || self::last_error( $wpdb );
			$rows      = isset( $wpdb->last_result ) && is_array( $wpdb->last_result ) ? $wpdb->last_result : array();
			$insert_id = isset( $wpdb->insert_id ) ? (int) $wpdb->insert_id : null;
		} catch ( Throwable $e ) {
			$failed = true;
		} finally {
			self::limit_rows( $parsed, false );
			if ( null !== $previous_suppression ) {
				$wpdb->suppress_errors( $previous_suppression );
			}
		}
		if ( $failed ) {
			return self::failed_result( $failure );
		}
		$result = self::bounded_result( $rows, $parsed['tokens'] );
		// wpdb counts changed rows, and sets insert_id, only for a statement that starts with one of these words.
		$counted = 0 === $parsed['main_index'] && in_array( $parsed['statement_type'], array( 'INSERT', 'REPLACE', 'UPDATE', 'DELETE' ), true );
		$result['affected_rows'] = $counted && is_int( $affected ) ? $affected : null;
		$result['insert_id']     = $counted && in_array( $parsed['statement_type'], array( 'INSERT', 'REPLACE' ), true ) ? $insert_id : null;
		return $result;
	}

	private static function with_read_only_transaction( $callback ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! is_callable( array( $wpdb, 'query' ) ) || ! is_callable( array( $wpdb, 'get_var' ) ) ) {
			return new WP_Error( 'wpcmcp_code_sql_database_unavailable', 'The database connection is unavailable.', array( 'status' => 500 ) );
		}
		$previous_suppression = null;
		$started = false;
		try {
			if ( is_callable( array( $wpdb, 'suppress_errors' ) ) ) {
				$previous_suppression = $wpdb->suppress_errors( true );
			}
			if ( property_exists( $wpdb, 'last_error' ) ) {
				$wpdb->last_error = '';
			}
			$in_transaction = self::in_transaction();
			if ( null === $in_transaction ) {
				return new WP_Error( 'wpcmcp_code_sql_transaction_state_unknown', 'The current database transaction state is unknown; the read was not run.', array( 'status' => 500 ) );
			}
			if ( $in_transaction ) {
				return new WP_Error( 'wpcmcp_code_sql_transaction_active', 'A database transaction is already active; the read was not run.', array( 'status' => 409 ) );
			}
			if ( property_exists( $wpdb, 'last_error' ) ) {
				$wpdb->last_error = '';
			}
			$start_result = $wpdb->query( 'START TRANSACTION READ ONLY' );
			if ( false === $start_result ) {
				return new WP_Error( 'wpcmcp_code_sql_transaction_failed', 'The read-only transaction could not start; database details were withheld.', array( 'status' => 500 ) );
			}
			$started = true;
			try {
				$value = call_user_func( $callback );
			} catch ( Throwable $e ) {
				$value = self::failed_result();
			}
			$rollback_result = $wpdb->query( 'ROLLBACK' );
			$started = false;
			if ( false === $rollback_result ) {
				return new WP_Error( 'wpcmcp_code_sql_rollback_failed', 'The read-only transaction could not be closed; database details were withheld.', array( 'status' => 500 ) );
			}
			return $value;
		} catch ( Throwable $e ) {
			if ( $started ) {
				try {
					$wpdb->query( 'ROLLBACK' );
				} catch ( Throwable $rollback_error ) {
					// Do not put database exception details in the response.
				}
			}
			return new WP_Error( 'wpcmcp_code_sql_transaction_failed', 'The read-only transaction failed; database details were withheld.', array( 'status' => 500 ) );
		} finally {
			if ( null !== $previous_suppression && is_callable( array( $wpdb, 'suppress_errors' ) ) ) {
				try {
					$wpdb->suppress_errors( $previous_suppression );
				} catch ( Throwable $restore_error ) {
					// Suppression state cannot be reported without exposing implementation details.
				}
			}
		}
	}

	/** True or false, or null when the server does not tell. */
	private static function in_transaction() {
		global $wpdb;
		$state = $wpdb->get_var( 'SELECT @@session.in_transaction' ); // MariaDB only.
		if ( null !== $state && false !== $state && ! self::last_error( $wpdb ) ) {
			return in_array( strtolower( (string) $state ), array( '1', 'true' ), true );
		}
		// MySQL: outside a transaction a savepoint is gone at once, so releasing it fails with error 1305.
		if ( false === $wpdb->query( 'SAVEPOINT wpcmcp_probe' ) ) {
			return null;
		}
		if ( false !== $wpdb->query( 'RELEASE SAVEPOINT wpcmcp_probe' ) ) {
			return true;
		}
		$code = isset( $wpdb->dbh ) && $wpdb->dbh instanceof mysqli ? $wpdb->dbh->errno : 0;
		return 1305 === $code || false !== stripos( (string) $wpdb->last_error, 'does not exist' ) ? false : null;
	}

	private static function get_results( $sql ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! is_callable( array( $wpdb, 'get_results' ) ) ) {
			return new WP_Error( 'wpcmcp_code_sql_database_unavailable', 'The database connection is unavailable.', array( 'status' => 500 ) );
		}
		if ( property_exists( $wpdb, 'last_error' ) ) {
			$wpdb->last_error = '';
		}
		$rows = $wpdb->get_results( $sql, ARRAY_A );
		if ( false === $rows || null === $rows || self::last_error( $wpdb ) ) {
			return new WP_Error( 'wpcmcp_code_sql_query_failed', 'The SQL statement failed; database error details were withheld.', array( 'status' => 400 ) );
		}
		return is_array( $rows ) ? $rows : array();
	}

	private static function last_error( $wpdb ) {
		return is_object( $wpdb ) && isset( $wpdb->last_error ) && '' !== (string) $wpdb->last_error;
	}

	private static function failed_result( $message = 'The SQL statement failed; database error details were withheld.' ) {
		return array(
			'rows'      => array(),
			'row_count' => 0,
			'truncated' => false,
			'error'     => $message,
		);
	}

	private static function bounded_result( $rows, $tokens ) {
		$mask_all  = self::has_sensitive_reference( $tokens );
		$expected  = self::renamed_star_columns( $tokens );
		$rows      = is_array( $rows ) ? array_values( $rows ) : array();
		$selected  = array();
		$truncated = count( $rows ) > self::MAX_RESULT_ROWS;
		foreach ( $rows as $row ) {
			if ( count( $selected ) >= self::MAX_RESULT_ROWS ) {
				$truncated = true;
				break;
			}
			$row = self::normalize_row( $row );
			$renamed = array_diff( $expected, array_map( 'strtolower', array_map( 'strval', array_keys( $row ) ) ) );
			$row     = self::mask_sensitive_columns( $row, $mask_all || $renamed );
			$trial = $selected;
			$trial[] = $row;
			$encoded = json_encode( array( 'rows' => $trial, 'row_count' => count( $trial ), 'truncated' => true ), JSON_INVALID_UTF8_SUBSTITUTE );
			if ( ! is_string( $encoded ) || strlen( $encoded ) > self::MAX_RESULT_BYTES ) {
				$truncated = true;
				break;
			}
			$selected[] = $row;
		}
		$encoded = json_encode( array( 'rows' => $selected, 'row_count' => count( $selected ), 'truncated' => $truncated ), JSON_INVALID_UTF8_SUBSTITUTE );
		if ( ! is_string( $encoded ) || strlen( $encoded ) > self::MAX_RESULT_BYTES ) {
			return array( 'rows' => array(), 'row_count' => 0, 'truncated' => true );
		}
		return array( 'rows' => $selected, 'row_count' => count( $selected ), 'truncated' => $truncated );
	}

	private static function normalize_row( $row ) {
		if ( is_object( $row ) ) {
			$row = get_object_vars( $row );
		}
		if ( ! is_array( $row ) ) {
			return array( 'value' => self::normalize_value( $row ) );
		}
		$normalized = array();
		foreach ( $row as $key => $value ) {
			$normalized[ (string) $key ] = self::normalize_value( $value );
		}
		return $normalized;
	}

	private static function normalize_value( $value ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( is_array( $value ) ) {
			$normalized = array();
			foreach ( $value as $key => $child ) {
				$normalized[ $key ] = self::normalize_value( $child );
			}
			return $normalized;
		}
		if ( is_string( $value ) ) {
			$encoded = json_encode( $value, JSON_INVALID_UTF8_SUBSTITUTE );
			$value = is_string( $encoded ) ? json_decode( $encoded ) : '';
			return class_exists( 'WPCMCP_Code_Gate' ) ? WPCMCP_Code_Gate::mask_output( $value ) : $value;
		}
		if ( is_null( $value ) || is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		return (string) $value;
	}

	private static function mask_sensitive_columns( $row, $mask_all = false ) {
		$session_row = false;
		foreach ( $row as $key => $value ) {
			if ( 'meta_key' === strtolower( (string) $key ) && is_string( $value ) && in_array( strtolower( $value ), array( 'session_tokens', '_session_tokens', '_application_passwords' ), true ) ) {
				$session_row = true;
			}
		}
		foreach ( $row as $key => $value ) {
			$name = strtolower( (string) $key );
			if ( $mask_all || in_array( $name, array( 'user_pass', 'user_activation_key', 'session_tokens' ), true ) || ( $session_row && 'meta_value' === $name ) ) {
				$row[ $key ] = '[REDACTED]';
			}
		}
		return $row;
	}

	/**
	 * SELECT * names no column. When the query can also rename the columns, by a UNION or a column list, the secret
	 * columns must show up under their own names; if one does not, it is in the row under another name.
	 */
	private static function renamed_star_columns( $tokens ) {
		$expected = array();
		$star     = false;
		$renames  = false;
		foreach ( $tokens as $index => $token ) {
			if ( 'symbol' === $token['type'] ) {
				$star = $star || ( '*' === $token['value'] && ! ( self::symbol_at( $tokens, $index - 1, '(' ) && self::symbol_at( $tokens, $index + 1, ')' ) ) );
				if ( ')' === $token['value'] ) {
					$next    = $index + ( self::word_at( $tokens, $index + 1, 'AS' ) ? 2 : 1 );
					$renames = $renames || ( isset( $tokens[ $next ] ) && 'symbol' !== $tokens[ $next ]['type'] && self::symbol_at( $tokens, $next + 1, '(' ) );
				}
				continue;
			}
			if ( 'word' === $token['type'] ) {
				$word    = strtoupper( $token['value'] );
				$star    = $star || 'TABLE' === $word;
				$renames = $renames || in_array( $word, array( 'UNION', 'INTERSECT', 'EXCEPT', 'MINUS', 'WITH' ), true );
			}
			if ( self::is_user_table( $token['value'], 'users' ) ) {
				$expected[] = 'user_pass';
				$expected[] = 'user_activation_key';
			} elseif ( self::is_user_table( $token['value'], 'usermeta' ) ) {
				$expected[] = 'meta_key';
				$expected[] = 'meta_value';
			}
		}
		return $star && $renames ? array_unique( $expected ) : array();
	}

	/** The WordPress table, also of another site or prefix, and the custom table names of wp-config.php. */
	private static function is_user_table( $name, $table ) {
		global $wpdb;
		return 1 === preg_match( '/(?:^|_)' . $table . '\z/i', $name ) || ( isset( $wpdb->$table ) && 0 === strcasecmp( (string) $wpdb->$table, $name ) );
	}

	private static function has_sensitive_reference( $tokens ) {
		$has_meta_value = false;
		$has_session_key = false;
		$has_usermeta = false;
		foreach ( $tokens as $token ) {
			// A quoted text can be a column alias too: SELECT 1 AS 'user_pass'.
			if ( 'symbol' !== $token['type'] ) {
				$name = strtolower( $token['value'] );
				if ( in_array( $name, array( 'user_pass', 'user_activation_key', 'session_tokens', '_session_tokens' ), true ) ) {
					return true;
				}
				if ( 'meta_value' === $name ) {
					$has_meta_value = true;
				}
				if ( 'meta_key' === $name ) {
					$has_session_key = true;
				}
				if ( self::is_user_table( $name, 'usermeta' ) ) {
					$has_usermeta = true;
				}
			}
		}
		return ( $has_meta_value && $has_session_key ) || ( $has_meta_value && $has_usermeta );
	}

	private static function preview_write( $sql, $parsed ) {
		$complete = true;
		$tables   = self::table_names( $parsed['tokens'], $parsed['statement_type'], $parsed['main_index'], $complete );
		if ( count( $tables ) > self::MAX_PREVIEW_TABLES ) {
			return self::error( 'wpcmcp_code_sql_preview_too_large', 'The SQL statement references too many tables for a safe dry run.', 400 );
		}
		$preview = self::with_read_only_transaction(
			static function () use ( $tables, $complete, $sql, $parsed ) {
				$engines = self::read_table_engines( $tables );
				if ( is_wp_error( $engines ) ) {
					return $engines;
				}
				$matching_rows = null;
				$unsafe = self::unsafe_read_feature( $parsed['tokens'] );
				if ( in_array( $parsed['statement_type'], array( 'UPDATE', 'DELETE' ), true ) && '' === $unsafe ) {
					$count_sql = self::matching_count_sql( $sql, $parsed );
					if ( is_string( $count_sql ) ) {
						$rows = self::get_results( $count_sql );
						if ( is_array( $rows ) && isset( $rows[0] ) ) {
							$row   = self::normalize_row( $rows[0] );
							$value = isset( $row['matching_rows'] ) ? $row['matching_rows'] : null;
							if ( is_numeric( $value ) ) {
								$matching_rows = max( 0, (int) $value );
							}
						}
					}
				}
				$ddl = self::is_implicit_commit_type( $parsed['statement_type'] );
				$rollbackable = ! $ddl && $complete && ! empty( $engines ) && ! in_array( false, array_map( static function ( $row ) {
					return in_array( strtoupper( $row['engine'] ), array( 'INNODB', 'XTRADB' ), true );
				}, $engines ), true );
				$transactionality = $ddl ? 'not transactional' : ( $rollbackable ? 'transactional' : 'not transactional' );
				$warnings = array();
				if ( in_array( $parsed['statement_type'], array( 'UPDATE', 'DELETE' ), true ) && '' !== $unsafe ) {
					$warnings[] = 'Matching rows were not counted because the statement contains a function that the read tool blocks.';
				} elseif ( in_array( $parsed['statement_type'], array( 'UPDATE', 'DELETE' ), true ) && null === $matching_rows ) {
					$warnings[] = 'Matching rows could not be counted. Check the statement before you run it.';
				}
				if ( $ddl ) {
					$warnings[] = 'This statement can commit implicitly and cannot be rolled back; restore from a verified backup.';
				} elseif ( ! $rollbackable ) {
					$warnings[] = 'The table engine is non-transactional or unknown; the write cannot be assumed to roll back.';
				} else {
					$warnings[] = 'A successful call is committed at once and can only be undone from a backup. Rollbackable means that the server undoes a statement that fails halfway.';
				}
				return array(
					'statement_type'   => $parsed['statement_type'],
					'table_engines'    => $engines,
					'transactionality' => $transactionality,
					'rollbackable'     => $rollbackable,
					'matching_rows'    => $matching_rows,
					'warnings'         => $warnings,
					'rollback_limits'  => self::rollback_limits(),
				);
			}
		);
		return $preview;
	}

	private static function read_table_engines( $tables ) {
		global $wpdb;
		$engines = array();
		foreach ( $tables as $table ) {
			$name   = $table['name'];
			$schema = $table['schema'];
			$query  = 'SHOW TABLE STATUS';
			if ( '' !== $schema ) {
				$query .= ' FROM `' . str_replace( '`', '``', $schema ) . '`';
			}
			$query .= ' WHERE Name = %s';
			if ( ! is_object( $wpdb ) || ! is_callable( array( $wpdb, 'prepare' ) ) ) {
				return new WP_Error( 'wpcmcp_code_sql_preview_failed', 'Table engine information is unavailable; database details were withheld.', array( 'status' => 500 ) );
			}
			$prepared = $wpdb->prepare( $query, $name );
			if ( ! is_string( $prepared ) ) {
				return new WP_Error( 'wpcmcp_code_sql_preview_failed', 'Table engine information is unavailable; database details were withheld.', array( 'status' => 500 ) );
			}
			$rows = self::get_results( $prepared );
			if ( is_wp_error( $rows ) ) {
				return new WP_Error( 'wpcmcp_code_sql_preview_failed', 'Table engine information is unavailable; database details were withheld.', array( 'status' => 500 ) );
			}
			$row = isset( $rows[0] ) ? self::normalize_row( $rows[0] ) : array();
			$engine = isset( $row['Engine'] ) && is_scalar( $row['Engine'] ) && '' !== (string) $row['Engine'] ? (string) $row['Engine'] : 'unknown';
			$count  = isset( $row['Rows'] ) && is_numeric( $row['Rows'] ) ? (int) $row['Rows'] : null;
			$engines[] = array( 'table' => ( '' !== $schema ? $schema . '.' : '' ) . $name, 'engine' => $engine, 'rows' => $count );
		}
		return $engines;
	}

	/** @param bool $complete Set to false when a table may be missing from the list. */
	private static function table_names( $tokens, $type, $main_index, &$complete ) {
		$tables = array();
		for ( $i = $main_index, $count = count( $tokens ); $i < $count; $i++ ) {
			if ( 0 !== $tokens[ $i ]['depth'] || 'word' !== $tokens[ $i ]['type'] ) {
				continue;
			}
			$word = strtoupper( $tokens[ $i ]['value'] );
			$next = null;
			if ( ( $i === $main_index && in_array( $type, array( 'UPDATE', 'INSERT', 'REPLACE' ), true ) ) || in_array( $word, array( 'FROM', 'JOIN', 'STRAIGHT_JOIN' ), true ) ) {
				$next = $i + 1;
				while ( isset( $tokens[ $next ] ) && 'word' === $tokens[ $next ]['type'] && in_array( strtoupper( $tokens[ $next ]['value'] ), array( 'LOW_PRIORITY', 'HIGH_PRIORITY', 'DELAYED', 'IGNORE', 'INTO' ), true ) ) {
					$next++;
				}
				self::add_table_list( $tokens, $next, $tables, $complete );
				continue;
			}
			if ( 'INTO' === $word && ! in_array( $type, array( 'INSERT', 'REPLACE' ), true ) ) {
				$next = $i + 1;
			} elseif ( 'TABLE' === $word ) {
				$next = $i + 1;
				if ( self::word_at( $tokens, $next, 'IF' ) && self::word_at( $tokens, $next + 1, 'NOT' ) && self::word_at( $tokens, $next + 2, 'EXISTS' ) ) {
					$next += 3;
				} elseif ( self::word_at( $tokens, $next, 'IF' ) && self::word_at( $tokens, $next + 1, 'EXISTS' ) ) {
					$next += 2;
				}
			} elseif ( 'TRUNCATE' === $word && 'TRUNCATE' === $type ) {
				$next = $i + 1 + ( self::word_at( $tokens, $i + 1, 'TABLE' ) ? 1 : 0 );
			} elseif ( 'TO' === $word && 'RENAME' === $type ) {
				$next = $i + 1;
			}
			if ( null === $next ) {
				continue;
			}
			while ( is_array( self::table_parts_at( $tokens, $next ) ) ) {
				$parts = self::table_parts_at( $tokens, $next );
				$key = $parts['schema'] . '.' . $parts['name'];
				$tables[ $key ] = $parts;
				$next = self::table_parts_end_index( $tokens, $next );
				if ( ! isset( $tokens[ $next ] ) || 'symbol' !== $tokens[ $next ]['type'] || ',' !== $tokens[ $next ]['value'] || 0 !== $tokens[ $next ]['depth'] ) {
					break;
				}
				$next++;
			}
		}
		return array_values( $tables );
	}

	/** Add the tables of a FROM or UPDATE list. Between two commas may stand an alias, a join, or an index hint. */
	private static function add_table_list( $tokens, $index, &$tables, &$complete ) {
		$expected = true;
		while ( isset( $tokens[ $index ] ) && 0 === $tokens[ $index ]['depth'] ) {
			$is_group = self::symbol_at( $tokens, $index, '(' );
			if ( $expected ) {
				$expected = false;
				$parts    = self::table_parts_at( $tokens, $index );
				if ( is_array( $parts ) ) {
					$tables[ $parts['schema'] . '.' . $parts['name'] ] = $parts;
					$index = self::table_parts_end_index( $tokens, $index );
					continue;
				}
				// A subquery cannot be changed. Any other group holds tables that this list does not name.
				if ( ! $is_group || ! ( self::word_at( $tokens, $index + 1, 'SELECT' ) || self::word_at( $tokens, $index + 1, 'WITH' ) ) ) {
					$complete = false;
				}
			}
			if ( self::symbol_at( $tokens, $index, ')' ) ) {
				return;
			}
			if ( $is_group ) {
				$index = self::after_group( $tokens, $index );
				if ( null === $index ) {
					return;
				}
				continue;
			}
			if ( 'word' === $tokens[ $index ]['type'] && in_array( strtoupper( $tokens[ $index ]['value'] ), array( 'SET', 'WHERE', 'GROUP', 'HAVING', 'ORDER', 'LIMIT', 'RETURNING', 'UNION', 'VALUES', 'VALUE', 'SELECT', 'WITH', 'TABLE', 'DUPLICATE' ), true ) ) {
				return;
			}
			$expected = self::symbol_at( $tokens, $index, ',' );
			$index++;
		}
	}

	private static function table_parts_at( $tokens, $index ) {
		if ( ! isset( $tokens[ $index ] ) || ! in_array( $tokens[ $index ]['type'], array( 'word', 'identifier' ), true ) ) {
			return null;
		}
		$first = (string) $tokens[ $index ]['value'];
		if ( 'identifier' === $tokens[ $index ]['type'] ) {
			$first = str_replace( '``', '`', $first );
		}
		$parts = array( $first );
		$index++;
		while ( isset( $tokens[ $index ], $tokens[ $index + 1 ] ) && 'symbol' === $tokens[ $index ]['type'] && '.' === $tokens[ $index ]['value'] && in_array( $tokens[ $index + 1 ]['type'], array( 'word', 'identifier' ), true ) ) {
			$value = (string) $tokens[ $index + 1 ]['value'];
			$parts[] = 'identifier' === $tokens[ $index + 1 ]['type'] ? str_replace( '``', '`', $value ) : $value;
			$index += 2;
		}
		if ( count( $parts ) > 2 ) {
			return null;
		}
		return array( 'schema' => 2 === count( $parts ) ? $parts[0] : '', 'name' => end( $parts ) );
	}

	private static function table_parts_end_index( $tokens, $index ) {
		$index++;
		while ( isset( $tokens[ $index ], $tokens[ $index + 1 ] ) && 'symbol' === $tokens[ $index ]['type'] && '.' === $tokens[ $index ]['value'] && in_array( $tokens[ $index + 1 ]['type'], array( 'word', 'identifier' ), true ) ) {
			$index += 2;
		}
		return $index;
	}

	private static function matching_count_sql( $sql, $parsed ) {
		$tokens = $parsed['tokens'];
		$type   = $parsed['statement_type'];
		$main   = $parsed['main_index'];
		$from_index = null;
		$from_end   = null;
		if ( 'UPDATE' === $type ) {
			$table_start = $main + 1;
			while ( isset( $tokens[ $table_start ] ) && in_array( strtoupper( $tokens[ $table_start ]['value'] ), array( 'LOW_PRIORITY', 'IGNORE' ), true ) ) {
				$table_start++;
			}
			$set_index = self::top_level_word_index( $tokens, 'SET', $table_start );
			if ( null === $set_index || $set_index <= $table_start ) {
				return null;
			}
			$from_index = $table_start;
			$from_end   = $set_index - 1;
		} else {
			$from_token = self::top_level_word_index( $tokens, 'FROM', $main + 1 );
			if ( null === $from_token ) {
				return null;
			}
			$from_index = $from_token + 1;
			$where_index = self::top_level_word_index( $tokens, 'WHERE', $main + 1 );
			$clause_end = self::first_clause_index( $tokens, $main + 1 );
			$from_end = ( null !== $where_index ? $where_index : $clause_end ) - 1;
		}
		$where_index = self::top_level_word_index( $tokens, 'WHERE', $main + 1 );
		$clause_end  = self::first_clause_index( $tokens, $main + 1 );
		if ( $from_end >= $clause_end ) {
			$from_end = $clause_end - 1;
		}
		if ( ! isset( $tokens[ $from_index ], $tokens[ $from_end ] ) || $from_end < $from_index ) {
			return null;
		}
		$from_sql = substr( $sql, $tokens[ $from_index ]['start'], $tokens[ $from_end ]['end'] - $tokens[ $from_index ]['start'] );
		$where_sql = '';
		if ( null !== $where_index ) {
			$where_start = $where_index + 1;
			$where_end   = $clause_end - 1;
			if ( isset( $tokens[ $where_start ], $tokens[ $where_end ] ) && $where_end >= $where_start ) {
				$where_sql = substr( $sql, $tokens[ $where_start ]['start'], $tokens[ $where_end ]['end'] - $tokens[ $where_start ]['start'] );
			}
		}
		return 'SELECT COUNT(*) AS matching_rows FROM ' . $from_sql . ( '' !== $where_sql ? ' WHERE ' . $where_sql : '' );
	}

	private static function top_level_word_index( $tokens, $word, $from_index = 0 ) {
		for ( $i = $from_index, $count = count( $tokens ); $i < $count; $i++ ) {
			if ( 0 === $tokens[ $i ]['depth'] && self::word_at( $tokens, $i, $word ) ) {
				return $i;
			}
		}
		return null;
	}

	private static function first_clause_index( $tokens, $from_index ) {
		$found = count( $tokens );
		foreach ( array( 'ORDER', 'LIMIT', 'RETURNING' ) as $word ) {
			$index = self::top_level_word_index( $tokens, $word, $from_index );
			if ( null !== $index ) {
				$found = min( $found, $index );
			}
		}
		return $found;
	}

	private static function is_implicit_commit_type( $type ) {
		return in_array( $type, array( 'ALTER', 'ANALYZE', 'BEGIN', 'CACHE', 'CHANGE', 'CHECK', 'COMMIT', 'CREATE', 'DROP', 'FLUSH', 'GRANT', 'LOAD', 'LOCK', 'OPTIMIZE', 'RENAME', 'REPAIR', 'RESET', 'REVOKE', 'ROLLBACK', 'SET', 'SHUTDOWN', 'START', 'STOP', 'TRUNCATE', 'UNLOCK' ), true );
	}

	private static function rollback_limits() {
		return array(
			'ALTER, DROP, TRUNCATE, and changes to MyISAM tables cannot be rolled back; restore them from a verified backup.',
			'Emails, messages, webhooks, payments, refunds, and work done through another service API cannot be undone.',
			'Visitor orders, form entries, comments, and edits made after a backup are lost if that backup is restored.',
			'Files that were not in the backup, server settings, cron jobs, and other sites in the hosting account are not restored.',
			'Backups or logs deleted from the same server cannot be restored from that server; secrets printed or sent away must be changed.',
		);
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
