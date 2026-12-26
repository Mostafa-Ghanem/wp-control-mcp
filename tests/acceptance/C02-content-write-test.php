<?php
/** C02: content-create, content-update, content-set-status, content-trash and content-restore. */
/*
 * The shared wp_insert_post() and wp_update_post() stubs only copy fields. The defects this module has to avoid come from what
 * WordPress does on every save, so this test swaps in versions that follow wp-includes/post.php of WordPress 6.9: save filters
 * on all text, floating dates, slugs, Trash slugs, future <-> publish, the password of private posts, the default category.
 */
$lib   = dirname( __DIR__ ) . '/lib';
$stubs = file_get_contents( "$lib/wp-stubs.php" );
$stubs = str_replace( array( 'function wp_insert_post(', 'function wp_update_post(', 'public $post_date_gmt =' ), array( 'function c02_plain_insert(', 'function c02_plain_update(', 'public $post_date = \'2026-01-01 02:00:00\'; public $post_date_gmt =' ), $stubs, $swapped );
$harness = str_replace( "require_once __DIR__ . '/wp-stubs.php';", '', file_get_contents( "$lib/harness.php" ), $cut );
if ( 3 !== $swapped || 1 !== $cut ) { echo "FAIL: tests/lib changed; update the replacements in this test\n"; exit( 1 ); }
eval( '?>' . $stubs );
eval( '?>' . $harness );

/* EMPTY_TRASH_DAYS is a constant, so the scenarios with a working Trash run in a second process, started at the end. */
define( 'EMPTY_TRASH_DAYS', (int) getenv( 'C02_TRASH_DAYS' ) );
define( 'C02_NO_DATE', '0000-00-00 00:00:00' );

function sanitize_post_field( $field, $value, $post_id, $context = 'display' ) { return apply_filters( str_replace( 'post_', '', $field ) . '_save_pre', $value ); }
function wp_encode_emoji( $s ) { return preg_replace_callback( '/[\x{1F000}-\x{1FFFF}]/u', static function () { return '&#x1f31f;'; }, $s ); }
function sanitize_title( $s ) { return trim( preg_replace( '/[^a-z0-9%_]+/', '-', strtolower( preg_replace_callback( '/[^\x00-\x7F]/', static function ( $m ) { return rawurlencode( $m[0] ); }, wp_unslash( (string) $s ) ) ) ), '-' ); }
function c02_floating( $status ) { return in_array( $status, array( 'draft', 'pending', 'auto-draft' ), true ); }
function c02_no_date( $date ) { return empty( $date ) || C02_NO_DATE === $date; }
function c02_save( $p, $id ) {
	$wps = &$GLOBALS['wps']; $old = $id ? $wps['posts'][ $id ] : null; $was = $old ? $old->post_status : 'new';
	$p  += array( 'post_title' => '', 'post_content' => '', 'post_excerpt' => '', 'post_name' => '', 'post_status' => 'draft', 'post_parent' => 0, 'post_password' => '', 'post_date' => '', 'post_date_gmt' => '' );
	foreach ( array( 'post_title', 'post_content', 'post_excerpt' ) as $f ) { $p[ $f ] = sanitize_post_field( $f, $p[ $f ], (int) $id, 'db' ); }
	if ( apply_filters( 'wp_insert_post_empty_content', '' === $p['post_title'] . $p['post_content'] . $p['post_excerpt'], $p ) ) { return new WP_Error( 'empty_content', 'x' ); }
	$status = $p['post_status']; $name = $p['post_name'];
	if ( 'pending' === $status && ! current_user_can( 'publish_post', $id ) ) { $name = ''; }
	$name = '' === $name ? ( c02_floating( $status ) ? '' : sanitize_title( $p['post_title'] ) ) : sanitize_title( $name );
	$date = c02_no_date( $p['post_date'] ) ? ( c02_no_date( $p['post_date_gmt'] ) ? current_time( 'mysql' ) : get_date_from_gmt( $p['post_date_gmt'] ) ) : $p['post_date'];
	$gmt  = c02_no_date( $p['post_date_gmt'] ) ? ( c02_floating( $status ) ? C02_NO_DATE : get_gmt_from_date( $date ) ) : $p['post_date_gmt'];
	$ahead = strtotime( "$gmt UTC" ) - time();
	if ( 'publish' === $status && $ahead >= 60 ) { $status = 'future'; } elseif ( 'future' === $status && $ahead < 60 ) { $status = 'publish'; }
	if ( 'trash' === $was && 'trash' !== $status && get_post_meta( $id, '_wp_desired_post_slug', true ) ) { $name = get_post_meta( $id, '_wp_desired_post_slug', true ); delete_post_meta( $id, '_wp_desired_post_slug' ); }
	if ( 'trash' === $status && 'trash' !== $was && 'new' !== $was ) { $name = $old->post_name; if ( '__trashed' !== substr( $name, -9 ) ) { update_post_meta( $id, '_wp_desired_post_slug', $name ); $name .= '__trashed'; } }
	if ( ! c02_floating( $status ) ) {
		$base = $name; $n = 2; $taken = array();
		foreach ( $wps['posts'] as $x ) { if ( $x->ID !== $id && $x->post_type === $p['post_type'] ) { $taken[] = $x->post_name; } }
		while ( in_array( $name, $taken, true ) ) { $name = $base . '-' . $n++; }
	}
	$data = array( 'post_type' => $p['post_type'], 'post_title' => $p['post_title'], 'post_content' => $p['post_content'], 'post_excerpt' => $p['post_excerpt'], 'post_name' => $name, 'post_status' => $status, 'post_date' => $date, 'post_date_gmt' => $gmt, 'post_parent' => (int) $p['post_parent'], 'post_password' => 'private' === $status ? '' : $p['post_password'] );
	$data = wp_unslash( apply_filters( 'wp_insert_post_data', $data, $p, $p, (bool) $id ) );
	if ( ! $id ) { $id = ++$wps['next_id']; $wps['posts'][ $id ] = new WP_Post( array( 'ID' => $id ) ); }
	foreach ( $data as $k => $v ) { $wps['posts'][ $id ]->$k = $v; }
	$wps['posts'][ $id ]->post_modified_gmt = '2026-02-02 00:00:' . sprintf( '%02d', ++$wps['next_id'] % 60 );
	if ( in_array( 'category', get_object_taxonomies( $p['post_type'] ), true ) && empty( $wps['terms'][ $id ]['category'] ) ) { $wps['terms'][ $id ]['category'] = array( (object) array( 'term_id' => 1 ) ); }
	if ( ! empty( $p['page_template'] ) && ! isset( wp_get_theme()->get_page_templates()[ $p['page_template'] ] ) ) { return new WP_Error( 'invalid_page_template', 'x' ); }
	do_action( 'save_post', $id );
	return $id;
}
/* Other plugin records (audit, checkpoints) keep the plain stub. */
function wp_insert_post( $p, $wp_error = false ) { if ( 0 === strpos( $p['post_type'], 'wpcmcp_' ) ) { return c02_plain_insert( $p, $wp_error ); } $r = c02_save( $p, 0 ); return is_wp_error( $r ) && ! $wp_error ? 0 : $r; }
function wp_update_post( $p, $wp_error = false ) {
	$old = get_post( $p['ID'] ); if ( ! $old ) { return $wp_error ? new WP_Error( 'invalid_post', 'x' ) : 0; }
	$clear = c02_floating( $old->post_status ) && empty( $p['edit_date'] ) && C02_NO_DATE === $old->post_date_gmt;
	$p = array_merge( array_filter( wp_slash( get_object_vars( $old ) ), static function ( $v ) { return null !== $v; } ), array( 'page_template' => get_page_template_slug( $old ) ), $p );
	if ( $clear ) { $p['post_date'] = current_time( 'mysql' ); $p['post_date_gmt'] = ''; }
	$r = c02_save( $p, (int) $old->ID ); return is_wp_error( $r ) && ! $wp_error ? 0 : $r;
}

/* These functions are absent from the stubs; keep their behavior local to this test. */
function wp_get_theme() { return new C02_Theme(); }
class C02_Theme { public function get_page_templates( $post = null, $type = 'page' ) { return array( 'custom.php' => 'Custom', 'other.php' => 'Other' ); } }
function is_post_type_hierarchical( $t ) { $o = get_post_type_object( $t ); return $o && $o->hierarchical; }
function get_post_ancestors( $id ) { $out = array(); while ( ( $p = get_post( $id ) ) && $p->post_parent && ! in_array( $p->post_parent, $out, true ) ) { $out[] = $id = $p->post_parent; } return $out; }
function wp_attachment_is_image( $id ) { return in_array( $id, array( 77, 88 ), true ); }
function get_taxonomy( $t ) { return (object) array( 'name' => $t, 'cap' => (object) array( 'assign_terms' => "assign_$t" ) ); }
function term_exists( $id, $taxonomy ) { return 999 === $id ? null : array( 'term_id' => $id ); }
function wp_trash_post_comments( $id ) { $GLOBALS['wps']['comments'][ $id ] = 'trashed'; update_post_meta( $id, '_wp_trash_meta_comments_status', array( 5 => '1' ) ); }
function wp_untrash_post_comments( $id ) { if ( get_post_meta( $id, '_wp_trash_meta_comments_status', true ) ) { $GLOBALS['wps']['comments'][ $id ] = 'approved'; delete_post_meta( $id, '_wp_trash_meta_comments_status' ); } }
function wp_set_object_terms( $post_id, $terms, $taxonomy, $append = false ) {
	$ids = array_map( 'intval', (array) $terms );
	$items = array();
	foreach ( $ids as $id ) {
		$items[] = (object) array( 'term_id' => $id, 'name' => 'Term ' . $id, 'slug' => 'term-' . $id, 'taxonomy' => $taxonomy );
	}
	$GLOBALS['wps']['terms'][ $post_id ][ $taxonomy ] = $items;
	if ( ! empty( $GLOBALS['wps']['verify_mismatch_once'] ) ) { c02_interfere( $post_id ); }
	return $ids;
}
/* A save hook of another plugin that changes fields nobody asked for, once. */
function c02_interfere( $post_id ) {
	$GLOBALS['wps']['verify_mismatch_once'] = false;
	$GLOBALS['wps']['posts'][ $post_id ]->post_excerpt = 'interfering save hook';
	$GLOBALS['wps']['posts'][ $post_id ]->post_date = '2026-11-11 12:13:14';
	$GLOBALS['wps']['posts'][ $post_id ]->post_date_gmt = '2026-11-11 12:13:14';
}
add_action( 'save_post', static function ( $id ) { if ( ! empty( $GLOBALS['wps']['interfere_on_save'] ) ) { $GLOBALS['wps']['interfere_on_save'] = false; c02_interfere( $id ); } } );
/* The site is at UTC+2. */
function get_date_from_gmt( $date, $format = 'Y-m-d H:i:s' ) { return gmdate( $format, strtotime( "$date UTC" ) + 7200 ); }
function get_gmt_from_date( $date, $format = 'Y-m-d H:i:s' ) { return gmdate( $format, strtotime( "$date UTC" ) - 7200 ); }
function wp_trash_post( $post_id = 0 ) {
	$GLOBALS['wps']['trash_calls'] = isset( $GLOBALS['wps']['trash_calls'] ) ? $GLOBALS['wps']['trash_calls'] + 1 : 1;
	if ( ! EMPTY_TRASH_DAYS ) { return wp_delete_post( $post_id, true ); }
	$post = get_post( $post_id );
	if ( ! $post ) { return null; }
	update_post_meta( $post_id, '_wp_trash_meta_status', $post->post_status );
	update_post_meta( $post_id, '_wp_trash_meta_time', 1700000000 );
	wp_update_post( array( 'ID' => $post_id, 'post_status' => 'trash' ) );
	wp_trash_post_comments( $post_id );
	return get_post( $post_id );
}
function wp_untrash_post( $post_id = 0 ) {
	$post = get_post( $post_id );
	if ( ! $post || 'trash' !== $post->post_status ) { return false; }
	/* Since WordPress 5.6 the default is draft, whatever the item was before. */
	$status = apply_filters( 'wp_untrash_post_status', 'draft', $post_id, get_post_meta( $post_id, '_wp_trash_meta_status', true ) );
	delete_post_meta( $post_id, '_wp_trash_meta_status' );
	delete_post_meta( $post_id, '_wp_trash_meta_time' );
	wp_update_post( array( 'ID' => $post_id, 'post_status' => $status ) );
	wp_untrash_post_comments( $post_id );
	return get_post( $post_id );
}

register_post_type( 'post', array( 'public' => true, 'show_ui' => true, 'label' => 'Posts' ) );
register_post_type( 'project', array( 'public' => true, 'show_ui' => true, 'hierarchical' => true, 'label' => 'Projects' ) );
register_post_type( 'page', array( 'public' => true, 'show_ui' => true, 'hierarchical' => true, 'label' => 'Pages' ) );
register_post_type( 'wpcmcp_audit', array( 'show_ui' => true ) );
register_post_type( 'revision', array() );
update_option( 'default_category', 1 );
$GLOBALS['wps']['taxonomies'] = array( 'post' => array( 'category', 'post_tag' ), 'project' => array( 'topic' ), 'page' => array() );

/* manifest_check() compares every loaded module, so it runs before content-read is loaded. */
load_module( 'content-write' );
manifest_check( 'content-write' );
load_module( 'content-read' );

function c02_state( $post_id ) { return WPCMCP_Content_Read::content_state( get_post( $post_id ) ); }
function c02_input( $post_id, $changes = array() ) {
	$read = call( 'content-get', array( 'post_id' => $post_id ) );
	return array_merge( array( 'post_id' => $post_id, 'confirm' => true, 'expected_state_hash' => is_wp_error( $read ) ? 'not-readable' : $read['state_hash'] ), $changes );
}
/* dry_run gives the hash, then the confirmed call. */
function c02_create( $input ) {
	$dry = call( 'content-create', $input + array( 'dry_run' => true ) );
	return is_wp_error( $dry ) ? $dry : call( 'content-create', $input + array( 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
}
/* The whole stored item, without the modified date. */
function c02_raw( $post_id ) {
	$post = get_object_vars( get_post( $post_id ) ); unset( $post['post_modified_gmt'] );
	$meta = $GLOBALS['wps']['meta'][ $post_id ] ?? array(); ksort( $meta );
	$terms = array(); foreach ( $GLOBALS['wps']['terms'][ $post_id ] ?? array() as $t => $l ) { $terms[ $t ] = array_map( static function ( $x ) { return $x->term_id; }, $l ); }
	return array( $post, $meta, array_filter( $terms ), $GLOBALS['wps']['comments'][ $post_id ] ?? '' );
}
function c02_same_except_modified( $a, $b ) {
	unset( $a['modified_gmt'], $b['modified_gmt'] );
	return $a === $b;
}

/* A site user without unfiltered_html, like the service role: WordPress filters every text on every save. */
function c02_limited_user( $on ) {
	static $kses = null, $title = null;
	if ( null === $kses ) {
		$kses  = static function ( $s ) { return preg_replace( '#<iframe[^>]*>|</iframe>#', '', $s ); };
		$title = static function ( $s ) { return str_replace( '& ', '&amp; ', $s ); };
	}
	foreach ( array( 'content_save_pre' => $kses, 'excerpt_save_pre' => $kses, 'title_save_pre' => $title ) as $hook => $callback ) { if ( $on ) { add_filter( $hook, $callback ); } else { remove_filter( $hook, $callback ); } }
}

if ( EMPTY_TRASH_DAYS ) {
	foreach ( array( 'draft without a date' => C02_NO_DATE, 'dated draft' => '2026-10-10 09:12:13' ) as $kind => $gmt ) {
		wps_post( 40, array( 'post_type' => 'post', 'post_date' => '2026-10-10 11:12:13', 'post_date_gmt' => $gmt, 'post_password' => 'trash-secret', 'post_content' => 'Map <iframe src="x"></iframe>' ) );
		wp_set_object_terms( 40, array( 45 ), 'category' );
		$GLOBALS['wps']['comments'][40] = 'approved';
		c02_limited_user( true );
		$start = c02_raw( 40 );
		$GLOBALS['wps']['interfere_on_save'] = true;
		$failed = call( 'content-trash', c02_input( 40 ) );
		check( "$kind: a failed trash is undone completely, with comments, slug, dates and embeds", 'wpcmcp_verify_failed' === err( $failed, 'cause' ) && true === err( $failed, 'rolled_back' ) && $start === c02_raw( 40 ), array( $failed, $start, c02_raw( 40 ) ) );
		$GLOBALS['wps']['denied'] = array( 'delete_post:40' );
		check( "$kind: trash without delete_post is refused", 'wpcmcp_content_delete_forbidden' === code( call( 'content-trash', c02_input( 40 ) ) ) && 'draft' === get_post( 40 )->post_status );
		$GLOBALS['wps']['denied'] = array();
		check( "$kind: trash without confirm is refused", 'wpcmcp_confirmation_required' === code( call( 'content-trash', c02_input( 40, array( 'confirm' => false ) ) ) ) && 'draft' === get_post( 40 )->post_status );
		$trashed = call( 'content-trash', c02_input( 40 ) );
		check( "$kind: trash works and keeps text and password", ! is_wp_error( $trashed ) && 'trash' === get_post( 40 )->post_status && 'slug-40__trashed' === get_post( 40 )->post_name && 'Map <iframe src="x"></iframe>' === get_post( 40 )->post_content && 'trash-secret' === get_post( 40 )->post_password, $trashed );
		check( "$kind: trashing twice, editing and publishing a trashed item are refused", 'wpcmcp_content_already_trashed' === code( call( 'content-trash', c02_input( 40 ) ) ) && 'wpcmcp_content_trashed' === code( call( 'content-update', c02_input( 40, array( 'title' => 'x' ) ) ) ) && 'wpcmcp_content_trashed' === code( call( 'content-set-status', c02_input( 40, array( 'status' => 'publish' ) ) ) ) );
		$start = c02_raw( 40 );
		$GLOBALS['wps']['interfere_on_save'] = true;
		$failed = call( 'content-restore', c02_input( 40 ) );
		check( "$kind: a failed restore puts the item back in Trash completely", 'wpcmcp_verify_failed' === err( $failed, 'cause' ) && true === err( $failed, 'rolled_back' ) && $start === c02_raw( 40 ), array( $failed, $start, c02_raw( 40 ) ) );
		$restored = call( 'content-restore', c02_input( 40 ) );
		check( "$kind: restore brings back slug, text and comments", ! is_wp_error( $restored ) && 'draft' === get_post( 40 )->post_status && 'slug-40' === get_post( 40 )->post_name && 'Map <iframe src="x"></iframe>' === get_post( 40 )->post_content && 'approved' === $GLOBALS['wps']['comments'][40], $restored );
		c02_limited_user( false );
	}
	finish();
}

$created_before = count( $GLOBALS['wps']['posts'] );
$bad_create = call( 'content-create', array( 'post_type' => 'post', 'title' => 'Must stay draft', 'status' => 'publish' ) );
check( 'create schema refuses a requested publish status', 'ability_invalid_input' === code( $bad_create ) && count( $GLOBALS['wps']['posts'] ) === $created_before, $bad_create );

$text = "C:\\draft \\\"quoted\\\" العربية 🌟";
$unconfirmed = call( 'content-create', array( 'post_type' => 'project', 'title' => 'New project', 'content' => $text ) );
check( 'create without confirm is refused', 'wpcmcp_confirmation_required' === code( $unconfirmed ), $unconfirmed );
$created = c02_create( array( 'post_type' => 'project', 'title' => 'New project', 'content' => $text ) );
$created_id = is_wp_error( $created ) || empty( $created['after'] ) ? 0 : (int) max( $created['after'] );
check( 'create always stores a draft', $created_id > 0 && 'draft' === ( get_post( $created_id )->post_status ?? '' ), $created );
check( 'slashes, quotes, Arabic and emoji are stored unchanged', $created_id > 0 && $text === ( get_post( $created_id )->post_content ?? null ), $created_id ? get_post( $created_id ) : $created );

wps_post( 8, array( 'post_type' => 'project' ) );
wps_post( 9, array( 'post_type' => 'project' ) );
$post = wps_post( 12, array(
	'post_type'         => 'project',
	'post_status'       => 'draft',
	'post_title'        => 'Before title',
	'post_content'      => "Before \\content 'quote'",
	'post_excerpt'      => 'Before excerpt',
	'post_name'         => 'before-slug',
	'post_date'         => '2026-10-10 11:12:13',
	'post_date_gmt'     => '2026-10-10 09:12:13',
	'post_parent'       => 8,
	'post_password'     => 'keep-this-secret',
	'post_modified_gmt' => '2026-10-11 11:12:13',
) );
update_post_meta( 12, '_wp_page_template', 'custom.php' );
update_post_meta( 12, '_thumbnail_id', 77 );
wp_set_object_terms( 12, array( 31 ), 'topic' );
$before_title_only = c02_state( 12 );
$title_update = call( 'content-update', c02_input( 12, array( 'title' => 'After title' ) ) );
$after_title_only = c02_state( 12 );
check( 'title-only update leaves all other content fields unchanged', ! is_wp_error( $title_update ) && 'After title' === $after_title_only['title'] && c02_same_except_modified( array_diff_key( $before_title_only, array( 'title' => true ) ), array_diff_key( $after_title_only, array( 'title' => true ) ) ), $title_update );

$before_rollback = c02_state( 12 );
$GLOBALS['wps']['verify_mismatch_once'] = true;
$rollback = call( 'content-update', c02_input( 12, array(
	'title' => 'Changed title', 'content' => "Changed \\content 'quoted' العربية 🌟", 'excerpt' => 'Changed excerpt',
	'slug' => 'changed-slug', 'parent_id' => 9, 'template' => 'other.php', 'featured_media_id' => 88,
	'terms' => array( 'topic' => array( 32 ) ),
) ) );
$after_rollback = c02_state( 12 );
check( 'verification failure reports a rolled-back write', 'wpcmcp_write_failed' === code( $rollback ) && 'wpcmcp_verify_failed' === err( $rollback, 'cause' ) && true === err( $rollback, 'rolled_back' ), $rollback );
check( 'rollback restores title, content, excerpt, slug, status, dates, parent, template, thumbnail and terms', c02_same_except_modified( $before_rollback, $after_rollback ) && '2026-10-10 11:12:13' === get_post( 12 )->post_date, $after_rollback );
check( 'checkpoint does not store the post password and rollback keeps it', 'keep-this-secret' === get_post( 12 )->post_password && false === strpos( json_encode( $GLOBALS['wps']['meta'] ), 'keep-this-secret' ), $GLOBALS['wps']['meta'] );

$GLOBALS['wps']['denied'] = array( 'publish_posts' );
$publish_denied = call( 'content-set-status', c02_input( 12, array( 'status' => 'publish' ) ) );
check( 'publish without publish_posts is refused', is_wp_error( $publish_denied ) && 'draft' === get_post( 12 )->post_status, $publish_denied );
$GLOBALS['wps']['denied'] = array();
$past = call( 'content-set-status', c02_input( 12, array( 'status' => 'future', 'date' => '2000-01-01 00:00:00' ) ) );
check( 'a schedule in the past is refused', is_wp_error( $past ) && 'draft' === get_post( 12 )->post_status, $past );
$future = call( 'content-set-status', c02_input( 12, array( 'status' => 'future', 'date' => '2099-04-05 06:07:08' ) ) );
check( 'a future status stores its requested date', ! is_wp_error( $future ) && 'future' === get_post( 12 )->post_status && '2099-04-05 06:07:08' === get_post( 12 )->post_date, $future );
foreach ( array( 'private', 'publish', 'pending', 'draft' ) as $status ) {
	$changed = call( 'content-set-status', c02_input( 12, array( 'status' => $status ) ) );
	check( "status $status is supported", ! is_wp_error( $changed ) && $status === get_post( 12 )->post_status, $changed );
}

wps_post( 20, array( 'post_type' => 'post' ) );
/* WordPress stores 0000-00-00 as the GMT date of a draft whose date was never set; '' is the same thing after some imports. */
foreach ( array( C02_NO_DATE, '' ) as $no_date ) {
	foreach ( array( 'content-update' => array( 'title' => 'Temporary' ), 'content-set-status' => array( 'status' => 'publish' ) ) as $ability => $change ) {
		wps_post( 13, array( 'post_type' => 'post', 'post_status' => 'draft', 'post_date' => '2026-03-04 05:06:07', 'post_date_gmt' => $no_date, 'post_name' => '' ) );
		wp_set_object_terms( 13, array( 45 ), 'category' );
		$before_empty_date = c02_state( 13 );
		$GLOBALS['wps']['interfere_on_save'] = true;
		$empty_date_rollback = call( $ability, c02_input( 13, $change ) );
		$after_empty_date = c02_state( 13 );
		$still_unset = c02_no_date( $after_empty_date['date_gmt'] );
		$after_empty_date['date_gmt'] = $before_empty_date['date_gmt'];
		check( "$ability: rollback keeps a draft without a date as it was", 'wpcmcp_write_failed' === code( $empty_date_rollback ) && true === err( $empty_date_rollback, 'rolled_back' ) && $still_unset && '2026-03-04 05:06:07' === get_post( 13 )->post_date && c02_same_except_modified( $before_empty_date, $after_empty_date ), array( $empty_date_rollback, get_post( 13 ) ) );
	}
}
foreach ( array( 'publish', 'private', 'pending' ) as $status ) {
	wps_post( 13, array( 'post_type' => 'post', 'post_title' => 'Slug 12', 'post_name' => '', 'post_date_gmt' => C02_NO_DATE ) );
	$changed = call( 'content-set-status', c02_input( 13, array( 'status' => $status ) ) );
	check( "a new draft without date, slug or category can become $status", ! is_wp_error( $changed ) && $status === get_post( 13 )->post_status && ( 'pending' === $status ) === c02_no_date( get_post( 13 )->post_date_gmt ), $changed );
}
wps_post( 13, array( 'post_type' => 'post', 'post_date_gmt' => C02_NO_DATE ) );
$scheduled = call( 'content-set-status', c02_input( 13, array( 'status' => 'future', 'date' => '2099-04-05 06:07:08' ) ) );
check( 'scheduling a draft that never had a date uses the given date, in the site timezone', ! is_wp_error( $scheduled ) && 'future' === get_post( 13 )->post_status && '2099-04-05 06:07:08' === get_post( 13 )->post_date && '2099-04-05 04:07:08' === get_post( 13 )->post_date_gmt, $scheduled );
/* One hour ahead in UTC terms, but the site is at UTC+2, so this local time has passed. */
foreach ( array( gmdate( 'Y-m-d H:i:s', time() + 3600 ), gmdate( 'Y-m-d H:i:s', time() + 7200 + 30 ), 'tomorrow', '2099-02-30 10:00:00', '2099-01-01', '' ) as $bad ) {
	check( "schedule date '$bad' is refused", 'wpcmcp_content_date_invalid' === code( call( 'content-set-status', c02_input( 20, array( 'status' => 'future', 'date' => $bad ) ) ) ) || 'ability_invalid_input' === code( call( 'content-set-status', c02_input( 20, array( 'status' => 'future', 'date' => $bad ) ) ) ) );
}
$GLOBALS['wps']['denied'] = array( 'publish_posts' );
foreach ( array( 'private' => array(), 'future' => array( 'date' => '2099-04-05 06:07:08' ) ) as $status => $extra ) {
	check( "$status without publish_posts is refused", 'wpcmcp_publish_forbidden' === code( call( 'content-set-status', c02_input( 20, array( 'status' => $status ) + $extra ) ) ) && 'draft' === get_post( 20 )->post_status );
}
$GLOBALS['wps']['denied'] = array();
check( 'publish without confirm is refused', 'wpcmcp_confirmation_required' === code( call( 'content-set-status', array( 'post_id' => 20, 'status' => 'publish' ) ) ) && 'draft' === get_post( 20 )->post_status );
check( 'publish with a stale hash is refused', 'wpcmcp_edit_conflict' === code( call( 'content-set-status', array( 'post_id' => 20, 'status' => 'publish', 'confirm' => true, 'expected_state_hash' => 'old' ) ) ) && 'draft' === get_post( 20 )->post_status );

/* WordPress clears the password of a private post. */
wps_post( 21, array( 'post_type' => 'post', 'post_status' => 'publish', 'post_password' => 'private-secret' ) );
wp_set_object_terms( 21, array( 45 ), 'category' );
$start = c02_raw( 21 );
$GLOBALS['wps']['interfere_on_save'] = true;
$failed = call( 'content-set-status', c02_input( 21, array( 'status' => 'private' ) ) );
check( 'a failed change to private brings the password back, and no record holds it', true === err( $failed, 'rolled_back' ) && $start === c02_raw( 21 ) && false === strpos( json_encode( array( $failed->get_error_data(), $GLOBALS['wps']['meta'], audits() ) ), 'private-secret' ), array( $failed, c02_raw( 21 ) ) );
$dry = call( 'content-set-status', array( 'post_id' => 21, 'status' => 'private', 'dry_run' => true ) );
$private = call( 'content-set-status', c02_input( 21, array( 'status' => 'private' ) ) );
check( 'the dry run and the write say that private removes the password', true === ( $dry['password_removed'] ?? null ) && ! is_wp_error( $private ) && true === $private['password_removed'] && false === strpos( json_encode( $private ), 'private-secret' ), $private );

/* WordPress refuses to save an item without title, content and excerpt. A rollback to such a draft must still work. */
wps_post( 26, array( 'post_type' => 'post', 'post_title' => '', 'post_content' => '', 'post_excerpt' => '', 'post_name' => '' ) );
wp_set_object_terms( 26, array( 45 ), 'category' );
$start = c02_raw( 26 );
$GLOBALS['wps']['interfere_on_save'] = true;
$blank = call( 'content-update', c02_input( 26, array( 'title' => 'First title', 'slug' => 'first' ) ) );
check( 'a failed update of an empty draft makes it empty again', true === err( $blank, 'rolled_back' ) && $start === c02_raw( 26 ), array( $blank, c02_raw( 26 ) ) );
$blank = call( 'content-update', c02_input( 20, array( 'title' => '', 'content' => '', 'excerpt' => '' ) ) );
check( 'an update still cannot empty an item', 'empty_content' === err( $blank, 'cause' ) && true === err( $blank, 'rolled_back' ), $blank );

/* A user without unfiltered_html, on content that an administrator wrote. */
$embed = 'Before <iframe src="https://maps.test"></iframe> \\ after';
wps_post( 22, array( 'post_type' => 'post', 'post_title' => 'A & B', 'post_content' => $embed ) );
wp_set_object_terms( 22, array( 45 ), 'category' );
c02_limited_user( true );
$limited = call( 'content-update', c02_input( 22, array( 'title' => 'C & D' ) ) );
check( 'a title-only update by a limited user leaves an embed in the content alone', ! is_wp_error( $limited ) && $embed === get_post( 22 )->post_content && 'C &amp; D' === get_post( 22 )->post_title && false === $limited['content_filtered'], $limited );
$limited = call( 'content-set-status', c02_input( 22, array( 'status' => 'publish' ) ) );
check( 'publishing by a limited user leaves an embed alone', ! is_wp_error( $limited ) && $embed === get_post( 22 )->post_content, $limited );
$start = c02_raw( 22 );
$GLOBALS['wps']['interfere_on_save'] = true;
$limited = call( 'content-update', c02_input( 22, array( 'content' => 'New' ) ) );
check( 'a rollback for a limited user restores the embed', true === err( $limited, 'rolled_back' ) && $start === c02_raw( 22 ), array( $limited, c02_raw( 22 ) ) );
$limited = call( 'content-update', c02_input( 22, array( 'content' => 'X <iframe src="y"></iframe>Y' ) ) );
check( 'new markup from a limited user is filtered and reported', ! is_wp_error( $limited ) && true === $limited['content_filtered'] && 'X Y' === get_post( 22 )->post_content, $limited );
$limited = c02_create( array( 'post_type' => 'post', 'title' => 'E & F', 'content' => '<iframe>Z</iframe>' ) );
check( 'create by a limited user works and reports the filter', ! is_wp_error( $limited ) && true === $limited['content_filtered'] && 'Z' === get_post( $limited['post_id'] )->post_content && array( $limited['post_id'] ) === $limited['after'], $limited );
c02_limited_user( false );

/* Slugs, templates and values WordPress would drop without an error. */
wps_post( 23, array( 'post_type' => 'project', 'post_status' => 'publish', 'post_name' => 'taken' ) );
wps_post( 24, array( 'post_type' => 'project', 'post_status' => 'publish' ) );
$slug = call( 'content-update', c02_input( 24, array( 'slug' => 'Taken' ) ) );
check( 'a slug that is cleaned and made unique is accepted', ! is_wp_error( $slug ) && 'taken-2' === $slug['after']['slug'], $slug );
$slug = call( 'content-update', c02_input( 24, array( 'slug' => 'مرحبا' ) ) );
check( 'an Arabic slug is accepted', ! is_wp_error( $slug ) && '' !== $slug['after']['slug'], $slug );
update_post_meta( 24, '_wp_page_template', 'gone.php' );
$template = call( 'content-update', c02_input( 24, array( 'title' => 'Old template' ) ) );
check( 'a template the theme no longer has does not break other updates', ! is_wp_error( $template ) && 'gone.php' === get_page_template_slug( 24 ), $template );
$template = call( 'content-update', c02_input( 24, array( 'template' => 'default' ) ) );
check( 'template default removes the template', ! is_wp_error( $template ) && ! metadata_exists( 'post', 24, '_wp_page_template' ), $template );
wps_post( 25, array( 'post_type' => 'project', 'post_parent' => 24 ) );
$GLOBALS['wps']['denied'] = array( 'assign_post_tag', 'edit_post:23' );
foreach ( array(
	'wpcmcp_invalid_template'         => array( 24, array( 'template' => '../wp-config.php' ) ),
	'wpcmcp_parent_not_found'         => array( 24, array( 'parent_id' => 20 ) ),
	'wpcmcp_parent_cycle'             => array( 24, array( 'parent_id' => 25 ) ),
	'wpcmcp_parent_forbidden'         => array( 24, array( 'parent_id' => 23 ) ),
	'wpcmcp_featured_media_invalid'   => array( 24, array( 'featured_media_id' => 12 ) ),
	'wpcmcp_content_taxonomy_invalid' => array( 24, array( 'terms' => array( 'category' => array( 1 ) ) ) ),
	'wpcmcp_term_not_found'           => array( 24, array( 'terms' => array( 'topic' => array( 999 ) ) ) ),
	'wpcmcp_terms_forbidden'          => array( 20, array( 'terms' => array( 'post_tag' => array( 1 ) ) ) ),
	'wpcmcp_forbidden'                => array( 23, array( 'title' => 'x' ) ),
) as $want => $case ) {
	$count = count( $GLOBALS['wps']['posts'] );
	$got = call( 'content-update', array( 'post_id' => $case[0], 'confirm' => true, 'expected_state_hash' => WPCMCP_Guard::state_hash( c02_state( $case[0] ) ) ) + $case[1] );
	check( "$want is refused before anything is written", $want === code( $got ) && $count === count( $GLOBALS['wps']['posts'] ), $got );
}
$GLOBALS['wps']['denied'] = array();

$trash_target = wps_post( 14, array( 'post_type' => 'post', 'post_status' => 'draft' ) );
$trash_calls_before = isset( $GLOBALS['wps']['trash_calls'] ) ? $GLOBALS['wps']['trash_calls'] : 0;
$trash = call( 'content-trash', c02_input( 14 ) );
check( 'EMPTY_TRASH_DAYS zero refuses trash without calling wp_trash_post', is_wp_error( $trash ) && $trash_calls_before === ( $GLOBALS['wps']['trash_calls'] ?? 0 ) && get_post( 14 ), $trash );

wps_post( 15, array( 'post_type' => 'post', 'post_status' => 'trash', 'post_password' => 'restore-secret' ) );
update_post_meta( 15, '_wp_trash_meta_status', 'publish' );
$restored = call( 'content-restore', c02_input( 15 ) );
check( 'restore returns a trashed post as a draft, like WordPress since 5.6, and keeps its password', ! is_wp_error( $restored ) && 'draft' === get_post( 15 )->post_status && 'restore-secret' === get_post( 15 )->post_password, $restored );
wps_post( 15, array( 'post_type' => 'post', 'post_status' => 'trash' ) );
$GLOBALS['wps']['denied'] = array( 'delete_post:15' );
check( 'restore without delete_post is refused', 'wpcmcp_content_delete_forbidden' === code( call( 'content-restore', c02_input( 15 ) ) ) && 'trash' === get_post( 15 )->post_status );
/* A type can have its own capability for new items. */
get_post_type_object( 'project' )->cap->create_posts = 'create_projects';
$GLOBALS['wps']['denied'] = array( 'create_projects' );
check( 'create without the create_posts capability of the type is refused', 'wpcmcp_forbidden' === code( c02_create( array( 'post_type' => 'project', 'title' => 'No' ) ) ) );
$GLOBALS['wps']['denied'] = array();
/* Some sites filter the restored status back to the previous one. */
$previous = static function ( $status, $id, $was ) { return $was; };
add_filter( 'wp_untrash_post_status', $previous, 10, 3 );
foreach ( array( 'draft' => array( 'publish_posts' ), 'publish' => array() ) as $want => $denied ) {
	wps_post( 15, array( 'post_type' => 'post', 'post_status' => 'trash' ) );
	update_post_meta( 15, '_wp_trash_meta_status', 'publish' );
	$GLOBALS['wps']['denied'] = $denied;
	$restored = call( 'content-restore', c02_input( 15 ) );
	check( 'a site that restores the previous status gives ' . $want . ( $denied ? ' without' : ' with' ) . ' publish_posts', ! is_wp_error( $restored ) && $want === get_post( 15 )->post_status, $restored );
}
$GLOBALS['wps']['denied'] = array();
remove_filter( 'wp_untrash_post_status', $previous, 10 );
check( 'restore of an item outside Trash is refused', 'wpcmcp_content_not_trashed' === code( call( 'content-restore', c02_input( 15 ) ) ) );

foreach ( array( 'wpcmcp_audit', 'revision' ) as $internal_type ) {
	$internal = call( 'content-create', array( 'post_type' => $internal_type, 'title' => 'No' ) );
	check( "internal type $internal_type is refused", 'wpcmcp_post_type_not_allowed' === code( $internal ), $internal );
}
wps_post( 16, array( 'post_type' => 'wpcmcp_audit' ) );
wps_post( 17, array( 'post_type' => 'revision' ) );
/* The exact code: otherwise a wrong hash alone would pass this check. */
foreach ( array( 16, 17 ) as $internal_id ) {
	foreach ( array( 'content-update' => array( 'title' => 'No' ), 'content-set-status' => array( 'status' => 'publish' ), 'content-trash' => array(), 'content-restore' => array() ) as $ability => $change ) {
		$internal = call( $ability, c02_input( $internal_id, $change ) );
		check( "$ability refuses internal item $internal_id", 'wpcmcp_content_not_found' === code( $internal ), $internal );
	}
}

wps_post( 18, array( 'post_type' => 'page' ) );
check( 'page writes covered by page tools are refused', 'wpcmcp_use_page_tools' === code( call( 'content-update', c02_input( 18, array( 'title' => 'No' ) ) ) ), call( 'content-update', c02_input( 18, array( 'title' => 'No' ) ) ) );
check( 'pages cannot be trashed or restored through content abilities', 'wpcmcp_use_page_tools' === code( call( 'content-trash', c02_input( 18 ) ) ) && 'wpcmcp_use_page_tools' === code( call( 'content-restore', c02_input( 18 ) ) ) );

wps_post( 19, array( 'post_type' => 'project', 'post_title' => 'Elementor post' ) );
update_post_meta( 19, '_elementor_data', '[{"id":"x"}]' );
$elementor_content = call( 'content-update', c02_input( 19, array( 'content' => 'refuse' ) ) );
$elementor_title = call( 'content-update', c02_input( 19, array( 'title' => 'Title only is okay' ) ) );
check( 'Elementor content edits use Elementor tools while title-only edits work', 'wpcmcp_use_elementor_tools' === code( $elementor_content ) && ! is_wp_error( $elementor_title ) && 'Title only is okay' === get_post( 19 )->post_title, array( $elementor_content, $elementor_title ) );

/* The page abilities check templates too. The theme gives file => name; only wp-admin has get_page_templates(), which flips it. */
need( 'includes/class-wpcmcp-page-support.php' );
check( 'the page tools accept a template file outside wp-admin', ! function_exists( 'get_page_templates' ) && true === WPCMCP_Page_Support::validate_template( 'custom.php' ) && true === WPCMCP_Page_Support::validate_template( 'default' ) );
check( 'the page tools refuse a template name and an unknown file', 'wpcmcp_invalid_template' === code( WPCMCP_Page_Support::validate_template( 'Custom' ) ) && 'wpcmcp_invalid_template' === code( WPCMCP_Page_Support::validate_template( 'gone.php' ) ) );

/* The scenarios that need a working Trash. */
putenv( 'C02_TRASH_DAYS=30' );
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ), $lines, $exit );
putenv( 'C02_TRASH_DAYS' );
check( 'scenarios with EMPTY_TRASH_DAYS 30: ' . implode( "\n", $lines ), 0 === $exit );
if ( 0 === $exit ) { echo 'With EMPTY_TRASH_DAYS 30: ' . end( $lines ) . "\n"; }

finish();
