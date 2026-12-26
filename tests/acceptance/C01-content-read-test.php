<?php
/** C01: post-type-list, content-list, content-get. Task: docs/tasks/C01.md */
require __DIR__ . '/../lib/harness.php';
foreach ( array( 'post' => 1, 'page' => 1, 'project' => 1, 'attachment' => 1, 'secret_ui' => 0 ) as $t => $public ) { register_post_type( $t, array( 'public' => (bool) $public, 'show_ui' => true, 'label' => ucfirst( $t ), 'hierarchical' => 'page' === $t ) ); }
foreach ( array( 'revision', 'nav_menu_item', 'wp_block', 'wpcmcp_audit' ) as $t ) { register_post_type( $t, array( 'show_ui' => 'wp_block' === $t ) ); }
load_module( 'content-read' ); manifest_check( 'content-read' );
$w = &$GLOBALS['wps']; $w['taxonomies'] = array( 'post' => array( 'category', 'post_tag' ) );
wps_post( 1, array( 'post_status' => 'publish', 'post_title' => 'مقال', 'post_content' => '<!-- wp:paragraph --><p>Hi</p>', 'post_password' => 'hunter2' ) );
wps_post( 2, array( 'post_status' => 'draft' ) ); wps_post( 3, array( 'post_type' => 'project', 'post_status' => 'publish' ) );
wps_post( 4, array( 'post_status' => 'private' ) ); wps_post( 6, array( 'post_type' => 'wpcmcp_audit', 'post_status' => 'private' ) ); wps_post( 7, array( 'post_type' => 'revision', 'post_status' => 'inherit' ) );
$w['terms'][1]['category'] = array( (object) array( 'term_id' => 21, 'name' => 'News', 'slug' => 'news', 'taxonomy' => 'category' ) );
update_post_meta( 1, '_thumbnail_id', 55 ); update_post_meta( 1, 'api_key', 'sk-secret' );

$r = call( 'post-type-list' );
check( 'only editable content types are listed', array( 'post', 'page', 'project', 'secret_ui' ) === ( is_wp_error( $r ) ? $r : array_column( $r['items'], 'name' ) ), $r );
check( 'type fields', array( 'name' => 'post', 'label' => 'Post', 'public' => true, 'hierarchical' => false, 'taxonomies' => array( 'category', 'post_tag' ) ) === ( $r['items'][0] ?? null ), $r );
$w['denied'] = array( 'edit_pages' ); check( 'types the user cannot edit are left out', ! in_array( 'page', array_column( call( 'post-type-list' )['items'] ?? array( array( 'name' => 'page' ) ), 'name' ), true ) ); $w['denied'] = array();

$r = call( 'content-list', array( 'post_type' => 'post' ) );
check( 'posts of the type, newest first, any status', array( 4, 2, 1 ) === ( is_wp_error( $r ) ? $r : array_column( $r['items'], 'id' ) ), $r );
check( 'list paging', 3 === ( $r['total'] ?? 0 ) && 1 === $r['page'] && 20 === $r['per_page'], $r );
$q = $w['last_query'];
check( 'plugins such as WPML cannot narrow the list to one language', true === ( $q['suppress_filters'] ?? null ), $q );
check( 'items with the same date keep one order across pages', array( 'date' => 'DESC', 'ID' => 'DESC' ) === ( $q['orderby'] ?? null ), $q );
$item = $r['items'][2] ?? array(); ksort( $item );
check( 'list items are summaries', array( 'id', 'modified_gmt', 'permalink', 'post_type', 'slug', 'status', 'title' ) === array_keys( $item ), $item );
check( 'status filter', array( 2 ) === array_column( call( 'content-list', array( 'post_type' => 'post', 'status' => 'draft' ) )['items'] ?? array(), 'id' ) );
check( 'second page', array( 1 ) === array_column( call( 'content-list', array( 'post_type' => 'post', 'per_page' => 2, 'page' => 2 ) )['items'] ?? array(), 'id' ) );
$w['denied'] = array( 'edit_post:4' ); check( 'items the user cannot edit are left out', array( 2, 1 ) === array_column( call( 'content-list', array( 'post_type' => 'post' ) )['items'] ?? array(), 'id' ) ); $w['denied'] = array();
foreach ( array( 'wpcmcp_audit', 'revision', 'nav_menu_item', 'attachment', 'nope' ) as $t ) { check( "type $t is refused", 'wpcmcp_post_type_not_allowed' === code( call( 'content-list', array( 'post_type' => $t ) ) ) ); }
check( 'per_page is limited to 100', 'ability_invalid_input' === code( call( 'content-list', array( 'post_type' => 'post', 'per_page' => 101 ) ) ) );

$r = call( 'content-get', array( 'post_id' => 1 ) );
$keys = is_wp_error( $r ) ? array() : array_keys( $r['post'] ); sort( $keys );
check( 'post fields', array( 'author_id', 'content', 'date_gmt', 'elementor_enabled', 'excerpt', 'featured_media_id', 'id', 'modified_gmt', 'parent_id', 'password_protected', 'permalink', 'post_type', 'slug', 'status', 'template', 'terms', 'title' ) === $keys, $keys );
check( 'raw content, thumbnail and terms', '<!-- wp:paragraph --><p>Hi</p>' === ( $r['post']['content'] ?? '' ) && 55 === $r['post']['featured_media_id'] && array( 21 ) === $r['post']['terms']['category'] && array() === $r['post']['terms']['post_tag'], $r );
check( 'the password and custom fields never leave the site', true === ( $r['post']['password_protected'] ?? null ) && false === strpos( json_encode( $r ), 'hunter2' ) && false === strpos( json_encode( $r ), 'sk-secret' ) );
check( 'state_hash is the guard hash of content_state()', WPCMCP_Guard::state_hash( WPCMCP_Content_Read::content_state( get_post( 1 ) ) ) === ( $r['state_hash'] ?? '' ) );
$h = $r['state_hash'] ?? ''; $w['terms'][1]['category'] = array(); check( 'the hash covers terms', $h !== ( call( 'content-get', array( 'post_id' => 1 ) )['state_hash'] ?? $h ) );
check( 'custom post types work', 'project' === ( call( 'content-get', array( 'post_id' => 3 ) )['post']['post_type'] ?? '' ) );
foreach ( array( 6, 7, 999 ) as $id ) { check( "post $id looks missing", 'wpcmcp_content_not_found' === code( call( 'content-get', array( 'post_id' => $id ) ) ) ); }
$w['denied'] = array( 'edit_post:1' ); check( 'edit_post is checked per post', 'wpcmcp_forbidden' === code( call( 'content-get', array( 'post_id' => 1 ) ) ) );
$w['denied'] = array( 'edit_posts' ); check( 'edit_posts is required', 'ability_invalid_permissions' === code( call( 'content-list', array( 'post_type' => 'post' ) ) ) );
finish();
