<?php
/** WooCommerce orders and payment-sensitive abilities. Kept separate from the WC1 product profile. */

defined( 'ABSPATH' ) || exit;

return ( static function () {
	$with_fields = static function ( $properties, $required = array() ) {
		return static function ( $schema ) use ( $properties, $required ) {
			$schema['properties'] = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();
			$schema['properties'] = array_merge( $schema['properties'], $properties );
			$schema['required'] = isset( $schema['required'] ) && is_array( $schema['required'] ) ? $schema['required'] : array();
			$schema['required'] = array_values( array_unique( array_merge( $schema['required'], $required ) ) );
			$schema['additionalProperties'] = false;
			return $schema;
		};
	};
	$confirmation_error = static function ( $code, $message ) {
		return new WP_Error( $code, __( $message, 'wp-control-mcp' ), array( 'status' => 400 ) );
	};
	$order_for_input = static function ( $input ) {
		$id = isset( $input['id'] ) ? (int) $input['id'] : 0;
		if ( $id < 1 || ! function_exists( 'wc_get_order' ) ) {
			return new WP_Error( 'woocommerce_ability_order_not_found', __( 'The order was not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		$order = wc_get_order( $id );
		if ( ! is_object( $order ) ) {
			return new WP_Error( 'woocommerce_ability_order_not_found', __( 'The order was not found.', 'wp-control-mcp' ), array( 'status' => 404 ) );
		}
		return $order;
	};
	$confirm_order = static function ( $input, $prepared ) use ( $order_for_input, $confirmation_error ) {
		$order = $order_for_input( $prepared );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		if ( ! is_callable( array( $order, 'get_order_number' ) ) || ! isset( $input['confirm_order_number'] ) || (string) $input['confirm_order_number'] !== (string) $order->get_order_number() ) {
			return $confirmation_error( 'woocommerce_ability_order_confirmation_mismatch', 'The confirmed order number does not match the order being changed.' );
		}
		return true;
	};
	$refund_schema = static function ( $schema ) use ( $with_fields ) {
		$schema = $with_fields(
			array(
				'confirm_order_number' => array( 'type' => 'string', 'description' => 'Repeat the WooCommerce order number before a refund.' ),
				'confirm_amount'       => array( 'type' => 'string', 'description' => 'Repeat the exact refund amount in the store currency.' ),
				'allow_repeat'         => array( 'type' => 'boolean', 'default' => false, 'description' => 'Only set true when the merchant explicitly approves an identical refund within ten minutes.' ),
			),
			array( 'confirm_order_number', 'confirm_amount' )
		)( $schema );
		if ( isset( $schema['properties']['refund_payment'] ) ) {
			$schema['properties']['refund_payment']['default'] = false;
		}
		return $schema;
	};
	/*
	 * Claim a refund for ten minutes: true when this call gets it, false when another call holds it, null when the claim cannot be checked or stored.
	 * add_option() overwrites the row of a simultaneous request and returns true, so a named database lock guards the read and the write.
	 */
	$claim_refund = static function ( $key, $now, $allow_repeat ) {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return null;
		}
		$option = 'wpcmcp_wc2_refund_claims';
		$key    = hash( 'sha256', $key );
		$lock   = 'wpcmcp_refund_' . md5( ( defined( 'DB_NAME' ) ? DB_NAME : '' ) . ':' . $wpdb->options ); // Lock names are shared by all databases of the server.
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK( %s, %d )', $lock, 5 ) ) ) {
			return null;
		}
		try {
			// Another request may have saved a claim after this one filled its cache.
			wp_cache_delete( $option, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			$claims = array_filter(
				(array) get_option( $option, array() ),
				static function ( $time ) use ( $now ) {
					return $now - (int) $time <= 600;
				}
			);
			if ( isset( $claims[ $key ] ) && ! $allow_repeat ) {
				return false;
			}
			// update_option() returns false for an unchanged value, which a repeat in the same second would be.
			if ( isset( $claims[ $key ] ) && $now === $claims[ $key ] ) {
				return true;
			}
			$claims[ $key ] = $now;
			return update_option( $option, $claims, false ) ? true : null;
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK( %s )', $lock ) );
		}
	};
	$refund_pre_execute = static function ( $input, $prepared ) use ( $order_for_input, $confirmation_error, $claim_refund ) {
		$order = $order_for_input( $prepared );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		if ( ! is_callable( array( $order, 'get_order_number' ) ) || ! is_callable( array( $order, 'get_remaining_refund_amount' ) ) ) {
			return new WP_Error( 'woocommerce_ability_refund_check_unavailable', __( 'The order refund limit could not be checked.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		if ( ! isset( $prepared['amount'] ) ) {
			return $confirmation_error( 'woocommerce_ability_order_refund_missing_amount', 'Send the refund amount in the amount field, also when line_items are sent, so that it can be confirmed.' );
		}
		$decimals = function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
		$amount = is_numeric( $prepared['amount'] ) ? (float) wc_format_decimal( $prepared['amount'], $decimals, false ) : -1;
		$confirmed_amount = isset( $input['confirm_amount'] ) && is_numeric( $input['confirm_amount'] ) ? (float) wc_format_decimal( $input['confirm_amount'], $decimals, false ) : -2;
		if ( (string) $input['confirm_order_number'] !== (string) $order->get_order_number() || $amount <= 0 || $amount !== $confirmed_amount || (float) $prepared['amount'] !== (float) $input['confirm_amount'] ) {
			return $confirmation_error( 'woocommerce_ability_order_refund_confirmation_mismatch', 'The confirmed order number or amount does not match this refund.' );
		}

		$now = time();
		$recent_refund = false;
		if ( is_callable( array( $order, 'get_refunds' ) ) ) {
			foreach ( (array) $order->get_refunds() as $refund ) {
				if ( ! is_object( $refund ) || ! is_callable( array( $refund, 'get_date_created' ) ) ) {
					continue;
				}
				$created = $refund->get_date_created();
				if ( ! is_object( $created ) || ! is_callable( array( $created, 'getTimestamp' ) ) ) {
					continue;
				}
				$age = $now - (int) $created->getTimestamp();
				if ( $age < 0 || $age > 600 ) {
					continue;
				}
				$existing_amount = is_callable( array( $refund, 'get_amount' ) ) ? $refund->get_amount() : ( is_callable( array( $refund, 'get_total' ) ) ? abs( (float) $refund->get_total() ) : null );
				if ( null !== $existing_amount && is_numeric( $existing_amount ) && (float) wc_format_decimal( abs( (float) $existing_amount ), $decimals, false ) === $amount ) {
					$recent_refund = true;
					break;
				}
			}
		}

		$allow_repeat   = true === ( $input['allow_repeat'] ?? false );
		$repeat_message = 'An identical refund was recorded or attempted within ten minutes. Check the refunds of the order first. Only if the merchant asks for a second identical refund, set allow_repeat to true, and set allow_duplicate_of to the ID of the first refund if there is one.';
		if ( ! $allow_repeat && $recent_refund ) {
			return $confirmation_error( 'woocommerce_ability_order_refund_repeat', $repeat_message );
		}
		// Re-read from the WooCommerce order object directly before the ability call; never query posts or postmeta.
		$remaining = (float) wc_format_decimal( $order->get_remaining_refund_amount(), $decimals, false );
		if ( $amount > $remaining ) {
			return $confirmation_error( 'woocommerce_ability_order_refund_exceeds_remaining', 'The refund amount is greater than the order amount still refundable.' );
		}

		$claimed = $claim_refund( (string) $order->get_id() . ':' . wc_format_decimal( $amount, $decimals, false ), $now, $allow_repeat );
		if ( null === $claimed ) {
			return new WP_Error( 'woocommerce_ability_refund_check_unavailable', __( 'The repeat-refund check could not be recorded, so no refund was sent.', 'wp-control-mcp' ), array( 'status' => 500 ) );
		}
		return $claimed ? true : $confirmation_error( 'woocommerce_ability_order_refund_repeat', $repeat_message );
	};
	// Only a clear refusal is a known result. Everything else may come after the refund was saved or the money moved.
	$refund_unknown = static function ( $error ) {
		if ( in_array( $error->get_error_code(), array( 'ability_invalid_input', 'ability_invalid_permissions', 'woocommerce_ability_order_refund_lock_failed' ), true ) ) {
			return false;
		}
		$data   = $error->get_error_data();
		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 500;
		return $status < 400 || $status > 499;
	};
	$email_schema = $with_fields(
		array( 'confirm_email_address' => array( 'type' => 'string', 'description' => 'Repeat the billing email address that will receive the order email.' ) ),
		array( 'confirm_email_address' )
	);
	$email_pre_execute = static function ( $input, $prepared ) use ( $order_for_input, $confirmation_error ) {
		$order = $order_for_input( $prepared );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$recipient = is_callable( array( $order, 'get_billing_email' ) ) ? (string) $order->get_billing_email() : '';
		if ( '' === $recipient || ! isset( $input['confirm_email_address'] ) || (string) $input['confirm_email_address'] !== $recipient ) {
			return $confirmation_error( 'woocommerce_ability_order_email_confirmation_mismatch', 'The confirmed email address does not match the order recipient.' );
		}
		return true;
	};
	// WooCommerce emails a customer note to the billing address, so it needs the same confirmation as an email.
	$note_pre_execute = static function ( $input, $prepared ) use ( $confirm_order, $email_pre_execute ) {
		$confirmed = $confirm_order( $input, $prepared );
		return true === $confirmed && ! empty( $prepared['customer_note'] ) ? $email_pre_execute( $input, $prepared ) : $confirmed;
	};
	$gateway_schema = $with_fields(
		array( 'confirm_gateway_id' => array( 'type' => 'string', 'description' => 'Repeat the payment gateway ID being changed.' ) ),
		array( 'confirm_gateway_id' )
	);
	$gateway_pre_execute = static function ( $input, $prepared ) use ( $confirmation_error ) {
		if ( ! isset( $input['confirm_gateway_id'], $prepared['id'] ) || (string) $input['confirm_gateway_id'] !== (string) $prepared['id'] ) {
			return $confirmation_error( 'woocommerce_ability_gateway_confirmation_mismatch', 'The confirmed gateway ID does not match the gateway being changed.' );
		}
		return true;
	};
	$group_schema = $with_fields(
		array( 'confirm_group_id' => array( 'type' => 'string', 'description' => 'Repeat the WooCommerce settings group being changed.' ) ),
		array( 'confirm_group_id' )
	);
	$group_pre_execute = static function ( $input, $prepared ) use ( $confirmation_error ) {
		return isset( $input['confirm_group_id'], $prepared['group'] ) && (string) $input['confirm_group_id'] === (string) $prepared['group']
			? true
			: $confirmation_error( 'woocommerce_ability_settings_confirmation_mismatch', 'The confirmed settings group does not match the group being changed.' );
	};
	$customer_schema = $with_fields(
		array( 'confirm_customer_id' => array( 'type' => 'string', 'description' => 'Repeat the customer ID being changed.' ) ),
		array( 'confirm_customer_id' )
	);
	$customer_pre_execute = static function ( $input, $prepared ) use ( $confirmation_error ) {
		return isset( $input['confirm_customer_id'], $prepared['id'] ) && (string) $input['confirm_customer_id'] === (string) $prepared['id']
			? true
			: $confirmation_error( 'woocommerce_ability_customer_confirmation_mismatch', 'The confirmed customer ID does not match the customer being changed.' );
	};
	$create_schema = $with_fields(
		array( 'confirm_customer_id' => array( 'type' => 'string', 'description' => 'Repeat the customer ID, or guest, for the new order.' ) ),
		array( 'confirm_customer_id' )
	);
	$create_pre_execute = static function ( $input, $prepared ) use ( $confirmation_error ) {
		$customer = isset( $prepared['customer_id'] ) ? (string) $prepared['customer_id'] : 'guest';
		return isset( $input['confirm_customer_id'] ) && (string) $input['confirm_customer_id'] === $customer
			? true
			: $confirmation_error( 'woocommerce_ability_order_create_confirmation_mismatch', 'The confirmed customer does not match the new order.' );
	};
	$status_schema = $with_fields(
		array(
			'confirm_order_number' => array( 'type' => 'string', 'description' => 'Repeat the WooCommerce order number before changing its status.' ),
			'dry_run'               => array( 'type' => 'boolean', 'default' => false, 'description' => 'Preview status and email effects without changing the order.' ),
		),
		array( 'confirm_order_number' )
	);
	// WooCommerce records a refund of the whole remaining amount when an order gets the status "refunded".
	$status_pre_execute = static function ( $input, $prepared ) use ( $confirm_order, $order_for_input, $confirmation_error ) {
		$confirmed = $confirm_order( $input, $prepared );
		if ( true !== $confirmed || 'refunded' !== ( $prepared['status'] ?? '' ) ) {
			return $confirmed;
		}
		$order = $order_for_input( $prepared );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		if ( ! is_callable( array( $order, 'get_remaining_refund_amount' ) ) || (float) $order->get_remaining_refund_amount() > 0 ) {
			return $confirmation_error( 'woocommerce_ability_order_status_records_refund', 'This status records a refund of the whole remaining amount. Use woocommerce/order-refund-create, which confirms the amount; a full refund also sets the status.' );
		}
		return true;
	};
	$status_preview = static function ( $input, $prepared ) use ( $order_for_input ) {
		$order = $order_for_input( $prepared );
		if ( is_wp_error( $order ) ) {
			return $order;
		}
		$status = isset( $prepared['status'] ) ? (string) $prepared['status'] : '';
		$emails = array( 'processing', 'on-hold', 'completed', 'cancelled', 'failed' );
		$current_status = is_callable( array( $order, 'get_status' ) ) ? (string) $order->get_status() : '';
		$would_send_email = '' === $current_status ? null : ( $current_status === $status ? false : ( in_array( $status, $emails, true ) ? true : null ) );
		return array(
			'dry_run'          => true,
			'order_id'         => (int) ( $prepared['id'] ?? 0 ),
			'status'           => $status,
			'would_send_email' => $would_send_email,
			'email_effect'     => true === $would_send_email ? 'WooCommerce may send a customer or store email for this status.' : ( false === $would_send_email ? 'The order already has this status, so no status email is expected.' : 'The core email effect for this status is unknown.' ),
		);
	};

	$profiles = array(
		'woocommerce/orders-query' => array(
			'mode' => 'read',
			'audit' => true,
			'note' => 'Find orders by ID or order filters. Returns order and customer data; each call is audited.',
		),
		'woocommerce/order-notes-query' => array(
			'mode' => 'read',
			'audit' => true,
			'permission_needs_input' => true,
			'note' => 'List notes on one order. Notes may contain personal data; each call is audited.',
		),
		'woocommerce/order-refunds-query' => array(
			'mode' => 'read',
			'audit' => true,
			'permission_needs_input' => true,
			'note' => 'List refunds for one order. Each call is audited.',
		),
		'woocommerce/customers-query' => array(
			'mode' => 'read',
			'audit' => true,
			'note' => 'Find registered or guest customers and their order summaries. Each call is audited.',
		),
		'woocommerce/order-create' => array(
			'mode' => 'danger',
			'reversible' => false,
			'input_schema' => $create_schema,
			'pre_execute' => $create_pre_execute,
			'note' => 'Create an order. Repeat the customer ID, or guest, in confirm_customer_id. A processing, on-hold or completed order can reduce stock and send emails. Not reversible.',
		),
		'woocommerce/order-update' => array(
			'mode' => 'danger',
			'reversible' => false,
			'permission_needs_input' => true,
			'input_schema' => $with_fields( array( 'confirm_order_number' => array( 'type' => 'string', 'description' => 'Repeat the WooCommerce order number being changed.' ) ), array( 'confirm_order_number' ) ),
			'pre_execute' => $confirm_order,
			'note' => 'Update an order. Repeat its current order number in confirm_order_number. Not reversible.',
		),
		'woocommerce/order-update-status' => array(
			'mode' => 'danger',
			'reversible' => false,
			'permission_needs_input' => true,
			'input_schema' => $status_schema,
			'pre_execute' => $status_pre_execute,
			'dry_run_field' => 'dry_run',
			'preview' => $status_preview,
			'note' => 'Change an order status. Repeat its current order number in confirm_order_number. dry_run, also sent with confirm true, previews whether a core status email may be sent. The status refunded is refused while an amount is left to refund. Not reversible.',
		),
		'woocommerce/order-add-note' => array(
			'mode' => 'danger',
			'reversible' => false,
			'permission_needs_input' => true,
			'input_schema' => $with_fields( array( 'confirm_order_number' => array( 'type' => 'string', 'description' => 'Repeat the WooCommerce order number receiving the note.' ), 'confirm_email_address' => array( 'type' => 'string', 'description' => 'Required when customer_note is true: repeat the billing email address that will receive the note.' ) ), array( 'confirm_order_number' ) ),
			'pre_execute' => $note_pre_execute,
			'note' => 'Add an order note. Repeat the order number in confirm_order_number. With customer_note true the note is emailed to the customer; also repeat the address in confirm_email_address. Not reversible.',
		),
		'woocommerce/order-send-email' => array(
			'mode' => 'danger',
			'reversible' => false,
			'permission_needs_input' => true,
			'input_schema' => $email_schema,
			'pre_execute' => $email_pre_execute,
			'note' => 'Send an order email to the billing address. Repeat that exact address in confirm_email_address. Not reversible.',
		),
		'woocommerce/order-refund-create' => array(
			'mode' => 'danger',
			'reversible' => false,
			'defaults' => array( 'refund_payment' => false ),
			'permission_needs_input' => true,
			'input_schema' => $refund_schema,
			'pre_execute' => $refund_pre_execute,
			'unknown_outcome' => $refund_unknown,
			'note' => 'Record a refund by default; refund_payment true asks the gateway to return money. Always send amount, and repeat both the order number and exact amount. Re-read the remaining refundable amount before every call; the same order and amount are refused for ten minutes unless allow_repeat is true. An error with outcome unknown may follow a completed refund: never retry it. Not reversible.',
		),
		'woocommerce/payment-gateway-update' => array(
			'mode' => 'danger',
			'reversible' => false,
			'input_schema' => $gateway_schema,
			'pre_execute' => $gateway_pre_execute,
			'note' => 'Change an enabled gateway, checkout title or position. Repeat its ID in confirm_gateway_id. The profile does not read gateway secrets. Not reversible.',
		),
		'woocommerce/settings-update' => array(
			'mode' => 'danger',
			'reversible' => false,
			'input_schema' => $group_schema,
			'pre_execute' => $group_pre_execute,
			'note' => 'Update settings in one opted-in WooCommerce settings group. Repeat the group ID in confirm_group_id. Not reversible.',
		),
		'woocommerce/customer-update' => array(
			'mode' => 'danger',
			'reversible' => false,
			'permission_needs_input' => true,
			'input_schema' => $customer_schema,
			'pre_execute' => $customer_pre_execute,
			'note' => 'Update one registered customer. Repeat the customer ID in confirm_customer_id. Not reversible.',
		),
	);

	return $profiles;
} )();
