<?php

defined( 'ABSPATH' ) || exit;

/*
 * Taxonomies and terms: list them, create a term, and set the terms of one content item. Which content types and
 * items are served, and the state that content-set-terms checks, come from WPCMCP_Content_Read. Task C03.
 * This module never deletes or merges a term.
 */
final class WPCMCP_Terms {
	const DEFAULT_PER_PAGE  = 20;
	const MAX_PER_PAGE      = 100;
	const MAX_TAXONOMY      = 32;
	const MAX_TERM_IDS      = 100;
	/* WordPress keeps these taxonomies for itself, the same way content-read keeps its types. */
	const EXCLUDED_PREFIXES = array( 'wp_', 'wpcmcp_' );

	/* Called while the module loads, so no WordPress function here. Labels are not translated for the same reason. */
	public static function abilities() {
		return array(
			array(
				'name'          => 'taxonomy-list',
				'label'         => 'List Taxonomies',
				'description'   => 'Lists the taxonomies (categories, tags and custom taxonomies) that this user can assign terms in or create terms in, with the content types each is used by. can_assign says whether the user may set its terms on an item; can_manage says whether the user may create terms in it. Call this first and use a name from the result as taxonomy in term-list, term-create and content-set-terms. WordPress internal taxonomies are never listed.',
				'mode'          => 'read',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'list_taxonomies' ),
				'input_schema'  => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array( 'items' => array( 'type' => 'array', 'items' => self::taxonomy_schema() ) ),
					'required'             => array( 'items' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'taxonomies', 'categories', 'tags', 'custom taxonomies', 'terms' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'term-list',
				'label'         => 'List Terms',
				'description'   => 'Lists the terms of one taxonomy from taxonomy-list, sorted by name, 20 per page (at most 100). search matches part of a name or slug. Each term has id, name, slug, parent_id and count (how many items use it). Use an id in content-set-terms. Needs the assign or manage capability of the taxonomy.',
				'mode'          => 'read',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'list_terms' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'taxonomy' => self::taxonomy_property(),
						'search'   => array( 'type' => 'string', 'maxLength' => 200, 'description' => 'Optional text to find in names and slugs.' ),
						'page'     => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'Default 1.' ),
						'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PER_PAGE, 'description' => 'Default 20, at most 100.' ),
					),
					'required'             => array( 'taxonomy' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'items'    => array( 'type' => 'array', 'items' => self::term_schema() ),
						'total'    => array( 'type' => 'integer' ),
						'page'     => array( 'type' => 'integer' ),
						'per_page' => array( 'type' => 'integer' ),
					),
					'required'             => array( 'items', 'total', 'page', 'per_page' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'terms', 'tags', 'categories', 'search', 'list' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'term-create',
				'label'         => 'Create Term',
				'description'   => 'Creates one top-level term in a taxonomy from taxonomy-list. Needs confirm=true and the expected_state_hash from a dry_run call with the same input. Needs the manage_terms capability of the taxonomy. Categories need manage_categories, which the service role does not have, so creating a category is refused; a tag or a custom taxonomy works when its manage capability is granted. A name or slug that is already in use is refused, and the error data holds existing_term_id. WordPress removes tags from the name and stores & as &amp;: after holds the name and slug that were stored. This module never deletes or merges terms: if the write fails after the term was created, the term stays and restore_info holds its ID.',
				'mode'          => 'write',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'create_term' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'taxonomy' => self::taxonomy_property(),
						'name'     => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'description' => 'The term name.' ),
						'slug'     => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'description' => 'Optional. WordPress sanitizes it, so the stored slug can differ.' ),
					),
					array( 'taxonomy', 'name' )
				),
				'output_schema' => self::write_output_schema( self::term_state_schema(), array( 'term_id' => array( 'type' => 'integer' ) ) ),
				'keywords'      => array( 'create term', 'new tag', 'new category', 'taxonomy' ),
				'idempotent'    => false,
			),
			array(
				'name'          => 'content-set-terms',
				'label'         => 'Set Content Terms',
				'description'   => 'Sets the terms of one content item in one taxonomy. mode replace makes term_ids the complete list for that taxonomy; mode add keeps the terms the item has and adds term_ids. An empty term_ids list in replace mode removes every term of that taxonomy. Needs confirm=true and the expected_state_hash from content-get or a dry_run call with the same input, the assign capability of the taxonomy, and edit_post on the item. Term IDs come from term-list and must be integers. A term from another taxonomy, or a taxonomy the content type does not use, is refused. A failed write restores the earlier terms.',
				'mode'          => 'write',
				'capability'    => 'edit_posts',
				'callback'      => array( __CLASS__, 'set_content_terms' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'post_id'  => array( 'type' => 'integer', 'minimum' => 1, 'description' => 'An ID from content-list.' ),
						'taxonomy' => self::taxonomy_property(),
						'term_ids' => array( 'type' => 'array', 'maxItems' => self::MAX_TERM_IDS, 'items' => array( 'type' => 'integer', 'minimum' => 1 ), 'description' => 'Term IDs as integers, from term-list.' ),
						'mode'     => array( 'type' => 'string', 'enum' => array( 'replace', 'add' ), 'description' => 'replace or add.' ),
					),
					array( 'post_id', 'taxonomy', 'term_ids', 'mode' )
				),
				'output_schema' => self::write_output_schema( self::content_state_schema(), array() ),
				'keywords'      => array( 'terms', 'categories', 'tags', 'assign', 'taxonomy' ),
				'destructive'   => false,
				'idempotent'    => true,
			),
		);
	}

	/* taxonomy-list: the taxonomies this module serves that this user can assign or manage. */
	public static function list_taxonomies( $input = array() ) {
		$items = array();
		foreach ( get_taxonomies( array(), 'objects' ) as $name => $object ) {
			$name   = (string) $name;
			$object = self::usable( $name );
			if ( ! $object ) {
				continue;
			}
			$can_assign = self::may( $object, 'assign_terms' );
			$can_manage = self::may( $object, 'manage_terms' );
			if ( ! $can_assign && ! $can_manage ) {
				continue;
			}
			$items[] = array(
				'name'         => $name,
				'label'        => (string) $object->label,
				'hierarchical' => (bool) $object->hierarchical,
				'object_types' => self::served_types( $object ),
				'can_assign'   => $can_assign,
				'can_manage'   => $can_manage,
			);
		}
		return array( 'items' => $items );
	}

	/* term-list: one page of one taxonomy, sorted by name, with an optional search. */
	public static function list_terms( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$taxonomy = isset( $input['taxonomy'] ) && is_string( $input['taxonomy'] ) ? $input['taxonomy'] : '';
		$object   = self::usable( $taxonomy );
		if ( ! $object ) {
			return new WP_Error( 'wpcmcp_taxonomy_not_allowed', __( 'This taxonomy is not available. Call taxonomy-list for the names you can use.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		if ( ! self::may( $object, 'assign_terms' ) && ! self::may( $object, 'manage_terms' ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot read the terms of this taxonomy.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		$search   = isset( $input['search'] ) && is_string( $input['search'] ) ? trim( $input['search'] ) : '';
		$per_page = isset( $input['per_page'] ) ? max( 1, min( self::MAX_PER_PAGE, absint( $input['per_page'] ) ) ) : self::DEFAULT_PER_PAGE;
		$page     = isset( $input['page'] ) ? max( 1, absint( $input['page'] ) ) : 1;

		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'search'     => $search,
				'orderby'    => 'name',
				'order'      => 'ASC',
				'number'     => $per_page,
				'offset'     => ( $page - 1 ) * $per_page,
			)
		);
		$total = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
				'search'     => $search,
				'fields'     => 'count',
			)
		);
		if ( is_wp_error( $terms ) || is_wp_error( $total ) || ! is_array( $terms ) || ! is_numeric( $total ) ) {
			return new WP_Error( 'wpcmcp_terms_unavailable', __( 'The terms could not be read.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		$items = array();
		foreach ( $terms as $term ) {
			$items[] = self::term_summary( $term );
		}
		return array(
			'items'    => $items,
			'total'    => (int) $total,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/* term-create: one top-level term, through the guard. Categories are refused by the manage_terms check. */
	public static function create_term( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$taxonomy = isset( $input['taxonomy'] ) && is_string( $input['taxonomy'] ) ? $input['taxonomy'] : '';
		$object   = self::usable( $taxonomy );
		if ( ! $object ) {
			return new WP_Error( 'wpcmcp_taxonomy_not_allowed', __( 'This taxonomy is not available. Call taxonomy-list for the names you can use.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		if ( ! self::may( $object, 'manage_terms' ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot create terms in this taxonomy. Its manage_terms capability is missing. For categories that is manage_categories, which the service role does not have.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		// The form WordPress stores: tags removed, & encoded. The dry run shows it and the duplicate check compares it.
		$name = isset( $input['name'] ) && is_string( $input['name'] ) ? trim( wp_unslash( sanitize_term_field( 'name', wp_slash( $input['name'] ), 0, $taxonomy, 'db' ) ) ) : '';
		if ( '' === $name ) {
			return new WP_Error( 'wpcmcp_term_name_required', __( 'A term name is required.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		$slug = isset( $input['slug'] ) && is_string( $input['slug'] ) ? sanitize_title( $input['slug'] ) : '';
		$existing = self::existing_term_id( $taxonomy, $name, $slug );
		if ( $existing ) {
			return new WP_Error( 'wpcmcp_term_exists', __( 'A term with this name or slug already exists in this taxonomy.', 'wp-control-mcp' ), array( 'status' => 409, 'existing_term_id' => $existing ) );
		}

		$created = 0;
		$result  = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'term-create',
				'operation'     => 'create',
				'resource_type' => 'term',
				'resource_id'   => $taxonomy,
				'input'         => $input,
				'read'          => function () use ( $taxonomy, $name, $slug, &$created ) {
					// After the write, report the name and slug that WordPress stored, not the ones that were sent.
					return $created ? self::created_state( $taxonomy, $created ) : self::create_state( $taxonomy, $name, $slug );
				},
				'apply'         => function () use ( $taxonomy, $name, $slug, &$created ) {
					$inserted = wp_insert_term( wp_slash( $name ), $taxonomy, '' !== $slug ? array( 'slug' => $slug ) : array() );
					if ( is_wp_error( $inserted ) || ! is_array( $inserted ) || empty( $inserted['term_id'] ) ) {
						return new WP_Error( 'wpcmcp_term_insert_failed', 'The term could not be created.' );
					}
					$created = (int) $inserted['term_id'];
					return true;
				},
				'verify'        => function ( $after ) use ( &$created ) {
					// The read returns an error when the term is missing. The stored name is reported, not compared: a site filter may change it.
					return $created > 0 && $created === $after['existing_term_id'];
				},
				'restore'       => function () use ( $taxonomy, $name, $slug, &$created ) {
					// Nothing is deleted. A term that a failed write left behind is reported, and the caller decides.
					if ( $created ) {
						return array( 'created_term_id' => $created );
					}
					// A hook can fail after WordPress stored the term, and then its ID was never returned.
					$found = self::existing_term_id( $taxonomy, $name, $slug );
					return $found ? array( 'existing_term_id' => $found ) : true;
				},
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['term_id'] = $created;
		return $result;
	}

	/* content-set-terms: replace or add the terms of one taxonomy on one item, through the guard. */
	public static function set_content_terms( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$post_id  = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
		$taxonomy = isset( $input['taxonomy'] ) && is_string( $input['taxonomy'] ) ? $input['taxonomy'] : '';
		$mode     = isset( $input['mode'] ) && is_string( $input['mode'] ) ? $input['mode'] : '';
		$raw_ids  = isset( $input['term_ids'] ) && is_array( $input['term_ids'] ) ? $input['term_ids'] : array();

		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || ! WPCMCP_Content_Read::allowed( (string) $post->post_type ) ) {
			return new WP_Error( 'wpcmcp_content_not_found', __( 'Content not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		$object = self::usable( $taxonomy );
		if ( ! $object ) {
			return new WP_Error( 'wpcmcp_taxonomy_not_allowed', __( 'This taxonomy is not available. Call taxonomy-list for the names you can use.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		if ( ! is_object_in_taxonomy( (string) $post->post_type, $taxonomy ) ) {
			return new WP_Error( 'wpcmcp_taxonomy_not_attached', __( 'This taxonomy is not used by this content type.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( ! in_array( $mode, array( 'replace', 'add' ), true ) ) {
			return new WP_Error( 'wpcmcp_mode_invalid', __( 'mode must be replace or add.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot edit this content.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		if ( ! self::may( $object, 'assign_terms' ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot assign terms in this taxonomy.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		$ids = array();
		foreach ( $raw_ids as $raw ) {
			// The schema allows integers only. Anything else is not an ID here, so it is never looked up as a name.
			$term_id = is_int( $raw ) ? $raw : 0;
			$term    = $term_id > 0 ? get_term( $term_id, $taxonomy ) : null;
			if ( ! is_object( $term ) || is_wp_error( $term ) || $taxonomy !== (string) $term->taxonomy ) {
				return new WP_Error( 'wpcmcp_term_not_found', __( 'A term ID is not a term of this taxonomy. Call term-list for the IDs you can use.', 'wp-control-mcp' ), array( 'status' => 404 ) );
			}
			if ( ! current_user_can( 'assign_term', $term_id ) ) {
				return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot assign one of these terms.', 'wp-control-mcp' ), array( 'status' => 403 ) );
			}
			$ids[] = $term_id;
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids, SORT_NUMERIC );

		return WPCMCP_Guard::run_write(
			array(
				'ability'       => 'content-set-terms',
				'operation'     => 'update',
				'resource_type' => 'content',
				'resource_id'   => (string) $post->ID,
				'input'         => $input,
				'read'          => function () use ( $post_id ) {
					return self::content_read( $post_id );
				},
				'apply'         => function ( $before ) use ( $post_id, $taxonomy, $mode, $ids ) {
					$set = wp_set_object_terms( $post_id, self::target_ids( $before, $taxonomy, $mode, $ids ), $taxonomy, false );
					return is_wp_error( $set ) ? new WP_Error( 'wpcmcp_terms_write_failed', 'The terms could not be set.' ) : true;
				},
				'verify'        => function ( $after, $before ) use ( $taxonomy, $mode, $ids ) {
					return self::terms_of( $after, $taxonomy ) === self::target_ids( $before, $taxonomy, $mode, $ids ) ? true : new WP_Error( 'wpcmcp_terms_mismatch', 'The terms after the write are not the terms that were requested.' );
				},
				'restore'       => function ( $before ) use ( $post_id, $taxonomy ) {
					$set = wp_set_object_terms( $post_id, self::terms_of( $before, $taxonomy ), $taxonomy, false );
					return is_wp_error( $set ) ? $set : true;
				},
				// Restoring terms does not put back modified_gmt, and a save changes it, so that field is left out of the comparison.
				'same'          => function ( $now, $before ) {
					return self::same_ignoring_modified( $now, $before );
				},
			)
		);
	}

	/* The taxonomy object when this module serves it, and it is used by at least one content type it serves. Null otherwise. */
	private static function usable( $taxonomy ) {
		if ( ! is_string( $taxonomy ) || '' === $taxonomy ) {
			return null;
		}
		foreach ( self::EXCLUDED_PREFIXES as $prefix ) {
			if ( 0 === strpos( $taxonomy, $prefix ) ) {
				return null;
			}
		}
		$object = get_taxonomy( $taxonomy );
		if ( ! is_object( $object ) || ( empty( $object->show_ui ) && empty( $object->public ) ) ) {
			return null;
		}
		return count( self::served_types( $object ) ) > 0 ? $object : null;
	}

	/* The content types of a taxonomy that content-read serves. */
	private static function served_types( $object ) {
		$types = array();
		$names = isset( $object->object_type ) ? (array) $object->object_type : array();
		foreach ( $names as $type ) {
			if ( WPCMCP_Content_Read::allowed( (string) $type ) ) {
				$types[] = (string) $type;
			}
		}
		return $types;
	}

	/* Whether the user holds the capability that the taxonomy names for this purpose (assign_terms or manage_terms). */
	private static function may( $object, $which ) {
		$cap = isset( $object->cap->$which ) ? (string) $object->cap->$which : '';
		return '' !== $cap && current_user_can( $cap );
	}

	/*
	 * The ID of the term that already has this name or slug, or 0. Without a slug, the one WordPress would make from the
	 * name counts. Not term_exists(): it looks a name up as a slug first, so "C++" with its own slug would match "C", and
	 * a name that gives an empty slug would match any term.
	 */
	private static function existing_term_id( $taxonomy, $name, $slug ) {
		$slug    = '' !== $slug ? $slug : sanitize_title( $name );
		$lookups = array( array( 'name' => array( wp_slash( $name ) ) ) );
		if ( '' !== $slug ) {
			$lookups[] = array( 'slug' => array( $slug ) );
		}
		foreach ( $lookups as $lookup ) {
			$found = get_terms( $lookup + array( 'taxonomy' => $taxonomy, 'hide_empty' => false, 'orderby' => 'term_id', 'number' => 1, 'suppress_filter' => true ) );
			if ( is_array( $found ) && $found ) {
				$term = reset( $found );
				return (int) $term->term_id;
			}
		}
		return 0;
	}

	/* The state after a term create, read from the stored term. */
	private static function created_state( $taxonomy, $term_id ) {
		$term = get_term( $term_id, $taxonomy );
		if ( ! is_object( $term ) || is_wp_error( $term ) || $taxonomy !== (string) $term->taxonomy ) {
			return new WP_Error( 'wpcmcp_term_missing', 'The new term could not be read back.' );
		}
		return array(
			'taxonomy'         => $taxonomy,
			'name'             => (string) $term->name,
			'slug'             => (string) $term->slug,
			'existing_term_id' => (int) $term->term_id,
		);
	}

	/* The state of a term create: what a write would collide with. Its hash changes when a matching term appears. */
	private static function create_state( $taxonomy, $name, $slug ) {
		return array(
			'taxonomy'         => $taxonomy,
			'name'             => $name,
			'slug'             => $slug,
			'existing_term_id' => self::existing_term_id( $taxonomy, $name, $slug ),
		);
	}

	/* Same reads as content-get: the item must be served and editable. */
	private static function content_read( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post || ! WPCMCP_Content_Read::allowed( (string) $post->post_type ) ) {
			return new WP_Error( 'wpcmcp_content_not_found', __( 'Content not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return new WP_Error( 'wpcmcp_forbidden', __( 'You cannot edit this content.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		return WPCMCP_Content_Read::content_state( $post );
	}

	/* The term IDs a write should leave on the item: the given list in replace mode, the union in add mode. Sorted. */
	private static function target_ids( $state, $taxonomy, $mode, $ids ) {
		$current = self::terms_of( $state, $taxonomy );
		$target  = 'add' === $mode ? array_merge( $current, $ids ) : $ids;
		$target  = array_values( array_unique( array_map( 'intval', $target ) ) );
		sort( $target, SORT_NUMERIC );
		return $target;
	}

	/* The sorted term IDs of one taxonomy in a content state. */
	private static function terms_of( $state, $taxonomy ) {
		$ids = array();
		if ( is_array( $state ) && isset( $state['terms'][ $taxonomy ] ) && is_array( $state['terms'][ $taxonomy ] ) ) {
			foreach ( $state['terms'][ $taxonomy ] as $id ) {
				$ids[] = (int) $id;
			}
		}
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	private static function same_ignoring_modified( $now, $before ) {
		unset( $now['modified_gmt'], $before['modified_gmt'] );
		return WPCMCP_Guard::state_hash( $now ) === WPCMCP_Guard::state_hash( $before );
	}

	private static function term_summary( $term ) {
		return array(
			'id'        => (int) $term->term_id,
			'name'      => (string) $term->name,
			'slug'      => (string) $term->slug,
			'parent_id' => (int) $term->parent,
			'count'     => (int) $term->count,
		);
	}

	private static function taxonomy_property() {
		return array( 'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_TAXONOMY, 'description' => 'A name from taxonomy-list.' );
	}

	private static function taxonomy_schema() {
		$properties = array(
			'name'         => array( 'type' => 'string' ),
			'label'        => array( 'type' => 'string' ),
			'hierarchical' => array( 'type' => 'boolean' ),
			'object_types' => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
			'can_assign'   => array( 'type' => 'boolean' ),
			'can_manage'   => array( 'type' => 'boolean' ),
		);
		return array( 'type' => 'object', 'properties' => $properties, 'required' => array_keys( $properties ), 'additionalProperties' => false );
	}

	private static function term_schema() {
		$properties = array(
			'id'        => array( 'type' => 'integer' ),
			'name'      => array( 'type' => 'string' ),
			'slug'      => array( 'type' => 'string' ),
			'parent_id' => array( 'type' => 'integer' ),
			'count'     => array( 'type' => 'integer' ),
		);
		return array( 'type' => 'object', 'properties' => $properties, 'required' => array_keys( $properties ), 'additionalProperties' => false );
	}

	private static function term_state_schema() {
		$properties = array(
			'taxonomy'         => array( 'type' => 'string' ),
			'name'             => array( 'type' => 'string' ),
			'slug'             => array( 'type' => 'string' ),
			'existing_term_id' => array( 'type' => 'integer' ),
		);
		return array( 'type' => 'object', 'properties' => $properties, 'required' => array_keys( $properties ), 'additionalProperties' => false );
	}

	private static function content_state_schema() {
		$properties = array(
			'id'                => array( 'type' => 'integer' ),
			'post_type'         => array( 'type' => 'string' ),
			'title'             => array( 'type' => 'string' ),
			'content'           => array( 'type' => 'string' ),
			'excerpt'           => array( 'type' => 'string' ),
			'slug'              => array( 'type' => 'string' ),
			'status'            => array( 'type' => 'string' ),
			'date_gmt'          => array( 'type' => 'string' ),
			'modified_gmt'      => array( 'type' => 'string' ),
			'parent_id'         => array( 'type' => 'integer' ),
			'author_id'         => array( 'type' => 'integer' ),
			'template'          => array( 'type' => 'string' ),
			'featured_media_id' => array( 'type' => 'integer' ),
			'elementor_enabled' => array( 'type' => 'boolean' ),
			// An empty list is encoded as [] in JSON, and a type without taxonomies has one, so the schema must allow it.
			'terms'             => array(
				'type'                 => array( 'object', 'array' ),
				'additionalProperties' => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ) ),
			),
		);
		return array( 'type' => 'object', 'properties' => $properties, 'required' => array_keys( $properties ), 'additionalProperties' => false );
	}

	/* The guard's result: applied, dry_run, state_hash, checkpoint_id, audit_request_id, before, after, plus extra keys. */
	private static function write_output_schema( $state, $extra ) {
		$properties = array(
			'applied'          => array( 'type' => 'boolean' ),
			'dry_run'          => array( 'type' => 'boolean' ),
			'state_hash'       => array( 'type' => 'string' ),
			'checkpoint_id'    => array( 'type' => 'integer' ),
			'audit_request_id' => array( 'type' => 'string' ),
			'before'           => $state,
			'after'            => $state,
		) + $extra;
		return array( 'type' => 'object', 'properties' => $properties, 'required' => array_keys( $properties ), 'additionalProperties' => false );
	}
}
