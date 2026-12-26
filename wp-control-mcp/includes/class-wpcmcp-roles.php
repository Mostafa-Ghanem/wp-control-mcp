<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Roles {
	const ROLE = 'grenada_mcp_service';
	const CAP_MANAGE_EXTENSIONS = 'wpcmcp_manage_extensions';
	const CAP_VIEW_DIAGNOSTICS = 'wpcmcp_view_diagnostics';
	const CAP_MANAGE_SECURITY = 'wpcmcp_manage_security';

	public static function ensure_role() {
		$caps = array(
			'read' => true,
			'edit_pages' => true,
			'edit_others_pages' => true,
			'edit_published_pages' => true,
			'edit_private_pages' => true,
			'publish_pages' => true,
			'read_private_pages' => true,
			'delete_pages' => true,
			'delete_others_pages' => true,
			'delete_published_pages' => true,
			'delete_private_pages' => true,
			'upload_files' => true,
			self::CAP_MANAGE_EXTENSIONS => true,
			self::CAP_VIEW_DIAGNOSTICS => true,
			self::CAP_MANAGE_SECURITY => true,
		);
		if ( class_exists( 'WPCMCP_Module_Registry' ) ) {
			foreach ( WPCMCP_Module_Registry::service_caps() as $capability ) {
				$caps[ $capability ] = true;
			}
		}
		$role = get_role( self::ROLE );
		if ( ! $role ) {
			add_role( self::ROLE, __( 'Grenada MCP Service', 'wp-control-mcp' ), $caps );
			$role = get_role( self::ROLE );
		}
		if ( $role ) {
			foreach ( $caps as $cap => $grant ) { if ( $grant && ! $role->has_cap( $cap ) ) { $role->add_cap( $cap, true ); } }
		}
	}
}
