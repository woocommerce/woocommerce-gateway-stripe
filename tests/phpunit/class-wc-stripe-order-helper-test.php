<?php

use Automattic\WooCommerce\Checkout\Helpers\ReserveStockException;

/**
 * Class WC_Stripe_Order_Helper
 *
 * @package WooCommerce/Stripe/WC_Stripe_Order_Helper
 *
 * Class WC_Stripe_Order_Helper tests.
 */
class WC_Stripe_Order_Helper_Test extends WP_UnitTestCase {
	/**
	 * The Stripe HTTP mock installed by the test.
	 *
	 * @var callable|null
	 */
	private $stripe_request_mock;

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

			$this->assertSame( $expected_status, $this->helper->get_uncached_order( $order )->get_status() );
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
	 * Tests for `is_stripe_presentment_details_checked` and `set_stripe_presentment_details_checked`.
	 *
	 * The check is off by default, needs a checkout session, and only applies to the session it was recorded for.
	 *
	 * @return void
	 */
	public function test_stripe_presentment_details_checked(): void {
		$order = WC_Helper_Order::create_order();

		$this->assertFalse( $this->helper->is_stripe_presentment_details_checked( $order ) );
		$this->assertFalse( $this->helper->is_stripe_presentment_details_checked( null ) );

		$this->helper->set_stripe_presentment_details_checked( $order );
		$this->assertFalse( $this->helper->is_stripe_presentment_details_checked( $order ) );

		$this->helper->update_stripe_checkout_session_id( $order, 'cs_test_first' );
		$this->helper->set_stripe_presentment_details_checked( $order );
		$order->save_meta_data();

		$reloaded_order = wc_get_order( $order->get_id() );
		$this->assertTrue( $this->helper->is_stripe_presentment_details_checked( $reloaded_order ) );

		$this->helper->update_stripe_checkout_session_id( $reloaded_order, 'cs_test_replacement' );
		$this->assertFalse( $this->helper->is_stripe_presentment_details_checked( $reloaded_order ) );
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

		// Unlocking must also free the atomic lock, or the order stays blocked until it expires.
		// Callers such as reconciliation unlock through a freshly loaded copy of the order, and
		// the helper can be replaced with set_instance(), so neither may keep the lock held.
		$this->assertFalse( $this->helper->lock_order_payment( $order ) );
		( new WC_Stripe_Order_Helper() )->unlock_order_payment( wc_get_order( $order->get_id() ) );
		$this->assertFalse( $this->helper->lock_order_payment( $order ) );
		$this->helper->unlock_order_payment( $order );
	}

	/**
	 * A request must not get the lock while another request holds the atomic lock.
	 *
	 * @return void
	 */
	public function test_lock_order_payment_is_refused_while_another_request_holds_the_lock(): void {
		$order     = WC_Helper_Order::create_order();
		$lock_name = 'wc_stripe_order_payment_lock_' . $order->get_id();

		$other_owner = WC_Stripe_Option_Lock::acquire( $lock_name, 300 );
		$this->assertNotNull( $other_owner );

		$this->assertTrue( $this->helper->lock_order_payment( $order ) );
		$this->assertEmpty( $this->helper->get_order_existing_payment_lock( $order ) );

		// A request that never got the lock must not free it for a third one.
		$this->helper->unlock_order_payment( $order );
		$this->assertTrue( $this->helper->lock_order_payment( $order ) );

		WC_Stripe_Option_Lock::release( $lock_name, $other_owner );
		$this->assertFalse( $this->helper->lock_order_payment( $order ) );
		$this->helper->unlock_order_payment( $order );
	}

	/**
	 * The holder must treat its lock as expired before another request may reclaim the row, or
	 * both could settle the order in the same second.
	 *
	 * @return void
	 */
	public function test_payment_lock_expires_before_the_row_can_be_reclaimed(): void {
		$order = WC_Helper_Order::create_order();

		$this->assertFalse( $this->helper->lock_order_payment( $order ) );

		$locked_at = (int) strtok( (string) get_option( 'wc_stripe_order_payment_lock_' . $order->get_id() ), ':' );
		$this->assertLessThan( $locked_at + 300, $this->helper->get_order_existing_payment_lock( $order ) );

		$this->helper->unlock_order_payment( $order );
	}

	/**
	 * Requests still on an older plugin version only write the meta, so a live meta lock must be
	 * respected during a deploy.
	 *
	 * @return void
	 */
	public function test_lock_order_payment_is_refused_while_a_legacy_meta_lock_is_live(): void {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_stripe_lock_payment', time() + 60 );
		$order->save_meta_data();

		$this->assertTrue( $this->helper->lock_order_payment( $order ) );
		$this->assertFalse( get_option( 'wc_stripe_order_payment_lock_' . $order->get_id() ) );
	}

	/**
	 * A lock left behind by a request that died is reclaimed once it is older than 5 minutes, so settlement isn't blocked for longer.
	 *
	 * @return void
	 */
	public function test_lock_order_payment_reclaims_an_abandoned_lock_after_five_minutes(): void {
		global $wpdb;

		$order = WC_Helper_Order::create_order();
		$wpdb->insert(
			$wpdb->options,
			[
				'option_name'  => 'wc_stripe_order_payment_lock_' . $order->get_id(),
				'option_value' => ( time() - 301 ) . ':abandoned',
				'autoload'     => 'off',
			]
		);
		$order->update_meta_data( '_stripe_lock_payment', time() - 1 );
		$order->save_meta_data();

		$this->assertFalse( $this->helper->lock_order_payment( $order ) );
		$this->helper->unlock_order_payment( $order );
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

	/**
	 * Only an ACH microdeposit wait extends the hold, and a store that holds no stock still holds none.
	 *
	 * @param string   $store_hold_minutes    The store's "Hold stock (minutes)" setting.
	 * @param object   $intent                The intent confirmed for the order.
	 * @param int|null $expected_hold_minutes Minutes the order's stock is held for afterwards, or null for no hold.
	 * @param string   $payment_method_type   The Stripe payment method type the order is paid with.
	 * @dataProvider provide_stock_hold_for_ach_microdeposit_verification_cases
	 */
	public function test_maybe_extend_stock_hold_for_ach_microdeposit_verification( string $store_hold_minutes, object $intent, ?int $expected_hold_minutes, string $payment_method_type = WC_Stripe_Payment_Methods::ACH ): void {
		update_option( 'woocommerce_hold_stock_minutes', $store_hold_minutes );
		$order = $this->create_pending_order_for_last_unit();

		// The hold the checkout places before the payment is processed.
		wc_reserve_stock_for_order( $order );

		$this->helper->maybe_extend_stock_hold_for_ach_microdeposit_verification( $order, $intent, $payment_method_type );

		$this->assertSame( $expected_hold_minutes, $this->get_stock_hold_minutes( $order ) );
	}

	/**
	 * Data provider for `test_maybe_extend_stock_hold_for_ach_microdeposit_verification`.
	 *
	 * @return array
	 */
	public function provide_stock_hold_for_ach_microdeposit_verification_cases(): array {
		$awaiting_microdeposits = [
			'status'      => WC_Stripe_Intent_Status::REQUIRES_ACTION,
			'next_action' => (object) [ 'type' => 'verify_with_microdeposits' ],
		];
		$ten_days               = 10 * 24 * 60;

		return [
			'payment intent awaiting microdeposits' => [ '60', (object) ( [ 'object' => 'payment_intent' ] + $awaiting_microdeposits ), $ten_days ],
			'setup intent awaiting microdeposits'   => [ '60', (object) ( [ 'object' => 'setup_intent' ] + $awaiting_microdeposits ), $ten_days ],
			// The reservation is repeated unchanged here, which WooCommerce answers by dropping the hold.
			'store already holds stock for longer'  => [ '43200', (object) ( [ 'object' => 'payment_intent' ] + $awaiting_microdeposits ), 43200 ],
			'store does not hold stock'             => [ '', (object) ( [ 'object' => 'payment_intent' ] + $awaiting_microdeposits ), null ],
			// Canadian pre-authorized debits verify with microdeposits too.
			'another bank debit method'             => [ '60', (object) ( [ 'object' => 'payment_intent' ] + $awaiting_microdeposits ), 60, WC_Stripe_Payment_Methods::ACSS_DEBIT ],
			'card authentication'                   => [
				'60',
				(object) [
					'object'      => 'payment_intent',
					'status'      => WC_Stripe_Intent_Status::REQUIRES_ACTION,
					'next_action' => (object) [ 'type' => 'use_stripe_sdk' ],
				],
				60,
			],
			'redirect'                              => [
				'60',
				(object) [
					'object'      => 'payment_intent',
					'status'      => WC_Stripe_Intent_Status::REQUIRES_ACTION,
					'next_action' => (object) [ 'type' => 'redirect_to_url' ],
				],
				60,
			],
			'no next action'                        => [
				'60',
				(object) [
					'object'      => 'payment_intent',
					'status'      => WC_Stripe_Intent_Status::REQUIRES_CONFIRMATION,
					'next_action' => null,
				],
				60,
			],
		];
	}

	/**
	 * A store filter that already sets checkout's hold leaves nothing to extend, and the hold must
	 * survive being repeated unchanged.
	 *
	 * @param int $filter_priority Priority of the store's filter.
	 * @param int $filter_minutes  Minutes the store's filter holds stock for.
	 * @dataProvider provide_filtered_store_holds
	 */
	public function test_filtered_store_hold_is_kept( int $filter_priority, int $filter_minutes ): void {
		update_option( 'woocommerce_hold_stock_minutes', '60' );
		$order        = $this->create_pending_order_for_last_unit();
		$store_filter = static function () use ( $filter_minutes ) {
			return $filter_minutes;
		};
		add_filter( 'woocommerce_order_hold_stock_minutes', $store_filter, $filter_priority );

		try {
			wc_reserve_stock_for_order( $order );
			$this->helper->maybe_extend_stock_hold_for_ach_microdeposit_verification( $order, $this->get_intent_awaiting_microdeposits(), WC_Stripe_Payment_Methods::ACH );
		} finally {
			remove_filter( 'woocommerce_order_hold_stock_minutes', $store_filter, $filter_priority );
		}

		$this->assertSame( $filter_minutes, $this->get_stock_hold_minutes( $order ) );
	}

	/**
	 * Data provider for `test_filtered_store_hold_is_kept`.
	 *
	 * @return array
	 */
	public function provide_filtered_store_holds(): array {
		return [
			'filter already holds stock for longer' => [ 10, 43200 ],
			'later filter overrides the extension'  => [ 20, 60 ],
		];
	}

	/**
	 * Only a shorter store hold is replaced. Anything else reaches WooCommerce exactly as the store's filter
	 * returned it.
	 *
	 * @param mixed $store_hold_minutes    What the store's filter returns.
	 * @param mixed $expected_hold_minutes What WooCommerce receives after the extension.
	 * @dataProvider provide_store_holds_passed_to_woocommerce
	 */
	public function test_store_hold_is_only_replaced_when_shorter( $store_hold_minutes, $expected_hold_minutes ): void {
		update_option( 'woocommerce_hold_stock_minutes', '60' );
		$order        = $this->create_pending_order_for_last_unit();
		$received     = null;
		$store_filter = static function () use ( $store_hold_minutes ) {
			return $store_hold_minutes;
		};
		$spy          = static function ( $minutes ) use ( &$received ) {
			$received = $minutes;

			return $minutes;
		};
		add_filter( 'woocommerce_order_hold_stock_minutes', $store_filter, 5 );
		add_filter( 'woocommerce_order_hold_stock_minutes', $spy, 20 );

		try {
			$this->helper->maybe_extend_stock_hold_for_ach_microdeposit_verification( $order, $this->get_intent_awaiting_microdeposits(), WC_Stripe_Payment_Methods::ACH );
		} finally {
			remove_filter( 'woocommerce_order_hold_stock_minutes', $store_filter, 5 );
			remove_filter( 'woocommerce_order_hold_stock_minutes', $spy, 20 );
		}

		$this->assertSame( $expected_hold_minutes, $received );
	}

	/**
	 * Data provider for `test_store_hold_is_only_replaced_when_shorter`.
	 *
	 * @return array
	 */
	public function provide_store_holds_passed_to_woocommerce(): array {
		return [
			'shorter hold'               => [ 60, 10 * 24 * 60 ],
			'shorter hold as a string'   => [ '60', 10 * 24 * 60 ],
			'shorter hold as a float'    => [ 60.5, 10 * 24 * 60 ],
			'longer hold'                => [ 43200, 43200 ],
			'longer hold as a string'    => [ '43200', '43200' ],
			'longer hold as a float'     => [ 43200.5, 43200.5 ],
			'store does not hold stock'  => [ 0, 0 ],
			// WooCommerce reads this as zero minutes, so it is no hold either.
			'fraction of a minute'       => [ 0.5, 0.5 ],
			'value that is not a number' => [ 'an hour', 'an hour' ],
		];
	}

	/**
	 * Extending a hold that is already extended must keep it, even within the same second.
	 */
	public function test_repeated_stock_hold_extension_keeps_the_hold(): void {
		update_option( 'woocommerce_hold_stock_minutes', '60' );
		$order = $this->create_pending_order_for_last_unit();

		wc_reserve_stock_for_order( $order );
		$this->helper->maybe_extend_stock_hold_for_ach_microdeposit_verification( $order, $this->get_intent_awaiting_microdeposits(), WC_Stripe_Payment_Methods::ACH );
		$this->helper->maybe_extend_stock_hold_for_ach_microdeposit_verification( $order, $this->get_intent_awaiting_microdeposits(), WC_Stripe_Payment_Methods::ACH );

		$this->assertSame( 10 * 24 * 60, $this->get_stock_hold_minutes( $order ) );
	}

	/**
	 * A store can change how long the stock is held for, or keep its own hold.
	 *
	 * @param mixed $filtered_hold_minutes What the store's filter returns.
	 * @param int   $expected_hold_minutes Minutes the order's stock is held for afterwards.
	 * @dataProvider provide_filtered_verification_holds
	 */
	public function test_verification_stock_hold_can_be_filtered( $filtered_hold_minutes, int $expected_hold_minutes ): void {
		update_option( 'woocommerce_hold_stock_minutes', '60' );
		$order        = $this->create_pending_order_for_last_unit();
		$store_filter = static function () use ( $filtered_hold_minutes ) {
			return $filtered_hold_minutes;
		};
		add_filter( 'wc_stripe_ach_microdeposit_stock_hold_minutes', $store_filter );

		try {
			wc_reserve_stock_for_order( $order );
			$this->helper->maybe_extend_stock_hold_for_ach_microdeposit_verification( $order, $this->get_intent_awaiting_microdeposits(), WC_Stripe_Payment_Methods::ACH );
		} finally {
			remove_filter( 'wc_stripe_ach_microdeposit_stock_hold_minutes', $store_filter );
		}

		$this->assertSame( $expected_hold_minutes, $this->get_stock_hold_minutes( $order ) );
	}

	/**
	 * Data provider for `test_verification_stock_hold_can_be_filtered`.
	 *
	 * @return array
	 */
	public function provide_filtered_verification_holds(): array {
		return [
			'shorter hold'                              => [ 2880, 2880 ],
			'numeric string'                            => [ '2880', 2880 ],
			'float'                                     => [ 2880.7, 2880 ],
			'decimal string'                            => [ '2880.7', 2880 ],
			'shorter than the store hold'               => [ 30, 60 ],
			'zero keeps the store hold'                 => [ 0, 60 ],
			'negative keeps the store hold'             => [ -1, 60 ],
			'fraction of a minute keeps the store hold' => [ 0.5, 60 ],
			'invalid value uses the default'            => [ 'two days', 10 * 24 * 60 ],
			'missing value uses the default'            => [ null, 10 * 24 * 60 ],
		];
	}

	/**
	 * WooCommerce's own note only gives the length of the hold, so an extended one is explained.
	 *
	 * @param string $store_hold_minutes The store's "Hold stock (minutes)" setting.
	 * @param int    $expected_notes     How many notes about the extended hold the order ends up with.
	 * @dataProvider provide_stock_hold_extension_note_cases
	 */
	public function test_extended_stock_hold_is_explained_in_an_order_note( string $store_hold_minutes, int $expected_notes ): void {
		update_option( 'woocommerce_hold_stock_minutes', $store_hold_minutes );
		$order = $this->create_pending_order_for_last_unit();

		wc_reserve_stock_for_order( $order );
		$this->helper->maybe_extend_stock_hold_for_ach_microdeposit_verification( $order, $this->get_intent_awaiting_microdeposits(), WC_Stripe_Payment_Methods::ACH );

		$order_notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );

		$this->assertCount( $expected_notes, preg_grep( '/Stripe gateway requested a stock hold of 14400 minutes/', $order_notes ) );
	}

	/**
	 * Data provider for `test_extended_stock_hold_is_explained_in_an_order_note`.
	 *
	 * @return array
	 */
	public function provide_stock_hold_extension_note_cases(): array {
		return [
			'hold is extended'                     => [ '60', 1 ],
			'store already holds stock for longer' => [ '43200', 0 ],
			'store does not hold stock'            => [ '', 0 ],
		];
	}

	/**
	 * The next checkout still gets the store's own hold.
	 */
	public function test_stock_hold_extension_does_not_apply_to_other_orders(): void {
		update_option( 'woocommerce_hold_stock_minutes', '60' );
		$awaiting_verification = $this->create_pending_order_for_last_unit();
		$next_checkout         = $this->create_pending_order_for_last_unit();

		$this->helper->maybe_extend_stock_hold_for_ach_microdeposit_verification( $awaiting_verification, $this->get_intent_awaiting_microdeposits(), WC_Stripe_Payment_Methods::ACH );
		wc_reserve_stock_for_order( $next_checkout );

		$this->assertSame( 60, $this->get_stock_hold_minutes( $next_checkout ) );
	}

	/**
	 * The intent is already confirmed, so a failed reservation must not reach the checkout. Only a reported
	 * shortage is tried again, because that is the error WooCommerce also raises for an unchanged hold.
	 *
	 * @param Throwable $failure           What WooCommerce's reservation fails with.
	 * @param int       $expected_attempts How many times the reservation is run.
	 * @dataProvider provide_stock_reservation_failures
	 */
	public function test_failed_stock_hold_extension_does_not_interrupt_checkout( Throwable $failure, int $expected_attempts ): void {
		update_option( 'woocommerce_hold_stock_minutes', '60' );
		$order            = $this->create_pending_order_for_last_unit();
		$attempts         = 0;
		$fail_reservation = static function () use ( $failure, &$attempts ) {
			++$attempts;
			throw $failure;
		};
		add_filter( 'woocommerce_order_item_quantity', $fail_reservation );

		try {
			$this->helper->maybe_extend_stock_hold_for_ach_microdeposit_verification( $order, $this->get_intent_awaiting_microdeposits(), WC_Stripe_Payment_Methods::ACH );
		} finally {
			remove_filter( 'woocommerce_order_item_quantity', $fail_reservation );
		}

		$order_notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );

		$this->assertSame( $expected_attempts, $attempts );
		$this->assertNull( $this->get_stock_hold_minutes( $order ) );
		$this->assertCount( 1, preg_grep( '/Stripe gateway could not extend the stock hold/', $order_notes ) );
		$this->assertCount( 0, preg_grep( '/Stripe gateway requested a stock hold/', $order_notes ) );
	}

	/**
	 * Data provider for `test_failed_stock_hold_extension_does_not_interrupt_checkout`.
	 *
	 * @return array
	 */
	public function provide_stock_reservation_failures(): array {
		return [
			'stock is no longer available' => [ new ReserveStockException( 'woocommerce_product_not_enough_stock', 'Not enough stock.', 403 ), 2 ],
			'product is out of stock'      => [ new ReserveStockException( 'woocommerce_product_out_of_stock', 'Out of stock.', 403 ), 1 ],
			'third-party callback error'   => [ new Error( 'Callback failed.' ), 1 ],
		];
	}

	/**
	 * Returns an intent waiting on the customer to verify their bank account with microdeposits.
	 *
	 * @return object
	 */
	private function get_intent_awaiting_microdeposits(): object {
		return (object) [ 'next_action' => (object) [ 'type' => 'verify_with_microdeposits' ] ];
	}

	/**
	 * Creates a pending order for the only unit of a new stock-managed product.
	 *
	 * @return WC_Order
	 */
	private function create_pending_order_for_last_unit(): WC_Order {
		update_option( 'woocommerce_manage_stock', 'yes' );

		$product = WC_Helper_Product::create_simple_product(
			true,
			[
				'manage_stock'   => true,
				'stock_quantity' => 1,
			]
		);

		$order = wc_create_order( [ 'status' => 'pending' ] );
		$order->add_product( $product, 1 );
		$order->save();

		return $order;
	}

	/**
	 * Returns how many minutes the order's stock hold lasts, or null when it holds no stock.
	 *
	 * @param WC_Order $order The order to check.
	 * @return int|null
	 */
	private function get_stock_hold_minutes( WC_Order $order ): ?int {
		global $wpdb;

		// Whole minutes: when a hold is extended WooCommerce keeps the first reservation's `timestamp`, so the
		// difference can run a second or two over.
		$minutes = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT TIMESTAMPDIFF( MINUTE, `timestamp`, `expires` ) FROM {$wpdb->wc_reserved_stock} WHERE `order_id` = %d",
				$order->get_id()
			)
		);

		return null === $minutes ? null : (int) $minutes;
	}

	public function test_get_raw_order_transaction_fraud_flags_keeps_flags_without_transaction_id(): void {
		$charge_id = 'ch_failed_charge';
		$order     = WC_Helper_Order::create_order();
		$order->update_meta_data(
			WC_Stripe_Order_Helper::STRIPE_CHARGE_FRAUD_FLAGS_META_NAME,
			wp_json_encode(
				[
					'charge_id'     => $charge_id,
					'fraud_details' => [ 'stripe_report' => 'fraudulent' ],
				]
			)
		);
		$order->save();

		$flags = $this->helper->get_order_transaction_fraud_and_risk_flags( $order );
		$this->assertSame( $charge_id, $flags->get_charge_id() );
		$this->assertSame( 'fraudulent', $flags->get_stripe_risk_report() );
	}

	/**
	 * @dataProvider provide_additional_fraud_and_risk_fields
	 * @param array $fields Additional charge fields received from Stripe.
	 */
	public function test_set_order_transaction_fraud_flags_preserves_additional_fields( array $fields ): void {
		$order     = WC_Helper_Order::create_order();
		$charge_id = 'ch_additional_risk_fields';
		$charge    = (object) array_merge( [ 'id' => $charge_id ], $fields );
		$order->set_transaction_id( $charge_id );

		$this->helper->set_order_transaction_fraud_flags( $order, $charge );

		$flags = $this->helper->get_order_transaction_fraud_and_risk_flags( wc_get_order( $order->get_id() ), $charge_id );
		$this->assertInstanceOf( WC_Stripe_Fraud_Risk_Result::class, $flags );
		$this->assertSame( $charge_id, $flags->get_charge_id() );
		$this->assertNull( $flags->get_event_api_version() );
		$this->assert_fraud_and_risk_fields_preserved( $fields, $flags );
		$this->assertFalse( $flags->has_adverse_fraud_and_risk_flags() );
	}

	public function provide_additional_fraud_and_risk_fields(): array {
		return [
			'outcome details and review ID' => [
				[
					'outcome' => (object) [
						'risk_level'           => 'normal',
						'risk_score'           => 32,
						'type'                 => 'issuer_declined',
						'reason'               => 'generic_decline',
						'rule'                 => 'rule_test',
						'seller_message'       => 'The bank declined the payment.',
						'network_status'       => 'declined_by_network',
						'advice_code'          => 'do_not_try_again',
						'network_advice_code'  => '03',
						'network_decline_code' => '05',
					],
					'review'  => 'prv_test',
				],
			],
			'expanded rule and review'      => [
				[
					'outcome' => (object) [
						'rule' => (object) [
							'id'        => 'rule_test',
							'action'    => 'allow',
							'predicate' => ':risk_level: = \'normal\'',
						],
					],
					'review'  => (object) [
						'id'   => 'prv_test',
						'open' => false,
					],
				],
			],
			'nullable fields'               => [
				[
					'outcome' => (object) [
						'rule'                 => null,
						'seller_message'       => null,
						'network_status'       => null,
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
					],
					'review'  => null,
				],
			],
			'optional fields absent'        => [ [] ],
		];
	}

	/**
	 * @dataProvider provide_charge_fraud_and_risk_fields
	 * @param array $fields Charge fields from the fraud and risk webhook payloads.
	 * @param bool  $has_risk Whether the snapshot contains a risk indicator.
	 */
	public function test_set_order_transaction_fraud_flags_preserves_webhook_fields( array $fields, bool $has_risk ): void {
		$order  = WC_Helper_Order::create_order();
		$charge = (object) array_merge( [ 'id' => 'ch_webhook_risk_fields' ], $fields );
		$order->set_transaction_id( $charge->id );

		$this->helper->set_order_transaction_fraud_flags( $order, $charge );

		$order = wc_get_order( $order->get_id() );
		$flags = $this->helper->get_order_transaction_fraud_and_risk_flags( $order );
		$this->assertInstanceOf( WC_Stripe_Fraud_Risk_Result::class, $flags );
		$this->assertSame( $charge->id, $flags->get_charge_id() );
		$this->assertNull( $flags->get_event_api_version() );
		$this->assert_fraud_and_risk_fields_preserved( $fields, $flags );
		$this->assertEquals( $has_risk, $flags->has_adverse_fraud_and_risk_flags() );
	}

	public function provide_charge_fraud_and_risk_fields(): array {
		return [
			'highest risk, score 79'  => [
				[
					'outcome'                => (object) [
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
						'network_status'       => 'not_sent_to_network',
						'reason'               => 'highest_risk_level',
						'risk_level'           => 'highest',
						'risk_score'           => 79,
						'rule'                 => 'block_if_high_risk',
						'seller_message'       => 'Stripe blocked this payment as too risky.',
						'type'                 => 'blocked',
					],
					'fraud_details'          => (object) [
						'stripe_report' => 'fraudulent',
					],
					'review'                 => null,
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'address_line1_check'       => 'unavailable',
								'address_postal_code_check' => 'unavailable',
								'cvc_check'                 => 'unavailable',
							],
							'three_d_secure' => null,
						],
					],
				],
				true,
			],
			'highest risk, score 82'  => [
				[
					'outcome'                => (object) [
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
						'network_status'       => 'not_sent_to_network',
						'reason'               => 'highest_risk_level',
						'risk_level'           => 'highest',
						'risk_score'           => 82,
						'rule'                 => 'block_if_high_risk',
						'seller_message'       => 'Stripe blocked this payment as too risky.',
						'type'                 => 'blocked',
					],
					'fraud_details'          => (object) [
						'stripe_report' => 'fraudulent',
					],
					'review'                 => null,
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'address_line1_check'       => 'unavailable',
								'address_postal_code_check' => 'unavailable',
								'cvc_check'                 => 'unavailable',
							],
							'three_d_secure' => null,
						],
					],
				],
				true,
			],
			'highest risk, score 90'  => [
				[
					'outcome'                => (object) [
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
						'network_status'       => 'not_sent_to_network',
						'reason'               => 'highest_risk_level',
						'risk_level'           => 'highest',
						'risk_score'           => 90,
						'rule'                 => 'block_if_high_risk',
						'seller_message'       => 'Stripe blocked this payment as too risky.',
						'type'                 => 'blocked',
					],
					'fraud_details'          => (object) [
						'stripe_report' => 'fraudulent',
					],
					'review'                 => null,
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'address_line1_check'       => 'unavailable',
								'address_postal_code_check' => 'unavailable',
								'cvc_check'                 => 'unavailable',
							],
							'three_d_secure' => null,
						],
					],
				],
				true,
			],
			'elevated risk, score 68' => [
				[
					'outcome'                => (object) [
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
						'network_status'       => 'approved_by_network',
						'reason'               => null,
						'risk_level'           => 'elevated',
						'risk_score'           => 68,
						'seller_message'       => 'Payment complete.',
						'type'                 => 'authorized',
					],
					'fraud_details'          => (object) [],
					'review'                 => null,
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'address_line1_check'       => 'pass',
								'address_postal_code_check' => 'pass',
								'cvc_check'                 => 'fail',
							],
							'three_d_secure' => null,
						],
					],
				],
				true,
			],
			'elevated risk, score 69' => [
				[
					'outcome'                => (object) [
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
						'network_status'       => 'approved_by_network',
						'reason'               => null,
						'risk_level'           => 'elevated',
						'risk_score'           => 69,
						'seller_message'       => 'Payment complete.',
						'type'                 => 'authorized',
					],
					'fraud_details'          => (object) [],
					'review'                 => null,
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'address_line1_check'       => 'pass',
								'address_postal_code_check' => 'fail',
								'cvc_check'                 => 'pass',
							],
							'three_d_secure' => null,
						],
					],
				],
				true,
			],
			'elevated risk, score 70' => [
				[
					'outcome'                => (object) [
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
						'network_status'       => 'approved_by_network',
						'reason'               => null,
						'risk_level'           => 'elevated',
						'risk_score'           => 70,
						'seller_message'       => 'Payment complete.',
						'type'                 => 'authorized',
					],
					'fraud_details'          => (object) [],
					'review'                 => null,
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'address_line1_check'       => 'pass',
								'address_postal_code_check' => 'pass',
								'cvc_check'                 => 'pass',
							],
							'three_d_secure' => null,
						],
					],
				],
				true,
			],
			'normal risk, score 11'   => [
				[
					'outcome'                => (object) [
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
						'network_status'       => 'approved_by_network',
						'reason'               => null,
						'risk_level'           => 'normal',
						'risk_score'           => 11,
						'seller_message'       => 'Payment complete.',
						'type'                 => 'authorized',
					],
					'fraud_details'          => (object) [],
					'review'                 => null,
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'address_line1_check'       => 'unavailable',
								'address_postal_code_check' => 'unavailable',
								'cvc_check'                 => 'pass',
							],
							'three_d_secure' => null,
						],
					],
				],
				false,
			],
			'normal risk, score 16'   => [
				[
					'outcome'                => (object) [
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
						'network_status'       => 'approved_by_network',
						'reason'               => null,
						'risk_level'           => 'normal',
						'risk_score'           => 16,
						'seller_message'       => 'Payment complete.',
						'type'                 => 'authorized',
					],
					'fraud_details'          => (object) [],
					'review'                 => null,
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'address_line1_check'       => 'fail',
								'address_postal_code_check' => 'fail',
								'cvc_check'                 => 'pass',
							],
							'three_d_secure' => null,
						],
					],
				],
				true,
			],
			'normal risk, score 23'   => [
				[
					'outcome'                => (object) [
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
						'network_status'       => 'approved_by_network',
						'reason'               => null,
						'risk_level'           => 'normal',
						'risk_score'           => 23,
						'seller_message'       => 'Payment complete.',
						'type'                 => 'authorized',
					],
					'fraud_details'          => (object) [],
					'review'                 => null,
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'address_line1_check'       => 'pass',
								'address_postal_code_check' => 'pass',
								'cvc_check'                 => 'pass',
							],
							'three_d_secure' => null,
						],
					],
				],
				false,
			],
			'normal risk, score 26'   => [
				[
					'outcome'                => (object) [
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
						'network_status'       => 'approved_by_network',
						'reason'               => null,
						'risk_level'           => 'normal',
						'risk_score'           => 26,
						'seller_message'       => 'Payment complete.',
						'type'                 => 'authorized',
					],
					'fraud_details'          => (object) [],
					'review'                 => null,
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'address_line1_check'       => 'pass',
								'address_postal_code_check' => 'pass',
								'cvc_check'                 => 'pass',
							],
							'three_d_secure' => (object) [
								'authentication_flow'           => 'challenge',
								'electronic_commerce_indicator' => '05',
								'exemption_indicator'           => null,
								'result'                        => 'authenticated',
								'result_reason'                 => null,
								'transaction_id'                => 'f46269a3-13c7-4378-96f9-473fba3a4435',
								'version'                       => '2.1.0',
							],
						],
					],
				],
				false,
			],
			'normal risk, score 39'   => [
				[
					'outcome'                => (object) [
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
						'network_status'       => 'approved_by_network',
						'reason'               => null,
						'risk_level'           => 'normal',
						'risk_score'           => 39,
						'seller_message'       => 'Payment complete.',
						'type'                 => 'authorized',
					],
					'fraud_details'          => (object) [],
					'review'                 => null,
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'address_line1_check'       => 'pass',
								'address_postal_code_check' => 'pass',
								'cvc_check'                 => 'pass',
							],
							'three_d_secure' => null,
						],
					],
				],
				false,
			],
			'normal risk, score 44'   => [
				[
					'outcome'                => (object) [
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
						'network_status'       => 'approved_by_network',
						'reason'               => null,
						'risk_level'           => 'normal',
						'risk_score'           => 44,
						'seller_message'       => 'Payment complete.',
						'type'                 => 'authorized',
					],
					'fraud_details'          => (object) [],
					'review'                 => null,
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'address_line1_check'       => 'pass',
								'address_postal_code_check' => 'fail',
								'cvc_check'                 => 'pass',
							],
							'three_d_secure' => null,
						],
					],
				],
				true,
			],
			'normal risk, score 46'   => [
				[
					'outcome'                => (object) [
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
						'network_status'       => 'approved_by_network',
						'reason'               => null,
						'risk_level'           => 'normal',
						'risk_score'           => 46,
						'seller_message'       => 'Payment complete.',
						'type'                 => 'authorized',
					],
					'fraud_details'          => (object) [],
					'review'                 => null,
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'address_line1_check'       => 'pass',
								'address_postal_code_check' => 'pass',
								'cvc_check'                 => 'pass',
							],
							'three_d_secure' => null,
						],
					],
				],
				false,
			],
			'normal risk, score 54'   => [
				[
					'outcome'                => (object) [
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
						'network_status'       => 'approved_by_network',
						'reason'               => null,
						'risk_level'           => 'normal',
						'risk_score'           => 54,
						'seller_message'       => 'Payment complete.',
						'type'                 => 'authorized',
					],
					'fraud_details'          => (object) [],
					'review'                 => null,
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'address_line1_check'       => 'pass',
								'address_postal_code_check' => 'pass',
								'cvc_check'                 => 'fail',
							],
							'three_d_secure' => null,
						],
					],
				],
				true,
			],
			'normal risk, score 62'   => [
				[
					'outcome'                => (object) [
						'advice_code'          => null,
						'network_advice_code'  => null,
						'network_decline_code' => null,
						'network_status'       => 'approved_by_network',
						'reason'               => null,
						'risk_level'           => 'normal',
						'risk_score'           => 62,
						'seller_message'       => 'Payment complete.',
						'type'                 => 'authorized',
					],
					'fraud_details'          => (object) [],
					'review'                 => null,
					'payment_method_details' => (object) [
						'card' => (object) [
							'checks'         => (object) [
								'address_line1_check'       => 'pass',
								'address_postal_code_check' => 'pass',
								'cvc_check'                 => 'pass',
							],
							'three_d_secure' => null,
						],
					],
				],
				false,
			],
		];
	}

	private function assert_fraud_and_risk_fields_preserved( array $fields, WC_Stripe_Fraud_Risk_Result $flags ): void {
		foreach ( $fields as $field => $expected ) {
			if ( 'outcome' === $field && is_object( $expected ) ) {
				$property = new ReflectionProperty( $flags, 'outcome' );
				$property->setAccessible( true );

				$outcome = $property->getValue( $flags );
				foreach ( $expected as $outcome_field => $value ) {
					$this->assertEquals( $value, $outcome->$outcome_field );
				}
			} else {
				$getter = 'get_' . $field;
				if ( 'fraud_details' === $field ) {
					$property = new ReflectionProperty( $flags, 'fraud_details' );
					$property->setAccessible( true );

					$field_value = $property->getValue( $flags );
				} else {
					$field_value = $flags->$getter();
				}
				$this->assertEquals( $expected, $field_value );
			}
		}
	}

	public function test_set_order_transaction_fraud_flags_preserves_metadata_when_serialization_fails(): void {
		$order     = WC_Helper_Order::create_order();
		$charge_id = 'ch_serialization_failure';
		$order->set_transaction_id( $charge_id );

		$charge = (object) [
			'id'      => $charge_id,
			'outcome' => (object) [ 'risk_level' => 'highest' ],
		];
		$this->helper->set_order_transaction_fraud_flags( $order, $charge, '2020-08-27' );
		$previous_meta = $order->get_meta( WC_Stripe_Order_Helper::STRIPE_CHARGE_FRAUD_FLAGS_META_NAME, true );

		$charge->fraud_details         = new stdClass();
		$charge->fraud_details->report = $charge->fraud_details;
		$this->helper->set_order_transaction_fraud_flags( $order, $charge );

		$this->assertSame( $previous_meta, $order->get_meta( WC_Stripe_Order_Helper::STRIPE_CHARGE_FRAUD_FLAGS_META_NAME, true ) );
		$this->assertSame( $previous_meta, wc_get_order( $order->get_id() )->get_meta( WC_Stripe_Order_Helper::STRIPE_CHARGE_FRAUD_FLAGS_META_NAME, true ) );
	}

	public function test_get_order_transaction_fraud_and_risk_flags_restores_legacy_metadata_without_charge_id(): void {
		$order     = WC_Helper_Order::create_order();
		$charge_id = 'ch_legacy_fraud_flags';
		$order->set_transaction_id( $charge_id );
		$metadata = '{"fraud_details":{"stripe_report":"fraudulent"}}';
		$order->update_meta_data( WC_Stripe_Order_Helper::STRIPE_CHARGE_FRAUD_FLAGS_META_NAME, $metadata );
		$order->save();

		$flags = $this->helper->get_order_transaction_fraud_and_risk_flags( $order );

		$this->assertInstanceOf( WC_Stripe_Fraud_Risk_Result::class, $flags );
		$this->assertFalse( $flags->has_charge_id() );
		$this->assertFalse( $flags->has_event_api_version() );
		$this->assertSame( 'fraudulent', $flags->get_stripe_risk_report() );
		$this->assertEquals( true, $flags->has_adverse_fraud_and_risk_flags() );
		$this->assertSame( $metadata, $order->get_meta( WC_Stripe_Order_Helper::STRIPE_CHARGE_FRAUD_FLAGS_META_NAME, true ) );
	}

	public function test_get_order_transaction_fraud_and_risk_flags_history_returns_valid_results(): void {
		$order  = WC_Helper_Order::create_order();
		$prefix = WC_Stripe_Order_Helper::STRIPE_CHARGE_FRAUD_FLAGS_META_NAME;
		$key    = $prefix . '_ch_previous';

		$order->add_meta_data( 'unrelated_' . $prefix, 'ignore' );
		$this->assertSame( [], $this->helper->get_order_transaction_fraud_and_risk_flags_history( $order ) );

		$order->add_meta_data( $prefix, '{"charge_id":"ch_current"}' );
		$order->add_meta_data( $key, 'invalid JSON' );
		$order->add_meta_data( $key, '{"charge_id":"ch_previous","outcome":{"risk_level":"highest"}}' );
		$order->add_meta_data( $key, [ 'charge_id' => 'ch_not_json' ] );
		$order->add_meta_data( $key, '{"charge_id":"ch_previous","review":"prv_123"}' );
		$order->save();

		$history = $this->helper->get_order_transaction_fraud_and_risk_flags_history( wc_get_order( $order->get_id() ) );

		$this->assertCount( 3, $history );
		$this->assertInstanceOf( WC_Stripe_Fraud_Risk_Result::class, $history[0] );
		$this->assertSame( 'ch_current', $history[0]->get_charge_id() );
		$this->assertSame( 'highest', $history[1]->get_risk_level() );
		$this->assertSame( 'prv_123', $history[2]->get_review() );
	}

	public function test_get_order_transaction_fraud_and_risk_flags_history() {
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order        = WC_Helper_Order::create_order();
		$pi_id_1      = 'pi_test_1';
		$pi_id_2      = 'pi_test_2';

		$charge1_1 = (object) [
			'id'             => 'ch_test_1_1',
			'created'        => 1679090539,
			'payment_intent' => $pi_id_1,
		];

		$charge1_2 = (object) [
			'id'             => 'ch_test_1_2',
			'created'        => 1679090540,
			'payment_intent' => $pi_id_1,
		];

		$charge2_1 = (object) [
			'id'             => 'ch_test_2_1',
			'created'        => 1679090541,
			'payment_intent' => $pi_id_2,
		];

		$charge2_2 = (object) [
			'id'             => 'ch_test_2_2',
			'created'        => 1679090542,
			'payment_intent' => $pi_id_2,
		];

		$order_helper->update_stripe_intent_id( $order, $pi_id_1 );
		$order->set_transaction_id( $charge1_1 );
		$order_helper->set_order_transaction_fraud_flags( $order, $charge1_1 );
		$order->set_transaction_id( $charge1_2 );
		$order_helper->set_order_transaction_fraud_flags( $order, $charge1_2 );

		$order_helper->update_stripe_intent_id( $order, $pi_id_2 );
		$order->set_transaction_id( $charge2_1 );
		$order_helper->set_order_transaction_fraud_flags( $order, $charge2_1 );
		$order->set_transaction_id( $charge2_2 );
		$order_helper->set_order_transaction_fraud_flags( $order, $charge2_2 );

		$history = $order_helper->get_order_transaction_fraud_and_risk_flags_history( $order );

		$this->assertEquals( 4, count( $history ) );

		$this->assertEquals( 'ch_test_2_2', $history[0]->get_charge_id() );
		$this->assertEquals( 'ch_test_2_1', $history[1]->get_charge_id() );
		$this->assertEquals( 'ch_test_1_2', $history[2]->get_charge_id() );
		$this->assertEquals( 'ch_test_1_1', $history[3]->get_charge_id() );
		$var = 'break';
	}
}
