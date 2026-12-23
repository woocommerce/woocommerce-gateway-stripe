<?php

defined( 'ABSPATH' ) || exit;

/**
 * Ensures that Adaptive Pricing is disabled for merchants who will be able to use it after the currency guards are removed.
 *
 * @since x.x.x
 */
class WC_Stripe_Resolve_Adaptive_Pricing_Currency_Guards {
	private const MIGRATION_OPTION = 'wc_stripe_resolved_adaptive_pricing_currency_guards';

	/**
	 * Runs the migration if it hasn't been run yet. Expected to be called from
	 * {@see WC_Stripe_Update_Manager} during upgrades.
	 *
	 * @since x.x.x
	 *
	 * @return void
	 */
	public function maybe_migrate(): void {
		if ( 'yes' === get_option( self::MIGRATION_OPTION ) ) {
			return;
		}

		// Currency checks don't apply in test mode.
		if ( WC_Stripe_Mode::is_test() ) {
			return;
		}

		if ( $this->should_disable_adaptive_pricing() ) {
			$wc_stripe       = WC_Stripe::get_instance();
			$stripe_settings = $wc_stripe->get_settings();

			$stripe_settings['adaptive_pricing'] = 'no';
			$wc_stripe->update_settings( $stripe_settings );

			WC_Stripe_Logger::error( 'Adaptive Pricing has been disabled as the plugin no longer applies a currency check that kept it inactive in previous versions.' );
		}

		update_option( self::MIGRATION_OPTION, 'yes' );
	}

	/**
	 * Helper method to work out whether we need to disable Adaptive Pricing
	 * as part of the migration.
	 *
	 * @since x.x.x
	 *
	 * @return bool
	 */
	private function should_disable_adaptive_pricing(): bool {
		$wc_stripe       = WC_Stripe::get_instance();
		$stripe_settings = $wc_stripe->get_settings();

		// If AP is not enabled, no migration is needed.
		if ( 'yes' !== ( $stripe_settings['adaptive_pricing'] ?? 'no' ) ) {
			return false;
		}

		$ap_unavailable_reason = WC_Stripe_Helper::get_adaptive_pricing_account_unavailable_reason();
		if ( null !== $ap_unavailable_reason ) {
			return false;
		}

		$stripe_account = $wc_stripe->account;

		// If the store currency is not a settlement currency, we should disable AP to match the
		// behaviour from previous versions where the currency guard was in place.
		$stripe_settlement_currencies = $stripe_account->get_supported_store_currencies();
		$stripe_settlement_currencies = array_map( 'strtolower', $stripe_settlement_currencies );
		$store_currency_lower         = strtolower( get_woocommerce_currency() );

		return ! in_array( $store_currency_lower, $stripe_settlement_currencies, true );
	}
}
