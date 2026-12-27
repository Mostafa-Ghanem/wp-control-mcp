<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Plugin {
	private static $instance;

	public static function instance() {
		if ( null === self::$instance ) { self::$instance = new self(); }
		return self::$instance;
	}

	private function __construct() {}

	public function boot() {
		add_action( 'init', array( 'WPCMCP_Roles', 'ensure_role' ), 1 );
		add_action( 'init', array( 'WPCMCP_Audit', 'register_post_type' ), 5 );
		add_action( 'init', array( 'WPCMCP_Elementor_Checkpoint', 'register_post_type' ), 6 );
		add_action( 'init', array( 'WPCMCP_Code_Checkpoint', 'register_post_type' ), 7 );
		add_action( 'init', array( 'WPCMCP_Content_Checkpoint', 'register_post_type' ), 8 );
		add_action( 'init', array( 'WPCMCP_State_Checkpoint', 'register_post_type' ), 9 );
		add_action( 'init', array( 'WPCMCP_Redirect_Support', 'register_post_type' ), 8 );
		add_action( 'wp_abilities_api_categories_init', array( 'WPCMCP_Abilities', 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( 'WPCMCP_Abilities', 'register_abilities' ) );
		add_action( 'wp_abilities_api_init', array( 'WPCMCP_Module_Registry', 'register_abilities' ), 20 );
		add_action( 'mcp_adapter_init', array( $this, 'register_mcp_server' ) );
		add_action( 'admin_notices', array( $this, 'dependency_notices' ) );
		WPCMCP_User_Enum_Guard::boot();
		WPCMCP_Module_Registry::boot();
	}

	public function register_mcp_server( $adapter ) {
		if ( ! class_exists( '\\WP\\MCP\\Core\\McpAdapter' ) || ! class_exists( '\\WP\\MCP\\Transport\\HttpTransport' ) ) { return; }

		$adapter->create_server(
			'grenada-wp-control-phase4-write',
			'wp-control-mcp',
			'mcp',
			'Grenada WP Control',
			'Authenticated WordPress diagnostics and controlled content, navigation, SEO, backup, integration, and explicitly gated code operations.',
			WPCMCP_VERSION,
			array( \WP\MCP\Transport\HttpTransport::class ),
			\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler::class,
			\WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler::class,
			array_merge( WPCMCP_Abilities::tool_names(), self::module_tool_names() ),
			array(),
			array(),
			static function () {
				if ( ! is_user_logged_in() ) { return new WP_Error( 'wpcmcp_not_authenticated', __( 'WordPress authentication is required.', 'wp-control-mcp' ), array( 'status' => 401 ) ); }
				if ( ! current_user_can( 'edit_pages' ) ) { return new WP_Error( 'wpcmcp_insufficient_permissions', __( 'The MCP service user must be allowed to edit pages.', 'wp-control-mcp' ), array( 'status' => 403 ) ); }
				return true;
			}
		);
	}

	/* Module tools that the direct endpoint also lists. One that is not registered (module absent) is left out. */
	private static function module_tool_names() {
		$names = array(
			'seo-content-get',
			'seo-content-update',
			'rank-math-seo-audit',
			'rank-math-modules-list',
			'rank-math-module-set',
			'rank-math-indexnow-submit',
			'rank-math-redirections-list',
			'rank-math-redirection-create',
			'rank-math-redirection-update',
			'rank-math-redirection-delete',
			'rank-math-404-list',
			'rank-math-settings-get',
			'rank-math-settings-update',
			'site-settings-get',
			'site-settings-update',
			'astra-settings-get',
			'astra-settings-update',
			'wpml-strings-search',
			'wpml-string-translate',
			'wpml-menu-translations-get',
			'wpml-menu-link',
		);
		$tools = array();
		foreach ( $names as $name ) {
			if ( function_exists( 'wp_has_ability' ) && wp_has_ability( 'grenada-wp-control/' . $name ) ) {
				$tools[] = 'grenada-wp-control/' . $name;
			}
		}
		return $tools;
	}

	public function dependency_notices() {
		if ( ! current_user_can( 'activate_plugins' ) ) { return; }
		if ( version_compare( get_bloginfo( 'version' ), '6.9', '<' ) ) { echo '<div class="notice notice-error"><p>' . esc_html__( 'Grenada WP Control requires WordPress 6.9 or newer.', 'wp-control-mcp' ) . '</p></div>'; }
		if ( ! function_exists( 'wp_register_ability' ) ) { echo '<div class="notice notice-error"><p>' . esc_html__( 'The WordPress Abilities API is unavailable.', 'wp-control-mcp' ) . '</p></div>'; }
		if ( ! class_exists( '\\WP\\MCP\\Core\\McpAdapter' ) ) { echo '<div class="notice notice-warning"><p>' . esc_html__( 'Install and activate the official WordPress MCP Adapter to expose Grenada WP Control over MCP.', 'wp-control-mcp' ) . '</p></div>'; }
		foreach ( WPCMCP_Module_Registry::errors() as $slug => $error ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Grenada WP Control skipped module:', 'wp-control-mcp' ) . ' ' . esc_html( $slug . ' - ' . $error->get_error_message() ) . '</p></div>';
		}
	}
}
