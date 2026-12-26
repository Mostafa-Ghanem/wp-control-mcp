<?php
/** N01: menu-list, menu-get, menu-location-list. Task: docs/tasks/N01.md */
require __DIR__ . '/../lib/harness.php';
load_module( 'menus-read' ); manifest_check( 'menus-read' );
function item( $id, $o = array() ) { return new WP_Post( $o + array( 'ID' => $id, 'db_id' => $id, 'post_type' => 'nav_menu_item', 'post_status' => 'publish', 'title' => "Item $id", 'url' => "https://example.test/$id", 'type' => 'custom', 'object' => 'custom', 'object_id' => (string) $id, 'menu_item_parent' => '0', 'menu_order' => $id, 'target' => '', 'classes' => array( '' ), 'description' => '', 'attr_title' => '', 'xfn' => '' ) ); }
$w = &$GLOBALS['wps'];
$w['menus'] = array( 3 => (object) array( 'term_id' => 3, 'name' => 'Main', 'slug' => 'main', 'count' => 3 ), 4 => (object) array( 'term_id' => 4, 'name' => 'Empty', 'slug' => 'empty', 'count' => 0 ) );
$w['menu_items'] = array( 3 => array( item( 12, array( 'title' => 'Second', 'menu_order' => 2, 'menu_item_parent' => '11', 'classes' => array( 'cta', '', 'big' ), 'target' => '_blank' ) ), item( 11, array( 'title' => 'الرئيسية', 'menu_order' => 1 ) ), item( 13, array( 'type' => 'post_type', 'object' => 'page', 'object_id' => '99', '_invalid' => true ) ) ) );
$w['locations'] = array( 'primary' => 3, 'footer' => 0 ); $w['registered_locations'] = array( 'primary' => 'Primary menu', 'footer' => 'Footer', 'social' => 'Social' );

$r = call( 'menu-list' );
check( 'menus are listed', array( 'items' => array( array( 'id' => 3, 'name' => 'Main', 'slug' => 'main', 'count' => 3, 'locations' => array( 'primary' ) ), array( 'id' => 4, 'name' => 'Empty', 'slug' => 'empty', 'count' => 0, 'locations' => array() ) ) ) === $r, $r );
$r = call( 'menu-location-list' );
check( 'every registered location is listed, 0 when empty', array( 'items' => array( array( 'location' => 'primary', 'label' => 'Primary menu', 'menu_id' => 3 ), array( 'location' => 'footer', 'label' => 'Footer', 'menu_id' => 0 ), array( 'location' => 'social', 'label' => 'Social', 'menu_id' => 0 ) ) ) === $r, $r );
$r = call( 'menu-get', array( 'menu_id' => 3 ) );
check( 'items are in menu order', ! is_wp_error( $r ) && array( 11, 12, 13 ) === array_column( $r['items'], 'id' ), $r );
$i = is_wp_error( $r ) ? array() : $r['items'][1];
check( 'item fields and types', array( 'id' => 12, 'title' => 'Second', 'url' => 'https://example.test/12', 'type' => 'custom', 'object' => 'custom', 'object_id' => 12, 'parent_id' => 11, 'position' => 2, 'target' => '_blank', 'classes' => array( 'cta', 'big' ), 'description' => '', 'attr_title' => '', 'xfn' => '', 'invalid' => false ) === $i, $i );
check( 'a broken item is flagged', true === ( $r['items'][2]['invalid'] ?? null ) );
check( 'position is the stored menu_order, not a renumbered one', array( 1, 2, 13 ) === array_column( $r['items'] ?? array(), 'position' ), $r );
check( 'core hides broken items again after the read', array( 11, 12 ) === array_column( wp_get_nav_menu_items( 3 ), 'ID' ) );
check( 'menu summary', array( 'id' => 3, 'name' => 'Main', 'slug' => 'main', 'locations' => array( 'primary' ) ) === ( $r['menu'] ?? null ), $r );
check( 'state_hash is the guard hash of menu_state()', WPCMCP_Guard::state_hash( WPCMCP_Menus_Read::menu_state( 3 ) ) === ( $r['state_hash'] ?? '' ) );
$h = $r['state_hash'] ?? ''; $w['menu_items'][3][0]->title = 'Changed';
check( 'the hash changes with an item', $h !== ( call( 'menu-get', array( 'menu_id' => 3 ) )['state_hash'] ?? $h ) );
$w['menu_items'][3][0]->title = 'Second'; $w['locations']['footer'] = 3;
check( 'the hash changes with a location', $h !== ( call( 'menu-get', array( 'menu_id' => 3 ) )['state_hash'] ?? $h ) );
check( 'an empty menu works', array() === ( call( 'menu-get', array( 'menu_id' => 4 ) )['items'] ?? null ) );
check( 'an unknown menu', 'wpcmcp_menu_not_found' === code( call( 'menu-get', array( 'menu_id' => 9 ) ) ) && 404 === err( call( 'menu-get', array( 'menu_id' => 9 ) ), 'status' ) );
check( 'menu_id is required', 'ability_invalid_input' === code( call( 'menu-get', array() ) ) );
$w['denied'] = array( 'wpcmcp_manage_menus' );
foreach ( array( 'menu-list' => array(), 'menu-location-list' => array(), 'menu-get' => array( 'menu_id' => 3 ) ) as $n => $a ) { check( "$n needs wpcmcp_manage_menus", 'ability_invalid_permissions' === code( call( $n, $a ) ) ); }
check( 'the service role receives only that capability', array( 'wpcmcp_manage_menus' ) === WPCMCP_Module_Registry::service_caps(), WPCMCP_Module_Registry::service_caps() );
finish();
