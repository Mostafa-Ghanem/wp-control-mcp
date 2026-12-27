<?php
/**
 * RM5: Rank Math 1.0.285 on a site that was never connected and whose wizard was never skipped.
 * RankMath::instantiate() then stores `settings` and `registration` and returns before it creates `manager`, on every request.
 * The classes below copy the visibility, magic access, hooks and order of rank-math.php and includes/module/.
 */
namespace RankMath\Module {
	class Module {
		private $id;
		private $args;
		public function __construct( $id, $args ) { $this->id = $id; $this->args = $args; }
		public function is_disabled() { return isset( $this->args['disabled'] ) && $this->args['disabled']; }
	}
	class Manager {
		public $modules = array();
		private $controls = array();
		public function __construct() {
			$GLOBALS['rm5_managers']++;
			add_action( 'after_setup_theme', array( $this, 'setup_modules' ), 2 );
			add_filter( 'rank_math/modules', array( $this, 'setup_core' ), 1 );
			add_action( 'rank_math/module_changed', static function ( $module, $state ) { $GLOBALS['rm5_changed'][] = "$module:$state"; }, 10, 2 );
		}
		public function setup_modules() {
			$modules = apply_filters( 'rank_math/modules', array() );
			ksort( $modules );
			foreach ( $modules as $id => $args ) { $this->modules[ $id ] = new Module( $id, $args ); }
		}
		public function setup_core( $modules ) {
			foreach ( array( '404-monitor', 'local-seo', 'redirections', 'rich-snippet', 'sitemap', 'image-seo', 'link-counter' ) as $id ) { $modules[ $id ] = array( 'title' => $id ); }
			$modules['news-sitemap'] = array( 'title' => 'News Sitemap', 'probadge' => true, 'disabled' => true );
			return $modules;
		}
	}
}
namespace RankMath\Redirections {
	class DB { public static function get_redirections( $args = array() ) { return array( 'redirections' => array(), 'count' => 0 ); } }
}
namespace RankMath\Monitor {
	class DB { public static function get_logs( $args ) { return array( 'logs' => array(), 'count' => 0 ); } }
}
namespace RankMath {
	class Settings {
		public function reset() {}
	}
	class Helper {
		public static function get_settings( $key = '' ) { return get_option( 'rank-math-options-' . $key, array() ); }
		public static function get_accessible_post_types() { return array( 'page' ); }
		public static function get_accessible_taxonomies() { return array(); }
		// The native check: a missing manager means that no module is active.
		public static function is_module_active( $id ) { return in_array( $id, get_option( 'rank_math_modules', array() ), true ) && isset( \rank_math()->manager ) && array_key_exists( $id, \rank_math()->manager->modules ); }
		public static function update_modules( $modules ) {
			$stored = get_option( 'rank_math_modules', array() );
			foreach ( $modules as $id => $state ) { $stored = array_values( array_diff( $stored, array( $id ) ) ); if ( 'on' === $state ) { $stored[] = $id; } }
			update_option( 'rank_math_modules', $stored );
		}
	}
}
namespace {
	final class RankMath {
		private $container = array();
		public function __isset( $prop ) { return isset( $this->{$prop} ) || isset( $this->container[ $prop ] ); }
		public function __get( $prop ) { return array_key_exists( $prop, $this->container ) ? $this->container[ $prop ] : ( isset( $this->{$prop} ) ? $this->{$prop} : null ); }
		public function __set( $prop, $value ) { if ( property_exists( $this, $prop ) ) { $this->$prop = $value; return; } $this->container[ $prop ] = $value; }
		public function __construct() {
			$this->container['settings']     = new \RankMath\Settings();
			$this->container['registration'] = (object) array( 'invalid' => ! get_option( 'rank_math_registration_skip' ) );
			if ( $this->container['registration']->invalid ) { return; }
			$this->container['manager'] = new \RankMath\Module\Manager();
		}
	}
	function rank_math() { return $GLOBALS['rm5_plugin']; }
	define( 'RANK_MATH_VERSION', '1.0.285' );
	require dirname( __DIR__ ) . '/lib/rank-math-env.php';
	need( 'includes/class-wpcmcp-seo-abilities.php' );
	need( 'includes/class-wpcmcp-rank-math-onpage.php' );
	foreach ( array( 'guardrails', 'rollback', 'checkpoint-info', 'rank-math-operations', 'rank-math-settings' ) as $module ) { load_module( $module ); }
	WPCMCP_Rank_Math_Operations::boot();

	/* One REST request: Rank Math starts, then after_setup_theme runs. A new request never sees the earlier manager. */
	function request( $registered = false ) {
		foreach ( array( 'after_setup_theme', 'rank_math/modules', 'rank_math/module_changed' ) as $hook ) { unset( $GLOBALS['wps_hooks'][ $hook ] ); }
		$GLOBALS['rm5_managers'] = 0;
		update_option( 'rank_math_registration_skip', $registered );
		$GLOBALS['rm5_plugin'] = new RankMath();
		do_action( 'after_setup_theme' );
	}
	function start( $active, $registered = false ) {
		wps_reset();
		$GLOBALS['rm5_changed'] = array();
		update_option( 'rank_math_version', '1.0.285' );
		update_option( 'rank_math_modules', $active );
		foreach ( array( 'titles' => array( 'homepage_title' => 'Home' ), 'general' => array( 'breadcrumbs' => 'on' ), 'sitemap' => array( 'items_per_page' => 200 ) ) as $group => $map ) { update_option( 'rank-math-options-' . $group, $map ); }
		request( $registered );
	}
	function modules() { $by = array(); foreach ( rm_arr( call( 'rank-math-modules-list' ) )['modules'] ?? array() as $m ) { $by[ $m['slug'] ] = $m; } return $by; }

	start( array( 'sitemap', 'link-counter' ) );
	check( 'the REST state is the real one: settings exist, manager does not', isset( rank_math()->settings ) && ! isset( rank_math()->manager ) && null === rank_math()->manager );
	$by = modules();
	check( 'all six modules are available and writable', 6 === count( array_filter( $by, static function ( $m ) { return $m['available'] && $m['writable']; } ) ), $by );
	check( 'the active state is the stored one', array( 'sitemap' ) === array_keys( array_filter( $by, static function ( $m ) { return $m['active']; } ) ), $by );
	check( 'one manager serves the whole request', 1 === $GLOBALS['rm5_managers'], $GLOBALS['rm5_managers'] );
	check( 'the native check agrees', \RankMath\Helper::is_module_active( 'sitemap' ) );
	check( 'reading does not finish the Rank Math setup', ! get_option( 'rank_math_registration_skip' ) && true === rank_math()->registration->invalid );
	$l = call( 'rank-math-modules-list' );
	check( 'the list says that Rank Math itself is not running', true === ( $l['setup_pending'] ?? null ), $l );

	foreach ( array( 'sitemap', 'titles', 'general' ) as $group ) {
		request();
		$r = call( 'rank-math-settings-get', array( 'group' => $group ) );
		check( "settings-get $group works", ! is_wp_error( $r ) && $group === $r['group'] && true === $r['setup_pending'], $r );
	}
	request();
	$dry = call( 'rank-math-settings-update', array( 'group' => 'sitemap', 'settings' => array( 'items_per_page' => 100 ), 'dry_run' => true ) );
	request();
	$r = is_wp_error( $dry ) ? $dry : call( 'rank-math-settings-update', array( 'group' => 'sitemap', 'settings' => array( 'items_per_page' => 100 ), 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
	check( 'settings-update sitemap works', ! is_wp_error( $r ) && 100 === (int) get_option( 'rank-math-options-sitemap' )['items_per_page'] && true === $r['setup_pending'], $r );

	request();
	$dry = call( 'rank-math-module-set', array( 'module' => 'redirections', 'active' => true, 'dry_run' => true ) );
	check( 'module-set dry_run works', ! is_wp_error( $dry ) && array() === $GLOBALS['rm5_changed'], $dry );
	request();
	$r = is_wp_error( $dry ) ? $dry : call( 'rank-math-module-set', array( 'module' => 'redirections', 'active' => true, 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
	check( 'module-set applies and runs the native watcher', ! is_wp_error( $r ) && in_array( 'redirections', get_option( 'rank_math_modules' ), true ) && array( 'redirections:on' ) === $GLOBALS['rm5_changed'] && true === $r['setup_pending'], $r );
	request();
	$l = call( 'rank-math-redirections-list' );
	check( 'redirections-list works', ! is_wp_error( $l ) && 0 === $l['total'] && true === $l['setup_pending'], $l );
	request();
	check( 'an inactive 404 monitor is still refused', 'wpcmcp_rank_math_unavailable' === code( call( 'rank-math-404-list' ) ) );
	update_option( 'rank_math_modules', array( '404-monitor' ) );
	request();
	$l = call( 'rank-math-404-list' );
	check( '404-list works', ! is_wp_error( $l ) && 0 === $l['total'], $l );

	/* The schema field asks for rich-snippet: installed and switched on, also in this state. */
	request();
	check( 'on-page schema needs rich-snippet', 'wpcmcp_seo_module_inactive' === code( WPCMCP_Rank_Math_Onpage::check_key( 'rank_math', 'rank_math_schema_Article' ) ) );
	update_option( 'rank_math_modules', array( 'rich-snippet' ) );
	request();
	check( 'on-page schema works', true === WPCMCP_Rank_Math_Onpage::check_key( 'rank_math', 'rank_math_schema_Article' ) );

	/* Nothing is loosened. */
	start( array( 'sitemap' ) );
	add_filter( 'rank_math/modules', static function ( $m ) { unset( $m['image-seo'] ); $m['local-seo']['disabled'] = true; return $m; }, 20 );
	$by = modules();
	check( 'a module that is missing or disabled in this edition stays unavailable', ! $by['image-seo']['available'] && ! $by['local-seo']['available'] && $by['sitemap']['available'], $by );
	start( array( 'sitemap' ) );
	$GLOBALS['wps']['denied'] = array( 'rank_math_sitemap' );
	check( 'the capability is still needed', 'wpcmcp_forbidden' === code( call( 'rank-math-module-set', array( 'module' => 'sitemap', 'active' => false, 'dry_run' => true ) ) ) );
	start( array( 'sitemap' ) );
	unset( rank_math()->registration->invalid );
	check( 'a missing manager for any other reason stays unavailable', 0 === count( array_filter( modules(), static function ( $m ) { return $m['available']; } ) ) && 0 === $GLOBALS['rm5_managers'] );

	/* A connected or skipped site keeps its own manager. */
	start( array( 'sitemap' ), true );
	$own = rank_math()->manager;
	$l   = call( 'rank-math-modules-list' );
	check( 'a registered site uses the native manager', $own === rank_math()->manager && 1 === $GLOBALS['rm5_managers'] && true === $l['modules'][0]['available'] && false === ( $l['setup_pending'] ?? null ), $l );
	finish();
}
