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
finish();
