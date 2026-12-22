<?php
// Minimal WordPress and WooCommerce stand-ins so the plugin's real classes can
// run under plain PHP 8.3 (the Jenkins "WooCommerce plugin" stage). Only what
// the plugin calls is defined; each test resets state with ffl_test_reset().
//
// Usage from a test file:
//   require __DIR__ . '/lib/harness.php';
//   ffl_test( 'name', function () { ... ffl_assert_same( $expected, $actual ); } );
//   ffl_test_finish();

define( 'ABSPATH', __DIR__ . '/' );
define( 'FFL_BRIDGE_TEST_PLUGIN', dirname( __DIR__, 3 ) );

$GLOBALS['ffl_t'] = array();

/**
 * Reset every piece of stub state.
 *
 * @param array<string, mixed> $options Stored WordPress options.
 */
function ffl_test_reset( array $options = array() ): void {
	$GLOBALS['ffl_t'] = array(
		'options'    => $options,
		'filters'    => array(),
		'terms'      => array(),
		'notices'    => array(),
		'scripts'    => array(),
		'styles'     => array(),
		'localized'  => array(),
		'transients' => array(),
		'is_checkout' => true,
		'wc'         => new FFL_Test_WC(),
		'json'       => null,
	);
	if ( class_exists( 'FFL_Bridge_Checkout', false ) ) {
		$reset = Closure::bind( static function () { self::$verification_cache = array(); }, null, FFL_Bridge_Checkout::class );
		$reset();
	}
	// Each plugin class registers its own hooks again for every test.
	foreach ( array( 'FFL_Bridge_Checkout', 'FFL_Bridge_Rules', 'FFL_Bridge_State_Pricing', 'FFL_Bridge_Split', 'FFL_Bridge_Order' ) as $class ) {
		if ( class_exists( $class, false ) && method_exists( $class, 'init' ) ) {
			$class::init();
		}
	}
}

// ---------------------------------------------------------------- WordPress.

final class WP_Error {
	/** @var array<int, array{0: string, 1: string}> */
	public array $errors = array();
	public function __construct( public string $code = '', public string $message = '', public mixed $data = null ) {
		if ( '' !== $code ) {
			$this->errors[] = array( $code, $message );
		}
	}
	public function get_error_code(): string { return $this->errors[0][0] ?? ''; }
	public function get_error_message(): string { return $this->errors[0][1] ?? ''; }
	public function get_error_data(): mixed { return $this->data; }
	public function add( $code, $message, $data = '' ): void { $this->errors[] = array( (string) $code, (string) $message ); }
	public function has_errors(): bool { return array() !== $this->errors; }
	/** @return array<int, string> */
	public function get_error_messages(): array { return array_column( $this->errors, 1 ); }
	/** @return array<int, string> */
	public function get_error_codes(): array { return array_column( $this->errors, 0 ); }
}

function is_wp_error( mixed $thing ): bool { return $thing instanceof WP_Error; }

function get_option( $name, $default = false ) {
	return array_key_exists( $name, $GLOBALS['ffl_t']['options'] ) ? $GLOBALS['ffl_t']['options'][ $name ] : $default;
}
function add_option( $name, $value = '', $deprecated = '', $autoload = null ) {
	if ( array_key_exists( $name, $GLOBALS['ffl_t']['options'] ) ) {
		return false;
	}
	$GLOBALS['ffl_t']['options'][ $name ] = $value;
	return true;
}
function update_option( $name, $value, $autoload = null ) { $GLOBALS['ffl_t']['options'][ $name ] = $value; return true; }
function delete_option( $name ) { unset( $GLOBALS['ffl_t']['options'][ $name ] ); return true; }
function get_transient( $key ) { return $GLOBALS['ffl_t']['transients'][ $key ] ?? false; }
function set_transient( $key, $value, $ttl = 0 ) { $GLOBALS['ffl_t']['transients'][ $key ] = $value; return true; }
function delete_transient( $key ) { unset( $GLOBALS['ffl_t']['transients'][ $key ] ); return true; }

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['ffl_t']['filters'][ $tag ][ $priority ][] = array( $callback, $accepted_args );
	return true;
}
function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) { return add_filter( $tag, $callback, $priority, $accepted_args ); }
function remove_all_filters( $tag ) { unset( $GLOBALS['ffl_t']['filters'][ $tag ] ); }
function has_filter( $tag, $callback = false ) {
	foreach ( $GLOBALS['ffl_t']['filters'][ $tag ] ?? array() as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			if ( false === $callback || $entry[0] === $callback ) {
				return true;
			}
		}
	}
	return false;
}
function apply_filters( $tag, $value, ...$args ) {
	$hooks = $GLOBALS['ffl_t']['filters'][ $tag ] ?? array();
	ksort( $hooks );
	foreach ( $hooks as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$value = call_user_func_array( $entry[0], array_slice( array_merge( array( $value ), $args ), 0, max( 1, $entry[1] ) ) );
		}
	}
	return $value;
}
function do_action( $tag, ...$args ) {
	$hooks = $GLOBALS['ffl_t']['filters'][ $tag ] ?? array();
	ksort( $hooks );
	foreach ( $hooks as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			call_user_func_array( $entry[0], array_slice( $args, 0, $entry[1] ) );
		}
	}
}
/** Run every callback for a hook and return the first exception message, or ''. */
function ffl_run_hook_catching( string $tag, ...$args ): string {
	try {
		do_action( $tag, ...$args );
	} catch ( Exception $e ) {
		return $e->getMessage();
	}
	return '';
}

function __( $text, $domain = null ) { return $text; }
function esc_html__( $text, $domain = null ) { return $text; }
function esc_attr__( $text, $domain = null ) { return $text; }
function esc_html_e( $text, $domain = null ) { echo $text; }
function _n( $single, $plural, $number, $domain = null ) { return 1 === $number ? $single : $plural; }
function _x( $text, $context, $domain = null ) { return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function esc_url( $url ) { return (string) $url; }
function esc_url_raw( $url ) { return (string) $url; }
function esc_textarea( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES ); }
function wp_kses_post( $text ) { return (string) $text; }
function wpautop( $text, $br = true ) { return (string) $text; }
function sanitize_text_field( $text ) { return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $text ) ) ); }
function sanitize_textarea_field( $text ) { return trim( strip_tags( (string) $text ) ); }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function sanitize_email( $email ) { return filter_var( $email, FILTER_VALIDATE_EMAIL ) ? $email : ''; }
function is_email( $email ) { return false !== filter_var( $email, FILTER_VALIDATE_EMAIL ); }
function wp_strip_all_tags( $text ) { return strip_tags( (string) $text ); }
function wp_unslash( $value ) { return $value; }
function absint( $value ) { return abs( (int) $value ); }
function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
function wp_parse_args( $args, $defaults = array() ) { return array_merge( $defaults, (array) $args ); }
function wp_salt( $scheme = 'auth' ) { return 'test-salt-' . $scheme; }
function wp_create_nonce( $action = -1 ) { return 'nonce-' . $action; }
function admin_url( $path = '' ) { return 'https://shop.test/wp-admin/' . $path; }
function home_url( $path = '' ) { return 'https://shop.test' . $path; }
function add_query_arg( ...$args ) { return 'https://shop.test/?query'; }
function current_user_can( $capability ) { return true; }
function plugin_dir_path( $file ) { return dirname( $file ) . '/'; }
function plugin_dir_url( $file ) { return 'https://shop.test/wp-content/plugins/ffl-bridge-for-woocommerce/'; }
function plugin_basename( $file ) { return basename( dirname( $file ) ) . '/' . basename( $file ); }
function register_activation_hook( $file, $callback ) {}
function wp_get_post_terms( $post_id, $taxonomy, $args = array() ) { return $GLOBALS['ffl_t']['terms'][ (int) $post_id ] ?? array(); }
// 1.3.0 checks a product category's parents, so a selected parent covers its children.
// Post meta, e.g. the 1.3.0 "Requires FFL transfer" flag (_ffl_bridge_requires_ffl).
function get_post_meta( $post_id, $key = '', $single = false ) { return $GLOBALS['ffl_t']['post_meta'][ (int) $post_id ][ $key ] ?? ''; }
function get_ancestors( $object_id, $object_type = '', $resource_type = '' ) { return $GLOBALS['ffl_t']['ancestors'][ (int) $object_id ] ?? array(); }
function term_exists( $term, $taxonomy = '' ) { return array( 'term_id' => $term ); }
function get_the_title( $post_id ) { return 'Product ' . $post_id; }

function wp_register_script( $handle, $src, $deps = array(), $ver = false, $in_footer = false ) {
	$GLOBALS['ffl_t']['scripts'][ $handle ] = array( 'src' => $src, 'deps' => $deps, 'enqueued' => false );
	return true;
}
function wp_enqueue_script( $handle, $src = '', $deps = array(), $ver = false, $in_footer = false ) {
	if ( '' !== $src || ! isset( $GLOBALS['ffl_t']['scripts'][ $handle ] ) ) {
		wp_register_script( $handle, $src, $deps );
	}
	$GLOBALS['ffl_t']['scripts'][ $handle ]['enqueued'] = true;
}
function wp_register_style( $handle, $src, $deps = array(), $ver = false ) {
	$GLOBALS['ffl_t']['styles'][ $handle ] = array( 'src' => $src, 'deps' => $deps, 'enqueued' => false );
	return true;
}
function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false ) {
	if ( '' !== $src || ! isset( $GLOBALS['ffl_t']['styles'][ $handle ] ) ) {
		wp_register_style( $handle, $src, $deps );
	}
	$GLOBALS['ffl_t']['styles'][ $handle ]['enqueued'] = true;
}
function wp_script_is( $handle, $status = 'enqueued' ) {
	$script = $GLOBALS['ffl_t']['scripts'][ $handle ] ?? null;
	return null !== $script && ( 'registered' === $status || $script['enqueued'] );
}
function wp_localize_script( $handle, $name, $data ) { $GLOBALS['ffl_t']['localized'][ $handle ] = $data; return true; }
function is_checkout() { return $GLOBALS['ffl_t']['is_checkout']; }
function is_order_received_page() { return false; }
function wp_send_json_success( $data = null, $status = null ) { $GLOBALS['ffl_t']['json'] = array( 'success' => true, 'data' => $data ); throw new FFL_Test_Json_Sent(); }
function wp_send_json_error( $data = null, $status = null ) { $GLOBALS['ffl_t']['json'] = array( 'success' => false, 'data' => $data, 'status' => $status ); throw new FFL_Test_Json_Sent(); }
function check_ajax_referer( $action = -1, $query_arg = false, $stop = true ) { return true; }
final class FFL_Test_Json_Sent extends RuntimeException {}

// -------------------------------------------------------------- WooCommerce.

function wc_add_notice( $message, $type = 'success' ) { $GLOBALS['ffl_t']['notices'][] = array( $type, $message ); }
function wc_get_logger() { return new class() { public function __call( $name, $args ) {} }; }
function WC() { return $GLOBALS['ffl_t']['wc']; }

final class FFL_Test_WC {
	public FFL_Test_Cart $cart;
	public FFL_Test_Session $session;
	public FFL_Test_Customer $customer;
	public function __construct() {
		$this->cart     = new FFL_Test_Cart();
		$this->session  = new FFL_Test_Session();
		$this->customer = new FFL_Test_Customer();
	}
}

final class FFL_Test_Cart {
	public array $fees = array();

	public function get_cart_contents_total(): float {
		return array_sum( array_column( $this->items, 'line_total' ) );
	}

	public function add_fee( string $name, float $amount, bool $taxable ): void {
		$this->fees[ $name ] ??= (object) compact( 'name', 'amount', 'taxable' );
	}

	public function get_fees(): array {
		return $this->fees;
	}

	public function calculate_totals(): void {
		$this->fees = array();
		do_action( 'woocommerce_cart_calculate_fees', $this );
	}

	/** @var array<string, array<string, mixed>> */
	public array $items = array();
	public function get_cart(): array { return $this->items; }
	public function is_empty(): bool { return array() === $this->items; }
	public function get_cart_hash(): string { return $this->items ? md5( json_encode( $this->items ) ) : ''; }
	/** Add a cart line for a product, optionally in categories. */
	public function add( int $product_id, array $categories = array(), int $quantity = 1, int $variation_id = 0 ): string {
		$key                 = 'line' . ( count( $this->items ) + 1 );
		$this->items[ $key ] = array(
			'key'          => $key,
			'product_id'   => $product_id,
			'variation_id' => $variation_id,
			'quantity'     => $quantity,
			'line_total'   => 10.0 * $quantity,
			'data'         => new FFL_Test_Product( $product_id ),
		);
		$GLOBALS['ffl_t']['terms'][ $product_id ] = $categories;
		return $key;
	}
}

class_alias( FFL_Test_Cart::class, 'WC_Cart' );

final class FFL_Test_Product {
	public function __construct( private int $id ) {}
	public function get_id(): int { return $this->id; }
	public function get_name(): string { return 'Product ' . $this->id; }
	public function needs_shipping(): bool { return true; }
}

final class FFL_Test_Session {
	public array $data = array();
	public function get( $key, $default = null ) { return $this->data[ $key ] ?? $default; }
	public function set( $key, $value ): void { $this->data[ $key ] = $value; }
	public function __unset( $key ) { unset( $this->data[ $key ] ); }
	public function get_customer_id(): string { return 'customer-1'; }
	public function get_session_cookie(): array { return array( 'customer-1', 0, 0, 'hash' ); }
	public function has_session(): bool { return true; }
}

/** Customer with get_/set_ accessors for any address property. */
class FFL_Test_Customer {
	public array $props = array();
	public function __call( string $name, array $args ) {
		if ( str_starts_with( $name, 'get_' ) ) {
			return $this->props[ substr( $name, 4 ) ] ?? '';
		}
		if ( str_starts_with( $name, 'set_' ) ) {
			$this->props[ substr( $name, 4 ) ] = $args[0];
		}
		return null;
	}
}

class FFL_Test_Order_Item {
	public array $meta = array();
	public function __construct( private int $product_id, private int $quantity = 1, private string $name = '', private int $variation_id = 0 ) {}
	public function get_product_id(): int { return $this->product_id; }
	public function get_variation_id(): int { return $this->variation_id; }
	public function get_quantity(): int { return $this->quantity; }
	public function get_name(): string { return '' !== $this->name ? $this->name : 'Product ' . $this->product_id; }
	public function add_meta_data( $key, $value, $unique = false ): void { $this->meta[ $key ] = $value; }
	public function update_meta_data( $key, $value ): void { $this->meta[ $key ] = $value; }
	public function get_meta( $key, $single = true ) { return $this->meta[ $key ] ?? ''; }
}

/** Order with address accessors, meta, items, and notes. */
class WC_Order extends FFL_Test_Customer {
	public array $meta  = array();
	public array $notes = array();
	/** @var array<int, FFL_Test_Order_Item> */
	public array $line_items = array();
	public array $shipping_items = array();
	public int $saves = 0;
	public function get_id(): int { return 101; }
	public function get_order_number(): string { return '101'; }
	public function get_meta( $key, $single = true ) { return $this->meta[ $key ] ?? ''; }
	public function update_meta_data( $key, $value ): void { $this->meta[ $key ] = $value; }
	public function delete_meta_data( $key ): void { unset( $this->meta[ $key ] ); }
	public function add_order_note( $note ): void { $this->notes[] = $note; }
	public function save(): int { ++$this->saves; return 101; }
	public function get_items( $type = 'line_item' ): array { return 'shipping' === $type ? $this->shipping_items : $this->line_items; }
	public function has_shipping_address(): bool { return '' !== ( $this->props['shipping_address_1'] ?? '' ); }
	public function add_product_line( int $product_id, array $categories = array(), int $quantity = 1, int $variation_id = 0 ): void {
		$this->line_items[]                       = new FFL_Test_Order_Item( $product_id, $quantity, '', $variation_id );
		$GLOBALS['ffl_t']['terms'][ $product_id ] = $categories;
	}
}

class WC_Order_Item_Shipping extends FFL_Test_Order_Item {
	public function __construct() { parent::__construct( 0 ); }
}

// ----------------------------------------------------------------- Plugin.

ffl_test_reset();
require FFL_BRIDGE_TEST_PLUGIN . '/ffl-bridge.php';
foreach ( glob( FFL_BRIDGE_TEST_PLUGIN . '/includes/class-ffl-bridge-*.php' ) as $file ) {
	if ( ! str_ends_with( $file, 'blocks-integration.php' ) && ! str_ends_with( $file, 'updater.php' ) ) {
		require_once $file;
	}
}
ffl_test_reset();

/** A canonical dealer as FFL_Bridge_API_Client::normalize_dealer() returns it. */
function ffl_test_dealer( array $overrides = array() ): array {
	return array_merge(
		array(
			'id'                => '11111111-1111-4111-8111-111111111111',
			'license'           => '1-23-456-78-9A-12345',
			'license_type'      => '01',
			'name'              => 'Range Dealer',
			'business_name'     => 'Range Dealer LLC',
			'address'           => '10 Main St',
			'city'              => 'Austin',
			'state'             => 'TX',
			'zip'               => '78701',
			'phone'             => '555-0100',
			'distance'          => 3.2,
			'latitude'          => 30.2672,
			'longitude'         => -97.7431,
			'accepts_transfers' => true,
			'is_active'         => true,
			'checkout_eligible' => true,
			'checkout_verified' => true,
			'transfer_status'   => 'confirmed',
		),
		$overrides
	);
}

/** Store a dealer selection in the session as ajax_select() does. */
function ffl_test_select_dealer( array $dealer ): void {
	WC()->session->set(
		'ffl_bridge_selection_v1',
		array(
			'schema'      => '1',
			'dealer'      => $dealer,
			'cart_hash'   => FFL_Bridge_Selection::get_cart_hash(),
			'selected_at' => time(),
			'verified_at' => time(),
			'expires_at'  => time() + 3600,
		)
	);
}

// ------------------------------------------------------------- Assertions.

$GLOBALS['ffl_results'] = array( 'passed' => 0, 'failed' => 0 );

function ffl_test( string $name, callable $body ): void {
	ffl_test_reset();
	try {
		$body();
		++$GLOBALS['ffl_results']['passed'];
		echo "ok   {$name}\n";
	} catch ( Throwable $e ) {
		++$GLOBALS['ffl_results']['failed'];
		echo "FAIL {$name}\n  " . str_replace( "\n", "\n  ", $e->getMessage() ) . "\n";
	}
}

final class FFL_Test_Failure extends Exception {}

function ffl_assert_same( mixed $expected, mixed $actual, string $label = '' ): void {
	if ( $expected !== $actual ) {
		throw new FFL_Test_Failure( ( '' !== $label ? $label . ': ' : '' ) . 'expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) );
	}
}

function ffl_assert_true( mixed $actual, string $label ): void { ffl_assert_same( true, $actual, $label ); }

function ffl_assert_contains( string $needle, string $haystack, string $label = '' ): void {
	if ( ! str_contains( $haystack, $needle ) ) {
		throw new FFL_Test_Failure( ( '' !== $label ? $label . ': ' : '' ) . var_export( $needle, true ) . ' not found in ' . var_export( $haystack, true ) );
	}
}

function ffl_test_finish(): never {
	$r = $GLOBALS['ffl_results'];
	echo $r['failed'] ? "{$r['failed']} failed, {$r['passed']} passed\n" : "{$r['passed']} passed\n";
	exit( $r['failed'] ? 1 : 0 );
}

/** Call a private static method on a plugin class. */
function ffl_call_private( string $class, string $method, ...$args ) {
	$call = Closure::bind( static fn ( ...$a ) => static::$method( ...$a ), null, $class );
	return $call( ...$args );
}

/** Classic checkout posted data, as WC_Checkout::get_posted_data() returns it. */
function ffl_test_posted( array $overrides = array() ): array {
	return array_merge(
		array(
			'billing_first_name'        => 'Pat',
			'billing_last_name'         => 'Lee',
			'billing_address_1'         => '500 Oak Ave',
			'billing_address_2'         => '',
			'billing_city'              => 'Austin',
			'billing_state'             => 'TX',
			'billing_postcode'          => '78701',
			'billing_country'           => 'US',
			'ship_to_different_address' => false,
			'shipping_first_name'       => '',
			'shipping_last_name'        => '',
			'shipping_address_1'        => '',
			'shipping_address_2'        => '',
			'shipping_city'             => '',
			'shipping_state'            => '',
			'shipping_postcode'         => '',
			'shipping_country'          => '',
		),
		$overrides
	);
}

/** Run classic checkout validation and return the error messages. */
function ffl_test_classic_errors( array $posted ): array {
	foreach ( array( 'first_name', 'last_name', 'address_1', 'address_2', 'city', 'state', 'postcode', 'country' ) as $field ) {
		$source = ! empty( $posted['ship_to_different_address'] ) ? 'shipping_' : 'billing_';
		WC()->customer->props[ 'billing_' . $field ]  = $posted[ 'billing_' . $field ];
		WC()->customer->props[ 'shipping_' . $field ] = $posted[ $source . $field ];
	}
	$errors = new WP_Error();
	do_action( 'woocommerce_after_checkout_validation', $posted, $errors );
	return $errors->get_error_messages();
}

/** Build a Store API order with the given addresses and product lines. */
function ffl_test_store_order( array $props, array $lines ): WC_Order {
	$order = new WC_Order();
	$order->props = $props;
	foreach ( $lines as $product_id => $categories ) {
		$order->add_product_line( $product_id, $categories );
	}
	return $order;
}
