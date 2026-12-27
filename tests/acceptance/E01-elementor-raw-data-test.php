<?php
/** E01: Elementor 4.3+ returns a skeleton without settings from elementor/get-page-structure. Task: docs/tasks/E01.md */
namespace Elementor {
	class Plugin { public static $instance; public $documents; public $kits_manager; }
}
namespace Elementor\Core\Files\CSS {
	class Post { public static function create( $id ) { return new self(); } public function update() {} public function delete() {} }
}
namespace {
	require __DIR__ . '/../lib/harness.php';
	define( 'ELEMENTOR_VERSION', '4.4.4' );
	foreach ( array( 'audit', 'elementor-checkpoint', 'page-support', 'read-abilities', 'elementor-support', 'elementor-read-abilities', 'elementor-write-abilities' ) as $f ) { need( "includes/class-wpcmcp-$f.php" ); }
	class Fake_Document {
		public $elements; public $saves = 0; public $autosave = false;
		public function get_elements_data() { return $this->elements; }
		public function is_built_with_elementor() { return true; }
		public function is_editable_by_current_user() { return true; }
		public function get_newer_autosave() { return $this->autosave; }
		public function save( $d ) { $this->saves++; $this->elements = $d['elements']; return true; }
	}
	class Fake_Documents { public $doc; public function get( $id ) { return $this->doc; } }
	wps_post( 5, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_modified_gmt' => '2026-01-01 00:00:00' ) );
	$full = array( array( 'id' => 'sec1', 'elType' => 'container', 'settings' => array( 'gap' => '10' ), 'elements' => array(
		array( 'id' => 'w1', 'elType' => 'widget', 'widgetType' => 'heading', 'settings' => array( 'title' => 'Old title', 'size' => 'xl' ), 'elements' => array() ),
		array( 'id' => 'w2', 'elType' => 'widget', 'widgetType' => 'button', 'settings' => array( 'text' => 'Buy' ), 'elements' => array() ),
	) ) );
	$doc = new Fake_Document(); $doc->elements = $full;
	\Elementor\Plugin::$instance = new \Elementor\Plugin(); \Elementor\Plugin::$instance->documents = new Fake_Documents(); \Elementor\Plugin::$instance->documents->doc = $doc;
	// The real 4.4.4 prune_elements() keeps only these keys.
	function skeleton( $nodes ) { $o = array(); foreach ( $nodes as $n ) { $s = array_intersect_key( $n, array( 'id' => 1, 'elType' => 1, 'widgetType' => 1 ) ); if ( ! empty( $n['elements'] ) ) { $s['elements'] = skeleton( $n['elements'] ); } $o[] = $s; } return $o; }
	wp_register_ability( 'elementor/get-page-structure', array( 'label' => 'x', 'description' => 'x', 'category' => 'elementor', 'input_schema' => array( 'type' => 'object' ), 'permission_callback' => static function () { return true; }, 'execute_callback' => static function () use ( $doc ) { return array( 'elements' => skeleton( $doc->elements ), 'staged' => false ); } ) );

	$raw = WPCMCP_Elementor_Support::get_raw_data( 5 );
	check( 'raw data keeps widget settings while the Elementor ability is registered', $full === $raw, $raw );
	$t = WPCMCP_Elementor_Read_Abilities::get_widget_tree( array( 'page_id' => 5 ) );
	check( 'widget tree shows settings', false !== strpos( json_encode( $t ), 'Old title' ), $t );
	$in = array( 'page_id' => 5, 'widget_id' => 'w1', 'settings_patch' => array( 'title' => 'New title' ), 'expected_modified_gmt' => '2026-01-01 00:00:00', 'confirm_live' => true );
	$r = WPCMCP_Elementor_Write_Abilities::update_widget( $in );
	$want = $full; $want[0]['elements'][0]['settings']['title'] = 'New title';
	check( 'a widget can be updated again', ! is_wp_error( $r ) && true === $r['applied'], $r );
	check( 'every other setting on the page is kept', $want === $doc->elements, $doc->elements );
	$cp = is_wp_error( $r ) ? '' : get_post_meta( $r['checkpoint_id'], '_wpcmcp_snapshot', true );
	check( 'the checkpoint holds full settings', $full === ( json_decode( $cp, true )['elements'] ?? null ) );

	// Elementor's MCP stages edits to a published page in an autosave. Writing under it would be lost on publish.
	$doc->autosave = (object) array( 'ID' => 77 ); $doc->saves = 0; $before = $doc->elements;
	$r = WPCMCP_Elementor_Write_Abilities::update_widget( array( 'settings_patch' => array( 'title' => 'Third' ) ) + $in );
	check( 'a page with unpublished staged changes is refused', 'wpcmcp_elementor_staged_changes' === code( $r ) && 409 === err( $r, 'status' ) && 0 === $doc->saves && $before === $doc->elements, $r );
	$r = WPCMCP_Elementor_Write_Abilities::update_widget( array( 'dry_run' => true ) + $in );
	check( 'dry_run reports the staged changes too', 'wpcmcp_elementor_staged_changes' === code( $r ), $r );
	$doc->autosave = false;

	// The real get_newer_autosave() sees only the current user's autosave, so $doc->autosave stays false for these.
	function wp_get_post_revisions( $id, $args = array() ) {
		// Core returns nothing when revisions are off, unless check_enabled is false. Autosaves exist either way.
		if ( ! isset( $args['check_enabled'] ) || false !== $args['check_enabled'] ) { return array(); }
		return array_filter( $GLOBALS['wps']['posts'], static function ( $p ) use ( $id, $args ) { return 'revision' === $p->post_type && $id === $p->post_parent && ( ! isset( $args['name'] ) || $args['name'] === $p->post_name ); } );
	}
	$page_time = get_post( 5 )->post_modified_gmt; $in['expected_modified_gmt'] = $page_time;
	$autosave = array( 'post_type' => 'revision', 'post_status' => 'inherit', 'post_parent' => 5, 'post_author' => 9, 'post_name' => '5-autosave-v1' );
	wps_post( 78, array( 'post_modified_gmt' => '2099-01-01 00:00:00' ) + $autosave ); $doc->saves = 0; $before = $doc->elements;
	$r = WPCMCP_Elementor_Write_Abilities::update_widget( $in );
	check( "another user's newer autosave is refused", 'wpcmcp_elementor_staged_changes' === code( $r ) && 409 === err( $r, 'status' ) && 0 === $doc->saves && $before === $doc->elements, $r );
	$r = WPCMCP_Elementor_Write_Abilities::update_widget( array( 'dry_run' => true ) + $in );
	check( "dry_run reports another user's autosave too", 'wpcmcp_elementor_staged_changes' === code( $r ), $r );
	wps_post( 78, array( 'post_modified_gmt' => '2000-01-01 00:00:00' ) + $autosave );
	wps_post( 79, array( 'post_modified_gmt' => '2099-01-01 00:00:00', 'post_name' => '5-revision-v1' ) + $autosave );
	$r = WPCMCP_Elementor_Write_Abilities::update_widget( array( 'dry_run' => true ) + $in );
	check( 'an older autosave or a normal revision does not block', ! is_wp_error( $r ) && 'validated' === $r['verification'], $r );
	\Elementor\Plugin::$instance->documents->doc = null;
	check( 'a missing document is still an error', is_wp_error( WPCMCP_Elementor_Support::get_raw_data( 5 ) ) );
	finish();
}
