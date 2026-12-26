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

		$page_id  = absint( $payload['page_id'] );
		$document = self::get_document( $page_id );
		if ( is_wp_error( $document ) ) {
			return $document;
		}

		try {
			$saved = $document->save( array( 'elements' => $payload['elements'] ) );
		} catch ( Throwable $error ) {
			return new WP_Error( 'wpcmcp_checkpoint_restore_failed', $error->getMessage(), array( 'status' => 500 ) );
		}

		if ( ! $saved ) {
			return new WP_Error( 'wpcmcp_checkpoint_restore_failed', __( 'Elementor did not confirm checkpoint restoration.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}

		return true;
	}

	private static function get_document( $page_id ) {
		if ( ! class_exists( '\\Elementor\\Plugin' ) || ! isset( \Elementor\Plugin::$instance->documents ) ) {
			return new WP_Error( 'wpcmcp_elementor_unavailable', __( 'Elementor runtime is unavailable.', 'wp-control-mcp' ), array( 'status' => 503 ) );
		}
		$document = \Elementor\Plugin::$instance->documents->get( $page_id );
		if ( ! $document || ! $document->is_editable_by_current_user() ) {
			return new WP_Error( 'wpcmcp_elementor_document_forbidden', __( 'The Elementor document is unavailable or not editable by the current user.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		return $document;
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
