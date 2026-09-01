<?php
/**
 * Plugin Name: Grenada WP Control
 * Plugin URI: https://github.com/Mostafa-Ghanem/wp-control-mcp
 * Description: Minimal read-only WordPress MCP control plane built on the WordPress Abilities API and the official MCP Adapter.
 * Version: 0.2.0-phase1
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * Requires Plugins: mcp-adapter
 * Author: Mostafa Ghanem
 * License: GPL-2.0-or-later
 * Text Domain: wp-control-mcp
 */

defined( 'ABSPATH' ) || exit;

define( 'WPCMCP_VERSION', '0.2.0-phase1' );
define( 'WPCMCP_FILE', __FILE__ );
define( 'WPCMCP_DIR', plugin_dir_path( __FILE__ ) );

require_once WPCMCP_DIR . 'includes/class-wpcmcp-abilities.php';
require_once WPCMCP_DIR . 'includes/class-wpcmcp-plugin.php';

WPCMCP_Plugin::instance()->boot();
