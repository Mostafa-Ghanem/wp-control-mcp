<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Audit {
	const POST_TYPE = 'wpcmcp_audit';

	public static function register_post_type() {
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array( 'name' => __( 'MCP Audit Entries', 'wp-control-mcp' ) ),
				'public'              => false,
				'publicly_queryable'  => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'supports'            => array( 'title', 'editor' ),
				// Nobody holds these capabilities. With 'post', XML-RPC would serve and edit the records for any editor.
				'capability_type'     => 'wpcmcp_record',
				'map_meta_cap'        => true,
			)
		);
	}

	public static function log( $ability_name, $operation_type, $resource_type, $resource_id, $before, $after, $status, $error = '', $checkpoint_id = 0 ) {
		$request_id = wp_generate_uuid4();
		$entry      = array(
			'id'             => $request_id,
			'timestamp'      => gmdate( 'c' ),
			'actor_user_id'  => get_current_user_id(),
			'ability_name'   => sanitize_text_field( (string) $ability_name ),
			'operation_type' => sanitize_key( (string) $operation_type ),
			'resource_type'  => sanitize_key( (string) $resource_type ),
			'resource_id'    => sanitize_text_field( (string) $resource_id ),
			'before_hash'    => self::hash_state( $before ),
			'after_hash'     => self::hash_state( $after ),
			'status'         => sanitize_key( (string) $status ),
			'error'          => sanitize_text_field( (string) $error ),
			'checkpoint_id'  => absint( $checkpoint_id ),
		);

		$post_id = wp_insert_post(
			array(
				'post_type'    => self::POST_TYPE,
				'post_status'  => 'private',
				'post_title'   => sprintf( '%s %s %s', strtoupper( $entry['operation_type'] ), $entry['resource_type'], $entry['resource_id'] ),
				'post_content' => wp_slash( wp_json_encode( $entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ),
				'post_author'  => get_current_user_id(),
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			error_log( 'Grenada WP Control audit write failed: ' . $post_id->get_error_message() );
		}

		return $request_id;
	}

	private static function hash_state( $value ) {
		if ( null === $value || array() === $value || '' === $value ) {
			return '';
		}
		return hash( 'sha256', wp_json_encode( $value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
	}
}
