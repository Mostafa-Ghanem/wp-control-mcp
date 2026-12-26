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
check( 'meta-tools module loads', true === WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/meta-tools' ) );
check( 'external-bridge module loads', true === WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/external-bridge' ) );
WPCMCP_Module_Registry::register_abilities();
WPCMCP_Module_Registry::boot();
manifest_check( 'external-bridge' );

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
$execute_schema = call( 'tools-get-schemas', array( 'names' => array( 'grenada-wp-control/tools-execute' ) ) );
$call_properties = $execute_schema['items'][0]['input_schema']['properties']['calls']['items']['properties'] ?? array();
check( 'call-level confirm is in the meta schema and absent from arguments schema', isset( $call_properties['confirm'] ) && ! isset( $call_properties['arguments']['properties']['confirm'] ), $call_properties );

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

finish();
