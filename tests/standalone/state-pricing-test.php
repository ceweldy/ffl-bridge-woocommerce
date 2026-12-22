<?php

require __DIR__ . '/lib/harness.php';

$_POST['_wpnonce'] = wp_create_nonce( 'ffl_bridge_settings-options' );

function wp_verify_nonce( $nonce, $action ) {
	return wp_create_nonce( $action ) === $nonce;
}

function checked( $value, $expected ) {
	if ( $value === $expected ) {
		echo 'checked';
	}
}

function selected( $value, $expected ) {
	if ( $value === $expected ) {
		echo 'selected';
	}
}

function add_settings_error( $key, $code, $message ) {
	$GLOBALS['ffl_t']['errors'][] = $message;
}

function pricing_cart( array $options = array() ): void {
	update_option( 'ffl_bridge_categories', array( 5 ) );
	update_option( 'ffl_bridge_ammo_categories', array( 9 ) );
	update_option( 'ffl_bridge_ammo_ffl_states', array( 'CA' ) );
	update_option( 'ffl_bridge_state_pricing', $options + array( 'enabled' => 'yes', 'default' => '10.00' ) );
	WC()->customer->set_shipping_country( 'US' );
	WC()->customer->set_shipping_state( 'CA' );
	WC()->cart->add( 1, array( 5 ), 2 );
}

function pricing_fee(): ?float {
	WC()->cart->calculate_totals();
	return WC()->cart->fees['State adjustment']->amount ?? null;
}

ffl_test( 'off by default, including frontend refresh', function () {
	WC()->cart->add( 1 );
	WC()->customer->set_shipping_country( 'US' );
	WC()->customer->set_shipping_state( 'CA' );
	ffl_assert_same( false, FFL_Bridge_Checkout::get_frontend_config()['statePricing'] );
	ffl_assert_same( null, pricing_fee() );
} );

ffl_test( 'default applies once and recalculations leave one fee', function () {
	pricing_cart();
	ffl_assert_same( true, FFL_Bridge_Checkout::get_frontend_config()['statePricing'] );
	ffl_assert_same( 10.0, pricing_fee() );
	ffl_assert_same( 10.0, pricing_fee() );
	ffl_assert_same( 1, count( WC()->cart->fees ) );
	ffl_assert_same( false, WC()->cart->fees['State adjustment']->taxable );
	update_option( 'ffl_bridge_required', 'no' );
	foreach ( array( 'woocommerce_checkout_create_order', 'woocommerce_store_api_checkout_update_order_meta' ) as $hook ) {
		$order = new WC_Order();
		do_action( $hook, $order );
		ffl_assert_same( 'default', $order->get_meta( '_ffl_bridge_state_adjustment' )['source'] );
	}
} );

ffl_test( 'per item counts routed ammo and firearms but skips other units', function () {
	pricing_cart( array( 'mode' => 'per_ffl_item', 'default' => '0.29', 'taxable' => 'yes' ) );
	WC()->cart->add( 2, array( 9 ), 3 );
	WC()->cart->add( 3, array( 7 ), 7 );
	ffl_assert_same( 1.45, pricing_fee() );
	ffl_assert_same( true, WC()->cart->fees['State adjustment']->taxable );
	WC()->customer->set_shipping_state( 'NY' );
	ffl_assert_same( 0.58, pricing_fee() );
	WC()->cart->items['line1']['quantity'] = 0;
	ffl_assert_same( null, pricing_fee() );
	unset( WC()->cart->items['line1'] );
	ffl_assert_same( false, FFL_Bridge_Checkout::cart_requires_ffl() );
	ffl_assert_same( null, pricing_fee() );
} );

ffl_test( 'dealer overrides destination and zero overrides a positive default', function () {
	pricing_cart( array( 'default' => '0.00', 'states' => array( 'CA' => '20.00' ) ) );
	ffl_assert_same( 20.0, pricing_fee() );
	ffl_test_select_dealer( ffl_test_dealer() );
	ffl_assert_same( null, pricing_fee() );
	update_option( 'ffl_bridge_state_pricing', array( 'enabled' => 'yes', 'default' => '10.00', 'states' => array( 'CA' => '0.00' ) ) );
	ffl_assert_same( 10.0, pricing_fee() );
	FFL_Bridge_Checkout::clear_selection();
	ffl_assert_same( null, pricing_fee() );
} );

ffl_test( 'discounts respect the merchandise total and record the applied amount', function () {
	pricing_cart( array( 'default' => '-5.00' ) );
	ffl_assert_same( -5.0, pricing_fee() );
	update_option( 'ffl_bridge_state_pricing', array( 'enabled' => 'yes', 'default' => '-50.00' ) );
	ffl_assert_same( -20.0, pricing_fee() );
	foreach ( array( 'per_order' => 1, 'per_ffl_item' => 2 ) as $mode => $quantity ) {
		update_option( 'ffl_bridge_state_pricing', array( 'enabled' => 'yes', 'mode' => $mode, 'states' => array( 'CA' => '-30.00' ) ) );
		ffl_assert_same( -20.0, pricing_fee() );
		$order = new WC_Order();
		FFL_Bridge_State_Pricing::record( $order );
		ffl_assert_same(
			array( 'state' => 'CA', 'unit' => '-30.00', 'mode' => $mode, 'quantity' => $quantity, 'source' => 'override', 'amount' => '-20.00' ),
			$order->get_meta( '_ffl_bridge_state_adjustment' )
		);
	}
	WC()->cart->items['line1']['line_total'] = 0;
	ffl_assert_same( null, pricing_fee() );
	FFL_Bridge_State_Pricing::record( $order );
	ffl_assert_same( '', $order->get_meta( '_ffl_bridge_state_adjustment' ) );
} );

ffl_test( 'outside the fifty states and pickup without a dealer are exempt', function () {
	pricing_cart();
	foreach ( array( 'DC', 'PR', 'VI', 'AA', 'AE', 'AP', '' ) as $code ) {
		WC()->customer->set_shipping_state( $code );
		ffl_assert_same( null, pricing_fee(), $code );
	}
	WC()->customer->set_shipping_state( 'CA' );
	WC()->customer->set_shipping_country( 'CA' );
	ffl_assert_same( null, pricing_fee() );
	WC()->customer->set_shipping_country( 'US' );
	update_option( 'ffl_bridge_store_license', ffl_test_dealer()['license'] );
	update_option( 'ffl_bridge_store_dealer_id', ffl_test_dealer()['id'] );
	WC()->session->set( 'chosen_shipping_methods', array( 'local_pickup:1' ) );
	ffl_assert_same( true, FFL_Bridge_Store_Pickup::active() );
	ffl_assert_same( null, pricing_fee() );
} );

ffl_test( 'disabled form retains explicit overrides, bounds, and signs', function () {
	pricing_cart();
	$config = FFL_Bridge_State_Pricing::sanitize(
		array(
			'default' => '+9999.99',
			'mode'    => 'bad',
			'label'   => '<b></b>',
			'states'  => array( 'CA' => '20', 'TX' => '-9999.99', 'WA' => '0', 'NY' => '9999.99', 'DC' => '7', 'ZZ' => '4' ),
		)
	);
	ffl_assert_same( '9999.99', $config['default'] );
	ffl_assert_same( 'per_order', $config['mode'] );
	ffl_assert_same( 'State adjustment', $config['label'] );
	ffl_assert_same( array( 'CA' => '20.00', 'TX' => '-9999.99', 'WA' => '0.00', 'NY' => '9999.99' ), $config['states'] );
	update_option( 'ffl_bridge_state_pricing', $config );
	ffl_assert_same( null, pricing_fee() );
	$config['enabled'] = 'yes';
	$config['mode']    = 'per_ffl_item';
	update_option( 'ffl_bridge_state_pricing', FFL_Bridge_State_Pricing::sanitize( $config ) );
	ffl_assert_same( 40.0, pricing_fee() );
} );

ffl_test( 'invalid amounts reject the entire change with an error', function () {
	pricing_cart();
	foreach ( array( '1e2', 'abc', '1.234', '-10000', '+10000', array() ) as $bad ) {
		$saved = FFL_Bridge_State_Pricing::sanitize( array( 'states' => array( 'CA' => $bad ) ) );
		ffl_assert_same( '10.00', $saved['default'] );
	}
	ffl_assert_same( 6, count( $GLOBALS['ffl_t']['errors'] ) );
} );

ffl_test( 'settings show all states, custom badge, frequency and summary', function () {
	pricing_cart( array( 'states' => array( 'CA' => '20.00' ) ) );
	ob_start();
	FFL_Bridge_State_Pricing::render();
	$html = ob_get_clean();
	ffl_assert_same( 50, substr_count( $html, 'data-code=' ) );
	ffl_assert_contains( 'CA +$20.00', $html );
	foreach ( array( 'is-custom" data-code="CA"', 'California (CA)', 'Custom', 'Once per order', 'Per FFL item', 'ffl-summary', 'Clear all custom states' ) as $text ) {
		ffl_assert_contains( $text, $html );
	}
} );

ffl_test( 'the settings nonce is required and labels are sanitized and limited', function () {
	$label = '<b>' . str_repeat( 'a', 70 ) . '</b>';
	$clean = FFL_Bridge_State_Pricing::sanitize( array( 'label' => $label ) );
	ffl_assert_same( str_repeat( 'a', 60 ), $clean['label'] );
	$_POST['_wpnonce'] = 'wrong';
	$clean = FFL_Bridge_State_Pricing::sanitize( array( 'enabled' => 'yes' ) );
	ffl_assert_same( 'no', $clean['enabled'] );
} );

ffl_test_finish();
