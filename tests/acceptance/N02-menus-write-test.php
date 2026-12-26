<?php
/** N02: guarded writes for classic menus. Task: docs/tasks/N02.md */
require __DIR__ . '/../lib/harness.php';

/* The shared in-memory WordPress does not include classic menu write functions. Keep these local to this test. */
if ( ! function_exists( 'wp_create_nav_menu' ) ) {
	function wp_create_nav_menu( $name ) {
		$name = wp_unslash( $name );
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
if ( ! function_exists( 'wp_update_nav_menu_item' ) ) {
	function wp_update_nav_menu_item( $menu_id = 0, $menu_item_db_id = 0, $menu_item_data = array(), $fire_after_hooks = true ) {
		$w = &$GLOBALS['wps'];
		$w['menu_updates'] = isset( $w['menu_updates'] ) ? $w['menu_updates'] + 1 : 1;
		if ( ! empty( $w['fail_menu_update_at'] ) && $w['menu_updates'] === $w['fail_menu_update_at'] ) {
			$w['fail_menu_update_at'] = 0;
			return new WP_Error( 'menu_item_update_failed', 'injected failure' );
		}
		if ( ! isset( $w['menus'][ $menu_id ] ) ) { return new WP_Error( 'invalid_menu_id', 'missing menu' ); }
		$d = wp_parse_args( wp_unslash( $menu_item_data ), array(
			'menu-item-db-id' => $menu_item_db_id, 'menu-item-object-id' => 0, 'menu-item-object' => '', 'menu-item-parent-id' => 0,
			'menu-item-position' => 0, 'menu-item-type' => 'custom', 'menu-item-title' => '', 'menu-item-url' => '',
			'menu-item-description' => '', 'menu-item-attr-title' => '', 'menu-item-target' => '', 'menu-item-classes' => '',
			'menu-item-xfn' => '', 'menu-item-status' => '',
		) );
		$id = (int) $menu_item_db_id;
		if ( ! $id ) { $id = ++$w['next_id']; }
		$classes = $d['menu-item-classes'];
		if ( ! is_array( $classes ) ) { $classes = preg_split( '/\s+/', trim( (string) $classes ), -1, PREG_SPLIT_NO_EMPTY ); }
		$type = (string) $d['menu-item-type'];
		$object = 'custom' === $type ? 'custom' : (string) $d['menu-item-object'];
		$object_id = 'custom' === $type ? $id : (int) $d['menu-item-object-id'];
		$url = 'custom' === $type ? trim( (string) $d['menu-item-url'] ) : ( 'post_type' === $type ? get_permalink( $object_id ) : (string) $d['menu-item-url'] );
		$item = new WP_Post( array(
			'ID' => $id, 'db_id' => $id, 'post_type' => 'nav_menu_item', 'post_status' => 'publish' === $d['menu-item-status'] ? 'publish' : 'draft',
			'title' => (string) $d['menu-item-title'], 'url' => $url, 'type' => $type, 'object' => $object, 'object_id' => $object_id,
			'menu_item_parent' => (string) (int) $d['menu-item-parent-id'], 'menu_order' => (int) $d['menu-item-position'],
			'target' => (string) $d['menu-item-target'], 'classes' => $classes, 'description' => (string) $d['menu-item-description'],
			'attr_title' => (string) $d['menu-item-attr-title'], 'xfn' => (string) $d['menu-item-xfn'], '_invalid' => false,
		) );
		$found = false;
		foreach ( $w['menu_items'][ $menu_id ] as $i => $old ) {
			if ( (int) $old->ID === $id ) { $w['menu_items'][ $menu_id ][ $i ] = $item; $found = true; break; }
		}
		if ( ! $found ) { $w['menu_items'][ $menu_id ][] = $item; }
		$w['posts'][ $id ] = $item;
		$w['menus'][ $menu_id ]->count = count( $w['menu_items'][ $menu_id ] );
		return $id;
	}
}
if ( ! function_exists( 'wp_delete_nav_menu' ) ) {
	function wp_delete_nav_menu( $menu_id ) {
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
function n02_keep_existing_menu_posts( $items, $menu, $args ) {
	return array_values( array_filter( (array) $items, static function ( $item ) { return isset( $GLOBALS['wps']['posts'][ (int) $item->ID ] ); } ) );
}
add_filter( 'wp_get_nav_menu_items', 'n02_keep_existing_menu_posts', 1000, 3 );

function n02_seed_item( $id, $overrides = array() ) {
	$item = new WP_Post( $overrides + array(
		'ID' => $id, 'db_id' => $id, 'post_type' => 'nav_menu_item', 'post_status' => 'publish', 'title' => "Item $id",
		'url' => "https://example.test/$id", 'type' => 'custom', 'object' => 'custom', 'object_id' => $id,
		'menu_item_parent' => '0', 'menu_order' => $id - 10, 'target' => '', 'classes' => array( 'seed' ), 'description' => '',
		'attr_title' => '', 'xfn' => '', '_invalid' => false,
	) );
	$GLOBALS['wps']['posts'][ $id ] = $item;
	return $item;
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
$w['next_id'] = 100;
$w['menu_updates'] = 0;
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
for ( $i = 1; $i <= 5; $i++ ) { $w['menu_items'][ $reorder_menu ][] = n02_seed_item( 200 + $i, array( 'title' => "Reorder $i", 'menu_order' => $i, 'post_status' => 1 === $i ? 'draft' : 'publish' ) ); }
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
finish();
