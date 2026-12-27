<?php
/** WPForms adapter: form posts plus the plugin's PHP form and entry APIs. */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Forms_WPForms {
	public static function available() {
		try {
			return function_exists( 'wpforms' ) && is_object( wpforms() );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	public static function list_forms() {
		$posts = get_posts( array(
			'post_type'      => 'wpforms',
			'post_status'    => array( 'publish', 'draft', 'private' ),
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		) );
		$items  = array();
		$stores = null !== self::component( 'entry' );
		foreach ( is_array( $posts ) ? $posts : array() as $post ) {
			if ( ! is_object( $post ) || empty( $post->ID ) ) {
				continue;
			}
			$items[] = array(
				'form_id'          => (string) (int) $post->ID,
				'name'             => (string) ( $post->post_title ?? '' ),
				'status'           => (string) ( $post->post_status ?? '' ),
				'entries_supported' => $stores,
			);
		}
		return $items;
	}

	public static function list_entries( $form_id, $page, $per_page ) {
		$form_id = absint( $form_id );
		if ( ! $form_id || ! self::form( $form_id ) ) {
			return WPCMCP_Forms_Read::form_not_found();
		}
		$api = self::entry_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		$args = array( 'form_id' => $form_id );
		try {
			$total = $api->get_entries( $args, true );
			$rows  = $api->get_entries( $args + array( 'number' => (int) $per_page, 'offset' => ( (int) $page - 1 ) * (int) $per_page ) );
		} catch ( Throwable $error ) {
			return self::api_unavailable();
		}
		if ( is_wp_error( $total ) ) {
			return self::api_unavailable();
		}
		if ( is_wp_error( $rows ) ) {
			return self::api_unavailable();
		}
		$items = array();
		foreach ( WPCMCP_Forms_Read::to_array( $rows ) as $row ) {
			$id = WPCMCP_Forms_Read::field( $row, 'entry_id', WPCMCP_Forms_Read::field( $row, 'id', null ) );
			if ( null === $id ) {
				continue;
			}
			$viewed = WPCMCP_Forms_Read::field( $row, 'viewed', null );
			$status = (string) WPCMCP_Forms_Read::field( $row, 'status', '' ); // Empty for a normal, complete entry.
			$items[] = array(
				'entry_id'     => (string) $id,
				'submitted_at' => (string) WPCMCP_Forms_Read::field( $row, 'date', WPCMCP_Forms_Read::field( $row, 'date_created', '' ) ),
				'status'       => '' !== $status || null === $viewed ? $status : ( (int) $viewed ? 'read' : 'unread' ),
			);
		}
		return array( 'items' => $items, 'total' => absint( $total ) );
	}

	public static function get_entry( $form_id, $entry_id ) {
		$form_id  = absint( $form_id );
		$entry_id = absint( $entry_id );
		if ( ! $form_id || ! self::form( $form_id ) ) {
			return WPCMCP_Forms_Read::form_not_found();
		}
		$api = self::entry_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		try {
			$entry = $api->get( $entry_id );
		} catch ( Throwable $error ) {
			return self::api_unavailable();
		}
		if ( is_wp_error( $entry ) || ! is_object( $entry ) || (int) WPCMCP_Forms_Read::field( $entry, 'form_id', 0 ) !== $form_id ) {
			return WPCMCP_Forms_Read::entry_not_found();
		}
		$raw    = WPCMCP_Forms_Read::field( $entry, 'fields', '' );
		$fields = is_array( $raw ) ? $raw : ( is_string( $raw ) ? json_decode( $raw, true ) : array() );
		$values = array();
		foreach ( is_array( $fields ) ? $fields : array() as $field_id => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$key = isset( $field['id'] ) ? (string) $field['id'] : (string) $field_id;
			if ( array_key_exists( 'value', $field ) ) {
				$values[ $key ] = $field['value'];
			}
		}
		return array(
			'submitted_at' => (string) WPCMCP_Forms_Read::field( $entry, 'date', WPCMCP_Forms_Read::field( $entry, 'date_created', '' ) ),
			'values'       => $values,
		);
	}

	private static function form( $form_id ) {
		$api = self::component( 'form' );
		if ( ! $api || ! is_callable( array( $api, 'get' ) ) ) {
			return null;
		}
		try {
			return $api->get( (int) $form_id );
		} catch ( Throwable $error ) {
			return null;
		}
	}

	private static function entry_api() {
		if ( ! self::available() ) {
			return self::api_unavailable();
		}
		$api = self::component( 'entry' );
		if ( ! $api ) {
			return WPCMCP_Forms_Read::entries_not_stored(); // WPForms Lite.
		}
		return is_callable( array( $api, 'get_entries' ) ) && is_callable( array( $api, 'get' ) ) ? $api : self::api_unavailable();
	}

	/** WPForms hands out its objects through obj(), before 1.9.1 through __get(). It has no __isset(), so isset() is always false. */
	private static function component( $name ) {
		if ( ! self::available() ) {
			return null;
		}
		try {
			$instance  = wpforms();
			$component = is_callable( array( $instance, 'obj' ) ) ? $instance->obj( $name ) : $instance->$name;
		} catch ( Throwable $error ) {
			return null;
		}
		return is_object( $component ) ? $component : null;
	}

	private static function api_unavailable() {
		return new WP_Error( 'wpcmcp_wpforms_api_unavailable', __( 'WPForms did not provide its form entry API.', 'wp-control-mcp' ), array( 'status' => 503 ) );
	}
}
