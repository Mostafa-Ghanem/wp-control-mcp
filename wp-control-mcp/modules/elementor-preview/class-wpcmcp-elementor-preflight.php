<?php
/** PV2: bounded diagnostics for a request-local Elementor candidate render. */

defined( 'ABSPATH' ) || exit;

/**
 * Elementor calls these methods on the CSS object even when the renderer was
 * asked not to print CSS. This request-local adapter prevents a candidate tree
 * from enqueueing or generating the live document's CSS.
 */
final class WPCMCP_Elementor_Preflight_Css_Adapter {
	public function enqueue() {}
	public function print_css() {}
}

final class WPCMCP_Elementor_Preflight {
	const MAX_HTML_BYTES  = 524288;
	const MAX_ASSET_PROBES = 5;
	const ASSET_TIMEOUT    = 0.6;
	const ASSET_BUDGET     = 3.0;
	const ASSET_BYTES      = 1024;
	const RENDER_BUDGET    = 3.0;
	const MAX_WIDGETS      = 500;
	const TEMPLATES        = array( 'default', 'elementor_theme', 'elementor_header_footer', 'elementor_canvas' );
	const SIDEBARS         = array( 'default', 'no-sidebar', 'left-sidebar', 'right-sidebar', 'both-sidebars', 'narrow-left-sidebar', 'narrow-right-sidebar' );

	public static function output_schema() {
		$check = array(
			'type'                 => 'object',
			'properties'           => array( 'status' => array( 'type' => 'string', 'enum' => array( 'pass', 'fail', 'inconclusive' ) ), 'code' => array( 'type' => 'string' ), 'count' => array( 'type' => 'integer' ) ),
			'required'             => array( 'status', 'code', 'count' ),
			'additionalProperties' => false,
		);
		$check_properties = array();
		foreach ( array( 'render', 'diagnostics', 'widgets', 'css', 'assets', 'layout' ) as $key ) {
			$check_properties[ $key ] = $check;
		}
		$checks = array( 'type' => 'object', 'properties' => $check_properties, 'required' => array( 'render', 'diagnostics', 'widgets', 'css', 'assets' ), 'additionalProperties' => false );
		$count_properties = array();
		foreach ( array( 'elements', 'widgets', 'missing_widgets', 'php_diagnostics', 'assets_probed', 'assets_blocked' ) as $key ) {
			$count_properties[ $key ] = array( 'type' => 'integer' );
		}
		$asset_properties = array();
		foreach ( array( 'probed', 'blocked', 'skipped_external', 'skipped_unsupported', 'budget_exhausted' ) as $key ) {
			$asset_properties[ $key ] = array( 'type' => 'integer' );
		}
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'status'         => array( 'type' => 'string', 'enum' => array( 'pass', 'fail', 'inconclusive' ) ),
				'code'           => array( 'type' => 'string' ),
				'elementor_hash' => array( 'type' => 'string' ),
				'checks'         => $checks,
				'counts'         => array( 'type' => 'object', 'properties' => $count_properties, 'required' => array_keys( $count_properties ), 'additionalProperties' => false ),
				'assets'         => array( 'type' => 'object', 'properties' => $asset_properties, 'required' => array_keys( $asset_properties ), 'additionalProperties' => false ),
				'layout'         => array( 'type' => 'object', 'properties' => array( 'template' => array( 'type' => 'string' ), 'sidebar' => array( 'type' => 'string' ), 'mode' => array( 'type' => 'string' ) ), 'required' => array( 'template', 'sidebar', 'mode' ), 'additionalProperties' => false ),
			),
			'required'             => array( 'status', 'code', 'elementor_hash', 'checks', 'counts', 'assets', 'layout' ),
			'additionalProperties' => false,
		);
	}

	public static function validate_options( $options ) {
		$options = is_array( $options ) ? $options : array();
		if ( isset( $options['expected_template'] ) && ! in_array( (string) $options['expected_template'], self::TEMPLATES, true ) ) {
			return self::error( 'wpcmcp_preflight_template_invalid', __( 'The expected template is not supported by Elementor preflight.', 'wp-control-mcp' ), 400 );
		}
		if ( isset( $options['expected_sidebar'] ) && ! in_array( (string) $options['expected_sidebar'], self::SIDEBARS, true ) ) {
			return self::error( 'wpcmcp_preflight_sidebar_invalid', __( 'The expected sidebar is not supported by Elementor preflight.', 'wp-control-mcp' ), 400 );
		}
		return true;
	}

	/** Render only the supplied tree and restore request-local state in every exit path. */
	public static function render_candidate( $post, $elements ) {
		if ( ! is_object( $post ) || empty( $post->ID ) || ! is_array( $elements ) ) {
			return self::render_result( '', false, 'wpcmcp_preflight_candidate_invalid' );
		}
		if (
			! class_exists( '\Elementor\Plugin' )
			|| ! isset( \Elementor\Plugin::$instance->frontend )
			|| ! is_callable( array( \Elementor\Plugin::$instance->frontend, 'get_builder_content' ) )
			|| ! isset( \Elementor\Plugin::$instance->documents )
		) {
			return self::render_result( '', false, 'wpcmcp_preflight_renderer_unavailable' );
		}

		$post_id       = (int) $post->ID;
		$documents     = \Elementor\Plugin::$instance->documents;
		$had_post      = array_key_exists( 'post', $GLOBALS );
		$previous_post = $had_post ? $GLOBALS['post'] : null;
		$previous_doc  = is_object( $documents ) && is_callable( array( $documents, 'get_current' ) ) ? $documents->get_current() : null;
		$filter_seen   = false;
		$css_isolated  = false;
		$warnings      = array( 'warning' => 0, 'notice' => 0, 'deprecated' => 0 );
		$html          = '';
		$error_code    = '';
		$started       = microtime( true );
		$ob_level      = ob_get_level();
		$handler_set   = false;

		$data_filter = static function ( $data, $target_id ) use ( $post_id, $elements, &$filter_seen ) {
			if ( is_numeric( $target_id ) && (int) $target_id === $post_id ) {
				$filter_seen = true;
				return $elements;
			}
			return $data;
		};
		$css_filter = static function ( $css_file ) use ( &$css_isolated ) {
			$css_isolated = true;
			return new WPCMCP_Elementor_Preflight_Css_Adapter();
		};
		$password_filter = static function ( $required, $checked = null ) use ( $post_id ) {
			return is_object( $checked ) && (int) $checked->ID === $post_id ? false : $required;
		};

		// Elementor prints a cached render of the live tree when there is one, and stores the render of the candidate as that cache.
		$cache_read  = static function ( $value, $object_id, $meta_key ) use ( $post_id ) {
			return (int) $object_id === $post_id && '_elementor_element_cache' === $meta_key ? array( '' ) : $value;
		};
		$cache_write = static function ( $check, $object_id, $meta_key ) use ( $post_id ) {
			return (int) $object_id === $post_id && 0 === strpos( (string) $meta_key, '_elementor_' ) ? false : $check;
		};
		$write_hooks = array( 'add_post_metadata', 'update_post_metadata', 'delete_post_metadata' );

		add_filter( 'get_post_metadata', $cache_read, PHP_INT_MAX, 3 );
		foreach ( $write_hooks as $hook ) {
			add_filter( $hook, $cache_write, PHP_INT_MAX, 3 );
		}
		add_filter( 'elementor/frontend/builder_content_data', $data_filter, PHP_INT_MAX, 2 );
		add_filter( 'elementor/frontend/builder_content/before_enqueue_css_file', $css_filter, PHP_INT_MAX, 1 );
		add_filter( 'post_password_required', $password_filter, PHP_INT_MAX, 2 );
		ob_start();
		set_error_handler(
			static function ( $errno ) use ( &$warnings ) {
				if ( ! ( error_reporting() & $errno ) ) {
					return false;
				}
				if ( in_array( $errno, array( E_WARNING, E_USER_WARNING ), true ) ) {
					$warnings['warning']++;
					return true;
				}
				if ( in_array( $errno, array( E_NOTICE, E_USER_NOTICE ), true ) ) {
					$warnings['notice']++;
					return true;
				}
				if ( in_array( $errno, array( E_DEPRECATED, E_USER_DEPRECATED ), true ) ) {
					$warnings['deprecated']++;
					return true;
				}
				return false;
			}
		);
		$handler_set = true;

		try {
			$GLOBALS['post'] = $post;
			if ( function_exists( 'setup_postdata' ) ) {
				setup_postdata( $post );
			}
			$raw_html = \Elementor\Plugin::$instance->frontend->get_builder_content( $post_id, false );
			$html     = is_string( $raw_html ) ? $raw_html : '';
			if ( ! $filter_seen ) {
				$error_code = 'wpcmcp_preflight_candidate_not_used';
			} elseif ( '' === trim( $html ) ) {
				$error_code = 'wpcmcp_preflight_empty_output';
			}
		} catch ( Throwable $error ) {
			unset( $error );
			$html       = '';
			$error_code = 'wpcmcp_preflight_render_exception';
		} finally {
			if ( $handler_set ) {
				restore_error_handler();
			}
			while ( ob_get_level() > $ob_level ) {
				ob_end_clean();
			}
			remove_filter( 'elementor/frontend/builder_content_data', $data_filter, PHP_INT_MAX );
			remove_filter( 'elementor/frontend/builder_content/before_enqueue_css_file', $css_filter, PHP_INT_MAX );
			remove_filter( 'post_password_required', $password_filter, PHP_INT_MAX );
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
			self::restore_document( $documents, $previous_doc );
			remove_filter( 'get_post_metadata', $cache_read, PHP_INT_MAX );
			foreach ( $write_hooks as $hook ) {
				remove_filter( $hook, $cache_write, PHP_INT_MAX );
			}
		}

		$elapsed = microtime( true ) - $started;
		if ( $elapsed > self::RENDER_BUDGET ) {
			$error_code = 'wpcmcp_preflight_render_timeout';
		}
		if ( ! $css_isolated && '' === $error_code ) {
			$error_code = 'wpcmcp_preflight_css_isolation_unavailable';
		}
		return array(
			'html'                => $html,
			'rendered'            => '' === $error_code && '' !== trim( $html ),
			'error_code'          => $error_code,
			'php_warnings'        => array_sum( array_map( 'absint', $warnings ) ),
			'candidate_substituted' => $filter_seen,
			'css_isolated'        => $css_isolated,
			'php_diagnostics'     => $warnings,
			'render_ms'           => min( 3000, (int) round( $elapsed * 1000 ) ),
		);
	}

	/** Build a small public report from the render and the candidate's actual nodes. */
	public static function inspect( $post, $elements, $render, $options = array(), $state = null ) {
		$options = is_array( $options ) ? $options : array();
		$render  = is_array( $render ) ? $render : array();
		$tree    = WPCMCP_Elementor_Preview::inspect_tree( $elements );
		$html    = isset( $render['html'] ) && is_string( $render['html'] ) ? $render['html'] : '';
		$bounded = strlen( $html ) <= self::MAX_HTML_BYTES;
		$inspect_html = $bounded ? $html : substr( $html, 0, self::MAX_HTML_BYTES );
		$analysis = WPCMCP_Elementor_Preview::analyze_html( $inspect_html, $tree, array(), array() );
		$render_ok = ! empty( $render['rendered'] ) && ! empty( $render['candidate_substituted'] ) && ! empty( $render['css_isolated'] ) && $analysis['elements_in_html'] > 0;
		$render_code = $render_ok ? '' : ( isset( $render['error_code'] ) && '' !== $render['error_code'] ? (string) $render['error_code'] : 'wpcmcp_preflight_render_incomplete' );
		$warning_counts = isset( $render['php_diagnostics'] ) && is_array( $render['php_diagnostics'] ) ? $render['php_diagnostics'] : array( 'warning' => 0, 'notice' => 0, 'deprecated' => 0 );
		$warning_total  = array_sum( array_map( 'absint', $warning_counts ) );
		$diagnostics_ok = $bounded && 0 === $warning_total;
		$widgets = isset( $tree['widget_ids'] ) && is_array( $tree['widget_ids'] ) ? array_keys( $tree['widget_ids'] ) : array();
		$missing = array();
		foreach ( isset( $analysis['missing'] ) ? $analysis['missing'] : array() as $element_id ) {
			if ( isset( $tree['widget_ids'][ $element_id ] ) && ! self::intentional_nonvisual( $tree, $element_id ) ) {
				$missing[] = (string) $element_id;
				if ( count( $missing ) >= 50 ) {
					break;
				}
			}
		}
		$widgets_ok = $render_ok && array() === $missing;
		$css = self::check_css( (int) $post->ID, $elements );
		$assets = self::check_assets( $inspect_html, $post );
		$layout = self::check_layout( $post, $options );
		$checks = array(
			'render'      => self::check( $render_ok ? 'pass' : ( $render_code === 'wpcmcp_preflight_render_timeout' ? 'inconclusive' : 'fail' ), $render_code, $analysis['elements_in_html'] ),
			'diagnostics' => self::check( $diagnostics_ok ? 'pass' : 'inconclusive', $bounded ? ( 0 === $warning_total ? '' : 'wpcmcp_preflight_php_diagnostics' ) : 'wpcmcp_preflight_html_budget_exhausted', $warning_total ),
			'widgets'     => self::check( $widgets_ok ? 'pass' : 'fail', $widgets_ok ? '' : 'wpcmcp_preflight_widget_missing', count( $missing ) ),
			'css'         => $css,
			'assets'      => self::check( $assets['status'], $assets['code'], $assets['probed'] ),
		);
		if ( 'skip' !== $layout['status'] ) {
			$checks['layout'] = self::check( $layout['status'], $layout['code'], $layout['checked'] );
		}

		$status = self::overall_status( $checks );
		$code   = '';
		foreach ( 'pass' === $status ? array() : $checks as $check ) {
			if ( 'pass' !== $check['status'] && '' !== $check['code'] ) {
				$code = $check['code'];
				break;
			}
		}
		$elementor_hash = self::elementor_hash( $post, $elements, $state );
		if ( '' === $elementor_hash && 'pass' === $status ) {
			$status = 'inconclusive';
			$code   = 'wpcmcp_preflight_hash_unavailable';
		}

		return array(
			'status'         => $status,
			'code'           => $code,
			'elementor_hash' => $elementor_hash,
			'checks'         => $checks,
			'counts'         => array(
				'elements'       => min( self::MAX_WIDGETS, count( $tree['all_ids'] ) ),
				'widgets'        => min( self::MAX_WIDGETS, count( $widgets ) ),
				'missing_widgets' => count( $missing ),
				'php_diagnostics' => min( 99, $warning_total ),
				'assets_probed'  => $assets['probed'],
				'assets_blocked' => $assets['blocked'],
			),
			'assets'         => array(
				'probed'               => $assets['probed'],
				'blocked'              => $assets['blocked'],
				'skipped_external'     => $assets['skipped_external'],
				'skipped_unsupported'  => $assets['skipped_unsupported'],
				'budget_exhausted'     => $assets['budget_exhausted'],
			),
			'layout'         => array(
				'template' => $layout['template'],
				'sidebar'  => $layout['sidebar'],
				'mode'     => $layout['mode'],
			),
		);
	}

	public static function check_candidate( $post, $elements, $options = array(), $state = null ) {
		$valid = self::validate_options( $options );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$render = self::render_candidate( $post, $elements );
		return self::inspect( $post, $elements, $render, $options, $state );
	}

	public static function strict_error( $preflight, $post_save = false ) {
		$code = $post_save ? 'wpcmcp_preflight_post_save_failed' : 'wpcmcp_elementor_preflight_failed';
		$message = $post_save
			? __( 'The saved Elementor page did not pass its required preflight and was restored.', 'wp-control-mcp' )
			: __( 'The planned Elementor page did not pass its required preflight. No content was changed.', 'wp-control-mcp' );
		return new WP_Error( $code, $message, array( 'status' => 409, 'preflight' => $preflight ) );
	}

	public static function elementor_hash( $post, $elements = null, $state = null ) {
		if ( ! class_exists( 'WPCMCP_Elementor_Document' ) || ! class_exists( 'WPCMCP_Guard' ) || ! is_object( $post ) ) {
			return '';
		}
		if ( ! is_array( $state ) ) {
			$state = WPCMCP_Elementor_Document::state( (int) $post->ID );
		}
		if ( is_wp_error( $state ) || ! is_array( $state ) ) {
			return '';
		}
		if ( is_array( $elements ) ) {
			$state['elements'] = $elements;
		}
		return WPCMCP_Guard::state_hash( $state );
	}

	private static function check_css( $post_id, $elements ) {
		// Elementor treats every value other than internal as external files.
		$mode   = 'internal' === (string) get_option( 'elementor_css_print_method', 'external' ) ? 'inline' : 'external';
		$stored = class_exists( 'WPCMCP_Elementor_Support' ) ? WPCMCP_Elementor_Support::get_raw_data( $post_id ) : null;
		if ( is_array( $stored ) && $stored !== $elements ) {
			// The stored CSS belongs to the stored tree. Saving the candidate builds its own.
			return self::check( 'pass', 'wpcmcp_preflight_css_pending', 0 );
		}
		$file_exists = false;
		if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
			try {
				$css = \Elementor\Core\Files\CSS\Post::create( $post_id );
				if ( is_object( $css ) && is_callable( array( $css, 'get_path' ) ) ) {
					$path = $css->get_path();
					$file_exists = is_string( $path ) && '' !== $path && is_file( $path );
				}
			} catch ( Throwable $error ) {
				unset( $error );
			}
		}
		$meta = get_post_meta( $post_id, '_elementor_css', true );
		$meta_status = is_array( $meta ) && isset( $meta['status'] ) ? (string) $meta['status'] : '';
		if ( 'empty' === $meta_status ) {
			return self::check( 'pass', '', 0 );
		}
		if ( '' === $meta_status && ! $file_exists ) {
			// Elementor deletes the CSS on save and builds it on the next view.
			return self::check( 'pass', 'wpcmcp_preflight_css_pending', 0 );
		}
		if ( 'external' === $mode && ! $file_exists ) {
			return self::check( 'fail', 'wpcmcp_preflight_css_missing', 0 );
		}
		if ( 'inline' === $mode && ( 'inline' !== $meta_status || ! isset( $meta['css'] ) || ! is_string( $meta['css'] ) || '' === trim( $meta['css'] ) ) ) {
			return self::check( 'fail', 'wpcmcp_preflight_css_missing', 0 );
		}
		return self::check( 'pass', '', 'external' === $mode || '' !== trim( (string) $meta['css'] ) ? 1 : 0 );
	}

	private static function check_assets( $html, $post ) {
		$urls = self::asset_urls( $html );
		$base_url = is_object( $post ) && function_exists( 'get_permalink' ) ? (string) get_permalink( $post ) : (string) home_url( '/' );
		$origin = self::origin( $base_url );
		$out = array( 'status' => 'pass', 'code' => '', 'probed' => 0, 'blocked' => 0, 'skipped_external' => 0, 'skipped_unsupported' => 0, 'budget_exhausted' => 0 );
		$started = microtime( true );
		$seen = array();
		foreach ( $urls as $raw_url ) {
			$url = self::resolve_asset_url( $raw_url, $base_url );
			if ( '' === $url ) {
				$out['skipped_unsupported']++;
				continue;
			}
			if ( isset( $seen[ $url ] ) ) {
				continue;
			}
			$seen[ $url ] = true;
			$parsed = self::parse_safe_asset( $url, $origin );
			if ( 'external' === $parsed['kind'] ) {
				$out['skipped_external']++;
				continue;
			}
			if ( 'unsupported' === $parsed['kind'] ) {
				$out['skipped_unsupported']++;
				continue;
			}
			if ( $out['probed'] >= self::MAX_ASSET_PROBES || microtime( true ) - $started >= self::ASSET_BUDGET ) {
				$out['budget_exhausted']++;
				continue;
			}
			if ( ! function_exists( 'wp_safe_remote_get' ) ) {
				$out['budget_exhausted']++;
				continue;
			}
			$response = wp_safe_remote_get(
				$parsed['url'],
				array(
					'timeout'             => self::ASSET_TIMEOUT,
					'redirection'         => 0,
					'limit_response_size' => self::ASSET_BYTES,
					'headers'             => array( 'Range' => 'bytes=0-1023' ),
				)
			);
			$out['probed']++;
			if ( is_wp_error( $response ) ) {
				$out['budget_exhausted']++;
				continue;
			}
			$status = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : 0;
			$headers = function_exists( 'wp_remote_retrieve_headers' ) ? self::headers( wp_remote_retrieve_headers( $response ) ) : array();
			if ( $status >= 400 || 0 === $status || self::bad_content_type( $parsed['extension'], isset( $headers['content-type'] ) ? $headers['content-type'] : '' ) ) {
				$out['blocked']++;
			}
		}
		if ( $out['blocked'] > 0 ) {
			$out['status'] = 'fail';
			$out['code'] = 'wpcmcp_preflight_asset_blocked';
		} elseif ( $out['budget_exhausted'] > 0 ) {
			$out['status'] = 'inconclusive';
			$out['code'] = 'wpcmcp_preflight_asset_budget_exhausted';
		}
		return $out;
	}

	private static function resolve_asset_url( $url, $base_url ) {
		$url = trim( (string) $url );
		$base = is_string( $base_url ) ? parse_url( $base_url ) : false;
		$parts = parse_url( $url );
		if ( '' === $url || ! is_array( $parts ) || ! is_array( $base ) || empty( $base['scheme'] ) || empty( $base['host'] ) ) {
			return '';
		}
		if ( isset( $parts['scheme'] ) ) {
			return $url;
		}
		$scheme = strtolower( (string) $base['scheme'] );
		if ( 0 === strpos( $url, '//' ) ) {
			return $scheme . ':' . $url;
		}
		$authority = $scheme . '://' . strtolower( (string) $base['host'] );
		if ( isset( $base['port'] ) ) {
			$authority .= ':' . (int) $base['port'];
		}
		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		if ( '' === $path ) {
			$base_path = isset( $base['path'] ) ? (string) $base['path'] : '/';
			$path = $base_path;
		} elseif ( '/' !== $path[0] ) {
			$base_path = isset( $base['path'] ) ? (string) $base['path'] : '/';
			$directory = substr( $base_path, -1 ) === '/' ? $base_path : ( rtrim( dirname( $base_path ), '/' ) . '/' );
			$path = $directory . $path;
		}
		$segments = array();
		foreach ( explode( '/', $path ) as $segment ) {
			if ( '' === $segment || '.' === $segment ) {
				continue;
			}
			if ( '..' === rawurldecode( $segment ) ) {
				return '';
			}
			$segments[] = $segment;
		}
		$resolved = $authority . '/' . implode( '/', $segments );
		if ( isset( $parts['query'] ) ) {
			$resolved .= '?' . $parts['query'];
		}
		if ( isset( $parts['fragment'] ) ) {
			$resolved .= '#' . $parts['fragment'];
		}
		return $resolved;
	}

	private static function asset_urls( $html ) {
		$urls = array();
		if ( preg_match_all( '/\b(?:src|href|poster)\s*=\s*(["\'])(.*?)\1/is', (string) $html, $matches ) ) {
			foreach ( $matches[2] as $url ) {
				$url = trim( html_entity_decode( (string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
				if ( '' !== $url && 0 !== stripos( $url, 'data:' ) ) {
					$urls[] = $url;
				}
			}
		}
		if ( preg_match_all( '/\bsrcset\s*=\s*(["\'])(.*?)\1/is', (string) $html, $sets ) ) {
			foreach ( $sets[2] as $set ) {
				foreach ( explode( ',', (string) $set ) as $item ) {
					$parts = preg_split( '/\s+/', trim( $item ) );
					if ( isset( $parts[0] ) && '' !== $parts[0] ) {
						$urls[] = html_entity_decode( $parts[0], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
					}
				}
			}
		}
		return array_slice( array_values( array_unique( $urls ) ), 0, 100 );
	}

	private static function origin( $url ) {
		$parts = is_string( $url ) ? parse_url( $url ) : false;
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return array();
		}
		return array( 'scheme' => strtolower( $parts['scheme'] ), 'host' => strtolower( $parts['host'] ), 'port' => isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === strtolower( $parts['scheme'] ) ? 443 : 80 ) );
	}

	private static function parse_safe_asset( $url, $origin ) {
		$parts = parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return array( 'kind' => 'unsupported' );
		}
		$scheme = strtolower( $parts['scheme'] );
		$port = isset( $parts['port'] ) ? (int) $parts['port'] : ( 'https' === $scheme ? 443 : 80 );
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return array( 'kind' => 'unsupported' );
		}
		if ( empty( $origin ) || $scheme !== $origin['scheme'] || strtolower( $parts['host'] ) !== $origin['host'] || $port !== $origin['port'] ) {
			return array( 'kind' => 'external' );
		}
		$path = isset( $parts['path'] ) ? $parts['path'] : '';
		if ( false !== strpos( rawurldecode( $path ), '..' ) || false !== strpos( $path, '\\' ) || ! preg_match( '#\A/(?:wp-content/(?:uploads|themes|plugins)/|wp-includes/)#', $path ) ) {
			return array( 'kind' => 'unsupported' );
		}
		$extension = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, array( 'avif', 'gif', 'jpeg', 'jpg', 'png', 'svg', 'webp', 'css', 'js', 'mjs', 'woff', 'woff2', 'ttf', 'otf', 'eot' ), true ) ) {
			return array( 'kind' => 'unsupported' );
		}
		return array( 'kind' => 'eligible', 'url' => $scheme . '://' . strtolower( $parts['host'] ) . ( ( $port !== ( 'https' === $scheme ? 443 : 80 ) ) ? ':' . $port : '' ) . $path, 'extension' => $extension );
	}

	private static function bad_content_type( $extension, $content_type ) {
		$content_type = strtolower( trim( explode( ';', (string) $content_type )[0] ) );
		if ( '' === $content_type ) {
			return false;
		}
		if ( in_array( $extension, array( 'avif', 'gif', 'jpeg', 'jpg', 'png', 'svg', 'webp' ), true ) ) {
			return 0 !== strpos( $content_type, 'image/' );
		}
		if ( 'css' === $extension ) {
			return false === strpos( $content_type, 'text/css' ) && false === strpos( $content_type, 'text/plain' );
		}
		if ( in_array( $extension, array( 'js', 'mjs' ), true ) ) {
			return false === strpos( $content_type, 'javascript' ) && false === strpos( $content_type, 'ecmascript' ) && 'text/plain' !== $content_type;
		}
		return 0 !== strpos( $content_type, 'font/' ) && false === strpos( $content_type, 'font' ) && 'application/octet-stream' !== $content_type;
	}

	private static function headers( $raw ) {
		$out = array();
		if ( is_array( $raw ) || $raw instanceof Traversable ) {
			foreach ( $raw as $key => $value ) {
				$key = strtolower( trim( (string) $key ) );
				if ( '' !== $key ) {
					$out[ $key ] = is_array( $value ) ? implode( ', ', array_map( 'strval', $value ) ) : (string) $value;
				}
			}
		}
		return $out;
	}

	private static function check_layout( $post, $options ) {
		$detected = null;
		$detect_failed = false;
		$has_expectation = isset( $options['expected_template'] ) || isset( $options['expected_sidebar'] );
		// The site convention comes from pages, so it says nothing about templates and other types.
		if ( ( $has_expectation || 'page' === (string) $post->post_type ) && class_exists( 'WPCMCP_Elementor_Layout' ) && is_callable( array( 'WPCMCP_Elementor_Layout', 'detect' ) ) ) {
			try {
				$detected = WPCMCP_Elementor_Layout::detect( self::language( $post ) );
			} catch ( Throwable $error ) {
				unset( $error );
				$detect_failed = true;
			}
		}
		$actual_template = function_exists( 'get_page_template_slug' ) ? (string) get_page_template_slug( $post ) : (string) get_post_meta( $post->ID, '_wp_page_template', true );
		$stored_template = '' === $actual_template ? 'default' : $actual_template;
		$actual_template = $stored_template;
		if ( 'default' === $actual_template && is_callable( array( 'WPCMCP_Elementor_Layout', 'default_template' ) ) ) {
			$actual_template = (string) WPCMCP_Elementor_Layout::default_template();
		}
		$actual_sidebar = (string) get_post_meta( $post->ID, 'site-sidebar-layout', true );
		$expected_template = isset( $options['expected_template'] ) ? (string) $options['expected_template'] : '';
		$expected_sidebar = isset( $options['expected_sidebar'] ) ? (string) $options['expected_sidebar'] : '';
		if ( is_array( $detected ) && 'page' !== (string) $post->post_type ) {
			$detected['template'] = $detected['sidebar'] = null;
		}
		if ( is_array( $detected ) && ( ! isset( $detected['template_source'] ) || ! in_array( $detected['template_source'], array( 'site_pages', 'kit' ), true ) ) ) {
			// The fallback value is not a convention of this site.
			$detected['template'] = null;
		}
		if ( is_array( $detected ) && is_callable( array( 'WPCMCP_Elementor_Layout', 'is_astra_compatible_template' ) ) && ! WPCMCP_Elementor_Layout::is_astra_compatible_template( $actual_template ) ) {
			$detected['sidebar'] = null;
		}
		$detected_template = is_array( $detected ) && isset( $detected['template'] ) && in_array( (string) $detected['template'], self::TEMPLATES, true ) ? (string) $detected['template'] : '';
		$detected_sidebar = is_array( $detected ) && isset( $detected['sidebar'] ) && in_array( (string) $detected['sidebar'], self::SIDEBARS, true ) ? (string) $detected['sidebar'] : '';
		$mode = is_array( $detected ) && isset( $detected['mode'] ) && is_string( $detected['mode'] ) ? sanitize_key( $detected['mode'] ) : '';
		$checked = 0;
		if ( '' !== $expected_template || '' !== $detected_template ) {
			$expected = '' !== $expected_template ? $expected_template : $detected_template;
			if ( ! in_array( $actual_template, self::TEMPLATES, true ) ) {
				return array( 'status' => 'inconclusive', 'code' => 'wpcmcp_preflight_template_unsupported', 'checked' => 0, 'template' => '', 'sidebar' => in_array( $actual_sidebar, self::SIDEBARS, true ) ? $actual_sidebar : '', 'mode' => $mode );
			}
			$checked++;
			// expected_template can name the saved choice or the template it resolves to.
			if ( $actual_template !== $expected && ( '' === $expected_template || $stored_template !== $expected ) ) {
				return array( 'status' => 'fail', 'code' => 'wpcmcp_preflight_template_mismatch', 'checked' => $checked, 'template' => $actual_template, 'sidebar' => in_array( $actual_sidebar, self::SIDEBARS, true ) ? $actual_sidebar : '', 'mode' => $mode );
			}
		}
		if ( '' !== $expected_sidebar || '' !== $detected_sidebar ) {
			$expected = '' !== $expected_sidebar ? $expected_sidebar : $detected_sidebar;
			if ( '' === $actual_sidebar || ! in_array( $actual_sidebar, self::SIDEBARS, true ) ) {
				return array( 'status' => 'inconclusive', 'code' => 'wpcmcp_preflight_sidebar_unavailable', 'checked' => $checked, 'template' => $actual_template, 'sidebar' => '', 'mode' => $mode );
			}
			$checked++;
			if ( $actual_sidebar !== $expected ) {
				return array( 'status' => 'fail', 'code' => 'wpcmcp_preflight_sidebar_mismatch', 'checked' => $checked, 'template' => $actual_template, 'sidebar' => $actual_sidebar, 'mode' => $mode );
			}
		}
		if ( $detect_failed && ( '' !== $expected_template || '' !== $expected_sidebar ) ) {
			return array( 'status' => 'inconclusive', 'code' => 'wpcmcp_preflight_layout_unavailable', 'checked' => $checked, 'template' => $actual_template, 'sidebar' => $actual_sidebar, 'mode' => $mode );
		}
		if ( 0 === $checked ) {
			return array( 'status' => 'skip', 'code' => '', 'checked' => 0, 'template' => $actual_template, 'sidebar' => in_array( $actual_sidebar, self::SIDEBARS, true ) ? $actual_sidebar : '', 'mode' => $mode );
		}
		return array( 'status' => 'pass', 'code' => '', 'checked' => $checked, 'template' => $actual_template, 'sidebar' => $actual_sidebar, 'mode' => $mode );
	}

	private static function language( $post ) {
		$details = apply_filters( 'wpml_element_language_details', null, array( 'element_id' => (int) $post->ID, 'element_type' => (string) $post->post_type ) );
		$details = is_object( $details ) ? get_object_vars( $details ) : $details;
		return is_array( $details ) && isset( $details['language_code'] ) && is_string( $details['language_code'] ) ? $details['language_code'] : '';
	}

	private static function intentional_nonvisual( $tree, $id ) {
		$type = isset( $tree['widget_types'][ $id ] ) ? (string) $tree['widget_types'][ $id ] : '';
		return in_array( $type, array( 'spacer', 'divider', 'icon' ), true );
	}

	private static function overall_status( $checks ) {
		$inconclusive = false;
		foreach ( $checks as $name => $check ) {
			if ( 'fail' === $check['status'] ) {
				return 'fail';
			}
			// Assets beyond the probe budget, or a site that cannot call itself, are reported but do not block.
			if ( 'inconclusive' === $check['status'] && 'assets' !== $name ) {
				$inconclusive = true;
			}
		}
		return $inconclusive ? 'inconclusive' : 'pass';
	}

	private static function check( $status, $code, $count ) {
		return array( 'status' => (string) $status, 'code' => (string) $code, 'count' => min( 999, max( 0, (int) $count ) ) );
	}

	private static function render_result( $html, $rendered, $error_code ) {
		return array( 'html' => (string) $html, 'rendered' => (bool) $rendered, 'error_code' => (string) $error_code, 'candidate_substituted' => false, 'css_isolated' => false, 'php_diagnostics' => array( 'warning' => 0, 'notice' => 0, 'deprecated' => 0 ), 'render_ms' => 0 );
	}

	private static function restore_document( $documents, $previous_doc ) {
		if ( ! is_object( $documents ) || ! is_callable( array( $documents, 'get_current' ) ) ) {
			return;
		}
		for ( $i = 0; $i < 10 && $documents->get_current() !== $previous_doc && is_callable( array( $documents, 'restore_document' ) ); $i++ ) {
			$before = $documents->get_current();
			$documents->restore_document();
			if ( $documents->get_current() === $before ) {
				break;
			}
		}
		if ( $documents->get_current() !== $previous_doc && null !== $previous_doc && is_callable( array( $documents, 'switch_to_document' ) ) ) {
			$documents->switch_to_document( $previous_doc );
		}
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}
}
