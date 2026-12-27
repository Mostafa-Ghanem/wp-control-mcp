<?php
/** M01: tools-search, tools-get-schemas, tools-execute on their own MCP server. Task: docs/tasks/M01.md */
require __DIR__ . '/../lib/harness.php';
eval( 'namespace WP\MCP\Core; class McpAdapter {} ' ); eval( 'namespace WP\MCP\Transport; class HttpTransport {}' );
eval( 'namespace WP\MCP\Infrastructure\ErrorHandling; class ErrorLogMcpErrorHandler {}' ); eval( 'namespace WP\MCP\Infrastructure\Observability; class NullMcpObservabilityHandler {}' );
define( 'WPCMCP_VERSION', 'test' );
load_module( 'meta-tools' ); manifest_check( 'meta-tools' );
$ran = array(); $annot = array( 'readonly' => true, 'destructive' => false, 'idempotent' => true );
function fake( $name, $label, $desc, $mode, $cap, $cb, $props = array(), $required = array(), $prefix = WPT_PREFIX ) {
	wp_register_ability( $prefix . $name, array( 'label' => $label, 'description' => $desc, 'category' => 'grenada-wp-control', 'input_schema' => array( 'type' => 'object', 'properties' => $props, 'required' => $required, 'additionalProperties' => false ), 'output_schema' => array( 'type' => 'object' ),
		'execute_callback' => static function ( $i ) use ( $name, $cb ) { $GLOBALS['ran'][] = $name; return $cb( $i ); }, 'permission_callback' => static function () use ( $cap ) { return current_user_can( $cap ); },
		'meta' => array( 'mcp' => array( 'public' => 'danger' !== $mode ), 'annotations' => array( 'readonly' => 'read' === $mode ), 'wpcmcp' => array( 'mode' => $mode ) ) ) );
}
$ok = static function ( $i ) { return array( 'echo' => $i ); };
fake( 'menu-list', 'List Menus', 'List navigation menus', 'read', 'cap_a', $ok );
fake( 'menu-update-item', 'Update Menu Item', 'Change one navigation entry', 'write', 'cap_a', static function ( $i ) { return true === ( $i['confirm'] ?? null ) ? array( 'applied' => true ) : new WP_Error( 'wpcmcp_confirmation_required', 'confirm', array( 'status' => 400 ) ); }, array( 'confirm' => array( 'type' => 'boolean' ), 'id' => array( 'type' => 'integer' ) ), array( 'id' ) );
fake( 'page-conflict', 'Conflict', 'Always conflicts', 'write', 'cap_a', static function () { return new WP_Error( 'wpcmcp_edit_conflict', 'stale', array( 'status' => 409, 'current_state_hash' => 'abc' ) ); }, array( 'confirm' => array( 'type' => 'boolean' ) ) );
fake( 'code-run-php', 'Run PHP', 'Danger', 'danger', 'cap_a', $ok, array( 'confirm' => array( 'type' => 'boolean' ) ) );
fake( 'throws-one', 'Throws', 'Throws', 'read', 'cap_a', static function () { throw new RuntimeException( 'secret detail' ); } );
fake( 'other-plugin', 'Menu thing', 'menu', 'read', 'cap_a', $ok, array(), array(), 'someone-else/' );
// An ability registered the old way: no wpcmcp meta, only annotations.
wp_register_ability( WPT_PREFIX . 'legacy-write', array( 'label' => 'Legacy', 'description' => 'Old style write', 'category' => 'x', 'input_schema' => array( 'type' => 'object', 'properties' => array( 'confirm_live' => array( 'type' => 'boolean' ) ) ), 'execute_callback' => $ok, 'permission_callback' => static function () { return current_user_can( 'cap_a' ); }, 'meta' => array( 'annotations' => array( 'readonly' => false ) ) ) );

/* Server. */
$adapter = new class() { public $a = array(); public function create_server( ...$x ) { $this->a[] = $x; return $this; } };
do_action( 'mcp_adapter_init', $adapter ); $s = isset( $adapter->a[0] ) ? $adapter->a[0] : array_fill( 0, 13, null );
check( 'one extra server at wp-control-mcp/meta', 1 === count( $adapter->a ) && 'grenada-wp-control-meta' === $s[0] && 'wp-control-mcp' === $s[1] && 'meta' === $s[2], $s );
check( 'it exposes exactly three tools', array( WPT_PREFIX . 'tools-search', WPT_PREFIX . 'tools-get-schemas', WPT_PREFIX . 'tools-execute' ) === $s[9], $s[9] );
check( 'transport needs a logged-in user with edit_pages', is_callable( $s[12] ) && true === $s[12]() );
$GLOBALS['wps']['denied'] = array( 'edit_pages' ); check( 'transport refuses without edit_pages', is_callable( $s[12] ) && 403 === err( $s[12](), 'status' ) ); $GLOBALS['wps']['denied'] = array();
$GLOBALS['wps']['user'] = 0; check( 'transport refuses anonymous', is_callable( $s[12] ) && 401 === err( $s[12](), 'status' ) ); $GLOBALS['wps']['user'] = 7;

/* Search. */
$names = static function ( $r ) { return is_wp_error( $r ) ? $r->get_error_code() : array_column( $r['items'], 'name' ); };
$r = call( 'tools-search', array( 'query' => 'update menu' ) );
check( 'best match first', WPT_PREFIX . 'menu-update-item' === ( $names( $r )[0] ?? '' ), $names( $r ) );
$item = is_wp_error( $r ) ? array() : $r['items'][0]; ksort( $item );
check( 'search items are small: no schemas', array( 'description', 'label', 'mode', 'name', 'requires_confirm' ) === array_keys( $item ) && 'write' === $item['mode'] && true === $item['requires_confirm'], $item );
check( 'other plugins are not listed', ! in_array( 'someone-else/other-plugin', $names( $r ), true ) );
$all = call( 'tools-search', array( 'query' => '', 'limit' => 20 ) );
check( 'an empty query lists everything callable, sorted by name', $names( $all ) === ( static function ( $a ) { sort( $a ); return $a; } )( $names( $all ) ) && in_array( WPT_PREFIX . 'legacy-write', $names( $all ), true ), $names( $all ) );
check( 'meta-tools do not list themselves', ! in_array( WPT_PREFIX . 'tools-execute', $names( $all ), true ) );
check( 'limit and total', 1 === count( $names( call( 'tools-search', array( 'query' => '', 'limit' => 1 ) ) ) ) && 6 === ( call( 'tools-search', array( 'query' => '', 'limit' => 1 ) )['total'] ?? 0 ), $all );
check( 'an unmatched query returns nothing', array() === $names( call( 'tools-search', array( 'query' => 'zzzz' ) ) ) );
$GLOBALS['wps']['denied'] = array( 'cap_a' );
check( 'tools the user may not run are not listed', array() === $names( call( 'tools-search', array( 'query' => '' ) ) ) );
check( 'schemas of forbidden tools are not returned', array( WPT_PREFIX . 'menu-list' ) === ( call( 'tools-get-schemas', array( 'names' => array( WPT_PREFIX . 'menu-list' ) ) )['not_found'] ?? null ) );
$ran = array(); $x = call( 'tools-execute', array( 'calls' => array( array( 'name' => WPT_PREFIX . 'menu-list', 'arguments' => array() ) ) ) );
check( "execute enforces the ability's own permission", array() === $ran && 'ability_invalid_permissions' === ( $x['results'][0]['error']['code'] ?? '' ), $x );
check( 'a refused call is audited', 'denied' === last_audit( 'status' ) && WPT_PREFIX . 'menu-list' === last_audit( 'resource_id' ) );
$GLOBALS['wps']['denied'] = array();

/* Schemas. */
$g = call( 'tools-get-schemas', array( 'names' => array( WPT_PREFIX . 'menu-update-item', WPT_PREFIX . 'nope', 'someone-else/other-plugin' ) ) );
check( 'schemas come back in full', array( 'id' ) === ( $g['items'][0]['input_schema']['required'] ?? null ) && 'write' === $g['items'][0]['mode'], $g );
check( 'unknown and foreign names are listed as not found', array( WPT_PREFIX . 'nope', 'someone-else/other-plugin' ) === ( $g['not_found'] ?? null ) );
check( 'at most 20 schemas', 'ability_invalid_input' === code( call( 'tools-get-schemas', array( 'names' => array_fill( 0, 21, 'x/y' ) ) ) ) );

/* Execute. */
$run = static function ( $calls, $extra = array() ) { $GLOBALS['ran'] = array(); return call( 'tools-execute', array( 'calls' => array_map( static function ( $c ) { return array( 'name' => false === strpos( $c[0], '/' ) ? WPT_PREFIX . $c[0] : $c[0], 'arguments' => $c[1] ); }, $calls ) ) + $extra ); };
$status = static function ( $r ) { return is_wp_error( $r ) ? $r->get_error_code() : array_column( $r['results'], 'status' ); };
$r = $run( array( array( 'menu-list', array() ), array( 'menu-update-item', array( 'id' => 3, 'confirm' => true ) ) ) );
check( 'several calls run in order', array( 'ok', 'ok' ) === $status( $r ) && array( 'menu-list', 'menu-update-item' ) === $ran && array( 'applied' => true ) === $r['results'][1]['data'], $r );
check( 'counts', 2 === ( $r['executed'] ?? 0 ) && 0 === $r['failed'] && 0 === $r['skipped'] );
$r = $run( array( array( 'menu-update-item', array( 'id' => 3 ) ), array( 'menu-list', array() ) ) );
check( 'the ability still demands its own confirm, and the batch stops', array( 'error', 'skipped' ) === $status( $r ) && 'wpcmcp_confirmation_required' === $r['results'][0]['error']['code'] && array( 'menu-update-item' ) === $ran, $r );
$r = $run( array( array( 'menu-update-item', array( 'id' => 3 ) ), array( 'menu-list', array() ) ), array( 'stop_on_error' => false ) );
check( 'stop_on_error=false continues', array( 'error', 'ok' ) === $status( $r ), $r );
check( 'a batch-level confirm does not exist', 'ability_invalid_input' === code( $run( array( array( 'menu-list', array() ) ), array( 'confirm' => true ) ) ) );
$r = $run( array( array( 'page-conflict', array( 'confirm' => true ) ) ) );
check( 'error code, status and data survive', 409 === ( $r['results'][0]['error']['data']['status'] ?? 0 ) && 'abc' === $r['results'][0]['error']['data']['current_state_hash'], $r );
$r = $run( array( array( 'menu-update-item', array( 'id' => 'x' ) ) ) ); check( 'arguments are validated by the ability schema', 'ability_invalid_input' === ( $r['results'][0]['error']['code'] ?? '' ) && array() === $ran, $r );
foreach ( array( 'nope', 'tools-execute', 'tools-search', 'someone-else/other-plugin' ) as $n ) {
	$r = $run( array( array( 'menu-list', array() ), array( $n, array() ) ) );
	check( "$n cannot be called, and nothing in that batch runs", array( 'skipped', 'error' ) === $status( $r ) && 'wpcmcp_tool_not_found' === $r['results'][1]['error']['code'] && array() === $ran, $r );
}
$r = $run( array( array( 'menu-list', array() ), array( 'code-run-php', array( 'confirm' => true ) ) ) );
check( 'a danger tool cannot share a batch', array( 'skipped', 'error' ) === $status( $r ) && 'wpcmcp_danger_call_must_be_alone' === $r['results'][1]['error']['code'] && array() === $ran, $r );
check( 'a danger tool can run alone', array( 'ok' ) === $status( $run( array( array( 'code-run-php', array( 'confirm' => true ) ) ) ) ) );
$r = $run( array( array( 'throws-one', array() ), array( 'menu-list', array() ) ), array( 'stop_on_error' => false ) );
check( 'an exception becomes an error without its message', array( 'error', 'ok' ) === $status( $r ) && 'wpcmcp_tool_exception' === $r['results'][0]['error']['code'] && false === strpos( json_encode( $r ), 'secret detail' ), $r );
check( 'batch size is limited to 1-20', 'ability_invalid_input' === code( $run( array() ) ) && 'ability_invalid_input' === code( $run( array_fill( 0, 21, array( 'menu-list', array() ) ) ) ) );

/* Found in review against WordPress 7.0+ core and MCP Adapter 0.7.4. */
// Core 7.0+ catches the exception itself and puts its text in the error message.
fake( 'throws-core', 'Core throws', 'Throws', 'read', 'cap_a', static function () { return new WP_Error( 'ability_callback_exception', 'Ability callback threw an exception: secret detail', array( 'exception_message' => 'secret detail' ) ); } );
$r = $run( array( array( 'throws-core', array() ) ) );
check( 'an exception caught by core does not reach the client either', 'wpcmcp_tool_exception' === ( $r['results'][0]['error']['code'] ?? '' ) && false === strpos( json_encode( $r ), 'secret detail' ), $r );
// REST schemas accept 1 and "true" as booleans and core does not convert them. Only a clear false may continue.
$two = array( 'calls' => array( array( 'name' => WPT_PREFIX . 'page-conflict', 'arguments' => array( 'confirm' => true ) ), array( 'name' => WPT_PREFIX . 'menu-list', 'arguments' => array() ) ) );
foreach ( array( 1, '1', 'true', 'TRUE' ) as $v ) { $ran = array(); $r = WPCMCP_Meta_Tools::tools_execute( $two + array( 'stop_on_error' => $v ) ); check( 'stop_on_error ' . json_encode( $v ) . ' stops the batch', array( 'error', 'skipped' ) === $status( $r ) && array( 'page-conflict' ) === $ran, $r ); }
foreach ( array( 0, '0', 'false' ) as $v ) { $r = WPCMCP_Meta_Tools::tools_execute( $two + array( 'stop_on_error' => $v ) ); check( 'stop_on_error ' . json_encode( $v ) . ' continues', array( 'error', 'ok' ) === $status( $r ), $r ); }
check( 'every call in a batch is checked on its own', ( static function () use ( $run, $status ) { $GLOBALS['wps']['denied'] = array( 'cap_b' ); fake( 'needs-b', 'B', 'B', 'write', 'cap_b', static function () { return array(); } ); $r = $run( array( array( 'menu-list', array() ), array( 'needs-b', array() ), array( 'menu-list', array() ) ) ); $GLOBALS['wps']['denied'] = array(); return array( 'ok', 'error', 'skipped' ) === $status( $r ) && array( 'menu-list' ) === $GLOBALS['ran'] && WPT_PREFIX . 'needs-b' === last_audit( 'resource_id' ); } )() );
$m = wp_get_ability( WPT_PREFIX . 'tools-execute' )->get_meta();
check( 'tools-execute is announced as destructive, because it can run danger tools', true === $m['annotations']['destructive'] && false === $m['annotations']['readonly'], $m );
foreach ( array( 'tools-search', 'tools-get-schemas', 'tools-execute' ) as $n ) { $m = wp_get_ability( WPT_PREFIX . $n )->get_meta(); check( "$n is hidden from REST and other MCP servers", false === $m['public'] && false === $m['show_in_rest'] && false === $m['mcp']['public'], $m ); }
// Search in other scripts, and words that match in different fields.
check( 'a query without a match in another script does not list everything', array() === $names( call( 'tools-search', array( 'query' => 'قائمة' ) ) ) && array() === $names( call( 'tools-search', array( 'query' => '???' ) ) ) );
fake( 'arabic-one', 'قائمة الموقع', 'x', 'read', 'cap_a', $ok );
check( 'an Arabic label is found', array( WPT_PREFIX . 'arabic-one' ) === $names( call( 'tools-search', array( 'query' => 'قائمة' ) ) ) );
check( 'words may match in different fields', array( WPT_PREFIX . 'menu-update-item' ) === $names( call( 'tools-search', array( 'query' => 'item entry' ) ) ), $names( call( 'tools-search', array( 'query' => 'item entry' ) ) ) );
// PHP writes an empty array as [], which is not a JSON Schema object.
$j = json_encode( call( 'tools-get-schemas', array( 'names' => array( WPT_PREFIX . 'menu-list', WPT_PREFIX . 'legacy-write' ) ) ) );
check( 'empty schema objects are sent as {}', false !== strpos( $j, '"properties":{}' ) && false === strpos( $j, '"properties":[]' ) && false !== strpos( $j, '"output_schema":{}' ), $j );
// An ability without an input schema only accepts null.
wp_register_ability( WPT_PREFIX . 'no-schema', array( 'label' => 'N', 'description' => 'N', 'category' => 'x', 'execute_callback' => static function () { return array( 'fine' => true ); }, 'permission_callback' => static function () { return true; }, 'meta' => array( 'annotations' => array( 'readonly' => true ) ) ) );
check( 'an ability without an input schema can run', array( 'ok' ) === $status( $run( array( array( 'no-schema', array() ) ) ) ) );
finish();
