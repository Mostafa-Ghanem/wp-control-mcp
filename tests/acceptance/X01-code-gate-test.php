<?php
/** X01: the code execution gate never starts an injected runner with a closed lock. */
$x01_phase = isset( $argv[1] ) ? (string) $argv[1] : '';
$x01_root  = rtrim( sys_get_temp_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'wpcmcp-x01-' . getmypid() . ( '' !== $x01_phase ? '-' . preg_replace( '/[^a-z0-9-]/i', '', $x01_phase ) : '' );
if ( ! is_dir( $x01_root ) ) {
	mkdir( $x01_root, 0700, true );
}
if ( ! defined( 'WPCMCP_ALLOW_CODE_EXECUTION' ) ) {
	define( 'WPCMCP_ALLOW_CODE_EXECUTION', 'constant-closed' !== $x01_phase );
}
if ( ! defined( 'WPCMCP_CODE_LOG' ) ) {
	define( 'WPCMCP_CODE_LOG', $x01_root . DIRECTORY_SEPARATOR . 'code-gate.log' );
}
if ( ! defined( 'WPCMCP_BACKUP_DIR' ) ) {
	define( 'WPCMCP_BACKUP_DIR', $x01_root . DIRECTORY_SEPARATOR . 'backups' );
}

if ( ! defined( 'DB_PASSWORD' ) ) {
	define( 'DB_PASSWORD', 'x01 db/"pw"<1>' );
}
if ( ! defined( 'AUTH_KEY' ) ) {
	define( 'AUTH_KEY', 'x01-auth-key-&-value' );
}

require_once __DIR__ . '/../lib/harness.php';

if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() {
		$id   = get_current_user_id();
		$data = isset( $GLOBALS['wps']['x01_users'][ $id ] ) ? $GLOBALS['wps']['x01_users'][ $id ] : array();
		return (object) array(
			'ID'       => $id,
			'roles'    => isset( $data['roles'] ) ? $data['roles'] : array(),
			'caps'     => isset( $data['direct'] ) ? array_fill_keys( $data['direct'], true ) : array(),
			'allcaps'  => isset( $data['caps'] ) ? array_fill_keys( $data['caps'], true ) : array(),
			'user_pass' => isset( $data['password'] ) ? $data['password'] : '',
			'user_login' => isset( $data['login'] ) ? $data['login'] : 'x01-admin',
		);
	}
}
if ( ! function_exists( 'get_users' ) ) {
	function get_users( $args = array() ) {
		$out = array();
		foreach ( $GLOBALS['wps']['x01_users'] as $id => $data ) {
			if ( in_array( $args['capability'], $data['caps'], true ) ) {
				$out[] = (string) $id;
			}
		}
		return array_slice( $out, 0, $args['number'] );
	}
}
if ( ! function_exists( 'get_site_option' ) ) {
	function get_site_option( $name, $default = false ) {
		return get_option( $name, $default );
	}
}
if ( ! function_exists( 'wp_verify_nonce' ) ) {
	function wp_verify_nonce( $nonce, $action = -1 ) {
		return 'x01-valid-nonce' === $nonce && 'wpcmcp-code-gate-window' === $action ? 1 : false;
	}
}
if ( ! function_exists( 'wp_salt' ) ) {
	function wp_salt( $scheme = 'auth' ) {
		return 'x01-only-test-salt';
	}
}
if ( ! function_exists( 'wp_check_password' ) ) {
	function wp_check_password( $password, $hash, $user_id = 0 ) {
		return hash_equals( (string) $hash, (string) $password );
	}
}
if ( ! function_exists( 'wp_mail' ) ) {
	function wp_mail( $to, $subject, $message, $headers = '', $attachments = array() ) {
		$GLOBALS['wps']['x01_mail'][] = array( $to, $subject, $message );
		return empty( $GLOBALS['wps']['x01_mail_fail'] );
	}
}
if ( ! function_exists( 'wp_upload_dir' ) ) {
	function wp_upload_dir( $time = null, $create_dir = true, $refresh_cache = false ) {
		return array( 'basedir' => $GLOBALS['wps']['x01_upload_dir'], 'baseurl' => 'https://example.test/uploads', 'error' => false );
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
if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return ! empty( $GLOBALS['wps']['x01_multisite'] );
	}
}
if ( ! function_exists( 'is_super_admin' ) ) {
	function is_super_admin( $user_id = false ) {
		return ! empty( $GLOBALS['wps']['x01_super_admins'][ $user_id ? $user_id : get_current_user_id() ] );
	}
}
if ( ! function_exists( 'wp_nonce_field' ) ) {
	function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $display = true ) {
		return '<input type="hidden" name="' . esc_attr( $name ) . '" value="x01-valid-nonce">';
	}
}
if ( ! function_exists( 'esc_attr' ) ) {
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES );
	}
}
if ( ! function_exists( 'add_submenu_page' ) ) {
	function add_submenu_page( $parent, $page_title, $menu_title, $capability, $slug, $callback = '' ) {
		$GLOBALS['wps']['x01_submenu'][] = array( $parent, $slug, $capability, $callback );
		return $slug;
	}
}

function x01_set_user( $id = 7, $roles = array( 'administrator' ), $caps = array( 'manage_options', 'wpcmcp_execute_code' ), $direct = null ) {
	$GLOBALS['wps']['user'] = $id;
	$GLOBALS['wps']['caps'] = null;
	$GLOBALS['wps']['denied'] = array();
	$GLOBALS['wps']['x01_users'][ $id ] = array(
		'roles'    => $roles,
		'caps'     => $caps,
		'direct'   => null === $direct ? $caps : $direct,
		'password' => 'x01-correct-password',
		'login'    => 'x01-user-' . $id,
	);
	$GLOBALS['wps']['x01_mail'] = isset( $GLOBALS['wps']['x01_mail'] ) ? $GLOBALS['wps']['x01_mail'] : array();
	$GLOBALS['wps']['options']['admin_email'] = 'site-admin@example.test';
	$GLOBALS['wps']['x01_upload_dir'] = $GLOBALS['x01_root'] . DIRECTORY_SEPARATOR . 'uploads';
	if ( ! is_dir( $GLOBALS['wps']['x01_upload_dir'] ) ) {
		mkdir( $GLOBALS['wps']['x01_upload_dir'], 0700, true );
	}
	$_SERVER['REMOTE_ADDR'] = '192.0.2.7';
}

function x01_runner( $read_only = true, $callback = null ) {
	return array(
		'read_only' => $read_only,
		'callback'  => null === $callback ? static function ( $kind, $code, $input ) { return array( 'output' => 'runner completed', 'exit_state' => 'success' ); } : $callback,
	);
}

function x01_input( $code, $extra = array() ) {
	return array_merge(
		array(
			'confirm'               => true,
			'expected_code_sha256' => hash( 'sha256', $code ),
		),
		$extra
	);
}

function x01_open_window() {
	return WPCMCP_Code_Gate::handle_admin_request(
		array(
			'wpcmcp_code_gate_action' => 'open',
			'_wpnonce'                => 'x01-valid-nonce',
			'password'                => 'x01-correct-password',
			'minutes'                 => 30,
		)
	);
}

function x01_code_logs() {
	$out = array();
	foreach ( $GLOBALS['wps']['posts'] as $post ) {
		if ( 'wpcmcp_audit' === $post->post_type ) {
			$entry = json_decode( $post->post_content, true );
			if ( is_array( $entry ) && isset( $entry['source'] ) && 'code-gate' === $entry['source'] ) {
				$out[] = $entry;
			}
		}
	}
	return $out;
}

function x01_write_old_backup() {
	$id  = str_repeat( 'a', 24 );
	$dir = WPCMCP_BACKUP_DIR . DIRECTORY_SEPARATOR . $id;
	if ( ! is_dir( $dir ) ) {
		mkdir( $dir, 0700, true );
	}
	$file_name = 't-' . str_repeat( 'b', 16 ) . '.sql.gz';
	$bytes     = gzencode( "-- WPCMCP_ROWS:0\n" );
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
		'verified_at'         => gmdate( 'c', time() - 16 * 60 ),
		'manifest_sha256'     => hash( 'sha256', $raw ),
		'tables'              => array( array( 'name' => 'wp_empty' ) ),
		'tables_done'         => 1,
		'total_rows'          => 0,
		'total_bytes'         => strlen( $bytes ),
		'consistent_snapshot' => false,
		'storage_type'        => 'external',
		'error'               => '',
	);
	return $id;
}

function x01_remove_tree( $path ) {
	if ( ! is_dir( $path ) ) {
		if ( is_file( $path ) ) {
			@unlink( $path );
		}
		return;
	}
	$items = scandir( $path );
	foreach ( $items as $item ) {
		if ( '.' === $item || '..' === $item ) {
			continue;
		}
		x01_remove_tree( $path . DIRECTORY_SEPARATOR . $item );
	}
	@rmdir( $path );
}

register_shutdown_function( static function () use ( $x01_root ) { x01_remove_tree( $x01_root ); } );

if ( '' === $x01_phase ) {
	foreach ( array( 'constant-closed', 'open' ) as $phase ) {
		$process = proc_open(
			array( PHP_BINARY, realpath( __FILE__ ), $phase ),
			array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
			$pipes
		);
		if ( ! is_resource( $process ) ) {
			check( 'test phase ' . $phase . ' starts', false );
			continue;
		}
		fclose( $pipes[0] );
		$stdout = stream_get_contents( $pipes[1] );
		$stderr = stream_get_contents( $pipes[2] );
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		$exit = proc_close( $process );
		$output = trim( $stdout . $stderr );
		if ( preg_match( '/X01-code-gate-test\.php: (\d+) passed, (\d+) failed/', $output, $counts ) ) {
			$GLOBALS['wpt'][0] += (int) $counts[1];
			$GLOBALS['wpt'][1] += (int) $counts[2];
			if ( 0 !== $exit && 0 === (int) $counts[2] ) {
				$GLOBALS['wpt'][1]++;
			}
		} else {
			$GLOBALS['wpt'][1]++;
		}
		echo $output . ( '' !== $output ? "\n" : '' );
	}
	finish();
}

x01_set_user();
ini_set( 'error_log', WPCMCP_CODE_LOG . '.php-error.log' );
load_module( 'code-gate' );
need( 'modules/backup/class-wpcmcp-backup.php' );
manifest_check( 'code-gate' );

if ( 'constant-closed' === $x01_phase ) {
	$opened = x01_open_window();
	check( 'admin can open a 30-minute window after nonce and password checks', is_array( $opened ) && true === $opened['opened'] && 30 === $opened['expires_in_minutes'], $opened );
	check( 'opening the window emails the site administrator', ! empty( $GLOBALS['wps']['x01_mail'] ) && 'site-admin@example.test' === $GLOBALS['wps']['x01_mail'][0][0] );
	$code = 'echo "dry-run";';
	$result = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), x01_runner( true ) );
	check( 'lock 1 closed alone refuses execution', 'wpcmcp_code_lock_closed' === code( $result ), $result );
	check( 'lock 1 refusal names the wp-config constant', 'wp_config_constant' === err( $result, 'lock' ), $result );
	$logs = x01_code_logs();
	check( 'closed-lock refusal is audited', ! empty( $logs ) && 'denied' === end( $logs )['event'] );
	$GLOBALS['wps']['options']['WPCMCP_ALLOW_CODE_EXECUTION'] = true;
	$result = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), x01_runner( true ) );
	check( 'database option cannot open lock 1', 'wp_config_constant' === err( $result, 'lock' ), $result );
	$status = call( 'code-status' );
	check( 'code-status stays available while lock 1 is closed', is_array( $status ) && false === $status['locks']['wp_config_constant'], $status );
	$status_json = json_encode( $status );
	check( 'code-status exposes no user, IP, code, or log details', false === strpos( $status_json, 'user_id' ) && false === strpos( $status_json, 'timestamp' ) && false === strpos( $status_json, 'code_sha256' ) && false === strpos( $status_json, 'ip' ), $status );
	$filtered = WPCMCP_Code_Gate::filter_execute_capability( array( 'wpcmcp_execute_code' => true ), array( 'wpcmcp_execute_code' ), array(), wp_get_current_user() );
	check( 'closed gate filters execution capability for future tools', empty( $filtered['wpcmcp_execute_code'] ), $filtered );
	finish();
}

// Lock 2: capability and administrator role.
check( 'execution capability hook is registered', has_filter( 'user_has_cap' ) );
check( 'execution visibility hook is registered', has_filter( 'wp_register_ability_args' ) );
do_action( 'admin_menu' );
check( 'admin page registers under Tools', ! empty( $GLOBALS['wps']['x01_submenu'] ) && 'tools.php' === $GLOBALS['wps']['x01_submenu'][0][0] && WPCMCP_Code_Gate::PAGE_SLUG === $GLOBALS['wps']['x01_submenu'][0][1] );
ob_start();
WPCMCP_Code_Gate::render_admin_page();
$admin_html = ob_get_clean();
preg_match_all( '/<form method="post">(.*?)<\/form>/s', $admin_html, $admin_forms );
check( 'close button has a separate form without a required password field', 2 === count( $admin_forms[1] ) && false !== strpos( $admin_forms[1][0], 'type="password"' ) && false === strpos( $admin_forms[1][1], 'type="password"' ) && false !== strpos( $admin_forms[1][1], 'value="close"' ), $admin_forms );
$wrong_nonce = WPCMCP_Code_Gate::open_window( 'x01-correct-password', 'wrong-nonce', 30 );
check( 'window rejects an invalid nonce', 'wpcmcp_code_nonce_invalid' === code( $wrong_nonce ), $wrong_nonce );
$wrong_password = WPCMCP_Code_Gate::open_window( 'wrong-password', 'x01-valid-nonce', 30 );
check( 'window rejects a wrong account password', 'wpcmcp_code_password_invalid' === code( $wrong_password ), $wrong_password );
$GLOBALS['wps']['x01_mail_fail'] = true;
$mail_failure = WPCMCP_Code_Gate::open_window( 'x01-correct-password', 'x01-valid-nonce', 30 );
unset( $GLOBALS['wps']['x01_mail_fail'] );
check( 'failed administrator email prevents opening the window', 'wpcmcp_code_email_failed' === code( $mail_failure ) && false === WPCMCP_Code_Gate::execution_enabled(), $mail_failure );
x01_open_window();
x01_set_user( 7, array( 'administrator' ), array( 'manage_options' ) );
$code = 'echo "lock-two";';
$result = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), x01_runner( true ) );
check( 'lock 2 closed alone refuses execution', 'wpcmcp_code_lock_closed' === code( $result ), $result );
check( 'lock 2 refusal names the administrator capability', 'administrator_capability' === err( $result, 'lock' ), $result );

// Lock 3: window must be present and not expired.
x01_set_user();
delete_option( WPCMCP_Code_Gate::OPT_WINDOW );
$result = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), x01_runner( true ) );
check( 'lock 3 closed alone refuses execution', 'wpcmcp_code_lock_closed' === code( $result ), $result );
check( 'lock 3 refusal names the admin window', 'admin_window' === err( $result, 'lock' ), $result );

x01_open_window();
$window = get_option( WPCMCP_Code_Gate::OPT_WINDOW );
$window['expires_at'] = time() - 1;
$window['signature'] = hash_hmac( 'sha256', $window['user_id'] . '|' . $window['opened_at'] . '|' . $window['expires_at'] . '|' . $window['nonce'], wp_salt( 'auth' ) );
update_option( WPCMCP_Code_Gate::OPT_WINDOW, $window );
$result = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), x01_runner( true ) );
check( 'window expired by one second is refused', 'admin_window' === err( $result, 'lock' ), $result );

x01_open_window();
$dry = WPCMCP_Code_Gate::run( 'php', $code, array( 'dry_run' => true ), x01_runner( false ) );
check( 'dry run returns the code SHA-256 without invoking a runner', is_array( $dry ) && hash( 'sha256', $code ) === $dry['expected_code_sha256'] && true === $dry['dry_run'], $dry );
$other_hash = WPCMCP_Code_Gate::run( 'php', $code, array( 'confirm' => true, 'expected_code_sha256' => hash( 'sha256', 'different code' ) ), x01_runner( true ) );
check( 'hash of other code is refused', 'per_call_confirmation' === err( $other_hash, 'lock' ), $other_hash );
$no_confirm = WPCMCP_Code_Gate::run( 'php', $code, array( 'confirm' => false, 'expected_code_sha256' => hash( 'sha256', $code ) ), x01_runner( true ) );
check( 'lock 4 requires strict confirm true', 'per_call_confirmation' === err( $no_confirm, 'lock' ), $no_confirm );

need( 'modules/meta-tools/class-wpcmcp-meta-tools.php' );
$future_name = 'grenada-wp-control/code-run-php';
$future_ability = wp_register_ability(
	$future_name,
	array(
		'label'               => 'PHP Run Gate Test',
		'description'         => 'Test whether the X01 execution gate hides future PHP tools.',
		'category'            => 'grenada-wp-control',
		'input_schema'        => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
		'output_schema'       => array( 'type' => 'object' ),
		'execute_callback'    => static function () { return array(); },
		'permission_callback' => static function () {
			$caps = apply_filters( 'user_has_cap', array( 'wpcmcp_execute_code' => true ), array( 'wpcmcp_execute_code' ), array(), wp_get_current_user() );
			return ! empty( $caps['wpcmcp_execute_code'] );
		},
		'meta'                => array( 'public' => true, 'show_in_rest' => true, 'mcp' => array( 'public' => true ), 'wpcmcp' => array( 'mode' => 'write', 'keywords' => array( 'php-run' ) ) ),
	)
);
check( 'future execution test ability registers', is_object( $future_ability ), $future_ability );
check( 'open gate permits future tool permission checks', is_object( $future_ability ) && true === $future_ability->check_permissions( null ) );
$visibility = array( 'meta' => array( 'public' => true, 'show_in_rest' => true, 'mcp' => array( 'public' => true ) ) );
$visible_open = WPCMCP_Code_Gate::filter_execution_ability_visibility( $visibility, $future_name );
check( 'open gate leaves future REST and MCP visibility enabled', true === $visible_open['meta']['show_in_rest'] && true === $visible_open['meta']['mcp']['public'], $visible_open );
$search_open = WPCMCP_Meta_Tools::tools_search( array( 'query' => 'php-run', 'limit' => 20 ) );
check( 'open gate keeps future execution tool in meta search', is_array( $search_open ) && 1 === $search_open['total'], $search_open );
check( 'future execution tool is not added to the frozen default MCP list', ! in_array( 'php-run', WPCMCP_Module_Registry::LEGACY_NAMES, true ) );
$close = WPCMCP_Code_Gate::close_window( 'x01-valid-nonce' );
check( 'admin close button closes the window at once', true === $close && false === WPCMCP_Code_Gate::execution_enabled(), $close );
check( 'closed gate denies future tool permissions used by REST', is_object( $future_ability ) && false === $future_ability->check_permissions( null ) );
$hidden = WPCMCP_Code_Gate::filter_execution_ability_visibility( $visibility, $future_name );
foreach ( array( 'code-run-php', 'code-query-sql', 'code-run-sql', 'code-run-wpcli' ) as $planned ) {
	$planned_args = WPCMCP_Code_Gate::filter_execution_ability_visibility( $visibility, 'grenada-wp-control/' . $planned );
	check( "closed gate hides $planned, the name the roadmap gives it", false === $planned_args['meta']['show_in_rest'] && false === $planned_args['meta']['mcp']['public'], $planned_args );
}
check( 'closed gate leaves code-status visible', $visibility === WPCMCP_Code_Gate::filter_execution_ability_visibility( $visibility, 'grenada-wp-control/code-status' ) );
// A multisite super administrator skips user_has_cap; only do_not_allow from map_meta_cap stops one.
check( 'closed gate maps the capability to do_not_allow', in_array( 'do_not_allow', apply_filters( 'map_meta_cap', array( 'wpcmcp_execute_code' ), 'wpcmcp_execute_code', 7, array() ), true ) );
check( 'other capabilities are mapped as before', array( 'edit_posts' ) === apply_filters( 'map_meta_cap', array( 'edit_posts' ), 'edit_posts', 7, array() ) );
$closed_dry = WPCMCP_Code_Gate::run( 'php', $code, array( 'dry_run' => true ), x01_runner( true ) );
check( 'dry run is refused while the window is closed', 'admin_window' === err( $closed_dry, 'lock' ), $closed_dry );
check( 'closed gate removes future tools from REST and MCP metadata', false === $hidden['meta']['public'] && false === $hidden['meta']['show_in_rest'] && false === $hidden['meta']['mcp']['public'], $hidden );
$search_closed = WPCMCP_Meta_Tools::tools_search( array( 'query' => 'php-run', 'limit' => 20 ) );
check( 'closed gate hides future execution tools from meta search', is_array( $search_closed ) && 0 === $search_closed['total'], $search_closed );
check( 'code-status remains readable after the window closes', is_array( call( 'code-status' ) ) );
x01_open_window();

check( 'open gate does not map the capability to do_not_allow', array( 'wpcmcp_execute_code' ) === apply_filters( 'map_meta_cap', array( 'wpcmcp_execute_code' ), 'wpcmcp_execute_code', 7, array() ) );

// Lock 2 is for one named administrator.
x01_set_user( 7, array( 'administrator' ), array( 'manage_options', 'wpcmcp_execute_code' ), array( 'administrator' ) );
$role_grant = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), x01_runner( true ) );
check( 'a capability that comes from the role is refused', 'administrator_capability' === err( $role_grant, 'lock' ), $role_grant );
x01_set_user();
$GLOBALS['wps']['x01_users'][8] = array( 'roles' => array( 'administrator' ), 'caps' => array( 'manage_options', 'wpcmcp_execute_code' ) );
$two_holders = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), x01_runner( true ) );
check( 'a second holder of the capability closes lock 2', 'administrator_capability' === err( $two_holders, 'lock' ), $two_holders );
unset( $GLOBALS['wps']['x01_users'][8] );

// dry_run wins over confirm in every form that a REST boolean may take.
$dry_calls  = 0;
$dry_runner = x01_runner( true, static function () use ( &$dry_calls ) { $dry_calls++; return 'ran'; } );
foreach ( array( 'true', 1, '1' ) as $dry_value ) {
	$dry_result = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code, array( 'dry_run' => $dry_value ) ), $dry_runner );
	check( 'dry_run ' . json_encode( $dry_value ) . ' does not run the code', 0 === $dry_calls && is_array( $dry_result ) && ! empty( $dry_result['dry_run'] ), $dry_result );
}
$not_utf8 = WPCMCP_Code_Gate::run( 'php', "echo '\xB1';", x01_input( "echo '\xB1';" ), $dry_runner );
check( 'code that cannot be logged in full is refused', 'wpcmcp_code_input_invalid' === code( $not_utf8 ) && 0 === $dry_calls, $not_utf8 );

// Core hashes a password with the slashes that WordPress adds to $_POST.
$GLOBALS['wps']['x01_users'][7]['password'] = wp_slash( "x01-it's" );
check( 'a password with a quote opens the window', is_array( WPCMCP_Code_Gate::open_window( "x01-it's", 'x01-valid-nonce', 30 ) ) );
x01_set_user();

$GLOBALS['wps']['x01_multisite'] = true;
$GLOBALS['wps']['x01_super_admins'][7] = false;
$multisite_denied = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), x01_runner( true ) );
check( 'non-super-admin is refused on multisite', 'administrator_capability' === err( $multisite_denied, 'lock' ), $multisite_denied );
$GLOBALS['wps']['x01_super_admins'][7] = true;
$multisite_allowed = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), x01_runner( true ) );
check( 'super administrator may use the gate on multisite', is_array( $multisite_allowed ), $multisite_allowed );
$GLOBALS['wps']['x01_multisite'] = false;

$run_code = 'echo "safe code";';
$runner = x01_runner( true, static function ( $kind, $source, $input ) {
	return array(
		'output'     => "DB_PASSWORD=top-secret-db with spaces\nAUTH_KEY: top-secret-salt\nApplication Password: abcdefghijklmnopqrstuvwx\n" . str_repeat( 'x', 70000 ),
		'exit_state' => 'success',
	);
} );
$result = WPCMCP_Code_Gate::run( 'php', $run_code, x01_input( $run_code ), $runner );
check( 'read-only runner is allowed without a recent backup', is_array( $result ) && 'success' === $result['exit_state'], $result );
check( 'runner output masks database password, salts, and application passwords', is_array( $result ) && false === strpos( $result['output'], 'top-secret-db' ) && false === strpos( $result['output'], 'with spaces' ) && false === strpos( $result['output'], 'top-secret-salt' ) && false === strpos( $result['output'], 'abcdefghijklmnopqrstuvwx' ), $result );
check( 'logged output is capped at the first 64 KB', is_array( $result ) && 65536 === strlen( $result['output'] ), is_array( $result ) ? strlen( $result['output'] ) : $result );
$logs = x01_code_logs();
$started = null;
$finished = null;
foreach ( $logs as $entry ) {
	if ( isset( $entry['run_id'] ) && isset( $result['run_id'] ) && $entry['run_id'] === $result['run_id'] ) {
		if ( 'started' === $entry['event'] ) { $started = $entry; }
		if ( 'finished' === $entry['event'] ) { $finished = $entry; }
	}
}
check( 'started audit stores full code, hash, user, IP, and timestamp', is_array( $started ) && $run_code === $started['code'] && hash( 'sha256', $run_code ) === $started['code_sha256'] && 7 === $started['user_id'] && '192.0.2.7' === $started['ip'] && ! empty( $started['timestamp'] ), $started );
check( 'finished audit stores exit state and masked bounded output', is_array( $finished ) && 'success' === $finished['exit_state'] && 65536 === strlen( $finished['output'] ) && false === strpos( $finished['output'], 'top-secret-db' ), $finished );
$file_log = is_file( WPCMCP_CODE_LOG ) ? file_get_contents( WPCMCP_CODE_LOG ) : '';
check( 'external code log exists outside the web root', '' !== $file_log && false !== strpos( $file_log, json_encode( $run_code ) ), $file_log );
check( 'external code log masks secrets in output', false === strpos( $file_log, 'top-secret-db' ) && false === strpos( $file_log, 'with spaces' ) && false === strpos( $file_log, 'top-secret-salt' ) && false === strpos( $file_log, 'abcdefghijklmnopqrstuvwx' ), $file_log );
$error_log_path = WPCMCP_CODE_LOG . '.php-error.log';
$error_log = is_file( $error_log_path ) ? file_get_contents( $error_log_path ) : '';
check( 'error_log receives the audit record', '' !== $error_log && false !== strpos( $error_log, json_encode( $run_code ) ), $error_log );
check( 'error_log output is masked too', false === strpos( $error_log, 'top-secret-db' ) && false === strpos( $error_log, 'with spaces' ) && false === strpos( $error_log, 'top-secret-salt' ) && false === strpos( $error_log, 'abcdefghijklmnopqrstuvwx' ), $error_log );

// Values are masked without a label, in the forms in which code usually prints them.
$_SERVER['PHP_AUTH_PW'] = 'abcd efgh ijkl mnop qrst uvwx';
$GLOBALS['wps']['options']['nonce_salt'] = 'x01-salt-from-the-database';
$bare = array(
	'raw'            => array( DB_PASSWORD, DB_PASSWORD ),
	'JSON'           => array( json_encode( array( DB_PASSWORD ) ), substr( json_encode( DB_PASSWORD ), 1, -1 ) ),
	'HTML'           => array( esc_html( DB_PASSWORD ), esc_html( DB_PASSWORD ) ),
	'base64'         => array( base64_encode( DB_PASSWORD ), base64_encode( DB_PASSWORD ) ),
	'salt'           => array( 'a ' . AUTH_KEY . ' b', AUTH_KEY ),
	'database salt'  => array( 'a x01-salt-from-the-database b', 'x01-salt-from-the-database' ),
	'own app pw'     => array( 'a abcdefghijklmnopqrstuvwx b', 'abcdefghijklmnopqrstuvwx' ),
	'other app pw'   => array( 'a Ab1dEfgh2jklMnopqRst4vwX b', 'Ab1dEfgh2jklMnopqRst4vwX' ),
);
foreach ( $bare as $form => $pair ) {
	$masked = WPCMCP_Code_Gate::mask_output( $pair[0] );
	check( "a bare secret is masked: $form", false === strpos( $masked, $pair[1] ) && false !== strpos( $masked, '[REDACTED]' ), $masked );
}
unset( $_SERVER['PHP_AUTH_PW'] );
check( 'ordinary output is not masked', 'd41d8cd98f00b204e9800998ecf8427e post 12' === WPCMCP_Code_Gate::mask_output( 'd41d8cd98f00b204e9800998ecf8427e post 12' ) );

// The record survives the filters WordPress runs on post content, and audit-list can read it.
$html_code = 'echo "<script>1 && 2</script> \\ عربي";';
$html_run  = WPCMCP_Code_Gate::run( 'php', $html_code, x01_input( $html_code ), x01_runner( true, static function () { return str_repeat( 'x', 65535 ) . "\xC3\xA9\xB1"; } ) );
check( 'output cut inside a character is still valid UTF-8', is_array( $html_run ) && 1 === preg_match( '//u', $html_run['output'] ) && 65535 === strlen( $html_run['output'] ), is_array( $html_run ) ? strlen( $html_run['output'] ) : $html_run );
$raw_posts = array_values( array_filter( $GLOBALS['wps']['posts'], static function ( $p ) { return 'wpcmcp_audit' === $p->post_type; } ) );
$raw_last  = end( $raw_posts )->post_content;
check( 'the stored record has nothing for kses to change', 0 === preg_match( '/[<>&]|[^\x20-\x7E]/', $raw_last ) );
$decoded = json_decode( $raw_last, true );
check( 'the stored record holds the exact code', $html_code === $decoded['code'] );
need( 'modules/audit-read/class-wpcmcp-audit-read.php' );
if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, $group = '' ) { return true; }
}
$listed = WPCMCP_Audit_Read::list_audit( array( 'per_page' => 100 ) );
check( 'audit-list reads every gate record', is_array( $listed ) && $listed['items'] && ! in_array( true, array_column( $listed['items'], 'corrupt' ), true ), $listed );
check( 'audit-list shows the refusals', is_array( $listed ) && in_array( 'denied', array_column( $listed['items'], 'status' ), true ) );

$busy = fopen( WPCMCP_CODE_LOG . '.lock', 'c' );
flock( $busy, LOCK_EX );
$busy_run = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), $dry_runner );
check( 'a second call at the same time does not run', 'wpcmcp_code_busy' === code( $busy_run ) && 0 === $dry_calls, $busy_run );
fclose( $busy );

// No recent backup blocks a write runner, but it does not block a runner that proves it is read-only.
$write_calls = 0;
$write_runner = x01_runner( false, static function () use ( &$write_calls ) { $write_calls++; return 'write'; } );
$write_result = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), $write_runner );
check( 'write is refused when no verified backup exists', 'wpcmcp_code_backup_required' === code( $write_result ), $write_result );
check( 'no-backup refusal happens before runner', 0 === $write_calls, $write_calls );
$client_read_only = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code, array( 'read_only' => true ) ), $write_runner );
check( 'input cannot claim a write runner is read-only', 'wpcmcp_code_backup_required' === code( $client_read_only ) && 0 === $write_calls, $client_read_only );
$read_calls = 0;
$read_runner = x01_runner( true, static function () use ( &$read_calls ) { $read_calls++; return 'read'; } );
$read_result = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), $read_runner );
check( 'read-only call is allowed when no verified backup exists', is_array( $read_result ) && 1 === $read_calls, $read_result );

x01_write_old_backup();
$write_calls = 0;
$write_result = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), $write_runner );
check( 'write is refused with a 16-minute-old verified backup', 'wpcmcp_code_backup_required' === code( $write_result ), $write_result );
check( 'stale-backup refusal happens before runner', 0 === $write_calls, $write_calls );
$read_calls = 0;
$read_result = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), $read_runner );
check( 'read-only call is allowed with a 16-minute-old backup', is_array( $read_result ) && 1 === $read_calls, $read_result );

$GLOBALS['wps']['fail_insert'] = 'wpcmcp_audit';
$audit_calls = 0;
$audit_result = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), x01_runner( true, static function () use ( &$audit_calls ) { $audit_calls++; return 'must not run'; } ) );
$GLOBALS['wps']['fail_insert'] = '';
check( 'failed audit write refuses the call', 'wpcmcp_code_audit_failed' === code( $audit_result ), $audit_result );
check( 'failed audit write prevents runner execution', 0 === $audit_calls, $audit_calls );

$crash_code = 'echo "will stop";';
$crash = WPCMCP_Code_Gate::run( 'php', $crash_code, x01_input( $crash_code ), x01_runner( true, static function () { throw new RuntimeException( 'private runner detail' ); } ) );
check( 'runner crash is reported as unknown outcome without exception details', 'wpcmcp_code_unknown_outcome' === code( $crash ) && false === strpos( $crash->get_error_message(), 'private runner detail' ), $crash );
$status = call( 'code-status' );
check( 'next status call reports unknown outcome after runner crash', is_array( $status ) && 'unknown outcome' === $status['active_outcome'], $status );
$logs = x01_code_logs();
$last = end( $logs );
check( 'runner crash leaves its started audit entry', is_array( $last ) && 'started' === $last['event'] && $crash_code === $last['code'], $last );

// The named administrator can go on after reading the record. Nothing else clears the marker.
$blocked = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), $dry_runner );
check( 'an unknown outcome blocks the next call', 'wpcmcp_code_unknown_outcome' === code( $blocked ) && 0 === $dry_calls, $blocked );
ob_start();
WPCMCP_Code_Gate::render_admin_page();
check( 'the admin page offers to acknowledge the unknown outcome', false !== strpos( ob_get_clean(), 'value="acknowledge"' ) );
$ack = array( 'wpcmcp_code_gate_action' => 'acknowledge', '_wpnonce' => 'wrong' );
check( 'acknowledging needs the nonce', 'wpcmcp_code_nonce_invalid' === code( WPCMCP_Code_Gate::handle_admin_request( $ack ) ) );
$ack['_wpnonce'] = 'x01-valid-nonce';
$GLOBALS['wps']['fail_insert'] = 'wpcmcp_audit';
check( 'acknowledging needs an audit record', 'wpcmcp_code_audit_failed' === code( WPCMCP_Code_Gate::handle_admin_request( $ack ) ) && 'unknown outcome' === call( 'code-status' )['active_outcome'] );
$GLOBALS['wps']['fail_insert'] = '';
$acknowledged = WPCMCP_Code_Gate::handle_admin_request( $ack );
$logs = x01_code_logs();
check( 'acknowledging clears the marker and is audited', true === $acknowledged && 'none' === call( 'code-status' )['active_outcome'] && 'acknowledged' === end( $logs )['event'] && $last['run_id'] === end( $logs )['run_id'], $acknowledged );
$after_ack = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), $dry_runner );
check( 'calls work again after that', is_array( $after_ack ) && 1 === $dry_calls, $after_ack );

$service_caps = WPCMCP_Module_Registry::service_caps();
check( 'service role never receives code execution capability', ! in_array( 'wpcmcp_execute_code', $service_caps, true ), $service_caps );
x01_set_user( 99, array( 'grenada_mcp_service' ), array( 'manage_options', 'wpcmcp_execute_code' ) );
$GLOBALS['wps']['denied'] = array( 'manage_options' );
$service_run = WPCMCP_Code_Gate::run( 'php', $code, x01_input( $code ), x01_runner( true ) );
check( 'service user is refused execution even with a forged capability', 'administrator_capability' === err( $service_run, 'lock' ), $service_run );
$service_status = call( 'code-status' );
check( 'service user cannot read code gate status', 'ability_invalid_permissions' === code( $service_status ), $service_status );

finish();
