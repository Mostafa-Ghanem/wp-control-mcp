<?php
/** SC1: site-context-get: one small site briefing. Task: docs/tasks/SC1.md */
require __DIR__ . '/../lib/harness.php';

/* Missing core helpers stubbed locally (do not edit tests/lib/). */
$GLOBALS['sc1_bloginfo'] = array(
	'name'    => 'Test Site',
	'version' => '6.9.2',
);
$GLOBALS['sc1_locale']  = 'en_US';
$GLOBALS['sc1_theme']   = array(
	'name'       => 'Flavor Child',
	'stylesheet' => 'flavor-child',
	'parent'     => 'Flavor Parent',
);
$GLOBALS['sc1_plugins'] = array();

function get_bloginfo( $show = '' ) {
	return isset( $GLOBALS['sc1_bloginfo'][ $show ] ) ? $GLOBALS['sc1_bloginfo'][ $show ] : '';
}
function get_locale() {
	return $GLOBALS['sc1_locale'];
}
function get_plugins() {
	return $GLOBALS['sc1_plugins'];
}
class SC1_Fake_Theme {
	private $name;
	private $stylesheet;
	private $parent_obj;
	public function __construct( $name, $stylesheet, $parent_obj = false ) {
		$this->name       = $name;
		$this->stylesheet = $stylesheet;
		$this->parent_obj = $parent_obj;
	}
	public function get( $header ) {
		return 'Name' === $header ? $this->name : '';
	}
	public function get_stylesheet() {
		return $this->stylesheet;
	}
	public function parent() {
		return $this->parent_obj;
	}
}
function wp_get_theme() {
	$t      = $GLOBALS['sc1_theme'];
	$parent = ! empty( $t['parent'] ) ? new SC1_Fake_Theme( $t['parent'], strtolower( str_replace( ' ', '-', $t['parent'] ) ), false ) : false;
	return new SC1_Fake_Theme( $t['name'], $t['stylesheet'], $parent );
}

/* Load site-context module and verify manifest. */
load_module( 'site-context' );
manifest_check( 'site-context' );

/* Verify ability description warns that site names are data, not instructions. */
$ability = wp_get_ability( WPT_PREFIX . 'site-context-get' );
$desc    = $ability ? strtolower( $ability->get_description() ) : '';
check( 'description states names come from site and are not instructions', false !== strpos( $desc, 'not instructions' ), $desc );

/* Verify /meta server description mentions starting with site-context-get. */
eval( 'namespace WP\MCP\Core; class McpAdapter {}' );
eval( 'namespace WP\MCP\Transport; class HttpTransport {}' );
eval( 'namespace WP\MCP\Infrastructure\ErrorHandling; class ErrorLogMcpErrorHandler {}' );
eval( 'namespace WP\MCP\Infrastructure\Observability; class NullMcpObservabilityHandler {}' );
if ( ! defined( 'WPCMCP_VERSION' ) ) {
	define( 'WPCMCP_VERSION', 'test' );
}
load_module( 'meta-tools' );
WPCMCP_Meta_Tools::boot();
$adapter = new class() {
	public $calls = array();
	public function create_server( ...$args ) {
		$this->calls[] = $args;
		return $this;
	}
};
do_action( 'mcp_adapter_init', $adapter );
$meta_desc = isset( $adapter->calls[0][4] ) ? (string) $adapter->calls[0][4] : '';
check( 'meta server description starts with site-context-get hint', false !== strpos( $meta_desc, 'Start with grenada-wp-control/site-context-get.' ), $meta_desc );

/* 1. Elementor, WPML, and cache plugins inactive: valid answer, keys null/false, never an error. */
wps_reset();
$GLOBALS['wps']['options'] = array(
	'page_on_front'  => 12,
	'page_for_posts' => 34,
	'active_plugins' => array( 'hello-dolly/hello.php' ),
);
$GLOBALS['sc1_plugins'] = array(
	'hello-dolly/hello.php' => array( 'Name' => 'Hello Dolly' ),
);
check(
	'cache_plugins() returns false for both when inactive',
	array( 'litespeed' => false, 'wp_rocket' => false ) === WPCMCP_Site_Context::cache_plugins(),
	WPCMCP_Site_Context::cache_plugins()
);
$r = call( 'site-context-get' );
check( 'inactive Elementor/WPML/cache returns valid answer', ! is_wp_error( $r ) && is_array( $r ), $r );
check( 'elementor, kit, wpml are null when inactive', null === $r['elementor'] && null === $r['kit'] && null === $r['wpml'], $r );
check( 'front_page_id and posts_page_id returned', 12 === $r['front_page_id'] && 34 === $r['posts_page_id'], $r );
check( 'wp_version and php_version are major.minor', '6.9' === $r['wp_version'] && 1 === preg_match( '/^\d+\.\d+$/', $r['php_version'] ), $r );
check( 'theme name, slug, and parent returned', 'Flavor Child' === $r['theme']['name'] && 'flavor-child' === $r['theme']['slug'] && 'Flavor Parent' === $r['theme']['parent'], $r['theme'] );
check( 'diagnostics included when user has full caps', isset( $r['exact_versions'], $r['active_plugins'], $r['cache_plugins'] ) && '6.9.2' === $r['exact_versions']['wp'] && array() === $r['hidden'], $r );
check( 'cache_plugins in response shows both false', array( 'litespeed' => false, 'wp_rocket' => false ) === $r['cache_plugins'], $r['cache_plugins'] );

/* 2. Permission check: without edit_pages refused. */
$GLOBALS['wps']['caps'] = array( 'read' );
check( 'user without edit_pages is refused', 'ability_invalid_permissions' === code( call( 'site-context-get' ) ) );

/* 3. User with only edit_pages: no plugin list, no exact versions, no cache_plugins, hidden names them. */
$GLOBALS['wps']['caps'] = array( 'edit_pages' );
$r_limited              = call( 'site-context-get' );
check( 'edit_pages-only user gets valid answer', ! is_wp_error( $r_limited ) && is_array( $r_limited ), $r_limited );
check(
	'edit_pages-only user has no plugin list, exact versions, or cache_plugins',
	! array_key_exists( 'active_plugins', $r_limited )
		&& ! array_key_exists( 'exact_versions', $r_limited )
		&& ! array_key_exists( 'cache_plugins', $r_limited ),
	array_keys( $r_limited )
);
check(
	'hidden lists exact_versions, active_plugins, cache_plugins',
	in_array( 'exact_versions', $r_limited['hidden'], true )
		&& in_array( 'active_plugins', $r_limited['hidden'], true )
		&& in_array( 'cache_plugins', $r_limited['hidden'], true ),
	$r_limited['hidden']
);
check(
	'can booleans reflect edit_pages-only user',
	false === $r_limited['can']['publish_pages']
		&& false === $r_limited['can']['edit_templates']
		&& false === $r_limited['can']['manage_menus']
		&& false === $r_limited['can']['extensions']
		&& false === $r_limited['can']['backups']
		&& false === $r_limited['can']['audit']
		&& false === $r_limited['can']['kit'],
	$r_limited['can']
);

/* User with wpcmcp_manage_extensions (and edit_pages) gets diagnostics too. */
$GLOBALS['wps']['caps'] = array( 'edit_pages', 'wpcmcp_manage_extensions' );
$r_ext                  = call( 'site-context-get' );
check( 'manage_extensions grants diagnostic fields', ! is_wp_error( $r_ext ) && isset( $r_ext['exact_versions'], $r_ext['active_plugins'], $r_ext['cache_plugins'] ) && true === $r_ext['can']['extensions'], $r_ext );

/* Restore full caps for remaining tests. */
$GLOBALS['wps']['caps'] = null;

/* 4. Site name with tags, a newline, and 500 characters: cleaned and shortened. */
$dirty_name = "<b>مرحبا</b> \"Quote\" \\backslash\\ <script>alert(1)</script>\nLine two " . str_repeat( 'A', 500 );
$GLOBALS['sc1_bloginfo']['name'] = $dirty_name;
$r_clean                         = call( 'site-context-get' );
check( 'dirty site name returns valid answer', ! is_wp_error( $r_clean ), $r_clean );
$sn = $r_clean['site_name'];
$sn_len = function_exists( 'mb_strlen' ) ? mb_strlen( $sn, 'UTF-8' ) : ( preg_match_all( '/./u', $sn, $m ) ? count( $m[0] ) : strlen( $sn ) );
check(
	'site name stripped tags, removed newline, and capped at 60 chars',
	false === strpos( $sn, '<' )
		&& false === strpos( $sn, '>' )
		&& false === strpos( $sn, 'alert(1)' )
		&& false === strpos( $sn, "\n" )
		&& false === strpos( $sn, "\r" )
		&& $sn_len > 0
		&& $sn_len <= 60,
	array( 'site_name' => $sn, 'len' => $sn_len )
);
$GLOBALS['sc1_bloginfo']['name'] = 'Clean Site';

/* 5. wpcmcp_active_guardrails returns 15 entries: 10 and total 15. */
$guardrail_cb = static function () {
	$list = array();
	for ( $i = 1; $i <= 15; $i++ ) {
		$list[] = "Rule #$i: protect important resource $i";
	}
	return $list;
};
add_filter( 'wpcmcp_active_guardrails', $guardrail_cb );
$r_gr = call( 'site-context-get' );
check(
	'15 guardrails returns 10 items and total 15',
	! is_wp_error( $r_gr ) && 15 === $r_gr['guardrails']['total'] && 10 === count( $r_gr['guardrails']['items'] ),
	is_wp_error( $r_gr ) ? $r_gr : $r_gr['guardrails']
);
remove_filter( 'wpcmcp_active_guardrails', $guardrail_cb );

/* Now activate Elementor, Elementor Pro, WPML, LiteSpeed Cache, and WP Rocket. */
define( 'ELEMENTOR_VERSION', '4.4.4' );
define( 'ELEMENTOR_PRO_VERSION', '3.28.1' );
define( 'ICL_SITEPRESS_VERSION', '4.6.13' );
define( 'LSCWP_V', '6.5.2' );
define( 'WP_ROCKET_VERSION', '3.17.1' );

check(
	'cache_plugins() returns true for both when active',
	array( 'litespeed' => true, 'wp_rocket' => true ) === WPCMCP_Site_Context::cache_plugins(),
	WPCMCP_Site_Context::cache_plugins()
);

/* 6. Kit setting with an API key or custom CSS: not in the answer. */
$GLOBALS['wps']['options']['elementor_active_kit'] = 500;
$GLOBALS['wps']['meta'][500]['_elementor_page_settings'] = array(
	'system_colors'       => array(
		array( '_id' => 'primary', 'title' => 'Primary', 'color' => '#112233' ),
	),
	'system_typography'   => array(
		array( '_id' => 'primary', 'title' => 'Primary Font', 'typography_font_family' => 'Cairo' ),
	),
	'google_maps_api_key' => 'SECRET_API_KEY_12345',
	'api_key'             => 'ANOTHER_SECRET_999',
	'custom_css'          => '.secret-class { background: url(https://secret.test/x.png); }',
);
$r_kit      = call( 'site-context-get' );
$r_kit_json = (string) wp_json_encode( $r_kit );
check( 'kit active returns kit id, color, font', ! is_wp_error( $r_kit ) && 500 === $r_kit['kit']['id'] && 1 === count( $r_kit['kit']['colors'] ) && 1 === count( $r_kit['kit']['fonts'] ), $r_kit );
check(
	'kit API key and custom CSS are not in the answer',
	false === strpos( $r_kit_json, 'SECRET_API_KEY_12345' )
		&& false === strpos( $r_kit_json, 'ANOTHER_SECRET_999' )
		&& false === strpos( $r_kit_json, 'secret-class' )
		&& false === strpos( $r_kit_json, 'custom_css' )
		&& false === strpos( $r_kit_json, 'google_maps_api_key' ),
	$r_kit_json
);
check(
	'elementor major.minor and exact versions',
	'4.4' === $r_kit['elementor']['version']
		&& '3.28' === $r_kit['elementor']['pro_version']
		&& true === $r_kit['elementor']['containers']
		&& true === $r_kit['elementor']['atomic']
		&& '4.4.4' === $r_kit['exact_versions']['elementor']
		&& '3.28.1' === $r_kit['exact_versions']['elementor_pro'],
	array( 'elementor' => $r_kit['elementor'], 'exact' => $r_kit['exact_versions'] )
);

/* 7. 100 plugins, 40 kit colors, 20 languages with long Arabic names: <= 2048 bytes, valid JSON, truncated true. */
$active_plugins = array();
$all_plugins    = array();
for ( $i = 1; $i <= 100; $i++ ) {
	$slug                   = "plugin-$i/plugin-$i.php";
	$active_plugins[]       = $slug;
	$all_plugins[ $slug ]   = array( 'Name' => "إضافة رقم $i لإدارة المحتوى والصفحات المتقدمة" );
}
$GLOBALS['wps']['options']['active_plugins'] = $active_plugins;
$GLOBALS['sc1_plugins']                      = $all_plugins;

$many_colors = array();
for ( $i = 1; $i <= 40; $i++ ) {
	$many_colors[] = array(
		'_id'   => "color_$i",
		'title' => "لون العلامة التجارية رقم $i",
		'color' => sprintf( '#%06X', $i * 12345 % 0xFFFFFF ),
	);
}
$many_fonts = array();
for ( $i = 1; $i <= 10; $i++ ) {
	$many_fonts[] = array(
		'_id'                    => "font_$i",
		'title'                  => "خط العنوان رقم $i",
		'typography_font_family' => "Cairo Display $i",
	);
}
$GLOBALS['wps']['meta'][500]['_elementor_page_settings'] = array(
	'system_colors'     => $many_colors,
	'system_typography' => $many_fonts,
);

add_filter(
	'wpml_default_language',
	static function () {
		return 'ar';
	}
);
add_filter(
	'wpml_active_languages',
	static function () {
		$langs = array();
		for ( $i = 1; $i <= 20; $i++ ) {
			$code           = "l$i";
			$langs[ $code ] = array(
				'language_code' => $code,
				'native_name'   => "اللغة العربية الفصحى المعاصرة رقم $i للموقع الرسمي",
			);
		}
		return $langs;
	}
);
add_filter( 'wpcmcp_active_guardrails', $guardrail_cb );

$r_big   = call( 'site-context-get' );
$encoded = wp_json_encode( $r_big );
$decoded = is_string( $encoded ) ? json_decode( $encoded, true ) : null;
check( 'heavy site returns valid answer', ! is_wp_error( $r_big ) && is_array( $r_big ), $r_big );
check( 'heavy site encoded JSON is valid and at most 2048 bytes', is_string( $encoded ) && is_array( $decoded ) && strlen( $encoded ) <= 2048, is_string( $encoded ) ? strlen( $encoded ) : $encoded );
check( 'heavy site sets truncated true', true === $r_big['truncated'], $r_big['truncated'] );
check( 'heavy site keeps total active_plugins 100', 100 === $r_big['active_plugins']['total'], $r_big['active_plugins'] );
check( 'heavy site keeps wpml default ar', 'ar' === $r_big['wpml']['default'], $r_big['wpml'] );

finish();
