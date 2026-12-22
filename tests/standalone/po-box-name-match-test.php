<?php
// Phase B item 12: optional PO Box block and optional billing/shipping name
// match on orders with items that use the dealer step. Both are off by
// default and checked on the server for classic checkout and the Store API.
// Run: php tests/standalone/po-box-name-match-test.php

require __DIR__ . '/lib/harness.php';

const FIREARMS = 5;
const AMMO     = 9;
const OPTICS   = 12;

function ffl_store( array $options = array() ): void {
	foreach ( array_merge( array( 'ffl_bridge_categories' => array( FIREARMS ), 'ffl_bridge_ammo_categories' => array( AMMO ) ), $options ) as $name => $value ) {
		update_option( $name, $value );
	}
}

/** Posted data shipping to a separate address. */
function ffl_ship_separately( array $shipping ): array {
	$posted = ffl_test_posted( array( 'ship_to_different_address' => true, 'shipping_first_name' => 'Pat', 'shipping_last_name' => 'Lee', 'shipping_address_1' => '9 Pine Rd', 'shipping_city' => 'Austin', 'shipping_state' => 'TX', 'shipping_postcode' => '78702', 'shipping_country' => 'US' ) );
	foreach ( $shipping as $field => $value ) {
		$posted[ 'shipping_' . $field ] = $value;
	}
	return $posted;
}

function ffl_store_api_message( array $props, array $lines ): string {
	return ffl_run_hook_catching( 'woocommerce_store_api_checkout_update_order_from_request', ffl_test_store_order( $props, $lines ), null );
}

ffl_test( 'both checks are off for existing stores', function () {
	ffl_store();
	WC()->cart->add( 1, array( FIREARMS ) );
	ffl_assert_same( array(), ffl_test_classic_errors( ffl_test_posted( array( 'billing_address_1' => 'PO Box 12' ) ) ), 'PO Box allowed' );
	ffl_assert_same( array(), ffl_test_classic_errors( ffl_ship_separately( array( 'first_name' => 'Sam', 'last_name' => 'Smith' ) ) ), 'different names allowed' );
} );

ffl_test( 'PO Box addresses are recognized without catching street names', function () {
	foreach ( array( 'PO Box 12', 'P.O. Box 12', 'p o box 7', 'POBox 3', 'P.O.B. 44', 'POB 12', 'Post Office Box 9', 'Postal Box 5', 'Box 123', 'box #8', 'PO BX 4', '12 Main St, PO Box 3' ) as $line ) {
		ffl_assert_same( true, FFL_Bridge_Rules::is_po_box( $line ), $line );
	}
	foreach ( array( '123 Boxwood Rd', '100 Post Office Rd', '1 Box Canyon Rd', 'Box Elder Street', '45 Polo Box Ln', 'Apollo Way', 'PMB 210, 5 Oak St', '' ) as $line ) {
		ffl_assert_same( false, FFL_Bridge_Rules::is_po_box( $line ), $line );
	}
} );

ffl_test( 'a PO Box billing or shipping address blocks an FFL order when turned on', function () {
	ffl_store( array( 'ffl_bridge_block_po_box' => 'yes' ) );
	WC()->cart->add( 1, array( FIREARMS ) );
	$errors = ffl_test_classic_errors( ffl_test_posted( array( 'billing_address_1' => 'PO Box 12' ) ) );
	ffl_assert_same( 1, count( $errors ), 'billing PO Box' );
	ffl_assert_contains( 'PO Box', $errors[0] );
	ffl_assert_contains( 'billing address', $errors[0] );
	$errors = ffl_test_classic_errors( ffl_ship_separately( array( 'address_2' => 'P.O. Box 9' ) ) );
	ffl_assert_same( 1, count( $errors ), 'shipping PO Box' );
	ffl_assert_contains( 'shipping address', $errors[0] );
	ffl_assert_same( array(), ffl_test_classic_errors( ffl_test_posted() ), 'street address' );
} );

ffl_test( 'the PO Box block ignores orders without dealer items', function () {
	ffl_store( array( 'ffl_bridge_block_po_box' => 'yes' ) );
	WC()->cart->add( 3, array( OPTICS ) );
	ffl_assert_same( array(), ffl_test_classic_errors( ffl_test_posted( array( 'billing_address_1' => 'PO Box 12' ) ) ) );
} );

ffl_test( 'ammunition routed to a dealer counts as a dealer order', function () {
	ffl_store( array( 'ffl_bridge_block_po_box' => 'yes', 'ffl_bridge_ammo_ffl_states' => array( 'NY' ) ) );
	WC()->cart->add( 2, array( AMMO ) );
	ffl_assert_same( array(), ffl_test_classic_errors( ffl_test_posted( array( 'billing_address_1' => 'PO Box 12' ) ) ), 'TX' );
	ffl_assert_same( 1, count( ffl_test_classic_errors( ffl_test_posted( array( 'billing_address_1' => 'PO Box 12', 'billing_state' => 'NY' ) ) ) ), 'NY' );
} );

ffl_test( 'Store API checkout rejects a PO Box on a dealer order', function () {
	ffl_store( array( 'ffl_bridge_block_po_box' => 'yes' ) );
	$message = ffl_store_api_message( array( 'billing_address_1' => 'PO Box 12', 'billing_state' => 'TX', 'billing_country' => 'US' ), array( 1 => array( FIREARMS ) ) );
	ffl_assert_contains( 'PO Box', $message );
	ffl_assert_same( '', ffl_store_api_message( array( 'billing_address_1' => '1 Main St', 'billing_state' => 'TX', 'billing_country' => 'US' ), array( 1 => array( FIREARMS ) ) ), 'street' );
	ffl_assert_same( '', ffl_store_api_message( array( 'billing_address_1' => 'PO Box 12', 'billing_state' => 'TX', 'billing_country' => 'US' ), array( 3 => array( OPTICS ) ) ), 'no dealer items' );
} );

ffl_test( 'name match requires the shipping name to match the billing name', function () {
	ffl_store( array( 'ffl_bridge_name_match' => 'yes' ) );
	WC()->cart->add( 1, array( FIREARMS ) );
	$errors = ffl_test_classic_errors( ffl_ship_separately( array( 'first_name' => 'Sam', 'last_name' => 'Smith' ) ) );
	ffl_assert_same( 1, count( $errors ) );
	ffl_assert_contains( 'name', $errors[0] );
	ffl_assert_same( array(), ffl_test_classic_errors( ffl_ship_separately( array( 'first_name' => ' PAT ', 'last_name' => 'lee.' ) ) ), 'case, spacing, punctuation' );
	ffl_assert_same( array(), ffl_test_classic_errors( ffl_test_posted() ), 'ships to the billing address' );
} );

ffl_test( 'name match ignores orders without dealer items', function () {
	ffl_store( array( 'ffl_bridge_name_match' => 'yes' ) );
	WC()->cart->add( 3, array( OPTICS ) );
	ffl_assert_same( array(), ffl_test_classic_errors( ffl_ship_separately( array( 'first_name' => 'Sam', 'last_name' => 'Smith' ) ) ) );
} );

ffl_test( 'Store API checkout rejects mismatched names on a dealer order', function () {
	ffl_store( array( 'ffl_bridge_name_match' => 'yes' ) );
	$props = array(
		'billing_first_name'  => 'Pat',
		'billing_last_name'   => 'Lee',
		'billing_state'       => 'TX',
		'billing_country'     => 'US',
		'shipping_first_name' => 'Sam',
		'shipping_last_name'  => 'Smith',
		'shipping_address_1'  => '9 Pine Rd',
		'shipping_state'      => 'TX',
		'shipping_country'    => 'US',
	);
	ffl_assert_contains( 'name', ffl_store_api_message( $props, array( 1 => array( FIREARMS ) ) ) );
	ffl_assert_same( '', ffl_store_api_message( array_merge( $props, array( 'shipping_first_name' => 'pat', 'shipping_last_name' => 'LEE' ) ), array( 1 => array( FIREARMS ) ) ) );
} );

ffl_test( 'both checks report together on one order', function () {
	ffl_store( array( 'ffl_bridge_name_match' => 'yes', 'ffl_bridge_block_po_box' => 'yes' ) );
	WC()->cart->add( 1, array( FIREARMS ) );
	$errors = ffl_test_classic_errors( ffl_ship_separately( array( 'first_name' => 'Sam', 'address_1' => 'PO Box 1' ) ) );
	ffl_assert_same( 2, count( $errors ) );
} );

ffl_test_finish();
