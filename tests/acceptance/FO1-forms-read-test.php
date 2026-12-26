<?php
/** FO1: form-list, form-entry-list, form-entry-get. Task: docs/tasks/FO1.md. */
require __DIR__ . '/../lib/harness.php';

class WPT_FO1_Elementor_Query {
	public static function get_instance() { return new self(); }

	/** Like Elementor Pro: no ORDER BY unless asked, and a page past the end is replaced by the last page. */
	public function get_submissions( $args = array() ) {
		$GLOBALS['fo1_query_args'] = $args;
		$rows = isset( $GLOBALS['fo1_submissions'] ) ? $GLOBALS['fo1_submissions'] : array();
		if ( isset( $args['filters']['form']['value'] ) ) {
			$want = $args['filters']['form']['value'];
			$rows = array_values( array_filter( $rows, static function ( $r ) use ( $want ) { return $r['post']['id'] . '_' . $r['form']['element_id'] === $want; } ) );
		}
		if ( ! empty( $args['order'] ) ) {
			$sign = 'DESC' === strtoupper( $args['order']['order'] ) ? -1 : 1; $by = $args['order']['by'];
			usort( $rows, static function ( $x, $y ) use ( $sign, $by ) { return $sign * ( $x[ $by ] <=> $y[ $by ] ); } );
		}
		$per_page = isset( $args['per_page'] ) ? (int) $args['per_page'] : 10;
		$total    = count( $rows );
		$last     = max( 1, (int) ceil( $total / $per_page ) );
		$page     = min( $last, isset( $args['page'] ) ? (int) $args['page'] : 1 );
		return array(
			'data' => array_slice( $rows, ( $page - 1 ) * $per_page, $per_page ),
			'meta' => array( 'pagination' => array( 'current_page' => $page, 'per_page' => $per_page, 'total' => $total, 'last_page' => $last ) ),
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
register_post_type( 'page', array( 'public' => true, 'show_ui' => true ) );
register_post_type( 'revision' );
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
check( 'the form in the page is listed', ! is_wp_error( $list ) && array( '41_form42' ) === array_column( $list['items'], 'form_id' ), $list );
check( 'form list contains no email address from the test data', ! is_wp_error( $list ) && false === strpos( wp_json_encode( $list ), 'visitor@example.test' ), $list );
$entries = call( 'form-entry-list', array( 'provider' => 'elementor-pro', 'form_id' => '41_form42', 'page' => 1, 'per_page' => 50 ) );
check( 'entry list hides submitted field values', ! is_wp_error( $entries ) && false === strpos( wp_json_encode( $entries ), 'visitor@example.test' ) && false === strpos( wp_json_encode( $entries ), 'Private test message' ), $entries );

$entry = call( 'form-entry-get', array( 'provider' => 'elementor-pro', 'form_id' => '41_form42', 'entry_id' => '201' ) );
$audit = audits();
$last  = end( $audit );
check( 'entry get returns the submitted values', ! is_wp_error( $entry ) && false !== strpos( wp_json_encode( $entry ), 'visitor@example.test' ), $entry );
check( 'reading an entry writes an audit entry without the values', $last && 'form-entry-get' === $last['ability_name'] && 'success' === $last['status'] && false === strpos( wp_json_encode( $last ), 'visitor@example.test' ) && false === strpos( wp_json_encode( $last ), 'Private test message' ), $last );


/* ---- The audit entry is a condition for showing personal data. ---- */
function fo1_get( $provider, $form_id, $entry_id ) { return call( 'form-entry-get', array( 'provider' => $provider, 'form_id' => $form_id, 'entry_id' => $entry_id ) ); }
function fo1_list( $provider, $form_id, $page = 1, $per_page = 50 ) { return call( 'form-entry-list', array( 'provider' => $provider, 'form_id' => $form_id, 'page' => $page, 'per_page' => $per_page ) ); }
function fo1_forms( $provider ) { $r = call( 'form-list', array( 'provider' => $provider ) ); $o = array(); foreach ( is_wp_error( $r ) ? array() : $r['items'] as $f ) { $o[ $f['form_id'] ] = $f; } return $o; }
function fo1_ids( $r ) { return is_wp_error( $r ) ? $r->get_error_code() : array_column( $r['items'], 'entry_id' ); }

$w['fail_insert'] = 'wpcmcp_audit';
$log = ini_set( 'error_log', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null' );
$r   = fo1_get( 'elementor-pro', '41_form42', '201' );
ini_set( 'error_log', (string) $log );
$w['fail_insert'] = null;
check( 'no values are returned when the audit entry cannot be written', 'wpcmcp_form_audit_failed' === code( $r ) && 500 === err( $r, 'status' ), $r );
check( 'the audit failure error holds no value', is_wp_error( $r ) && false === strpos( $r->get_error_message() . json_encode( $r->get_error_data() ), 'visitor@' ), $r );

/* ---- IDs are identifiers, not free text that ends up in the audit log. ---- */
$n = count( audits() );
foreach ( array( '201 visitor@example.test', '201abc', '0201', '-201', '201.0', "201\n", '0', '99999999999999999999999' ) as $bad ) {
	$r = fo1_get( 'elementor-pro', '41_form42', $bad );
	check( 'entry_id is refused: ' . json_encode( $bad ), 'wpcmcp_form_entry_not_found' === code( $r ), $r );
}
foreach ( array( '41 x_form42', '041_form42', '-41_form42', "41_form42\n", '41_form42 visitor@example.test', '41', '41_', '_form42' ) as $bad ) {
	check( 'form_id is refused by entry-get: ' . json_encode( $bad ), 'wpcmcp_form_not_found' === code( $r = fo1_get( 'elementor-pro', $bad, '201' ) ), $r );
	check( 'form_id is refused by entry-list: ' . json_encode( $bad ), 'wpcmcp_form_not_found' === code( $r = fo1_list( 'elementor-pro', $bad ) ), $r );
}
check( 'refused IDs write nothing to the audit log', count( audits() ) === $n, count( audits() ) - $n );
check( 'an underscore in the element ID keeps its own error', 'wpcmcp_elementor_form_id_unsupported' === code( $r = fo1_get( 'elementor-pro', '41_a_b', '201' ) ), $r );
check( 'an entry of another form is not found', 'wpcmcp_form_entry_not_found' === code( $r = fo1_get( 'elementor-pro', '41_other', '201' ) ), $r );

/* ---- Elementor: forms outside pages, order and paging. ---- */
function fo1_form_widget( $id, $name ) { return array( 'id' => $id, 'elType' => 'widget', 'widgetType' => 'form', 'settings' => array( 'form_name' => $name ) ); }
function fo1_elementor( $id, $type, $elements ) { wps_post( $id, array( 'post_type' => $type, 'post_status' => 'publish', 'post_title' => "Post $id" ) ); update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( $elements ) ) ); }
register_post_type( 'elementor_library', array( 'public' => true, 'show_ui' => true, 'exclude_from_search' => true ) );
fo1_elementor( 60, 'elementor_library', array( array( 'id' => 's1', 'elements' => array( fo1_form_widget( 'popup1', 'Popup Form' ) ) ) ) );
fo1_elementor( 61, 'elementor_library', array( fo1_form_widget( 'inner1', 'Global Form' ) ) );
fo1_elementor( 62, 'page', array( array( 'id' => 'glob1', 'elType' => 'widget', 'widgetType' => 'global', 'templateID' => 61 ) ) );
fo1_elementor( 63, 'revision', array( fo1_form_widget( 'rev1', 'Old Form' ) ) );
// Elementor keeps the forms that received entries in this meta, also after the widget is deleted.
wps_post( 64, array( 'post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Emptied' ) );
update_post_meta( 64, '__elementor_forms_snapshot', wp_slash( wp_json_encode( array( array( 'id' => 'gone1', 'name' => 'Deleted "Form"', 'fields' => array() ) ) ) ) );
update_post_meta( 41, '__elementor_forms_snapshot', wp_slash( wp_json_encode( array( array( 'id' => 'form42', 'name' => 'Contact Form', 'fields' => array() ) ) ) ) );
foreach ( range( 1000, 1450 ) as $id ) { wps_post( $id, array( 'post_type' => 'page', 'post_status' => 'publish' ) ); }
fo1_elementor( 1451, 'page', array( fo1_form_widget( 'late1', 'Late Form' ) ) );
$list  = call( 'form-list', array( 'provider' => 'elementor-pro' ) );
$forms = fo1_forms( 'elementor-pro' );
check( 'forms in templates and popups are listed', isset( $forms['60_popup1'] ) && 'Popup Form' === $forms['60_popup1']['name'], $forms );
check( 'a global form is listed under the ID its entries are stored with', isset( $forms['61_glob1'] ) && 'Global Form' === $forms['61_glob1']['name'], $forms );
check( 'a deleted form that has entries is listed', isset( $forms['64_gone1'] ) && 'Deleted "Form"' === $forms['64_gone1']['name'], $forms );
check( 'revisions are not listed', ! isset( $forms['63_rev1'] ), $forms );
check( 'forms after the first batches of posts are listed', isset( $forms['1451_late1'] ), array_keys( $forms ) );
check( 'no form is listed twice', ! is_wp_error( $list ) && count( $list['items'] ) === count( $forms ), $list );
check( 'posts are read in batches', isset( $w['last_query']['posts_per_page'] ) && $w['last_query']['posts_per_page'] > 0, $w['last_query'] ?? null );

$GLOBALS['fo1_submissions'] = array();
foreach ( array( 3, 1, 5, 2, 4 ) as $i ) {
	$GLOBALS['fo1_submissions'][] = array( 'id' => 300 + $i, 'post' => array( 'id' => 41 ), 'form' => array( 'element_id' => 'form42' ), 'created_at' => '2026-12-20 10:00:00', 'status' => 'new', 'values' => array( array( 'key' => 'email', 'value' => "p$i@example.test" ) ) );
}
check( 'elementor entries are newest first', array( '305', '304' ) === fo1_ids( $r = fo1_list( 'elementor-pro', '41_form42', 1, 2 ) ) && 5 === $r['total'], $r );
check( 'elementor last page', array( '301' ) === fo1_ids( $r = fo1_list( 'elementor-pro', '41_form42', 3, 2 ) ), $r );
check( 'an elementor page past the end is empty, not the last page again', array() === fo1_ids( $r = fo1_list( 'elementor-pro', '41_form42', 4, 2 ) ) && 5 === $r['total'], $r );
check( 'more than 50 per page is refused', 'ability_invalid_input' === code( fo1_list( 'elementor-pro', '41_form42', 1, 51 ) ) );

/** The values must be a JSON object, whatever the field keys are. */
function fo1_json_object( $r ) { return ! is_wp_error( $r ) && '{' === substr( json_encode( $r['values'] ), 0, 1 ); }
$GLOBALS['fo1_submissions'][] = array( 'id' => 400, 'post' => array( 'id' => 41 ), 'form' => array( 'element_id' => 'form42' ), 'created_at' => '2026-12-20 10:00:00', 'status' => 'new', 'values' => array() );
check( 'an entry without values gives an empty object', fo1_json_object( $r = fo1_get( 'elementor-pro', '41_form42', '400' ) ), $r );

/* ---- Contact Form 7. ---- */
if ( true ) { // Declared only here: the first check needs a site without form plugins.
class WPCF7_ContactForm {
	private $id;
	public function __construct( $id = 0 ) { $this->id = $id; }
	public static function find( $args = '' ) { return array( new self( 70 ) ); }
	public function id() { return $this->id; }
	public function title() { return 'CF7 Form'; }
}
}
$forms = fo1_forms( 'contact-form-7' );
check( 'contact form 7 forms are listed without entries', isset( $forms['70'] ) && 'CF7 Form' === $forms['70']['name'] && false === $forms['70']['entries_supported'], $forms );
check( 'contact form 7 entry list says entries are not stored', 'wpcmcp_form_entries_not_stored' === code( fo1_list( 'contact-form-7', '70' ) ) );
check( 'contact form 7 entry get says entries are not stored', 'wpcmcp_form_entries_not_stored' === code( fo1_get( 'contact-form-7', '70', '1' ) ) );

/* ---- WPForms: like the real class, objects come from obj() or __get(), and isset() on them is false. ---- */
class FO1_WPForms { public $reg = array(); public function __get( $n ) { return $this->reg[ $n ] ?? null; } public function obj( string $n ) { return $this->reg[ $n ] ?? null; } }
class FO1_WPForms_Form { public function get( $id = '', array $args = array() ) { $p = get_post( $id ); return $p && 'wpforms' === $p->post_type ? $p : false; } }
class FO1_WPForms_Entry {
	public $rows = array();
	public function get( $id, $args = array() ) { return $this->rows[ $id ] ?? null; }
	public function get_entries( $args = array(), $count = false ) {
		$r = array_filter( $this->rows, static function ( $e ) use ( $args ) { return (int) $e->form_id === (int) $args['form_id']; } ); krsort( $r );
		return $count ? count( $r ) : array_slice( array_values( $r ), $args['offset'], $args['number'] );
	}
}
$GLOBALS['fo1_wpforms'] = new FO1_WPForms();
$GLOBALS['fo1_wpforms']->reg['form'] = new FO1_WPForms_Form();
if ( true ) { function wpforms() { return $GLOBALS['fo1_wpforms']; } }
wps_post( 80, array( 'post_type' => 'wpforms', 'post_status' => 'publish', 'post_title' => 'WPF' ) );
wps_post( 81, array( 'post_type' => 'wpforms', 'post_status' => 'publish', 'post_title' => 'WPF 2' ) );
$forms = fo1_forms( 'wpforms' );
check( 'WPForms Lite forms are listed without entries', isset( $forms['80'] ) && false === $forms['80']['entries_supported'], $forms );
check( 'WPForms Lite entry list says entries are not stored', 'wpcmcp_form_entries_not_stored' === code( $r = fo1_list( 'wpforms', '80' ) ), $r );
check( 'WPForms Lite entry get says entries are not stored', 'wpcmcp_form_entries_not_stored' === code( $r = fo1_get( 'wpforms', '80', '1' ) ), $r );
$api = new FO1_WPForms_Entry();
$GLOBALS['fo1_wpforms']->reg['entry'] = $api;
foreach ( array( 1 => array( '', '0' ), 2 => array( '', '1' ), 3 => array( 'partial', '0' ) ) as $i => $x ) {
	$api->rows[ $i ] = (object) array( 'entry_id' => (string) $i, 'form_id' => '80', 'status' => $x[0], 'viewed' => $x[1], 'date' => '2026-12-20 10:00:00', 'fields' => json_encode( array( 0 => array( 'id' => 0, 'name' => 'Name', 'value' => 'Wp Visitor' ), 1 => array( 'id' => 1, 'name' => 'Email', 'value' => 'wpf@example.test' ) ) ) );
}
$forms = fo1_forms( 'wpforms' );
check( 'WPForms Pro forms are listed with entries', isset( $forms['80'] ) && true === $forms['80']['entries_supported'], $forms );
$r = fo1_list( 'wpforms', '80', 1, 2 );
check( 'WPForms entries are listed', array( '3', '2' ) === fo1_ids( $r ) && 3 === $r['total'], $r );
check( 'WPForms list hides the values', ! is_wp_error( $r ) && false === strpos( json_encode( $r ), 'wpf@' ), $r );
check( 'WPForms status keeps the stored status, else read or unread', array( 'partial', 'read' ) === ( is_wp_error( $r ) ? array() : array_column( $r['items'], 'status' ) ), $r );
$r = fo1_get( 'wpforms', '80', '1' );
check( 'WPForms entry values are read', ! is_wp_error( $r ) && array( 'Wp Visitor', 'wpf@example.test' ) === array_values( (array) $r['values'] ), $r );
check( 'WPForms values with keys 0 and 1 are an object', fo1_json_object( $r ), $r );
check( 'WPForms entry of another form is not found', 'wpcmcp_form_entry_not_found' === code( $r = fo1_get( 'wpforms', '81', '1' ) ), $r );
check( 'WPForms refuses a loose form ID', 'wpcmcp_form_not_found' === code( $r = fo1_get( 'wpforms', '80 wpf@example.test', '1' ) ), $r );
unset( $api->rows );
$GLOBALS['fo1_wpforms']->reg['entry'] = new stdClass();
check( 'a WPForms entry object without the read methods is an API error', 'wpcmcp_wpforms_api_unavailable' === code( $r = fo1_list( 'wpforms', '80' ) ), $r );

/* ---- Gravity Forms: get_forms() gives active forms only; names, addresses and checkboxes use sub-inputs. ---- */
if ( true ) { // Declared only here: the first check needs a site without form plugins.
class GFAPI {
	public static $sorting;
	private static $forms = array( 90 => true, 91 => false );
	public static function get_forms( $active = true, $trash = false ) { $o = array(); foreach ( self::$forms as $id => $on ) { if ( $on === (bool) $active ) { $o[] = self::get_form( $id ); } } return $o; }
	public static function get_form( $id ) { return isset( self::$forms[ $id ] ) ? array( 'id' => $id, 'title' => "GF $id", 'is_active' => self::$forms[ $id ] ? '1' : '0', 'fields' => array( (object) array( 'id' => 1 ), (object) array( 'id' => 2 ), (object) array( 'id' => 3 ) ) ) : false; }
	public static function get_entry( $id ) { return 500 === (int) $id ? array( 'id' => '500', 'form_id' => '90', 'date_created' => '2026-12-20 10:00:00', 'status' => 'active', 'ip' => '192.0.2.7', 'source_url' => 'https://example.test/?t=1', '1.3' => 'Grav', '1.6' => 'Visitor', '2' => 'gf@example.test', '3.1' => 'Yes' ) : new WP_Error( 'not_found', 'secret detail' ); }
	public static function get_entries( $form_ids, $search = array(), $sorting = null, $paging = null, &$total = null ) { self::$sorting = $sorting; $total = 1; return $paging['offset'] ? array() : array( self::get_entry( 500 ) ); }
}
}
$forms = fo1_forms( 'gravity-forms' );
check( 'active and inactive Gravity forms are listed', array( 90, 91 ) === array_keys( $forms ) && 'active' === $forms['90']['status'] && 'inactive' === $forms['91']['status'], $forms );
$r = fo1_list( 'gravity-forms', '90' );
check( 'Gravity entries are listed without values', array( '500' ) === fo1_ids( $r ) && 1 === $r['total'] && false === strpos( json_encode( $r ), 'gf@' ), $r );
check( 'Gravity entries are sorted by the unique ID', 'id' === ( GFAPI::$sorting['key'] ?? '' ) && 'DESC' === GFAPI::$sorting['direction'], GFAPI::$sorting );
$r = fo1_get( 'gravity-forms', '90', '500' );
check( 'Gravity values include every sub-input and nothing else', ! is_wp_error( $r ) && array( 'field_1.3' => 'Grav', 'field_1.6' => 'Visitor', 'field_2' => 'gf@example.test', 'field_3.1' => 'Yes' ) === (array) $r['values'], $r );
check( 'Gravity entry of another form is not found', 'wpcmcp_form_entry_not_found' === code( fo1_get( 'gravity-forms', '91', '500' ) ) );
$r = fo1_get( 'gravity-forms', '90', '501' );
check( 'a missing Gravity entry gives our own error', 'wpcmcp_form_entry_not_found' === code( $r ) && false === strpos( $r->get_error_message(), 'secret' ), $r );

/* ---- Fluent Forms: the response also holds the form's nonce and captcha answers. ---- */
class FO1_Fluent {
	public function forms( $atts = array(), $with = false ) { return array( 'last_page' => 2, 'data' => array( (object) array( 'id' => 94 + $atts['page'], 'title' => 'FF ' . $atts['page'], 'status' => 'published' ) ) ); }
	public function find( $id ) { return in_array( (int) $id, array( 95, 96 ), true ) ? (object) array( 'id' => $id ) : null; }
	public function entryInstance( $id ) { return new FO1_Fluent_Entry( (int) $id ); }
}
class FO1_Fluent_Entry {
	private $form;
	public function __construct( $form ) { $this->form = $form; }
	private function row() { return (object) array( 'id' => 600, 'form_id' => 95, 'status' => 'unread', 'created_at' => '2026-12-20 10:00:00', 'response' => array( 'email' => 'ff@example.test', 'names' => array( 'first_name' => 'Flu' ), '_wp_http_referer' => '/x', '_fluentform_95_fluentformnonce' => 'abc123nonce', '__fluent_form_embded_post_id' => '7', 'g-recaptcha-response' => 'captchatoken' ) ); }
	/** Like the real one, the total is 0 for a page after the first: count() runs with the offset. */
	public function entries( $atts = array(), $f = false ) { return array( 'total' => $atts['page'] > 1 ? 0 : 1, 'data' => 95 === $this->form && 1 === $atts['page'] ? array( $this->row() ) : array() ); }
	public function entry( $id, $f = false ) { return 95 === $this->form && 600 === (int) $id ? array( 'submission' => $this->row() ) : null; }
}
if ( true ) { function fluentFormApi( $m = 'forms' ) { return new FO1_Fluent(); } }
check( 'Fluent forms of every page are listed', array( 95, 96 ) === array_keys( $r = fo1_forms( 'fluent-forms' ) ), $r );
$r = fo1_list( 'fluent-forms', '95' );
check( 'Fluent entries are listed without values', array( '600' ) === fo1_ids( $r ) && false === strpos( json_encode( $r ), 'ff@' ), $r );
check( 'Fluent total is right after page 1', array() === fo1_ids( $r = fo1_list( 'fluent-forms', '95', 2 ) ) && 1 === $r['total'], $r );
$r = fo1_get( 'fluent-forms', '95', '600' );
check( 'Fluent values hold the fields without nonce, referer and captcha', ! is_wp_error( $r ) && array( 'email' => 'ff@example.test', 'names' => array( 'first_name' => 'Flu' ) ) === (array) $r['values'], $r );
check( 'Fluent entry of another form is not found', 'wpcmcp_form_entry_not_found' === code( fo1_get( 'fluent-forms', '96', '600' ) ) );
check( 'Fluent refuses a loose entry ID', 'wpcmcp_form_entry_not_found' === code( $r = fo1_get( 'fluent-forms', '95', '600 ff@example.test' ) ), $r );

/* ---- Every provider together, and what the audit log holds. ---- */
$list = call( 'form-list' );
check( 'form-list merges all five providers', ! is_wp_error( $list ) && 5 === count( array_unique( array_column( $list['items'], 'provider' ) ) ), is_wp_error( $list ) ? $list : null );
$log = json_encode( audits() );
foreach ( array( '@example.test', 'Wp Visitor', 'Grav', 'Flu"', 'Private test' ) as $value ) { check( "the audit log never holds $value", false === strpos( $log, $value ) ); }
check( 'list calls write no audit entry with values', 'gravity-forms:90:500' === ( array_column( audits(), 'resource_id' )[ count( audits() ) - 2 ] ?? '' ) && 'fluent-forms:95:600' === last_audit( 'resource_id' ), array_column( audits(), 'resource_id' ) );

$w['denied'] = array( 'manage_options' );
foreach ( array( 'form-list' => array(), 'form-entry-list' => array( 'provider' => 'wpforms', 'form_id' => '80' ) ) as $ability => $input ) { check( "$ability is refused without manage_options", 'ability_invalid_permissions' === code( call( $ability, $input ) ) ); }
check( 'service user without manage_options is refused', 'ability_invalid_permissions' === code( call( 'form-entry-get', array( 'provider' => 'elementor-pro', 'form_id' => '41_form42', 'entry_id' => '201' ) ) ) );
finish();
