<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Elementor_Checkpoint {
	const POST_TYPE       = 'wpcmcp_checkpoint';
	const RETAIN_PER_PAGE = 10;

	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array( 'name' => __( 'MCP Checkpoints', 'wp-control-mcp' ) ),
				'public'              => false,
				'publicly_queryable'  => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'supports'            => array( 'title' ),
				'capability_type'     => 'wpcmcp_record',
				'map_meta_cap'        => true,
			)
		);
	}

	public static function create( $page, $elements, $ability_name ) {
		if ( ! ( $page instanceof WP_Post ) || ! is_array( $elements ) ) {
			return new WP_Error( 'wpcmcp_checkpoint_invalid', __( 'Checkpoint source data is invalid.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}

		$checkpoint_id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'private',
				'post_title'  => sprintf( 'Elementor checkpoint %d %s', (int) $page->ID, gmdate( 'Y-m-d H:i:s' ) ),
				'post_author' => get_current_user_id(),
			),
			true
		);

		if ( is_wp_error( $checkpoint_id ) ) {
			return $checkpoint_id;
		}

		$payload = array(
			'version'       => 1,
			'page_id'       => (int) $page->ID,
			'created_at'    => gmdate( 'c' ),
			'modified_gmt'  => (string) $page->post_modified_gmt,
			'ability_name'  => sanitize_text_field( (string) $ability_name ),
			'elements'      => $elements,
		);

		update_post_meta( $checkpoint_id, '_wpcmcp_page_id', (int) $page->ID );
		update_post_meta( $checkpoint_id, '_wpcmcp_snapshot', wp_slash( wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
		self::prune( (int) $page->ID );

		return (int) $checkpoint_id;
	}

	public static function restore( $checkpoint_id ) {
		$checkpoint_id = absint( $checkpoint_id );
		$post          = $checkpoint_id ? get_post( $checkpoint_id ) : null;
		if ( ! $post || self::POST_TYPE !== $post->post_type ) {
			return new WP_Error( 'wpcmcp_checkpoint_not_found', __( 'Checkpoint not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}

		$raw = get_post_meta( $checkpoint_id, '_wpcmcp_snapshot', true );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return new WP_Error( 'wpcmcp_checkpoint_empty', __( 'Checkpoint data is unavailable.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}

		$payload = json_decode( $raw, true );
		if ( JSON_ERROR_NONE !== json_last_error() || empty( $payload['page_id'] ) || ! isset( $payload['elements'] ) || ! is_array( $payload['elements'] ) ) {
			return new WP_Error( 'wpcmcp_checkpoint_corrupt', __( 'Checkpoint data is invalid.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}

		// save_exact() calls $document->save() first and writes the exact tree when Elementor changed it.
		// The snapshot holds only values that were stored on this document.
		return WPCMCP_Elementor_Support::save_exact( absint( $payload['page_id'] ), $payload['elements'], true );
	}

	private static function prune( $page_id ) {
		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => 50,
				'fields'         => 'ids',
				'orderby'        => 'date',
				'order'          => 'DESC',
				'meta_key'       => '_wpcmcp_page_id',
				'meta_value'     => (int) $page_id,
			)
		);
		foreach ( array_slice( $ids, self::RETAIN_PER_PAGE ) as $old_id ) {
			wp_delete_post( $old_id, true );
		}
	}
}
