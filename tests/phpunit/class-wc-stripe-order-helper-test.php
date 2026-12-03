<?php

/**
 * Class WC_Stripe_Order_Helper
 *
 * @package WooCommerce/Stripe/WC_Stripe_Order_Helper
 *
 * Class WC_Stripe_Order_Helper tests.
 */
class WC_Stripe_Order_Helper_Test extends WP_UnitTestCase {
	/**
	 * Order helper instance.
	 *
	 * @var WC_Stripe_Order_Helper
	 */
	protected $helper;

	/**
	 * @inheritDoc
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		// Ensure the helper is reset before each test.
		$this->helper = new WC_Stripe_Order_Helper();
	}

	/**
	 * A paid status or the redirect-processed flag both count as settled.
	 *
	 * @param string $status             Order status.
	 * @param bool   $redirect_processed Whether the redirect-processed flag is set.
	 * @param bool   $expected           Expected result.
	 * @dataProvider provide_order_payment_settled_cases
	 */
	public function test_is_order_payment_settled( string $status, bool $redirect_processed, bool $expected ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_status( $status );
		$order->save();
		if ( $redirect_processed ) {
			$this->helper->update_stripe_upe_redirect_processed( $order, true );
		}

		$this->assertSame( $expected, $this->helper->is_order_payment_settled( $order ) );
	}

	/**
	 * Data provider for `test_is_order_payment_settled`.
	 *
	 * @return array
	 */
	public function provide_order_payment_settled_cases(): array {
		return [
			'pending'                     => [ 'pending', false, false ],
			'failed'                      => [ 'failed', false, false ],
			'pending, redirect processed' => [ 'pending', true, true ],
			'processing'                  => [ 'processing', false, true ],
			'completed'                   => [ 'completed', false, true ],
			'on-hold'                     => [ 'on-hold', false, true ],
		];
	}

	/**
	 * A paid order moved back from failed gets a payment status check, since checkout scheduled none
	 * for it. A pending order keeps the check it got at checkout, so its first check isn't pushed back.
	 * An order a webhook paid meanwhile must stay paid, even though the caller still holds it as failed.
	 *
	 * @param string $status          Order status before the failure is recorded.
	 * @param bool   $paid_meanwhile  Whether another request marks the order paid behind the caller's copy.
	 * @param string $expected_status Order status after the failure is recorded.
	 * @param bool   $expect_check    Whether a payment status check should be scheduled.
	 * @dataProvider provide_failure_after_charge_cases
	 */
	public function test_record_failure_after_charge_schedules_check_for_failed_orders( string $status, bool $paid_meanwhile, string $expected_status, bool $expect_check ): void {
		// The check needs the reconciliation service the plugin's init() creates.
		$this->assertNotNull( WC_Stripe::get_instance()->get_order_reconciliation() );

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->set_status( $status );
		$order->update_meta_data( '_stripe_intent_id', 'pi_failure_after_charge' );
		$order->save();
		$check_args = [ 'order_id' => $order->get_id() ];

		if ( $paid_meanwhile ) {
			// Write straight to the database: a webhook pays the order in another request, so this
			// request's cached copy still says failed.
			$this->set_order_status_in_database( $order->get_id(), 'processing' );
		}

		try {
			$this->helper->record_failure_after_charge( $order );

			$this->assertSame( $expected_status, $this->helper->get_fresh_order( $order )->get_status() );
			$this->assertSame(
				$expect_check,
				as_has_scheduled_action( WC_Stripe_Order_Reconciliation::ORDER_HOOK, $check_args, WC_Stripe_Order_Reconciliation::GROUP )
			);
		} finally {
			as_unschedule_all_actions( WC_Stripe_Order_Reconciliation::ORDER_HOOK, $check_args, WC_Stripe_Order_Reconciliation::GROUP );
		}
	}

	/**
	 * Data provider for `test_record_failure_after_charge_schedules_check_for_failed_orders`.
	 *
	 * @return array
	 */
	public function provide_failure_after_charge_cases(): array {
		return [
			'failed by an earlier attempt'             => [ 'failed', false, 'pending', true ],
			'pending'                                  => [ 'pending', false, 'pending', false ],
			'failed, then paid by a webhook meanwhile' => [ 'failed', true, 'processing', false ],
		];
	}

	/**
	 * Changes an order's status in the database only, leaving the caches of this request untouched.
	 *
	 * @param int    $order_id The order ID.
	 * @param string $status   The new status, without the "wc-" prefix.
	 */
	private function set_order_status_in_database( int $order_id, string $status ): void {
		global $wpdb;

		$wpdb->update( $wpdb->posts, [ 'post_status' => 'wc-' . $status ], [ 'ID' => $order_id ] );
		if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$wpdb->update( $wpdb->prefix . 'wc_orders', [ 'status' => 'wc-' . $status ], [ 'id' => $order_id ] );
		}
	}

	/**
	 * Tests for getters and setters.
	 *
	 * @return void
	 */
	public function test_properties(): void {
		$order = WC_Helper_Order::create_order();

		// Tests for `is_payment_awaiting_action`, `set_payment_awaiting_action`, and `remove_payment_awaiting_action`.
		$this->helper->set_payment_awaiting_action( $order );
		$this->assertTrue( $this->helper->is_payment_awaiting_action( $order ) );

		$this->helper->remove_payment_awaiting_action( $order );
		$this->assertFalse( $this->helper->is_payment_awaiting_action( $order ) );

		// Tests for `update_stripe_fee`, `get_stripe_fee`, `delete_stripe_fee`,
		// `update_stripe_net`, `get_stripe_net`, and `delete_stripe_net`.
		$this->helper->update_stripe_fee( $order, 100 );
		$this->helper->update_stripe_net( $order, 100 );

		$this->assertEquals( 100, $this->helper->get_stripe_fee( $order ) );
		$this->assertEquals( 100, $this->helper->get_stripe_net( $order ) );

		$this->helper->delete_stripe_fee( $order );
		$this->helper->delete_stripe_net( $order );
		$order->save_meta_data();

		$this->assertEmpty( $this->helper->get_stripe_fee( $order ) );
		$this->assertEmpty( $this->helper->get_stripe_net( $order ) );
	}

	/**
	 * Tests for `get_stripe_refund_id_for_refund`, `update_stripe_refund_id_for_refund`,
	 * and `delete_stripe_refund_id_for_refund`.
	 *
	 * @param bool $pass_null Whether to exercise the null-argument contract instead of a real refund.
	 * @return void
	 * @dataProvider provide_test_stripe_refund_id_for_refund
	 */
	public function test_stripe_refund_id_for_refund( bool $pass_null ): void {
		if ( $pass_null ) {
			$this->assertFalse( $this->helper->get_stripe_refund_id_for_refund( null ) );
			$this->assertFalse( $this->helper->update_stripe_refund_id_for_refund( null, 're_null' ) );
			$this->assertFalse( $this->helper->delete_stripe_refund_id_for_refund( null ) );
			return;
		}

		$order  = WC_Helper_Order::create_order();
		$refund = wc_create_refund(
			[
				'order_id' => $order->get_id(),
				'amount'   => 5.00,
			]
		);

		$this->assertEmpty( $this->helper->get_stripe_refund_id_for_refund( $refund ) );

		// The update does not save, mirroring the order-level methods' contract.
		$this->helper->update_stripe_refund_id_for_refund( $refund, 're_123' );
		$this->assertSame( 're_123', $this->helper->get_stripe_refund_id_for_refund( $refund ) );

		$refund->save_meta_data();
		$reloaded = wc_get_order( $refund->get_id() );
		$this->assertSame( 're_123', $this->helper->get_stripe_refund_id_for_refund( $reloaded ) );

		// The parent order's meta is not touched by the per-refund methods.
		$this->assertEmpty( $this->helper->get_stripe_refund_id( wc_get_order( $order->get_id() ) ) );

		$this->helper->delete_stripe_refund_id_for_refund( $reloaded );
		$reloaded->save_meta_data();
		$this->assertEmpty( $this->helper->get_stripe_refund_id_for_refund( wc_get_order( $refund->get_id() ) ) );
	}

	/**
	 * Data provider for `test_stripe_refund_id_for_refund`.
	 *
	 * @return array
	 */
	public function provide_test_stripe_refund_id_for_refund(): array {
		return [
			'real refund record' => [ 'pass_null' => false ],
			'null refund'        => [ 'pass_null' => true ],
		];
	}

	/**
	 * Tests for `get_refunds_with_stripe_refund_ids` and `delete_stripe_refund_ids_from_refunds`.
	 *
	 * @return void
	 */
	public function test_refunds_with_stripe_refund_ids(): void {
		$order = WC_Helper_Order::create_order();

		// No refunds at all.
		$this->assertSame( [], $this->helper->get_refunds_with_stripe_refund_ids( $order ) );

		$tagged_refund = wc_create_refund(
			[
				'order_id' => $order->get_id(),
				'amount'   => 5.00,
			]
		);
		$this->helper->update_stripe_refund_id_for_refund( $tagged_refund, 're_1' );
		$tagged_refund->save_meta_data();

		$untagged_refund = wc_create_refund(
			[
				'order_id' => $order->get_id(),
				'amount'   => 7.00,
			]
		);

		$order = wc_get_order( $order->get_id() );

		// Only the tagged record is returned.
		$found = $this->helper->get_refunds_with_stripe_refund_ids( $order );
		$this->assertCount( 1, $found );
		$this->assertSame( $tagged_refund->get_id(), current( $found )->get_id() );

		// Bulk deletion erases and persists the tagged record's ID, leaving the other record alone.
		$this->helper->delete_stripe_refund_ids_from_refunds( $order );

		$this->assertEmpty( $this->helper->get_stripe_refund_id_for_refund( wc_get_order( $tagged_refund->get_id() ) ) );
		$this->assertSame( [], $this->helper->get_refunds_with_stripe_refund_ids( wc_get_order( $order->get_id() ) ) );
		$this->assertInstanceOf( WC_Order_Refund::class, wc_get_order( $untagged_refund->get_id() ) );
	}

	/**
	 * Tests for `lock_order_refund`, `get_order_existing_refund_lock`, `unlock_order_refund`,
	 * `lock_order_payment`, `get_order_existing_payment_lock`, and `unlock_order_payment`.
	 *
	 * @return void
	 */
	public function test_lockers(): void {
		// setup
		$order = WC_Helper_Order::create_order();

		// refund
		$this->helper->lock_order_refund( $order );
		$this->assertTrue( $this->helper->get_order_existing_refund_lock( $order ) > 0 );
		$this->helper->unlock_order_refund( $order );
		$this->assertEmpty( $this->helper->get_order_existing_refund_lock( $order ) );

		// payment
		$this->helper->lock_order_payment( $order );
		$this->assertTrue( $this->helper->get_order_existing_payment_lock( $order ) > 0 );
		$this->helper->unlock_order_payment( $order );
		$this->assertEmpty( $this->helper->get_order_existing_payment_lock( $order ) );
	}

	/**
	 * Tests for `add_payment_intent_to_order`.
	 *
	 * @return void
	 */
	public function test_add_payment_intent_to_order(): void {
		// setup
		$order    = WC_Helper_Order::create_order();
		$order_id = $order->get_id();

		// add_payment_intent_to_order
		$intent_id = 'pi_123';
		$this->helper->add_payment_intent_to_order( $intent_id, $order );
		$this->assertEquals( $intent_id, $this->helper->get_intent_id_from_order( $order ) );

		$note = wc_get_order_notes(
			[
				'order_id' => $order_id,
				'limit'    => 1,
			]
		)[0];
		$this->assertStringContainsString( 'Stripe payment intent created (Payment Intent ID: pi_123)', $note->content );
	}

	/**
	 * Test for `validate_minimum_order_amount`.
	 *
	 * @return void
	 * @throws WC_Data_Exception
	 */
	public function test_validate_minimum_order_amount(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_total( 0.01 );
		$order->save();

		$this->expectException( WC_Stripe_Exception::class );
		$this->expectExceptionMessage( 'Did not meet minimum amount' );

		$this->helper->validate_minimum_order_amount( $order );
	}

	/**
	 * Tests for `get_owner_details`.
	 *
	 * @return void
	 * @throws WC_Data_Exception
	 */
	public function test_get_owner_details(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_billing_phone( '+1 123 1234' );
		$order->set_billing_first_name( 'John' );
		$order->set_billing_last_name( 'Doe' );
		$order->set_billing_email( 'test@example.com' );
		$order->save_meta_data();

		$owner_details = $this->helper->get_owner_details( $order );

		$this->assertEquals( '+1 123 1234', $owner_details->phone );
		$this->assertEquals( 'John Doe', $owner_details->name );
		$this->assertEquals( 'test@example.com', $owner_details->email );
	}

	/**
	 * Tests for `is_stripe_gateway_order`.
	 *
	 * @return void
	 * @throws WC_Data_Exception
	 */
	public function test_is_stripe_gateway_order(): void {
		$this->helper = WC_Stripe_Order_Helper::get_instance();

		// Test with a Stripe order (Klarna).
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe_klarna' );
		$this->assertTrue( $this->helper->is_stripe_gateway_order( $order ) );

		// Test with a non-Stripe order.
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'cod' );
		$this->assertFalse( $this->helper->is_stripe_gateway_order( $order ) );

		// Test with an empty order.
		$order = new WC_Order();
		$this->assertFalse( $this->helper->is_stripe_gateway_order( $order ) );
	}

	/**
	 * Tests for `sync_stripe_charge_captured`.
	 *
	 * @param object|string|null $charge          The observed charge value.
	 * @param bool|null          $expected_return The expected return value.
	 * @param string             $expected_meta   The expected stored meta value.
	 *
	 * @dataProvider provide_test_sync_stripe_charge_captured
	 */
	public function test_sync_stripe_charge_captured( $charge, $expected_return, $expected_meta ): void {
		$order = WC_Helper_Order::create_order();

		$this->assertSame( $expected_return, $this->helper->sync_stripe_charge_captured( $order, $charge ) );
		$this->assertSame( $expected_meta, $this->helper->get_stripe_charge_captured( $order ) );

		// The helper must not persist: the recorded state lives only on the in-memory
		// order until the caller saves, so a fresh read still sees the stored value.
		$this->assertSame( '', wc_get_order( $order->get_id() )->get_meta( '_stripe_charge_captured' ) );
	}

	/**
	 * Provider for `test_sync_stripe_charge_captured`.
	 *
	 * @return array
	 */
	public function provide_test_sync_stripe_charge_captured(): array {
		return [
			'captured charge'          => [ (object) [ 'captured' => true ], true, 'yes' ],
			'uncaptured charge'        => [ (object) [ 'captured' => false ], false, 'no' ],
			'charge without captured'  => [ (object) [ 'id' => 'ch_123' ], null, '' ],
			'string instead of charge' => [ 'ch_123', null, '' ],
			'null charge'              => [ null, null, '' ],
		];
	}

	/**
	 * Tests for `is_stripe_charge_authorized_only`.
	 *
	 * @param bool|null $captured Recorded captured state, or null to leave the flag unwritten.
	 * @param bool      $expected The expected result.
	 *
	 * @dataProvider provide_test_is_stripe_charge_authorized_only
	 */
	public function test_is_stripe_charge_authorized_only( $captured, $expected ): void {
		$order = WC_Helper_Order::create_order();

		if ( null !== $captured ) {
			$this->helper->set_stripe_charge_captured( $order, $captured );
		}

		$this->assertSame( $expected, $this->helper->is_stripe_charge_authorized_only( $order ) );
	}

	/**
	 * Provider for `test_is_stripe_charge_authorized_only`.
	 *
	 * @return array
	 */
	public function provide_test_is_stripe_charge_authorized_only(): array {
		return [
			'recorded uncaptured' => [ false, true ],
			'recorded captured'   => [ true, false ],
			// Never recorded is unknown, not authorize-only: capture/void flows must not act on it.
			'flag never recorded' => [ null, false ],
		];
	}

	/**
	 * Only a real amount drift returns false. The check is skipped (returns true) when there is no
	 * comparable amount: setup intents and intents that omit the amount. A currency other than the
	 * order's returns true only for an Adaptive Pricing checkout (validated on the Checkout Session
	 * path); any other currency mismatch returns false so the caller holds the order.
	 *
	 * @param array $intent_overrides Intent fields merged over a matching payment intent.
	 * @param bool  $expected         Expected result.
	 * @dataProvider provide_intent_amount_matches_order_cases
	 */
	public function test_intent_amount_matches_order( array $intent_overrides, bool $expected ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( 'USD' );
		$order->set_total( '50.00' );
		$order->save();

		$matching_amount = WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() );
		$intent          = (object) array_merge(
			[
				'object'   => 'payment_intent',
				'amount'   => $matching_amount,
				'currency' => 'usd',
			],
			$intent_overrides
		);

		$this->assertSame( $expected, $this->helper->intent_amount_matches_order( $order, $intent ) );
	}

	/**
	 * Data provider for `test_intent_amount_matches_order`.
	 *
	 * @return array
	 */
	public function provide_intent_amount_matches_order_cases(): array {
		return [
			'amount matches'                      => [ [], true ],
			'amount drifted above'                => [ [ 'amount' => 4500 ], false ],
			'AP presentment currency is deferred' => [
				[
					'currency' => 'eur',
					'amount'   => 4500,
					'metadata' => (object) [ 'checkout_type' => WC_Stripe_Checkout_Sessions_Ajax_Handler::ADAPTIVE_PRICING_CHECKOUT_TYPE ],
				],
				true,
			],
			'non-AP currency mismatch is held'    => [
				[
					'currency' => 'eur',
					'amount'   => 4500,
				],
				false,
			],
			'setup intent is skipped'             => [ [ 'object' => 'setup_intent' ], true ],
			'missing amount is skipped'           => [ [ 'amount' => null ], true ],
		];
	}
}
