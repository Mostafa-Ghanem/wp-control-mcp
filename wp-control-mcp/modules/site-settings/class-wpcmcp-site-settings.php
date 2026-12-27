<?php
/** Guarded edits to the six supported WordPress site settings. */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Site_Settings {
	const RESOURCE_TYPE = 'site_settings';
	const RESOURCE_ID   = 'site';
	const VERSION       = 1;
	const OPTION_KEYS   = array( 'blogname', 'blogdescription', 'site_icon', 'show_on_front', 'page_on_front', 'page_for_posts' );
	const TEXT_LIMITS   = array( 'blogname' => 250, 'blogdescription' => 500 );

	public static function abilities() {
		$settings = self::output_settings_schema();
		return array(
			array(
				'name'          => 'site-settings-get',
				'label'         => 'Get Site Settings',
				'description'   => 'Read the supported WordPress site title, tagline, site icon, and front-page settings. The response contains only these six settings and a state hash.',
				'mode'          => 'read',
				'capability'    => 'manage_options',
				'callback'      => array( __CLASS__, 'get_settings' ),
				'input_schema'  => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'settings'   => $settings,
						'state_hash' => array( 'type' => 'string' ),
					),
					'required'             => array( 'settings', 'state_hash' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'WordPress', 'site settings', 'title', 'tagline', 'site icon', 'homepage' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'site-settings-update',
				'label'         => 'Update Site Settings',
				'description'   => 'Apply a non-empty partial patch to the supported WordPress site settings. Dry-run first, then confirm with its fresh state hash. Site icons and page references are checked against existing media and published pages.',
				'mode'          => 'write',
				'capability'    => 'manage_options',
				'callback'      => array( __CLASS__, 'update_settings' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array( 'settings' => array( 'type' => 'object', 'properties' => self::setting_properties(), 'additionalProperties' => false ) ),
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
						'changed_fields'   => array( 'type' => 'array', 'items' => array( 'type' => 'string', 'enum' => self::OPTION_KEYS ) ),
						'settings'         => $settings,
					),
					'required'             => array( 'applied', 'dry_run', 'state_hash', 'checkpoint_id', 'audit_request_id', 'changed_fields', 'settings' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'WordPress', 'site settings', 'title', 'tagline', 'site icon', 'homepage', 'update' ),
				'idempotent'    => true,
			),
		);
	}

	/* The write limits do not apply to what another tool already stored. */
	private static function output_settings_schema() {
		$properties = self::setting_properties();
		foreach ( array_keys( self::TEXT_LIMITS ) as $key ) { unset( $properties[ $key ]['maxLength'] ); }
		return array(
			'type'                 => 'object',
			'properties'           => $properties,
			'required'             => self::OPTION_KEYS,
			'additionalProperties' => false,
		);
	}

	private static function setting_properties() {
		return array(
			'blogname'       => array( 'type' => 'string', 'maxLength' => self::TEXT_LIMITS['blogname'] ),
			'blogdescription' => array( 'type' => 'string', 'maxLength' => self::TEXT_LIMITS['blogdescription'] ),
			'site_icon'      => array( 'type' => 'integer', 'minimum' => 0 ),
			'show_on_front'  => array( 'type' => 'string', 'enum' => array( 'posts', 'page' ) ),
			'page_on_front'  => array( 'type' => 'integer', 'minimum' => 0 ),
			'page_for_posts' => array( 'type' => 'integer', 'minimum' => 0 ),
		);
	}

	public static function boot() {
		add_filter( 'wpcmcp_checkpoint_restorers', array( __CLASS__, 'register_restorer' ) );
		add_filter( 'wpcmcp_guardrail_resource_targets', array( __CLASS__, 'guardrail_resource_targets' ), 10, 3 );
		add_filter( 'wpcmcp_guardrail_targets', array( __CLASS__, 'guardrail_targets' ) );
	}

	public static function guardrail_targets( $targets ) {
		$targets = is_array( $targets ) ? $targets : array();
		$targets['grenada-wp-control/site-settings-update'] = static function ( $input ) {
			$settings = isset( $input['settings'] ) && is_array( $input['settings'] ) ? $input['settings'] : array();
			$targets  = apply_filters( 'wpcmcp_guardrail_resource_targets', null, self::RESOURCE_TYPE, self::RESOURCE_ID );
			if ( ! is_array( $targets ) ) {
				return null;
			}
			foreach ( array( 'page_on_front', 'page_for_posts' ) as $key ) {
				if ( isset( $settings[ $key ] ) && is_int( $settings[ $key ] ) && $settings[ $key ] > 0 ) {
					$targets['posts'][] = $settings[ $key ];
				}
			}
			$targets['posts'] = array_values( array_unique( isset( $targets['posts'] ) ? $targets['posts'] : array() ) );
			return $targets;
		};
		return $targets;
	}

	public static function guardrail_resource_targets( $targets, $resource_type, $resource_id ) {
		if ( self::RESOURCE_TYPE !== $resource_type ) {
			return $targets;
		}
		if ( self::RESOURCE_ID !== (string) $resource_id ) {
			return null;
		}
		$types = function_exists( 'get_post_types' ) ? get_post_types( array( 'public' => true ), 'names' ) : array();
		$types = is_array( $types ) ? array_values( array_filter( $types, 'is_string' ) ) : array();
		$posts = array();
		foreach ( array( get_option( 'page_on_front', 0 ), get_option( 'page_for_posts', 0 ) ) as $id ) {
			$id = self::stored_integer( $id );
			if ( $id > 0 ) {
				$posts[] = $id;
			}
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
		if ( ! is_array( $input ) || ! self::only_keys( $input, array() ) || ! current_user_can( 'manage_options' ) ) {
			return self::error( 'wpcmcp_site_settings_forbidden', 'You cannot manage WordPress site settings.', 403 );
		}
		$state = self::read_state();
		if ( is_wp_error( $state ) ) {
			return $state;
		}
		return array( 'settings' => $state['values'], 'state_hash' => WPCMCP_Guard::state_hash( $state ) );
	}

	public static function update_settings( $input = array() ) {
		$allowed = array( 'settings', 'confirm', 'dry_run', 'expected_state_hash' );
		if ( ! is_array( $input ) || ! self::only_keys( $input, $allowed ) || ! isset( $input['settings'] ) || ! is_array( $input['settings'] ) || self::is_list( $input['settings'] ) || ! $input['settings'] ) {
			return self::error( 'wpcmcp_site_settings_input_invalid', 'The WordPress site settings patch is invalid.', 400 );
		}
		foreach ( array( 'confirm', 'dry_run' ) as $flag ) {
			if ( array_key_exists( $flag, $input ) && ! is_bool( $input[ $flag ] ) ) {
				return self::error( 'wpcmcp_site_settings_input_invalid', 'Write flags must be booleans.', 400 );
			}
		}
		if ( isset( $input['expected_state_hash'] ) && ( ! is_string( $input['expected_state_hash'] ) || ! preg_match( '/\A[a-f0-9]{64}\z/', $input['expected_state_hash'] ) ) ) {
			return self::error( 'wpcmcp_site_settings_input_invalid', 'The expected state hash is invalid.', 400 );
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::error( 'wpcmcp_site_settings_forbidden', 'You cannot manage WordPress site settings.', 403 );
		}
		$before = self::read_state();
		if ( is_wp_error( $before ) ) {
			return $before;
		}
		$validated = self::validate_patch( $input['settings'], $before['values'] );
		if ( is_wp_error( $validated ) ) {
			return $validated;
		}
		$spec = array(
			'ability'       => 'site-settings-update',
			'operation'     => 'update',
			'resource_type' => self::RESOURCE_TYPE,
			'resource_id'   => self::RESOURCE_ID,
			'input'         => $input,
			'read'          => static function () { return self::read_state(); },
			'apply'         => static function ( $state ) use ( $validated ) { return self::apply_patch( $state, $validated ); },
			'verify'        => static function ( $after, $state ) use ( $validated ) { return self::verify_patch( $after, $state, $validated ); },
			'restore'       => static function ( $state ) { return self::restore_state( self::RESOURCE_ID, $state, true ); },
			'same'          => array( __CLASS__, 'same_state' ),
		);
		$result = WPCMCP_Guard::run_write( $spec );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		return array(
			'applied'          => (bool) $result['applied'],
			'dry_run'          => (bool) $result['dry_run'],
			'state_hash'       => $result['state_hash'],
			'checkpoint_id'    => (int) $result['checkpoint_id'],
			'audit_request_id' => (string) $result['audit_request_id'],
			'changed_fields'   => array_values( $validated['changed_fields'] ),
			'settings'         => $result['after']['values'],
		);
	}

	private static function validate_patch( $patch, $current ) {
		if ( count( $patch ) > count( self::OPTION_KEYS ) || ! self::only_keys( $patch, self::OPTION_KEYS ) ) {
			return self::error( 'wpcmcp_site_settings_field_invalid', 'The patch contains an unsupported site setting.', 400 );
		}
		$target = $current;
		foreach ( $patch as $key => $value ) {
			if ( isset( self::TEXT_LIMITS[ $key ] ) ) {
				if ( ! self::valid_plain_text( $value, self::TEXT_LIMITS[ $key ], 'blogname' !== $key ) ) {
					return self::error( 'wpcmcp_site_settings_field_invalid', 'A site title or tagline must be bounded plain text.', 400 );
				}
				// Compare with what WordPress will store: it sanitizes and escapes these two options.
				$value = self::plain_text( function_exists( 'sanitize_option' ) ? sanitize_option( $key, $value ) : $value );
				if ( 'blogname' === $key && '' === trim( $value ) ) {
					return self::error( 'wpcmcp_site_settings_field_invalid', 'The site title cannot be empty.', 400 );
				}
				$patch[ $key ] = $value;
			} elseif ( 'site_icon' === $key ) {
				if ( ! is_int( $value ) || $value < 0 || ( $value > 0 && ! self::valid_image_attachment( $value ) ) ) {
					return self::error( 'wpcmcp_site_settings_icon_invalid', 'site_icon must be zero or an existing, non-trashed image attachment.', 400 );
				}
			} elseif ( 'show_on_front' === $key ) {
				if ( ! is_string( $value ) || ! in_array( $value, array( 'posts', 'page' ), true ) ) {
					return self::error( 'wpcmcp_site_settings_field_invalid', 'show_on_front must be posts or page.', 400 );
				}
			} elseif ( in_array( $key, array( 'page_on_front', 'page_for_posts' ), true ) ) {
				if ( ! is_int( $value ) || $value < 0 || ( $value > 0 && ! self::valid_published_page( $value ) ) ) {
					return self::error( 'wpcmcp_site_settings_page_invalid', 'Page settings must be zero or a published page ID.', 400 );
				}
			}
			$target[ $key ] = $value;
		}
		$reading_fields = array_intersect( array_keys( $patch ), array( 'show_on_front', 'page_on_front', 'page_for_posts' ) );
		if ( $reading_fields && ! self::valid_reading_config( $target, true ) ) {
			return self::error( 'wpcmcp_site_settings_reading_config_invalid', 'The effective front-page and posts-page settings must refer to distinct published pages, with a homepage selected for static mode.', 400 );
		}
		$changed = array();
		foreach ( $patch as $key => $value ) {
			if ( $current[ $key ] !== $value ) {
				$changed[] = $key;
			}
		}
		return array( 'values' => $target, 'patch' => $patch, 'changed_fields' => $changed );
	}

	private static function apply_patch( $before, $validated ) {
		$current = self::read_state();
		if ( is_wp_error( $current ) || ! self::same_state( $current, $before ) ) {
			return self::error( 'wpcmcp_site_settings_conflict', 'WordPress site settings changed before the write began.', 409 );
		}
		$patch = $validated['patch'];
		if ( ! $validated['changed_fields'] ) {
			return true;
		}
		return self::persist_values( $current, $validated['values'], array_keys( $patch ) );
	}

	private static function verify_patch( $after, $before, $validated ) {
		if ( ! is_array( $after ) || ! isset( $after['values'] ) || ! is_array( $after['values'] ) ) {
			return false;
		}
		foreach ( $validated['patch'] as $key => $value ) {
			if ( ! array_key_exists( $key, $after['values'] ) || $after['values'][ $key ] !== $value ) {
				return false;
			}
		}
		return true;
	}

	private static function persist_values( $current, $target_values, $requested_keys ) {
		$reading_changed = (bool) array_intersect( $requested_keys, array( 'show_on_front', 'page_on_front', 'page_for_posts' ) );
		$current_mode    = $current['values']['show_on_front'];
		$target_mode     = $target_values['show_on_front'];
		$references_changed = $current['values']['page_on_front'] !== $target_values['page_on_front'] || $current['values']['page_for_posts'] !== $target_values['page_for_posts'];
		$temporary_posts_mode = $reading_changed && 'page' === $current_mode && ( 'posts' === $target_mode || $references_changed );
		if ( $temporary_posts_mode ) {
			$r = self::write_option_value( 'show_on_front', 'posts' );
			if ( is_wp_error( $r ) ) { return $r; }
		}
		foreach ( array( 'blogname', 'blogdescription', 'site_icon' ) as $key ) {
			if ( in_array( $key, $requested_keys, true ) && $current['values'][ $key ] !== $target_values[ $key ] ) {
				$r = self::write_option_value( $key, $target_values[ $key ] );
				if ( is_wp_error( $r ) ) { return $r; }
			}
		}
		if ( $reading_changed ) {
			foreach ( array( 'page_on_front', 'page_for_posts' ) as $key ) {
				if ( in_array( $key, $requested_keys, true ) && $current['values'][ $key ] !== $target_values[ $key ] ) {
					$r = self::write_option_value( $key, $target_values[ $key ] );
					if ( is_wp_error( $r ) ) { return $r; }
				}
			}
			if ( ( $temporary_posts_mode || in_array( 'show_on_front', $requested_keys, true ) ) && $current_mode !== $target_mode ) {
				$r = self::write_option_value( 'show_on_front', $target_mode );
				if ( is_wp_error( $r ) ) { return $r; }
			}
		}
		return true;
	}

	private static function write_option_value( $key, $value ) {
		update_option( $key, $value );
		do_action( 'wpcmcp_site_settings_option_updated', $key );
		$state = self::read_state();
		if ( is_wp_error( $state ) || $state['values'][ $key ] !== $value ) {
			return self::error( 'wpcmcp_site_settings_write_failed', 'A WordPress site setting did not persist.', 500 );
		}
		return true;
	}

	/**
	 * $undo: the automatic undo of a failed write. It returns to the state of a moment ago, stale references included.
	 * A manual restore does not bring back a page or icon that is gone, but one that is stale already does not block it.
	 */
	private static function restore_state( $site, $state, $undo = false ) {
		if ( ! current_user_can( 'manage_options' ) || self::RESOURCE_ID !== $site || ! self::valid_snapshot( $state ) ) {
			return self::error( 'wpcmcp_site_settings_restore_unsafe', 'This site settings checkpoint cannot be restored safely.', 409 );
		}
		$target_values = self::values_from_options( $state['options'] );
		$current = self::read_state();
		if ( is_wp_error( $current ) ) {
			return $current;
		}
		if ( ! self::valid_restored_values( $target_values, $undo ? $target_values : $current['values'] ) ) {
			return self::error( 'wpcmcp_site_settings_restore_unsafe', 'A saved page or icon is no longer safe to restore.', 409 );
		}
		if ( self::same_state( $current, $state ) ) {
			return true;
		}
		$keys = array();
		foreach ( self::OPTION_KEYS as $key ) { $keys[] = $key; }
		return self::persist_snapshot( $current, $state, $target_values, $keys );
	}

	private static function persist_snapshot( $current, $snapshot, $target_values, $requested_keys ) {
		$current_mode = $current['values']['show_on_front'];
		$target_mode  = $target_values['show_on_front'];
		$refs_changed = $current['values']['page_on_front'] !== $target_values['page_on_front'] || $current['values']['page_for_posts'] !== $target_values['page_for_posts'];
		$temporary_posts_mode = 'page' === $current_mode && ( 'posts' === $target_mode || $refs_changed );
		if ( $temporary_posts_mode ) {
			$r = self::write_option_value( 'show_on_front', 'posts' );
			if ( is_wp_error( $r ) ) { return $r; }
		}
		foreach ( array( 'blogname', 'blogdescription', 'site_icon' ) as $key ) {
			$r = self::write_snapshot_option( $key, $snapshot['options'][ $key ] );
			if ( is_wp_error( $r ) ) { return $r; }
		}
		foreach ( array( 'page_on_front', 'page_for_posts' ) as $key ) {
			$r = self::write_snapshot_option( $key, $snapshot['options'][ $key ] );
			if ( is_wp_error( $r ) ) { return $r; }
		}
		$r = self::write_snapshot_option( 'show_on_front', $snapshot['options']['show_on_front'] );
		if ( is_wp_error( $r ) ) { return $r; }
		$after = self::read_state();
		return ! is_wp_error( $after ) && self::same_state( $after, $snapshot ) ? true : self::error( 'wpcmcp_site_settings_restore_failed', 'WordPress site settings could not be restored exactly.', 500 );
	}

	private static function write_snapshot_option( $key, $stored ) {
		if ( $stored['exists'] ) {
			update_option( $key, $stored['value'] );
		} else {
			delete_option( $key );
		}
		$state = self::read_state();
		if ( is_wp_error( $state ) || ! self::same_entry( $key, $state['options'][ $key ], $stored ) ) {
			return self::error( 'wpcmcp_site_settings_restore_failed', 'WordPress site settings could not be restored exactly.', 500 );
		}
		return true;
	}

	private static function checkpoint_read( $site ) {
		if ( self::RESOURCE_ID !== $site || ! current_user_can( 'manage_options' ) ) {
			return self::error( 'wpcmcp_site_settings_forbidden', 'You cannot restore WordPress site settings.', 403 );
		}
		return self::read_state();
	}

	private static function checkpoint_restore( $site, $state ) {
		return self::restore_state( $site, $state );
	}

	public static function same_state( $now, $state ) {
		if ( ! self::valid_snapshot( $now ) || ! self::valid_snapshot( $state ) ) { return false; }
		foreach ( self::OPTION_KEYS as $key ) {
			if ( ! self::same_entry( $key, $now['options'][ $key ], $state['options'][ $key ] ) ) { return false; }
		}
		return true;
	}

	/* Same presence and same meaning: WordPress may store '10' as 10 and & as &amp;. */
	private static function same_entry( $key, $a, $b ) {
		return $a['exists'] === $b['exists'] && ( $a['value'] === $b['value'] || ( $a['exists'] && self::effective_value( $key, $a['value'] ) === self::effective_value( $key, $b['value'] ) ) );
	}

	private static function effective_value( $key, $value ) {
		if ( in_array( $key, array( 'site_icon', 'page_on_front', 'page_for_posts' ), true ) ) { return self::stored_integer( $value ); }
		return isset( self::TEXT_LIMITS[ $key ] ) && is_string( $value ) ? self::plain_text( $value ) : $value;
	}

	private static function plain_text( $value ) {
		return wp_specialchars_decode( (string) $value, ENT_QUOTES );
	}

	private static function public_state( $state ) {
		if ( ! self::valid_snapshot( $state ) ) {
			return array( 'state_hash' => WPCMCP_Guard::state_hash( is_array( $state ) ? $state : array() ) );
		}
		return array( 'state_hash' => WPCMCP_Guard::state_hash( $state ), 'managed_fields' => self::OPTION_KEYS );
	}

	private static function read_state() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return self::error( 'wpcmcp_site_settings_forbidden', 'You cannot manage WordPress site settings.', 403 );
		}
		$options = array();
		$values  = array();
		$defaults = array( 'blogname' => '', 'blogdescription' => '', 'site_icon' => 0, 'show_on_front' => 'posts', 'page_on_front' => 0, 'page_for_posts' => 0 );
		foreach ( self::OPTION_KEYS as $key ) {
			$missing = new stdClass();
			$value   = get_option( $key, $missing );
			$exists  = $missing !== $value;
			$options[ $key ] = array( 'exists' => $exists, 'value' => $exists ? $value : null );
			$effective = self::effective_value( $key, $exists ? $value : $defaults[ $key ] );
			if ( in_array( $key, array( 'site_icon', 'page_on_front', 'page_for_posts' ), true ) ) {
				if ( $effective < 0 ) { return self::error( 'wpcmcp_site_settings_store_corrupt', 'A WordPress page or icon setting is invalid.', 500 ); }
			} elseif ( 'show_on_front' === $key ) {
				if ( ! is_string( $effective ) || ! in_array( $effective, array( 'posts', 'page' ), true ) ) { return self::error( 'wpcmcp_site_settings_store_corrupt', 'The WordPress front-page mode is invalid.', 500 ); }
			} elseif ( ! is_string( $effective ) ) {
				return self::error( 'wpcmcp_site_settings_store_corrupt', 'A WordPress title setting is invalid.', 500 );
			}
			$values[ $key ] = $effective;
		}
		return array( 'version' => self::VERSION, 'options' => $options, 'values' => $values );
	}

	private static function valid_snapshot( $state ) {
		if ( ! is_array( $state ) || ! isset( $state['version'], $state['options'] ) || self::VERSION !== $state['version'] || ! is_array( $state['options'] ) || self::OPTION_KEYS !== array_keys( $state['options'] ) ) {
			return false;
		}
		foreach ( self::OPTION_KEYS as $key ) {
			$entry = $state['options'][ $key ];
			if ( ! is_array( $entry ) || array( 'exists', 'value' ) !== array_keys( $entry ) || ! is_bool( $entry['exists'] ) || ( $entry['exists'] && ! is_scalar( $entry['value'] ) ) || ( ! $entry['exists'] && null !== $entry['value'] ) ) {
				return false;
			}
		}
		return true;
	}

	private static function values_from_options( $options ) {
		$defaults = array( 'blogname' => '', 'blogdescription' => '', 'site_icon' => 0, 'show_on_front' => 'posts', 'page_on_front' => 0, 'page_for_posts' => 0 );
		$values = array();
		foreach ( self::OPTION_KEYS as $key ) {
			$value = $options[ $key ]['exists'] ? $options[ $key ]['value'] : $defaults[ $key ];
			$values[ $key ] = self::effective_value( $key, $value );
		}
		return $values;
	}

	/* References that are equal in $current change nothing, so they are not checked. */
	private static function valid_restored_values( $values, $current ) {
		if ( ! is_array( $values ) || ! isset( $values['show_on_front'] ) || ! in_array( $values['show_on_front'], array( 'posts', 'page' ), true ) || ! isset( $values['blogname'], $values['blogdescription'] ) || ! is_string( $values['blogname'] ) || ! is_string( $values['blogdescription'] ) ) { return false; }
		$icon_id = $values['site_icon'];
		if ( $icon_id < 0 || ( $icon_id > 0 && $icon_id !== $current['site_icon'] && ! self::valid_image_attachment( $icon_id ) ) ) { return false; }
		foreach ( array( 'show_on_front', 'page_on_front', 'page_for_posts' ) as $key ) {
			if ( $values[ $key ] !== $current[ $key ] ) { return self::valid_reading_config( $values, true ); }
		}
		return true;
	}

	private static function valid_reading_config( $values, $check_pages ) {
		if ( ! isset( $values['show_on_front'], $values['page_on_front'], $values['page_for_posts'] ) || ! in_array( $values['show_on_front'], array( 'posts', 'page' ), true ) ) { return false; }
		$front = self::stored_integer( $values['page_on_front'] );
		$posts = self::stored_integer( $values['page_for_posts'] );
		if ( $front < 0 || $posts < 0 || ( $front > 0 && $front === $posts ) ) { return false; }
		if ( 'page' === $values['show_on_front'] && ( 0 === $front || ( $check_pages && ! self::valid_published_page( $front ) ) ) ) { return false; }
		if ( $check_pages && $front > 0 && ! self::valid_published_page( $front ) ) { return false; }
		if ( $check_pages && $posts > 0 && ! self::valid_published_page( $posts ) ) { return false; }
		return true;
	}

	private static function valid_published_page( $id ) {
		$post = function_exists( 'get_post' ) ? get_post( $id ) : null;
		return $post && 'page' === $post->post_type && 'publish' === $post->post_status;
	}

	private static function valid_image_attachment( $id ) {
		$post = function_exists( 'get_post' ) ? get_post( $id ) : null;
		if ( ! $post || 'attachment' !== $post->post_type || 'trash' === $post->post_status || ! function_exists( 'wp_attachment_is_image' ) || ! wp_attachment_is_image( $id ) ) {
			return false;
		}
		if ( function_exists( 'get_post_mime_type' ) ) {
			$mime = get_post_mime_type( $post );
			return is_string( $mime ) && 0 === strpos( $mime, 'image/' );
		}
		return true;
	}

	private static function valid_plain_text( $value, $max_characters, $allow_empty ) {
		if ( ! is_string( $value ) || 1 !== preg_match( '//u', $value ) || preg_match_all( '/./us', $value ) > $max_characters || preg_match( '/[\x00-\x1F\x7F<>]/u', $value ) ) {
			return false;
		}
		return $allow_empty || '' !== trim( $value );
	}

	private static function stored_integer( $value ) {
		if ( is_int( $value ) ) { return $value; }
		if ( '' === $value ) { return 0; }
		if ( is_string( $value ) && preg_match( '/\A[0-9]+\z/', $value ) ) { return (int) $value; }
		return -1;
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
