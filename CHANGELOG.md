# Changelog

All notable changes to FFL Bridge for WooCommerce are documented here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and releases use [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.5.1] - Not yet released

### Added

- Dealers who hide their street appear by location label in search, checkout and dealer details. Shipping rates use that label. For orders shipped to the dealer, WooCommerce requests the premises street after order placement or a staff dealer change. A private order note alerts staff if the address is unavailable.

## [1.5.0] - 2026-12-22

Released on fflbridge.com as the self-hosted download. Not deployed to WordPress.org.

### Added

- State price adjustments, off by default. A global toggle turns them on, with a default fee or discount and overrides for any of the 50 US states, applied once per order or per FFL item. Checkout uses the selected dealer's state first and falls back to the shopper's shipping state.
- Standalone tests for state price adjustments in tests/standalone/.

### Changed

- The WooCommerce settings screen uses FFL Bridge branding.


## [1.4.0] - Not yet released

Release candidate. Not tagged and not deployed to WordPress.org; the date is set when it ships. Every new feature is off until the store turns it on.

### Added

- Dealer map (`FFL_Bridge_Checkout`, `assets/js/checkout.js`, `assets/js/blocks.js`): search results on a map above the dealer list in classic checkout and the Checkout Block. Leaflet 1.9.4 is bundled unmodified in `assets/vendor/leaflet/` (BSD 2-Clause) and loaded only when the map is on. Map images load from `tile.openstreetmap.org` in the shopper's browser; readme.txt and the suggested privacy text disclose this.
- State shipping rules (`FFL_Bridge_Rules`, option `ffl_bridge_state_rules`): block products that use the dealer step, ammunition, all products, or one category by destination state, with the store's own message. Checked on the server for classic checkout and the Store API. The plugin ships no state lists.
- Ammunition to a dealer (`ffl_bridge_ammo_categories`, `ffl_bridge_ammo_ffl_states`): ammunition orders to the listed states go through the dealer step.
- PO Box block (`ffl_bridge_block_po_box`) and billing and shipping name match (`ffl_bridge_name_match`) for orders with an item that uses the dealer step, checked on the server. Name match compares names only.
- Split mixed carts (`FFL_Bridge_Split`, option `ffl_bridge_split_shipments`): dealer items and other items become two shipments, "Ships to your transfer dealer" and "Ships to you", each rated by the store's shipping methods. The order screen, thank-you page, My Account and emails show the split.
- Standalone tests for these features in `tests/standalone/`, run by CI and Jenkins, and the matching `ApiClientTest` cases.

### Fixed

- Release packaging: `.gitignore` and `.distignore` matched `assets/vendor/` through their `vendor/` rules, so the bundled Leaflet files were not tracked or packaged. Both rules are now anchored to the repository root, `assets/vendor/**` keeps upstream bytes (`-text`), and `tests/build-release-test.sh` checks that every enqueued asset, every image a bundled stylesheet loads, and every `assets/` file readme.txt names is inside both builds.
- The development-path checks on the release ZIP (CI, release, WordPress.org workflow, Jenkins) match names only at the archive root, so `assets/vendor/leaflet` is not rejected. Composer's `vendor/` is still rejected.

## [1.3.0] - Not yet released

Release candidate. Not tagged and not deployed to WordPress.org yet; the date is set when it ships.

### Added

- "Use the chosen dealer as the shipping address" (`FFL_Bridge_Ship_To_Dealer`). Selecting a dealer fills and locks the shipping address with the dealer's premises address and name on classic checkout and the Checkout Block. At order creation the shipping address is set again from the dealer record FFL Bridge returns, never from browser input. Billing and the customer's saved account address are not changed. On for new installs; existing installs get an admin notice offering it (`FFL_Bridge_Features`).
- "Requires FFL transfer" checkbox on simple products and variations, plus a Products list bulk action (`FFL_Bridge_Product_Flags`). With no categories selected and no product flagged, every product still needs a dealer.
- ATF eZ Check link on the order screen dealer panel, with the license digits eZ Check asks for.
- Store blocklist of dealer license numbers. Blocked dealers are removed from search results, including the unconfirmed tier, and refused again at selection and at order creation (`ffl_bridge_dealer_blocked`).
- Last-used dealer for logged-in customers (`FFL_Bridge_Last_Dealer`), pinned first only when it is in the results and selectable, and covered by the WordPress personal data exporter and eraser.
- Optional "Dealer name" box in the dealer picker. The name is sent as the API `name` filter and also applied locally, so it works against an API that predates the filter.
- "Change dealer" on the order screen (`FFL_Bridge_Order_Dealer_Change`), with a capability check, an order-specific nonce, a server-side re-fetch of the dealer, and an order note for every change. It never queues a dealer notice.
- In-store pickup with the store's own FFL (`FFL_Bridge_Store_Pickup`). With `local_pickup*` or `pickup_location`, the re-checked store listing is saved as the dealer.
- Optional "FFL Bridge API base URL" setting for testing against an FFL Bridge preview or staging server. It defaults to `https://www.fflbridge.com/api/v1` and accepts only HTTPS URLs without credentials, query strings, or fragments. Precedence: the `FFL_BRIDGE_API_BASE_URL` constant in `wp-config.php`, then the `ffl_bridge_api_base_url` filter, then the saved setting, then the default; an invalid value at any level is skipped. A new `ffl_bridge_api_request_headers` filter can add extra request headers (for example `x-vercel-protection-bypass` for a protected preview); it cannot replace the plugin's own headers, and header values are never logged.
- Optional setting "Email the selected dealer when an order is placed", off by default. When a store turns it on, after an order with a verified dealer is saved on classic or Block checkout, the plugin asks FFL Bridge (`POST /api/v1/orders` with `sendFflEmail: true` and `sendCustomerEmail: false`) to email the dealer, sending only the dealer identifier, the shopper's billing name and email address, the order number, and an `orderKey` hash that contains no shopper data. The request is sent once per order with a 20 second timeout, because FFL Bridge sends the dealer email before it answers; a failure is logged and noted on the order and never fails checkout. With the setting off, no shopper data is sent. The plugin still never emails dealers itself.
- Unit tests for each API error code, the admin connection test text, the shopper search message, the Store API exception, child categories and the order-received block, and integration tests for the Store API checkout, child categories, the order-received page and the connection test.

### Fixed

- A selected dealer is bound to the cart contents (items and quantities) instead of `WC_Cart::get_cart_hash()`, which includes the total, so a shipping recalculation no longer drops the selection. Selections saved under 1.2.x are asked for again once after updating.
- Classic checkout dealer order notes are added on `woocommerce_checkout_order_created`; before, `add_order_note()` ran on an unsaved order and did nothing.
- The Store API cart update callback is registered even when `woocommerce_blocks_loaded` has already fired.
- With ship-to-dealer on, the customer's saved account address is put back after the order, and classic checkout fills the shipping name and phone from billing when they are empty.
- The dealer notice is recorded as sent only when FFL Bridge confirms it. The order shows whether FFL Bridge sent, queued, skipped or failed the dealer email, or "requested" when FFL Bridge could not confirm it. When FFL Bridge does not answer in time after the request was sent, the order shows "requested", not "failed", and the request is never repeated. A dealer notice FFL Bridge skipped because it already emailed the dealer about an earlier order with the same number is recorded as skipped. The plugin also sends FFL Bridge an `orderKey`, a hash of the site address, order ID and order creation time with no shopper data, so an earlier order on a staging clone or a reset site cannot block a new one. An idempotent replay keeps that order's notice log and the note says FFL Bridge already had the order and sent no second email.
- The admin connection test says why FFL Bridge rejected the request: an invalid or revoked key (which also covers an unverified account on the current API), an unverified account email, a server key with an allowed-domain list that leaves out this site, a key that is not allowed to search, the rate limit, or a server that cannot reach www.fflbridge.com. Shoppers see one short message instead of account details, and the specific reason is written to the WooCommerce log.
- Checkout Block and Store API orders without a required dealer fail with HTTP 400 `ffl_bridge_selection_required` and the message "Select and verify a transfer dealer before placing the order." instead of a 500 `woocommerce_rest_unknown_server_error`.
- A selected product category also covers its child categories, so a product in Firearms > Rifles uses the dealer workflow when only Firearms is selected.
- The order-received page shows the selected transfer dealer once instead of twice. The My Account order view is unchanged.


### Changed

- The readme and README say the plugin needs an account with a verified email and a server API key (starts with `ffl_live_`), and that no domain or site address is needed on that key.
- The readme has a new short description, a "Free to start" section on the Free plan, a "Before you activate" section that warns a store without a saved API key cannot complete a required dealer selection, installation steps that start with creating the account and verifying the email, and FAQ entries on pricing, whether a store needs its own FFL, the not-configured checkout message, the connection test, the dealer step on accessories, whether the plugin replaces WooCommerce checkout, and sites that are not WooCommerce.
- The readme External services section says FFL Bridge emails only dealers that have an email address on file and have not opted out, and that each dealer email carries Stop and Hide links.
- Unit tests run under PHPUnit 11 (`composer test`) and under a dependency-free runner (`composer test:runner`, `php tests/run.php`), through `composer check` in Jenkins and the WordPress.org workflow. On pull requests the WordPress.org workflow also builds both ZIPs with a fixed `SOURCE_DATE_EPOCH` and reports their SHA-256. `Jenkinsfile` is excluded from release ZIPs.

## [1.2.1] - 2026-10-10

### Security

- Settings saves through `options.php` require `manage_woocommerce` instead of the default `manage_options`.
- Removing the saved API key requires a valid settings nonce and the `manage_woocommerce` capability.
- The transfer confirmation and license file handlers check the capability before reading the order ID, and the hybrid offer handler rejects unknown choices.

### Changed

- The hybrid offer notice shows only on the plugin settings page. The coverage notice shows only on the settings page and WooCommerce order screens, and stays dismissible per user. The WooCommerce dependency notice shows only on the Plugins screen.

### Added

- Tests that requests without a nonce or capability are rejected and that notices stay on the plugin's screens.

## [1.2.0] - 2026-10-08

### Added

- Automatic updates from FFL Bridge. The plugin reads a manifest at `https://fflbridge.com/api/plugins/woocommerce/update` (HTTPS only, cached for 12 hours, silent when unreachable), shows "Update available" and a "View details" modal, supports WordPress auto-updates without turning them on, and checks every downloaded package against the manifest sha256 before installing. Installs older than 1.2.0 need one manual update to 1.2.0 to get the checker.

- Hybrid dealer selection, the default for new installs: verified network dealers first, then nearby ATF-listed dealers labeled "License not verified" or "Transfer not confirmed", all selectable. Dealers that declined transfers are never shown. A "Confirmed dealers only" mode remains. Existing installs keep their saved behavior and see a one-click offer to switch.
- Shopper follow-up instructions after choosing a dealer that is not fully verified, on checkout, the thank-you page, My Account, and customer emails, asking the dealer to send the store a license copy. New "License copy email" (defaults to the admin email) and optional "License copy fax" settings, and a `ffl_bridge_followup_instructions` filter.
- "Mark transfer confirmed" on the order screen with an optional private license file (PDF, JPG, or PNG, up to 5 MB). Records who and when, adds an order note, and reports to FFL Bridge `POST /api/v1/dealers/{id}/transfer-confirmations` when available, keeping the local confirmation if the endpoint is missing or fails.

### Fixed

- Order metadata and labels keep transfer acceptance, license verification, and the selection basis separate, so a dealer with confirmed transfers but no verified license copy is no longer shown as unconfirmed for transfers.
- The coverage-gap log stores daily buckets, so each day of searches expires 30 days after its last search, even when an area keeps getting new searches.

- Clear shopper messages when no dealer confirmed to accept transfers is found, with radius advice and wording that depends on whether a dealer is required.
- A coverage log and dismissible admin notice listing three-digit ZIP areas where shoppers found no confirmed transfer dealer, plus a coverage table on the settings page.
- A ZIP and radius coverage check in the settings connection test.
- Support for FFL Bridge search coverage counts, `emptyReason`, the `unconfirmedTier` fallback list, and per-dealer `transferStatus` when the API sends them. Older API responses keep working.
- A clear message when the API cannot locate a ZIP code.

- Checkout labels that separate the verified checkout network from public directory listings. Directory-only dealers are shown for reference without a select button and never receive a selection handle.
- A "Dealers shown at checkout" setting to show the verified network with labeled directory listings (default) or the verified network only.
- A "Store preferred dealers" setting. Dealers whose license numbers are on the list are labeled and listed first in search results. The list stays in WordPress.
- Network coverage in the settings connection test, from one sample search.
- A prospect gap review in `docs/prospect-gap-review.md`.

### Changed

- Settings copy explains the public directory and the verified checkout network, and warns that a required selection blocks shoppers with no verified dealer nearby.
- Removed the unused `FFL_Bridge_API_Client::test_connection()` helper.

## [1.1.0] - 2026-07-11

### Security

- Moved authenticated FFL Bridge requests to WordPress so the merchant API key is no longer sent to checkout browsers.
- Replaced trust in browser-submitted dealer details with server retrieval of the selected dealer record before it is stored on an order.

### Added

- WooCommerce Checkout Block integration alongside classic checkout support.
- High-Performance Order Storage compatibility declarations and order-list display support.
- Suggested WordPress privacy-policy text for the external FFL Bridge service.
- Unit coverage for API normalization, signed selections, checkout decisions, and order-metadata compatibility.
- Reproducible release packaging, coding-standard checks, dependency updates, and least-privilege GitHub Actions workflows.

### Changed

- Raised minimum versions to WordPress 6.9, PHP 8.3, and WooCommerce 10.8.
- Clarified that the plugin records dealer metadata for fulfillment and does not perform shipment, dealer contact, or legal compliance checks.

## [1.0.0] - 2026-02-06

### Added

- Initial proof-of-concept checkout selector and WooCommerce order metadata display.

[Unreleased]: https://github.com/ceweldy/ffl-bridge-woocommerce/compare/v1.1.0...HEAD
[1.3.0]: https://github.com/ceweldy/ffl-bridge-woocommerce/compare/v1.1.0...HEAD
[1.2.1]: https://github.com/ceweldy/ffl-bridge-woocommerce/compare/v1.2.0...v1.2.1
[1.2.0]: https://github.com/ceweldy/ffl-bridge-woocommerce/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/ceweldy/ffl-bridge-woocommerce/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/ceweldy/ffl-bridge-woocommerce/releases/tag/v1.0.0
