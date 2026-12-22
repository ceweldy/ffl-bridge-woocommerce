<?php
/**
 * FFL Bridge settings and connection diagnostics.
 *
 * @package FFL_Bridge_WooCommerce
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the WooCommerce settings screen.
 */
final class FFL_Bridge_Settings {

	private const PAGE_SLUG     = 'ffl-bridge-settings';
	private const SAMPLE_ZIP    = '32174';
	private const SAMPLE_RADIUS = 25;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'add_menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_assets' ) );
		add_action( 'wp_ajax_ffl_bridge_test_connection', array( __CLASS__, 'ajax_test_connection' ) );
		add_action( 'admin_notices', array( __CLASS__, 'render_hybrid_offer' ) );
		add_action( 'admin_post_ffl_bridge_hybrid_offer', array( __CLASS__, 'handle_hybrid_offer' ) );
		add_filter( 'option_page_capability_ffl_bridge_settings', array( __CLASS__, 'settings_capability' ) );
	}

	/**
	 * The capability needed to view and save the plugin settings.
	 *
	 * WordPress options.php checks manage_options by default; the settings page and
	 * every settings handler use manage_woocommerce instead.
	 *
	 * @return string
	 */
	public static function settings_capability(): string {
		return 'manage_woocommerce';
	}

	/**
	 * Determine whether the current admin screen belongs to this plugin.
	 *
	 * @param bool $include_orders Also count the WooCommerce order screens the plugin adds to.
	 * @return bool
	 */
	public static function is_plugin_screen( bool $include_orders = false ): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$id     = $screen ? (string) $screen->id : '';
		if ( 'woocommerce_page_' . self::PAGE_SLUG === $id ) {
			return true;
		}

		return $include_orders && in_array( $id, array( 'shop_order', 'edit-shop_order', 'woocommerce_page_wc-orders' ), true );
	}

	/**
	 * Offer existing confirmed-only stores a one-click switch to hybrid.
	 *
	 * Shown only on the plugin's settings page, never site-wide.
	 *
	 * @return void
	 */
	public static function render_hybrid_offer(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) || ! self::is_plugin_screen() || ! FFL_Bridge_Network::hybrid_offer_pending() ) {
			return;
		}

		$switch = wp_nonce_url( admin_url( 'admin-post.php?action=ffl_bridge_hybrid_offer&choice=switch' ), 'ffl_bridge_hybrid_offer' );
		$keep   = wp_nonce_url( admin_url( 'admin-post.php?action=ffl_bridge_hybrid_offer&choice=keep' ), 'ffl_bridge_hybrid_offer' );
		?>
		<div class="notice notice-info ffl-hybrid-offer">
			<p><strong><?php echo esc_html__( 'FFL Bridge: hybrid dealer selection is available.', 'ffl-bridge-for-woocommerce' ); ?></strong> <?php echo esc_html__( 'Your store lets shoppers choose only confirmed dealers, so checkout can show no dealers where network coverage is thin. Hybrid keeps confirmed dealers first and also lets shoppers choose nearby licensed dealers, with a request to send your store a license copy. Orders are never held at checkout.', 'ffl-bridge-for-woocommerce' ); ?></p>
			<p>
				<a class="button button-primary" href="<?php echo esc_url( $switch ); ?>"><?php echo esc_html__( 'Switch to hybrid', 'ffl-bridge-for-woocommerce' ); ?></a>
				<a class="button" href="<?php echo esc_url( $keep ); ?>"><?php echo esc_html__( 'Keep confirmed dealers only', 'ffl-bridge-for-woocommerce' ); ?></a>
			</p>
		</div>
		<?php
	}

	/**
	 * Apply the store's answer to the hybrid offer.
	 *
	 * @return void
	 */
	public static function handle_hybrid_offer(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'ffl-bridge-for-woocommerce' ), 403 );
		}

		check_admin_referer( 'ffl_bridge_hybrid_offer' );
		$choice = isset( $_GET['choice'] ) ? sanitize_key( wp_unslash( $_GET['choice'] ) ) : '';
		if ( ! in_array( $choice, array( 'switch', 'keep' ), true ) ) {
			wp_die( esc_html__( 'Unknown choice.', 'ffl-bridge-for-woocommerce' ), 400 );
		}

		self::apply_hybrid_offer( $choice );
		wp_safe_redirect( admin_url( 'admin.php?page=' . self::PAGE_SLUG ) );
		exit;
	}

	/**
	 * Record the answer to the hybrid offer.
	 *
	 * @param string $choice switch or keep.
	 * @return void
	 */
	public static function apply_hybrid_offer( string $choice ): void {
		if ( 'switch' === $choice ) {
			update_option( FFL_Bridge_Network::MODE_OPTION, FFL_Bridge_Network::MODE_HYBRID, false );
			// Hybrid needs every nearby dealer listed, so a verified-only result
			// scope would otherwise keep the switch from taking effect.
			update_option( 'ffl_bridge_result_scope', FFL_Bridge_Network::SCOPE_ALL );
		}

		if ( in_array( $choice, array( 'switch', 'keep' ), true ) ) {
			update_option( FFL_Bridge_Network::OFFER_OPTION, 'answered', false );
		}
	}

	/**
	 * Add the settings page beneath WooCommerce.
	 *
	 * @return void
	 */
	public static function add_menu(): void {
		add_submenu_page(
			'woocommerce',
			esc_html__( 'FFL Bridge Settings', 'ffl-bridge-for-woocommerce' ),
			esc_html__( 'FFL Bridge', 'ffl-bridge-for-woocommerce' ),
			'manage_woocommerce',
			self::PAGE_SLUG,
			array( __CLASS__, 'settings_page' )
		);
	}

	/**
	 * Register settings and strict sanitizers.
	 *
	 * @return void
	 */
	public static function register_settings(): void {
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_State_Pricing::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( FFL_Bridge_State_Pricing::class, 'sanitize' ),
			)
		);
		register_setting(
			'ffl_bridge_settings',
			'ffl_bridge_api_key',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_api_key' ),
				'default'           => '',
			)
		);
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_API_Client::API_BASE_URL_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_api_base_url' ),
				'default'           => '',
			)
		);
		register_setting(
			'ffl_bridge_settings',
			'ffl_bridge_theme',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_theme' ),
				'default'           => 'light',
			)
		);
		register_setting(
			'ffl_bridge_settings',
			'ffl_bridge_required',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_required' ),
				'default'           => 'yes',
			)
		);
		register_setting(
			'ffl_bridge_settings',
			'ffl_bridge_categories',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_categories' ),
				'default'           => array(),
			)
		);
		register_setting(
			'ffl_bridge_settings',
			'ffl_bridge_result_scope',
			array(
				'type'              => 'string',
				'sanitize_callback' => array( 'FFL_Bridge_Network', 'sanitize_scope' ),
				'default'           => FFL_Bridge_Network::SCOPE_ALL,
			)
		);
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_Network::MODE_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( 'FFL_Bridge_Network', 'sanitize_dealer_mode' ),
				'default'           => FFL_Bridge_Network::MODE_HYBRID,
			)
		);
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_Followup::EMAIL_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( 'FFL_Bridge_Followup', 'sanitize_email_setting' ),
				'default'           => '',
			)
		);
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_Checkout::DEALER_NOTICE_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_dealer_notice' ),
				'default'           => 'no',
			)
		);
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_Ship_To_Dealer::OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_yes_no' ),
				'default'           => 'no',
			)
		);
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_Checkout::NAME_FILTER_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_yes_no' ),
				'default'           => 'no',
			)
		);
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_Last_Dealer::OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_yes_no' ),
				'default'           => 'no',
			)
		);
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_Followup::FAX_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( 'FFL_Bridge_Followup', 'sanitize_fax' ),
				'default'           => '',
			)
		);
		// The ZIP is registered first so it is saved before the license, whose
		// sanitize callback uses it to find the store's FFL Bridge record.
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_Store_Pickup::ZIP_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( 'FFL_Bridge_Store_Pickup', 'sanitize_store_zip' ),
				'default'           => '',
			)
		);
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_Store_Pickup::LICENSE_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( 'FFL_Bridge_Store_Pickup', 'sanitize_store_license' ),
				'default'           => '',
			)
		);
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_Network::BLOCKLIST_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_blocked_licenses' ),
				'default'           => array(),
			)
		);
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_Checkout::MAP_OPTION,
			array(
				'type'              => 'string',
				'sanitize_callback' => array( __CLASS__, 'sanitize_yes_no' ),
				'default'           => 'no',
			)
		);
		foreach ( array( FFL_Bridge_Rules::PO_BOX_OPTION, FFL_Bridge_Rules::NAME_MATCH_OPTION, FFL_Bridge_Split::OPTION ) as $toggle ) {
			register_setting(
				'ffl_bridge_settings',
				$toggle,
				array(
					'type'              => 'string',
					'sanitize_callback' => array( __CLASS__, 'sanitize_yes_no' ),
					'default'           => 'no',
				)
			);
		}
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_Rules::AMMO_CATEGORIES_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_categories' ),
				'default'           => array(),
			)
		);
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_Rules::AMMO_STATES_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'FFL_Bridge_Rules', 'sanitize_states' ),
				'default'           => array(),
			)
		);
		register_setting(
			'ffl_bridge_settings',
			FFL_Bridge_Rules::RULES_OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'FFL_Bridge_Rules', 'sanitize_rules' ),
				'default'           => array(),
			)
		);
		register_setting(
			'ffl_bridge_settings',
			'ffl_bridge_preferred_licenses',
			array(
				'type'              => 'array',
				'sanitize_callback' => array( __CLASS__, 'sanitize_preferred_licenses' ),
				'default'           => array(),
			)
		);
	}

	/**
	 * Determine whether a verified settings save asked to remove the saved key.
	 *
	 * The flag is honored only with a valid settings-page nonce.
	 *
	 * @return bool
	 */
	public static function remove_api_key_requested(): bool {
		$nonce = isset( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'ffl_bridge_settings-options' ) ) {
			return false;
		}

		return isset( $_POST['ffl_bridge_remove_api_key'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['ffl_bridge_remove_api_key'] ) );
	}

	/**
	 * Sanitize the API key setting.
	 *
	 * Keep a saved key unless the merchant supplies a valid replacement or
	 * explicitly checks the remove box. A wp-config.php constant always wins,
	 * and only a user who can manage these settings may change the key.
	 *
	 * @param mixed $input Submitted value.
	 * @return string
	 */
	public static function sanitize_api_key( mixed $input ): string {
		$current = get_option( 'ffl_bridge_api_key', '' );
		$current = is_string( $current ) ? $current : '';

		if ( defined( 'FFL_BRIDGE_API_KEY' ) ) {
			return $current;
		}

		if ( ! current_user_can( self::settings_capability() ) ) {
			return $current;
		}

		if ( self::remove_api_key_requested() ) {
			return '';
		}

		$value = is_string( $input ) ? trim( sanitize_text_field( wp_unslash( $input ) ) ) : '';
		if ( '' === $value ) {
			return $current;
		}

		if ( ! FFL_Bridge_API_Client::is_valid_api_key( $value ) ) {
			add_settings_error(
				'ffl_bridge_api_key',
				'ffl_bridge_invalid_api_key',
				esc_html__( 'The API key was not changed because its format is invalid.', 'ffl-bridge-for-woocommerce' ),
				'error'
			);
			return $current;
		}

		return $value;
	}

	/**
	 * Sanitize the FFL Bridge API base URL setting.
	 *
	 * An empty value, or the production default, is stored as an empty string
	 * so the plugin follows the default. Anything that is not a plain HTTPS URL
	 * is rejected and stored as empty, so the plugin falls back to the default
	 * instead of calling an unsafe address. While the FFL_BRIDGE_API_BASE_URL
	 * constant is defined, or for a user without the settings capability, the
	 * saved value is kept.
	 *
	 * @param mixed $input Submitted value.
	 * @return string
	 */
	public static function sanitize_api_base_url( mixed $input ): string {
		$current = get_option( FFL_Bridge_API_Client::API_BASE_URL_OPTION, '' );
		$current = FFL_Bridge_API_Client::normalize_api_base_url( $current );

		if ( defined( 'FFL_BRIDGE_API_BASE_URL' ) || ! current_user_can( self::settings_capability() ) ) {
			return $current;
		}

		$value = is_string( $input ) ? trim( wp_unslash( $input ) ) : '';
		if ( '' === $value ) {
			return '';
		}

		$url = FFL_Bridge_API_Client::normalize_api_base_url( $value );
		if ( '' === $url ) {
			add_settings_error(
				FFL_Bridge_API_Client::API_BASE_URL_OPTION,
				'ffl_bridge_invalid_api_base_url',
				esc_html__( 'The FFL Bridge API base URL must be an HTTPS address such as https://www.fflbridge.com/api/v1, without a user name, password, query string, or fragment. The default address will be used.', 'ffl-bridge-for-woocommerce' ),
				'error'
			);
			return '';
		}

		return FFL_Bridge_API_Client::DEFAULT_API_BASE_URL === $url ? '' : $url;
	}

	/**
	 * Sanitize the visual theme.
	 *
	 * @param mixed $input Submitted value.
	 * @return string
	 */
	public static function sanitize_theme( mixed $input ): string {
		return 'dark' === $input ? 'dark' : 'light';
	}

	/**
	 * Sanitize the required-selection setting.
	 *
	 * @param mixed $input Submitted value.
	 * @return string
	 */
	public static function sanitize_required( mixed $input ): string {
		return 'no' === $input ? 'no' : 'yes';
	}

	/**
	 * Sanitize the dealer notice setting. Only an exact 'yes' turns it on.
	 *
	 * @param mixed $input Submitted value.
	 * @return string
	 */
	public static function sanitize_dealer_notice( mixed $input ): string {
		return 'yes' === $input ? 'yes' : 'no';
	}

	/**
	 * Sanitize a yes/no setting. Anything but "yes" is "no".
	 *
	 * @param mixed $input Raw input.
	 * @return string
	 */
	public static function sanitize_yes_no( mixed $input ): string {
		return 'yes' === $input ? 'yes' : 'no';
	}

	/**
	 * Sanitize the merchant's preferred dealer license numbers.
	 *
	 * @param mixed $input Submitted textarea value or stored list.
	 * @return array<int, string>
	 */
	public static function sanitize_preferred_licenses( mixed $input ): array {
		$raw      = is_string( $input ) ? sanitize_textarea_field( wp_unslash( $input ) ) : $input;
		$licenses = FFL_Bridge_Network::parse_license_list( $raw );

		$entered = is_string( $raw ) ? count( array_filter( (array) preg_split( '/[\s,;]+/', $raw ) ) ) : 0;
		if ( $entered > count( $licenses ) ) {
			add_settings_error(
				'ffl_bridge_preferred_licenses',
				'ffl_bridge_invalid_preferred_licenses',
				esc_html__( 'Some preferred dealer entries were removed because they were duplicates, over the limit, or not valid FFL license numbers.', 'ffl-bridge-for-woocommerce' ),
				'warning'
			);
		}

		return $licenses;
	}

	/**
	 * Sanitize selected WooCommerce product-category IDs.
	 *
	 * @param mixed $input Submitted values.
	 * @return array<int, int>
	 */
	/**
	 * Sanitize the store blocklist: one license number per line.
	 *
	 * @param mixed $input Raw textarea input.
	 * @return array<int, string>
	 */
	public static function sanitize_blocked_licenses( mixed $input ): array {
		$raw      = is_string( $input ) ? sanitize_textarea_field( wp_unslash( $input ) ) : $input;
		$licenses = FFL_Bridge_Network::parse_license_list( $raw, FFL_Bridge_Network::MAX_BLOCKED );

		$entered = is_string( $raw ) ? count( array_filter( (array) preg_split( '/[\s,;]+/', $raw ) ) ) : 0;
		if ( $entered > count( $licenses ) ) {
			add_settings_error(
				FFL_Bridge_Network::BLOCKLIST_OPTION,
				'ffl_bridge_invalid_blocked_licenses',
				esc_html__( 'Some blocked dealer entries were removed because they were duplicates, over the limit, or not valid FFL license numbers.', 'ffl-bridge-for-woocommerce' ),
				'warning'
			);
		}

		return $licenses;
	}

	/**
	 * Sanitize selected WooCommerce product-category IDs.
	 *
	 * @param mixed $input Submitted values.
	 * @return array<int, int>
	 */
	public static function sanitize_categories( mixed $input ): array {
		if ( ! is_array( $input ) ) {
			return array();
		}

		$ids = array_values( array_unique( array_filter( array_map( 'absint', $input ) ) ) );
		return array_values(
			array_filter(
				$ids,
				static fn ( int $term_id ): bool => term_exists( $term_id, 'product_cat' ) !== null
			)
		);
	}

	/**
	 * Load the local settings script only on this plugin's page.
	 *
	 * @param string $hook_suffix Current admin page hook.
	 * @return void
	 */
	public static function enqueue_assets( string $hook_suffix ): void {
		if ( 'woocommerce_page_' . self::PAGE_SLUG !== $hook_suffix ) {
			return;
		}

		wp_enqueue_script(
			'ffl-bridge-state-pricing',
			FFL_BRIDGE_PLUGIN_URL . 'assets/js/state-pricing.js',
			array(),
			FFL_BRIDGE_VERSION,
			true
		);
		wp_enqueue_script(
			'ffl-bridge-admin',
			FFL_BRIDGE_PLUGIN_URL . 'assets/js/admin.js',
			array(),
			FFL_BRIDGE_VERSION,
			true
		);
		wp_enqueue_style(
			'ffl-bridge-admin',
			FFL_BRIDGE_PLUGIN_URL . 'assets/css/admin.css',
			array(),
			FFL_BRIDGE_VERSION
		);
		wp_localize_script(
			'ffl-bridge-admin',
			'fflBridgeAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'ffl_bridge_admin' ),
				'testing' => esc_html__( 'Testing…', 'ffl-bridge-for-woocommerce' ),
				'failed'  => esc_html__( 'Connection test failed.', 'ffl-bridge-for-woocommerce' ),
			)
		);
	}

	/**
	 * Test the saved credential from WordPress, never from browser JavaScript.
	 *
	 * @return void
	 */
	public static function ajax_test_connection(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'You are not allowed to test this connection.', 'ffl-bridge-for-woocommerce' ) ), 403 );
		}

		if ( ! check_ajax_referer( 'ffl_bridge_admin', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => esc_html__( 'The security token expired. Reload the page and try again.', 'ffl-bridge-for-woocommerce' ) ), 403 );
		}

		$zip    = isset( $_POST['zip'] ) ? sanitize_text_field( wp_unslash( $_POST['zip'] ) ) : '';
		$radius = isset( $_POST['radius'] ) ? absint( wp_unslash( $_POST['radius'] ) ) : 0;
		$zip    = '' === $zip ? self::SAMPLE_ZIP : $zip;
		$radius = in_array( $radius, FFL_Bridge_API_Client::ALLOWED_RADII, true ) ? $radius : self::SAMPLE_RADIUS;

		$transfer = FFL_Bridge_API_Client::search_with_meta( $zip, $radius, 25, true, true );
		if ( is_wp_error( $transfer ) ) {
			wp_send_json_error( array( 'message' => self::connection_error_message( $transfer ) ), 400 );
		}

		// Count what hybrid mode would offer, using the same rules as checkout.
		// An older API without the unconfirmed tier needs one unfiltered search,
		// and only when no confirmed dealer exists.
		$resolved = FFL_Bridge_Network::resolve(
			$transfer,
			static fn () => FFL_Bridge_API_Client::search_with_meta( $zip, $radius, 25, false ),
			FFL_Bridge_Network::SCOPE_ALL,
			array(),
			true
		);
		$nearby   = FFL_Bridge_Network::OUTCOME_CONFIRMED === $resolved['outcome'] ? null : count( $resolved['dealers'] );

		wp_send_json_success( array( 'message' => self::connection_summary( $zip, $radius, $transfer, $nearby ) ) );
	}

	/**
	 * Explain a failed connection test to the store administrator.
	 *
	 * The API client keeps its messages short because shoppers can see them.
	 * Here the error code is mapped to text that says what to fix. Unknown
	 * codes fall back to the client message.
	 *
	 * @param WP_Error $error Error from the API client.
	 * @return string Plain text.
	 */
	public static function connection_error_message( WP_Error $error ): string {
		switch ( $error->get_error_code() ) {
			case 'ffl_bridge_not_configured':
				return __( 'Enter and save your FFL Bridge server API key (starts with ffl_live_), then test again.', 'ffl-bridge-for-woocommerce' );
			case 'ffl_bridge_api_unauthorized':
				// The API before EMAIL_NOT_VERIFIED also answers 401 for an
				// unverified account, so the text covers both cases.
				return __( 'FFL Bridge rejected this API key. Check that you pasted the full server key (starts with ffl_live_) and that it has not been revoked. If you just signed up, verify your account email first.', 'ffl-bridge-for-woocommerce' );
			case 'ffl_bridge_email_not_verified':
				return __( 'Verify the email address on your FFL Bridge account, then test again.', 'ffl-bridge-for-woocommerce' );
			case 'ffl_bridge_domain_not_allowed':
				return __( 'This server key has an allowed-domain list that does not include this site. Server keys do not need a domain. Remove the list or add this site\'s address, then test again.', 'ffl-bridge-for-woocommerce' );
			case 'ffl_bridge_key_scope_not_allowed':
				return __( 'This API key is not allowed to search dealers. Use a server key (starts with ffl_live_), not a browser key, then test again.', 'ffl-bridge-for-woocommerce' );
			case 'ffl_bridge_api_forbidden':
				return __( 'FFL Bridge refused this request. Check the API key and your FFL Bridge account, then test again.', 'ffl-bridge-for-woocommerce' );
			case 'ffl_bridge_api_limited':
				return __( 'FFL Bridge rate limit reached for this API key. Wait a few minutes, then test again.', 'ffl-bridge-for-woocommerce' );
			case 'ffl_bridge_api_unavailable':
				return __( 'Your server could not reach www.fflbridge.com, or FFL Bridge is temporarily unavailable. Check outbound HTTPS from this server, then test again.', 'ffl-bridge-for-woocommerce' );
			default:
				return $error->get_error_message();
		}
	}

	/**
	 * Describe a coverage check so the merchant can see how many dealers near
	 * a ZIP code accept transfers and how many are in the verified network.
	 *
	 * @param string               $zip Checked ZIP code.
	 * @param int                  $radius Checked radius.
	 * @param array<string, mixed> $transfer Transfer-accepting search result with metadata.
	 * @param int|null             $nearby Unfiltered result count, when it was checked.
	 * @return string
	 */
	public static function connection_summary( string $zip, int $radius, array $transfer, ?int $nearby ): string {
		$dealers = $transfer['dealers'];
		$counts  = FFL_Bridge_Network::count_by_network( $dealers );
		$parts   = array( __( 'Connection successful.', 'ffl-bridge-for-woocommerce' ) );

		if ( $counts[ FFL_Bridge_Network::NETWORK_UNKNOWN ] > 0 ) {
			$parts[] = sprintf(
				/* translators: 1: ZIP code, 2: radius in miles, 3: result count. */
				__( 'Within %2$d miles of %1$s: %3$d dealers listed as accepting transfers. The API did not report checkout-network status, so each dealer is checked when the shopper selects it.', 'ffl-bridge-for-woocommerce' ),
				$zip,
				$radius,
				count( $dealers )
			);
		} else {
			$parts[] = sprintf(
				/* translators: 1: ZIP code, 2: radius in miles, 3: transfer-accepting result count, 4: verified checkout network count. */
				__( 'Within %2$d miles of %1$s: %3$d dealers listed as accepting transfers, %4$d in the verified checkout network.', 'ffl-bridge-for-woocommerce' ),
				$zip,
				$radius,
				count( $dealers ),
				$counts[ FFL_Bridge_Network::NETWORK_VERIFIED ]
			);
		}

		$coverage = $transfer['coverage'] ?? null;
		if ( is_array( $coverage ) && isset( $coverage['dealers_in_radius'], $coverage['accepting_transfers'], $coverage['checkout_eligible'], $coverage['transfer_declined'] ) ) {
			$parts[] = sprintf(
				/* translators: 1: ATF-listed dealers in the area, 2: dealers that confirmed transfers, 3: dealers verified for checkout, 4: dealers that declined transfers. */
				__( 'FFL Bridge coverage for this area: %1$d ATF-listed dealers, %2$d confirmed transfers, %3$d verified for checkout, %4$d declined transfers.', 'ffl-bridge-for-woocommerce' ),
				$coverage['dealers_in_radius'],
				$coverage['accepting_transfers'],
				$coverage['checkout_eligible'],
				$coverage['transfer_declined']
			);
		} elseif ( is_array( $coverage ) && isset( $coverage['dealers_in_radius'] ) ) {
			$parts[] = sprintf(
				/* translators: %d: number of licensed dealers in the area. */
				__( 'FFL Bridge reports %d licensed dealers in this area.', 'ffl-bridge-for-woocommerce' ),
				$coverage['dealers_in_radius']
			);
		}

		$reason_message = $transfer['reason_message'] ?? '';
		if ( is_string( $reason_message ) && '' !== $reason_message ) {
			/* translators: %s: explanation from the FFL Bridge API. */
			$parts[] = sprintf( __( 'FFL Bridge says: %s', 'ffl-bridge-for-woocommerce' ), $reason_message );
		}

		if ( null !== $nearby ) {
			$parts[] = sprintf(
				/* translators: %d: number of nearby listed dealers. */
				__( 'Shoppers here cannot select a confirmed dealer. %d nearby dealers could be offered as unconfirmed in hybrid dealer selection.', 'ffl-bridge-for-woocommerce' ),
				$nearby
			);
		}

		return implode( ' ', $parts );
	}

	/**
	 * Render a yes/no checkbox row. The hidden field saves an unchecked box as no.
	 *
	 * @param string $option Option name.
	 * @param string $label Row label.
	 * @param string $checkbox Checkbox text.
	 * @param string $description Help text.
	 * @return void
	 */
	private static function render_toggle_row( string $option, string $label, string $checkbox, string $description ): void {
		?>
		<tr>
			<th scope="row"><?php echo esc_html( $label ); ?></th>
			<td>
				<input type="hidden" name="<?php echo esc_attr( $option ); ?>" value="no">
				<label><input type="checkbox" id="<?php echo esc_attr( $option ); ?>" name="<?php echo esc_attr( $option ); ?>" value="yes" <?php checked( 'yes', self::sanitize_yes_no( get_option( $option, 'no' ) ) ); ?>> <?php echo esc_html( $checkbox ); ?></label>
				<p class="description"><?php echo esc_html( $description ); ?></p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render the optional feature rows, each off by default.
	 *
	 * @return void
	 */
	private static function render_optional_rows(): void {
		self::render_rule_rows(
			get_terms(
				array(
					'taxonomy'   => 'product_cat',
					'hide_empty' => false,
				)
			)
		);
		self::render_toggle_row(
			FFL_Bridge_Rules::PO_BOX_OPTION,
			__( 'PO Boxes on dealer orders', 'ffl-bridge-for-woocommerce' ),
			__( 'Block PO Box billing and shipping addresses on dealer orders', 'ffl-bridge-for-woocommerce' ),
			__( 'Applies to orders with an item that uses the dealer step. Shoppers are asked for a street address. Private mailboxes (PMB) are not treated as PO Boxes.', 'ffl-bridge-for-woocommerce' )
		);
		self::render_toggle_row(
			FFL_Bridge_Rules::NAME_MATCH_OPTION,
			__( 'Name match on dealer orders', 'ffl-bridge-for-woocommerce' ),
			__( 'Require the shipping name to match the billing name on dealer orders', 'ffl-bridge-for-woocommerce' ),
			__( 'Applies when the shopper enters a separate shipping address. Case, spacing, and punctuation are ignored. It compares names only; it does not verify identity.', 'ffl-bridge-for-woocommerce' )
		);
		self::render_toggle_row(
			FFL_Bridge_Split::OPTION,
			__( 'Split mixed carts', 'ffl-bridge-for-woocommerce' ),
			__( 'Ship dealer items to the dealer and other items to the customer', 'ffl-bridge-for-woocommerce' ),
			__( 'When a cart has items that use the dealer step and items that do not, checkout shows two shipments, each rated by your shipping methods: "Ships to your transfer dealer" (rated to the selected dealer\'s address) and "Ships to you" (the customer\'s address). The order keeps the customer\'s shipping address, records the dealer on the dealer shipment\'s shipping line, and shows the split on the order screen.', 'ffl-bridge-for-woocommerce' )
		);
		self::render_toggle_row(
			FFL_Bridge_Checkout::MAP_OPTION,
			__( 'Dealer map', 'ffl-bridge-for-woocommerce' ),
			__( 'Show dealer search results on a map', 'ffl-bridge-for-woocommerce' ),
			__( 'The map appears above the dealer list in classic and block checkout. Map images load in the shopper\'s browser from OpenStreetMap (tile.openstreetmap.org), which receives the shopper\'s IP address and the map area shown. Add this to your privacy policy before turning it on.', 'ffl-bridge-for-woocommerce' )
		);
	}

	/**
	 * Render the ammunition and state rule rows.
	 *
	 * @param array<int, WP_Term>|WP_Error $categories Product categories.
	 * @return void
	 */
	private static function render_rule_rows( mixed $categories ): void {
		$categories  = is_array( $categories ) ? $categories : array();
		$ammo        = self::sanitize_categories( get_option( FFL_Bridge_Rules::AMMO_CATEGORIES_OPTION, array() ) );
		$ammo_states = FFL_Bridge_Rules::get_ammo_dealer_states();
		$rules       = FFL_Bridge_Rules::get_rules();
		$rows        = min( FFL_Bridge_Rules::MAX_RULES, count( $rules ) + 3 );
		$applies     = array(
			'firearms' => __( 'Products that use the dealer step', 'ffl-bridge-for-woocommerce' ),
			'ammo'     => __( 'Ammunition (categories above)', 'ffl-bridge-for-woocommerce' ),
			'all'      => __( 'All products', 'ffl-bridge-for-woocommerce' ),
		);
		?>
		<tr>
			<th scope="row"><?php echo esc_html__( 'Ammunition categories', 'ffl-bridge-for-woocommerce' ); ?></th>
			<td>
				<fieldset>
					<legend class="screen-reader-text"><?php echo esc_html__( 'Ammunition categories', 'ffl-bridge-for-woocommerce' ); ?></legend>
					<input type="hidden" name="<?php echo esc_attr( FFL_Bridge_Rules::AMMO_CATEGORIES_OPTION ); ?>[]" value="0">
					<?php foreach ( $categories as $category ) : ?>
						<label><input type="checkbox" name="<?php echo esc_attr( FFL_Bridge_Rules::AMMO_CATEGORIES_OPTION ); ?>[]" value="<?php echo esc_attr( (string) $category->term_id ); ?>" <?php checked( in_array( (int) $category->term_id, $ammo, true ) ); ?>> <?php echo esc_html( $category->name ); ?></label><br>
					<?php endforeach; ?>
				</fieldset>
				<p class="description"><?php echo esc_html__( 'Used only by the ammunition settings below. Leave all unchecked if you do not use them.', 'ffl-bridge-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><label for="ffl_bridge_ammo_ffl_states"><?php echo esc_html__( 'Ammunition ships to a dealer in these states', 'ffl-bridge-for-woocommerce' ); ?></label></th>
			<td>
				<input type="text" id="ffl_bridge_ammo_ffl_states" name="<?php echo esc_attr( FFL_Bridge_Rules::AMMO_STATES_OPTION ); ?>" class="regular-text" value="<?php echo esc_attr( implode( ', ', $ammo_states ) ); ?>" placeholder="<?php echo esc_attr__( 'Two-letter codes, for example XX, YY', 'ffl-bridge-for-woocommerce' ); ?>" spellcheck="false">
				<p class="description"><?php echo esc_html__( 'When ammunition ships to a state you list, the shopper must choose a transfer dealer, as for any dealer order. Empty by default; the plugin does not supply this list.', 'ffl-bridge-for-woocommerce' ); ?></p>
			</td>
		</tr>
		<tr>
			<th scope="row"><?php echo esc_html__( 'State shipping rules', 'ffl-bridge-for-woocommerce' ); ?></th>
			<td>
				<table class="widefat ffl-bridge-rules-table">
					<thead>
						<tr>
							<th scope="col"><?php echo esc_html__( 'Products', 'ffl-bridge-for-woocommerce' ); ?></th>
							<th scope="col"><?php echo esc_html__( 'States', 'ffl-bridge-for-woocommerce' ); ?></th>
							<th scope="col"><?php echo esc_html__( 'Message shown to the shopper (optional)', 'ffl-bridge-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php for ( $i = 0; $i < $rows; $i++ ) : ?>
							<?php
							$rule  = $rules[ $i ] ?? array(
								'applies_to' => '',
								'states'     => array(),
								'message'    => '',
								'category'   => 0,
							);
							$value = 'category' === $rule['applies_to'] ? 'category:' . $rule['category'] : $rule['applies_to'];
							$name  = FFL_Bridge_Rules::RULES_OPTION . '[' . $i . ']';
							?>
							<tr>
								<td>
									<label class="ffl-rule-label" for="ffl-bridge-rule-<?php echo esc_attr( (string) $i ); ?>"><?php echo esc_html__( 'Products', 'ffl-bridge-for-woocommerce' ); ?></label>
									<select id="ffl-bridge-rule-<?php echo esc_attr( (string) $i ); ?>" name="<?php echo esc_attr( $name ); ?>[applies_to]">
										<option value=""><?php echo esc_html__( 'No rule', 'ffl-bridge-for-woocommerce' ); ?></option>
										<?php foreach ( $applies as $key => $label ) : ?>
											<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $value, $key ); ?>><?php echo esc_html( $label ); ?></option>
										<?php endforeach; ?>
										<?php foreach ( $categories as $category ) : ?>
											<option value="<?php echo esc_attr( 'category:' . $category->term_id ); ?>" <?php selected( $value, 'category:' . $category->term_id ); ?>>
												<?php
												/* translators: %s: product category name. */
												echo esc_html( sprintf( __( 'Category: %s', 'ffl-bridge-for-woocommerce' ), $category->name ) );
												?>
											</option>
										<?php endforeach; ?>
									</select>
								</td>
								<td>
									<label>
										<span class="ffl-rule-label"><?php echo esc_html__( 'States', 'ffl-bridge-for-woocommerce' ); ?></span>
										<input type="text" name="<?php echo esc_attr( $name ); ?>[states]" value="<?php echo esc_attr( implode( ', ', $rule['states'] ) ); ?>" size="14" spellcheck="false" aria-label="<?php echo esc_attr__( 'States', 'ffl-bridge-for-woocommerce' ); ?>">
									</label>
								</td>
								<td>
									<label>
										<span class="ffl-rule-label"><?php echo esc_html__( 'Message shown to the shopper (optional)', 'ffl-bridge-for-woocommerce' ); ?></span>
										<input type="text" name="<?php echo esc_attr( $name ); ?>[message]" value="<?php echo esc_attr( $rule['message'] ); ?>" class="regular-text" maxlength="300" aria-label="<?php echo esc_attr__( 'Message', 'ffl-bridge-for-woocommerce' ); ?>">
									</label>
								</td>
							</tr>
						<?php endfor; ?>
					</tbody>
				</table>
				<p class="description">
					<?php
					echo esc_html(
						sprintf(
							/* translators: %d: maximum number of rules. */
							__( 'Block checkout when listed products ship to a listed state (up to %d rules; save to get more rows). A rule matches the shopper\'s shipping address, or billing address when there is no separate shipping address, and for products that use the dealer step also the selected dealer\'s state. Use %%s in the message for the state code. Without a message, shoppers see: "This store does not ship some items in your cart to XX. Remove them or use a different shipping address." Rules apply to United States addresses only and are checked again on the server when the order is placed.', 'ffl-bridge-for-woocommerce' ),
							FFL_Bridge_Rules::MAX_RULES
						)
					);
					?>
				</p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Render the settings page.
	 *
	 * @return void
	 */
	public static function settings_page(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( esc_html__( 'You are not allowed to manage these settings.', 'ffl-bridge-for-woocommerce' ) );
		}

		$theme               = self::sanitize_theme( get_option( 'ffl_bridge_theme', 'light' ) );
		$required            = self::sanitize_required( get_option( 'ffl_bridge_required', 'yes' ) );
		$selected_categories = self::sanitize_categories( get_option( 'ffl_bridge_categories', array() ) );
		$result_scope        = FFL_Bridge_Network::get_result_scope();
		$preferred_licenses  = FFL_Bridge_Network::get_preferred_licenses();
		$blocked_licenses    = FFL_Bridge_Network::get_blocked_licenses();
		$store_license       = FFL_Bridge_Network::normalize_license( (string) get_option( FFL_Bridge_Store_Pickup::LICENSE_OPTION, '' ) );
		$store_zip           = FFL_Bridge_Store_Pickup::sanitize_store_zip( get_option( FFL_Bridge_Store_Pickup::ZIP_OPTION, '' ) );
		$store_dealer        = FFL_Bridge_Store_Pickup::store_dealer();
		$dealer_mode         = FFL_Bridge_Network::get_dealer_mode();
		$license_email       = FFL_Bridge_Followup::sanitize_email_setting( get_option( FFL_Bridge_Followup::EMAIL_OPTION, '' ) );
		$license_fax         = FFL_Bridge_Followup::contact_fax();
		$dealer_notice       = self::sanitize_dealer_notice( get_option( FFL_Bridge_Checkout::DEALER_NOTICE_OPTION, 'no' ) );
		$ship_to_dealer      = self::sanitize_yes_no( get_option( FFL_Bridge_Ship_To_Dealer::OPTION, 'no' ) );
		$last_dealer         = self::sanitize_yes_no( get_option( FFL_Bridge_Last_Dealer::OPTION, 'no' ) );
		$name_filter         = self::sanitize_yes_no( get_option( FFL_Bridge_Checkout::NAME_FILTER_OPTION, 'no' ) );
		$coverage_log        = FFL_Bridge_Coverage::get_log();
		$constant_key        = defined( 'FFL_BRIDGE_API_KEY' );
		$key_suffix          = FFL_Bridge_API_Client::get_key_suffix();
		$constant_base_url   = defined( 'FFL_BRIDGE_API_BASE_URL' );
		$saved_base_url      = FFL_Bridge_API_Client::normalize_api_base_url( get_option( FFL_Bridge_API_Client::API_BASE_URL_OPTION, '' ) );
		$active_base_url     = FFL_Bridge_API_Client::get_api_base_url();
		$categories          = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);
		?>
	<div class="wrap" id="ffl-settings">
		<header class="ffl-masthead">
			<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 459 128" role="img" aria-label="FFL Bridge">
				<g transform="translate(8 8) scale(.875)">
					<path d="M52 18H30c-7.7 0-14 6.3-14 14v64c0 7.7 6.3 14 14 14h22" fill="none" stroke="#C79A48" stroke-width="10" stroke-linecap="square" stroke-linejoin="round"/>
					<path d="M76 18h22c7.7 0 14 6.3 14 14v64c0 7.7-6.3 14-14 14H76" fill="none" stroke="#F4F1EA" stroke-width="10" stroke-linecap="square" stroke-linejoin="round"/>
					<path d="M16 64h48" stroke="#C79A48" stroke-width="6"/>
					<path d="M64 64h48" stroke="#F4F1EA" stroke-width="6"/>
					<path d="M31 55h18v18H31z" fill="#C79A48"/>
					<path d="M79 55h18v18H79z" fill="#F4F1EA"/>
				</g>
				<g transform="translate(144 86) scale(0.058 -0.058)" fill="#F4F1EA" stroke="#F4F1EA" stroke-width="24" stroke-linejoin="round"><path d="M92 0V710H538V626H178V388H520V306H178V0Z" transform="translate(0 0)"/><path d="M92 0V710H538V626H178V388H520V306H178V0Z" transform="translate(612 0)"/><path d="M92 0V710H178V84H533V0Z" transform="translate(1224 0)"/></g>
				<g transform="translate(265.908 86) scale(0.058 -0.058)" fill="#F4F1EA"><path d="M92 0V710H336Q462 710 525.0 664.0Q588 618 588 519Q588 459 554.5 418.5Q521 378 462 367Q535 357 576.5 310.5Q618 264 618 195Q618 98 555.0 49.0Q492 0 376 0ZM178 403H336Q414 403 456.0 432.5Q498 462 498 515Q498 626 336 626H178ZM178 84H376Q449 84 488.5 114.0Q528 144 528 200Q528 256 488.5 287.5Q449 319 376 319H178Z" transform="translate(0 0)"/><path d="M80 0V530H154L157 432Q184 530 283 530H335V450H284Q164 450 164 320V0Z" transform="translate(686 0)"/><path d="M80 0V530H164V0ZM78 613V711H166V613Z" transform="translate(1071 0)"/><path d="M268 -12Q199 -12 148.5 22.0Q98 56 71.0 118.0Q44 180 44 265Q44 350 71.0 412.0Q98 474 148.5 508.0Q199 542 268 542Q321 542 365.0 519.5Q409 497 431 456V710H515V0H439L436 80Q414 37 369.0 12.5Q324 -12 268 -12ZM285 68Q356 68 393.5 121.0Q431 174 431 265Q431 357 393.5 409.5Q356 462 285 462Q215 462 173.5 409.5Q132 357 132 265Q132 174 173.5 121.0Q215 68 285 68Z" transform="translate(1321 0)"/><path d="M281 -162Q196 -162 136.0 -120.0Q76 -78 59 -8L147 -2Q159 -39 189.5 -60.5Q220 -82 281 -82Q353 -82 391.5 -53.0Q430 -24 430 34V120Q411 78 369.0 53.0Q327 28 275 28Q208 28 155.5 61.0Q103 94 73.5 152.0Q44 210 44 285Q44 361 73.0 418.5Q102 476 153.5 509.0Q205 542 271 542Q327 542 371.5 516.0Q416 490 434 446V530H514V36Q514 -57 452.5 -109.5Q391 -162 281 -162ZM279 108Q347 108 388.0 155.5Q429 203 430 285Q432 367 390.0 414.5Q348 462 279 462Q209 462 170.5 414.5Q132 367 132 285Q132 203 171.5 155.5Q211 108 279 108Z" transform="translate(1922 0)"/><path d="M287 -12Q212 -12 157.5 22.0Q103 56 73.5 118.5Q44 181 44 265Q44 349 73.5 411.0Q103 473 156.5 507.5Q210 542 283 542Q352 542 405.0 509.5Q458 477 487.5 415.0Q517 353 517 264V239H132Q137 154 177.5 111.0Q218 68 287 68Q339 68 372.5 92.5Q406 117 419 157L509 150Q488 79 429.5 33.5Q371 -12 287 -12ZM132 313H425Q419 390 380.5 426.0Q342 462 283 462Q222 462 182.5 424.5Q143 387 132 313Z" transform="translate(2522 0)"/></g>
			</svg>
			<div>
				<h1><?php echo esc_html__( 'FFL Bridge Settings', 'ffl-bridge-for-woocommerce' ); ?></h1>
				<p><?php echo esc_html__( 'Manage dealer selection, shipping rules and state pricing for WooCommerce.', 'ffl-bridge-for-woocommerce' ); ?></p>
			</div>
		</header>
		<hr class="wp-header-end">
		<nav aria-label="<?php echo esc_attr__( 'FFL Bridge settings sections', 'ffl-bridge-for-woocommerce' ); ?>">
			<a href="#ffl-connection"><?php echo esc_html__( 'Connection', 'ffl-bridge-for-woocommerce' ); ?></a>
			<a href="#ffl-dealers"><?php echo esc_html__( 'Dealer selection', 'ffl-bridge-for-woocommerce' ); ?></a>
			<a href="#ffl-network"><?php echo esc_html__( 'Dealer network', 'ffl-bridge-for-woocommerce' ); ?></a>
			<a href="#ffl-features"><?php echo esc_html__( 'Checkout features', 'ffl-bridge-for-woocommerce' ); ?></a>
			<a href="#ffl-pricing"><?php echo esc_html__( 'State pricing', 'ffl-bridge-for-woocommerce' ); ?></a>
			<a href="#ffl-diagnostics"><?php echo esc_html__( 'Diagnostics', 'ffl-bridge-for-woocommerce' ); ?></a>
		</nav>
		<?php settings_errors(); ?>
		<form method="post" action="options.php">
			<?php settings_fields( 'ffl_bridge_settings' ); ?>
			<section class="ffl-card" id="ffl-connection">
				<h2><?php echo esc_html__( 'API and connection', 'ffl-bridge-for-woocommerce' ); ?></h2>
				<p><?php echo esc_html__( 'FFL Bridge records a server-verified transfer-dealer selection on the WooCommerce order. It can also use that dealer as the shipping address (see the setting below). It does not replace merchant compliance checks.', 'ffl-bridge-for-woocommerce' ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ffl_bridge_api_key"><?php echo esc_html__( 'API key', 'ffl-bridge-for-woocommerce' ); ?></label></th>
						<td>
							<input
								type="password"
								id="ffl_bridge_api_key"
								name="ffl_bridge_api_key"
								value=""
								class="regular-text"
								placeholder="<?php echo '' !== $key_suffix ? esc_attr( 'Saved key ending in ' . $key_suffix ) : esc_attr( 'ffl_live_…' ); ?>"
								autocomplete="new-password"
								spellcheck="false"
								<?php disabled( $constant_key ); ?>
							>
							<p class="description">
								<?php if ( $constant_key ) : ?>
									<?php echo esc_html__( 'The FFL_BRIDGE_API_KEY constant in wp-config.php is active. Remove or replace it there.', 'ffl-bridge-for-woocommerce' ); ?>
								<?php else : ?>
									<?php echo wp_kses_post( __( 'Leave blank to keep the saved key. For stronger separation, define <code>FFL_BRIDGE_API_KEY</code> in <code>wp-config.php</code>.', 'ffl-bridge-for-woocommerce' ) ); ?>
								<?php endif; ?>
							</p>
							<?php if ( ! $constant_key && '' !== $key_suffix ) : ?>
								<label><input type="checkbox" name="ffl_bridge_remove_api_key" value="1"> <?php echo esc_html__( 'Remove the saved API key', 'ffl-bridge-for-woocommerce' ); ?></label>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffl_bridge_api_base_url"><?php echo esc_html__( 'FFL Bridge API base URL', 'ffl-bridge-for-woocommerce' ); ?></label></th>
						<td>
							<input
								type="url"
								id="ffl_bridge_api_base_url"
								name="ffl_bridge_api_base_url"
								value="<?php echo esc_attr( $saved_base_url ); ?>"
								class="regular-text code"
								placeholder="<?php echo esc_attr( FFL_Bridge_API_Client::DEFAULT_API_BASE_URL ); ?>"
								spellcheck="false"
								<?php disabled( $constant_base_url ); ?>
							>
							<p class="description">
								<?php if ( $constant_base_url ) : ?>
									<?php echo esc_html__( 'The FFL_BRIDGE_API_BASE_URL constant in wp-config.php is defined, so this field is overridden. Remove or replace it there.', 'ffl-bridge-for-woocommerce' ); ?>
								<?php else : ?>
									<?php echo wp_kses_post( __( 'Most stores should leave this blank to use the default, <code>https://www.fflbridge.com/api/v1</code>. Only change it to test against an FFL Bridge preview or staging server. HTTPS is required. <code>FFL_BRIDGE_API_BASE_URL</code> in <code>wp-config.php</code> or the <code>ffl_bridge_api_base_url</code> filter overrides the saved value.', 'ffl-bridge-for-woocommerce' ) ); ?>
								<?php endif; ?>
							</p>
							<?php if ( FFL_Bridge_API_Client::DEFAULT_API_BASE_URL !== $active_base_url ) : ?>
								<p class="description">
									<?php
									/* translators: %s: API base URL in use. */
									echo esc_html( sprintf( __( 'Requests currently go to %s.', 'ffl-bridge-for-woocommerce' ), $active_base_url ) );
									?>
								</p>
							<?php endif; ?>
						</td>
					</tr>
				</table>
			</section>
			<section class="ffl-card" id="ffl-dealers">
				<h2><?php echo esc_html__( 'Dealer selection', 'ffl-bridge-for-woocommerce' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ffl_bridge_theme"><?php echo esc_html__( 'Checkout theme', 'ffl-bridge-for-woocommerce' ); ?></label></th>
						<td>
							<select id="ffl_bridge_theme" name="ffl_bridge_theme">
								<option value="light" <?php selected( $theme, 'light' ); ?>><?php echo esc_html__( 'Light', 'ffl-bridge-for-woocommerce' ); ?></option>
								<option value="dark" <?php selected( $theme, 'dark' ); ?>><?php echo esc_html__( 'Dark', 'ffl-bridge-for-woocommerce' ); ?></option>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffl_bridge_required"><?php echo esc_html__( 'Require a selection', 'ffl-bridge-for-woocommerce' ); ?></label></th>
						<td>
							<select id="ffl_bridge_required" name="ffl_bridge_required">
								<option value="yes" <?php selected( $required, 'yes' ); ?>><?php echo esc_html__( 'Yes, block checkout', 'ffl-bridge-for-woocommerce' ); ?></option>
								<option value="no" <?php selected( $required, 'no' ); ?>><?php echo esc_html__( 'No, selection is optional', 'ffl-bridge-for-woocommerce' ); ?></option>
							</select>
							<p class="description"><?php echo esc_html__( 'A required checkout fails closed if the API is unavailable or the saved dealer can no longer be verified. It also blocks shoppers who have no verified checkout network dealer nearby, so run the connection test below to check coverage before requiring a selection.', 'ffl-bridge-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffl_bridge_result_scope"><?php echo esc_html__( 'Dealers shown at checkout', 'ffl-bridge-for-woocommerce' ); ?></label></th>
						<td>
							<select id="ffl_bridge_result_scope" name="ffl_bridge_result_scope">
								<option value="<?php echo esc_attr( FFL_Bridge_Network::SCOPE_ALL ); ?>" <?php selected( $result_scope, FFL_Bridge_Network::SCOPE_ALL ); ?>><?php echo esc_html__( 'Verified network first, plus labeled directory listings', 'ffl-bridge-for-woocommerce' ); ?></option>
								<option value="<?php echo esc_attr( FFL_Bridge_Network::SCOPE_VERIFIED ); ?>" <?php selected( $result_scope, FFL_Bridge_Network::SCOPE_VERIFIED ); ?>><?php echo esc_html__( 'Verified checkout network only', 'ffl-bridge-for-woocommerce' ); ?></option>
							</select>
							<p class="description"><?php echo esc_html__( 'Directory listings are labeled "Directory listing only" and have no select button. Hiding them keeps results short but may leave shoppers with no visible dealers where the verified network is still small. "Verified checkout network only" also turns off hybrid selection.', 'ffl-bridge-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffl_bridge_dealer_mode"><?php echo esc_html__( 'Dealer selection', 'ffl-bridge-for-woocommerce' ); ?></label></th>
						<td>
							<select id="ffl_bridge_dealer_mode" name="ffl_bridge_dealer_mode">
								<option value="hybrid" <?php selected( $dealer_mode, FFL_Bridge_Network::MODE_HYBRID ); ?>><?php echo esc_html__( 'Hybrid: confirmed dealers first, plus nearby dealers with license follow-up (recommended)', 'ffl-bridge-for-woocommerce' ); ?></option>
								<option value="confirmed_only" <?php selected( $dealer_mode, FFL_Bridge_Network::MODE_CONFIRMED_ONLY ); ?>><?php echo esc_html__( 'Confirmed dealers only', 'ffl-bridge-for-woocommerce' ); ?></option>
							</select>
							<p class="description"><?php echo esc_html__( 'Hybrid lists dealers in the verified checkout network first, then nearby ATF-listed dealers labeled "License not verified" or "Transfer not confirmed". Shoppers can select any of them, so checkout is never empty when network coverage is thin. After choosing an unconfirmed dealer, the shopper is asked to have the dealer send the store a license copy, and the order is marked for follow-up. Dealers that declined transfers are never shown. Confirmed dealers only lets shoppers select verified network dealers alone.', 'ffl-bridge-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffl_bridge_ship_to_dealer"><?php echo esc_html__( 'Use the chosen dealer as the shipping address', 'ffl-bridge-for-woocommerce' ); ?></label></th>
						<td>
							<select id="ffl_bridge_ship_to_dealer" name="ffl_bridge_ship_to_dealer">
								<option value="yes" <?php selected( $ship_to_dealer, 'yes' ); ?>><?php echo esc_html__( 'Yes, ship orders that need a dealer to the dealer', 'ffl-bridge-for-woocommerce' ); ?></option>
								<option value="no" <?php selected( $ship_to_dealer, 'no' ); ?>><?php echo esc_html__( 'No, keep the shopper\'s shipping address', 'ffl-bridge-for-woocommerce' ); ?></option>
							</select>
							<p class="description"><?php echo esc_html__( 'When on, selecting a dealer fills the shipping address with the dealer\'s premises address and name, on classic and Block checkout, and the shipping fields stay locked to it. When the order is placed, the shipping address is set again from the dealer record FFL Bridge returns, so an address changed in the browser is not used. Shipping rates use the dealer address. The shipping first and last name stay the shopper\'s, and billing is not changed. In a cart with both items that need a dealer and items that do not, the whole order ships to the dealer. Carts without an item that needs a dealer are not affected.', 'ffl-bridge-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffl_bridge_name_filter"><?php echo esc_html__( 'Let shoppers search dealers by name', 'ffl-bridge-for-woocommerce' ); ?></label></th>
						<td>
							<select id="ffl_bridge_name_filter" name="ffl_bridge_name_filter">
								<option value="yes" <?php selected( $name_filter, 'yes' ); ?>><?php echo esc_html__( 'Yes, show an optional dealer name box', 'ffl-bridge-for-woocommerce' ); ?></option>
								<option value="no" <?php selected( $name_filter, 'no' ); ?>><?php echo esc_html__( 'No, ZIP code and radius only', 'ffl-bridge-for-woocommerce' ); ?></option>
							</select>
							<p class="description"><?php echo esc_html__( 'Adds an optional "Dealer name" box to the dealer picker. It narrows the ZIP code search to dealers whose name or license name contains the text, and is sent to FFL Bridge with the search.', 'ffl-bridge-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffl_bridge_last_dealer_first"><?php echo esc_html__( 'List a returning customer\'s last dealer first', 'ffl-bridge-for-woocommerce' ); ?></label></th>
						<td>
							<select id="ffl_bridge_last_dealer_first" name="ffl_bridge_last_dealer_first">
								<option value="yes" <?php selected( $last_dealer, 'yes' ); ?>><?php echo esc_html__( 'Yes', 'ffl-bridge-for-woocommerce' ); ?></option>
								<option value="no" <?php selected( $last_dealer, 'no' ); ?>><?php echo esc_html__( 'No', 'ffl-bridge-for-woocommerce' ); ?></option>
							</select>
							<p class="description"><?php echo esc_html__( 'For logged-in customers, saves the FFL Bridge ID of the dealer on their last order in their account on this site, and lists that dealer first, labeled "Your last dealer", when it is in their next search results. Nothing is saved for guests and nothing extra is sent to FFL Bridge. The WordPress personal data export and erase tools include it.', 'ffl-bridge-for-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
			</section>
			<section class="ffl-card" id="ffl-network">
				<h2><?php echo esc_html__( 'Dealer network and licenses', 'ffl-bridge-for-woocommerce' ); ?></h2>
				<details>
					<summary><?php echo esc_html__( 'Public directory and verified checkout network', 'ffl-bridge-for-woocommerce' ); ?></summary>
					<p><?php echo esc_html__( 'Dealer search covers the public FFL directory, built from ATF listings (roughly 77,000 active licenses). Only dealers in the verified checkout network can be selected at checkout. A dealer joins that network when FFL Bridge has a current, verified license copy on file and the dealer accepts transfers. Directory-only dealers can be shown for reference but cannot be selected.', 'ffl-bridge-for-woocommerce' ); ?></p>
				</details>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="ffl_bridge_license_email"><?php echo esc_html__( 'License copy email', 'ffl-bridge-for-woocommerce' ); ?></label></th>
						<td>
							<input type="email" id="ffl_bridge_license_email" name="ffl_bridge_license_email" class="regular-text" value="<?php echo esc_attr( $license_email ); ?>" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email', '' ) ); ?>">
							<p class="description"><?php echo esc_html__( 'Where shoppers ask their dealer to email a license copy. Leave blank to use the site admin email.', 'ffl-bridge-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffl_bridge_send_dealer_email"><?php echo esc_html__( 'Email the selected dealer when an order is placed', 'ffl-bridge-for-woocommerce' ); ?></label></th>
						<td>
							<select id="ffl_bridge_send_dealer_email" name="ffl_bridge_send_dealer_email">
								<option value="no" <?php selected( $dealer_notice, 'no' ); ?>><?php echo esc_html__( 'No, do not send (default)', 'ffl-bridge-for-woocommerce' ); ?></option>
								<option value="yes" <?php selected( $dealer_notice, 'yes' ); ?>><?php echo esc_html__( 'Yes, ask FFL Bridge to email the dealer', 'ffl-bridge-for-woocommerce' ); ?></option>
							</select>
							<p class="description"><?php echo esc_html__( 'Off by default. When on, after an order with a verified dealer is placed, this site sends the shopper name, email address, and order number to FFL Bridge so FFL Bridge can email the dealer about the incoming transfer. FFL Bridge only emails dealers that already have an email address on file. This plugin never emails dealers itself, FFL Bridge does not email the shopper, and WooCommerce order emails are unchanged. If the notice fails, the order is not affected and a note is added to it. You can leave this off.', 'ffl-bridge-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffl_bridge_license_fax"><?php echo esc_html__( 'License copy fax (optional)', 'ffl-bridge-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="ffl_bridge_license_fax" name="ffl_bridge_license_fax" class="regular-text" value="<?php echo esc_attr( $license_fax ); ?>" inputmode="tel" autocomplete="off">
							<p class="description"><?php echo esc_html__( 'Shown to shoppers as a second way for the dealer to send the license copy.', 'ffl-bridge-for-woocommerce' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffl_bridge_preferred_licenses"><?php echo esc_html__( 'Store preferred dealers', 'ffl-bridge-for-woocommerce' ); ?></label></th>
						<td>
							<textarea id="ffl_bridge_preferred_licenses" name="ffl_bridge_preferred_licenses" rows="5" cols="40" class="code" spellcheck="false"><?php echo esc_textarea( implode( "\n", $preferred_licenses ) ); ?></textarea>
							<p class="description">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %d: maximum number of preferred dealers. */
										__( 'One FFL license number per line, with or without dashes (up to %d). Matching dealers are labeled "Store preferred dealer" and listed first when they appear in a shopper\'s search. This list stays on your site. A preferred dealer can only be selected after FFL Bridge verifies it for the checkout network; until then it appears as a directory listing.', 'ffl-bridge-for-woocommerce' ),
										FFL_Bridge_Network::MAX_PREFERRED
									)
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffl_bridge_store_license"><?php echo esc_html__( 'Store FFL for in-store pickup (optional)', 'ffl-bridge-for-woocommerce' ); ?></label></th>
						<td>
							<input type="text" id="ffl_bridge_store_license" name="ffl_bridge_store_license" class="regular-text code" value="<?php echo esc_attr( $store_license ); ?>" placeholder="1-23-456-78-9A-01234" spellcheck="false" autocomplete="off">
							<p>
								<label for="ffl_bridge_store_zip"><?php echo esc_html__( 'Store premises ZIP code', 'ffl-bridge-for-woocommerce' ); ?></label>
								<input type="text" id="ffl_bridge_store_zip" name="ffl_bridge_store_zip" value="<?php echo esc_attr( $store_zip ); ?>" placeholder="<?php echo esc_attr( FFL_Bridge_Store_Pickup::store_zip() ); ?>" inputmode="numeric" pattern="[0-9]{5}" maxlength="5" size="6">
							</p>
							<p class="description"><?php echo esc_html__( 'If your store holds an FFL and offers local pickup, enter its license number. When a shopper picks a local pickup shipping method for an order that needs a dealer, your store is used as the transfer dealer and the shopper does not choose one. Saving looks up your store\'s FFL Bridge listing within 10 miles of the store ZIP code (the WooCommerce store postcode when left blank). At checkout the listing is checked again with FFL Bridge. Leave blank to turn this off.', 'ffl-bridge-for-woocommerce' ); ?></p>
							<?php if ( null !== $store_dealer ) : ?>
								<p class="description"><strong><?php echo esc_html__( 'Active for pickup:', 'ffl-bridge-for-woocommerce' ); ?></strong> <?php echo esc_html( $store_dealer['name'] . ', ' . FFL_Bridge_Order::format_address( $store_dealer ) ); ?></p>
							<?php elseif ( '' !== $store_license ) : ?>
								<p class="description"><strong><?php echo esc_html__( 'Not active:', 'ffl-bridge-for-woocommerce' ); ?></strong> <?php echo esc_html__( 'FFL Bridge has no listing for this license near the store ZIP code.', 'ffl-bridge-for-woocommerce' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="ffl_bridge_blocked_licenses"><?php echo esc_html__( 'Dealers to hide (blocklist)', 'ffl-bridge-for-woocommerce' ); ?></label></th>
						<td>
							<textarea id="ffl_bridge_blocked_licenses" name="ffl_bridge_blocked_licenses" rows="5" cols="40" class="code" spellcheck="false"><?php echo esc_textarea( implode( "\n", $blocked_licenses ) ); ?></textarea>
							<p class="description">
								<?php
								echo esc_html(
									sprintf(
										/* translators: %d: maximum number of blocked dealers. */
										__( 'One FFL license number per line, with or without dashes (up to %d). These dealers are never shown to shoppers. If a shopper already chose one, selecting it and placing the order are both refused, so the shopper chooses another dealer. This list stays on your site.', 'ffl-bridge-for-woocommerce' ),
										FFL_Bridge_Network::MAX_BLOCKED
									)
								);
								?>
							</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php echo esc_html__( 'Applicable product categories', 'ffl-bridge-for-woocommerce' ); ?></th>
						<td>
							<fieldset>
								<legend class="screen-reader-text"><?php echo esc_html__( 'Applicable product categories', 'ffl-bridge-for-woocommerce' ); ?></legend>
								<?php if ( ! is_wp_error( $categories ) && ! empty( $categories ) ) : ?>
									<?php foreach ( $categories as $category ) : ?>
										<label>
											<input type="checkbox" name="ffl_bridge_categories[]" value="<?php echo esc_attr( (string) $category->term_id ); ?>" <?php checked( in_array( (int) $category->term_id, $selected_categories, true ) ); ?>>
											<?php echo esc_html( $category->name ); ?>
										</label><br>
									<?php endforeach; ?>
								<?php else : ?>
									<p><?php echo esc_html__( 'No product categories were found.', 'ffl-bridge-for-woocommerce' ); ?></p>
								<?php endif; ?>
							</fieldset>
							<p class="description"><?php echo esc_html__( 'Select every category that uses the dealer workflow; child categories are included. You can also check "Requires FFL transfer" on a product or variation, or use the bulk action on the Products list. A cart needs a dealer when any item is flagged or in a checked category. If no category is checked and no product is flagged, the workflow applies to every cart product.', 'ffl-bridge-for-woocommerce' ); ?></p>
						</td>
					</tr>
				</table>
			</section>

			<section class="ffl-card" id="ffl-features">
				<h2><?php echo esc_html__( 'Optional checkout features', 'ffl-bridge-for-woocommerce' ); ?></h2>
				<p><?php echo esc_html__( 'Each feature below is off until you turn it on. Rules here are set by your store; FFL Bridge does not supply state lists or decide what your store may sell or ship.', 'ffl-bridge-for-woocommerce' ); ?></p>
				<table class="form-table" role="presentation">
					<?php self::render_optional_rows(); ?>
				</table>
				<p class="description ffl-bridge-legal-notice"><?php echo esc_html__( 'These settings support your workflow. They are not legal advice, a warranty, or a guarantee of transaction compliance. Confirm the rules that apply to each order before shipment.', 'ffl-bridge-for-woocommerce' ); ?></p>
			</section>
			<?php FFL_Bridge_State_Pricing::render(); ?>
			<div class="ffl-save"><?php submit_button(); ?></div>
		</form>

		<section class="ffl-card" id="ffl-diagnostics">
			<h2><?php echo esc_html__( 'Connection and coverage check', 'ffl-bridge-for-woocommerce' ); ?></h2>
			<p><?php echo esc_html__( 'Save changes before testing. The request is made by your WordPress server; the key is not returned to this page. Enter a ZIP code your customers use to see how many nearby dealers accept transfers and how many are in the verified checkout network.', 'ffl-bridge-for-woocommerce' ); ?></p>
			<p class="ffl-test-fields">
				<label for="ffl-bridge-test-zip"><?php echo esc_html__( 'ZIP code', 'ffl-bridge-for-woocommerce' ); ?></label>
				<input type="text" id="ffl-bridge-test-zip" inputmode="numeric" pattern="[0-9]{5}" maxlength="5" size="6" placeholder="<?php echo esc_attr( self::SAMPLE_ZIP ); ?>">
				<label for="ffl-bridge-test-radius"><?php echo esc_html__( 'Radius', 'ffl-bridge-for-woocommerce' ); ?></label>
				<select id="ffl-bridge-test-radius">
					<?php foreach ( FFL_Bridge_API_Client::ALLOWED_RADII as $miles ) : ?>
						<option value="<?php echo esc_attr( (string) $miles ); ?>" <?php selected( $miles, self::SAMPLE_RADIUS ); ?>>
							<?php
							/* translators: %d: radius in miles. */
							echo esc_html( sprintf( __( '%d miles', 'ffl-bridge-for-woocommerce' ), $miles ) );
							?>
						</option>
					<?php endforeach; ?>
				</select>
				<button type="button" class="button" id="ffl-bridge-test" <?php disabled( ! FFL_Bridge_API_Client::is_configured() ); ?>><?php echo esc_html__( 'Test connection and coverage', 'ffl-bridge-for-woocommerce' ); ?></button>
			</p>
			<p><span id="ffl-bridge-test-result" role="status" aria-live="polite"></span></p>

		</section>
		<section class="ffl-card">
			<h2 id="ffl-bridge-coverage"><?php echo esc_html__( 'Coverage gaps from shopper searches', 'ffl-bridge-for-woocommerce' ); ?></h2>
			<p><?php echo esc_html__( 'Searches in the last 30 days that found no dealer confirmed to accept transfers. Only the first three digits of the ZIP code are kept.', 'ffl-bridge-for-woocommerce' ); ?></p>
			<?php if ( empty( $coverage_log['areas'] ) ) : ?>
			<p><?php echo esc_html__( 'No coverage gaps recorded.', 'ffl-bridge-for-woocommerce' ); ?></p>
			<?php else : ?>
			<div class="ffl-table-scroll" tabindex="0" role="region" aria-labelledby="ffl-bridge-coverage">
				<table class="widefat striped ffl-bridge-coverage-table">
					<thead>
						<tr>
							<th scope="col"><?php echo esc_html__( 'ZIP area', 'ffl-bridge-for-woocommerce' ); ?></th>
							<th scope="col"><?php echo esc_html__( 'Searches without a confirmed dealer', 'ffl-bridge-for-woocommerce' ); ?></th>
							<th scope="col"><?php echo esc_html__( 'Hybrid dealers shown', 'ffl-bridge-for-woocommerce' ); ?></th>
							<th scope="col"><?php echo esc_html__( 'Largest radius searched', 'ffl-bridge-for-woocommerce' ); ?></th>
							<th scope="col"><?php echo esc_html__( 'Last search', 'ffl-bridge-for-woocommerce' ); ?></th>
							<th scope="col"><?php echo esc_html__( 'API reason', 'ffl-bridge-for-woocommerce' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $coverage_log['areas'] as $area => $entry ) : ?>
							<tr>
								<td><?php echo esc_html( $area . 'xx' ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $entry['count'] ) ); ?></td>
								<td><?php echo esc_html( number_format_i18n( $entry['fallback'] ) ); ?></td>
								<td>
									<?php
									/* translators: %d: radius in miles. */
									echo esc_html( sprintf( __( '%d miles', 'ffl-bridge-for-woocommerce' ), $entry['max_radius'] ) );
									?>
								</td>
								<td><?php echo esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $entry['last'] ) ); ?></td>
								<td><?php echo esc_html( '' !== $entry['reason'] ? $entry['reason'] : __( 'Not reported', 'ffl-bridge-for-woocommerce' ) ); ?></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			</div>
			<?php endif; ?>
		</section>
	</div>
		<?php
	}
}
