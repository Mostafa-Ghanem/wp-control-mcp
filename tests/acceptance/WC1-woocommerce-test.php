<?php
/** WC1: WooCommerce's own abilities behind the external bridge: products, terms, reviews and coupons. */
require __DIR__ . '/../lib/harness.php';

/* The twelve names of this task. WooCommerce 11.4.0 registers them (plugins/woocommerce/src/Internal/Abilities/Domain, tag 11.4.0). */
$wc1_names = array(
	'woocommerce/products-query',
	'woocommerce/product-create',
	'woocommerce/product-update',
	'woocommerce/product-terms-query',
	'woocommerce/product-term-create',
	'woocommerce/product-term-update',
	'woocommerce/product-attributes-query',
	'woocommerce/product-reviews-query',
	'woocommerce/product-review-reply',
	'woocommerce/coupons-query',
	'woocommerce/coupon-create',
	'woocommerce/coupon-update',
);
$wc1_reads = array( 'woocommerce/products-query', 'woocommerce/product-terms-query', 'woocommerce/product-attributes-query', 'woocommerce/product-reviews-query', 'woocommerce/coupons-query' );
/* Their permission callbacks answer no for null input: they read an ID or a taxonomy from the input. The profile must set permission_needs_input on them. */
$wc1_flagged = array( 'woocommerce/product-update', 'woocommerce/product-term-update', 'woocommerce/product-term-create', 'woocommerce/product-terms-query', 'woocommerce/coupon-update', 'woocommerce/product-review-reply' );
/* WooCommerce abilities outside this task (orders, customers, payments, settings, shipping, taxes, deletes). None may be bridged. */
$wc1_outside = array(
	'woocommerce/orders-query',
	'woocommerce/order-create',
	'woocommerce/order-update',
	'woocommerce/order-refund-create',
	'woocommerce/customers-query',
	'woocommerce/customer-update',
	'woocommerce/payment-gateway-update',
	'woocommerce/store-settings-get',
	'woocommerce/settings-update',
	'woocommerce/shipping-zone-create',
	'woocommerce/tax-rate-create',
	'woocommerce/product-delete',
	'woocommerce/order-delete',
	'woocommerce/product-attribute-create',
	'woocommerce/product-review-update',
);

$wc1_profile_file = WPT_PLUGIN . '/modules/external-bridge/profiles/woocommerce.php';
check( 'the woocommerce profile file exists', is_file( $wc1_profile_file ), $wc1_profile_file );
$wc1_profile = array();
if ( is_file( $wc1_profile_file ) ) {
	$wc1_profile = include $wc1_profile_file;
}
$wc1_profile = is_array( $wc1_profile ) ? $wc1_profile : array();

load_foundation();
need( 'modules/meta-tools/module.php' );
need( 'modules/external-bridge/module.php' );
check( 'external-bridge module loads', true === WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/external-bridge' ) );
check( 'meta-tools module loads', true === WPCMCP_Module_Registry::load_module( WPT_PLUGIN . '/modules/meta-tools' ) );
WPCMCP_Module_Registry::register_abilities();
WPCMCP_Module_Registry::boot();

/* A stand-in for WC_Product: get_ and set_ methods over $GLOBALS['wc1']['products'], and save(). Unknown properties throw. */
class WC1_Fake_Product {
	private $id;
	public function __construct( $id ) { $this->id = (int) $id; }
	public function save() { $GLOBALS['wc1']['touched'][] = 'save'; return $this->id; }
	public function __call( $method, $args ) {
		$property = substr( $method, 4 );
		$is_date  = in_array( $property, array( 'date_on_sale_from', 'date_on_sale_to' ), true );
		if ( ( 0 !== strpos( $method, 'get_' ) && 0 !== strpos( $method, 'set_' ) ) || ! array_key_exists( $property, $GLOBALS['wc1']['products'][ $this->id ] ) ) {
			throw new BadMethodCallException( $method );
		}
		if ( 0 === strpos( $method, 'get_' ) ) {
			$value = $GLOBALS['wc1']['products'][ $this->id ][ $property ];
			return $is_date && null !== $value ? new DateTime( '@' . $value ) : $value;
		}
		$value = isset( $args[0] ) ? $args[0] : null;
		if ( $is_date ) {
			$value = null === $value || '' === $value ? null : ( is_numeric( $value ) ? (int) $value : (int) strtotime( $value . ' UTC' ) );
		}
		$GLOBALS['wc1']['products'][ $this->id ][ $property ] = $value;
		return null;
	}
}
class WC_Product_Variation extends WC1_Fake_Product {}
function wc_get_product( $id = 0, $deprecated = array() ) {
	$GLOBALS['wc1']['touched'][] = 'read';
	$id = (int) $id;
	if ( ! isset( $GLOBALS['wc1']['products'][ $id ] ) ) {
		return false;
	}
	return isset( $GLOBALS['wc1']['variations'][ $id ] ) ? new WC_Product_Variation( $id ) : new WC1_Fake_Product( $id );
}
function wc1_defaults() {
	return array(
		'name' => 'Fixture', 'sku' => '', 'global_unique_id' => '', 'description' => '', 'short_description' => '', 'status' => 'publish',
		'regular_price' => '', 'sale_price' => '', 'date_on_sale_from' => null, 'date_on_sale_to' => null, 'tax_status' => 'taxable',
		'virtual' => false, 'downloadable' => false, 'manage_stock' => false, 'stock_quantity' => null, 'stock_status' => 'instock',
		'sold_individually' => false, 'weight' => '', 'length' => '', 'width' => '', 'height' => '', 'shipping_class_id' => 0,
		'catalog_visibility' => 'visible', 'featured' => false, 'category_ids' => array(), 'tag_ids' => array(), 'brand_ids' => array(),
		'image_id' => '', 'gallery_image_ids' => array(),
	);
}
function wc1_product( $id, $data ) { $GLOBALS['wc1']['products'][ $id ] = $data + wc1_defaults(); }
$GLOBALS['wc1'] = array( 'products' => array(), 'variations' => array(), 'touched' => array(), 'ran' => array(), 'fail_next' => false );

/* Fixtures for the abilities. Each permission callback has the shape of the one in WooCommerce 11.4.0. */
function wc1_register( $name, $callback, $permission, $properties = array(), $required = array() ) {
	return wp_register_ability( $name, array(
		'label'               => $name,
		'description'         => 'WC1 test fixture for ' . $name . '.',
		'category'            => 'wc1-test',
		'input_schema'        => array( 'type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false ),
		'output_schema'       => array( 'type' => 'object' ),
		'execute_callback'    => $callback,
		'permission_callback' => $permission,
		'meta'                => array( 'annotations' => array( 'readonly' => false ) ),
	) );
}
function wc1_unregister( $name ) { unset( $GLOBALS['wps']['abilities'][ $name ] ); }
function wc1_unregistered( $names ) { return array_values( array_filter( $names, static function ( $name ) { return ! wp_has_ability( $name ); } ) ); }
function wc1_noop( $name ) {
	return static function () use ( $name ) { $GLOBALS['wc1']['ran'][] = $name; return array( 'ok' => true ); };
}
function wc1_by_id( $capability ) {
	return static function ( $input = array() ) use ( $capability ) {
		$id = is_array( $input ) ? (int) ( $input['id'] ?? 0 ) : 0;
		return $id > 0 && (bool) current_user_can( $capability, $id );
	};
}
function wc1_general( $capability ) {
	return static function () use ( $capability ) { return (bool) current_user_can( $capability ); };
}
function wc1_by_taxonomy( $capability, $needs_id = false ) {
	return static function ( $input = array() ) use ( $capability, $needs_id ) {
		$ok = is_array( $input ) && is_string( $input['taxonomy'] ?? null ) && (bool) current_user_can( $capability );
		return $ok && ( ! $needs_id || (int) ( $input['id'] ?? 0 ) > 0 );
	};
}
function wc1_update_product() {
	return static function ( $input ) {
		$GLOBALS['wc1']['touched'][] = 'run';
		$product = wc_get_product( $input['id'] );
		foreach ( array( 'name', 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to', 'manage_stock', 'stock_quantity', 'stock_status' ) as $field ) {
			if ( array_key_exists( $field, $input ) ) {
				$product->{'set_' . $field}( $input[ $field ] );
			}
		}
		// As WooCommerce does, the stock status follows the quantity when the stock runs out.
		if ( array_key_exists( 'stock_quantity', $input ) && (int) $input['stock_quantity'] <= 0 ) {
			$product->set_stock_status( 'outofstock' );
		}
		if ( array_key_exists( 'categories', $input ) ) {
			$product->set_category_ids( $input['categories'] );
		}
		$product->save();
		if ( ! empty( $GLOBALS['wc1']['fail_next'] ) ) {
			$GLOBALS['wc1']['fail_next'] = false;
			return new WP_Error( 'woocommerce_product_update_failed', 'The fixture failed after it had written the product.' );
		}
		return array( 'id' => (int) $input['id'] );
	};
}
function wc1_register_woocommerce() {
	$text = array( 'type' => 'string' );
	$int  = array( 'type' => 'integer', 'minimum' => 1 );
	wc1_register( 'woocommerce/products-query', wc1_noop( 'woocommerce/products-query' ), wc1_general( 'edit_products' ), array( 'id' => array( 'type' => 'integer' ) ) );
	wc1_register( 'woocommerce/product-create', wc1_noop( 'woocommerce/product-create' ), wc1_general( 'publish_products' ), array( 'name' => $text, 'type' => $text ), array( 'name' ) );
	wc1_register( 'woocommerce/product-update', wc1_update_product(), wc1_by_id( 'edit_post' ), array(
		'id' => $int, 'name' => $text, 'regular_price' => $text, 'sale_price' => $text, 'date_on_sale_from' => $text, 'date_on_sale_to' => $text,
		'manage_stock' => array( 'type' => 'boolean' ), 'stock_quantity' => array( 'type' => 'integer' ), 'stock_status' => $text,
		'categories' => array( 'type' => 'array' ), 'variations' => array( 'type' => 'array' ), 'type' => $text,
	), array( 'id' ) );
	wc1_register( 'woocommerce/product-terms-query', wc1_noop( 'woocommerce/product-terms-query' ), wc1_by_taxonomy( 'manage_product_terms' ), array( 'taxonomy' => $text ), array( 'taxonomy' ) );
	wc1_register( 'woocommerce/product-term-create', wc1_noop( 'woocommerce/product-term-create' ), wc1_by_taxonomy( 'manage_product_terms' ), array( 'taxonomy' => $text, 'name' => $text ), array( 'taxonomy', 'name' ) );
	wc1_register( 'woocommerce/product-term-update', wc1_noop( 'woocommerce/product-term-update' ), wc1_by_taxonomy( 'manage_product_terms', true ), array( 'taxonomy' => $text, 'id' => $int, 'name' => $text ), array( 'taxonomy', 'id' ) );
	wc1_register( 'woocommerce/product-attributes-query', wc1_noop( 'woocommerce/product-attributes-query' ), wc1_general( 'manage_woocommerce' ) );
	wc1_register( 'woocommerce/product-reviews-query', wc1_noop( 'woocommerce/product-reviews-query' ), static function () { return current_user_can( 'manage_woocommerce' ) || current_user_can( 'moderate_comments' ); } );
	wc1_register( 'woocommerce/product-review-reply', wc1_noop( 'woocommerce/product-review-reply' ), wc1_by_id( 'edit_post' ), array( 'id' => $int, 'content' => $text ), array( 'id', 'content' ) );
	wc1_register( 'woocommerce/coupons-query', wc1_noop( 'woocommerce/coupons-query' ), wc1_general( 'edit_shop_coupons' ), array( 'id' => array( 'type' => 'integer' ) ) );
	wc1_register( 'woocommerce/coupon-create', wc1_noop( 'woocommerce/coupon-create' ), wc1_general( 'publish_shop_coupons' ), array( 'code' => $text, 'amount' => $text ), array( 'code' ) );
	wc1_register( 'woocommerce/coupon-update', wc1_noop( 'woocommerce/coupon-update' ), wc1_by_id( 'edit_post' ), array( 'id' => $int, 'amount' => $text ), array( 'id' ) );
}

$wc1_audits = static function ( $name ) {
	return array_column( array_values( array_filter( audits(), static function ( $entry ) use ( $name ) { return $name === ( $entry['ability_name'] ?? '' ); } ) ), 'status' );
};
$wc1_clear_audits = static function () {
	foreach ( array_keys( $GLOBALS['wps']['posts'] ) as $id ) {
		if ( 'wpcmcp_audit' === $GLOBALS['wps']['posts'][ $id ]->post_type ) {
			unset( $GLOBALS['wps']['posts'][ $id ] );
		}
	}
};
$wc1_one = static function ( $name, $arguments = array(), $extra = array() ) {
	$r = call( 'tools-execute', array( 'calls' => array( array( 'name' => $name, 'arguments' => $arguments ) + $extra ) ) );
	return is_wp_error( $r ) ? array( 'error' => array( 'code' => $r->get_error_code() ) ) : $r['results'][0];
};
$wc1_reset = static function () use ( $wc1_clear_audits ) {
	$GLOBALS['wc1']['touched'] = array();
	$GLOBALS['wc1']['ran']     = array();
	$GLOBALS['wc1']['fail_next'] = false;
	$wc1_clear_audits();
};

/* A. The profile: exactly the twelve names, their modes, the flag, and the rules for writes. */
$wc1_keys        = array_keys( $wc1_profile );
$wc1_sorted_keys = $wc1_keys;
$wc1_sorted_want = $wc1_names;
sort( $wc1_sorted_keys );
sort( $wc1_sorted_want );
check( 'the profile holds exactly the twelve names of this task', $wc1_sorted_want === $wc1_sorted_keys, $wc1_keys );
$wc1_unknown = array_values( array_diff( $wc1_keys, $wc1_names ) );
check( 'every profiled name is one that WooCommerce 11.4.0 registers', array() === $wc1_unknown, $wc1_unknown );

$wc1_modes = array();
foreach ( $wc1_profile as $name => $entry ) {
	$wc1_modes[ $name ] = is_array( $entry ) && isset( $entry['mode'] ) ? $entry['mode'] : null;
}
$wc1_want_modes = array();
foreach ( $wc1_names as $name ) {
	$wc1_want_modes[ $name ] = in_array( $name, $wc1_reads, true ) ? 'read' : 'write';
}
ksort( $wc1_modes );
ksort( $wc1_want_modes );
check( 'the five queries are read, the seven changes are write', $wc1_want_modes === $wc1_modes, $wc1_modes );

$wc1_flag_true = array();
$wc1_flag_bad  = array();
foreach ( $wc1_profile as $name => $entry ) {
	if ( ! is_array( $entry ) || ! array_key_exists( 'permission_needs_input', $entry ) ) {
		continue;
	}
	if ( true === $entry['permission_needs_input'] ) {
		$wc1_flag_true[] = $name;
	} else {
		$wc1_flag_bad[] = $name;
	}
}
$wc1_flagged_sorted = $wc1_flagged;
sort( $wc1_flagged_sorted );
sort( $wc1_flag_true );
check( 'permission_needs_input is true on exactly the six names whose callback reads the input', $wc1_flagged_sorted === $wc1_flag_true && array() === $wc1_flag_bad, array( $wc1_flag_true, $wc1_flag_bad ) );

$wc1_bad_names = array_values( array_filter( $wc1_keys, static function ( $name ) { return false !== strpos( $name, '*' ) || 0 !== strpos( $name, 'woocommerce/' ); } ) );
check( 'no wildcards, and every name is in the woocommerce/ namespace', array() === $wc1_bad_names, $wc1_bad_names );
$wc1_forbidden = array_values( preg_grep( '#^woocommerce/(orders?|customers?|payment|shipping|tax|settings|store-settings|system-status|license|get-agent|run-agent|setup)|delete|trash#', $wc1_keys ) );
check( 'no order, customer, payment, shipping, tax, settings, system or delete name', array() === $wc1_forbidden, $wc1_forbidden );

$wc1_pu = isset( $wc1_profile['woocommerce/product-update'] ) && is_array( $wc1_profile['woocommerce/product-update'] ) ? $wc1_profile['woocommerce/product-update'] : array();
check( 'product-update has a state and a restore, both callable', isset( $wc1_pu['state'], $wc1_pu['restore'] ) && is_callable( $wc1_pu['state'] ) && is_callable( $wc1_pu['restore'] ) );
$wc1_pair = array();
foreach ( $wc1_profile as $name => $entry ) {
	if ( 'woocommerce/product-update' !== $name && is_array( $entry ) && ( ( $entry['state'] ?? null ) !== null || ( $entry['restore'] ?? null ) !== null ) ) {
		$wc1_pair[] = $name;
	}
}
check( 'every other write is non-reversible: no state and no restore', array() === $wc1_pair, $wc1_pair );
$wc1_no_note = array();
foreach ( $wc1_profile as $name => $entry ) {
	if ( ! is_array( $entry ) || ! isset( $entry['note'] ) || ! is_string( $entry['note'] ) || '' === trim( $entry['note'] ) ) {
		$wc1_no_note[] = $name;
	}
}
check( 'every entry has a note', array() === $wc1_no_note, $wc1_no_note );

/* C. WooCommerce inactive: none of its abilities is registered, so the provider lists nothing. Runs before the fixtures exist. */
update_option( 'wpcmcp_external_profiles', array( 'woocommerce' ) );
$wc1_none = call( 'tools-search', array( 'query' => 'woocommerce', 'limit' => 20 ) );
$wc1_none_wc = array_values( array_filter( is_wp_error( $wc1_none ) ? array() : $wc1_none['items'], static function ( $item ) { return 0 === strpos( $item['name'], 'woocommerce/' ); } ) );
check( 'WooCommerce inactive: search lists no WooCommerce tool', ! is_wp_error( $wc1_none ) && array() === $wc1_none_wc, $wc1_none );
$wc1_inactive = call( 'tools-get-schemas', array( 'names' => $wc1_names ) );
check( 'WooCommerce inactive: schemas return none of the twelve names', ! is_wp_error( $wc1_inactive ) && array() === $wc1_inactive['items'] && $wc1_names === $wc1_inactive['not_found'], $wc1_inactive );
foreach ( $wc1_names as $name ) {
	$r = $wc1_one( $name, array( 'id' => 1 ), array( 'confirm' => true ) );
	check( "WooCommerce inactive: $name is not found", 'wpcmcp_tool_not_found' === ( $r['error']['code'] ?? '' ), $r );
}

/* B. WooCommerce 11.4.0 active: the twelve fixtures are registered. */
wc1_register_woocommerce();
$wc1_listed = call( 'tools-get-schemas', array( 'names' => $wc1_names ) );
check( 'WooCommerce active: all twelve names are listed', ! is_wp_error( $wc1_listed ) && $wc1_names === array_column( $wc1_listed['items'], 'name' ) && array() === $wc1_listed['not_found'], $wc1_listed );
foreach ( $wc1_flagged as $name ) {
	check( "$name answers no without its input, so the flag is what lists it", false === wp_get_ability( $name )->check_permissions( null ), wp_get_ability( $name )->check_permissions( null ) );
}
foreach ( array_diff( $wc1_names, $wc1_flagged ) as $name ) {
	check( "$name answers yes without input, so it needs no flag", true === wp_get_ability( $name )->check_permissions( null ), wp_get_ability( $name )->check_permissions( null ) );
}
$wc1_search = call( 'tools-search', array( 'query' => 'coupon-update', 'limit' => 20 ) );
$wc1_cu = array_values( array_filter( is_wp_error( $wc1_search ) ? array() : $wc1_search['items'], static function ( $item ) { return 'woocommerce/coupon-update' === $item['name']; } ) );
check( 'search lists coupon-update as write, and it asks for confirm', 1 === count( $wc1_cu ) && 'write' === $wc1_cu[0]['mode'] && true === $wc1_cu[0]['requires_confirm'], $wc1_search );
$wc1_coupons = call( 'tools-get-schemas', array( 'names' => array( 'woocommerce/coupons-query' ) ) );
check( 'a read query is listed without confirm', ! is_wp_error( $wc1_coupons ) && 'read' === ( $wc1_coupons['items'][0]['mode'] ?? '' ), $wc1_coupons );

/* The report: a name that WooCommerce does not register is named by the check, not ignored. */
check( 'every name of the task is registered, so the report is empty', array() === wc1_unregistered( $wc1_names ), wc1_unregistered( $wc1_names ) );
$wc1_saved_coupon = $GLOBALS['wps']['abilities']['woocommerce/coupon-update'];
wc1_unregister( 'woocommerce/coupon-update' );
check( 'a name that WooCommerce does not register is reported, not ignored', array( 'woocommerce/coupon-update' ) === wc1_unregistered( $wc1_names ), wc1_unregistered( $wc1_names ) );
$wc1_gone = call( 'tools-get-schemas', array( 'names' => array( 'woocommerce/coupon-update' ) ) );
check( 'the bridge hides the unregistered name', ! is_wp_error( $wc1_gone ) && array( 'woocommerce/coupon-update' ) === $wc1_gone['not_found'], $wc1_gone );
$GLOBALS['wps']['abilities']['woocommerce/coupon-update'] = $wc1_saved_coupon;

/* E. Order and other out-of-scope abilities exist in WooCommerce, but they are not found. */
foreach ( $wc1_outside as $name ) {
	wc1_register( $name, wc1_noop( $name ), static function () { return true; } );
}
$wc1_out = call( 'tools-get-schemas', array( 'names' => array_slice( $wc1_outside, 0, 15 ) ) );
check( 'out-of-scope WooCommerce abilities are not listed by schema', ! is_wp_error( $wc1_out ) && array() === $wc1_out['items'] && array_slice( $wc1_outside, 0, 15 ) === $wc1_out['not_found'], $wc1_out );
$wc1_out_search = call( 'tools-search', array( 'query' => 'order', 'limit' => 20 ) );
$wc1_out_items  = is_wp_error( $wc1_out_search ) ? array() : array_values( array_filter( $wc1_out_search['items'], static function ( $item ) { return 0 === strpos( $item['name'], 'woocommerce/order' ); } ) );
check( 'out-of-scope order abilities are not listed by search', array() === $wc1_out_items, $wc1_out_search );
$wc1_ran_before = $GLOBALS['wc1']['ran'];
$wc1_refused_out = true;
foreach ( $wc1_outside as $name ) {
	$r = $wc1_one( $name, array( 'id' => 1 ), array( 'confirm' => true ) );
	if ( 'wpcmcp_tool_not_found' !== ( $r['error']['code'] ?? '' ) ) {
		$wc1_refused_out = false;
	}
}
check( 'out-of-scope WooCommerce abilities are refused as not found, and none runs', $wc1_refused_out && $wc1_ran_before === $GLOBALS['wc1']['ran'], $GLOBALS['wc1']['ran'] );

/* D. Changes. Product 42 has a price, a sale with dates, and a stock group. */
$wc1_from   = strtotime( '2026-06-01 00:00:00 UTC' );
$wc1_to     = strtotime( '2026-06-30 23:59:59 UTC' );
$wc1_old    = array( 'regular_price' => '20.00', 'sale_price' => '15.00', 'date_on_sale_from' => $wc1_from, 'date_on_sale_to' => $wc1_to );
wc1_product( 42, array( 'name' => 'Mug', 'regular_price' => '20.00', 'sale_price' => '15.00', 'date_on_sale_from' => $wc1_from, 'date_on_sale_to' => $wc1_to, 'manage_stock' => true, 'stock_quantity' => 5, 'stock_status' => 'instock', 'category_ids' => array( 3 ) ) );

// The first test case: a price change that fails puts back the old price, including the sale dates.
$wc1_reset();
$GLOBALS['wc1']['fail_next'] = true;
$r = $wc1_one( 'woocommerce/product-update', array( 'id' => 42, 'regular_price' => '30.00', 'sale_price' => '25.00', 'date_on_sale_from' => '2026-07-01', 'date_on_sale_to' => '2026-07-31' ), array( 'confirm' => true ) );
$p = $GLOBALS['wc1']['products'][42];
check( 'a failed price change is reported as rolled back', 'wpcmcp_write_failed' === ( $r['error']['code'] ?? '' ) && true === ( $r['error']['data']['rolled_back'] ?? false ), $r );
check( 'after the failure the old regular and sale price are back', '20.00' === $p['regular_price'] && '15.00' === $p['sale_price'], $p );
check( 'after the failure the old sale dates are back', $wc1_from === $p['date_on_sale_from'] && $wc1_to === $p['date_on_sale_to'], $p );
check( 'the failed price change is audited as started, then rolled back', array( 'started', 'rolled_back' ) === $wc1_audits( 'woocommerce/product-update' ), $wc1_audits( 'woocommerce/product-update' ) );
check( 'the failed price change was saved, then restored', in_array( 'run', $GLOBALS['wc1']['touched'], true ) && in_array( 'save', $GLOBALS['wc1']['touched'], true ), $GLOBALS['wc1']['touched'] );

// A successful price change: reversible, with the whole sale group in its checkpoint.
$wc1_reset();
$r = $wc1_one( 'woocommerce/product-update', array( 'id' => 42, 'regular_price' => '18.00' ), array( 'confirm' => true ) );
$p = $GLOBALS['wc1']['products'][42];
check( 'a successful price change is reversible and keeps its result', 'ok' === ( $r['status'] ?? '' ) && true === ( $r['data']['reversible'] ?? null ) && ( $r['data']['checkpoint_id'] ?? 0 ) > 0 && '18.00' === $p['regular_price'], $r );
$wc1_before = $r['data']['before'] ?? array();
$wc1_want   = array( 'id' => 42 ) + $wc1_old;
ksort( $wc1_before );
ksort( $wc1_want );
check( 'the checkpoint of a price change holds the sale price and the sale dates', $wc1_want === $wc1_before, $wc1_before );
check( 'the successful price change is audited as started, then success', array( 'started', 'success' ) === $wc1_audits( 'woocommerce/product-update' ), $wc1_audits( 'woocommerce/product-update' ) );

// A failed stock change restores the whole stock group, including a status WooCommerce set itself.
$wc1_reset();
$GLOBALS['wc1']['fail_next'] = true;
$r = $wc1_one( 'woocommerce/product-update', array( 'id' => 42, 'stock_quantity' => 0 ), array( 'confirm' => true ) );
$p = $GLOBALS['wc1']['products'][42];
check( 'a failed stock change puts back the quantity, the stock status and manage_stock', 'wpcmcp_write_failed' === ( $r['error']['code'] ?? '' ) && 5 === $p['stock_quantity'] && 'instock' === $p['stock_status'] && true === $p['manage_stock'], $p );

// A failed category change puts back the old categories.
$wc1_reset();
$GLOBALS['wc1']['fail_next'] = true;
$r = $wc1_one( 'woocommerce/product-update', array( 'id' => 42, 'categories' => array( 9 ) ), array( 'confirm' => true ) );
$p = $GLOBALS['wc1']['products'][42];
check( 'a failed category change puts back the old categories', 'wpcmcp_write_failed' === ( $r['error']['code'] ?? '' ) && array( 3 ) === $p['category_ids'], $p['category_ids'] );

/* G. Refusals: nothing is written, and each refusal is audited once. */
$wc1_reset();
$r = $wc1_one( 'woocommerce/product-update', array( 'id' => 42, 'variations' => array( array( 'id' => 7, 'delete' => true ) ) ), array( 'confirm' => true ) );
check( 'a variation delete is refused, because the bridge cannot restore it', 'wpcmcp_not_restorable' === ( $r['error']['code'] ?? '' ), $r );
check( 'the refused variation delete changes nothing and runs nothing', array() === array_intersect( array( 'run', 'save' ), $GLOBALS['wc1']['touched'] ) && '18.00' === $GLOBALS['wc1']['products'][42]['regular_price'], $GLOBALS['wc1']['touched'] );
check( 'the refused variation delete is audited as started, then failed', array( 'started', 'failed' ) === $wc1_audits( 'woocommerce/product-update' ), $wc1_audits( 'woocommerce/product-update' ) );

$wc1_reset();
wc1_product( 44, array( 'regular_price' => '4.00' ) );
$GLOBALS['wc1']['variations'][44] = true;
$r = $wc1_one( 'woocommerce/product-update', array( 'id' => 44, 'regular_price' => '2.00' ), array( 'confirm' => true ) );
check( 'a direct variation update is refused because WooCommerce can also sync its parent', 'wpcmcp_not_restorable' === ( $r['error']['code'] ?? '' ), $r );
check( 'the refused direct variation update changes and saves nothing', array() === array_intersect( array( 'run', 'save' ), $GLOBALS['wc1']['touched'] ) && '4.00' === $GLOBALS['wc1']['products'][44]['regular_price'], array( $GLOBALS['wc1']['touched'], $GLOBALS['wc1']['products'][44] ) );

$wc1_reset();
$r = $wc1_one( 'woocommerce/product-update', array( 'id' => 42, 'regular_price' => '1.00' ) );
check( 'a change without confirm is refused before anything is read', 'wpcmcp_confirmation_required' === ( $r['error']['code'] ?? '' ) && array() === $GLOBALS['wc1']['touched'] && '18.00' === $GLOBALS['wc1']['products'][42]['regular_price'], $r );

$wc1_reset();
wc1_product( 43, array( 'name' => 'Locked', 'regular_price' => '9.00' ) );
$GLOBALS['wps']['denied'] = array( 'edit_post:43' );
$r = $wc1_one( 'woocommerce/product-update', array( 'id' => 43, 'regular_price' => '1.00' ), array( 'confirm' => true ) );
$GLOBALS['wps']['denied'] = array();
check( 'a product the user may not edit is refused, even though product-update is listed', 'ability_invalid_permissions' === ( $r['error']['code'] ?? '' ), $r );
check( 'the refused edit reads and writes nothing, and is audited as denied only', array() === $GLOBALS['wc1']['touched'] && array( 'denied' ) === $wc1_audits( 'woocommerce/product-update' ) && '9.00' === $GLOBALS['wc1']['products'][43]['regular_price'], $GLOBALS['wc1']['touched'] );

$wc1_reset();
$r = $wc1_one( 'woocommerce/product-update', array( 'id' => 999, 'regular_price' => '1.00' ), array( 'confirm' => true ) );
check( 'an unknown product is refused before any write', 'wpcmcp_product_not_found' === ( $r['error']['code'] ?? '' ) && ! in_array( 'save', $GLOBALS['wc1']['touched'], true ) && ! in_array( 'run', $GLOBALS['wc1']['touched'], true ), $r );

// A write without a restore is not reversible, and says so.
$wc1_reset();
$r = $wc1_one( 'woocommerce/coupon-create', array( 'code' => 'spring10', 'amount' => '10' ), array( 'confirm' => true ) );
check( 'a create without a restore reports reversible false', 'ok' === ( $r['status'] ?? '' ) && false === ( $r['data']['reversible'] ?? true ), $r );
check( 'the create is audited as started, then success', array( 'started', 'success' ) === $wc1_audits( 'woocommerce/coupon-create' ), $wc1_audits( 'woocommerce/coupon-create' ) );

finish();
