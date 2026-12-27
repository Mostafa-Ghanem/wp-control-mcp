<?php
/** V01: revision-list and revision-diff. Task: docs/tasks/V01.md */
require __DIR__ . '/../lib/harness.php';

/* WordPress functions that the stubs do not have. Each one follows core for the cases used below. */
function post_type_supports( $type, $feature ) { $o = get_post_type_object( (string) $type ); return null !== $o && isset( $o->supports ) && in_array( $feature, $o->supports, true ); }
function wp_revisions_enabled( $post ) { return post_type_supports( $post->post_type, 'revisions' ); }
/* Core: an autosave is a revision whose name contains "<parent ID>-autosave". Returns the parent ID, or false. */
function wp_is_post_autosave( $post ) { $post = get_post( $post ); if ( ! $post ) { return false; } return false !== strpos( $post->post_name, $post->post_parent . '-autosave' ) ? (int) $post->post_parent : false; }
/* Core: the revisions of an item, newest first. None while revisions are off, unless check_enabled is false. */
function wp_get_post_revisions( $post = 0, $args = null ) {
	$post = get_post( $post );
	if ( ! $post ) { return array(); }
	if ( ( ! isset( $args['check_enabled'] ) || $args['check_enabled'] ) && ! wp_revisions_enabled( $post ) ) { return array(); }
	$out = array();
	foreach ( $GLOBALS['wps']['posts'] as $p ) { if ( 'revision' === $p->post_type && (int) $p->post_parent === (int) $post->ID ) { $out[] = clone $p; } }
	usort( $out, static function ( $a, $b ) { return strcmp( $b->post_date_gmt, $a->post_date_gmt ) ?: $b->ID - $a->ID; } );
	$GLOBALS['wps']['revision_query'] = (array) $args;
	return isset( $args['fields'] ) && 'ids' === $args['fields'] ? array_column( $out, 'ID' ) : $out;
}
function v01_revision( $id, $parent, $date, $title, $content, $extra = array() ) {
	wps_post( $id, $extra + array( 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => $parent, 'post_title' => $title, 'post_excerpt' => 'Short', 'post_content' => $content, 'post_name' => $parent . '-revision-v1', 'post_date_gmt' => $date, 'post_author' => 7 ) );
}
/* The lines "$prefix$i" for i from $from to $to, joined by newlines. */
function v01_lines( $prefix, $from, $to ) { return implode( "\n", array_map( static function ( $i ) use ( $prefix ) { return $prefix . $i; }, range( $from, $to ) ) ); }
/* Twenty lines L1 to L20. The numbers in $changed are written X instead of L. */
function v01_gaps( $changed ) { $out = array(); for ( $i = 1; $i <= 20; $i++ ) { $out[] = ( in_array( $i, $changed, true ) ? 'X' : 'L' ) . $i; } return implode( "\n", $out ); }
/* The fields of a diff keyed by name. Empty when the call failed. */
function v01_fields( $r ) { $out = array(); foreach ( is_array( $r ) ? $r['fields'] : array() as $f ) { $out[ $f['name'] ] = $f; } return $out; }
/* The items of a list. Empty when the call failed. */
function v01_items( $r ) { return is_array( $r ) ? $r['items'] : array(); }

register_post_type( 'post', array( 'public' => true, 'show_ui' => true, 'label' => 'Post', 'supports' => array( 'title', 'revisions' ) ) );
register_post_type( 'note', array( 'show_ui' => true, 'label' => 'Note', 'supports' => array( 'title' ) ) );
register_post_type( 'wpcmcp_audit', array() );
/* The manifest check lists every definition loaded so far, so it runs before content-read is loaded. */
load_module( 'revisions-read' ); manifest_check( 'revisions-read' ); load_module( 'content-read' );

$w = &$GLOBALS['wps'];
wps_post( 1, array( 'post_status' => 'publish', 'post_title' => 'Hello', 'post_excerpt' => 'Short', 'post_content' => "Intro\nBody two\nEnd" ) );
wps_post( 2, array( 'post_status' => 'publish', 'post_title' => 'Other item' ) );
wps_post( 5, array( 'post_status' => 'publish', 'post_title' => 'Locked', 'post_password' => 'hunter2' ) );
wps_post( 6, array( 'post_type' => 'wpcmcp_audit', 'post_status' => 'private' ) );
wps_post( 7, array( 'post_status' => 'publish', 'post_title' => 'Long', 'post_content' => v01_lines( 'new ', 1, 300 ) ) );
wps_post( 8, array( 'post_status' => 'publish', 'post_title' => 'Gaps' ) );
wps_post( 30, array( 'post_type' => 'note', 'post_status' => 'publish', 'post_title' => 'Note' ) );
wps_post( 40, array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_parent' => 1 ) );
v01_revision( 11, 1, '2026-01-02 10:00:00', 'Old title', "Intro\nBody one\nEnd" );
v01_revision( 12, 1, '2026-01-03 10:00:00', 'New title', "Intro\nBody two\nEnd" );
v01_revision( 13, 1, '2026-01-04 09:00:00', 'New title', "Intro\nBody two\nEnd\nMore", array( 'post_name' => '1-autosave-v1' ) );
v01_revision( 21, 2, '2026-01-02 10:00:00', 'Other old', 'Text' );
v01_revision( 31, 30, '2026-01-07 10:00:00', 'Note old', 'Note text' );
v01_revision( 51, 5, '2026-01-05 10:00:00', 'First', 'Secret body' );
v01_revision( 52, 5, '2026-01-06 10:00:00', 'Second', 'Secret body 2' );
v01_revision( 61, 7, '2026-01-09 10:00:00', 'Long', v01_lines( 'old ', 1, 300 ) );
v01_revision( 81, 8, '2026-01-10 10:00:00', 'Gaps', v01_gaps( array() ) );
v01_revision( 82, 8, '2026-01-11 10:00:00', 'Gaps', v01_gaps( array( 2, 19 ) ) );
update_post_meta( 11, '_elementor_data', '{"a":1}' );

/* Two revisions with a changed title and content, and the list that holds them. */
$r = call( 'revision-list', array( 'post_id' => 1 ) );
check( 'list: newest first, autosaves included', array( 13, 12, 11 ) === array_column( v01_items( $r ), 'id' ), $r );
check( 'list: the autosave is labelled, saved revisions are not', array( true, false, false ) === array_column( v01_items( $r ), 'autosave' ), $r );
check( 'list: only the revision with its own Elementor data says so', array( false, false, true ) === array_column( v01_items( $r ), 'elementor_data' ), $r );
check( 'list: revisions are on for this post', true === ( $r['revisions_enabled'] ?? null ), $r );
check( 'list: total and paging defaults', 3 === ( $r['total'] ?? 0 ) && 1 === ( $r['page'] ?? 0 ) && 20 === ( $r['per_page'] ?? 0 ), $r );
check( 'list: only IDs are queried, so the content and Elementor data of every revision are not loaded', 'ids' === ( $w['revision_query']['fields'] ?? '' ), $w['revision_query'] );
$p2 = call( 'revision-list', array( 'post_id' => 1, 'per_page' => 2, 'page' => 2 ) );
check( 'list: the second page', array( 11 ) === array_column( v01_items( $p2 ), 'id' ) && 3 === ( $p2['total'] ?? 0 ), $p2 );
check( 'list: a page past the end is empty', array() === ( call( 'revision-list', array( 'post_id' => 1, 'page' => 9 ) )['items'] ?? null ) );
check( 'list: per_page is at most 100', 'ability_invalid_input' === code( call( 'revision-list', array( 'post_id' => 1, 'per_page' => 101 ) ) ) );
$item = v01_items( $r )[0] ?? array(); ksort( $item );
check( 'list: item fields', array( 'author_id', 'autosave', 'date_gmt', 'elementor_data', 'id', 'title' ) === array_keys( $item ), $item );

$r = call( 'revision-diff', array( 'post_id' => 1, 'from_revision_id' => 11, 'to_revision_id' => 12 ) );
$f = v01_fields( $r );
check( 'diff: the changed title is shown', true === ( $f['title']['changed'] ?? null ) && array( '-Old title', '+New title' ) === ( $f['title']['lines'] ?? null ), $r );
check( 'diff: the changed content is shown with context', true === ( $f['content']['changed'] ?? null ) && array( ' Intro', '-Body one', '+Body two', ' End' ) === ( $f['content']['lines'] ?? null ), $r );
check( 'diff: an unchanged field has no lines', false === ( $f['excerpt']['changed'] ?? null ) && array() === ( $f['excerpt']['lines'] ?? null ), $r );
check( 'diff: a short diff is not cut', false === ( $f['content']['truncated'] ?? null ) && 4 === ( $f['content']['total_lines'] ?? null ), $r );
check( 'diff: Elementor data is compared when either side has it', array( '-{', '-    "a": 1', '-}' ) === ( $f['elementor_data']['lines'] ?? null ) && array( 'title', 'excerpt', 'content', 'elementor_data' ) === array_keys( $f ), $f );
check( 'diff: the revisions are named, and neither is an autosave', 11 === ( $r['from_revision_id'] ?? 0 ) && 12 === ( $r['to_revision_id'] ?? 0 ) && false === ( $r['from_autosave'] ?? true ) && false === ( $r['to_autosave'] ?? true ), $r );

/* Without to_revision_id the second side is the current version of the item. */
$r = call( 'revision-diff', array( 'post_id' => 1, 'from_revision_id' => 12 ) );
$f = v01_fields( $r );
check( 'diff against the current version: title and fields', array( 'title', 'excerpt', 'content' ) === array_keys( $f ) && array( '-New title', '+Hello' ) === ( $f['title']['lines'] ?? null ), $r );
check( 'diff against the current version: to_revision_id is null and not an autosave', is_array( $r ) && array_key_exists( 'to_revision_id', $r ) && null === $r['to_revision_id'] && false === ( $r['to_autosave'] ?? true ), $r );

/* Autosaves are labelled in a diff as well. */
$r = call( 'revision-diff', array( 'post_id' => 1, 'from_revision_id' => 13, 'to_revision_id' => 12 ) );
check( 'diff labels an autosave on either side', true === ( $r['from_autosave'] ?? null ) && false === ( $r['to_autosave'] ?? null ), $r );
check( 'diff: a line removed from an autosave is marked', array( ' Body two', ' End', '-More' ) === ( v01_fields( $r )['content']['lines'] ?? null ), $r );
$r = call( 'revision-diff', array( 'post_id' => 1, 'from_revision_id' => 11, 'to_revision_id' => 11 ) );
check( 'the same revision on both sides changes nothing', array( false, false, false, false ) === array_column( $r['fields'] ?? array(), 'changed' ), $r );

/* Two separate changes: two lines of context, and @@ for the gap between them. */
$r = call( 'revision-diff', array( 'post_id' => 8, 'from_revision_id' => 81, 'to_revision_id' => 82 ) );
check( 'diff: context lines and a @@ gap between separate changes', array( ' L1', '-L2', '+X2', ' L3', ' L4', '@@', ' L17', ' L18', '-L19', '+X19', ' L20' ) === ( v01_fields( $r )['content']['lines'] ?? null ) && 11 === ( v01_fields( $r )['content']['total_lines'] ?? null ), $r );

/* A diff of more than 200 lines is cut and says so. */
$r = call( 'revision-diff', array( 'post_id' => 7, 'from_revision_id' => 61 ) );
$c = v01_fields( $r )['content'] ?? array();
check( 'diff: more than 200 lines is cut to 200, and truncated is true', 200 === count( $c['lines'] ?? array() ) && true === ( $c['truncated'] ?? null ) && 600 === ( $c['total_lines'] ?? null ), $c );
check( 'diff: the cut keeps the first 200 lines', '-old 1' === ( $c['lines'][0] ?? null ) && '-old 200' === ( $c['lines'][199] ?? null ), $c );

/* The cell limit: 500 x 500 changed lines are still compared line by line, one more line is shown as all removed, then all added. */
foreach ( array( 500 => true, 501 => false ) as $lines => $compared ) {
	// Every line changes except the third, so a line-by-line comparison shows it as context.
	$old = explode( "\n", v01_lines( 'old ', 1, $lines ) ); $new = explode( "\n", v01_lines( 'new ', 1, $lines ) ); $old[2] = $new[2] = 'same';
	v01_revision( 91, 8, '2026-01-12 10:00:00', 'Gaps', "Top\n" . implode( "\n", $old ) . "\nBottom" );
	v01_revision( 92, 8, '2026-01-13 10:00:00', 'Gaps', "Top\n" . implode( "\n", $new ) . "\nBottom" );
	$c = v01_fields( call( 'revision-diff', array( 'post_id' => 8, 'from_revision_id' => 91, 'to_revision_id' => 92 ) ) )['content'] ?? array();
	$l = $c['lines'] ?? array();
	check( "cell limit, $lines changed lines: " . ( $compared ? 'compared line by line' : 'all removed, then all added' ), $compared === in_array( ' same', $l, true ) && ! $compared === in_array( '-same', $l, true ), array_slice( $l, 0, 8 ) );
	check( "cell limit, $lines changed lines: the common start and end stay context, the count is exact, the cut is reported", ' Top' === ( $l[0] ?? '' ) && 200 === count( $l ) && true === ( $c['truncated'] ?? null ) && 2 * $lines + ( $compared ? 1 : 2 ) === ( $c['total_lines'] ?? 0 ), $c['total_lines'] ?? null );
}
/* The fallback with few enough lines to see both parts: 1 old line against 250001 new lines is above the limit. */
v01_revision( 91, 8, '2026-01-12 10:00:00', 'Gaps', "Top\nold\nBottom" );
v01_revision( 92, 8, '2026-01-13 10:00:00', 'Gaps', "Top\n" . str_repeat( "n\n", 250001 ) . 'Bottom' );
$c = v01_fields( call( 'revision-diff', array( 'post_id' => 8, 'from_revision_id' => 91, 'to_revision_id' => 92 ) ) )['content'] ?? array();
check( 'cell limit: removed lines come first, then the added ones', array( ' Top', '-old', '+n', '+n' ) === array_slice( $c['lines'] ?? array(), 0, 4 ) && 250004 === ( $c['total_lines'] ?? 0 ), array_slice( $c['lines'] ?? array(), 0, 4 ) );

/* Revisions off: the list is empty, and a stored revision cannot be compared. */
$r = call( 'revision-list', array( 'post_id' => 30 ) );
check( 'revisions off: the list is empty and revisions_enabled is false', array() === ( $r['items'] ?? null ) && false === ( $r['revisions_enabled'] ?? null ), $r );
check( 'revisions off: a stored revision cannot be compared', 'wpcmcp_revision_not_found' === code( call( 'revision-diff', array( 'post_id' => 30, 'from_revision_id' => 31 ) ) ) );

/* Revision of another item: refused. */
check( 'a revision of another item is refused', 'wpcmcp_revision_not_found' === code( call( 'revision-diff', array( 'post_id' => 1, 'from_revision_id' => 21 ) ) ) );
check( 'a revision of another item is refused as the second side', 'wpcmcp_revision_not_found' === code( call( 'revision-diff', array( 'post_id' => 1, 'from_revision_id' => 11, 'to_revision_id' => 21 ) ) ) );
check( 'a revision is refused for an item it does not belong to', 'wpcmcp_revision_not_found' === code( call( 'revision-diff', array( 'post_id' => 2, 'from_revision_id' => 11 ) ) ) );
check( 'a missing revision and an attachment look the same', 'wpcmcp_revision_not_found' === code( call( 'revision-diff', array( 'post_id' => 1, 'from_revision_id' => 999 ) ) ) && 'wpcmcp_revision_not_found' === code( call( 'revision-diff', array( 'post_id' => 1, 'from_revision_id' => 40 ) ) ) );

/* Permissions and unknown items. */
$w['denied'] = array( 'edit_post:1' );
check( 'edit_post on the item is required for the list', 'wpcmcp_forbidden' === code( call( 'revision-list', array( 'post_id' => 1 ) ) ) );
check( 'edit_post on the item is required for the diff', 'wpcmcp_forbidden' === code( call( 'revision-diff', array( 'post_id' => 1, 'from_revision_id' => 11, 'to_revision_id' => 12 ) ) ) );
$w['denied'] = array( 'edit_posts' );
check( 'edit_posts is required', 'ability_invalid_permissions' === code( call( 'revision-list', array( 'post_id' => 1 ) ) ) && 'ability_invalid_permissions' === code( call( 'revision-diff', array( 'post_id' => 1, 'from_revision_id' => 11 ) ) ) );
$w['denied'] = array();
foreach ( array( 999, 6, 11 ) as $id ) { check( "item $id looks missing", 'wpcmcp_content_not_found' === code( call( 'revision-list', array( 'post_id' => $id ) ) ) ); }
check( 'post_id must be a positive integer', 'ability_invalid_input' === code( call( 'revision-list', array( 'post_id' => 0 ) ) ) );
check( 'from_revision_id is required', 'ability_invalid_input' === code( call( 'revision-diff', array( 'post_id' => 1 ) ) ) );

/* Password-protected item: the password is never in any output. */
$all = json_encode( array( call( 'revision-list', array( 'post_id' => 5 ) ), call( 'revision-diff', array( 'post_id' => 5, 'from_revision_id' => 51 ) ), call( 'revision-diff', array( 'post_id' => 5, 'from_revision_id' => 51, 'to_revision_id' => 52 ) ) ) );
check( 'password-protected item: no password in the output', false === strpos( $all, 'hunter2' ) && false === strpos( $all, 'post_password' ) && false !== strpos( $all, 'Secret body' ), $all );
finish();
