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
			return self::error( 'wpcmcp_confirmation_required', 'Set call-level confirm to true to apply this write.', 400 );
		}
		if ( 'read' === $mode ) {
			return $ability->execute( $arguments );
		}

		$state   = isset( $profile['state'] ) && is_callable( $profile['state'] ) ? $profile['state'] : null;
		$restore = isset( $profile['restore'] ) && is_callable( $profile['restore'] ) ? $profile['restore'] : null;

		// Before the state is read or a checkpoint is made. Otherwise a refused user could trigger the restore callback.
		$prepared = self::prepare( $ability, $arguments );
		if ( is_wp_error( $prepared ) ) {
			return $prepared; // The meta-tools audit a refused permission as "denied".
		}
		self::audit( $name, null, null, 'started' );

		if ( $state && $restore ) {
			if ( ! class_exists( 'WPCMCP_Guard' ) ) {
				self::audit( $name, null, null, 'failed', 'wpcmcp_guard_unavailable' );
				return self::error( 'wpcmcp_guard_unavailable', 'The guarded write service is unavailable.', 500 );
			}
			$result = self::execute_guarded( $ability, $name, $arguments, $prepared, $state, $restore );
			if ( is_wp_error( $result ) && 'wpcmcp_write_failed' !== $result->get_error_code() ) {
				self::audit( $name, null, null, 'failed', $result->get_error_code() );
			}
			return $result;
		}

		$result = self::execute_ability( $ability, $arguments );
		if ( is_wp_error( $result ) ) {
			self::audit( $name, null, null, 'failed', $result->get_error_code() );
			return $result;
		}

		self::audit( $name, null, $result, 'success' );
		return array( 'result' => $result, 'reversible' => false );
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

	private static function execute_guarded( $ability, $name, $arguments, $prepared, $state, $restore ) {
		$initial = self::read_state( $state, $prepared );
		if ( is_wp_error( $initial ) ) {
			return $initial;
		}
		if ( ! is_array( $initial ) ) {
			return self::error( 'wpcmcp_read_failed', 'The current external ability state could not be read.', 500 );
		}

		$execution_result = null;
		$apply_succeeded  = false;
		$guard_result     = WPCMCP_Guard::run_write(
			array(
				'ability'       => $name,
				'operation'     => 'execute',
				'resource_type' => 'external',
				'resource_id'   => $name,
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
				'verify'        => static function () use ( &$apply_succeeded ) {
					return $apply_succeeded;
				},
				'restore'       => static function ( $before ) use ( $restore, $prepared ) {
					try {
						return call_user_func( $restore, $before, $prepared );
					} catch ( Throwable $e ) {
						return new WP_Error( 'wpcmcp_restore_failed', 'The external ability state could not be restored.' );
					}
				},
			)
		);

		if ( is_wp_error( $guard_result ) ) {
			return $guard_result;
		}
		if ( ! is_array( $guard_result ) ) {
			return self::error( 'wpcmcp_write_failed', 'The guarded external ability write failed.', 500 );
		}
		$guard_result['result']      = $execution_result;
		$guard_result['reversible']  = true;
		return $guard_result;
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
			return $ability->execute( $arguments );
		} catch ( Throwable $e ) {
			return self::error( 'wpcmcp_tool_exception', 'The external ability raised an exception.', 500 );
		}
	}

	private static function audit( $name, $before, $after, $status, $error = '' ) {
		if ( class_exists( 'WPCMCP_Audit' ) ) {
			try {
				WPCMCP_Audit::log( $name, 'execute', 'external', $name, $before, $after, $status, $error );
			} catch ( Throwable $e ) {
				// A failed audit write must not expose internal errors to the MCP caller.
			}
		}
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

	private static function valid_profile( $profile ) {
		if ( ! is_array( $profile ) || ! isset( $profile['mode'] ) || ! in_array( $profile['mode'], array( 'read', 'write', 'danger' ), true ) ) {
			return false;
		}
		// Both or neither: half a pair, or a callback that does not exist, must not turn into a write without a rollback.
		$state   = isset( $profile['state'] ) ? $profile['state'] : null;
		$restore = isset( $profile['restore'] ) ? $profile['restore'] : null;
		return ( null === $state && null === $restore ) || ( is_callable( $state ) && is_callable( $restore ) );
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, __( $message, 'wp-control-mcp' ), array( 'status' => $status ) );
	}
}
