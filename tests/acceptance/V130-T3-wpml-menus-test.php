<?php
/**
 * V130-T3: WPML Menu Translation (wpml-menu-translations-get, wpml-menu-link).
 * Runs against local in-memory WordPress + WPML menu stubs.
 */
require __DIR__ . '/../lib/harness.php';

load_foundation();
foreach ( array( 'checkpoint-info', 'guardrails', 'rollback', 'wpml-menus' ) as $slug ) {
	need( "modules/$slug/module.php" );
	$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
	check( "module $slug loads", true === $r, $r );
}
WPCMCP_Module_Registry::boot();
WPCMCP_Module_Registry::register_abilities();

$manifest_file = dirname( __DIR__ ) . '/manifest/wpml-menus.txt';
$manifest_want = preg_split( '/\s+/', trim( file_get_contents( $manifest_file ) ), -1, PREG_SPLIT_NO_EMPTY );
$manifest_have = array_column( WPCMCP_WPML_Menus::abilities(), 'name' );
sort( $manifest_want );
sort( $manifest_have );
check( 'tests/manifest/wpml-menus.txt lists exactly wpml-menus abilities', $manifest_want === $manifest_have, $manifest_have );

/* Elevated capabilities must stay out of service_caps. */
check( 'edit_theme_options is not in service cap allowlist', ! in_array( 'edit_theme_options', WPCMCP_Module_Registry::SERVICE_CAP_ALLOWLIST, true ) );
check( 'wpml_manage_navigation is not in service cap allowlist', ! in_array( 'wpml_manage_navigation', WPCMCP_Module_Registry::SERVICE_CAP_ALLOWLIST, true ) );

/* 1. WPML inactive -> 409 wpcmcp_wpml_inactive. */
$r = call( 'wpml-menu-translations-get', array( 'menu_id' => 10 ) );
check( 'get fails when WPML is inactive', 'wpcmcp_wpml_inactive' === code( $r ) && 409 === err( $r, 'status' ), $r );
$r = call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'ar', 'dry_run' => true ) );
check( 'link fails when WPML is inactive', 'wpcmcp_wpml_inactive' === code( $r ) && 409 === err( $r, 'status' ), $r );

define( 'ICL_SITEPRESS_VERSION', '4.8.0' );

/* Local WPML nav-menu stub state. */
$GLOBALS['t3_menus'] = array(
	'wpml'                => array(), // keyed by term_taxonomy_id => array( trid, language_code, source_language_code )
	'seen_trid_ids'       => array(),
	'seen_trid_types'     => array(),
	'seen_details_ids'    => array(),
	'seen_details_types'  => array(),
	'seen_set_calls'      => array(),
	'ignore_set'          => false,
	'native_auth_allowed' => true,
	'broken_groups'       => array(), // trids whose group read returns nothing
	'current_lang'        => 'en',
	'seen_langs'          => array(),
);
add_filter( 'wpml_current_language', static function () { return $GLOBALS['t3_menus']['current_lang']; } );
add_action( 'wpml_switch_language', static function ( $code ) { $GLOBALS['t3_menus']['current_lang'] = null === $code ? 'en' : $code; } );

function t3_add_nav_menu( $term_id, $tt_id, $name, $slug, $taxonomy = 'nav_menu' ) {
	$GLOBALS['wps']['menus'][ (int) $term_id ] = (object) array(
		'term_id'          => (int) $term_id,
		'term_taxonomy_id' => (int) $tt_id,
		'name'             => (string) $name,
		'slug'             => (string) $slug,
		'taxonomy'         => (string) $taxonomy,
		'count'            => 0,
	);
}

function t3_add_menu_item( $menu_term_id, $item_id, $title, $order = 1 ) {
	$GLOBALS['wps']['menu_items'][ (int) $menu_term_id ][] = new WP_Post(
		array(
			'ID'          => (int) $item_id,
			'post_type'   => 'nav_menu_item',
			'post_status' => 'publish',
			'post_title'  => (string) $title,
			'menu_order'  => (int) $order,
		)
	);
}

function t3_set_wpml_menu( $tt_id, $trid, $lang, $source_lang = null ) {
	$GLOBALS['t3_menus']['wpml'][ (int) $tt_id ] = array(
		'trid'                 => (int) $trid,
		'language_code'        => (string) $lang,
		'source_language_code' => $source_lang,
	);
}

/* Active languages & native auth filter. */
add_filter(
	'wpml_active_languages',
	static function () {
		return array(
			'en' => array( 'language_code' => 'en', 'native_name' => 'English' ),
			'ar' => array( 'language_code' => 'ar', 'native_name' => 'العربية' ),
			'fr' => array( 'language_code' => 'fr', 'native_name' => 'Français' ),
		);
	}
);
add_filter(
	'wpml_user_can_manage_nav_menu_translations',
	static function ( $allowed ) {
		return $allowed && ! empty( $GLOBALS['t3_menus']['native_auth_allowed'] );
	}
);

/* WPML hooks verifying term_taxonomy_id and exact element_type formats. */
add_filter(
	'wpml_element_type',
	static function ( $type ) {
		return 'nav_menu' === $type ? 'tax_nav_menu' : 'post_' . $type;
	}
);
add_filter(
	'wpml_element_trid',
	static function ( $trid, $element_id, $element_type ) {
		$GLOBALS['t3_menus']['seen_trid_ids'][]   = (int) $element_id;
		$GLOBALS['t3_menus']['seen_trid_types'][] = (string) $element_type;
		$GLOBALS['t3_menus']['seen_langs'][]      = $GLOBALS['t3_menus']['current_lang'];
		if ( 'tax_nav_menu' !== $element_type ) {
			return null;
		}
		return isset( $GLOBALS['t3_menus']['wpml'][ (int) $element_id ] ) ? $GLOBALS['t3_menus']['wpml'][ (int) $element_id ]['trid'] : null;
	},
	10,
	3
);
add_filter(
	'wpml_get_element_translations',
	static function ( $rows, $trid, $element_type ) {
		if ( 'tax_nav_menu' !== $element_type || in_array( (int) $trid, $GLOBALS['t3_menus']['broken_groups'], true ) ) {
			return array();
		}
		$out = array();
		foreach ( $GLOBALS['t3_menus']['wpml'] as $tt_id => $row ) {
			if ( (int) $row['trid'] !== (int) $trid ) {
				continue;
			}
			$out[ $row['language_code'] ] = (object) array(
				'element_id'           => (string) $tt_id,
				'language_code'        => $row['language_code'],
				'source_language_code' => $row['source_language_code'],
				'original'             => null === $row['source_language_code'] ? '1' : '0',
			);
		}
		return $out;
	},
	10,
	3
);
add_filter(
	'wpml_element_language_details',
	static function ( $details, $args ) {
		$tt_id = isset( $args['element_id'] ) ? (int) $args['element_id'] : 0;
		$etype = isset( $args['element_type'] ) ? (string) $args['element_type'] : '';
		$GLOBALS['t3_menus']['seen_details_ids'][]   = $tt_id;
		$GLOBALS['t3_menus']['seen_details_types'][] = $etype;
		if ( 'nav_menu' !== $etype ) {
			return null;
		}
		$row = isset( $GLOBALS['t3_menus']['wpml'][ $tt_id ] ) ? $GLOBALS['t3_menus']['wpml'][ $tt_id ] : null;
		return $row ? (object) array(
			'language_code'        => $row['language_code'],
			'source_language_code' => $row['source_language_code'],
			'trid'                 => $row['trid'],
		) : null;
	},
	10,
	2
);
add_action(
	'wpml_set_element_language_details',
	static function ( $args ) {
		$GLOBALS['t3_menus']['seen_set_calls'][] = $args;
		if ( ! empty( $GLOBALS['t3_menus']['ignore_set'] ) ) {
			return;
		}
		if ( 'tax_nav_menu' !== ( $args['element_type'] ?? '' ) ) {
			return;
		}
		$tt_id = (int) $args['element_id'];
		$GLOBALS['t3_menus']['wpml'][ $tt_id ] = array(
			'trid'                 => (int) $args['trid'],
			'language_code'        => (string) $args['language_code'],
			'source_language_code' => array_key_exists( 'source_language_code', $args ) ? $args['source_language_code'] : null,
		);
	}
);

/* Seed menus with DISTINCT term_id vs term_taxonomy_id! */
t3_add_nav_menu( 10, 1010, 'Main EN', 'main-en' );
t3_add_nav_menu( 11, 1011, 'Main FR', 'main-fr' );
t3_add_nav_menu( 20, 1020, 'Main AR Standalone', 'main-ar' );
t3_add_nav_menu( 30, 1030, 'Other Group EN', 'other-en' );
t3_add_nav_menu( 31, 1031, 'Other Group AR', 'other-ar' );
t3_add_nav_menu( 40, 1040, 'Unassigned AR', 'unassigned-ar' );
t3_add_nav_menu( 50, 1050, 'Wrong Tax Term', 'wrong-tax', 'category' );

t3_add_menu_item( 10, 901, 'Home', 1 );
t3_add_menu_item( 10, 902, 'About', 2 );
t3_add_menu_item( 20, 903, 'الرئيسية', 1 );
$GLOBALS['wps']['locations'] = array( 'primary' => 10, 'mobile' => 20 );

/* Group 700: Main EN (10/1010) + Main FR (11/1011). */
t3_set_wpml_menu( 1010, 700, 'en', null );
t3_set_wpml_menu( 1011, 700, 'fr', 'en' );
/* Group 701: Standalone Main AR (20/1020). */
t3_set_wpml_menu( 1020, 701, 'ar', null );
/* Group 702: Populated group with 2 members (30/1030, 31/1031). */
t3_set_wpml_menu( 1030, 702, 'en', null );
t3_set_wpml_menu( 1031, 702, 'ar', 'en' );
/* Menu 40 (1040) is unassigned. */

/* 2. Capability checks. */
$GLOBALS['wps']['denied'] = array( 'edit_theme_options' );
check( 'get denied without edit_theme_options', 'ability_invalid_permissions' === code( call( 'wpml-menu-translations-get', array( 'menu_id' => 10 ) ) ) );
check( 'link denied without edit_theme_options', 'ability_invalid_permissions' === code( call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'ar', 'dry_run' => true ) ) ) );

$GLOBALS['wps']['denied'] = array( 'wpml_manage_navigation' );
$r = call( 'wpml-menu-translations-get', array( 'menu_id' => 10 ) );
check( 'get denied without wpml_manage_navigation', 'wpcmcp_forbidden' === code( $r ) && 403 === err( $r, 'status' ), $r );
$r = call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'ar', 'dry_run' => true ) );
check( 'link denied without wpml_manage_navigation', 'wpcmcp_forbidden' === code( $r ) && 403 === err( $r, 'status' ), $r );
$GLOBALS['wps']['denied'] = array();

$GLOBALS['t3_menus']['native_auth_allowed'] = false;
$r = call( 'wpml-menu-translations-get', array( 'menu_id' => 10 ) );
check( 'get denied when native menu auth fails', 'wpcmcp_forbidden' === code( $r ) && 403 === err( $r, 'status' ), $r );
$GLOBALS['t3_menus']['native_auth_allowed'] = true;

/* 3. Read translations: term_id -> term_taxonomy_id conversion & exact WPML element_type formats. */
$got = call( 'wpml-menu-translations-get', array( 'menu_id' => 10 ) );
check( 'get returns menu metadata, group translations, missing languages, and state_hash', ! is_wp_error( $got ) && 10 === ( $got['menu']['menu_id'] ?? 0 ) && 1010 === ( $got['menu']['term_taxonomy_id'] ?? 0 ) && 700 === ( $got['menu']['trid'] ?? 0 ) && 'en' === ( $got['menu']['language'] ?? '' ) && array( 'ar' ) === ( $got['missing_languages'] ?? array() ) && ! empty( $got['state_hash'] ), $got );
check( 'WPML trid filter received term_taxonomy_id (1010) and tax_nav_menu', in_array( 1010, $GLOBALS['t3_menus']['seen_trid_ids'], true ) && ! in_array( 10, $GLOBALS['t3_menus']['seen_trid_ids'], true ) && in_array( 'tax_nav_menu', $GLOBALS['t3_menus']['seen_trid_types'], true ), $GLOBALS['t3_menus'] );
check( 'WPML details filter received term_taxonomy_id (1010) and nav_menu', in_array( 1010, $GLOBALS['t3_menus']['seen_details_ids'], true ) && in_array( 'nav_menu', $GLOBALS['t3_menus']['seen_details_types'], true ), $GLOBALS['t3_menus'] );
check( 'closed schema rejects unknown property', 'ability_invalid_input' === code( call( 'wpml-menu-translations-get', array( 'menu_id' => 10, 'extra' => 1 ) ) ) );

/* Wrong taxonomy and missing menu ID rejected. */
check( 'wrong taxonomy term is rejected', 'wpcmcp_menu_not_found' === code( call( 'wpml-menu-translations-get', array( 'menu_id' => 50 ) ) ) );
check( 'missing menu_id is rejected', 'wpcmcp_menu_not_found' === code( call( 'wpml-menu-translations-get', array( 'menu_id' => 999 ) ) ) );

/* 4. Link validation: self-link, invalid language, same language, trid mismatch, occupied slot, populated group conflict. */
check( 'self-linking refused', 'wpcmcp_wpml_menu_self_link' === code( call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 10, 'language' => 'ar', 'dry_run' => true ) ) ) );
check( 'unknown language refused', 'wpcmcp_wpml_language_unknown' === code( call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'zz', 'dry_run' => true ) ) ) );
check( 'same language as source refused', 'wpcmcp_wpml_same_language' === code( call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'en', 'dry_run' => true ) ) ) );
check( 'trid assertion mismatch refused', 'wpcmcp_wpml_menu_trid_mismatch' === code( call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'ar', 'trid' => 999, 'dry_run' => true ) ) ) );
check( 'occupied language slot refused', 'wpcmcp_wpml_language_exists' === code( call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'fr', 'dry_run' => true ) ) ) );
check( 'moving menu from another populated group refused', 'wpcmcp_wpml_menu_group_conflict' === code( call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 31, 'language' => 'ar', 'dry_run' => true ) ) ) );

/* 5. Unassigned menu refused when native absence-restore API is unavailable. */
$r_unassigned = call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 40, 'language' => 'ar', 'dry_run' => true ) );
check( 'unassigned menu refused when native absence-restore is unavailable', 'wpcmcp_wpml_menu_rollback_unavailable' === code( $r_unassigned ) && 409 === err( $r_unassigned, 'status' ), $r_unassigned );

/* 6. Standalone menu link: dry_run, stale hash, apply, verify tax_nav_menu + preservation of siblings, items, locations. */
$dry = call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'ar', 'trid' => 700, 'dry_run' => true ) );
check( 'dry_run on standalone menu succeeds with state_hash', ! is_wp_error( $dry ) && true === $dry['dry_run'] && false === $dry['applied'] && ! empty( $dry['state_hash'] ), $dry );

$stale = call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'ar', 'trid' => 700, 'confirm' => true, 'expected_state_hash' => 'stalehash' ) );
check( 'stale hash rejected with 409 wpcmcp_edit_conflict', 'wpcmcp_edit_conflict' === code( $stale ) && 409 === err( $stale, 'status' ), $stale );

$linked = call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'ar', 'trid' => 700, 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
check( 'standalone menu links into source group 700', ! is_wp_error( $linked ) && true === $linked['applied'] && false === $linked['no_op'] && $linked['checkpoint_id'] > 0 && 700 === $GLOBALS['t3_menus']['wpml'][1020]['trid'] && 'ar' === $GLOBALS['t3_menus']['wpml'][1020]['language_code'] && 'en' === $GLOBALS['t3_menus']['wpml'][1020]['source_language_code'], $linked );
$last_set = end( $GLOBALS['t3_menus']['seen_set_calls'] );
check( 'wpml_set_element_language_details used tax_nav_menu and term_taxonomy_id 1020', 'tax_nav_menu' === ( $last_set['element_type'] ?? '' ) && 1020 === (int) ( $last_set['element_id'] ?? 0 ), $last_set );
check( 'sibling French menu preserved in group 700', 700 === $GLOBALS['t3_menus']['wpml'][1011]['trid'] && 'fr' === $GLOBALS['t3_menus']['wpml'][1011]['language_code'] );
check( 'menu items and theme locations preserved', 2 === count( $GLOBALS['wps']['menu_items'][10] ) && 1 === count( $GLOBALS['wps']['menu_items'][20] ) && array( 'primary' => 10, 'mobile' => 20 ) === $GLOBALS['wps']['locations'] );
check( 'audit records wpml_menu_translation and 10:20 resource ID', 'success' === last_audit( 'status' ) && 'wpml_menu_translation' === last_audit( 'resource_type' ) && '10:20' === last_audit( 'resource_id' ), last_audit( 'resource_id' ) );

/* 7. Identical write -> successful no-op without extra wpml_set_element_language_details call. */
$set_count_before = count( $GLOBALS['t3_menus']['seen_set_calls'] );
$noop = call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'ar', 'confirm' => true, 'expected_state_hash' => $linked['state_hash'] ) );
check( 'identical link is a successful no-op', ! is_wp_error( $noop ) && true === $noop['applied'] && true === $noop['no_op'] && $set_count_before === count( $GLOBALS['t3_menus']['seen_set_calls'] ), $noop );

/* 8. Manual restore refuses if prior slot in trid 701 is now occupied by another menu. */
t3_add_nav_menu( 60, 1060, 'Squatter AR', 'squatter-ar' );
t3_set_wpml_menu( 1060, 701, 'ar', null );
$rb_dry_occ = call( 'checkpoint-restore', array( 'checkpoint_id' => $linked['checkpoint_id'], 'dry_run' => true ) );
$rb_occ = call( 'checkpoint-restore', array( 'checkpoint_id' => $linked['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $rb_dry_occ['state_hash'] ) );
check( 'manual restore refuses when prior slot is occupied', 'wpcmcp_write_failed' === code( $rb_occ ) && 'wpcmcp_wpml_menu_restore_slot_occupied' === err( $rb_occ, 'cause' ), $rb_occ );
unset( $GLOBALS['t3_menus']['wpml'][1060] );

/* 9. Manual restore rechecks capabilities, then restores exact prior trid 701 and preserves items/locations. */
$rb_dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $linked['checkpoint_id'], 'dry_run' => true ) );
$GLOBALS['wps']['denied'] = array( 'wpml_manage_navigation' );
$rb_denied = call( 'checkpoint-restore', array( 'checkpoint_id' => $linked['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $rb_dry['state_hash'] ) );
check( 'manual restore rechecks wpml_manage_navigation', 'wpcmcp_forbidden' === code( $rb_denied ) && 403 === err( $rb_denied, 'status' ), $rb_denied );
$GLOBALS['wps']['denied'] = array();

$rb_ok = call( 'checkpoint-restore', array( 'checkpoint_id' => $linked['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $rb_dry['state_hash'] ) );
check( 'manual restore restores standalone menu to prior trid 701 and source_language null', ! is_wp_error( $rb_ok ) && true === $rb_ok['applied'] && 701 === $GLOBALS['t3_menus']['wpml'][1020]['trid'] && 'ar' === $GLOBALS['t3_menus']['wpml'][1020]['language_code'] && null === $GLOBALS['t3_menus']['wpml'][1020]['source_language_code'], $rb_ok );
check( 'sibling French menu, items, and locations remain preserved after restore', 700 === $GLOBALS['t3_menus']['wpml'][1011]['trid'] && array( 'primary' => 10, 'mobile' => 20 ) === $GLOBALS['wps']['locations'] );

/* 10. Automatic rollback on verification failure (setter no-ops). */
$dry_fail = call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'ar', 'dry_run' => true ) );
$GLOBALS['t3_menus']['ignore_set'] = true;
$failed = call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'ar', 'confirm' => true, 'expected_state_hash' => $dry_fail['state_hash'] ) );
$GLOBALS['t3_menus']['ignore_set'] = false;
check( 'failed link reports rollback and keeps prior trid 701', 'wpcmcp_write_failed' === code( $failed ) && true === err( $failed, 'rolled_back' ) && 701 === $GLOBALS['t3_menus']['wpml'][1020]['trid'], $failed );

/* 11. Unassigned menu succeeds when native absence-restore hook is registered, and manual restore removes assignment. */
add_action(
	'wpml_remove_element_language_details',
	static function ( $args ) {
		if ( 'tax_nav_menu' === ( $args['element_type'] ?? '' ) ) {
			unset( $GLOBALS['t3_menus']['wpml'][ (int) $args['element_id'] ] );
		}
	}
);
$dry_un = call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 40, 'language' => 'ar', 'dry_run' => true ) );
$app_un = call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 40, 'language' => 'ar', 'confirm' => true, 'expected_state_hash' => $dry_un['state_hash'] ) );
check( 'unassigned menu links when native absence-restore is available', ! is_wp_error( $app_un ) && true === $app_un['applied'] && 700 === ( $GLOBALS['t3_menus']['wpml'][1040]['trid'] ?? 0 ), $app_un );

$rb_un_dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $app_un['checkpoint_id'], 'dry_run' => true ) );
$rb_un = call( 'checkpoint-restore', array( 'checkpoint_id' => $app_un['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $rb_un_dry['state_hash'] ) );
check( 'manual restore removes assignment back to unassigned', ! is_wp_error( $rb_un ) && true === $rb_un['applied'] && ! isset( $GLOBALS['t3_menus']['wpml'][1040] ), $rb_un );

/* 11b. WPML swaps a menu for its translation in the current language, so menus are read with all languages on. */
check( 'menus are read in all languages and the language is put back', array( 'all' ) === array_values( array_unique( $GLOBALS['t3_menus']['seen_langs'] ) ) && 'en' === $GLOBALS['t3_menus']['current_lang'], array_unique( $GLOBALS['t3_menus']['seen_langs'] ) );

/* 11c. A menu that is already in the source group is not standalone, so its language is not changed. */
$before = $GLOBALS['t3_menus']['wpml'];
$r = call( 'wpml-menu-link', array( 'source_menu_id' => 11, 'menu_id' => 10, 'language' => 'ar', 'dry_run' => true ) );
check( 'the original of a group cannot be relabelled through its translation', 'wpcmcp_wpml_menu_group_conflict' === code( $r ), $r );

/* 11d. A group that cannot be read is not taken for an empty one. */
$GLOBALS['t3_menus']['broken_groups'] = array( 702 );
$r = call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 31, 'language' => 'ar', 'dry_run' => true ) );
check( 'an unreadable target group is refused', 'wpcmcp_wpml_menu_group_unavailable' === code( $r ), $r );
$GLOBALS['t3_menus']['broken_groups'] = array( 700 );
$r = call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'fr', 'dry_run' => true ) );
check( 'an unreadable source group is refused', 'wpcmcp_wpml_menu_group_unavailable' === code( $r ), $r );
$GLOBALS['t3_menus']['broken_groups'] = array();
check( 'refused links changed nothing', $before === $GLOBALS['t3_menus']['wpml'] );

/* 11e. A link can be undone after a later link into the same group and after an edit of the menu items. */
t3_add_nav_menu( 70, 1070, 'Solo EN', 'solo-en' );
t3_add_nav_menu( 71, 1071, 'Solo FR', 'solo-fr' );
t3_set_wpml_menu( 1070, 710, 'en', null );
t3_set_wpml_menu( 1071, 711, 'fr', null );
$ids = array();
foreach ( array( 20 => 'ar', 71 => 'fr' ) as $menu => $language ) {
	$in  = array( 'source_menu_id' => 70, 'menu_id' => $menu, 'language' => $language );
	$dry = call( 'wpml-menu-link', $in + array( 'dry_run' => true ) );
	$r   = call( 'wpml-menu-link', $in + array( 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
	$ids[ $menu ] = is_wp_error( $r ) ? 0 : $r['checkpoint_id'];
}
t3_add_menu_item( 20, 904, 'اتصل بنا', 2 );
$dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $ids[20], 'dry_run' => true ) );
$r   = call( 'checkpoint-restore', array( 'checkpoint_id' => $ids[20], 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
check( 'the first of two links can be undone', ! is_wp_error( $r ) && 701 === $GLOBALS['t3_menus']['wpml'][1020]['trid'], $r );
check( 'the later link and the new item stay', 710 === $GLOBALS['t3_menus']['wpml'][1071]['trid'] && 2 === count( $GLOBALS['wps']['menu_items'][20] ) );

/* 11f. A restore that also changes theme locations is undone and reported. */
$in  = array( 'source_menu_id' => 70, 'menu_id' => 20, 'language' => 'ar' );
$dry = call( 'wpml-menu-link', $in + array( 'dry_run' => true ) );
$r   = call( 'wpml-menu-link', $in + array( 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
$cp  = is_wp_error( $r ) ? 0 : $r['checkpoint_id'];
$dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $cp, 'dry_run' => true ) );
add_action( 'wpml_set_element_language_details', static function () { if ( ! empty( $GLOBALS['t3_menus']['break_locations'] ) ) { $GLOBALS['t3_menus']['break_locations'] = false; $GLOBALS['wps']['locations'] = array(); } } );
$GLOBALS['t3_menus']['break_locations'] = true;
$r   = call( 'checkpoint-restore', array( 'checkpoint_id' => $cp, 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
check( 'a restore that changes theme locations fails', 'wpcmcp_write_failed' === code( $r ) && 'wpcmcp_wpml_menu_restore_side_effect' === err( $r, 'cause' ), $r );
$GLOBALS['wps']['locations'] = array( 'primary' => 10, 'mobile' => 20 );

/* 12. Guardrails: menus area blocks both wpml-menu-link and checkpoint-restore; malformed resource ID fails closed. */
check( 'malformed resource ID fails closed in guardrail_resource_targets', null === WPCMCP_Guardrail_Targets::resource( 'wpml_menu_translation', 'not-valid' ) );
$saved = WPCMCP_Guardrails::save( array( array( 'type' => 'area', 'value' => 'menus', 'note' => 'Lock menus' ) ), 'allow' );
check( 'menus area guardrail saved', true === $saved, $saved );

$blocked_link = call( 'wpml-menu-link', array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'ar', 'dry_run' => true ) );
check( 'menus guardrail blocks wpml-menu-link', 'wpcmcp_guardrail_blocked' === code( $blocked_link ), $blocked_link );

$blocked_rb = call( 'checkpoint-restore', array( 'checkpoint_id' => $linked['checkpoint_id'], 'dry_run' => true ) );
check( 'menus guardrail blocks checkpoint-restore of wpml_menu_translation', 'wpcmcp_guardrail_blocked' === code( $blocked_rb ), $blocked_rb );

WPCMCP_Guardrails::save( array(), 'allow' );

finish();
