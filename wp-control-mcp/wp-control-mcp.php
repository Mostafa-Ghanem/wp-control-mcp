<?php
/**
 * Plugin Name: Grenada WP Control
 * Description: Secure WordPress MCP abilities for site diagnostics and controlled page operations.
 * Version: 1.3.1
 * Requires at least: 6.9
 * Requires PHP: 7.4
 * Requires Plugins: mcp-adapter
 * Author: Grenada Studio
 * Text Domain: wp-control-mcp
 */
defined('ABSPATH')||exit;
define('WPCMCP_VERSION','1.3.1');define('WPCMCP_FILE',__FILE__);define('WPCMCP_DIR',plugin_dir_path(__FILE__));
require_once WPCMCP_DIR.'includes/class-wpcmcp-roles.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-audit.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-state-checkpoint.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-guard.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-module-registry.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-elementor-checkpoint.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-page-support.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-read-abilities.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-elementor-support.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-elementor-read-abilities.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-write-abilities.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-elementor-write-abilities.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-plugin-theme-support.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-code-checkpoint.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-managed-code-support.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-plugin-theme-abilities.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-managed-code-abilities.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-diagnostic-support.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-diagnostic-abilities.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-content-checkpoint.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-media-abilities.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-page-lifecycle-abilities.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-redirect-support.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-redirect-abilities.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-user-enum-guard.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-user-enum-abilities.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-abilities.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-rank-math-onpage.php';
require_once WPCMCP_DIR.'includes/class-wpcmcp-seo-abilities.php';WPCMCP_SEO_Abilities::boot();
WPCMCP_Module_Registry::load_all( WPCMCP_DIR . 'modules' );
require_once WPCMCP_DIR.'includes/class-wpcmcp-plugin.php';
WPCMCP_Plugin::instance()->boot();
require_once WPCMCP_DIR.'includes/class-wpcmcp-updater.php';
WPCMCP_Updater::boot();
