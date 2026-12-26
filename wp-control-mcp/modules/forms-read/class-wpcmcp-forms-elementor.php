<?php
/** Elementor Pro adapter: stored form widgets use WordPress post/meta APIs; submissions use Elementor's query object. */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Forms_Elementor {
	const QUERY_CLASS = 'ElementorPro\\Modules\\Forms\\Submissions\\Database\\Query';

	public static function available() {
		return class_exists( self::QUERY_CLASS ) && is_callable( array( self::QUERY_CLASS, 'get_instance' ) );
	}

	public static function list_forms() {
		$posts = get_posts( array(
			'post_type'      => 'any',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		) );
		$items = array();
		foreach ( is_array( $posts ) ? $posts : array() as $post ) {
			if ( ! is_object( $post ) || 'trash' === (string) ( $post->post_status ?? '' ) ) {
				continue;
			}
			$raw = get_post_meta( (int) $post->ID, '_elementor_data', true );
			$data = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
			self::collect_forms( is_array( $data ) ? $data : array(), $post, $items );
		}
		return $items;
	}

	public static function list_entries( $form_id, $page, $per_page ) {
		$parts = self::parse_form_id( $form_id );
		if ( is_wp_error( $parts ) ) {
			return $parts;
		}
		$query = self::query();
		if ( is_wp_error( $query ) ) {
			return $query;
		}
		try {
			$result = $query->get_submissions( array(
				'page'             => (int) $page,
				'per_page'         => (int) $per_page,
				'filters'          => array( 'form' => array( 'value' => $form_id ) ),
				'with_meta'        => false,
				'with_form_fields' => false,
			) );
		} catch ( Throwable $error ) {
			return self::api_unavailable();
		}
		if ( ! is_array( $result ) ) {
			return self::api_unavailable();
		}

		$rows       = WPCMCP_Forms_Read::to_array( $result['data'] ?? array() );
		$pagination = isset( $result['meta']['pagination'] ) && is_array( $result['meta']['pagination'] ) ? $result['meta']['pagination'] : array();
		$items      = array();
		foreach ( $rows as $row ) {
			$post = WPCMCP_Forms_Read::field( $row, 'post', array() );
			$form = WPCMCP_Forms_Read::field( $row, 'form', array() );
			if ( (int) WPCMCP_Forms_Read::field( $post, 'id', 0 ) !== $parts['post_id'] || (string) WPCMCP_Forms_Read::field( $form, 'element_id', '' ) !== $parts['element_id'] ) {
				continue;
			}
			$id = WPCMCP_Forms_Read::field( $row, 'id', null );
			if ( null === $id ) {
				continue;
			}
			$items[] = array(
				'entry_id'     => (string) $id,
				'submitted_at' => (string) WPCMCP_Forms_Read::field( $row, 'created_at', WPCMCP_Forms_Read::field( $row, 'date', '' ) ),
				'status'       => (string) WPCMCP_Forms_Read::field( $row, 'status', '' ),
			);
		}
		return array( 'items' => $items, 'total' => absint( $pagination['total'] ?? count( $items ) ) );
	}

	public static function get_entry( $form_id, $entry_id ) {
		$parts = self::parse_form_id( $form_id );
		if ( is_wp_error( $parts ) ) {
			return $parts;
		}
		$entry_id = absint( $entry_id );
		if ( ! $entry_id ) {
			return WPCMCP_Forms_Read::entry_not_found();
		}
		$query = self::query();
		if ( is_wp_error( $query ) ) {
			return $query;
		}
		if ( ! is_callable( array( $query, 'get_submission' ) ) ) {
			return self::api_unavailable();
		}
		try {
			$result = $query->get_submission( $entry_id );
		} catch ( Throwable $error ) {
			return self::api_unavailable();
		}
		if ( ! is_array( $result ) || ! isset( $result['data'] ) || ! is_array( $result['data'] ) ) {
			return WPCMCP_Forms_Read::entry_not_found();
		}
		$body = $result['data'];
		$post = isset( $body['post'] ) ? $body['post'] : array();
		$form = isset( $body['form'] ) ? $body['form'] : array();
		$post_id = WPCMCP_Forms_Read::field( $post, 'id', WPCMCP_Forms_Read::field( $post, 'post_id', 0 ) );
		$element_id = WPCMCP_Forms_Read::field( $form, 'element_id', '' );
		if ( (int) $post_id !== $parts['post_id'] || (string) $element_id !== $parts['element_id'] ) {
			return WPCMCP_Forms_Read::entry_not_found();
		}
		$values = array();
		foreach ( WPCMCP_Forms_Read::to_array( $body['values'] ?? array() ) as $field ) {
			$key = WPCMCP_Forms_Read::field( $field, 'key', '' );
			if ( is_scalar( $key ) && '' !== (string) $key ) {
				$values[ (string) $key ] = WPCMCP_Forms_Read::field( $field, 'value', null );
			}
		}
		return array(
			'submitted_at' => (string) ( $body['created_at'] ?? $body['date'] ?? '' ),
			'values'       => $values,
		);
	}

	private static function collect_forms( $elements, $post, &$items ) {
		foreach ( $elements as $element ) {
			if ( ! is_array( $element ) ) {
				continue;
			}
			if ( 'form' === ( $element['widgetType'] ?? '' ) && ! empty( $element['id'] ) ) {
				$element_id = (string) $element['id'];
				$settings   = isset( $element['settings'] ) && is_array( $element['settings'] ) ? $element['settings'] : array();
				$items[] = array(
					'form_id'          => (int) $post->ID . '_' . $element_id,
					'name'             => isset( $settings['form_name'] ) && is_scalar( $settings['form_name'] ) && '' !== (string) $settings['form_name'] ? (string) $settings['form_name'] : (string) $post->post_title,
					'status'           => (string) ( $post->post_status ?? '' ),
					'entries_supported' => true,
				);
			}
			foreach ( $element as $key => $value ) {
				if ( 'elements' === $key && is_array( $value ) ) {
					self::collect_forms( $value, $post, $items );
				}
			}
		}
	}

	private static function parse_form_id( $form_id ) {
		$separator = strpos( (string) $form_id, '_' );
		if ( false === $separator ) {
			return WPCMCP_Forms_Read::form_not_found();
		}
		$post_id = absint( substr( (string) $form_id, 0, $separator ) );
		$element_id = substr( (string) $form_id, $separator + 1 );
		if ( ! $post_id || '' === $element_id ) {
			return WPCMCP_Forms_Read::form_not_found();
		}
		if ( false !== strpos( $element_id, '_' ) ) {
			return new WP_Error( 'wpcmcp_elementor_form_id_unsupported', __( 'Elementor Pro cannot filter a widget element ID containing an underscore through its submission query API.', 'wp-control-mcp' ), array( 'status' => 409 ) );
		}
		return array( 'post_id' => $post_id, 'element_id' => $element_id );
	}

	private static function query() {
		if ( ! self::available() ) {
			return self::api_unavailable();
		}
		try {
			$query = call_user_func( array( self::QUERY_CLASS, 'get_instance' ) );
		} catch ( Throwable $error ) {
			return self::api_unavailable();
		}
		return is_object( $query ) ? $query : self::api_unavailable();
	}

	private static function api_unavailable() {
		return new WP_Error( 'wpcmcp_elementor_submissions_unavailable', __( 'Elementor Pro did not provide its submission query API.', 'wp-control-mcp' ), array( 'status' => 503 ) );
	}
}
