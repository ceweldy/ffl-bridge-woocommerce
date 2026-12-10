<?php
/**
 * Optional mixed-cart split: items that use the dealer step ship to the
 * selected dealer, everything else ships to the customer's address.
 *
 * The split is built from WooCommerce shipping packages, so each shipment
 * is rated by the store's own shipping methods in classic checkout and the
 * Checkout Block. The order's shipping address stays the customer's; the
 * dealer shipment's address is the selected dealer, recorded on its
 * shipping line.
 *
 * @package FFL_Bridge_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Splits mixed carts into a dealer package and a customer package.
 */
final class FFL_Bridge_Split {

	public const OPTION           = 'ffl_bridge_split_shipments';
	public const UPDATE_NAMESPACE = 'ffl-bridge';
	private const META            = '_ffl_bridge_split';

	/**
	 * Register hooks. Every callback does nothing while the setting is off.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_filter( 'woocommerce_cart_shipping_packages', array( __CLASS__, 'split_packages' ), 20 );
		add_filter( 'woocommerce_shipping_package_name', array( __CLASS__, 'package_name' ), 10, 3 );
		add_action( 'woocommerce_checkout_create_order_shipping_item', array( __CLASS__, 'record_shipping_item' ), 10, 4 );
		add_action( 'woocommerce_admin_order_data_after_shipping_address', array( __CLASS__, 'display_admin_order' ), 20 );
		add_action( 'woocommerce_thankyou', array( __CLASS__, 'display_thankyou' ), 6 );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'display_customer_order' ), 5 );
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'display_email' ), 9, 4 );

		if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			self::register_update_callback();
		} else {
			add_action( 'woocommerce_blocks_loaded', array( __CLASS__, 'register_update_callback' ) );
		}
	}

	/**
	 * Whether the store turned the split on. Off unless saved as yes.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return 'yes' === get_option( self::OPTION, 'no' );
	}

	/**
	 * Let the Checkout Block ask for a cart refresh after the dealer changes.
	 * The selection is already in the session; the refresh recalculates the
	 * dealer package's rates.
	 *
	 * @return void
	 */
	public static function register_update_callback(): void {
		if ( function_exists( 'woocommerce_store_api_register_update_callback' ) ) {
			woocommerce_store_api_register_update_callback(
				array(
					'namespace' => self::UPDATE_NAMESPACE,
					'callback'  => static function (): void {},
				)
			);
		}
	}

	/**
	 * The one line shoppers see when their order ships in two parts.
	 *
	 * @return string
	 */
	public static function shopper_line(): string {
		return __( 'Your order ships in two shipments: items that need a transfer dealer go to the dealer you choose, and everything else ships to your address.', 'ffl-bridge-for-woocommerce' );
	}

	/**
	 * Whether the current cart has both dealer items and other items.
	 *
	 * @return bool
	 */
	public static function cart_is_split(): bool {
		if ( ! self::enabled() || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}

		$parts = self::partition( WC()->cart->get_cart(), FFL_Bridge_Rules::customer_destination() );
		return array() !== $parts['dealer'] && array() !== $parts['customer'];
	}

	/**
	 * Split each mixed package into a dealer package and a customer package.
	 *
	 * @param mixed $packages Shipping packages.
	 * @return mixed
	 */
	public static function split_packages( mixed $packages ): mixed {
		if ( ! self::enabled() || ! is_array( $packages ) ) {
			return $packages;
		}

		$split = array();
		foreach ( $packages as $package ) {
			$contents = is_array( $package['contents'] ?? null ) ? $package['contents'] : array();
			$parts    = self::partition( $contents, self::package_destination( $package ) );
			if ( array() === $parts['dealer'] || array() === $parts['customer'] ) {
				$split[] = $package;
				continue;
			}

			$split[] = self::dealer_package( self::sub_package( $package, $parts['dealer'], 'dealer' ) );
			$split[] = self::sub_package( $package, $parts['customer'], 'customer' );
		}

		return $split;
	}

	/**
	 * Separate cart lines into dealer items and customer items.
	 *
	 * @param array<string, array<string, mixed>>   $contents Cart lines.
	 * @param array{state: string, country: string} $destination Customer destination.
	 * @return array{dealer: array<string, mixed>, customer: array<string, mixed>}
	 */
	private static function partition( array $contents, array $destination ): array {
		$parts = array(
			'dealer'   => array(),
			'customer' => array(),
		);
		foreach ( $contents as $key => $item ) {
			$side                   = FFL_Bridge_Rules::item_uses_dealer( absint( $item['product_id'] ?? 0 ), $destination, absint( $item['variation_id'] ?? 0 ) ) ? 'dealer' : 'customer';
			$parts[ $side ][ $key ] = $item;
		}
		return $parts;
	}

	/**
	 * The customer destination of a package.
	 *
	 * @param array<string, mixed> $package Package.
	 * @return array{state: string, country: string}
	 */
	private static function package_destination( array $package ): array {
		$destination = is_array( $package['destination'] ?? null ) ? $package['destination'] : array();
		return FFL_Bridge_Rules::destination( (string) ( $destination['state'] ?? '' ), (string) ( $destination['country'] ?? '' ) );
	}

	/**
	 * Copy a package with only some of its lines.
	 *
	 * @param array<string, mixed> $package Original package.
	 * @param array<string, mixed> $contents Lines for this part.
	 * @param string               $side dealer or customer.
	 * @return array<string, mixed>
	 */
	private static function sub_package( array $package, array $contents, string $side ): array {
		$package['contents']           = $contents;
		$package['contents_cost']      = (float) array_sum( array_map( static fn ( $item ): float => (float) ( $item['line_total'] ?? 0 ), $contents ) );
		$package['ffl_bridge_package'] = $side;
		return $package;
	}

	/**
	 * Point the dealer package at the selected dealer, when there is one.
	 * Until then it is rated to the customer's address.
	 *
	 * @param array<string, mixed> $package Dealer package.
	 * @return array<string, mixed>
	 */
	private static function dealer_package( array $package ): array {
		$selection = FFL_Bridge_Checkout::get_current_selection();
		$dealer    = is_array( $selection['dealer'] ?? null ) ? $selection['dealer'] : null;
		if ( null === $dealer ) {
			return $package;
		}

		$destination = array(
			'country'   => 'US',
			'state'     => (string) ( $dealer['state'] ?? '' ),
			'postcode'  => (string) ( $dealer['zip'] ?? '' ),
			'city'      => (string) ( $dealer['city'] ?? '' ),
			'address'   => (string) ( $dealer['address'] ?? '' ),
			'address_1' => (string) ( $dealer['address'] ?? '' ),
			'address_2' => '',
		);

		/**
		 * Filter the shipping destination of the dealer package. This is the
		 * seam for a ship-to-dealer address format.
		 *
		 * @param array<string, string> $destination WooCommerce package destination.
		 * @param array<string, mixed>  $dealer Selected canonical dealer.
		 * @param array<string, mixed>  $package Dealer package.
		 */
		$filtered = apply_filters( 'ffl_bridge_dealer_package_destination', $destination, $dealer, $package );

		$package['destination']          = is_array( $filtered ) ? $filtered : $destination;
		$package['ffl_bridge_dealer_id'] = (string) ( $dealer['id'] ?? '' );
		return $package;
	}

	/**
	 * Name each shipment in both checkouts.
	 *
	 * @param mixed $name Current name.
	 * @param mixed $index Package index.
	 * @param mixed $package Package.
	 * @return mixed
	 */
	public static function package_name( mixed $name, mixed $index = 0, mixed $package = array() ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WooCommerce filter signature.
		$side = is_array( $package ) ? ( $package['ffl_bridge_package'] ?? '' ) : '';
		if ( 'dealer' === $side ) {
			return __( 'Ships to your transfer dealer', 'ffl-bridge-for-woocommerce' );
		}
		if ( 'customer' === $side ) {
			return __( 'Ships to you', 'ffl-bridge-for-woocommerce' );
		}
		return $name;
	}

	/**
	 * Record where each shipment goes on its shipping line and on the order.
	 *
	 * @param mixed $item Shipping line item.
	 * @param mixed $package_key Package index.
	 * @param mixed $package Package.
	 * @param mixed $order Order.
	 * @return void
	 */
	public static function record_shipping_item( mixed $item, mixed $package_key, mixed $package, mixed $order ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- WooCommerce hook signature.
		$side = is_array( $package ) ? ( $package['ffl_bridge_package'] ?? '' ) : '';
		if ( ! in_array( $side, array( 'dealer', 'customer' ), true ) || ! is_object( $item ) || ! is_object( $order ) ) {
			return;
		}

		$selection = FFL_Bridge_Checkout::get_current_selection();
		$dealer    = is_array( $selection['dealer'] ?? null ) ? self::dealer_line( $selection['dealer'] ) : '';
		$names     = array_values(
			array_map(
				static fn ( $line ): string => is_object( $line['data'] ?? null ) && method_exists( $line['data'], 'get_name' ) ? (string) $line['data']->get_name() : '',
				$package['contents'] ?? array()
			)
		);

		$item->add_meta_data( '_ffl_bridge_package', $side, true );
		$item->add_meta_data(
			__( 'Ships to', 'ffl-bridge-for-woocommerce' ),
			'dealer' === $side
				? ( '' !== $dealer
					/* translators: %s: dealer name and address. */
					? sprintf( __( 'Transfer dealer: %s', 'ffl-bridge-for-woocommerce' ), $dealer )
					: __( 'Transfer dealer (not selected)', 'ffl-bridge-for-woocommerce' ) )
				: __( 'Customer shipping address', 'ffl-bridge-for-woocommerce' ),
			true
		);

		$split                     = $order->get_meta( self::META );
		$split                     = is_array( $split ) ? $split : array(
			'dealer_items'   => array(),
			'customer_items' => array(),
			'dealer'         => '',
		);
		$split[ $side . '_items' ] = array_values( array_unique( array_merge( $split[ $side . '_items' ], array_filter( $names ) ) ) );
		$split['dealer']           = $dealer;
		$order->update_meta_data( self::META, $split );
	}

	/**
	 * One-line dealer name and address.
	 *
	 * @param array<string, mixed> $dealer Dealer.
	 * @return string
	 */
	private static function dealer_line( array $dealer ): string {
		return sprintf( '%s, %s, %s, %s %s', $dealer['name'] ?? '', $dealer['address'] ?? '', $dealer['city'] ?? '', $dealer['state'] ?? '', $dealer['zip'] ?? '' );
	}

	/**
	 * The split recorded on an order, or null.
	 *
	 * @param mixed $order Order.
	 * @return array{dealer_items: array<int, string>, customer_items: array<int, string>, dealer: string}|null
	 */
	public static function order_split( mixed $order ): ?array {
		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		$split = $order->get_meta( self::META );
		return is_array( $split ) && ! empty( $split['dealer_items'] ) && ! empty( $split['customer_items'] ) ? $split : null;
	}

	/**
	 * Show the split on the admin order screen.
	 *
	 * @param mixed $order Order.
	 * @return void
	 */
	public static function display_admin_order( mixed $order ): void {
		$split = self::order_split( $order );
		if ( null === $split ) {
			return;
		}
		?>
		<div class="ffl-bridge-admin-split">
			<h3><?php echo esc_html__( 'Split shipment', 'ffl-bridge-for-woocommerce' ); ?></h3>
			<p>
				<strong><?php echo esc_html__( 'To the transfer dealer:', 'ffl-bridge-for-woocommerce' ); ?></strong>
				<?php echo esc_html( implode( ', ', $split['dealer_items'] ) ); ?><br>
				<?php echo esc_html( '' !== $split['dealer'] ? $split['dealer'] : __( 'No dealer was selected.', 'ffl-bridge-for-woocommerce' ) ); ?>
			</p>
			<p>
				<strong><?php echo esc_html__( 'To the customer shipping address:', 'ffl-bridge-for-woocommerce' ); ?></strong>
				<?php echo esc_html( implode( ', ', $split['customer_items'] ) ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * Show the shopper line on the thank-you page.
	 *
	 * @param mixed $order_id Order ID.
	 * @return void
	 */
	public static function display_thankyou( mixed $order_id ): void {
		self::display_customer_order( function_exists( 'wc_get_order' ) ? wc_get_order( absint( $order_id ) ) : null );
	}

	/**
	 * Show the shopper line in My Account and on the thank-you page.
	 *
	 * @param mixed $order Order.
	 * @return void
	 */
	public static function display_customer_order( mixed $order ): void {
		if ( null !== self::order_split( $order ) ) {
			echo '<p class="ffl-bridge-split-notice">' . esc_html( self::shopper_line() ) . '</p>';
		}
	}

	/**
	 * Show the shopper line in order emails.
	 *
	 * @param mixed $order Order.
	 * @param mixed $sent_to_admin Whether sent to admin.
	 * @param mixed $plain_text Plain-text email flag.
	 * @param mixed $email Email object.
	 * @return void
	 */
	public static function display_email( mixed $order, mixed $sent_to_admin = false, mixed $plain_text = false, mixed $email = null ): void { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundAfterLastUsed -- WooCommerce hook signature.
		if ( null === self::order_split( $order ) ) {
			return;
		}

		echo $plain_text ? "\n" . esc_html( self::shopper_line() ) . "\n" : '<p class="ffl-bridge-split-notice">' . esc_html( self::shopper_line() ) . '</p>';
	}
}
