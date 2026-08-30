<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Audit {
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . 'wpcmcp_audit';
	}

	public static function log( $ability, $action, $status, $args = array() ) {
		global $wpdb;
		$args = wp_parse_args(
			$args,
			array(
				'object_type' => '',
				'object_id'   => 0,
				'snapshot_id' => 0,
				'summary'     => '',
				'payload'     => null,
			)
		);

		$payload_hash = '';
		if ( null !== $args['payload'] ) {
			$payload_hash = hash( 'sha256', wp_json_encode( $args['payload'] ) );
		}

		$wpdb->insert(
			self::table_name(),
			array(
				'user_id'      => get_current_user_id(),
				'ability'      => sanitize_text_field( $ability ),
				'action'       => sanitize_text_field( $action ),
				'object_type'  => sanitize_key( $args['object_type'] ),
				'object_id'    => absint( $args['object_id'] ),
				'snapshot_id'  => absint( $args['snapshot_id'] ),
				'request_id'   => self::request_id(),
				'status'       => sanitize_key( $status ),
				'summary'      => sanitize_text_field( $args['summary'] ),
				'payload_hash' => $payload_hash,
				'created_at'   => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
		);

		return absint( $wpdb->insert_id );
	}

	public static function list_entries( $limit, $offset ) {
		global $wpdb;
		$limit  = max( 1, min( 100, absint( $limit ) ) );
		$offset = max( 0, absint( $offset ) );
		$table  = self::table_name();

		return $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, user_id, ability, action, object_type, object_id, snapshot_id, request_id, status, summary, payload_hash, created_at
				 FROM {$table} ORDER BY id DESC LIMIT %d OFFSET %d",
				$limit,
				$offset
			),
			ARRAY_A
		);
	}

	private static function request_id() {
		if ( isset( $_SERVER['HTTP_X_REQUEST_ID'] ) ) {
			return substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_REQUEST_ID'] ) ), 0, 64 );
		}
		return wp_generate_uuid4();
	}
}
