<?php
/** N02: guarded writes for classic menus. Task: docs/tasks/N02.md */
require __DIR__ . '/../lib/harness.php';

/* The shared in-memory WordPress does not include classic menu write functions. Keep these local to this test. */
if ( ! function_exists( 'wp_create_nav_menu' ) ) {
	function wp_create_nav_menu( $name ) {
		$name = str_replace( '&', '&amp;', str_replace( '&amp;', '&', wp_unslash( $name ) ) ); // Core stores term names escaped.
		foreach ( $GLOBALS['wps']['menus'] as $menu ) {
			if ( $menu->name === $name ) { return new WP_Error( 'menu_exists', 'already exists' ); }
		}
		$id = ++$GLOBALS['wps']['next_id'];
		$slug = strtolower( trim( preg_replace( '/[^a-z0-9]+/i', '-', $name ), '-' ) );
		$GLOBALS['wps']['menus'][ $id ] = (object) array( 'term_id' => $id, 'name' => $name, 'slug' => $slug, 'count' => 0 );
		$GLOBALS['wps']['menu_items'][ $id ] = array();
		return $id;
	}
}
/* Core 6.9: text goes through the save filters (kses for a user without unfiltered_html), classes, xfn and URL are cleaned, a title equal
   to the page's own title is stored empty, and a status other than draft is published on update. */
function n02_kses( $slashed ) { return addslashes( preg_replace( '/&(?!amp;|lt;|gt;|#)/', '&amp;', strip_tags( stripslashes( $slashed ), '<b><em>' ) ) ); }
function kses_init_filters() { foreach ( array( 'title_save_pre', 'content_save_pre', 'excerpt_save_pre' ) as $h ) { add_filter( $h, 'n02_kses' ); } }
function kses_remove_filters() { foreach ( array( 'title_save_pre', 'content_save_pre', 'excerpt_save_pre' ) as $h ) { remove_filter( $h, 'n02_kses' ); } }
kses_init_filters();
function sanitize_post_field( $field, $value, $id = 0, $context = 'display' ) { return apply_filters( substr( $field, 5 ) . '_save_pre', $value ); }
function sanitize_html_class( $c ) { return preg_replace( '/[^A-Za-z0-9_-]/', '', $c ); }
function sanitize_url( $u ) {
	$u = trim( $u );
	if ( '' === $u ) { return ''; }
	if ( preg_match( '/^([a-z][a-z0-9+.-]*):/i', html_entity_decode( preg_replace( '/[\x00-\x20]+/', '', $u ) ), $m ) ) { return in_array( strtolower( $m[1] ), array( 'http', 'https', 'mailto', 'tel' ), true ) ? $u : ''; }
	return in_array( $u[0], array( '/', '#', '?' ), true ) ? $u : 'http://' . $u;
}
function n02_own_title( $type, $object_id ) { $p = 'post_type' === $type ? get_post( $object_id ) : null; return $p ? $p->post_title : ''; }
/* What wp_setup_nav_menu_item() makes of a stored item. */
function n02_setup( $id ) {
	$p = get_post( $id );
	foreach ( array( 'type', 'object', 'object_id', 'target', 'xfn', 'url' ) as $k ) { $p->$k = get_post_meta( $id, "_menu_item_$k", true ); }
	$p->db_id            = $id;
	$p->menu_item_parent = get_post_meta( $id, '_menu_item_menu_item_parent', true );
	$p->classes          = (array) get_post_meta( $id, '_menu_item_classes', true );
	$p->title            = $p->post_title;
	$p->attr_title       = str_replace( "'", "\xE2\x80\x99", $p->post_excerpt ); // wptexturize().
	$p->description      = implode( ' ', array_slice( preg_split( '/\s+/', trim( $p->post_content ) ), 0, 200 ) );
	$p->_invalid         = false;
	if ( 'post_type' === $p->type ) {
		$page        = get_post( $p->object_id );
		$p->_invalid = ! $page;
		$p->url      = $page ? get_permalink( $page ) : '';
		$p->title    = '' !== $p->post_title ? $p->post_title : ( $page ? str_replace( "'", "\xE2\x80\x99", $page->post_title ) : '#' . $p->object_id . ' (no title)' );
	}
	return $p;
}
function n02_sync() {
	foreach ( $GLOBALS['wps']['menus'] as $menu_id => $menu ) {
		$items = array();
		foreach ( $GLOBALS['wps']['posts'] as $id => $p ) { if ( 'nav_menu_item' === $p->post_type && $menu_id === ( $GLOBALS['n02_menu'][ $id ] ?? 0 ) ) { $items[] = n02_setup( $id ); } }
		$GLOBALS['wps']['menu_items'][ $menu_id ] = $items;
	}
}
function wp_update_nav_menu_item( $menu_id = 0, $menu_item_db_id = 0, $menu_item_data = array(), $fire_after_hooks = true ) {
	$w = &$GLOBALS['wps'];
	$w['menu_updates'] = isset( $w['menu_updates'] ) ? $w['menu_updates'] + 1 : 1;
	if ( ! empty( $w['fail_menu_update_at'] ) && $w['menu_updates'] === $w['fail_menu_update_at'] ) {
		$w['fail_menu_update_at'] = 0;
		return new WP_Error( 'menu_item_update_failed', 'injected failure' );
	}
	if ( ! isset( $w['menus'][ $menu_id ] ) ) { return new WP_Error( 'invalid_menu_id', 'missing menu' ); }
	$id = (int) $menu_item_db_id;
	if ( $id && ( ! get_post( $id ) || 'nav_menu_item' !== get_post( $id )->post_type ) ) { return new WP_Error( 'update_nav_menu_item_failed', 'not a menu item' ); }
	$d = $menu_item_data + array(
		'menu-item-object-id' => 0, 'menu-item-object' => '', 'menu-item-parent-id' => 0, 'menu-item-position' => 0, 'menu-item-type' => 'custom', 'menu-item-title' => '', 'menu-item-url' => '',
		'menu-item-description' => '', 'menu-item-attr-title' => '', 'menu-item-target' => '', 'menu-item-classes' => '', 'menu-item-xfn' => '', 'menu-item-status' => '',
	);
	if ( 0 === (int) $d['menu-item-position'] ) { $d['menu-item-position'] = 1; foreach ( $w['posts'] as $other => $p ) { if ( $menu_id === ( $GLOBALS['n02_menu'][ $other ] ?? 0 ) ) { $d['menu-item-position'] = max( $d['menu-item-position'], 1 + $p->menu_order ); } } }
	$type = $d['menu-item-type'];
	if ( 'custom' !== $type ) {
		$d['menu-item-url'] = '';
		if ( wp_unslash( $d['menu-item-title'] ) === n02_own_title( $type, $d['menu-item-object-id'] ) ) { $d['menu-item-title'] = ''; }
		if ( '' === $d['menu-item-title'] && '' === $d['menu-item-description'] ) { $d['menu-item-description'] = ' '; }
	}
	$post = array( 'menu_order' => (int) $d['menu-item-position'], 'post_type' => 'nav_menu_item', 'post_title' => $d['menu-item-title'], 'post_content' => $d['menu-item-description'], 'post_excerpt' => $d['menu-item-attr-title'] );
	foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $k ) { $post[ $k ] = sanitize_post_field( $k, $post[ $k ], 0, 'db' ); }
	if ( $id ) {
		wp_update_post( $post + array( 'ID' => $id, 'post_status' => 'draft' === $d['menu-item-status'] ? 'draft' : 'publish' ) );
	} else {
		$id = wp_insert_post( $post + array( 'post_status' => 'publish' === $d['menu-item-status'] ? 'publish' : 'draft' ) );
		$GLOBALS['n02_menu'][ $id ] = $menu_id;
	}
	if ( 'custom' === $type ) { $d['menu-item-object-id'] = $id; $d['menu-item-object'] = 'custom'; }
	$meta = array(
		'type' => sanitize_key( $type ), 'menu_item_parent' => (string) (int) $d['menu-item-parent-id'], 'object_id' => (string) (int) $d['menu-item-object-id'], 'object' => sanitize_key( $d['menu-item-object'] ),
		'target' => sanitize_key( $d['menu-item-target'] ), 'classes' => array_map( 'sanitize_html_class', explode( ' ', $d['menu-item-classes'] ) ),
		'xfn' => implode( ' ', array_map( 'sanitize_html_class', explode( ' ', $d['menu-item-xfn'] ) ) ), 'url' => sanitize_url( $d['menu-item-url'] ),
	);
	foreach ( $meta as $k => $v ) { update_post_meta( $id, "_menu_item_$k", $v ); }
	n02_sync();
	return $id;
}
if ( ! function_exists( 'wp_delete_nav_menu' ) ) {
	function wp_delete_nav_menu( $menu_id ) {
		if ( ! empty( $GLOBALS['n02_delete_fails'] ) ) { return false; }
		unset( $GLOBALS['wps']['menus'][ $menu_id ], $GLOBALS['wps']['menu_items'][ $menu_id ] );
		foreach ( $GLOBALS['wps']['locations'] as $location => $id ) { if ( (int) $id === (int) $menu_id ) { $GLOBALS['wps']['locations'][ $location ] = 0; } }
		return true;
	}
}
if ( ! function_exists( 'get_post_status' ) ) {
	function get_post_status( $post = null ) { $id = is_object( $post ) ? $post->ID : (int) $post; return isset( $GLOBALS['wps']['posts'][ $id ] ) ? $GLOBALS['wps']['posts'][ $id ]->post_status : false; }
}
if ( ! function_exists( 'get_post_field' ) ) {
	function get_post_field( $field, $post = null ) { $p = get_post( $post ); return $p && isset( $p->$field ) ? $p->$field : ''; }
}
if ( ! function_exists( 'get_theme_mods' ) ) {
	function get_theme_mods() { return (array) get_option( 'theme_mods_' . get_option( 'stylesheet', 'test-theme' ), array() ); }
}
if ( ! function_exists( 'set_theme_mod' ) ) {
	function set_theme_mod( $name, $value ) {
		$mods = get_theme_mods(); $mods[ $name ] = $value; update_option( 'theme_mods_' . get_option( 'stylesheet', 'test-theme' ), $mods );
		if ( 'nav_menu_locations' === $name ) { $GLOBALS['wps']['locations'] = (array) $value; }
		return true;
	}
}
/* wp_update_post() and wp_delete_post() change the posts only, so read the items from the posts each time. */
add_filter( 'wp_get_nav_menu_items', static function ( $items, $menu, $args ) {
	static $busy = false;
	if ( $busy ) { return $items; }
	n02_sync();
	$busy = true;
	try { return wp_get_nav_menu_items( $menu->term_id, $args ); } finally { $busy = false; }
}, 1000, 3 );

function n02_seed_item( $id, $overrides = array(), $menu_id = 1 ) {
	$d = $overrides + array( 'post_status' => 'publish', 'title' => "Item $id", 'url' => "https://example.test/$id", 'type' => 'custom', 'object' => 'custom', 'object_id' => $id, 'menu_item_parent' => '0', 'menu_order' => $id - 10, 'target' => '', 'classes' => array( 'seed' ), 'description' => '', 'attr_title' => '', 'xfn' => '' );
	$GLOBALS['wps']['posts'][ $id ] = new WP_Post( array( 'ID' => $id, 'post_type' => 'nav_menu_item', 'post_status' => $d['post_status'], 'post_title' => $d['title'], 'post_content' => $d['description'], 'post_excerpt' => $d['attr_title'], 'menu_order' => $d['menu_order']) );
	$GLOBALS['n02_menu'][ $id ] = $menu_id;
	foreach ( array( 'type', 'object', 'object_id', 'menu_item_parent', 'target', 'classes', 'xfn', 'url' ) as $k ) { $GLOBALS['wps']['meta'][ $id ][ "_menu_item_$k" ] = $d[ $k ]; }
	return n02_setup( $id );
}
/* Everything WordPress stores for the items of a menu. */
function n02_stored( $menu_id ) {
	$out = array();
	foreach ( $GLOBALS['wps']['posts'] as $id => $p ) { if ( $menu_id === ( $GLOBALS['n02_menu'][ $id ] ?? 0 ) ) { $out[ $id ] = array( $p->post_title, trim( $p->post_content ), $p->post_excerpt, $p->post_status, (int) $p->menu_order, array_map( static function ( $v ) { return is_array( $v ) ? array_values( array_filter( $v ) ) : (string) $v; }, $GLOBALS['wps']['meta'][ $id ] ) ); ksort( $out[ $id ][5] ); } }
	ksort( $out );
	return $out;
}
function n02_state( $menu_id = 1 ) { return WPCMCP_Menus_Read::get_menu( array( 'menu_id' => $menu_id ) ); }
function n02_write( $ability, $input, $menu_id = 1 ) {
	$state = n02_state( $menu_id );
	$input['menu_id'] = $menu_id;
	$input['confirm'] = true;
	$input['expected_state_hash'] = is_wp_error( $state ) ? 'unavailable' : $state['state_hash'];
	return call( $ability, $input );
}
function n02_item_by_title( $menu_id, $title ) {
	$state = n02_state( $menu_id );
	if ( is_wp_error( $state ) ) { return null; }
	foreach ( $state['items'] as $item ) { if ( $item['title'] === $title ) { return $item; } }
	return null;
}
function n02_order( $menu_id = 1 ) {
	$state = n02_state( $menu_id );
	return is_wp_error( $state ) ? array() : array_column( $state['items'], 'id' );
}

$w = &$GLOBALS['wps'];
$w['menus'] = array( 1 => (object) array( 'term_id' => 1, 'name' => 'Main', 'slug' => 'main', 'count' => 5 ) );
$w['menu_items'] = array( 1 => array(
	n02_seed_item( 11, array( 'title' => 'One', 'menu_order' => 1 ) ),
	n02_seed_item( 12, array( 'title' => 'Parent', 'menu_order' => 2, 'post_status' => 'draft' ) ),
	n02_seed_item( 13, array( 'title' => 'Child', 'menu_order' => 3, 'menu_item_parent' => '12' ) ),
	n02_seed_item( 14, array( 'title' => 'Four', 'menu_order' => 4 ) ),
	n02_seed_item( 15, array( 'title' => 'Five', 'menu_order' => 5 ) ),
) );
$w['posts'][77] = new WP_Post( array( 'ID' => 77, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Page destination' ) );
$w['locations'] = array( 'primary' => 0, 'footer' => 0 );
$w['registered_locations'] = array( 'primary' => 'Primary', 'footer' => 'Footer' );
$w['next_id'] = 1000;
$w['menu_updates'] = 0;
foreach ( array( 'page', 'post' ) as $t ) { register_post_type( $t, array( 'public' => true, 'show_in_nav_menus' => true ) ); }
register_post_type( 'wpcmcp_audit', array( 'show_in_nav_menus' => false ) );
load_foundation();
need( 'modules/menus-read/class-wpcmcp-menus-read.php' );
if ( is_file( WPT_PLUGIN . '/modules/menus-write/module.php' ) ) { load_module( 'menus-write' ); } else { check( 'menus-write module exists', false ); }
manifest_check( 'menus-write' );

$r = call( 'menu-create', array( 'name' => 'N02 Created', 'dry_run' => true ) );
$create_hash = is_wp_error( $r ) ? '' : $r['state_hash'];
$created = call( 'menu-create', array( 'name' => 'N02 Created', 'confirm' => true, 'expected_state_hash' => $create_hash ) );
check( 'a menu can be created through a guarded write', ! is_wp_error( $created ) && ! empty( $created['applied'] ) && count( $w['menus'] ) === 2, $created );

$r = n02_write( 'menu-item-save', array( 'item' => array( 'title' => 'Custom link', 'type' => 'custom', 'url' => 'https://example.test/custom', 'classes' => array( 'custom-link' ), 'position' => 6 ) ) );
$custom = n02_item_by_title( 1, 'Custom link' );
$custom_id = is_array( $custom ) ? $custom['id'] : 0;
check( 'a custom link reads back as requested', ! is_wp_error( $r ) && $custom && 'custom' === $custom['type'] && 'https://example.test/custom' === $custom['url'] && array( 'custom-link' ) === $custom['classes'] && 6 === $custom['position'], $custom );
$r = n02_write( 'menu-item-save', array( 'item' => array( 'title' => 'Page link', 'type' => 'post_type', 'object' => 'page', 'object_id' => 77, 'position' => 7 ) ) );
$page = n02_item_by_title( 1, 'Page link' );
check( 'a page link reads back as requested', ! is_wp_error( $r ) && $page && 'post_type' === $page['type'] && 'page' === $page['object'] && 77 === $page['object_id'] && 'https://example.test/?p=77' === $page['url'], $page );
$r = n02_write( 'menu-item-save', array( 'item' => array( 'title' => 'Child link', 'type' => 'custom', 'url' => 'https://example.test/child', 'parent_id' => $custom_id, 'position' => 8 ) ) );
$child = n02_item_by_title( 1, 'Child link' );
check( 'a child link reads back with its parent', ! is_wp_error( $r ) && $child && $custom_id === $child['parent_id'] && 'https://example.test/child' === $child['url'], $child );

$before_title_update = n02_item_by_title( 1, 'Custom link' );
$before_title_id = is_array( $before_title_update ) ? $before_title_update['id'] : 0;
$r = n02_write( 'menu-item-save', array( 'item' => array( 'id' => $before_title_id, 'title' => 'Renamed custom' ) ) );
$after_title_update = n02_item_by_title( 1, 'Renamed custom' );
check( 'title-only update keeps url, classes, parent and position', ! is_wp_error( $r ) && $after_title_update && $before_title_update['url'] === $after_title_update['url'] && $before_title_update['classes'] === $after_title_update['classes'] && $before_title_update['parent_id'] === $after_title_update['parent_id'] && $before_title_update['position'] === $after_title_update['position'], $after_title_update );
foreach ( array( 'javascript:alert(1)', 'data:text/html,hello' ) as $unsafe_url ) {
	$before = n02_state( 1 );
	$r = n02_write( 'menu-item-save', array( 'item' => array( 'title' => 'Unsafe', 'type' => 'custom', 'url' => $unsafe_url ) ) );
	check( "unsafe URL $unsafe_url is refused without a change", is_wp_error( $r ) && $before === n02_state( 1 ), $r );
}

$reorder_menu = wp_create_nav_menu( 'N02 Reorder Fixture' );
$w['menu_items'][ $reorder_menu ] = array();
for ( $i = 1; $i <= 5; $i++ ) { $w['menu_items'][ $reorder_menu ][] = n02_seed_item( 200 + $i, array( 'title' => "Reorder $i", 'menu_order' => $i, 'post_status' => 1 === $i ? 'draft' : 'publish' ), $reorder_menu ); }
$baseline = n02_state( $reorder_menu );
$ids = array_column( $baseline['items'], 'id' );
$good_reorder = array(); foreach ( array_reverse( $ids ) as $i => $id ) { $good_reorder[] = array( 'id' => $id, 'parent_id' => 0, 'position' => $i + 1 ); }
$cycle = $good_reorder; $cycle[0]['parent_id'] = $cycle[1]['id']; $cycle[1]['parent_id'] = $cycle[0]['id'];
$invalid_lists = array(
	'missing ID' => array_slice( $good_reorder, 1 ),
	'extra ID' => array_merge( $good_reorder, array( array( 'id' => 999, 'parent_id' => 0, 'position' => 99 ) ) ),
	'cycle' => $cycle,
);
foreach ( $invalid_lists as $label => $list ) {
	$before = n02_state( $reorder_menu );
	$r = n02_write( 'menu-reorder', array( 'items' => $list ), $reorder_menu );
	check( "reorder with $label is refused without changing the menu", is_wp_error( $r ) && $before === n02_state( $reorder_menu ), $r );
}
$original_order = array_column( $baseline['items'], 'id' );
$w['fail_menu_update_at'] = $w['menu_updates'] + 3;
$r = n02_write( 'menu-reorder', array( 'items' => $good_reorder ), $reorder_menu );
check( 'third of five reorder updates failing restores order and item status', is_wp_error( $r ) && true === err( $r, 'rolled_back' ) && $original_order === n02_order( $reorder_menu ) && 'draft' === get_post_status( 201 ), $r );

$deleted_id = 12;
$r = n02_write( 'menu-item-delete', array( 'item_id' => $deleted_id ) );
$after_delete = n02_state( 1 );
check( 'deleting an item moves children to its parent', ! is_wp_error( $r ) && 0 === ( n02_item_by_title( 1, 'Child' )['parent_id'] ?? -1 ) && ! in_array( $deleted_id, array_column( $after_delete['items'], 'id' ), true ), $after_delete );
$restorers = apply_filters( 'wpcmcp_checkpoint_restorers', array() );
$menu_restorer = isset( $restorers['menu'] ) ? $restorers['menu'] : array();
$checkpoint_state = ! is_wp_error( $r ) ? WPCMCP_State_Checkpoint::load( $r['checkpoint_id'], 'menu', '1' ) : new WP_Error( 'missing_menu_checkpoint', 'no checkpoint' );
$restore_info = isset( $menu_restorer['restore'] ) && ! is_wp_error( $checkpoint_state ) ? call_user_func( $menu_restorer['restore'], 1, $checkpoint_state ) : new WP_Error( 'missing_menu_restorer', 'no restorer' );
$restored_parent = n02_item_by_title( 1, 'Parent' );
$restored_child = n02_item_by_title( 1, 'Child' );
$changes = is_array( $restore_info ) && isset( $restore_info['id_changes'] ) ? $restore_info['id_changes'] : array();
check( 'deleted item restore recreates its ID, parent link and draft status', ! is_wp_error( $restore_info ) && isset( $changes[ $deleted_id ] ) && $changes[ $deleted_id ] === $restored_parent['id'] && $restored_parent['id'] !== $deleted_id && $restored_parent['id'] === $restored_child['parent_id'] && 'draft' === get_post_status( $restored_parent['id'] ), $restore_info );

$before = n02_state( 1 );
$r = n02_write( 'menu-location-assign', array( 'location' => 'not-registered' ) );
check( 'an unregistered location is refused without changing the menu', is_wp_error( $r ) && $before === n02_state( 1 ), $r );
$r = n02_write( 'menu-location-assign', array( 'location' => 'primary' ) );
check( 'a registered location is assigned to the menu', ! is_wp_error( $r ) && 1 === (int) ( get_nav_menu_locations()['primary'] ?? 0 ) && in_array( 'primary', n02_state( 1 )['menu']['locations'], true ), $r );
$r = call( 'menu-item-save', array( 'menu_id' => 1, 'item' => array( 'id' => 11, 'title' => 'Stale' ), 'confirm' => true, 'expected_state_hash' => 'stale-hash' ) );
check( 'a stale hash returns wpcmcp_edit_conflict', 'wpcmcp_edit_conflict' === code( $r ) );
$w['denied'] = array( 'wpcmcp_manage_menus' );
check( 'writes are refused without wpcmcp_manage_menus', 'ability_invalid_permissions' === code( call( 'menu-item-save', array( 'menu_id' => 1, 'item' => array( 'id' => 11, 'title' => 'Denied' ), 'confirm' => true, 'expected_state_hash' => 'irrelevant' ) ) ) );
$w['denied'] = array();
/* Review: the same writes against what core really stores. A menu with content that a plain rewrite would damage. */
$w['posts'][78] = new WP_Post( array( 'ID' => 78, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => "What's new" ) );
$long = implode( ' ', array_fill( 0, 250, 'word' ) );
$rich = wp_create_nav_menu( 'N02 Rich' );
n02_seed_item( 301, array( 'title' => '<span class="icon"></span> Shop & more', 'menu_order' => 0, 'description' => $long, 'attr_title' => "It's here", 'classes' => array( 'md:flex' ) ), $rich );
n02_seed_item( 302, array( 'title' => '', 'type' => 'post_type', 'object' => 'page', 'object_id' => 78, 'url' => '', 'menu_order' => 2, 'menu_item_parent' => '301' ), $rich );
n02_seed_item( 303, array( 'title' => 'Gone page', 'type' => 'post_type', 'object' => 'page', 'object_id' => 9999, 'url' => '', 'menu_order' => 3, 'post_status' => 'pending' ), $rich );
n02_seed_item( 304, array( 'title' => 'Last', 'menu_order' => 4, 'target' => '_blank', 'xfn' => 'nofollow' ), $rich );
$stored = n02_stored( $rich );
$rows = array( array( 'id' => 304, 'parent_id' => 0, 'position' => 1 ), array( 'id' => 303, 'parent_id' => 304, 'position' => 2 ), array( 'id' => 302, 'parent_id' => 0, 'position' => 3 ), array( 'id' => 301, 'parent_id' => 0, 'position' => 4 ) );
$w['fail_menu_update_at'] = $w['menu_updates'] + 3;
$r = n02_write( 'menu-reorder', array( 'items' => $rows ), $rich );
check( 'a failed reorder leaves every stored value as it was', true === err( $r, 'rolled_back' ) && $stored === n02_stored( $rich ), array( $r, n02_stored( $rich ) ) );
$r = n02_write( 'menu-reorder', array( 'items' => $rows ), $rich );
$want = $stored;
foreach ( $rows as $row ) { $want[ $row['id'] ][4] = $row['position']; $want[ $row['id'] ][5]['_menu_item_menu_item_parent'] = (string) $row['parent_id']; }
check( 'a reorder changes positions and parents and nothing else', ! is_wp_error( $r ) && $want === n02_stored( $rich ), array( $r, n02_stored( $rich ) ) );
$again = n02_write( 'menu-reorder', array( 'items' => array( array( 'id' => 301, 'parent_id' => 0, 'position' => 1 ), array( 'id' => 302, 'parent_id' => 301, 'position' => 2 ), array( 'id' => 303, 'parent_id' => 0, 'position' => 3 ), array( 'id' => 304, 'parent_id' => 0, 'position' => 4 ) ) ), $rich );
check( 'text filters are active again after a write', true === has_filter( 'title_save_pre' ) && ! is_wp_error( $again ) );

$before = n02_stored( $rich );
$r = n02_write( 'menu-item-save', array( 'item' => array( 'id' => 303, 'title' => 'Renamed & kept' ) ), $rich );
$want = $before; $want[303][0] = 'Renamed &amp; kept';
check( 'a title with & on an item whose page is gone is saved, and its pending status is kept', ! is_wp_error( $r ) && $want === n02_stored( $rich ), array( $r, n02_stored( $rich )[303] ) );
$r = n02_write( 'menu-item-save', array( 'item' => array( 'id' => 302, 'classes' => array( 'a b', 'c!' ) ) ), $rich );
check( 'a page link keeps following the page title', ! is_wp_error( $r ) && '' === n02_stored( $rich )[302][0] && array( 'a', 'b', 'c' ) === n02_stored( $rich )[302][5]['_menu_item_classes'], $r );
$r = n02_write( 'menu-item-save', array( 'item' => array( 'type' => 'post_type', 'object' => 'page', 'object_id' => 78 ) ), $rich );
$added = is_wp_error( $r ) ? 0 : max( array_keys( n02_stored( $rich ) ) );
check( 'a page link without a title is added, published and last', $added && 'publish' === get_post_status( $added ) && 5 === n02_stored( $rich )[ $added ][4], $r );
$r = n02_write( 'menu-item-save', array( 'item' => array( 'title' => '<script>x</script><b>Bold</b>', 'url' => '#top' ) ), $rich );
check( 'markup that the user may not save is still removed', ! is_wp_error( $r ) && 'x<b>Bold</b>' === n02_stored( $rich )[ max( array_keys( n02_stored( $rich ) ) ) ][0], $r );
$r = n02_write( 'menu-item-save', array( 'item' => array( 'id' => 304, 'url' => 'example.test/x' ) ), $rich );
check( 'a URL that WordPress completes is accepted', ! is_wp_error( $r ) && 'http://example.test/x' === n02_stored( $rich )[304][5]['_menu_item_url'], $r );

$w['posts'][79] = new WP_Post( array( 'ID' => 79, 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Own title' ) );
$r = n02_write( 'menu-item-save', array( 'item' => array( 'title' => 'Own title', 'type' => 'post_type', 'object' => 'page', 'object_id' => 79 ) ), $rich );
$own = max( array_keys( n02_stored( $rich ) ) );
check( 'a title equal to the page title is stored as inherited', ! is_wp_error( $r ) && '' === n02_stored( $rich )[ $own ][0], $r );
$read = array_column( n02_state( $rich )['items'], null, 'id' )[302];
unset( $read['invalid'] );
$before = n02_stored( $rich );
$r = n02_write( 'menu-item-save', array( 'item' => array( 'target' => '_blank' ) + $read ), $rich );
$want = $before; $want[302][5]['_menu_item_target'] = '_blank';
check( 'sending a read item back with one change changes only that', ! is_wp_error( $r ) && $want === n02_stored( $rich ), array( $r, n02_stored( $rich )[302] ) );
class WP_Term { public $term_id = 5; public $name = 'News'; public $taxonomy = 'category'; }
function get_taxonomy( $t ) { return in_array( $t, array( 'category', 'nav_menu' ), true ) ? (object) array( 'show_in_nav_menus' => 'category' === $t ) : false; }
function get_term( $id, $t = '' ) { return 5 === (int) $id && 'category' === $t ? new WP_Term() : null; }
$r = n02_write( 'menu-item-save', array( 'item' => array( 'title' => 'All news', 'type' => 'taxonomy', 'object' => 'category', 'object_id' => 5 ) ), $rich );
$term = max( array_keys( n02_stored( $rich ) ) );
check( 'a term link is added', ! is_wp_error( $r ) && 'category' === get_post_meta( $term, '_menu_item_object', true ) && '5' === get_post_meta( $term, '_menu_item_object_id', true ), $r );

$refuse = array(
	'a term that does not exist'          => array( array( 'type' => 'taxonomy', 'object' => 'category', 'object_id' => 6 ), 'wpcmcp_menu_item_object_not_found' ),
	'a hidden script URL'                 => array( array( 'title' => 'x', 'url' => "java\tscript:alert(1)" ), 'wpcmcp_menu_item_url_unsafe' ),
	'an entity-coded script URL'          => array( array( 'title' => 'x', 'url' => '&#106;avascript:alert(1)' ), 'wpcmcp_menu_item_url_unsafe' ),
	'a vbscript URL'                      => array( array( 'id' => 304, 'url' => 'vbscript:x' ), 'wpcmcp_menu_item_url_unsafe' ),
	'a custom link without a URL'         => array( array( 'title' => 'x' ), 'wpcmcp_menu_item_url_required' ),
	'a custom link without a title'       => array( array( 'url' => '#' ), 'wpcmcp_menu_item_title_required' ),
	'a type change without an object'     => array( array( 'id' => 304, 'type' => 'post_type' ), 'wpcmcp_menu_item_object_required' ),
	'a page that does not exist'          => array( array( 'type' => 'post_type', 'object' => 'page', 'object_id' => 4040 ), 'wpcmcp_menu_item_object_not_found' ),
	'an object of another type'           => array( array( 'type' => 'post_type', 'object' => 'post', 'object_id' => 78 ), 'wpcmcp_menu_item_object_not_found' ),
	'a post type that menus do not offer' => array( array( 'type' => 'post_type', 'object' => 'wpcmcp_audit', 'object_id' => 78 ), 'wpcmcp_menu_item_object_not_found' ),
	'a parent in another menu'            => array( array( 'title' => 'x', 'url' => '#', 'parent_id' => 11 ), 'wpcmcp_menu_parent_not_found' ),
	'a parent below the item'             => array( array( 'id' => 301, 'parent_id' => 302 ), 'wpcmcp_menu_item_cycle' ),
	'an item of another menu'             => array( array( 'id' => 11, 'title' => 'x' ), 'wpcmcp_menu_item_not_found' ),
);
$before = n02_stored( $rich );
foreach ( $refuse as $label => $case ) {
	$r = n02_write( 'menu-item-save', array( 'item' => $case[0] ), $rich );
	check( "$label is refused", $case[1] === code( $r ), $r );
}
check( 'refused saves change nothing', $before === n02_stored( $rich ) );

/* Delete and restore: every stored value of the deleted item comes back, and a failed delete is undone. */
$before = n02_stored( $rich );
$w['fail_menu_update_at'] = $w['menu_updates'] + 1;
$r = n02_write( 'menu-item-delete', array( 'item_id' => 301 ), $rich );
check( 'a delete that fails while moving children is undone', true === err( $r, 'rolled_back' ) && $before === n02_stored( $rich ), $r );
$r = n02_write( 'menu-item-delete', array( 'item_id' => 301 ), $rich );
$after = n02_stored( $rich );
check( 'delete moves the child and changes nothing else', ! is_wp_error( $r ) && '0' === $after[302][5]['_menu_item_menu_item_parent'] && $before[303] === $after[303] && $before[304] === $after[304], $after );
$restorer = apply_filters( 'wpcmcp_checkpoint_restorers', array() )['menu'];
$state = WPCMCP_State_Checkpoint::load( $r['checkpoint_id'], 'menu', (string) $rich );
$info = call_user_func( $restorer['restore'], $rich, $state );
$new = is_array( $info ) && isset( $info['id_changes'][301] ) ? $info['id_changes'][301] : 0;
$want = $before[301]; $want[5]['_menu_item_object_id'] = (string) $new;
check( 'the recreated item has every stored value', $new && $want === n02_stored( $rich )[ $new ] && (string) $new === n02_stored( $rich )[302][5]['_menu_item_menu_item_parent'], array( $info, n02_stored( $rich )[ $new ] ?? null ) );
check( 'the restorer compares through the new ID', true === call_user_func( $restorer['same'], call_user_func( $restorer['read'], $rich ), $state ) );
$changed = $state; $changed['items'][1]['title'] = 'Other';
check( 'the restorer still sees a real difference', false === call_user_func( $restorer['same'], call_user_func( $restorer['read'], $rich ), $changed ) );

/* The way V02 will undo and redo: a guarded write around the restorer. */
$w['posts'][304]->post_status = 'draft';
$drafted = n02_stored( $rich );
$v02 = static function ( $menu_id, $state ) use ( $restorer ) {
	$now = call_user_func( $restorer['read'], $menu_id );
	return WPCMCP_Guard::run_write( array( 'ability' => 'checkpoint-restore', 'operation' => 'restore', 'resource_type' => 'menu', 'resource_id' => (string) $menu_id, 'input' => array( 'confirm' => true, 'expected_state_hash' => WPCMCP_Guard::state_hash( $now ) ), 'read' => static function () use ( $restorer, $menu_id ) { return call_user_func( $restorer['read'], $menu_id ); }, 'apply' => static function () use ( $restorer, $menu_id, $state ) { $x = call_user_func( $restorer['restore'], $menu_id, $state ); return is_wp_error( $x ) ? $x : true; }, 'verify' => static function ( $after ) use ( $restorer, $state ) { return call_user_func( $restorer['same'], $after, $state ); }, 'restore' => static function ( $b ) use ( $restorer, $menu_id ) { return call_user_func( $restorer['restore'], $menu_id, $b ); }, 'same' => $restorer['same'] ) );
};
$old = call_user_func( $restorer['read'], $rich );
$smaller = $old; $smaller['items'] = array_values( array_filter( $old['items'], static function ( $i ) { return 304 !== $i['id']; } ) );
$r = $v02( $rich, $smaller );
check( 'a restore removes an item that the checkpoint does not have', ! is_wp_error( $r ) && ! get_post( 304 ), $r );
$r2 = is_wp_error( $r ) ? $r : $v02( $rich, WPCMCP_State_Checkpoint::load( $r['checkpoint_id'], 'menu', (string) $rich ) );
$back = n02_stored( $rich ); $back = end( $back );
check( 'undoing a restore gives a draft item back as a draft', ! is_wp_error( $r2 ) && 'draft' === $back[3] && $drafted[304][0] === $back[0], array( $r2, $back ) );
$no_context = $old; $no_context['items'][] = array( 'id' => 9001, 'title' => 'Unknown', 'url' => '#', 'type' => 'custom', 'object' => 'custom', 'object_id' => 9001, 'parent_id' => 0, 'position' => 90, 'target' => '', 'classes' => array(), 'description' => '', 'attr_title' => '', 'xfn' => '', 'invalid' => false );
$info = call_user_func( $restorer['restore'], $rich, $no_context );
check( 'an item with an unknown status comes back hidden and is named', isset( $info['id_changes'][9001] ) && 'draft' === get_post_status( $info['id_changes'][9001] ) && in_array( 9001, $info['status_unknown'] ?? array(), true ), $info );

/* Locations: undoing gives the location back to its former menu and leaves later changes of others alone. */
$w['locations'] = array( 'primary' => $reorder_menu, 'footer' => 0 );
$r = n02_write( 'menu-location-assign', array( 'location' => 'primary' ) );
$state = WPCMCP_State_Checkpoint::load( $r['checkpoint_id'], 'menu', '1' );
$w['locations']['footer'] = $rich; set_theme_mod( 'nav_menu_locations', $w['locations'] );
call_user_func( $restorer['restore'], 1, $state );
check( 'a location goes back to its former menu and other locations stay', array( 'primary' => $reorder_menu, 'footer' => $rich ) === get_nav_menu_locations(), get_nav_menu_locations() );
check( 'a menu that does not exist cannot be assigned', 'wpcmcp_menu_not_found' === code( n02_write( 'menu-location-assign', array( 'location' => 'primary' ), 4040 ) ) );

/* Create. */
$make = static function ( $name ) { $d = call( 'menu-create', array( 'name' => $name, 'dry_run' => true ) ); return is_wp_error( $d ) ? $d : call( 'menu-create', array( 'name' => $name, 'confirm' => true, 'expected_state_hash' => $d['state_hash'] ) ); };
$count = count( $w['menus'] );
check( 'dry_run creates nothing', ! is_wp_error( call( 'menu-create', array( 'name' => 'Dry', 'dry_run' => true ) ) ) && $count === count( $w['menus'] ) );
$r = $make( 'Food & Drink' );
check( 'a menu name with & works', ! is_wp_error( $r ) && $r['after']['menu']['id'] > 0, $r );
check( 'a name that exists is refused before any write', 'wpcmcp_menu_exists' === code( $make( 'food & drink' ) ) );
$GLOBALS['n02_delete_fails'] = true;
add_filter( 'wp_get_nav_menu_items', $break = static function ( $items ) { return 'broken'; }, 2000 );
$r = $make( 'Cannot be removed' );
remove_filter( 'wp_get_nav_menu_items', $break, 2000 ); $GLOBALS['n02_delete_fails'] = false;
check( 'a created menu that cannot be removed is not called rolled back', 'wpcmcp_write_failed' === code( $r ) && false === err( $r, 'rolled_back' ), $r );

/* Every write: confirm, hash and capability. */
$inputs = array( 'menu-create' => array( 'name' => 'Z' ), 'menu-item-save' => array( 'menu_id' => 1, 'item' => array( 'id' => 11, 'title' => 'Z' ) ), 'menu-item-delete' => array( 'menu_id' => 1, 'item_id' => 11 ), 'menu-location-assign' => array( 'menu_id' => 1, 'location' => 'footer' ), 'menu-reorder' => array( 'menu_id' => $reorder_menu, 'items' => $good_reorder ) );
$snapshot = array( n02_stored( 1 ), n02_stored( $reorder_menu ), $w['locations'], count( $w['menus'] ) );
foreach ( $inputs as $name => $input ) {
	check( "$name needs confirm", 'wpcmcp_confirmation_required' === code( call( $name, $input ) ) );
	check( "$name refuses a stale hash", 'wpcmcp_edit_conflict' === code( call( $name, $input + array( 'confirm' => true, 'expected_state_hash' => 'stale' ) ) ) );
	$w['denied'] = array( 'wpcmcp_manage_menus' );
	check( "$name needs wpcmcp_manage_menus", 'ability_invalid_permissions' === code( call( $name, $input + array( 'confirm' => true, 'expected_state_hash' => 'x' ) ) ) );
	$w['denied'] = array();
}
check( 'none of these changed anything', $snapshot === array( n02_stored( 1 ), n02_stored( $reorder_menu ), $w['locations'], count( $w['menus'] ) ) );
finish();
