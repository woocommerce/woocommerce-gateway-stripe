<?php

use Automattic\WooCommerce\Enums\ProductStatus;
use Automattic\WooCommerce\Enums\ProductType;
use Automattic\WooCommerce\Enums\ProductTaxStatus;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WC_Stripe_Express_Checkout_Helper class.
 */
class WC_Stripe_Express_Checkout_Helper {

	use WC_Stripe_Pre_Orders_Trait;

	/**
	 * Express checkout methods in canonical display order.
	 *
	 * @var string[]
	 */
	protected const EXPRESS_CHECKOUT_METHODS = [ 'amazon_pay', 'link', 'apple_pay_google_pay' ];

	/**
	 * Placement every express checkout method gets until the merchant saves its locations.
	 *
	 * @var string[]
	 */
	private const DEFAULT_BUTTON_LOCATIONS = [ 'product', 'cart' ];

	/**
	 * Option key holding each express checkout method's locations.
	 *
	 * The settings UI edits the locations as one map, but these per-method options stay
	 * the persisted form so a rollback to a version that reads them directly keeps the
	 * merchant's choices. Read externally through get_button_location_option_keys().
	 *
	 * @var array<string, string>
	 */
	protected const BUTTON_LOCATION_OPTION_KEYS = [
		'apple_pay_google_pay' => 'express_checkout_button_locations',
		'link'                 => 'link_button_locations',
		'amazon_pay'           => 'amazon_pay_button_locations',
	];

	/**
	 * Stripe settings.
	 *
	 * @var array
	 */
	public $stripe_settings;

	/**
	 * Total label
	 *
	 * @var string
	 */
	public $total_label;

	/**
	 * Is test mode active?
	 *
	 * @var bool
	 */
	public $testmode;

	/**
	 * Gateway.
	 *
	 * @var WC_Stripe_UPE_Payment_Gateway
	 */
	private $gateway;

	/**
	 * Request-scoped cache for `should_show_express_checkout_button()`.
	 *
	 * Keys in the array capture specific contexts that may apply within a request.
	 * Once such case is for handling One Page Checkout, which can affect when we are in checkout via runtime hooks.
	 *
	 * @var array<string, bool>
	 */
	private $should_show_cache = [];

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->gateway         = WC_Stripe::get_instance()->get_main_stripe_gateway();
		$this->stripe_settings = WC_Stripe_Helper::get_stripe_settings();
		$this->testmode        = WC_Stripe_Mode::is_test();
		$this->total_label     = ! empty( $this->stripe_settings['statement_descriptor'] ) ? WC_Stripe_Helper::clean_statement_descriptor( $this->stripe_settings['statement_descriptor'] ) : '';

		/**
		 * Filters the suffix appended to the Express Checkout total label.
		 *
		 * @param string $suffix Total label suffix.
		 */
		$this->total_label = str_replace( "'", '', $this->total_label ) . apply_filters( 'wc_stripe_payment_request_total_label_suffix', ' (via WooCommerce)' );
	}

	/**
	 * Returns the suffix set for the express payment method titles.
	 *
	 * @return string
	 */
	public static function get_payment_method_title_suffix() {
		/**
		 * Filters the suffix used for Express Checkout payment method titles.
		 *
		 * @param string $suffix Payment method title suffix.
		 */
		$suffix = apply_filters( 'wc_stripe_payment_request_payment_method_title_suffix', 'Stripe' );
		if ( ! empty( $suffix ) ) {
			$suffix = " ($suffix)";
		}
		return $suffix;
	}

	/**
	 * Replaces the subscription's saved payment tokens with the WC token that
	 * matches the given Stripe payment method ID. The change-payment flow
	 * updates `_stripe_source_id` / `_payment_method` but not `_payment_tokens`,
	 * so without this My Account keeps rendering the previously saved card.
	 *
	 * @param WC_Order $subscription      The subscription being updated.
	 * @param string   $payment_method_id The Stripe payment method ID just attached to the subscription.
	 * @return bool                       Whether a matching token was attached.
	 */
	public static function replace_subscription_payment_token( $subscription, $payment_method_id ) {
		if ( ! $subscription instanceof WC_Order || empty( $payment_method_id ) ) {
			return false;
		}

		$user_id = $subscription->get_user_id();
		if ( ! $user_id ) {
			return false;
		}

		$tokens = WC_Payment_Tokens::get_customer_tokens( $user_id, WC_Stripe_UPE_Payment_Gateway::ID );
		foreach ( $tokens as $token ) {
			if ( $token->get_token() === $payment_method_id ) {
				// `_payment_tokens` is in WC's internal-meta-keys list, so
				// `delete_meta_data()` is a no-op on it; `add_payment_token()`
				// then appends rather than replaces, leaving the stale token
				// alongside the new one. The data-store API rewrites the list
				// in one call (and works under both CPT and HPOS).
				$subscription->get_data_store()->update_payment_token_ids( $subscription, [ $token->get_id() ] ); // @phpstan-ignore-line method.notFound (PHPStan can't follow the generic get_data_store() return type to the order data store that implements update_payment_token_ids().)
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks whether authentication is required for checkout.
	 *
	 * @return bool
	 */
	public function is_authentication_required() {
		// If guest checkout is enabled, authentication is not required.
		if ( 'yes' === get_option( 'woocommerce_enable_guest_checkout', 'yes' ) ) {
			return false;
		}

		// If guest checkout is disabled and account creation upon checkout is not possible, authentication is required.
		return 'no' === get_option( 'woocommerce_enable_guest_checkout', 'yes' ) && ! $this->is_account_creation_possible();
	}

	/**
	 * Checks whether account creation is possible upon checkout.
	 *
	 * @return bool
	 */
	public function is_account_creation_possible() {
		// Check if account creation is allowed on checkout.
		$is_signup_on_checkout_allowed =
			'yes' === get_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' ) ||
			( $this->has_subscription_product() &&
				'yes' === get_option( 'woocommerce_enable_signup_from_checkout_for_subscriptions', 'no' ) );

		// Account creation is not possible for express checkout if we cannot automatically generate the username and password.
		$username_password_generation_enabled =
			'yes' === get_option( 'woocommerce_registration_generate_username', 'yes' ) &&
			'yes' === get_option( 'woocommerce_registration_generate_password', 'yes' );

		return $is_signup_on_checkout_allowed && $username_password_generation_enabled;
	}

	/**
	 * Gets the button type.
	 *
	 * @return  string
	 */
	public function get_button_type() {
		return isset( $this->stripe_settings['express_checkout_button_type'] ) ? $this->stripe_settings['express_checkout_button_type'] : 'default';
	}

	/**
	 * Gets the button theme.
	 *
	 * @return  string
	 */
	public function get_button_theme() {
		return isset( $this->stripe_settings['express_checkout_button_theme'] ) ? $this->stripe_settings['express_checkout_button_theme'] : 'dark';
	}

	/**
	 * Gets the button height.
	 *
	 * @return  string
	 */
	public function get_button_height() {
		$height = isset( $this->stripe_settings['express_checkout_button_size'] ) ? $this->stripe_settings['express_checkout_button_size'] : 'default';
		if ( 'small' === $height ) {
			return '40';
		}

		if ( 'large' === $height ) {
			return '56';
		}

		return '48';
	}

	/**
	 * Gets the Link button height.
	 *
	 * All express checkout methods share one button size; kept as a named method
	 * for the values localized to JS.
	 *
	 * @return string
	 */
	public function get_link_button_height() {
		return $this->get_button_height();
	}

	/**
	 * Gets the Amazon Pay button height.
	 *
	 * Shares the single express checkout button size.
	 *
	 * @return string
	 */
	public function get_amazon_pay_button_height() {
		return $this->get_button_height();
	}

	/**
	 * Gets the button radius.
	 *
	 * @return string
	 */
	public function get_button_radius() {
		$height = isset( $this->stripe_settings['express_checkout_button_size'] ) ? $this->stripe_settings['express_checkout_button_size'] : 'default';
		if ( 'small' === $height ) {
			return '2';
		}

		if ( 'large' === $height ) {
			return '6';
		}

		return '4';
	}

	/**
	 * Gets total label.
	 *
	 * @return string
	 */
	public function get_total_label() {
		return $this->total_label;
	}

	/**
	 * Gets the product total price.
	 *
	 * @param WC_Product $product         Product object.
	 * @param bool|null  $is_deposit      Whether this is a deposit.
	 * @param int        $deposit_plan_id Deposit plan ID.
	 *
	 * @return float Total price.
	 */
	public function get_product_price( $product, $is_deposit = null, $deposit_plan_id = 0 ) {
		// If prices should include tax, using tax inclusive price.
		if ( $this->cart_prices_include_tax() ) {
			$product_price = wc_get_price_including_tax( $product );
		} else {
			$product_price = wc_get_price_excluding_tax( $product );
		}

		// If WooCommerce Deposits is active, we need to get the correct price for the product.
		if ( class_exists( 'WC_Deposits_Product_Manager' ) && class_exists( 'WC_Deposits_Plans_Manager' ) && WC_Deposits_Product_Manager::deposits_enabled( $product->get_id() ) ) {
			// If is_deposit is null, we use the default deposit type for the product.
			if ( is_null( $is_deposit ) ) {
				$is_deposit = 'deposit' === WC_Deposits_Product_Manager::get_deposit_selected_type( $product->get_id() );
			}
			if ( $is_deposit ) {
				$deposit_type       = WC_Deposits_Product_Manager::get_deposit_type( $product->get_id() );
				$available_plan_ids = WC_Deposits_Plans_Manager::get_plan_ids_for_product( $product->get_id() );
				// Default to first (default) plan if no plan is specified.
				if ( 'plan' === $deposit_type && 0 === $deposit_plan_id && ! empty( $available_plan_ids ) ) {
					$deposit_plan_id = $available_plan_ids[0];
				}

				// Ensure the selected plan is available for the product.
				if ( 0 === $deposit_plan_id || in_array( $deposit_plan_id, $available_plan_ids, true ) ) {
					$product_price = WC_Deposits_Product_Manager::get_deposit_amount( $product, $deposit_plan_id, 'display', (float) $product_price );
				}
			}
		}

		// Add subscription sign-up fees to product price.
		if ( in_array( $product->get_type(), [ 'subscription', 'subscription_variation' ] ) && class_exists( 'WC_Subscriptions_Product' ) ) {
			$product_price = (float) $product_price + (float) WC_Subscriptions_Product::get_sign_up_fee( $product );
		}

		return (float) $product_price;
	}

	/**
	 * Gets the product data for the currently viewed page
	 *
	 * @return  mixed Returns false if not on a product page, the product information otherwise.
	 */
	public function get_product_data() {
		if ( ! $this->is_product() ) {
			return false;
		}

		$product      = $this->get_product();
		$variation_id = 0;

		if ( ! $product ) {
			return false;
		}

		if ( in_array( $product->get_type(), [ ProductType::VARIABLE, 'variable-subscription' ], true ) ) {
			$variation_attributes = $product->get_variation_attributes();
			$attributes           = [];

			foreach ( $variation_attributes as $attribute_name => $attribute_values ) {
				$attribute_key = 'attribute_' . sanitize_title( $attribute_name );

				// Global attribute terms are matched by slug, and a product URL carries the slug or the term name.
				// sanitize_title() keeps a slug and converts a term name to its slug; wc_clean() would empty an encoded slug.
				$is_global_attribute = taxonomy_exists( $attribute_name );

				// Passed value via GET takes precedence, then POST, otherwise get the default value for given attribute
				if ( isset( $_GET[ $attribute_key ] ) ) {
					$attributes[ $attribute_key ] = $is_global_attribute ? map_deep( wp_unslash( $_GET[ $attribute_key ] ), 'sanitize_title' ) : wc_clean( wp_unslash( $_GET[ $attribute_key ] ) );
				} elseif ( isset( $_POST[ $attribute_key ] ) ) {
					$attributes[ $attribute_key ] = $is_global_attribute ? map_deep( wp_unslash( $_POST[ $attribute_key ] ), 'sanitize_title' ) : wc_clean( wp_unslash( $_POST[ $attribute_key ] ) );
				} else {
					$attributes[ $attribute_key ] = $product->get_variation_default_attribute( $attribute_name );
				}
			}

			$data_store   = WC_Data_Store::load( 'product' );
			$variation_id = $data_store->find_matching_product_variation( $product, $attributes );

			if ( ! empty( $variation_id ) ) {
				$product = wc_get_product( $variation_id );
				if ( ! ( $product instanceof WC_Product ) ) {
					return false;
				}
			}
		}

		$data      = [];
		$items     = [];
		$price     = $this->get_product_price( $product );
		$currency  = get_woocommerce_currency();
		$taxes     = $this->get_taxes_like_cart( $product, $price );
		$total_tax = array_sum( $taxes );

		// The total is the largest amount below, so one check covers every line item. A price
		// Stripe cannot charge must not take the product page down; the button simply does not render.
		try {
			$total_amount = WC_Stripe_Helper::get_stripe_amount( $price + $total_tax, $currency );
		} catch ( WC_Stripe_Exception $e ) {
			return false;
		}

		$items[] = [
			'label'  => $product->get_name(),
			'amount' => WC_Stripe_Helper::get_stripe_amount( $price ),
		];

		foreach ( $taxes as $tax ) {
			$items[] = [
				'label'   => __( 'Tax', 'woocommerce-gateway-stripe' ),
				'amount'  => WC_Stripe_Helper::get_stripe_amount( $tax, $currency ),
				'pending' => 0 === $tax,
			];
		}

		if ( wc_shipping_enabled() && 0 !== wc_get_shipping_method_count( true ) && $product->needs_shipping() ) {
			$items[] = [
				'label'   => __( 'Shipping', 'woocommerce-gateway-stripe' ),
				'amount'  => 0,
				'pending' => true,
			];

			$data['shippingOptions'] = [ $this->get_default_shipping_option() ];
		}

		$data['displayItems'] = $items;
		$data['total']        = [
			/**
			 * Filters the Express Checkout total label.
			 *
			 * @param string $label Total label.
			 */
			'label'   => apply_filters( 'wc_stripe_payment_request_total_label', $this->total_label ),
			'amount'  => $total_amount,
			'pending' => true,
		];

		$data['requestShipping'] = ( wc_shipping_enabled() && $product->needs_shipping() && 0 !== wc_get_shipping_method_count( true ) );
		$data['currency']        = strtolower( $currency );
		$data['country_code']    = substr( get_option( 'woocommerce_default_country' ), 0, 2 );

		// On product page load, if there's a variation already selected, check if it's supported.
		$data['validVariationSelected'] = ! empty( $variation_id ) ? $this->is_product_supported( $product ) : true;

		/**
		 * Filters product data passed to Express Checkout.
		 *
		 * @param array      $data    Express Checkout product data.
		 * @param WC_Product $product Product object.
		 */
		return apply_filters( 'wc_stripe_payment_request_product_data', $data, $product );
	}

	/**
	 * Render-time cart snapshot that lets the cart/checkout Express Checkout button
	 * paint without the initial `GET /wc/store/v1/cart` fetch. Built from the same
	 * helpers the AJAX path uses, so it matches what the fetch would return. Returns
	 * null when the button must not render (wrong page, empty cart, or zero total
	 * without a free trial); the client then falls back to its AJAX path.
	 *
	 * @return array|null
	 */
	public function get_cart_render_data() {
		if ( ! $this->is_cart() && ! $this->is_checkout() ) {
			return null;
		}

		if ( is_null( WC()->cart ) || WC()->cart->is_empty() ) {
			return null;
		}

		try {
			$display_items = $this->build_display_items();
		} catch ( WC_Stripe_Exception $e ) {
			// Oversized totals must not break the page; the client falls back to the Store API cart.
			return null;
		}

		// Round before casting: the total passes through the `wc_stripe_calculated_total`
		// filter, which can hand back a non-integer minor-unit value. A bare (int) cast
		// would truncate it and drop a minor unit from the first-paint total.
		$total = (int) round( (float) $display_items['total']['amount'] );

		// Mirror the client's zero-total hide; free trials still render.
		if ( 0 === $total && ! $this->has_free_trial() ) {
			return null;
		}

		$checkout = $this->get_checkout_data();

		return [
			'total'           => $total,
			'currency'        => $checkout['currency_code'],
			'requestShipping' => 'yes' === $checkout['needs_shipping'],
			'requestPhone'    => (bool) $checkout['needs_payer_phone'],
			'displayItems'    => $display_items['displayItems'],
		];
	}

	/**
	 * Helper function to return the list of countries that WooCommerce is set up to ship to.
	 * The data is returned as an array of country codes, and relies on core WooCommerce shipping settings.
	 *
	 * @return string[]|null List of country codes, or null if shipping is not enabled.
	 */
	public function get_allowed_shipping_countries() {
		if ( ! wc_shipping_enabled() ) {
			return null;
		}

		$allowed_shipping_countries = WC()->countries->get_shipping_countries();

		return array_keys( $allowed_shipping_countries );
	}

	/**
	 * Get the number of decimals supported by Stripe for the currency.
	 *
	 * @return int
	 */
	public static function get_stripe_currency_decimals() {
		return WC_Stripe_Helper::get_currency_decimals( get_woocommerce_currency() );
	}

	/**
	 * JS params data used by cart and checkout pages.
	 *
	 * @return array The checkout data.
	 */
	public function get_checkout_data() {
		$data = [
			'url'                     => wc_get_checkout_url(),
			'currency_code'           => strtolower( get_woocommerce_currency() ),
			'currency_decimals'       => $this->get_stripe_currency_decimals(),
			'country_code'            => substr( get_option( 'woocommerce_default_country' ), 0, 2 ),
			'needs_shipping'          => 'no',
			'needs_payer_phone'       => 'required' === get_option( 'woocommerce_checkout_phone_field', 'required' ),
			'default_shipping_option' => $this->get_default_shipping_option(),
			'display_prices_with_tax' => 'incl' === get_option( 'woocommerce_tax_display_cart' ),
		];

		if ( ! is_null( WC()->cart ) && WC()->cart->needs_shipping() ) {
			$data['needs_shipping'] = 'yes';
		}

		return $data;
	}

	/**
	 * Default shipping option, used by product, cart and checkout pages.
	 *
	 * @return void|array
	 */
	private function get_default_shipping_option() {
		if ( wc_get_shipping_method_count( true, true ) === 0 ) {
			return null;
		}

		return [
			'id'          => 'pending',
			'displayName' => __( 'Pending', 'woocommerce-gateway-stripe' ),
			'amount'      => 0,
		];
	}

	/**
	 * Normalizes postal code in case of redacted data from Apple Pay.
	 *
	 * @param string $postcode Postal code.
	 * @param string $country  Country.
	 *
	 * @return string The normalized postal code.
	 */
	public function get_normalized_postal_code( $postcode, $country ) {
		// Apple Pay truncates UK/CA postcodes (e.g. `E2L` for `E2L 3C4`), which fails WC validation
		// and breaks shipping zones. Pad with `0` so it stays valid-looking; `*` would be rejected by
		// WC_Validation::is_postcode() before the `woocommerce_validate_postcode` bypass can run.
		if ( WC_Stripe_Country_Code::UNITED_KINGDOM === $country ) {
			$spaceless_postcode = preg_replace( '/\s+/', '', $postcode );

			if ( strlen( $spaceless_postcode ) < 5 ) {
				// Keep the space so Shipping Zone patterns like 'N1 *' match N1 1AA but not N10 1AA.
				return $spaceless_postcode . ' 000';
			}

			return $postcode; // 5+ chars: probably not redacted.
		}

		if ( WC_Stripe_Country_Code::CANADA === $country ) {
			return str_pad( preg_replace( '/\s+/', '', $postcode ), 6, '0' ); // e.g. L4Y000.
		}

		return $postcode;
	}

	/**
	 * Checks to make sure product type is supported.
	 *
	 * @return  array
	 */
	public function supported_product_types() {
		/**
		 * Filters product types supported by Express Checkout.
		 *
		 * @param string[] $supported_types Supported product types.
		 */
		return apply_filters(
			'wc_stripe_payment_request_supported_types',
			[
				ProductType::SIMPLE,
				ProductType::VARIABLE,
				ProductType::VARIATION,
				'subscription',
				'variable-subscription',
				'subscription_variation',
				'booking',
				'bundle',
				'composite',
			]
		);
	}

	/**
	 * Checks the cart to see if all items are allowed to be used.
	 *
	 * @return  boolean
	 */
	public function allowed_items_in_cart() {
		// Pre Orders compatibility where we don't support charge upon release.
		if ( $this->is_pre_order_item_in_cart() && $this->is_pre_order_product_charged_upon_release( $this->get_pre_order_product_from_cart() ) ) {
			return false;
		}

		// If the cart is not available or if the cart is empty we don't have any unsupported products in the cart, so we
		// return true. This can happen e.g. when loading the cart or checkout blocks in Gutenberg.
		if ( is_null( WC()->cart ) || WC()->cart->is_empty() ) {
			return true;
		}

		foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
			$_product = apply_filters( 'woocommerce_cart_item_product', $cart_item['data'], $cart_item, $cart_item_key );

			if ( ! in_array( $_product->get_type(), $this->supported_product_types() ) ) {
				return false;
			}

			// Subscriptions with a trial period that need shipping are not supported.
			if ( $this->is_invalid_subscription_product( $_product ) ) {
				return false;
			}
		}

		// We don't support multiple packages with express checkout buttons because we can't offer
		// a good UX.
		$packages = WC()->cart->get_shipping_packages();
		if ( 1 < count( $packages ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Returns true if the given product is a subscription that cannot be purchased with express checkout buttons.
	 *
	 * Invalid subscription products include those with:
	 *  - a free trial that requires shipping (synchronised subscriptions with a delayed first payment are considered to have a free trial)
	 *  - a synchronised subscription with no upfront payment and is virtual (this limitation only applies to the product page as we cannot calculate totals correctly)
	 *
	 * If the product is a variable subscription, this function will return true if all of its variations have a trial and require shipping.
	 *
	 * @since 7.8.0
	 *
	 * @param WC_Product|null $product                 Product object.
	 * @param boolean         $is_product_page_request Whether this is a request from the product page.
	 *
	 * @return boolean
	 */
	public function is_invalid_subscription_product( $product, $is_product_page_request = false ) {
		if ( ! $product || ! class_exists( 'WC_Subscriptions_Product' ) || ! class_exists( 'WC_Subscriptions_Synchroniser' ) || ! WC_Subscriptions_Product::is_subscription( $product ) ) {
			return false;
		}

		$is_invalid = true;

		if ( $product->get_type() === 'variable-subscription' ) {
			$products = $product->get_available_variations( 'objects' );
		} else {
			$products = [ $product ];
		}

		foreach ( $products as $product ) {
			$needs_shipping     = $product->needs_shipping();
			$is_synced          = WC_Subscriptions_Synchroniser::is_product_synced( $product );
			$is_payment_upfront = WC_Subscriptions_Synchroniser::is_payment_upfront( $product );

			if ( $is_product_page_request && $is_synced && ! $is_payment_upfront && ! $needs_shipping ) {
				/**
				 * This condition prevents the purchase of virtual synced subscription products with no upfront costs via express checkout buttons from the product page.
				 *
				 * The main issue is that calling $product->get_price() on a synced subscription does not take into account a mock trial period or prorated price calculations
				 * until the product is in the cart. This means that the totals passed to express checkout element are incorrect when purchasing from the product page.
				 * Another part of the problem is because the product is virtual this stops the Stripe PaymentRequest API from triggering the necessary `shippingaddresschange` event
				 * which is when we call WC()->cart->calculate_totals(); which would fix the totals.
				 *
				 * The fix here is to not allow virtual synced subscription products with no upfront costs to be purchased via express checkout buttons on the product page.
				 */
				continue;
			} elseif ( $is_synced && ! $is_payment_upfront && $needs_shipping ) {
				continue;
			} else {
				// If we made it this far, the product is valid. Break out of the foreach and return early as we only care about invalid cases.
				$is_invalid = false;
				break;
			}
		}

		return $is_invalid;
	}

	/**
	 * Checks whether cart contains a subscription product or this is a subscription product page.
	 *
	 * @return boolean
	 */
	public function has_subscription_product() {
		if ( ! class_exists( 'WC_Subscriptions_Product' ) ) {
			return false;
		}

		if ( $this->is_product() ) {
			$product = $this->get_product();
			if ( ! $product ) {
				return false;
			}
			if ( WC_Subscriptions_Product::is_subscription( $product ) ) {
				return true;
			}
		} elseif ( WC_Stripe_Helper::has_cart_or_checkout_on_current_page() ) {
			foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
				$_product = apply_filters( 'woocommerce_cart_item_product', $cart_item['data'], $cart_item, $cart_item_key );
				if ( WC_Subscriptions_Product::is_subscription( $_product ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Checks whether the subscription product has a free trial.
	 *
	 * @return bool
	 */
	public function has_free_trial() {
		if ( $this->is_product() ) {
			$product = $this->get_product();
			if ( ! $product ) {
				return false;
			}
			if ( class_exists( 'WC_Subscriptions_Product' )
				&& WC_Subscriptions_Product::is_subscription( $product )
				&& WC_Subscriptions_Product::get_trial_length( $product ) > 0 ) {
				return true;
			}
		} elseif ( WC_Stripe_Helper::has_cart_or_checkout_on_current_page() ) {
			if ( $this->cart_contains_free_trial() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks if this is a product page or content contains a product_page shortcode.
	 *
	 * @return boolean
	 */
	public function is_product() {
		return is_product() || wc_post_content_has_shortcode( 'product_page' );
	}

	/**
	 * Get product from product page or product_page shortcode.
	 *
	 * @return WC_Product|false Product object, or false if product is not found or not available for purchase.
	 */
	public function get_product() {
		global $post;

		if ( is_product() ) {
			$product = wc_get_product( $post->ID );
			if ( ! $product instanceof WC_Product || ! $this->is_product_available_for_purchase( $product ) ) {
				return false;
			}
			return $product;
		} elseif ( wc_post_content_has_shortcode( 'product_page' ) ) {
			// Get id from product_page shortcode.
			preg_match( '/\[product_page id="(?<id>\d+)"\]/', $post->post_content, $shortcode_match );

			if ( ! isset( $shortcode_match['id'] ) ) {
				return false;
			}

			$product = wc_get_product( $shortcode_match['id'] );
			// The product page shortcode doesn't work for variations, so explicitly exclude them.
			if (
				! $product instanceof WC_Product
				|| $product instanceof WC_Product_Variation
				|| ProductType::VARIATION === $product->get_type() // This is technically redundant, but is defensive to support custom variation products.
				|| ! $this->is_product_available_for_purchase( $product )
			) {
				return false;
			}

			return $product;
		}

		return false;
	}

	/**
	 * Determine whether a product is purchasable and visible to the current user, who may or may not be logged in.
	 *
	 * WC_Product::is_purchasable() permits unpublished products to users who can edit
	 * them. Express checkout requires a published product while retaining WooCommerce's
	 * standard visibility rules.
	 *
	 * @since 11.3.0
	 *
	 * @param WC_Product $product Product object.
	 * @return bool Returns true if the product is available for purchase, false otherwise.
	 */
	public function is_product_available_for_purchase( WC_Product $product ): bool {
		if ( ! $this->is_product_published_and_purchasable( $product ) ) {
			return false;
		}

		// For any product that is not a variation, we only need to check password protection.
		if ( ! $product instanceof WC_Product_Variation ) {
			return ! post_password_required( $product->get_id() );
		}

		// For variations, we need to check the parent product's status, purchasability, and password protection..
		$parent_id = $product->get_parent_id();
		if ( ! $parent_id ) {
			return false;
		}

		$parent_product = wc_get_product( $parent_id );
		if ( ! $parent_product instanceof WC_Product || $parent_product instanceof WC_Product_Variation || ! $this->is_product_published_and_purchasable( $parent_product ) ) {
			return false;
		}

		return ! post_password_required( $parent_product->get_id() );
	}

	/**
	 * Checks if a product is published and purchasable.
	 *
	 * @since 11.3.0
	 *
	 * @param WC_Product $product Product object.
	 * @return bool Returns true if the product is published and purchasable, false otherwise.
	 */
	private function is_product_published_and_purchasable( WC_Product $product ): bool {
		return ProductStatus::PUBLISH === $product->get_status() && $product->is_purchasable();
	}

	/**
	 * Returns true if the current page supports Express Checkout Buttons, false otherwise.
	 *
	 * @return  boolean  True if the current page is supported, false otherwise.
	 */
	public function is_page_supported() {
		return $this->is_product()
				|| WC_Stripe_Helper::has_cart_or_checkout_on_current_page()
				|| is_wc_endpoint_url( 'order-pay' )
				|| $this->is_change_payment_method_page();
	}

	/**
	 * Returns true if the current page is a subscription change payment method page.
	 *
	 * @return boolean
	 */
	public function is_change_payment_method_page() {
		return isset( $_GET['change_payment_method'] ) // phpcs:ignore WordPress.Security.NonceVerification
			&& function_exists( 'wcs_is_subscription' )
			&& wcs_is_subscription( absint( $_GET['change_payment_method'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * Returns true if ECE should be shown on the subscription change payment method page.
	 *
	 * Performs only the basic checks needed (account connected, SSL, gateway available,
	 * ECE enabled) without cart-dependent validations which don't apply to this flow.
	 * The location toggle (`change_payment_method`) lets merchants opt out independently
	 * of the checkout-page setting.
	 *
	 * @return boolean
	 */
	private function should_show_ece_on_change_payment_method_page() {
		if ( ! WC_Stripe::get_instance()->connect->is_connected() ) {
			return false;
		}

		if ( ! $this->testmode && ! is_ssl() ) {
			return false;
		}

		$available_gateways = WC()->payment_gateways()->get_available_payment_gateways();
		if ( ! isset( $available_gateways['stripe'] ) ) {
			return false;
		}

		if ( ! $this->is_express_checkout_enabled() ) {
			return false;
		}

		if ( ! $this->should_show_ece_on_change_payment_method_location() ) {
			return false;
		}

		return true;
	}

	/**
	 * Returns true if any express checkout buttons are enabled for the subscription
	 * change payment method location, false otherwise.
	 *
	 * @since 10.8.0
	 * @return boolean
	 */
	public function should_show_ece_on_change_payment_method_location() {
		$should_show = $this->should_show_ece_on_location( 'change_payment_method' );

		/**
		 * Filters whether Express Checkout buttons should appear on the
		 * WooCommerce Subscriptions "Change payment method" page.
		 *
		 * @since 10.8.0
		 * @param bool $should_show Whether the buttons should be shown.
		 */
		return apply_filters(
			'wc_stripe_show_express_checkout_on_change_payment_method',
			$should_show
		);
	}

	/**
	 * Returns true if express checkout elements are supported on the current page, false
	 * otherwise.
	 *
	 * @return  boolean  True if express checkout elements are supported on current page, false otherwise
	 */
	public function should_show_express_checkout_button() {
		// One Page Checkout can make a page act as a checkout page via runtime hooks.
		// We need a separate cache key for that case to ensure we enable express checkout.
		$cache_key = doing_action( 'woocommerce_after_add_to_cart_form' ) ? 'after_add_to_cart' : 'default';

		if ( array_key_exists( $cache_key, $this->should_show_cache ) ) {
			return $this->should_show_cache[ $cache_key ];
		}

		$this->should_show_cache[ $cache_key ] = $this->compute_should_show_express_checkout_button();
		return $this->should_show_cache[ $cache_key ];
	}

	/**
	 * Evaluate every guard for showing the Express Checkout button. Do not call directly;
	 * go through `should_show_express_checkout_button()` so the result is cached.
	 *
	 * @return boolean
	 */
	protected function compute_should_show_express_checkout_button() {
		// For subscription change payment method, only check basic requirements.
		if ( $this->is_change_payment_method_page() ) {
			return $this->should_show_ece_on_change_payment_method_page();
		}

		// Bail if account is not connected.
		if ( ! WC_Stripe::get_instance()->connect->is_connected() ) {
			if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
				WC_Stripe_Logger::debug( 'Account is not connected.' );
			}
			return false;
		}

		// If no SSL bail.
		if ( ! $this->testmode && ! is_ssl() ) {
			if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
				$server_details = [
					'url'   => get_permalink(),
					'https' => isset( $_SERVER['HTTPS'] ) ? wp_unslash( $_SERVER['HTTPS'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
					'port'  => isset( $_SERVER['SERVER_PORT'] ) ? wp_unslash( $_SERVER['SERVER_PORT'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
				];
				WC_Stripe_Logger::debug( 'Stripe Express Checkout live mode requires SSL', [ 'server_details' => $server_details ] );
			}
			return false;
		}

		$available_gateways = WC()->payment_gateways->get_available_payment_gateways();
		if ( ! isset( $available_gateways['stripe'] ) ) {
			if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
				WC_Stripe_Logger::debug( 'Stripe Express Checkout requires the Stripe gateway to be enabled.' );
			}
			return false;
		}

		// Note that is_express_checkout_enabled() checks locations as well as the necessary express checkout methods being available.
		if ( ! $this->is_express_checkout_enabled() ) {
			if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
				WC_Stripe_Logger::debug( 'No Stripe Express Checkout options are enabled in the current context.' );
			}
			return false;
		}

		// Don't show if on the cart or checkout page, or if page contains the cart or checkout
		// shortcodes, with items in the cart that aren't supported.
		if (
			WC_Stripe_Helper::has_cart_or_checkout_on_current_page()
			&& ! $this->allowed_items_in_cart()
		) {
			if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
				WC_Stripe_Logger::debug( 'Some items in cart are not compatible with Stripe Express Checkout.' );
			}
			return false;
		}

		// Don't show on cart if disabled.
		if ( $this->is_cart() && ! $this->should_show_ece_on_cart_page() ) {
			if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
				WC_Stripe_Logger::debug( 'Stripe Express Checkout buttons display on cart is disabled.' );
			}
			return false;
		}

		// One Page Checkout plugin creates checkout functionality on product pages, so we need to check for it.
		$is_one_page_checkout = $this->is_one_page_checkout();

		if ( ( $this->is_checkout() || $is_one_page_checkout ) && ! $this->should_show_ece_on_checkout_page() ) {
			if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
				WC_Stripe_Logger::debug( 'Stripe Express Checkout buttons display on checkout is disabled.' );
			}
			return false;
		}

		$is_product = $this->is_product();

		// Don't show if product page ECE is disabled.
		// Skip this check for One Page Checkout pages since they should be treated as checkout pages, not product pages.
		if ( $is_product && ! $is_one_page_checkout && ! $this->should_show_ece_on_product_pages() ) {
			if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
				WC_Stripe_Logger::debug( 'Stripe Express Checkout buttons display on product pages is disabled.' );
			}
			return false;
		}

		// On One Page Checkout pages, if we're in the product section and checkout buttons are enabled,
		// skip rendering here because the button will render in the checkout section instead.
		if ( $is_one_page_checkout && $is_product && doing_action( 'woocommerce_after_add_to_cart_form' ) && $this->should_show_ece_on_checkout_page() ) {
			if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
				WC_Stripe_Logger::debug( 'Stripe Express Checkout buttons on One Page Checkout will be displayed in checkout section, not product section.' );
			}
			return false;
		}

		$product = $this->get_product();

		if ( $is_product && ! $product ) {
			if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
				$request_uri = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ?? '' ) );
				WC_Stripe_Logger::debug( 'Failed to identify product; not showing Stripe Express Checkout. Current URI: ' . $request_uri );
			}
			return false;
		}

		// Don't show if product on current page is not supported.
		if ( $is_product && ! $this->is_product_supported( $product ) ) {
			if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
				WC_Stripe_Logger::debug( 'Product is not supported by Stripe Express Checkout. Product ID: ' . $product->get_id() );
			}
			return false;
		}

		// get_available_variations() is defined on WC_Product_Variable and WC_Product_Variable_Subscription, so should be available on both class types.
		if ( $is_product && $product && in_array( $product->get_type(), [ ProductType::VARIABLE, 'variable-subscription' ], true ) && method_exists( $product, 'get_available_variations' ) ) {
			// Request the variations as objects to avoid unnecessary render work.
			$all_variations = $product->get_available_variations( 'objects' );

			// Don't show if all product variations are out-of-stock.
			if ( ! $this->some_variation_has_stock( $all_variations ) ) {
				if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
					WC_Stripe_Logger::debug( 'Stripe Express Checkout is hidden due to product variations being out of stock. Product ID: ' . $product->get_id() );
				}
				return false;
			}
		}

		// Check if Amazon Pay is the only enabled method, but not available due to the tax configuration.
		if ( $this->is_amazon_pay_enabled() &&
			! ( $this->is_apple_google_pay_enabled() || $this->is_link_enabled() ) &&
			( wc_tax_enabled() && 'billing' === get_option( 'woocommerce_tax_based_on' ) )
		) {
			if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
				WC_Stripe_Logger::debug( 'Stripe Express Checkout is hidden due to Amazon Pay being the only enabled method, but not available due to taxes being based on billing address.' );
			}
			return false;
		}

		// Hide if cart/product doesn't require shipping and tax is based on billing or shipping address.
		$hide_based_on_tax = $this->should_hide_ece_based_on_tax_setup();
		/**
		 * Filters whether Express Checkout should be hidden based on the store tax setup.
		 *
		 * @param bool $hide Whether Express Checkout should be hidden.
		 */
		$hide_based_on_tax_filtered = apply_filters( 'wc_stripe_should_hide_express_checkout_button_based_on_tax_setup', $hide_based_on_tax );
		if ( $hide_based_on_tax_filtered ) {
			if ( WC_Stripe_Helper::is_verbose_debug_mode_enabled() ) {
				if ( $hide_based_on_tax !== $hide_based_on_tax_filtered ) {
					WC_Stripe_Logger::debug( 'Stripe Express Checkout is hidden due to the tax setup being overridden by the filter.' );
				} else {
					WC_Stripe_Logger::debug( "Stripe Express Checkout is hidden due to product/cart not requiring shipping and tax being based on customer's billing or shipping address." );
				}
			}
			return false;
		}

		return true;
	}

	/**
	 * Returns true if one of the variations has stock, false otherwise.
	 *
	 * @since 11.3.0
	 *
	 * @param array $variations The variations to check.
	 * @return bool True if one of the variations has stock, false otherwise.
	 */
	private function some_variation_has_stock( $variations ): bool {
		if ( ! is_array( $variations ) ) {
			return false;
		}

		foreach ( $variations as $variation ) {
			// We expect get_available_variations() to return WC_Product_Variation objects, but we may
			// get an array on older WooCommerce versions or from other variation implementations.
			if ( is_object( $variation ) && method_exists( $variation, 'is_in_stock' ) && $variation->is_in_stock() ) {
				return true;
			}

			if ( is_array( $variation ) && array_key_exists( 'is_in_stock', $variation ) && $variation['is_in_stock'] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Returns true if ECE should be hidden based on the shop's or product's tax setup.
	 *
	 * We cannot guarantee accurate taxes for express checkout when taxes are based on the
	 * billing address. This is because we do not have access to the billing address until
	 * after payment is submitted, i.e. on the confirm event.
	 *
	 * However, we hide ECE only when the product/cart does not need shipping, as we can
	 * use the shipping address as fallback for tax calculations. In this scenario, there is
	 * still a chance that the taxes will be inaccurate if the customer's billing and
	 * shipping addresses are different. We can reconsider this trade-off in the future,
	 * if needed.
	 *
	 * @return boolean True if ECE should be hidden, false otherwise.
	 */
	private function should_hide_ece_based_on_tax_setup() {
		// We do not need to hide if on the Pay for Order page, as we expect the taxes to
		// be manually inputted when the merchant creates the order.
		if ( $this->is_pay_for_order_page() ) {
			return false;
		}

		// Hide express checkout when we have the following situation:
		//  - Taxes are enabled
		//  - The current product or cart is taxable
		//  - The product or cart does not need shipping (e.g. a virtual product)
		//  - Taxes are based on the user's billing address
		if (
			wc_tax_enabled()
			&& $this->is_product_or_cart_taxable()
			&& 'billing' === get_option( 'woocommerce_tax_based_on' )
			&& ! $this->product_or_cart_needs_shipping() ) {
			return true;
		}

		return false;
	}

	/**
	 * Returns true if the product or cart is taxable, false otherwise.
	 *
	 * @return boolean True if the product or cart is taxable, false otherwise.
	 */
	private function is_product_or_cart_taxable() {
		// Product page: check the product's tax status.
		if ( is_product() ) {
			$product = $this->get_product();
			if ( ! $product ) {
				return false;
			}
			return $product->get_tax_status() !== ProductTaxStatus::NONE;
		}

		// Cart or checkout page: the cart is taxable if any item in the cart
		// is taxable.
		if ( empty( WC()->cart ) ) {
			return false;
		}

		foreach ( WC()->cart->get_cart() as $cart_item_key => $cart_item ) {
			$product = apply_filters(
				'woocommerce_cart_item_product',
				$cart_item['data'],
				$cart_item,
				$cart_item_key
			);

			if ( ProductTaxStatus::NONE !== $product->get_tax_status() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if the passed product needs to be shipped.
	 *
	 * @return bool Returns true if the product requires shipping.
	 *              Otherwise, returns false.
	 */
	private function product_or_cart_needs_shipping() {
		// Product page.
		if ( is_product() ) {
			$product = $this->get_product();
			if ( ! $product ) {
				return false;
			}
			return wc_shipping_enabled() &&
					0 !== wc_get_shipping_method_count( true ) &&
					$product->needs_shipping();
		}

		// Cart or checkout page.
		if ( empty( WC()->cart ) ) {
			return false;
		}

		return WC()->cart->needs_shipping();
	}

	/**
	 * Returns true if any express checkout buttons are enabled on the cart page, false
	 * otherwise.
	 *
	 * @return  boolean  True if any express checkout buttons are enabled on the cart page, false otherwise
	 */
	public function should_show_ece_on_cart_page() {
		$should_show_on_cart_page = $this->should_show_ece_on_location( 'cart' );

		/** This filter is documented in includes/class-wc-stripe.php. */
		return apply_filters(
			'wc_stripe_show_payment_request_on_cart',
			$should_show_on_cart_page
		);
	}

	/**
	 * Returns true if any express checkout buttons are enabled on the checkout page, false
	 * otherwise.
	 *
	 * @return  boolean  True if any express checkout buttons are enabled on the checkout page, false otherwise
	 */
	public function should_show_ece_on_checkout_page() {
		global $post;

		$should_show_on_checkout_page = $this->should_show_ece_on_location( 'checkout' );

		/** This filter is documented in includes/class-wc-stripe.php. */
		return apply_filters(
			'wc_stripe_show_payment_request_on_checkout',
			$should_show_on_checkout_page,
			$post
		);
	}

	/**
	 * Detects if the current page is a One Page Checkout page.
	 *
	 * @return boolean True if on a One Page Checkout page, false otherwise.
	 */
	public function is_one_page_checkout(): bool {
		return function_exists( 'is_wcopc_checkout' ) && is_wcopc_checkout();
	}

	/**
	 * Returns true if any express checkout buttons are enabled on product pages, false
	 * otherwise.
	 *
	 * @return  boolean  True if any express checkout buttons are enabled on product pages, false otherwise
	 */
	public function should_show_ece_on_product_pages() {
		global $post;

		$should_show_on_product_page = $this->should_show_ece_on_location( 'product' );

		// Note the negation because if the filter returns `true` that means we should hide the PRB.
		/** This filter is documented in includes/class-wc-stripe.php. */
		return ! apply_filters(
			'wc_stripe_hide_payment_request_on_product_page',
			! $should_show_on_product_page,
			$post
		);
	}

	/**
	 * Returns true if any express checkout buttons are enabled on the given location, false
	 * otherwise.
	 *
	 * @param string $location The location to check.
	 *
	 * @return boolean True if any express checkout buttons are enabled on the given page, false otherwise.
	 */
	private function should_show_ece_on_location( string $location ): bool {
		return $this->is_enabled_for_location( 'apple_pay_google_pay', $location ) ||
				$this->is_enabled_for_location( 'amazon_pay', $location ) ||
				$this->is_enabled_for_location( 'link', $location );
	}

	/**
	 * Returns true if the provided product is supported, false otherwise.
	 *
	 * @param WC_Product|null|bool $product The product to check if it is supported.
	 *
	 * @return bool True if the provided product is supported, false otherwise.
	 */
	public function is_product_supported( $product ) {
		if ( ! is_object( $product ) || ! in_array( $product->get_type(), $this->supported_product_types() ) ) {
			return false;
		}

		// Trial subscriptions with shipping are not supported.
		if ( $this->is_invalid_subscription_product( $product, true ) ) {
			return false;
		}

		// Pre Orders charge upon release not supported.
		if ( $this->is_pre_order_product_charged_upon_release( $product ) ) {
			return false;
		}

		// Composite products are not supported on the product page.
		if ( class_exists( 'WC_Composite_Products' ) && function_exists( 'is_composite_product' ) && is_composite_product() ) {
			return false;
		}

		// File upload addon not supported
		if ( class_exists( 'WC_Product_Addons_Helper' ) ) {
			$product_addons = WC_Product_Addons_Helper::get_product_addons( $product->get_id() );
			foreach ( $product_addons as $addon ) {
				if ( 'file_upload' === $addon['type'] ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Gets shipping options available for specified shipping address
	 *
	 * Since 11.0.0, this method no longer defines the WOOCOMMERCE_CART constant;
	 * callers are responsible for defining it when they need this to run in a
	 * WooCommerce cart context.
	 *
	 * @param array   $shipping_address       Shipping address.
	 * @param boolean $itemized_display_items Indicates whether to show subtotals or itemized views.
	 *
	 * @return array Shipping options data.
	 *
	 * phpcs:ignore Squiz.Commenting.FunctionCommentThrowTag
	 */
	public function get_shipping_options( $shipping_address, $itemized_display_items = false ) {
		try {
			// Set the shipping options.
			$data = [];

			// Remember current shipping method before resetting.
			$chosen_shipping_methods = WC()->session->get( 'chosen_shipping_methods', [] );
			/**
			 * Filters the posted shipping address values used for Express Checkout shipping calculations.
			 *
			 * @param array $shipping_address Shipping address values.
			 */
			$this->calculate_shipping( apply_filters( 'wc_stripe_payment_request_shipping_posted_values', $shipping_address ) );

			$packages          = WC()->shipping->get_packages();
			$shipping_rate_ids = [];

			if ( ! empty( $packages ) && WC()->customer->has_calculated_shipping() ) {
				foreach ( $packages as $package ) {
					if ( empty( $package['rates'] ) ) {
						throw new Exception( __( 'Unable to find shipping method for address.', 'woocommerce-gateway-stripe' ) );
					}

					foreach ( $package['rates'] as $rate ) {
						if ( in_array( $rate->id, $shipping_rate_ids, true ) ) {
							// The Payment Requests will try to load indefinitely if there are duplicate shipping option IDs.
							throw new Exception( __( 'Unable to provide shipping options for Payment Requests.', 'woocommerce-gateway-stripe' ) );
						}

						$shipping_rate_ids[]        = $rate->id;
						$data['shipping_options'][] = [
							'id'          => $rate->id,
							'displayName' => $rate->label,
							'amount'      => WC_Stripe_Helper::get_stripe_amount( $rate->cost, get_woocommerce_currency() ),
						];
					}
				}
			} else {
				throw new Exception( __( 'Unable to find shipping method for address.', 'woocommerce-gateway-stripe' ) );
			}

			// The first shipping option is automatically applied on the client.
			// Keep chosen shipping method by sorting shipping options if the method still available for new address.
			// Fallback to the first available shipping method.
			if ( isset( $data['shipping_options'][0] ) ) {
				if ( isset( $chosen_shipping_methods[0] ) ) {
					$chosen_method_id         = $chosen_shipping_methods[0];
					$compare_shipping_options = function ( $a, $b ) use ( $chosen_method_id ) {
						if ( $a['id'] === $chosen_method_id ) {
							return -1;
						}

						if ( $b['id'] === $chosen_method_id ) {
							return 1;
						}

						return 0;
					};
					usort( $data['shipping_options'], $compare_shipping_options );
				}

				$first_shipping_method_id = $data['shipping_options'][0]['id'];
				$this->update_shipping_method( [ $first_shipping_method_id ] );
			}

			WC()->cart->calculate_totals();

			$this->maybe_restore_recurring_chosen_shipping_methods( $chosen_shipping_methods );

			$data          += $this->build_display_items( $itemized_display_items );
			$data['result'] = 'success';
		} catch ( Exception $e ) {
			$data          += $this->build_display_items( $itemized_display_items );
			$data['result'] = 'invalid_shipping_address';
		}

		return $data;
	}

	/**
	 * Updates shipping method in WC session.
	 *
	 * @param array $shipping_methods Array of selected shipping methods ids.
	 *
	 * @return void
	 */
	public function update_shipping_method( $shipping_methods ) {
		$chosen_shipping_methods = WC()->session->get( 'chosen_shipping_methods' );

		if ( is_array( $shipping_methods ) ) {
			foreach ( $shipping_methods as $i => $value ) {
				$chosen_shipping_methods[ $i ] = wc_clean( $value );
			}
		}

		WC()->session->set( 'chosen_shipping_methods', $chosen_shipping_methods );
	}

	/**
	 * Normalizes billing and shipping state fields.
	 *
	 * @param array $data Address data.
	 *
	 * @return array Normalized address data.
	 */
	public function normalize_state( $data ) {
		$billing_country  = ! empty( $data['billing_address']['country'] ) ? wc_clean( wp_unslash( $data['billing_address']['country'] ) ) : '';
		$shipping_country = ! empty( $data['shipping_address']['country'] ) ? wc_clean( wp_unslash( $data['shipping_address']['country'] ) ) : '';
		$billing_state    = ! empty( $data['billing_address']['state'] ) ? wc_clean( wp_unslash( $data['billing_address']['state'] ) ) : '';
		$shipping_state   = ! empty( $data['shipping_address']['state'] ) ? wc_clean( wp_unslash( $data['shipping_address']['state'] ) ) : '';

		// Due to a bug in Apple Pay, the "Region" part of a Hong Kong address is delivered in
		// `shipping_postcode`, so we need some special case handling for that. According to
		// our sources at Apple Pay people will sometimes use the district or even sub-district
		// for this value. As such we check against all regions, districts, and sub-districts
		// with both English and Mandarin spelling.
		//
		// @reykjalin: The check here is quite elaborate in an attempt to make sure this doesn't break once
		// Apple Pay fixes the bug that causes address values to be in the wrong place. Because of that the
		// algorithm becomes:
		//   1. Use the supplied state if it's valid (in case Apple Pay bug is fixed)
		//   2. Use the value supplied in the postcode if it's a valid HK region (equivalent to a WC state).
		//   3. Fall back to the value supplied in the state. This will likely cause a validation error, in
		//      which case a merchant can reach out to us so we can either: 1) add whatever the customer used
		//      as a state to our list of valid states; or 2) let them know the customer must spell the state
		//      in some way that matches our list of valid states.
		//
		// @reykjalin: This HK specific sanitazation *should be removed* once Apple Pay fix
		// the address bug. More info on that in pc4etw-bY-p2.
		if ( WC_Stripe_Country_Code::HONG_KONG === $billing_country ) {
			if ( ! WC_Stripe_Hong_Kong_States::is_valid_state( strtolower( $billing_state ) ) ) {
				$billing_postcode = ! empty( $data['billing_address']['postcode'] ) ? wc_clean( wp_unslash( $data['billing_address']['postcode'] ) ) : '';
				if ( WC_Stripe_Hong_Kong_States::is_valid_state( strtolower( $billing_postcode ) ) ) {
					$billing_state = $billing_postcode;
				}
			}
		}
		if ( WC_Stripe_Country_Code::HONG_KONG === $shipping_country ) {
			if ( ! WC_Stripe_Hong_Kong_States::is_valid_state( strtolower( $shipping_state ) ) ) {
				$shipping_postcode = ! empty( $data['shipping_address']['postcode'] ) ? wc_clean( wp_unslash( $data['shipping_address']['postcode'] ) ) : '';
				if ( WC_Stripe_Hong_Kong_States::is_valid_state( strtolower( $shipping_postcode ) ) ) {
					$shipping_state = $shipping_postcode;
				}
			}
		}

		// Finally we normalize the state value we want to process.
		if ( $billing_state && $billing_country ) {
			$data['billing_address']['state'] = $this->get_normalized_state( $billing_state, $billing_country );
		}

		if ( $shipping_state && $shipping_country ) {
			$data['shipping_address']['state'] = $this->get_normalized_state( $shipping_state, $shipping_country );
		}

		return $data;
	}

	/**
	 * Checks if given state is normalized.
	 *
	 * @param string $state State.
	 * @param string $country Two-letter country code.
	 *
	 * @return bool Whether state is normalized or not.
	 */
	public function is_normalized_state( $state, $country ) {
		$wc_states = WC()->countries->get_states( $country );
		return (
			is_array( $wc_states ) &&
			in_array( $state, array_keys( $wc_states ), true )
		);
	}

	/**
	 * Sanitize string for comparison.
	 *
	 * @param string $string String to be sanitized.
	 *
	 * @return string The sanitized string.
	 */
	public function sanitize_string( $string ) {
		// Remap apostrophe variants to U+0027 APOSTROPHE so the comparison is insensitive to
		// which glyph the customer's keyboard produced.
		// See https://www.unicode.org/Public/security/latest/confusables.txt.
		$string = str_replace( [ "\u{2019}", "\u{2018}", "\u{02BC}", "\u{FF07}", "\u{00B4}", '`' ], "'", $string );

		return trim( wc_strtolower( remove_accents( $string ) ) );
	}

	/**
	 * Get normalized state from express checkout API dropdown list of states.
	 *
	 * @param string $state   Full state name or state code.
	 * @param string $country Two-letter country code.
	 *
	 * @return string Normalized state or original state input value.
	 */
	public function get_normalized_state_from_pr_states( $state, $country ) {
		// Include Payment Request API State list for compatibility with WC countries/states.
		$pr_states = WC_Stripe_Payment_Request_Button_States::STATES;

		if ( ! isset( $pr_states[ $country ] ) ) {
			return $state;
		}

		$sanitized_state_string = $this->sanitize_string( $state );
		foreach ( $pr_states[ $country ] as $wc_state_abbr => $pr_state ) {
			// Checks if input state matches with Payment Request state code (0), name (1) or localName (2).
			if (
				( ! empty( $pr_state[0] ) && $sanitized_state_string === $this->sanitize_string( $pr_state[0] ) ) ||
				( ! empty( $pr_state[1] ) && $sanitized_state_string === $this->sanitize_string( $pr_state[1] ) ) ||
				( ! empty( $pr_state[2] ) && $sanitized_state_string === $this->sanitize_string( $pr_state[2] ) )
			) {
				return $wc_state_abbr;
			}
		}

		return $state;
	}

	/**
	 * Get normalized state from WooCommerce list of translated states.
	 *
	 * @param string $state   Full state name or state code.
	 * @param string $country Two-letter country code.
	 *
	 * @return string Normalized state or original state input value.
	 */
	public function get_normalized_state_from_wc_states( $state, $country ) {
		$wc_states = WC()->countries->get_states( $country );

		if ( is_array( $wc_states ) ) {
			foreach ( $wc_states as $wc_state_abbr => $wc_state_value ) {
				if ( preg_match( '/' . preg_quote( $wc_state_value, '/' ) . '/i', $state ) ) {
					return $wc_state_abbr;
				}
			}
		}

		return $state;
	}

	/**
	 * Gets the normalized state/county field because in some
	 * cases, the state/county field is formatted differently from
	 * what WC is expecting and throws an error. An example
	 * for Ireland, the county dropdown in Chrome shows "Co. Clare" format.
	 *
	 * @param string $state   Full state name or an already normalized abbreviation.
	 * @param string $country Two-letter country code.
	 *
	 * @return string Normalized state abbreviation.
	 */
	public function get_normalized_state( $state, $country ) {
		// If it's empty or already normalized, skip.
		if ( ! $state || $this->is_normalized_state( $state, $country ) ) {
			return $state;
		}

		// Try to match state from the Payment Request API list of states.
		$state = $this->get_normalized_state_from_pr_states( $state, $country );

		// If it's normalized, return.
		if ( $this->is_normalized_state( $state, $country ) ) {
			return $state;
		}

		// If the above doesn't work, fallback to matching against the list of translated
		// states from WooCommerce.
		return $this->get_normalized_state_from_wc_states( $state, $country );
	}

	/**
	 * The express checkout API provides its own validation for the address form.
	 * For some countries, it might not provide a state field, so we need to return a more descriptive
	 * error message, indicating that the express checkout button is not supported for that country.
	 *
	 * @return void
	 */
	public function validate_state() {
		$wc_checkout     = WC_Checkout::instance();
		$posted_data     = $wc_checkout->get_posted_data();
		$checkout_fields = $wc_checkout->get_checkout_fields();
		$countries       = WC()->countries->get_countries();

		$is_supported = true;
		// Checks if billing state is missing and is required.
		if ( ! empty( $checkout_fields['billing']['billing_state']['required'] ) && '' === $posted_data['billing_state'] ) {
			$is_supported = false;
		}

		// Checks if shipping state is missing and is required.
		if ( WC()->cart->needs_shipping_address() && ! empty( $checkout_fields['shipping']['shipping_state']['required'] ) && '' === $posted_data['shipping_state'] ) {
			$is_supported = false;
		}

		if ( ! $is_supported ) {
			wc_add_notice(
				sprintf(
				/* translators: 1) country. */
					__( 'The Express Checkout button is not supported in %1$s because some required fields couldn\'t be verified. Please proceed to the checkout page and try again.', 'woocommerce-gateway-stripe' ),
					isset( $countries[ $posted_data['billing_country'] ] ) ? $countries[ $posted_data['billing_country'] ] : $posted_data['billing_country']
				),
				'error'
			);
		}
	}

	/**
	 * Performs special mapping for address fields for specific contexts.
	 *
	 * @param array $data Address data.
	 *
	 * @return array Address data.
	 */
	public function fix_address_fields_mapping( $data ) {
		$billing_country  = ! empty( $data['billing_address']['country'] ) ? wc_clean( wp_unslash( $data['billing_address']['country'] ) ) : '';
		$shipping_country = ! empty( $data['shipping_address']['country'] ) ? wc_clean( wp_unslash( $data['shipping_address']['country'] ) ) : '';

		// For UAE, Google Pay stores the emirate in "region", which gets mapped to the "state" field,
		// but WooCommerce expects it in the "city" field.
		if ( WC_Stripe_Country_Code::UNITED_ARAB_EMIRATES === $billing_country ) {
			$billing_state = ! empty( $data['billing_address']['state'] ) ? wc_clean( wp_unslash( $data['billing_address']['state'] ) ) : '';
			$billing_city  = ! empty( $data['billing_address']['city'] ) ? wc_clean( wp_unslash( $data['billing_address']['city'] ) ) : '';

			// Move the state (emirate) to the city field.
			if ( empty( $billing_city ) && ! empty( $billing_state ) ) {
				$data['billing_address']['city']  = $billing_state;
				$data['billing_address']['state'] = '';
			}
		}

		if ( WC_Stripe_Country_Code::UNITED_ARAB_EMIRATES === $shipping_country ) {
			$shipping_state = ! empty( $data['shipping_address']['state'] ) ? wc_clean( wp_unslash( $data['shipping_address']['state'] ) ) : '';
			$shipping_city  = ! empty( $data['shipping_address']['city'] ) ? wc_clean( wp_unslash( $data['shipping_address']['city'] ) ) : '';

			// Move the state (emirate) to the city field.
			if ( empty( $shipping_city ) && ! empty( $shipping_state ) ) {
				$data['shipping_address']['city']  = $shipping_state;
				$data['shipping_address']['state'] = '';
			}
		}

		// Amazon Pay may allow address data in address_2 instead of address_1.
		if ( empty( $data['billing_address']['address_1'] ) && ! empty( $data['billing_address']['address_2'] ) ) {
			$data['billing_address']['address_1'] = wc_clean( wp_unslash( $data['billing_address']['address_2'] ) );
			$data['billing_address']['address_2'] = '';
		}
		if ( empty( $data['shipping_address']['address_1'] ) && ! empty( $data['shipping_address']['address_2'] ) ) {
			$data['shipping_address']['address_1'] = wc_clean( wp_unslash( $data['shipping_address']['address_2'] ) );
			$data['shipping_address']['address_2'] = '';
		}

		// Puerto Rico: Apple Pay send PR as a US state (country=US, state=PR),
		// but WooCommerce expects it as a separate country. Convert to country code.
		if ( WC_Stripe_Country_Code::UNITED_STATES === $billing_country ) {
			$billing_state = ! empty( $data['billing_address']['state'] ) ? wc_clean( wp_unslash( $data['billing_address']['state'] ) ) : '';
			if ( WC_Stripe_Country_Code::PUERTO_RICO === $billing_state ) {
				$data['billing_address']['country'] = WC_Stripe_Country_Code::PUERTO_RICO;
				$data['billing_address']['state']   = '';
			}
		}

		if ( WC_Stripe_Country_Code::UNITED_STATES === $shipping_country ) {
			$shipping_state = ! empty( $data['shipping_address']['state'] ) ? wc_clean( wp_unslash( $data['shipping_address']['state'] ) ) : '';
			if ( WC_Stripe_Country_Code::PUERTO_RICO === $shipping_state ) {
				$data['shipping_address']['country'] = WC_Stripe_Country_Code::PUERTO_RICO;
				$data['shipping_address']['state']   = '';
			}
		}

		return $data;
	}

	/**
	 * Calculate and set shipping method.
	 *
	 * @param array $address Shipping address.
	 *
	 * @return void
	 */
	protected function calculate_shipping( $address = [] ) {
		$country   = $address['country'];
		$state     = $address['state'];
		$postcode  = $address['postcode'];
		$city      = $address['city'];
		$address_1 = $address['address'];
		$address_2 = $address['address_2'];

		// Normalizes state to calculate shipping zones.
		$state = $this->get_normalized_state( $state, $country );

		// Normalizes postal code in case of redacted data from Apple Pay.
		$postcode = $this->get_normalized_postal_code( $postcode, $country );

		WC()->shipping->reset_shipping();

		if ( $postcode && WC_Validation::is_postcode( $postcode, $country ) ) {
			$postcode = wc_format_postcode( $postcode, $country );
		}

		if ( $country ) {
			WC()->customer->set_location( $country, $state, $postcode, $city );
			WC()->customer->set_shipping_location( $country, $state, $postcode, $city );
		} else {
			WC()->customer->set_billing_address_to_base();
			WC()->customer->set_shipping_address_to_base();
		}

		WC()->customer->set_calculated_shipping( true );
		WC()->customer->save();

		$packages = [];

		$packages[0]['contents']                 = WC()->cart->get_cart();
		$packages[0]['contents_cost']            = 0;
		$packages[0]['applied_coupons']          = WC()->cart->applied_coupons;
		$packages[0]['user']['ID']               = get_current_user_id();
		$packages[0]['destination']['country']   = $country;
		$packages[0]['destination']['state']     = $state;
		$packages[0]['destination']['postcode']  = $postcode;
		$packages[0]['destination']['city']      = $city;
		$packages[0]['destination']['address']   = $address_1;
		$packages[0]['destination']['address_2'] = $address_2;

		foreach ( WC()->cart->get_cart() as $item ) {
			if ( $item['data']->needs_shipping() ) {
				if ( isset( $item['line_total'] ) ) {
					$packages[0]['contents_cost'] += $item['line_total'];
				}
			}
		}

		// Remove subscription shipping package filter if there is free trial in the cart to allow the calculation of shipping costs.
		// TODO: revisit this when WC Subscriptions adds support for free trials with shipping.
		$has_free_trial = $this->cart_contains_free_trial();

		if ( $has_free_trial ) {
			remove_filter( 'woocommerce_cart_shipping_packages', 'WC_Subscriptions_Cart::set_cart_shipping_packages', -10 );
		}

		try {
			$packages = apply_filters( 'woocommerce_cart_shipping_packages', $packages );
		} finally {
			// Add the subscription shipping package filter back after calculating shipping packages to avoid affecting other parts of the checkout process.
			if ( $has_free_trial ) {
				add_filter( 'woocommerce_cart_shipping_packages', 'WC_Subscriptions_Cart::set_cart_shipping_packages', -10 );
			}
		}

		WC()->shipping->calculate_shipping( $packages );
	}

	/**
	 * The settings for the `button` attribute.
	 *
	 * @return array
	 */
	public function get_button_settings() {
		$button_type = $this->get_button_type();
		$settings    = [
			'type'   => $button_type,
			'theme'  => $this->get_button_theme(),
			'height' => $this->get_button_height(),
			'radius' => $this->get_button_radius(),
			// Default format is en_US.
			/**
			 * Filters the Express Checkout button locale.
			 *
			 * @param string $locale Two-letter locale code.
			 */
			'locale' => apply_filters( 'wc_stripe_payment_request_button_locale', substr( get_locale(), 0, 2 ) ),
		];

		// Keep inherited values absent so filters of the shared fields still apply until a wallet is customized.
		foreach ( [ 'apple_pay', 'google_pay' ] as $wallet ) {
			foreach ( [ 'type', 'theme' ] as $attribute ) {
				$value = $this->get_wallet_button_setting( $wallet, $attribute );
				if ( null !== $value ) {
					$settings[ $wallet ][ $attribute ] = $value;
				}
			}
		}

		return $settings;
	}

	/**
	 * Read optional overrides without the gateway getter, which seeds missing keys into its settings.
	 *
	 * @since x.x.x
	 * @param string $wallet Wallet ID.
	 * @param string $attribute Button attribute (type or theme).
	 * @return string|null The override, or null to inherit the shared setting.
	 */
	public function get_wallet_button_setting( string $wallet, string $attribute ): ?string {
		$value = $this->stripe_settings[ $wallet . '_button_' . $attribute ] ?? null;
		return is_string( $value ) && '' !== $value ? $value : null;
	}

	/**
	 * Checks if this is the Pay for Order page.
	 *
	 * @return boolean
	 */
	public function is_pay_for_order_page() {
		return is_checkout() && isset( $_GET['pay_for_order'] ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	/**
	 * Checks if this is the checkout page or content contains a checkout block.
	 *
	 * @return boolean
	 */
	public function is_checkout() {
		return is_checkout() || has_block( 'woocommerce/checkout' );
	}

	/**
	 * Checks if this is the cart page or content contains a cart block.
	 *
	 * @return boolean
	 */
	public function is_cart() {
		return is_cart() || has_block( 'woocommerce/cart' );
	}

	/**
	 * Builds the shipping methods to pass to express checkout elements.
	 *
	 * @param array $shipping_methods The shipping methods data.
	 *
	 * @return array The formatted shipping methods for express checkout.
	 */
	protected function build_shipping_methods( $shipping_methods ) {
		if ( empty( $shipping_methods ) ) {
			return [];
		}

		$shipping = [];

		foreach ( $shipping_methods as $method ) {
			$shipping[] = [
				'id'     => $method['id'],
				'label'  => $method['label'],
				'detail' => '',
				'amount' => WC_Stripe_Helper::get_stripe_amount( $method['amount']['value'] ),
			];
		}

		return $shipping;
	}

	/**
	 * Builds the line items to pass to express checkout elements.
	 *
	 * Since 11.0.0, this method no longer defines the WOOCOMMERCE_CART constant;
	 * callers are responsible for defining it when they need this to run in a
	 * WooCommerce cart context.
	 *
	 * @param bool $itemized_display_items Whether to include itemized display items.
	 *
	 * @return array {
	 *     The display items and total for express checkout.
	 *
	 *     @type array $displayItems The display items.
	 *     @type array $total {
	 *         The total for express checkout.
	 *
	 *         @type string    $label   The label for the total.
	 *         @type float|int $amount  The amount for the total.
	 *         @type bool      $pending Whether the total is pending.
	 *     }
	 * }
	 */
	public function build_display_items( $itemized_display_items = false ) {
		// Don't define WOOCOMMERCE_CART here: this also runs on full checkout page
		// renders, where the constant would flip is_cart() to true. The ECE AJAX
		// entry points define it themselves.

		/**
		 * Filters whether Express Checkout itemization should be hidden.
		 * Deprecated in favor of wc_stripe_express_checkout_hide_itemization.
		 *
		 * @deprecated 10.6.0
		 * @param bool $hide_itemization Whether itemization should be hidden.
		 */
		$hide_itemization = apply_filters_deprecated(
			'wc_stripe_payment_request_hide_itemization',
			[ true ],
			'10.6.0',
			'wc_stripe_express_checkout_hide_itemization'
		);
		/**
		 * Filters whether Express Checkout itemization should be hidden.
		 *
		 * @param bool $hide_itemization Whether itemization should be hidden.
		 */
		$hide_itemization = apply_filters( 'wc_stripe_express_checkout_hide_itemization', $hide_itemization );
		$display_items    = ! $hide_itemization || $itemized_display_items;
		$order_total      = WC()->cart->get_total( false );

		$calculated_total = WC_Stripe_Helper::get_stripe_amount( $order_total );
		/**
		 * Filters the calculated total for the order.
		 * Deprecated in favor of wc_stripe_calculated_total.
		 *
		 * @deprecated 9.6.0
		 * @param float   $calculated_total The calculated total.
		 * @param float   $order_total      The order total.
		 * @param WC_Cart $cart             The cart object.
		 */
		$calculated_total = apply_filters_deprecated(
			'woocommerce_stripe_calculated_total',
			[ $calculated_total, $order_total, WC()->cart ],
			'9.6.0',
			'wc_stripe_calculated_total',
			'The woocommerce_stripe_calculated_total filter is deprecated since WooCommerce Stripe Gateway 9.6.0, and will be removed in a future version. Use wc_stripe_calculated_total instead.'
		);

		/**
		 * Filters the calculated total for the order.
		 *
		 * @since 9.6.0
		 *
		 * @param float $calculated_total The calculated total.
		 * @param float $order_total The order total.
		 * @param WC_Cart $cart The cart object.
		 */
		$calculated_total = apply_filters( 'wc_stripe_calculated_total', $calculated_total, $order_total, WC()->cart );

		return [
			'displayItems' => WC_Stripe_Helper::build_line_items( $display_items ),
			'total'        => [
				'label'   => $this->total_label,
				'amount'  => max( 0, $calculated_total ),
				'pending' => false,
			],
		];
	}

	/**
	 * Settings array for the user authentication dialog and redirection.
	 *
	 * @return array
	 */
	public function get_login_confirmation_settings() {
		if ( is_user_logged_in() || ! $this->is_authentication_required() ) {
			return false;
		}

		/* translators: The text encapsulated in `**` can be replaced with "Apple Pay" or "Google Pay". Please translate this text, but don't remove the `**`. */
		$message      = __( 'To complete your transaction with **the selected payment method**, you must log in or create an account with our site.', 'woocommerce-gateway-stripe' );
		$redirect_url = add_query_arg(
			[
				'_wpnonce'                                => wp_create_nonce( 'wc-stripe-set-redirect-url' ),
				'wc_stripe_express_checkout_redirect_url' => rawurlencode( home_url( add_query_arg( [] ) ) ), // Current URL to redirect to after login.
			],
			home_url()
		);

		return [
			'message'      => $message,
			'redirect_url' => wp_sanitize_redirect( esc_url_raw( $redirect_url ) ),
		];
	}

	/**
	 * Reads one method's locations from the settings, in stored order.
	 *
	 * A missing option means the method was never configured and keeps the default
	 * placement. A non-array value means every location was unchecked (WooCommerce
	 * stores an emptied multiselect as ""), so the method is disabled everywhere.
	 *
	 * @param array  $settings The main Stripe settings.
	 * @param string $method   Canonical express checkout method key.
	 * @return string[]
	 */
	private static function get_method_locations_from_settings( array $settings, string $method ): array {
		$key = self::BUTTON_LOCATION_OPTION_KEYS[ $method ];
		if ( ! isset( $settings[ $key ] ) ) {
			return self::DEFAULT_BUTTON_LOCATIONS;
		}
		if ( ! is_array( $settings[ $key ] ) ) {
			return [];
		}

		$locations = [];
		foreach ( $settings[ $key ] as $location ) {
			// Values come from stored options or REST input: only non-empty string
			// locations are usable, and repeats must not duplicate a location.
			if ( is_string( $location ) && '' !== $location && ! in_array( $location, $locations, true ) ) {
				$locations[] = $location;
			}
		}

		return $locations;
	}

	/**
	 * Legacy-only writes must still enable new locations and disable removed ones.
	 * A location absent from both wallet lists is therefore inherited by both.
	 *
	 * @since x.x.x
	 * @param array $settings Main Stripe settings.
	 * @return array<string, string[]>
	 */
	private static function get_wallet_locations_from_settings( array $settings ): array {
		$combined = self::get_method_locations_from_settings( $settings, 'apple_pay_google_pay' );
		$apple    = $settings['apple_pay_button_locations'] ?? null;
		$google   = $settings['google_pay_button_locations'] ?? null;
		if ( ! is_array( $apple ) || ! is_array( $google ) ) {
			return [
				'apple_pay'  => $combined,
				'google_pay' => $combined,
			];
		}

		$locations = [
			'apple_pay'  => [],
			'google_pay' => [],
		];
		foreach ( $combined as $location ) {
			$in_apple  = in_array( $location, $apple, true );
			$in_google = in_array( $location, $google, true );
			if ( $in_apple || ! $in_google ) {
				$locations['apple_pay'][] = $location;
			}
			if ( $in_google || ! $in_apple ) {
				$locations['google_pay'][] = $location;
			}
		}
		return $locations;
	}

	/**
	 * Express checkout methods in canonical display order — buttons render in this order.
	 *
	 * @return string[]
	 */
	public static function get_express_checkout_methods(): array {
		return self::EXPRESS_CHECKOUT_METHODS;
	}

	/**
	 * The per-method location option keys, keyed by express checkout method.
	 *
	 * @return array<string, string>
	 */
	public static function get_button_location_option_keys(): array {
		return self::BUTTON_LOCATION_OPTION_KEYS;
	}

	/**
	 * Pages where the express checkout buttons should be displayed for a method.
	 * Without a type, returns the Apple Pay / Google Pay locations — preserving the
	 * pre-unification no-argument behavior for external callers.
	 *
	 * @param string|null $express_checkout_type The type of express checkout.
	 * @return array
	 */
	public function get_button_locations( ?string $express_checkout_type = null ): array {
		$method = self::normalize_express_checkout_method( $express_checkout_type );
		if ( in_array( $method, [ 'apple_pay', 'google_pay' ], true ) ) {
			return self::get_wallet_locations_from_settings( $this->stripe_settings )[ $method ];
		}

		return self::get_method_locations_from_settings( $this->stripe_settings, $method );
	}

	/**
	 * Check if the express checkout type is enabled for the given location.
	 *
	 * @param string $express_checkout_type The type of express checkout.
	 * @param string $location The location to check.
	 *
	 * @return boolean
	 */
	public function is_enabled_for_location( string $express_checkout_type = 'apple_pay_google_pay', string $location = '' ): bool {
		return in_array( $location, $this->get_button_locations( $express_checkout_type ), true );
	}

	/**
	 * Normalizes an express checkout type to its canonical map key; anything that
	 * is not a recognized wallet, Link, or Amazon Pay maps to `apple_pay_google_pay`.
	 *
	 * @param string $express_checkout_type The type of express checkout.
	 * @return string
	 */
	private static function normalize_express_checkout_method( ?string $express_checkout_type ): string {
		if ( in_array( $express_checkout_type, [ 'link', 'amazon_pay', 'apple_pay', 'google_pay' ], true ) ) {
			return $express_checkout_type;
		}

		return 'apple_pay_google_pay';
	}

	/**
	 * Returns whether any of the Stripe express checkout element is enabled.=
	 *
	 * @return boolean
	 */
	public function is_express_checkout_enabled() {
		return $this->is_apple_google_pay_enabled() ||
				$this->is_amazon_pay_enabled() ||
				$this->is_link_enabled();
	}

	/**
	 * Checks if the given express checkout type is enabled for the current page context.
	 *
	 * @param string $express_checkout_type The type of express checkout.
	 *
	 * @return boolean
	 */
	private function is_enabled_for_current_context( string $express_checkout_type ): bool {
		// Subscription change payment method has its own dedicated location toggle so
		// merchants can opt out independently of the checkout-page setting.
		if ( $this->is_change_payment_method_page() ) {
			return $this->is_enabled_for_location( $express_checkout_type, 'change_payment_method' );
		}

		// One Page Checkout plugin creates checkout functionality on product pages, so we need to check for it and treat it as a checkout page.
		$is_one_page_checkout = $this->is_one_page_checkout();

		if ( $this->is_checkout() || $is_one_page_checkout ) {
			return $this->is_enabled_for_location( $express_checkout_type, 'checkout' );
		}

		if ( $this->is_product() ) {
			return $this->is_enabled_for_location( $express_checkout_type, 'product' );
		}

		if ( $this->is_cart() ) {
			return $this->is_enabled_for_location( $express_checkout_type, 'cart' );
		}

		return true;
	}

	/**
	 * Checks if Apple Pay and Google Pay buttons are enabled.
	 *
	 * @deprecated 10.6.0 Use is_apple_google_pay_enabled() instead.
	 * @return boolean
	 */
	public function is_payment_request_enabled() {
		wc_deprecated_function( __METHOD__, '10.6.0', 'WC_Stripe_Express_Checkout_Helper::is_apple_google_pay_enabled' );
		return $this->is_apple_google_pay_enabled();
	}

	/**
	 * Checks if Apple Pay and Google Pay buttons are enabled.
	 *
	 * @since 10.6.0
	 * @return boolean
	 */
	public function is_apple_google_pay_enabled() {
		return $this->is_apple_pay_enabled() || $this->is_google_pay_enabled();
	}

	/**
	 * Keep the legacy gateway veto while applying this wallet's page placement.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function is_apple_pay_enabled(): bool {
		// Subclasses can veto express checkout through the existing aggregate method.
		return $this->gateway->is_express_checkout_enabled() && $this->gateway->is_apple_pay_enabled() && $this->is_enabled_for_current_context( 'apple_pay' );
	}

	/**
	 * Keep the legacy gateway veto while applying this wallet's page placement.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function is_google_pay_enabled(): bool {
		return $this->gateway->is_express_checkout_enabled() && $this->gateway->is_google_pay_enabled() && $this->is_enabled_for_current_context( 'google_pay' );
	}

	/**
	 * Returns whether Amazon Pay is enabled.
	 *
	 * @return boolean
	 */
	public function is_amazon_pay_enabled() {
		$is_enabled = WC_Stripe_UPE_Payment_Method_Amazon_Pay::is_amazon_pay_enabled( $this->gateway );

		if ( ! $is_enabled || ! $this->is_enabled_for_current_context( 'amazon_pay' ) ) {
			return false;
		}
		$amazon_pay_instance = new WC_Stripe_UPE_Payment_Method_Amazon_Pay();

		if ( ! $amazon_pay_instance->is_available_for_account_country() ) {
			return false;
		}

		$store_currency = get_woocommerce_currency();

		return in_array( $store_currency, $amazon_pay_instance->get_supported_currencies(), true );
	}

	/**
	 * Returns whether Link is enabled.
	 *
	 * @return boolean
	 */
	public function is_link_enabled() {
		$is_enabled = WC_Stripe_UPE_Payment_Method_Link::is_link_enabled( $this->gateway );

		return $is_enabled && $this->is_enabled_for_current_context( 'link' );
	}

	/**
	 * Restores the shipping methods previously chosen for each recurring cart after shipping was reset and recalculated
	 * during the express checkout get_shipping_options flow.
	 *
	 * When the cart contains multiple subscriptions with different billing periods, customers are able to select different shipping
	 * methods for each subscription, however, this is not supported when purchasing with Apple Pay and Google Pay as it's
	 * only concerned about handling the initial purchase.
	 *
	 * In order to avoid Woo Subscriptions's `WC_Subscriptions_Cart::validate_recurring_shipping_methods` throwing an error, we need to restore
	 * the previously chosen shipping methods for each recurring cart.
	 *
	 * This function needs to be called after `WC()->cart->calculate_totals()` is run, otherwise `WC()->cart->recurring_carts` won't exist yet.
	 *
	 * @param array $previous_chosen_methods The previously chosen shipping methods.
	 *
	 * @return void
	 */
	public function maybe_restore_recurring_chosen_shipping_methods( $previous_chosen_methods = [] ) {
		// If there are no recurring carts, or the `WC_Subscriptions_Cart::get_recurring_shipping_package_key` method doesn't exist, we skip this step.
		// That's because this logic overrides the selected shipping method with the previously chosen shipping method.
		if (
			empty( WC()->cart->recurring_carts )
			|| ! method_exists( 'WC_Subscriptions_Cart', 'get_recurring_shipping_package_key' )
		) {
			return;
		}

		$chosen_shipping_methods = WC()->session->get( 'chosen_shipping_methods', [] );

		foreach ( WC()->cart->recurring_carts as $recurring_cart_key => $recurring_cart ) {
			// Skip restoration for free-trial recurring carts — their shipping was intentionally
			// calculated without the Subscriptions shipping package filter, so restoring a
			// previously chosen method here would conflict with that.
			if ( $this->recurring_cart_contains_free_trial( $recurring_cart ) ) {
				continue;
			}

			foreach ( $recurring_cart->get_shipping_packages() as $recurring_cart_package_index => $recurring_cart_package ) {
				if ( class_exists( 'WC_Subscriptions_Cart' ) ) {
					$package_key = WC_Subscriptions_Cart::get_recurring_shipping_package_key( $recurring_cart_key, $recurring_cart_package_index );

					// If the recurring cart package key is found in the previous chosen methods, but not in the current chosen methods, restore it.
					if ( isset( $previous_chosen_methods[ $package_key ] ) && ! isset( $chosen_shipping_methods[ $package_key ] ) ) {
						$chosen_shipping_methods[ $package_key ] = $previous_chosen_methods[ $package_key ];
					}
				}
			}
		}

		WC()->session->set( 'chosen_shipping_methods', $chosen_shipping_methods );
	}

	/**
	 * Calculates taxes as displayed on cart, based on a product and a particular price.
	 *
	 * @param WC_Product $product The product, for retrieval of tax classes.
	 * @param float      $price   The price, which to calculate taxes for.
	 * @return array              An array of final taxes.
	 */
	public function get_taxes_like_cart( $product, $price ) {
		if ( ! wc_tax_enabled() || $this->cart_prices_include_tax() ) {
			// Only proceed when taxes are enabled, but not included.
			return [];
		}

		// Follows the way `WC_Cart_Totals::get_item_tax_rates()` works.
		$tax_class = $product->get_tax_class();
		$rates     = WC_Tax::get_rates( $tax_class );
		// No cart item, `woocommerce_cart_totals_get_item_tax_rates` can't be applied here.

		// Normally there should be a single tax, but `calc_tax` returns an array, let's use it.
		return WC_Tax::calc_tax( $price, $rates, false );
	}

	/**
	 * Whether tax should be displayed on separate line in cart.
	 * returns true if tax is disabled or display of tax in checkout is set to inclusive.
	 *
	 * @return boolean
	 */
	public function cart_prices_include_tax() {
		return ! wc_tax_enabled() || 'incl' === get_option( 'woocommerce_tax_display_cart' );
	}

	/**
	 * Gets the booking id from the cart.
	 *
	 * It's expected that the cart only contains one item which was added via ajax_add_to_cart.
	 * Used to remove the booking from WC Bookings in-cart status.
	 *
	 * @return int|false
	 *
	 * @deprecated 9.8.0 Use `get_booking_ids_from_cart()` instead.
	 */
	public function get_booking_id_from_cart() {
		wc_deprecated_function( __METHOD__, '9.8.0', 'WC_Stripe_Express_Checkout_Helper::get_booking_ids_from_cart()' );

		$booking_ids = $this->get_booking_ids_from_cart();
		if ( ! empty( $booking_ids ) ) {
			return $booking_ids[0];
		}

		return false;
	}

	/**
	 * Gets a list of booking ids from the cart.
	 *
	 * Used to remove the booking from WC Bookings in-cart status.
	 *
	 * @return array
	 */
	public function get_booking_ids_from_cart() {
		$cart        = WC()->cart->get_cart();
		$booking_ids = [];

		foreach ( $cart as $item ) {
			if ( ! empty( $item['booking']['_booking_id'] ) ) {
				$booking_ids[] = $item['booking']['_booking_id'];
			}
		}

		return array_unique( $booking_ids );
	}

	/**
	 * Check if the current request is an express checkout context.
	 *
	 * @return bool True if express checkout context, false otherwise.
	 */
	public function is_express_checkout_context() {
		// Only proceed if this is a Store API request.
		if ( ! $this->is_request_to_store_api() ) {
			return false;
		}

		// Check for the 'X-WCSTRIPE-EXPRESS-CHECKOUT' header using superglobals.
		if ( 'true' !== sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WCSTRIPE_EXPRESS_CHECKOUT'] ?? '' ) ) ) {
			return false;
		}

		// Check for the 'X-WCSTRIPE-EXPRESS-CHECKOUT-NONCE' header using superglobals.
		$nonce = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_WCSTRIPE_EXPRESS_CHECKOUT_NONCE'] ?? '' ) );
		if ( ! wp_verify_nonce( $nonce, 'wc_store_api_express_checkout' ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Check if is request to the Store API.
	 *
	 * @return bool
	 */
	public function is_request_to_store_api() {
		if ( empty( $GLOBALS['wp']->query_vars['rest_route'] ) ) {
			return false;
		}

		$route = $GLOBALS['wp']->query_vars['rest_route'];
		return 0 === strpos( $route, '/wc/store/v1/checkout' )
			|| 0 === strpos( $route, '/wc/store/v1/cart' );
	}

	/**
	 * Check if the cart contains a free trial subscription.
	 *
	 * @return bool
	 */
	private function cart_contains_free_trial(): bool {
		return class_exists( 'WC_Subscriptions_Cart' ) && WC_Subscriptions_Cart::cart_contains_free_trial();
	}

	/**
	 * Check if a specific recurring cart contains a free trial subscription.
	 *
	 * Unlike cart_contains_free_trial(), this operates on a single recurring cart object
	 * so it can be used to make per-cart decisions inside loops over recurring_carts.
	 *
	 * @param WC_Cart $recurring_cart A recurring cart instance from WC()->cart->recurring_carts.
	 *
	 * @return bool
	 */
	private function recurring_cart_contains_free_trial( $recurring_cart ): bool {
		if ( ! class_exists( 'WC_Subscriptions_Product' ) ) {
			return false;
		}

		foreach ( $recurring_cart->get_cart() as $cart_item ) {
			$product = isset( $cart_item['data'] ) ? $cart_item['data'] : null;

			if (
				$product
				&& WC_Subscriptions_Product::is_subscription( $product )
				&& WC_Subscriptions_Product::get_trial_length( $product ) > 0
			) {
				return true;
			}
		}

		return false;
	}
}
