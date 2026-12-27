<?php
/**
 * AD3: wp-admin page Settings > MCP Capabilities. Every change is posted through the real admin_post hook.
 * Task: docs/tasks/AD3.md
 */
require __DIR__ . '/../lib/harness.php';

/* What the stubs do not have. */
class T_Exit extends Exception {
	public $kind; public $value; public $status;
	public function __construct( $kind, $value, $status = 0 ) { parent::__construct( $kind ); $this->kind = $kind; $this->value = $value; $this->status = $status; }
}
function wp_die( $message = '', $title = '', $args = array() ) { throw new T_Exit( 'die', $message, isset( $args['response'] ) ? $args['response'] : 500 ); }
function wp_safe_redirect( $url ) { throw new T_Exit( 'redirect', $url ); }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg( $args, $url ) { return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . http_build_query( $args ); }
function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function wp_create_nonce( $action ) { return 'nonce-' . $action . '-' . get_current_user_id(); }
function wp_verify_nonce( $nonce, $action ) { return wp_create_nonce( $action ) === $nonce ? 1 : false; }
function wp_nonce_field( $action, $name = '_wpnonce', $referer = true, $display = true ) {
	$html = '<input type="hidden" name="' . $name . '" value="' . wp_create_nonce( $action ) . '">';
	if ( $display ) { echo $html; }
	return $html;
}
function add_options_page( $page_title, $menu_title, $capability, $slug, $callback ) { $GLOBALS['t_menu'][] = array( $capability, $slug, $callback ); return $slug; }
function wp_specialchars_decode( $s, $flags = ENT_NOQUOTES ) { return htmlspecialchars_decode( (string) $s, ENT_QUOTES ); }
function wp_strip_all_tags( $s ) { return trim( strip_tags( (string) $s ) ); }
function is_multisite() { return $GLOBALS['t_multisite']; }
function is_super_admin( $id = 0 ) { return in_array( $id ? (int) $id : get_current_user_id(), $GLOBALS['t_super'], true ); }
function is_user_member_of_blog( $user_id, $blog_id = 0 ) { return isset( $GLOBALS['t_users'][ $user_id ] ) && empty( $GLOBALS['t_users'][ $user_id ]['other_site'] ); }
function clean_user_cache( $id ) { $GLOBALS['t_cleaned'][] = (int) $id; }
function wp_cache_delete( $key, $group = '' ) { $GLOBALS['t_cache_deleted'][] = $group . ':' . $key; return true; }

/* A user like WP_User: caps holds the entries stored on the user, roles add theirs. */
final class T_User {
	public $ID; public $roles; public $caps; public $display_name; public $user_login; public $user_email; public $user_pass;
	public function __construct( $id, $row ) {
		$this->ID = $id; $this->roles = $row['roles']; $this->caps = $row['caps']; $this->display_name = $row['name'];
		$this->user_login = 'user' . $id; $this->user_email = $row['email']; $this->user_pass = 'hash:' . T_PASSWORD;
	}
	public function has_cap( $cap ) {
		if ( is_multisite() && is_super_admin( $this->ID ) ) { return true; }
		if ( array_key_exists( $cap, $this->caps ) ) { return ! empty( $this->caps[ $cap ] ); }
		foreach ( $this->roles as $role ) { $r = get_role( $role ); if ( $r && $r->has_cap( $cap ) ) { return true; } }
		return $GLOBALS['t_other_code'];
	}
	public function add_cap( $cap, $grant = true ) {
		$GLOBALS['t_writes'][] = array( 'add', $this->ID, $cap );
		if ( $GLOBALS['t_write_fails'] ) { return; }
		$this->caps[ $cap ] = $grant; $GLOBALS['t_users'][ $this->ID ]['caps'][ $cap ] = $grant;
	}
	public function remove_cap( $cap ) {
		$GLOBALS['t_writes'][] = array( 'remove', $this->ID, $cap );
		if ( $GLOBALS['t_write_fails'] ) { return; }
		unset( $this->caps[ $cap ], $GLOBALS['t_users'][ $this->ID ]['caps'][ $cap ] );
	}
}
function get_userdata( $id ) { return isset( $GLOBALS['t_users'][ $id ] ) ? new T_User( (int) $id, $GLOBALS['t_users'][ $id ] ) : false; }
function get_users( $args = array() ) {
	$out = array();
	foreach ( $GLOBALS['t_users'] as $id => $row ) {
		if ( ! empty( $row['other_site'] ) || ( isset( $args['role'] ) && ! in_array( $args['role'], $row['roles'], true ) ) ) { continue; }
		$out[] = new T_User( $id, $row );
	}
	return $out;
}
function wp_get_current_user() { return get_userdata( get_current_user_id() ); }
const T_PASSWORD = 'كلمة "سر" \\ it\'s';
function wp_check_password( $password, $hash, $user_id = '' ) {
	$GLOBALS['t_checks']++;
	if ( $GLOBALS['t_during_check'] ) { $run = $GLOBALS['t_during_check']; $GLOBALS['t_during_check'] = null; $run(); }
	return 'hash:' . $password === $hash;
}
function get_user_meta( $user, $key, $single = false ) { if ( null !== $GLOBALS['t_stale'] ) { return $GLOBALS['t_stale']; } $v = isset( $GLOBALS['t_usermeta'][ $user ][ $key ] ) ? array_values( $GLOBALS['t_usermeta'][ $user ][ $key ] ) : array(); return $single ? ( $v ? $v[0] : '' ) : $v; }
function add_user_meta( $user, $key, $value, $unique = false ) {
	$GLOBALS['t_usermeta'][ $user ][ $key ][] = $value;
	if ( $GLOBALS['t_after_add'] ) { $run = $GLOBALS['t_after_add']; $GLOBALS['t_after_add'] = null; $run( $user, $key ); }
	return true;
}
function delete_user_meta( $user, $key, $value = '' ) {
	foreach ( isset( $GLOBALS['t_usermeta'][ $user ][ $key ] ) ? $GLOBALS['t_usermeta'][ $user ][ $key ] : array() as $i => $stored ) {
		if ( '' === $value || $value === $stored ) { unset( $GLOBALS['t_usermeta'][ $user ][ $key ][ $i ] ); }
	}
	return true;
}
function wp_mail( $to, $subject, $message, $headers = '' ) {
	$GLOBALS['t_mail'][] = compact( 'to', 'subject', 'message', 'headers' );
	if ( 'throw' === $GLOBALS['t_mail_result'] ) { throw new Exception( 'smtp secret' ); }
	return $GLOBALS['t_mail_result'];
}

const T_BACKUP = 'wpcmcp_manage_backups';
const T_AUDIT  = 'wpcmcp_view_audit';
const T_NAME   = '<b>Mona</b> "M" \\ منى <script>x()</script>';

load_module( 'admin-capabilities' );
manifest_check( 'admin-capabilities' );
$A = 'WPCMCP_Admin_Capabilities';

function t_user( $roles, $caps = array(), $name = 'Someone', $email = 'a@example.test' ) { return array( 'roles' => $roles, 'caps' => $caps, 'name' => $name, 'email' => $email ); }
function t_reset() {
	wps_reset();
	$GLOBALS['wps_roles'] = array();
	add_role( 'administrator', 'Administrator', array( 'manage_options' => true ) );
	add_role( 'editor', 'Editor' );
	add_role( 'grenada_mcp_service', 'Service', array( T_AUDIT => true ) );
	add_role( 'auditor', 'Auditor', array( T_AUDIT => true ) );
	$GLOBALS['t_users'] = array(
		7  => t_user( array( 'administrator' ), array( 'administrator' => true ), 'Actor', 'actor@example.test' ),
		8  => t_user( array( 'administrator' ), array( 'administrator' => true ), T_NAME, 'mona@example.test' ),
		9  => t_user( array( 'administrator', 'grenada_mcp_service' ) ),
		10 => t_user( array( 'editor' ) ),
		11 => t_user( array( 'administrator', 'auditor' ) ),
		12 => t_user( array( 'administrator' ) ) + array( 'other_site' => true ),
		13 => t_user( array( 'grenada_mcp_service' ) ),
	);
	$GLOBALS['wps']['options']['admin_email'] = 'site@example.test';
	$GLOBALS['wps']['options']['blogname']    = 'Shop &amp; &quot;Co&quot;';
	$GLOBALS['t_menu'] = array(); $GLOBALS['t_usermeta'] = array(); $GLOBALS['t_checks'] = 0; $GLOBALS['t_writes'] = array();
	$GLOBALS['t_mail'] = array(); $GLOBALS['t_mail_result'] = true; $GLOBALS['t_multisite'] = false; $GLOBALS['t_super'] = array();
	$GLOBALS['t_cleaned'] = array(); $GLOBALS['t_cache_deleted'] = array(); $GLOBALS['t_write_fails'] = false;
	$GLOBALS['t_during_check'] = null; $GLOBALS['t_after_add'] = null;
	$GLOBALS['t_stale'] = null; $GLOBALS['t_other_code'] = false;
}
function t_render( array $get = array() ) { $_GET = $get; ob_start(); WPCMCP_Admin_Capabilities::render(); return ob_get_clean(); }
function t_fields( $op, $cap, $user, array $more = array() ) {
	return $more + array( 'op' => $op, 'capability' => $cap, 'user_id' => (string) $user, 'password' => T_PASSWORD, 'confirm' => "$op:" . ( is_string( $cap ) ? $cap : '' ) . ":$user" );
}
/** Post a form the way a browser does. Returns the result code of the redirect, or die:<status>. */
function t_post( array $fields, $nonce = null ) {
	$fields['_wpnonce'] = null === $nonce ? wp_create_nonce( 'wpcmcp_capabilities' ) : $nonce;
	$_POST = wp_slash( $fields );
	try {
		do_action( 'admin_post_wpcmcp_capabilities' );
	} catch ( T_Exit $e ) {
		if ( 'die' === $e->kind ) { return 'die:' . $e->status; }
		parse_str( (string) parse_url( $e->value, PHP_URL_QUERY ), $q );
		check( 'the redirect carries no password', false === strpos( rawurldecode( $e->value ), 'سر' ) && ! isset( $q['password'] ), $e->value );
		return isset( $q['wpcmcp_result'] ) ? $q['wpcmcp_result'] : '';
	}
	return 'no-response';
}
function t_grant( $cap, $user, array $more = array() ) { return t_post( t_fields( 'grant', $cap, $user, $more ) ); }
function t_revoke( $cap, $user, array $more = array() ) { return t_post( t_fields( 'revoke', $cap, $user, $more ) ); }
function t_has( $user, $cap ) { return ! empty( $GLOBALS['t_users'][ $user ]['caps'][ $cap ] ); }
/** Nothing was written to any user. */
function t_untouched( $label ) { check( "$label: nothing changed", array() === $GLOBALS['t_writes'] && array() === $GLOBALS['t_mail'], $GLOBALS['t_writes'] ); }
function t_changes() { return array_values( array_filter( audits(), static function ( $a ) { return in_array( $a['operation_type'], array( 'grant_capability', 'revoke_capability' ), true ) && 'denied' !== $a['status']; } ) ); }

/* Menu and surface. */
t_reset();
do_action( 'admin_menu' );
check( 'one page under Settings with manage_options', array( 'manage_options' ) === array_column( $GLOBALS['t_menu'], 0 ), $GLOBALS['t_menu'] );
check( 'no ability, no REST route, no nopriv handler', array() === $A::abilities() && empty( $GLOBALS['wps_hooks']['rest_api_init'] ) && empty( $GLOBALS['wps_hooks']['admin_post_nopriv_wpcmcp_capabilities'] ) );

/* The page. */
$html = t_render();
check( 'both capabilities are explained', false !== strpos( $html, T_BACKUP ) && false !== strpos( $html, T_AUDIT ) && false !== stripos( $html, 'password hashes' ) && false !== stripos( $html, 'personal data' ), $html );
check( 'the page says that a backup can hold wp-config.php', false !== strpos( $html, 'wp-config.php' ) );
check( 'execute code is only by WP-CLI', false !== strpos( $html, 'wpcmcp_execute_code' ) && false !== strpos( $html, 'only by WP-CLI, see the code gate' ) );
check( 'execute code has no switch', false === strpos( $html, 'value="wpcmcp_execute_code"' ) );
check( 'existing connections get it at once', false !== strpos( $html, 'Application Passwords' ) && false !== strpos( $html, 'OAuth' ) && false !== strpos( $html, 'at once' ) );
check( 'name with HTML is escaped', false === strpos( $html, '<script>x()' ) && false === strpos( $html, '<b>Mona' ) && false !== strpos( $html, esc_html( T_NAME ) ), $html );
check( 'the confirmation names the capability and the user', false !== strpos( $html, 'value="grant:' . T_AUDIT . ':8"' ) && 1 === preg_match( '#value="grant:' . T_AUDIT . ':8"[^>]*>[^<]*' . T_AUDIT . '[^<]*' . preg_quote( esc_html( T_NAME ), '#' ) . '#u', $html ), $html );
check( 'password field per form', false !== strpos( $html, 'type="password"' ) );
check( 'an editor and a user of another site are not listed', false === strpos( $html, ':10"' ) && false === strpos( $html, ':12"' ) );
check( 'the service user has no switch', false === strpos( $html, ':9"' ) );
check( 'a capability from a role has no switch', false === strpos( $html, ':' . T_AUDIT . ':11"' ) && false !== strpos( $html, 'value="grant:' . T_BACKUP . ':11"' ) && false !== strpos( $html, 'auditor' ), $html );
check( 'a result code from the address is not echoed', false === strpos( t_render( array( 'wpcmcp_result' => '<script>y</script>' ) ), '<script>y' ) );

/* Only the two capabilities. */
foreach ( array( 'wpcmcp_execute_code', 'manage_options', 'administrator', 'WPCMCP_VIEW_AUDIT', ' ' . T_AUDIT, array( T_AUDIT ), '' ) as $i => $cap ) {
	t_reset();
	check( "capability $i is refused", 'invalid' === t_grant( $cap, 8 ) );
	check( "capability $i cannot be taken back", 'invalid' === t_revoke( $cap, 8 ) );
	t_untouched( "capability $i" );
}
foreach ( array( 'op' => array( 'delete' ), 'user_id' => array( '8' ) ) as $key => $value ) {
	t_reset();
	check( "a bad $key is refused", 'invalid' === t_grant( T_AUDIT, 8, array( $key => $value ) ) );
	t_untouched( "bad $key" );
}
foreach ( array( '8abc', '-8', '0', '08 ', '' ) as $id ) {
	t_reset();
	check( "user id '$id' is refused", 'invalid' === t_grant( T_AUDIT, 8, array( 'user_id' => $id, 'confirm' => 'grant:' . T_AUDIT . ":$id" ) ) );
	t_untouched( "user id '$id'" );
}

/* Only an existing administrator of this site, and never the service user. */
foreach ( array( 'service user with administrator' => array( 9, 'service' ), 'service user' => array( 13, 'service' ), 'editor' => array( 10, 'not_admin' ), 'unknown user' => array( 999, 'no_user' ), 'user of another site' => array( 12, 'no_user' ) ) as $label => $case ) {
	foreach ( array( 'grant', 'revoke' ) as $op ) {
		t_reset();
		check( "$label: $op refused", $case[1] === t_post( t_fields( $op, T_BACKUP, $case[0] ) ) );
		t_untouched( "$label $op" );
	}
}

/* Actor, nonce, confirmation and password. */
t_reset();
$GLOBALS['wps']['denied'] = array( 'manage_options' );
check( 'no capability: refused', 'die:403' === t_grant( T_AUDIT, 8 ) );
check( 'no capability: the page is empty', '' === t_render() );
t_untouched( 'no capability' );
t_reset();
check( 'no nonce: refused', 'die:403' === t_post( t_fields( 'grant', T_AUDIT, 8 ), '' ) );
check( 'wrong nonce: refused', 'die:403' === t_post( t_fields( 'grant', T_AUDIT, 8 ), 'nonce-other-7' ) );
$_POST = array( 'op' => 'grant', '_wpnonce' => array( 'x' ) );
try { do_action( 'admin_post_wpcmcp_capabilities' ); check( 'array nonce refused', false ); } catch ( T_Exit $e ) { check( 'array nonce refused', 'die' === $e->kind && 403 === $e->status ); }
t_untouched( 'nonce' );
foreach ( array( '', 'yes', 'grant:' . T_BACKUP . ':8', 'grant:' . T_AUDIT . ':7', 'revoke:' . T_AUDIT . ':8' ) as $confirm ) {
	t_reset();
	check( "confirmation '$confirm' is refused", 'confirm' === t_grant( T_AUDIT, 8, array( 'confirm' => $confirm ) ) );
	t_untouched( "confirmation '$confirm'" );
}
t_reset();
check( 'no password: refused', 'password' === t_grant( T_AUDIT, 8, array( 'password' => '' ) ) );
check( 'wrong password: refused', 'password' === t_grant( T_AUDIT, 8, array( 'password' => 'guess' ) ) );
check( 'array password: refused', 'password' === t_grant( T_AUDIT, 8, array( 'password' => array( T_PASSWORD ) ) ) );
t_untouched( 'password' );
check( 'password with a quote and a backslash is accepted', 'granted' === t_grant( T_AUDIT, 8 ) && t_has( 8, T_AUDIT ) );

/* Five wrong tries in 15 minutes per user. */
t_reset();
for ( $i = 1; $i <= 5; $i++ ) {
	check( "wrong try $i", 'password' === t_grant( T_AUDIT, 8, array( 'password' => "guess-$i" ) ) );
}
$before = $GLOBALS['t_checks'];
check( 'the sixth try is refused although the password is right', 'locked_out' === t_grant( T_AUDIT, 8 ) );
check( 'and it was not even compared', $before === $GLOBALS['t_checks'] );
t_untouched( 'lockout' );
$age = static function ( $seconds ) {
	foreach ( $GLOBALS['t_usermeta'][7] as &$rows ) { foreach ( $rows as &$row ) { list( $time, $nonce ) = explode( ':', $row, 2 ); $row = ( (int) $time - $seconds ) . ':' . $nonce; } }
};
$age( 14 * 60 );
check( 'still locked after 14 minutes', 'locked_out' === t_grant( T_AUDIT, 8 ) );
$age( 2 * 60 );
check( 'open again after 15 minutes', 'granted' === t_grant( T_AUDIT, 8 ) );
$dump = json_encode( array( audits(), $GLOBALS['t_usermeta'], $GLOBALS['wps']['options'], $GLOBALS['t_mail'] ), JSON_UNESCAPED_UNICODE );
check( 'no password in audit, storage or email', false === strpos( $dump, 'guess' ) && false === strpos( $dump, 'سر' ), $dump );
check( 'refused passwords are audited', false !== strpos( $dump, 'wpcmcp_capability_password' ) && false !== strpos( $dump, 'wpcmcp_capability_locked_out' ) );
check( 'the page never echoes a password', false === strpos( t_render(), 'سر' ) );

/* Parallel requests cannot each count from zero. */
t_reset();
$GLOBALS['t_after_add'] = static function ( $user, $key ) {
	// Five other requests store their try between our first count and our second.
	for ( $i = 0; $i < 5; $i++ ) { $GLOBALS['t_usermeta'][ $user ][ $key ][] = time() . ':parallel' . $i; }
};
check( 'a try that lost the race is refused', 'locked_out' === t_grant( T_AUDIT, 8 ) );
check( 'without comparing the password', 0 === $GLOBALS['t_checks'] );
t_untouched( 'race' );
check( 'the meta cache is dropped before counting', in_array( 'user_meta:7', $GLOBALS['t_cache_deleted'], true ) );
t_reset();
for ( $i = 1; $i <= 4; $i++ ) { t_grant( T_AUDIT, 8, array( 'password' => 'no' ) ); }
$GLOBALS['t_during_check'] = static function () {
	$post = $_POST;
	check( 'a second request while the fifth is being compared is refused', 'locked_out' === t_grant( T_BACKUP, 8 ) );
	$_POST = $post;
};
t_grant( T_AUDIT, 8, array( 'password' => 'no' ) );
check( 'only the fifth was compared', 5 === $GLOBALS['t_checks'] );
t_untouched( 'nested' );

// With a shared object cache, a parallel request can put rows that it read earlier back into the cache.
t_reset();
$GLOBALS['t_after_add'] = static function () { $GLOBALS['t_stale'] = array(); };
check( 'a count that does not hold the own try is not trusted', 'failed' === t_grant( T_AUDIT, 8 ) && 0 === $GLOBALS['t_checks'] );
t_untouched( 'stale count' );

/* Grant and take back: on the user only, one audit entry, two emails. */
t_reset();
$roles_before = serialize( $GLOBALS['wps_roles'] );
check( 'grant', 'granted' === t_grant( T_BACKUP, 8 ) );
check( 'stored on the user', t_has( 8, T_BACKUP ) && ! t_has( 7, T_BACKUP ) );
check( 'never on a role', serialize( $GLOBALS['wps_roles'] ) === $roles_before );
check( 'the user was read again', in_array( 8, $GLOBALS['t_cleaned'], true ) );
$entries = audits();
check( 'exactly one audit entry', 1 === count( $entries ), $entries );
check( 'it names operation, capability, target and actor', 'grant_capability' === $entries[0]['operation_type'] && 'success' === $entries[0]['status'] && false !== strpos( $entries[0]['resource_id'], T_BACKUP ) && 0 === strpos( $entries[0]['resource_id'], '8:' ) && 7 === $entries[0]['actor_user_id'], $entries );
check( 'no password in the entry', false === strpos( json_encode( $entries, JSON_UNESCAPED_UNICODE ), 'سر' ) );
$to = array_column( $GLOBALS['t_mail'], 'to' ); sort( $to );
check( 'the site administrator and the target are emailed', array( 'mona@example.test', 'site@example.test' ) === $to, $to );
$mail = $GLOBALS['t_mail'][0];
foreach ( array( 'who did it' => 'Actor', 'the target' => 'Mona "M" \\ منى', 'what' => T_BACKUP, 'when' => gmdate( 'Y-m-d' ), 'where to undo' => 'options-general.php?page=wpcmcp-capabilities', 'at once' => 'at once' ) as $label => $needle ) {
	check( "the email says $label", false !== strpos( $mail['message'], $needle ), $mail['message'] );
}
check( 'the email is plain text', false !== stripos( implode( ' ', (array) $mail['headers'] ), 'text/plain' ) );
check( 'no HTML or entities in the email', false === strpos( $mail['message'] . $mail['subject'], '<' ) && false === strpos( $mail['message'] . $mail['subject'], '&amp;' ) && false === strpos( $mail['message'] . $mail['subject'], '&quot;' ), $mail );
check( 'granting twice changes nothing', 'already' === t_grant( T_BACKUP, 8 ) && 1 === count( audits() ) );
$html = t_render();
check( 'the page shows the direct grant and offers to take it back', false !== strpos( $html, 'value="revoke:' . T_BACKUP . ':8"' ) && false === strpos( $html, 'value="grant:' . T_BACKUP . ':8"' ) );
check( 'take back', 'revoked' === t_revoke( T_BACKUP, 8 ) && ! t_has( 8, T_BACKUP ) );
check( 'one more audit entry', 2 === count( audits() ) && 'revoke_capability' === last_audit( 'operation_type' ) && 'success' === last_audit( 'status' ), audits() );
check( 'taking back twice changes nothing', 'not_granted' === t_revoke( T_BACKUP, 8 ) && 2 === count( audits() ) );
check( 'the result message is shown', false !== stripos( t_render( array( 'wpcmcp_result' => 'revoked' ) ), 'taken back' ) );

/* Capability from a role: a posted change is refused, also next to a direct entry. */
foreach ( array( array(), array( T_AUDIT => true ) ) as $direct ) {
	t_reset();
	$GLOBALS['t_users'][11]['caps'] = $direct;
	check( 'a posted removal of a role capability is refused', 'from_role' === t_revoke( T_AUDIT, 11 ) );
	check( 'a posted grant of it is refused too', 'from_role' === t_grant( T_AUDIT, 11 ) );
	t_untouched( 'role capability' );
}

/* Audit entry cannot be stored. */
foreach ( array( 'absent' => array(), 'denied' => array( T_AUDIT => false ) ) as $label => $prior ) {
	t_reset();
	$GLOBALS['t_users'][8]['caps'] += $prior;
	$caps = $GLOBALS['t_users'][8]['caps'];
	$GLOBALS['wps']['fail_insert'] = 'wpcmcp_audit';
	check( "grant without audit is taken back ($label)", 'audit_failed' === t_grant( T_AUDIT, 8 ) );
	check( "the user is as before ($label)", $GLOBALS['t_users'][8]['caps'] === $caps, $GLOBALS['t_users'][8]['caps'] );
	check( "no email about a grant that was taken back ($label)", array() === $GLOBALS['t_mail'] );
}
t_reset();
$GLOBALS['t_users'][8]['caps'][ T_AUDIT ] = true;
$GLOBALS['wps']['fail_insert'] = 'wpcmcp_audit';
check( 'a removal without audit stays and is reported', 'revoked_audit_failed' === t_revoke( T_AUDIT, 8 ) && ! t_has( 8, T_AUDIT ) );
check( 'the removal is still emailed', 2 === count( $GLOBALS['t_mail'] ) );

/* Every problem of one removal is shown, not only the first. */
t_reset();
$GLOBALS['t_users'][8]['caps'][ T_AUDIT ] = true;
$GLOBALS['wps']['fail_insert'] = 'wpcmcp_audit';
$GLOBALS['t_mail_result']      = false;
$GLOBALS['t_other_code']       = true;
$result = t_revoke( T_AUDIT, 8 );
$html   = t_render( array( 'wpcmcp_result' => $result ) );
check( 'a removal reports audit, other code and email together', ! t_has( 8, T_AUDIT ) && false !== strpos( $html, 'audit entry could not be stored' ) && false !== strpos( $html, 'other code on this site still gives it' ) && false !== strpos( $html, 'an email could not be sent' ), $result );
check( 'an unknown code next to a known one is not echoed', false === strpos( t_render( array( 'wpcmcp_result' => 'revoked.<script>y' ) ), '<script>y' ) );

/* The write does not take effect. */
t_reset();
$GLOBALS['t_write_fails'] = true;
check( 'a grant that did not take is reported', 'failed' === t_grant( T_AUDIT, 8 ) && array() === $GLOBALS['t_mail'] );
check( 'and audited once as not successful', 1 === count( t_changes() ) && 'success' !== last_audit( 'status' ), audits() );

/* Email fails: reported, audited, nothing undone. */
foreach ( array( false, 'throw' ) as $result ) {
	t_reset();
	$GLOBALS['t_mail_result'] = $result;
	check( 'grant with failing email is reported', 'granted_email_failed' === t_grant( T_AUDIT, 8 ) && t_has( 8, T_AUDIT ) );
	check( 'both recipients were tried', 2 === count( $GLOBALS['t_mail'] ) );
	check( 'one change entry and one entry for the email', 1 === count( t_changes() ) && 2 === count( audits() ) && 'email_capability' === last_audit( 'operation_type' ) && 'failed' === last_audit( 'status' ) && 'wpcmcp_capability_email_failed' === last_audit( 'error' ), audits() );
	check( 'removal with failing email is not undone', 'revoked_email_failed' === t_revoke( T_AUDIT, 8 ) && ! t_has( 8, T_AUDIT ) );
	check( 'no exception text stored', false === strpos( json_encode( audits() ), 'smtp' ) );
}
t_reset();
$GLOBALS['t_users'][8]['email'] = '';
check( 'a target without an address counts as a failed email', 'granted_email_failed' === t_grant( T_AUDIT, 8 ) );
t_reset();
check( 'an administrator can grant to their own account', 'granted' === t_grant( T_AUDIT, 7 ) );
t_reset();
$GLOBALS['wps']['options']['admin_email'] = 'actor@example.test';
t_grant( T_AUDIT, 7 );
check( 'not twice to the same address', 1 === count( $GLOBALS['t_mail'] ), $GLOBALS['t_mail'] );

/* Multisite. */
t_reset();
$GLOBALS['t_multisite'] = true;
do_action( 'admin_menu' );
check( 'no menu without super administrator', array() === $GLOBALS['t_menu'], $GLOBALS['t_menu'] );
check( 'multisite without super administrator: refused', 'die:403' === t_grant( T_AUDIT, 8 ) );
check( 'and the page is empty', '' === t_render() );
t_untouched( 'multisite' );
$GLOBALS['t_super'] = array( 7 );
check( 'a super administrator can grant', 'granted' === t_grant( T_AUDIT, 8 ) );
check( 'a user of another site is still refused', 'no_user' === t_grant( T_AUDIT, 12 ) );
t_reset();
$GLOBALS['t_multisite'] = true;
$GLOBALS['t_super'] = array( 7, 8 );
check( 'a super administrator as target has it anyway', 'super_admin' === t_grant( T_AUDIT, 8 ) && 'super_admin' === t_revoke( T_AUDIT, 8 ) );
check( 'and has no switch', false === strpos( t_render(), ':8"' ) );

finish();
