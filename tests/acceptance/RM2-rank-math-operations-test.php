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
namespace RankMath {
	class Helper {
		public static function update_modules( $modules ) {
			$stored = get_option( 'rank_math_modules', array() );
			foreach ( $modules as $slug => $state ) { $stored = array_values( array_diff( $stored, array( $slug ) ) ); if ( 'on' === $state ) { $stored[] = $slug; } }
			if ( empty( $GLOBALS['rm_ignore_module'] ) ) { update_option( 'rank_math_modules', $stored ); }
		}
	}
}
namespace {
	class RM2_Manager {
		public $modules = array();
		public $available_modules = array( 'sitemap', 'local-seo', 'redirections', 'rich-snippet', '404-monitor', 'image-seo' );
		public function setup_modules() { $this->modules = array_fill_keys( $this->available_modules, true ); }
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
		$GLOBALS['rm_rows'] = array(); $GLOBALS['rm_next'] = 0; $GLOBALS['rm_logs'] = array(); $GLOBALS['rm_purged'] = array(); $GLOBALS['rm_fail_save'] = $GLOBALS['rm_corrupt'] = $GLOBALS['rm_ignore_module'] = false;
		rank_math()->manager->modules = array();
		rank_math()->manager->available_modules = array( 'sitemap', 'local-seo', 'redirections', 'rich-snippet', '404-monitor', 'image-seo' );
		$GLOBALS['wps']['options']['rank_math_modules'] = array( 'redirections', '404-monitor', 'link-counter' );
		wps_post( 10, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'protected' ) );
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
	check( 'six modules are listed', 6 === count( $by ), $list );
	check( 'the empty REST registry is initialized with all six installed modules', 6 === $available && true === $by['redirections']['active'] && false === $by['sitemap']['active'] && true === $by['image-seo']['writable'], $by );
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
