<?php
/**
 * WooCommerce 11.4.0 abilities for products, product terms, reviews and coupons.
 * The names come from plugins/woocommerce/src/Internal/Abilities/Domain at tag 11.4.0.
 * WooCommerce calls its MCP support a developer preview: a name that it stops registering is hidden here, and WC1 reports it.
 */

defined( 'ABSPATH' ) || exit;

return ( static function () {
	// The fields of product-update, and the product properties that each one can change.
	// A restore puts back a whole group together: a price change also puts back the sale dates.
	$price = array( 'regular_price', 'sale_price', 'date_on_sale_from', 'date_on_sale_to' );
	$stock = array( 'manage_stock', 'stock_quantity', 'stock_status' );
	$touch = array(
		'name'               => array( 'name' ),
		'sku'                => array( 'sku' ),
		'global_unique_id'   => array( 'global_unique_id' ),
		'description'        => array( 'description' ),
		'short_description'  => array( 'short_description' ),
		'status'             => array( 'status' ),
		'regular_price'      => $price,
		'sale_price'         => $price,
		'date_on_sale_from'  => $price,
		'date_on_sale_to'    => $price,
		'tax_status'         => array( 'tax_status' ),
		'virtual'            => array( 'virtual' ),
		'downloadable'       => array( 'downloadable' ),
		'manage_stock'       => $stock,
		'stock_quantity'     => $stock,
		'stock_status'       => $stock,
		'sold_individually'  => array( 'sold_individually' ),
		'weight'             => array( 'weight' ),
		'dimensions'         => array( 'length', 'width', 'height' ),
		'shipping_class'     => array( 'shipping_class_id' ),
		'catalog_visibility' => array( 'catalog_visibility' ),
		'featured'           => array( 'featured' ),
		'categories'         => array( 'category_ids' ),
		'tags'               => array( 'tag_ids' ),
		'brands'             => array( 'brand_ids' ),
		'images'             => array( 'image_id', 'gallery_image_ids' ),
	);

	// Reads one property the way the ability writes it. Sale dates become timestamps, so that they compare and restore exactly.
	$read = static function ( $product, $property ) {
		$value = $product->{'get_' . $property}( 'edit' );
		return $value instanceof DateTimeInterface ? $value->getTimestamp() : $value;
	};

	// The state of the fields that this call names, read with wc_get_product(). A call that names any other field is refused.
	$state = static function ( $input ) use ( $touch, $read ) {
		$input = is_array( $input ) ? $input : array();
		foreach ( array_keys( $input ) as $field ) {
			if ( 'id' !== $field && ! isset( $touch[ $field ] ) ) {
				return new WP_Error( 'wpcmcp_not_restorable', __( 'This update changes a field that the bridge cannot restore after a failure, so nothing was changed.', 'wp-control-mcp' ), array( 'status' => 400 ) );
			}
		}

		$id      = (int) ( $input['id'] ?? 0 );
		$product = wc_get_product( $id );
		if ( ! is_object( $product ) ) {
			return new WP_Error( 'wpcmcp_product_not_found', __( 'The product was not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		if ( is_a( $product, 'WC_Product_Variation' ) ) {
			return new WP_Error( 'wpcmcp_not_restorable', __( 'Updating a variation can also change its parent product, so the bridge cannot safely restore it after a failure.', 'wp-control-mcp' ), array( 'status' => 400 ) );
		}

		$snapshot = array( 'id' => $id );
		foreach ( array_keys( $input ) as $field ) {
			if ( 'id' === $field ) {
				continue;
			}
			foreach ( $touch[ $field ] as $property ) {
				$snapshot[ $property ] = $read( $product, $property );
			}
		}
		return $snapshot;
	};

	// Puts back the properties of the state, and saves. Only properties in the table can be written.
	$restore = static function ( $before ) use ( $touch ) {
		$before  = is_array( $before ) ? $before : array();
		$product = wc_get_product( (int) ( $before['id'] ?? 0 ) );
		if ( ! is_object( $product ) ) {
			return new WP_Error( 'wpcmcp_restore_failed', __( 'The product to restore was not found.', 'wp-control-mcp' ) );
		}

		$allowed = array();
		foreach ( $touch as $properties ) {
			foreach ( $properties as $property ) {
				$allowed[ $property ] = true;
			}
		}
		foreach ( $before as $property => $value ) {
			if ( 'id' !== $property && isset( $allowed[ $property ] ) ) {
				$product->{'set_' . $property}( $value );
			}
		}

		$saved = $product->save();
		if ( is_wp_error( $saved ) || ! $saved ) {
			return new WP_Error( 'wpcmcp_restore_failed', __( 'The product could not be saved after the restore.', 'wp-control-mcp' ) );
		}
		return true;
	};

	return array(
		'woocommerce/products-query'           => array(
			'mode'    => 'read',
			'note'    => 'Find products by ID or catalog filters.',
			'state'   => null,
			'restore' => null,
		),
		'woocommerce/product-terms-query'      => array(
			'mode'                   => 'read',
			'note'                   => 'Find product categories, tags, brands, shipping classes and global attribute terms.',
			'state'                  => null,
			'restore'                => null,
			'permission_needs_input' => true,
		),
		'woocommerce/product-attributes-query' => array(
			'mode'    => 'read',
			'note'    => 'List global product attributes and their terms.',
			'state'   => null,
			'restore' => null,
		),
		'woocommerce/product-reviews-query'    => array(
			'mode'    => 'read',
			'note'    => 'Find product reviews with their ratings and moderation status.',
			'state'   => null,
			'restore' => null,
		),
		'woocommerce/coupons-query'            => array(
			'mode'    => 'read',
			'note'    => 'Find coupons by ID, code or search term.',
			'state'   => null,
			'restore' => null,
		),
		'woocommerce/product-create'           => array(
			'mode'    => 'write',
			'note'    => 'Create a product. Not reversible: a failed call may still have created one.',
			'state'   => null,
			'restore' => null,
		),
		'woocommerce/product-update'           => array(
			'mode'                   => 'write',
			'note'                   => 'Update supported product fields. Names, SKUs, descriptions, status, prices and sale dates, stock, catalog fields, categories, tags, brands, images, shipping class and dimensions are restored after a failure. Variation edits, attributes, grouped product membership, external links, product type changes, extension fields and any other field the profile cannot restore are refused.',
			'state'                  => $state,
			'restore'                => $restore,
			'permission_needs_input' => true,
		),
		'woocommerce/product-term-create'      => array(
			'mode'                   => 'write',
			'note'                   => 'Create a product category, tag, brand or global attribute term. Not reversible.',
			'state'                  => null,
			'restore'                => null,
			'permission_needs_input' => true,
		),
		'woocommerce/product-term-update'      => array(
			'mode'                   => 'write',
			'note'                   => 'Update a product category, tag, brand or global attribute term. Not reversible.',
			'state'                  => null,
			'restore'                => null,
			'permission_needs_input' => true,
		),
		'woocommerce/product-review-reply'     => array(
			'mode'                   => 'write',
			'note'                   => 'Publish a reply to a product review. Not reversible.',
			'state'                  => null,
			'restore'                => null,
			'permission_needs_input' => true,
		),
		'woocommerce/coupon-create'            => array(
			'mode'    => 'write',
			'note'    => 'Create a coupon. Not reversible.',
			'state'   => null,
			'restore' => null,
		),
		'woocommerce/coupon-update'            => array(
			'mode'                   => 'write',
			'note'                   => 'Update a coupon, such as its amount, expiry date or usage limits. Not reversible.',
			'state'                  => null,
			'restore'                => null,
			'permission_needs_input' => true,
		),
	);
} )();
