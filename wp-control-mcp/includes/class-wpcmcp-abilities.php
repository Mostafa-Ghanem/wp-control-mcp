<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Abilities {
	const CATEGORY = 'wp-control';

	public static function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}
		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'WP Control', 'wp-control-mcp' ),
				'description' => __( 'Secure site management, auditing, snapshots and Elementor controls.', 'wp-control-mcp' ),
			)
		);
	}

	public static function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		self::register( 'wp-control/health-check', 'Health Check', 'Inspect WordPress, MCP Adapter, Elementor and runtime readiness.', array(), array( __CLASS__, 'health_check' ), 'manage_options', true, true );
		self::register( 'wp-control/list-content', 'List Content', 'List editable WordPress content with IDs, titles, statuses and modification timestamps.', self::schema_list_content(), array( __CLASS__, 'list_content' ), 'edit_posts', true, true );
		self::register( 'wp-control/get-content', 'Get Content', 'Read a WordPress post or page including raw editable content.', self::schema_post_id(), array( __CLASS__, 'get_content' ), 'edit_posts', true, true );
		self::register( 'wp-control/update-content', 'Update Content', 'Safely update selected post fields after creating an automatic rollback snapshot.', self::schema_update_content(), array( __CLASS__, 'update_content' ), 'edit_posts', false, false );
		self::register( 'wp-control/get-elementor-tree', 'Get Elementor Tree', 'Read Elementor JSON document data and checksum for safe targeted edits.', self::schema_post_id(), array( __CLASS__, 'get_elementor_tree' ), 'edit_posts', true, true );
		self::register( 'wp-control/update-elementor-settings', 'Update Elementor Element Settings', 'Update settings on one Elementor element by ID with automatic snapshot and checksum conflict protection.', self::schema_update_elementor(), array( __CLASS__, 'update_elementor_settings' ), 'edit_posts', false, false );
		self::register( 'wp-control/list-snapshots', 'List Snapshots', 'List safety snapshots for a WordPress post or page.', self::schema_list_snapshots(), array( __CLASS__, 'list_snapshots' ), 'edit_posts', true, true );
		self::register( 'wp-control/restore-snapshot', 'Restore Snapshot', 'Restore a previous safety snapshot while creating a pre-restore snapshot first.', self::schema_restore_snapshot(), array( __CLASS__, 'restore_snapshot' ), 'edit_posts', false, false );
		self::register( 'wp-control/list-audit-log', 'List Audit Log', 'Read recent WP Control MCP audit events.', self::schema_audit(), array( __CLASS__, 'list_audit' ), 'manage_options', true, true );
	}

	private static function register( $name, $label, $description, $input_schema, $callback, $capability, $readonly, $idempotent ) {
		$args = array(
			'label'               => __( $label, 'wp-control-mcp' ),
			'description'         => __( $description, 'wp-control-mcp' ),
			'category'            => self::CATEGORY,
			'input_schema'        => self::object_schema( $input_schema ),
			'output_schema'       => array( 'type' => 'object', 'additionalProperties' => true ),
			'execute_callback'    => $callback,
			'permission_callback' => function () use ( $capability ) {
				return current_user_can( $capability );
			},
			'meta'                => array(
				'mcp'         => array( 'public' => true ),
				'annotations' => array(
					'readonly'    => (bool) $readonly,
					'destructive' => ! $readonly,
					'idempotent'  => (bool) $idempotent,
				),
			),
		);
		wp_register_ability( $name, $args );
	}

	public static function health_check() {
		return self::health_data();
	}

	public static function health_data() {
		global $wpdb;
		return array(
			'plugin_version'       => WPCMCP_VERSION,
			'wordpress_version'    => get_bloginfo( 'version' ),
			'php_version'          => PHP_VERSION,
			'database_version'     => $wpdb->db_version(),
			'https'                => is_ssl(),
			'rest_url'             => rest_url(),
			'mcp_endpoint'         => rest_url( 'wp-control-mcp/mcp' ),
			'mcp_default_endpoint' => rest_url( 'mcp/mcp-adapter-default-server' ),
			'mcp_adapter_loaded'   => class_exists( '\\WP\\MCP\\Core\\McpAdapter' ),
			'abilities_available'  => function_exists( 'wp_register_ability' ),
			'elementor_active'     => WPCMCP_Elementor::is_active(),
			'api_token'            => WPCMCP_Auth::token_info(),
			'permalink_structure'  => get_option( 'permalink_structure' ),
			'wp_debug'             => defined( 'WP_DEBUG' ) && WP_DEBUG,
			'disable_wp_cron'      => defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON,
			'memory_limit'         => ini_get( 'memory_limit' ),
			'max_execution_time'   => ini_get( 'max_execution_time' ),
		);
	}

	public static function list_content( $input ) {
		$post_type = isset( $input['post_type'] ) ? sanitize_key( $input['post_type'] ) : 'page';
		$limit     = isset( $input['limit'] ) ? max( 1, min( 100, absint( $input['limit'] ) ) ) : 20;
		$search    = isset( $input['search'] ) ? sanitize_text_field( $input['search'] ) : '';
		$type_obj  = get_post_type_object( $post_type );
		if ( ! $type_obj || ! current_user_can( $type_obj->cap->edit_posts ) ) {
			return new WP_Error( 'wpcmcp_forbidden_post_type', __( 'You cannot access this post type.', 'wp-control-mcp' ) );
		}

		$query = new WP_Query(
			array(
				'post_type'      => $post_type,
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => $limit,
				's'              => $search,
				'orderby'        => 'modified',
				'order'          => 'DESC',
				'no_found_rows'  => false,
			)
		);
		$items = array();
		foreach ( $query->posts as $post ) {
			if ( ! current_user_can( 'edit_post', $post->ID ) ) {
				continue;
			}
			$items[] = array(
				'id'                => (int) $post->ID,
				'post_type'         => $post->post_type,
				'title'             => get_the_title( $post ),
				'status'            => $post->post_status,
				'slug'              => $post->post_name,
				'modified_gmt'      => $post->post_modified_gmt,
				'permalink'         => get_permalink( $post ),
				'elementor_enabled' => metadata_exists( 'post', $post->ID, '_elementor_data' ),
			);
		}
		return array( 'items' => $items, 'total' => (int) $query->found_posts );
	}

	public static function get_content( $input ) {
		$post_id = absint( $input['post_id'] );
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'wpcmcp_post_not_found', __( 'Content not found.', 'wp-control-mcp' ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot edit this content.', 'wp-control-mcp' ) );
		}
		return array(
			'id'                => $post_id,
			'post_type'         => $post->post_type,
			'title'             => $post->post_title,
			'content'           => $post->post_content,
			'excerpt'           => $post->post_excerpt,
			'status'            => $post->post_status,
			'slug'              => $post->post_name,
			'modified_gmt'      => $post->post_modified_gmt,
			'permalink'         => get_permalink( $post_id ),
			'elementor_enabled' => metadata_exists( 'post', $post_id, '_elementor_data' ),
		);
	}

	public static function update_content( $input ) {
		$post_id = absint( $input['post_id'] );
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return new WP_Error( 'wpcmcp_post_not_found', __( 'Content not found.', 'wp-control-mcp' ) );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot edit this content.', 'wp-control-mcp' ) );
		}
		if ( ! empty( $input['expected_modified_gmt'] ) && $post->post_modified_gmt !== $input['expected_modified_gmt'] ) {
			return new WP_Error( 'wpcmcp_conflict', __( 'Content changed since it was read. Fetch it again before updating.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}

		$allowed = array(
			'title'   => 'post_title',
			'content' => 'post_content',
			'excerpt' => 'post_excerpt',
			'status'  => 'post_status',
			'slug'    => 'post_name',
		);
		$update = array( 'ID' => $post_id );
		foreach ( $allowed as $input_key => $post_key ) {
			if ( array_key_exists( $input_key, $input ) ) {
				$update[ $post_key ] = $input[ $input_key ];
			}
		}
		if ( 1 === count( $update ) ) {
			return new WP_Error( 'wpcmcp_no_changes', __( 'No editable fields were provided.', 'wp-control-mcp' ) );
		}
		if ( isset( $update['post_status'] ) && 'publish' === $update['post_status'] ) {
			$type_obj = get_post_type_object( $post->post_type );
			if ( ! $type_obj || ! current_user_can( $type_obj->cap->publish_posts ) ) {
				return new WP_Error( 'wpcmcp_cannot_publish', __( 'You cannot publish this content type.', 'wp-control-mcp' ) );
			}
		}

		$snapshot_id = WPCMCP_Snapshots::create_post_snapshot( $post_id, 'before update-content' );
		if ( is_wp_error( $snapshot_id ) ) {
			return $snapshot_id;
		}

		$result = wp_update_post( wp_slash( $update ), true );
		if ( is_wp_error( $result ) ) {
			WPCMCP_Audit::log( 'wp-control/update-content', 'update', 'failed', array( 'object_type' => 'post', 'object_id' => $post_id, 'snapshot_id' => $snapshot_id, 'summary' => $result->get_error_message(), 'payload' => $update ) );
			return $result;
		}
		$updated = get_post( $post_id );
		WPCMCP_Audit::log( 'wp-control/update-content', 'update', 'success', array( 'object_type' => 'post', 'object_id' => $post_id, 'snapshot_id' => $snapshot_id, 'summary' => 'Content updated', 'payload' => $update ) );

		return array(
			'updated'      => true,
			'post_id'      => $post_id,
			'snapshot_id'  => $snapshot_id,
			'modified_gmt' => $updated ? $updated->post_modified_gmt : null,
			'permalink'    => get_permalink( $post_id ),
		);
	}

	public static function get_elementor_tree( $input ) {
		$post_id = absint( $input['post_id'] );
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot edit this content.', 'wp-control-mcp' ) );
		}
		$doc = WPCMCP_Elementor::get_document_data( $post_id );
		if ( is_wp_error( $doc ) ) {
			return $doc;
		}
		return array( 'post_id' => $post_id, 'checksum' => $doc['checksum'], 'elements' => $doc['data'] );
	}

	public static function update_elementor_settings( $input ) {
		$post_id = absint( $input['post_id'] );
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot edit this content.', 'wp-control-mcp' ) );
		}
		$snapshot_id = WPCMCP_Snapshots::create_post_snapshot( $post_id, 'before update-elementor-settings' );
		if ( is_wp_error( $snapshot_id ) ) {
			return $snapshot_id;
		}
		$result = WPCMCP_Elementor::update_element_settings(
			$post_id,
			$input['element_id'],
			$input['settings'],
			isset( $input['mode'] ) ? $input['mode'] : 'merge',
			isset( $input['expected_checksum'] ) ? $input['expected_checksum'] : ''
		);
		if ( is_wp_error( $result ) ) {
			WPCMCP_Audit::log( 'wp-control/update-elementor-settings', 'update', 'failed', array( 'object_type' => 'post', 'object_id' => $post_id, 'snapshot_id' => $snapshot_id, 'summary' => $result->get_error_message(), 'payload' => $input ) );
			return $result;
		}
		$result['snapshot_id'] = $snapshot_id;
		WPCMCP_Audit::log( 'wp-control/update-elementor-settings', 'update', 'success', array( 'object_type' => 'post', 'object_id' => $post_id, 'snapshot_id' => $snapshot_id, 'summary' => 'Elementor element settings updated', 'payload' => array( 'element_id' => $input['element_id'], 'settings' => $input['settings'] ) ) );
		return $result;
	}

	public static function list_snapshots( $input ) {
		$post_id = absint( $input['post_id'] );
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot access snapshots for this content.', 'wp-control-mcp' ) );
		}
		$limit = isset( $input['limit'] ) ? $input['limit'] : 20;
		return array( 'items' => WPCMCP_Snapshots::list_for_post( $post_id, $limit ) );
	}

	public static function restore_snapshot( $input ) {
		$result = WPCMCP_Snapshots::restore( absint( $input['snapshot_id'] ) );
		if ( is_wp_error( $result ) ) {
			WPCMCP_Audit::log( 'wp-control/restore-snapshot', 'restore', 'failed', array( 'summary' => $result->get_error_message(), 'payload' => $input ) );
			return $result;
		}
		WPCMCP_Audit::log( 'wp-control/restore-snapshot', 'restore', 'success', array( 'object_type' => 'post', 'object_id' => $result['post_id'], 'snapshot_id' => absint( $input['snapshot_id'] ), 'summary' => 'Snapshot restored', 'payload' => $input ) );
		return $result;
	}

	public static function list_audit( $input ) {
		$limit  = isset( $input['limit'] ) ? $input['limit'] : 50;
		$offset = isset( $input['offset'] ) ? $input['offset'] : 0;
		return array( 'items' => WPCMCP_Audit::list_entries( $limit, $offset ) );
	}

	private static function object_schema( $properties ) {
		$required = array();
		foreach ( $properties as $name => $schema ) {
			if ( ! empty( $schema['x-required'] ) ) {
				$required[] = $name;
				unset( $properties[ $name ]['x-required'] );
			}
		}
		$schema = array( 'type' => 'object', 'properties' => $properties, 'additionalProperties' => false );
		if ( $required ) {
			$schema['required'] = $required;
		}
		return $schema;
	}

	private static function schema_post_id() {
		return array( 'post_id' => array( 'type' => 'integer', 'minimum' => 1, 'x-required' => true ) );
	}
	private static function schema_list_content() {
		return array(
			'post_type' => array( 'type' => 'string', 'default' => 'page' ),
			'limit'     => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ),
			'search'    => array( 'type' => 'string', 'default' => '' ),
		);
	}
	private static function schema_update_content() {
		return array(
			'post_id'               => array( 'type' => 'integer', 'minimum' => 1, 'x-required' => true ),
			'title'                 => array( 'type' => 'string' ),
			'content'               => array( 'type' => 'string' ),
			'excerpt'               => array( 'type' => 'string' ),
			'status'                => array( 'type' => 'string', 'enum' => array( 'draft', 'pending', 'private', 'publish', 'future' ) ),
			'slug'                  => array( 'type' => 'string' ),
			'expected_modified_gmt' => array( 'type' => 'string' ),
		);
	}
	private static function schema_update_elementor() {
		return array(
			'post_id'           => array( 'type' => 'integer', 'minimum' => 1, 'x-required' => true ),
			'element_id'        => array( 'type' => 'string', 'minLength' => 1, 'x-required' => true ),
			'settings'          => array( 'type' => 'object', 'additionalProperties' => true, 'x-required' => true ),
			'mode'              => array( 'type' => 'string', 'enum' => array( 'merge', 'replace' ), 'default' => 'merge' ),
			'expected_checksum' => array( 'type' => 'string', 'minLength' => 64, 'maxLength' => 64 ),
		);
	}
	private static function schema_list_snapshots() {
		return array(
			'post_id' => array( 'type' => 'integer', 'minimum' => 1, 'x-required' => true ),
			'limit'   => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 20 ),
		);
	}
	private static function schema_restore_snapshot() {
		return array( 'snapshot_id' => array( 'type' => 'integer', 'minimum' => 1, 'x-required' => true ) );
	}
	private static function schema_audit() {
		return array(
			'limit'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 50 ),
			'offset' => array( 'type' => 'integer', 'minimum' => 0, 'default' => 0 ),
		);
	}
}
