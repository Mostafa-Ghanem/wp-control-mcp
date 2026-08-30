<?php

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Plugin {
	private static $instance;

	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {}

	public function boot() {
		WPCMCP_Auth::boot();
		WPCMCP_Admin::boot();

		add_action( 'wp_abilities_api_categories_init', array( 'WPCMCP_Abilities', 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( 'WPCMCP_Abilities', 'register_abilities' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'mcp_adapter_init', array( $this, 'register_mcp_server' ) );
		add_action( 'admin_notices', array( $this, 'dependency_notices' ) );
	}

	public static function activate() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset_collate = $wpdb->get_charset_collate();
		$audit_table     = WPCMCP_Audit::table_name();
		$snapshot_table  = WPCMCP_Snapshots::table_name();

		$sql_audit = "CREATE TABLE {$audit_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			ability varchar(191) NOT NULL,
			action varchar(64) NOT NULL,
			object_type varchar(64) NOT NULL DEFAULT '',
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			snapshot_id bigint(20) unsigned NOT NULL DEFAULT 0,
			request_id varchar(64) NOT NULL DEFAULT '',
			status varchar(32) NOT NULL,
			summary text NULL,
			payload_hash varchar(64) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY ability (ability),
			KEY object_lookup (object_type, object_id)
		) {$charset_collate};";

		$sql_snapshots = "CREATE TABLE {$snapshot_table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			object_type varchar(64) NOT NULL,
			object_id bigint(20) unsigned NOT NULL DEFAULT 0,
			object_subtype varchar(64) NOT NULL DEFAULT '',
			payload longtext NOT NULL,
			checksum varchar(64) NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			reason varchar(191) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY object_lookup (object_type, object_id),
			KEY created_at (created_at)
		) {$charset_collate};";

		dbDelta( $sql_audit );
		dbDelta( $sql_snapshots );
		update_option( 'wpcmcp_db_version', WPCMCP_VERSION, false );
	}

	public static function deactivate() {
		// Intentionally preserve audit logs, snapshots and credentials.
	}

	public function dependency_notices() {
		if ( ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		if ( version_compare( get_bloginfo( 'version' ), '6.9', '<' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'WP Control MCP requires WordPress 6.9 or newer.', 'wp-control-mcp' ) . '</p></div>';
		}

		if ( ! function_exists( 'wp_register_ability' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'The WordPress Abilities API is unavailable. Confirm WordPress 6.9+ is active.', 'wp-control-mcp' ) . '</p></div>';
		}

		if ( ! class_exists( '\\WP\\MCP\\Core\\McpAdapter' ) ) {
			echo '<div class="notice notice-warning"><p>' . esc_html__( 'WP Control MCP requires the official MCP Adapter plugin to expose abilities over MCP.', 'wp-control-mcp' ) . '</p></div>';
		}
	}


	public function register_mcp_server( $adapter ) {
		if ( ! class_exists( '\WP\MCP\Core\McpAdapter' ) || ! class_exists( '\WP\MCP\Transport\HttpTransport' ) ) {
			return;
		}

		$tools = array(
			'wp-control/health-check',
			'wp-control/list-content',
			'wp-control/get-content',
			'wp-control/update-content',
			'wp-control/get-elementor-tree',
			'wp-control/update-elementor-settings',
			'wp-control/list-snapshots',
			'wp-control/restore-snapshot',
			'wp-control/list-audit-log',
		);

		$adapter->create_server(
			'wp-control-mcp-server',
			'wp-control-mcp',
			'mcp',
			'WP Control MCP',
			'Secure WordPress content, Elementor, audit, snapshot and rollback tools.',
			WPCMCP_VERSION,
			array( \WP\MCP\Transport\HttpTransport::class ),
			\WP\MCP\Infrastructure\ErrorHandling\ErrorLogMcpErrorHandler::class,
			\WP\MCP\Infrastructure\Observability\NullMcpObservabilityHandler::class,
			$tools,
			array(),
			array()
		);
	}

	public function register_rest_routes() {
		register_rest_route(
			'wp-control/v1',
			'/status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'rest_status' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);
	}

	public function rest_status() {
		return rest_ensure_response( WPCMCP_Abilities::health_data() );
	}
}
