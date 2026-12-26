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
	$GLOBALS['_test_post_mode']   = 'item'; // 'item' | 'items' | 'error'
	$GLOBALS['_test_routes']      = $route_present ? array( '/redirection/v1/redirect' => array() ) : array();
	$GLOBALS['_test_rest_handler'] = static function ( WP_REST_Request $req ) {
		if ( 'GET' === $req->get_method() ) {
			$q        = $req->get_query_params();
			$filtered = $GLOBALS['_test_items'];
			if ( ! empty( $q['filterBy']['status'] ) ) {
				$filtered = array_values(
					array_filter(
						$filtered,
						static function ( $i ) use ( $q ) {
							return ( $i['status'] ?? 'enabled' ) === $q['filterBy']['status'];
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
			$page     = max( 1, (int) ( $q['page'] ?? 1 ) );
			$per_page = max( 1, (int) ( $q['per_page'] ?? 25 ) );
			$offset   = ( $page - 1 ) * $per_page;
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
				'url'         => $body['url'],
				'title'       => $body['title'] ?? '',
				'status'      => $body['status'] ?? 'enabled',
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
			$GLOBALS['_test_items'][] = $new;
			if ( 'items' === $GLOBALS['_test_post_mode'] ) {
				return new WP_REST_Response( array( 'items' => $GLOBALS['_test_items'], 'total' => count( $GLOBALS['_test_items'] ) ), 200 );
			}
			return new WP_REST_Response( array( 'item' => $new ), 200 );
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
			'status'      => 'enabled',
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
$err = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/a', 'target_url' => '/b', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirection_unavailable' === $err->get_error_code(), 'create returns unavailable error' );

// 3. List redirects returns normalized items, total, and deterministic state_hash.
reset_state(
	array(
		make_item( 1, '/old-a', '/new-a' ),
		make_item( 2, '/old-b', '/new-b', array( 'status' => 'disabled', 'group_id' => 2 ) ),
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
$err = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/a', 'target_url' => '/b' ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_confirmation_required' === $err->get_error_code(), 'confirm required' );
$err = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/a', 'target_url' => '/b', 'confirm' => 'true' ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_confirmation_required' === $err->get_error_code(), 'confirm must be strict bool true' );
$dry = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/a', 'target_url' => '/b', 'dry_run' => true ) );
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
	$res = WPCMCP_Redirect_Abilities::create_redirect( $tc['input'] );
	assert_true( is_wp_error( $res ) && $tc['code'] === $res->get_error_code(), 'rejects ' . $tc['case'] );
}

// 6. Duplicate prevention (exact, case, trailing slash, disabled).
reset_state(
	array(
		make_item( 10, '/Old-Page/', '/new-page' ),
		make_item( 11, '/disabled-src', '/dest', array( 'status' => 'disabled' ) ),
	)
);
$err = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/Old-Page/', 'target_url' => '/other', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirect_duplicate' === $err->get_error_code(), 'blocks exact duplicate' );
assert_same( 409, $err->get_error_data()['status'], 'duplicate status 409' );
$err = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/old-page', 'target_url' => '/other', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirect_duplicate' === $err->get_error_code(), 'blocks case + trailing-slash duplicate' );
assert_same( 10, $err->get_error_data()['existing_id'], 'duplicate reports existing_id' );
$err = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/disabled-src', 'target_url' => '/other', 'confirm' => true ) );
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
$err = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/self', 'target_url' => '/self', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirect_loop' === $err->get_error_code(), 'blocks self-loop' );
$err = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/self-abs', 'target_url' => 'https://example.com/self-abs/', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirect_loop' === $err->get_error_code(), 'blocks self-loop via absolute site URL' );
$err = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/a', 'target_url' => '/b', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirect_loop' === $err->get_error_code(), 'blocks 3-node cycle /a->/b->/c->/a' );
$err = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/entry', 'target_url' => '/x', 'confirm' => true ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirect_loop' === $err->get_error_code(), 'blocks entering pre-existing cycle' );

// Non-looping chain and external target are allowed.
reset_state( array( make_item( 30, '/mid', '/final' ) ) );
$ok = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/start', 'target_url' => '/mid', 'dry_run' => true ) );
assert_true( ! is_wp_error( $ok ) && 'validated' === $ok['verification'], 'allows non-looping chain' );
$ext = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/go-ext', 'target_url' => 'https://other.example.org/landing', 'dry_run' => true ) );
assert_true( ! is_wp_error( $ext ) && 'validated' === $ext['verification'], 'allows external https target' );

// 8. Stale expected_state_hash rejected with 409.
reset_state( array( make_item( 1, '/old', '/new' ) ) );
$err = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/a', 'target_url' => '/b', 'confirm' => true, 'expected_state_hash' => str_repeat( '0', 64 ) ) );
assert_true( is_wp_error( $err ) && 'wpcmcp_redirect_state_conflict' === $err->get_error_code(), 'rejects stale expected_state_hash' );
assert_same( 409, $err->get_error_data()['status'], 'state conflict status 409' );

// 9. Happy path create with { item: ... } response, checkpoint, verification, and audit log.
reset_state( array( make_item( 1, '/existing', '/dest' ) ) );
$before = WPCMCP_Redirect_Abilities::list_redirects();
$res    = WPCMCP_Redirect_Abilities::create_redirect(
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

// 10. Happy path with { items: [...] } response shape.
reset_state();
$GLOBALS['_test_post_mode'] = 'items';
$res = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/legacy', 'target_url' => '/modern', 'confirm' => true ) );
assert_true( ! is_wp_error( $res ) && 'verified' === $res['verification'], 'handles items-array POST response' );

// 11. POST API error logs failed audit entry and returns WP_Error.
reset_state();
$GLOBALS['_test_post_mode'] = 'error';
$err = WPCMCP_Redirect_Abilities::create_redirect( array( 'url' => '/boom', 'target_url' => '/target', 'confirm' => true ) );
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

$total = $GLOBALS['_passed'] + $GLOBALS['_failed'];
echo "Redirects unit tests: {$GLOBALS['_passed']}/{$total} passed, {$GLOBALS['_failed']} failed.\n";
exit( $GLOBALS['_failed'] > 0 ? 1 : 0 );
