<?php
/** T1/T3: the direct /mcp server and the /meta server serve the same eight abilities, with every real module loaded. */

namespace WP\MCP\Core { class McpAdapter {} }
namespace WP\MCP\Transport { class HttpTransport {} }
namespace WP\MCP\Infrastructure\ErrorHandling { class ErrorLogMcpErrorHandler {} }
namespace WP\MCP\Infrastructure\Observability { class NullMcpObservabilityHandler {} }
namespace {
	require dirname( __DIR__ ) . '/lib/harness.php';

	function __return_true() { return true; }
	function get_template() { return 'astra'; }
	function wp_get_theme( $s = null ) { return new class() { public function get( $k ) { return '4.14.5'; } }; }
	class Astra_Theme_Options { public static function refresh() {} }

	need( 'includes/class-wpcmcp-module-registry.php' );
	require WPT_PLUGIN . '/wp-control-mcp.php';
	do_action( 'init' );
	do_action( 'wp_abilities_api_categories_init' );

	$adapter = new class() {
		public $servers = array();
		public function create_server( ...$args ) { $this->servers[ $args[2] ] = $args; return $this; }
	};
	$want = array( 'site-settings-get', 'site-settings-update', 'astra-settings-get', 'astra-settings-update', 'wpml-strings-search', 'wpml-string-translate', 'wpml-menu-translations-get', 'wpml-menu-link' );
	$full = array_map( static function ( $n ) { return WPT_PREFIX . $n; }, $want );

	WPCMCP_Plugin::instance()->register_mcp_server( $adapter );
	check( 'none of the eight is listed before the abilities are registered', array() === array_intersect( $full, $adapter->servers['mcp'][9] ) );

	do_action( 'wp_abilities_api_init' );
	WPCMCP_Plugin::instance()->register_mcp_server( $adapter );
	WPCMCP_Meta_Tools::register_mcp_server( $adapter );
	$tools = $adapter->servers['mcp'][9];
	check( 'every module loads', array() === WPCMCP_Module_Registry::errors(), WPCMCP_Module_Registry::errors() );
	check( 'the eight come from the real modules', array() === array_diff( $full, array_keys( WPCMCP_Module_Registry::definitions() ) ) );
	check( '/mcp lists the eight', array() === array_diff( $full, $tools ), $tools );
	check( 'no direct tool is listed twice', count( $tools ) === count( array_unique( $tools ) ) );
	check( 'every directly listed ability is registered', array() === array_filter( $tools, static function ( $n ) { return ! wp_has_ability( $n ); } ) );
	check( 'legacy ability list stays at 43', 43 === count( WPCMCP_Abilities::tool_names() ) );
	check( 'legacy tools are still in the direct tool list', array() === array_diff( WPCMCP_Abilities::tool_names(), $tools ) );
	check( '/meta keeps its three tools', 3 === count( $adapter->servers['meta'][9] ), $adapter->servers['meta'][9] );

	register_post_type( 'page', array( 'public' => true, 'show_ui' => true ) );
	wps_post( 10, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
	update_option( 'blogname', 'Title' );
	update_option( 'astra-settings', array( 'body-font-weight' => '400' ) );

	/* The outcome of a call: its data, or its error code and status. */
	function outcome_direct( $slug, $args ) {
		$r = wp_get_ability( WPT_PREFIX . $slug )->execute( $args );
		return json_encode( is_wp_error( $r ) ? array( $r->get_error_code(), err( $r, 'status' ) ) : $r );
	}
	function outcome_meta( $slug, $args ) {
		$r = call( 'tools-execute', array( 'calls' => array( array( 'name' => WPT_PREFIX . $slug, 'arguments' => $args ) ) ) );
		if ( is_wp_error( $r ) ) { return 'batch ' . $r->get_error_code(); }
		$r = $r['results'][0];
		return json_encode( 'ok' === $r['status'] ? $r['data'] : array( $r['error']['code'], $r['error']['data']['status'] ?? null ) );
	}
	$calls = array(
		'site-settings-get'          => array(),
		'site-settings-update'       => array( 'settings' => array( 'blogname' => 'Other' ), 'dry_run' => true ),
		'astra-settings-get'         => array(),
		'astra-settings-update'      => array( 'settings' => array( 'body-font-weight' => '700' ), 'dry_run' => true ),
		'wpml-strings-search'        => array(),
		'wpml-string-translate'      => array( 'string_id' => 1, 'language' => 'ar', 'value' => 'x', 'dry_run' => true ),
		'wpml-menu-translations-get' => array( 'menu_id' => 10 ),
		'wpml-menu-link'             => array( 'source_menu_id' => 10, 'menu_id' => 20, 'language' => 'ar', 'dry_run' => true ),
	);
	foreach ( $calls as $slug => $args ) {
		$ability = wp_get_ability( WPT_PREFIX . $slug );
		$got     = call( 'tools-get-schemas', array( 'names' => array( WPT_PREFIX . $slug ) ) );
		$item    = $got['items'][0] ?? array();
		// /meta writes empty property lists as {}, so compare them as decoded JSON.
		$same = static function ( $a, $b ) { return json_decode( json_encode( $a ), true ) === json_decode( json_encode( $b ), true ); };
		check( "$slug: /meta returns both schemas of the ability", $same( $ability->get_input_schema(), $item['input_schema'] ?? null ) && $same( $ability->get_output_schema(), $item['output_schema'] ?? null ), $item );
		check( "$slug: the input schema is closed", false === $ability->get_input_schema()['additionalProperties'] );
		$found = call( 'tools-search', array( 'query' => str_replace( '-', ' ', $slug ), 'limit' => 20 ) );
		check( "$slug: /meta finds it", in_array( WPT_PREFIX . $slug, array_column( $found['items'] ?? array(), 'name' ), true ), $found );

		$direct = outcome_direct( $slug, $args );
		check( "$slug: the same call gives the same outcome", $direct === outcome_meta( $slug, $args ), array( $direct, outcome_meta( $slug, $args ) ) );
		check( "$slug: the outcome is the real one", 0 === strpos( $slug, 'wpml-' ) ? '["wpcmcp_wpml_inactive",409]' === $direct : false !== strpos( $direct, 'state_hash' ), $direct );
		$bad = $args + array( 'extra' => 1 );
		check( "$slug: both refuse an unknown argument", false !== strpos( outcome_direct( $slug, $bad ), 'ability_invalid_input' ) && outcome_direct( $slug, $bad ) === outcome_meta( $slug, $bad ) );

		$cap = WPCMCP_Module_Registry::definitions()[ WPT_PREFIX . $slug ]['capability'];
		$GLOBALS['wps']['denied'] = array( $cap );
		$hidden = call( 'tools-get-schemas', array( 'names' => array( WPT_PREFIX . $slug ) ) );
		check( "$slug: both refuse a user without $cap", false !== strpos( outcome_direct( $slug, $args ), 'ability_invalid_permissions' ) && false !== strpos( outcome_meta( $slug, $args ), 'ability_invalid_permissions' ) && array( WPT_PREFIX . $slug ) === ( $hidden['not_found'] ?? null ) );
		$GLOBALS['wps']['denied'] = array();
	}
	/* v1.4: the two new Rank Math tools, from their real modules. */
	foreach ( array( 'rank-math-seo-audit' => array( 'per_page' => 5 ), 'rank-math-indexnow-submit' => array( 'post_ids' => array( 10 ), 'dry_run' => true ) ) as $slug => $args ) {
		$definition = WPCMCP_Module_Registry::definitions()[ WPT_PREFIX . $slug ] ?? array();
		check( "$slug: listed on /mcp from its real module", in_array( WPT_PREFIX . $slug, $tools, true ) && 'manage_options' === ( $definition['capability'] ?? '' ) );
		$found = call( 'tools-search', array( 'query' => str_replace( '-', ' ', $slug ), 'limit' => 20 ) );
		check( "$slug: /meta finds it", in_array( WPT_PREFIX . $slug, array_column( $found['items'] ?? array(), 'name' ), true ), $found );
		check( "$slug: the same call gives the same outcome", outcome_direct( $slug, $args ) === outcome_meta( $slug, $args ), array( outcome_direct( $slug, $args ), outcome_meta( $slug, $args ) ) );
		$bad = $args + array( 'extra' => 1 );
		check( "$slug: both refuse an unknown argument", false !== strpos( outcome_direct( $slug, $bad ), 'ability_invalid_input' ) && outcome_direct( $slug, $bad ) === outcome_meta( $slug, $bad ) );
	}
	$GLOBALS['wps']['denied'] = array( 'edit_theme_options' );
	foreach ( array( 'astra-settings-get', 'astra-settings-update' ) as $slug ) {
		check( "$slug: both refuse a user without edit_theme_options", '["wpcmcp_astra_settings_forbidden",403]' === outcome_direct( $slug, $calls[ $slug ] ) && outcome_direct( $slug, $calls[ $slug ] ) === outcome_meta( $slug, $calls[ $slug ] ) );
	}
	$GLOBALS['wps']['denied'] = array();
	foreach ( array( 'site-settings-update', 'astra-settings-update', 'wpml-string-translate', 'wpml-menu-link' ) as $slug ) {
		$p = wp_get_ability( WPT_PREFIX . $slug )->get_input_schema()['properties'];
		check( "$slug has the guard fields", isset( $p['confirm'], $p['dry_run'], $p['expected_state_hash'] ) );
	}

	/* A write through /meta, with the confirm and hash inside its arguments. */
	$patch = array( 'settings' => array( 'blogname' => 'By meta' ) );
	check( '/meta does not apply without confirm', '["wpcmcp_confirmation_required",400]' === outcome_meta( 'site-settings-update', $patch ), outcome_meta( 'site-settings-update', $patch ) );
	$dry = json_decode( outcome_direct( 'site-settings-update', $patch + array( 'dry_run' => true ) ), true );
	$r   = json_decode( outcome_meta( 'site-settings-update', $patch + array( 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) ), true );
	check( 'a hash from /mcp works for a write through /meta', true === ( $r['applied'] ?? null ) && 'By meta' === get_option( 'blogname' ), $r );

	/* A module that is absent takes only its own tools away. */
	foreach ( array( 'wpml-strings-search', 'wpml-string-translate' ) as $slug ) { unset( $GLOBALS['wps']['abilities'][ WPT_PREFIX . $slug ] ); }
	WPCMCP_Plugin::instance()->register_mcp_server( $adapter );
	check( 'an absent module is left out of /mcp', array( WPT_PREFIX . 'wpml-strings-search', WPT_PREFIX . 'wpml-string-translate' ) === array_values( array_diff( $tools, $adapter->servers['mcp'][9] ) ) );
	finish();
}
