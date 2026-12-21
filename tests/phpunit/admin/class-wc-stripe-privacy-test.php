<?php

require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-privacy.php';

/**
 * Tests for the WC_Stripe_Privacy class.
 */
class WC_Stripe_Privacy_Test extends WP_UnitTestCase {
	/**
	 * @inheritDoc
	 */
	public function tear_down() {
		WC_Subscriptions_Helpers::$wcs_get_subscriptions_for_order = null;

		parent::tear_down();
	}

	/**
	 * Erasing personal data must complete whether or not an order's subscription can still be loaded.
	 *
	 * @dataProvider provide_order_data_eraser_subscription_states
	 *
	 * @param bool  $has_subscription  Whether a subscription is found for the order.
	 * @param array $expected_messages The expected eraser messages.
	 * @return void
	 */
	public function test_order_data_eraser_handles_subscription_state( bool $has_subscription, array $expected_messages ) {
		update_option(
			'woocommerce_gateway_stripe_retention',
			[
				'number' => 1,
				'unit'   => 'days',
			]
		);

		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$email        = 'privacy-eraser@example.com';

		$order = WC_Helper_Order::create_order();
		$order->set_customer_id( 0 );
		$order->set_billing_email( $email );
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_date_created( time() - MONTH_IN_SECONDS );
		$order_helper->update_stripe_source_id( $order, 'src_order' );
		$order->save();

		$subscription = null;
		if ( $has_subscription ) {
			$subscription = new WC_Subscription();
			$subscription->set_status( 'cancelled' );
			$order_helper->update_stripe_source_id( $subscription, 'src_subscription' );

			WC_Subscriptions_Helpers::$wcs_get_subscriptions_for_order = [ $subscription ];
		}

		$result = ( new WC_Stripe_Privacy() )->order_data_eraser( $email, 1 );

		$this->assertSame( $expected_messages, $result['messages'] );
		$this->assertTrue( (bool) $result['items_removed'] );
		$this->assertFalse( (bool) $result['items_retained'] );
		$this->assertTrue( $result['done'] );

		if ( $subscription ) {
			$this->assertEmpty( $order_helper->get_stripe_source_id( $subscription ) );
		}
	}

	/**
	 * Provider for {@see test_order_data_eraser_handles_subscription_state()}.
	 *
	 * @return array
	 */
	public function provide_order_data_eraser_subscription_states(): array {
		return [
			'subscription no longer exists' => [ false, [ 'Stripe personal data erased.' ] ],
			'subscription exists'           => [ true, [ 'Stripe personal data erased.', 'Stripe Subscription Data Erased.' ] ],
		];
	}
}
