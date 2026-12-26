<?php
/** F01: module registry, guarded writes, state checkpoints. Task: docs/tasks/F01.md */
require __DIR__ . '/../lib/harness.php';
load_foundation();
$tmp = sys_get_temp_dir() . '/wpcmcp-f01-' . getmypid(); mkdir( $tmp );
register_shutdown_function( static function () use ( $tmp ) { foreach ( glob( "$tmp/*/*" ) as $f ) { unlink( $f ); } foreach ( glob( "$tmp/*" ) as $d ) { rmdir( $d ); } rmdir( $tmp ); } );
function module( $slug, $abilities, $extra = '' ) {
	global $tmp; mkdir( "$tmp/$slug" );
	file_put_contents( "$tmp/$slug/module.php", '<?php return array( "slug" => ' . var_export( $slug, true ) . ', "files" => array(), "abilities" => static function () { return ' . var_export( $abilities, true ) . '; }' . $extra . ' );' );
	return "$tmp/$slug";
}
function ability( $o = array() ) {
	return $o + array( 'name' => 'demo-read', 'label' => 'Demo', 'description' => 'Demo ability', 'mode' => 'read', 'capability' => 'edit_pages', 'callback' => 'demo_callback', 'input_schema' => array( 'type' => 'object', 'properties' => array(), 'additionalProperties' => false ), 'output_schema' => array( 'type' => 'object' ) );
}
function demo_callback( $input = array() ) { return array( 'ran' => true ); }
$write_schema = WPCMCP_Guard::write_schema( array( 'id' => array( 'type' => 'integer' ) ), array( 'id' ) );
$R = 'WPCMCP_Module_Registry';

/* Registry. */
$R::reset();
check( 'a valid module loads', true === $R::load_module( module( 'good', array( ability(), ability( array( 'name' => 'demo-write', 'mode' => 'write', 'input_schema' => $write_schema ) ), ability( array( 'name' => 'demo-danger', 'mode' => 'danger', 'input_schema' => $write_schema ) ) ), ', "service_caps" => array( "edit_posts" ), "boot" => static function () { $GLOBALS["booted"] = true; }' ) ) );
$R::register_abilities(); $R::boot();
check( 'definitions are keyed by full name', array( WPT_PREFIX . 'demo-read', WPT_PREFIX . 'demo-write', WPT_PREFIX . 'demo-danger' ) === array_keys( $R::definitions() ), array_keys( $R::definitions() ) );
check( 'abilities are registered with the Abilities API', array( 'ran' => true ) === call( 'demo-read' ), call( 'demo-read' ) );
check( 'boot callback ran', ! empty( $GLOBALS['booted'] ) );
check( 'service capabilities are collected', array( 'edit_posts' ) === $R::service_caps(), $R::service_caps() );
$meta = array(); foreach ( array( 'read', 'write', 'danger' ) as $m ) { $meta[ $m ] = wp_get_ability( WPT_PREFIX . "demo-$m" )->get_meta(); }
check( 'read annotations', true === $meta['read']['annotations']['readonly'] && false === $meta['read']['annotations']['destructive'], $meta['read'] );
check( 'write is not readonly', false === $meta['write']['annotations']['readonly'] );
check( 'read and write are public to MCP', true === $meta['read']['mcp']['public'] && true === $meta['write']['mcp']['public'] );
check( 'danger is hidden from REST and from other MCP servers', false === $meta['danger']['public'] && false === $meta['danger']['show_in_rest'] && false === $meta['danger']['mcp']['public'] && true === $meta['danger']['annotations']['destructive'], $meta['danger'] );
check( 'mode is readable from ability meta', 'danger' === $meta['danger']['wpcmcp']['mode'] );
$GLOBALS['wps']['denied'] = array( 'edit_pages' );
check( 'the declared capability is enforced', 'ability_invalid_permissions' === code( call( 'demo-read' ) ) );
$GLOBALS['wps']['denied'] = array();
$bad = array(
	'no-capability'    => ability( array( 'name' => 'bad-one', 'capability' => '' ) ),
	'bad-mode'         => ability( array( 'name' => 'bad-one', 'mode' => 'whatever' ) ),
	'bad-callback'     => ability( array( 'name' => 'bad-one', 'callback' => 'no_such_function' ) ),
	'bad-name'         => ability( array( 'name' => 'Bad_Name' ) ),
	'write-no-confirm' => ability( array( 'name' => 'bad-one', 'mode' => 'write' ) ),
	'duplicate'        => ability(),
	'legacy-duplicate' => ability( array( 'name' => 'wordpress-get-page' ) ),
	'meta-elsewhere'   => ability( array( 'name' => 'bad-one', 'mode' => 'meta' ) ),
);
foreach ( $bad as $slug => $def ) {
	$count = count( $R::definitions() );
	check( "$slug is refused and nothing from that module is registered", is_wp_error( $R::load_module( module( $slug, array( ability( array( 'name' => "ok-$slug" ) ), $def ) ) ) ) && $count === count( $R::definitions() ) && isset( $R::errors()[ $slug ] ) );
}
foreach ( array( 'manage_options', 'wpcmcp_execute_code', 'wpcmcp_manage_backups', 'unfiltered_html', 'edit_users' ) as $cap ) {
	check( "a module cannot give the service role $cap", is_wp_error( $R::load_module( module( "caps-$cap", array( ability( array( 'name' => 'caps-one' ) ) ), ', "service_caps" => array( "' . $cap . '" )' ) ) ) );
}
mkdir( "$tmp/throws" ); file_put_contents( "$tmp/throws/module.php", '<?php throw new RuntimeException( "boom" );' );
check( 'a module that throws does not break the site', is_wp_error( $R::load_module( "$tmp/throws" ) ) );
$R::reset(); $R::load_all( $tmp );
check( 'load_all keeps going past broken modules', isset( $R::definitions()[ WPT_PREFIX . 'demo-read' ] ) && isset( $R::errors()['throws'] ), array_keys( $R::definitions() ) );

/* State hash and schema. */
$G = 'WPCMCP_Guard';
check( 'state hash ignores key order at every level', $G::state_hash( array( 'a' => 1, 'b' => array( 'x' => 1, 'y' => 2 ) ) ) === $G::state_hash( array( 'b' => array( 'y' => 2, 'x' => 1 ), 'a' => 1 ) ) );
check( 'state hash keeps list order and types', $G::state_hash( array( 1, 2 ) ) !== $G::state_hash( array( 2, 1 ) ) && $G::state_hash( array( 'a' => 1 ) ) !== $G::state_hash( array( 'a' => '1' ) ) );
check( 'write schema adds the three guard fields', array( 'confirm', 'dry_run', 'expected_state_hash', 'id' ) === ( static function ( $p ) { $k = array_keys( $p ); sort( $k ); return $k; } )( $write_schema['properties'] ) && false === $write_schema['additionalProperties'] && array( 'id' ) === $write_schema['required'] );

/* Guarded write. */
$store = array( 'title' => "Say \"hi\" \\ عربي" ); $log = array();
function write( $input, $over = array() ) {
	global $store, $log;
	return WPCMCP_Guard::run_write( $over + array(
		'ability' => 'demo-write', 'operation' => 'update', 'resource_type' => 'demo', 'resource_id' => '12', 'input' => $input,
		'read'    => static function () { global $store, $log; $log[] = 'read'; return $store; },
		'apply'   => static function ( $before ) { global $store, $log; $log[] = 'apply'; $store['title'] = 'New'; return true; },
		'verify'  => static function ( $after, $before ) { global $log; $log[] = 'verify'; return 'New' === $after['title'] ? true : new WP_Error( 'mismatch', 'x' ); },
		'restore' => static function ( $before ) { global $store, $log; $log[] = 'restore'; $store = $before; return true; },
	) );
}
$original = $store; $hash = $G::state_hash( $store );
foreach ( array( array(), array( 'confirm' => false ), array( 'confirm' => 1 ), array( 'confirm' => 'true' ) ) as $i ) { check( 'strict confirm=true is required', 'wpcmcp_confirmation_required' === code( write( $i ) ) ); }
check( 'expected_state_hash is required', 'wpcmcp_state_hash_required' === code( write( array( 'confirm' => true ) ) ) );
$r = write( array( 'confirm' => true, 'expected_state_hash' => 'stale' ) );
check( 'a stale hash is refused with the current one', 'wpcmcp_edit_conflict' === code( $r ) && 409 === err( $r, 'status' ) && $hash === err( $r, 'current_state_hash' ), $r );
check( 'nothing was applied by refused calls', ! in_array( 'apply', $log, true ) );
$r = write( array( 'dry_run' => true ) );
check( 'dry_run reports the hash and changes nothing', ! is_wp_error( $r ) && false === $r['applied'] && true === $r['dry_run'] && $hash === $r['state_hash'] && $original === $store && 0 === $r['checkpoint_id'], $r );
$r = write( array( 'dry_run' => true, 'confirm' => true, 'expected_state_hash' => $hash ) );
check( 'dry_run wins over confirm', ! is_wp_error( $r ) && false === $r['applied'] && $original === $store );
$log = array(); $r = write( array( 'confirm' => true, 'expected_state_hash' => $hash ) );
check( 'success', ! is_wp_error( $r ) && true === $r['applied'] && 'New' === $store['title'] && $r['state_hash'] === $G::state_hash( $store ), $r );
check( 'order is read, apply, read, verify', array( 'read', 'apply', 'read', 'verify' ) === $log, $log );
$cp = is_wp_error( $r ) ? 0 : $r['checkpoint_id'];
check( 'success is audited with the checkpoint', 'success' === last_audit( 'status' ) && $cp > 0 && $cp === last_audit( 'checkpoint_id' ) && $r['audit_request_id'] === last_audit( 'id' ) );
check( 'the checkpoint returns the exact earlier state', $original === WPCMCP_State_Checkpoint::load( $cp, 'demo', '12' ), WPCMCP_State_Checkpoint::load( $cp, 'demo', '12' ) );
check( 'a checkpoint cannot be loaded for another resource', 'wpcmcp_state_checkpoint_mismatch' === code( WPCMCP_State_Checkpoint::load( $cp, 'demo', '13' ) ) );
check( 'a missing checkpoint is an error', 'wpcmcp_state_checkpoint_missing' === code( WPCMCP_State_Checkpoint::load( 999999, 'demo', '12' ) ) );
$fail = static function ( $over ) { global $store, $original; $store = $original; return write( array( 'confirm' => true, 'expected_state_hash' => WPCMCP_Guard::state_hash( $store ) ), $over ); };
$cases = array(
	'verify fails'   => array( 'verify' => static function () { return new WP_Error( 'mismatch', 'x' ); } ),
	'apply errors'   => array( 'apply' => static function () { $GLOBALS['store']['title'] = 'half'; return new WP_Error( 'half_done', 'x' ); } ),
	'apply throws'   => array( 'apply' => static function () { $GLOBALS['store']['title'] = 'half'; throw new RuntimeException( 'secret detail' ); } ),
);
foreach ( $cases as $name => $over ) {
	$r = $fail( $over );
	check( "$name: rolled back", 'wpcmcp_write_failed' === code( $r ) && true === err( $r, 'rolled_back' ) && $original === $store && 'rolled_back' === last_audit( 'status' ) && err( $r, 'checkpoint_id' ) > 0, $r );
}
check( 'an exception message is not shown to the client', false === strpos( $r->get_error_message(), 'secret detail' ) );
$r = $fail( $cases['verify fails'] + array( 'restore' => static function () { return true; } ) );
check( 'a restore that did not restore is reported as failed', false === err( $r, 'rolled_back' ) && 'failed' === last_audit( 'status' ), $r );
$r = $fail( $cases['verify fails'] + array( 'restore' => static function ( $before ) { $GLOBALS['store'] = array( 'title' => $before['title'], 'id' => 99 ); return array( 'id_changes' => array( 5 => 99 ) ); }, 'same' => static function ( $now, $before ) { return $now['title'] === $before['title']; } ) );
check( 'same() decides when a correct restore cannot be identical', true === err( $r, 'rolled_back' ) && array( 'id_changes' => array( 5 => 99 ) ) === err( $r, 'restore_info' ) && 'rolled_back' === last_audit( 'status' ), $r );
$r = $fail( $cases['verify fails'] + array( 'restore' => static function () { return true; }, 'same' => static function () { return false; } ) );
check( 'same() can also say the restore failed', false === err( $r, 'rolled_back' ), $r );
$GLOBALS['wps']['fail_insert'] = 'wpcmcp_state_cp'; $log = array(); $r = $fail( array() );
check( 'no checkpoint means no write', 'wpcmcp_checkpoint_failed' === code( $r ) && ! in_array( 'apply', $log, true ) && $original === $store, $r );
$GLOBALS['wps']['fail_insert'] = '';
$r = write( array( 'dry_run' => true ), array( 'read' => static function () { return new WP_Error( 'wpcmcp_forbidden', 'no', array( 'status' => 403 ) ); } ) );
check( 'a read refusal is passed through', 'wpcmcp_forbidden' === code( $r ) );
for ( $i = 0; $i < 13; $i++ ) { WPCMCP_State_Checkpoint::create( 'prune', '1', 'demo', array( 'i' => $i ) ); }
WPCMCP_State_Checkpoint::create( 'prune', '2', 'demo', array( 'i' => 0 ) );
$kept = array( '1' => 0, '2' => 0 ); foreach ( $GLOBALS['wps']['posts'] as $p ) { if ( 'wpcmcp_state_cp' === $p->post_type ) { $s = json_decode( get_post_meta( $p->ID, '_wpcmcp_state', true ), true ); if ( 'prune' === $s['resource_type'] ) { $kept[ $s['resource_id'] ]++; } } }
check( 'ten checkpoints are kept per resource', array( '1' => 10, '2' => 1 ) === $kept, $kept );
finish();
