<?php
// Phase B item 11: store-configured state rules. A store can block firearms,
// ammunition, all products, or one category by destination state with its
// own message, and can list states where ammunition must go to a dealer.
// Nothing is configured by default and the plugin ships no state lists.
// Validation is server-side for classic checkout and the Store API.
// Run: php tests/standalone/state-rules-test.php

require __DIR__ . '/lib/harness.php';

const FIREARMS = 5;
const AMMO     = 9;
const OPTICS   = 12;

/** A store with firearm and ammo categories configured. */
function ffl_rules_store( array $options = array() ): void {
	foreach ( array_merge( array( 'ffl_bridge_categories' => array( FIREARMS ), 'ffl_bridge_ammo_categories' => array( AMMO ) ), $options ) as $name => $value ) {
		update_option( $name, $value );
	}
}

function ffl_rule( string $applies_to, array $states, string $message = '', int $category = 0 ): array {
	return array( 'applies_to' => $applies_to, 'states' => $states, 'message' => $message, 'category' => $category );
}

/** Posted data for a shopper shipping to a state (billing address only). */
function ffl_ship_to( string $state, string $country = 'US' ): array {
	return ffl_test_posted( array( 'billing_state' => $state, 'billing_country' => $country ) );
}

ffl_test( 'nothing is blocked and nothing changes without rules', function () {
	ffl_rules_store();
	WC()->cart->add( 1, array( FIREARMS ) );
	WC()->cart->add( 2, array( AMMO ) );
	ffl_assert_same( array(), ffl_test_classic_errors( ffl_ship_to( 'CA' ) ) );
	ffl_assert_same( false, array_key_exists( 'ammoRouting', FFL_Bridge_Checkout::get_frontend_config() ) );
	ffl_assert_same( array(), FFL_Bridge_Rules::get_rules() );
	ffl_assert_same( array(), FFL_Bridge_Rules::get_ammo_dealer_states() );
} );

ffl_test( 'activation stores no state rules or state lists', function () {
	ffl_bridge_activate();
	foreach ( array( 'ffl_bridge_state_rules', 'ffl_bridge_ammo_ffl_states', 'ffl_bridge_ammo_categories' ) as $option ) {
		ffl_assert_same( false, ! empty( get_option( $option, array() ) ), $option );
	}
} );

ffl_test( 'state lists keep only valid, unique USPS codes', function () {
	ffl_assert_same( array( 'CA', 'NY', 'TX', 'DC', 'PR' ), FFL_Bridge_Rules::sanitize_states( "ca, NY;xx tx\nDC pr ny" ) );
	ffl_assert_same( array(), FFL_Bridge_Rules::sanitize_states( null ) );
	ffl_assert_same( array( 'NJ' ), FFL_Bridge_Rules::sanitize_states( array( 'nj', 'ZZ' ) ) );
} );

ffl_test( 'rules are cleaned on save and incomplete rows are dropped', function () {
	$saved = FFL_Bridge_Rules::sanitize_rules(
		array(
			array( 'applies_to' => 'firearms', 'states' => 'ca, ny', 'message' => " <b>No firearms to %s.</b> \n" ),
			array( 'applies_to' => 'ammo', 'states' => '' ),
			array( 'applies_to' => 'rockets', 'states' => 'TX' ),
			array( 'applies_to' => 'category', 'states' => 'TX', 'category' => '0' ),
			array( 'applies_to' => 'category', 'states' => 'TX', 'category' => (string) OPTICS ),
			'not a rule',
		)
	);
	ffl_assert_same(
		array(
			array( 'applies_to' => 'firearms', 'states' => array( 'CA', 'NY' ), 'message' => 'No firearms to %s.', 'category' => 0 ),
			array( 'applies_to' => 'category', 'states' => array( 'TX' ), 'message' => '', 'category' => OPTICS ),
		),
		$saved
	);
	ffl_assert_same(
		array( array( 'applies_to' => 'category', 'states' => array( 'NJ' ), 'message' => '', 'category' => OPTICS ) ),
		FFL_Bridge_Rules::sanitize_rules( array( array( 'applies_to' => 'category:' . OPTICS, 'states' => 'nj' ) ) ),
		'settings form category value'
	);
	$many = array_fill( 0, 30, array( 'applies_to' => 'all', 'states' => 'TX' ) );
	ffl_assert_same( FFL_Bridge_Rules::MAX_RULES, count( FFL_Bridge_Rules::sanitize_rules( $many ) ) );
} );

ffl_test( 'a firearms rule blocks firearms to a listed state with the store message', function () {
	ffl_rules_store( array( 'ffl_bridge_state_rules' => array( ffl_rule( 'firearms', array( 'CA' ), 'We do not ship firearms to %s.' ) ) ) );
	WC()->cart->add( 1, array( FIREARMS ) );
	ffl_assert_same( array( 'We do not ship firearms to CA.' ), ffl_test_classic_errors( ffl_ship_to( 'CA' ) ) );
	ffl_assert_same( array(), ffl_test_classic_errors( ffl_ship_to( 'TX' ) ), 'other state' );
} );

ffl_test( 'a firearms rule does not block a cart without firearms', function () {
	ffl_rules_store( array( 'ffl_bridge_state_rules' => array( ffl_rule( 'firearms', array( 'CA' ) ) ) ) );
	WC()->cart->add( 3, array( OPTICS ) );
	WC()->cart->add( 2, array( AMMO ) );
	ffl_assert_same( array(), ffl_test_classic_errors( ffl_ship_to( 'CA' ) ) );
} );

ffl_test( 'an ammunition rule blocks only ammunition', function () {
	ffl_rules_store( array( 'ffl_bridge_state_rules' => array( ffl_rule( 'ammo', array( 'CA' ) ) ) ) );
	WC()->cart->add( 1, array( FIREARMS ) );
	ffl_assert_same( array(), ffl_test_classic_errors( ffl_ship_to( 'CA' ) ), 'firearm only' );
	WC()->cart->add( 2, array( AMMO ) );
	$errors = ffl_test_classic_errors( ffl_ship_to( 'CA' ) );
	ffl_assert_same( 1, count( $errors ) );
	ffl_assert_contains( 'CA', $errors[0], 'default message names the state' );
	ffl_assert_contains( 'Product 2', $errors[0], 'default message names the item' );
} );

ffl_test( 'an all-products rule and a category rule match what they say', function () {
	ffl_rules_store( array( 'ffl_bridge_state_rules' => array( ffl_rule( 'all', array( 'HI' ), 'No orders to Hawaii.' ), ffl_rule( 'category', array( 'NJ' ), 'No optics to NJ.', OPTICS ) ) ) );
	WC()->cart->add( 3, array( OPTICS ) );
	ffl_assert_same( array( 'No orders to Hawaii.' ), ffl_test_classic_errors( ffl_ship_to( 'HI' ) ) );
	ffl_assert_same( array( 'No optics to NJ.' ), ffl_test_classic_errors( ffl_ship_to( 'NJ' ) ) );
	ffl_assert_same( array(), ffl_test_classic_errors( ffl_ship_to( 'TX' ) ) );
} );

ffl_test( 'the shipping address is the destination when it differs from billing', function () {
	ffl_rules_store( array( 'ffl_bridge_state_rules' => array( ffl_rule( 'all', array( 'CA' ), 'Blocked.' ) ) ) );
	WC()->cart->add( 3, array( OPTICS ) );
	$posted = ffl_test_posted( array( 'billing_state' => 'CA', 'ship_to_different_address' => true, 'shipping_state' => 'NV', 'shipping_country' => 'US', 'shipping_address_1' => '1 Elm', 'shipping_city' => 'Reno', 'shipping_postcode' => '89501' ) );
	ffl_assert_same( array(), ffl_test_classic_errors( $posted ), 'ships to NV' );
	$posted['shipping_state'] = 'CA';
	$posted['billing_state']  = 'NV';
	ffl_assert_same( array( 'Blocked.' ), ffl_test_classic_errors( $posted ), 'ships to CA' );
} );

ffl_test( 'rules apply only to United States addresses', function () {
	ffl_rules_store( array( 'ffl_bridge_state_rules' => array( ffl_rule( 'all', array( 'CA' ), 'Blocked.' ) ) ) );
	WC()->cart->add( 3 );
	ffl_assert_same( array(), ffl_test_classic_errors( ffl_ship_to( 'CA', 'CA' ) ) );
} );

ffl_test( 'a firearms rule also checks the selected dealer state', function () {
	ffl_rules_store( array( 'ffl_bridge_state_rules' => array( ffl_rule( 'firearms', array( 'CA' ), 'No firearms to %s.' ) ) ) );
	WC()->cart->add( 1, array( FIREARMS ) );
	ffl_test_select_dealer( ffl_test_dealer( array( 'state' => 'CA' ) ) );
	ffl_assert_same( array( 'No firearms to CA.' ), ffl_test_classic_errors( ffl_ship_to( 'NV' ) ) );
} );

ffl_test( 'Store API checkout is rejected for a blocked state', function () {
	ffl_rules_store( array( 'ffl_bridge_state_rules' => array( ffl_rule( 'firearms', array( 'CA' ), 'No firearms to %s.' ) ) ) );
	$blocked = ffl_test_store_order( array( 'shipping_address_1' => '1 Elm', 'shipping_state' => 'CA', 'shipping_country' => 'US', 'billing_state' => 'TX', 'billing_country' => 'US' ), array( 1 => array( FIREARMS ) ) );
	ffl_assert_same( 'No firearms to CA.', ffl_run_hook_catching( 'woocommerce_store_api_checkout_update_order_from_request', $blocked, null ) );
	$allowed = ffl_test_store_order( array( 'billing_state' => 'CA', 'billing_country' => 'US' ), array( 3 => array( OPTICS ) ) );
	ffl_assert_same( '', ffl_run_hook_catching( 'woocommerce_store_api_checkout_update_order_from_request', $allowed, null ), 'no firearms' );
	$billing_only = ffl_test_store_order( array( 'billing_state' => 'CA', 'billing_country' => 'US' ), array( 1 => array( FIREARMS ) ) );
	ffl_assert_same( 'No firearms to CA.', ffl_run_hook_catching( 'woocommerce_store_api_checkout_update_order_from_request', $billing_only, null ), 'billing address used when no shipping address' );
} );

ffl_test( 'ammunition to a listed state goes through the dealer step', function () {
	ffl_rules_store( array( 'ffl_bridge_ammo_ffl_states' => array( 'NY' ) ) );
	WC()->cart->add( 2, array( AMMO ) );
	WC()->customer->props = array( 'shipping_state' => 'TX', 'shipping_country' => 'US' );
	ffl_assert_same( false, FFL_Bridge_Checkout::cart_requires_ffl(), 'TX' );
	WC()->customer->props = array( 'shipping_state' => 'NY', 'shipping_country' => 'US' );
	ffl_assert_same( true, FFL_Bridge_Checkout::cart_requires_ffl(), 'NY' );
	ffl_assert_same( true, FFL_Bridge_Checkout::selection_is_required(), 'required like any dealer order' );
	WC()->customer->props = array( 'billing_state' => 'NY', 'billing_country' => 'US' );
	ffl_assert_same( true, FFL_Bridge_Checkout::cart_requires_ffl(), 'billing state when no shipping state' );
} );

ffl_test( 'ammunition routing sends its states to both checkouts', function () {
	ffl_rules_store( array( 'ffl_bridge_ammo_ffl_states' => array( 'NY', 'CT' ) ) );
	WC()->cart->add( 2, array( AMMO ) );
	$routing = FFL_Bridge_Checkout::get_frontend_config()['ammoRouting'] ?? null;
	ffl_assert_same( array( 'states' => array( 'NY', 'CT' ), 'required' => true ), $routing );
	WC()->cart->items = array();
	WC()->cart->add( 3, array( OPTICS ) );
	ffl_assert_same( false, array_key_exists( 'ammoRouting', FFL_Bridge_Checkout::get_frontend_config() ), 'no ammunition in cart' );
} );

ffl_test( 'ammunition to a listed state cannot be ordered without a dealer', function () {
	ffl_rules_store( array( 'ffl_bridge_ammo_ffl_states' => array( 'NY' ) ) );
	WC()->cart->add( 2, array( AMMO ) );
	ffl_test_classic_errors( ffl_ship_to( 'NY' ) );
	$message = '';
	try {
		FFL_Bridge_Checkout::save_classic_order( new WC_Order() );
	} catch ( Exception $e ) {
		$message = $e->getMessage();
	}
	ffl_assert_contains( 'Select and verify a transfer dealer', $message );
	ffl_test_classic_errors( ffl_ship_to( 'TX' ) );
	FFL_Bridge_Checkout::save_classic_order( new WC_Order() );
} );

ffl_test( 'classic checkout renders the dealer step hidden until ammunition routing applies', function () {
	ffl_rules_store( array( 'ffl_bridge_ammo_ffl_states' => array( 'NY' ) ) );
	WC()->cart->add( 2, array( AMMO ) );
	WC()->customer->props = array( 'shipping_state' => 'TX', 'shipping_country' => 'US' );
	ob_start();
	FFL_Bridge_Checkout::render_classic_selector();
	$html = (string) ob_get_clean();
	// Only the dealer section's own hidden attribute counts; 1.3.0 also
	// renders a hidden pickup-state marker inside it.
	ffl_assert_contains( 'data-ffl-bridge-routing="ammo" hidden>', $html );
	WC()->customer->props = array( 'shipping_state' => 'NY', 'shipping_country' => 'US' );
	ob_start();
	FFL_Bridge_Checkout::render_classic_selector();
	$html = (string) ob_get_clean();
	ffl_assert_contains( 'data-ffl-bridge-routing="ammo">', $html );
	ffl_assert_same( false, str_contains( $html, 'data-ffl-bridge-routing="ammo" hidden' ), 'shown for NY' );
	FFL_Bridge_Checkout::enqueue_scripts();
	ffl_assert_same( true, $GLOBALS['ffl_t']['scripts']['ffl-bridge-checkout']['enqueued'] ?? false, 'script loaded for the ammo cart' );
} );

ffl_test( 'the rule message has a plain default and no legal wording', function () {
	$message = FFL_Bridge_Rules::default_message();
	ffl_assert_same( false, (bool) preg_match( '/\b(law|legal|illegal|prohibited by)\b/i', $message ), 'no legal claims' );
	ffl_assert_contains( '%s', $message );
} );

ffl_test_finish();
