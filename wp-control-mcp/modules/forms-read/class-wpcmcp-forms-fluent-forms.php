<?php
/** Fluent Forms adapter: all form and entry reads use fluentFormApi(). */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Forms_Fluent_Forms {
	/** Technical inputs that Fluent Forms stores next to the visitor's answers: nonce, referer, page ID and captcha tokens. */
	const INTERNAL_KEYS = '/\A(_wp_http_referer|__fluent_form_embded_post_id|_fluentform_\d+_fluentformnonce|g-recaptcha-response|h-captcha-response|cf-turnstile-response)\z/';

	public static function available() {
		if ( ! function_exists( 'fluentFormApi' ) ) {
			return false;
		}
		try {
			return is_object( fluentFormApi( 'forms' ) );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	public static function list_forms() {
		$api = self::forms_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		$items = array();
		$page  = 1;
		$last  = 1;
		try {
			do {
				$result = $api->forms( array( 'status' => 'all', 'filter_by' => 'all', 'sort_column' => 'id', 'sort_by' => 'ASC', 'per_page' => 100, 'page' => $page ), false );
				if ( ! is_array( $result ) ) {
					return self::api_unavailable();
				}
				$last = max( 1, absint( $result['last_page'] ?? 1 ) );
				foreach ( WPCMCP_Forms_Read::to_array( $result['data'] ?? array() ) as $form ) {
					$id = WPCMCP_Forms_Read::field( $form, 'id', null );
					if ( null === $id ) {
						continue;
					}
					$items[] = array(
						'form_id'          => (string) absint( $id ),
						'name'             => (string) WPCMCP_Forms_Read::field( $form, 'title', '' ),
						'status'           => (string) WPCMCP_Forms_Read::field( $form, 'status', '' ),
						'entries_supported' => true,
					);
				}
				$page++;
			} while ( $page <= $last );
		} catch ( Throwable $error ) {
			return self::api_unavailable();
		}
		return $items;
	}

	public static function list_entries( $form_id, $page, $per_page ) {
		$form_id = absint( $form_id );
		$api     = self::forms_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		try {
			$form = $api->find( $form_id );
			if ( ! $form ) {
				return WPCMCP_Forms_Read::form_not_found();
			}
			$entry_api = $api->entryInstance( $form_id );
			$result = $entry_api->entries( array( 'per_page' => (int) $per_page, 'page' => (int) $page, 'sort_type' => 'DESC', 'entry_type' => 'all' ), false );
			$total = isset( $result['total'] ) ? absint( $result['total'] ) : 0;
			if ( (int) $page > 1 ) {
				$count_result = $entry_api->entries( array( 'per_page' => 1, 'page' => 1, 'sort_type' => 'DESC', 'entry_type' => 'all' ), false );
				if ( ! is_array( $count_result ) ) {
					return self::api_unavailable();
				}
				$total = isset( $count_result['total'] ) ? absint( $count_result['total'] ) : 0;
			}
		} catch ( Throwable $error ) {
			return self::api_unavailable();
		}
		if ( ! is_array( $result ) ) {
			return self::api_unavailable();
		}
		$items = array();
		foreach ( WPCMCP_Forms_Read::to_array( $result['data'] ?? array() ) as $row ) {
			$id = WPCMCP_Forms_Read::field( $row, 'id', null );
			if ( null === $id ) {
				continue;
			}
			$items[] = array(
				'entry_id'     => (string) $id,
				'submitted_at' => (string) WPCMCP_Forms_Read::field( $row, 'created_at', '' ),
				'status'       => (string) WPCMCP_Forms_Read::field( $row, 'status', '' ),
			);
		}
		return array( 'items' => $items, 'total' => $total );
	}

	public static function get_entry( $form_id, $entry_id ) {
		$form_id  = absint( $form_id );
		$entry_id = absint( $entry_id );
		$api      = self::forms_api();
		if ( is_wp_error( $api ) ) {
			return $api;
		}
		try {
			if ( ! $api->find( $form_id ) ) {
				return WPCMCP_Forms_Read::form_not_found();
			}
			$result = $api->entryInstance( $form_id )->entry( $entry_id, false );
		} catch ( Throwable $error ) {
			return self::api_unavailable();
		}
		if ( ! is_array( $result ) || ! isset( $result['submission'] ) ) {
			return WPCMCP_Forms_Read::entry_not_found();
		}
		$submission = $result['submission'];
		$form_check = WPCMCP_Forms_Read::field( $submission, 'form_id', $form_id );
		if ( (int) $form_check !== $form_id ) {
			return WPCMCP_Forms_Read::entry_not_found();
		}
		$values = WPCMCP_Forms_Read::field( $submission, 'response', array() );
		if ( is_object( $values ) ) {
			$values = (array) $values;
		}
		$values = is_array( $values ) ? $values : array();
		foreach ( array_keys( $values ) as $key ) {
			if ( 1 === preg_match( self::INTERNAL_KEYS, (string) $key ) ) {
				unset( $values[ $key ] );
			}
		}
		return array(
			'submitted_at' => (string) WPCMCP_Forms_Read::field( $submission, 'created_at', '' ),
			'values'       => $values,
		);
	}

	private static function forms_api() {
		if ( ! self::available() ) {
			return self::api_unavailable();
		}
		try {
			$api = fluentFormApi( 'forms' );
		} catch ( Throwable $error ) {
			return self::api_unavailable();
		}
		return is_object( $api ) ? $api : self::api_unavailable();
	}

	private static function api_unavailable() {
		return new WP_Error( 'wpcmcp_fluent_forms_api_unavailable', __( 'Fluent Forms did not return data from its PHP API.', 'wp-control-mcp' ), array( 'status' => 503 ) );
	}
}
