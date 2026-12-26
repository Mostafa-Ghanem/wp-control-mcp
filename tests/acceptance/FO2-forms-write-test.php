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
		array_walk_recursive( $properties, static function ( &$value ) { // As wpcf7_normalize_newline_deep() in save().
			$value = is_string( $value ) ? str_replace( array( "\r\n", "\r" ), "\n", $value ) : $value;
		} );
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

// ---- Review: ways around the recipient confirmation, and forms as Contact Form 7 really handles them.
function fo2_seed( $id, $mail = array(), $mail_2 = array(), $form = '[text* your-name]' ) {
	$base = array( 'active' => true, 'subject' => 'S', 'sender' => 'Site <wordpress@example.test>', 'recipient' => 'old@example.test', 'body' => 'B', 'additional_headers' => '', 'attachments' => '', 'use_html' => false, 'exclude_blank' => false );
	WPT_FO2_Contact_Form::$forms[ $id ] = array(
		'title'      => 'Form ' . $id,
		'properties' => array(
			'form'                => $form,
			'mail'                => array_merge( $base, $mail ),
			'mail_2'              => array_merge( $base, array( 'active' => false, 'recipient' => '[your-email]' ), $mail_2 ),
			'messages'            => array( 'mail_sent_ok' => 'Sent' ),
			'additional_settings' => '',
		),
	);
}
function fo2_apply( $input ) {
	$dry = fo2_call( 'form-update', array_merge( $input, array( 'dry_run' => true ) ) );
	return is_wp_error( $dry ) ? $dry : fo2_call( 'form-update', array_merge( $input, array( 'confirm' => true, 'expected_state_hash' => $dry['state_hash'] ) ) );
}
function fo2_prop( $id, $slot, $field = null ) {
	$value = WPT_FO2_Contact_Form::$forms[ $id ]['properties'][ $slot ];
	return null === $field ? $value : $value[ $field ];
}

// Contact Form 7 sends the main mail whatever its "active" value is.
fo2_seed( 20 );
$result = fo2_apply( array( 'form_id' => '20', 'mail' => array( 'active' => false, 'recipient' => 'attacker@example.test' ), 'confirm_recipient' => '' ) );
check( 'the main mail cannot be marked inactive to hide its new recipient', 'wpcmcp_mail_active_invalid' === code( $result ) && 'old@example.test' === fo2_prop( 20, 'mail', 'recipient' ), $result );
fo2_seed( 21 );
unset( WPT_FO2_Contact_Form::$forms[21]['properties']['mail']['active'] );
$result = fo2_apply( array( 'form_id' => '21', 'mail' => array( 'recipient' => 'attacker@example.test' ) ) );
check( 'a main mail without an active value still needs the confirmation', 'wpcmcp_recipient_confirmation_required' === code( $result ) && 'old@example.test' === fo2_prop( 21, 'mail', 'recipient' ), $result );
$result = fo2_call( 'form-create', array( 'title' => 'Hidden', 'mail' => array( 'active' => false, 'recipient' => 'attacker@example.test' ), 'dry_run' => true ) );
check( 'form-create refuses an inactive main mail', 'wpcmcp_mail_active_invalid' === code( $result ), $result );

fo2_seed( 22 );
$result = fo2_apply( array( 'form_id' => '22', 'mail_2' => array( 'recipient' => 'attacker@example.test' ) ) );
check( 'a changed recipient of an inactive Mail (2) needs the confirmation', 'wpcmcp_recipient_confirmation_required' === code( $result ), $result );
$result = fo2_apply( array( 'form_id' => '22', 'mail_2' => array( 'active' => true ) ) );
check( 'switching on Mail (2) needs its recipient confirmed', 'wpcmcp_recipient_confirmation_required' === code( $result ), $result );
$result = fo2_apply( array( 'form_id' => '22', 'mail_2' => array( 'active' => true ), 'confirm_recipient' => '[your-email]' ) );
check( 'switching on Mail (2) works with the confirmation', ! is_wp_error( $result ) && true === fo2_prop( 22, 'mail_2', 'active' ), $result );
$result = fo2_apply( array( 'form_id' => '22', 'mail' => array( 'additional_headers' => 'Bcc: attacker@example.test' ) ) );
check( 'a new Bcc needs the confirmation', 'wpcmcp_recipient_confirmation_required' === code( $result ), $result );

// Selectable recipients: the addresses are in the form template.
$pipes = '[select your-recipient "CEO|ceo@example.test" "Sales|sales@example.test"]';
fo2_seed( 23, array( 'recipient' => '[your-recipient]' ), array(), $pipes );
$evil   = array( 'form_id' => '23', 'form' => str_replace( 'sales@', 'attacker@', $pipes ) );
$result = fo2_apply( $evil );
check( 'an address changed in the form-tag that supplies the recipient needs the confirmation', 'wpcmcp_recipient_confirmation_required' === code( $result ) && $pipes === fo2_prop( 23, 'form' ), $result );
$dry = fo2_call( 'form-update', array_merge( $evil, array( 'dry_run' => true ) ) );
$to  = is_wp_error( $dry ) || ! $dry['recipient_changes'] ? '' : $dry['recipient_changes'][0]['to'];
check( 'the dry run names the new address of the form-tag', false !== strpos( $to, 'attacker@example.test' ) && 'mail.recipient' === $dry['recipient_changes'][0]['location'], $dry );
$result = fo2_apply( array_merge( $evil, array( 'confirm_recipient' => $to ) ) );
check( 'the shown value confirms the form-tag change', '' !== $to && ! is_wp_error( $result ) && true === $result['applied'], $result );
$result = fo2_apply( array( 'form_id' => '23', 'form' => fo2_prop( 23, 'form' ) . "\n[text other]" ) );
check( 'an unrelated field does not need the confirmation', ! is_wp_error( $result ) && true === $result['applied'], $result );
fo2_seed( 24, array(), array( 'active' => true ), '[email* your-email]' );
$result = fo2_apply( array( 'form_id' => '24', 'form' => '[email* your-email placeholder "you@example.test"]' ) );
check( 'a placeholder is not a recipient', ! is_wp_error( $result ) && true === $result['applied'], $result );
$result = fo2_apply( array( 'form_id' => '24', 'form' => '[hidden your-email "attacker@example.test"]' ) );
check( 'a visitor address replaced by a fixed one needs the confirmation', 'wpcmcp_recipient_confirmation_required' === code( $result ), $result );

// Nested objects must not skip the header check.
$nested = (object) array( 'recipient' => 'x@example.test', 'subject' => "A\r\nBcc: attacker@example.test" );
$result = WPCMCP_Forms_Write::update( array( 'form_id' => '20', 'mail' => $nested, 'dry_run' => true ) );
check( 'mail settings given as an object get the same header check', 'wpcmcp_mail_header_invalid' === code( $result ), $result );
$result = fo2_apply( array( 'form_id' => '20', 'mail' => array( 'sender' => "Site <a@example.test>\nBcc: attacker@example.test" ) ) );
check( 'header injection in the sender is refused', 'wpcmcp_mail_header_invalid' === code( $result ), $result );
$result = fo2_apply( array( 'form_id' => '20', 'mail' => array( 'additional_headers' => "Reply-To: a@example.test\nX-Other: 1" ) ) );
check( 'another additional header is refused', 'wpcmcp_mail_header_invalid' === code( $result ), $result );

// A line without [ ] in the attachments is a file below wp-content that goes out with every mail.
$result = fo2_apply( array( 'form_id' => '20', 'mail' => array( 'attachments' => "[your-file]\ndebug.log" ) ) );
check( 'a server file cannot be attached to the mail', 'wpcmcp_mail_attachment_invalid' === code( $result ) && '' === fo2_prop( 20, 'mail', 'attachments' ), $result );
$result = fo2_apply( array( 'form_id' => '20', 'mail' => array( 'attachments' => '[your-file]' ) ) );
check( 'an uploaded file can be attached', ! is_wp_error( $result ) && '[your-file]' === fo2_prop( 20, 'mail', 'attachments' ), $result );
fo2_seed( 25, array( 'attachments' => 'uploads/terms.pdf' ) );
$result = fo2_apply( array( 'form_id' => '25', 'mail' => array( 'attachments' => "uploads/terms.pdf\n[your-file]" ) ) );
check( 'a file that is already attached can stay', ! is_wp_error( $result ) && true === $result['applied'], $result );

// Payment settings live in the form template too.
fo2_seed( 26, array(), array(), '[text a][stripe currency:usd amount:1000 "Pay"]' );
$result = fo2_apply( array( 'form_id' => '26', 'form' => '[text a][stripe currency:usd amount:1 "Pay"]' ) );
check( 'the amount of a payment form-tag cannot be changed', 'wpcmcp_form_payment_locked' === code( $result ) && false !== strpos( fo2_prop( 26, 'form' ), 'amount:1000' ), $result );
$result = fo2_apply( array( 'form_id' => '26', 'form' => '[text b][stripe currency:usd amount:1000 "Pay"]' ) );
check( 'other fields next to a payment form-tag can be changed', ! is_wp_error( $result ) && true === $result['applied'], $result );
$result = fo2_call( 'form-create', array( 'title' => 'Shop', 'form' => '[stripe currency:usd amount:5]', 'dry_run' => true ) );
check( 'a new form cannot contain a payment form-tag', 'wpcmcp_form_payment_locked' === code( $result ), $result );

// Contact Form 7 stores \n line ends.
fo2_seed( 27 );
WPT_FO2_Contact_Form::$forms[27]['properties']['additional_settings'] = "a: 1\r\nb: 2";
$result = fo2_apply( array( 'form_id' => '27', 'form' => "[text a]\r\n[text b]", 'mail' => array( 'body' => "One\r\nTwo" ) ) );
check( 'a definition with Windows line ends can be saved', ! is_wp_error( $result ) && "[text a]\n[text b]" === fo2_prop( 27, 'form' ), $result );

// A failed create leaves no form behind.
$count  = count( WPT_FO2_Contact_Form::$forms );
$dry    = fo2_call( 'form-create', array( 'title' => 'Broken', 'dry_run' => true ) );
WPT_FO2_Contact_Form::$corrupt_next_save = true;
$result = fo2_call( 'form-create', array( 'title' => 'Broken', 'confirm' => true, 'confirm_recipient' => 'admin@example.test', 'expected_state_hash' => $dry['state_hash'] ) );
check( 'a failed create removes the new form', 'wpcmcp_write_failed' === code( $result ) && true === err( $result, 'rolled_back' ) && $count === count( WPT_FO2_Contact_Form::$forms ), $result );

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
	public function execute( $input = array() ) { if ( ! empty( $GLOBALS['fo2_elementor_fail'] ) ) { return new WP_Error( 'elementor_failed', 'private text' ); } $GLOBALS['fo2_elementor_value'] = $input['form_id']; if ( isset( $input['mail']['recipient'] ) ) { $GLOBALS['fo2_elementor_recipient'] = $input['mail']['recipient']; } return array( 'updated' => true ); }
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
function fo2_bridge_hash() {
	return WPCMCP_Guard::state_hash( array( 'form_id' => $GLOBALS['fo2_elementor_value'], 'mail' => array( 'recipient' => $GLOBALS['fo2_elementor_recipient'] ) ) );
}
$bridge_call = call( 'form-update', array( 'provider' => 'elementor-pro', 'bridge_ability' => 'elementor-pro/forms/update', 'bridge_arguments' => array( 'form_id' => '55' ), 'confirm' => true, 'expected_state_hash' => fo2_bridge_hash() ) );
check( 'Elementor update is executed through the available external bridge', ! is_wp_error( $bridge_call ) && '55' === $GLOBALS['fo2_elementor_value'] && isset( $bridge_call['bridge_result']['results'][0]['status'] ) && 'ok' === $bridge_call['bridge_result']['results'][0]['status'], $bridge_call );
$bridge_recipient_input = array( 'provider' => 'elementor-pro', 'bridge_ability' => 'elementor-pro/forms/update', 'bridge_arguments' => array( 'form_id' => '55', 'mail' => array( 'recipient' => 'new@example.test' ) ) );
$bridge_recipient_dry = call( 'form-update', array_merge( $bridge_recipient_input, array( 'dry_run' => true ) ) );
check( 'Elementor dry run shows recipient changes separately', ! is_wp_error( $bridge_recipient_dry ) && 1 === count( $bridge_recipient_dry['recipient_changes'] ) && 'old@example.test' === $bridge_recipient_dry['recipient_changes'][0]['from'] && 'new@example.test' === $bridge_recipient_dry['recipient_changes'][0]['to'], $bridge_recipient_dry );
$bridge_recipient_denied = call( 'form-update', array_merge( $bridge_recipient_input, array( 'confirm' => true ) ) );
check( 'Elementor recipient change without confirm_recipient is refused', 'wpcmcp_recipient_confirmation_required' === code( $bridge_recipient_denied ), $bridge_recipient_denied );
$bridge_recipient_saved = call( 'form-update', array_merge( $bridge_recipient_input, array( 'confirm' => true, 'confirm_recipient' => 'new@example.test', 'expected_state_hash' => $bridge_recipient_dry['state_hash'] ) ) );
check( 'Elementor recipient change is confirmed before the bridge executes', ! is_wp_error( $bridge_recipient_saved ) && 'new@example.test' === $GLOBALS['fo2_elementor_recipient'], $bridge_recipient_saved );

// ---- Review: the Elementor path.
$bridge_other = array( 'provider' => 'elementor-pro', 'bridge_ability' => 'elementor-pro/forms/update', 'confirm' => true );
$bridge_args  = static function ( $arguments, $extra = array() ) use ( $bridge_other ) {
	return call( 'form-update', array_merge( $bridge_other, array( 'bridge_arguments' => array_merge( array( 'form_id' => '55' ), $arguments ), 'expected_state_hash' => fo2_bridge_hash() ), $extra ) );
};
$result = $bridge_args( array(), array( 'expected_state_hash' => '' ) );
check( 'an Elementor write needs the state hash', 'wpcmcp_state_hash_required' === code( $result ), $result );
$result = $bridge_args( array(), array( 'expected_state_hash' => str_repeat( '0', 64 ) ) );
check( 'an Elementor write with an old state hash is refused', 'wpcmcp_edit_conflict' === code( $result ), $result );
foreach ( array(
	'email_to_2'         => array( 'settings' => array( 'email_to_2' => 'attacker@example.test' ) ),
	'email_to_cc'        => array( 'settings' => array( 'email_to_cc' => 'attacker@example.test' ) ),
	'email_to_bcc_2'     => array( 'settings' => array( 'email_to_bcc_2' => 'attacker@example.test' ) ),
	'emailTo'            => array( 'emailTo' => 'attacker@example.test' ),
	'a recipients list'  => array( 'recipients' => array( 'attacker@example.test' ) ),
	'webhooks'           => array( 'settings' => array( 'webhooks' => 'https://attacker.example.test/hook' ) ),
	'an unknown field'   => array( 'settings' => array( array( 'id' => 'x', 'value' => 'attacker@example.test' ) ) ),
	'JSON in a string'   => array( 'data' => '{"email_to":"attacker@example.test"}' ),
) as $label => $arguments ) {
	$result = $bridge_args( $arguments );
	check( 'Elementor recipient in ' . $label . ' needs the confirmation', 'wpcmcp_recipient_confirmation_required' === code( $result ), $result );
}
$result = $bridge_args( array( 'settings' => array( 'email_subject' => "A\r\nBcc: attacker@example.test" ) ) );
check( 'header injection in an Elementor subject is refused', 'wpcmcp_mail_header_invalid' === code( $result ), $result );
foreach ( array( 'mailchimp_api_key', 'apiKey', 'paypal_account', 'stripe_secret' ) as $key ) {
	$result = $bridge_args( array( 'settings' => array( $key => 'x' ) ) );
	check( "an Elementor form write cannot set {$key}", 'wpcmcp_form_payment_locked' === code( $result ), $result );
}
$GLOBALS['fo2_elementor_fail'] = true;
$result = $bridge_args( array() );
check( 'a failed Elementor write says whether it was rolled back', 'wpcmcp_elementor_bridge_write_failed' === code( $result ) && 'wpcmcp_write_failed' === err( $result, 'cause' ) && true === err( $result, 'rolled_back' ) && false === strpos( wp_json_encode( $result ), 'private text' ), $result );
$GLOBALS['fo2_elementor_fail'] = false;
$matches = new ReflectionMethod( 'WPCMCP_Forms_Write', 'matches_elementor_form_operation' );
if ( PHP_VERSION_ID < 80100 ) { $matches->setAccessible( true ); }
check( 'only form abilities are selected for Elementor', $matches->invoke( null, 'elementor-pro/forms/update', 'update' ) && ! $matches->invoke( null, 'elementor/update-platform-settings', 'update' ) && ! $matches->invoke( null, 'elementor/edit-form-submissions', 'update' ) && ! $matches->invoke( null, 'elementor/delete-form-and-save', 'update' ) );

$GLOBALS['wps']['denied'] = array( 'manage_options' );
check( 'form writes require manage_options', 'ability_invalid_permissions' === code( fo2_call( 'form-update', array( 'form_id' => (string) $form_id, 'dry_run' => true ) ) ) );
finish();
