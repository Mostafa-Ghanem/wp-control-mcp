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

	public static function get_site_settings() {
		if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
			return new WP_Error( 'wpcmcp_elementor_unavailable', __( 'Elementor is not active.', 'wp-control-mcp' ), array( 'status' => 503 ) );
		}
		return WPCMCP_Elementor_Support::get_site_settings();
	}
}
