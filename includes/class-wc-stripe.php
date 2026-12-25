<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WC_Stripe class.
 */
class WC_Stripe {

	/**
	 * The option name that stores the main Stripe gateway settings array.
	 *
	 * @since 10.9.0
	 */
	public const SETTINGS_OPTION_NAME = 'woocommerce_stripe_settings';

	/**
	 * The gateway form fields that hold credentials. Their values must only reach the client masked.
	 */
	private const SECRET_FORM_FIELDS = [ 'secret_key', 'test_secret_key', 'webhook_secret', 'test_webhook_secret' ];

	/**
	 * Get the Stripe settings option. Always returns an array.
	 *
	 * @since 10.9.0
	 *
	 * @return array
	 */
	public function get_settings(): array {
		$settings = get_option( self::SETTINGS_OPTION_NAME, [] );

		return is_array( $settings ) ? $settings : [];
	}

	/**
	 * Persists the main Stripe settings.
	 *
	 * @since 10.9.0
	 *
	 * @param array $settings The settings to persist.
	 * @return bool Whether the option was actually written (matches `update_option`).
	 */
	public function update_settings( array $settings ): bool {
		$updated = update_option( self::SETTINGS_OPTION_NAME, $settings );
		// A later gateway save must not put the pre-sync settings back into the option.
		if ( $this->stripe_gateway ) {
			$this->stripe_gateway->init_settings();
		}
		return $updated;
	}

	/**
	 * The *Singleton* instance of this class
	 *
	 * @var WC_Stripe
	 */
	private static $instance;

	/**
	 * Returns the *Singleton* instance of this class.
	 *
	 * @return WC_Stripe The *Singleton* instance.
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Stripe Connect API
	 *
	 * @var WC_Stripe_Connect_API
	 */
	private $api;

	/**
	 * Stripe Connect
	 *
	 * @var WC_Stripe_Connect
	 */
	public $connect;

	/**
	 * Stripe Payment Request configurations. Holds a WC_Stripe_Payment_Request_Compat no-op shim.
	 *
	 * @var WC_Stripe_Payment_Request_Compat
	 *
	 * @deprecated 10.4.0 Use express_checkout_configuration instead. This will be removed in a future release.
	 */
	public $payment_request_configuration;

	/**
	 * Stripe Express Checkout configurations.
	 *
	 * @var WC_Stripe_Express_Checkout_Element
	 */
	public $express_checkout_configuration;

	/**
	 * Stripe Account.
	 *
	 * @var WC_Stripe_Account
	 */
	public $account;

	/**
	 * Webhook settings.
	 *
	 * @since 11.3.0
	 *
	 * @var WC_Stripe_Webhook_Settings
	 */
	public $webhook_settings;

	/**
	 * The main Stripe gateway instance. Use get_main_stripe_gateway() to access it.
	 *
	 * @var null|WC_Stripe_Payment_Gateway
	 */
	protected $stripe_gateway = null;

	/**
	 * The order reconciliation service, set by init() on the main instance.
	 *
	 * @since x.x.x
	 *
	 * @var WC_Stripe_Order_Reconciliation|null
	 */
	private $order_reconciliation = null;

	/**
	 * Request-scoped checkout state. Use {@see get_checkout_state()} to access it.
	 *
	 * @since 11.3.0
	 *
	 * @var WC_Stripe_Checkout_State|null
	 */
	private ?WC_Stripe_Checkout_State $checkout_state = null;

	/**
	 * Private clone method to prevent cloning of the instance of the
	 * *Singleton* instance.
	 *
	 * @return void
	 */
	public function __clone() {}

	/**
	 * Private unserialize method to prevent unserializing of the *Singleton*
	 * instance.
	 *
	 * @return void
	 */
	public function __wakeup() {}

	/**
	 * Protected constructor to prevent creating a new instance of the
	 * *Singleton* via the `new` operator from outside of this class.
	 */
	public function __construct() {
		if ( ! self::$instance ) {
			self::$instance = $this;

			add_action( 'admin_init', [ $this, 'install' ] );
			add_action( 'admin_init', [ $this, 'maybe_redirect_to_stripe_settings' ], 15 );
		}

		$this->init();

		if ( self::$instance === $this ) {
			add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		}
	}

	/**
	 * Init the plugin after plugins_loaded so environment variables are set.
	 *
	 * @since 1.0.0
	 * @version 5.0.0
	 */
	public function init() {

		if ( is_admin() && self::$instance === $this ) {
			require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-privacy.php';
			new WC_Stripe_Privacy();
		}

		if ( file_exists( WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-feature-flags.php' ) ) {
			require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-feature-flags.php';
		}

		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-logger.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-helper.php';
		include_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-order-helper.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-database-cache.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-checkout-session-context.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-payment-method-configurations.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-database-cache-prefetch.php';
		include_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-api.php';
		include_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-mode.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/compat/class-wc-stripe-subscriptions-helper.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/compat/trait-wc-stripe-subscriptions-utilities.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/compat/trait-wc-stripe-subscriptions.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/compat/trait-wc-stripe-pre-orders.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/compat/class-wc-stripe-subscriptions-legacy-sepa-token-update.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/abstracts/abstract-wc-stripe-payment-gateway.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/abstracts/abstract-wc-stripe-payment-gateway-voucher.php';
		if ( self::$instance === $this ) {
			( new WC_Stripe_Remote_Config_Scheduler() )->init_hooks();
		}

		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-webhook-state.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-webhook-handler.php';

		$webhook_handler = null;
		if ( self::$instance === $this ) {
			$webhook_handler = new WC_Stripe_Webhook_Handler();
			$webhook_handler->register_hooks();
			WC_Stripe_Event_Post_Store::get_instance()->init();
			( new WC_Stripe_Event_Reconciler() )->init();
		}

		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-apple-pay-registration.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-status.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-gateway.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-gateway-stripe.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-cc.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-ach.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-alipay.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-bacs-debit.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-becs-debit.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-blik.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-giropay.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-ideal.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-klarna.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-affirm.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-afterpay-clearpay.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-bancontact.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-boleto.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-oxxo.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-eps.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-sepa.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-p24.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-sofort.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-multibanco.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-link.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-cash-app-pay.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-wechat-pay.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-acss.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-amazon-pay.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-upe-payment-method-oc.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-express-checkout-element.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-express-checkout-helper.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-methods/class-wc-stripe-express-checkout-ajax-handler.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/connect/class-wc-stripe-connect.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/connect/class-wc-stripe-connect-api.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-order-handler.php';

		if ( self::$instance === $this && $webhook_handler instanceof WC_Stripe_Webhook_Handler ) {
			$order_handler = new WC_Stripe_Order_Handler();
			$order_handler->register_hooks();

			$order_reconciliation = new WC_Stripe_Order_Reconciliation( $order_handler, $webhook_handler );
			$order_reconciliation->register_hooks();
			$this->order_reconciliation = $order_reconciliation;

			if ( is_admin() && WC_Stripe_Feature_Flags::is_order_reconciliation_enabled() ) {
				( new WC_Stripe_Order_Reconciliation_Admin( $order_reconciliation ) )->register_hooks();
			}
		}

		require_once WC_STRIPE_PLUGIN_PATH . '/includes/payment-tokens/class-wc-stripe-payment-tokens.php';
		if ( self::$instance === $this ) {
			( new WC_Stripe_Payment_Tokens() )->register_hooks();
			( new WC_Stripe_REST_Gateway_Settings_Protection() )->register_hooks();
		}

		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-customer.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-intent-controller.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-inbox-notes.php';
		if ( self::$instance === $this ) {
			new WC_Stripe_Inbox_Notes();
		}

		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-account.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/class-wc-stripe-webhook-settings.php';

		$this->api              = new WC_Stripe_Connect_API();
		$this->connect          = new WC_Stripe_Connect( $this->api );
		$this->account          = new WC_Stripe_Account( $this->connect, 'WC_Stripe_API' );
		$this->webhook_settings = new WC_Stripe_Webhook_Settings( 'WC_Stripe_API' );

		// Guarded unlike the assignment above: the property must exist on every
		// instance, but only the first may register the connection hooks.
		if ( self::$instance === $this ) {
			$this->connect->register_hooks();
		}

		// No-op shim so third parties that register the removed WC_Stripe_Payment_Request methods as
		// hook callbacks via this property don't fatal on a null callback. See the compat class.
		$this->payment_request_configuration = new WC_Stripe_Payment_Request_Compat();

		if ( self::$instance === $this ) {
			// Initialize Express Checkout after translations are loaded
			add_action( 'init', [ $this, 'init_express_checkout' ], 11 );
		}

		if ( self::$instance === $this ) {
			$intent_controller = new WC_Stripe_Intent_Controller();
			$intent_controller->init_hooks();

			$checkout_sessions_ajax_handler = new WC_Stripe_Checkout_Sessions_Ajax_Handler();
			$checkout_sessions_ajax_handler->init_hooks();

			$checkout_session_lifecycle = new WC_Stripe_Checkout_Session_Lifecycle();
			$checkout_session_lifecycle->init_classic_hooks();
			WC_Stripe_Checkout_Session_Context::init_hooks();
		}

		if ( is_admin() ) {
			require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-admin-notices.php';
			if ( self::$instance === $this ) {
				new WC_Stripe_Admin_Notices();
			}

			require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-settings-controller.php';

			$area = isset( $_GET['area'] ) ? sanitize_key( wp_unslash( $_GET['area'] ) ) : '';
			if ( in_array( $area, [ 'express_checkout', 'payment_requests', 'apple_pay', 'google_pay' ], true ) ) {
				require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-express-checkout-controller.php';
				if ( self::$instance === $this ) {
					new WC_Stripe_Express_Checkout_Controller();
				}
			} elseif ( 'amazon_pay' === $area ) {
				require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-amazon-pay-controller.php';
				if ( self::$instance === $this ) {
					new WC_Stripe_Amazon_Pay_Controller();
				}
			} elseif ( 'link' === $area ) {
				require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-link-controller.php';
				if ( self::$instance === $this ) {
					new WC_Stripe_Link_Controller();
				}
			} elseif ( self::$instance === $this ) {
				new WC_Stripe_Settings_Controller( $this->account );
			}

			require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-payment-gateways-controller.php';
			if ( self::$instance === $this ) {
				new WC_Stripe_Payment_Gateways_Controller( $this->account );
			}

			if ( self::$instance === $this ) {
				new WC_Stripe_Plugins_Page_Controller( $this->account );
			}

			require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-command-palette-controller.php';
			if ( self::$instance === $this ) {
				new WC_Stripe_Command_Palette_Controller();
			}

			if ( WC_Stripe_Subscriptions_Helper::is_subscriptions_enabled() ) {
				require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-subscription-detached-bulk-action.php';

				if ( self::$instance === $this ) {
					new WC_Stripe_Subscription_Detached_Bulk_Action();
				}
			}
		}

		if ( self::$instance === $this ) {
			add_filter( 'woocommerce_payment_gateways', [ $this, 'add_gateways' ] );
			add_filter( 'pre_update_option_' . self::SETTINGS_OPTION_NAME, [ $this, 'gateway_settings_update' ], 10, 2 );
			add_filter( 'woocommerce_rest_prepare_payment_gateway', [ $this, 'mask_secrets_in_payment_gateway_response' ], 10, 2 );
			add_filter( 'rest_request_before_callbacks', [ $this, 'restrict_settings_option_rest_access' ], 10, 3 );
			add_filter( 'plugin_action_links_' . plugin_basename( WC_STRIPE_MAIN_FILE ), [ $this, 'plugin_action_links' ] );
			add_filter( 'plugin_row_meta', [ $this, 'plugin_row_meta' ], 10, 2 );
			add_action( 'update_option_woocommerce_gateway_order', [ $this, 'set_stripe_gateways_in_list' ] );
			add_action( 'update_option_' . self::SETTINGS_OPTION_NAME, [ $this, 'maybe_mark_adaptive_pricing_migration_complete' ], 10, 2 );
		}

		// Update the email field position.
		if ( ! is_admin() && self::$instance === $this ) {
			add_filter( 'woocommerce_billing_fields', [ $this, 'checkout_update_email_field_priority' ], 50 );
		}

		// Modify emails emails.
		if ( self::$instance === $this ) {
			add_filter( 'woocommerce_email_classes', [ $this, 'add_emails' ], 20 );
		}

		if ( version_compare( WC_VERSION, '3.4', '<' ) && self::$instance === $this ) {
			add_filter( 'woocommerce_get_sections_checkout', [ $this, 'filter_gateway_order_admin' ] );
		}

		if ( self::$instance === $this ) {
			new WC_Stripe_UPE_Compatibility_Controller();
		}

		if ( self::$instance === $this ) {
			// Initialize the class for updating subscriptions' Legacy SEPA payment methods.
			add_action( 'init', [ $this, 'initialize_subscriptions_updater' ] );
			add_action( 'init', [ $this, 'load_plugin_textdomain' ] );

			// Initialize the class for handling the status page.
			add_action( 'init', [ $this, 'initialize_status_page' ], 15 );
			add_action( 'wp', [ $this, 'register_product_price_placeholder' ] );

			add_action( 'init', [ $this, 'initialize_apple_pay_registration' ] );

			// Initialize Agentic Commerce integration.
			add_action( 'woocommerce_init', [ $this, 'initialize_agentic_commerce' ] );

			// Check for payment methods that should be toggled, e.g. unreleased,
			// BNPLs when official plugins are active,
			// cards when the Optimized Checkout is enabled, etc.
			add_action( 'wc_payment_gateways_initialized', [ $this, 'maybe_toggle_payment_methods' ] );

			// Reconfigure webhooks when Adaptive Pricing is enabled in the settings.
			add_action( 'update_option_' . self::SETTINGS_OPTION_NAME, [ $this, 'maybe_reconfigure_webhooks_after_adaptive_pricing_enabled' ], 10, 2 );

			add_action( WC_Stripe_Database_Cache::ASYNC_CLEANUP_ACTION, [ WC_Stripe_Database_Cache::class, 'delete_all_stale_entries_async' ], 10, 2 );
			add_action( WC_Stripe_Express_Checkout_Password_Cleanup::BATCH_HOOK, [ new WC_Stripe_Express_Checkout_Password_Cleanup(), 'process_batch' ] );
			add_action( 'action_scheduler_ensure_recurring_actions', [ WC_Stripe_Database_Cache::class, 'maybe_schedule_daily_async_cleanup' ], 10, 0 );
			add_action( WC_Stripe_Option_Lock::CLEANUP_ACTION, [ WC_Stripe_Option_Lock::class, 'cleanup_stale_locks' ], 10, 0 );
			add_action( 'action_scheduler_ensure_recurring_actions', [ WC_Stripe_Option_Lock::class, 'maybe_schedule_daily_cleanup' ], 10, 0 );

			// Handle the async cache prefetch action.
			add_action( WC_Stripe_Database_Cache_Prefetch::ASYNC_PREFETCH_ACTION, [ WC_Stripe_Database_Cache_Prefetch::get_instance(), 'handle_prefetch_action' ], 10, 1 );

			// Register Stripe abilities with the WordPress Abilities API.
			WC_Stripe_Abilities_Registrar::init();
		}
	}

	/**
	 * Classic templates and block templates render the main product price through different hooks.
	 *
	 * @since x.x.x
	 */
	public function register_product_price_placeholder(): void {
		if ( ! is_product() ) {
			return;
		}

		$product_id  = get_queried_object_id();
		$placeholder = '<div class="wc-stripe-bnpl-messaging" style="margin: 0; padding: 0; height: auto; min-height: 0;"></div>';

		add_action(
			'woocommerce_after_template_part',
			static function ( $template_name ) use ( $product_id, $placeholder ) {
				global $product;
				if ( 'single-product/price.php' === $template_name && $product instanceof WC_Product && $product_id === $product->get_id() ) {
					echo $placeholder; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static markup.
				}
			}
		);

		add_filter(
			'render_block_woocommerce/product-price',
			static function ( $content, $parsed_block, $block ) use ( $product_id, $placeholder ) {
				if ( '' === $content || (int) ( $block->context['postId'] ?? 0 ) !== $product_id || isset( $block->context['queryId'] ) ) {
					return $content;
				}

				return $content . $placeholder;
			},
			10,
			3
		);
	}

	/**
	 * Initialize the class for handling the Apple Pay registration.
	 */
	public function initialize_apple_pay_registration() {
		( new WC_Stripe_Apple_Pay_Registration() )->register_hooks();
	}

	/**
	 * Initialize Express Checkout after translations are loaded.
	 */
	public function init_express_checkout() {
		// Express checkout configurations.
		$express_checkout_helper              = new WC_Stripe_Express_Checkout_Helper();
		$express_checkout_ajax_handler        = new WC_Stripe_Express_Checkout_Ajax_Handler( $express_checkout_helper );
		$this->express_checkout_configuration = new WC_Stripe_Express_Checkout_Element( $express_checkout_ajax_handler, $express_checkout_helper );
		$this->express_checkout_configuration->init();
	}

	/**
	 * Updates the plugin version in db
	 *
	 * @since 3.1.0
	 * @version 4.0.0
	 */
	public function update_plugin_version() {
		delete_option( 'wc_stripe_version' );
		update_option( 'wc_stripe_version', WC_STRIPE_VERSION );
	}

	/**
	 * Handles upgrade routines.
	 *
	 * @since 3.1.0
	 * @version 3.1.0
	 */
	public function install() {
		if ( ! is_plugin_active( plugin_basename( WC_STRIPE_MAIN_FILE ) ) ) {
			return;
		}

		if ( defined( 'IFRAME_REQUEST' ) ) {
			return;
		}

		$previous_version = get_option( 'wc_stripe_version' );

		if ( WC_STRIPE_VERSION === $previous_version ) {
			return;
		}

		WC_Stripe_Update_Manager::run_update_checks( $previous_version );

		if ( ! defined( 'WC_STRIPE_INSTALLING' ) ) {
			define( 'WC_STRIPE_INSTALLING', true );
		}

		$is_new_install = false === $previous_version;

		if ( $is_new_install ) {
			update_option( 'wc_stripe_amazon_pay_default_on', 'yes' );
			update_option( 'wc_stripe_optimized_checkout_default_on', 'yes' );
		}

		// Seed the "What's new" note baseline here: this upgrade routine is the
		// reliable place to detect the bump for auto-updaters.
		WC_Stripe_Whats_New_Note::record_install_version( $previous_version );

		add_woocommerce_inbox_variant();
		$this->update_plugin_version();

		$this->maybe_autoconfigure_webhooks();

		// TODO: Remove this when we're reasonably sure most merchants have had their
		// settings updated like this. ~80% of merchants is a good threshold.
		// - @reykjalin
		$this->update_prb_location_settings();

		// Migrate to the new checkout experience.
		$this->migrate_to_new_checkout_experience();

		// Check for subscriptions using legacy SEPA tokens on upgrade.
		// Handled by WC_Stripe_Subscriptions_Legacy_SEPA_Token_Update.
		delete_option( 'woocommerce_stripe_subscriptions_legacy_sepa_tokens_updated' );

		// TODO: Remove this call when all the merchants have moved to the new checkout experience.
		// We are calling this function here to make sure that the Stripe methods are added to the `woocommerce_gateway_order` option.
		WC_Stripe_Helper::add_stripe_methods_in_woocommerce_gateway_order();

		// Try to schedule the daily async cleanup of the Stripe database cache.
		WC_Stripe_Database_Cache::maybe_schedule_daily_async_cleanup();

		( new WC_Stripe_Event_Reconciler() )->maybe_schedule_reconciliation();

		// Remove lock rows left behind by requests that died while holding a lock.
		WC_Stripe_Option_Lock::maybe_schedule_daily_cleanup();

		// If we have previously disabled settings synchronization, remove the flag after the upgrade,
		// just to make sure we are still ineligible for settings synchronization.
		$stripe_settings = $this->get_settings();
		if ( isset( $stripe_settings['pmc_enabled'] ) && 'no' === $stripe_settings['pmc_enabled'] ) {
			unset( $stripe_settings['pmc_enabled'] );
			$stripe_settings['skip_pmc_express_checkout_defaults'] = 'yes';
			$this->update_settings( $stripe_settings );
			WC_Stripe_Logger::error( 'Settings synchronization eligibility will be re-checked after upgrade' );
		}

		if ( ! $is_new_install ) {
			$this->record_plugin_updated_tracks_event( $previous_version );
		}
	}

	/**
	 * Records a Tracks event for a change of the installed plugin version, including downgrades.
	 *
	 * @since 11.3.0
	 *
	 * @param mixed $previous_version The previously stored `wc_stripe_version` option value.
	 * @return void
	 */
	private function record_plugin_updated_tracks_event( $previous_version ): void {
		// NB: we already check if tracking is enabled in record_direct_event_without_shopper_details(),
		// but this early check avoids the account_id lookup when not necessary.
		if ( ! WC_Stripe_Tracks::is_tracking_enabled() ) {
			return;
		}

		$event_props = [
			'previous_version' => is_string( $previous_version ) ? $previous_version : '',
		];

		$account_data = $this->account->get_cached_account_data();
		if ( is_string( $account_data['id'] ?? null ) ) {
			$event_props['account_id'] = $account_data['id'];
		}

		// install() runs on admin_init, which also fires for logged-out admin-ajax.php requests, so the
		// first request after an update can be a shopper's. In this case, we don't want to record
		// any details associated with the shopper.
		WC_Stripe_Tracks::record_direct_event_without_shopper_details(
			'wcstripe_plugin_updated',
			WC_Stripe_Tracks::add_default_event_properties( $event_props )
		);
	}

	/**
	 * Sets the Stripe gateways in the 'woocommerce_gateway_order' option which contains the list of all the gateways.
	 * This function is called when the 'woocommerce_gateway_order' option is updated.
	 * Adding the Stripe gateway to the option is needed to display them in the checkout page.
	 *
	 * @param array $ordering The current ordering of the gateways.
	 * @return void
	 */
	public function set_stripe_gateways_in_list( $ordering ) {
		// Prevent unnecessary recursion, 'add_stripe_methods_in_woocommerce_gateway_order' saves the same option that triggers this callback.
		remove_action( 'update_option_woocommerce_gateway_order', [ $this, 'set_stripe_gateways_in_list' ] );

		WC_Stripe_Helper::add_stripe_methods_in_woocommerce_gateway_order();

		add_action( 'update_option_woocommerce_gateway_order', [ $this, 'set_stripe_gateways_in_list' ] );
	}

	/**
	 * Redirects to the Stripe settings page upon plugin activation if the transient is set,
	 * and if not activating multiple plugins at once.
	 *
	 * @return void
	 */
	public function maybe_redirect_to_stripe_settings(): void {
		if ( get_transient( 'wc_stripe_redirect_to_settings' ) ) {
			delete_transient( 'wc_stripe_redirect_to_settings' );

			if ( isset( $_GET['activate'] ) ) {
				wp_safe_redirect( admin_url( 'admin.php?page=wc-settings&tab=checkout&section=stripe' ) );
				exit;
			}
		}
	}

	/**
	 * Migrates to the new checkout experience.
	 *
	 * @since 9.6.0
	 * @version 9.6.0
	 */
	public function migrate_to_new_checkout_experience() {
		$stripe_settings = $this->get_settings();
		// If the flag is not set or not set to yes (set to no/disabled), it means the site was using the legacy checkout experience.
		if ( empty( $stripe_settings[ WC_Stripe_Feature_Flags::UPE_CHECKOUT_FEATURE_ATTRIBUTE_NAME ] ) || 'yes' !== $stripe_settings[ WC_Stripe_Feature_Flags::UPE_CHECKOUT_FEATURE_ATTRIBUTE_NAME ] ) {
			$stripe_settings[ WC_Stripe_Feature_Flags::UPE_CHECKOUT_FEATURE_ATTRIBUTE_NAME ] = 'yes';
			$this->update_settings( $stripe_settings );

			WC_Stripe_Tracks::record_direct_event(
				'wcstripe_migrated_to_new_checkout_experience',
				WC_Stripe_Tracks::add_default_event_properties( [] )
			);
		}
	}

	/**
	 * Updates the PRB location settings based on deprecated filters.
	 *
	 * The filters were removed in favor of plugin settings. This function can, and should,
	 * be removed when we're reasonably sure most merchants have had their settings updated
	 * through this function. Maybe ~80% of merchants is a good threshold?
	 *
	 * @since 5.5.0
	 * @version 5.5.0
	 */
	public function update_prb_location_settings() {
		$stripe_settings = $this->get_settings();
		// An explicitly empty selection hides the buttons and must survive upgrades.
		if ( ! empty( $stripe_settings ) && ! array_key_exists( 'express_checkout_button_locations', $stripe_settings ) ) {
			// Use existing payment_request_button_locations if it exists.
			if ( array_key_exists( 'payment_request_button_locations', $stripe_settings ) ) {
				$stripe_settings['express_checkout_button_locations'] = $stripe_settings['payment_request_button_locations'];
				unset( $stripe_settings['payment_request_button_locations'] );
				$this->update_settings( $stripe_settings );
				return;
			}

			// Fall back to filter defaults only if no existing setting.
			global $post;

			/**
			 * Filters whether payment request buttons should be hidden on product pages.
			 *
			 * @param bool         $hide Whether to hide payment request buttons.
			 * @param WP_Post|null $post Current post object, if available.
			 */
			$should_show_on_product_page = ! apply_filters( 'wc_stripe_hide_payment_request_on_product_page', false, $post );
			/**
			 * Filters whether payment request buttons should be shown on the cart page.
			 *
			 * @param bool $show Whether to show payment request buttons.
			 */
			$should_show_on_cart_page = apply_filters( 'wc_stripe_show_payment_request_on_cart', true );
			/**
			 * Filters whether payment request buttons should be shown on the checkout page.
			 *
			 * @param bool         $show Whether to show payment request buttons.
			 * @param WP_Post|null $post Current post object, if available.
			 */
			$should_show_on_checkout_page = apply_filters( 'wc_stripe_show_payment_request_on_checkout', false, $post );

			$new_prb_locations = [];

			if ( $should_show_on_product_page ) {
				$new_prb_locations[] = 'product';
			}

			if ( $should_show_on_cart_page ) {
				$new_prb_locations[] = 'cart';
			}

			if ( $should_show_on_checkout_page ) {
				$new_prb_locations[] = 'checkout';
			}

			$stripe_settings['express_checkout_button_locations'] = $new_prb_locations;
			$this->update_settings( $stripe_settings );
		}
	}

	/**
	 * Add plugin action links.
	 *
	 * @since 1.0.0
	 * @version 4.0.0
	 */
	public function plugin_action_links( $links ) {
		$plugin_links = [
			'<a href="admin.php?page=wc-settings&tab=checkout&section=stripe">' . esc_html__( 'Settings', 'woocommerce-gateway-stripe' ) . '</a>',
		];
		return array_merge( $plugin_links, $links );
	}

	/**
	 * Add plugin action links.
	 *
	 * @since 4.3.4
	 * @param  array  $links Original list of plugin links.
	 * @param  string $file  Name of current file.
	 * @return array  $links Update list of plugin links.
	 */
	public function plugin_row_meta( $links, $file ) {
		if ( plugin_basename( WC_STRIPE_MAIN_FILE ) === $file ) {
			$row_meta = [
				'docs'    => '<a href="' . esc_url( 'https://woocommerce.com/document/stripe/' ) . '" title="' . esc_attr( __( 'View Documentation', 'woocommerce-gateway-stripe' ) ) . '">' . __( 'Docs', 'woocommerce-gateway-stripe' ) . '</a>',
				'support' => '<a href="' . esc_url( 'https://woocommerce.com/my-account/create-a-ticket?select=18627' ) . '" title="' . esc_attr( __( 'Open a support request at WooCommerce.com', 'woocommerce-gateway-stripe' ) ) . '">' . __( 'Support', 'woocommerce-gateway-stripe' ) . '</a>',
			];
			return array_merge( $links, $row_meta );
		}
		return (array) $links;
	}

	/**
	 * Add the gateways to WooCommerce.
	 *
	 * @since 1.0.0
	 * @version 5.6.0
	 */
	public function add_gateways( $methods ) {
		$main_gateway = $this->get_main_stripe_gateway();
		$methods[]    = $main_gateway;
		// Use the type of the gateway instance to determine whether OCS is enabled.
		$is_oc_enabled = $main_gateway instanceof WC_Stripe_OCS_Payment_Gateway;

		// The $main_gateway represents the card gateway so we don't want to include it in the list of UPE gateways.
		$upe_payment_methods = $main_gateway->payment_methods;
		unset( $upe_payment_methods['card'] );

		$methods = array_merge( $methods, $upe_payment_methods );

		// When editing a post that hosts the Cart or Checkout block in the editor,
		// 1. Filter out Link and Amazon Pay, as they are only available as express checkout methods,
		// and including them in the list results in warnings about block support
		// when viewing the Express Checkout block in the editor for the cart and checkout pages.
		// 2. Filter out Optimized Checkout payment methods, as they are only available as one payment element under the Stripe payment method block,
		// and including them in the list results in warnings about block support
		// when viewing the Optimized Checkout block in the editor for the cart and checkout pages.
		// 3. Filter out UPE payment methods that are not enabled at checkout, as they are not available in the checkout block
		// and including them in the list results in warnings about block support
		// when viewing the payment methods block in the editor for the cart and checkout pages.
		if ( is_admin() && $this->is_editing_cart_or_checkout_block() ) {
			$methods = array_filter(
				$methods,
				function ( $method ) use ( $is_oc_enabled ) {
					if ( $method instanceof WC_Stripe_UPE_Payment_Method_Link || $method instanceof WC_Stripe_UPE_Payment_Method_Amazon_Pay ) {
						return false;
					}

					if ( $method instanceof WC_Stripe_UPE_Payment_Method ) {
						if ( $is_oc_enabled ) {
							return false;
						}

						if ( ! $method->is_enabled_at_checkout() ) {
							return false;
						}
					}

					return true;
				}
			);
		}

		return $methods;
	}

	/**
	 * Whether the request is editing a post that hosts the Cart or Checkout block.
	 *
	 * ECE and OCS render as inner blocks of those, so either parent's presence on the edited post is
	 * what {@see add_gateways()} keys on to suppress block-support warnings. The OC Blocks config
	 * builder keys on the same check so the gateway list and registered Blocks methods stay in lockstep.
	 *
	 * The post ID is read from the request rather than the global $post because this filter runs
	 * during the editor page load before $post is populated.
	 *
	 * @return bool
	 */
	public function is_editing_cart_or_checkout_block(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only check, no state change.
		$post_id = isset( $_GET['post'] ) ? absint( wp_unslash( $_GET['post'] ) ) : 0;

		if ( ! $post_id ) {
			return false;
		}

		$post = get_post( $post_id );

		return $post instanceof WP_Post
			&& ( has_block( 'woocommerce/checkout', $post ) || has_block( 'woocommerce/cart', $post ) );
	}

	/**
	 * Modifies the order of the gateways displayed in admin.
	 *
	 * @since 4.0.0
	 * @version 4.0.0
	 */
	public function filter_gateway_order_admin( $sections ) {
		unset( $sections['stripe'] );
		unset( $sections['stripe_bancontact'] );
		unset( $sections['stripe_sofort'] );
		unset( $sections['stripe_eps'] );
		unset( $sections['stripe_ideal'] );
		unset( $sections['stripe_p24'] );
		unset( $sections['stripe_alipay'] );
		unset( $sections['stripe_sepa'] );
		unset( $sections['stripe_multibanco'] );

		$sections['stripe']     = 'Stripe';
		$sections['stripe_upe'] = 'Stripe checkout experience';

		$sections['stripe_bancontact'] = __( 'Stripe Bancontact', 'woocommerce-gateway-stripe' );
		$sections['stripe_sofort']     = __( 'Stripe Sofort', 'woocommerce-gateway-stripe' );
		$sections['stripe_eps']        = __( 'Stripe EPS', 'woocommerce-gateway-stripe' );
		$sections['stripe_ideal']      = __( 'Stripe iDEAL', 'woocommerce-gateway-stripe' );
		$sections['stripe_p24']        = __( 'Stripe P24', 'woocommerce-gateway-stripe' );
		$sections['stripe_alipay']     = __( 'Stripe Alipay', 'woocommerce-gateway-stripe' );
		$sections['stripe_sepa']       = __( 'Stripe SEPA Direct Debit', 'woocommerce-gateway-stripe' );
		$sections['stripe_multibanco'] = __( 'Stripe Multibanco', 'woocommerce-gateway-stripe' );

		return $sections;
	}

	/**
	 * Provide default values for missing settings on initial gateway settings save.
	 *
	 * @since 4.5.4
	 * @version 4.5.4
	 *
	 * @param array      $settings New settings to save.
	 * @param array|bool $old_settings Existing settings, if any.
	 * @return array New value but with defaults initially filled in for missing settings.
	 */
	public function gateway_settings_update( $settings, $old_settings ) {
		if ( false === $old_settings ) {
			$gateway      = new WC_Stripe_UPE_Payment_Gateway();
			$fields       = $gateway->get_form_fields();
			$old_settings = array_merge( array_fill_keys( array_keys( $fields ), '' ), wp_list_pluck( $fields, 'default' ) );
			$settings     = array_merge( $old_settings, $settings );
		}

		// Clients only ever see the masked secrets, so a mask that comes back means "unchanged".
		foreach ( self::SECRET_FORM_FIELDS as $key ) {
			$old_value = $old_settings[ $key ] ?? '';
			if ( is_string( $old_value ) && '' !== $old_value && isset( $settings[ $key ] ) && WC_Stripe_Helper::mask_key_value( $old_value ) === $settings[ $key ] ) {
				$settings[ $key ] = $old_value;
			}
		}

		// Note that we need to run these checks before we call toggle_upe() below.
		$this->maybe_reset_stripe_in_memory_key( $settings, $old_settings );

		return $this->toggle_upe( $settings, $old_settings );
	}

	/**
	 * Masks the secret keys and webhook secrets in WooCommerce's `payment_gateways` REST responses,
	 * the same way the `wc_stripe/account_keys` route does.
	 *
	 * WooCommerce returns the stored value of every gateway form field, whatever its type.
	 *
	 * @param WP_REST_Response   $response The response object.
	 * @param WC_Payment_Gateway $gateway  The payment gateway the response describes.
	 * @return WP_REST_Response
	 */
	public function mask_secrets_in_payment_gateway_response( $response, $gateway ) {
		// A filter value is not guaranteed: an earlier callback may return a non-response, and
		// third-party code can pass an unexpected gateway. Only act on the shapes we rely on.
		if ( ! $response instanceof WP_REST_Response || ! $gateway instanceof WC_Payment_Gateway || WC_Stripe_UPE_Payment_Gateway::ID !== $gateway->id ) {
			return $response;
		}

		$data = $response->get_data();
		foreach ( self::SECRET_FORM_FIELDS as $key ) {
			$value = $data['settings'][ $key ]['value'] ?? '';
			if ( ! empty( $value ) ) {
				// A value that is not a string cannot be masked, so send nothing rather than send it as stored.
				$data['settings'][ $key ]['value'] = is_string( $value ) ? WC_Stripe_Helper::mask_key_value( $value ) : '';
			}
		}
		$response->set_data( $data );

		return $response;
	}

	/**
	 * Blocks reads and writes of the Stripe settings option through WooCommerce's deprecated `wc-admin/options` REST route.
	 *
	 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response The result to send to the client, if any.
	 * @param array                                            $handler  The route handler used for the request.
	 * @param WP_REST_Request                                  $request  The request.
	 * @return WP_REST_Response|WP_HTTP_Response|WP_Error|mixed
	 */
	public function restrict_settings_option_rest_access( $response, $handler, $request ) {
		// Check the handler instead of the route, which WordPress matches case-insensitively.
		$controller = is_array( $handler['callback'] ?? null ) ? $handler['callback'][0] : null;
		if ( ! $controller instanceof \Automattic\WooCommerce\Admin\API\Options ) {
			return $response;
		}

		// Reads name the options in the `options` parameter; writes send them as the keys of the JSON body.
		$options = is_string( $request['options'] ) ? explode( ',', $request['options'] ) : [];
		$body    = $request->get_json_params();
		if ( is_array( $body ) ) {
			$options = array_merge( $options, array_map( 'strval', array_keys( $body ) ) );
		}

		// get_option() and update_option() trim the name, and the options table compares names case-insensitively.
		$options = array_map( 'strtolower', array_map( 'trim', $options ) );
		if ( in_array( self::SETTINGS_OPTION_NAME, $options, true ) ) {
			return new WP_Error( 'woocommerce_rest_cannot_view', __( 'Sorry, you cannot view or change these options.', 'woocommerce-gateway-stripe' ), [ 'status' => rest_authorization_required_code() ] );
		}

		return $response;
	}


	/**
	 * When the Adaptive Pricing amount mismatch migration is incomplete and
	 * the merchant toggles the Adaptive Pricing setting, we need to mark the
	 * amount mismatch migration as complete.
	 *
	 * @param array|false $old_settings Previous settings; false if no previous settings existed.
	 * @param array       $settings     New settings that were saved.
	 * @return void
	 */
	public function maybe_mark_adaptive_pricing_migration_complete( $old_settings, $settings ): void {
		// Note that we tackle all in-memory checks first so we only check options when we are making relevant changes.
		if ( ! is_array( $old_settings ) || ! is_array( $settings ) || ! isset( $settings['adaptive_pricing'] ) ) {
			return;
		}

		$old_adaptive_pricing = $old_settings['adaptive_pricing'] ?? null;
		$new_adaptive_pricing = $settings['adaptive_pricing'] ?? null;

		if ( $old_adaptive_pricing === $new_adaptive_pricing ) {
			return;
		}

		if ( ! WC_Stripe_Restore_Adaptive_Pricing_After_Amount_Mismatch_Update::is_migration_needed() ) {
			return;
		}

		if ( WC_Stripe_Restore_Adaptive_Pricing_After_Amount_Mismatch_Update::delete_amount_mismatch_option() ) {
			WC_Stripe_Restore_Adaptive_Pricing_After_Amount_Mismatch_Update::mark_migration_complete();
		}
	}

	/**
	 * Runs after Stripe gateway settings option is updated. Reconfigures webhooks only when Adaptive Pricing becomes enabled.
	 * Adaptive Pricing and Optimized Checkout both must be enabled in the new value for webhooks to be reconfigured.
	 *
	 * @param array|false $old_value Previous option value.
	 * @param array       $value     New option value.
	 * @return void
	 */
	public function maybe_reconfigure_webhooks_after_adaptive_pricing_enabled( $old_value, $value ) {
		if ( ! $this->account ) {
			return;
		}

		if ( ! is_array( $value ) ) {
			return;
		}

		$is_oc_enabled = 'yes' === ( $value['optimized_checkout_element'] ?? '' );
		$is_ap_enabled = 'yes' === ( $value['adaptive_pricing'] ?? '' );

		// If Adaptive Pricing or Optimized Checkout is disabled in the new value, do nothing.
		if ( ! $is_ap_enabled || ! $is_oc_enabled ) {
			return;
		}

		$was_oc_enabled = is_array( $old_value ) && 'yes' === ( $old_value['optimized_checkout_element'] ?? '' );
		$was_ap_enabled = is_array( $old_value ) && 'yes' === ( $old_value['adaptive_pricing'] ?? '' );

		// If Adaptive Pricing and Optimized Checkout were both enabled before, do nothing.
		if ( $was_ap_enabled && $was_oc_enabled ) {
			return;
		}

		$this->maybe_autoconfigure_webhooks();
	}

	private function maybe_autoconfigure_webhooks(): void {
		foreach ( [ 'live', 'test' ] as $mode ) {
			try {
				$this->webhook_settings->maybe_autoconfigure_webhooks( $mode );
			} catch ( Exception $e ) {
				WC_Stripe_Logger::error( "Failed to check/reconfigure webhooks for {$mode} mode", [ 'error_message' => $e->getMessage() ] );
			}
		}
	}

	/**
	 * Helper function that ensures we clear the in-memory Stripe API key in {@see WC_Stripe_API}
	 * when we're making a change to our settings that impacts which secret key we should be using.
	 *
	 * @param array $settings     New settings that have just been saved.
	 * @param array $old_settings Old settings that were previously saved.
	 * @return void
	 */
	protected function maybe_reset_stripe_in_memory_key( $settings, $old_settings ) {
		// If we're making a change that impacts which secret key we should be using,
		// we need to clear the static key being used by WC_Stripe_API.
		// Note that this also needs to run before we call toggle_upe() below.
		$should_clear_stripe_api_key = false;

		$settings_to_check = [
			'testmode',
			'secret_key',
			'test_secret_key',
		];

		foreach ( $settings_to_check as $setting_to_check ) {
			if ( isset( $settings[ $setting_to_check ] ) && isset( $old_settings[ $setting_to_check ] ) && $settings[ $setting_to_check ] !== $old_settings[ $setting_to_check ] ) {
				$should_clear_stripe_api_key = true;
				break;
			}
		}

		if ( $should_clear_stripe_api_key ) {
			WC_Stripe_API::set_secret_key( '' );
		}
	}

	/**
	 * Enable or disable UPE.
	 *
	 * When enabling UPE: the saved payment method selection is kept, including an empty list.
	 * Card and Link are used only when the setting key is absent.
	 *
	 * When disabling UPE: For each currently enabled UPE method, the corresponding LPM is enabled.
	 *
	 * @param array      $settings New settings to save.
	 * @param array|bool $old_settings Existing settings, if any.
	 * @return array New value but with defaults initially filled in for missing settings.
	 */
	protected function toggle_upe( $settings, $old_settings ) {
		if ( false === $old_settings || ! isset( $old_settings[ WC_Stripe_Feature_Flags::UPE_CHECKOUT_FEATURE_ATTRIBUTE_NAME ] ) ) {
			$old_settings = [ WC_Stripe_Feature_Flags::UPE_CHECKOUT_FEATURE_ATTRIBUTE_NAME => 'no' ];
		}
		if ( ! isset( $settings[ WC_Stripe_Feature_Flags::UPE_CHECKOUT_FEATURE_ATTRIBUTE_NAME ] ) || $settings[ WC_Stripe_Feature_Flags::UPE_CHECKOUT_FEATURE_ATTRIBUTE_NAME ] === $old_settings[ WC_Stripe_Feature_Flags::UPE_CHECKOUT_FEATURE_ATTRIBUTE_NAME ] ) {
			return $settings;
		}

		if ( 'yes' === $settings[ WC_Stripe_Feature_Flags::UPE_CHECKOUT_FEATURE_ATTRIBUTE_NAME ] ) {
			return $this->enable_upe( $settings );
		}

		return $this->disable_upe( $settings );
	}

	protected function enable_upe( $settings ) {
		// Switching checkout engines must preserve saved selections, including an empty list.
		if ( ! array_key_exists( 'upe_checkout_experience_accepted_payments', $settings ) ) {
			$settings['upe_checkout_experience_accepted_payments'] = [ 'card', 'link' ];
		}

		return $settings;
	}

	protected function disable_upe( $settings ) {
		$upe_gateway            = new WC_Stripe_UPE_Payment_Gateway();
		$upe_enabled_method_ids = $upe_gateway->get_upe_enabled_payment_method_ids();
		// Disable main Stripe/card LPM if 'card' UPE method wasn't enabled.
		if ( ! in_array( 'card', $upe_enabled_method_ids, true ) ) {
			$settings['enabled'] = 'no';
		}
		// DISABLE ALL UPE METHODS
		if ( ! isset( $settings['upe_checkout_experience_accepted_payments'] ) ) {
			$settings['upe_checkout_experience_accepted_payments'] = [];
		}
		return $settings;
	}

	/**
	 * Adds the failed SCA auth email to WooCommerce.
	 *
	 * @param WC_Email[] $email_classes All existing emails.
	 * @return WC_Email[]
	 */
	public function add_emails( $email_classes ) {
		if ( ! class_exists( 'WC_Email', false ) ) {
			WC_Stripe_Logger::debug( 'WC_Email class not found, skipping email class addition' );
			return $email_classes;
		}

		require_once WC_STRIPE_PLUGIN_PATH . '/includes/compat/class-wc-stripe-email-failed-authentication-retry.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/compat/class-wc-stripe-email-failed-refund.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/compat/class-wc-stripe-email-admin-failed-refund.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/compat/class-wc-stripe-email-customer-failed-refund.php';

		// Add all emails, generated by the gateway.
		$email_classes['WC_Stripe_Email_Failed_Renewal_Authentication']  = new WC_Stripe_Email_Failed_Renewal_Authentication( $email_classes );
		$email_classes['WC_Stripe_Email_Failed_Preorder_Authentication'] = new WC_Stripe_Email_Failed_Preorder_Authentication( $email_classes );
		$email_classes['WC_Stripe_Email_Failed_Authentication_Retry']    = new WC_Stripe_Email_Failed_Authentication_Retry();
		$email_classes['WC_Stripe_Email_Admin_Failed_Refund']            = new WC_Stripe_Email_Admin_Failed_Refund();
		$email_classes['WC_Stripe_Email_Customer_Failed_Refund']         = new WC_Stripe_Email_Customer_Failed_Refund();

		return $email_classes;
	}

	/**
	 * Register REST API routes.
	 *
	 * New endpoints/controllers can be added here.
	 */
	public function register_routes() {
		/** API includes */
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-rest-base-controller.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/abstracts/abstract-wc-stripe-connect-rest-controller.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-rest-stripe-account-controller.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-rest-stripe-connection-tokens-controller.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-rest-stripe-locations-controller.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-rest-stripe-orders-controller.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-rest-stripe-tokens-controller.php';

		$connection_tokens_controller = new WC_REST_Stripe_Connection_Tokens_Controller( $this->get_main_stripe_gateway() );
		$locations_controller         = new WC_REST_Stripe_Locations_Controller();
		$orders_controller            = new WC_REST_Stripe_Orders_Controller( $this->get_main_stripe_gateway() );
		$stripe_tokens_controller     = new WC_REST_Stripe_Tokens_Controller();
		$stripe_account_controller    = new WC_REST_Stripe_Account_Controller( $this->get_main_stripe_gateway(), $this->account );

		$connection_tokens_controller->register_routes();
		$locations_controller->register_routes();
		$orders_controller->register_routes();
		$stripe_tokens_controller->register_routes();
		$stripe_account_controller->register_routes();

		require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-rest-stripe-settings-controller.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-rest-stripe-account-keys-controller.php';
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-rest-oc-setting-toggle-controller.php';

		$upe_flag_toggle_controller = new WC_Stripe_REST_UPE_Flag_Toggle_Controller();
		$upe_flag_toggle_controller->register_routes();

		$settings_controller = new WC_REST_Stripe_Settings_Controller( $this->get_main_stripe_gateway() );
		$settings_controller->register_routes();

		$stripe_account_keys_controller = new WC_REST_Stripe_Account_Keys_Controller( $this->account );
		$stripe_account_keys_controller->register_routes();

		$oc_setting_toggle_controller = new WC_Stripe_REST_OC_Setting_Toggle_Controller( $this->get_main_stripe_gateway() );
		$oc_setting_toggle_controller->register_routes();

		$exit_survey_controller = new WC_REST_Stripe_Exit_Survey_Controller();
		$exit_survey_controller->register_routes();

		if ( WC_Stripe_Feature_Flags::is_agentic_commerce_enabled() ) {
			$agentic_commerce_controller = new WC_REST_Stripe_Agentic_Commerce_Controller();
			$agentic_commerce_controller->register_routes();
		}
	}

	/**
	 * Returns the order reconciliation service, or null before init() created it.
	 *
	 * @since x.x.x
	 * @return WC_Stripe_Order_Reconciliation|null
	 */
	public function get_order_reconciliation(): ?WC_Stripe_Order_Reconciliation {
		return $this->order_reconciliation;
	}

	/**
	 * Returns the main Stripe payment gateway class instance.
	 *
	 * Returns a {@see WC_Stripe_OCS_Payment_Gateway} when Optimized Checkout is enabled,
	 * otherwise the classic {@see WC_Stripe_UPE_Payment_Gateway}.
	 *
	 * @return WC_Stripe_UPE_Payment_Gateway
	 */
	public function get_main_stripe_gateway() {
		if ( ! $this->stripe_gateway ) {
			$this->stripe_gateway = $this->is_optimized_checkout_enabled()
				? new WC_Stripe_OCS_Payment_Gateway()
				: new WC_Stripe_UPE_Payment_Gateway();
		}

		return $this->stripe_gateway;
	}

	/**
	 * Returns the checkout state for the current request.
	 *
	 * @since 11.3.0
	 *
	 * @return WC_Stripe_Checkout_State
	 */
	public function get_checkout_state(): WC_Stripe_Checkout_State {
		if ( null === $this->checkout_state ) {
			$this->checkout_state = new WC_Stripe_Checkout_State();
		}

		return $this->checkout_state;
	}

	/**
	 * Whether the Optimized Checkout feature is enabled for this store.
	 *
	 * Checks the feature flag and the `optimized_checkout_element` gateway setting without
	 * requiring a gateway instance to already exist — used by {@see self::get_main_stripe_gateway()}
	 * to pick which gateway class to instantiate.
	 *
	 * @return bool
	 */
	protected function is_optimized_checkout_enabled(): bool {
		// is_oc_offered() (not is_oc_available()) so a remote disable of Optimized
		// Checkout reverts stores to the classic UPE gateway.
		if ( ! WC_Stripe_Feature_Flags::is_oc_offered() ) {
			return false;
		}
		$settings = WC_Stripe_Helper::get_stripe_settings();
		return isset( $settings['optimized_checkout_element'] ) && 'yes' === $settings['optimized_checkout_element'];
	}

	/**
	 * Move the email field to the top of the Checkout page.
	 *
	 * @param array $fields WooCommerce checkout fields.
	 *
	 * @return array WooCommerce checkout fields.
	 */
	public function checkout_update_email_field_priority( $fields ) {
		$gateway = $this->get_main_stripe_gateway();
		if ( isset( $fields['billing_email'] ) && WC_Stripe_UPE_Payment_Method_Link::is_link_enabled( $gateway ) ) {
			// Update the field priority.
			$fields['billing_email']['priority'] = 1;

			// Add extra `stripe-gateway-checkout-email-field` class.
			$fields['billing_email']['class'][] = 'stripe-gateway-checkout-email-field';
		}

		return $fields;
	}

	/**
	 * Initializes updating subscriptions.
	 */
	public function initialize_subscriptions_updater() {
		// The updater depends on WCS_Background_Repairer. Bail out if class does not exist.
		if ( ! class_exists( 'WCS_Background_Repairer' ) ) {
			return;
		}
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/migrations/class-wc-stripe-subscriptions-repairer-legacy-sepa-tokens.php';

		$logger  = wc_get_logger();
		$updater = new WC_Stripe_Subscriptions_Repairer_Legacy_SEPA_Tokens( $logger );

		$updater->init();
		$updater->maybe_update();
	}

	public function load_plugin_textdomain() {
		load_plugin_textdomain( 'woocommerce-gateway-stripe', false, WC_STRIPE_PLUGIN_PATH . '/languages' );
	}

	/**
	 * Initializes the status page.
	 *
	 * @return void
	 */
	public function initialize_status_page() {
		if ( ! is_admin() ) {
			return;
		}

		$wcstripe_status = new WC_Stripe_Status( self::get_main_stripe_gateway(), $this->account );
		$wcstripe_status->init_hooks();
	}

	/**
	 * Initialize Agentic Commerce product feed integration.
	 *
	 * Registers the integration with WooCommerce product feed system and
	 * sets up Action Scheduler for automated sync.
	 *
	 * @since 10.5.0
	 * @return void
	 */
	public function initialize_agentic_commerce() {
		// Check if required WooCommerce interfaces exist before loading our integration class
		// (which implements IntegrationInterface at the class level and will fatal if it's missing).
		if ( ! interface_exists( \Automattic\WooCommerce\Internal\ProductFeed\Integrations\IntegrationInterface::class ) ) {
			return;
		}

		// Check if required classes exist.
		if ( ! class_exists( 'WC_Stripe_Agentic_Commerce_Integration' ) ) {
			return;
		}

		// Check if feature is enabled.
		if ( ! WC_Stripe_Feature_Flags::is_agentic_commerce_enabled() ) {
			return;
		}

		// Create integration instance.
		$integration = new WC_Stripe_Agentic_Commerce_Integration();

		try {
			$product_feed = wc_get_container()->get( \Automattic\WooCommerce\Internal\ProductFeed\ProductFeed::class );
			$product_feed->register_integration( $integration );
		} catch ( \Exception $e ) {
			WC_Stripe_Logger::error(
				'Agentic Commerce: Failed to register integration with WooCommerce product feed',
				[ 'error' => $e->getMessage() ]
			);
			return;
		}

		// Register hooks for scheduled actions.
		$integration->register_hooks();

		// Schedule recurring sync if not already scheduled.
		if ( 'yes' !== get_option( WC_Stripe_Agentic_Commerce_Integration::SCHEDULED_OPTION ) ) {
			$integration->activate();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			WP_CLI::add_command( 'stripe agentic-commerce', 'WC_Stripe_Agentic_Commerce_CLI' );
		}

		// Per-product exclude toggle. The exclusion storage registers the feed
		// filter in every context; the meta box is the admin-only editor UI on top
		// of it.
		if ( class_exists( 'WC_Stripe_Agentic_Commerce_Product_Exclusion' ) ) {
			( new WC_Stripe_Agentic_Commerce_Product_Exclusion() )->init();
		}
		if ( class_exists( 'WC_Stripe_Agentic_Commerce_Product_Meta_Box' ) ) {
			( new WC_Stripe_Agentic_Commerce_Product_Meta_Box() )->init();
		}
		if ( class_exists( 'WC_Stripe_Agentic_Commerce_Product_List_Table' ) ) {
			( new WC_Stripe_Agentic_Commerce_Product_List_Table() )->init();
		}

		// Converges Stripe's catalog when a product crosses the sync-eligibility
		// boundary. Not admin-gated like the meta box: the properties it watches
		// are editable from Quick Edit, REST, and CLI too.
		if ( class_exists( 'WC_Stripe_Agentic_Commerce_Product_Visibility' ) ) {
			( new WC_Stripe_Agentic_Commerce_Product_Visibility() )->init();
		}

		/**
		 * Fires after Agentic Commerce integration is initialized.
		 *
		 * @since 10.5.0
		 * @param WC_Stripe_Agentic_Commerce_Integration $integration The integration instance.
		 */
		do_action( 'wc_stripe_agentic_commerce_initialized', $integration );
	}

	/**
	 * Toggle payment methods that should be enabled/disabled, e.g. unreleased,
	 * BNPLs when other official plugins are active, etc.
	 *
	 * @param WC_Payment_Gateways $gateways The WooCommerce Payment Gateways instance.
	 *
	 * @return void
	 */
	public function maybe_toggle_payment_methods( WC_Payment_Gateways $gateways ) {
		$gateway = $this->get_main_stripe_gateway();
		if ( ! is_a( $gateway, 'WC_Stripe_UPE_Payment_Gateway' ) ) {
			return;
		}

		$payment_method_ids_to_disable = [];
		$enabled_payment_methods       = $gateway->get_upe_enabled_payment_method_ids();

		// Check for BNPLs that should be deactivated.
		$payment_method_ids_to_disable = array_merge(
			$payment_method_ids_to_disable,
			$this->maybe_deactivate_bnpls( $gateways->payment_gateways, $enabled_payment_methods )
		);

		if ( [] === $payment_method_ids_to_disable ) {
			return;
		}

		$result = $gateway->update_enabled_payment_methods(
			array_diff( $enabled_payment_methods, $payment_method_ids_to_disable )
		);
		if ( is_wp_error( $result ) ) {
			WC_Stripe_Logger::error(
				'Failed to disable Stripe payment methods that should only be offered via other active plugins',
				[ 'error' => $result->get_error_message() ]
			);
		}
	}

	/**
	 * Deactivate Affirm or Klarna payment methods if other official plugins are active.
	 *
	 * @param array $available_payment_gateways The available payment gateways.
	 * @param array $enabled_payment_methods The enabled payment methods.
	 * @return array The payment method IDs to disable.
	 */
	private function maybe_deactivate_bnpls( $available_payment_gateways, $enabled_payment_methods ) {
		$has_affirm_plugin_active = WC_Stripe_Helper::has_gateway_plugin_active(
			WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_AFFIRM,
			$available_payment_gateways
		);
		$has_klarna_plugin_active = WC_Stripe_Helper::has_gateway_plugin_active(
			WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_KLARNA,
			$available_payment_gateways
		);

		if ( ! $has_affirm_plugin_active && ! $has_klarna_plugin_active ) {
			return [];
		}

		$payment_method_ids_to_disable = [];
		if ( $has_affirm_plugin_active && in_array( WC_Stripe_Payment_Methods::AFFIRM, $enabled_payment_methods, true ) ) {
			$payment_method_ids_to_disable[] = WC_Stripe_Payment_Methods::AFFIRM;
		}
		if ( $has_klarna_plugin_active && in_array( WC_Stripe_Payment_Methods::KLARNA, $enabled_payment_methods, true ) ) {
			$payment_method_ids_to_disable[] = WC_Stripe_Payment_Methods::KLARNA;
		}

		return $payment_method_ids_to_disable;
	}
}
