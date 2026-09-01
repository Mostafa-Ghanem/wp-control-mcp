<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Plugin_Theme_Support {
	const MANAGED_PREFIX = 'grenada-managed-';
	const MAX_NAME = 120;
	const MAX_DESCRIPTION = 500;

	public static function empty_input_schema() { return array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ); }

	public static function plugin_ref_input_schema() {
		return array( 'type' => 'object', 'required' => array( 'plugin_file' ), 'properties' => array( 'plugin_file' => array( 'type' => 'string', 'minLength' => 3, 'maxLength' => 240 ) ), 'additionalProperties' => false );
	}

	public static function lifecycle_input_schema() {
		return array( 'type' => 'object', 'required' => array( 'plugin_file', 'confirm' ), 'properties' => array( 'plugin_file' => array( 'type' => 'string', 'minLength' => 3, 'maxLength' => 240 ), 'confirm' => array( 'type' => 'boolean' ) ), 'additionalProperties' => false );
	}

	public static function create_managed_input_schema() {
		return array(
			'type' => 'object',
			'required' => array( 'slug', 'name' ),
			'properties' => array(
				'slug' => array( 'type' => 'string', 'minLength' => 2, 'maxLength' => 60, 'pattern' => '^[a-z0-9-]+$' ),
				'name' => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => self::MAX_NAME ),
				'description' => array( 'type' => 'string', 'default' => '', 'maxLength' => self::MAX_DESCRIPTION ),
				'dry_run' => array( 'type' => 'boolean', 'default' => true ),
				'confirm' => array( 'type' => 'boolean', 'default' => false ),
			),
			'additionalProperties' => false,
		);
	}

	public static function plugin_item_schema() {
		return array( 'type' => 'object', 'properties' => array(
			'plugin_file' => array( 'type' => 'string' ), 'name' => array( 'type' => 'string' ), 'version' => array( 'type' => 'string' ),
			'description' => array( 'type' => 'string' ), 'active' => array( 'type' => 'boolean' ), 'network_active' => array( 'type' => 'boolean' ),
			'managed' => array( 'type' => 'boolean' ), 'update_available' => array( 'type' => 'boolean' ),
		), 'required' => array( 'plugin_file','name','version','description','active','network_active','managed','update_available' ), 'additionalProperties' => false );
	}

	public static function plugin_list_output_schema() { return array( 'type' => 'object', 'properties' => array( 'count' => array( 'type' => 'integer' ), 'items' => array( 'type' => 'array', 'items' => self::plugin_item_schema() ) ), 'required' => array( 'count','items' ) ); }
	public static function plugin_info_output_schema() { return self::plugin_item_schema(); }
	public static function theme_list_output_schema() { return array( 'type' => 'object', 'properties' => array( 'count' => array( 'type' => 'integer' ), 'items' => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ) ), 'required' => array( 'count','items' ) ); }
	public static function active_theme_output_schema() { return array( 'type' => 'object' ); }
	public static function managed_result_output_schema() { return array( 'type' => 'object' ); }

	public static function load_plugin_api() { if ( ! function_exists( 'get_plugins' ) ) { require_once ABSPATH . 'wp-admin/includes/plugin.php'; } }
	public static function load_filesystem_api() { if ( ! function_exists( 'WP_Filesystem' ) ) { require_once ABSPATH . 'wp-admin/includes/file.php'; } }

	public static function normalize_plugin_file( $plugin_file ) {
		$plugin_file = trim( wp_unslash( (string) $plugin_file ) );
		if ( '' === $plugin_file || 0 !== validate_file( $plugin_file ) || preg_match( '#^(?:/|\\\\|[A-Za-z]:)#', $plugin_file ) ) {
			return new WP_Error( 'wpcmcp_plugin_file_invalid', __( 'Invalid plugin file path.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}
		return plugin_basename( $plugin_file );
	}

	public static function is_managed_plugin( $plugin_file ) {
		$plugin_file = plugin_basename( (string) $plugin_file );
		$dir = dirname( $plugin_file );
		return '.' !== $dir && 0 === strpos( $dir, self::MANAGED_PREFIX ) && basename( $plugin_file ) === $dir . '.php';
	}

	public static function ensure_managed_plugin( $plugin_file ) {
		$normalized = self::normalize_plugin_file( $plugin_file );
		if ( is_wp_error( $normalized ) ) { return $normalized; }
		if ( ! self::is_managed_plugin( $normalized ) ) { return new WP_Error( 'wpcmcp_plugin_not_managed', __( 'This operation is limited to Grenada managed plugins.', 'wp-control-mcp' ), array( 'status' => 403 ) ); }
		return $normalized;
	}

	public static function syntax_check( $code ) {
		if ( ! is_string( $code ) || '' === trim( $code ) ) { return new WP_Error( 'wpcmcp_plugin_code_empty', __( 'Plugin source is empty.', 'wp-control-mcp' ), array( 'status' => 400 ) ); }
		try { token_get_all( $code, TOKEN_PARSE ); } catch ( ParseError $e ) { return new WP_Error( 'wpcmcp_plugin_php_syntax', __( 'Managed plugin PHP failed syntax validation.', 'wp-control-mcp' ), array( 'status' => 400 ) ); }
		return true;
	}

	public static function build_safe_plugin_source( $name, $description ) {
		$name = sanitize_text_field( $name );
		$description = sanitize_text_field( $description );
		$name = str_replace( array( "\r", "\n", '*/' ), ' ', $name );
		$description = str_replace( array( "\r", "\n", '*/' ), ' ', $description );
		return "<?php\n/**\n * Plugin Name: " . $name . "\n * Description: " . $description . "\n * Version: 0.1.0\n * Author: Grenada Studio\n */\ndefined( 'ABSPATH' ) || exit;\nadd_action( 'init', static function () { /* Managed lifecycle marker. */ } );\n";
	}

	public static function filesystem() {
		self::load_filesystem_api();
		if ( ! WP_Filesystem() ) { return new WP_Error( 'wpcmcp_filesystem_unavailable', __( 'WordPress filesystem access is unavailable.', 'wp-control-mcp' ), array( 'status' => 503 ) ); }
		global $wp_filesystem;
		if ( ! $wp_filesystem ) { return new WP_Error( 'wpcmcp_filesystem_unavailable', __( 'WordPress filesystem access is unavailable.', 'wp-control-mcp' ), array( 'status' => 503 ) ); }
		return $wp_filesystem;
	}

	public static function read_managed_source( $plugin_file ) {
		$plugin_file = self::ensure_managed_plugin( $plugin_file ); if ( is_wp_error( $plugin_file ) ) { return $plugin_file; }
		$fs = self::filesystem(); if ( is_wp_error( $fs ) ) { return $fs; }
		$path = wp_normalize_path( WP_PLUGIN_DIR . '/' . $plugin_file );
		$root = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
		if ( 0 !== strpos( $path, $root ) || ! $fs->exists( $path ) ) { return new WP_Error( 'wpcmcp_plugin_missing', __( 'Managed plugin file not found.', 'wp-control-mcp' ), array( 'status' => 404 ) ); }
		$source = $fs->get_contents( $path );
		return false === $source ? new WP_Error( 'wpcmcp_plugin_read_failed', __( 'Could not read managed plugin source.', 'wp-control-mcp' ), array( 'status' => 500 ) ) : $source;
	}

	public static function plugin_record( $plugin_file, $data ) {
		self::load_plugin_api();
		$updates = get_site_transient( 'update_plugins' );
		return array(
			'plugin_file' => $plugin_file,
			'name' => sanitize_text_field( $data['Name'] ?? '' ),
			'version' => sanitize_text_field( $data['Version'] ?? '' ),
			'description' => wp_strip_all_tags( $data['Description'] ?? '' ),
			'active' => is_plugin_active( $plugin_file ),
			'network_active' => is_multisite() && is_plugin_active_for_network( $plugin_file ),
			'managed' => self::is_managed_plugin( $plugin_file ),
			'update_available' => is_object( $updates ) && isset( $updates->response[ $plugin_file ] ),
		);
	}
}
