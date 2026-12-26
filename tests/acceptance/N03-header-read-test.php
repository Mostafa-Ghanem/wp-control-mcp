<?php
/** N03: header-get says which thing renders the site header. Task: docs/tasks/N03.md */
require __DIR__ . '/../lib/harness.php';

/* WordPress functions that the stubs do not have. Their answers come from $GLOBALS['n03']. */
$GLOBALS['n03']        = array( 'block_theme' => false, 'parts' => array(), 'block_calls' => array() );
$GLOBALS['n03_errors'] = array();
if ( ! function_exists( 'wp_is_block_theme' ) ) {
	function wp_is_block_theme() { return (bool) $GLOBALS['n03']['block_theme']; }
}
if ( ! function_exists( 'get_block_templates' ) ) {
	function get_block_templates( $query = array(), $template_type = 'wp_template' ) {
		$GLOBALS['n03']['block_calls'][] = array( $query, $template_type );
		$out = array();
		foreach ( $GLOBALS['n03']['parts'] as $part ) {
			if ( 'wp_template_part' === $template_type && isset( $query['area'] ) && $part->area !== $query['area'] ) { continue; }
			$out[] = $part;
		}
		return $out;
	}
}
/* Any PHP warning or notice in any scenario fails the file. */
set_error_handler( static function ( $no, $str ) { $GLOBALS['n03_errors'][] = $str; return true; } );

load_module( 'header-read' ); manifest_check( 'header-read' );

/* Start a scenario on a clean site. The Elementor header post type is off until a scenario registers it. */
function n03_reset( $block_theme = false ) {
	wps_reset();
	unset( $GLOBALS['wps']['post_types']['elementor_library'] );
	$GLOBALS['n03'] = array( 'block_theme' => $block_theme, 'parts' => array(), 'block_calls' => array() );
}
/* An Elementor header template, stored the way Elementor stores it. */
function n03_header( $id, $status = 'publish', $conditions = array( 'include/general' ) ) {
	wps_post( $id, array( 'post_type' => 'elementor_library', 'post_status' => $status, 'post_title' => "Header $id" ) );
	update_post_meta( $id, '_elementor_template_type', 'header' );
	if ( $conditions ) { update_post_meta( $id, '_elementor_conditions', $conditions ); }
}
function n03_part() {
	return (object) array( 'id' => 'twentytwentyfive//header', 'slug' => 'header', 'title' => 'Header', 'status' => 'publish', 'area' => 'header', 'source' => 'theme' );
}
function n03_field( $r, $key ) { return is_array( $r ) && array_key_exists( $key, $r ) ? $r[ $key ] : null; }
function n03_item( $r, $i = 0 ) { $items = n03_field( $r, 'items' ); return is_array( $items ) && isset( $items[ $i ] ) ? $items[ $i ] : null; }
/* True when one note contains every word given, ignoring case. */
function n03_note( $r, ...$words ) {
	foreach ( is_array( $r ) && isset( $r['notes'] ) ? $r['notes'] : array() as $note ) {
		$hit = true;
		foreach ( $words as $word ) { if ( false === stripos( $note, $word ) ) { $hit = false; } }
		if ( $hit ) { return true; }
	}
	return false;
}

/* A. Elementor Pro is not loaded. ELEMENTOR_PRO_VERSION cannot be undefined, so these run before it is defined. */

n03_reset();
$GLOBALS['wps']['registered_locations'] = array( 'primary' => 'Primary menu', 'footer' => 'Footer', 'social' => 'Social' );
$GLOBALS['wps']['locations']            = array( 'primary' => 5, 'footer' => 5, 'old' => 9 );
$GLOBALS['wps']['menus']                = array( 5 => (object) array( 'term_id' => 5, 'name' => 'Main', 'slug' => 'main', 'count' => 3 ), 9 => (object) array( 'term_id' => 9, 'name' => 'Old', 'slug' => 'old', 'count' => 1 ) );
$r = call( 'header-get' );
check( 'Classic theme: source is classic', 'classic' === n03_field( $r, 'source' ), $r );
check( 'Classic theme: the menus assigned to registered locations, one entry per menu', array( array( 'id' => 5, 'name' => 'Main', 'slug' => 'main', 'locations' => array( 'primary', 'footer' ) ) ) === n03_field( $r, 'menus_used' ), $r );
check( 'Classic theme: no header items, and the menu on an unregistered location is not listed', array() === n03_field( $r, 'items' ), $r );

n03_reset();
n03_header( 201, 'publish' ); /* Old Elementor data, but Elementor is not active, so the post type is not registered. */
$errors_before = count( $GLOBALS['n03_errors'] );
$r = call( 'header-get' );
check( 'Elementor inactive: no error is returned', ! is_wp_error( $r ), $r );
check( 'Elementor inactive: the answer is classic', 'classic' === n03_field( $r, 'source' ), $r );
check( 'Elementor inactive: no PHP warning or notice', $errors_before === count( $GLOBALS['n03_errors'] ), array_slice( $GLOBALS['n03_errors'], $errors_before ) );

n03_reset( true );
$GLOBALS['n03']['parts'] = array( n03_part() );
$r = call( 'header-get' );
$item = n03_item( $r );
check( 'Block theme: source is block', 'block' === n03_field( $r, 'source' ), $r );
check( 'Block theme: the part id is returned', is_array( $item ) && 'twentytwentyfive//header' === $item['id'], $r );
check( 'Block theme: the item has id, title, status and edit_with', array( 'id' => 'twentytwentyfive//header', 'title' => 'Header', 'status' => 'publish', 'edit_with' => 'site-editor' ) === $item, $r );
check( 'Block theme: only header parts are asked for', array( array( array( 'area' => 'header' ), 'wp_template_part' ) ) === $GLOBALS['n03']['block_calls'], $GLOBALS['n03']['block_calls'] );

n03_reset();
register_post_type( 'elementor_library', array( 'public' => false ) );
n03_header( 301, 'publish' );
$r = call( 'header-get' );
check( 'Elementor Pro not active: its published header is not used', 'classic' === n03_field( $r, 'source' ), $r );
check( 'Elementor Pro not active: a note says so', n03_note( $r, 'Elementor Pro is not active' ), $r );

/* B. Elementor Pro is loaded from here on. */
define( 'ELEMENTOR_PRO_VERSION', '3.30.0' );

n03_reset();
register_post_type( 'elementor_library', array( 'public' => false ) );
n03_header( 101, 'publish', array( 'include/general' ) );
$before = array( $GLOBALS['wps']['posts'], $GLOBALS['wps']['meta'], $GLOBALS['wps']['options'] );
$r = call( 'header-get' );
check( 'Elementor Pro with one published header with include/general: source is elementor', 'elementor' === n03_field( $r, 'source' ), $r );
check( 'Elementor Pro with one published header: the item has id, title, status and edit_with', array( 'id' => '101', 'title' => 'Header 101', 'status' => 'publish', 'edit_with' => 'elementor-theme-builder' ) === n03_item( $r ), $r );
check( 'Elementor Pro with one published header: no classic menus are listed', array() === n03_field( $r, 'menus_used' ), $r );
check( 'The read changes no posts, meta or options', $before === array( $GLOBALS['wps']['posts'], $GLOBALS['wps']['meta'], $GLOBALS['wps']['options'] ) );

n03_reset();
register_post_type( 'elementor_library', array( 'public' => false ) );
n03_header( 102, 'draft', array( 'include/general' ) );
$r = call( 'header-get' );
check( 'Header is a draft: not elementor', 'classic' === n03_field( $r, 'source' ), $r );
check( 'Header is a draft: a note names it and its status', n03_note( $r, '102', 'draft' ), $r );

n03_reset();
register_post_type( 'elementor_library', array( 'public' => false ) );
n03_header( 103, 'publish', array() );
$r = call( 'header-get' );
check( 'Elementor Pro, published header with no conditions: the answer is classic', 'classic' === n03_field( $r, 'source' ), $r );
check( 'Elementor Pro, published header with no conditions: a note names it', n03_note( $r, '103', 'no conditions' ), $r );

n03_reset( true );
register_post_type( 'elementor_library', array( 'public' => false ) );
n03_header( 104, 'publish', array( 'include/general' ) );
$GLOBALS['n03']['parts'] = array( n03_part() );
$r = call( 'header-get' );
check( 'Elementor header and a block theme: the Elementor header wins', 'elementor' === n03_field( $r, 'source' ), $r );

n03_reset( true );
register_post_type( 'elementor_library', array( 'public' => false ) );
$r = call( 'header-get' );
check( 'Block theme with no header part: source is block', 'block' === n03_field( $r, 'source' ), $r );
check( 'Block theme with no header part: no items', array() === n03_field( $r, 'items' ), $r );
check( 'Block theme with no header part: a note says so', n03_note( $r, 'no header template part' ), $r );

n03_reset();
register_post_type( 'elementor_library', array( 'public' => false ) );
n03_header( 105, 'publish' );
n03_header( 106, 'publish', array( 'include/singular/page' ) );
$r = call( 'header-get' );
check( 'Two published headers: source is elementor and both are items', 'elementor' === n03_field( $r, 'source' ) && 2 === count( n03_field( $r, 'items' ) ?? array() ), $r );

/* Elementor Pro 4.4.2, Conditions_Manager::get_location_templates(): an exclude only removes a template, so without an include it is never shown. */
n03_reset();
register_post_type( 'elementor_library', array( 'public' => false ) );
n03_header( 107, 'publish', array( 'exclude/singular/page' ) );
$r = call( 'header-get' );
check( 'Published header with only exclude conditions: not elementor', 'classic' === n03_field( $r, 'source' ), $r );
check( 'Published header with only exclude conditions: a note names it', n03_note( $r, '107', 'no include condition' ), $r );

n03_reset();
register_post_type( 'elementor_library', array( 'public' => false ) );
n03_header( 108, 'publish', array( 'include/singular/page', 'exclude/singular/page/12' ) );
$r = call( 'header-get' );
check( 'Header for some pages only: a note gives its conditions', n03_note( $r, '108', 'include/singular/page, exclude/singular/page/12' ), $r );
check( 'Header for some pages only: a note says the others use the theme header', n03_note( $r, 'other pages', 'header of the theme' ), $r );
n03_header( 109, 'publish', array( 'include/general' ) );
check( 'Header for the entire site: no such note', ! n03_note( call( 'header-get' ), 'other pages', 'header of the theme' ) );

n03_header( 110, 'draft' );
$GLOBALS['wps']['denied'] = array( 'edit_post:109', 'edit_post:110' );
$titles = array_column( n03_field( call( 'header-get' ), 'items' ) ?? array(), 'title', 'id' );
check( 'The title of a draft the user cannot edit is empty, a published one is shown', '' === ( $titles['110'] ?? null ) && 'Header 109' === ( $titles['109'] ?? null ), $titles );

n03_reset();
$GLOBALS['wps']['denied'] = array( 'wpcmcp_manage_menus' );
check( 'header-get needs wpcmcp_manage_menus', 'ability_invalid_permissions' === code( call( 'header-get' ) ) );

check( 'No PHP warning or notice in any scenario', array() === $GLOBALS['n03_errors'], $GLOBALS['n03_errors'] );
finish();
