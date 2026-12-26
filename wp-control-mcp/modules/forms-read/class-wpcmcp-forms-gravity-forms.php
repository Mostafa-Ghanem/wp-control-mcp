<?php
/** Gravity Forms adapter: all form and entry reads use the official GFAPI. */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Forms_Gravity_Forms {
	public static function available() {
		return class_exists( 'GFAPI' ) && is_callable( array( 'GFAPI', 'get_forms' ) ) && is_callable( array( 'GFAPI', 'get_form' ) ) && is_callable( array( 'GFAPI', 'get_entries' ) ) && is_callable( array( 'GFAPI', 'get_entry' ) );
	}

	public static function list_forms() {
		try {
			$forms = array();
			foreach ( array( true, false ) as $active ) { // One call returns active or inactive forms, not both.
				$found = GFAPI::get_forms( $active );
				$forms = array_merge( $forms, is_array( $found ) ? $found : array() );
			}
		} catch ( Throwable $error ) {
			return self::api_unavailable();
		}
		$items = array();
		foreach ( is_array( $forms ) ? $forms : array() as $form ) {
			if ( ! is_array( $form ) || empty( $form['id'] ) ) {
				continue;
			}
			$items[] = array(
				'form_id'          => (string) absint( $form['id'] ),
				'name'             => isset( $form['title'] ) ? (string) $form['title'] : '',
				'status'           => ! empty( $form['is_active'] ) ? 'active' : 'inactive',
				'entries_supported' => true,
			);
		}
		return $items;
	}

	public static function list_entries( $form_id, $page, $per_page ) {
		$form_id = absint( $form_id );
		if ( ! $form_id || ! self::form( $form_id ) ) {
			return WPCMCP_Forms_Read::form_not_found();
		}
		$total = 0;
		try {
			$rows = GFAPI::get_entries(
				$form_id,
				array(),
				array( 'key' => 'id', 'direction' => 'DESC', 'is_numeric' => true ),
				array( 'offset' => ( (int) $page - 1 ) * (int) $per_page, 'page_size' => (int) $per_page ),
				$total
			);
		} catch ( Throwable $error ) {
			return self::api_unavailable();
		}
		if ( is_wp_error( $rows ) ) {
			return self::api_unavailable();
		}
		$items = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$id = WPCMCP_Forms_Read::field( $row, 'id', null );
			if ( null === $id ) {
				continue;
			}
			$items[] = array(
				'entry_id'     => (string) $id,
				'submitted_at' => (string) WPCMCP_Forms_Read::field( $row, 'date_created', '' ),
				'status'       => (string) WPCMCP_Forms_Read::field( $row, 'status', '' ),
			);
		}
		return array( 'items' => $items, 'total' => absint( $total ) );
	}

	public static function get_entry( $form_id, $entry_id ) {
		$form_id  = absint( $form_id );
		$entry_id = absint( $entry_id );
		$form     = $form_id ? self::form( $form_id ) : false;
		if ( ! $form ) {
			return WPCMCP_Forms_Read::form_not_found();
		}
		try {
			$entry = GFAPI::get_entry( $entry_id );
		} catch ( Throwable $error ) {
			return self::api_unavailable();
		}
		if ( is_wp_error( $entry ) || ! is_array( $entry ) || (int) ( $entry['form_id'] ?? 0 ) !== $form_id ) {
			return WPCMCP_Forms_Read::entry_not_found();
		}
		$values = array();
		// Names, addresses and checkboxes have no value under the field ID, only under inputs such as 1.3.
		foreach ( $entry as $key => $value ) {
			if ( 1 === preg_match( '/\A\d+(\.\d+)?\z/', (string) $key ) ) {
				$values[ 'field_' . $key ] = $value;
			}
		}
		return array(
			'submitted_at' => (string) ( $entry['date_created'] ?? '' ),
			'values'       => $values,
		);
	}

	private static function form( $form_id ) {
		try {
			$form = GFAPI::get_form( (int) $form_id );
		} catch ( Throwable $error ) {
			return false;
		}
		return is_array( $form ) ? $form : false;
	}

	private static function api_unavailable() {
		return new WP_Error( 'wpcmcp_gravity_forms_api_unavailable', __( 'Gravity Forms did not return data from its PHP API.', 'wp-control-mcp' ), array( 'status' => 503 ) );
	}
}
