<?php
/** RM3: the direct /mcp server lists the Rank Math tools, skips missing modules, and keeps the legacy 43. */
namespace WP\MCP\Core { class McpAdapter {} }
namespace WP\MCP\Transport { class HttpTransport {} }
namespace {
	require dirname( __DIR__ ) . '/lib/harness.php';
	function __return_true() { return true; }
	need( 'includes/class-wpcmcp-module-registry.php' );
	require WPT_PLUGIN . '/wp-control-mcp.php';
	do_action( 'init' ); do_action( 'wp_abilities_api_categories_init' ); do_action( 'wp_abilities_api_init' );
	$adapter = new class() { public $a = array(); public function create_server( ...$x ) { $this->a = $x; } };
	WPCMCP_Plugin::instance()->register_mcp_server( $adapter );
	$tools = $adapter->a[9] ?? array();
	$p     = WPT_PREFIX;
	$mine  = array( 'seo-content-get', 'seo-content-update', 'rank-math-modules-list', 'rank-math-module-set', 'rank-math-redirections-list', 'rank-math-redirection-create', 'rank-math-redirection-update', 'rank-math-redirection-delete', 'rank-math-404-list' );
	foreach ( $mine as $n ) { check( "$n is listed", in_array( $p . $n, $tools, true ), $tools ); }
	foreach ( array( 'rank-math-settings-get', 'rank-math-settings-update' ) as $n ) { check( "$n is listed only when registered", wp_has_ability( $p . $n ) === in_array( $p . $n, $tools, true ) ); }
	check( 'no tool is listed twice', count( $tools ) === count( array_unique( $tools ) ) );
	check( 'every listed tool exists', array() === array_filter( $tools, static function ( $n ) { return ! wp_has_ability( $n ); } ), $tools );
	check( 'the legacy list stays 43', 43 === count( WPCMCP_Abilities::tool_names() ) );
	check( 'legacy tools are still served', array() === array_diff( WPCMCP_Abilities::tool_names(), $tools ) );
	wp_register_ability( $p . 'rank-math-settings-get', array( 'label' => 'x', 'description' => 'x', 'category' => 'c', 'execute_callback' => '__return_true', 'permission_callback' => '__return_true' ) );
	WPCMCP_Plugin::instance()->register_mcp_server( $adapter );
	check( 'a registered T1B tool is listed', in_array( $p . 'rank-math-settings-get', $adapter->a[9], true ) );
	foreach ( array( 'seo-content-update', 'rank-math-module-set', 'rank-math-redirection-create' ) as $n ) {
		$s = wp_get_ability( $p . $n )->get_input_schema();
		check( "$n has a closed schema with confirm", false === $s['additionalProperties'] && isset( $s['properties']['confirm'] ) );
	}
	foreach ( array( 'seo-get-meta', 'seo-update-meta' ) as $n ) { check( "$n stays registered", wp_has_ability( $p . $n ) ); }
	check( 'the page update tool accepts the new fields', isset( wp_get_ability( $p . 'seo-update-meta' )->get_input_schema()['properties']['robots'] ) );
	finish();
}

