<?php
/**
 * N01: read classic navigation menus and theme menu locations. Writes belong to N02, block-theme navigation to N03.
 * Task: docs/tasks/N01.md
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Menus_Read {
	const CAPABILITY = 'wpcmcp_manage_menus';

	/* Loaded before the text domain may be used, so these definitions are not translated. */
	public static function abilities() {
		return array(
			array(
				'name'          => 'menu-list',
				'label'         => 'List Menus',
				'description'   => 'Lists the classic navigation menus, including empty ones, with their item counts and the theme locations each one is assigned to. Call this first, then menu-get for one menu.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'list_menus' ),
				'input_schema'  => self::empty_input(),
				'output_schema' => self::list_output( self::menu_summary_schema() ),
				'keywords'      => array( 'menu', 'menus', 'navigation', 'nav', 'header', 'footer' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'menu-location-list',
				'label'         => 'List Menu Locations',
				'description'   => 'Lists the theme menu locations that the active theme registers, with the menu assigned to each one (menu_id 0 when none). Use menu-list to find menu IDs.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'list_locations' ),
				'input_schema'  => self::empty_input(),
				'output_schema' => self::list_output( self::location_schema() ),
				'keywords'      => array( 'menu', 'location', 'theme', 'header', 'footer' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'menu-get',
				'label'         => 'Get Menu',
				'description'   => 'Reads one classic navigation menu: its items in menu order, its theme locations, and a state_hash that identifies this exact state for guarded writes. Get menu_id from menu-list.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'get_menu' ),
				'input_schema'  => self::menu_id_input(),
				'output_schema' => self::menu_get_output(),
				'keywords'      => array( 'menu', 'navigation', 'nav', 'items', 'hash' ),
				'idempotent'    => true,
			),
		);
	}

	public static function list_menus( $input = array() ) {
		$menus = wp_get_nav_menus( array( 'hide_empty' => false ) );
		if ( ! is_array( $menus ) ) {
			return self::unavailable();
		}
		$assigned = (array) get_nav_menu_locations();
		$items    = array();
		foreach ( $menus as $menu ) {
			$id      = (int) $menu->term_id;
			$items[] = array(
				'id'        => $id,
				'name'      => (string) $menu->name,
				'slug'      => (string) $menu->slug,
				'count'     => (int) $menu->count,
				'locations' => self::locations_of( $assigned, $id ),
			);
		}
		return array( 'items' => $items );
	}

	public static function list_locations( $input = array() ) {
		$registered = (array) get_registered_nav_menus();
		$assigned   = (array) get_nav_menu_locations();
		$items      = array();
		foreach ( $registered as $location => $label ) {
			$items[] = array(
				'location' => (string) $location,
				'label'    => (string) $label,
				'menu_id'  => (int) ( $assigned[ $location ] ?? 0 ),
			);
		}
		return array( 'items' => $items );
	}

	public static function get_menu( $input = array() ) {
		$state = self::menu_state( (int) ( $input['menu_id'] ?? 0 ) );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		$state['state_hash'] = WPCMCP_Guard::state_hash( $state );
		return $state;
	}

	/**
	 * The state of one menu: array( 'menu' => ..., 'items' => ... ), or a WP_Error. Writes (N02) reuse it,
	 * so do not change its keys: the state hash is computed from this array.
	 */
	public static function menu_state( $menu_id ) {
		$menu_id = (int) $menu_id;
		$menu    = $menu_id > 0 ? wp_get_nav_menu_object( $menu_id ) : false;
		// wp_get_nav_menu_object() also matches a slug or a name, so check the ID that was asked for.
		if ( ! $menu || (int) $menu->term_id !== $menu_id ) {
			return self::not_found();
		}
		// Outside wp-admin core drops items whose object is gone or in the trash. Without them a write could not see,
		// reorder or restore the whole menu, so clear core's mark while it reads and remember which items had it.
		$invalid = array();
		$unmark  = static function ( $item ) use ( &$invalid ) {
			if ( is_object( $item ) && ! empty( $item->_invalid ) ) {
				$invalid[ (int) $item->ID ] = true;
				$item->_invalid             = false;
			}
			return $item;
		};
		add_filter( 'wp_setup_nav_menu_item', $unmark, PHP_INT_MAX );
		try {
			// OBJECT keeps the stored menu_order. The default ARRAY_A makes core renumber it 1..n.
			$raw = wp_get_nav_menu_items( $menu_id, array( 'post_status' => 'any', 'output' => 'OBJECT' ) );
		} finally {
			remove_filter( 'wp_setup_nav_menu_item', $unmark, PHP_INT_MAX );
		}
		if ( ! is_array( $raw ) ) {
			return self::not_found();
		}
		$items = array();
		foreach ( $raw as $item ) {
			$items[] = self::item_state( $item, isset( $invalid[ (int) $item->ID ] ) );
		}
		usort(
			$items,
			static function ( $a, $b ) {
				return array( $a['position'], $a['id'] ) <=> array( $b['position'], $b['id'] );
			}
		);
		return array(
			'menu'  => array(
				'id'        => $menu_id,
				'name'      => (string) $menu->name,
				'slug'      => (string) $menu->slug,
				'locations' => self::locations_of( (array) get_nav_menu_locations(), $menu_id ),
			),
			'items' => $items,
		);
	}

	private static function item_state( $item, $invalid ) {
		return array(
			'id'          => (int) $item->ID,
			'title'       => (string) ( $item->title ?? '' ),
			'url'         => (string) ( $item->url ?? '' ),
			'type'        => (string) ( $item->type ?? '' ),
			'object'      => (string) ( $item->object ?? '' ),
			'object_id'   => (int) ( $item->object_id ?? 0 ),
			'parent_id'   => (int) ( $item->menu_item_parent ?? 0 ),
			'position'    => (int) ( $item->menu_order ?? 0 ),
			'target'      => (string) ( $item->target ?? '' ),
			'classes'     => self::css_classes( $item->classes ?? array() ),
			'description' => (string) ( $item->description ?? '' ),
			'attr_title'  => (string) ( $item->attr_title ?? '' ),
			'xfn'         => (string) ( $item->xfn ?? '' ),
			'invalid'     => $invalid,
		);
	}

	private static function css_classes( $classes ) {
		$out = array();
		foreach ( (array) $classes as $class ) {
			$class = trim( (string) $class );
			if ( '' !== $class ) {
				$out[] = $class;
			}
		}
		return $out;
	}

	private static function locations_of( $assigned, $menu_id ) {
		$locations = array();
		foreach ( $assigned as $location => $assigned_menu ) {
			if ( (int) $assigned_menu === $menu_id ) {
				$locations[] = (string) $location;
			}
		}
		return $locations;
	}

	private static function not_found() {
		return new WP_Error( 'wpcmcp_menu_not_found', __( 'The menu was not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
	}

	private static function unavailable() {
		return new WP_Error( 'wpcmcp_menus_unavailable', __( 'The menus could not be read.', 'wp-control-mcp' ), array( 'status' => 500 ) );
	}

	private static function empty_input() {
		return array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false );
	}

	private static function menu_id_input() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'menu_id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Menu ID from menu-list.' ),
			),
			'required'             => array( 'menu_id' ),
			'additionalProperties' => false,
		);
	}

	private static function list_output( $item_schema ) {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'items' => array( 'type' => 'array', 'items' => $item_schema ),
			),
			'required'             => array( 'items' ),
			'additionalProperties' => false,
		);
	}

	private static function menu_summary_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'        => array( 'type' => 'integer' ),
				'name'      => array( 'type' => 'string' ),
				'slug'      => array( 'type' => 'string' ),
				'count'     => array( 'type' => 'integer' ),
				'locations' => self::string_list(),
			),
			'required'             => array( 'id', 'name', 'slug', 'count', 'locations' ),
			'additionalProperties' => false,
		);
	}

	private static function location_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'location' => array( 'type' => 'string' ),
				'label'    => array( 'type' => 'string' ),
				'menu_id'  => array( 'type' => 'integer' ),
			),
			'required'             => array( 'location', 'label', 'menu_id' ),
			'additionalProperties' => false,
		);
	}

	private static function menu_get_output() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'menu'       => array(
					'type'                 => 'object',
					'properties'           => array(
						'id'        => array( 'type' => 'integer' ),
						'name'      => array( 'type' => 'string' ),
						'slug'      => array( 'type' => 'string' ),
						'locations' => self::string_list(),
					),
					'required'             => array( 'id', 'name', 'slug', 'locations' ),
					'additionalProperties' => false,
				),
				'items'      => array( 'type' => 'array', 'items' => self::item_schema() ),
				'state_hash' => array( 'type' => 'string' ),
			),
			'required'             => array( 'menu', 'items', 'state_hash' ),
			'additionalProperties' => false,
		);
	}

	private static function item_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'          => array( 'type' => 'integer' ),
				'title'       => array( 'type' => 'string' ),
				'url'         => array( 'type' => 'string' ),
				'type'        => array( 'type' => 'string' ),
				'object'      => array( 'type' => 'string' ),
				'object_id'   => array( 'type' => 'integer' ),
				'parent_id'   => array( 'type' => 'integer' ),
				'position'    => array( 'type' => 'integer' ),
				'target'      => array( 'type' => 'string' ),
				'classes'     => self::string_list(),
				'description' => array( 'type' => 'string' ),
				'attr_title'  => array( 'type' => 'string' ),
				'xfn'         => array( 'type' => 'string' ),
				'invalid'     => array( 'type' => 'boolean' ),
			),
			'required'             => array( 'id', 'title', 'url', 'type', 'object', 'object_id', 'parent_id', 'position', 'target', 'classes', 'description', 'attr_title', 'xfn', 'invalid' ),
			'additionalProperties' => false,
		);
	}

	private static function string_list() {
		return array( 'type' => 'array', 'items' => array( 'type' => 'string' ) );
	}
}
