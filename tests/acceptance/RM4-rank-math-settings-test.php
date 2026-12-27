<?php
/** RM4: guarded Rank Math settings adapter and read-only sitemap probe. */

namespace RankMath {
	final class Helper {
		public static $modules = array( 'sitemap', 'local-seo', '404-monitor', 'llms-txt' );
		public static $accessible_posts = array( 'post', 'page', 'our_products' );
		public static $accessible_taxonomies = array( 'category' );
		public static $business_types = array( 'Organization' => 'Organization', 'LocalBusiness' => 'Local Business', 'Store' => 'Store' );
		public static $phone_types = array( 'customer support' => 'Customer Service', 'sales' => 'Sales', 'technical support' => 'Technical Support' );
		public static $separators = array( '-' => '-', '|' => '|', '&raquo;' => '»' );
		private static $loaded = null;
		public static function is_module_active( $slug ) { return in_array( $slug, self::$modules, true ); }
		public static function get_accessible_post_types() { return self::$accessible_posts; }
		public static function get_accessible_taxonomies() { return self::$accessible_taxonomies; }
		public static function choices_post_types( $force_refresh = false ) { $choices = array(); foreach ( self::$accessible_posts as $slug ) { if ( post_type_exists( $slug ) ) { $choices[ $slug ] = $slug; } } return $choices; }
		public static function choices_business_types( $include_local = false ) { return self::$business_types; }
		public static function choices_phone_types() { return self::$phone_types; }
		public static function choices_separator( $current = '-' ) { return self::$separators; }
		public static function get_settings( $key = '', $default = false ) {
			if ( '' === $key ) { return array(); }
			$parts = explode( '.', (string) $key, 2 );
			$group = $parts[0];
			// Like RankMath\Settings: no defaults, on/off normalized, and one in-memory copy until reset().
			if ( null === self::$loaded ) {
				self::$loaded = array();
				foreach ( array( 'titles', 'general', 'sitemap' ) as $id ) { self::$loaded[ $id ] = self::normalize( get_option( 'rank-math-options-' . $id, array() ) ); }
			}
			$map = self::$loaded[ $group ];
			return isset( $parts[1] ) ? ( array_key_exists( $parts[1], $map ) ? $map[ $parts[1] ] : $default ) : $map;
		}
		public function reset() { self::$loaded = null; }
		public static function schedule_flush_rewrite() { update_option( 'rank_math_flush_rewrite', 1 ); }
		private static function normalize( $value ) {
			if ( is_array( $value ) ) { return array_map( array( __CLASS__, 'normalize' ), $value ); }
			if ( 'on' === $value || 'true' === $value ) { return true; }
			if ( 'off' === $value || 'false' === $value ) { return false; }
			return '0' === $value || '1' === $value ? (int) $value : $value;
		}
	}
}

namespace RankMath {
	final class Robots_Txt {
		public static function get_robots_data() {
			if ( array_key_exists( 'rm4_robots_native_result', $GLOBALS ) ) { return $GLOBALS['rm4_robots_native_result']; }
			return array( 'exists' => file_exists( ABSPATH . 'robots.txt' ), 'default' => '', 'public' => absint( get_option( 'blog_public', 1 ) ) );
		}
	}
}

namespace RankMath\Sitemap {
	final class Sitemap {
		public static function get_sitemap_index_slug() { return 'sitemap_index'; }
	}
	final class Router {
		public static function get_base_url( $page ) { return home_url( '/index/' . ltrim( (string) $page, '/' ) ); }
	}
}

namespace RankMath\Sitemap\Providers {
	final class Post_Type {
		public function handles_type( $slug ) {
			return post_type_exists( $slug ) && \RankMath\Helper::get_settings( 'sitemap.pt_' . $slug . '_sitemap' ) && ! apply_filters( 'rank_math/sitemap/exclude_post_type', false, $slug );
		}
	}
	final class Taxonomy {
		public function handles_type( $slug ) {
			return taxonomy_exists( $slug ) && \RankMath\Helper::get_settings( 'sitemap.tax_' . $slug . '_sitemap' ) && ! apply_filters( 'rank_math/sitemap/exclude_taxonomy', false, $slug );
		}
	}
}

namespace {
	require __DIR__ . '/../lib/harness.php';
	if ( ! function_exists( 'site_url' ) ) { function site_url( $path = '' ) { return ( isset( $GLOBALS['wps_siteurl'] ) ? $GLOBALS['wps_siteurl'] : ( isset( $GLOBALS['wps_home'] ) ? $GLOBALS['wps_home'] : 'https://example.test' ) ) . $path; } }
	if ( ! function_exists( 'get_post_type' ) ) { function get_post_type( $post = null ) { $post = get_post( $post ); return $post ? $post->post_type : false; } }
	if ( ! function_exists( 'get_post_status' ) ) { function get_post_status( $post = null ) { $post = get_post( $post ); return $post ? $post->post_status : false; } }

	class RM4_Manager {
		public $modules = array();
		public $available_modules = array( 'sitemap', 'local-seo', 'redirections', 'rich-snippet', '404-monitor', 'image-seo', 'llms-txt', 'robots-txt' );
		public function setup_modules() { $this->modules = array_fill_keys( $this->available_modules, true ); }
	}

	function rank_math() {
		static $instance = null;
		if ( null === $instance ) { $instance = (object) array( 'settings' => new RankMath\Helper(), 'manager' => new RM4_Manager() ); }
		return $instance;
	}

	if ( ! function_exists( 'wp_attachment_is_image' ) ) { function wp_attachment_is_image( $id ) { return isset( $GLOBALS['rm4_images'][ (int) $id ] ); } }
	if ( ! function_exists( 'wp_get_attachment_url' ) ) { function wp_get_attachment_url( $id ) { return isset( $GLOBALS['rm4_images'][ (int) $id ] ) ? $GLOBALS['rm4_images'][ (int) $id ] : false; } }
	if ( ! function_exists( 'is_email' ) ) { function is_email( $v ) { return is_string( $v ) && false !== filter_var( $v, FILTER_VALIDATE_EMAIL ) ? $v : false; } }
	if ( ! function_exists( 'wp_safe_remote_get' ) ) {
		function wp_safe_remote_get( $url, $args = array() ) {
			$GLOBALS['rm4_http_calls'][] = array( $url, $args );
			return isset( $GLOBALS['rm4_http_response'] ) ? $GLOBALS['rm4_http_response'] : new WP_Error( 'http_unavailable', 'unavailable' );
		}
	}
	if ( ! function_exists( 'wp_remote_retrieve_response_code' ) ) { function wp_remote_retrieve_response_code( $r ) { return isset( $r['response']['code'] ) ? $r['response']['code'] : 0; } }
	if ( ! function_exists( 'wp_remote_retrieve_body' ) ) { function wp_remote_retrieve_body( $r ) { return isset( $r['body'] ) ? $r['body'] : ''; } }
	if ( ! function_exists( 'wp_remote_retrieve_header' ) ) { function wp_remote_retrieve_header( $r, $key ) { return isset( $r['headers'][ strtolower( $key ) ] ) ? $r['headers'][ strtolower( $key ) ] : ''; } }
	if ( ! function_exists( 'flush_rewrite_rules' ) ) { function flush_rewrite_rules( $hard = true ) { $GLOBALS['rm4_rewrites'][] = $hard; } }
	if ( ! function_exists( 'register_taxonomy' ) ) {
		function register_taxonomy( $taxonomy, $object_type, $args = array() ) {
			$GLOBALS['rm4_taxonomies'][ $taxonomy ] = (object) array_merge( array( 'name' => $taxonomy, 'object_type' => (array) $object_type, 'public' => false, 'show_ui' => false ), $args );
			return $GLOBALS['rm4_taxonomies'][ $taxonomy ];
		}
	}
	if ( ! function_exists( 'taxonomy_exists' ) ) { function taxonomy_exists( $taxonomy ) { return isset( $GLOBALS['rm4_taxonomies'][ $taxonomy ] ); } }
	if ( ! function_exists( 'get_taxonomy' ) ) { function get_taxonomy( $taxonomy ) { return isset( $GLOBALS['rm4_taxonomies'][ $taxonomy ] ) ? $GLOBALS['rm4_taxonomies'][ $taxonomy ] : null; } }

	load_foundation();
	need( 'includes/class-wpcmcp-rank-math-onpage.php' );
	need( 'modules/rollback/module.php' );
	need( 'modules/rank-math-settings/module.php' );
	foreach ( array( 'rollback', 'rank-math-settings' ) as $slug ) {
		$r = WPCMCP_Module_Registry::load_module( WPT_PLUGIN . "/modules/$slug" );
		check( "module $slug loads", true === $r, $r );
	}
	WPCMCP_Module_Registry::boot();
	WPCMCP_Module_Registry::register_abilities();
	WPCMCP_Audit::register_post_type();

	function rm4_defaults() {
		return array(
			'sitemap' => array(
				'items_per_page' => 200, 'include_images' => 'on', 'include_featured_image' => 'off',
				'pt_post_sitemap' => 'on', 'pt_page_sitemap' => 'on', 'pt_our_products_sitemap' => 'off',
				'tax_category_sitemap' => 'on', 'sibling_setting' => array( 'keep' => 'yes' ),
			),
			'titles' => array(
				'knowledgegraph_type' => 'company', 'knowledgegraph_name' => 'Company', 'website_name' => 'Site',
				'website_alternate_name' => '', 'knowledgegraph_logo' => '', 'knowledgegraph_logo_id' => '',
				'local_address' => array(), 'email' => '', 'url' => 'https://example.test/', 'phone' => '',
				'phone_numbers' => array(), 'local_business_type' => 'Organization', 'opening_hours' => array(), 'opening_hours_format' => 'off',
				'geo' => '', 'price_range' => '', 'local_seo_about_page' => 0, 'local_seo_contact_page' => 0,
				'homepage_title' => '%sitename% %page% %sep%',
				'homepage_description' => '', 'robots_global' => array( 'index' ),
				'advanced_robots_global' => array( 'max-snippet' => '-1', 'max-video-preview' => '-1', 'max-image-preview' => 'large' ),
				'pt_post_title' => '%title% %sep% %sitename%', 'pt_post_description' => '%excerpt%',
				'pt_post_custom_robots' => 'off', 'pt_post_robots' => array( 'index' ),
				'pt_post_advanced_robots' => array( 'max-snippet' => '-1', 'max-video-preview' => '-1', 'max-image-preview' => 'large' ),
				'pt_page_title' => '%title% %sep% %sitename%', 'pt_page_description' => '%excerpt%',
				'pt_page_custom_robots' => 'off', 'pt_page_robots' => array( 'index' ),
				'pt_page_advanced_robots' => array( 'max-snippet' => '-1', 'max-video-preview' => '-1', 'max-image-preview' => 'large' ),
				'pt_our_products_title' => '%title% %sep% %sitename%', 'pt_our_products_description' => '%excerpt%',
				'pt_our_products_custom_robots' => 'off', 'pt_our_products_robots' => array( 'index' ),
				'pt_our_products_advanced_robots' => array( 'max-snippet' => '-1', 'max-video-preview' => '-1', 'max-image-preview' => 'large' ),
			),
			'general' => array(
				'breadcrumbs' => 'on', 'breadcrumbs_home' => 'on', 'breadcrumbs_separator' => '-',
				'breadcrumbs_home_label' => 'Home', 'breadcrumbs_home_link' => 'https://example.test/',
				'breadcrumbs_prefix' => '', 'breadcrumbs_archive_format' => 'Archives for %s',
				'breadcrumbs_search_format' => 'Results for %s', 'breadcrumbs_404_label' => '404 Error',
				'breadcrumbs_remove_post_title' => 'off', 'breadcrumbs_ancestor_categories' => 'off',
				'breadcrumbs_hide_taxonomy_name' => 'off', 'add_img_alt' => 'off', 'img_alt_format' => '%filename%',
				'add_img_title' => 'off', 'img_title_format' => '%title%', 'strip_category_base' => 'off',
				'attachment_redirect_urls' => 'on', 'attachment_redirect_default' => 'https://example.test/',
				'nofollow_external_links' => 'off', 'nofollow_image_links' => 'off', 'nofollow_domains' => '',
				'nofollow_exclude_domains' => '', 'new_window_external_links' => 'on',
				'google_verify' => '', 'bing_verify' => '', 'baidu_verify' => '', 'yandex_verify' => '',
				'pinterest_verify' => '', 'norton_verify' => '', '404_monitor_mode' => 'simple',
				'404_monitor_limit' => 100, '404_monitor_ignore_query_parameters' => 'on', '404_monitor_exclude' => array(),
				'llms_post_types' => array(), 'llms_taxonomies' => array(), 'llms_limit' => 50, 'llms_extra_content' => '', 'robots_txt_content' => '',
				'sibling_setting' => 'keep',
			),
		);
	}
	function rm4_reset() {
		wps_reset();
		$GLOBALS['wps_home'] = 'https://example.test/site';
		$GLOBALS['wps_siteurl'] = 'https://example.test/site';
		unset( $GLOBALS['rm4_robots_native_result'] );
		$GLOBALS['rm4_http_calls'] = array();
		$GLOBALS['rm4_http_response'] = array( 'response' => array( 'code' => 200 ), 'headers' => array( 'content-type' => 'application/xml' ), 'body' => '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"><sitemap><loc>https://example.test/site/post-sitemap.xml</loc></sitemap></sitemapindex>' );
		$GLOBALS['rm4_rewrites'] = array();
		$GLOBALS['rm4_taxonomies'] = array();
		$GLOBALS['rm4_images'] = array( 21 => 'https://example.test/site/wp-content/uploads/logo.png' );
		$GLOBALS['wps']['caps'] = null;
		RankMath\Helper::$modules = array( 'sitemap', 'local-seo', '404-monitor', 'llms-txt' );
		rank_math()->manager->modules = array();
		rank_math()->manager->available_modules = array( 'sitemap', 'local-seo', 'redirections', 'rich-snippet', '404-monitor', 'image-seo', 'llms-txt', 'robots-txt' );
		rank_math()->settings->reset();
		RankMath\Helper::$accessible_posts = array( 'post', 'page', 'our_products' );
		RankMath\Helper::$accessible_taxonomies = array( 'category' );
		register_post_type( 'post', array( 'public' => true ) );
		register_post_type( 'page', array( 'public' => true ) );
		register_post_type( 'our_products', array( 'public' => true ) );
		register_post_type( 'private_type', array( 'public' => false ) );
		register_taxonomy( 'category', array( 'post' ), array( 'public' => true, 'show_ui' => true ) );
		update_option( 'rank_math_version', '1.0.250' );
		update_option( 'blog_public', 1 );
		update_option( 'rank-math-options-sitemap', rm4_defaults()['sitemap'] );
		update_option( 'rank-math-options-titles', rm4_defaults()['titles'] );
		update_option( 'rank-math-options-general', rm4_defaults()['general'] );
		update_option( 'rank_math_modules', array( 'sitemap', 'local-seo', '404-monitor', 'llms-txt' ) );
	}
	function rm_limit( $r ) { return is_array( $r ) ? $r['settings']['llms_limit'] : null; }
	function rm4_get( $group, $probe = false ) { return call( 'rank-math-settings-get', array( 'group' => $group, 'probe_sitemap' => $probe ) ); }
	function rm4_dry( $group, $settings, $extra = array() ) { return call( 'rank-math-settings-update', array_merge( array( 'group' => $group, 'settings' => $settings, 'dry_run' => true ), $extra ) ); }
	function rm4_apply( $group, $settings, $hash = null, $extra = array() ) {
		$dry = rm4_dry( $group, $settings, $extra );
		return call( 'rank-math-settings-update', array_merge( array( 'group' => $group, 'settings' => $settings, 'confirm' => true, 'expected_state_hash' => null === $hash ? ( ! is_wp_error( $dry ) ? $dry['state_hash'] : '' ) : $hash ), $extra ) );
	}
	function rm4_option( $group ) { return get_option( 'rank-math-options-' . $group, null ); }
	function rm4_checkpoint_count() { $n = 0; foreach ( $GLOBALS['wps']['posts'] as $p ) { if ( WPCMCP_State_Checkpoint::POST_TYPE === $p->post_type ) { $n++; } } return $n; }

	$manifest = preg_split( '/\s+/', trim( file_get_contents( dirname( __DIR__ ) . '/manifest/rank-math-settings.txt' ) ), -1, PREG_SPLIT_NO_EMPTY );
	$module_abilities = array_map( static function ( $ability ) { return $ability['name']; }, WPCMCP_Rank_Math_Settings::abilities() );
	sort( $manifest ); sort( $module_abilities );
	check( 'rank-math-settings manifest lists exactly its module abilities', $manifest === $module_abilities, $module_abilities );
	$defs = WPCMCP_Module_Registry::definitions();
	check( 'get and update use the registered group ability names', isset( $defs[ WPT_PREFIX . 'rank-math-settings-get' ], $defs[ WPT_PREFIX . 'rank-math-settings-update' ] ) );
	check( 'update requires manage_options', 'manage_options' === $defs[ WPT_PREFIX . 'rank-math-settings-update' ]['capability'] );

	// Sitemap provider discovery and exact field mapping.
	rm4_reset();
	check( 'REST settings test starts with an empty Rank Math module registry', array() === rank_math()->manager->modules );
	$r = rm4_get( 'sitemap' );
	check( 'sitemap settings load after initializing the empty REST registry', ! is_wp_error( $r ) && isset( rank_math()->manager->modules['sitemap'], $r['providers']['post_types']['our_products'] ) && false === $r['providers']['post_types']['our_products']['configured_inclusion'] && isset( $r['providers']['taxonomies']['category'] ), $r );
	$before = rm4_option( 'sitemap' );
	$dry = rm4_dry( 'sitemap', array( 'items_per_page' => 350, 'include_images' => false, 'post_types' => array( 'our_products' => true ), 'taxonomies' => array( 'category' => false ) ) );
	check( 'sitemap dry run returns hash and writes nothing', ! is_wp_error( $dry ) && $dry['dry_run'] && $dry['state_hash'] && $before === rm4_option( 'sitemap' ) && 0 === rm4_checkpoint_count(), $dry );
	$r = rm4_apply( 'sitemap', array( 'items_per_page' => 350, 'include_images' => false, 'post_types' => array( 'our_products' => true ), 'taxonomies' => array( 'category' => false ) ) );
	$after = rm4_option( 'sitemap' );
	check( 'sitemap patch stores native scalar types and leaves siblings intact', ! is_wp_error( $r ) && 350 === $after['items_per_page'] && 'off' === $after['include_images'] && 'on' === $after['pt_our_products_sitemap'] && 'off' === $after['tax_category_sitemap'] && $before['sibling_setting'] === $after['sibling_setting'], $after );
	check( 'sitemap write has a restorable private checkpoint', ! is_wp_error( $r ) && $r['checkpoint_id'] > 0 && 1 === rm4_checkpoint_count() );
	$restorers = apply_filters( 'wpcmcp_checkpoint_restorers', array() );
	check( 'rank_math_settings restorer is registered', isset( $restorers['rank_math_settings']['read'], $restorers['rank_math_settings']['restore'], $restorers['rank_math_settings']['same'], $restorers['rank_math_settings']['public'] ) );
	$public = call_user_func( $restorers['rank_math_settings']['public'], call_user_func( $restorers['rank_math_settings']['read'], 'sitemap' ) );
	check( 'checkpoint public projection exposes no raw option values', is_array( $public ) && isset( $public['group'], $public['managed_fields'] ) && ! isset( $public['values'], $public['sibling_setting'] ), $public );
	$cp = $r['checkpoint_id'];
	$restore_dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $cp, 'dry_run' => true ) );
	check( 'manual restore dry run resolves the setting resource', ! is_wp_error( $restore_dry ) && 'rank_math_settings' === $restore_dry['resource_type'] && 'sitemap' === $restore_dry['resource_id'], $restore_dry );
	update_option( 'rank-math-options-sitemap', array_merge( rm4_option( 'sitemap' ), array( 'sibling_setting' => array( 'keep' => 'newer admin value' ) ) ) );
	$restore_dry = call( 'checkpoint-restore', array( 'checkpoint_id' => $cp, 'dry_run' => true ) );
	$restore = call( 'checkpoint-restore', array( 'checkpoint_id' => $cp, 'confirm' => true, 'expected_state_hash' => $restore_dry['state_hash'] ) );
	check( 'manual restore returns managed keys while preserving a newer opaque sibling', ! is_wp_error( $restore ) && 200 === rm4_option( 'sitemap' )['items_per_page'] && 'off' === rm4_option( 'sitemap' )['pt_our_products_sitemap'] && 'on' === rm4_option( 'sitemap' )['tax_category_sitemap'] && array( 'keep' => 'newer admin value' ) === rm4_option( 'sitemap' )['sibling_setting'], $restore );

	// Dynamic provider rejection and feature/version fail-closed behaviour.
	rm4_reset();
	$r = rm4_dry( 'sitemap', array( 'post_types' => array( 'private_type' => true ) ) );
	check( 'unsupported registered post type is explicit', 'wpcmcp_rank_math_settings_object_unsupported' === code( $r ), $r );
	$r = rm4_dry( 'sitemap', array( 'post_types' => array( 'missing_type' => true ) ) );
	check( 'unknown sitemap object is rejected', 'wpcmcp_rank_math_settings_object_unsupported' === code( $r ), $r );
	add_filter( 'rank_math/sitemap/exclude_post_type', static function ( $exclude, $slug ) { return 'our_products' === $slug ? true : $exclude; }, 10, 2 );
	$r = rm4_dry( 'sitemap', array( 'post_types' => array( 'our_products' => true ) ) );
	check( 'filtered sitemap provider cannot be enabled', 'wpcmcp_rank_math_settings_object_filtered' === code( $r ), $r );
	remove_all_filters( 'rank_math/sitemap/exclude_post_type' );
	RankMath\Helper::$modules = array( 'local-seo', '404-monitor' );
	update_option( 'rank_math_modules', array( 'local-seo', '404-monitor' ) );
	$r = rm4_dry( 'sitemap', array( 'include_images' => false ) );
	check( 'disabled sitemap feature blocks writes', 'wpcmcp_rank_math_settings_feature_unavailable' === code( $r ), $r );
	rank_math()->manager->modules = array();
	rank_math()->manager->available_modules = array( 'local-seo', 'redirections', 'rich-snippet', '404-monitor', 'image-seo' );
	$r = rm4_get( 'sitemap' );
	check( 'settings fail closed when the installed Rank Math has no sitemap module', 'wpcmcp_rank_math_settings_feature_unavailable' === code( $r ), $r );
	rank_math()->manager->available_modules = array( 'sitemap', 'local-seo', 'redirections', 'rich-snippet', '404-monitor', 'image-seo' );

	// Titles, local SEO, robots intent and static-front-page handling.
	rm4_reset();
	$r = rm4_apply( 'titles', array( 'knowledgegraph_type' => 'person', 'website_name' => 'A Site', 'pt_our_products_title' => '%title% — %sitename%', 'pt_our_products_description' => '%excerpt%', 'logo_attachment_id' => 21 ) );
	$titles = rm4_option( 'titles' );
	check( 'titles preserve template variables and derive paired logo storage from an attachment', ! is_wp_error( $r ) && 'person' === $titles['knowledgegraph_type'] && '%title% — %sitename%' === $titles['pt_our_products_title'] && 'https://example.test/site/wp-content/uploads/logo.png' === $titles['knowledgegraph_logo'] && (string) 21 === (string) $titles['knowledgegraph_logo_id'], $titles );
	$r = rm4_dry( 'titles', array( 'pt_unknown_title' => 'No' ) );
	check( 'unknown dynamic titles key is rejected at the callback', 'wpcmcp_rank_math_settings_field_unsupported' === code( $r ), $r );
	$r = rm4_dry( 'titles', array( 'local_address' => array( 'locality' => 'Cairo', 'evil' => 'x' ) ) );
	check( 'nested local address rejects unknown fields', 'wpcmcp_rank_math_settings_field_invalid' === code( $r ), $r );
	$r = rm4_dry( 'titles', array( 'local_business_type' => 'ArbitraryType' ) );
	check( 'business type must come from installed Rank Math choices', 'wpcmcp_rank_math_settings_value_invalid' === code( $r ), $r );
	$r = rm4_dry( 'titles', array( 'robots_global' => array( 'noindex' ) ) );
	check( 'global noindex needs explicit opt-in', 'wpcmcp_rank_math_settings_noindex_confirmation_required' === code( $r ), $r );
	$r = rm4_dry( 'titles', array( 'robots_global' => array( 'index', 'noindex' ) ), array( 'allow_sitewide_noindex' => true ) );
	check( 'mutually exclusive global robots directives are rejected', 'wpcmcp_rank_math_settings_value_invalid' === code( $r ), $r );
	$r = rm4_apply( 'titles', array( 'robots_global' => array( 'noindex' ) ), null, array( 'allow_sitewide_noindex' => true ) );
	check( 'confirmed sitewide noindex is stored as a native enum array', ! is_wp_error( $r ) && array( 'noindex' ) === rm4_option( 'titles' )['robots_global'] );
	update_option( 'show_on_front', 'page' );
	update_option( 'page_on_front', 31 );
	$r = rm4_dry( 'titles', array( 'homepage_title' => 'Direct home page title' ) );
	check( 'static front page edits are directed to on-page fields', 'wpcmcp_rank_math_settings_front_page_managed_by_page' === code( $r ), $r );
	RankMath\Helper::$modules = array( 'sitemap', '404-monitor' );
	update_option( 'rank_math_modules', array( 'sitemap', '404-monitor' ) );
	$r = rm4_get( 'titles' );
	check( 'post type title templates remain readable when Local SEO is inactive', ! is_wp_error( $r ) && isset( $r['settings']['pt_post_title'] ) && ! isset( $r['settings']['knowledgegraph_name'] ), $r );
	$r = rm4_dry( 'titles', array( 'local_business_type' => 'Organization' ) );
	check( 'local SEO fields require the local-seo module', 'wpcmcp_rank_math_settings_feature_unavailable' === code( $r ), $r );

	// General settings, 404 capability, and acknowledgement for permalink changes.
	rm4_reset();
	$r = rm4_dry( 'general', array( 'nofollow_domains' => array( 'example.org', 'example.net' ), 'new_window_external_links' => false ) );
	check( 'general bounded domains and toggles validate', ! is_wp_error( $r ) );
	$r = rm4_apply( 'general', array( 'nofollow_domains' => array( 'example.org', 'example.net' ), 'new_window_external_links' => false ) );
	$general = rm4_option( 'general' );
	check( 'domain lists use native newline storage and false maps to off', ! is_wp_error( $r ) && "example.org\nexample.net" === $general['nofollow_domains'] && 'off' === $general['new_window_external_links'] && 'keep' === $general['sibling_setting'], $general );
	$r = rm4_dry( 'general', array( 'strip_category_base' => true ) );
	check( 'category base changes need explicit acknowledgement', 'wpcmcp_rank_math_settings_permalink_confirmation_required' === code( $r ), $r );
	$r = rm4_dry( 'general', array( 'attachment_redirect_default' => 'https://example.test/landing/' ) );
	check( 'active attachment redirect destination changes need explicit acknowledgement', 'wpcmcp_rank_math_settings_permalink_confirmation_required' === code( $r ), $r );
	update_option( 'rewrite_rules', array( 'old' => 'rules' ) );
	$permalink_result = $r = rm4_apply( 'general', array( 'strip_category_base' => true ), null, array( 'acknowledge_permalink_change' => true ) );
	check( 'acknowledged category-base write uses native lifecycle and leaves rewrite rules to rebuild on the next request', ! is_wp_error( $r ) && 'on' === rm4_option( 'general' )['strip_category_base'] && 1 === get_option( 'rank_math_flush_rewrite' ) && false === get_option( 'rewrite_rules' ) && true === RankMath\Helper::get_settings( 'general.strip_category_base' ) );
	$GLOBALS['wps']['denied'] = array( 'rank_math_404_monitor' );
	$r = rm4_dry( 'general', array( '404_monitor_limit' => 500 ) );
	check( '404 monitor subsection requires its stricter capability', 'wpcmcp_rank_math_settings_forbidden' === code( $r ), $r );
	$GLOBALS['wps']['denied'] = array();
	RankMath\Helper::$modules = array( 'sitemap', 'local-seo' );
	update_option( 'rank_math_modules', array( 'sitemap', 'local-seo' ) );
	$r = rm4_dry( 'general', array( '404_monitor_limit' => 500 ) );
	check( '404 monitor settings require their feature module', 'wpcmcp_rank_math_settings_feature_unavailable' === code( $r ), $r );
	RankMath\Helper::$modules = array( 'sitemap', 'local-seo', '404-monitor', 'llms-txt' );
	update_option( 'rank_math_modules', array( 'sitemap', 'local-seo', '404-monitor', 'llms-txt' ) );
	update_option( 'rewrite_rules', array( 'old' => 'rules' ) );
	delete_option( 'rank_math_flush_rewrite' );
	$general_cp = $permalink_result;
	$general_restore = ! is_wp_error( $general_cp ) ? call( 'checkpoint-restore', array( 'checkpoint_id' => $general_cp['checkpoint_id'], 'dry_run' => true ) ) : $general_cp;
	if ( ! is_wp_error( $general_restore ) ) { $general_restore = call( 'checkpoint-restore', array( 'checkpoint_id' => $general_cp['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $general_restore['state_hash'] ) ); }
	check( 'checkpoint restore flushes when a permalink toggle returns to false', ! is_wp_error( $general_cp ) && ! is_wp_error( $general_restore ) && 1 === get_option( 'rank_math_flush_rewrite' ) && false === get_option( 'rewrite_rules' ) && 'off' === rm4_option( 'general' )['strip_category_base'], array( $general_cp, $general_restore, $GLOBALS['rm4_rewrites'] ) );
	$throw_once = true;
	$throw_after_write = static function ( $group ) use ( &$throw_once ) { if ( 'general' === $group && $throw_once ) { $throw_once = false; throw new RuntimeException( 'simulated lifecycle failure' ); } };
	add_action( 'rank_math/settings/after_save', $throw_after_write, 10, 1 );
	$r = rm4_apply( 'general', array( 'breadcrumbs' => false ) );
	remove_filter( 'rank_math/settings/after_save', $throw_after_write, 10 );
	check( 'partial lifecycle failure compensates the changed native setting', 'wpcmcp_write_failed' === code( $r ) && true === err( $r, 'rolled_back' ) && 'on' === rm4_option( 'general' )['breadcrumbs'], $r );

	// A site only stores the keys Rank Math's installer wrote; the editor adds the others when they are first used.
	rm4_reset();
	$fresh = array_diff_key( rm4_defaults()['general'], array_flip( array( 'breadcrumbs_home_link', 'breadcrumbs_prefix', 'nofollow_domains', 'nofollow_exclude_domains', 'google_verify', 'bing_verify', 'baidu_verify', 'yandex_verify', 'pinterest_verify', 'norton_verify', '404_monitor_exclude' ) ) );
	update_option( 'rank-math-options-general', $fresh );
	$cp = $r = rm4_apply( 'general', array( 'breadcrumbs_prefix' => 'You are here', 'nofollow_domains' => array( 'example.org' ), 'webmaster_verification' => array( 'google' => 'tok_1=' ), '404_monitor_excludes' => array( '/wp-old/', 'عن' ) ) );
	$general = rm4_option( 'general' );
	check( 'keys missing from a fresh Rank Math install can be set', ! is_wp_error( $r ) && 'You are here' === $general['breadcrumbs_prefix'] && 'tok_1=' === $general['google_verify'], $r );
	check( '404 exclusions use the native exclude/comparison rows', isset( $general['404_monitor_exclude'] ) && array( array( 'exclude' => 'wp-old', 'comparison' => 'exact' ), array( 'exclude' => '%D8%B9%D9%86', 'comparison' => 'exact' ) ) === $general['404_monitor_exclude'], $general );
	$r = rm4_get( 'general' );
	check( '404 exclusions read back as paths', ! is_wp_error( $r ) && array( 'wp-old', '%D8%B9%D9%86' ) === $r['settings']['404_monitor_excludes'], $r );
	$back = is_wp_error( $cp ) ? $cp : call( 'checkpoint-restore', array( 'checkpoint_id' => $cp['checkpoint_id'], 'dry_run' => true ) );
	$back = is_wp_error( $back ) ? $back : call( 'checkpoint-restore', array( 'checkpoint_id' => $cp['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $back['state_hash'] ) );
	check( 'restore removes the keys that did not exist before', ! is_wp_error( $back ) && $fresh === rm4_option( 'general' ), $back );
	$wild = array( 'exclude' => 'bot', 'comparison' => 'contains' );
	update_option( 'rank-math-options-general', array( '404_monitor_exclude' => array( $wild, array( 'exclude' => 'gone', 'comparison' => 'exact' ) ) ) + $fresh );
	$r = rm4_apply( 'general', array( '404_monitor_excludes' => array( 'new' ) ) );
	check( 'editor-made pattern exclusions survive an exact list update', ! is_wp_error( $r ) && array( $wild, array( 'exclude' => 'new', 'comparison' => 'exact' ) ) === rm4_option( 'general' )['404_monitor_exclude'], rm4_option( 'general' ) );
	$r = rm4_dry( 'general', array( 'breadcrumbs_prefix' => '<script>x</script>' ) );
	check( 'text fields refuse markup that Rank Math would strip', 'wpcmcp_rank_math_settings_value_invalid' === code( $r ), $r );

	rm4_reset();
	update_option( 'rank-math-options-titles', array_diff_key( rm4_defaults()['titles'], array_flip( array( 'phone_numbers', 'email', 'advanced_robots_global', 'knowledgegraph_logo', 'knowledgegraph_logo_id', 'local_address' ) ) ) );
	$r = rm4_apply( 'titles', array( 'phone_numbers' => array( array( 'type' => 'customer support', 'number' => '+20 100 000 0000' ) ), 'local_address' => array( 'locality' => 'Cairo' ), 'logo_attachment_id' => 21, 'advanced_robots_global' => array( 'max-snippet' => 120 ) ) );
	check( 'local SEO fields can be set the first time', ! is_wp_error( $r ) && 'Cairo' === rm4_option( 'titles' )['local_address']['addressLocality'] && '120' === rm4_option( 'titles' )['advanced_robots_global']['max-snippet'], $r );
	$r = rm4_apply( 'titles', array( 'pt_post_custom_robots' => true, 'pt_post_robots' => array( 'noindex' ) ) );
	$r = is_wp_error( $r ) ? $r : rm4_dry( 'titles', array( 'pt_post_robots' => array( 'index' ) ) );
	check( 'per-type robots can change once custom robots is stored on', ! is_wp_error( $r ), $r );
	$r = call( 'rank-math-settings-get', array( 'group' => 'titles' ) );
	check( 'empty maps in the read encode as JSON objects', ! is_wp_error( $r ) && '{}' === wp_json_encode( $r['providers'] ) && '{}' === wp_json_encode( $r['webmaster_verification'] ), $r );

	// Attachment sitemaps depend on the general attachment redirect setting; a busy group is refused.
	rm4_reset();
	register_post_type( 'attachment', array( 'public' => true ) );
	RankMath\Helper::$accessible_posts[] = 'attachment';
	$r = rm4_dry( 'sitemap', array( 'post_types' => array( 'attachment' => true ) ) );
	check( 'attachments are not sitemap-eligible while they redirect', 'wpcmcp_rank_math_settings_object_unsupported' === code( $r ), $r );
	if ( ! function_exists( 'add_option' ) ) { function add_option( $k, $v = '', $d = '', $a = true ) { if ( array_key_exists( $k, $GLOBALS['wps']['options'] ) ) { return false; } $GLOBALS['wps']['options'][ $k ] = $v; return true; } }
	$dry = rm4_dry( 'sitemap', array( 'items_per_page' => 300 ) );
	$lock = WPCMCP_Rank_Math_Onpage::lock( 'rank_math_settings:sitemap' );
	$r = rm4_apply( 'sitemap', array( 'items_per_page' => 300 ), $dry['state_hash'] );
	check( 'a second write to the same group waits for the first', 'wpcmcp_resource_busy' === code( $r ), $r );
	WPCMCP_Rank_Math_Onpage::unlock( $lock );
	$r = rm4_apply( 'sitemap', array( 'items_per_page' => 300 ), $dry['state_hash'] );
	check( 'the lock is released after the write', ! is_wp_error( $r ) && false === get_option( $lock ), $r );

	// Token privacy and stale state.
	rm4_reset();
	update_option( 'rank-math-options-general', array_merge( rm4_defaults()['general'], array( 'google_verify' => 'google-secret-token' ) ) );
	$r = rm4_get( 'general' );
	check( 'settings reads report verification presence but not token contents', ! is_wp_error( $r ) && isset( $r['webmaster_verification']['google'] ) && true === $r['webmaster_verification']['google'] && false === strpos( wp_json_encode( $r ), 'google-secret-token' ), $r );
	$r = rm4_dry( 'general', array( 'webmaster_verification' => array( 'google' => 'new-token-123' ) ) );
	$hash = ! is_wp_error( $r ) ? $r['state_hash'] : '';
	update_option( 'rank-math-options-general', array_merge( rm4_option( 'general' ), array( 'breadcrumbs_prefix' => 'admin changed' ) ) );
	$r = call( 'rank-math-settings-update', array( 'group' => 'general', 'settings' => array( 'webmaster_verification' => array( 'google' => 'new-token-123' ) ), 'confirm' => true, 'expected_state_hash' => $hash ) );
	check( 'stale settings hash refuses writes', 'wpcmcp_edit_conflict' === code( $r ), $r );
	$r = rm4_dry( 'general', array( 'webmaster_verification' => array( 'google' => '<meta name="google-site-verification" content="bad">' ) ) );
	check( 'webmaster values accept tokens only and refuse markup', 'wpcmcp_rank_math_settings_value_invalid' === code( $r ), $r );
	$GLOBALS['wps']['denied'] = array( 'manage_options' );
	$r = WPCMCP_Rank_Math_Settings::update_settings( array( 'group' => 'general', 'settings' => array( 'breadcrumbs' => false ), 'dry_run' => true ) );
	check( 'direct callback enforces manage_options', 'wpcmcp_rank_math_settings_forbidden' === code( $r ), $r );

	// T1: Local SEO fields, llms.txt settings, and the virtual robots.txt editor.
	rm4_reset();
	wps_post( 31, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
	wps_post( 32, array( 'post_type' => 'page', 'post_status' => 'draft' ) );
	wps_post( 33, array( 'post_type' => 'post', 'post_status' => 'publish' ) );
	$local_patch = array(
		'opening_hours' => array( array( 'day' => 'Monday', 'time' => '09:00-12:00' ), array( 'day' => 'Monday', 'time' => '13:00-17:00' ), array( 'day' => 'Friday', 'time' => '22:00-02:00' ) ),
		'opening_hours_format' => '12h', 'geo' => array( 'latitude' => 30.0444, 'longitude' => 31.2357 ),
		'price_range' => '$$$', 'local_seo_about_page' => 31, 'local_seo_contact_page' => 0,
	);
	$local_dry = rm4_dry( 'titles', $local_patch );
	check( 'Local SEO settings validate and dry-run returns their preview without writing', ! is_wp_error( $local_dry ) && isset( $local_dry['settings_preview']['opening_hours'], $local_dry['settings_preview']['geo'] ) && '12h' === $local_dry['settings_preview']['opening_hours_format'] && 'off' === rm4_option( 'titles' )['opening_hours_format'], $local_dry );
	$local_cp = rm4_apply( 'titles', $local_patch );
	$local_native = rm4_option( 'titles' );
	check( 'Local SEO fields map to native values and keep repeated weekday shifts', ! is_wp_error( $local_cp ) && $local_patch['opening_hours'] === $local_native['opening_hours'] && 'on' === $local_native['opening_hours_format'] && '30.0444,31.2357' === $local_native['geo'] && '$$$' === $local_native['price_range'] && 31 === (int) $local_native['local_seo_about_page'] && 0 === (int) $local_native['local_seo_contact_page'], $local_native );
	$local_read = rm4_get( 'titles' );
	check( 'Local SEO fields decode in the settings view', ! is_wp_error( $local_read ) && $local_patch['opening_hours'] === $local_read['settings']['opening_hours'] && '12h' === $local_read['settings']['opening_hours_format'] && abs( 30.0444 - $local_read['settings']['geo']['latitude'] ) < 0.000001 && 31 === $local_read['settings']['local_seo_about_page'] && 0 === $local_read['settings']['local_seo_contact_page'], $local_read );
	foreach ( array(
		array( 'opening_hours' => array( array( 'day' => 'monday', 'time' => '09:00-17:00' ) ) ),
		array( 'opening_hours' => array( array( 'day' => 'Monday', 'time' => '9:00-17:00' ) ) ),
		array( 'opening_hours' => array( array( 'day' => 'Monday', 'time' => '09:00-25:00' ) ) ),
		array( 'geo' => array( 'latitude' => 90.0001, 'longitude' => 0 ) ),
		array( 'geo' => array( 'latitude' => 0, 'longitude' => INF ) ),
		array( 'local_seo_about_page' => 32 ),
		array( 'local_seo_contact_page' => 33 ), array( 'price_range' => "$$\n" ),
	) as $invalid_local ) {
		$r = rm4_dry( 'titles', $invalid_local );
		check( 'malformed Local SEO value is rejected', 'wpcmcp_rank_math_settings_value_invalid' === code( $r ), $r );
	}
	$r = rm4_dry( 'titles', array( 'opening_hours' => array_fill( 0, 29, array( 'day' => 'Monday', 'time' => '09:00-17:00' ) ) ) );
	check( 'opening hours are capped at 28 rows', 'wpcmcp_rank_math_settings_value_invalid' === code( $r ), $r );
	$r = rm4_apply( 'titles', array( 'opening_hours' => array(), 'opening_hours_format' => '24h', 'geo' => array( 'latitude' => -90, 'longitude' => -180 ), 'local_seo_about_page' => 0 ) );
	$local_native = rm4_option( 'titles' );
	check( 'Local SEO list and page fields can be cleared and coordinates accept their exact bounds', ! is_wp_error( $r ) && array() === $local_native['opening_hours'] && 'off' === $local_native['opening_hours_format'] && '-90,-180' === $local_native['geo'] && 0 === (int) $local_native['local_seo_about_page'], $local_native );
	RankMath\Helper::$modules = array( 'sitemap', '404-monitor', 'llms-txt' );
	update_option( 'rank_math_modules', RankMath\Helper::$modules );
	$r = rm4_dry( 'titles', array( 'price_range' => '$$' ) );
	check( 'Local SEO fields require the Local SEO module', 'wpcmcp_rank_math_settings_feature_unavailable' === code( $r ), $r );
	rm4_reset();
	$GLOBALS['wps']['denied'] = array( 'rank_math_titles' );
	$r = rm4_dry( 'titles', array( 'price_range' => '$$' ) );
	check( 'Local SEO settings retain the Rank Math titles capability gate', 'wpcmcp_rank_math_settings_forbidden' === code( $r ), $r );

	rm4_reset();
	register_post_type( 'attachment', array( 'public' => true ) );
	RankMath\Helper::$accessible_posts[] = 'attachment';
	$llms_patch = array( 'llms_post_types' => array( 'post', 'page' ), 'llms_taxonomies' => array( 'category' ), 'llms_limit' => 75, 'llms_extra_content' => "## Helpful links\n- https://example.test/guide/" );
	$llms_dry = rm4_dry( 'general', $llms_patch );
	check( 'llms.txt validates and dry-run returns the normalized preview', ! is_wp_error( $llms_dry ) && $llms_patch === $llms_dry['settings_preview'], $llms_dry );
	$llms_cp = rm4_apply( 'general', $llms_patch );
	$llms_read = rm4_get( 'general' );
	check( 'llms.txt settings round-trip through native option keys', ! is_wp_error( $llms_cp ) && ! is_wp_error( $llms_read ) && $llms_patch['llms_post_types'] === rm4_option( 'general' )['llms_post_types'] && $llms_patch['llms_taxonomies'] === rm4_option( 'general' )['llms_taxonomies'] && 75 === rm4_option( 'general' )['llms_limit'] && $llms_patch['llms_post_types'] === $llms_read['settings']['llms_post_types'] && $llms_patch['llms_extra_content'] === $llms_read['settings']['llms_extra_content'], $llms_read );
	$llms_changed = rm4_apply( 'general', array( 'llms_limit' => 81 ) );
	$llms_restore = ! is_wp_error( $llms_cp ) ? call( 'checkpoint-restore', array( 'checkpoint_id' => $llms_cp['checkpoint_id'], 'dry_run' => true ) ) : $llms_cp;
	$llms_restore = is_wp_error( $llms_restore ) ? $llms_restore : call( 'checkpoint-restore', array( 'checkpoint_id' => $llms_cp['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $llms_restore['state_hash'] ) );
	check( 'llms.txt checkpoint restore restores exact key presence and keeps unrelated settings', ! is_wp_error( $llms_changed ) && ! is_wp_error( $llms_restore ) && 50 === rm4_option( 'general' )['llms_limit'] && array() === rm4_option( 'general' )['llms_post_types'] && 'keep' === rm4_option( 'general' )['sibling_setting'], array( $llms_changed, $llms_restore, rm4_option( 'general' ) ) );
	$stale_llms = rm4_dry( 'general', array( 'llms_limit' => 61 ) );
	$changed_general = rm4_option( 'general' );
	$changed_general['llms_extra_content'] = 'editor changed this meanwhile';
	update_option( 'rank-math-options-general', $changed_general );
	$r = call( 'rank-math-settings-update', array( 'group' => 'general', 'settings' => array( 'llms_limit' => 61 ), 'confirm' => true, 'expected_state_hash' => ! is_wp_error( $stale_llms ) ? $stale_llms['state_hash'] : '' ) );
	check( 'llms.txt managed siblings participate in stale hash checks', 'wpcmcp_edit_conflict' === code( $r ), $r );
	foreach ( array(
		array( 'llms_post_types' => array( 'private_type' ) ),
		array( 'llms_post_types' => array( 'attachment' ) ),
		array( 'llms_post_types' => array( 'post', 'post' ) ),
		array( 'llms_taxonomies' => array( 'unknown_tax' ) ),
		array( 'llms_limit' => 0 ), array( 'llms_limit' => 101 ),
		array( 'llms_extra_content' => "bad\x01text" ),
		array( 'llms_extra_content' => '<em>not plain text</em>' ),
		array( 'llms_extra_content' => str_repeat( 'x', 4097 ) ),
	) as $invalid_llms ) {
		$r = rm4_dry( 'general', $invalid_llms );
		check( 'invalid llms.txt settings are rejected', 'wpcmcp_rank_math_settings_value_invalid' === code( $r ) || 'wpcmcp_rank_math_settings_object_unsupported' === code( $r ), $r );
	}
	RankMath\Helper::$modules = array( 'sitemap', 'local-seo', '404-monitor' );
	update_option( 'rank_math_modules', RankMath\Helper::$modules );
	$r = rm4_dry( 'general', array( 'llms_limit' => 60 ) );
	check( 'llms.txt settings require the llms-txt module', 'wpcmcp_rank_math_settings_feature_unavailable' === code( $r ), $r );
	rm4_reset();
	$GLOBALS['wps']['denied'] = array( 'rank_math_general' );
	$r = rm4_dry( 'general', array( 'llms_limit' => 60 ) );
	check( 'llms.txt settings retain the Rank Math general capability gate', 'wpcmcp_rank_math_settings_forbidden' === code( $r ), $r );

	rm4_reset();
	$robots_read = rm4_get( 'general' );
	check( 'robots.txt read reports an absent physical override and native visibility', ! is_wp_error( $robots_read ) && isset( $robots_read['robots_txt_status']['state'], $robots_read['robots_txt_status']['site_public'] ) && 'absent' === $robots_read['robots_txt_status']['state'] && true === $robots_read['robots_txt_status']['site_public'] && '' === $robots_read['settings']['robots_txt_content'], $robots_read );
	$robots_text = "# preserve this note\r\nUser-Agent: *\r\nDisallow: /private/\r\nAllow: /private/open/\r\nSitemap: https://example.test/site/sitemap_index.xml\r\n";
	$robots_dry = rm4_dry( 'general', array( 'robots_txt_content' => $robots_text ) );
	check( 'robots.txt accepts comments, directives, and normalizes line endings in preview', ! is_wp_error( $robots_dry ) && "# preserve this note\nUser-Agent: *\nDisallow: /private/\nAllow: /private/open/\nSitemap: https://example.test/site/sitemap_index.xml\n" === $robots_dry['settings_preview']['robots_txt_content'], $robots_dry );
	$robots_cp = rm4_apply( 'general', array( 'robots_txt_content' => $robots_text ) );
	$robots_read = rm4_get( 'general' );
	check( 'robots.txt virtual content round-trips without creating a file', ! is_wp_error( $robots_cp ) && ! is_wp_error( $robots_read ) && $robots_dry['settings_preview']['robots_txt_content'] === rm4_option( 'general' )['robots_txt_content'] && $robots_read['settings']['robots_txt_content'] === rm4_option( 'general' )['robots_txt_content'] && ! file_exists( ABSPATH . 'robots.txt' ), $robots_read );
	foreach ( array( "Disallow: /\x7F", "Unexpected: /blocked/", 'User-agent: *' . "\n" . 'Disallow: relative-path' ) as $bad_robots ) {
		$r = rm4_dry( 'general', array( 'robots_txt_content' => $bad_robots ) );
		check( 'invalid robots.txt syntax or control characters are rejected', 'wpcmcp_rank_math_settings_value_invalid' === code( $r ), $r );
	}
	$r = rm4_dry( 'general', array( 'robots_txt_content' => str_repeat( 'a', 16385 ) ) );
	check( 'robots.txt content is capped at 16 KiB', 'wpcmcp_rank_math_settings_value_invalid' === code( $r ), $r );
	foreach ( array( "User-agent: *\nDisallow: /", "User-agent: Googlebot\nDisallow : /*", "User-agent: *\nDisallow: /**$", "User-agent: *\nAllow: /\n\nUser-agent: OtherBot\n Disallow : /" ) as $broad_robots ) {
		$r = rm4_dry( 'general', array( 'robots_txt_content' => $broad_robots ) );
		check( 'broad root blocks in every user-agent group need an explicit acknowledgement', 'wpcmcp_rank_math_settings_robots_block_all_confirmation_required' === code( $r ), $r );
	}
	$ack_robots = "# root block\nUser-agent: ExampleBot\nDisallow : /*\n";
	$ack_dry = rm4_dry( 'general', array( 'robots_txt_content' => $ack_robots ), array( 'acknowledge_robots_block_all' => true ) );
	check( 'literal robots block-all acknowledgement validates the dry-run', ! is_wp_error( $ack_dry ) && $ack_robots === $ack_dry['settings_preview']['robots_txt_content'], $ack_dry );
	$r = rm4_apply( 'general', array( 'robots_txt_content' => $ack_robots ), null, array( 'acknowledge_robots_block_all' => true ) );
	check( 'acknowledged broad robots rule applies through the guarded checkpoint path', ! is_wp_error( $r ) && $ack_robots === rm4_option( 'general' )['robots_txt_content'], $r );
	$r = call( 'rank-math-settings-update', array( 'group' => 'general', 'settings' => array( 'robots_txt_content' => $ack_robots ), 'confirm' => true, 'acknowledge_robots_block_all' => true ) );
	check( 'robots.txt broad block still requires the expected state hash', 'wpcmcp_state_hash_required' === code( $r ), $r );
	$r = call( 'rank-math-settings-update', array( 'group' => 'general', 'settings' => array( 'robots_txt_content' => $ack_robots ), 'dry_run' => true, 'acknowledge_robots_block_all' => 'true' ) );
	check( 'robots.txt acknowledgement must be a literal boolean', 'ability_invalid_input' === code( $r ), $r );
	// robots-txt is an internal Rank Math module: always loaded and never listed in rank_math_modules.
	check( 'the fixture matches Rank Math: robots-txt is not in the active module option', ! in_array( 'robots-txt', get_option( 'rank_math_modules' ), true ) );
	rank_math()->manager->modules = array();
	rank_math()->manager->available_modules = array( 'sitemap', 'local-seo', '404-monitor', 'llms-txt' );
	$r = rm4_dry( 'general', array( 'robots_txt_content' => 'User-agent: *' ) );
	check( 'virtual robots.txt settings need a Rank Math release that has the robots-txt module', 'wpcmcp_rank_math_settings_feature_unavailable' === code( $r ), $r );
	rm4_reset();

	// Blank and comment lines do not end a group (RFC 9309), and a root block after one is still found.
	$grouped = "User-agent: *\nDisallow: /a/\n\n# more\nDisallow: /b/\n";
	$r = rm4_dry( 'general', array( 'robots_txt_content' => $grouped ) );
	check( 'robots.txt rules may follow blank and comment lines inside a group', ! is_wp_error( $r ) && $grouped === $r['settings_preview']['robots_txt_content'], $r );
	$r = rm4_dry( 'general', array( 'robots_txt_content' => $grouped . "\nDISALLOW:/ # all" ) );
	check( 'a root block after a blank line still needs the acknowledgement', 'wpcmcp_rank_math_settings_robots_block_all_confirmation_required' === code( $r ), $r );

	// Values a site already has are reported as Rank Math uses them; coordinates are stored without float noise.
	$stored = rm4_option( 'general' );
	$stored['llms_limit'] = '500';
	update_option( 'rank-math-options-general', $stored );
	check( 'an llms.txt limit above the writable range is reported as it is', 500 === rm_limit( rm4_get( 'general' ) ), rm4_get( 'general' ) );
	$r = rm4_apply( 'titles', array( 'geo' => array( 'latitude' => -33.8688, 'longitude' => 151.2093 ) ) );
	check( 'coordinates are stored as typed', ! is_wp_error( $r ) && '-33.8688,151.2093' === rm4_option( 'titles' )['geo'], rm4_option( 'titles' )['geo'] );
	rm4_reset();

	$subsite = "https://example.test/site";
	$GLOBALS['wps_home'] = $subsite;
	$GLOBALS['wps_siteurl'] = $subsite . '/wp';
	$site_root_robots = dirname( __DIR__ ) . DIRECTORY_SEPARATOR . 'robots.txt';
	$created_physical = false;
	if ( ! file_exists( $site_root_robots ) ) { file_put_contents( $site_root_robots, "User-agent: *\nDisallow: /" ); $created_physical = true; }
	$physical_read = rm4_get( 'general' );
	$r = rm4_dry( 'general', array( 'robots_txt_content' => 'User-agent: *' ) );
	check( 'physical robots.txt at a subdirectory site root is detected and blocks virtual edits', ! is_wp_error( $physical_read ) && 'present' === $physical_read['robots_txt_status']['state'] && 'wpcmcp_rank_math_settings_robots_physical_override' === code( $r ), array( $physical_read, $r ) );
	if ( $created_physical ) { unlink( $site_root_robots ); }
	$GLOBALS['wps_home'] = 'https://example.test/site';
	$GLOBALS['wps_siteurl'] = 'https://example.test/site';
	$GLOBALS['rm4_robots_native_result'] = new WP_Error( 'filesystem_unavailable', 'native filesystem detail must not leak' );
	$unknown_read = rm4_get( 'general' );
	$r = rm4_dry( 'general', array( 'robots_txt_content' => 'User-agent: *' ) );
	check( 'indeterminate robots filesystem status is visible and blocks edits', ! is_wp_error( $unknown_read ) && 'indeterminate' === $unknown_read['robots_txt_status']['state'] && 'wpcmcp_rank_math_settings_robots_filesystem_unknown' === code( $r ) && false === strpos( wp_json_encode( $unknown_read ), 'filesystem detail' ), array( $unknown_read, $r ) );
	unset( $GLOBALS['rm4_robots_native_result'] );
	update_option( 'blog_public', 0 );
	$private_robots = rm4_get( 'general' );
	check( 'robots.txt view reflects Rank Math blog_public behavior', ! is_wp_error( $private_robots ) && false === $private_robots['robots_txt_status']['site_public'], $private_robots );
	$r = rm4_dry( 'general', array( 'robots_txt_content' => 'User-agent: *' ) );
	check( 'robots.txt edits are refused while Rank Math suppresses the custom file for a private site', 'wpcmcp_rank_math_settings_robots_site_private' === code( $r ), $r );

	// An older checkpoint captured no Local SEO fields; its restore must preserve fields added afterward.
	rm4_reset();
	RankMath\Helper::$modules = array( 'sitemap', '404-monitor', 'llms-txt' );
	update_option( 'rank_math_modules', RankMath\Helper::$modules );
	$legacy_cp = rm4_apply( 'titles', array( 'homepage_title' => 'Legacy title' ) );
	RankMath\Helper::$modules = array( 'sitemap', 'local-seo', '404-monitor', 'llms-txt' );
	update_option( 'rank_math_modules', RankMath\Helper::$modules );
	$newer = rm4_apply( 'titles', array( 'price_range' => '$$$$' ) );
	$legacy_restore = ! is_wp_error( $legacy_cp ) ? call( 'checkpoint-restore', array( 'checkpoint_id' => $legacy_cp['checkpoint_id'], 'dry_run' => true ) ) : $legacy_cp;
	$legacy_restore = is_wp_error( $legacy_restore ) ? $legacy_restore : call( 'checkpoint-restore', array( 'checkpoint_id' => $legacy_cp['checkpoint_id'], 'confirm' => true, 'expected_state_hash' => $legacy_restore['state_hash'] ) );
	check( 'pre-v1.4 checkpoint restore preserves fields it never captured', ! is_wp_error( $newer ) && ! is_wp_error( $legacy_restore ) && '$$$$' === rm4_option( 'titles' )['price_range'] && '%sitename% %page% %sep%' === rm4_option( 'titles' )['homepage_title'], array( $newer, $legacy_restore, rm4_option( 'titles' ) ) );

	// Read-only sitemap probe: exact origin, no redirects/credentials, bounded XML, no entities.
	rm4_reset();
	$r = rm4_get( 'sitemap', true );
	$probe = ! is_wp_error( $r ) && isset( $r['sitemap_probe'] ) ? $r['sitemap_probe'] : array();
	$http = isset( $GLOBALS['rm4_http_calls'][0] ) ? $GLOBALS['rm4_http_calls'][0] : array( '', array() );
	check( 'valid sitemap XML reports index and observed child sitemap', isset( $probe['state'], $probe['index_observed'], $probe['child_sitemaps_observed'] ) && 'valid' === $probe['state'] && true === $probe['index_observed'] && true === $probe['child_sitemaps_observed'], $probe );
	check( 'sitemap probe uses bounded safe HTTP without redirects or credentials', isset( $http[1]['redirection'], $http[1]['timeout'], $http[1]['limit_response_size'], $http[1]['reject_unsafe_urls'] ) && 0 === $http[1]['redirection'] && $http[1]['timeout'] <= 3 && $http[1]['limit_response_size'] <= 262144 && true === $http[1]['reject_unsafe_urls'] && ! isset( $http[1]['cookies'], $http[1]['user'], $http[1]['password'] ), $http );
	$GLOBALS['rm4_http_response'] = array( 'response' => array( 'code' => 200 ), 'body' => '<!DOCTYPE x [<!ENTITY x SYSTEM "file:///etc/passwd">]><sitemapindex>&x;</sitemapindex>' );
	$r = rm4_get( 'sitemap', true );
	check( 'DTD or entity XML is rejected safely', ! is_wp_error( $r ) && 'invalid_xml' === $r['sitemap_probe']['state'], $r );
	$GLOBALS['rm4_http_response'] = array( 'response' => array( 'code' => 200 ), 'body' => '<sitemapindex><sitemap>' );
	$r = rm4_get( 'sitemap', true );
	check( 'malformed XML is reported as invalid', ! is_wp_error( $r ) && 'invalid_xml' === $r['sitemap_probe']['state'], $r );
	$GLOBALS['rm4_http_response'] = new WP_Error( 'http_unavailable', 'private detail must not escape' );
	$r = rm4_get( 'sitemap', true );
	check( 'unavailable HTTP remains a bounded inconclusive probe', ! is_wp_error( $r ) && 'unavailable' === $r['sitemap_probe']['state'] && false === strpos( wp_json_encode( $r ), 'private detail' ), $r );
	$GLOBALS['rm4_http_response'] = array( 'response' => array( 'code' => 302 ), 'body' => '<urlset/>' );
	$r = rm4_get( 'sitemap', true );
	check( 'probe does not follow redirects and reports public HTTP status only', ! is_wp_error( $r ) && 'inconclusive' === $r['sitemap_probe']['state'] && 302 === $r['sitemap_probe']['http_status'], $r );

	// Guard target resolver contract and group separation.
	$target = WPCMCP_Rank_Math_Settings::guardrail_resource_targets( null, 'rank_math_settings', 'general' );
	$other = WPCMCP_Rank_Math_Settings::guardrail_resource_targets( null, 'rank_math_settings', 'other' );
	check( 'resource resolver maps a settings group to conservative SEO impact', is_array( $target ) && in_array( 'seo', $target['areas'], true ) && in_array( 'page', $target['types'], true ), $target );
	check( 'settings writes count as site-wide for post and front page rules', is_array( $target ) && ! empty( $target['site'] ), $target );
	check( 'resource resolver rejects unknown groups', null === $other, $other );
	check( 'resource resolver hook is registered', has_filter( 'wpcmcp_guardrail_resource_targets' ) );
	$layer_one = WPCMCP_Rank_Math_Settings::guardrail_targets( array() );
	$layer_one_target = call_user_func( $layer_one['grenada-wp-control/rank-math-settings-update'], array( 'group' => 'general' ) );
	check( 'Layer 1 setting writes resolve through the resource target contract', is_array( $layer_one_target ) && in_array( 'seo', $layer_one_target['areas'], true ), $layer_one_target );
	check( 'Layer 1 setting writes fail closed for an unknown group', null === call_user_func( $layer_one['grenada-wp-control/rank-math-settings-update'], array( 'group' => 'other' ) ) );

	finish();
}
