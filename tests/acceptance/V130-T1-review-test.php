<?php
/** T1 review: WordPress option sanitizing, stale references and Astra 4.14.5 behaviour that the plain stubs hide. */
require __DIR__ . '/../lib/harness.php';

/* What WordPress does on every write of these options: titles are stored escaped, IDs become integers. */
function sanitize_option( $key, $value ) {
	if ( ! empty( $GLOBALS['t1r_raw'] ) ) { return $value; }
	if ( 'blogname' === $key || 'blogdescription' === $key ) { return str_replace( '&#39;', '&#039;', htmlspecialchars( $value, ENT_QUOTES, 'UTF-8', false ) ); }
	if ( in_array( $key, array( 'site_icon', 'page_on_front', 'page_for_posts' ), true ) ) { return abs( (int) $value ); }
	return $value;
}
function raw_option( $key, $value ) { $GLOBALS['t1r_raw'] = true; update_option( $key, $value ); $GLOBALS['t1r_raw'] = false; }
function get_template() { return 'astra'; }
function wp_get_theme( $s = null ) { return new class() { public function get( $k ) { return '4.14.5'; } }; }
function wp_attachment_is_image( $id ) { return in_array( (int) $id, array( 30, 31 ), true ); }
function get_post_mime_type( $p ) { return 'image/png'; }
function astra_clear_all_assets_cache() { $GLOBALS['t1r_css_seen'] = Astra_Theme_Options::get_options(); }

/* The caching and the shallow default merge of Astra 4.14.5, inc/core/class-astra-theme-options.php. */
class Astra_Theme_Options {
	public static $astra_options = null;
	private static $db_options;
	public static function defaults() {
		$o = self::get_astra_options();
		return array(
			'font-size-h1'     => array( 'desktop' => 40, 'tablet' => 30, 'mobile' => 30, 'desktop-unit' => 'px', 'tablet-unit' => 'px', 'mobile-unit' => 'px' ),
			'body-font-extras' => array(
				'line-height' => ! isset( $o['body-font-extras'] ) && isset( $o['body-line-height'] ) ? $o['body-line-height'] : '1.65', 'line-height-unit' => 'em',
				'letter-spacing' => '', 'letter-spacing-unit' => 'px',
				'text-transform' => ! isset( $o['body-font-extras'] ) && isset( $o['body-text-transform'] ) ? $o['body-text-transform'] : '', 'text-decoration' => '',
			),
		);
	}
	public static function get_astra_options() { if ( null === self::$astra_options ) { self::$astra_options = get_option( 'astra-settings', array() ); } return self::$astra_options; }
	public static function get_options() { return self::$db_options; }
	public static function refresh() { self::$db_options = array_merge( self::defaults(), self::get_astra_options() ); }
}

load_foundation();
foreach ( array( 'rollback', 'guardrails', 'site-settings', 'astra-settings' ) as $slug ) {
	need( "modules/$slug/module.php" );
	WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
}
WPCMCP_Module_Registry::register_abilities();
WPCMCP_Module_Registry::boot();
WPCMCP_Audit::register_post_type();
register_post_type( 'page', array( 'public' => true, 'show_ui' => true ) );
foreach ( array( 10, 11, 14 ) as $id ) { wps_post( $id, array( 'post_type' => 'page', 'post_status' => 'publish' ) ); }
foreach ( array( 30, 31 ) as $id ) { wps_post( $id, array( 'post_type' => 'attachment', 'post_status' => 'inherit' ) ); }

function apply_settings( $which, $settings ) {
	$dry = call( "$which-settings-update", array( 'settings' => $settings, 'dry_run' => true ) );
	return is_wp_error( $dry ) ? $dry : call( "$which-settings-update", array( 'settings' => $settings, 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
}
function undo( $write ) {
	if ( is_wp_error( $write ) ) { return $write; }
	$dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $write['checkpoint_id'], 'dry_run' => true ) );
	return is_wp_error( $dry ) ? $dry : call( 'checkpoint-restore', array( 'checkpoint_id' => $write['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
}
function new_request() { Astra_Theme_Options::$astra_options = null; Astra_Theme_Options::refresh(); }

/* ---- Site settings ---- */
update_option( 'blogname', 'Old' );
update_option( 'blogdescription', '' );
raw_option( 'site_icon', '30' ); // The database returns strings.
raw_option( 'show_on_front', 'page' );
raw_option( 'page_on_front', '10' );
raw_option( 'page_for_posts', '11' );

$title = "Tom & Jerry's \"Shop\"";
$w     = apply_settings( 'site', array( 'blogname' => $title ) );
check( 'a title with & and quotes is saved', ! is_wp_error( $w ) && $title === $w['settings']['blogname'], $w );
$r = call( 'site-settings-get' );
check( 'the read gives the title back as plain text', ! is_wp_error( $r ) && $title === $r['settings']['blogname'], $r );
$r = call( 'site-settings-update', array( 'settings' => array( 'blogname' => $title ), 'dry_run' => true ) );
check( 'the same title again is no change', ! is_wp_error( $r ) && array() === $r['changed_fields'], $r );
$r = undo( $w );
check( 'the title write can be undone', ! is_wp_error( $r ) && 'Old' === get_option( 'blogname' ), $r );
raw_option( 'blogname', 'Raw & unescaped' );
$w = apply_settings( 'site', array( 'blogname' => 'New' ) );
$r = undo( $w );
check( 'a title that was stored unescaped can be restored', ! is_wp_error( $r ) && 'Raw &amp; unescaped' === get_option( 'blogname' ), $r );

$w = apply_settings( 'site', array( 'page_on_front' => 14, 'site_icon' => 31 ) );
$r = undo( $w );
check( 'IDs stored as strings can be restored', ! is_wp_error( $r ) && 10 === (int) get_option( 'page_on_front' ) && 30 === (int) get_option( 'site_icon' ) && 'page' === get_option( 'show_on_front' ), $r );

$arabic = str_repeat( 'م', 250 );
$r = WPCMCP_Site_Settings::update_settings( array( 'settings' => array( 'blogname' => $arabic ), 'dry_run' => true ) );
check( 'the title limit counts characters, not bytes', ! is_wp_error( $r ), $r );
$r = WPCMCP_Site_Settings::update_settings( array( 'settings' => array( 'blogname' => $arabic . 'م' ), 'dry_run' => true ) );
check( 'one character more is refused', is_wp_error( $r ) );
raw_option( 'blogdescription', str_repeat( 'x', 600 ) );
$r = call( 'site-settings-get' );
check( 'a stored tagline over the write limit can still be read', ! is_wp_error( $r ), $r );
$out = wp_get_ability( WPT_PREFIX . 'site-settings-get' )->get_output_schema();
check( 'the output schema has no write limit', ! isset( $out['properties']['settings']['properties']['blogdescription']['maxLength'] ) );
raw_option( 'blogdescription', '' );
raw_option( 'site_icon', '' );
$r = call( 'site-settings-get' );
check( 'an empty stored icon reads as 0', ! is_wp_error( $r ) && 0 === $r['settings']['site_icon'], $r );

/* References that went stale before the write must not block its undo. */
raw_option( 'site_icon', '999' );
raw_option( 'page_for_posts', '998' );
raw_option( 'blogname', 'Before' );
$w = apply_settings( 'site', array( 'blogname' => 'After' ) );
$r = undo( $w );
check( 'a title write is undone although the icon and posts page were already stale', ! is_wp_error( $r ) && 'Before' === get_option( 'blogname' ), $r );
$boom = static function ( $key ) { static $n = 0; if ( 'site_icon' === $key && ! $n++ ) { throw new RuntimeException( 'x' ); } };
add_action( 'wpcmcp_site_settings_option_updated', $boom, 10, 1 );
$r = apply_settings( 'site', array( 'blogname' => 'Half', 'site_icon' => 30 ) );
remove_filter( 'wpcmcp_site_settings_option_updated', $boom, 10 );
check( 'automatic undo returns to the exact earlier state, stale icon included', true === err( $r, 'rolled_back' ) && 999 === (int) get_option( 'site_icon' ) && 'Before' === get_option( 'blogname' ), $r );
$w = apply_settings( 'site', array( 'site_icon' => 30 ) );
$r = undo( $w );
check( 'a manual restore does not bring back a missing icon', is_wp_error( $r ) && 30 === (int) get_option( 'site_icon' ), $r );

/* ---- Astra settings ---- */
$base = array( 'body-line-height' => '1.8', 'body-text-transform' => 'uppercase', 'other' => 'kept' );
update_option( 'astra-settings', $base );
new_request();
$w = apply_settings( 'astra', array( 'font-size-h1' => array( 'desktop' => 50 ), 'body-font-extras.line-height' => '1.5' ) );
$o = get_option( 'astra-settings' );
check( 'one device keeps the Astra defaults of the others', ! is_wp_error( $w ) && 50 === $o['font-size-h1']['desktop'] && 30 === ( $o['font-size-h1']['tablet'] ?? null ) && 'px' === ( $o['font-size-h1']['mobile-unit'] ?? null ), $o );
check( 'a first line height keeps the default unit and the legacy text transform', '1.5' === ( $o['body-font-extras']['line-height'] ?? null ) && 'em' === ( $o['body-font-extras']['line-height-unit'] ?? null ) && 'uppercase' === ( $o['body-font-extras']['text-transform'] ?? null ), $o );
check( 'Astra sees the new options when its CSS is cleared', 50 === ( $GLOBALS['t1r_css_seen']['font-size-h1']['desktop'] ?? null ), $GLOBALS['t1r_css_seen'] ?? null );
new_request();
$r = undo( $w );
check( 'undo removes the groups that the write created', ! is_wp_error( $r ) && $base === get_option( 'astra-settings' ), get_option( 'astra-settings' ) );
$w = apply_settings( 'astra', array( 'body-font-extras.line-height' => '1.5' ) );
$o = get_option( 'astra-settings' );
$o['body-font-extras']['letter-spacing'] = '2';
update_option( 'astra-settings', $o );
$r = undo( $w );
$o = get_option( 'astra-settings' );
check( 'undo keeps a sibling that was edited later in such a group', ! is_wp_error( $r ) && '2' === ( $o['body-font-extras']['letter-spacing'] ?? null ) && ! isset( $o['body-font-extras']['line-height'] ), $o );

update_option( 'astra-settings', array( 'body-font-weight' => 400, 'font-size-h1' => array( 'desktop' => 250, 'desktop-unit' => '%', 'tablet-unit' => '' ), 'body-font-extras' => array( 'line-height' => '28', 'line-height-unit' => 'px' ), 'site-content-width' => 3000 ) );
new_request();
$r = call( 'astra-settings-get' );
check( 'values that Astra itself allows can be read', ! is_wp_error( $r ) && 400 === $r['settings']['body-font-weight'] && '28' === $r['settings']['body-font-extras.line-height'], $r );
$r = apply_settings( 'astra', array( 'body-font-extras.line-height' => '1.5' ) );
check( 'a ratio is not written next to a px line-height unit', 'wpcmcp_astra_settings_line_height_unit' === code( $r ), $r );
$w = apply_settings( 'astra', array( 'body-font-weight' => '700', 'font-size-h1' => array( 'desktop' => 3, 'desktop-unit' => 'rem' ) ) );
$r = undo( $w );
$o = get_option( 'astra-settings' );
check( 'such values are restored exactly', ! is_wp_error( $r ) && 400 === $o['body-font-weight'] && 250 === $o['font-size-h1']['desktop'] && '%' === $o['font-size-h1']['desktop-unit'], $r );
update_option( 'astra-settings', array( 'font-size-h1' => array( 'desktop' => 40, 'desktop-unit' => 'px' ) ) );
new_request();
foreach ( array(
	'200rem'                               => array( 'font-size-h1' => array( 'desktop' => 200, 'desktop-unit' => 'rem' ) ),
	'a unit that makes 40px into 40rem'    => array( 'font-size-h1' => array( 'desktop-unit' => 'rem' ) ),
	'default as the global sidebar layout' => array( 'site-sidebar-layout' => 'default' ),
	'an unclosed quote in a font family'   => array( 'body-font-family' => "'Open Sans, sans-serif" ),
) as $label => $settings ) {
	check( "Astra refuses $label", is_wp_error( call( 'astra-settings-update', array( 'settings' => $settings, 'dry_run' => true ) ) ) );
}
$r = call( 'astra-settings-update', array( 'settings' => array( 'font-size-h1' => array( 'mobile' => 0.9, 'mobile-unit' => 'rem' ), 'single-page-sidebar-layout' => 'default' ), 'dry_run' => true ) );
check( 'Astra accepts 0.9rem and a default page sidebar', ! is_wp_error( $r ), $r );
finish();
