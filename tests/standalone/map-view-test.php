<?php
// Phase B item 9: optional map view in the dealer picker. Leaflet ships inside
// the plugin (no CDN), tiles come from OpenStreetMap, and the map is off until
// the store turns it on.
// Run: php tests/standalone/map-view-test.php

require __DIR__ . '/lib/harness.php';

$GLOBALS['ffl_privacy'] = array();
function wp_add_privacy_policy_content( $name, $content ) { $GLOBALS['ffl_privacy'][] = $content; }

const FFL_PLUGIN_URL = 'https://shop.test/wp-content/plugins/ffl-bridge-for-woocommerce/';

ffl_test( 'the map is off for existing and new stores', function () {
	WC()->cart->add( 7 );
	ffl_assert_same( false, FFL_Bridge_Checkout::map_enabled() );
	ffl_assert_same( false, array_key_exists( 'map', FFL_Bridge_Checkout::get_frontend_config() ), 'no map config' );
	FFL_Bridge_Checkout::enqueue_scripts();
	ffl_assert_same( false, isset( $GLOBALS['ffl_t']['scripts']['ffl-bridge-leaflet'] ), 'Leaflet not loaded' );
	ffl_assert_same( array( 'jquery' ), $GLOBALS['ffl_t']['scripts']['ffl-bridge-checkout']['deps'] );
	$public = ffl_call_private( 'FFL_Bridge_Checkout', 'public_dealer', ffl_test_dealer() );
	ffl_assert_same( false, array_key_exists( 'latitude', $public ), 'no coordinates sent to the browser' );
} );

ffl_test( 'turning the map on sends OpenStreetMap tile settings to checkout', function () {
	update_option( 'ffl_bridge_map_view', 'yes' );
	WC()->cart->add( 7 );
	$map = FFL_Bridge_Checkout::get_frontend_config()['map'] ?? null;
	ffl_assert_same( true, $map['enabled'] ?? null, 'enabled' );
	ffl_assert_same( 'https://tile.openstreetmap.org/{z}/{x}/{y}.png', $map['tileUrl'] ?? null, 'tile URL' );
	ffl_assert_contains( 'OpenStreetMap', (string) ( $map['attribution'] ?? '' ), 'attribution' );
	ffl_assert_contains( 'https://www.openstreetmap.org/copyright', (string) ( $map['attribution'] ?? '' ), 'attribution link' );
	ffl_assert_same( 19, $map['maxZoom'] ?? null, 'max zoom' );
	ffl_assert_true( is_string( $map['label'] ?? null ) && '' !== $map['label'], 'accessible label' );
} );

ffl_test( 'classic checkout loads the bundled Leaflet before the dealer picker', function () {
	update_option( 'ffl_bridge_map_view', 'yes' );
	WC()->cart->add( 7 );
	FFL_Bridge_Checkout::enqueue_scripts();
	$scripts = $GLOBALS['ffl_t']['scripts'];
	ffl_assert_same( FFL_PLUGIN_URL . 'assets/vendor/leaflet/leaflet.js', $scripts['ffl-bridge-leaflet']['src'] ?? null );
	ffl_assert_same( FFL_PLUGIN_URL . 'assets/vendor/leaflet/leaflet.css', $GLOBALS['ffl_t']['styles']['ffl-bridge-leaflet']['src'] ?? null );
	ffl_assert_same( array( 'jquery', 'ffl-bridge-leaflet' ), $scripts['ffl-bridge-checkout']['deps'] );
	ffl_assert_same( array( 'ffl-bridge-leaflet' ), $GLOBALS['ffl_t']['styles']['ffl-bridge-checkout']['deps'] );
} );

ffl_test( 'block checkout registers the bundled Leaflet when the map is on', function () {
	if ( ! interface_exists( 'Automattic\WooCommerce\Blocks\Integrations\IntegrationInterface' ) ) {
		eval( 'namespace Automattic\WooCommerce\Blocks\Integrations; interface IntegrationInterface {}' );
	}
	require_once FFL_BRIDGE_TEST_PLUGIN . '/includes/class-ffl-bridge-blocks-integration.php';
	( new FFL_Bridge_Blocks_Integration() )->initialize();
	ffl_assert_same( false, isset( $GLOBALS['ffl_t']['scripts']['ffl-bridge-leaflet'] ), 'off by default' );

	ffl_test_reset( array( 'ffl_bridge_map_view' => 'yes' ) );
	( new FFL_Bridge_Blocks_Integration() )->initialize();
	ffl_assert_same( FFL_PLUGIN_URL . 'assets/vendor/leaflet/leaflet.js', $GLOBALS['ffl_t']['scripts']['ffl-bridge-leaflet']['src'] ?? null );
	ffl_assert_same( array( 'jquery', 'ffl-bridge-leaflet' ), $GLOBALS['ffl_t']['scripts']['ffl-bridge-checkout']['deps'] );
	ffl_assert_same( true, $GLOBALS['ffl_t']['styles']['ffl-bridge-leaflet']['enqueued'] ?? null, 'Leaflet CSS enqueued' );
} );

ffl_test( 'Leaflet and its marker images are bundled in the plugin with its license', function () {
	foreach ( array( 'leaflet.js', 'leaflet.css', 'LICENSE', 'images/marker-icon.png', 'images/marker-icon-2x.png', 'images/marker-shadow.png' ) as $file ) {
		ffl_assert_true( is_file( FFL_BRIDGE_TEST_PLUGIN . '/assets/vendor/leaflet/' . $file ), "assets/vendor/leaflet/{$file} exists" );
	}
	ffl_assert_contains( 'BSD 2-Clause', (string) file_get_contents( FFL_BRIDGE_TEST_PLUGIN . '/assets/vendor/leaflet/LICENSE' ) );
} );

ffl_test( 'no plugin code loads scripts or styles from a CDN', function () {
	$files = array_merge( glob( FFL_BRIDGE_TEST_PLUGIN . '/includes/*.php' ), glob( FFL_BRIDGE_TEST_PLUGIN . '/assets/js/*.js' ), glob( FFL_BRIDGE_TEST_PLUGIN . '/assets/css/*.css' ) );
	foreach ( $files as $file ) {
		$code = (string) file_get_contents( $file );
		ffl_assert_same( 0, preg_match( '#unpkg\.com|cdnjs\.|jsdelivr|cdn\.leafletjs|googleapis#i', $code ), basename( $file ) . ' has no CDN URL' );
	}
} );

ffl_test( 'only a map-enabled store sends dealer coordinates to the browser', function () {
	update_option( 'ffl_bridge_map_view', 'yes' );
	$public = ffl_call_private( 'FFL_Bridge_Checkout', 'public_dealer', ffl_test_dealer() );
	ffl_assert_same( 30.2672, $public['latitude'] ?? null );
	ffl_assert_same( -97.7431, $public['longitude'] ?? null );
	$public = ffl_call_private( 'FFL_Bridge_Checkout', 'public_dealer', ffl_test_dealer( array( 'latitude' => null ) ) );
	ffl_assert_same( false, array_key_exists( 'latitude', $public ), 'dealer without coordinates has none' );
} );

ffl_test( 'dealer coordinates from the API are kept only when they are valid', function () {
	$raw = array(
		'id'            => '11111111-1111-4111-8111-111111111111',
		'licenseNumber' => '1-23-456-78-9A-12345',
		'tradeName'     => 'Range Dealer',
		'address'       => '10 Main St',
		'city'          => 'Austin',
		'state'         => 'TX',
		'zip'           => '78701',
		'latitude'      => 30.2672,
		'longitude'     => '-97.7431',
	);
	$dealer = FFL_Bridge_API_Client::normalize_dealer( $raw );
	ffl_assert_same( 30.2672, $dealer['latitude'] );
	ffl_assert_same( -97.7431, $dealer['longitude'] );
	foreach ( array( array( 91, 10 ), array( 10, -181 ), array( 'north', 10 ), array( null, null ) ) as $pair ) {
		$dealer = FFL_Bridge_API_Client::normalize_dealer( array_merge( $raw, array( 'latitude' => $pair[0], 'longitude' => $pair[1] ) ) );
		ffl_assert_same( array( null, null ), array( $dealer['latitude'], $dealer['longitude'] ), 'invalid pair ' . json_encode( $pair ) );
	}
} );

ffl_test( 'the map setting accepts only yes or no', function () {
	ffl_assert_same( 'yes', FFL_Bridge_Settings::sanitize_yes_no( 'yes' ) );
	ffl_assert_same( 'no', FFL_Bridge_Settings::sanitize_yes_no( 'on' ) );
	ffl_assert_same( 'no', FFL_Bridge_Settings::sanitize_yes_no( null ) );
} );

ffl_test( 'the privacy text and readme disclose OpenStreetMap tiles', function () {
	ffl_bridge_add_privacy_policy_content();
	ffl_assert_contains( 'tile.openstreetmap.org', implode( ' ', $GLOBALS['ffl_privacy'] ), 'privacy policy text' );
	$readme   = (string) file_get_contents( FFL_BRIDGE_TEST_PLUGIN . '/readme.txt' );
	$services = explode( '== Installation ==', explode( '== External services ==', $readme )[1] ?? '' )[0];
	ffl_assert_contains( 'https://tile.openstreetmap.org', $services, 'External services' );
	ffl_assert_contains( 'https://osmfoundation.org/wiki/Terms_of_Use', $services, 'OSM terms link' );
	ffl_assert_contains( 'Leaflet', $readme, 'bundled library credit' );
} );

ffl_test_finish();
