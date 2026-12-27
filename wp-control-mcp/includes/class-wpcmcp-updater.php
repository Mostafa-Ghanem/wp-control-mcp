<?php
/**
 * GitHub auto-updater wiring via YahnisElsts/plugin-update-checker v5.
 *
 * Uses GitHub Release assets (wp-control-mcp.zip) rather than raw repository
 * archives because the plugin lives inside the wp-control-mcp/ subdirectory.
 *
 * @package Grenada_WP_Control
 */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Updater {
	const REPO_URL    = 'https://github.com/Mostafa-Ghanem/wp-control-mcp/';
	const SLUG        = 'wp-control-mcp';
	const BRANCH      = 'main';
	const ASSET_REGEX = '/^wp-control-mcp\.zip$/';

	/**
	 * Active PUC update checker instance, or null when not booted.
	 *
	 * @var object|null
	 */
	private static $checker = null;

	/**
	 * Initialize the GitHub update checker when running inside a full WordPress environment.
	 *
	 * @param bool $force Rebuild the checker instance even if already initialized.
	 * @return object|null Update checker instance, or null when skipped.
	 */
	public static function boot( $force = false ) {
		if ( null !== self::$checker && ! $force ) {
			return self::$checker;
		}

		if ( ! self::can_boot() ) {
			return null;
		}

		$puc_file = WPCMCP_DIR . 'plugin-update-checker/plugin-update-checker.php';
		if ( ! file_exists( $puc_file ) ) {
			return null;
		}

		require_once $puc_file;

		$factory_class = 'YahnisElsts\\PluginUpdateChecker\\v5\\PucFactory';
		if ( ! class_exists( $factory_class ) ) {
			return null;
		}

		$updater = $factory_class::buildUpdateChecker(
			self::REPO_URL,
			WPCMCP_FILE,
			self::SLUG
		);

		$updater->setBranch( self::BRANCH );

		$api = $updater->getVcsApi();
		if ( is_object( $api ) && method_exists( $api, 'enableReleaseAssets' ) ) {
			$api->enableReleaseAssets( self::ASSET_REGEX, $api::REQUIRE_RELEASE_ASSETS );
		}

		// Without this, a release whose ZIP is not attached yet falls back to the tag or branch archive, which has the repository layout.
		$updater->addFilter(
			'vcs_update_detection_strategies',
			static function ( $strategies ) {
				return array_intersect_key( (array) $strategies, array( 'latest_release' => true ) );
			}
		);

		if ( defined( 'WPCMCP_GITHUB_TOKEN' ) && is_string( WPCMCP_GITHUB_TOKEN ) ) {
			$token = trim( WPCMCP_GITHUB_TOKEN );
			if ( '' !== $token ) {
				$updater->setAuthentication( $token );
			}
		}

		self::$checker = $updater;
		return self::$checker;
	}

	/**
	 * Return the active update checker instance, if booted.
	 *
	 * @return object|null
	 */
	public static function checker() {
		return self::$checker;
	}

	/**
	 * Guard against running in minimal CLI/stub test environments without WordPress HTTP/plugin APIs.
	 *
	 * @return bool
	 */
	private static function can_boot() {
		return defined( 'ABSPATH' )
			&& defined( 'WPCMCP_DIR' )
			&& defined( 'WPCMCP_FILE' )
			&& defined( 'WP_PLUGIN_DIR' )
			&& function_exists( 'wp_remote_get' )
			&& function_exists( 'wp_parse_url' )
			&& function_exists( 'plugin_basename' )
			&& function_exists( 'register_deactivation_hook' )
			&& function_exists( 'did_action' );
	}
}
