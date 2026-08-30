<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Snapshots {
	private static $tracked_meta = array(
		'_elementor_data',
		'_elementor_page_settings',
		'_elementor_edit_mode',
		'_wp_page_template',
	);

	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'wpcmcp_snapshots';
	}

	public static function create_post_snapshot( $post_id, $reason ) {
		global $wpdb;
		$post_id = absint( $post_id );
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'wpcmcp_post_not_found', __( 'Post not found.', 'wp-control-mcp' ) );
		}

		$meta = array();
		foreach ( self::$tracked_meta as $key ) {
			$exists       = metadata_exists( 'post', $post_id, $key );
			$meta[ $key ] = array(
				'exists' => $exists,
				'value'  => $exists ? get_post_meta( $post_id, $key, true ) : null,
			);
		}

		$payload = array(
			'post' => array(
				'ID'           => $post_id,
				'post_title'   => $post->post_title,
				'post_content' => $post->post_content,
				'post_excerpt' => $post->post_excerpt,
				'post_status'  => $post->post_status,
				'post_name'    => $post->post_name,
				'post_parent'  => (int) $post->post_parent,
				'menu_order'   => (int) $post->menu_order,
			),
			'meta' => $meta,
		);

		$json     = wp_json_encode( $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		$checksum = hash( 'sha256', $json );

		$ok = $wpdb->insert(
			self::table_name(),
			array(
				'object_type'    => 'post',
				'object_id'      => $post_id,
				'object_subtype' => sanitize_key( $post->post_type ),
				'payload'        => $json,
				'checksum'       => $checksum,
				'user_id'        => get_current_user_id(),
				'reason'         => substr( sanitize_text_field( $reason ), 0, 191 ),
				'created_at'     => current_time( 'mysql', true ),
			),
			array( '%s', '%d', '%s', '%s', '%s', '%d', '%s', '%s' )
		);

		if ( false === $ok ) {
			return new WP_Error( 'wpcmcp_snapshot_failed', __( 'Could not create a safety snapshot.', 'wp-control-mcp' ) );
		}

		return absint( $wpdb->insert_id );
	}

	public static function restore( $snapshot_id ) {
		global $wpdb;
		$snapshot_id = absint( $snapshot_id );
		$row         = $wpdb->get_row(
			$wpdb->prepare( 'SELECT * FROM ' . self::table_name() . ' WHERE id = %d', $snapshot_id ),
			ARRAY_A
		);

		if ( ! $row ) {
			return new WP_Error( 'wpcmcp_snapshot_not_found', __( 'Snapshot not found.', 'wp-control-mcp' ) );
		}
		if ( 'post' !== $row['object_type'] ) {
			return new WP_Error( 'wpcmcp_snapshot_type_unsupported', __( 'Unsupported snapshot type.', 'wp-control-mcp' ) );
		}

		$post_id = absint( $row['object_id'] );
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot edit this content.', 'wp-control-mcp' ) );
		}

		$payload = json_decode( $row['payload'], true );
		if ( ! is_array( $payload ) || empty( $payload['post'] ) ) {
			return new WP_Error( 'wpcmcp_snapshot_corrupt', __( 'Snapshot payload is invalid.', 'wp-control-mcp' ) );
		}
		if ( hash( 'sha256', $row['payload'] ) !== $row['checksum'] ) {
			return new WP_Error( 'wpcmcp_snapshot_checksum_failed', __( 'Snapshot checksum validation failed.', 'wp-control-mcp' ) );
		}

		$pre_restore_snapshot = self::create_post_snapshot( $post_id, 'pre-restore snapshot ' . $snapshot_id );
		if ( is_wp_error( $pre_restore_snapshot ) ) {
			return $pre_restore_snapshot;
		}

		$post_data       = $payload['post'];
		$post_data['ID'] = $post_id;
		$result          = wp_update_post( wp_slash( $post_data ), true );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! empty( $payload['meta'] ) && is_array( $payload['meta'] ) ) {
			foreach ( self::$tracked_meta as $key ) {
				if ( ! isset( $payload['meta'][ $key ] ) ) {
					continue;
				}
				$item = $payload['meta'][ $key ];
				if ( ! empty( $item['exists'] ) ) {
					update_post_meta( $post_id, $key, wp_slash( $item['value'] ) );
				} else {
					delete_post_meta( $post_id, $key );
				}
			}
		}

		clean_post_cache( $post_id );
		WPCMCP_Elementor::clear_cache();

		return array(
			'restored'             => true,
			'post_id'              => $post_id,
			'snapshot_id'          => $snapshot_id,
			'pre_restore_snapshot' => $pre_restore_snapshot,
		);
	}

	public static function list_for_post( $post_id, $limit ) {
		global $wpdb;
		$post_id = absint( $post_id );
		$limit   = max( 1, min( 50, absint( $limit ) ) );
		return $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, object_type, object_id, object_subtype, checksum, user_id, reason, created_at FROM ' . self::table_name() . ' WHERE object_type = %s AND object_id = %d ORDER BY id DESC LIMIT %d',
				'post',
				$post_id,
				$limit
			),
			ARRAY_A
		);
	}
}
