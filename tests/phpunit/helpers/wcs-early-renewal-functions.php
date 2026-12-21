<?php
/**
 * WooCommerce Subscriptions early renewal and formatting function mocks.
 *
 * These helpers should ONLY be used for unit tests.
 */

if ( ! function_exists( 'wcs_update_dates_after_early_renewal' ) ) {
	/**
	 * Mock for wcs_update_dates_after_early_renewal().
	 *
	 * The real function calls methods on the subscription unconditionally, so the parameter
	 * is typed here to fail in the same way when no subscription is supplied.
	 *
	 * @param WC_Subscription $subscription  The subscription to update.
	 * @param WC_Order        $early_renewal The early renewal order.
	 * @return void
	 */
	function wcs_update_dates_after_early_renewal( WC_Subscription $subscription, $early_renewal ) {
		do_action( 'wc_stripe_test_early_renewal_dates_updated', $subscription, $early_renewal );
	}
}

if ( ! function_exists( 'wcs_get_early_renewal_url' ) ) {
	/**
	 * Mock for wcs_get_early_renewal_url().
	 *
	 * @param int|WC_Subscription $subscription The subscription, or its ID.
	 * @return string
	 */
	function wcs_get_early_renewal_url( $subscription ) {
		$subscription_id = $subscription instanceof WC_Subscription ? $subscription->get_id() : absint( $subscription );

		return add_query_arg( 'subscription_renewal_early', $subscription_id, home_url( '/my-account/' ) );
	}
}

if ( ! function_exists( 'wcs_get_human_time_diff' ) ) {
	/**
	 * Mock for wcs_get_human_time_diff().
	 *
	 * @param int $timestamp_gmt The timestamp to compare with the current time.
	 * @return string
	 */
	function wcs_get_human_time_diff( $timestamp_gmt ) {
		return 'in ' . human_time_diff( time(), $timestamp_gmt );
	}
}
