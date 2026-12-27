<?php
/** CP1: Cache purge for LiteSpeed Cache and WP Rocket. Task: docs/tasks/CP1.md */
require __DIR__ . '/../lib/harness.php';

/* Missing core and plugin helpers stubbed locally (do not edit tests/lib/). */
$GLOBALS['cp1_url_map']      = array();
$GLOBALS['cp1_transients']   = array();
$GLOBALS['cp1_litespeed']    = array( 'post' => array(), 'url' => array(), 'all' => 0 );
$GLOBALS['cp1_rocket']       = array( 'post' => array(), 'files' => array(), 'domain' => 0 );
$GLOBALS['cp1_rocket_throw'] = false;

function cp1_reset_spies() {
	$GLOBALS['cp1_litespeed']    = array( 'post' => array(), 'url' => array(), 'all' => 0 );
	$GLOBALS['cp1_rocket']       = array( 'post' => array(), 'files' => array(), 'domain' => 0 );
	$GLOBALS['cp1_rocket_throw'] = false;
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( (string) $url, $component );
}

function url_to_postid( $url ) {
	$key = (string) $url;
	return isset( $GLOBALS['cp1_url_map'][ $key ] ) ? (int) $GLOBALS['cp1_url_map'][ $key ] : 0;
}

function site_url( $path = '' ) {
	return home_url( $path );
}

function get_transient( $transient ) {
	if ( ! isset( $GLOBALS['cp1_transients'][ $transient ] ) ) {
		return false;
	}
	$entry = $GLOBALS['cp1_transients'][ $transient ];
	if ( $entry['expires'] > 0 && $entry['expires'] < time() ) {
		unset( $GLOBALS['cp1_transients'][ $transient ] );
		return false;
	}
	return $entry['value'];
}

function set_transient( $transient, $value, $expiration = 0 ) {
	$GLOBALS['cp1_transients'][ $transient ] = array(
		'value'   => $value,
		'expires' => $expiration > 0 ? time() + (int) $expiration : 0,
	);
	return true;
}

function delete_transient( $transient ) {
	unset( $GLOBALS['cp1_transients'][ $transient ] );
	return true;
}

function rocket_clean_post( $post_id ) {
	if ( ! empty( $GLOBALS['cp1_rocket_throw'] ) ) {
		throw new RuntimeException( 'Secret internal path /var/www/cache failed' );
	}
	$GLOBALS['cp1_rocket']['post'][] = (int) $post_id;
}

function rocket_clean_files( $urls ) {
	$GLOBALS['cp1_rocket']['files'][] = $urls;
}

function rocket_clean_domain() {
	$GLOBALS['cp1_rocket']['domain']++;
}

add_action(
	'litespeed_purge_post',
	static function ( $post_id ) {
		$GLOBALS['cp1_litespeed']['post'][] = (int) $post_id;
	}
);
add_action(
	'litespeed_purge_url',
	static function ( $url ) {
		$GLOBALS['cp1_litespeed']['url'][] = (string) $url;
	}
);
add_action(
	'litespeed_purge_all',
	static function () {
		$GLOBALS['cp1_litespeed']['all']++;
	}
);

/* Load cache-purge module and verify manifest. */
load_module( 'cache-purge' );
manifest_check( 'cache-purge' );

/* Verify cache-purge-all description warns about CSS/JS, object cache, and OPcache. */
$all_ability = wp_get_ability( WPT_PREFIX . 'cache-purge-all' );
$all_desc    = $all_ability ? strtolower( $all_ability->get_description() ) : '';
check(
	'cache-purge-all description mentions CSS/JS, object cache, and OPcache',
	false !== strpos( $all_desc, 'css' )
		&& false !== strpos( $all_desc, 'object cache' )
		&& false !== strpos( $all_desc, 'opcache' ),
	$all_desc
);

/* Verify guardrail targets filter registers both abilities with empty posts, types, and areas. */
$gr_targets = apply_filters( 'wpcmcp_guardrail_targets', array() );
check(
	'wpcmcp_guardrail_targets registers cache-purge and cache-purge-all',
	isset( $gr_targets[ WPT_PREFIX . 'cache-purge' ], $gr_targets[ WPT_PREFIX . 'cache-purge-all' ] )
		&& is_callable( $gr_targets[ WPT_PREFIX . 'cache-purge' ] )
		&& is_callable( $gr_targets[ WPT_PREFIX . 'cache-purge-all' ] ),
	array_keys( is_array( $gr_targets ) ? $gr_targets : array() )
);
if ( isset( $gr_targets[ WPT_PREFIX . 'cache-purge' ] ) && is_callable( $gr_targets[ WPT_PREFIX . 'cache-purge' ] ) ) {
	$resolved = call_user_func( $gr_targets[ WPT_PREFIX . 'cache-purge' ], array( 'post_ids' => array( 10 ) ) );
	check(
		'cache-purge guardrail target has empty posts, types, and areas',
		array( 'posts' => array(), 'types' => array(), 'areas' => array() ) === $resolved,
		$resolved
	);
}
if ( isset( $gr_targets[ WPT_PREFIX . 'cache-purge-all' ] ) && is_callable( $gr_targets[ WPT_PREFIX . 'cache-purge-all' ] ) ) {
	$resolved_all = call_user_func( $gr_targets[ WPT_PREFIX . 'cache-purge-all' ], array() );
	check(
		'cache-purge-all guardrail target has empty posts, types, and areas',
		array( 'posts' => array(), 'types' => array(), 'areas' => array() ) === $resolved_all,
		$resolved_all
	);
}

/* 1. None active: no fatal error, both providers not_active, audited as maintenance. */
wps_reset();
cp1_reset_spies();
$GLOBALS['cp1_transients'] = array();
wps_post( 10, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'صفحة "الاختبار" \\ الأول' ) );

$r_none = call( 'cache-purge', array( 'post_ids' => array( 10 ), 'confirm' => true ) );
check( 'none active returns valid answer without error', ! is_wp_error( $r_none ) && is_array( $r_none ), $r_none );
check(
	'none active reports both providers not_active and no warnings',
	isset( $r_none['providers'] )
		&& 'not_active' === $r_none['providers']['litespeed']
		&& 'not_active' === $r_none['providers']['wp_rocket']
		&& array() === $r_none['warnings'],
	$r_none
);
check( 'none active never calls LiteSpeed or WP Rocket', array() === $GLOBALS['cp1_litespeed']['post'] && array() === $GLOBALS['cp1_rocket']['post'] );
check( 'none active is audited with operation maintenance', 'maintenance' === last_audit( 'operation_type' ), last_audit( 'operation_type' ) );
check( 'response never contains literal purged status', false === strpos( wp_json_encode( $r_none ), '"purged"' ) );

/* Activate both LiteSpeed Cache and WP Rocket for remaining tests. */
define( 'LSCWP_V', '6.5.2' );
define( 'WP_ROCKET_VERSION', '3.17.1' );

/* 2. Both plugins active: both are called with right IDs and URLs, and two_page_caches warning is present. */
wps_reset();
cp1_reset_spies();
$GLOBALS['cp1_transients'] = array();
wps_post( 20, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
wps_post( 21, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
$GLOBALS['cp1_url_map'] = array(
	'https://example.test/about/' => 21,
);

$r_both = call(
	'cache-purge',
	array(
		'post_ids' => array( 20 ),
		'urls'     => array( 'https://example.test/about/', 'https://example.test/' ),
		'confirm'  => true,
	)
);
check( 'both active returns valid answer', ! is_wp_error( $r_both ) && is_array( $r_both ), $r_both );
check(
	'both active reports requested for both providers',
	'requested' === $r_both['providers']['litespeed'] && 'requested' === $r_both['providers']['wp_rocket'],
	$r_both['providers']
);
check(
	'both active includes two_page_caches warning',
	in_array( 'two_page_caches', $r_both['warnings'], true ),
	$r_both['warnings']
);
check(
	'LiteSpeed called with post ID 20 and both URLs',
	array( 20 ) === $GLOBALS['cp1_litespeed']['post']
		&& in_array( 'https://example.test/about/', $GLOBALS['cp1_litespeed']['url'], true )
		&& in_array( 'https://example.test/', $GLOBALS['cp1_litespeed']['url'], true ),
	$GLOBALS['cp1_litespeed']
);
check(
	'WP Rocket called with post ID 20 and both URLs',
	array( 20 ) === $GLOBALS['cp1_rocket']['post']
		&& ! empty( $GLOBALS['cp1_rocket']['files'] )
		&& in_array( 'https://example.test/about/', $GLOBALS['cp1_rocket']['files'][0], true )
		&& in_array( 'https://example.test/', $GLOBALS['cp1_rocket']['files'][0], true ),
	$GLOBALS['cp1_rocket']
);

/* Dry run lists URLs and providers without calling purge hooks/functions. */
cp1_reset_spies();
$r_dry = call(
	'cache-purge',
	array(
		'post_ids' => array( 20 ),
		'urls'     => array( 'https://example.test/' ),
		'dry_run'  => true,
	)
);
check( 'dry_run returns valid answer without confirm', ! is_wp_error( $r_dry ) && true === $r_dry['dry_run'], $r_dry );
check( 'dry_run lists URLs and providers', ! empty( $r_dry['urls'] ) && isset( $r_dry['providers']['litespeed'], $r_dry['providers']['wp_rocket'] ), $r_dry );
check( 'dry_run calls neither LiteSpeed nor WP Rocket', array() === $GLOBALS['cp1_litespeed']['post'] && array() === $GLOBALS['cp1_litespeed']['url'] && array() === $GLOBALS['cp1_rocket']['post'] && array() === $GLOBALS['cp1_rocket']['files'] );

/* 3. Foreign host, //evil.test, https://site.test@evil.test, another port, wildcard, fragment: refused, nothing called. */
$bad_urls = array(
	'foreign host'       => 'https://evil.test/page/',
	'scheme-relative'    => '//evil.test/page/',
	'userinfo spoof'     => 'https://example.test@evil.test/page/',
	'another port'       => 'https://example.test:8080/about/',
	'wildcard'           => 'https://example.test/about/*',
	'fragment'           => 'https://example.test/about/#section',
	'unresolved url'     => 'https://example.test/does-not-exist/',
);
foreach ( $bad_urls as $label => $bad_url ) {
	cp1_reset_spies();
	$r_bad = call( 'cache-purge', array( 'urls' => array( $bad_url ), 'confirm' => true ) );
	check( "bad URL ($label) is refused", is_wp_error( $r_bad ), $r_bad );
	check( "bad URL ($label) calls nothing", array() === $GLOBALS['cp1_litespeed']['url'] && array() === $GLOBALS['cp1_rocket']['files'] );
}

/* 4. 21 targets: refused, nothing called. */
cp1_reset_spies();
$twenty_one_ids = array();
for ( $i = 1; $i <= 21; $i++ ) {
	$pid = 100 + $i;
	wps_post( $pid, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
	$twenty_one_ids[] = $pid;
}
$r_21 = call( 'cache-purge', array( 'post_ids' => $twenty_one_ids, 'confirm' => true ) );
check( '21 targets are refused', is_wp_error( $r_21 ), $r_21 );
check( '21 targets call nothing', array() === $GLOBALS['cp1_litespeed']['post'] && array() === $GLOBALS['cp1_rocket']['post'] );

/* Also 10 post_ids + 11 urls = 21 combined targets: refused. */
cp1_reset_spies();
$r_21_mix = call(
	'cache-purge',
	array(
		'post_ids' => array_slice( $twenty_one_ids, 0, 10 ),
		'urls'     => array_fill( 0, 11, 'https://example.test/' ),
		'confirm'  => true,
	)
);
check( '21 combined post_ids + urls are refused', is_wp_error( $r_21_mix ), $r_21_mix );
check( '21 combined targets call nothing', array() === $GLOBALS['cp1_litespeed']['post'] && array() === $GLOBALS['cp1_rocket']['post'] );

/* 5. One post of three is not editable: refused before any purge. */
cp1_reset_spies();
wps_post( 31, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
wps_post( 32, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
wps_post( 33, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
$GLOBALS['wps']['denied'] = array( 'edit_post:32' );

$r_uneditable = call( 'cache-purge', array( 'post_ids' => array( 31, 32, 33 ), 'confirm' => true ) );
check( 'one non-editable post of three is refused', is_wp_error( $r_uneditable ), $r_uneditable );
check( 'nothing is purged when one post is not editable', array() === $GLOBALS['cp1_litespeed']['post'] && array() === $GLOBALS['cp1_rocket']['post'] );
$GLOBALS['wps']['denied'] = array();

/* 6. WPML translation on its own domain: included. */
define( 'ICL_SITEPRESS_VERSION', '4.6.13' );
cp1_reset_spies();
wps_post( 40, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'English Page' ) );
wps_post( 41, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'الصفحة العربية' ) );
wps_post( 42, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Restricted Translation' ) );
$GLOBALS['wps']['denied'] = array( 'edit_post:42' );

add_filter(
	'wpml_active_languages',
	static function () {
		return array(
			'en' => array( 'language_code' => 'en', 'url' => 'https://example.test/' ),
			'ar' => array( 'language_code' => 'ar', 'url' => 'https://ar.example.test/' ),
			'fr' => array( 'language_code' => 'fr', 'url' => 'https://fr.example.test/' ),
		);
	}
);
add_filter(
	'wpml_element_type',
	static function ( $type ) {
		return 'post_' . $type;
	}
);
add_filter(
	'wpml_element_trid',
	static function ( $trid, $element_id ) {
		return in_array( (int) $element_id, array( 40, 41, 42 ), true ) ? 900 : null;
	},
	10,
	2
);
add_filter(
	'wpml_get_element_translations',
	static function ( $rows, $trid ) {
		if ( 900 !== (int) $trid ) {
			return array();
		}
		return array(
			'en' => (object) array( 'element_id' => 40, 'language_code' => 'en', 'original' => 1 ),
			'ar' => (object) array( 'element_id' => 41, 'language_code' => 'ar', 'original' => 0 ),
			'fr' => (object) array( 'element_id' => 42, 'language_code' => 'fr', 'original' => 0 ),
		);
	},
	10,
	2
);
add_filter(
	'wpml_permalink',
	static function ( $url, $lang = '' ) {
		if ( 'ar' === $lang ) {
			return 'https://ar.example.test/arabic-page/';
		}
		if ( 'fr' === $lang ) {
			return 'https://fr.example.test/french-page/';
		}
		return $url;
	},
	10,
	2
);

$r_wpml = call( 'cache-purge', array( 'post_ids' => array( 40 ), 'confirm' => true ) );
check( 'WPML purge succeeds', ! is_wp_error( $r_wpml ) && is_array( $r_wpml ), $r_wpml );
check(
	'editable WPML translation on its own domain is included and purged',
	in_array( 'https://ar.example.test/arabic-page/', $r_wpml['urls'], true )
		&& in_array( 'https://ar.example.test/arabic-page/', $GLOBALS['cp1_litespeed']['url'], true )
		&& ! empty( $GLOBALS['cp1_rocket']['files'] )
		&& in_array( 'https://ar.example.test/arabic-page/', $GLOBALS['cp1_rocket']['files'][0], true ),
	array( 'urls' => $r_wpml['urls'], 'ls' => $GLOBALS['cp1_litespeed'], 'rocket' => $GLOBALS['cp1_rocket'] )
);
check(
	'non-editable WPML translation is excluded',
	! in_array( 'https://fr.example.test/french-page/', $r_wpml['urls'], true ),
	$r_wpml['urls']
);
$GLOBALS['wps']['denied'] = array();

/* Explicit URL on active WPML domain is allowed when editable. */
cp1_reset_spies();
$GLOBALS['cp1_url_map']['https://ar.example.test/arabic-page/'] = 41;
$r_wpml_url = call( 'cache-purge', array( 'urls' => array( 'https://ar.example.test/arabic-page/' ), 'confirm' => true ) );
check( 'explicit URL on active WPML domain is allowed', ! is_wp_error( $r_wpml_url ), $r_wpml_url );

/* 7. rocket_clean_post throws: wp_rocket is failed, LiteSpeed still runs, audited. */
cp1_reset_spies();
$GLOBALS['cp1_rocket_throw'] = true;
$audit_count_before          = count( audits() );
$r_throw                     = call( 'cache-purge', array( 'post_ids' => array( 20 ), 'confirm' => true ) );
check( 'rocket_clean_post throwing still returns structured response', ! is_wp_error( $r_throw ) && is_array( $r_throw ), $r_throw );
check(
	'wp_rocket reports failed and litespeed still runs as requested',
	'failed' === $r_throw['providers']['wp_rocket']
		&& 'requested' === $r_throw['providers']['litespeed']
		&& array( 20 ) === $GLOBALS['cp1_litespeed']['post'],
	array( 'providers' => $r_throw['providers'], 'ls' => $GLOBALS['cp1_litespeed'] )
);
check( 'exception message is not leaked in response', false === strpos( wp_json_encode( $r_throw ), '/var/www/cache' ) );
check(
	'provider failure is audited with operation maintenance',
	count( audits() ) === $audit_count_before + 1 && 'maintenance' === last_audit( 'operation_type' ),
	last_audit( 'operation_type' )
);

/* 8. cache-purge-all twice: first succeeds, second is refused with retry_after. */
cp1_reset_spies();
$GLOBALS['cp1_transients'] = array();
$r_all_1                   = call( 'cache-purge-all', array( 'confirm' => true ) );
check( 'first cache-purge-all succeeds', ! is_wp_error( $r_all_1 ) && is_array( $r_all_1 ), $r_all_1 );
check(
	'first cache-purge-all calls both providers',
	1 === $GLOBALS['cp1_litespeed']['all']
		&& 1 === $GLOBALS['cp1_rocket']['domain']
		&& 'requested' === $r_all_1['providers']['litespeed']
		&& 'requested' === $r_all_1['providers']['wp_rocket'],
	array( 'ls' => $GLOBALS['cp1_litespeed'], 'rocket' => $GLOBALS['cp1_rocket'], 'resp' => $r_all_1 )
);
check( 'cache-purge-all is audited with operation maintenance', 'maintenance' === last_audit( 'operation_type' ), last_audit( 'operation_type' ) );

$r_all_2 = call( 'cache-purge-all', array( 'confirm' => true ) );
check( 'second cache-purge-all within 5 minutes is refused', is_wp_error( $r_all_2 ), $r_all_2 );
$retry_after = err( $r_all_2, 'retry_after' );
check( 'second cache-purge-all returns positive retry_after', is_int( $retry_after ) && $retry_after > 0 && $retry_after <= 300, $retry_after );
check( 'second cache-purge-all does not invoke providers again', 1 === $GLOBALS['cp1_litespeed']['all'] && 1 === $GLOBALS['cp1_rocket']['domain'] );

/* 9. Without confirm: nothing called. Service role cannot call cache-purge-all. */
cp1_reset_spies();
$GLOBALS['cp1_transients'] = array();
$r_no_confirm              = call( 'cache-purge', array( 'post_ids' => array( 20 ) ) );
check( 'cache-purge without confirm is refused', 'wpcmcp_confirmation_required' === code( $r_no_confirm ), $r_no_confirm );
check( 'cache-purge without confirm calls nothing', array() === $GLOBALS['cp1_litespeed']['post'] && array() === $GLOBALS['cp1_rocket']['post'] );

$r_all_no_confirm = call( 'cache-purge-all', array() );
check( 'cache-purge-all without confirm is refused', 'wpcmcp_confirmation_required' === code( $r_all_no_confirm ), $r_all_no_confirm );
check( 'cache-purge-all without confirm calls nothing', 0 === $GLOBALS['cp1_litespeed']['all'] && 0 === $GLOBALS['cp1_rocket']['domain'] );

/* Service role check: ensure_role() capabilities do not include manage_options. */
WPCMCP_Roles::ensure_role();
$service_role           = get_role( WPCMCP_Roles::ROLE );
$service_caps           = $service_role ? array_keys( array_filter( $service_role->capabilities ) ) : array();
$GLOBALS['wps']['caps'] = array_merge( $service_caps, array( 'edit_post' ) ); // wp-stubs does not run map_meta_cap for edit_post -> edit_pages.
$r_service_all          = call( 'cache-purge-all', array( 'confirm' => true ) );
check( 'service role does not have manage_options', ! in_array( 'manage_options', $service_caps, true ), $service_caps );
check( 'service role cannot call cache-purge-all', 'ability_invalid_permissions' === code( $r_service_all ), $r_service_all );
check( 'service role can call cache-purge', ! is_wp_error( call( 'cache-purge', array( 'post_ids' => array( 20 ), 'confirm' => true ) ) ) );

finish();
