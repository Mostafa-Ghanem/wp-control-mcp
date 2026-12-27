<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Guard {
	/* Not translated: modules call this while they load, before the text domain may be used. */
	public static function write_schema( $properties, $required = array() ) {
		$properties = is_array( $properties ) ? $properties : array();
		$properties = array_merge(
			$properties,
			array(
				'confirm'             => array( 'type' => 'boolean', 'description' => 'Set to true to apply this write.' ),
				'dry_run'             => array( 'type' => 'boolean', 'description' => 'Return the current state and its hash without changing anything. Wins over confirm.' ),
				'expected_state_hash' => array( 'type' => 'string', 'description' => 'State hash from the matching read ability or from dry_run.' ),
			)
		);

		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => is_array( $required ) ? array_values( array_unique( $required ) ) : array(),
			'additionalProperties' => false,
		);
	}

	public static function state_hash( $state ) {
		// serialize(), not JSON: wp_json_encode() rewrites invalid UTF-8, so two different states could share a hash.
		return hash( 'sha256', serialize( self::canonicalize( $state ) ) );
	}

	/* REST schemas also accept "true" and 1 as booleans, so a safety flag is on unless it is clearly false. */
	public static function flag( $input, $key ) {
		return isset( $input[ $key ] ) && ! in_array( $input[ $key ], array( false, 0, '0', 'false', 'FALSE', '' ), true );
	}

	public static function run_write( $spec ) {
		$spec  = is_array( $spec ) ? $spec : array();
		$input = isset( $spec['input'] ) && is_array( $spec['input'] ) ? $spec['input'] : array();
		// Anything that is not clearly false must not write.
		$dry   = self::flag( $input, 'dry_run' );

		if ( ! $dry && ( ! array_key_exists( 'confirm', $input ) || true !== $input['confirm'] ) ) {
			return new WP_Error( 'wpcmcp_confirmation_required', __( 'Set confirm to true to apply this write.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( ! $dry && ( ! isset( $input['expected_state_hash'] ) || '' === $input['expected_state_hash'] ) ) {
			return new WP_Error( 'wpcmcp_state_hash_required', __( 'The expected state hash is required.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		// Guardrails (GR1): before the first read, for a dry run too.
		$allowed = apply_filters( 'wpcmcp_guard_write_allowed', true, $spec );
		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		$read = isset( $spec['read'] ) && is_callable( $spec['read'] ) ? $spec['read'] : null;
		if ( ! $read ) {
			return self::error( 'wpcmcp_read_failed', __( 'The current state could not be read.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		try {
			$before = call_user_func( $read );
		} catch ( Throwable $e ) {
			return self::error( 'wpcmcp_read_failed', __( 'The current state could not be read.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		if ( ! is_array( $before ) ) {
			return self::error( 'wpcmcp_read_failed', __( 'The current state could not be read.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}

		$before_hash = self::state_hash( $before );
		if ( $dry ) {
			return array(
				'applied'          => false,
				'dry_run'          => true,
				'state_hash'       => $before_hash,
				'checkpoint_id'    => 0,
				'audit_request_id' => '',
				'before'           => $before,
				'after'            => $before,
			);
		}
		if ( $input['expected_state_hash'] !== $before_hash ) {
			return new WP_Error(
				'wpcmcp_edit_conflict',
				__( 'The resource changed after it was read. Read it again before writing.', 'wp-control-mcp' ),
				array( 'status' => 409, 'current_state_hash' => $before_hash )
			);
		}

		try {
			$checkpoint_id = WPCMCP_State_Checkpoint::create(
				isset( $spec['resource_type'] ) ? $spec['resource_type'] : '',
				isset( $spec['resource_id'] ) ? $spec['resource_id'] : '',
				isset( $spec['ability'] ) ? $spec['ability'] : '',
				$before
			);
		} catch ( Throwable $e ) {
			$checkpoint_id = 0;
		}
		if ( is_wp_error( $checkpoint_id ) || ! $checkpoint_id ) {
			return new WP_Error( 'wpcmcp_checkpoint_failed', __( 'No changes were made because the state checkpoint could not be created.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}

		$apply = isset( $spec['apply'] ) && is_callable( $spec['apply'] ) ? $spec['apply'] : null;
		try {
			$applied = $apply ? call_user_func( $apply, $before ) : false;
		} catch ( Throwable $e ) {
			return self::fail_write( $spec, $before, $checkpoint_id, 'wpcmcp_callback_exception' );
		}
		if ( is_wp_error( $applied ) ) {
			return self::fail_write( $spec, $before, $checkpoint_id, self::safe_code( $applied ) );
		}
		if ( true !== $applied ) {
			return self::fail_write( $spec, $before, $checkpoint_id, 'wpcmcp_apply_failed' );
		}

		try {
			$after = call_user_func( $read );
		} catch ( Throwable $e ) {
			return self::fail_write( $spec, $before, $checkpoint_id, 'wpcmcp_read_failed' );
		}
		if ( is_wp_error( $after ) || ! is_array( $after ) ) {
			return self::fail_write( $spec, $before, $checkpoint_id, is_wp_error( $after ) ? self::safe_code( $after ) : 'wpcmcp_read_failed' );
		}

		$verify = isset( $spec['verify'] ) && is_callable( $spec['verify'] ) ? $spec['verify'] : null;
		try {
			$verified = $verify ? call_user_func( $verify, $after, $before ) : false;
		} catch ( Throwable $e ) {
			return self::fail_write( $spec, $before, $checkpoint_id, 'wpcmcp_callback_exception' );
		}
		if ( is_wp_error( $verified ) ) {
			return self::fail_write( $spec, $before, $checkpoint_id, self::safe_code( $verified ) );
		}
		if ( true !== $verified ) {
			return self::fail_write( $spec, $before, $checkpoint_id, 'wpcmcp_verify_failed' );
		}

		$audit_request_id = WPCMCP_Audit::log(
			isset( $spec['ability'] ) ? $spec['ability'] : '',
			isset( $spec['operation'] ) ? $spec['operation'] : '',
			isset( $spec['resource_type'] ) ? $spec['resource_type'] : '',
			isset( $spec['resource_id'] ) ? $spec['resource_id'] : '',
			$before,
			$after,
			'success',
			'',
			$checkpoint_id
		);

		return array(
			'applied'          => true,
			'dry_run'          => false,
			'state_hash'       => self::state_hash( $after ),
			'checkpoint_id'    => (int) $checkpoint_id,
			'audit_request_id' => $audit_request_id,
			'before'           => $before,
			'after'            => $after,
		);
	}

	private static function fail_write( $spec, $before, $checkpoint_id, $cause ) {
		$restore_info = null;
		$restore      = isset( $spec['restore'] ) && is_callable( $spec['restore'] ) ? $spec['restore'] : null;
		if ( $restore ) {
			try {
				$result = call_user_func( $restore, $before );
				if ( is_array( $result ) ) {
					$restore_info = $result;
				}
			} catch ( Throwable $e ) {
				$restore_info = null;
			}
		}

		$now      = null;
		$read     = isset( $spec['read'] ) && is_callable( $spec['read'] ) ? $spec['read'] : null;
		$readable = false;
		if ( $read ) {
			try {
				$now      = call_user_func( $read );
				$readable = is_array( $now );
			} catch ( Throwable $e ) {
				$readable = false;
			}
		}

		$rolled_back = false;
		if ( $readable ) {
			$same = isset( $spec['same'] ) && is_callable( $spec['same'] ) ? $spec['same'] : null;
			try {
				$rolled_back = $same ? ( true === call_user_func( $same, $now, $before ) ) : ( self::state_hash( $now ) === self::state_hash( $before ) );
			} catch ( Throwable $e ) {
				$rolled_back = false;
			}
		}

		$status = $rolled_back ? 'rolled_back' : 'failed';
		$audit_request_id = WPCMCP_Audit::log(
			isset( $spec['ability'] ) ? $spec['ability'] : '',
			isset( $spec['operation'] ) ? $spec['operation'] : '',
			isset( $spec['resource_type'] ) ? $spec['resource_type'] : '',
			isset( $spec['resource_id'] ) ? $spec['resource_id'] : '',
			$before,
			$readable ? $now : array(),
			$status,
			$cause,
			$checkpoint_id
		);
		$data = array(
			'status'           => 500,
			'cause'            => $cause,
			'rolled_back'      => $rolled_back,
			'checkpoint_id'    => (int) $checkpoint_id,
			'audit_request_id' => $audit_request_id,
		);
		if ( null !== $restore_info ) {
			$data['restore_info'] = $restore_info;
		}
		return new WP_Error( 'wpcmcp_write_failed', __( 'The write failed. Check the resource state before trying again.', 'wp-control-mcp' ), $data );
	}

	private static function safe_code( $error ) {
		$code = is_wp_error( $error ) ? sanitize_key( (string) $error->get_error_code() ) : '';
		return '' !== $code ? $code : 'wpcmcp_callback_failed';
	}

	private static function error( $code, $message, $data ) {
		return new WP_Error( $code, $message, $data );
	}

	/* Sort keys at every level. Building new arrays also drops references, which serialize() would show. */
	private static function canonicalize( $value ) {
		if ( is_object( $value ) ) {
			$value = array( '__object' => get_class( $value ), '__properties' => get_object_vars( $value ) );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		ksort( $value, SORT_STRING );
		$canonical = array();
		foreach ( $value as $key => $item ) {
			$canonical[ $key ] = self::canonicalize( $item );
		}
		return $canonical;
	}
}
