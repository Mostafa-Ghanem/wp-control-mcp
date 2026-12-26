<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Page_Lifecycle_Abilities {
	public static function trash_page( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$guard = self::validate_write_request( $input, 'trashing' );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		$page = WPCMCP_Page_Support::load_editable_page( $input );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		if ( ! current_user_can( 'delete_post', $page->ID ) ) {
			return new WP_Error( 'wpcmcp_page_delete_forbidden', __( 'You cannot move this page to the Trash.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		if ( 'trash' === $page->post_status ) {
			return new WP_Error( 'wpcmcp_page_already_trashed', __( 'The page is already in the Trash.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}
		$conflict = WPCMCP_Page_Support::check_modified_conflict( $page, $input );
		if ( is_wp_error( $conflict ) ) {
			return $conflict;
		}

		$before          = WPCMCP_Page_Support::audit_state( $page );
		$checkpoint_id   = WPCMCP_Content_Checkpoint::create( 'page', $page->ID, 'wordpress-trash-page', WPCMCP_Content_Checkpoint::page_state( $page ) );
		if ( is_wp_error( $checkpoint_id ) ) {
			return $checkpoint_id;
		}

		$trashed = wp_trash_post( $page->ID );
		if ( is_wp_error( $trashed ) || ! $trashed ) {
			$failed_page = get_post( $page->ID );
			if ( $failed_page && $failed_page->post_status !== $page->post_status ) {
				$cause = is_wp_error( $trashed ) ? $trashed : new WP_Error( 'wpcmcp_page_trash_failed', __( 'WordPress did not complete the page status change.', 'wp-control-mcp' ), array( 'status' => 500 ) );
				return self::rollback_failed_write( 'wordpress-trash-page', 'trash', $page->ID, $before, $checkpoint_id, $cause );
			}
			return self::record_failed_write( 'wordpress-trash-page', 'trash', $page->ID, $before, $checkpoint_id, $trashed, 'trash_failed' );
		}

		$after_page = get_post( $page->ID );
		if ( ! $after_page || 'trash' !== $after_page->post_status ) {
			return self::rollback_failed_write( 'wordpress-trash-page', 'trash', $page->ID, $before, $checkpoint_id, new WP_Error( 'wpcmcp_page_trash_verification_failed', __( 'WordPress did not confirm the page was moved to the Trash.', 'wp-control-mcp' ), array( 'status' => 500 ) ) );
		}

		$request_id = WPCMCP_Audit::log( 'wordpress-trash-page', 'trash', 'page', $page->ID, $before, WPCMCP_Page_Support::audit_state( $after_page ), 'success', '', $checkpoint_id );
		return array( 'page_id' => (int) $page->ID, 'status' => (string) $after_page->post_status, 'modified_gmt' => (string) $after_page->post_modified_gmt, 'checkpoint_id' => (int) $checkpoint_id, 'audit_request_id' => $request_id, 'applied' => true, 'verification' => 'verified' );
	}

	public static function restore_page( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$guard = self::validate_write_request( $input, 'restoring' );
		if ( is_wp_error( $guard ) ) {
			return $guard;
		}

		$page = WPCMCP_Page_Support::load_editable_page( $input );
		if ( is_wp_error( $page ) ) {
			return $page;
		}
		if ( ! current_user_can( 'delete_post', $page->ID ) ) {
			return new WP_Error( 'wpcmcp_page_restore_forbidden', __( 'You cannot restore this page from the Trash.', 'wp-control-mcp' ), array( 'status' => 403 ) );
		}
		if ( 'trash' !== $page->post_status ) {
			return new WP_Error( 'wpcmcp_page_not_trashed', __( 'The page is not in the Trash.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}
		$conflict = WPCMCP_Page_Support::check_modified_conflict( $page, $input );
		if ( is_wp_error( $conflict ) ) {
			return $conflict;
		}

		$before        = WPCMCP_Page_Support::audit_state( $page );
		$checkpoint_id = WPCMCP_Content_Checkpoint::create( 'page', $page->ID, 'wordpress-restore-page', WPCMCP_Content_Checkpoint::page_state( $page ) );
		if ( is_wp_error( $checkpoint_id ) ) {
			return $checkpoint_id;
		}

		$restored = wp_untrash_post( $page->ID );
		if ( is_wp_error( $restored ) || ! $restored ) {
			$failed_page = get_post( $page->ID );
			if ( $failed_page && $failed_page->post_status !== $page->post_status ) {
				$cause = is_wp_error( $restored ) ? $restored : new WP_Error( 'wpcmcp_page_restore_failed', __( 'WordPress did not complete the page status change.', 'wp-control-mcp' ), array( 'status' => 500 ) );
				return self::rollback_failed_write( 'wordpress-restore-page', 'restore', $page->ID, $before, $checkpoint_id, $cause );
			}
			return self::record_failed_write( 'wordpress-restore-page', 'restore', $page->ID, $before, $checkpoint_id, $restored, 'restore_failed' );
		}

		$after_page = get_post( $page->ID );
		if ( ! $after_page || 'trash' === $after_page->post_status ) {
			return self::rollback_failed_write( 'wordpress-restore-page', 'restore', $page->ID, $before, $checkpoint_id, new WP_Error( 'wpcmcp_page_restore_verification_failed', __( 'WordPress did not confirm the page was restored from the Trash.', 'wp-control-mcp' ), array( 'status' => 500 ) ) );
		}

		$request_id = WPCMCP_Audit::log( 'wordpress-restore-page', 'restore', 'page', $page->ID, $before, WPCMCP_Page_Support::audit_state( $after_page ), 'success', '', $checkpoint_id );
		return array( 'page_id' => (int) $page->ID, 'status' => (string) $after_page->post_status, 'modified_gmt' => (string) $after_page->post_modified_gmt, 'checkpoint_id' => (int) $checkpoint_id, 'audit_request_id' => $request_id, 'applied' => true, 'verification' => 'verified' );
	}

	public static function input_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'page_id'               => array( 'type' => 'integer', 'minimum' => 1 ),
				'confirm'               => array( 'type' => 'boolean' ),
				'expected_modified_gmt' => array( 'type' => 'string', 'minLength' => 1 ),
			),
			'required' => array( 'page_id', 'confirm', 'expected_modified_gmt' ),
			'additionalProperties' => false,
		);
	}

	public static function output_schema() {
		return array(
			'type'       => 'object',
			'properties' => array(
				'page_id'         => array( 'type' => 'integer' ),
				'status'          => array( 'type' => 'string' ),
				'modified_gmt'    => array( 'type' => 'string' ),
				'checkpoint_id'   => array( 'type' => 'integer' ),
				'audit_request_id'=> array( 'type' => 'string' ),
				'applied'         => array( 'type' => 'boolean' ),
				'verification'    => array( 'type' => 'string' ),
			),
			'required' => array( 'page_id', 'status', 'modified_gmt', 'checkpoint_id', 'audit_request_id', 'applied', 'verification' ),
			'additionalProperties' => false,
		);
	}

	private static function validate_write_request( $input, $action ) {
		if ( true !== ( isset( $input['confirm'] ) ? $input['confirm'] : null ) ) {
			return new WP_Error( 'wpcmcp_confirmation_required', sprintf( __( 'Page %s requires confirm=true.', 'wp-control-mcp' ), $action ), array( 'status' => 400 ) );
		}
		if ( empty( $input['expected_modified_gmt'] ) ) {
			return new WP_Error( 'wpcmcp_page_version_required', sprintf( __( 'Page %s requires expected_modified_gmt from a fresh page read.', 'wp-control-mcp' ), $action ), array( 'status' => 400 ) );
		}
		if ( ! defined( 'EMPTY_TRASH_DAYS' ) || 0 === (int) EMPTY_TRASH_DAYS ) {
			return new WP_Error( 'wpcmcp_trash_disabled', __( 'Page Trash abilities are disabled because EMPTY_TRASH_DAYS is 0 or unavailable.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}
		return true;
	}

	private static function record_failed_write( $ability, $operation, $page_id, $before, $checkpoint_id, $result, $fallback_code ) {
		$after      = get_post( $page_id );
		$after_state = $after ? WPCMCP_Page_Support::audit_state( $after ) : array();
		$error_code = is_wp_error( $result ) ? $result->get_error_code() : $fallback_code;
		$request_id = WPCMCP_Audit::log( $ability, $operation, 'page', $page_id, $before, $after_state, 'failed', $error_code, $checkpoint_id );
		$message = is_wp_error( $result ) ? $result->get_error_message() : __( 'WordPress did not complete the requested page status change.', 'wp-control-mcp' );
		return new WP_Error( 'wpcmcp_page_lifecycle_failed', $message, array( 'status' => 500, 'checkpoint_id' => (int) $checkpoint_id, 'audit_request_id' => $request_id ) );
	}

	private static function rollback_failed_write( $ability, $operation, $page_id, $before, $checkpoint_id, $cause ) {
		$rollback = WPCMCP_Content_Checkpoint::restore( $checkpoint_id, 'page', $page_id );
		$after    = get_post( $page_id );
		$state     = $after ? WPCMCP_Page_Support::audit_state( $after ) : array();
		$status    = is_wp_error( $rollback ) ? 'failed' : 'rolled_back';
		$request_id = WPCMCP_Audit::log( $ability, $operation, 'page', $page_id, $before, $state, $status, $cause->get_error_code(), $checkpoint_id );
		$message = $cause->get_error_message();
		if ( is_wp_error( $rollback ) ) {
			$message .= ' ' . __( 'The checkpoint rollback also failed.', 'wp-control-mcp' );
		}
		return new WP_Error( 'wpcmcp_page_lifecycle_failed', $message, array( 'status' => 500, 'checkpoint_id' => (int) $checkpoint_id, 'audit_request_id' => $request_id ) );
	}
}
