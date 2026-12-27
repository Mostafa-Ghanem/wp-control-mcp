<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Content_Checkpoint {
	const POST_TYPE = 'wpcmcp_content_cp';

	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array( 'name' => __( 'MCP Content Checkpoints', 'wp-control-mcp' ) ),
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

	public static function create( $resource_type, $resource_id, $ability_name, $state ) {
		$resource_type = sanitize_key( (string) $resource_type );
		$resource_id   = absint( $resource_id );
		if ( ! in_array( $resource_type, array( 'media', 'page' ), true ) || ! $resource_id || ! is_array( $state ) ) {
			return new WP_Error( 'wpcmcp_content_checkpoint_invalid', __( 'Content checkpoint input is invalid.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}

		$post_id = wp_insert_post(
			array(
				'post_type'   => self::POST_TYPE,
				'post_status' => 'private',
				'post_title'  => sprintf( 'MCP %s checkpoint %d', strtoupper( $resource_type ), $resource_id ),
				'post_author' => get_current_user_id(),
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		$payload = array(
			'version'       => 1,
			'resource_type' => $resource_type,
			'resource_id'   => $resource_id,
			'ability_name'  => sanitize_text_field( (string) $ability_name ),
			'created_at'    => gmdate( 'c' ),
			'state'         => $state,
		);
		$encoded = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( ! is_string( $encoded ) || '' === $encoded ) {
			wp_delete_post( $post_id, true );
			return new WP_Error( 'wpcmcp_content_checkpoint_encode_failed', __( 'Content checkpoint data could not be encoded.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		update_post_meta( $post_id, '_wpcmcp_content_resource_type', $resource_type );
		update_post_meta( $post_id, '_wpcmcp_content_resource_id', $resource_id );
		update_post_meta( $post_id, '_wpcmcp_content_snapshot', wp_slash( $encoded ) );
		if ( $resource_type !== get_post_meta( $post_id, '_wpcmcp_content_resource_type', true ) || $resource_id !== (int) get_post_meta( $post_id, '_wpcmcp_content_resource_id', true ) || $encoded !== get_post_meta( $post_id, '_wpcmcp_content_snapshot', true ) ) {
			wp_delete_post( $post_id, true );
			return new WP_Error( 'wpcmcp_content_checkpoint_save_failed', __( 'Content checkpoint data could not be saved and verified.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}

		return (int) $post_id;
	}

	public static function restore( $checkpoint_id, $resource_type, $resource_id ) {
		$resource_type = sanitize_key( (string) $resource_type );
		$resource_id   = absint( $resource_id );
		$payload = self::load( $checkpoint_id, $resource_type, $resource_id );
		if ( is_wp_error( $payload ) ) {
			return $payload;
		}

		if ( 'media' === $resource_type ) {
			return self::restore_media( $resource_id, $payload['state'] );
		}
		return self::restore_page( $resource_id, $payload['state'] );
	}

	public static function media_state( $attachment_id ) {
		return array(
			'alt_text_exists' => metadata_exists( 'post', $attachment_id, '_wp_attachment_image_alt' ),
			'alt_text'        => (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'modified_gmt'    => (string) get_post_field( 'post_modified_gmt', $attachment_id ),
		);
	}

	public static function page_state( $page ) {
		return array(
			'status'                    => (string) $page->post_status,
			'modified_gmt'              => (string) $page->post_modified_gmt,
			'trash_meta_status_exists'  => metadata_exists( 'post', $page->ID, '_wp_trash_meta_status' ),
			'trash_meta_status'         => get_post_meta( $page->ID, '_wp_trash_meta_status', true ),
			'trash_meta_time_exists'    => metadata_exists( 'post', $page->ID, '_wp_trash_meta_time' ),
			'trash_meta_time'           => get_post_meta( $page->ID, '_wp_trash_meta_time', true ),
		);
	}

	private static function load( $checkpoint_id, $resource_type, $resource_id ) {
		$checkpoint_id = absint( $checkpoint_id );
		$resource_id   = absint( $resource_id );
		$post          = $checkpoint_id ? get_post( $checkpoint_id ) : null;
		if ( ! $post || self::POST_TYPE !== $post->post_type || 'private' !== $post->post_status ) {
			return new WP_Error( 'wpcmcp_content_checkpoint_missing', __( 'Content checkpoint not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( sanitize_key( (string) $resource_type ) !== get_post_meta( $checkpoint_id, '_wpcmcp_content_resource_type', true ) || $resource_id !== (int) get_post_meta( $checkpoint_id, '_wpcmcp_content_resource_id', true ) ) {
			return new WP_Error( 'wpcmcp_content_checkpoint_mismatch', __( 'Content checkpoint resource mismatch.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}

		$raw     = get_post_meta( $checkpoint_id, '_wpcmcp_content_snapshot', true );
		$payload = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $payload ) || empty( $payload['state'] ) || ! is_array( $payload['state'] ) ) {
			return new WP_Error( 'wpcmcp_content_checkpoint_corrupt', __( 'Content checkpoint verification failed.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		return $payload;
	}

	private static function restore_media( $attachment_id, $state ) {
		$attachment = get_post( $attachment_id );
		if ( ! $attachment || 'attachment' !== $attachment->post_type || ! array_key_exists( 'alt_text', $state ) ) {
			return new WP_Error( 'wpcmcp_content_checkpoint_target_missing', __( 'The media item for this checkpoint is unavailable.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}

		$alt_text_exists = ! empty( $state['alt_text_exists'] );
		if ( $alt_text_exists ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( (string) $state['alt_text'] ) );
		} else {
			delete_post_meta( $attachment_id, '_wp_attachment_image_alt' );
		}
		if ( metadata_exists( 'post', $attachment_id, '_wp_attachment_image_alt' ) !== $alt_text_exists || (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) !== (string) $state['alt_text'] ) {
			return new WP_Error( 'wpcmcp_content_checkpoint_restore_failed', __( 'The media alt text checkpoint could not be restored.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		$touch = self::touch_post( $attachment_id );
		if ( is_wp_error( $touch ) ) {
			return $touch;
		}
		if ( ! $touch ) {
			return new WP_Error( 'wpcmcp_content_checkpoint_restore_failed', __( 'The media item timestamp could not be restored.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		if ( metadata_exists( 'post', $attachment_id, '_wp_attachment_image_alt' ) !== $alt_text_exists || (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) !== (string) $state['alt_text'] ) {
			return new WP_Error( 'wpcmcp_content_checkpoint_restore_failed', __( 'The media alt text checkpoint could not be verified.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		return true;
	}

	private static function restore_page( $page_id, $state ) {
		$page = get_post( $page_id );
		if ( ! $page || 'page' !== $page->post_type || empty( $state['status'] ) ) {
			return new WP_Error( 'wpcmcp_content_checkpoint_target_missing', __( 'The page for this checkpoint is unavailable.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}

		$previous_status = (string) $state['status'];
		if ( 'trash' === $previous_status && 'trash' !== $page->post_status ) {
			if ( ! self::trash_is_enabled() ) {
				return new WP_Error( 'wpcmcp_content_checkpoint_restore_unsafe', __( 'The page checkpoint cannot be restored while the WordPress Trash is disabled.', 'wp-control-mcp' ), array( 'status' => 409 ) );
			}
			$trashed = wp_trash_post( $page_id );
			if ( ! $trashed || is_wp_error( $trashed ) ) {
				return new WP_Error( 'wpcmcp_content_checkpoint_restore_failed', __( 'The page could not be returned to its checkpoint status.', 'wp-control-mcp' ), array( 'status' => 500 ) );
			}
		} elseif ( 'trash' !== $previous_status && 'trash' === $page->post_status ) {
			$untrashed = wp_untrash_post( $page_id );
			if ( ! $untrashed || is_wp_error( $untrashed ) ) {
				return new WP_Error( 'wpcmcp_content_checkpoint_restore_failed', __( 'The page could not be restored before checkpoint rollback.', 'wp-control-mcp' ), array( 'status' => 500 ) );
			}
		}

		$page = get_post( $page_id );
		if ( ! $page || $previous_status !== $page->post_status ) {
			$updated = wp_update_post( array( 'ID' => $page_id, 'post_status' => $previous_status ), true );
			if ( is_wp_error( $updated ) || ! $updated ) {
				return is_wp_error( $updated ) ? $updated : new WP_Error( 'wpcmcp_content_checkpoint_restore_failed', __( 'The page checkpoint could not be restored.', 'wp-control-mcp' ), array( 'status' => 500 ) );
			}
		}

		if ( ! self::restore_meta( $page_id, '_wp_trash_meta_status', ! empty( $state['trash_meta_status_exists'] ), isset( $state['trash_meta_status'] ) ? $state['trash_meta_status'] : '' ) || ! self::restore_meta( $page_id, '_wp_trash_meta_time', ! empty( $state['trash_meta_time_exists'] ), isset( $state['trash_meta_time'] ) ? $state['trash_meta_time'] : '' ) ) {
			return new WP_Error( 'wpcmcp_content_checkpoint_restore_failed', __( 'The page Trash metadata checkpoint could not be restored.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		$page = get_post( $page_id );
		if ( ! $page || $previous_status !== $page->post_status ) {
			return new WP_Error( 'wpcmcp_content_checkpoint_restore_failed', __( 'The page checkpoint could not be verified.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		return true;
	}

	private static function restore_meta( $post_id, $key, $exists, $value ) {
		if ( $exists ) {
			update_post_meta( $post_id, $key, $value );
		} else {
			delete_post_meta( $post_id, $key );
		}
		if ( metadata_exists( 'post', $post_id, $key ) !== $exists ) {
			return false;
		}
		return ! $exists || get_post_meta( $post_id, $key, true ) === $value;
	}

	private static function touch_post( $post_id ) {
		return wp_update_post(
			array(
				'ID'                => $post_id,
				'post_modified'     => current_time( 'mysql' ),
				'post_modified_gmt' => current_time( 'mysql', true ),
			),
			true
		);
	}

	private static function trash_is_enabled() {
		return defined( 'EMPTY_TRASH_DAYS' ) && 0 !== (int) EMPTY_TRASH_DAYS;
	}
}
