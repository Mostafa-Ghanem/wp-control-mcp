<?php
/** A01: audit-list and checkpoint-list. Task: docs/tasks/A01.md. Cases 1-5 are the "Test cases" list of that task. */
require __DIR__ . '/../lib/harness.php';
load_module( 'audit-read' ); manifest_check( 'audit-read' );
/* The real checkpoint writers, so the reader is tested against the layouts they really produce. */
need( 'includes/class-wpcmcp-content-checkpoint.php' ); need( 'includes/class-wpcmcp-code-checkpoint.php' );
need( 'includes/class-wpcmcp-elementor-checkpoint.php' ); need( 'includes/class-wpcmcp-redirect-support.php' ); need( 'includes/class-wpcmcp-seo-abilities.php' );

$GLOBALS['cache_deleted'] = array();
if ( ! function_exists( 'wp_cache_delete' ) ) { function wp_cache_delete( $key, $group = '' ) { $GLOBALS['cache_deleted'][] = "$group:$key"; return true; } }
function items( $r ) { return is_array( $r ) && isset( $r['items'] ) ? $r['items'] : array(); }
function field( $r, $key ) { return is_array( $r ) && array_key_exists( $key, $r ) ? $r[ $key ] : null; }
function column( $rows, $key ) { return array_map( static function ( $row ) use ( $key ) { return $row[ $key ]; }, $rows ); }
function row_for( $rows, $key, $value ) { foreach ( $rows as $row ) { if ( $value === $row[ $key ] ) { return $row; } } return null; }
function sorted_keys( $row ) { $keys = array_keys( $row ); sort( $keys ); return $keys; }
/* An audit entry written by the real writer, the way the guard writes it. */
function write_audit( $ability, $status, $resource_type = 'page', $resource_id = '12', $checkpoint = 0, $error = '' ) {
	return WPCMCP_Audit::log( $ability, 'update', $resource_type, $resource_id, array( 'v' => 1 ), array( 'v' => 2 ), $status, $error, $checkpoint );
}
/* An audit row written by hand, to choose its timestamp. Returns the post ID. */
function raw_audit( $fields ) {
	$entry = $fields + array( 'id' => wp_generate_uuid4(), 'timestamp' => '2026-03-01T10:00:00+00:00', 'actor_user_id' => 7, 'ability_name' => 'menu-item-save', 'operation_type' => 'update', 'resource_type' => 'menu', 'resource_id' => '3', 'before_hash' => '', 'after_hash' => '', 'status' => 'success', 'error' => '', 'checkpoint_id' => 0 );
	return wp_insert_post( array( 'post_type' => WPCMCP_Audit::POST_TYPE, 'post_status' => 'private', 'post_title' => 'TEST', 'post_content' => wp_json_encode( $entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) ) );
}
/* A raw post with exact content and status, for broken or unexpected rows. Returns the post ID. */
function raw_post( $type, $status, $content = '' ) { return wp_insert_post( array( 'post_type' => $type, 'post_status' => $status, 'post_title' => 'TEST', 'post_content' => $content ) ); }

/* Case 1: filter by status failed. */
wps_reset();
$e1 = write_audit( 'menu-item-save', 'success', 'menu', '3' );
$e2 = write_audit( 'menu-item-save', 'failed', 'menu', '3', 0, 'wpcmcp_write_failed' );
$e3 = write_audit( 'page-update', 'rolled_back', 'page', '12', 55, 'wpcmcp_verification_failed' );
$e4 = write_audit( 'page-update', 'failed', 'page', '12', 55, 'wpcmcp_write_failed' );
$e5 = write_audit( 'wordpress-trash-page', 'success', 'page', '13', 56 );
$failed = call( 'audit-list', array( 'status' => 'failed' ) );
check( 'filter by status failed returns only the failed entries, newest first', array( $e4, $e2 ) === column( items( $failed ), 'request_id' ) && array( 'failed', 'failed' ) === column( items( $failed ), 'status' ), $failed );
$all = call( 'audit-list' );
check( 'without a filter the entries are newest first', array( $e5, $e4, $e3, $e2, $e1 ) === column( items( $all ), 'request_id' ), $all );
$third = row_for( items( $all ), 'request_id', $e3 );
check( 'fields come from the stored entry', is_array( $third ) && 'page-update' === $third['ability_name'] && 'rolled_back' === $third['status'] && 55 === $third['checkpoint_id'] && 'wpcmcp_verification_failed' === $third['error'] && 7 === $third['actor_user_id'] && false === $third['corrupt'] && is_string( $third['timestamp'] ), $third );
$first = row_for( items( $all ), 'request_id', $e1 );
check( 'an entry without a checkpoint has checkpoint_id null', is_array( $first ) && null === $first['checkpoint_id'], $first );

/* Case 2: an entry with invalid JSON is returned with corrupt true. */
wps_reset();
$good = write_audit( 'menu-item-save', 'success', 'menu', '3' );
$broken = raw_post( WPCMCP_Audit::POST_TYPE, 'private', '{"id": "broken", "status": ' );
$not_object = raw_post( WPCMCP_Audit::POST_TYPE, 'private', '[1, 2]' );
$partial = raw_post( WPCMCP_Audit::POST_TYPE, 'private', '{"note": "written by hand"}' );
$all = call( 'audit-list' );
$bad = row_for( items( $all ), 'post_id', $broken );
check( 'an entry with invalid JSON is returned with corrupt true', is_array( $bad ) && true === $bad['corrupt'] && null === $bad['request_id'] && null === $bad['status'] && is_string( $bad['timestamp'] ), $all );
$bad_list = row_for( items( $all ), 'post_id', $not_object );
check( 'JSON that is not an object is corrupt as well', is_array( $bad_list ) && true === $bad_list['corrupt'], $all );
$partial_row = row_for( items( $all ), 'post_id', $partial );
check( 'an object without the fields every writer sets is corrupt too', is_array( $partial_row ) && true === $partial_row['corrupt'] && null === $partial_row['status'], $all );
$good_row = row_for( items( $all ), 'request_id', $good );
check( 'valid entries stay listed, newest first, not corrupt', is_array( $good_row ) && false === $good_row['corrupt'] && array( $partial, $not_object, $broken, field( $good_row, 'post_id' ) ) === column( items( $all ), 'post_id' ), $all );
$failed = call( 'audit-list', array( 'status' => 'failed' ) );
$bad_failed = row_for( items( $failed ), 'post_id', $broken );
check( 'a broken entry is not hidden by a filter and stays flagged', is_array( $bad_failed ) && true === $bad_failed['corrupt'], $failed );

/* Case 3: checkpoint contents never appear in the output. Every writer stores a marker; no marker may come back. */
wps_reset();
$state_id = WPCMCP_State_Checkpoint::create( 'page', '12', 'wordpress-update-page', array( 'title' => 'STATE-SECRET-7f3a' ) );
$content_id = WPCMCP_Content_Checkpoint::create( 'page', 12, 'wordpress-update-page', array( 'status' => 'publish', 'modified_gmt' => 'CONTENT-SECRET-9b1c' ) );
$code_id = WPCMCP_Code_Checkpoint::create( 'plugin', 'demo/demo.php', '<?php echo "CODE-SECRET-44de";' );
$elementor_id = WPCMCP_Elementor_Checkpoint::create( new WP_Post( array( 'ID' => 12, 'post_modified_gmt' => '2026-01-01 00:00:00' ) ), array( array( 'id' => 'w1', 'settings' => array( 'text' => 'ELEMENTOR-SECRET-2e8d' ) ) ), 'elementor-update-widget' );
$seo = new ReflectionMethod( 'WPCMCP_SEO_Abilities', 'create_checkpoint' ); $seo->setAccessible( true );
$seo_id = $seo->invoke( null, new WP_Post( array( 'ID' => 12 ) ), 'yoast', array( 'title' => 'SEO-SECRET-6a0f' ) );
$redirect_id = WPCMCP_Redirect_Support::create_checkpoint( 'hash-1', 3, array( 'url' => '/REDIRECT-SECRET-b4c2', 'action_data' => array( 'url' => '/target-page' ) ) );
$r = call( 'checkpoint-list' );
$json = json_encode( $r );
check( 'every checkpoint is listed, newest first', array( $redirect_id, $seo_id, $elementor_id, $code_id, $content_id, $state_id ) === column( items( $r ), 'checkpoint_id' ), $r );
check( 'no checkpoint content or code appears in the output', is_string( $json ) && false === strpos( $json, 'SECRET' ) && false === strpos( $json, base64_encode( '<?php echo "CODE-SECRET-44de";' ) ) && false === strpos( $json, 'target-page' ), $json );
$want = array(
	'wpcmcp_state_cp'   => array( 'page', '12', 'wordpress-update-page' ),
	'wpcmcp_content_cp' => array( 'page', '12', 'wordpress-update-page' ),
	'wpcmcp_code_cp'    => array( 'plugin', 'demo/demo.php', null ),
	'wpcmcp_checkpoint' => array( 'page', '12', 'elementor-update-widget' ),
	'wpcmcp_seo_ckpt'   => array( 'page', '12', null ),
	'wpcmcp_redir_cp'   => array( 'redirect', null, 'redirect-create' ),
);
$metadata_keys = array( 'ability_name', 'checkpoint_id', 'corrupt', 'created_at', 'resource_id', 'resource_type', 'restorable', 'restore_resource_type', 'type' );
foreach ( $want as $type => $fields ) {
	$row = row_for( items( $r ), 'type', $type );
	check( "$type shows its metadata and nothing else", is_array( $row ) && $fields === array( $row['resource_type'], $row['resource_id'], $row['ability_name'] ) && false === $row['corrupt'] && $metadata_keys === sorted_keys( $row ) && 1 === preg_match( '/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\+00:00\z/', (string) field( $row, 'created_at' ) ), $row );
}

/* Case 4: paging limits. */
wps_reset();
$ids = array();
for ( $n = 1; $n <= 5; $n++ ) { $ids[] = write_audit( 'menu-item-save', 'success', 'menu', (string) $n ); }
$newest = array_reverse( $ids );
$p1 = call( 'audit-list', array( 'per_page' => 2 ) );
check( 'per_page caps the page and has_more says that more follow', array_slice( $newest, 0, 2 ) === column( items( $p1 ), 'request_id' ) && true === field( $p1, 'has_more' ) && 1 === field( $p1, 'page' ) && 2 === field( $p1, 'per_page' ), $p1 );
$p2 = call( 'audit-list', array( 'per_page' => 2, 'page' => 2 ) );
check( 'page 2 continues after page 1', array_slice( $newest, 2, 2 ) === column( items( $p2 ), 'request_id' ) && true === field( $p2, 'has_more' ), $p2 );
$p3 = call( 'audit-list', array( 'per_page' => 2, 'page' => 3 ) );
check( 'the last page holds the rest and has_more is false', array_slice( $newest, 4 ) === column( items( $p3 ), 'request_id' ) && false === field( $p3, 'has_more' ), $p3 );
$p4 = call( 'audit-list', array( 'per_page' => 2, 'page' => 4 ) );
check( 'a page past the end is empty', array() === items( $p4 ) && false === field( $p4, 'has_more' ), $p4 );
$def = call( 'audit-list' );
check( 'the default page size is 20', 20 === field( $def, 'per_page' ) && 5 === count( items( $def ) ) && false === field( $def, 'has_more' ), $def );
foreach ( array( array( 'per_page' => 101 ), array( 'per_page' => 0 ), array( 'page' => 0 ) ) as $bad_input ) {
	check( 'audit-list refuses ' . json_encode( $bad_input ), 'ability_invalid_input' === code( call( 'audit-list', $bad_input ) ) );
}
wps_reset();
for ( $n = 1; $n <= 3; $n++ ) { WPCMCP_State_Checkpoint::create( 'page', (string) $n, 'wordpress-update-page', array( 'n' => $n ) ); }
$c1 = call( 'checkpoint-list', array( 'per_page' => 2 ) );
check( 'checkpoint-list pages the same way: first page full, more to come', 2 === count( items( $c1 ) ) && true === field( $c1, 'has_more' ), $c1 );
$c2 = call( 'checkpoint-list', array( 'per_page' => 2, 'page' => 2 ) );
check( 'checkpoint-list last page holds the rest', 1 === count( items( $c2 ) ) && false === field( $c2, 'has_more' ), $c2 );
check( 'checkpoint-list refuses per_page 101', 'ability_invalid_input' === code( call( 'checkpoint-list', array( 'per_page' => 101 ) ) ) );

/* Case 5: without the capability, both abilities are refused. */
wps_reset();
write_audit( 'menu-item-save', 'success', 'menu', '3' );
$GLOBALS['wps']['denied'] = array( 'wpcmcp_view_audit' );
check( 'audit-list is refused without wpcmcp_view_audit', 'ability_invalid_permissions' === code( call( 'audit-list' ) ) );
check( 'checkpoint-list is refused without wpcmcp_view_audit', 'ability_invalid_permissions' === code( call( 'checkpoint-list' ) ) );
check( 'the service role receives only wpcmcp_view_audit', array( 'wpcmcp_view_audit' ) === WPCMCP_Module_Registry::service_caps(), WPCMCP_Module_Registry::service_caps() );
$GLOBALS['wps']['denied'] = array();

/* Filters on audit-list: ability, resource and a UTC date range that includes both ends. */
wps_reset();
$d1 = raw_audit( array( 'timestamp' => '2026-02-28T23:59:59+00:00', 'ability_name' => 'menu-item-save', 'resource_type' => 'menu', 'resource_id' => '3' ) );
$d2 = raw_audit( array( 'timestamp' => '2026-03-01T00:00:00+00:00', 'ability_name' => 'page-update', 'resource_type' => 'page', 'resource_id' => '12' ) );
$d3 = raw_audit( array( 'timestamp' => '2026-03-15T18:00:00+00:00', 'ability_name' => 'page-update', 'resource_type' => 'page', 'resource_id' => '13' ) );
$d4 = raw_audit( array( 'timestamp' => '2026-04-01T00:00:00+00:00', 'ability_name' => 'page-update', 'resource_type' => 'page', 'resource_id' => '12' ) );
$ids_of = static function ( $input ) { return column( items( call( 'audit-list', $input ) ), 'post_id' ); };
check( 'ability filter', array( $d4, $d3, $d2 ) === $ids_of( array( 'ability' => 'page-update' ) ) );
check( 'resource filter needs both the type and the id to match', array( $d4, $d2 ) === $ids_of( array( 'resource_type' => 'page', 'resource_id' => '12' ) ) );
check( 'date range includes both ends and the whole of each UTC day', array( $d3, $d2 ) === $ids_of( array( 'date_from' => '2026-03-01', 'date_to' => '2026-03-15' ) ) );
check( 'date_to alone', array( $d2, $d1 ) === $ids_of( array( 'date_to' => '2026-03-01' ) ) );
check( 'filters combine', array( $d4, $d2 ) === $ids_of( array( 'ability' => 'page-update', 'resource_id' => '12' ) ) );
check( 'an impossible date is refused', 'wpcmcp_audit_date_invalid' === code( call( 'audit-list', array( 'date_from' => '2026-13-01' ) ) ) );
check( 'a date that does not exist is refused', 'wpcmcp_audit_date_invalid' === code( call( 'audit-list', array( 'date_from' => '2026-02-30' ) ) ) );
check( 'date_from after date_to is refused', 'wpcmcp_audit_date_range' === code( call( 'audit-list', array( 'date_from' => '2026-04-01', 'date_to' => '2026-03-01' ) ) ) );

/* checkpoint-list: type and resource filters, broken metadata, and only private posts. */
wps_reset();
WPCMCP_State_Checkpoint::create( 'page', '12', 'wordpress-update-page', array( 'a' => 1 ) );
WPCMCP_State_Checkpoint::create( 'page', '13', 'wordpress-update-page', array( 'a' => 2 ) );
WPCMCP_Code_Checkpoint::create( 'plugin', 'demo/demo.php', 'code' );
$bad_state = raw_post( 'wpcmcp_state_cp', 'private' ); update_post_meta( $bad_state, '_wpcmcp_state', '{"resource_type":' );
$bad_code = raw_post( 'wpcmcp_code_cp', 'private' );
$partial_state = raw_post( 'wpcmcp_state_cp', 'private' ); update_post_meta( $partial_state, '_wpcmcp_state', '{"created_at":"2026-01-01T00:00:00+00:00","state":{"a":1}}' );
$published = raw_post( 'wpcmcp_state_cp', 'publish' );
update_post_meta( $published, '_wpcmcp_state', wp_json_encode( array( 'resource_type' => 'page', 'resource_id' => '1', 'ability' => 'x', 'created_at' => '2026-01-01T00:00:00+00:00', 'state' => array( 'a' => 1 ) ) ) );
$all = call( 'checkpoint-list' );
check( 'only private checkpoint posts are listed', ! in_array( $published, column( items( $all ), 'checkpoint_id' ), true ) && 6 === count( items( $all ) ), $all );
$partial_state_row = row_for( items( $all ), 'checkpoint_id', $partial_state );
check( 'a payload without the fields its writer always sets is corrupt', is_array( $partial_state_row ) && true === $partial_state_row['corrupt'], $all );
$bad_row = row_for( items( $all ), 'checkpoint_id', $bad_state );
check( 'a checkpoint whose metadata cannot be read is flagged corrupt', is_array( $bad_row ) && true === $bad_row['corrupt'] && null === $bad_row['resource_type'] && null === $bad_row['resource_id'] && null === $bad_row['ability_name'], $all );
$bad_code_row = row_for( items( $all ), 'checkpoint_id', $bad_code );
check( 'a code checkpoint with no resource metadata is corrupt', is_array( $bad_code_row ) && true === $bad_code_row['corrupt'], $all );
$only_code = call( 'checkpoint-list', array( 'type' => 'wpcmcp_code_cp' ) );
check( 'type filter returns that type only', array( 'wpcmcp_code_cp', 'wpcmcp_code_cp' ) === column( items( $only_code ), 'type' ), $only_code );
check( 'an unknown checkpoint type is refused', 'ability_invalid_input' === code( call( 'checkpoint-list', array( 'type' => 'post' ) ) ) );

/* The resource filter on its own set, so that no broken record from the block above is in the way. */
wps_reset();
WPCMCP_State_Checkpoint::create( 'page', '12', 'wordpress-update-page', array( 'a' => 1 ) );
WPCMCP_State_Checkpoint::create( 'page', '13', 'wordpress-update-page', array( 'a' => 2 ) );
$only_13 = call( 'checkpoint-list', array( 'resource_type' => 'page', 'resource_id' => '13' ) );
$first_13 = items( $only_13 );
check( 'resource filter returns the matching checkpoint only', 1 === count( $first_13 ) && isset( $first_13[0] ) && '13' === $first_13[0]['resource_id'], $only_13 );

/* Review: stored error text. Older abilities log the WordPress message, which can hold SQL or a server path. Only codes come back. */
wps_reset();
write_audit( 'wordpress-update-page', 'failed', 'page', '12', 0, 'Could not open "/home/site/wp-content/x.php"' );
write_audit( 'page-update', 'failed', 'page', '12', 0, 'wpcmcp_write_failed' );
$r = call( 'audit-list', array( 'status' => 'failed' ) );
check( 'free error text is withheld and an error code is returned', array( 'wpcmcp_write_failed', 'wpcmcp_error_text_withheld' ) === column( items( $r ), 'error' ) && false === strpos( json_encode( $r ), 'home' ), $r );
check( 'an entry whose text holds quotes is stored as valid JSON', array( false, false ) === column( items( $r ), 'corrupt' ), $r );

/* Review: a broken row skips only the filters that cannot be checked. Its time and, for some types, its resource type are known. */
wps_reset();
$old_broken = raw_post( WPCMCP_Audit::POST_TYPE, 'private', '{' ); $GLOBALS['wps']['posts'][ $old_broken ]->post_date_gmt = '2025-01-05 10:00:00';
$new_broken = raw_post( WPCMCP_Audit::POST_TYPE, 'private', '{' ); $GLOBALS['wps']['posts'][ $new_broken ]->post_date_gmt = '2026-03-05 10:00:00';
$no_status = raw_audit( array( 'timestamp' => '2026-03-06T10:00:00+00:00', 'status' => array( 'x' ) ) ); $GLOBALS['wps']['posts'][ $no_status ]->post_date_gmt = '2026-03-06 10:00:00';
$bad_time = raw_audit( array( 'timestamp' => 'yesterday' ) ); $GLOBALS['wps']['posts'][ $bad_time ]->post_date_gmt = '2026-03-07 10:00:00';
$r = call( 'audit-list', array( 'date_from' => '2026-03-01', 'date_to' => '2026-03-31', 'status' => 'failed' ) );
check( 'a broken entry outside the date range is left out, one inside is kept', array( $bad_time, $no_status, $new_broken ) === column( items( $r ), 'post_id' ) && array( true, true, true ) === column( items( $r ), 'corrupt' ), $r );
$bad_redirect = raw_post( 'wpcmcp_redir_cp', 'private' );
$bad_page = raw_post( 'wpcmcp_checkpoint', 'private' );
$bad_plugin = raw_post( 'wpcmcp_code_cp', 'private' ); update_post_meta( $bad_plugin, '_wpcmcp_resource_type', 'plugin' );
$bad_state = raw_post( 'wpcmcp_state_cp', 'private' );
$r = call( 'checkpoint-list', array( 'resource_type' => 'page' ) );
check( 'a broken checkpoint known to be of another resource type is left out', array( $bad_state, $bad_page ) === column( items( $r ), 'checkpoint_id' ), $r );

/* Review: a checkpoint that lost its saved data cannot undo anything, so it is corrupt. Presence only; the data stays hidden. */
wps_reset();
$no_state = raw_post( 'wpcmcp_state_cp', 'private' ); update_post_meta( $no_state, '_wpcmcp_state', '{"created_at":"2026-01-01","resource_type":"page","resource_id":"12","ability":"x"}' );
$no_elements = raw_post( 'wpcmcp_checkpoint', 'private' ); update_post_meta( $no_elements, '_wpcmcp_snapshot', '{"created_at":"2026-01-01","page_id":12,"ability_name":"x"}' );
$no_hash = raw_post( 'wpcmcp_code_cp', 'private', 'eA==' ); update_post_meta( $no_hash, '_wpcmcp_resource_type', 'plugin' ); update_post_meta( $no_hash, '_wpcmcp_resource_id', 'demo/demo.php' );
$r = call( 'checkpoint-list' );
check( 'a checkpoint without its saved data is corrupt', array( true, true, true ) === column( items( $r ), 'corrupt' ), $r );

/* Review: up to 100 large snapshots must not be loaded or kept in memory together. */
wps_reset(); $GLOBALS['cache_deleted'] = array();
$id = WPCMCP_State_Checkpoint::create( 'page', '12', 'x', array( 'a' => 1 ) );
call( 'checkpoint-list' );
$q = $GLOBALS['wps']['last_query'];
check( 'payloads are read one at a time and released', isset( $q['update_post_meta_cache'] ) && false === $q['update_post_meta_cache'] && in_array( "post_meta:$id", $GLOBALS['cache_deleted'], true ), $q );

/* Review: XML-RPC serves any registered type to a user who holds its edit capabilities, and the service role holds the post ones. */
foreach ( array( 'WPCMCP_Audit', 'WPCMCP_State_Checkpoint', 'WPCMCP_Content_Checkpoint', 'WPCMCP_Code_Checkpoint', 'WPCMCP_Elementor_Checkpoint', 'WPCMCP_SEO_Abilities', 'WPCMCP_Redirect_Support' ) as $class ) {
	call_user_func( array( $class, 'register_post_type' ) );
	$type = get_post_type_object( defined( "$class::POST_TYPE" ) ? constant( "$class::POST_TYPE" ) : constant( "$class::CHECKPOINT_POST_TYPE" ) );
	check( "$class records do not use the post capabilities", $type && 'wpcmcp_record' === $type->capability_type && true === $type->map_meta_cap && false === $type->show_in_rest, $type );
}

/* Both abilities only read. */
foreach ( array( 'audit-list', 'checkpoint-list' ) as $name ) {
	$meta = wp_get_ability( WPT_PREFIX . $name )->get_meta();
	check( "$name is annotated read only", true === $meta['annotations']['readonly'] && 'read' === $meta['wpcmcp']['mode'], $meta );
}
finish();
