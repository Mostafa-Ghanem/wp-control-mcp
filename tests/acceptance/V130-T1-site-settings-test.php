<?php
/** T1: guarded WordPress core and Astra site settings adapters. */

require __DIR__ . '/../lib/harness.php';

function get_template() { return isset( $GLOBALS['t1_template'] ) ? $GLOBALS['t1_template'] : 'astra'; }
function wp_get_theme( $stylesheet = null ) {
	$version = isset( $GLOBALS['t1_astra_version'] ) ? $GLOBALS['t1_astra_version'] : '4.14.5';
	return new class( $version ) { private $version; public function __construct( $version ) { $this->version = $version; } public function get( $key ) { return 'Version' === $key ? $this->version : ''; } };
}
function wp_attachment_is_image( $id ) { return isset( $GLOBALS['t1_media'][ (int) $id ] ) && 'image' === $GLOBALS['t1_media'][ (int) $id ]; }
function get_post_mime_type( $post ) { $id = is_object( $post ) ? (int) $post->ID : (int) $post; return isset( $GLOBALS['t1_media'][ $id ] ) && 'image' === $GLOBALS['t1_media'][ $id ] ? 'image/jpeg' : 'application/pdf'; }
function astra_clear_all_assets_cache() { $GLOBALS['t1_css_invalidations'] = isset( $GLOBALS['t1_css_invalidations'] ) ? $GLOBALS['t1_css_invalidations'] + 1 : 1; }

class Astra_Theme_Options {
	public static $refreshes = 0;
	public static function refresh() { self::$refreshes++; }
}

load_foundation();
need( 'modules/rollback/module.php' );
need( 'modules/guardrails/module.php' );
need( 'modules/site-settings/module.php' );
need( 'modules/astra-settings/module.php' );
foreach ( array( 'rollback', 'guardrails', 'site-settings', 'astra-settings' ) as $slug ) {
	$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
	check( "module $slug loads", true === $r, $r );
}
WPCMCP_Module_Registry::register_abilities();
WPCMCP_Module_Registry::boot();
WPCMCP_Audit::register_post_type();
register_post_type( 'page', array( 'public' => true, 'show_ui' => true ) );
register_post_type( 'post', array( 'public' => true, 'show_ui' => true ) );
wps_post( 10, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
wps_post( 11, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
wps_post( 14, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
wps_post( 12, array( 'post_type' => 'page', 'post_status' => 'draft' ) );
wps_post( 13, array( 'post_type' => 'page', 'post_status' => 'trash' ) );
wps_post( 20, array( 'post_type' => 'post', 'post_status' => 'publish' ) );
wps_post( 30, array( 'post_type' => 'attachment', 'post_status' => 'inherit' ) );
wps_post( 31, array( 'post_type' => 'attachment', 'post_status' => 'trash' ) );
$GLOBALS['t1_media'] = array( 30 => 'image', 31 => 'image', 32 => 'file' );
update_option( 'blogname', 'Original title' );
update_option( 'blogdescription', 'Original tagline' );
update_option( 'site_icon', 30 );
update_option( 'show_on_front', 'page' );
update_option( 'page_on_front', 10 );
update_option( 'page_for_posts', 11 );
update_option( 'astra-settings', array(
	'body-font-family' => 'Arial', 'body-font-weight' => '400',
	'font-size-body' => array( 'desktop' => 16, 'tablet' => '', 'mobile' => '', 'desktop-unit' => 'px', 'tablet-unit' => 'px', 'mobile-unit' => 'px', 'custom-sibling' => 'kept' ),
	'body-font-extras' => array( 'line-height' => '1.5', 'letter-spacing' => '0.02em', 'custom' => 'preserved' ),
	'headings-font-extras' => array( 'custom' => 'preserved' ), 'headings-line-height' => '1.3',
	'ast-site-content-layout' => 'normal-width-container', 'site-content-width' => 1200,
	'site-sidebar-layout' => 'right-sidebar', 'single-page-sidebar-layout' => 'default',
	'single-post-sidebar-layout' => 'default', 'archive-post-sidebar-layout' => 'default',
	'unmanaged-sibling' => array( 'token' => 'untouched' ),
) );

function t1_site_dry( $settings, $extra = array() ) { return call( 'site-settings-update', array_merge( array( 'settings' => $settings, 'dry_run' => true ), $extra ) ); }
function t1_site_apply( $settings, $extra = array() ) {
	$dry = t1_site_dry( $settings );
	if ( is_wp_error( $dry ) ) { return $dry; }
	return call( 'site-settings-update', array_merge( array( 'settings' => $settings, 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ), $extra ) );
}
function t1_astra_dry( $settings ) { return call( 'astra-settings-update', array( 'settings' => $settings, 'dry_run' => true ) ); }
function t1_astra_apply( $settings ) {
	$dry = t1_astra_dry( $settings );
	if ( is_wp_error( $dry ) ) { return $dry; }
	return call( 'astra-settings-update', array( 'settings' => $settings, 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
}

check( 'both abilities use manage_options', 'manage_options' === WPCMCP_Module_Registry::definitions()[ WPT_PREFIX . 'site-settings-get' ]['capability'] && 'manage_options' === WPCMCP_Module_Registry::definitions()[ WPT_PREFIX . 'astra-settings-get' ]['capability'] );
check( 'writes have closed schemas and strict confirmation field', false === wp_get_ability( WPT_PREFIX . 'site-settings-update' )->get_input_schema()['additionalProperties'] && isset( wp_get_ability( WPT_PREFIX . 'site-settings-update' )->get_input_schema()['properties']['confirm'] ) );

$read = call( 'site-settings-get' );
check( 'core reads the six supported settings', ! is_wp_error( $read ) && array( 'blogname', 'blogdescription', 'site_icon', 'show_on_front', 'page_on_front', 'page_for_posts' ) === array_keys( $read['settings'] ), $read );
check( 'core read has a state hash', ! is_wp_error( $read ) && 64 === strlen( $read['state_hash'] ) );
check( 'core read requires manage_options', ( function () { $GLOBALS['wps']['denied'][] = 'manage_options'; $r = call( 'site-settings-get' ); array_pop( $GLOBALS['wps']['denied'] ); return is_wp_error( $r ); } )() );

foreach ( array(
	'empty patch' => array(),
	'unknown key' => array( 'custom_html' => 'x' ),
	'HTML title' => array( 'blogname' => '<b>Bad</b>' ),
	'non-integer homepage' => array( 'page_on_front' => '10' ),
	'unsupported front mode' => array( 'show_on_front' => 'posts-and-page' ),
	'bad page ID' => array( 'page_on_front' => 999 ),
	'non-page ID' => array( 'page_on_front' => 20 ),
	'unpublished page ID' => array( 'page_on_front' => 12 ),
	'trashed page ID' => array( 'page_on_front' => 13 ),
	'duplicate page IDs' => array( 'page_on_front' => 11 ),
	'missing static homepage' => array( 'page_on_front' => 0 ),
	'bad icon attachment' => array( 'site_icon' => 32 ),
	'trashed icon attachment' => array( 'site_icon' => 31 ),
) as $label => $patch ) {
	$input = array( 'settings' => $patch, 'dry_run' => true );
	if ( 'duplicate page IDs' === $label ) { $input['settings'] = array( 'page_on_front' => 11, 'page_for_posts' => 11 ); }
	if ( 'missing static homepage' === $label ) { $input['settings'] = array( 'show_on_front' => 'page', 'page_on_front' => 0 ); }
	check( "rejects $label", is_wp_error( call( 'site-settings-update', $input ) ) );
}
check( 'rejects string-only and empty non-required title forms', is_wp_error( call( 'site-settings-update', array( 'settings' => array( 'blogname' => '' ), 'dry_run' => true ) ) ) );
check( 'allows clearing an icon', ! is_wp_error( t1_site_apply( array( 'site_icon' => 0 ) ) ) && 0 === (int) get_option( 'site_icon' ) );

$dry = t1_site_dry( array( 'blogname' => 'Dry title' ) );
check( 'core dry run does not write', ! is_wp_error( $dry ) && 'Original title' === get_option( 'blogname' ) );
check( 'core apply requires strict confirmation', 'wpcmcp_confirmation_required' === code( call( 'site-settings-update', array( 'settings' => array( 'blogname' => 'No confirmation' ) ) ) ) );
$stale = t1_site_dry( array( 'blogname' => 'Fresh title' ) );
update_option( 'blogdescription', 'Concurrent edit' );
check( 'core rejects stale state hash', 'wpcmcp_edit_conflict' === code( call( 'site-settings-update', array( 'settings' => array( 'blogname' => 'Fresh title' ), 'confirm' => true, 'expected_state_hash' => $stale['state_hash'] ) ) ) );
update_option( 'blogdescription', 'Original tagline' );

$checkpoint_hash = call( 'site-settings-get' );
$GLOBALS['wps']['fail_insert'] = 'wpcmcp_state_cp';
$checkpoint_failure = call( 'site-settings-update', array( 'settings' => array( 'blogname' => 'No checkpoint' ), 'confirm' => true, 'expected_state_hash' => $checkpoint_hash['state_hash'] ) );
$GLOBALS['wps']['fail_insert'] = '';
check( 'checkpoint failure prevents a core settings write', 'wpcmcp_checkpoint_failed' === code( $checkpoint_failure ) && 'Original title' === get_option( 'blogname' ) );

$failed_after_first_option = false;
$fail_second_option = static function ( $key ) use ( &$failed_after_first_option ) {
	if ( ! $failed_after_first_option && 'blogdescription' === $key ) { $failed_after_first_option = true; throw new RuntimeException( 'injected partial write failure' ); }
};
add_action( 'wpcmcp_site_settings_option_updated', $fail_second_option, 10, 1 );
$partial_hash = call( 'site-settings-get' );
$partial_failure = call( 'site-settings-update', array( 'settings' => array( 'blogname' => 'Partial title', 'blogdescription' => 'Partial tagline' ), 'confirm' => true, 'expected_state_hash' => $partial_hash['state_hash'] ) );
remove_filter( 'wpcmcp_site_settings_option_updated', $fail_second_option, 10 );
check( 'partial core settings failure restores every changed option', 'wpcmcp_write_failed' === code( $partial_failure ) && true === err( $partial_failure, 'rolled_back' ) && 'Original title' === get_option( 'blogname' ) && 'Original tagline' === get_option( 'blogdescription' ), $partial_failure );

$before_core = call( 'site-settings-get' );
$core_write  = call( 'site-settings-update', array( 'settings' => array( 'blogname' => 'Updated title', 'blogdescription' => '' ), 'confirm' => true, 'expected_state_hash' => $before_core['state_hash'] ) );
check( 'core apply writes and reads back', ! is_wp_error( $core_write ) && true === $core_write['applied'] && 'Updated title' === get_option( 'blogname' ) && '' === get_option( 'blogdescription' ), $core_write );
check( 'core apply creates a checkpoint', ! is_wp_error( $core_write ) && $core_write['checkpoint_id'] > 0 );
check( 'core response does not expose checkpoint values', ! is_wp_error( $core_write ) && ! isset( $core_write['before'] ) && ! isset( $core_write['after'] ) );
$core_snapshot = WPCMCP_State_Checkpoint::load( $core_write['checkpoint_id'], 'site_settings', 'site' );
check( 'core checkpoint stores explicit presence and exact option values', is_array( $core_snapshot ) && true === $core_snapshot['options']['blogname']['exists'] && 'Original title' === $core_snapshot['options']['blogname']['value'] );
$all_audits = audits();
$audit = end( $all_audits );
check( 'core audit records hashes without site-setting values', is_array( $audit ) && 64 === strlen( $audit['before_hash'] ) && 64 === strlen( $audit['after_hash'] ) && false === strpos( wp_json_encode( $audit ), 'Updated title' ) );

$site_targets = apply_filters( 'wpcmcp_guardrail_resource_targets', null, 'site_settings', 'site' );
check( 'core guardrail scope includes site, public types and current front pages', is_array( $site_targets ) && ! empty( $site_targets['site'] ) && in_array( 10, $site_targets['posts'], true ) && in_array( 'page', $site_targets['types'], true ) );
$dry_targeted = t1_site_dry( array( 'page_for_posts' => 14 ) );
$ability_targets = apply_filters( 'wpcmcp_guardrail_targets', array() );
$resolved = call_user_func( $ability_targets[ WPT_PREFIX . 'site-settings-update' ], array( 'settings' => array( 'page_for_posts' => 14 ) ) );
check( 'core guardrail scope includes proposed posts page', is_array( $resolved ) && in_array( 14, $resolved['posts'], true ) && ! is_wp_error( $dry_targeted ) );

update_option( 'wpcmcp_guardrails', array( 'version' => 1, 'managed_code' => 'allow', 'rules' => array( array( 'id' => 'protect-front', 'type' => 'front_page', 'value' => null, 'note' => 'protect front' ) ) ) );
check( 'front-page guardrail blocks core settings apply', 'wpcmcp_guardrail_blocked' === code( t1_site_dry( array( 'blogname' => 'Blocked title' ) ) ) );
update_option( 'wpcmcp_guardrails', array( 'version' => 1, 'managed_code' => 'allow', 'rules' => array() ) );
$restore = call( 'checkpoint-restore', array( 'checkpoint_id' => $core_write['checkpoint_id'], 'dry_run' => true ) );
check( 'site settings checkpoint can be read for restore', ! is_wp_error( $restore ), $restore );
update_option( 'wpcmcp_guardrails', array( 'version' => 1, 'managed_code' => 'allow', 'rules' => array( array( 'id' => 'protect-front', 'type' => 'front_page', 'value' => null, 'note' => 'protect front' ) ) ) );
check( 'front-page guardrail blocks site settings restore', 'wpcmcp_guardrail_blocked' === code( call( 'checkpoint-restore', array( 'checkpoint_id' => $core_write['checkpoint_id'], 'dry_run' => true ) ) ) );
update_option( 'wpcmcp_guardrails', array( 'version' => 1, 'managed_code' => 'allow', 'rules' => array() ) );

delete_option( 'blogdescription' );
$absence_hash = call( 'site-settings-get' );
$absence_write = call( 'site-settings-update', array( 'settings' => array( 'blogname' => 'Absence test' ), 'confirm' => true, 'expected_state_hash' => $absence_hash['state_hash'] ) );
$absence_snapshot = WPCMCP_State_Checkpoint::load( $absence_write['checkpoint_id'], 'site_settings', 'site' );
check( 'core checkpoint uses an explicit absence marker', ! is_wp_error( $absence_write ) && false === $absence_snapshot['options']['blogdescription']['exists'] && null === $absence_snapshot['options']['blogdescription']['value'] );
update_option( 'blogdescription', 'Set after checkpoint' );
$absence_restore_dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $absence_write['checkpoint_id'], 'dry_run' => true ) );
$absence_restore = call( 'checkpoint-restore', array( 'checkpoint_id' => $absence_write['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $absence_restore_dry['state_hash'] ) );
$absent_description = new stdClass();
check( 'core restore removes an option that was absent at checkpoint time', ! is_wp_error( $absence_restore ) && get_option( 'blogdescription', $absent_description ) === $absent_description, $absence_restore );

$astra_read = call( 'astra-settings-get' );
check( 'Astra reads only its finite managed setting surface', ! is_wp_error( $astra_read ) && isset( $astra_read['settings']['body-font-family'], $astra_read['settings']['font-size-body'] ) && ! isset( $astra_read['settings']['unmanaged-sibling'] ), $astra_read );
check( 'Astra child theme is supported by the template check', 'astra' === get_template() && ! is_wp_error( $astra_read ) );
check( 'Astra rejects a missing secondary capability', ( function () { $GLOBALS['wps']['denied'][] = 'edit_theme_options'; $r = call( 'astra-settings-get' ); array_pop( $GLOBALS['wps']['denied'] ); return is_wp_error( $r ); } )() );
check( 'Astra write requires its secondary capability', ( function () { $GLOBALS['wps']['denied'][] = 'edit_theme_options'; $r = call( 'astra-settings-update', array( 'settings' => array( 'body-font-weight' => '500' ), 'dry_run' => true ) ); array_pop( $GLOBALS['wps']['denied'] ); return is_wp_error( $r ); } )() );
check( 'Astra rejects inactive themes', ( function () { $GLOBALS['t1_template'] = 'twentytwentyfive'; $r = call( 'astra-settings-get' ); unset( $GLOBALS['t1_template'] ); return is_wp_error( $r ); } )() );
check( 'Astra rejects versions below the reviewed control contract', ( function () { $GLOBALS['t1_astra_version'] = '4.14.4'; $r = call( 'astra-settings-get' ); unset( $GLOBALS['t1_astra_version'] ); return is_wp_error( $r ); } )() );
check( 'Astra read falls back to a legacy line-height option', ! is_wp_error( $astra_read ) && '1.3' === $astra_read['settings']['headings-font-extras.line-height'] );

foreach ( array(
	'unknown Astra control' => array( 'arbitrary-customizer-key' => 'x' ),
	'CSS injection' => array( 'body-font-family' => 'Arial;body{display:none}' ),
	'bad font weight' => array( 'body-font-weight' => '950' ),
	'bad responsive device' => array( 'font-size-body' => array( 'desktop' => 16, 'wide' => 18 ) ),
	'bad responsive unit' => array( 'font-size-h1' => array( 'desktop' => 40, 'desktop-unit' => 'calc' ) ),
	'bad sidebar enum' => array( 'site-sidebar-layout' => 'floating-sidebar' ),
	'bad container enum' => array( 'ast-site-content-layout' => 'arbitrary-layout' ),
	'bad line height' => array( 'body-font-extras.line-height' => '1.5em; color:red' ),
) as $label => $settings ) {
	check( "Astra rejects $label", is_wp_error( call( 'astra-settings-update', array( 'settings' => $settings, 'dry_run' => true ) ) ) );
}

$astra_dry = t1_astra_dry( array( 'font-size-body' => array( 'tablet' => 18, 'tablet-unit' => 'rem' ), 'body-font-extras.line-height' => '1.6' ) );
check( 'Astra dry run does not write', ! is_wp_error( $astra_dry ) && 16 === get_option( 'astra-settings' )['font-size-body']['desktop'] );
$astra_checkpoint_hash = t1_astra_dry( array( 'body-font-family' => 'Verdana' ) );
$GLOBALS['wps']['fail_insert'] = 'wpcmcp_state_cp';
$astra_checkpoint_failure = call( 'astra-settings-update', array( 'settings' => array( 'body-font-family' => 'Verdana' ), 'confirm' => true, 'expected_state_hash' => $astra_checkpoint_hash['state_hash'] ) );
$GLOBALS['wps']['fail_insert'] = '';
check( 'Astra checkpoint failure prevents an option update', 'wpcmcp_checkpoint_failed' === code( $astra_checkpoint_failure ) && 'Arial' === get_option( 'astra-settings' )['body-font-family'] );
$astra_partial = false;
$fail_astra_after_write = static function () use ( &$astra_partial ) { if ( ! $astra_partial ) { $astra_partial = true; throw new RuntimeException( 'injected Astra verification failure' ); } };
add_action( 'wpcmcp_astra_settings_option_updated', $fail_astra_after_write, 10, 0 );
$astra_failure_dry = t1_astra_dry( array( 'body-font-family' => 'Verdana' ) );
$astra_failure = call( 'astra-settings-update', array( 'settings' => array( 'body-font-family' => 'Verdana' ), 'confirm' => true, 'expected_state_hash' => $astra_failure_dry['state_hash'] ) );
remove_filter( 'wpcmcp_astra_settings_option_updated', $fail_astra_after_write, 10 );
check( 'Astra write failure restores managed values and preserves siblings', 'wpcmcp_write_failed' === code( $astra_failure ) && true === err( $astra_failure, 'rolled_back' ) && 'Arial' === get_option( 'astra-settings' )['body-font-family'] && 'untouched' === get_option( 'astra-settings' )['unmanaged-sibling']['token'], $astra_failure );
$astra_stale = t1_astra_dry( array( 'body-font-weight' => '500' ) );
$astra_option = get_option( 'astra-settings' );
$astra_option['concurrent-sibling'] = 'changed';
update_option( 'astra-settings', $astra_option );
check( 'Astra rejects a stale full-option fingerprint', 'wpcmcp_edit_conflict' === code( call( 'astra-settings-update', array( 'settings' => array( 'body-font-weight' => '500' ), 'confirm' => true, 'expected_state_hash' => $astra_stale['state_hash'] ) ) ) );
$astra_option = get_option( 'astra-settings' );
unset( $astra_option['concurrent-sibling'] );
update_option( 'astra-settings', $astra_option );
$astra_write = call( 'astra-settings-update', array( 'settings' => array( 'font-size-body' => array( 'tablet' => 18, 'tablet-unit' => 'rem' ), 'body-font-extras.line-height' => '1.6' ), 'confirm' => true, 'expected_state_hash' => $astra_dry['state_hash'] ) );
$astra_saved = get_option( 'astra-settings' );
check( 'Astra update preserves nested and top-level siblings', ! is_wp_error( $astra_write ) && 'kept' === $astra_saved['font-size-body']['custom-sibling'] && 'preserved' === $astra_saved['body-font-extras']['custom'] && '0.02em' === $astra_saved['body-font-extras']['letter-spacing'] && 'untouched' === $astra_saved['unmanaged-sibling']['token'], $astra_saved );
check( 'Astra update refreshes options and generated CSS', ! is_wp_error( $astra_write ) && Astra_Theme_Options::$refreshes > 0 && $GLOBALS['t1_css_invalidations'] > 0 );
check( 'Astra checkpoint has redacted public values', ! is_wp_error( $astra_write ) && ! isset( $astra_write['before']['settings'] ) );

$astra_cp = WPCMCP_State_Checkpoint::load( $astra_write['checkpoint_id'], 'astra_settings', 'site' );
check( 'Astra checkpoint stores exact managed paths and explicit absence', is_array( $astra_cp ) && isset( $astra_cp['managed'] ) && array_key_exists( 'exists', $astra_cp['managed']['headings-font-family'] ) );
$manual_astra_restore = call( 'checkpoint-restore', array( 'checkpoint_id' => $astra_write['checkpoint_id'], 'dry_run' => true ) );
check( 'Astra restore dry run succeeds', ! is_wp_error( $manual_astra_restore ), $manual_astra_restore );
$cache_count_before_restore = $GLOBALS['t1_css_invalidations'];
$manual_astra_restored = call( 'checkpoint-restore', array( 'checkpoint_id' => $astra_write['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $manual_astra_restore['state_hash'] ) );
$restored_option = get_option( 'astra-settings' );
check( 'Astra restore returns managed paths to their checkpoint values', ! is_wp_error( $manual_astra_restored ) && '' === $restored_option['font-size-body']['tablet'] && 'px' === $restored_option['font-size-body']['tablet-unit'] && '1.5' === $restored_option['body-font-extras']['line-height'], $manual_astra_restored );
check( 'Astra restore preserves nested siblings and invalidates CSS', 'preserved' === $restored_option['body-font-extras']['custom'] && 'untouched' === $restored_option['unmanaged-sibling']['token'] && $GLOBALS['t1_css_invalidations'] > $cache_count_before_restore );

$missing_option_before = get_option( 'astra-settings' );
$settings_with_absence = array( 'headings-font-family' => 'Georgia' );
$write_missing = t1_astra_apply( $settings_with_absence );
check( 'Astra can add a previously missing managed key', ! is_wp_error( $write_missing ) && 'Georgia' === get_option( 'astra-settings' )['headings-font-family'] );
check( 'Astra updates leave unrelated option data intact', is_array( $missing_option_before ) && 'untouched' === get_option( 'astra-settings' )['unmanaged-sibling']['token'] );
$missing_restore_dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $write_missing['checkpoint_id'], 'dry_run' => true ) );
$missing_restore = call( 'checkpoint-restore', array( 'checkpoint_id' => $write_missing['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $missing_restore_dry['state_hash'] ) );
check( 'Astra restore removes a key that was absent at checkpoint time', ! is_wp_error( $missing_restore ) && ! array_key_exists( 'headings-font-family', get_option( 'astra-settings' ) ), $missing_restore );

check( 'no T1 module grants service capabilities', array() === WPCMCP_Module_Registry::service_caps() );
finish();
