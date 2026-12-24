<?php

use Automattic\WooCommerce\Enums\OrderStatus;

/**
 * Tests for WC_Stripe_Duplicate_Payment_Prevention.
 *
 * @package WooCommerce/Stripe/WC_Stripe_Duplicate_Payment_Prevention
 */
class WC_Stripe_Duplicate_Payment_Prevention_Test extends WP_UnitTestCase {

	private const CART_HASH = 'cart-hash-abc';
	private const EMAIL     = 'shopper@example.com';

	/**
	 * Removes any window filter and paid-cart record left by a test.
	 */
	public function tear_down() {
		remove_all_filters( 'wc_stripe_duplicate_charge_detection_window' );
		WC_Stripe_Test_Helper::forget_database_cache_entries( 'paid_cart_' );
		parent::tear_down();
	}

	/**
	 * The detection window defaults to two minutes and honours the filter, clamped to a
	 * non-negative value.
	 *
	 * @param mixed $filtered  The value a filter returns, or null to leave the default.
	 * @param int   $expected  The expected window.
	 * @dataProvider provide_detection_windows
	 */
	public function test_get_detection_window( $filtered, int $expected ): void {
		if ( null !== $filtered ) {
			add_filter(
				'wc_stripe_duplicate_charge_detection_window',
				static function () use ( $filtered ) {
					return $filtered;
				}
			);
		}

		$method = new ReflectionMethod( WC_Stripe_Duplicate_Payment_Prevention::class, 'get_detection_window' );
		$method->setAccessible( true );
		$this->assertSame( $expected, $method->invoke( null ) );
	}

	/**
	 * Data provider for test_get_detection_window.
	 *
	 * @return array
	 */
	public function provide_detection_windows(): array {
		return [
			'default'            => [ null, 120 ],
			'custom window'      => [ 300, 300 ],
			'disabled with zero' => [ 0, 0 ],
			'negative clamped'   => [ -10, 0 ],
		];
	}

	/**
	 * The cart key is stable for two submissions of the same cart by the same shopper, distinct
	 * for a different shopper, and empty when the guard cannot apply.
	 */
	public function test_get_cart_key_matches_resubmits_and_excludes_others(): void {
		$first  = $this->make_order( self::CART_HASH, self::EMAIL );
		$resend = $this->make_order( self::CART_HASH, self::EMAIL );
		$other  = $this->make_order( self::CART_HASH, 'someone-else@example.com' );

		$key = WC_Stripe_Duplicate_Payment_Prevention::get_cart_key( $first );

		$this->assertNotSame( '', $key );
		$this->assertSame( $key, WC_Stripe_Duplicate_Payment_Prevention::get_cart_key( $resend ), 'A resubmit of the same cart shares the key.' );
		$this->assertNotSame( $key, WC_Stripe_Duplicate_Payment_Prevention::get_cart_key( $other ), 'A different shopper does not collide.' );
	}

	/**
	 * The cart key is empty when the guard cannot apply.
	 *
	 * @param string $cart_hash The order cart hash.
	 * @param string $email     The order billing email.
	 * @param bool   $disable   Whether to disable the window via the filter.
	 * @dataProvider provide_unkeyable_orders
	 */
	public function test_get_cart_key_returns_empty_when_not_applicable( string $cart_hash, string $email, bool $disable ): void {
		if ( $disable ) {
			add_filter( 'wc_stripe_duplicate_charge_detection_window', '__return_zero' );
		}

		$order = $this->make_order( $cart_hash, $email );

		$this->assertSame( '', WC_Stripe_Duplicate_Payment_Prevention::get_cart_key( $order ) );
	}

	/**
	 * Data provider for test_get_cart_key_returns_empty_when_not_applicable.
	 *
	 * @return array
	 */
	public function provide_unkeyable_orders(): array {
		return [
			'no cart hash'     => [ '', self::EMAIL, false ],
			'no billing email' => [ self::CART_HASH, '', false ],
			'window disabled'  => [ self::CART_HASH, self::EMAIL, true ],
		];
	}

	/**
	 * Email and total changes must not give the same shopper's basket a different key or lock,
	 * while another shopper or basket must remain independent.
	 *
	 * @dataProvider provide_checkout_identity_changes
	 * @param array $changes Changes made before the next checkout attempt.
	 * @param bool  $matches Whether the attempt belongs to the same shopper and basket.
	 */
	public function test_checkout_identity_matches_only_the_same_shopper_and_items( array $changes, bool $matches ): void {
		$original_session         = WC()->session;
		$first_values             = [
			'customer' => 0,
			'session'  => 't_guest_a',
			'email'    => self::EMAIL,
			'hash'     => self::CART_HASH,
			'currency' => 'USD',
			'items'    => [
				'customization-a' => [ 'quantity' => 1 ],
				'variation-b'     => [ 'quantity' => 2 ],
			],
		];
		$first_values['customer'] = $changes['first_customer'] ?? 0;
		$keys                     = [];
		try {
			foreach ( [ $first_values, array_merge( $first_values, $changes ) ] as $values ) {
				$this->set_session_customer_id( $values['session'] );
				$order = $this->make_order( $values['hash'], $values['email'] );
				$order->set_customer_id( $values['customer'] );
				$order->set_currency( $values['currency'] );
				$order->save();
				$cart = $this->createMock( WC_Cart::class );
				$cart->method( 'get_cart' )->willReturn( $values['items'] );
				$keys[] = WC_Stripe_Duplicate_Payment_Prevention::prepare_cart_key( $order, $cart );
			}
		} finally {
			WC()->session = $original_session;
		}

		$this->assertNotSame( '', $keys[0] );
		$this->assertSame( $matches, $keys[0] === $keys[1] );
		$owner = WC_Stripe_Duplicate_Payment_Prevention::acquire_lock( $keys[0] );
		$other = WC_Stripe_Duplicate_Payment_Prevention::acquire_lock( $keys[1] );
		try {
			$this->assertSame( $matches, null === $other, 'Matching retries must contend for the same lock.' );
		} finally {
			WC_Stripe_Duplicate_Payment_Prevention::release_lock( $keys[0], $owner );
			if ( null !== $other ) {
				WC_Stripe_Duplicate_Payment_Prevention::release_lock( $keys[1], $other );
			}
		}
	}

	/**
	 * Data provider for test_checkout_identity_matches_only_the_same_shopper_and_items.
	 *
	 * @return array
	 */
	public function provide_checkout_identity_changes(): array {
		return [
			'email correction'       => [ [ 'email' => 'corrected@example.com' ], true ],
			'total and email change' => [
				[
					'hash'  => 'recalculated-cart',
					'email' => 'corrected@example.com',
				],
				true,
			],
			'line totals change'     => [
				[
					'items' => [
						'customization-a' => [
							'quantity'   => 1,
							'line_total' => 42,
						],
						'variation-b'     => [
							'quantity' => 2,
							'line_tax' => 3,
						],
					],
				],
				true,
			],
			'item order changes'     => [
				[
					'items' => [
						'variation-b'     => [ 'quantity' => 2 ],
						'customization-a' => [ 'quantity' => 1 ],
					],
				],
				true,
			],
			'other guest'            => [ [ 'session' => 't_guest_b' ], false ],
			'other customer'         => [
				[
					'first_customer' => 7,
					'customer'       => 8,
				],
				false,
			],
			'customer email change'  => [
				[
					'first_customer' => 7,
					'email'          => 'corrected@example.com',
				],
				true,
			],
			'customer other session' => [
				[
					'first_customer' => 7,
					'session'        => 'another-session',
				],
				true,
			],
			'quantity change'        => [
				[
					'items' => [
						'customization-a' => [ 'quantity' => 2 ],
						'variation-b'     => [ 'quantity' => 2 ],
					],
				],
				false,
			],
			'customization change'   => [
				[
					'items' => [
						'customization-c' => [ 'quantity' => 1 ],
						'variation-b'     => [ 'quantity' => 2 ],
					],
				],
				false,
			],
			'currency change'        => [ [ 'currency' => 'EUR' ], false ],
		];
	}

	/**
	 * A snapshot must survive sessionless payment recording so only the paying guest can retry
	 * and confirmation can still clear the record.
	 */
	public function test_checkout_snapshot_survives_sessionless_payment_and_confirmation_cleanup(): void {
		$original_session = WC()->session;
		$cart             = $this->createMock( WC_Cart::class );
		$cart->method( 'get_cart' )->willReturn( [ 'configured-item' => [ 'quantity' => 1 ] ] );
		try {
			$this->set_session_customer_id( 't_guest_a' );
			$paid = $this->make_order( self::CART_HASH, self::EMAIL );
			$key  = WC_Stripe_Duplicate_Payment_Prevention::prepare_cart_key( $paid, $cart );
			$this->set_session_customer_id( '' );
			$paid->payment_complete( 'ch_paid' );
			$paid = wc_get_order( $paid->get_id() );
			$this->assertSame( $key, WC_Stripe_Duplicate_Payment_Prevention::get_cart_key( $paid ) );
			$this->assertSame( wp_hash( 't_guest_a' ), $paid->get_meta( '_stripe_duplicate_payment_context' )['session'] );
			WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( $paid );

			$this->set_session_customer_id( 't_guest_a' );
			$resend = $this->make_order( 'changed-total', 'corrected@example.com' );
			WC_Stripe_Duplicate_Payment_Prevention::prepare_cart_key( $resend, $cart );
			$this->assertSame( $paid->get_id(), WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( $resend )->get_id() );
			$this->assertTrue( WC_Stripe_Duplicate_Payment_Prevention::is_paid_by_current_shopper( $resend ) );
			$this->set_session_customer_id( 't_guest_b' );
			$this->assertFalse( WC_Stripe_Duplicate_Payment_Prevention::is_paid_by_current_shopper( $resend ) );

			$clear = new ReflectionMethod( WC_Stripe_Duplicate_Payment_Prevention::class, 'clear_paid_record' );
			$clear->setAccessible( true );
			$clear->invoke( null, $paid );
			$this->assertNull( WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( $resend ) );
		} finally {
			WC()->session = $original_session;
		}
	}

	/**
	 * Guests without a session retain the legacy key, while a zero window disables both keys.
	 */
	public function test_checkout_without_guest_session_keeps_legacy_key_and_honors_disabled_guard(): void {
		$original_session = WC()->session;
		$cart             = $this->createMock( WC_Cart::class );
		$cart->method( 'get_cart' )->willReturn( [ 'configured-item' => [ 'quantity' => 1 ] ] );
		$order = $this->make_order( self::CART_HASH, self::EMAIL );
		$key   = WC_Stripe_Duplicate_Payment_Prevention::get_cart_key( $order );
		try {
			$this->set_session_customer_id( '' );
			$this->assertSame( $key, WC_Stripe_Duplicate_Payment_Prevention::prepare_cart_key( $order, $cart ) );
			$this->set_session_customer_id( 't_guest_a' );
			$this->assertNotSame( $key, WC_Stripe_Duplicate_Payment_Prevention::prepare_cart_key( $order, $cart ) );
			add_filter( 'wc_stripe_duplicate_charge_detection_window', '__return_zero' );
			$this->assertSame( '', WC_Stripe_Duplicate_Payment_Prevention::prepare_cart_key( $order, $cart ) );
			$this->assertSame( '', WC_Stripe_Duplicate_Payment_Prevention::get_cart_key( $order ) );
		} finally {
			WC()->session = $original_session;
		}
	}

	/**
	 * A paid cart is recorded and returned for a later submission of the same cart, and never for
	 * the same order that was recorded.
	 */
	public function test_record_and_get_recent_paid_order(): void {
		$paid = $this->make_paid_order( self::CART_HASH, self::EMAIL );

		WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( $paid );

		$resend = $this->make_order( self::CART_HASH, self::EMAIL );
		$found  = WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( $resend );

		$this->assertInstanceOf( WC_Order::class, $found );
		$this->assertSame( $paid->get_id(), $found->get_id() );

		$this->assertNull(
			WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( $paid ),
			'The recorded order must not match against itself.'
		);
	}

	/**
	 * Only the shopper who paid may be sent to the paid order. Guests share a cart key when the
	 * email and cart match, so a guest must also be in the session that paid; a logged-in
	 * customer is already scoped by customer ID.
	 *
	 * @param string $paid_session    WC session customer ID when the order was paid ('' for none).
	 * @param string $current_session WC session customer ID of the resubmit ('' for none).
	 * @param int    $customer_id     Customer ID on both orders.
	 * @param bool   $expected        Whether the resubmit counts as the same shopper.
	 * @dataProvider provide_paying_shoppers
	 */
	public function test_is_paid_by_current_shopper( string $paid_session, string $current_session, int $customer_id, bool $expected ): void {
		$original_session = WC()->session;

		try {
			$paid = $this->make_order( self::CART_HASH, self::EMAIL );
			$paid->set_customer_id( $customer_id );
			$paid->payment_complete();

			$this->set_session_customer_id( $paid_session );
			WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( wc_get_order( $paid->get_id() ) );

			$resend = $this->make_order( self::CART_HASH, self::EMAIL );
			$resend->set_customer_id( $customer_id );
			$resend->save();

			$this->set_session_customer_id( $current_session );
			$this->assertSame( $expected, WC_Stripe_Duplicate_Payment_Prevention::is_paid_by_current_shopper( $resend ) );
		} finally {
			WC()->session = $original_session;
		}
	}

	/**
	 * Data provider for test_is_paid_by_current_shopper.
	 *
	 * @return array
	 */
	public function provide_paying_shoppers(): array {
		return [
			'guest in the same session'             => [ 't_guest_a', 't_guest_a', 0, true ],
			'guest in another session'              => [ 't_guest_a', 't_guest_b', 0, false ],
			'guest, paid without a session'         => [ '', 't_guest_a', 0, false ],
			'guest, resubmit without a session'     => [ 't_guest_a', '', 0, false ],
			'guest, no session on either side'      => [ '', '', 0, false ],
			'logged-in customer in another session' => [ 't_guest_a', 't_guest_b', 7, true ],
		];
	}

	/**
	 * A later sessionless write for the same order (for example from the webhook handler) must not
	 * overwrite the browser session the first write stored, so a guest's resubmit is still matched.
	 */
	public function test_record_paid_order_keeps_the_first_write_session(): void {
		$original_session = WC()->session;

		try {
			$paid = $this->make_order( self::CART_HASH, self::EMAIL );
			$paid->payment_complete();
			$paid = wc_get_order( $paid->get_id() );

			$this->set_session_customer_id( 't_guest_a' );
			WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( $paid );

			$this->set_session_customer_id( '' );
			WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( $paid );

			$resend = $this->make_order( self::CART_HASH, self::EMAIL );
			$this->set_session_customer_id( 't_guest_a' );
			$this->assertTrue( WC_Stripe_Duplicate_Payment_Prevention::is_paid_by_current_shopper( $resend ) );
		} finally {
			WC()->session = $original_session;
		}
	}

	/**
	 * Sets the WC session customer ID, or removes the session when empty.
	 *
	 * @param string $customer_id The session customer ID.
	 * @return void
	 */
	private function set_session_customer_id( string $customer_id ): void {
		if ( '' === $customer_id ) {
			WC()->session = null;
			return;
		}

		$session    = new WC_Session_Handler();
		$reflection = new ReflectionClass( $session );
		$property   = $reflection->getProperty( '_customer_id' );
		$property->setAccessible( true );
		$property->setValue( $session, $customer_id );
		WC()->session = $session;
	}

	/**
	 * An unpaid order is never recorded, so a resubmit is not blocked.
	 */
	public function test_record_paid_order_ignores_unpaid_order(): void {
		$unpaid = $this->make_order( self::CART_HASH, self::EMAIL );

		WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( $unpaid );

		$resend = $this->make_order( self::CART_HASH, self::EMAIL );
		$this->assertNull( WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( $resend ) );
	}

	/**
	 * An authorized charge (manual capture) puts the order on-hold with the charge ID but no paid
	 * date, and must block a resubmit like a captured one. An on-hold order with no charge, such
	 * as BACS, must not.
	 *
	 * @param string $transaction_id The transaction ID on the on-hold order.
	 * @param bool   $expected       Whether a resubmit is blocked.
	 *
	 * @dataProvider provide_on_hold_orders
	 *
	 * @return void
	 */
	public function test_on_hold_order_blocks_resubmit_only_when_charged( string $transaction_id, bool $expected ): void {
		$authorized = $this->make_order( self::CART_HASH, self::EMAIL );
		$authorized->set_transaction_id( $transaction_id );
		$authorized->set_status( OrderStatus::ON_HOLD );
		$authorized->save();
		$this->assertNull( $authorized->get_date_paid(), 'On-hold must not set a paid date for this test to mean anything.' );

		WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( $authorized );

		$found = WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( $this->make_order( self::CART_HASH, self::EMAIL ) );
		if ( $expected ) {
			$this->assertInstanceOf( WC_Order::class, $found );
			$this->assertSame( $authorized->get_id(), $found->get_id() );
		} else {
			$this->assertNull( $found );
		}
	}

	/**
	 * Data provider for test_on_hold_order_blocks_resubmit_only_when_charged.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function provide_on_hold_orders(): array {
		return [
			'authorized charge'  => [ 'ch_authorized', true ],
			'no charge, as BACS' => [ '', false ],
		];
	}

	/**
	 * A recorded order that later lost its paid standing (cancelled, refunded, pending, all of which
	 * keep date_paid) must not block a repurchase; a still-paid one must. A paid order later marked
	 * failed was still charged, so it blocks too.
	 *
	 * @param string $status   The status the recorded order ends in.
	 * @param bool   $expected Whether it should still be returned as a duplicate.
	 * @dataProvider provide_recorded_order_statuses
	 */
	public function test_get_recent_paid_order_respects_status( string $status, bool $expected ): void {
		$paid = $this->make_paid_order( self::CART_HASH, self::EMAIL );
		WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( $paid );

		$paid->set_status( $status );
		$paid->save();

		$resend = $this->make_order( self::CART_HASH, self::EMAIL );
		$found  = WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( $resend );

		if ( $expected ) {
			$this->assertInstanceOf( WC_Order::class, $found );
			$this->assertSame( $paid->get_id(), $found->get_id() );
		} else {
			$this->assertNull( $found );
		}
	}

	/**
	 * Data provider for test_get_recent_paid_order_respects_status.
	 *
	 * @return array
	 */
	public function provide_recorded_order_statuses(): array {
		return [
			'processing blocks' => [ OrderStatus::PROCESSING, true ],
			'completed blocks'  => [ OrderStatus::COMPLETED, true ],
			'on-hold blocks'    => [ OrderStatus::ON_HOLD, true ],
			'cancelled allows'  => [ OrderStatus::CANCELLED, false ],
			'refunded allows'   => [ OrderStatus::REFUNDED, false ],
			'failed blocks'     => [ OrderStatus::FAILED, true ],
			'pending allows'    => [ OrderStatus::PENDING, false ],
		];
	}

	/**
	 * The record is stored in the database, so it is still found after the object cache is flushed.
	 */
	public function test_record_survives_an_object_cache_flush(): void {
		$paid = $this->make_paid_order( self::CART_HASH, self::EMAIL );

		// With an external object cache, a transient lives only in that cache and is lost on eviction.
		$was_using_ext_cache = wp_using_ext_object_cache( true );
		try {
			WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( $paid );

			// A later request starts with no in-memory copy, and the object cache can drop entries
			// at any time: the record must still be read from the database.
			WC_Stripe_Test_Helper::forget_database_cache_entries( 'paid_cart_' );
			wp_cache_flush();

			$resend = $this->make_order( self::CART_HASH, self::EMAIL );
			$found  = WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( $resend );
		} finally {
			wp_using_ext_object_cache( $was_using_ext_cache );
		}

		$this->assertInstanceOf( WC_Order::class, $found );
		$this->assertSame( $paid->get_id(), $found->get_id() );
	}

	/**
	 * A record older than the detection window no longer matches.
	 */
	public function test_get_recent_paid_order_ignores_stale_record(): void {
		$paid = $this->make_paid_order( self::CART_HASH, self::EMAIL );
		$key  = WC_Stripe_Duplicate_Payment_Prevention::get_cart_key( $paid );

		// Seed a record whose paid_at is older than the window.
		$window = new ReflectionMethod( WC_Stripe_Duplicate_Payment_Prevention::class, 'get_detection_window' );
		$window->setAccessible( true );
		WC_Stripe_Database_Cache::set(
			'paid_cart_' . $key,
			[
				'order_id' => $paid->get_id(),
				'paid_at'  => time() - $window->invoke( null ) - 5,
			],
			HOUR_IN_SECONDS
		);

		$resend = $this->make_order( self::CART_HASH, self::EMAIL );
		$this->assertNull( WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( $resend ) );
	}

	/**
	 * Clearing the record stops it matching a later submission.
	 */
	public function test_clear_paid_record(): void {
		$paid = $this->make_paid_order( self::CART_HASH, self::EMAIL );
		WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( $paid );

		$clear = new ReflectionMethod( WC_Stripe_Duplicate_Payment_Prevention::class, 'clear_paid_record' );
		$clear->setAccessible( true );
		$clear->invoke( null, $paid );

		$resend = $this->make_order( self::CART_HASH, self::EMAIL );
		$this->assertNull( WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( $resend ) );
	}

	/**
	 * Through the order-received hook, only the recorded order's own received page clears the
	 * record. Another order that shares the cart key (a second order with the same cart and email,
	 * whether from a guest or the same logged-in customer) or a wrong order key leaves it in place.
	 *
	 * @param string $viewed_order       Which order the received page shows: 'recorded' or 'other'.
	 * @param bool   $is_valid_key       Whether the request carries the viewed order's key.
	 * @param int    $customer_id        The customer ID on every order (0 for guests).
	 * @param bool   $expect_still_found Whether a resubmit still finds the recorded order afterwards.
	 * @dataProvider provide_order_received_visits
	 */
	public function test_maybe_clear_duplicate_payment_record( string $viewed_order, bool $is_valid_key, int $customer_id, bool $expect_still_found ): void {
		$paid = $this->make_paid_order( self::CART_HASH, self::EMAIL, $customer_id );
		WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( $paid );

		if ( 'recorded' === $viewed_order ) {
			$shown = $paid;
		} else {
			$shown = $this->make_order( self::CART_HASH, self::EMAIL, $customer_id );
		}

		global $wp;
		add_filter( 'woocommerce_is_order_received_page', '__return_true' );
		$wp->query_vars['order-received'] = $shown->get_id();
		$_GET['key']                      = $is_valid_key ? $shown->get_order_key() : 'wc_order_wrong';
		try {
			WC_Stripe_Duplicate_Payment_Prevention::maybe_clear_duplicate_payment_record();
		} finally {
			remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
			unset( $wp->query_vars['order-received'], $_GET['key'] );
		}

		$resend = $this->make_order( self::CART_HASH, self::EMAIL, $customer_id );
		$found  = WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( $resend );

		if ( $expect_still_found ) {
			$this->assertInstanceOf( WC_Order::class, $found );
			$this->assertSame( $paid->get_id(), $found->get_id() );
		} else {
			$this->assertNull( $found );
		}
	}

	/**
	 * Data provider for test_maybe_clear_duplicate_payment_record.
	 *
	 * @return array
	 */
	public function provide_order_received_visits(): array {
		return [
			'other guest order, same cart and email' => [ 'other', true, 0, true ],
			'recorded order clears it'               => [ 'recorded', true, 0, false ],
			'wrong key does not clear'               => [ 'recorded', false, 0, true ],
			'same customer, own other order'         => [ 'other', true, 7, true ],
		];
	}

	/**
	 * The per-cart lock is exclusive: a second acquire fails until the first is released.
	 */
	public function test_lock_is_exclusive_until_released(): void {
		$order = $this->make_order( self::CART_HASH, self::EMAIL );
		$key   = WC_Stripe_Duplicate_Payment_Prevention::get_cart_key( $order );

		$owner = WC_Stripe_Duplicate_Payment_Prevention::acquire_lock( $key );
		$this->assertIsString( $owner );
		$this->assertNull( WC_Stripe_Duplicate_Payment_Prevention::acquire_lock( $key ), 'A held lock cannot be re-acquired.' );

		WC_Stripe_Duplicate_Payment_Prevention::release_lock( $key, $owner );
		$this->assertIsString( WC_Stripe_Duplicate_Payment_Prevention::acquire_lock( $key ), 'A released lock is free again.' );
	}

	/**
	 * The lock must outlive the charge retry loop (five 70-second API attempts plus backoff), or a
	 * concurrent resubmit could reclaim it mid-charge. Once past that, an abandoned lock is reclaimed.
	 *
	 * @dataProvider provide_lock_age
	 */
	public function test_lock_is_held_for_the_worst_case_charge_duration( int $age, bool $reclaimable ): void {
		$order = $this->make_order( self::CART_HASH, self::EMAIL );
		$key   = WC_Stripe_Duplicate_Payment_Prevention::get_cart_key( $order );

		$owner = WC_Stripe_Duplicate_Payment_Prevention::acquire_lock( $key );
		$this->assertIsString( $owner );

		global $wpdb;
		$wpdb->update(
			$wpdb->options,
			[ 'option_value' => ( time() - $age ) . ':stale-owner' ],
			[ 'option_name' => 'wc_stripe_checkout_charge_lock_' . $key ]
		);

		$this->assertSame( $reclaimable, is_string( WC_Stripe_Duplicate_Payment_Prevention::acquire_lock( $key ) ) );
	}

	/**
	 * Lock ages, in seconds, and whether a new request may reclaim the lock at that age.
	 *
	 * @return array<string, array{int, bool}>
	 */
	public function provide_lock_age(): array {
		return [
			'held during the retry loop' => [ 5 * 70 + 5, false ],
			'reclaimed once abandoned'   => [ 7 * MINUTE_IN_SECONDS, true ],
		];
	}

	/**
	 * Builds an order carrying a given cart hash and billing email.
	 *
	 * @param string $cart_hash   The cart hash to store on the order.
	 * @param string $email       The billing email to store on the order.
	 * @param int    $customer_id The customer ID to store on the order, 0 for a guest.
	 * @return WC_Order
	 */
	private function make_order( string $cart_hash, string $email, int $customer_id = 0 ): WC_Order {
		$order = new WC_Order();
		// WC 10.8+ blocks payment_complete() without checkout evidence.
		$order->set_created_via( 'checkout' );
		$order->set_cart_hash( $cart_hash );
		$order->set_billing_email( $email );
		$order->set_customer_id( $customer_id );
		$order->save();

		return $order;
	}

	/**
	 * The order-received text explains a blocked resubmit only when the redirect carries the flag,
	 * and leaves other filter values alone.
	 *
	 * @param mixed  $text     The incoming filter value.
	 * @param bool   $flagged  Whether the request has the redirect flag.
	 * @param string $expected 'explained' or 'unchanged'.
	 *
	 * @dataProvider provide_order_received_texts
	 *
	 * @return void
	 */
	public function test_filter_order_received_text( $text, bool $flagged, string $expected ): void {
		if ( $flagged ) {
			$_GET[ WC_Stripe_Duplicate_Payment_Prevention::REDIRECT_QUERY_ARG ] = '1';
		}

		try {
			$result = WC_Stripe_Duplicate_Payment_Prevention::filter_order_received_text( $text );
		} finally {
			unset( $_GET[ WC_Stripe_Duplicate_Payment_Prevention::REDIRECT_QUERY_ARG ] );
		}

		if ( 'explained' === $expected ) {
			$this->assertStringContainsString( 'you were not charged again', $result );
		} else {
			$this->assertSame( $text, $result );
		}
	}

	/**
	 * Data provider for test_filter_order_received_text.
	 *
	 * @return array<string, array{0: mixed, 1: bool, 2: string}>
	 */
	public function provide_order_received_texts(): array {
		return [
			'flagged redirect'           => [ 'Thank you. Your order has been received.', true, 'explained' ],
			'normal order received'      => [ 'Thank you. Your order has been received.', false, 'unchanged' ],
			'non-string from a callback' => [ null, true, 'unchanged' ],
		];
	}

	/**
	 * Builds a paid order carrying a given cart hash and billing email.
	 *
	 * @param string $cart_hash   The cart hash to store on the order.
	 * @param string $email       The billing email to store on the order.
	 * @param int    $customer_id The customer ID to store on the order, 0 for a guest.
	 * @return WC_Order
	 */
	private function make_paid_order( string $cart_hash, string $email, int $customer_id = 0 ): WC_Order {
		$order = $this->make_order( $cart_hash, $email, $customer_id );
		$order->payment_complete();

		return wc_get_order( $order->get_id() );
	}
}
