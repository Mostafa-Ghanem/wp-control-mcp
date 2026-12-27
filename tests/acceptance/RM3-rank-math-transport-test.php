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
	$mine  = array( 'seo-content-get', 'seo-content-update', 'rank-math-modules-list', 'rank-math-module-set', 'rank-math-indexnow-submit', 'rank-math-redirections-list', 'rank-math-redirection-create', 'rank-math-redirection-update', 'rank-math-redirection-delete', 'rank-math-404-list' );
	foreach ( $mine as $n ) { check( "$n is listed", in_array( $p . $n, $tools, true ), $tools ); }
	foreach ( array( 'rank-math-settings-get', 'rank-math-settings-update', 'rank-math-seo-audit' ) as $n ) { check( "$n is listed only when registered", wp_has_ability( $p . $n ) === in_array( $p . $n, $tools, true ) ); }
	check( 'no tool is listed twice', count( $tools ) === count( array_unique( $tools ) ) );
	check( 'every listed tool exists', array() === array_filter( $tools, static function ( $n ) { return ! wp_has_ability( $n ); } ), $tools );
	check( 'the legacy list stays 43', 43 === count( WPCMCP_Abilities::tool_names() ) );
	check( 'legacy tools are still served', array() === array_diff( WPCMCP_Abilities::tool_names(), $tools ) );
	wp_register_ability( $p . 'rank-math-settings-get', array( 'label' => 'x', 'description' => 'x', 'category' => 'c', 'execute_callback' => '__return_true', 'permission_callback' => '__return_true' ) );
	wp_register_ability( $p . 'rank-math-seo-audit', array( 'label' => 'x', 'description' => 'x', 'category' => 'c', 'execute_callback' => '__return_true', 'permission_callback' => '__return_true' ) );
	WPCMCP_Plugin::instance()->register_mcp_server( $adapter );
	check( 'a registered T1B tool is listed', in_array( $p . 'rank-math-settings-get', $adapter->a[9], true ) );
	check( 'a registered T3 audit tool is listed', in_array( $p . 'rank-math-seo-audit', $adapter->a[9], true ) );
	foreach ( array( 'seo-content-update', 'rank-math-module-set', 'rank-math-indexnow-submit', 'rank-math-redirection-create' ) as $n ) {
		$ab = wp_get_ability( $p . $n );
		$s  = $ab ? $ab->get_input_schema() : array();
		check( "$n has a closed schema with confirm", isset( $s['additionalProperties'] ) && false === $s['additionalProperties'] && isset( $s['properties']['confirm'] ) );
	}
	/* Meta-tools search, get-schemas, and execute discovery for rank-math-indexnow-submit. */
	$search = call( 'tools-search', array( 'query' => 'indexnow', 'limit' => 5 ) );
	$found  = array_column( is_array( $search ) && isset( $search['items'] ) ? $search['items'] : array(), 'name' );
	check( 'tools-search discovers rank-math-indexnow-submit', in_array( $p . 'rank-math-indexnow-submit', $found, true ), $search );
	$schemas = call( 'tools-get-schemas', array( 'names' => array( $p . 'rank-math-indexnow-submit' ) ) );
	check( 'tools-get-schemas returns rank-math-indexnow-submit', 1 === count( $schemas['items'] ?? array() ) && 'write' === ( $schemas['items'][0]['mode'] ?? '' ), $schemas );
	$exec = call( 'tools-execute', array( 'calls' => array( array( 'name' => $p . 'rank-math-indexnow-submit', 'arguments' => array( 'post_ids' => array( 1 ) ) ) ) ) );
	check( 'tools-execute invokes rank-math-indexnow-submit and enforces gates', 1 === ( $exec['executed'] ?? 0 ) && 'error' === ( $exec['results'][0]['status'] ?? '' ), $exec );
	foreach ( array( 'seo-get-meta', 'seo-update-meta' ) as $n ) { check( "$n stays registered", wp_has_ability( $p . $n ) ); }
	check( 'the page update tool accepts the new fields', isset( wp_get_ability( $p . 'seo-update-meta' )->get_input_schema()['properties']['robots'] ) );
	finish();
}

