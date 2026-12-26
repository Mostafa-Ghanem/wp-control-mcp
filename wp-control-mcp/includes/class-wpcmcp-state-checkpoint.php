<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_State_Checkpoint {
	const POST_TYPE = 'wpcmcp_state_cp';
	const META_KEY  = '_wpcmcp_state';
	const INDEX_KEY = '_wpcmcp_state_resource';
	const KEEP      = 10;

	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array( 'name' => __( 'MCP State Checkpoints', 'wp-control-mcp' ) ),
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

	public static function create( $type, $id, $ability, $state ) {
		if ( ! is_array( $state ) ) {
			return new WP_Error( 'wpcmcp_state_checkpoint_failed', __( 'The state checkpoint could not be created.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}

		$resource_type = sanitize_key( (string) $type );
		$resource_id   = (string) $id;
		$ability       = sanitize_text_field( (string) $ability );
		$payload       = array(
			'resource_type' => $resource_type,
			'resource_id'   => $resource_id,
			'ability'       => $ability,
			'created_at'    => current_time( 'mysql', true ),
			'state'         => $state,
		);
		$json = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION );
		if ( false === $json ) {
			return new WP_Error( 'wpcmcp_state_checkpoint_failed', __( 'The state checkpoint could not be created.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}

		$post_id = wp_insert_post(
			array(
				'post_type'    => self::POST_TYPE,
				'post_status'  => 'private',
				'post_title'   => __( 'MCP state checkpoint', 'wp-control-mcp' ),
				'post_content' => '',
				'post_author'  => get_current_user_id(),
			),
			true
		);
		if ( is_wp_error( $post_id ) || ! $post_id ) {
			return new WP_Error( 'wpcmcp_state_checkpoint_failed', __( 'The state checkpoint could not be created.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}

		update_post_meta( $post_id, self::INDEX_KEY, self::resource_key( $resource_type, $resource_id ) );
		update_post_meta( $post_id, self::META_KEY, wp_slash( $json ) );
		// Read it back. A state that JSON cannot return exactly (objects, invalid UTF-8) could not be restored later.
		if ( self::load( $post_id, $resource_type, $resource_id ) !== $state ) {
			wp_delete_post( $post_id, true );
			return new WP_Error( 'wpcmcp_state_checkpoint_failed', __( 'The state checkpoint could not be created.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}

		self::prune( $resource_type, $resource_id );
		return (int) $post_id;
	}

	public static function load( $checkpoint_id, $type, $id ) {
		$checkpoint_id = absint( $checkpoint_id );
		$post          = $checkpoint_id ? get_post( $checkpoint_id ) : null;
		if ( ! $post ) {
			return new WP_Error( 'wpcmcp_state_checkpoint_missing', __( 'The state checkpoint was not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( self::POST_TYPE !== $post->post_type ) {
			return new WP_Error( 'wpcmcp_state_checkpoint_mismatch', __( 'The state checkpoint does not match this resource.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}

		$raw     = get_post_meta( $checkpoint_id, self::META_KEY, true );
		$payload = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $payload ) || ! isset( $payload['state'], $payload['resource_type'], $payload['resource_id'] ) || ! is_array( $payload['state'] ) ) {
			return new WP_Error( 'wpcmcp_state_checkpoint_corrupt', __( 'The state checkpoint is corrupt.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		if ( sanitize_key( (string) $type ) !== $payload['resource_type'] || (string) $id !== (string) $payload['resource_id'] ) {
			return new WP_Error( 'wpcmcp_state_checkpoint_mismatch', __( 'The state checkpoint does not match this resource.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}

		return $payload['state'];
	}

	/* Lets prune() find one resource's checkpoints without reading every payload. */
	private static function resource_key( $resource_type, $resource_id ) {
		return md5( $resource_type . ':' . $resource_id );
	}

	private static function prune( $resource_type, $resource_id ) {
		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'private',
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'fields'         => 'ids',
				'meta_key'       => self::INDEX_KEY,
				'meta_value'     => self::resource_key( $resource_type, $resource_id ),
			)
		);
		foreach ( array_slice( $ids, self::KEEP ) as $post_id ) {
			wp_delete_post( $post_id, true );
		}
	}
}
