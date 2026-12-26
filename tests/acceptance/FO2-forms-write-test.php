<?php
/** FO2: guarded Contact Form 7 form creation and updates. */
require __DIR__ . '/../lib/harness.php';

function wpcf7_sanitize_form( $value, $default = '' ) { return trim( (string) $value ); }
function wpcf7_sanitize_mail( $value, $defaults = array() ) {
	$value = array_merge( $defaults, (array) $value );
	$value['additional_headers'] = trim( str_replace( "\r\n", "\n", (string) ( $value['additional_headers'] ?? '' ) ) );
	return $value;
}

class WPT_FO2_Contact_Form {
	public static $forms = array();
	public static $next_id = 90;
	public static $corrupt_next_save = false;
	private $form_id;
	private $title;
	private $properties;

	public function __construct( $form_id = 0, $title = 'Untitled', $properties = array() ) {
		$this->form_id   = (int) $form_id;
		$this->title     = (string) $title;
		$this->properties = $properties;
	}

	public static function get_template( $options = array() ) {
		$properties = array(
			'form'                => '[text* your-name]',
			'mail'                => array(
				'active'            => true,
				'subject'           => 'Default subject',
				'sender'            => 'Site <wordpress@example.test>',
				'recipient'         => 'admin@example.test',
				'body'              => '[your-name]',
				'additional_headers' => 'Reply-To: [your-email]',
				'attachments'       => '',
				'use_html'          => false,
				'exclude_blank'     => false,
			),
			'mail_2'              => array(
				'active'            => false,
				'subject'           => 'Auto response',
				'sender'            => 'Site <wordpress@example.test>',
				'recipient'         => '[your-email]',
				'body'              => 'Thank you',
				'additional_headers' => '',
				'attachments'       => '',
				'use_html'          => false,
				'exclude_blank'     => false,
			),
			'messages'            => array( 'mail_sent_ok' => 'Sent' ),
			'additional_settings' => 'integration_api_key=do-not-expose',
		);
		$title = isset( $options['title'] ) ? $options['title'] : 'Untitled';
		return new self( 0, $title, $properties );
	}

	public static function find( $args = array() ) {
		$found = array();
		foreach ( self::$forms as $form_id => $form ) {
			if ( isset( $args['title'] ) && $args['title'] !== $form['title'] ) {
				continue;
			}
			$found[] = new self( $form_id, $form['title'], $form['properties'] );
		}
		ksort( $found );
		return $found;
	}

	public static function get_instance( $form_id ) {
		$form_id = (int) $form_id;
		if ( ! isset( self::$forms[ $form_id ] ) ) {
			return null;
		}
		$form = self::$forms[ $form_id ];
		return new self( $form_id, $form['title'], $form['properties'] );
	}

	public function id() { return $this->form_id; }
	public function title() { return $this->title; }
	public function set_title( $title ) { $this->title = trim( strip_tags( (string) $title ) ); }
	public function get_properties() { return $this->properties; }
	public function set_properties( $properties ) { $this->properties = array_merge( $this->properties, $properties ); }

	public function save() {
		if ( ! $this->form_id ) {
			$this->form_id = ++self::$next_id;
		}
		$properties = $this->properties;
		if ( self::$corrupt_next_save ) {
			self::$corrupt_next_save = false;
			$properties['form'] = '[corrupted]';
		}
		self::$forms[ $this->form_id ] = array( 'title' => $this->title, 'properties' => $properties );
		return $this->form_id;
	}

	public function delete() {
		if ( ! $this->form_id || ! isset( self::$forms[ $this->form_id ] ) ) {
			return false;
		}
		unset( self::$forms[ $this->form_id ] );
		$this->form_id = 0;
		return true;
	}
}

class_alias( 'WPT_FO2_Contact_Form', 'WPCF7_ContactForm' );
load_module( 'forms-write' );
manifest_check( 'forms-write' );
$fo2_restorers = apply_filters( 'wpcmcp_checkpoint_restorers', array() );
check( 'Contact Form 7 update checkpoints register a restorer', isset( $fo2_restorers['contact-form-7-form'] ) && is_callable( $fo2_restorers['contact-form-7-form']['read'] ) && is_callable( $fo2_restorers['contact-form-7-form']['restore'] ) && is_callable( $fo2_restorers['contact-form-7-form']['same'] ), $fo2_restorers );

function fo2_call( $name, $input = array() ) {
	$input = array_merge( array( 'provider' => 'contact-form-7' ), $input );
	return call( $name, $input );
}

$create_input = array(
	'title'             => 'Contact',
	'form'              => '[text* your-name]\n[email* your-email]',
	'mail'              => array( 'recipient' => 'owner@example.test', 'subject' => 'New contact' ),
	'confirm_recipient' => 'owner@example.test',
);
$create_dry = fo2_call( 'form-create', array_merge( $create_input, array( 'dry_run' => true ) ) );
check( 'create dry run shows recipient changes separately', ! is_wp_error( $create_dry ) && false === $create_dry['applied'] && 1 === count( $create_dry['recipient_changes'] ) && '' === $create_dry['recipient_changes'][0]['from'] && 'owner@example.test' === $create_dry['recipient_changes'][0]['to'], $create_dry );
check( 'create dry run does not expose integration settings', ! is_wp_error( $create_dry ) && false === strpos( wp_json_encode( $create_dry ), 'do-not-expose' ) && false === strpos( wp_json_encode( $create_dry ), 'integration_api_key' ), $create_dry );
check( 'create dry run does not create a form', 0 === count( WPT_FO2_Contact_Form::$forms ) );

$created = fo2_call( 'form-create', array_merge( $create_input, array( 'confirm' => true, 'expected_state_hash' => $create_dry['state_hash'] ) ) );
check( 'form create succeeds through the Contact Form 7 class', ! is_wp_error( $created ) && true === $created['applied'] && $created['form_id'] > 0, $created );
$form_id = is_wp_error( $created ) ? 0 : $created['form_id'];
$read_back = fo2_call( 'form-update', array( 'form_id' => (string) $form_id, 'dry_run' => true ) );
check( 'create can be read back with its fields and mail settings', ! is_wp_error( $read_back ) && '[text* your-name]\n[email* your-email]' === $read_back['before']['properties']['form'] && 'owner@example.test' === $read_back['before']['properties']['mail']['recipient'] && 'New contact' === $read_back['before']['properties']['mail']['subject'], $read_back );

$field_input = array( 'form_id' => (string) $form_id, 'form' => '[text* your-name]\n[email* your-email]\n[textarea your-message]' );
$field_dry = fo2_call( 'form-update', array_merge( $field_input, array( 'dry_run' => true ) ) );
check( 'a field update dry run keeps recipient changes empty', ! is_wp_error( $field_dry ) && array() === $field_dry['recipient_changes'], $field_dry );
$field_update = fo2_call( 'form-update', array_merge( $field_input, array( 'confirm' => true, 'expected_state_hash' => $field_dry['state_hash'] ) ) );
check( 'one field can be updated', ! is_wp_error( $field_update ) && true === $field_update['applied'], $field_update );
$updated_state = fo2_call( 'form-update', array( 'form_id' => (string) $form_id, 'dry_run' => true ) );
check( 'updating one field leaves the other definition and mail properties unchanged', ! is_wp_error( $updated_state ) && $field_input['form'] === $updated_state['before']['properties']['form'] && 'owner@example.test' === $updated_state['before']['properties']['mail']['recipient'] && 'New contact' === $updated_state['before']['properties']['mail']['subject'] && false === $updated_state['before']['properties']['mail_2']['active'] && 'Auto response' === $updated_state['before']['properties']['mail_2']['subject'] && 'Sent' === $updated_state['before']['properties']['messages']['mail_sent_ok'] && $read_back['before']['restricted_properties_hash'] === $updated_state['before']['restricted_properties_hash'], $updated_state );

$recipient_change = array( 'form_id' => (string) $form_id, 'mail' => array( 'recipient' => 'support@example.test' ) );
$no_recipient_confirm = fo2_call( 'form-update', $recipient_change );
check( 'recipient changes without confirm_recipient are refused', 'wpcmcp_recipient_confirmation_required' === code( $no_recipient_confirm ), $no_recipient_confirm );
$wrong_recipient_confirm = fo2_call( 'form-update', array_merge( $recipient_change, array( 'confirm_recipient' => 'other@example.test' ) ) );
check( 'recipient confirmation must exactly match the new address', 'wpcmcp_recipient_confirmation_mismatch' === code( $wrong_recipient_confirm ), $wrong_recipient_confirm );
$recipient_dry = fo2_call( 'form-update', array_merge( $recipient_change, array( 'confirm_recipient' => 'support@example.test', 'dry_run' => true ) ) );
check( 'recipient change dry run names the old and new recipients', ! is_wp_error( $recipient_dry ) && 1 === count( $recipient_dry['recipient_changes'] ) && 'owner@example.test' === $recipient_dry['recipient_changes'][0]['from'] && 'support@example.test' === $recipient_dry['recipient_changes'][0]['to'], $recipient_dry );
$recipient_saved = fo2_call( 'form-update', array_merge( $recipient_change, array( 'confirm_recipient' => 'support@example.test', 'confirm' => true, 'expected_state_hash' => $recipient_dry['state_hash'] ) ) );
check( 'confirmed recipient change succeeds', ! is_wp_error( $recipient_saved ) && true === $recipient_saved['applied'] && 'support@example.test' === $recipient_saved['after']['properties']['mail']['recipient'], $recipient_saved );

$subject_injection = fo2_call( 'form-update', array( 'form_id' => (string) $form_id, 'mail' => array( 'subject' => "Inquiry\r\nBcc: attacker@example.test" ) ) );
check( 'mail header injection in a subject is refused', 'wpcmcp_mail_header_invalid' === code( $subject_injection ), $subject_injection );
$address_injection = fo2_call( 'form-update', array( 'form_id' => (string) $form_id, 'mail' => array( 'recipient' => "victim@example.test\r\nBcc: attacker@example.test" ), 'confirm_recipient' => "victim@example.test\r\nBcc: attacker@example.test" ) );
check( 'mail header injection in an address is refused', 'wpcmcp_mail_header_invalid' === code( $address_injection ), $address_injection );

WPT_FO2_Contact_Form::$forms[14] = array(
	'title' => 'Rollback form',
	'properties' => array(
		'form' => '[text* original-name]',
		'mail' => array( 'active' => true, 'subject' => 'Original subject', 'sender' => 'Site <wordpress@example.test>', 'recipient' => 'old@example.test', 'body' => '[your-name]', 'additional_headers' => '', 'attachments' => '', 'use_html' => false, 'exclude_blank' => false ),
		'mail_2' => array( 'active' => false, 'subject' => 'Auto response', 'sender' => 'Site <wordpress@example.test>', 'recipient' => '[your-email]', 'body' => 'Thank you', 'additional_headers' => '', 'attachments' => '', 'use_html' => false, 'exclude_blank' => false ),
		'messages' => array( 'mail_sent_ok' => 'Sent' ),
		'additional_settings' => 'integration_api_key=do-not-expose',
	),
);
$before_failure = fo2_call( 'form-update', array( 'form_id' => '14', 'dry_run' => true ) );
$GLOBALS['wps']['denied'] = array( 'wpcf7_edit_contact_form:14' );
check( 'form update checks the Contact Form 7 object capability inside read', 'wpcmcp_forbidden' === code( fo2_call( 'form-update', array( 'form_id' => '14', 'dry_run' => true ) ) ) );
$GLOBALS['wps']['denied'] = array();
$failure_input = array( 'form_id' => '14', 'form' => '[text* modified-name]' );
WPT_FO2_Contact_Form::$corrupt_next_save = true;
$failed_update = fo2_call( 'form-update', array_merge( $failure_input, array( 'confirm' => true, 'expected_state_hash' => $before_failure['state_hash'] ) ) );
check( 'verification failure reports a successful rollback', 'wpcmcp_write_failed' === code( $failed_update ) && true === err( $failed_update, 'rolled_back' ), $failed_update );
$after_failure = fo2_call( 'form-update', array( 'form_id' => '14', 'dry_run' => true ) );
check( 'verification failure restores the complete writable definition', ! is_wp_error( $after_failure ) && '[text* original-name]' === $after_failure['before']['properties']['form'] && 'old@example.test' === $after_failure['before']['properties']['mail']['recipient'] && 'Original subject' === $after_failure['before']['properties']['mail']['subject'] && false === $after_failure['before']['properties']['mail_2']['active'], $after_failure );
check( 'verification failure restores the exact guarded state', ! is_wp_error( $after_failure ) && WPCMCP_Guard::state_hash( $before_failure['before'] ) === WPCMCP_Guard::state_hash( $after_failure['before'] ), $after_failure );

check( 'the module provides no form delete ability', ! wp_has_ability( WPT_PREFIX . 'form-delete' ) && array( 'form-create', 'form-update' ) === array_values( array_intersect( array( 'form-create', 'form-update', 'form-delete' ), array_map( static function ( $name ) { return substr( $name, strlen( WPT_PREFIX ) ); }, array_keys( WPCMCP_Module_Registry::definitions() ) ) ) ) );

need( 'modules/external-bridge/class-wpcmcp-external-bridge.php' );
need( 'modules/meta-tools/class-wpcmcp-meta-tools.php' );
WPCMCP_External_Bridge::boot();
$bridge_unavailable = call( 'form-update', array( 'provider' => 'elementor-pro', 'bridge_ability' => 'elementor-pro/forms/update', 'bridge_arguments' => array( 'form_id' => '55' ), 'dry_run' => true ) );
check( 'Elementor returns a structured error without an enabled bridge profile', 'wpcmcp_elementor_bridge_unavailable' === code( $bridge_unavailable ) && 409 === err( $bridge_unavailable, 'status' ), $bridge_unavailable );

class WPT_FO2_Elementor_Ability {
	public function get_name() { return 'elementor-pro/forms/update'; }
	public function get_label() { return 'Update Elementor Form'; }
	public function get_description() { return 'Update an Elementor form.'; }
	public function get_input_schema() { return array( 'type' => 'object', 'properties' => array( 'form_id' => array( 'type' => 'string' ), 'mail' => array( 'type' => 'object', 'properties' => array( 'recipient' => array( 'type' => 'string' ) ), 'additionalProperties' => false ) ), 'required' => array( 'form_id' ), 'additionalProperties' => false ); }
	public function get_output_schema() { return array( 'type' => 'object', 'properties' => array( 'updated' => array( 'type' => 'boolean' ) ), 'required' => array( 'updated' ), 'additionalProperties' => false ); }
	public function get_meta() { return array(); }
	public function check_permissions( $input = null ) { return true; }
	public function execute( $input = array() ) { $GLOBALS['fo2_elementor_value'] = $input['form_id']; if ( isset( $input['mail']['recipient'] ) ) { $GLOBALS['fo2_elementor_recipient'] = $input['mail']['recipient']; } return array( 'updated' => true ); }
}
$fo2_elementor_callback = new WPT_FO2_Elementor_Ability();
wp_register_ability(
	$fo2_elementor_callback->get_name(),
	array(
		'label'              => $fo2_elementor_callback->get_label(),
		'description'        => $fo2_elementor_callback->get_description(),
		'category'           => 'elementor',
		'input_schema'       => $fo2_elementor_callback->get_input_schema(),
		'output_schema'      => $fo2_elementor_callback->get_output_schema(),
		'execute_callback'   => array( $fo2_elementor_callback, 'execute' ),
		'permission_callback' => array( $fo2_elementor_callback, 'check_permissions' ),
	)
);
$fo2_elementor_ability = wp_get_ability( $fo2_elementor_callback->get_name() );
add_filter( 'wpcmcp_meta_resolve_tool', static function ( $resolved, $name ) use ( $fo2_elementor_ability ) {
	if ( $name !== $fo2_elementor_ability->get_name() ) {
		return $resolved;
	}
	return array(
		'ability' => $fo2_elementor_ability,
		'profile' => array(
			'mode'    => 'write',
			'state'   => static function () { return array( 'form_id' => $GLOBALS['fo2_elementor_value'] ?? '', 'mail' => array( 'recipient' => $GLOBALS['fo2_elementor_recipient'] ?? '' ) ); },
			'restore' => static function ( $state ) { $GLOBALS['fo2_elementor_value'] = $state['form_id']; $GLOBALS['fo2_elementor_recipient'] = $state['mail']['recipient']; return true; },
		),
	);
}, 1, 2 );
$GLOBALS['fo2_elementor_value'] = '';
$GLOBALS['fo2_elementor_recipient'] = 'old@example.test';
$bridge_call = call( 'form-update', array( 'provider' => 'elementor-pro', 'bridge_ability' => 'elementor-pro/forms/update', 'bridge_arguments' => array( 'form_id' => '55' ), 'confirm' => true ) );
check( 'Elementor update is executed through the available external bridge', ! is_wp_error( $bridge_call ) && '55' === $GLOBALS['fo2_elementor_value'] && isset( $bridge_call['bridge_result']['results'][0]['status'] ) && 'ok' === $bridge_call['bridge_result']['results'][0]['status'], $bridge_call );
$bridge_recipient_input = array( 'provider' => 'elementor-pro', 'bridge_ability' => 'elementor-pro/forms/update', 'bridge_arguments' => array( 'form_id' => '55', 'mail' => array( 'recipient' => 'new@example.test' ) ) );
$bridge_recipient_dry = call( 'form-update', array_merge( $bridge_recipient_input, array( 'dry_run' => true ) ) );
check( 'Elementor dry run shows recipient changes separately', ! is_wp_error( $bridge_recipient_dry ) && 1 === count( $bridge_recipient_dry['recipient_changes'] ) && 'old@example.test' === $bridge_recipient_dry['recipient_changes'][0]['from'] && 'new@example.test' === $bridge_recipient_dry['recipient_changes'][0]['to'], $bridge_recipient_dry );
$bridge_recipient_denied = call( 'form-update', array_merge( $bridge_recipient_input, array( 'confirm' => true ) ) );
check( 'Elementor recipient change without confirm_recipient is refused', 'wpcmcp_recipient_confirmation_required' === code( $bridge_recipient_denied ), $bridge_recipient_denied );
$bridge_recipient_saved = call( 'form-update', array_merge( $bridge_recipient_input, array( 'confirm' => true, 'confirm_recipient' => 'new@example.test' ) ) );
check( 'Elementor recipient change is confirmed before the bridge executes', ! is_wp_error( $bridge_recipient_saved ) && 'new@example.test' === $GLOBALS['fo2_elementor_recipient'], $bridge_recipient_saved );

$GLOBALS['wps']['denied'] = array( 'manage_options' );
check( 'form writes require manage_options', 'ability_invalid_permissions' === code( fo2_call( 'form-update', array( 'form_id' => (string) $form_id, 'dry_run' => true ) ) ) );
finish();
