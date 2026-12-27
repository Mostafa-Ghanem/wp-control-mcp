<?php
defined( 'ABSPATH' ) || exit;

final class WPCMCP_Page_Duplicate {
	private const ELEMENTOR_META = array(
		'_elementor_data',
		'_elementor_edit_mode',
		'_elementor_template_type',
		'_elementor_version',
		'_elementor_pro_version',
		'_elementor_page_settings',
		'_elementor_controls_usage',
	);
	private const CORE_META = array( '_wp_page_template', '_thumbnail_id' );
	private const LAYOUT_META = array(
		'site-sidebar-layout',
		'site-content-layout',
		'ast-site-content-layout',
		'site-post-title',
		'ast-title-bar-display',
		'ast-featured-img',
		'ast-breadcrumbs-content',
		'theme-transparent-header-meta',
		'adv-header-id-meta',
		'stick-header-meta',
		'header-above-stick-meta',
		'header-main-stick-meta',
		'header-below-stick-meta',
		'footer-sml-layout',
	);

	public static function abilities() {
		return array(
			array(
				'name'          => 'page-duplicate',
				'label'         => 'Duplicate Page or Post',
				'description'   => 'Copy an editable page or eligible post into a new draft. It copies Elementor and safe theme layout metadata, never publishes the duplicate, and starts with dry_run to get the source state hash.',
				'mode'          => 'write',
				'capability'    => 'edit_pages',
				'callback'      => array( __CLASS__, 'duplicate' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'source_id' => array( 'type' => 'integer', 'minimum' => 1 ),
						'title'     => array( 'type' => 'string', 'maxLength' => 200 ),
						'slug'      => array( 'type' => 'string', 'maxLength' => 200 ),
					),
					array( 'source_id' )
				),
				'output_schema' => array(
					'type' => 'object',
					'properties' => array(
						'applied'             => array( 'type' => 'boolean' ),
						'dry_run'             => array( 'type' => 'boolean' ),
						'state_hash'          => array( 'type' => 'string' ),
						'checkpoint_id'       => array( 'type' => 'integer' ),
						'audit_request_id'    => array( 'type' => 'string' ),
						'source_id'           => array( 'type' => 'integer' ),
						'duplicate_title'     => array( 'type' => 'string' ),
						'duplicate_slug'      => array( 'type' => 'string' ),
						'new_post_id'         => array( 'type' => 'integer' ),
						'status'              => array( 'type' => 'string' ),
						'edit_url'            => array( 'type' => 'string' ),
						'elementor_editor_url'=> array( 'type' => 'string' ),
						'copied_meta'         => array( 'type' => 'object', 'additionalProperties' => true ),
						'css_regenerated'     => array( 'type' => 'boolean' ),
						'before'              => array( 'type' => 'object', 'additionalProperties' => true ),
						'after'               => array( 'type' => 'object', 'additionalProperties' => true ),
					),
					'required' => array( 'applied', 'dry_run', 'state_hash', 'checkpoint_id', 'audit_request_id', 'source_id', 'duplicate_title', 'duplicate_slug', 'new_post_id', 'status', 'edit_url', 'elementor_editor_url', 'copied_meta', 'css_regenerated', 'before', 'after' ),
					'additionalProperties' => false,
				),
				'keywords'   => array( 'page', 'post', 'duplicate', 'draft', 'elementor', 'layout' ),
				'idempotent' => false,
			),
		);
	}

	public static function duplicate( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$source_id = isset( $input['source_id'] ) ? absint( $input['source_id'] ) : 0;
		$source = self::load_source( $source_id );
		if ( is_wp_error( $source ) ) { return $source; }

		$title = array_key_exists( 'title', $input ) ? sanitize_text_field( (string) $input['title'] ) : (string) $source->post_title;
		if ( '' === $title ) {
			return self::error( 'wpcmcp_duplicate_title_invalid', __( 'The duplicate title cannot be empty.', 'wp-control-mcp' ), 400 );
		}
		$slug = array_key_exists( 'slug', $input ) ? sanitize_title( (string) $input['slug'] ) : (string) $source->post_name;
		if ( array_key_exists( 'slug', $input ) && '' === $slug ) {
			return self::error( 'wpcmcp_duplicate_slug_invalid', __( 'The duplicate slug is empty after WordPress cleans it.', 'wp-control-mcp' ), 400 );
		}

		// WordPress filters a new title on save. The source title is already stored, so it is copied exactly.
		$exact_title = ! array_key_exists( 'title', $input );
		$stored      = $exact_title ? $title : (string) wp_unslash( sanitize_post_field( 'post_title', wp_slash( $title ), 0, 'db' ) );
		$titles      = $exact_title ? array( $title ) : array( $title, $stored, wp_encode_emoji( $stored ) );

		$created_id = 0;
		$copied_meta = array();
		$css_regenerated = false;
		$result = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'page-duplicate',
				'operation'     => 'duplicate',
				'resource_type' => 'page-duplicate',
				'resource_id'   => (string) $source_id,
				'input'         => $input,
				'read'          => static function () use ( $source_id ) { return self::source_state( $source_id ); },
				'apply'         => static function ( $before ) use ( $source_id, $title, $exact_title, $slug, &$created_id, &$copied_meta, &$css_regenerated ) {
					$source = self::load_source( $source_id );
					if ( is_wp_error( $source ) ) { return $source; }
					$current = self::source_state( $source_id );
					if ( is_wp_error( $current ) ) { return $current; }
					if ( WPCMCP_Guard::state_hash( $current ) !== WPCMCP_Guard::state_hash( $before ) ) {
						return self::error( 'wpcmcp_edit_conflict', __( 'The source changed while the duplicate was being prepared. Read it again before retrying.', 'wp-control-mcp' ), 409 );
					}
					$post_data = array(
						'post_type'    => (string) $source->post_type,
						'post_status'  => 'draft',
						'post_title'   => $title,
						'post_content' => (string) $source->post_content,
						'post_excerpt' => (string) $source->post_excerpt,
						'post_parent'  => (int) $source->post_parent,
						'post_author'  => get_current_user_id(),
						// Without it, publishing the copy would show protected content to everyone.
						'post_password' => (string) $source->post_password,
					);
					if ( '' !== $slug ) { $post_data['post_name'] = $slug; }
					$new_id = self::insert_draft( $post_data, $source, $exact_title );
					if ( is_wp_error( $new_id ) || ! $new_id ) {
						return is_wp_error( $new_id ) ? $new_id : self::error( 'wpcmcp_duplicate_insert_failed', __( 'WordPress did not create the draft duplicate.', 'wp-control-mcp' ), 500 );
					}
					$created_id = (int) $new_id;
					$copied_meta = self::copyable_meta( $source_id );
					foreach ( $copied_meta as $key => $value ) {
						$saved = update_post_meta( $created_id, $key, wp_slash( $value ) );
						if ( false === $saved && $value !== get_post_meta( $created_id, $key, true ) ) {
							return self::error( 'wpcmcp_duplicate_meta_failed', __( 'WordPress could not copy the approved layout metadata.', 'wp-control-mcp' ), 500 );
						}
					}
					if ( array_key_exists( '_elementor_data', $copied_meta ) && defined( 'ELEMENTOR_VERSION' ) ) {
						$css = self::regenerate_css( $created_id );
						if ( is_wp_error( $css ) ) { return $css; }
						$css_regenerated = true;
					}
					return true;
				},
				'verify'        => static function ( $after, $before ) use ( $source_id, $titles, $slug, &$created_id, &$copied_meta ) {
					$source_state = self::source_state( $source_id );
					$post = $created_id ? get_post( $created_id ) : null;
					if ( is_wp_error( $source_state ) || ! $post || (string) $post->post_type !== (string) $before['post_type'] || 'draft' !== (string) $post->post_status ) {
						return false;
					}
					if ( ! in_array( (string) $post->post_title, $titles, true ) || ! self::slug_matches( (string) $post->post_name, $slug ) ) {
						return false;
					}
					$source = get_post( $source_id );
					foreach ( array( 'post_content', 'post_excerpt', 'post_password' ) as $column ) {
						if ( (string) $post->$column !== (string) $source->$column ) { return false; }
					}
					foreach ( $copied_meta as $key => $value ) {
						if ( get_post_meta( $created_id, $key, true ) !== $value ) { return false; }
					}
					return WPCMCP_Guard::state_hash( $source_state ) === WPCMCP_Guard::state_hash( $before ) && WPCMCP_Guard::state_hash( $after ) === WPCMCP_Guard::state_hash( $before );
				},
				'restore'       => static function () use ( &$created_id ) {
					if ( ! $created_id ) { return true; }
					return wp_delete_post( $created_id, true ) ? true : self::error( 'wpcmcp_duplicate_rollback_failed', __( 'The new draft could not be removed after the duplicate failed verification.', 'wp-control-mcp' ), 500 );
				},
			)
		);

		if ( is_wp_error( $result ) ) { return $result; }
		$meta_keys = $result['dry_run'] ? ( isset( $result['before']['meta_keys'] ) ? $result['before']['meta_keys'] : array() ) : array_keys( $copied_meta );
		sort( $meta_keys, SORT_STRING );
		$post = $created_id ? get_post( $created_id ) : null;
		$result['source_id']            = $source_id;
		$result['duplicate_title']      = $title;
		$result['duplicate_slug']       = $slug;
		$result['new_post_id']          = (int) $created_id;
		$result['status']               = $post ? (string) $post->post_status : '';
		$result['edit_url']             = $post ? admin_url( 'post.php?post=' . (int) $created_id . '&action=edit' ) : '';
		$result['elementor_editor_url'] = $post && array_key_exists( '_elementor_data', $copied_meta ) ? admin_url( 'post.php?post=' . (int) $created_id . '&action=elementor' ) : '';
		$result['copied_meta']          = array( 'count' => count( $meta_keys ), 'keys' => array_values( $meta_keys ) );
		$result['css_regenerated']      = (bool) $css_regenerated;
		return $result;
	}

	private static function load_source( $source_id ) {
		$post = $source_id ? get_post( $source_id ) : null;
		if ( ! $post || 'trash' === (string) $post->post_status || ! self::eligible_type( (string) $post->post_type ) ) {
			return self::error( 'wpcmcp_duplicate_source_not_found', __( 'An eligible page or post was not found.', 'wp-control-mcp' ), 404 );
		}
		// The kit holds the design of the whole site. A second one is never a page copy.
		if ( 'kit' === get_post_meta( $source_id, '_elementor_template_type', true ) ) {
			return self::error( 'wpcmcp_duplicate_source_not_found', __( 'An eligible page or post was not found.', 'wp-control-mcp' ), 404 );
		}
		if ( ! current_user_can( 'edit_post', $source_id ) ) {
			return self::error( 'wpcmcp_forbidden', __( 'You cannot edit this source page or post.', 'wp-control-mcp' ), 403 );
		}
		$object = function_exists( 'get_post_type_object' ) ? get_post_type_object( (string) $post->post_type ) : null;
		$create_cap = 'page' === $post->post_type ? 'edit_pages' : 'edit_posts';
		if ( is_object( $object ) && isset( $object->cap ) && isset( $object->cap->create_posts ) ) {
			$create_cap = (string) $object->cap->create_posts;
		}
		if ( '' === $create_cap || ! current_user_can( $create_cap ) ) {
			return self::error( 'wpcmcp_duplicate_create_forbidden', __( 'You cannot create a draft of this content type.', 'wp-control-mcp' ), 403 );
		}
		return $post;
	}

	private static function eligible_type( $post_type ) {
		if ( in_array( $post_type, array( 'page', 'post' ), true ) ) { return true; }
		if ( in_array( $post_type, array( 'attachment', 'revision', 'wpcmcp_audit', 'wpcmcp_checkpoint', 'wpcmcp_state_cp' ), true ) ) { return false; }
		$object = function_exists( 'get_post_type_object' ) ? get_post_type_object( $post_type ) : null;
		return is_object( $object ) && ! empty( $object->public ) && ! empty( $object->show_ui );
	}

	private static function source_state( $source_id ) {
		$post = self::load_source( $source_id );
		if ( is_wp_error( $post ) ) { return $post; }
		$meta = self::copyable_meta( $source_id );
		return array(
			'id'             => (int) $post->ID,
			'post_type'      => (string) $post->post_type,
			'status'         => (string) $post->post_status,
			'title'          => (string) $post->post_title,
			'slug'           => (string) $post->post_name,
			'parent_id'      => (int) $post->post_parent,
			'modified_gmt'   => (string) $post->post_modified_gmt,
			'content_hash'   => hash( 'sha256', (string) $post->post_content ),
			'excerpt_hash'   => hash( 'sha256', (string) $post->post_excerpt ),
			'meta_hash'      => WPCMCP_Guard::state_hash( $meta ),
			'meta_keys'      => array_keys( $meta ),
		);
	}

	private static function copyable_meta( $post_id ) {
		$keys = array_merge( self::CORE_META, self::ELEMENTOR_META, self::LAYOUT_META );
		if ( function_exists( 'get_post_custom_keys' ) ) {
			$stored = get_post_custom_keys( $post_id );
			foreach ( is_array( $stored ) ? $stored : array() as $key ) {
				if ( is_string( $key ) && self::safe_layout_meta_key( $key ) ) { $keys[] = $key; }
			}
		}
		$keys = array_values( array_unique( $keys ) );
		sort( $keys, SORT_STRING );
		$meta = array();
		foreach ( $keys as $key ) {
			if ( metadata_exists( 'post', $post_id, $key ) ) {
				$meta[ $key ] = get_post_meta( $post_id, $key, true );
			}
		}
		return $meta;
	}

	private static function safe_layout_meta_key( $key ) {
		if ( in_array( $key, array_merge( self::CORE_META, self::ELEMENTOR_META, self::LAYOUT_META ), true ) ) { return true; }
		if ( '' === $key || '_' === $key[0] || preg_match( '/(?:password|passwd|secret|token|api[_-]?key|credential|authorization|nonce|internal|wpml|transient|cache|checkpoint|lock|edit[-_]last)/i', $key ) ) {
			return false;
		}
		if ( ! preg_match( '/\A(?:site|ast|theme|adv|stick|header|footer)-[a-z0-9][a-z0-9_-]*\z/i', $key ) ) {
			return false;
		}
		return 1 === preg_match( '/(?:layout|sidebar|content|title|breadcrumb|featured|transparent|header|footer|stick|width|display|above|below|page-builder)/i', $key );
	}

	private static function regenerate_css( $post_id ) {
		if ( ! class_exists( '\\Elementor\\Core\\Files\\CSS\\Post' ) ) {
			return self::error( 'wpcmcp_elementor_css_unavailable', __( 'Elementor is active, but its CSS generator is unavailable.', 'wp-control-mcp' ), 503 );
		}
		try {
			$css = \Elementor\Core\Files\CSS\Post::create( (int) $post_id );
			if ( ! is_object( $css ) || ! is_callable( array( $css, 'update' ) ) ) {
				return self::error( 'wpcmcp_elementor_css_unavailable', __( 'Elementor is active, but its CSS generator is unavailable.', 'wp-control-mcp' ), 503 );
			}
			$css->update();
		} catch ( Throwable $error ) {
			return self::error( 'wpcmcp_elementor_css_failed', __( 'Elementor CSS could not be regenerated for the draft.', 'wp-control-mcp' ), 500 );
		}
		return true;
	}

	/**
	 * Saving filters text again, and for a user without unfiltered_html that strips embeds an administrator added. This writes
	 * the text already stored in the source unchanged. Text from the client must never go into $exact.
	 */
	private static function insert_draft( $post_data, $source, $exact_title ) {
		$exact = array(
			'post_content' => (string) $source->post_content,
			'post_excerpt' => (string) $source->post_excerpt,
		);
		if ( $exact_title ) { $exact['post_title'] = (string) $source->post_title; }
		$done = false;
		// The title is not compared: WordPress has already filtered it here.
		$filter = static function ( $data, $postarr ) use ( $post_data, $exact, &$done ) {
			if ( ! $done && empty( $postarr['ID'] ) && isset( $postarr['post_type'], $postarr['post_status'] ) && (string) $postarr['post_type'] === (string) $post_data['post_type'] && 'draft' === (string) $postarr['post_status'] ) {
				$done = true;
				$data = array_merge( $data, wp_slash( $exact ) );
			}
			return $data;
		};
		add_filter( 'wp_insert_post_data', $filter, PHP_INT_MAX, 2 );
		try {
			return wp_insert_post( wp_slash( $post_data ), true );
		} finally {
			remove_filter( 'wp_insert_post_data', $filter, PHP_INT_MAX );
		}
	}

	private static function slug_matches( $actual, $wanted ) {
		// WordPress keeps the slug of a draft empty until it is published.
		if ( '' === $wanted ) { return true; }
		if ( $actual === $wanted ) { return true; }
		return (bool) preg_match( '/\A' . preg_quote( $wanted, '/' ) . '-[0-9]+\z/', $actual );
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}
}
