<?php
/**
 * In-memory WordPress for behaviour tests. Core semantics that have bitten this project are kept on purpose:
 * update_post_meta() and wp_insert_post() unslash, post type names are limited to 20 characters, and an ability's
 * execute() validates input, then checks permission, then runs the callback, then validates output.
 * This proves plugin logic only. It does not prove behaviour on a real WordPress; see docs/project-map.md.
 */
error_reporting( E_ALL );
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }

#[AllowDynamicProperties]
final class WP_Post {
	public $ID = 0; public $post_type = 'post'; public $post_status = 'draft'; public $post_title = ''; public $post_name = '';
	public $post_content = ''; public $post_excerpt = ''; public $post_parent = 0; public $post_author = 1; public $post_password = '';
	public $post_date_gmt = '2026-01-01 00:00:00'; public $post_modified_gmt = '2026-01-01 00:00:00'; public $menu_order = 0;
	public $db_id; public $title; public $url; public $type; public $object; public $object_id; public $menu_item_parent; public $target;
	public $classes; public $description; public $attr_title; public $xfn; public $_invalid;
	public function __construct( $data = array() ) { foreach ( $data as $k => $v ) { $this->$k = $v; } }
}
class WP_Error {
	private $code; private $message; private $data;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}

/** Reset every in-memory table. Call at the start of each scenario. */
function wps_reset() {
	$GLOBALS['wps'] = array(
		'posts' => array(), 'meta' => array(), 'options' => array(), 'next_id' => 1000, 'user' => 7, 'caps' => null, 'denied' => array(),
		'abilities' => isset( $GLOBALS['wps']['abilities'] ) ? $GLOBALS['wps']['abilities'] : array(), 'fail_insert' => '', 'fired' => array(),
		'menus' => array(), 'menu_items' => array(), 'locations' => array(), 'registered_locations' => array(), 'wrong' => array(),
		'post_types' => isset( $GLOBALS['wps']['post_types'] ) ? $GLOBALS['wps']['post_types'] : array(), 'terms' => array(), 'taxonomies' => array(), 'last_query' => array(),
	);
}
$GLOBALS['wps_hooks'] = array();
wps_reset();

/* Hooks. */
function add_filter( $h, $cb, $p = 10, $n = 1 ) { $GLOBALS['wps_hooks'][ $h ][ $p ][] = array( $cb, $n ); return true; }
function add_action( $h, $cb, $p = 10, $n = 1 ) { return add_filter( $h, $cb, $p, $n ); }
function has_filter( $h ) { return ! empty( $GLOBALS['wps_hooks'][ $h ] ); }
if ( ! function_exists( 'remove_filter' ) ) { function remove_filter( $h, $cb, $p = 10 ) { foreach ( isset( $GLOBALS['wps_hooks'][ $h ][ $p ] ) ? $GLOBALS['wps_hooks'][ $h ][ $p ] : array() as $i => $x ) { if ( $cb === $x[0] ) { unset( $GLOBALS['wps_hooks'][ $h ][ $p ][ $i ] ); return true; } } return false; } }
if ( ! function_exists( 'is_admin' ) ) { function is_admin() { return ! empty( $GLOBALS['wps']['is_admin'] ); } }
function remove_all_filters( $h ) { unset( $GLOBALS['wps_hooks'][ $h ] ); return true; }
function apply_filters( $h, $v = null, ...$a ) {
	$hooks = isset( $GLOBALS['wps_hooks'][ $h ] ) ? $GLOBALS['wps_hooks'][ $h ] : array(); ksort( $hooks );
	foreach ( $hooks as $list ) { foreach ( $list as $e ) { $v = call_user_func_array( $e[0], array_slice( array_merge( array( $v ), $a ), 0, max( 0, $e[1] ) ) ); } }
	return $v;
}
function do_action( $h, ...$a ) {
	$GLOBALS['wps']['fired'][] = $h;
	$hooks = isset( $GLOBALS['wps_hooks'][ $h ] ) ? $GLOBALS['wps_hooks'][ $h ] : array(); ksort( $hooks );
	foreach ( $hooks as $list ) { foreach ( $list as $e ) { call_user_func_array( $e[0], array_slice( $a, 0, $e[1] ) ); } }
}

/* Small helpers. */
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function __( $s ) { return $s; }
function esc_html__( $s ) { return $s; }
function wp_kses_post( $s ) { return (string) $s; }
function esc_url_raw( $s ) { return (string) $s; }
function wp_specialchars_decode( $s, $q = ENT_NOQUOTES ) { return htmlspecialchars_decode( (string) $s, $q ); }
function esc_html( $s ) { return htmlspecialchars( (string) $s, ENT_QUOTES ); }
function absint( $v ) { return abs( (int) $v ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function sanitize_key( $s ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $s ) ); }
function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
function wp_generate_uuid4() { return sprintf( 'uuid-%d', ++$GLOBALS['wps']['next_id'] ); }
function wp_slash( $v ) { return is_string( $v ) ? addslashes( $v ) : ( is_array( $v ) ? array_map( 'wp_slash', $v ) : $v ); }
function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : ( is_array( $v ) ? array_map( 'wp_unslash', $v ) : $v ); }
function wp_parse_args( $a, $d = array() ) { return array_merge( $d, (array) $a ); }
function trailingslashit( $s ) { return rtrim( $s, '/\\' ) . '/'; }
function plugin_dir_path( $f ) { return trailingslashit( dirname( $f ) ); }
function current_time( $t, $gmt = 0 ) { return gmdate( 'Y-m-d H:i:s' ); }
function rest_sanitize_boolean( $v ) { return is_string( $v ) ? ! in_array( strtolower( $v ), array( 'false', '0', '' ), true ) : (bool) $v; }
/** $GLOBALS['wps_home'] is the home address of a site in a subdirectory or on a port. */
function home_url( $p = '' ) { return ( isset( $GLOBALS['wps_home'] ) ? $GLOBALS['wps_home'] : 'https://example.test' ) . $p; }
function get_permalink( $p ) { return 'https://example.test/?p=' . ( is_object( $p ) ? $p->ID : $p ); }
function _doing_it_wrong( $f, $m, $v ) { $GLOBALS['wps']['wrong'][] = $f; }
function clean_post_cache( $id ) {}

/* Users. 'caps' null means every capability except those in 'denied'. Object capabilities may be denied as "edit_post:12". */
function get_current_user_id() { return $GLOBALS['wps']['user']; }
function is_user_logged_in() { return $GLOBALS['wps']['user'] > 0; }
function current_user_can( $cap, ...$args ) {
	$w = $GLOBALS['wps'];
	if ( ! $w['user'] || in_array( $cap, $w['denied'], true ) || ( $args && in_array( $cap . ':' . $args[0], $w['denied'], true ) ) ) { return false; }
	return null === $w['caps'] || in_array( $cap, $w['caps'], true );
}

/* Options. */
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['wps']['options'] ) ? $GLOBALS['wps']['options'][ $k ] : $d; }
// WordPress sanitizes every option on write; a test that defines sanitize_option() gets that too.
function update_option( $k, $v ) { if ( function_exists( 'sanitize_option' ) ) { $v = sanitize_option( $k, $v ); } $GLOBALS['wps']['options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['wps']['options'][ $k ] ); return true; }

/* Posts and post meta. */
function register_post_type( $t, $a = array() ) {
	if ( '' === $t || strlen( $t ) > 20 ) { return new WP_Error( 'post_type_length_invalid', $t ); }
	$a = array_merge( array( 'public' => false, 'show_ui' => false, 'hierarchical' => false, 'label' => $t ), $a );
	$cap = 'page' === $t ? 'page' : 'post';
	$GLOBALS['wps']['post_types'][ $t ] = (object) ( $a + array( 'name' => $t, 'labels' => (object) array( 'name' => $a['label'] ), 'cap' => (object) array( 'edit_posts' => 'edit_' . $cap . 's', 'publish_posts' => 'publish_' . $cap . 's', 'create_posts' => 'edit_' . $cap . 's' ) ) );
	return $GLOBALS['wps']['post_types'][ $t ];
}
function get_post_type_object( $t ) { return isset( $GLOBALS['wps']['post_types'][ $t ] ) ? $GLOBALS['wps']['post_types'][ $t ] : null; }
function post_type_exists( $t ) { return null !== get_post_type_object( $t ); }
function get_post_types( $args = array(), $output = 'names', $op = 'and' ) {
	$out = array();
	foreach ( $GLOBALS['wps']['post_types'] as $n => $o ) { foreach ( $args as $k => $v ) { if ( ( isset( $o->$k ) ? $o->$k : null ) !== $v ) { continue 2; } } $out[ $n ] = 'names' === $output ? $n : $o; }
	return $out;
}
function wps_post( $id, $data = array() ) { $GLOBALS['wps']['posts'][ $id ] = new WP_Post( array( 'ID' => $id ) + $data + array( 'post_title' => "Title $id", 'post_name' => "slug-$id" ) ); return $GLOBALS['wps']['posts'][ $id ]; }
function get_post( $id ) { $id = is_object( $id ) ? $id->ID : (int) $id; return isset( $GLOBALS['wps']['posts'][ $id ] ) ? clone $GLOBALS['wps']['posts'][ $id ] : null; }
function wp_insert_post( $p, $wp_error = false ) {
	if ( $GLOBALS['wps']['fail_insert'] === $p['post_type'] ) { return $wp_error ? new WP_Error( 'insert_failed', 'x' ) : 0; }
	$id = ++$GLOBALS['wps']['next_id']; $GLOBALS['wps']['posts'][ $id ] = new WP_Post( array( 'ID' => $id ) + wp_unslash( $p ) ); return $id;
}
function wp_update_post( $p, $wp_error = false ) {
	$p = (array) $p; if ( ! isset( $GLOBALS['wps']['posts'][ $p['ID'] ] ) ) { return $wp_error ? new WP_Error( 'invalid_post', 'x' ) : 0; }
	foreach ( wp_unslash( $p ) as $k => $v ) { $GLOBALS['wps']['posts'][ $p['ID'] ]->$k = $v; }
	$GLOBALS['wps']['posts'][ $p['ID'] ]->post_modified_gmt = '2026-02-02 00:00:' . sprintf( '%02d', ++$GLOBALS['wps']['next_id'] % 60 ); return $p['ID'];
}
function wp_delete_post( $id, $force = false ) { $p = get_post( $id ); $c = $p && 'attachment' !== $p->post_type ? apply_filters( 'pre_delete_post', null, $p, $force ) : null; if ( null !== $c ) { return $c; } unset( $GLOBALS['wps']['posts'][ $id ], $GLOBALS['wps']['meta'][ $id ] ); return $p; }
function metadata_exists( $t, $id, $k ) { return isset( $GLOBALS['wps']['meta'][ $id ][ $k ] ); }
function get_post_meta( $id, $k = '', $single = false ) { return isset( $GLOBALS['wps']['meta'][ $id ][ $k ] ) ? $GLOBALS['wps']['meta'][ $id ][ $k ] : ( $single ? '' : array() ); }
function update_post_meta( $id, $k, $v ) { $GLOBALS['wps']['meta'][ $id ][ $k ] = is_scalar( $v ) ? (string) wp_unslash( (string) $v ) : wp_unslash( $v ); return true; }
function delete_post_meta( $id, $k ) { unset( $GLOBALS['wps']['meta'][ $id ][ $k ] ); return true; }
function get_post_thumbnail_id( $p ) { return (int) get_post_meta( is_object( $p ) ? $p->ID : $p, '_thumbnail_id', true ); }
function get_page_template_slug( $p ) { return (string) get_post_meta( is_object( $p ) ? $p->ID : $p, '_wp_page_template', true ); }
function wps_query_posts( $q ) {
	$GLOBALS['wps']['last_query'] = $q; $out = array();
	foreach ( $GLOBALS['wps']['posts'] as $p ) {
		if ( isset( $q['post_type'] ) && ! in_array( $p->post_type, (array) $q['post_type'], true ) ) { continue; }
		if ( isset( $q['post_status'] ) && 'any' !== $q['post_status'] && ! in_array( $p->post_status, (array) $q['post_status'], true ) ) { continue; }
		if ( ( ! isset( $q['post_status'] ) || 'any' === $q['post_status'] ) && 'trash' === $p->post_status ) { continue; }
		if ( ! empty( $q['s'] ) && false === stripos( $p->post_title . $p->post_content, $q['s'] ) ) { continue; }
		if ( ! empty( $q['meta_key'] ) && (string) $q['meta_value'] !== (string) get_post_meta( $p->ID, $q['meta_key'], true ) ) { continue; }
		foreach ( isset( $q['meta_query'] ) ? $q['meta_query'] : array() as $m ) { if ( is_array( $m ) && (string) $m['value'] !== (string) get_post_meta( $p->ID, $m['key'], true ) ) { continue 2; } }
		$out[] = clone $p;
	}
	usort( $out, static function ( $a, $b ) use ( $q ) { return isset( $q['order'] ) && 'ASC' === strtoupper( $q['order'] ) ? $a->ID - $b->ID : $b->ID - $a->ID; } );
	return $out;
}
function wps_slice( $all, $q ) { $n = isset( $q['posts_per_page'] ) ? (int) $q['posts_per_page'] : 10; if ( $n < 0 ) { return $all; } $o = isset( $q['offset'] ) ? (int) $q['offset'] : ( max( 1, isset( $q['paged'] ) ? (int) $q['paged'] : 1 ) - 1 ) * $n; return array_slice( $all, $o, $n ); }
function wps_fields( $list, $q ) { return isset( $q['fields'] ) && 'ids' === $q['fields'] ? array_map( static function ( $p ) { return $p->ID; }, $list ) : $list; }
function get_posts( $q = array() ) { return wps_fields( wps_slice( wps_query_posts( $q + array( 'post_type' => 'post', 'post_status' => 'publish' ) ), $q + array( 'posts_per_page' => 5 ) ), $q ); }
class WP_Query {
	public $posts = array(); public $found_posts = 0; public $max_num_pages = 0;
	public function __construct( $q = array() ) { $all = wps_query_posts( $q ); $this->found_posts = count( $all ); $this->posts = wps_fields( wps_slice( $all, $q ), $q ); $n = isset( $q['posts_per_page'] ) ? (int) $q['posts_per_page'] : 10; $this->max_num_pages = $n > 0 ? (int) ceil( $this->found_posts / $n ) : 1; }
}

/* Terms: $wps['terms'][post_id][taxonomy] = list of (object){term_id,name,slug}. */
function get_object_taxonomies( $t, $output = 'names' ) { $n = isset( $GLOBALS['wps']['taxonomies'][ is_object( $t ) ? $t->post_type : $t ] ) ? $GLOBALS['wps']['taxonomies'][ is_object( $t ) ? $t->post_type : $t ] : array(); if ( 'names' === $output ) { return $n; } $o = array(); foreach ( $n as $x ) { $o[ $x ] = (object) array( 'name' => $x, 'label' => $x, 'hierarchical' => false, 'public' => true ); } return $o; }
function wp_get_object_terms( $id, $tax, $args = array() ) { $out = array(); foreach ( (array) $tax as $t ) { $out = array_merge( $out, isset( $GLOBALS['wps']['terms'][ $id ][ $t ] ) ? $GLOBALS['wps']['terms'][ $id ][ $t ] : array() ); } return $out; }
function get_the_terms( $id, $tax ) { $t = wp_get_object_terms( is_object( $id ) ? $id->ID : $id, $tax ); return $t ? $t : false; }

/* Classic menus. */
function wp_get_nav_menus() { return array_values( $GLOBALS['wps']['menus'] ); }
function wp_get_nav_menu_object( $m ) { $id = is_object( $m ) ? $m->term_id : (int) $m; return isset( $GLOBALS['wps']['menus'][ $id ] ) ? $GLOBALS['wps']['menus'][ $id ] : false; }
/* Like core: only published items by default, invalid items are dropped outside wp-admin, and the default ARRAY_A output renumbers menu_order. */
function wp_get_nav_menu_items( $m, $a = array() ) {
	$o = wp_get_nav_menu_object( $m ); if ( ! $o ) { return false; }
	$a += array( 'post_status' => 'publish', 'output' => 'ARRAY_A' ); $items = array();
	foreach ( isset( $GLOBALS['wps']['menu_items'][ $o->term_id ] ) ? $GLOBALS['wps']['menu_items'][ $o->term_id ] : array() as $p ) {
		if ( 'any' !== $a['post_status'] && ! in_array( $p->post_status, (array) $a['post_status'], true ) ) { continue; }
		$p = apply_filters( 'wp_setup_nav_menu_item', clone $p );
		if ( is_admin() || empty( $p->_invalid ) ) { $items[] = $p; }
	}
	if ( 'ARRAY_A' === $a['output'] ) { usort( $items, static function ( $x, $y ) { return $x->menu_order - $y->menu_order; } ); foreach ( $items as $i => $p ) { $p->menu_order = $i + 1; } }
	return apply_filters( 'wp_get_nav_menu_items', $items, $o, $a );
}
function get_nav_menu_locations() { return $GLOBALS['wps']['locations']; }
function get_registered_nav_menus() { return $GLOBALS['wps']['registered_locations']; }

/* Abilities API. */
function wps_schema_error( $v, $s, $at = 'input' ) {
	if ( empty( $s ) ) { return ''; }
	$types = isset( $s['type'] ) ? (array) $s['type'] : array(); $ok = ! $types;
	foreach ( $types as $t ) {
		$list = is_array( $v ) && ( array() === $v || array_keys( $v ) === range( 0, count( $v ) - 1 ) );
		if ( ( 'object' === $t && ( is_object( $v ) || ( is_array( $v ) && ( ! $list || array() === $v ) ) ) ) || ( 'array' === $t && $list ) || ( 'string' === $t && is_string( $v ) ) || ( 'integer' === $t && is_int( $v ) ) || ( 'number' === $t && ( is_int( $v ) || is_float( $v ) ) ) || ( 'boolean' === $t && is_bool( $v ) ) || ( 'null' === $t && null === $v ) ) { $ok = true; }
	}
	if ( ! $ok ) { return "$at is not of type " . implode( ',', $types ); }
	if ( isset( $s['enum'] ) && ! in_array( $v, $s['enum'], true ) ) { return "$at is not one of the allowed values"; }
	if ( isset( $s['minimum'] ) && is_numeric( $v ) && $v < $s['minimum'] || isset( $s['maximum'] ) && is_numeric( $v ) && $v > $s['maximum'] ) { return "$at is out of range"; }
	if ( is_string( $v ) && ( isset( $s['minLength'] ) && strlen( $v ) < $s['minLength'] || isset( $s['maxLength'] ) && strlen( $v ) > $s['maxLength'] ) ) { return "$at has the wrong length"; }
	$v = is_object( $v ) ? (array) $v : $v;
	if ( is_array( $v ) ) {
		if ( in_array( 'array', $types, true ) && ( isset( $s['minItems'] ) && count( $v ) < $s['minItems'] || isset( $s['maxItems'] ) && count( $v ) > $s['maxItems'] ) ) { return "$at has the wrong number of items"; }
		foreach ( isset( $s['required'] ) ? $s['required'] : array() as $r ) { if ( ! array_key_exists( $r, $v ) ) { return "$at.$r is required"; } }
		foreach ( $v as $k => $x ) {
			if ( isset( $s['properties'][ $k ] ) ) { $e = wps_schema_error( $x, $s['properties'][ $k ], "$at.$k" ); } elseif ( isset( $s['items'] ) && is_int( $k ) ) { $e = wps_schema_error( $x, $s['items'], "$at.$k" ); } else { $e = is_string( $k ) && isset( $s['additionalProperties'] ) && false === $s['additionalProperties'] ? "$at.$k is not allowed" : ''; }
			if ( $e ) { return $e; }
		}
	}
	return '';
}
class WP_Ability {
	private $n; private $a;
	public function __construct( $n, $a ) { $this->n = $n; $this->a = $a; }
	public function get_name() { return $this->n; }
	public function get_label() { return $this->a['label']; }
	public function get_description() { return $this->a['description']; }
	public function get_category() { return $this->a['category']; }
	public function get_input_schema() { return isset( $this->a['input_schema'] ) ? $this->a['input_schema'] : array(); }
	public function get_output_schema() { return isset( $this->a['output_schema'] ) ? $this->a['output_schema'] : array(); }
	public function get_meta() { return isset( $this->a['meta'] ) ? $this->a['meta'] : array(); }
	public function check_permissions( $i = null ) { return call_user_func( $this->a['permission_callback'], $i ); }
	public function execute( $i = null ) {
		$s = $this->get_input_schema();
		if ( ! $s && null !== $i ) { return new WP_Error( 'ability_missing_input_schema', 'no input schema' ); }
		$e = $s ? wps_schema_error( $i, $s ) : ''; if ( $e ) { return new WP_Error( 'ability_invalid_input', $e, array( 'status' => 400 ) ); }
		if ( true !== $this->check_permissions( $i ) ) { return new WP_Error( 'ability_invalid_permissions', 'no permission' ); }
		do_action( 'wp_before_execute_ability', $this->n, $i );
		$r = $s ? call_user_func( $this->a['execute_callback'], $i ) : call_user_func( $this->a['execute_callback'] );
		if ( is_wp_error( $r ) ) { return $r; }
		$e = wps_schema_error( $r, $this->get_output_schema(), 'output' ); if ( $e ) { return new WP_Error( 'ability_invalid_output', $e ); }
		do_action( 'wp_after_execute_ability', $this->n, $i, $r );
		return $r;
	}
}
function wp_register_ability( $n, $a ) {
	$a = apply_filters( 'wp_register_ability_args', $a, $n );
	if ( ! is_array( $a ) || ! preg_match( '#^[a-z0-9-]+(/[a-z0-9-]+)+$#', $n ) || isset( $GLOBALS['wps']['abilities'][ $n ] ) || ! is_callable( isset( $a['execute_callback'] ) ? $a['execute_callback'] : null ) || ! is_callable( isset( $a['permission_callback'] ) ? $a['permission_callback'] : null ) || empty( $a['label'] ) || empty( $a['description'] ) || empty( $a['category'] ) ) { _doing_it_wrong( 'wp_register_ability', $n, '6.9.0' ); return null; }
	return $GLOBALS['wps']['abilities'][ $n ] = new WP_Ability( $n, $a );
}
function wp_register_ability_category( $n, $a ) { return true; }
function wp_has_ability( $n ) { return isset( $GLOBALS['wps']['abilities'][ $n ] ); }
function wp_get_ability( $n ) { if ( ! wp_has_ability( $n ) ) { _doing_it_wrong( 'wp_get_ability', $n, '6.9.0' ); return null; } return $GLOBALS['wps']['abilities'][ $n ]; }
function wp_get_abilities() { return $GLOBALS['wps']['abilities']; }

/* Roles. */
class WP_Role {
	public $capabilities = array();
	public function has_cap( $c ) { return ! empty( $this->capabilities[ $c ] ); }
	public function add_cap( $c, $grant = true ) { $this->capabilities[ $c ] = $grant; }
	public function remove_cap( $c ) { unset( $this->capabilities[ $c ] ); }
}
function get_role( $r ) { return isset( $GLOBALS['wps_roles'][ $r ] ) ? $GLOBALS['wps_roles'][ $r ] : null; }
function add_role( $r, $label, $caps = array() ) { $o = new WP_Role(); $o->capabilities = $caps; $GLOBALS['wps_roles'][ $r ] = $o; return $o; }
