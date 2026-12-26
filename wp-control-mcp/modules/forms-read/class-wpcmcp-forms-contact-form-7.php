<?php
/** Contact Form 7 adapter: its official API exposes form definitions; entry storage is provided by separate add-ons. */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Forms_Contact_Form_7 {
	public static function available() {
		return class_exists( 'WPCF7_ContactForm' ) && is_callable( array( 'WPCF7_ContactForm', 'find' ) );
	}

	public static function list_forms() {
		try {
			$forms = WPCF7_ContactForm::find( array( 'posts_per_page' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) );
		} catch ( Throwable $error ) {
			return new WP_Error( 'wpcmcp_contact_form_7_unavailable', __( 'Contact Form 7 did not return its forms.', 'wp-control-mcp' ), array( 'status' => 503 ) );
		}
		$items = array();
		foreach ( is_array( $forms ) ? $forms : array() as $form ) {
			$id = is_object( $form ) && is_callable( array( $form, 'id' ) ) ? $form->id() : 0;
			if ( ! $id ) {
				continue;
			}
			$items[] = array(
				'form_id'          => (string) $id,
				'name'             => is_callable( array( $form, 'title' ) ) ? (string) $form->title() : '',
				'status'           => 'active',
				'entries_supported' => false,
			);
		}
		return $items;
	}

	public static function list_entries( $form_id, $page, $per_page ) {
		return WPCMCP_Forms_Read::entries_not_stored();
	}

	public static function get_entry( $form_id, $entry_id ) {
		return WPCMCP_Forms_Read::entries_not_stored();
	}
}
