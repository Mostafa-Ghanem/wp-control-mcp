<?php
/**
 * Acceptance checks for UP1: GitHub auto-updater via YahnisElsts/plugin-update-checker v5.
 */
require_once dirname( __DIR__ ) . '/lib/harness.php';

$root        = dirname( __DIR__, 2 );
$plugin_file = WPT_PLUGIN . '/wp-control-mcp.php';
$updater_php = WPT_PLUGIN . '/includes/class-wpcmcp-updater.php';
$puc_dir     = WPT_PLUGIN . '/plugin-update-checker';
$puc_loader  = $puc_dir . '/plugin-update-checker.php';

/* ---- 1. Vendored PUC structure & cleanliness ---- */
check( 'vendored plugin-update-checker loader exists', is_file( $puc_loader ) );
check( 'no nested .git directory or file inside plugin-update-checker', ! file_exists( $puc_dir . '/.git' ) );
check( 'updater helper file exists', is_file( $updater_php ) );

$main_src    = (string) file_get_contents( $plugin_file );
$updater_src = (string) file_get_contents( $updater_php );

check( 'main plugin file requires class-wpcmcp-updater.php', false !== strpos( $main_src, 'includes/class-wpcmcp-updater.php' ) );
check( 'main plugin file boots WPCMCP_Updater', false !== strpos( $main_src, 'WPCMCP_Updater::boot()' ) );

/* ---- 2. No hardcoded tokens or secrets ---- */
$secret_pattern = '/\b(ghp_[A-Za-z0-9_]{10,}|github_pat_[A-Za-z0-9_]{10,}|gho_[A-Za-z0-9_]{10,}|ghs_[A-Za-z0-9_]{10,}|ghu_[A-Za-z0-9_]{10,}|Bearer\s+[A-Za-z0-9_\-\.]{10,})\b/';
check( 'wp-control-mcp.php contains no hardcoded GitHub tokens', 0 === preg_match( $secret_pattern, $main_src ) );
check( 'class-wpcmcp-updater.php contains no hardcoded GitHub tokens', 0 === preg_match( $secret_pattern, $updater_src ) );
check( 'class-wpcmcp-updater.php references WPCMCP_GITHUB_TOKEN constant', false !== strpos( $updater_src, 'WPCMCP_GITHUB_TOKEN' ) );

/* ---- 3. PHP 7.4+ syntax checks ---- */
$lint_files = array( $plugin_file, $updater_php, $puc_loader );
$lint_ok    = true;
$lint_err   = array();
foreach ( $lint_files as $lf ) {
	$out    = array();
	$status = 0;
	exec( escapeshellarg( PHP_BINARY ) . ' -l ' . escapeshellarg( $lf ) . ' 2>&1', $out, $status );
	if ( 0 !== $status ) {
		$lint_ok    = false;
		$lint_err[] = basename( $lf ) . ': ' . implode( ' ', $out );
	}
}
check( 'updater and plugin entry files pass php -l', $lint_ok, $lint_err );
check( 'updater helper avoids PHP 8.0+ only keywords (match, readonly, enum)', 0 === preg_match( '/\b(match\s*\(|readonly\s+|enum\s+\w+)/', $updater_src ) );

/* ---- 4. Graceful no-op in CLI/stub environment without WP HTTP/WP_PLUGIN_DIR ---- */
if ( ! defined( 'WPCMCP_FILE' ) ) {
	define( 'WPCMCP_FILE', $plugin_file );
}
if ( ! defined( 'WPCMCP_DIR' ) ) {
	define( 'WPCMCP_DIR', trailingslashit( WPT_PLUGIN ) );
}
require_once $updater_php;

check( 'WPCMCP_Updater::boot() returns null cleanly when WP HTTP/WP_PLUGIN_DIR are absent', null === WPCMCP_Updater::boot() );

/* ---- 5. Full PUC v5 wiring with minimal WordPress stubs ---- */
if ( ! defined( 'WP_DEBUG' ) ) {
	define( 'WP_DEBUG', false );
}
if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
	define( 'WP_PLUGIN_DIR', dirname( WPT_PLUGIN ) );
}
if ( ! defined( 'WPMU_PLUGIN_DIR' ) ) {
	define( 'WPMU_PLUGIN_DIR', dirname( WPT_PLUGIN ) );
}
if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = array() ) {
		return new WP_Error( 'up1_stub', 'network disabled in unit test' );
	}
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
}
if ( ! function_exists( 'wp_normalize_path' ) ) {
	function wp_normalize_path( $path ) {
		return str_replace( '\\', '/', $path );
	}
}
if ( ! function_exists( 'plugin_basename' ) ) {
	function plugin_basename( $file ) {
		return 'wp-control-mcp/wp-control-mcp.php';
	}
}
if ( ! function_exists( 'register_deactivation_hook' ) ) {
	function register_deactivation_hook( $file, $callback ) {
	}
}
if ( ! function_exists( 'did_action' ) ) {
	function did_action( $hook_name ) {
		return 0;
	}
}
if ( ! function_exists( 'get_site_option' ) ) {
	function get_site_option( $option, $default = false ) {
		return $default;
	}
}
if ( ! function_exists( 'is_multisite' ) ) {
	function is_multisite() {
		return false;
	}
}
if ( ! function_exists( 'wp_next_scheduled' ) ) {
	function wp_next_scheduled( $hook ) {
		return false;
	}
}
if ( ! function_exists( 'wp_schedule_event' ) ) {
	function wp_schedule_event( $timestamp, $recurrence, $hook ) {
		return true;
	}
}
if ( ! function_exists( 'wp_clear_scheduled_hook' ) ) {
	function wp_clear_scheduled_hook( $hook ) {
		return 0;
	}
}
if ( ! function_exists( 'get_bloginfo' ) ) {
	function get_bloginfo( $show = '' ) {
		return '6.9';
	}
}
if ( ! function_exists( 'apply_filters_deprecated' ) ) {
	function apply_filters_deprecated( $hook_name, $args, $version, $replacement = '' ) {
		return $args[0];
	}
}

$checker = WPCMCP_Updater::boot();
check( 'PUC v5 PucFactory class loads cleanly', class_exists( 'YahnisElsts\\PluginUpdateChecker\\v5\\PucFactory' ) );
check( 'WPCMCP_Updater::boot() returns a live PUC PluginUpdateChecker', is_object( $checker ) && false !== strpos( get_class( $checker ), 'PluginUpdateChecker' ), is_object( $checker ) ? get_class( $checker ) : $checker );
check( 'updater slug is wp-control-mcp', is_object( $checker ) && 'wp-control-mcp' === $checker->slug, is_object( $checker ) ? $checker->slug : null );

$read_prop = static function ( $obj, $prop ) {
	$ref = new ReflectionObject( $obj );
	while ( $ref && ! $ref->hasProperty( $prop ) ) {
		$ref = $ref->getParentClass();
	}
	if ( ! $ref ) {
		return null;
	}
	$p = $ref->getProperty( $prop );
	$p->setAccessible( true );
	return $p->getValue( $obj );
};

$branch = is_object( $checker ) ? $read_prop( $checker, 'branch' ) : null;
check( 'updater branch is main', 'main' === $branch, $branch );

$api = is_object( $checker ) && method_exists( $checker, 'getVcsApi' ) ? $checker->getVcsApi() : null;
check( 'VCS API is GitHubApi', is_object( $api ) && false !== strpos( get_class( $api ), 'GitHubApi' ), is_object( $api ) ? get_class( $api ) : $api );
check( 'repository URL points to Mostafa-Ghanem/wp-control-mcp', is_object( $api ) && 'https://github.com/Mostafa-Ghanem/wp-control-mcp/' === $api->getRepositoryUrl(), is_object( $api ) ? $api->getRepositoryUrl() : null );

$assets_enabled = is_object( $api ) ? $read_prop( $api, 'releaseAssetsEnabled' ) : null;
$asset_regex    = is_object( $api ) ? $read_prop( $api, 'assetFilterRegex' ) : null;
$asset_pref     = is_object( $api ) ? $read_prop( $api, 'releaseAssetPreference' ) : null;

check( 'GitHub release assets are enabled', true === $assets_enabled, $assets_enabled );
check( 'release asset filter matches wp-control-mcp.zip and rejects checksums/tarballs', is_string( $asset_regex ) && 1 === preg_match( $asset_regex, 'wp-control-mcp.zip' ) && 0 === preg_match( $asset_regex, 'wp-control-mcp.zip.sha256' ) && 0 === preg_match( $asset_regex, 'source.tar.gz' ), $asset_regex );
check( 'release asset preference requires release assets (no raw repo tarball fallback)', is_object( $api ) && $api::REQUIRE_RELEASE_ASSETS === $asset_pref, $asset_pref );
$strategies = null;
if ( is_object( $api ) ) {
	$method = new ReflectionMethod( $api, 'getUpdateDetectionStrategies' );
	$method->setAccessible( true );
	$strategies = array_keys( apply_filters( $checker->getUniqueName( 'vcs_update_detection_strategies' ), $method->invoke( $api, 'main' ), 'wp-control-mcp' ) );
}
check( 'updates come from releases only, never from a tag or branch archive', array( $api::STRATEGY_LATEST_RELEASE ) === $strategies, $strategies );
check( 'authentication is disabled by default when WPCMCP_GITHUB_TOKEN is not defined', is_object( $api ) && false === $api->isAuthenticationEnabled() );

/* ---- 6. Optional WPCMCP_GITHUB_TOKEN authentication ---- */
define( 'WPCMCP_GITHUB_TOKEN', 'up1-synthetic-test-token' );
$authed_checker = WPCMCP_Updater::boot( true );
$authed_api     = is_object( $authed_checker ) ? $authed_checker->getVcsApi() : null;
$stored_token   = is_object( $authed_api ) ? $read_prop( $authed_api, 'accessToken' ) : null;

check( 'WPCMCP_GITHUB_TOKEN enables GitHub API authentication', is_object( $authed_api ) && true === $authed_api->isAuthenticationEnabled() );
check( 'WPCMCP_GITHUB_TOKEN value is forwarded to GitHubApi', 'up1-synthetic-test-token' === $stored_token, $stored_token );

/* ---- 7. Release ZIP workflow sanity ---- */
$workflow_path = $root . '/.github/workflows/release-zip.yml';
$workflow_src  = is_file( $workflow_path ) ? (string) file_get_contents( $workflow_path ) : '';
check( 'release-zip.yml workflow exists', '' !== $workflow_src );
check( 'release-zip.yml builds wp-control-mcp.zip and sha256 checksum', false !== strpos( $workflow_src, 'wp-control-mcp.zip' ) && false !== strpos( $workflow_src, 'wp-control-mcp.zip.sha256' ) );
check( 'release-zip.yml scopes contents: write to release job', false !== strpos( $workflow_src, 'contents: read' ) && false !== strpos( $workflow_src, 'contents: write' ) );
check( 'release-zip.yml does not pipe the archive list into grep -q, which fails at random under pipefail', false === strpos( $workflow_src, 'echo "$ZIP_LIST" | grep' ) );
$verify_src = (string) file_get_contents( $root . '/.github/workflows/verify.yml' );
check( 'verify.yml runs on release branches', false !== strpos( $verify_src, "'release/**'" ) );

finish();
