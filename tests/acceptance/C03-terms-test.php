<?php
/** C03: taxonomy-list, term-list, term-create, content-set-terms. Task: docs/tasks/C03.md */
require __DIR__ . '/../lib/harness.php';

/*
 * Taxonomy and term functions that the stubs do not have. They follow WordPress where the module depends on it:
 * a numeric string is looked up as a name or slug and becomes a new term when nothing matches (the trap that
 * integer term IDs avoid), term_exists() returns array( term_id, term_taxonomy_id ), and wp_insert_term() puts the
 * existing term ID in its error data. Names follow WordPress 6.9: the pre_term_name filters strip tags and encode &,
 * wp_insert_term() removes one level of slashes, names match without case and among siblings only, and a slug that
 * another name already uses gets a number instead of an error.
 */
function sanitize_title( $s ) {
	$s = preg_replace( '/&.+?;/', '', strtolower( strip_tags( (string) $s ) ) );
	$s = preg_replace( '/[^%a-z0-9 _-]/', '', str_replace( array( '.', '/' ), '-', $s ) );
	return trim( (string) preg_replace( '/-+/', '-', preg_replace( '/\s+/', '-', $s ) ), '-' );
}
/* The pre_term_name filters (sanitize_text_field, wp_filter_kses, _wp_specialchars): slashed in, slashed out. */
function sanitize_term_field( $field, $value, $id, $taxonomy, $context ) {
	if ( 'db' !== $context || 'name' !== $field ) { return 'slug' === $field ? sanitize_title( $value ) : $value; }
	return addslashes( htmlspecialchars( stripslashes( sanitize_text_field( $value ) ), ENT_NOQUOTES, 'UTF-8', false ) );
}
function get_taxonomy( $name ) { return isset( $GLOBALS['wps']['tax'][ $name ] ) ? $GLOBALS['wps']['tax'][ $name ] : false; }
function taxonomy_exists( $name ) { return false !== get_taxonomy( $name ); }
function get_taxonomies( $args = array(), $output = 'names' ) {
	$out = array();
	foreach ( $GLOBALS['wps']['tax'] as $name => $o ) {
		foreach ( $args as $k => $v ) { if ( ( isset( $o->$k ) ? $o->$k : null ) !== $v ) { continue 2; } }
		$out[ $name ] = 'names' === $output ? $name : $o;
	}
	return $out;
}
function is_object_in_taxonomy( $type, $taxonomy ) { return in_array( $taxonomy, get_object_taxonomies( $type ), true ); }
function register_taxonomy( $name, $types, $caps, $args = array() ) {
	$o              = (object) ( $args + array( 'name' => $name, 'label' => ucfirst( $name ), 'public' => true, 'show_ui' => true, 'hierarchical' => false ) );
	$o->object_type = (array) $types;
	$o->cap         = (object) $caps;
	$GLOBALS['wps']['tax'][ $name ] = $o;
	foreach ( (array) $types as $t ) { $GLOBALS['wps']['taxonomies'][ $t ][] = $name; }
}
function term_row( $id ) { return isset( $GLOBALS['wps']['term_rows'][ $id ] ) ? $GLOBALS['wps']['term_rows'][ $id ] : null; }
function term_copy( $id ) { $row = term_row( $id ); return $row ? clone $row : null; }
function term_exists( $term, $taxonomy = '', $parent = null ) {
	if ( is_int( $term ) ) {
		$row = term_row( $term );
		return $row && ( '' === $taxonomy || $row->taxonomy === $taxonomy ) ? array( 'term_id' => (string) $term, 'term_taxonomy_id' => (string) ( $term + 100 ) ) : null;
	}
	$term = trim( wp_unslash( (string) $term ) );
	$args = array( 'taxonomy' => $taxonomy, 'get' => 'all', 'orderby' => 'term_id', 'number' => 1 ) + ( is_numeric( $parent ) ? array( 'parent' => (int) $parent ) : array() );
	$rows = get_terms( $args + array( 'slug' => sanitize_title( $term ) ) );
	$rows = $rows ? $rows : get_terms( $args + array( 'name' => $term ) );
	return $rows ? array( 'term_id' => (string) $rows[0]->term_id, 'term_taxonomy_id' => (string) ( $rows[0]->term_id + 100 ) ) : null;
}
function get_term( $term, $taxonomy = '' ) {
	$id = (int) $term;
	if ( isset( $GLOBALS['wps']['hidden_term'] ) && $id === $GLOBALS['wps']['hidden_term'] ) { unset( $GLOBALS['wps']['hidden_term'] ); return null; }
	$row = term_row( $id );
	// Fault: get_term() ignores the taxonomy, so a test can see whether the module checks it itself.
	if ( ! $row || ( '' !== $taxonomy && empty( $GLOBALS['wps']['get_term_any_taxonomy'] ) && $row->taxonomy !== $taxonomy ) ) { return null; }
	return clone $row;
}
function get_terms( $args = array() ) {
	$tax = isset( $args['taxonomy'] ) ? $args['taxonomy'] : '';
	if ( ! taxonomy_exists( $tax ) ) { return new WP_Error( 'invalid_taxonomy', 'Invalid taxonomy.' ); }
	$rows = array();
	foreach ( $GLOBALS['wps']['term_rows'] as $row ) {
		if ( $row->taxonomy !== $tax ) { continue; }
		if ( ! empty( $args['search'] ) && false === stripos( $row->name, $args['search'] ) && false === stripos( $row->slug, $args['search'] ) ) { continue; }
		// hide_empty is on unless the caller turns it off. An empty string as name or slug does not filter.
		if ( ( ! isset( $args['get'] ) || 'all' !== $args['get'] ) && ( ! isset( $args['hide_empty'] ) || $args['hide_empty'] ) && ! $row->count ) { continue; }
		if ( isset( $args['parent'] ) && '' !== $args['parent'] && $row->parent !== (int) $args['parent'] ) { continue; }
		if ( isset( $args['name'] ) && '' !== $args['name'] ) {
			$wanted = array_map( function ( $n ) use ( $tax ) { return strtolower( stripslashes( sanitize_term_field( 'name', $n, 0, $tax, 'db' ) ) ); }, (array) $args['name'] );
			if ( ! in_array( strtolower( $row->name ), $wanted, true ) ) { continue; }
		}
		if ( isset( $args['slug'] ) && '' !== $args['slug'] && ! in_array( $row->slug, array_map( 'sanitize_title', (array) $args['slug'] ), true ) ) { continue; }
		$rows[] = clone $row;
	}
	$by_id = isset( $args['orderby'] ) && 'term_id' === $args['orderby'];
	usort( $rows, function ( $a, $b ) use ( $by_id ) { return $by_id ? $a->term_id - $b->term_id : strcasecmp( $a->name, $b->name ); } );
	if ( isset( $args['fields'] ) && 'count' === $args['fields'] ) { return count( $rows ); }
	$offset = isset( $args['offset'] ) ? (int) $args['offset'] : 0;
	$number = isset( $args['number'] ) ? (int) $args['number'] : 0;
	return $number > 0 ? array_slice( $rows, $offset, $number ) : array_slice( $rows, $offset );
}
function wp_insert_term( $term, $taxonomy, $args = array() ) {
	if ( ! taxonomy_exists( $taxonomy ) ) { return new WP_Error( 'invalid_taxonomy', 'Invalid taxonomy.' ); }
	if ( ! empty( $GLOBALS['wps']['fail_insert_term'] ) ) { $GLOBALS['wps']['fail_insert_term'] = false; return new WP_Error( 'db_insert_error', 'Insert failed.' ); }
	if ( '' === trim( (string) $term ) ) { return new WP_Error( 'empty_term_name', 'A name is required.' ); }
	$name = wp_unslash( sanitize_term_field( 'name', $term, 0, $taxonomy, 'db' ) );
	if ( '' === $name ) { return new WP_Error( 'invalid_term_name', 'Invalid term name.' ); }
	$parent   = isset( $args['parent'] ) ? (int) $args['parent'] : 0;
	$provided = ! empty( $args['slug'] );
	$slug     = sanitize_title( $provided ? $args['slug'] : $name );
	$siblings = array( 'taxonomy' => $taxonomy, 'hide_empty' => false ) + ( get_taxonomy( $taxonomy )->hierarchical ? array( 'parent' => $parent ) : array() );
	$by_slug  = '' !== $slug ? get_terms( array( 'taxonomy' => $taxonomy, 'get' => 'all', 'slug' => $slug ) ) : array();
	foreach ( get_terms( $siblings + array( 'name' => array( wp_slash( $name ) ) ) ) as $row ) {
		if ( ! $provided || $row->slug === $slug || $by_slug ) { return new WP_Error( 'term_exists', 'A term with the name provided already exists.', $row->term_id ); }
	}
	$slugs = array_column( $GLOBALS['wps']['term_rows'], 'slug' );
	for ( $base = $slug, $n = 2; '' !== $slug && in_array( $slug, $slugs, true ); $n++ ) { $slug = "$base-$n"; }
	$id   = ++$GLOBALS['wps']['next_id'];
	$slug = '' === $slug ? (string) $id : $slug; // A name without a usable slug gets its ID as slug.
	$GLOBALS['wps']['term_rows'][ $id ] = (object) array( 'term_id' => $id, 'name' => $name, 'slug' => $slug, 'taxonomy' => $taxonomy, 'parent' => $parent, 'count' => 0, 'description' => '' );
	if ( ! empty( $GLOBALS['wps']['throw_after_insert'] ) ) { $GLOBALS['wps']['throw_after_insert'] = false; throw new RuntimeException( 'A created_term hook failed.' ); }
	if ( ! empty( $GLOBALS['wps']['hide_next_term'] ) ) { $GLOBALS['wps']['hide_next_term'] = false; $GLOBALS['wps']['hidden_term'] = $id; }
	return array( 'term_id' => $id, 'term_taxonomy_id' => $id + 100 );
}
/* Records the type of every value it is given, so a test can see whether IDs arrive as integers. */
function wp_set_object_terms( $object_id, $terms, $taxonomy, $append = false ) {
	if ( ! taxonomy_exists( $taxonomy ) ) { return new WP_Error( 'invalid_taxonomy', 'Invalid taxonomy.' ); }
	$list = (array) $terms;
	$GLOBALS['wps']['term_calls'][] = array_map( 'gettype', $list );
	$ids = array();
	foreach ( $list as $term ) {
		if ( '' === trim( (string) $term ) ) { continue; }
		$found = term_exists( $term, $taxonomy );
		if ( ! $found ) {
			if ( is_int( $term ) ) { continue; }
			$found = wp_insert_term( (string) $term, $taxonomy );
			if ( is_wp_error( $found ) ) { return $found; }
		}
		$ids[] = (int) $found['term_id'];
	}
	$ids = array_values( array_unique( $ids ) );
	if ( ! empty( $GLOBALS['wps']['drop_terms'] ) ) {
		// Fault: the write loses its last term and changes modified_gmt, the way a save does. Counts down per call.
		$GLOBALS['wps']['drop_terms']--;
		array_pop( $ids );
		if ( isset( $GLOBALS['wps']['posts'][ $object_id ] ) ) { $GLOBALS['wps']['posts'][ $object_id ]->post_modified_gmt = '2099-01-01 00:00:00'; }
	}
	$all = $ids;
	if ( $append ) { foreach ( wp_get_object_terms( $object_id, $taxonomy ) as $t ) { $all[] = (int) $t->term_id; } }
	$all = array_values( array_unique( $all ) );
	$GLOBALS['wps']['terms'][ $object_id ][ $taxonomy ] = array_map( 'term_copy', $all );
	return array_map( function ( $id ) { return (string) ( $id + 100 ); }, $ids ); // Append mode returns only the terms it was given.
}

/* Helpers. */
function names( $r, $key = 'name' ) { $n = is_wp_error( $r ) ? array( 'error' ) : array_column( $r['items'], $key ); sort( $n ); return $n; }
function keys_of( $item ) { $k = array_keys( (array) $item ); sort( $k ); return $k; }
function create_term( $o = array() ) { return call( 'term-create', $o + array( 'taxonomy' => 'post_tag', 'name' => 'Breaking' ) ); }
function create_term_confirmed( $o = array() ) {
	$dry = create_term( array( 'dry_run' => true ) + $o );
	return create_term( $o + array( 'confirm' => true, 'expected_state_hash' => is_wp_error( $dry ) ? 'none' : $dry['state_hash'] ) );
}
function set_terms( $o = array() ) {
	$base = array( 'post_id' => 1, 'taxonomy' => 'category', 'term_ids' => array( 22 ), 'mode' => 'replace' );
	$dry  = call( 'content-set-terms', array( 'dry_run' => true ) + $o + $base );
	return call( 'content-set-terms', $o + $base + array( 'confirm' => true, 'expected_state_hash' => is_wp_error( $dry ) ? 'none' : $dry['state_hash'] ) );
}
function term_calls_count() { return count( $GLOBALS['wps']['term_calls'] ); }
function terms_now( $post, $taxonomy ) { $ids = array(); foreach ( $GLOBALS['wps']['terms'][ $post ][ $taxonomy ] ?? array() as $t ) { $ids[] = (int) $t->term_id; } sort( $ids ); return $ids; }
function named( $name ) { $n = 0; foreach ( $GLOBALS['wps']['term_rows'] as $row ) { if ( $row->name === $name ) { $n++; } } return $n; }

$w = &$GLOBALS['wps'];
$w['tax']       = array();
$w['term_rows'] = array();
$w['term_calls'] = array();
foreach ( array(
	'post'       => array( 'label' => 'Post', 'hierarchical' => false ),
	'page'       => array( 'label' => 'Page', 'hierarchical' => true ),
	'project'    => array( 'label' => 'Project' ),
	'attachment' => array( 'label' => 'Attachment' ),
) as $t => $a ) {
	register_post_type( $t, array( 'public' => true, 'show_ui' => true ) + $a );
}
register_taxonomy( 'category', 'post', array( 'manage_terms' => 'manage_categories', 'assign_terms' => 'assign_categories' ), array( 'label' => 'Categories', 'hierarchical' => true ) );
register_taxonomy( 'post_tag', 'post', array( 'manage_terms' => 'manage_post_tags', 'assign_terms' => 'assign_post_tags' ), array( 'label' => 'Tags' ) );
register_taxonomy( 'genre', 'project', array( 'manage_terms' => 'manage_genres', 'assign_terms' => 'assign_genres' ), array( 'label' => 'Genres' ) );
register_taxonomy( 'topic', array( 'post', 'attachment' ), array( 'manage_terms' => 'manage_topics', 'assign_terms' => 'edit_posts' ), array( 'label' => 'Topics' ) );
register_taxonomy( 'internal_tax', 'post', array( 'manage_terms' => 'manage_options', 'assign_terms' => 'edit_posts' ), array( 'show_ui' => false, 'public' => false ) );
register_taxonomy( 'wp_theme', 'post', array( 'manage_terms' => 'manage_options', 'assign_terms' => 'edit_posts' ) );

foreach ( array(
	array( 21, 'category', 'News', 'news' ),
	array( 22, 'category', 'Local', 'local' ),
	array( 23, 'category', 'World', 'world' ),
	array( 31, 'post_tag', 'Release', 'release' ),
	array( 41, 'genre', 'Drama', 'drama' ),
	array( 51, 'internal_tax', 'Hidden', 'hidden' ),
) as $row ) {
	$w['term_rows'][ $row[0] ] = (object) array( 'term_id' => $row[0], 'name' => $row[2], 'slug' => $row[3], 'taxonomy' => $row[1], 'parent' => 0, 'count' => 1, 'description' => '' );
}

wps_post( 1, array( 'post_type' => 'post', 'post_status' => 'publish', 'post_modified_gmt' => '2026-01-01 00:00:00' ) );
wps_post( 2, array( 'post_type' => 'post', 'post_status' => 'draft' ) );
wps_post( 3, array( 'post_type' => 'project', 'post_status' => 'publish' ) );
wps_post( 5, array( 'post_type' => 'attachment', 'post_status' => 'inherit' ) );
$w['terms'][1] = array( 'category' => array( term_copy( 21 ) ) );
$w['terms'][3] = array( 'genre' => array( term_copy( 41 ) ) );

need( 'modules/content-read/class-wpcmcp-content-read.php' ); // content_state() and the type rules; its abilities are not registered here.
load_module( 'terms' );
manifest_check( 'terms' );

/* taxonomy-list: served taxonomies that this user can assign or manage. */
$r = call( 'taxonomy-list' );
check( 'taxonomy-list shows served taxonomies, not internal ones', array( 'category', 'genre', 'post_tag', 'topic' ) === names( $r ), $r );
$cat = is_wp_error( $r ) ? array() : $r['items'][ array_search( 'category', array_column( $r['items'], 'name' ), true ) ];
check( 'taxonomy-list fields', array( 'can_assign', 'can_manage', 'hierarchical', 'label', 'name', 'object_types' ) === keys_of( $cat ), $cat );
check( 'taxonomy-list category values', array( 'post' ) === $cat['object_types'] && true === $cat['hierarchical'] && true === $cat['can_assign'] && true === $cat['can_manage'], $cat );
$tp = is_wp_error( $r ) ? array() : $r['items'][ array_search( 'topic', array_column( $r['items'], 'name' ), true ) ];
check( 'taxonomy-list leaves out content types this module does not serve', array( 'post' ) === ( $tp['object_types'] ?? null ), $tp );
$w['denied'] = array( 'manage_categories' );
$cat = call( 'taxonomy-list' )['items'][ array_search( 'category', array_column( call( 'taxonomy-list' )['items'], 'name' ), true ) ];
check( 'a missing manage capability is shown as can_manage false', true === $cat['can_assign'] && false === $cat['can_manage'], $cat );
$w['denied'] = array( 'assign_genres', 'manage_genres' );
check( 'a taxonomy the user can neither assign nor manage is left out', ! in_array( 'genre', names( call( 'taxonomy-list' ) ), true ) );
$w['denied'] = array();

/* term-list: paged, sorted by name, with search. */
$r = call( 'term-list', array( 'taxonomy' => 'category' ) );
check( 'term-list lists the terms of one taxonomy by name', array( 'Local', 'News', 'World' ) === names( $r ) && array( 22, 21, 23 ) === array_column( $r['items'], 'id' ), $r );
check( 'term-list fields and paging', array( 'count', 'id', 'name', 'parent_id', 'slug' ) === keys_of( $r['items'][0] ) && 3 === $r['total'] && 1 === $r['page'] && 20 === $r['per_page'], $r );
check( 'term-list second page', array( 'World' ) === names( call( 'term-list', array( 'taxonomy' => 'category', 'per_page' => 2, 'page' => 2 ) ) ) );
check( 'term-list search matches names and slugs without case', array( 'News' ) === names( call( 'term-list', array( 'taxonomy' => 'category', 'search' => 'NEW' ) ) ) && array( 'Local' ) === names( call( 'term-list', array( 'taxonomy' => 'category', 'search' => 'loc' ) ) ) );
foreach ( array( 'internal_tax', 'wp_theme', 'nope' ) as $t ) {
	check( "term-list refuses $t", 'wpcmcp_taxonomy_not_allowed' === code( call( 'term-list', array( 'taxonomy' => $t ) ) ) );
}
$w['denied'] = array( 'assign_genres', 'manage_genres' );
check( 'term-list needs assign or manage on the taxonomy', 'wpcmcp_forbidden' === code( call( 'term-list', array( 'taxonomy' => 'genre' ) ) ) );
$w['denied'] = array();
check( 'term-list per_page is at most 100', 'ability_invalid_input' === code( call( 'term-list', array( 'taxonomy' => 'category', 'per_page' => 101 ) ) ) );

/* term-create: a duplicate is refused with the existing ID, the service role cannot create categories. */
$dry = create_term( array( 'dry_run' => true ) );
check( 'term-create dry_run returns the state hash and creates nothing', ! is_wp_error( $dry ) && false === $dry['applied'] && true === $dry['dry_run'] && 0 === $dry['term_id'] && 64 === strlen( $dry['state_hash'] ) && 0 === named( 'Breaking' ), $dry );
check( 'term-create dry_run has the create state', array( 'existing_term_id', 'name', 'slug', 'taxonomy' ) === keys_of( $dry['before'] ?? array() ) && 0 === $dry['before']['existing_term_id'], $dry );
$r = create_term_confirmed();
check( 'term-create makes the term with the confirmed hash', ! is_wp_error( $r ) && true === $r['applied'] && is_int( $r['term_id'] ) && $r['term_id'] > 0 && 'Breaking' === get_term( $r['term_id'], 'post_tag' )->name, $r );
check( 'term-create reports the new term and checkpoint', ! is_wp_error( $r ) && $r['after']['existing_term_id'] === $r['term_id'] && $r['checkpoint_id'] > 0 && 'success' === last_audit( 'status' ), $r );
check( 'term-create output fields', ! is_wp_error( $r ) && array( 'after', 'applied', 'audit_request_id', 'before', 'checkpoint_id', 'dry_run', 'state_hash', 'term_id' ) === keys_of( $r ), $r );
$dup = create_term_confirmed( array( 'name' => 'Release' ) );
check( 'a duplicate name is refused and returns the existing ID in the error data', 'wpcmcp_term_exists' === code( $dup ) && 31 === err( $dup, 'existing_term_id' ) && is_int( err( $dup, 'existing_term_id' ) ) && 409 === err( $dup, 'status' ), $dup );
$dup = create_term_confirmed( array( 'name' => 'Rel', 'slug' => 'release' ) );
check( 'a duplicate slug is refused with the existing ID', 'wpcmcp_term_exists' === code( $dup ) && 31 === err( $dup, 'existing_term_id' ), $dup );
$w['denied'] = array( 'manage_categories' );
$r = create_term_confirmed( array( 'taxonomy' => 'category', 'name' => 'Sports' ) );
check( 'the service role cannot create a category (manage_categories)', 'wpcmcp_forbidden' === code( $r ) && 0 === named( 'Sports' ), $r );
$w['denied'] = array();
foreach ( array( 'internal_tax', 'wp_theme' ) as $t ) {
	check( "term-create refuses $t", 'wpcmcp_taxonomy_not_allowed' === code( create_term_confirmed( array( 'taxonomy' => $t, 'name' => 'X' ) ) ) );
}
check( 'a blank name is refused', 'wpcmcp_term_name_required' === code( create_term( array( 'name' => '   ', 'dry_run' => true ) ) ) && 'ability_invalid_input' === code( create_term( array( 'name' => '', 'dry_run' => true ) ) ) );
check( 'term-create needs confirm and the hash', 'wpcmcp_confirmation_required' === code( create_term( array( 'name' => 'Unconfirmed' ) ) ) && 'wpcmcp_state_hash_required' === code( create_term( array( 'name' => 'Unconfirmed', 'confirm' => true ) ) ) && 'wpcmcp_edit_conflict' === code( create_term( array( 'name' => 'Unconfirmed', 'confirm' => true, 'expected_state_hash' => 'deadbeef' ) ) ) );
$w['fail_insert_term'] = true;
$r = create_term_confirmed( array( 'name' => 'Failing' ) );
check( 'a failed insert changes nothing and is reported as rolled back', 'wpcmcp_write_failed' === code( $r ) && 'wpcmcp_term_insert_failed' === err( $r, 'cause' ) && true === err( $r, 'rolled_back' ) && 0 === named( 'Failing' ), $r );
$w['hide_next_term'] = true;
$r = create_term_confirmed( array( 'name' => 'Unreadable' ) );
$new_id = (int) ( err( $r, 'restore_info' )['created_term_id'] ?? 0 );
check( 'a created term that cannot be read back is reported, not hidden', 'wpcmcp_write_failed' === code( $r ) && 'wpcmcp_term_missing' === err( $r, 'cause' ) && false === err( $r, 'rolled_back' ) && $new_id > 0 && 1 === named( 'Unreadable' ), $r );
check( 'the failed create is audited as failed', 'failed' === last_audit( 'status' ) );

/* term-create reports the name and slug that WordPress stored, and compares names the way WordPress does. */
$r = create_term_confirmed( array( 'name' => 'Q&A <b>Desk</b>' ) );
check( 'the stored name and slug are reported', ! is_wp_error( $r ) && 'Q&amp;A Desk' === $r['after']['name'] && 'qa-desk' === $r['after']['slug'] && $r['after']['name'] === term_row( $r['term_id'] )->name, $r );
check( 'the dry run already shows the name WordPress will store', ! is_wp_error( $r ) && 'Q&amp;A Desk' === $r['before']['name'] && '' === $r['before']['slug'], $r );
$dup = create_term_confirmed( array( 'name' => 'q&a desk', 'slug' => 'other-desk' ) );
check( 'an encoded name is found again, without case', 'wpcmcp_term_exists' === code( $dup ) && ! is_wp_error( $r ) && $r['term_id'] === err( $dup, 'existing_term_id' ), $dup );
$r = create_term_confirmed( array( 'name' => 'AC\\DC' ) );
check( 'a backslash in a name is kept', ! is_wp_error( $r ) && 'AC\\DC' === $r['after']['name'] && 'AC\\DC' === term_row( $r['term_id'] )->name, $r );
$dup = create_term_confirmed( array( 'name' => 'AC\\DC', 'slug' => 'ac-dc-2' ) );
check( 'a name with a backslash is found again', 'wpcmcp_term_exists' === code( $dup ) && ! is_wp_error( $r ) && $r['term_id'] === err( $dup, 'existing_term_id' ), $dup );
$c = create_term_confirmed( array( 'name' => 'C' ) );
$dup = create_term_confirmed( array( 'name' => 'C++' ) );
check( 'a name whose automatic slug is taken is refused', 'wpcmcp_term_exists' === code( $dup ) && ! is_wp_error( $c ) && $c['term_id'] === err( $dup, 'existing_term_id' ), $dup );
$r = create_term_confirmed( array( 'name' => 'C++', 'slug' => 'C Plus Plus' ) );
check( 'the same name works with its own slug, and the stored slug is reported', ! is_wp_error( $r ) && 'C++' === $r['after']['name'] && 'c-plus-plus' === $r['after']['slug'], $r );
$r = create_term_confirmed( array( 'name' => '0' ) );
check( 'the name 0 is accepted', ! is_wp_error( $r ) && '0' === $r['after']['name'], $r );
$r = create_term_confirmed( array( 'name' => '+++' ) );
check( 'a name without a slug of its own does not match every term', ! is_wp_error( $r ) && '+++' === $r['after']['name'] && (string) $r['term_id'] === $r['after']['slug'], $r );
check( 'a name of tags only is refused', 'wpcmcp_term_name_required' === code( create_term( array( 'name' => '<b></b>', 'dry_run' => true ) ) ) );
$w['throw_after_insert'] = true;
$r = create_term_confirmed( array( 'name' => 'Hooked' ) );
$left = 0;
foreach ( $w['term_rows'] as $row ) { if ( 'Hooked' === $row->name ) { $left = $row->term_id; } }
check( 'a term left behind by a failing hook is reported', 'wpcmcp_write_failed' === code( $r ) && false === err( $r, 'rolled_back' ) && $left > 0 && $left === ( err( $r, 'restore_info' )['existing_term_id'] ?? 0 ), $r );

/* content-set-terms. */
$r = set_terms( array( 'term_ids' => array( 23, 22 ), 'mode' => 'replace' ) );
check( 'replace mode sets two terms and drops the old one', ! is_wp_error( $r ) && true === $r['applied'] && array( 21 ) === $r['before']['terms']['category'] && array( 22, 23 ) === $r['after']['terms']['category'], $r );
check( 'a write is checkpointed and audited', ! is_wp_error( $r ) && $r['checkpoint_id'] > 0 && 'success' === last_audit( 'status' ) && 'content-set-terms' === last_audit( 'ability_name' ), $r );
check( 'content-set-terms output fields', ! is_wp_error( $r ) && array( 'after', 'applied', 'audit_request_id', 'before', 'checkpoint_id', 'dry_run', 'state_hash' ) === keys_of( $r ), $r );
$w['terms'][1]['category'] = array( term_copy( 21 ) );
$r = set_terms( array( 'term_ids' => array( 22 ), 'mode' => 'add' ) );
check( 'add mode keeps the existing terms', ! is_wp_error( $r ) && array( 21, 22 ) === $r['after']['terms']['category'], $r );
$r = set_terms( array( 'term_ids' => array( 22, 22 ), 'mode' => 'replace' ) );
check( 'repeated IDs are sent once', ! is_wp_error( $r ) && array( 22 ) === $r['after']['terms']['category'], $r );
$r = set_terms( array( 'term_ids' => array(), 'mode' => 'replace' ) );
check( 'replace with an empty list removes this taxonomy only', ! is_wp_error( $r ) && array() === $r['after']['terms']['category'] && array() === $r['after']['terms']['post_tag'], $r );
$types = array();
foreach ( $w['term_calls'] as $call_types ) { $types = array_merge( $types, $call_types ); }
check( 'term IDs reach wp_set_object_terms as integers', array( 'integer' ) === array_values( array_unique( $types ) ), $types );

$before_calls = term_calls_count();
$r = set_terms( array( 'term_ids' => array( '21' ) ) );
check( 'a numeric string ID is refused and creates no term', 'ability_invalid_input' === code( $r ) && $before_calls === term_calls_count() && 0 === named( '21' ), $r );

$before_calls = term_calls_count();
$r = set_terms( array( 'taxonomy' => 'post_tag', 'term_ids' => array( 21 ) ) );
check( 'an ID from another taxonomy is refused', 'wpcmcp_term_not_found' === code( $r ) && $before_calls === term_calls_count() && array() === terms_now( 1, 'post_tag' ), $r );
$w['get_term_any_taxonomy'] = true;
$r = set_terms( array( 'taxonomy' => 'post_tag', 'term_ids' => array( 21 ) ) );
$w['get_term_any_taxonomy'] = false;
check( 'the module refuses another taxonomy itself, not only through get_term', 'wpcmcp_term_not_found' === code( $r ) && array() === terms_now( 1, 'post_tag' ), $r );

$before_calls = term_calls_count();
$r = set_terms( array( 'post_id' => 3, 'taxonomy' => 'category', 'term_ids' => array( 22 ) ) );
check( 'a taxonomy not attached to the content type is refused', 'wpcmcp_taxonomy_not_attached' === code( $r ) && $before_calls === term_calls_count(), $r );
$r = set_terms( array( 'taxonomy' => 'genre', 'term_ids' => array( 41 ) ) );
check( 'a genre is refused on a post', 'wpcmcp_taxonomy_not_attached' === code( $r ) && array( 22 ) !== terms_now( 1, 'genre' ), $r );
foreach ( array( 'internal_tax', 'wp_theme' ) as $t ) {
	check( "content-set-terms refuses $t", 'wpcmcp_taxonomy_not_allowed' === code( set_terms( array( 'taxonomy' => $t, 'term_ids' => array( 51 ) ) ) ) );
}
check( 'a missing item and an attachment look missing', 'wpcmcp_content_not_found' === code( set_terms( array( 'post_id' => 999 ) ) ) && 'wpcmcp_content_not_found' === code( set_terms( array( 'post_id' => 5 ) ) ) );
$w['denied'] = array( 'edit_post:1' );
check( 'edit_post is checked for the item', 'wpcmcp_forbidden' === code( set_terms() ) );
$w['denied'] = array( 'assign_categories' );
check( 'assign_terms of the built-in taxonomy is checked, not only edit_posts', 'wpcmcp_forbidden' === code( set_terms() ) );
$w['denied'] = array( 'assign_term:22' );
$before_calls = term_calls_count();
check( 'assign_term is checked for each term, as the REST API does', 'wpcmcp_forbidden' === code( set_terms( array( 'term_ids' => array( 23, 22 ) ) ) ) && $before_calls === term_calls_count() );
$w['denied'] = array( 'assign_genres' );
check( 'the assign capability of the taxonomy is checked', 'wpcmcp_forbidden' === code( set_terms( array( 'post_id' => 3, 'taxonomy' => 'genre', 'term_ids' => array( 41 ) ) ) ) );
$w['denied'] = array();

$before_calls = term_calls_count();
$dry = call( 'content-set-terms', array( 'post_id' => 1, 'taxonomy' => 'category', 'term_ids' => array( 22 ), 'mode' => 'replace', 'dry_run' => true ) );
check( 'dry_run returns the content state hash and changes nothing', ! is_wp_error( $dry ) && false === $dry['applied'] && $dry['state_hash'] === WPCMCP_Guard::state_hash( WPCMCP_Content_Read::content_state( get_post( 1 ) ) ) && array() === terms_now( 1, 'post_tag' ) && $before_calls === term_calls_count(), $dry );
check( 'a write needs confirm', 'wpcmcp_confirmation_required' === code( call( 'content-set-terms', array( 'post_id' => 1, 'taxonomy' => 'category', 'term_ids' => array( 22 ), 'mode' => 'replace' ) ) ) );
check( 'a write needs the state hash', 'wpcmcp_state_hash_required' === code( call( 'content-set-terms', array( 'post_id' => 1, 'taxonomy' => 'category', 'term_ids' => array( 22 ), 'mode' => 'replace', 'confirm' => true ) ) ) );
$stale = call( 'content-set-terms', array( 'post_id' => 1, 'taxonomy' => 'category', 'term_ids' => array( 22 ), 'mode' => 'replace', 'confirm' => true, 'expected_state_hash' => 'deadbeef' ) );
check( 'a stale state hash is a conflict and carries the current hash', 'wpcmcp_edit_conflict' === code( $stale ) && 409 === err( $stale, 'status' ) && $dry['state_hash'] === err( $stale, 'current_state_hash' ), $stale );

// Failure restores the earlier terms.
$w['terms'][1]['category'] = array( term_copy( 21 ) );
$w['drop_terms'] = 1;
$r = set_terms( array( 'term_ids' => array( 22, 23 ), 'mode' => 'replace' ) );
check( 'a failed write reports the cause, rolled_back and checkpoint', 'wpcmcp_write_failed' === code( $r ) && 'wpcmcp_terms_mismatch' === err( $r, 'cause' ) && true === err( $r, 'rolled_back' ) && err( $r, 'checkpoint_id' ) > 0, $r );
check( 'a failed write restores the earlier terms', array( 21 ) === terms_now( 1, 'category' ) && 'rolled_back' === last_audit( 'status' ), terms_now( 1, 'category' ) );
$w['terms'][1]['category'] = array( term_copy( 21 ) );
$w['drop_terms'] = 2;
$r = set_terms( array( 'term_ids' => array( 22, 23 ), 'mode' => 'replace' ) );
check( 'if the restore is also short, rolled_back is false', 'wpcmcp_write_failed' === code( $r ) && false === err( $r, 'rolled_back' ) && 'failed' === last_audit( 'status' ), $r );
$w['drop_terms'] = 0;

// Permissions: the ability needs edit_posts for each of the four abilities.
$w['denied'] = array( 'edit_posts' );
foreach ( array(
	'taxonomy-list'      => array(),
	'term-list'          => array( 'taxonomy' => 'category' ),
	'term-create'        => array( 'taxonomy' => 'post_tag', 'name' => 'Denied' ),
	'content-set-terms'  => array( 'post_id' => 1, 'taxonomy' => 'category', 'term_ids' => array( 22 ), 'mode' => 'replace' ),
) as $name => $input ) {
	check( "$name needs edit_posts", 'ability_invalid_permissions' === code( call( $name, $input ) ) );
}
$w['denied'] = array();
finish();
