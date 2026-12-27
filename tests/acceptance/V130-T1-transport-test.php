<?php
/** T1/T3: direct MCP transport lists only abilities that exist and keeps the legacy contract. */

namespace WP\MCP\Core { class McpAdapter {} }
namespace WP\MCP\Transport { class HttpTransport {} }
namespace {
	require dirname( __DIR__ ) . '/lib/harness.php';

	function __return_true() { return true; }
	need( 'includes/class-wpcmcp-module-registry.php' );
	need( 'modules/site-settings/module.php' );
	need( 'modules/astra-settings/module.php' );
	foreach ( array( 'site-settings', 'astra-settings' ) as $slug ) {
		$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
		check( "module $slug loads", true === $r, $r );
	}
	WPCMCP_Module_Registry::register_abilities();
	require WPT_PLUGIN . '/wp-control-mcp.php';
	$adapter = new class() { public $args = array(); public function create_server( ...$args ) { $this->args = $args; } };
	WPCMCP_Plugin::instance()->register_mcp_server( $adapter );
	$tools = $adapter->args[9];
	$want = array( 'site-settings-get', 'site-settings-update', 'astra-settings-get', 'astra-settings-update', 'wpml-strings-search', 'wpml-string-translate', 'wpml-menu-translations-get', 'wpml-menu-link' );
	foreach ( array( 'wpml-strings-search', 'wpml-string-translate', 'wpml-menu-translations-get', 'wpml-menu-link' ) as $slug ) {
		check( "$slug is omitted before ability registration", ! in_array( WPT_PREFIX . $slug, $tools, true ) );
	}
	check( 'all four registered T1 tools appear directly', array() === array_diff( array_slice( $want, 0, 4 ), array_map( static function ( $n ) { return substr( $n, strlen( WPT_PREFIX ) ); }, $tools ) ), $tools );

	foreach ( array_slice( $want, 4 ) as $slug ) {
		wp_register_ability( WPT_PREFIX . $slug, array( 'label' => 'Stub', 'description' => 'Stub', 'category' => 'c', 'execute_callback' => '__return_true', 'permission_callback' => '__return_true' ) );
	}
	WPCMCP_Plugin::instance()->register_mcp_server( $adapter );
	$tools = $adapter->args[9];
	check( 'the eight T1/T3 tools are listed after registration', array() === array_diff( array_map( static function ( $n ) use ( $want ) { return WPT_PREFIX . $n; }, $want ), $tools ), $tools );
	check( 'no direct tool is listed twice', count( $tools ) === count( array_unique( $tools ) ) );
	check( 'every directly listed ability is registered', array() === array_filter( $tools, static function ( $n ) { return ! wp_has_ability( $n ); } ) );
	check( 'legacy ability list stays at 43', 43 === count( WPCMCP_Abilities::tool_names() ) );
	check( 'legacy tools are still in the direct tool list', array() === array_diff( WPCMCP_Abilities::tool_names(), $tools ) );
	foreach ( array( 'site-settings-update', 'astra-settings-update' ) as $slug ) {
		$schema = wp_get_ability( WPT_PREFIX . $slug )->get_input_schema();
		check( "$slug exposes closed schema and guard fields", false === $schema['additionalProperties'] && isset( $schema['properties']['confirm'], $schema['properties']['dry_run'], $schema['properties']['expected_state_hash'] ) );
		check( "$slug input schema rejects unknown top-level fields", is_wp_error( wp_get_ability( WPT_PREFIX . $slug )->execute( array( 'settings' => array( 'blogname' => 'X' ), 'extra' => true, 'dry_run' => true ) ) ) );
	}
	finish();
}
