<?php
/** FO1: read form definitions and paginated form entries through plugin adapters. */

defined( 'ABSPATH' ) || exit;

final class WPCMCP_Forms_Read {
	const CAPABILITY = 'manage_options';

	public static function abilities() {
		return array(
			array(
				'name'          => 'form-list',
				'label'         => 'List Forms',
				'description'   => 'Lists form definitions from the active supported form plugins. Form and entry lists contain summaries only; use form-entry-get to read one submission. Contact Form 7 has no stored entries.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'form_list' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array( 'provider' => self::provider_property( false ) ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'items' => array(
							'type'  => 'array',
							'items' => array(
								'type'                 => 'object',
								'properties'           => array(
									'provider'         => array( 'type' => 'string', 'enum' => self::provider_names() ),
									'form_id'          => array( 'type' => 'string' ),
									'name'             => array( 'type' => 'string' ),
									'status'           => array( 'type' => 'string' ),
									'entries_supported' => array( 'type' => 'boolean' ),
								),
								'required'             => array( 'provider', 'form_id', 'name', 'status', 'entries_supported' ),
								'additionalProperties' => false,
							),
						),
					),
					'required'             => array( 'items' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'forms', 'form', 'elementor', 'contact form 7', 'wpforms', 'gravity forms', 'fluent forms' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'form-entry-list',
				'label'         => 'List Form Entries',
				'description'   => 'Lists at most 50 entry summaries from one supported form. It never returns submitted field values. Use provider and form_id from form-list, then call form-entry-get for one entry.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'form_entry_list' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'provider' => self::provider_property( true ),
						'form_id'  => array( 'type' => 'string', 'minLength' => 1 ),
						'page'     => array( 'type' => 'integer', 'minimum' => 1 ),
						'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 50 ),
					),
					'required'             => array( 'provider', 'form_id' ),
					'additionalProperties' => false,
				),
				'output_schema' => self::entry_list_output(),
				'keywords'      => array( 'forms', 'entries', 'submissions', 'page', 'pagination' ),
				'idempotent'    => true,
			),
			array(
				'name'          => 'form-entry-get',
				'label'         => 'Get Form Entry',
				'description'   => 'Reads the submitted values for one entry. This exposes personal data and writes an audit record containing the request identity and status, without storing entry values in the audit record.',
				'mode'          => 'read',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'form_entry_get' ),
				'input_schema'  => array(
					'type'                 => 'object',
					'properties'           => array(
						'provider' => self::provider_property( true ),
						'form_id'  => array( 'type' => 'string', 'minLength' => 1 ),
						'entry_id' => array( 'type' => 'string', 'minLength' => 1 ),
					),
					'required'             => array( 'provider', 'form_id', 'entry_id' ),
					'additionalProperties' => false,
				),
				'output_schema' => array(
					'type'                 => 'object',
					'properties'           => array(
						'provider'     => array( 'type' => 'string', 'enum' => self::provider_names() ),
						'form_id'      => array( 'type' => 'string' ),
						'entry_id'     => array( 'type' => 'string' ),
						'submitted_at' => array( 'type' => 'string' ),
						'values'       => array( 'type' => 'object', 'additionalProperties' => true ),
					),
					'required'             => array( 'provider', 'form_id', 'entry_id', 'submitted_at', 'values' ),
					'additionalProperties' => false,
				),
				'keywords'      => array( 'forms', 'entry', 'submission', 'personal data', 'values' ),
				'idempotent'    => true,
			),
		);
	}

	public static function form_list( $input = array() ) {
		$input     = is_array( $input ) ? $input : array();
		$requested = isset( $input['provider'] ) ? (string) $input['provider'] : '';
		$items     = array();
		$active    = 0;

		foreach ( self::adapters() as $provider => $class ) {
			if ( '' !== $requested && $provider !== $requested ) {
				continue;
			}
			if ( ! self::adapter_available( $class ) ) {
				continue;
			}
			$active++;
			$forms = call_user_func( array( $class, 'list_forms' ) );
			if ( is_wp_error( $forms ) ) {
				return $forms;
			}
			foreach ( is_array( $forms ) ? $forms : array() as $form ) {
				if ( ! is_array( $form ) || ! isset( $form['form_id'] ) ) {
					continue;
				}
				$items[] = array(
					'provider'          => $provider,
					'form_id'           => (string) $form['form_id'],
					'name'              => isset( $form['name'] ) ? (string) $form['name'] : '',
					'status'            => isset( $form['status'] ) ? (string) $form['status'] : '',
					'entries_supported' => ! empty( $form['entries_supported'] ),
				);
			}
		}

		if ( ! $active ) {
			return '' === $requested ? self::forms_unavailable() : self::provider_unavailable();
		}
		return array( 'items' => $items );
	}

	public static function form_entry_list( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$provider = (string) ( $input['provider'] ?? '' );
		$form_id  = (string) ( $input['form_id'] ?? '' );
		$page     = max( 1, absint( $input['page'] ?? 1 ) );
		$per_page = min( 50, max( 1, absint( $input['per_page'] ?? 50 ) ) );
		$class    = self::adapter_for( $provider );
		if ( null === $class ) {
			return self::provider_unavailable();
		}
		if ( ! self::adapter_available( $class ) ) {
			return self::provider_unavailable();
		}

		$result = call_user_func( array( $class, 'list_entries' ), $form_id, $page, $per_page );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$items = array();
		foreach ( isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array() as $item ) {
			if ( ! is_array( $item ) ) {
				continue;
			}
			$items[] = array(
				'provider'     => $provider,
				'form_id'      => $form_id,
				'entry_id'     => isset( $item['entry_id'] ) ? (string) $item['entry_id'] : '',
				'submitted_at' => isset( $item['submitted_at'] ) ? (string) $item['submitted_at'] : '',
				'status'       => isset( $item['status'] ) ? (string) $item['status'] : '',
			);
		}
		return array(
			'provider' => $provider,
			'form_id'  => $form_id,
			'page'     => $page,
			'per_page' => $per_page,
			'total'    => max( 0, absint( $result['total'] ?? 0 ) ),
			'items'    => $items,
		);
	}

	public static function form_entry_get( $input = array() ) {
		$input    = is_array( $input ) ? $input : array();
		$provider = (string) ( $input['provider'] ?? '' );
		$form_id  = (string) ( $input['form_id'] ?? '' );
		$entry_id = (string) ( $input['entry_id'] ?? '' );
		$class    = self::adapter_for( $provider );
		if ( null === $class ) {
			return self::provider_unavailable();
		}
		if ( ! self::adapter_available( $class ) ) {
			return self::provider_unavailable();
		}

		$entry = call_user_func( array( $class, 'get_entry' ), $form_id, $entry_id );
		if ( is_wp_error( $entry ) ) {
			return $entry;
		}
		if ( ! is_array( $entry ) ) {
			return self::entry_not_found();
		}
		$values = isset( $entry['values'] ) && is_array( $entry['values'] ) ? $entry['values'] : array();
		$submitted_at = isset( $entry['submitted_at'] ) ? (string) $entry['submitted_at'] : '';
		WPCMCP_Audit::log( 'form-entry-get', 'read', 'form_entry', $provider . ':' . $form_id . ':' . $entry_id, null, null, 'success' );

		return array(
			'provider'     => $provider,
			'form_id'      => $form_id,
			'entry_id'     => $entry_id,
			'submitted_at' => $submitted_at,
			'values'       => $values,
		);
	}

	public static function to_array( $value ) {
		if ( is_array( $value ) ) {
			return $value;
		}
		if ( $value instanceof Traversable ) {
			return iterator_to_array( $value );
		}
		if ( is_object( $value ) && method_exists( $value, 'all' ) ) {
			$result = $value->all();
			return is_array( $result ) ? $result : array();
		}
		return array();
	}

	public static function field( $item, $key, $default = null ) {
		if ( is_array( $item ) ) {
			return array_key_exists( $key, $item ) ? $item[ $key ] : $default;
		}
		return is_object( $item ) && isset( $item->$key ) ? $item->$key : $default;
	}

	private static function adapters() {
		return array(
			'elementor-pro'  => 'WPCMCP_Forms_Elementor',
			'contact-form-7' => 'WPCMCP_Forms_Contact_Form_7',
			'wpforms'        => 'WPCMCP_Forms_WPForms',
			'gravity-forms'  => 'WPCMCP_Forms_Gravity_Forms',
			'fluent-forms'   => 'WPCMCP_Forms_Fluent_Forms',
		);
	}

	private static function provider_names() {
		return array_keys( self::adapters() );
	}

	private static function provider_property( $required ) {
		$property = array( 'type' => 'string', 'enum' => self::provider_names() );
		return $property;
	}

	private static function adapter_for( $provider ) {
		$adapters = self::adapters();
		return isset( $adapters[ $provider ] ) ? $adapters[ $provider ] : null;
	}

	private static function adapter_available( $class ) {
		if ( ! class_exists( $class ) || ! is_callable( array( $class, 'available' ) ) ) {
			return false;
		}
		try {
			return true === call_user_func( array( $class, 'available' ) );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	private static function entry_list_output() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'provider' => array( 'type' => 'string', 'enum' => self::provider_names() ),
				'form_id'  => array( 'type' => 'string' ),
				'page'     => array( 'type' => 'integer' ),
				'per_page' => array( 'type' => 'integer' ),
				'total'    => array( 'type' => 'integer' ),
				'items'    => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'properties'           => array(
							'provider'     => array( 'type' => 'string', 'enum' => self::provider_names() ),
							'form_id'      => array( 'type' => 'string' ),
							'entry_id'     => array( 'type' => 'string' ),
							'submitted_at' => array( 'type' => 'string' ),
							'status'       => array( 'type' => 'string' ),
						),
						'required'             => array( 'provider', 'form_id', 'entry_id', 'submitted_at', 'status' ),
						'additionalProperties' => false,
					),
				),
			),
			'required'             => array( 'provider', 'form_id', 'page', 'per_page', 'total', 'items' ),
			'additionalProperties' => false,
		);
	}

	private static function forms_unavailable() {
		return new WP_Error( 'wpcmcp_forms_unavailable', __( 'No supported form plugin is active.', 'wp-control-mcp' ), array( 'status' => 409 ) );
	}

	private static function provider_unavailable() {
		return new WP_Error( 'wpcmcp_form_provider_unavailable', __( 'The selected form plugin is not active or its read API is unavailable.', 'wp-control-mcp' ), array( 'status' => 409 ) );
	}

	public static function form_not_found() {
		return new WP_Error( 'wpcmcp_form_not_found', __( 'The form was not found in the selected plugin.', 'wp-control-mcp' ), array( 'status' => 404 ) );
	}

	public static function entry_not_found() {
		return new WP_Error( 'wpcmcp_form_entry_not_found', __( 'The entry was not found in the selected form.', 'wp-control-mcp' ), array( 'status' => 404 ) );
	}

	public static function entries_not_stored() {
		return new WP_Error( 'wpcmcp_form_entries_not_stored', __( 'This plugin does not store form entries. Contact Form 7 requires an entry-storage extension such as Flamingo.', 'wp-control-mcp' ), array( 'status' => 409 ) );
	}
}
