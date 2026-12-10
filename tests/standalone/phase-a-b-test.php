<?php
// Phase A (1.3.0) and Phase B (1.4.0) together: the "Requires FFL transfer"
// flags and child categories feed every Phase B feature through
// FFL_Bridge_Rules, and ship to dealer leaves the order's shipping address
// alone when "Split mixed carts" splits the cart.
// Run: php tests/standalone/phase-a-b-test.php

require __DIR__ . '/lib/harness.php';

const FIREARMS  = 5;
const RIFLES    = 6; // Child of FIREARMS.
const APPAREL   = 7;
const SHIRT     = 40;
const VARIATION = 41;

function woocommerce_store_api_register_update_callback( $args ) {}

/** A store with a firearms category and one flagged variation of a shirt. */
function ffl_ab_store( array $options = array() ): void {
	foreach ( array_merge( array( 'ffl_bridge_categories' => array( FIREARMS ), 'ffl_bridge_product_flags' => 'yes' ), $options ) as $name => $value ) {
		update_option( $name, $value );
	}
	$GLOBALS['ffl_t']['post_meta'][ VARIATION ]['_ffl_bridge_requires_ffl'] = 'yes';
	$GLOBALS['ffl_t']['ancestors'][ RIFLES ]                                  = array( FIREARMS );
}

function ffl_ab_package(): array {
	$contents = WC()->cart->get_cart();
	return array(
		array(
			'contents'        => $contents,
			'contents_cost'   => array_sum( array_column( $contents, 'line_total' ) ),
			'applied_coupons' => array(),
			'user'            => array( 'ID' => 0 ),
			'destination'     => array( 'country' => 'US', 'state' => 'TX', 'postcode' => '78701', 'city' => 'Austin', 'address' => '500 Oak Ave', 'address_1' => '500 Oak Ave', 'address_2' => '' ),
			'cart_subtotal'   => 30.0,
		),
	);
}

ffl_test( 'a flagged variation goes to the dealer package of a split cart', function () {
	ffl_ab_store( array( 'ffl_bridge_split_shipments' => 'yes' ) );
	$flagged = WC()->cart->add( SHIRT, array( APPAREL ), 1, VARIATION );
	$plain   = WC()->cart->add( 50, array( APPAREL ) );
	$packages = apply_filters( 'woocommerce_cart_shipping_packages', ffl_ab_package() );
	ffl_assert_same( 2, count( $packages ), 'the cart is split' );
	ffl_assert_same( array( $flagged ), array_keys( $packages[0]['contents'] ), 'dealer package' );
	ffl_assert_same( array( $plain ), array_keys( $packages[1]['contents'] ), 'customer package' );
} );

ffl_test( 'a firearms state rule covers a flagged variation', function () {
	ffl_ab_store( array( 'ffl_bridge_state_rules' => array( array( 'applies_to' => 'firearms', 'states' => array( 'CA' ), 'message' => 'No firearms to %s.', 'category' => 0 ) ) ) );
	$order = new WC_Order();
	$order->props = array( 'billing_state' => 'CA', 'billing_country' => 'US' );
	$order->add_product_line( SHIRT, array( APPAREL ), 1, VARIATION );
	ffl_assert_same( 'No firearms to CA.', ffl_run_hook_catching( 'woocommerce_store_api_checkout_update_order_from_request', $order, null ) );
} );

ffl_test( 'a category state rule on a parent category covers its child categories', function () {
	ffl_ab_store( array( 'ffl_bridge_state_rules' => array( array( 'applies_to' => 'category', 'states' => array( 'CA' ), 'message' => 'Not to %s.', 'category' => FIREARMS ) ) ) );
	$order = new WC_Order();
	$order->props = array( 'billing_state' => 'CA', 'billing_country' => 'US' );
	$order->add_product_line( 60, array( RIFLES ) );
	ffl_assert_same( 'Not to CA.', ffl_run_hook_catching( 'woocommerce_store_api_checkout_update_order_from_request', $order, null ) );
} );

ffl_test( 'ship to dealer leaves the shipping address alone when the cart is split', function () {
	ffl_ab_store( array( 'ffl_bridge_ship_to_dealer' => 'yes', 'ffl_bridge_split_shipments' => 'yes' ) );
	WC()->cart->add( 60, array( RIFLES ) );
	WC()->cart->add( 50, array( APPAREL ) );
	ffl_assert_same( true, FFL_Bridge_Split::cart_is_split(), 'mixed cart is split' );
	ffl_assert_same( false, FFL_Bridge_Ship_To_Dealer::applies(), 'customer items ship to the customer' );
} );

ffl_test( 'ship to dealer still applies to a dealer-only cart with split on, and to a mixed cart with split off', function () {
	ffl_ab_store( array( 'ffl_bridge_ship_to_dealer' => 'yes', 'ffl_bridge_split_shipments' => 'yes' ) );
	WC()->cart->add( 60, array( RIFLES ) );
	ffl_assert_same( true, FFL_Bridge_Ship_To_Dealer::applies(), 'dealer-only cart' );
	WC()->cart->add( 50, array( APPAREL ) );
	update_option( 'ffl_bridge_split_shipments', 'no' );
	ffl_assert_same( true, FFL_Bridge_Ship_To_Dealer::applies(), 'split off: the whole order ships to the dealer' );
} );

ffl_test( 'Change dealer keeps the customer address on an order that was split at checkout', function () {
	ffl_ab_store( array( 'ffl_bridge_ship_to_dealer' => 'yes', 'ffl_bridge_split_shipments' => 'yes' ) );
	$order        = new WC_Order();
	$order->props = array( 'shipping_address_1' => '500 Oak Ave', 'shipping_city' => 'Austin', 'shipping_state' => 'TX', 'shipping_postcode' => '78701', 'shipping_country' => 'US' );
	$order->meta['_ffl_bridge_split'] = array( 'dealer_items' => array( 'Rifle' ), 'customer_items' => array( 'Shirt' ), 'dealer' => 'Range Dealer' );
	FFL_Bridge_Ship_To_Dealer::apply_to_order( $order, ffl_test_dealer( array( 'address' => '99 Other Rd' ) ), true );
	ffl_assert_same( '500 Oak Ave', $order->props['shipping_address_1'], 'the customer package still ships to the customer' );
	ffl_assert_same( '', $order->get_meta( '_ffl_bridge_ship_to_dealer' ) );

	$single        = new WC_Order();
	$single->props = $order->props;
	FFL_Bridge_Ship_To_Dealer::apply_to_order( $single, ffl_test_dealer( array( 'address' => '99 Other Rd' ) ), true );
	ffl_assert_same( '99 Other Rd', $single->props['shipping_address_1'], 'an order that was not split follows the new dealer' );
} );

ffl_test_finish();
