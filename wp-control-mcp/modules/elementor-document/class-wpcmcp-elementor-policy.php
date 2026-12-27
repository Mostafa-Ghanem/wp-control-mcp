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

	/*
	 * Widgets whose settings are limited to a reviewed list of controls. A similar widget needs its own list here.
	 * They are writable only while the widget is installed, because a key must also be one of its real controls.
	 */
	const REVIEWED = array( 'nav-menu' );

	/* Legacy elements whose settings may be changed, never added. Their keys are a reviewed list too. */
	const LEGACY = array( 'section', 'column' );

	const RESPONSIVE_SUFFIXES = array( '_widescreen', '_laptop', '_tablet_extra', '_tablet', '_mobile_extra', '_mobile' );

	/* Column count => number of structure presets that Elementor has for it. */
	const STRUCTURES = array( 1 => 1, 2 => 3, 3 => 5, 4 => 1, 5 => 1, 6 => 1, 7 => 1, 8 => 1, 9 => 1, 10 => 1 );

	const MAX_TEXT = 20000;

	/** container or a widgetType. The filter can only remove entries, and a broken filter allows nothing. */
	public static function widget_allowed( $type ) {
		$all = array_merge( self::ALLOWED, self::REVIEWED );
		if ( ! is_string( $type ) || ! in_array( $type, $all, true ) || ( in_array( $type, self::REVIEWED, true ) && null === self::installed_controls( $type ) ) ) {
			return false;
		}
		try {
			$filtered = apply_filters( 'wpcmcp_elementor_allowed_widgets', $all );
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
		if ( is_wp_error( $problem ) ) {
			return $problem;
		}
		if ( self::has_listed_keys( $type ) ) {
			foreach ( $clean as $key => $value ) {
				$problem = self::check_listed_value( $type, $key, $value );
				if ( is_wp_error( $problem ) ) {
					return $problem;
				}
			}
		}
		return $clean;
	}

	/** True when every key that may be written on this type is on a reviewed list. */
	public static function has_listed_keys( $type ) {
		return in_array( $type, self::REVIEWED, true ) || in_array( $type, self::LEGACY, true );
	}

	/**
	 * One key of a type with a reviewed list, with its complete or partial value. Also for the value after a merge.
	 *
	 * @return true|WP_Error
	 */
	public static function check_listed_value( $type, $key, $value ) {
		$rule = self::control_rule( $type, $key );
		if ( null === $rule ) {
			return self::blocked( __( 'This setting cannot be written on this element type.', 'wp-control-mcp' ) );
		}
		return self::value_ok( $rule, $value ) ? true : self::bad_value( $key );
	}

	/** Does a structure preset exist for this number of columns? */
	public static function structure_fits( $structure, $columns ) {
		if ( ! is_string( $structure ) || ! isset( self::STRUCTURES[ $columns ] ) ) {
			return false;
		}
		for ( $preset = 0; $preset < self::STRUCTURES[ $columns ]; $preset++ ) {
			if ( $columns . $preset === $structure ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * A key that a widget does not have yet. It needs a writable widget type, a control with a safe validator, a clean value
	 * as sent, and a valid value after the merge. Also used for a stored key of a reviewed widget that has a rule.
	 *
	 * @return true|WP_Error
	 */
	public static function check_new_setting( $type, $key, $sent, $merged ) {
		$rule = self::widget_allowed( $type ) ? self::control_rule( $type, $key ) : null;
		if ( null === $rule ) {
			/* translators: %s: setting key. */
			return self::error( 'wpcmcp_elementor_setting_not_present', sprintf( __( 'The setting key "%s" is not present on this widget and is not a control that can be added safely.', 'wp-control-mcp' ), sanitize_text_field( (string) $key ) ), 400 );
		}
		if ( self::has_unsafe_markup( $sent ) ) {
			return self::error( 'wpcmcp_elementor_setting_unsafe', __( 'The Elementor setting contains blocked executable markup.', 'wp-control-mcp' ), 400 );
		}
		$clean = self::check_settings( $type, array( $key => $sent ) );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}
		$problem = self::check_values( $merged, $key );
		if ( is_wp_error( $problem ) ) {
			return $problem;
		}
		return self::value_ok( $rule, $merged ) ? true : self::bad_value( $key );
	}

	/**
	 * The validator of one setting key, or null when the key may not be written. Schema hints and both write paths use it.
	 * For a type without a reviewed list it comes from the installed control, and is only needed for keys that are new.
	 */
	public static function control_rule( $type, $key ) {
		if ( ! is_string( $type ) || ! is_string( $key ) || ! preg_match( '/\A[A-Za-z0-9_-]{1,128}\z/', $key ) || 0 === strpos( $key, '__' ) ) {
			return null;
		}
		$base = $key;
		foreach ( self::RESPONSIVE_SUFFIXES as $suffix ) {
			if ( strlen( $key ) > strlen( $suffix ) && substr( $key, -strlen( $suffix ) ) === $suffix ) {
				$base = substr( $key, 0, -strlen( $suffix ) );
				break;
			}
		}

		if ( self::has_listed_keys( $type ) ) {
			$rules = 'nav-menu' === $type ? self::nav_menu_rules() : self::legacy_rules( $type );
			if ( isset( $rules[ $key ] ) ) {
				$rule = $rules[ $key ];
			} elseif ( $base !== $key && isset( $rules[ $base ] ) && ! empty( $rules[ $base ]['responsive'] ) ) {
				$rule = $rules[ $base ];
			} else {
				return null;
			}
			if ( in_array( $type, self::LEGACY, true ) ) {
				return $rule;
			}
			$controls = self::installed_controls( $type );
			$control  = isset( $controls[ $key ] ) ? $controls[ $key ] : ( isset( $controls[ $base ] ) ? $controls[ $base ] : null );
			if ( null === $control ) {
				return null;
			}
			if ( isset( $rule['values'] ) && isset( $control['options'] ) && is_array( $control['options'] ) && $control['options'] ) {
				// Only what this version of the widget offers. An empty value means the default.
				$options        = array_map( 'strval', array_keys( $control['options'] ) );
				$options[]      = '';
				$rule['values'] = array_values( array_intersect( $rule['values'], $options ) );
			}
			return $rule;
		}

		$controls = self::installed_controls( $type );
		if ( isset( $controls[ $key ] ) ) {
			return self::runtime_rule( $controls[ $key ] );
		}
		$control = isset( $controls[ $base ] ) ? $controls[ $base ] : null;
		return is_array( $control ) && ( ! empty( $control['is_responsive'] ) || ! empty( $control['responsive'] ) ) ? self::runtime_rule( $control ) : null;
	}

	/** The controls of an installed widget, or null. */
	private static function installed_controls( $type ) {
		if ( ! class_exists( '\\Elementor\\Plugin' ) || ! isset( \Elementor\Plugin::$instance->widgets_manager ) || ! method_exists( \Elementor\Plugin::$instance->widgets_manager, 'get_widget_types' ) ) {
			return null;
		}
		try {
			$widget   = \Elementor\Plugin::$instance->widgets_manager->get_widget_types( $type );
			$controls = is_object( $widget ) && method_exists( $widget, 'get_controls' ) ? $widget->get_controls() : null;
		} catch ( Throwable $error ) {
			return null;
		}
		return is_array( $controls ) ? $controls : null;
	}

	/** Only control types whose values can be checked. Code, raw HTML, repeaters and galleries have no rule. */
	private static function runtime_rule( $control ) {
		if ( ! is_array( $control ) || ! empty( $control['deprecated'] ) ) {
			return null;
		}
		$type = isset( $control['type'] ) && is_string( $control['type'] ) ? $control['type'] : '';
		switch ( $type ) {
			case 'text':
			case 'textarea':
			case 'wysiwyg':
				// Text that Elementor puts into a style rule must not be able to leave it.
				return array( 'kind' => 'text', 'css' => ! empty( $control['selectors'] ) );
			case 'select':
			case 'choose':
			case 'visual_choice':
				return isset( $control['options'] ) && is_array( $control['options'] ) && $control['options']
					? self::enum( array_map( 'strval', array_keys( $control['options'] ) ) )
					: null;
			case 'switcher':
			case 'popover_toggle':
				$on = isset( $control['return_value'] ) && is_string( $control['return_value'] ) ? $control['return_value'] : 'yes';
				return self::enum( array( '', $on ) );
			case 'number':
				return array(
					'kind' => 'number',
					'min'  => isset( $control['min'] ) && is_numeric( $control['min'] ) ? (float) $control['min'] : -100000,
					'max'  => isset( $control['max'] ) && is_numeric( $control['max'] ) ? (float) $control['max'] : 100000,
				);
			case 'slider':
				return array( 'kind' => 'slider' );
			case 'dimensions':
				return array( 'kind' => 'dimensions' );
			case 'color':
				return array( 'kind' => 'color' );
			case 'font':
				return array( 'kind' => 'font' );
			case 'url':
				return array( 'kind' => 'url' );
			case 'media':
				return array( 'kind' => 'media' );
		}
		return null;
	}

	private static function enum( $values, $responsive = false ) {
		return array( 'kind' => 'enum', 'values' => $values, 'responsive' => $responsive );
	}

	private static function rule( $kind, $responsive = false, $extra = array() ) {
		return $extra + array( 'kind' => $kind, 'responsive' => $responsive );
	}

	/** Layout, background, spacing, visibility and CSS classes of the legacy section and column. */
	private static function legacy_rules( $type ) {
		$rules = array(
			'css_classes'                    => self::rule( 'classes' ),
			'margin'                         => self::rule( 'dimensions', true ),
			'padding'                        => self::rule( 'dimensions', true ),
			'z_index'                        => self::rule( 'number', true, array( 'min' => -10000, 'max' => 100000 ) ),
			'background_background'          => self::enum( array( '', 'classic', 'gradient' ) ),
			'background_color'               => self::rule( 'color' ),
			'background_color_b'             => self::rule( 'color' ),
			'background_color_stop'          => self::rule( 'slider' ),
			'background_color_b_stop'        => self::rule( 'slider' ),
			'background_gradient_type'       => self::enum( array( 'linear', 'radial' ) ),
			'background_gradient_angle'      => self::rule( 'slider' ),
			'background_gradient_position'   => self::enum( array( 'center center', 'center left', 'center right', 'top center', 'top left', 'top right', 'bottom center', 'bottom left', 'bottom right' ) ),
			'background_image'               => self::rule( 'media', true ),
			'background_position'            => self::enum( array( '', 'center center', 'center left', 'center right', 'top center', 'top left', 'top right', 'bottom center', 'bottom left', 'bottom right' ), true ),
			'background_attachment'          => self::enum( array( '', 'scroll', 'fixed' ) ),
			'background_repeat'              => self::enum( array( '', 'no-repeat', 'repeat', 'repeat-x', 'repeat-y' ), true ),
			'background_size'                => self::enum( array( '', 'auto', 'cover', 'contain' ), true ),
		);
		foreach ( array( 'desktop', 'widescreen', 'laptop', 'tablet', 'tablet_extra', 'mobile', 'mobile_extra' ) as $device ) {
			$values = array( '', 'hidden-' . $device );
			if ( 'mobile' === $device ) {
				$values[] = 'hidden-phone'; // Older Elementor versions.
			}
			$rules[ 'hide_' . $device ] = self::enum( $values );
		}
		if ( 'column' === $type ) {
			return $rules + array(
				'_inline_size'          => self::rule( 'number', true, array( 'min' => 1, 'max' => 100, 'empty' => true ) ),
				'content_position'      => self::enum( array( '', 'top', 'center', 'bottom', 'space-between', 'space-around', 'space-evenly' ), true ),
				'align'                 => self::enum( array( '', 'flex-start', 'center', 'flex-end', 'space-between', 'space-around', 'space-evenly' ), true ),
				'space_between_widgets' => self::rule( 'number', true, array( 'min' => 0, 'max' => 1000, 'empty' => true ) ),
			);
		}
		return $rules + array(
			'layout'                => self::enum( array( 'boxed', 'full_width' ) ),
			'content_width'         => self::rule( 'slider' ),
			'gap'                   => self::enum( array( 'default', 'no', 'narrow', 'extended', 'wide', 'wider', 'custom' ) ),
			'gap_columns_custom'    => self::rule( 'slider', true ),
			'height'                => self::enum( array( 'default', 'full', 'min-height' ) ),
			'custom_height'         => self::rule( 'slider', true ),
			'height_inner'          => self::enum( array( 'default', 'full', 'min-height' ) ),
			'custom_height_inner'   => self::rule( 'slider', true ),
			'column_position'       => self::enum( array( 'stretch', 'top', 'middle', 'bottom' ) ),
			'content_position'      => self::enum( array( '', 'top', 'middle', 'bottom', 'space-between', 'space-around', 'space-evenly' ), true ),
			'overflow'              => self::enum( array( '', 'hidden' ) ),
			'stretch_section'       => self::enum( array( '', 'section-stretched' ) ),
			'structure'             => self::enum( self::structure_tokens() ),
			'reverse_order_tablet'  => self::enum( array( '', 'reverse-tablet' ) ),
			'reverse_order_mobile'  => self::enum( array( '', 'reverse-mobile' ) ),
		);
	}

	private static function structure_tokens() {
		$tokens = array();
		foreach ( self::STRUCTURES as $columns => $presets ) {
			for ( $preset = 0; $preset < $presets; $preset++ ) {
				$tokens[] = $columns . $preset;
			}
		}
		return $tokens;
	}

	/** The reviewed controls of the Elementor Pro nav-menu widget. */
	private static function nav_menu_rules() {
		$align = array( '', 'left', 'center', 'right', 'start', 'end', 'justify' );
		$rules = array(
			'menu'                 => self::rule( 'menu' ),
			'layout'               => self::enum( array( 'horizontal', 'vertical', 'dropdown' ) ),
			'align_items'          => self::enum( $align, true ),
			'pointer'              => self::enum( array( 'none', 'underline', 'overline', 'double-line', 'framed', 'background', 'text' ) ),
			'animation_line'       => self::enum( array( 'fade', 'slide', 'grow', 'drop-in', 'drop-out', 'none' ) ),
			'animation_framed'     => self::enum( array( 'fade', 'grow', 'shrink', 'draw', 'corners', 'none' ) ),
			'animation_background' => self::enum( array( 'fade', 'grow', 'shrink', 'sweep-left', 'sweep-right', 'sweep-up', 'sweep-down', 'shutter-in-vertical', 'shutter-out-vertical', 'shutter-in-horizontal', 'shutter-out-horizontal', 'none' ) ),
			'animation_text'       => self::enum( array( 'grow', 'shrink', 'sink', 'float', 'skew', 'rotate', 'none' ) ),
			'dropdown'             => self::enum( array( 'mobile', 'tablet', 'none' ) ),
			'full_width'           => self::enum( array( '', 'stretch' ) ),
			'text_align'           => self::enum( array( 'aside', 'center' ) ),
			'toggle'               => self::enum( array( '', 'burger' ) ),
			'toggle_align'         => self::enum( $align, true ),
			'_css_classes'         => self::rule( 'classes' ),
			'_margin'              => self::rule( 'dimensions', true ),
			'_padding'             => self::rule( 'dimensions', true ),
		);
		foreach ( array( 'color_menu_item', 'color_menu_item_hover', 'pointer_color_menu_item_hover', 'color_menu_item_active', 'pointer_color_menu_item_active', 'color_dropdown_item', 'background_color_dropdown_item', 'color_dropdown_item_hover', 'background_color_dropdown_item_hover', 'color_dropdown_item_active', 'background_color_dropdown_item_active', 'toggle_color', 'toggle_background_color', 'toggle_color_hover', 'toggle_background_color_hover' ) as $key ) {
			$rules[ $key ] = self::rule( 'color' );
		}
		foreach ( array( 'padding_horizontal_menu_item', 'padding_vertical_menu_item', 'menu_space_between', 'padding_horizontal_dropdown_item', 'padding_vertical_dropdown_item', 'dropdown_top_distance', 'pointer_width', 'toggle_size', 'toggle_border_width', 'toggle_border_radius' ) as $key ) {
			$rules[ $key ] = self::rule( 'slider', true );
		}
		foreach ( array( 'menu_typography_', 'dropdown_typography_' ) as $group ) {
			$rules[ $group . 'typography' ]      = self::enum( array( '', 'custom' ) );
			$rules[ $group . 'font_family' ]     = self::rule( 'font' );
			$rules[ $group . 'font_size' ]       = self::rule( 'slider', true );
			$rules[ $group . 'line_height' ]     = self::rule( 'slider', true );
			$rules[ $group . 'letter_spacing' ]  = self::rule( 'slider', true );
			$rules[ $group . 'font_weight' ]     = self::enum( array( '', 'normal', 'bold', '100', '200', '300', '400', '500', '600', '700', '800', '900' ) );
			$rules[ $group . 'text_transform' ]  = self::enum( array( '', 'uppercase', 'lowercase', 'capitalize', 'none' ) );
			$rules[ $group . 'font_style' ]      = self::enum( array( '', 'normal', 'italic', 'oblique' ) );
			$rules[ $group . 'text_decoration' ] = self::enum( array( '', 'underline', 'overline', 'line-through', 'none' ) );
		}
		return $rules;
	}

	/** Is this value, or this part of an object value, valid for the rule? */
	private static function value_ok( $rule, $value ) {
		switch ( $rule['kind'] ) {
			case 'enum':
				return ( is_string( $value ) || is_int( $value ) ) && in_array( (string) $value, $rule['values'], true );
			case 'number':
				return ( '' === $value && ( ! isset( $rule['empty'] ) || $rule['empty'] ) ) || self::in_range( $value, $rule['min'], $rule['max'] );
			case 'text':
				return is_string( $value ) && strlen( $value ) <= self::MAX_TEXT && ( empty( $rule['css'] ) || ! preg_match( '/[{};<>]/', $value ) );
			case 'classes':
				return is_string( $value ) && strlen( $value ) <= 500 && 1 === preg_match( '/\A[A-Za-z0-9_\- ]*\z/', $value );
			case 'color':
				return is_string( $value ) && 1 === preg_match( '/\A(?:|#(?:[0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})|(?:rgb|hsl)a?\(\s*[0-9.%]+(?:\s*[, \/]\s*[0-9.%]+){2,3}\s*\))\z/i', $value );
			case 'font':
				return is_string( $value ) && 1 === preg_match( '/\A[A-Za-z0-9 _-]{0,100}\z/', $value );
			case 'menu':
				foreach ( wp_get_nav_menus() as $menu ) {
					if ( isset( $menu->slug ) && $menu->slug === $value ) {
						return true;
					}
				}
				return false;
			case 'slider':
				return self::object_ok( $value, array( 'unit', 'size', 'sizes' ) )
					&& ( ! isset( $value['sizes'] ) || array() === $value['sizes'] )
					&& self::sizes_ok( $value, array( 'size' ) );
			case 'dimensions':
				return self::object_ok( $value, array( 'unit', 'top', 'right', 'bottom', 'left', 'isLinked' ) )
					&& ( ! isset( $value['isLinked'] ) || is_bool( $value['isLinked'] ) || in_array( $value['isLinked'], array( '', '1', 0, 1 ), true ) )
					&& self::sizes_ok( $value, array( 'top', 'right', 'bottom', 'left' ) );
			case 'url':
				if ( ! self::object_ok( $value, array( 'url', 'is_external', 'nofollow', 'custom_attributes' ) ) ) {
					return false;
				}
				foreach ( $value as $part => $text ) {
					if ( ! is_string( $text ) || ( 'custom_attributes' === $part && '' !== $text ) || ( ( 'is_external' === $part || 'nofollow' === $part ) && ! in_array( $text, array( '', 'on' ), true ) ) ) {
						return false;
					}
				}
				return true;
			case 'media':
				if ( ! self::object_ok( $value, array( 'id', 'url', 'alt', 'source', 'size' ) ) ) {
					return false;
				}
				foreach ( $value as $part => $item ) {
					if ( ! ( is_string( $item ) || ( 'id' === $part && is_int( $item ) ) ) ) {
						return false;
					}
				}
				return true;
		}
		return false;
	}

	private static function object_ok( $value, $keys ) {
		return is_array( $value ) && ! array_diff( array_keys( $value ), $keys );
	}

	/** The unit, and each named size within the bounds of that unit. */
	private static function sizes_ok( $value, $names ) {
		$unit = isset( $value['unit'] ) ? $value['unit'] : 'px';
		$max  = array( 'px' => 5000, '%' => 1000, 'vw' => 1000, 'vh' => 1000, 'em' => 100, 'rem' => 100, 'deg' => 360 );
		if ( ! is_string( $unit ) || ! isset( $max[ $unit ] ) ) {
			return false;
		}
		foreach ( $names as $name ) {
			if ( isset( $value[ $name ] ) && '' !== $value[ $name ] && ! self::in_range( $value[ $name ], -$max[ $unit ], $max[ $unit ] ) ) {
				return false;
			}
		}
		return true;
	}

	private static function in_range( $value, $min, $max ) {
		return ( is_int( $value ) || is_float( $value ) || ( is_string( $value ) && preg_match( '/\A-?(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)\z/', $value ) ) ) && $value >= $min && $value <= $max;
	}

	/** Markup that a new key may not bring in. A stored value is never checked with this. */
	private static function has_unsafe_markup( $value ) {
		if ( is_array( $value ) ) {
			foreach ( $value as $item ) {
				if ( self::has_unsafe_markup( $item ) ) {
					return true;
				}
			}
			return false;
		}
		return is_string( $value ) && 1 === preg_match( '#<\s*/?\s*(?:script|iframe|frame|frameset|object|embed|applet|style|link|meta|base|form|svg|math)\b|<[^>]*[\s/"\']on[a-z]+\s*=#i', $value );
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
			// A legacy section or column that was already there, with nothing but its settings changed.
			$legacy = ! $unchanged && ! is_wp_error( $stored ) && in_array( $el_type, self::LEGACY, true )
				&& isset( $known[ $id ] ) && $known[ $id ]['shell'] === self::shell_hash( $stored );
			if ( $legacy ) {
				if ( ( isset( $element['settings'] ) && ! is_array( $element['settings'] ) ) || ! self::legacy_children_ok( $el_type, $children, $known ) ) {
					return self::invalid( __( 'A section holds columns, and a column holds widgets.', 'wp-control-mcp' ) );
				}
			} elseif ( ! $unchanged ) {
				if ( ! preg_match( '/\A[A-Za-z0-9_-]{1,80}\z/', $id ) || ( isset( $element['settings'] ) && ! is_array( $element['settings'] ) ) ) {
					return self::invalid( __( 'An element has an invalid ID or invalid settings.', 'wp-control-mcp' ) );
				}
				$widget = isset( $element['widgetType'] ) ? $element['widgetType'] : '';
				$type   = 'widget' === $el_type && 'container' !== $widget ? $widget : ( 'container' === $el_type && '' === $widget ? 'container' : '' );
				if ( ! self::widget_allowed( $type ) ) {
					return self::error( 'wpcmcp_elementor_widget_not_allowed', __( 'A new or changed element has a type that may not be written.', 'wp-control-mcp' ), 400 );
				}
			}
			if ( $children && 'container' !== $el_type && ! $unchanged && ! $legacy ) {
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
				$known[ (string) $element['id'] ] = array( 'own' => self::own_hash( $element ), 'shell' => self::shell_hash( $element ), 'children' => self::child_ids( $element ) );
			}
			self::index( isset( $element['elements'] ) ? $element['elements'] : array(), $known );
		}
	}

	private static function own_hash( $element ) {
		unset( $element['elements'] );
		return WPCMCP_Guard::state_hash( $element );
	}

	/** What an element is, without its children and settings. */
	private static function shell_hash( $element ) {
		unset( $element['settings'] );
		return self::own_hash( $element );
	}

	/** Columns in a section. In a column widgets, and inner sections that were already on the page. */
	private static function legacy_children_ok( $el_type, $children, $known ) {
		foreach ( $children as $child ) {
			$child_type = is_array( $child ) && isset( $child['elType'] ) ? $child['elType'] : '';
			$existing   = is_array( $child ) && isset( $child['id'] ) && is_scalar( $child['id'] ) && isset( $known[ (string) $child['id'] ] );
			if ( 'section' === $el_type ? 'column' !== $child_type : ! ( 'widget' === $child_type || ( 'section' === $child_type && $existing ) ) ) {
				return false;
			}
		}
		return true;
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

	private static function bad_value( $key ) {
		/* translators: %s: setting key. */
		return self::error( 'wpcmcp_elementor_setting_invalid', sprintf( __( 'The value of "%s" is not allowed.', 'wp-control-mcp' ), sanitize_text_field( (string) $key ) ), 400 );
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
