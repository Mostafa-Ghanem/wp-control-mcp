<?php

defined( 'ABSPATH' ) || exit;

/* Reads posts and custom post types. Writes live in other modules and use content_state() as their state. */
final class WPCMCP_Content_Read {
	const DEFAULT_PER_PAGE  = 20;
	const MAX_PER_PAGE      = 100;
	const STATUSES          = array( 'any', 'publish', 'future', 'draft', 'pending', 'private', 'trash' );
	/* Never listed or read: WordPress keeps these for itself, and they are not content. */
	const EXCLUDED_TYPES    = array( 'attachment', 'revision', 'nav_menu_item' );
	const EXCLUDED_PREFIXES = array( 'wp_', 'wpcmcp_' );

	/* Called while the module loads, so no WordPress function here. Labels are not translated for the same reason. */
	public static function abilities() {
		return array(
			array(
				'name'          => 'post-type-list',
				'label'         => 'List Editable Content Types',
				'description'   => 'Lists the content types this user may edit (posts, pages, custom post types) with their labels and taxonomies. Call this first, then use a name from the result as post_type in content-list. Attachments, revisions, menu items and types whose names start with wp_ or wpcmcp_ are never listed.',
				'mode'          => 'read',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'list_types' ),
				'input_schema'  => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'items' => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'name'         => array( 'type' => 'string' ),
									'label'        => array( 'type' => 'string' ),
									'public'       => array( 'type' => 'boolean' ),
									'hierarchical' => array( 'type' => 'boolean' ),
									'taxonomies'   => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
								),
								'required'             => array( 'name', 'label', 'public', 'hierarchical', 'taxonomies' ),
								'additionalProperties' => false,
							),
						),
					),
					'required'             => array( 'items' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'post types', 'content types', 'custom post types', 'pages', 'posts' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'content-list',
				'label'         => 'List Content Items',
				'description'   => 'Lists the items of one content type from post-type-list, newest first, 20 per page (at most 100), in any status unless status is given. Items the user cannot edit are left out, so a page can hold fewer than per_page items; total counts every matching item before that check. Returns summaries. Call content-get for one item in full.',
				'mode'          => 'read',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'list_items' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_type' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 20, 'description' => 'A name from post-type-list.' ),
						'status'    => array( 'type' => 'string', 'enum' => self::STATUSES, 'description' => 'Default any.' ),
						'page'      => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Default 1.' ),
						'per_page'  => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PER_PAGE, 'description' => 'Default 20, at most 100.' ),
					),
					'required'             => array( 'post_type' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'items'    => array( 'type' => 'array', 'items' => self::summary_schema() ),
						'total'    => array( 'type' => 'integer' ),
						'page'     => array( 'type' => 'integer' ),
						'per_page' => array( 'type' => 'integer' ),
					),
					'required'             => array( 'items', 'total', 'page', 'per_page' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'posts', 'pages', 'list', 'drafts', 'items' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'content-get',
				'label'         => 'Get Content Item',
				'description'   => 'Reads one item in full: raw content, title, excerpt, slug, status, dates, parent, author, page template, featured media ID, terms by taxonomy, and whether Elementor builds it. Returns state_hash, which a content write needs as expected_state_hash. The password and custom fields are never returned; password_protected says only whether a password is set.',
				'mode'          => 'read',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'get_item' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id' => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'An ID from content-list.' ),
					),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'post'       => self::item_schema(),
						'state_hash' => array( 'type' => 'string' ),
					),
					'required'             => array( 'post', 'state_hash' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'post', 'page', 'read', 'content', 'raw', 'state hash' ),
				'idempotent'    => true,
			),
		);
	}

	/* post-type-list: only the types this user may edit. */
	public static function list_types( $input = array() ) {
		$items = array();
		foreach ( get_post_types( array(), 'objects' ) as $name => $object ) {
			$name = (string) $name;
			if ( ! self::allowed( $name ) || ! self::may_edit_type( $object ) ) {
				continue;
			}
			$items[] = array(
				'name'         => $name,
				'label'        => (string) $object->label,
				'public'       => (bool) $object->public,
				'hierarchical' => (bool) $object->hierarchical,
				'taxonomies'   => array_values( get_object_taxonomies( $name ) ),
			);
		}
		return array( 'items' => $items );
	}

	/* content-list: one page of one type, newest first. Items the user cannot edit are dropped after the query. */
	public static function list_items( $input = array() ) {
		$input     = is_array( $input ) ? $input : array();
		$post_type = isset( $input['post_type'] ) && is_string( $input['post_type'] ) ? $input['post_type'] : '';
		if ( ! self::allowed( $post_type ) ) {
			return new WP_Error( 'wpcmcp_post_type_not_allowed', __( 'This content type is not available. Call post-type-list for the names you can use.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		if ( ! self::may_edit_type( get_post_type_object( $post_type ) ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot edit this content type.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		$status   = isset( $input['status'] ) && in_array( $input['status'], self::STATUSES, true ) ? $input['status'] : 'any';
		$per_page = isset( $input['per_page'] ) ? max( 1, min( self::MAX_PER_PAGE, absint( $input['per_page'] ) ) ) : self::DEFAULT_PER_PAGE;
		$page     = isset( $input['page'] ) ? max( 1, absint( $input['page'] ) ) : 1;

		$query = new WP_Query(
			array(
				'post_type'           => $post_type,
				'post_status'         => $status,
				'posts_per_page'      => $per_page,
				'paged'               => $page,
				// The ID settles equal dates. Without it an item can repeat or go missing between pages.
				'orderby'             => array( 'date' => 'DESC', 'ID' => 'DESC' ),
				'ignore_sticky_posts' => true,
				// WPML and similar plugins would limit the list to the current language. Access is checked per item below.
				'suppress_filters'    => true,
			)
		);
		$items = array();
		foreach ( $query->posts as $post ) {
			if ( current_user_can( 'edit_post', $post->ID ) ) {
				$items[] = self::summary( $post );
			}
		}
		return array(
			'items'    => $items,
			'total'    => (int) $query->found_posts,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/* content-get: one item in full, with the state_hash that writes check against. */
	public static function get_item( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$post_id = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
		$post    = $post_id ? get_post( $post_id ) : null;
		// A missing item and a type this module does not serve look the same, so the reply does not reveal which exists.
		if ( ! $post || ! self::allowed( (string) $post->post_type ) ) {
			return new WP_Error( 'wpcmcp_content_not_found', __( 'Content not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( ! self::may_edit_type( get_post_type_object( (string) $post->post_type ) ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot access this content.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		$state = self::content_state( $post );
		return array(
			'post'       => $state + array(
				'permalink'          => (string) get_permalink( $post ),
				'password_protected' => '' !== (string) $post->post_password,
			),
			'state_hash' => WPCMCP_Guard::state_hash( $state ),
		);
	}

	/**
	 * Every field a content write may change, read the same way every time. Terms are taxonomy => sorted term IDs.
	 * Never the password or custom fields: checkpoints store this array, and a password must not end up in one.
	 * C02, C03 and V02 use it; content-get returns its hash as state_hash.
	 */
	public static function content_state( WP_Post $post ) {
		$terms = array();
		foreach ( get_object_taxonomies( (string) $post->post_type ) as $taxonomy ) {
			$objects = wp_get_object_terms( $post->ID, $taxonomy );
			$list    = is_wp_error( $objects ) ? array() : (array) $objects;
			$ids     = array();
			foreach ( $list as $term ) {
				$ids[] = (int) $term->term_id;
			}
			sort( $ids, SORT_NUMERIC );
			$terms[ (string) $taxonomy ] = $ids;
		}
		return array(
			'id'                => (int) $post->ID,
			'post_type'         => (string) $post->post_type,
			'title'             => (string) $post->post_title,
			'content'           => (string) $post->post_content,
			'excerpt'           => (string) $post->post_excerpt,
			'slug'              => (string) $post->post_name,
			'status'            => (string) $post->post_status,
			'date_gmt'          => (string) $post->post_date_gmt,
			'modified_gmt'      => (string) $post->post_modified_gmt,
			'parent_id'         => (int) $post->post_parent,
			'author_id'         => (int) $post->post_author,
			'template'          => (string) get_page_template_slug( $post ),
			'featured_media_id' => (int) get_post_thumbnail_id( $post ),
			'elementor_enabled' => (bool) metadata_exists( 'post', $post->ID, '_elementor_data' ),
			'terms'             => $terms,
		);
	}

	/**
	 * True for a type this module lists and reads: it has a UI or is public, and it is not on the excluded lists.
	 * An unregistered name and an excluded name both return false, so callers cannot tell them apart.
	 */
	public static function allowed( $post_type ) {
		if ( ! is_string( $post_type ) || '' === $post_type || in_array( $post_type, self::EXCLUDED_TYPES, true ) ) {
			return false;
		}
		foreach ( self::EXCLUDED_PREFIXES as $prefix ) {
			if ( 0 === strpos( $post_type, $prefix ) ) {
				return false;
			}
		}
		$object = get_post_type_object( $post_type );
		return null !== $object && ( ! empty( $object->show_ui ) || ! empty( $object->public ) );
	}

	private static function may_edit_type( $object ) {
		$cap = is_object( $object ) && isset( $object->cap->edit_posts ) ? (string) $object->cap->edit_posts : '';
		return '' !== $cap && current_user_can( $cap );
	}

	private static function summary( WP_Post $post ) {
		return array(
			'id'           => (int) $post->ID,
			'title'        => (string) $post->post_title,
			'status'       => (string) $post->post_status,
			'slug'         => (string) $post->post_name,
			'post_type'    => (string) $post->post_type,
			'permalink'    => (string) get_permalink( $post ),
			'modified_gmt' => (string) $post->post_modified_gmt,
		);
	}

	private static function summary_schema() {
		$properties = array(
			'id'           => array( 'type' => 'integer' ),
			'title'        => array( 'type' => 'string' ),
			'status'       => array( 'type' => 'string' ),
			'slug'         => array( 'type' => 'string' ),
			'post_type'    => array( 'type' => 'string' ),
			'permalink'    => array( 'type' => 'string' ),
			'modified_gmt' => array( 'type' => 'string' ),
		);
		return array( 'type' => 'object', 'properties' => $properties, 'required' => array_keys( $properties ), 'additionalProperties' => false );
	}

	private static function item_schema() {
		$properties = array(
			'id'                 => array( 'type' => 'integer' ),
			'post_type'          => array( 'type' => 'string' ),
			'title'              => array( 'type' => 'string' ),
			'content'            => array( 'type' => 'string' ),
			'excerpt'            => array( 'type' => 'string' ),
			'slug'               => array( 'type' => 'string' ),
			'status'             => array( 'type' => 'string' ),
			'date_gmt'           => array( 'type' => 'string' ),
			'modified_gmt'       => array( 'type' => 'string' ),
			'parent_id'          => array( 'type' => 'integer' ),
			'author_id'          => array( 'type' => 'integer' ),
			'template'           => array( 'type' => 'string' ),
			'featured_media_id'  => array( 'type' => 'integer' ),
			'elementor_enabled'  => array( 'type' => 'boolean' ),
			// An empty list is encoded as [] in JSON, and every type without taxonomies has one, so the schema must allow it.
			'terms'              => array(
				'type'                 => array( 'object', 'array' ),
				'additionalProperties' => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ) ),
			),
			'permalink'          => array( 'type' => 'string' ),
			'password_protected' => array( 'type' => 'boolean' ),
		);
		return array( 'type' => 'object', 'properties' => $properties, 'required' => array_keys( $properties ), 'additionalProperties' => false );
	}
}
