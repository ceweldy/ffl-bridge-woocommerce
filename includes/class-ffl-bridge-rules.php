<?php
/**
 * Store-configured checkout rules: product classification, destination
 * state rules, and ammunition routing to the dealer step.
 *
 * Every rule here is set by the store. The plugin ships no state lists and
 * does not decide what a store may sell or where it may ship.
 *
 * @package FFL_Bridge_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\StoreApi\Exceptions\RouteException;

/**
 * Classifies cart products and validates store rules on the server, for
 * classic checkout and the Store API (Checkout Block).
 */
final class FFL_Bridge_Rules {

	public const RULES_OPTION           = 'ffl_bridge_state_rules';
	public const PO_BOX_OPTION          = 'ffl_bridge_block_po_box';
	public const NAME_MATCH_OPTION      = 'ffl_bridge_name_match';
	public const AMMO_CATEGORIES_OPTION = 'ffl_bridge_ammo_categories';
	public const AMMO_STATES_OPTION     = 'ffl_bridge_ammo_ffl_states';
	public const MAX_RULES              = 10;
	public const APPLIES_TO             = array( 'firearms', 'ammo', 'all', 'category' );

	/**
	 * USPS codes for states, DC, territories, and military addresses. This is
	 * the set of valid codes a store may enter, not a list of restrictions.
	 */
	public const US_CODES = array(
		'AL',
		'AK',
		'AZ',
		'AR',
		'CA',
		'CO',
		'CT',
		'DE',
		'FL',
		'GA',
		'HI',
		'ID',
		'IL',
		'IN',
		'IA',
		'KS',
		'KY',
		'LA',
		'ME',
		'MD',
		'MA',
		'MI',
		'MN',
		'MS',
		'MO',
		'MT',
		'NE',
		'NV',
		'NH',
		'NJ',
		'NM',
		'NY',
		'NC',
		'ND',
		'OH',
		'OK',
		'OR',
		'PA',
		'RI',
		'SC',
		'SD',
		'TN',
		'TX',
		'UT',
		'VT',
		'VA',
		'WA',
		'WV',
		'WI',
		'WY',
		'DC',
		'PR',
		'GU',
		'VI',
		'AS',
		'MP',
		'AA',
		'AE',
		'AP',
	);

	/**
	 * Register server-side validation for both checkouts.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'validate_store_api' ), 10, 2 );
	}

	// ------------------------------------------------------ Classification.

	/**
	 * Whether a product uses the dealer step on its own merits.
	 *
	 * With no categories chosen every product does, as in 1.2.x.
	 *
	 * @param int $product_id Product (parent) ID.
	 * @param int $variation_id Variation ID, or 0.
	 * @return bool
	 */
	public static function product_requires_ffl( int $product_id, int $variation_id = 0 ): bool {
		$categories = self::category_option( 'ffl_bridge_categories' );
		$flags      = class_exists( 'FFL_Bridge_Product_Flags' ) && FFL_Bridge_Product_Flags::any_flagged();
		if ( array() === $categories && ! $flags ) {
			// Nothing configured: every product needs a dealer (fails safe).
			$requires = true;
		} else {
			$requires = ( $flags && FFL_Bridge_Product_Flags::is_flagged( $product_id, $variation_id ) )
				|| ( array() !== $categories && self::in_categories( $product_id, $categories ) );
		}

		/**
		 * Filter whether a product needs a transfer dealer. The default is the
		 * "Requires FFL transfer" flags plus the category setting.
		 *
		 * @param bool $requires Whether the product needs a dealer.
		 * @param int  $product_id Product ID.
		 * @param int  $variation_id Variation ID, or 0.
		 */
		return (bool) apply_filters( 'ffl_bridge_product_requires_ffl', $requires, $product_id, $variation_id );
	}

	/**
	 * Whether a product is in one of the store's ammunition categories.
	 *
	 * @param int $product_id Product (parent) ID.
	 * @return bool
	 */
	public static function is_ammo( int $product_id ): bool {
		$categories = self::category_option( self::AMMO_CATEGORIES_OPTION );
		return array() !== $categories && self::in_categories( $product_id, $categories );
	}

	/**
	 * Whether a product is in any of the given categories.
	 *
	 * @param int            $product_id Product ID.
	 * @param array<int,int> $categories Category IDs.
	 * @return bool
	 */
	public static function in_categories( int $product_id, array $categories ): bool {
		if ( 0 === $product_id ) {
			return false;
		}

		$terms = wp_get_post_terms( $product_id, 'product_cat', array( 'fields' => 'ids' ) );
		if ( is_wp_error( $terms ) ) {
			return false;
		}

		// A selected parent category also covers its child categories, so a
		// product in Firearms > Rifles is covered when Firearms is selected.
		$covered = array();
		foreach ( array_map( 'absint', (array) $terms ) as $term_id ) {
			$covered[] = $term_id;
			foreach ( get_ancestors( $term_id, 'product_cat', 'taxonomy' ) as $ancestor ) {
				$covered[] = absint( $ancestor );
			}
		}

		return array() !== array_intersect( $categories, $covered );
	}

	/**
	 * Whether a product goes through the dealer step for this destination:
	 * it needs a dealer itself, or it is ammunition headed to a listed state.
	 *
	 * @param int                  $product_id Product ID.
	 * @param array<string,string> $destination State and country.
	 * @param int                  $variation_id Variation ID, or 0.
	 * @return bool
	 */
	public static function item_uses_dealer( int $product_id, array $destination, int $variation_id = 0 ): bool {
		return self::product_requires_ffl( $product_id, $variation_id ) || ( self::is_ammo( $product_id ) && self::ammo_routes_to_dealer( $destination ) );
	}

	/**
	 * Whether ammunition to this destination must go to a dealer.
	 *
	 * @param array<string,string> $destination State and country.
	 * @return bool
	 */
	public static function ammo_routes_to_dealer( array $destination ): bool {
		return 'US' === $destination['country'] && in_array( $destination['state'], self::get_ammo_dealer_states(), true );
	}

	/**
	 * Whether this cart has ammunition and the store listed states for it, so
	 * the dealer step may appear when the shopper changes the address.
	 *
	 * @return bool
	 */
	public static function cart_may_route_ammo(): bool {
		if ( array() === self::get_ammo_dealer_states() || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}

		foreach ( WC()->cart->get_cart() as $item ) {
			if ( self::is_ammo( absint( $item['product_id'] ?? 0 ) ) ) {
				return true;
			}
		}

		return false;
	}

	// --------------------------------------------------------- Destination.

	/**
	 * The destination from the WooCommerce customer (shipping, else billing).
	 *
	 * @return array{state: string, country: string}
	 */
	public static function customer_destination(): array {
		$customer = function_exists( 'WC' ) ? WC()->customer : null;
		if ( ! $customer ) {
			return self::destination( '', '' );
		}

		$state = (string) $customer->get_shipping_state();
		return '' !== $state
			? self::destination( $state, (string) $customer->get_shipping_country() )
			: self::destination( (string) $customer->get_billing_state(), (string) $customer->get_billing_country() );
	}

	/**
	 * Normalize a destination.
	 *
	 * @param string $state State code.
	 * @param string $country Country code.
	 * @return array{state: string, country: string}
	 */
	public static function destination( string $state, string $country ): array {
		return array(
			'state'   => strtoupper( trim( $state ) ),
			'country' => strtoupper( trim( $country ) ),
		);
	}

	/**
	 * Address fields from posted classic checkout data. The destination is
	 * the shipping address when the shopper ships elsewhere, else billing.
	 *
	 * @param array<string, mixed> $data Posted checkout data.
	 * @return array<string, string>
	 */
	public static function posted_address( array $data ): array {
		$separate = ! empty( $data['ship_to_different_address'] );
		$read     = static fn ( string $key ): string => is_scalar( $data[ $key ] ?? null ) ? (string) $data[ $key ] : '';
		return self::address_fields( $separate, $read );
	}

	/**
	 * Address fields from a Store API order (shipping, else billing).
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, string>
	 */
	public static function order_address( WC_Order $order ): array {
		$read = static function ( string $key ) use ( $order ): string {
			$getter = 'get_' . $key;
			return (string) $order->$getter();
		};
		return self::address_fields( $order->has_shipping_address(), $read );
	}

	/**
	 * Collect the fields the rules read.
	 *
	 * @param bool     $separate Whether a separate shipping address is used.
	 * @param callable $read Reads one field, for example billing_state.
	 * @return array<string, string>
	 */
	private static function address_fields( bool $separate, callable $read ): array {
		$prefix  = $separate ? 'shipping_' : 'billing_';
		$address = array(
			'state'             => $read( $prefix . 'state' ),
			'country'           => $read( $prefix . 'country' ),
			'separate_shipping' => $separate ? 'yes' : 'no',
		);
		foreach ( array( 'first_name', 'last_name', 'address_1', 'address_2' ) as $field ) {
			$address[ 'billing_' . $field ]  = $read( 'billing_' . $field );
			$address[ 'shipping_' . $field ] = $separate ? $read( 'shipping_' . $field ) : '';
		}
		return $address;
	}

	// ---------------------------------------------------------- Validation.

	/**
	 * Classic checkout: add an error for each rule the order breaks.
	 *
	 * @param mixed $data Posted checkout data (an array).
	 * @param mixed $errors Checkout errors (a WP_Error).
	 * @return void
	 */
	public static function validate_classic( mixed $data, mixed $errors ): void {
		if ( ! is_array( $data ) || ! is_object( $errors ) || ! method_exists( $errors, 'add' ) || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return;
		}

		$items = array();
		foreach ( WC()->cart->get_cart() as $item ) {
			$product = $item['data'] ?? null;
			$items[] = array(
				'product_id'   => absint( $item['product_id'] ?? 0 ),
				'variation_id' => absint( $item['variation_id'] ?? 0 ),
				'name'         => is_object( $product ) && method_exists( $product, 'get_name' ) ? (string) $product->get_name() : '',
			);
		}

		foreach ( self::violations( $items, self::posted_address( $data ) ) as $code => $message ) {
			$errors->add( $code, $message );
		}
	}

	/**
	 * Store API checkout: reject the order when it breaks a rule.
	 *
	 * @param mixed $order Order being placed (a WC_Order).
	 * @param mixed $request Store API request.
	 * @throws Exception When the order breaks a store rule.
	 * @return void
	 */
	public static function validate_store_api( mixed $order, mixed $request = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WooCommerce hook signature.
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = array(
				'product_id'   => absint( $item->get_product_id() ),
				'variation_id' => method_exists( $item, 'get_variation_id' ) ? absint( $item->get_variation_id() ) : 0,
				'name'         => (string) $item->get_name(),
			);
		}

		$violations = self::violations( $items, self::order_address( $order ) );
		if ( array() !== $violations ) {
			self::fail( (string) array_key_first( $violations ), implode( ' ', $violations ) );
		}
	}

	/**
	 * Every store rule the order breaks, keyed by error code.
	 *
	 * @param array<int, array{product_id: int, variation_id?: int, name: string}> $items Order items.
	 * @param array<string, string>                                                $address Destination address.
	 * @return array<string, string>
	 */
	public static function violations( array $items, array $address ): array {
		$violations  = array();
		$destination = self::destination( $address['state'] ?? '', $address['country'] ?? '' );
		$message     = self::state_rule_message( $items, $destination, self::selected_dealer_state() );
		if ( '' !== $message ) {
			$violations['ffl_bridge_state_rule'] = $message;
		}

		$dealer_order = false;
		foreach ( $items as $item ) {
			$dealer_order = $dealer_order || self::item_uses_dealer( $item['product_id'], $destination, $item['variation_id'] ?? 0 );
		}

		if ( $dealer_order && 'yes' === get_option( self::PO_BOX_OPTION, 'no' ) ) {
			if ( self::is_po_box( ( $address['billing_address_1'] ?? '' ) . ' ' . ( $address['billing_address_2'] ?? '' ) ) ) {
				$violations['ffl_bridge_po_box_billing'] = __( 'Orders with items that go to a transfer dealer need a street address, not a PO Box. Update the billing address.', 'ffl-bridge-for-woocommerce' );
			}
			if ( 'yes' === ( $address['separate_shipping'] ?? 'no' ) && ( self::is_po_box( $address['shipping_address_1'] ?? '' ) || self::is_po_box( $address['shipping_address_2'] ?? '' ) ) ) {
				$violations['ffl_bridge_po_box_shipping'] = __( 'Orders with items that go to a transfer dealer need a street address, not a PO Box. Update the shipping address.', 'ffl-bridge-for-woocommerce' );
			}
		}

		if ( $dealer_order && 'yes' === get_option( self::NAME_MATCH_OPTION, 'no' ) && ! self::names_match( $address ) ) {
			$violations['ffl_bridge_name_match'] = __( 'For orders with items that go to a transfer dealer, the name on the shipping address must match the billing name. Update one of the names.', 'ffl-bridge-for-woocommerce' );
		}

		/**
		 * Filter the store-rule violations for an order before checkout fails.
		 *
		 * @param array<string, string> $violations Messages keyed by error code.
		 * @param array                 $items Order items (product_id, name).
		 * @param array                 $address Destination address.
		 */
		$violations = apply_filters( 'ffl_bridge_rule_violations', $violations, $items, $address );
		return is_array( $violations ) ? array_map( 'strval', $violations ) : array();
	}

	/**
	 * The message for the first state rule the order breaks, or ''.
	 *
	 * A rule matches an item when the shopper's destination state is listed,
	 * or, for an item that goes through the dealer step, the selected
	 * dealer's state is listed.
	 *
	 * @param array<int, array{product_id: int, variation_id?: int, name: string}> $items Order items.
	 * @param array{state: string, country: string}                                $destination Shopper destination.
	 * @param string                                                               $dealer_state Selected dealer state, or ''.
	 * @return string
	 */
	public static function state_rule_message( array $items, array $destination, string $dealer_state ): string {
		$rules = self::get_rules();
		if ( array() === $rules || array() === $items ) {
			return '';
		}

		foreach ( $rules as $rule ) {
			$matched = array();
			$state   = '';
			foreach ( $items as $item ) {
				if ( ! self::rule_covers( $rule, $item['product_id'], $item['variation_id'] ?? 0 ) ) {
					continue;
				}

				$states = 'US' === $destination['country'] ? array( $destination['state'] ) : array();
				if ( '' !== $dealer_state && self::item_uses_dealer( $item['product_id'], $destination, $item['variation_id'] ?? 0 ) ) {
					$states[] = $dealer_state;
				}

				$hit = array_values( array_intersect( $states, $rule['states'] ) );
				if ( array() !== $hit ) {
					$matched[] = '' !== $item['name'] ? $item['name'] : '#' . $item['product_id'];
					$state     = '' !== $state ? $state : $hit[0];
				}
			}

			if ( array() !== $matched ) {
				return self::format_message( $rule['message'], $state, $matched );
			}
		}

		return '';
	}

	/**
	 * Whether an address line is a post office box. Street names such as
	 * "Boxwood Rd" or "Post Office Rd" and private mailboxes (PMB) are not.
	 *
	 * @param string $line Address line(s).
	 * @return bool
	 */
	public static function is_po_box( string $line ): bool {
		$pattern = '/\b(?:p\.?\s*o\.?\s*(?:box|bx)\b|post\s+office\s+box\b|postal\s+box\b|p\.?\s*o\.?\s*b\.?\s*#?\s*\d|pob\b)|^\s*box\s*#?\s*\d/i';

		/**
		 * Filter whether an address line is treated as a PO Box.
		 *
		 * @param bool   $is_po_box Detection result.
		 * @param string $line Address line.
		 */
		return (bool) apply_filters( 'ffl_bridge_is_po_box', 1 === preg_match( $pattern, $line ), $line );
	}

	/**
	 * Whether the shipping name matches the billing name, ignoring case,
	 * spacing, and punctuation. True when there is no separate shipping name.
	 *
	 * @param array<string, string> $address Address fields.
	 * @return bool
	 */
	public static function names_match( array $address ): bool {
		$normalize = static function ( string $first, string $last ): string {
			$name = function_exists( 'mb_strtolower' ) ? mb_strtolower( $first . ' ' . $last ) : strtolower( $first . ' ' . $last );
			return trim( (string) preg_replace( '/\s+/', ' ', (string) preg_replace( '/[^\p{L}\p{N}\s]+/u', '', $name ) ) );
		};

		$shipping = $normalize( $address['shipping_first_name'] ?? '', $address['shipping_last_name'] ?? '' );
		if ( 'yes' !== ( $address['separate_shipping'] ?? 'no' ) || '' === $shipping ) {
			return true;
		}

		return $shipping === $normalize( $address['billing_first_name'] ?? '', $address['billing_last_name'] ?? '' );
	}

	/**
	 * Whether a rule applies to a product.
	 *
	 * @param array<string, mixed> $rule Sanitized rule.
	 * @param int                  $product_id Product ID.
	 * @param int                  $variation_id Variation ID, or 0.
	 * @return bool
	 */
	private static function rule_covers( array $rule, int $product_id, int $variation_id = 0 ): bool {
		return match ( $rule['applies_to'] ) {
			'firearms' => self::product_requires_ffl( $product_id, $variation_id ),
			'ammo'     => self::is_ammo( $product_id ),
			'category' => self::in_categories( $product_id, array( (int) $rule['category'] ) ),
			default    => true,
		};
	}

	/**
	 * The plain default shown when a rule has no message of its own.
	 *
	 * @return string Message with %s for the state code.
	 */
	public static function default_message(): string {
		/* translators: %s: two-letter state code. */
		return __( 'This store does not ship some items in your cart to %s. Remove them or use a different shipping address.', 'ffl-bridge-for-woocommerce' );
	}

	/**
	 * Build the shopper message. A store message may use %s for the state.
	 *
	 * @param string             $message Store message, or ''.
	 * @param string             $state Matched state code.
	 * @param array<int, string> $names Matched item names.
	 * @return string
	 */
	private static function format_message( string $message, string $state, array $names ): string {
		if ( '' !== $message ) {
			return str_replace( '%s', $state, $message );
		}

		return str_replace( '%s', $state, self::default_message() ) . ' ' . sprintf(
			/* translators: %s: comma-separated product names. */
			__( 'Items: %s.', 'ffl-bridge-for-woocommerce' ),
			implode( ', ', array_unique( $names ) )
		);
	}

	/**
	 * The selected dealer's state, when a dealer is selected.
	 *
	 * @return string
	 */
	private static function selected_dealer_state(): string {
		$selection = FFL_Bridge_Checkout::get_current_selection();
		$state     = is_array( $selection ) ? ( $selection['dealer']['state'] ?? '' ) : '';
		return is_string( $state ) ? strtoupper( $state ) : '';
	}

	/**
	 * Fail a Store API checkout with a shopper-facing message.
	 *
	 * @param string $code Error code.
	 * @param string $message Message.
	 * @throws RouteException When the Store API is loaded.
	 * @throws Exception Otherwise.
	 * @return never
	 */
	public static function fail( string $code, string $message ): never {
		if ( class_exists( RouteException::class ) ) {
			throw new RouteException( esc_html( $code ), esc_html( $message ), 400 );
		}

		throw new Exception( esc_html( $message ) );
	}

	// ------------------------------------------------------------ Settings.

	/**
	 * Saved state rules.
	 *
	 * @return array<int, array{applies_to: string, states: array<int, string>, message: string, category: int}>
	 */
	public static function get_rules(): array {
		$rules = get_option( self::RULES_OPTION, array() );
		return is_array( $rules ) ? self::sanitize_rules( $rules ) : array();
	}

	/**
	 * States where ammunition must go to a dealer.
	 *
	 * @return array<int, string>
	 */
	public static function get_ammo_dealer_states(): array {
		return self::sanitize_states( get_option( self::AMMO_STATES_OPTION, array() ) );
	}

	/**
	 * Keep valid, unique state codes from text or a list.
	 *
	 * @param mixed $input Comma, space, or line separated codes, or a list.
	 * @return array<int, string>
	 */
	public static function sanitize_states( mixed $input ): array {
		if ( is_string( $input ) ) {
			$input = preg_split( '/[\s,;]+/', $input );
		}
		if ( ! is_array( $input ) ) {
			return array();
		}

		$states = array();
		foreach ( $input as $code ) {
			$code = is_string( $code ) ? strtoupper( trim( $code ) ) : '';
			if ( in_array( $code, self::US_CODES, true ) && ! in_array( $code, $states, true ) ) {
				$states[] = $code;
			}
		}

		return $states;
	}

	/**
	 * Keep complete rules, at most MAX_RULES.
	 *
	 * @param mixed $input Submitted or stored rules.
	 * @return array<int, array{applies_to: string, states: array<int, string>, message: string, category: int}>
	 */
	public static function sanitize_rules( mixed $input ): array {
		if ( ! is_array( $input ) ) {
			return array();
		}

		$rules = array();
		foreach ( $input as $raw ) {
			if ( ! is_array( $raw ) || count( $rules ) >= self::MAX_RULES ) {
				continue;
			}

			$applies_to = is_string( $raw['applies_to'] ?? null ) ? $raw['applies_to'] : '';
			$category   = absint( $raw['category'] ?? 0 );
			// The settings form sends a category rule as "category:<term id>".
			if ( 1 === preg_match( '/\Acategory:(\d+)\z/', $applies_to, $match ) ) {
				$applies_to = 'category';
				$category   = absint( $match[1] );
			}
			$states = self::sanitize_states( $raw['states'] ?? array() );
			if ( ! in_array( $applies_to, self::APPLIES_TO, true ) || array() === $states || ( 'category' === $applies_to && 0 === $category ) ) {
				continue;
			}

			$rules[] = array(
				'applies_to' => $applies_to,
				'states'     => $states,
				'message'    => is_string( $raw['message'] ?? null ) ? substr( sanitize_text_field( wp_unslash( $raw['message'] ) ), 0, 300 ) : '',
				'category'   => 'category' === $applies_to ? $category : 0,
			);
		}

		return $rules;
	}

	/**
	 * A saved list of category IDs.
	 *
	 * @param string $option Option name.
	 * @return array<int, int>
	 */
	private static function category_option( string $option ): array {
		$categories = get_option( $option, array() );
		return is_array( $categories ) ? array_values( array_filter( array_map( 'absint', $categories ) ) ) : array();
	}
}
