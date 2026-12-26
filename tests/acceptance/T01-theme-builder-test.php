<?php
/** T01: list Elementor Pro theme templates and bridge guarded condition writes. */
require __DIR__ . '/../lib/harness.php';

if ( ! is_file( WPT_PLUGIN . '/modules/theme-builder/module.php' ) ) {
	check( 'theme-builder module exists', false, 'not implemented yet' );
	finish();
}

load_foundation();
need( 'modules/theme-builder/module.php' );
need( 'modules/external-bridge/module.php' );
check( 'theme-builder module loads', true === WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/theme-builder' ) );
check( 'external-bridge module loads', true === WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/external-bridge' ) );
WPCMCP_Module_Registry::register_abilities();
WPCMCP_Module_Registry::boot();
manifest_check( 'theme-builder' );

check( 'Pro inactive returns a clear error', 'wpcmcp_elementor_pro_inactive' === code( call( 'site-part-list' ) ) );

eval( 'namespace ElementorPro\\Modules\\ThemeBuilder; final class Module { public static $instance; public $conditions_manager; public static function instance() { return self::$instance; } public function get_conditions_manager() { return $this->conditions_manager; } }' );

class T01_Conditions_Manager {
	public $winners = array();
	public $cache_rebuilds = 0;
	public function get_documents_for_location( $location ) { return isset( $this->winners[ $location ] ) ? $this->winners[ $location ] : array(); }
}

$conditions_manager = new T01_Conditions_Manager();
\ElementorPro\Modules\ThemeBuilder\Module::$instance = new \ElementorPro\Modules\ThemeBuilder\Module();
\ElementorPro\Modules\ThemeBuilder\Module::$instance->conditions_manager = $conditions_manager;

wps_post( 101, array( 'post_type' => 'elementor_library', 'post_status' => 'publish', 'post_title' => 'Primary Header' ) );
wps_post( 102, array( 'post_type' => 'elementor_library', 'post_status' => 'publish', 'post_title' => 'Second Header' ) );
wps_post( 103, array( 'post_type' => 'elementor_library', 'post_status' => 'draft', 'post_title' => 'Draft Footer' ) );
update_post_meta( 101, '_elementor_template_type', 'header' );
update_post_meta( 102, '_elementor_template_type', 'header' );
update_post_meta( 103, '_elementor_template_type', 'footer' );
$same_condition = array( array( 'type' => 'include', 'name' => 'general', 'sub_name' => 'entire_site' ) );
update_post_meta( 101, '_elementor_conditions', $same_condition );
update_post_meta( 102, '_elementor_conditions', $same_condition );
update_post_meta( 103, '_elementor_conditions', array() );
$conditions_manager->winners = array( 'header' => array( 101 ), 'footer' => array() );

$listed = call( 'site-part-list' );
$items  = is_array( $listed ) && isset( $listed['items'] ) ? $listed['items'] : array();
$by_id  = array_column( $items, null, 'id' );
$warnings = is_array( $listed ) && isset( $listed['warnings'] ) ? $listed['warnings'] : array();
$same_header_warning = false;
foreach ( $warnings as $warning ) {
	if ( isset( $warning['type'], $warning['template_ids'] ) && 'same_conditions' === $warning['type'] && array( 101, 102 ) === $warning['template_ids'] ) {
		$same_header_warning = true;
	}
}
check( 'two headers with the same condition produce a conflict warning', $same_header_warning, $listed );
check( 'site-part list returns type, status, conditions, and Elementor winner status', isset( $by_id[101] ) && 'header' === ( $by_id[101]['type'] ?? '' ) && 'publish' === ( $by_id[101]['status'] ?? '' ) && $same_condition === ( $by_id[101]['conditions'] ?? null ) && true === ( $by_id[101]['winner'] ?? null ), $listed );
check( 'site-part list includes drafts and reports a non-winning template', isset( $by_id[103] ) && 'draft' === ( $by_id[103]['status'] ?? '' ) && false === ( $by_id[103]['winner'] ?? null ), $listed );

update_option( 'wpcmcp_external_profiles', array( 'elementor' ) );
$manage_name = 'elementor/manage-site-parts';
wp_register_ability(
	$manage_name,
	array(
		'label'               => 'Manage Site Parts',
		'description'         => 'T01 fixture for Elementor Pro site-part conditions.',
		'category'            => 'elementor',
		'input_schema'        => array( 'type' => 'object', 'properties' => array( 'operations' => array( 'type' => 'array' ) ), 'required' => array( 'operations' ), 'additionalProperties' => false ),
		'output_schema'       => array( 'type' => 'object' ),
		'execute_callback'    => static function ( $input ) use ( $conditions_manager ) {
			$GLOBALS['t01_manage_calls'][] = $input;
			foreach ( $input['operations'] as $operation ) {
				if ( 'update' === ( $operation['action'] ?? '' ) && isset( $operation['conditions'] ) ) {
					update_post_meta( (int) $operation['post_id'], '_elementor_conditions', $operation['conditions'] );
					$conditions_manager->cache_rebuilds++;
				}
			}
			if ( ! empty( $GLOBALS['t01_fail_manage_once'] ) ) {
				$GLOBALS['t01_fail_manage_once'] = false;
				return new WP_Error( 'elementor_fixture_failure', 'Simulated post-update failure.' );
			}
			return array( 'status' => 'ok' );
		},
		'permission_callback' => static function () { return true; },
	)
);

$resolved = WPCMCP_External_Bridge::resolve_tool( null, $manage_name );
check( 'Elementor manage-site-parts is bridged as a write', is_array( $resolved ) && 'write' === ( $resolved['profile']['mode'] ?? '' ), $resolved );
$tool = $resolved;
$tool['mode'] = $resolved['profile']['mode'];
$GLOBALS['t01_manage_calls'] = array();
$GLOBALS['t01_fail_manage_once'] = true;
$before_cache_rebuilds = $conditions_manager->cache_rebuilds;
$write = WPCMCP_External_Bridge::execute(
	$tool,
	array( 'operations' => array( array( 'action' => 'update', 'post_id' => 101, 'conditions' => array( array( 'type' => 'include', 'name' => 'singular', 'sub_name' => 'post' ) ) ) ) ),
	true
);
check( 'failed condition update restores the old conditions and rebuilds the cache', 'wpcmcp_write_failed' === code( $write ) && true === err( $write, 'rolled_back' ) && $same_condition === get_post_meta( 101, '_elementor_conditions', true ) && $conditions_manager->cache_rebuilds >= $before_cache_rebuilds + 2, array( 'write' => code( $write ), 'rolled_back' => err( $write, 'rolled_back' ), 'conditions' => get_post_meta( 101, '_elementor_conditions', true ), 'cache_rebuilds' => $conditions_manager->cache_rebuilds ) );

$calls_before_delete = count( $GLOBALS['t01_manage_calls'] );
$delete = WPCMCP_External_Bridge::execute( $tool, array( 'operations' => array( array( 'action' => 'delete', 'post_id' => 101 ) ) ), true );
check( 'delete action is refused before Elementor runs', 'wpcmcp_elementor_delete_blocked' === code( $delete ) && $calls_before_delete === count( $GLOBALS['t01_manage_calls'] ), $delete );

finish();
