<?php
/**
 * Shared Elementor layout convention detector for site-matched page creation,
 * site context hints, and preflight checks.
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Elementor_Layout {
	const MAX_SAMPLE          = 24;
	const MIN_OBSERVATIONS    = 3;
	const MAX_DATA_BYTES      = 524288;
	const MAX_TOP_LEVEL_NODES = 64;

	const KNOWN_TEMPLATES  = array( 'default', 'elementor_theme', 'elementor_header_footer', 'elementor_canvas' );
	const MODES            = array( 'container', 'section', 'mixed', 'unknown' );
	const TEMPLATE_SOURCES = array( 'site_pages', 'kit', 'default' );

	const ASTRA_SIDEBAR_VALUES      = array( 'no-sidebar', 'left-sidebar', 'right-sidebar' );
	const ASTRA_CONTENT_LAYOUT_KEYS = array(
		'ast-site-content-layout' => array( 'normal-width-container', 'narrow-width-container', 'full-width-container' ),
		'site-content-layout'     => array( 'boxed-container', 'content-boxed-container', 'plain-container', 'page-builder' ),
	);

	/**
	 * Detect the site's Elementor page template, Astra layout hints, and container/section mode.
	 *
	 * @param string $language Optional WPML language code to prefer before a single bounded sitewide fallback.
	 * @return array
	 */
	public static function detect( $language = '' ) {
		$language = is_string( $language ) ? trim( $language ) : '';

		if ( ! self::is_elementor_active() ) {
			return array(
				'template'          => 'default',
				'template_source'   => 'default',
				'mode'              => 'unknown',
				'containers_active' => false,
				'sidebar'           => null,
				'content_layout'    => null,
				'astra_meta'        => array(),
				'sample_count'      => 0,
				'language'          => '',
			);
		}

		$containers_active = self::containers_active();
		$recognized        = self::recognized_templates();
		$all_ids           = self::fetch_sample_ids();

		$sample_ids         = $all_ids;
		$effective_language = '';
		$template_result    = null;

		if ( '' !== $language && defined( 'ICL_SITEPRESS_VERSION' ) && ! empty( $all_ids ) ) {
			$lang_ids = self::filter_ids_by_wpml_language( $all_ids, $language );
			if ( count( $lang_ids ) >= self::MIN_OBSERVATIONS ) {
				$lang_template = self::resolve_template( $lang_ids, $recognized );
				if ( 'site_pages' === $lang_template['source'] ) {
					$sample_ids         = $lang_ids;
					$effective_language = $language;
					$template_result    = $lang_template;
				}
			}
		}

		if ( null === $template_result ) {
			$template_result = self::resolve_template( $sample_ids, $recognized );
		}

		$astra = self::detect_astra_hints( $sample_ids, $template_result['template'] );
		$mode  = self::detect_mode( $sample_ids, $containers_active );

		return array(
			'template'          => $template_result['template'],
			'template_source'   => $template_result['source'],
			'mode'              => $mode,
			'containers_active' => $containers_active,
			'sidebar'           => $astra['sidebar'],
			'content_layout'    => $astra['content_layout'],
			'astra_meta'        => $astra['meta'],
			'sample_count'      => count( $sample_ids ),
			'language'          => $effective_language,
		);
	}

	/**
	 * Whether Elementor runtime reports containers as active.
	 *
	 * @return bool
	 */
	public static function containers_active() {
		if ( class_exists( '\\Elementor\\Plugin' ) && isset( \Elementor\Plugin::$instance ) && is_object( \Elementor\Plugin::$instance ) ) {
			if (
				isset( \Elementor\Plugin::$instance->elements_manager )
				&& is_object( \Elementor\Plugin::$instance->elements_manager )
				&& method_exists( \Elementor\Plugin::$instance->elements_manager, 'get_element_types' )
			) {
				try {
					return is_object( \Elementor\Plugin::$instance->elements_manager->get_element_types( 'container' ) );
				} catch ( Throwable $error ) {
					return false;
				}
			}
			if (
				isset( \Elementor\Plugin::$instance->experiments )
				&& is_object( \Elementor\Plugin::$instance->experiments )
				&& method_exists( \Elementor\Plugin::$instance->experiments, 'is_feature_active' )
			) {
				return (bool) \Elementor\Plugin::$instance->experiments->is_feature_active( 'container' );
			}
		}

		$option = get_option( 'elementor_experiment-container', '' );
		if ( 'active' === $option ) {
			return true;
		}
		if ( 'inactive' === $option ) {
			return false;
		}
		if ( defined( 'ELEMENTOR_VERSION' ) ) {
			return version_compare( (string) ELEMENTOR_VERSION, '3.16', '>=' );
		}
		return false;
	}

	/**
	 * Whether the active theme is Astra or an Astra child theme.
	 *
	 * @return bool
	 */
	public static function is_astra_theme() {
		if ( function_exists( 'wp_get_theme' ) ) {
			$theme = wp_get_theme();
			if ( is_object( $theme ) ) {
				$stylesheet = method_exists( $theme, 'get_stylesheet' ) ? strtolower( (string) $theme->get_stylesheet() ) : '';
				$template   = method_exists( $theme, 'get_template' ) ? strtolower( (string) $theme->get_template() ) : '';
				if ( 'astra' === $stylesheet || 'astra' === $template ) {
					return true;
				}
				$parent = method_exists( $theme, 'parent' ) ? $theme->parent() : false;
				if ( is_object( $parent ) && method_exists( $parent, 'get_stylesheet' ) && 'astra' === strtolower( (string) $parent->get_stylesheet() ) ) {
					return true;
				}
				return false;
			}
		}

		$stylesheet = strtolower( (string) get_option( 'stylesheet', '' ) );
		$template   = strtolower( (string) get_option( 'template', '' ) );
		return 'astra' === $stylesheet || 'astra' === $template;
	}

	/**
	 * Recognized page templates from the active theme/Elementor, or the known fallback list.
	 *
	 * @return array
	 */
	public static function recognized_templates() {
		if ( function_exists( 'wp_get_theme' ) ) {
			$theme = wp_get_theme();
			if ( is_object( $theme ) && method_exists( $theme, 'get_page_templates' ) ) {
				$registered = $theme->get_page_templates( null, 'page' );
				if ( is_array( $registered ) && ! empty( $registered ) ) {
					$recognized = array( 'default' );
					foreach ( array_keys( $registered ) as $slug ) {
						if ( is_string( $slug ) && '' !== trim( $slug ) ) {
							$recognized[] = $slug;
						}
					}
					return array_values( array_unique( $recognized ) );
				}
			}
		}
		return self::KNOWN_TEMPLATES;
	}

	/**
	 * Whether Astra sidebar/content layout meta applies to the given page template.
	 *
	 * @param string $template Page template slug.
	 * @return bool
	 */
	public static function is_astra_compatible_template( $template ) {
		return ! in_array( (string) $template, array( 'elementor_canvas', 'elementor_header_footer', 'elementor_theme' ), true );
	}

	private static function is_elementor_active() {
		if ( defined( 'ELEMENTOR_VERSION' ) ) {
			return true;
		}
		return class_exists( '\\Elementor\\Plugin' ) && isset( \Elementor\Plugin::$instance ) && is_object( \Elementor\Plugin::$instance );
	}

	private static function fetch_sample_ids() {
		$exclude = array();
		$front   = absint( get_option( 'page_on_front', 0 ) );
		$posts   = absint( get_option( 'page_for_posts', 0 ) );
		if ( $front > 0 ) {
			$exclude[] = $front;
		}
		if ( $posts > 0 && $posts !== $front ) {
			$exclude[] = $posts;
		}

		$args = array(
			'post_type'              => 'page',
			'post_status'            => 'publish',
			'posts_per_page'         => self::MAX_SAMPLE,
			'orderby'                => array(
				'date' => 'DESC',
				'ID'   => 'DESC',
			),
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'has_password'           => false,
			'meta_key'               => '_elementor_edit_mode',
			'meta_value'             => 'builder',
			'suppress_filters'       => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		);
		if ( ! empty( $exclude ) ) {
			$args['post__not_in'] = $exclude;
		}

		$query = new WP_Query( $args );
		$raw   = isset( $query->posts ) && is_array( $query->posts ) ? $query->posts : array();

		$has_batched_meta = function_exists( 'update_meta_cache' );
		$ids              = array();
		foreach ( $raw as $item ) {
			$id = is_object( $item ) && isset( $item->ID ) ? (int) $item->ID : (int) $item;
			if ( $id <= 0 || in_array( $id, $exclude, true ) ) {
				continue;
			}
			// In real WordPress, WP_Query enforces has_password => false in SQL; in stubs without update_meta_cache, check in memory.
			if ( ! $has_batched_meta ) {
				$post = get_post( $id );
				if ( ! $post || '' !== (string) $post->post_password ) {
					continue;
				}
			}
			$ids[] = $id;
			if ( count( $ids ) >= self::MAX_SAMPLE ) {
				break;
			}
		}

		if ( $has_batched_meta && ! empty( $ids ) ) {
			update_meta_cache( 'post', $ids );
		}

		return $ids;
	}

	private static function filter_ids_by_wpml_language( $ids, $language ) {
		$matched = array();
		foreach ( $ids as $id ) {
			$details = apply_filters(
				'wpml_element_language_details',
				null,
				array(
					'element_id'   => (int) $id,
					'element_type' => 'page',
				)
			);
			if ( is_object( $details ) ) {
				$details = get_object_vars( $details );
			}
			if ( is_array( $details ) && isset( $details['language_code'] ) && (string) $details['language_code'] === $language ) {
				$matched[] = $id;
			}
		}
		return $matched;
	}

	private static function resolve_template( $sample_ids, $recognized ) {
		$total = count( $sample_ids );
		if ( $total >= self::MIN_OBSERVATIONS ) {
			$counts = array();
			foreach ( $sample_ids as $id ) {
				$tpl = trim( (string) get_post_meta( $id, '_wp_page_template', true ) );
				if ( '' === $tpl || 'default' === $tpl ) {
					continue;
				}
				if ( ! in_array( $tpl, $recognized, true ) ) {
					continue;
				}
				$counts[ $tpl ] = isset( $counts[ $tpl ] ) ? $counts[ $tpl ] + 1 : 1;
			}
			foreach ( $counts as $tpl => $count ) {
				if ( $count * 2 > $total ) {
					return array(
						'template' => $tpl,
						'source'   => 'site_pages',
					);
				}
			}
		}

		$kit_template = self::kit_default_template( $recognized );
		if ( '' !== $kit_template ) {
			return array(
				'template' => $kit_template,
				'source'   => 'kit',
			);
		}

		return array(
			'template' => 'default',
			'source'   => 'default',
		);
	}

	/**
	 * The template that a page set to "default" gets from the active kit, or "default" for the theme's own.
	 *
	 * @return string
	 */
	public static function default_template() {
		$template = self::kit_default_template( self::recognized_templates() );
		return '' !== $template ? $template : 'default';
	}

	private static function kit_default_template( $recognized ) {
		$kit_id = absint( get_option( 'elementor_active_kit', 0 ) );
		if ( $kit_id <= 0 ) {
			return '';
		}
		$settings = get_post_meta( $kit_id, '_elementor_page_settings', true );
		if ( ! is_array( $settings ) || ! isset( $settings['default_page_template'] ) || ! is_string( $settings['default_page_template'] ) ) {
			return '';
		}
		$tpl = trim( $settings['default_page_template'] );
		if ( '' === $tpl || 'default' === $tpl || ! in_array( $tpl, $recognized, true ) ) {
			return '';
		}
		return $tpl;
	}

	private static function detect_astra_hints( $sample_ids, $resolved_template ) {
		$empty = array(
			'sidebar'        => null,
			'content_layout' => null,
			'meta'           => array(),
		);
		if ( ! self::is_astra_theme() || ! self::is_astra_compatible_template( $resolved_template ) ) {
			return $empty;
		}
		$total = count( $sample_ids );
		if ( $total < self::MIN_OBSERVATIONS ) {
			return $empty;
		}

		$meta    = array();
		$sidebar = self::strict_majority_meta( $sample_ids, 'site-sidebar-layout', self::ASTRA_SIDEBAR_VALUES, $total );
		if ( null !== $sidebar ) {
			$meta['site-sidebar-layout'] = $sidebar;
		}

		$content_layout = null;
		foreach ( self::ASTRA_CONTENT_LAYOUT_KEYS as $meta_key => $allowed_values ) {
			$winner = self::strict_majority_meta( $sample_ids, $meta_key, $allowed_values, $total );
			if ( null !== $winner ) {
				$content_layout    = $winner;
				$meta[ $meta_key ] = $winner;
				break;
			}
		}

		return array(
			'sidebar'        => $sidebar,
			'content_layout' => $content_layout,
			'meta'           => $meta,
		);
	}

	private static function strict_majority_meta( $sample_ids, $meta_key, $allowed_values, $total ) {
		$counts = array();
		foreach ( $sample_ids as $id ) {
			$val = trim( (string) get_post_meta( $id, $meta_key, true ) );
			if ( '' === $val || ! in_array( $val, $allowed_values, true ) ) {
				continue;
			}
			$counts[ $val ] = isset( $counts[ $val ] ) ? $counts[ $val ] + 1 : 1;
		}
		foreach ( $counts as $val => $count ) {
			if ( $count * 2 > $total ) {
				return $val;
			}
		}
		return null;
	}

	private static function detect_mode( $sample_ids, $containers_active ) {
		if ( ! $containers_active ) {
			return 'section';
		}

		$container_pages = 0;
		$section_pages   = 0;
		foreach ( $sample_ids as $id ) {
			$raw = get_post_meta( $id, '_elementor_data', true );
			if ( ! is_string( $raw ) || '' === $raw || strlen( $raw ) > self::MAX_DATA_BYTES ) {
				continue;
			}
			$nodes = json_decode( $raw, true );
			if ( ! is_array( $nodes ) ) {
				continue;
			}
			$has_container = false;
			$has_section   = false;
			$inspected     = 0;
			foreach ( $nodes as $node ) {
				if ( ++$inspected > self::MAX_TOP_LEVEL_NODES ) {
					break;
				}
				if ( ! is_array( $node ) || ! isset( $node['elType'] ) || ! is_string( $node['elType'] ) ) {
					continue;
				}
				if ( 'container' === $node['elType'] ) {
					$has_container = true;
				} elseif ( 'section' === $node['elType'] ) {
					$has_section = true;
				}
				if ( $has_container && $has_section ) {
					break;
				}
			}
			if ( $has_container ) {
				$container_pages++;
			}
			if ( $has_section ) {
				$section_pages++;
			}
		}

		if ( $container_pages > 0 && $section_pages > 0 ) {
			return 'mixed';
		}
		if ( $section_pages > 0 && 0 === $container_pages ) {
			return 'section';
		}
		return 'container';
	}
}
