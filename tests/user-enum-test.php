<?php
/**
 * Stub-based tests for security-restrict-user-enumeration. No WordPress needed.
 * Run: php tests/user-enum-test.php
 */
error_reporting( E_ALL );
define( 'ABSPATH', __DIR__ );

$t = array( 'options' => array(), 'hooks' => array(), 'posts' => array(), 'meta' => array(), 'abilities' => array(), 'user' => 0, 'caps' => array(), 'query' => array(), 'status' => 200, 'drop_write' => false, 'fail_insert' => false );

class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code, $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}
class Fake_Request { private $route; public function __construct( $route ) { $this->route = $route; } public function get_route() { return $this->route; } }
class Fake_Query { public $is_404 = false; public function set_404() { $this->is_404 = true; } }
class Fake_Role {
	public $caps = array();
	public function has_cap( $cap ) { return ! empty( $this->caps[ $cap ] ); }
	public function add_cap( $cap, $grant = true ) { $this->caps[ $cap ] = $grant; }
}

function is_wp_error( $v ) { return $v instanceof WP_Error; }
function __( $s ) { return $s; }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $s ) { return trim( (string) $s ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function rest_sanitize_boolean( $v ) { return is_string( $v ) && in_array( strtolower( $v ), array( 'false', '0' ), true ) ? false : (bool) $v; }
function wp_json_encode( $v, $flags = 0 ) { return json_encode( $v, $flags ); }
function wp_generate_uuid4() { return 'uuid-' . count( $GLOBALS['t']['posts'] ); }
function get_current_user_id() { return $GLOBALS['t']['user']; }
function is_user_logged_in() { return $GLOBALS['t']['user'] > 0; }
function current_user_can( $cap ) { return in_array( $cap, $GLOBALS['t']['caps'], true ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['t']['options'] ) ? $GLOBALS['t']['options'][ $k ] : $d; }
function update_option( $k, $v ) { if ( $GLOBALS['t']['drop_write'] ) { return false; } $GLOBALS['t']['options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['t']['options'][ $k ] ); return true; }
function add_filter( $h, $cb, $p = 10 ) { $GLOBALS['t']['hooks'][ $h ][] = array( $p, $cb ); }
function add_action( $h, $cb, $p = 10 ) { add_filter( $h, $cb, $p ); }
function has_filter( $h, $cb ) { foreach ( $GLOBALS['t']['hooks'][ $h ] ?? array() as $e ) { if ( $e[1] === $cb ) { return $e[0]; } } return false; }
function has_action( $h, $cb ) { return has_filter( $h, $cb ); }
function apply_filters( $h, $value, ...$args ) {
	$entries = $GLOBALS['t']['hooks'][ $h ] ?? array();
	usort( $entries, static function ( $a, $b ) { return $a[0] <=> $b[0]; } );
	foreach ( $entries as $e ) { $value = call_user_func( $e[1], $value, ...$args ); }
	return $value;
}
function wp_slash( $v ) { return is_string( $v ) ? addslashes( $v ) : $v; }
function wp_insert_post( $p ) {
	/* Core removes the slashes from what it is given. */
	if ( isset( $p['post_content'] ) ) { $p['post_content'] = stripslashes( $p['post_content'] ); }
	if ( $GLOBALS['t']['fail_insert'] && 'wpcmcp_code_cp' === $p['post_type'] ) { return new WP_Error( 'insert_failed', 'x' ); }
	$id = count( $GLOBALS['t']['posts'] ) + 1; $GLOBALS['t']['posts'][ $id ] = (object) ( $p + array( 'ID' => $id ) ); return $id;
}
function get_post( $id ) { return $GLOBALS['t']['posts'][ $id ] ?? null; }
function update_post_meta( $id, $k, $v ) { $GLOBALS['t']['meta'][ $id ][ $k ] = $v; }
function get_post_meta( $id, $k ) { return $GLOBALS['t']['meta'][ $id ][ $k ] ?? ''; }
function get_query_var( $k ) { return $GLOBALS['t']['query'][ $k ] ?? ''; }
function status_header( $c ) { $GLOBALS['t']['status'] = $c; }
function nocache_headers() {}
function get_role( $r ) { return $GLOBALS['t']['role'] ?? null; }
function add_role( $r, $label, $caps ) { $GLOBALS['t']['role'] = new Fake_Role(); $GLOBALS['t']['role']->caps = $caps; }
function wp_register_ability( $name, $args ) { $GLOBALS['t']['abilities'][ $name ] = $args; }

$inc = dirname( __DIR__ ) . '/wp-control-mcp/includes/class-wpcmcp-';
foreach ( glob( $inc . '*.php' ) as $file ) { require_once $file; }

$passed = 0; $failed = 0;
function check( $label, $ok ) { global $passed, $failed; if ( $ok ) { $passed++; } else { $failed++; echo "FAIL: $label\n"; } }
function code( $v ) { return is_wp_error( $v ) ? $v->get_error_code() : ''; }
function run( $input ) { return WPCMCP_User_Enum_Abilities::restrict_user_enumeration( $input ); }
function rest( $route, $response = null ) { return apply_filters( 'rest_request_before_callbacks', $response, array(), new Fake_Request( $route ) ); }
function audits() {
	$out = array();
	foreach ( $GLOBALS['t']['posts'] as $p ) { if ( 'wpcmcp_audit' === $p->post_type ) { $out[] = json_decode( $p->post_content, true ); } }
	return $out;
}
function sitemap_status( $name ) {
	global $t, $wp_query; $wp_query = new Fake_Query(); $t['query'] = array( 'sitemap' => $name ); $t['status'] = 200;
	apply_filters( 'template_redirect', null ); return array( $t['status'], $wp_query->is_404 );
}
$never = WPCMCP_User_Enum_Guard::NEVER_MODIFIED;
$opt   = WPCMCP_User_Enum_Guard::OPTION;

// Registration, through the real registration and boot code.
WPCMCP_Plugin::instance()->boot();
check( 'boot attaches the guard', WPCMCP_User_Enum_Guard::hooks_active() );
WPCMCP_Abilities::register_abilities();
WPCMCP_SEO_Abilities::register_abilities(); // Hooked separately in wp-control-mcp.php.
$ability = $t['abilities'][ WPCMCP_User_Enum_Abilities::NAME ] ?? null;
check( 'ability registered', is_array( $ability ) );
check( 'ability name is valid', 1 === preg_match( '#^[a-z0-9-]+/[a-z0-9-]+$#', WPCMCP_User_Enum_Abilities::NAME ) );
check( 'tool list matches registered abilities', ! array_diff( WPCMCP_Abilities::tool_names(), array_keys( $t['abilities'] ) ) && ! array_diff( array_keys( $t['abilities'] ), WPCMCP_Abilities::tool_names() ) );
check( 'callback is callable', is_callable( $ability['execute_callback'] ) );
check( 'annotated as a write', false === $ability['meta']['annotations']['readonly'] );
$t['caps'] = array( 'edit_pages' );
check( 'edit_pages alone is refused', false === $ability['permission_callback']() );
$t['caps'] = array( 'wpcmcp_manage_security' );
check( 'wpcmcp_manage_security is allowed', true === $ability['permission_callback']() );
WPCMCP_Roles::ensure_role();
check( 'service role gets the capability', $t['role']->has_cap( 'wpcmcp_manage_security' ) );

// Off by default.
check( 'default: anonymous REST untouched', null === rest( '/wp/v2/users' ) );
check( 'default: sitemap provider kept', 'P' === apply_filters( 'wp_sitemaps_add_provider', 'P', 'users' ) );
check( 'default: sitemap not 404', array( 200, false ) === sitemap_status( 'users' ) );

// Write guards.
$t['user'] = 7;
$dry = run( array( 'dry_run' => true ) );
check( 'dry_run returns the version', $never === $dry['modified_gmt'] && false === $dry['enabled'] && false === $dry['applied'] );
check( 'dry_run writes nothing', array() === $t['options'] && array() === $t['posts'] );
check( 'missing confirm refused', 'wpcmcp_confirmation_required' === code( run( array( 'expected_modified_gmt' => $never ) ) ) );
check( 'confirm=false refused', 'wpcmcp_confirmation_required' === code( run( array( 'confirm' => false, 'expected_modified_gmt' => $never ) ) ) );
check( 'confirm="false" refused', 'wpcmcp_confirmation_required' === code( run( array( 'confirm' => 'false', 'expected_modified_gmt' => $never ) ) ) );
check( 'missing version refused', 'wpcmcp_version_required' === code( run( array( 'confirm' => true ) ) ) );
$stale = run( array( 'confirm' => true, 'expected_modified_gmt' => '2020-01-01 00:00:00' ) );
check( 'stale version refused with 409', 'wpcmcp_edit_conflict' === code( $stale ) && 409 === $stale->get_error_data()['status'] && $never === $stale->get_error_data()['current_modified_gmt'] );
check( 'refusals write nothing', array() === $t['options'] && array() === $t['posts'] );

// Enable.
$on = run( array( 'confirm' => true, 'expected_modified_gmt' => $never ) );
check( 'enable applied', ! is_wp_error( $on ) && $on['enabled'] && $on['applied'] && ! $on['previously_enabled'] );
check( 'enable changes the version', $never !== $on['modified_gmt'] );
$schema = WPCMCP_User_Enum_Abilities::output_schema();
check( 'output keys match the schema', array_keys( $schema['properties'] ) === array_keys( $on ) && $schema['required'] === array_keys( $on ) );
check( 'checkpoint holds the previous state', '{"exists":false,"value":null}' === WPCMCP_Code_Checkpoint::load( $on['checkpoint_id'], 'setting', $opt ) );
$log = audits();
check( 'success audited with checkpoint', 1 === count( $log ) && 'success' === $log[0]['status'] && $on['checkpoint_id'] === $log[0]['checkpoint_id'] && 7 === $log[0]['actor_user_id'] && $log[0]['before_hash'] !== $log[0]['after_hash'] );

// Anonymous requests blocked.
$t['user'] = 0;
foreach ( array( '/wp/v2/users', '/wp/v2/users/1', '/wp/v2/users/me', '/WP/V2/Users', '/wp/v2/users/', "/wp/v2/users\n", '/wp/v2/users/1/application-passwords' ) as $route ) {
	$r = rest( $route );
	check( 'anonymous blocked: ' . json_encode( $route ), 'wpcmcp_user_enumeration_restricted' === code( $r ) && 401 === $r->get_error_data()['status'] );
}
foreach ( array( '/wp/v2/posts', '/wp/v2/users-extra', '/wp/v2/pages/1', '/other/v1/wp/v2/users', '/' ) as $route ) { check( "anonymous allowed: $route", null === rest( $route ) ); }
check( 'earlier error preserved', 'earlier' === code( rest( '/wp/v2/users', new WP_Error( 'earlier' ) ) ) );
check( 'users sitemap removed', false === apply_filters( 'wp_sitemaps_add_provider', 'P', 'users' ) );
check( 'posts sitemap kept', 'P' === apply_filters( 'wp_sitemaps_add_provider', 'P', 'posts' ) );
check( 'users sitemap URL is 404', array( 404, true ) === sitemap_status( 'users' ) );
check( 'other sitemap URLs unaffected', array( 200, false ) === sitemap_status( 'posts' ) && array( 200, false ) === sitemap_status( 'index' ) && array( 200, false ) === sitemap_status( '' ) );

// Logged-in requests, including those the block editor makes, reach core unchanged.
$t['user'] = 7;
foreach ( array( '/wp/v2/users', '/wp/v2/users/me', '/wp/v2/users/7' ) as $route ) { check( "logged in allowed: $route", null === rest( $route ) ); }

check( 'logged in: users sitemap provider kept', 'P' === apply_filters( 'wp_sitemaps_add_provider', 'P', 'users' ) );
check( 'logged in: users sitemap URL not 404', array( 200, false ) === sitemap_status( 'users' ) );

// No-op, then a disable in the same second.
$count = count( $t['posts'] );
$noop  = run( array( 'confirm' => true, 'expected_modified_gmt' => $on['modified_gmt'] ) );
check( 'no-op keeps version, makes no checkpoint, is audited', false === $noop['applied'] && $on['modified_gmt'] === $noop['modified_gmt'] && 0 === $noop['checkpoint_id'] && $count + 1 === count( $t['posts'] ) );
$off = run( array( 'enabled' => false, 'confirm' => true, 'expected_modified_gmt' => $on['modified_gmt'] ) );
check( 'disable applied with a later version', $off['applied'] && ! $off['enabled'] && $off['modified_gmt'] > $on['modified_gmt'] );
$t['user'] = 0;
check( 'disable restores defaults', null === rest( '/wp/v2/users' ) && 'P' === apply_filters( 'wp_sitemaps_add_provider', 'P', 'users' ) && array( 200, false ) === sitemap_status( 'users' ) );
$t['user'] = 7;

// Failure paths.
$saved = $t['options'];
$t['fail_insert'] = true;
$r = run( array( 'confirm' => true, 'expected_modified_gmt' => $off['modified_gmt'] ) );
$log = audits();
check( 'checkpoint failure stops the write and is audited', 'insert_failed' === code( $r ) && $saved === $t['options'] && 'failed' === end( $log )['status'] );
$t['fail_insert'] = false;
$t['drop_write']  = true;
$r = run( array( 'confirm' => true, 'expected_modified_gmt' => $off['modified_gmt'] ) );
check( 'dropped write reported', 'wpcmcp_verification_failed' === code( $r ) && $saved === $t['options'] );
$t['drop_write'] = false;
$hooks = $t['hooks'];
unset( $t['hooks']['wp_sitemaps_add_provider'] );
$r = run( array( 'confirm' => true, 'expected_modified_gmt' => $off['modified_gmt'] ) );
$log = audits();
check( 'missing hook rolls back an existing option', 'wpcmcp_verification_failed' === code( $r ) && true === $r->get_error_data()['rolled_back'] && $saved === $t['options'] && 'rolled_back' === end( $log )['status'] );
$t['options'] = array();
$r = run( array( 'confirm' => true, 'expected_modified_gmt' => $never ) );
check( 'missing hook rolls back to no option', true === $r->get_error_data()['rolled_back'] && array() === $t['options'] );
$t['hooks'] = $hooks;

// Warnings and corrupt data.
check( 'uncovered surfaces reported', array( 'author_archives_and_oembed_not_covered' ) === $on['warnings'] );
define( 'RANK_MATH_VERSION', '1' );
check( 'SEO plugin sitemap warning', in_array( 'seo_plugin_author_sitemap_not_covered', run( array( 'dry_run' => true ) )['warnings'], true ) );
$t['options'][ $opt ] = 'corrupt';
check( 'corrupt option reads as off', array( 'enabled' => false, 'modified_gmt' => $never ) === WPCMCP_User_Enum_Guard::state() );

echo "user-enum: $passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
