<?php

defined( 'ABSPATH' ) || exit;

final class FFL_Bridge_State_Pricing {
	public const OPTION = 'ffl_bridge_state_pricing';

	private const META = '_ffl_bridge_state_adjustment';

	private const STATES = array(
		'AL' => 'Alabama',
		'AK' => 'Alaska',
		'AZ' => 'Arizona',
		'AR' => 'Arkansas',
		'CA' => 'California',
		'CO' => 'Colorado',
		'CT' => 'Connecticut',
		'DE' => 'Delaware',
		'FL' => 'Florida',
		'GA' => 'Georgia',
		'HI' => 'Hawaii',
		'ID' => 'Idaho',
		'IL' => 'Illinois',
		'IN' => 'Indiana',
		'IA' => 'Iowa',
		'KS' => 'Kansas',
		'KY' => 'Kentucky',
		'LA' => 'Louisiana',
		'ME' => 'Maine',
		'MD' => 'Maryland',
		'MA' => 'Massachusetts',
		'MI' => 'Michigan',
		'MN' => 'Minnesota',
		'MS' => 'Mississippi',
		'MO' => 'Missouri',
		'MT' => 'Montana',
		'NE' => 'Nebraska',
		'NV' => 'Nevada',
		'NH' => 'New Hampshire',
		'NJ' => 'New Jersey',
		'NM' => 'New Mexico',
		'NY' => 'New York',
		'NC' => 'North Carolina',
		'ND' => 'North Dakota',
		'OH' => 'Ohio',
		'OK' => 'Oklahoma',
		'OR' => 'Oregon',
		'PA' => 'Pennsylvania',
		'RI' => 'Rhode Island',
		'SC' => 'South Carolina',
		'SD' => 'South Dakota',
		'TN' => 'Tennessee',
		'TX' => 'Texas',
		'UT' => 'Utah',
		'VT' => 'Vermont',
		'VA' => 'Virginia',
		'WA' => 'Washington',
		'WV' => 'West Virginia',
		'WI' => 'Wisconsin',
		'WY' => 'Wyoming',
	);

	public static function init(): void {
		add_action( 'woocommerce_cart_calculate_fees', array( __CLASS__, 'calculate' ) );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'record' ), 20 );
		add_action( 'woocommerce_store_api_checkout_update_order_meta', array( __CLASS__, 'record' ), 20 );
	}

	public static function enabled(): bool {
		return 'yes' === ( get_option( self::OPTION, array() )['enabled'] ?? 'no' );
	}

	private static function settings(): array {
		return (array) get_option( self::OPTION, array() ) + array(
			'enabled' => 'no',
			'mode'    => 'per_order',
			'default' => '',
			'states'  => array(),
			'label'   => __( 'State adjustment', 'ffl-bridge-for-woocommerce' ),
			'taxable' => 'no',
		);
	}

	private static function cents( string $amount ): int {
		$parts = explode( '.', ltrim( $amount, '+-' ) );
		$value = (int) $parts[0] * 100 + (int) str_pad( $parts[1] ?? '', 2, '0' );
		return str_starts_with( $amount, '-' ) ? -$value : $value;
	}

	private static function decimal( int $cents ): string {
		return sprintf( '%s%d.%02d', $cents < 0 ? '-' : '', intdiv( abs( $cents ), 100 ), abs( $cents ) % 100 );
	}

	public static function sanitize( mixed $input ): array {
		$previous = self::settings();
		$nonce    = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( ! current_user_can( 'manage_woocommerce' ) || ! wp_verify_nonce( $nonce, 'ffl_bridge_settings-options' ) ) {
			return $previous;
		}
		if ( ! is_array( $input ) || ! is_array( $input['states'] ?? array() ) ) {
			return $previous;
		}

		$label = is_string( $input['label'] ?? null ) ? sanitize_text_field( $input['label'] ) : '';
		$label = function_exists( 'mb_substr' ) ? mb_substr( $label, 0, 60 ) : substr( $label, 0, 60 );
		$mode  = $input['mode'] ?? 'per_order';
		$clean = array(
			'enabled' => 'yes' === ( $input['enabled'] ?? '' ) ? 'yes' : 'no',
			'taxable' => 'yes' === ( $input['taxable'] ?? '' ) ? 'yes' : 'no',
			'label'   => '' === $label ? __( 'State adjustment', 'ffl-bridge-for-woocommerce' ) : $label,
			'mode'    => 'per_ffl_item' === $mode ? $mode : 'per_order',
			'default' => '',
			'states'  => array(),
		);

		$amounts = array( 'default' => $input['default'] ?? '' ) + array_intersect_key( $input['states'] ?? array(), self::STATES );
		foreach ( $amounts as $key => $raw ) {
			$value = is_string( $raw ) ? trim( $raw ) : null;
			if ( '' === $value ) {
				continue;
			}
			if ( null === $value || ! preg_match( '/^[+-]?(?:[0-9]{1,4}(?:\.[0-9]{1,2})?|\.[0-9]{1,2})$/D', $value ) ) {
				add_settings_error(
					self::OPTION,
					'ffl_bridge_invalid_price',
					esc_html( ( self::STATES[ $key ] ?? __( 'Default adjustment', 'ffl-bridge-for-woocommerce' ) ) . ' — ' . __( 'Enter an amount from -9999.99 to 9999.99 with up to two decimal places. State pricing was not saved.', 'ffl-bridge-for-woocommerce' ) )
				);
				return $previous;
			}
			$amount = self::decimal( self::cents( $value ) );
			if ( 'default' === $key ) {
				$clean['default'] = $amount;
			} else {
				$clean['states'][ $key ] = $amount;
			}
		}
		return $clean;
	}

	public static function calculate( WC_Cart $cart ): void {
		if ( ! self::enabled() || ! FFL_Bridge_Checkout::cart_requires_ffl() ) {
			return;
		}

		$destination = FFL_Bridge_Rules::customer_destination();
		$dealer      = FFL_Bridge_Checkout::get_current_selection()['dealer'] ?? null;
		if ( ! $dealer && ( FFL_Bridge_Store_Pickup::active() || 'US' !== $destination['country'] ) ) {
			return;
		}
		$state = $dealer ? strtoupper( trim( $dealer['state'] ?? '' ) ) : $destination['state'];
		if ( ! isset( self::STATES[ $state ] ) ) {
			return;
		}

		$config = self::settings();
		$unit   = self::cents( $config['states'][ $state ] ?? $config['default'] );
		if ( 0 === $unit ) {
			return;
		}

		$quantity = 1;
		if ( 'per_ffl_item' === $config['mode'] ) {
			$quantity = 0;
			foreach ( $cart->get_cart() as $item ) {
				if ( FFL_Bridge_Rules::item_uses_dealer( absint( $item['product_id'] ?? 0 ), $destination, absint( $item['variation_id'] ?? 0 ) ) ) {
					$quantity += max( 0, (int) ( $item['quantity'] ?? 0 ) );
				}
			}
		}

		$total = $unit * $quantity;
		if ( $total < 0 ) {
			$total = max( $total, -max( 0, (int) round( $cart->get_cart_contents_total() * 100 ) ) );
		}
		if ( 0 === $total ) {
			return;
		}

		$existing = $cart->get_fees();
		$cart->add_fee( $config['label'], $total / 100, 'yes' === $config['taxable'] );
		$added = array_diff_key( $cart->get_fees(), $existing );
		$fee   = reset( $added );
		if ( ! $fee ) {
			return;
		}

		$fee->ffl_bridge_state_adjustment = array(
			'state'    => $state,
			'unit'     => self::decimal( $unit ),
			'mode'     => $config['mode'],
			'quantity' => $quantity,
			'source'   => isset( $config['states'][ $state ] ) ? 'override' : 'default',
		);
	}

	public static function record( WC_Order $order ): void {
		$fees = WC()->cart ? WC()->cart->get_fees() : array();
		foreach ( $fees as $fee ) {
			if ( isset( $fee->ffl_bridge_state_adjustment ) ) {
				$adjustment           = $fee->ffl_bridge_state_adjustment;
				$adjustment['amount'] = self::decimal( (int) round( ( $fee->total ?? $fee->amount ) * 100 ) );
				$order->update_meta_data( self::META, $adjustment );
				return;
			}
		}
		if ( $order->get_meta( self::META ) ) {
			$order->delete_meta_data( self::META );
		}
	}

	public static function render(): void {
		$config = self::settings();
		$states = self::STATES;
		require __DIR__ . '/state-pricing-fields.php';
	}
}
