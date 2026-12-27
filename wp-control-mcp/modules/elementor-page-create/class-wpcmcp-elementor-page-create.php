<?php
/**
 * EL3: elementor-page-create: create a draft page that opens in Elementor.
 * Task: docs/tasks/EL3.md
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Elementor_Page_Create {
	const ABILITY_NAME = 'elementor-page-create';
	const FULL_NAME    = 'grenada-wp-control/elementor-page-create';
	const CAPABILITY   = 'edit_pages';
	const TEMPLATES       = array( 'default', 'elementor_theme', 'elementor_header_footer', 'elementor_canvas' );
	const INPUT_TEMPLATES = array( 'auto', 'default', 'elementor_theme', 'elementor_header_footer', 'elementor_canvas' );
	const STARTERS        = array( 'none', 'container' );

	public static function boot() {
		add_filter( 'wpcmcp_guardrail_targets', array( __CLASS__, 'register_guardrail_targets' ) );
	}

	public static function register_guardrail_targets( $targets ) {
		$targets                    = is_array( $targets ) ? $targets : array();
		$targets[ self::FULL_NAME ] = static function () {
			return array(
				'posts' => array(),
				'types' => array( 'page' ),
				'areas' => array(),
			);
		};
		return $targets;
	}

	public static function abilities() {
		return array(
			array(
				'name'          => self::ABILITY_NAME,
				'label'         => 'Create Elementor Page Draft',
				'description'   => 'Create a draft page ready to open in Elementor. Defaults to template: auto (matches the site convention or active kit, falling back to default; pass template: default to force WordPress default). Supports optional hide_title, optional empty starter container (default none), and optional WPML language. Always creates a draft; never publishes. Start with dry_run: true to get expected_state_hash. After a write, state_hash is that of the new Elementor document, so elementor-edit can use it as expected_state_hash without another dry run.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'create' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array(
						'title'      => array(
							'type'        => 'string',
							'minLength'   => 1,
							'description' => 'Page title.',
						),
						'slug'       => array(
							'type'        => 'string',
							'maxLength'   => 200,
							'description' => 'Optional page slug.',
						),
						'parent_id'  => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'description' => 'Optional parent page ID (0 for none). Must be an existing editable page not in Trash.',
						),
						'template'   => array(
							'type'        => 'string',
							'enum'        => self::INPUT_TEMPLATES,
							'description' => 'Page template: auto (default; matches site convention or active kit, falling back to default), default, elementor_theme, elementor_header_footer, or elementor_canvas.',
						),
						'hide_title' => array(
							'type'        => 'boolean',
							'description' => 'Hide the theme page title via Elementor page settings. Defaults to false.',
						),
						'starter'    => array(
							'type'        => 'string',
							'enum'        => self::STARTERS,
							'description' => 'Initial layout: none (empty) or container (one empty Elementor container with a server-generated ID). Defaults to none.',
						),
						'language'   => array(
							'type'        => 'string',
							'minLength'   => 1,
							'maxLength'   => 35,
							'description' => 'Optional active WPML language code. Refused when WPML is inactive or the code is unknown.',
						),
					),
					array( 'title' )
				),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'elementor', 'page', 'create', 'draft', 'template', 'container' ),
				'destructive'   => false,
				'idempotent'    => false,
			),
		);
	}

	public static function create( $input = array() ) {
		$input = is_array( $input ) ? $input : array();

		$cap_check = self::check_create_permission();
		if ( is_wp_error( $cap_check ) ) {
			return $cap_check;
		}
		if ( ! class_exists( 'WPCMCP_Elementor_Document' ) || ! class_exists( 'WPCMCP_Elementor_Support' ) ) {
			return self::error( 'wpcmcp_elementor_document_unavailable', __( 'The Elementor document module is not available.', 'wp-control-mcp' ), 503 );
		}
		if ( ! class_exists( '\\Elementor\\Plugin' ) || ! isset( \Elementor\Plugin::$instance->documents ) ) {
			return self::error( 'wpcmcp_elementor_unavailable', __( 'Elementor runtime is unavailable.', 'wp-control-mcp' ), 503 );
		}

		$validated = self::validate_input( $input );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}

		$raw_title          = $validated['title'];
		$titles             = $validated['titles'];
		$slug               = $validated['slug'];
		$parent_id          = $validated['parent_id'];
		$requested_template = $validated['template'];
		$hide_title         = $validated['hide_title'];
		$starter            = $validated['starter'];
		$language           = $validated['language'];
		$wpml_type          = $validated['wpml_type'];
		$created_id         = 0;
		$starter_elements   = array();
		$doc_state          = null;
		$resolved_meta      = array(
			'template'        => 'auto' === $requested_template ? 'default' : $requested_template,
			'template_source' => 'auto' === $requested_template ? 'default' : 'explicit',
			'layout_mode'     => 'unknown',
			'layout_hints'    => array(),
		);

		$result = WPCMCP_Guard::run_write(
			array(
				'ability'       => self::ABILITY_NAME,
				'operation'     => 'create',
				// Matches WPCMCP_Guardrail_Targets::resource() Layer 2 check for post_type "page".
				'resource_type' => 'content-create',
				'resource_id'   => 'page:' . hash( 'sha256', $titles[0] ),
				'input'         => $input,
				'read'          => static function () use ( $titles, $requested_template, $language, &$resolved_meta ) {
					return self::read_guard_state( $titles, $requested_template, $language, $resolved_meta );
				},
				'apply'         => static function ( $before ) use ( $raw_title, $titles, $slug, $parent_id, $hide_title, $starter, $language, $wpml_type, &$created_id, &$starter_elements ) {
					return self::apply_create( $raw_title, $titles, $slug, $parent_id, $before['template'], $before['layout_hints'], $hide_title, $starter, $language, $wpml_type, $created_id, $starter_elements );
				},
				'verify'        => static function ( $after, $before ) use ( $titles, $slug, $parent_id, $hide_title, $starter, $language, &$created_id, &$starter_elements, &$doc_state ) {
					return self::verify_create( $after, $before, $created_id, $titles, $slug, $parent_id, $before['template'], $before['layout_hints'], $hide_title, $starter, $language, $starter_elements, $doc_state );
				},
				'restore'       => static function () use ( &$created_id ) {
					// Delete only the draft created by this call.
					if ( ! $created_id ) {
						return true;
					}
					return wp_delete_post( $created_id, true ) ? true : self::error( 'wpcmcp_elementor_page_rollback_failed', __( 'The new draft could not be removed after the write failed.', 'wp-control-mcp' ), 500 );
				},
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$applied = ! empty( $result['applied'] );
		if ( $applied && is_array( $doc_state ) ) {
			$result['state_hash'] = WPCMCP_Guard::state_hash( $doc_state );
		}

		$result['page_id']              = $applied ? (int) $created_id : 0;
		$result['status']               = $applied ? 'draft' : '';
		$result['edit_url']             = $applied ? admin_url( 'post.php?post=' . (int) $created_id . '&action=edit' ) : '';
		$result['elementor_editor_url'] = $applied ? self::editor_url( $created_id ) : '';
		$result['template']             = $resolved_meta['template'];
		$result['template_source']      = $resolved_meta['template_source'];
		$result['layout_mode']          = $resolved_meta['layout_mode'];
		$result['layout_hints']         = $resolved_meta['layout_hints'];
		$result['hide_title']           = $hide_title;
		$result['starter']              = $starter;
		$result['language']             = $language;

		// An empty PHP array encodes as a JSON list, but these are objects in the output schema.
		foreach ( array( 'before', 'after' ) as $side ) {
			if ( isset( $result[ $side ]['layout_hints'] ) && array() === $result[ $side ]['layout_hints'] ) {
				$result[ $side ]['layout_hints'] = new stdClass();
			}
		}
		if ( array() === $result['layout_hints'] ) {
			$result['layout_hints'] = new stdClass();
		}

		return $result;
	}

	private static function check_create_permission() {
		$object     = get_post_type_object( 'page' );
		$create_cap = is_object( $object ) && isset( $object->cap->create_posts ) ? (string) $object->cap->create_posts : '';
		if ( '' === $create_cap || ! current_user_can( $create_cap ) ) {
			return self::error( 'wpcmcp_forbidden', __( 'You cannot create pages.', 'wp-control-mcp' ), 403 );
		}
		return true;
	}

	private static function validate_input( $input ) {
		$raw_title = isset( $input['title'] ) && is_string( $input['title'] ) ? $input['title'] : '';
		$titles    = self::stored_title_forms( $raw_title );
		if ( '' === $titles[0] ) {
			return self::error( 'wpcmcp_title_required', __( 'The title is empty after WordPress cleans it.', 'wp-control-mcp' ), 400 );
		}

		$slug = '';
		if ( array_key_exists( 'slug', $input ) ) {
			if ( ! is_string( $input['slug'] ) ) {
				return self::error( 'wpcmcp_slug_invalid', __( 'The slug must be a string.', 'wp-control-mcp' ), 400 );
			}
			if ( '' !== $input['slug'] ) {
				$slug = sanitize_title( $input['slug'] );
				if ( '' === $slug ) {
					return self::error( 'wpcmcp_slug_invalid', __( 'The slug is empty after WordPress cleans it.', 'wp-control-mcp' ), 400 );
				}
			}
		}

		$parent_id = 0;
		if ( array_key_exists( 'parent_id', $input ) ) {
			if ( ! is_int( $input['parent_id'] ) || $input['parent_id'] < 0 ) {
				return self::error( 'wpcmcp_parent_not_found', __( 'The parent must be an existing page that is not in Trash.', 'wp-control-mcp' ), 400 );
			}
			$parent_id = $input['parent_id'];
			if ( $parent_id > 0 ) {
				$parent = get_post( $parent_id );
				if ( ! $parent || 'page' !== (string) $parent->post_type || 'trash' === (string) $parent->post_status ) {
					return self::error( 'wpcmcp_parent_not_found', __( 'The parent must be an existing page that is not in Trash.', 'wp-control-mcp' ), 400 );
				}
				if ( ! current_user_can( 'edit_post', $parent_id ) ) {
					return self::error( 'wpcmcp_parent_forbidden', __( 'You cannot use this parent page.', 'wp-control-mcp' ), 403 );
				}
			}
		}

		$template = 'auto';
		if ( array_key_exists( 'template', $input ) ) {
			if ( ! is_string( $input['template'] ) || ! in_array( $input['template'], self::INPUT_TEMPLATES, true ) ) {
				return self::error( 'wpcmcp_invalid_template', __( 'Unknown page template. Use auto, default, elementor_theme, elementor_header_footer, or elementor_canvas.', 'wp-control-mcp' ), 400 );
			}
			$template = $input['template'];
		}

		$hide_title = false;
		if ( array_key_exists( 'hide_title', $input ) ) {
			if ( ! is_bool( $input['hide_title'] ) ) {
				return self::error( 'wpcmcp_invalid_hide_title', __( 'hide_title must be a boolean.', 'wp-control-mcp' ), 400 );
			}
			$hide_title = $input['hide_title'];
		}

		$starter = 'none';
		if ( array_key_exists( 'starter', $input ) ) {
			if ( ! is_string( $input['starter'] ) || ! in_array( $input['starter'], self::STARTERS, true ) ) {
				return self::error( 'wpcmcp_invalid_starter', __( 'Unknown starter layout. Use none or container.', 'wp-control-mcp' ), 400 );
			}
			$starter = $input['starter'];
		}
		if ( 'container' === $starter && ! self::container_registered() ) {
			return self::error( 'wpcmcp_elementor_container_inactive', __( 'The container element is not active in Elementor on this site, so the editor would not show the starter. Use starter none.', 'wp-control-mcp' ), 409 );
		}

		$language  = '';
		$wpml_type = '';
		if ( array_key_exists( 'language', $input ) ) {
			if ( ! is_string( $input['language'] ) || '' === trim( $input['language'] ) ) {
				return self::error( 'wpcmcp_wpml_language_unknown', __( 'The language code is not active in WPML.', 'wp-control-mcp' ), 400 );
			}
			$language = $input['language'];
			$codes    = self::active_language_codes();
			if ( is_wp_error( $codes ) ) {
				return $codes;
			}
			if ( ! in_array( $language, $codes, true ) ) {
				return self::error( 'wpcmcp_wpml_language_unknown', __( 'The language code is not active in WPML.', 'wp-control-mcp' ), 400 );
			}
			$wpml_type = self::wpml_element_type( 'page' );
			if ( '' === $wpml_type ) {
				return self::error( 'wpcmcp_wpml_element_type_unavailable', __( 'WPML did not provide an element type for pages.', 'wp-control-mcp' ), 503 );
			}
		}

		return array(
			'title'      => $raw_title,
			'titles'     => $titles,
			'slug'       => $slug,
			'parent_id'  => $parent_id,
			'template'   => $template,
			'hide_title' => $hide_title,
			'starter'    => $starter,
			'language'   => $language,
			'wpml_type'  => $wpml_type,
		);
	}

	private static function read_guard_state( $titles, $requested_template, $language, &$resolved_meta ) {
		if ( 'auto' === $requested_template && class_exists( 'WPCMCP_Elementor_Layout' ) ) {
			$detected                         = WPCMCP_Elementor_Layout::detect( $language );
			$resolved_meta['template']        = $detected['template'];
			$resolved_meta['template_source'] = $detected['template_source'];
			$resolved_meta['layout_mode']     = $detected['mode'];
			$resolved_meta['layout_hints']    = $detected['astra_meta'];
		} else {
			$resolved_meta['template']        = 'auto' === $requested_template ? 'default' : $requested_template;
			$resolved_meta['template_source'] = 'auto' === $requested_template ? 'default' : 'explicit';
			$resolved_meta['layout_mode']     = class_exists( 'WPCMCP_Elementor_Layout' ) ? ( WPCMCP_Elementor_Layout::containers_active() ? 'container' : 'section' ) : ( self::container_registered() ? 'container' : 'section' );
			$resolved_meta['layout_hints']    = array();
		}

		return array(
			'matching_ids' => self::matching_ids( $titles ),
			'template'     => $resolved_meta['template'],
			'layout_hints' => $resolved_meta['layout_hints'],
		);
	}

	private static function apply_create( $raw_title, $titles, $slug, $parent_id, $template, $layout_hints, $hide_title, $starter, $language, $wpml_type, &$created_id, &$starter_elements ) {
		$post_data = array(
			'post_type'   => 'page',
			'post_status' => 'draft',
			'post_title'  => $raw_title,
		);
		if ( '' !== $slug ) {
			$post_data['post_name'] = $slug;
		}
		if ( $parent_id > 0 ) {
			$post_data['post_parent'] = $parent_id;
		}

		// A hook of another plugin can throw while WordPress inserts. The ID is then never returned, but the draft exists.
		$listener = static function ( $new_status, $old_status, $post ) use ( $titles, &$created_id ) {
			if ( ! $created_id && 'new' === $old_status && 'draft' === $new_status && 'page' === $post->post_type && in_array( (string) $post->post_title, $titles, true ) ) {
				$created_id = (int) $post->ID;
			}
		};
		add_action( 'transition_post_status', $listener, PHP_INT_MIN, 3 );
		try {
			$id = wp_insert_post( wp_slash( $post_data ), true );
		} finally {
			remove_filter( 'transition_post_status', $listener, PHP_INT_MIN );
		}
		if ( is_wp_error( $id ) || ! $id ) {
			return is_wp_error( $id ) ? $id : self::error( 'wpcmcp_page_create_failed', __( 'WordPress did not create the draft page.', 'wp-control-mcp' ), 500 );
		}
		$created_id = (int) $id;

		if ( '' !== $language ) {
			do_action(
				'wpml_set_element_language_details',
				array(
					'element_id'           => $created_id,
					'element_type'         => $wpml_type,
					'trid'                 => false,
					'language_code'        => $language,
					'source_language_code' => null,
				)
			);
		}

		$document = WPCMCP_Elementor_Support::get_document( $created_id );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		if ( ! method_exists( $document, 'set_is_built_with_elementor' ) || ! method_exists( $document, 'save' ) ) {
			return self::error( 'wpcmcp_elementor_unavailable', __( 'Elementor document API is incomplete.', 'wp-control-mcp' ), 503 );
		}

		$settings = array( 'template' => $template );
		if ( $hide_title ) {
			$settings['hide_title'] = 'yes';
		}

		try {
			$document->set_is_built_with_elementor( true );
			$saved = $document->save( array( 'settings' => $settings ) );
		} catch ( Throwable $error ) {
			return self::error( 'wpcmcp_elementor_save_failed', __( 'Elementor failed while initializing the draft page.', 'wp-control-mcp' ), 500 );
		}
		if ( ! $saved ) {
			return self::error( 'wpcmcp_elementor_save_failed', __( 'Elementor did not confirm the draft page save.', 'wp-control-mcp' ), 500 );
		}

		if ( is_array( $layout_hints ) ) {
			foreach ( $layout_hints as $meta_key => $meta_value ) {
				update_post_meta( $created_id, $meta_key, wp_slash( (string) $meta_value ) );
			}
		}

		if ( 'container' === $starter ) {
			$starter_elements = array(
				array(
					'id'       => self::generate_element_id(),
					'elType'   => 'container',
					'settings' => array(),
					'elements' => array(),
					'isInner'  => false,
				),
			);
			$saved_elements = WPCMCP_Elementor_Support::save_exact( $created_id, $starter_elements );
			if ( is_wp_error( $saved_elements ) ) {
				return $saved_elements;
			}
		}

		return true;
	}

	private static function verify_create( $after, $before, $created_id, $titles, $slug, $parent_id, $template, $layout_hints, $hide_title, $starter, $language, $starter_elements, &$doc_state ) {
		$post = $created_id ? get_post( $created_id ) : null;
		if ( ! $post || 'page' !== (string) $post->post_type || 'draft' !== (string) $post->post_status ) {
			return false;
		}
		$after_ids  = isset( $after['matching_ids'] ) && is_array( $after['matching_ids'] ) ? $after['matching_ids'] : array();
		$before_ids = isset( $before['matching_ids'] ) && is_array( $before['matching_ids'] ) ? $before['matching_ids'] : array();
		if ( ! in_array( $created_id, $after_ids, true ) || in_array( $created_id, $before_ids, true ) ) {
			return false;
		}
		if ( ! in_array( (string) $post->post_title, $titles, true ) ) {
			return false;
		}
		if ( $parent_id > 0 && (int) $post->post_parent !== $parent_id ) {
			return false;
		}
		if ( '' !== $slug && ! self::slug_matches( (string) $post->post_name, $slug ) ) {
			return false;
		}

		// Required Elementor and page template metadata.
		if ( 'builder' !== (string) get_post_meta( $created_id, '_elementor_edit_mode', true ) ) {
			return false;
		}
		if ( '' === (string) get_post_meta( $created_id, '_elementor_template_type', true ) ) {
			return false;
		}
		if ( '' === (string) get_post_meta( $created_id, '_elementor_version', true ) ) {
			return false;
		}
		if ( $template !== (string) get_post_meta( $created_id, '_wp_page_template', true ) ) {
			return false;
		}
		if ( is_array( $layout_hints ) ) {
			foreach ( $layout_hints as $meta_key => $meta_value ) {
				if ( (string) $meta_value !== (string) get_post_meta( $created_id, $meta_key, true ) ) {
					return false;
				}
			}
		}
		if ( $hide_title ) {
			$page_settings = get_post_meta( $created_id, '_elementor_page_settings', true );
			if ( ! is_array( $page_settings ) || ! isset( $page_settings['hide_title'] ) || 'yes' !== $page_settings['hide_title'] ) {
				return false;
			}
		}

		if ( 'container' === $starter ) {
			$raw      = WPCMCP_Elementor_Support::get_raw_data( $created_id );
			$expected = WPCMCP_Elementor_Support::as_stored( $starter_elements );
			if ( is_wp_error( $raw ) || is_wp_error( $expected ) || $raw !== $expected ) {
				return false;
			}
		}

		if ( '' !== $language ) {
			$details = self::wpml_element_details( $created_id, 'page' );
			if ( ! is_array( $details ) || (string) $details['language_code'] !== $language ) {
				return false;
			}
		}

		$state = WPCMCP_Elementor_Document::state( $created_id );
		if ( is_wp_error( $state ) || ! is_array( $state ) ) {
			return false;
		}
		$doc_state = $state;
		return true;
	}

	private static function editor_url( $post_id ) {
		$document = WPCMCP_Elementor_Support::get_document( $post_id );
		if ( ! is_wp_error( $document ) && method_exists( $document, 'get_edit_url' ) ) {
			$url = $document->get_edit_url();
			if ( is_string( $url ) && '' !== $url ) {
				return $url;
			}
		}
		return admin_url( 'post.php?post=' . (int) $post_id . '&action=elementor' );
	}

	/** Elementor registers the container only while that feature is active. It is off by default on sites older than 3.16. */
	private static function container_registered() {
		$manager = isset( \Elementor\Plugin::$instance->elements_manager ) ? \Elementor\Plugin::$instance->elements_manager : null;
		if ( ! is_object( $manager ) || ! method_exists( $manager, 'get_element_types' ) ) {
			return false;
		}
		try {
			return is_object( $manager->get_element_types( 'container' ) );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	private static function generate_element_id() {
		return substr( hash( 'sha256', wp_generate_uuid4() ), 0, 7 );
	}

	private static function stored_title_forms( $value ) {
		$text = (string) $value;
		if ( function_exists( 'sanitize_post_field' ) ) {
			$text = (string) wp_unslash( sanitize_post_field( 'post_title', wp_slash( $text ), 0, 'db' ) );
		} else {
			$text = sanitize_text_field( $text );
		}
		$encoded = function_exists( 'wp_encode_emoji' ) ? (string) wp_encode_emoji( $text ) : $text;
		return array_values( array_unique( array( $text, $encoded ) ) );
	}

	private static function matching_ids( $titles ) {
		$ids = array();
		foreach ( array_unique( $titles ) as $title ) {
			$posts = get_posts(
				array(
					'post_type'              => 'page',
					'post_status'            => array( 'publish', 'future', 'draft', 'pending', 'private', 'trash' ),
					// WP_Query removes slashes from title.
					'title'                  => wp_slash( $title ),
					'posts_per_page'         => -1,
					// WPML would hide the other languages.
					'suppress_filters'       => true,
					'update_post_meta_cache' => false,
					'update_post_term_cache' => false,
				)
			);
			foreach ( $posts as $post ) {
				// The database compares without case and accents.
				if ( (string) $post->post_title === $title ) {
					$ids[] = (int) $post->ID;
				}
			}
		}
		$ids = array_values( array_unique( $ids ) );
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	private static function slug_matches( $actual, $wanted ) {
		if ( $actual === $wanted ) {
			return true;
		}
		return (bool) preg_match( '/\A' . preg_quote( $wanted, '/' ) . '-[0-9]+\z/', $actual );
	}

	private static function active_language_codes() {
		if ( ! defined( 'ICL_SITEPRESS_VERSION' ) ) {
			return self::error( 'wpcmcp_wpml_inactive', __( 'WPML is not active on this site.', 'wp-control-mcp' ), 409 );
		}
		$raw = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) );
		if ( ! is_array( $raw ) || ! $raw ) {
			return self::error( 'wpcmcp_wpml_languages_unavailable', __( 'WPML did not return its active languages.', 'wp-control-mcp' ), 503 );
		}
		$codes = array();
		foreach ( $raw as $key => $row ) {
			$code = is_object( $row ) && isset( $row->language_code ) ? $row->language_code : ( is_array( $row ) && isset( $row['language_code'] ) ? $row['language_code'] : null );
			if ( ! is_scalar( $code ) || '' === (string) $code ) {
				$code = $key;
			}
			if ( is_string( $code ) && '' !== $code ) {
				$codes[] = $code;
			}
		}
		return $codes ? array_values( array_unique( $codes ) ) : self::error( 'wpcmcp_wpml_languages_unavailable', __( 'WPML did not return its active languages.', 'wp-control-mcp' ), 503 );
	}

	private static function wpml_element_type( $post_type ) {
		$type = apply_filters( 'wpml_element_type', (string) $post_type );
		return is_string( $type ) ? $type : '';
	}

	private static function wpml_element_details( $post_id, $post_type ) {
		$details = apply_filters(
			'wpml_element_language_details',
			null,
			array(
				'element_id'   => (int) $post_id,
				'element_type' => (string) $post_type,
			)
		);
		if ( is_object( $details ) ) {
			$details = get_object_vars( $details );
		}
		if ( ! is_array( $details ) ) {
			return null;
		}
		return array(
			'trid'                 => isset( $details['trid'] ) ? $details['trid'] : 0,
			'language_code'        => isset( $details['language_code'] ) ? $details['language_code'] : '',
			'source_language_code' => array_key_exists( 'source_language_code', $details ) ? $details['source_language_code'] : null,
		);
	}

	private static function layout_hints_schema() {
		$content_keys = class_exists( 'WPCMCP_Elementor_Layout' ) ? WPCMCP_Elementor_Layout::ASTRA_CONTENT_LAYOUT_KEYS : array();
		$sidebar_vals = class_exists( 'WPCMCP_Elementor_Layout' ) ? WPCMCP_Elementor_Layout::ASTRA_SIDEBAR_VALUES : array( 'no-sidebar', 'left-sidebar', 'right-sidebar' );
		$properties   = array(
			'site-sidebar-layout' => array( 'type' => 'string', 'enum' => $sidebar_vals ),
		);
		foreach ( $content_keys as $key => $values ) {
			$properties[ $key ] = array( 'type' => 'string', 'enum' => $values );
		}
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'additionalProperties' => false,
		);
	}

	private static function guard_state_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'matching_ids' => array( 'type' => 'array', 'items' => array( 'type' => 'integer' ) ),
				'template'     => array( 'type' => 'string', 'minLength' => 1 ),
				'layout_hints' => self::layout_hints_schema(),
			),
			'required'             => array( 'matching_ids', 'template', 'layout_hints' ),
			'additionalProperties' => false,
		);
	}

	private static function output_schema() {
		$modes = class_exists( 'WPCMCP_Elementor_Layout' ) ? WPCMCP_Elementor_Layout::MODES : array( 'container', 'section', 'mixed', 'unknown' );
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'applied'              => array( 'type' => 'boolean' ),
				'dry_run'              => array( 'type' => 'boolean' ),
				'state_hash'           => array( 'type' => 'string' ),
				'checkpoint_id'        => array( 'type' => 'integer' ),
				'audit_request_id'     => array( 'type' => 'string' ),
				'before'               => self::guard_state_schema(),
				'after'                => self::guard_state_schema(),
				'page_id'              => array( 'type' => 'integer', 'minimum' => 0 ),
				'status'               => array( 'type' => 'string' ),
				'edit_url'             => array( 'type' => 'string' ),
				'elementor_editor_url' => array( 'type' => 'string' ),
				'template'             => array( 'type' => 'string', 'minLength' => 1 ),
				'template_source'      => array( 'type' => 'string', 'enum' => array( 'explicit', 'site_pages', 'kit', 'default' ) ),
				'layout_mode'          => array( 'type' => 'string', 'enum' => $modes ),
				'layout_hints'         => self::layout_hints_schema(),
				'hide_title'           => array( 'type' => 'boolean' ),
				'starter'              => array( 'type' => 'string', 'enum' => self::STARTERS ),
				'language'             => array( 'type' => 'string' ),
			),
			'required'             => array(
				'applied',
				'dry_run',
				'state_hash',
				'checkpoint_id',
				'audit_request_id',
				'before',
				'after',
				'page_id',
				'status',
				'edit_url',
				'elementor_editor_url',
				'template',
				'template_source',
				'layout_mode',
				'layout_hints',
				'hide_title',
				'starter',
				'language',
			),
			'additionalProperties' => false,
		);
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}
}
