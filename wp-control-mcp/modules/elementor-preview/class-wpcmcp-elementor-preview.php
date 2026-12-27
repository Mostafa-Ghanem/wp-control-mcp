<?php
/**
 * PV1: elementor-preview-check — render an Elementor page inside WordPress and inspect the result without returning HTML.
 * Task: docs/tasks/PV1.md
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Elementor_Preview {
	const POST_TYPES          = array( 'page', 'elementor_library' );
	const MAX_EXPECT_IDS      = 50;
	const MAX_EXPECT_TEXT     = 10;
	const MAX_MISSING_IDS     = 50;
	const MAX_MISSING_ATTS    = 50;
	const MAX_HEADING_LEVELS  = 30;
	const MAX_HEADING_ISSUES  = 10;
	const MAX_CACHE_HEADERS   = 10;
	const MAX_LIVE_BYTES      = 1048576; // 1 MB.
	const LIVE_TIMEOUT        = 8;
	const MAX_RESPONSE_BYTES  = 8192;
	const MAX_ECHO_TEXT_CHARS = 40;

	public static function abilities() {
		return array(
			array(
				'name'          => 'elementor-preview-check',
				'label'         => __( 'Check Elementor Preview Render', 'wp-control-mcp' ),
				'description'   => __( 'Render an Elementor page or template inside WordPress without returning HTML. Reports missing elements, expected text, alt/attachment/link/heading issues, CSS existence, PHP warnings, and optional live check for published pages.', 'wp-control-mcp' ),
				'mode'          => 'read',
				'capability'    => 'edit_pages',
				'callback'      => array( __CLASS__, 'preview_check' ),
				'input_schema'  => self::input_schema(),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'elementor', 'preview', 'render', 'check', 'css', 'live', 'headings', 'alt' ),
				'destructive'   => false,
				'idempotent'    => true,
			),
		);
	}

	public static function input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'post_id'     => array(
					'type'    => 'integer',
					'minimum' => 1,
				),
				'expect_ids'  => array(
					'type'     => 'array',
					'maxItems' => self::MAX_EXPECT_IDS,
					'items'    => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 64,
					),
				),
				'expect_text' => array(
					'type'     => 'array',
					'maxItems' => self::MAX_EXPECT_TEXT,
					'items'    => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 200,
					),
				),
				'check_live'  => array(
					'type' => 'boolean',
				),
				'preflight'   => array(
					'type'        => 'boolean',
					'description' => 'Also run the bounded candidate-render diagnostics before returning this preview check.',
				),
				'expected_template' => array(
					'type' => 'string',
					'enum' => WPCMCP_Elementor_Preflight::TEMPLATES,
				),
				'expected_sidebar' => array(
					'type' => 'string',
					'enum' => WPCMCP_Elementor_Preflight::SIDEBARS,
				),
			),
			'required'             => array( 'post_id' ),
			'additionalProperties' => false,
		);
	}

	public static function output_schema() {
		$expected_text_item = array(
			'type'                 => 'object',
			'properties'           => array(
				'text'  => array( 'type' => 'string' ),
				'found' => array( 'type' => 'boolean' ),
			),
			'required'             => array( 'text', 'found' ),
			'additionalProperties' => false,
		);

		return array(
			'type'                 => 'object',
			'properties'           => array(
				'post_id'             => array( 'type' => 'integer' ),
				'status'              => array( 'type' => 'string' ),
				'rendered'            => array( 'type' => 'boolean' ),
				'error_code'          => array( 'type' => 'string' ),
				'html_bytes'          => array( 'type' => 'integer' ),
				'elements_in_tree'    => array( 'type' => 'integer' ),
				'elements_in_html'    => array( 'type' => 'integer' ),
				'missing'             => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'expected_text'       => array(
					'type'  => 'array',
					'items' => $expected_text_item,
				),
				'images_without_alt'  => array( 'type' => 'integer' ),
				'missing_attachments' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'integer' ),
				),
				'empty_links'         => array( 'type' => 'integer' ),
				'headings'            => array(
					'type'                 => 'object',
					'properties'           => array(
						'in_order' => array( 'type' => 'boolean' ),
						'levels'   => array(
							'type'  => 'array',
							'items' => array( 'type' => 'integer' ),
						),
						'issues'   => array(
							'type'  => 'array',
							'items' => array( 'type' => 'string' ),
						),
					),
					'required'             => array( 'in_order', 'levels', 'issues' ),
					'additionalProperties' => false,
				),
				'css'                 => array(
					'type'                 => 'object',
					'properties'           => array(
						'exists'    => array( 'type' => 'boolean' ),
						'generated' => array( 'type' => 'boolean' ),
					),
					'required'             => array( 'exists', 'generated' ),
					'additionalProperties' => false,
				),
				'php_warnings'        => array( 'type' => 'integer' ),
				'edit_url'            => array( 'type' => 'string' ),
				'preview_url'         => array( 'type' => 'string' ),
				'limitations'         => array( 'type' => 'string' ),
				'live'                => array(
					'type'                 => array( 'object', 'null' ),
					'properties'           => array(
						'ok'                => array( 'type' => 'boolean' ),
						'status'            => array( 'type' => 'integer' ),
						'redirected'        => array( 'type' => 'boolean' ),
						'redirect_location' => array( 'type' => 'string' ),
						'error_code'        => array( 'type' => 'string' ),
						'cache_headers'     => array(
							'type'                 => 'object',
							'additionalProperties' => array( 'type' => 'string' ),
						),
						'expected_text'     => array(
							'type'  => 'array',
							'items' => $expected_text_item,
						),
					),
					'additionalProperties' => false,
				),
				'preflight'           => self::preflight_output_schema(),
			),
			'required'             => array(
				'post_id',
				'status',
				'rendered',
				'error_code',
				'html_bytes',
				'elements_in_tree',
				'elements_in_html',
				'missing',
				'expected_text',
				'images_without_alt',
				'missing_attachments',
				'empty_links',
				'headings',
				'css',
				'php_warnings',
				'edit_url',
				'preview_url',
				'limitations',
				'live',
			),
			'additionalProperties' => false,
		);
	}

	public static function preflight_output_schema() {
		return WPCMCP_Elementor_Preflight::output_schema();
	}

	/**
	 * Execute elementor-preview-check.
	 *
	 * @param array $input Validated input array.
	 * @return array|WP_Error
	 */
	public static function preview_check( $input ) {
		$input       = is_array( $input ) ? $input : array();
		$post_id     = isset( $input['post_id'] ) ? absint( $input['post_id'] ) : 0;
		$expect_ids  = isset( $input['expect_ids'] ) && is_array( $input['expect_ids'] ) ? array_slice( $input['expect_ids'], 0, self::MAX_EXPECT_IDS ) : array();
		$expect_text = isset( $input['expect_text'] ) && is_array( $input['expect_text'] ) ? array_slice( $input['expect_text'], 0, self::MAX_EXPECT_TEXT ) : array();
		$check_live  = ! empty( $input['check_live'] );
		$do_preflight = isset( $input['preflight'] ) && WPCMCP_Guard::flag( $input, 'preflight' );
		$preflight_options = array();
		foreach ( array( 'expected_template', 'expected_sidebar' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$preflight_options[ $key ] = $input[ $key ];
			}
		}

		$post = $post_id ? get_post( $post_id ) : null;
		if ( ! $post || ! in_array( (string) $post->post_type, self::POST_TYPES, true ) ) {
			return self::error( 'wpcmcp_page_not_found', __( 'Page or Elementor template not found.', 'wp-control-mcp' ), 404 );
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return self::error( 'wpcmcp_forbidden', __( 'You cannot access this Elementor document.', 'wp-control-mcp' ), 403 );
		}
		if ( $check_live && 'publish' !== (string) $post->post_status ) {
			return self::error( 'wpcmcp_preview_not_published', __( 'Live check is only allowed for published pages.', 'wp-control-mcp' ), 400 );
		}

		$document = self::get_document( $post_id );
		if ( is_wp_error( $document ) ) {
			return $document;
		}
		if ( method_exists( $document, 'is_built_with_elementor' ) && ! $document->is_built_with_elementor() ) {
			return self::error( 'wpcmcp_not_elementor_page', __( 'This page or template is not built with Elementor.', 'wp-control-mcp' ), 404 );
		}

		$raw_elements = method_exists( $document, 'get_elements_data' ) ? $document->get_elements_data() : array();
		$raw_elements = is_array( $raw_elements ) ? $raw_elements : array();

		$tree_info  = self::inspect_tree( $raw_elements );
		$css_before = self::css_exists( $post_id );
		$preflight  = null;
		if ( $do_preflight ) {
			$valid = WPCMCP_Elementor_Preflight::validate_options( $preflight_options );
			if ( is_wp_error( $valid ) ) {
				return $valid;
			}
			$state = null;
			if ( class_exists( 'WPCMCP_Elementor_Document' ) ) {
				$state = WPCMCP_Elementor_Document::state( $post_id );
				if ( is_wp_error( $state ) ) {
					return $state;
				}
			}
			$render = WPCMCP_Elementor_Preflight::render_candidate( $post, $raw_elements );
			$preflight = WPCMCP_Elementor_Preflight::inspect( $post, $raw_elements, $render, $preflight_options, $state );
		} else {
			$render = self::render_content( $post );
		}
		$css_after  = self::css_exists( $post_id );

		$analysis = self::analyze_html(
			$render['html'],
			$tree_info,
			$expect_ids,
			$expect_text
		);

		$live = null;
		if ( $check_live ) {
			$live = self::check_live_url( $post_id, $expect_text );
			if ( is_wp_error( $live ) ) {
				return $live;
			}
		}

		$result = array(
			'post_id'             => $post_id,
			'status'              => (string) $post->post_status,
			'rendered'            => (bool) $render['rendered'],
			'error_code'          => (string) $render['error_code'],
			'html_bytes'          => (int) strlen( $render['html'] ),
			'elements_in_tree'    => (int) count( $tree_info['all_ids'] ),
			'elements_in_html'    => (int) $analysis['elements_in_html'],
			'missing'             => $analysis['missing'],
			'expected_text'       => $analysis['expected_text'],
			'images_without_alt'  => (int) $analysis['images_without_alt'],
			'missing_attachments' => $analysis['missing_attachments'],
			'empty_links'         => (int) $analysis['empty_links'],
			'headings'            => $analysis['headings'],
			'css'                 => array(
				'exists'    => (bool) $css_after,
				'generated' => (bool) ( ! $css_before && $css_after ),
			),
			'php_warnings'        => (int) $render['php_warnings'],
			'edit_url'            => self::edit_url( $post_id, $document ),
			'preview_url'         => self::preview_url( $post ),
			'limitations'         => __( 'This check renders only the Elementor post content inside WordPress. It does not cover the theme header and footer, client-side scripts, or the visual layout.', 'wp-control-mcp' ),
			'live'                => $live,
		);
		if ( $do_preflight ) {
			$result['preflight'] = $preflight;
		}

		return self::enforce_size_budget( $result );
	}

	private static function get_document( $post_id ) {
		if (
			! class_exists( '\\Elementor\\Plugin' )
			|| ! isset( \Elementor\Plugin::$instance->documents )
			|| ! isset( \Elementor\Plugin::$instance->frontend )
			|| ! method_exists( \Elementor\Plugin::$instance->frontend, 'get_builder_content' )
		) {
			return self::error( 'wpcmcp_elementor_unavailable', __( 'Elementor runtime is unavailable.', 'wp-control-mcp' ), 503 );
		}
		$document = \Elementor\Plugin::$instance->documents->get( absint( $post_id ) );
		if ( ! $document ) {
			return self::error( 'wpcmcp_elementor_document_not_found', __( 'Elementor document not found.', 'wp-control-mcp' ), 404 );
		}
		if ( method_exists( $document, 'is_editable_by_current_user' ) && ! $document->is_editable_by_current_user() ) {
			return self::error( 'wpcmcp_elementor_document_forbidden', __( 'The Elementor document is not editable by the current user.', 'wp-control-mcp' ), 403 );
		}
		return $document;
	}

	/**
	 * Render via Elementor frontend, capturing warnings, discarding stray output,
	 * and restoring global $post and Elementor's current document in finally.
	 *
	 * @param WP_Post $post Target post object.
	 * @return array
	 */
	private static function render_content( $post ) {
		$post_id       = (int) $post->ID;
		$had_post      = array_key_exists( 'post', $GLOBALS );
		$previous_post = $had_post ? $GLOBALS['post'] : null;
		$documents     = \Elementor\Plugin::$instance->documents;
		$previous_doc  = ( is_object( $documents ) && method_exists( $documents, 'get_current' ) ) ? $documents->get_current() : null;
		$ob_level      = ob_get_level();
		$php_warnings  = 0;
		$html          = '';
		$rendered      = false;
		$error_code    = '';

		$GLOBALS['post'] = $post;
		if ( function_exists( 'setup_postdata' ) ) {
			setup_postdata( $post );
		}

		ob_start();
		$handler_installed = false;
		set_error_handler(
			static function ( $errno ) use ( &$php_warnings ) {
				if ( ! ( error_reporting() & $errno ) ) {
					return false;
				}
				if ( in_array( $errno, array( E_WARNING, E_NOTICE, E_USER_WARNING, E_USER_NOTICE, E_DEPRECATED, E_USER_DEPRECATED ), true ) ) {
					$php_warnings++;
					return true;
				}
				return false;
			}
		);
		$handler_installed = true;

		try {
			$raw_html = \Elementor\Plugin::$instance->frontend->get_builder_content( $post_id, true );
			$html     = is_string( $raw_html ) ? $raw_html : '';
			if ( '' !== trim( $html ) ) {
				$rendered = true;
			} else {
				$rendered   = false;
				$error_code = 'wpcmcp_elementor_empty_output';
			}
		} catch ( Throwable $error ) {
			unset( $error );
			$html       = '';
			$rendered   = false;
			$error_code = 'wpcmcp_elementor_render_exception';
		} finally {
			if ( $handler_installed ) {
				restore_error_handler();
			}
			while ( ob_get_level() > $ob_level ) {
				ob_end_clean();
			}
			if ( $had_post ) {
				$GLOBALS['post'] = $previous_post;
				if ( is_object( $previous_post ) && function_exists( 'setup_postdata' ) ) {
					setup_postdata( $previous_post );
				} elseif ( function_exists( 'wp_reset_postdata' ) ) {
					wp_reset_postdata();
				}
			} else {
				unset( $GLOBALS['post'] );
				if ( function_exists( 'wp_reset_postdata' ) ) {
					wp_reset_postdata();
				}
			}
			self::restore_elementor_document( $documents, $previous_doc );
		}

		return array(
			'html'         => $html,
			'rendered'     => $rendered,
			'error_code'   => $error_code,
			'php_warnings' => $php_warnings,
		);
	}

	private static function restore_elementor_document( $documents, $previous_doc ) {
		if ( ! is_object( $documents ) || ! method_exists( $documents, 'get_current' ) ) {
			return;
		}
		$attempts = 0;
		while ( $documents->get_current() !== $previous_doc && $attempts < 10 ) {
			$attempts++;
			if ( method_exists( $documents, 'restore_document' ) ) {
				$before = $documents->get_current();
				$documents->restore_document();
				if ( $documents->get_current() === $before ) {
					break;
				}
			} else {
				break;
			}
		}
		if ( $documents->get_current() !== $previous_doc && null !== $previous_doc && method_exists( $documents, 'switch_to_document' ) ) {
			$documents->switch_to_document( $previous_doc );
		}
	}

	private static function css_exists( $post_id ) {
		if ( class_exists( '\\Elementor\\Core\\Files\\CSS\\Post' ) ) {
			try {
				$css = \Elementor\Core\Files\CSS\Post::create( $post_id );
				if ( is_object( $css ) && method_exists( $css, 'get_path' ) ) {
					$path = $css->get_path();
					if ( is_string( $path ) && '' !== $path && is_file( $path ) ) {
						return true;
					}
				}
			} catch ( Throwable $error ) {
				unset( $error );
			}
		}
		$meta = get_post_meta( $post_id, '_elementor_css', true );
		return is_array( $meta ) && isset( $meta['status'] ) && in_array( (string) $meta['status'], array( 'file', 'inline' ), true );
	}

	public static function inspect_tree( $nodes ) {
		$info = array(
			'all_ids'        => array(),
			'widget_ids'     => array(),
			'widget_types'   => array(),
			'attachment_ids' => array(),
		);
		self::walk_tree( $nodes, $info );
		$info['all_ids']        = array_values( array_unique( $info['all_ids'] ) );
		$info['attachment_ids'] = array_values( array_unique( $info['attachment_ids'] ) );
		return $info;
	}

	private static function walk_tree( $nodes, &$info ) {
		if ( ! is_array( $nodes ) ) {
			return;
		}
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) {
				continue;
			}
			$id      = isset( $node['id'] ) ? trim( (string) $node['id'] ) : '';
			$el_type = isset( $node['elType'] ) ? (string) $node['elType'] : '';
			if ( '' !== $id ) {
				$info['all_ids'][] = $id;
				if ( ! empty( $node['widgetType'] ) || 'widget' === $el_type ) {
					$info['widget_ids'][ $id ] = true;
					$info['widget_types'][ $id ] = isset( $node['widgetType'] ) ? sanitize_key( (string) $node['widgetType'] ) : '';
				}
			}
			if ( isset( $node['settings'] ) && is_array( $node['settings'] ) ) {
				self::collect_tree_attachments( $node['settings'], '', $info['attachment_ids'] );
			}
			if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				self::walk_tree( $node['elements'], $info );
			}
		}
	}

	private static function collect_tree_attachments( $value, $parent_key, &$ids ) {
		if ( ! is_array( $value ) ) {
			return;
		}
		$image_keys = array( 'image', 'background_image', 'background_hover_image', 'selected_image', 'gallery', 'wp_gallery', 'carousel', 'slides' );
		if ( isset( $value['id'] ) && is_numeric( $value['id'] ) && (int) $value['id'] > 0 ) {
			if ( array_key_exists( 'url', $value ) || in_array( $parent_key, $image_keys, true ) ) {
				$ids[] = (int) $value['id'];
			}
		}
		foreach ( $value as $k => $item ) {
			if ( is_array( $item ) ) {
				$next_key = is_string( $k ) ? $k : $parent_key;
				self::collect_tree_attachments( $item, $next_key, $ids );
			}
		}
	}

	public static function analyze_html( $html, $tree_info, $expect_ids, $expect_text ) {
		$html_ids            = array();
		$empty_widget_ids    = array();
		$images_without_alt  = 0;
		$html_attachment_ids = array();
		$empty_links         = 0;
		$heading_levels      = array();

		if ( '' !== trim( $html ) ) {
			if ( class_exists( 'DOMDocument' ) ) {
				$dom_stats           = self::analyze_html_dom( $html, $tree_info['widget_ids'] );
				$html_ids            = $dom_stats['html_ids'];
				$empty_widget_ids    = $dom_stats['empty_widget_ids'];
				$images_without_alt  = $dom_stats['images_without_alt'];
				$html_attachment_ids = $dom_stats['attachment_ids'];
				$empty_links         = $dom_stats['empty_links'];
				$heading_levels      = $dom_stats['heading_levels'];
			} else {
				$rx_stats            = self::analyze_html_regex( $html );
				$html_ids            = $rx_stats['html_ids'];
				$images_without_alt  = $rx_stats['images_without_alt'];
				$html_attachment_ids = $rx_stats['attachment_ids'];
				$empty_links         = $rx_stats['empty_links'];
				$heading_levels      = $rx_stats['heading_levels'];
			}
		}

		$check_ids = array_values( array_unique( array_merge( $tree_info['all_ids'], $expect_ids ) ) );
		$missing   = array();
		foreach ( $check_ids as $id ) {
			if ( ! isset( $html_ids[ $id ] ) || isset( $empty_widget_ids[ $id ] ) ) {
				$missing[] = (string) $id;
				if ( count( $missing ) >= self::MAX_MISSING_IDS ) {
					break;
				}
			}
		}

		$all_att_ids = array_values( array_unique( array_merge( $tree_info['attachment_ids'], $html_attachment_ids ) ) );
		sort( $all_att_ids, SORT_NUMERIC );
		$missing_attachments = array();
		foreach ( $all_att_ids as $att_id ) {
			$att = get_post( $att_id );
			if ( ! $att || 'attachment' !== (string) $att->post_type || 'trash' === (string) $att->post_status ) {
				$missing_attachments[] = (int) $att_id;
				if ( count( $missing_attachments ) >= self::MAX_MISSING_ATTS ) {
					break;
				}
			}
		}

		return array(
			'elements_in_html'    => count( $html_ids ),
			'missing'             => $missing,
			'expected_text'       => self::match_expected_text( $html, $expect_text ),
			'images_without_alt'  => $images_without_alt,
			'missing_attachments' => $missing_attachments,
			'empty_links'         => $empty_links,
			'headings'            => self::evaluate_headings( $heading_levels ),
		);
	}

	private static function analyze_html_dom( $html, $widget_ids ) {
		$html_ids           = array();
		$empty_widget_ids   = array();
		$images_without_alt = 0;
		$attachment_ids     = array();
		$empty_links        = 0;
		$heading_levels     = array();

		$dom   = new DOMDocument( '1.0', 'UTF-8' );
		$prev  = libxml_use_internal_errors( true );
		$flags = 0;
		foreach ( array( 'LIBXML_HTML_NOIMPLIED', 'LIBXML_HTML_NODEFDTD', 'LIBXML_NOERROR', 'LIBXML_NOWARNING', 'LIBXML_NONET' ) as $const ) {
			if ( defined( $const ) ) {
				$flags |= constant( $const );
			}
		}
		$dom->loadHTML( '<?xml encoding="UTF-8"><div>' . $html . '</div>', $flags );
		libxml_clear_errors();
		libxml_use_internal_errors( $prev );

		$elements = $dom->getElementsByTagName( '*' );
		foreach ( $elements as $el ) {
			if ( ! ( $el instanceof DOMElement ) ) {
				continue;
			}
			$tag = strtolower( $el->tagName );

			if ( $el->hasAttribute( 'data-id' ) ) {
				$data_id = trim( (string) $el->getAttribute( 'data-id' ) );
				if ( '' !== $data_id ) {
					$html_ids[ $data_id ] = true;
					$class_attr           = ' ' . (string) $el->getAttribute( 'class' ) . ' ';
					$is_widget            = isset( $widget_ids[ $data_id ] ) || false !== strpos( $class_attr, ' elementor-widget ' );
					if ( $is_widget && ! self::dom_node_has_content( $el ) ) {
						$empty_widget_ids[ $data_id ] = true;
					}
				}
			}

			if ( 'img' === $tag ) {
				$alt = $el->hasAttribute( 'alt' ) ? trim( (string) $el->getAttribute( 'alt' ) ) : '';
				if ( '' === $alt ) {
					$images_without_alt++;
				}
				$img_class = (string) $el->getAttribute( 'class' );
				if ( preg_match_all( '/\bwp-image-(\d+)\b/', $img_class, $matches ) ) {
					foreach ( $matches[1] as $att_id ) {
						$att_int = (int) $att_id;
						if ( $att_int > 0 ) {
							$attachment_ids[] = $att_int;
						}
					}
				}
			} elseif ( 'a' === $tag ) {
				$href       = $el->hasAttribute( 'href' ) ? trim( (string) $el->getAttribute( 'href' ) ) : '';
				$bad_href   = '' === $href || '#' === $href || 0 === stripos( $href, 'javascript:' );
				$has_label  = '' !== trim( (string) $el->textContent )
					|| '' !== trim( (string) $el->getAttribute( 'aria-label' ) )
					|| '' !== trim( (string) $el->getAttribute( 'title' ) )
					|| $el->getElementsByTagName( 'img' )->length > 0
					|| $el->getElementsByTagName( 'svg' )->length > 0;
				if ( $bad_href || ! $has_label ) {
					$empty_links++;
				}
			} elseif ( 2 === strlen( $tag ) && 'h' === $tag[0] && $tag[1] >= '1' && $tag[1] <= '6' ) {
				$heading_levels[] = (int) $tag[1];
			}
		}

		return array(
			'html_ids'           => $html_ids,
			'empty_widget_ids'   => $empty_widget_ids,
			'images_without_alt' => $images_without_alt,
			'attachment_ids'     => $attachment_ids,
			'empty_links'        => $empty_links,
			'heading_levels'     => $heading_levels,
		);
	}

	private static function dom_node_has_content( DOMElement $el ) {
		$target = $el;
		foreach ( $el->childNodes as $child ) {
			if ( $child instanceof DOMElement ) {
				$class_attr = ' ' . (string) $child->getAttribute( 'class' ) . ' ';
				if ( false !== strpos( $class_attr, ' elementor-widget-container ' ) ) {
					$target = $child;
					break;
				}
			}
		}
		if ( '' !== trim( str_replace( "\xC2\xA0", ' ', (string) $target->textContent ) ) ) {
			return true;
		}
		foreach ( $target->childNodes as $child ) {
			if ( $child instanceof DOMElement ) {
				return true;
			}
		}
		return false;
	}

	private static function analyze_html_regex( $html ) {
		$html_ids           = array();
		$images_without_alt = 0;
		$attachment_ids     = array();
		$empty_links        = 0;
		$heading_levels     = array();

		if ( preg_match_all( '/\bdata-id\s*=\s*["\']([^"\']+)["\']/i', $html, $m ) ) {
			foreach ( $m[1] as $id ) {
				$id = trim( $id );
				if ( '' !== $id ) {
					$html_ids[ $id ] = true;
				}
			}
		}
		if ( preg_match_all( '/<img\b[^>]*>/i', $html, $imgs ) ) {
			foreach ( $imgs[0] as $img ) {
				if ( ! preg_match( '/\balt\s*=\s*["\']([^"\']*)["\']/i', $img, $alt_m ) || '' === trim( $alt_m[1] ) ) {
					$images_without_alt++;
				}
				if ( preg_match_all( '/\bwp-image-(\d+)\b/', $img, $att_m ) ) {
					foreach ( $att_m[1] as $att_id ) {
						if ( (int) $att_id > 0 ) {
							$attachment_ids[] = (int) $att_id;
						}
					}
				}
			}
		}
		if ( preg_match_all( '/<a\b([^>]*)>(.*?)<\/a>/is', $html, $links, PREG_SET_ORDER ) ) {
			foreach ( $links as $link ) {
				$attrs     = $link[1];
				$inner     = trim( strip_tags( $link[2] ) );
				$href      = preg_match( '/\bhref\s*=\s*["\']([^"\']*)["\']/i', $attrs, $hm ) ? trim( $hm[1] ) : '';
				$bad_href  = '' === $href || '#' === $href || 0 === stripos( $href, 'javascript:' );
				$has_label = '' !== $inner || false !== stripos( $link[2], '<img' ) || false !== stripos( $attrs, 'aria-label=' );
				if ( $bad_href || ! $has_label ) {
					$empty_links++;
				}
			}
		}
		if ( preg_match_all( '/<h([1-6])\b/i', $html, $hm ) ) {
			foreach ( $hm[1] as $lvl ) {
				$heading_levels[] = (int) $lvl;
			}
		}

		return array(
			'html_ids'           => $html_ids,
			'images_without_alt' => $images_without_alt,
			'attachment_ids'     => $attachment_ids,
			'empty_links'        => $empty_links,
			'heading_levels'     => $heading_levels,
		);
	}

	private static function evaluate_headings( $levels ) {
		$in_order = true;
		$issues   = array();
		$h1_count = 0;
		$prev     = 0;

		foreach ( $levels as $level ) {
			$level = (int) $level;
			if ( 1 === $level ) {
				$h1_count++;
				if ( $h1_count > 1 ) {
					$in_order = false;
					$issues[] = 'Multiple h1 headings found.';
				}
			}
			if ( $prev > 0 && $level > $prev + 1 ) {
				$in_order = false;
				$issues[] = sprintf( 'Skipped heading level: h%d to h%d.', $prev, $level );
			}
			$prev = $level;
		}

		return array(
			'in_order' => $in_order,
			'levels'   => array_slice( $levels, 0, self::MAX_HEADING_LEVELS ),
			'issues'   => array_slice( array_values( array_unique( $issues ) ), 0, self::MAX_HEADING_ISSUES ),
		);
	}

	private static function match_expected_text( $html, $expect_text ) {
		if ( array() === $expect_text ) {
			return array();
		}
		$plain = self::html_to_normalized_text( $html );
		$out   = array();
		foreach ( $expect_text as $needle_raw ) {
			$needle_clean = self::normalize_text( (string) $needle_raw );
			$found        = false;
			if ( '' !== $needle_clean && '' !== $plain ) {
				$found = function_exists( 'mb_stripos' )
					? false !== mb_stripos( $plain, $needle_clean, 0, 'UTF-8' )
					: false !== stripos( $plain, $needle_clean );
			}
			$out[] = array(
				'text'  => self::truncate_text( sanitize_text_field( (string) $needle_raw ), self::MAX_ECHO_TEXT_CHARS ),
				'found' => $found,
			);
		}
		return $out;
	}

	private static function html_to_normalized_text( $html ) {
		$clean = preg_replace( '#<(script|style)\b[^>]*>.*?</\1>#is', ' ', (string) $html );
		$clean = strip_tags( is_string( $clean ) ? $clean : '' );
		return self::normalize_text( $clean );
	}

	private static function normalize_text( $text ) {
		$decoded = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$decoded = str_replace( "\xC2\xA0", ' ', $decoded );
		$decoded = preg_replace( '/\s+/u', ' ', $decoded );
		return trim( is_string( $decoded ) ? $decoded : '' );
	}

	private static function check_live_url( $post_id, $expect_text ) {
		$permalink = get_permalink( $post_id );
		if ( ! is_string( $permalink ) || '' === $permalink || ! preg_match( '#^https?://#i', $permalink ) ) {
			return self::error( 'wpcmcp_preview_no_permalink', __( 'This page does not have a valid permalink.', 'wp-control-mcp' ), 400 );
		}
		if ( ! function_exists( 'wp_safe_remote_get' ) ) {
			return self::error( 'wpcmcp_http_unavailable', __( 'WordPress HTTP client is unavailable.', 'wp-control-mcp' ), 503 );
		}

		$response = wp_safe_remote_get(
			$permalink,
			array(
				'timeout'             => self::LIVE_TIMEOUT,
				'redirection'         => 0,
				'limit_response_size' => self::MAX_LIVE_BYTES,
			)
		);

		if ( is_wp_error( $response ) ) {
			return array(
				'ok'                => false,
				'status'            => 0,
				'redirected'        => false,
				'redirect_location' => '',
				'error_code'        => 'wpcmcp_live_fetch_failed',
				'cache_headers'     => array(),
				'expected_text'     => self::match_expected_text( '', $expect_text ),
			);
		}

		$status      = (int) wp_remote_retrieve_response_code( $response );
		$raw_headers = wp_remote_retrieve_headers( $response );
		$headers     = self::normalize_headers( $raw_headers );
		$redirected  = $status >= 300 && $status < 400;
		$location    = $redirected && isset( $headers['location'] ) ? self::sanitize_header_value( $headers['location'], 200 ) : '';
		$body        = (string) wp_remote_retrieve_body( $response );
		if ( strlen( $body ) > self::MAX_LIVE_BYTES ) {
			$body = substr( $body, 0, self::MAX_LIVE_BYTES );
		}

		return array(
			'ok'                => $status >= 200 && $status < 300,
			'status'            => $status,
			'redirected'        => $redirected,
			'redirect_location' => $location,
			'error_code'        => '',
			'cache_headers'     => self::extract_cache_headers( $headers ),
			'expected_text'     => $redirected ? self::match_expected_text( '', $expect_text ) : self::match_expected_text( $body, $expect_text ),
		);
	}

	private static function normalize_headers( $raw_headers ) {
		$out = array();
		if ( is_array( $raw_headers ) || $raw_headers instanceof Traversable ) {
			foreach ( $raw_headers as $k => $v ) {
				$key = strtolower( trim( (string) $k ) );
				if ( '' === $key ) {
					continue;
				}
				if ( is_array( $v ) ) {
					$v = implode( ', ', array_map( 'strval', $v ) );
				}
				$out[ $key ] = (string) $v;
			}
		}
		return $out;
	}

	private static function extract_cache_headers( $headers ) {
		$out = array();
		foreach ( $headers as $key => $val ) {
			if ( preg_match( '/^(x-litespeed-|x-qc-|x-rocket-|x-wp-rocket-)/i', $key ) || 'x-cache' === $key ) {
				$out[ $key ] = self::sanitize_header_value( $val, 120 );
				if ( count( $out ) >= self::MAX_CACHE_HEADERS ) {
					break;
				}
			}
		}
		return $out;
	}

	private static function sanitize_header_value( $value, $max_len ) {
		$clean = preg_replace( '/[\r\n\t]+/', ' ', strip_tags( (string) $value ) );
		$clean = trim( is_string( $clean ) ? $clean : '' );
		if ( strlen( $clean ) > $max_len ) {
			$clean = substr( $clean, 0, $max_len );
		}
		return $clean;
	}

	private static function edit_url( $post_id, $document ) {
		if ( is_object( $document ) && method_exists( $document, 'get_edit_url' ) ) {
			$url = $document->get_edit_url();
			if ( is_string( $url ) && '' !== $url ) {
				return esc_url_raw( $url );
			}
		}
		if ( function_exists( 'admin_url' ) ) {
			return esc_url_raw( admin_url( 'post.php?post=' . $post_id . '&action=elementor' ) );
		}
		return esc_url_raw( home_url( '/wp-admin/post.php?post=' . $post_id . '&action=elementor' ) );
	}

	private static function preview_url( $post ) {
		if ( function_exists( 'get_preview_post_link' ) ) {
			$url = get_preview_post_link( $post );
			if ( is_string( $url ) && '' !== $url ) {
				return esc_url_raw( $url );
			}
		}
		return '';
	}

	private static function enforce_size_budget( $result ) {
		$encoded = wp_json_encode( $result );
		if ( is_string( $encoded ) && strlen( $encoded ) < self::MAX_RESPONSE_BYTES ) {
			return $result;
		}
		$result['missing']             = array_slice( $result['missing'], 0, 10 );
		$result['missing_attachments'] = array_slice( $result['missing_attachments'], 0, 10 );
		$result['headings']['levels']  = array_slice( $result['headings']['levels'], 0, 10 );
		$result['headings']['issues']  = array_slice( $result['headings']['issues'], 0, 3 );
		if ( is_array( $result['live'] ) && isset( $result['live']['cache_headers'] ) ) {
			$result['live']['cache_headers'] = array_slice( $result['live']['cache_headers'], 0, 4, true );
		}
		foreach ( array( 24, 12, 6, 0 ) as $max_chars ) {
			$encoded = wp_json_encode( $result );
			if ( is_string( $encoded ) && strlen( $encoded ) < self::MAX_RESPONSE_BYTES ) {
				return $result;
			}
			$result['expected_text'] = self::shorten_expected_text_items( $result['expected_text'], $max_chars );
			if ( is_array( $result['live'] ) && isset( $result['live']['expected_text'] ) ) {
				$result['live']['expected_text'] = self::shorten_expected_text_items( $result['live']['expected_text'], $max_chars );
			}
		}
		return $result;
	}

	private static function shorten_expected_text_items( $items, $max_chars ) {
		if ( ! is_array( $items ) ) {
			return array();
		}
		foreach ( $items as $idx => $item ) {
			if ( is_array( $item ) && isset( $item['text'] ) ) {
				$items[ $idx ]['text'] = $max_chars > 0 ? self::truncate_text( (string) $item['text'], $max_chars ) : '';
			}
		}
		return $items;
	}

	private static function truncate_text( $text, $max_chars ) {
		$text = (string) $text;
		if ( $max_chars <= 0 || '' === $text ) {
			return '';
		}
		if ( function_exists( 'mb_strlen' ) && function_exists( 'mb_substr' ) ) {
			if ( mb_strlen( $text, 'UTF-8' ) <= $max_chars ) {
				return $text;
			}
			return mb_substr( $text, 0, max( 1, $max_chars - 3 ), 'UTF-8' ) . '...';
		}
		$chars = preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $chars ) ) {
			return strlen( $text ) <= $max_chars ? $text : substr( $text, 0, max( 1, $max_chars - 3 ) ) . '...';
		}
		if ( count( $chars ) <= $max_chars ) {
			return $text;
		}
		return implode( '', array_slice( $chars, 0, max( 1, $max_chars - 3 ) ) ) . '...';
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}
}
