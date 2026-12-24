<?php

require_once __DIR__ . '/../helpers/wcs-early-renewal-functions.php';

/**
 * Tests for the early renewal handling in WC_Stripe_Subscriptions_Trait.
 */
class WC_Stripe_Subscription_Early_Renewal_Test extends WP_UnitTestCase {
	/**
	 * @inheritDoc
	 */
	public function set_up() {
		parent::set_up();

		$_GET['early_renewal'] = '1';
		wc_clear_notices();
	}

	/**
	 * @inheritDoc
	 */
	public function tear_down() {
		unset( $_GET['early_renewal'] );
		wc_clear_notices();
		WC_Subscriptions::set_wcs_get_subscription( null );

		parent::tear_down();
	}

	/**
	 * The customer has already paid at this point, so they must get a success notice even when
	 * the subscription can no longer be loaded.
	 *
	 * @dataProvider provide_early_renewal_success_subscriptions
	 *
	 * @param bool $subscription_exists Whether the renewed subscription can be loaded.
	 * @param int  $expected_updates    How many times the subscription dates should be updated.
	 * @return void
	 */
	public function test_early_renewal_success( bool $subscription_exists, int $expected_updates ) {
		$subscription = $subscription_exists ? new WC_Subscription() : false;
		WC_Subscriptions::set_wcs_get_subscription(
			function () use ( $subscription ) {
				return $subscription;
			}
		);

		$updated = [];
		add_action(
			'wc_stripe_test_early_renewal_dates_updated',
			function ( $updated_subscription ) use ( &$updated ) {
				$updated[] = $updated_subscription;
			}
		);

		$this->invoke_gateway_method( 'maybe_process_subscription_early_renewal_success', $this->create_renewal_order( 123 ) );

		$this->assertCount( $expected_updates, $updated );
		if ( $subscription_exists ) {
			$this->assertSame( $subscription, $updated[0] );
		}
		$this->assertSame( 1, wc_notice_count( 'success' ) );
	}

	/**
	 * Provider for {@see test_early_renewal_success()}.
	 *
	 * @return array
	 */
	public function provide_early_renewal_success_subscriptions(): array {
		return [
			'subscription exists'           => [ true, 1 ],
			'subscription no longer exists' => [ false, 0 ],
		];
	}

	/**
	 * The renewal order is deleted before the redirect, but the customer must still be sent back
	 * to renew the subscription that the order was for.
	 *
	 * @return void
	 */
	public function test_early_renewal_failure_redirects_to_the_subscription() {
		$order    = $this->create_renewal_order( 123 );
		$order_id = $order->get_id();

		WC_Subscriptions::set_wcs_get_subscription(
			function ( $subscription_id ) {
				if ( 123 !== (int) $subscription_id ) {
					return false;
				}
				$subscription = new WC_Subscription();
				$subscription->set_id( 123 );
				return $subscription;
			}
		);

		// Throwing from the redirect stops the method before it reaches exit().
		add_filter(
			'wp_redirect',
			function ( $location ) {
				throw new RuntimeException( $location ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
			}
		);

		$location = null;
		try {
			$this->invoke_gateway_method( 'maybe_process_subscription_early_renewal_failure', $order );
		} catch ( RuntimeException $e ) {
			$location = $e->getMessage();
		}

		$this->assertStringContainsString( 'subscription_renewal_early=123', (string) $location );
		$this->assertFalse( wc_get_order( $order_id ) );
		$this->assertSame( 1, wc_notice_count( 'error' ) );
	}

	/**
	 * Creates a renewal order whose metadata has not been loaded yet.
	 *
	 * @param int $subscription_id The ID of the subscription being renewed.
	 * @return WC_Order
	 */
	private function create_renewal_order( int $subscription_id ): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_subscription_renewal', $subscription_id );
		$order->save();

		return wc_get_order( $order->get_id() );
	}

	/**
	 * Invokes one of the gateway's protected early renewal methods.
	 *
	 * @param string   $method_name The method to invoke.
	 * @param WC_Order $order       The renewal order.
	 * @return void
	 */
	private function invoke_gateway_method( string $method_name, WC_Order $order ): void {
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->onlyMethods( [] )
			->getMock();

		$method = new ReflectionMethod( WC_Stripe_UPE_Payment_Gateway::class, $method_name );
		$method->setAccessible( true );
		$method->invoke( $gateway, $order, new stdClass() );
	}
}
