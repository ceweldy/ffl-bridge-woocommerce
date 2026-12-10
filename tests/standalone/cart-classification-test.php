<?php
// Which carts use the dealer step (FFL_Bridge_Checkout::cart_requires_ffl).
// Characterizes 1.2.1 behavior so the Phase B rule and split work cannot
// change it for stores that do not turn the new settings on.
// Run: php tests/standalone/cart-classification-test.php

require __DIR__ . '/lib/harness.php';

ffl_test( 'an empty cart never needs a dealer', function () {
	ffl_assert_same( false, FFL_Bridge_Checkout::cart_requires_ffl() );
} );

ffl_test( 'with no categories chosen every product needs a dealer', function () {
	WC()->cart->add( 7, array( 3 ) );
	ffl_assert_same( true, FFL_Bridge_Checkout::cart_requires_ffl() );
} );

ffl_test( 'with categories chosen only matching products need a dealer', function () {
	update_option( 'ffl_bridge_categories', array( 5 ) );
	WC()->cart->add( 7, array( 3 ) );
	ffl_assert_same( false, FFL_Bridge_Checkout::cart_requires_ffl(), 'non-FFL product' );
	WC()->cart->add( 8, array( 5 ) );
	ffl_assert_same( true, FFL_Bridge_Checkout::cart_requires_ffl(), 'mixed cart' );
} );

ffl_test( 'a selection is required by default and optional when turned off', function () {
	WC()->cart->add( 7 );
	ffl_assert_same( true, FFL_Bridge_Checkout::selection_is_required() );
	update_option( 'ffl_bridge_required', 'no' );
	ffl_assert_same( false, FFL_Bridge_Checkout::selection_is_required() );
} );

ffl_test( 'the default frontend config is unchanged for existing stores', function () {
	WC()->cart->add( 7 );
	$config = FFL_Bridge_Checkout::get_frontend_config();
	ffl_assert_same( true, $config['enabled'] );
	ffl_assert_same( true, $config['required'] );
	ffl_assert_same( false, array_key_exists( 'map', $config ), 'no map config' );
	ffl_assert_same( false, array_key_exists( 'split', $config ), 'no split config' );
	ffl_assert_same( false, array_key_exists( 'ammoRouting', $config ), 'no ammo routing config' );
} );

ffl_test_finish();
