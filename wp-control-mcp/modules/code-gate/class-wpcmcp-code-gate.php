<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Code_Gate {
	const CAPABILITY    = 'wpcmcp_execute_code';
	const OPT_WINDOW    = 'wpcmcp_code_gate_window';
	const OPT_ACTIVE    = 'wpcmcp_code_gate_active_run';
	const NONCE_ACTION  = 'wpcmcp-code-gate-window';
	const PAGE_SLUG     = 'wpcmcp-code-gate';
	const MAX_OUTPUT    = 65536;
	const BACKUP_AGE    = 900;

	private static $lock_labels = array(
		'wp_config_constant'       => 'wp-config constant WPCMCP_ALLOW_CODE_EXECUTION',
		'administrator_capability' => 'administrator capability wpcmcp_execute_code and manage_options',
		'admin_window'             => 'password-confirmed admin window',
		'per_call_confirmation'    => 'confirm=true and the matching dry-run code SHA-256',
	);

	public static function boot() {
		add_action( 'admin_menu', array( __CLASS__, 'register_admin_page' ) );
		add_filter( 'user_has_cap', array( __CLASS__, 'filter_execute_capability' ), 10, 4 );
		add_filter( 'wp_register_ability_args', array( __CLASS__, 'filter_execution_ability_visibility' ), 10, 2 );
	}

	public static function abilities() {
		return array(
			array(
				'name'          => 'code-status',
				'label'         => 'Code Execution Gate Status',
				'description'   => 'Shows whether the wp-config constant, administrator capability, and password-confirmed window are open. It never returns secrets, user details, code, or filesystem paths.',
				'mode'          => 'read',
				'capability'    => 'manage_options',
				'callback'      => array( __CLASS__, 'status' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(),
					'required'             => array(),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'locks'                    => array(
							'type'                 => 'object',
							'properties'           => array(
								'wp_config_constant'       => array( 'type' => 'boolean' ),
								'administrator_capability' => array( 'type' => 'boolean' ),
								'admin_window'             => array( 'type' => 'boolean' ),
							),
							'required'             => array( 'wp_config_constant', 'administrator_capability', 'admin_window' ),
							'additionalProperties' => false,
						),
						'per_call_confirmation'     => array( 'type' => 'string', 'enum' => array( 'required' ) ),
						'active_outcome'            => array( 'type' => 'string', 'enum' => array( 'none', 'unknown outcome' ) ),
					),
					'required'             => array( 'locks', 'per_call_confirmation', 'active_outcome' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'code', 'execution', 'gate', 'lock', 'status', 'security' ),
				'idempotent'    => true,
			),
		);
	}

	/** Return only safe lock state. The service role has no manage_options capability. */
	public static function status( $input = array() ) {
		$user = self::current_user();
		if ( self::is_service_user( $user ) || ! current_user_can( 'manage_options' ) ) {
			return new WP_Error( 'wpcmcp_code_status_forbidden', 'Code gate status is available only to a site administrator.', array( 'status' => 403 ) );
		}

		$locks  = self::lock_status( $user );
		$active = get_option( self::OPT_ACTIVE, null );
		return array(
			'locks'                 => array(
				'wp_config_constant'       => $locks['wp_config_constant'],
				'administrator_capability' => $locks['administrator_capability'],
				'admin_window'             => $locks['admin_window'],
			),
			'per_call_confirmation' => 'required',
			'active_outcome'        => null === $active ? 'none' : 'unknown outcome',
		);
	}

	/**
	 * Checks the site-wide locks used by later execution abilities.
	 *
	 * Future ability definitions should use self::CAPABILITY. The user_has_cap filter below makes those ability permissions
	 * fail while the global locks are closed, which also removes them from meta tools search and denies REST access.
	 */
	public static function execution_enabled() {
		$user = self::current_user();
		$locks = self::lock_status( $user );
		return $locks['wp_config_constant'] && $locks['administrator_capability'] && $locks['admin_window'];
	}

	/** Filter the capability that later PHP, SQL, and WP-CLI abilities use. */
	public static function filter_execute_capability( $allcaps, $caps, $args, $user ) {
		$allcaps = is_array( $allcaps ) ? $allcaps : array();
		if ( ! in_array( self::CAPABILITY, (array) $caps, true ) ) {
			return $allcaps;
		}

		$user      = is_object( $user ) ? $user : self::current_user();
		$user_caps = is_object( $user ) && isset( $user->allcaps ) && is_array( $user->allcaps ) ? $user->allcaps : array();
		$locks     = self::lock_status( $user, array_merge( $user_caps, $allcaps ) );
		if ( ! $locks['wp_config_constant'] || ! $locks['administrator_capability'] || ! $locks['admin_window'] ) {
			$allcaps[ self::CAPABILITY ] = false;
		}
		return $allcaps;
	}

	/** Hide the later PHP, SQL, and WP-CLI abilities from REST and MCP discovery when the site-wide gate is closed. */
	public static function filter_execution_ability_visibility( $args, $ability_name ) {
		if ( ! is_array( $args ) || ! self::is_execution_ability_name( $ability_name ) || self::execution_enabled() ) {
			return $args;
		}
		if ( ! isset( $args['meta'] ) || ! is_array( $args['meta'] ) ) {
			$args['meta'] = array();
		}
		$args['meta']['public']       = false;
		$args['meta']['show_in_rest'] = false;
		if ( ! isset( $args['meta']['mcp'] ) || ! is_array( $args['meta']['mcp'] ) ) {
			$args['meta']['mcp'] = array();
		}
		$args['meta']['mcp']['public'] = false;
		return $args;
	}

	/**
	 * Create a password-confirmed admin window. The callable runner is supplied by a later tool module; X01 exposes none.
	 *
	 * @param string $kind PHP, SQL, or WP-CLI.
	 * @param string $code Complete source supplied by the caller.
	 * @param array  $input Confirmation and optional dry_run fields.
	 * @param mixed  $runner Trusted callback or callback descriptor from plugin code, never an input field.
	 * @return array|WP_Error
	 */
	public static function run( $kind, $code, $input, $runner ) {
		if ( ! is_string( $kind ) || ! in_array( $kind, array( 'php', 'sql', 'wp-cli' ), true ) || ! is_string( $code ) ) {
			return new WP_Error( 'wpcmcp_code_input_invalid', 'The code request is invalid.', array( 'status' => 400 ) );
		}
		if ( is_object( $input ) ) {
			$input = (array) $input;
		}
		if ( ! is_array( $input ) ) {
			return new WP_Error( 'wpcmcp_code_input_invalid', 'The code request is invalid.', array( 'status' => 400 ) );
		}

		$code_sha256 = hash( 'sha256', $code );
		if ( isset( $input['dry_run'] ) && true === $input['dry_run'] ) {
			return array(
				'dry_run'               => true,
				'expected_code_sha256' => $code_sha256,
			);
		}

		$runner_spec = self::runner_spec( $runner );
		if ( is_wp_error( $runner_spec ) ) {
			return $runner_spec;
		}

		$locks = self::lock_status( self::current_user() );
		foreach ( array( 'wp_config_constant', 'administrator_capability', 'admin_window' ) as $lock ) {
			if ( ! $locks[ $lock ] ) {
				return self::deny( $kind, $code, $code_sha256, $lock );
			}
		}

		$expected = isset( $input['expected_code_sha256'] ) && is_string( $input['expected_code_sha256'] ) ? $input['expected_code_sha256'] : '';
		if ( true !== ( isset( $input['confirm'] ) ? $input['confirm'] : null ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $expected ) || ! hash_equals( $code_sha256, $expected ) ) {
			return self::deny( $kind, $code, $code_sha256, 'per_call_confirmation' );
		}

		if ( ! $runner_spec['read_only'] && ! self::has_recent_backup() ) {
			return self::deny( $kind, $code, $code_sha256, 'recent_backup' );
		}

		if ( null !== get_option( self::OPT_ACTIVE, null ) ) {
			return new WP_Error( 'wpcmcp_code_unknown_outcome', 'A previous code call has an unknown outcome. Review its audit entry before continuing.', array( 'status' => 409 ) );
		}

		$run_id = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : bin2hex( random_bytes( 16 ) );
		$active = array(
			'run_id'    => $run_id,
			'started_at' => time(),
			'user_id'   => get_current_user_id(),
		);
		if ( ! function_exists( 'add_option' ) || ! add_option( self::OPT_ACTIVE, $active, '', 'no' ) ) {
			return new WP_Error( 'wpcmcp_code_unknown_outcome', 'A previous code call has an unknown outcome. Review its audit entry before continuing.', array( 'status' => 409 ) );
		}

		$start = self::event_entry( 'started', $run_id, $kind, $code, $code_sha256, 'running', '', $runner_spec['read_only'] );
		if ( ! self::record_event( $start ) ) {
			delete_option( self::OPT_ACTIVE );
			return new WP_Error( 'wpcmcp_code_audit_failed', 'The started audit entry could not be saved; the runner was not called.', array( 'status' => 500 ) );
		}

		try {
			$raw_result = call_user_func( $runner_spec['callback'], $kind, $code, $input );
		} catch ( Throwable $e ) {
			return new WP_Error( 'wpcmcp_code_unknown_outcome', 'The code runner ended without a verified outcome. Check code-status and the started audit entry.', array( 'status' => 500 ) );
		}

		$finished = self::normalize_runner_result( $raw_result );
		$finish = self::event_entry( 'finished', $run_id, $kind, $code, $code_sha256, $finished['exit_state'], $finished['output'], $runner_spec['read_only'] );
		if ( isset( $finished['error_code'] ) ) {
			$finish['runner_error_code'] = $finished['error_code'];
		}
		if ( ! self::record_event( $finish ) ) {
			return new WP_Error( 'wpcmcp_code_unknown_outcome', 'The runner completed, but its finish record could not be verified. Check code-status and the started audit entry.', array( 'status' => 500 ) );
		}

		delete_option( self::OPT_ACTIVE );
		return array(
			'run_id'       => $run_id,
			'kind'         => $kind,
			'code_sha256'  => $code_sha256,
			'exit_state'   => $finished['exit_state'],
			'output'       => $finished['output'],
			'read_only'    => $runner_spec['read_only'],
		);
	}

	/** Open the admin window only after a nonce and the current account password both validate. */
	public static function open_window( $password, $nonce, $minutes ) {
		$user = self::current_user();
		if ( ! self::can_manage_gate( $user ) ) {
			return new WP_Error( 'wpcmcp_code_admin_forbidden', 'Only the named site administrator can open the code window.', array( 'status' => 403 ) );
		}
		if ( ! self::valid_nonce( $nonce ) ) {
			return new WP_Error( 'wpcmcp_code_nonce_invalid', 'The code window request could not be verified.', array( 'status' => 403 ) );
		}
		if ( ! is_string( $password ) || '' === $password || ! isset( $user->user_pass ) || ! function_exists( 'wp_check_password' ) || ! wp_check_password( $password, (string) $user->user_pass, (int) $user->ID ) ) {
			return new WP_Error( 'wpcmcp_code_password_invalid', 'The account password could not be verified.', array( 'status' => 403 ) );
		}
		$minutes = is_numeric( $minutes ) ? (int) $minutes : 0;
		if ( $minutes < 15 || $minutes > 60 ) {
			return new WP_Error( 'wpcmcp_code_window_invalid', 'The code window must be between 15 and 60 minutes.', array( 'status' => 400 ) );
		}

		$opened_at  = time();
		$expires_at = $opened_at + ( $minutes * 60 );
		$window     = array(
			'user_id'    => (int) $user->ID,
			'opened_at'  => $opened_at,
			'expires_at' => $expires_at,
			'nonce'      => bin2hex( random_bytes( 16 ) ),
		);
		$window['signature'] = self::window_signature( $window );
		update_option( self::OPT_WINDOW, $window, false );
		$stored_window = get_option( self::OPT_WINDOW, null );
		if ( ! is_array( $stored_window ) || ! isset( $stored_window['signature'] ) || ! hash_equals( $window['signature'], (string) $stored_window['signature'] ) || ! self::window_open_for( (int) $user->ID ) ) {
			delete_option( self::OPT_WINDOW );
			return new WP_Error( 'wpcmcp_code_window_store_failed', 'The password-confirmed code window could not be stored.', array( 'status' => 500 ) );
		}

		$to = get_option( 'admin_email', '' );
		if ( ! is_string( $to ) || '' === trim( $to ) || ! function_exists( 'wp_mail' ) ) {
			delete_option( self::OPT_WINDOW );
			return new WP_Error( 'wpcmcp_code_email_failed', 'The site administrator could not be notified, so the code window was not opened.', array( 'status' => 500 ) );
		}
		try {
			$sent = wp_mail( $to, 'Code execution window opened', 'A password-confirmed code execution window was opened for ' . $minutes . ' minutes. Close it from Tools > Code Execution Gate when finished.' );
		} catch ( Throwable $e ) {
			$sent = false;
		}
		if ( true !== $sent ) {
			delete_option( self::OPT_WINDOW );
			return new WP_Error( 'wpcmcp_code_email_failed', 'The site administrator could not be notified, so the code window was not opened.', array( 'status' => 500 ) );
		}

		return array( 'opened' => true, 'expires_in_minutes' => $minutes );
	}

	/** Close the window at once. */
	public static function close_window( $nonce ) {
		if ( ! self::can_manage_gate( self::current_user() ) ) {
			return new WP_Error( 'wpcmcp_code_admin_forbidden', 'Only the named site administrator can close the code window.', array( 'status' => 403 ) );
		}
		if ( ! self::valid_nonce( $nonce ) ) {
			return new WP_Error( 'wpcmcp_code_nonce_invalid', 'The code window request could not be verified.', array( 'status' => 403 ) );
		}
		delete_option( self::OPT_WINDOW );
		if ( null !== get_option( self::OPT_WINDOW, null ) ) {
			return new WP_Error( 'wpcmcp_code_window_close_failed', 'The code window could not be closed.', array( 'status' => 500 ) );
		}
		return true;
	}

	public static function register_admin_page() {
		if ( function_exists( 'add_submenu_page' ) ) {
			add_submenu_page( 'tools.php', 'Code Execution Gate', 'Code Execution Gate', 'manage_options', self::PAGE_SLUG, array( __CLASS__, 'render_admin_page' ) );
		}
	}

	public static function render_admin_page() {
		$user = self::current_user();
		if ( ! self::can_manage_gate( $user ) ) {
			return;
		}

		$message = '';
		if ( isset( $_POST['wpcmcp_code_gate_action'] ) && is_string( $_POST['wpcmcp_code_gate_action'] ) ) {
			$post = function_exists( 'wp_unslash' ) ? wp_unslash( $_POST ) : $_POST;
			$result = self::handle_admin_request( $post );
			$message = is_wp_error( $result ) ? $result->get_error_message() : ( ! empty( $post['wpcmcp_code_gate_action'] ) && 'close' === $post['wpcmcp_code_gate_action'] ? 'Code window closed.' : 'Code window opened.' );
		}

		$status = self::status();
		echo '<div class="wrap"><h1>Code Execution Gate</h1>';
		if ( '' !== $message ) {
			echo '<p>' . esc_html( $message ) . '</p>';
		}
		if ( is_array( $status ) ) {
			echo '<ul>';
			foreach ( $status['locks'] as $name => $is_open ) {
				echo '<li>' . esc_html( self::$lock_labels[ $name ] ) . ': ' . ( $is_open ? 'open' : 'closed' ) . '</li>';
			}
			echo '</ul>';
		}
		echo '<form method="post">';
		if ( function_exists( 'wp_nonce_field' ) ) {
			echo wp_nonce_field( self::NONCE_ACTION, '_wpnonce', false, false );
		}
		echo '<label for="wpcmcp-code-password">Account password</label> <input type="password" id="wpcmcp-code-password" name="password" autocomplete="current-password" required /> ';
		echo '<label for="wpcmcp-code-minutes">Minutes</label> <select id="wpcmcp-code-minutes" name="minutes"><option value="15">15</option><option value="30">30</option><option value="60">60</option></select> ';
		echo '<button class="button button-primary" name="wpcmcp_code_gate_action" value="open">Open window</button></form>';
		echo '<form method="post">';
		if ( function_exists( 'wp_nonce_field' ) ) {
			echo wp_nonce_field( self::NONCE_ACTION, '_wpnonce', false, false );
		}
		echo '<button class="button" name="wpcmcp_code_gate_action" value="close">Close window</button></form></div>';
	}

	public static function handle_admin_request( $post ) {
		$post = is_array( $post ) ? $post : array();
		$nonce = isset( $post['_wpnonce'] ) && is_string( $post['_wpnonce'] ) ? $post['_wpnonce'] : '';
		$action = isset( $post['wpcmcp_code_gate_action'] ) && is_string( $post['wpcmcp_code_gate_action'] ) ? $post['wpcmcp_code_gate_action'] : '';
		if ( 'open' === $action ) {
			$password = isset( $post['password'] ) && is_string( $post['password'] ) ? $post['password'] : '';
			$minutes = isset( $post['minutes'] ) ? $post['minutes'] : 0;
			return self::open_window( $password, $nonce, $minutes );
		}
		if ( 'close' === $action ) {
			return self::close_window( $nonce );
		}
		return new WP_Error( 'wpcmcp_code_action_invalid', 'The code window request is invalid.', array( 'status' => 400 ) );
	}

	public static function mask_output( $output ) {
		$output = (string) $output;
		$labels = 'DB_PASSWORD|AUTH_KEY|SECURE_AUTH_KEY|LOGGED_IN_KEY|NONCE_KEY|AUTH_SALT|SECURE_AUTH_SALT|LOGGED_IN_SALT|NONCE_SALT|APPLICATION_PASSWORD|APPLICATION PASSWORD|APP_PASSWORD|APP PASSWORD';
		$quoted = '~(\b(?:' . $labels . ')\b\s*(?:=>|=|:|,\s*)\s*)([\'\"])((?:\\\\.|(?!\\2).)*)(\\2)~i';
		$output = preg_replace_callback(
			$quoted,
			static function ( $m ) { return $m[1] . $m[2] . '[REDACTED]' . $m[4]; },
			$output
		);
		$unquoted = '~(\b(?:' . $labels . ')\b\s*(?:=>|=|:)\s*)(?![\'\"])([^;\r\n,)}]+)~i';
		$output = preg_replace( $unquoted, '$1[REDACTED]', $output );
		$output = preg_replace( '/\b[A-Za-z0-9]{4}(?:[ -][A-Za-z0-9]{4}){5}\b/', '[REDACTED]', $output );
		return is_string( $output ) ? $output : '';
	}

	private static function deny( $kind, $code, $code_sha256, $lock ) {
		$run_id = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : bin2hex( random_bytes( 16 ) );
		$label  = isset( self::$lock_labels[ $lock ] ) ? self::$lock_labels[ $lock ] : 'a verified backup no more than 15 minutes old for a write';
		$entry  = self::event_entry( 'denied', $run_id, $kind, $code, $code_sha256, 'not_run', '', false );
		$entry['blocked_lock'] = $lock;
		$recorded = self::record_event( $entry );
		if ( 'recent_backup' === $lock ) {
			return new WP_Error( 'wpcmcp_code_backup_required', 'A write requires a verified backup completed within the last 15 minutes.', array( 'status' => 409, 'lock' => $lock, 'audit_recorded' => $recorded ) );
		}
		return new WP_Error(
			$recorded ? 'wpcmcp_code_lock_closed' : 'wpcmcp_code_audit_failed',
			$recorded ? 'Code execution is blocked by lock: ' . $label . '.' : 'Code execution is blocked by lock: ' . $label . '; the refusal audit could not be saved.',
			array( 'status' => $recorded ? 403 : 500, 'lock' => $lock, 'audit_recorded' => $recorded )
		);
	}

	private static function runner_spec( $runner ) {
		if ( is_array( $runner ) && isset( $runner['callback'] ) && is_callable( $runner['callback'] ) ) {
			return array( 'callback' => $runner['callback'], 'read_only' => isset( $runner['read_only'] ) && true === $runner['read_only'] );
		}
		if ( is_callable( $runner ) ) {
			return array( 'callback' => $runner, 'read_only' => false );
		}
		return new WP_Error( 'wpcmcp_code_runner_invalid', 'The trusted code runner is unavailable.', array( 'status' => 500 ) );
	}

	private static function normalize_runner_result( $result ) {
		if ( is_wp_error( $result ) ) {
			return array( 'exit_state' => 'failed', 'output' => '', 'error_code' => sanitize_key( $result->get_error_code() ) );
		}
		if ( is_array( $result ) ) {
			$output = isset( $result['output'] ) && is_string( $result['output'] ) ? $result['output'] : '';
			$state  = isset( $result['exit_state'] ) && is_scalar( $result['exit_state'] ) ? sanitize_key( (string) $result['exit_state'] ) : 'success';
		} elseif ( is_scalar( $result ) || null === $result ) {
			$output = null === $result ? '' : (string) $result;
			$state  = 'success';
		} else {
			$output = wp_json_encode( $result );
			$state  = 'success';
		}
		if ( '' === $state ) {
			$state = 'success';
		}
		return array( 'exit_state' => substr( $state, 0, 64 ), 'output' => substr( self::mask_output( $output ), 0, self::MAX_OUTPUT ) );
	}

	private static function event_entry( $event, $run_id, $kind, $code, $code_sha256, $exit_state, $output, $read_only ) {
		$user = self::current_user();
		return array(
			'source'      => 'code-gate',
			'event'       => (string) $event,
			'run_id'      => (string) $run_id,
			'kind'        => (string) $kind,
			'code'        => (string) $code,
			'code_sha256' => (string) $code_sha256,
			'user_id'     => (int) get_current_user_id(),
			'user'        => isset( $user->user_login ) ? sanitize_text_field( $user->user_login ) : '',
			'ip'          => isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( (string) $_SERVER['REMOTE_ADDR'] ) : '',
			'timestamp'   => gmdate( 'c' ),
			'exit_state'  => (string) $exit_state,
			'output'      => substr( self::mask_output( $output ), 0, self::MAX_OUTPUT ),
			'read_only'   => (bool) $read_only,
		);
	}

	private static function record_event( $entry ) {
		$external = self::append_external_log( $entry );
		$audit    = self::write_audit( $entry );
		return $external && $audit;
	}

	private static function write_audit( $entry ) {
		if ( ! function_exists( 'wp_insert_post' ) ) {
			return false;
		}
		$event = isset( $entry['event'] ) ? sanitize_key( $entry['event'] ) : 'code';
		$content = wp_json_encode( $entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $content ) ) {
			return false;
		}
		$post_id = wp_insert_post(
			array(
				'post_type'    => 'wpcmcp_audit',
				'post_status'  => 'private',
				'post_title'   => 'CODE ' . $event . ' ' . ( isset( $entry['run_id'] ) ? sanitize_text_field( $entry['run_id'] ) : '' ),
				'post_content' => wp_slash( $content ),
				'post_author'  => get_current_user_id(),
			),
			true
		);
		return ! is_wp_error( $post_id ) && is_numeric( $post_id ) && (int) $post_id > 0;
	}

	private static function append_external_log( $entry ) {
		$path = self::safe_log_path();
		if ( '' === $path ) {
			return false;
		}
		$line = wp_json_encode( $entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $line ) ) {
			return false;
		}
		$handle = @fopen( $path, 'ab' );
		if ( ! $handle ) {
			return false;
		}
		$locked = @flock( $handle, LOCK_EX );
		$written = $locked ? @fwrite( $handle, $line . "\n" ) : false;
		$flushed = false !== $written && strlen( $line ) + 1 === $written && @fflush( $handle );
		if ( $locked ) {
			@flock( $handle, LOCK_UN );
		}
		@fclose( $handle );
		if ( ! $flushed ) {
			return false;
		}
		if ( '\\' !== DIRECTORY_SEPARATOR && ! @chmod( $path, 0600 ) ) {
			return false;
		}
		return error_log( 'WPCMCP code gate ' . $line );
	}

	private static function safe_log_path() {
		if ( ! defined( 'WPCMCP_CODE_LOG' ) || ! is_string( WPCMCP_CODE_LOG ) || '' === trim( WPCMCP_CODE_LOG ) ) {
			return '';
		}
		$path = trim( WPCMCP_CODE_LOG );
		if ( ! preg_match( '#^(?:/|[A-Za-z]:[/\\\\]|\\\\\\\\)#', $path ) ) {
			return '';
		}
		$directory = dirname( $path );
		$base      = basename( $path );
		$real_dir  = realpath( $directory );
		if ( ! $real_dir || ! is_dir( $real_dir ) || ! is_writable( $real_dir ) || '' === $base || '.' === $base || '..' === $base ) {
			return '';
		}
		$resolved = rtrim( $real_dir, '/\\' ) . DIRECTORY_SEPARATOR . $base;
		if ( is_link( $path ) || is_link( $resolved ) || ( file_exists( $resolved ) && ! is_file( $resolved ) ) ) {
			return '';
		}
		if ( self::in_web_root( $path ) || self::in_web_root( $resolved ) ) {
			return '';
		}
		return $resolved;
	}

	private static function in_web_root( $path ) {
		$roots = array( ABSPATH );
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$roots[] = WP_CONTENT_DIR;
		}
		if ( isset( $_SERVER['DOCUMENT_ROOT'] ) ) {
			$roots[] = (string) $_SERVER['DOCUMENT_ROOT'];
		}
		if ( function_exists( 'wp_upload_dir' ) ) {
			$upload = wp_upload_dir();
			if ( is_array( $upload ) && ! empty( $upload['basedir'] ) ) {
				$roots[] = $upload['basedir'];
			}
		}
		foreach ( array_filter( $roots ) as $root ) {
			$forms = array( $root );
			$real  = realpath( $root );
			if ( $real ) {
				$forms[] = $real;
			}
			foreach ( $forms as $form ) {
				if ( self::path_is_inside( $path, $form ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function path_is_inside( $path, $root ) {
		$path = str_replace( '\\', '/', (string) $path );
		$root = rtrim( str_replace( '\\', '/', (string) $root ), '/' );
		if ( '\\' === DIRECTORY_SEPARATOR ) {
			$path = strtolower( $path );
			$root = strtolower( $root );
		}
		return '' !== $root && ( $path === $root || 0 === strpos( $path, $root . '/' ) );
	}

	private static function has_recent_backup() {
		if ( ! class_exists( 'WPCMCP_Backup' ) || ! is_callable( array( 'WPCMCP_Backup', 'latest_verified' ) ) ) {
			return false;
		}
		try {
			$backup = WPCMCP_Backup::latest_verified( self::BACKUP_AGE );
		} catch ( Throwable $e ) {
			return false;
		}
		return is_array( $backup ) && ! empty( $backup['id'] );
	}

	private static function lock_status( $user = null, $allcaps = null ) {
		$user = is_object( $user ) ? $user : self::current_user();
		if ( null === $allcaps ) {
			$allcaps = isset( $user->allcaps ) && is_array( $user->allcaps ) ? $user->allcaps : array();
		}
		return array(
			'wp_config_constant'       => defined( 'WPCMCP_ALLOW_CODE_EXECUTION' ) && true === WPCMCP_ALLOW_CODE_EXECUTION,
			'administrator_capability' => self::administrator_capability_open( $user, $allcaps ),
			'admin_window'             => self::window_open_for( isset( $user->ID ) ? (int) $user->ID : 0 ),
		);
	}

	private static function administrator_capability_open( $user, $allcaps ) {
		if ( ! is_object( $user ) || empty( $user->ID ) || self::is_service_user( $user ) ) {
			return false;
		}
		$roles = isset( $user->roles ) && is_array( $user->roles ) ? $user->roles : array();
		if ( ! in_array( 'administrator', $roles, true ) || empty( $allcaps[ self::CAPABILITY ] ) || empty( $allcaps['manage_options'] ) ) {
			return false;
		}
		if ( (int) $user->ID === (int) get_current_user_id() && ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		if ( function_exists( 'is_multisite' ) && is_multisite() && ( ! function_exists( 'is_super_admin' ) || ! is_super_admin( (int) $user->ID ) ) ) {
			return false;
		}
		return true;
	}

	private static function can_manage_gate( $user ) {
		if ( ! is_object( $user ) || ! self::administrator_capability_open( $user, isset( $user->allcaps ) ? $user->allcaps : array() ) ) {
			return false;
		}
		return current_user_can( 'manage_options' );
	}

	private static function window_open_for( $user_id ) {
		$window = get_option( self::OPT_WINDOW, null );
		if ( ! is_array( $window ) || ! isset( $window['user_id'], $window['opened_at'], $window['expires_at'], $window['nonce'], $window['signature'] ) ) {
			return false;
		}
		if ( (int) $user_id < 1 || (int) $window['user_id'] !== (int) $user_id || ! is_numeric( $window['opened_at'] ) || ! is_numeric( $window['expires_at'] ) ) {
			return false;
		}
		$opened_at  = (int) $window['opened_at'];
		$expires_at = (int) $window['expires_at'];
		$now        = time();
		if ( $opened_at > $now + 60 || $expires_at <= $now || $expires_at - $opened_at < 15 * 60 || $expires_at - $opened_at > 60 * 60 ) {
			return false;
		}
		$expected = self::window_signature( $window );
		return is_string( $window['signature'] ) && '' !== $expected && hash_equals( $expected, $window['signature'] );
	}

	private static function window_signature( $window ) {
		if ( ! function_exists( 'wp_salt' ) || ! is_array( $window ) || ! isset( $window['user_id'], $window['opened_at'], $window['expires_at'], $window['nonce'] ) ) {
			return '';
		}
		$salt = wp_salt( 'auth' );
		if ( ! is_string( $salt ) || '' === $salt ) {
			return '';
		}
		$payload = (int) $window['user_id'] . '|' . (int) $window['opened_at'] . '|' . (int) $window['expires_at'] . '|' . (string) $window['nonce'];
		return hash_hmac( 'sha256', $payload, $salt );
	}

	private static function valid_nonce( $nonce ) {
		return is_string( $nonce ) && '' !== $nonce && function_exists( 'wp_verify_nonce' ) && (bool) wp_verify_nonce( $nonce, self::NONCE_ACTION );
	}

	private static function current_user() {
		return function_exists( 'wp_get_current_user' ) ? wp_get_current_user() : null;
	}

	private static function is_service_user( $user ) {
		$roles = is_object( $user ) && isset( $user->roles ) && is_array( $user->roles ) ? $user->roles : array();
		return in_array( 'grenada_mcp_service', $roles, true );
	}

	private static function is_execution_ability_name( $name ) {
		return is_string( $name ) && 1 === preg_match( '#\Agrenada-wp-control/(?:php|sql|wp-cli)-[a-z0-9-]+\z#', $name );
	}
}
