<?php

use Automattic\WooCommerce\Enums\OrderStatus;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
* Class that handles UPE payment method.
*
* @extends WC_Stripe_Payment_Gateway
*
* @since 5.5.0
*/
class WC_Stripe_UPE_Payment_Gateway extends WC_Stripe_Payment_Gateway {

	public const ID = 'stripe';

	private const PAYMENT_METHOD_LOCK_OPTION_PREFIX = 'wc_stripe_payment_method_lock_';
	private const PAYMENT_METHOD_LOCK_TTL           = 5 * MINUTE_IN_SECONDS;

	// What happened to the order's stored Checkout Session before a new payment attempt.
	private const STORED_SESSION_RETIRED = 'retired';
	private const STORED_SESSION_BLOCKS  = 'blocks';
	private const STORED_SESSION_SETTLED = 'settled';

	/**
	 * Upe Available Methods
	 *
	 * @type WC_Stripe_UPE_Payment_Method[]
	 */
	public const UPE_AVAILABLE_METHODS = [
		WC_Stripe_Payment_Methods::CARD              => WC_Stripe_UPE_Payment_Method_CC::class,
		WC_Stripe_Payment_Methods::ACH               => WC_Stripe_UPE_Payment_Method_ACH::class,
		WC_Stripe_Payment_Methods::ALIPAY            => WC_Stripe_UPE_Payment_Method_Alipay::class,
		WC_Stripe_Payment_Methods::AMAZON_PAY        => WC_Stripe_UPE_Payment_Method_Amazon_Pay::class,
		WC_Stripe_Payment_Methods::BLIK              => WC_Stripe_UPE_Payment_Method_BLIK::class,
		WC_Stripe_Payment_Methods::GIROPAY           => WC_Stripe_UPE_Payment_Method_Giropay::class,
		WC_Stripe_Payment_Methods::KLARNA            => WC_Stripe_UPE_Payment_Method_Klarna::class,
		WC_Stripe_Payment_Methods::AFFIRM            => WC_Stripe_UPE_Payment_Method_Affirm::class,
		WC_Stripe_Payment_Methods::AFTERPAY_CLEARPAY => WC_Stripe_UPE_Payment_Method_Afterpay_Clearpay::class,
		WC_Stripe_Payment_Methods::EPS               => WC_Stripe_UPE_Payment_Method_Eps::class,
		WC_Stripe_Payment_Methods::BANCONTACT        => WC_Stripe_UPE_Payment_Method_Bancontact::class,
		WC_Stripe_Payment_Methods::BOLETO            => WC_Stripe_UPE_Payment_Method_Boleto::class,
		WC_Stripe_Payment_Methods::IDEAL             => WC_Stripe_UPE_Payment_Method_Ideal::class,
		WC_Stripe_Payment_Methods::OXXO              => WC_Stripe_UPE_Payment_Method_Oxxo::class,
		WC_Stripe_Payment_Methods::SEPA_DEBIT        => WC_Stripe_UPE_Payment_Method_Sepa::class,
		WC_Stripe_Payment_Methods::P24               => WC_Stripe_UPE_Payment_Method_P24::class,
		WC_Stripe_Payment_Methods::SOFORT            => WC_Stripe_UPE_Payment_Method_Sofort::class,
		WC_Stripe_Payment_Methods::MULTIBANCO        => WC_Stripe_UPE_Payment_Method_Multibanco::class,
		WC_Stripe_Payment_Methods::LINK              => WC_Stripe_UPE_Payment_Method_Link::class,
		WC_Stripe_Payment_Methods::WECHAT_PAY        => WC_Stripe_UPE_Payment_Method_Wechat_Pay::class,
		WC_Stripe_Payment_Methods::CASHAPP_PAY       => WC_Stripe_UPE_Payment_Method_Cash_App_Pay::class,
		WC_Stripe_Payment_Methods::ACSS_DEBIT        => WC_Stripe_UPE_Payment_Method_ACSS::class,
		WC_Stripe_Payment_Methods::BACS_DEBIT        => WC_Stripe_UPE_Payment_Method_Bacs_Debit::class,
		WC_Stripe_Payment_Methods::BECS_DEBIT        => WC_Stripe_UPE_Payment_Method_Becs_Debit::class,
	];

	/**
	 * Transient name for appearance settings.
	 *
	 * @deprecated 10.5.0 Appearance is fully managed by the client.
	 * @type string
	 */
	public const APPEARANCE_TRANSIENT = 'wc_stripe_appearance';

	/**
	 * Transient name for appearance settings on the block checkout.
	 *
	 * @deprecated 10.5.0 Appearance is fully managed by the client.
	 * @type string
	 */
	public const BLOCKS_APPEARANCE_TRANSIENT = 'wc_stripe_blocks_appearance';

	/**
	 * The default layout for the Optimized Checkout.
	 *
	 * @var string
	 */
	public const OPTIMIZED_CHECKOUT_DEFAULT_LAYOUT = 'accordion';

	/**
	 * Notices (array)
	 *
	 * @var array
	 */
	public $notices = [];

	/**
	 * Is test mode active?
	 *
	 * @var bool
	 */
	public $testmode;

	/**
	 * Alternate credit card statement name
	 *
	 * @var bool
	 */
	public $statement_descriptor;

	/**
	 * Are saved cards enabled
	 *
	 * @var bool
	 */
	public $saved_cards;

	/**
	 * Should SEPA tokens be used for other payment methods (iDEAL and Bancontact).
	 *
	 * Previously public property that is now private for backwards compatibility.
	 * Deprecation notices are triggered via {@see __get()} and {@see __set()}.
	 *
	 * @var bool
	 *
	 * @deprecated 10.0.0 Use `sepa_tokens_for_ideal` and `sepa_tokens_for_bancontact` instead.
	 */
	private $sepa_tokens_for_other_methods;

	/**
	 * Should SEPA tokens be used for iDEAL
	 *
	 * @var bool
	 */
	public $sepa_tokens_for_ideal;

	/**
	 * Should SEPA tokens be used for Bancontact
	 *
	 * @var bool
	 */
	public $sepa_tokens_for_bancontact;

	/**
	 * Is Single Payment Element enabled?
	 *
	 * Deprecated property that was previously public and is now private for backwards compatibility.
	 * Deprecation notices are triggered via {@see __get()} and {@see __set()}.
	 *
	 * @var bool
	 *
	 * @deprecated 9.5.0 Use `oc_enabled`.
	 */
	private $spe_enabled;

	/**
	 * Is Optimized Checkout enabled?
	 *
	 * Always false on the base UPE gateway. {@see WC_Stripe_OCS_Payment_Gateway} sets this to
	 * true so polymorphic callers (e.g. payment-token lookups) can distinguish OCS mode.
	 *
	 * @var bool
	 */
	public $oc_enabled = false;

	/**
	 * API access secret key
	 *
	 * @var string
	 */
	public $secret_key;

	/**
	 * Api access publishable key
	 *
	 * @var string
	 */
	public $publishable_key;

	/**
	 * Instance of WC_Stripe_Intent_Controller.
	 *
	 * @var WC_Stripe_Intent_Controller
	 */
	public $intent_controller;

	/**
	 * WC_Stripe_Action_Scheduler_Service instance for scheduling ActionScheduler jobs.
	 *
	 * @var WC_Stripe_Action_Scheduler_Service
	 */
	public $action_scheduler_service;

	/**
	 * Array mapping payment method string IDs to classes
	 *
	 * @var WC_Stripe_UPE_Payment_Method[]
	 */
	public $payment_methods = [];

	/**
	 * Should we capture Credit cards
	 *
	 * @var bool
	 */
	public $capture;

	/**
	 * Do we accept Payment Request?
	 *
	 * @var bool
	 */
	public $payment_request;

	/**
	 * Inline CC form styling
	 *
	 * @var string
	 */
	public $inline_cc_form;

	/**
	 * Order pay intent
	 */
	private $order_pay_intent;

	/**
	 * Constructor
	 */
	public function __construct() {
		$this->id           = self::ID;
		$this->method_title = __( 'Stripe', 'woocommerce-gateway-stripe' );
		/* translators: link */
		$this->method_description = __( 'Accept debit and credit cards in 135+ currencies, methods such as SEPA, and one-touch checkout with Apple Pay.', 'woocommerce-gateway-stripe' );
		$this->has_fields         = true;
		$this->supports           = [
			'products',
			'refunds',
			'tokenization',
			'add_payment_method',
		];

		$enabled_payment_methods = $this->get_upe_enabled_payment_method_ids();
		$is_sofort_enabled       = in_array( WC_Stripe_Payment_Methods::SOFORT, $enabled_payment_methods, true );

		$main_settings = WC_Stripe_Helper::get_stripe_settings();

		$this->payment_methods = [];
		foreach ( self::UPE_AVAILABLE_METHODS as $payment_method_class ) {
			// Sofort is discontinued and never offered at checkout. Keep it instantiated for
			// stores that still have it enabled (preserves subscription renewal hooks) and on
			// the order details page / refund requests so old Sofort orders can be refunded.
			if ( WC_Stripe_UPE_Payment_Method_Sofort::class === $payment_method_class && ! $is_sofort_enabled && ! $this->is_order_details_page() && ! $this->is_refund_request() ) {
				continue;
			}

			// Show giropay only on the orders page to allow refunds. It was deprecated.
			if ( WC_Stripe_UPE_Payment_Method_Giropay::class === $payment_method_class && ! $this->is_order_details_page() && ! $this->is_refund_request() ) {
				continue;
			}

			$payment_method                                     = new $payment_method_class();
			$this->payment_methods[ $payment_method->get_id() ] = $payment_method;
		}

		$this->intent_controller        = new WC_Stripe_Intent_Controller();
		$this->action_scheduler_service = new WC_Stripe_Action_Scheduler_Service();

		// Load the form fields.
		$this->init_form_fields();

		// Load the settings.
		$this->init_settings();

		// Check if subscriptions are enabled and add support for them.
		$this->maybe_init_subscriptions();

		// Check if pre-orders are enabled and add support for them.
		$this->maybe_init_pre_orders();

		$this->title                      = $this->payment_methods['card']->get_title();
		$this->description                = $this->payment_methods['card']->get_description();
		$this->enabled                    = $this->get_option( 'enabled' );
		$this->sepa_tokens_for_ideal      = 'yes' === $this->get_option( 'sepa_tokens_for_ideal' );
		$this->sepa_tokens_for_bancontact = 'yes' === $this->get_option( 'sepa_tokens_for_bancontact' );
		$this->saved_cards                = 'yes' === $this->get_option( 'saved_cards' );
		$this->testmode                   = WC_Stripe_Mode::is_test();
		$this->publishable_key            = ! empty( $main_settings['publishable_key'] ) ? $main_settings['publishable_key'] : '';
		$this->secret_key                 = ! empty( $main_settings['secret_key'] ) ? $main_settings['secret_key'] : '';
		$this->statement_descriptor       = ! empty( $main_settings['statement_descriptor'] ) ? $main_settings['statement_descriptor'] : '';

		// Title shows the count of enabled payment methods in settings page only.
		if ( isset( $_GET['page'] ) && 'wc-settings' === $_GET['page'] && isset( $_GET['tab'] ) && 'checkout' === $_GET['tab'] ) {
			$enabled_payment_methods_count = count( $enabled_payment_methods );
			$this->title                   = $enabled_payment_methods_count ?
				/* translators: $1. Count of enabled payment methods. */
				sprintf( _n( '%d payment method', '%d payment methods', $enabled_payment_methods_count, 'woocommerce-gateway-stripe' ), $enabled_payment_methods_count )
				: $this->method_title;
		}

		if ( $this->testmode ) {
			$this->publishable_key = ! empty( $main_settings['test_publishable_key'] ) ? $main_settings['test_publishable_key'] : '';
			$this->secret_key      = ! empty( $main_settings['test_secret_key'] ) ? $main_settings['test_secret_key'] : '';
		}

		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, [ $this, 'process_admin_options' ] );

		add_action( 'wp_footer', [ $this, 'payment_scripts' ] );

		// Priority 5 keeps this row directly below Order Total and above the Stripe Fee (10) and Payout (20) rows.
		add_action( 'woocommerce_admin_order_totals_after_total', [ $this, 'display_paid_by_customer_amount' ], 5 );
		// Display the correct fees on the order page.
		add_action( 'woocommerce_admin_order_totals_after_total', [ $this, 'display_order_fee' ] );
		add_action( 'woocommerce_admin_order_totals_after_total', [ $this, 'display_order_payout' ], 20 );

		// Needed for 3DS compatibility when checking out with PRBs.
		add_filter( 'woocommerce_payment_successful_result', [ $this, 'modify_successful_payment_result' ], 99999, 2 );

		// Update the current request logged_in cookie after a guest user is created to avoid nonce inconsistencies.
		add_action( 'set_logged_in_cookie', [ $this, 'set_cookie_on_current_request' ] );

		add_filter( 'woocommerce_saved_payment_methods_list', [ $this, 'filter_saved_payment_methods_list' ], 10, 2 );

		// Include the converted currency information in the order total on the order received page and in the My Account orders list.
		add_filter( 'woocommerce_get_formatted_order_total', [ $this, 'add_converted_currency_information' ], 10, 2 );

		// Add a notice about currency conversion when the order currency is different from the store currency on the order details page.
		add_action( 'woocommerce_order_details_after_order_table', [ $this, 'add_currency_conversion_notice' ], 10 );

		// Add a notice about currency conversion in the order confirmation emails when the order currency is different from the store currency.
		add_action( 'woocommerce_email_after_order_table', [ $this, 'add_email_currency_conversion_notice' ], 10, 3 );

		// Clear the duplicate-charge record once the shopper reaches the order-received page.
		add_action( 'template_redirect', [ WC_Stripe_Duplicate_Payment_Prevention::class, 'maybe_clear_duplicate_payment_record' ] );
		add_filter( 'woocommerce_thankyou_order_received_text', [ WC_Stripe_Duplicate_Payment_Prevention::class, 'filter_order_received_text' ] );

		// Hide action buttons for pending orders if they take a while to be confirmed.
		add_filter( 'woocommerce_my_account_my_orders_actions', [ $this, 'filter_my_account_my_orders_actions' ], 10, 2 );

		// Allow the display property in inline styles to hide payment method instructions (see `get_testing_instructions_for_optimized_checkout`)
		// And to display notices in the admin pages with stylized action buttons
		add_filter(
			'safe_style_css',
			function ( $styles ) {
				return is_array( $styles ) ? array_merge( $styles, [ 'display' ] ) : [ 'display' ];
			}
		);

		// Add metadata to Stripe intents for easier debugging of BNPL issues.
		add_filter( 'wc_stripe_intent_metadata', [ $this, 'add_bnpl_debug_metadata' ], 10, 2 );
	}

	/**
	 * Returns the payment method instance for the given payment method name.
	 *
	 * @param $payment_method string The payment method name.
	 * @return WC_Stripe_UPE_Payment_Method|null The payment method instance.
	 */
	public static function get_payment_method_instance( $payment_method ) {
		$payment_method_class = self::UPE_AVAILABLE_METHODS[ $payment_method ] ?? null;
		if ( ! $payment_method_class ) {
			return null;
		}
		return new $payment_method_class();
	}

	/**
	 * Returns the HTML for the bundled payment instructions when Optimized Checkout (previously known as Smart Checkout and SPE) is enabled.
	 *
	 * @return string
	 *
	 * @deprecated 10.0.0 Use `WC_Stripe_UPE_Payment_Method_OC::get_testing_instructions()` instead.
	 */
	public static function get_testing_instructions_for_optimized_checkout() {
		wc_deprecated_function( __METHOD__, '10.0.0', 'WC_Stripe_UPE_Payment_Method_OC::get_testing_instructions()' );

		$payment_method = new WC_Stripe_UPE_Payment_Method_OC();
		return $payment_method->get_testing_instructions();
	}

	/**
	 * Expands <number> placeholder tags in testing instructions into copy-to-clipboard button markup.
	 *
	 * Converts `<number>4242...</number>` into a `<button>` wrapping the number text,
	 * with a copy icon and accessible labels.
	 *
	 * @param string $instructions The testing instructions containing <number> tags.
	 * @return string Instructions with <number> tags replaced by copy button HTML.
	 */
	public static function expand_copy_button_markup( $instructions ) {
		$copy_label = esc_attr__( 'Copy to clipboard', 'woocommerce-gateway-stripe' );

		return preg_replace(
			'/<number>(.*?)<\/number>/',
			'<button type="button" class="wc-stripe-copy-test-number" aria-label="' . $copy_label . '" title="' . $copy_label . '"><i></i><span>$1</span></button>',
			$instructions
		) ?? $instructions;
	}

	/**
	 * Removes all saved payment methods when the setting to save cards is disabled.
	 *
	 * @param  array $list         List of payment methods passed from wc_get_customer_saved_methods_list().
	 * @param  int   $customer_id  The customer to fetch payment methods for.
	 * @return array               Filtered list of customers payment methods.
	 */
	public function filter_saved_payment_methods_list( $list, $customer_id ) {
		if ( ! $this->saved_cards ) {
			return [];
		}
		return $list;
	}

	/**
	 * Proceed with current request using new login session (to ensure consistent nonce).
	 *
	 * Only applies during checkout after a customer has been created, to avoid a race condition
	 * with WooPayments + Jetpack that causes the cart to be emptied on My Account registration.
	 *
	 * @param string $cookie New cookie value.
	 */
	public function set_cookie_on_current_request( $cookie ) {
		if (
			did_action( 'woocommerce_created_customer' ) > 0
			&& is_checkout()
		) {
			$_COOKIE[ LOGGED_IN_COOKIE ] = $cookie;
		}
	}

	/**
	 * Hides refund through stripe when payment method does not allow refund
	 *
	 * @param WC_Order $order
	 *
	 * @return array|bool
	 */
	public function can_refund_order( $order ) {
		$upe_payment_type = WC_Stripe_Order_Helper::get_instance()->get_stripe_upe_payment_type( $order );

		if ( ! $upe_payment_type ) {
			return true;
		}

		if ( ! isset( $this->payment_methods[ $upe_payment_type ] ) ) {
			return true;
		}

		return $this->payment_methods[ $upe_payment_type ]->can_refund_via_stripe();
	}

	/**
	 * Gets the payment method's icon.
	 *
	 * @return string The icon HTML.
	 */
	public function get_icon() {
		$icons = WC_Stripe::get_instance()->get_main_stripe_gateway()->payment_icons();
		if ( isset( $icons['cards'] ) ) {
			return apply_filters( 'woocommerce_gateway_icon', $icons['cards'], $this->id );
		}
		return apply_filters( 'woocommerce_gateway_icon', null, $this->id );
	}

	/**
	 * Initialize Gateway Settings Form Fields.
	 */
	public function init_form_fields() {
		$this->form_fields = require WC_STRIPE_PLUGIN_PATH . '/includes/admin/stripe-settings.php';
		unset( $this->form_fields['inline_cc_form'] );
		unset( $this->form_fields['title'] );
		unset( $this->form_fields['description'] );
	}

	/**
	 * Outputs scripts used for stripe payment
	 */
	public function payment_scripts() {
		if (
			! is_product()
			&& ! WC_Stripe_Helper::has_cart_or_checkout_on_current_page()
			&& ! parent::is_valid_pay_for_order_endpoint()
			&& ! is_add_payment_method_page() ) {
			return;
		}

		if ( is_product() && ! WC_Stripe_Helper::should_load_scripts_on_product_page() ) {
			return;
		}

		if ( is_cart() && ! WC_Stripe_Helper::should_load_scripts_on_cart_page() ) {
			return;
		}

		// Bail if Stripe is not enabled.
		if ( 'no' === $this->enabled ) {
			return;
		}

		WC_Stripe_Helper::register_stripe_js();
		wp_enqueue_script( 'stripe' );

		if ( $this->should_skip_full_payment_scripts() ) {
			return;
		}

		$asset_path   = WC_STRIPE_PLUGIN_PATH . '/build/upe-classic.asset.php';
		$version      = WC_STRIPE_VERSION;
		$dependencies = [];
		if ( file_exists( $asset_path ) ) {
			$asset        = require $asset_path;
			$version      = is_array( $asset ) && isset( $asset['version'] )
				? $asset['version']
				: $version;
			$dependencies = is_array( $asset ) && isset( $asset['dependencies'] )
				? $asset['dependencies']
				: $dependencies;
		}

		WC_Stripe_Helper::register_checkout_settings_script();
		wp_register_script(
			'wc-stripe-upe-classic',
			WC_STRIPE_PLUGIN_URL . '/build/upe-classic.js',
			array_merge( [ 'stripe', 'wc-checkout', 'jquery-blockui', 'wc-stripe-checkout-settings' ], $dependencies ),
			$version,
			true
		);
		wp_set_script_translations(
			'wc-stripe-upe-classic',
			'woocommerce-gateway-stripe'
		);

		$default_upe_params = $this->javascript_params();

		/**
		 * Filters the UPE classic checkout JavaScript parameters.
		 *
		 * @param array $params UPE JavaScript parameters.
		 */
		$upe_params = apply_filters( 'wc_stripe_upe_params', $default_upe_params );

		// A filter callback returning a non-array must not fatal the checkout.
		// Reuse the pre-filter params rather than regenerating them:
		// javascript_params() has side effects (on the setup-intent success
		// redirect it creates a payment token from the setup intent).
		if ( ! is_array( $upe_params ) ) {
			$upe_params = $default_upe_params;
		}

		// The bootstrap waits for these dependencies' globals before loading the
		// async init chunk; sourcing the list from the build keeps it in sync.
		$upe_params['scriptDependencies'] = $dependencies;

		wp_localize_script(
			'wc-stripe-checkout-settings',
			'wc_stripe_upe_params',
			$upe_params
		);

		wp_register_style(
			'wc-stripe-upe-classic',
			WC_STRIPE_PLUGIN_URL . '/build/upe-classic.css',
			[],
			$version
		);

		wp_register_style( 'stripelink_styles', plugins_url( 'assets/css/stripe-link.css', WC_STRIPE_MAIN_FILE ), [], WC_STRIPE_VERSION );

		wp_enqueue_script( 'wc-stripe-checkout-settings' );
		if ( WC_Stripe_Helper::should_load_classic_checkout_scripts() ) {
			wp_enqueue_script( 'wc-stripe-upe-classic' );
			wp_enqueue_style( 'wc-stripe-upe-classic' );
			wp_enqueue_style( 'stripelink_styles' );
		}
	}

	/**
	 * Returns the JavaScript configuration object used on the product, cart, and checkout pages.
	 *
	 * @return array  The configuration object to be loaded to JS.
	 */
	public function javascript_params() {
		global $wp;

		$is_change_payment_method = $this->is_changing_payment_method_for_subscription();
		$stripe_params            = [
			'gatewayId'    => self::ID,
			'title'        => $this->title,
			'isUPEEnabled' => true,
			'key'          => $this->publishable_key,
			'locale'       => WC_Stripe_Helper::convert_wc_locale_to_stripe_locale( get_locale() ),
			'apiVersion'   => WC_Stripe_API::STRIPE_API_VERSION,
		];

		// Lets the client detect when another plugin's Stripe.js build won the shared `stripe` handle.
		$stripe_params['stripeJsVersion'] = WC_Stripe_Helper::get_stripe_js_version();

		$enabled_billing_fields = [];
		foreach ( WC()->checkout()->get_checkout_fields( 'billing' ) as $billing_field => $billing_field_options ) {
			if ( ! isset( $billing_field_options['enabled'] ) || $billing_field_options['enabled'] ) {
				$enabled_billing_fields[] = $billing_field;
			}
		}

		$express_checkout_helper = $this->get_express_checkout_helper();

		$is_signup_on_checkout_allowed = 'yes' === get_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' )
			|| ( $this->is_subscription_item_in_cart() && 'yes' === get_option( 'woocommerce_enable_signup_from_checkout_for_subscriptions', 'no' ) );

		$stripe_params['isLoggedIn']                        = is_user_logged_in();
		$stripe_params['isPayerPhoneRequired']              = 'required' === get_option( 'woocommerce_checkout_phone_field', 'required' );
		$stripe_params['isSignupOnCheckoutAllowed']         = $is_signup_on_checkout_allowed;
		$stripe_params['isCheckout']                        = ( is_checkout() || has_block( 'woocommerce/checkout' ) ) && empty( $_GET['pay_for_order'] ); // wpcs: csrf ok.
		$stripe_params['return_url']                        = $this->get_stripe_return_url();
		$stripe_params['ajax_url']                          = WC_AJAX::get_endpoint( '%%endpoint%%' );
		$stripe_params['wp_ajax_url']                       = admin_url( 'admin-ajax.php' );
		$stripe_params['theme_name']                        = get_option( 'stylesheet' );
		$stripe_params['testMode']                          = $this->testmode;
		$stripe_params['createPaymentIntentNonce']          = wp_create_nonce( 'wc_stripe_create_payment_intent_nonce' );
		$stripe_params['updatePaymentIntentNonce']          = wp_create_nonce( 'wc_stripe_update_payment_intent_nonce' );
		$stripe_params['createSetupIntentNonce']            = wp_create_nonce( 'wc_stripe_create_setup_intent_nonce' );
		$stripe_params['createAndConfirmSetupIntentNonce']  = wp_create_nonce( 'wc_stripe_create_and_confirm_setup_intent_nonce' );
		$stripe_params['updateFailedOrderNonce']            = wp_create_nonce( 'wc_stripe_update_failed_order_nonce' );
		$stripe_params['createCheckoutSessionNonce']        = wp_create_nonce( 'wc_stripe_create_checkout_session_nonce' );
		$stripe_params['updateCheckoutSessionNonce']        = wp_create_nonce( 'wc_stripe_update_checkout_session_nonce' );
		$stripe_params['paymentMethodsConfig']              = $this->get_enabled_payment_method_config();
		$stripe_params['genericErrorMessage']               = __( 'There was a problem processing the payment. Please check your email inbox and refresh the page to try again.', 'woocommerce-gateway-stripe' );
		$stripe_params['accountDescriptor']                 = $this->statement_descriptor;
		$stripe_params['addPaymentReturnURL']               = wc_get_account_endpoint_url( 'payment-methods' );
		$stripe_params['orderReceivedURL']                  = $this->get_return_url(); // $order argument is intentionally left empty as a fallback.
		$stripe_params['enabledBillingFields']              = $enabled_billing_fields;
		$stripe_params['cartContainsSubscription']          = $this->is_subscription_item_in_cart();
		$stripe_params['subscriptionRequiresManualRenewal'] = WC_Stripe_Subscriptions_Helper::is_manual_renewal_required();
		$stripe_params['subscriptionManualRenewalEnabled']  = WC_Stripe_Subscriptions_Helper::is_manual_renewal_enabled();
		$stripe_params['forceSavePaymentMethod']            = WC_Stripe_Helper::should_force_save_payment_method();
		$stripe_params['accountCountry']                    = WC_Stripe::get_instance()->account->get_account_country();
		$stripe_params['isExpressCheckoutEnabled']          = $express_checkout_helper->is_express_checkout_enabled();
		$stripe_params['isAmazonPayEnabled']                = $express_checkout_helper->is_amazon_pay_enabled();
		$stripe_params['isLinkEnabled']                     = $express_checkout_helper->is_link_enabled();
		// `isExpressCheckoutEnabled` aggregates all methods, so Apple/Google Pay need their own
		// flags to apply each wallet's enable and location settings.
		$stripe_params['isApplePayEnabled']  = $express_checkout_helper->is_apple_pay_enabled();
		$stripe_params['isGooglePayEnabled'] = $express_checkout_helper->is_google_pay_enabled();

		if ( $this->testmode ) {
			/**
			 * Filters whether the Stripe Developer Widget should be shown in the UI.
			 * Only available in test mode.
			 *
			 * @since 10.7.0
			 * @param bool $show_stripe_developer_widget Whether the Stripe Developer Widget should be shown in the UI.
			 */
			$show_stripe_developer_widget = (bool) apply_filters( 'wc_stripe_show_stripe_developer_widget', false );
			if ( $show_stripe_developer_widget ) {
				$stripe_params['showStripeDeveloperWidget'] = true;
			}
		}

		/**
		 * Filters the list of permitted font domains for the Stripe Payment Element.
		 * These host names will be used in the client Javascript to identify additional domains
		 * that return text/css resources which include @font-face declarations. Those stylesheets
		 * can then be passed into the Stripe payment element.
		 *
		 * @param string[] $permitted_font_domains List of permitted font domains.
		 * @since 10.6.0
		 */
		$permitted_font_domains = apply_filters( 'wc_stripe_upe_permitted_font_domains', [] );
		if ( is_array( $permitted_font_domains ) ) {
			// Validate that we have unique, non-empty strings, that are also valid domain names.
			$permitted_font_domains = array_map(
				static function ( $domain ) {
					if ( ! is_string( $domain ) ) {
						return false;
					}
					$domain = strtolower( trim( $domain ) );
					// FILTER_VALIDATE_DOMAIN allows host names without a domain, so add basic validation checks for . in the domain name.
					$period_position = strpos( $domain, '.' );
					// No . or . in the first position are both invalid.
					if ( false === $period_position || 0 === $period_position ) {
						return false;
					}
					// Make sure we don't have a . in the last two positions -- all TLDs are 2 or more letters.
					if ( str_contains( substr( $domain, -2 ), '.' ) ) {
						return false;
					}

					return filter_var( $domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME );
				},
				$permitted_font_domains
			);
			// Filter out false values and ensure we have unique values.
			$permitted_font_domains = array_values( array_unique( array_filter( $permitted_font_domains ) ) );

			if ( [] !== $permitted_font_domains ) {
				$stripe_params['permittedFontDomains'] = $permitted_font_domains;
			}
		}

		// OCS-specific params (isOCEnabled, shouldShowOptimizedCheckout, OCLayout, etc.) are
		// injected by {@see WC_Stripe_OCS_Payment_Gateway::javascript_params()}.
		$stripe_params['isOCEnabled']                   = false;
		$stripe_params['shouldShowOptimizedCheckout']   = false;
		$stripe_params['shouldExpandOptimizedCheckout'] = false;
		$stripe_params['isAdaptivePricingEnabled']      = false;

		// Checking for other BNPL extensions.
		$stripe_params['hasAffirmGatewayPlugin'] = WC_Stripe_Helper::has_gateway_plugin_active( WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_AFFIRM );
		$stripe_params['hasKlarnaGatewayPlugin'] = WC_Stripe_Helper::has_gateway_plugin_active( WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_KLARNA );

		$cart_total       = ( WC()->cart ? WC()->cart->get_total( '' ) : 0 );
		$currency         = get_woocommerce_currency();
		$is_pay_for_order = parent::is_valid_pay_for_order_endpoint();

		try {
			// Pay for Order charges the order total set below; the session cart is irrelevant there.
			$stripe_params['cartTotal'] = $is_pay_for_order ? 0 : WC_Stripe_Helper::get_stripe_amount( $cart_total, strtolower( $currency ) );
		} catch ( WC_Stripe_Exception $e ) {
			// An unsupported total must not interrupt checkout page rendering.
			return [];
		}

		$stripe_params['currency'] = $currency;

		// The order key alone validates the endpoint for guest orders, but WooCommerce may
		// still be showing its verify-email form instead of the payment form. Both this
		// array and the Blocks payment method data are printed regardless of that form,
		// so nothing read from the order may be added until verification has passed.
		$pay_for_order_order = null;
		if ( $is_pay_for_order ) {
			$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );
			if ( $order instanceof WC_Order && ! $this->is_pay_for_order_email_verification_pending( $order ) ) {
				$pay_for_order_order = $order;
			}
		}

		// Pass billing details for preloading Payment Element fields and for Radar AVS
		// checks on the Pay for Order, Change Payment Method, and Add Payment Method pages.
		if ( is_wc_endpoint_url( 'add-payment-method' ) || $is_pay_for_order || $is_change_payment_method ) {
			$customer     = WC()->customer instanceof WC_Customer ? WC()->customer : null;
			$billing_data = $this->get_deferred_flow_billing_data( $is_pay_for_order, $pay_for_order_order, $customer );
			if ( $is_change_payment_method && function_exists( 'wcs_get_subscription' ) ) {
				$subscription = wcs_get_subscription( absint( $_GET['change_payment_method'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				if ( $subscription instanceof WC_Order && get_current_user_id() > 0 && $subscription->get_customer_id() === get_current_user_id() ) {
					// Subscriptions can have different billing addresses from the customer's default.
					$billing_data = $this->build_billing_data_from_source( $subscription );
				}
			}
			if ( null !== $billing_data ) {
				$stripe_params['customerBillingData'] = $billing_data;
			}
		}

		if ( $is_pay_for_order || $is_change_payment_method ) {
			$order_id = absint( get_query_var( 'order-pay' ) );
			$order    = $is_pay_for_order ? $pay_for_order_order : wc_get_order( $order_id );

			$stripe_params['orderId'] = $order_id;

			// Make billing country available for subscriptions as well, so country-restricted payment methods can be shown.
			if ( $order instanceof WC_Order ) {
				$stripe_params['customerData'] = [ 'billing_country' => $order->get_billing_country() ];
			}

			if ( WC_Stripe_Subscriptions_Helper::is_subscriptions_enabled() && $is_change_payment_method ) {
				$stripe_params['isChangingPayment']   = true;
				$stripe_params['addPaymentReturnURL'] = wp_sanitize_redirect( esc_url_raw( home_url( add_query_arg( [] ) ) ) );

				if ( $this->is_setup_intent_success_creation_redirection() && isset( $_GET['_wpnonce'] ) && wp_verify_nonce( wc_clean( wp_unslash( $_GET['_wpnonce'] ) ) ) ) {
					$setup_intent_id = isset( $_GET['setup_intent'] ) ? wc_clean( wp_unslash( $_GET['setup_intent'] ) ) : '';
					$token           = $this->create_token_from_setup_intent( $setup_intent_id, wp_get_current_user(), $order );
					if ( $token ) {
						$stripe_params['newTokenFormId'] = '#wc-' . $token->get_gateway_id() . '-payment-token-' . $token->get_id();
					}
				}
				return $stripe_params;
			}

			$stripe_params['isOrderPay'] = true;

			// Additional params for order pay page, when the order was successfully loaded.
			if ( $order instanceof WC_Order ) {
				$order_currency = $order->get_currency();

				try {
					$stripe_params['cartTotal'] = WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order_currency );
				} catch ( WC_Stripe_Exception $e ) {
					return [];
				}

				$stripe_params['currency']       = $order_currency;
				$stripe_params['orderKey']       = $order->get_order_key();
				$stripe_params['orderReturnURL'] = esc_url_raw(
					add_query_arg(
						[
							'order_id'          => $order_id,
							'wc_payment_method' => self::ID,
							'_wpnonce'          => wp_create_nonce( 'wc_stripe_process_redirect_order_nonce' ),
						],
						$this->get_return_url( $order )
					)
				);
			}
		} elseif ( is_wc_endpoint_url( 'add-payment-method' ) ) {
			$stripe_params['isAddPaymentMethod'] = true;
			$stripe_params['cartTotal']          = 0;
			$stripe_params['customerData']       = [ 'billing_country' => $this->get_billing_country_for_checkout() ];
		}

		// Pre-orders and free trial subscriptions don't require payments.
		try {
			$stripe_params['isPaymentNeeded'] = $this->is_payment_needed( isset( $order_id ) ? $order_id : null );
		} catch ( WC_Stripe_Exception $e ) {
			return [];
		}

		// Some saved tokens need to override the default token label on the checkout.
		if ( has_block( 'woocommerce/checkout' ) ) {
			$stripe_params['tokenLabelOverrides'] = WC_Stripe_Payment_Tokens::get_token_label_overrides_for_checkout();
		}

		return array_merge( $stripe_params, WC_Stripe_Helper::get_localized_messages() );
	}

	/**
	 * Returns the express checkout helper used to compute the per-method flags.
	 *
	 * Protected seam so tests can substitute the helper.
	 *
	 * @return WC_Stripe_Express_Checkout_Helper
	 */
	protected function get_express_checkout_helper() {
		return new WC_Stripe_Express_Checkout_Helper();
	}

	/**
	 * Resolves the billing data to localize for the deferred-payment flows (pay for order,
	 * change payment method, add payment method).
	 *
	 * On the pay-for order page, we try to source the billing data from the order, as it's likely the merchant has pre-filled them.
	 * Failing that, we fall back to the customer data, which may be available for the logged in users.
	 *
	 * @param bool             $is_pay_for_order Whether the current page is the validated pay-for-order endpoint.
	 * @param WC_Order|null    $order            The order being paid, or null when not pay-for-order/unavailable.
	 * @param WC_Customer|null $customer         The current customer, or null when unavailable.
	 * @return array|null The billing data array, or null when no usable source exists.
	 */
	public function get_deferred_flow_billing_data( bool $is_pay_for_order, ?WC_Order $order, ?WC_Customer $customer ): ?array {
		if ( $is_pay_for_order && $order instanceof WC_Order && '' !== trim( (string) $order->get_billing_email() ) ) {
			return $this->build_billing_data_from_source( $order );
		}

		if ( $customer instanceof WC_Customer ) {
			return $this->build_billing_data_from_source( $customer );
		}

		return null;
	}

	/**
	 * Builds the billing data array from a billing source.
	 *
	 * @param WC_Order|WC_Customer $source The object to read billing details from.
	 * @return array The billing data array.
	 */
	private function build_billing_data_from_source( $source ): array {
		return [
			'name'    => trim( $source->get_billing_first_name() . ' ' . $source->get_billing_last_name() ),
			'email'   => $source->get_billing_email(),
			'phone'   => $source->get_billing_phone(),
			'address' => [
				'country'     => $source->get_billing_country(),
				'line1'       => $source->get_billing_address_1(),
				'line2'       => $source->get_billing_address_2(),
				'city'        => $source->get_billing_city(),
				'state'       => $source->get_billing_state(),
				'postal_code' => $source->get_billing_postcode(),
			],
		];
	}

	/**
	 * Returns the list of payment methods that should be excluded from the Payment Element in optimized checkout.
	 * The payment method configuration might have some payment methods enabled in Stripe that are not supported in the plugin,
	 * so we need to exclude them from the Payment Element.
	 *
	 * @return string[] List of payment method types to exclude.
	 */
	public function get_excluded_payment_method_types(): array {
		$unsupported_methods = WC_Stripe_Payment_Method_Configurations::get_unsupported_enabled_payment_method_ids_in_pmc();

		$non_excludable_methods = $this->get_non_excludable_payment_method_types();

		// There could be some payment methods in the unsupported list that are not supported in the 'excludedPaymentMethodTypes' parameter
		// of the Payment Element (i.e. link, apple_pay, google_pay, cartes_bancaires etc.). Therefore, we need to exclude them and ensure that the excluded payment method list we send to the client has only
		// payment methods that are supported in the 'excludedPaymentMethodTypes' parameter.
		$excluded_methods = array_filter(
			$unsupported_methods,
			function ( $method ) use ( $non_excludable_methods ) {
				return ! in_array( $method, $non_excludable_methods, true );
			}
		);

		// Country restrictions deliberately hide methods rather than offer them and fail at
		// confirmation. Stripe fixes this list when an Adaptive Pricing Checkout Session is
		// created, so a country change that alters it recreates the session; other OCS flows
		// recompute it on the client.
		$excluded_methods = array_merge( $excluded_methods, $this->get_country_excluded_payment_method_types() );

		// Non-deferred-intent methods (e.g. BLIK, ACSS) can't render inside the Payment Element,
		// so exclude them here; they surface as their own entries in get_enabled_payment_method_config().
		$excluded_methods = array_merge( $excluded_methods, $this->get_non_deferred_payment_method_types() );

		// Always exclude Amazon Pay, as it is shown via Express Checkout and not in the standard Payment Element.
		if ( ! in_array( WC_Stripe_Payment_Methods::AMAZON_PAY, $excluded_methods, true ) ) {
			$excluded_methods[] = WC_Stripe_Payment_Methods::AMAZON_PAY;
		}

		return array_values( array_unique( $excluded_methods ) );
	}

	/**
	 * Returns the enabled-at-checkout methods that don't support deferred intent
	 * (e.g. BLIK, ACSS). These can't render inside the Optimized Checkout Payment
	 * Element, so they are excluded from it and shown as their own entries.
	 *
	 * @return string[] Non-deferred-intent payment method types.
	 */
	private function get_non_deferred_payment_method_types(): array {
		$non_deferred = [];

		foreach ( $this->get_upe_enabled_at_checkout_payment_method_ids() as $method_id ) {
			$payment_method = $this->payment_methods[ $method_id ] ?? null;

			if ( $payment_method instanceof WC_Stripe_UPE_Payment_Method && ! $payment_method->supports_deferred_intent() ) {
				$non_deferred[] = $method_id;
			}
		}

		return $non_deferred;
	}

	/**
	 * Returns the payment method types that can not be excluded from the Payment Element,
	 * combining the base list with the `wc_stripe_ocs_non_excludable_payment_methods` filter.
	 *
	 * @return string[] Payment method types that can not be excluded.
	 */
	protected function get_non_excludable_payment_method_types(): array {
		$non_excludable_methods = WC_Stripe_Payment_Methods::NON_EXCLUDABLE_PAYMENT_METHOD_TYPES;

		/**
		 * Filters the list of additional payment methods that can not be excluded from the Payment Element in optimized checkout.
		 * This list will be added to the base list in {@see WC_Stripe_Payment_Methods::NON_EXCLUDABLE_PAYMENT_METHOD_TYPES}.
		 *
		 * @param string[] $non_excludable_methods List of payment method types that can not be excluded.
		 */
		$custom_non_excludable_methods = apply_filters( 'wc_stripe_ocs_non_excludable_payment_methods', [] );

		if ( is_array( $custom_non_excludable_methods ) && [] !== $custom_non_excludable_methods ) {
			$custom_non_excludable_methods = array_filter( $custom_non_excludable_methods, 'is_string' );
			$non_excludable_methods        = array_unique( array_merge( $custom_non_excludable_methods, $non_excludable_methods ) );
		}

		return $non_excludable_methods;
	}

	/**
	 * Returns the country-derived portion of the excluded payment method types:
	 * methods the current billing country can't use. Recomputed on the frontend
	 * as the country changes; also exposed to the client on its own so the
	 * recompute can subtract exactly this portion from the seed.
	 *
	 * @return string[] Payment method types excluded for the current billing country.
	 */
	protected function get_country_excluded_payment_method_types(): array {
		// The block editor preview has no customer (the country resolves to
		// empty) and no recompute path, so filtering there would blank out
		// every restricted method from the preview.
		if ( is_admin() ) {
			return [];
		}

		$non_excludable_methods = $this->get_non_excludable_payment_method_types();

		return array_values(
			array_filter(
				$this->get_country_restricted_excluded_payment_method_types( $this->get_billing_country_for_checkout() ),
				function ( $method ) use ( $non_excludable_methods ) {
					return ! in_array( $method, $non_excludable_methods, true );
				}
			)
		);
	}

	/**
	 * Returns enabled-at-checkout methods unavailable for the given billing country.
	 *
	 * @param string $billing_country Two-letter ISO billing country, or empty when unknown.
	 * @return string[] Payment method types unavailable in the given country.
	 */
	private function get_country_restricted_excluded_payment_method_types( string $billing_country ): array {
		$billing_country = strtoupper( $billing_country );
		$excluded        = [];

		foreach ( $this->get_upe_enabled_at_checkout_payment_method_ids() as $method_id ) {
			$payment_method = $this->payment_methods[ $method_id ] ?? null;

			if ( ! $payment_method instanceof WC_Stripe_UPE_Payment_Method ) {
				continue;
			}

			// get_available_billing_countries() also narrows domestic-only methods and Klarna —
			// the same source the client `countriesByMethod` recompute reads.
			$method_countries = $payment_method->get_available_billing_countries();

			if ( [] !== $method_countries && ! in_array( $billing_country, $method_countries, true ) ) {
				$excluded[] = $method_id;
			}
		}

		return $excluded;
	}

	/**
	 * Returns the shopper's billing country for checkout-time method gating.
	 * Protected so tests can supply a deterministic country.
	 *
	 * @return string Two-letter ISO billing country, or empty when unknown.
	 */
	protected function get_billing_country_for_checkout(): string {
		// On pay-for-order the order is the source of truth: a guest payer's
		// session customer can hold no (or another) country, and the client
		// can only add to the server-seeded exclusions, never remove them.
		if ( $this->is_valid_pay_for_order_endpoint() ) {
			$order = wc_get_order( absint( get_query_var( 'order-pay' ) ) );

			if ( $order instanceof WC_Order ) {
				return (string) $order->get_billing_country();
			}
		}

		$customer = WC()->customer;

		return $customer instanceof WC_Customer ? (string) $customer->get_billing_country() : '';
	}

	/**
	 * Whether an on-session PaymentIntent should use Dynamic Payment Methods (`automatic_payment_methods`)
	 * instead of an explicit `payment_method_types` list. Requires Optimized Checkout + PMC.
	 *
	 * Excludes flows that already target a known method (saved tokens, express wallets, subscriptions)
	 * and delayed-confirmation methods, whose voucher/QR flow needs the type known before confirmation.
	 *
	 * @param string      $selected_payment_type         The resolved payment method type for the order.
	 * @param bool        $is_using_saved_payment_method  Whether the customer is paying with a saved token.
	 * @param bool        $has_subscription               Whether the order contains a subscription.
	 * @param string|null $express_payment_type           The express payment type, if this is an express payment.
	 *
	 * @return bool
	 */
	private function is_automatic_payment_methods_eligible( string $selected_payment_type, bool $is_using_saved_payment_method, bool $has_subscription, ?string $express_payment_type ): bool {
		if ( ! $this->oc_enabled || ! WC_Stripe_Payment_Method_Configurations::is_enabled() ) {
			return false;
		}

		if ( $is_using_saved_payment_method || $has_subscription || null !== $express_payment_type ) {
			return false;
		}

		if ( in_array( $selected_payment_type, WC_Stripe_Payment_Methods::DELAYED_CONFIRMATION_PAYMENT_METHODS, true ) ) {
			return false;
		}

		// Require a resolved PMC ID so automatic_payment_methods cannot omit payment_method_configuration
		// and fall back to Stripe's account-default configuration.
		return null !== WC_Stripe_Payment_Method_Configurations::get_configuration_id();
	}

	/**
	 * Checks if we are currently on the "Add payment method" page.
	 *
	 * Extracted as a protected method to allow overriding in tests.
	 *
	 * @return bool
	 */
	protected function is_on_add_payment_method_page(): bool {
		return is_add_payment_method_page();
	}

	/**
	 * Whether Optimized Checkout is the active payment strategy for the current request.
	 *
	 * Always false on the base UPE gateway; {@see WC_Stripe_OCS_Payment_Gateway} overrides
	 * with the real page-aware check.
	 *
	 * @return bool
	 */
	public function is_optimized_checkout_active(): bool {
		return false;
	}

	/**
	 * Whether the single OC element should represent Stripe for the current request.
	 *
	 * Always false on the base UPE gateway; {@see WC_Stripe_OCS_Payment_Gateway} overrides
	 * with the real check that also covers the Cart/Checkout block editor.
	 *
	 * @return bool
	 */
	public function should_render_optimized_checkout(): bool {
		return false;
	}

	/**
	 * Checks if we are on a page where the optimized checkout can be shown.
	 *
	 * @return bool True if we are on a page where the optimized checkout can be shown, false otherwise.
	 * @deprecated 10.9.0 Use {@see WC_Stripe_OCS_Payment_Gateway::is_valid_optimized_checkout_page()}; the base UPE gateway is never the OCS variant.
	 */
	public function is_valid_optimized_checkout_page(): bool {
		wc_deprecated_function( __METHOD__, '10.9.0', 'WC_Stripe_OCS_Payment_Gateway::is_valid_optimized_checkout_page' );

		if ( $this->is_on_add_payment_method_page() || $this->is_changing_payment_method_for_subscription() ) {
			return false;
		}

		return is_checkout();
	}

	/**
	 * Gets payment method settings to pass to client scripts
	 *
	 * @return array
	 */
	protected function get_enabled_payment_method_config() {
		$settings = [];

		$enabled_payment_methods = $this->get_upe_enabled_at_checkout_payment_method_ids();
		$original_method_ids     = $enabled_payment_methods;
		$payment_methods         = $this->payment_methods;

		foreach ( $enabled_payment_methods as $payment_method_id ) {
			$payment_method = $payment_methods[ $payment_method_id ];

			$settings[ $payment_method_id ] = [
				'isReusable'             => $payment_method->is_reusable(),
				'title'                  => $payment_method->get_title(),
				'description'            => $payment_method->get_description(),
				'testingInstructions'    => self::expand_copy_button_markup( $payment_method->get_testing_instructions( false, false ) ),
				'showSaveOption'         => $this->should_upe_payment_method_show_save_option( $payment_method ),
				'supportsDeferredIntent' => $payment_method->supports_deferred_intent(),
				'countries'              => $payment_method->get_available_billing_countries(),
				'enabledPaymentMethods'  => $original_method_ids,
			];
		}

		return $settings;
	}

	/**
	 * Returns UPE enabled payment method IDs.
	 *
	 * @return string[]
	 */
	public function get_upe_enabled_payment_method_ids( $force_refresh = false ) {
		return WC_Stripe_Payment_Method_Configurations::get_upe_enabled_payment_method_ids( $force_refresh );
	}

	/**
	 * Returns the list of enabled payment method types that will function with the current checkout.
	 *
	 * @param int|null $order_id
	 * @return string[]
	 */
	public function get_upe_enabled_at_checkout_payment_method_ids( $order_id = null ) {
		$is_automatic_capture_enabled = $this->is_automatic_capture_enabled();
		$available_method_ids         = [];
		$account_domestic_currency    = WC_Stripe::get_instance()->account->get_account_default_currency();
		foreach ( $this->get_upe_enabled_payment_method_ids() as $payment_method_id ) {
			if ( ! isset( $this->payment_methods[ $payment_method_id ] ) ) {
				continue;
			}

			$method = $this->payment_methods[ $payment_method_id ];
			if ( $method->is_enabled_at_checkout( $order_id, $account_domestic_currency ) === false ) {
				continue;
			}

			if ( ! $is_automatic_capture_enabled && $method->requires_automatic_capture() ) {
				continue;
			}

			$available_method_ids[] = $payment_method_id;
		}

		return $available_method_ids;
	}

	/**
	 * Returns the list of available payment method types for UPE.
	 * See https://docs.stripe.com/payments/accept-a-payment?platform=web&ui=elements#web-create-intent for a complete list.
	 *
	 * @return string[]
	 */
	public function get_upe_available_payment_methods() {
		// If the payment method configurations API is not enabled, fall back to determining available payment methods
		// based on the plugin's internal logic.
		if ( ! WC_Stripe_Payment_Method_Configurations::is_enabled() ) {
			$available_payment_methods = [];

			foreach ( $this->payment_methods as $payment_method ) {
				if ( is_callable( [ $payment_method, 'is_available_for_account_country' ] ) && ! $payment_method->is_available_for_account_country() ) {
					continue;
				}
				// Amazon Pay is not available when taxes are based on the customer billing address.
				if ( wc_tax_enabled() && 'billing' === get_option( 'woocommerce_tax_based_on' )
					&& WC_Stripe_Payment_Methods::AMAZON_PAY === $payment_method->get_id() ) {
					continue;
				}
				$available_payment_methods[] = $payment_method->get_id();
			}
			return $available_payment_methods;
		}

		return WC_Stripe_Payment_Method_Configurations::get_upe_available_payment_method_ids();
	}

	/**
	 * Updates the enabled payment methods.
	 *
	 * @param string[] $payment_method_ids_to_enable
	 * @return true|\WP_Error True on success, WP_Error on failure.
	 */
	public function update_enabled_payment_methods( $payment_method_ids_to_enable ) {
		// If the payment method configurations API is not enabled, we fallback to store the enabled payment methods in the DB.
		if ( ! WC_Stripe_Payment_Method_Configurations::is_enabled() ) {
			$currently_enabled_payment_method_ids      = (array) $this->get_option( 'upe_checkout_experience_accepted_payments' );
			$upe_checkout_experience_accepted_payments = [];

			foreach ( self::UPE_AVAILABLE_METHODS as $gateway ) {
				if ( in_array( $gateway::STRIPE_ID, $payment_method_ids_to_enable, true ) ) {
					$upe_checkout_experience_accepted_payments[] = $gateway::STRIPE_ID;
				}
			}
			$this->update_option( 'upe_checkout_experience_accepted_payments', $upe_checkout_experience_accepted_payments );

			// After updating payment methods record tracks events.
			$newly_enabled_methods  = array_diff( $upe_checkout_experience_accepted_payments, $currently_enabled_payment_method_ids );
			$newly_disabled_methods = array_diff( $currently_enabled_payment_method_ids, $payment_method_ids_to_enable );
			WC_Stripe_Payment_Method_Configurations::record_payment_method_settings_event( $newly_enabled_methods, $newly_disabled_methods );

			return true;
		}

		$payment_method_ids_to_update = array_merge(
			$this->get_stripe_supported_payment_methods(),
			[ WC_Stripe_Payment_Methods::APPLE_PAY, WC_Stripe_Payment_Methods::GOOGLE_PAY ]
		);

		return WC_Stripe_Payment_Method_Configurations::update_payment_method_configuration(
			$payment_method_ids_to_enable,
			$payment_method_ids_to_update
		);
	}

	/**
	 * Returns the list of supported payment method types for Stripe.
	 *
	 * @return string[]
	 */
	private function get_stripe_supported_payment_methods() {
		$supported_stripe_ids         = [];
		$available_payment_method_ids = $this->get_upe_available_payment_methods();

		// Return the list if the payment method configurations API is enabled.
		// We don't need any additional filtering as the list is already fetched from the payment method configurations API..
		if ( WC_Stripe_Payment_Method_Configurations::is_enabled() ) {
			return $available_payment_method_ids;
		}

		foreach ( self::UPE_AVAILABLE_METHODS as $gateway_class ) {
			$gateway = new $gateway_class();

			if (
				! in_array( $gateway->get_id(), $available_payment_method_ids, true ) ||
				( $gateway->get_supported_currencies() && ! in_array( get_woocommerce_currency(), $gateway->get_supported_currencies(), true ) )
			) {
				continue;
			}

			$supported_stripe_ids[] = $gateway::STRIPE_ID;
		}

		return $supported_stripe_ids;
	}

	/**
	 * Renders the UPE input fields needed to get the user's payment information on the checkout page
	 */
	public function payment_fields() {
		try {
			$display_tokenization = $this->supports( 'tokenization' ) && is_checkout() && $this->saved_cards;

			// Output the form HTML.
			?>
			<?php if ( ! empty( $this->get_description() ) ) : ?>
				<p><?php echo wp_kses_post( $this->get_description() ); ?></p>
			<?php endif; ?>

			<?php
			if ( $this->testmode ) :
				$this->render_testing_instructions();
			endif;
			?>

			<?php
			$this->render_payment_fields_above_element( $display_tokenization );
			?>

			<fieldset id="wc-stripe-upe-form" class="wc-upe-form wc-payment-form">
				<div class="wc-stripe-upe-element" data-payment-method-type="<?php echo esc_attr( WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID ); ?>"></div>
				<div id="wc-stripe-upe-errors" role="alert"></div>
				<input id="wc-stripe-payment-method-upe" type="hidden" name="wc-stripe-payment-method-upe" />
				<input id="wc_stripe_selected_upe_payment_type" type="hidden" name="wc_stripe_selected_upe_payment_type" />
				<?php // Hidden input for appearance style extraction on non-checkout pages (Add Payment Method, Order Pay). ?>
				<input type="text" id="wc-stripe-hidden-style-input" class="input-text" aria-hidden="true" tabindex="-1" autocomplete="off" style="position:absolute!important;opacity:0!important;pointer-events:none!important;" />
			</fieldset>
			<?php
			$methods_enabled_for_saved_payments = array_filter( $this->get_upe_enabled_payment_method_ids(), [ $this, 'is_enabled_for_saved_payments' ] );
			if ( $this->is_saved_cards_enabled() && ! empty( $methods_enabled_for_saved_payments ) && ! $this->should_hide_save_payment_method_checkbox() ) {
				/** This filter is documented in includes/class-wc-stripe-blocks-support.php. */
				$force_save_payment = ( $display_tokenization && ! apply_filters( 'wc_stripe_display_save_payment_method_checkbox', $display_tokenization ) ) || is_add_payment_method_page() || WC_Stripe_Helper::should_force_save_payment_method();
				$this->save_payment_method_checkbox( $force_save_payment );
			}

			$gateway_id = $this->id;
			/**
			 * This action is documented in includes/payment-methods/class-wc-stripe-upe-payment-method.php.
			 */
			do_action( "wc_stripe_payment_fields_{$gateway_id}", $gateway_id );
		} catch ( Exception $e ) {
			// Output the error message.
			WC_Stripe_Logger::error( 'Error in UPE payment fields.', [ 'error_message' => $e->getMessage() ] );
			?>
			<div>
				<?php
				echo esc_html__( 'An error was encountered when preparing the payment form. Please try again later.', 'woocommerce-gateway-stripe' );
				?>
			</div>
			<?php
		}
	}

	/**
	 * Renders the test-mode testing-instructions block inside payment_fields().
	 *
	 * @return void
	 */
	protected function render_testing_instructions(): void {
		?>
		<p class="testmode-info">
			<?php
			echo wp_kses(
				self::expand_copy_button_markup( $this->get_testing_instructions_payment_method()->get_testing_instructions() ),
				$this->get_testing_instructions_allowed_tags()
			);
			?>
		</p>
		<?php
	}

	/**
	 * The payment method whose testing instructions render in test mode.
	 *
	 * @return WC_Stripe_UPE_Payment_Method
	 */
	protected function get_testing_instructions_payment_method(): WC_Stripe_UPE_Payment_Method {
		return new WC_Stripe_UPE_Payment_Method_CC();
	}

	/**
	 * Allowed HTML tags for testing-instruction output.
	 *
	 * Extracted so subclasses can share the same allowlist when rendering their own instructions.
	 *
	 * @return array
	 */
	protected function get_testing_instructions_allowed_tags(): array {
		return [
			'strong' => [],
			'a'      => [
				'href'   => [],
				'target' => [],
			],
			'button' => [
				'type'       => [],
				'class'      => [],
				'aria-label' => [],
				'title'      => [],
			],
			'i'      => [],
			'span'   => [],
		];
	}

	/**
	 * Renders content between the testing-instructions block and the Payment Element.
	 *
	 * Base UPE only outputs the saved-methods UI when tokenization is active. Subclasses
	 * override to inject extra UI (e.g. OCS currency selector).
	 *
	 * @param bool $display_tokenization Whether tokenization UI should render.
	 */
	protected function render_payment_fields_above_element( bool $display_tokenization ): void {
		if ( $display_tokenization ) {
			$this->tokenization_script();
			$this->saved_payment_methods();
		}
	}

	/**
	 * Whether to hide the store-level save-payment-method checkbox.
	 *
	 * Base UPE hides it when Link is enabled — Link handles save consent via the Payment
	 * Element. Subclasses may override.
	 *
	 * @return bool
	 */
	protected function should_hide_save_payment_method_checkbox(): bool {
		return WC_Stripe_UPE_Payment_Method_Link::is_link_enabled( $this );
	}

	/**
	 * Attaches the currency selector div to the classic checkout page.
	 * This is used to render the currency selector element in the checkout page.
	 *
	 * @return void
	 * @deprecated 10.6.0 This method is no longer used.
	 */
	public function attach_currency_selector_element() {
		wc_deprecated_function( __METHOD__, '10.6.0' );
	}

	/**
	 * Adds the converted currency information to the order total on the order received page and My Account orders when the order is paid with a different currency than the store currency.
	 *
	 * @param string            $formatted_total  Total to display.
	 * @param WC_Abstract_Order $order            Order data.
	 */
	public function add_converted_currency_information( string $formatted_total, $order ): string {
		$presentment_data = $this->get_presentment_data_from_order( $order );
		if ( null === $presentment_data ) {
			return $formatted_total;
		}

		$presentment_currency_upper = strtoupper( $presentment_data['currency'] );
		$currency_symbol            = get_woocommerce_currency_symbol( $presentment_currency_upper );
		$amount                     = WC_Stripe_Helper::get_woocommerce_amount_from_stripe_amount(
			$presentment_data['amount'],
			$presentment_data['currency']
		);

		return $formatted_total . ' (' . $currency_symbol . ' ' . $amount . ' ' . $presentment_currency_upper . ')';
	}

	/**
	 * Returns true if the order's billing country is within the European Economic Area.
	 *
	 * @param WC_Abstract_Order $order The order object.
	 * @return bool
	 */
	private function is_eea_customer( WC_Abstract_Order $order ): bool {
		$billing_country = $order instanceof WC_Order
			? strtoupper( (string) $order->get_billing_country() )
			: '';

		return ! empty( $billing_country ) && in_array( $billing_country, WC_Stripe_Helper::get_european_economic_area_countries(), true );
	}

	/**
	 * Shows a notice to the order received page to inform the customer about the currency conversion
	 * when the order is paid with a different currency than the store currency.
	 *
	 * @param WC_Abstract_Order $order The order object.
	 *
	 * @return void
	 */
	public function add_currency_conversion_notice( WC_Abstract_Order $order ): void {
		$notice_data = $this->get_currency_conversion_notice_data( $order );
		if ( null === $notice_data ) {
			return;
		}

		echo '<p class="woocommerce-info" style="margin-top: 1em;">';
			printf(
				/* translators: %1$s Converted amount and currency. %2$s Store currency. %3$s Exchange rate and currency. */
				esc_html__( 'Currency Conversion: You chose to pay %1$s for this order at an exchange rate of 1 %2$s = %3$s.', 'woocommerce-gateway-stripe' ),
				esc_html( $notice_data['woocommerce_amount'] . ' ' . $notice_data['presentment_currency'] ),
				esc_html( strtoupper( $order->get_currency() ) ),
				esc_html( $notice_data['rate_amount'] . ' ' . $notice_data['presentment_currency'] )
			);
		if ( $this->is_eea_customer( $order ) ) {
			echo ' ' . esc_html__( 'This includes a 3.8% conversion fee above the European Central Bank (ECB) interbank rate.', 'woocommerce-gateway-stripe' );
		}
		echo '</p>';
	}

	/**
	 * Shows a notice in order confirmation emails to inform the customer (or merchant) about the
	 * currency conversion when the order is paid with a different currency than the store currency.
	 *
	 * @since 10.6.0
	 *
	 * @param WC_Abstract_Order $order         Order data.
	 * @param bool              $sent_to_admin Whether the email is being sent to admin or customer.
	 * @param bool              $plain_text    Whether the email is plain text (no HTML).
	 * @return void
	 */
	public function add_email_currency_conversion_notice( $order, bool $sent_to_admin = false, bool $plain_text = false ): void {
		$notice_data = $this->get_currency_conversion_notice_data( $order );
		if ( null === $notice_data ) {
			return;
		}

		$converted_amount = $notice_data['woocommerce_amount'] . ' ' . $notice_data['presentment_currency'];
		$exchange_rate    = $notice_data['rate_amount'] . ' ' . $notice_data['presentment_currency'];
		$order_currency   = strtoupper( $order->get_currency() );

		if ( $plain_text ) {
			if ( $sent_to_admin ) {
				printf(
					"\n%s\n",
					sprintf(
						/* translators: %1$s Converted amount and currency. %2$s Order currency. %3$s Exchange rate and currency. %4$s Original store amount. */
						esc_html__( 'Adaptive Pricing Applied: The customer opted to pay %1$s (1 %2$s = %3$s). Your settlement remains unchanged at the original store price of %4$s.', 'woocommerce-gateway-stripe' ),
						esc_html( $converted_amount ),
						esc_html( $order_currency ),
						esc_html( $exchange_rate ),
						esc_html( $order->get_total() . ' ' . $order_currency )
					)
				);
			} else {
				$customer_message = sprintf(
					/* translators: %1$s Converted amount and currency. %2$s Order currency. %3$s Exchange rate and currency. */
					esc_html__( 'Currency Conversion: You chose to pay %1$s for this order at an exchange rate of 1 %2$s = %3$s.', 'woocommerce-gateway-stripe' ),
					esc_html( $converted_amount ),
					esc_html( $order_currency ),
					esc_html( $exchange_rate )
				);
				if ( $this->is_eea_customer( $order ) ) {
					$customer_message .= ' ' . esc_html__( 'This includes a 3.8% conversion fee above the European Central Bank (ECB) interbank rate.', 'woocommerce-gateway-stripe' );
				}
				printf( "\n%s\n", $customer_message ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $customer_message is already escaped.
			}
			return;
		}

		/**
		 * Filters the inline styles applied to the adaptive pricing currency conversion notice in order emails.
		 *
		 * @since 10.6.0
		 *
		 * @param array $styles {
		 *     Associative array of CSS property => value pairs.
		 *
		 *     @type string $border-color     Border colour (hex or CSS colour value). Default '#007CBA'.
		 *     @type string $border-radius    Border radius. Default '4px'.
		 *     @type string $background-color Background colour (hex or CSS colour value). Default '#F6F5F8'.
		 * }
		 * @param WC_Abstract_Order $order The order the email is being sent for.
		 * @param bool     $sent_to_admin  Whether the email is sent to admin.
		 */
		$styles = apply_filters(
			'wc_stripe_adaptive_pricing_email_notice_styles',
			[
				'border-color'     => '#007CBA',
				'border-radius'    => '4px',
				'background-color' => '#F6F5F8',
			],
			$order,
			$sent_to_admin
		);

		$inline_style = sprintf(
			'margin-top: 1em; margin-bottom: 1em; border: solid 1px %s; border-radius: %s; background-color: %s; padding: 1em 2em;',
			$styles['border-color'] ?? '#007CBA',
			$styles['border-radius'] ?? '4px',
			$styles['background-color'] ?? '#F6F5F8'
		);

		echo '<div style="' . esc_attr( $inline_style ) . '">';

		if ( $sent_to_admin ) {
			$original_price = wc_price(
				$order->get_total(),
				[
					'currency' => $order_currency,
					'in_span'  => false,
				]
			) . ' ' . strtoupper( $order_currency );
			printf(
			/* translators: %1$s Converted amount and currency. %2$s Order currency. %3$s Exchange rate and currency. %4$s Original store amount. */
				esc_html__( 'Adaptive Pricing Applied: The customer opted to pay %1$s (1 %2$s = %3$s). Your settlement remains unchanged at the original store price of %4$s.', 'woocommerce-gateway-stripe' ),
				esc_html( $converted_amount ),
				esc_html( $order_currency ),
				esc_html( $exchange_rate ),
				esc_html( $original_price )
			);
		} else {
			printf(
			/* translators: %1$s Converted amount and currency. %2$s Order currency. %3$s Exchange rate and currency. */
				esc_html__( 'Currency Conversion: You chose to pay %1$s for this order at an exchange rate of 1 %2$s = %3$s.', 'woocommerce-gateway-stripe' ),
				esc_html( $converted_amount ),
				esc_html( $order_currency ),
				esc_html( $exchange_rate )
			);
			if ( $this->is_eea_customer( $order ) ) {
				echo ' ' . esc_html__( 'This includes a 3.8% conversion fee above the European Central Bank (ECB) interbank rate.', 'woocommerce-gateway-stripe' );
			}
		}

		echo '</div>';
	}

	/**
	 * Process the payment for a given order.
	 *
	 * @param int   $order_id Reference.
	 * @param bool  $retry Should we retry on fail.
	 * @param bool  $force_save_source Force save the payment source.
	 * @param mixed $previous_error Any error message from previous request.
	 * @param bool  $use_order_source Whether to use the source, which should already be attached to the order.
	 *
	 * @return array|null An array with result of payment and redirect URL, or nothing.
	 */
	public function process_payment( $order_id, $retry = true, $force_save_source = false, $previous_error = false, $use_order_source = false ) {
		// Fallback for WooCommerce versions before 11.2.0, where Store API checkout never sets
		// `order_awaiting_payment` (classic checkout always has). We need to set the flag so WC core's
		// wc_clear_cart_after_payment() clears the cart when a redirect payment's return
		// doesn't have the session cookie (mobile app/browser handoffs). This removes a paid-for cart
		// from the session.
		// The logic matches WC_Checkout::process_order_payment(), and only adds the value when unset.
		// Skipped for subscription payment-method changes, where $order_id is a
		// non-pending subscription ID, not an order ID.
		$order      = wc_get_order( $order_id );
		$wc_session = WC()->session;
		if ( $order instanceof WC_Order
			&& $order->needs_payment()
			&& $wc_session
			&& is_callable( [ $wc_session, 'set' ] )
			&& ! $this->is_changing_payment_method_for_subscription()
			// Don't set the flag for the pay-for-order path.
			&& ! did_action( 'woocommerce_before_pay_action' )
			&& (string) ( $wc_session->get( 'order_awaiting_payment' ) ?? '' ) !== (string) $order_id
		) {
			$wc_session->set( 'order_awaiting_payment', $order_id );
			// Ensure the flag is saved rather than waiting until the end of the request.
			if ( is_callable( [ $wc_session, 'save_data' ] ) ) {
				$wc_session->save_data();
			}
		}

		$payment_intent_id     = isset( $_POST['wc_payment_intent_id'] ) ? wc_clean( wp_unslash( $_POST['wc_payment_intent_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$checkout_session_id   = isset( $_POST['wc_stripe_checkout_session_id'] ) ? wc_clean( wp_unslash( $_POST['wc_stripe_checkout_session_id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing
		$selected_payment_type = $this->get_selected_payment_method_type_from_request();
		$save_payment_method   = $this->should_save_payment_method_from_request( $order_id, $selected_payment_type );

		if ( $payment_intent_id && ! $this->payment_methods[ $selected_payment_type ]->supports_deferred_intent() ) {
			// Adds customer and metadata to PaymentIntent.
			// These parameters cannot be added upon updating the intent via the `/confirm` API.
			try {
				$this->intent_controller->update_intent( $payment_intent_id, $order_id, $save_payment_method, $selected_payment_type );
			} catch ( Exception $update_intent_exception ) {
				throw new Exception( __( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		}

		// Classic checkout keeps `wc_stripe_checkout_session_id` in the form after a failed Adaptive
		// Pricing attempt, so a retry with a saved token still submits it. The token has to win: a
		// Checkout Session is confirmed client-side and the saved-token path never reaches that code,
		// so routing there would return success for an order nothing ever charged.
		if ( is_string( $checkout_session_id ) && ! empty( $checkout_session_id ) && ! $this->is_using_saved_payment_method() ) {
			// A Checkout Session captures with its own settings, not the store's capture method, so a
			// session stored before the merchant switched to manual capture must not be accepted here.
			if ( ! WC_Stripe_Helper::is_checkout_sessions_available() ) {
				WC_Stripe_Logger::error( 'Checkout Session submitted on a store where Checkout Sessions are not available.', [ 'checkout_session_id' => $checkout_session_id ] );
				return $this->get_checkout_failure_response( WC_Stripe_Checkout_Session_Context::get_unavailable_message() );
			}

			return $this->process_payment_with_checkout_session( $order_id, $checkout_session_id, $save_payment_method, $selected_payment_type );
		}

		// Duplicate-charge guard for the standard checkout charge path (deferred intent and saved
		// tokens). The Adaptive Pricing Checkout Session path above returns first and has its own guard.
		$duplicate_guard_key   = $this->get_duplicate_charge_guard_key( $order );
		$duplicate_guard_owner = null;
		if ( '' !== $duplicate_guard_key ) {
			$duplicate_guard_owner = WC_Stripe_Duplicate_Payment_Prevention::acquire_lock( $duplicate_guard_key );

			// A concurrent submission of the same cart holds the lock and is charging it. Turn this
			// one away without charging; its order stays pending so a retry can resume it. No lock is
			// held here, so this returns before the try/finally that releases it.
			if ( null === $duplicate_guard_owner ) {
				return $this->get_checkout_failure_response( __( 'Your payment is already being processed. Please wait.', 'woocommerce-gateway-stripe' ) );
			}
		}

		try {
			// Hold the lock across the try so the finally below always releases it, even when the
			// already-paid redirect returns early.
			if ( null !== $duplicate_guard_owner && $order instanceof WC_Order ) {
				// A resubmit that landed after the first attempt already paid this cart is redirected to
				// that order instead of charging again.
				$already_paid_order = WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( $order );
				if ( $already_paid_order instanceof WC_Order ) {
					// A guest in another browser session with the same email and cart may be someone
					// else: turn them away without charging and without the paid order's details.
					if ( ! WC_Stripe_Duplicate_Payment_Prevention::is_paid_by_current_shopper( $order ) ) {
						return $this->get_checkout_failure_response( __( 'We already received a payment for this cart. Please check your email for the order confirmation.', 'woocommerce-gateway-stripe' ) );
					}

					$this->cancel_order_superseded_by_paid_cart( $order, $already_paid_order );
					return [
						'result'   => 'success',
						// Flagged so the order-received page can explain the earlier order number.
						'redirect' => add_query_arg( WC_Stripe_Duplicate_Payment_Prevention::REDIRECT_QUERY_ARG, '1', $this->get_return_url( $already_paid_order ) ),
					];
				}
			}

			if ( $order instanceof WC_Order ) {
				try {
					$stored_session_result = $this->retire_stored_checkout_session( $order );
					if ( self::STORED_SESSION_SETTLED === $stored_session_result ) {
						return $this->get_settled_by_earlier_checkout_session_response( $order );
					}
					if ( self::STORED_SESSION_BLOCKS === $stored_session_result ) {
						return $this->get_payment_already_in_progress_response();
					}
				} catch ( WC_Stripe_Exception $e ) {
					// Keep the order pending so the existing Session can still reconcile if retirement failed.
					return $this->handle_process_payment_error( $e, $order, false );
				}
			}

			return $this->process_payment_with_deferred_intent( $order_id );
		} finally {
			if ( null !== $duplicate_guard_owner ) {
				// Record in finally, not only on success: code after payment_complete() (for example a
				// wc_gateway_stripe_process_response callback) can throw or fail the order after the
				// charge, and a resubmit would then charge again. record_paid_order() skips unpaid
				// orders; 3DS/redirect methods are recorded on the async return instead.
				$maybe_paid_order = wc_get_order( $order_id );
				if ( $maybe_paid_order instanceof WC_Order ) {
					WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( $maybe_paid_order );
				}
				WC_Stripe_Duplicate_Payment_Prevention::release_lock( $duplicate_guard_key, $duplicate_guard_owner );
			}
		}
	}

	/**
	 * Builds the per-cart guard key, or '' when the guard should not apply.
	 *
	 * Covers only a genuine "pay the session cart" checkout: pay-for-order, subscription
	 * payment-method changes, and add-payment-method are skipped, and the order must represent the
	 * live cart, so a resubmit of an interrupted checkout is covered but paying an unrelated order is
	 * not.
	 *
	 * @param WC_Order|WC_Order_Refund|bool $order The order being processed.
	 * @return string The md5 cart key, or '' when the guard does not apply.
	 */
	private function get_duplicate_charge_guard_key( $order ): string {
		if ( ! $order instanceof WC_Order ) {
			return '';
		}

		if (
			$this->is_changing_payment_method_for_subscription()
			|| $this->is_on_add_payment_method_page()
			|| did_action( 'woocommerce_before_pay_action' )
			|| is_wc_endpoint_url( 'order-pay' )
		) {
			return '';
		}

		$cart_key = WC_Stripe_Duplicate_Payment_Prevention::get_cart_key( $order );
		if ( '' === $cart_key ) {
			return '';
		}

		$cart = WC()->cart;
		if ( ! $cart instanceof WC_Cart || $cart->is_empty() ) {
			return '';
		}

		// A resubmit still holds the same items, so its order's cart hash matches the live cart;
		// paying a pre-existing order does not.
		if ( ! hash_equals( (string) $order->get_cart_hash(), (string) $cart->get_cart_hash() ) ) {
			return '';
		}

		return WC_Stripe_Duplicate_Payment_Prevention::prepare_cart_key( $order, $cart );
	}

	/**
	 * Builds a checkout failure response that shows the message on both checkouts.
	 *
	 * The Store API (Blocks) reads `errorMessage` and ignores notices; classic checkout reads the notice.
	 *
	 * @param string $message     The message to show the shopper.
	 * @param string $notice_type The classic checkout notice type.
	 * @return array The failure response.
	 */
	private function get_checkout_failure_response( string $message, string $notice_type = 'error' ): array {
		$response = [
			'result'   => 'failure',
			'redirect' => '',
		];

		if ( WC()->is_store_api_request() ) {
			$response['errorMessage'] = $message;
		} else {
			wc_add_notice( $message, $notice_type );
			$response['message'] = $message;
		}

		return $response;
	}

	/**
	 * Cancels the redundant order core minted for a resubmit and empties the cart.
	 *
	 * Only cancels a pending or failed order, so a paid order is never touched. WooCommerce 11.0+
	 * sends the admin "Cancelled order" email on pending to cancelled too, so that email is turned
	 * off here: the order only existed because the shopper submitted the same cart twice.
	 *
	 * @param WC_Order $redundant_order The order core created for the resubmit.
	 * @param WC_Order $paid_order      The order already paid for this cart.
	 * @return void
	 */
	private function cancel_order_superseded_by_paid_cart( WC_Order $redundant_order, WC_Order $paid_order ): void {
		if ( $redundant_order->has_status( [ OrderStatus::PENDING, OrderStatus::FAILED ] ) ) {
			// A closure of our own, so remove_filter() cannot remove another plugin's callback.
			$suppress_email = static function () {
				return false;
			};
			add_filter( 'woocommerce_email_enabled_cancelled_order', $suppress_email );
			try {
				$redundant_order->update_status(
					OrderStatus::CANCELLED,
					sprintf(
						/* translators: %s: order number that was already paid for this cart. */
						__( 'Cancelled to avoid a duplicate charge: this cart was already paid by order #%s.', 'woocommerce-gateway-stripe' ),
						$paid_order->get_order_number()
					)
				);
			} finally {
				remove_filter( 'woocommerce_email_enabled_cancelled_order', $suppress_email );
			}
		}

		if ( WC()->cart instanceof WC_Cart ) {
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Unlinks the order's stored Checkout Session before a new payment attempt, unless its payment may still succeed.
	 *
	 * @since 11.3.0
	 *
	 * @param WC_Order $order                  The order being paid.
	 * @param string   $replacement_session_id The Checkout Session about to be linked, if any.
	 * @return string One of the STORED_SESSION_* constants: the session was retired, it blocks the new attempt (its payment may still succeed, or another request holds the order), or its payment settled the order.
	 * @throws WC_Stripe_Exception When the stored session cannot be checked or expired.
	 */
	private function retire_stored_checkout_session( WC_Order $order, string $replacement_session_id = '' ): string {
		$order_helper        = WC_Stripe_Order_Helper::get_instance();
		$checkout_session_id = $order_helper->get_stripe_checkout_session_id( $order );
		if ( ! is_string( $checkout_session_id ) || '' === $checkout_session_id || $replacement_session_id === $checkout_session_id ) {
			return self::STORED_SESSION_RETIRED;
		}

		// Expiring the session makes Stripe send `checkout.session.expired`, often before it answers. Until the
		// session is unlinked below, that webhook still finds this order through it and would cancel the order
		// this attempt is paying for. While the order is locked, the webhook is only re-queued, and by the time
		// it runs again the session is no longer linked to the order.
		if ( $order_helper->lock_order_payment( $order ) ) {
			return self::STORED_SESSION_BLOCKS;
		}

		$settlement_attempted = false;
		try {
			// Webhooks find an Adaptive Pricing payment only through the session ID stored on the order,
			// since its intent is created before the order exists. Unlinking a session that can still be
			// paid would orphan that payment, and the customer would be charged twice.
			$checkout_session = $this->retrieve_checkout_session( $checkout_session_id );
			// Stripe answers null after repeated invalid API key errors. That says nothing about the session,
			// and passing it on would make `expire_checkout_session_if_open()` retrieve the session again.
			if ( null === $checkout_session ) {
				throw new WC_Stripe_Exception( 'Unable to retrieve the Checkout Session.', WC_Stripe_Checkout_Session_Context::get_unavailable_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			if ( $this->is_checkout_session_missing( $checkout_session_id, $checkout_session ) ) {
				// A test session the connected account doesn't know (after switching to live mode or to another
				// account) can't take a payment here. Keeping it would block every retry for good.
				$checkout_session_status = 'missing';
			} else {
				$checkout_session_status = $this->expire_checkout_session_if_open( $checkout_session_id, $checkout_session );
			}

			if ( 'complete' === $checkout_session_status && $this->may_checkout_session_payment_succeed( $checkout_session, $order ) ) {
				if ( $this->is_checkout_session_paid( $checkout_session ) ) {
					$settlement_attempted = true;
					if ( $this->settle_order_from_paid_checkout_session( $order, $checkout_session, $replacement_session_id ) ) {
						return self::STORED_SESSION_SETTLED;
					}
				}

				// One note per blocked attempt, so a merchant asked about repeated payment attempts can see each of them.
				$order->add_order_note(
					sprintf(
						/* translators: %s: Stripe Checkout Session ID. */
						__( 'Stripe: a new payment attempt was blocked because the payment for Checkout Session %s is still processing or already paid. The customer was not charged again.', 'woocommerce-gateway-stripe' ),
						$checkout_session_id
					)
				);
				return self::STORED_SESSION_BLOCKS;
			}

			if ( ! in_array( $checkout_session_status, [ 'expired', 'complete', 'missing' ], true ) ) {
				throw new WC_Stripe_Exception( 'Checkout Session is not expireable.', WC_Stripe_Checkout_Session_Context::get_unavailable_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			$order_helper->delete_stripe_checkout_session_id( $order );
			$order->save();
			WC_Stripe_Checkout_Session_Context::delete_context( $checkout_session_id );

			return self::STORED_SESSION_RETIRED;
		} finally {
			// Unlocking can save the whole order on HPOS. After settling, the copy read before it is still
			// pending and would be written back over the paid order, so a fresh one is unlocked instead.
			$order_to_unlock = $settlement_attempted ? $order_helper->get_uncached_order( $order ) : null;
			$order_helper->unlock_order_payment( $order_to_unlock ?? $order );
		}
	}

	/**
	 * Checks whether Stripe reports a Checkout Session's payment as received.
	 *
	 * @param object $checkout_session The Checkout Session from Stripe.
	 * @return bool
	 */
	private function is_checkout_session_paid( object $checkout_session ): bool {
		return 'paid' === ( $checkout_session->payment_status ?? '' );
	}

	/**
	 * Settles a pending order from its stored Checkout Session, once Stripe confirms the session was paid.
	 *
	 * The caller must hold the order payment lock, which the webhook and reconciliation also take before settling.
	 *
	 * @since x.x.x
	 *
	 * @param WC_Order $order                The order being paid, as read before the lock.
	 * @param object   $checkout_session     The complete and paid Checkout Session stored on the order.
	 * @param string   $submitted_session_id The Checkout Session the shopper just submitted, if any.
	 * @return bool True when the order is paid afterwards.
	 */
	private function settle_order_from_paid_checkout_session( WC_Order $order, object $checkout_session, string $submitted_session_id ): bool {
		// The checkout page confirms the submitted session once this request succeeds, so it must not be able
		// to charge by then. That holds even when a webhook already paid the order, so it is expired first.
		if ( '' !== $submitted_session_id ) {
			try {
				$this->expire_submitted_checkout_session_for_paid_order( $submitted_session_id, $order );
			} catch ( Throwable $e ) {
				WC_Stripe_Logger::info(
					'Order not settled at checkout: the submitted Checkout Session could not be expired.',
					[
						'order_id'             => $order->get_id(),
						'submitted_session_id' => $submitted_session_id,
						'error_message'        => $e instanceof WC_Stripe_Exception ? $e->getLocalizedMessage() : $e->getMessage(),
					]
				);
				return false;
			}
		}

		$reconciliation = new WC_Stripe_Order_Reconciliation( $this, new WC_Stripe_Webhook_Handler() );
		return $reconciliation->settle_paid_checkout_session( $order, $checkout_session );
	}

	/**
	 * Builds the response for a payment attempt on an order its earlier Checkout Session already paid.
	 *
	 * @since x.x.x
	 *
	 * @param WC_Order $order The paid order.
	 * @return array The success response.
	 */
	private function get_settled_by_earlier_checkout_session_response( WC_Order $order ): array {
		return [
			'result'   => 'success',
			// Flagged so the order-received page tells the shopper they were not charged again.
			'redirect' => add_query_arg( WC_Stripe_Duplicate_Payment_Prevention::REDIRECT_QUERY_ARG, '1', $this->get_return_url( $order ) ),
		];
	}

	/**
	 * Retrieves a Checkout Session from Stripe, returning the raw response, which may be an error.
	 *
	 * @since 11.3.0
	 *
	 * @param string $checkout_session_id Stripe Checkout Session ID.
	 * @return mixed The Stripe response.
	 * @throws WC_Stripe_Exception When the request fails.
	 */
	private function retrieve_checkout_session( string $checkout_session_id ) {
		try {
			return $this->stripe_request( 'checkout/sessions/' . $checkout_session_id );
		} catch ( Exception $e ) {
			throw new WC_Stripe_Exception( $e->getMessage(), WC_Stripe_Checkout_Session_Context::get_unavailable_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Checks whether Stripe reports the Checkout Session as missing on the connected account.
	 *
	 * @since 11.3.0
	 *
	 * @param string $checkout_session_id Stripe Checkout Session ID.
	 * @param mixed  $response            Stripe's response for the session.
	 * @return bool True only for a test session Stripe answers `resource_missing` for.
	 */
	private function is_checkout_session_missing( string $checkout_session_id, $response ): bool {
		// Only a test session is safe to treat as gone, since it never holds real money. A live session
		// can look missing because the store is in test mode or now uses another live account, while its
		// payment still settles on the account that created it. Unlinking it would allow a second charge.
		if ( ! str_starts_with( $checkout_session_id, 'cs_test_' ) ) {
			return false;
		}

		return is_object( $response ) && 'resource_missing' === ( $response->error->code ?? '' );
	}

	/**
	 * Builds the response for a new payment attempt turned away because an earlier one may still succeed.
	 *
	 * @since 11.3.0
	 *
	 * @return array The failure response.
	 */
	private function get_payment_already_in_progress_response(): array {
		return $this->get_checkout_failure_response(
			__( 'A payment for this order is already being processed, so we did not charge you again. You will get a confirmation email once it completes. If you do not, please contact the store.', 'woocommerce-gateway-stripe' ),
			'notice'
		);
	}

	/**
	 * Expires a remote Checkout Session that is still open, so it can no longer take a payment.
	 *
	 * @since 11.3.0
	 *
	 * @param string $checkout_session_id Stripe Checkout Session ID.
	 * @param mixed  $checkout_session    The session as already retrieved from Stripe, or null to retrieve it here.
	 * @return string The Session's status afterwards: `expired`, or the status that made it impossible to expire (for example `complete`).
	 * @throws WC_Stripe_Exception When the Session cannot be retrieved or an open Session cannot be confirmed as expired.
	 */
	private function expire_checkout_session_if_open( string $checkout_session_id, $checkout_session = null ): string {
		$unavailable_message = WC_Stripe_Checkout_Session_Context::get_unavailable_message();
		if ( null === $checkout_session ) {
			$checkout_session = $this->retrieve_checkout_session( $checkout_session_id );
		}
		if (
			! is_object( $checkout_session )
			|| ! isset( $checkout_session->id, $checkout_session->status )
			|| ! is_string( $checkout_session->id )
			|| $checkout_session_id !== $checkout_session->id
			|| ! is_string( $checkout_session->status )
		) {
			throw new WC_Stripe_Exception( 'Unable to retrieve the Checkout Session.', $unavailable_message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		if ( 'open' !== $checkout_session->status ) {
			return $checkout_session->status;
		}

		try {
			$checkout_session = WC_Stripe_API::request( [], 'checkout/sessions/' . $checkout_session_id . '/expire' );
		} catch ( Exception $e ) {
			throw new WC_Stripe_Exception( $e->getMessage(), $unavailable_message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		if (
			! is_object( $checkout_session )
			|| ! isset( $checkout_session->id, $checkout_session->status )
			|| ! is_string( $checkout_session->id )
			|| $checkout_session_id !== $checkout_session->id
			|| 'expired' !== $checkout_session->status
		) {
			throw new WC_Stripe_Exception( 'Unable to expire the Checkout Session.', $unavailable_message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return 'expired';
	}

	/**
	 * Checks whether a completed Checkout Session's payment may still succeed.
	 *
	 * An async method (for example a bank debit) completes the session while the payment is still
	 * processing, and a failed one leaves it completed as well. Only the PaymentIntent tells the two
	 * apart, so anything other than a confirmed failure counts as "may still succeed".
	 *
	 * @since 11.3.0
	 *
	 * @param object   $checkout_session The completed Checkout Session, already validated by `expire_checkout_session_if_open()`.
	 * @param WC_Order $order            The order being paid.
	 * @return bool False only when the payment has definitely failed.
	 * @throws WC_Stripe_Exception When the PaymentIntent cannot be retrieved.
	 */
	private function may_checkout_session_payment_succeed( object $checkout_session, WC_Order $order ): bool {
		$payment_status = isset( $checkout_session->payment_status ) && is_string( $checkout_session->payment_status )
			? $checkout_session->payment_status
			: '';
		$intent_id      = isset( $checkout_session->payment_intent ) && is_string( $checkout_session->payment_intent )
			? $checkout_session->payment_intent
			: '';
		$intent_status  = '';

		if ( 'paid' !== $payment_status ) {
			$intent_status = $this->get_checkout_session_intent_status( $intent_id );
		}

		$failed_intent_statuses = [ WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD, WC_Stripe_Intent_Status::CANCELED ];
		if ( in_array( $intent_status, $failed_intent_statuses, true ) ) {
			// The earlier payment failed and a completed session can't be paid again, so it's safe to replace.
			return false;
		}

		WC_Stripe_Logger::info(
			'Blocking a new payment attempt while the order\'s completed Checkout Session may still be paid.',
			[
				'order_id'            => $order->get_id(),
				'checkout_session_id' => (string) ( $checkout_session->id ?? '' ),
				'payment_status'      => $payment_status,
				'payment_intent_id'   => $intent_id,
				'intent_status'       => $intent_status,
			]
		);

		return true;
	}

	/**
	 * Returns the status of a completed Checkout Session's PaymentIntent.
	 *
	 * @since 11.3.0
	 *
	 * @param string $intent_id The PaymentIntent ID from the session.
	 * @return string The PaymentIntent status.
	 * @throws WC_Stripe_Exception When the PaymentIntent cannot be retrieved.
	 */
	private function get_checkout_session_intent_status( string $intent_id ): string {
		$unavailable_message = WC_Stripe_Checkout_Session_Context::get_unavailable_message();
		if ( '' === $intent_id ) {
			throw new WC_Stripe_Exception( 'The completed Checkout Session has no PaymentIntent.', $unavailable_message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		try {
			$intent = $this->stripe_request( 'payment_intents/' . $intent_id );
		} catch ( Exception $e ) {
			throw new WC_Stripe_Exception( $e->getMessage(), $unavailable_message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		if ( ! is_object( $intent ) || ! isset( $intent->status ) || ! is_string( $intent->status ) ) {
			throw new WC_Stripe_Exception( 'Unable to retrieve the Checkout Session\'s PaymentIntent.', $unavailable_message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $intent->status;
	}

	/**
	 * Process the payment for an order using a deferred intent.
	 *
	 * @param int $order_id WC Order ID to be paid for.
	 *
	 * @return array An array with the result of the payment processing, and a redirect URL on success.
	 */
	private function process_payment_with_deferred_intent( int $order_id ) {
		if ( ! empty( $_POST['wc-stripe-confirmation-token'] ) ) {
			return $this->process_payment_with_confirmation_token( $order_id );
		}

		return $this->process_payment_with_payment_method( $order_id );
	}

	/**
	 * Process the payment for an order that has a checkout session attached.
	 *
	 * @param int    $order_id ID of order to be processed.
	 * @param string $checkout_session_id ID of checkout session to be processed.
	 * @param bool   $save_payment_method Whether to save the payment method.
	 * @param string $selected_payment_type The selected payment type.
	 *
	 * @return array An array with the result of the payment processing, and a redirect URL on success.
	 */
	private function process_payment_with_checkout_session( int $order_id, string $checkout_session_id, bool $save_payment_method = false, string $selected_payment_type = '' ): array {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof \WC_Order ) {
			return [
				'result'   => 'failure',
				'redirect' => '',
			];
		}

		$paid_statuses   = [ OrderStatus::PROCESSING, OrderStatus::COMPLETED ];
		$is_already_paid = $order->has_status( $paid_statuses );
		$paid_intent     = null;

		// The order is only settled once the submitted Session can no longer charge. If expiring it
		// fails first, the order is still pending, so the next submission resumes it and runs this
		// check again; settling first would leave a paid order that core no longer resumes, and the
		// same cart would go on to pay through the open Session on a new order.
		try {
			if ( ! $is_already_paid ) {
				$blocked      = false;
				$rejected     = false;
				$order_helper = WC_Stripe_Order_Helper::get_instance();
				$intent_id    = $order_helper->get_stripe_intent_id( $order );
				if ( is_string( $intent_id ) && '' !== $intent_id ) {
					$stored_session_id = $order_helper->get_stripe_checkout_session_id( $order );
					$owner             = is_string( $stored_session_id ) && '' !== $stored_session_id
						? $this->get_stored_intent_owner( $stored_session_id, $intent_id )
						: 'standalone';
					if ( 'unknown' === $owner ) {
						$blocked = true;
					} elseif ( 'standalone' === $owner ) {
						$rejected = ! WC_Stripe_Checkout_Session_Context::is_linkable_to_order( $checkout_session_id, $order );
						if ( ! $rejected ) {
							$blocked = ! $this->cancel_pending_payment_intent( $order );
						}
					}
				}

				// Even a blocked retry can observe a payment that completed during cancellation.
				$paid_intent     = $this->get_earlier_intent_that_paid_order( $order );
				$is_already_paid = null !== $paid_intent;

				if ( ! $is_already_paid && $rejected ) {
					$message = __( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' );
					try {
						// Amount validation clears the context needed by paid-order expiry, so defer its
						// side effects until the paid check has ruled out reconciliation in this request.
						WC_Stripe_Checkout_Session_Context::with_mutation_lock(
							$checkout_session_id,
							function () use ( $checkout_session_id, $order ): void {
								WC_Stripe_Checkout_Session_Context::validate_for_order( $checkout_session_id, $order );
							}
						);
					} catch ( Exception $e ) {
						WC_Stripe_Logger::error( 'Checkout Session validation failed before order linking.', [ 'error_message' => $e->getMessage() ] );
						$message = $e->getMessage();
					}
					return $this->get_checkout_failure_response( $message );
				}
				if ( ! $is_already_paid && $blocked ) {
					return $this->get_checkout_failure_response( __( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) );
				}
			}

			if ( $is_already_paid ) {
				$this->expire_submitted_checkout_session_for_paid_order( $checkout_session_id, $order );
			}
		} catch ( WC_Stripe_Exception $e ) {
			WC_Stripe_Logger::error(
				'Checkout Session not linked: the order may already be paid and the submitted Session could not be ruled out.',
				[
					'order_id'            => $order->get_id(),
					'checkout_session_id' => $checkout_session_id,
					'error_message'       => $e->getMessage(),
				]
			);

			// An order that is already settled is not resumed by the next submission, so its cart
			// must not stay available to pay through the Session that is still open.
			if ( $order->has_status( $paid_statuses ) && WC()->cart instanceof WC_Cart ) {
				WC()->cart->empty_cart();
			}

			return $this->get_checkout_failure_response( $e->getLocalizedMessage() );
		}

		if ( $is_already_paid ) {
			// Remove cart.
			if ( WC()->cart ) {
				WC()->cart->empty_cart();
			}

			$paid_method_type = '';
			$settle_failed    = false;

			// Core reset the payment method title to the gateway's own when it resumed the order for
			// this submission. Settling writes the payment note and sends the order emails from the
			// title the order carries at that moment, so the title of the method that paid goes on
			// first. Only the title: settling skips an order whose payment method is not this
			// gateway, which is what the ID of a non-card method would make it.
			if ( null !== $paid_intent ) {
				try {
					list( $paid_method_type ) = $this->get_payment_method_data_from_intent( $paid_intent );
					if ( isset( $this->payment_methods[ $paid_method_type ] ) ) {
						$order->set_payment_method_title( $this->payment_methods[ $paid_method_type ]->get_title() );
						$order->save();
					}
				} catch ( Exception $e ) {
					$paid_method_type = '';
					WC_Stripe_Logger::error(
						'Could not restore the payment method title on an order paid by an earlier PaymentIntent.',
						[
							'order_id'      => $order->get_id(),
							// A WC_Stripe_Exception's raw message can be a dump of the whole Stripe response.
							'error_message' => $e instanceof WC_Stripe_Exception ? $e->getLocalizedMessage() : $e->getMessage(),
						]
					);
				}
			}

			// Complete the order the way the shopper's return would have. A `processing` intent has
			// no outcome yet, so its webhook settles the order instead.
			if ( null !== $paid_intent && WC_Stripe_Intent_Status::PROCESSING !== $paid_intent->status ) {
				try {
					$this->verify_intent_after_checkout( $order );
				} catch ( Throwable $e ) {
					// Stripe has taken this payment and the submitted Session is expired, so an error
					// would only invite the shopper to pay again on a new order. They are sent to the
					// order-received page as on a successful return, and the note leaves the order
					// with the merchant.
					$settle_failed = true;

					WC_Stripe_Logger::error(
						'The order was paid by an earlier PaymentIntent but could not be settled.',
						[
							'order_id'      => $order->get_id(),
							// A WC_Stripe_Exception's raw message can be a dump of the whole charge, billing details included.
							'error_message' => $e instanceof WC_Stripe_Exception ? $e->getLocalizedMessage() : $e->getMessage(),
						]
					);

					// The error stays in the log only: it can hold Stripe data, and order notes are
					// kept forever while logs expire.
					$order->add_order_note(
						__( 'Stripe took the payment, but a step after the charge failed. The payment was not charged again. Please review this order, and see the Stripe logs (WooCommerce > Status > Logs) for details.', 'woocommerce-gateway-stripe' )
					);
				}
			}

			// The rest of what the shopper's return records for the method that paid (its gateway ID,
			// and the payment method of any subscriptions) waits for the order to be settled, and is
			// written to a fresh copy because settling works on its own.
			$paid_order = ( '' !== $paid_method_type && ! $settle_failed ) ? wc_get_order( $order->get_id() ) : null;
			if ( $paid_order instanceof WC_Order ) {
				try {
					$this->set_payment_method_title_for_order( $paid_order, $paid_method_type );
				} catch ( Exception $e ) {
					WC_Stripe_Logger::error(
						'Could not record the payment method on an order paid by an earlier PaymentIntent.',
						[
							'order_id'      => $order->get_id(),
							'error_message' => $e instanceof WC_Stripe_Exception ? $e->getLocalizedMessage() : $e->getMessage(),
						]
					);
				}
			}

			// If the order is already completed, redirect user to the order received page. An order
			// paid by an earlier intent skips the Checkout Session return handler: no Session was used,
			// and the handler would read a stale Session still stored on a pending order as a
			// cancelled payment.
			return [
				'result'                                  => 'success',
				'redirect'                                => null !== $paid_intent ? $this->get_return_url( $order ) : $this->get_return_url_for_checkout_session( $order ),
				// Both checkouts confirm the Session in the browser once this request succeeds; the
				// flag tells them to go straight to the redirect instead. A string survives the
				// Store API's payment details serialization, which a boolean does not.
				'wc_stripe_checkout_session_already_paid' => 'yes',
			];
		}

		$order_helper = WC_Stripe_Order_Helper::get_instance();

		try {
			$stored_session_result = $this->retire_stored_checkout_session( $order, $checkout_session_id );
			if ( self::STORED_SESSION_SETTLED === $stored_session_result ) {
				if ( WC()->cart instanceof WC_Cart ) {
					WC()->cart->empty_cart();
				}

				// The browser skips confirming the submitted session on this flag, as for any already-paid order.
				return $this->get_settled_by_earlier_checkout_session_response( $order ) + [ 'wc_stripe_checkout_session_already_paid' => 'yes' ];
			}
			if ( self::STORED_SESSION_BLOCKS === $stored_session_result ) {
				// A paid order is not resumed by the next submission, so a session that could not be expired
				// must not stay payable through the same cart on a new order.
				$current_order = $order_helper->get_uncached_order( $order );
				if ( $current_order && $current_order->is_paid() && WC()->cart instanceof WC_Cart ) {
					WC()->cart->empty_cart();
				}

				return $this->get_payment_already_in_progress_response();
			}
		} catch ( WC_Stripe_Exception $e ) {
			WC_Stripe_Logger::error(
				'Could not retire the order\'s earlier Checkout Session before linking a new one.',
				[
					'order_id'      => $order->get_id(),
					'error_message' => $e->getLocalizedMessage(),
				]
			);
			return $this->get_checkout_failure_response( $e->getLocalizedMessage() );
		}

		try {
			WC_Stripe_Checkout_Session_Context::with_mutation_lock(
				$checkout_session_id,
				function () use ( $checkout_session_id, $order, $order_helper ): void {
					WC_Stripe_Checkout_Session_Context::validate_for_order( $checkout_session_id, $order );
					WC_Stripe_Checkout_Session_Context::mark_linked_to_order( $checkout_session_id, $order );
					$order_helper->update_stripe_checkout_session_id( $order, $checkout_session_id );
				}
			);
		} catch ( Exception $e ) {
			WC_Stripe_Logger::error( 'Checkout Session validation failed before order linking.', [ 'error_message' => $e->getMessage() ] );
			return $this->get_checkout_failure_response( $e->getMessage() );
		}

		// Resolve the method the customer actually picked: for Optimized Checkout the gateway type is
		// always 'card', so prefer the hidden `wc_stripe_selected_upe_payment_type` input when present.
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		$selected_upe_payment_type = isset( $_POST['wc_stripe_selected_upe_payment_type'] )
			? sanitize_text_field( wp_unslash( $_POST['wc_stripe_selected_upe_payment_type'] ) )
			: '';

		$resolved_payment_type   = ( ! empty( $selected_upe_payment_type ) && isset( $this->payment_methods[ $selected_upe_payment_type ] ) )
			? $selected_upe_payment_type
			: $selected_payment_type;
		$resolved_payment_method = $this->payment_methods[ $resolved_payment_type ] ?? null;

		// Persist the 'save-payment-method' flag so the webhook handler can create the token once payment is completed.
		// Saving itself is requested client-side via `checkout.confirm( { savePaymentMethod } )`, which Stripe
		// only honors for cards: Checkout Sessions cannot request `setup_future_usage` for methods that convert
		// to SEPA (Bancontact, iDEAL, Sofort), so for those no reusable method is generated and the webhook
		// skips token creation.
		if ( $save_payment_method && $resolved_payment_method && $resolved_payment_method->is_reusable() ) {
			$order_helper->update_should_save_stripe_payment_method( $order, true );
		}

		$title_payment_type = $resolved_payment_type;

		if ( isset( $this->payment_methods[ $title_payment_type ] ) ) {
			$this->set_payment_method_title_for_order( $order, $title_payment_type );
		}

		$order->save_meta_data();

		// With checkout session, payment is completed on Stripe's side. We do not confirm payment here;
		// the order is updated to paid when the checkout.session.completed webhook fires.
		// Here we only link the session to the order and return the return URL. The URL carries
		// disambiguation params + a nonce so process_checkout_session_redirect() can run on return
		// from a redirect-based payment method and decide whether to land the customer on the
		// order-received page (success) or bounce them back to /checkout (cancel/failure).
		return [
			'result'   => 'success',
			'redirect' => $this->get_return_url_for_checkout_session( $order ),
		];
	}

	/**
	 * Makes sure the Checkout Session submitted for an already-paid order cannot take a payment.
	 *
	 * The checkout page confirms its Session in the browser after this request returns, and a page
	 * running scripts cached from before the already-paid response flag existed ignores that flag.
	 * Expiring the Session is what stops it charging in that case, so a Session that cannot be
	 * shown to be expired or completed fails the request rather than answering success.
	 *
	 * @since 11.3.0
	 *
	 * @param string   $checkout_session_id The Checkout Session ID the checkout page submitted.
	 * @param WC_Order $order               The already-paid order.
	 * @return void
	 * @throws WC_Stripe_Exception When the Session is not the current shopper's to expire, or can still take a payment.
	 */
	private function expire_submitted_checkout_session_for_paid_order( string $checkout_session_id, WC_Order $order ): void {
		$unavailable_message = WC_Stripe_Checkout_Session_Context::get_unavailable_message();

		// The ID comes from the request, so only act on a Session this shopper created and that is
		// not serving another order.
		if ( ! WC_Stripe_Checkout_Session_Context::is_usable_by_current_shopper_for_order( $checkout_session_id, $order ) ) {
			throw new WC_Stripe_Exception( 'The submitted Checkout Session does not belong to the current shopper and order.', $unavailable_message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// A completed Session has already taken its one payment and cannot be confirmed again.
		if ( ! in_array( $this->expire_checkout_session_if_open( $checkout_session_id ), [ 'expired', 'complete' ], true ) ) {
			throw new WC_Stripe_Exception( 'The submitted Checkout Session is still able to take a payment.', $unavailable_message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Returns the PaymentIntent an earlier attempt left on the order, when it already paid for it.
	 *
	 * A Checkout Session is confirmed in the browser with its own PaymentIntent, so it charges
	 * regardless of any intent already on the order. An order stays pending, and is reused by the
	 * next submission, when an earlier payment succeeded on Stripe but the shopper's return never
	 * reached the store. Linking the session then would take a second payment for the same order.
	 *
	 * This only reads from Stripe; it does not change the order. The caller cancels an earlier
	 * intent still awaiting the shopper before linking a replacement Session.
	 *
	 * @since 11.3.0
	 *
	 * @param WC_Order $order The pending order being paid.
	 * @return stdClass|null The earlier intent when it paid for the order, so no session may be linked; null otherwise.
	 * @throws WC_Stripe_Exception When the earlier intent's state cannot be established.
	 */
	private function get_earlier_intent_that_paid_order( WC_Order $order ): ?stdClass {
		$intent_id = WC_Stripe_Order_Helper::get_instance()->get_stripe_intent_id( $order );
		if ( ! is_string( $intent_id ) || '' === $intent_id ) {
			return null;
		}

		$intent = $this->get_intent_from_order( $order );
		if ( ! $intent instanceof stdClass || ! isset( $intent->id, $intent->status ) || ! is_string( $intent->status ) ) {
			throw new WC_Stripe_Exception( 'Unable to retrieve the PaymentIntent stored on the order.', WC_Stripe_Checkout_Session_Context::get_unavailable_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// A setup intent takes no payment, so it cannot be duplicated by the session's charge.
		if ( 'payment_intent' !== ( $intent->object ?? '' ) ) {
			return null;
		}

		if ( ! in_array( $intent->status, WC_Stripe_Intent_Status::SUCCESSFUL_STATUSES, true ) ) {
			return null;
		}

		// A reversed charge no longer pays for the order, and settling it is refused, so treating
		// it as paid would fail every retry of this order. Let the session take the payment instead.
		if ( $this->is_charge_refunded_or_disputed( $this->get_latest_charge_from_intent( $intent ) ) ) {
			return null;
		}

		return $intent;
	}

	/**
	 * Process the payment for an order that has a payment method attached.
	 *
	 * @param int $order_id ID of order to be processed.
	 *
	 * @return array An array with the result of the payment processing, and a redirect URL on success.
	 */
	private function process_payment_with_payment_method( int $order_id ) {
		if ( $this->is_changing_payment_method_for_subscription() ) {
			return $this->process_change_subscription_payment_with_deferred_intent( $order_id );
		}

		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$order = wc_get_order( $order_id );

		try {
			$payment_information = $this->prepare_payment_information_from_request( $order );

			$this->validate_selected_payment_method_type( $payment_information, $order->get_billing_country() );

			// Attempt to acquire lock, bail if already locked
			$is_order_payment_locked = $order_helper->lock_order_payment( $order );
			if ( $is_order_payment_locked ) {
				// If the request is already being processed, return an error.
				return $this->get_checkout_failure_response( __( 'Your payment is already being processed. Please wait.', 'woocommerce-gateway-stripe' ) );
			}

			$payment_needed                = $this->is_payment_needed( $order->get_id() );
			$payment_method_id             = $payment_information['payment_method'];
			$payment_method_details        = $payment_information['payment_method_details'];
			$selected_payment_type         = $payment_information['selected_payment_type'];
			$is_using_saved_payment_method = $payment_information['is_using_saved_payment_method'];
			$upe_payment_method            = $this->resolve_upe_payment_method_for_processing( $payment_information );
			$response_args                 = [];

			$this->set_customer_id_for_order( $order, $payment_information['customer'] );

			// Retrieve the payment method object from Stripe.
			$payment_method = $this->stripe_request( 'payment_methods/' . $payment_method_id );
			// Do not cancel a payable intent when the replacement cannot be validated.
			// Legacy source/card IDs are not validated through the PaymentMethods endpoint.
			if ( $payment_needed && $order instanceof WC_Order && $this->is_type_payment_method( $payment_method_id ) ) {
				$intent_id = $order_helper->get_stripe_intent_id( $order );
				if ( is_string( $intent_id ) && '' !== $intent_id
					&& ( ! is_object( $payment_method ) || is_wp_error( $payment_method ) || isset( $payment_method->error )
						|| ( $payment_method->id ?? '' ) !== $payment_method_id || ! is_string( $payment_method->type ?? null ) || '' === $payment_method->type ) ) {
					$order_helper->unlock_order_payment( $order );
					return $this->get_checkout_failure_response( __( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) );
				}
			}

			// Throw an exception when the payment method is a prepaid card and it's disallowed.
			$this->maybe_disallow_prepaid_card( $payment_method );

			// Until we know other payment methods need this, let's just set for BLIK.
			if ( WC_Stripe_Payment_Methods::BLIK === $selected_payment_type ) {
				$payment_information['payment_method_options'] = $this->get_payment_method_options(
					$selected_payment_type,
					$order,
					$payment_method_details
				);
			}

			$payment_method_lock_owner = null;
			if ( $is_using_saved_payment_method ) {
				$payment_method_lock_owner = WC_Stripe_Option_Lock::acquire( $this->get_payment_method_lock_name( $payment_method_id ), self::PAYMENT_METHOD_LOCK_TTL );
				if ( null === $payment_method_lock_owner ) {
					WC_Stripe_Logger::warning(
						'Saved payment method is already being processed by another checkout; turning this request away.',
						[
							'payment_method_id' => $payment_method_id,
							'order_id'          => $order instanceof WC_Order ? $order->get_id() : null,
						]
					);

					if ( $order instanceof WC_Order ) {
						$order_helper->unlock_order_payment( $order );
					}

					return $this->get_checkout_failure_response( __( 'This saved payment method is already being used. Please try again.', 'woocommerce-gateway-stripe' ) );
				}
			}

			try {
				// Keep these together so another order cannot change the AVS address in between.
				if ( $is_using_saved_payment_method ) {
					$this->update_saved_payment_method_address( $payment_method_id, $order, $payment_method );
				}

				if ( $payment_needed ) {
					// Throw an exception if the minimum order amount isn't met.
					$order_helper->validate_minimum_order_amount( $order );

					if ( $order instanceof WC_Order && ! $this->cancel_pending_payment_intent( $order ) ) {
						$order_helper->unlock_order_payment( $order );
						return $this->get_checkout_failure_response( __( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) );
					}
				}

				// A blocked retry must leave the original payment's reconciliation metadata intact.
				$this->set_payment_method_id_for_order( $order, $payment_method_id );
				if ( '' !== $selected_payment_type ) {
					$this->set_selected_payment_type_for_order( $order, $selected_payment_type );
				}

				if ( $payment_needed ) {
					// Create a payment intent, or update an existing one associated with the order.
					$payment_intent = $this->process_payment_intent_for_order( $order, $payment_information );
				} elseif ( $is_using_saved_payment_method && WC_Stripe_Payment_Methods::CASHAPP_PAY === $selected_payment_type ) {
					// If the payment method is Cash App Pay, the order has no cost, and a saved payment method is used, mark the order as paid.
					$this->maybe_update_source_on_subscription_order(
						$order,
						(object) [
							'payment_method' => $payment_information['payment_method'],
							'customer'       => $payment_information['customer'],
						],
						$this->get_upe_gateway_id_for_order( $upe_payment_method )
					);
					$order->payment_complete();
					$order_helper->unlock_order_payment( $order );

					return [
						'result'   => 'success',
						'redirect' => $this->get_return_url( $order ),
					];
				} else {
					// Create a setup intent, or update an existing one associated with the order.
					$payment_intent = $this->process_setup_intent_for_order( $order, $payment_information );
				}
			} finally {
				if ( null !== $payment_method_lock_owner ) {
					WC_Stripe_Option_Lock::release( $this->get_payment_method_lock_name( $payment_method_id ), $payment_method_lock_owner );
				}
			}

			// Handle saving the payment method in the store.
			// It's already attached to the Stripe customer at this point.
			if ( $payment_information['save_payment_method_to_store'] && $upe_payment_method && $upe_payment_method->get_id() === $upe_payment_method->get_retrievable_type() ) {
				$this->handle_saving_payment_method(
					$order,
					$payment_method_details,
					$selected_payment_type
				);
			} elseif ( $is_using_saved_payment_method ) {
				$this->maybe_update_source_on_subscription_order(
					$order,
					(object) [
						'payment_method' => $payment_information['payment_method'],
						'customer'       => $payment_information['customer'],
					],
					$this->get_upe_gateway_id_for_order( $upe_payment_method )
				);
			}

			// Set the selected UPE payment method type title in the WC order.
			$this->set_payment_method_title_for_order( $order, $selected_payment_type, $payment_method );

			// Save the preferred card brand on the order.
			$this->maybe_set_preferred_card_brand_for_order( $order, $payment_method );

			// Whether the intent now needs the customer to confirm or act (for example a BLIK push or a
			// redirect). Shared by the redirect branch below and the retry status fix in the else.
			$is_awaiting_customer = in_array( $payment_intent->status, WC_Stripe_Intent_Status::REQUIRES_CONFIRMATION_OR_ACTION_STATUSES, true );

			// Updates the redirect URL and add extra meta data to the order if the payment intent requires confirmation or action.
			// Note: BLIK falls into this condition, but we want to skip this logic for it because from this point on,
			// the confirming action is done by the customer and the confirmation comes through webhooks.
			if ( $is_awaiting_customer
				&& WC_Stripe_Payment_Methods::BLIK !== $selected_payment_type ) {
				$wallet_and_voucher_methods        = array_merge( WC_Stripe_Payment_Methods::VOUCHER_PAYMENT_METHODS, WC_Stripe_Payment_Methods::WALLET_PAYMENT_METHODS );
				$contains_wallet_or_voucher_method = $this->is_payment_using_method_types( $wallet_and_voucher_methods, $selected_payment_type, $payment_intent );
				$contains_redirect_next_action     = isset( $payment_intent->next_action->type ) && in_array( $payment_intent->next_action->type, [ 'redirect_to_url', 'alipay_handle_redirect' ], true )
					&& ! empty( $payment_intent->next_action->{$payment_intent->next_action->type}->url );
				if ( ! $contains_wallet_or_voucher_method && ! $contains_redirect_next_action ) {
					// Return the payment method used to process the payment so the block checkout can save the payment method.
					$response_args['payment_method'] = $payment_information['payment_method'];

					// Stripe needs a return_url if the client confirm redirects. It is sent next to the confirm hash,
					// not inside it, so a page still running older JS can parse the hash.
					$response_args['stripe_confirm_return_url'] = $payment_information['return_url'];
				}

				// If the order requires some action from the customer, add meta to the order to prevent it from being cancelled by WooCommerce's hold stock settings.
				$order_helper->set_payment_awaiting_action( $order, false );

				// Prevent processing the payment intent webhooks while also processing the redirect payment (also prevents duplicate Stripe meta stored on the order).
				$order_helper->update_stripe_upe_waiting_for_redirect( $order, true );
				$order->save();

				// Microdeposit verification can take up to 10 days, which can outlast the store's stock hold.
				if ( $order instanceof WC_Order ) {
					$order_helper->maybe_extend_stock_hold_for_ach_microdeposit_verification( $order, $payment_intent, $selected_payment_type );
				}

				$redirect = $this->get_redirect_url( $this->get_return_url( $order ), $payment_intent, $payment_information, $order, $payment_needed );
			} else {
				// On a BLIK retry the latest charge is the earlier failed one; the webhook reports this attempt.
				if ( $is_awaiting_customer && $order instanceof WC_Order && $order->has_status( OrderStatus::FAILED ) ) {
					$order->update_status( OrderStatus::PENDING, __( 'Awaiting payment.', 'woocommerce-gateway-stripe' ) );
				}
				if ( $payment_needed && ! $is_awaiting_customer ) {
					// Use the last charge within the intent to proceed.
					$charge = $this->get_latest_charge_from_intent( $payment_intent );

					// Only process the response if it contains a charge object. Intents with no charge require further action like 3DS and will be processed later.
					if ( $charge ) {
						$this->process_response( $charge, $order );
					}
				} elseif ( in_array( $payment_intent->status, WC_Stripe_Intent_Status::SUCCESSFUL_STATUSES, true ) ) {
					if ( ! $this->has_pre_order( $order ) ) {
						$order->payment_complete();
					} elseif ( $this->maybe_process_pre_orders( $order ) ) {
						$this->mark_order_as_pre_ordered( $order );
					}
				}
				$redirect = $this->get_return_url( $order );
			}

			$order_helper->unlock_order_payment( $order );

			return array_merge(
				[
					'result'   => 'success',
					'redirect' => $redirect,
				],
				$response_args
			);
		} catch ( WC_Stripe_Exception $e ) {
			// Ensure the order is unlocked in case of an exception.
			$order_helper->unlock_order_payment( $order );
			return $this->handle_process_payment_error( $e, $order );
		}
	}

	/**
	 * Lock option name for checkouts that reuse one saved PaymentMethod.
	 *
	 * @param string $payment_method_id Stripe PaymentMethod identifier.
	 * @return string
	 */
	private function get_payment_method_lock_name( string $payment_method_id ): string {
		return self::PAYMENT_METHOD_LOCK_OPTION_PREFIX . md5( $payment_method_id );
	}

	/**
	 * Process the payment for an order that has a confirmation token attached.
	 *
	 * @param int $order_id ID of order to be processed.
	 *
	 * @return array An array with the result of the payment processing, and a redirect URL on success.
	 */
	private function process_payment_with_confirmation_token( int $order_id ) {
		$order = wc_get_order( $order_id );

		try {
			$payment_information = $this->prepare_payment_information_from_request( $order );

			$this->validate_selected_payment_method_type( $payment_information, $order->get_billing_country() );

			$this->set_customer_id_for_order( $order, $payment_information['customer'] );

			$selected_payment_type = $payment_information['selected_payment_type'];

			$payment_needed = $this->is_payment_needed( $order->get_id() );
			if ( $payment_needed && $order instanceof WC_Order && ! $this->cancel_pending_payment_intent( $order ) ) {
				return $this->get_checkout_failure_response( __( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) );
			}

			// Persist the selected payment type (when known) before the intent request so
			// parallel readers (e.g. webhooks fired by the confirmation) see it.
			if ( $order instanceof WC_Order && is_string( $selected_payment_type ) && '' !== $selected_payment_type ) {
				$this->set_selected_payment_type_for_order( $order, $selected_payment_type );
			}

			if ( $payment_needed ) {
				$payment_intent = $this->process_payment_intent_for_order( $order, $payment_information );
			} else {
				// TODO: add confirmation token support, if possible.
				$payment_intent = $this->process_setup_intent_for_order( $order, $payment_information );
			}

			$payment_method_id = $payment_intent->payment_method;
			$this->set_payment_method_id_for_order( $order, $payment_method_id );

			// Retrieve the payment method object from Stripe.
			$payment_method = $this->stripe_request( 'payment_methods/' . $payment_method_id );

			$this->set_payment_method_title_for_order( $order, $selected_payment_type, $payment_method );

			if ( $payment_needed ) {
				// Use the last charge within the intent to proceed.
				$charge = $this->get_latest_charge_from_intent( $payment_intent );

				if ( $charge ) {
					$this->process_response( $charge, $order );
				}
			}

			if ( $payment_information['save_payment_method_to_store'] ) {
				$this->handle_saving_payment_method(
					$order,
					$payment_method,
					$selected_payment_type
				);
			}

			$return_url = $this->get_return_url( $order );

			return [
				'result'   => 'success',
				'redirect' => $return_url,
			];
		} catch ( WC_Stripe_Exception $e ) {
			return $this->handle_process_payment_error( $e, $order );
		}
	}

	/**
	 * Handle errors that occur during the payment processing.
	 *
	 * @param WC_Stripe_Exception $e    The exception that was thrown.
	 * @param WC_Order            $order The order that was being processed.
	 * @param bool                $mark_order_failed Whether to mark the order as failed.
	 *
	 * @return array
	 */
	private function handle_process_payment_error( WC_Stripe_Exception $e, $order, bool $mark_order_failed = true ) {
		$error_message = sprintf(
			/* translators: localized exception message */
			__( 'There was an error processing the payment: %s', 'woocommerce-gateway-stripe' ),
			$e->getLocalizedMessage()
		);

		// If the error message is 'Invalid API Key...', we want to show a more generic error message,
		// as the user won't be able to do anything about it.
		// The log and the order note will still show the full error message for debugging purposes.
		if ( 0 === strpos( $e->getLocalizedMessage(), 'Invalid API Key' ) ) {
			$error_message = __( "We're not able to process this payment. This may be an error on our side. Please contact us if you need any help placing your order.", 'woocommerce-gateway-stripe' );
		}

		wc_add_notice( $error_message, 'error' );

		WC_Stripe_Logger::error( 'Error processing payment for order: ' . $order->get_id(), [ 'error_message' => $e->getMessage() ] );

		/**
		 * This action is documented in includes/compat/trait-wc-stripe-subscriptions.php.
		 */
		do_action( 'wc_gateway_stripe_process_payment_error', $e, $order );

		if ( $mark_order_failed ) {
			$order->update_status(
				OrderStatus::FAILED,
				/* translators: localized exception message */
				sprintf( __( 'Payment failed: %s', 'woocommerce-gateway-stripe' ), $e->getLocalizedMessage() )
			);
		}

		return [
			'result'   => 'failure',
			'redirect' => '',
		];
	}

	/**
	 * Process payment using saved payment method.
	 * This follows `process_payment` from the legacy checkout,
	 * but uses Payment Methods instead of Sources.
	 *
	 * @param int $order_id   The order ID being processed.
	 * @param bool $can_retry Should we retry on fail.
	 *
	 * @deprecated 10.5.0 This method is deprecated and will be removed in a future release.
	 */
	public function process_payment_with_saved_payment_method( $order_id, $can_retry = true ) {
		wc_deprecated_function( __METHOD__, '10.5.0' );

		try {
			$order = wc_get_order( $order_id );

			if ( $this->maybe_process_pre_orders( $order_id ) ) {
				return $this->process_pre_order( $order_id );
			}

			$token = WC_Stripe_Payment_Tokens::get_token_from_request( $_POST );
			if ( ! $token ) {
				throw new WC_Stripe_Exception(
					sprintf(
						/* translators: %s is the order ID */
						__( "We're not able to process this payment. The saved payment method for order %s could not be found.", 'woocommerce-gateway-stripe' ),
						$order_id
					)
				);
			}

			$payment_method          = $this->stripe_request( 'payment_methods/' . $token->get_token(), [], null, 'GET' );
			$prepared_payment_method = $this->prepare_payment_method( $payment_method );

			$this->maybe_disallow_prepaid_card( $payment_method );
			$this->save_payment_method_to_order( $order, $prepared_payment_method );

			WC_Stripe_Logger::info( "Info: Begin processing payment with saved payment method for order $order_id for the amount of {$order->get_total()}" );

			// If we are retrying request, maybe intent has been saved to order.
			$intent = $this->get_intent_from_order( $order );

			$enabled_payment_methods = array_filter( $this->get_upe_enabled_payment_method_ids(), [ $this, 'is_enabled_at_checkout' ] );
			$payment_needed          = $this->is_payment_needed( $order_id );

			if ( $payment_needed ) {
				// This will throw exception if not valid.
				WC_Stripe_Order_Helper::get_instance()->validate_minimum_order_amount( $order );

				$request_details = $this->generate_payment_request( $order, $prepared_payment_method );
				$endpoint        = false !== $intent ? "payment_intents/$intent->id" : 'payment_intents';
				$request         = [
					'payment_method'       => $payment_method->id,
					'payment_method_types' => array_values( $enabled_payment_methods ),
					'amount'               => WC_Stripe_Helper::get_stripe_amount( $order->get_total() ),
					'currency'             => strtolower( $order->get_currency() ),
					'description'          => $request_details['description'],
					'metadata'             => $request_details['metadata'],
					'customer'             => $payment_method->customer,
				];
				if ( false === $intent ) {
					// Only set capture_method for payment methods that support it (e.g., cards).
					// Payment methods like ACH don't support capture_method and will have it omitted from $request_details.
					if ( isset( $request_details['capture'] ) ) {
						$request['capture_method'] = ( 'true' === $request_details['capture'] ) ? 'automatic' : 'manual';
					}
					$request['confirm'] = 'true';
				}

				// If order requires shipping, add the shipping address details to the payment intent request.
				if ( method_exists( $order, 'get_shipping_postcode' ) && ! empty( $order->get_shipping_postcode() ) ) {
					$request['shipping'] = $this->get_address_data_for_payment_request( $order );
				}

				if ( $this->has_subscription( $order_id ) ) {
					$request['setup_future_usage'] = 'off_session';
				}

				// Run the necessary filter to make sure mandate information is added when it's required.
				/** This filter is documented in includes/abstracts/abstract-wc-stripe-payment-gateway.php. */
				$request = apply_filters(
					'wc_stripe_generate_create_intent_request',
					$request,
					$order,
					null // $prepared_source parameter is not necessary for adding mandate information.
				);

				$intent = $this->stripe_request(
					$endpoint,
					$request,
					$order
				);
			} else {
				$endpoint = false !== $intent ? "setup_intents/$intent->id" : 'setup_intents';
				$request  = [
					'payment_method'       => $payment_method->id,
					'payment_method_types' => array_values( $enabled_payment_methods ),
					'customer'             => $payment_method->customer,
				];
				if ( false === $intent ) {
					$request['confirm'] = 'true';

					// SEPA setup intents require mandate data.
					if ( in_array( WC_Stripe_Payment_Methods::SEPA_DEBIT, array_values( $enabled_payment_methods ), true ) ) {
						$request = WC_Stripe_Helper::add_mandate_data( $request );
					}
				}

				$intent = $this->stripe_request( $endpoint, $request );
			}
			$this->save_intent_to_order( $order, $intent );

			if ( ! empty( $intent->error ) ) {
				$this->maybe_remove_non_existent_customer( $intent->error, $order );

				// We want to retry (apparently).
				if ( $this->is_retryable_error( $intent->error ) ) {
					return $this->retry_after_error( $intent, $order, $can_retry );
				}

				$this->throw_localized_message( $intent, $order );
			}

			if ( WC_Stripe_Intent_Status::REQUIRES_ACTION === $intent->status || WC_Stripe_Intent_Status::REQUIRES_CONFIRMATION === $intent->status ) {
				if ( isset( $intent->next_action->type ) && 'redirect_to_url' === $intent->next_action->type && ! empty( $intent->next_action->redirect_to_url->url ) ) {
					return [
						'result'   => 'success',
						'redirect' => $intent->next_action->redirect_to_url->url,
					];
				} else {
					return [
						'result'   => 'success',
						// Include a new nonce for update_order_status to ensure the update order
						// status call works when a guest user creates an account during checkout.
						'redirect' => sprintf(
							'#wc-stripe-confirm-%s:%s:%s:%s',
							$payment_needed ? 'pi' : 'si',
							$order_id,
							$intent->client_secret,
							wp_create_nonce( 'wc_stripe_update_order_status_nonce' )
						),
					];
				}
			}

			list( $payment_method_type, $payment_method_details ) = $this->get_payment_method_data_from_intent( $intent );

			if ( $payment_needed ) {
				// Use the last charge within the intent to proceed.
				$this->process_response( $this->get_latest_charge_from_intent( $intent ), $order );
			} else {
				$order->payment_complete();
			}
			$this->set_payment_method_title_for_order( $order, $payment_method_type );

			// Remove cart.
			if ( isset( WC()->cart ) ) {
				WC()->cart->empty_cart();
			}

			// Return thank you page redirect.
			return [
				'result'   => 'success',
				'redirect' => $this->get_return_url( $order ),
			];

		} catch ( WC_Stripe_Exception $e ) {
			wc_add_notice( $e->getLocalizedMessage(), 'error' );
			WC_Stripe_Logger::error( 'Error processing payment with saved payment method for order: ' . $order_id, [ 'error_message' => $e->getMessage() ] );

			/**
			 * This action is documented in includes/compat/trait-wc-stripe-subscriptions.php.
			 */
			do_action( 'wc_gateway_stripe_process_payment_error', $e, $order );

			/* translators: error message */
			$order->update_status( OrderStatus::FAILED );

			return [
				'result'   => 'fail',
				'redirect' => '',
			];
		}
	}

	/**
	 * Check for a UPE redirect payment method on order received page or setup intent on payment methods page.
	 *
	 * @since 5.6.0
	 * @version 5.6.0
	 */
	public function maybe_process_upe_redirect() {
		if ( $this->is_payment_methods_page() || $this->is_changing_payment_method_for_subscription() ) {
			if ( $this->is_setup_intent_success_creation_redirection() ) {
				if ( isset( $_GET['redirect_status'] ) && 'succeeded' === $_GET['redirect_status'] ) {
					$user_id  = wp_get_current_user()->ID;
					$customer = new WC_Stripe_Customer( $user_id );
					$customer->clear_cache();
					wc_add_notice( __( 'Payment method successfully added.', 'woocommerce-gateway-stripe' ) );

					// The newly created payment method does not inherit the customers' billing info, so we manually
					// trigger an update; in case of failure we log the error and continue because the payment method's
					// billing info will be updated when the customer makes a purchase anyway.
					try {
						$setup_intent_id = isset( $_GET['setup_intent'] ) ? wc_clean( wp_unslash( $_GET['setup_intent'] ) ) : '';
						$subscription    = $this->is_changing_payment_method_for_subscription() ? wcs_get_subscription( absint( $_GET['change_payment_method'] ?? 0 ) ) : null;
						$token           = $this->create_token_from_setup_intent( $setup_intent_id, wp_get_current_user(), $subscription );
						if ( ! $token ) {
							throw new Exception( __( 'Unable to create token for the payment method.', 'woocommerce-gateway-stripe' ) );
						}

						$customer_data         = WC_Stripe_Customer::map_customer_data( null, new WC_Customer( $user_id ) );
						$payment_method_object = $this->stripe_request(
							'payment_methods/' . $token->get_token(),
							[
								'billing_details' => [
									'name'    => $customer_data['name'],
									'email'   => $customer_data['email'],
									'phone'   => $customer_data['phone'],
									'address' => $customer_data['address'],
								],
							]
						);

						/**
						 * Fires after a Stripe payment method is added for a customer.
						 *
						 * @param int    $user_id               User ID.
						 * @param object $payment_method_object Stripe PaymentMethod object.
						 */
						do_action( 'woocommerce_stripe_add_payment_method', $user_id, $payment_method_object );
						wp_safe_redirect( wc_get_account_endpoint_url( 'payment-methods' ) );
					} catch ( Exception $e ) {
						WC_Stripe_Logger::error( 'Error processing UPE redirect payment.', [ 'error_message' => $e->getMessage() ] );
						wc_add_notice( __( 'Unable to add this payment method. Please try again or use an alternative method.', 'woocommerce-gateway-stripe' ), 'error', [ 'icon' => 'error' ] );
					}
				} else {
					wc_add_notice( __( 'Failed to add payment method.', 'woocommerce-gateway-stripe' ), 'error', [ 'icon' => 'error' ] );
				}
			}
			return;
		}

		if ( ! parent::is_valid_order_received_endpoint() ) {
			return;
		}

		$payment_method = isset( $_GET['wc_payment_method'] ) ? wc_clean( wp_unslash( $_GET['wc_payment_method'] ) ) : '';
		if ( self::ID !== $payment_method ) {
			return;
		}

		$is_nonce_valid = isset( $_GET['_wpnonce'] ) && wp_verify_nonce( wc_clean( wp_unslash( $_GET['_wpnonce'] ) ), 'wc_stripe_process_redirect_order_nonce' );
		if ( ! $is_nonce_valid || empty( $_GET['wc_payment_method'] ) ) {
			return;
		}

		$order_id            = isset( $_GET['order_id'] ) ? absint( wc_clean( wp_unslash( $_GET['order_id'] ) ) ) : '';
		$save_payment_method = isset( $_GET['save_payment_method'] ) ? 'yes' === wc_clean( wp_unslash( $_GET['save_payment_method'] ) ) : false;

		if ( ! empty( $_GET['payment_intent_client_secret'] ) ) {
			$intent_id = isset( $_GET['payment_intent'] ) ? wc_clean( wp_unslash( $_GET['payment_intent'] ) ) : '';
			if ( ! $this->is_order_associated_to_payment_intent( $order_id, $intent_id ) ) {
				return;
			}
		} elseif ( ! empty( $_GET['setup_intent_client_secret'] ) ) {
			$intent_id = isset( $_GET['setup_intent'] ) ? wc_clean( wp_unslash( $_GET['setup_intent'] ) ) : '';
			if ( ! $this->is_order_associated_to_setup_intent( $order_id, $intent_id ) ) {
				return;
			}
		} else {
			return;
		}

		if ( empty( $intent_id ) ) {
			return;
		}

		$this->process_upe_redirect_payment(
			$order_id,
			$intent_id,
			$save_payment_method,
			isset( $_GET['pay_for_order'] ) && 'yes' === $_GET['pay_for_order']
		);
	}

	/**
	 * Ensure the order is associated to the payment intent.
	 *
	 * @param int $order_id The order ID.
	 * @param string $intent_id The payment intent ID.
	 * @return bool
	 */
	private function is_order_associated_to_payment_intent( int $order_id, string $intent_id ): bool {
		$order_from_payment_intent = WC_Stripe_Helper::get_order_by_intent_id( $intent_id );
		return $order_from_payment_intent && $order_from_payment_intent->get_id() === $order_id;
	}

	/**
	 * Ensure the order is associated to the setup intent.
	 *
	 * @param int $order_id The order ID.
	 * @param string $intent_id The setup intent ID.
	 * @return bool
	 */
	private function is_order_associated_to_setup_intent( int $order_id, string $intent_id ): bool {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return false;
		}

		// A crafted id could retarget the Stripe API GET below, so validate it before it enters the path.
		if ( ! WC_Stripe_Helper::is_valid_stripe_id( $intent_id, 'seti' ) ) {
			return false;
		}

		$stored_intent_id = WC_Stripe_Order_Helper::get_instance()->get_stripe_setup_intent_id( $order );

		// The stored ID ties the redirect to this order, whatever the billing details.
		return is_string( $stored_intent_id ) && '' !== $stored_intent_id && $stored_intent_id === $intent_id;
	}

	/**
	 * Processes UPE redirect payments.
	 *
	 * @param int    $order_id The order ID being processed.
	 * @param string $intent_id The Stripe setup/payment intent ID for the order payment.
	 * @param bool   $save_payment_method Boolean representing whether payment method for order should be saved.
	 * @param bool $is_pay_for_order True if processing payment from Pay for Order page. Optional.
	 *
	 * @since 5.5.0
	 * @version 5.5.0
	 */
	public function process_upe_redirect_payment( $order_id, $intent_id, $save_payment_method, $is_pay_for_order = false ) {
		$order = wc_get_order( $order_id );

		if ( ! is_object( $order ) ) {
			return;
		}

		if ( $order->has_status( [ OrderStatus::PROCESSING, OrderStatus::COMPLETED, OrderStatus::ON_HOLD ] ) ) {
			return;
		}

		$order_helper = WC_Stripe_Order_Helper::get_instance();

		if ( $order_helper->get_stripe_upe_redirect_processed( $order ) ) {
			return;
		}

		try {
			// First check if the order is already being processed by another request.
			$locked = $order_helper->lock_order_payment( $order );
			if ( $locked ) {
				WC_Stripe_Logger::info( "Skip processing UPE redirect payment for order $order_id for the amount of {$order->get_total()}, order payment is already being processed (locked)" );
				return;
			}

			WC_Stripe_Logger::info( "Begin processing UPE redirect payment for order $order_id for the amount of {$order->get_total()}" );

			$this->process_order_for_confirmed_intent( $order, $intent_id, $save_payment_method );
		} catch ( WC_Stripe_Payment_Cancelled_Exception $e ) {
			if ( $order instanceof WC_Order ) {
				$order_helper->delete_stripe_upe_waiting_for_redirect( $order );
				$order_helper->remove_payment_awaiting_action( $order, false );
			}
			$order_helper->unlock_order_payment( $order );

			WC_Stripe_Logger::info( 'UPE redirect payment cancelled for order: ' . $order_id . '. Reason: ' . $e->getMessage() );
			wc_add_notice( __( 'Your payment was cancelled. Please try again or use a different payment method.', 'woocommerce-gateway-stripe' ), 'notice' );

			$redirect_url = $is_pay_for_order ? $order->get_checkout_payment_url() : wc_get_checkout_url();
			wp_safe_redirect( wp_sanitize_redirect( $redirect_url ) );
			exit;
		} catch ( Exception $e ) {
			// A step after the charge (saving the payment method, a pre-order mark) can throw
			// before the order is marked paid. Failing the order then would send the shopper
			// back to checkout to pay again, so keep them on the order-received page instead
			// and leave it to the webhook to finalize the order.
			// The lock stays held until the finally below, so a webhook can't pay the order
			// between the re-read and the write in record_failure_after_charge().
			$payment_taken = $order instanceof WC_Order
				&& ( $order_helper->is_order_payment_settled( $order ) || $this->is_payment_taken_at_stripe( $order, $intent_id ) );
			if ( $payment_taken ) {
				WC_Stripe_Logger::error(
					"Order $order_id was paid, but processing the UPE redirect after the payment failed.",
					[ 'error_message' => $e->getMessage() ]
				);
				$order_helper->record_failure_after_charge( $order );
				return;
			}

			// exit below skips the finally, so release the lock here.
			$order_helper->unlock_order_payment( $order );

			WC_Stripe_Logger::error( 'Error processing UPE redirect payment for order: ' . $order_id, [ 'error_message' => $e->getMessage() ] );
			/* translators: localized exception message */
			$order->update_status( OrderStatus::FAILED, sprintf( __( 'UPE payment failed: %s', 'woocommerce-gateway-stripe' ), $e->getMessage() ) );

			wc_add_notice( $e->getMessage(), 'error' );

			$redirect_url = '';
			if ( $is_pay_for_order ) {
				$redirect_url = $order->get_checkout_payment_url();
			} else {
				$redirect_url = wc_get_checkout_url();
			}
			wp_safe_redirect( wp_sanitize_redirect( $redirect_url ) );

			exit;
		} finally {
			$order_helper->unlock_order_payment( $order );
		}
	}

	/**
	 * Reports whether Stripe has already taken the money for this order's payment intent.
	 *
	 * A step that runs after the charge can fail while the order still looks unpaid, so the order
	 * status alone can't tell whether failing it would make the shopper pay twice. A succeeded or
	 * requires_capture payment intent means the money is already taken. Setup intents move no
	 * money, so orders that need no payment are never reported as taken.
	 *
	 * @since x.x.x
	 * @param WC_Order $order     The order being processed.
	 * @param string   $intent_id The confirmed payment intent ID.
	 * @return bool
	 */
	public function is_payment_taken_at_stripe( WC_Order $order, $intent_id ): bool {
		if ( empty( $intent_id ) || ! $this->is_payment_needed( $order->get_id() ) ) {
			return false;
		}

		$intent = WC_Stripe_API::retrieve( "payment_intents/$intent_id" );
		if ( ! is_object( $intent ) || is_wp_error( $intent ) || ! empty( $intent->error ) || ! isset( $intent->status ) ) {
			return false;
		}

		$is_taken = in_array(
			$intent->status,
			[ WC_Stripe_Intent_Status::SUCCEEDED, WC_Stripe_Intent_Status::REQUIRES_CAPTURE ],
			true
		);

		// A refund or a lost dispute leaves the intent succeeded, but the money went back.
		return $is_taken && ! $this->is_latest_charge_reversed( $intent );
	}

	/**
	 * Whether the intent's latest charge was refunded or disputed.
	 *
	 * Callers run inside an exception handler, so a failed lookup must not throw. It counts as not
	 * reversed: Stripe did take the money, and failing the order would invite a second payment.
	 *
	 * @since x.x.x
	 * @param object $intent The payment intent.
	 * @return bool
	 */
	private function is_latest_charge_reversed( $intent ): bool {
		try {
			return $this->is_charge_refunded_or_disputed( $this->get_latest_charge_from_intent( $intent ) );
		} catch ( Exception $e ) {
			WC_Stripe_Logger::error( 'Could not check whether the charge was reversed.', [ 'error_message' => $e->getMessage() ] );
			return false;
		}
	}

	/**
	 * Dispatcher for the Checkout Sessions (Adaptive Pricing) return URL. Runs on
	 * the order-received page when `wc_stripe_cs=1` is present in the URL, validates
	 * the CS-specific nonce + endpoint, and forwards to {@see process_checkout_session_redirect()}.
	 *
	 * Kept separate from {@see maybe_process_upe_redirect()} so the working PaymentIntent
	 * dispatcher is not touched and the CS path has its own nonce + validation lifecycle.
	 *
	 * @since 10.6.0
	 */
	public function maybe_process_checkout_session_redirect(): void {
		if ( empty( $_GET['wc_stripe_cs'] ) ) {
			return;
		}

		$payment_method = isset( $_GET['wc_payment_method'] ) ? wc_clean( wp_unslash( $_GET['wc_payment_method'] ) ) : '';
		if ( self::ID !== $payment_method ) {
			return;
		}

		// `wc_clean( wp_unslash( ... ) )` returns array|string, so narrow to string
		// before passing into wp_verify_nonce() / wc_get_order_id_by_order_key() to
		// keep PHPStan (level 8) happy without growing the baseline.
		$raw_nonce = isset( $_GET['_wpnonce'] ) ? wc_clean( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		$nonce     = is_string( $raw_nonce ) ? $raw_nonce : '';
		if ( '' === $nonce || ! wp_verify_nonce( $nonce, 'wc_stripe_process_checkout_session_redirect_nonce' ) ) {
			return;
		}

		if ( ! is_order_received_page() || empty( $_GET['key'] ) ) {
			return;
		}

		$raw_order_key           = wc_clean( wp_unslash( $_GET['key'] ) );
		$order_key               = is_string( $raw_order_key ) ? $raw_order_key : '';
		$order_id_from_order_key = '' === $order_key ? 0 : absint( wc_get_order_id_by_order_key( $order_key ) );
		$order_id_from_query_var = isset( $_GET['order_id'] ) ? absint( wp_unslash( $_GET['order_id'] ) ) : 0;
		if ( ! $order_id_from_order_key || $order_id_from_query_var !== $order_id_from_order_key ) {
			return;
		}

		$is_pay_for_order = isset( $_GET['pay_for_order'] ) && 'yes' === wc_clean( wp_unslash( $_GET['pay_for_order'] ) );

		$this->process_checkout_session_redirect( $order_id_from_order_key, $is_pay_for_order );
	}

	/**
	 * Handles a customer return from the Checkout Sessions (Adaptive Pricing) flow.
	 *
	 * Symmetric to {@see process_upe_redirect_payment()} for the PaymentIntent flow:
	 * fetches the Stripe Checkout Session for the order and decides whether the customer
	 * should land on the order-received page (success) or be bounced back to /checkout
	 * with a notice (cancel/failure). The order is never marked paid here — the
	 * `checkout.session.completed` / `checkout.session.async_payment_*` webhooks are the
	 * durable source of truth for payment completion.
	 *
	 * Cancel/failure branches mirror the PaymentIntent path: customer-initiated
	 * cancellations leave the order pending and add a 'notice'-type notice so the
	 * customer can retry; hard failures move the order to FAILED and add an 'error'
	 * notice. Both redirect to the checkout URL (or pay-for-order URL when applicable).
	 *
	 * @param int  $order_id         The order ID being processed.
	 * @param bool $is_pay_for_order True when the customer is on the pay-for-order endpoint.
	 *
	 * @since 10.6.0
	 */
	public function process_checkout_session_redirect( int $order_id, bool $is_pay_for_order = false ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$order_helper = WC_Stripe_Order_Helper::get_instance();

		// Webhook-already-fired short-circuit: order is in a terminal-success state.
		// Strip the disambiguation query args from the address bar by redirecting
		// to the clean order-received URL.
		if ( $order->has_status( [ OrderStatus::PROCESSING, OrderStatus::COMPLETED, OrderStatus::ON_HOLD ] ) ) {
			wp_safe_redirect( wp_sanitize_redirect( $this->get_return_url( $order ) ) );
			exit;
		}

		// Replay protection: the success handler has already run for this order.
		// Only the success path sets this flag, so cancel/failure returns from a
		// previous attempt don't block a subsequent retry on the same order.
		// Strip the disambiguation query args by redirecting to the clean order-received URL.
		if ( $order_helper->get_stripe_upe_redirect_processed( $order ) ) {
			wp_safe_redirect( wp_sanitize_redirect( $this->get_return_url( $order ) ) );
			exit;
		}

		$locked = $order_helper->lock_order_payment( $order );
		if ( $locked ) {
			WC_Stripe_Logger::info( "Skip processing checkout session redirect for order $order_id, order payment is already being processed (locked)" );
			return;
		}

		try {
			$checkout_session = $this->get_checkout_session_from_order( $order, true, true );
			if ( null === $checkout_session ) {
				// Either the order has no session id (defensive) or the Stripe API call failed.
				// Logged downstream by get_checkout_session_from_order(). Leave the order
				// untouched and let the webhook take over, but still strip the disambiguation
				// query args from the address bar so a refresh doesn't loop on the API.
				$order_helper->unlock_order_payment( $order );
				wp_safe_redirect( wp_sanitize_redirect( $this->get_return_url( $order ) ) );
				exit;
			}

			$status         = isset( $checkout_session->status ) ? $checkout_session->status : '';
			$payment_intent = isset( $checkout_session->payment_intent ) && is_object( $checkout_session->payment_intent )
				? $checkout_session->payment_intent
				: null;
			$payment_error  = $payment_intent && isset( $payment_intent->last_payment_error ) ? $payment_intent->last_payment_error : null;

			// Success: session is complete (paid OR async-pending unpaid like Boleto).
			// Mark the handler as having run so a refresh of the order-received page
			// doesn't fall through into the cancel path while the webhook is still in flight,
			// then strip the disambiguation query args from the address bar.
			if ( 'complete' === $status ) {
				$order_helper->update_stripe_upe_redirect_processed( $order, true );
				$order->save();
				$order_helper->unlock_order_payment( $order );
				wp_safe_redirect( wp_sanitize_redirect( $this->get_return_url( $order ) ) );
				exit;
			}

			// Anything else (open / expired) on a non-terminal order means the customer
			// either cancelled on the redirect provider, the session expired, or there
			// was a hard failure. Disambiguate via last_payment_error if present.
			//
			// NOTE: we intentionally do NOT set `_stripe_upe_redirect_processed` on these
			// branches. The flag is order-scoped and never cleared, so setting it here
			// would block a subsequent retry on the same order (the next return would
			// short-circuit above and skip the bounce/notice logic). Replay protection
			// for cancel/failure is unnecessary because these paths leave the order in
			// a non-terminal state that is safe to re-enter.
			$cancellation_codes = [
				'payment_method_customer_decline',
				'payment_intent_payment_attempt_expired',
			];
			$error_code         = $payment_error && isset( $payment_error->code ) ? $payment_error->code : '';
			$error_message      = $payment_error && isset( $payment_error->message ) ? $payment_error->message : '';

			// Hard failure: a real decline/error reported by the upstream payment provider.
			// An `expired` session (Stripe's own timeout) is never a hard failure — the
			// customer needs a fresh session to retry, regardless of any stale
			// last_payment_error left on the intent from an earlier attempt.
			$is_hard_failure = 'expired' !== $status
				&& ! empty( $error_code )
				&& ! in_array( $error_code, $cancellation_codes, true );

			if ( $is_hard_failure ) {
				WC_Stripe_Logger::error(
					'Checkout session redirect failed for order: ' . $order_id,
					[
						'session_status' => $status,
						'error_code'     => $error_code,
						'error_message'  => $error_message,
					]
				);

				/* translators: localized Stripe error message */
				$order->update_status( OrderStatus::FAILED, sprintf( __( 'Stripe payment failed: %s', 'woocommerce-gateway-stripe' ), $error_message ) );

				wc_add_notice( $error_message, 'error' );
			} else {
				WC_Stripe_Logger::info(
					'Checkout session redirect cancelled for order: ' . $order_id,
					[
						'session_status' => $status,
						'error_code'     => $error_code,
						'error_message'  => $error_message,
					]
				);

				wc_add_notice(
					__( 'Your payment was cancelled. Please try again or use a different payment method.', 'woocommerce-gateway-stripe' ),
					'notice'
				);
			}

			// No explicit $order->save() needed here: the hard-failure branch calls
			// update_status() which persists internally; the cancel branch has no
			// order mutation.
			$redirect_url = $is_pay_for_order ? $order->get_checkout_payment_url() : wc_get_checkout_url();
			$order_helper->unlock_order_payment( $order );
			wp_safe_redirect( wp_sanitize_redirect( $redirect_url ) );
			exit;
		} finally {
			$order_helper->unlock_order_payment( $order );
		}
	}

	/**
	 * Update order and maybe save payment method for an order after an intent has been created and confirmed.
	 *
	 * @param WC_Order $order               Order being processed.
	 * @param string   $intent_id           Stripe setup/payment ID.
	 * @param bool     $save_payment_method Boolean representing whether payment method for order should be saved.
	 */
	public function process_order_for_confirmed_intent( $order, $intent_id, $save_payment_method ) {
		$payment_needed = $this->is_payment_needed( $order->get_id() );

		// Get payment intent to confirm status.
		if ( $payment_needed ) {
			$intent = $this->stripe_request( 'payment_intents/' . $intent_id . '?expand[]=payment_method' );
			$error  = isset( $intent->last_payment_error ) ? $intent->last_payment_error : false;
		} else {
			$intent = $this->stripe_request( 'setup_intents/' . $intent_id . '?expand[]=payment_method&expand[]=latest_attempt' );
			$error  = isset( $intent->last_setup_error ) ? $intent->last_setup_error : false;
		}

		if ( ! empty( $error ) ) {
			$error_message = isset( $error->message ) ? $error->message : '';
			$error_code    = isset( $error->code ) ? $error->code : '';
			WC_Stripe_Logger::error( 'Error when processing payment for order: ' . $order->get_id(), [ 'error_message' => $error_message ] );
			// Treat customer-initiated cancellations (e.g. closing the Klarna popup or letting the
			// redirect session expire) as recoverable: leave the order retryable rather than failing
			// it permanently. These are identified by specific Stripe error codes that mean no payment
			// attempt was made, as opposed to a genuine decline (provider decline, card decline, etc.)
			// which warrants the order being marked as failed.
			$cancellation_codes = [
				'payment_method_customer_decline',        // customer closed the redirect popup.
				'payment_intent_payment_attempt_expired', // session expired without customer action.
			];
			if (
				isset( $intent->status ) &&
				WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD === $intent->status &&
				in_array( $error_code, $cancellation_codes, true )
			) {
				throw new WC_Stripe_Payment_Cancelled_Exception( $error_message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
			throw new WC_Stripe_Exception( __( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$order_helper = WC_Stripe_Order_Helper::get_instance();

		// Validates the intent can be applied to the order.
		try {
			$order_helper->validate_intent_for_order( $order, $intent );
		} catch ( Exception $e ) {
			throw new Exception( __( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// A SetupIntent has no charge, so an empty last_setup_error does not mean success.
		// Intermediate states stay retryable and are finalized by the webhook.
		if ( ! $payment_needed && ( 'setup_intent' !== ( $intent->object ?? '' ) || WC_Stripe_Intent_Status::SUCCEEDED !== ( $intent->status ?? '' ) ) ) {
			return;
		}

		list( $payment_method_type, $payment_method_details ) = $this->get_payment_method_data_from_intent( $intent );

		if ( ! isset( $this->payment_methods[ $payment_method_type ] ) ) {
			return;
		}
		$payment_method = $this->payment_methods[ $payment_method_type ];

		$is_pre_order_placement = $this->has_pre_order( $order->get_id() );

		// A released pre-order paid from the pay page is a regular payment: marking it as
		// pre-ordered again would reset its status and reduce stock a second time.
		if ( $is_pre_order_placement && $payment_needed && $this->is_pre_order_completed( $order->get_id() ) ) {
			$is_pre_order_placement = false;
		}

		if ( $is_pre_order_placement ) {
			// Prepaid pre-orders bypass process_response(), but must meet the same payment requirements.
			if ( $payment_needed && $this->is_charge_refunded_or_disputed( $this->get_latest_charge_from_intent( $intent ) ) ) {
				throw new WC_Stripe_Exception( 'Pre-order charge is refunded or disputed.', __( 'Payment processing failed. Please retry.', 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			// If this is a pre-order, simply mark the order as pre-ordered and allow
			// the subsequent logic to save the payment method and proceed to complete the order.
			$this->mark_order_as_pre_ordered( $order->get_id() );

			// We require to save the payment method if the pre-order is charged upon release.
			$save_payment_method = $save_payment_method || $this->has_pre_order_charged_upon_release( $order );
		}

		if ( $save_payment_method && $payment_method->is_reusable() ) {
			$payment_method_object = null;
			// Redirect methods (e.g. iDEAL/Bancontact) expose their generated SEPA token under the
			// type key; their details always arrive as the array-cast charge details, so the offset
			// access is only reached once the array shape is confirmed.
			if ( $payment_method->get_id() !== $payment_method->get_retrievable_type() && is_array( $payment_method_details ) ) {
				$generated_payment_method_id = $payment_method_details[ $payment_method_type ]->generated_sepa_debit;
				$payment_method_object       = $this->stripe_request( "payment_methods/$generated_payment_method_id", [], null, 'GET' );

				// This is our first opportunity to save the payment method for payment methods that have a different retrievable type. Save it now.
				$payment_method->create_payment_token_for_user( $order->get_customer_id(), $payment_method_object );
			} else {
				$payment_method_object = $intent->payment_method;
			}

			$customer                = $this->get_stripe_customer_from_order( $order );
			$prepared_payment_method = $this->prepare_payment_method( $payment_method_object );

			$customer->clear_cache();
			$this->save_payment_method_to_order( $order, $prepared_payment_method );
			/**
			 * This action is documented in includes/payment-methods/class-wc-stripe-upe-payment-gateway.php.
			 */
			do_action( 'woocommerce_stripe_add_payment_method', $customer->get_user_id(), $payment_method_object );
		}

		// Record the paid cart even if the charge handling throws (for example a
		// wc_gateway_stripe_process_response callback), or a resubmit would charge again.
		// Covers the async return (3DS/SCA and redirect APMs). No-op unless the order is paid.
		try {
			if ( ! $is_pre_order_placement ) {
				if ( $payment_needed ) {
					// Use the last charge within the intent to proceed.
					$this->process_response( $this->get_latest_charge_from_intent( $intent ), $order );
				} else {
					$order->payment_complete();
				}
			}
		} finally {
			// When another request already settled the order, process_response() skips and leaves this
			// copy unpaid; its skip also refreshes the cached order that wc_get_order() returns here.
			$maybe_paid_order = $order->is_paid() ? $order : wc_get_order( $order->get_id() );
			WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( $maybe_paid_order instanceof WC_Order ? $maybe_paid_order : $order );
		}

		$this->save_intent_to_order( $order, $intent );
		$this->set_payment_method_title_for_order( $order, $payment_method_type );

		/**
		 * Fires after the payment method title is set on a confirmed intent, allowing
		 * extensions (e.g. express checkout) to override the title for special cases.
		 *
		 * @since 10.8.0
		 *
		 * @param WC_Order $order               The order or subscription being processed.
		 * @param string   $payment_method_type The Stripe payment method type.
		 */
		do_action( 'wc_stripe_after_set_payment_method_title_for_confirmed_intent', $order, $payment_method_type );

		$order_helper->update_stripe_upe_redirect_processed( $order, true );

		// TODO: This is a stop-gap to fix a critical issue, see
		// https://github.com/woocommerce/woocommerce-gateway-stripe/issues/2536. It would
		// be better if we removed the need for additional meta data in favor of refactoring
		// this part of the payment processing.
		$order_helper->delete_stripe_upe_waiting_for_redirect( $order );

		/**
		 * This meta is to prevent stores with short hold stock settings from cancelling orders while waiting for payment to be finalised by Stripe or the customer (i.e. completing 3DS or payment redirects).
		 * Now that payment is confirmed, we can remove this meta.
		 */
		$order_helper->remove_payment_awaiting_action( $order, false );

		$order->save();
	}

	/**
	 * Converts payment method into object similar to prepared source
	 * compatible with wc_stripe_payment_metadata and wc_stripe_generate_payment_request filters.
	 *
	 * @param object           $payment_method Stripe payment method object response.
	 *
	 * @return object
	 */
	public function prepare_payment_method( $payment_method ) {
		return (object) [
			'customer'              => $payment_method->customer,
			'source'                => null,
			'source_object'         => null,
			'payment_method'        => $payment_method->id,
			'payment_method_object' => $payment_method,
		];
	}

	/**
	 * Save payment method to order.
	 *
	 * @param WC_Order $order For to which the source applies.
	 * @param stdClass $payment_method Stripe Payment Method.
	 */
	public function save_payment_method_to_order( $order, $payment_method ) {
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		if ( $payment_method->customer ) {
			$order_helper->update_stripe_customer_id( $order, $payment_method->customer );
		}

		// Save the payment method id as `source_id`, because we use both `sources` and `payment_methods` APIs.
		$order_helper->update_stripe_source_id( $order, $payment_method->payment_method );

		if ( is_callable( [ $order, 'save' ] ) ) {
			$order->save();
		}

		// Fetch the payment method ID from the payment method object.
		if ( isset( $this->payment_methods[ $payment_method->payment_method_object->type ] ) ) {
			$payment_method_id = $this->get_upe_gateway_id_for_order( $this->payment_methods[ $payment_method->payment_method_object->type ] );
		}

		$this->maybe_update_source_on_subscription_order( $order, $payment_method, $payment_method_id ?? $this->id );
	}

	/**
	 * Retries the payment process once an error occurred.
	 *
	 * @param object   $response          The response from the Stripe API.
	 * @param WC_Order $order             An order that is being paid for.
	 * @param bool     $retry             A flag that indicates whether another retry should be attempted.
	 * @param bool     $force_save_source Force save the payment source.
	 * @param mixed    $previous_error    Any error message from previous request.
	 * @param bool     $use_order_source  Whether to use the source, which should already be attached to the order.
	 * @throws WC_Stripe_Exception If the payment is not accepted.
	 * @return array|void
	 */
	public function retry_after_error( $response, $order, $retry, $force_save_source = false, $previous_error = false, $use_order_source = false ) {
		if ( ! $retry ) {
			$localized_message = __( 'Sorry, we are unable to process your payment at this time. Please retry later.', 'woocommerce-gateway-stripe' );
			$order->add_order_note( $localized_message );
			throw new WC_Stripe_Exception( $localized_message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		// Don't do anymore retries after this.
		if ( 5 <= $this->retry_interval ) {
			return $this->process_payment( $order->get_id(), false, $force_save_source, $response->error, $previous_error );
		}

		sleep( $this->retry_interval );
		++$this->retry_interval;

		return $this->process_payment( $order->get_id(), true, $force_save_source, $response->error, $previous_error );
	}

	/**
	 * Returns true if a payment is needed for the current cart or order.
	 * Pre-Orders and Subscriptions may not require an upfront payment, so we need to check whether
	 * or not the payment is necessary to decide for either a setup intent or a payment intent.
	 *
	 * @since 5.8.0
	 *
	 * @param int $order_id The order ID being processed.
	 *
	 * @return bool Whether a payment is necessary.
	 */
	public function is_payment_needed( $order_id = null ) {
		$is_pay_for_order_page = parent::is_valid_pay_for_order_endpoint();

		// The cart stands in for the order only on the checkout page, where no order exists yet.
		if ( empty( $order_id ) && $this->is_pre_order_item_in_cart() && ! $is_pay_for_order_page ) {
			$pre_order_product = $this->get_pre_order_product_from_cart();

			// Only one pre-order product is allowed per cart,
			// so we can return if it's charged upfront.
			return $this->is_pre_order_product_charged_upfront( $pre_order_product );
		}

		if ( ! empty( $order_id ) && $this->has_pre_order( $order_id ) ) {
			$pre_order_product  = $this->get_pre_order_product_from_order( $order_id );
			$is_charged_upfront = $this->is_pre_order_product_charged_upfront( $pre_order_product );

			// A released charge-upon-release pre-order needs payment regardless of the current
			// request: the post-3DS confirmation runs on wc-ajax, not on the order-pay endpoint.
			if ( ! $is_charged_upfront && $this->is_pre_order_completed( $order_id ) ) {
				return true;
			}

			return $is_charged_upfront;
		}

		// Free trial subscriptions without a sign up fee, or any other type
		// of order with a `0` amount should fall into the logic below.
		$amount = is_null( WC()->cart ) ? 0 : WC()->cart->get_total( false );
		$order  = isset( $order_id ) ? wc_get_order( $order_id ) : null;
		if ( is_a( $order, 'WC_Order' ) ) {
			$amount = $order->get_total();
		}

		$converted_amount = WC_Stripe_Helper::get_stripe_amount( $amount, strtolower( get_woocommerce_currency() ) );

		return 0 < $converted_amount;
	}

	/**
	 * Checks if card on Payment Method is a prepaid card.
	 *
	 * @since 4.0.6
	 * @param object $payment_method
	 * @return bool
	 */
	public function is_prepaid_card( $payment_method ) {
		return (
			$payment_method
			&& ( WC_Stripe_Payment_Methods::CARD === $payment_method->type )
			&& 'prepaid' === $payment_method->card->funding
		);
	}

	/**
	 * Get WC User from WC Order.
	 *
	 * @param WC_Order $order
	 *
	 * @return WP_User
	 */
	public function get_user_from_order( $order ) {
		$user = $order->get_user();
		if ( false === $user ) {
			$user = wp_get_current_user();
		}
		return $user;
	}

	/**
	 * Get WC Stripe Customer from WC Order.
	 *
	 * @param WC_Order $order
	 *
	 * @return WC_Stripe_Customer
	 */
	public function get_stripe_customer_from_order( $order ) {
		$user     = $this->get_user_from_order( $order );
		$customer = new WC_Stripe_Customer( $user->ID );

		return $customer;
	}

	/**
	 * Checks if gateway should be available to use.
	 *
	 * @since 5.6.0
	 */
	public function is_available() {
		// The main UPE gateway represents the card payment method. So it's only available if the card payment method is enabled and available.
		if ( isset( $this->payment_methods['card'] ) && ( ! $this->payment_methods['card']->is_enabled() || ! $this->payment_methods['card']->is_available() ) ) {
			return false;
		}

		if ( is_add_payment_method_page() && ! $this->saved_cards ) {
			return false;
		}

		return parent::is_available();
	}

	/**
	 * Function to be used with array_filter
	 * to filter UPE payment methods supported with current checkout
	 *
	 * @param string $payment_method_id Stripe payment method.
	 *
	 * @return bool
	 */
	public function is_enabled_at_checkout( $payment_method_id ) {
		if ( ! isset( $this->payment_methods[ $payment_method_id ] ) ) {
			return false;
		}

		$account_domestic_currency = WC_Stripe::get_instance()->account->get_account_default_currency();

		return $this->payment_methods[ $payment_method_id ]->is_enabled_at_checkout( null, $account_domestic_currency );
	}

	/**
	 * Function to be used with array_filter
	 * to filter UPE payment methods that support saved payments
	 *
	 * @param string $payment_method_id Stripe payment method.
	 *
	 * @return bool
	 */
	public function is_enabled_for_saved_payments( $payment_method_id ) {
		if ( ! isset( $this->payment_methods[ $payment_method_id ] ) ) {
			return false;
		}
		return $this->payment_methods[ $payment_method_id ]->is_reusable();
	}

	/**
	 * Register the subscription hooks for the gateway.
	 *
	 * @return bool True if the hooks were registered, false otherwise.
	 */
	public function maybe_register_gateway_subscription_hooks(): bool {
		$hook_manager = WC_Stripe_Hook_Manager::get_instance();

		if ( $hook_manager->are_plugin_hooks_registered( WC_Stripe_Hook_Categories::SUBSCRIPTIONS ) ) {
			return false;
		}

		add_action( 'woocommerce_subscriptions_change_payment_before_submit', [ $this, 'differentiate_change_payment_method_form' ] );
		add_action( 'wcs_resubscribe_order_created', [ $this, 'delete_resubscribe_meta' ], 10 );
		// @phpstan-ignore return.void (Callers may be relying on the return value from delete_renewal_meta(), so we are keeping that in place.)
		add_action( 'wcs_renewal_order_created', [ $this, 'delete_renewal_meta' ], 10 );
		add_filter( 'wc_subscriptions_object_data', [ $this, 'exclude_setup_intent_from_copied_data' ], 10 );

		add_filter( 'wc_stripe_display_save_payment_method_checkbox', [ $this, 'display_save_payment_method_checkbox' ] );

		// Add the necessary information to create a mandate to the payment intent.
		add_filter( 'wc_stripe_generate_create_intent_request', [ $this, 'add_subscription_information_to_intent' ], 10, 4 );

		/*
		* WC subscriptions hooks into the "template_redirect" hook with priority 100.
		* If the screen is "Pay for order" and the order is a subscription renewal, it redirects to the plain checkout.
		* See: https://github.com/woocommerce/woocommerce-subscriptions/blob/99a75687e109b64cbc07af6e5518458a6305f366/includes/class-wcs-cart-renewal.php#L165
		* If we are in the "You just need to authorize SCA" flow, we don't want that redirection to happen.
		*/
		add_action( 'template_redirect', [ $this, 'remove_order_pay_var' ], 99 );
		add_action( 'template_redirect', [ $this, 'restore_order_pay_var' ], 101 );

		// Disable editing for Indian subscriptions with mandates. Those need to be recreated as mandates does not support upgrades (due fixed amounts).
		add_filter( 'wc_order_is_editable', [ $this, 'disable_subscription_edit_for_india' ], 10, 2 );

		add_filter( 'woocommerce_subscriptions_update_payment_via_pay_shortcode', [ $this, 'update_payment_after_deferred_intent' ], 10, 3 );

		return $hook_manager->register_plugin_hooks( WC_Stripe_Hook_Categories::SUBSCRIPTIONS );
	}

	/**
	 * Validates the UPE checkout experience accepted payments field.
	 *
	 * @param string $key   Field key.
	 * @param string $value Field value.
	 *
	 * @return string Validated field value.
	 * @deprecated 10.5.0 This method is deprecated and will be removed in a future release.
	 */
	public function validate_upe_checkout_experience_accepted_payments_field( $key, $value ) {
		wc_deprecated_function( __METHOD__, '10.5.0' );

		return $value;
	}

	/**
	 * Checks if the setting to allow the user to save cards is enabled.
	 *
	 * @return bool Whether the setting to allow saved cards is enabled or not.
	 */
	public function is_saved_cards_enabled() {
		return $this->saved_cards;
	}

	/**
	 * Checks if the setting to allow the saving of SEPA tokens for other payment methods (iDEAL and Bancontact) is enabled.
	 *
	 * @return bool Whether the setting to allow SEPA tokens for other payment methods is enabled.
	 *
	 * @deprecated 10.0.0 Use is_sepa_tokens_for_ideal_enabled() and is_sepa_tokens_for_bancontact_enabled() instead.
	 */
	public function is_sepa_tokens_for_other_methods_enabled() {
		wc_deprecated_function( __METHOD__, '10.0.0', 'WC_Stripe_UPE_Payment_Gateway::is_sepa_tokens_for_ideal_enabled()' );

		return $this->is_sepa_tokens_for_ideal_enabled() || $this->is_sepa_tokens_for_bancontact_enabled();
	}

	/**
	 * Checks if the setting to allow the saving of SEPA tokens for iDEAL is enabled.
	 *
	 * @return bool Whether the setting to allow SEPA tokens for iDEAL is enabled.
	 */
	public function is_sepa_tokens_for_ideal_enabled() {
		return $this->sepa_tokens_for_ideal;
	}

	/**
	 * Checks if the setting to allow the saving of SEPA tokens for Bancontact is enabled.
	 *
	 * @return bool Whether the setting to allow SEPA tokens for Bancontact is enabled.
	 */
	public function is_sepa_tokens_for_bancontact_enabled() {
		return $this->sepa_tokens_for_bancontact;
	}

	/**
	 * Checks if the Optimized Checkout setting is enabled.
	 *
	 * @return bool Whether the Optimized Checkout setting is enabled.
	 */
	public function is_oc_enabled() {
		return $this->oc_enabled;
	}

	/**
	 * Checks if Adaptive Pricing is currently supported and active.
	 *
	 * Delegates to WC_Stripe_Helper::is_adaptive_pricing_supported(). Extracted as a
	 * non-static instance method to allow mocking in unit tests.
	 *
	 * @return bool Whether Adaptive Pricing is supported.
	 */
	protected function is_adaptive_pricing_supported(): bool {
		return WC_Stripe_Helper::is_adaptive_pricing_supported();
	}

	/**
	 * Set formatted readable payment method title for order,
	 * using payment method details from accompanying charge.
	 *
	 * @param WC_Order      $order WC Order being processed.
	 * @param string        $payment_method_type Stripe payment method key.
	 * @param stdClass|bool $stripe_payment_method Stripe payment method object.
	 *
	 * @since 5.5.0
	 * @version 5.5.0
	 */
	public function set_payment_method_title_for_order( $order, $payment_method_type, $stripe_payment_method = false ) {
		$payment_methods = $this->payment_methods;

		if ( ! isset( $payment_methods[ $payment_method_type ] ) ) {
			return;
		}

		$payment_method    = $payment_methods[ $payment_method_type ];
		$payment_method_id = $payment_method instanceof WC_Stripe_UPE_Payment_Method_CC ? $this->id : $payment_method->id;
		$is_stripe_link    = WC_Stripe_Payment_Methods::LINK === $payment_method_type ||
			( isset( $stripe_payment_method->type ) && WC_Stripe_Payment_Methods::LINK === $stripe_payment_method->type );

		// Stripe Link uses the main gateway to process payments, however Link payments should use the title of the Link payment method.
		if ( $is_stripe_link && isset( $payment_methods[ WC_Stripe_Payment_Methods::LINK ] ) ) {
			$payment_method_id    = $this->id;
			$payment_method_title = $payment_methods[ WC_Stripe_Payment_Methods::LINK ]->get_title( $stripe_payment_method );
		} else {
			$payment_method_title = $payment_method->get_title( $stripe_payment_method );
		}

		$order->set_payment_method( $payment_method_id );
		$order->set_payment_method_title( $payment_method_title );
		$order->save();

		// Update the subscription's purchased in this order with the payment method ID.
		$this->update_subscription_payment_method_from_order( $order, $this->get_upe_gateway_id_for_order( $payment_method ) );
	}

	/**
	 * This is overloading the upe checkout experience type on the settings page.
	 *
	 * @param string $key Field key.
	 * @param array  $data Field data.
	 * @return string
	 *
	 * @deprecated 10.5.0 This method is deprecated and will be removed in a future release.
	 */
	public function generate_upe_checkout_experience_accepted_payments_html( $key, $data ) {
		wc_deprecated_function( __METHOD__, '10.5.0' );

		try {
			$stripe_account = $this->stripe_request( 'account' );
		} catch ( WC_Stripe_Exception $e ) {
			WC_Stripe_Logger::error( 'Error getting stripe account data for settings page.', [ 'error_message' => $e->getMessage() ] );
		}

		$stripe_capabilities = isset( $stripe_account->capabilities ) ? (array) $stripe_account->capabilities : [];
		$data['description'] = '<p>' . __( "Select payments available to customers at checkout. We'll only show your customers the most relevant payment methods based on their currency and location.", 'woocommerce-gateway-stripe' ) . '</p>
		<table class="wc_gateways widefat form-table wc-stripe-upe-method-selection" cellspacing="0" aria-describedby="wc_stripe_upe_method_selection">
			<thead>
				<tr>
					<th class="name wc-stripe-upe-method-selection__name">' . esc_html__( 'Method', 'woocommerce-gateway-stripe' ) . '</th>
					<th class="status wc-stripe-upe-method-selection__status">' . esc_html__( 'Enabled', 'woocommerce-gateway-stripe' ) . '</th>
					<th class="description wc-stripe-upe-method-selection__description">' . esc_html__( 'Description', 'woocommerce-gateway-stripe' ) . '</th>
				</tr>
			</thead>
			<tbody>';

		$is_automatic_capture_enabled = $this->is_automatic_capture_enabled();

		foreach ( $this->payment_methods as $method_id => $method ) {
			$method_enabled       = in_array( $method_id, $this->get_upe_enabled_payment_method_ids(), true ) && ( $is_automatic_capture_enabled || ! $method->requires_automatic_capture() ) ? 'enabled' : 'disabled';
			$method_enabled_label = 'enabled' === $method_enabled ? __( 'enabled', 'woocommerce-gateway-stripe' ) : __( 'disabled', 'woocommerce-gateway-stripe' );
			$capability_id        = WC_Stripe_Helper::get_payment_method_capability_id( $method_id );
			$method_status        = isset( $stripe_capabilities[ $capability_id ] ) ? $stripe_capabilities[ $capability_id ] : 'inactive';
			$subtext_messages     = $method->get_subtext_messages( $method_status );
			$aria_label           = sprintf(
				/* translators: $1%s payment method ID, $2%s "enabled" or "disabled" */
				esc_attr__( 'The &quot;%1$s&quot; payment method is currently %2$s', 'woocommerce-gateway-stripe' ),
				$method_id,
				$method_enabled_label
			);
			$manual_capture_tip = sprintf(
				/* translators: $1%s payment method label */
				__( '%1$s is not available to your customers when manual capture is enabled.', 'woocommerce-gateway-stripe' ),
				$method->get_label()
			);
			$data['description'] .= '<tr data-upe_method_id="' . $method_id . '">
					<td class="name wc-stripe-upe-method-selection__name" width="">
						' . $method->get_label() . '
						' . ( empty( $subtext_messages ) ? '' : '<span class="wc-payment-gateway-method-name">&nbsp;–&nbsp;' . $subtext_messages . '</span>' ) . '
					</td>
					<td class="status wc-stripe-upe-method-selection__status" width="1%">
						<a class="wc-payment-upe-method-toggle-' . $method_enabled . '" href="#">
							<span class="woocommerce-input-toggle woocommerce-input-toggle--' . $method_enabled . '" aria-label="' . $aria_label . '">
							' . ( 'enabled' === $method_enabled ? __( 'Yes', 'woocommerce-gateway-stripe' ) : __( 'No', 'woocommerce-gateway-stripe' ) ) . '
							</span>
						</a>'
						. ( ! $is_automatic_capture_enabled && $method->requires_automatic_capture() ? '<span class="tips dashicons dashicons-warning" style="margin-top: 1px; margin-right: -25px; margin-left: 5px; color: red" data-tip="' . $manual_capture_tip . '" />' : '' ) .
					'</td>
					<td class="description wc-stripe-upe-method-selection__description" width="">' . $method->get_description() . '</td>
				</tr>';
		}

		$data['description'] .= '</tbody>
			</table>
			<p>' . WC_Stripe_Helper::get_external_link( 'https://dashboard.stripe.com/account/payments/settings', __( 'Get more payment methods', 'woocommerce-gateway-stripe' ), 'button' ) . '</p>
			<span id="wc_stripe_upe_change_notice" class="hidden">' . __( 'You must save your changes.', 'woocommerce-gateway-stripe' ) . '</span>';

		return $this->generate_title_html( $key, $data );
	}

	/**
	 * Extacts the Stripe intent's payment_method_type and payment_method_details values.
	 *
	 * @param object $intent Stripe's intent response.
	 * @return array{0: string, 1: array|object|false} The payment_method_type and payment_method_details (false when unavailable).
	 */
	private function get_payment_method_data_from_intent( $intent ) {
		$payment_method_type    = '';
		$payment_method_details = false;

		if ( 'payment_intent' === $intent->object ) {
			$charge = $this->get_latest_charge_from_intent( $intent );
			if ( ! empty( $charge ) ) {
				$payment_method_details = (array) $charge->payment_method_details;
				$payment_method_type    = ! empty( $payment_method_details ) ? $payment_method_details['type'] : '';
			}
		} elseif ( 'setup_intent' === $intent->object ) {
			if ( ! empty( $intent->latest_attempt ) && ! empty( $intent->latest_attempt->payment_method_details ) ) {
				$payment_method_details = (array) $intent->latest_attempt->payment_method_details;
				$payment_method_type    = $payment_method_details['type'];
			} elseif ( ! empty( $intent->payment_method ) ) {
				$payment_method_details = $intent->payment_method;
				$payment_method_type    = $payment_method_details->type;
			}
			// Setup intents don't have details, keep the false value.
		}

		return [ $payment_method_type, $payment_method_details ];
	}

	/**
	 * Adds BNPL debug metadata to the metadata array.
	 *
	 * @return array
	 */
	public function add_bnpl_debug_metadata( $metadata, $order ) {
		// The following parameters are used to debug BNPL display issues.
		$pmc_enabled = $this->get_option( 'pmc_enabled', 'null' );
		if ( ! is_string( $pmc_enabled ) ) {
			$pmc_enabled = $pmc_enabled ? 'yes' : 'no';
		}
		return array_merge(
			$metadata,
			[
				'is_legacy_checkout_enabled' => 'no',
				'is_oc_enabled'              => $this->is_oc_enabled() ? 'yes' : 'no',
				'pmc_enabled'                => $pmc_enabled,
			]
		);
	}

	/**
	 * Returns true when viewing payment methods page.
	 *
	 * @return bool
	 */
	private function is_payment_methods_page() {
		global $wp;

		$page_id = wc_get_page_id( 'myaccount' );

		return ( $page_id && is_page( $page_id ) && ( isset( $wp->query_vars['payment-methods'] ) ) );
	}

	/**
	 * True if the request contains the values that indicates a redirection after a successful setup intent creation.
	 *
	 * @return bool
	 */
	private function is_setup_intent_success_creation_redirection() {
		return ( ! empty( $_GET['setup_intent_client_secret'] ) & ! empty( $_GET['setup_intent'] ) & ! empty( $_GET['redirect_status'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	}

	/**
	 * Adds a token to current user from a setup intent id.
	 *
	 * When a subscription's payment method is changing, callers pass the subscription as a third
	 * argument. An optional fourth stdClass lets callers reuse the fetched Stripe responses without
	 * changing the token return value. These arguments use func_get_arg() so subclasses that override
	 * this method with the original two parameters keep working.
	 *
	 * @param string  $setup_intent_id ID of the setup intent.
	 * @param WP_User $user            User to add token to.
	 *
	 * @return WC_Payment_Token|null The added token or null if an error occurs.
	 *
	 * @since 5.8.0
	 * @version 5.8.0
	 */
	public function create_token_from_setup_intent( $setup_intent_id, $user ) {
		$setup_intent = '123';
		try {
			// A crafted id could retarget the Stripe API GET below, so validate it before it enters the path.
			if ( ! WC_Stripe_Helper::is_valid_stripe_id( $setup_intent_id, 'seti' ) ) {
				throw new WC_Stripe_Exception( __( "We're not able to add this payment method. Please try again later.", 'woocommerce-gateway-stripe' ) );
			}

			$setup_intent = $this->stripe_request( 'setup_intents/' . $setup_intent_id . '?&expand[]=latest_attempt' );
			if ( ! empty( $setup_intent->last_payment_error ) ) {
				WC_Stripe_Logger::error( 'Setup intent has payment error, cannot create token.', [ 'error' => $setup_intent->last_payment_error ] );
				throw new WC_Stripe_Exception( __( "We're not able to add this payment method. Please try again later.", 'woocommerce-gateway-stripe' ) );
			}

			// Only save a card from a setup intent created for this user's own Stripe customer.
			$subscription = func_num_args() > 2 ? func_get_arg( 2 ) : null;
			if ( ! $this->is_setup_intent_associated_to_user( $setup_intent, $user->ID, $subscription ) ) {
				WC_Stripe_Logger::error( 'Setup intent does not belong to the Stripe customer of the user, cannot create token.', [ 'user_id' => $user->ID ] );
				throw new WC_Stripe_Exception( __( "We're not able to add this payment method. Please try again later.", 'woocommerce-gateway-stripe' ) );
			}

			list( $payment_method_type, $payment_method_details ) = $this->get_payment_method_data_from_intent( $setup_intent );

			$payment_method_id = $setup_intent->payment_method;

			$payment_method = $this->resolve_payment_method_for_setup_intent( $payment_method_type, $payment_method_details );

			if ( ! $payment_method ) {
				throw new WC_Stripe_Exception( __( "We're not able to add this payment method. Please try again later.", 'woocommerce-gateway-stripe' ) );
			}

			// Redirect methods store their generated SEPA token under the type key; the array-cast
			// charge details are the only shape that carries it, so guard before the offset access.
			if ( $payment_method->get_id() !== $payment_method->get_retrievable_type() && is_array( $payment_method_details ) ) {
				$payment_method_id = $payment_method_details[ $payment_method_type ]->generated_sepa_debit;
			}

			$payment_method_object = $this->stripe_request( 'payment_methods/' . $payment_method_id );

			$customer = new WC_Stripe_Customer( wp_get_current_user()->ID );
			$customer->clear_cache();

			$token  = $payment_method->create_payment_token_for_user( $user->ID, $payment_method_object );
			$result = func_num_args() > 3 ? func_get_arg( 3 ) : null;
			if ( $token instanceof WC_Payment_Token && $result instanceof stdClass ) {
				$result->setup_intent   = $setup_intent;
				$result->payment_method = $payment_method_object;
			}

			return $token;
		} catch ( Exception $e ) {
			wc_add_notice( $e->getMessage(), 'error', [ 'icon' => 'error' ] );
			WC_Stripe_Logger::error( 'Error in creating token from setup intent.', [ 'error_message' => $e->getMessage() ] );
			return null;
		}
	}

	/**
	 * Whether the setup intent was created for the Stripe customer linked to the user.
	 *
	 * Setup intents for a subscription payment method change use the subscription's Stripe
	 * customer, which can differ from the user's: a privacy erasure deletes the user's customer ID
	 * but keeps it on active subscriptions, and a recreated customer only updates the user. So the
	 * subscription's customer is also accepted, but only when the subscription belongs to the user.
	 *
	 * @param object        $setup_intent Setup intent from Stripe.
	 * @param int           $user_id      User the payment method is saved for.
	 * @param WC_Order|null $subscription Subscription whose payment method is changing, if any.
	 * @return bool
	 */
	private function is_setup_intent_associated_to_user( $setup_intent, $user_id, $subscription = null ): bool {
		if ( empty( $setup_intent->customer ) ) {
			return false;
		}

		$allowed_customer_ids = [ ( new WC_Stripe_Customer( $user_id ) )->get_id() ];

		if ( $subscription instanceof WC_Order && (int) $subscription->get_customer_id() === (int) $user_id ) {
			$allowed_customer_ids[] = WC_Stripe_Order_Helper::get_instance()->get_stripe_customer_id( $subscription );
		}

		return in_array( $setup_intent->customer, array_filter( $allowed_customer_ids ), true );
	}

	/**
	 * Wrapper function to manage requests to WC_Stripe_API.
	 *
	 * @param string     $path   Stripe API endpoint path to query.
	 * @param array|null $params Parameters for request body.
	 * @param WC_Order   $order  WC Order for request.
	 * @param string     $method HTTP method for request.
	 *
	 * @return object JSON response object.
	 */
	protected function stripe_request( $path, $params = null, $order = null, $method = 'POST' ) {
		if ( is_null( $params ) ) {
			return WC_Stripe_API::retrieve( $path );
		}
		if ( ! is_null( $order ) ) {
			$level3_data = $this->get_level3_data_from_order( $order );
			return WC_Stripe_API::request_with_level3_data( $params, $path, $level3_data, $order );
		}
		return WC_Stripe_API::request( $params, $path, $method );
	}

	/**
	 * Returns an array of address data to be used in a Stripe /payment_intents API request.
	 *
	 * Stripe docs: https://docs.stripe.com/api/payment_intents/create#create_payment_intent-shipping
	 *
	 * @since 7.7.0
	 *
	 * @param WC_Order $order Order to fetch address data from.
	 *
	 * @return array
	 */
	private function get_address_data_for_payment_request( $order ) {
		$address_data = [
			'name'    => trim( $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name() ),
			'address' => [
				'line1'       => $order->get_shipping_address_1(),
				'line2'       => $order->get_shipping_address_2(),
				'city'        => $order->get_shipping_city(),
				'country'     => $order->get_shipping_country(),
				'postal_code' => $order->get_shipping_postcode(),
				'state'       => $order->get_shipping_state(),
			],
		];

		// Include the shipping phone, when available, to support risk decisioning.
		$shipping_phone = $order->get_shipping_phone();
		if ( ! empty( $shipping_phone ) ) {
			$address_data['phone'] = $shipping_phone;
		}

		return $address_data;
	}

	/**
	 * A Session-owned intent must be retired through its Session, not canceled directly.
	 * Missing ownership data cannot establish that a legacy standalone intent is safe to cancel.
	 *
	 * @since x.x.x
	 * @param string $session_id Stored Checkout Session ID.
	 * @param string $intent_id Stored PaymentIntent ID.
	 * @return string 'session', 'standalone', or 'unknown'.
	 */
	private function get_stored_intent_owner( string $session_id, string $intent_id ): string {
		try {
			$session = $this->retrieve_checkout_session( $session_id );
		} catch ( WC_Stripe_Exception $e ) {
			$session = null;
		}
		if ( is_object( $session ) && ! isset( $session->error ) && ( $session->id ?? null ) === $session_id && property_exists( $session, 'payment_intent' ) ) {
			if ( null === $session->payment_intent ) {
				return 'standalone';
			}
			if ( WC_Stripe_Helper::is_valid_stripe_id( $session->payment_intent, 'pi' ) ) {
				return $session->payment_intent === $intent_id ? 'session' : 'standalone';
			}
		}
		WC_Stripe_Logger::warning( 'Unable to establish the stored Checkout Session intent ownership.', [ 'checkout_session_id' => $session_id ] );
		return 'unknown';
	}

	/**
	 * A pending intent remains payable in another tab even after its order is retried.
	 * Keep its association while retiring it so a raced payment can still reconcile.
	 *
	 * @since x.x.x
	 * @param WC_Order $order The order being retried.
	 * @return bool Whether the new payment attempt may proceed.
	 */
	private function cancel_pending_payment_intent( WC_Order $order ): bool {
		$intent_id = WC_Stripe_Order_Helper::get_instance()->get_stripe_intent_id( $order );
		if ( ! is_string( $intent_id ) || '' === $intent_id ) {
			return true;
		}

		try {
			$intent = $this->stripe_request( 'payment_intents/' . $intent_id );
			// The connected account cannot cancel a missing intent; deferred checkout must be able to retry.
			if ( is_object( $intent ) && 'resource_missing' === ( $intent->error->code ?? '' ) ) {
				return true;
			}
			if ( ! is_object( $intent ) || ! empty( $intent->error ) || ( $intent->id ?? '' ) !== $intent_id || ! is_string( $intent->status ?? null ) ) {
				throw new WC_Stripe_Exception( 'Unable to retrieve the stored PaymentIntent.' );
			}

			if ( in_array( $intent->status, WC_Stripe_Intent_Status::REQUIRES_CONFIRMATION_OR_ACTION_STATUSES, true ) ) {
				try {
					$canceled_intent = $this->stripe_request( 'payment_intents/' . $intent_id . '/cancel', [] );
				} catch ( Exception $e ) {
					$canceled_intent = null;
				}
				if ( is_object( $canceled_intent ) && empty( $canceled_intent->error ) && ( $canceled_intent->id ?? '' ) === $intent_id && WC_Stripe_Intent_Status::CANCELED === ( $canceled_intent->status ?? '' ) ) {
					return true;
				}

				// A timeout can hide a successful cancellation, or the payment can win the race.
				// Read once more so the caller can reconcile a payment that already completed.
				$intent = $this->stripe_request( 'payment_intents/' . $intent_id );
				if ( ! is_object( $intent ) || ! empty( $intent->error ) || ( $intent->id ?? '' ) !== $intent_id || ! is_string( $intent->status ?? null ) ) {
					throw new WC_Stripe_Exception( 'Unable to retrieve the stored PaymentIntent after cancellation.' );
				}
				// A later lookup can fail, so deferred checkout must not proceed past an observed payment.
				if ( in_array( $intent->status, WC_Stripe_Intent_Status::SUCCESSFUL_STATUSES, true ) ) {
					throw new WC_Stripe_Exception( 'The stored PaymentIntent was paid during cancellation.' );
				}
			}

			if ( ! in_array( $intent->status, array_merge( WC_Stripe_Intent_Status::SUCCESSFUL_STATUSES, [ WC_Stripe_Intent_Status::CANCELED, WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD ] ), true ) ) {
				throw new WC_Stripe_Exception( 'The stored PaymentIntent can still be paid.' );
			}

			return true;
		} catch ( Exception $e ) {
			WC_Stripe_Logger::warning(
				'New payment attempt blocked because the stored PaymentIntent could not be retired.',
				[
					'order_id'  => $order->get_id(),
					'intent_id' => $intent_id,
				]
			);
			// The original payment may have succeeded during cancellation; do not fail its order.
			return false;
		}
	}

	/**
	 * Create a payment intent for the order, or update the existing one.
	 *
	 * @param WC_Order $order The WC Order for which we're handling a payment intent.
	 * @param array    $payment_information The payment information to be used for the payment intent.
	 * @param bool     $retry Whether we should retry if this processing fails.
	 *
	 * @throws WC_Stripe_Exception When there's an error creating or updating the payment intent, and can't be retried.
	 *
	 * @return stdClass
	 */
	private function process_payment_intent_for_order( WC_Order $order, array $payment_information, $retry = true ) {
		// Check if order already has a successful payment intent
		$existing_intent = $this->get_intent_from_order( $order );
		if ( $existing_intent && isset( $existing_intent->id ) && 'pi_' === substr( $existing_intent->id, 0, 3 ) ) {
			// Fetch the latest intent data from Stripe
			$intent = $this->stripe_request( 'payment_intents/' . $existing_intent->id );

			// Stripe keeps an intent succeeded after a reversal. Only a charge that still
			// pays for this order can replace a new payment with the submitted method.
			if ( isset( $intent->status ) && in_array( $intent->status, WC_Stripe_Intent_Status::SUCCESSFUL_STATUSES, true ) ) {
				$charge = $this->get_latest_charge_from_intent( $intent );
				if ( ! $this->is_charge_refunded_or_disputed( $charge ) ) {
					// A retry can change the order total after payment. The newly selected method
					// did not fund this intent, so only its amount, currency and identity must match.
					try {
						WC_Stripe_Order_Helper::get_instance()->validate_intent_for_order( $order, $intent, '' );
					} catch ( Exception $e ) {
						throw new WC_Stripe_Exception(
							'The successful payment intent stored on the order no longer matches the order.',
							__( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
						);
					}
					return $intent;
				}
			}
		}

		// Check if the order has a payment intent that is compatible with the current payment method types.
		// A Dynamic Payment Methods attempt never reuses an intent: `automatic_payment_methods` can only
		// be set when the intent is created, so confirming a stored explicit-types intent would silently
		// drop DPM for this attempt. (The reverse — a non-DPM attempt finding a stored DPM intent — is
		// rejected inside get_existing_compatible_payment_intent().)
		$payment_intent = empty( $payment_information['automatic_payment_methods'] )
			? $this->get_existing_compatible_payment_intent( $order, $payment_information['payment_method_types'] )
			: null;

		// If the payment intent is not compatible, we need to create a new one. Throws an exception on error.
		if ( $payment_intent ) {
			// Update the existing payment intent if one exists.
			$payment_intent = $this->intent_controller->update_and_confirm_payment_intent( $payment_intent, $payment_information );
		} else {
			// Create (and confirm) a new payment intent if one doesn't exist.
			$payment_intent = $this->intent_controller->create_and_confirm_payment_intent( $payment_information );
		}

		// Handle an error in the payment intent.
		if ( ! empty( $payment_intent->error ) ) {

			// Add the payment intent information to the order meta
			// if we were able to create one despite the error.
			if ( ! empty( $payment_intent->error->payment_intent ) ) {
				$this->save_intent_to_order( $order, $payment_intent->error->payment_intent );
			}

			$has_removed_customer = $this->maybe_remove_non_existent_customer( $payment_intent->error, $order );

			if ( ! $this->is_retryable_error( $payment_intent->error ) || ! $retry ) {
				throw new WC_Stripe_Exception(
					print_r( $payment_intent, true ), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r, WordPress.Security.EscapeOutput.ExceptionNotEscaped
					$this->get_payment_intent_error_message( $payment_intent ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				);
			}

			// If the non existent customer was removed, we need to recreate a customer.
			if ( $has_removed_customer ) {
				$payment_information['customer'] = $this->get_customer_id_for_order( $order );
			}

			// Don't do anymore retries after this.
			if ( 5 <= $this->retry_interval ) {
				return $this->process_payment_intent_for_order( $order, $payment_information, false );
			}

			sleep( $this->retry_interval );
			++$this->retry_interval;

			return $this->process_payment_intent_for_order( $order, $payment_information, true );
		}

		// Add the payment intent information to the order meta.
		$this->save_intent_to_order( $order, $payment_intent );

		return $payment_intent;
	}

	/**
	 * Return specific error messages for payment intent errors.
	 *
	 * @param stdClass $payment_intent The payment intent object.
	 * @return string The error message.
	 */
	private function get_payment_intent_error_message( $payment_intent ) {
		// This error indicates that the saved payment method is no longer valid.
		// This can happen if the payment method was removed in Stripe dashboard, or if it expired.
		// In this case, we want to show a specific message to the user.
		if ( isset( $payment_intent->error->type )
			&& 'invalid_request_error' === $payment_intent->error->type
			&& isset( $payment_intent->error->message )
			&& str_contains( $payment_intent->error->message, self::DETACHED_PAYMENT_METHOD_ERROR_STRING )
		) {
			return __(
				'This saved payment method is no longer valid. It might be expired, removed, or broken. Please choose a different payment method.',
				'woocommerce-gateway-stripe'
			);
		}

		return WC_Stripe_Helper::get_localized_error_message_from_response( $payment_intent );
	}

	/**
	 * Create a setup intent for the order.
	 *
	 * @param WC_Order $order               The WC Order for which we're handling a setup intent.
	 * @param array    $payment_information The payment information to be used for the setup intent.
	 *
	 * @throws WC_Stripe_Exception When there's an error creating the setup intent.
	 *
	 * @return stdClass
	 */
	protected function process_setup_intent_for_order( WC_Order $order, array $payment_information ) {
		$setup_intent = $this->intent_controller->create_and_confirm_setup_intent( $payment_information );

		if ( ! empty( $setup_intent->error ) ) {

			// Add the setup intent information to the order meta, if one was created despite the error.
			if ( ! empty( $setup_intent->error->payment_intent ) ) {
				$this->save_intent_to_order( $order, $setup_intent->error->payment_intent );
			}

			$this->maybe_remove_non_existent_customer( $setup_intent->error, $order );

			throw new WC_Stripe_Exception(
				print_r( $setup_intent, true ), // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_print_r, WordPress.Security.EscapeOutput.ExceptionNotEscaped
				__( 'Sorry, we are unable to process your payment at this time. Please retry later.', 'woocommerce-gateway-stripe' ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			);
		}

		// Add the payment intent information to the order meta.
		$this->save_intent_to_order( $order, $setup_intent );

		return $setup_intent;
	}

	/**
	 * Returns the full bank statement descriptor to use for non-card payments.
	 *
	 * Uses the locally configured statement descriptor, falling back to the Stripe account-level descriptor.
	 *
	 * @return string The cleaned statement descriptor, or an empty string when none is configured.
	 */
	public function get_full_statement_descriptor() {
		$full_statement_descriptor = WC_Stripe_Helper::clean_statement_descriptor( (string) $this->statement_descriptor );
		if ( empty( $full_statement_descriptor ) ) {
			$account_data              = WC_Stripe::get_instance()->account->get_cached_account_data();
			$full_statement_descriptor = WC_Stripe_Helper::clean_statement_descriptor( $account_data['settings']['payments']['statement_descriptor'] ?? '' );
		}

		return $full_statement_descriptor;
	}

	/**
	 * Collects the payment information needed for processing a payment intent.
	 *
	 * @param WC_Order $order The WC Order to be paid for.
	 * @return array An array containing the payment information for processing a payment intent.
	 * @throws WC_Stripe_Exception When there's an error retrieving the payment information.
	 */
	protected function prepare_payment_information_from_request( WC_Order $order ) {
		$selected_payment_type = $this->get_selected_payment_method_type_from_request();
		$express_payment_type  = $this->get_express_payment_type_from_request();
		$capture_method        = $this->is_automatic_capture_enabled() ? 'automatic' : 'manual'; // automatic | manual.
		$currency              = strtolower( $order->get_currency() );
		$amount                = WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $currency );
		$shipping_details      = null;
		$token                 = false;

		$save_payment_method_to_store  = $this->should_save_payment_method_from_request( $order->get_id(), $selected_payment_type );
		$is_using_saved_payment_method = $this->is_using_saved_payment_method();

		// If order requires shipping, add the shipping address details to the payment intent request.
		if ( method_exists( $order, 'get_shipping_postcode' ) && ! empty( $order->get_shipping_postcode() ) ) {
			$shipping_details = $this->get_address_data_for_payment_request( $order );
		}

		if ( $is_using_saved_payment_method ) {
			// Use the saved payment method.
			$token = WC_Stripe_Payment_Tokens::get_token_from_request( $_POST );

			// A valid token couldn't be retrieved from the request.
			if ( null === $token ) {
				throw new WC_Stripe_Exception(
					'A valid payment method token could not be retrieved from the request.',
					__( "The selected payment method isn't valid.", 'woocommerce-gateway-stripe' ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				);
			}

			$payment_method_id = $token->get_token();

			if ( is_a( $token, 'WC_Payment_Token_SEPA' ) ) {
				$selected_payment_type = WC_Stripe_UPE_Payment_Method_Sepa::STRIPE_ID;
			} elseif ( is_a( $token, 'WC_Payment_Token_Amazon_Pay' ) ) {
				$selected_payment_type = WC_Stripe_UPE_Payment_Method_Amazon_Pay::STRIPE_ID;
			}
		} else {
			$payment_method_id = sanitize_text_field( wp_unslash( $_POST['wc-stripe-payment-method'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing

			if ( '' === $payment_method_id && empty( sanitize_text_field( wp_unslash( $_POST['wc-stripe-confirmation-token'] ?? '' ) ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
				// The gateway the shopper picked is fine; what is missing are the payment details the
				// browser should have attached. This path is shared by every deferred-intent flow, so
				// the message must not name a cause: it is also reached when Stripe.js fails to load,
				// when the payment element is remounting, and on tampered requests.
				throw new WC_Stripe_Exception(
					'Payment method ID is missing from the request.',
					__( 'Your payment details were not submitted. Please review the checkout form and try again.', 'woocommerce-gateway-stripe' ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				);
			}

			// sanitize_text_field() leaves URL metacharacters intact, so validate the grammar before the
			// value is concatenated into the Stripe API paths below, where it could retarget the request.
			if ( '' !== $payment_method_id && ! WC_Stripe_Helper::is_valid_stripe_id( $payment_method_id, [ 'pm', 'src', 'card' ] ) ) {
				throw new WC_Stripe_Exception(
					'Invalid payment method ID in request.',
					__( "The selected payment method isn't valid.", 'woocommerce-gateway-stripe' ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				);
			}
		}

		$payment_method_details = ! empty( $payment_method_id ) ? WC_Stripe_API::get_payment_method( $payment_method_id ) : null;
		// Normalize to an object: the API helper can yield null/non-object responses on failure.
		if ( ! is_object( $payment_method_details ) ) {
			$payment_method_details = (object) [];
		}

		[
			'selected_payment_type'        => $selected_payment_type,
			'payment_method_types'         => $payment_method_types,
			'save_payment_method_to_store' => $save_payment_method_to_store,
		] = $this->resolve_intent_payment_method_types( $selected_payment_type, $payment_method_id, $payment_method_details, $order, $express_payment_type, $save_payment_method_to_store );

		$payment_information = [
			'amount'                        => $amount,
			'currency'                      => $currency,
			'customer'                      => $this->get_customer_id_for_order( $order ),
			'is_using_saved_payment_method' => $is_using_saved_payment_method,
			'level3'                        => $this->get_level3_data_from_order( $order ),
			'metadata'                      => $this->get_metadata_from_order( $order ),
			'order'                         => $order,
			'payment_initiated_by'          => 'initiated_by_customer', // initiated_by_merchant | initiated_by_customer.
			'selected_payment_type'         => $selected_payment_type,
			'payment_method_types'          => $payment_method_types,
			'shipping'                      => $shipping_details,
			'token'                         => $token,
			'return_url'                    => $this->get_return_url_for_redirect( $order, $save_payment_method_to_store ),
			'use_stripe_sdk'                => 'true', // We want to use the SDK to handle next actions via the client payment elements. See https://docs.stripe.com/api/setup_intents/create#create_setup_intent-use_stripe_sdk
			'has_subscription'              => $this->has_subscription( $order->get_id() ),
			'payment_method'                => $payment_method_id,
			'payment_method_details'        => $payment_method_details,
			'payment_type'                  => 'single', // single | recurring.
			'save_payment_method_to_store'  => $save_payment_method_to_store,
			'capture_method'                => $capture_method,
		];

		// The exclusion list keeps plugin-unsupported PMC methods off the intent, mirroring the client Payment Element.
		if ( $this->is_automatic_payment_methods_eligible( $selected_payment_type, $is_using_saved_payment_method, (bool) $payment_information['has_subscription'], $express_payment_type ) ) {
			$payment_information['automatic_payment_methods'] = true;

			// A non-deferred method (BLIK, ACSS) is excluded from the Payment Element for display,
			// but when the shopper submits its own standalone entry the intent must still allow it,
			// or Stripe rejects the confirmation of a method its own exclusion list forbids.
			$payment_information['excluded_payment_method_types'] = array_values(
				array_diff( $this->get_excluded_payment_method_types(), [ $selected_payment_type ] )
			);
		}

		if ( WC_Stripe_Payment_Methods::ACH === $selected_payment_type ) {
			WC_Stripe_API::attach_payment_method_to_customer( $payment_information['customer'], $payment_method_id );
		}

		// Use the dynamic + short statement descriptor if enabled and it's a card payment.
		// For APMs, always use the full bank statement descriptor.
		$is_short_statement_descriptor_enabled = 'yes' === $this->get_option( 'is_short_statement_descriptor_enabled', 'no' );
		if ( WC_Stripe_Payment_Methods::CARD === $selected_payment_type && $is_short_statement_descriptor_enabled ) {
			$payment_information['statement_descriptor_suffix'] = WC_Stripe_Helper::get_dynamic_statement_descriptor_suffix( $order );
		} elseif ( WC_Stripe_Payment_Methods::CARD !== $selected_payment_type ) {
			$full_statement_descriptor = $this->get_full_statement_descriptor();
			if ( ! empty( $full_statement_descriptor ) ) {
				$payment_information['statement_descriptor'] = $full_statement_descriptor;
			}
		}

		if ( empty( $payment_method_id ) && ! empty( $_POST['wc-stripe-confirmation-token'] ) ) {
			// Add fields that are only set when using the confirmation token flow.
			$payment_information = $this->prepare_payment_information_for_confirmation_token(
				$payment_information,
				$selected_payment_type,
				$capture_method,
				$order,
			);
		} else {
			// Add fields that are only set when using the payment method flow.
			$payment_information = $this->prepare_payment_information_for_payment_method( $payment_information, $selected_payment_type, $order );
		}

		return $payment_information;
	}

	/**
	 * Add or remove payment information fields for the confirmation token flow.
	 *
	 * @param array $payment_information The base payment information.
	 * @param string $selected_payment_type The selected payment type.
	 * @param string $capture_method The capture method to be used.
	 * @param WC_Order $order The WC Order being processed.
	 * @return array The customized payment information for the confirmation token flow.
	 */
	private function prepare_payment_information_for_confirmation_token( $payment_information, $selected_payment_type, $capture_method, $order ) {
		// These fields should not be set when using confirmation tokens to create a payment intent.
		unset( $payment_information['payment_method'] );
		unset( $payment_information['payment_method_details'] );

		$confirmation_token_id                     = sanitize_text_field( wp_unslash( $_POST['wc-stripe-confirmation-token'] ?? '' ) );
		$payment_information['confirmation_token'] = $confirmation_token_id;

		// Klarna routes identity verification by the locale we send; without it Stripe falls back
		// to the account country, which fails for cross-border customers. The payment method flow
		// sets this via get_payment_method_options(); the confirmation token flow must too.
		if ( WC_Stripe_Payment_Methods::KLARNA === $selected_payment_type ) {
			$preferred_locale = WC_Stripe_Helper::get_klarna_preferred_locale( get_locale(), $order->get_billing_country() );
			if ( ! empty( $preferred_locale ) ) {
				$payment_information['payment_method_options'][ WC_Stripe_Payment_Methods::KLARNA ]['preferred_locale'] = $preferred_locale;
			}
		}

		// Amazon Pay requires manual capture under payment_method_options. Only omit the
		// intent-level setting when no other type can be charged by the confirmation token.
		if ( 'manual' === $capture_method
			&& WC_Stripe_Payment_Methods::AMAZON_PAY === $selected_payment_type
			&& [ WC_Stripe_Payment_Methods::AMAZON_PAY ] === $payment_information['payment_method_types']
			&& empty( $payment_information['automatic_payment_methods'] ) ) {
			unset( $payment_information['capture_method'] );
			$payment_information['payment_method_options'][ $selected_payment_type ]['capture_method'] = 'manual';
		}

		if ( $payment_information['has_subscription'] ) {
			$payment_information['payment_method_options'][ $selected_payment_type ]['setup_future_usage'] = 'off_session';
		}

		return $payment_information;
	}

	/**
	 * Add or remove payment information fields for the payment method flow.
	 *
	 * @param array $payment_information The base payment information.
	 * @param string $selected_payment_type The selected payment type.
	 * @param WC_Order $order The WC Order being processed.
	 * @return array The customized payment information for the payment method flow.
	 */
	private function prepare_payment_information_for_payment_method( $payment_information, $selected_payment_type, $order ) {
		$payment_information['payment_method_options'] = $this->get_payment_method_options(
			$selected_payment_type,
			$order,
			$payment_information['payment_method_details']
		);

		return $payment_information;
	}

	/**
	 * Returns the payment method options for the selected payment type.
	 *
	 * @param string   $selected_payment_type  The selected payment type, e.g. 'klarna'
	 * @param WC_Order $order                  The WC Order we are processing a payment for.
	 * @param stdClass $payment_method_details The payment method details.
	 */
	private function get_payment_method_options( $selected_payment_type, $order, $payment_method_details ) {
		$payment_method_options = [];

		$selected_payment_type = $this->resolve_payment_method_type_for_options( $selected_payment_type, $payment_method_details );

		// Specify the client in payment_method_options (currently, Checkout only supports a client value of "web")
		if ( WC_Stripe_Payment_Methods::WECHAT_PAY === $selected_payment_type ) {
			$payment_method_options = [
				WC_Stripe_Payment_Methods::WECHAT_PAY => [
					'client' => 'web',
				],
			];
		} elseif ( WC_Stripe_Payment_Methods::KLARNA === $selected_payment_type ) {
			$preferred_locale = WC_Stripe_Helper::get_klarna_preferred_locale(
				get_locale(),
				$order->get_billing_country()
			);

			if ( ! empty( $preferred_locale ) ) {
				$payment_method_options = [
					WC_Stripe_Payment_Methods::KLARNA => [
						'preferred_locale' => $preferred_locale,
					],
				];
			}
		} elseif ( WC_Stripe_Payment_Methods::BLIK === $selected_payment_type ) {
			$payment_method_options = [
				WC_Stripe_Payment_Methods::BLIK => [
					'code' => sanitize_text_field( wp_unslash( $_POST['wc-stripe-blik-code'] ?? '' ) ),
				],
			];
		}

		// Add the updated preferred credit card brand when defined
		$preferred_brand = $payment_method_details->card->networks->preferred ?? null;
		if ( isset( $preferred_brand ) ) {
			$payment_method_options = [
				'card' => [
					'network' => $preferred_brand,
				],
			];
		}

		return $payment_method_options;
	}

	/**
	 * Conditionally stores the card brand to the order meta.
	 *
	 * @param WC_Order $order          The WC Order for which we're processing a payment.
	 * @param stdClass $payment_method The payment method object.
	 */
	private function maybe_set_preferred_card_brand_for_order( WC_Order $order, $payment_method ) {
		// Retrieve the preferred card brand for the payment method.
		$preferred_brand = $payment_method->card->networks->preferred ?? null;
		if ( WC_Stripe_Co_Branded_CC_Compatibility::is_wc_supported() && $preferred_brand ) {

			WC_Stripe_Order_Helper::get_instance()->update_stripe_card_brand( $order, $preferred_brand );
			$order->save_meta_data();

			if ( function_exists( 'wc_admin_record_tracks_event' ) ) {
				wc_admin_record_tracks_event(
					'wcstripe_co_branded_cc_preferred_brand_selected',
					WC_Stripe_Tracks::add_default_event_properties( [ 'brand' => $preferred_brand ] )
				);
			}
		}
	}

	/**
	 * Returns whether the selected payment method should be saved.
	 *
	 * We want to save it for subscriptions and when the shopper chooses to,
	 * as long as the selected payment method type is reusable.
	 *
	 * @param int    $order_id            The ID of the order we're processing.
	 * @param string $payment_method_type
	 *
	 * @return boolean
	 */
	private function should_save_payment_method_from_request( $order_id, $payment_method_type ) {
		// Don't save it when the type is unknown or not reusable.
		if (
			! isset( $this->payment_methods[ $payment_method_type ] ) ||
			! $this->payment_methods[ $payment_method_type ]->is_reusable()
		) {
			return false;
		}

		// Don't save it if we're using a saved payment method.
		if ( $this->is_using_saved_payment_method() ) {
			return false;
		}

		// Save it when paying for a subscription and manual renewal is not required.
		if ( $this->has_subscription( $order_id ) ) {
			return ! WC_Stripe_Subscriptions_Helper::is_manual_renewal_required();
		}

		// Unless it's paying for a subscription, don't save it when saving payment methods is disabled.
		if ( ! $this->is_saved_cards_enabled() ) {
			return false;
		}

		// Save the payment method when forced by the filter.
		if ( WC_Stripe_Helper::should_force_save_payment_method( false, $order_id ) ) {
			return true;
		}

		// For card/stripe, the request arg is `wc-stripe-new-payment-method` and for our reusable APMs (i.e. bancontact) it's `wc-stripe_bancontact-new-payment-method`.
		$save_payment_method_request_arg = sprintf( 'wc-stripe%s-new-payment-method', WC_Stripe_Payment_Methods::CARD !== $payment_method_type ? '_' . $payment_method_type : '' );

		// Don't save it if we don't have the data from the checkout checkbox for saving a payment method.
		if ( ! isset( $_POST[ $save_payment_method_request_arg ] ) ) {
			return false;
		}

		// Save it when the checkout checkbox for saving a payment method was checked off.
		$save_payment_method = wc_clean( wp_unslash( $_POST[ $save_payment_method_request_arg ] ) );

		// Its value is 'true' for classic and '1' for block.
		if ( in_array( $save_payment_method, [ 'true', '1' ], true ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Gets the selected payment method type from the request and normalizes its slug for internal use.
	 *
	 * @return string
	 */
	private function get_selected_payment_method_type_from_request() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( ! isset( $_POST['payment_method'] ) ) {
			return '';
		}

		$payment_method_type = sanitize_text_field( wp_unslash( $_POST['payment_method'] ) );
		if ( substr( $payment_method_type, 0, 6 ) !== 'stripe' ) {
			return '';
		}

		// Amazon Pay is available as an express checkout method only, for now.
		// To prevent WooCommerce from rendering it as a standard payment method in checkout, we make
		// WC_Stripe_UPE_Payment_Method_Amazon_Pay::is_available() return false.
		// We set the payment method to 'amazon_pay' here, instead of earlier (i.e. passing
		// 'stripe_amazon_pay' in the POST request) to avoid WooCommerce rejecting the order for
		// having an "unavailable" payment method type.
		if ( WC_Stripe_Payment_Methods::AMAZON_PAY === $this->get_express_payment_type_from_request() ) {
			return WC_Stripe_Payment_Methods::AMAZON_PAY;
		}

		return substr( $payment_method_type, 0, 7 ) === 'stripe_' ? substr( $payment_method_type, 7 ) : 'card';
	}

	/**
	 * Gets the express payment type, e.g. google_pay, apple_pay, from the request,
	 *   if applicable.
	 *
	 * @return string|null
	 */
	private function get_express_payment_type_from_request() {
		if ( ! isset( $_POST['express_payment_type'] ) ) {
			return null;
		}

		return sanitize_text_field( wp_unslash( $_POST['express_payment_type'] ) );
	}

	/**
	 * Save the selected payment method information to the order and as a payment token for the user.
	 *
	 * @param WC_Order $order                  The WC order for which we're saving the payment method.
	 * @param stdClass $payment_method_object  The payment method object retrieved from Stripe.
	 * @param string   $payment_method_type    The payment method type, like `card`, `sepa_debit`, etc.
	 *
	 * @return void
	 */
	public function handle_saving_payment_method( WC_Order $order, stdClass $payment_method_object, string $payment_method_type ): void {
		$user     = $this->get_user_from_order( $order );
		$customer = new WC_Stripe_Customer( $user->ID );
		$customer->clear_cache();

		// If the payment method object is a Link payment method, use Link as the payment method type.
		if ( isset( $payment_method_object->type ) && WC_Stripe_Payment_Methods::LINK === $payment_method_object->type ) {
			$payment_method_type     = WC_Stripe_Payment_Methods::LINK;
			$payment_method_instance = $this->get_payment_method_instance( $payment_method_type );
		} else {
			list( $payment_method_type, $payment_method_instance ) = $this->resolve_payment_method_for_saved_token( $payment_method_type, $payment_method_object );
		}

		// Single choke point for all save paths — enforce per-method toggles here, including the Adaptive Pricing webhook which bypasses prepare_payment_information_from_request().
		if ( ! $payment_method_instance || ! $payment_method_instance->is_reusable() ) {
			return;
		}

		// Searches for an existing duplicate token to update.
		$found_token = WC_Stripe_Payment_Tokens::get_duplicate_token( $payment_method_object, $customer->get_user_id(), $this->id );

		if ( $found_token ) {
			// `wallet_type` is create-time state — not refreshed on reuse, so a saved
			// card never flips to a wallet brand (#5477). The subscription row reads the live PM instead.
			$payment_method_instance->update_payment_token( $found_token, $payment_method_object->id );
		} else {
			// Create a payment token for the user in the store.
			$payment_method_instance->create_payment_token_for_user( $user->ID, $payment_method_object );
		}

		// Add the payment method information to the order.
		$prepared_payment_method_object = $this->prepare_payment_method( $payment_method_object );

		// If the customer ID is missing from the Payment Method, Stripe haven't attached it to the customer yet. This occurs for Cash App for example.
		// Fallback to the order's customer ID.
		if ( empty( $prepared_payment_method_object->customer ) ) {
			$prepared_payment_method_object->customer = $this->get_stripe_customer_id( $order );
		}

		$this->maybe_update_source_on_subscription_order( $order, $prepared_payment_method_object, $this->get_upe_gateway_id_for_order( $payment_method_instance ) );

		/**
		 * This action is documented in includes/payment-methods/class-wc-stripe-upe-payment-gateway.php.
		 */
		do_action( 'woocommerce_stripe_add_payment_method', $user->ID, $payment_method_object );
	}

	/**
	 * Resolves the PaymentMethod that should be saved as a token.
	 *
	 * Payment methods that are saved as secondary types need special logic to get the saved payment
	 * method details. This primarily occurs for Bancontact and iDEAL/Wero, which are saved as SEPA tokens.
	 *
	 * @param stdClass           $payment_method_object The PaymentMethod object used for the payment.
	 * @param object|string|null $charge                The latest charge from the intent, if available.
	 *
	 * @return stdClass|null The payment method to save, or null. The payment method may need to be
	 *                       resolved for payment methods that have been converted to SEPA or similar.
	 */
	public function get_reusable_payment_method_for_saving( stdClass $payment_method_object, $charge ) {
		$type = $payment_method_object->type ?? '';
		if ( '' === $type ) {
			return $payment_method_object;
		}

		$instance = $this->get_payment_method_instance( $type );

		// No conversion needed when the method is saved under its own type (e.g. card, sepa_debit).
		if ( ! $instance instanceof WC_Stripe_UPE_Payment_Method || $instance->get_id() === $instance->get_retrievable_type() ) {
			return $payment_method_object;
		}

		// Only SEPA-tokenized methods expose their reusable mandate as `generated_sepa_debit` on the charge.
		$generated_payment_method_id = null;
		if ( WC_Stripe_UPE_Payment_Method_Sepa::STRIPE_ID === $instance->get_retrievable_type() ) {
			$generated_payment_method_id = is_object( $charge ) ? ( $charge->payment_method_details->{$type}->generated_sepa_debit ?? null ) : null;
		}

		if ( empty( $generated_payment_method_id ) ) {
			return null;
		}

		$generated_payment_method = WC_Stripe_API::retrieve( 'payment_methods/' . $generated_payment_method_id );
		if ( empty( $generated_payment_method ) || is_wp_error( $generated_payment_method ) || ! is_object( $generated_payment_method ) || ! empty( $generated_payment_method->error ) ) {
			return null;
		}

		/**
		 * Decoded Stripe API JSON objects are always stdClass.
		 *
		 * @var stdClass $generated_payment_method
		 */
		return $generated_payment_method;
	}

	/**
	 * Set the payment metadata for payment method id.
	 *
	 * @param WC_Order $order The order.
	 * @param string   $payment_method_id The value to be set.
	 */
	public function set_payment_method_id_for_order( WC_Order $order, string $payment_method_id ) {
		// Save the payment method id as `source_id`, because we use both `sources` and `payment_methods` APIs.
		WC_Stripe_Order_Helper::get_instance()->update_stripe_source_id( $order, $payment_method_id );
		$order->save_meta_data();
	}

	/**
	 * Set the payment metadata for payment method id for subscription.
	 *
	 * @param WC_Subscription $order The order.
	 * @param string   $payment_method_id The value to be set.
	 */
	public function set_payment_method_id_for_subscription( $subscription, string $payment_method_id ) {
		WC_Stripe_Order_Helper::get_instance()->update_stripe_source_id( $subscription, $payment_method_id );
		$subscription->save_meta_data();
	}

	/**
	 * Set the payment metadata for customer id.
	 *
	 * Set to public so it can be called from confirm_change_payment_from_setup_intent_ajax()
	 *
	 * @param WC_Order $order The order.
	 * @param string   $customer_id The value to be set.
	 */
	public function set_customer_id_for_order( WC_Order $order, string $customer_id ) {
		WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $order, $customer_id );
		$order->save_meta_data();
	}

	/**
	 * Set the payment metadata for customer id for subscription.
	 *
	 * Set to public so it can be called from confirm_change_payment_from_setup_intent_ajax()
	 *
	 * @param WC_Subscription $subscription The subscription.
	 * @param string          $customer_id The value to be set.
	 */
	public function set_customer_id_for_subscription( $subscription, string $customer_id ) {
		WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $subscription, $customer_id );
		$subscription->save_meta_data();
	}

	/**
	 * Set the payment metadata for the selected payment type.
	 *
	 * @param WC_Order $order                 The order for which we're setting the selected payment type.
	 * @param string   $selected_payment_type The selected payment type.
	 */
	private function set_selected_payment_type_for_order( WC_Order $order, string $selected_payment_type ) {
		WC_Stripe_Order_Helper::get_instance()->update_stripe_upe_payment_type( $order, $selected_payment_type );
		$order->save_meta_data();
	}
	/**
	 * Gets the Stripe customer ID associated with an order, creates one if none is associated.
	 *
	 * @param WC_Order $order The WC order from which to get the Stripe customer.
	 * @return string The Stripe customer ID.
	 */
	private function get_customer_id_for_order( WC_Order $order ): string {

		// Get the user/customer from the order.
		$customer_id = $this->get_stripe_customer_id( $order );
		if ( ! empty( $customer_id ) ) {
			return $customer_id;
		}

		// Update customer or create customer if one does not exist.
		$user     = $this->get_user_from_order( $order );
		$customer = new WC_Stripe_Customer( $user->ID );

		$current_context = $this->is_valid_pay_for_order_endpoint() ? WC_Stripe_Customer::CUSTOMER_CONTEXT_PAY_FOR_ORDER : null;

		// Pass the order object so we can retrieve billing details
		// in payment flows where it is not present in the request.
		return $customer->update_or_create_customer( [], $current_context, $order );
	}

	/**
	 * Throws an exception when the given payment method type is not valid.
	 *
	 * @param array  $payment_information Payment information to process the payment.
	 * @param string $billing_country     Order billing country.
	 *
	 * @throws WC_Stripe_Exception When the payment method type is not allowed in the given country.
	 */
	protected function validate_selected_payment_method_type( $payment_information, $billing_country ) {
		$invalid_method_message = __( 'The selected payment method type is invalid.', 'woocommerce-gateway-stripe' );

		// No payment method type was provided.
		if ( empty( $payment_information['selected_payment_type'] ) ) {
			throw new WC_Stripe_Exception( 'No payment method type selected.', $invalid_method_message ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		$payment_method_type = $payment_information['selected_payment_type'];

		// The provided payment method type is not among the available payment method types.
		if ( ! isset( $this->payment_methods[ $payment_method_type ] ) ) {
			throw new WC_Stripe_Exception(
				sprintf(
					'The selected payment method type is not within the available payment methods.%1$sSelected payment method type: %2$s. Available payment methods: %3$s',
					PHP_EOL,
					$payment_method_type, // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
					implode( ', ', array_keys( $this->payment_methods ) ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				),
				$invalid_method_message // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			);
		}

		// The selected payment method is allowed in the billing country.
		if ( ! $this->payment_methods[ $payment_method_type ]->is_available_for_billing_country( $billing_country ) ) {
			throw new WC_Stripe_Exception(
				sprintf( 'The payment method type "%1$s" is not available in %2$s.', $payment_method_type, $billing_country ), // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
				__( 'This payment method type is not available in the selected country.', 'woocommerce-gateway-stripe' ) // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			);
		}
	}

	/**
	 * Add a new Stripe payment method via the My Account > Payment methods page.
	 *
	 * This function is called by @see WC_Form_Handler::add_payment_method_action().
	 *
	 * @return array
	 */
	public function add_payment_method() {
		try {
			if ( ! is_user_logged_in() ) {
				throw new WC_Stripe_Exception( 'No logged-in user found.' );
			}

			// phpcs:ignore WordPress.Security.NonceVerification.Missing
			if ( ! isset( $_POST['wc-stripe-setup-intent'] ) ) {
				throw new WC_Stripe_Exception( 'Stripe setup intent is missing.' );
			}

			$user            = wp_get_current_user();
			$setup_intent_id = wc_clean( wp_unslash( $_POST['wc-stripe-setup-intent'] ) );

			// A crafted id could retarget the Stripe API GET below, so validate it before it enters the path.
			if ( ! WC_Stripe_Helper::is_valid_stripe_id( $setup_intent_id, 'seti' ) ) {
				throw new WC_Stripe_Exception( 'Stripe setup intent is invalid.' );
			}

			$setup_intent = $this->stripe_request( 'setup_intents/' . $setup_intent_id );

			if ( ! empty( $setup_intent->last_payment_error ) ) {
				throw new WC_Stripe_Exception( sprintf( 'Error fetching the setup intent (ID %s) from Stripe: %s.', $setup_intent_id, ! empty( $setup_intent->last_payment_error->message ) ? $setup_intent->last_payment_error->message : 'Unknown error' ) );
			}

			if ( ! $this->is_setup_intent_associated_to_user( $setup_intent, $user->ID ) ) {
				throw new WC_Stripe_Exception( 'The setup intent does not belong to the Stripe customer of the user.' );
			}

			// The intent ID comes from the browser, so it can name an intent that was never confirmed.
			$payment_method_id = $setup_intent->payment_method ?? null;
			if ( ! is_string( $payment_method_id ) || '' === $payment_method_id ) {
				throw new WC_Stripe_Exception( 'The setup intent has no payment method.' );
			}

			$payment_method_object = $this->stripe_request( 'payment_methods/' . $payment_method_id );

			// A failed lookup returns null, a WP_Error or a Stripe error object, none of which carry a type.
			$payment_method = null;
			if ( is_object( $payment_method_object ) && isset( $payment_method_object->type ) && is_string( $payment_method_object->type ) ) {
				$payment_method = $this->payment_methods[ $payment_method_object->type ] ?? null;
			}

			if ( ! $payment_method ) {
				throw new WC_Stripe_Exception( 'The payment method of the setup intent could not be retrieved or is not supported.' );
			}

			$customer = new WC_Stripe_Customer( $user->ID );
			$customer->clear_cache();

			// Check if a token with the same payment method details exist. If so, just updates the payment method ID and return.
			$found_token = WC_Stripe_Payment_Tokens::get_duplicate_token( $payment_method_object, $user->ID, $this->id );

			// If we have a token found, update it and return.
			if ( $found_token ) {
				$token = $payment_method->update_payment_token( $found_token, $payment_method_object->id );
			} else {
				// Create a new token if not.
				$token = $payment_method->create_payment_token_for_user( $user->ID, $payment_method_object );
			}

			if ( ! is_a( $token, 'WC_Payment_Token' ) ) {
				throw new WC_Stripe_Exception( sprintf( 'New payment token is not an instance of WC_Payment_Token. Token: %s.', print_r( $token, true ) ) );
			}

			// Clear the cache after saving the token so the payment-methods listing page always
			// fetches a fresh list from Stripe. Without this, a stale cache populated after
			// WC_Payment_Token::save() may cause the stale-token cleanup in woocommerce_get_customer_upe_payment_tokens()
			// to delete the newly created token from the payment methods list before the user sees it.
			$customer->clear_cache();

			/**
			 * This action is documented in includes/payment-methods/class-wc-stripe-upe-payment-gateway.php.
			 */
			do_action( 'woocommerce_stripe_add_payment_method', $user->ID, $payment_method_object );

			return [
				'result'   => 'success',
				'redirect' => wc_get_endpoint_url( 'payment-methods' ),
			];
		} catch ( WC_Stripe_Exception $e ) {
			WC_Stripe_Logger::error( 'Add payment method error.', [ 'error_message' => $e->getMessage() ] );
			return [ 'result' => 'failure' ];
		}
	}

	/**
	 * Returns a URL to process UPE redirect payments.
	 *
	 * @param WC_Order $order               The WC Order to be paid for.
	 * @param bool     $save_payment_method Whether to save the payment method for future use.
	 *
	 * @return string
	 */
	private function get_return_url_for_redirect( $order, $save_payment_method ) {
		return wp_sanitize_redirect(
			esc_url_raw(
				add_query_arg(
					[
						'order_id'            => $order->get_id(),
						'wc_payment_method'   => self::ID,
						'_wpnonce'            => wp_create_nonce( 'wc_stripe_process_redirect_order_nonce' ),
						'save_payment_method' => $save_payment_method ? 'yes' : 'no',
						'pay_for_order'       => parent::is_valid_pay_for_order_endpoint() ? 'yes' : 'no',
					],
					$this->get_return_url( $order )
				)
			)
		);
	}

	/**
	 * Returns the URL passed to actions.confirm() / checkout.confirm() in the Checkout Sessions
	 * (Adaptive Pricing) flow. Symmetric to {@see get_return_url_for_redirect()} for the
	 * PaymentIntent flow: lands on the order-received page but carries disambiguation params
	 * + a nonce so {@see process_checkout_session_redirect()} can run on return from a
	 * redirect-based payment method (Klarna, iDEAL, Bancontact, etc.) and bounce the
	 * customer back to the checkout page on cancel/failure.
	 *
	 * @param WC_Order $order The WC Order being paid for.
	 *
	 * @return string
	 */
	private function get_return_url_for_checkout_session( WC_Order $order ): string {
		return wp_sanitize_redirect(
			esc_url_raw(
				add_query_arg(
					[
						'order_id'          => $order->get_id(),
						'wc_payment_method' => self::ID,
						'_wpnonce'          => wp_create_nonce( 'wc_stripe_process_checkout_session_redirect_nonce' ),
						'wc_stripe_cs'      => '1',
						'pay_for_order'     => parent::is_valid_pay_for_order_endpoint() ? 'yes' : 'no',
					],
					$this->get_return_url( $order )
				)
			)
		);
	}

	/**
	 * Retrieves the (possible) existing payment intent for an order and payment method types.
	 *
	 * @param WC_Order $order The order.
	 * @param array    $payment_method_types The payment method types.
	 *
	 * @return object|null
	 *
	 * @throws WC_Stripe_Exception
	 */
	private function get_existing_compatible_payment_intent( $order, $payment_method_types ) {
		// Reload the order to make sure we have the latest data.
		$order  = wc_get_order( $order->get_id() );
		$intent = $this->get_intent_from_order( $order );
		if ( ! $intent ) {
			return null;
		}

		// A Dynamic Payment Methods intent needs a `return_url` that this non-DPM confirm does not send,
		// and its types always include `card`, so the type check below would wrongly accept it.
		if ( ! empty( $intent->automatic_payment_methods->enabled ) ) {
			return null;
		}

		// If the payment method types match, we can reuse the payment intent.
		if ( count( array_intersect( $intent->payment_method_types, $payment_method_types ) ) !== count( $payment_method_types ) ) {
			return null;
		}

		// Check if the order total matches the existing intent amount.
		$order_total = WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() );
		if ( $order_total !== $intent->amount ) {
			return null;
		}

		// Check if the status of the intent still allows update.
		if ( in_array( $intent->status, [ WC_Stripe_Intent_Status::CANCELED, WC_Stripe_Intent_Status::SUCCEEDED ], true ) ) {
			return null;
		}

		// If the intent requires confirmation to show voucher on checkout (i.e. Boleto or oxxo or multibanco ) or requires action (i.e. need to show a 3DS confirmation card or handle the UPE redirect), don't reuse the intent
		if ( in_array( $intent->status, [ WC_Stripe_Intent_Status::REQUIRES_CONFIRMATION, WC_Stripe_Intent_Status::REQUIRES_ACTION ], true ) ) {
			return null;
		}

		// Cash App Pay intents with a "requires payment method" status cannot be reused. See https://docs.stripe.com/payments/cash-app-pay/accept-a-payment?web-or-mobile=web&payments-ui-type=direct-api#failed-payments
		if ( in_array( WC_Stripe_Payment_Methods::CASHAPP_PAY, $intent->payment_method_types ) && WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD === $intent->status ) {
			return null;
		}

		return $intent;
	}

	/**
	 * Returns the payment method types for the intent creation request, given the selected payment type.
	 *
	 * @param string $selected_payment_type The payment type the shopper selected, if any.
	 * @param int    $order_id              ID of the WC order we're handling.
	 * @param string|null $express_payment_type  The express payment type, if any.
	 *
	 * @return array
	 */
	private function get_payment_method_types_for_intent_creation(
		string $selected_payment_type,
		int $order_id,
		?string $express_payment_type = null
	): array {
		// If the shopper didn't select a payment type, return all the enabled ones.
		if ( '' === $selected_payment_type ) {
			return $this->get_upe_enabled_at_checkout_payment_method_ids( $order_id );
		}

		// Check if this is for an express payment
		if ( ! empty( $express_payment_type ) ) {
			switch ( $express_payment_type ) {
				case WC_Stripe_UPE_Payment_Method_Link::STRIPE_ID:
					return [ WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID, WC_Stripe_UPE_Payment_Method_Link::STRIPE_ID ];
				case WC_Stripe_Payment_Methods::AMAZON_PAY:
					return [ WC_Stripe_Payment_Methods::AMAZON_PAY ];
				case WC_Stripe_Payment_Methods::GOOGLE_PAY:
				case WC_Stripe_Payment_Methods::APPLE_PAY:
				default:
					return [ WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID ];
			}
		}

		// If the "card" type was selected and Link is enabled, include Link in the types,
		// to support paying with cards stored in Link.
		if (
			WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID === $selected_payment_type &&
			in_array(
				WC_Stripe_UPE_Payment_Method_Link::STRIPE_ID,
				$this->get_upe_enabled_payment_method_ids(),
				true
			)
		) {
			return [
				WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID,
				WC_Stripe_UPE_Payment_Method_Link::STRIPE_ID,
			];
		}

		// Otherwise, return the selected payment method type.
		return [ $selected_payment_type ];
	}

	/**
	 * Checks if the save option for a payment method should be displayed or not.
	 *
	 * @param WC_Stripe_UPE_Payment_Method $payment_method UPE Payment Method instance.
	 * @return bool - True if the payment method is reusable and the saved cards feature is enabled for the gateway and there is no subscription item in the cart, false otherwise.
	 */
	protected function should_upe_payment_method_show_save_option( $payment_method ) {
		if ( $payment_method->is_reusable() ) {
			// When Link is enabled, hide the store-level save checkbox for both
			// the card method and the Link method itself — Link handles save
			// consent via the Payment Element, so neither needs the WC checkbox.
			// OC is excluded here because its registration-level showSaveOption
			// must stay true so WC Blocks renders the checkbox container; the
			// frontend uses showSaveOptionByMethod to toggle it per sub-method.
			if (
				! $payment_method instanceof WC_Stripe_UPE_Payment_Method_OC &&
				in_array( $payment_method->get_id(), [ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::LINK ], true ) &&
				WC_Stripe_UPE_Payment_Method_Link::is_link_enabled( $this )
			) {
				return false;
			}

			// If a subscription in the cart, it will be saved by default so no need to show the option.
			// If force save payment method is true, no need to show the option.
			return $this->is_saved_cards_enabled() && ! $this->is_subscription_item_in_cart() && ! $this->is_pre_order_charged_upon_release_in_cart() && ! WC_Stripe_Helper::should_force_save_payment_method();
		}

		return false;
	}

	/**
	 * Determines the gateway ID to set as the subscription order's payment method.
	 *
	 * Some UPE payment methods use different gateway IDs to process their payments. eg Bancontact uses SEPA tokens, cards use 'stripe' etc.
	 * This function will return the correct gateway ID which should be recorded on the subscription so that the correct payment method is used to process future payments.
	 *
	 * @param WC_Stripe_UPE_Payment_Method $payment_method The UPE payment method instance.
	 * @return string The gateway ID to set on the subscription/order.
	 */
	protected function get_upe_gateway_id_for_order( $payment_method ) {
		$token_gateway_type = $payment_method->get_retrievable_type();

		if ( WC_Stripe_Payment_Methods::CARD === $token_gateway_type ||
			WC_Stripe_Payment_Methods::LINK === $token_gateway_type ) {
			return $this->id;
		}

		return $this->payment_methods[ $token_gateway_type ]->id;
	}

	/**
	 * Checks if the current page is the order details page.
	 *
	 * @return bool Whether the current page is the order details page.
	 */
	protected function is_order_details_page() {
		$query_params = wp_unslash( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		if ( WC_Stripe_Woo_Compat_Utils::is_custom_orders_table_enabled() ) { // If custom order tables are enabled, we need to check the page query param.
			return isset( $query_params['page'] ) && 'wc-orders' === $query_params['page'] && isset( $query_params['id'] );
		}

		// If custom order tables are not enabled, we need to check the post type and action query params.
		$is_shop_order_post_type = isset( $query_params['post'] ) && 'shop_order' === get_post_type( $query_params['post'] );
		return isset( $query_params['action'] ) && 'edit' === $query_params['action'] && $is_shop_order_post_type;
	}

	/**
	 * Checks if this is a refund request.
	 *
	 * @return bool Whether this is a refund request.
	 */
	private function is_refund_request() {
		return isset( $_POST['action'] ) && 'woocommerce_refund_line_items' === $_POST['action']; // phpcs:ignore WordPress.Security.NonceVerification.Missing
	}

	/**
	 * Depending on the payment method used to process the payment, we may need to redirect the user to a URL for further processing.
	 *
	 * - Voucher payments (Boleto or Oxxo or Multibanco) respond with a hash URL so the client JS code can recognize the response, pull out the necessary args and handle the displaying of the voucher.
	 * - Wallet payments (CashApp or WeChat) respond with a hash URL so the client JS code can recognize the response, pull out the necessary args and handle the displaying of the modal.
	 * - Other payment methods like Giropay, iDEAL, Alipay etc require a redirect to a URL provided by Stripe.
	 * - 3DS Card payments return a hash URL so the client JS code can recognize the response, pull out the necessary PI args and display the 3DS confirmation modal.
	 *
	 * @param $return_url string The return URL.
	 * @param $payment_intent object The payment intent object.
	 * @param $payment_information array The payment information.
	 * @param $order WC_Order The order.
	 * @param $payment_needed bool Whether payment is needed.
	 * @return string The redirect URL.
	 */
	protected function get_redirect_url( $return_url, $payment_intent, $payment_information, $order, $payment_needed ) {
		$selected_payment_type = $this->get_selected_payment_type_from_info( $payment_information );
		if ( $this->is_payment_using_method_types( WC_Stripe_Payment_Methods::VOUCHER_PAYMENT_METHODS, $selected_payment_type, $payment_intent ) ) {
			// For Voucher payment method types (Boleto/Oxxo/Multibanco), redirect the customer to a URL hash formatted #wc-stripe-voucher-{order_id}:{payment_method_type}:{client_secret}:{redirect_url} to confirm the intent which also displays the voucher.
			return sprintf(
				'#wc-stripe-voucher-%s:%s:%s:%s',
				$order->get_id(),
				$selected_payment_type,
				$payment_intent->client_secret,
				rawurlencode( $return_url )
			);
		} elseif ( $this->is_payment_using_method_types( WC_Stripe_Payment_Methods::WALLET_PAYMENT_METHODS, $selected_payment_type, $payment_intent ) ) {
			// For Wallet payment method types (CashApp/WeChat Pay), redirect the customer to a URL hash formatted #wc-stripe-wallet-{order_id}:{payment_method_type}:{payment_intent_type}:{client_secret}:{redirect_url} to confirm the intent which also displays the modal.
			return sprintf(
				'#wc-stripe-wallet-%s:%s:%s:%s:%s:%s',
				$order->get_id(),
				$selected_payment_type,
				$payment_intent->object,
				$payment_intent->client_secret,
				rawurlencode( $return_url ),
				wp_create_nonce( 'wc_stripe_update_order_status_nonce' )
			);
		} elseif ( isset( $payment_intent->next_action->type ) && in_array( $payment_intent->next_action->type, [ 'redirect_to_url', 'alipay_handle_redirect' ], true ) && ! empty( $payment_intent->next_action->{$payment_intent->next_action->type}->url ) ) {
			return $payment_intent->next_action->{$payment_intent->next_action->type}->url;
		}

		return sprintf(
			'#wc-stripe-confirm-%s:%s:%s:%s',
			$payment_needed ? 'pi' : 'si',
			$order->get_id(),
			$payment_intent->client_secret,
			wp_create_nonce( 'wc_stripe_update_order_status_nonce' )
		);
	}

	/**
	 * Whether the payment being processed uses one of the given payment method types.
	 *
	 * The selected type is authoritative: under Dynamic Payment Methods the intent's
	 * `payment_method_types` lists every PMC-enabled method, not the customer's selection.
	 * The intent-types intersect remains as a fallback when there is no selection reference.
	 *
	 * @param string[] $payment_method_types  Payment method types to match against.
	 * @param string   $selected_payment_type The resolved selected payment type, '' when unknown.
	 * @param object   $payment_intent        The Stripe payment intent.
	 *
	 * @return bool
	 */
	private function is_payment_using_method_types( array $payment_method_types, string $selected_payment_type, $payment_intent ): bool {
		if ( '' !== $selected_payment_type ) {
			return in_array( $selected_payment_type, $payment_method_types, true );
		}

		return isset( $payment_intent->payment_method_types ) && count( array_intersect( $payment_method_types, $payment_intent->payment_method_types ) ) !== 0;
	}

	/**
	 * Saves the default appearance settings to a transient cache.
	 *
	 * Individual appearance settings are saved for both block and shortcode checkout and also against each theme so that changing the theme will use different transient setting.
	 *
	 * @deprecated 10.5.0 Appearance is fully managed by the client.
	 */
	public function save_appearance_ajax() {
		wc_deprecated_function( __METHOD__, '10.5.0' );
	}

	/**
	 * Clears the appearance transients when a Block theme is updated or customized.
	 * This ensures the UPE appearance is regenerated with the new theme colors.
	 *
	 * @deprecated 10.5.0 Appearance is fully managed by the client.
	 *
	 * @param int     $post_id The post ID.
	 * @param WP_Post $post    The post object.
	 */
	public function clear_appearance_transients_block_theme( $post_id, $post ) {
		wc_deprecated_function( __METHOD__, '10.5.0' );
	}

	/**
	 * Clears the appearance transients when a classic theme is updated or customized.
	 * This ensures the UPE appearance is regenerated with the new theme colors.
	 *
	 * @deprecated 10.5.0 Appearance is fully managed by the client.
	 */
	public function clear_appearance_transients() {
		wc_deprecated_function( __METHOD__, '10.5.0' );
	}

	/**
	 * Hide "Pay" and "Cancel" action buttons for pending orders if they take a while to be confirmed.
	 *
	 * @param array     $actions An array with the default actions.
	 * @param \WC_Order $order The order.
	 * @return array
	 */
	public function filter_my_account_my_orders_actions( $actions, $order ): array {
		if ( ! $order || ! is_a( $order, 'WC_Order' ) ) {
			return $actions;
		}

		if ( ! is_order_received_page() ) {
			return $actions;
		}

		if ( ! $order->has_status( OrderStatus::PENDING ) ) {
			return $actions;
		}

		$methods_with_delayed_confirmation = [
			WC_Stripe_Payment_Methods::BACS_DEBIT_LABEL,
		];
		if ( in_array( $order->get_payment_method_title(), $methods_with_delayed_confirmation, true ) ) {
			unset( $actions['pay'], $actions['cancel'] );
		}

		// If the order has a checkout session ID and is pending, hide the action buttons. The orders with checkout sessions take a while to be processed via webhooks.
		$checkout_session_id = WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( $order );
		if ( $checkout_session_id ) {
			unset( $actions['pay'], $actions['cancel'] );
		}

		return $actions;
	}

	/**
	 * Checks if Google Pay and Apple Pay (ECE) are enabled.
	 *
	 * @return bool
	 */
	public function is_express_checkout_enabled() {
		// If the payment method configurations API is not enabled, we fallback to the enabled payment methods stored in the DB.
		if ( ! WC_Stripe_Payment_Method_Configurations::is_enabled() ) {
			return 'yes' === $this->get_option( 'express_checkout' );
		}

		$enabled_payment_method_ids = $this->get_upe_enabled_payment_method_ids();

		// If sync was just disabled (e.g., valid empty PMC list), fall back to the DB option.
		if ( ! WC_Stripe_Payment_Method_Configurations::is_enabled() ) {
			return 'yes' === $this->get_option( 'express_checkout' );
		}

		// Legacy consumers use this aggregate to decide whether either wallet is enabled.
		if (
			in_array( WC_Stripe_Payment_Methods::APPLE_PAY, $enabled_payment_method_ids, true ) ||
			in_array( WC_Stripe_Payment_Methods::GOOGLE_PAY, $enabled_payment_method_ids, true )
		) {
			return true;
		}

		// When PMC retrieval fails before `express_checkout` has been persisted in settings,
		// fall back to the gateway option so its default ('yes') stays effective.
		return ! WC_Stripe_Payment_Method_Configurations::has_cached_configuration() && 'yes' === $this->get_option( 'express_checkout' );
	}

	/**
	 * Use the wallet selection from the active PMC, with a local fallback on fetch failure.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function is_apple_pay_enabled(): bool {
		return $this->is_wallet_enabled( WC_Stripe_Payment_Methods::APPLE_PAY );
	}

	/**
	 * Use the wallet selection from the active PMC, with a local fallback on fetch failure.
	 *
	 * @since x.x.x
	 * @return bool
	 */
	public function is_google_pay_enabled(): bool {
		return $this->is_wallet_enabled( WC_Stripe_Payment_Methods::GOOGLE_PAY );
	}

	private function is_wallet_enabled( string $wallet ): bool {
		// Apply the existing form default without seeding the optional wallet keys.
		$this->settings['express_checkout'] = $this->get_option( 'express_checkout' );
		if ( ! WC_Stripe_Payment_Method_Configurations::is_enabled() ) {
			return true === WC_Stripe_Payment_Method_Configurations::get_saved_wallet_settings( $this->settings )[ $wallet ];
		}

		$enabled_ids = $this->get_upe_enabled_payment_method_ids();
		$local       = true === WC_Stripe_Payment_Method_Configurations::get_saved_wallet_settings( $this->settings )[ $wallet ];
		if ( ! WC_Stripe_Payment_Method_Configurations::is_enabled() ) {
			return $local;
		}

		return in_array( $wallet, $enabled_ids, true ) || ( ! WC_Stripe_Payment_Method_Configurations::has_cached_configuration() && $local );
	}

	/**
	 * Checks if Google Pay and Apple Pay (ECE) are enabled.
	 *
	 * @deprecated 10.6.0 Use is_express_checkout_enabled() instead.
	 * @return bool
	 */
	public function is_payment_request_enabled() {
		wc_deprecated_function( __METHOD__, '10.6.0', 'WC_Stripe_UPE_Payment_Gateway::is_express_checkout_enabled' );
		return $this->is_express_checkout_enabled();
	}

	/**
	 * Override the parent admin_options method.
	 */
	public function admin_options() {
		/**
		 * Fires when rendering the Stripe gateway admin options wrapper.
		 *
		 * @param WC_Stripe_UPE_Payment_Gateway $gateway Stripe UPE payment gateway instance.
		 */
		do_action( 'wc_stripe_gateway_admin_options_wrapper', $this );
	}

	/**
	 * Completes an order without a positive value.
	 *
	 * @since 10.3.0. Migrated from the legacy checkout.
	 *
	 * @param \WC_Order $order             The order to complete.
	 * @param object    $prepared_source   Payment source and customer data.
	 * @param boolean   $force_save_source Whether the payment source must be saved, like when dealing with a Subscription setup.
	 * @return array                      Redirection data for `process_payment`.
	 */
	public function complete_free_order( \WC_Order $order, object $prepared_source, bool $force_save_source ): array {
		if ( $force_save_source ) {
			$intent_secret = $this->setup_intent( $order, $prepared_source );

			if ( ! empty( $intent_secret ) ) {
				// `get_return_url()` must be called immediately before returning a value.
				return [
					'result'              => 'success',
					'redirect'            => $this->get_return_url( $order ),
					'setup_intent_secret' => $intent_secret,
				];
			}
		}

		// Remove cart.
		WC()->cart->empty_cart();

		$order->payment_complete();

		// Return thank you page redirect.
		return [
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		];
	}

	/**
	 * Displays the Stripe fee
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @param int $order_id The ID of the order.
	 * @return void
	 */
	public function display_order_fee( int $order_id ): void {
		/**
		 * Filters whether the Stripe fee should be hidden on the order screen.
		 *
		 * @param bool $hide     Whether to hide the Stripe fee.
		 * @param int  $order_id Order ID.
		 */
		if ( apply_filters( 'wc_stripe_hide_display_order_fee', false, $order_id ) ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$fee          = $order_helper->get_stripe_fee( $order );
		$currency     = $order_helper->get_stripe_currency( $order );

		if ( ! $fee || ! $currency ) {
			return;
		}

		$formatted_fee = wc_price( (float) $fee, [ 'currency' => $currency ] );
		if ( strtoupper( $order->get_currency() ) !== strtoupper( $currency ) ) {
			$formatted_fee .= ' ' . esc_html( strtoupper( $currency ) );
		}

		?>

		<tr>
			<td class="label stripe-fee">
				<?php echo wc_help_tip( __( 'This represents the fee Stripe collects for the transaction.', 'woocommerce-gateway-stripe' ) ); /* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped */ ?>
				<?php esc_html_e( 'Stripe Fee:', 'woocommerce-gateway-stripe' ); ?>
			</td>
			<td width="1%"></td>
			<td class="total">
				-<?php echo $formatted_fee; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</td>
		</tr>

		<?php
	}

	/**
	 * Displays the amount the customer actually paid when Adaptive Pricing converted the order into
	 * the shopper's local currency. Nothing is rendered for non-Adaptive-Pricing orders.
	 *
	 * @param int $order_id The ID of the order.
	 * @return void
	 */
	public function display_paid_by_customer_amount( int $order_id ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$presentment_data = $this->get_presentment_data_from_order( $order );
		if ( null === $presentment_data ) {
			return;
		}

		$presentment_currency_upper = strtoupper( $presentment_data['currency'] );
		$amount                     = WC_Stripe_Helper::get_woocommerce_amount_from_stripe_amount(
			$presentment_data['amount'],
			$presentment_data['currency']
		);
		$formatted_amount           = wc_price( (float) $amount, [ 'currency' => $presentment_currency_upper ] );

		// Only spell out the currency code when its symbol clashes with the store's (e.g. USD and AUD both "$").
		if ( get_woocommerce_currency_symbol( strtoupper( $order->get_currency() ) ) === get_woocommerce_currency_symbol( $presentment_currency_upper ) ) {
			$formatted_amount .= ' (' . esc_html( $presentment_currency_upper ) . ')';
		}

		?>

		<tr>
			<td class="label stripe-paid-by-customer">
				<?php echo wc_help_tip( __( 'The amount the customer paid in their local currency after Adaptive Pricing conversion. Your settlement is unaffected.', 'woocommerce-gateway-stripe' ) ); /* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped */ ?>
				<?php esc_html_e( 'Paid by customer:', 'woocommerce-gateway-stripe' ); ?>
			</td>
			<td width="1%"></td>
			<td class="total">
				<?php echo $formatted_amount; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</td>
		</tr>

		<?php
	}

	/**
	 * Displays the net total of the transaction without the charges of Stripe.
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @param int $order_id The ID of the order.
	 * @return void
	 */
	public function display_order_payout( int $order_id ): void {
		/**
		 * Filters whether the Stripe payout should be hidden on the order screen.
		 *
		 * @param bool $hide     Whether to hide the Stripe payout.
		 * @param int  $order_id Order ID.
		 */
		if ( apply_filters( 'wc_stripe_hide_display_order_payout', false, $order_id ) ) {
			return;
		}

		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$net          = $order_helper->get_stripe_net( $order );
		$currency     = $order_helper->get_stripe_currency( $order );

		if ( ! $net || ! $currency ) {
			return;
		}

		$formatted_net = wc_price( (float) $net, [ 'currency' => $currency ] );
		if ( strtoupper( $order->get_currency() ) !== strtoupper( $currency ) ) {
			$formatted_net .= ' ' . esc_html( strtoupper( $currency ) );
		}

		?>

		<tr>
			<td class="label stripe-payout">
				<?php echo wc_help_tip( __( 'This represents the net total that will be credited to your Stripe bank account. This may be in the currency that is set in your Stripe account.', 'woocommerce-gateway-stripe' ) ); /* phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped */ ?>
				<?php esc_html_e( 'Stripe Payout:', 'woocommerce-gateway-stripe' ); ?>
			</td>
			<td width="1%"></td>
			<td class="total">
				<?php echo $formatted_net; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
			</td>
		</tr>

		<?php
	}

	/**
	 * Adds an error message wrapper to each saved method.
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @param WC_Payment_Token $token Payment Token.
	 * @return string                 Generated payment method HTML
	 */
	public function get_saved_payment_method_option_html( $token ) {
		$html          = parent::get_saved_payment_method_option_html( $token );
		$error_wrapper = '<div class="stripe-source-errors" role="alert"></div>';

		return preg_replace( '~</(\w+)>\s*$~', "$error_wrapper</$1>", $html );
	}

	/**
	 * Attached to `woocommerce_payment_successful_result` with a late priority,
	 * this method will combine the "naturally" generated redirect URL from
	 * WooCommerce and a payment/setup intent secret into a hash, which contains both
	 * the secret, and a proper URL, which will confirm whether the intent succeeded.
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @param array $result   The result from `process_payment`.
	 * @param int   $order_id The ID of the order which is being paid for.
	 * @return array
	 */
	public function modify_successful_payment_result( array $result, int $order_id ): array {
		if ( ! isset( $result['payment_intent_secret'] ) && ! isset( $result['setup_intent_secret'] ) ) {
			// Only redirects with intents need to be modified.
			return $result;
		}

		// Put the final thank you page redirect into the verification URL.
		$query_params = [
			'order'       => $order_id,
			'nonce'       => wp_create_nonce( 'wc_stripe_confirm_pi' ),
			'redirect_to' => rawurlencode( $result['redirect'] ),
		];

		$force_save_source_value = apply_filters_deprecated(
			'wc_stripe_force_save_source',
			[ false ],
			'9.6.0',
			'',
			'This filter has no direct replacement in legacy payment flows.'
		);

		// We want to save the payment method if requested or forced, AND if we are not
		// already using a saved payment method.
		if ( ( $this->save_payment_method_requested() || $force_save_source_value ) &&
			! $this->is_using_saved_payment_method() ) {
			$query_params['save_payment_method'] = true;
		}

		$verification_url = add_query_arg( $query_params, WC_AJAX::get_endpoint( 'wc_stripe_verify_intent' ) );

		if ( isset( $result['payment_intent_secret'] ) ) {
			$redirect_signature = sprintf(
				'#confirm-pi-%s:%s',
				$result['payment_intent_secret'],
				rawurlencode( wp_sanitize_redirect( esc_url_raw( $verification_url ) ) )
			);
		} elseif ( isset( $result['setup_intent_secret'] ) ) {
			$redirect_signature = sprintf(
				'#confirm-si-%s:%s',
				$result['setup_intent_secret'],
				rawurlencode( wp_sanitize_redirect( esc_url_raw( $verification_url ) ) )
			);
		}

		return [
			'result'   => 'success',
			'redirect' => $redirect_signature, // This signature will be used by JS to redirect to the proper URL.
		];
	}

	/**
	 * Executed between the "Checkout" and "Thank you" pages, this
	 * method updates orders based on the status of associated PaymentIntents.
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @param \WC_Order $order The order which is in a transitional state.
	 * @return void
	 * @throws WC_Stripe_Exception When the confirmed intent no longer matches the order (amount, currency, or payment type).
	 */
	public function verify_intent_after_checkout( \WC_Order $order ): void {
		$payment_method = $order->get_payment_method();
		if ( $payment_method !== $this->id ) {
			// If this is not the payment method, an intent would not be available.
			return;
		}

		$intent = $this->get_intent_from_order( $order );
		if ( ! $intent ) {
			// No intent, redirect to the order received page for further actions.
			return;
		}

		// A webhook might have modified or locked the order while the intent was retreived. This ensures we are reading the right status.
		clean_post_cache( $order->get_id() );
		$order = wc_get_order( $order->get_id() );

		if ( ! $order->has_status(
			/** This filter is documented in includes/class-wc-stripe-webhook-handler.php. */
			apply_filters(
				'wc_stripe_allowed_payment_processing_statuses',
				[ OrderStatus::PENDING, OrderStatus::FAILED ],
				$order
			)
		) ) {
			// If payment has already been completed, this function is redundant.
			return;
		}

		$order_helper = WC_Stripe_Order_Helper::get_instance();

		if ( $order_helper->lock_order_payment( $order ) ) {
			return;
		}

		if ( 'setup_intent' === $intent->object && WC_Stripe_Intent_Status::SUCCEEDED === $intent->status ) {
			WC()->cart->empty_cart();
			if ( $this->has_pre_order( $order ) ) {
				$this->mark_order_as_pre_ordered( $order );
			} else {
				$order->payment_complete();
			}
		} elseif ( WC_Stripe_Intent_Status::SUCCEEDED === $intent->status || WC_Stripe_Intent_Status::REQUIRES_CAPTURE === $intent->status ) {
			// The order total can drift above the amount authorized on the intent between
			// intent creation and this confirmation (for example when Store API coupon
			// revalidation drops a coupon and persists a higher total without re-syncing the
			// intent). Confirm the settled amount still matches before completing, so the order
			// cannot be marked paid for more than Stripe authorized. Only the amount can drift on
			// this path (the intent is the order's own succeeded intent), so this checks the amount
			// rather than validate_intent_for_order(), whose note would otherwise blame the amount
			// for a currency or payment-type difference.
			// $order is already confirmed to be a WC_Order by the has_status() call above; the
			// guard only narrows the type for the amount check.
			if ( $order instanceof WC_Order && ! $order_helper->intent_amount_matches_order( $order, $intent ) ) {
				// Stripe already charged the smaller amount, so hold the order for review with a note
				// instead of leaving it pending with nothing recorded, and clear the awaiting-action meta.
				$order_helper->hold_order_for_amount_mismatch( $order, $intent );
				$order_helper->unlock_order_payment( $order );
				$order_helper->remove_payment_awaiting_action( $order );
				throw new WC_Stripe_Exception( 'intent_order_mismatch', __( "We're not able to process this payment. Please try again later.", 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}

			// Proceed with the payment completion.
			$this->handle_intent_verification_success( $order, $intent );
		} elseif ( WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD === $intent->status ) {
			// `requires_payment_method` means that SCA got denied for the current payment method.
			$this->handle_intent_verification_failure( $order, $intent );
		}

		$order_helper->unlock_order_payment( $order );

		/**
		 * This meta is to prevent stores with short hold stock settings from cancelling orders while waiting for payment to be finalised by Stripe or the customer (i.e. completing 3DS or payment redirects).
		 * Now that payment is confirmed, we can remove this meta.
		 */
		$order_helper->remove_payment_awaiting_action( $order );
	}

	/**
	 * Called after an intent verification succeeds, this allows
	 * specific APNs or children of this class to modify its behavior.
	 *
	 * @param \WC_Order $order The order whose verification succeeded.
	 * @param stdClass $intent The Payment Intent object.
	 * @return void
	 */
	protected function handle_intent_verification_success( \WC_Order $order, stdClass $intent ): void {
		if ( ! WC_Stripe_Order_Helper::get_instance()->validate_successful_intent_or_hold_order( $order, $intent ) ) {
			return;
		}

		$this->process_response( $this->get_latest_charge_from_intent( $intent ), $order );
		$this->maybe_process_subscription_early_renewal_success( $order, $intent );
	}

	/**
	 * Called after an intent verification fails, this allows
	 * specific APNs or children of this class to modify its behavior.
	 *
	 * @param \WC_Order $order The order whose verification failed.
	 * @param stdClass $intent The Payment Intent object.
	 * @return void
	 */
	protected function handle_intent_verification_failure( \WC_Order $order, stdClass $intent ): void {
		$this->failed_sca_auth( $order, $intent );
		$this->maybe_process_subscription_early_renewal_failure( $order, $intent );
	}

	/**
	 * Checks if the payment intent associated with an order failed and records the event.
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @param \WC_Order $order  The order which should be checked.
	 * @param object    $intent The intent, associated with the order.
	 * @return void
	 */
	public function failed_sca_auth( \WC_Order $order, stdClass $intent ): void {
		// If the order has already failed, do not repeat the same message.
		if ( $order->has_status( OrderStatus::FAILED ) ) {
			return;
		}

		// Load the right message and update the status.
		$status_message = isset( $intent->last_payment_error )
			/* translators: 1) The error message that was received from Stripe. */
			? sprintf( __( 'Stripe SCA authentication failed. Reason: %s', 'woocommerce-gateway-stripe' ), $intent->last_payment_error->message )
			: __( 'Stripe SCA authentication failed.', 'woocommerce-gateway-stripe' );
		$order->update_status( OrderStatus::FAILED, $status_message );
	}

	/**
	 * Preserves the "wc-stripe-confirmation" URL parameter so the user can complete the SCA authentication after logging in.
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @param string   $pay_url Current computed checkout URL for the given order.
	 * @param \WC_Order $order Order object.
	 *
	 * @return string Checkout URL for the given order.
	 */
	public function get_checkout_payment_url( string $pay_url, \WC_Order $order ): string {
		global $wp;

		if ( isset( $_GET['wc-stripe-confirmation'] ) && isset( $wp->query_vars['order-pay'] ) && $wp->query_vars['order-pay'] == $order->get_id() ) {
			$pay_url = add_query_arg( 'wc-stripe-confirmation', 1, $pay_url );
		}
		return esc_url_raw( $pay_url );
	}

	/**
	 * Checks whether new keys are being entered when saving options.
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @return void
	 */
	public function process_admin_options(): void {
		// Load all old values before the new settings get saved.
		$old_publishable_key      = $this->get_option( 'publishable_key' );
		$old_secret_key           = $this->get_option( 'secret_key' );
		$old_test_publishable_key = $this->get_option( 'test_publishable_key' );
		$old_test_secret_key      = $this->get_option( 'test_secret_key' );

		parent::process_admin_options();

		// Load all old values after the new settings have been saved.
		$new_publishable_key      = $this->get_option( 'publishable_key' );
		$new_secret_key           = $this->get_option( 'secret_key' );
		$new_test_publishable_key = $this->get_option( 'test_publishable_key' );
		$new_test_secret_key      = $this->get_option( 'test_secret_key' );

		// Checks whether a value has transitioned from a non-empty value to a new one.
		$has_changed = function ( $old_value, $new_value ) {
			return ! empty( $old_value ) && ( $old_value !== $new_value );
		};

		// Look for updates.
		if (
			$has_changed( $old_publishable_key, $new_publishable_key )
			|| $has_changed( $old_secret_key, $new_secret_key )
			|| $has_changed( $old_test_publishable_key, $new_test_publishable_key )
			|| $has_changed( $old_test_secret_key, $new_test_secret_key )
		) {
			update_option( 'wc_stripe_show_changed_keys_notice', 'yes' );
		}
	}

	/**
	 * Checks whether the gateway is enabled.
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @return bool The result.
	 */
	public function is_enabled(): bool {
		return 'yes' === $this->get_option( 'enabled' );
	}

	/**
	 * Disables gateway.
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @return void
	 */
	public function disable(): void {
		$this->update_option( 'enabled', 'no' );
	}

	/**
	 * Enables gateway.
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @return void
	 */
	public function enable(): void {
		$this->update_option( 'enabled', 'yes' );
	}

	/**
	 * Returns whether test_mode is active for the gateway.
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @return boolean Test mode enabled if true, disabled if false.
	 */
	public function is_in_test_mode(): bool {
		return 'yes' === $this->get_option( 'testmode' );
	}

	/**
	 * Determines whether the "automatic" or "manual" capture setting is enabled.
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @return bool
	 */
	public function is_automatic_capture_enabled(): bool {
		return empty( $this->get_option( 'capture' ) ) || $this->get_option( 'capture' ) === 'yes';
	}

	/**
	 * Determine if the gateway still requires setup.
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @return bool
	 */
	public function needs_setup(): bool {
		if ( $this->testmode ) {
			return ! $this->get_option( 'test_publishable_key' ) || ! $this->get_option( 'test_secret_key' );
		}
		return ! $this->get_option( 'publishable_key' ) || ! $this->get_option( 'secret_key' );
	}

	/**
	 * Validates a field value before updating.
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @param string       $field_key the form field key.
	 * @param string|array $field_value the form field value.
	 *
	 * @return bool True if the value was updated, false otherwise.
	 */
	public function update_validated_option( string $field_key, $field_value ): bool {
		$validated_field_value = $this->validate_field( $field_key, $field_value );
		return $this->update_option( $field_key, $validated_field_value );
	}

	/**
	 * Retrieves validated field value.
	 *
	 * @since 10.3.0 Migrated from the legacy checkout.
	 *
	 * @param string       $field_key the form field key.
	 * @param string|array $empty_value fallback value.
	 *
	 * @return string|array validated field value.
	 */
	public function get_validated_option( string $field_key, $empty_value = null ) {
		$value = parent::get_option( $field_key, $empty_value );
		return $this->validate_field( $field_key, $value );
	}

	/**
	 * Resolves the UPE payment method instance used for a payment being processed.
	 *
	 * Base UPE uses the selected payment type sent from the checkout form. Subclasses may
	 * override to derive the method from other fields in the payment information (e.g. OCS
	 * uses the payment-method-details type returned by the Payment Element).
	 *
	 * @param array $payment_information Payment information array used in process_payment.
	 * @return WC_Stripe_UPE_Payment_Method|null
	 */
	protected function resolve_upe_payment_method_for_processing( array $payment_information ): ?WC_Stripe_UPE_Payment_Method {
		$selected_payment_type = $payment_information['selected_payment_type'];
		return $this->payment_methods[ $selected_payment_type ] ?? null;
	}

	/**
	 * Resolves the payment-method instance used when creating a saved token from a setup intent.
	 *
	 * @param string             $payment_method_type    Stripe payment method type key.
	 * @param array|object|false $payment_method_details Payment method details array or object (false when unavailable).
	 *
	 * @return WC_Stripe_UPE_Payment_Method|null
	 */
	protected function resolve_payment_method_for_setup_intent( $payment_method_type, $payment_method_details ): ?WC_Stripe_UPE_Payment_Method {
		return $this->payment_methods[ $payment_method_type ] ?? null;
	}

	/**
	 * Resolves the selected payment type + payment method types sent to Stripe when creating an intent.
	 *
	 * @param string      $selected_payment_type   Currently selected payment type.
	 * @param string|null $payment_method_id       Stripe payment method id (may be empty for express flows).
	 * @param object      $payment_method_details  Payment method details object from Stripe.
	 * @param WC_Order    $order                   WC order being paid.
	 * @param string|null $express_payment_type         Express checkout type if applicable.
	 * @param bool        $save_payment_method_to_store  Whether the payment method should be saved.
	 *
	 * @return array{
	 *     selected_payment_type: string,
	 *     payment_method_types: string[],
	 *     save_payment_method_to_store: bool
	 * } The selected payment type, the payment method types to send to Stripe, and whether to save the payment method.
	 */
	protected function resolve_intent_payment_method_types( string $selected_payment_type, ?string $payment_method_id, object $payment_method_details, WC_Order $order, ?string $express_payment_type, bool $save_payment_method_to_store = false ): array {
		return [
			'selected_payment_type'        => $selected_payment_type,
			'payment_method_types'         => $this->get_payment_method_types_for_intent_creation(
				$selected_payment_type,
				$order->get_id(),
				$this->get_express_payment_type_from_request()
			),
			'save_payment_method_to_store' => $save_payment_method_to_store,
		];
	}

	/**
	 * Resolves the payment method type used to build payment_method_options on the intent.
	 *
	 * @param string $selected_payment_type  Selected payment type from checkout.
	 * @param object $payment_method_details Payment method details from Stripe.
	 *
	 * @return string
	 */
	protected function resolve_payment_method_type_for_options( string $selected_payment_type, $payment_method_details ): string {
		return $selected_payment_type;
	}

	/**
	 * Resolves the payment method type + instance used when saving a token from a successful payment.
	 *
	 * @param string $payment_method_type   Payment method type currently in scope.
	 * @param object $payment_method_object Payment method object from Stripe.
	 *
	 * @return array{0: string, 1: WC_Stripe_UPE_Payment_Method|null}
	 */
	protected function resolve_payment_method_for_saved_token( string $payment_method_type, $payment_method_object ): array {
		// The type may not map to a registered method instance (e.g. a type unsupported by this store); callers null-check.
		return [ $payment_method_type, $this->payment_methods[ $payment_method_type ] ?? null ];
	}

	/**
	 * Resolves the selected payment type represented by a payment information array.
	 *
	 * Base UPE always returns the form-submitted `selected_payment_type`. The OCS variant
	 * prefers the Stripe-returned `payment_method_details->type` when present (the form-sent
	 * value is always the consolidated OC handle under OCS).
	 *
	 * @param array $payment_information Payment information array.
	 *
	 * @return string
	 */
	public function get_selected_payment_type_from_info( array $payment_information ): string {
		return (string) $payment_information['selected_payment_type'];
	}


	/**
	 * Ensures validated field values.
	 *
	 * @param string       $field_key the form field key.
	 * @param string|array $field_value the form field value.
	 *
	 * @return string|array validated field value.
	 */
	private function validate_field( string $field_key, $field_value ) {
		if ( is_callable( [ $this, 'validate_' . $field_key . '_field' ] ) ) {
			return $this->{'validate_' . $field_key . '_field'}( $field_key, $field_value );
		}

		if ( empty( $this->form_fields ) ) {
			$this->init_form_fields();
		}
		if ( array_key_exists( $field_key, $this->form_fields ) ) {
			$field_type = $this->form_fields[ $field_key ]['type'];

			if ( is_callable( [ $this, 'validate_' . $field_type . '_field' ] ) ) {
				return $this->{'validate_' . $field_type . '_field'}( $field_key, $field_value );
			}
		}

		return $this->validate_text_field( $field_key, $field_value );
	}

	/**
	 * Fetches the checkout session object from the order meta and retrieves the session details from Stripe.
	 *
	 * @param WC_Order $order                 The order whose checkout session should be fetched.
	 * @param bool     $force_refresh         When true, bypasses the database cache and always
	 *                                        fetches a fresh session from Stripe. Use this when
	 *                                        the freshness of `status` / `payment_status` /
	 *                                        `last_payment_error` matters (e.g. handling a
	 *                                        customer return from a redirect-based payment method).
	 * @param bool     $expand_payment_intent When true, requests the session with `expand[]=payment_intent`
	 *                                        so `last_payment_error` is available on the returned object.
	 *                                        Only used by the redirect-return handler; other call sites
	 *                                        (e.g. presentment metadata population) don't need the
	 *                                        extra payload.
	 *
	 * @return object|null The checkout session object, or null if it could not be retrieved.
	 */
	private function get_checkout_session_from_order( WC_Order $order, bool $force_refresh = false, bool $expand_payment_intent = false ): ?object {
		$checkout_session_id = WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( $order );
		if ( ! $checkout_session_id ) {
			return null;
		}

		$cache_key        = 'checkout_session_' . $checkout_session_id;
		$checkout_session = $force_refresh ? null : WC_Stripe_Database_Cache::get( $cache_key );
		if ( ! $checkout_session ) {
			$request_url = 'checkout/sessions/' . $checkout_session_id;
			if ( $expand_payment_intent ) {
				$request_url .= '?expand[]=payment_intent';
			}

			try {
				$checkout_session = $this->stripe_request( $request_url, [], null, 'GET' );
			} catch ( WC_Stripe_Exception $e ) {
				WC_Stripe_Logger::error(
					'Exception fetching checkout session for order.',
					[
						'order_id'            => $order->get_id(),
						'checkout_session_id' => $checkout_session_id,
						'error_message'       => $e->getMessage(),
					]
				);

				return null;
			}

			if ( ! empty( $checkout_session->error ) ) {
				WC_Stripe_Logger::error(
					'Error fetching checkout session for order.',
					[
						'order_id'            => $order->get_id(),
						'checkout_session_id' => $checkout_session_id,
						'error_message'       => $checkout_session->error->message,
					]
				);

				return null;
			}

			WC_Stripe_Database_Cache::set( $cache_key, $checkout_session, HOUR_IN_SECONDS );
		}

		return $checkout_session;
	}

	/**
	 * Adds presentment amount and currency metadata to the order if they are not already set.
	 *
	 * @param WC_Order $order The order to which the presentment metadata should be added.
	 *
	 * @return void
	 */
	private function maybe_add_presentment_metadata_to_order( WC_Order $order ): void {
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		if ( ! $order_helper->get_stripe_checkout_session_id( $order )
			|| ( $order_helper->get_stripe_presentment_currency( $order ) && $order_helper->get_stripe_presentment_amount( $order ) )
			|| $order_helper->is_stripe_presentment_details_checked( $order ) ) {
			return;
		}

		$checkout_session = $this->get_checkout_session_from_order( $order );
		if ( null === $checkout_session ) {
			return;
		}

		if (
			empty( $checkout_session->presentment_details )
			|| ! isset(
				$checkout_session->presentment_details->presentment_amount,
				$checkout_session->presentment_details->presentment_currency
			)
		) {
			// A completed or expired session without presentment details (e.g. the shopper paid in the store currency, or
			// abandoned the checkout) will never gain them. This runs for every row of the admin Orders list, so without the
			// flag each order would fetch the session from Stripe again whenever the cached copy expires. Open sessions and
			// failed lookups are not flagged, so they are still checked later.
			if ( in_array( $checkout_session->status ?? null, [ 'complete', 'expired' ], true ) ) {
				$order_helper->set_stripe_presentment_details_checked( $order );
				$order->save_meta_data();
			}
			return;
		}

		if ( ! $order_helper->get_stripe_presentment_amount( $order ) ) {
			$order_helper->update_stripe_presentment_amount( $order, $checkout_session->presentment_details->presentment_amount );
		}

		if ( ! $order_helper->get_stripe_presentment_currency( $order ) ) {
			$order_helper->update_stripe_presentment_currency( $order, $checkout_session->presentment_details->presentment_currency );
		}

		$order->save_meta_data();
	}

	/**
	 * Prepares the data for the currency conversion notice based on the presentment amount and currency stored in the order meta.
	 *
	 * @param WC_Abstract_Order $order The order for which the currency conversion notice data should be prepared.
	 *
	 * @return array|null
	 */
	private function get_currency_conversion_notice_data( $order ): ?array {
		$presentment_data = $this->get_presentment_data_from_order( $order );
		if ( null === $presentment_data ) {
			return null;
		}

		$order_total = (float) $order->get_total();
		if ( $order_total <= 0 ) {
			return null;
		}

		$presentment_data['currency'] = strtolower( $presentment_data['currency'] ); // Make sure the original currency code is in lowercase.
		$presentment_currency_upper   = strtoupper( $presentment_data['currency'] );
		$woocommerce_amount           = WC_Stripe_Helper::get_woocommerce_amount_from_stripe_amount(
			$presentment_data['amount'],
			$presentment_data['currency']
		);

		// Use at least 3 decimal places for the rate regardless of the presentment currency's own decimal
		// exponent — a conversion rate is not a currency amount, and rounding e.g. 149.567 JPY/USD to 150
		// gives a misleading representation.
		$rate_decimals = 3;

		// Divide major-unit amounts so the rate is correct for currencies with different decimal exponents (e.g. JPY↔USD).
		$rate_amount = wc_format_decimal( (float) $woocommerce_amount / $order_total, $rate_decimals );

		return [
			'presentment_currency' => $presentment_currency_upper,
			'woocommerce_amount'   => $woocommerce_amount,
			'rate_amount'          => $rate_amount,
		];
	}

	/**
	 * Prepares the presentment amount and currency data based on the order meta to be used in the order details and emails.
	 *
	 * @param WC_Abstract_Order $order The order for which the presentment data should be prepared.
	 *
	 * @return array|null
	 */
	private function get_presentment_data_from_order( $order ): ?array {
		if ( ! $order instanceof WC_Order ) {
			return null;
		}

		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$checkout_session_id = $order_helper->get_stripe_checkout_session_id( $order );
		if ( ! $checkout_session_id ) {
			return null;
		}

		$this->maybe_add_presentment_metadata_to_order( $order );

		$amount   = (int) $order_helper->get_stripe_presentment_amount( $order );
		$currency = $order_helper->get_stripe_presentment_currency( $order );

		if ( $amount <= 0 || empty( $currency ) ) {
			return null;
		}

		return [
			'amount'   => $amount,
			'currency' => $currency,
		];
	}

	/**
	 * Magic setter to add warnings for deprecated properties.
	 *
	 * @param string $name  Property name.
	 * @param mixed  $value Value being assigned.
	 * @return void
	 */
	public function __set( $name, $value ) {
		if ( 'sepa_tokens_for_other_methods' === $name ) {
			wc_deprecated_function( static::class . '::$' . $name, '10.0.0', '$sepa_tokens_for_ideal and $sepa_tokens_for_bancontact' );
			$this->sepa_tokens_for_other_methods = $value;
			return;
		}
		if ( 'spe_enabled' === $name ) {
			wc_deprecated_function( static::class . '::$' . $name, '9.5.0', '$oc_enabled' );
			$this->spe_enabled = $value;
			return;
		}

		if ( method_exists( parent::class, '__set' ) ) {
			parent::__set( $name, $value );
			return;
		}

		// Preserve PHP's default behaviour for unknown properties so we don't
		// silently swallow typos elsewhere.
		$this->$name = $value;
	}

	/**
	 * Magic getter to add warnings for deprecated properties.
	 *
	 * @param string $name Property name.
	 * @return mixed
	 */
	public function __get( $name ) {
		if ( 'sepa_tokens_for_other_methods' === $name ) {
			wc_deprecated_function( static::class . '::$' . $name, '10.0.0', '$sepa_tokens_for_ideal and $sepa_tokens_for_bancontact' );
			return $this->sepa_tokens_for_other_methods;
		}
		if ( 'spe_enabled' === $name ) {
			wc_deprecated_function( static::class . '::$' . $name, '9.5.0', '$oc_enabled' );
			return $this->spe_enabled;
		}

		if ( method_exists( parent::class, '__get' ) ) {
			return parent::__get( $name );
		}

		// PHP would emit a notice and return null here for an undefined
		// property; mirror that explicitly to keep behaviour predictable.
		trigger_error( esc_html( 'Undefined property: ' . static::class . '::$' . $name ), E_USER_NOTICE ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
		return null;
	}
}
