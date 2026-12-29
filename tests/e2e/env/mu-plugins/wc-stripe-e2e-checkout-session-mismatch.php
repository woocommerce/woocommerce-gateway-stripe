<?php
/**
 * Plugin Name: WC Stripe E2E Checkout Session Mismatch
 * Description: Gives an opted-in test shopper a stale Checkout Session amount.
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'woocommerce_rest_checkout_process_payment_with_context',
	function ( $context ) {
		if ( ! isset( $_COOKIE['wc_stripe_e2e_stale_checkout_session'] ) || ! WC_Stripe_Mode::is_test() || WC_Stripe_Checkout_Session_Context::was_amount_mismatch_detected() ) {
			return;
		}

		$session_id = $context->payment_data['wc_stripe_checkout_session_id'] ?? '';
		$stored     = WC_Stripe_Checkout_Session_Context::get_context( $session_id );
		if ( null === $stored ) {
			return;
		}

		// Keep the order total intact so the retry charges the displayed amount.
		--$stored['amount'];
		WC_Stripe_Checkout_Session_Context::set_context( $session_id, $stored );
	},
	998
);
