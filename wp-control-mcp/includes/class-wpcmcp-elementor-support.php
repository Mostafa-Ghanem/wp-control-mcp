<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Elementor_Support {
	private static $sensitive_key_pattern = '/(^|[_-])(password|passwd|secret|token|api[_-]?key|authorization|access[_-]?key|private[_-]?key|client[_-]?secret)([_-]|$)/i';

	public static function load_elementor_page( $input ) {
		$page = WPCMCP_Page_Support::load_editable_page( $input );
		if ( is_wp_error( $page ) ) { return $page; }
		$document = self::get_document( $page->ID );
		if ( is_wp_error( $document ) ) { return $document; }
		if ( method_exists( $document, 'is_built_with_elementor' ) && ! $document->is_built_with_elementor() ) {
			return new WP_Error( 'wpcmcp_not_elementor_page', __( 'This page is not built with Elementor.', 'wp-control-mcp' ), array( 'status' => 404 ) );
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

	public static function execute_elementor_ability( $ability_name, $input ) {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			return new WP_Error( 'wpcmcp_abilities_unavailable', __( 'WordPress Abilities API is unavailable.', 'wp-control-mcp' ), array( 'status' => 503 ) );
		}
		$ability = wp_get_ability( (string) $ability_name );
		if ( ! $ability ) {
			return new WP_Error( 'wpcmcp_elementor_ability_unavailable', sprintf( __( 'Required Elementor ability is unavailable: %s', 'wp-control-mcp' ), sanitize_text_field( (string) $ability_name ) ), array( 'status' => 503 ) );
		}
		$result = $ability->execute( is_array( $input ) ? $input : array() );
		return $result;
	}

	public static function get_raw_data( $page_id ) {
		$result = self::execute_elementor_ability( 'elementor/get-page-structure', array( 'post_id' => absint( $page_id ) ) );
		if ( ! is_wp_error( $result ) && is_array( $result ) && isset( $result['elements'] ) && is_array( $result['elements'] ) ) {
			return $result['elements'];
		}
		if ( is_wp_error( $result ) && 'wpcmcp_elementor_ability_unavailable' !== $result->get_error_code() ) { return $result; }
		$document = self::get_document( $page_id );
		if ( is_wp_error( $document ) ) { return $document; }
		$elements = $document->get_elements_data();
		return is_array( $elements ) ? $elements : array();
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
