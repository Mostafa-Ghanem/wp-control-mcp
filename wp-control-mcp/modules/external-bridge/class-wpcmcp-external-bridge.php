<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_External_Bridge {
	const OPTION      = 'wpcmcp_external_profiles';
	const PAGE_SLUG   = 'wpcmcp-external-profiles';
	const NONCE_ACTION = 'wpcmcp_save_external_profiles';

	private static $profile_cache = array();
	private static $providers     = null;

	public static function abilities() {
		return array();
	}

	public static function boot() {
		add_filter( 'wpcmcp_meta_resolve_tool', array( __CLASS__, 'resolve_tool' ), 10, 2 );
		add_filter( 'wpcmcp_guardrail_targets', array( __CLASS__, 'add_targets' ) );
		add_action( 'admin_menu', array( __CLASS__, 'add_settings_page' ) );
		add_action( 'admin_post_wpcmcp_save_external_profiles', array( __CLASS__, 'save_profiles' ) );
	}

	/**
	 * Return an exact ability match only when an enabled provider lists it.
	 * A provider is a profile file, not a namespace: two files may hold names of the same plugin.
	 */
	public static function resolve_tool( $resolved, $name ) {
		if ( null !== $resolved || ! is_string( $name ) || ! function_exists( 'wp_has_ability' ) || ! wp_has_ability( $name ) ) {
			return $resolved;
		}

		$strictness = array( 'read' => 0, 'write' => 1, 'danger' => 2 );
		$match      = null;
		foreach ( self::enabled_providers() as $provider ) {
			$profiles = self::load_profiles( $provider );
			if ( ! isset( $profiles[ $name ] ) ) {
				continue;
			}
			// One bad entry hides the ability, so that a looser entry elsewhere cannot replace it.
			if ( ! self::valid_profile( $profiles[ $name ] ) ) {
				return null;
			}
			if ( null === $match || $strictness[ $profiles[ $name ]['mode'] ] > $strictness[ $match['mode'] ] ) {
				$match = $profiles[ $name ];
			}
		}

		return null === $match ? null : array( 'ability' => wp_get_ability( $name ), 'profile' => $match );
	}

	/**
	 * Tell guardrails what a profiled write touches. All installed profiles count, enabled or not: a rule also has to hold
	 * when another server runs the ability. An entry that is already there stays.
	 */
	public static function add_targets( $targets ) {
		$targets = is_array( $targets ) ? $targets : array();
		foreach ( self::available_providers() as $provider ) {
			foreach ( self::load_profiles( $provider ) as $name => $profile ) {
				if ( ! isset( $targets[ $name ] ) && isset( $profile['targets'] ) && is_callable( $profile['targets'] ) ) {
					$targets[ $name ] = $profile['targets'];
				}
			}
		}
		return $targets;
	}

	/** Execute a bridged tool using profile mode instead of the plugin's annotations. */
	public static function execute( $tool, $arguments, $confirm ) {
		if ( ! is_array( $tool ) || ! isset( $tool['ability'], $tool['profile'], $tool['mode'] ) || ! is_object( $tool['ability'] ) || ! is_array( $tool['profile'] ) ) {
			return self::error( 'wpcmcp_tool_not_found', 'The requested tool was not found.', 404 );
		}

		$ability = $tool['ability'];
		$profile = $tool['profile'];
		$name    = $ability->get_name();
		$mode    = $tool['mode'];
		if ( ! in_array( $mode, array( 'read', 'write', 'danger' ), true ) ) {
			return self::error( 'wpcmcp_tool_not_found', 'The requested tool was not found.', 404 );
		}
		if ( in_array( $mode, array( 'write', 'danger' ), true ) && true !== $confirm ) {
			return self::mark_reversible( self::error( 'wpcmcp_confirmation_required', 'Set call-level confirm to true to apply this write.', 400 ), $profile );
		}

		$base_schema = is_callable( array( $ability, 'get_input_schema' ) ) ? $ability->get_input_schema() : array();
		$input_schema = self::extend_input_schema( $ability, $profile );
		if ( is_wp_error( $input_schema ) ) {
			return self::mark_reversible( $input_schema, $profile );
		}
		$arguments = is_array( $arguments ) ? $arguments : ( is_object( $arguments ) ? get_object_vars( $arguments ) : array() );
		$profile_fields = self::profile_fields( $base_schema, $input_schema );
		if ( isset( $profile['dry_run_field'] ) && ! array_key_exists( $profile['dry_run_field'], $profile_fields ) ) {
			return self::mark_reversible( self::error( 'wpcmcp_profile_schema_invalid', 'The preview field is not in the extended input schema.', 500 ), $profile );
		}
		$native_arguments = $arguments;
		foreach ( $profile_fields as $field => $unused ) {
			unset( $native_arguments[ $field ] );
		}
		$defaults = isset( $profile['defaults'] ) && is_array( $profile['defaults'] ) ? $profile['defaults'] : array();
		foreach ( $defaults as $field => $value ) {
			if ( ! array_key_exists( $field, $native_arguments ) ) {
				$native_arguments[ $field ] = $value;
			}
		}
		$input_error = self::validate_profile_input( $arguments, $base_schema, $input_schema );
		if ( is_wp_error( $input_error ) ) {
			return self::mark_reversible( $input_error, $profile );
		}
		$ability_arguments = ! $base_schema && array() === $native_arguments ? null : $native_arguments;

		if ( 'read' === $mode ) {
			$result = self::execute_ability( $ability, $ability_arguments );
			if ( empty( $profile['audit'] ) || ( is_wp_error( $result ) && 'ability_invalid_permissions' === $result->get_error_code() ) ) {
				return $result; // The meta-tools audit a refused permission as "denied".
			}
			if ( is_wp_error( $result ) ) {
				self::audit( $name, null, null, 'failed', $result->get_error_code() );
				return $result;
			}
			return self::audit_stored( self::audit( $name, null, $result, 'success' ) ) ? $result : self::error( 'wpcmcp_audit_failed', 'The audit entry could not be written, so the data is not returned.', 500 );
		}

		$state   = isset( $profile['state'] ) && is_callable( $profile['state'] ) ? $profile['state'] : null;
		$restore = isset( $profile['restore'] ) && is_callable( $profile['restore'] ) ? $profile['restore'] : null;

		// Before the state is read or a checkpoint is made. Otherwise a refused user could trigger the restore callback.
		$prepared = self::prepare( $ability, $ability_arguments );
		if ( is_wp_error( $prepared ) ) {
			return self::mark_reversible( $prepared, $profile ); // The meta-tools audit a refused permission as "denied".
		}

		if ( isset( $profile['pre_execute'] ) && is_callable( $profile['pre_execute'] ) ) {
			try {
				$validation = call_user_func( $profile['pre_execute'], $arguments, $prepared );
			} catch ( Throwable $e ) {
				$validation = self::error( 'wpcmcp_profile_validation_failed', 'The external ability could not validate this action.', 500 );
			}
			if ( is_wp_error( $validation ) ) {
				self::audit( $name, null, null, 'failed', $validation->get_error_code() );
				return self::mark_reversible( $validation, $profile );
			}
			if ( true !== $validation ) {
				self::audit( $name, null, null, 'failed', 'wpcmcp_profile_validation_failed' );
				return self::mark_reversible( self::error( 'wpcmcp_profile_validation_failed', 'The external ability could not validate this action.', 500 ), $profile );
			}
		}

		$dry_run_field = isset( $profile['dry_run_field'] ) && is_string( $profile['dry_run_field'] ) ? $profile['dry_run_field'] : '';
		if ( '' !== $dry_run_field && true === ( $arguments[ $dry_run_field ] ?? false ) && isset( $profile['preview'] ) && is_callable( $profile['preview'] ) ) {
			try {
				$preview = call_user_func( $profile['preview'], $arguments, $prepared );
			} catch ( Throwable $e ) {
				$preview = self::error( 'wpcmcp_profile_preview_failed', 'The external ability preview could not be created.', 500 );
			}
			if ( is_wp_error( $preview ) ) {
				self::audit( $name, null, null, 'failed', $preview->get_error_code() );
				return self::mark_reversible( $preview, $profile );
			}
			self::audit( $name, null, $preview, 'dry_run' );
			return array(
				'result'     => $preview,
				'reversible' => array_key_exists( 'reversible', $profile ) ? (bool) $profile['reversible'] : false,
				'dry_run'    => true,
			);
		}

		self::audit( $name, null, null, 'started' );

		if ( $state && $restore ) {
			if ( ! class_exists( 'WPCMCP_Guard' ) ) {
				self::audit( $name, null, null, 'failed', 'wpcmcp_guard_unavailable' );
				return self::mark_reversible( self::error( 'wpcmcp_guard_unavailable', 'The guarded write service is unavailable.', 500 ), $profile );
			}
			$result = self::execute_guarded( $ability, $name, $ability_arguments, $prepared, $state, $restore, $profile );
			if ( is_wp_error( $result ) && 'wpcmcp_write_failed' !== $result->get_error_code() ) {
				self::audit( $name, null, null, 'failed', $result->get_error_code() );
			}
			if ( is_array( $result ) && array_key_exists( 'reversible', $profile ) ) {
				$result['reversible'] = (bool) $profile['reversible'];
			}
			return self::mark_reversible( $result, $profile );
		}

		$result = self::execute_ability( $ability, $ability_arguments );
		if ( is_wp_error( $result ) ) {
			self::audit( $name, null, null, 'failed', $result->get_error_code() );
			return self::mark_reversible( self::mark_unknown( $result, $profile ), $profile );
		}

		self::audit( $name, null, $result, 'success' );
		return array(
			'result'     => $result,
			'reversible' => array_key_exists( 'reversible', $profile ) ? (bool) $profile['reversible'] : false,
		);
	}

	/** Say so when the profile cannot tell from the error whether the action took effect. */
	private static function mark_unknown( $result, $profile ) {
		if ( ! isset( $profile['unknown_outcome'] ) ) {
			return $result;
		}
		try {
			$unknown = false !== call_user_func( $profile['unknown_outcome'], $result );
		} catch ( Throwable $e ) {
			$unknown = true;
		}
		if ( ! $unknown ) {
			return $result;
		}
		$data = $result->get_error_data();
		$data = is_array( $data ) ? $data : array( 'status' => 500 );
		$data['outcome'] = 'unknown';
		$data['retry']   = false;
		return new WP_Error( $result->get_error_code(), $result->get_error_message() . ' ' . __( 'The outcome is unknown: the action may have taken effect. Do not retry; check the current state first.', 'wp-control-mcp' ), $data );
	}

	private static function mark_reversible( $result, $profile ) {
		if ( ! is_wp_error( $result ) || ! is_array( $profile ) || ! array_key_exists( 'reversible', $profile ) ) {
			return $result;
		}
		$data = $result->get_error_data();
		if ( ! is_array( $data ) ) {
			$data = null === $data ? array() : array( 'details' => $data );
		}
		$data['reversible'] = (bool) $profile['reversible'];
		return new WP_Error( $result->get_error_code(), $result->get_error_message(), $data );
	}

	/**
	 * Return a profile-extended schema without changing the ability schema.
	 * A profile may add fields and type-safe defaults; it cannot remove or change upstream inputs.
	 */
	public static function extend_input_schema( $ability, $profile ) {
		$schema = is_object( $ability ) && is_callable( array( $ability, 'get_input_schema' ) ) ? $ability->get_input_schema() : array();
		if ( ! is_array( $schema ) ) {
			return self::error( 'wpcmcp_profile_schema_invalid', 'The external ability input schema is invalid.', 500 );
		}
		$base_properties = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();
		$defaults = isset( $profile['defaults'] ) && is_array( $profile['defaults'] ) ? $profile['defaults'] : array();
		foreach ( $defaults as $field => $value ) {
			if ( ! is_string( $field ) || ! isset( $base_properties[ $field ] ) || ! is_array( $base_properties[ $field ] ) ) {
				return self::error( 'wpcmcp_profile_schema_invalid', 'A profile default is not an upstream input field.', 500 );
			}
			$types = isset( $base_properties[ $field ]['type'] ) ? (array) $base_properties[ $field ]['type'] : array();
			if ( $types && ! self::profile_value_matches_type( $value, $types ) ) {
				return self::error( 'wpcmcp_profile_schema_invalid', 'A profile default does not match the upstream input type.', 500 );
			}
		}
		if ( ! isset( $profile['input_schema'] ) ) {
			return $schema;
		}
		if ( ! is_callable( $profile['input_schema'] ) ) {
			return self::error( 'wpcmcp_profile_schema_invalid', 'The external ability input schema is invalid.', 500 );
		}

		try {
			$extended = call_user_func( $profile['input_schema'], $schema );
		} catch ( Throwable $e ) {
			$extended = null;
		}
		if ( ! is_array( $extended ) || ! isset( $extended['properties'] ) || ! is_array( $extended['properties'] ) || ( isset( $schema['type'] ) && ( ! isset( $extended['type'] ) || $schema['type'] !== $extended['type'] ) ) ) {
			return self::error( 'wpcmcp_profile_schema_invalid', 'The external ability input schema is invalid.', 500 );
		}

		foreach ( $base_properties as $field => $definition ) {
			$extended_definition = array_key_exists( $field, $extended['properties'] ) ? $extended['properties'][ $field ] : null;
			if ( $definition === $extended_definition ) {
				continue;
			}
			$without_default = is_array( $extended_definition ) ? $extended_definition : array();
			$default = array_key_exists( 'default', $without_default ) ? $without_default['default'] : null;
			unset( $without_default['default'] );
			$types = is_array( $definition ) && isset( $definition['type'] ) ? (array) $definition['type'] : array();
			if ( ! is_array( $definition ) || ! is_array( $extended_definition ) || array_key_exists( 'default', $definition ) || $definition !== $without_default || ! $types || ! self::profile_value_matches_type( $default, $types ) ) {
				return self::error( 'wpcmcp_profile_schema_invalid', 'The profile cannot remove or change an upstream input field.', 500 );
			}
		}
		$base_required = isset( $schema['required'] ) && is_array( $schema['required'] ) ? $schema['required'] : array();
		$extended_required = isset( $extended['required'] ) && is_array( $extended['required'] ) ? $extended['required'] : array();
		if ( array_diff( $base_required, $extended_required ) ) {
			return self::error( 'wpcmcp_profile_schema_invalid', 'The profile cannot remove an upstream required field.', 500 );
		}
		if ( isset( $schema['additionalProperties'] ) && false === $schema['additionalProperties'] && ( ! isset( $extended['additionalProperties'] ) || false !== $extended['additionalProperties'] ) ) {
			return self::error( 'wpcmcp_profile_schema_invalid', 'The profile cannot allow unknown upstream input fields.', 500 );
		}
		return $extended;
	}

	public static function add_settings_page() {
		if ( function_exists( 'add_options_page' ) ) {
			add_options_page(
				__( 'External Ability Profiles', 'wp-control-mcp' ),
				__( 'External Ability Profiles', 'wp-control-mcp' ),
				'manage_options',
				self::PAGE_SLUG,
				array( __CLASS__, 'render_settings_page' )
			);
		}
	}

	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$enabled = self::enabled_providers();
		echo '<div class="wrap"><h1>' . esc_html__( 'External Ability Profiles', 'wp-control-mcp' ) . '</h1>';
		echo '<p>' . esc_html__( 'Enable a provider to make only the abilities listed in its local profile available through the meta-tools.', 'wp-control-mcp' ) . '</p>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="wpcmcp_save_external_profiles">';
		wp_nonce_field( self::NONCE_ACTION );

		$providers = self::available_providers();
		if ( ! $providers ) {
			echo '<p>' . esc_html__( 'No external provider profiles are installed.', 'wp-control-mcp' ) . '</p>';
		}
		foreach ( $providers as $provider ) {
			$checked = in_array( $provider, $enabled, true ) ? ' checked="checked"' : '';
			echo '<p><label><input type="checkbox" name="providers[]" value="' . esc_attr( $provider ) . '"' . $checked . '> ' . esc_html( ucfirst( $provider ) ) . '</label></p>';
		}

		submit_button( __( 'Save provider access', 'wp-control-mcp' ) );
		echo '</form></div>';
	}

	public static function save_profiles() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to change external provider access.', 'wp-control-mcp' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( self::NONCE_ACTION );

		$submitted = isset( $_POST['providers'] ) && is_array( $_POST['providers'] ) ? wp_unslash( $_POST['providers'] ) : array();
		$allowed   = self::available_providers();
		$enabled   = array();
		foreach ( $submitted as $provider ) {
			if ( is_string( $provider ) ) {
				$provider = sanitize_key( $provider );
				if ( in_array( $provider, $allowed, true ) && ! in_array( $provider, $enabled, true ) ) {
					$enabled[] = $provider;
				}
			}
		}
		update_option( self::OPTION, $enabled );
		wp_safe_redirect( add_query_arg( 'settings-updated', 'true', admin_url( 'options-general.php?page=' . self::PAGE_SLUG ) ) );
		exit;
	}

	/**
	 * Run the checks of WP_Ability::execute() that come before the callback, and return the input the callback gets.
	 * execute() repeats them; this only makes them happen before our own work.
	 */
	private static function prepare( $ability, $arguments ) {
		try {
			if ( is_callable( array( $ability, 'prepare_input' ) ) ) { // WordPress 7.2.
				$input = $ability->prepare_input( $arguments );
			} else {
				$input = is_callable( array( $ability, 'normalize_input' ) ) ? $ability->normalize_input( $arguments ) : $arguments;
				$valid = ! is_wp_error( $input ) && is_callable( array( $ability, 'validate_input' ) ) ? $ability->validate_input( $input ) : true;
				$input = is_wp_error( $valid ) ? $valid : $input;
			}
			if ( is_wp_error( $input ) ) {
				return $input;
			}
			$allowed = true === $ability->check_permissions( $input );
		} catch ( Throwable $e ) {
			$allowed = false;
		}
		return $allowed ? $input : self::error( 'ability_invalid_permissions', 'You are not allowed to run this external ability.', 403 );
	}

	private static function execute_guarded( $ability, $name, $arguments, $prepared, $state, $restore, $profile ) {
		// Without a resource the checkpoint is kept under the ability name and cannot be restored later.
		$resource = array( 'type' => 'external', 'id' => $name, 'restorer' => null );
		if ( isset( $profile['resource'] ) ) {
			$resource = self::resolve_resource( $profile['resource'], $prepared );
			if ( is_wp_error( $resource ) ) {
				return $resource;
			}
		}
		$restorer = $resource['restorer'];
		$check    = isset( $profile['verify'] ) ? $profile['verify'] : null;

		$initial = self::read_state( $state, $prepared );
		if ( is_wp_error( $initial ) ) {
			return $initial;
		}
		if ( ! is_array( $initial ) ) {
			return self::error( 'wpcmcp_read_failed', 'The current external ability state could not be read.', 500 );
		}

		$execution_result = null;
		$apply_succeeded  = false;
		$operation_errors = null;
		$spec             = array(
				'ability'       => $name,
				'operation'     => 'execute',
				'resource_type' => $resource['type'],
				'resource_id'   => $resource['id'],
				'input'         => array(
					'confirm'             => true,
					'expected_state_hash' => WPCMCP_Guard::state_hash( $initial ),
				),
				'read'          => static function () use ( $state, $prepared ) {
					return self::read_state( $state, $prepared );
				},
				'apply'         => static function () use ( $ability, $arguments, &$execution_result, &$apply_succeeded ) {
					$execution_result = $ability->execute( $arguments );
					$apply_succeeded  = ! is_wp_error( $execution_result );
					return $apply_succeeded ? true : $execution_result;
				},
				'verify'        => static function ( $after, $before ) use ( $check, $prepared, &$execution_result, &$apply_succeeded, &$operation_errors ) {
					if ( ! $apply_succeeded || ! $check ) {
						return $apply_succeeded;
					}
					$checked = call_user_func( $check, $execution_result, $before, $after, $prepared ); // The guard catches what it throws.
					if ( is_wp_error( $checked ) ) {
						$data             = $checked->get_error_data();
						$operation_errors = is_array( $data ) && ! empty( $data['operation_errors'] ) ? $data['operation_errors'] : null;
					}
					return $checked;
				},
				'restore'       => static function ( $before ) use ( $restore, $prepared ) {
					try {
						return call_user_func( $restore, $before, $prepared );
					} catch ( Throwable $e ) {
						return new WP_Error( 'wpcmcp_restore_failed', 'The external ability state could not be restored.' );
					}
				},
		);
		// A correct restore may differ in fields such as modified_gmt, and only the restorer knows which.
		if ( $restorer && isset( $restorer['same'] ) && is_callable( $restorer['same'] ) ) {
			$spec['same'] = $restorer['same'];
		}
		$guard_result = WPCMCP_Guard::run_write( $spec );

		if ( is_wp_error( $guard_result ) ) {
			if ( null !== $operation_errors ) {
				return new WP_Error( $guard_result->get_error_code(), $guard_result->get_error_message(), $guard_result->get_error_data() + array( 'operation_errors' => $operation_errors ) );
			}
			return $guard_result;
		}
		if ( ! is_array( $guard_result ) ) {
			return self::error( 'wpcmcp_write_failed', 'The guarded external ability write failed.', 500 );
		}
		if ( $restorer ) {
			foreach ( array( 'before', 'after' ) as $key ) {
				$guard_result[ $key ] = self::public_state( $restorer, $guard_result[ $key ] );
			}
		}
		$guard_result['result']      = $execution_result;
		$guard_result['reversible']  = true;
		return $guard_result;
	}

	/**
	 * The resource of a profile entry, with its restorer. Anything unclear refuses the write: without a restorer the
	 * checkpoint could not be restored, and without its public view the state would go to the client as it is.
	 *
	 * @return array|WP_Error
	 */
	private static function resolve_resource( $callback, $input ) {
		try {
			$resource  = call_user_func( $callback, $input );
			$restorers = apply_filters( 'wpcmcp_checkpoint_restorers', array() );
		} catch ( Throwable $e ) {
			$resource  = null;
			$restorers = array();
		}
		if ( is_wp_error( $resource ) ) {
			return $resource;
		}
		$type     = is_array( $resource ) && isset( $resource['type'] ) && is_string( $resource['type'] ) ? $resource['type'] : '';
		$id       = is_array( $resource ) && isset( $resource['id'] ) && ( is_string( $resource['id'] ) || is_int( $resource['id'] ) ) ? (string) $resource['id'] : '';
		$restorer = '' !== $type && sanitize_key( $type ) === $type && is_array( $restorers ) && isset( $restorers[ $type ] ) ? $restorers[ $type ] : array();
		foreach ( array( 'read', 'restore', 'public' ) as $callable ) {
			if ( '' === $id || ! isset( $restorer[ $callable ] ) || ! is_callable( $restorer[ $callable ] ) ) {
				return self::error( 'wpcmcp_profile_resource_invalid', 'The resource of this external ability is invalid, so nothing was changed.', 500 );
			}
		}
		return array( 'type' => $type, 'id' => $id, 'restorer' => $restorer );
	}

	/* The write is already done here, so a broken view must not turn into an error, and never into the full state. */
	private static function public_state( $restorer, $state ) {
		try {
			return call_user_func( $restorer['public'], $state );
		} catch ( Throwable $e ) {
			return array( 'state_hash' => WPCMCP_Guard::state_hash( $state ) );
		}
	}

	private static function read_state( $state, $arguments ) {
		try {
			$result = call_user_func( $state, $arguments );
		} catch ( Throwable $e ) {
			return self::error( 'wpcmcp_read_failed', 'The current external ability state could not be read.', 500 );
		}
		return $result;
	}

	private static function execute_ability( $ability, $arguments ) {
		try {
			$result = $ability->execute( $arguments );
		} catch ( Throwable $e ) {
			return self::error( 'wpcmcp_tool_exception', 'The external ability raised an exception.', 500 );
		}
		// WordPress 7.0 and later catch the exception themselves and put its text in the error message.
		return is_wp_error( $result ) && 'ability_callback_exception' === $result->get_error_code() ? self::error( 'wpcmcp_tool_exception', 'The external ability raised an exception.', 500 ) : $result;
	}

	private static function audit( $name, $before, $after, $status, $error = '' ) {
		if ( class_exists( 'WPCMCP_Audit' ) ) {
			try {
				return WPCMCP_Audit::log( $name, 'execute', 'external', $name, $before, $after, $status, $error );
			} catch ( Throwable $e ) {
				// A failed audit write must not expose internal errors to the MCP caller.
			}
		}
		return '';
	}

	/** WPCMCP_Audit::log() returns an ID even when the insert failed, so look for the entry itself. */
	private static function audit_stored( $request_id ) {
		if ( ! is_string( $request_id ) || '' === $request_id ) {
			return false;
		}
		$posts = get_posts( array(
			'post_type'              => WPCMCP_Audit::POST_TYPE,
			'post_status'            => 'private',
			'posts_per_page'         => 20, // Other requests may have logged in the meantime.
			'orderby'                => 'ID',
			'order'                  => 'DESC',
			'cache_results'          => false,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		) );
		foreach ( is_array( $posts ) ? $posts : array() as $post ) {
			if ( false !== strpos( (string) $post->post_content, $request_id ) ) {
				return true;
			}
		}
		return false;
	}

	private static function enabled_providers() {
		$enabled = get_option( self::OPTION, array() );
		if ( ! is_array( $enabled ) || ! $enabled ) {
			return array();
		}
		$available = self::available_providers();
		$result    = array();
		foreach ( $enabled as $provider ) {
			if ( is_string( $provider ) && in_array( $provider, $available, true ) && ! in_array( $provider, $result, true ) ) {
				$result[] = $provider;
			}
		}
		return $result;
	}

	private static function available_providers() {
		if ( null !== self::$providers ) {
			return self::$providers;
		}
		$dir = __DIR__ . '/profiles';
		if ( ! is_dir( $dir ) ) {
			return array();
		}
		$providers = array();
		foreach ( scandir( $dir ) as $file ) {
			if ( ! preg_match( '/\A([a-z0-9]+(?:-[a-z0-9]+)*)\.php\z/', $file, $matches ) ) {
				continue;
			}
			$providers[] = $matches[1];
		}
		sort( $providers );
		self::$providers = $providers;
		return $providers;
	}

	private static function load_profiles( $provider ) {
		if ( isset( self::$profile_cache[ $provider ] ) ) {
			return self::$profile_cache[ $provider ];
		}
		if ( ! in_array( $provider, self::available_providers(), true ) ) {
			return array();
		}

		$file = __DIR__ . '/profiles/' . $provider . '.php';
		try {
			$profiles = include $file;
		} catch ( Throwable $e ) {
			$profiles = array();
		}
		self::$profile_cache[ $provider ] = is_array( $profiles ) ? $profiles : array();
		return self::$profile_cache[ $provider ];
	}

	private static function profile_fields( $base_schema, $extended_schema ) {
		$base = isset( $base_schema['properties'] ) && is_array( $base_schema['properties'] ) ? $base_schema['properties'] : array();
		$extended = isset( $extended_schema['properties'] ) && is_array( $extended_schema['properties'] ) ? $extended_schema['properties'] : array();
		return array_diff_key( $extended, $base );
	}

	private static function validate_profile_input( $arguments, $base_schema, $extended_schema ) {
		$fields = self::profile_fields( $base_schema, $extended_schema );
		$base_required = isset( $base_schema['required'] ) && is_array( $base_schema['required'] ) ? $base_schema['required'] : array();
		$required = isset( $extended_schema['required'] ) && is_array( $extended_schema['required'] ) ? array_diff( $extended_schema['required'], $base_required ) : array();
		foreach ( $required as $field ) {
			if ( ! array_key_exists( $field, $arguments ) ) {
				return self::error( 'wpcmcp_profile_input_invalid', 'A required confirmation field is missing.', 400 );
			}
		}
		foreach ( $fields as $field => $definition ) {
			if ( ! array_key_exists( $field, $arguments ) ) {
				continue;
			}
			$value = $arguments[ $field ];
			$types = isset( $definition['type'] ) ? (array) $definition['type'] : array();
			if ( $types && ! self::profile_value_matches_type( $value, $types ) ) {
				return self::error( 'wpcmcp_profile_input_invalid', 'A confirmation field has the wrong type.', 400 );
			}
			if ( isset( $definition['enum'] ) && is_array( $definition['enum'] ) && ! in_array( $value, $definition['enum'], true ) ) {
				return self::error( 'wpcmcp_profile_input_invalid', 'A confirmation field has an unsupported value.', 400 );
			}
			if ( is_string( $value ) && ( ( isset( $definition['minLength'] ) && strlen( $value ) < (int) $definition['minLength'] ) || ( isset( $definition['maxLength'] ) && strlen( $value ) > (int) $definition['maxLength'] ) ) ) {
				return self::error( 'wpcmcp_profile_input_invalid', 'A confirmation field has the wrong length.', 400 );
			}
			if ( is_numeric( $value ) && ( ( isset( $definition['minimum'] ) && $value < $definition['minimum'] ) || ( isset( $definition['maximum'] ) && $value > $definition['maximum'] ) ) ) {
				return self::error( 'wpcmcp_profile_input_invalid', 'A confirmation field is out of range.', 400 );
			}
		}
		return true;
	}

	private static function profile_value_matches_type( $value, $types ) {
		foreach ( $types as $type ) {
			switch ( $type ) {
				case 'object':
					if ( is_object( $value ) || ( is_array( $value ) && ( array() === $value || array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) ) ) {
						return true;
					}
					break;
				case 'array':
					if ( is_array( $value ) && ( array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 ) ) ) {
						return true;
					}
					break;
				case 'string':
					if ( is_string( $value ) ) {
						return true;
					}
					break;
				case 'integer':
					if ( is_int( $value ) ) {
						return true;
					}
					break;
				case 'number':
					if ( is_int( $value ) || is_float( $value ) ) {
						return true;
					}
					break;
				case 'boolean':
					if ( is_bool( $value ) ) {
						return true;
					}
					break;
				case 'null':
					if ( null === $value ) {
						return true;
					}
					break;
			}
		}
		return false;
	}

	private static function valid_profile( $profile ) {
		if ( ! is_array( $profile ) || ! isset( $profile['mode'] ) || ! in_array( $profile['mode'], array( 'read', 'write', 'danger' ), true ) ) {
			return false;
		}
		foreach ( array( 'input_schema', 'pre_execute', 'preview', 'unknown_outcome', 'resource', 'targets', 'verify' ) as $hook ) {
			if ( isset( $profile[ $hook ] ) && ! is_callable( $profile[ $hook ] ) ) {
				return false;
			}
		}
		if ( isset( $profile['reversible'] ) && ! is_bool( $profile['reversible'] ) ) {
			return false;
		}
		if ( isset( $profile['defaults'] ) && ! is_array( $profile['defaults'] ) ) {
			return false;
		}
		if ( isset( $profile['audit'] ) && ! is_bool( $profile['audit'] ) ) {
			return false;
		}
		if ( isset( $profile['dry_run_field'] ) && ( ! is_string( $profile['dry_run_field'] ) || '' === $profile['dry_run_field'] || ! isset( $profile['preview'] ) || ! is_callable( $profile['preview'] ) ) ) {
			return false;
		}
		// Both or neither: half a pair, or a callback that does not exist, must not turn into a write without a rollback.
		$state   = isset( $profile['state'] ) ? $profile['state'] : null;
		$restore = isset( $profile['restore'] ) ? $profile['restore'] : null;
		if ( null === $state && null === $restore ) {
			return ! isset( $profile['resource'] ) && ! isset( $profile['verify'] ); // Both only work on a guarded write.
		}
		return is_callable( $state ) && is_callable( $restore );
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, __( $message, 'wp-control-mcp' ), array( 'status' => $status ) );
	}
}
