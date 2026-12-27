<?php
/**
 * GR2: wp-admin page Settings > MCP Guardrails. Every form is posted through the real admin_post hook.
 * The define line test comes last, because a constant cannot be removed again.
 */
require __DIR__ . '/../lib/harness.php';

/* What the stubs do not have. */
class T_Exit extends Exception {
	public $kind; public $value; public $status;
	public function __construct( $kind, $value, $status = 0 ) { parent::__construct( $kind ); $this->kind = $kind; $this->value = $value; $this->status = $status; }
}
function __return_true() { return true; }
function wp_die( $message = '', $title = '', $args = array() ) { throw new T_Exit( 'die', $message, isset( $args['response'] ) ? $args['response'] : 500 ); }
function wp_safe_redirect( $url ) { throw new T_Exit( 'redirect', $url ); }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg( $args, $url ) { return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function wp_create_nonce( $action ) { return 'nonce-' . $action . '-' . get_current_user_id(); }
function wp_verify_nonce( $nonce, $action ) { return wp_create_nonce( $action ) === $nonce ? 1 : false; }
function wp_nonce_field( $action, $name = '_wpnonce', $referer = true, $display = true ) {
	$html = '<input type="hidden" name="' . $name . '" value="' . wp_create_nonce( $action ) . '">';
	if ( $display ) { echo $html; }
	return $html;
}
function add_options_page( $page_title, $menu_title, $capability, $slug, $callback ) { $GLOBALS['t_menu'][] = array( $capability, $slug, $callback ); return $slug; }
const T_PASSWORD = 'كلمة "سر" \\ it\'s';
function wp_get_current_user() { return (object) array( 'ID' => get_current_user_id(), 'roles' => $GLOBALS['t_roles'], 'user_pass' => 'hash:' . T_PASSWORD ); }
function wp_check_password( $password, $hash, $user_id = '' ) { $GLOBALS['t_checks']++; return 'hash:' . $password === $hash; }
function get_user_meta( $user, $key, $single = false ) { $v = isset( $GLOBALS['t_usermeta'][ $user ][ $key ] ) ? array_values( $GLOBALS['t_usermeta'][ $user ][ $key ] ) : array(); return $single ? ( $v ? $v[0] : '' ) : $v; }
function add_user_meta( $user, $key, $value, $unique = false ) { $GLOBALS['t_usermeta'][ $user ][ $key ][] = $value; return true; }
function delete_user_meta( $user, $key, $value = '' ) {
	foreach ( isset( $GLOBALS['t_usermeta'][ $user ][ $key ] ) ? $GLOBALS['t_usermeta'][ $user ][ $key ] : array() as $i => $stored ) {
		if ( '' === $value || $value === $stored ) { unset( $GLOBALS['t_usermeta'][ $user ][ $key ][ $i ] ); }
	}
	return true;
}

// The harness boots only what is loaded first, and the manifest check sees every loaded module.
load_module( 'guardrails-admin' );
manifest_check( 'guardrails-admin' );
load_module( 'guardrails' );

$G = 'WPCMCP_Guardrails';
$A = 'WPCMCP_Guardrails_Admin';

function t_reset() {
	wps_reset();
	$GLOBALS['t_menu'] = array(); $GLOBALS['t_usermeta'] = array(); $GLOBALS['t_roles'] = array( 'administrator' ); $GLOBALS['t_checks'] = 0;
	register_post_type( 'post' ); register_post_type( 'page' ); register_post_type( 'revision' );
}
function t_stored() { return get_option( 'wpcmcp_guardrails', null ); }
function t_types() { $o = t_stored(); return array_map( static function ( $r ) { return $r['type']; }, $o ? $o['rules'] : array() ); }
function t_render( array $get = array() ) { $_GET = $get; ob_start(); WPCMCP_Guardrails_Admin::render(); return ob_get_clean(); }
/** The hidden state hash of the page as it is now. */
function t_state() { return preg_match( '/name="state" value="([a-f0-9]{64})"/', t_render(), $m ) ? $m[1] : ''; }
/** Post a form the way a browser does: WordPress adds slashes to $_POST. Returns the result code of the redirect, or die:<status>. */
function t_post( array $fields, $state = null, $nonce = null ) {
	$fields += array( 'state' => null === $state ? t_state() : $state );
	$fields['_wpnonce'] = null === $nonce ? wp_create_nonce( 'wpcmcp_guardrails' ) : $nonce;
	$_POST = wp_slash( $fields );
	try {
		do_action( 'admin_post_wpcmcp_guardrails' );
	} catch ( T_Exit $e ) {
		if ( 'die' === $e->kind ) { return 'die:' . $e->status; }
		parse_str( (string) parse_url( $e->value, PHP_URL_QUERY ), $q );
		check( 'the redirect carries no password', false === strpos( rawurldecode( $e->value ), 'سر' ), $e->value );
		return isset( $q['wpcmcp_result'] ) ? $q['wpcmcp_result'] : '';
	}
	return 'no-response';
}
function t_add( $type, array $fields = array() ) { return t_post( array( 'op' => 'add', 'type' => $type ) + $fields ); }
function t_id( $index = 0 ) { $o = t_stored(); return $o['rules'][ $index ]['id']; }

/* Menu. */
t_reset();
do_action( 'admin_menu' );
check( 'one page under Settings with manage_options', array( 'manage_options' ) === array_column( $GLOBALS['t_menu'], 0 ), $GLOBALS['t_menu'] );
check( 'no REST route, ability or nopriv handler', empty( $GLOBALS['wps_hooks']['rest_api_init'] ) && empty( $GLOBALS['wps_hooks']['admin_post_nopriv_wpcmcp_guardrails'] ) && array() === $A::abilities() );

/* No capability or no nonce: refused, nothing stored. */
t_reset();
$state = t_state();
check( 'the page has a state hash', '' !== $state );
$GLOBALS['wps']['denied'] = array( 'manage_options' );
check( 'no capability: add refused', 'die:403' === t_post( array( 'op' => 'add', 'type' => 'front_page' ), $state ) );
check( 'no capability: managed refused', 'die:403' === t_post( array( 'op' => 'managed', 'value' => 'block' ), $state ) );
check( 'no capability: page is empty', '' === t_render() );
$GLOBALS['wps']['denied'] = array();
check( 'no nonce: refused', 'die:403' === t_post( array( 'op' => 'add', 'type' => 'front_page' ), $state, '' ) );
check( 'wrong nonce: refused', 'die:403' === t_post( array( 'op' => 'add', 'type' => 'front_page' ), $state, 'nonce-other-7' ) );
check( 'refusals stored nothing', null === t_stored(), t_stored() );
$_POST = array( 'op' => array( 'add' ), '_wpnonce' => array( 'x' ) );
try { do_action( 'admin_post_wpcmcp_guardrails' ); check( 'array nonce refused', false ); } catch ( T_Exit $e ) { check( 'array nonce refused', 'die' === $e->kind && 403 === $e->status ); }

/* Adding needs no password. */
t_reset();
wps_post( 50, array( 'post_type' => 'page', 'post_title' => 'صفحة "السعر" \\ x' ) );
check( 'add post rule', 'added' === t_add( 'post', array( 'post_id' => '50', 'note' => 'ملاحظة "مهمة" \\ \'ok\'' ) ) );
check( 'note is kept exactly', 'ملاحظة "مهمة" \\ \'ok\'' === $G::rules()[0]['note'], $G::rules() );
check( 'no password was checked', 0 === $GLOBALS['t_checks'] );
$html = t_render();
check( 'post title is shown', false !== strpos( $html, esc_html( 'صفحة "السعر" \\ x' ) ), $html );
check( 'post link is shown', false !== strpos( $html, 'post.php?post=50&amp;action=edit' ) );
check( 'protect the front page', 'added' === t_post( array( 'op' => 'protect_front' ) ) );
check( 'the front page rule is stored', array( 'post', 'front_page' ) === t_types(), t_stored() );
check( 'the same rule twice is refused', 'exists' === t_post( array( 'op' => 'protect_front' ) ) && 2 === count( t_types() ) );
check( 'add post type rule', 'added' === t_add( 'post_type', array( 'post_type' => 'page' ) ) );
check( 'add area rule', 'added' === t_add( 'area', array( 'area' => 'kit' ) ) );

/* The ability list holds registered writes only. */
t_reset();
// The harness does not boot the guardrails here, so their first layer is added by hand.
add_filter( 'wp_register_ability_args', array( $G, 'filter_ability_args' ), PHP_INT_MAX, 2 );
foreach ( array( WPT_PREFIX . 'demo-write' => false, WPT_PREFIX . 'demo-unknown' => true, 'acme/do-thing' => false, 'core/get-site-info' => true, 'woocommerce/products-query' => true, 'woocommerce/product-update' => false ) as $name => $readonly ) {
	wp_register_ability( $name, array( 'label' => 'x', 'description' => 'x', 'category' => 'x', 'input_schema' => array( 'type' => 'object' ), 'execute_callback' => '__return_true', 'permission_callback' => '__return_true', 'meta' => array( 'annotations' => array( 'readonly' => $readonly ) ) ) );
}
wp_register_ability( 'acme/write-two', array( 'label' => 'x', 'description' => 'x', 'category' => 'x', 'input_schema' => array( 'type' => 'object' ), 'execute_callback' => '__return_true', 'permission_callback' => '__return_true' ) );
$html = t_render();
check( 'a registered write is offered', false !== strpos( $html, '<option value="acme/write-two">' ), $html );
check( 'a read is not offered', false === strpos( $html, 'value="' . WPT_PREFIX . 'guardrail-list"' ) && false === strpos( $html, 'value="core/get-site-info"' ) );
check( 'a bridged read is not offered, a bridged write is', false === strpos( $html, 'value="woocommerce/products-query"' ) && false !== strpos( $html, 'value="woocommerce/product-update"' ) );
check( 'a bridged read cannot be posted', 'invalid' === t_add( 'ability', array( 'ability' => 'woocommerce/products-query' ) ) && null === t_stored() );
// The guardrails trust a readonly annotation only from a known tool, so a rule on this one does refuse calls.
check( 'an unknown tool that calls itself a read is offered', false !== strpos( $html, 'value="' . WPT_PREFIX . 'demo-unknown"' ) );
// Every offered name is one that a rule really refuses, and every other name is one that it does not.
foreach ( wp_get_abilities() as $ability ) {
	$name = $ability->get_name();
	update_option( 'wpcmcp_guardrails', array( 'version' => 1, 'rules' => array( array( 'id' => 'r', 'type' => 'ability', 'value' => $name, 'note' => '' ) ), 'managed_code' => 'allow' ) );
	$run = $ability->execute( array() );
	$refused = is_wp_error( $run ) && 'wpcmcp_guardrail_blocked' === $run->get_error_code();
	check( "the list agrees with the guardrails: $name", $refused === ( false !== strpos( $html, '<option value="' . $name . '">' ) ), $run );
}
delete_option( 'wpcmcp_guardrails' );
check( 'add a registered write', 'added' === t_add( 'ability', array( 'ability' => 'acme/write-two' ) ) && 'acme/write-two' === $G::rules()[0]['value'], t_stored() );

/* Bad values are refused. */
t_reset();
wps_post( 60 );
wps_post( 61, array( 'post_type' => 'revision', 'post_parent' => 60 ) );
foreach ( array(
	'missing post'        => array( 'post', array( 'post_id' => '999' ) ),
	'revision'            => array( 'post', array( 'post_id' => '61' ) ),
	'post zero'           => array( 'post', array( 'post_id' => '0' ) ),
	'post text'           => array( 'post', array( 'post_id' => '60abc' ) ),
	'post array'          => array( 'post', array( 'post_id' => array( '60' ) ) ),
	'unknown post type'   => array( 'post_type', array( 'post_type' => 'nothing' ) ),
	'unknown area'        => array( 'area', array( 'area' => 'themes' ) ),
	'unknown ability'     => array( 'ability', array( 'ability' => 'acme/unknown' ) ),
	'unknown type'        => array( 'everything', array() ),
	'note too long'       => array( 'front_page', array( 'note' => str_repeat( 'م', 201 ) ) ),
	'note not UTF-8'      => array( 'front_page', array( 'note' => "\xff" ) ),
) as $label => $case ) {
	check( "$label is refused", 'invalid' === t_add( $case[0], $case[1] ) );
}
check( 'nothing was stored', null === t_stored(), t_stored() );
check( 'a note of 200 Arabic characters is kept', 'added' === t_add( 'front_page', array( 'note' => str_repeat( 'م', 200 ) ) ) );

/* Note with HTML: escaped. */
t_reset();
update_option( 'wpcmcp_guardrails', array( 'version' => 1, 'managed_code' => 'allow', 'rules' => array( array( 'id' => 'r1', 'type' => 'front_page', 'value' => null, 'note' => '<script>alert(1)</script>"><img src=x> & \'q\'' ) ) ) );
$html = t_render();
check( 'no raw HTML from a note', false === strpos( $html, '<script>' ) && false === strpos( $html, '<img' ) && false === strpos( $html, '"><img' ), $html );
check( 'the note is escaped', false !== strpos( $html, esc_html( $G::rules()[0]['note'] ) ), $html );
t_reset();
wps_post( 62, array( 'post_title' => '<b>bold</b>' ) );
t_add( 'post', array( 'post_id' => '62' ) );
check( 'no raw HTML from a title', false === strpos( t_render(), '<b>bold</b>' ) );
check( 'limits of GR1 are shown', false !== strpos( t_render(), esc_html( $G::guardrail_list()['limits'][1] ) ) );
check( 'a result code from the address is not echoed', false === strpos( t_render( array( 'wpcmcp_result' => '<script>x</script>' ) ), '<script>x' ) );

/* Removing a rule needs the password. */
t_reset();
t_add( 'front_page' );
$id = t_id();
check( 'remove without a password is refused', 'password' === t_post( array( 'op' => 'remove', 'rule_id' => $id ) ) );
check( 'remove with a wrong password is refused', 'password' === t_post( array( 'op' => 'remove', 'rule_id' => $id, 'password' => 'wrong' ) ) );
check( 'the rule stays', array( 'front_page' ) === t_types() );
check( 'remove an unknown rule', 'missing' === t_post( array( 'op' => 'remove', 'rule_id' => 'nothing', 'password' => T_PASSWORD ) ) );
check( 'the right password removes it, with slashes handled', 'removed' === t_post( array( 'op' => 'remove', 'rule_id' => $id, 'password' => T_PASSWORD ) ) && array() === t_types(), t_stored() );

/* Five wrong tries in 15 minutes per user. */
t_reset();
t_add( 'front_page' );
$id = t_id();
for ( $i = 1; $i <= 5; $i++ ) {
	check( "wrong try $i", 'password' === t_post( array( 'op' => 'remove', 'rule_id' => $id, 'password' => 'guess-' . $i ) ) );
}
$before = $GLOBALS['t_checks'];
check( 'the sixth try is refused', 'locked_out' === t_post( array( 'op' => 'remove', 'rule_id' => $id, 'password' => T_PASSWORD ) ) );
check( 'the password was not even compared', $before === $GLOBALS['t_checks'] );
check( 'it also stops allowing managed code', 'locked_out' === t_post( array( 'op' => 'managed', 'value' => 'allow', 'password' => T_PASSWORD ) ) );
check( 'the rule stays after the lockout', array( 'front_page' ) === t_types() );
check( 'adding still works during a lockout', 'added' === t_add( 'area', array( 'area' => 'menus' ) ) );
$GLOBALS['wps']['user'] = 8;
check( 'another user is not locked', 'password' === t_post( array( 'op' => 'remove', 'rule_id' => $id, 'password' => 'x' ) ) );
$GLOBALS['wps']['user'] = 7;
$age = static function ( $seconds ) {
	foreach ( $GLOBALS['t_usermeta'][7] as &$rows ) { foreach ( $rows as &$row ) { list( $time, $nonce ) = explode( ':', $row, 2 ); $row = ( (int) $time - $seconds ) . ':' . $nonce; } }
};
$age( 14 * 60 );
check( 'still locked after 14 minutes', 'locked_out' === t_post( array( 'op' => 'remove', 'rule_id' => $id, 'password' => T_PASSWORD ) ) );
$age( 2 * 60 );
check( 'open again after 15 minutes', 'removed' === t_post( array( 'op' => 'remove', 'rule_id' => $id, 'password' => T_PASSWORD ) ), t_stored() );
check( 'a good try does not erase the count of wrong ones', 'removed' === t_post( array( 'op' => 'remove', 'rule_id' => t_id(), 'password' => T_PASSWORD ) ) );
$dump = json_encode( array( audits(), $GLOBALS['t_usermeta'], $GLOBALS['wps']['options'] ), JSON_UNESCAPED_UNICODE );
check( 'no password in the audit log or any storage', false === strpos( $dump, 'guess-' ) && false === strpos( $dump, 'سر' ) );
check( 'refused passwords are audited', false !== strpos( $dump, 'wpcmcp_guardrails_password' ) );
check( 'the page never echoes a password', false === strpos( t_render(), 'سر' ) );

/* Stale form: refused, the rules stay. */
t_reset();
$old = t_state();
t_add( 'front_page' );
check( 'stale add is refused', 'stale' === t_post( array( 'op' => 'add', 'type' => 'area', 'area' => 'kit' ), $old ) && array( 'front_page' ) === t_types(), t_stored() );
check( 'stale remove is refused', 'stale' === t_post( array( 'op' => 'remove', 'rule_id' => t_id(), 'password' => T_PASSWORD ), $old ) && array( 'front_page' ) === t_types() );
check( 'stale switch is refused', 'stale' === t_post( array( 'op' => 'managed', 'value' => 'block' ), $old ) && ! $G::managed_code_blocked() );
check( 'a form without a hash is refused', 'stale' === t_post( array( 'op' => 'add', 'type' => 'area', 'area' => 'kit' ), '' ) );

/* The switch changes managed_code_blocked(). */
t_reset();
check( 'off by default', ! $G::managed_code_blocked() );
check( 'block needs no password', 'blocked' === t_post( array( 'op' => 'managed', 'value' => 'block' ) ) && $G::managed_code_blocked() && 0 === $GLOBALS['t_checks'] );
check( 'adding a rule keeps the switch', 'added' === t_add( 'front_page' ) && $G::managed_code_blocked() );
check( 'allow without a password is refused', 'password' === t_post( array( 'op' => 'managed', 'value' => 'allow' ) ) && $G::managed_code_blocked() );
check( 'allow with a wrong password is refused', 'password' === t_post( array( 'op' => 'managed', 'value' => 'allow', 'password' => 'no' ) ) && $G::managed_code_blocked() );
check( 'unknown switch value is refused', 'invalid' === t_post( array( 'op' => 'managed', 'value' => 'ALLOW', 'password' => T_PASSWORD ) ) && $G::managed_code_blocked() );
check( 'allow with the password', 'allowed' === t_post( array( 'op' => 'managed', 'value' => 'allow', 'password' => T_PASSWORD ) ) && ! $G::managed_code_blocked() );
check( 'the rules stayed', array( 'front_page' ) === t_types() );
$html = t_render();
check( 'the switch is explained', false !== strpos( $html, 'Block PHP through managed plugins for the service account' ) && false !== strpos( $html, 'code-run-php' ) );

/* Corrupt configuration: the page still opens, and the reset needs the password. */
t_reset();
update_option( 'wpcmcp_guardrails', 'broken' );
$html = t_render();
check( 'the page opens with the error and a reset form', false !== strpos( $html, 'corrupt' ) && false !== strpos( $html, 'value="reset"' ) && false !== strpos( $html, 'type="password"' ), $html );
check( 'nothing else can be changed', false === strpos( $html, 'value="add"' ) && false === strpos( $html, 'value="managed"' ) );
check( 'add is refused', 'corrupt' === t_add( 'front_page' ) && 'broken' === t_stored() );
check( 'allow is refused', 'corrupt' === t_post( array( 'op' => 'managed', 'value' => 'allow', 'password' => T_PASSWORD ) ) && 'broken' === t_stored() );
check( 'reset without a password is refused', 'password' === t_post( array( 'op' => 'reset' ) ) && 'broken' === t_stored() );
check( 'reset with a wrong password is refused', 'password' === t_post( array( 'op' => 'reset', 'password' => 'x' ) ) && 'broken' === t_stored() );
check( 'reset with the password', 'reset' === t_post( array( 'op' => 'reset', 'password' => T_PASSWORD ) ) && array() === $G::rules(), t_stored() );
check( 'a reset keeps managed code blocked', $G::managed_code_blocked() );
t_add( 'front_page' );
check( 'a reset of a healthy configuration is refused', 'not_corrupt' === t_post( array( 'op' => 'reset', 'password' => T_PASSWORD ) ) && array( 'front_page' ) === t_types() );

/* The define line, and locked rules. */
t_reset();
wps_post( 70 );
t_add( 'post', array( 'post_id' => '70', 'note' => 'ملاحظة "a" \\ \'b\' \\\\' ) );
t_add( 'front_page' );
t_add( 'area', array( 'area' => 'redirects', 'note' => 'end \\' ) );
t_post( array( 'op' => 'managed', 'value' => 'block' ) );
$facts = static function () {
	return array_map( static function ( $r ) { return array( $r['type'], $r['value'], $r['note'] ); }, WPCMCP_Guardrails::rules() );
};
$wanted = $facts();
check( 'the page shows the define line', 1 === preg_match( '#<textarea[^>]*>(.*?)</textarea>#s', t_render(), $m ) );
$line = html_entity_decode( isset( $m[1] ) ? $m[1] : '', ENT_QUOTES );
check( 'it is one define of the constant', 1 === preg_match( "/\\Adefine\\( 'WPCMCP_GUARDRAILS', '.*' \\);\\z/", $line ), $line );
eval( $line );
delete_option( 'wpcmcp_guardrails' );
check( 'the line gives the same rules when parsed', $facts() === $wanted, $facts() );
check( 'and the same switch', $G::managed_code_blocked() );

$html = t_render();
check( 'locked rules say where they come from', false !== strpos( $html, 'wp-config.php' ) );
check( 'locked rules have no controls', false === strpos( $html, 'value="remove"' ), $html );
$locked = $G::rules()[0]['id'];
check( 'a posted removal of a locked rule is ignored and reported', 'locked_rule' === t_post( array( 'op' => 'remove', 'rule_id' => $locked, 'password' => T_PASSWORD ) ) );
check( 'the locked rule is still there and nothing was stored', $facts() === $wanted && null === t_stored() );
check( 'the report is shown', false !== strpos( t_render( array( 'wpcmcp_result' => 'locked_rule' ) ), 'cannot be removed here' ) );
check( 'allowing managed code says that wp-config.php still blocks', 'still_blocked' === t_post( array( 'op' => 'managed', 'value' => 'allow', 'password' => T_PASSWORD ) ) && $G::managed_code_blocked() );
check( 'a constant block is not copied into the option', 'added' === t_add( 'area', array( 'area' => 'kit' ) ) && 'allow' === t_stored()['managed_code'], t_stored() );
check( 'locked rules are not copied into the option', array( 'area' ) === t_types(), t_stored() );

finish();
