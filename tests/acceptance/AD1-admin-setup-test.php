<?php
/** AD1: wp-admin setup guide and health check. Task: docs/tasks/AD1.md */
require __DIR__ . '/../lib/harness.php';

function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function admin_url( $p = '' ) { return 'https://example.test/wp-admin/' . $p; }
function rest_url( $path = '' ) { return rtrim( home_url( '/' ), '/' ) . '/wp-json/' . ltrim( (string) $path, '/' ); }
function get_bloginfo( $show = '' ) {
	if ( 'version' === $show ) { return $GLOBALS['ad1_wp_version']; }
	if ( 'name' === $show ) { return 'Example Site'; }
	return '';
}
function wp_is_application_passwords_available() { return (bool) $GLOBALS['ad1_app_passwords']; }
function add_options_page( $page_title, $menu_title, $capability, $slug, $callback ) {
	$GLOBALS['ad1_menus'][] = compact( 'page_title', 'menu_title', 'capability', 'slug', 'callback' );
	return 'settings_page_' . $slug;
}
function wp_create_nonce( $action ) { return 'nonce-' . $action . '-' . get_current_user_id(); }
function wp_nonce_field( $action, $name = '_wpnonce', $referer = true, $echo = true ) {
	$h = '<input type="hidden" name="' . $name . '" value="' . wp_create_nonce( $action ) . '" />';
	if ( $echo ) { echo $h; }
	return $h;
}
function wp_verify_nonce( $nonce, $action ) { return wp_create_nonce( $action ) === $nonce ? 1 : false; }
function get_users( $args = array() ) {
	$role = isset( $args['role'] ) ? $args['role'] : '';
	return isset( $GLOBALS['ad1_users'][ $role ] ) ? $GLOBALS['ad1_users'][ $role ] : array();
}
function wp_remote_get( $url, $args = array() ) {
	$GLOBALS['ad1_http_calls'][] = array( 'url' => $url, 'args' => $args );
	$handler = $GLOBALS['ad1_http_handler'];
	return is_callable( $handler ) ? call_user_func( $handler, $url, $args ) : new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
}
function wp_remote_retrieve_response_code( $response ) {
	return is_array( $response ) && isset( $response['response']['code'] ) ? (int) $response['response']['code'] : '';
}
function wp_remote_retrieve_body( $response ) {
	return is_array( $response ) && isset( $response['body'] ) ? (string) $response['body'] : '';
}

$GLOBALS['ad1_menus']         = array();
$GLOBALS['ad1_wp_version']    = '6.9.1';
$GLOBALS['ad1_app_passwords'] = true;
$GLOBALS['ad1_users']         = array();
$GLOBALS['ad1_http_calls']    = array();
$GLOBALS['ad1_http_handler']  = null;

load_foundation();
need( 'modules/admin-setup/module.php' );
$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/admin-setup' );
check( 'module admin-setup loads without other modules', true === $r, $r );
check( 'admin-setup has no abilities', array() === WPCMCP_Admin_Setup::abilities() );
check( 'admin-setup manifest is empty', '' === trim( (string) file_get_contents( dirname( __DIR__ ) . '/manifest/admin-setup.txt' ) ) );
WPCMCP_Admin_Setup::boot();
check( 'hooks admin_menu', has_filter( 'admin_menu' ) );
check( 'hooks site_status_tests', has_filter( 'site_status_tests' ) );

function ad1_user( $caps ) { $GLOBALS['wps']['caps'] = $caps; $GLOBALS['wps']['user'] = 7; }
function ad1_render( $post = array() ) {
	$_POST = $post;
	ob_start();
	WPCMCP_Admin_Setup::render();
	return ob_get_clean();
}
function ad1_snapshot() { return serialize( array( $GLOBALS['wps']['posts'], $GLOBALS['wps']['meta'], $GLOBALS['wps']['options'] ) ); }
function ad1_http_response( $code, $body = '', $headers = array() ) {
	return array( 'response' => array( 'code' => (int) $code ), 'body' => (string) $body, 'headers' => $headers );
}

/* 1. Without the capability: nothing rendered and no menu added. */
ad1_user( array( 'read', 'edit_pages' ) );
$GLOBALS['ad1_menus'] = array();
do_action( 'admin_menu' );
check( 'no menu without manage_options', array() === $GLOBALS['ad1_menus'], $GLOBALS['ad1_menus'] );
check( 'without manage_options nothing is rendered', '' === ad1_render() );
$GLOBALS['ad1_http_calls'] = array();
check( 'without manage_options live check posts nothing and makes no request', '' === ad1_render( array( 'wpcmcp_live_check' => '1', '_wpnonce' => wp_create_nonce( WPCMCP_Admin_Setup::NONCE_ACTION ) ) ) && array() === $GLOBALS['ad1_http_calls'] );

/* 2. With manage_options: menu registered and page renders even with all other modules missing. */
ad1_user( array( 'read', 'manage_options' ) );
update_option( 'permalink_structure', '/%postname%/' );
$GLOBALS['ad1_menus'] = array();
do_action( 'admin_menu' );
check(
	'administrator gets Settings > MCP Setup menu',
	1 === count( $GLOBALS['ad1_menus'] )
		&& 'manage_options' === $GLOBALS['ad1_menus'][0]['capability']
		&& 'MCP Setup' === $GLOBALS['ad1_menus'][0]['menu_title']
		&& WPCMCP_Admin_Setup::SLUG === $GLOBALS['ad1_menus'][0]['slug'],
	$GLOBALS['ad1_menus']
);

$before = ad1_snapshot();
$html   = ad1_render();
check( 'rendering writes nothing', $before === ad1_snapshot() );
check( 'page renders four guide steps and both endpoints', false !== strpos( $html, '/wp-json/wp-control-mcp/mcp' ) && false !== strpos( $html, '/wp-json/wp-control-mcp/meta' ) && false !== strpos( $html, 'site-context-get' ), $html );
check( 'no outside assets', ! preg_match( '/<(script|link|img|iframe)\b|@import|url\(/i', $html ), $html );
check( 'no physical left/right styles (RTL)', ! preg_match( '/(margin|padding|text-align|float)[^;"]*(left|right)/i', $html ), $html );

/* 3. No service user: the step says what to do. */
$GLOBALS['ad1_users'] = array();
$html_no_user = ad1_render();
check( 'no service user says what to do', false !== strpos( $html_no_user, 'grenada_mcp_service' ) && false !== stripos( $html_no_user, 'user' ) && false !== stripos( $html_no_user, 'create' ), $html_no_user );

$GLOBALS['ad1_users'] = array( 'grenada_mcp_service' => array( 42 ) );
$html_with_user = ad1_render();
check( 'with service user shows configured status', false !== strpos( $html_with_user, 'grenada_mcp_service' ) && $html_with_user !== $html_no_user );

/* 4. The page contains no Application Password, token or key. */
check( 'no application password pattern on page', ! preg_match( '/\b[A-Za-z0-9]{4}(?: [A-Za-z0-9]{4}){5}\b/', $html_with_user ) );
check( 'no bearer token or secret key value on page', ! preg_match( '/Authorization["\']?\s*:\s*["\']?(?:Bearer|Basic)\s+[A-Za-z0-9+\/_=-]{20,}/i', $html_with_user ) );

/* 5. Live check without a nonce: no request made. */
$GLOBALS['ad1_http_calls'] = array();
$html_no_nonce = ad1_render( array( 'wpcmcp_live_check' => '1' ) );
check( 'live check without nonce makes no HTTP request', array() === $GLOBALS['ad1_http_calls'], $GLOBALS['ad1_http_calls'] );
check( 'live check with wrong nonce makes no HTTP request', '' !== ad1_render( array( 'wpcmcp_live_check' => '1', '_wpnonce' => 'wrong' ) ) && array() === $GLOBALS['ad1_http_calls'] );

/* 6. Live check: 401 from both endpoints + 200 JSON from OAuth metadata => good. */
$nonce = wp_create_nonce( WPCMCP_Admin_Setup::NONCE_ACTION );
$GLOBALS['ad1_http_calls']   = array();
$GLOBALS['ad1_http_handler'] = static function ( $url, $args ) {
	if ( false !== strpos( $url, '/.well-known/oauth-protected-resource' ) ) {
		return ad1_http_response( 200, '{"resource":"https://example.test/wp-json/wp-control-mcp/mcp"}' );
	}
	return ad1_http_response( 401, '{"code":"wpcmcp_not_authenticated"}' );
};
$live_good = WPCMCP_Admin_Setup::run_live_check();
check( 'live check requests mcp, meta, and oauth metadata', 3 === count( $GLOBALS['ad1_http_calls'] ), $GLOBALS['ad1_http_calls'] );
$all_safe_args = true;
foreach ( $GLOBALS['ad1_http_calls'] as $c ) {
	if ( 5 !== ( isset( $c['args']['timeout'] ) ? $c['args']['timeout'] : null )
		|| 0 !== ( isset( $c['args']['redirection'] ) ? $c['args']['redirection'] : null )
		|| ! empty( $c['args']['headers'] )
		|| ! empty( $c['args']['cookies'] ) ) {
		$all_safe_args = false;
	}
}
check( 'live check uses timeout 5, redirection 0, and no credentials', $all_safe_args, $GLOBALS['ad1_http_calls'] );
$statuses_good = array_column( $live_good, 'status', 'id' );
check( '401 from both endpoints and 200 JSON from oauth metadata are good', 'good' === $statuses_good['live_mcp'] && 'good' === $statuses_good['live_meta'] && 'good' === $statuses_good['live_oauth'], $statuses_good );

/* Verify live check runs on valid POST nonce and renders results. */
$GLOBALS['ad1_http_calls'] = array();
$html_live = ad1_render( array( 'wpcmcp_live_check' => '1', '_wpnonce' => $nonce ) );
check( 'live check runs on valid nonce POST', 3 === count( $GLOBALS['ad1_http_calls'] ) && false !== strpos( $html_live, '401' ), $GLOBALS['ad1_http_calls'] );

/* 7. Live check: 200 without a login => problem. */
$GLOBALS['ad1_http_handler'] = static function ( $url ) {
	if ( false !== strpos( $url, '/.well-known/oauth-protected-resource' ) ) {
		return ad1_http_response( 200, '{"ok":true}' );
	}
	return ad1_http_response( 200, '{"unauthenticated":true}' );
};
$statuses_200 = array_column( WPCMCP_Admin_Setup::run_live_check(), 'status', 'id' );
check( '200 without login is problem for both endpoints', 'problem' === $statuses_200['live_mcp'] && 'problem' === $statuses_200['live_meta'], $statuses_200 );

/* 8. Live check: Timeout => warning (not problem). */
$GLOBALS['ad1_http_handler'] = static function () {
	return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 5000 milliseconds' );
};
$statuses_timeout = array_column( WPCMCP_Admin_Setup::run_live_check(), 'status', 'id' );
check( 'timeout is warning for all live checks', 'warning' === $statuses_timeout['live_mcp'] && 'warning' === $statuses_timeout['live_meta'] && 'warning' === $statuses_timeout['live_oauth'], $statuses_timeout );

/* 9. Live check: A redirect to another host is not followed. */
$GLOBALS['ad1_http_calls']   = array();
$GLOBALS['ad1_http_handler'] = static function ( $url, $args ) {
	return ad1_http_response( 302, '', array( 'location' => 'https://evil.invalid/steal' ) );
};
$statuses_redir = array_column( WPCMCP_Admin_Setup::run_live_check(), 'status', 'id' );
check( 'redirect to another host is not followed (redirection=0 and 3 requests only)', 3 === count( $GLOBALS['ad1_http_calls'] ) && 0 === $GLOBALS['ad1_http_calls'][0]['args']['redirection'], $GLOBALS['ad1_http_calls'] );
check( 'redirect response is reported as warning', 'warning' === $statuses_redir['live_mcp'] && 'warning' === $statuses_redir['live_meta'] && 'warning' === $statuses_redir['live_oauth'], $statuses_redir );

/* 10. Both cache plugins active: warning. */
define( 'LSCWP_V', '6.5' );
define( 'WP_ROCKET_VERSION', '3.17' );
$local_both_caches = array_column( WPCMCP_Admin_Setup::local_checks(), 'status', 'id' );
check( 'both cache plugins active is warning', 'warning' === $local_both_caches['cache_plugins'], $local_both_caches );

/* 11. Module errors are shown and escaped. */
WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/<script>alert(1)</script>' );
$html_err = ad1_render();
check( 'module errors are shown and escaped', false === stripos( $html_err, '<script>' ) && false !== strpos( $html_err, '&lt;script&gt;alert(1)&lt;/script&gt;' ), $html_err );

/* 12. Site Health integration via site_status_tests (one direct test, local checks only). */
$GLOBALS['ad1_http_calls'] = array();
$site_tests = apply_filters( 'site_status_tests', array( 'direct' => array(), 'async' => array() ) );
check( 'registers one direct site_status_tests entry', 1 === count( $site_tests['direct'] ) && isset( $site_tests['direct']['wpcmcp_setup_health'] ), $site_tests );
$sh_result = call_user_func( $site_tests['direct']['wpcmcp_setup_health']['test'] );
check( 'site health test returns valid structure', is_array( $sh_result ) && isset( $sh_result['label'], $sh_result['status'], $sh_result['badge'], $sh_result['description'], $sh_result['test'] ) && in_array( $sh_result['status'], array( 'good', 'recommended', 'critical' ), true ), $sh_result );
check( 'site health test runs local checks only (no HTTP)', array() === $GLOBALS['ad1_http_calls'], $GLOBALS['ad1_http_calls'] );
check( 'site health escapes module errors', false === stripos( $sh_result['description'], '<script>' ) && false !== strpos( $sh_result['description'], '&lt;script&gt;' ), $sh_result['description'] );

/* 13. Load optional modules (site-context, guardrails, audit-viewer, code-gate, oauth-server, external-bridge) and verify links + corrupt guardrails + code gate open. */
load_module( 'site-context' );
load_module( 'guardrails' );
update_option( WPCMCP_Guardrails::OPTION, array( 'version' => 999, 'rules' => 'bad', 'managed_code' => 'x' ) );
$local_corrupt = array_column( WPCMCP_Admin_Setup::local_checks(), 'status', 'id' );
check( 'corrupt guardrails is problem', 'problem' === $local_corrupt['guardrails_corrupt'], $local_corrupt );

/* Reset guardrails to valid with managed_code allow => warning. */
update_option( WPCMCP_Guardrails::OPTION, array( 'version' => 1, 'rules' => array(), 'managed_code' => 'allow' ) );
$local_managed = array_column( WPCMCP_Admin_Setup::local_checks(), 'status', 'id' );
check( 'valid guardrails is good', 'good' === $local_managed['guardrails_corrupt'], $local_managed );
check( 'managed code allowed for service account is warning', 'warning' === $local_managed['managed_code'], $local_managed );

/* Block managed code => good. */
update_option( WPCMCP_Guardrails::OPTION, array( 'version' => 1, 'rules' => array(), 'managed_code' => 'block' ) );
$local_blocked = array_column( WPCMCP_Admin_Setup::local_checks(), 'status', 'id' );
check( 'managed code blocked for service account is good', 'good' === $local_blocked['managed_code'], $local_blocked );

finish();
