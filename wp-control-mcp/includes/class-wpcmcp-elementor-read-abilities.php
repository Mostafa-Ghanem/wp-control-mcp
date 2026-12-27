<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Elementor_Read_Abilities {
	public static function get_page_structure( $input = array() ) {
		$page = WPCMCP_Elementor_Support::load_elementor_page( $input );
		if ( is_wp_error( $page ) ) { return $page; }
		$raw = WPCMCP_Elementor_Support::get_raw_data( $page->ID );
		if ( is_wp_error( $raw ) ) { return $raw; }
		$structure = WPCMCP_Elementor_Support::normalize_nodes( $raw );
		return array(
			'page'      => WPCMCP_Elementor_Support::page_meta( $page ),
			'stats'     => WPCMCP_Elementor_Support::stats( $structure ),
			'structure' => $structure,
		);
	}

	public static function get_widget_tree( $input = array() ) {
		$page = WPCMCP_Elementor_Support::load_elementor_page( $input );
		if ( is_wp_error( $page ) ) { return $page; }
		$raw = WPCMCP_Elementor_Support::get_raw_data( $page->ID );
		if ( is_wp_error( $raw ) ) { return $raw; }
		$normalized = WPCMCP_Elementor_Support::normalize_nodes( $raw );
		$items = WPCMCP_Elementor_Support::flatten_widget_tree( $normalized );
		return array(
			'page'  => WPCMCP_Elementor_Support::page_meta( $page ),
			'count' => count( $items ),
			'items' => $items,
		);
	}

	public static function get_widget( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$post_id = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
		if ( ! $post_id ) {
			return new WP_Error( 'wpcmcp_elementor_post_id_required', __( 'A page or Elementor template post_id is required.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		$page = WPCMCP_Elementor_Support::load_elementor_page( array( 'page_id' => $post_id ) );
		if ( is_wp_error( $page ) ) { return $page; }

		$widget_id = isset( $input['widget_id'] ) ? trim( (string) $input['widget_id'] ) : '';
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,80}$/', $widget_id ) ) {
			return new WP_Error( 'wpcmcp_elementor_widget_id_invalid', __( 'A valid Elementor widget ID is required.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		$raw = WPCMCP_Elementor_Support::get_raw_data( $post_id );
		if ( is_wp_error( $raw ) ) { return $raw; }
		$matches = 0;
		$found   = null;
		self::find_widget_in_nodes( $raw, $widget_id, '', array(), $matches, $found );
		if ( 0 === $matches ) {
			return new WP_Error( 'wpcmcp_elementor_widget_not_found', __( 'The requested Elementor widget ID was not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( 1 !== $matches || ! is_array( $found ) || ! isset( $found['node'] ) ) {
			return new WP_Error( 'wpcmcp_elementor_widget_not_unique', __( 'The requested Elementor widget ID is not unique.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}

		$parent_context = $found['parent_context'];
		$parent         = $parent_context ? end( $parent_context ) : array();
		return array(
			'id'             => isset( $found['node']['id'] ) ? (string) $found['node']['id'] : '',
			'elType'         => isset( $found['node']['elType'] ) ? sanitize_key( (string) $found['node']['elType'] ) : '',
			'widgetType'     => isset( $found['node']['widgetType'] ) ? sanitize_key( (string) $found['node']['widgetType'] ) : '',
			'settings'       => isset( $found['node']['settings'] ) && is_array( $found['node']['settings'] ) ? WPCMCP_Elementor_Support::redact_value( $found['node']['settings'] ) : array(),
			'parent_id'      => isset( $parent['id'] ) ? (string) $parent['id'] : '',
			'parent_path'    => isset( $parent['path'] ) ? (string) $parent['path'] : '',
			'parent_context' => $parent_context,
			'modified_gmt'   => (string) $page->post_modified_gmt,
			'state_hash'     => WPCMCP_Guard::state_hash(
				array(
					'post_id'      => (int) $page->ID,
					'modified_gmt' => (string) $page->post_modified_gmt,
					'elements'     => $raw,
				)
			),
		);
	}

	private static function find_widget_in_nodes( $nodes, $widget_id, $path, $parent_context, &$matches, &$found ) {
		foreach ( is_array( $nodes ) ? $nodes : array() as $index => $node ) {
			if ( ! is_array( $node ) ) { continue; }
			$node_path = '' === $path ? (string) $index : $path . '.' . $index;
			$is_widget = ! empty( $node['widgetType'] ) || ( isset( $node['elType'] ) && ( 'widget' === $node['elType'] || 0 === strpos( (string) $node['elType'], 'e-' ) ) );
			if ( $is_widget && isset( $node['id'] ) && (string) $node['id'] === $widget_id ) {
				$matches++;
				$found = array( 'node' => $node, 'parent_context' => $parent_context );
			}
			$context   = $parent_context;
			$context[] = array(
				'id'     => isset( $node['id'] ) ? (string) $node['id'] : '',
				'elType' => isset( $node['elType'] ) ? sanitize_key( (string) $node['elType'] ) : '',
				'title'  => isset( $node['title'] ) ? sanitize_text_field( (string) $node['title'] ) : '',
				'path'   => $node_path,
			);
			if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				self::find_widget_in_nodes( $node['elements'], $widget_id, $node_path, $context, $matches, $found );
			}
		}
	}

	public static function get_site_settings() {
		if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
			return new WP_Error( 'wpcmcp_elementor_unavailable', __( 'Elementor is not active.', 'wp-control-mcp' ), array( 'status' => 503 ) );
		}
		return WPCMCP_Elementor_Support::get_site_settings();
	}
}
