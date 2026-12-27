<?php
/**
 * R01: redirect-update and redirect-delete. Task: docs/tasks/R01.md
 * Redirection's REST API is faked below. The fake follows the source of Redirection 5.10.1: includes/api/route/class-redirect.php,
 * includes/redirect/class-redirect.php (create, update, get_filtered, to_json) and class-sanitize.php. Where the source and
 * https://redirection.me/developer/rest-api/ differ, the source wins.
 */
require __DIR__ . '/../lib/harness.php';
need( 'includes/class-wpcmcp-redirect-support.php' );
need( 'includes/class-wpcmcp-redirect-abilities.php' ); // redirect-list: used for the read-back and for the "same error" check.
load_module( 'redirect-manage' ); manifest_check( 'redirect-manage' );

/* Redirection's REST API, as far as the module uses it. These are not in tests/lib, so they live here. */
if ( ! function_exists( 'wp_parse_url' ) ) { function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); } }
class WP_REST_Request {
	private $method; private $route; private $query = array(); private $body = array();
	public function __construct( $method, $route ) { $this->method = strtoupper( $method ); $this->route = $route; }
	public function get_method() { return $this->method; }
	public function get_route() { return $this->route; }
	public function set_query_params( $params ) { $this->query = $params; }
	public function get_query_params() { return $this->query; }
	public function set_body_params( $params ) { $this->body = $params; }
	public function get_body_params() { return $this->body; }
	public function set_header( $name, $value ) {}
	public function set_body( $body ) {}
}
class WP_REST_Response {
	private $data; private $status;
	public function __construct( $data, $status = 200 ) { $this->data = $data; $this->status = $status; }
	public function get_data() { return $this->data; }
	public function get_status() { return $this->status; }
}
class R01_Rest_Server { public function get_routes() { return $GLOBALS['r01']['routes']; } }
function rest_get_server() { return new R01_Rest_Server(); }
function rest_do_request( $request ) { return r01_redirection( $request ); }

/* Fake state. Every write the module sends is logged in $GLOBALS['r01']['writes']. */
function r01_reset( $items = array(), $routes = true ) {
	$GLOBALS['r01'] = array(
		'items' => $items, 'next' => 1000, 'writes' => array(), 'collateral' => 0, 'bad_list' => false,
		'fail_update_once' => false, 'tamper_update_once' => false, 'fail_delete_once' => false, 'fail_status_once' => false,
		'fail_list_after_delete' => false, 'fail_next_list' => false, 'fail_create_once' => false,
		'tamper_create_once' => false, 'tamper_then_fail_restore' => false,
		'routes' => $routes ? array( '/redirection/v1/redirect' => array() ) : array(),
	);
}
/* One redirect as Redirection lists it. */
function r01_item( $id, $url, $target, $opts = array() ) {
	return array_merge(
		array(
			'id' => $id, 'url' => $url, 'title' => '', 'enabled' => true, 'match_type' => 'url', 'action_type' => 'url',
			'action_code' => 301, 'group_id' => 1, 'position' => 0, 'regex' => false,
			'match_data'  => array( 'source' => array( 'flag_regex' => false, 'flag_trailing' => true, 'flag_case' => false, 'flag_query' => 'exact' ), 'options' => array() ),
			'action_data' => array( 'url' => $target ), 'hits' => 0, 'last_access' => '-',
		),
		$opts
	);
}
/* Sanitize::sanitize_url(): tags out, a slash first, then decoded, and percent codes that are left are dropped. */
function r01_source( $url, $regex ) {
	$url = str_replace( '&amp;', '&', trim( (string) $url ) );
	if ( ! $regex && '/' !== substr( $url, 0, 1 ) ) { $url = '/' . $url; }
	return trim( preg_replace( '/%[a-f0-9]{2}/i', '', strip_tags( rawurldecode( $url ) ) ) );
}
/* Redirect::update() and the part of create() it shares, as to_json() shows the row afterwards. $row is the row before. */
function r01_stored( $row, $body ) {
	$flags = isset( $body['match_data']['source'] ) ? $body['match_data']['source'] : array();
	$regex = isset( $flags['flag_regex'] ) ? true === $flags['flag_regex'] : 1 === (int) ( $body['regex'] ?? 0 );
	$row['url']         = r01_source( $body['url'], $regex );
	$row['title']       = trim( (string) ( $body['title'] ?? '' ) );
	$row['match_type']  = $body['match_type'];
	$row['action_type'] = $body['action_type'];
	$row['action_code'] = in_array( (int) ( $body['action_code'] ?? 0 ), array( 301, 302, 303, 304, 307, 308 ), true ) ? (int) $body['action_code'] : 301;
	$row['group_id']    = (int) ( $body['group_id'] ?? 0 );
	$row['position']    = max( 0, (int) ( $body['position'] ?? 0 ) );
	$row['regex']       = $regex;
	$row['match_data']  = array(
		'source' => array(
			'flag_query'    => $regex ? 'exact' : ( $flags['flag_query'] ?? 'exact' ),
			'flag_case'     => $flags['flag_case'] ?? true, // The defaults of a new install ignore case and trailing slashes.
			'flag_trailing' => $flags['flag_trailing'] ?? true,
			'flag_regex'    => $regex,
		),
	);
	$options = (array) ( $body['match_data']['options'] ?? array() );
	if ( true === ( $options['log_exclude'] ?? false ) ) { $row['match_data']['options'] = array( 'log_exclude' => true ); }
	$row['action_data'] = array( 'url' => '' === (string) ( $body['action_data']['url'] ?? '' ) ? '/' : trim( $body['action_data']['url'] ) );
	if ( isset( $body['hits'] ) ) { $row['hits'] = (int) $body['hits']; }
	return $row; // "enabled" is untouched: update() never writes the status column.
}
/* Redirect::create(): sets the status, and turns position 0 into the number of rules in the group. */
function r01_created( $id, $body ) {
	$row = r01_stored( array( 'id' => $id, 'hits' => 0, 'last_access' => '-' ), $body );
	$row['enabled'] = ! ( 'disabled' === ( $body['status'] ?? '' ) || in_array( $body['enabled'] ?? null, array( 'disabled', false ), true ) );
	if ( ! isset( $body['position'] ) || 0 === $body['position'] ) {
		$row['position'] = count( array_filter( $GLOBALS['r01']['items'], static function ( $raw ) use ( $row ) { return (int) $raw['group_id'] === $row['group_id']; } ) );
	}
	return $row;
}
/* Redirect::get_filtered(): newest ID first, 5 to 200 per page, pages from 0. */
function r01_list_response( $page = 0, $per = 25 ) {
	$items = $GLOBALS['r01']['items'];
	usort( $items, static function ( $a, $b ) { return $b['id'] <=> $a['id']; } );
	$per = max( 5, min( 200, (int) $per ) );
	return new WP_REST_Response( array( 'items' => array_slice( $items, max( 0, (int) $page ) * $per, $per ), 'total' => count( $items ) ), 200 );
}
function r01_redirection( WP_REST_Request $req ) {
	$route = $req->get_route(); $method = $req->get_method(); $body = $req->get_body_params();
	if ( 'GET' === $method && '/redirection/v1/redirect' === $route ) {
		if ( $GLOBALS['r01']['bad_list'] ) { return new WP_REST_Response( array( 'code' => 'unexpected', 'message' => 'no list' ), 200 ); }
		if ( $GLOBALS['r01']['fail_next_list'] ) { $GLOBALS['r01']['fail_next_list'] = false; return new WP_REST_Response( array( 'code' => 'db_down', 'message' => 'Simulated failure' ), 500 ); }
		$q = $req->get_query_params();
		return r01_list_response( $q['page'] ?? 0, $q['per_page'] ?? 25 );
	}
	$GLOBALS['r01']['writes'][] = array( $method, $route, $body );
	if ( 'POST' === $method && '/redirection/v1/redirect' === $route ) {
		if ( $GLOBALS['r01']['fail_create_once'] ) {
			$GLOBALS['r01']['fail_create_once'] = false;
			return new WP_REST_Response( array( 'code' => 'redirection_fail', 'message' => 'Simulated failure' ), 500 ); // Nothing is created.
		}
		$stored = r01_created( ++$GLOBALS['r01']['next'], $body );
		if ( $GLOBALS['r01']['tamper_create_once'] ) {
			$GLOBALS['r01']['tamper_create_once'] = false;
			$stored['action_data'] = array( 'url' => '/tampered' ); // Created differently from what was sent.
		}
		$GLOBALS['r01']['items'][] = $stored;
		return r01_list_response();
	}
	if ( 'POST' === $method && preg_match( '#^/redirection/v1/redirect/(\d+)$#', $route, $m ) ) {
		$id = (int) $m[1];
		foreach ( $GLOBALS['r01']['items'] as $i => $raw ) {
			if ( (int) $raw['id'] !== $id ) { continue; }
			if ( $GLOBALS['r01']['fail_update_once'] ) {
				$GLOBALS['r01']['fail_update_once'] = false;
				return new WP_REST_Response( array( 'code' => 'redirection_fail', 'message' => 'Simulated failure' ), 500 );
			}
			$stored = r01_stored( $raw, $body );
			if ( $GLOBALS['r01']['tamper_update_once'] ) {
				$GLOBALS['r01']['tamper_update_once'] = false;
				$stored['action_data'] = array( 'url' => '/hijacked' ); // Stored differently from what was sent.
				if ( $GLOBALS['r01']['tamper_then_fail_restore'] ) {
					$GLOBALS['r01']['fail_update_once'] = true; // The rollback request that follows fails too.
				}
			}
			$GLOBALS['r01']['items'][ $i ] = $stored;
			return new WP_REST_Response( array( 'item' => $stored ), 200 );
		}
		return new WP_REST_Response( array( 'code' => 'redirect_update_failed', 'message' => 'Invalid redirect details' ), 400 );
	}
	if ( 'POST' === $method && preg_match( '#^/redirection/v1/bulk/redirect/(enable|disable)$#', $route, $m ) ) {
		if ( $GLOBALS['r01']['fail_status_once'] ) {
			$GLOBALS['r01']['fail_status_once'] = false;
			return new WP_REST_Response( array( 'code' => 'redirect_bulk_failed', 'message' => 'Invalid redirect' ), 400 );
		}
		foreach ( $GLOBALS['r01']['items'] as $i => $raw ) {
			if ( in_array( (int) $raw['id'], array_map( 'intval', $body['items'] ), true ) ) { $GLOBALS['r01']['items'][ $i ]['enabled'] = 'enable' === $m[1]; }
		}
		return r01_list_response();
	}
	if ( 'POST' === $method && '/redirection/v1/bulk/redirect/delete' === $route ) {
		if ( $GLOBALS['r01']['fail_delete_once'] ) {
			$GLOBALS['r01']['fail_delete_once'] = false;
			if ( $GLOBALS['r01']['fail_list_after_delete'] ) {
				$GLOBALS['r01']['fail_list_after_delete'] = false;
				$GLOBALS['r01']['fail_next_list'] = true; // The delete failed, and the read that the restore makes next fails too.
			}
			return new WP_REST_Response( array( 'code' => 'redirection_fail', 'message' => 'Simulated failure' ), 500 ); // Nothing is removed.
		}
		$drop = array_map( 'intval', isset( $body['items'] ) ? $body['items'] : array() );
		if ( $GLOBALS['r01']['collateral'] ) { $drop[] = $GLOBALS['r01']['collateral']; }
		$GLOBALS['r01']['items'] = array_values( array_filter( $GLOBALS['r01']['items'], static function ( $raw ) use ( $drop ) { return ! in_array( (int) $raw['id'], $drop, true ); } ) );
		if ( $GLOBALS['r01']['fail_list_after_delete'] ) {
			$GLOBALS['r01']['fail_list_after_delete'] = false;
			$GLOBALS['r01']['fail_next_list'] = true; // The rule is gone, but the read that would confirm it fails.
		}
		return r01_list_response();
	}
	return new WP_REST_Response( array( 'code' => 'unsupported', 'message' => 'Unsupported' ), 405 );
}

/* Helpers. */
function r01_routes_written() { return array_column( $GLOBALS['r01']['writes'], 1 ); }
function r01_row( $id ) { $all = WPCMCP_Redirect_Abilities::list_redirects( array( 'per_page' => 200 ) ); foreach ( $all['items'] as $row ) { if ( $row['id'] === $id ) { return $row; } } return null; }
function r01_hash( $name, $input ) { $r = call( $name, $input + array( 'dry_run' => true ) ); return is_array( $r ) && isset( $r['state_hash'] ) ? $r['state_hash'] : ''; }
/* The documented flow: a dry run for the hash, then the confirmed call with it. */
function r01_confirm( $name, $input ) {
	$dry = call( $name, $input + array( 'dry_run' => true ) );
	if ( is_wp_error( $dry ) ) { return $dry; }
	return call( $name, $input + array( 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) );
}

/* 1. Registration: write abilities behind manage_options, delete marked destructive, no service capability. */
r01_reset();
$defs = WPCMCP_Module_Registry::definitions();
$upd  = isset( $defs[ WPT_PREFIX . 'redirect-update' ] ) ? $defs[ WPT_PREFIX . 'redirect-update' ] : array();
$del  = isset( $defs[ WPT_PREFIX . 'redirect-delete' ] ) ? $defs[ WPT_PREFIX . 'redirect-delete' ] : array();
check( 'both are write abilities behind manage_options, and delete is marked destructive', 'write' === ( $upd['mode'] ?? '' ) && 'manage_options' === ( $upd['capability'] ?? '' ) && 'write' === ( $del['mode'] ?? '' ) && 'manage_options' === ( $del['capability'] ?? '' ) && true === ( $del['destructive'] ?? false ), array( $upd, $del ) );
check( 'no service role capability is granted for them', array() === WPCMCP_Module_Registry::service_caps(), WPCMCP_Module_Registry::service_caps() );

/* 2. Redirection inactive: the same error as redirect-list, and nothing is sent. */
r01_reset( array( r01_item( 10, '/a', '/x' ) ), false );
$legacy  = WPCMCP_Redirect_Abilities::list_redirects();
$upd_off = call( 'redirect-update', array( 'id' => 10, 'target' => '/y', 'dry_run' => true ) );
$del_off = call( 'redirect-delete', array( 'id' => 10, 'dry_run' => true ) );
check( 'Redirection inactive gives the same error as redirect-list', is_wp_error( $legacy ) && 'wpcmcp_redirection_unavailable' === code( $legacy ) && code( $legacy ) === code( $upd_off ) && code( $legacy ) === code( $del_off ) && 503 === err( $upd_off, 'status' ) && 503 === err( $del_off, 'status' ), array( code( $legacy ), code( $upd_off ), code( $del_off ) ) );
check( 'nothing is sent to Redirection while it is inactive', array() === $GLOBALS['r01']['writes'] );

/* 3. Unknown ID: 404 for both, as a dry run and as a confirmed call. */
r01_reset( array( r01_item( 10, '/a', '/x' ) ) );
foreach ( array( 'redirect-update' => array( 'target' => '/y' ), 'redirect-delete' => array() ) as $name => $extra ) {
	$dry  = call( $name, array( 'id' => 99, 'dry_run' => true ) + $extra );
	$live = call( $name, array( 'id' => 99, 'confirm' => true, 'expected_state_hash' => str_repeat( '0', 64 ) ) + $extra );
	check( "$name: an unknown ID is a 404", 'wpcmcp_redirect_not_found' === code( $dry ) && 404 === err( $dry, 'status' ) && 'wpcmcp_redirect_not_found' === code( $live ) && 404 === err( $live, 'status' ), array( code( $dry ), code( $live ) ) );
}

/* 4. Input and guard checks: refused before anything is written. */
r01_reset( array( r01_item( 10, '/a', '/x' ) ) );
check( 'update needs at least one field to change', 'wpcmcp_redirect_no_changes' === code( call( 'redirect-update', array( 'id' => 10, 'dry_run' => true ) ) ) );
check( 'a field outside the list is refused, so hits cannot be set', 'ability_invalid_input' === code( call( 'redirect-update', array( 'id' => 10, 'hits' => 5, 'dry_run' => true ) ) ) );
check( 'a code outside 301, 302, 303, 307 and 308 is refused', 'ability_invalid_input' === code( call( 'redirect-update', array( 'id' => 10, 'code' => 200, 'dry_run' => true ) ) ) );
check( 'confirm is required to update', 'wpcmcp_confirmation_required' === code( call( 'redirect-update', array( 'id' => 10, 'target' => '/y' ) ) ) );
check( 'confirm is required to delete', 'wpcmcp_confirmation_required' === code( call( 'redirect-delete', array( 'id' => 10 ) ) ) );
check( 'delete needs expected_state_hash', 'wpcmcp_state_hash_required' === code( call( 'redirect-delete', array( 'id' => 10, 'confirm' => true ) ) ) );
check( 'a stale hash is a conflict, and nothing is deleted', 'wpcmcp_edit_conflict' === code( call( 'redirect-delete', array( 'id' => 10, 'confirm' => true, 'expected_state_hash' => str_repeat( '0', 64 ) ) ) ) && 1 === count( $GLOBALS['r01']['items'] ) );
check( 'refused calls send no write to Redirection', array() === $GLOBALS['r01']['writes'] );

/* 5. The hash is the redirect's own, and visits do not change it. */
r01_reset( array( r01_item( 10, '/a', '/x', array( 'hits' => 1 ) ) ) );
$h1 = r01_hash( 'redirect-delete', array( 'id' => 10 ) );
$GLOBALS['r01']['items'][0]['hits'] = 99;
$h2 = r01_hash( 'redirect-delete', array( 'id' => 10 ) );
check( 'dry_run returns the redirect\'s state_hash, which visits do not change', '' !== $h1 && $h1 === $h2 );

/* 6. Update the target: read back matches, the ID and hit count are kept, and only one write is sent. */
r01_reset( array( r01_item( 10, '/old-page', '/old-target', array( 'hits' => 7 ) ), r01_item( 20, '/other', '/x' ) ) );
$r = r01_confirm( 'redirect-update', array( 'id' => 10, 'target' => '/new-target' ) );
check( 'update applies and reports before and after', ! is_wp_error( $r ) && true === $r['applied'] && '/old-target' === ( $r['before']['target_url'] ?? '' ) && '/new-target' === ( $r['after']['target_url'] ?? '' ) && 10 === ( $r['after']['id'] ?? 0 ), $r );
check( 'read back shows the new target, the same ID and source, and 7 hits', '/new-target' === ( r01_row( 10 )['target_url'] ?? '' ) && '/old-page' === ( r01_row( 10 )['url'] ?? '' ) && 7 === ( r01_row( 10 )['hits'] ?? -1 ), r01_row( 10 ) );
check( 'the other rule is unchanged', '/x' === ( r01_row( 20 )['target_url'] ?? '' ) );
check( 'one write, an update of ID 10: no create, no delete', array( '/redirection/v1/redirect/10' ) === r01_routes_written(), $GLOBALS['r01']['writes'] );
check( 'the audit log records the update as a success', 'success' === last_audit( 'status' ) && 'redirect-update' === last_audit( 'ability_name' ) );

/* 7. An update that would create a loop or a duplicate is refused, and a dry run reports it too. */
r01_reset( array( r01_item( 10, '/a', '/x' ), r01_item( 20, '/b', '/a' ), r01_item( 30, '/c', '/c-target' ) ) );
$loop = r01_confirm( 'redirect-update', array( 'id' => 10, 'target' => '/b' ) );
check( 'a target that closes a loop is refused with 409 and a cycle path', 'wpcmcp_redirect_loop' === code( $loop ) && 409 === err( $loop, 'status' ) && is_array( err( $loop, 'cycle_path' ) ), $loop );
$dup = r01_confirm( 'redirect-update', array( 'id' => 10, 'source' => '/c' ) );
check( 'a source that duplicates another rule is refused with 409 and that rule\'s ID', 'wpcmcp_redirect_duplicate' === code( $dup ) && 409 === err( $dup, 'status' ) && 30 === err( $dup, 'existing_id' ), $dup );
check( 'a dry run reports the loop as well', 'wpcmcp_redirect_loop' === code( call( 'redirect-update', array( 'id' => 10, 'target' => '/b', 'dry_run' => true ) ) ) );
check( 'refused updates send no write', array() === $GLOBALS['r01']['writes'] );
$ok = r01_confirm( 'redirect-update', array( 'id' => 10, 'target' => '/c-target' ) );
check( 'a target that does not loop is applied', ! is_wp_error( $ok ) && true === $ok['applied'] );

/* 8. Changing only enabled does not trigger the duplicate check against the rule itself. Disabling a looping rule is allowed. */
r01_reset( array( r01_item( 10, '/dup', '/t', array( 'enabled' => false ) ) ) );
$en = r01_confirm( 'redirect-update', array( 'id' => 10, 'enabled' => true ) );
check( 'changing only enabled is applied, not refused as a duplicate of itself', ! is_wp_error( $en ) && true === $en['applied'] && 'enabled' === ( $en['after']['status'] ?? '' ) && true === $GLOBALS['r01']['items'][0]['enabled'], $en );
r01_reset( array( r01_item( 10, '/a', '/b' ), r01_item( 20, '/b', '/a' ) ) );
$off = r01_confirm( 'redirect-update', array( 'id' => 10, 'enabled' => false ) );
check( 'disabling a rule that is part of a loop is allowed', ! is_wp_error( $off ) && true === $off['applied'] );

/* 9. A regex rule with an invalid pattern is refused; a valid change keeps it a regex rule. */
r01_reset( array( r01_item( 10, '^/old/(.*)$', '/new/$1', array( 'regex' => true, 'match_data' => array( 'source' => array( 'flag_regex' => true, 'flag_trailing' => true, 'flag_case' => false, 'flag_query' => 'exact' ), 'options' => array() ) ) ) ) );
$bad = call( 'redirect-update', array( 'id' => 10, 'source' => '^/old/(', 'dry_run' => true ) );
check( 'a regex rule with an invalid pattern is refused', 'wpcmcp_redirect_invalid_source' === code( $bad ) && 400 === err( $bad, 'status' ), $bad );
check( 'an invalid regex sends no write', array() === $GLOBALS['r01']['writes'] );
$good = r01_confirm( 'redirect-update', array( 'id' => 10, 'source' => '^/moved/(.*)$' ) );
check( 'a valid regex source is applied and stays a regex rule', ! is_wp_error( $good ) && true === $good['applied'] && true === ( r01_row( 10 )['regex'] ?? false ) && '^/moved/(.*)$' === ( r01_row( 10 )['url'] ?? '' ), $good );

/* 10. Delete: applied, only that rule removed, and the after state is gone. */
r01_reset( array( r01_item( 10, '/a', '/x', array( 'hits' => 2 ) ), r01_item( 20, '/b', '/y' ) ) );
$del_ok = r01_confirm( 'redirect-delete', array( 'id' => 10 ) );
check( 'delete applies: the before state exists and the after state is gone', ! is_wp_error( $del_ok ) && true === $del_ok['applied'] && true === $del_ok['before']['exists'] && false === $del_ok['after']['exists'], $del_ok );
check( 'only that rule is removed, with one bulk delete sent', array( 20 ) === array_column( $GLOBALS['r01']['items'], 'id' ) && array( '/redirection/v1/bulk/redirect/delete' ) === r01_routes_written() );
check( 'the audit log records the delete as a success', 'success' === last_audit( 'status' ) && 'redirect-delete' === last_audit( 'ability_name' ) );

/* 11. Delete, then a failed verification: the rule is recreated under a new ID, and id_changes says so. */
r01_reset( array( r01_item( 10, '/gone', '/g-target', array( 'hits' => 3 ) ), r01_item( 20, '/keep', '/k' ), r01_item( 30, '/other', '/o' ) ) );
$GLOBALS['r01']['collateral'] = 20; // Redirection's bulk delete also removes rule 20, so the check after the delete fails.
$fail = r01_confirm( 'redirect-delete', array( 'id' => 10 ) );
$info = is_wp_error( $fail ) ? err( $fail, 'restore_info' ) : null;
$new  = is_array( $info ) && isset( $info['id_changes'][10] ) ? (int) $info['id_changes'][10] : 0;
check( 'a delete that fails verification is an error with the verification cause', is_wp_error( $fail ) && 'wpcmcp_write_failed' === code( $fail ) && 'wpcmcp_redirect_verification_failed' === err( $fail, 'cause' ), $fail );
check( 'the deleted rule is recreated, and id_changes maps its old ID to the new one', $new > 0 && 10 !== $new && '/gone' === ( r01_row( $new )['url'] ?? '' ) && '/g-target' === ( r01_row( $new )['target_url'] ?? '' ), $info );
check( 'rolled_back is false because rule 20 is still missing, and the audit says failed', false === err( $fail, 'rolled_back' ) && 'failed' === last_audit( 'status' ), $fail );

/* 11b. A delete whose confirming read fails: the rule is recreated and the rollback is complete. */
r01_reset( array( r01_item( 10, '/gone', '/g-target' ), r01_item( 20, '/keep', '/k' ) ) );
$GLOBALS['r01']['fail_list_after_delete'] = true;
$unsure = r01_confirm( 'redirect-delete', array( 'id' => 10 ) );
$info2  = is_wp_error( $unsure ) ? err( $unsure, 'restore_info' ) : null;
$new2   = is_array( $info2 ) && isset( $info2['id_changes'][10] ) ? (int) $info2['id_changes'][10] : 0;
check( 'a delete that cannot confirm is an error, and the rule is recreated', is_wp_error( $unsure ) && 'wpcmcp_redirect_delete_failed' === err( $unsure, 'cause' ) && $new2 > 0 && '/gone' === ( r01_row( $new2 )['url'] ?? '' ), $unsure );
check( 'the rollback is complete: rolled_back is true and the other rule is still there', true === err( $unsure, 'rolled_back' ) && '/keep' === ( r01_row( 20 )['url'] ?? '' ) && 2 === count( $GLOBALS['r01']['items'] ), $unsure );

/* 11c. A delete request that fails leaves the rule where it was, with no second copy. */
r01_reset( array( r01_item( 10, '/gone', '/g-target' ) ) );
$GLOBALS['r01']['fail_delete_once'] = true;
$no = r01_confirm( 'redirect-delete', array( 'id' => 10 ) );
check( 'a failed delete request is rolled back with the rule still in place', is_wp_error( $no ) && 'wpcmcp_write_failed' === code( $no ) && 'wpcmcp_redirect_delete_failed' === err( $no, 'cause' ) && true === err( $no, 'rolled_back' ) && null === err( $no, 'restore_info' ), $no );
check( 'there is exactly one copy of the rule, under its original ID', array( 10 ) === array_column( $GLOBALS['r01']['items'], 'id' ), $GLOBALS['r01']['items'] );

/* 11d. A recreate whose create call fails is reported in restore_info. Nothing is recreated, so the rule stays gone. */
r01_reset( array( r01_item( 10, '/gone', '/g-target' ), r01_item( 20, '/keep', '/k' ) ) );
$GLOBALS['r01']['collateral'] = 20;
$GLOBALS['r01']['fail_create_once'] = true;
$lost      = r01_confirm( 'redirect-delete', array( 'id' => 10 ) );
$lost_info = is_wp_error( $lost ) ? err( $lost, 'restore_info' ) : null;
check( 'a recreate whose create call fails is reported in restore_info, and rolled_back is false', is_wp_error( $lost ) && 'wpcmcp_write_failed' === code( $lost ) && false === err( $lost, 'rolled_back' ) && is_array( $lost_info ) && 'redirection_fail' === ( $lost_info['restore_error']['code'] ?? '' ) && 0 === ( $lost_info['restore_error']['redirect_id'] ?? -1 ), $lost );
check( 'nothing was recreated, and the other rule is gone too', array() === array_column( $GLOBALS['r01']['items'], 'id' ), $GLOBALS['r01']['items'] );

/* 11e. A recreated rule that Redirection stores differently is left in place under its new ID, and reported with that ID. */
r01_reset( array( r01_item( 10, '/gone', '/g-target' ), r01_item( 20, '/keep', '/k' ) ) );
$GLOBALS['r01']['collateral'] = 20;
$GLOBALS['r01']['tamper_create_once'] = true;
$mismatch = r01_confirm( 'redirect-delete', array( 'id' => 10 ) );
$m_info   = is_wp_error( $mismatch ) ? err( $mismatch, 'restore_info' ) : null;
$m_new    = is_array( $m_info ) ? (int) ( $m_info['restore_error']['redirect_id'] ?? 0 ) : 0;
check( 'a recreated rule that does not match is reported with its new ID, and rolled_back is false', is_wp_error( $mismatch ) && false === err( $mismatch, 'rolled_back' ) && is_array( $m_info ) && 'wpcmcp_redirect_restore_failed' === ( $m_info['restore_error']['code'] ?? '' ) && $m_new > 0 && $m_new === (int) ( $m_info['id_changes'][10] ?? 0 ), $mismatch );
check( 'that rule is left in place, not deleted, and the old ID is gone', array( $m_new ) === array_column( $GLOBALS['r01']['items'], 'id' ) && '/tampered' === ( r01_row( $m_new )['target_url'] ?? '' ), $GLOBALS['r01']['items'] );

/* 11f. An update that is stored differently, whose rollback request also fails: the failed rollback is reported. */
r01_reset( array( r01_item( 10, '/a', '/x', array( 'hits' => 4 ) ) ) );
$GLOBALS['r01']['tamper_update_once'] = true;
$GLOBALS['r01']['tamper_then_fail_restore'] = true;
$stuck      = r01_confirm( 'redirect-update', array( 'id' => 10, 'target' => '/y' ) );
$stuck_info = is_wp_error( $stuck ) ? err( $stuck, 'restore_info' ) : null;
check( 'a rollback request that fails is reported in restore_info, and rolled_back is false', is_wp_error( $stuck ) && 'wpcmcp_write_failed' === code( $stuck ) && false === err( $stuck, 'rolled_back' ) && is_array( $stuck_info ) && 'redirection_fail' === ( $stuck_info['restore_error']['code'] ?? '' ), $stuck );
check( 'the rule is left as Redirection stored it, with its hits', '/hijacked' === ( r01_row( 10 )['target_url'] ?? '' ) && 4 === ( r01_row( 10 )['hits'] ?? -1 ), r01_row( 10 ) );

/* 11g. A restore that cannot read the list says so in restore_info. The final read then decides rolled_back: here the rule never went. */
r01_reset( array( r01_item( 10, '/gone', '/g-target' ) ) );
$GLOBALS['r01']['fail_delete_once'] = true;
$GLOBALS['r01']['fail_list_after_delete'] = true;
$blind      = r01_confirm( 'redirect-delete', array( 'id' => 10 ) );
$blind_info = is_wp_error( $blind ) ? err( $blind, 'restore_info' ) : null;
check( 'a restore whose read fails is reported in restore_info, and the final read finds the rule unchanged', is_wp_error( $blind ) && 'wpcmcp_redirect_delete_failed' === err( $blind, 'cause' ) && true === err( $blind, 'rolled_back' ) && is_array( $blind_info ) && '' !== ( $blind_info['restore_error']['code'] ?? '' ), $blind );
check( 'the rule is still there under its own ID, once', array( 10 ) === array_column( $GLOBALS['r01']['items'], 'id' ), $GLOBALS['r01']['items'] );

/* 12. Redirection's answers: an unreadable list and a failed update call are errors, and nothing else changes. */
r01_reset( array( r01_item( 10, '/a', '/x' ) ) );
$GLOBALS['r01']['bad_list'] = true;
$list_err = call( 'redirect-update', array( 'id' => 10, 'target' => '/y', 'dry_run' => true ) );
check( 'a list without items is an error, not a guess', 'wpcmcp_redirection_unexpected_schema' === code( $list_err ), $list_err );
$GLOBALS['r01']['bad_list'] = false;
$GLOBALS['r01']['fail_update_once'] = true;
$call_err = r01_confirm( 'redirect-update', array( 'id' => 10, 'target' => '/y' ) );
check( 'a failed update call is a failed write, rolled back to the old target', is_wp_error( $call_err ) && 'wpcmcp_write_failed' === code( $call_err ) && 'redirection_fail' === err( $call_err, 'cause' ) && true === err( $call_err, 'rolled_back' ), $call_err );
check( 'the rule still has its old target', '/x' === ( r01_row( 10 )['target_url'] ?? '' ) );

/* 13. An update Redirection stores differently is rolled back under the same ID, with the hit count kept. */
r01_reset( array( r01_item( 10, '/a', '/x', array( 'hits' => 4 ) ) ) );
$GLOBALS['r01']['tamper_update_once'] = true;
$tamper = r01_confirm( 'redirect-update', array( 'id' => 10, 'target' => '/y' ) );
check( 'an update that is not stored as sent fails and is rolled back', is_wp_error( $tamper ) && 'wpcmcp_redirect_verification_failed' === err( $tamper, 'cause' ) && true === err( $tamper, 'rolled_back' ), $tamper );
check( 'the rule is back to its old target, with the same ID and hits', '/x' === ( r01_row( 10 )['target_url'] ?? '' ) && 4 === ( r01_row( 10 )['hits'] ?? -1 ) && 1 === count( $GLOBALS['r01']['items'] ), r01_row( 10 ) );
check( 'the audit log records the rollback', 'rolled_back' === last_audit( 'status' ) );

/* 14. Conditional redirects are refused by both abilities. */
r01_reset( array( r01_item( 10, '/a', '', array( 'match_type' => 'login', 'action_data' => array( 'logged_in' => '/x', 'logged_out' => '/y' ) ) ) ) );
check( 'a conditional redirect cannot be updated or deleted here', 'wpcmcp_redirect_unsupported' === code( call( 'redirect-update', array( 'id' => 10, 'target' => '/z', 'dry_run' => true ) ) ) && 'wpcmcp_redirect_unsupported' === code( call( 'redirect-delete', array( 'id' => 10, 'dry_run' => true ) ) ) );
check( 'nothing is written for it', array() === $GLOBALS['r01']['writes'] );

/* 15. Redirection's update route ignores the status, so enabled goes through the bulk routes. */
r01_reset( array( r01_item( 10, '/a', '/x', array( 'hits' => 6 ) ) ) );
$off = r01_confirm( 'redirect-update', array( 'id' => 10, 'enabled' => false ) );
check( 'disabling sends one bulk disable and keeps the hits', ! is_wp_error( $off ) && 'disabled' === ( $off['after']['status'] ?? '' ) && array( '/redirection/v1/bulk/redirect/disable' ) === r01_routes_written() && array( 10 ) === $GLOBALS['r01']['writes'][0][2]['items'] && 6 === r01_row( 10 )['hits'], array( $off, $GLOBALS['r01']['writes'] ) );
$GLOBALS['r01']['writes'] = array();
$still = r01_confirm( 'redirect-update', array( 'id' => 10, 'target' => '/y' ) );
check( 'changing the target of a disabled rule does not enable it', ! is_wp_error( $still ) && 'disabled' === ( $still['after']['status'] ?? '' ) && array( '/redirection/v1/redirect/10' ) === r01_routes_written(), $still );
$GLOBALS['r01']['writes'] = array();
$both = r01_confirm( 'redirect-update', array( 'id' => 10, 'target' => '/z', 'enabled' => true ) );
check( 'a rule is enabled only after its new target is stored', ! is_wp_error( $both ) && array( '/redirection/v1/redirect/10', '/redirection/v1/bulk/redirect/enable' ) === r01_routes_written(), array( $both, $GLOBALS['r01']['writes'] ) );
$GLOBALS['r01']['writes'] = array();
$both = r01_confirm( 'redirect-update', array( 'id' => 10, 'target' => '/a', 'enabled' => false ) );
check( 'a rule is disabled before its new target is stored', ! is_wp_error( $both ) && array( '/redirection/v1/bulk/redirect/disable', '/redirection/v1/redirect/10' ) === r01_routes_written(), array( $both, $GLOBALS['r01']['writes'] ) );
$GLOBALS['r01']['fail_status_once'] = true;
$half = r01_confirm( 'redirect-update', array( 'id' => 10, 'target' => '/new', 'enabled' => true ) );
check( 'when enabling fails, the stored target is put back too', is_wp_error( $half ) && 'redirect_bulk_failed' === err( $half, 'cause' ) && true === err( $half, 'rolled_back' ) && '/a' === r01_row( 10 )['target_url'] && 'disabled' === r01_row( 10 )['status'], array( $half, r01_row( 10 ) ) );

/* 16. The "do not log" option is part of the rule: an update and a recreate keep it. */
$quiet = r01_item( 10, '/a', '/x', array( 'hits' => 8, 'title' => 'Quiet', 'enabled' => false ) );
$quiet['match_data']['options'] = array( 'log_exclude' => true );
r01_reset( array( $quiet, r01_item( 20, '/b', '/y' ), r01_item( 30, '/c', '/w' ) ) );
$r = r01_confirm( 'redirect-update', array( 'id' => 10, 'target' => '/y2' ) );
check( 'an update keeps the option that turns logging off', ! is_wp_error( $r ) && true === ( $r['before']['log_exclude'] ?? null ) && true === ( $r['after']['log_exclude'] ?? null ) && true === ( $GLOBALS['r01']['items'][0]['match_data']['options']['log_exclude'] ?? null ), $r );
$GLOBALS['r01']['fail_list_after_delete'] = true;
$r    = r01_confirm( 'redirect-delete', array( 'id' => 10 ) );
$made = is_wp_error( $r ) ? (int) ( err( $r, 'restore_info' )['id_changes'][10] ?? 0 ) : 0;
$row  = r01_row( $made );
check( 'a recreated rule keeps its position 0, title, status, hits and logging option', true === err( $r, 'rolled_back' ) && null !== $row && 0 === $row['position'] && 'Quiet' === $row['title'] && 'disabled' === $row['status'] && 8 === $row['hits'] && true === ( end( $GLOBALS['r01']['items'] )['match_data']['options']['log_exclude'] ?? null ), array( $r, $row ) );

/* 17. Sources are stored decoded. A source that Redirection would store as another URL is not reported as a success. */
r01_reset( array( r01_item( 10, '/a', '/x' ) ) );
$r = r01_confirm( 'redirect-update', array( 'id' => 10, 'source' => '/caf%C3%A9' ) );
check( 'an encoded source is stored decoded and accepted', ! is_wp_error( $r ) && "/caf\u{e9}" === ( $r['after']['url'] ?? '' ), $r );
$r = r01_confirm( 'redirect-update', array( 'id' => 10, 'source' => '/a%2520b' ) );
check( 'a source stored as another URL fails and is rolled back', is_wp_error( $r ) && 'wpcmcp_redirect_verification_failed' === err( $r, 'cause' ) && true === err( $r, 'rolled_back' ) && "/caf\u{e9}" === r01_row( 10 )['url'], array( $r, r01_row( 10 ) ) );

finish();
