<?php
/** C02: content-create, content-update, content-set-status, content-trash and content-restore. */
require __DIR__ . '/../lib/harness.php';

if ( ! defined( 'EMPTY_TRASH_DAYS' ) ) { define( 'EMPTY_TRASH_DAYS', 0 ); }

/* These functions are absent from the stubs; keep their behavior local to this test. */
function wp_set_object_terms( $post_id, $terms, $taxonomy, $append = false ) {
	$ids = array_map( 'intval', (array) $terms );
	$items = array();
	foreach ( $ids as $id ) {
		$items[] = (object) array( 'term_id' => $id, 'name' => 'Term ' . $id, 'slug' => 'term-' . $id, 'taxonomy' => $taxonomy );
	}
	$GLOBALS['wps']['terms'][ $post_id ][ $taxonomy ] = $items;
	if ( ! empty( $GLOBALS['wps']['verify_mismatch_once'] ) ) {
		$GLOBALS['wps']['verify_mismatch_once'] = false;
		$GLOBALS['wps']['posts'][ $post_id ]->post_excerpt = 'interfering save hook';
		$GLOBALS['wps']['posts'][ $post_id ]->post_date = '2026-11-11 12:13:14';
		$GLOBALS['wps']['posts'][ $post_id ]->post_date_gmt = '2026-11-11 12:13:14';
	}
	return $ids;
}
function get_date_from_gmt( $date, $format = 'Y-m-d H:i:s' ) { return (string) $date; }
function get_gmt_from_date( $date, $format = 'Y-m-d H:i:s' ) { return (string) $date; }
function wp_trash_post( $post_id = 0 ) {
	$GLOBALS['wps']['trash_calls'] = isset( $GLOBALS['wps']['trash_calls'] ) ? $GLOBALS['wps']['trash_calls'] + 1 : 1;
	if ( ! EMPTY_TRASH_DAYS ) { return wp_delete_post( $post_id, true ); }
	$post = get_post( $post_id );
	if ( ! $post ) { return null; }
	update_post_meta( $post_id, '_wp_trash_meta_status', $post->post_status );
	wp_update_post( array( 'ID' => $post_id, 'post_status' => 'trash' ) );
	return get_post( $post_id );
}
function wp_untrash_post( $post_id = 0 ) {
	$post = get_post( $post_id );
	if ( ! $post || 'trash' !== $post->post_status ) { return false; }
	$status = get_post_meta( $post_id, '_wp_trash_meta_status', true );
	wp_update_post( array( 'ID' => $post_id, 'post_status' => $status ? $status : 'draft' ) );
	delete_post_meta( $post_id, '_wp_trash_meta_status' );
	return get_post( $post_id );
}

register_post_type( 'post', array( 'public' => true, 'show_ui' => true, 'label' => 'Posts' ) );
register_post_type( 'project', array( 'public' => true, 'show_ui' => true, 'label' => 'Projects' ) );
register_post_type( 'page', array( 'public' => true, 'show_ui' => true, 'hierarchical' => true, 'label' => 'Pages' ) );
register_post_type( 'wpcmcp_audit', array( 'show_ui' => true ) );
register_post_type( 'revision', array() );
$GLOBALS['wps']['taxonomies'] = array( 'post' => array( 'category', 'post_tag' ), 'project' => array( 'topic' ), 'page' => array() );

load_module( 'content-read' );
load_module( 'content-write' );
manifest_check( 'content-write' );

function c02_state( $post_id ) { return WPCMCP_Content_Read::content_state( get_post( $post_id ) ); }
function c02_input( $post_id, $changes = array() ) {
	$read = call( 'content-get', array( 'post_id' => $post_id ) );
	return array_merge( array( 'post_id' => $post_id, 'confirm' => true, 'expected_state_hash' => $read['state_hash'] ?? '' ), $changes );
}
function c02_same_except_modified( $a, $b ) {
	unset( $a['modified_gmt'], $b['modified_gmt'] );
	return $a === $b;
}

$created_before = count( $GLOBALS['wps']['posts'] );
$bad_create = call( 'content-create', array( 'post_type' => 'post', 'title' => 'Must stay draft', 'status' => 'publish' ) );
check( 'create schema refuses a requested publish status', 'ability_invalid_input' === code( $bad_create ) && count( $GLOBALS['wps']['posts'] ) === $created_before, $bad_create );

$text = "C:\\draft \\\"quoted\\\" العربية 🌟";
$created = call( 'content-create', array( 'post_type' => 'project', 'title' => 'New project', 'content' => $text ) );
$created_id = is_wp_error( $created ) || empty( $created['after'] ) ? 0 : (int) max( $created['after'] );
check( 'create always stores a draft', $created_id > 0 && 'draft' === ( get_post( $created_id )->post_status ?? '' ), $created );
check( 'slashes, quotes, Arabic and emoji are stored unchanged', $created_id > 0 && $text === ( get_post( $created_id )->post_content ?? null ), $created_id ? get_post( $created_id ) : $created );

$post = wps_post( 12, array(
	'post_type'         => 'project',
	'post_status'       => 'draft',
	'post_title'        => 'Before title',
	'post_content'      => "Before \\content 'quote'",
	'post_excerpt'      => 'Before excerpt',
	'post_name'         => 'before-slug',
	'post_date'         => '2026-10-10 11:12:13',
	'post_date_gmt'     => '2026-10-10 11:12:13',
	'post_parent'       => 8,
	'post_password'     => 'keep-this-secret',
	'post_modified_gmt' => '2026-10-11 11:12:13',
) );
update_post_meta( 12, '_wp_page_template', 'custom.php' );
update_post_meta( 12, '_thumbnail_id', 77 );
wp_set_object_terms( 12, array( 31 ), 'topic' );
$before_title_only = c02_state( 12 );
$title_update = call( 'content-update', c02_input( 12, array( 'title' => 'After title' ) ) );
$after_title_only = c02_state( 12 );
check( 'title-only update leaves all other content fields unchanged', ! is_wp_error( $title_update ) && 'After title' === $after_title_only['title'] && c02_same_except_modified( array_diff_key( $before_title_only, array( 'title' => true ) ), array_diff_key( $after_title_only, array( 'title' => true ) ) ), $title_update );

$before_rollback = c02_state( 12 );
$GLOBALS['wps']['verify_mismatch_once'] = true;
$rollback = call( 'content-update', c02_input( 12, array(
	'title' => 'Changed title', 'content' => "Changed \\content 'quoted' العربية 🌟", 'excerpt' => 'Changed excerpt',
	'slug' => 'changed-slug', 'parent_id' => 9, 'template' => 'other.php', 'featured_media_id' => 88,
	'terms' => array( 'topic' => array( 32 ) ),
) ) );
$after_rollback = c02_state( 12 );
check( 'verification failure reports a rolled-back write', 'wpcmcp_write_failed' === code( $rollback ) && 'wpcmcp_verify_failed' === err( $rollback, 'cause' ) && true === err( $rollback, 'rolled_back' ), $rollback );
check( 'rollback restores title, content, excerpt, slug, status, dates, parent, template, thumbnail and terms', c02_same_except_modified( $before_rollback, $after_rollback ) && '2026-10-10 11:12:13' === get_post( 12 )->post_date, $after_rollback );
check( 'checkpoint does not store the post password and rollback keeps it', 'keep-this-secret' === get_post( 12 )->post_password && false === strpos( json_encode( $GLOBALS['wps']['meta'] ), 'keep-this-secret' ), $GLOBALS['wps']['meta'] );

$GLOBALS['wps']['denied'] = array( 'publish_posts' );
$publish_denied = call( 'content-set-status', c02_input( 12, array( 'status' => 'publish' ) ) );
check( 'publish without publish_posts is refused', is_wp_error( $publish_denied ) && 'draft' === get_post( 12 )->post_status, $publish_denied );
$GLOBALS['wps']['denied'] = array();
$past = call( 'content-set-status', c02_input( 12, array( 'status' => 'future', 'date' => '2000-01-01 00:00:00' ) ) );
check( 'a schedule in the past is refused', is_wp_error( $past ) && 'draft' === get_post( 12 )->post_status, $past );
$future = call( 'content-set-status', c02_input( 12, array( 'status' => 'future', 'date' => '2099-04-05 06:07:08' ) ) );
check( 'a future status stores its requested date', ! is_wp_error( $future ) && 'future' === get_post( 12 )->post_status && '2099-04-05 06:07:08' === get_post( 12 )->post_date, $future );
foreach ( array( 'private', 'publish', 'pending', 'draft' ) as $status ) {
	$changed = call( 'content-set-status', c02_input( 12, array( 'status' => $status ) ) );
	check( "status $status is supported", ! is_wp_error( $changed ) && $status === get_post( 12 )->post_status, $changed );
}

$empty_date = wps_post( 13, array( 'post_type' => 'post', 'post_status' => 'draft', 'post_date' => '', 'post_date_gmt' => '' ) );
$before_empty_date = c02_state( 13 );
$GLOBALS['wps']['verify_mismatch_once'] = true;
$empty_date_rollback = call( 'content-update', c02_input( 13, array( 'title' => 'Temporary', 'terms' => array( 'category' => array( 45 ) ) ) ) );
check( 'rollback preserves a draft with no set date', 'wpcmcp_write_failed' === code( $empty_date_rollback ) && '' === get_post( 13 )->post_date && '' === get_post( 13 )->post_date_gmt && c02_same_except_modified( $before_empty_date, c02_state( 13 ) ), $empty_date_rollback );

$trash_target = wps_post( 14, array( 'post_type' => 'post', 'post_status' => 'draft' ) );
$trash_calls_before = isset( $GLOBALS['wps']['trash_calls'] ) ? $GLOBALS['wps']['trash_calls'] : 0;
$trash = call( 'content-trash', c02_input( 14 ) );
check( 'EMPTY_TRASH_DAYS zero refuses trash without calling wp_trash_post', is_wp_error( $trash ) && $trash_calls_before === ( $GLOBALS['wps']['trash_calls'] ?? 0 ) && get_post( 14 ), $trash );

wps_post( 15, array( 'post_type' => 'post', 'post_status' => 'trash', 'post_password' => 'restore-secret' ) );
update_post_meta( 15, '_wp_trash_meta_status', 'publish' );
$restored = call( 'content-restore', c02_input( 15 ) );
check( 'restore returns a trashed post to its previous status and keeps its password', ! is_wp_error( $restored ) && 'publish' === get_post( 15 )->post_status && 'restore-secret' === get_post( 15 )->post_password, $restored );

foreach ( array( 'wpcmcp_audit', 'revision' ) as $internal_type ) {
	$internal = call( 'content-create', array( 'post_type' => $internal_type, 'title' => 'No' ) );
	check( "internal type $internal_type is refused", is_wp_error( $internal ), $internal );
}
wps_post( 16, array( 'post_type' => 'wpcmcp_audit' ) );
wps_post( 17, array( 'post_type' => 'revision' ) );
check( 'internal audit and revision items cannot be updated', is_wp_error( call( 'content-update', c02_input( 16, array( 'title' => 'No' ) ) ) ) && is_wp_error( call( 'content-update', c02_input( 17, array( 'title' => 'No' ) ) ) ) );

wps_post( 18, array( 'post_type' => 'page' ) );
check( 'page writes covered by page tools are refused', 'wpcmcp_use_page_tools' === code( call( 'content-update', c02_input( 18, array( 'title' => 'No' ) ) ) ), call( 'content-update', c02_input( 18, array( 'title' => 'No' ) ) ) );
check( 'pages cannot be trashed or restored through content abilities', 'wpcmcp_use_page_tools' === code( call( 'content-trash', c02_input( 18 ) ) ) && 'wpcmcp_use_page_tools' === code( call( 'content-restore', c02_input( 18 ) ) ) );

wps_post( 19, array( 'post_type' => 'project', 'post_title' => 'Elementor post' ) );
update_post_meta( 19, '_elementor_data', '[{"id":"x"}]' );
$elementor_content = call( 'content-update', c02_input( 19, array( 'content' => 'refuse' ) ) );
$elementor_title = call( 'content-update', c02_input( 19, array( 'title' => 'Title only is okay' ) ) );
check( 'Elementor content edits use Elementor tools while title-only edits work', 'wpcmcp_use_elementor_tools' === code( $elementor_content ) && ! is_wp_error( $elementor_title ) && 'Title only is okay' === get_post( 19 )->post_title, array( $elementor_content, $elementor_title ) );

finish();
