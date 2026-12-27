<?php

defined( 'ABSPATH' ) || exit;

/*
 * rank-math-seo-audit: one compact row of SEO flags per published item. It only reads. The filters run in the database,
 * before paging, so a page of results costs two queries whatever the size of the site.
 */
final class WPCMCP_Rank_Math_SEO_Audit {
	const PER_PAGE      = 20;
	const MAX_PER_PAGE  = 50;
	const MAX_PAGE      = 1000000;
	const TEXT_KEYS     = array(
		'missing_title'         => 'rank_math_title',
		'missing_description'   => 'rank_math_description',
		'missing_focus_keyword' => 'rank_math_focus_keyword',
	);
	const ROBOTS_KEY    = 'rank_math_robots';
	const CANONICAL_KEY = 'rank_math_canonical_url';
	const SCHEMA_PREFIX = 'rank_math_schema_';
	const CAPABILITIES  = array( 'manage_options', 'rank_math_onpage_general', 'rank_math_onpage_advanced', 'rank_math_onpage_snippet' );

	/* Called while the module loads, so no WordPress function here. */
	public static function definition() {
		$flag = array( 'type' => 'boolean' );
		return array(
			'name'          => 'rank-math-seo-audit',
			'label'         => 'Audit Rank Math SEO',
			'description'   => 'Lists published posts, pages and custom post type items, ordered by ID, with compact Rank Math flags: missing SEO title, description or focus keyword, effective noindex, canonical override and stored schema type. only_issues=true keeps items with a missing value or noindex. Read only.',
			'mode'          => 'read',
			'capability'    => 'manage_options',
			'callback'      => array( __CLASS__, 'run' ),
			'input_schema'  => array(
				'type'                 => 'object',
				'properties'           => array(
					'page'        => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PAGE ),
					'per_page'    => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => self::MAX_PER_PAGE ),
					'post_type'   => array( 'type' => 'string', 'maxLength' => 20 ),
					'language'    => array( 'type' => 'string', 'maxLength' => 32, 'description' => 'A WPML or Polylang language code.' ),
					'only_issues' => array( 'type' => 'boolean' ),
				),
				'additionalProperties' => false,
			),
			'output_schema' => array(
				'type'                 => 'object',
				'properties'           => array(
					'page'     => array( 'type' => 'integer' ),
					'per_page' => array( 'type' => 'integer' ),
					'has_more' => $flag,
					'items'    => array(
						'type'  => 'array',
						'items' => array(
							'type'                 => 'object',
							'properties'           => array(
								'id'                    => array( 'type' => 'integer' ),
								'post_type'             => array( 'type' => 'string' ),
								'missing_title'         => $flag,
								'missing_description'   => $flag,
								'missing_focus_keyword' => $flag,
								'noindex'               => $flag,
								'canonical_set'         => $flag,
								'schema_type'           => array( 'type' => array( 'string', 'null' ) ),
							),
							'additionalProperties' => false,
						),
					),
				),
				'required'             => array( 'page', 'per_page', 'has_more', 'items' ),
				'additionalProperties' => false,
			),
			'keywords'      => array( 'seo', 'audit', 'rank math', 'noindex', 'focus keyword', 'missing meta' ),
			'idempotent'    => true,
		);
	}

	public static function run( $input = array() ) {
		global $wpdb;
		$input = is_array( $input ) ? $input : array();
		foreach ( self::CAPABILITIES as $capability ) {
			if ( ! current_user_can( $capability ) ) {
				return self::error( 'wpcmcp_forbidden', sprintf( __( 'The audit needs the %s capability.', 'wp-control-mcp' ), $capability ), 403 );
			}
		}
		$plugin = WPCMCP_SEO_Abilities::detect_plugin();
		if ( is_wp_error( $plugin ) ) {
			return $plugin;
		}
		if ( 'rank_math' !== $plugin ) {
			return self::error( 'wpcmcp_seo_audit_rank_math_required', __( 'The audit needs Rank Math.', 'wp-control-mcp' ), 409 );
		}

		$page     = isset( $input['page'] ) ? $input['page'] : 1;
		$per_page = isset( $input['per_page'] ) ? $input['per_page'] : self::PER_PAGE;
		$only     = isset( $input['only_issues'] ) ? $input['only_issues'] : false;
		if ( ! is_int( $page ) || $page < 1 || $page > self::MAX_PAGE || ! is_int( $per_page ) || $per_page < 1 || $per_page > self::MAX_PER_PAGE || ! is_bool( $only ) ) {
			return self::invalid( 'page' );
		}
		$types = self::post_types();
		if ( isset( $input['post_type'] ) ) {
			if ( ! is_string( $input['post_type'] ) || ! in_array( $input['post_type'], $types, true ) ) {
				return self::invalid( 'post_type' );
			}
			$types = array( $input['post_type'] );
		}
		$language = null;
		if ( isset( $input['language'] ) ) {
			$language = self::language_clause( $input['language'], $types );
			if ( is_wp_error( $language ) ) {
				return $language;
			}
		}

		$result = array( 'page' => $page, 'per_page' => $per_page, 'has_more' => false, 'items' => array() );
		if ( ! $types ) {
			return $result;
		}
		$robots = self::robots_defaults( $types );

		$where = array( 'p.post_type IN (' . self::strings( $types ) . ')', "p.post_status = 'publish'", "p.post_password = ''" );
		if ( null !== $language ) {
			$where[] = $language;
		}
		if ( $only ) {
			$issues = array();
			foreach ( self::TEXT_KEYS as $key ) {
				$issues[] = self::first_value( $key ) . " = ''";
			}
			$issues[] = self::noindex_clause( $robots );
			$where[]  = '(' . implode( ' OR ', $issues ) . ')';
		}
		// One row more than asked for tells whether another page exists.
		$sql  = "SELECT p.ID, p.post_type FROM {$wpdb->posts} p WHERE " . implode( ' AND ', $where ) . ' ORDER BY p.ID ASC';
		$sql .= $wpdb->prepare( ' LIMIT %d OFFSET %d', $per_page + 1, ( $page - 1 ) * $per_page );
		$rows = self::select( $sql );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$result['has_more'] = count( $rows ) > $per_page;
		$rows               = array_slice( $rows, 0, $per_page );
		if ( ! $rows ) {
			return $result;
		}

		$meta = self::meta( array_map( static function ( $row ) { return (int) $row->ID; }, $rows ) );
		if ( is_wp_error( $meta ) ) {
			return $meta;
		}
		foreach ( $rows as $row ) {
			$id     = (int) $row->ID;
			$values = isset( $meta[ $id ] ) ? $meta[ $id ] : array();
			$item   = array( 'id' => $id, 'post_type' => (string) $row->post_type );
			foreach ( self::TEXT_KEYS as $flag => $key ) {
				$item[ $flag ] = ! isset( $values[ $key ] ) || '' === $values[ $key ];
			}
			$item['noindex']       = self::noindex( $id, (string) $row->post_type, isset( $values[ self::ROBOTS_KEY ] ) ? maybe_unserialize( $values[ self::ROBOTS_KEY ] ) : null, $robots );
			$item['canonical_set'] = isset( $values[ self::CANONICAL_KEY ] ) && '' !== $values[ self::CANONICAL_KEY ];
			$item['schema_type']   = self::schema_type( $values );
			$result['items'][]     = $item;
		}
		return $result;
	}

	/*
	 * Public types a visitor can open, without those Rank Math leaves out itself (Elementor templates, for one).
	 * Core marks pages as not publicly queryable although they are viewable.
	 */
	private static function post_types() {
		$types = array();
		foreach ( get_post_types( array( 'public' => true ), 'objects' ) as $name => $type ) {
			if ( ( ! empty( $type->publicly_queryable ) || ! empty( $type->_builtin ) ) && 'attachment' !== $name ) {
				$types[ $name ] = (string) $name;
			}
		}
		$kept = apply_filters( 'rank_math/excluded_post_types', $types );
		return array_values( array_intersect( $types, is_array( $kept ) ? $kept : array() ) );
	}

	/* The SQL condition for one language, or WP_Error. Polylang is checked first: it also imitates WPML. */
	private static function language_clause( $language, $types ) {
		global $wpdb;
		$polylang = function_exists( 'pll_languages_list' );
		if ( ! $polylang && ! defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return self::error( 'wpcmcp_seo_audit_language_unavailable', __( 'No supported language plugin (WPML or Polylang) is active.', 'wp-control-mcp' ), 409 );
		}
		$known = $polylang ? (array) pll_languages_list() : array_keys( (array) apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ) );
		if ( ! is_string( $language ) || ! in_array( $language, array_map( 'strval', $known ), true ) ) {
			return self::invalid( 'language' );
		}
		if ( $polylang ) {
			return $wpdb->prepare(
				"EXISTS (SELECT 1 FROM {$wpdb->term_relationships} r INNER JOIN {$wpdb->term_taxonomy} x ON x.term_taxonomy_id = r.term_taxonomy_id INNER JOIN {$wpdb->terms} t ON t.term_id = x.term_id WHERE r.object_id = p.ID AND x.taxonomy = 'language' AND t.slug = %s)",
				$language
			);
		}
		$elements = array_map( static function ( $type ) { return 'post_' . $type; }, $types );
		if ( ! $elements ) {
			return '1 = 0';
		}
		return $wpdb->prepare( "EXISTS (SELECT 1 FROM {$wpdb->prefix}icl_translations i WHERE i.element_id = p.ID AND i.language_code = %s", $language ) . ' AND i.element_type IN (' . self::strings( $elements ) . '))';
	}

	/*
	 * What Rank Math does without a post-level robots value: the post type's own setting when it has one, else the global
	 * one. A site hidden from search engines is noindex everywhere, and so are the WooCommerce account pages.
	 */
	private static function robots_defaults( $types ) {
		$options = get_option( 'rank-math-options-titles', array() );
		$options = is_array( $options ) ? $options : array();
		$global  = isset( $options['robots_global'] ) && in_array( 'noindex', (array) $options['robots_global'], true );
		$noindex = array();
		foreach ( $types as $type ) {
			$custom = isset( $options[ "pt_{$type}_custom_robots" ] ) ? $options[ "pt_{$type}_custom_robots" ] : false;
			if ( $custom && 'off' !== $custom && 'false' !== $custom ) {
				$own = isset( $options[ "pt_{$type}_robots" ] ) && in_array( 'noindex', (array) $options[ "pt_{$type}_robots" ], true );
			} else {
				$own = $global;
			}
			if ( $own ) {
				$noindex[] = $type;
			}
		}
		$pages = array();
		if ( class_exists( 'WooCommerce' ) && WPCMCP_Rank_Math_Onpage::module_active( 'woocommerce' ) ) {
			foreach ( array( 'cart', 'checkout', 'myaccount' ) as $name ) {
				$pages[] = (int) get_option( "woocommerce_{$name}_page_id", 0 );
			}
		}
		return array(
			'all'   => 0 === absint( get_option( 'blog_public', 1 ) ),
			'types' => $noindex,
			'pages' => array_values( array_filter( $pages ) ),
		);
	}

	private static function noindex( $id, $type, $stored, $defaults ) {
		if ( $defaults['all'] || in_array( $id, $defaults['pages'], true ) ) {
			return true;
		}
		if ( is_array( $stored ) && $stored ) {
			return in_array( 'noindex', $stored, true );
		}
		return in_array( $type, $defaults['types'], true );
	}

	/* The same rule as noindex(), on the serialized row. */
	private static function noindex_clause( $defaults ) {
		global $wpdb;
		if ( $defaults['all'] ) {
			return '1 = 1';
		}
		$stored   = self::first_value( self::ROBOTS_KEY );
		$override = '(' . $stored . $wpdb->prepare( ' LIKE %s AND ', 'a:%' ) . $stored . $wpdb->prepare( ' NOT LIKE %s', 'a:0:%' ) . ')';
		$clauses  = array( '(' . $override . ' AND ' . $stored . $wpdb->prepare( ' LIKE %s', '%"noindex"%' ) . ')' );
		if ( $defaults['types'] ) {
			$clauses[] = '(NOT ' . $override . ' AND p.post_type IN (' . self::strings( $defaults['types'] ) . '))';
		}
		if ( $defaults['pages'] ) {
			$clauses[] = 'p.ID IN (' . implode( ',', array_map( 'intval', $defaults['pages'] ) ) . ')';
		}
		return implode( ' OR ', $clauses );
	}

	/* The row get_post_meta() would return for this key, '' when there is none. */
	private static function first_value( $key ) {
		global $wpdb;
		return $wpdb->prepare( "COALESCE((SELECT m.meta_value FROM {$wpdb->postmeta} m WHERE m.post_id = p.ID AND m.meta_key = %s ORDER BY m.meta_id ASC LIMIT 1), '')", $key );
	}

	/* One query for every listed item: id => key => first stored value, in storage order. */
	private static function meta( $ids ) {
		global $wpdb;
		$keys = array_merge( array_values( self::TEXT_KEYS ), array( self::ROBOTS_KEY, self::CANONICAL_KEY ) );
		$sql  = "SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id IN (" . implode( ',', array_map( 'intval', $ids ) ) . ') AND (meta_key IN (' . self::strings( $keys ) . ')';
		$sql .= $wpdb->prepare( ' OR meta_key LIKE %s) ORDER BY meta_id ASC', self::SCHEMA_PREFIX . '%' );
		$rows = self::select( $sql );
		if ( is_wp_error( $rows ) ) {
			return $rows;
		}
		$meta = array();
		foreach ( $rows as $row ) {
			if ( ! isset( $meta[ (int) $row->post_id ][ $row->meta_key ] ) ) {
				$meta[ (int) $row->post_id ][ $row->meta_key ] = (string) $row->meta_value;
			}
		}
		return $meta;
	}

	/* The entry marked primary, else the first stored one. */
	private static function schema_type( $values ) {
		$first = null;
		foreach ( $values as $key => $value ) {
			if ( 0 !== strpos( $key, self::SCHEMA_PREFIX ) ) {
				continue;
			}
			$entry = maybe_unserialize( $value );
			if ( ! is_array( $entry ) || empty( $entry['@type'] ) ) {
				continue;
			}
			$type = is_array( $entry['@type'] ) ? reset( $entry['@type'] ) : $entry['@type'];
			if ( ! is_string( $type ) ) {
				continue;
			}
			if ( ! empty( $entry['metadata']['isPrimary'] ) ) {
				return $type;
			}
			$first = null === $first ? $type : $first;
		}
		return $first;
	}

	/* A quoted list for IN (). */
	private static function strings( $values ) {
		global $wpdb;
		return $wpdb->prepare( implode( ',', array_fill( 0, count( $values ), '%s' ) ), array_values( $values ) );
	}

	private static function select( $sql ) {
		global $wpdb;
		$rows = $wpdb->get_results( $sql );
		if ( '' !== (string) $wpdb->last_error || ! is_array( $rows ) ) {
			return self::error( 'wpcmcp_seo_audit_failed', __( 'The audit query failed.', 'wp-control-mcp' ), 500 );
		}
		return $rows;
	}

	private static function invalid( $field ) {
		return self::error( 'wpcmcp_seo_audit_invalid', sprintf( __( 'The %s value is not valid.', 'wp-control-mcp' ), $field ), 400 );
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => $status ) );
	}
}
