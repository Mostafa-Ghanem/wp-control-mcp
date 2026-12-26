<?php
/** FO1: form-list, form-entry-list, form-entry-get. Task: docs/tasks/FO1.md. */
require __DIR__ . '/../lib/harness.php';

class WPT_FO1_Elementor_Query {
	public static function get_instance() { return new self(); }

	public function get_submissions( $args = array() ) {
		$rows     = isset( $GLOBALS['fo1_submissions'] ) ? $GLOBALS['fo1_submissions'] : array();
		$per_page = isset( $args['per_page'] ) ? (int) $args['per_page'] : 10;
		$page     = isset( $args['page'] ) ? (int) $args['page'] : 1;
		$total    = count( $rows );
		return array(
			'data' => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
			'meta' => array( 'pagination' => array( 'current_page' => $page, 'per_page' => $per_page, 'total' => $total, 'last_page' => max( 1, (int) ceil( $total / $per_page ) ) ) ),
		);
	}

	public function get_submission( $id, $with_meta = false, $with_form_fields = false ) {
		foreach ( isset( $GLOBALS['fo1_submissions'] ) ? $GLOBALS['fo1_submissions'] : array() as $row ) {
			if ( (int) $row['id'] === (int) $id ) { return array( 'data' => $row ); }
		}
		return null;
	}
}

load_module( 'forms-read' );
manifest_check( 'forms-read' );

$r = call( 'form-list' );
check( 'no form plugin returns a clear error', 'wpcmcp_forms_unavailable' === code( $r ) && 409 === err( $r, 'status' ), $r );

class_alias( 'WPT_FO1_Elementor_Query', 'ElementorPro\\Modules\\Forms\\Submissions\\Database\\Query' );
$w = &$GLOBALS['wps'];
wps_post( 41, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Contact' ) );
update_post_meta( 41, '_elementor_data', wp_json_encode( array( array( 'id' => 'form42', 'elType' => 'widget', 'widgetType' => 'form', 'settings' => array( 'form_name' => 'Contact Form' ) ) ) ) );
$GLOBALS['fo1_submissions'] = array(
	array(
		'id'         => 201,
		'post'       => array( 'id' => 41 ),
		'form'       => array( 'name' => 'Contact Form', 'element_id' => 'form42' ),
		'created_at' => '2026-12-20 10:00:00',
		'status'     => 'new',
		'values'     => array( array( 'key' => 'email', 'value' => 'visitor@example.test' ), array( 'key' => 'message', 'value' => 'Private test message' ) ),
	),
);

$list = call( 'form-list' );
check( 'form list contains no email address from the test data', ! is_wp_error( $list ) && false === strpos( wp_json_encode( $list ), 'visitor@example.test' ), $list );
$entries = call( 'form-entry-list', array( 'provider' => 'elementor-pro', 'form_id' => '41_form42', 'page' => 1, 'per_page' => 50 ) );
check( 'entry list hides submitted field values', ! is_wp_error( $entries ) && false === strpos( wp_json_encode( $entries ), 'visitor@example.test' ) && false === strpos( wp_json_encode( $entries ), 'Private test message' ), $entries );

$entry = call( 'form-entry-get', array( 'provider' => 'elementor-pro', 'form_id' => '41_form42', 'entry_id' => '201' ) );
$audit = audits();
$last  = end( $audit );
check( 'entry get returns the submitted values', ! is_wp_error( $entry ) && false !== strpos( wp_json_encode( $entry ), 'visitor@example.test' ), $entry );
check( 'reading an entry writes an audit entry without the values', $last && 'form-entry-get' === $last['ability_name'] && 'success' === $last['status'] && false === strpos( wp_json_encode( $last ), 'visitor@example.test' ) && false === strpos( wp_json_encode( $last ), 'Private test message' ), $last );

$w['denied'] = array( 'manage_options' );
check( 'service user without manage_options is refused', 'ability_invalid_permissions' === code( call( 'form-entry-get', array( 'provider' => 'elementor-pro', 'form_id' => '41_form42', 'entry_id' => '201' ) ) ) );
finish();
