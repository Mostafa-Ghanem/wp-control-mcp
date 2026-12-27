<?php
/**
 * A01: read the audit log and the checkpoint records. Metadata only: a checkpoint's saved state, code, elements and
 * URLs are never copied to the output. Task: docs/tasks/A01.md
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Audit_Read {
	const CAPABILITY       = 'wpcmcp_view_audit';
	const DEFAULT_PER_PAGE = 20;
	const MAX_PER_PAGE     = 100;
	const MAX_PAGE         = 1000000;
	/* Posts read per query while scanning. Newest first, so a page usually stops the scan early. */
	const BATCH            = 100;
	/* Every checkpoint post type the plugin writes. Each writer's file is named in docs/abilities/audit-read.md. */
	const CHECKPOINT_TYPES = array( 'wpcmcp_state_cp', 'wpcmcp_content_cp', 'wpcmcp_code_cp', 'wpcmcp_checkpoint', 'wpcmcp_seo_ckpt', 'wpcmcp_redir_cp' );

	/* Loaded before the text domain may be used, so these definitions are not translated. */
	public static function abilities() {
		return array(
			array(
				'name'          => 'audit-list',
				'label'         => 'List Audit Entries',
				'description'   => 'Lists the audit log of guarded writes, newest first: the ability, operation, resource, status, error, time, actor and checkpoint_id of each write. Filter by ability, status, resource or a UTC date range. A broken entry is returned with corrupt true. Use page and per_page (at most 100) to page through.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'list_audit' ),
				'input_schema'  => self::audit_input(),
				'output_schema' => self::page_output( self::audit_item() ),
				'keywords'      => array( 'audit', 'log', 'history', 'changes', 'who', 'checkpoint' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'checkpoint-list',
				'label'         => 'List Checkpoints',
				'description'   => 'Lists the checkpoints that can undo guarded writes, newest first: type, resource, the ability that made each one, and when. Only metadata is returned, never saved content or code. Filter by type or resource. Use page and per_page (at most 100) to page through.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'list_checkpoints' ),
				'input_schema'  => self::checkpoint_input(),
				'output_schema' => self::page_output( self::checkpoint_item() ),
				'keywords'      => array( 'checkpoint', 'undo', 'rollback', 'restore', 'backup' ),
				'idempotent'    => true,
			),
		);
	}

	public static function list_audit( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$paging  = self::paging( $input );
		$from    = self::date_input( $input, 'date_from' );
		$to      = self::date_input( $input, 'date_to' );
		if ( false === $from || false === $to ) {
			return new WP_Error( 'wpcmcp_audit_date_invalid', __( 'Dates must be real calendar dates in YYYY-MM-DD form.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( null !== $from && null !== $to && $from > $to ) {
			return new WP_Error( 'wpcmcp_audit_date_range', __( 'date_from must not be later than date_to.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		$filters = array(
			'ability'       => self::text_filter( $input, 'ability', 'sanitize_text_field' ),
			'status'        => self::text_filter( $input, 'status', 'sanitize_key' ),
			'resource_type' => self::text_filter( $input, 'resource_type', 'sanitize_key' ),
			'resource_id'   => self::text_filter( $input, 'resource_id', 'sanitize_text_field' ),
			'date_from'     => $from,
			'date_to'       => $to,
		);
		$row = static function ( $post ) use ( $filters ) {
			return self::audit_row( $post, $filters );
		};
		return self::scan( array( WPCMCP_Audit::POST_TYPE ), $paging['page'], $paging['per_page'], $row );
	}

	public static function list_checkpoints( $input = array() ) {
		$input  = is_array( $input ) ? $input : array();
		$paging = self::paging( $input );
		$types  = self::CHECKPOINT_TYPES;
		if ( isset( $input['type'] ) ) {
			if ( ! in_array( $input['type'], self::CHECKPOINT_TYPES, true ) ) {
				return new WP_Error( 'wpcmcp_checkpoint_type_invalid', __( 'The checkpoint type is not one that this plugin writes.', 'wp-control-mcp' ), array( 'status' => 400 ) );
			}
			$types = array( (string) $input['type'] );
		}
		$filters = array(
			'resource_type' => self::text_filter( $input, 'resource_type', 'sanitize_key' ),
			'resource_id'   => self::text_filter( $input, 'resource_id', 'sanitize_text_field' ),
		);
		$row = static function ( $post ) use ( $filters ) {
			return self::checkpoint_row( $post, $filters );
		};
		return self::scan( $types, $paging['page'], $paging['per_page'], $row );
	}

	/* One audit entry as an output row, or null when it does not match the filters. A broken entry skips the filters that it
	 * cannot answer. Its post time is known, so the date range still applies. */
	private static function audit_row( $post, $filters ) {
		$data = self::decode_object( $post->post_content, array( 'id', 'timestamp', 'ability_name', 'status' ) );
		if ( null !== $data && 1 !== preg_match( '/\A\d{4}-\d{2}-\d{2}T/', (string) $data['timestamp'] ) ) {
			$data = null;
		}
		if ( null === $data ) {
			if ( ! self::in_date_range( self::iso_time( $post->post_date_gmt ), $filters ) ) {
				return null;
			}
			return array(
				'post_id'        => (int) $post->ID,
				'corrupt'        => true,
				'request_id'     => null,
				'timestamp'      => self::iso_time( $post->post_date_gmt ),
				'actor_user_id'  => null,
				'ability_name'   => null,
				'operation_type' => null,
				'resource_type'  => null,
				'resource_id'    => null,
				'before_hash'    => null,
				'after_hash'     => null,
				'status'         => null,
				'error'          => null,
				'checkpoint_id'  => null,
			);
		}
		$timestamp = self::text( $data, 'timestamp' );
		if ( ! self::audit_matches( $data, $timestamp, $filters ) ) {
			return null;
		}
		$checkpoint = isset( $data['checkpoint_id'] ) ? (int) $data['checkpoint_id'] : 0;
		return array(
			'post_id'        => (int) $post->ID,
			'corrupt'        => false,
			'request_id'     => self::text( $data, 'id' ),
			'timestamp'      => $timestamp,
			'actor_user_id'  => isset( $data['actor_user_id'] ) ? (int) $data['actor_user_id'] : null,
			'ability_name'   => self::text( $data, 'ability_name' ),
			'operation_type' => self::text( $data, 'operation_type' ),
			'resource_type'  => self::text( $data, 'resource_type' ),
			'resource_id'    => self::text( $data, 'resource_id' ),
			'before_hash'    => self::text( $data, 'before_hash' ),
			'after_hash'     => self::text( $data, 'after_hash' ),
			'status'         => self::text( $data, 'status' ),
			'error'          => self::error_code( self::text( $data, 'error' ) ),
			'checkpoint_id'  => $checkpoint > 0 ? $checkpoint : null,
		);
	}

	private static function audit_matches( $data, $timestamp, $filters ) {
		if ( null !== $filters['ability'] && $filters['ability'] !== self::text( $data, 'ability_name' ) ) {
			return false;
		}
		if ( null !== $filters['status'] && $filters['status'] !== self::text( $data, 'status' ) ) {
			return false;
		}
		if ( null !== $filters['resource_type'] && $filters['resource_type'] !== self::text( $data, 'resource_type' ) ) {
			return false;
		}
		if ( null !== $filters['resource_id'] && $filters['resource_id'] !== self::text( $data, 'resource_id' ) ) {
			return false;
		}
		return self::in_date_range( $timestamp, $filters );
	}

	/* The times are in UTC, so their first ten characters are the UTC day. */
	private static function in_date_range( $time, $filters ) {
		$day = substr( (string) $time, 0, 10 );
		return ( null === $filters['date_from'] || $day >= $filters['date_from'] ) && ( null === $filters['date_to'] || $day <= $filters['date_to'] );
	}

	/* Some abilities log the WordPress message, which can hold SQL or a server path. Only an error code is returned. */
	private static function error_code( $error ) {
		return null === $error || 1 === preg_match( '/\A[A-Za-z0-9_-]{0,100}\z/', $error ) ? $error : 'wpcmcp_error_text_withheld';
	}

	/* One checkpoint as metadata, or null when it does not match the filters. A broken record skips only the filters that
	 * it cannot answer. */
	private static function checkpoint_row( $post, $filters ) {
		$type = (string) $post->post_type;
		$row  = array(
			'checkpoint_id' => (int) $post->ID,
			'type'          => $type,
			'corrupt'       => false,
			'resource_type' => null,
			'resource_id'   => null,
			'ability_name'  => null,
			'created_at'    => self::iso_time( $post->post_date_gmt ),
		);
		if ( 'wpcmcp_code_cp' === $type ) {
			// Code checkpoints keep their resource in post meta. Their code is in post_content and is never read.
			$row['resource_type'] = self::meta_text( $post->ID, '_wpcmcp_resource_type' );
			$row['resource_id']   = self::meta_text( $post->ID, '_wpcmcp_resource_id' );
			$row['corrupt']       = null === $row['resource_type'] || null === $row['resource_id'] || null === self::meta_text( $post->ID, '_wpcmcp_sha256' );
		} else {
			$data = self::decode_object( get_post_meta( $post->ID, self::payload_key( $type ), true ), self::required_keys( $type ) );
			if ( null === $data || ! self::has_saved_data( $type, $data ) ) {
				$row['corrupt'] = true;
				// These types only ever hold one kind of resource.
				$fixed                = array( 'wpcmcp_checkpoint' => 'page', 'wpcmcp_seo_ckpt' => 'page', 'wpcmcp_redir_cp' => 'redirect' );
				$row['resource_type'] = isset( $fixed[ $type ] ) ? $fixed[ $type ] : null;
			} else {
				list( $row['resource_type'], $row['resource_id'], $row['ability_name'] ) = self::payload_fields( $type, $data );
			}
		}
		foreach ( array( 'resource_type', 'resource_id' ) as $key ) {
			if ( null !== $filters[ $key ] && $filters[ $key ] !== $row[ $key ] && ! ( $row['corrupt'] && null === $row[ $key ] ) ) {
				return null;
			}
		}
		if ( class_exists( 'WPCMCP_Checkpoint_Info' ) ) {
			$info                         = WPCMCP_Checkpoint_Info::describe( (int) $post->ID );
			$row['restore_resource_type'] = $info['resource_type'];
			$row['restorable']            = $info['restorable'];
		} else {
			$row['restore_resource_type'] = self::fallback_restore_type( $type, $row );
			$row['restorable']            = false;
		}
		return $row;
	}

	private static function fallback_restore_type( $type, $row ) {
		if ( ! empty( $row['corrupt'] ) ) {
			return null;
		}
		if ( 'wpcmcp_checkpoint' === $type ) {
			return 'elementor';
		}
		if ( 'wpcmcp_seo_ckpt' === $type ) {
			return 'seo';
		}
		return $row['resource_type'];
	}

	/* The meta key that holds the JSON payload of each checkpoint type. Code checkpoints have no payload. */
	private static function payload_key( $type ) {
		if ( 'wpcmcp_state_cp' === $type ) {
			return '_wpcmcp_state';
		}
		if ( 'wpcmcp_content_cp' === $type ) {
			return '_wpcmcp_content_snapshot';
		}
		return '_wpcmcp_snapshot';
	}

	/* The keys that each checkpoint writer always sets. A payload without them is not a usable record. */
	private static function required_keys( $type ) {
		switch ( $type ) {
			case 'wpcmcp_state_cp':
				return array( 'created_at', 'resource_type', 'resource_id', 'ability' );
			case 'wpcmcp_content_cp':
				return array( 'created_at', 'resource_type', 'resource_id', 'ability_name' );
			case 'wpcmcp_checkpoint':
				return array( 'created_at', 'page_id', 'ability_name' );
			case 'wpcmcp_seo_ckpt':
				return array( 'created_at', 'page_id' );
			case 'wpcmcp_redir_cp':
				return array( 'created_at', 'ability_name' );
		}
		return array();
	}

	/* Whether the part that a restore needs is there. It is checked for presence and never copied out. */
	private static function has_saved_data( $type, $data ) {
		if ( 'wpcmcp_redir_cp' === $type ) {
			return isset( $data['proposed_url'] );
		}
		$keys = array( 'wpcmcp_checkpoint' => 'elements', 'wpcmcp_seo_ckpt' => 'values' );
		$key  = isset( $keys[ $type ] ) ? $keys[ $type ] : 'state';
		return isset( $data[ $key ] ) && is_array( $data[ $key ] );
	}

	/* array( resource_type, resource_id, ability_name ) from a decoded payload. Only these keys are copied out. */
	private static function payload_fields( $type, $data ) {
		switch ( $type ) {
			case 'wpcmcp_state_cp':
				return array( self::text( $data, 'resource_type' ), self::text( $data, 'resource_id' ), self::text( $data, 'ability' ) );
			case 'wpcmcp_content_cp':
				return array( self::text( $data, 'resource_type' ), self::text( $data, 'resource_id' ), self::text( $data, 'ability_name' ) );
			case 'wpcmcp_checkpoint':
				// Elementor page checkpoint.
				return array( 'page', self::text( $data, 'page_id' ), self::text( $data, 'ability_name' ) );
			case 'wpcmcp_seo_ckpt':
				// The SEO checkpoint does not store the ability that made it.
				return array( 'page', self::text( $data, 'page_id' ), null );
			case 'wpcmcp_redir_cp':
				// The redirect checkpoint is taken before the redirect exists, so it has no resource ID.
				return array( 'redirect', null, self::text( $data, 'ability_name' ) );
		}
		return array( null, null, null );
	}

	/*
	 * Walks the posts of the given types, newest first, and keeps the rows that $row returns. Stops once the page
	 * and one more row are known, so has_more needs no full count.
	 * A checkpoint can be large, so its meta is read for one row at a time and released after it.
	 */
	private static function scan( $post_types, $page, $per_page, $row ) {
		$skip  = ( $page - 1 ) * $per_page;
		$need  = $skip + $per_page + 1;
		$found = 0;
		$items = array();
		for ( $paged = 1; $found < $need; $paged++ ) {
			$posts = get_posts(
				array(
					'post_type'      => $post_types,
					'post_status'    => 'private',
					'posts_per_page' => self::BATCH,
					'paged'          => $paged,
					'orderby'        => 'ID',
					'order'          => 'DESC',
					'cache_results'  => false,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			foreach ( $posts as $post ) {
				$item = $row( $post );
				wp_cache_delete( $post->ID, 'post_meta' );
				wp_cache_delete( $post->ID, 'posts' );
				if ( null === $item ) {
					continue;
				}
				$found++;
				if ( $found >= $need ) {
					break;
				}
				if ( $found > $skip ) {
					$items[] = $item;
				}
			}
			if ( count( $posts ) < self::BATCH ) {
				break;
			}
		}
		return array(
			'items'    => $items,
			'page'     => $page,
			'per_page' => $per_page,
			'has_more' => $found >= $need,
		);
	}

	/* The decoded JSON object, or null when the text is not valid JSON, is not an object, or lacks a required value. */
	private static function decode_object( $raw, $required ) {
		$data = is_string( $raw ) ? json_decode( $raw, true ) : null;
		if ( ! is_array( $data ) || array() === $data || isset( $data[0] ) ) {
			return null;
		}
		foreach ( $required as $key ) {
			if ( null === self::text( $data, $key ) ) {
				return null;
			}
		}
		return $data;
	}

	/* A scalar from the decoded array as a string, or null when it is missing or not a scalar. */
	private static function text( $data, $key ) {
		return isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? (string) $data[ $key ] : null;
	}

	private static function meta_text( $post_id, $key ) {
		$value = get_post_meta( $post_id, $key, true );
		return is_string( $value ) && '' !== $value ? $value : null;
	}

	private static function text_filter( $input, $key, $sanitize ) {
		return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? call_user_func( $sanitize, (string) $input[ $key ] ) : null;
	}

	/* null when the key is absent, the date when it is a real calendar date, false when it is not. */
	private static function date_input( $input, $key ) {
		if ( ! isset( $input[ $key ] ) ) {
			return null;
		}
		$value = (string) $input[ $key ];
		if ( ! preg_match( '/\A(\d{4})-(\d{2})-(\d{2})\z/', $value, $parts ) || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
			return false;
		}
		return $value;
	}

	/* An ISO 8601 UTC time from a GMT datetime such as 2026-03-01 10:00:00, or null. */
	private static function iso_time( $gmt ) {
		$time = is_string( $gmt ) && '' !== $gmt ? strtotime( $gmt . ' UTC' ) : false;
		return false === $time ? null : gmdate( 'c', $time );
	}

	private static function paging( $input ) {
		$page     = isset( $input['page'] ) ? (int) $input['page'] : 1;
		$per_page = isset( $input['per_page'] ) ? (int) $input['per_page'] : self::DEFAULT_PER_PAGE;
		return array(
			'page'     => max( 1, min( self::MAX_PAGE, $page ) ),
			'per_page' => max( 1, min( self::MAX_PER_PAGE, $per_page ) ),
		);
	}

	private static function paging_properties() {
		return array(
			'page'     => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PAGE, 'default' => 1, 'description' => 'Page number, from 1.' ),
			'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PER_PAGE, 'default' => self::DEFAULT_PER_PAGE, 'description' => 'Entries per page, from 1 to 100.' ),
		);
	}

	private static function audit_input() {
		return array(
			'type'                 => 'object',
			'properties'           => self::paging_properties() + array(
				'ability'       => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 100, 'description' => 'Ability name as the log stores it, without the prefix, e.g. menu-item-save.' ),
				'status'        => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 40, 'description' => 'Exact status, e.g. success, failed, rolled_back.' ),
				'resource_type' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 40, 'description' => 'Resource type, e.g. page, menu, media.' ),
				'resource_id'   => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 191, 'description' => 'Resource ID as text.' ),
				'date_from'     => self::date_property( 'First UTC day to include, YYYY-MM-DD.' ),
				'date_to'       => self::date_property( 'Last UTC day to include, YYYY-MM-DD.' ),
			),
			'additionalProperties' => false,
		);
	}

	private static function checkpoint_input() {
		return array(
			'type'                 => 'object',
			'properties'           => self::paging_properties() + array(
				'type'          => array( 'type' => 'string', 'enum' => self::CHECKPOINT_TYPES, 'description' => 'Checkpoint type, as the post type name.' ),
				'resource_type' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 40, 'description' => 'Resource type, e.g. page, plugin, redirect.' ),
				'resource_id'   => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 191, 'description' => 'Resource ID as text.' ),
			),
			'additionalProperties' => false,
		);
	}

	private static function date_property( $description ) {
		return array( 'type' => 'string', 'minLength' => 10, 'maxLength' => 10, 'description' => $description );
	}

	private static function page_output( $item_schema ) {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'items'    => array( 'type' => 'array', 'items' => $item_schema ),
				'page'     => array( 'type' => 'integer' ),
				'per_page' => array( 'type' => 'integer' ),
				'has_more' => array( 'type' => 'boolean' ),
			),
			'required'             => array( 'items', 'page', 'per_page', 'has_more' ),
			'additionalProperties' => false,
		);
	}

	private static function audit_item() {
		return self::object_schema(
			array(
				'post_id'        => array( 'type' => 'integer' ),
				'corrupt'        => array( 'type' => 'boolean' ),
				'request_id'     => self::nullable( 'string' ),
				'timestamp'      => self::nullable( 'string' ),
				'actor_user_id'  => self::nullable( 'integer' ),
				'ability_name'   => self::nullable( 'string' ),
				'operation_type' => self::nullable( 'string' ),
				'resource_type'  => self::nullable( 'string' ),
				'resource_id'    => self::nullable( 'string' ),
				'before_hash'    => self::nullable( 'string' ),
				'after_hash'     => self::nullable( 'string' ),
				'status'         => self::nullable( 'string' ),
				'error'          => self::nullable( 'string' ),
				'checkpoint_id'  => self::nullable( 'integer' ),
			)
		);
	}

	private static function checkpoint_item() {
		return self::object_schema(
			array(
				'checkpoint_id'         => array( 'type' => 'integer' ),
				'type'                  => array( 'type' => 'string' ),
				'corrupt'               => array( 'type' => 'boolean' ),
				'resource_type'         => self::nullable( 'string' ),
				'resource_id'           => self::nullable( 'string' ),
				'ability_name'          => self::nullable( 'string' ),
				'created_at'            => self::nullable( 'string' ),
				'restore_resource_type' => self::nullable( 'string' ),
				'restorable'            => array( 'type' => 'boolean' ),
			)
		);
	}

	private static function object_schema( $properties ) {
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => array_keys( $properties ),
			'additionalProperties' => false,
		);
	}

	private static function nullable( $type ) {
		return array( 'type' => array( $type, 'null' ) );
	}
}
