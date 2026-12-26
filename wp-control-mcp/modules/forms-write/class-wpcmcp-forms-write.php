<?php

defined( 'ABSPATH' ) || exit;

/** Guarded Contact Form 7 form writes, with optional Elementor form abilities through the external bridge. */
final class WPCMCP_Forms_Write {
	const CAPABILITY  = 'manage_options';
	const ID_PATTERN  = '/\A[1-9][0-9]{0,17}\z/';
	const PROVIDERS   = array( 'contact-form-7', 'elementor-pro' );
	const MAIL_FIELDS = array( 'active', 'subject', 'sender', 'recipient', 'body', 'additional_headers', 'attachments', 'use_html', 'exclude_blank' );

	public static function abilities() {
		return array(
			array(
				'name'          => 'form-create',
				'label'         => 'Create Form',
				'description'   => 'Create a Contact Form 7 form with a guarded write. Start with dry_run to see the complete form definition and every active recipient route; confirm_recipient must exactly match a new recipient before applying. Elementor Pro calls use an enabled, restorable form ability through the external bridge.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'create' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array_merge(
						self::provider_properties(),
						array(
							'title'             => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 200, 'description' => 'Contact Form 7 form title.' ),
							'form'              => array( 'type' => 'string', 'maxLength' => 20000, 'description' => 'Contact Form 7 form template using HTML and form-tags.' ),
							'mail'              => self::mail_property(),
							'mail_2'            => self::mail_property(),
							'confirm_recipient' => array( 'type' => 'string', 'description' => 'Exact new recipient address or mail-tag shown in recipient_changes.' ),
						)
					)
				),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'form', 'contact form 7', 'create', 'fields', 'mail', 'recipient', 'elementor' ),
				'idempotent'    => false,
			),
			array(
				'name'          => 'form-update',
				'label'         => 'Update Form',
				'description'   => 'Read the complete Contact Form 7 definition with dry_run, then change its title, form template, or Mail and Mail (2) settings with a guarded write. Fields omitted from an update stay as they are. A changed active recipient requires confirm_recipient to exactly match the new address. Elementor Pro calls use an enabled, restorable form ability through the external bridge.',
				'mode'          => 'write',
				'capability'    => self::CAPABILITY,
				'callback'      => array( __CLASS__, 'update' ),
				'input_schema'  => WPCMCP_Guard::write_schema(
					array_merge(
						self::provider_properties(),
						array(
							'form_id'           => array( 'type' => 'string', 'minLength' => 1, 'description' => 'Contact Form 7 form ID from form-list.' ),
							'title'             => array( 'type' => 'string', 'minLength' => 1, 'maxLength' => 200 ),
							'form'              => array( 'type' => 'string', 'maxLength' => 20000, 'description' => 'The full Contact Form 7 form template.' ),
							'mail'              => self::mail_property(),
							'mail_2'            => self::mail_property(),
							'confirm_recipient' => array( 'type' => 'string', 'description' => 'Exact new recipient address or mail-tag shown in recipient_changes.' ),
						)
					)
				),
				'output_schema' => self::output_schema(),
				'keywords'      => array( 'form', 'contact form 7', 'update', 'fields', 'mail', 'recipient', 'elementor' ),
				'idempotent'    => true,
			),
		);
	}

	public static function boot() {
		add_filter( 'wpcmcp_checkpoint_restorers', array( __CLASS__, 'checkpoint_restorers' ) );
	}

	public static function checkpoint_restorers( $restorers ) {
		$restorers = is_array( $restorers ) ? $restorers : array();
		$restorers['contact-form-7-form'] = array(
			'read'    => array( __CLASS__, 'read_form_state' ),
			'restore' => array( __CLASS__, 'restore_form_state' ),
			'same'    => array( __CLASS__, 'same_checkpoint_state' ),
		);
		return $restorers;
	}

	public static function same_checkpoint_state( $current, $previous ) {
		return self::same_definition( $current, $previous );
	}

	public static function create( $input = array() ) {
		$input    = self::as_array( $input );
		$provider = self::provider( $input );
		if ( 'elementor-pro' === $provider ) {
			return self::bridge_write( 'create', $input );
		}
		if ( ! self::contact_form_7_available() ) {
			return self::contact_form_7_unavailable();
		}
		if ( ! isset( $input['title'] ) || ! is_string( $input['title'] ) || '' === trim( $input['title'] ) ) {
			return self::error( 'wpcmcp_form_title_required', __( 'Provide a non-empty form title.', 'wp-control-mcp' ), 400 );
		}
		$valid = self::validate_mail_input( $input );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$template = self::new_contact_form( $input['title'] );
		if ( is_wp_error( $template ) ) {
			return $template;
		}
		$properties = self::prepare_properties( $template->get_properties(), $input );
		if ( is_wp_error( $properties ) ) {
			return $properties;
		}
		$template->set_title( $input['title'] );
		$template->set_properties( $properties );
		$requested_state = self::state_from_form( $template );
		if ( is_wp_error( $requested_state ) ) {
			return $requested_state;
		}
		$recipient_changes = self::recipient_changes( array(), $requested_state['properties'] );
		if ( ! self::is_dry_run( $input ) ) {
			$confirmation = self::confirm_recipient_changes( $recipient_changes, $input );
			if ( is_wp_error( $confirmation ) ) {
				return $confirmation;
			}
		}

		$created_id = 0;
		$title      = (string) $template->title();
		$result     = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'form-create',
				'operation'     => 'create',
				'resource_type' => 'contact-form-7-new',
				'resource_id'   => hash( 'sha256', $title ),
				'input'         => $input,
				'read'          => static function () use ( $title ) {
					return self::matching_form_ids( $title );
				},
				'apply'         => static function ( $before ) use ( $template, &$created_id ) {
					try {
						$id = $template->save();
					} catch ( Throwable $error ) {
						return self::error( 'wpcmcp_form_save_failed', __( 'Contact Form 7 did not save the form.', 'wp-control-mcp' ), 500 );
					}
					if ( is_wp_error( $id ) || ! is_numeric( $id ) || (int) $id < 1 ) {
						return self::error( 'wpcmcp_form_save_failed', __( 'Contact Form 7 did not save the form.', 'wp-control-mcp' ), 500 );
					}
					$created_id = (int) $id;
					return true;
				},
				'verify'        => static function ( $after, $before ) use ( &$created_id, $requested_state ) {
					if ( ! is_array( $after ) || ! is_array( $before ) || ! $created_id || ! in_array( (string) $created_id, $after, true ) || in_array( (string) $created_id, $before, true ) || count( $after ) !== count( $before ) + 1 ) {
						return false;
					}
					$actual = self::read_form_state( (string) $created_id );
					return ! is_wp_error( $actual ) && self::same_definition( $actual, $requested_state, true );
				},
				'restore'       => static function () use ( &$created_id ) {
					if ( ! $created_id ) {
						return true;
					}
					$form = self::load_form( (string) $created_id );
					if ( is_wp_error( $form ) ) {
						return 'wpcmcp_form_not_found' === $form->get_error_code() ? true : $form;
					}
					try {
						return $form->delete() ? true : self::error( 'wpcmcp_form_rollback_failed', __( 'The new form could not be removed after its write failed.', 'wp-control-mcp' ), 500 );
					} catch ( Throwable $error ) {
						return self::error( 'wpcmcp_form_rollback_failed', __( 'The new form could not be removed after its write failed.', 'wp-control-mcp' ), 500 );
					}
				},
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['form_id']           = $created_id ? (string) $created_id : '';
		$result['requested_state']   = $requested_state;
		$result['recipient_changes'] = $recipient_changes;
		$result['bridge_ability']    = '';
		$result['bridge_schema']     = array();
		$result['bridge_result']     = array();
		return $result;
	}

	public static function update( $input = array() ) {
		$input    = self::as_array( $input );
		$provider = self::provider( $input );
		if ( 'elementor-pro' === $provider ) {
			return self::bridge_write( 'update', $input );
		}
		if ( ! self::contact_form_7_available() ) {
			return self::contact_form_7_unavailable();
		}
		$form_id = isset( $input['form_id'] ) ? (string) $input['form_id'] : '';
		if ( 1 !== preg_match( self::ID_PATTERN, $form_id ) ) {
			return self::form_not_found();
		}
		$valid = self::validate_mail_input( $input );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$form = self::load_form( $form_id );
		if ( is_wp_error( $form ) ) {
			return $form;
		}
		$before_state = self::state_from_form( $form );
		if ( is_wp_error( $before_state ) ) {
			return $before_state;
		}
		$properties = self::prepare_properties( $form->get_properties(), $input );
		if ( is_wp_error( $properties ) ) {
			return $properties;
		}
		$requested_form = clone $form;
		if ( array_key_exists( 'title', $input ) ) {
			$requested_form->set_title( $input['title'] );
		}
		$requested_form->set_properties( $properties );
		$requested_state = self::state_from_form( $requested_form );
		if ( is_wp_error( $requested_state ) ) {
			return $requested_state;
		}
		$recipient_changes = self::recipient_changes( $before_state['properties'], $requested_state['properties'] );
		if ( ! self::is_dry_run( $input ) ) {
			if ( ! self::has_update_fields( $input ) ) {
				return self::error( 'wpcmcp_form_update_empty', __( 'Provide a form field or mail setting to update.', 'wp-control-mcp' ), 400 );
			}
			$confirmation = self::confirm_recipient_changes( $recipient_changes, $input );
			if ( is_wp_error( $confirmation ) ) {
				return $confirmation;
			}
		}

		$result = WPCMCP_Guard::run_write(
			array(
				'ability'       => 'form-update',
				'operation'     => 'update',
				'resource_type' => 'contact-form-7-form',
				'resource_id'   => $form_id,
				'input'         => $input,
				'read'          => static function () use ( $form_id ) {
					return self::read_form_state( $form_id );
				},
				'apply'         => static function () use ( $form_id, $input ) {
					$current = self::load_form( $form_id );
					if ( is_wp_error( $current ) ) {
						return $current;
					}
					$next_properties = self::prepare_properties( $current->get_properties(), $input );
					if ( is_wp_error( $next_properties ) ) {
						return $next_properties;
					}
					if ( array_key_exists( 'title', $input ) ) {
						$current->set_title( $input['title'] );
					}
					$current->set_properties( $next_properties );
					try {
						$saved = $current->save();
					} catch ( Throwable $error ) {
						return self::error( 'wpcmcp_form_save_failed', __( 'Contact Form 7 did not save the form.', 'wp-control-mcp' ), 500 );
					}
					return is_numeric( $saved ) && (int) $saved === (int) $form_id ? true : self::error( 'wpcmcp_form_save_failed', __( 'Contact Form 7 did not save the form.', 'wp-control-mcp' ), 500 );
				},
				'verify'        => static function ( $after ) use ( $requested_state ) {
					return self::same_definition( $after, $requested_state );
				},
				'restore'       => static function ( $before ) use ( $form_id ) {
					return self::restore_form_state( $form_id, $before );
				},
			)
		);
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$result['form_id']           = $form_id;
		$result['requested_state']   = $requested_state;
		$result['recipient_changes'] = $recipient_changes;
		$result['bridge_ability']    = '';
		$result['bridge_schema']     = array();
		$result['bridge_result']     = array();
		return $result;
	}

	private static function provider_properties() {
		return array(
			'provider'          => array( 'type' => 'string', 'enum' => self::PROVIDERS, 'description' => 'contact-form-7 by default, or elementor-pro to call a registered Elementor form write through the bridge.' ),
			'bridge_ability'    => array( 'type' => 'string', 'minLength' => 1, 'description' => 'Optional exact Elementor form ability name returned by tools-search.' ),
			'bridge_arguments'  => array( 'type' => 'object', 'description' => 'Schema-compliant arguments for the selected Elementor form ability.', 'additionalProperties' => true ),
		);
	}

	private static function mail_property() {
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'active'             => array( 'type' => 'boolean' ),
				'subject'            => array( 'type' => 'string', 'maxLength' => 1000 ),
				'sender'             => array( 'type' => 'string', 'maxLength' => 1000 ),
				'recipient'          => array( 'type' => 'string', 'maxLength' => 1000 ),
				'body'               => array( 'type' => 'string', 'maxLength' => 10000 ),
				'additional_headers' => array( 'type' => 'string', 'maxLength' => 4000, 'description' => 'Only Reply-To, Cc and Bcc headers are accepted. A changed Cc or Bcc recipient also needs confirm_recipient.' ),
				'attachments'        => array( 'type' => 'string', 'maxLength' => 4000 ),
				'use_html'           => array( 'type' => 'boolean' ),
				'exclude_blank'      => array( 'type' => 'boolean' ),
			),
			'additionalProperties' => false,
		);
	}

	private static function output_schema() {
		$change = array(
			'type'                 => 'object',
			'properties'           => array(
				'location' => array( 'type' => 'string' ),
				'from'     => array( 'type' => 'string' ),
				'to'       => array( 'type' => 'string' ),
			),
			'required'             => array( 'location', 'from', 'to' ),
			'additionalProperties' => false,
		);
		$open_object = array( 'type' => 'object', 'additionalProperties' => true );
		$state       = array( 'type' => array( 'object', 'array' ), 'additionalProperties' => true );
		return array(
			'type'                 => 'object',
			'properties'           => array(
				'applied'           => array( 'type' => 'boolean' ),
				'dry_run'           => array( 'type' => 'boolean' ),
				'state_hash'        => array( 'type' => 'string' ),
				'checkpoint_id'     => array( 'type' => 'integer' ),
				'audit_request_id'  => array( 'type' => 'string' ),
				'before'            => $state,
				'after'             => $state,
				'form_id'           => array( 'type' => 'string' ),
				'requested_state'   => $open_object,
				'recipient_changes' => array( 'type' => 'array', 'items' => $change ),
				'bridge_ability'    => array( 'type' => 'string' ),
				'bridge_schema'     => $open_object,
				'bridge_result'     => $open_object,
			),
			'required'             => array( 'applied', 'dry_run', 'state_hash', 'checkpoint_id', 'audit_request_id', 'before', 'after', 'form_id', 'requested_state', 'recipient_changes', 'bridge_ability', 'bridge_schema', 'bridge_result' ),
			'additionalProperties' => false,
		);
	}

	private static function contact_form_7_available() {
		return class_exists( 'WPCF7_ContactForm' )
			&& is_callable( array( 'WPCF7_ContactForm', 'find' ) )
			&& is_callable( array( 'WPCF7_ContactForm', 'get_template' ) )
			&& is_callable( array( 'WPCF7_ContactForm', 'get_instance' ) )
			&& function_exists( 'wpcf7_sanitize_form' )
			&& function_exists( 'wpcf7_sanitize_mail' );
	}

	private static function new_contact_form( $title ) {
		try {
			$form = WPCF7_ContactForm::get_template( array( 'title' => $title ) );
		} catch ( Throwable $error ) {
			return self::contact_form_7_unavailable();
		}
		if ( ! is_object( $form ) || ! is_callable( array( $form, 'get_properties' ) ) || ! is_callable( array( $form, 'set_properties' ) ) || ! is_callable( array( $form, 'set_title' ) ) || ! is_callable( array( $form, 'title' ) ) || ! is_callable( array( $form, 'save' ) ) ) {
			return self::contact_form_7_unavailable();
		}
		return $form;
	}

	private static function load_form( $form_id ) {
		if ( 1 !== preg_match( self::ID_PATTERN, (string) $form_id ) ) {
			return self::form_not_found();
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			return self::error( 'wpcmcp_forbidden', __( 'You cannot edit Contact Form 7 forms.', 'wp-control-mcp' ), 403 );
		}
		if ( ! current_user_can( 'wpcf7_edit_contact_form', (int) $form_id ) ) {
			return self::error( 'wpcmcp_forbidden', __( 'You cannot edit this Contact Form 7 form.', 'wp-control-mcp' ), 403 );
		}
		try {
			$form = WPCF7_ContactForm::get_instance( (int) $form_id );
		} catch ( Throwable $error ) {
			return self::form_not_found();
		}
		if ( ! is_object( $form ) || ! is_callable( array( $form, 'id' ) ) || ! is_callable( array( $form, 'title' ) ) || ! is_callable( array( $form, 'get_properties' ) ) || ! is_callable( array( $form, 'set_title' ) ) || ! is_callable( array( $form, 'set_properties' ) ) || ! is_callable( array( $form, 'save' ) ) ) {
			return self::form_not_found();
		}
		if ( (int) $form->id() !== (int) $form_id ) {
			return self::form_not_found();
		}
		return $form;
	}

	private static function matching_form_ids( $title ) {
		if ( ! current_user_can( self::CAPABILITY ) || ! current_user_can( 'wpcf7_edit_contact_forms' ) ) {
			return self::error( 'wpcmcp_forbidden', __( 'You cannot create Contact Form 7 forms.', 'wp-control-mcp' ), 403 );
		}
		try {
			$forms = WPCF7_ContactForm::find( array( 'posts_per_page' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) );
		} catch ( Throwable $error ) {
			return self::error( 'wpcmcp_contact_form_7_unavailable', __( 'Contact Form 7 did not return its forms.', 'wp-control-mcp' ), 503 );
		}
		if ( ! is_array( $forms ) ) {
			return self::error( 'wpcmcp_contact_form_7_unavailable', __( 'Contact Form 7 did not return its forms.', 'wp-control-mcp' ), 503 );
		}
		$ids = array();
		foreach ( $forms as $form ) {
			if ( is_object( $form ) && is_callable( array( $form, 'id' ) ) && is_callable( array( $form, 'title' ) ) && (string) $title === (string) $form->title() ) {
				$id = (string) $form->id();
				if ( 1 === preg_match( self::ID_PATTERN, $id ) ) {
					$ids[] = $id;
				}
			}
		}
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	public static function read_form_state( $form_id ) {
		$form = self::load_form( $form_id );
		if ( is_wp_error( $form ) ) {
			return $form;
		}
		return self::state_from_form( $form );
	}

	private static function state_from_form( $form ) {
		try {
			$raw = $form->get_properties();
		} catch ( Throwable $error ) {
			return self::error( 'wpcmcp_form_read_failed', __( 'The Contact Form 7 definition could not be read.', 'wp-control-mcp' ), 500 );
		}
		if ( ! is_array( $raw ) ) {
			return self::error( 'wpcmcp_form_read_failed', __( 'The Contact Form 7 definition could not be read.', 'wp-control-mcp' ), 500 );
		}
		$mail   = isset( $raw['mail'] ) && is_array( $raw['mail'] ) ? $raw['mail'] : array();
		$mail_2 = isset( $raw['mail_2'] ) && is_array( $raw['mail_2'] ) ? $raw['mail_2'] : array();
		$hidden = $raw;
		unset( $hidden['form'], $hidden['mail'], $hidden['mail_2'], $hidden['messages'] );
		$hidden['mail_unexposed']   = array_diff_key( $mail, array_fill_keys( self::MAIL_FIELDS, true ) );
		$hidden['mail_2_unexposed'] = array_diff_key( $mail_2, array_fill_keys( self::MAIL_FIELDS, true ) );
		try {
			$hidden_hash = hash( 'sha256', serialize( self::canonicalize( $hidden ) ) );
		} catch ( Throwable $error ) {
			return self::error( 'wpcmcp_form_read_failed', __( 'The Contact Form 7 definition could not be read.', 'wp-control-mcp' ), 500 );
		}
		return array(
			'form_id' => (string) $form->id(),
			'title'   => (string) $form->title(),
			'properties' => array(
				'form'     => isset( $raw['form'] ) ? (string) $raw['form'] : '',
				'mail'     => self::public_mail( $mail ),
				'mail_2'   => self::public_mail( $mail_2 ),
				'messages' => isset( $raw['messages'] ) && is_array( $raw['messages'] ) ? $raw['messages'] : array(),
			),
			'restricted_properties_hash' => $hidden_hash,
		);
	}

	private static function public_mail( $mail ) {
		$result = array();
		$defaults = array(
			'active' => false,
			'subject' => '',
			'sender' => '',
			'recipient' => '',
			'body' => '',
			'additional_headers' => '',
			'attachments' => '',
			'use_html' => false,
			'exclude_blank' => false,
		);
		foreach ( $defaults as $key => $default ) {
			$result[ $key ] = array_key_exists( $key, $mail ) ? $mail[ $key ] : $default;
		}
		return $result;
	}

	private static function prepare_properties( $current, $input ) {
		$current = is_array( $current ) ? $current : array();
		$next    = $current;
		if ( array_key_exists( 'form', $input ) ) {
			try {
				$next['form'] = wpcf7_sanitize_form( $input['form'], isset( $current['form'] ) ? $current['form'] : '' );
			} catch ( Throwable $error ) {
				return self::error( 'wpcmcp_form_definition_invalid', __( 'Contact Form 7 could not sanitize the form template.', 'wp-control-mcp' ), 400 );
			}
		}
		foreach ( array( 'mail', 'mail_2' ) as $slot ) {
			if ( ! array_key_exists( $slot, $input ) ) {
				continue;
			}
			$existing = isset( $current[ $slot ] ) && is_array( $current[ $slot ] ) ? $current[ $slot ] : array();
			$merged   = array_merge( $existing, (array) $input[ $slot ] );
			try {
				$clean = wpcf7_sanitize_mail( $merged, $existing );
			} catch ( Throwable $error ) {
				return self::error( 'wpcmcp_mail_settings_invalid', __( 'Contact Form 7 could not sanitize the mail settings.', 'wp-control-mcp' ), 400 );
			}
			if ( ! is_array( $clean ) ) {
				return self::error( 'wpcmcp_mail_settings_invalid', __( 'Contact Form 7 could not sanitize the mail settings.', 'wp-control-mcp' ), 400 );
			}
			$unknown      = array_diff_key( $existing, array_fill_keys( self::MAIL_FIELDS, true ) );
			$next[ $slot ] = array_merge( $unknown, $clean );
		}
		return $next;
	}

	public static function restore_form_state( $form_id, $before ) {
		if ( ! is_array( $before ) || ! isset( $before['properties'] ) || ! is_array( $before['properties'] ) ) {
			return self::error( 'wpcmcp_form_restore_failed', __( 'The form definition could not be restored.', 'wp-control-mcp' ), 500 );
		}
		$form = self::load_form( $form_id );
		if ( is_wp_error( $form ) ) {
			return $form;
		}
		$raw = $form->get_properties();
		$form->set_title( isset( $before['title'] ) ? (string) $before['title'] : '' );
		$restore = array(
			'form'     => isset( $before['properties']['form'] ) ? $before['properties']['form'] : '',
			'mail'     => self::restore_mail( isset( $raw['mail'] ) ? $raw['mail'] : array(), isset( $before['properties']['mail'] ) ? $before['properties']['mail'] : array() ),
			'mail_2'   => self::restore_mail( isset( $raw['mail_2'] ) ? $raw['mail_2'] : array(), isset( $before['properties']['mail_2'] ) ? $before['properties']['mail_2'] : array() ),
			'messages' => isset( $before['properties']['messages'] ) ? $before['properties']['messages'] : array(),
		);
		$form->set_properties( $restore );
		try {
			$saved = $form->save();
		} catch ( Throwable $error ) {
			return self::error( 'wpcmcp_form_restore_failed', __( 'The form definition could not be restored.', 'wp-control-mcp' ), 500 );
		}
		return is_numeric( $saved ) && (int) $saved === (int) $form_id ? true : self::error( 'wpcmcp_form_restore_failed', __( 'The form definition could not be restored.', 'wp-control-mcp' ), 500 );
	}

	private static function restore_mail( $current, $previous ) {
		$current  = is_array( $current ) ? $current : array();
		$previous = is_array( $previous ) ? $previous : array();
		foreach ( self::MAIL_FIELDS as $key ) {
			if ( array_key_exists( $key, $previous ) ) {
				$current[ $key ] = $previous[ $key ];
			}
		}
		return $current;
	}

	private static function same_definition( $left, $right, $ignore_form_id = false ) {
		if ( ! is_array( $left ) || ! is_array( $right ) ) {
			return false;
		}
		if ( $ignore_form_id ) {
			unset( $left['form_id'], $right['form_id'] );
		}
		return WPCMCP_Guard::state_hash( $left ) === WPCMCP_Guard::state_hash( $right );
	}

	private static function validate_mail_input( $input ) {
		foreach ( array( 'mail', 'mail_2' ) as $slot ) {
			if ( ! isset( $input[ $slot ] ) || ! is_array( $input[ $slot ] ) ) {
				continue;
			}
			foreach ( array( 'subject', 'sender', 'recipient' ) as $field ) {
				if ( isset( $input[ $slot ][ $field ] ) && is_string( $input[ $slot ][ $field ] ) && preg_match( '/[\x00-\x1F\x7F]/', $input[ $slot ][ $field ] ) ) {
					return self::mail_header_invalid();
				}
			}
			if ( isset( $input[ $slot ]['additional_headers'] ) && is_string( $input[ $slot ]['additional_headers'] ) ) {
				$headers = str_replace( "\r\n", "\n", $input[ $slot ]['additional_headers'] );
				if ( false !== strpos( $headers, "\r" ) || false !== strpos( $headers, "\0" ) ) {
					return self::mail_header_invalid();
				}
				foreach ( explode( "\n", $headers ) as $line ) {
					if ( '' === trim( $line ) ) {
						continue;
					}
					if ( ! preg_match( '/\A\s*(Reply-To|Cc|Bcc)\s*:\s*[^\r\n]*\z/i', $line ) ) {
						return self::mail_header_invalid();
					}
				}
			}
		}
		return true;
	}

	private static function mail_header_invalid() {
		return self::error( 'wpcmcp_mail_header_invalid', __( 'The mail subject or address contains a header control character, or an additional header is not supported.', 'wp-control-mcp' ), 400 );
	}

	private static function recipient_changes( $before, $after ) {
		$before = is_array( $before ) ? self::recipient_targets( $before ) : array();
		$after  = is_array( $after ) ? self::recipient_targets( $after ) : array();
		$keys   = array_unique( array_merge( array_keys( $before ), array_keys( $after ) ) );
		sort( $keys, SORT_STRING );
		$changes = array();
		foreach ( $keys as $key ) {
			$from = isset( $before[ $key ] ) ? $before[ $key ] : '';
			$to   = isset( $after[ $key ] ) ? $after[ $key ] : '';
			if ( $from !== $to ) {
				$changes[] = array( 'location' => $key, 'from' => $from, 'to' => $to );
			}
		}
		return $changes;
	}

	private static function recipient_targets( $properties ) {
		$targets = array();
		foreach ( array( 'mail', 'mail_2' ) as $slot ) {
			$mail = isset( $properties[ $slot ] ) && is_array( $properties[ $slot ] ) ? $properties[ $slot ] : array();
			if ( empty( $mail['active'] ) ) {
				continue;
			}
			if ( isset( $mail['recipient'] ) ) {
				$targets[ $slot . '.recipient' ] = (string) $mail['recipient'];
			}
			$headers = isset( $mail['additional_headers'] ) ? str_replace( "\r\n", "\n", (string) $mail['additional_headers'] ) : '';
			$counts  = array( 'cc' => 0, 'bcc' => 0 );
			foreach ( explode( "\n", $headers ) as $line ) {
				if ( preg_match( '/\A\s*(Cc|Bcc)\s*:\s*(.*?)\s*\z/i', $line, $matches ) ) {
					$name = strtolower( $matches[1] );
					++$counts[ $name ];
					$targets[ $slot . '.headers.' . $name . '.' . $counts[ $name ] ] = (string) $matches[2];
				}
			}
		}
		return $targets;
	}

	private static function confirm_recipient_changes( $changes, $input ) {
		$targets = array();
		foreach ( $changes as $change ) {
			$targets[] = $change['to'];
		}
		$targets = array_values( array_unique( $targets ) );
		if ( ! $targets ) {
			return true;
		}
		if ( 1 !== count( $targets ) || ! array_key_exists( 'confirm_recipient', $input ) || ! is_string( $input['confirm_recipient'] ) ) {
			return self::error( 'wpcmcp_recipient_confirmation_required', __( 'A recipient change requires confirm_recipient with the exact new address.', 'wp-control-mcp' ), 400 );
		}
		if ( $input['confirm_recipient'] !== $targets[0] ) {
			return self::error( 'wpcmcp_recipient_confirmation_mismatch', __( 'confirm_recipient must exactly match the new address.', 'wp-control-mcp' ), 400 );
		}
		return true;
	}

	private static function validate_bridge_mail_values( $value, $key = '' ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( is_array( $value ) ) {
			foreach ( $value as $child_key => $child ) {
				$valid = self::validate_bridge_mail_values( $child, (string) $child_key );
				if ( is_wp_error( $valid ) ) {
					return $valid;
				}
			}
			return true;
		}
		if ( ! is_string( $value ) ) {
			return true;
		}
		$key = strtolower( str_replace( '-', '_', (string) $key ) );
		if ( 'additional_headers' === $key ) {
			return self::valid_additional_headers( $value ) ? true : self::mail_header_invalid();
		}
		if ( 'subject' === $key || 'sender' === $key || self::is_bridge_recipient_key( $key ) ) {
			if ( preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
				return self::mail_header_invalid();
			}
		}
		return true;
	}

	private static function valid_additional_headers( $headers ) {
		$headers = str_replace( "\r\n", "\n", (string) $headers );
		if ( false !== strpos( $headers, "\r" ) || false !== strpos( $headers, "\0" ) ) {
			return false;
		}
		foreach ( explode( "\n", $headers ) as $line ) {
			if ( '' !== trim( $line ) && ! preg_match( '/\A\s*(Reply-To|Cc|Bcc)\s*:\s*[^\r\n]*\z/i', $line ) ) {
				return false;
			}
		}
		return true;
	}

	private static function is_bridge_recipient_key( $key ) {
		$key = strtolower( str_replace( '-', '_', (string) $key ) );
		return in_array( $key, array( 'to', 'cc', 'bcc' ), true ) || 1 === preg_match( '/(?:recipient|mail_to|email_to)\z/', $key );
	}

	private static function bridge_recipient_changes( $operation, $before, $arguments ) {
		$old_targets = 'create' === $operation ? array() : self::bridge_recipient_targets( $before );
		$new_targets = self::bridge_recipient_targets( $arguments );
		$changes     = array();
		foreach ( $new_targets as $path => $to ) {
			$from = isset( $old_targets[ $path ] ) ? $old_targets[ $path ] : '';
			if ( $from !== $to ) {
				$changes[] = array( 'location' => $path, 'from' => $from, 'to' => $to );
			}
		}
		return $changes;
	}

	private static function bridge_recipient_targets( $value, $path = '' ) {
		if ( is_object( $value ) ) {
			$value = get_object_vars( $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$targets = array();
		foreach ( $value as $key => $child ) {
			$part      = (string) $key;
			$child_path = '' === $path ? $part : $path . '.' . $part;
			$key_name  = strtolower( str_replace( '-', '_', $part ) );
			if ( 'additional_headers' === $key_name && is_string( $child ) ) {
				$counts = array( 'cc' => 0, 'bcc' => 0 );
				foreach ( explode( "\n", str_replace( "\r\n", "\n", $child ) ) as $line ) {
					if ( preg_match( '/\A\s*(Cc|Bcc)\s*:\s*(.*?)\s*\z/i', $line, $matches ) ) {
						$header = strtolower( $matches[1] );
						++$counts[ $header ];
						$targets[ $child_path . '.' . $header . '.' . $counts[ $header ] ] = (string) $matches[2];
					}
				}
			} elseif ( is_string( $child ) && self::is_bridge_recipient_key( $key_name ) ) {
				$targets[ $child_path ] = $child;
			} elseif ( is_array( $child ) || is_object( $child ) ) {
				$targets = array_merge( $targets, self::bridge_recipient_targets( $child, $child_path ) );
			}
		}
		return $targets;
	}

	private static function has_update_fields( $input ) {
		foreach ( array( 'title', 'form', 'mail', 'mail_2' ) as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				return true;
			}
		}
		return false;
	}

	private static function bridge_write( $operation, $input ) {
		$name = self::bridge_ability_name( $operation, $input );
		if ( null === $name || ! class_exists( 'WPCMCP_External_Bridge' ) || ! class_exists( 'WPCMCP_Meta_Tools' ) ) {
			return self::bridge_unavailable( $operation );
		}
		try {
			$tool = apply_filters( 'wpcmcp_meta_resolve_tool', null, $name );
		} catch ( Throwable $error ) {
			$tool = null;
		}
		if ( ! is_array( $tool ) || ! isset( $tool['ability'], $tool['profile'] ) || ! is_object( $tool['ability'] ) || ! is_array( $tool['profile'] ) || ! isset( $tool['profile']['mode'] ) || 'write' !== $tool['profile']['mode'] || ! isset( $tool['profile']['state'], $tool['profile']['restore'] ) || ! is_callable( $tool['profile']['state'] ) || ! is_callable( $tool['profile']['restore'] ) ) {
			return self::bridge_unavailable( $operation );
		}
		$schema_result = WPCMCP_Meta_Tools::tools_get_schemas( array( 'names' => array( $name ) ) );
		if ( is_wp_error( $schema_result ) || empty( $schema_result['items'][0] ) ) {
			return self::bridge_unavailable( $operation );
		}
		$schema = $schema_result['items'][0];
		$arguments = isset( $input['bridge_arguments'] ) && is_array( $input['bridge_arguments'] ) ? $input['bridge_arguments'] : array();
		$headers_valid = self::validate_bridge_mail_values( $arguments );
		if ( is_wp_error( $headers_valid ) ) {
			return $headers_valid;
		}
		$before_state = array();
		if ( $arguments ) {
			try {
				$permitted = ! is_callable( array( $tool['ability'], 'check_permissions' ) ) || true === $tool['ability']->check_permissions( $arguments );
				if ( ! $permitted ) {
					return self::error( 'wpcmcp_forbidden', __( 'You cannot edit this Elementor form.', 'wp-control-mcp' ), 403 );
				}
				if ( 'update' === $operation ) {
					$before_state = call_user_func( $tool['profile']['state'], $arguments );
				}
			} catch ( Throwable $error ) {
				return self::error( 'wpcmcp_elementor_bridge_read_failed', __( 'The Elementor form state could not be read through the bridge.', 'wp-control-mcp' ), 500 );
			}
			if ( is_wp_error( $before_state ) || ! is_array( $before_state ) ) {
				if ( 'update' === $operation ) {
					return self::error( 'wpcmcp_elementor_bridge_read_failed', __( 'The Elementor form state could not be read through the bridge.', 'wp-control-mcp' ), 500 );
				}
				$before_state = array();
			}
		}
		$recipient_changes = self::bridge_recipient_changes( $operation, $before_state, $arguments );
		if ( self::is_dry_run( $input ) ) {
			return array(
				'applied'           => false,
				'dry_run'           => true,
				'state_hash'        => '',
				'checkpoint_id'     => 0,
				'audit_request_id'  => '',
				'before'            => array(),
				'after'             => array(),
				'form_id'           => self::bridge_form_id( $input ),
				'requested_state'   => array(),
				'recipient_changes' => $recipient_changes,
				'bridge_ability'    => $name,
				'bridge_schema'     => $schema,
				'bridge_result'     => array(),
			);
		}
		if ( ! isset( $input['confirm'] ) || true !== $input['confirm'] ) {
			return self::error( 'wpcmcp_confirmation_required', __( 'Set confirm to true to execute the Elementor form ability through the bridge.', 'wp-control-mcp' ), 400 );
		}
		if ( ! isset( $input['bridge_arguments'] ) || ! is_array( $input['bridge_arguments'] ) ) {
			return self::error( 'wpcmcp_elementor_bridge_arguments_required', __( 'Provide arguments matching the enabled Elementor ability schema.', 'wp-control-mcp' ), 400 );
		}
		if ( 'create' === $operation && ! $recipient_changes ) {
			return self::error( 'wpcmcp_recipient_confirmation_required', __( 'An Elementor form create must include a recipient that can be confirmed.', 'wp-control-mcp' ), 400 );
		}
		$confirmation = self::confirm_recipient_changes( $recipient_changes, $input );
		if ( is_wp_error( $confirmation ) ) {
			return $confirmation;
		}
		$execution = WPCMCP_Meta_Tools::tools_execute(
			array(
				'calls'         => array( array( 'name' => $name, 'arguments' => $input['bridge_arguments'], 'confirm' => true ) ),
				'stop_on_error' => true,
			)
		);
		if ( ! is_array( $execution ) || 1 !== (int) ( $execution['executed'] ?? 0 ) || ! empty( $execution['failed'] ) || empty( $execution['results'][0]['data'] ) ) {
			return self::error( 'wpcmcp_elementor_bridge_write_failed', __( 'The Elementor form ability did not complete through the external bridge.', 'wp-control-mcp' ), 500 );
		}
		$data = $execution['results'][0]['data'];
		return array(
			'applied'           => true,
			'dry_run'           => false,
			'state_hash'        => isset( $data['state_hash'] ) ? (string) $data['state_hash'] : '',
			'checkpoint_id'     => isset( $data['checkpoint_id'] ) ? (int) $data['checkpoint_id'] : 0,
			'audit_request_id'  => isset( $data['audit_request_id'] ) ? (string) $data['audit_request_id'] : '',
			'before'            => isset( $data['before'] ) && is_array( $data['before'] ) ? $data['before'] : array(),
			'after'             => isset( $data['after'] ) && is_array( $data['after'] ) ? $data['after'] : array(),
			'form_id'           => self::bridge_form_id( $input ),
			'requested_state'   => array(),
			'recipient_changes' => $recipient_changes,
			'bridge_ability'    => $name,
			'bridge_schema'     => $schema,
			'bridge_result'     => $execution,
		);
	}

	private static function bridge_ability_name( $operation, $input ) {
		if ( isset( $input['bridge_ability'] ) && is_string( $input['bridge_ability'] ) && '' !== $input['bridge_ability'] ) {
			return self::matches_elementor_form_operation( $input['bridge_ability'], $operation ) ? $input['bridge_ability'] : null;
		}
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return null;
		}
		$candidates = array();
		foreach ( wp_get_abilities() as $ability ) {
			if ( is_object( $ability ) && is_callable( array( $ability, 'get_name' ) ) ) {
				$name = (string) $ability->get_name();
				if ( self::matches_elementor_form_operation( $name, $operation ) ) {
					$candidates[] = $name;
				}
			}
		}
		return 1 === count( $candidates ) ? $candidates[0] : null;
	}

	private static function matches_elementor_form_operation( $name, $operation ) {
		$name = strtolower( (string) $name );
		if ( false === strpos( $name, 'elementor' ) || false === strpos( $name, 'form' ) ) {
			return false;
		}
		$verbs = 'create' === $operation ? array( 'create', 'add', 'new' ) : array( 'update', 'edit', 'save' );
		foreach ( $verbs as $verb ) {
			if ( false !== strpos( $name, $verb ) ) {
				return true;
			}
		}
		return false;
	}

	private static function bridge_form_id( $input ) {
		$args = isset( $input['bridge_arguments'] ) && is_array( $input['bridge_arguments'] ) ? $input['bridge_arguments'] : array();
		return isset( $args['form_id'] ) && is_scalar( $args['form_id'] ) ? (string) $args['form_id'] : '';
	}

	private static function bridge_unavailable( $operation ) {
		return self::error(
			'wpcmcp_elementor_bridge_unavailable',
			__( 'No enabled, restorable Elementor form write is available through the external bridge.', 'wp-control-mcp' ),
			409,
			array( 'provider' => 'elementor-pro', 'operation' => $operation, 'bridge_available' => false )
		);
	}

	private static function provider( $input ) {
		return isset( $input['provider'] ) && is_string( $input['provider'] ) ? $input['provider'] : 'contact-form-7';
	}

	private static function is_dry_run( $input ) {
		return isset( $input['dry_run'] ) && ! in_array( $input['dry_run'], array( false, 0, '0', 'false', 'FALSE', '' ), true );
	}

	private static function as_array( $value ) {
		if ( is_array( $value ) ) {
			return $value;
		}
		return is_object( $value ) ? get_object_vars( $value ) : array();
	}

	private static function canonicalize( $value ) {
		if ( is_object( $value ) ) {
			$value = array( '__class' => get_class( $value ), '__properties' => get_object_vars( $value ) );
		}
		if ( ! is_array( $value ) ) {
			return $value;
		}
		ksort( $value, SORT_STRING );
		$sorted = array();
		foreach ( $value as $key => $item ) {
			$sorted[ $key ] = self::canonicalize( $item );
		}
		return $sorted;
	}

	private static function contact_form_7_unavailable() {
		return self::error( 'wpcmcp_contact_form_7_unavailable', __( 'Contact Form 7 is not active or its form API is unavailable.', 'wp-control-mcp' ), 409 );
	}

	private static function form_not_found() {
		return self::error( 'wpcmcp_form_not_found', __( 'The Contact Form 7 form was not found.', 'wp-control-mcp' ), 404 );
	}

	private static function error( $code, $message, $status, $extra = array() ) {
		$data = array_merge( array( 'status' => (int) $status ), is_array( $extra ) ? $extra : array() );
		return new WP_Error( $code, $message, $data );
	}
}
