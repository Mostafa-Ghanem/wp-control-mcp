<?php
/**
 * Plugin Name: WP Control MCP
 * Plugin URI: https://github.com/Mostafa-Ghanem/wp-control-mcp
 * Description: Secure MCP-ready WordPress control abilities with audit logging, snapshots, rollback, content management, diagnostics, and Elementor controls.
 * Version: 0.1.0
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * Requires Plugins: mcp-adapter
 * Author: Mostafa Ghanem
 * License: GPL-2.0-or-later
 * Text Domain: wp-control-mcp
 */

defined( 'ABSPATH' ) || exit;

define( 'WPCMCP_VERSION', '0.1.0' );
define( 'WPCMCP_FILE', __FILE__ );
define( 'WPCMCP_DIR', plugin_dir_path( __FILE__ ) );

require_once WPCMCP_DIR . 'includes/class-wpcmcp-audit.php';
require_once WPCMCP_DIR . 'includes/class-wpcmcp-snapshots.php';
require_once WPCMCP_DIR . 'includes/class-wpcmcp-auth.php';
require_once WPCMCP_DIR . 'includes/class-wpcmcp-elementor.php';
require_once WPCMCP_DIR . 'includes/class-wpcmcp-abilities.php';
require_once WPCMCP_DIR . 'includes/class-wpcmcp-admin.php';
require_once WPCMCP_DIR . 'includes/class-wpcmcp-plugin.php';

register_activation_hook( __FILE__, array( 'WPCMCP_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WPCMCP_Plugin', 'deactivate' ) );

WPCMCP_Plugin::instance()->boot();
