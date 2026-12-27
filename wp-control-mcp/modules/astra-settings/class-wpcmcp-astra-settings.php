<?php
/** Version-checked guarded access to a finite set of Astra theme settings. */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Astra_Settings {
	const RESOURCE_TYPE = 'astra_settings';
	const RESOURCE_ID   = 'site';
	const VERSION       = 1;
	const MIN_ASTRA_VERSION = '4.14.5';
	const MAX_ASTRA_VERSION = '5.0.0';
	const FONTS          = array( 'body-font-family', 'headings-font-family' );
	const WEIGHTS        = array( 'body-font-weight', 'headings-font-weight' );
	const RESPONSIVE     = array( 'font-size-body', 'font-size-h1', 'font-size-h2', 'font-size-h3', 'font-size-h4', 'font-size-h5', 'font-size-h6' );
	const DEVICES        = array( 'desktop', 'tablet', 'mobile' );
	const UNITS          = array( 'px', 'em', 'rem', 'vw' );
	const LAYOUTS        = array( 'normal-width-container', 'narrow-width-container', 'full-width-container' );
	const SIDEBARS       = array( 'default', 'left-sidebar', 'right-sidebar', 'no-sidebar' );
	const SIZE_LIMITS    = array( 'px' => array( 1, 200 ), 'em' => array( 0.1, 20 ), 'rem' => array( 0.1, 20 ), 'vw' => array( 0.1, 25 ) );
	const EXTRAS         = array( 'body-font-extras', 'headings-font-extras' );
	const SETTINGS       = array(
		'body-font-family', 'headings-font-family', 'body-font-weight', 'headings-font-weight',
		'font-size-body', 'font-size-h1', 'font-size-h2', 'font-size-h3', 'font-size-h4', 'font-size-h5', 'font-size-h6',
		'body-font-extras.line-height', 'headings-font-extras.line-height', 'ast-site-content-layout', 'site-content-width',
		'site-sidebar-layout', 'single-page-sidebar-layout', 'single-post-sidebar-layout', 'archive-post-sidebar-layout',
	);

	public static function abilities() {
		return array(
			array(
				'name'          => 'astra-settings-get',
				'label'         => 'Get Astra Settings',
				'description'   => 'Read a finite, version-checked set of Astra typography, container, and sidebar settings. Only supported settings are returned; unrelated option data is not exposed.',
				'mode'          => 'read',
				'capability'    => 'manage_options',
				'callback'      => array( __CLASS__, 'get_settings' ),
				'input_schema'  => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'settings'   => self::output_settings_schema(),
						'state_hash' => array( 'type' => 'string' ),
					),
					'required'             => array( 'settings', 'state_hash' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'Astra', 'theme settings', 'typography', 'fonts', 'container', 'sidebar' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'astra-settings-update',
				'label'         => 'Update Astra Settings',
				'description'   => 'Apply a typed patch to supported Astra typography, container, or sidebar settings. Requires manage_options and edit_theme_options on an Astra theme or child theme. Dry-run first, then confirm with its fresh full-option state hash.',
				'mode'          => 'write',
				'capability'    => 'manage_options',
				'callback'      => array( __CLASS__, 'update_settings' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array( 'settings' => self::settings_schema() ),
					array( 'settings' )
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'applied'          => array( 'type' => 'boolean' ),
						'dry_run'          => array( 'type' => 'boolean' ),
						'state_hash'       => array( 'type' => 'string' ),
						'checkpoint_id'    => array( 'type' => 'integer' ),
						'audit_request_id' => array( 'type' => 'string' ),
						'changed_fields'   => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => self::SETTINGS ) ),
						'settings'         => self::output_settings_schema(),
					),
					'required'             => array( 'applied', 'dry_run', 'state_hash', 'checkpoint_id', 'audit_request_id', 'changed_fields', 'settings' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'Astra', 'theme settings', 'typography', 'fonts', 'container', 'sidebar', 'update' ),
				'idempotent'    => true,
			),
		);
	}

	private static function settings_schema() {
		$properties = array();
		foreach ( self::FONTS as $key ) { $properties[ $key ] = array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 80 ); }
		foreach ( self::WEIGHTS as $key ) { $properties[ $key ] = array( 'type' => 'string', 'enum' => self::weight_values() ); }
		$responsive = array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false );
		foreach ( self::DEVICES as $device ) {
			$responsive['properties'][ $device ] = array( 'type' => array( 'number', 'string' ) );
			$responsive['properties'][ $device . '-unit' ] = array( 'type' => 'string', 'enum' => self::UNITS );
		}
		foreach ( self::RESPONSIVE as $key ) { $properties[ $key ] = $responsive; }
		$properties['body-font-extras.line-height'] = array( 'type' => array( 'number', 'string' ) );
		$properties['headings-font-extras.line-height'] = array( 'type' => array( 'number', 'string' ) );
		$properties['ast-site-content-layout'] = array( 'type' => 'string', 'enum' => self::LAYOUTS );
		$properties['site-content-width'] = array( 'type' => 'number', 'minimum' => 500, 'maximum' => 2500 );
		foreach ( array( 'site-sidebar-layout', 'single-page-sidebar-layout', 'single-post-sidebar-layout', 'archive-post-sidebar-layout' ) as $key ) {
			$properties[ $key ] = array( 'type' => 'string', 'enum' => self::sidebar_values( $key ) );
		}
		return array( 'type' => 'object', 'properties' => $properties, 'additionalProperties' => false );
	}

	/* Open on purpose: Astra and its importers also store values that this module does not write. */
	private static function output_settings_schema() {
		$properties = array();
		foreach ( array_diff( self::SETTINGS, self::RESPONSIVE ) as $key ) { $properties[ $key ] = array( 'type' => array( 'string', 'number', 'null' ) ); }
		$responsive = array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false );
		foreach ( self::DEVICES as $device ) {
			$responsive['properties'][ $device ] = array( 'type' => array( 'number', 'string' ) );
			$responsive['properties'][ $device . '-unit' ] = array( 'type' => array( 'string', 'number' ) );
		}
		foreach ( self::RESPONSIVE as $key ) { $properties[ $key ] = $responsive; }
		return array( 'type' => 'object', 'properties' => $properties, 'required' => self::SETTINGS, 'additionalProperties' => false );
	}

	public static function boot() {
		add_filter( 'wpcmcp_checkpoint_restorers', array( __CLASS__, 'register_restorer' ) );
		add_filter( 'wpcmcp_guardrail_resource_targets', array( __CLASS__, 'guardrail_resource_targets' ), 10, 3 );
		add_filter( 'wpcmcp_guardrail_targets', array( __CLASS__, 'guardrail_targets' ) );
	}

	public static function guardrail_targets( $targets ) {
		$targets = is_array( $targets ) ? $targets : array();
		$targets['grenada-wp-control/astra-settings-update'] = static function () {
			return apply_filters( 'wpcmcp_guardrail_resource_targets', null, self::RESOURCE_TYPE, self::RESOURCE_ID );
		};
		return $targets;
	}

	public static function guardrail_resource_targets( $targets, $resource_type, $resource_id ) {
		if ( self::RESOURCE_TYPE !== $resource_type ) { return $targets; }
		if ( self::RESOURCE_ID !== (string) $resource_id ) { return null; }
		$types = function_exists( 'get_post_types' ) ? get_post_types( array( 'public' => true ), 'names' ) : array();
		$types = is_array( $types ) ? array_values( array_filter( $types, 'is_string' ) ) : array();
		$posts = array();
		foreach ( array( get_option( 'page_on_front', 0 ), get_option( 'page_for_posts', 0 ) ) as $id ) {
			$id = is_int( $id ) ? $id : ( is_string( $id ) && ctype_digit( $id ) ? (int) $id : 0 );
			if ( $id > 0 ) { $posts[] = $id; }
		}
		return array( 'posts' => array_values( array_unique( $posts ) ), 'types' => array_values( array_unique( $types ) ), 'areas' => array(), 'site' => true );
	}

	public static function register_restorer( $restorers ) {
		$restorers = is_array( $restorers ) ? $restorers : array();
		$restorers[ self::RESOURCE_TYPE ] = array(
			'read'    => static function ( $site ) { return self::checkpoint_read( (string) $site ); },
			'restore' => static function ( $site, $state ) { return self::checkpoint_restore( (string) $site, $state ); },
			'same'    => static function ( $now, $state ) { return self::same_state( $now, $state ); },
			'public'  => static function ( $state ) { return self::public_state( $state ); },
		);
		return $restorers;
	}

	public static function get_settings( $input = array() ) {
		if ( ! is_array( $input ) || ! self::only_keys( $input, array() ) ) {
			return self::error( 'wpcmcp_astra_settings_input_invalid', 'The Astra settings request is invalid.', 400 );
		}
		$ready = self::authorize();
		if ( is_wp_error( $ready ) ) { return $ready; }
		$state = self::read_state();
		if ( is_wp_error( $state ) ) { return $state; }
		return array( 'settings' => self::settings_view( $state ), 'state_hash' => WPCMCP_Guard::state_hash( $state ) );
	}

	public static function update_settings( $input = array() ) {
		$allowed = array( 'settings', 'confirm', 'dry_run', 'expected_state_hash' );
		if ( ! is_array( $input ) || ! self::only_keys( $input, $allowed ) || ! isset( $input['settings'] ) || ! is_array( $input['settings'] ) || self::is_list( $input['settings'] ) || ! $input['settings'] ) {
			return self::error( 'wpcmcp_astra_settings_input_invalid', 'The Astra settings patch is invalid.', 400 );
		}
		foreach ( array( 'confirm', 'dry_run' ) as $flag ) {
			if ( array_key_exists( $flag, $input ) && ! is_bool( $input[ $flag ] ) ) { return self::error( 'wpcmcp_astra_settings_input_invalid', 'Write flags must be booleans.', 400 ); }
		}
		if ( isset( $input['expected_state_hash'] ) && ( ! is_string( $input['expected_state_hash'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $input['expected_state_hash'] ) ) ) {
			return self::error( 'wpcmcp_astra_settings_input_invalid', 'The expected Astra state hash is invalid.', 400 );
		}
		$ready = self::authorize();
		if ( is_wp_error( $ready ) ) { return $ready; }
		$before = self::read_state();
		if ( is_wp_error( $before ) ) { return $before; }
		$patch = self::validate_patch( $input['settings'], $before );
		if ( is_wp_error( $patch ) ) { return $patch; }
		$expected_option_hash = null;
		$spec = array(
			'ability'       => 'astra-settings-update',
			'operation'     => 'update',
			'resource_type' => self::RESOURCE_TYPE,
			'resource_id'   => self::RESOURCE_ID,
			'input'         => $input,
			'read'          => static function () { return self::read_state(); },
			'apply'         => static function ( $state ) use ( $patch, &$expected_option_hash ) { return self::apply_patch( $state, $patch, $expected_option_hash ); },
			'verify'        => static function ( $after, $state ) use ( $patch, &$expected_option_hash ) { return self::verify_patch( $after, $patch, $expected_option_hash ); },
			'restore'       => static function ( $state ) { return self::restore_state( self::RESOURCE_ID, $state ); },
			'same'          => array( __CLASS__, 'same_state' ),
		);
		$result = WPCMCP_Guard::run_write( $spec );
		if ( is_wp_error( $result ) ) { return $result; }
		return array(
			'applied'          => (bool) $result['applied'],
			'dry_run'          => (bool) $result['dry_run'],
			'state_hash'       => $result['state_hash'],
			'checkpoint_id'    => (int) $result['checkpoint_id'],
			'audit_request_id' => (string) $result['audit_request_id'],
			'changed_fields'   => array_values( $patch['changed_fields'] ),
			'settings'         => self::settings_view( $result['after'] ),
		);
	}

	private static function validate_patch( $settings, $state ) {
		if ( ! self::only_keys( $settings, self::SETTINGS ) || count( $settings ) > count( self::SETTINGS ) ) {
			return self::error( 'wpcmcp_astra_settings_field_invalid', 'The patch contains an unsupported Astra control.', 400 );
		}
		$leaves = array();
		foreach ( $settings as $field => $value ) {
			if ( in_array( $field, self::RESPONSIVE, true ) ) {
				if ( ! is_array( $value ) || ! $value || self::is_list( $value ) || ! self::only_keys( $value, self::responsive_keys() ) ) {
					return self::error( 'wpcmcp_astra_settings_field_invalid', 'A responsive font-size patch has an unsupported shape.', 400 );
				}
				foreach ( $value as $part => $part_value ) {
					if ( ! self::valid_responsive_value( $part, $part_value ) ) { return self::error( 'wpcmcp_astra_settings_field_invalid', 'A responsive font-size value or unit is invalid.', 400 ); }
					$path = array( $field, $part );
					$leaves[ implode( '.', $path ) ] = array( 'path' => $path, 'value' => $part_value );
				}
				if ( ! self::valid_effective_sizes( $field, $value, $state ) ) { return self::error( 'wpcmcp_astra_settings_field_invalid', 'A font size is outside the range of its unit: px 1 to 200, em and rem 0.1 to 20, vw 0.1 to 25.', 400 ); }
				continue;
			}
			if ( ! self::valid_control_value( $field, $value ) ) {
				return self::error( 'wpcmcp_astra_settings_field_invalid', 'An Astra control value is invalid.', 400 );
			}
			if ( in_array( $field, array( 'body-font-extras.line-height', 'headings-font-extras.line-height' ), true ) && '' !== $value && ! in_array( self::line_height_unit( substr( $field, 0, -12 ) ), array( '', 'em' ), true ) ) {
				return self::error( 'wpcmcp_astra_settings_line_height_unit', 'Astra uses a px or rem line height here, and this tool writes only ratios. Change the unit in the Customizer first.', 409 );
			}
			$path = self::path_for( $field );
			$leaves[ $field ] = array( 'path' => $path, 'value' => $value );
		}
		$changed = array();
		foreach ( $settings as $field => $value ) {
			if ( in_array( $field, self::RESPONSIVE, true ) ) {
				foreach ( $value as $part => $part_value ) {
					$key = $field . '.' . $part;
					$before = isset( $state['managed'][ $key ] ) && $state['managed'][ $key ]['exists'] ? $state['managed'][ $key ]['value'] : null;
					if ( $before !== $part_value ) { $changed[ $field ] = true; }
				}
			} else {
				$before = isset( $state['managed'][ $field ] ) && $state['managed'][ $field ]['exists'] ? $state['managed'][ $field ]['value'] : null;
				if ( $before !== $value ) { $changed[ $field ] = true; }
			}
		}
		return array( 'leaves' => $leaves, 'changed_fields' => array_keys( $changed ) );
	}

	private static function apply_patch( $before, $patch, &$expected_option_hash ) {
		$current = self::read_state();
		if ( is_wp_error( $current ) || ! self::same_state( $current, $before ) || $current['option_hash'] !== $before['option_hash'] || $current['option_exists'] !== $before['option_exists'] ) {
			return self::error( 'wpcmcp_astra_settings_conflict', 'The Astra option changed before the write began.', 409 );
		}
		if ( ! $patch['changed_fields'] ) {
			$expected_option_hash = $current['option_hash'];
			return true;
		}
		$option = self::option_value();
		if ( is_wp_error( $option ) ) { return $option; }
		$merged = $option['exists'] ? $option['value'] : array();
		// Astra merges its defaults per top-level key only, so a new group must be complete.
		foreach ( $patch['leaves'] as $leaf ) {
			$group = $leaf['path'][0];
			if ( isset( $current['seeds'][ $group ] ) && ! array_key_exists( $group, $merged ) ) { $merged[ $group ] = $current['seeds'][ $group ]; }
		}
		foreach ( $patch['leaves'] as $leaf ) { self::set_path( $merged, $leaf['path'], $leaf['value'] ); }
		$expected_option_hash = WPCMCP_Guard::state_hash( $merged );
		update_option( 'astra-settings', $merged );
		$actual = self::option_value();
		if ( is_wp_error( $actual ) || ! $actual['exists'] || $actual['value'] !== $merged ) {
			return self::error( 'wpcmcp_astra_settings_write_failed', 'The Astra settings option did not persist exactly.', 500 );
		}
		do_action( 'wpcmcp_astra_settings_option_updated' );
		$refreshed = self::refresh_astra();
		if ( is_wp_error( $refreshed ) ) { return $refreshed; }
		$invalidated = self::invalidate_css();
		if ( is_wp_error( $invalidated ) ) { return $invalidated; }
		return true;
	}

	private static function verify_patch( $after, $patch, $expected_option_hash ) {
		if ( ! is_array( $after ) || ! isset( $after['option_hash'], $after['managed'] ) || $after['option_hash'] !== $expected_option_hash ) { return false; }
		foreach ( $patch['leaves'] as $key => $leaf ) {
			if ( ! isset( $after['managed'][ $key ] ) || ! $after['managed'][ $key ]['exists'] || $after['managed'][ $key ]['value'] !== $leaf['value'] ) { return false; }
		}
		return true;
	}

	private static function restore_state( $site, $state ) {
		$ready = self::authorize();
		if ( is_wp_error( $ready ) ) { return $ready; }
		if ( self::RESOURCE_ID !== $site || ! self::valid_snapshot( $state ) ) {
			return self::error( 'wpcmcp_astra_settings_restore_unsafe', 'This Astra checkpoint cannot be restored safely.', 409 );
		}
		$current = self::read_state();
		if ( is_wp_error( $current ) ) { return $current; }
		$option = self::option_value();
		if ( is_wp_error( $option ) ) { return $option; }
		$merged = $option['exists'] ? $option['value'] : array();
		foreach ( $state['managed'] as $key => $entry ) {
			$path = self::snapshot_path( $key );
			if ( $entry['exists'] ) { self::set_path( $merged, $path, $entry['value'] ); }
			else { self::unset_path( $merged, $path ); }
		}
		// Drop a group that did not exist, unless someone has since changed one of its other values.
		foreach ( $state['containers'] as $container => $existed ) {
			if ( $existed || ! isset( $merged[ $container ] ) || ! is_array( $merged[ $container ] ) ) { continue; }
			$seed   = isset( $state['seeds'][ $container ] ) ? $state['seeds'][ $container ] : array();
			$edited = false;
			foreach ( $merged[ $container ] as $key => $value ) {
				if ( ! array_key_exists( $key, $seed ) || $seed[ $key ] !== $value ) { $edited = true; }
			}
			if ( ! $edited ) { unset( $merged[ $container ] ); }
		}
		$expected_exists = $state['option_exists'] || (bool) $merged;
		if ( ! $expected_exists ) {
			delete_option( 'astra-settings' );
		} else {
			update_option( 'astra-settings', $merged );
		}
		$after = self::option_value();
		if ( is_wp_error( $after ) || $after['exists'] !== $expected_exists || ( $expected_exists && $after['value'] !== $merged ) || ! self::snapshot_matches_option( $state, $after ) ) {
			return self::error( 'wpcmcp_astra_settings_restore_failed', 'The managed Astra settings could not be restored exactly.', 500 );
		}
		$refreshed = self::refresh_astra();
		if ( is_wp_error( $refreshed ) ) { return $refreshed; }
		$invalidated = self::invalidate_css();
		if ( is_wp_error( $invalidated ) ) { return $invalidated; }
		return true;
	}

	private static function snapshot_matches_option( $state, $option ) {
		if ( $state['option_exists'] && ! $option['exists'] ) { return false; }
		foreach ( $state['managed'] as $key => $entry ) {
			$path = self::snapshot_path( $key );
			$now = self::path_value( $option['exists'] ? $option['value'] : array(), $path );
			if ( $entry['exists'] !== $now['exists'] || ( $entry['exists'] && $entry['value'] !== $now['value'] ) ) { return false; }
		}
		return true;
	}

	private static function checkpoint_read( $site ) {
		$ready = self::authorize();
		if ( is_wp_error( $ready ) ) { return $ready; }
		if ( self::RESOURCE_ID !== $site ) { return self::error( 'wpcmcp_astra_settings_restore_unsafe', 'This Astra checkpoint target is invalid.', 409 ); }
		return self::read_state();
	}

	private static function checkpoint_restore( $site, $state ) {
		return self::restore_state( $site, $state );
	}

	public static function same_state( $now, $state ) {
		return self::valid_snapshot( $now ) && self::valid_snapshot( $state ) && $now['managed'] === $state['managed'];
	}

	private static function public_state( $state ) {
		if ( ! self::valid_snapshot( $state ) ) { return array( 'state_hash' => WPCMCP_Guard::state_hash( is_array( $state ) ? $state : array() ) ); }
		return array( 'state_hash' => WPCMCP_Guard::state_hash( $state ), 'managed_fields' => self::SETTINGS );
	}

	private static function read_state() {
		$ready = self::authorize();
		if ( is_wp_error( $ready ) ) { return $ready; }
		$option = self::option_value();
		if ( is_wp_error( $option ) ) { return $option; }
		$raw = $option['exists'] ? $option['value'] : array();
		$managed = array();
		foreach ( self::direct_paths() as $key => $path ) {
			$entry = self::path_value( $raw, $path );
			if ( $entry['exists'] && ! self::valid_existing_value( $entry['value'] ) ) {
				return self::error( 'wpcmcp_astra_settings_store_unsupported', 'A managed Astra setting has an unsupported stored value.', 409 );
			}
			$managed[ $key ] = $entry;
		}
		foreach ( self::RESPONSIVE as $field ) {
			foreach ( self::responsive_keys() as $part ) {
				$key = $field . '.' . $part;
				$entry = self::path_value( $raw, array( $field, $part ) );
				if ( $entry['exists'] && ! self::valid_existing_value( $entry['value'] ) ) {
					return self::error( 'wpcmcp_astra_settings_store_unsupported', 'A responsive Astra font setting has an unsupported stored value.', 409 );
				}
				$managed[ $key ] = $entry;
			}
		}
		$containers = array();
		$seeds      = array();
		$defaults   = is_callable( array( 'Astra_Theme_Options', 'defaults' ) ) ? Astra_Theme_Options::defaults() : array();
		foreach ( array_merge( self::RESPONSIVE, self::EXTRAS ) as $container ) {
			if ( array_key_exists( $container, $raw ) && ! is_array( $raw[ $container ] ) ) {
				return self::error( 'wpcmcp_astra_settings_store_unsupported', 'A nested Astra option has an unsupported shape.', 409 );
			}
			$containers[ $container ] = array_key_exists( $container, $raw );
			if ( ! $containers[ $container ] && is_array( $defaults ) && isset( $defaults[ $container ] ) && is_array( $defaults[ $container ] ) ) { $seeds[ $container ] = array_filter( $defaults[ $container ], 'is_scalar' ); }
		}
		return array(
			'version'        => self::VERSION,
			'option_exists'  => $option['exists'],
			'option_hash'    => WPCMCP_Guard::state_hash( $option['exists'] ? $option['value'] : array( '__absent' => true ) ),
			'managed'        => $managed,
			'containers'     => $containers,
			'seeds'          => $seeds,
		);
	}

	private static function option_value() {
		$missing = new stdClass();
		$value = get_option( 'astra-settings', $missing );
		$exists = $missing !== $value;
		if ( $exists && ! is_array( $value ) ) {
			return self::error( 'wpcmcp_astra_settings_store_corrupt', 'The Astra settings option is not a map.', 500 );
		}
		return array( 'exists' => $exists, 'value' => $exists ? $value : array() );
	}

	private static function authorize() {
		if ( ! current_user_can( 'manage_options' ) || ! current_user_can( 'edit_theme_options' ) ) {
			return self::error( 'wpcmcp_astra_settings_forbidden', 'You need manage_options and edit_theme_options to manage Astra settings.', 403 );
		}
		if ( ! function_exists( 'get_template' ) || 'astra' !== get_template() ) {
			return self::error( 'wpcmcp_astra_settings_theme_inactive', 'Astra or an Astra child theme must be active.', 409 );
		}
		if ( ! function_exists( 'wp_get_theme' ) || ! class_exists( 'Astra_Theme_Options' ) || ! is_callable( array( 'Astra_Theme_Options', 'refresh' ) ) ) {
			return self::error( 'wpcmcp_astra_settings_unavailable', 'The installed Astra settings API is unavailable.', 503 );
		}
		$theme = wp_get_theme( 'astra' );
		$version = is_object( $theme ) && is_callable( array( $theme, 'get' ) ) ? $theme->get( 'Version' ) : '';
		if ( ! is_string( $version ) || ! preg_match( '/\A[0-9]+(?:\.[0-9]+){1,3}(?:[-+][A-Za-z0-9.-]+)?\z/', $version ) || version_compare( $version, self::MIN_ASTRA_VERSION, '<' ) || ! version_compare( $version, self::MAX_ASTRA_VERSION, '<' ) ) {
			return self::error( 'wpcmcp_astra_settings_unsupported', 'This Astra release is outside the reviewed settings contract.', 409 );
		}
		return true;
	}

	private static function valid_control_value( $key, $value ) {
		if ( in_array( $key, self::FONTS, true ) ) {
			return self::valid_font_family( $value );
		}
		if ( in_array( $key, self::WEIGHTS, true ) ) {
			return is_string( $value ) && in_array( $value, self::weight_values(), true );
		}
		if ( in_array( $key, array( 'body-font-extras.line-height', 'headings-font-extras.line-height' ), true ) ) {
			return self::valid_line_height( $value );
		}
		if ( 'ast-site-content-layout' === $key ) { return is_string( $value ) && in_array( $value, self::LAYOUTS, true ); }
		if ( 'site-content-width' === $key ) { return self::valid_number( $value, 500, 2500 ); }
		if ( in_array( $key, array( 'site-sidebar-layout', 'single-page-sidebar-layout', 'single-post-sidebar-layout', 'archive-post-sidebar-layout' ), true ) ) {
			return is_string( $value ) && in_array( $value, self::sidebar_values( $key ), true );
		}
		return false;
	}

	/* The global layout is what 'default' means for the others, so it cannot be 'default' itself. */
	private static function sidebar_values( $key ) {
		return 'site-sidebar-layout' === $key ? array_values( array_diff( self::SIDEBARS, array( 'default' ) ) ) : self::SIDEBARS;
	}

	/* Every size that the patch touches must fit the unit that it will have after the write. */
	private static function valid_effective_sizes( $field, $patch, $state ) {
		$now = static function ( $part ) use ( $field, $patch, $state ) {
			if ( array_key_exists( $part, $patch ) ) { return $patch[ $part ]; }
			$entry = $state['managed'][ $field . '.' . $part ];
			if ( $entry['exists'] ) { return $entry['value']; }
			return isset( $state['seeds'][ $field ][ $part ] ) ? $state['seeds'][ $field ][ $part ] : '';
		};
		foreach ( self::DEVICES as $device ) {
			if ( ! array_key_exists( $device, $patch ) && ! array_key_exists( $device . '-unit', $patch ) ) { continue; }
			$size = $now( $device );
			$unit = $now( $device . '-unit' );
			$unit = isset( self::SIZE_LIMITS[ $unit ] ) ? $unit : 'px';
			if ( '' !== $size && ! self::valid_number( $size, self::SIZE_LIMITS[ $unit ][0], self::SIZE_LIMITS[ $unit ][1] ) ) { return false; }
		}
		return true;
	}

	private static function line_height_unit( $group ) {
		$option = self::option_value();
		$unit   = is_wp_error( $option ) ? array( 'value' => '' ) : self::path_value( $option['value'], array( $group, 'line-height-unit' ) );
		return (string) $unit['value'];
	}

	/* Stored values may be outside the write rules (font weight 400 as a number, a % size, a px line height). They only have to be safe to show and to put back. */
	private static function valid_existing_value( $value ) {
		return is_int( $value ) || ( is_float( $value ) && is_finite( $value ) ) || ( is_string( $value ) && strlen( $value ) <= 1000 && 1 === preg_match( '/\A[^\x00-\x1F\x7F<>{};]*\z/u', $value ) );
	}

	private static function valid_responsive_value( $part, $value ) {
		if ( in_array( $part, self::DEVICES, true ) ) {
			return '' === $value || self::valid_number( $value, 0.1, 200 );
		}
		$device = substr( $part, 0, -5 );
		return in_array( $device, self::DEVICES, true ) && is_string( $value ) && in_array( $value, self::UNITS, true );
	}

	private static function valid_font_family( $value ) {
		return is_string( $value ) && 1 === preg_match( '/\A[\p{L}\p{N} _\x27",.-]{1,80}\z/u', $value ) && 0 === substr_count( $value, "'" ) % 2 && 0 === substr_count( $value, '"' ) % 2;
	}

	private static function valid_line_height( $value ) {
		if ( '' === $value ) { return true; }
		if ( is_string( $value ) && ! preg_match( '/\A(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)\z/', $value ) ) { return false; }
		return self::valid_number( $value, 0.5, 3.5 );
	}

	private static function valid_number( $value, $min, $max ) {
		if ( is_bool( $value ) || ! ( is_int( $value ) || is_float( $value ) || ( is_string( $value ) && preg_match( '/\A(?:[0-9]+(?:\.[0-9]+)?|\.[0-9]+)\z/', $value ) ) ) ) { return false; }
		$number = (float) $value;
		return is_finite( $number ) && $number >= $min && $number <= $max;
	}

	private static function weight_values() {
		return array( 'inherit', 'normal', 'bold', '100', '200', '300', '400', '500', '600', '700', '800', '900' );
	}

	private static function responsive_keys() {
		$keys = array();
		foreach ( self::DEVICES as $device ) { $keys[] = $device; $keys[] = $device . '-unit'; }
		return $keys;
	}

	private static function direct_paths() {
		$paths = array();
		foreach ( array_merge( self::FONTS, self::WEIGHTS, array( 'body-font-extras.line-height', 'headings-font-extras.line-height', 'ast-site-content-layout', 'site-content-width', 'site-sidebar-layout', 'single-page-sidebar-layout', 'single-post-sidebar-layout', 'archive-post-sidebar-layout' ) ) as $field ) {
			$paths[ $field ] = self::path_for( $field );
		}
		return $paths;
	}

	private static function path_for( $field ) {
		if ( false !== strpos( $field, '.' ) ) { return explode( '.', $field ); }
		return array( $field );
	}

	private static function snapshot_path( $key ) {
		return explode( '.', $key );
	}

	private static function path_value( $root, $path ) {
		$node = $root;
		foreach ( $path as $key ) {
			if ( ! is_array( $node ) || ! array_key_exists( $key, $node ) ) { return array( 'exists' => false, 'value' => null ); }
			$node = $node[ $key ];
		}
		return array( 'exists' => true, 'value' => $node );
	}

	private static function set_path( &$root, $path, $value ) {
		$node =& $root;
		$last = count( $path ) - 1;
		foreach ( $path as $index => $key ) {
			if ( $index === $last ) { $node[ $key ] = $value; break; }
			if ( ! isset( $node[ $key ] ) || ! is_array( $node[ $key ] ) ) { $node[ $key ] = array(); }
			$node =& $node[ $key ];
		}
		unset( $node );
	}

	private static function unset_path( &$root, $path ) {
		$node =& $root;
		$parents = array();
		$last = count( $path ) - 1;
		foreach ( $path as $index => $key ) {
			if ( ! is_array( $node ) || ! array_key_exists( $key, $node ) ) { unset( $node ); return; }
			if ( $index === $last ) { unset( $node[ $key ] ); break; }
			$parents[] = $key;
			$node =& $node[ $key ];
		}
		unset( $node );
	}

	private static function valid_snapshot( $state ) {
		if ( ! is_array( $state ) || ! isset( $state['version'], $state['managed'], $state['containers'], $state['seeds'], $state['option_exists'], $state['option_hash'] ) || self::VERSION !== $state['version'] || ! is_bool( $state['option_exists'] ) || ! is_string( $state['option_hash'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $state['option_hash'] ) || ! is_array( $state['managed'] ) || ! is_array( $state['containers'] ) ) { return false; }
		$want = array_keys( self::all_paths() );
		if ( $want !== array_keys( $state['managed'] ) ) { return false; }
		foreach ( $state['managed'] as $key => $entry ) {
			if ( ! is_array( $entry ) || array( 'exists', 'value' ) !== array_keys( $entry ) || ! is_bool( $entry['exists'] ) || ( $entry['exists'] && ! self::valid_existing_value( $entry['value'] ) ) || ( ! $entry['exists'] && null !== $entry['value'] ) ) { return false; }
		}
		$containers = array_merge( self::RESPONSIVE, self::EXTRAS );
		if ( array_keys( $state['containers'] ) !== $containers ) { return false; }
		foreach ( $state['containers'] as $exists ) { if ( ! is_bool( $exists ) ) { return false; } }
		return is_array( $state['seeds'] ) && ! array_diff( array_keys( $state['seeds'] ), $containers ) && array() === array_filter( $state['seeds'], static function ( $seed ) { return ! is_array( $seed ); } );
	}

	private static function all_paths() {
		$paths = self::direct_paths();
		foreach ( self::RESPONSIVE as $field ) {
			foreach ( self::responsive_keys() as $part ) { $paths[ $field . '.' . $part ] = array( $field, $part ); }
		}
		return $paths;
	}

	private static function settings_view( $state ) {
		$out = array();
		foreach ( self::FONTS as $field ) { $out[ $field ] = self::managed_value( $state, $field ); }
		foreach ( self::WEIGHTS as $field ) { $out[ $field ] = self::managed_value( $state, $field ); }
		foreach ( self::RESPONSIVE as $field ) {
			$value = array();
			foreach ( self::responsive_keys() as $part ) {
				$key = $field . '.' . $part;
				if ( isset( $state['managed'][ $key ] ) && $state['managed'][ $key ]['exists'] ) { $value[ $part ] = $state['managed'][ $key ]['value']; }
			}
			$out[ $field ] = (object) $value;
		}
		foreach ( array( 'body-font-extras.line-height', 'headings-font-extras.line-height' ) as $field ) {
			$value = self::managed_value( $state, $field );
			if ( null === $value ) {
				$legacy = 'body-font-extras.line-height' === $field ? 'body-line-height' : 'headings-line-height';
				$option = self::option_value();
				if ( ! is_wp_error( $option ) && $option['exists'] && array_key_exists( $legacy, $option['value'] ) && self::valid_line_height( $option['value'][ $legacy ] ) ) { $value = $option['value'][ $legacy ]; }
			}
			$out[ $field ] = $value;
		}
		foreach ( array( 'ast-site-content-layout', 'site-content-width', 'site-sidebar-layout', 'single-page-sidebar-layout', 'single-post-sidebar-layout', 'archive-post-sidebar-layout' ) as $field ) { $out[ $field ] = self::managed_value( $state, $field ); }
		return $out;
	}

	private static function managed_value( $state, $field ) {
		return isset( $state['managed'][ $field ] ) && $state['managed'][ $field ]['exists'] ? $state['managed'][ $field ]['value'] : null;
	}

	private static function refresh_astra() {
		// refresh() alone would reuse the copy of the option that Astra read earlier in this request.
		if ( property_exists( 'Astra_Theme_Options', 'astra_options' ) ) {
			$property = new ReflectionProperty( 'Astra_Theme_Options', 'astra_options' );
			if ( $property->isPublic() && $property->isStatic() ) { Astra_Theme_Options::$astra_options = null; }
		}
		try { Astra_Theme_Options::refresh(); } catch ( Throwable $error ) { return self::error( 'wpcmcp_astra_settings_refresh_failed', 'Astra settings could not refresh its in-process option cache.', 500 ); }
		return true;
	}

	private static function invalidate_css() {
		if ( function_exists( 'astra_clear_all_assets_cache' ) ) {
			try { astra_clear_all_assets_cache(); } catch ( Throwable $error ) { return self::error( 'wpcmcp_astra_settings_css_invalidation_failed', 'Astra could not invalidate its generated CSS cache.', 500 ); }
		}
		return true;
	}

	private static function only_keys( $input, $allowed ) {
		return is_array( $input ) && ! array_diff( array_keys( $input ), $allowed );
	}

	private static function is_list( $value ) {
		return is_array( $value ) && array() !== $value && array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	private static function error( $code, $message, $status ) {
		return new WP_Error( $code, __( $message, 'wp-control-mcp' ), array( 'status' => $status ) );
	}
}
