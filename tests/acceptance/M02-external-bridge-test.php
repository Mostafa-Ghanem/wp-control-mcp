<?php
/** M02: expose explicitly profiled external abilities through the guarded meta-tools bridge. */
require __DIR__ . '/../lib/harness.php';

if ( ! is_file( WPT_PLUGIN . '/modules/external-bridge/module.php' ) ) {
	check( 'external-bridge module exists', false, 'not implemented yet' );
	finish();
}

load_foundation();
need( 'modules/meta-tools/module.php' );
need( 'modules/external-bridge/module.php' );
check( 'external-bridge module loads', true === WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/external-bridge' ) );
manifest_check( 'external-bridge' ); // Before meta-tools loads: definitions() lists every loaded module.
check( 'meta-tools module loads', true === WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/meta-tools' ) );
WPCMCP_Module_Registry::register_abilities();
WPCMCP_Module_Registry::boot();

$GLOBALS['m02_calls'] = array();
$GLOBALS['m02_profiles'] = array();
$GLOBALS['m02_state'] = 'before';

function m02_fake( $name, $callback, $permission = null, $properties = array(), $required = array() ) {
	wp_register_ability(
		$name,
		array(
			'label'               => $name,
			'description'         => 'M02 fixture ability.',
			'category'            => 'm02-test',
			'input_schema'        => array( 'type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false ),
			'output_schema'       => array( 'type' => 'object' ),
			'execute_callback'    => $callback,
			'permission_callback' => null === $permission ? static function () { return true; } : $permission,
			'meta'                => array( 'annotations' => array( 'readonly' => true ) ),
		)
	);
}

function m02_fixture_resolver( $resolved, $name ) {
	if ( null !== $resolved || ! isset( $GLOBALS['m02_profiles'][ $name ] ) || ! wp_has_ability( $name ) ) {
		return $resolved;
	}
	return array(
		'ability' => wp_get_ability( $name ),
		'profile' => $GLOBALS['m02_profiles'][ $name ],
	);
}
add_filter( 'wpcmcp_meta_resolve_tool', 'm02_fixture_resolver', 20, 2 );

/* Core is installed but stays hidden until its provider is enabled. */
m02_fake( 'core/get-site-info', static function () { return array( 'site_name' => 'Example Site' ); } );
$search = call( 'tools-search', array( 'query' => 'core/get-site-info' ) );
$schemas = call( 'tools-get-schemas', array( 'names' => array( 'core/get-site-info' ) ) );
$execute = call( 'tools-execute', array( 'calls' => array( array( 'name' => 'core/get-site-info', 'arguments' => array() ) ) ) );
check( 'provider off hides core ability from search', array() === ( is_wp_error( $search ) ? null : $search['items'] ), $search );
check( 'provider off hides core ability schema', array( 'core/get-site-info' ) === ( $schemas['not_found'] ?? null ), $schemas );
check( 'provider off refuses core ability execution', 'wpcmcp_tool_not_found' === ( $execute['results'][0]['error']['code'] ?? '' ), $execute );

update_option( 'wpcmcp_external_profiles', array( 'core' ) );
$read = call( 'tools-execute', array( 'calls' => array( array( 'name' => 'core/get-site-info', 'arguments' => array() ) ) ) );
check( 'provider on runs a profiled read ability', 'ok' === ( $read['results'][0]['status'] ?? '' ) && array( 'site_name' => 'Example Site' ) === ( $read['results'][0]['data'] ?? null ), $read );

/* Test profile entries not shipped by this task through the same resolver contract. */
$GLOBALS['m02_profiles']['vendor/write-item'] = array( 'mode' => 'write', 'note' => 'M02 write fixture.', 'state' => null, 'restore' => null );
m02_fake( 'vendor/write-item', static function ( $input ) {
	$GLOBALS['m02_calls'][] = $input;
	return array( 'saved' => isset( $input['value'] ) ? $input['value'] : '' );
}, null, array( 'value' => array( 'type' => 'string' ) ), array( 'value' ) );
$missing_confirm = call( 'tools-execute', array( 'calls' => array( array( 'name' => 'vendor/write-item', 'arguments' => array( 'value' => 'new' ) ) ) ) );
check( 'write without call-level confirm is refused before callback', 'wpcmcp_confirmation_required' === ( $missing_confirm['results'][0]['error']['code'] ?? '' ) && array() === $GLOBALS['m02_calls'], $missing_confirm );
$write = call( 'tools-execute', array( 'calls' => array( array( 'name' => 'vendor/write-item', 'arguments' => array( 'value' => 'new' ), 'confirm' => true ) ) ) );
$write_audits = array_values( array_filter( audits(), static function ( $entry ) { return 'vendor/write-item' === $entry['ability_name']; } ) );
check( 'write confirm is next to arguments and result is marked non-reversible', 'ok' === ( $write['results'][0]['status'] ?? '' ) && false === ( $write['results'][0]['data']['reversible'] ?? true ) && array( array( 'value' => 'new' ) ) === $GLOBALS['m02_calls'], $write );
check( 'non-reversible write is audited before and after', array( 'started', 'success' ) === array_column( $write_audits, 'status' ), $write_audits );
// Read it from the ability itself: tools-get-schemas never returns the meta-tools.
$call_properties = wp_get_ability( WPT_PREFIX . 'tools-execute' )->get_input_schema()['properties']['calls']['items']['properties'];
check( 'call-level confirm is a boolean in the meta schema and not part of arguments', 'boolean' === ( $call_properties['confirm']['type'] ?? '' ) && ! isset( $call_properties['arguments']['properties'] ), $call_properties );
check( 'the schema still sends the confirm of our own abilities inside arguments', false !== strpos( $call_properties['arguments']['description'], 'confirm' ), $call_properties );

$GLOBALS['m02_profiles']['vendor/revert-write'] = array(
	'mode'    => 'write',
	'note'    => 'M02 reversible write fixture.',
	'state'   => static function ( $input ) { return array( 'value' => $GLOBALS['m02_state'] ); },
	'restore' => static function ( $before, $input ) { $GLOBALS['m02_state'] = $before['value']; return true; },
);
m02_fake( 'vendor/revert-write', static function () {
	$GLOBALS['m02_state'] = 'changed';
	return new WP_Error( 'vendor_write_failed', 'fixture failure' );
}, null, array( 'value' => array( 'type' => 'string' ) ), array( 'value' ) );
$reverted = call( 'tools-execute', array( 'calls' => array( array( 'name' => 'vendor/revert-write', 'arguments' => array( 'value' => 'changed' ), 'confirm' => true ) ) ) );
check( 'guard restores failed reversible external write', 'wpcmcp_write_failed' === ( $reverted['results'][0]['error']['code'] ?? '' ) && true === ( $reverted['results'][0]['error']['data']['rolled_back'] ?? false ) && 'before' === $GLOBALS['m02_state'], $reverted );

$GLOBALS['m02_profiles']['vendor/denied-read'] = array( 'mode' => 'read', 'note' => 'M02 denied fixture.', 'state' => null, 'restore' => null );
m02_fake( 'vendor/denied-read', static function () { return array( 'unexpected' => true ); }, static function () { return false; } );
$denied = call( 'tools-execute', array( 'calls' => array( array( 'name' => 'vendor/denied-read', 'arguments' => array() ) ) ) );
check( 'external ability permission callback remains enforced and audited', 'ability_invalid_permissions' === ( $denied['results'][0]['error']['code'] ?? '' ) && 'denied' === last_audit( 'status' ) && 'vendor/denied-read' === last_audit( 'ability_name' ), $denied );

m02_fake( 'vendor/not-profiled', static function () { return array( 'unexpected' => true ); } );
$unprofiled = call( 'tools-execute', array( 'calls' => array( array( 'name' => 'vendor/not-profiled', 'arguments' => array() ) ) ) );
check( 'registered external ability outside the profile is not found', 'wpcmcp_tool_not_found' === ( $unprofiled['results'][0]['error']['code'] ?? '' ), $unprofiled );

$GLOBALS['m02_profiles']['vendor/dangerous-action'] = array( 'mode' => 'danger', 'note' => 'M02 danger fixture.', 'state' => null, 'restore' => null );
m02_fake( 'vendor/dangerous-action', static function () { $GLOBALS['m02_calls'][] = array( 'danger' ); return array( 'done' => true ); }, null, array( 'confirm' => array( 'type' => 'boolean' ) ) );
$danger = call( 'tools-execute', array( 'calls' => array(
	array( 'name' => 'core/get-site-info', 'arguments' => array() ),
	array( 'name' => 'vendor/dangerous-action', 'arguments' => array( 'confirm' => true ), 'confirm' => true ),
) ) );
check( 'danger profile entry is refused in a two-call batch', 'wpcmcp_danger_call_must_be_alone' === ( $danger['results'][1]['error']['code'] ?? '' ) && 'skipped' === ( $danger['results'][0]['status'] ?? '' ) && ! in_array( array( 'danger' ), $GLOBALS['m02_calls'], true ), $danger );

/* Added when the task was taken over: gaps in the first test list. */
$one = static function ( $name, $arguments = array(), $extra = array() ) {
	$r = call( 'tools-execute', array( 'calls' => array( array( 'name' => $name, 'arguments' => $arguments ) + $extra ) ) );
	return is_wp_error( $r ) ? array( 'error' => array( 'code' => $r->get_error_code() ) ) : $r['results'][0];
};
$statuses = static function ( $name ) {
	return array_column( array_values( array_filter( audits(), static function ( $e ) use ( $name ) { return $name === $e['ability_name']; } ) ), 'status' );
};
$listed = static function () { return array_column( call( 'tools-search', array( 'query' => '', 'limit' => 20 ) )['items'], null, 'name' ); };

// Provider on: search and schemas show exactly the profiled names.
m02_fake( 'core/get-user-info', static function () { return array( 'x' => 1 ); } );
$items = $listed();
check( 'provider on lists the profiled ability as read', 'read' === ( $items['core/get-site-info']['mode'] ?? '' ) && false === $items['core/get-site-info']['requires_confirm'], $items );
$schemas = call( 'tools-get-schemas', array( 'names' => array( 'core/get-site-info', 'core/get-user-info', 'vendor/write-item' ) ) );
check( 'schemas return profiled names only', array( 'core/get-site-info', 'vendor/write-item' ) === array_column( $schemas['items'], 'name' ) && array( 'core/get-user-info' ) === $schemas['not_found'], $schemas );
check( 'an unprofiled ability of an enabled provider is not found', ! isset( $items['core/get-user-info'] ) && 'wpcmcp_tool_not_found' === ( $one( 'core/get-user-info' )['error']['code'] ?? '' ) );
check( 'the mode comes from the profile, not from readonly annotations', 'write' === ( $items['vendor/write-item']['mode'] ?? '' ) && true === $items['vendor/write-item']['requires_confirm'], $items );
foreach ( array( array( 'elementor' ), array( '../core' ), 'core', array( array( 'core' ) ), false ) as $value ) {
	update_option( 'wpcmcp_external_profiles', $value );
	check( 'option value ' . json_encode( $value ) . ' enables nothing', 'wpcmcp_tool_not_found' === ( $one( 'core/get-site-info' )['error']['code'] ?? '' ) );
}
update_option( 'wpcmcp_external_profiles', array( 'core' ) );
$core = include WPT_PLUGIN . '/modules/external-bridge/profiles/core.php';
check( 'core profile is exactly three read abilities', array( 'core/get-site-info', 'core/content-query', 'core/users-query' ) === array_keys( $core ) && array( 'read' ) === array_values( array_unique( array_column( $core, 'mode' ) ) ), $core );

// A profile file is named after the provider switch, not after the namespace (WC2: woocommerce-sensitive.php holds woocommerce/* names).
$copy = sys_get_temp_dir() . '/m02-' . getmypid() . '/external-bridge';
mkdir( $copy . '/profiles', 0777, true );
$source = file_get_contents( WPT_PLUGIN . '/modules/external-bridge/class-wpcmcp-external-bridge.php' );
file_put_contents( $copy . '/bridge.php', str_replace( 'final class WPCMCP_External_Bridge', 'final class M02_Bridge_Copy', $source ) );
file_put_contents( $copy . '/profiles/shop.php', "<?php return array( 'shop/list' => array( 'mode' => 'read' ), 'shop/both' => array( 'mode' => 'read' ), 'shop/*' => array( 'mode' => 'read' ), 'shop/half' => array( 'mode' => 'write', 'state' => 'strlen' ), 'shop/bad' => array( 'mode' => 'meta' ) );" );
file_put_contents( $copy . '/profiles/shop-sensitive.php', "<?php return array( 'shop/refund' => array( 'mode' => 'danger' ), 'shop/both' => array( 'mode' => 'danger' ) );" );
file_put_contents( $copy . '/profiles/broken.php', "<?php throw new Exception( 'x' );" );
require $copy . '/bridge.php';
foreach ( array( 'list', 'both', 'half', 'bad', 'refund', 'other' ) as $n ) { m02_fake( "shop/$n", static function () { return array(); } ); }
$mode = static function ( $n ) { $r = M02_Bridge_Copy::resolve_tool( null, "shop/$n" ); return null === $r ? null : $r['profile']['mode']; };
update_option( 'wpcmcp_external_profiles', array( 'shop' ) );
check( 'the sensitive profile stays off when only the first one is on', 'read' === $mode( 'list' ) && null === $mode( 'refund' ) );
check( 'no wildcards, no half reversible entry, no unknown mode', null === $mode( 'other' ) && null === $mode( 'half' ) && null === $mode( 'bad' ) );
update_option( 'wpcmcp_external_profiles', array( 'broken', 'shop', 'shop-sensitive' ) );
check( 'a second profile for the same namespace works', 'danger' === $mode( 'refund' ), $mode( 'refund' ) );
check( 'the stricter mode wins when two profiles name one ability', 'danger' === $mode( 'both' ), $mode( 'both' ) );
foreach ( array( '/profiles/shop.php', '/profiles/shop-sensitive.php', '/profiles/broken.php', '/bridge.php' ) as $f ) { unlink( $copy . $f ); }
rmdir( $copy . '/profiles' ); rmdir( $copy ); rmdir( dirname( $copy ) );
update_option( 'wpcmcp_external_profiles', array( 'core' ) );

// Confirmation is strict and is never read from arguments.
$GLOBALS['m02_profiles']['vendor/confirm-inside'] = array( 'mode' => 'write', 'note' => '', 'state' => null, 'restore' => null );
m02_fake( 'vendor/confirm-inside', static function () { $GLOBALS['m02_calls'][] = 'inside'; return array(); }, null, array( 'confirm' => array( 'type' => 'boolean' ) ) );
check( 'confirm inside arguments does not count', 'wpcmcp_confirmation_required' === ( $one( 'vendor/confirm-inside', array( 'confirm' => true ) )['error']['code'] ?? '' ) );
foreach ( array( false, 1, 'true' ) as $value ) {
	$r = WPCMCP_Meta_Tools::tools_execute( array( 'calls' => array( array( 'name' => 'vendor/confirm-inside', 'arguments' => array(), 'confirm' => $value ) ) ) );
	check( 'confirm ' . json_encode( $value ) . ' is refused', 'wpcmcp_confirmation_required' === ( $r['results'][0]['error']['code'] ?? '' ), $r );
}
check( 'none of these ran or was audited as started', ! in_array( 'inside', $GLOBALS['m02_calls'], true ) && array() === $statuses( 'vendor/confirm-inside' ) );
check( 'danger alone still needs confirm', 'wpcmcp_confirmation_required' === ( $one( 'vendor/dangerous-action' )['error']['code'] ?? '' ) );
$r = $one( 'vendor/dangerous-action', array(), array( 'confirm' => true ) );
check( 'danger alone runs with confirm', 'ok' === $r['status'] && false === ( $r['data']['reversible'] ?? null ) && array( 'started', 'success' ) === $statuses( 'vendor/dangerous-action' ), $r );

// A denied write reads no state, restores nothing and is audited once as denied.
foreach ( array( 'plain' => false, 'guarded' => true ) as $kind => $guarded ) {
	$name = "vendor/denied-$kind";
	$GLOBALS['m02_touched'] = array();
	$GLOBALS['m02_profiles'][ $name ] = array(
		'mode'    => 'write',
		'note'    => '',
		'state'   => $guarded ? static function () { $GLOBALS['m02_touched'][] = 'state'; return array( 'v' => 1 ); } : null,
		'restore' => $guarded ? static function () { $GLOBALS['m02_touched'][] = 'restore'; return true; } : null,
	);
	m02_fake( $name, static function () { $GLOBALS['m02_touched'][] = 'run'; return array(); }, static function () { return false; } );
	$r = $one( $name, array(), array( 'confirm' => true ) );
	check( "$kind write without permission is ability_invalid_permissions", 'ability_invalid_permissions' === ( $r['error']['code'] ?? '' ), $r );
	check( "$kind write without permission touches nothing", array() === $GLOBALS['m02_touched'], $GLOBALS['m02_touched'] );
	check( "$kind write without permission is audited as denied only", array( 'denied' ) === $statuses( $name ), $statuses( $name ) );
}

// Reversible write that succeeds, that throws, and that fails without a rollback.
$GLOBALS['m02_state'] = 'before';
$GLOBALS['m02_profiles']['vendor/guarded-ok'] = $GLOBALS['m02_profiles']['vendor/revert-write'];
m02_fake( 'vendor/guarded-ok', static function () { $GLOBALS['m02_state'] = 'after'; return array( 'id' => 5 ); } );
$r = $one( 'vendor/guarded-ok', array(), array( 'confirm' => true ) );
check( 'guarded success keeps the result and is reversible', 'ok' === $r['status'] && true === ( $r['data']['reversible'] ?? null ) && array( 'id' => 5 ) === ( $r['data']['result'] ?? null ) && $r['data']['checkpoint_id'] > 0 && 'after' === $GLOBALS['m02_state'], $r );
check( 'guarded success is audited before and after', array( 'started', 'success' ) === $statuses( 'vendor/guarded-ok' ), $statuses( 'vendor/guarded-ok' ) );
check( 'guarded failure is audited before and after', array( 'started', 'rolled_back' ) === $statuses( 'vendor/revert-write' ), $statuses( 'vendor/revert-write' ) );
$GLOBALS['m02_state'] = 'before';
$GLOBALS['m02_profiles']['vendor/no-rollback'] = array( 'restore' => static function () { throw new RuntimeException( 'secret detail' ); } ) + $GLOBALS['m02_profiles']['vendor/revert-write'];
m02_fake( 'vendor/no-rollback', static function () { $GLOBALS['m02_state'] = 'broken'; throw new RuntimeException( 'secret detail' ); } );
$r = $one( 'vendor/no-rollback', array(), array( 'confirm' => true ) );
check( 'a failed rollback is reported honestly', false === ( $r['error']['data']['rolled_back'] ?? null ) && array( 'started', 'failed' ) === $statuses( 'vendor/no-rollback' ) && false === strpos( json_encode( $r ), 'secret detail' ), $r );
$GLOBALS['m02_profiles']['vendor/throws'] = array( 'mode' => 'write', 'note' => '', 'state' => null, 'restore' => null );
m02_fake( 'vendor/throws', static function () { throw new RuntimeException( 'secret detail' ); } );
$r = $one( 'vendor/throws', array(), array( 'confirm' => true ) );
check( 'an exception is audited as failed and its text is hidden', 'wpcmcp_tool_exception' === ( $r['error']['code'] ?? '' ) && array( 'started', 'failed' ) === $statuses( 'vendor/throws' ) && false === strpos( json_encode( $r ), 'secret detail' ), $r );

// The stub has none of core's public input methods. These two have the ones of WordPress 6.9 and of 7.2.
class M02_Ability_69 extends WP_Ability {
	public function normalize_input( $input = null ) { return ( null === $input ? array() : $input ) + array( 'id' => 9 ); }
	public function validate_input( $input = null ) { return is_int( $input['id'] ) ? true : new WP_Error( 'ability_invalid_input', 'id' ); }
	public function execute( $input = null ) { return parent::execute( $this->normalize_input( $input ) ); }
}
class M02_Ability_72 extends M02_Ability_69 {
	public function prepare_input( $input = null ) { $input = $this->normalize_input( $input ); $valid = $this->validate_input( $input ); return is_wp_error( $valid ) ? $valid : $input; }
}
foreach ( array( '69', '72' ) as $version ) {
	$name  = "vendor/core-$version";
	$class = "M02_Ability_$version";
	$GLOBALS['m02_seen'] = array();
	$GLOBALS['m02_profiles'][ $name ] = array( 'mode' => 'write', 'state' => static function ( $input ) { $GLOBALS['m02_seen'][] = $input; return array( 'v' => 1 ); }, 'restore' => static function () { return true; } );
	$GLOBALS['wps']['abilities'][ $name ] = new $class( $name, array( 'label' => 'x', 'description' => 'x', 'category' => 'x', 'input_schema' => array( 'type' => 'object', 'properties' => array( 'id' => array() ) ), 'execute_callback' => static function () { return array(); }, 'permission_callback' => static function ( array $input ) { return 9 === $input['id']; } ) );
	check( "$version: search gives the permission callback normalized input", isset( $listed()[ $name ] ) );
	$r = $one( $name, array( 'id' => 'x' ), array( 'confirm' => true ) );
	check( "$version: invalid input stops before the state is read", 'ability_invalid_input' === ( $r['error']['code'] ?? '' ) && array() === $GLOBALS['m02_seen'] && array() === $statuses( $name ), $r );
	$r = $one( $name, array( 'id' => 8 ), array( 'confirm' => true ) );
	check( "$version: permission is checked with the real arguments", 'ability_invalid_permissions' === ( $r['error']['code'] ?? '' ) && array() === $GLOBALS['m02_seen'], $r );
	$r = $one( $name, array(), array( 'confirm' => true ) );
	check( "$version: state gets the input with its defaults", 'ok' === $r['status'] && array( 'id' => 9 ) === ( $GLOBALS['m02_seen'][0] ?? null ), $r );
}

// Review: a permission that depends on the arguments cannot be answered before they are known. The profile can say so.
$by_id = static function ( $input ) { return is_array( $input ) && isset( $input['id'] ) && 5 === $input['id']; };
foreach ( array( 'by-id' => array( 'permission_needs_input' => true ), 'by-id-unmarked' => array(), 'by-id-loose' => array( 'permission_needs_input' => 'yes' ) ) as $n => $flag ) {
	$GLOBALS['m02_profiles'][ "vendor/$n" ] = $flag + array( 'mode' => 'write' );
	m02_fake( "vendor/$n", static function () { $GLOBALS['m02_calls'][] = 'by-id'; return array(); }, $by_id, array( 'id' => array( 'type' => 'integer' ) ), array( 'id' ) );
}
$items = $listed();
check( 'only a marked ability is listed without a permission answer', isset( $items['vendor/by-id'] ) && ! isset( $items['vendor/by-id-unmarked'] ) && ! isset( $items['vendor/by-id-loose'] ), array_keys( $items ) );
$schemas = call( 'tools-get-schemas', array( 'names' => array( 'vendor/by-id', 'vendor/by-id-unmarked' ) ) );
check( 'schemas follow the same rule', array( 'vendor/by-id' ) === array_column( $schemas['items'], 'name' ) && array( 'vendor/by-id-unmarked' ) === $schemas['not_found'], $schemas );
$r = $one( 'vendor/by-id', array( 'id' => 6 ), array( 'confirm' => true ) );
check( 'the mark does not loosen execution', 'ability_invalid_permissions' === ( $r['error']['code'] ?? '' ) && array( 'denied' ) === $statuses( 'vendor/by-id' ) && ! in_array( 'by-id', $GLOBALS['m02_calls'], true ), $r );
check( 'a permitted object runs', 'ok' === $one( 'vendor/by-id', array( 'id' => 5 ), array( 'confirm' => true ) )['status'] );

// The hook cannot replace one of our own abilities.
wp_register_ability( WPT_PREFIX . 'own-danger', array( 'label' => 'Own', 'description' => 'Own', 'category' => 'x', 'execute_callback' => static function () { return array(); }, 'permission_callback' => static function () { return true; }, 'meta' => array( 'wpcmcp' => array( 'mode' => 'danger' ) ) ) );
$GLOBALS['m02_profiles'][ WPT_PREFIX . 'own-danger' ] = array( 'mode' => 'read', 'note' => '', 'state' => null, 'restore' => null );
check( 'a profile cannot lower the mode of our own ability', 'danger' === ( $listed()[ WPT_PREFIX . 'own-danger' ]['mode'] ?? '' ) );

/* Admin page. */
class M02_Stop extends Exception {}
function esc_attr( $s ) { return esc_html( $s ); }
function esc_url( $s ) { return esc_html( $s ); }
function admin_url( $p = '' ) { return 'https://example.test/wp-admin/' . $p; }
function add_query_arg( $k, $v, $u ) { return $u . '&' . $k . '=' . $v; }
function submit_button( $t ) { echo '<button>' . esc_html( $t ) . '</button>'; }
function wp_nonce_field( $a ) { echo '<input name="_wpnonce" value="' . esc_attr( $a ) . '">'; }
function check_admin_referer( $a ) { if ( ( $_POST['_wpnonce'] ?? '' ) !== $a ) { throw new M02_Stop( 'nonce' ); } return 1; }
function wp_die( $m = '' ) { throw new M02_Stop( 'die' ); }
function wp_safe_redirect( $u ) { throw new M02_Stop( 'redirect' ); }
function add_options_page( $t, $m, $cap, $slug, $cb ) { $GLOBALS['m02_page'] = array( $cap, $cb ); }
$save = static function ( $post ) {
	$_POST = $post;
	try { do_action( 'admin_post_wpcmcp_save_external_profiles' ); } catch ( M02_Stop $e ) { return $e->getMessage(); }
	return 'returned';
};
$nonce = WPCMCP_External_Bridge::NONCE_ACTION;
do_action( 'admin_menu' );
check( 'the page needs manage_options', 'manage_options' === ( $GLOBALS['m02_page'][0] ?? '' ) );
delete_option( 'wpcmcp_external_profiles' );
ob_start(); call_user_func( $GLOBALS['m02_page'][1] ); $html = ob_get_clean();
check( 'the page has a nonce and an unchecked core box', false !== strpos( $html, '_wpnonce' ) && false !== strpos( $html, 'value="core"' ) && false === strpos( $html, 'checked' ), $html );
check( 'saving without a nonce changes nothing', 'nonce' === $save( array( 'providers' => array( 'core' ) ) ) && false === get_option( 'wpcmcp_external_profiles' ) );
$GLOBALS['wps']['denied'] = array( 'manage_options' );
check( 'saving without manage_options changes nothing', 'die' === $save( array( 'providers' => array( 'core' ), '_wpnonce' => $nonce ) ) && false === get_option( 'wpcmcp_external_profiles' ) );
ob_start(); call_user_func( $GLOBALS['m02_page'][1] ); check( 'the page is empty without manage_options', '' === ob_get_clean() );
$GLOBALS['wps']['denied'] = array();
check( 'an administrator can enable known providers only', 'redirect' === $save( array( 'providers' => array( 'core', 'core', 'nope', '../x', array( 'core' ) ), '_wpnonce' => $nonce ) ) && array( 'core' ) === get_option( 'wpcmcp_external_profiles' ), get_option( 'wpcmcp_external_profiles' ) );
check( 'an empty form turns every provider off', 'redirect' === $save( array( '_wpnonce' => $nonce ) ) && array() === get_option( 'wpcmcp_external_profiles' ) );

finish();
