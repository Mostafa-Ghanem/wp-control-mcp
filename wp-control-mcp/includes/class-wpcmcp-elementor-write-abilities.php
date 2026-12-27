<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Elementor_Write_Abilities {
	private static $blocked_key_pattern = '/(^|[_-])(password|passwd|secret|token|api[_-]?key|authorization|access[_-]?key|private[_-]?key|client[_-]?secret|custom[_-]?css|shortcode|script|php|code)([_-]|$)/i';

	public static function update_widget( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$page  = WPCMCP_Elementor_Support::load_elementor_page( $input );
		if ( is_wp_error( $page ) ) { return $page; }

		if ( empty( $input['expected_modified_gmt'] ) ) {
			return new WP_Error( 'wpcmcp_elementor_version_required', __( 'expected_modified_gmt from a fresh read is required.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		$conflict = WPCMCP_Page_Support::check_modified_conflict( $page, $input );
		if ( is_wp_error( $conflict ) ) { return $conflict; }
		if ( 'publish' === $page->post_status && empty( $input['confirm_live'] ) ) {
			return new WP_Error( 'wpcmcp_elementor_live_confirmation_required', __( 'Updating Elementor on a published page requires confirm_live=true.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		$widget_id = isset( $input['widget_id'] ) ? trim( (string) $input['widget_id'] ) : '';
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,80}$/', $widget_id ) ) {
			return new WP_Error( 'wpcmcp_elementor_widget_id_invalid', __( 'A valid Elementor widget ID is required.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		$patch = isset( $input['settings_patch'] ) ? self::sanitize_patch( $input['settings_patch'] ) : new WP_Error( 'wpcmcp_elementor_patch_required', __( 'settings_patch is required.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		if ( is_wp_error( $patch ) ) { return $patch; }
		if ( empty( $patch ) ) {
			return new WP_Error( 'wpcmcp_elementor_patch_empty', __( 'settings_patch must contain at least one setting.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		$document = self::get_document( $page->ID );
		if ( is_wp_error( $document ) ) { return $document; }
		// Elementor's MCP keeps edits to a published page in an autosave. Publishing it later would overwrite this update, so refuse until it is resolved.
		if ( ( method_exists( $document, 'get_newer_autosave' ) && $document->get_newer_autosave() ) || self::has_newer_autosave( $page ) ) {
			return new WP_Error( 'wpcmcp_elementor_staged_changes', __( 'This page has unpublished staged changes in an autosave, possibly from another user. Publish or discard them in Elementor first, then read the page again.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}

		$raw = WPCMCP_Elementor_Support::get_raw_data( $page->ID );
		if ( is_wp_error( $raw ) ) { return $raw; }
		$current_settings = self::find_widget_settings( $raw, $widget_id );
		if ( is_wp_error( $current_settings ) ) { return $current_settings; }
		$widget_type = self::find_widget_type( $raw, $widget_id );
		foreach ( array_keys( $patch ) as $patch_key ) {
			if ( ! array_key_exists( $patch_key, $current_settings ) ) {
				return new WP_Error( 'wpcmcp_elementor_setting_not_present', sprintf( __( 'The setting key "%s" is not present on this widget; the safe-write slice only patches existing top-level settings.', 'wp-control-mcp' ), sanitize_text_field( (string) $patch_key ) ), array( 'status' => 400 ) );
			}
		}
		if ( 'form' === $widget_type ) {
			$recipient_confirmation = self::confirm_form_recipient_changes( $current_settings, self::merge_patch( $current_settings, $patch ), $input );
			if ( is_wp_error( $recipient_confirmation ) ) { return $recipient_confirmation; }
		}
		$plan = self::build_widget_patch( $raw, $widget_id, $patch );
		if ( is_wp_error( $plan ) ) { return $plan; }

		if ( ! empty( $input['dry_run'] ) ) {
			return array(
				'page'             => WPCMCP_Elementor_Support::page_meta( $page ),
				'widget_id'        => $widget_id,
				'updated_keys'     => array_values( array_keys( $patch ) ),
				'checkpoint_id'    => 0,
				'audit_request_id' => '',
				'applied'          => false,
				'verification'     => 'validated',
				'css_regenerated'  => false,
			);
		}

		$checkpoint_id = WPCMCP_Elementor_Checkpoint::create( $page, $raw, 'elementor-update-widget' );
		if ( is_wp_error( $checkpoint_id ) ) { return $checkpoint_id; }

		$before = array( 'widget_id' => $widget_id, 'settings' => $plan['before_settings'] );
		$save   = self::save_elements( $page->ID, $plan['elements'] );
		if ( is_wp_error( $save ) ) {
			$rollback = WPCMCP_Elementor_Checkpoint::restore( $checkpoint_id );
			WPCMCP_Audit::log( 'elementor-update-widget', 'update', 'page', $page->ID, $before, array(), 'failed', $save->get_error_code(), $checkpoint_id );
			return self::with_rollback_data( $save, $checkpoint_id, $rollback );
		}

		$verify = self::verify_widget_patch( $page->ID, $widget_id, $patch );
		if ( is_wp_error( $verify ) ) {
			$rollback = WPCMCP_Elementor_Checkpoint::restore( $checkpoint_id );
			WPCMCP_Audit::log( 'elementor-update-widget', 'update', 'page', $page->ID, $before, array(), 'rolled_back', $verify->get_error_code(), $checkpoint_id );
			return self::with_rollback_data( $verify, $checkpoint_id, $rollback );
		}

		$css = self::regenerate_page_css( $page->ID );
		if ( is_wp_error( $css ) ) {
			$rollback = WPCMCP_Elementor_Checkpoint::restore( $checkpoint_id );
			WPCMCP_Audit::log( 'elementor-update-widget', 'update', 'page', $page->ID, $before, array(), 'rolled_back', $css->get_error_code(), $checkpoint_id );
			return self::with_rollback_data( $css, $checkpoint_id, $rollback );
		}

		$after_page = get_post( $page->ID );
		$request_id = WPCMCP_Audit::log(
			'elementor-update-widget',
			'update',
			'page',
			$page->ID,
			$before,
			array( 'widget_id' => $widget_id, 'settings' => $verify ),
			'success',
			'',
			$checkpoint_id
		);

		return array(
			'page'             => WPCMCP_Elementor_Support::page_meta( $after_page ),
			'widget_id'        => $widget_id,
			'updated_keys'     => array_values( array_keys( $patch ) ),
			'checkpoint_id'    => (int) $checkpoint_id,
			'audit_request_id' => $request_id,
			'applied'          => true,
			'verification'     => 'verified',
			'css_regenerated'  => true,
		);
	}

	public static function regenerate_css( $input = array() ) {
		$page = WPCMCP_Elementor_Support::load_elementor_page( $input );
		if ( is_wp_error( $page ) ) { return $page; }
		$result = self::regenerate_page_css( $page->ID );
		if ( is_wp_error( $result ) ) { return $result; }
		$request_id = WPCMCP_Audit::log( 'elementor-regenerate-css', 'maintenance', 'page', $page->ID, array(), array( 'css_regenerated' => true ), 'success' );
		return array( 'page' => WPCMCP_Elementor_Support::page_meta( get_post( $page->ID ) ), 'css_regenerated' => true, 'cache_cleared' => false, 'audit_request_id' => $request_id );
	}

	public static function clear_cache( $input = array() ) {
		$page = WPCMCP_Elementor_Support::load_elementor_page( $input );
		if ( is_wp_error( $page ) ) { return $page; }
		$result = self::clear_page_cache( $page->ID );
		if ( is_wp_error( $result ) ) { return $result; }
		$request_id = WPCMCP_Audit::log( 'elementor-clear-cache', 'maintenance', 'page', $page->ID, array(), array( 'cache_cleared' => true ), 'success' );
		return array( 'page' => WPCMCP_Elementor_Support::page_meta( get_post( $page->ID ) ), 'css_regenerated' => false, 'cache_cleared' => true, 'audit_request_id' => $request_id );
	}

	// Elementor's get_newer_autosave() looks only at the current user. WordPress keeps one autosave per author, so check them all.
	private static function has_newer_autosave( $page ) {
		$autosaves = wp_get_post_revisions( $page->ID, array( 'name' => $page->ID . '-autosave-v1', 'check_enabled' => false ) );
		foreach ( $autosaves as $autosave ) {
			if ( strcmp( (string) $autosave->post_modified_gmt, (string) $page->post_modified_gmt ) > 0 ) { return true; }
		}
		return false;
	}

	private static function save_elements( $page_id, $elements ) {
		$document = self::get_document( $page_id );
		if ( is_wp_error( $document ) ) { return $document; }
		try {
			$saved = $document->save( array( 'elements' => $elements ) );
		} catch ( Throwable $error ) {
			return new WP_Error( 'wpcmcp_elementor_save_failed', $error->getMessage(), array( 'status' => 500 ) );
		}
		if ( ! $saved ) {
			return new WP_Error( 'wpcmcp_elementor_save_failed', __( 'Elementor did not confirm the document save.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		return true;
	}

	private static function get_document( $page_id ) {
		if ( ! class_exists( '\\Elementor\\Plugin' ) || ! isset( \Elementor\Plugin::$instance->documents ) ) {
			return new WP_Error( 'wpcmcp_elementor_unavailable', __( 'Elementor runtime is unavailable.', 'wp-control-mcp' ), array( 'status' => 503 ) );
		}
		$document = \Elementor\Plugin::$instance->documents->get( $page_id );
		if ( ! $document || ! $document->is_editable_by_current_user() ) {
			return new WP_Error( 'wpcmcp_elementor_document_forbidden', __( 'The Elementor document is unavailable or not editable by the current user.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		return $document;
	}

	private static function regenerate_page_css( $page_id ) {
		if ( ! class_exists( '\\Elementor\\Core\\Files\\CSS\\Post' ) ) {
			return new WP_Error( 'wpcmcp_elementor_css_unavailable', __( 'Elementor CSS generator is unavailable.', 'wp-control-mcp' ), array( 'status' => 503 ) );
		}
		try {
			$css_file = \Elementor\Core\Files\CSS\Post::create( $page_id );
			$css_file->update();
		} catch ( Throwable $error ) {
			return new WP_Error( 'wpcmcp_elementor_css_failed', $error->getMessage(), array( 'status' => 500 ) );
		}
		return true;
	}

	private static function clear_page_cache( $page_id ) {
		if ( class_exists( '\\Elementor\\Core\\Files\\CSS\\Post' ) ) {
			try {
				\Elementor\Core\Files\CSS\Post::create( $page_id )->delete();
			} catch ( Throwable $error ) {
				return new WP_Error( 'wpcmcp_elementor_cache_failed', $error->getMessage(), array( 'status' => 500 ) );
			}
		}
		delete_post_meta( $page_id, '_elementor_element_cache' );
		clean_post_cache( $page_id );
		return true;
	}

	private static function build_widget_patch( $elements, $widget_id, $patch ) {
		$matches = 0;
		$before  = array();
		$after   = array();
		self::walk_and_patch( $elements, $widget_id, $patch, $matches, $before, $after );
		if ( 0 === $matches ) {
			return new WP_Error( 'wpcmcp_elementor_widget_not_found', __( 'The requested Elementor widget ID was not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( 1 !== $matches ) {
			return new WP_Error( 'wpcmcp_elementor_widget_not_unique', __( 'The requested Elementor widget ID is not unique.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}
		return array( 'elements' => $elements, 'before_settings' => $before, 'after_settings' => $after );
	}

	private static function walk_and_patch( &$nodes, $widget_id, $patch, &$matches, &$before, &$after ) {
		foreach ( $nodes as &$node ) {
			if ( ! is_array( $node ) ) { continue; }
			if ( isset( $node['id'] ) && (string) $node['id'] === $widget_id ) {
				$is_widget = ! empty( $node['widgetType'] ) || ( isset( $node['elType'] ) && ( 'widget' === $node['elType'] || 0 === strpos( (string) $node['elType'], 'e-' ) ) );
				if ( ! $is_widget ) {
					$matches = -100;
					return;
				}
				$matches++;
				$before           = isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : array();
				$node['settings'] = self::merge_patch( $before, $patch );
				$after            = $node['settings'];
			}
			if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				self::walk_and_patch( $node['elements'], $widget_id, $patch, $matches, $before, $after );
			}
		}
		unset( $node );
		if ( -100 === $matches ) {
			$matches = 0;
		}
	}

	private static function verify_widget_patch( $page_id, $widget_id, $patch ) {
		$raw = WPCMCP_Elementor_Support::get_raw_data( $page_id );
		if ( is_wp_error( $raw ) ) { return $raw; }
		$settings = self::find_widget_settings( $raw, $widget_id );
		if ( is_wp_error( $settings ) ) { return $settings; }
		if ( ! self::patch_matches( $settings, $patch ) ) {
			return new WP_Error( 'wpcmcp_elementor_verification_failed', __( 'The saved Elementor widget does not match the requested patch.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		return $settings;
	}

	private static function find_widget_settings( $nodes, $widget_id ) {
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) { continue; }
			if ( isset( $node['id'] ) && (string) $node['id'] === $widget_id ) {
				return isset( $node['settings'] ) && is_array( $node['settings'] ) ? $node['settings'] : array();
			}
			if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				$found = self::find_widget_settings( $node['elements'], $widget_id );
				if ( ! is_wp_error( $found ) ) { return $found; }
			}
		}
		return new WP_Error( 'wpcmcp_elementor_widget_not_found', __( 'The requested Elementor widget ID was not found after save.', 'wp-control-mcp' ), array( 'status' => 404 ) );
	}

	private static function find_widget_type( $nodes, $widget_id ) {
		foreach ( $nodes as $node ) {
			if ( ! is_array( $node ) ) { continue; }
			if ( isset( $node['id'] ) && (string) $node['id'] === $widget_id ) {
				return isset( $node['widgetType'] ) ? sanitize_key( (string) $node['widgetType'] ) : '';
			}
			if ( isset( $node['elements'] ) && is_array( $node['elements'] ) ) {
				$found = self::find_widget_type( $node['elements'], $widget_id );
				if ( '' !== $found ) { return $found; }
			}
		}
		return '';
	}

	private static function confirm_form_recipient_changes( $before, $after, $input ) {
		$old = self::form_recipient_fields( $before );
		$new = self::form_recipient_fields( $after );
		$targets = array();
		foreach ( array_unique( array_merge( array_keys( $old ), array_keys( $new ) ) ) as $path ) {
			$from = array_key_exists( $path, $old ) ? $old[ $path ] : '';
			$to   = array_key_exists( $path, $new ) ? $new[ $path ] : '';
			if ( $from !== $to ) { $targets[] = $to; }
		}
		$targets = array_values( array_unique( $targets ) );
		if ( ! $targets ) { return true; }
		if ( 1 !== count( $targets ) || ! array_key_exists( 'confirm_recipient', $input ) || ! is_string( $input['confirm_recipient'] ) ) {
			return new WP_Error( 'wpcmcp_recipient_confirmation_required', __( 'A changed Elementor form delivery route requires confirm_recipient with its exact new destination. Confirm one distinct destination per call.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( $input['confirm_recipient'] !== $targets[0] ) {
			return new WP_Error( 'wpcmcp_recipient_confirmation_mismatch', __( 'confirm_recipient must exactly match the new Elementor form delivery destination.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		return true;
	}

	private static function form_recipient_fields( $settings, $path = '' ) {
		$fields = array();
		foreach ( is_array( $settings ) ? $settings : array() as $key => $value ) {
			if ( ! is_string( $key ) ) { continue; }
			$key_path = '' === $path ? $key : $path . '.' . $key;
			if ( self::is_form_delivery_key( $key ) ) {
				$fields[ $key_path ] = self::recipient_value( $value );
			} elseif ( is_array( $value ) || is_object( $value ) ) {
				$fields += self::form_recipient_fields( (array) $value, $key_path );
			}
		}
		return $fields;
	}

	private static function is_form_delivery_key( $key ) {
		$key = strtolower( str_replace( '-', '_', preg_replace( '/([a-z0-9])([A-Z])/', '$1_$2', (string) $key ) ) );
		return 1 === preg_match( '/(?:\A|_)(?:to|cc|bcc|reply_to|recipient|recipients|webhook|webhooks)(?:_[a-z0-9]+)*\z/', $key );
	}

	private static function recipient_value( $value ) {
		if ( is_object( $value ) ) { $value = get_object_vars( $value ); }
		if ( is_array( $value ) ) {
			$values = array();
			array_walk_recursive(
				$value,
				static function ( $item ) use ( &$values ) {
					if ( is_string( $item ) ) { $values[] = $item; }
				}
			);
			return implode( ', ', $values );
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	private static function patch_matches( $settings, $patch ) {
		foreach ( $patch as $key => $value ) {
			if ( ! array_key_exists( $key, $settings ) ) { return false; }
			if ( is_array( $value ) && self::is_assoc( $value ) ) {
				if ( ! is_array( $settings[ $key ] ) || ! self::patch_matches( $settings[ $key ], $value ) ) { return false; }
			} elseif ( $settings[ $key ] !== $value ) {
				return false;
			}
		}
		return true;
	}

	private static function merge_patch( $base, $patch ) {
		foreach ( $patch as $key => $value ) {
			if ( is_array( $value ) && self::is_assoc( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) && self::is_assoc( $base[ $key ] ) ) {
				$base[ $key ] = self::merge_patch( $base[ $key ], $value );
			} else {
				$base[ $key ] = $value;
			}
		}
		return $base;
	}

	private static function sanitize_patch( $patch ) {
		if ( ! is_array( $patch ) || ! self::is_assoc( $patch ) ) {
			return new WP_Error( 'wpcmcp_elementor_patch_invalid', __( 'settings_patch must be a JSON object.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		$encoded = wp_json_encode( $patch );
		if ( ! is_string( $encoded ) || strlen( $encoded ) > 65536 ) {
			return new WP_Error( 'wpcmcp_elementor_patch_too_large', __( 'settings_patch exceeds the 64 KB safety limit.', 'wp-control-mcp' ), array( 'status' => 413 ) );
		}
		return self::sanitize_patch_value( $patch, '', 0 );
	}

	private static function sanitize_patch_value( $value, $key, $depth ) {
		if ( $depth > 12 ) {
			return new WP_Error( 'wpcmcp_elementor_patch_too_deep', __( 'settings_patch exceeds the nesting safety limit.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( '$$type' === $key ) {
			if ( ! is_string( $value ) || ! preg_match( '/^[A-Za-z0-9-]{1,64}$/', $value ) ) {
				return new WP_Error( 'wpcmcp_elementor_atomic_type_invalid', __( 'Atomic $$type must be a short alphanumeric type identifier.', 'wp-control-mcp' ), array( 'status' => 400 ) );
			}
			return sanitize_key( $value );
		}
		if ( '' !== $key ) {
			if ( ! preg_match( '/^[A-Za-z0-9_-]{1,128}$/', $key ) || '__globals__' === $key || preg_match( self::$blocked_key_pattern, $key ) ) {
				return new WP_Error( 'wpcmcp_elementor_setting_blocked', sprintf( __( 'The Elementor setting key "%s" is blocked in the safe-write slice.', 'wp-control-mcp' ), sanitize_text_field( $key ) ), array( 'status' => 400 ) );
			}
		}
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $child_key => $child_value ) {
				$sanitized = self::sanitize_patch_value( $child_value, is_string( $child_key ) ? $child_key : '', $depth + 1 );
				if ( is_wp_error( $sanitized ) ) { return $sanitized; }
				$out[ $child_key ] = $sanitized;
			}
			return $out;
		}
		if ( is_string( $value ) ) {
			if ( preg_match( '/<\?(?:php|=)|javascript\s*:|on[a-z]+\s*=/i', $value ) ) {
				return new WP_Error( 'wpcmcp_elementor_setting_unsafe', __( 'The Elementor setting contains blocked executable markup.', 'wp-control-mcp' ), array( 'status' => 400 ) );
			}
			return wp_kses_post( $value );
		}
		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) { return $value; }
		return new WP_Error( 'wpcmcp_elementor_setting_type_invalid', __( 'The Elementor setting contains an unsupported value type.', 'wp-control-mcp' ), array( 'status' => 400 ) );
	}

	private static function is_assoc( $array ) {
		if ( array() === $array ) { return true; }
		return array_keys( $array ) !== range( 0, count( $array ) - 1 );
	}

	private static function with_rollback_data( $error, $checkpoint_id, $rollback ) {
		$data = $error->get_error_data();
		$data = is_array( $data ) ? $data : array( 'status' => 500 );
		$data['checkpoint_id']    = (int) $checkpoint_id;
		$data['rollback_success'] = ! is_wp_error( $rollback );
		return new WP_Error( $error->get_error_code(), $error->get_error_message(), $data );
	}

	public static function update_widget_input_schema() {
		return array(
			'type' => 'object',
			'properties' => array(
				'page_id'               => array( 'type' => 'integer', 'minimum' => 1 ),
				'widget_id'             => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 80 ),
				'settings_patch'        => array( 'type' => 'object', 'minProperties' => 1, 'additionalProperties' => true ),
				'expected_modified_gmt' => array( 'type' => 'string', 'minLength' => 1 ),
				'confirm_live'          => array( 'type' => 'boolean', 'default' => false ),
				'confirm_recipient'     => array( 'type' => 'string', 'description' => 'For an Elementor Pro form delivery change, the exact new destination from the patch. One distinct destination can be confirmed per call.' ),
				'dry_run'               => array( 'type' => 'boolean', 'default' => false ),
			),
			'required' => array( 'page_id', 'widget_id', 'settings_patch', 'expected_modified_gmt' ),
			'additionalProperties' => false,
		);
	}

	public static function update_widget_output_schema() {
		return array(
			'type' => 'object',
			'properties' => array(
				'page'             => array( 'type' => 'object', 'additionalProperties' => true ),
				'widget_id'        => array( 'type' => 'string' ),
				'updated_keys'     => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
				'checkpoint_id'    => array( 'type' => 'integer' ),
				'audit_request_id' => array( 'type' => 'string' ),
				'applied'          => array( 'type' => 'boolean' ),
				'verification'     => array( 'type' => 'string' ),
				'css_regenerated'  => array( 'type' => 'boolean' ),
			),
			'required' => array( 'page', 'widget_id', 'updated_keys', 'checkpoint_id', 'audit_request_id', 'applied', 'verification', 'css_regenerated' ),
			'additionalProperties' => false,
		);
	}

	public static function maintenance_output_schema() {
		return array(
			'type' => 'object',
			'properties' => array(
				'page'             => array( 'type' => 'object', 'additionalProperties' => true ),
				'css_regenerated'  => array( 'type' => 'boolean' ),
				'cache_cleared'    => array( 'type' => 'boolean' ),
				'audit_request_id' => array( 'type' => 'string' ),
			),
			'required' => array( 'page', 'css_regenerated', 'cache_cleared', 'audit_request_id' ),
			'additionalProperties' => false,
		);
	}
}
