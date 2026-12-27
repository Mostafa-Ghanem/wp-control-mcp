<?php
/**
 * EL1: elementor-widget-schema: one compact discovery tool for Elementor widgets and controls.
 * Task: docs/tasks/EL1.md
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Elementor_Widget_Schema {
	const CAPABILITY         = 'edit_pages';
	const MAX_NAMES          = 10;
	const MAX_WIDGET_BYTES   = 16384;
	const MAX_RESPONSE_BYTES = 49152;
	const MAX_LABEL_CHARS    = 80;
	const MAX_DEFAULT_CHARS  = 120;
	const MAX_OPTIONS        = 40;
	const MAX_EXAMPLE_FIELDS = 4;

	const ATOMIC_USE_ABILITY = 'elementor/get-widget-schemas';

	const SKIP_TYPES = array(
		'section',
		'tabs',
		'tab',
		'heading',
		'raw_html',
		'deprecated_notice',
		'alert',
		'divider',
		'notice',
		'popover_toggle',
		'button',
	);

	const RESPONSIVE_SUFFIXES = array(
		'_widescreen',
		'_laptop',
		'_tablet_extra',
		'_tablet',
		'_mobile_extra',
		'_mobile',
	);

	const BLOCKED_KEY_PATTERN = '/(^|[_-])(password|passwd|secret|token|api[_-]?key|authorization|access[_-]?key|private[_-]?key|client[_-]?secret|custom[_-]?css|shortcode|script|php|code)([_-]|$)/i';

	public static function abilities() {
		return array(
			array(
				'name'          => 'elementor-widget-schema',
				'label'         => 'Get Elementor Widget Schema',
				'description'   => 'Discover available Elementor widgets and container, or inspect compact control schemas and valid examples for up to 10 named widgets. Without names, returns a compact list with writability flags (and optional search filter). With names, returns filtered content controls (style and advanced controls only when include_advanced is true) capped at 16 KB per widget and 48 KB total. Read only.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'get_widget_schema' ),
				'input_schema'  => self::input_schema(),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'elementor', 'widget', 'schema', 'controls', 'container', 'discovery', 'settings' ),
				'idempotent'    => true,
			),
		);
	}

	public static function get_widget_schema( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		if ( ! self::elementor_available() ) {
			return new WP_Error( 'wpcmcp_elementor_unavailable', __( 'Elementor runtime is unavailable.', 'wp-control-mcp' ), array( 'status' => 503 ) );
		}

		$include_advanced = ! empty( $input['include_advanced'] );
		$search           = isset( $input['search'] ) && is_string( $input['search'] ) ? trim( $input['search'] ) : '';

		if ( isset( $input['names'] ) ) {
			if ( ! is_array( $input['names'] ) || empty( $input['names'] ) || count( $input['names'] ) > self::MAX_NAMES ) {
				return new WP_Error( 'wpcmcp_elementor_names_invalid', __( 'names must contain between 1 and 10 widget names.', 'wp-control-mcp' ), array( 'status' => 400 ) );
			}
			return self::detail_response( $input['names'], $include_advanced );
		}

		return self::list_response( $search );
	}

	private static function elementor_available() {
		return class_exists( '\\Elementor\\Plugin' )
			&& isset( \Elementor\Plugin::$instance )
			&& is_object( \Elementor\Plugin::$instance )
			&& isset( \Elementor\Plugin::$instance->widgets_manager )
			&& is_object( \Elementor\Plugin::$instance->widgets_manager )
			&& method_exists( \Elementor\Plugin::$instance->widgets_manager, 'get_widget_types' );
	}

	private static function list_response( $search ) {
		$items = array();
		$seen  = array();

		$container = self::get_container_element();
		$items[]   = self::list_item(
			'container',
			$container ? self::widget_title( $container, 'Container' ) : 'Container',
			'layout'
		);
		$seen['container'] = true;

		$raw_widgets = self::safe_get_all_widgets();
		foreach ( $raw_widgets as $key => $widget ) {
			if ( ! is_object( $widget ) ) {
				continue;
			}
			$name = self::widget_name( $widget, is_string( $key ) ? $key : '' );
			if ( '' === $name || isset( $seen[ $name ] ) ) {
				continue;
			}
			$seen[ $name ] = true;
			$items[]       = self::list_item(
				$name,
				self::widget_title( $widget, $name ),
				self::widget_category( $widget )
			);
		}

		if ( '' !== $search ) {
			$needle = self::lower_text( $search );
			$items  = array_values(
				array_filter(
					$items,
					static function ( $item ) use ( $needle ) {
						$haystack = self::lower_text( $item['name'] . ' ' . $item['title'] . ' ' . $item['category'] );
						return false !== strpos( $haystack, $needle );
					}
				)
			);
		}

		usort(
			$items,
			static function ( $a, $b ) {
				if ( 'container' === $a['name'] && 'container' !== $b['name'] ) {
					return -1;
				}
				if ( 'container' === $b['name'] && 'container' !== $a['name'] ) {
					return 1;
				}
				return strcmp( $a['name'], $b['name'] );
			}
		);

		$response = array(
			'mode'         => 'list',
			'widgets'      => $items,
			'not_found'    => array(),
			'truncated'    => false,
			'omitted_keys' => array(),
		);

		return self::enforce_response_limit( $response );
	}

	private static function detail_response( $names, $include_advanced ) {
		$widgets   = array();
		$not_found = array();
		$seen      = array();
		$truncated = false;

		foreach ( $names as $raw_name ) {
			$name = is_string( $raw_name ) ? sanitize_key( trim( $raw_name ) ) : '';
			if ( '' === $name || isset( $seen[ $name ] ) ) {
				continue;
			}
			$seen[ $name ] = true;

			$instance = self::find_element_or_widget( $name );
			if ( ! is_object( $instance ) ) {
				$not_found[] = $name;
				continue;
			}

			$entry = self::build_widget_detail( $name, $instance, $include_advanced );
			if ( ! empty( $entry['truncated'] ) ) {
				$truncated = true;
			}
			$widgets[] = $entry;
		}

		$response = array(
			'mode'         => 'detail',
			'widgets'      => $widgets,
			'not_found'    => $not_found,
			'truncated'    => $truncated,
			'omitted_keys' => array(),
		);

		return self::enforce_response_limit( $response );
	}

	private static function build_widget_detail( $name, $instance, $include_advanced ) {
		$is_atomic = self::is_atomic( $name );
		$writable  = ! $is_atomic && self::is_writable( $name );
		$category  = 'container' === $name ? 'layout' : self::widget_category( $instance );
		$entry     = array(
			'name'         => $name,
			'title'        => self::widget_title( $instance, $name ),
			'category'     => $category,
			'writable'     => $writable,
			'controls'     => array(),
			'example'      => array(),
			'truncated'    => false,
			'omitted_keys' => array(),
		);

		if ( $is_atomic ) {
			$entry['use'] = self::ATOMIC_USE_ABILITY;
			return $entry;
		}

		if ( ! method_exists( $instance, 'get_controls' ) ) {
			$entry['error'] = __( 'Widget controls are unavailable.', 'wp-control-mcp' );
			return $entry;
		}

		try {
			$raw_controls = $instance->get_controls();
		} catch ( Throwable $error ) {
			$entry['error'] = __( 'Failed to read widget controls.', 'wp-control-mcp' );
			return $entry;
		}

		if ( ! is_array( $raw_controls ) ) {
			$raw_controls = array();
		}

		$controls = self::normalize_controls( $name, $raw_controls, $include_advanced );
		$example  = $writable ? self::build_example( $name, $controls ) : array();

		$entry['controls'] = $controls;
		$entry['example']  = $example;

		return self::enforce_widget_limit( $entry );
	}

	private static function normalize_controls( $widget_name, $raw_controls, $include_advanced ) {
		$allowed_tabs = $include_advanced ? array( 'content', 'layout', 'style', 'advanced', '' ) : array( 'content', 'layout', '' );
		$out          = array();

		foreach ( $raw_controls as $raw_key => $control ) {
			if ( ! is_array( $control ) ) {
				continue;
			}
			$key = isset( $control['name'] ) && is_string( $control['name'] ) && '' !== $control['name'] ? $control['name'] : (string) $raw_key;
			if ( '' === $key || self::is_responsive_duplicate( $key, $raw_controls ) ) {
				continue;
			}
			if ( self::is_excluded_control( $widget_name, $key, $control, $allowed_tabs ) ) {
				continue;
			}

			$type = isset( $control['type'] ) && is_string( $control['type'] ) ? sanitize_key( $control['type'] ) : 'text';
			$item = array(
				'key'        => $key,
				'type'       => '' !== $type ? $type : 'text',
				'label'      => self::clean_text( isset( $control['label'] ) ? $control['label'] : $key, self::MAX_LABEL_CHARS ),
				'responsive' => self::is_responsive_control( $key, $control, $raw_controls ),
			);

			if ( isset( $control['options'] ) && is_array( $control['options'] ) ) {
				$options = self::normalize_options( $control['options'] );
				$rule    = class_exists( 'WPCMCP_Elementor_Policy' ) && WPCMCP_Elementor_Policy::has_listed_keys( $widget_name ) ? WPCMCP_Elementor_Policy::control_rule( $widget_name, $key ) : null;
				if ( isset( $rule['values'] ) ) {
					// Only the values that the writers take.
					$options = array_intersect_key( $options, array_flip( $rule['values'] ) );
				}
				if ( ! empty( $options ) ) {
					$item['options'] = $options;
				}
			}

			if ( array_key_exists( 'default', $control ) ) {
				$default = self::sanitize_default( $type, $control['default'] );
				if ( null !== $default ) {
					$item['default'] = $default;
				}
			}

			if ( 'repeater' === $type && isset( $control['fields'] ) && is_array( $control['fields'] ) ) {
				$fields = self::normalize_repeater_fields( $widget_name, $control['fields'] );
				if ( ! empty( $fields ) ) {
					$item['fields'] = $fields;
				}
			}

			$out[] = $item;
		}

		return $out;
	}

	private static function normalize_repeater_fields( $widget_name, $raw_fields ) {
		$fields = array();
		foreach ( $raw_fields as $raw_key => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$key = isset( $field['name'] ) && is_string( $field['name'] ) && '' !== $field['name'] ? $field['name'] : ( is_string( $raw_key ) ? $raw_key : '' );
			if ( '' === $key ) {
				continue;
			}
			if ( self::is_excluded_control( $widget_name, $key, $field, array( 'content', 'layout', 'style', 'advanced', '' ) ) ) {
				continue;
			}

			$type = isset( $field['type'] ) && is_string( $field['type'] ) ? sanitize_key( $field['type'] ) : 'text';
			$item = array(
				'key'   => $key,
				'type'  => '' !== $type ? $type : 'text',
				'label' => self::clean_text( isset( $field['label'] ) ? $field['label'] : $key, self::MAX_LABEL_CHARS ),
			);

			if ( isset( $field['options'] ) && is_array( $field['options'] ) ) {
				$options = self::normalize_options( $field['options'] );
				if ( ! empty( $options ) ) {
					$item['options'] = $options;
				}
			}

			if ( array_key_exists( 'default', $field ) ) {
				$default = self::sanitize_default( $type, $field['default'] );
				if ( null !== $default ) {
					$item['default'] = $default;
				}
			}

			$fields[] = $item;
		}
		return $fields;
	}

	private static function is_excluded_control( $widget_name, $key, $control, $allowed_tabs ) {
		if ( ! is_string( $key ) || ! preg_match( '/\A[A-Za-z0-9_-]{1,128}\z/', $key ) ) {
			return true;
		}
		if ( 0 === strpos( $key, '__' ) ) {
			return true;
		}
		$lower = strtolower( $key );
		if ( false !== strpos( $lower, 'custom_css' ) || false !== strpos( $lower, 'custom_attributes' ) ) {
			return true;
		}
		if ( 1 === preg_match( self::BLOCKED_KEY_PATTERN, $key ) ) {
			return true;
		}
		if ( ! empty( $control['deprecated'] ) ) {
			return true;
		}
		$type = isset( $control['type'] ) && is_string( $control['type'] ) ? sanitize_key( $control['type'] ) : '';
		if ( in_array( $type, self::SKIP_TYPES, true ) ) {
			return true;
		}
		$tab = isset( $control['tab'] ) && is_string( $control['tab'] ) ? sanitize_key( $control['tab'] ) : '';
		if ( ! in_array( $tab, $allowed_tabs, true ) ) {
			return true;
		}
		// A type with a reviewed list shows exactly the keys that the writers take. No sample value fits all of them.
		if ( class_exists( 'WPCMCP_Elementor_Policy' ) && WPCMCP_Elementor_Policy::has_listed_keys( $widget_name ) ) {
			return null === WPCMCP_Elementor_Policy::control_rule( $widget_name, $key );
		}
		if ( class_exists( 'WPCMCP_Elementor_Policy' ) && method_exists( 'WPCMCP_Elementor_Policy', 'check_settings' ) ) {
			$checked = WPCMCP_Elementor_Policy::check_settings( $widget_name, array( $key => 'x' ) );
			if ( is_wp_error( $checked ) ) {
				return true;
			}
		}
		return false;
	}

	private static function is_responsive_duplicate( $key, $raw_controls ) {
		foreach ( self::RESPONSIVE_SUFFIXES as $suffix ) {
			$len = strlen( $suffix );
			if ( strlen( $key ) > $len && substr( $key, -$len ) === $suffix ) {
				$base = substr( $key, 0, -$len );
				if ( isset( $raw_controls[ $base ] ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private static function is_responsive_control( $key, $control, $raw_controls ) {
		if ( ! empty( $control['is_responsive'] ) ) {
			return true;
		}
		if ( isset( $control['responsive'] ) && is_array( $control['responsive'] ) && ! empty( $control['responsive'] ) ) {
			return true;
		}
		foreach ( self::RESPONSIVE_SUFFIXES as $suffix ) {
			if ( isset( $raw_controls[ $key . $suffix ] ) ) {
				return true;
			}
		}
		return false;
	}

	private static function normalize_options( $raw_options ) {
		$out = array();
		foreach ( $raw_options as $opt_key => $opt_val ) {
			if ( count( $out ) >= self::MAX_OPTIONS ) {
				break;
			}
			$key_str = is_scalar( $opt_key ) ? trim( (string) $opt_key ) : '';
			if ( '' === $key_str ) {
				continue;
			}
			if ( is_array( $opt_val ) ) {
				$label = isset( $opt_val['title'] ) ? self::clean_text( $opt_val['title'], self::MAX_LABEL_CHARS ) : ( isset( $opt_val['label'] ) ? self::clean_text( $opt_val['label'], self::MAX_LABEL_CHARS ) : $key_str );
			} else {
				$label = self::clean_text( $opt_val, self::MAX_LABEL_CHARS );
			}
			$out[ $key_str ] = '' !== $label ? $label : $key_str;
		}
		return $out;
	}

	private static function sanitize_default( $type, $value, $depth = 0 ) {
		if ( $depth > 2 ) {
			return null;
		}
		if ( in_array( $type, array( 'repeater', 'media', 'gallery', 'code', 'raw_html' ), true ) ) {
			return null;
		}
		if ( null === $value || is_bool( $value ) || is_int( $value ) || is_float( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			if ( self::contains_disallowed_asset( $value ) ) {
				return null;
			}
			return self::clean_text( $value, self::MAX_DEFAULT_CHARS );
		}
		if ( is_array( $value ) ) {
			if ( in_array( $type, array( 'icons', 'icon' ), true ) ) {
				if ( isset( $value['library'] ) && 'svg' === strtolower( (string) $value['library'] ) ) {
					return null;
				}
			}
			$clean = array();
			foreach ( $value as $k => $v ) {
				if ( is_string( $k ) && 'url' === strtolower( $k ) && is_string( $v ) && ( '' !== $v && self::contains_disallowed_asset( $v ) ) ) {
					return null;
				}
				$sanitized = self::sanitize_default( '', $v, $depth + 1 );
				if ( null !== $sanitized ) {
					$clean[ $k ] = $sanitized;
				}
			}
			return empty( $clean ) ? null : $clean;
		}
		return null;
	}

	private static function contains_disallowed_asset( $text ) {
		$lower = strtolower( (string) $text );
		return false !== strpos( $lower, '<svg' )
			|| false !== strpos( $lower, 'data:image/' )
			|| false !== strpos( $lower, 'placeholder.' )
			|| false !== strpos( $lower, '/assets/images/' )
			|| false !== strpos( $lower, '.svg' );
	}

	private static function build_example( $widget_name, $controls ) {
		$example = array();
		foreach ( $controls as $control ) {
			if ( count( $example ) >= self::MAX_EXAMPLE_FIELDS ) {
				break;
			}
			$val = self::example_value_for_control( $control, true );
			if ( null === $val ) {
				continue;
			}
			$candidate = array( $control['key'] => $val );
			if ( class_exists( 'WPCMCP_Elementor_Policy' ) && method_exists( 'WPCMCP_Elementor_Policy', 'check_settings' ) ) {
				$checked = WPCMCP_Elementor_Policy::check_settings( $widget_name, $candidate );
				if ( is_wp_error( $checked ) ) {
					continue;
				}
				$example[ $control['key'] ] = $checked[ $control['key'] ];
			} else {
				$example[ $control['key'] ] = $val;
			}
		}

		if ( ! empty( $example ) && class_exists( 'WPCMCP_Elementor_Policy' ) && method_exists( 'WPCMCP_Elementor_Policy', 'check_settings' ) ) {
			$checked = WPCMCP_Elementor_Policy::check_settings( $widget_name, $example );
			return is_wp_error( $checked ) ? array() : $checked;
		}
		return $example;
	}

	private static function example_value_for_control( $control, $allow_repeater ) {
		$type = isset( $control['type'] ) ? (string) $control['type'] : 'text';
		switch ( $type ) {
			case 'text':
			case 'textarea':
			case 'wysiwyg':
				if ( isset( $control['default'] ) && is_string( $control['default'] ) && '' !== $control['default'] ) {
					return $control['default'];
				}
				$label = ! empty( $control['label'] ) ? $control['label'] : $control['key'];
				return self::clean_text( 'Example ' . $label, 60 );
			case 'select':
			case 'select2':
			case 'choose':
			case 'visual_choice':
				if ( isset( $control['options'] ) && is_array( $control['options'] ) && ! empty( $control['options'] ) ) {
					if ( isset( $control['default'] ) && is_scalar( $control['default'] ) && array_key_exists( (string) $control['default'], $control['options'] ) ) {
						return (string) $control['default'];
					}
					$keys = array_keys( $control['options'] );
					return (string) $keys[0];
				}
				return null;
			case 'switcher':
				return ( isset( $control['default'] ) && '' === $control['default'] ) ? '' : 'yes';
			case 'number':
				return ( isset( $control['default'] ) && ( is_int( $control['default'] ) || is_float( $control['default'] ) ) ) ? $control['default'] : 1;
			case 'slider':
				return array( 'size' => 10, 'unit' => 'px' );
			case 'url':
				return array( 'url' => 'https://example.com' );
			case 'media':
				return array( 'id' => '', 'url' => '' );
			case 'color':
				return '#000000';
			case 'repeater':
				if ( ! $allow_repeater || empty( $control['fields'] ) || ! is_array( $control['fields'] ) ) {
					return null;
				}
				$row = array( '_id' => 'item1' );
				foreach ( $control['fields'] as $field ) {
					if ( count( $row ) >= 4 ) {
						break;
					}
					$fv = self::example_value_for_control( $field, false );
					if ( null !== $fv ) {
						$row[ $field['key'] ] = $fv;
					}
				}
				return count( $row ) > 1 ? array( $row ) : null;
			default:
				return null;
		}
	}

	private static function enforce_widget_limit( $entry ) {
		if ( self::encoded_bytes( $entry ) <= self::MAX_WIDGET_BYTES ) {
			return $entry;
		}

		$entry['truncated'] = true;
		$omitted            = array();

		while ( ! empty( $entry['controls'] ) && self::encoded_bytes( $entry ) > self::MAX_WIDGET_BYTES ) {
			$removed             = array_pop( $entry['controls'] );
			$omitted[]           = $removed['key'];
			$entry['omitted_keys'] = array_reverse( $omitted );
		}

		while ( ! empty( $entry['omitted_keys'] ) && self::encoded_bytes( $entry ) > self::MAX_WIDGET_BYTES ) {
			array_pop( $entry['omitted_keys'] );
		}

		return $entry;
	}

	private static function enforce_response_limit( $response ) {
		if ( self::encoded_bytes( $response ) <= self::MAX_RESPONSE_BYTES ) {
			return $response;
		}

		$response['truncated'] = true;

		if ( 'list' === $response['mode'] ) {
			$omitted = array();
			while ( ! empty( $response['widgets'] ) && self::encoded_bytes( $response ) > self::MAX_RESPONSE_BYTES ) {
				$removed                  = array_pop( $response['widgets'] );
				$omitted[]                = $removed['name'];
				$response['omitted_keys'] = array_reverse( $omitted );
			}
			while ( ! empty( $response['omitted_keys'] ) && self::encoded_bytes( $response ) > self::MAX_RESPONSE_BYTES ) {
				array_pop( $response['omitted_keys'] );
			}
			return $response;
		}

		/* Detail mode: trim controls from the largest widget first, then drop trailing widgets if still over budget. */
		while ( self::encoded_bytes( $response ) > self::MAX_RESPONSE_BYTES ) {
			$largest_idx   = -1;
			$largest_bytes = 0;
			foreach ( $response['widgets'] as $idx => $widget ) {
				if ( empty( $widget['controls'] ) ) {
					continue;
				}
				$bytes = self::encoded_bytes( $widget );
				if ( $bytes > $largest_bytes ) {
					$largest_bytes = $bytes;
					$largest_idx   = $idx;
				}
			}
			if ( -1 === $largest_idx ) {
				break;
			}
			$removed = array_pop( $response['widgets'][ $largest_idx ]['controls'] );
			$response['widgets'][ $largest_idx ]['truncated'] = true;
			array_unshift( $response['widgets'][ $largest_idx ]['omitted_keys'], $removed['key'] );
		}

		$omitted_widgets = array();
		while ( ! empty( $response['widgets'] ) && self::encoded_bytes( $response ) > self::MAX_RESPONSE_BYTES ) {
			$removed                  = array_pop( $response['widgets'] );
			$omitted_widgets[]        = $removed['name'];
			$response['omitted_keys'] = array_reverse( $omitted_widgets );
		}

		while ( ! empty( $response['omitted_keys'] ) && self::encoded_bytes( $response ) > self::MAX_RESPONSE_BYTES ) {
			array_pop( $response['omitted_keys'] );
		}

		return $response;
	}

	private static function list_item( $name, $title, $category ) {
		$is_atomic = self::is_atomic( $name );
		$item      = array(
			'name'     => $name,
			'title'    => $title,
			'category' => $category,
			'writable' => ! $is_atomic && self::is_writable( $name ),
		);
		if ( $is_atomic ) {
			$item['use'] = self::ATOMIC_USE_ABILITY;
		}
		return $item;
	}

	private static function is_atomic( $name ) {
		return is_string( $name ) && 0 === strpos( $name, 'e-' );
	}

	private static function is_writable( $name ) {
		if ( ! class_exists( 'WPCMCP_Elementor_Policy' ) || ! method_exists( 'WPCMCP_Elementor_Policy', 'widget_allowed' ) ) {
			return false;
		}
		return (bool) WPCMCP_Elementor_Policy::widget_allowed( $name );
	}

	private static function safe_get_all_widgets() {
		try {
			$all = \Elementor\Plugin::$instance->widgets_manager->get_widget_types();
			return is_array( $all ) ? $all : array();
		} catch ( Throwable $error ) {
			return array();
		}
	}

	private static function get_container_element() {
		if (
			isset( \Elementor\Plugin::$instance->elements_manager )
			&& is_object( \Elementor\Plugin::$instance->elements_manager )
			&& method_exists( \Elementor\Plugin::$instance->elements_manager, 'get_element_types' )
		) {
			try {
				$el = \Elementor\Plugin::$instance->elements_manager->get_element_types( 'container' );
				if ( is_object( $el ) ) {
					return $el;
				}
			} catch ( Throwable $error ) {
				return null;
			}
		}
		return null;
	}

	private static function find_element_or_widget( $name ) {
		if ( 'container' === $name ) {
			$container = self::get_container_element();
			if ( is_object( $container ) ) {
				return $container;
			}
		}
		try {
			$widget = \Elementor\Plugin::$instance->widgets_manager->get_widget_types( $name );
			return is_object( $widget ) ? $widget : null;
		} catch ( Throwable $error ) {
			return null;
		}
	}

	private static function widget_name( $widget, $fallback ) {
		if ( method_exists( $widget, 'get_name' ) ) {
			try {
				$name = sanitize_key( (string) $widget->get_name() );
				if ( '' !== $name ) {
					return $name;
				}
			} catch ( Throwable $error ) {
				// Fall back to key.
			}
		}
		return sanitize_key( (string) $fallback );
	}

	private static function widget_title( $widget, $fallback ) {
		if ( method_exists( $widget, 'get_title' ) ) {
			try {
				$title = self::clean_text( $widget->get_title(), self::MAX_LABEL_CHARS );
				if ( '' !== $title ) {
					return $title;
				}
			} catch ( Throwable $error ) {
				// Fall back to name.
			}
		}
		return self::clean_text( $fallback, self::MAX_LABEL_CHARS );
	}

	private static function widget_category( $widget ) {
		if ( method_exists( $widget, 'get_categories' ) ) {
			try {
				$cats = $widget->get_categories();
				if ( is_array( $cats ) && ! empty( $cats ) ) {
					$first = reset( $cats );
					$clean = self::clean_text( $first, 40 );
					if ( '' !== $clean ) {
						return $clean;
					}
				}
			} catch ( Throwable $error ) {
				// Fall back to general.
			}
		}
		return 'general';
	}

	private static function lower_text( $text ) {
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text );
	}

	private static function encoded_bytes( $data ) {
		$json = wp_json_encode( $data );
		return is_string( $json ) ? strlen( $json ) : self::MAX_RESPONSE_BYTES + 1;
	}

	private static function clean_text( $value, $max_chars ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$text      = (string) $value;
		$text      = preg_replace( '@<(script|style|svg)[^>]*?>.*?</\\1>@si', ' ', $text );
		$text      = strip_tags( (string) $text );
		$text      = preg_replace( '/[\r\n\t]+/', ' ', $text );
		$collapsed = preg_replace( '/\s+/u', ' ', (string) $text );
		$text      = null !== $collapsed ? $collapsed : preg_replace( '/\s+/', ' ', (string) $text );
		$text      = trim( (string) $text );

		if ( '' === $text || $max_chars <= 0 ) {
			return '';
		}

		if ( function_exists( 'mb_substr' ) && function_exists( 'mb_strlen' ) ) {
			if ( mb_strlen( $text, 'UTF-8' ) > $max_chars ) {
				return rtrim( mb_substr( $text, 0, $max_chars, 'UTF-8' ) );
			}
			return $text;
		}

		if ( preg_match_all( '/./u', $text, $matches ) && count( $matches[0] ) > $max_chars ) {
			return rtrim( implode( '', array_slice( $matches[0], 0, $max_chars ) ) );
		}

		if ( strlen( $text ) > $max_chars && ! preg_match( '//u', $text ) ) {
			return rtrim( substr( $text, 0, $max_chars ) );
		}

		return $text;
	}

	private static function input_schema() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'names'            => array(
					'type'        => 'array',
					'description' => '1 to 10 Elementor widget names (or "container") to inspect in detail. Omit to list all registered widgets.',
					'minItems'    => 1,
					'maxItems'    => self::MAX_NAMES,
					'items'       => array(
						'type'      => 'string',
						'minLength' => 1,
						'maxLength' => 80,
					),
				),
				'include_advanced' => array(
					'type'        => 'boolean',
					'description' => 'Include style and advanced controls when inspecting named widgets. Defaults to false (content controls only).',
					'default'     => false,
				),
				'search'           => array(
					'type'        => 'string',
					'description' => 'Optional case-insensitive filter for widget name, title, or category in list mode.',
					'maxLength'   => 100,
				),
			),
			'additionalProperties' => false,
		);
	}

	private static function output_schema() {
		$field_schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'key'     => array( 'type' => 'string' ),
				'type'    => array( 'type' => 'string' ),
				'label'   => array( 'type' => 'string' ),
				'options' => array(
					'type'                 => array( 'object', 'array' ),
					'additionalProperties' => true,
				),
				'default' => array(
					'type' => array( 'string', 'number', 'integer', 'boolean', 'array', 'object', 'null' ),
				),
			),
			'required'             => array( 'key', 'type', 'label' ),
			'additionalProperties' => false,
		);

		$control_schema = array(
			'type'                 => 'object',
			'properties'           => array(
				'key'        => array( 'type' => 'string' ),
				'type'       => array( 'type' => 'string' ),
				'label'      => array( 'type' => 'string' ),
				'responsive' => array( 'type' => 'boolean' ),
				'options'    => array(
					'type'                 => array( 'object', 'array' ),
					'additionalProperties' => true,
				),
				'default'    => array(
					'type' => array( 'string', 'number', 'integer', 'boolean', 'array', 'object', 'null' ),
				),
				'fields'     => array(
					'type'  => 'array',
					'items' => $field_schema,
				),
			),
			'required'             => array( 'key', 'type', 'label', 'responsive' ),
			'additionalProperties' => false,
		);

		return array(
			'type'                 => 'object',
			'properties'           => array(
				'mode'         => array(
					'type' => 'string',
					'enum' => array( 'list', 'detail' ),
				),
				'widgets'      => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'name'         => array( 'type' => 'string' ),
							'title'        => array( 'type' => 'string' ),
							'category'     => array( 'type' => 'string' ),
							'writable'     => array( 'type' => 'boolean' ),
							'use'          => array( 'type' => 'string' ),
							'error'        => array( 'type' => 'string' ),
							'controls'     => array(
								'type'  => 'array',
								'items' => $control_schema,
							),
							'example'      => array(
								'type'                 => 'object',
								'additionalProperties' => true,
							),
							'truncated'    => array( 'type' => 'boolean' ),
							'omitted_keys' => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
						),
						'required'             => array( 'name', 'title', 'category', 'writable' ),
						'additionalProperties' => false,
					),
				),
				'not_found'    => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
				'truncated'    => array( 'type' => 'boolean' ),
				'omitted_keys' => array(
					'type'  => 'array',
					'items' => array( 'type' => 'string' ),
				),
			),
			'required'             => array( 'mode', 'widgets', 'not_found', 'truncated', 'omitted_keys' ),
			'additionalProperties' => false,
		);
	}
}
