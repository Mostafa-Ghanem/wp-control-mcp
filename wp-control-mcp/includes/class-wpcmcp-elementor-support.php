<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Elementor_Support {
	const DATA_META = '_elementor_data';

	private static $sensitive_key_pattern = '/(^|[_-])(password|passwd|secret|token|api[_-]?key|authorization|access[_-]?key|private[_-]?key|client[_-]?secret)([_-]|$)/i';

	public static function load_elementor_page( $input ) {
		$input   = is_array( $input ) ? $input : array();
		$page_id = isset( $input['page_id'] ) ? absint( $input['page_id'] ) : 0;
		$page    = $page_id ? get_post( $page_id ) : null;
		if ( ! $page || ! in_array( (string) $page->post_type, array( 'page', 'elementor_library' ), true ) ) {
			return new WP_Error( 'wpcmcp_page_not_found', __( 'Page or Elementor template not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $page_id ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot access this Elementor document.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		$document = self::get_document( $page_id );
		if ( is_wp_error( $document ) ) { return $document; }
		if ( method_exists( $document, 'is_built_with_elementor' ) && ! $document->is_built_with_elementor() ) {
			return new WP_Error( 'wpcmcp_not_elementor_page', __( 'This page or template is not built with Elementor.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		return $page;
	}

	public static function get_document( $page_id ) {
		if ( ! class_exists( '\\Elementor\\Plugin' ) || ! isset( \Elementor\Plugin::$instance->documents ) ) {
			return new WP_Error( 'wpcmcp_elementor_unavailable', __( 'Elementor runtime is unavailable.', 'wp-control-mcp' ), array( 'status' => 503 ) );
		}
		$document = \Elementor\Plugin::$instance->documents->get( absint( $page_id ) );
		if ( ! $document ) {
			return new WP_Error( 'wpcmcp_elementor_document_not_found', __( 'Elementor document not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( method_exists( $document, 'is_editable_by_current_user' ) && ! $document->is_editable_by_current_user() ) {
			return new WP_Error( 'wpcmcp_elementor_document_forbidden', __( 'The Elementor document is not editable by the current user.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		return $document;
	}

	// Read the saved tree from the document itself. Since Elementor 4.3 the get-page-structure ability returns only a skeleton without settings, so this class does not call it.
	public static function get_raw_data( $page_id ) {
		$document = self::get_document( $page_id );
		if ( is_wp_error( $document ) ) { return $document; }
		$elements = $document->get_elements_data();
		return is_array( $elements ) ? $elements : array();
	}

	/**
	 * Save a whole element tree exactly as given, then drop the element cache and regenerate the page CSS.
	 *
	 * Elementor filters the whole tree with kses on save when the user has no unfiltered_html, and can leave out elements
	 * of inactive plugins. When the stored tree differs, it is written directly, which runs no filter at all.
	 *
	 * Contract: $elements may contain only values already stored on this document, plus client values that passed
	 * WPCMCP_Elementor_Write_Abilities::sanitize_settings_patch(). Unsanitized client input must never reach this method.
	 *
	 * $restoring is for putting back a checkpoint only. Elementor runs hooks of other plugins after it stored the filtered
	 * tree. When one of them throws, a new change stops here, but a checkpoint must still be written whole.
	 *
	 * @return true|WP_Error
	 */
	public static function save_exact( $post_id, $elements, $restoring = false ) {
		$post_id  = absint( $post_id );
		$document = self::get_document( $post_id );
		if ( is_wp_error( $document ) ) { return $document; }
		$expected = self::as_stored( $elements );
		if ( is_wp_error( $expected ) ) { return $expected; }

		try {
			// This also checks that the user may edit the document. Nothing below runs when it refuses.
			if ( ! $document->save( array( 'elements' => $expected ) ) ) {
				return new WP_Error( 'wpcmcp_elementor_save_failed', __( 'Elementor did not confirm the document save.', 'wp-control-mcp' ), array( 'status' => 500 ) );
			}
		} catch ( Throwable $error ) {
			if ( ! $restoring ) {
				return new WP_Error( 'wpcmcp_elementor_save_failed', __( 'Elementor failed while saving the document.', 'wp-control-mcp' ), array( 'status' => 500 ) );
			}
		}
		try {
			$stored = self::get_raw_data( $post_id );
			if ( $stored !== $expected ) {
				update_post_meta( $post_id, self::DATA_META, wp_slash( wp_json_encode( $expected ) ) );
				$stored = self::get_raw_data( $post_id );
			}
		} catch ( Throwable $error ) {
			return new WP_Error( 'wpcmcp_elementor_save_failed', __( 'Elementor failed while saving the document.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		if ( $stored !== $expected ) {
			return new WP_Error( 'wpcmcp_elementor_save_mismatch', __( 'The stored Elementor data does not match the data to save.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}

		delete_post_meta( $post_id, '_elementor_element_cache' );
		return self::regenerate_page_css( $post_id );
	}

	/** The tree as it reads back after storage as JSON, so that two trees can be compared with ===. */
	public static function as_stored( $elements ) {
		$json = is_array( $elements ) ? wp_json_encode( $elements ) : false;
		$out  = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( ! is_array( $out ) ) {
			return new WP_Error( 'wpcmcp_elementor_data_invalid', __( 'The Elementor data cannot be encoded.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		return $out;
	}

	public static function regenerate_page_css( $post_id ) {
		if ( ! class_exists( '\\Elementor\\Core\\Files\\CSS\\Post' ) ) {
			return new WP_Error( 'wpcmcp_elementor_css_unavailable', __( 'Elementor CSS generator is unavailable.', 'wp-control-mcp' ), array( 'status' => 503 ) );
		}
		try {
			// Not Post::create(): it returns one object per request, which keeps the rules of a change that was taken back.
			$css = new \Elementor\Core\Files\CSS\Post( $post_id );
			$css->update();
		} catch ( Throwable $error ) {
			return new WP_Error( 'wpcmcp_elementor_css_failed', __( 'Elementor could not regenerate the page CSS.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		return true;
	}

	public static function normalize_nodes( $nodes, $parent_id = '', $depth = 0, $path = '' ) {
		$out = array();
		if ( ! is_array( $nodes ) ) { return $out; }
		foreach ( $nodes as $index => $node ) {
			if ( ! is_array( $node ) ) { continue; }
			$id          = isset( $node['id'] ) ? sanitize_text_field( (string) $node['id'] ) : '';
			$el_type     = isset( $node['elType'] ) ? sanitize_key( (string) $node['elType'] ) : '';
			$widget_type = isset( $node['widgetType'] ) ? sanitize_key( (string) $node['widgetType'] ) : '';
			$version     = isset( $node['version'] ) ? sanitize_text_field( (string) $node['version'] ) : '';
			$title       = isset( $node['title'] ) ? sanitize_text_field( (string) $node['title'] ) : '';
			$settings    = isset( $node['settings'] ) && is_array( $node['settings'] ) ? self::redact_value( $node['settings'] ) : array();
			$node_path   = '' === $path ? (string) $index : $path . '.' . $index;
			$children    = isset( $node['elements'] ) && is_array( $node['elements'] ) ? self::normalize_nodes( $node['elements'], $id, $depth + 1, $node_path ) : array();
			$out[]       = array(
				'id'              => $id,
				'el_type'         => $el_type,
				'widget_type'     => $widget_type,
				'version'         => $version,
				'title'           => $title,
				'is_inner'        => ! empty( $node['isInner'] ),
				'parent_id'       => (string) $parent_id,
				'depth'           => (int) $depth,
				'path'            => $node_path,
				'settings'        => $settings,
				'responsive_keys' => self::responsive_keys( $settings ),
				'global_refs'     => self::global_refs( $settings ),
				'children'        => $children,
			);
		}
		return $out;
	}

	public static function flatten_widget_tree( $nodes ) {
		$items = array();
		self::collect_widgets( $nodes, $items );
		return $items;
	}

	private static function collect_widgets( $nodes, &$items ) {
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) { continue; }
			if ( ! empty( $node['widget_type'] ) || 'widget' === $node['el_type'] || 0 === strpos( $node['el_type'], 'e-' ) ) {
				$items[] = array(
					'id'              => (string) $node['id'],
					'el_type'         => (string) $node['el_type'],
					'widget_type'     => (string) $node['widget_type'],
					'version'         => isset( $node['version'] ) ? (string) $node['version'] : '',
					'title'           => isset( $node['title'] ) ? (string) $node['title'] : '',
					'parent_id'       => (string) $node['parent_id'],
					'depth'           => (int) $node['depth'],
					'path'            => (string) $node['path'],
					'settings'        => $node['settings'],
					'responsive_keys' => $node['responsive_keys'],
					'global_refs'     => $node['global_refs'],
				);
			}
			if ( ! empty( $node['children'] ) ) { self::collect_widgets( $node['children'], $items ); }
		}
	}

	public static function stats( $nodes ) {
		$stats = array( 'nodes' => 0, 'widgets' => 0, 'containers' => 0, 'sections' => 0, 'columns' => 0, 'atomic' => 0 );
		self::collect_stats( $nodes, $stats );
		return $stats;
	}

	private static function collect_stats( $nodes, &$stats ) {
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) { continue; }
			$stats['nodes']++;
			$type = isset( $node['el_type'] ) ? $node['el_type'] : '';
			if ( ! empty( $node['widget_type'] ) || 'widget' === $type ) { $stats['widgets']++; }
			if ( 'container' === $type ) { $stats['containers']++; }
			if ( 'section' === $type ) { $stats['sections']++; }
			if ( 'column' === $type ) { $stats['columns']++; }
			if ( is_string( $type ) && 0 === strpos( $type, 'e-' ) ) { $stats['atomic']++; }
			if ( ! empty( $node['children'] ) ) { self::collect_stats( $node['children'], $stats ); }
		}
	}

	public static function get_site_settings() {
		$kit_id = absint( get_option( 'elementor_active_kit', 0 ) );
		$settings = $kit_id ? get_post_meta( $kit_id, '_elementor_page_settings', true ) : array();
		if ( ! is_array( $settings ) ) { $settings = array(); }
		return array(
			'kit_id'            => $kit_id,
			'elementor_version' => defined( 'ELEMENTOR_VERSION' ) ? (string) ELEMENTOR_VERSION : '',
			'pro_version'       => defined( 'ELEMENTOR_PRO_VERSION' ) ? (string) ELEMENTOR_PRO_VERSION : '',
			'settings'          => self::redact_value( $settings ),
			'responsive_keys'   => self::responsive_keys( $settings ),
			'global_refs'       => self::global_refs( $settings ),
		);
	}

	public static function page_meta( $page ) {
		return array(
			'page_id'           => (int) $page->ID,
			'title'             => (string) $page->post_title,
			'status'            => (string) $page->post_status,
			'modified_gmt'      => (string) $page->post_modified_gmt,
			'edit_mode'         => (string) get_post_meta( $page->ID, '_elementor_edit_mode', true ),
			'elementor_version' => (string) get_post_meta( $page->ID, '_elementor_version', true ),
		);
	}

	public static function redact_value( $value, $key = '' ) {
		if ( '' !== $key && preg_match( self::$sensitive_key_pattern, (string) $key ) ) { return '[REDACTED]'; }
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $k => $v ) { $out[ $k ] = self::redact_value( $v, (string) $k ); }
			return $out;
		}
		if ( is_object( $value ) ) { return self::redact_value( (array) $value, $key ); }
		return $value;
	}

	public static function responsive_keys( $settings ) {
		$found = array();
		self::collect_responsive_keys( $settings, $found );
		$found = array_values( array_unique( $found ) );
		sort( $found );
		return $found;
	}

	private static function collect_responsive_keys( $value, &$found ) {
		if ( ! is_array( $value ) ) { return; }
		foreach ( $value as $key => $item ) {
			if ( is_string( $key ) && preg_match( '/_(widescreen|laptop|tablet_extra|tablet|mobile_extra|mobile)$/i', $key ) ) { $found[] = $key; }
			if ( is_array( $item ) ) { self::collect_responsive_keys( $item, $found ); }
		}
	}

	public static function global_refs( $settings ) {
		$refs = array();
		self::collect_global_refs( $settings, $refs );
		$refs = array_values( array_unique( $refs ) );
		sort( $refs );
		return $refs;
	}

	private static function collect_global_refs( $value, &$refs ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $key => $item ) {
				if ( '__globals__' === $key && is_array( $item ) ) {
					foreach ( $item as $ref ) { if ( is_string( $ref ) && '' !== $ref ) { $refs[] = sanitize_text_field( $ref ); } }
				}
				self::collect_global_refs( $item, $refs );
			}
		}
	}

	public static function page_input_schema() {
		return array( 'type' => 'object', 'properties' => array( 'page_id' => array( 'type' => 'integer', 'minimum' => 1 ) ), 'required' => array( 'page_id' ), 'additionalProperties' => false );
	}

	public static function page_structure_output_schema() {
		return array(
			'type' => 'object',
			'properties' => array(
				'page' => array( 'type' => 'object', 'additionalProperties' => true ),
				'stats' => array( 'type' => 'object', 'additionalProperties' => true ),
				'structure' => array( 'type' => 'array', 'items' => array( 'type' => 'object', 'additionalProperties' => true ) ),
			),
			'required' => array( 'page', 'stats', 'structure' ),
			'additionalProperties' => false,
		);
	}

	public static function widget_tree_output_schema() {
		return array(
			'type' => 'object',
			'properties' => array(
				'page' => array( 'type' => 'object', 'additionalProperties' => true ),
				'count' => array( 'type' => 'integer' ),
				'items' => array( 'type' => 'array', 'items' => array( 'type' => 'object', 'additionalProperties' => true ) ),
			),
			'required' => array( 'page', 'count', 'items' ),
			'additionalProperties' => false,
		);
	}

	public static function site_settings_output_schema() {
		return array(
			'type' => 'object',
			'properties' => array(
				'kit_id' => array( 'type' => 'integer' ),
				'elementor_version' => array( 'type' => 'string' ),
				'pro_version' => array( 'type' => 'string' ),
				'settings' => array( 'type' => 'object', 'additionalProperties' => true ),
				'responsive_keys' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'global_refs' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
			),
			'required' => array( 'kit_id', 'elementor_version', 'pro_version', 'settings', 'responsive_keys', 'global_refs' ),
			'additionalProperties' => false,
		);
	}
}
