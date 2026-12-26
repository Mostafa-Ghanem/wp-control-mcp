<?php
/**
 * N03: tell the client what draws the site header: an Elementor Pro theme-builder header, a block theme template part,
 * or the classic theme's header.php with its menus. Read only. Changing an Elementor header is T01; changing menu
 * items is N02.
 * Task: docs/tasks/N03.md
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Header_Read {
	const CAPABILITY = 'wpcmcp_manage_menus';

	/* Loaded before the text domain may be used, so these definitions are not translated. */
	public static function abilities() {
		return array(
			array(
				'name'          => 'header-get',
				'label'         => 'Get Site Header',
				'description'   => 'Tells you what draws the site header: an Elementor Pro theme-builder header, a block theme template part, or the classic theme. Returns source, items (id, title, status, edit_with), menus_used and notes. Read only. Call this before you change a header or a menu.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'get_header' ),
				'input_schema'  => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'header', 'theme', 'template part', 'elementor', 'block', 'navigation', 'menu' ),
				'idempotent'    => true,
			),
		);
	}

	public static function get_header( $input = array() ) {
		$pro_notes   = array();
		$headers     = self::elementor_headers( $pro_notes );
		$live        = array();
		$skipped     = array();
		$entire_site = false;
		foreach ( $headers as $header ) {
			if ( 'publish' !== $header['status'] ) {
				$skipped[] = sprintf( 'Elementor header %s has status %s, so it is not treated as the site header.', $header['id'], $header['status'] );
			} elseif ( array() === $header['conditions'] ) {
				$skipped[] = sprintf( 'Elementor header %s is published but has no conditions, so it is not treated as the site header.', $header['id'] );
			} elseif ( ! self::has_include( $header['conditions'] ) ) {
				$skipped[] = sprintf( 'Elementor header %s is published but has no include condition, so Elementor never shows it.', $header['id'] );
			} else {
				$live[]      = $header;
				$entire_site = $entire_site || in_array( 'include/general', $header['conditions'], true );
			}
		}
		$notes = array_merge( $pro_notes, $skipped );

		if ( array() !== $live ) {
			$elementor_notes = array( 'The Elementor Pro theme builder shows this header on the pages that its conditions match. Change it in the Elementor theme builder.' );
			foreach ( $live as $header ) {
				$elementor_notes[] = sprintf( 'Elementor header %s has these conditions: %s.', $header['id'], implode( ', ', $header['conditions'] ) );
			}
			if ( ! $entire_site ) {
				$elementor_notes[] = 'No Elementor header covers the entire site (include/general), so other pages show the header of the theme.';
			}
			if ( count( $live ) > 1 ) {
				$elementor_notes[] = 'More than one published header has conditions. The conditions decide which pages each one appears on.';
			}
			$elementor_notes[] = 'Menus inside an Elementor header are not read here. Check its Nav Menu widgets in Elementor.';
			return self::result( 'elementor', self::elementor_items( $headers ), array(), array_merge( $elementor_notes, $notes ) );
		}
		if ( wp_is_block_theme() ) {
			return self::block_result( $notes );
		}
		return self::classic_result( $notes );
	}

	private static function block_result( $notes ) {
		$items = array();
		$parts = get_block_templates( array( 'area' => 'header' ), 'wp_template_part' );
		foreach ( is_array( $parts ) ? $parts : array() as $part ) {
			if ( ! is_object( $part ) ) {
				continue;
			}
			$items[] = array(
				'id'        => (string) $part->id,
				'title'     => (string) $part->title,
				'status'    => (string) $part->status,
				'edit_with' => 'site-editor',
			);
		}
		if ( array() === $items ) {
			$notes[] = 'The block theme has no header template part. The page templates may draw the header themselves; check them in the Site Editor.';
		} elseif ( count( $items ) > 1 ) {
			$notes[] = 'More than one header template part exists. The page templates decide which one is shown.';
		}
		$notes[] = 'The header is a block theme template part. Change it in the Site Editor, not with the classic menu tools.';
		$notes[] = 'A navigation menu in a block theme is a Navigation block, not a classic menu. The classic menu tools do not read it.';
		return self::result( 'block', $items, array(), $notes );
	}

	private static function classic_result( $notes ) {
		$menus = self::assigned_menus();
		if ( array() === $menus ) {
			$notes[] = 'No menu is assigned to a registered theme location.';
		}
		$notes[] = 'The header comes from the header.php file of the theme. WordPress does not store it, so no ability here can change its layout.';
		$notes[] = 'menus_used lists the menus assigned to the registered theme locations. The theme decides which locations its header shows.';
		return self::result( 'classic', array(), $menus, $notes );
	}

	/**
	 * Elementor header templates that are not in the trash, each as array( id, title, status, conditions ).
	 * Empty when Elementor Pro is not active. A note says so when Pro is off but header templates exist.
	 */
	private static function elementor_headers( &$notes ) {
		if ( ! post_type_exists( 'elementor_library' ) ) {
			return array();
		}
		$posts = get_posts(
			array(
				'post_type'      => 'elementor_library',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array( array( 'key' => '_elementor_template_type', 'value' => 'header' ) ),
			)
		);
		$posts = is_array( $posts ) ? $posts : array();
		if ( ! self::elementor_pro_active() ) {
			if ( array() !== $posts ) {
				$notes[] = 'Elementor Pro is not active, so its header templates are not used.';
			}
			return array();
		}
		$headers = array();
		foreach ( $posts as $post ) {
			$headers[] = array(
				'id'         => (string) $post->ID,
				// A published title is public. Any other title is only for users who can edit the template.
				'title'      => 'publish' === $post->post_status || current_user_can( 'edit_post', $post->ID ) ? (string) $post->post_title : '',
				'status'     => (string) $post->post_status,
				'conditions' => self::conditions( get_post_meta( $post->ID, '_elementor_conditions', true ) ),
			);
		}
		return $headers;
	}

	private static function elementor_pro_active() {
		return defined( 'ELEMENTOR_PRO_VERSION' );
	}

	/* Elementor stores conditions as a list of strings such as include/general. Anything else counts as no condition. */
	private static function conditions( $raw ) {
		if ( is_string( $raw ) ) {
			$raw = array( $raw );
		}
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $condition ) {
			if ( is_string( $condition ) && '' !== $condition ) {
				$out[] = $condition;
			}
		}
		return $out;
	}

	/* Elementor Pro shows a template only where an include condition matches. An exclude can only take it away again. */
	private static function has_include( $conditions ) {
		foreach ( $conditions as $condition ) {
			if ( 0 === strpos( $condition, 'include/' ) ) {
				return true;
			}
		}
		return false;
	}

	private static function elementor_items( $headers ) {
		$items = array();
		foreach ( $headers as $header ) {
			$items[] = array(
				'id'        => $header['id'],
				'title'     => $header['title'],
				'status'    => $header['status'],
				'edit_with' => 'elementor-theme-builder',
			);
		}
		return $items;
	}

	/* The menus assigned to registered theme locations: one entry per menu, with its locations in registration order. */
	private static function assigned_menus() {
		$assigned = (array) get_nav_menu_locations();
		$menus    = array();
		foreach ( array_keys( (array) get_registered_nav_menus() ) as $location ) {
			$menu_id = (int) ( $assigned[ $location ] ?? 0 );
			if ( $menu_id < 1 ) {
				continue;
			}
			if ( ! isset( $menus[ $menu_id ] ) ) {
				$menu = wp_get_nav_menu_object( $menu_id );
				if ( ! $menu || (int) $menu->term_id !== $menu_id ) {
					continue;
				}
				$menus[ $menu_id ] = array(
					'id'        => $menu_id,
					'name'      => (string) $menu->name,
					'slug'      => (string) $menu->slug,
					'locations' => array(),
				);
			}
			$menus[ $menu_id ]['locations'][] = (string) $location;
		}
		return array_values( $menus );
	}

	private static function result( $source, $items, $menus, $notes ) {
		return array(
			'source'     => $source,
			'items'      => $items,
			'menus_used' => $menus,
			'notes'      => array_values( $notes ),
		);
	}

	private static function output_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'source'     => array( 'type' => 'string', 'enum' => array( 'elementor', 'block', 'classic' ) ),
				'items'      => array( 'type' => 'array', 'items' => self::item_schema() ),
				'menus_used' => array( 'type' => 'array', 'items' => self::menu_schema() ),
				'notes'      => self::string_list(),
			),
			'required'             => array( 'source', 'items', 'menus_used', 'notes' ),
			'additionalProperties' => false,
		);
	}

	private static function item_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'        => array( 'type' => 'string' ),
				'title'     => array( 'type' => 'string' ),
				'status'    => array( 'type' => 'string' ),
				'edit_with' => array( 'type' => 'string', 'enum' => array( 'elementor-theme-builder', 'site-editor' ) ),
			),
			'required'             => array( 'id', 'title', 'status', 'edit_with' ),
			'additionalProperties' => false,
		);
	}

	private static function menu_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'id'        => array( 'type' => 'integer' ),
				'name'      => array( 'type' => 'string' ),
				'slug'      => array( 'type' => 'string' ),
				'locations' => self::string_list(),
			),
			'required'             => array( 'id', 'name', 'slug', 'locations' ),
			'additionalProperties' => false,
		);
	}

	private static function string_list() {
		return array( 'type' => 'array', 'items' => array( 'type' => 'string' ) );
	}
}
