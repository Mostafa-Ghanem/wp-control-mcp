<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Elementor {
	public static function is_active() {
		return did_action( 'elementor/loaded' ) || class_exists( '\\Elementor\\Plugin' );
	}

	public static function get_document_data( $post_id ) {
		$post_id = absint( $post_id );
		$raw     = get_post_meta( $post_id, '_elementor_data', true );
		if ( '' === $raw || null === $raw ) {
			return new WP_Error( 'wpcmcp_no_elementor_data', __( 'This content does not contain Elementor data.', 'wp-control-mcp' ) );
		}

		if ( is_array( $raw ) ) {
			$data = $raw;
			$raw  = wp_json_encode( $raw );
		} else {
			$data = json_decode( (string) $raw, true );
		}
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'wpcmcp_elementor_json_invalid', __( 'Elementor JSON is invalid.', 'wp-control-mcp' ) );
		}

		return array(
			'data'     => $data,
			'checksum' => hash( 'sha256', (string) $raw ),
		);
	}

	public static function update_element_settings( $post_id, $element_id, $settings, $mode, $expected_checksum ) {
		$post_id    = absint( $post_id );
		$element_id = sanitize_text_field( $element_id );
		$mode       = in_array( $mode, array( 'merge', 'replace' ), true ) ? $mode : 'merge';

		$doc = self::get_document_data( $post_id );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		if ( $expected_checksum && ! hash_equals( $doc['checksum'], $expected_checksum ) ) {
			return new WP_Error( 'wpcmcp_conflict', __( 'Elementor document changed since it was read. Fetch it again before updating.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}

		$data  = $doc['data'];
		$found = false;
		self::walk_and_update( $data, $element_id, $settings, $mode, $found );
		if ( ! $found ) {
			return new WP_Error( 'wpcmcp_element_not_found', __( 'Elementor element ID was not found.', 'wp-control-mcp' ) );
		}

		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( false === $json ) {
			return new WP_Error( 'wpcmcp_elementor_encode_failed', __( 'Could not encode Elementor data.', 'wp-control-mcp' ) );
		}

		$updated = update_post_meta( $post_id, '_elementor_data', wp_slash( $json ) );
		if ( false === $updated && $json !== get_post_meta( $post_id, '_elementor_data', true ) ) {
			return new WP_Error( 'wpcmcp_elementor_update_failed', __( 'Could not update Elementor data.', 'wp-control-mcp' ) );
		}

		clean_post_cache( $post_id );
		self::clear_cache();

		return array(
			'updated'           => true,
			'post_id'           => $post_id,
			'element_id'        => $element_id,
			'previous_checksum' => $doc['checksum'],
			'checksum'          => hash( 'sha256', $json ),
		);
	}

	public static function clear_cache() {
		if ( class_exists( '\\Elementor\\Plugin' ) && isset( \Elementor\Plugin::$instance->files_manager ) ) {
			$manager = \Elementor\Plugin::$instance->files_manager;
			if ( is_object( $manager ) && is_callable( array( $manager, 'clear_cache' ) ) ) {
				$manager->clear_cache();
				return true;
			}
		}
		return false;
	}

	private static function walk_and_update( &$elements, $target_id, $settings, $mode, &$found ) {
		if ( ! is_array( $elements ) ) {
			return;
		}

		foreach ( $elements as &$element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			if ( isset( $element['id'] ) && (string) $element['id'] === (string) $target_id ) {
				$existing            = isset( $element['settings'] ) && is_array( $element['settings'] ) ? $element['settings'] : array();
				$element['settings'] = 'replace' === $mode ? $settings : array_replace_recursive( $existing, $settings );
				$found               = true;
				return;
			}
			if ( ! empty( $element['elements'] ) && is_array( $element['elements'] ) ) {
				self::walk_and_update( $element['elements'], $target_id, $settings, $mode, $found );
				if ( $found ) {
					return;
				}
			}
		}
	}
}
