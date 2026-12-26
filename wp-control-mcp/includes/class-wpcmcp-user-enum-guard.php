<?php

defined( 'ABSPATH' ) || exit;

/**
 * Runtime protection against anonymous user enumeration.
 *
 * Hooks are always attached but do nothing until the stored setting is enabled
 * through the security-restrict-user-enumeration ability.
 */
final class WPCMCP_User_Enum_Guard {
	const OPTION         = 'wpcmcp_user_enumeration';
	const NEVER_MODIFIED = '0000-00-00 00:00:00';

	public static function boot() {
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'block_anonymous_rest_users' ), PHP_INT_MAX, 3 );
		add_filter( 'wp_sitemaps_add_provider', array( __CLASS__, 'remove_users_sitemap' ), PHP_INT_MAX, 2 );
		// Before WP_Sitemaps::render_sitemaps() at 10, which returns without a 404 when a provider is missing.
		add_action( 'template_redirect', array( __CLASS__, 'send_users_sitemap_404' ), 9 );
	}

	public static function state() {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();
		return array(
			'enabled'      => ! empty( $stored['enabled'] ),
			'modified_gmt' => ! empty( $stored['modified_gmt'] ) ? (string) $stored['modified_gmt'] : self::NEVER_MODIFIED,
		);
	}

	public static function is_enabled() {
		$state = self::state();
		return $state['enabled'];
	}

	/** Only anonymous requests are ever restricted. */
	private static function applies() {
		return self::is_enabled() && ! is_user_logged_in();
	}

	public static function hooks_active() {
		return false !== has_filter( 'rest_request_before_callbacks', array( __CLASS__, 'block_anonymous_rest_users' ) )
			&& false !== has_filter( 'wp_sitemaps_add_provider', array( __CLASS__, 'remove_users_sitemap' ) )
			&& false !== has_action( 'template_redirect', array( __CLASS__, 'send_users_sitemap_404' ) );
	}

	/**
	 * Core matches routes case-insensitively, so this must too. Any authenticated
	 * request passes through to core's own permission checks (block editor included).
	 */
	public static function block_anonymous_rest_users( $response, $handler, $request ) {
		if ( is_wp_error( $response ) || ! self::applies() ) { return $response; }
		if ( ! preg_match( '#^/wp/v2/users(?:[/\s]|$)#i', (string) $request->get_route() ) ) { return $response; }
		return new WP_Error( 'wpcmcp_user_enumeration_restricted', __( 'Authentication is required to access users.', 'wp-control-mcp' ), array( 'status' => 401 ) );
	}

	/** Core adds providers on init, after WordPress has identified the current user. */
	public static function remove_users_sitemap( $provider, $name ) {
		return 'users' === $name && self::applies() ? false : $provider;
	}

	public static function send_users_sitemap_404() {
		global $wp_query;
		if ( 'users' !== get_query_var( 'sitemap' ) || ! self::applies() ) { return; }
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}
}
