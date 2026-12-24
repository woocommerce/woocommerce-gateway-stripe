<?php

defined( 'ABSPATH' ) || exit;

/**
 * Ensures that Adaptive Pricing is disabled for merchants who would have it unexpectedly
 * enabled as a result of us removing a currency guard.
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

		if ( $this->should_disable_adaptive_pricing() ) {
			$disabled = $this->disable_adaptive_pricing_setting( 3 );
			if ( ! $disabled ) {
				WC_Stripe_Logger::error( 'Failed to disable Adaptive Pricing after 3 attempts. It may be enabled unexpectedly due to a currency check not being applied.' );
			} else {
				WC_Stripe_Logger::error( 'Adaptive Pricing has been disabled as the plugin no longer applies a currency check that kept it inactive in previous versions.' );
			}
		}

		update_option( self::MIGRATION_OPTION, 'yes' );
	}

	/**
	 * Helper method to work out whether the Adaptive Pricing setting is enabled.
	 *
	 * @since x.x.x
	 *
	 * @return bool True if the Adaptive Pricing setting is enabled, false otherwise.
	 */
	private function is_adaptive_pricing_setting_enabled(): bool {
		$stripe_settings = WC_Stripe::get_instance()->get_settings();

		return 'yes' === ( $stripe_settings['adaptive_pricing'] ?? 'no' );
	}

	/**
	 * Attempts to disable the Adaptive Pricing setting up to 3 times.
	 *
	 * @since x.x.x
	 *
	 * @param int $attempts The number of attempts to disable the Adaptive Pricing setting.
	 * @return bool True if the Adaptive Pricing setting was disabled, false otherwise.
	 */
	private function disable_adaptive_pricing_setting( int $attempts ): bool {
		for ( $i = 1; $i <= $attempts; $i++ ) {
			$wc_stripe       = WC_Stripe::get_instance();
			$stripe_settings = $wc_stripe->get_settings();

			$stripe_settings['adaptive_pricing'] = 'no';
			$wc_stripe->update_settings( $stripe_settings );

			if ( ! $this->is_adaptive_pricing_setting_enabled() ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Helper method to work out whether we need to disable Adaptive Pricing
	 * as part of the migration.
	 *
	 * @since x.x.x
	 *
	 * @return bool True if we should disable Adaptive Pricing, false otherwise.
	 */
	private function should_disable_adaptive_pricing(): bool {
		if ( ! $this->is_adaptive_pricing_setting_enabled() || WC_Stripe_Mode::is_test() ) {
			return false;
		}

		$wc_stripe_account = WC_Stripe::get_instance()->account;

		// If we don't have any account data, we should disable Adaptive Pricing to ensure it is not
		// unexpectedly re-enabled when we have account data available.
		if ( [] === $wc_stripe_account->get_cached_account_data() ) {
			return true;
		}

		// If the store currency is not a settlement currency, we should disable AP to match the
		// behaviour from previous versions where the currency guard was in place.
		// Other reasons Adaptive Pricing may be unavailable, such as disabled webhooks, are deliberately ignored:
		// they can be temporary, and Adaptive Pricing would become active once they are resolved.
		$stripe_settlement_currencies = $wc_stripe_account->get_supported_store_currencies();
		$stripe_settlement_currencies = array_map( 'strtolower', $stripe_settlement_currencies );
		$store_currency_lower         = strtolower( get_woocommerce_currency() );

		return ! in_array( $store_currency_lower, $stripe_settlement_currencies, true );
	}
}
