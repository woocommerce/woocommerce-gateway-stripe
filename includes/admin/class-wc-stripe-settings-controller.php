<?php

use Automattic\WooCommerce\Admin\Features\OnboardingTasks\TaskLists;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Controls whether we're on the settings page and enqueues the JS code.
 *
 * @since 5.4.1
 */
class WC_Stripe_Settings_Controller {
	/**
	 * Script and style handle for the rebuilt settings UI.
	 *
	 * @var string
	 */
	protected const NEW_SETTINGS_UI_HANDLE = 'wc-stripe-settings';

	/**
	 * Admin body class that switches the screen to the full-page layout of the rebuilt settings UI.
	 *
	 * @var string
	 */
	protected const FULL_PAGE_BODY_CLASS = 'wc-stripe-settings-full-page';

	/**
	 * The Stripe account instance.
	 *
	 * @var WC_Stripe_Account
	 */
	private $account;

	/**
	 * The Stripe gateway instance.
	 *
	 * @var WC_Stripe_Payment_Gateway|null
	 */
	private $gateway;

	/**
	 * Constructor
	 *
	 * @param WC_Stripe_Account $account Stripe account
	 * @param WC_Stripe_Payment_Gateway|null $gateway Stripe gateway
	 */
	public function __construct( WC_Stripe_Account $account, ?WC_Stripe_Payment_Gateway $gateway = null ) {
		$this->account = $account;
		$this->gateway = $gateway;

		add_action( 'admin_enqueue_scripts', [ $this, 'admin_scripts' ] );
		add_action( 'wc_stripe_gateway_admin_options_wrapper', [ $this, 'admin_options' ] );
		add_action( 'woocommerce_page_wc-settings', [ $this, 'render_full_page_settings_ui' ], 20 );
		add_filter( 'admin_body_class', [ $this, 'add_full_page_body_class' ] );
		// After WooCommerce's own callback, which connects every core settings screen it sees as unconnected.
		add_filter( 'woocommerce_navigation_is_connected_page', [ $this, 'maybe_disconnect_full_page_settings_ui' ], 20 );
		add_action( 'woocommerce_order_item_add_action_buttons', [ $this, 'hide_refund_button_for_uncaptured_orders' ] );

		// Priority 5 so we can manipulate the registered gateways before they are shown.
		add_action( 'woocommerce_admin_field_payment_gateways', [ $this, 'hide_gateways_on_settings_page' ], 5 );

		// Add AJAX handler for OAuth URL generation
		add_action( 'wp_ajax_wc_stripe_get_oauth_url', [ $this, 'ajax_get_oauth_url' ] );
	}

	/**
	 * Fetches the Stripe gateway instance.
	 */
	private function get_gateway() {
		if ( ! $this->gateway ) {
			$this->gateway = WC_Stripe::get_instance()->get_main_stripe_gateway();
		}

		return $this->gateway;
	}

	/**
	* This replaces the refund button with a disabled 'Refunding unavailable' button in the same place for orders that have been authorized but not captured.
	*
	* A help tooltip explains that refunds are not available for orders which have not been captured yet.
	*
	* @param WC_Order $order The order that is being viewed.
	*/
	public function hide_refund_button_for_uncaptured_orders( $order ) {
		try {
			$intent = $this->get_gateway()->get_intent_from_order( $order );

			if ( $intent && WC_Stripe_Intent_Status::REQUIRES_CAPTURE === $intent->status ) {
				$no_refunds_button  = __( 'Refunding unavailable', 'woocommerce-gateway-stripe' );
				$no_refunds_tooltip = __( 'Refunding via Stripe is unavailable because funds have not been captured for this order. Process order to take payment, or cancel to remove the pre-authorization.', 'woocommerce-gateway-stripe' );
				echo '<style>.button.refund-items { display: none; }</style>';
				echo '<span class="button button-disabled">' . esc_html( $no_refunds_button ) . wp_kses_post( wc_help_tip( $no_refunds_tooltip ) ) . '</span>';
			}
		} catch ( Exception $e ) {
			WC_Stripe_Logger::error( 'Error getting intent from order: ' . $order->get_id(), [ 'error_message' => $e->getMessage() ] );
		}
	}

	/**
	 * Prints the admin options for the gateway.
	 * Remove this action once we're fully migrated to UPE and move the wrapper in the `admin_options` method of the UPE gateway.
	 *
	 * @param WC_Stripe_Payment_Gateway $gateway the Stripe gateway.
	 */
	public function admin_options( WC_Stripe_Payment_Gateway $gateway ) {
		global $hide_save_button;

		$hide_save_button = true;
		$return_url       = admin_url( 'admin.php?page=wc-settings&tab=checkout' );
		$header           = $gateway->get_method_title();
		$return_text      = __( 'Return to payments', 'woocommerce-gateway-stripe' );

		// The full-page UI is rendered outside WooCommerce's settings form, by render_full_page_settings_ui().
		if ( $this->should_render_full_page_settings_ui() ) {
			return;
		}

		WC_Stripe_Helper::render_admin_header( $header, $return_text, $return_url );
		echo $this->has_account_keys() ? '<div id="wc-stripe-account-settings-container"></div>' : '<div id="wc-stripe-new-account-container"></div>';
	}

	/**
	 * Renders the rebuilt settings UI as a full-page screen.
	 *
	 * WooCommerce's settings output still runs, so the hooks it fires keep firing on this screen, but the
	 * container is printed as a direct child of `#wpbody-content` rather than inside the settings form,
	 * and the stylesheet hides everything else in that area. This mirrors how WordPress core lays out
	 * its own full-page admin screens while keeping the existing `section=stripe` URL that onboarding,
	 * OAuth returns and other links point at.
	 */
	public function render_full_page_settings_ui(): void {
		if ( ! $this->should_render_full_page_settings_ui() ) {
			return;
		}

		printf(
			'<div id="wc-stripe-account-settings-container" data-payments-url="%s"></div>',
			esc_url( admin_url( 'admin.php?page=wc-settings&tab=checkout' ) )
		);
	}

	/**
	 * Adds the body class that the full-page layout styles are scoped to.
	 *
	 * @param mixed $classes Space-separated admin body classes.
	 * @return mixed
	 */
	public function add_full_page_body_class( $classes ) {
		if ( ! is_string( $classes ) || ! $this->should_render_full_page_settings_ui() ) {
			return $classes;
		}

		return $classes . ' ' . self::FULL_PAGE_BODY_CLASS;
	}

	/**
	 * Stops WooCommerce from framing the full-page UI with its own admin header.
	 *
	 * @param mixed $is_connected_page Whether WooCommerce treats the current screen as one of its pages.
	 * @return mixed
	 */
	public function maybe_disconnect_full_page_settings_ui( $is_connected_page ) {
		return $this->should_render_full_page_settings_ui() ? false : $is_connected_page;
	}

	/**
	 * Whether the current screen shows the rebuilt settings UI as a full page.
	 *
	 * Stores without keys still get the legacy connect screen inside WooCommerce's settings.
	 *
	 * @return bool
	 */
	private function should_render_full_page_settings_ui(): bool {
		return $this->should_load_new_settings_ui() && $this->has_account_keys();
	}

	/**
	 * Whether live or test API keys are saved.
	 *
	 * @return bool
	 */
	private function has_account_keys(): bool {
		$settings = WC_Stripe_Helper::get_stripe_settings();

		return ( ! empty( $settings['publishable_key'] ) && ! empty( $settings['secret_key'] ) )
			|| ( ! empty( $settings['test_publishable_key'] ) && ! empty( $settings['test_secret_key'] ) );
	}

	/**
	 * Whether the rebuilt settings UI should load on the current screen.
	 *
	 * Only the main Stripe section has a rebuilt UI; the legacy per-method sections keep the old bundle.
	 *
	 * @return bool
	 */
	private function should_load_new_settings_ui(): bool {
		return WC_Stripe_Feature_Flags::is_new_settings_ui_enabled()
			&& WC_Stripe_Helper::should_enqueue_in_current_tab_section( 'checkout', 'stripe' )
			// Without a built bundle the page would render empty, so keep the legacy UI.
			&& file_exists( WC_STRIPE_PLUGIN_PATH . '/build/stripe-settings.asset.php' );
	}

	/**
	 * Registers the rebuilt settings UI assets when the feature flag is on.
	 *
	 * The legacy `woocommerce_stripe_admin` handle is still registered by the caller because
	 * third-party code may depend on it, even when it isn't enqueued.
	 *
	 * @return string|null The handle to enqueue, or null to keep the legacy UI.
	 */
	private function maybe_register_new_settings_ui_assets(): ?string {
		if ( ! $this->should_load_new_settings_ui() ) {
			return null;
		}

		$asset = require WC_STRIPE_PLUGIN_PATH . '/build/stripe-settings.asset.php';
		$deps  = isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ? $asset['dependencies'] : [];
		$ver   = isset( $asset['version'] ) && is_string( $asset['version'] ) ? $asset['version'] : WC_STRIPE_VERSION;

		wp_register_script(
			self::NEW_SETTINGS_UI_HANDLE,
			plugins_url( 'build/stripe-settings.js', WC_STRIPE_MAIN_FILE ),
			$deps,
			$ver,
			true
		);
		wp_register_style(
			self::NEW_SETTINGS_UI_HANDLE,
			plugins_url( 'build/stripe-settings.css', WC_STRIPE_MAIN_FILE ),
			[ 'wp-components' ],
			$ver
		);

		return self::NEW_SETTINGS_UI_HANDLE;
	}

	/**
	 * Determines if the payments task is completed in WooCommerce onboarding flow.
	 *
	 * @return bool True if the payments task is completed, false otherwise.
	 */
	private function is_payments_onboarding_task_completed(): bool {
		$task_list = TaskLists::get_list( 'setup' );
		if ( empty( $task_list ) ) {
			return false;
		}

		$payments_task = $task_list->get_task( 'payments' );
		if ( empty( $payments_task ) ) {
			return false;
		}

		return $payments_task->is_complete();
	}

	/**
	 * AJAX handler to generate OAuth URL on-demand
	 */
	public function ajax_get_oauth_url() {
		if ( ! check_ajax_referer( 'wc_stripe_get_oauth_url', 'nonce', false ) ) {
			wp_send_json_error( [ 'message' => __( 'Your session has expired. Please reload the page and try again.', 'woocommerce-gateway-stripe' ) ] );
			return;
		}

		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_send_json_error( [ 'message' => __( 'You do not have permission to do this.', 'woocommerce-gateway-stripe' ) ] );
			return;
		}

		$mode = isset( $_POST['mode'] ) ? sanitize_text_field( wp_unslash( $_POST['mode'] ) ) : 'test';
		if ( ! in_array( $mode, [ 'live', 'test' ], true ) ) {
			$mode = 'test';
		}

		$oauth_url = woocommerce_gateway_stripe()->connect->get_oauth_url( '', $mode );

		if ( is_wp_error( $oauth_url ) ) {
			$connect_server_error_codes = [
				'wcc_server_error',
				'wcc_server_error_content_type',
				'wcc_server_empty_response',
				'wcc_server_error_response',
			];
			$message                    = in_array( $oauth_url->get_error_code(), $connect_server_error_codes, true )
				? __( 'An issue occurred generating a connection to Stripe. Please try again.', 'woocommerce-gateway-stripe' )
				: $oauth_url->get_error_message();

			wp_send_json_error( [ 'message' => $message ] );
			return;
		}

		wp_send_json_success( [ 'oauth_url' => $oauth_url ] );
	}

	/**
	 * Load admin scripts.
	 */
	public function admin_scripts( $hook_suffix ) {
		if ( 'woocommerce_page_wc-settings' !== $hook_suffix ) {
			return;
		}

		// TODO: refactor this to a regex approach, we will need to touch `should_enqueue_in_current_tab_section` to support it
		if ( ! ( WC_Stripe_Helper::should_enqueue_in_current_tab_section( 'checkout', 'stripe' )
			|| WC_Stripe_Helper::should_enqueue_in_current_tab_section( 'checkout', 'stripe_sepa' )
			|| WC_Stripe_Helper::should_enqueue_in_current_tab_section( 'checkout', 'stripe_ideal' )
			|| WC_Stripe_Helper::should_enqueue_in_current_tab_section( 'checkout', 'stripe_bancontact' )
			|| WC_Stripe_Helper::should_enqueue_in_current_tab_section( 'checkout', 'stripe_eps' )
			|| WC_Stripe_Helper::should_enqueue_in_current_tab_section( 'checkout', 'stripe_sofort' )
			|| WC_Stripe_Helper::should_enqueue_in_current_tab_section( 'checkout', 'stripe_p24' )
			|| WC_Stripe_Helper::should_enqueue_in_current_tab_section( 'checkout', 'stripe_alipay' )
			|| WC_Stripe_Helper::should_enqueue_in_current_tab_section( 'checkout', 'stripe_multibanco' )
			|| WC_Stripe_Helper::should_enqueue_in_current_tab_section( 'checkout', 'stripe_oxxo' )
			|| WC_Stripe_Helper::should_enqueue_in_current_tab_section( 'checkout', 'stripe_boleto' ) ) ) {
			return;
		}

		// Webpack generates an assets file containing a dependencies array for our built JS file.
		$script_asset_path = WC_STRIPE_PLUGIN_PATH . '/build/upe-settings.asset.php';
		$script_asset      = file_exists( $script_asset_path )
			? require $script_asset_path
			: [
				'dependencies' => [],
				'version'      => WC_STRIPE_VERSION,
			];

		wp_register_script(
			'woocommerce_stripe_admin',
			plugins_url( 'build/upe-settings.js', WC_STRIPE_MAIN_FILE ),
			$script_asset['dependencies'],
			$script_asset['version'],
			true
		);
		wp_register_style(
			'woocommerce_stripe_admin',
			plugins_url( 'build/upe-settings.css', WC_STRIPE_MAIN_FILE ),
			[ 'wc-components' ],
			$script_asset['version']
		);

		$script_handle = $this->maybe_register_new_settings_ui_assets() ?? 'woocommerce_stripe_admin';

		$message = sprintf(
		/* translators: 1) Html strong opening tag 2) Html strong closing tag */
			esc_html__( '%1$sWarning:%2$s your site\'s time does not match the time on your browser and may be incorrect. Some payment methods depend on webhook verification and verifying webhooks with a signing secret depends on your site\'s time being correct, so please check your site\'s time before setting a webhook secret. You may need to contact your site\'s hosting provider to correct the site\'s time.', 'woocommerce-gateway-stripe' ),
			'<strong>',
			'</strong>'
		);

		$enabled_payment_methods    = $this->get_gateway()->get_upe_enabled_payment_method_ids();
		$show_bnpl_promotion_banner = get_option( 'wc_stripe_show_bnpl_promotion_banner', 'yes' ) === 'yes'
			// Show the BNPL promotional banner only if no BNPL payment methods are enabled.
			&& ! array_intersect( WC_Stripe_Payment_Methods::BNPL_PAYMENT_METHODS, $enabled_payment_methods );

		$is_oc_enabled = $this->get_gateway()->is_oc_enabled();

		$show_oc_promotion_banner = get_option( 'wc_stripe_show_oc_promotion_banner', 'yes' ) === 'yes'
			// Show the OC promotional banner only if OC is disabled
			&& ! $is_oc_enabled;

		$show_stripe_tax_banner = get_option( 'wc_stripe_show_stripe_tax_banner', 'yes' ) === 'yes'
			// Show the Stripe Tax banner only if OC is enabled
			&& $is_oc_enabled;

		$is_ap_enabled    = 'yes' === $this->get_gateway()->get_option( 'adaptive_pricing' );
		$is_india_account = 'IN' === $this->account->get_account_country();

		$show_ocs_ap_banner = $is_oc_enabled
			&& $is_ap_enabled
			&& ! $is_india_account
			&& 'yes' === get_option( 'wc_stripe_show_ocs_ap_banner', 'no' );

		$show_ap_only_banner = $is_oc_enabled
			&& $is_ap_enabled
			&& ! $is_india_account
			&& 'yes' === get_option( 'wc_stripe_show_ap_only_banner', 'no' );

		$show_ocs_only_banner = $is_oc_enabled
			&& ! $is_ap_enabled
			&& 'yes' === get_option( 'wc_stripe_show_ocs_only_banner', 'no' );

		$adaptive_pricing_unavailable_reason = WC_Stripe_Helper::get_adaptive_pricing_account_unavailable_reason();
		if ( null === $adaptive_pricing_unavailable_reason && ! WC_Stripe_Helper::is_checkout_sessions_available() ) {
			$adaptive_pricing_unavailable_reason = 'disabled';
		}
		$is_checkout_sessions_available = null === $adaptive_pricing_unavailable_reason;

		$params = [
			'time'                                   => time(),
			'i18n_out_of_sync'                       => $message,
			'is_upe_checkout_enabled'                => true,
			'show_customization_notice'              => get_option( 'wc_stripe_show_customization_notice', 'yes' ) === 'yes' ? true : false,
			'show_optimized_checkout_notice'         => get_option( 'wc_stripe_show_optimized_checkout_notice', 'yes' ) === 'yes' ? true : false,
			'show_bnpl_promotional_banner'           => $show_bnpl_promotion_banner,
			'show_oc_promotional_banner'             => $show_oc_promotion_banner,
			'show_stripe_tax_banner'                 => $show_stripe_tax_banner,
			'is_test_mode'                           => $this->get_gateway()->is_in_test_mode(),
			'plugin_version'                         => WC_STRIPE_VERSION,
			'account_country'                        => $this->account->get_account_country(),
			'are_apms_deprecated'                    => false,
			'is_oc_available'                        => WC_Stripe_Feature_Flags::is_oc_available(),
			'is_oc_offered'                          => WC_Stripe_Feature_Flags::is_oc_offered(),
			'is_oc_enabled'                          => $is_oc_enabled,
			'is_cs_available'                        => $is_checkout_sessions_available,
			'adaptive_pricing_unavailable_reason'    => $adaptive_pricing_unavailable_reason,
			'oc_layout'                              => $this->get_gateway()->get_validated_option( 'optimized_checkout_layout' ),
			'oauth_nonce'                            => wp_create_nonce( 'wc_stripe_get_oauth_url' ),
			'is_sepa_tokens_for_ideal_enabled'       => 'yes' === $this->gateway->get_option( 'sepa_tokens_for_ideal', 'no' ),
			'is_sepa_tokens_for_bancontact_enabled'  => 'yes' === $this->gateway->get_option( 'sepa_tokens_for_bancontact', 'no' ),
			'has_affirm_gateway_plugin'              => WC_Stripe_Helper::has_gateway_plugin_active( WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_AFFIRM ),
			'has_klarna_gateway_plugin'              => WC_Stripe_Helper::has_gateway_plugin_active( WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_KLARNA ),
			'has_other_bnpl_plugins'                 => WC_Stripe_Helper::has_other_bnpl_plugins_active(),
			'available_store_currencies'             => WC_Stripe_Helper::get_available_store_currencies(),
			'is_payments_onboarding_task_completed'  => $this->is_payments_onboarding_task_completed(),
			'taxes_based_on_billing'                 => wc_tax_enabled() && 'billing' === get_option( 'woocommerce_tax_based_on' ),
			'is_card_method_enabled'                 => in_array( WC_Stripe_Payment_Methods::CARD, $enabled_payment_methods, true ),
			'is_agentic_commerce_enabled'            => WC_Stripe_Feature_Flags::is_agentic_commerce_enabled(),
			'is_agentic_commerce_merchant_enabled'   => WC_Stripe_Agentic_Commerce_Integration::is_merchant_enabled(),
			'agentic_commerce_import_sets_url'       => $this->get_gateway()->is_in_test_mode()
				? 'https://dashboard.stripe.com/test/data-management/import-sets'
				: 'https://dashboard.stripe.com/data-management/import-sets',
			'agentic_commerce_logs_url'              => $this->get_agentic_commerce_logs_url(),
			'agentic_commerce_excluded_products_url' => class_exists( 'WC_Stripe_Agentic_Commerce_Product_List_Table' )
				? WC_Stripe_Agentic_Commerce_Product_List_Table::get_excluded_products_url()
				: '',
			'show_stripe_first_method_notice'        => WC_Stripe_Helper::should_show_stripe_first_method_notice(),
		];
		$params = array_merge( $params, WC_Stripe_Helper::get_exit_survey_params( $this->account ) );
		wp_localize_script(
			$script_handle,
			'wc_stripe_settings_params',
			$params
		);
		wp_set_script_translations(
			$script_handle,
			'woocommerce-gateway-stripe'
		);

		wp_enqueue_script( $script_handle );
		wp_enqueue_style( $script_handle );
	}

	/**
	 * Build a URL to the WooCommerce logs page pre-filtered to the Stripe log source.
	 *
	 * The `source` query argument is supported by WooCommerce's logs screen for
	 * both the database and file log handlers, so merchants land directly on the
	 * Stripe log entries rather than the unfiltered log index.
	 *
	 * @since 10.7.0
	 * @return string
	 */
	private function get_agentic_commerce_logs_url(): string {
		return admin_url(
			'admin.php?page=wc-status&tab=logs&source=' . rawurlencode( WC_Stripe_Logger::WC_LOG_FILENAME )
		);
	}

	/**
	 * Removes all Stripe alternative payment methods (eg Bancontact, giropay) on the WooCommerce Settings page.
	 *
	 * Note: This function is hooked onto `woocommerce_admin_field_payment_gateways` which is the hook used
	 * to display the payment gateways on the WooCommerce Settings page.
	 */
	public static function hide_gateways_on_settings_page() {
		// Prevent hiding gateways in the new payments settings experience (React-based UI).
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) && \Automattic\WooCommerce\Utilities\FeaturesUtil::feature_is_enabled( 'reactify-classic-payments-settings' ) ) {
			return;
		}

		$gateways_to_hide = [
			// Hide all UPE payment methods.
			WC_Stripe_UPE_Payment_Method::class,
		];

		foreach ( WC()->payment_gateways->payment_gateways as $index => $payment_gateway ) {
			foreach ( $gateways_to_hide as $gateway_to_hide ) {
				if ( $payment_gateway instanceof $gateway_to_hide ) {
					unset( WC()->payment_gateways->payment_gateways[ $index ] );
					break; // Break the inner loop as we've already found a match and removed the gateway
				}
			}
		}
	}
}
