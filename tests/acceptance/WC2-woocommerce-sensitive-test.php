<?php
/** WC2: orders, refunds, email, gateways and customer data behind a separate danger profile. */
require __DIR__ . '/../lib/harness.php';

load_foundation();
need( 'modules/meta-tools/module.php' );
need( 'modules/external-bridge/module.php' );
check( 'external-bridge module loads', true === WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/external-bridge' ) );
check( 'meta-tools module loads', true === WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/meta-tools' ) );
WPCMCP_Module_Registry::register_abilities();
WPCMCP_Module_Registry::boot();

final class WC2_Fake_Date {
	private $timestamp;
	public function __construct( $timestamp ) { $this->timestamp = (int) $timestamp; }
	public function getTimestamp() { return $this->timestamp; }
}

final class WC2_Fake_Refund {
	private $amount;
	private $created;
	public function __construct( $amount, $created ) { $this->amount = (string) $amount; $this->created = new WC2_Fake_Date( $created ); }
	public function get_amount() { return $this->amount; }
	public function get_date_created() { return $this->created; }
}

final class WC2_Fake_Order {
	private $id;
	private $number;
	private $email;
	private $remaining;
	private $refunds;
	private $status;
	public function __construct( $id, $number, $email, $remaining, $refunds = array(), $status = 'pending' ) {
		$this->id = (int) $id;
		$this->number = (string) $number;
		$this->email = (string) $email;
		$this->remaining = (string) $remaining;
		$this->refunds = $refunds;
		$this->status = (string) $status;
	}
	public function get_id() { return $this->id; }
	public function get_order_number() { return $this->number; }
	public function get_billing_email() { return $this->email; }
	public function get_remaining_refund_amount() {
		// Runs a second request between the checks and the claim of the first one.
		$other = $GLOBALS['wc2']['on_remaining'];
		$GLOBALS['wc2']['on_remaining'] = null;
		if ( is_callable( $other ) ) { $other(); $GLOBALS['wc2']['stale_cache'] = true; }
		return $this->remaining;
	}
	public function get_refunds() { return $this->refunds; }
	public function get_status() { return $this->status; }
}

$GLOBALS['wc2'] = array(
	'hpos' => false,
	'orders' => array(),
	'calls' => array(),
	'queries' => array(),
	'gateway_calls' => 0,
	'gateway_unknown' => false,
	'refund_error' => null,
	'on_remaining' => null,
	'stale_cache' => false, // The option cache of this request misses a row that another request wrote.
	'db_fails' => false,
	'lock_log' => array(),
);

/** Named locks of the database. Any other statement is an error. */
final class WC2_Fake_Wpdb {
	public $options = 'wp_options';
	public function prepare( $sql, ...$args ) { return array( $sql, $args ); }
	public function get_var( $query ) {
		if ( false !== strpos( $query[0], 'GET_LOCK' ) ) {
			$GLOBALS['wc2']['lock_log'][] = 'lock';
			return $GLOBALS['wc2']['db_fails'] ? null : '1';
		}
		if ( false !== strpos( $query[0], 'RELEASE_LOCK' ) ) {
			$GLOBALS['wc2']['lock_log'][] = 'release';
			return '1';
		}
		throw new RuntimeException( 'Unexpected SQL: ' . $query[0] );
	}
}
if ( ! function_exists( 'wp_cache_delete' ) ) {
	function wp_cache_delete( $key, $group = '' ) {
		$GLOBALS['wc2']['lock_log'][] = 'fresh ' . $key;
		return true;
	}
}
$GLOBALS['wpdb'] = new WC2_Fake_Wpdb();

function wc_get_order( $id ) {
	$GLOBALS['wc2']['queries'][] = array( 'kind' => 'order', 'hpos' => $GLOBALS['wc2']['hpos'], 'id' => (int) $id );
	return isset( $GLOBALS['wc2']['orders'][ (int) $id ] ) ? $GLOBALS['wc2']['orders'][ (int) $id ] : false;
}
function wc_get_orders( $args = array() ) {
	$GLOBALS['wc2']['queries'][] = array( 'kind' => 'orders', 'hpos' => $GLOBALS['wc2']['hpos'], 'args' => $args );
	return array_values( $GLOBALS['wc2']['orders'] );
}
if ( ! function_exists( 'wc_get_price_decimals' ) ) {
	function wc_get_price_decimals() { return 2; }
}
if ( ! function_exists( 'wc_format_decimal' ) ) {
	function wc_format_decimal( $value, $dp = 2, $trim_zeros = false ) { return number_format( (float) $value, (int) $dp, '.', '' ); }
}
if ( ! function_exists( 'add_option' ) ) {
	function add_option( $name, $value = '', $deprecated = '', $autoload = 'yes' ) {
		// Core checks its cache first and then inserts with ON DUPLICATE KEY UPDATE, so a race overwrites and returns true.
		if ( ! $GLOBALS['wc2']['stale_cache'] && array_key_exists( $name, $GLOBALS['wps']['options'] ) ) { return false; }
		return update_option( $name, $value );
	}
}

function wc2_register( $name, $callback, $properties = array(), $required = array(), $permission = null ) {
	wp_register_ability(
		$name,
		array(
			'label'               => $name,
			'description'         => 'WC2 fixture for ' . $name . '.',
			'category'            => 'wc2-test',
			'input_schema'        => array( 'type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false ),
			'output_schema'       => array(),
			'execute_callback'    => $callback,
			'permission_callback' => null === $permission ? static function () { return current_user_can( 'manage_woocommerce' ); } : $permission,
			'meta'                => array( 'annotations' => array( 'readonly' => false ) ),
		)
	);
}
function wc2_run( $name, $arguments = array(), $confirm = null ) {
	$call = array( 'name' => $name, 'arguments' => $arguments );
	if ( null !== $confirm ) { $call['confirm'] = $confirm; }
	$r = call( 'tools-execute', array( 'calls' => array( $call ) ) );
	return is_wp_error( $r ) ? array( 'status' => 'error', 'error' => array( 'code' => $r->get_error_code() ) ) : ( isset( $r['results'][0] ) ? $r['results'][0] : array() );
}
function wc2_names() {
	return array(
		'woocommerce/orders-query',
		'woocommerce/order-notes-query',
		'woocommerce/order-refunds-query',
		'woocommerce/customers-query',
		'woocommerce/order-create',
		'woocommerce/order-update',
		'woocommerce/order-update-status',
		'woocommerce/order-add-note',
		'woocommerce/order-send-email',
		'woocommerce/order-refund-create',
		'woocommerce/payment-gateway-update',
		'woocommerce/settings-update',
		'woocommerce/customer-update',
	);
}
function wc2_register_abilities() {
	$text = array( 'type' => 'string' );
	$int = array( 'type' => 'integer', 'minimum' => 1 );
	$by_order = static function ( $input = array() ) {
		$id = is_array( $input ) ? (int) ( $input['id'] ?? 0 ) : 0;
		return $id > 0 && current_user_can( 'edit_shop_orders', $id );
	};
	$record = static function ( $name ) {
		return static function ( $input = array() ) use ( $name ) {
			$GLOBALS['wc2']['calls'][] = array( 'name' => $name, 'input' => is_array( $input ) ? $input : array() );
			if ( 'woocommerce/order-refund-create' === $name && ! empty( $input['refund_payment'] ) ) {
				$GLOBALS['wc2']['gateway_calls']++;
			}
			if ( 'woocommerce/orders-query' === $name ) {
				return array( 'orders' => array_map( static function ( $order ) { return array( 'id' => $order->get_id() ); }, wc_get_orders( array( 'limit' => 10 ) ) ) );
			}
			if ( 'woocommerce/order-refund-create' === $name && ! empty( $GLOBALS['wc2']['gateway_unknown'] ) ) {
				return new WP_Error( 'woocommerce_ability_order_refund_gateway_failed', 'The payment gateway did not refund the payment, so no refund was created: timeout', array( 'status' => 502 ) );
			}
			if ( 'woocommerce/order-refund-create' === $name && null !== $GLOBALS['wc2']['refund_error'] ) {
				if ( $GLOBALS['wc2']['refund_error'] instanceof Throwable ) { throw $GLOBALS['wc2']['refund_error']; }
				return $GLOBALS['wc2']['refund_error'];
			}
			return array( 'ok' => true );
		};
	};
	wc2_register( 'woocommerce/orders-query', $record( 'woocommerce/orders-query' ), array( 'limit' => array( 'type' => 'integer' ) ) );
	wc2_register( 'woocommerce/order-notes-query', $record( 'woocommerce/order-notes-query' ), array( 'id' => $int ), array( 'id' ), $by_order );
	wc2_register( 'woocommerce/order-refunds-query', $record( 'woocommerce/order-refunds-query' ), array( 'id' => $int ), array( 'id' ), $by_order );
	wc2_register( 'woocommerce/customers-query', $record( 'woocommerce/customers-query' ), array( 'search' => $text ) );
	wc2_register( 'woocommerce/order-create', $record( 'woocommerce/order-create' ), array( 'customer_id' => $int, 'status' => $text, 'line_items' => array( 'type' => 'array' ) ) );
	wc2_register( 'woocommerce/order-update', $record( 'woocommerce/order-update' ), array( 'id' => $int, 'billing' => array( 'type' => 'object' ) ), array( 'id' ), $by_order );
	wc2_register( 'woocommerce/order-update-status', $record( 'woocommerce/order-update-status' ), array( 'id' => $int, 'status' => $text ), array( 'id', 'status' ), $by_order );
	wc2_register( 'woocommerce/order-add-note', $record( 'woocommerce/order-add-note' ), array( 'id' => $int, 'note' => $text, 'customer_note' => array( 'type' => 'boolean' ) ), array( 'id', 'note' ), $by_order );
	wc2_register( 'woocommerce/order-send-email', $record( 'woocommerce/order-send-email' ), array( 'id' => $int, 'email' => $text ), array( 'id', 'email' ), $by_order );
	wc2_register( 'woocommerce/order-refund-create', $record( 'woocommerce/order-refund-create' ), array( 'id' => $int, 'amount' => $text, 'line_items' => array( 'type' => 'array' ), 'reason' => $text, 'refund_payment' => array( 'type' => 'boolean', 'default' => false ), 'restock_items' => array( 'type' => 'boolean', 'default' => false ), 'allow_duplicate_of' => $int ), array( 'id' ), $by_order );
	wc2_register( 'woocommerce/payment-gateway-update', $record( 'woocommerce/payment-gateway-update' ), array( 'id' => $text, 'enabled' => array( 'type' => 'boolean' ), 'title' => $text, 'order' => array( 'type' => 'integer' ) ), array( 'id' ) );
	wc2_register( 'woocommerce/settings-update', $record( 'woocommerce/settings-update' ), array( 'group' => $text, 'settings' => array( 'type' => 'array' ) ), array( 'group', 'settings' ) );
	wc2_register( 'woocommerce/customer-update', $record( 'woocommerce/customer-update' ), array( 'id' => $int, 'first_name' => $text, 'last_name' => $text, 'billing' => array( 'type' => 'object' ), 'shipping' => array( 'type' => 'object' ) ), array( 'id' ), $by_order );
}

wc2_register_abilities();
$wc2_profile_file = WPT_PLUGIN . '/modules/external-bridge/profiles/woocommerce-sensitive.php';
$wc2_profile = is_file( $wc2_profile_file ) ? include $wc2_profile_file : array();
$wc2_profile = is_array( $wc2_profile ) ? $wc2_profile : array();
$wc2_names = wc2_names();
$wc2_reads = array( 'woocommerce/orders-query', 'woocommerce/order-notes-query', 'woocommerce/order-refunds-query', 'woocommerce/customers-query' );
$wc2_dangers = array_values( array_diff( $wc2_names, $wc2_reads ) );

check( 'the separate sensitive profile file exists', is_file( $wc2_profile_file ), $wc2_profile_file );
$wc2_profile_names = array_keys( $wc2_profile );
sort( $wc2_profile_names );
$wc2_want_names = $wc2_names;
sort( $wc2_want_names );
check( 'the profile contains exactly the thirteen requested WooCommerce ability names', $wc2_want_names === $wc2_profile_names, $wc2_profile_names );
$wc2_modes = array();
foreach ( $wc2_profile as $name => $entry ) { $wc2_modes[ $name ] = $entry['mode'] ?? null; }
$wc2_want_modes = array();
foreach ( $wc2_names as $name ) { $wc2_want_modes[ $name ] = in_array( $name, $wc2_reads, true ) ? 'read' : 'danger'; }
ksort( $wc2_modes );
ksort( $wc2_want_modes );
check( 'the four personal-data queries are reads and every action is danger', $wc2_want_modes === $wc2_modes, $wc2_modes );

update_option( 'wpcmcp_external_profiles', array() );
$wc2_off = call( 'tools-get-schemas', array( 'names' => $wc2_names ) );
check( 'the sensitive provider is off until an administrator enables it', ! is_wp_error( $wc2_off ) && array() === $wc2_off['items'] && $wc2_names === $wc2_off['not_found'], $wc2_off );
update_option( 'wpcmcp_external_profiles', array( 'woocommerce' ) );
$wc2_wc1_only = call( 'tools-get-schemas', array( 'names' => array( 'woocommerce/orders-query' ) ) );
check( 'enabling the WC1 profile alone does not enable sensitive orders', ! is_wp_error( $wc2_wc1_only ) && array( 'woocommerce/orders-query' ) === $wc2_wc1_only['not_found'], $wc2_wc1_only );
update_option( 'wpcmcp_external_profiles', array( 'woocommerce-sensitive' ) );
$wc2_schemas = call( 'tools-get-schemas', array( 'names' => $wc2_names ) );
check( 'enabling the separate sensitive profile lists all registered WC2 abilities', ! is_wp_error( $wc2_schemas ) && $wc2_names === array_column( $wc2_schemas['items'], 'name' ), $wc2_schemas );
$wc2_schema_by_name = array();
if ( ! is_wp_error( $wc2_schemas ) ) {
	foreach ( $wc2_schemas['items'] as $item ) { $wc2_schema_by_name[ $item['name'] ] = $item['input_schema']; }
}
check( 'refund, email and gateway schemas expose confirmations and record-only refund default', isset( $wc2_schema_by_name['woocommerce/order-refund-create']['properties']['confirm_order_number'], $wc2_schema_by_name['woocommerce/order-refund-create']['properties']['confirm_amount'], $wc2_schema_by_name['woocommerce/order-send-email']['properties']['confirm_email_address'], $wc2_schema_by_name['woocommerce/payment-gateway-update']['properties']['confirm_gateway_id'] ) && in_array( 'confirm_order_number', $wc2_schema_by_name['woocommerce/order-refund-create']['required'], true ) && in_array( 'confirm_amount', $wc2_schema_by_name['woocommerce/order-refund-create']['required'], true ) && false === ( $wc2_schema_by_name['woocommerce/order-refund-create']['properties']['refund_payment']['default'] ?? null ), $wc2_schema_by_name );
$wc2_not_wc1 = call( 'tools-get-schemas', array( 'names' => array( 'woocommerce/products-query' ) ) );
check( 'enabling the sensitive profile alone does not enable the WC1 product profile', ! is_wp_error( $wc2_not_wc1 ) && array( 'woocommerce/products-query' ) === $wc2_not_wc1['not_found'], $wc2_not_wc1 );

$GLOBALS['wc2']['orders'][101] = new WC2_Fake_Order( 101, 'WC-101', 'buyer@example.test', '20.00' );
$GLOBALS['wc2']['hpos'] = false;
$wc2_orders_legacy = wc2_run( 'woocommerce/orders-query', array( 'limit' => 10 ) );
$GLOBALS['wc2']['hpos'] = true;
$wc2_orders_hpos = wc2_run( 'woocommerce/orders-query', array( 'limit' => 10 ) );
check( 'orders-query works with HPOS disabled', 'ok' === ( $wc2_orders_legacy['status'] ?? '' ) && array( 'orders' => array( array( 'id' => 101 ) ) ) === ( $wc2_orders_legacy['data'] ?? null ), $wc2_orders_legacy );
check( 'orders-query works with HPOS enabled', 'ok' === ( $wc2_orders_hpos['status'] ?? '' ) && array( 'orders' => array( array( 'id' => 101 ) ) ) === ( $wc2_orders_hpos['data'] ?? null ), $wc2_orders_hpos );
$wc2_order_queries = array_values( array_filter( $GLOBALS['wc2']['queries'], static function ( $query ) { return 'orders' === ( $query['kind'] ?? '' ); } ) );
check( 'orders-query uses the WooCommerce order query in both HPOS modes', 2 === count( $wc2_order_queries ) && false === $wc2_order_queries[0]['hpos'] && true === $wc2_order_queries[1]['hpos'], $wc2_order_queries );
$wc2_read_audits = array_values( array_filter( audits(), static function ( $entry ) { return 'woocommerce/orders-query' === ( $entry['ability_name'] ?? '' ); } ) );
check( 'each personal-data order query is audited', 2 === count( $wc2_read_audits ) && array( 'success', 'success' ) === array_column( $wc2_read_audits, 'status' ), $wc2_read_audits );
$wc2_personal_reads = array(
	wc2_run( 'woocommerce/order-notes-query', array( 'id' => 101 ) ),
	wc2_run( 'woocommerce/order-refunds-query', array( 'id' => 101 ) ),
	wc2_run( 'woocommerce/customers-query', array( 'search' => 'buyer' ) ),
);
$wc2_personal_read_names = array( 'woocommerce/order-notes-query', 'woocommerce/order-refunds-query', 'woocommerce/customers-query' );
$wc2_personal_read_audits = array_values( array_filter( audits(), static function ( $entry ) use ( $wc2_personal_read_names ) { return in_array( $entry['ability_name'] ?? '', $wc2_personal_read_names, true ); } ) );
check( 'order notes, refunds and customer query abilities execute as reads', array( 'ok', 'ok', 'ok' ) === array_column( $wc2_personal_reads, 'status' ), $wc2_personal_reads );
check( 'each personal-data query is audited exactly once', 3 === count( $wc2_personal_read_audits ) && $wc2_personal_read_names === array_column( $wc2_personal_read_audits, 'ability_name' ) && array( 'success', 'success', 'success' ) === array_column( $wc2_personal_read_audits, 'status' ), $wc2_personal_read_audits );

$GLOBALS['wc2']['calls'] = array();
$GLOBALS['wc2']['hpos'] = false;
$wc2_refund_args = array( 'id' => 101, 'amount' => '20.01', 'confirm_order_number' => 'WC-101', 'confirm_amount' => '20.01' );
$wc2_over = wc2_run( 'woocommerce/order-refund-create', $wc2_refund_args, true );
check( 'a refund above the freshly read remaining amount is refused', 'woocommerce_ability_order_refund_exceeds_remaining' === ( $wc2_over['error']['code'] ?? '' ) && false === ( $wc2_over['error']['data']['reversible'] ?? true ) && array() === $GLOBALS['wc2']['calls'], $wc2_over );

$wc2_recorded = wc2_run( 'woocommerce/order-refund-create', array( 'id' => 101, 'amount' => '10.00', 'confirm_order_number' => 'WC-101', 'confirm_amount' => '10.00' ), true );
$wc2_calls = $GLOBALS['wc2']['calls'];
$wc2_refund_call = end( $wc2_calls );
check( 'a default refund records only and reports non-reversible', 'ok' === ( $wc2_recorded['status'] ?? '' ) && false === ( $wc2_recorded['data']['reversible'] ?? true ) && array_key_exists( 'refund_payment', $wc2_refund_call['input'] ) && false === $wc2_refund_call['input']['refund_payment'] && 0 === $GLOBALS['wc2']['gateway_calls'] && ! isset( $wc2_refund_call['input']['confirm_order_number'] ) && ! isset( $wc2_refund_call['input']['confirm_amount'] ) && ! isset( $wc2_refund_call['input']['allow_repeat'] ), $wc2_recorded );

$GLOBALS['wc2']['orders'][101] = new WC2_Fake_Order( 101, 'WC-101', 'buyer@example.test', '20.00', array( new WC2_Fake_Refund( '10.00', time() - 60 ) ) );
$GLOBALS['wc2']['calls'] = array();
$wc2_repeat_args = array( 'id' => 101, 'amount' => '10.00', 'confirm_order_number' => 'WC-101', 'confirm_amount' => '10.00' );
$wc2_repeat = wc2_run( 'woocommerce/order-refund-create', $wc2_repeat_args, true );
check( 'a repeated refund within ten minutes is refused after a timeout', 'woocommerce_ability_order_refund_repeat' === ( $wc2_repeat['error']['code'] ?? '' ) && array() === $GLOBALS['wc2']['calls'], $wc2_repeat );
$GLOBALS['wc2']['calls'] = array();
$wc2_repeat_allowed = wc2_run( 'woocommerce/order-refund-create', $wc2_repeat_args + array( 'allow_repeat' => true ), true );
check( 'an explicit allow_repeat permits an identical request after the repeated-effect checks', 'ok' === ( $wc2_repeat_allowed['status'] ?? '' ) && 1 === count( $GLOBALS['wc2']['calls'] ), $wc2_repeat_allowed );

$GLOBALS['wc2']['orders'][101] = new WC2_Fake_Order( 101, 'WC-101', 'buyer@example.test', '20.00' );
$GLOBALS['wc2']['calls'] = array();
$wc2_mismatch_args = array( 'id' => 101, 'amount' => '10.00', 'confirm_order_number' => 'WC-101', 'confirm_amount' => '10.01' );
$wc2_mismatch = wc2_run( 'woocommerce/order-refund-create', $wc2_mismatch_args, true );
check( 'a refund amount that differs from its confirmation by one cent is refused', 'woocommerce_ability_order_refund_confirmation_mismatch' === ( $wc2_mismatch['error']['code'] ?? '' ) && array() === $GLOBALS['wc2']['calls'], $wc2_mismatch );

$wc2_status = wc2_run( 'woocommerce/order-update-status', array( 'id' => 101, 'status' => 'processing', 'confirm_order_number' => 'WC-101', 'dry_run' => true ), true );
check( 'a status dry run reports the customer email effect without changing status', 'ok' === ( $wc2_status['status'] ?? '' ) && true === ( $wc2_status['data']['dry_run'] ?? null ) && true === ( $wc2_status['data']['result']['would_send_email'] ?? null ) && array() === $GLOBALS['wc2']['calls'], $wc2_status );
check( 'status-change answers say the action is not reversible', false === ( $wc2_status['data']['reversible'] ?? true ), $wc2_status );
$wc2_status_change = wc2_run( 'woocommerce/order-update-status', array( 'id' => 101, 'status' => 'processing', 'confirm_order_number' => 'WC-101' ), true );
check( 'an applied status change is marked non-reversible', 'ok' === ( $wc2_status_change['status'] ?? '' ) && false === ( $wc2_status_change['data']['reversible'] ?? true ), $wc2_status_change );

$GLOBALS['wc2']['calls'] = array();
$wc2_email_mismatch = wc2_run( 'woocommerce/order-send-email', array( 'id' => 101, 'email' => 'processing', 'confirm_email_address' => 'wrong@example.test' ), true );
check( 'an email is refused when its confirmed recipient address differs from the order', 'woocommerce_ability_order_email_confirmation_mismatch' === ( $wc2_email_mismatch['error']['code'] ?? '' ) && false === ( $wc2_email_mismatch['error']['data']['reversible'] ?? true ), $wc2_email_mismatch );
$wc2_email = wc2_run( 'woocommerce/order-send-email', array( 'id' => 101, 'email' => 'processing', 'confirm_email_address' => 'buyer@example.test' ), true );
check( 'a sent email is marked non-reversible', 'ok' === ( $wc2_email['status'] ?? '' ) && false === ( $wc2_email['data']['reversible'] ?? true ), $wc2_email );

$GLOBALS['wc2']['calls'] = array();
$wc2_gateway = wc2_run( 'woocommerce/payment-gateway-update', array( 'id' => 'stripe', 'enabled' => false, 'confirm_gateway_id' => 'wrong' ), true );
check( 'a gateway update is refused when the confirmed gateway ID differs', 'woocommerce_ability_gateway_confirmation_mismatch' === ( $wc2_gateway['error']['code'] ?? '' ), $wc2_gateway );

$GLOBALS['wc2']['gateway_unknown'] = true;
$GLOBALS['wc2']['calls'] = array();
$wc2_unknown = wc2_run( 'woocommerce/order-refund-create', array( 'id' => 101, 'amount' => '5.00', 'refund_payment' => true, 'confirm_order_number' => 'WC-101', 'confirm_amount' => '5.00' ), true );
$wc2_refund_runs = array_values( array_filter( $GLOBALS['wc2']['calls'], static function ( $entry ) { return 'woocommerce/order-refund-create' === $entry['name']; } ) );
check( 'an unknown gateway answer is reported without retrying', 'woocommerce_ability_order_refund_gateway_failed' === ( $wc2_unknown['error']['code'] ?? '' ) && false === ( $wc2_unknown['error']['data']['reversible'] ?? true ) && 1 === count( $wc2_refund_runs ) && 1 === $GLOBALS['wc2']['gateway_calls'], $wc2_unknown );
$wc2_unknown_retry = wc2_run( 'woocommerce/order-refund-create', array( 'id' => 101, 'amount' => '5.00', 'refund_payment' => true, 'confirm_order_number' => 'WC-101', 'confirm_amount' => '5.00' ), true );
check( 'an identical refund after an unknown gateway timeout is blocked without a retry', 'woocommerce_ability_order_refund_repeat' === ( $wc2_unknown_retry['error']['code'] ?? '' ) && false === ( $wc2_unknown_retry['error']['data']['reversible'] ?? true ) && 1 === $GLOBALS['wc2']['gateway_calls'], $wc2_unknown_retry );

$GLOBALS['wc2']['calls'] = array();
$GLOBALS['wps']['caps'] = array( 'edit_pages' );
$wc2_denied = wc2_run( 'woocommerce/order-refund-create', array( 'id' => 101, 'amount' => '5.00', 'confirm_order_number' => 'WC-101', 'confirm_amount' => '5.00' ), true );
$GLOBALS['wps']['caps'] = null;
check( 'a shop manager without the WooCommerce order capability is refused', 'ability_invalid_permissions' === ( $wc2_denied['error']['code'] ?? '' ) && array() === $GLOBALS['wc2']['calls'], $wc2_denied );

$wc2_danger_batch = call( 'tools-execute', array(
	'calls' => array(
		array( 'name' => 'woocommerce/order-refund-create', 'arguments' => array( 'id' => 101, 'amount' => '5.00', 'confirm_order_number' => 'WC-101', 'confirm_amount' => '5.00' ), 'confirm' => true ),
		array( 'name' => 'woocommerce/orders-query', 'arguments' => array( 'limit' => 1 ) ),
	),
) );
check( 'a batch preflight refusal for an irreversible action says it is non-reversible', false === ( $wc2_danger_batch['results'][0]['error']['data']['reversible'] ?? true ) && 0 === ( $wc2_danger_batch['executed'] ?? -1 ), $wc2_danger_batch );

$wc2_irreversible = array();
foreach ( array( 'woocommerce/order-refund-create', 'woocommerce/order-send-email', 'woocommerce/order-update-status' ) as $name ) {
	$entry = isset( $wc2_profile[ $name ] ) && is_array( $wc2_profile[ $name ] ) ? $wc2_profile[ $name ] : array();
	if ( false !== ( $entry['reversible'] ?? null ) ) { $wc2_irreversible[] = $name; }
}
check( 'refund, email and status profiles explicitly mark answers non-reversible', array() === $wc2_irreversible, $wc2_irreversible );

/* Review: real WooCommerce 11.4.0 fields, a race, unknown outcomes, and effects that pass their confirmation by. */
function wc2_refund( $order, $amount, $extra = array() ) {
	return wc2_run( 'woocommerce/order-refund-create', array_merge( array( 'id' => $order, 'amount' => $amount, 'confirm_order_number' => 'WC-' . $order, 'confirm_amount' => $amount ), $extra ), true );
}
function wc2_code( $result ) { return $result['error']['code'] ?? ''; }
function wc2_count( $name ) {
	return count( array_filter( $GLOBALS['wc2']['calls'], static function ( $entry ) use ( $name ) { return $name === $entry['name']; } ) );
}
function wc2_age_markers( $seconds ) {
	foreach ( $GLOBALS['wps']['options'] as $name => $value ) {
		if ( 0 === strpos( $name, 'wpcmcp_wc2_refund_' ) ) {
			$GLOBALS['wps']['options'][ $name ] = is_array( $value ) ? array_map( static function ( $time ) use ( $seconds ) { return $time - $seconds; }, $value ) : (int) $value - $seconds;
		}
	}
}
$GLOBALS['wc2']['gateway_unknown'] = false;
foreach ( range( 201, 220 ) as $id ) { $GLOBALS['wc2']['orders'][ $id ] = new WC2_Fake_Order( $id, 'WC-' . $id, 'buyer@example.test', '50.00', array(), 'processing' ); }

$GLOBALS['wc2']['calls'] = array();
$wc2_settings = wc2_run( 'woocommerce/settings-update', array( 'group' => 'general', 'settings' => array( array( 'id' => 'woocommerce_currency', 'value' => 'EUR' ) ), 'confirm_group_id' => 'general' ), true );
check( 'settings-update runs with the real field name "group"', 'ok' === ( $wc2_settings['status'] ?? '' ) && 1 === wc2_count( 'woocommerce/settings-update' ), $wc2_settings );
$wc2_settings = wc2_run( 'woocommerce/settings-update', array( 'group' => 'general', 'settings' => array( array( 'id' => 'woocommerce_currency', 'value' => 'EUR' ) ), 'confirm_group_id' => 'tax' ), true );
check( 'settings-update refuses another confirmed group', 'woocommerce_ability_settings_confirmation_mismatch' === wc2_code( $wc2_settings ) && 1 === wc2_count( 'woocommerce/settings-update' ), $wc2_settings );

$GLOBALS['wc2']['calls'] = array();
$wc2_inner = null;
$GLOBALS['wc2']['on_remaining'] = static function () use ( &$wc2_inner ) { $wc2_inner = wc2_refund( 201, '7.00' ); };
$wc2_outer = wc2_refund( 201, '7.00' );
check( 'of two simultaneous identical refunds only one reaches WooCommerce', 'ok' === ( $wc2_inner['status'] ?? '' ) && 'woocommerce_ability_order_refund_repeat' === wc2_code( $wc2_outer ) && 1 === wc2_count( 'woocommerce/order-refund-create' ), array( $wc2_inner, $wc2_outer ) );
$GLOBALS['wc2']['stale_cache'] = false;
$GLOBALS['wc2']['lock_log'] = array();
wc2_refund( 201, '8.00' );
check( 'a refund claim is read fresh and saved while a database lock is held', array( 'lock', 'fresh wpcmcp_wc2_refund_claims', 'fresh notoptions', 'release' ) === $GLOBALS['wc2']['lock_log'], $GLOBALS['wc2']['lock_log'] );

$GLOBALS['wc2']['calls'] = array();
wc2_refund( 202, '7.00' );
wc2_age_markers( 590 );
$wc2_second = wc2_refund( 202, '7.00', array( 'allow_repeat' => true ) );
wc2_age_markers( 300 );
$wc2_before = wc2_count( 'woocommerce/order-refund-create' );
$wc2_third = wc2_refund( 202, '7.00' );
check( 'an approved repeat starts a new ten-minute window', 'ok' === ( $wc2_second['status'] ?? '' ) && 'woocommerce_ability_order_refund_repeat' === wc2_code( $wc2_third ) && $wc2_before === wc2_count( 'woocommerce/order-refund-create' ), array( $wc2_second, $wc2_third ) );
wc2_age_markers( 601 );
$wc2_fourth = wc2_refund( 202, '7.00' );
check( 'the same refund is possible again after ten minutes', 'ok' === ( $wc2_fourth['status'] ?? '' ), $wc2_fourth );
$wc2_markers = static function () {
	$count = 0;
	foreach ( $GLOBALS['wps']['options'] as $name => $value ) { $count += 0 === strpos( $name, 'wpcmcp_wc2_refund_' ) ? count( (array) $value ) : 0; }
	return $count;
};
wc2_age_markers( 5000 );
wc2_refund( 203, '1.00' );
check( 'expired refund markers are removed', 1 === $wc2_markers(), $wc2_markers() );

$GLOBALS['wc2']['calls'] = array();
$GLOBALS['wc2']['db_fails'] = true;
$wc2_db = wc2_refund( 204, '1.00' );
$GLOBALS['wc2']['db_fails'] = false;
check( 'a refund is refused when its claim cannot be stored', 'woocommerce_ability_refund_check_unavailable' === wc2_code( $wc2_db ) && 0 === wc2_count( 'woocommerce/order-refund-create' ), $wc2_db );

$wc2_unknown_cases = array(
	'gateway_failed'     => new WP_Error( 'woocommerce_ability_order_refund_gateway_failed', 'Gateway timeout.', array( 'status' => 502 ) ),
	'incomplete'         => new WP_Error( 'woocommerce_ability_order_refund_incomplete', 'Not saved in full.', array( 'status' => 500, 'refund_id' => 9 ) ),
	'lost'               => new WP_Error( 'woocommerce_ability_order_refund_lost', 'Deleted.', array( 'status' => 500 ) ),
	'invalid output'     => new WP_Error( 'ability_invalid_output', 'Bad output.' ),
	'callback exception' => new WP_Error( 'ability_callback_exception', 'secret path' ),
	'exception'          => new RuntimeException( 'secret path' ),
);
$wc2_bad = array();
$wc2_id  = 205;
foreach ( $wc2_unknown_cases as $label => $error ) {
	$GLOBALS['wc2']['refund_error'] = $error;
	$r = wc2_refund( $wc2_id++, '2.00', array( 'refund_payment' => true ) );
	$data = $r['error']['data'] ?? array();
	if ( 'unknown' !== ( $data['outcome'] ?? '' ) || false !== ( $data['retry'] ?? null ) || false !== ( $data['reversible'] ?? null ) || false === stripos( $r['error']['message'] ?? '', 'do not retry' ) || false !== strpos( json_encode( $r ), 'secret path' ) ) { $wc2_bad[ $label ] = $r; }
}
check( 'every refund error that may follow a payment is reported as an unknown outcome', array() === $wc2_bad, $wc2_bad );
$GLOBALS['wc2']['refund_error'] = new WP_Error( 'woocommerce_ability_order_refund_declined', 'Declined.', array( 'status' => 400 ) );
$wc2_declined = wc2_refund( 212, '2.00' );
$GLOBALS['wc2']['refund_error'] = null;
check( 'a definite refusal is not called unknown', 'woocommerce_ability_order_refund_declined' === wc2_code( $wc2_declined ) && ! isset( $wc2_declined['error']['data']['outcome'] ), $wc2_declined );

$GLOBALS['wc2']['calls'] = array();
$wc2_lines = wc2_run( 'woocommerce/order-refund-create', array( 'id' => 213, 'line_items' => array( array( 'line_item_id' => 5, 'quantity' => 1 ) ), 'confirm_order_number' => 'WC-213', 'confirm_amount' => '5.00' ), true );
check( 'a refund by lines without an amount says that the amount is missing', 'woocommerce_ability_order_refund_missing_amount' === wc2_code( $wc2_lines ) && 0 === wc2_count( 'woocommerce/order-refund-create' ), $wc2_lines );
$wc2_fraction = wc2_refund( 213, '5.004', array( 'confirm_amount' => '5.00' ) );
check( 'an amount that only matches its confirmation after rounding is refused', 'woocommerce_ability_order_refund_confirmation_mismatch' === wc2_code( $wc2_fraction ), $wc2_fraction );

$wc2_to_refunded = array( 'id' => 214, 'status' => 'refunded', 'confirm_order_number' => 'WC-214' );
$wc2_status_refund = wc2_run( 'woocommerce/order-update-status', $wc2_to_refunded, true );
check( 'the status "refunded" cannot record a full refund without a confirmed amount', 'woocommerce_ability_order_status_records_refund' === wc2_code( $wc2_status_refund ) && 0 === wc2_count( 'woocommerce/order-update-status' ), $wc2_status_refund );
$GLOBALS['wc2']['orders'][215] = new WC2_Fake_Order( 215, 'WC-215', 'buyer@example.test', '0.00', array(), 'processing' );
$wc2_status_refund = wc2_run( 'woocommerce/order-update-status', array( 'id' => 215, 'status' => 'refunded', 'confirm_order_number' => 'WC-215' ), true );
check( 'the status "refunded" is allowed when nothing is left to refund', 'ok' === ( $wc2_status_refund['status'] ?? '' ), $wc2_status_refund );

$GLOBALS['wc2']['calls'] = array();
$wc2_note = array( 'id' => 214, 'note' => 'Hi', 'customer_note' => true, 'confirm_order_number' => 'WC-214' );
$wc2_note_none = wc2_run( 'woocommerce/order-add-note', $wc2_note, true );
$wc2_note_bad  = wc2_run( 'woocommerce/order-add-note', $wc2_note + array( 'confirm_email_address' => 'x@example.test' ), true );
check( 'a note that is emailed to the customer needs the address repeated', array( 'woocommerce_ability_order_email_confirmation_mismatch', 'woocommerce_ability_order_email_confirmation_mismatch' ) === array( wc2_code( $wc2_note_none ), wc2_code( $wc2_note_bad ) ) && array() === $GLOBALS['wc2']['calls'], array( $wc2_note_none, $wc2_note_bad ) );
$wc2_note_ok = wc2_run( 'woocommerce/order-add-note', $wc2_note + array( 'confirm_email_address' => 'buyer@example.test' ), true );
$wc2_private = wc2_run( 'woocommerce/order-add-note', array( 'id' => 214, 'note' => 'Hi', 'confirm_order_number' => 'WC-214' ), true );
$wc2_note_in = $GLOBALS['wc2']['calls'][0]['input'] ?? array();
check( 'a confirmed customer note and a private note both run', 'ok' === ( $wc2_note_ok['status'] ?? '' ) && 'ok' === ( $wc2_private['status'] ?? '' ) && ! isset( $wc2_note_in['confirm_email_address'] ), array( $wc2_note_ok, $wc2_private ) );

$wc2_audit_from = count( audits() );
$GLOBALS['wps']['caps'] = array( 'edit_pages' );
wc2_run( 'woocommerce/orders-query', array( 'limit' => 1 ) );
$GLOBALS['wps']['caps'] = null;
$wc2_denials = array_slice( audits(), $wc2_audit_from );
check( 'a refused personal-data read is audited once', array( 'denied' ) === array_column( $wc2_denials, 'status' ), $wc2_denials );
$GLOBALS['wps']['fail_insert'] = 'wpcmcp_audit';
$wc2_unaudited = wc2_run( 'woocommerce/orders-query', array( 'limit' => 1 ) );
$GLOBALS['wps']['fail_insert'] = null;
check( 'personal data is not returned when its audit entry cannot be written', 'wpcmcp_audit_failed' === wc2_code( $wc2_unaudited ) && ! isset( $wc2_unaudited['data'] ), $wc2_unaudited );

finish();
