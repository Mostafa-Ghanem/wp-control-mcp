<?php
/** AD2: wp-admin read-only audit log and checkpoint viewer. Task: docs/tasks/AD2.md */
require __DIR__ . '/../lib/harness.php';

function esc_attr( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_url( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function esc_textarea( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function add_query_arg( $args, $url ) { $q = array(); foreach ( $args as $k => $v ) { $q[] = rawurlencode( $k ) . '=' . rawurlencode( (string) $v ); } return $url . ( false === strpos( $url, '?' ) ? '?' : '&' ) . implode( '&', $q ); }
function admin_url( $p = '' ) { return 'https://example.test/wp-admin/' . $p; }
function selected( $a, $b, $echo = true ) { $r = (string) $a === (string) $b ? ' selected="selected"' : ''; if ( $echo ) { echo $r; } return $r; }
function add_management_page( $page_title, $menu_title, $capability, $slug, $callback ) { $GLOBALS['ad2_menus'][] = compact( 'page_title', 'menu_title', 'capability', 'slug', 'callback' ); return 'tools_page_' . $slug; }
function wp_create_nonce( $action ) { return 'nonce-' . $action . '-' . get_current_user_id(); }
function wp_nonce_field( $action, $name = '_wpnonce', $referer = true, $echo = true ) { $h = '<input type="hidden" name="' . $name . '" value="' . wp_create_nonce( $action ) . '" />'; if ( $echo ) { echo $h; } return $h; }
function wp_verify_nonce( $nonce, $action ) { return wp_create_nonce( $action ) === $nonce ? 1 : false; }
class AD2_Die extends Exception {}
function wp_die( $message = '', $title = '', $args = array() ) { throw new AD2_Die( (string) $message, isset( $args['response'] ) ? (int) $args['response'] : 500 ); }
function nocache_headers() { $GLOBALS['ad2_nocache'] = true; }
function get_userdata( $id ) { return 7 === (int) $id ? (object) array( 'ID' => 7, 'user_login' => 'مالك <b>' ) : false; }
/* The site is three hours ahead of UTC. */
function wp_date( $format, $timestamp = null ) { return gmdate( $format, $timestamp + 3 * 3600 ); }
function wp_cache_delete( $key, $group = '' ) { return true; }
function is_rtl() { return ! empty( $GLOBALS['ad2_rtl'] ); }

$GLOBALS['ad2_menus'] = array();

load_foundation();
load_module( 'audit-read' );
load_module( 'checkpoint-info' );
need( 'modules/audit-viewer/module.php' );
$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/audit-viewer' );
check( 'module audit-viewer loads', true === $r, $r );
check( 'audit-viewer has no abilities', array() === WPCMCP_Audit_Viewer::abilities() );
check( 'audit-viewer manifest is empty', '' === trim( (string) file_get_contents( dirname( __DIR__ ) . '/manifest/audit-viewer.txt' ) ) );
WPCMCP_Audit_Viewer::boot();
check( 'hooks admin_menu', has_filter( 'admin_menu' ) );
check( 'hooks the export action', has_filter( 'admin_post_wpcmcp_audit_export' ) );
check( 'no logged-out export action', ! has_filter( 'admin_post_nopriv_wpcmcp_audit_export' ) );

function ad2_user( $caps ) { $GLOBALS['wps']['caps'] = $caps; $GLOBALS['wps']['user'] = 7; }
function ad2_render( $get = array() ) { $_GET = $get; ob_start(); WPCMCP_Audit_Viewer::render(); return ob_get_clean(); }
function ad2_entry( $over = array() ) {
	static $n = 0;
	$n++;
	$entry = $over + array(
		'id' => "req-$n", 'timestamp' => '2026-03-01T22:30:00+00:00', 'actor_user_id' => 7, 'ability_name' => 'menu-item-save',
		'operation_type' => 'update', 'resource_type' => 'menu', 'resource_id' => '5', 'before_hash' => 'a', 'after_hash' => 'b',
		'status' => 'success', 'error' => '', 'checkpoint_id' => 0,
	);
	return wp_insert_post( array( 'post_type' => 'wpcmcp_audit', 'post_status' => 'private', 'post_content' => wp_slash( json_encode( $entry ) ), 'post_date_gmt' => '2026-03-01 22:30:00' ) );
}
function ad2_reset() { foreach ( $GLOBALS['wps']['posts'] as $id => $p ) { unset( $GLOBALS['wps']['posts'][ $id ], $GLOBALS['wps']['meta'][ $id ] ); } }
function ad2_snapshot() { return serialize( array( $GLOBALS['wps']['posts'], $GLOBALS['wps']['meta'], $GLOBALS['wps']['options'] ) ); }

/* Menu and capabilities. */
ad2_user( array( 'read', 'edit_posts' ) );
do_action( 'admin_menu' );
check( 'no menu without both capabilities', array() === $GLOBALS['ad2_menus'], $GLOBALS['ad2_menus'] );
ad2_entry();
check( 'direct render without capability prints nothing', '' === ad2_render() );
check( 'direct checkpoint tab render without capability prints nothing', '' === ad2_render( array( 'tab' => 'checkpoints' ) ) );

ad2_user( array( 'read', 'wpcmcp_view_audit' ) );
$GLOBALS['ad2_menus'] = array();
do_action( 'admin_menu' );
check( 'view_audit user gets the menu', 1 === count( $GLOBALS['ad2_menus'] ) && 'wpcmcp_view_audit' === $GLOBALS['ad2_menus'][0]['capability'] && 'wpcmcp-audit-log' === $GLOBALS['ad2_menus'][0]['slug'] && 'MCP Audit Log' === $GLOBALS['ad2_menus'][0]['menu_title'], $GLOBALS['ad2_menus'] );
check( 'view_audit user can open the page', false !== strpos( ad2_render(), 'menu-item-save' ) );

ad2_user( array( 'read', 'manage_options' ) );
$GLOBALS['ad2_menus'] = array();
do_action( 'admin_menu' );
check( 'administrator gets the menu', 1 === count( $GLOBALS['ad2_menus'] ) && 'manage_options' === $GLOBALS['ad2_menus'][0]['capability'], $GLOBALS['ad2_menus'] );
$html = ad2_render();
check( 'administrator can open the page', false !== strpos( $html, 'menu-item-save' ) );
check( 'time is in the site zone', false !== strpos( $html, '2026-03-02 01:30:00' ), $html );
check( 'user name is escaped', false !== strpos( $html, 'مالك &lt;b&gt;' ) && false === strpos( $html, 'مالك <b>' ) );
check( 'both tabs are linked', false !== strpos( $html, 'tab=writes' ) && false !== strpos( $html, 'tab=checkpoints' ) );
check( 'no outside assets', ! preg_match( '/<(script|link|img|iframe)\b|@import|url\(/i', $html ), $html );
check( 'no physical left/right styles (RTL)', ! preg_match( '/(margin|padding|text-align|float)[^;"]*(left|right)/i', $html ) );

/* Escaping. */
ad2_reset();
$evil = '<script>alert("x")</script>';
ad2_entry( array( 'ability_name' => "ab$evil", 'resource_type' => "rt$evil", 'resource_id' => "ri$evil", 'status' => "st$evil", 'error' => "er$evil" ) );
$html = ad2_render();
check( 'no raw script on the page', false === stripos( $html, '<script' ), $html );
check( 'ability is escaped', false !== strpos( $html, 'ab&lt;script&gt;' ) );
check( 'resource is escaped', false !== strpos( $html, 'ri&lt;script&gt;' ) );
check( 'free error text is withheld', false !== strpos( $html, 'wpcmcp_error_text_withheld' ) );
$html = ad2_render( array( 'ability' => '"><script>1</script>', 'resource_id' => '"><img src=x>', 'date_from' => '"><script>', 'status' => '"><b>' ) );
check( 'hostile filter values are escaped', false === stripos( $html, '<script' ) && false === stripos( $html, '<img' ) && false === strpos( $html, '"><b>' ), $html );
$html = ad2_render( array( 'ability' => array( 'x' ), 'paged' => array( '2' ), 'tab' => array( 'z' ) ) );
check( 'array parameters are ignored', false !== strpos( $html, 'ab&lt;script&gt;' ), $html );

/* Invalid date shows a message and no rows. */
$html = ad2_render( array( 'date_from' => '2026-02-30' ) );
check( 'invalid date shows the error', false !== strpos( $html, 'calendar dates' ) && false === strpos( $html, 'ab&lt;script' ), $html );

/* Corrupt entry. */
ad2_reset();
wp_insert_post( array( 'post_type' => 'wpcmcp_audit', 'post_status' => 'private', 'post_content' => '{broken', 'post_date_gmt' => '2026-03-01 10:00:00' ) );
$html = ad2_render();
check( 'corrupt entry is shown as corrupt', false !== stripos( $html, 'corrupt' ), $html );
check( 'corrupt entry still shows its time', false !== strpos( $html, '2026-03-01 13:00:00' ) );

/* Filters and paging. */
ad2_reset();
for ( $i = 0; $i < 45; $i++ ) { ad2_entry( array( 'resource_id' => 'r-' . $i . '-end' ) ); }
ad2_entry( array( 'ability_name' => 'other-ability', 'resource_id' => 'other-one' ) );
$filters = array( 'ability' => 'menu-item-save', 'status' => 'success', 'resource_type' => 'menu', 'date_from' => '2026-03-01', 'date_to' => '2026-03-02' );
$html = ad2_render( $filters + array( 'paged' => '2' ) );
check( '20 per page', 20 === preg_match_all( '/r-\d+-end/', $html ), preg_match_all( '/r-\d+-end/', $html ) );
check( 'filter applied', false === strpos( $html, 'other-one' ) );
preg_match_all( '/<a class="wpcmcp-(prev|next)" href="([^"]*)"/', $html, $m, PREG_SET_ORDER );
check( 'previous and next links', 2 === count( $m ), $m );
foreach ( $m as $link ) {
	$query = array();
	parse_str( (string) parse_url( html_entity_decode( $link[2] ), PHP_URL_QUERY ), $query );
	$want = $filters + array( 'page' => 'wpcmcp-audit-log', 'tab' => 'writes', 'paged' => 'prev' === $link[1] ? '1' : '3' );
	ksort( $want ); ksort( $query );
	check( "filters stay in the {$link[1]} link", $want === $query, $query );
}
$html = ad2_render( $filters + array( 'paged' => '3' ) );
check( 'last page has no next link', false === strpos( $html, 'wpcmcp-next' ) && false !== strpos( $html, 'wpcmcp-prev' ) );
check( 'first page has no previous link', false === strpos( ad2_render(), 'wpcmcp-prev' ) );

/* Checkpoints tab. */
ad2_reset();
$state = static function ( $type, $id, $content ) {
	$post = wp_insert_post( array( 'post_type' => 'wpcmcp_state_cp', 'post_status' => 'private', 'post_content' => '', 'post_date_gmt' => '2026-03-01 22:30:00' ) );
	update_post_meta( $post, '_wpcmcp_state', wp_slash( json_encode( array( 'created_at' => '2026-03-01T22:30:00+00:00', 'resource_type' => $type, 'resource_id' => $id, 'ability' => 'x-save', 'state' => array( 'secret' => $content ) ) ) ) );
	return $post;
};
add_filter( 'wpcmcp_checkpoint_restorers', static function ( $list ) { $f = static function () { return true; }; $list['widgetthing'] = array( 'read' => $f, 'restore' => $f, 'same' => $f ); return $list; } );
$good    = $state( 'widgetthing', '9', 'SAVED-SECRET-CONTENT' );
$without = $state( 'norestorer', '8', 'SAVED-SECRET-CONTENT' );
$evilcp  = $state( '<script>t</script>', '<script>i</script>', 'x' );
$code    = wp_insert_post( array( 'post_type' => 'wpcmcp_code_cp', 'post_status' => 'private', 'post_content' => 'SAVED-SECRET-CODE', 'post_date_gmt' => '2026-03-01 22:30:00' ) );
foreach ( array( '_wpcmcp_resource_type' => 'plugin', '_wpcmcp_resource_id' => 'demo', '_wpcmcp_sha256' => 'abc' ) as $k => $v ) { update_post_meta( $code, $k, $v ); }
$before = ad2_snapshot();
$html   = ad2_render( array( 'tab' => 'checkpoints' ) );
$call   = static function ( $id ) { return esc_html( json_encode( array( 'calls' => array( array( 'name' => 'grenada-wp-control/checkpoint-restore', 'arguments' => array( 'checkpoint_id' => $id, 'dry_run' => true ) ) ) ), JSON_UNESCAPED_SLASHES ) ); };
check( 'restorable checkpoint shows the exact call', false !== strpos( $html, $call( $good ) ), $html );
check( 'checkpoint without a restorer shows no call', false === strpos( $html, $call( $without ) ) && 1 === substr_count( $html, 'checkpoint-restore' ) - substr_count( $html, 'class="wpcmcp-help"' ), $html );
check( 'code checkpoint shows no call', false === strpos( $html, $call( $code ) ) );
check( 'saved content and code are never shown', false === strpos( $html, 'SAVED-SECRET' ) );
check( 'checkpoint values are escaped', false === stripos( $html, '<script' ) && false !== strpos( $html, '&lt;script&gt;i' ), $html );
check( 'no restore button or post form', ! preg_match( '/method="post"|<button[^>]*>\s*Restore|value="Restore/i', $html ) );
check( 'rendering writes nothing', $before === ad2_snapshot() );
for ( $i = 0; $i < 25; $i++ ) { $state( 'norestorer', (string) ( 100 + $i ), 'x' ); }
$html = ad2_render( array( 'tab' => 'checkpoints', 'resource_type' => 'norestorer' ) );
check( 'checkpoint tab pages at 20 and keeps filters', false !== strpos( $html, 'wpcmcp-next' ) && false !== strpos( $html, 'resource_type=norestorer' ) && false !== strpos( $html, 'tab=checkpoints' ), $html );

/* CSV export. */
ad2_reset();
ad2_entry( array( 'resource_id' => '=HYPERLINK("http://x.test","a")' ) );
ad2_entry( array( 'resource_id' => "مرحبا, \"عالم\" \\\nسطر", 'ability_name' => '+1+1' ) );
ad2_entry( array( 'resource_id' => '-2', 'ability_name' => '@cmd', 'status' => "\tt", 'resource_type' => "\rr" ) );
ad2_entry( array( 'ability_name' => 'filtered-out', 'status' => 'failed' ) );

function ad2_export( $get, $nonce = true ) {
	$_GET = $get;
	$_REQUEST = $get;
	if ( $nonce ) { $_REQUEST['_wpnonce'] = $_GET['_wpnonce'] = true === $nonce ? wp_create_nonce( 'wpcmcp_audit_export' ) : $nonce; }
	$GLOBALS['ad2_nocache'] = false;
	ob_start();
	try {
		WPCMCP_Audit_Viewer::export();
	} catch ( AD2_Die $e ) {
		return array( 'refused' => $e->getCode(), 'out' => ob_get_clean() );
	}
	return array( 'refused' => 0, 'out' => ob_get_clean() );
}

ad2_user( array( 'read', 'manage_options' ) );
$r = ad2_export( array(), false );
check( 'export without a nonce is refused', 403 === $r['refused'] && '' === $r['out'], $r );
$r = ad2_export( array(), 'wrong' );
check( 'export with a wrong nonce is refused', 403 === $r['refused'] && '' === $r['out'], $r );
ad2_user( array( 'read', 'edit_posts' ) );
$r = ad2_export( array() );
check( 'export without the capability is refused', 403 === $r['refused'] && '' === $r['out'], $r );
ad2_user( array( 'read', 'wpcmcp_view_audit' ) );
$r = ad2_export( array( 'status' => 'success' ) );
check( 'view_audit user can export', 0 === $r['refused'] && '' !== $r['out'], $r );
check( 'no-cache headers requested', true === $GLOBALS['ad2_nocache'] );
$headers = WPCMCP_Audit_Viewer::csv_headers();
check( 'attachment header', 0 === strpos( $headers['Content-Disposition'], 'attachment; filename=' ) );
check( 'nosniff header', 'nosniff' === $headers['X-Content-Type-Options'] );
check( 'no-cache header', false !== strpos( $headers['Cache-Control'], 'no-store' ) );
check( 'CSV content type', 0 === strpos( $headers['Content-Type'], 'text/csv' ) );

$csv = $r['out'];
check( 'CSV starts with a UTF-8 BOM', "\xEF\xBB\xBF" === substr( $csv, 0, 3 ) );
check( 'formula is neutralized and quoted', false !== strpos( $csv, '"\'=HYPERLINK(""http://x.test"",""a"")"' ), $csv );
check( 'quotes, commas, backslashes and newlines are quoted', false !== strpos( $csv, "\"مرحبا, \"\"عالم\"\" \\\nسطر\"" ), $csv );
check( 'plus is neutralized', false !== strpos( $csv, '"\'+1+1"' ) );
check( 'minus is neutralized', false !== strpos( $csv, '"\'-2"' ) );
check( 'at is neutralized', false !== strpos( $csv, '"\'@cmd"' ) );
check( 'export applies the filters', false === strpos( $csv, 'filtered-out' ) );
check( 'tab cell is neutralized', '"\'' . "\tx\"" === WPCMCP_Audit_Viewer::csv_cell( "\tx" ) );
check( 'carriage return cell is neutralized', '"\'' . "\rx\"" === WPCMCP_Audit_Viewer::csv_cell( "\rx" ) );
check( 'plain cell is unchanged', '"a=b"' === WPCMCP_Audit_Viewer::csv_cell( 'a=b' ) );
$r = ad2_export( array( 'date_from' => 'nonsense' ) );
check( 'export with an invalid date is refused', 400 === $r['refused'] && '' === $r['out'], $r );

/* The row cap. */
ad2_reset();
for ( $i = 0; $i < 5003; $i++ ) { ad2_entry( array( 'resource_id' => 'cap' ) ); }
$r = ad2_export( array() );
check( 'export stops at 5000 rows', 5000 === substr_count( $r['out'], '"cap"' ), substr_count( $r['out'], '"cap"' ) );

finish();
