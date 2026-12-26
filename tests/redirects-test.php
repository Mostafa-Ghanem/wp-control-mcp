<?php
/**
 * Unit tests for WPCMCP_Redirect_Support and WPCMCP_Redirect_Abilities using WP/REST stubs.
 * Run with: php tests/redirects-test.php
 */

define( 'ABSPATH', __DIR__ . '/' );

// --- Lightweight WordPress & Redirection REST stubs ---

class WP_Error {
	private $code;
	private $message;
	private $data;
	public function __construct( $code = '', $message = '', $data = array() ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = $data;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data() { return $this->data; }
}

function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function __( $text, $domain = 'default' ) { return $text; }
function absint( $maybeint ) { return abs( (int) $maybeint ); }
function sanitize_text_field( $str ) { return trim( strip_tags( (string) $str ) ); }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
function wp_slash( $value ) { return $value; }
function get_post_meta( $post_id, $key, $single = false ) { return $GLOBALS['_test_meta'][ $post_id ][ $key ] ?? ''; }
function get_current_user_id() { return 1; }
function home_url( $path = '' ) { return 'https://example.com' . $path; }
function wp_generate_uuid4() { return '00000000-0000-4000-8000-' . sprintf( '%012d', ++$GLOBALS['_test_uuid_seq'] ); }
function register_post_type( $type, $args = array() ) { $GLOBALS['_test_post_types'][ $type ] = $args; }

function wp_insert_post( $postarr, $wp_error = false ) {
	$id                             = ++$GLOBALS['_test_post_seq'];
	$GLOBALS['_test_posts'][ $id ]  = $postarr;
	return $id;
}

function update_post_meta( $post_id, $meta_key, $meta_value ) {
	$GLOBALS['_test_meta'][ $post_id ][ $meta_key ] = $meta_value;
	return true;
}

class WP_REST_Request {
	private $method;
	private $route;
	private $query = array();
	private $body_params = array();
	private $headers = array();
	private $body = '';
	public function __construct( $method, $route ) {
		$this->method = strtoupper( $method );
		$this->route  = $route;
	}
	public function get_method() { return $this->method; }
	public function get_route() { return $this->route; }
	public function set_query_params( $params ) { $this->query = $params; }
	public function get_query_params() { return $this->query; }
	public function set_body_params( $params ) { $this->body_params = $params; }
	public function get_body_params() { return $this->body_params; }
	public function set_header( $k, $v ) { $this->headers[ $k ] = $v; }
	public function set_body( $body ) { $this->body = $body; }
}

class WP_REST_Response {
	private $data;
	private $status;
	public function __construct( $data, $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
	public function get_data() { return $this->data; }
	public function get_status() { return $this->status; }
}

class WPCMCP_Test_REST_Server {
	public function get_routes() {
		return $GLOBALS['_test_routes'];
	}
}

function rest_get_server() { return new WPCMCP_Test_REST_Server(); }

function rest_do_request( WP_REST_Request $request ) {
	$handler = $GLOBALS['_test_rest_handler'];
	return $handler( $request );
}

require_once __DIR__ . '/../wp-control-mcp/includes/class-wpcmcp-audit.php';
require_once __DIR__ . '/../wp-control-mcp/includes/class-wpcmcp-redirect-support.php';
require_once __DIR__ . '/../wp-control-mcp/includes/class-wpcmcp-redirect-abilities.php';

// --- Mini assertion harness ---
$GLOBALS['_passed'] = 0;
$GLOBALS['_failed'] = 0;

function reset_state( $items = array(), $route_present = true ) {
	$GLOBALS['_test_uuid_seq']    = 0;
	$GLOBALS['_test_post_seq']    = 100;
	$GLOBALS['_test_posts']       = array();
	$GLOBALS['_test_meta']        = array();
	$GLOBALS['_test_post_types']  = array();
	$GLOBALS['_test_items']       = $items;
	$GLOBALS['_test_next_id']     = 1000;
	$GLOBALS['_test_post_calls']  = 0;
	$GLOBALS['_test_post_mode']   = 'list'; // 'list' | 'error'
	$GLOBALS['_test_tamper']      = array();
	$GLOBALS['_test_deleted']     = array();
	$GLOBALS['_test_delete_broken'] = false;
	$GLOBALS['_test_get_fails_after_post'] = false;
	$GLOBALS['_test_routes']      = $route_present ? array( '/redirection/v1/redirect' => array() ) : array();
	$GLOBALS['_test_rest_handler'] = static function ( WP_REST_Request $req ) {
		if ( '/redirection/v1/bulk/redirect/delete' === $req->get_route() ) {
			$GLOBALS['_test_deleted'] = array_merge( $GLOBALS['_test_deleted'], $req->get_body_params()['items'] );
			if ( empty( $GLOBALS['_test_delete_broken'] ) ) {
				$GLOBALS['_test_items'] = array_values( array_filter( $GLOBALS['_test_items'], static function ( $i ) use ( $req ) { return ! in_array( $i['id'], $req->get_body_params()['items'], true ); } ) );
			}
			return new WP_REST_Response( array( 'items' => array(), 'total' => 0 ), 200 );
		}
		if ( 'GET' === $req->get_method() ) {
			if ( $GLOBALS['_test_get_fails_after_post'] && $GLOBALS['_test_post_calls'] > 0 ) {
				return new WP_REST_Response( array( 'code' => 'db_down', 'message' => 'x' ), 500 );
			}
			$q        = $req->get_query_params();
			if ( isset( $q['per_page'] ) && ( $q['per_page'] < 5 || $q['per_page'] > 200 ) ) {
				return new WP_REST_Response( array( 'code' => 'rest_invalid_param', 'message' => 'per_page' ), 400 );
			}
			$filtered = $GLOBALS['_test_items'];
			if ( ! empty( $q['filterBy']['status'] ) ) {
				$filtered = array_values(
					array_filter(
						$filtered,
						static function ( $i ) use ( $q ) {
							return $i['enabled'] === ( 'enabled' === $q['filterBy']['status'] );
						}
					)
				);
			}
			if ( ! empty( $q['filterBy']['group'] ) ) {
				$filtered = array_values(
					array_filter(
						$filtered,
						static function ( $i ) use ( $q ) {
							return (int) ( $i['group_id'] ?? 1 ) === (int) $q['filterBy']['group'];
						}
					)
				);
			}
			$page     = max( 0, (int) ( $q['page'] ?? 0 ) ); // Redirection pages start at 0.
			$per_page = max( 1, (int) ( $q['per_page'] ?? 25 ) );
			$offset   = $page * $per_page;
			$slice    = array_slice( $filtered, $offset, $per_page );
			return new WP_REST_Response( array( 'items' => $slice, 'total' => count( $filtered ) ), 200 );
		}

		if ( 'POST' === $req->get_method() ) {
			$GLOBALS['_test_post_calls']++;
			if ( 'error' === $GLOBALS['_test_post_mode'] ) {
				return new WP_REST_Response( array( 'code' => 'redirection_fail', 'message' => 'Simulated failure' ), 500 );
			}
			$body = $req->get_body_params();
			$new  = array(
				'id'          => ++$GLOBALS['_test_next_id'],
				'url'         => rawurldecode( $body['url'] ),
				'title'       => $body['title'] ?? '',
				'enabled'     => 'disabled' !== ( $body['status'] ?? 'enabled' ),
				'match_type'  => $body['match_type'] ?? 'url',
				'action_type' => $body['action_type'] ?? 'url',
				'action_code' => $body['action_code'] ?? 301,
				'group_id'    => $body['group_id'] ?? 1,
				'position'    => $body['position'] ?? 0,
				'match_data'  => $body['match_data'] ?? array(),
				'action_data' => $body['action_data'] ?? array( 'url' => '' ),
				'regex'       => ! empty( $body['match_data']['source']['flag_regex'] ),
				'hits'        => 0,
				'last_access' => '-',
			);
			$new = array_merge( $new, $GLOBALS['_test_tamper'] );
			array_unshift( $GLOBALS['_test_items'], $new );
			return new WP_REST_Response( array( 'items' => array_slice( $GLOBALS['_test_items'], 0, 25 ), 'total' => count( $GLOBALS['_test_items'] ) ), 200 );
		}

		return new WP_REST_Response( array( 'code' => 'unsupported', 'message' => 'Unsupported method' ), 405 );
	};
}

function make_item( $id, $url, $target, $opts = array() ) {
	return array_merge(
		array(
			'id'          => $id,
			'url'         => $url,
			'title'       => '',
			'enabled'     => true,
			'match_type'  => 'url',
			'action_type' => 'url',
			'action_code' => 301,
			'group_id'    => 1,
			'position'    => 0,
			'regex'       => false,
			'match_data'  => array(
				'source' => array(
					'flag_regex'    => false,
					'flag_trailing' => true,
					'flag_case'     => false,
					'flag_query'    => 'exact',
				),
			),
			'action_data' => array( 'url' => $target ),
			'hits'        => 0,
			'last_access' => '-',
		),
		$opts
	);
}

function assert_true( $cond, $name ) {
	if ( $cond ) {
		$GLOBALS['_passed']++;
	} else {
		$GLOBALS['_failed']++;
		fwrite( STDERR, "FAIL: $name\n" );
	}
}

function assert_same( $expected, $actual, $name ) {
	if ( $expected === $actual ) {
		$GLOBALS['_passed']++;
	} else {
		$GLOBALS['_failed']++;
		fwrite( STDERR, "FAIL: $name (expected " . json_encode( $expected ) . ', got ' . json_encode( $actual ) . ")\n" );
	}
}

/** Create with a fresh state hash unless the test supplies its own. */
function create( $input ) {
	if ( ! empty( $input['confirm'] ) && ! array_key_exists( 'expected_state_hash', $input ) ) {
		$list = WPCMCP_Redirect_Abilities::list_redirects();
		$input['expected_state_hash'] = is_wp_error( $list ) ? '' : $list['state_hash'];
	}
	return WPCMCP_Redirect_Abilities::create_redirect( $input );
}
function error_code( $r ) { return is_wp_error( $r ) ? $r->get_error_code() : 'no-error'; }
function last_audit() {
	$found = null;
	foreach ( $GLOBALS['_test_posts'] as $p ) { if ( WPCMCP_Audit::POST_TYPE === $p['post_type'] ) { $found = json_decode( $p['post_content'], true ); } }
	return $found;
}
function flags( $set ) { return array( 'match_data' => array( 'source' => $set + array( 'flag_regex' => false, 'flag_trailing' => true, 'flag_case' => false, 'flag_query' => 'exact' ) ) ); }

// --- Tests ---

// 1. CPT registration length check.
reset_state();
WPCMCP_Redirect_Support::register_post_type();
assert_true( strlen( WPCMCP_Redirect_Support::CHECKPOINT_POST_TYPE ) <= 20, 'checkpoint post type <= 20 chars' );
assert_true( isset( $GLOBALS['_test_post_types']['wpcmcp_redir_cp'] ), 'checkpoint CPT registered' );

// 2. Redirection unavailable returns 503.
reset_state( array(), false );
$err = WPCMCP_Redirect_Abilities::list_redirects();
assert_true( is_wp_error( $err ) && 'wpcmcp_redirection_unavailable' === $err->get_error_code(), 'list returns unavailable error' );
assert_same( 503, $err->get_error_data()['status'], 'list unavailable status 503' );
$err = create( array( 'url' => '/a', 'target_url' => '/b', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirection_unavailable' === $err->get_error_code(), 'create returns unavailable error' );

// 3. List redirects returns normalized items, total, and deterministic state_hash.
reset_state(
	array(
		make_item( 1, '/old-a', '/new-a' ),
		make_item( 2, '/old-b', '/new-b', array( 'enabled' => false, 'group_id' => 2 ) ),
	)
);
$list = WPCMCP_Redirect_Abilities::list_redirects( array( 'page' => 1, 'per_page' => 10 ) );
assert_same( 2, $list['total'], 'list total' );
assert_same( 2, count( $list['items'] ), 'list items count' );
assert_same( '/new-a', $list['items'][0]['target_url'], 'list normalizes target_url' );
assert_same( 64, strlen( $list['state_hash'] ), 'list returns sha256 state_hash' );
$filtered = WPCMCP_Redirect_Abilities::list_redirects( array( 'status' => 'disabled' ) );
assert_same( 1, $filtered['total'], 'list status filter' );
assert_same( '/old-b', $filtered['items'][0]['url'], 'list filtered item url' );
assert_same( $list['state_hash'], $filtered['state_hash'], 'state_hash reflects full redirect set' );

// 4. Require confirm=true unless dry_run=true.
reset_state();
$err = create( array( 'url' => '/a', 'target_url' => '/b' ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_confirmation_required' === $err->get_error_code(), 'confirm required' );
$err = create( array( 'url' => '/a', 'target_url' => '/b', 'confirm' => 'true' ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_confirmation_required' === $err->get_error_code(), 'confirm must be strict bool true' );
$dry = create( array( 'url' => '/a', 'target_url' => '/b', 'dry_run' => true ) );
assert_same( false, $dry['applied'], 'dry_run does not apply' );
assert_same( 'validated', $dry['verification'], 'dry_run verification status' );
assert_same( 0, $GLOBALS['_test_post_calls'], 'dry_run makes no POST call' );
assert_same( 0, $dry['checkpoint_id'], 'dry_run creates no checkpoint' );

// 5. Input validation rejects unsafe/invalid URLs, codes, statuses.
reset_state();
foreach ( array(
	array( 'case' => 'empty source', 'input' => array( 'url' => '', 'target_url' => '/b', 'confirm' => true ), 'code' => 'wpcmcp_redirect_invalid_source' ),
	array( 'case' => 'external source', 'input' => array( 'url' => 'https://example.com/a', 'target_url' => '/b', 'confirm' => true ), 'code' => 'wpcmcp_redirect_invalid_source' ),
	array( 'case' => 'crlf source', 'input' => array( 'url' => "/a\r\nb", 'target_url' => '/b', 'confirm' => true ), 'code' => 'wpcmcp_redirect_invalid_source' ),
	array( 'case' => 'javascript target', 'input' => array( 'url' => '/a', 'target_url' => 'javascript:alert(1)', 'confirm' => true ), 'code' => 'wpcmcp_redirect_invalid_target' ),
	array( 'case' => 'data target', 'input' => array( 'url' => '/a', 'target_url' => 'data:text/html,hi', 'confirm' => true ), 'code' => 'wpcmcp_redirect_invalid_target' ),
	array( 'case' => 'protocol-relative target', 'input' => array( 'url' => '/a', 'target_url' => '//evil.com/x', 'confirm' => true ), 'code' => 'wpcmcp_redirect_invalid_target' ),
	array( 'case' => 'bad action_code', 'input' => array( 'url' => '/a', 'target_url' => '/b', 'action_code' => 200, 'confirm' => true ), 'code' => 'wpcmcp_redirect_invalid_code' ),
	array( 'case' => 'bad status', 'input' => array( 'url' => '/a', 'target_url' => '/b', 'status' => 'paused', 'confirm' => true ), 'code' => 'wpcmcp_redirect_invalid_status' ),
) as $tc ) {
	$res = create( $tc['input'] );
	assert_true( is_wp_error( $res ) && $tc['code'] === $res->get_error_code(), 'rejects ' . $tc['case'] );
}

// 6. Duplicate prevention (exact, case, trailing slash, disabled).
reset_state(
	array(
		make_item( 10, '/Old-Page/', '/new-page' ),
		make_item( 11, '/disabled-src', '/dest', array( 'enabled' => false ) ),
	)
);
$err = create( array( 'url' => '/Old-Page/', 'target_url' => '/other', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirect_duplicate' === $err->get_error_code(), 'blocks exact duplicate' );
assert_same( 409, $err->get_error_data()['status'], 'duplicate status 409' );
$err = create( array( 'url' => '/old-page', 'target_url' => '/other', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirect_duplicate' === $err->get_error_code(), 'blocks case + trailing-slash duplicate' );
assert_same( 10, $err->get_error_data()['existing_id'], 'duplicate reports existing_id' );
$err = create( array( 'url' => '/disabled-src', 'target_url' => '/other', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirect_duplicate' === $err->get_error_code(), 'blocks duplicate against disabled rule' );

// 7. Loop & cycle prevention.
reset_state(
	array(
		make_item( 20, '/b', '/c' ),
		make_item( 21, '/c', '/a' ),
		make_item( 22, '/x', '/y' ),
		make_item( 23, '/y', '/x' ),
	)
);
$err = create( array( 'url' => '/self', 'target_url' => '/self', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirect_loop' === $err->get_error_code(), 'blocks self-loop' );
$err = create( array( 'url' => '/self-abs', 'target_url' => 'https://example.com/self-abs/', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirect_loop' === $err->get_error_code(), 'blocks self-loop via absolute site URL' );
$err = create( array( 'url' => '/a', 'target_url' => '/b', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirect_loop' === $err->get_error_code(), 'blocks 3-node cycle /a->/b->/c->/a' );
$err = create( array( 'url' => '/entry', 'target_url' => '/x', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirect_loop' === $err->get_error_code(), 'blocks entering pre-existing cycle' );

// Non-looping chain and external target are allowed.
reset_state( array( make_item( 30, '/mid', '/final' ) ) );
$ok = create( array( 'url' => '/start', 'target_url' => '/mid', 'dry_run' => true ) );
assert_true( ! is_wp_error( $ok ) && 'validated' === $ok['verification'], 'allows non-looping chain' );
$ext = create( array( 'url' => '/go-ext', 'target_url' => 'https://other.example.org/landing', 'dry_run' => true ) );
assert_true( ! is_wp_error( $ext ) && 'validated' === $ext['verification'], 'allows external https target' );

// 8. Stale expected_state_hash rejected with 409.
reset_state( array( make_item( 1, '/old', '/new' ) ) );
$err = create( array( 'url' => '/a', 'target_url' => '/b', 'confirm' => true, 'expected_state_hash' => str_repeat( '0', 64 ) ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirect_state_conflict' === $err->get_error_code(), 'rejects stale expected_state_hash' );
assert_same( 409, $err->get_error_data()['status'], 'state conflict status 409' );

// 9. Happy path create with { item: ... } response, checkpoint, verification, and audit log.
reset_state( array( make_item( 1, '/existing', '/dest' ) ) );
$before = WPCMCP_Redirect_Abilities::list_redirects();
$res    = create(
	array(
		'url'                 => '/promo',
		'target_url'          => '/summer-sale',
		'title'               => 'Promo redirect',
		'action_code'         => 302,
		'confirm'             => true,
		'expected_state_hash' => $before['state_hash'],
	)
);
assert_true( ! is_wp_error( $res ), 'happy path create succeeds' );
assert_same( true, $res['applied'], 'happy path applied=true' );
assert_same( 'verified', $res['verification'], 'happy path verified' );
assert_same( '/promo', $res['redirect']['url'], 'created url matches' );
assert_same( '/summer-sale', $res['redirect']['target_url'], 'created target matches' );
assert_same( 302, $res['redirect']['action_code'], 'created action_code matches' );
assert_true( $res['checkpoint_id'] > 0, 'checkpoint created' );
assert_true( '' !== $res['audit_request_id'], 'audit request id returned' );
assert_true( $res['state_hash'] !== $before['state_hash'], 'state_hash updated after create' );
$audit_posts = array_filter(
	$GLOBALS['_test_posts'],
	static function ( $p ) {
		return WPCMCP_Audit::POST_TYPE === $p['post_type'];
	}
);
assert_same( 1, count( $audit_posts ), 'audit post created' );
$audit_json = json_decode( array_values( $audit_posts )[0]['post_content'], true );
assert_same( 'success', $audit_json['status'], 'audit status success' );
assert_same( $res['checkpoint_id'], $audit_json['checkpoint_id'], 'audit links checkpoint_id' );

// 10. Create on an empty redirect list.
reset_state();
$res = create( array( 'url' => '/legacy', 'target_url' => '/modern', 'confirm' => true ) );
assert_true( ! is_wp_error( $res ) && 'verified' === $res['verification'], 'creates the first redirect' );

// 11. POST API error logs failed audit entry and returns WP_Error.
reset_state();
$GLOBALS['_test_post_mode'] = 'error';
$err = create( array( 'url' => '/boom', 'target_url' => '/target', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'redirection_fail' === $err->get_error_code(), 'propagates REST POST error' );
$audit_posts = array_filter(
	$GLOBALS['_test_posts'],
	static function ( $p ) {
		return WPCMCP_Audit::POST_TYPE === $p['post_type'];
	}
);
assert_same( 1, count( $audit_posts ), 'failed create logs audit entry' );
$audit_json = json_decode( array_values( $audit_posts )[0]['post_content'], true );
assert_same( 'failed', $audit_json['status'], 'failed audit status' );

// 12. Paging: public pages start at 1, Redirection's at 0; the scan covers every page.
$many = array();
for ( $i = 1; $i <= 450; $i++ ) { $many[] = make_item( $i, "/s$i", "/t$i" ); }
reset_state( $many );
$p1 = WPCMCP_Redirect_Abilities::list_redirects( array( 'page' => 1, 'per_page' => 10 ) );
$p2 = WPCMCP_Redirect_Abilities::list_redirects( array( 'page' => 2, 'per_page' => 10 ) );
assert_same( array( '/s1', '/s11' ), array( $p1['items'][0]['url'], $p2['items'][0]['url'] ), 'page 1 is the first page' );
assert_same( 450, count( WPCMCP_Redirect_Support::fetch_all_redirects() ), 'scan reads every page' );
assert_same( 'wpcmcp_redirect_duplicate', error_code( create( array( 'url' => '/s450', 'target_url' => '/z', 'confirm' => true ) ) ), 'duplicate found on the last page' );
assert_same( 5, WPCMCP_Redirect_Abilities::list_redirects( array( 'per_page' => 1 ) )['per_page'], 'per_page clamped to the Redirection minimum' );

// 13. Disabled rules are reported as disabled and do not form loops.
reset_state( array( make_item( 1, '/b', '/a', array( 'enabled' => false ) ) ) );
assert_same( 'disabled', WPCMCP_Redirect_Abilities::list_redirects()['items'][0]['status'], 'enabled=false reported as disabled' );
assert_same( 'no-error', error_code( create( array( 'url' => '/a', 'target_url' => '/b', 'dry_run' => true ) ) ), 'disabled rule does not form a loop' );

// 14. expected_state_hash is mandatory for writes.
reset_state();
assert_same( 'wpcmcp_redirect_version_required', error_code( create( array( 'url' => '/a', 'target_url' => '/b', 'confirm' => true, 'expected_state_hash' => '' ) ) ), 'state hash required' );
assert_same( 0, $GLOBALS['_test_post_calls'], 'no write without state hash' );

// 15. Loops through regex rules, query flags, encoded and www URLs.
$loops = array(
	'regex matching its own target' => array( array(), array( 'url' => '^/blog/.*', 'target_url' => '/blog/new', 'flag_regex' => true ) ),
	'regex growing its own target'  => array( array(), array( 'url' => '^/(.*)$', 'target_url' => '/x/$1', 'flag_regex' => true ) ),
	'numeric regex self target'     => array( array(), array( 'url' => '^/p/(\\d+)$', 'target_url' => '/p/$1', 'flag_regex' => true ) ),
	'existing regex closes loop'    => array( array( make_item( 1, '^/b.*', '/a', array( 'regex' => true ) + flags( array( 'flag_regex' => true ) ) ) ), array( 'url' => '/a', 'target_url' => '/b/c' ) ),
	'existing ignore-query rule'    => array( array( make_item( 1, '/b', '/a', flags( array( 'flag_query' => 'ignore' ) ) ) ), array( 'url' => '/a', 'target_url' => '/b?x=1' ) ),
	'existing pass-query rule'      => array( array( make_item( 1, '/b', '/a', flags( array( 'flag_query' => 'pass' ) ) ) ), array( 'url' => '/a', 'target_url' => '/b' ) ),
	'encoded target'                => array( array(), array( 'url' => '/خدمات', 'target_url' => '/' . rawurlencode( 'خدمات' ) ) ),
	'www alias of this site'        => array( array(), array( 'url' => '/a', 'target_url' => 'https://www.example.com/a' ) ),
	'fragment only'                 => array( array(), array( 'url' => '/a', 'target_url' => '/a#top' ) ),
	'ignore-case self loop'         => array( array(), array( 'url' => '/About', 'target_url' => '/about', 'flag_case' => true ) ),
	'conditional rule target'       => array( array( make_item( 1, '/b', '', array( 'match_type' => 'login', 'action_data' => array( 'logged_in' => '/a', 'logged_out' => '' ) ) ) ), array( 'url' => '/a', 'target_url' => '/b' ) ),
);
foreach ( $loops as $label => $case ) {
	reset_state( $case[0] );
	assert_same( 'wpcmcp_redirect_loop', error_code( create( $case[1] + array( 'dry_run' => true ) ) ), "blocks loop: $label" );
}
$safe = array(
	'case-only change'         => array( 'url' => '/About', 'target_url' => '/about' ),
	'adding a slash'           => array( 'url' => '/a', 'target_url' => '/a/', 'flag_trailing' => false ),
	'regex moving a directory' => array( 'url' => '^/old/(.*)$', 'target_url' => '/new/$1', 'flag_regex' => true ),
	'different query'          => array( 'url' => '/a?x=1', 'target_url' => '/a?x=2' ),
	'same path on other host'  => array( 'url' => '/a', 'target_url' => 'https://other.example.org/a' ),
);
foreach ( $safe as $label => $input ) {
	reset_state();
	assert_same( 'no-error', error_code( create( $input + array( 'dry_run' => true ) ) ), "allows: $label" );
}

// 16. Duplicates: ignore-case rules, encoded sources, reordered queries, broader rules, repeated regex.
$dups = array(
	'both ignore case'  => array( make_item( 1, '/Old', '/n', flags( array( 'flag_case' => true ) ) ), array( 'url' => '/old', 'flag_case' => true ) ),
	'encoded source'    => array( make_item( 1, '/خدمات', '/n' ), array( 'url' => '/' . rawurlencode( 'خدمات' ) ) ),
	'query order'       => array( make_item( 1, '/a?x=1&y=2', '/n' ), array( 'url' => '/a?y=2&x=1' ) ),
	'broader query rule' => array( make_item( 1, '/a', '/n', flags( array( 'flag_query' => 'ignore' ) ) ), array( 'url' => '/a?x=1' ) ),
	'same regex'        => array( make_item( 1, '^/a', '/n', array( 'regex' => true ) + flags( array( 'flag_regex' => true ) ) ), array( 'url' => '^/a', 'flag_regex' => true ) ),
);
foreach ( $dups as $label => $case ) {
	reset_state( array( $case[0] ) );
	assert_same( 'wpcmcp_redirect_duplicate', error_code( create( $case[1] + array( 'target_url' => '/zzz', 'dry_run' => true ) ) ), "blocks duplicate: $label" );
}
reset_state( array( make_item( 1, '/a?x=1', '/n' ) ) );
assert_same( 'no-error', error_code( create( array( 'url' => '/a?x=2', 'target_url' => '/zzz', 'dry_run' => true ) ) ), 'different exact query is not a duplicate' );
reset_state();
assert_same( 'wpcmcp_redirect_invalid_source', error_code( create( array( 'url' => '^/a(', 'target_url' => '/b', 'flag_regex' => true, 'dry_run' => true ) ) ), 'broken regex refused' );

// 17. Post-create verification and rollback.
reset_state( array( make_item( 1, '/keep', '/k' ) ) );
$ok = create( array( 'url' => '/' . rawurlencode( 'خدمات' ), 'target_url' => '/s', 'status' => 'disabled', 'confirm' => true ) );
assert_true( ! is_wp_error( $ok ) && 'verified' === $ok['verification'] && 'disabled' === $ok['redirect']['status'], 'encoded, disabled rule verifies' );
reset_state( array( make_item( 1, '/keep', '/k' ) ) );
$GLOBALS['_test_tamper'] = array( 'action_data' => array( 'url' => '/hijacked' ) );
$err = create( array( 'url' => '/a', 'target_url' => '/b', 'confirm' => true ) );
assert_same( 'wpcmcp_redirect_verification_failed', error_code( $err ), 'altered rule is not reported as success' );
assert_same( true, $err->get_error_data()['rolled_back'], 'altered rule rolled back' );
assert_same( array( 1001 ), $GLOBALS['_test_deleted'], 'only the new rule was deleted' );
assert_same( array( 1 ), array_column( $GLOBALS['_test_items'], 'id' ), 'existing rules survive rollback' );
assert_same( 'rolled_back', last_audit()['status'], 'rollback audited' );
reset_state();
$GLOBALS['_test_tamper']        = array( 'enabled' => false );
$GLOBALS['_test_delete_broken'] = true;
$err = create( array( 'url' => '/a', 'target_url' => '/b', 'confirm' => true ) );
assert_true( false === $err->get_error_data()['rolled_back'] && 'failed' === last_audit()['status'], 'failed rollback reported honestly' );
reset_state( array( make_item( 1, '/keep', '/k' ) ) );
$GLOBALS['_test_get_fails_after_post'] = true;
$err = create( array( 'url' => '/a', 'target_url' => '/b', 'confirm' => true ) );
assert_true( 'wpcmcp_redirect_verification_failed' === error_code( $err ) && array() === $GLOBALS['_test_deleted'], 'unreadable list after create is an error and deletes nothing' );

// 18. Cycles that depend on the visitor's query string or on captured text.
$rx  = static function ( $id, $url, $target ) { return make_item( $id, $url, $target, array( 'regex' => true ) + flags( array( 'flag_regex' => true ) ) ); };
$pass = flags( array( 'flag_query' => 'pass' ) );
$cycles = array(
	'proposed pass-query, exact return'  => array( array( make_item( 1, '/b?x=1', '/a?x=1' ) ), array( 'url' => '/a', 'target_url' => '/b', 'flag_query' => 'pass' ) ),
	'existing pass-query return'         => array( array( make_item( 1, '/b', '/a', $pass ) ), array( 'url' => '/a?x=1', 'target_url' => '/b?x=1' ) ),
	'pass-query through a third rule'    => array( array( make_item( 1, '/b', '/c', $pass ), make_item( 2, '/c?x=1', '/a?x=1' ) ), array( 'url' => '/a', 'target_url' => '/b', 'flag_query' => 'pass' ) ),
	'pass-query into a regex'            => array( array( $rx( 1, '^/b\?x=(.*)$', '/a?x=$1' ) ), array( 'url' => '/a', 'target_url' => '/b', 'flag_query' => 'pass' ) ),
	'captured alternative'               => array( array( make_item( 1, '/bar/b', '/foo/b' ) ), array( 'url' => '^/foo/(a|b)$', 'target_url' => '/bar/$1', 'flag_regex' => true ) ),
	'capture in the query'               => array( array( make_item( 1, '/bar?id=b', '/foo/b' ) ), array( 'url' => '^/foo/(a|b)$', 'target_url' => '/bar?id=$1', 'flag_regex' => true ) ),
	'two regex rules swapping'           => array( array( $rx( 1, '^/new/(.*)$', '/old/$1' ) ), array( 'url' => '^/old/(.*)$', 'target_url' => '/new/$1', 'flag_regex' => true ) ),
	'existing regex, plain proposal'     => array( array( $rx( 1, '^/foo/(a|b)$', '/bar/$1' ) ), array( 'url' => '/bar/b', 'target_url' => '/foo/b' ) ),
	'text after an open-ended regex'     => array( array( make_item( 1, '/new/x', '/old/x' ) ), array( 'url' => '^/old', 'target_url' => '/new', 'flag_regex' => true ) ),
	'unanchored regex cannot be cleared' => array( array(), array( 'url' => '/old/(.*)', 'target_url' => '/new/$1', 'flag_regex' => true ) ),
	'capture as the host'                => array( array(), array( 'url' => '^/(.*)$', 'target_url' => 'https://$1/', 'flag_regex' => true ) ),
);
foreach ( $cycles as $label => $case ) {
	reset_state( $case[0] );
	assert_same( 'wpcmcp_redirect_loop', error_code( create( $case[1] + array( 'dry_run' => true ) ) ), "blocks cycle: $label" );
}
$no_cycle = array(
	'pass-query with no return'         => array( array( make_item( 1, '/z', '/y' ) ), array( 'url' => '/a', 'target_url' => '/b', 'flag_query' => 'pass' ) ),
	'pass-query beside a sub-path rule' => array( array( $rx( 1, '^/b/(.*)$', '/a?p=$1' ) ), array( 'url' => '/a', 'target_url' => '/b', 'flag_query' => 'pass' ) ),
	'pass-query, target fixes the param' => array( array( make_item( 1, '/b?x=1', '/a' ) ), array( 'url' => '/a', 'target_url' => '/b?x=2', 'flag_query' => 'pass' ) ),
	'capture outside the regex'         => array( array( make_item( 1, '/bar/c', '/foo/c' ) ), array( 'url' => '^/foo/(a|b)$', 'target_url' => '/bar/$1', 'flag_regex' => true ) ),
	'return that then ends'             => array( array( make_item( 1, '/new/x', '/old/y' ) ), array( 'url' => '^/old/(.*)$', 'target_url' => '/new/$1', 'flag_regex' => true ) ),
	'passed query no longer matches'    => array( array( make_item( 1, '/b', '/a', $pass ) ), array( 'url' => '/a', 'target_url' => '/b?x=1' ) ),
	'regex chain'                       => array( array( $rx( 1, '^/new/(.*)$', '/final/$1' ) ), array( 'url' => '^/old/(.*)$', 'target_url' => '/new/$1', 'flag_regex' => true ) ),
	'dropping .html'                    => array( array(), array( 'url' => '^/(.*)\.html$', 'target_url' => '/$1', 'flag_regex' => true ) ),
	'dropping /amp'                     => array( array(), array( 'url' => '^/(.+)/amp/?$', 'target_url' => '/$1/', 'flag_regex' => true ) ),
	'dropping dates'                    => array( array(), array( 'url' => '^/\d{4}/\d{2}/(.*)$', 'target_url' => '/$1', 'flag_regex' => true ) ),
);
foreach ( $no_cycle as $label => $case ) {
	reset_state( $case[0] );
	assert_same( 'no-error', error_code( create( $case[1] + array( 'dry_run' => true ) ) ), "allows: $label" );
}

// 19. Stored match flags must equal the requested ones.
foreach ( array( 'flag_case' => true, 'flag_trailing' => false, 'flag_query' => 'pass' ) as $flag => $value ) {
	reset_state();
	$GLOBALS['_test_tamper'] = flags( array() );
	$err = create( array( 'url' => '/a', 'target_url' => '/b', 'confirm' => true, $flag => $value ) );
	assert_same( 'wpcmcp_redirect_verification_failed', error_code( $err ), "stored $flag differs from request" );
	assert_same( array(), $GLOBALS['_test_items'], "rule with wrong $flag removed" );
	reset_state();
	assert_same( 'no-error', error_code( create( array( 'url' => '/a', 'target_url' => '/b', 'confirm' => true, $flag => $value ) ) ), "matching $flag verifies" );
}
// Redirection forces regex rules to exact query matching.
reset_state();
$GLOBALS['_test_tamper'] = flags( array( 'flag_regex' => true ) );
assert_same( 'no-error', error_code( create( array( 'url' => '^/a$', 'target_url' => '/b', 'confirm' => true, 'flag_regex' => true, 'flag_query' => 'pass' ) ) ), 'regex with a query flag verifies' );

// 20. The state hash covers everything that changes how a rule behaves.
$base = make_item( 1, '/s', '/t' );
$hash = WPCMCP_Redirect_Support::compute_state_hash( array( $base ) );
foreach ( array(
	'flag_case'     => flags( array( 'flag_case' => true ) ),
	'flag_trailing' => flags( array( 'flag_trailing' => false ) ),
	'flag_query'    => flags( array( 'flag_query' => 'pass' ) ),
	'match_type'    => array( 'match_type' => 'login' ),
	'action_type'   => array( 'action_type' => 'error' ),
	'position'      => array( 'position' => 3 ),
	'conditional target' => array( 'action_data' => array( 'url' => '/t', 'url_from' => '/u' ) ),
) as $label => $change ) {
	assert_true( $hash !== WPCMCP_Redirect_Support::compute_state_hash( array( array_merge( $base, $change ) ) ), "state hash covers $label" );
}
assert_same( $hash, WPCMCP_Redirect_Support::compute_state_hash( array( array_merge( $base, array( 'hits' => 9, 'last_access' => 'today' ) ) ) ), 'visits do not change the state hash' );
reset_state( array( $base ) );
$seen = WPCMCP_Redirect_Abilities::list_redirects()['state_hash'];
$GLOBALS['_test_items'][0] = array_merge( $base, flags( array( 'flag_case' => true ) ) );
assert_same( 'wpcmcp_redirect_state_conflict', error_code( create( array( 'url' => '/a', 'target_url' => '/b', 'confirm' => true, 'expected_state_hash' => $seen ) ) ), 'changed flag makes a write stale' );

$total = $GLOBALS['_passed'] + $GLOBALS['_failed'];
echo "Redirects unit tests: {$GLOBALS['_passed']}/{$total} passed, {$GLOBALS['_failed']} failed.\n";
exit( $GLOBALS['_failed'] > 0 ? 1 : 0 );
