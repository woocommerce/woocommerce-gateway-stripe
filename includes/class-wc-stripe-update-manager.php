<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WC_Stripe_Update_Manager class.
 *
 * @since 10.8.0
 */
class WC_Stripe_Update_Manager {

	/**
	 * Singleton instance of the update manager.
	 *
	 * @var self|null
	 */
	private static $instance = null;

	/**
	 * Get the singleton instance of the update manager.
	 *
	 * @return self
	 */
	public static function get_instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor to prevent direct instantiation.
	 */
	private function __construct() {}

	/**
	 * Run update checks when a new version of the plugin is being installed.
	 * This can include updates, downgrades, and fresh installs.
	 *
	 * @param string $previous_version The previous version of the plugin.
	 * @return void
	 * @since 10.8.0
	 */
	public static function run_update_checks( $previous_version ): void {
		$update_manager = self::get_instance();
		$update_manager->run_update_functions( $previous_version );

		/**
		 * Action triggered when the plugin is updated.
		 */
		do_action( 'woocommerce_stripe_updated' );
	}

	/**
	 * Run the update functions.
	 *
	 * @param string $previous_version The previous version of the plugin.
	 * @return void
	 */
	protected function run_update_functions( $previous_version ): void {
		foreach ( $this->get_update_functions() as $check ) {
			call_user_func( $check, $previous_version );
		}
	}

	/**
	 * Get the update functions to run.
	 *
	 * @return callable[]
	 */
	protected function get_update_functions(): array {
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-admin-notices.php';

		$functions = [
			[ WC_Stripe_Admin_Notices::class, 'check_update_notices' ],
			[ new Allowed_Payment_Request_Button_Types_Update(), 'maybe_migrate' ],
			[ new Migrate_Payment_Request_Data_To_Express_Checkout_Data(), 'maybe_migrate' ],
			[ new WC_Stripe_Migrate_Link_Button_Locations(), 'maybe_migrate' ],
			[ new Sepa_Tokens_For_Other_Methods_Settings_Update(), 'maybe_migrate' ],
			[ new WC_Stripe_Express_Checkout_Add_Change_Payment_Method_Location_Update(), 'maybe_migrate' ],
			// These three Adaptive Pricing updates MUST stay in this order. The restore can turn Adaptive
			// Pricing on without a currency check, so it must happen before the currency guard update.
			// The default-on update has to come last so its banner matches the final setting.
			[ new WC_Stripe_Restore_Adaptive_Pricing_After_Amount_Mismatch_Update(), 'maybe_migrate' ],
			[ new WC_Stripe_Resolve_Adaptive_Pricing_Currency_Guards(), 'maybe_migrate' ],
			[ new WC_Stripe_OCS_AP_Default_On_Update(), 'maybe_migrate' ],
			[ new WC_Stripe_Express_Checkout_Password_Cleanup(), 'maybe_migrate' ],
			[ new WC_Stripe_Failed_Refund_Email_Additional_Content_Update(), 'maybe_migrate' ],
			[ new WC_Stripe_Remove_Duplicate_Webhook_Keys(), 'maybe_migrate' ],
		];

		return $functions;
	}
}
