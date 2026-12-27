<?php
/** W01: wpml-language-list, wpml-translation-get. Task: docs/tasks/W01.md */
require __DIR__ . '/../lib/harness.php';
load_module( 'wpml-read' ); manifest_check( 'wpml-read' );
$w = &$GLOBALS['wps']; wps_post( 10, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Home' ) ); wps_post( 11, array( 'post_type' => 'page', 'post_title' => 'الرئيسية' ) ); wps_post( 12 );
foreach ( array( 'wpml-language-list' => array(), 'wpml-translation-get' => array( 'post_id' => 10 ) ) as $n => $a ) { check( "$n explains that WPML is not active", 'wpcmcp_wpml_inactive' === code( call( $n, $a ) ) && 409 === err( call( $n, $a ), 'status' ) ); }
define( 'ICL_SITEPRESS_VERSION', '4.8' ); $seen = array();
add_filter( 'wpml_active_languages', static function ( $e, $a ) use ( &$seen ) { $seen['args'] = $a; $l = array(); foreach ( array( 'en' => 'English', 'ar' => 'العربية', 'fr' => 'Français' ) as $c => $n ) { $l[ $c ] = array( 'language_code' => $c, 'native_name' => $n, 'translated_name' => $n, 'active' => 'en' === $c ? 1 : 0, 'url' => 'x', 'country_flag_url' => 'x' ); } return $l; }, 10, 2 );
add_filter( 'wpml_default_language', static function () { return 'en'; } );
add_filter( 'wpml_element_type', static function ( $t ) { return "post_$t"; } );
add_filter( 'wpml_element_trid', static function ( $e, $id, $type ) use ( &$seen ) { $seen['type'] = $type; return 12 === $id ? null : '500'; }, 10, 3 );
add_filter( 'wpml_get_element_translations', static function ( $e, $trid, $type ) { return array( 'en' => (object) array( 'language_code' => 'en', 'element_id' => '10', 'source_language_code' => null, 'original' => '1' ), 'ar' => (object) array( 'language_code' => 'ar', 'element_id' => '11', 'source_language_code' => 'en', 'original' => '0' ) ); }, 10, 3 );
$r = call( 'wpml-language-list' );
check( 'languages', array( 'default_language' => 'en', 'items' => array( array( 'code' => 'en', 'native_name' => 'English', 'is_default' => true ), array( 'code' => 'ar', 'native_name' => 'العربية', 'is_default' => false ), array( 'code' => 'fr', 'native_name' => 'Français', 'is_default' => false ) ) ) === $r, $r );
check( 'languages without translations are asked for', isset( $seen['args']['skip_missing'] ) && 0 === (int) $seen['args']['skip_missing'], $seen );
$r = call( 'wpml-translation-get', array( 'post_id' => 11 ) );
check( 'the post itself', array( 'post_id' => 11, 'post_type' => 'page', 'language' => 'ar', 'trid' => 500 ) === ( $r['element'] ?? null ), $r );
check( 'the WPML element type is used, not the post type', 'post_page' === ( $seen['type'] ?? '' ), $seen );
check( 'translations', array( array( 'language' => 'en', 'post_id' => 10, 'title' => 'Home', 'status' => 'publish', 'is_original' => true, 'editable' => true ), array( 'language' => 'ar', 'post_id' => 11, 'title' => 'الرئيسية', 'status' => 'draft', 'is_original' => false, 'editable' => true ) ) === ( $r['translations'] ?? null ), $r );
check( 'missing languages', array( 'fr' ) === ( $r['missing_languages'] ?? null ) );
check( 'state_hash is the guard hash of translation_state()', WPCMCP_Guard::state_hash( WPCMCP_WPML_Read::translation_state( 11 ) ) === ( $r['state_hash'] ?? '' ) );
$w['denied'] = array( 'edit_post:10' ); $r = call( 'wpml-translation-get', array( 'post_id' => 11 ) );
check( 'a translation the user cannot edit shows no title', '' === ( $r['translations'][0]['title'] ?? null ) && false === $r['translations'][0]['editable'], $r );
$w['denied'] = array( 'edit_post:11' ); check( 'edit_post is checked', 'wpcmcp_forbidden' === code( call( 'wpml-translation-get', array( 'post_id' => 11 ) ) ) ); $w['denied'] = array();
check( 'a post WPML does not track', 'wpcmcp_wpml_untracked' === code( call( 'wpml-translation-get', array( 'post_id' => 12 ) ) ) );
check( 'a missing post', 'wpcmcp_content_not_found' === code( call( 'wpml-translation-get', array( 'post_id' => 999 ) ) ) );

// The WPML docs: outside wp-admin wpml_get_element_translations leaves out drafts. MCP calls are not wp-admin requests.
$full = WPCMCP_WPML_Read::translation_state( 11 );
add_filter( 'wpml_get_element_translations', static function ( $rows ) { return array_filter( $rows, static function ( $r ) { $p = get_post( (int) $r->element_id ); return $p && 'publish' === $p->post_status; } ); }, 20 );
$groups = array( 10 => array( 'en', null, '500' ), 11 => array( 'ar', 'en', '500' ), 13 => array( 'fr', null, '900' ) ); wps_post( 13, array( 'post_type' => 'page' ) );
add_filter( 'wpml_element_language_details', static function ( $e, $a ) use ( &$groups, &$seen ) { $seen['details_type'] = $a['element_type']; $g = isset( $groups[ $a['element_id'] ] ) ? $groups[ $a['element_id'] ] : null; return $g ? (object) array( 'language_code' => $g[0], 'source_language_code' => $g[1], 'trid' => $g[2] ) : null; }, 10, 2 );
// French resolves to a post of another group, which must not be taken as a translation.
add_filter( 'wpml_object_id', static function ( $id, $type, $original = false, $lang = null ) { $m = array( 'en' => 10, 'ar' => 11, 'fr' => 13 ); return isset( $m[ $lang ] ) ? $m[ $lang ] : null; }, 10, 4 );
$r = call( 'wpml-translation-get', array( 'post_id' => 10 ) );
check( 'a draft translation is found when WPML leaves it out', array( 10, 11 ) === array_column( $r['translations'] ?? array(), 'post_id' ) && 'draft' === $r['translations'][1]['status'] && false === $r['translations'][1]['is_original'], $r );
check( 'its language is not reported as missing', array( 'fr' ) === ( $r['missing_languages'] ?? null ), $r );
$r = call( 'wpml-translation-get', array( 'post_id' => 11 ) );
check( 'a draft post can be read itself', 'ar' === ( $r['element']['language'] ?? '' ) && 500 === $r['element']['trid'], $r );
check( 'the state is the same as with the full list', $full === WPCMCP_WPML_Read::translation_state( 11 ), WPCMCP_WPML_Read::translation_state( 11 ) );
check( 'the details filter gets the plain post type', 'page' === ( $seen['details_type'] ?? '' ), $seen );
// The docs say wpml_active_languages needs the wp action, which a REST request never reaches. An empty list must not read as "nothing is missing".
add_filter( 'wpml_active_languages', static function () { return array(); }, 20 );
foreach ( array( 'wpml-language-list' => array(), 'wpml-translation-get' => array( 'post_id' => 10 ) ) as $n => $a ) { $r = call( $n, $a ); check( "$n fails when WPML gives no languages", 'wpcmcp_wpml_languages_unavailable' === code( $r ) && 503 === err( $r, 'status' ), $r ); }
check( 'translation_state() fails too', 'wpcmcp_wpml_languages_unavailable' === code( WPCMCP_WPML_Read::translation_state( 10 ) ) );
finish();
