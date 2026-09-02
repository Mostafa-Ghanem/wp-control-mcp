<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Plugin_Theme_Abilities {
	public static function plugin_list( $input = array() ) {
		WPCMCP_Plugin_Theme_Support::load_plugin_api(); $items = array();
		foreach ( get_plugins() as $file => $data ) { $items[] = WPCMCP_Plugin_Theme_Support::plugin_record( $file, $data ); }
		usort( $items, static function( $a, $b ) { return strcasecmp( $a['name'], $b['name'] ); } );
		return array( 'count' => count( $items ), 'items' => $items );
	}

	public static function plugin_get_info( $input ) {
		WPCMCP_Plugin_Theme_Support::load_plugin_api();
		$file = WPCMCP_Plugin_Theme_Support::normalize_plugin_file( $input['plugin_file'] ?? '' ); if ( is_wp_error( $file ) ) { return $file; }
		$plugins = get_plugins(); if ( ! isset( $plugins[ $file ] ) ) { return new WP_Error( 'wpcmcp_plugin_not_found', __( 'Plugin not found.', 'wp-control-mcp' ), array( 'status' => 404 ) ); }
		return WPCMCP_Plugin_Theme_Support::plugin_record( $file, $plugins[ $file ] );
	}

	public static function plugin_create_managed( $input ) {
		if ( ! current_user_can( WPCMCP_Roles::CAP_MANAGE_EXTENSIONS ) ) { return new WP_Error( 'wpcmcp_plugin_forbidden', __( 'Permission denied.', 'wp-control-mcp' ), array( 'status' => 403 ) ); }
		$short = sanitize_key( $input['slug'] ?? '' ); if ( ! preg_match( '/^[a-z0-9-]{2,60}$/', $short ) ) { return new WP_Error( 'wpcmcp_managed_slug_invalid', __( 'Managed plugin slug is invalid.', 'wp-control-mcp' ), array( 'status' => 400 ) ); }
		$slug = WPCMCP_Plugin_Theme_Support::MANAGED_PREFIX . $short; $plugin_file = $slug . '/' . $slug . '.php';
		$name = sanitize_text_field( $input['name'] ?? '' ); if ( '' === $name ) { return new WP_Error( 'wpcmcp_plugin_name_required', __( 'Plugin name is required.', 'wp-control-mcp' ), array( 'status' => 400 ) ); }
		$description = sanitize_text_field( $input['description'] ?? '' );
		$source = WPCMCP_Plugin_Theme_Support::build_safe_plugin_source( $name, $description ); $syntax = WPCMCP_Plugin_Theme_Support::syntax_check( $source ); if ( is_wp_error( $syntax ) ) { return $syntax; }
		$plan = array( 'plugin_file' => $plugin_file, 'managed' => true, 'syntax_valid' => true, 'active' => false, 'created' => false, 'dry_run' => ! empty( $input['dry_run'] ) );
		if ( ! empty( $input['dry_run'] ) ) { return $plan; }
		if ( empty( $input['confirm'] ) ) { return new WP_Error( 'wpcmcp_confirmation_required', __( 'confirm=true is required to create a managed plugin.', 'wp-control-mcp' ), array( 'status' => 400 ) ); }
		$fs = WPCMCP_Plugin_Theme_Support::filesystem(); if ( is_wp_error( $fs ) ) { return $fs; }
		$dir = wp_normalize_path( WP_PLUGIN_DIR . '/' . $slug ); $path = $dir . '/' . $slug . '.php'; $tmp = $dir . '/.' . $slug . '-' . wp_generate_uuid4() . '.tmp';
		if ( $fs->exists( $dir ) || $fs->exists( $path ) ) { return new WP_Error( 'wpcmcp_managed_plugin_exists', __( 'Managed plugin already exists; create does not overwrite.', 'wp-control-mcp' ), array( 'status' => 409 ) ); }
		if ( ! $fs->mkdir( $dir, FS_CHMOD_DIR ) ) { return new WP_Error( 'wpcmcp_plugin_mkdir_failed', __( 'Could not create managed plugin directory.', 'wp-control-mcp' ), array( 'status' => 500 ) ); }
		if ( ! $fs->put_contents( $tmp, $source, FS_CHMOD_FILE ) || ! $fs->move( $tmp, $path, true ) ) { if ( $fs->exists( $tmp ) ) { $fs->delete( $tmp ); } $fs->delete( $dir, true ); return new WP_Error( 'wpcmcp_plugin_write_failed', __( 'Could not atomically create managed plugin.', 'wp-control-mcp' ), array( 'status' => 500 ) ); }
		wp_clean_plugins_cache( true ); WPCMCP_Plugin_Theme_Support::load_plugin_api(); $plugins = get_plugins();
		if ( ! isset( $plugins[ $plugin_file ] ) ) { $fs->delete( $dir, true ); wp_clean_plugins_cache( true ); return new WP_Error( 'wpcmcp_plugin_verification_failed', __( 'Managed plugin was not recognized after creation.', 'wp-control-mcp' ), array( 'status' => 500 ) ); }
		$request_id = WPCMCP_Audit::log( 'plugin-create-managed', 'create', 'plugin', $plugin_file, array(), array( 'plugin_file' => $plugin_file, 'name' => $name ), 'success' );
		$plan['created'] = true; $plan['dry_run'] = false; $plan['audit_request_id'] = $request_id; return $plan;
	}

	public static function plugin_run_tests( $input ) {
		WPCMCP_Plugin_Theme_Support::load_plugin_api(); $file = WPCMCP_Plugin_Theme_Support::ensure_managed_plugin( $input['plugin_file'] ?? '' ); if ( is_wp_error( $file ) ) { return $file; }
		$source = WPCMCP_Plugin_Theme_Support::read_managed_source( $file ); if ( is_wp_error( $source ) ) { return $source; }
		$syntax = WPCMCP_Plugin_Theme_Support::syntax_check( $source ); $plugins = get_plugins();
		return array( 'plugin_file' => $file, 'managed' => true, 'exists' => isset( $plugins[ $file ] ), 'syntax_valid' => ! is_wp_error( $syntax ), 'active' => is_plugin_active( $file ), 'tests_passed' => isset( $plugins[ $file ] ) && ! is_wp_error( $syntax ), 'sha256' => WPCMCP_Managed_Code_Support::sha256( $source ) );
	}

	public static function plugin_activate( $input ) {
		if ( ! current_user_can( WPCMCP_Roles::CAP_MANAGE_EXTENSIONS ) ) { return new WP_Error( 'wpcmcp_plugin_forbidden', __( 'Extension-management permission denied.', 'wp-control-mcp' ), array( 'status' => 403 ) ); }
		if ( empty( $input['confirm'] ) ) { return new WP_Error( 'wpcmcp_confirmation_required', __( 'confirm=true is required to activate a managed plugin.', 'wp-control-mcp' ), array( 'status' => 400 ) ); }
		WPCMCP_Plugin_Theme_Support::load_plugin_api(); $file = WPCMCP_Plugin_Theme_Support::ensure_managed_plugin( $input['plugin_file'] ?? '' ); if ( is_wp_error( $file ) ) { return $file; }
		$tests = self::plugin_run_tests( array( 'plugin_file' => $file ) ); if ( is_wp_error( $tests ) || empty( $tests['tests_passed'] ) ) { return is_wp_error( $tests ) ? $tests : new WP_Error( 'wpcmcp_plugin_tests_failed', __( 'Managed plugin tests failed.', 'wp-control-mcp' ), array( 'status' => 400 ) ); }
		$before = array( 'plugin_file' => $file, 'active' => is_plugin_active( $file ) ); if ( $before['active'] ) { return array( 'plugin_file' => $file, 'active' => true, 'changed' => false, 'verified' => true ); }
		$result = activate_plugin( $file, '', false, false ); if ( is_wp_error( $result ) ) { WPCMCP_Audit::log( 'plugin-activate', 'activate', 'plugin', $file, $before, array(), 'failed', $result->get_error_code() ); return $result; }
		$verified = is_plugin_active( $file ); if ( ! $verified ) { deactivate_plugins( $file, true ); return new WP_Error( 'wpcmcp_plugin_activation_verify_failed', __( 'Plugin activation could not be verified.', 'wp-control-mcp' ), array( 'status' => 500 ) ); }
		$request_id = WPCMCP_Audit::log( 'plugin-activate', 'activate', 'plugin', $file, $before, array( 'plugin_file' => $file, 'active' => true ), 'success' );
		return array( 'plugin_file' => $file, 'active' => true, 'changed' => true, 'verified' => true, 'audit_request_id' => $request_id );
	}

	public static function plugin_deactivate( $input ) {
		if ( ! current_user_can( WPCMCP_Roles::CAP_MANAGE_EXTENSIONS ) ) { return new WP_Error( 'wpcmcp_plugin_forbidden', __( 'Extension-management permission denied.', 'wp-control-mcp' ), array( 'status' => 403 ) ); }
		if ( empty( $input['confirm'] ) ) { return new WP_Error( 'wpcmcp_confirmation_required', __( 'confirm=true is required to deactivate a managed plugin.', 'wp-control-mcp' ), array( 'status' => 400 ) ); }
		WPCMCP_Plugin_Theme_Support::load_plugin_api(); $file = WPCMCP_Plugin_Theme_Support::ensure_managed_plugin( $input['plugin_file'] ?? '' ); if ( is_wp_error( $file ) ) { return $file; }
		$before = array( 'plugin_file' => $file, 'active' => is_plugin_active( $file ) ); if ( ! $before['active'] ) { return array( 'plugin_file' => $file, 'active' => false, 'changed' => false, 'verified' => true ); }
		deactivate_plugins( $file, false, false ); $verified = ! is_plugin_active( $file );
		if ( ! $verified ) { return new WP_Error( 'wpcmcp_plugin_deactivation_verify_failed', __( 'Plugin deactivation could not be verified.', 'wp-control-mcp' ), array( 'status' => 500 ) ); }
		$request_id = WPCMCP_Audit::log( 'plugin-deactivate', 'deactivate', 'plugin', $file, $before, array( 'plugin_file' => $file, 'active' => false ), 'success' );
		return array( 'plugin_file' => $file, 'active' => false, 'changed' => true, 'verified' => true, 'audit_request_id' => $request_id );
	}

	public static function theme_list( $input = array() ) {
		$active = get_stylesheet(); $items = array();
		foreach ( wp_get_themes() as $stylesheet => $theme ) { $items[] = self::theme_record( $stylesheet, $theme, $stylesheet === $active ); }
		usort( $items, static function( $a, $b ) { return strcasecmp( $a['name'], $b['name'] ); } ); return array( 'count' => count( $items ), 'items' => $items );
	}

	public static function theme_get_active( $input = array() ) { $theme = wp_get_theme(); return self::theme_record( get_stylesheet(), $theme, true ); }
	private static function theme_record( $stylesheet, $theme, $active ) { return array( 'stylesheet' => sanitize_key( $stylesheet ), 'name' => sanitize_text_field( $theme->get( 'Name' ) ), 'version' => sanitize_text_field( $theme->get( 'Version' ) ), 'parent' => $theme->parent() ? sanitize_key( $theme->parent()->get_stylesheet() ) : '', 'active' => (bool) $active ); }
}
