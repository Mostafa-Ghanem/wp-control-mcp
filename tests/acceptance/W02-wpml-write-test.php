<?php
/** W02: wpml-translation-create and wpml-translation-link. */
require __DIR__ . '/../lib/harness.php';

if ( ! defined( 'EMPTY_TRASH_DAYS' ) ) { define( 'EMPTY_TRASH_DAYS', 30 ); }
if ( ! defined( 'ICL_SITEPRESS_VERSION' ) ) { define( 'ICL_SITEPRESS_VERSION', '4.8' ); }

register_post_type( 'post', array( 'public' => true, 'show_ui' => true, 'label' => 'Posts' ) );

/* C02's content-create path needs these WordPress save helpers, absent from the shared stubs. */
function sanitize_post_field( $field, $value, $post_id, $context = 'display' ) { return apply_filters( str_replace( 'post_', '', $field ) . '_save_pre', $value ); }
function wp_encode_emoji( $text ) { return (string) $text; }
function sanitize_title( $title ) { return trim( preg_replace( '/[^a-z0-9%_]+/', '-', strtolower( wp_unslash( (string) $title ) ) ), '-' ); }

need( 'modules/content-read/class-wpcmcp-content-read.php' );
need( 'modules/content-write/class-wpcmcp-content-write.php' );
need( 'modules/wpml-read/class-wpcmcp-wpml-read.php' );
load_module( 'wpml-write' );
manifest_check( 'wpml-write' );

$GLOBALS['w02'] = array( 'groups' => array(), 'ignore_set' => false, 'next_trid' => 9000, 'set_args' => array() );

function wp_trash_post( $post_id ) {
	$post = get_post( $post_id );
	if ( ! $post ) { return null; }
	$GLOBALS['wps']['posts'][ $post_id ]->post_status = 'trash';
	return get_post( $post_id );
}

function w02_details( $post_id ) {
	return isset( $GLOBALS['w02']['groups'][ $post_id ] ) ? $GLOBALS['w02']['groups'][ $post_id ] : null;
}

function w02_state_hash( $post_id ) {
	return WPCMCP_Guard::state_hash( WPCMCP_WPML_Read::translation_state( $post_id ) );
}

function w02_input( $post_id, $more = array() ) {
	return array_merge(
		array(
			'original_post_id'   => $post_id,
			'confirm'            => true,
			'expected_state_hash' => w02_state_hash( $post_id ),
		),
		$more
	);
}

add_filter(
	'wpml_active_languages',
	static function () {
		return array(
			'en' => array( 'language_code' => 'en', 'native_name' => 'English' ),
			'ar' => array( 'language_code' => 'ar', 'native_name' => 'Arabic' ),
			'fr' => array( 'language_code' => 'fr', 'native_name' => 'French' ),
		);
	}
);
add_filter( 'wpml_element_type', static function ( $type ) { return 'post_' . $type; } );
add_filter(
	'wpml_element_trid',
	static function ( $trid, $post_id ) {
		$details = w02_details( (int) $post_id );
		return $details ? $details['trid'] : null;
	},
	10,
	3
);
add_filter(
	'wpml_get_element_translations',
	static function ( $translations, $trid ) {
		$rows = array();
		foreach ( $GLOBALS['w02']['groups'] as $post_id => $details ) {
			if ( (int) $details['trid'] !== (int) $trid ) { continue; }
			$rows[ $details['language_code'] ] = (object) array(
				'element_id'           => (string) $post_id,
				'language_code'        => $details['language_code'],
				'source_language_code' => $details['source_language_code'],
				'original'             => null === $details['source_language_code'] ? '1' : '0',
			);
		}
		return $rows;
	},
	10,
	3
);
add_filter(
	'wpml_element_language_details',
	static function ( $details, $args ) {
		$row = w02_details( (int) $args['element_id'] );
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
		$GLOBALS['w02']['set_args'][] = $args;
		if ( ! empty( $GLOBALS['w02']['ignore_set'] ) ) { return; }
		$trid = false === $args['trid'] ? ++$GLOBALS['w02']['next_trid'] : (int) $args['trid'];
		$GLOBALS['w02']['groups'][ (int) $args['element_id'] ] = array(
			'trid'                 => $trid,
			'language_code'        => (string) $args['language_code'],
			'source_language_code' => isset( $args['source_language_code'] ) ? $args['source_language_code'] : null,
		);
	}
);

/* Creating Arabic for an English post uses the existing group and marks English as the source. */
wps_post( 10, array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Source title' ) );
$GLOBALS['w02']['groups'][10] = array( 'trid' => 501, 'language_code' => 'en', 'source_language_code' => null );
$created = call( 'wpml-translation-create', w02_input( 10, array( 'language_code' => 'ar' ) ) );
$created_id = is_array( $created ) ? (int) $created['translation_post_id'] : 0;
$created_details = $created_id ? w02_details( $created_id ) : null;
check( 'create returns a linked translation draft', ! is_wp_error( $created ) && true === ( $created['applied'] ?? false ) && $created_id > 0 && 'draft' === get_post( $created_id )->post_status, $created );
check( 'create uses the same trid and the original language as source', $created_details && 501 === (int) $created_details['trid'] && 'ar' === $created_details['language_code'] && 'en' === $created_details['source_language_code'], $created_details );
check( 'the draft is empty and the response explains that', $created_id && '' === get_post( $created_id )->post_content && false !== strpos( (string) ( $created['note'] ?? '' ), 'empty' ), $created );

/* An existing language and an unknown language are refused before another post is created. */
$post_count = count( $GLOBALS['wps']['posts'] );
check( 'an existing language is refused', 'wpcmcp_wpml_language_exists' === code( call( 'wpml-translation-create', w02_input( 10, array( 'language_code' => 'ar' ) ) ) ) && $post_count === count( $GLOBALS['wps']['posts'] ) );
check( 'an unknown language is refused', 'wpcmcp_wpml_language_unknown' === code( call( 'wpml-translation-create', w02_input( 10, array( 'language_code' => 'xx' ) ) ) ) && $post_count === count( $GLOBALS['wps']['posts'] ) );

/* If WPML's setter does nothing, the new draft is trashed and the original group stays byte-for-byte the same. */
wps_post( 20, array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Second source' ) );
$GLOBALS['w02']['groups'][20] = array( 'trid' => 502, 'language_code' => 'en', 'source_language_code' => null );
$before_group = WPCMCP_WPML_Read::translation_state( 20 );
$before_ids   = array_keys( $GLOBALS['wps']['posts'] );
$GLOBALS['w02']['ignore_set'] = true;
$failed = call( 'wpml-translation-create', w02_input( 20, array( 'language_code' => 'ar' ) ) );
$GLOBALS['w02']['ignore_set'] = false;
$new_posts = array_diff( array_keys( $GLOBALS['wps']['posts'] ), $before_ids );
$new_drafts = array();
foreach ( $new_posts as $id ) {
	if ( isset( $GLOBALS['wps']['posts'][ $id ] ) && 'post' === $GLOBALS['wps']['posts'][ $id ]->post_type ) { $new_drafts[] = (int) $id; }
}
$failed_draft_id = $new_drafts ? end( $new_drafts ) : 0;
check( 'a no-op WPML hook fails verification and reports rollback', 'wpcmcp_write_failed' === code( $failed ) && 'wpcmcp_verify_failed' === err( $failed, 'cause' ) && true === err( $failed, 'rolled_back' ), $failed );
check( 'the failed draft is trashed and the original group is unchanged', $failed_draft_id && 'trash' === get_post( $failed_draft_id )->post_status && $before_group === WPCMCP_WPML_Read::translation_state( 20 ), array( $failed_draft_id, $before_group, WPCMCP_WPML_Read::translation_state( 20 ) ) );

/* A pre-existing, untracked post can be linked as a translation. */
wps_post( 30, array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Third source' ) );
wps_post( 31, array( 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'French draft' ) );
$GLOBALS['w02']['groups'][30] = array( 'trid' => 503, 'language_code' => 'en', 'source_language_code' => null );
$linked = call( 'wpml-translation-link', w02_input( 30, array( 'translation_post_id' => 31, 'language_code' => 'fr' ) ) );
check( 'an untracked existing post can be linked', ! is_wp_error( $linked ) && true === ( $linked['applied'] ?? false ) && 31 === (int) ( $linked['translation_post_id'] ?? 0 ) && 503 === (int) ( w02_details( 31 )['trid'] ?? 0 ), $linked );

/* A post already assigned to another WPML group must never be moved. */
wps_post( 40, array( 'post_type' => 'post', 'post_status' => 'publish', 'post_title' => 'Fourth source' ) );
wps_post( 41, array( 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Grouped draft' ) );
$GLOBALS['w02']['groups'][40] = array( 'trid' => 504, 'language_code' => 'en', 'source_language_code' => null );
$GLOBALS['w02']['groups'][41] = array( 'trid' => 505, 'language_code' => 'fr', 'source_language_code' => null );
$target_before = w02_details( 41 );
$refused = call( 'wpml-translation-link', w02_input( 40, array( 'translation_post_id' => 41, 'language_code' => 'ar' ) ) );
check( 'a post in another group is refused', 'wpcmcp_wpml_post_group_conflict' === code( $refused ) && $target_before === w02_details( 41 ) && 1 === count( WPCMCP_WPML_Read::translation_state( 40 )['translations'] ), $refused );

finish();
