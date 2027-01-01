<?php

declare(strict_types=1);

final class HiddenStreetTest extends FFL_Bridge_TestCase {
	use FFL_Bridge_Dealer_Fixtures;

	private const LABEL = 'Opelika, AL 36804, by appointment';
	private const STREET = '123 Private Lane';
	private const HIDDEN = array(
		'streetHidden'   => true,
		'address'        => self::LABEL,
		'city'           => 'Opelika',
		'state'          => 'AL',
		'zip'            => '36804',
		'premisesStreet' => self::STREET,
	);

	protected function setUp(): void {
		parent::setUp();
		$this->fresh_request();
		$GLOBALS['ffl_bridge_test_options']['ffl_bridge_required']       = 'yes';
		$GLOBALS['ffl_bridge_test_options']['ffl_bridge_ship_to_dealer'] = 'yes';
	}

	private function queue_release( array $overrides = array() ): void {
		$data = $overrides + array(
			'address'      => self::STREET,
			'city'         => 'Auburn',
			'state'        => 'al',
			'zip'          => '36830-1234',
			'streetHidden' => true,
		);
		$GLOBALS['ffl_bridge_test_http_responses'][] = $this->http_json( 200, array( 'success' => true, 'data' => $data ) );
	}

	private function select_hidden(): void {
		$this->select_in_session( FFL_Bridge_API_Client::normalize_dealer( $this->raw_dealer( self::HIDDEN ) ) );
		$this->queue_dealer_lookup( self::HIDDEN );
	}

	public function test_search_declares_shipping_address_release(): void {
		$this->queue_search( array( $this->raw_dealer( self::HIDDEN ) ) );
		FFL_Bridge_API_Client::search_with_meta( '36804', 25 );

		$request = $GLOBALS['ffl_bridge_test_http'][0];
		$this->assertSame( 'GET', $request['method'] );
		$this->assertStringStartsWith( FFL_Bridge_API_Client::get_api_base_url() . '/search?', $request['url'] );
		$this->assertSame( 'shipping-address-release', $request['args']['headers']['X-FFL-Bridge-Capabilities'] ?? null );
	}

	public function test_dealer_detail_declares_shipping_address_release(): void {
		$this->queue_dealer_lookup( self::HIDDEN );
		FFL_Bridge_API_Client::get_dealer( self::FIX_DEALER_ID );

		$request = $GLOBALS['ffl_bridge_test_http'][0];
		$this->assertSame( 'GET', $request['method'] );
		$this->assertSame( FFL_Bridge_API_Client::get_api_base_url() . '/ffls/' . self::FIX_DEALER_ID, $request['url'] );
		$this->assertSame( 'shipping-address-release', $request['args']['headers']['X-FFL-Bridge-Capabilities'] ?? null );
	}

	public function test_cache_ignores_pre_privacy_results_and_only_caches_the_label(): void {
		$scope = hash_hmac( 'sha256', self::FIX_KEY, wp_salt( 'auth' ) );
		$hash  = hash( 'sha256', $scope . '|36804|25|20|t' );
		set_transient( 'ffl_bridge_search_v3_' . $hash, array( 'dealers' => array( array( 'address' => self::STREET ) ) ), 300 );
		$this->queue_search( array( $this->raw_dealer( self::HIDDEN ) ) );
		$result = FFL_Bridge_API_Client::search_with_meta( '36804', 25 );

		$this->assertSame( self::LABEL, $result['dealers'][0]['address'] );
		$this->assertTrue( $result['dealers'][0]['street_hidden'] );
		$this->assertSame( $result, get_transient( 'ffl_bridge_s2_' . $hash ) );
		$this->assertStringNotContainsString( self::STREET, json_encode( $result ) );
		$this->assertFalse( FFL_Bridge_API_Client::normalize_dealer( $this->raw_dealer() )['street_hidden'] );
	}

	public function test_search_selection_and_checkout_use_only_the_label(): void {
		$this->queue_search( array( $this->raw_dealer( self::HIDDEN ) ) );
		$search = $this->ajax( array( FFL_Bridge_Checkout::class, 'ajax_search' ), array( 'zip' => '36804', 'radius' => '25' ) );
		$this->assertTrue( $search->success );
		$result = $search->data['dealers'][0];
		$this->queue_dealer_lookup( self::HIDDEN );
		$selection = $this->ajax( array( FFL_Bridge_Checkout::class, 'ajax_select' ), array( 'selection' => $result['selectionToken'] ) );
		$this->assertTrue( $selection->success );
		$browser_data = json_encode( array( $search->data, $selection->data, FFL_Bridge_Checkout::get_frontend_config() ) );
		$this->assertStringNotContainsString( 'X-FFL-Bridge-Capabilities', $browser_data );
		$this->assertStringNotContainsString( 'shipping-address-release', $browser_data );
		$this->assertSame( self::LABEL, WC()->customer->shipping['address_1'] );
		$this->assertSame( self::LABEL, $selection->data['shipTo']['address_1'] );

		WC()->customer->shipping = array();
		FFL_Bridge_Ship_To_Dealer::store_api_update_customer( WC()->customer );
		$packages = FFL_Bridge_Ship_To_Dealer::filter_packages( array( array() ) );
		$posted   = FFL_Bridge_Ship_To_Dealer::filter_posted_data( array( 'billing_first_name' => 'Pat', 'billing_last_name' => 'Shopper' ) );
		$this->assertTrue( $posted['ship_to_different_address'] );
		$this->assertSame( 'Pat', $posted['shipping_first_name'] );
		$this->assertSame( self::LABEL, $packages[0]['destination']['address'] );
		foreach ( array( 'address_1' => self::LABEL, 'city' => 'Opelika', 'state' => 'AL', 'postcode' => '36804', 'country' => 'US' ) as $key => $value ) {
			$this->assertSame( $value, WC()->customer->shipping[ $key ] );
			$this->assertSame( $value, $packages[0]['destination'][ $key ] );
			$this->assertSame( $value, $posted[ 'shipping_' . $key ] );
		}
		$stored = FFL_Bridge_Checkout::get_current_selection();
		$this->assertTrue( $stored['dealer']['street_hidden'] );
		$this->assertTrue( $result['streetHidden'] );
		$this->assertTrue( $selection->data['dealer']['streetHidden'] );
		$this->assertStringNotContainsString( self::STREET, json_encode( array( $search->data, $selection->data, $stored, WC()->customer->shipping, FFL_Bridge_Checkout::get_frontend_config(), $GLOBALS['ffl_bridge_test_transients'] ) ) );
		$this->assertCount( 2, $GLOBALS['ffl_bridge_test_http'] );
	}

	public function test_format_only_skips_a_complete_hidden_locality(): void {
		$dealer = array( 'address' => self::LABEL, 'city' => 'OPELIKA', 'state' => 'al', 'zip' => '36804-0001', 'street_hidden' => true );
		$this->assertSame( self::LABEL, FFL_Bridge_Order::format_address( $dealer ) );
		$dealer['address'] = 'By appointment';
		$this->assertSame( 'By appointment, OPELIKA, al 36804-0001', FFL_Bridge_Order::format_address( $dealer ) );
		$dealer['address'] = 'Opelika 36804, call first';
		$this->assertSame( 'Opelika 36804, call first, OPELIKA, al 36804-0001', FFL_Bridge_Order::format_address( $dealer ) );
		$dealer['street_hidden'] = false;
		$dealer['address'] = self::LABEL;
		$this->assertSame( self::LABEL . ', OPELIKA, al 36804-0001', FFL_Bridge_Order::format_address( $dealer ) );
	}

	public function test_classic_releases_once_after_first_save(): void {
		$this->select_hidden();
		$order = new WC_Order( array(), 0 );
		FFL_Bridge_Checkout::save_classic_order( $order );
		$this->assertSame( self::LABEL, $order->shipping['address_1'] );
		$this->assertCount( 1, $GLOBALS['ffl_bridge_test_http'] );
		$order->ffl_test_set_id( 501 );
		$this->queue_release();
		FFL_Bridge_Checkout::checkout_order_created( $order );
		FFL_Bridge_Checkout::checkout_order_created( $order );
		$this->assert_released( $order );
	}

	public function test_blocks_releases_once_after_processing_even_if_draft_has_an_id(): void {
		$this->select_hidden();
		$order = $this->shopper_order();
		FFL_Bridge_Checkout::save_store_api_order( $order );
		FFL_Bridge_Ship_To_Dealer::store_api_update_order( $order );
		$this->assertSame( self::LABEL, $order->shipping['address_1'] );
		$this->assertCount( 1, $GLOBALS['ffl_bridge_test_http'] );
		$this->queue_release();
		FFL_Bridge_Ship_To_Dealer::store_api_order_processed( $order );
		FFL_Bridge_Ship_To_Dealer::store_api_order_processed( $order );
		$this->assert_released( $order );
	}

	private function assert_released( WC_Order $order ): void {
		$this->assertCount( 2, $GLOBALS['ffl_bridge_test_http'] );
		$request = $GLOBALS['ffl_bridge_test_http'][1];
		$this->assertSame( 'POST', $request['method'] );
		$this->assertSame( FFL_Bridge_API_Client::get_api_base_url() . '/ffls/' . self::FIX_DEALER_ID . '/shipping-address', $request['url'] );
		$this->assertSame( 'Bearer ' . self::FIX_KEY, $request['args']['headers']['Authorization'] );
		$this->assertArrayNotHasKey( 'X-FFL-Bridge-Capabilities', $request['args']['headers'] );
		$this->assertSame( 'application/json', $request['args']['headers']['Content-Type'] );
		$this->assertEquals( array( 'externalOrderId' => 'woocommerce:501', 'platform' => 'woocommerce', 'orderKey' => $order->get_order_key() ), json_decode( $request['args']['body'], true ) );
		$this->assertSame( self::STREET, $order->shipping['address_1'] );
		$this->assertSame( 'Auburn', $order->shipping['city'] );
		$this->assertSame( 'AL', $order->shipping['state'] );
		$this->assertSame( '36830-1234', $order->shipping['postcode'] );
		$this->assertSame( 'US', $order->shipping['country'] );
		$this->assertGreaterThan( 0, $order->saves );
		$this->assertSame( 'yes', $order->get_meta( '_ffl_bridge_shipping_address_released' ) );
		$this->assertSame( 'yes', $order->get_meta( '_ffl_dealer_street_hidden' ) );
		$this->assertSame( self::LABEL, $order->get_meta( '_ffl_dealer_address' ) );
		$this->assertSame( self::LABEL, $order->get_meta( '_ffl_bridge_address' ) );
		$this->assertSame( self::LABEL, FFL_Bridge_Order::format_address( FFL_Bridge_Order::get_ffl_data( $order ) ) );
		$this->assertStringNotContainsString( self::STREET, json_encode( array( $order->all_meta(), $order->notes, FFL_Bridge_Checkout::get_current_selection(), WC()->customer->shipping, $GLOBALS['ffl_bridge_test_transients'] ) ) );
	}

	public function test_failure_retains_label_and_adds_a_private_note_without_response_details(): void {
		$this->select_hidden();
		$order = $this->shopper_order();
		FFL_Bridge_Checkout::save_classic_order( $order );
		$GLOBALS['ffl_bridge_test_http_responses'][] = $this->http_json( 403, array( 'error' => self::STREET ) );
		FFL_Bridge_Checkout::checkout_order_created( $order );
		$this->assertSame( self::LABEL, $order->shipping['address_1'] );
		$this->assertSame( '', $order->get_meta( '_ffl_bridge_shipping_address_released' ) );
		$this->assertStringContainsStringIgnoringCase( 'retrieve', implode( ' ', $order->notes ) );
		$this->assertStringNotContainsString( self::STREET, json_encode( array( $order->notes, $GLOBALS['ffl_bridge_test_logs'] ) ) );
	}

	public function test_staff_change_resets_release_for_the_new_dealer(): void {
		$order = $this->shopper_order();
		$order->update_meta_data( '_ffl_bridge_dealer_id', '223e4567-e89b-12d3-a456-426614174000' );
		$order->update_meta_data( '_ffl_bridge_shipping_address_released', 'yes' );
		$this->queue_release();
		$dealer = FFL_Bridge_API_Client::normalize_dealer( $this->raw_dealer( self::HIDDEN ) );
		FFL_Bridge_Order_Dealer_Change::change( $order, $dealer, 1, 'Staff' );
		FFL_Bridge_Order_Dealer_Change::change( $order, $dealer, 1, 'Staff' );
		$this->assertSame( self::STREET, $order->shipping['address_1'] );
		$this->assertSame( self::LABEL, $order->get_meta( '_ffl_dealer_address' ) );
		$this->assertCount( 1, $GLOBALS['ffl_bridge_test_http'] );
	}

	public function test_disabled_shipping_never_releases(): void {
		$GLOBALS['ffl_bridge_test_options']['ffl_bridge_ship_to_dealer'] = 'no';
		$this->select_hidden();
		$order = $this->shopper_order();
		FFL_Bridge_Checkout::save_classic_order( $order );
		FFL_Bridge_Checkout::checkout_order_created( $order );
		$this->assertCount( 1, $GLOBALS['ffl_bridge_test_http'] );
		$this->assertSame( '9 Home Road', $order->shipping['address_1'] );
		$this->assertSame( self::LABEL, $order->get_meta( '_ffl_dealer_address' ) );
	}

	public function test_release_rejects_bad_context_and_incomplete_or_invalid_addresses(): void {
		$this->assertInstanceOf( WP_Error::class, FFL_Bridge_API_Client::get_order_shipping_address( 'bad-id', 'woocommerce:501' ) );
		$this->assertInstanceOf( WP_Error::class, FFL_Bridge_API_Client::get_order_shipping_address( self::FIX_DEALER_ID, '  ' ) );
		$this->assertEmpty( $GLOBALS['ffl_bridge_test_http'] );
		foreach ( array( array( 'city' => '' ), array( 'address' => true ), array( 'zip' => '1234' ), array( 'state' => '123' ) ) as $invalid ) {
			$this->queue_release( $invalid );
			$this->assertInstanceOf( WP_Error::class, FFL_Bridge_API_Client::get_order_shipping_address( self::FIX_DEALER_ID, 'woocommerce:501' ) );
		}
		$this->queue_release();
		$this->assertTrue( FFL_Bridge_API_Client::get_order_shipping_address( self::FIX_DEALER_ID, 'woocommerce:501' )['street_hidden'] );
		$this->assertEmpty( $GLOBALS['ffl_bridge_test_transients'] );
	}

	public function test_woocommerce_shopper_views_do_not_expose_released_shipping(): void {
		$order = $this->shopper_order();
		$order->shipping['address_1'] = self::STREET;
		$order->update_meta_data( '_ffl_bridge_ship_to_dealer', 'yes' );
		$order->update_meta_data( '_ffl_dealer_street_hidden', 'yes' );
		$order->update_meta_data( '_ffl_dealer_address', self::LABEL );
		$order->update_meta_data( '_ffl_bridge_city', 'Opelika' );
		$order->update_meta_data( '_ffl_bridge_state', 'AL' );
		$order->update_meta_data( '_ffl_bridge_zip', '36804' );
		$GLOBALS['ffl_bridge_test_orders'][501] = $order;
		$display = FFL_Bridge_Order::formatted_shipping_address( $order->shipping, $order );
		$this->assertSame( self::LABEL, $display['address_1'] );
		$this->assertSame( 'Pat', $display['first_name'] );

		$request = new class {
			public function get_route(): string {
				return '/wc/store/v1/checkout';
			}
		};
		$response = new class {
			public array $data;
			public function get_data(): array {
				return $this->data;
			}
			public function set_data( array $data ): void {
				$this->data = $data;
			}
		};
		$response->data = array( 'order_id' => 501, 'shipping_address' => (object) $order->shipping );
		FFL_Bridge_Order::store_api_response( $response, array(), $request );
		$this->assertSame( self::LABEL, $response->data['shipping_address']->address_1 );
		$this->assertSame( '36804', $response->data['shipping_address']->postcode );
		$this->assertSame( self::STREET, $order->shipping['address_1'] );
	}
}
