<?php
// Phase B item 10: mixed-cart split. With the setting on, a cart with items
// that use the dealer step and items that do not becomes two shipping
// packages: dealer items to the selected dealer, the rest to the customer.
// Shipping rates are calculated per package. Off by default.
// Run: php tests/standalone/mixed-cart-split-test.php

require __DIR__ . '/lib/harness.php';

const FIREARMS = 5;
const AMMO     = 9;
const OPTICS   = 12;

$GLOBALS['ffl_update_callbacks'] = array();
function woocommerce_store_api_register_update_callback( $args ) { $GLOBALS['ffl_update_callbacks'][] = $args; }
function wc_get_order( $id ) { return $GLOBALS['ffl_order'] ?? false; }

function ffl_split_store( array $options = array() ): void {
	foreach ( array_merge( array( 'ffl_bridge_categories' => array( FIREARMS ), 'ffl_bridge_ammo_categories' => array( AMMO ), 'ffl_bridge_split_shipments' => 'yes' ), $options ) as $name => $value ) {
		update_option( $name, $value );
	}
}

/** The single package WooCommerce builds for the cart. */
function ffl_cart_package(): array {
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

function ffl_packages(): array {
	return apply_filters( 'woocommerce_cart_shipping_packages', ffl_cart_package() );
}

function ffl_mixed_cart(): array {
	return array( 'gun' => WC()->cart->add( 1, array( FIREARMS ) ), 'scope' => WC()->cart->add( 3, array( OPTICS ), 2 ) );
}

ffl_test( 'packages are untouched for existing stores', function () {
	ffl_split_store( array( 'ffl_bridge_split_shipments' => 'no' ) );
	ffl_mixed_cart();
	ffl_assert_same( ffl_cart_package(), ffl_packages() );
	ffl_assert_same( false, array_key_exists( 'split', FFL_Bridge_Checkout::get_frontend_config() ) );
	ffl_assert_same( 'Shipping', apply_filters( 'woocommerce_shipping_package_name', 'Shipping', 0, ffl_cart_package()[0] ) );
} );

ffl_test( 'a mixed cart becomes a dealer package and a customer package', function () {
	ffl_split_store();
	$keys     = ffl_mixed_cart();
	$packages = ffl_packages();
	ffl_assert_same( 2, count( $packages ) );
	ffl_assert_same( array( $keys['gun'] ), array_keys( $packages[0]['contents'] ), 'dealer package contents' );
	ffl_assert_same( array( $keys['scope'] ), array_keys( $packages[1]['contents'] ), 'customer package contents' );
	ffl_assert_same( 'dealer', $packages[0]['ffl_bridge_package'] );
	ffl_assert_same( 'customer', $packages[1]['ffl_bridge_package'] );
	ffl_assert_same( 10.0, $packages[0]['contents_cost'] );
	ffl_assert_same( 20.0, $packages[1]['contents_cost'] );
	ffl_assert_same( ffl_cart_package()[0]['destination'], $packages[1]['destination'], 'customer package keeps the customer address' );
	ffl_assert_same( ffl_cart_package()[0]['destination'], $packages[0]['destination'], 'dealer package uses the customer address until a dealer is chosen' );
} );

ffl_test( 'the dealer package ships to the selected dealer', function () {
	ffl_split_store();
	ffl_mixed_cart();
	ffl_test_select_dealer( ffl_test_dealer() );
	$packages = ffl_packages();
	ffl_assert_same(
		array( 'country' => 'US', 'state' => 'TX', 'postcode' => '78701', 'city' => 'Austin', 'address' => '10 Main St', 'address_1' => '10 Main St', 'address_2' => '' ),
		$packages[0]['destination']
	);
	ffl_assert_same( '11111111-1111-4111-8111-111111111111', $packages[0]['ffl_bridge_dealer_id'], 'dealer changes the package hash' );
	ffl_assert_same( '500 Oak Ave', $packages[1]['destination']['address_1'] );
} );

ffl_test( 'the dealer destination has a filter for the ship-to-dealer address', function () {
	ffl_split_store();
	ffl_mixed_cart();
	ffl_test_select_dealer( ffl_test_dealer() );
	add_filter( 'ffl_bridge_dealer_package_destination', static fn ( array $destination ) => array_merge( $destination, array( 'address_2' => 'Attn: FFL transfers' ) ) );
	ffl_assert_same( 'Attn: FFL transfers', ffl_packages()[0]['destination']['address_2'] );
} );

ffl_test( 'carts with only one kind of item keep one package', function () {
	ffl_split_store();
	WC()->cart->add( 1, array( FIREARMS ) );
	ffl_assert_same( ffl_cart_package(), ffl_packages(), 'dealer items only' );
	WC()->cart->items = array();
	WC()->cart->add( 3, array( OPTICS ) );
	ffl_assert_same( ffl_cart_package(), ffl_packages(), 'customer items only' );
} );

ffl_test( 'ammunition routed to a dealer joins the dealer package', function () {
	ffl_split_store( array( 'ffl_bridge_ammo_ffl_states' => array( 'NY' ) ) );
	$ammo   = WC()->cart->add( 2, array( AMMO ) );
	$scope  = WC()->cart->add( 3, array( OPTICS ) );
	$cart   = ffl_cart_package();
	ffl_assert_same( 1, count( apply_filters( 'woocommerce_cart_shipping_packages', $cart ) ), 'TX: nothing goes to a dealer' );
	$cart[0]['destination']['state'] = 'NY';
	$packages = apply_filters( 'woocommerce_cart_shipping_packages', $cart );
	ffl_assert_same( array( $ammo ), array_keys( $packages[0]['contents'] ) );
	ffl_assert_same( array( $scope ), array_keys( $packages[1]['contents'] ) );
} );

ffl_test( 'each package has a name the shopper can follow', function () {
	ffl_split_store();
	ffl_mixed_cart();
	$packages = ffl_packages();
	ffl_assert_same( 'Ships to your transfer dealer', apply_filters( 'woocommerce_shipping_package_name', 'Shipping', 0, $packages[0] ) );
	ffl_assert_same( 'Ships to you', apply_filters( 'woocommerce_shipping_package_name', 'Shipping 2', 1, $packages[1] ) );
} );

ffl_test( 'checkout shows one line explaining the split', function () {
	ffl_split_store();
	ffl_mixed_cart();
	$split = FFL_Bridge_Checkout::get_frontend_config()['split'] ?? null;
	ffl_assert_same( FFL_Bridge_Split::shopper_line(), $split['notice'] ?? null );
	ffl_assert_contains( 'two shipments', FFL_Bridge_Split::shopper_line() );
	ob_start();
	FFL_Bridge_Checkout::render_classic_selector();
	ffl_assert_contains( 'ffl-bridge-split-notice', (string) ob_get_clean() );
	WC()->cart->items = array();
	WC()->cart->add( 1, array( FIREARMS ) );
	ffl_assert_same( false, array_key_exists( 'split', FFL_Bridge_Checkout::get_frontend_config() ), 'not mixed' );
} );

ffl_test( 'the order records where each shipment goes', function () {
	ffl_split_store();
	ffl_mixed_cart();
	ffl_test_select_dealer( ffl_test_dealer() );
	$packages = ffl_packages();
	$order    = new WC_Order();
	$dealer   = new WC_Order_Item_Shipping();
	$customer = new WC_Order_Item_Shipping();
	do_action( 'woocommerce_checkout_create_order_shipping_item', $dealer, 0, $packages[0], $order );
	do_action( 'woocommerce_checkout_create_order_shipping_item', $customer, 1, $packages[1], $order );
	ffl_assert_same( 'Transfer dealer: Range Dealer, 10 Main St, Austin, TX 78701', $dealer->meta['Ships to'] ?? null );
	ffl_assert_same( 'Customer shipping address', $customer->meta['Ships to'] ?? null );
	ffl_assert_same( 'dealer', $dealer->meta['_ffl_bridge_package'] ?? null );
	$split = $order->meta['_ffl_bridge_split'] ?? null;
	ffl_assert_same( array( 'Product 1' ), $split['dealer_items'] ?? null );
	ffl_assert_same( array( 'Product 3' ), $split['customer_items'] ?? null );
	ffl_assert_same( 'Range Dealer, 10 Main St, Austin, TX 78701', $split['dealer'] ?? null );
} );

ffl_test( 'the order screen and the shopper see the split', function () {
	$order                            = new WC_Order();
	$order->meta['_ffl_bridge_split'] = array( 'dealer_items' => array( 'Rifle' ), 'customer_items' => array( 'Scope', 'Case' ), 'dealer' => 'Range Dealer, 10 Main St, Austin, TX 78701' );
	ob_start();
	FFL_Bridge_Split::display_admin_order( $order );
	$admin = (string) ob_get_clean();
	ffl_assert_contains( 'Split shipment', $admin );
	ffl_assert_contains( 'Rifle', $admin );
	ffl_assert_contains( 'Range Dealer, 10 Main St', $admin );
	ffl_assert_contains( 'Scope, Case', $admin );
	$GLOBALS['ffl_order'] = $order;
	ob_start();
	FFL_Bridge_Split::display_thankyou( 101 );
	ffl_assert_contains( FFL_Bridge_Split::shopper_line(), (string) ob_get_clean() );
	ob_start();
	FFL_Bridge_Split::display_admin_order( new WC_Order() );
	ffl_assert_same( '', (string) ob_get_clean(), 'nothing for an order without a split' );
} );

ffl_test( 'block checkout can refresh shipping rates after a dealer is chosen', function () {
	FFL_Bridge_Split::register_update_callback();
	ffl_assert_same( 'ffl-bridge', $GLOBALS['ffl_update_callbacks'][0]['namespace'] ?? null );
	ffl_assert_true( is_callable( $GLOBALS['ffl_update_callbacks'][0]['callback'] ?? null ), 'callback' );
} );

ffl_test_finish();
