<?php
/**
 * RM6: rank-math-seo-audit. Each language provider runs in its own process. $wpdb is a small stand-in over SQLite, so
 * the audit's own SQL (filters, ordering and paging) really runs.
 */
if ( ! extension_loaded( 'pdo_sqlite' ) && ! isset( $argv[2] ) ) {
	// A Windows PHP without php.ini still ships the extension beside the binary.
	passthru( escapeshellarg( PHP_BINARY ) . ' -d ' . escapeshellarg( 'extension_dir=' . dirname( PHP_BINARY ) . '/ext' ) . ' -d extension=pdo_sqlite ' . escapeshellarg( __FILE__ ) . ' ' . escapeshellarg( isset( $argv[1] ) ? $argv[1] : 'all' ) . ' retried', $code );
	exit( $code );
}
if ( ! extension_loaded( 'pdo_sqlite' ) ) { echo "FAIL: RM6 needs the pdo_sqlite extension\n"; exit( 1 ); }
if ( ! isset( $argv[1] ) || 'all' === $argv[1] ) {
	$failed = 0;
	$flags  = isset( $argv[2] ) ? ' -d ' . escapeshellarg( 'extension_dir=' . dirname( PHP_BINARY ) . '/ext' ) . ' -d extension=pdo_sqlite ' : ' ';
	foreach ( array( 'plain', 'wpml', 'polylang' ) as $set ) { passthru( escapeshellarg( PHP_BINARY ) . $flags . escapeshellarg( __FILE__ ) . ' ' . $set, $code ); $failed += 0 === $code ? 0 : 1; }
	exit( $failed ? 1 : 0 );
}
$set = $argv[1];
define( 'RANK_MATH_VERSION', '1.0.285' );
require dirname( __DIR__ ) . '/lib/rank-math-env.php';
function maybe_unserialize( $v ) { $u = is_string( $v ) ? @unserialize( $v ) : false; return false === $u && 'b:0;' !== $v ? $v : $u; }
function wp_remote_request() { $GLOBALS['remote']++; return array(); }
function wp_remote_get() { return wp_remote_request(); }
function wp_remote_post() { return wp_remote_request(); }
$GLOBALS['remote'] = 0;
if ( 'wpml' === $set ) { define( 'ICL_SITEPRESS_VERSION', '4.7' ); }
if ( 'polylang' === $set ) {
	define( 'ICL_SITEPRESS_VERSION', '4.7' ); // Polylang's WPML compatibility layer defines it too.
	function pll_languages_list() { return array( 'en', 'ar' ); }
}

final class RM6_DB {
	public $prefix = 'wp_', $posts = 'wp_posts', $postmeta = 'wp_postmeta', $terms = 'wp_terms', $term_taxonomy = 'wp_term_taxonomy', $term_relationships = 'wp_term_relationships';
	public $last_error = '', $queries = array(), $broken = false, $pdo;
	public function __construct() {
		$this->pdo = new PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION );
		foreach ( array( 'wp_posts(ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_password TEXT)', 'wp_postmeta(meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)', 'wp_icl_translations(element_type TEXT, element_id INTEGER, language_code TEXT)', 'wp_terms(term_id INTEGER, slug TEXT)', 'wp_term_taxonomy(term_taxonomy_id INTEGER, term_id INTEGER, taxonomy TEXT)', 'wp_term_relationships(object_id INTEGER, term_taxonomy_id INTEGER)' ) as $table ) { $this->pdo->exec( "CREATE TABLE $table" ); }
	}
	public function prepare( $sql, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) { $args = $args[0]; }
		return preg_replace_callback( '/%%|%s|%d/', function ( $m ) use ( &$args ) {
			if ( '%%' === $m[0] ) { return '%'; }
			if ( ! $args ) { throw new RuntimeException( 'prepare: too few arguments' ); }
			$v = array_shift( $args );
			return '%d' === $m[0] ? (string) (int) $v : $this->pdo->quote( (string) $v );
		}, $sql );
	}
	public function get_results( $sql ) {
		$this->queries[] = $sql;
		$this->last_error = '';
		if ( $this->broken || 0 !== stripos( ltrim( $sql ), 'SELECT' ) ) { $this->last_error = 'refused'; return array(); }
		return $this->pdo->query( $sql )->fetchAll( PDO::FETCH_OBJ );
	}
}

need( 'includes/class-wpcmcp-seo-abilities.php' );
need( 'includes/class-wpcmcp-page-support.php' );
need( 'modules/content-read/class-wpcmcp-content-read.php' );
load_module( 'seo-content' );

function fixture() {
	wps_reset();
	$GLOBALS['wpdb'] = new RM6_DB();
	register_post_type( 'post', array( 'public' => true, 'publicly_queryable' => true, '_builtin' => true ) );
	register_post_type( 'page', array( 'public' => true, 'publicly_queryable' => false, '_builtin' => true ) );
	register_post_type( 'book', array( 'public' => true, 'publicly_queryable' => true, '_builtin' => false ) );
	register_post_type( 'secret', array( 'public' => false, 'publicly_queryable' => false, '_builtin' => false ) );
	register_post_type( 'attachment', array( 'public' => true, 'publicly_queryable' => true, '_builtin' => true ) );
	$GLOBALS['wps']['options']['rank-math-options-titles'] = array( 'robots_global' => array( 'index' ) );
}
function row( $id, $type = 'post', $meta = array(), $status = 'publish', $password = '' ) {
	$db = $GLOBALS['wpdb']->pdo;
	$db->prepare( 'INSERT INTO wp_posts VALUES(?,?,?,?)' )->execute( array( $id, $type, $status, $password ) );
	foreach ( $meta as $key => $value ) { meta( $id, $key, $value ); }
}
function meta( $id, $key, $value ) {
	$GLOBALS['wpdb']->pdo->prepare( 'INSERT INTO wp_postmeta(post_id,meta_key,meta_value) VALUES(?,?,?)' )->execute( array( $id, $key, is_array( $value ) ? serialize( $value ) : $value ) );
}
function full( $extra = array() ) { return $extra + array( 'rank_math_title' => 'T', 'rank_math_description' => 'D', 'rank_math_focus_keyword' => 'k' ); }
function audit( $input = array() ) { return call( 'rank-math-seo-audit', $input ); }
function ids( $r ) { return is_array( $r ) ? array_column( $r['items'], 'id' ) : code( $r ); }
function item( $r, $id ) { foreach ( rm_arr( $r )['items'] ?? array() as $i ) { if ( $id === $i['id'] ) { return $i; } } return array(); }
fixture();

if ( 'plain' !== $set ) {
	row( 1 ); row( 2 ); row( 3, 'page' ); row( 4, 'post', full() ); row( 5 );
	$db = $GLOBALS['wpdb']->pdo;
	if ( 'wpml' === $set ) {
		add_filter( 'wpml_active_languages', static function () { return array( 'en' => array(), 'ar' => array() ); } );
		foreach ( array( array( 'post_post', 1, 'en' ), array( 'post_post', 2, 'ar' ), array( 'post_page', 3, 'ar' ), array( 'post_post', 4, 'ar' ), array( 'tax_category', 5, 'ar' ) ) as $t ) { $db->prepare( 'INSERT INTO wp_icl_translations VALUES(?,?,?)' )->execute( $t ); }
	} else {
		$db->exec( "INSERT INTO wp_terms VALUES(1,'en'),(2,'ar')" );
		$db->exec( "INSERT INTO wp_term_taxonomy VALUES(11,1,'language'),(12,2,'language'),(13,2,'category')" );
		$db->exec( 'INSERT INTO wp_term_relationships VALUES(1,11),(2,12),(3,12),(4,12),(5,13)' );
	}
	check( "$set: without language every item is listed", array( 1, 2, 3, 4, 5 ) === ids( audit() ), audit() );
	check( "$set: one language", array( 2, 3, 4 ) === ids( audit( array( 'language' => 'ar' ) ) ), audit( array( 'language' => 'ar' ) ) );
	$r = audit( array( 'language' => 'ar', 'per_page' => 1, 'only_issues' => true, 'page' => 2 ) );
	check( "$set: language and issues apply before paging", array( 3 ) === ids( $r ) && false === $r['has_more'], $r );
	check( "$set: an unknown language is refused", 'wpcmcp_seo_audit_invalid' === code( audit( array( 'language' => 'fr' ) ) ) );
	finish();
}

/* Flags. */
row( 1 );
row( 2, 'post', full( array( 'rank_math_canonical_url' => 'https://example.test/a', 'rank_math_robots' => array( 'noindex' ) ) ) );
row( 3, 'page', full( array( 'rank_math_title' => '' ) ) );
row( 4, 'book', full() );
row( 5, 'post', full(), 'draft' );
row( 6, 'post', full(), 'private' );
row( 7, 'post', full(), 'publish', 'pw' );
row( 8, 'secret' );
row( 9, 'attachment' );
$r = audit();
check( 'only published public posts, pages and CPTs, by ID', array( 1, 2, 3, 4 ) === ids( $r ), $r );
check( 'envelope', 1 === $r['page'] && 20 === $r['per_page'] && false === $r['has_more'], $r );
check( 'a bare item', array( 'id' => 1, 'post_type' => 'post', 'missing_title' => true, 'missing_description' => true, 'missing_focus_keyword' => true, 'noindex' => false, 'canonical_set' => false, 'schema_type' => null ) === item( $r, 1 ), $r );
check( 'canonical and post-level noindex', true === item( $r, 2 )['canonical_set'] && true === item( $r, 2 )['noindex'] && false === item( $r, 2 )['missing_title'], $r );
check( 'an empty value is missing', true === item( $r, 3 )['missing_title'] && false === item( $r, 3 )['missing_description'] );
check( 'only_issues keeps missing or noindex', array( 1, 2, 3 ) === ids( audit( array( 'only_issues' => true ) ) ) );
check( 'post_type filter, page included', array( 3 ) === ids( audit( array( 'post_type' => 'page' ) ) ) && array( 4 ) === ids( audit( array( 'post_type' => 'book' ) ) ) );
// Not public although it has a query URL, and a type Rank Math itself leaves out (its elementor_library filter).
register_post_type( 'hidden_url', array( 'public' => false, 'publicly_queryable' => true, '_builtin' => false ) );
register_post_type( 'elementor_library', array( 'public' => true, 'publicly_queryable' => true, '_builtin' => false ) );
add_filter( 'rank_math/excluded_post_types', static function ( $types ) { unset( $types['elementor_library'] ); return $types; } );
row( 10, 'hidden_url' );
row( 11, 'elementor_library' );
check( 'non-public types and types Rank Math excludes are not listed', array( 1, 2, 3, 4 ) === ids( audit() ), audit() );
foreach ( array( 'secret', 'attachment', 'nope', 'hidden_url', 'elementor_library' ) as $type ) {
	check( "post_type $type is refused", 'wpcmcp_seo_audit_invalid' === code( audit( array( 'post_type' => $type ) ) ) );
}
check( 'no language provider: a language is refused', 'wpcmcp_seo_audit_language_unavailable' === code( audit( array( 'language' => 'en' ) ) ) );
foreach ( array( array( 'page' => 0 ), array( 'page' => '1' ), array( 'per_page' => 0 ), array( 'per_page' => 51 ), array( 'only_issues' => 'yes' ), array( 'post_type' => array( 'post' ) ), array( 'extra' => 1 ) ) as $bad ) {
	check( 'invalid input: ' . json_encode( $bad ), is_wp_error( audit( $bad ) ) );
}

/* Inherited robots. */
fixture();
row( 1, 'post', full() );
row( 2, 'post', full( array( 'rank_math_robots' => array( 'index' ) ) ) );
row( 3, 'page', full() );
row( 4, 'page', full( array( 'rank_math_robots' => array( 'nofollow', 'noindex' ) ) ) );
row( 5, 'page', full( array( 'rank_math_robots' => array() ) ) );
row( 6, 'book', full() );
$GLOBALS['wps']['options']['rank-math-options-titles'] = array( 'robots_global' => array( 'noindex' ), 'pt_post_custom_robots' => 'on', 'pt_post_robots' => array( 'noindex' ), 'pt_page_custom_robots' => 'off', 'pt_page_robots' => array( 'index' ), 'pt_book_custom_robots' => 'on', 'pt_book_robots' => array() );
$want = array( 1 => true, 2 => false, 3 => true, 4 => true, 5 => true, 6 => false );
$r    = audit();
foreach ( $want as $id => $noindex ) { check( "inherited robots: item $id", $noindex === ( item( $r, $id )['noindex'] ?? null ), $r ); }
check( 'the issue filter agrees with the flags', array( 1, 3, 4, 5 ) === ids( audit( array( 'only_issues' => true ) ) ), audit( array( 'only_issues' => true ) ) );
$GLOBALS['wps']['options']['rank-math-options-titles']['robots_global'] = array( 'index' );
check( 'global default index', array( 1, 4 ) === ids( audit( array( 'only_issues' => true ) ) ) );
$GLOBALS['wps']['options']['blog_public'] = '0';
$r = audit( array( 'only_issues' => true ) );
check( 'a hidden site is noindex everywhere', array( 1, 2, 3, 4, 5, 6 ) === ids( $r ) && true === item( $r, 2 )['noindex'], $r );

/* Schema type. */
fixture();
row( 1, 'post', array( 'rank_math_schema_Article' => array( '@type' => 'Article', 'metadata' => array( 'isPrimary' => '0' ) ), 'rank_math_schema_Product' => array( '@type' => 'Product', 'metadata' => array( 'isPrimary' => true ) ) ) );
row( 2, 'post', array( 'rank_math_shortcode_schema_s-1' => '5', 'rank_math_schema_Service' => array( '@type' => 'Service' ), 'rank_math_schema_Article' => array( '@type' => 'Article' ) ) );
row( 3, 'post', array( 'rank_math_schema_Event' => array( '@type' => array( 'Event', 'Thing' ) ) ) );
row( 4, 'post', array( 'rank_math_schema_Broken' => 'text' ) );
$r = audit();
check( 'primary type, then first stored type, then null', 'Product' === item( $r, 1 )['schema_type'] && 'Service' === item( $r, 2 )['schema_type'] && 'Event' === item( $r, 3 )['schema_type'] && null === item( $r, 4 )['schema_type'], $r );

/* Paging. */
fixture();
for ( $i = 1; $i <= 130; $i++ ) { row( $i, 'post', $i % 2 ? array() : full() ); }
$r = audit();
check( 'default page size is 20', range( 1, 20 ) === ids( $r ) && true === $r['has_more'] );
$GLOBALS['wpdb']->queries = array();
$r = audit( array( 'per_page' => 50, 'page' => 2 ) );
check( 'fifty per page', range( 51, 100 ) === ids( $r ) && true === $r['has_more'] );
check( 'two queries, whatever the page size', 2 === count( $GLOBALS['wpdb']->queries ), $GLOBALS['wpdb']->queries );
check( 'no content is selected', false === strpos( implode( ' ', $GLOBALS['wpdb']->queries ), 'post_content' ) );
$r = audit( array( 'per_page' => 50, 'page' => 3 ) );
check( 'last page', range( 101, 130 ) === ids( $r ) && false === $r['has_more'] );
check( 'past the end', array() === ids( audit( array( 'page' => 99 ) ) ) );
$r = audit( array( 'per_page' => 50, 'only_issues' => true ) );
check( 'issues are filtered before paging', range( 1, 99, 2 ) === ids( $r ) && true === $r['has_more'], $r );
$r = audit( array( 'per_page' => 50, 'only_issues' => true, 'page' => 2 ) );
check( 'second page of issues', range( 101, 129, 2 ) === ids( $r ) && false === $r['has_more'], $r );
check( 'an exact page has no more', false === audit( array( 'per_page' => 13, 'page' => 10 ) )['has_more'] );

/* Permissions, providers, failures and side effects. */
foreach ( array( 'manage_options', 'rank_math_onpage_general', 'rank_math_onpage_advanced', 'rank_math_onpage_snippet' ) as $cap ) {
	$GLOBALS['wps']['denied'] = array( $cap );
	$GLOBALS['wpdb']->queries = array();
	$r = audit();
	check( "$cap is required, before any query", is_wp_error( $r ) && array() === $GLOBALS['wpdb']->queries, $r );
}
$GLOBALS['wps']['denied'] = array();
$before = array( $GLOBALS['wps']['options'], $GLOBALS['wps']['meta'], $GLOBALS['wps']['posts'] );
audit( array( 'only_issues' => true ) );
check( 'no writes, audit entries or network calls', array( $GLOBALS['wps']['options'], $GLOBALS['wps']['meta'], $GLOBALS['wps']['posts'] ) === $before && 0 === $GLOBALS['remote'] );
$GLOBALS['wpdb']->broken = true;
check( 'a failed query is an error, not an empty audit', 'wpcmcp_seo_audit_failed' === code( audit() ) );
finish();
