<?php
/** RM2: Rank Math modules, redirections, 404 list and the seo guardrail area. Native classes are stubbed. */
namespace RankMath\Redirections {
	class DB {
		public static function get_redirections( $args = array() ) {
			$all = array_values( array_filter( $GLOBALS['rm_rows'], static function ( $r ) use ( $args ) { return 'any' === ( $args['status'] ?? 'any' ) ? 'trashed' !== $r['status'] : $r['status'] === $args['status']; } ) );
			$limit = $args['limit'] ?? 10; $paged = $args['paged'] ?? 1;
			return array( 'redirections' => array_slice( $all, ( $paged - 1 ) * $limit, $limit ), 'count' => count( $all ) );
		}
		public static function get_redirection_by_id( $id, $status = 'all' ) { return $GLOBALS['rm_rows'][ $id ] ?? false; }
		public static function change_status( $ids, $status ) { foreach ( (array) $ids as $id ) { $GLOBALS['rm_rows'][ $id ]['status'] = $status; } return 1; }
	}
	class Redirection {
		private $data;
		public static function from( $data ) {
			// Like the native model: a leading slash is cut and the rest kept, anything else is URL-decoded.
			foreach ( $data['sources'] as $i => $s ) {
				$p = trim( strip_tags( $s['pattern'] ) );
				if ( 'exact' === $s['comparison'] ) { $p = '/' === $p[0] ? ltrim( $p, '/' ) : urldecode( $p ); }
				$data['sources'][ $i ] = array( 'ignore' => empty( $s['ignore'] ) ? '' : 'case', 'pattern' => $p, 'comparison' => $s['comparison'] );
			}
			$r = new self(); $r->data = $data; return $r;
		}
		public function save() {
			if ( ! empty( $GLOBALS['rm_fail_save'] ) ) { return false; }
			$d = $this->data; $id = $d['id'] ?? ++$GLOBALS['rm_next'];
			$GLOBALS['rm_rows'][ $id ] = array( 'id' => (string) $id, 'sources' => $d['sources'], 'url_to' => $d['url_to'], 'header_code' => (string) $d['header_code'], 'status' => $d['status'], 'hits' => '0' );
			if ( ! empty( $GLOBALS['rm_corrupt'] ) ) { $GLOBALS['rm_rows'][ $id ]['url_to'] = 'https://example.test/wrong'; $GLOBALS['rm_corrupt'] = false; }
			return $id;
		}
	}
	class Cache { public static function purge( $ids ) { $GLOBALS['rm_purged'][] = $ids; } }
}
namespace RankMath\Monitor {
	class DB { public static function get_logs( $args ) { $GLOBALS['rm_log_args'] = $args; return array( 'logs' => $GLOBALS['rm_logs'], 'count' => count( $GLOBALS['rm_logs'] ) ); } }
}
namespace RankMath\Instant_Indexing {
	class Api {
		public static $instance = null;
		public static $get_calls = 0;
		public static $key_generated = false;
		public static $submit_calls = array();
		public static $next_result = true;
		public static $next_code = 200;
		public static $next_throw = false;
		public static $key = 'native-key';
		public $last_response_header_code = 0;

		public static function reset() {
			self::$instance      = null;
			self::$get_calls     = 0;
			self::$key_generated = false;
			self::$submit_calls  = array();
			self::$next_result   = true;
			self::$next_code     = 200;
			self::$next_throw    = false;
			self::$key           = 'native-key';
		}

		public function get_key() { return self::$key; }

		public static function get() {
			self::$get_calls++;
			if ( null === self::$instance ) {
				self::$instance      = new self();
				self::$key_generated = true;
			}
			return self::$instance;
		}

		public function submit( $urls, $is_manual = false ) {
			self::$submit_calls[] = array( 'urls' => $urls, 'manual' => $is_manual );
			if ( self::$next_throw ) {
				throw new \RuntimeException( 'Upstream secret-key-12345 raw failure' );
			}
			$this->last_response_header_code = self::$next_code;
			return self::$next_result;
		}

		public function get_response_code() {
			return $this->last_response_header_code;
		}
	}
}
namespace RankMath {
	class Helper {
		public static function is_woocommerce_active() {
			return ! empty( $GLOBALS['rm_woo_active'] );
		}
		public static function update_modules( $modules ) {
			$stored = get_option( 'rank_math_modules', array() );
			foreach ( $modules as $slug => $state ) { $stored = array_values( array_diff( $stored, array( $slug ) ) ); if ( 'on' === $state ) { $stored[] = $slug; } }
			if ( empty( $GLOBALS['rm_ignore_module'] ) ) { update_option( 'rank_math_modules', $stored ); }
		}
	}
}
namespace {
	class RM2_Module {
		private $disabled;
		public function __construct( $disabled = false ) { $this->disabled = (bool) $disabled; }
		public function is_disabled() { return $this->disabled; }
	}
	class RM2_Manager {
		public $modules = array();
		public $available_modules = array( 'sitemap', 'local-seo', 'redirections', 'rich-snippet', '404-monitor', 'image-seo', 'llms-txt', 'instant-indexing', 'woocommerce', 'acf' );
		public function setup_modules() {
			$this->modules = array();
			foreach ( $this->available_modules as $slug ) {
				$disabled = false;
				if ( 'woocommerce' === $slug ) {
					$disabled = ! \RankMath\Helper::is_woocommerce_active();
				} elseif ( 'acf' === $slug ) {
					$disabled = ! empty( $GLOBALS['rm_acf_disabled'] );
				}
				$this->modules[ $slug ] = new RM2_Module( $disabled );
			}
		}
	}

	define( 'RANK_MATH_VERSION', '1.0.285' );
	require dirname( __DIR__ ) . '/lib/rank-math-env.php';
	function rank_math() {
		static $instance = null;
		if ( null === $instance ) { $instance = (object) array( 'manager' => new RM2_Manager() ); }
		return $instance;
	}
	need( 'includes/class-wpcmcp-seo-abilities.php' );
	need( 'includes/class-wpcmcp-rank-math-onpage.php' );
	load_module( 'guardrails' );
	load_module( 'rollback' );
	load_module( 'checkpoint-info' );
	load_module( 'rank-math-operations' );
	WPCMCP_Rank_Math_Operations::boot(); // The registry boots once per process.
	manifest_ops();
	function manifest_ops() {
		$want = preg_split( '/\s+/', trim( file_get_contents( dirname( __DIR__ ) . '/manifest/rank-math-operations.txt' ) ) ); $have = array();
		foreach ( WPCMCP_Module_Registry::definitions() as $n => $d ) { if ( 0 === strpos( substr( $n, strlen( WPT_PREFIX ) ), 'rank-math-' ) ) { $have[] = substr( $n, strlen( WPT_PREFIX ) ); } }
		sort( $want ); sort( $have ); check( 'manifest matches', $want === $have, $have );
	}
	function fixture() {
		wps_reset();
		unset( $GLOBALS['wps_home'] );
		\RankMath\Instant_Indexing\Api::reset();
		$GLOBALS['rm_rows'] = array(); $GLOBALS['rm_next'] = 0; $GLOBALS['rm_logs'] = array(); $GLOBALS['rm_purged'] = array(); $GLOBALS['rm_fail_save'] = $GLOBALS['rm_corrupt'] = $GLOBALS['rm_ignore_module'] = false;
		$GLOBALS['rm_woo_active'] = true; $GLOBALS['rm_acf_disabled'] = false; $GLOBALS['rm_changed'] = array();
		rank_math()->registration = (object) array( 'invalid' => false );
		rank_math()->manager->modules = array();
		rank_math()->manager->available_modules = array( 'sitemap', 'local-seo', 'redirections', 'rich-snippet', '404-monitor', 'image-seo', 'llms-txt', 'instant-indexing', 'woocommerce', 'acf' );
		$GLOBALS['wps']['options']['rank_math_modules'] = array( 'redirections', '404-monitor', 'link-counter' );
		$GLOBALS['wps']['options']['rewrite_rules'] = array( 'rule' => 'cached' );
		register_post_type( 'post', array( 'public' => true, 'publicly_queryable' => true ) );
		register_post_type( 'page', array( 'public' => true, 'publicly_queryable' => false ) );
		register_post_type( 'internal_note', array( 'public' => false, 'publicly_queryable' => false ) );
		wps_post( 10, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'protected' ) );
		wps_post( 11, array( 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'public-post' ) );
		wps_post( 12, array( 'post_type' => 'post', 'post_status' => 'draft', 'post_name' => 'draft-post' ) );
		wps_post( 13, array( 'post_type' => 'post', 'post_status' => 'publish', 'post_name' => 'secret-post', 'post_password' => 'pw' ) );
		wps_post( 14, array( 'post_type' => 'internal_note', 'post_status' => 'publish', 'post_name' => 'private-cpt' ) );
	}
	function w( $name, $input ) {
		$dry = call( $name, $input + array( 'dry_run' => true ) );
		return is_wp_error( $dry ) ? $dry : call( $name, $input + array( 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
	}
	function w_rest_module_set( $input ) {
		rank_math()->manager->modules = array();
		$dry = call( 'rank-math-module-set', $input + array( 'dry_run' => true ) );
		if ( is_wp_error( $dry ) ) { return $dry; }
		// A confirmed write arrives in a new REST request with a fresh manager.
		rank_math()->manager->modules = array();
		return call( 'rank-math-module-set', $input + array( 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
	}
	function restore_cp( $cp ) { return w( 'checkpoint-restore', array( 'checkpoint_id' => (int) $cp ) ); }
	function create( $source, $dest = '/target', $extra = array() ) { return w( 'rank-math-redirection-create', array( 'source' => $source, 'destination' => $dest, 'code' => 301 ) + $extra ); }
	function stored() { return get_option( 'rank_math_modules', array() ); }

	fixture();
	$list = rm_arr( call( 'rank-math-modules-list' ) );
	$by = array(); foreach ( $list['modules'] ?? array() as $m ) { $by[ $m['slug'] ] = $m; }
	$available = count( array_filter( $by, static function ( $m ) { return true === $m['available']; } ) );
	check( 'ten modules are listed', 10 === count( $by ), $list );
	check( 'the empty REST registry is initialized with all ten installed modules', 10 === $available && true === $by['redirections']['active'] && false === $by['sitemap']['active'] && true === $by['image-seo']['writable'] && true === $by['llms-txt']['writable'] && true === $by['instant-indexing']['writable'] && true === $by['woocommerce']['writable'] && true === $by['acf']['writable'], $by );

	/* Dependency-present and dependency-absent states for woocommerce and acf. */
	$GLOBALS['rm_woo_active'] = false; $GLOBALS['rm_acf_disabled'] = true;
	rank_math()->manager->modules = array();
	$list = rm_arr( call( 'rank-math-modules-list' ) );
	$by = array(); foreach ( $list['modules'] ?? array() as $m ) { $by[ $m['slug'] ] = $m; }
	check( 'woocommerce and acf report unavailable when dependencies are absent', false === $by['woocommerce']['available'] && false === $by['woocommerce']['writable'] && false === $by['acf']['available'] && false === $by['acf']['writable'], $by );
	check( 'disabled woocommerce cannot be toggled', 'wpcmcp_rank_math_unavailable' === code( w( 'rank-math-module-set', array( 'module' => 'woocommerce', 'active' => true ) ) ) );
	check( 'disabled acf cannot be toggled', 'wpcmcp_rank_math_unavailable' === code( w( 'rank-math-module-set', array( 'module' => 'acf', 'active' => true ) ) ) );
	$GLOBALS['rm_woo_active'] = true; $GLOBALS['rm_acf_disabled'] = false;
	rank_math()->manager->modules = array();

	/* llms-txt invalidates rewrite rules on apply AND on restore, and fires rank_math/module_changed. */
	add_action( 'rank_math/module_changed', static function ( $slug, $state ) { $GLOBALS['rm_changed'][] = "$slug:$state"; }, 10, 2 );
	$r = w_rest_module_set( array( 'module' => 'llms-txt', 'active' => true ) );
	check( 'llms-txt activates, invalidates rewrite rules, and fires module_changed', ! is_wp_error( $r ) && in_array( 'llms-txt', stored(), true ) && false === get_option( 'rewrite_rules', false ) && array( 'llms-txt:on' ) === $GLOBALS['rm_changed'], array( $r, $GLOBALS['rm_changed'] ) );
	update_option( 'rewrite_rules', array( 'rule' => 'rebuilt' ) );
	$x = is_wp_error( $r ) ? $r : restore_cp( $r['checkpoint_id'] );
	check( 'llms-txt restore invalidates rewrite rules and fires module_changed', ! is_wp_error( $x ) && ! in_array( 'llms-txt', stored(), true ) && false === get_option( 'rewrite_rules', false ) && array( 'llms-txt:on', 'llms-txt:off' ) === $GLOBALS['rm_changed'], array( $x, $GLOBALS['rm_changed'] ) );

	/* Dual capability checks for the four new modules. */
	$GLOBALS['wps']['denied'] = array( 'rank_math_general' );
	foreach ( array( 'llms-txt', 'instant-indexing', 'woocommerce', 'acf' ) as $mod ) {
		check( "$mod requires rank_math_general", 'wpcmcp_forbidden' === code( w( 'rank-math-module-set', array( 'module' => $mod, 'active' => true ) ) ) );
	}
	$GLOBALS['wps']['denied'] = array();

	/* Toggling instant-indexing, woocommerce, acf works when available. */
	foreach ( array( 'instant-indexing', 'woocommerce', 'acf' ) as $mod ) {
		$r = w_rest_module_set( array( 'module' => $mod, 'active' => true ) );
		check( "$mod activates", ! is_wp_error( $r ) && in_array( $mod, stored(), true ), $r );
		$x = is_wp_error( $r ) ? $r : restore_cp( $r['checkpoint_id'] );
		check( "$mod restores", ! is_wp_error( $x ) && ! in_array( $mod, stored(), true ), $x );
	}
	$r = w_rest_module_set( array( 'module' => 'sitemap', 'active' => true ) );
	check( 'module set initializes an empty REST registry and activates the module', ! is_wp_error( $r ) && array( 'redirections', '404-monitor', 'link-counter', 'sitemap' ) === stored(), $r );
	$x = restore_cp( $r['checkpoint_id'] );
	check( 'restore returns the module membership', ! is_wp_error( $x ) && ! in_array( 'sitemap', stored(), true ) && in_array( 'link-counter', stored(), true ), $x );
	$r = w_rest_module_set( array( 'module' => 'redirections', 'active' => false ) );
	check( 'module set initializes an empty REST registry and deactivates the module', ! is_wp_error( $r ) && ! in_array( 'redirections', stored(), true ) && in_array( '404-monitor', stored(), true ) && in_array( 'link-counter', stored(), true ), $r );
	$x = is_wp_error( $r ) ? $r : restore_cp( $r['checkpoint_id'] );
	check( 'REST module deactivation can be restored', ! is_wp_error( $x ) && in_array( 'redirections', stored(), true ), $x );
	check( 'unknown module is refused', 'ability_invalid_input' === code( call( 'rank-math-module-set', array( 'module' => 'link-counter', 'active' => false, 'dry_run' => true ) ) ) );
	rank_math()->manager->modules = array();
	rank_math()->manager->available_modules = array( 'sitemap', 'local-seo', 'redirections', 'rich-snippet', '404-monitor' );
	check( 'a module absent from the installed Rank Math edition is refused', 'wpcmcp_rank_math_unavailable' === code( w( 'rank-math-module-set', array( 'module' => 'image-seo', 'active' => true ) ) ) );
	rank_math()->manager->available_modules[] = 'image-seo';
	check( 'a string boolean is refused', 'ability_invalid_input' === code( call( 'rank-math-module-set', array( 'module' => 'sitemap', 'active' => 'true', 'dry_run' => true ) ) ) );
	check( 'the callback itself refuses a value that is not a boolean', 'wpcmcp_rank_math_invalid_value' === code( WPCMCP_Rank_Math_Operations::module_set( array( 'module' => 'redirections', 'active' => 'true', 'dry_run' => true ) ) ) );
	$GLOBALS['wps']['denied'] = array( 'rank_math_sitemap' );
	check( 'the Rank Math capability is needed', 'wpcmcp_forbidden' === code( w( 'rank-math-module-set', array( 'module' => 'sitemap', 'active' => true ) ) ) );
	$GLOBALS['wps']['denied'] = array( 'manage_options' );
	check( 'manage_options is needed', 'ability_invalid_permissions' === code( call( 'rank-math-modules-list' ) ) );
	$GLOBALS['wps']['denied'] = array(); $GLOBALS['rm_ignore_module'] = true;
	$r = w( 'rank-math-module-set', array( 'module' => 'sitemap', 'active' => true ) );
	check( 'a change that does not stick is reported', 'wpcmcp_write_failed' === code( $r ), $r );

	fixture();
	$r = create( '/old-page' );
	check( 'create', ! is_wp_error( $r ) && 1 === count( $GLOBALS['rm_rows'] ) && 'old-page' === $GLOBALS['rm_rows'][1]['sources'][0]['pattern'] && 1 === $r['redirection']['id'] && '/old-page' === $r['redirection']['source'], $r );
	$cp = $r['checkpoint_id'];
	check( 'duplicate source is refused', 'wpcmcp_rank_math_redirect_duplicate' === code( create( '/old-page/' ) ) );
	check( 'loop onto itself is refused', 'wpcmcp_rank_math_redirect_cycle' === code( create( '/a', '/a' ) ) );
	check( 'a cycle is refused', 'wpcmcp_rank_math_redirect_cycle' === code( create( '/target', '/old-page' ) ) );
	foreach ( array( '/wp-admin/x', '/wp-json/wp-control-mcp/mcp', '/wp-login.php', '/' ) as $p ) { check( "protected $p is refused", 'wpcmcp_rank_math_redirect_protected' === code( create( $p ) ) ); }
	foreach ( array( 'https://other.test/x', 'relative', '/a?b=1', '/a/../b' ) as $p ) { check( "source $p is refused", is_wp_error( create( $p ) ) ); }
	check( 'external destination is refused', is_wp_error( create( '/e', 'https://other.test/' ) ) );
	$GLOBALS['rm_rows'][50] = array( 'id' => '50', 'sources' => array( array( 'pattern' => 'blog', 'comparison' => 'start' ) ), 'url_to' => 'https://example.test/z', 'header_code' => '301', 'status' => 'active' );
	check( 'a wildcard match is ambiguous', 'wpcmcp_rank_math_redirect_ambiguous' === code( create( '/blog/post' ) ) );
	$GLOBALS['rm_rows'][50]['sources'] = array( array( 'pattern' => 'shop/', 'comparison' => 'start' ) );
	check( 'a start pattern matches without its end slash, as Rank Math does', 'wpcmcp_rank_math_redirect_ambiguous' === code( create( '/shopping' ) ) );
	$GLOBALS['rm_rows'][50]['sources'] = array( array( 'pattern' => '^news-\\\\d+$', 'comparison' => 'regex' ) );
	check( 'a regex stored with doubled backslashes still matches', 'wpcmcp_rank_math_redirect_ambiguous' === code( create( '/news-12' ) ) );
	unset( $GLOBALS['rm_rows'][50] );
	$GLOBALS['rm_next'] = 1;
	$x = restore_cp( $cp );
	check( 'restoring a create trashes it', ! is_wp_error( $x ) && 'trashed' === $GLOBALS['rm_rows'][1]['status'], $x );

	fixture();
	$id = create( '/one' )['redirection']['id'];
	$GLOBALS['rm_rows'][ $id ]['hits'] = '40';
	$r = w( 'rank-math-redirection-update', array( 'id' => $id, 'destination' => '/new-target', 'code' => 302, 'status' => 'inactive' ) );
	check( 'update', ! is_wp_error( $r ) && '302' === $GLOBALS['rm_rows'][ $id ]['header_code'] && 'inactive' === $GLOBALS['rm_rows'][ $id ]['status'], $r );
	$GLOBALS['rm_rows'][ $id ]['hits'] = '99';
	$x = restore_cp( $r['checkpoint_id'] );
	check( 'update restore keeps the id and ignores hits', ! is_wp_error( $x ) && 'https://example.test/target' === $GLOBALS['rm_rows'][ $id ]['url_to'] && 'active' === $GLOBALS['rm_rows'][ $id ]['status'], $x );
	$r = w( 'rank-math-redirection-update', array( 'id' => $id, 'destination' => '/new-target' ) );
	$GLOBALS['rm_rows'][ $id ]['url_to'] = 'https://example.test/someone-else';
	check( 'an unrelated replacement is not overwritten', is_wp_error( restore_cp( $r['checkpoint_id'] ) ) && 'https://example.test/someone-else' === $GLOBALS['rm_rows'][ $id ]['url_to'] );
	$r = w( 'rank-math-redirection-delete', array( 'id' => $id ) );
	check( 'delete trashes', ! is_wp_error( $r ) && 'trashed' === $GLOBALS['rm_rows'][ $id ]['status'], $r );
	$x = restore_cp( $r['checkpoint_id'] );
	check( 'delete restore brings the same id back', ! is_wp_error( $x ) && 'active' === $GLOBALS['rm_rows'][ $id ]['status'], $x );
	$r = w( 'rank-math-redirection-delete', array( 'id' => $id ) );
	unset( $GLOBALS['rm_rows'][ $id ] );
	$x = restore_cp( $r['checkpoint_id'] );
	check( 'an expired trash entry fails in a controlled way', is_wp_error( $x ), $x );

	fixture();
	$r = create( '/%D8%B9%D9%86-old' );
	check( 'an encoded source is stored decoded, the form Rank Math compares', ! is_wp_error( $r ) && 'عن-old' === $GLOBALS['rm_rows'][1]['sources'][0]['pattern'], $r );
	$x = is_wp_error( $r ) ? $r : restore_cp( $r['checkpoint_id'] );
	check( 'an encoded source can be restored', ! is_wp_error( $x ) && 'trashed' === $GLOBALS['rm_rows'][1]['status'], $x );
	$GLOBALS['rm_rows'][7] = array( 'id' => '7', 'sources' => array( array( 'pattern' => 'a+b%20c', 'comparison' => 'exact', 'ignore' => '' ) ), 'url_to' => 'https://example.test/t', 'header_code' => '301', 'status' => 'active' );
	$r = w( 'rank-math-redirection-update', array( 'id' => 7, 'code' => 302 ) );
	check( 'an update keeps the stored pattern as it is', ! is_wp_error( $r ) && 'a+b%20c' === $GLOBALS['rm_rows'][7]['sources'][0]['pattern'], $r );
	check( 'a source that Rank Math would strip is refused', 'wpcmcp_rank_math_redirect_invalid' === code( create( '/a%3Cb%3E' ) ) && 'wpcmcp_rank_math_redirect_invalid' === code( create( '/a%20' ) ) );

	fixture();
	$GLOBALS['rm_corrupt'] = true;
	$r = create( '/corrupt' );
	check( 'a wrong stored value is compensated', 'wpcmcp_write_failed' === code( $r ) && 'trashed' === $GLOBALS['rm_rows'][1]['status'], array( $r, $GLOBALS['rm_rows'] ) );
	$GLOBALS['rm_fail_save'] = true;
	check( 'a failed save fails', 'wpcmcp_write_failed' === code( create( '/nosave' ) ) );
	$GLOBALS['wps']['options']['rank_math_modules'] = array();
	check( 'an inactive module is refused', 'wpcmcp_rank_math_unavailable' === code( create( '/x' ) ) );
	fixture();
	$GLOBALS['wps']['denied'] = array( 'rank_math_redirections' );
	check( 'redirect capability is needed', 'wpcmcp_forbidden' === code( call( 'rank-math-redirections-list' ) ) );

	fixture();
	$GLOBALS['rm_logs'] = array( array( 'uri' => 'missing/page?token=secret#frag', 'times_accessed' => '7', 'accessed' => '2026-01-01 00:00:00', 'referer' => 'https://ref.test', 'user_agent' => 'UA' ) );
	$l = call( 'rank-math-404-list', array( 'per_page' => 10, 'page' => 2 ) );
	check( '404 list is paginated', 10 === ( $GLOBALS['rm_log_args']['limit'] ?? 0 ) && 2 === ( $GLOBALS['rm_log_args']['paged'] ?? 0 ), $l );
	check( '404 list is redacted', array( array( 'path' => '/missing/page', 'hits' => 7, 'last_seen' => '2026-01-01 00:00:00' ) ) === ( $l['items'] ?? null ), $l );
	check( 'per_page is bounded', 'ability_invalid_input' === code( call( 'rank-math-404-list', array( 'per_page' => 500 ) ) ) );
	$GLOBALS['wps']['denied'] = array( 'rank_math_404_monitor' );
	check( '404 capability is needed', 'wpcmcp_forbidden' === code( call( 'rank-math-404-list' ) ) );

	/* Guardrails: area seo, front page and post rules, redirect endpoints, the resolver filter. */
	fixture();
	check( 'seo is a guardrail area', in_array( 'seo', WPCMCP_Guardrails::AREAS, true ) );
	WPCMCP_Guardrails::save( array( array( 'type' => 'area', 'value' => 'seo' ) ), 'allow' );
	check( 'seo area blocks module writes', 'wpcmcp_guardrail_blocked' === code( w( 'rank-math-module-set', array( 'module' => 'sitemap', 'active' => true ) ) ) );
	check( 'seo area blocks redirects', 'wpcmcp_guardrail_blocked' === code( create( '/x' ) ) );
	WPCMCP_Guardrails::save( array( array( 'type' => 'post', 'value' => 10 ) ), 'allow' );
	check( 'a post rule blocks a site-wide module write', 'wpcmcp_guardrail_blocked' === code( w( 'rank-math-module-set', array( 'module' => 'sitemap', 'active' => true ) ) ) );
	check( 'a post rule blocks redirecting to it', 'wpcmcp_guardrail_blocked' === code( create( '/x', '/protected' ) ) );
	$y = create( '/y' ); check( 'a post rule allows unrelated redirects', ! is_wp_error( $y ), $y );
	WPCMCP_Guardrails::save( array(), 'allow' );
	$r = create( '/guarded', '/protected' );
	WPCMCP_Guardrails::save( array( array( 'type' => 'post', 'value' => 10 ) ), 'allow' );
	check( 'restore checks the guardrail', 'wpcmcp_guardrail_blocked' === code( restore_cp( $r['checkpoint_id'] ) ) );
	$info = WPCMCP_Guardrail_Targets::resource( 'rank_math_settings', 'titles' );
	check( 'settings resolve conservatively', true === ( $info['site'] ?? false ) && in_array( 'seo', $info['areas'] ?? array(), true ), $info );
	add_filter( 'wpcmcp_guardrail_resource_targets', static function ( $t, $type, $id ) { return 'custom' === $type ? array( 'posts' => array( 10 ) ) : $t; }, 10, 3 );
	check( 'the resolver filter gets type and id', array( 'posts' => array( 10 ) ) === WPCMCP_Guardrail_Targets::resource( 'custom', '1' ) );
	/* A module that is on but whose table is missing. */
	fixture();
	$GLOBALS['wpdb'] = new class() { public $prefix = 'wp_'; public function prepare( $q, $v ) { return $v; } public function get_var( $q ) { return null; } };
	check( 'a missing table is refused', 'wpcmcp_rank_math_unavailable' === code( create( '/x' ) ) && 'wpcmcp_rank_math_unavailable' === code( call( 'rank-math-404-list' ) ) );
	unset( $GLOBALS['wpdb'] );

	/* IndexNow submission (rank-math-indexnow-submit). */
	fixture();
	$GLOBALS['wps']['options']['rank_math_modules'] = array( 'instant-indexing' );
	$in_ability = wp_get_ability( WPT_PREFIX . 'rank-math-indexnow-submit' );
	check( 'indexnow ability is non-idempotent write', $in_ability && false === ( $in_ability->get_meta()['annotations']['idempotent'] ?? null ), $in_ability ? $in_ability->get_meta() : null );

	/* Dry run: validates, resolves, deduplicates, zero network calls, zero key generation, zero audits. */
	$dry = call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 10, 11, 10 ), 'dry_run' => true ) );
	check( 'indexnow dry_run by post_ids resolves and deduplicates without API call or key generation', ! is_wp_error( $dry ) && true === $dry['dry_run'] && 0 === $dry['submitted_count'] && array( 'https://example.test/?p=10', 'https://example.test/?p=11' ) === $dry['urls'] && 0 === \RankMath\Instant_Indexing\Api::$get_calls && false === \RankMath\Instant_Indexing\Api::$key_generated && 0 === count( audits() ), $dry );
	$dry_u = call( 'rank-math-indexnow-submit', array( 'urls' => array( 'https://example.test/?p=11', 'https://example.test:443/?p=11' ), 'dry_run' => true ) );
	check( 'indexnow dry_run by canonical URLs accepts effective default port and deduplicates', ! is_wp_error( $dry_u ) && array( 'https://example.test/?p=11' ) === $dry_u['urls'] && 0 === \RankMath\Instant_Indexing\Api::$get_calls, $dry_u );

	/* Confirmation gate. */
	check( 'indexnow requires confirm=true', 'wpcmcp_confirmation_required' === code( call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 10 ) ) ) ) );
	check( 'indexnow rejects confirm=false', 'wpcmcp_confirmation_required' === code( call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 10 ), 'confirm' => false ) ) ) );
	check( 'indexnow dry_run wins over confirm', ! is_wp_error( call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 10 ), 'dry_run' => true, 'confirm' => true ) ) ) && 0 === \RankMath\Instant_Indexing\Api::$get_calls );

	/* Live submission: single native call, sanitized audit with actor/count/status. */
	\RankMath\Instant_Indexing\Api::$next_result = true;
	\RankMath\Instant_Indexing\Api::$next_code   = 202;
	$live = call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 10, 11, 10 ), 'confirm' => true ) );
	check( 'indexnow live submit invokes native Api::submit once with manual=true', ! is_wp_error( $live ) && false === $live['dry_run'] && 2 === $live['submitted_count'] && 202 === $live['response_code'] && 1 === count( \RankMath\Instant_Indexing\Api::$submit_calls ) && true === \RankMath\Instant_Indexing\Api::$submit_calls[0]['manual'] && array( 'https://example.test/?p=10', 'https://example.test/?p=11' ) === \RankMath\Instant_Indexing\Api::$submit_calls[0]['urls'], $live );
	$all_audits = audits();
	$last       = end( $all_audits );
	check( 'indexnow live success is audited with actor, count, and status', is_array( $last ) && 'rank-math-indexnow-submit' === $last['ability_name'] && 7 === $last['actor_user_id'] && 'success' === $last['status'] && false !== strpos( $last['resource_id'], '2' ) && false !== strpos( $last['resource_id'], '202' ), $last );

	/* Live failure: sanitized WP_Error and sanitized failure audit (no raw error/key leak). */
	\RankMath\Instant_Indexing\Api::reset();
	\RankMath\Instant_Indexing\Api::$next_result = false;
	\RankMath\Instant_Indexing\Api::$next_code   = 429;
	$fail = call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 10 ), 'confirm' => true ) );
	check( 'indexnow native false returns sanitized error and audits failure', 'wpcmcp_indexnow_submit_failed' === code( $fail ) && 429 === err( $fail, 'response_code' ) && 'failed' === last_audit( 'status' ), $fail );
	\RankMath\Instant_Indexing\Api::reset();
	\RankMath\Instant_Indexing\Api::$next_throw = true;
	$ex = call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 10 ), 'confirm' => true ) );
	$ex_audits = audits();
	check( 'indexnow exception does not leak raw upstream text or key', 'wpcmcp_indexnow_submit_failed' === code( $ex ) && false === strpos( $ex->get_error_message(), 'secret-key-12345' ) && false === strpos( json_encode( end( $ex_audits ) ), 'secret-key-12345' ), $ex );

	/* Rank Math makes its key when the module loads, so there is none in the request that switched the module on. */
	\RankMath\Instant_Indexing\Api::reset();
	\RankMath\Instant_Indexing\Api::$key = '';
	$no_key = call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 10 ), 'confirm' => true ) );
	check( 'indexnow without a native key is refused before any submission', 'wpcmcp_rank_math_unavailable' === code( $no_key ) && array() === \RankMath\Instant_Indexing\Api::$submit_calls, $no_key );

	/* Mutually exclusive inputs, batch bounds, URL/origin/post eligibility bounds. */
	\RankMath\Instant_Indexing\Api::reset();
	check( 'indexnow refuses both urls and post_ids', 'wpcmcp_rank_math_invalid_value' === code( call( 'rank-math-indexnow-submit', array( 'urls' => array( 'https://example.test/?p=10' ), 'post_ids' => array( 10 ), 'dry_run' => true ) ) ) );
	check( 'indexnow refuses neither urls nor post_ids', 'wpcmcp_rank_math_invalid_value' === code( call( 'rank-math-indexnow-submit', array( 'dry_run' => true ) ) ) );
	check( 'indexnow refuses >20 post_ids even with duplicates', 'ability_invalid_input' === code( call( 'rank-math-indexnow-submit', array( 'post_ids' => array_fill( 0, 21, 10 ), 'dry_run' => true ) ) ) );
	check( 'indexnow refuses empty urls', 'ability_invalid_input' === code( call( 'rank-math-indexnow-submit', array( 'urls' => array(), 'dry_run' => true ) ) ) );
	check( 'indexnow refuses draft, password-protected, private CPT, and missing posts', 'wpcmcp_rank_math_invalid_value' === code( call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 12 ), 'dry_run' => true ) ) ) && 'wpcmcp_rank_math_invalid_value' === code( call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 13 ), 'dry_run' => true ) ) ) && 'wpcmcp_rank_math_invalid_value' === code( call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 14 ), 'dry_run' => true ) ) ) && 'wpcmcp_rank_math_invalid_value' === code( call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 9999 ), 'dry_run' => true ) ) ) );
	foreach ( array(
		'http://example.test/?p=10',
		'https://other.test/?p=10',
		'https://example.test:8443/?p=10',
		'https://user:pass@example.test/?p=10',
		'https://example.test/?p=10#section',
		'https://example.test/?p=10&utm_source=x',
		'https://example.test/protected',
		'https://example.test/?p=12',
	) as $bad_url ) {
		check( "indexnow refuses $bad_url", 'wpcmcp_rank_math_invalid_value' === code( call( 'rank-math-indexnow-submit', array( 'urls' => array( $bad_url ), 'dry_run' => true ) ) ) );
	}
	$GLOBALS['wps_home'] = 'https://other-origin.test';
	check( 'indexnow checks generated permalink origin against home_url', 'wpcmcp_rank_math_invalid_value' === code( call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 10 ), 'dry_run' => true ) ) ) );
	unset( $GLOBALS['wps_home'] );

	/* Gates: setup pending, inactive module, capabilities, guardrails. */
	rank_math()->registration->invalid = true;
	check( 'indexnow refuses pending Rank Math setup', 'wpcmcp_rank_math_unavailable' === code( call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 10 ), 'dry_run' => true ) ) ) );
	rank_math()->registration->invalid = false;
	$GLOBALS['wps']['options']['rank_math_modules'] = array();
	check( 'indexnow refuses inactive instant-indexing module', 'wpcmcp_rank_math_unavailable' === code( call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 10 ), 'dry_run' => true ) ) ) );
	$GLOBALS['wps']['options']['rank_math_modules'] = array( 'instant-indexing' );
	$GLOBALS['wps']['denied'] = array( 'rank_math_general' );
	check( 'indexnow requires rank_math_general', 'wpcmcp_forbidden' === code( call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 10 ), 'dry_run' => true ) ) ) );
	$GLOBALS['wps']['denied'] = array( 'manage_options' );
	check( 'indexnow requires manage_options', 'ability_invalid_permissions' === code( call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 10 ), 'dry_run' => true ) ) ) );
	$GLOBALS['wps']['denied'] = array();
	WPCMCP_Guardrails::save( array( array( 'type' => 'area', 'value' => 'seo' ) ), 'allow' );
	check( 'seo area blocks indexnow and new module writes', 'wpcmcp_guardrail_blocked' === code( call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 10 ), 'dry_run' => true ) ) ) && 'wpcmcp_guardrail_blocked' === code( w( 'rank-math-module-set', array( 'module' => 'llms-txt', 'active' => true ) ) ) );
	WPCMCP_Guardrails::save( array( array( 'type' => 'post', 'value' => 10 ) ), 'allow' );
	check( 'post rule blocks indexnow for protected post and allows unrelated post', 'wpcmcp_guardrail_blocked' === code( call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 10 ), 'dry_run' => true ) ) ) && ! is_wp_error( call( 'rank-math-indexnow-submit', array( 'post_ids' => array( 11 ), 'dry_run' => true ) ) ) );
	WPCMCP_Guardrails::save( array(), 'allow' );
	fixture();

	// Last: the constant cannot be unset.
	WPCMCP_Guardrails::save( array(), 'allow' );
	define( 'REDIRECTION_VERSION', '5.0' );
	check( 'an active other provider that cannot be read is refused', 'wpcmcp_rank_math_redirect_overlap' === code( create( '/x' ) ) );
	eval( 'class WPCMCP_Redirect_Support { static function ensure_redirection_available() { return true; } static function fetch_all_redirects() { return array( array( "url" => "/back", "regex" => false ) ); } static function normalize_item( $r ) { return $r; } }' );
	check( 'a destination that the other provider redirects is refused', 'wpcmcp_rank_math_redirect_overlap' === code( create( '/x', '/back' ) ) );
	$r = create( '/x', '/free' );
	check( 'unrelated routes of the other provider do not block', ! is_wp_error( $r ), $r );
	finish();
}
