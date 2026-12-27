<?php
/**
 * S01: seo-content-get and seo-content-update for posts, pages, products and custom post types. Task: docs/tasks/S01.md
 *
 * SEO plugin detection reads constants that cannot be unset, so each set of SEO plugins runs in its own PHP process.
 * With no argument, this file starts one process per set and reports the total.
 */
if ( ! isset( $argv[1] ) ) {
	$failed = 0;
	foreach ( array( 'yoast', 'rank_math', 'both', 'none' ) as $set ) {
		passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' ' . $set, $code );
		$failed += 0 === $code ? 0 : 1;
	}
	echo $failed ? "S01 seo-content tests FAILED\n" : "S01 seo-content tests passed\n";
	exit( $failed ? 1 : 0 );
}

$set = (string) $argv[1];
if ( in_array( $set, array( 'yoast', 'both' ), true ) ) { define( 'WPSEO_VERSION', '29.0' ); }
if ( in_array( $set, array( 'rank_math', 'both' ), true ) ) { define( 'RANK_MATH_VERSION', '1.0.285' ); }
/* The shared update_post_meta() stub stores what it gets. WordPress sanitizes first, and Yoast steps in, so this test replaces it. */
$lib     = dirname( __DIR__ ) . '/lib';
$stubs   = str_replace( 'function update_post_meta(', 'function s01_store_meta(', file_get_contents( "$lib/wp-stubs.php" ), $swapped );
$harness = str_replace( "require_once __DIR__ . '/wp-stubs.php';", '', file_get_contents( "$lib/harness.php" ), $cut );
if ( 1 !== $swapped || 1 !== $cut ) { echo "FAIL: tests/lib changed; update the replacements in this test\n"; exit( 1 ); }
eval( '?>' . $stubs );
eval( '?>' . $harness );
need( 'includes/class-wpcmcp-seo-abilities.php' );
need( 'includes/class-wpcmcp-page-support.php' );
need( 'modules/content-read/class-wpcmcp-content-read.php' );
load_module( 'seo-content' );
manifest_check( 'seo-content' );

/* Functions the module calls that tests/lib/wp-stubs.php does not define. */
function wp_check_invalid_utf8( $text ) { return 1 === preg_match( '//u', (string) $text ) ? (string) $text : ''; }
function wp_strip_all_tags( $text ) { return trim( strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', (string) $text ) ) ); }
function wp_parse_url( $url ) { return (array) parse_url( (string) $url ); }

/*
 * What the SEO plugins do to a stored value, from their source.
 * Yoast SEO 29.1, inc/class-wpseo-meta.php: registers sanitize_post_meta() for its keys, so it runs in sanitize_meta() and again in
 * every update_post_meta(); and remove_meta_if_default() deletes the row instead of storing ''.
 * Rank Math 1.0.285: registers no sanitizer. Its REST route strips tags, encoded ones too (includes/rest/class-sanitize.php), but a
 * direct update_post_meta() does not go through it.
 * The test records each sanitize_meta() call; $GLOBALS['sanitizer'] stands for a site's own filter on the key.
 */
$GLOBALS['sanitize_calls']          = array();
$GLOBALS['sanitizer']               = null;
$GLOBALS['yoast_restrict_advanced'] = true;
function s01_yoast_key( $key ) { return defined( 'WPSEO_VERSION' ) && 0 === strpos( $key, '_yoast_wpseo_' ); }
/* WPSEO_Utils::sanitize_text_field() and, for the canonical, the parts of sanitize_url() that change a valid URL. */
function s01_yoast_sanitize( $key, $value ) {
	if ( '_yoast_wpseo_canonical' === $key ) {
		$value = preg_replace_callback( '/[\x80-\xff]/', static function ( $m ) { return rawurlencode( $m[0] ); }, $value );
		return preg_replace_callback( '/%[a-f0-9]{2}/i', static function ( $m ) { return strtolower( $m[0] ); }, $value );
	}
	$value = trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( $value ) ) );
	while ( preg_match( '/[^%](%[a-f0-9]{2})/i', $value, $m ) ) { $value = str_replace( $m[1], '', $value ); }
	return trim( preg_replace( '/ +/', ' ', $value ) );
}
function sanitize_meta( $meta_key, $meta_value, $object_type, $object_subtype = '' ) {
	$GLOBALS['sanitize_calls'][] = array( $meta_key, $object_type, $object_subtype );
	if ( s01_yoast_key( $meta_key ) ) { $meta_value = s01_yoast_sanitize( $meta_key, $meta_value ); }
	return null === $GLOBALS['sanitizer'] ? $meta_value : call_user_func( $GLOBALS['sanitizer'], $meta_key, $meta_value );
}
function update_post_meta( $id, $key, $value ) {
	if ( ! s01_yoast_key( $key ) && 0 !== strpos( $key, 'rank_math_' ) ) { return s01_store_meta( $id, $key, $value ); }
	$value = sanitize_meta( $key, wp_unslash( $value ), 'post', (string) get_post( $id )->post_type );
	if ( '' === $value && s01_yoast_key( $key ) ) { delete_post_meta( $id, $key ); return true; }
	return s01_store_meta( $id, $key, wp_slash( $value ) );
}
final class WPSEO_Options {
	public static function get( $key, $default = null ) { return 'disableadvanced_meta' === $key ? $GLOBALS['yoast_restrict_advanced'] : $default; }
}

/**
 * Meta rows whose writes can be dropped, the way a plugin hook that blocks update_post_meta() would drop them.
 * $plan[ key ] lists one entry per write to that key: true drops the write, false stores it. Later writes are stored.
 */
final class S01_Meta_Rows implements ArrayAccess {
	public $rows = array();
	public $plan = array();
	#[\ReturnTypeWillChange]
	public function offsetExists( $offset ) { return isset( $this->rows[ $offset ] ); }
	#[\ReturnTypeWillChange]
	public function offsetGet( $offset ) { return $this->rows[ $offset ]; }
	#[\ReturnTypeWillChange]
	public function offsetSet( $offset, $value ) {
		if ( ! empty( $this->plan[ $offset ] ) && array_shift( $this->plan[ $offset ] ) ) { return; }
		$this->rows[ $offset ] = $value;
	}
	#[\ReturnTypeWillChange]
	public function offsetUnset( $offset ) { unset( $this->rows[ $offset ] ); }
}

register_post_type( 'post', array( 'public' => true, 'show_ui' => true, 'label' => 'Post' ) );
register_post_type( 'page', array( 'public' => true, 'show_ui' => true, 'label' => 'Page', 'hierarchical' => true ) );
register_post_type( 'product', array( 'public' => true, 'show_ui' => true, 'label' => 'Product', 'cap' => (object) array( 'edit_posts' => 'edit_products' ) ) );
register_post_type( 'project', array( 'public' => true, 'show_ui' => true, 'label' => 'Project' ) );
register_post_type( 'secret_project', array( 'public' => true, 'show_ui' => true, 'label' => 'Secret project', 'cap' => (object) array( 'edit_posts' => 'edit_secret_projects' ) ) );
register_post_type( 'attachment', array( 'public' => true, 'show_ui' => false, 'label' => 'Media' ) );
register_post_type( 'wpcmcp_audit', array( 'show_ui' => false, 'label' => 'Audit' ) );

/*
 * Fixture IDs stay below 1000: wp_insert_post() in the stubs counts up from 1000 for checkpoints and audit entries.
 * Post 1 holds an old title and description and no canonical. The plugin's keys are used whatever the set.
 */
function s01_fixture( $plugin ) {
	wps_reset();
	$GLOBALS['sanitize_calls']          = array();
	$GLOBALS['sanitizer']               = null;
	$GLOBALS['yoast_restrict_advanced'] = true;
	$keys = WPCMCP_SEO_Abilities::META_KEYS[ $plugin ];
	wps_post( 1, array( 'post_type' => 'post', 'post_status' => 'publish' ) );
	update_post_meta( 1, $keys['title'], 'Old title' );
	update_post_meta( 1, $keys['description'], 'Old desc' );
	wps_post( 2, array( 'post_type' => 'product', 'post_status' => 'publish' ) );
	wps_post( 3, array( 'post_type' => 'page', 'post_status' => 'publish' ) );
	wps_post( 4, array( 'post_type' => 'project', 'post_status' => 'publish' ) );
	wps_post( 5, array( 'post_type' => 'wpcmcp_audit', 'post_status' => 'private' ) );
	wps_post( 6, array( 'post_type' => 'attachment', 'post_status' => 'inherit' ) );
	wps_post( 7, array( 'post_type' => 'post', 'post_status' => 'publish' ) );
	wps_post( 8, array( 'post_type' => 'secret_project', 'post_status' => 'publish' ) );
}
function s01_arr( $result ) { return is_array( $result ) ? $result : array(); }
function s01_hash( $post_id ) { $r = call( 'seo-content-get', array( 'post_id' => $post_id ) ); return is_wp_error( $r ) ? '' : $r['state_hash']; }
function s01_update( $post_id, $fields, $hash = null ) {
	$hash = null === $hash ? s01_hash( $post_id ) : $hash;
	return call( 'seo-content-update', array( 'post_id' => $post_id ) + $fields + array( 'confirm' => true, 'expected_state_hash' => $hash ) );
}
function s01_meta( $post_id, $key ) { return get_post_meta( $post_id, $key, true ); }
function s01_count( $type ) { return count( array_filter( $GLOBALS['wps']['posts'], static function ( $p ) use ( $type ) { return $type === $p->post_type; } ) ); }

/* Registration: the page tools keep their names, and the one field check the module reuses is public. */
check( 'the page tools keep their two names', array( 'grenada-wp-control/seo-get-meta', 'grenada-wp-control/seo-update-meta' ) === WPCMCP_SEO_Abilities::tool_names() );
check( 'check_field_capability() is public', ( new ReflectionMethod( 'WPCMCP_SEO_Abilities', 'check_field_capability' ) )->isPublic() );

/* Both plugins active, or none: the existing errors, and nothing is written. */
if ( in_array( $set, array( 'none', 'both' ), true ) ) {
	$expected = 'none' === $set ? 'wpcmcp_seo_plugin_inactive' : 'wpcmcp_seo_plugin_conflict';
	s01_fixture( 'yoast' );
	$meta_before        = $GLOBALS['wps']['meta'];
	$audits_before      = count( audits() );
	$checkpoints_before = s01_count( 'wpcmcp_state_cp' );
	$get                = call( 'seo-content-get', array( 'post_id' => 1 ) );
	check( "$set: get reports $expected", $expected === code( $get ), $get );
	$update = s01_update( 1, array( 'title' => 'New title' ), str_repeat( 'a', 64 ) );
	check( "$set: update reports $expected", $expected === code( $update ), $update );
	check( "$set: nothing is written", $meta_before === $GLOBALS['wps']['meta'] );
	check( "$set: no audit entry and no checkpoint", $audits_before === count( audits() ) && $checkpoints_before === s01_count( 'wpcmcp_state_cp' ) );
}

if ( in_array( $set, array( 'yoast', 'rank_math' ), true ) ) {
	$plugin = $set;
	$other  = 'yoast' === $plugin ? 'rank_math' : 'yoast';
	$keys   = WPCMCP_SEO_Abilities::META_KEYS[ $plugin ];
	s01_fixture( $plugin );

	/* Post and product, read with this plugin's keys. A page ID and a custom post type work too. */
	$post = s01_arr( call( 'seo-content-get', array( 'post_id' => 1 ) ) );
	check( "$plugin: a post is read from this plugin's keys", $plugin === ( $post['seo_plugin'] ?? '' ) && 'post' === ( $post['post_type'] ?? '' ) && 'Old title' === ( $post['title'] ?? '' ) && 'Old desc' === ( $post['description'] ?? '' ) && '' === ( $post['canonical'] ?? 'x' ) && 64 === strlen( $post['state_hash'] ?? '' ), $post );
	$product = s01_arr( call( 'seo-content-get', array( 'post_id' => 2 ) ) );
	check( "$plugin: a product is read", 'product' === ( $product['post_type'] ?? '' ) && '' === ( $product['title'] ?? 'x' ), $product );
	check( "$plugin: a page ID works too", 'page' === ( s01_arr( call( 'seo-content-get', array( 'post_id' => 3 ) ) )['post_type'] ?? '' ) );
	check( "$plugin: a custom post type works", 'project' === ( s01_arr( call( 'seo-content-get', array( 'post_id' => 4 ) ) )['post_type'] ?? '' ) );
	check( "$plugin: the page tool still refuses a product", 'wpcmcp_page_not_found' === code( WPCMCP_SEO_Abilities::get_meta( array( 'page_id' => 2 ) ) ) );

	/* Types and items that are not served look the same as a missing item. */
	foreach ( array( 5 => 'wpcmcp_audit', 6 => 'attachment', 99 => 'a missing item' ) as $id => $what ) {
		check( "$plugin: $what is refused by get", 'wpcmcp_content_not_found' === code( call( 'seo-content-get', array( 'post_id' => $id ) ) ) );
	}
	$GLOBALS['wps']['denied'] = array( 'edit_secret_projects' );
	check( "$plugin: a type the user may not edit is refused", 'wpcmcp_forbidden' === code( call( 'seo-content-get', array( 'post_id' => 8 ) ) ) );
	$GLOBALS['wps']['denied'] = array( 'edit_products' );
	check( "$plugin: a product needs WooCommerce's edit_products", 'wpcmcp_forbidden' === code( call( 'seo-content-get', array( 'post_id' => 2 ) ) ) );
	$GLOBALS['wps']['denied'] = array( 'edit_post:1' );
	check( "$plugin: edit_post is checked per item", 'wpcmcp_forbidden' === code( call( 'seo-content-get', array( 'post_id' => 1 ) ) ) );
	$GLOBALS['wps']['denied'] = array( 'edit_posts' );
	check( "$plugin: edit_posts is required", 'ability_invalid_permissions' === code( call( 'seo-content-get', array( 'post_id' => 1 ) ) ) );
	$GLOBALS['wps']['denied'] = array();
	check( "$plugin: post_id is required", 'ability_invalid_input' === code( call( 'seo-content-get', array() ) ) );

	/* Product: every field, with the plugin's own keys, a checkpoint and one success audit entry. */
	$title       = ( 'yoast' === $plugin ? 'My %%date%% %%category%%' : 'My %date% %category%' ) . ' "quoted" \\ title'; // Each plugin's own variables.
	$audits      = count( audits() );
	$checkpoints = s01_count( 'wpcmcp_state_cp' );
	$r           = s01_update( 2, array( 'title' => $title, 'description' => "Line one\nline two <b>bold</b>", 'canonical' => 'https://example.test/product?b=1&c=2' ) );
	check( "$plugin: a product gets all three fields", ! is_wp_error( $r ) && array( 'title', 'description', 'canonical' ) === $r['updated_fields'] && true === $r['applied'] && false === $r['dry_run'], $r );
	check( "$plugin: the title keeps variables, quotes and the backslash", $title === s01_meta( 2, $keys['title'] ) && $title === ( s01_arr( $r )['title'] ?? '' ), $r );
	check( "$plugin: the description is flattened and stripped", 'Line one line two bold' === s01_meta( 2, $keys['description'] ) );
	check( "$plugin: the canonical URL is stored", 'https://example.test/product?b=1&c=2' === s01_meta( 2, $keys['canonical'] ) );
	check( "$plugin: only this plugin's keys are written", 0 === count( array_filter( array_values( WPCMCP_SEO_Abilities::META_KEYS[ $other ] ), static function ( $key ) { return metadata_exists( 'post', 2, $key ); } ) ) );
	$checkpoint_id = (int) ( s01_arr( $r )['checkpoint_id'] ?? 0 );
	check( "$plugin: one checkpoint and one success audit entry", $checkpoints + 1 === s01_count( 'wpcmcp_state_cp' ) && $audits + 1 === count( audits() ) && 'success' === last_audit( 'status' ) && 'seo-content-update' === last_audit( 'ability_name' ) && 'content_seo' === last_audit( 'resource_type' ) && $checkpoint_id === last_audit( 'checkpoint_id' ) && ( s01_arr( $r )['audit_request_id'] ?? '' ) === last_audit( 'id' ), $r );
	$saved = WPCMCP_State_Checkpoint::load( $checkpoint_id, 'content_seo', '2' );
	check( "$plugin: the checkpoint keeps the values from before, missing ones included", is_array( $saved ) && null === $saved['title'] && null === $saved['canonical'] && $plugin === $saved['seo_plugin'], $saved );
	check( "$plugin: the hash from the write matches a fresh read", ( s01_arr( $r )['state_hash'] ?? 'x' ) === s01_hash( 2 ) );

	/* An empty string deletes the override, and writing the stored value again changes nothing. */
	$r = s01_update( 2, array( 'canonical' => '' ) );
	check( "$plugin: an empty string deletes the override", ! is_wp_error( $r ) && array( 'canonical' ) === $r['updated_fields'] && ! metadata_exists( 'post', 2, $keys['canonical'] ) && '' === $r['canonical'], $r );
	$r = s01_update( 2, array( 'title' => $title ) );
	check( "$plugin: the same value again changes nothing", ! is_wp_error( $r ) && array() === $r['updated_fields'] && $title === s01_meta( 2, $keys['title'] ), $r );

	/* Guards: confirm, the expected hash, dry_run and a stale hash. Post 1 still holds the fixture values. */
	$hash = s01_hash( 1 );
	check( "$plugin: confirm is required", 'wpcmcp_confirmation_required' === code( call( 'seo-content-update', array( 'post_id' => 1, 'title' => 'T', 'expected_state_hash' => $hash ) ) ) );
	check( "$plugin: the expected state hash is required", 'wpcmcp_state_hash_required' === code( call( 'seo-content-update', array( 'post_id' => 1, 'title' => 'T', 'confirm' => true ) ) ) );
	$dry = call( 'seo-content-update', array( 'post_id' => 1, 'title' => 'T', 'dry_run' => true, 'confirm' => true ) );
	check( "$plugin: dry_run wins over confirm and writes nothing", ! is_wp_error( $dry ) && false === $dry['applied'] && true === $dry['dry_run'] && 0 === $dry['checkpoint_id'] && array() === $dry['updated_fields'] && $hash === $dry['state_hash'] && 'Old title' === s01_meta( 1, $keys['title'] ), $dry );
	$GLOBALS['wps']['denied'] = array( 'edit_post:1' );
	check( "$plugin: a write needs edit_post on the item", 'wpcmcp_forbidden' === code( s01_update( 1, array( 'title' => 'T' ), $hash ) ) );
	$GLOBALS['wps']['denied'] = array();
	$r = s01_update( 1, array( 'title' => 'New title' ), $hash );
	check( "$plugin: a write with the hash from a read succeeds", ! is_wp_error( $r ) && 'New title' === s01_meta( 1, $keys['title'] ) && array( 'title' ) === $r['updated_fields'], $r );
	$stale = s01_update( 1, array( 'title' => 'Late' ), $hash );
	check( "$plugin: an old hash is a conflict and writes nothing", 'wpcmcp_edit_conflict' === code( $stale ) && ( s01_arr( $r )['state_hash'] ?? '' ) === err( $stale, 'current_state_hash' ) && 'New title' === s01_meta( 1, $keys['title'] ), $stale );

	/* Refused input writes nothing and makes no checkpoint. */
	$hash        = s01_hash( 4 );
	$checkpoints = s01_count( 'wpcmcp_state_cp' );
	foreach ( array( '/relative', 'javascript:alert(1)', 'ftp://example.com/', 'https://exa mple.com/' ) as $bad ) {
		check( "$plugin: canonical $bad is refused", 'wpcmcp_seo_invalid_canonical' === code( s01_update( 4, array( 'canonical' => $bad ), $hash ) ) );
	}
	check( "$plugin: a title over 500 characters is refused by the schema", 'ability_invalid_input' === code( s01_update( 4, array( 'title' => str_repeat( 'a', 501 ) ), $hash ) ) );
	check( "$plugin: the module also refuses a title over 500 characters", 'wpcmcp_seo_invalid_value' === code( WPCMCP_SEO_Content::update_meta( array( 'post_id' => 4, 'title' => str_repeat( 'a', 501 ), 'confirm' => true, 'expected_state_hash' => $hash ) ) ) );
	check( "$plugin: a markup-only title is refused, not cleared", 'wpcmcp_seo_invalid_value' === code( s01_update( 4, array( 'title' => '<b></b>' ), $hash ) ) );
	check( "$plugin: no field at all is refused", 'wpcmcp_no_changes' === code( s01_update( 4, array(), $hash ) ) );
	check( "$plugin: refused calls write nothing and make no checkpoint", ! metadata_exists( 'post', 4, $keys['title'] ) && ! metadata_exists( 'post', 4, $keys['canonical'] ) && $checkpoints === s01_count( 'wpcmcp_state_cp' ) );

	/* The SEO plugin's own normalisation is not a failure, and the sanitizer gets the item's own type. */
	$GLOBALS['sanitizer'] = static function ( $key, $value ) { return strtoupper( $value ); };
	$r                    = s01_update( 4, array( 'title' => 'abc' ) );
	check( "$plugin: the SEO plugin's normalisation is not a failure", ! is_wp_error( $r ) && 'ABC' === ( s01_arr( $r )['title'] ?? '' ) && 'ABC' === s01_meta( 4, $keys['title'] ), $r );
	check( "$plugin: the sanitizer runs with the item's own type", in_array( array( $keys['title'], 'post', 'project' ), $GLOBALS['sanitize_calls'], true ), $GLOBALS['sanitize_calls'] );
	$GLOBALS['sanitizer'] = static function () { return ''; };
	$r                    = s01_update( 4, array( 'title' => 'zzz' ) );
	check( "$plugin: a value the plugin rejects leaves the old one", 'wpcmcp_seo_value_rejected' === code( $r ) && 'ABC' === s01_meta( 4, $keys['title'] ), $r );
	$GLOBALS['sanitizer'] = null;

	/* Writes to a page and to a type that is not served. */
	$r = s01_update( 3, array( 'title' => 'Page title' ) );
	check( "$plugin: a page ID works for writes", ! is_wp_error( $r ) && 'page' === ( s01_arr( $r )['post_type'] ?? '' ) && 'Page title' === s01_meta( 3, $keys['title'] ), $r );
	$audits      = count( audits() );
	$checkpoints = s01_count( 'wpcmcp_state_cp' );
	$r           = s01_update( 5, array( 'title' => 'Audit' ), str_repeat( 'a', 64 ) );
	check( "$plugin: wpcmcp_audit is refused by update, with no checkpoint or audit entry", 'wpcmcp_content_not_found' === code( $r ) && $audits === count( audits() ) && $checkpoints === s01_count( 'wpcmcp_state_cp' ) && ! metadata_exists( 'post', 5, $keys['title'] ), $r );

	/* Field capabilities: canonical needs the advanced capability, and a refused call writes none of its fields. */
	$GLOBALS['wps']['denied'] = 'rank_math' === $plugin ? array( 'rank_math_onpage_advanced' ) : array( 'wpseo_edit_advanced_metadata', 'wpseo_manage_options' );
	$r                        = s01_update( 2, array( 'title' => 'Refused', 'canonical' => 'https://example.test/refused' ) );
	check( "$plugin: canonical needs the advanced capability, and nothing from the same call is written", 'wpcmcp_seo_field_forbidden' === code( $r ) && 403 === err( $r, 'status' ) && $title === s01_meta( 2, $keys['title'] ) && ! metadata_exists( 'post', 2, $keys['canonical'] ), $r );
	$r = s01_update( 2, array( 'description' => 'Allowed' ) );
	check( "$plugin: other fields do not need the advanced capability", ! is_wp_error( $r ) && 'Allowed' === s01_meta( 2, $keys['description'] ), $r );
	$GLOBALS['wps']['denied'] = 'rank_math' === $plugin ? array( 'rank_math_onpage_general' ) : array();
	if ( 'rank_math' === $plugin ) {
		check( 'rank_math: the title needs the general capability', 'wpcmcp_seo_field_forbidden' === code( s01_update( 2, array( 'title' => 'Refused' ) ) ) );
	}
	$GLOBALS['wps']['denied'] = array();

	/* The plugin's own rules, as their source has them. */
	if ( 'yoast' === $plugin ) {
		$GLOBALS['wps']['denied']           = array( 'wpseo_edit_advanced_metadata', 'wpseo_manage_options' );
		$GLOBALS['yoast_restrict_advanced'] = false;
		$r = s01_update( 2, array( 'canonical' => 'https://example.test/%D9%85' ) );
		check( 'yoast: canonical needs no extra capability when the restriction is off, and Yoast normalises the URL', ! is_wp_error( $r ) && 'https://example.test/%d9%85' === $r['canonical'], $r );
		$GLOBALS['wps']['denied']           = array();
		$GLOBALS['yoast_restrict_advanced'] = true;
	} else {
		foreach ( array( '&lt;img src=x onerror=alert(1)&gt;', '&amp;lt;img src=x onerror=alert(1)&amp;gt;' ) as $encoded ) {
			$r = s01_update( 2, array( 'title' => 'Sale ' . $encoded ) );
			check( 'rank_math: encoded tags are stripped, as Rank Math does itself', ! is_wp_error( $r ) && 'Sale' === $r['title'], $r );
		}
		$r = s01_update( 2, array( 'title' => 'I &lt;3 A &amp; B' ) );
		check( 'rank_math: other entities stay as they are', ! is_wp_error( $r ) && 'I &lt;3 A &amp; B' === $r['title'], $r );
	}

	/* A row that holds '' (an import can leave one) means the same as no row, and Yoast deletes it on a restore. */
	s01_fixture( $plugin );
	$store       = new S01_Meta_Rows();
	$store->rows = array( $keys['title'] => '', $keys['description'] => 'Old desc' );
	$store->plan = array( $keys['description'] => array( true ) );
	$GLOBALS['wps']['meta'][7] = $store;
	$r = s01_update( 7, array( 'title' => 'New title', 'description' => 'New desc' ) );
	check( "$plugin: a rollback to an empty title is reported as rolled back", true === err( $r, 'rolled_back' ) && '' === (string) s01_meta( 7, $keys['title'] ) && 'rolled_back' === last_audit( 'status' ), $r );

	/* Verification fails: the old values come back, and a key that did not exist before is deleted again. */
	s01_fixture( $plugin );
	$store       = new S01_Meta_Rows();
	$store->rows = array( $keys['title'] => 'Old title', $keys['description'] => 'Old desc' );
	$store->plan = array( $keys['description'] => array( true ) );
	$GLOBALS['wps']['meta'][7] = $store;
	$r = s01_update( 7, array( 'title' => 'New title', 'description' => 'New desc', 'canonical' => 'https://example.test/new' ) );
	check( "$plugin: a write that does not verify is reported as rolled back", 'wpcmcp_write_failed' === code( $r ) && 'wpcmcp_seo_verification_failed' === err( $r, 'cause' ) && true === err( $r, 'rolled_back' ) && (int) err( $r, 'checkpoint_id' ) > 0, $r );
	check( "$plugin: the old values are back", 'Old title' === ( $store->rows[ $keys['title'] ] ?? null ) && 'Old desc' === ( $store->rows[ $keys['description'] ] ?? null ), $store->rows );
	check( "$plugin: a key that did not exist is deleted again", ! metadata_exists( 'post', 7, $keys['canonical'] ), $store->rows );
	check( "$plugin: the rollback is audited with its checkpoint", 'rolled_back' === last_audit( 'status' ) && err( $r, 'audit_request_id' ) === last_audit( 'id' ) && err( $r, 'checkpoint_id' ) === last_audit( 'checkpoint_id' ), $r );

	/* When the restore cannot be written either, the result says so. */
	s01_fixture( $plugin );
	$store       = new S01_Meta_Rows();
	$store->rows = array( $keys['title'] => 'Old title', $keys['description'] => 'Old desc' );
	$store->plan = array( $keys['title'] => array( false, true ), $keys['description'] => array( true ) );
	$GLOBALS['wps']['meta'][7] = $store;
	$r = s01_update( 7, array( 'title' => 'New title', 'description' => 'New desc' ) );
	check( "$plugin: a restore that cannot be written is reported as not rolled back", 'wpcmcp_write_failed' === code( $r ) && false === err( $r, 'rolled_back' ) && 'failed' === last_audit( 'status' ) && 'New title' === ( $store->rows[ $keys['title'] ] ?? null ), $r );
}

finish();
