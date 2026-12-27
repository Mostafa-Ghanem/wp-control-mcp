<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_User_Enum_Abilities {
	const NAME  = 'grenada-wp-control/security-restrict-user-enumeration';
	const AUDIT = 'security-restrict-user-enumeration';

	public static function restrict_user_enumeration( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$desired = array_key_exists( 'enabled', $input ) ? rest_sanitize_boolean( $input['enabled'] ) : true;
		$before  = WPCMCP_User_Enum_Guard::state();

		if ( isset( $input['dry_run'] ) && rest_sanitize_boolean( $input['dry_run'] ) ) {
			return self::result( $before, $before, false, 0, '' );
		}
		if ( ! isset( $input['confirm'] ) || ! rest_sanitize_boolean( $input['confirm'] ) ) {
			return new WP_Error( 'wpcmcp_confirmation_required', __( 'Changing user enumeration protection requires confirm=true.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( empty( $input['expected_modified_gmt'] ) ) {
			return new WP_Error( 'wpcmcp_version_required', __( 'expected_modified_gmt is required. Read it with dry_run=true first.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		if ( sanitize_text_field( $input['expected_modified_gmt'] ) !== $before['modified_gmt'] ) {
			return new WP_Error( 'wpcmcp_edit_conflict', __( 'The setting changed since it was read. Read it again before writing.', 'wp-control-mcp' ), array( 'status' => 409, 'current_modified_gmt' => $before['modified_gmt'] ) );
		}
		if ( $desired === $before['enabled'] ) {
			$request_id = WPCMCP_Audit::log( self::AUDIT, 'update', 'setting', WPCMCP_User_Enum_Guard::OPTION, $before, $before, 'success' );
			return self::result( $before, $before, false, 0, $request_id );
		}

		$previous      = get_option( WPCMCP_User_Enum_Guard::OPTION, null );
		$checkpoint_id = WPCMCP_Code_Checkpoint::create( 'setting', WPCMCP_User_Enum_Guard::OPTION, wp_json_encode( array( 'exists' => null !== $previous, 'value' => $previous ) ) );
		if ( is_wp_error( $checkpoint_id ) ) {
			WPCMCP_Audit::log( self::AUDIT, 'update', 'setting', WPCMCP_User_Enum_Guard::OPTION, $before, array(), 'failed', $checkpoint_id->get_error_code() );
			return $checkpoint_id;
		}

		$target = array( 'enabled' => $desired, 'modified_gmt' => self::next_modified_gmt( $before['modified_gmt'] ) );
		update_option( WPCMCP_User_Enum_Guard::OPTION, $target, true );
		$after = WPCMCP_User_Enum_Guard::state();

		if ( $after !== $target || ! WPCMCP_User_Enum_Guard::hooks_active() ) {
			$rolled_back = self::rollback( $checkpoint_id, $before );
			WPCMCP_Audit::log( self::AUDIT, 'update', 'setting', WPCMCP_User_Enum_Guard::OPTION, $before, WPCMCP_User_Enum_Guard::state(), $rolled_back ? 'rolled_back' : 'failed', 'wpcmcp_verification_failed', $checkpoint_id );
			return new WP_Error( 'wpcmcp_verification_failed', __( 'The setting could not be verified after writing.', 'wp-control-mcp' ), array( 'status' => 500, 'checkpoint_id' => $checkpoint_id, 'rolled_back' => $rolled_back ) );
		}

		$request_id = WPCMCP_Audit::log( self::AUDIT, 'update', 'setting', WPCMCP_User_Enum_Guard::OPTION, $before, $after, 'success', '', $checkpoint_id );
		return self::result( $before, $after, true, $checkpoint_id, $request_id );
	}

	private static function rollback( $checkpoint_id, $before ) {
		$raw      = WPCMCP_Code_Checkpoint::load( $checkpoint_id, 'setting', WPCMCP_User_Enum_Guard::OPTION );
		$snapshot = is_wp_error( $raw ) ? null : json_decode( $raw, true );
		if ( ! is_array( $snapshot ) || ! isset( $snapshot['exists'] ) ) { return false; }
		if ( $snapshot['exists'] ) { update_option( WPCMCP_User_Enum_Guard::OPTION, $snapshot['value'], true ); } else { delete_option( WPCMCP_User_Enum_Guard::OPTION ); }
		return WPCMCP_User_Enum_Guard::state() === $before;
	}

	/** Always moves forward, so two writes in the same second cannot share a version. */
	private static function next_modified_gmt( $current ) {
		$now  = time();
		$last = WPCMCP_User_Enum_Guard::NEVER_MODIFIED === $current ? 0 : (int) strtotime( $current . ' UTC' );
		return gmdate( 'Y-m-d H:i:s', max( $now, $last + 1 ) );
	}

	/** Surfaces this ability does not control, so callers do not assume full coverage. */
	private static function warnings() {
		$warnings = array( 'author_archives_and_oembed_not_covered' );
		if ( defined( 'WPSEO_VERSION' ) || defined( 'RANK_MATH_VERSION' ) ) { $warnings[] = 'seo_plugin_author_sitemap_not_covered'; }
		return $warnings;
	}

	private static function result( $before, $after, $applied, $checkpoint_id, $request_id ) {
		return array(
			'enabled'            => $after['enabled'],
			'previously_enabled' => $before['enabled'],
			'modified_gmt'       => $after['modified_gmt'],
			'applied'            => $applied,
			'checkpoint_id'      => (int) $checkpoint_id,
			'audit_request_id'   => (string) $request_id,
			'warnings'           => self::warnings(),
		);
	}

	public static function input_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'enabled'               => array( 'type' => 'boolean', 'default' => true, 'description' => 'true restricts anonymous user listing; false restores WordPress defaults.' ),
				'dry_run'               => array( 'type' => 'boolean', 'default' => false, 'description' => 'Return the current state and modified_gmt without writing.' ),
				'confirm'               => array( 'type' => 'boolean', 'default' => false, 'description' => 'Must be true to write.' ),
				'expected_modified_gmt' => array( 'type' => 'string', 'description' => 'modified_gmt from a fresh dry_run. Required to write.' ),
			),
			'additionalProperties' => false,
		);
	}

	public static function output_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'enabled'            => array( 'type' => 'boolean' ),
				'previously_enabled' => array( 'type' => 'boolean' ),
				'modified_gmt'       => array( 'type' => 'string' ),
				'applied'            => array( 'type' => 'boolean' ),
				'checkpoint_id'      => array( 'type' => 'integer' ),
				'audit_request_id'   => array( 'type' => 'string' ),
				'warnings'           => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
			),
			'required'   => array( 'enabled', 'previously_enabled', 'modified_gmt', 'applied', 'checkpoint_id', 'audit_request_id', 'warnings' ),
			'additionalProperties' => false,
		);
	}
}
