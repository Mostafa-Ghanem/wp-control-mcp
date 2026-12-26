<?php
/** Classic menu writes. N02 owns this module; block navigation is handled elsewhere. */
defined( 'ABSPATH' ) || exit;

final class WPCMCP_Menus_Write {
	const CAPABILITY = 'wpcmcp_manage_menus';
	/* What menu_state() does not show: the stored item fields with their status, and all locations. Kept on the checkpoint, so it goes with it. */
	const CONTEXT_META = '_wpcmcp_menu_context';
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
					array( 'name' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'description' => 'Name for the new classic menu. It must not exist yet.' ) ),
					array( 'name' )
				),
				'output_schema' => self::write_output_schema(),
				'keywords'      => array( 'menu', 'navigation', 'create' ),
				'idempotent'    => false,
			),
			array(
				'name'          => 'menu-item-save',
				'label'         => 'Add or Update Menu Item',
				'description'   => 'Adds a classic menu item or updates the supplied fields of an existing item. A new custom link needs title and url; a page or term link needs type, object and object_id. Get the menu and its state_hash first.',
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
			'restore' => static function ( $id, $state ) { return self::restore_from_checkpoint( (int) $id, $state ); },
			'same'    => static function ( $now, $state ) { return self::same_state( $now, $state, self::$last_restore_id_changes ); },
		);
		return $restorers;
	}

	public static function create_menu( $input ) {
		$name = trim( sanitize_text_field( (string) $input['name'] ) );
		if ( '' === $name ) {
			return self::error( 'wpcmcp_menu_name_required', 'A menu name is required.', 400 );
		}
		foreach ( (array) wp_get_nav_menus() as $menu ) {
			if ( self::same_name( $menu->name, $name ) ) {
				return self::error( 'wpcmcp_menu_exists', 'A menu with this name exists already.', 409 );
			}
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
					return $created_id > 0 && isset( $after['menu']['id'], $after['menu']['name'] ) && $created_id === (int) $after['menu']['id'] && self::same_name( $after['menu']['name'], $name );
				},
				'restore'       => static function () use ( &$created_id ) {
					if ( $created_id > 0 && true !== wp_delete_nav_menu( $created_id ) ) {
						return self::error( 'wpcmcp_menu_restore_failed', 'The new menu could not be removed.', 500 ); // read() keeps showing it.
					}
					$created_id = 0;
					return true;
				},
				'same'          => static function ( $now, $before ) { return $now === $before; },
			)
		);
		return $result;
	}

	/* WordPress stores term names with escaped entities and compares them without case. */
	private static function same_name( $a, $b ) {
		$fold = static function ( $name ) {
			$name = html_entity_decode( (string) $name, ENT_QUOTES, 'UTF-8' );
			return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
		};
		return $fold( $a ) === $fold( $b );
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
		return self::run_menu_write(
			'menu-item-save',
			$item_id ? 'update' : 'add',
			$menu_id,
			$input,
			static function ( $before, $raws ) use ( $menu_id, $item_id, $item ) {
				if ( $item_id ) {
					$raw = self::apply_input( $raws[ $item_id ], $item, self::find_item( $before, $item_id ) );
				} else {
					$raw = self::apply_input( self::new_raw( self::next_position( $before ) ), $item, array() );
				}
				$id = self::write_item( $menu_id, $item_id, $raw );
				if ( is_wp_error( $id ) ) { return $id; }
				$raws[ $id ] = self::own_object( $raw, $id );
				return $raws;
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
			static function ( $before, $raws ) use ( $menu_id, $item_id, $parent_id ) {
				foreach ( $raws as $id => $raw ) {
					if ( $raw['parent_id'] !== $item_id ) { continue; }
					$raw['parent_id'] = $parent_id;
					$result = self::write_item( $menu_id, $id, $raw );
					if ( is_wp_error( $result ) ) { return $result; }
					$raws[ $id ] = $raw;
				}
				unset( $raws[ $item_id ] );
				return wp_delete_post( $item_id, true ) ? $raws : new WP_Error( 'wpcmcp_menu_item_delete_failed', 'The menu item could not be deleted.' );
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
			static function ( $before, $raws ) use ( $menu_id, $ordered ) {
				foreach ( $ordered as $row ) {
					$id = (int) $row['id'];
					$raws[ $id ]['parent_id'] = (int) $row['parent_id'];
					$raws[ $id ]['position']  = (int) $row['position'];
					$result = self::write_item( $menu_id, $id, $raws[ $id ] );
					if ( is_wp_error( $result ) ) { return $result; }
				}
				return $raws;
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
			static function ( $before, $raws ) use ( $menu_id, $location ) {
				$locations = (array) get_nav_menu_locations();
				$locations[ $location ] = $menu_id;
				set_theme_mod( 'nav_menu_locations', $locations ); // False can also mean "no change", so read it back.
				$now = (array) get_nav_menu_locations();
				return isset( $now[ $location ] ) && (int) $now[ $location ] === $menu_id ? $raws : new WP_Error( 'wpcmcp_menu_location_update_failed', 'The menu location could not be assigned.' );
			}
		);
	}

	/**
	 * $apply( $before, $raws ) writes and returns the stored items that must exist afterwards (ID => raw item), or a WP_Error.
	 * The guard's state is menu_state(). It holds display values, so writes, checks and rollback use the stored values.
	 */
	private static function run_menu_write( $ability, $operation, $menu_id, $input, $apply ) {
		$context    = null;
		$expected   = array();
		$id_changes = array();
		$result     = WPCMCP_Guard::run_write(
			array(
				'ability'       => $ability,
				'operation'     => $operation,
				'resource_type' => 'menu',
				'resource_id'   => (string) $menu_id,
				'input'         => $input,
				'read'          => static function () use ( $menu_id, &$context ) {
					$state = WPCMCP_Menus_Read::menu_state( $menu_id );
					if ( null === $context && ! is_wp_error( $state ) ) { $context = self::context_of( $state ); }
					return $state;
				},
				'apply'         => static function ( $before ) use ( $apply, &$context, &$expected ) {
					if ( count( $context['items'] ) !== count( $before['items'] ) ) {
						return new WP_Error( 'wpcmcp_menu_item_unreadable', 'A menu item is not stored as a menu item.' );
					}
					$result = call_user_func( $apply, $before, $context['items'] );
					if ( is_wp_error( $result ) ) { return $result; }
					$expected = $result;
					return true;
				},
				'verify'        => static function ( $after ) use ( &$expected ) {
					return self::same_items( self::context_of( $after )['items'], $expected );
				},
				'restore'       => static function ( $before ) use ( $menu_id, &$context, &$id_changes ) {
					$result = self::restore_menu( $menu_id, $before, $context );
					if ( is_array( $result ) ) { $id_changes = $result['id_changes']; }
					return $result;
				},
				'same'          => static function ( $now, $before ) use ( &$context, &$id_changes ) {
					return self::same_state( $now, $before, $id_changes ) && self::same_items( self::context_of( $now )['items'], self::map_items( $context['items'], $id_changes ) );
				},
			)
		);
		if ( is_array( $result ) && ! empty( $result['applied'] ) ) {
			self::save_context( $result['checkpoint_id'], $context );
		}
		return $result;
	}

	/* For V02. Its guarded write made a checkpoint of the present menu; give that one its context too, so the restore can be undone. */
	private static function restore_from_checkpoint( $menu_id, $state ) {
		$current = WPCMCP_Menus_Read::menu_state( $menu_id );
		if ( is_wp_error( $current ) ) { return $current; }
		$context = self::load_context( $menu_id, $state );
		$ids     = self::checkpoint_ids( $menu_id );
		if ( $ids && '' === get_post_meta( $ids[0], self::CONTEXT_META, true ) && WPCMCP_State_Checkpoint::load( $ids[0], 'menu', (string) $menu_id ) === $current ) {
			self::save_context( $ids[0], self::context_of( $current ) );
		}
		return self::restore_menu( $menu_id, $state, $context );
	}

	/**
	 * Puts back items, order, parents and the locations of this menu. Items that are gone are created again with a new ID.
	 * Without a context the display values are used, and a recreated item stays a draft because its status is not known.
	 */
	private static function restore_menu( $menu_id, $state, $context ) {
		self::$last_restore_id_changes = array();
		if ( ! is_array( $state ) || ! isset( $state['menu']['id'], $state['menu']['locations'], $state['items'] ) || ! is_array( $state['items'] ) || (int) $state['menu']['id'] !== (int) $menu_id ) {
			return self::error( 'wpcmcp_menu_restore_state_invalid', 'The saved menu state is invalid.', 400 );
		}
		$current = WPCMCP_Menus_Read::menu_state( $menu_id );
		if ( is_wp_error( $current ) ) { return $current; }
		$now = self::context_of( $current )['items'];

		$wanted  = array();
		$unknown = array();
		foreach ( $state['items'] as $item ) {
			$id = (int) $item['id'];
			if ( isset( $context['items'][ $id ] ) ) {
				$wanted[ $id ] = $context['items'][ $id ];
			} elseif ( isset( $now[ $id ] ) ) {
				$wanted[ $id ] = self::apply_input( $now[ $id ], $item, self::find_item( $current, $id ) );
			} else {
				$wanted[ $id ] = array( 'status' => 'draft' ) + self::apply_input( self::new_raw( 1 ), $item, array() );
				$unknown[]     = $id;
			}
		}

		foreach ( array_diff_key( $now, $wanted ) as $id => $extra ) {
			if ( ! wp_delete_post( $id, true ) ) { return self::error( 'wpcmcp_menu_restore_failed', 'A new menu item could not be removed during restore.', 500 ); }
		}
		$id_changes = array();
		foreach ( array_diff_key( $wanted, $now ) as $id => $raw ) {
			$raw['parent_id'] = 0; // Its parent may not exist yet.
			$new_id = self::write_item( $menu_id, 0, $raw );
			if ( is_wp_error( $new_id ) ) { return $new_id; }
			$id_changes[ $id ] = $new_id;
		}
		self::$last_restore_id_changes = $id_changes;
		foreach ( self::map_items( $wanted, $id_changes ) as $id => $raw ) {
			$stored = self::raw_item( $id );
			if ( $stored && self::same_raw( $stored, $raw ) ) { continue; }
			$saved = self::write_item( $menu_id, $id, $raw );
			if ( is_wp_error( $saved ) ) { return $saved; }
		}
		self::restore_locations( $menu_id, $state['menu']['locations'], isset( $context['locations'] ) ? $context['locations'] : array() );

		$info = array( 'id_changes' => $id_changes );
		if ( $unknown ) { $info['status_unknown'] = $unknown; }
		return $info;
	}

	/* Only the locations that this menu has now or had then. The others may have changed since. */
	private static function restore_locations( $menu_id, $wanted, $before ) {
		$locations = (array) get_nav_menu_locations();
		$changed   = $locations;
		foreach ( $locations as $location => $assigned ) {
			if ( (int) $assigned !== (int) $menu_id || in_array( (string) $location, $wanted, true ) ) { continue; }
			if ( ! array_key_exists( $location, $before ) ) {
				unset( $changed[ $location ] );
				continue;
			}
			$former = (int) $before[ $location ];
			$changed[ $location ] = $former !== (int) $menu_id && wp_get_nav_menu_object( $former ) ? $former : 0;
		}
		foreach ( $wanted as $location ) { $changed[ $location ] = (int) $menu_id; }
		if ( $changed !== $locations ) { set_theme_mod( 'nav_menu_locations', $changed ); }
	}

	private static function context_of( $state ) {
		$items = array();
		foreach ( $state['items'] as $item ) {
			$raw = self::raw_item( $item['id'] );
			if ( $raw ) { $items[ (int) $item['id'] ] = $raw; }
		}
		return array( 'items' => $items, 'locations' => (array) get_nav_menu_locations() );
	}

	private static function save_context( $checkpoint_id, $context ) {
		$json = wp_json_encode( $context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( is_string( $json ) ) { update_post_meta( (int) $checkpoint_id, self::CONTEXT_META, wp_slash( $json ) ); }
	}

	/* The context of the newest checkpoint that holds exactly this state, or null. The restorer gets the state only, not the checkpoint ID. */
	private static function load_context( $menu_id, $state ) {
		foreach ( self::checkpoint_ids( $menu_id ) as $id ) {
			$raw = get_post_meta( $id, self::CONTEXT_META, true );
			if ( ! is_string( $raw ) || '' === $raw || WPCMCP_State_Checkpoint::load( $id, 'menu', (string) $menu_id ) !== $state ) { continue; }
			$context = json_decode( $raw, true );
			if ( is_array( $context ) && isset( $context['items'], $context['locations'] ) && is_array( $context['items'] ) && is_array( $context['locations'] ) ) { return $context; }
		}
		return null;
	}

	/* Newest first. */
	private static function checkpoint_ids( $menu_id ) {
		return get_posts(
			array(
				'post_type'      => WPCMCP_State_Checkpoint::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => WPCMCP_State_Checkpoint::KEEP + 1,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'fields'         => 'ids',
				'meta_key'       => WPCMCP_State_Checkpoint::INDEX_KEY,
				'meta_value'     => md5( 'menu:' . (int) $menu_id ),
			)
		);
	}

	private static function validate_item_input( $item, $state ) {
		if ( ! array_diff_key( $item, array( 'id' => 0 ) ) ) { return self::error( 'wpcmcp_menu_item_required', 'Provide at least one menu item field.', 400 ); }
		$id      = isset( $item['id'] ) ? (int) $item['id'] : 0;
		$current = $id ? self::find_item( $state, $id ) : null;
		if ( $id && ! $current ) { return self::error( 'wpcmcp_menu_item_not_found', 'The menu item was not found in this menu.', 404 ); }
		$type     = isset( $item['type'] ) ? $item['type'] : ( $current ? $current['type'] : 'custom' );
		$new_type = ! $current || $type !== $current['type'];

		if ( isset( $item['url'] ) ) {
			// Browsers ignore control characters in a scheme. sanitize_url() returns nothing for a scheme that WordPress does not allow.
			$plain = preg_replace( '/[\x00-\x20]+/', '', html_entity_decode( (string) $item['url'], ENT_QUOTES, 'UTF-8' ) );
			if ( preg_match( '/^(?:javascript|data|vbscript):/i', $plain ) || ( '' !== trim( $item['url'] ) && '' === sanitize_url( trim( $item['url'] ) ) ) ) {
				return self::error( 'wpcmcp_menu_item_url_unsafe', 'The URL scheme is not allowed in a menu item.', 400 );
			}
		}
		if ( 'custom' === $type ) {
			if ( isset( $item['url'] ) ? '' === trim( $item['url'] ) : $new_type ) { return self::error( 'wpcmcp_menu_item_url_required', 'A custom menu item needs a URL.', 400 ); }
			if ( isset( $item['title'] ) ? '' === trim( $item['title'] ) : ! $current ) { return self::error( 'wpcmcp_menu_item_title_required', 'A custom menu item needs a title.', 400 ); }
		} elseif ( $new_type || isset( $item['object'] ) || isset( $item['object_id'] ) ) {
			$object    = isset( $item['object'] ) ? $item['object'] : ( $new_type ? '' : $current['object'] );
			$object_id = isset( $item['object_id'] ) ? (int) $item['object_id'] : ( $new_type ? 0 : $current['object_id'] );
			if ( '' === $object || ( 'post_type_archive' !== $type && ! $object_id ) ) { return self::error( 'wpcmcp_menu_item_object_required', 'This menu item type needs an object, and a page or term also needs an object ID.', 400 ); }
			if ( ! self::object_exists( $type, $object, $object_id ) ) { return self::error( 'wpcmcp_menu_item_object_not_found', 'The linked object was not found, or menus do not offer its type.', 400 ); }
		}

		$parent_id = isset( $item['parent_id'] ) ? (int) $item['parent_id'] : 0;
		if ( $parent_id && ! self::find_item( $state, $parent_id ) ) { return self::error( 'wpcmcp_menu_parent_not_found', 'The parent item must be in this menu.', 400 ); }
		if ( $id && self::would_cycle( $state['items'], $id, $parent_id ) ) { return self::error( 'wpcmcp_menu_item_cycle', 'The parent would create a menu item cycle.', 400 ); }
		return null;
	}

	private static function object_exists( $type, $object, $object_id ) {
		if ( 'taxonomy' === $type ) {
			$taxonomy = get_taxonomy( $object );
			return $taxonomy && ! empty( $taxonomy->show_in_nav_menus ) && get_term( $object_id, $object ) instanceof WP_Term;
		}
		$post_type = get_post_type_object( $object );
		if ( ! $post_type || empty( $post_type->show_in_nav_menus ) ) { return false; }
		if ( 'post_type_archive' === $type ) { return ! empty( $post_type->has_archive ); }
		$post = get_post( $object_id );
		return $post && $object === $post->post_type && 'trash' !== $post->post_status;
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

	/* A menu item as WordPress stores it, or null. menu_state() shows filtered, shortened and inherited text, which must not be written back. */
	private static function raw_item( $id ) {
		$post = get_post( (int) $id );
		if ( ! $post || 'nav_menu_item' !== $post->post_type ) { return null; }
		$meta = static function ( $key ) use ( $post ) { return get_post_meta( $post->ID, '_menu_item_' . $key, true ); };
		return array(
			'title'       => (string) $post->post_title,
			'description' => (string) $post->post_content,
			'attr_title'  => (string) $post->post_excerpt,
			'status'      => (string) $post->post_status,
			'position'    => (int) $post->menu_order,
			'type'        => (string) $meta( 'type' ),
			'object'      => (string) $meta( 'object' ),
			'object_id'   => (int) $meta( 'object_id' ),
			'parent_id'   => (int) $meta( 'menu_item_parent' ),
			'url'         => (string) $meta( 'url' ),
			'target'      => (string) $meta( 'target' ),
			'classes'     => self::normalize_classes( $meta( 'classes' ) ),
			'xfn'         => (string) $meta( 'xfn' ),
		);
	}

	/* Core makes a new item a draft unless the status is publish. */
	private static function new_raw( $position ) {
		return array( 'title' => '', 'description' => '', 'attr_title' => '', 'status' => 'publish', 'position' => (int) $position, 'type' => 'custom', 'object' => 'custom', 'object_id' => 0, 'parent_id' => 0, 'url' => '', 'target' => '', 'classes' => array(), 'xfn' => '' );
	}

	/* The stored item with the given fields changed, cleaned as WordPress cleans them for this user. $shown is the item in menu_state(). */
	private static function apply_input( $raw, $item, $shown ) {
		// A client may send back what it read. That is not a change, and an inherited title must stay inherited.
		foreach ( (array) $shown as $key => $value ) { if ( isset( $item[ $key ] ) && $item[ $key ] === $value ) { unset( $item[ $key ] ); } }
		foreach ( array( 'position', 'parent_id', 'object_id' ) as $key ) { if ( isset( $item[ $key ] ) ) { $raw[ $key ] = (int) $item[ $key ]; } }
		foreach ( array( 'type', 'object', 'target' ) as $key ) { if ( isset( $item[ $key ] ) ) { $raw[ $key ] = sanitize_key( $item[ $key ] ); } }
		foreach ( array( 'title' => 'post_title', 'description' => 'post_content', 'attr_title' => 'post_excerpt' ) as $key => $field ) {
			if ( ! isset( $item[ $key ] ) ) { continue; }
			$raw[ $key ] = trim( wp_unslash( sanitize_post_field( $field, wp_slash( (string) $item[ $key ] ), 0, 'db' ) ) );
		}
		if ( isset( $item['classes'] ) ) { $raw['classes'] = self::normalize_classes( array_map( 'sanitize_html_class', explode( ' ', implode( ' ', (array) $item['classes'] ) ) ) ); }
		if ( isset( $item['xfn'] ) ) { $raw['xfn'] = trim( implode( ' ', array_map( 'sanitize_html_class', explode( ' ', $item['xfn'] ) ) ) ); }
		if ( 'custom' !== $raw['type'] ) {
			if ( isset( $item['type'] ) || isset( $item['object_id'] ) ) { $raw['url'] = ''; } // Core works out the address of a page or term.
		} elseif ( isset( $item['url'] ) ) {
			$raw['url'] = sanitize_url( trim( $item['url'] ) );
		}
		// Like core: the object's own title is stored as empty, so the item follows later changes of it.
		if ( isset( $item['title'] ) && 'custom' !== $raw['type'] && $item['title'] === self::object_title( $raw ) ) { $raw['title'] = ''; }
		return $raw;
	}

	private static function object_title( $raw ) {
		if ( 'taxonomy' === $raw['type'] ) {
			$term = get_term( $raw['object_id'], $raw['object'] );
			return $term instanceof WP_Term ? (string) $term->name : null;
		}
		if ( 'post_type_archive' === $raw['type'] ) {
			$post_type = get_post_type_object( $raw['object'] );
			return $post_type && isset( $post_type->labels->archives ) ? (string) $post_type->labels->archives : null;
		}
		$post = get_post( $raw['object_id'] );
		return $post ? (string) $post->post_title : null;
	}

	/* A custom link points at itself. */
	private static function own_object( $raw, $id ) {
		if ( 'custom' === $raw['type'] ) { $raw['object'] = 'custom'; $raw['object_id'] = (int) $id; }
		return $raw;
	}

	/**
	 * Stores exactly $raw and returns the item ID. The values are either already stored or cleaned by apply_input(). The HTML
	 * filters stay off meanwhile: this user's filters would strip markup that an administrator put in an item we only move.
	 */
	private static function write_item( $menu_id, $item_id, $raw ) {
		$filtered = false !== has_filter( 'title_save_pre', 'wp_filter_kses' );
		if ( $filtered ) { kses_remove_filters(); }
		try {
			$id = wp_update_nav_menu_item(
				(int) $menu_id,
				(int) $item_id,
				wp_slash(
					array(
						'menu-item-object-id'   => $raw['object_id'],
						'menu-item-object'      => $raw['object'],
						'menu-item-parent-id'   => $raw['parent_id'],
						'menu-item-position'    => $raw['position'],
						'menu-item-type'        => $raw['type'],
						'menu-item-title'       => $raw['title'],
						'menu-item-url'         => $raw['url'],
						'menu-item-description' => $raw['description'],
						'menu-item-attr-title'  => $raw['attr_title'],
						'menu-item-target'      => $raw['target'],
						'menu-item-classes'     => implode( ' ', $raw['classes'] ),
						'menu-item-xfn'         => $raw['xfn'],
						'menu-item-status'      => $raw['status'],
					)
				)
			);
			if ( is_wp_error( $id ) ) { return $id; }
			if ( ! is_numeric( $id ) || (int) $id < 1 ) { return self::error( 'wpcmcp_menu_item_save_failed', 'The menu item could not be saved.', 500 ); }
			$id  = (int) $id;
			$raw = self::own_object( $raw, $id );

			// Core publishes any status but draft, moves position 0 to the end and cleans old classes. Put those values back.
			$now  = self::raw_item( $id );
			$post = array();
			foreach ( array( 'title' => 'post_title', 'description' => 'post_content', 'attr_title' => 'post_excerpt', 'status' => 'post_status', 'position' => 'menu_order' ) as $key => $field ) {
				if ( $now && ! self::same_value( $now[ $key ], $raw[ $key ] ) ) { $post[ $field ] = $raw[ $key ]; }
			}
			if ( $post ) {
				$updated = wp_update_post( wp_slash( array( 'ID' => $id ) + $post ), true );
				if ( is_wp_error( $updated ) ) { return $updated; }
			}
			foreach ( array( 'url' => 'url', 'target' => 'target', 'classes' => 'classes', 'xfn' => 'xfn' ) as $key => $meta ) {
				if ( $now && ! self::same_value( $now[ $key ], $raw[ $key ] ) ) { update_post_meta( $id, '_menu_item_' . $meta, wp_slash( $raw[ $key ] ) ); }
			}
		} finally {
			if ( $filtered ) { kses_init_filters(); }
		}
		return $id;
	}

	private static function same_value( $a, $b ) {
		return ( is_string( $a ) ? trim( $a ) : $a ) === ( is_string( $b ) ? trim( $b ) : $b );
	}

	private static function same_raw( $a, $b ) {
		foreach ( $b as $key => $value ) {
			if ( ! array_key_exists( $key, $a ) || ! self::same_value( $a[ $key ], $value ) ) { return false; }
		}
		return true;
	}

	private static function same_items( $now, $expected ) {
		if ( count( $now ) !== count( $expected ) ) { return false; }
		foreach ( $expected as $id => $raw ) {
			if ( ! isset( $now[ $id ] ) || ! self::same_raw( $now[ $id ], $raw ) ) { return false; }
		}
		return true;
	}

	/* Stored items under the IDs they have after a restore. */
	private static function map_items( $items, $id_changes ) {
		$out = array();
		foreach ( $items as $id => $raw ) {
			$new = isset( $id_changes[ $id ] ) ? (int) $id_changes[ $id ] : (int) $id;
			if ( isset( $id_changes[ $raw['parent_id'] ] ) ) { $raw['parent_id'] = (int) $id_changes[ $raw['parent_id'] ]; }
			$out[ $new ] = self::own_object( $raw, $new );
		}
		return $out;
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
		// The order of the locations comes from the theme setting and means nothing.
		sort( $expected['menu']['locations'] );
		sort( $actual['menu']['locations'] );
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

	private static function item_input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'          => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Omit to add an item; use a current item ID to update it.' ),
				'title'       => array( 'type' => 'string' ),
				'url'         => array( 'type' => 'string', 'description' => 'For custom links only. The address of a page or term link comes from its object.' ),
				'type'        => array( 'type' => 'string', 'enum' => array( 'custom', 'post_type', 'taxonomy', 'post_type_archive' ) ),
				'object'      => array( 'type' => 'string', 'description' => 'Post type or taxonomy name, e.g. page or category.' ),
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
