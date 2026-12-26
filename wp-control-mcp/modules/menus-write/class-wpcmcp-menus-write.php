<?php
/** Classic menu writes. N02 owns this module; block navigation is handled elsewhere. */
defined( 'ABSPATH' ) || exit;

final class WPCMCP_Menus_Write {
	const CAPABILITY = 'wpcmcp_manage_menus';
	const RESTORE_CONTEXT_OPTION = '_wpcmcp_menu_write_restore_context';
	private static $last_restore_id_changes = array();

	public static function abilities() {
		return array(
			array(
				'name'          => 'menu-create',
				'label'         => 'Create Menu',
				'description'   => 'Creates an empty classic navigation menu. Run with dry_run to get the state hash, then confirm the write.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'create_menu' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array( 'name' => array( 'type' => 'string', 'minLength' => 1, 'description' => 'Name for the new classic menu.' ) ),
					array( 'name' )
				),
				'output_schema' => self::write_output_schema(),
				'keywords'      => array( 'menu', 'navigation', 'create' ),
				'idempotent'    => false,
			),
			array(
				'name'          => 'menu-item-save',
				'label'         => 'Add or Update Menu Item',
				'description'   => 'Adds a classic menu item or updates the supplied fields of an existing item. Get the menu and its state_hash first.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'save_item' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'menu_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'item'    => self::item_input_schema(),
					),
					array( 'menu_id', 'item' )
				),
				'output_schema' => self::write_output_schema(),
				'keywords'      => array( 'menu', 'navigation', 'item', 'link', 'page' ),
				'idempotent'    => false,
			),
			array(
				'name'          => 'menu-item-delete',
				'label'         => 'Delete Menu Item',
				'description'   => 'Deletes one item from a classic menu and moves its direct children to its parent. Get the menu and its state_hash first.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'delete_item' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'menu_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'item_id' => array( 'type' => 'integer', 'minimum' => 1 ),
					),
					array( 'menu_id', 'item_id' )
				),
				'output_schema' => self::write_output_schema(),
				'keywords'      => array( 'menu', 'navigation', 'item', 'delete', 'remove' ),
				'destructive'   => true,
				'idempotent'    => false,
			),
			array(
				'name'          => 'menu-reorder',
				'label'         => 'Reorder Menu Items',
				'description'   => 'Replaces the complete item order and parent map for a classic menu. Include every current item exactly once.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'reorder' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'menu_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'items'   => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'id'        => array( 'type' => 'integer', 'minimum' => 1 ),
									'parent_id' => array( 'type' => 'integer', 'minimum' => 0 ),
									'position'  => array( 'type' => 'integer', 'minimum' => 1 ),
								),
								'required'             => array( 'id', 'parent_id', 'position' ),
								'additionalProperties' => false,
							),
						),
					),
					array( 'menu_id', 'items' )
				),
				'output_schema' => self::write_output_schema(),
				'keywords'      => array( 'menu', 'navigation', 'order', 'parent' ),
				'idempotent'    => false,
			),
			array(
				'name'          => 'menu-location-assign',
				'label'         => 'Assign Menu Location',
				'description'   => 'Assigns a classic menu to a registered theme location. Get the menu and its state_hash first.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'assign_location' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'menu_id'  => array( 'type' => 'integer', 'minimum' => 1 ),
						'location' => array( 'type' => 'string', 'minLength' => 1 ),
					),
					array( 'menu_id', 'location' )
				),
				'output_schema' => self::write_output_schema(),
				'keywords'      => array( 'menu', 'location', 'theme', 'header', 'footer' ),
				'idempotent'    => false,
			),
		);
	}

	public static function boot() {
		add_filter( 'wpcmcp_checkpoint_restorers', array( __CLASS__, 'register_restorer' ) );
	}

	public static function register_restorer( $restorers ) {
		$restorers = is_array( $restorers ) ? $restorers : array();
		$restorers['menu'] = array(
			'read'    => static function ( $id ) { return WPCMCP_Menus_Read::menu_state( (int) $id ); },
			'restore' => static function ( $id, $state ) { return self::restore_menu( (int) $id, $state ); },
			'same'    => static function ( $now, $state ) { return self::same_state( $now, $state, self::$last_restore_id_changes ); },
		);
		return $restorers;
	}

	public static function create_menu( $input ) {
		$name = trim( (string) $input['name'] );
		if ( '' === $name ) {
			return self::error( 'wpcmcp_menu_name_required', 'A menu name is required.', 400 );
		}
		$empty = array(
			'menu'  => array( 'id' => 0, 'name' => $name, 'slug' => '', 'locations' => array() ),
			'items' => array(),
		);
		$created_id = 0;
		$read = static function () use ( &$created_id, $empty ) {
			return $created_id ? WPCMCP_Menus_Read::menu_state( $created_id ) : $empty;
		};
		$result = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'menu-create',
				'operation'     => 'create',
				'resource_type' => 'menu',
				'resource_id'   => 'new-' . substr( hash( 'sha256', $name ), 0, 24 ),
				'input'         => $input,
				'read'          => $read,
				'apply'         => static function () use ( $name, &$created_id ) {
					$id = wp_create_nav_menu( wp_slash( $name ) );
					if ( is_wp_error( $id ) || ! is_numeric( $id ) || (int) $id < 1 ) {
						return is_wp_error( $id ) ? $id : new WP_Error( 'wpcmcp_menu_create_failed', 'The menu could not be created.' );
					}
					$created_id = (int) $id;
					return true;
				},
				'verify'        => static function ( $after ) use ( &$created_id, $name ) {
					return $created_id > 0 && isset( $after['menu']['id'], $after['menu']['name'] ) && $created_id === (int) $after['menu']['id'] && $name === $after['menu']['name'];
				},
				'restore'       => static function () use ( &$created_id ) {
					if ( $created_id > 0 && function_exists( 'wp_delete_nav_menu' ) ) {
						wp_delete_nav_menu( $created_id );
					}
					$created_id = 0;
					return true;
				},
				'same'          => static function ( $now, $before ) { return $now === $before; },
			)
		);
		return $result;
	}

	public static function save_item( $input ) {
		$menu_id = (int) $input['menu_id'];
		$item    = is_array( $input['item'] ) ? $input['item'] : array();
		$state   = WPCMCP_Menus_Read::menu_state( $menu_id );
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		$error = self::validate_item_input( $item, $state );
		if ( $error ) {
			return $error;
		}
		$item_id = isset( $item['id'] ) ? (int) $item['id'] : 0;
		$original = $item_id ? self::find_item( $state, $item_id ) : null;
		$values = $original ? array_merge( $original, $item ) : array_merge(
			array(
				'id' => 0, 'title' => '', 'url' => '', 'type' => 'custom', 'object' => 'custom', 'object_id' => 0,
				'parent_id' => 0, 'position' => count( $state['items'] ) + 1, 'target' => '', 'classes' => array(),
				'description' => '', 'attr_title' => '', 'xfn' => '', 'invalid' => false,
			),
			$item
		);
		if ( ! $original && ! isset( $item['position'] ) ) {
			$values['position'] = self::next_position( $state );
		}
		$stored_id = 0;
		return self::run_menu_write(
			'menu-item-save',
			$original ? 'update' : 'add',
			$menu_id,
			$input,
			static function ( $before, $statuses ) use ( $menu_id, $item_id, $values, &$stored_id ) {
				$status = $item_id ? self::status_for( $item_id, $statuses ) : 'publish';
				$id = self::save_item_state( $menu_id, $item_id, $values, $status );
				if ( is_wp_error( $id ) ) { return $id; }
				$stored_id = (int) $id;
				return true;
			},
			static function ( $after, $before ) use ( $values, $item_id, &$stored_id ) {
				$expected = $before;
				$id = $item_id ? $item_id : $stored_id;
				if ( ! $id ) { return false; }
				$expected_item = self::state_item_from_values( $id, $values );
				$replaced = false;
				foreach ( $expected['items'] as $i => $old ) {
					if ( (int) $old['id'] === $id ) { $expected['items'][ $i ] = $expected_item; $replaced = true; break; }
				}
				if ( ! $replaced ) { $expected['items'][] = $expected_item; }
				self::sort_items( $expected['items'] );
				return self::same_state( $after, $expected );
			}
		);
	}

	public static function delete_item( $input ) {
		$menu_id = (int) $input['menu_id'];
		$item_id = (int) $input['item_id'];
		$state   = WPCMCP_Menus_Read::menu_state( $menu_id );
		if ( is_wp_error( $state ) ) { return $state; }
		$deleted = self::find_item( $state, $item_id );
		if ( ! $deleted ) { return self::error( 'wpcmcp_menu_item_not_found', 'The menu item was not found.', 404 ); }
		$parent_id = (int) $deleted['parent_id'];
		return self::run_menu_write(
			'menu-item-delete',
			'delete',
			$menu_id,
			$input,
			static function ( $before, $statuses ) use ( $menu_id, $item_id, $parent_id ) {
				foreach ( $before['items'] as $child ) {
					if ( (int) $child['parent_id'] !== $item_id ) { continue; }
					$child['parent_id'] = $parent_id;
					$result = self::save_item_state( $menu_id, (int) $child['id'], $child, self::status_for( (int) $child['id'], $statuses ) );
					if ( is_wp_error( $result ) ) { return $result; }
				}
				$deleted_post = wp_delete_post( $item_id, true );
				return $deleted_post ? true : new WP_Error( 'wpcmcp_menu_item_delete_failed', 'The menu item could not be deleted.' );
			},
			static function ( $after, $before ) use ( $item_id, $parent_id ) {
				if ( self::find_item( $after, $item_id ) ) { return false; }
				foreach ( $before['items'] as $item ) {
					if ( (int) $item['parent_id'] === $item_id ) {
						$now = self::find_item( $after, (int) $item['id'] );
						if ( ! $now || (int) $now['parent_id'] !== $parent_id ) { return false; }
					}
				}
				return true;
			}
		);
	}

	public static function reorder( $input ) {
		$menu_id = (int) $input['menu_id'];
		$state   = WPCMCP_Menus_Read::menu_state( $menu_id );
		if ( is_wp_error( $state ) ) { return $state; }
		$error = self::validate_reorder( $input['items'], $state );
		if ( $error ) { return $error; }
		$ordered = $input['items'];
		usort( $ordered, static function ( $a, $b ) { return (int) $a['position'] <=> (int) $b['position']; } );
		return self::run_menu_write(
			'menu-reorder',
			'reorder',
			$menu_id,
			$input,
			static function ( $before, $statuses ) use ( $menu_id, $ordered ) {
				foreach ( $ordered as $row ) {
					$item = self::find_item( $before, (int) $row['id'] );
					$item['parent_id'] = (int) $row['parent_id'];
					$item['position'] = (int) $row['position'];
					$result = self::save_item_state( $menu_id, (int) $row['id'], $item, self::status_for( (int) $row['id'], $statuses ) );
					if ( is_wp_error( $result ) ) { return $result; }
				}
				return true;
			},
			static function ( $after, $before ) use ( $ordered ) {
				$expected = $before;
				$map = array(); foreach ( $ordered as $row ) { $map[ (int) $row['id'] ] = $row; }
				foreach ( $expected['items'] as &$item ) {
					$item['parent_id'] = (int) $map[ (int) $item['id'] ]['parent_id'];
					$item['position'] = (int) $map[ (int) $item['id'] ]['position'];
				}
				unset( $item );
				self::sort_items( $expected['items'] );
				return self::same_state( $after, $expected );
			}
		);
	}

	public static function assign_location( $input ) {
		$menu_id = (int) $input['menu_id'];
		$location = (string) $input['location'];
		$registered = (array) get_registered_nav_menus();
		if ( ! array_key_exists( $location, $registered ) ) {
			return self::error( 'wpcmcp_menu_location_unregistered', 'The requested theme menu location is not registered.', 400 );
		}
		return self::run_menu_write(
			'menu-location-assign',
			'assign_location',
			$menu_id,
			$input,
			static function () use ( $menu_id, $location ) {
				$locations = (array) get_nav_menu_locations();
				$locations[ $location ] = $menu_id;
				$result = set_theme_mod( 'nav_menu_locations', $locations );
				return ( false !== $result || (int) ( get_nav_menu_locations()[ $location ] ?? 0 ) === $menu_id ) ? true : new WP_Error( 'wpcmcp_menu_location_update_failed', 'The menu location could not be assigned.' );
			},
			static function ( $after ) use ( $menu_id, $location ) {
				return in_array( $location, $after['menu']['locations'], true ) && (int) ( get_nav_menu_locations()[ $location ] ?? 0 ) === $menu_id;
			}
		);
	}

	private static function run_menu_write( $ability, $operation, $menu_id, $input, $apply, $verify ) {
		$statuses = array();
		$locations_before = array();
		$captured = false;
		$id_changes = array();
		$read = static function () use ( $menu_id, &$statuses, &$locations_before, &$captured ) {
			$state = WPCMCP_Menus_Read::menu_state( $menu_id );
			if ( ! is_wp_error( $state ) && ! $captured ) {
				foreach ( $state['items'] as $item ) {
					$status = function_exists( 'get_post_status' ) ? get_post_status( (int) $item['id'] ) : false;
					$statuses[ (int) $item['id'] ] = is_string( $status ) && '' !== $status ? $status : 'publish';
				}
				$locations_before = (array) get_nav_menu_locations();
				$captured = true;
			}
			return $state;
		};
		$restore = static function ( $before ) use ( $menu_id, &$statuses, &$locations_before, &$id_changes ) {
			$result = self::restore_menu( $menu_id, $before, $statuses, $locations_before );
			if ( is_array( $result ) && isset( $result['id_changes'] ) && is_array( $result['id_changes'] ) ) {
				$id_changes = $result['id_changes'];
			}
			return $result;
		};
		$same = static function ( $now, $before ) use ( &$id_changes ) { return self::same_state( $now, $before, $id_changes ); };
		$result = WPCMCP_Guard::run_write(
			array(
				'ability'       => $ability,
				'operation'     => $operation,
				'resource_type' => 'menu',
				'resource_id'   => (string) $menu_id,
				'input'         => $input,
				'read'          => $read,
				'apply'         => static function ( $before ) use ( $apply, &$statuses ) { return call_user_func( $apply, $before, $statuses ); },
				'verify'        => $verify,
				'restore'       => $restore,
				'same'          => $same,
			)
		);
		if ( is_array( $result ) && ! empty( $result['applied'] ) && ! empty( $result['checkpoint_id'] ) ) {
			self::save_restore_context( $menu_id, $result['before'], $statuses, $locations_before );
		}
		return $result;
	}

	private static function restore_menu( $menu_id, $state, $statuses = array(), $locations_before = null ) {
		self::$last_restore_id_changes = array();
		if ( ! is_array( $state ) || ! isset( $state['menu']['id'], $state['items'] ) || (int) $state['menu']['id'] !== (int) $menu_id ) {
			return self::error( 'wpcmcp_menu_restore_state_invalid', 'The saved menu state is invalid.', 400 );
		}
		$current = WPCMCP_Menus_Read::menu_state( $menu_id );
		if ( is_wp_error( $current ) ) { return $current; }
		$statuses = is_array( $statuses ) ? $statuses : array();
		$stored_context = self::load_restore_context( $menu_id, $state );
		if ( empty( $statuses ) && isset( $stored_context['item_statuses'] ) && is_array( $stored_context['item_statuses'] ) ) {
			$statuses = $stored_context['item_statuses'];
		}
		if ( null === $locations_before && isset( $stored_context['locations_before'] ) && is_array( $stored_context['locations_before'] ) ) {
			$locations_before = $stored_context['locations_before'];
		}
		if ( isset( $state['_wpcmcp_item_statuses'] ) && is_array( $state['_wpcmcp_item_statuses'] ) ) {
			$statuses = $state['_wpcmcp_item_statuses'];
		}
		if ( null === $locations_before ) {
			$locations_before = isset( $state['_wpcmcp_locations_before'] ) && is_array( $state['_wpcmcp_locations_before'] ) ? $state['_wpcmcp_locations_before'] : null;
		}
		$id_changes = array();
		$wanted = array();
		foreach ( $state['items'] as $item ) { $wanted[ (int) $item['id'] ] = $item; }
		foreach ( $current['items'] as $item ) {
			if ( ! isset( $wanted[ (int) $item['id'] ] ) ) {
				$deleted = wp_delete_post( (int) $item['id'], true );
				if ( ! $deleted ) { return self::error( 'wpcmcp_menu_restore_failed', 'A new menu item could not be removed during restore.', 500 ); }
			}
		}
		$current_ids = array(); foreach ( $current['items'] as $item ) { $current_ids[ (int) $item['id'] ] = true; }
		foreach ( $state['items'] as $item ) {
			$old_id = (int) $item['id'];
			if ( isset( $current_ids[ $old_id ] ) ) { continue; }
			$placeholder = $item;
			$placeholder['parent_id'] = 0;
			$status = self::status_for( $old_id, $statuses, 'publish' );
			$new_id = self::save_item_state( $menu_id, 0, $placeholder, $status );
			if ( is_wp_error( $new_id ) ) { return $new_id; }
			$id_changes[ $old_id ] = (int) $new_id;
		}
		foreach ( $state['items'] as $item ) {
			$old_id = (int) $item['id'];
			$new_id = isset( $id_changes[ $old_id ] ) ? (int) $id_changes[ $old_id ] : $old_id;
			$restored = $item;
			$restored['id'] = $new_id;
			$restored['parent_id'] = isset( $id_changes[ (int) $item['parent_id'] ] ) ? (int) $id_changes[ (int) $item['parent_id'] ] : (int) $item['parent_id'];
			if ( 'custom' === $restored['type'] ) { $restored['object_id'] = $new_id; }
			$status = self::status_for( $old_id, $statuses, 'publish' );
			$saved = self::save_item_state( $menu_id, $new_id, $restored, $status );
			if ( is_wp_error( $saved ) ) { return $saved; }
			if ( function_exists( 'get_post_status' ) && get_post_status( $new_id ) !== $status && function_exists( 'wp_update_post' ) ) {
				$changed = wp_update_post( array( 'ID' => $new_id, 'post_status' => $status ), true );
				if ( is_wp_error( $changed ) || ! $changed ) { return self::error( 'wpcmcp_menu_restore_failed', 'A menu item status could not be restored.', 500 ); }
			}
		}
		if ( is_array( $locations_before ) ) {
			set_theme_mod( 'nav_menu_locations', $locations_before );
		} else {
			$locations = (array) get_nav_menu_locations();
			foreach ( $locations as $location => $assigned ) {
				if ( (int) $assigned === (int) $menu_id ) { $locations[ $location ] = 0; }
			}
			foreach ( (array) $state['menu']['locations'] as $location ) { $locations[ $location ] = (int) $menu_id; }
			set_theme_mod( 'nav_menu_locations', $locations );
		}
		self::$last_restore_id_changes = $id_changes;
		return array( 'id_changes' => $id_changes );
	}

	private static function save_restore_context( $menu_id, $state, $statuses, $locations ) {
		if ( ! is_array( $state ) || ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) { return; }
		$all = get_option( self::RESTORE_CONTEXT_OPTION, array() );
		$all = is_array( $all ) ? $all : array();
		$menu_context = isset( $all[ (int) $menu_id ] ) && is_array( $all[ (int) $menu_id ] ) ? $all[ (int) $menu_id ] : array();
		$menu_context[ WPCMCP_Guard::state_hash( $state ) ] = array(
			'item_statuses'   => is_array( $statuses ) ? $statuses : array(),
			'locations_before' => is_array( $locations ) ? $locations : array(),
		);
		while ( count( $menu_context ) > 10 ) {
			reset( $menu_context );
			$old_hash = key( $menu_context );
			if ( null === $old_hash ) { break; }
			unset( $menu_context[ $old_hash ] );
		}
		$all[ (int) $menu_id ] = $menu_context;
		update_option( self::RESTORE_CONTEXT_OPTION, $all );
	}

	private static function load_restore_context( $menu_id, $state ) {
		if ( ! is_array( $state ) || ! function_exists( 'get_option' ) ) { return array(); }
		$all = get_option( self::RESTORE_CONTEXT_OPTION, array() );
		if ( ! is_array( $all ) || empty( $all[ (int) $menu_id ] ) || ! is_array( $all[ (int) $menu_id ] ) ) { return array(); }
		$hash = WPCMCP_Guard::state_hash( $state );
		return isset( $all[ (int) $menu_id ][ $hash ] ) && is_array( $all[ (int) $menu_id ][ $hash ] ) ? $all[ (int) $menu_id ][ $hash ] : array();
	}

	private static function validate_item_input( $item, $state ) {
		if ( ! $item ) { return self::error( 'wpcmcp_menu_item_required', 'Provide at least one menu item field.', 400 ); }
		if ( isset( $item['url'] ) && preg_match( '/^\s*(?:javascript|data)\s*:/i', (string) $item['url'] ) ) {
			return self::error( 'wpcmcp_menu_item_url_unsafe', 'Menu item URLs cannot use javascript or data schemes.', 400 );
		}
		$id = isset( $item['id'] ) ? (int) $item['id'] : 0;
		$current = $id ? self::find_item( $state, $id ) : null;
		if ( $id && ! $current ) { return self::error( 'wpcmcp_menu_item_not_found', 'The menu item was not found in this menu.', 404 ); }
		$values = $current ? array_merge( $current, $item ) : array_merge( array( 'type' => 'custom', 'object' => 'custom', 'object_id' => 0, 'parent_id' => 0, 'title' => '', 'url' => '' ), $item );
		$type = isset( $values['type'] ) ? $values['type'] : 'custom';
		if ( 'custom' === $type && isset( $values['url'] ) && preg_match( '/^\s*(?:javascript|data)\s*:/i', (string) $values['url'] ) ) {
			return self::error( 'wpcmcp_menu_item_url_unsafe', 'Menu item URLs cannot use javascript or data schemes.', 400 );
		}
		if ( 'custom' === $type && ! isset( $values['url'] ) ) { return self::error( 'wpcmcp_menu_item_url_required', 'A custom menu item needs a URL.', 400 ); }
		if ( in_array( $type, array( 'post_type', 'taxonomy' ), true ) && ( empty( $values['object'] ) || empty( $values['object_id'] ) ) ) {
			return self::error( 'wpcmcp_menu_item_object_required', 'A post or taxonomy menu item needs an object and object ID.', 400 );
		}
		if ( 'post_type_archive' === $type && empty( $values['object'] ) ) { return self::error( 'wpcmcp_menu_item_object_required', 'A post type archive menu item needs an object.', 400 ); }
		$parent_id = isset( $values['parent_id'] ) ? (int) $values['parent_id'] : 0;
		if ( $parent_id && ! self::find_item( $state, $parent_id ) ) { return self::error( 'wpcmcp_menu_parent_not_found', 'The parent item must be in this menu.', 400 ); }
		if ( $id && self::would_cycle( $state['items'], $id, $parent_id ) ) { return self::error( 'wpcmcp_menu_item_cycle', 'The parent would create a menu item cycle.', 400 ); }
		return null;
	}

	private static function validate_reorder( $rows, $state ) {
		if ( ! is_array( $rows ) || count( $rows ) !== count( $state['items'] ) ) {
			return self::error( 'wpcmcp_menu_reorder_items_mismatch', 'Reorder must include every menu item exactly once.', 400 );
		}
		$existing = array(); foreach ( $state['items'] as $item ) { $existing[ (int) $item['id'] ] = true; }
		$parents = array(); $positions = array();
		foreach ( $rows as $row ) {
			$id = isset( $row['id'] ) ? (int) $row['id'] : 0;
			$parent = isset( $row['parent_id'] ) ? (int) $row['parent_id'] : -1;
			$position = isset( $row['position'] ) ? (int) $row['position'] : 0;
			if ( ! $id || ! isset( $existing[ $id ] ) || isset( $parents[ $id ] ) || $parent < 0 || ( $parent && ! isset( $existing[ $parent ] ) ) || $id === $parent || $position < 1 || isset( $positions[ $position ] ) ) {
				return self::error( 'wpcmcp_menu_reorder_items_invalid', 'Reorder includes an invalid, repeated, or foreign item.', 400 );
			}
			$parents[ $id ] = $parent;
			$positions[ $position ] = true;
		}
		if ( count( $parents ) !== count( $existing ) ) { return self::error( 'wpcmcp_menu_reorder_items_mismatch', 'Reorder must include every menu item exactly once.', 400 ); }
		for ( $position = 1; $position <= count( $rows ); $position++ ) {
			if ( ! isset( $positions[ $position ] ) ) { return self::error( 'wpcmcp_menu_reorder_positions_invalid', 'Positions must be unique and start at one.', 400 ); }
		}
		foreach ( $parents as $id => $parent ) {
			$seen = array(); $cursor = $parent;
			while ( $cursor ) {
				if ( $cursor === (int) $id || isset( $seen[ $cursor ] ) ) { return self::error( 'wpcmcp_menu_reorder_cycle', 'Reorder cannot contain parent cycles.', 400 ); }
				$seen[ $cursor ] = true;
				$cursor = isset( $parents[ $cursor ] ) ? (int) $parents[ $cursor ] : 0;
			}
		}
		return null;
	}

	private static function save_item_state( $menu_id, $item_id, $item, $status ) {
		$data = array(
			'menu-item-db-id'         => (int) $item_id,
			'menu-item-object-id'     => isset( $item['object_id'] ) ? (int) $item['object_id'] : 0,
			'menu-item-object'        => isset( $item['object'] ) ? (string) $item['object'] : 'custom',
			'menu-item-parent-id'     => isset( $item['parent_id'] ) ? (int) $item['parent_id'] : 0,
			'menu-item-position'      => isset( $item['position'] ) ? (int) $item['position'] : 1,
			'menu-item-type'          => isset( $item['type'] ) ? (string) $item['type'] : 'custom',
			'menu-item-title'         => wp_slash( isset( $item['title'] ) ? (string) $item['title'] : '' ),
			'menu-item-url'           => wp_slash( isset( $item['url'] ) ? (string) $item['url'] : '' ),
			'menu-item-description'   => wp_slash( isset( $item['description'] ) ? (string) $item['description'] : '' ),
			'menu-item-attr-title'    => wp_slash( isset( $item['attr_title'] ) ? (string) $item['attr_title'] : '' ),
			'menu-item-target'        => isset( $item['target'] ) ? (string) $item['target'] : '',
			'menu-item-classes'       => wp_slash( implode( ' ', isset( $item['classes'] ) ? (array) $item['classes'] : array() ) ),
			'menu-item-xfn'           => wp_slash( isset( $item['xfn'] ) ? (string) $item['xfn'] : '' ),
			'menu-item-status'        => is_string( $status ) && '' !== $status ? $status : 'publish',
		);
		$id = wp_update_nav_menu_item( (int) $menu_id, (int) $item_id, $data );
		if ( is_wp_error( $id ) ) { return $id; }
		if ( ! is_numeric( $id ) || (int) $id < 1 ) { return self::error( 'wpcmcp_menu_item_save_failed', 'The menu item could not be saved.', 500 ); }
		return (int) $id;
	}

	private static function state_item_from_values( $id, $values ) {
		$type = isset( $values['type'] ) ? (string) $values['type'] : 'custom';
		$url = isset( $values['url'] ) ? (string) $values['url'] : '';
		if ( 'post_type' === $type && ! empty( $values['object_id'] ) && function_exists( 'get_permalink' ) ) {
			$url = (string) get_permalink( (int) $values['object_id'] );
		}
		if ( 'taxonomy' === $type && ! empty( $values['object_id'] ) && ! empty( $values['object'] ) && function_exists( 'get_term_link' ) ) {
			$link = get_term_link( (int) $values['object_id'], (string) $values['object'] );
			if ( ! is_wp_error( $link ) ) { $url = (string) $link; }
		}
		if ( 'post_type_archive' === $type && ! empty( $values['object'] ) && function_exists( 'get_post_type_archive_link' ) ) {
			$link = get_post_type_archive_link( (string) $values['object'] );
			if ( is_string( $link ) ) { $url = $link; }
		}
		return array(
			'id'          => (int) $id,
			'title'       => isset( $values['title'] ) ? (string) $values['title'] : '',
			'url'         => 'custom' === $type ? trim( $url ) : $url,
			'type'        => $type,
			'object'      => 'custom' === $type ? 'custom' : ( isset( $values['object'] ) ? (string) $values['object'] : '' ),
			'object_id'   => 'custom' === $type ? (int) $id : ( isset( $values['object_id'] ) ? (int) $values['object_id'] : 0 ),
			'parent_id'   => isset( $values['parent_id'] ) ? (int) $values['parent_id'] : 0,
			'position'    => isset( $values['position'] ) ? (int) $values['position'] : 1,
			'target'      => isset( $values['target'] ) ? (string) $values['target'] : '',
			'classes'     => self::normalize_classes( isset( $values['classes'] ) ? (array) $values['classes'] : array() ),
			'description' => isset( $values['description'] ) ? (string) $values['description'] : '',
			'attr_title'  => isset( $values['attr_title'] ) ? (string) $values['attr_title'] : '',
			'xfn'         => isset( $values['xfn'] ) ? (string) $values['xfn'] : '',
			'invalid'     => false,
		);
	}

	private static function same_state( $now, $before, $id_changes = array() ) {
		if ( ! is_array( $now ) || ! is_array( $before ) || ! isset( $now['menu'], $before['menu'], $now['items'], $before['items'] ) ) { return false; }
		$expected = array( 'menu' => $before['menu'], 'items' => $before['items'] );
		$id_changes = is_array( $id_changes ) ? $id_changes : array();
		foreach ( $expected['items'] as &$item ) {
			$old_id = (int) $item['id'];
			if ( isset( $id_changes[ $old_id ] ) ) { $item['id'] = (int) $id_changes[ $old_id ]; }
			$parent_id = (int) $item['parent_id'];
			if ( isset( $id_changes[ $parent_id ] ) ) { $item['parent_id'] = (int) $id_changes[ $parent_id ]; }
			if ( 'custom' === $item['type'] && isset( $id_changes[ $old_id ] ) ) { $item['object_id'] = (int) $id_changes[ $old_id ]; }
		}
		unset( $item );
		self::sort_items( $expected['items'] );
		$actual = array( 'menu' => $now['menu'], 'items' => $now['items'] );
		self::sort_items( $actual['items'] );
		return $actual === $expected;
	}

	private static function sort_items( &$items ) {
		usort( $items, static function ( $a, $b ) { return array( (int) $a['position'], (int) $a['id'] ) <=> array( (int) $b['position'], (int) $b['id'] ); } );
	}

	private static function normalize_classes( $classes ) {
		$out = array();
		foreach ( (array) $classes as $class ) {
			$class = trim( (string) $class );
			if ( '' !== $class ) { $out[] = $class; }
		}
		return $out;
	}

	private static function find_item( $state, $id ) {
		foreach ( isset( $state['items'] ) ? $state['items'] : array() as $item ) { if ( (int) $item['id'] === (int) $id ) { return $item; } }
		return null;
	}

	private static function next_position( $state ) {
		$position = 0;
		foreach ( isset( $state['items'] ) ? $state['items'] : array() as $item ) { $position = max( $position, (int) $item['position'] ); }
		return $position + 1;
	}

	private static function would_cycle( $items, $id, $parent_id ) {
		$parents = array(); foreach ( $items as $item ) { $parents[ (int) $item['id'] ] = (int) $item['parent_id']; }
		$seen = array(); $cursor = (int) $parent_id;
		while ( $cursor ) {
			if ( $cursor === (int) $id || isset( $seen[ $cursor ] ) ) { return true; }
			$seen[ $cursor ] = true;
			$cursor = isset( $parents[ $cursor ] ) ? $parents[ $cursor ] : 0;
		}
		return false;
	}

	private static function status_for( $id, $statuses, $fallback = 'publish' ) {
		if ( isset( $statuses[ (int) $id ] ) && is_string( $statuses[ (int) $id ] ) && '' !== $statuses[ (int) $id ] ) { return $statuses[ (int) $id ]; }
		return $fallback;
	}

	private static function item_input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'          => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Omit to add an item; use a current item ID to update it.' ),
				'title'       => array( 'type' => 'string' ),
				'url'         => array( 'type' => 'string' ),
				'type'        => array( 'type' => 'string', 'enum' => array( 'custom', 'post_type', 'taxonomy', 'post_type_archive' ) ),
				'object'      => array( 'type' => 'string' ),
				'object_id'   => array( 'type' => 'integer', 'minimum' => 0 ),
				'parent_id'   => array( 'type' => 'integer', 'minimum' => 0 ),
				'position'    => array( 'type' => 'integer', 'minimum' => 1 ),
				'target'      => array( 'type' => 'string', 'enum' => array( '', '_blank' ) ),
				'classes'     => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'description' => array( 'type' => 'string' ),
				'attr_title'  => array( 'type' => 'string' ),
				'xfn'         => array( 'type' => 'string' ),
			),
			'additionalProperties' => false,
		);
	}

	private static function write_output_schema() {
		$state = array( 'type' => 'object', 'additionalProperties' => true );
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'applied'          => array( 'type' => 'boolean' ),
				'dry_run'          => array( 'type' => 'boolean' ),
				'state_hash'       => array( 'type' => 'string' ),
				'checkpoint_id'    => array( 'type' => 'integer' ),
				'audit_request_id' => array( 'type' => 'string' ),
				'before'           => $state,
				'after'            => $state,
				'restore_info'     => $state,
			),
			'required'             => array( 'applied', 'dry_run', 'state_hash', 'checkpoint_id', 'audit_request_id', 'before', 'after' ),
			'additionalProperties' => false,
		);
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, __( $message, 'wp-control-mcp' ), array( 'status' => (int) $status ) );
	}
}
