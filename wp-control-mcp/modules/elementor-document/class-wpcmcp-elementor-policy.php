<?php
/**
 * ED1: the one list of what may be written into an Elementor document.
 * Task: docs/tasks/ED1.md
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Elementor_Policy {
	/* Never add html, shortcode, form, global, template, wp-widget-*, code-highlight or an atomic e-* type. */
	const ALLOWED = array( 'container', 'heading', 'text-editor', 'image', 'button', 'icon', 'icon-box', 'image-box', 'icon-list', 'divider', 'spacer', 'counter', 'progress', 'testimonial', 'tabs', 'accordion', 'toggle', 'alert', 'social-icons', 'image-gallery', 'image-carousel', 'star-rating', 'video' );

	const MAX_ELEMENTS = 500;
	const MAX_DEPTH    = 12;
	const MAX_BYTES    = 1048576;

	/** container or a widgetType. The filter can only remove entries, and a broken filter allows nothing. */
	public static function widget_allowed( $type ) {
		if ( ! is_string( $type ) || ! in_array( $type, self::ALLOWED, true ) ) {
			return false;
		}
		try {
			$filtered = apply_filters( 'wpcmcp_elementor_allowed_widgets', self::ALLOWED );
		} catch ( Throwable $error ) {
			return false;
		}
		return is_array( $filtered ) && in_array( $type, $filtered, true );
	}

	/**
	 * Check settings that come from a client. Use the returned settings, not the input. The widget type is not checked
	 * here: check_tree() and the caller do that.
	 *
	 * @return array|WP_Error
	 */
	public static function check_settings( $type, $settings ) {
		$clean = WPCMCP_Elementor_Write_Abilities::sanitize_settings_patch( $settings, (string) $type );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		// Checked on the input, so that filtering cannot hide what was sent.
		$problem = self::check_values( $settings );
		return is_wp_error( $problem ) ? $problem : $clean;
	}

	/**
	 * Check the limits of a whole planned tree and the widget types of its new and changed elements. Settings are not
	 * checked here: pass every client value through check_settings().
	 *
	 * @param array $elements The planned tree.
	 * @param array $current  The tree that is on the page now. Without it, every element is new.
	 * @return true|WP_Error
	 */
	public static function check_tree( $elements, $current = array() ) {
		$known = array();
		self::index( is_array( $current ) ? WPCMCP_Elementor_Support::as_stored( $current ) : array(), $known );

		$seen    = array();
		$problem = self::walk( $elements, 1, $known, $seen );
		if ( is_wp_error( $problem ) ) {
			return $problem;
		}
		$json = wp_json_encode( $elements );
		if ( ! is_string( $json ) || strlen( $json ) > self::MAX_BYTES ) {
			return self::error( 'wpcmcp_elementor_tree_too_large', __( 'The element tree exceeds 1 MB.', 'wp-control-mcp' ), 413 );
		}
		return true;
	}

	private static function walk( $elements, $depth, $known, &$seen ) {
		if ( ! is_array( $elements ) || array_values( $elements ) !== $elements ) {
			return self::invalid( __( 'Elements must be a list.', 'wp-control-mcp' ) );
		}
		if ( $elements && $depth > self::MAX_DEPTH ) {
			return self::invalid( __( 'The element tree is deeper than 12 levels.', 'wp-control-mcp' ) );
		}
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) || ! isset( $element['id'] ) || ! ( is_string( $element['id'] ) || is_int( $element['id'] ) ) || '' === (string) $element['id'] ) {
				return self::invalid( __( 'Every element needs an ID.', 'wp-control-mcp' ) );
			}
			$id = (string) $element['id'];
			if ( isset( $seen[ $id ] ) ) {
				return self::invalid( __( 'Element IDs must be unique.', 'wp-control-mcp' ) );
			}
			$seen[ $id ] = true;
			if ( count( $seen ) > self::MAX_ELEMENTS ) {
				return self::invalid( __( 'The element tree has more than 500 elements.', 'wp-control-mcp' ) );
			}
			$children = isset( $element['elements'] ) ? $element['elements'] : array();
			if ( ! is_array( $children ) ) {
				return self::invalid( __( 'Elements must be a list.', 'wp-control-mcp' ) );
			}

			$stored    = WPCMCP_Elementor_Support::as_stored( $element );
			$unchanged = ! is_wp_error( $stored ) && isset( $known[ $id ] ) && $known[ $id ]['own'] === self::own_hash( $stored );
			$el_type   = isset( $element['elType'] ) && is_string( $element['elType'] ) ? $element['elType'] : '';
			if ( ! $unchanged ) {
				if ( ! preg_match( '/\A[A-Za-z0-9_-]{1,80}\z/', $id ) || ( isset( $element['settings'] ) && ! is_array( $element['settings'] ) ) ) {
					return self::invalid( __( 'An element has an invalid ID or invalid settings.', 'wp-control-mcp' ) );
				}
				$widget = isset( $element['widgetType'] ) ? $element['widgetType'] : '';
				$type   = 'widget' === $el_type && 'container' !== $widget ? $widget : ( 'container' === $el_type && '' === $widget ? 'container' : '' );
				if ( ! self::widget_allowed( $type ) ) {
					return self::error( 'wpcmcp_elementor_widget_not_allowed', __( 'A new or changed element has a type that may not be written.', 'wp-control-mcp' ), 400 );
				}
			}
			if ( $children && 'container' !== $el_type && ! $unchanged ) {
				return self::invalid( __( 'Only containers may have children.', 'wp-control-mcp' ) );
			}
			// Old widgets with children, such as nested tabs, keep exactly the children they have.
			if ( 'widget' === $el_type && $unchanged && $known[ $id ]['children'] !== self::child_ids( $element ) ) {
				return self::invalid( __( 'The children of a widget cannot be added, removed or moved.', 'wp-control-mcp' ) );
			}

			$problem = self::walk( $children, $depth + 1, $known, $seen );
			if ( is_wp_error( $problem ) ) {
				return $problem;
			}
		}
		return true;
	}

	/** id => what the element is now, without its children. */
	private static function index( $elements, &$known ) {
		foreach ( is_array( $elements ) ? $elements : array() as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			if ( isset( $element['id'] ) && is_scalar( $element['id'] ) ) {
				$known[ (string) $element['id'] ] = array( 'own' => self::own_hash( $element ), 'children' => self::child_ids( $element ) );
			}
			self::index( isset( $element['elements'] ) ? $element['elements'] : array(), $known );
		}
	}

	private static function own_hash( $element ) {
		unset( $element['elements'] );
		return WPCMCP_Guard::state_hash( $element );
	}

	private static function child_ids( $element ) {
		$ids = array();
		foreach ( isset( $element['elements'] ) && is_array( $element['elements'] ) ? $element['elements'] : array() as $child ) {
			$ids[] = is_array( $child ) && isset( $child['id'] ) && is_scalar( $child['id'] ) ? (string) $child['id'] : '';
		}
		return $ids;
	}

	private static function check_values( $value, $key = '' ) {
		$name = strtolower( (string) $key );
		if ( false !== strpos( $name, 'custom_attributes' ) && '' !== $value && array() !== $value ) {
			return self::blocked( __( 'Custom attributes cannot be set here.', 'wp-control-mcp' ) );
		}
		if ( false !== strpos( $name, 'custom_css' ) || '__dynamic__' === $name ) {
			return self::blocked( __( 'Custom CSS and dynamic tags cannot be set here.', 'wp-control-mcp' ) );
		}
		if ( '_element_id' === $name && ( ! is_string( $value ) || ! preg_match( '/\A[A-Za-z0-9_-]*\z/', $value ) ) ) {
			return self::blocked( __( 'The element ID may hold only letters, digits, hyphens and underscores.', 'wp-control-mcp' ) );
		}
		if ( is_string( $value ) ) {
			// A setting that names a link must hold a safe URL. Any other text must only not be a script or data URL.
			$is_url = 1 === preg_match( '/(\A|_)(url|link|href|src)\z/', $name );
			if ( $is_url ? ! self::safe_url( $value ) : 1 === preg_match( '#\A\s*(?:(?:javascript|vbscript)\s*:|data:[a-z]+/)#i', $value ) ) {
				return self::blocked( __( 'Links must be http, https, mailto, tel, an anchor or a relative path.', 'wp-control-mcp' ) );
			}
			return true;
		}
		if ( ! is_array( $value ) ) {
			return true;
		}
		// A media value is an object with an ID, and usually a URL.
		if ( array_key_exists( 'id', $value ) && ( array_key_exists( 'url', $value ) || preg_match( '/image|gallery|carousel|media|poster|hosted_url/', $name ) ) && ! self::is_media_id( $value['id'] ) ) {
			return self::blocked( __( 'A media ID does not belong to an attachment.', 'wp-control-mcp' ) );
		}
		foreach ( $value as $child_key => $child ) {
			// The items of a list, such as a gallery, keep the name of the list.
			$problem = self::check_values( $child, is_int( $child_key ) ? $key : $child_key );
			if ( is_wp_error( $problem ) ) {
				return $problem;
			}
		}
		return true;
	}

	/** An empty ID means no library item, as in a placeholder image. */
	private static function is_media_id( $id ) {
		if ( '' === $id || null === $id || 0 === $id || '0' === $id ) {
			return true;
		}
		if ( ! ( is_int( $id ) || ( is_string( $id ) && ctype_digit( $id ) ) ) ) {
			return false;
		}
		$post = get_post( (int) $id );
		return $post && 'attachment' === $post->post_type;
	}

	private static function safe_url( $url ) {
		// Browsers read entities and drop tabs and newlines before they look at the scheme.
		$url = trim( html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( preg_match( '/[\x00-\x1F\x7F]/', $url ) || preg_match( '#\A[/\\\\]{2}|\A\\\\#', $url ) ) {
			return false;
		}
		if ( preg_match( '#\A([^/?\#]*):#', $url, $match ) ) {
			return in_array( strtolower( $match[1] ), array( 'http', 'https', 'mailto', 'tel' ), true );
		}
		return true;
	}

	private static function invalid( $message ) {
		return self::error( 'wpcmcp_elementor_tree_invalid', $message, 400 );
	}

	private static function blocked( $message ) {
		return self::error( 'wpcmcp_elementor_setting_blocked', $message, 400 );
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, $message, array( 'status' => (int) $status ) );
	}
}
