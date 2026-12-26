<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Media_Abilities {
	const ALT_META_KEY = '_wp_attachment_image_alt';

	public static function list_missing_alt( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$page     = isset( $input['page'] ) ? max( 1, absint( $input['page'] ) ) : 1;
		$per_page = isset( $input['per_page'] ) ? min( 100, max( 1, absint( $input['per_page'] ) ) ) : 50;
		$posts    = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image',
				'posts_per_page' => $per_page + 1,
				// Not 'paged': its offset would use the extra look-ahead row and skip one image per page.
				'offset'         => ( $page - 1 ) * $per_page,
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_query'     => array(
					'relation' => 'OR',
					array(
						'key'     => self::ALT_META_KEY,
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => self::ALT_META_KEY,
						'value'   => '',
						'compare' => '=',
					),
				),
			)
		);

		$has_more = count( $posts ) > $per_page;
		$items    = array();
		foreach ( array_slice( $posts, 0, $per_page ) as $post ) {
			$items[] = array(
				'id'           => (int) $post->ID,
				'title'        => (string) $post->post_title,
				'alt_text'     => (string) get_post_meta( $post->ID, self::ALT_META_KEY, true ),
				'mime_type'    => (string) get_post_mime_type( $post->ID ),
				'source_url'   => (string) wp_get_attachment_url( $post->ID ),
				'modified_gmt' => (string) $post->post_modified_gmt,
			);
		}

		return array(
			'items'    => $items,
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => $has_more,
		);
	}

	public static function update_alt( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		if ( true !== ( isset( $input['confirm'] ) ? $input['confirm'] : null ) ) {
			return new WP_Error( 'wpcmcp_confirmation_required', __( 'Updating media alt text requires confirm=true.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( empty( $input['expected_modified_gmt'] ) ) {
			return new WP_Error( 'wpcmcp_media_version_required', __( 'Updating media alt text requires expected_modified_gmt from a fresh media read.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		$attachment_id = isset( $input['media_id'] ) ? absint( $input['media_id'] ) : 0;
		$attachment    = $attachment_id ? get_post( $attachment_id ) : null;
		if ( ! $attachment || 'attachment' !== $attachment->post_type || ! wp_attachment_is_image( $attachment_id ) ) {
			return new WP_Error( 'wpcmcp_media_not_found', __( 'Image media item not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
			return new WP_Error( 'wpcmcp_media_forbidden', __( 'You cannot edit this media item.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}

		$expected = sanitize_text_field( (string) $input['expected_modified_gmt'] );
		if ( $expected !== (string) $attachment->post_modified_gmt ) {
			return new WP_Error( 'wpcmcp_media_edit_conflict', __( 'The media item changed since it was read. Fetch it again before writing.', 'wp-control-mcp' ), array( 'status' => 409, 'current_modified_gmt' => (string) $attachment->post_modified_gmt ) );
		}
		if ( ! array_key_exists( 'alt_text', $input ) || ! is_string( $input['alt_text'] ) ) {
			return new WP_Error( 'wpcmcp_media_alt_required', __( 'alt_text must be supplied as a string.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		$before_alt = (string) get_post_meta( $attachment_id, self::ALT_META_KEY, true );
		$requested_alt = sanitize_text_field( $input['alt_text'] );
		$before     = WPCMCP_Content_Checkpoint::media_state( $attachment_id );
		if ( $before_alt === $requested_alt ) {
			$request_id = WPCMCP_Audit::log( 'media-update-alt', 'update', 'media', $attachment_id, $before, $before, 'success' );
			return array( 'media_id' => $attachment_id, 'alt_text' => $requested_alt, 'modified_gmt' => (string) $attachment->post_modified_gmt, 'checkpoint_id' => 0, 'audit_request_id' => $request_id, 'applied' => false, 'verification' => 'unchanged' );
		}

		$checkpoint_id = WPCMCP_Content_Checkpoint::create( 'media', $attachment_id, 'media-update-alt', $before );
		if ( is_wp_error( $checkpoint_id ) ) {
			return $checkpoint_id;
		}

		$updated = update_post_meta( $attachment_id, self::ALT_META_KEY, wp_slash( $requested_alt ) );
		if ( false === $updated && $requested_alt !== (string) get_post_meta( $attachment_id, self::ALT_META_KEY, true ) ) {
			$cause = new WP_Error( 'wpcmcp_media_alt_meta_update_failed', __( 'WordPress could not update the media alt text.', 'wp-control-mcp' ), array( 'status' => 500 ) );
			return self::rollback_failed_update( $attachment_id, $checkpoint_id, $before, $cause, 'alt_meta_update_failed' );
		}

		$touch = wp_update_post(
			array(
				'ID'                => $attachment_id,
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', true ),
			),
			true
		);
		if ( is_wp_error( $touch ) || ! $touch ) {
			return self::rollback_failed_update( $attachment_id, $checkpoint_id, $before, $touch, 'modified_timestamp_update_failed' );
		}

		$after_post = get_post( $attachment_id );
		$verified_alt = (string) get_post_meta( $attachment_id, self::ALT_META_KEY, true );
		if ( ! $after_post || $verified_alt !== $requested_alt ) {
			return self::rollback_failed_update( $attachment_id, $checkpoint_id, $before, new WP_Error( 'wpcmcp_media_alt_verification_failed', __( 'The media alt text update did not pass verification.', 'wp-control-mcp' ), array( 'status' => 500 ) ), 'verification_failed' );
		}

		$after = WPCMCP_Content_Checkpoint::media_state( $attachment_id );
		$request_id = WPCMCP_Audit::log( 'media-update-alt', 'update', 'media', $attachment_id, $before, $after, 'success', '', $checkpoint_id );
		return array( 'media_id' => $attachment_id, 'alt_text' => $verified_alt, 'modified_gmt' => (string) $after_post->post_modified_gmt, 'checkpoint_id' => (int) $checkpoint_id, 'audit_request_id' => $request_id, 'applied' => true, 'verification' => 'verified' );
	}

	public static function list_missing_alt_input_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'page'     => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
				'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50 ),
			),
			'additionalProperties' => false,
		);
	}

	public static function list_missing_alt_output_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'items'    => array( 'type' => 'array', 'items' => self::media_summary_schema() ),
				'page'     => array( 'type' => 'integer' ),
				'per_page' => array( 'type' => 'integer' ),
				'has_more' => array( 'type' => 'boolean' ),
			),
			'required' => array( 'items', 'page', 'per_page', 'has_more' ),
			'additionalProperties' => false,
		);
	}

	public static function update_alt_input_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'media_id'              => array( 'type' => 'integer', 'minimum' => 1 ),
				'alt_text'              => array( 'type' => 'string' ),
				'confirm'               => array( 'type' => 'boolean' ),
				'expected_modified_gmt' => array( 'type' => 'string', 'minLength' => 1 ),
			),
			'required' => array( 'media_id', 'alt_text', 'confirm', 'expected_modified_gmt' ),
			'additionalProperties' => false,
		);
	}

	public static function update_alt_output_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'media_id'        => array( 'type' => 'integer' ),
				'alt_text'        => array( 'type' => 'string' ),
				'modified_gmt'    => array( 'type' => 'string' ),
				'checkpoint_id'   => array( 'type' => 'integer' ),
				'audit_request_id'=> array( 'type' => 'string' ),
				'applied'         => array( 'type' => 'boolean' ),
				'verification'    => array( 'type' => 'string' ),
			),
			'required' => array( 'media_id', 'alt_text', 'modified_gmt', 'checkpoint_id', 'audit_request_id', 'applied', 'verification' ),
			'additionalProperties' => false,
		);
	}

	private static function media_summary_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'id'           => array( 'type' => 'integer' ),
				'title'        => array( 'type' => 'string' ),
				'alt_text'     => array( 'type' => 'string' ),
				'mime_type'    => array( 'type' => 'string' ),
				'source_url'   => array( 'type' => 'string' ),
				'modified_gmt' => array( 'type' => 'string' ),
			),
			'required' => array( 'id', 'title', 'alt_text', 'mime_type', 'source_url', 'modified_gmt' ),
			'additionalProperties' => false,
		);
	}

	private static function rollback_failed_update( $attachment_id, $checkpoint_id, $before, $cause, $reason ) {
		$rollback  = WPCMCP_Content_Checkpoint::restore( $checkpoint_id, 'media', $attachment_id );
		$after     = WPCMCP_Content_Checkpoint::media_state( $attachment_id );
		$error     = is_wp_error( $cause ) ? $cause->get_error_code() : $reason;
		$log_status = is_wp_error( $rollback ) ? 'failed' : 'rolled_back';
		$request_id = WPCMCP_Audit::log( 'media-update-alt', 'update', 'media', $attachment_id, $before, $after, $log_status, $error, $checkpoint_id );
		$message = is_wp_error( $cause ) ? $cause->get_error_message() : __( 'The media alt text update could not be completed.', 'wp-control-mcp' );
		if ( is_wp_error( $rollback ) ) {
			$message .= ' ' . __( 'The checkpoint rollback also failed.', 'wp-control-mcp' );
		}
		return new WP_Error( 'wpcmcp_media_alt_update_failed', $message, array( 'status' => 500, 'checkpoint_id' => (int) $checkpoint_id, 'audit_request_id' => $request_id ) );
	}
}
