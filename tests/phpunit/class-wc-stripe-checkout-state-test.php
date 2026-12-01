<?php

/**
 * Unit tests for WC_Stripe_Checkout_State.
 */
class WC_Stripe_Checkout_State_Test extends WP_UnitTestCase {

	public function tear_down(): void {
		$this->reset_main_checkout_state();

		parent::tear_down();
	}

	/**
	 * Drops the memoized checkout state on the WC_Stripe singleton so tests don't leak into each other.
	 *
	 * @return void
	 */
	private function reset_main_checkout_state(): void {
		$property = new ReflectionProperty( WC_Stripe::class, 'checkout_state' );
		$property->setAccessible( true );
		$property->setValue( woocommerce_gateway_stripe(), null );
	}

	/**
	 * Applies a sequence of checkout type updates to a fresh state.
	 *
	 * @param array<int, array{0: string, 1: int}> $updates Pairs of checkout type ('classic'|'store_api') and order ID.
	 * @return WC_Stripe_Checkout_State
	 */
	private function create_checkout_state_with_updates( array $updates ): WC_Stripe_Checkout_State {
		$state = new WC_Stripe_Checkout_State();

		foreach ( $updates as [ $checkout_type, $order_id ] ) {
			if ( 'store_api' === $checkout_type ) {
				$state->set_store_api_checkout( $order_id );
			} else {
				$state->set_classic_checkout( $order_id );
			}
		}

		return $state;
	}

	/**
	 * @dataProvider provide_checkout_type_cases
	 *
	 * @param array<int, array{0: string, 1: int}> $updates               Checkout type updates to apply, in order.
	 * @param int                                  $order_id              The order ID to query.
	 * @param bool                                 $expected_is_store_api Whether the order is expected to be a Store API checkout.
	 * @return void
	 */
	public function test_checkout_type( array $updates, int $order_id, bool $expected_is_store_api ): void {
		$state = $this->create_checkout_state_with_updates( $updates );

		$this->assertSame( $expected_is_store_api, $state->is_store_api_checkout( $order_id ) );
		// Every order is exactly one of the two checkout types.
		$this->assertSame( ! $expected_is_store_api, $state->is_classic_checkout( $order_id ) );
	}

	/**
	 * Data provider for {@see test_checkout_type()}.
	 *
	 * @return array<string, array{0: array<int, array{0: string, 1: int}>, 1: int, 2: bool}>
	 */
	public function provide_checkout_type_cases(): array {
		return [
			'untracked order defaults to classic'         => [ [], 123, false ],
			'order set to Store API'                      => [ [ [ 'store_api', 123 ] ], 123, true ],
			'order set to classic'                        => [ [ [ 'classic', 123 ] ], 123, false ],
			'Store API state does not leak to other IDs'  => [ [ [ 'store_api', 123 ] ], 456, false ],
			'later classic update overrides Store API'    => [ [ [ 'store_api', 123 ], [ 'classic', 123 ] ], 123, false ],
			'later Store API update overrides classic'    => [ [ [ 'classic', 123 ], [ 'store_api', 123 ] ], 123, true ],
			'updates to other orders leave order as is'   => [ [ [ 'store_api', 123 ], [ 'classic', 456 ] ], 123, true ],
			'order ID zero can be tracked like any other' => [ [ [ 'store_api', 0 ] ], 0, true ],
		];
	}

	/**
	 * The state must be shared across the request, otherwise a flag set in the Blocks payment hook would not be
	 * visible to the customer validation that runs later.
	 *
	 * @return void
	 */
	public function test_get_checkout_state_returns_the_same_instance(): void {
		$state = woocommerce_gateway_stripe()->get_checkout_state();
		$state->set_store_api_checkout( 123 );

		$this->assertSame( $state, woocommerce_gateway_stripe()->get_checkout_state() );
		$this->assertTrue( woocommerce_gateway_stripe()->get_checkout_state()->is_store_api_checkout( 123 ) );
	}
}
