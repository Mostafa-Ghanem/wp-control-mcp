<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Code_Checkpoint {
	// WordPress limits post type names to 20 characters; keep this short or register_post_type() fails.
	const POST_TYPE = 'wpcmcp_code_cp';

	public static function register_post_type() {
		register_post_type( self::POST_TYPE, array(
			'labels' => array( 'name' => __( 'MCP Code Checkpoints', 'wp-control-mcp' ) ),
			'public' => false, 'publicly_queryable' => false, 'show_ui' => false, 'show_in_rest' => false,
			'exclude_from_search' => true, 'supports' => array( 'title', 'editor' ), 'capability_type' => 'wpcmcp_record', 'map_meta_cap' => true,
		) );
	}

	public static function create( $resource_type, $resource_id, $content ) {
		$resource_type = sanitize_key( (string) $resource_type );
		$resource_id = sanitize_text_field( (string) $resource_id );
		if ( '' === $resource_type || '' === $resource_id || ! is_string( $content ) ) {
			return new WP_Error( 'wpcmcp_code_checkpoint_invalid', __( 'Invalid code checkpoint input.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		$post_id = wp_insert_post( array(
			'post_type' => self::POST_TYPE, 'post_status' => 'private', 'post_author' => get_current_user_id(),
			'post_title' => sprintf( 'CODE %s %s', strtoupper( $resource_type ), substr( hash( 'sha256', $resource_id ), 0, 12 ) ),
			'post_content' => base64_encode( $content ),
		), true );
		if ( is_wp_error( $post_id ) ) { return $post_id; }
		update_post_meta( $post_id, '_wpcmcp_resource_type', $resource_type );
		update_post_meta( $post_id, '_wpcmcp_resource_id', $resource_id );
		update_post_meta( $post_id, '_wpcmcp_sha256', hash( 'sha256', $content ) );
		return (int) $post_id;
	}

	public static function load( $checkpoint_id, $resource_type, $resource_id ) {
		$post = get_post( absint( $checkpoint_id ) );
		if ( ! $post || self::POST_TYPE !== $post->post_type || 'private' !== $post->post_status ) {
			return new WP_Error( 'wpcmcp_code_checkpoint_missing', __( 'Code checkpoint not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( sanitize_key( (string) $resource_type ) !== get_post_meta( $post->ID, '_wpcmcp_resource_type', true ) || sanitize_text_field( (string) $resource_id ) !== get_post_meta( $post->ID, '_wpcmcp_resource_id', true ) ) {
			return new WP_Error( 'wpcmcp_code_checkpoint_mismatch', __( 'Code checkpoint resource mismatch.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}
		$content = base64_decode( (string) $post->post_content, true );
		if ( false === $content || hash( 'sha256', $content ) !== get_post_meta( $post->ID, '_wpcmcp_sha256', true ) ) {
			return new WP_Error( 'wpcmcp_code_checkpoint_corrupt', __( 'Code checkpoint verification failed.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		return $content;
	}
}
