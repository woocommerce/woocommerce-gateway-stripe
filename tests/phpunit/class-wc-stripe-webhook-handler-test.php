<?php

require_once __DIR__ . '/helpers/class-wc-stripe-option-inspector.php';
require_once __DIR__ . '/helpers/class-wc-stripe-webhook-request-simulator.php';
require_once __DIR__ . '/helpers/class-wc-stripe-webhook-state-fixtures.php';

use Automattic\WooCommerce\Enums\OrderStatus;

/**
 * These tests make assertions against class WC_Stripe_Webhook_State.
 *
 * @package WooCommerce/Stripe/Webhook_State
 *
 * WC_Stripe_Webhook_State_Test class.
 */
class WC_Stripe_Webhook_Handler_Test extends WP_UnitTestCase {

	/**
	 * The webhook secret the simulated requests are signed with.
	 *
	 * @var string
	 */
	private const WEBHOOK_SECRET = 'whsec_1234567890';

	/**
	 * Made-up debug entries in the format Stripe can append to the `Stripe-Signature` header.
	 */
	private const SIGNATURE_DEBUG_ENTRIES = 'secret=whsec_****abcd,destination=we_1234567890abcdefghijklmn,payload=0a1b2c3d';

	/**
	 * The webhook handler instance for testing.
	 *
	 * @var WC_Stripe_Webhook_Handler
	 */
	private $mock_webhook_handler;

	/**
	 * Payloads captured from the wc_stripe_unexpected_charge_detected action during a test.
	 *
	 * @var array
	 */
	private $captured_unexpected_charges = [];

	/**
	 * Listeners registered via spy_on_unexpected_charge_detected(), removed in tear_down().
	 *
	 * @var callable[]
	 */
	private $unexpected_charge_listeners = [];

	/**
	 * Mock card payment intent template.
	 */
	const MOCK_PAYMENT_INTENT = [
		'amount'               => 5000,
		'currency'             => 'usd',
		'payment_method_types' => [ 'card' ],
		'id'                   => 'pi_mock',
		'object'               => 'payment_intent',
		'status'               => WC_Stripe_Intent_Status::SUCCEEDED,
		'charges'              => [
			'total_count' => 1,
			'data'        => [
				[
					'id'                     => 'ch_mock',
					'captured'               => true,
					'payment_method_details' => [],
					'status'                 => 'succeeded',
				],
			],
		],
	];

	/**
	 * Set up the test.
	 */
	public function set_up() {
		parent::set_up();

		$this->mock_webhook_handler();

		$order_helper = $this->createPartialMock(
			WC_Stripe_Order_Helper::class,
			[ 'lock_order_payment', 'unlock_order_payment' ]
		);

		$order_helper->expects( $this->any() )
			->method( 'lock_order_payment' )
			->willReturn( false );

		$order_helper->expects( $this->any() )
			->method( 'unlock_order_payment' );

		WC_Stripe_Order_Helper::set_instance( $order_helper );
	}

	/**
	 * Tear down the test.
	 */
	public function tear_down() {
		foreach ( $this->unexpected_charge_listeners as $listener ) {
			remove_action( 'wc_stripe_unexpected_charge_detected', $listener, 10 );
		}
		$this->unexpected_charge_listeners = [];

		parent::tear_down();
	}

	/**
	 * Mock the webhook handler.
	 */
	private function mock_webhook_handler( $exclude_methods = [] ) {
		$methods = [
			'handle_deferred_payment_intent_succeeded',
			'handle_deferred_payment_for_cancelled_order',
			'get_intent_from_order',
			'get_latest_charge_from_intent',
			'process_response',
			'process_refund',
			'update_fees',
			'send_failed_refund_emails',
		];

		$methods = array_diff( $methods, $exclude_methods );

		$this->mock_webhook_handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( $methods )
			->getMock();

		// Set process_response mock to use the real method.
		// We need to mock this because several tests check that it's not called or called a specific number of times.
		$this->mock_webhook_handler->expects( $this->any() )
		->method( 'process_response' )
		->willReturnCallback(
			function ( $response, $order ) {
				// Call the real method
				$real_handler = new WC_Stripe_Webhook_Handler();
				return $real_handler->process_response( $response, $order );
			}
		);
	}

	/**
	 * Test process_deferred_webhook with unsupported webhook type.
	 */
	public function test_process_deferred_webhook_invalid_type() {
		$this->mock_webhook_handler->expects( $this->never() )
			->method( 'handle_deferred_payment_intent_succeeded' );

		$this->expectExceptionMessage( 'Unsupported webhook type: event-id' );
		$this->mock_webhook_handler->process_deferred_webhook( 'event-id', [], (object) [] );
	}

	/**
	 * Test process_deferred_webhook with invalid args.
	 */
	public function test_process_deferred_webhook_invalid_args() {
		$this->mock_webhook_handler->expects( $this->never() )
			->method( 'handle_deferred_payment_intent_succeeded' );

		$notification = (object) [
			'type' => 'payment_intent.succeeded',
			'data' => (object) [
				'object' => (object) [
					'id'                 => 'pi_mock_1234',
					'charges'            => (object) [
						'total_count' => 1,
						'data'        => [
							(object) self::MOCK_PAYMENT_INTENT['charges']['data'][0],
						],
					],
					'last_payment_error' => null,
				],
			],
		];

		// No data.
		$data = [];

		$this->expectExceptionMessage( "Missing required data. 'order_id' is invalid or not found for the deferred 'payment_intent.succeeded' event." );
		$this->mock_webhook_handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );

		// Invalid order_id.
		$data = [
			'order_id' => 9999,
		];

		$this->expectExceptionMessage( "Missing required data. 'order_id' is invalid or not found for the deferred 'payment_intent.succeeded' event." );
		$this->mock_webhook_handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );

		// No payment intent.
		$order            = WC_Helper_Order::create_order();
		$data['order_id'] = $order->get_id();

		$this->expectExceptionMessage( "Missing required data. 'intent_id' is missing for the deferred 'payment_intent.succeeded' event." );
		$this->mock_webhook_handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );
	}

	/**
	 * Test process_deferred_webhook with valid args.
	 */
	public function test_process_deferred_webhook() {
		$order        = WC_Helper_Order::create_order();
		$intent_id    = 'pi_mock_1234';
		$data         = [
			'order_id'  => $order->get_id(),
			'intent_id' => $intent_id,
		];
		$notification = (object) [
			'type' => 'payment_intent.succeeded',
			'data' => (object) [
				'object' => (object) [
					'id'                 => $intent_id,
					'charges'            => (object) [
						'total_count' => 1,
						'data'        => [
							(object) self::MOCK_PAYMENT_INTENT['charges']['data'][0],
						],
					],
					'last_payment_error' => null,
				],
			],
		];

		$this->mock_webhook_handler->expects( $this->once() )
			->method( 'handle_deferred_payment_intent_succeeded' )
			->with(
				$this->callback(
					function ( $passed_order ) use ( $order ) {
						return $passed_order instanceof WC_Order && $order->get_id() === $passed_order->get_id();
					}
				),
				$this->equalTo( $intent_id ),
			);

		$this->mock_webhook_handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );
	}

	/**
	 * Deferred webhook jobs deserialize notification stdClass to nested arrays; ensure wc_stripe_webhook_received still gets an object.
	 *
	 * @return void
	 */
	public function test_process_deferred_webhook_normalizes_array_notification_for_wc_stripe_webhook_received() {
		$captured_notification = null;

		$listener = static function ( $webhook_type, $notification ) use ( &$captured_notification ) {
			unset( $webhook_type );
			$captured_notification = $notification;
		};

		add_action( 'wc_stripe_webhook_received', $listener, 10, 3 );

		try {

			$order        = WC_Helper_Order::create_order();
			$intent_id    = 'pi_mock_1234';
			$data         = [
				'order_id'  => $order->get_id(),
				'intent_id' => $intent_id,
			];
			$notification = (object) [
				'type' => 'payment_intent.succeeded',
				'data' => (object) [
					'object' => (object) [
						'id'                 => $intent_id,
						'charges'            => (object) [
							'total_count' => 1,
							'data'        => [
								(object) self::MOCK_PAYMENT_INTENT['charges']['data'][0],
							],
						],
						'last_payment_error' => null,
					],
				],
			];

			$notification_as_arrays = json_decode( wp_json_encode( $notification ), true );
			$this->assertIsArray( $notification_as_arrays );

			$this->mock_webhook_handler->expects( $this->once() )
				->method( 'handle_deferred_payment_intent_succeeded' );

			$this->mock_webhook_handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification_as_arrays );

			$this->assertIsObject( $captured_notification );
			$this->assertSame( 'payment_intent.succeeded', $captured_notification->type );
		} finally {
			remove_action( 'wc_stripe_webhook_received', $listener, 10 );
		}
	}

	/**
	 * Test deferred webhook where the intent is no longer stored on the order.
	 */
	public function test_mismatch_intent_id_process_deferred_webhook() {
		$order        = WC_Helper_Order::create_order();
		$data         = [
			'order_id'  => $order->get_id(),
			'intent_id' => 'pi_wrong_id',
		];
		$notification = (object) [
			'type' => 'payment_intent.succeeded',
			'data' => (object) [
				'object' => (object) [
					'id'                 => 'pi_mock_1234',
					'charges'            => (object) [
						'total_count' => 1,
						'data'        => [
							(object) self::MOCK_PAYMENT_INTENT['charges']['data'][0],
						],
					],
					'last_payment_error' => null,
				],
			],
		];

		$this->mock_webhook_handler( [ 'handle_deferred_payment_intent_succeeded' ] );

		// Mock the get intent from order to return the mock intent.
		$this->mock_webhook_handler->expects( $this->once() )
			->method( 'get_intent_from_order' )
			->with(
				$this->callback(
					function ( $passed_order ) use ( $order ) {
						return $passed_order instanceof WC_Order && $order->get_id() === $passed_order->get_id();
					}
				)
			)->willReturn( (object) self::MOCK_PAYMENT_INTENT );

		// Expect the get latest charge from intent to be called.
		$this->mock_webhook_handler->expects( $this->never() )
			->method( 'get_latest_charge_from_intent' );

		// Expect the process response to be called with the charge and order.
		$this->mock_webhook_handler->expects( $this->never() )
			->method( 'process_response' );

		$this->mock_webhook_handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );
	}

	/**
	 * Order meta flag recording that a late payment on a cancelled order was refunded/voided.
	 */
	const META_REFUNDED_AFTER_CANCELLATION = '_stripe_refunded_after_cancellation';

	/**
	 * Builds a deferred payment_intent.succeeded payload for the given order.
	 *
	 * @param WC_Order $order The order the webhook targets.
	 * @return array{0: array, 1: object} The additional data and notification.
	 */
	private function build_deferred_intent_succeeded_payload( $order ) {
		$data         = [
			'order_id'  => $order->get_id(),
			'intent_id' => self::MOCK_PAYMENT_INTENT['id'],
		];
		$notification = (object) [
			'type' => 'payment_intent.succeeded',
			'data' => (object) [
				'object' => (object) self::MOCK_PAYMENT_INTENT,
			],
		];

		return [ $data, $notification ];
	}

	/**
	 * A cancelled order is routed to the refund handler, not the mark-as-paid handler.
	 */
	public function test_deferred_webhook_routes_cancelled_order_to_refund_handler() {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::CANCELLED );
		$order->save();

		list( $data, $notification ) = $this->build_deferred_intent_succeeded_payload( $order );

		$this->mock_webhook_handler->expects( $this->never() )
			->method( 'handle_deferred_payment_intent_succeeded' );

		$this->mock_webhook_handler->expects( $this->once() )
			->method( 'handle_deferred_payment_for_cancelled_order' )
			->with(
				$this->callback(
					function ( $passed_order ) use ( $order ) {
						return $passed_order instanceof WC_Order && $order->get_id() === $passed_order->get_id();
					}
				),
				self::MOCK_PAYMENT_INTENT['id']
			);

		$this->mock_webhook_handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );
	}

	/**
	 * A cancelled order that receives a late payment is refunded (captured charge) or voided
	 * (uncaptured authorisation). The refund amount comes from the charge's remaining balance, and
	 * the order is only flagged as handled when process_refund() reports the path-appropriate success.
	 *
	 * @param string $intent_status         PaymentIntent status.
	 * @param int    $charge_amount         Charge amount in the smallest currency unit.
	 * @param int    $amount_refunded       Already-refunded amount in the smallest currency unit.
	 * @param bool   $is_captured           Whether the charge was captured.
	 * @param string $order_currency        Order currency code.
	 * @param string $charge_currency       Charge currency code (may differ in exponent from the order).
	 * @param mixed  $refund_return         The value process_refund() returns.
	 * @param string $confirm_intent_status Status of the intent re-read after a void, or null for no intent.
	 * @param bool   $expect_null_amount    Whether process_refund() should be called with a null amount.
	 * @param string $expected_note         Substring the resulting order note must contain.
	 * @param bool   $expect_flagged        Whether the order should be flagged as handled.
	 * @dataProvider provide_cancelled_order_refund_scenarios
	 */
	public function test_cancelled_order_refund_scenarios( $intent_status, $charge_amount, $amount_refunded, $is_captured, $order_currency, $charge_currency, $refund_return, $confirm_intent_status, $expect_null_amount, $expected_note, $expect_flagged ) {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( $order_currency );
		$order->set_status( OrderStatus::CANCELLED );
		$order->save();

		list( $data, $notification ) = $this->build_deferred_intent_succeeded_payload( $order );

		$intent = (object) array_merge( self::MOCK_PAYMENT_INTENT, [ 'status' => $intent_status ] );
		$charge = (object) array_merge(
			self::MOCK_PAYMENT_INTENT['charges']['data'][0],
			[
				'amount'          => $charge_amount,
				'amount_refunded' => $amount_refunded,
				'currency'        => $charge_currency,
				'captured'        => $is_captured,
			]
		);

		// The void path re-reads the intent after process_refund() to confirm Stripe cancelled it;
		// the second read reflects the post-void status (null models an unreadable intent).
		$confirm_intent = null === $confirm_intent_status
			? null
			: (object) array_merge( self::MOCK_PAYMENT_INTENT, [ 'status' => $confirm_intent_status ] );

		// Run the real cancelled-order handler; mock only its dependencies.
		$this->mock_webhook_handler( [ 'handle_deferred_payment_for_cancelled_order' ] );

		$this->mock_webhook_handler->method( 'get_intent_from_order' )
			->willReturnOnConsecutiveCalls( $intent, $confirm_intent );
		$this->mock_webhook_handler->method( 'get_latest_charge_from_intent' )->willReturn( $charge );

		// The refundable balance is converted with the order currency because process_refund()
		// reconverts with it; authorisation voids pass a null amount.
		$expected_amount = $expect_null_amount
			? null
			: WC_Stripe_Helper::convert_from_stripe_amount( $charge_amount - $amount_refunded, $order_currency );

		$this->mock_webhook_handler->expects( $this->once() )
			->method( 'process_refund' )
			->with( $order->get_id(), $expected_amount, $this->isType( 'string' ) )
			->willReturn( $refund_return );

		$this->mock_webhook_handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );

		$updated_order = wc_get_order( $order->get_id() );
		$this->assertEquals( OrderStatus::CANCELLED, $updated_order->get_status() );

		if ( $expect_flagged ) {
			$this->assertEquals( 'yes', $updated_order->get_meta( self::META_REFUNDED_AFTER_CANCELLATION ) );
		} else {
			$this->assertEmpty( $updated_order->get_meta( self::META_REFUNDED_AFTER_CANCELLATION ) );
		}
		$this->assertOrderHasNoteContaining( $updated_order, $expected_note );
	}

	/**
	 * Data provider for test_cancelled_order_refund_scenarios.
	 *
	 * @return array[]
	 */
	public function provide_cancelled_order_refund_scenarios() {
		return [
			// intent_status, charge_amount, amount_refunded, is_captured, order_currency, charge_currency, refund_return, confirm_intent_status, expect_null_amount, expected_note, expect_flagged
			'captured charge is refunded in full'          => [ WC_Stripe_Intent_Status::SUCCEEDED, 1000, 0, true, 'USD', 'usd', true, null, false, 'automatically refunded', true ],
			'captured charge refunds remaining balance'    => [ WC_Stripe_Intent_Status::SUCCEEDED, 1000, 400, true, 'USD', 'usd', true, null, false, 'automatically refunded', true ],
			// Order currency (0-decimal) differs in exponent from the charge currency; the amount must
			// be converted with the order currency so process_refund() reconverts it losslessly.
			'captured refund uses order currency exponent' => [ WC_Stripe_Intent_Status::SUCCEEDED, 1000, 0, true, 'JPY', 'usd', true, null, false, 'automatically refunded', true ],
			// A real authorisation void returns false and cancels the intent; success is confirmed by the re-read.
			'uncaptured authorisation is voided'           => [ WC_Stripe_Intent_Status::REQUIRES_CAPTURE, 1000, 0, false, 'USD', 'usd', false, WC_Stripe_Intent_Status::CANCELED, true, 'voided', true ],
			// The intent is still not cancelled after process_refund(): treat the void as failed, don't flag.
			'void unconfirmed by intent is a failure'      => [ WC_Stripe_Intent_Status::REQUIRES_CAPTURE, 1000, 0, false, 'USD', 'usd', null, WC_Stripe_Intent_Status::REQUIRES_CAPTURE, true, 'automatic refund failed', false ],
			// The intent can't be re-read to confirm the void: treat as failed, don't flag.
			'void with unreadable intent is a failure'     => [ WC_Stripe_Intent_Status::REQUIRES_CAPTURE, 1000, 0, false, 'USD', 'usd', false, null, true, 'automatic refund failed', false ],
			// The authorisation is captured in the window before the void confirms: fail closed with a
			// manual-refund note and leave the order unflagged rather than mark an uncancelled intent settled.
			'void captured mid-flight fails closed'        => [ WC_Stripe_Intent_Status::REQUIRES_CAPTURE, 1000, 0, false, 'USD', 'usd', true, WC_Stripe_Intent_Status::SUCCEEDED, true, 'automatic refund failed', false ],
			'captured refund returning false is a failure' => [ WC_Stripe_Intent_Status::SUCCEEDED, 1000, 0, true, 'USD', 'usd', false, null, false, 'automatic refund failed', false ],
			'captured refund returning null is a failure'  => [ WC_Stripe_Intent_Status::SUCCEEDED, 1000, 0, true, 'USD', 'usd', null, null, false, 'automatic refund failed', false ],
			'refund error is a failure'                    => [ WC_Stripe_Intent_Status::SUCCEEDED, 1000, 0, true, 'USD', 'usd', new WP_Error( 'stripe_error', 'boom' ), null, false, 'automatic refund failed', false ],
		];
	}

	/**
	 * An already-flagged order is not refunded again when the deferred job is retried.
	 */
	public function test_cancelled_order_refund_is_idempotent() {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::CANCELLED );
		$order->update_meta_data( self::META_REFUNDED_AFTER_CANCELLATION, 'yes' );
		$order->save();

		list( $data, $notification ) = $this->build_deferred_intent_succeeded_payload( $order );

		$this->mock_webhook_handler( [ 'handle_deferred_payment_for_cancelled_order' ] );

		$this->mock_webhook_handler->method( 'get_intent_from_order' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT );

		$this->mock_webhook_handler->expects( $this->never() )
			->method( 'process_refund' );

		$this->mock_webhook_handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );
	}

	/**
	 * Merchants can disable the auto-refund via the wc_stripe_auto_refund_cancelled_order filter.
	 */
	public function test_cancelled_order_refund_can_be_disabled_by_filter() {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::CANCELLED );
		$order->save();

		list( $data, $notification ) = $this->build_deferred_intent_succeeded_payload( $order );

		$this->mock_webhook_handler( [ 'handle_deferred_payment_for_cancelled_order' ] );

		$this->mock_webhook_handler->expects( $this->never() )
			->method( 'process_refund' );

		add_filter( 'wc_stripe_auto_refund_cancelled_order', '__return_false' );
		try {
			$this->mock_webhook_handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );
		} finally {
			remove_filter( 'wc_stripe_auto_refund_cancelled_order', '__return_false' );
		}

		$updated_order = wc_get_order( $order->get_id() );
		$this->assertEquals( OrderStatus::CANCELLED, $updated_order->get_status() );
		$this->assertEmpty( $updated_order->get_meta( self::META_REFUNDED_AFTER_CANCELLATION ) );
	}

	/**
	 * A cancelled order with no matching stored intent is noted, not refunded by the event id.
	 */
	public function test_cancelled_order_refund_notes_when_no_matching_intent() {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::CANCELLED );
		$order->save();

		list( $data, $notification ) = $this->build_deferred_intent_succeeded_payload( $order );

		$this->mock_webhook_handler( [ 'handle_deferred_payment_for_cancelled_order' ] );

		// No stored intent on the order.
		$this->mock_webhook_handler->method( 'get_intent_from_order' )->willReturn( null );
		$this->mock_webhook_handler->expects( $this->never() )->method( 'process_refund' );

		$this->mock_webhook_handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );

		$updated_order = wc_get_order( $order->get_id() );
		$this->assertEmpty( $updated_order->get_meta( self::META_REFUNDED_AFTER_CANCELLATION ) );
		$this->assertOrderHasNoteContaining( $updated_order, 'was paid or authorized after this order was cancelled' );
		$this->assertOrderHasNoteContaining( $updated_order, 'could not be refunded or voided automatically' );
		$this->assertOrderHasNoteContaining( $updated_order, self::MOCK_PAYMENT_INTENT['id'] );
	}

	/**
	 * The cancelled-order notes link both the PaymentIntent and the charge to the Stripe dashboard,
	 * in the mode the intent itself was created in rather than the gateway's configured mode.
	 *
	 * @param string $intent_status         PaymentIntent status.
	 * @param bool   $livemode              The intent's `livemode` value, or null to omit it entirely.
	 * @param mixed  $refund_return         The value process_refund() returns.
	 * @param string $confirm_intent_status Status of the intent re-read after a void, or null for no intent.
	 * @param string $expected_base         Dashboard base URL both IDs must be linked against.
	 * @dataProvider provide_cancelled_order_note_dashboard_links
	 */
	public function test_cancelled_order_notes_link_to_stripe_dashboard( $intent_status, $livemode, $refund_return, $confirm_intent_status, $expected_base ) {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::CANCELLED );
		$order->save();

		list( $data, $notification ) = $this->build_deferred_intent_succeeded_payload( $order );

		$intent_overrides = [ 'status' => $intent_status ];
		if ( null !== $livemode ) {
			$intent_overrides['livemode'] = $livemode;
		}
		$intent = (object) array_merge( self::MOCK_PAYMENT_INTENT, $intent_overrides );
		$charge = (object) array_merge(
			self::MOCK_PAYMENT_INTENT['charges']['data'][0],
			[
				'amount'          => 1000,
				'amount_refunded' => 0,
				'currency'        => 'usd',
			]
		);

		$confirm_intent = null === $confirm_intent_status
			? null
			: (object) array_merge( self::MOCK_PAYMENT_INTENT, [ 'status' => $confirm_intent_status ] );

		$this->mock_webhook_handler( [ 'handle_deferred_payment_for_cancelled_order' ] );

		$this->mock_webhook_handler->method( 'get_intent_from_order' )
			->willReturnOnConsecutiveCalls( $intent, $confirm_intent );
		$this->mock_webhook_handler->method( 'get_latest_charge_from_intent' )->willReturn( $charge );
		$this->mock_webhook_handler->method( 'process_refund' )->willReturn( $refund_return );

		$this->mock_webhook_handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );

		$note = $this->get_latest_order_note_content( wc_get_order( $order->get_id() ) );

		$this->assertStringContainsString( 'href="' . $expected_base . 'pi_mock"', $note );
		$this->assertStringContainsString( 'href="' . $expected_base . 'ch_mock"', $note );
	}

	/**
	 * Data provider for test_cancelled_order_notes_link_to_stripe_dashboard.
	 *
	 * @return array[]
	 */
	public function provide_cancelled_order_note_dashboard_links() {
		$live = 'https://dashboard.stripe.com/payments/';
		$test = 'https://dashboard.stripe.com/test/payments/';

		return [
			// intent_status, livemode, refund_return, confirm_intent_status, expected_base
			'live refund links live dashboard'    => [ WC_Stripe_Intent_Status::SUCCEEDED, true, true, null, $live ],
			'test refund links test dashboard'    => [ WC_Stripe_Intent_Status::SUCCEEDED, false, true, null, $test ],
			'missing livemode falls back to test' => [ WC_Stripe_Intent_Status::SUCCEEDED, null, true, null, $test ],
			'voided authorisation note is linked' => [ WC_Stripe_Intent_Status::REQUIRES_CAPTURE, false, false, WC_Stripe_Intent_Status::CANCELED, $test ],
			'failed refund note is linked'        => [ WC_Stripe_Intent_Status::SUCCEEDED, false, new WP_Error( 'stripe_error', 'boom' ), null, $test ],
		];
	}

	/**
	 * A late payment on a cancelled order is deferred, including the wallet and BLIK types the old
	 * code marked paid inline.
	 *
	 * @param string $type           The payment_intent event type.
	 * @param string $payment_type   The order's stored Stripe UPE payment type, or '' for none.
	 * @param bool   $allow_cancelled Whether a site filter adds cancelled to the allowed-processing statuses.
	 * @dataProvider provide_cancelled_order_late_payment_events
	 */
	public function test_process_payment_intent_defers_late_payment_on_cancelled_order( string $type, string $payment_type, bool $allow_cancelled = false ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::CANCELLED );
		$order->update_meta_data( '_stripe_intent_id', self::MOCK_PAYMENT_INTENT['id'] );
		if ( '' !== $payment_type ) {
			WC_Stripe_Order_Helper::get_instance()->update_stripe_upe_payment_type( $order, $payment_type );
		}
		$order->save();

		// With cancelled allowed, a wallet/BLIK event would be marked paid inline without the early return.
		$allow_filter = static function ( $statuses ) {
			$statuses[] = OrderStatus::CANCELLED;
			return $statuses;
		};
		if ( $allow_cancelled ) {
			add_filter( 'wc_stripe_allowed_payment_processing_statuses', $allow_filter );
		}

		$notification = (object) [
			'type' => $type,
			'data' => (object) [
				'object' => (object) [
					'id'     => self::MOCK_PAYMENT_INTENT['id'],
					'object' => 'payment_intent',
					'status' => WC_Stripe_Intent_Status::SUCCEEDED,
				],
			],
		];

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'defer_webhook_processing' ] )
			->getMock();
		$handler->expects( $this->once() )
			->method( 'defer_webhook_processing' )
			->with(
				$notification,
				[
					'order_id'  => $order->get_id(),
					'intent_id' => self::MOCK_PAYMENT_INTENT['id'],
				]
			);

		try {
			$result = $handler->process_payment_intent( $notification );
		} finally {
			remove_filter( 'wc_stripe_allowed_payment_processing_statuses', $allow_filter );
		}

		$this->assertTrue( $result, 'A late payment on a cancelled order must report itself as deferred.' );
		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::CANCELLED ) );
	}

	/**
	 * Data provider for test_process_payment_intent_defers_late_payment_on_cancelled_order.
	 *
	 * @return array
	 */
	public function provide_cancelled_order_late_payment_events(): array {
		return [
			'succeeded, no stored type'     => [ 'payment_intent.succeeded', '' ],
			'amount_capturable_updated'     => [ 'payment_intent.amount_capturable_updated', '' ],
			'succeeded wallet payment'      => [ 'payment_intent.succeeded', WC_Stripe_Payment_Methods::CASHAPP_PAY ],
			'succeeded BLIK payment'        => [ 'payment_intent.succeeded', WC_Stripe_Payment_Methods::BLIK ],
			// Inline paid-branch is only reachable when a site allows the cancelled status.
			'wallet with cancelled allowed' => [ 'payment_intent.succeeded', WC_Stripe_Payment_Methods::CASHAPP_PAY, true ],
		];
	}

	/**
	 * Asserts that an order has at least one note containing the given substring.
	 *
	 * @param WC_Order $order  The order to inspect.
	 * @param string   $needle The substring the note must contain.
	 * @return void
	 */
	private function assertOrderHasNoteContaining( $order, $needle ) {
		$notes    = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$contents = wp_list_pluck( $notes, 'content' );

		$this->assertNotEmpty(
			array_filter(
				$contents,
				function ( $content ) use ( $needle ) {
					return false !== strpos( $content, $needle );
				}
			),
			sprintf( 'Expected an order note containing "%s".', $needle )
		);
	}

	/**
	 * Test successful deferred webhook.
	 */
	public function test_process_of_successful_payment_intent_deferred_webhook() {
		$order        = WC_Helper_Order::create_order();
		$data         = [
			'order_id'  => $order->get_id(),
			'intent_id' => self::MOCK_PAYMENT_INTENT['id'],
		];
		$notification = (object) [
			'type' => 'payment_intent.succeeded',
			'data' => (object) [
				'object' => (object) self::MOCK_PAYMENT_INTENT,
			],
		];

		$this->mock_webhook_handler( [ 'handle_deferred_payment_intent_succeeded' ] );

		// Mock the get intent from order to return the mock intent.
		$this->mock_webhook_handler->expects( $this->once() )
			->method( 'get_intent_from_order' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT );

		// Expect the get latest charge from intent to be called.
		$this->mock_webhook_handler->expects( $this->once() )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT['charges']['data'][0] );

		// Expect the process response to be called with the charge and order.
		$charge_param = (object) array_merge(
			self::MOCK_PAYMENT_INTENT['charges']['data'][0],
			[ 'is_webhook_response' => true ]
		);
		$this->mock_webhook_handler->expects( $this->once() )
			->method( 'process_response' )
			->with(
				$charge_param,
				$this->callback(
					function ( $passed_order ) use ( $order ) {
						return $passed_order instanceof WC_Order && $order->get_id() === $passed_order->get_id();
					}
				)
			);

		$this->mock_webhook_handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );
	}

	/**
	 * While the order-received redirect handler holds the payment lock, the deferred
	 * payment_intent webhook must re-queue itself instead of settling. Otherwise both paths
	 * reach payment_complete() concurrently and whichever runs second no-ops on an
	 * already-paid order, dropping the initial paid transition's New Order / Processing emails.
	 */
	public function test_deferred_payment_intent_requeues_while_order_locked() {
		$order        = WC_Helper_Order::create_order();
		$data         = [
			'order_id'  => $order->get_id(),
			'intent_id' => self::MOCK_PAYMENT_INTENT['id'],
		];
		$notification = (object) [
			'type' => 'payment_intent.succeeded',
			'data' => (object) [
				'object' => (object) self::MOCK_PAYMENT_INTENT,
			],
		];

		// Simulate the redirect handler holding the lock.
		$order_helper = $this->createPartialMock(
			WC_Stripe_Order_Helper::class,
			[ 'lock_order_payment', 'unlock_order_payment' ]
		);
		$order_helper->expects( $this->once() )
			->method( 'lock_order_payment' )
			->willReturn( true );
		$order_helper->expects( $this->never() )
			->method( 'unlock_order_payment' );
		WC_Stripe_Order_Helper::set_instance( $order_helper );

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'handle_deferred_payment_intent_succeeded', 'defer_webhook_processing' ] )
			->getMock();

		// Settlement must not run while the order is locked.
		$handler->expects( $this->never() )
			->method( 'handle_deferred_payment_intent_succeeded' );

		// The event must be re-queued with the short locked-order retry delay.
		$handler->expects( $this->once() )
			->method( 'defer_webhook_processing' )
			->with( $this->anything(), $data, 10 );

		$handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );
	}

	/**
	 * On the happy path the deferred payment_intent webhook acquires the lock, settles the
	 * order exactly once, and releases the lock — without re-queuing.
	 */
	public function test_deferred_payment_intent_unlocks_after_processing() {
		$order        = WC_Helper_Order::create_order();
		$data         = [
			'order_id'  => $order->get_id(),
			'intent_id' => self::MOCK_PAYMENT_INTENT['id'],
		];
		$notification = (object) [
			'type' => 'payment_intent.succeeded',
			'data' => (object) [
				'object' => (object) self::MOCK_PAYMENT_INTENT,
			],
		];

		$order_helper = $this->createPartialMock(
			WC_Stripe_Order_Helper::class,
			[ 'lock_order_payment', 'unlock_order_payment' ]
		);
		$order_helper->expects( $this->once() )
			->method( 'lock_order_payment' )
			->willReturn( false );
		$order_helper->expects( $this->once() )
			->method( 'unlock_order_payment' );
		WC_Stripe_Order_Helper::set_instance( $order_helper );

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'handle_deferred_payment_intent_succeeded', 'defer_webhook_processing' ] )
			->getMock();

		$handler->expects( $this->once() )
			->method( 'handle_deferred_payment_intent_succeeded' )
			->with(
				$this->callback(
					function ( $passed_order ) use ( $order ) {
						return $passed_order instanceof WC_Order && $order->get_id() === $passed_order->get_id();
					}
				),
				self::MOCK_PAYMENT_INTENT['id']
			);

		// A settled order must not be re-queued.
		$handler->expects( $this->never() )
			->method( 'defer_webhook_processing' );

		$handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );
	}

	/**
	 * A payment_intent event landing while another request holds the payment lock
	 * must re-queue itself instead of being dropped.
	 */
	public function test_immediate_payment_intent_requeues_while_order_locked() {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->update_meta_data( '_stripe_intent_id', self::MOCK_PAYMENT_INTENT['id'] );
		$order->save();

		// No metadata/charges on the intent, so the order resolves via the stored intent ID.
		$notification = (object) [
			'type' => 'payment_intent.processing',
			'data' => (object) [
				'object' => (object) [
					'id'                   => self::MOCK_PAYMENT_INTENT['id'],
					'object'               => 'payment_intent',
					'status'               => WC_Stripe_Intent_Status::PROCESSING,
					'amount'               => WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() ),
					'currency'             => strtolower( $order->get_currency() ),
					'payment_method_types' => [ 'card' ],
				],
			],
		];

		// Simulate the AJAX confirm (or another request) holding the lock.
		$order_helper = $this->createPartialMock(
			WC_Stripe_Order_Helper::class,
			[ 'lock_order_payment', 'unlock_order_payment' ]
		);
		$order_helper->expects( $this->once() )
			->method( 'lock_order_payment' )
			->willReturn( true );
		$order_helper->expects( $this->never() )
			->method( 'unlock_order_payment' );
		WC_Stripe_Order_Helper::set_instance( $order_helper );

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'defer_webhook_processing' ] )
			->getMock();

		$handler->expects( $this->once() )
			->method( 'defer_webhook_processing' )
			->with(
				$notification,
				[
					'order_id'  => $order->get_id(),
					'intent_id' => self::MOCK_PAYMENT_INTENT['id'],
				],
				10
			);

		$this->assertTrue( $handler->process_payment_intent( $notification ), 'A re-queued event must report itself as deferred.' );

		// The event must not have been applied while locked.
		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::PENDING ) );
	}

	/**
	 * On the live webhook pass, a payment_intent event that hits the payment lock is
	 * re-queued and must hold wc_stripe_webhook_received for the retry, while an event
	 * that is applied fires it as before.
	 *
	 * @param bool $locked       Whether another request holds the payment lock.
	 * @param int  $action_count Expected number of wc_stripe_webhook_received invocations.
	 * @dataProvider provide_immediate_payment_intent_action_cases
	 */
	public function test_immediate_payment_intent_holds_received_action_while_locked( bool $locked, int $action_count ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->update_meta_data( '_stripe_intent_id', self::MOCK_PAYMENT_INTENT['id'] );
		$order->save();

		$notification = (object) [
			'type' => 'payment_intent.processing',
			'data' => (object) [
				'object' => (object) [
					'id'     => self::MOCK_PAYMENT_INTENT['id'],
					'object' => 'payment_intent',
					'status' => WC_Stripe_Intent_Status::PROCESSING,
				],
			],
		];

		$order_helper = $this->createPartialMock(
			WC_Stripe_Order_Helper::class,
			[ 'lock_order_payment', 'unlock_order_payment' ]
		);
		$order_helper->method( 'lock_order_payment' )->willReturn( $locked );
		WC_Stripe_Order_Helper::set_instance( $order_helper );

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'defer_webhook_processing' ] )
			->getMock();
		$handler->expects( $locked ? $this->once() : $this->never() )->method( 'defer_webhook_processing' );

		$fired    = 0;
		$listener = function () use ( &$fired ) {
			++$fired;
		};
		add_action( 'wc_stripe_webhook_received', $listener );

		try {
			$handler->process_webhook( wp_json_encode( $notification ) );
		} finally {
			remove_action( 'wc_stripe_webhook_received', $listener );
			WC_Stripe_Order_Helper::set_instance( null );
		}

		$this->assertSame( $action_count, $fired );
	}

	/**
	 * Data provider for `test_immediate_payment_intent_holds_received_action_while_locked`.
	 *
	 * @return array
	 */
	public function provide_immediate_payment_intent_action_cases(): array {
		return [
			'applied'   => [
				'locked'       => false,
				'action_count' => 1,
			],
			're-queued' => [
				'locked'       => true,
				'action_count' => 0,
			],
		];
	}

	/**
	 * A deferred retry fires wc_stripe_webhook_received only once the event was applied;
	 * a retry that hits the lock again holds the action for the next attempt.
	 *
	 * @param bool $requeued     Whether the immediate handler re-queued the event again.
	 * @param int  $action_count Expected number of wc_stripe_webhook_received invocations.
	 * @dataProvider provide_deferred_retry_action_cases
	 */
	public function test_deferred_retry_fires_received_action_only_when_processed( bool $requeued, int $action_count ): void {
		$order        = WC_Helper_Order::create_order();
		$data         = [
			'order_id'  => $order->get_id(),
			'intent_id' => self::MOCK_PAYMENT_INTENT['id'],
		];
		$notification = (object) [
			'type' => 'payment_intent.processing',
			'data' => (object) [
				'object' => (object) self::MOCK_PAYMENT_INTENT,
			],
		];

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'process_payment_intent' ] )
			->getMock();
		$handler->method( 'process_payment_intent' )->willReturn( $requeued );

		$fired    = 0;
		$listener = function () use ( &$fired ) {
			++$fired;
		};
		add_action( 'wc_stripe_webhook_received', $listener );

		try {
			$handler->process_deferred_webhook( 'payment_intent.processing', $data, $notification );
		} finally {
			remove_action( 'wc_stripe_webhook_received', $listener );
		}

		$this->assertSame( $action_count, $fired );
	}

	/**
	 * Data provider for `test_deferred_retry_fires_received_action_only_when_processed`.
	 *
	 * @return array
	 */
	public function provide_deferred_retry_action_cases(): array {
		return [
			'processed on retry' => [
				'requeued'     => false,
				'action_count' => 1,
			],
			'locked again'       => [
				'requeued'     => true,
				'action_count' => 0,
			],
		];
	}

	/**
	 * A re-queued event re-enters the immediate handler from the deferred processor,
	 * so its guards and lock handling run again on retry.
	 */
	public function test_deferred_retry_reenters_immediate_handler() {
		$order        = WC_Helper_Order::create_order();
		$data         = [
			'order_id'  => $order->get_id(),
			'intent_id' => self::MOCK_PAYMENT_INTENT['id'],
		];
		$notification = (object) [
			'type' => 'payment_intent.processing',
			'data' => (object) [
				'object' => (object) self::MOCK_PAYMENT_INTENT,
			],
		];

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'process_payment_intent' ] )
			->getMock();

		$handler->expects( $this->once() )
			->method( 'process_payment_intent' )
			->with(
				$this->callback(
					function ( $passed ) {
						return is_object( $passed ) && 'payment_intent.processing' === $passed->type;
					}
				)
			);

		$handler->process_deferred_webhook( 'payment_intent.processing', $data, $notification );
	}

	/**
	 * When the webhook settles a charged-upfront pre-order, the deferred handler must
	 * route it into the pre-order lifecycle instead of standard completion.
	 */
	public function test_deferred_payment_intent_succeeded_marks_pre_order() {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		$data         = [
			'order_id'  => $order->get_id(),
			'intent_id' => self::MOCK_PAYMENT_INTENT['id'],
		];
		$notification = (object) [
			'type' => 'payment_intent.succeeded',
			'data' => (object) [
				'object' => (object) self::MOCK_PAYMENT_INTENT,
			],
		];

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods(
				[
					'get_intent_from_order',
					'get_latest_charge_from_intent',
					'process_response',
					'maybe_mark_order_as_pre_ordered',
				]
			)
			->getMock();

		$handler->expects( $this->any() )
			->method( 'get_intent_from_order' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT );
		$handler->expects( $this->any() )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( (object) [ 'id' => 'ch_mock' ] );
		$handler->expects( $this->once() )
			->method( 'maybe_mark_order_as_pre_ordered' )
			->willReturn( true );

		// The pre-order lifecycle replaces the standard completion flow.
		$handler->expects( $this->never() )
			->method( 'process_response' );

		$handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );
	}

	/**
	 * A pre-order settled by the webhook must keep the charge on the order, including an
	 * uncaptured one, so a later capture or refund can find it.
	 *
	 * @param bool  $captured Whether the charge is already captured.
	 * @param array $charge_properties Refund or dispute state of the charge.
	 * @param bool  $valid Whether the charge can place a pre-order.
	 * @dataProvider provide_pre_order_charge_states
	 */
	public function test_deferred_payment_intent_succeeded_records_charge_on_pre_order( bool $captured, array $charge_properties, bool $valid ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		$data         = [
			'order_id'  => $order->get_id(),
			'intent_id' => self::MOCK_PAYMENT_INTENT['id'],
		];
		$notification = (object) [
			'type' => 'payment_intent.succeeded',
			'data' => (object) [
				'object' => (object) self::MOCK_PAYMENT_INTENT,
			],
		];
		$charge       = (object) array_merge(
			[
				'id'       => 'ch_pre_order',
				'captured' => $captured,
				'status'   => 'succeeded',
			],
			$charge_properties
		);

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods(
				[
					'get_intent_from_order',
					'get_latest_charge_from_intent',
					'is_unreleased_charged_upfront_pre_order',
				]
			)
			->getMock();
		$handler->method( 'get_intent_from_order' )->willReturn( (object) self::MOCK_PAYMENT_INTENT );
		$handler->method( 'get_latest_charge_from_intent' )->willReturn( $charge );
		$handler->method( 'is_unreleased_charged_upfront_pre_order' )->willReturn( true );
		$exception = null;
		try {
			$handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );
		} catch ( WC_Stripe_Exception $e ) {
			$exception = $e;
		}

		$order = wc_get_order( $order->get_id() );
		if ( $valid ) {
			$this->assertNull( $exception );
			$this->assertSame( 'ch_pre_order', $order->get_transaction_id() );
			$this->assertSame( wc_bool_to_string( $captured ), WC_Stripe_Order_Helper::get_instance()->get_stripe_charge_captured( $order ) );
		} else {
			$this->assertInstanceOf( WC_Stripe_Exception::class, $exception );
			$this->assertSame( OrderStatus::PENDING, $order->get_status() );
			$this->assertNull( $order->get_date_paid() );
			$this->assertEmpty( $order->get_transaction_id() );
		}
	}

	/**
	 * Data provider for `test_deferred_payment_intent_succeeded_records_charge_on_pre_order`.
	 *
	 * @return array
	 */
	public function provide_pre_order_charge_states(): array {
		return [
			'captured'           => [ true, [], true ],
			'uncaptured'         => [ false, [], true ],
			'partially captured' => [ true, [ 'amount_refunded' => 100 ], true ],
			'fully refunded'     => [ true, [ 'refunded' => true ], false ],
			'disputed'           => [ true, [ 'disputed' => true ], false ],
		];
	}

	/**
	 * Reversed charges must not reach payment callbacks, including the deprecated hook
	 * that runs before the common charge validation.
	 *
	 * @dataProvider provide_webhook_payment_hook_charge_states
	 * @param bool  $deferred Whether the webhook is processed by the deferred job.
	 * @param array $charge_properties Refund or dispute state of the charge.
	 * @param bool  $pre_order Whether this is an unreleased charged-upfront pre-order.
	 * @param bool  $valid Whether the charge can settle the order.
	 */
	public function test_payment_intent_webhook_payment_hooks( bool $deferred, array $charge_properties, bool $pre_order, bool $valid ): void {
		// The real lock, so the test can check it is released.
		WC_Stripe_Order_Helper::set_instance( null );

		$order            = WC_Helper_Order::create_order();
		$intent           = (object) self::MOCK_PAYMENT_INTENT;
		$intent->metadata = (object) [
			'order_id'  => $order->get_id(),
			'order_key' => $order->get_order_key(),
		];
		$charge           = (object) array_merge( self::MOCK_PAYMENT_INTENT['charges']['data'][0], $charge_properties );

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_intent_from_order', 'get_latest_charge_from_intent', 'is_unreleased_charged_upfront_pre_order' ] )
			->getMock();
		$handler->method( 'get_intent_from_order' )->willReturn( $intent );
		$handler->method( 'get_latest_charge_from_intent' )->willReturn( $charge );
		$handler->method( 'is_unreleased_charged_upfront_pre_order' )->willReturn( $pre_order );

		$notification = (object) [
			'type' => 'payment_intent.succeeded',
			'data' => (object) [ 'object' => $intent ],
		];
		$hooks        = [
			'wc_gateway_stripe_process_payment',
			'wc_gateway_stripe_process_payment_charge',
			'woocommerce_payment_complete',
		];
		$fired        = [];
		$listener     = static function () use ( &$fired ) {
			$fired[] = current_filter();
		};
		foreach ( $hooks as $hook ) {
			add_action( $hook, $listener );
		}
		if ( $valid ) {
			$this->setExpectedDeprecated( 'wc_gateway_stripe_process_payment' );
		}
		add_filter( 'wc_stripe_process_payment_intent_webhook_async', '__return_false' );

		$exception = null;
		try {
			if ( $deferred ) {
				$handler->process_deferred_webhook(
					$notification->type,
					[
						'order_id'  => $order->get_id(),
						'intent_id' => $intent->id,
					],
					$notification
				);
			} else {
				$handler->process_payment_intent( $notification );
			}
		} catch ( WC_Stripe_Exception $e ) {
			$exception = $e;
		} finally {
			remove_filter( 'wc_stripe_process_payment_intent_webhook_async', '__return_false' );
			foreach ( $hooks as $hook ) {
				remove_action( $hook, $listener );
			}
		}

		$this->assertSame( $valid ? $hooks : [], $fired );
		$order = wc_get_order( $order->get_id() );
		if ( $valid ) {
			$this->assertNull( $exception );
			$this->assertTrue( $order->is_paid() );
			$this->assertSame( $charge->id, $order->get_transaction_id() );
		} else {
			$this->assertInstanceOf( WC_Stripe_Exception::class, $exception );
			$this->assertSame( OrderStatus::PENDING, $order->get_status() );
			$this->assertNull( $order->get_date_paid() );
			$this->assertEmpty( $order->get_transaction_id() );
		}

		// A rejected charge throws, and the lock must still be released, or later events for the
		// order would be deferred until it expires.
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$this->assertFalse( $order_helper->lock_order_payment( $order ) );
		$order_helper->unlock_order_payment( $order );
	}

	/**
	 * Covers both webhook paths with usable charges and reversals on ordinary orders and pre-orders.
	 *
	 * @return array
	 */
	public function provide_webhook_payment_hook_charge_states(): array {
		$cases = [];
		$paths = [
			'immediate' => false,
			'deferred'  => true,
		];
		foreach ( $paths as $path => $deferred ) {
			$cases[ "$path valid" ]              = [ $deferred, [], false, true ];
			$cases[ "$path partially captured" ] = [ $deferred, [ 'amount_refunded' => 100 ], false, true ];
			$cases[ "$path refunded" ]           = [ $deferred, [ 'refunded' => true ], false, false ];
			$cases[ "$path disputed" ]           = [ $deferred, [ 'disputed' => true ], false, false ];
			$cases[ "$path refunded pre-order" ] = [ $deferred, [ 'refunded' => true ], true, false ];
			$cases[ "$path disputed pre-order" ] = [ $deferred, [ 'disputed' => true ], true, false ];
		}
		return $cases;
	}

	/**
	 * Creates an order carrying a Stripe PaymentIntent that was ultimately settled via the given
	 * gateway — the shared setup for the unexpected-charge detection tests.
	 *
	 * @param string $payment_method The gateway recorded on the order.
	 * @param string $intent_id      The Stripe PaymentIntent ID stored on the order.
	 * @return WC_Order
	 */
	private function create_order_with_intent( string $payment_method, string $intent_id ): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PROCESSING );
		$order->set_payment_method( $payment_method );
		$order->set_currency( 'EUR' );
		$order->update_meta_data( '_stripe_intent_id', $intent_id );
		$order->save();

		return $order;
	}

	/**
	 * Builds a Stripe charge webhook notification for the unexpected-charge detection tests.
	 *
	 * @param string $type             The webhook event type ('charge.succeeded' or 'charge.captured').
	 * @param string $intent_id        The parent PaymentIntent ID (matches the order's stored intent).
	 * @param array  $charge_overrides Charge properties to override the defaults.
	 * @return object
	 */
	private function build_charge_notification( string $type, string $intent_id, array $charge_overrides = [] ): object {
		$charge = (object) array_merge(
			[
				'id'             => 'py_unexpected',
				'captured'       => true,
				'payment_intent' => $intent_id,
				'amount'         => 1000,
				'currency'       => 'eur',
			],
			$charge_overrides
		);

		return (object) [
			'type' => $type,
			'data' => (object) [ 'object' => $charge ],
		];
	}

	/**
	 * Registers a spy on wc_stripe_unexpected_charge_detected that records every invocation into
	 * $this->captured_unexpected_charges. The listener is removed automatically in tear_down().
	 */
	private function spy_on_unexpected_charge_detected(): void {
		$listener = function ( $order, $charge, $type ) {
			$this->captured_unexpected_charges[] = [
				'order_id'     => $order instanceof WC_Order ? $order->get_id() : null,
				'charge_id'    => is_object( $charge ) ? $charge->id : null,
				'webhook_type' => $type,
			];
		};

		add_action( 'wc_stripe_unexpected_charge_detected', $listener, 10, 3 );
		$this->unexpected_charge_listeners[] = $listener;
	}

	/**
	 * Returns the content of the most recent note on the given order (empty string when none).
	 *
	 * @param WC_Order $order
	 * @return string
	 */
	private function get_latest_order_note_content( WC_Order $order ): string {
		$notes = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 1,
			]
		);

		return empty( $notes ) ? '' : $notes[0]->content;
	}

	/**
	 * Returns the content of every note on the given order, newest first.
	 *
	 * @param int $order_id
	 * @return string[]
	 */
	private function get_order_note_contents( int $order_id ): array {
		return array_map(
			static function ( $note ) {
				return $note->content;
			},
			wc_get_order_notes( [ 'order_id' => $order_id ] )
		);
	}

	/**
	 * Asserts that at least one note on the given order matches the PCRE pattern.
	 *
	 * @param string $pattern  PCRE pattern.
	 * @param int    $order_id Order ID.
	 */
	private function assert_order_has_note_matching( string $pattern, int $order_id ): void {
		$notes = $this->get_order_note_contents( $order_id );
		$this->assertNotEmpty(
			preg_grep( $pattern, $notes ),
			sprintf( 'Failed asserting that an order note matches %s. Notes: %s', $pattern, implode( ' | ', $notes ) )
		);
	}

	/**
	 * Asserts that at least one note on the given order contains the substring.
	 *
	 * @param string $needle   Expected substring.
	 * @param int    $order_id Order ID.
	 */
	private function assert_order_has_note_containing( string $needle, int $order_id ): void {
		$this->assert_order_has_note_matching( '/' . preg_quote( $needle, '/' ) . '/', $order_id );
	}

	/**
	 * Creates a captured Stripe order the refund webhook handlers can act on.
	 *
	 * @param string $charge_id Stripe charge ID stored as the transaction ID.
	 * @return WC_Order
	 */
	private function create_captured_stripe_order( string $charge_id ): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->set_transaction_id( $charge_id );
		WC_Stripe_Order_Helper::get_instance()->set_stripe_charge_captured( $order, true );
		$order->save();

		return $order;
	}

	/**
	 * Creates a WC refund record, optionally tagged with its Stripe refund ID the way
	 * `process_refund()` and `process_webhook_refund()` tag the records they create.
	 *
	 * @param int         $order_id         Parent order ID.
	 * @param float       $amount           Refund amount.
	 * @param string|null $stripe_refund_id Stripe refund ID, or null for an untagged (manual or pre-10.9.0) record.
	 * @return WC_Order_Refund
	 */
	private function create_refund_record( int $order_id, float $amount, ?string $stripe_refund_id = null ): WC_Order_Refund {
		$refund = wc_create_refund(
			[
				'order_id' => $order_id,
				'amount'   => $amount,
			]
		);
		$this->assertNotWPError( $refund );

		if ( null !== $stripe_refund_id ) {
			WC_Stripe_Order_Helper::get_instance()->update_stripe_refund_id_for_refund( $refund, $stripe_refund_id );
			$refund->save_meta_data();
		}

		return $refund;
	}

	/**
	 * Builds a `charge.refund.updated` notification.
	 *
	 * @param string $refund_id Stripe refund ID.
	 * @param string $charge_id Stripe charge ID.
	 * @param int    $amount    Refund amount in cents.
	 * @param string $status    Refund status.
	 * @return object
	 */
	private function get_refund_updated_notification( string $refund_id, string $charge_id, int $amount, string $status = 'failed' ): object {
		return (object) [
			'data' => (object) [
				'object' => (object) [
					'id'             => $refund_id,
					'object'         => 'refund',
					'charge'         => $charge_id,
					'amount'         => $amount,
					'currency'       => 'usd',
					'failure_reason' => 'bank_account_rejected',
					'status'         => $status,
				],
			],
		];
	}

	/**
	 * Builds a `charge.refunded` notification whose charge payload embeds the given refund.
	 *
	 * @param string $charge_id Stripe charge ID.
	 * @param string $refund_id Stripe refund ID.
	 * @param int    $amount    Refund amount in cents.
	 * @return object
	 */
	private function get_charge_refunded_notification( string $charge_id, string $refund_id, int $amount ): object {
		return (object) [
			'data' => (object) [
				'object' => (object) [
					'id'              => $charge_id,
					'object'          => 'charge',
					'captured'        => true,
					'amount'          => 5000,
					'amount_refunded' => 1200,
					'currency'        => 'usd',
					'refunds'         => (object) [
						'data' => [
							(object) [
								'id'                  => $refund_id,
								'amount'              => $amount,
								'balance_transaction' => 'txn_' . $refund_id,
							],
						],
					],
				],
			],
		];
	}

	/**
	 * Returns the order's remaining refund records as `[ stripe refund ID or '' => amount ]`, sorted by amount.
	 *
	 * @param int $order_id Order ID.
	 * @return array<int, array{0: string, 1: float}>
	 */
	private function get_refund_records_summary( int $order_id ): array {
		$summary = [];
		foreach ( wc_get_order( $order_id )->get_refunds() as $refund ) {
			$summary[] = [ (string) WC_Stripe_Order_Helper::get_instance()->get_stripe_refund_id_for_refund( $refund ), (float) $refund->get_amount() ];
		}
		sort( $summary );

		return $summary;
	}

	/**
	 * When charge.succeeded fires for a charge whose ID isn't stored on any order (because the shopper
	 * settled the order via a different gateway), the handler must fall back to looking up the order
	 * by the parent PaymentIntent and flag the unexpected charge instead of silently dropping the event.
	 */
	public function test_process_webhook_charge_succeeded_flags_unexpected_charge_via_payment_intent_fallback() {
		$intent_id = 'pi_unexpected_charge_lookup';

		$order        = $this->create_order_with_intent( 'cod', $intent_id );
		$notification = $this->build_charge_notification(
			'charge.succeeded',
			$intent_id,
			[
				'id'                     => 'py_unexpected_xxx',
				'amount'                 => 4200,
				'payment_method_details' => (object) [ 'type' => 'sepa_debit' ],
			]
		);

		$this->mock_webhook_handler->expects( $this->never() )
			->method( 'process_response' );

		$this->spy_on_unexpected_charge_detected();

		$this->mock_webhook_handler->process_webhook_charge_succeeded( $notification );

		$this->assertCount( 1, $this->captured_unexpected_charges );
		$this->assertSame( $order->get_id(), $this->captured_unexpected_charges[0]['order_id'] );
		$this->assertSame( 'py_unexpected_xxx', $this->captured_unexpected_charges[0]['charge_id'] );
		$this->assertSame( 'charge.succeeded', $this->captured_unexpected_charges[0]['webhook_type'] );

		$note = $this->get_latest_order_note_content( $order );
		$this->assertStringContainsString( $intent_id, $note );
		$this->assertStringContainsString( 'py_unexpected_xxx', $note );
	}

	/**
	 * charge.succeeded fallback must not flag when the charge has not been captured yet.
	 */
	public function test_process_webhook_charge_succeeded_fallback_skips_uncaptured_charge() {
		$intent_id = 'pi_uncaptured';

		// The order must exist so the only reason the charge isn't flagged is the uncaptured guard.
		$this->create_order_with_intent( 'cod', $intent_id );
		$notification = $this->build_charge_notification(
			'charge.succeeded',
			$intent_id,
			[
				'id'                     => 'py_uncaptured',
				'captured'               => false,
				'payment_method_details' => (object) [ 'type' => 'sepa_debit' ],
			]
		);

		$this->spy_on_unexpected_charge_detected();

		$this->mock_webhook_handler->process_webhook_charge_succeeded( $notification );

		$this->assertCount( 0, $this->captured_unexpected_charges );
	}

	/**
	 * charge.succeeded for an unexpected card charge (shopper completed 3DS but never returned, then
	 * settled the order via a different gateway) must still flag it. This verifies that
	 * the unexpected-charge fallback runs before the synchronous-payment-method filter that otherwise short-
	 * circuits card / Amazon Pay / 3DS events.
	 */
	public function test_process_webhook_charge_succeeded_flags_unexpected_card_charge_via_payment_intent_fallback() {
		$intent_id = 'pi_card_unexpected';

		$order        = $this->create_order_with_intent( 'klarna_payments', $intent_id );
		$notification = $this->build_charge_notification(
			'charge.succeeded',
			$intent_id,
			[
				'id'                     => 'ch_card_unexpected',
				'amount'                 => 5000,
				'payment_method_details' => (object) [ 'type' => 'card' ],
			]
		);

		$this->spy_on_unexpected_charge_detected();

		$this->mock_webhook_handler->process_webhook_charge_succeeded( $notification );

		$this->assertCount( 1, $this->captured_unexpected_charges );
		$this->assertSame( $order->get_id(), $this->captured_unexpected_charges[0]['order_id'] );
		$this->assertSame( 'ch_card_unexpected', $this->captured_unexpected_charges[0]['charge_id'] );
		$this->assertSame( 'charge.succeeded', $this->captured_unexpected_charges[0]['webhook_type'] );
	}

	/**
	 * charge.captured for a captured charge whose ID isn't on any order (manual-capture unexpected charge)
	 * must fall back to the parent PaymentIntent and flag the unexpected charge.
	 */
	public function test_process_webhook_capture_flags_unexpected_charge_via_payment_intent_fallback() {
		$intent_id = 'pi_capture_unexpected';

		$order        = $this->create_order_with_intent( 'klarna_payments', $intent_id );
		$notification = $this->build_charge_notification(
			'charge.captured',
			$intent_id,
			[
				'id'     => 'ch_capture_unexpected',
				'amount' => 8000,
			]
		);

		$this->spy_on_unexpected_charge_detected();

		$this->mock_webhook_handler->process_webhook_capture( $notification );

		$this->assertCount( 1, $this->captured_unexpected_charges );
		$this->assertSame( $order->get_id(), $this->captured_unexpected_charges[0]['order_id'] );
		$this->assertSame( 'ch_capture_unexpected', $this->captured_unexpected_charges[0]['charge_id'] );
		$this->assertSame( 'charge.captured', $this->captured_unexpected_charges[0]['webhook_type'] );

		$note = $this->get_latest_order_note_content( $order );
		$this->assertStringContainsString( $intent_id, $note );
		$this->assertStringContainsString( 'ch_capture_unexpected', $note );
	}

	/**
	 * charge.captured for an order paid via Stripe must not flag an unexpected charge.
	 */
	public function test_process_webhook_capture_does_not_flag_when_paid_via_stripe() {
		$intent_id = 'pi_stripe_capture';

		$this->create_order_with_intent( 'stripe', $intent_id );
		$notification = $this->build_charge_notification(
			'charge.captured',
			$intent_id,
			[ 'id' => 'ch_stripe_capture' ]
		);

		$this->spy_on_unexpected_charge_detected();

		$this->mock_webhook_handler->process_webhook_capture( $notification );

		$this->assertCount( 0, $this->captured_unexpected_charges );
	}

	/**
	 * A dashboard capture must leave the order paid at its original total, with any released
	 * authorization recorded once as a refund, even when Stripe delivers the event twice. The
	 * refund must exist before the order is marked paid, since that sends the customer emails.
	 *
	 * @dataProvider provider_dashboard_capture
	 *
	 * @param string $order_total       Order total when the capture happens.
	 * @param array  $charge_overrides  Capture-specific charge properties.
	 * @param string $expected_refunded Expected total refunded on the order.
	 */
	public function test_process_webhook_capture_settles_dashboard_capture( string $order_total, array $charge_overrides, string $expected_refunded ) {
		$order        = $this->create_authorized_order( 'ch_dashboard_capture', $order_total );
		$notification = $this->build_capture_notification( 'charge.captured', 'ch_dashboard_capture', $charge_overrides );

		$refunded_when_paid = [];
		$record_refunded    = static function ( $order_id ) use ( &$refunded_when_paid ) {
			$refunded_when_paid[] = wc_format_decimal( wc_get_order( $order_id )->get_total_refunded(), 2 );
		};
		add_action( 'woocommerce_payment_complete', $record_refunded );

		$this->mock_webhook_handler->process_webhook_capture( $notification );

		// The notifications carry no balance transaction, so nothing saves the order before the
		// release is recorded. A stale "not captured" flag would turn a later refund into a void.
		$this->assertTrue( WC_Stripe_Order_Helper::get_instance()->is_stripe_charge_captured( wc_get_order( $order->get_id() ) ) );

		$this->mock_webhook_handler->process_webhook_capture( $notification );

		remove_action( 'woocommerce_payment_complete', $record_refunded );

		$this->assertSame( [ $expected_refunded ], $refunded_when_paid );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::PROCESSING, $order->get_status() );
		$this->assertSame( $order_total, $order->get_total() );
		$this->assertSame( $expected_refunded, wc_format_decimal( $order->get_total_refunded(), 2 ) );
		$this->assertCount( '0.00' === $expected_refunded ? 0 : 1, $order->get_refunds() );
	}

	/**
	 * Capture shapes: partial on current API versions (no refund object), partial on API versions
	 * before 2025-03-31 (the release is a Stripe refund, left to charge.refunded), a capture of an
	 * order the merchant reduced beforehand (nothing left to refund), a charge in another currency
	 * than the order (amounts can't be compared, so nothing is refunded), and a full capture.
	 */
	public function provider_dashboard_capture(): array {
		return [
			'partial capture, current API' => [
				'20.00',
				[ 'amount_captured' => 500 ],
				'15.00',
			],
			'partial capture, older API'   => [
				'20.00',
				[
					'amount_captured' => 500,
					'amount_refunded' => 1500,
				],
				'0.00',
			],
			'order reduced before capture' => [
				'15.00',
				[ 'amount_captured' => 1500 ],
				'0.00',
			],
			'charge in another currency'   => [
				'20.00',
				[
					'amount_captured' => 500,
					'currency'        => 'eur',
				],
				'0.00',
			],
			'full capture'                 => [
				'20.00',
				[ 'amount_captured' => 2000 ],
				'0.00',
			],
		];
	}

	/**
	 * A release in another currency than the order can't be recorded, and nothing else records it,
	 * so the merchant must be told to add it.
	 */
	public function test_process_webhook_capture_asks_merchant_to_record_release_in_other_currency() {
		$order = $this->create_authorized_order( 'ch_other_currency' );

		$this->mock_webhook_handler->process_webhook_capture(
			$this->build_capture_notification(
				'charge.captured',
				'ch_other_currency',
				[
					'amount_captured' => 500,
					'currency'        => 'eur',
				]
			)
		);

		$notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );
		$this->assertCount( 1, preg_grep( '/charge is in EUR and the order in USD/', $notes ) );
	}

	/**
	 * Two deliveries of the same event can run at once, and the refund lock is not atomic, so both
	 * could record the release. The one that loses the release lock must leave it to the other,
	 * without telling the merchant to record it by hand.
	 */
	public function test_process_webhook_capture_leaves_release_to_concurrent_delivery() {
		$order     = $this->create_authorized_order( 'ch_release_locked' );
		$lock_name = 'wc_stripe_capture_release_lock_ch_release_locked';
		$owner     = WC_Stripe_Option_Lock::acquire( $lock_name, MINUTE_IN_SECONDS );

		try {
			$this->mock_webhook_handler->process_webhook_capture( $this->build_capture_notification( 'charge.captured', 'ch_release_locked', [ 'amount_captured' => 500 ] ) );
		} finally {
			WC_Stripe_Option_Lock::release( $lock_name, $owner );
		}

		$order = wc_get_order( $order->get_id() );
		$this->assertCount( 0, $order->get_refunds() );

		$notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );
		$this->assertCount( 0, preg_grep( '/could not be recorded as a refund/', $notes ) );
	}

	/**
	 * A concurrent delivery of the same event may record the release in another process after this one
	 * measured it. Without a persistent object cache, this process's cached refund total doesn't see
	 * that refund, so the recheck under the refund lock must read the database, or the release is
	 * recorded twice.
	 */
	public function test_process_webhook_capture_rechecks_release_against_database() {
		$order    = $this->create_authorized_order( 'ch_concurrent_release' );
		$order_id = $order->get_id();

		// The partial capture note is added after the release is first measured and before the lock,
		// so it stands in for the other process recording the release in between.
		$record_concurrently = static function () use ( $order_id, &$record_concurrently ) {
			remove_action( 'wp_insert_comment', $record_concurrently );

			wc_create_refund(
				[
					'order_id' => $order_id,
					'amount'   => '15.00',
				]
			);

			// Leaves the total this process had cached, as if the refund came from another process.
			// The key is WooCommerce's own, from WC_Order::get_total_refunded().
			wp_cache_set( WC_Cache_Helper::get_cache_prefix( 'orders' ) . 'total_refunded' . $order_id, 0, 'orders' );
		};
		add_action( 'wp_insert_comment', $record_concurrently );

		$this->mock_webhook_handler->process_webhook_capture( $this->build_capture_notification( 'charge.captured', 'ch_concurrent_release', [ 'amount_captured' => 500 ] ) );

		remove_action( 'wp_insert_comment', $record_concurrently );

		$this->assertCount( 1, wc_get_order( $order_id )->get_refunds() );
	}

	/**
	 * The customer was never charged the released amount, so its refund must not send the "partially
	 * refunded" email. A refund the merchant makes later on the same order must still send it.
	 */
	public function test_process_webhook_capture_skips_refund_email_for_release_only() {
		$order = $this->create_authorized_order( 'ch_release_email' );

		reset_phpmailer_instance();
		$this->mock_webhook_handler->process_webhook_capture( $this->build_capture_notification( 'charge.captured', 'ch_release_email', [ 'amount_captured' => 500 ] ) );
		$release_emails = $this->get_sent_partial_refund_emails();
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_refunds(), 'The release must be recorded as a refund.' );

		reset_phpmailer_instance();
		wc_create_refund(
			[
				'order_id' => $order->get_id(),
				'amount'   => '2.00',
			]
		);
		$merchant_refund_emails = $this->get_sent_partial_refund_emails();

		$this->assertCount( 0, $release_emails );
		$this->assertCount( 1, $merchant_refund_emails );
	}

	/**
	 * Returns the "partially refunded" emails sent since the mailer was last reset.
	 *
	 * @return array
	 */
	private function get_sent_partial_refund_emails(): array {
		return array_filter(
			tests_retrieve_phpmailer_instance()->mock_sent,
			static function ( $mail ) {
				return false !== stripos( $mail['subject'], 'partially refunded' );
			}
		);
	}

	/**
	 * When the release can't be recorded because a refund is in progress, nothing else will record
	 * it on current API versions, so the order must still be paid and the merchant told to add it.
	 */
	public function test_process_webhook_capture_asks_merchant_to_record_release_when_refund_locked() {
		$order = $this->create_authorized_order( 'ch_locked' );
		WC_Stripe_Order_Helper::get_instance()->lock_order_refund( $order );

		$this->mock_webhook_handler->process_webhook_capture( $this->build_capture_notification( 'charge.captured', 'ch_locked', [ 'amount_captured' => 500 ] ) );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::PROCESSING, $order->get_status() );
		$this->assertCount( 0, $order->get_refunds() );

		$notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );
		$this->assertCount( 1, preg_grep( '/could not be recorded as a refund/', $notes ) );
	}

	/**
	 * On older API versions, the release also arrives as charge.refunded, before or after
	 * charge.captured. Either way the order must end up paid, with the release refunded once.
	 *
	 * @dataProvider provider_release_refund_event_order
	 *
	 * @param string[] $event_order The charge events, in delivery order.
	 */
	public function test_process_webhook_capture_and_refund_record_release_once( array $event_order ) {
		// $15 of $20 captured: a duplicate $5 refund would still pass WooCommerce's over-refund
		// check, so only the stored Stripe refund ID prevents it.
		$order            = $this->create_authorized_order( 'ch_release_order' );
		$charge_overrides = [
			'amount_captured' => 1500,
			'amount_refunded' => 500,
			'refunds'         => (object) [
				'data' => [
					(object) [
						'id'     => 're_release_order',
						'amount' => 500,
					],
				],
			],
		];

		// With the refund event first, the capture event checks the charge with Stripe: only the
		// release is refunded, so the order must still be settled.
		$stub_charge_retrieval = $this->stub_charge_retrieval( 'ch_release_order', false );
		add_filter( 'pre_http_request', $stub_charge_retrieval, 10, 3 );

		foreach ( $event_order as $event_type ) {
			$notification = $this->build_capture_notification( $event_type, 'ch_release_order', $charge_overrides );
			if ( 'charge.refunded' === $event_type ) {
				$this->mock_webhook_handler->process_webhook_refund( $notification );
			} else {
				$this->mock_webhook_handler->process_webhook_capture( $notification );
			}
		}

		remove_filter( 'pre_http_request', $stub_charge_retrieval );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::PROCESSING, $order->get_status() );
		$this->assertSame( '20.00', $order->get_total() );
		$this->assertSame( '5.00', wc_format_decimal( $order->get_total_refunded(), 2 ) );
		$this->assertCount( 1, $order->get_refunds() );
	}

	/**
	 * Both delivery orders of the capture and refund events.
	 */
	public function provider_release_refund_event_order(): array {
		return [
			'refund event first'  => [ [ 'charge.refunded', 'charge.captured' ] ],
			'capture event first' => [ [ 'charge.captured', 'charge.refunded' ] ],
		];
	}

	/**
	 * A refund of all the captured money can be processed before a delayed charge.captured, whose
	 * charge still shows no refunds. Stripe keeps nothing then, so the order must not be marked paid,
	 * whether the refund is larger than the released amount or not.
	 *
	 * @dataProvider provider_captured_amount_refunded_first
	 *
	 * @param int    $captured_amount   The captured and then refunded amount, in cents.
	 * @param string $expected_refunded Expected total refunded on the order.
	 */
	public function test_process_webhook_capture_does_not_settle_order_refunded_before_capture( int $captured_amount, string $expected_refunded ) {
		$order = $this->create_authorized_order( 'ch_refunded_first' );

		$stub_charge_retrieval = $this->stub_charge_retrieval( 'ch_refunded_first', true );
		add_filter( 'pre_http_request', $stub_charge_retrieval, 10, 3 );

		$this->mock_webhook_handler->process_webhook_refund(
			$this->build_capture_notification(
				'charge.refunded',
				'ch_refunded_first',
				[
					'amount_captured' => $captured_amount,
					'amount_refunded' => $captured_amount,
					'refunded'        => true,
					'refunds'         => (object) [
						'data' => [
							(object) [
								'id'     => 're_captured_money',
								'amount' => $captured_amount,
							],
						],
					],
				]
			)
		);
		$this->mock_webhook_handler->process_webhook_capture(
			$this->build_capture_notification( 'charge.captured', 'ch_refunded_first', [ 'amount_captured' => $captured_amount ] )
		);

		remove_filter( 'pre_http_request', $stub_charge_retrieval );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::ON_HOLD, $order->get_status() );
		$this->assertNull( $order->get_date_paid() );
		$this->assertSame( $expected_refunded, wc_format_decimal( $order->get_total_refunded(), 2 ) );
	}

	/**
	 * When Stripe can't tell whether the charge was refunded, settling the order would stick, since
	 * a redelivered event skips the check once the order is paid. The delivery must fail with a
	 * plain 500 instead, so Stripe retries it, and leave the order unpaid.
	 */
	public function test_check_for_webhook_fails_capture_when_refund_check_is_unavailable() {
		$this->configure_webhook_secrets();
		$order = $this->create_authorized_order( 'ch_refund_check_down' );

		$this->mock_webhook_handler->process_webhook_refund(
			$this->build_capture_notification(
				'charge.refunded',
				'ch_refund_check_down',
				[
					'amount_captured' => 1500,
					'amount_refunded' => 1500,
					'refunded'        => true,
					'refunds'         => (object) [
						'data' => [
							(object) [
								'id'     => 're_captured_money',
								'amount' => 1500,
							],
						],
					],
				]
			)
		);

		$capture_event = $this->build_capture_notification( 'charge.captured', 'ch_refund_check_down', [ 'amount_captured' => 1500 ] );
		$event_body    = $this->build_webhook_event_body(
			[
				'id'   => 'evt_capture_refund_check_down',
				'type' => $capture_event->type,
				'data' => $capture_event->data,
			]
		);

		// Runs after dispatch_webhook()'s filter, which blocks every other outgoing request.
		$stub_charge_retrieval = $this->stub_charge_retrieval( 'ch_refund_check_down', null );
		add_filter( 'pre_http_request', $stub_charge_retrieval, 20, 3 );
		try {
			$status = $this->dispatch_signed_webhook( $event_body );
		} finally {
			remove_filter( 'pre_http_request', $stub_charge_retrieval, 20 );
		}

		$this->assertSame( 500, $status );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::ON_HOLD, $order->get_status() );
		$this->assertNull( $order->get_date_paid() );
	}

	/**
	 * Captured amounts of a $20 authorization: a refund larger than the $5 release, and one smaller
	 * than the $15 release, which the order alone can't tell apart from the release itself.
	 */
	public function provider_captured_amount_refunded_first(): array {
		return [
			'$15 captured and refunded' => [ 1500, '15.00' ],
			'$5 captured and refunded'  => [ 500, '5.00' ],
		];
	}

	/**
	 * Fakes Stripe's response for retrieving a charge, the call the capture event makes to check
	 * whether the charge was refunded since the event was created.
	 *
	 * @param string    $charge_id The charge ID.
	 * @param bool|null $refunded  Whether Stripe reports the charge as refunded in full, or null for a rate limit error.
	 * @return callable The pre_http_request filter.
	 */
	private function stub_charge_retrieval( string $charge_id, ?bool $refunded ): callable {
		return static function ( $return_value, $parsed_args, $url ) use ( $charge_id, $refunded ) {
			if ( WC_Stripe_API::ENDPOINT . 'charges/' . $charge_id !== $url ) {
				return $return_value;
			}

			if ( null === $refunded ) {
				return [
					'headers'  => [],
					'body'     => wp_json_encode(
						[
							'error' => [
								'type'    => 'invalid_request_error',
								'code'    => 'rate_limit',
								'message' => 'Too many requests hit the API too quickly.',
							],
						]
					),
					'response' => [
						'code'    => 429,
						'message' => 'Too Many Requests',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}

			return [
				'headers'  => [],
				'body'     => wp_json_encode(
					[
						'id'       => $charge_id,
						'object'   => 'charge',
						'refunded' => $refunded,
					]
				),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};
	}

	/**
	 * When a concurrent delivery records the release while this one is in flight, it must not be
	 * recorded again. The concurrent request is simulated from the order-note hook, which fires
	 * after the release is first measured and before the refund lock is taken.
	 */
	public function test_process_webhook_capture_does_not_record_release_recorded_concurrently() {
		// $15 of $20 captured: a second $5 refund would still pass WooCommerce's over-refund check.
		$order        = $this->create_authorized_order( 'ch_concurrent' );
		$notification = $this->build_capture_notification( 'charge.captured', 'ch_concurrent', [ 'amount_captured' => 1500 ] );

		$record_concurrently = static function ( $note_id, $noted_order ) use ( &$record_concurrently ) {
			remove_action( 'woocommerce_order_note_added', $record_concurrently );
			wc_create_refund(
				[
					'order_id' => $noted_order->get_id(),
					'amount'   => '5.00',
				]
			);
		};
		add_action( 'woocommerce_order_note_added', $record_concurrently, 10, 2 );

		$this->mock_webhook_handler->process_webhook_capture( $notification );

		remove_action( 'woocommerce_order_note_added', $record_concurrently );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::PROCESSING, $order->get_status() );
		$this->assertSame( '5.00', wc_format_decimal( $order->get_total_refunded(), 2 ) );
		$this->assertCount( 1, $order->get_refunds() );
	}

	/**
	 * Creates a Stripe order whose $20 charge is authorized but not captured yet.
	 *
	 * @param string $charge_id   The authorized charge ID.
	 * @param string $order_total The order total, lower than the authorization if the merchant edited the order.
	 * @return WC_Order
	 */
	private function create_authorized_order( string $charge_id, string $order_total = '20.00' ): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->set_currency( 'USD' );
		$order->set_total( $order_total );
		$order->set_transaction_id( $charge_id );
		$order->set_status( OrderStatus::ON_HOLD );
		WC_Stripe_Order_Helper::get_instance()->set_stripe_charge_captured( $order, false );
		$order->save();

		return $order;
	}

	/**
	 * Builds a charge event for a captured $20 authorization.
	 *
	 * @param string $type             The event type ('charge.captured' or 'charge.refunded').
	 * @param string $charge_id        The charge ID.
	 * @param array  $charge_overrides Charge properties to override the defaults.
	 * @return object
	 */
	private function build_capture_notification( string $type, string $charge_id, array $charge_overrides ): object {
		$charge = (object) array_merge(
			[
				'id'              => $charge_id,
				'object'          => 'charge',
				'captured'        => true,
				'amount'          => 2000,
				'amount_refunded' => 0,
				'currency'        => 'usd',
			],
			$charge_overrides
		);

		return (object) [
			'type' => $type,
			'data' => (object) [ 'object' => $charge ],
		];
	}

	/**
	 * Repeat unexpected-charge detections for the same PaymentIntent on the same order must be no-ops: only one
	 * note is added and the action fires exactly once, even when multiple webhook paths detect it.
	 */
	public function test_flag_unexpected_charge_is_idempotent_per_intent() {
		$intent_id = 'pi_dedup';

		$order = $this->create_order_with_intent( 'klarna_payments', $intent_id );

		// The same charge is detected first via charge.succeeded and then via charge.captured.
		$charge_overrides     = [
			'id'                     => 'py_dedup',
			'payment_method_details' => (object) [ 'type' => 'sepa_debit' ],
		];
		$charge_notification  = $this->build_charge_notification( 'charge.succeeded', $intent_id, $charge_overrides );
		$capture_notification = $this->build_charge_notification( 'charge.captured', $intent_id, $charge_overrides );

		$this->spy_on_unexpected_charge_detected();

		$this->mock_webhook_handler->process_webhook_charge_succeeded( $charge_notification );
		$this->mock_webhook_handler->process_webhook_capture( $capture_notification );

		$this->assertCount( 1, $this->captured_unexpected_charges );

		$notes            = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 10,
			]
		);
		$unexpected_notes = array_filter(
			$notes,
			static function ( $note ) use ( $intent_id ) {
				return false !== strpos( $note->content, $intent_id ) && false !== strpos( $note->content, 'unexpected' );
			}
		);
		$this->assertCount( 1, $unexpected_notes );
	}

	/**
	 * The unexpected-charge note must link to the Stripe dashboard for the charge's own mode
	 * (derived from the charge's `livemode`), not the gateway's configured test/live flag.
	 *
	 * @dataProvider provider_unexpected_charge_dashboard_mode
	 */
	public function test_unexpected_charge_note_dashboard_url_follows_charge_livemode( $livemode, $expected_url ) {
		$intent_id = 'pi_unexpected_mode';

		$order = $this->create_order_with_intent( 'cod', $intent_id );

		$charge_overrides = [ 'id' => 'py_unexpected_mode' ];
		if ( null !== $livemode ) {
			$charge_overrides['livemode'] = $livemode;
		}
		$notification = $this->build_charge_notification( 'charge.succeeded', $intent_id, $charge_overrides );

		$this->mock_webhook_handler->process_webhook_charge_succeeded( $notification );

		$this->assertStringContainsString( $expected_url, $this->get_latest_order_note_content( $order ) );
	}

	/**
	 * Data provider for test_unexpected_charge_note_dashboard_url_follows_charge_livemode.
	 *
	 * @return array
	 */
	public function provider_unexpected_charge_dashboard_mode() {
		return [
			'live charge links to live dashboard' => [ true, 'https://dashboard.stripe.com/payments/pi_unexpected_mode' ],
			'test charge links to test dashboard' => [ false, 'https://dashboard.stripe.com/test/payments/pi_unexpected_mode' ],
			'missing livemode falls back to test' => [ null, 'https://dashboard.stripe.com/test/payments/pi_unexpected_mode' ],
		];
	}

	/**
	 * When no order is linked yet, checkout session success defers processing via Action Scheduler.
	 *
	 * @return void
	 */
	public function test_process_checkout_session_success_defers_when_order_not_found(): void {
		$checkout_session_id = 'cs_test_deferred_no_order';

		$notification = (object) [
			'type' => 'checkout.session.completed',
			'data' => (object) [
				'object' => (object) [
					'id'             => $checkout_session_id,
					'payment_intent' => 'pi_test_deferred',
				],
			],
		];

		$start          = time();
		$mock_scheduler = $this->createMock( WC_Stripe_Action_Scheduler_Service::class );
		$mock_scheduler->expects( $this->once() )
			->method( 'schedule_job' )
			->with(
				$this->callback(
					function ( $timestamp ) use ( $start ) {
						$this->assertIsInt( $timestamp );
						$this->assertGreaterThanOrEqual( $start + 2 * MINUTE_IN_SECONDS, $timestamp );

						return true;
					}
				),
				'wc_stripe_deferred_webhook',
				$this->callback(
					function ( $args ) use ( $notification, $checkout_session_id ) {
						return isset( $args['type'], $args['data'], $args['notification'] )
							&& 'checkout.session.completed' === $args['type']
							&& isset( $args['data']['session_id'] )
							&& $checkout_session_id === $args['data']['session_id']
							&& $args['notification'] === $notification;
					}
				)
			);

		$handler = new WC_Stripe_Webhook_Handler();
		$prop    = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'action_scheduler_service' );
		$prop->setAccessible( true );
		$prop->setValue( $handler, $mock_scheduler );

		$handler->process_checkout_session_success( $notification );
	}

	/**
	 * Regression: when the order is found but its payment lock is held by a concurrent process
	 * (e.g. the order-received redirect handler holding it across a Stripe API call), settlement
	 * must be re-queued, otherwise the paid order is left stuck pending.
	 *
	 * @return void
	 */
	/** @dataProvider provide_order_changes_before_the_lock */
	public function test_handle_checkout_session_success_skips_an_order_changed_before_the_lock( string $change ): void {
		$checkout_session_id = 'cs_test_settled_before_lock';

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		WC_Stripe_Database_Cache::delete( 'checkout_session_lock_' . $checkout_session_id );
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		// Another request pays (for example reconciliation) or deletes the order right before the webhook gets the lock.
		$order_helper = $this->createPartialMock(
			WC_Stripe_Order_Helper::class,
			[ 'lock_order_payment', 'unlock_order_payment' ]
		);
		$order_helper->method( 'lock_order_payment' )->willReturnCallback(
			static function ( WC_Order $locked_order ) use ( $change ) {
				$current_order = wc_get_order( $locked_order->get_id() );
				if ( 'deleted' === $change ) {
					$current_order->delete( true );
				} else {
					$current_order->payment_complete( 'ch_settled_before_lock' );
				}
				return false;
			}
		);
		// Unlocking can save the order, so it must get the paid copy, never the pending one read before the lock.
		$order_helper->expects( 'deleted' === $change ? $this->never() : $this->once() )
			->method( 'unlock_order_payment' )
			->with(
				$this->callback(
					static function ( WC_Order $unlocked_order ) {
						return $unlocked_order->is_paid();
					}
				)
			);
		WC_Stripe_Order_Helper::set_instance( $order_helper );

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'process_checkout_session_payment' ] )
			->getMock();
		$handler->expects( $this->never() )->method( 'process_checkout_session_payment' );

		$notification = (object) [
			'type' => 'checkout.session.completed',
			'data' => (object) [
				'object' => (object) [
					'id'             => $checkout_session_id,
					'payment_intent' => 'pi_test_settled_before_lock',
					'amount_total'   => WC_Stripe_Helper::get_stripe_amount( (float) $order->get_total(), $order->get_currency() ),
					'currency'       => strtolower( $order->get_currency() ),
				],
			],
		];

		$this->assertFalse( $handler->process_checkout_session_success( $notification ) );
		if ( 'deleted' === $change ) {
			$this->assertFalse( wc_get_order( $order->get_id() ) );
		} else {
			$this->assertTrue( wc_get_order( $order->get_id() )->is_paid() );
		}
	}

	public static function provide_order_changes_before_the_lock(): array {
		return [
			'paid'    => [ 'paid' ],
			'deleted' => [ 'deleted' ],
		];
	}

	public function test_handle_checkout_session_success_requeues_when_order_payment_locked(): void {
		$checkout_session_id = 'cs_test_locked_requeue';

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		// Clear per-session caches so the handler doesn't short-circuit on a stale lock entry.
		WC_Stripe_Database_Cache::delete( 'checkout_session_lock_' . $checkout_session_id );
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		// Simulate a concurrent process holding the order payment lock.
		$order_helper = $this->createPartialMock(
			WC_Stripe_Order_Helper::class,
			[ 'lock_order_payment', 'unlock_order_payment' ]
		);
		$order_helper->method( 'lock_order_payment' )->willReturn( true );
		$order_helper->method( 'unlock_order_payment' );
		WC_Stripe_Order_Helper::set_instance( $order_helper );

		$notification = (object) [
			'type' => 'checkout.session.completed',
			'data' => (object) [
				'object' => (object) [
					'id'             => $checkout_session_id,
					'payment_intent' => 'pi_test_locked',
					'amount_total'   => WC_Stripe_Helper::get_stripe_amount( (float) $order->get_total(), $order->get_currency() ),
					'currency'       => strtolower( $order->get_currency() ),
				],
			],
		];

		$start          = time();
		$mock_scheduler = $this->createMock( WC_Stripe_Action_Scheduler_Service::class );
		$mock_scheduler->expects( $this->once() )
			->method( 'schedule_job' )
			->with(
				$this->callback(
					function ( $timestamp ) use ( $start ) {
						$this->assertIsInt( $timestamp );
						// The lock clears in ~1s, so the retry uses a short dedicated backoff rather than
						// the 2-minute deferred delay — the order must not sit pending that long.
						$this->assertGreaterThanOrEqual( $start + 10, $timestamp );
						$this->assertLessThan( $start + MINUTE_IN_SECONDS, $timestamp );

						return true;
					}
				),
				'wc_stripe_deferred_webhook',
				$this->callback(
					function ( $args ) use ( $checkout_session_id ) {
						return 'checkout.session.completed' === ( $args['type'] ?? '' )
							&& ( $args['data']['session_id'] ?? '' ) === $checkout_session_id;
					}
				)
			);

		$handler = new WC_Stripe_Webhook_Handler();
		$prop    = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'action_scheduler_service' );
		$prop->setAccessible( true );
		$prop->setValue( $handler, $mock_scheduler );

		$handler->process_checkout_session_success( $notification );

		// Settlement is deferred to the retry, so the order must still be unsettled.
		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::PENDING ) );
	}

	/**
	 * When a completed Checkout Session's PaymentIntent can't be fetched or has no charge yet, settlement
	 * must defer instead of fataling on `$charge->is_webhook_response = true` or giving up, and must leave
	 * the save-payment-method flag in place so the retry can save the SEPA mandate from the charge.
	 *
	 * @dataProvider provide_missing_charge_values
	 *
	 * @param mixed $missing_charge What get_latest_charge_from_intent() returns when there is no charge.
	 * @param bool  $intent_found   Whether get_intent_from_order() finds the PaymentIntent.
	 * @return void
	 */
	public function test_handle_checkout_session_success_defers_when_charge_missing( $missing_charge, bool $intent_found = true ): void {
		$checkout_session_id = 'cs_test_missing_charge_' . gettype( $missing_charge ) . ( $intent_found ? '' : '_no_intent' );
		$intent_id           = 'pi_test_missing_charge';
		$order_helper        = WC_Stripe_Order_Helper::get_instance();

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		$order_helper->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order_helper->update_should_save_stripe_payment_method( $order, true );
		$order->save_meta_data();

		WC_Stripe_Database_Cache::delete( 'checkout_session_lock_' . $checkout_session_id );
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$order_currency = $order->get_currency();
		if ( 'USD' === $order_currency ) {
			$presentment_currency = 'eur';
			$presentment_amount   = WC_Stripe_Helper::get_stripe_amount( round( 1.1 * (float) $order->get_total(), 2 ), $presentment_currency );
		} else {
			$presentment_currency = 'usd';
			$presentment_amount   = WC_Stripe_Helper::get_stripe_amount( round( 0.9 * (float) $order->get_total(), 2 ), $presentment_currency );
		}

		$notification = (object) [
			'type' => 'checkout.session.completed',
			'data' => (object) [
				'object' => (object) [
					'id'                  => $checkout_session_id,
					'payment_intent'      => $intent_id,
					'amount_total'        => WC_Stripe_Helper::get_stripe_amount( (float) $order->get_total(), $order_currency ),
					'currency'            => strtolower( $order_currency ),
					'presentment_details' => (object) [
						'presentment_amount'   => $presentment_amount,
						'presentment_currency' => $presentment_currency,
					],
				],
			],
		];

		$start          = time();
		$mock_scheduler = $this->createMock( WC_Stripe_Action_Scheduler_Service::class );
		$mock_scheduler->expects( $this->once() )
			->method( 'schedule_job' )
			->with(
				$this->callback(
					function ( $timestamp ) use ( $start ) {
						$this->assertIsInt( $timestamp );
						$this->assertGreaterThanOrEqual( $start + 10, $timestamp );
						$this->assertLessThan( $start + MINUTE_IN_SECONDS, $timestamp );

						return true;
					}
				),
				'wc_stripe_deferred_webhook',
				$this->callback(
					function ( $args ) use ( $checkout_session_id ) {
						return 'checkout.session.completed' === ( $args['type'] ?? '' )
							&& ( $args['data']['session_id'] ?? '' ) === $checkout_session_id
							&& 1 === (int) ( $args['data']['charge_retry_count'] ?? 0 )
							&& 0 === (int) ( $args['data']['retry_count'] ?? 0 );
					}
				)
			);

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_intent_from_order', 'get_latest_charge_from_intent', 'process_response' ] )
			->getMock();

		$intent = (object) array_merge(
			self::MOCK_PAYMENT_INTENT,
			[
				'id'             => $intent_id,
				'payment_method' => (object) [
					'id'   => 'pm_test_ideal',
					'type' => WC_Stripe_Payment_Methods::IDEAL,
				],
			]
		);
		// get_intent_from_order() returns false when Stripe answers the lookup with an error.
		$handler->method( 'get_intent_from_order' )->willReturn( $intent_found ? $intent : false );
		$handler->method( 'get_latest_charge_from_intent' )->willReturn( $missing_charge );
		$handler->expects( $this->never() )->method( 'process_response' );

		$prop = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'action_scheduler_service' );
		$prop->setAccessible( true );
		$prop->setValue( $handler, $mock_scheduler );

		$handler->process_checkout_session_success( $notification );

		$updated_order = wc_get_order( $order->get_id() );
		$this->assertTrue( $updated_order->has_status( OrderStatus::PENDING ) );
		$this->assertTrue( $order_helper->get_should_save_stripe_payment_method( $updated_order ) );
		$this->assertOrderHasNoteContaining(
			$updated_order,
			'Local currency purchase via Adaptive Pricing. Amount paid was: '
				. strtoupper( $presentment_currency ) . ' '
				. WC_Stripe_Helper::get_woocommerce_amount_from_stripe_amount( $presentment_amount, $presentment_currency )
		);
	}

	/**
	 * Data provider for test_handle_checkout_session_success_defers_when_charge_missing.
	 *
	 * `get_latest_charge_from_intent()` returns null when the intent has no charge, and an empty
	 * string when `get_charge_object()` is given an empty charge ID.
	 *
	 * @return array<string, array{0: mixed, 1?: bool}>
	 */
	public function provide_missing_charge_values(): array {
		return [
			'null charge'          => [ null ],
			'empty string charge'  => [ '' ],
			'intent lookup failed' => [ null, false ],
		];
	}

	/**
	 * The Adaptive Pricing order note is recorded on the first pass, even when settlement defers
	 * for a failed intent lookup or a missing charge, and is not repeated when the retry settles the order.
	 *
	 * @dataProvider provide_first_pass_intent_lookup_fails
	 *
	 * @param bool $first_intent_lookup_fails Whether the first pass defers on the intent lookup rather than the charge.
	 * @return void
	 */
	public function test_adaptive_pricing_note_added_once_across_missing_charge_retry( bool $first_intent_lookup_fails ): void {
		$checkout_session_id = 'cs_test_ap_note_once' . ( $first_intent_lookup_fails ? '_no_intent' : '' );
		$order_helper        = WC_Stripe_Order_Helper::get_instance();

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		$order_helper->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		WC_Stripe_Database_Cache::delete( 'checkout_session_lock_' . $checkout_session_id );
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$notification = (object) [
			'type' => 'checkout.session.completed',
			'data' => (object) [
				'object' => (object) [
					'id'                  => $checkout_session_id,
					'payment_intent'      => 'pi_test_ap_note_once',
					'amount_total'        => WC_Stripe_Helper::get_stripe_amount( (float) $order->get_total(), $order->get_currency() ),
					'currency'            => strtolower( $order->get_currency() ),
					'presentment_details' => (object) [
						'presentment_amount'   => 7800,
						'presentment_currency' => 'eur',
					],
				],
			],
		];

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_intent_from_order', 'get_latest_charge_from_intent', 'process_response' ] )
			->getMock();

		$intent = (object) array_merge(
			self::MOCK_PAYMENT_INTENT,
			[
				'payment_method' => null,
			]
		);
		$charge = (object) self::MOCK_PAYMENT_INTENT['charges']['data'][0];
		if ( $first_intent_lookup_fails ) {
			$handler->method( 'get_intent_from_order' )->willReturnOnConsecutiveCalls( false, $intent );
			$handler->method( 'get_latest_charge_from_intent' )->willReturn( $charge );
		} else {
			$handler->method( 'get_intent_from_order' )->willReturn( $intent );
			$handler->method( 'get_latest_charge_from_intent' )->willReturnOnConsecutiveCalls( null, $charge );
		}
		$handler->expects( $this->once() )->method( 'process_response' );

		// One job re-queues the deferred event, the other backfills the intent metadata once the retry settles.
		$mock_scheduler = $this->createMock( WC_Stripe_Action_Scheduler_Service::class );
		$mock_scheduler->expects( $this->exactly( 2 ) )->method( 'schedule_job' );
		$prop = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'action_scheduler_service' );
		$prop->setAccessible( true );
		$prop->setValue( $handler, $mock_scheduler );

		$count_adaptive_pricing_notes = function () use ( $order ): int {
			$notes = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
			return count(
				array_filter(
					$notes,
					static function ( $note ) {
						return false !== strpos( $note->content, 'Local currency purchase via Adaptive Pricing' );
					}
				)
			);
		};

		$handler->process_checkout_session_success( $notification );
		$this->assertSame( 1, $count_adaptive_pricing_notes() );
		$this->assertTrue( $order_helper->is_stripe_adaptive_pricing_note_recorded( wc_get_order( $order->get_id() ), 'EUR', '78.00' ) );

		$handler->process_checkout_session_success( $notification );
		$this->assertSame( 1, $count_adaptive_pricing_notes() );
	}

	/**
	 * Data provider for test_adaptive_pricing_note_added_once_across_missing_charge_retry.
	 *
	 * @return array<string, array{0: bool}>
	 */
	public function provide_first_pass_intent_lookup_fails(): array {
		return [
			'charge missing on first pass'      => [ false ],
			'intent lookup fails on first pass' => [ true ],
		];
	}

	/**
	 * A deferred missing-charge retry must bump only the charge retry count, stop once that limit is
	 * reached, and neither consume nor be blocked by the order lookup retry count. The webhook action
	 * waits while the event is re-queued, and fires once the retries give up.
	 *
	 * @dataProvider provide_missing_charge_deferred_retry_counts
	 *
	 * @param int  $retry_count        Order lookup retry count carried by the deferred job.
	 * @param int  $charge_retry_count Missing-charge retry count carried by the deferred job.
	 * @param bool $expect_requeue     Whether another job should be scheduled.
	 */
	public function test_missing_charge_deferred_retry_bumps_count_until_limit( int $retry_count, int $charge_retry_count, bool $expect_requeue ): void {
		$checkout_session_id = 'cs_test_missing_charge_retry_' . $retry_count . '_' . $charge_retry_count;
		$intent_id           = 'pi_test_missing_charge_retry_' . $retry_count . '_' . $charge_retry_count;

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		WC_Stripe_Database_Cache::delete( 'checkout_session_lock_' . $checkout_session_id );
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$notification = (object) [
			'type' => 'checkout.session.completed',
			'data' => (object) [
				'object' => (object) [
					'id'             => $checkout_session_id,
					'payment_intent' => $intent_id,
					'amount_total'   => WC_Stripe_Helper::get_stripe_amount( (float) $order->get_total(), $order->get_currency() ),
					'currency'       => strtolower( $order->get_currency() ),
				],
			],
		];

		$start          = time();
		$mock_scheduler = $this->createMock( WC_Stripe_Action_Scheduler_Service::class );
		if ( $expect_requeue ) {
			$mock_scheduler->expects( $this->once() )
				->method( 'schedule_job' )
				->with(
					$this->callback(
						function ( $timestamp ) use ( $start ) {
							$this->assertIsInt( $timestamp );
							$this->assertGreaterThanOrEqual( $start + 10, $timestamp );
							$this->assertLessThan( $start + MINUTE_IN_SECONDS, $timestamp );

							return true;
						}
					),
					'wc_stripe_deferred_webhook',
					$this->callback(
						function ( $args ) use ( $checkout_session_id, $retry_count, $charge_retry_count ) {
							return 'checkout.session.completed' === ( $args['type'] ?? '' )
								&& ( $args['data']['session_id'] ?? '' ) === $checkout_session_id
								&& (int) ( $args['data']['retry_count'] ?? 0 ) === $retry_count
								&& ( $charge_retry_count + 1 ) === (int) ( $args['data']['charge_retry_count'] ?? 0 );
						}
					)
				);
		} else {
			$mock_scheduler->expects( $this->never() )->method( 'schedule_job' );
		}

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_intent_from_order', 'get_latest_charge_from_intent', 'process_response' ] )
			->getMock();

		$handler->method( 'get_intent_from_order' )
			->willReturn(
				(object) array_merge(
					self::MOCK_PAYMENT_INTENT,
					[
						'id'             => $intent_id,
						'payment_method' => null,
					]
				)
			);
		$handler->method( 'get_latest_charge_from_intent' )->willReturn( null );
		$handler->expects( $this->never() )->method( 'process_response' );

		$prop = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'action_scheduler_service' );
		$prop->setAccessible( true );
		$prop->setValue( $handler, $mock_scheduler );

		$received = 0;
		$listener = static function () use ( &$received ) {
			++$received;
		};
		add_action( 'wc_stripe_webhook_received', $listener );

		try {
			$handler->process_deferred_webhook(
				'checkout.session.completed',
				[
					'session_id'         => $checkout_session_id,
					'retry_count'        => $retry_count,
					'charge_retry_count' => $charge_retry_count,
				],
				$notification
			);
		} finally {
			remove_action( 'wc_stripe_webhook_received', $listener );
		}

		if ( $expect_requeue ) {
			$this->assertSame( 0, $received );
		} else {
			$this->assertSame( 1, $received );
		}

		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::PENDING ) );
	}

	/**
	 * Data provider for test_missing_charge_deferred_retry_bumps_count_until_limit.
	 *
	 * @return array<string, array{0: int, 1: int, 2: bool}>
	 */
	public function provide_missing_charge_deferred_retry_counts(): array {
		return [
			'retry below the limit increments the count'        => [ 0, 1, true ],
			'last permitted retry increments the count'         => [ 0, 2, true ],
			'retry limit schedules no further job'              => [ 0, 3, false ],
			'exhausted order lookup retries do not block'       => [ 3, 0, true ],
			'order lookup retry count is carried, not consumed' => [ 2, 1, true ],
			'charge limit applies regardless of order lookups'  => [ 1, 3, false ],
		];
	}

	/**
	 * Regression: when the order is locked and settlement is re-queued, process_webhook must NOT fire
	 * wc_stripe_webhook_received on this live pass. Settlement hasn't happened yet; the action fires
	 * once from the retry. Firing here would double-dispatch and run before the payment settles.
	 *
	 * @return void
	 */
	public function test_process_webhook_skips_received_action_when_order_payment_locked(): void {
		$checkout_session_id = 'cs_test_locked_no_action';

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		WC_Stripe_Database_Cache::delete( 'checkout_session_lock_' . $checkout_session_id );
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$order_helper = $this->createPartialMock(
			WC_Stripe_Order_Helper::class,
			[ 'lock_order_payment', 'unlock_order_payment' ]
		);
		$order_helper->method( 'lock_order_payment' )->willReturn( true );
		$order_helper->method( 'unlock_order_payment' );
		WC_Stripe_Order_Helper::set_instance( $order_helper );

		$notification = (object) [
			'type' => 'checkout.session.completed',
			'data' => (object) [
				'object' => (object) [
					'id'             => $checkout_session_id,
					'payment_intent' => 'pi_test_locked_no_action',
					'amount_total'   => WC_Stripe_Helper::get_stripe_amount( (float) $order->get_total(), $order->get_currency() ),
					'currency'       => strtolower( $order->get_currency() ),
				],
			],
		];

		$handler = new WC_Stripe_Webhook_Handler();
		$prop    = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'action_scheduler_service' );
		$prop->setAccessible( true );
		$prop->setValue( $handler, $this->createMock( WC_Stripe_Action_Scheduler_Service::class ) );

		$fired    = 0;
		$listener = function () use ( &$fired ) {
			++$fired;
		};
		add_action( 'wc_stripe_webhook_received', $listener );

		try {
			$handler->process_webhook( wp_json_encode( $notification ) );
		} finally {
			remove_action( 'wc_stripe_webhook_received', $listener );
		}

		$this->assertSame( 0, $fired, 'wc_stripe_webhook_received must not fire while settlement is deferred.' );
	}

	/**
	 * Deferred checkout session success events should run handle_checkout_session_success when the job executes.
	 *
	 * @param string $event_type Stripe event type.
	 * @return void
	 * @dataProvider provide_deferred_checkout_session_success_event_types
	 */
	public function test_process_deferred_webhook_invokes_handle_checkout_session_success( string $event_type ): void {
		$checkout_session_id = 'cs_test_deferred_job';

		$notification = (object) [
			'type' => $event_type,
			'data' => (object) [
				'object' => (object) [
					'id'             => $checkout_session_id,
					'payment_intent' => 'pi_test_job',
				],
			],
		];

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'handle_checkout_session_success' ] )
			->getMock();

		$handler->expects( $this->once() )
			->method( 'handle_checkout_session_success' )
			->with(
				$this->callback(
					function ( $passed ) use ( $notification ) {
						return is_object( $passed )
							&& isset( $passed->type )
							&& $notification->type === $passed->type
							&& isset( $passed->data->object->id )
							&& $notification->data->object->id === $passed->data->object->id;
					}
				)
			);

		$handler->process_deferred_webhook(
			$event_type,
			[ 'session_id' => $checkout_session_id ],
			$notification
		);
	}

	/**
	 * The handler instance is shared by every job in an Action Scheduler batch, including order
	 * reconciliation checks, so a deferred event must not report an order an earlier job resolved.
	 */
	public function test_process_deferred_webhook_does_not_report_an_order_resolved_by_an_earlier_job(): void {
		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->setMethods( [ 'handle_checkout_session_success' ] )
			->getMock();
		$handler->method( 'handle_checkout_session_success' )->willReturn( false );
		$resolved_order = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'resolved_order' );
		$resolved_order->setAccessible( true );
		$resolved_order->setValue( $handler, WC_Helper_Order::create_order() );

		$received_orders = [];
		$received_action = static function ( $webhook_type, $event, $order ) use ( &$received_orders ) {
			$received_orders[] = $order;
		};
		add_action( 'wc_stripe_webhook_received', $received_action, 10, 3 );
		try {
			$handler->process_deferred_webhook(
				'checkout.session.completed',
				[ 'session_id' => 'cs_test_deferred_without_order' ],
				(object) [
					'type' => 'checkout.session.completed',
					'data' => (object) [ 'object' => (object) [ 'id' => 'cs_test_deferred_without_order' ] ],
				]
			);
		} finally {
			remove_action( 'wc_stripe_webhook_received', $received_action, 10 );
		}

		$this->assertSame( [ null ], $received_orders );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function provide_deferred_checkout_session_success_event_types(): array {
		return [
			'checkout.session.completed'               => [ 'checkout.session.completed' ],
			'checkout.session.async_payment_succeeded' => [ 'checkout.session.async_payment_succeeded' ],
		];
	}

	/**
	 * An Adaptive Pricing session with no linked order yet must be re-queued a bounded number
	 * of times instead of being dropped on the first deferred miss.
	 *
	 * @param int      $retry_count      Retry count carried by the deferred job being executed.
	 * @param int|null $expected_requeue Retry count of the re-queued job, or null when the handler gives up.
	 * @dataProvider provide_adaptive_pricing_order_lookup_retry_counts
	 */
	public function test_deferred_adaptive_pricing_session_without_order_retries_are_bounded( int $retry_count, ?int $expected_requeue ): void {
		$checkout_session_id = 'cs_test_ap_retry_' . $retry_count;

		WC_Stripe_Database_Cache::delete( 'checkout_session_lock_' . $checkout_session_id );
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$notification = (object) [
			'type' => 'checkout.session.completed',
			'data' => (object) [
				'object' => (object) [
					'id'             => $checkout_session_id,
					'payment_intent' => 'pi_test_ap_retry',
					'metadata'       => (object) [
						'checkout_type' => WC_Stripe_Checkout_Sessions_Ajax_Handler::ADAPTIVE_PRICING_CHECKOUT_TYPE,
					],
				],
			],
		];

		$start          = time();
		$mock_scheduler = $this->createMock( WC_Stripe_Action_Scheduler_Service::class );

		if ( null === $expected_requeue ) {
			$mock_scheduler->expects( $this->never() )->method( 'schedule_job' );
		} else {
			$mock_scheduler->expects( $this->once() )
				->method( 'schedule_job' )
				->with(
					$this->callback(
						function ( $timestamp ) use ( $start ) {
							$this->assertIsInt( $timestamp );
							$this->assertGreaterThanOrEqual( $start + 2 * MINUTE_IN_SECONDS, $timestamp );

							return true;
						}
					),
					'wc_stripe_deferred_webhook',
					$this->callback(
						function ( $args ) use ( $checkout_session_id, $expected_requeue ) {
							return 'checkout.session.completed' === ( $args['type'] ?? '' )
								&& ( $args['data']['session_id'] ?? '' ) === $checkout_session_id
								&& ( $args['data']['retry_count'] ?? null ) === $expected_requeue;
						}
					)
				);
		}

		$handler = new WC_Stripe_Webhook_Handler();
		$prop    = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'action_scheduler_service' );
		$prop->setAccessible( true );
		$prop->setValue( $handler, $mock_scheduler );

		$fired    = 0;
		$listener = function () use ( &$fired ) {
			++$fired;
		};
		add_action( 'wc_stripe_webhook_received', $listener );

		try {
			$handler->process_deferred_webhook(
				'checkout.session.completed',
				[
					'session_id'  => $checkout_session_id,
					'retry_count' => $retry_count,
				],
				$notification
			);
		} finally {
			remove_action( 'wc_stripe_webhook_received', $listener );
		}

		if ( null !== $expected_requeue ) {
			$this->assertSame( 0, $fired, 'wc_stripe_webhook_received must not fire while the event is re-queued awaiting its order.' );
		}
	}

	/**
	 * @return array<string, array{0: int, 1: int|null}>
	 */
	public function provide_adaptive_pricing_order_lookup_retry_counts(): array {
		return [
			'first deferred run re-queues'   => [ 0, 1 ],
			'second deferred run re-queues'  => [ 1, 2 ],
			'last allowed retry re-queues'   => [ 2, 3 ],
			'max retries reached — gives up' => [ 3, null ],
		];
	}

	/**
	 * Deferred checkout session failure events should run handle_checkout_session_failure when the job executes.
	 *
	 * @param string $event_type Stripe event type.
	 * @return void
	 * @dataProvider provide_deferred_checkout_session_failure_event_types
	 */
	public function test_process_deferred_webhook_invokes_handle_checkout_session_failure( string $event_type ): void {
		$checkout_session_id = 'cs_test_deferred_failure_job';

		$notification = (object) [
			'type' => $event_type,
			'data' => (object) [
				'object' => (object) [
					'id'             => $checkout_session_id,
					'payment_intent' => 'pi_test_failure_job',
				],
			],
		];

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'handle_checkout_session_failure' ] )
			->getMock();

		$handler->expects( $this->once() )
			->method( 'handle_checkout_session_failure' )
			->with(
				$this->callback(
					function ( $passed ) use ( $notification ) {
						return is_object( $passed )
							&& isset( $passed->type )
							&& $notification->type === $passed->type
							&& isset( $passed->data->object->id )
							&& $notification->data->object->id === $passed->data->object->id;
					}
				)
			);

		$handler->process_deferred_webhook(
			$event_type,
			[ 'session_id' => $checkout_session_id ],
			$notification
		);
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public function provide_deferred_checkout_session_failure_event_types(): array {
		return [
			'checkout.session.expired'              => [ 'checkout.session.expired' ],
			'checkout.session.async_payment_failed' => [ 'checkout.session.async_payment_failed' ],
		];
	}

	/**
	 * Test for `process_webhook_charge_failed`.
	 *
	 * @param string $order_status       The order status.
	 * @param bool   $order_status_final Whether the order status is final.
	 * @param string $charge_id          The charge ID.
	 * @param array  $event              The event type.
	 * @param string $expected_status    The expected order status.
	 * @param string $expected_note      The expected order note.
	 * @return void
	 * @dataProvider provide_test_process_webhook_charge_failed
	 */
	public function test_process_webhook_charge_failed(
		$order_status,
		$order_status_final,
		$charge_id,
		$event,
		$expected_status,
		$expected_note
	) {
		$order = WC_Helper_Order::create_order();
		$order->set_status( $order_status );
		$order->set_transaction_id( $charge_id );
		if ( $order_status_final ) {
			$order->update_meta_data( '_stripe_status_final', true );
		}
		$order->save();

		$notification = (object) [
			'type' => $event,
			'data' => (object) [
				'object' => (object) [
					'id' => 'ch_fQpkNKxmUrZ8t4CT7EHGS3Rg',
				],
			],
		];

		$this->mock_webhook_handler->process_webhook_charge_failed( $notification );

		if ( $charge_id ) { // Order not found charge ID.
			$final_order = wc_get_order( $order->get_id() );
			$this->assertEquals( $expected_status, $final_order->get_status() );

			if ( $expected_note ) {
				$this->assertContains( $expected_note, $this->get_order_note_contents( $final_order->get_id() ) );
			}
		}
	}

	/**
	 * Provider for `test_process_webhook_charge_failed`.
	 *
	 * @return array
	 */
	public function provide_test_process_webhook_charge_failed() {
		return [
			'order already failed'                                     => [
				'order status'       => OrderStatus::FAILED,
				'order status final' => false,
				'charge id'          => 'ch_fQpkNKxmUrZ8t4CT7EHGS3Rg',
				'event'              => 'charge.failed',
				'expected status'    => OrderStatus::FAILED,
				'expected note'      => '',
			],
			'charge failed event, order already with the final status' => [
				'order status'       => OrderStatus::ON_HOLD,
				'order status final' => true,
				'charge id'          => 'ch_fQpkNKxmUrZ8t4CT7EHGS3Rg',
				'event'              => 'charge.failed',
				'expected status'    => OrderStatus::ON_HOLD,
				'expected note'      => 'This payment failed to clear.',
			],
			'charge failed event'                                      => [
				'order status'       => OrderStatus::ON_HOLD,
				'order status final' => false,
				'charge id'          => 'ch_fQpkNKxmUrZ8t4CT7EHGS3Rg',
				'event'              => 'charge.failed',
				'expected status'    => OrderStatus::FAILED,
				'expected note'      => 'This payment failed to clear. Order status changed from On hold to Failed.',
			],
			'charge expired event'                                     => [
				'order status'       => OrderStatus::ON_HOLD,
				'order status final' => false,
				'charge id'          => 'ch_fQpkNKxmUrZ8t4CT7EHGS3Rg',
				'event'              => 'charge.expired',
				'expected status'    => OrderStatus::FAILED,
				'expected note'      => 'This payment has expired. Order status changed from On hold to Failed.',
			],
		];
	}

	/**
	 * Builds a pre_http_request stub for the "list Checkout Sessions by PaymentIntent" lookup.
	 *
	 * @param string      $intent_id           PaymentIntent the failed event references.
	 * @param string|null $checkout_session_id Session to return, or null to simulate no match.
	 * @param bool        $called              Set to true when the lookup endpoint is hit.
	 * @return callable
	 */
	private function stub_checkout_session_lookup( string $intent_id, ?string $checkout_session_id, &$called = false ) {
		return function ( $return_value, $parsed_args, $url ) use ( $intent_id, $checkout_session_id, &$called ) {
			$expected_url = WC_Stripe_API::ENDPOINT . 'checkout/sessions?payment_intent=' . $intent_id . '&limit=1';
			if ( $url !== $expected_url ) {
				return $return_value;
			}
			$called = true;
			$data   = null === $checkout_session_id ? [] : [
				[
					'id'             => $checkout_session_id,
					'payment_intent' => $intent_id,
				],
			];
			return [
				'headers'  => [],
				'body'     => wp_json_encode(
					[
						'object' => 'list',
						'data'   => $data,
					]
				),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};
	}

	/**
	 * Adaptive Pricing declines leave the order linked only to its Checkout Session — the failed
	 * intent carries no order metadata and the intent ID isn't stored on the order. The handler runs
	 * the (extra) session lookup only for intents flagged as Checkout Session intents, and marks the
	 * order failed when the session resolves it.
	 *
	 * @dataProvider provide_process_payment_intent_checkout_session_fallback
	 *
	 * @param bool   $has_marker       Whether the failed intent carries the Adaptive Pricing checkout_type.
	 * @param bool   $session_resolves Whether Stripe returns the order's Checkout Session for the intent.
	 * @param bool   $expect_lookup    Whether the session lookup should be attempted.
	 * @param string $expected_status  The order status after processing.
	 */
	public function test_process_payment_intent_checkout_session_fallback(
		bool $has_marker,
		bool $session_resolves,
		bool $expect_lookup,
		string $expected_status
	): void {
		$checkout_session_id = 'cs_test_pi_fallback';
		$intent_id           = 'pi_test_pi_fallback';

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		$lookup_called   = false;
		$pre_http_filter = $this->stub_checkout_session_lookup( $intent_id, $session_resolves ? $checkout_session_id : null, $lookup_called );
		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );

		$intent = [
			'id'                 => $intent_id,
			'last_payment_error' => (object) [ 'message' => 'Your card was declined.' ],
		];
		if ( $has_marker ) {
			$intent['metadata'] = (object) [ 'checkout_type' => WC_Stripe_Checkout_Sessions_Ajax_Handler::ADAPTIVE_PRICING_CHECKOUT_TYPE ];
		}

		$notification = (object) [
			'type' => 'payment_intent.payment_failed',
			'data' => (object) [
				'object' => (object) $intent,
			],
		];

		$this->mock_webhook_handler->process_payment_intent( $notification );
		remove_filter( 'pre_http_request', $pre_http_filter );

		$this->assertSame( $expect_lookup, $lookup_called );
		$this->assertSame( $expected_status, wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * Data provider for `test_process_payment_intent_checkout_session_fallback`.
	 *
	 * @return array<string, array{0: bool, 1: bool, 2: bool, 3: string}>
	 */
	public function provide_process_payment_intent_checkout_session_fallback(): array {
		return [
			'flagged intent, session resolves -> order failed'       => [ true, true, true, OrderStatus::FAILED ],
			'flagged intent, no matching session -> order untouched' => [ true, false, true, OrderStatus::PENDING ],
			'unflagged intent -> lookup skipped, order untouched'    => [ false, true, false, OrderStatus::PENDING ],
		];
	}

	/**
	 * charge.failed is intentionally not used to resolve declined Adaptive Pricing orders — the
	 * paired payment_intent.payment_failed event handles that — so it must not run the session lookup.
	 */
	public function test_process_webhook_charge_failed_does_not_resolve_declined_adaptive_pricing_order_via_checkout_session() {
		$checkout_session_id = 'cs_test_charge_no_resolve';
		$intent_id           = 'pi_test_charge_no_resolve';

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		$lookup_called   = false;
		$pre_http_filter = $this->stub_checkout_session_lookup( $intent_id, $checkout_session_id, $lookup_called );
		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );

		$notification = (object) [
			'type' => 'charge.failed',
			'data' => (object) [
				'object' => (object) [
					'id'             => 'ch_test_no_resolve',
					'payment_intent' => $intent_id,
				],
			],
		];

		$this->mock_webhook_handler->process_webhook_charge_failed( $notification );
		remove_filter( 'pre_http_request', $pre_http_filter );

		$this->assertFalse( $lookup_called, 'charge.failed must not trigger the Checkout Session lookup.' );
		$final_order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::PENDING, $final_order->get_status() );
	}

	/**
	 * Test for `process_webhook_dispute`.
	 *
	 * @param bool $order_status_final Whether the order status is final.
	 * @param string $dispute_status   The dispute status.
	 * @param string $expected_status  The expected order status.
	 * @param string $expected_note    The expected order note.
	 * @return void
	 * @dataProvider provide_test_process_webhook_dispute
	 */
	public function test_process_webhook_dispute( $order_status, $order_status_final, $dispute_status, $expected_status, $expected_note ) {
		$charge_id = 'ch_fQpkNKxmUrZ8t4CT7EHGS3Rg';

		$order = WC_Helper_Order::create_order();
		$order->set_status( $order_status );
		$order->set_transaction_id( $charge_id );
		if ( $order_status_final ) {
			$order->update_meta_data( '_stripe_status_final', true );
		}
		$order->save();

		$notification = (object) [
			'type' => 'charge.dispute.created',
			'data' => (object) [
				'object' => (object) [
					'charge' => $charge_id,
					'status' => $dispute_status,
				],
			],
		];

		$this->mock_webhook_handler->process_webhook_dispute( $notification );

		$final_order = wc_get_order( $order->get_id() );

		$this->assertSame( $expected_status, $final_order->get_status() );
		$this->assert_order_has_note_matching( $expected_note, $final_order->get_id() );
	}

	/**
	 * Provider for `test_process_webhook_dispute`.
	 *
	 * @return array
	 */
	public function provide_test_process_webhook_dispute() {
		return [
			'response needed, order status not final'                      => [
				'order status'       => OrderStatus::PROCESSING,
				'order status final' => false,
				'dispute status'     => 'needs_response',
				'expected status'    => OrderStatus::ON_HOLD,
				'expected note'      => '/A dispute was created for this order. Response is needed./',
			],
			'response needed, order status not final, status is cancelled' => [
				'order status'       => OrderStatus::CANCELLED,
				'order status final' => false,
				'dispute status'     => 'needs_response',
				'expected status'    => OrderStatus::CANCELLED,
				'expected note'      => '/A dispute was created for this order. Response is needed./',
			],
			'response needed, order status final'                          => [
				'order status'       => OrderStatus::PROCESSING,
				'order status final' => true,
				'dispute status'     => 'needs_response',
				'expected status'    => OrderStatus::PROCESSING,
				'expected note'      => '/A dispute was created for this order. Response is needed./',
			],
			'response not needed, order status not final'                  => [
				'order status'       => OrderStatus::PROCESSING,
				'order status final' => false,
				'dispute status'     => 'lost',
				'expected status'    => OrderStatus::ON_HOLD,
				'expected note'      => '/A dispute was created for this order. Order status changed from Processing to On hold./',
			],
		];
	}

	/**
	 * Test that dispute creation does not send the failed order email by default, but can be overridden by a filter.
	 *
	 * @dataProvider provide_dispute_creation_email_test_cases
	 *
	 * @param bool|null $filter_result Whether the filter should return true or false, or null to not specify a filter.
	 * @param bool      $expect_email  Whether the email should be sent.
	 * @return void
	 */
	public function test_dispute_creation_email_handling( ?bool $filter_result, bool $expect_email ): void {
		$charge_id = 'ch_test_dispute';

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PROCESSING );
		$order->set_transaction_id( $charge_id );
		$order->save();

		$notification = (object) [
			'type' => 'charge.dispute.created',
			'data' => (object) [
				'object' => (object) [
					'charge' => $charge_id,
					'status' => 'needs_response',
				],
			],
		];

		$webhook_handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'send_failed_order_email' ] )
			->getMock();
		$webhook_handler->expects( $expect_email ? $this->once() : $this->never() )->method( 'send_failed_order_email' );

		$send_email_filter = null;
		$passed_order_id   = null;
		if ( null !== $filter_result ) {
			$send_email_filter = function ( $should_send, $order_id ) use ( $filter_result, &$passed_order_id ) {
				$passed_order_id = $order_id;
				return $filter_result;
			};
			add_filter( 'wc_stripe_send_failed_order_email_for_dispute', $send_email_filter, 10, 2 );
		}

		try {
			$webhook_handler->process_webhook_dispute( $notification );
		} finally {
			if ( null !== $send_email_filter ) {
				remove_filter( 'wc_stripe_send_failed_order_email_for_dispute', $send_email_filter, 10 );
			}
		}

		// If we specified a filter, ensure that the filter was called with the expected order ID.
		if ( null !== $send_email_filter ) {
			$this->assertSame( $order->get_id(), $passed_order_id );
		}

		$this->assertSame( OrderStatus::ON_HOLD, wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * Data provider for {@see test_dispute_creation_email_handling()}.
	 *
	 * @return array
	 */
	public static function provide_dispute_creation_email_test_cases(): array {
		return [
			'no filter does not send email'    => [ null, false ],
			'filter true sends email'          => [ true, true ],
			'filter false does not send email' => [ false, false ],
		];
	}

	/**
	 * Test for `process_webhook_dispute_closed`.
	 *
	 * @dataProvider provide_test_process_webhook_dispute_closed
	 *
	 * @since x.x.x
	 *
	 * @param string $initial_status  The order status before dispute.
	 * @param string $dispute_status  The dispute closed status ('lost', 'won', 'warning_closed').
	 * @param string $expected_status The expected final order status.
	 * @param string $expected_note   The expected note pattern.
	 * @return void
	 */
	public function test_process_webhook_dispute_closed( string $initial_status, string $dispute_status, string $expected_status, string $expected_note ): void {
		$charge_id = 'ch_test_dispute_closed_' . $dispute_status;

		$order = WC_Helper_Order::create_order();
		$order->set_status( $initial_status );
		$order->set_transaction_id( $charge_id );
		$order->save();

		// Simulate dispute creation putting order on hold.
		$notification_created = (object) [
			'type' => 'charge.dispute.created',
			'data' => (object) [
				'object' => (object) [
					'charge' => $charge_id,
					'status' => 'needs_response',
				],
			],
		];
		$this->mock_webhook_handler->process_webhook_dispute( $notification_created );
		$this->assertSame( OrderStatus::ON_HOLD, wc_get_order( $order->get_id() )->get_status() );

		// Simulate dispute closed notification.
		$notification_closed = (object) [
			'type' => 'charge.dispute.closed',
			'data' => (object) [
				'object' => (object) [
					'charge' => $charge_id,
					'status' => $dispute_status,
				],
			],
		];
		$this->mock_webhook_handler->process_webhook_dispute_closed( $notification_closed );

		$final_order = wc_get_order( $order->get_id() );
		$this->assertSame( $expected_status, $final_order->get_status() );
		$this->assert_order_has_note_matching( $expected_note, $final_order->get_id() );
	}

	/**
	 * Provider for {@see test_process_webhook_dispute_closed()}.
	 *
	 * @return array
	 */
	public function provide_test_process_webhook_dispute_closed() {
		return [
			'dispute lost transitions to failed'                => [
				'initial status'  => OrderStatus::PROCESSING,
				'dispute status'  => 'lost',
				'expected status' => OrderStatus::FAILED,
				'expected note'   => '/The dispute was lost or accepted./',
			],
			'dispute won reverts to pre-hold processing status' => [
				'initial status'  => OrderStatus::PROCESSING,
				'dispute status'  => 'won',
				'expected status' => OrderStatus::PROCESSING,
				'expected note'   => '/The dispute was resolved in your favor./',
			],
			'dispute won reverts to pre-hold completed status'  => [
				'initial status'  => OrderStatus::COMPLETED,
				'dispute status'  => 'won',
				'expected status' => OrderStatus::COMPLETED,
				'expected note'   => '/The dispute was resolved in your favor./',
			],
			'warning closed reverts to pre-hold status'         => [
				'initial status'  => OrderStatus::PROCESSING,
				'dispute status'  => 'warning_closed',
				'expected status' => OrderStatus::PROCESSING,
				'expected note'   => '/The inquiry or retrieval was closed./',
			],
		];
	}

	/**
	 * Test for `process_payment_intent`.
	 *
	 * @param string $event_type The event type.
	 * @param string $order_status The order status.
	 * @param bool $order_locked Whether the order is locked.
	 * @param string $payment_type The payment method.
	 * @param bool $order_status_final Whether the order status is final.
	 * @param string $expected_status The expected order status.
	 * @param string $expected_note The expected order note.
	 * @param int $expected_process_payment_calls The expected number of calls to process_payment.
	 * @param int $expected_process_payment_intent_incomplete_calls The expected number of calls to process_payment_intent_incomplete.
	 * @return void
	 * @dataProvider provide_test_process_payment_intent
	 * @throws WC_Data_Exception When order status is invalid.
	 */
	public function test_process_payment_intent(
		$event_type,
		$order_status,
		$order_locked,
		$payment_type,
		$order_status_final,
		$expected_status,
		$expected_note,
		$expected_process_payment_calls,
		$expected_process_payment_intent_incomplete_calls
	) {
		$mock_action_process_payment = new MockAction();
		add_action(
			'wc_gateway_stripe_process_payment_charge',
			[ &$mock_action_process_payment, 'action' ]
		);

		$mock_action_process_payment_intent_incomplete = new MockAction();
		add_action(
			'wc_gateway_stripe_process_payment_intent_incomplete',
			[ &$mock_action_process_payment_intent_incomplete, 'action' ]
		);

		$this->mock_webhook_handler->method( 'get_latest_charge_from_intent' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT['charges']['data'][0] );

		$order = WC_Helper_Order::create_order();
		$order->set_status( $order_status );

		// Reset WC_Stripe_Order_Helper instance to avoid issues with other tests.
		WC_Stripe_Order_Helper::set_instance( null );

		$order_helper = WC_Stripe_Order_Helper::get_instance();
		if ( $order_locked ) {
			$order->update_meta_data( '_stripe_lock_payment', ( time() + MINUTE_IN_SECONDS ) );
		}
		if ( $order_status_final ) {
			$order->update_meta_data( '_stripe_status_final', true );
		}
		$order_helper->update_stripe_upe_payment_type( $order, $payment_type );
		$order_helper->update_stripe_upe_waiting_for_redirect( $order, true );
		$order->save_meta_data();
		$order->save();

		$notification = [
			'type' => $event_type,
			'data' => [
				'object' => [
					'object'               => 'payment_intent',
					'amount'               => 5000,
					'currency'             => 'usd',
					'payment_method_types' => [ 'card' ],
					'id'                   => 'pi_mock',
					'charges'              => [
						[
							'metadata' => [
								'order_id'  => $order->get_id(),
								'order_key' => $order->get_order_key(),
							],
						],
					],
					'last_payment_error'   => [
						'message' => 'Your card was declined. You can call your bank for details.',
					],
				],
			],
		];

		$notification = json_decode( wp_json_encode( $notification ) );

		$this->mock_webhook_handler->process_payment_intent( $notification );

		$final_order = wc_get_order( $order->get_id() );

		$this->assertSame( $expected_status, $final_order->get_status() );
		if ( ! empty( $expected_note ) ) {
			$this->assert_order_has_note_matching( $expected_note, $final_order->get_id() );
		}

		$this->assertEquals( $expected_process_payment_calls, $mock_action_process_payment->get_call_count() );
		$this->assertEquals( $expected_process_payment_intent_incomplete_calls, $mock_action_process_payment_intent_incomplete->get_call_count() );
	}

	/**
	 * Another request can settle or cancel the order between the status check and taking the lock.
	 * A late payment_failed must then leave a paid order alone, and a payment for an order cancelled
	 * in between must still reach the deferred job that refunds or voids it.
	 *
	 * @param string $type          The payment_intent event type.
	 * @param string $status        The status the other request leaves the order in.
	 * @param bool   $expect_deferred Whether the event must be deferred.
	 * @dataProvider provide_order_changed_before_lock
	 */
	public function test_process_payment_intent_rechecks_the_order_status_once_locked( string $type, string $status, bool $expect_deferred ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		// Stands in for the other request: it changes the order and releases the lock just before
		// this one takes it.
		$order_helper = $this->createPartialMock( WC_Stripe_Order_Helper::class, [ 'lock_order_payment' ] );
		$order_helper->method( 'lock_order_payment' )->willReturnCallback(
			function ( $locked_order ) use ( $status ) {
				$changed_order = wc_get_order( $locked_order->get_id() );
				$changed_order->set_status( $status );
				$changed_order->save();
				return false;
			}
		);
		WC_Stripe_Order_Helper::set_instance( $order_helper );

		$notification = json_decode(
			wp_json_encode(
				[
					'type' => $type,
					'data' => [
						'object' => [
							'object'               => 'payment_intent',
							'id'                   => 'pi_mock',
							'status'               => WC_Stripe_Intent_Status::SUCCEEDED,
							'payment_method_types' => [ 'card' ],
							'metadata'             => [
								'order_id'  => $order->get_id(),
								'order_key' => $order->get_order_key(),
							],
							'last_payment_error'   => [ 'message' => 'Your card was declined.' ],
						],
					],
				]
			)
		);

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'defer_webhook_processing' ] )
			->getMock();
		$handler->expects( $expect_deferred ? $this->once() : $this->never() )
			->method( 'defer_webhook_processing' );

		$result = $handler->process_payment_intent( $notification );

		$this->assertSame( $expect_deferred, $result );
		$this->assertSame( $status, wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * On HPOS, unlocking saves the order when it removes a lock left by an older plugin version. That
	 * save must use the copy read under the lock, so save callbacks don't see an order cancelled in
	 * between as pending.
	 */
	public function test_process_payment_intent_unlocks_with_the_order_read_under_the_lock_on_hpos(): void {
		$previous_hpos_setting = get_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );

		// WooCommerce skips the save after a meta change when the order was modified within the same
		// second, which is always true in a fast test. Forcing it during a save would recurse.
		$saves_running  = 0;
		$saved_statuses = [];
		$before_save    = static function () use ( &$saves_running ) {
			++$saves_running;
		};
		$after_save     = static function ( $saved_order ) use ( &$saves_running, &$saved_statuses ) {
			--$saves_running;
			$saved_statuses[] = $saved_order->get_status();
		};
		$force_save     = static function ( $should_save ) use ( &$saves_running ) {
			return 0 === $saves_running ? true : $should_save;
		};

		try {
			$this->assertTrue( WC_Stripe_Woo_Compat_Utils::is_custom_orders_table_enabled() );

			$order = WC_Helper_Order::create_order();
			$order->set_status( OrderStatus::PENDING );
			// An expired lock from an older plugin version, which only wrote the meta.
			$order->update_meta_data( '_stripe_lock_payment', time() - 1 );
			$order->save();

			// Stands in for the other request: it cancels the order just before this one takes the lock.
			$order_helper = $this->createPartialMock( WC_Stripe_Order_Helper::class, [ 'lock_order_payment' ] );
			$order_helper->method( 'lock_order_payment' )->willReturnCallback(
				function ( $locked_order ) {
					$cancelled_order = wc_get_order( $locked_order->get_id() );
					$cancelled_order->set_status( OrderStatus::CANCELLED );
					$cancelled_order->save();
					return false;
				}
			);
			WC_Stripe_Order_Helper::set_instance( $order_helper );

			$notification = json_decode(
				wp_json_encode(
					[
						'type' => 'payment_intent.succeeded',
						'data' => [
							'object' => [
								'object'   => 'payment_intent',
								'id'       => 'pi_mock',
								'status'   => WC_Stripe_Intent_Status::SUCCEEDED,
								'metadata' => [
									'order_id'  => $order->get_id(),
									'order_key' => $order->get_order_key(),
								],
							],
						],
					]
				)
			);

			$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
				->onlyMethods( [ 'defer_webhook_processing' ] )
				->getMock();

			add_action( 'woocommerce_before_order_object_save', $before_save );
			add_action( 'woocommerce_after_order_object_save', $after_save );
			add_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', $force_save );
			$handler->process_payment_intent( $notification );
		} finally {
			remove_action( 'woocommerce_after_order_object_save', $after_save );
			remove_action( 'woocommerce_before_order_object_save', $before_save );
			remove_filter( 'woocommerce_orders_table_datastore_should_save_after_meta_change', $force_save );
			update_option( 'woocommerce_custom_orders_table_enabled', $previous_hpos_setting );
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}

		// The cancelling save, then the unlock's save, which must not bring back the pending status.
		$this->assertSame( [ OrderStatus::CANCELLED, OrderStatus::CANCELLED ], $saved_statuses );
	}

	/**
	 * With HPOS data caching on, the raw order row is cached too. The status check under the lock
	 * must read past that cache, or a late payment_failed fails an order another process just paid.
	 */
	public function test_process_payment_intent_rechecks_past_the_hpos_row_cache(): void {
		global $wpdb;

		$previous_hpos_setting    = get_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		$previous_caching_setting = get_option( 'woocommerce_hpos_datastore_caching_enabled', 'no' );
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		update_option( 'woocommerce_hpos_datastore_caching_enabled', 'yes' );

		try {
			$this->assertTrue( WC_Stripe_Woo_Compat_Utils::is_custom_orders_table_enabled() );

			$order = WC_Helper_Order::create_order();
			$order->set_status( OrderStatus::PENDING );
			$order->save();
			$orders_table = Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore::get_orders_table_name();

			// Stands in for another process: it pays the order in the database, which this request's
			// caches can't see, just before this one takes the lock.
			$order_helper = $this->createPartialMock( WC_Stripe_Order_Helper::class, [ 'lock_order_payment' ] );
			$order_helper->method( 'lock_order_payment' )->willReturnCallback(
				function ( $locked_order ) use ( $wpdb, $orders_table ) {
					$wpdb->update( $orders_table, [ 'status' => 'wc-' . OrderStatus::PROCESSING ], [ 'id' => $locked_order->get_id() ] );
					return false;
				}
			);
			WC_Stripe_Order_Helper::set_instance( $order_helper );

			$notification = json_decode(
				wp_json_encode(
					[
						'type' => 'payment_intent.payment_failed',
						'data' => [
							'object' => [
								'object'               => 'payment_intent',
								'id'                   => 'pi_mock',
								'payment_method_types' => [ 'card' ],
								'metadata'             => [
									'order_id'  => $order->get_id(),
									'order_key' => $order->get_order_key(),
								],
								'last_payment_error'   => [ 'message' => 'Your card was declined.' ],
							],
						],
					]
				)
			);

			$result        = $this->mock_webhook_handler->process_payment_intent( $notification );
			$stored_status = $wpdb->get_var( $wpdb->prepare( "SELECT status FROM {$orders_table} WHERE id = %d", $order->get_id() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		} finally {
			update_option( 'woocommerce_hpos_datastore_caching_enabled', $previous_caching_setting );
			update_option( 'woocommerce_custom_orders_table_enabled', $previous_hpos_setting );
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}

		$this->assertFalse( $result );
		$this->assertSame( 'wc-' . OrderStatus::PROCESSING, $stored_status );
	}

	/**
	 * The allowed statuses can depend on the order's data, such as its payment type. When the other
	 * request changes that data too, the check under the lock must ask the filter again.
	 */
	public function test_process_payment_intent_asks_for_the_allowed_statuses_again_once_locked(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->update_meta_data( '_test_allow_on_hold', 'yes' );
		$order->save();

		// Stands in for a callback like the voucher one, which allows on-hold for some payment types only.
		$allow_on_hold = static function ( $statuses, $filtered_order ) {
			if ( 'yes' === $filtered_order->get_meta( '_test_allow_on_hold' ) ) {
				$statuses[] = OrderStatus::ON_HOLD;
			}
			return $statuses;
		};
		add_filter( 'wc_stripe_allowed_payment_processing_statuses', $allow_on_hold, 10, 2 );

		// Stands in for the other request: it puts the order on hold with data the filter no longer
		// allows, just before this one takes the lock.
		$order_helper = $this->createPartialMock( WC_Stripe_Order_Helper::class, [ 'lock_order_payment' ] );
		$order_helper->method( 'lock_order_payment' )->willReturnCallback(
			function ( $locked_order ) {
				$changed_order = wc_get_order( $locked_order->get_id() );
				$changed_order->update_meta_data( '_test_allow_on_hold', 'no' );
				$changed_order->set_status( OrderStatus::ON_HOLD );
				$changed_order->save();
				return false;
			}
		);
		WC_Stripe_Order_Helper::set_instance( $order_helper );

		$notification = json_decode(
			wp_json_encode(
				[
					'type' => 'payment_intent.payment_failed',
					'data' => [
						'object' => [
							'object'               => 'payment_intent',
							'id'                   => 'pi_mock',
							'payment_method_types' => [ 'card' ],
							'metadata'             => [
								'order_id'  => $order->get_id(),
								'order_key' => $order->get_order_key(),
							],
							'last_payment_error'   => [ 'message' => 'Your card was declined.' ],
						],
					],
				]
			)
		);

		try {
			$result = $this->mock_webhook_handler->process_payment_intent( $notification );
		} finally {
			remove_filter( 'wc_stripe_allowed_payment_processing_statuses', $allow_on_hold, 10 );
		}

		$this->assertFalse( $result );
		$this->assertSame( OrderStatus::ON_HOLD, wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * Data provider for test_process_payment_intent_rechecks_the_order_status_once_locked.
	 *
	 * @return array
	 */
	public function provide_order_changed_before_lock(): array {
		return [
			'payment_failed after the order was paid' => [ 'payment_intent.payment_failed', OrderStatus::PROCESSING, false ],
			'succeeded after the order was cancelled' => [ 'payment_intent.succeeded', OrderStatus::CANCELLED, true ],
		];
	}

	/**
	 * Test that when a PaymentIntent is in the `processing` status,
	 * the order is updated to on-hold and the transaction ID is set.
	 */
	public function test_process_webhook_payment_intent_processing() {
		$notification = (object) [
			'type' => 'payment_intent.processing',
			'data' => (object) [
				'object' => (object) [
					'object'               => 'payment_intent',
					'amount'               => 5000,
					'currency'             => 'usd',
					'payment_method_types' => [ 'card' ],
					'id'                   => 'pi_mock',
					'charges'              => (object) [
						'data' => [
							(object) [
								'id'       => 'ch_mock',
								'captured' => true,
							],
						],
					],
				],
			],
		];

		// Order must be previously set to pending and have at least the payment intent set.
		$order = WC_Helper_Order::create_order();
		WC_Stripe_Order_Helper::get_instance()->add_payment_intent_to_order( $notification->data->object->id, $order );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		$this->mock_webhook_handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'lock_order_payment' ] )
			->getMock();

		$this->mock_webhook_handler->method( 'lock_order_payment' )->willReturn( false );

		$this->mock_webhook_handler->process_payment_intent( $notification );

		$updated_order = wc_get_order( $order->get_id() );
		$this->assertEquals( OrderStatus::ON_HOLD, $updated_order->get_status() );
		$this->assertEquals( 'ch_mock', $updated_order->get_transaction_id() );

		// The captured state is recorded on this first sighting of the charge — async-confirmed
		// orders have no other writer for it, and refund paths depend on it.
		$this->assertSame( 'yes', $updated_order->get_meta( '_stripe_charge_captured' ) );

		// Verify the awaiting-payment note was added to the order.
		$this->assert_order_has_note_containing( 'Stripe charge awaiting payment: ch_mock.', $updated_order->get_id() );
	}

	/**
	 * Builds a succeeded webhook whose PaymentIntent is for `$intent_amount_cents`, targeting `$order`.
	 *
	 * @param WC_Order $order               The order the webhook targets.
	 * @param int      $intent_amount_cents The amount authorized on the intent, in the smallest unit.
	 * @return object The decoded webhook notification.
	 */
	private function build_succeeded_intent_notification( $order, int $intent_amount_cents ) {
		return json_decode(
			wp_json_encode(
				[
					'type' => 'payment_intent.succeeded',
					'data' => [
						'object' => [
							'id'                   => 'pi_mock',
							'object'               => 'payment_intent',
							'status'               => 'succeeded',
							'amount'               => $intent_amount_cents,
							'currency'             => strtolower( $order->get_currency() ),
							'payment_method_types' => [ WC_Stripe_Payment_Methods::BOLETO ],
							'metadata'             => [ 'order_id' => $order->get_id() ],
						],
					],
				]
			)
		);
	}

	/**
	 * Prepares a pending Boleto (immediate-path) order with the intent stored on it.
	 *
	 * @return WC_Order
	 */
	private function prepare_pending_voucher_order() {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );

		WC_Stripe_Order_Helper::set_instance( null );
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order_helper->update_stripe_upe_payment_type( $order, WC_Stripe_Payment_Methods::BOLETO );
		$order_helper->update_stripe_intent_id( $order, 'pi_mock' );
		$order->save_meta_data();
		$order->save();

		return $order;
	}

	/**
	 * An immediate webhook whose intent amount is below the order total holds the order, not settles it.
	 */
	public function test_process_payment_intent_holds_order_when_intent_amount_below_total() {
		$process_charge = new MockAction();
		add_action( 'wc_gateway_stripe_process_payment_charge', [ &$process_charge, 'action' ] );

		$this->mock_webhook_handler->method( 'get_latest_charge_from_intent' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT['charges']['data'][0] );

		$order = $this->prepare_pending_voucher_order();

		// Intent authorized for less than the current order total, i.e. the drift.
		$intent_amount = (int) WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() ) - 500;
		$notification  = $this->build_succeeded_intent_notification( $order, $intent_amount );

		$this->mock_webhook_handler->process_payment_intent( $notification );

		$final_order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::ON_HOLD, $final_order->get_status() );
		$this->assertSame( 0, $process_charge->get_call_count() );
		$this->assert_order_has_note_matching( '/does not match this order.*on hold for manual review/i', $final_order->get_id() );
	}

	/**
	 * A webhook whose intent amount matches the order total still settles the order.
	 */
	public function test_process_payment_intent_settles_when_intent_amount_matches() {
		$process_charge = new MockAction();
		add_action( 'wc_gateway_stripe_process_payment_charge', [ &$process_charge, 'action' ] );

		$this->mock_webhook_handler->method( 'get_latest_charge_from_intent' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT['charges']['data'][0] );

		$order = $this->prepare_pending_voucher_order();

		$intent_amount = (int) WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() );
		$notification  = $this->build_succeeded_intent_notification( $order, $intent_amount );

		$this->mock_webhook_handler->process_payment_intent( $notification );

		$final_order = wc_get_order( $order->get_id() );
		$this->assertNotSame( OrderStatus::ON_HOLD, $final_order->get_status() );
		$this->assertSame( 1, $process_charge->get_call_count() );
	}

	/**
	 * The deferred webhook path also holds an order whose total drifted above the intent amount.
	 */
	public function test_deferred_webhook_holds_order_when_intent_amount_below_total() {
		$this->mock_webhook_handler( [ 'handle_deferred_payment_intent_succeeded' ] );

		$order = $this->prepare_pending_voucher_order();

		$intent_amount = (int) WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() ) - 500;
		$intent        = $this->build_succeeded_intent_notification( $order, $intent_amount )->data->object;

		$this->mock_webhook_handler->method( 'get_intent_from_order' )->willReturn( $intent );
		$this->mock_webhook_handler->method( 'get_latest_charge_from_intent' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT['charges']['data'][0] );
		$this->mock_webhook_handler->expects( $this->never() )->method( 'process_response' );

		$data         = [
			'order_id'  => $order->get_id(),
			'intent_id' => 'pi_mock',
		];
		$notification = (object) [
			'type' => 'payment_intent.succeeded',
			'data' => (object) [ 'object' => $intent ],
		];

		$this->mock_webhook_handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );

		$final_order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::ON_HOLD, $final_order->get_status() );
		$this->assert_order_has_note_matching( '/does not match this order.*on hold for manual review/i', $final_order->get_id() );
	}

	/**
	 * A charged-upfront pre-order whose total drifted above the intent amount must be held on the
	 * deferred path, not marked pre-ordered. The amount check has to run before the pre-order
	 * branch, otherwise the order is moved into its paid pre-ordered state before the amount is
	 * compared.
	 */
	public function test_deferred_webhook_holds_pre_order_before_marking_when_amount_drifts() {
		$order = $this->prepare_pending_voucher_order();

		$intent_amount = (int) WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() ) - 500;
		$intent        = $this->build_succeeded_intent_notification( $order, $intent_amount )->data->object;

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_intent_from_order', 'get_latest_charge_from_intent', 'maybe_mark_order_as_pre_ordered', 'process_response' ] )
			->getMock();
		$handler->method( 'get_intent_from_order' )->willReturn( $intent );
		$handler->method( 'get_latest_charge_from_intent' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT['charges']['data'][0] );
		// A mismatch must stop settlement before either the pre-order branch or process_response.
		$handler->expects( $this->never() )->method( 'maybe_mark_order_as_pre_ordered' );
		$handler->expects( $this->never() )->method( 'process_response' );

		$data         = [
			'order_id'  => $order->get_id(),
			'intent_id' => 'pi_mock',
		];
		$notification = (object) [
			'type' => 'payment_intent.succeeded',
			'data' => (object) [ 'object' => $intent ],
		];

		$handler->process_deferred_webhook( 'payment_intent.succeeded', $data, $notification );

		$final_order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::ON_HOLD, $final_order->get_status() );
		$this->assert_order_has_note_matching( '/does not match this order.*on hold for manual review/i', $final_order->get_id() );
	}

	/**
	 * The same pre-order hold must apply on the immediate webhook path (voucher, wallet, BLIK):
	 * a drifted amount holds the order before the pre-order branch marks it paid.
	 */
	public function test_process_payment_intent_holds_pre_order_before_marking_when_amount_drifts() {
		$process_charge = new MockAction();
		add_action( 'wc_gateway_stripe_process_payment_charge', [ &$process_charge, 'action' ] );

		$order = $this->prepare_pending_voucher_order();

		$intent_amount = (int) WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() ) - 500;
		$notification  = $this->build_succeeded_intent_notification( $order, $intent_amount );

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_latest_charge_from_intent', 'maybe_mark_order_as_pre_ordered' ] )
			->getMock();
		$handler->method( 'get_latest_charge_from_intent' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT['charges']['data'][0] );
		$handler->expects( $this->never() )->method( 'maybe_mark_order_as_pre_ordered' );

		$handler->process_payment_intent( $notification );

		$final_order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::ON_HOLD, $final_order->get_status() );
		$this->assertSame( 0, $process_charge->get_call_count() );
	}

	/**
	 * @dataProvider provide_payment_intent_order_bindings
	 */
	public function test_payment_intent_metadata_requires_order_binding( string $location, string $stored_intent, array $metadata, array $payment_methods, bool $accepted ): void {
		update_option( 'siteurl', 'https://example.org/store-a/wordpress' );
		update_option( 'home', 'https://example.org/store-a' );

		$order = WC_Helper_Order::create_order();
		if ( '' !== $stored_intent ) {
			WC_Stripe_Order_Helper::get_instance()->add_payment_intent_to_order( $stored_intent, $order );
		}
		$order->save();

		$metadata['order_id'] = $order->get_id();
		if ( 'local' === ( $metadata['order_key'] ?? null ) ) {
			$metadata['order_key'] = $order->get_order_key();
		}
		if ( isset( $metadata['signature'] ) ) {
			$metadata['signature'] = $order->get_id() . ':foreign_signature';
		}
		$intent = [
			'id'                   => 'pi_local',
			'payment_method_types' => $payment_methods,
			'last_payment_error'   => [ 'message' => 'Declined' ],
		];
		if ( 'intent' === $location ) {
			$intent['metadata'] = $metadata;
		} else {
			$intent['charges'] = [ [ 'metadata' => $metadata ] ];
		}

		$original_server = $_SERVER;
		try {
			$_SERVER['HTTPS'] = 'on';
			$this->mock_webhook_handler->process_payment_intent(
				json_decode(
					wp_json_encode(
						[
							'type' => 'payment_intent.payment_failed',
							'data' => [ 'object' => $intent ],
						]
					)
				)
			);
		} finally {
			$_SERVER = $original_server;
		}

		$updated_order = wc_get_order( $order->get_id() );
		$this->assertSame( $accepted ? OrderStatus::FAILED : OrderStatus::PENDING, $updated_order->get_status() );
		$this->assertSame( '', $updated_order->get_transaction_id() );
		$this->assertNull( $updated_order->get_date_paid() );
	}

	public function provide_payment_intent_order_bindings(): array {
		$terminal = [ WC_Stripe_Payment_Methods::CARD_PRESENT ];
		$site_url = 'https://example.org/store-a/wordpress';
		$cases    = [
			'matching stored intent'              => [ 'pi_local', [], [], true ],
			'conflicting stored intent'           => [ 'pi_other', [ 'order_key' => 'local' ], [], false ],
			'matching order key without intent'   => [ '', [ 'order_key' => 'local' ], [], true ],
			'foreign order key'                   => [ '', [ 'order_key' => 'wc_order_foreign' ], [], false ],
			'absent order key'                    => [ '', [], [], false ],
			'empty order key'                     => [ '', [ 'order_key' => '' ], [], false ],
			'invalid order key type'              => [ '', [ 'order_key' => [ 'local' ] ], [], false ],
			'foreign signature without intent'    => [ '', [ 'signature' => 'foreign' ], [], false ],
			'foreign signature with local intent' => [ 'pi_other', [ 'signature' => 'foreign' ], [], false ],
			'legacy Terminal site URL'            => [ '', [ 'site_url' => $site_url ], $terminal, true ],
			'legacy Terminal trailing slash'      => [ '', [ 'site_url' => $site_url . '/' ], $terminal, true ],
			'legacy Terminal home URL'            => [ '', [ 'site_url' => 'https://example.org/store-a/' ], $terminal, true ],
			'Interac only'                        => [ '', [ 'site_url' => $site_url ], [ 'interac_present' ], false ],
			'Terminal with Interac'               => [ '', [ 'site_url' => $site_url ], [ WC_Stripe_Payment_Methods::CARD_PRESENT, 'interac_present' ], false ],
			'Terminal foreign host'               => [ '', [ 'site_url' => 'https://foreign.example/store-a/wordpress' ], $terminal, false ],
			'Terminal foreign subdirectory'       => [ '', [ 'site_url' => 'https://example.org/store-b' ], $terminal, false ],
			'Terminal URL prefix'                 => [ '', [ 'site_url' => $site_url . '-other' ], $terminal, false ],
			'Terminal foreign port'               => [ '', [ 'site_url' => 'https://example.org:8443/store-a/wordpress' ], $terminal, false ],
			'Terminal missing URL'                => [ '', [], $terminal, false ],
			'Terminal invalid URL type'           => [ '', [ 'site_url' => [ $site_url ] ], $terminal, false ],
			'Terminal conflicting intent'         => [ 'pi_other', [ 'site_url' => $site_url ], $terminal, false ],
			'Terminal invalid key'                => [
				'',
				[
					'site_url'  => $site_url,
					'order_key' => 'wc_order_foreign',
				],
				$terminal,
				false,
			],
			'Terminal empty key'                  => [
				'',
				[
					'site_url'  => $site_url,
					'order_key' => '',
				],
				$terminal,
				false,
			],
			'Terminal invalid signature'          => [
				'',
				[
					'site_url'  => $site_url,
					'signature' => 'foreign',
				],
				$terminal,
				false,
			],
			'online payment with local URL'       => [ '', [ 'site_url' => $site_url ], [ WC_Stripe_Payment_Methods::CARD ], false ],
			'mixed online and Terminal types'     => [ '', [ 'site_url' => $site_url ], [ WC_Stripe_Payment_Methods::CARD_PRESENT, WC_Stripe_Payment_Methods::CARD ], false ],
		];

		$datasets = [];
		foreach ( [ 'intent', 'charge' ] as $location ) {
			foreach ( $cases as $name => $case ) {
				$datasets[ $location . ': ' . $name ] = array_merge( [ $location ], $case );
			}
		}
		return $datasets;
	}

	public function test_payment_intent_signature_recovers_order_without_stored_intent(): void {
		$order    = WC_Helper_Order::create_order();
		$metadata = $this->mock_webhook_handler->get_metadata_from_order( $order );
		unset( $metadata['order_key'] );

		$this->mock_webhook_handler->process_payment_intent(
			json_decode(
				wp_json_encode(
					[
						'type' => 'payment_intent.payment_failed',
						'data' => [
							'object' => [
								'id'       => 'pi_local',
								'metadata' => $metadata,
							],
						],
					]
				)
			)
		);

		$this->assertSame( OrderStatus::FAILED, wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * @dataProvider provide_foreign_async_payment_orders
	 */
	public function test_signed_foreign_async_payment_cannot_complete_local_order( string $status, bool $has_intent, int $amount, string $currency ): void {
		$this->configure_webhook_secrets();
		$order = WC_Helper_Order::create_order();
		$order->set_status( $status );
		$order->set_total( 500 );
		$order->set_currency( 'USD' );
		if ( $has_intent ) {
			WC_Stripe_Order_Helper::get_instance()->add_payment_intent_to_order( 'pi_local', $order );
		}
		$order->save();

		$charge = [
			'id'                     => 'ch_foreign',
			'payment_intent'         => 'pi_foreign',
			'captured'               => true,
			'status'                 => 'succeeded',
			'amount'                 => $amount,
			'currency'               => $currency,
			'payment_method_details' => [ 'type' => WC_Stripe_Payment_Methods::SEPA ],
		];
		$intent = [
			'id'                   => 'pi_foreign',
			'amount'               => $amount,
			'currency'             => $currency,
			'payment_method_types' => [ WC_Stripe_Payment_Methods::SEPA ],
			'charges'              => [ 'data' => [ $charge ] ],
			'metadata'             => [
				'order_id'  => $order->get_id(),
				'order_key' => 'wc_order_foreign',
				'signature' => $order->get_id() . ':foreign_signature',
				'site_url'  => 'https://foreign.example',
			],
		];
		$event  = [
			'id'               => 'evt_foreign_processing',
			'created'          => time(),
			'pending_webhooks' => 1,
			'type'             => 'payment_intent.processing',
			'data'             => [ 'object' => $intent ],
		];
		$this->assertSame( 200, $this->dispatch_signed_webhook( wp_json_encode( $event ) ) );
		$after_processing = wc_get_order( $order->get_id() );
		$this->assertSame( $status, $after_processing->get_status() );
		$this->assertSame( '', $after_processing->get_transaction_id() );

		$event['id']             = 'evt_foreign_succeeded';
		$event['type']           = 'charge.succeeded';
		$event['data']['object'] = $charge;
		$this->assertSame( 200, $this->dispatch_signed_webhook( wp_json_encode( $event ) ) );

		$updated_order = wc_get_order( $order->get_id() );
		$this->assertSame( $status, $updated_order->get_status() );
		$this->assertSame( '', $updated_order->get_transaction_id() );
		$this->assertNull( $updated_order->get_date_paid() );
		$this->assertEquals( 500, $updated_order->get_total() );
		$this->assertSame( 'USD', $updated_order->get_currency() );
	}

	public function provide_foreign_async_payment_orders(): array {
		return [
			'failed order with intent, different amount and currency' => [ OrderStatus::FAILED, true, 100, 'eur' ],
			'pending order without intent, different amount'          => [ OrderStatus::PENDING, false, 100, 'usd' ],
			'pending order with intent, different currency'           => [ OrderStatus::PENDING, true, 50000, 'eur' ],
			'failed order without intent, matching amount/currency'   => [ OrderStatus::FAILED, false, 50000, 'usd' ],
		];
	}

	/**
	 * Provider for `test_process_payment_intent`.
	 *
	 * @return array
	 */
	public function provide_test_process_payment_intent() {
		return [
			'invalid status'                                                                    => [
				'event type'                                       => 'payment_intent.succeeded',
				'order status'                                     => OrderStatus::CANCELLED,
				'order locked'                                     => false,
				'payment type'                                     => WC_Stripe_Payment_Methods::CARD,
				'order status final'                               => false,
				'expected status'                                  => OrderStatus::CANCELLED,
				'expected note'                                    => '',
				'expected process payment calls'                   => 0,
				'expected process payment intent incomplete calls' => 0,
			],
			'order is locked'                                                                   => [
				'event type'                                       => 'payment_intent.succeeded',
				'order status'                                     => OrderStatus::PENDING,
				'order locked'                                     => true,
				'payment type'                                     => WC_Stripe_Payment_Methods::CARD,
				'order status final'                               => false,
				'expected status'                                  => OrderStatus::PENDING,
				'expected note'                                    => '',
				'expected process payment calls'                   => 0,
				'expected process payment intent incomplete calls' => 0,
			],
			'success, payment_intent.requires_action, voucher payment'                          => [
				'event type'                                       => 'payment_intent.requires_action',
				'order status'                                     => OrderStatus::PENDING,
				'order locked'                                     => false,
				'payment type'                                     => WC_Stripe_Payment_Methods::BOLETO,
				'order status final'                               => false,
				'expected status'                                  => OrderStatus::ON_HOLD,
				'expected note'                                    => '/Awaiting payment. Order status changed from Pending payment to On hold./',
				'expected process payment calls'                   => 0,
				'expected process payment intent incomplete calls' => 0,
			],
			'success, payment_intent.succeeded, voucher payment'                                => [
				'event type'                                       => 'payment_intent.succeeded',
				'order status'                                     => OrderStatus::PENDING,
				'order locked'                                     => false,
				'payment type'                                     => WC_Stripe_Payment_Methods::BOLETO,
				'order status final'                               => false,
				'expected status'                                  => OrderStatus::PROCESSING,
				'expected note'                                    => '',
				'expected process payment calls'                   => 1,
				'expected process payment intent incomplete calls' => 0,
			],
			'success, payment_intent.succeeded, BLIK payment'                                   => [
				'event type'                                       => 'payment_intent.succeeded',
				'order status'                                     => OrderStatus::PENDING,
				'order locked'                                     => false,
				'payment type'                                     => WC_Stripe_Payment_Methods::BLIK,
				'order status final'                               => false,
				'expected status'                                  => OrderStatus::PROCESSING,
				'expected note'                                    => '',
				'expected process payment calls'                   => 1,
				'expected process payment intent incomplete calls' => 0,
			],
			'success, payment_intent.amount_capturable_updated, async payment, awaiting action' => [
				'event type'                                       => 'payment_intent.amount_capturable_updated',
				'order status'                                     => OrderStatus::PENDING,
				'order locked'                                     => false,
				'payment type'                                     => WC_Stripe_Payment_Methods::CARD,
				'order status final'                               => false,
				'expected status'                                  => OrderStatus::PENDING,
				'expected note'                                    => '',
				'expected process payment calls'                   => 0,
				'expected process payment intent incomplete calls' => 1,
			],
			'success, payment_intent.payment_failed, voucher payment'                           => [
				'event type'                                       => 'payment_intent.payment_failed',
				'order status'                                     => OrderStatus::PENDING,
				'order locked'                                     => false,
				'payment type'                                     => WC_Stripe_Payment_Methods::BOLETO,
				'order status final'                               => false,
				'expected status'                                  => OrderStatus::FAILED,
				'expected note'                                    => '/Payment not completed in time Order status changed from Pending payment to Failed./',
				'expected process payment calls'                   => 0,
				'expected process payment intent incomplete calls' => 0,
			],
			'success, payment_intent.payment_failed, IPP'                                       => [
				'event type'                                       => 'payment_intent.payment_failed',
				'order status'                                     => OrderStatus::PENDING,
				'order locked'                                     => false,
				'payment type'                                     => WC_Stripe_Payment_Methods::CARD_PRESENT,
				'order status final'                               => false,
				'expected status'                                  => OrderStatus::FAILED,
				'expected note'                                    => '/Stripe SCA authentication failed. Reason: Your card was declined. You can call your bank for details. Order status changed from Pending payment to Failed./',
				'expected process payment calls'                   => 0,
				'expected process payment intent incomplete calls' => 0,
			],
			'success, payment_intent.payment_failed, IPP, status final'                         => [
				'event type'                                       => 'payment_intent.payment_failed',
				'order status'                                     => OrderStatus::PENDING,
				'order locked'                                     => false,
				'payment type'                                     => WC_Stripe_Payment_Methods::CARD_PRESENT,
				'order status final'                               => true,
				'expected status'                                  => OrderStatus::PENDING,
				'expected note'                                    => '/Stripe SCA authentication failed. Reason: Your card was declined. You can call your bank for details./',
				'expected process payment calls'                   => 0,
				'expected process payment intent incomplete calls' => 0,
			],
		];
	}

	/**
	 * Test how many admin failed order emails a `payment_intent.payment_failed` event sends.
	 *
	 * @dataProvider provide_payment_intent_payment_failed_admin_email_expectations
	 *
	 * @param string $initial_status  Status the order is in when the webhook arrives.
	 * @param int    $expected_emails Number of admin failed order emails expected.
	 * @return void
	 */
	public function test_payment_intent_payment_failed_sends_admin_failed_order_email( string $initial_status, int $expected_emails ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_status( $initial_status );
		$order->save();

		WC_Stripe_Order_Helper::set_instance( null );
		WC_Stripe_Order_Helper::get_instance()->update_stripe_upe_payment_type( $order, WC_Stripe_Payment_Methods::CARD );
		$order->save_meta_data();

		$failed_order_emails = 0;
		$count_emails        = function ( $sent, $email_id ) use ( &$failed_order_emails ) {
			if ( 'failed_order' === $email_id ) {
				++$failed_order_emails;
			}
		};
		add_action( 'woocommerce_email_sent', $count_emails, 10, 2 );

		$notification = json_decode(
			wp_json_encode(
				[
					'type' => 'payment_intent.payment_failed',
					'data' => [
						'object' => [
							'object'               => 'payment_intent',
							'amount'               => 5000,
							'currency'             => 'usd',
							'payment_method_types' => [ 'card' ],
							'id'                   => 'pi_mock',
							'charges'              => [
								[
									'metadata' => [
										'order_id'  => $order->get_id(),
										'order_key' => $order->get_order_key(),
									],
								],
							],
							'last_payment_error'   => [
								'message' => 'Your card was declined.',
							],
						],
					],
				]
			)
		);

		try {
			$this->mock_webhook_handler->process_payment_intent( $notification );
		} finally {
			remove_action( 'woocommerce_email_sent', $count_emails, 10 );
		}

		$this->assertSame( OrderStatus::FAILED, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( $expected_emails, $failed_order_emails );
	}

	/**
	 * Data provider for {@see test_payment_intent_payment_failed_sends_admin_failed_order_email()}.
	 *
	 * @return array
	 */
	public function provide_payment_intent_payment_failed_admin_email_expectations(): array {
		return [
			'pending order, webhook fails it' => [ OrderStatus::PENDING, 1 ],
			'order already failed'            => [ OrderStatus::FAILED, 0 ],
		];
	}

	/**
	 * Test for `process_webhook_charge_succeeded`, that it is skipped for synchronous payment methods.
	 *
	 * @param string $payment_method_type The payment method type.
	 * @return void
	 * @dataProvider provide_test_process_webhook_charge_succeeded_skipped_for_synchronous_payment_methods
	 */
	public function test_process_webhook_charge_succeeded_skipped_for_synchronous_payment_methods( $payment_method_type ) {
		$charge_id    = 'ch_mock9G5K2X1Q';
		$notification = (object) [
			'type' => 'charge.succeeded',
			'data' => (object) [
				'object' => (object) [
					'id'                     => $charge_id,
					'payment_method_details' => (object) [
						'type' => $payment_method_type,
					],
					'captured'               => true,
					'balance_transaction'    => (object) [
						'fee' => 100,
					],
				],
			],
		];

		// We want to assert an early return by checking that we don't run the next line, i.e.
		// retrieving the order by charge ID. However, we are using WC_Stripe_Helper::get_order_by_charge_id()
		// which is a static method, and phpunit does not natively support mocking static methods.

		// We will instead create the mock order for the charge ID, so we are able to retrieve an order,
		// and make sure the next few checks pass so that it reaches the line that calls update_fees()
		// which we can mock and check if it was called.
		$order = WC_Helper_Order::create_order();
		$order->set_status( 'on-hold' );
		$order->set_transaction_id( $charge_id );
		$order->save();

		if ( WC_Stripe_Payment_Methods::SEPA_DEBIT === $payment_method_type ) {
			$this->mock_webhook_handler->expects( $this->once() )->method( 'update_fees' );
		} else {
			$this->mock_webhook_handler->expects( $this->never() )->method( 'update_fees' );
		}

		$this->mock_webhook_handler->process_webhook_charge_succeeded( $notification );
	}

	/**
	 * Provider for `test_process_webhook_charge_succeeded_skipped_for_synchronous_payment_methods`.
	 *
	 * @return array
	 */
	public function provide_test_process_webhook_charge_succeeded_skipped_for_synchronous_payment_methods() {
		return [
			'card'           => [ WC_Stripe_Payment_Methods::CARD ],
			'amazon_pay'     => [ WC_Stripe_Payment_Methods::AMAZON_PAY ],
			'three_d_secure' => [ 'three_d_secure' ],
			'sepa_debit'     => [ WC_Stripe_Payment_Methods::SEPA_DEBIT ],
		];
	}

	/**
	 * Tests that charge.succeeded records the captured state for asynchronous payment
	 * methods. Async-confirmed orders have no charge at checkout, so process_response()
	 * never writes the meta and this webhook is its only writer.
	 */
	public function test_process_webhook_charge_succeeded_sets_captured_meta_for_async_order() {
		$charge_id = 'py_mock123';

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->set_status( OrderStatus::ON_HOLD );
		$order->set_transaction_id( $charge_id );
		$order->save();

		$notification = (object) [
			'type' => 'charge.succeeded',
			'data' => (object) [
				'object' => (object) [
					'id'                     => $charge_id,
					'captured'               => true,
					'payment_method_details' => (object) [
						'type' => WC_Stripe_Payment_Methods::ACH,
					],
				],
			],
		];

		$this->mock_webhook_handler->process_webhook_charge_succeeded( $notification );

		$reloaded = wc_get_order( $order->get_id() );
		$this->assertSame( 'yes', $reloaded->get_meta( '_stripe_charge_captured' ) );
		$this->assertSame( OrderStatus::PROCESSING, $reloaded->get_status() );
	}

	/**
	 * Tests that a Stripe-Dashboard refund for an async-confirmed order — whose captured
	 * meta was never written — reconciles the captured state from the charge payload and
	 * records a refund, instead of cancelling the order as a voided pre-authorization.
	 */
	public function test_process_webhook_refund_reconciles_captured_state_from_charge_payload() {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->set_status( OrderStatus::PROCESSING );
		$order->set_transaction_id( 'py_123' );
		$order->save();
		$order_id = $order->get_id();

		$notification = (object) [
			'data' => (object) [
				'object' => (object) [
					'id'              => 'py_123',
					'object'          => 'charge',
					'captured'        => true,
					'amount'          => 5000,
					'amount_refunded' => 700,
					'currency'        => 'usd',
					'refunds'         => (object) [
						'data' => [
							(object) [
								'id'                  => 're_async',
								'amount'              => 700,
								'balance_transaction' => 'txn_1',
							],
						],
					],
				],
			],
		];

		$this->mock_webhook_handler->process_webhook_refund( $notification );

		$reloaded = wc_get_order( $order_id );

		$this->assertSame( 'yes', $reloaded->get_meta( '_stripe_charge_captured' ) );
		$this->assertSame( OrderStatus::PROCESSING, $reloaded->get_status() );

		$refunds = $reloaded->get_refunds();
		$this->assertCount( 1, $refunds );
		$this->assertSame( 7.00, (float) $refunds[0]->get_amount() );
		$this->assertSame( 're_async', WC_Stripe_Order_Helper::get_instance()->get_stripe_refund_id( $reloaded ) );
	}

	/**
	 * Tests that a charge.refunded webhook for a genuinely uncaptured charge still cancels
	 * the order as a voided pre-authorization (unchanged behavior).
	 */
	public function test_process_webhook_refund_cancels_order_for_voided_pre_auth() {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->set_status( OrderStatus::ON_HOLD );
		$order->set_transaction_id( 'ch_123' );
		WC_Stripe_Order_Helper::get_instance()->set_stripe_charge_captured( $order, false );
		$order->save();
		$order_id = $order->get_id();

		$notification = (object) [
			'data' => (object) [
				'object' => (object) [
					'id'              => 'ch_123',
					'object'          => 'charge',
					'captured'        => false,
					'amount'          => 5000,
					'amount_refunded' => 5000,
					'currency'        => 'usd',
					'refunds'         => (object) [
						'data' => [
							(object) [
								'id'     => 're_void',
								'amount' => 5000,
							],
						],
					],
				],
			],
		];

		$this->mock_webhook_handler->process_webhook_refund( $notification );

		$reloaded = wc_get_order( $order_id );
		$this->assertSame( OrderStatus::CANCELLED, $reloaded->get_status() );
		$this->assertCount( 0, $reloaded->get_refunds() );
		$this->assert_order_has_note_containing( 'voided from the Stripe Dashboard', $order_id );
	}

	/**
	 * Tests that the ''->'no' repair persists even when the order is already cancelled.
	 * That path skips update_status() (whose save would otherwise persist the repair as a
	 * side effect), so the save decision must notice the stored-string change itself.
	 */
	public function test_process_webhook_refund_persists_uncaptured_repair_on_cancelled_order() {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->set_status( OrderStatus::CANCELLED );
		$order->set_transaction_id( 'ch_123' );
		$order->save();
		$order_id = $order->get_id();

		$this->assertSame( '', $order->get_meta( '_stripe_charge_captured' ) );

		$notification = (object) [
			'data' => (object) [
				'object' => (object) [
					'id'              => 'ch_123',
					'object'          => 'charge',
					'captured'        => false,
					'amount'          => 5000,
					'amount_refunded' => 5000,
					'currency'        => 'usd',
					'refunds'         => (object) [
						'data' => [
							(object) [
								'id'     => 're_void',
								'amount' => 5000,
							],
						],
					],
				],
			],
		];

		$this->mock_webhook_handler->process_webhook_refund( $notification );

		$reloaded = wc_get_order( $order_id );
		$this->assertSame( 'no', $reloaded->get_meta( '_stripe_charge_captured' ) );
		$this->assertSame( OrderStatus::CANCELLED, $reloaded->get_status() );
	}

	/**
	 * Tests that a refund webhook finds the order via the intent ID when the charge ID is missing.
	 */
	public function test_process_webhook_refund_finds_order_via_intent_when_charge_id_missing() {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, 'pi_intent_1' );
		$order->save();

		$notification = (object) [
			'data' => (object) [
				'object' => (object) [
					'id'              => 'ch_missing',
					'object'          => 'charge',
					'payment_intent'  => 'pi_intent_1',
					'captured'        => true,
					'amount'          => 5000,
					'amount_refunded' => 1000,
					'currency'        => 'usd',
					'refunds'         => (object) [
						'data' => [
							(object) [
								'id'                  => 're_xyz',
								'amount'              => 1000,
								'balance_transaction' => 'txn_1',
							],
						],
					],
				],
			],
		];

		$this->mock_webhook_handler->process_webhook_refund( $notification );

		$reloaded = wc_get_order( $order->get_id() );

		// Charge ID back-filled and refund synced against the recovered order.
		$this->assertSame( 'ch_missing', $reloaded->get_transaction_id() );
		$this->assertSame( 're_xyz', WC_Stripe_Order_Helper::get_instance()->get_stripe_refund_id( $reloaded ) );

		// The created refund record carries its own Stripe refund ID.
		$refund_meta_key = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Order_Helper::class, 'META_STRIPE_REFUND_ID', 'string' );
		$refunds         = $reloaded->get_refunds();
		$this->assertCount( 1, $refunds );
		$this->assertSame( 're_xyz', $refunds[0]->get_meta( $refund_meta_key ) );
	}

	/**
	 * Tests that a Stripe-Dashboard refund webhook stores the refund ID on the WC refund record it creates.
	 */
	public function test_process_webhook_refund_stores_id_on_created_refund() {
		$refund_meta_key = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Order_Helper::class, 'META_STRIPE_REFUND_ID', 'string' );
		$order_helper    = WC_Stripe_Order_Helper::get_instance();

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->set_transaction_id( 'ch_123' );
		$order_helper->set_stripe_charge_captured( $order, true );
		$order->save();
		$order_id = $order->get_id();

		// An earlier refund already recorded: its ID sits on the record and (as the latest at the time) on the parent.
		$wc_refund_1 = wc_create_refund(
			[
				'order_id' => $order_id,
				'amount'   => 5.00,
			]
		);
		$this->assertNotWPError( $wc_refund_1 );
		$wc_refund_1->update_meta_data( $refund_meta_key, 're_1' );
		$wc_refund_1->save_meta_data();
		$order_helper->update_stripe_refund_id( $order, 're_1' );
		$order->save_meta_data();

		$notification = (object) [
			'data' => (object) [
				'object' => (object) [
					'id'              => 'ch_123',
					'object'          => 'charge',
					'captured'        => true,
					'amount'          => 5000,
					'amount_refunded' => 1200,
					'currency'        => 'usd',
					'refunds'         => (object) [
						'data' => [
							(object) [
								'id'                  => 're_2',
								'amount'              => 700,
								'balance_transaction' => 'txn_2',
							],
						],
					],
				],
			],
		];

		$this->mock_webhook_handler->process_webhook_refund( $notification );

		$reloaded = wc_get_order( $order_id );
		$refunds  = $reloaded->get_refunds();
		$this->assertCount( 2, $refunds );

		$refunds_by_stripe_id = [];
		foreach ( $refunds as $refund ) {
			$refunds_by_stripe_id[ $refund->get_meta( $refund_meta_key ) ] = $refund;
		}

		// The new record carries the incoming ID; the earlier record is untouched.
		$this->assertArrayHasKey( 're_2', $refunds_by_stripe_id );
		$this->assertSame( 7.00, (float) $refunds_by_stripe_id['re_2']->get_amount() );
		$this->assertArrayHasKey( 're_1', $refunds_by_stripe_id );
		$this->assertSame( 5.00, (float) $refunds_by_stripe_id['re_1']->get_amount() );

		// Parent meta keeps tracking the latest refund (unchanged behavior).
		$this->assertSame( 're_2', $order_helper->get_stripe_refund_id( $reloaded ) );

		// Stripe delivers webhooks at least once: a replay of the same notification must be
		// deduplicated by the parent-meta guard — no third refund, stored IDs untouched.
		$this->mock_webhook_handler->process_webhook_refund( $notification );

		$reloaded = wc_get_order( $order_id );
		$this->assertCount( 2, $reloaded->get_refunds() );
		$this->assertSame( 're_2', $order_helper->get_stripe_refund_id( $reloaded ) );

		$replayed_ids = [];
		foreach ( $reloaded->get_refunds() as $refund ) {
			$replayed_ids[] = $refund->get_meta( $refund_meta_key );
		}
		sort( $replayed_ids );
		$this->assertSame( [ 're_1', 're_2' ], $replayed_ids );
	}

	/**
	 * Stripe delivers `charge.refunded` at least once, so an event for a refund the order already
	 * accounts for must not create another WC refund, whichever way the refund is recognized.
	 *
	 * @param array  $records          Fixture refund records as `[ amount, stripe refund ID or null ]`.
	 * @param string $latest_refund_id Stripe refund ID stored on the parent order.
	 * @param string $event_refund_id  Stripe refund ID the redelivered event carries.
	 *
	 * @dataProvider provide_test_process_webhook_refund_ignores_redelivery
	 */
	public function test_process_webhook_refund_ignores_redelivery( array $records, string $latest_refund_id, string $event_refund_id ) {
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order        = $this->create_captured_stripe_order( 'ch_123' );
		$order_id     = $order->get_id();

		foreach ( $records as [ $amount, $stripe_refund_id ] ) {
			$this->create_refund_record( $order_id, $amount, $stripe_refund_id );
		}
		$order_helper->update_stripe_refund_id( $order, $latest_refund_id );
		$order->save_meta_data();

		$records_before = $this->get_refund_records_summary( $order_id );

		$this->mock_webhook_handler->process_webhook_refund( $this->get_charge_refunded_notification( 'ch_123', $event_refund_id, 500 ) );

		$this->assertSame( $records_before, $this->get_refund_records_summary( $order_id ) );
		$this->assertSame( $latest_refund_id, $order_helper->get_stripe_refund_id( wc_get_order( $order_id ) ) );
	}

	/**
	 * Data provider for `test_process_webhook_refund_ignores_redelivery`.
	 *
	 * @return array
	 */
	public function provide_test_process_webhook_refund_ignores_redelivery(): array {
		return [
			// A later refund has overwritten the parent meta, so only the record identifies it.
			'earlier refund with its own record'    => [
				'records'          => [ [ 5.00, 're_1' ], [ 7.00, 're_2' ] ],
				'latest refund id' => 're_2',
				'event refund id'  => 're_1',
			],
			// Records created before 10.9.0 carry no ID, so only the parent meta identifies it.
			'latest refund with an untagged record' => [
				'records'          => [ [ 5.00, null ] ],
				'latest refund id' => 're_1',
				'event refund id'  => 're_1',
			],
		];
	}

	/**
	 * A skipped duplicate must not lock the order: a lock left behind made the next legitimate refund
	 * event inside the lock window return early with a 200, so Stripe never retried it and the WC
	 * refund was never created.
	 */
	public function test_process_webhook_refund_does_not_lock_the_order_when_skipping_a_duplicate() {
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order        = $this->create_captured_stripe_order( 'ch_123' );
		$order_id     = $order->get_id();

		$this->create_refund_record( $order_id, 5.00, 're_1' );
		$order_helper->update_stripe_refund_id( $order, 're_1' );
		$order->save_meta_data();

		$this->mock_webhook_handler->process_webhook_refund( $this->get_charge_refunded_notification( 'ch_123', 're_1', 500 ) );

		$this->assertCount( 1, wc_get_order( $order_id )->get_refunds() );
		$this->assertEmpty( $order_helper->get_order_existing_refund_lock( wc_get_order( $order_id ) ) );

		$this->mock_webhook_handler->process_webhook_refund( $this->get_charge_refunded_notification( 'ch_123', 're_2', 700 ) );

		$this->assertSame(
			[
				[ 're_1', 5.00 ],
				[ 're_2', 7.00 ],
			],
			$this->get_refund_records_summary( $order_id )
		);
		$this->assertEmpty( $order_helper->get_order_existing_refund_lock( wc_get_order( $order_id ) ) );
	}

	/**
	 * Tests for `process_webhook_refund_updated`.
	 *
	 * @param string $notification_status The notification status.
	 * @param bool   $email_triggered Whether an email should be triggered.
	 * @param string $expected_note The expected order note.
	 * @return void
	 *
	 * @dataProvider provide_test_process_webhook_refund_updated
	 */
	public function test_process_webhook_refund_updated( $notification_status, $email_triggered, $expected_note ) {
		$refund_id = 'refund_123';
		$charge_id = 'ch_123';

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->set_transaction_id( $charge_id );
		$order->save();

		WC_Stripe_Order_Helper::get_instance()->update_stripe_refund_id( $order, $refund_id );
		$order->save_meta_data();

		$refund = $this->create_refund_record( $order->get_id(), 10.00, $refund_id );

		$notification = $this->get_refund_updated_notification( $refund_id, $charge_id, 1000, $notification_status );

		$this->mock_webhook_handler
			->expects( $email_triggered ? $this->once() : $this->never() )
			->method( 'send_failed_refund_emails' );

		$this->mock_webhook_handler->process_webhook_refund_updated( $notification );

		if ( empty( $expected_note ) ) {
			$this->assertSame( [], preg_grep( '/Refund (failed|canceled) for/', $this->get_order_note_contents( $order->get_id() ) ) );
			$this->assertInstanceOf( WC_Order_Refund::class, wc_get_order( $refund->get_id() ) );
			return;
		}

		$this->assert_order_has_note_matching( $expected_note, $order->get_id() );
		$this->assertFalse( wc_get_order( $refund->get_id() ) );
	}

	/**
	 * A failure event must remove only the record carrying the event's refund ID, and redelivering the
	 * same event must change nothing. Matching by recency instead removes a successful refund on a
	 * repeat, and removes a later manual refund in place of the failed one.
	 */
	public function test_process_webhook_refund_updated_deletes_only_the_record_named_by_the_event() {
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order        = $this->create_captured_stripe_order( 'ch_123' );
		$order_id     = $order->get_id();

		$this->create_refund_record( $order_id, 6.00, 're_paid_out' );
		$this->create_refund_record( $order_id, 3.00, 're_failed' );
		$this->create_refund_record( $order_id, 1.00 ); // Manual refund: newest record, no Stripe ID.
		$order_helper->update_stripe_refund_id( $order, 're_failed' );
		// The failure leaves a processing order's status as it is, so nothing but the handler's own
		// save can store the failure reason.
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();

		$this->mock_webhook_handler
			->expects( $this->once() )
			->method( 'send_failed_refund_emails' );
		// Reversing the refund's fees twice would misstate the order's stored fee and net.
		$this->mock_webhook_handler
			->expects( $this->once() )
			->method( 'update_fees' )
			->with( $this->anything(), 'txn_failure' );

		$notification = $this->get_refund_updated_notification( 're_failed', 'ch_123', 300 );
		$notification->data->object->failure_balance_transaction = 'txn_failure';
		$this->mock_webhook_handler->process_webhook_refund_updated( $notification );
		$this->mock_webhook_handler->process_webhook_refund_updated( $notification );

		$this->assertSame(
			[
				[ '', 1.00 ],
				[ 're_paid_out', 6.00 ],
			],
			$this->get_refund_records_summary( $order_id )
		);
		$this->assertCount( 1, preg_grep( '/Refund failed for .* re_failed/', $this->get_order_note_contents( $order_id ) ) );
		$this->assertSame( 'bank_account_rejected', $order_helper->get_stripe_refund_failure_reason( wc_get_order( $order_id ) ) );
	}

	/**
	 * A refund can fail days after a later refund was issued (e.g. bank debit rails), by which time the
	 * parent-order meta points at the later refund. The earlier refund's record must still be removed,
	 * and `woocommerce_refund_deleted` must keep naming the refund that failed, not the latest one.
	 */
	public function test_process_webhook_refund_updated_handles_failure_of_an_earlier_refund() {
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order        = $this->create_captured_stripe_order( 'ch_123' );
		$order_id     = $order->get_id();

		$this->create_refund_record( $order_id, 6.00, 're_earlier' );
		$this->create_refund_record( $order_id, 3.00, 're_latest' );
		$order_helper->update_stripe_refund_id( $order, 're_latest' );
		$order->save_meta_data();

		$this->mock_webhook_handler
			->expects( $this->once() )
			->method( 'send_failed_refund_emails' );

		$deleted          = [];
		$record_deletions = function ( $refund_id, $parent_order_id ) use ( &$deleted ) {
			$deleted[] = [ $refund_id, $parent_order_id ];
		};
		add_action( 'woocommerce_refund_deleted', $record_deletions, 10, 2 );

		$this->mock_webhook_handler->process_webhook_refund_updated( $this->get_refund_updated_notification( 're_earlier', 'ch_123', 600 ) );

		remove_action( 'woocommerce_refund_deleted', $record_deletions, 10 );

		$this->assertSame( [ [ 're_earlier', $order_id ] ], $deleted );
		$this->assertSame( [ [ 're_latest', 3.00 ] ], $this->get_refund_records_summary( $order_id ) );
		$this->assert_order_has_note_containing( 'Refund ID: re_earlier', $order_id );
	}

	/**
	 * A repeat of the latest refund's event must stay a no-op after another refund on the order has
	 * failed with a different status in between: the order keeps one refund status for all its
	 * refunds, so it cannot tell which refund's failure was handled.
	 */
	public function test_process_webhook_refund_updated_ignores_a_repeat_after_another_refund_failed() {
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order        = $this->create_captured_stripe_order( 'ch_123' );
		$order_id     = $order->get_id();

		$this->create_refund_record( $order_id, 6.00, 're_earlier' );
		$this->create_refund_record( $order_id, 3.00, 're_latest' );
		$order_helper->update_stripe_refund_id( $order, 're_latest' );
		$order->save_meta_data();

		$this->mock_webhook_handler
			->expects( $this->exactly( 2 ) )
			->method( 'send_failed_refund_emails' );
		$this->mock_webhook_handler
			->expects( $this->once() )
			->method( 'update_fees' )
			->with( $this->anything(), 'txn_latest' );

		$latest_canceled = $this->get_refund_updated_notification( 're_latest', 'ch_123', 300, 'canceled' );
		$latest_canceled->data->object->failure_balance_transaction = 'txn_latest';

		$this->mock_webhook_handler->process_webhook_refund_updated( $latest_canceled );
		$this->mock_webhook_handler->process_webhook_refund_updated( $this->get_refund_updated_notification( 're_earlier', 'ch_123', 600 ) );
		$this->mock_webhook_handler->process_webhook_refund_updated( $latest_canceled );

		$this->assertSame( [], $this->get_refund_records_summary( $order_id ) );
		$this->assertCount( 1, preg_grep( '/Refund canceled for .* re_latest/', $this->get_order_note_contents( $order_id ) ) );
	}

	/**
	 * A failure event is only acted on when a refund record carries its refund ID. Records created
	 * before 10.9.0 carry none, and picking one by its position among the order's refunds would
	 * remove a manual or paid out refund whenever the guess is wrong.
	 *
	 * The failure is logged as an error only when a record without an ID is left on the order, since
	 * that record may be the failed refund's. Otherwise the event is a repeat or names an unknown refund.
	 *
	 * @param array  $records         Fixture refund records as `[ amount, stripe refund ID or null ]`.
	 * @param string $event_refund_id Stripe refund ID the event is for.
	 * @param bool   $logs_error      Whether the ignored failure is logged as an error.
	 *
	 * @dataProvider provide_test_process_webhook_refund_updated_ignores_a_refund_no_record_carries
	 */
	public function test_process_webhook_refund_updated_ignores_a_refund_no_record_carries( array $records, string $event_refund_id, bool $logs_error ) {
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order        = $this->create_captured_stripe_order( 'ch_123' );
		$order_id     = $order->get_id();

		foreach ( $records as [ $amount, $stripe_refund_id ] ) {
			$this->create_refund_record( $order_id, $amount, $stripe_refund_id );
		}
		$order_helper->update_stripe_refund_id( $order, 're_latest' );
		$order->save_meta_data();

		$records_before = $this->get_refund_records_summary( $order_id );

		$this->mock_webhook_handler
			->expects( $this->never() )
			->method( 'send_failed_refund_emails' );
		$this->mock_webhook_handler
			->expects( $this->never() )
			->method( 'update_fees' );

		$original_logger = WC_Stripe_Logger::$logger;
		$mock_logger     = $this->createMock( WC_Logger::class );
		$mock_logger
			->expects( $logs_error ? $this->once() : $this->never() )
			->method( 'error' )
			->with( $this->stringContains( $event_refund_id ) );
		WC_Stripe_Logger::$logger = $mock_logger;

		$notification = $this->get_refund_updated_notification( $event_refund_id, 'ch_123', 400 );
		$notification->data->object->failure_balance_transaction = 'txn_failure';

		try {
			$this->mock_webhook_handler->process_webhook_refund_updated( $notification );
		} finally {
			WC_Stripe_Logger::$logger = $original_logger;
		}

		$this->assertSame( $records_before, $this->get_refund_records_summary( $order_id ) );
		$this->assertSame( [], preg_grep( '/Refund failed for/', $this->get_order_note_contents( $order_id ) ) );
	}

	/**
	 * Data provider for `test_process_webhook_refund_updated_ignores_a_refund_no_record_carries`.
	 *
	 * @return array
	 */
	public function provide_test_process_webhook_refund_updated_ignores_a_refund_no_record_carries(): array {
		return [
			'latest refund, sole record has no ID'       => [
				'records'         => [ [ 4.00, null ] ],
				'event_refund_id' => 're_latest',
				'logs_error'      => true,
			],
			'latest refund, next to a paid out refund'   => [
				'records'         => [ [ 6.00, 're_paid_out' ], [ 4.00, null ] ],
				'event_refund_id' => 're_latest',
				'logs_error'      => true,
			],
			'latest refund, order has no refund records' => [
				'records'         => [],
				'event_refund_id' => 're_latest',
				'logs_error'      => false,
			],
			'latest refund, every record carries an ID'  => [
				'records'         => [ [ 6.00, 're_paid_out' ] ],
				'event_refund_id' => 're_latest',
				'logs_error'      => false,
			],
			'refund the order does not know'             => [
				'records'         => [ [ 4.00, null ] ],
				'event_refund_id' => 're_unknown',
				'logs_error'      => true,
			],
		];
	}

	/**
	 * A failed or canceled refund must not undo the outcome of a dispute or release a dispute/review hold.
	 *
	 * @param string $order_status                Order status when the refund update arrives.
	 * @param bool   $order_status_final          Whether a closed dispute has made the status final.
	 * @param string $status_before_hold          Stored pre-hold status, or an empty string when there is none.
	 * @param string $refund_status               Refund status in the notification.
	 * @param string $failure_reason              Refund failure reason in the notification.
	 * @param string $expected_status             Expected order status afterwards.
	 * @param string $expected_status_before_hold Expected stored pre-hold status afterwards.
	 * @return void
	 *
	 * @dataProvider provide_test_process_webhook_refund_updated_with_dispute_or_hold
	 */
	public function test_process_webhook_refund_updated_with_dispute_or_hold(
		string $order_status,
		bool $order_status_final,
		string $status_before_hold,
		string $refund_status,
		string $failure_reason,
		string $expected_status,
		string $expected_status_before_hold
	): void {
		$refund_id = 'refund_123';
		$charge_id = 'ch_123';

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->set_transaction_id( $charge_id );
		$order->set_status( $order_status );
		if ( '' !== $status_before_hold ) {
			$order->update_meta_data( '_stripe_status_before_hold', $status_before_hold );
		}
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order_helper->update_stripe_refund_id( $order, $refund_id );
		if ( $order_status_final ) {
			$order_helper->set_stripe_status_final( $order, true );
		}
		$order->save();

		// WooCommerce already creates a full refund when the status becomes refunded.
		$refunds = wc_get_order( $order->get_id() )->get_refunds();
		$refund  = $refunds ? $refunds[0] : wc_create_refund(
			[
				'order_id' => $order->get_id(),
				'amount'   => 10,
			]
		);

		// The failure handler only acts on the record that carries the event's Stripe refund ID.
		$order_helper->update_stripe_refund_id_for_refund( $refund, $refund_id );
		$refund->save_meta_data();

		$notification = (object) [
			'data' => (object) [
				'object' => (object) [
					'id'             => $refund_id,
					'charge'         => $charge_id,
					'amount'         => 1000,
					'failure_reason' => $failure_reason,
					'status'         => $refund_status,
				],
			],
		];

		$this->mock_webhook_handler
			->expects( $this->once() )
			->method( 'send_failed_refund_emails' );

		$this->mock_webhook_handler->process_webhook_refund_updated( $notification );

		$updated_order = wc_get_order( $order->get_id() );

		$this->assertSame( $expected_status, $updated_order->get_status() );
		$this->assertSame( $expected_status_before_hold, $updated_order->get_meta( '_stripe_status_before_hold' ) );
		$this->assertSame( $refund_status, $updated_order->get_meta( '_stripe_refund_status' ) );
		$this->assertSame( $failure_reason, $updated_order->get_meta( '_stripe_refund_failure_reason' ) );
		$this->assertSame( 0.0, (float) $updated_order->get_total_refunded() );
		$this->assert_order_has_note_matching(
			'/Refund ' . $refund_status . ' for .* - Refund ID: ' . $refund_id . ' - Reason: /',
			$order->get_id()
		);
	}

	/**
	 * Provider for `test_process_webhook_refund_updated_with_dispute_or_hold`.
	 *
	 * @return array
	 */
	public function provide_test_process_webhook_refund_updated_with_dispute_or_hold() {
		return [
			'lost dispute keeps the order failed'                  => [
				'order status'                => OrderStatus::FAILED,
				'order status final'          => true,
				'status before hold'          => OrderStatus::REFUNDED,
				'refund status'               => 'failed',
				'failure reason'              => 'charge_for_pending_refund_disputed',
				'expected status'             => OrderStatus::FAILED,
				'expected status before hold' => OrderStatus::REFUNDED,
			],
			'won dispute reverts the refund that failed'           => [
				'order status'                => OrderStatus::REFUNDED,
				'order status final'          => true,
				'status before hold'          => OrderStatus::REFUNDED,
				'refund status'               => 'failed',
				'failure reason'              => 'charge_for_pending_refund_disputed',
				'expected status'             => OrderStatus::PROCESSING,
				'expected status before hold' => OrderStatus::REFUNDED,
			],
			'later refund after a won dispute still reverts'       => [
				'order status'                => OrderStatus::REFUNDED,
				'order status final'          => true,
				'status before hold'          => OrderStatus::COMPLETED,
				'refund status'               => 'failed',
				'failure reason'              => 'expired_or_canceled_card',
				'expected status'             => OrderStatus::PROCESSING,
				'expected status before hold' => OrderStatus::COMPLETED,
			],
			'open dispute keeps the hold after a failed refund'    => [
				'order status'                => OrderStatus::ON_HOLD,
				'order status final'          => false,
				'status before hold'          => OrderStatus::REFUNDED,
				'refund status'               => 'failed',
				'failure reason'              => 'charge_for_pending_refund_disputed',
				'expected status'             => OrderStatus::ON_HOLD,
				'expected status before hold' => OrderStatus::PROCESSING,
			],
			'open dispute keeps the hold after a canceled refund'  => [
				'order status'                => OrderStatus::ON_HOLD,
				'order status final'          => false,
				'status before hold'          => OrderStatus::REFUNDED,
				'refund status'               => 'canceled',
				'failure reason'              => 'charge_for_pending_refund_disputed',
				'expected status'             => OrderStatus::ON_HOLD,
				'expected status before hold' => OrderStatus::PROCESSING,
			],
			'hold keeps a pre-hold status that was not a refund'   => [
				'order status'                => OrderStatus::ON_HOLD,
				'order status final'          => false,
				'status before hold'          => OrderStatus::COMPLETED,
				'refund status'               => 'failed',
				'failure reason'              => 'charge_for_pending_refund_disputed',
				'expected status'             => OrderStatus::ON_HOLD,
				'expected status before hold' => OrderStatus::COMPLETED,
			],
			'no dispute or hold still reverts the refunded status' => [
				'order status'                => OrderStatus::REFUNDED,
				'order status final'          => false,
				'status before hold'          => '',
				'refund status'               => 'failed',
				'failure reason'              => 'charge_for_pending_refund_disputed',
				'expected status'             => OrderStatus::PROCESSING,
				'expected status before hold' => '',
			],
		];
	}

	/**
	 * Test that checkout session failure returns early when no order is found.
	 *
	 * @return void
	 */
	public function test_process_checkout_session_failure_returns_when_order_is_not_found(): void {
		$notification = (object) [
			'type' => 'checkout.session.expired',
			'data' => (object) [
				'object' => (object) [
					'id' => 'cs_missing_order',
				],
			],
		];

		$hook_calls = 0;
		$hook       = function () use ( &$hook_calls ) {
			++$hook_calls;
		};
		add_action( 'wc_gateway_stripe_process_webhook_payment_error', $hook, 10, 2 );

		$this->mock_webhook_handler->process_checkout_session_failure( $notification );
		remove_action( 'wc_gateway_stripe_process_webhook_payment_error', $hook, 10 );

		$resolved_order_property = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'resolved_order' );
		$resolved_order_property->setAccessible( true );

		$this->assertNull( $resolved_order_property->getValue( $this->mock_webhook_handler ) );
		$this->assertSame( 0, $hook_calls );
	}

	/**
	 * Provider for checkout session failure event types.
	 *
	 * @return array
	 */
	public function provide_checkout_session_failure_event_types(): array {
		return [
			'checkout.session.expired'              => [
				'event_type'      => 'checkout.session.expired',
				'expected_note'   => 'The checkout session has expired.',
				'expected_status' => OrderStatus::CANCELLED,
			],
			'checkout.session.async_payment_failed' => [
				'event_type'      => 'checkout.session.async_payment_failed',
				'expected_note'   => 'The async payment for this checkout session has failed.',
				'expected_status' => OrderStatus::FAILED,
			],
		];
	}

	/**
	 * Test that checkout session failure moves pending orders to the expected status per event type.
	 *
	 * @dataProvider provide_checkout_session_failure_event_types
	 *
	 * @param string $event_type Event type.
	 * @param string $expected_note Expected note content.
	 * @param string $expected_status Expected resulting order status.
	 * @return void
	 */
	public function test_process_checkout_session_failure_sets_expected_status_for_event_type( string $event_type, string $expected_note, string $expected_status ): void {
		$checkout_session_id = 'cs_test_failed';
		$order               = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		$order_helper = $this->createPartialMock( WC_Stripe_Order_Helper::class, [ 'is_stripe_status_final' ] );
		$order_helper->expects( $this->once() )
			->method( 'is_stripe_status_final' )
			->willReturn( false );
		WC_Stripe_Order_Helper::set_instance( $order_helper );

		$notification = (object) [
			'type' => $event_type,
			'data' => (object) [
				'object' => (object) [
					'id' => $checkout_session_id,
				],
			],
		];

		$hook_calls = 0;
		$hook       = function ( $hook_order, $hook_notification ) use ( $order, $notification, $expected_status, &$hook_calls ) {
			++$hook_calls;
			$this->assertSame( $order->get_id(), $hook_order->get_id() );
			$this->assertSame( $notification, $hook_notification );
			// The action must fire after the status transition; see handle_checkout_session_failure().
			$this->assertSame( $expected_status, $hook_order->get_status() );
		};
		add_action( 'wc_gateway_stripe_process_webhook_payment_error', $hook, 10, 2 );

		$this->mock_webhook_handler->process_checkout_session_failure( $notification );
		remove_action( 'wc_gateway_stripe_process_webhook_payment_error', $hook, 10 );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $expected_status, $order->get_status() );
		$this->assertSame( 1, $hook_calls );

		$this->assert_order_has_note_containing( $expected_note, $order->get_id() );
	}

	/**
	 * Test that checkout session failure does not change status for final Stripe orders.
	 *
	 * @return void
	 */
	public function test_process_checkout_session_failure_returns_for_final_stripe_status(): void {
		$checkout_session_id = 'cs_test_final_status';
		$order               = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		$order_helper = $this->createPartialMock( WC_Stripe_Order_Helper::class, [ 'is_stripe_status_final' ] );
		$order_helper->expects( $this->once() )
			->method( 'is_stripe_status_final' )
			->willReturn( true );
		WC_Stripe_Order_Helper::set_instance( $order_helper );

		$notification = (object) [
			'type' => 'checkout.session.async_payment_failed',
			'data' => (object) [
				'object' => (object) [
					'id' => $checkout_session_id,
				],
			],
		];

		$hook_calls = 0;
		$hook       = function () use ( &$hook_calls ) {
			++$hook_calls;
		};
		add_action( 'wc_gateway_stripe_process_webhook_payment_error', $hook, 10, 2 );

		$this->mock_webhook_handler->process_checkout_session_failure( $notification );
		remove_action( 'wc_gateway_stripe_process_webhook_payment_error', $hook, 10 );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::PROCESSING, $order->get_status() );
		$this->assertSame( 0, $hook_calls );
	}

	/**
	 * Test that duplicate checkout session failure webhooks return early when the order is already failed.
	 *
	 * @dataProvider provide_checkout_session_failure_event_types
	 *
	 * @param string $event_type Event type.
	 * @param string $unused_note Unused; provider shares rows with other tests.
	 * @param string $unused_status Unused; provider shares rows with other tests.
	 * @return void
	 */
	public function test_process_checkout_session_failure_returns_early_when_order_already_failed( string $event_type, string $unused_note, string $unused_status ): void {
		$checkout_session_id = 'cs_test_duplicate';
		$order               = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->set_status( OrderStatus::FAILED );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		$notes_before = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 100,
			]
		);

		$order_helper = $this->createPartialMock( WC_Stripe_Order_Helper::class, [ 'is_stripe_status_final' ] );
		$order_helper->expects( $this->once() )
			->method( 'is_stripe_status_final' )
			->willReturn( false );
		WC_Stripe_Order_Helper::set_instance( $order_helper );

		$webhook_handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'send_failed_order_email' ] )
			->getMock();

		$webhook_handler->expects( $this->never() )->method( 'send_failed_order_email' );

		$notification = (object) [
			'type' => $event_type,
			'data' => (object) [
				'object' => (object) [
					'id' => $checkout_session_id,
				],
			],
		];

		$hook_calls = 0;
		$hook       = function () use ( &$hook_calls ) {
			++$hook_calls;
		};
		add_action( 'wc_gateway_stripe_process_webhook_payment_error', $hook, 10, 2 );

		$webhook_handler->process_checkout_session_failure( $notification );

		remove_action( 'wc_gateway_stripe_process_webhook_payment_error', $hook, 10 );

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::FAILED, $order->get_status() );
		$this->assertSame( 0, $hook_calls );

		$notes_after = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 100,
			]
		);
		$this->assertCount( count( $notes_before ), $notes_after );
	}

	/**
	 * Builds a pending order linked to a checkout session, with `is_stripe_status_final` stubbed false.
	 *
	 * @param string $checkout_session_id Checkout session ID to link.
	 * @param string $status              Status to start the order in.
	 * @param string $payment_method      Payment method to assign to the order.
	 * @return WC_Order
	 */
	private function create_checkout_session_order( string $checkout_session_id, string $status = OrderStatus::PENDING, string $payment_method = 'stripe' ): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( $payment_method );
		$order->set_status( $status );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		$order_helper = $this->createPartialMock( WC_Stripe_Order_Helper::class, [ 'is_stripe_status_final' ] );
		$order_helper->expects( $this->any() )
			->method( 'is_stripe_status_final' )
			->willReturn( false );
		WC_Stripe_Order_Helper::set_instance( $order_helper );

		return $order;
	}

	/**
	 * Test that a stale Checkout Session cannot change an order submitted through another gateway.
	 *
	 * @dataProvider provide_checkout_session_failure_event_types
	 *
	 * @param string $event_type    Event type.
	 * @param string $unused_note   Unused; provider shares rows with other tests.
	 * @param string $unused_status Unused; provider shares rows with other tests.
	 * @return void
	 */
	public function test_checkout_session_failure_returns_for_non_stripe_gateway( string $event_type, string $unused_note, string $unused_status ): void {
		$session_id = 'cs_test_other_gateway_' . md5( $event_type );
		$order      = $this->create_checkout_session_order( $session_id, OrderStatus::ON_HOLD, 'cheque' );
		$notes      = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 100,
			]
		);

		$webhook_handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'send_failed_order_email' ] )
			->getMock();
		$webhook_handler->expects( $this->never() )->method( 'send_failed_order_email' );

		$hook_calls = 0;
		$hook       = function () use ( &$hook_calls ) {
			++$hook_calls;
		};
		add_action( 'wc_gateway_stripe_process_webhook_payment_error', $hook, 10, 2 );

		$webhook_handler->process_checkout_session_failure( $this->build_checkout_session_notification( $event_type, $session_id ) );

		remove_action( 'wc_gateway_stripe_process_webhook_payment_error', $hook, 10 );

		$this->assertSame( OrderStatus::ON_HOLD, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 0, $hook_calls );
		$this->assertCount(
			count( $notes ),
			wc_get_order_notes(
				[
					'order_id' => $order->get_id(),
					'limit'    => 100,
				]
			)
		);
	}

	/**
	 * Builds a checkout session notification.
	 *
	 * @param string $event_type          Event type.
	 * @param string $checkout_session_id Checkout session ID.
	 * @return object
	 */
	private function build_checkout_session_notification( string $event_type, string $checkout_session_id ) {
		return (object) [
			'type' => $event_type,
			'data' => (object) [
				'object' => (object) [
					'id' => $checkout_session_id,
				],
			],
		];
	}

	/**
	 * Test that an expired checkout session never sends the failed order email.
	 *
	 * @return void
	 */
	public function test_expired_checkout_session_does_not_send_failed_order_email(): void {
		$order = $this->create_checkout_session_order( 'cs_test_expired_no_email' );

		$webhook_handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'send_failed_order_email' ] )
			->getMock();
		$webhook_handler->expects( $this->never() )->method( 'send_failed_order_email' );

		$webhook_handler->process_checkout_session_failure( $this->build_checkout_session_notification( 'checkout.session.expired', 'cs_test_expired_no_email' ) );

		$this->assertSame( OrderStatus::CANCELLED, wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * Test that an async payment failure still sends the failed order email.
	 *
	 * @return void
	 */
	public function test_async_payment_failed_still_sends_failed_order_email(): void {
		$order = $this->create_checkout_session_order( 'cs_test_async_email' );

		$webhook_handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'send_failed_order_email' ] )
			->getMock();
		$webhook_handler->expects( $this->once() )
			->method( 'send_failed_order_email' )
			->with(
				$order->get_id(),
				[
					'from' => OrderStatus::PENDING,
					'to'   => OrderStatus::FAILED,
				]
			);

		$webhook_handler->process_checkout_session_failure( $this->build_checkout_session_notification( 'checkout.session.async_payment_failed', 'cs_test_async_email' ) );

		$this->assertSame( OrderStatus::FAILED, wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * Test that an expired checkout session leaves an already cancelled order untouched.
	 *
	 * @return void
	 */
	public function test_expired_checkout_session_returns_early_when_order_already_cancelled(): void {
		$order = $this->create_checkout_session_order( 'cs_test_already_cancelled', OrderStatus::CANCELLED );

		$notes_before = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 100,
			]
		);

		$hook_calls = 0;
		$hook       = function () use ( &$hook_calls ) {
			++$hook_calls;
		};
		add_action( 'wc_gateway_stripe_process_webhook_payment_error', $hook, 10, 2 );

		$this->mock_webhook_handler->process_checkout_session_failure( $this->build_checkout_session_notification( 'checkout.session.expired', 'cs_test_already_cancelled' ) );

		remove_action( 'wc_gateway_stripe_process_webhook_payment_error', $hook, 10 );

		$this->assertSame( OrderStatus::CANCELLED, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( 0, $hook_calls );

		$notes_after = wc_get_order_notes(
			[
				'order_id' => $order->get_id(),
				'limit'    => 100,
			]
		);
		$this->assertCount( count( $notes_before ), $notes_after );
	}

	/**
	 * Test that an async payment failure still fails an already cancelled order.
	 *
	 * Core's `wc_cancel_unpaid_orders()` can cancel a pending order before a delayed notification
	 * payment method reports its failure, and that failure must still be recorded.
	 *
	 * @return void
	 */
	public function test_async_payment_failed_still_fails_an_already_cancelled_order(): void {
		$order = $this->create_checkout_session_order( 'cs_test_cancelled_then_async', OrderStatus::CANCELLED );

		$this->mock_webhook_handler->process_checkout_session_failure( $this->build_checkout_session_notification( 'checkout.session.async_payment_failed', 'cs_test_cancelled_then_async' ) );

		$this->assertSame( OrderStatus::FAILED, wc_get_order( $order->get_id() )->get_status() );
		$this->assert_order_has_note_containing( 'The async payment for this checkout session has failed.', $order->get_id() );
	}

	/**
	 * Provider for checkout session failure events arriving inline or as a deferred retry.
	 *
	 * @return array
	 */
	public function provide_locked_checkout_session_failure_events(): array {
		return [
			'expired, inline'                => [ 'checkout.session.expired', false, OrderStatus::CANCELLED ],
			'expired, deferred'              => [ 'checkout.session.expired', true, OrderStatus::CANCELLED ],
			'async payment failed, inline'   => [ 'checkout.session.async_payment_failed', false, OrderStatus::FAILED ],
			'async payment failed, deferred' => [ 'checkout.session.async_payment_failed', true, OrderStatus::FAILED ],
		];
	}

	/**
	 * A failure event that finds the order payment lock taken must be retried, not dropped.
	 *
	 * A dropped event can leave an expired order Pending, and a failed async payment depending on
	 * `charge.failed` alone. The action is held for the retry that handles the event, so it fires once.
	 *
	 * @dataProvider provide_locked_checkout_session_failure_events
	 *
	 * @param string $event_type      Checkout session failure event type.
	 * @param bool   $deferred        Whether the event runs as a deferred retry instead of inline.
	 * @param string $expected_status Order status after the retry.
	 * @return void
	 */
	public function test_checkout_session_failure_requeues_while_order_payment_locked( string $event_type, bool $deferred, string $expected_status ): void {
		$session_id = 'cs_test_locked_failure';
		$order      = $this->create_checkout_session_order( $session_id, OrderStatus::ON_HOLD );

		// A real helper, so the handler's own lock_order_payment() call reports the order as locked.
		$order_helper = new WC_Stripe_Order_Helper();
		WC_Stripe_Order_Helper::set_instance( $order_helper );
		$this->assertFalse( $order_helper->lock_order_payment( $order ) );

		$notification = $this->build_checkout_session_notification( $event_type, $session_id );
		$handler      = new WC_Stripe_Webhook_Handler();
		$retry_args   = [
			'type'         => $event_type,
			'data'         => [ 'session_id' => $session_id ],
			'notification' => $notification,
		];

		$fired    = 0;
		$listener = function () use ( &$fired ) {
			++$fired;
		};
		add_action( 'wc_stripe_webhook_received', $listener );

		$start = time();
		try {
			if ( $deferred ) {
				$handler->process_deferred_webhook( $event_type, [ 'session_id' => $session_id ], $notification );
			} else {
				$handler->process_webhook( wp_json_encode( $notification ) );
			}
			$retry_at = as_next_scheduled_action( 'wc_stripe_deferred_webhook', $retry_args, WC_Stripe_Action_Scheduler_Service::GROUP_ID );

			// The lock is released within seconds, so the retry must not wait for the 2-minute deferred delay.
			$this->assertIsInt( $retry_at );
			$this->assertGreaterThanOrEqual( $start + 10, $retry_at );
			$this->assertLessThan( $start + MINUTE_IN_SECONDS, $retry_at );
			$this->assertSame( OrderStatus::ON_HOLD, wc_get_order( $order->get_id() )->get_status() );
			$this->assertSame( 0, $fired, 'wc_stripe_webhook_received must wait for the retry that handles the event.' );

			$order_helper->unlock_order_payment( $order );
			$handler->process_deferred_webhook( $retry_args['type'], $retry_args['data'], $retry_args['notification'] );

			$this->assertSame( $expected_status, wc_get_order( $order->get_id() )->get_status() );
			$this->assertSame( 1, $fired, 'wc_stripe_webhook_received must fire once, from the retry.' );
		} finally {
			remove_action( 'wc_stripe_webhook_received', $listener );
			as_unschedule_all_actions( 'wc_stripe_deferred_webhook', $retry_args, WC_Stripe_Action_Scheduler_Service::GROUP_ID );
			$order_helper->unlock_order_payment( $order );
		}
	}

	/**
	 * Provider for order changes made by another request just before the failure handler gets the lock.
	 *
	 * @return array
	 */
	public function provide_order_changes_before_checkout_session_failure_lock(): array {
		return [
			'order paid'       => [ 'checkout.session.async_payment_failed', 'paid', OrderStatus::PROCESSING ],
			'session unlinked' => [ 'checkout.session.expired', 'unlinked', OrderStatus::PENDING ],
		];
	}

	/**
	 * A failure event must not cancel or fail an order that was paid, or moved on to another payment
	 * attempt, between the order lookup and the lock.
	 *
	 * @dataProvider provide_order_changes_before_checkout_session_failure_lock
	 *
	 * @param string $event_type      Checkout session failure event type.
	 * @param string $change          What the other request does: 'paid' or 'unlinked'.
	 * @param string $expected_status Order status after the event.
	 * @return void
	 */
	public function test_checkout_session_failure_skips_an_order_changed_before_the_lock( string $event_type, string $change, string $expected_status ): void {
		$session_id = 'cs_test_changed_before_lock';
		$order_id   = $this->create_checkout_session_order( $session_id )->get_id();

		$order_helper = new WC_Stripe_Order_Helper();
		WC_Stripe_Order_Helper::set_instance( $order_helper );

		// Taking the lock inserts its row, so the other request's change lands right before that query.
		$changed      = false;
		$change_order = function ( $query ) use ( &$changed, $order_id, $order_helper, $change ) {
			if ( ! $changed && str_starts_with( $query, 'INSERT IGNORE' ) && str_contains( $query, 'wc_stripe_order_payment_lock_' . $order_id ) ) {
				$changed = true;
				$order   = $order_helper->get_uncached_order( wc_get_order( $order_id ) );
				if ( 'paid' === $change ) {
					$order->payment_complete( 'ch_test_changed_before_lock' );
				} else {
					$order_helper->delete_stripe_checkout_session_id( $order );
					$order->save();
				}
			}
			return $query;
		};
		add_filter( 'query', $change_order );
		try {
			( new WC_Stripe_Webhook_Handler() )->process_checkout_session_failure( $this->build_checkout_session_notification( $event_type, $session_id ) );
		} finally {
			remove_filter( 'query', $change_order );
		}

		$this->assertTrue( $changed, 'The order must change before the lock is taken.' );
		$this->assertSame( $expected_status, $order_helper->get_uncached_order( wc_get_order( $order_id ) )->get_status() );
		$this->assertFalse( get_option( 'wc_stripe_order_payment_lock_' . $order_id ), 'The lock must be released.' );
	}

	/**
	 * Provider for cancelled order email expectations on expired checkout sessions.
	 *
	 * @return array
	 */
	public function provide_expired_checkout_session_email_expectations(): array {
		return [
			'no filters, from pending'    => [ OrderStatus::PENDING, false, false, 0 ],
			'no filters, from on-hold'    => [ OrderStatus::ON_HOLD, false, false, 0 ],
			'customer only, from pending' => [ OrderStatus::PENDING, true, false, 1 ],
			'customer only, from on-hold' => [ OrderStatus::ON_HOLD, true, false, 1 ],
			'merchant only, from pending' => [ OrderStatus::PENDING, false, true, 1 ],
			'merchant only, from on-hold' => [ OrderStatus::ON_HOLD, false, true, 1 ],
			'both, from pending'          => [ OrderStatus::PENDING, true, true, 2 ],
			'both, from on-hold'          => [ OrderStatus::ON_HOLD, true, true, 2 ],
		];
	}

	/**
	 * Test which cancelled order emails an expired checkout session sends.
	 *
	 * The on-hold rows matter because WooCommerce fires its own cancelled order emails on that
	 * transition; they prove the suppression prevents duplicates rather than adding to them.
	 *
	 * @dataProvider provide_expired_checkout_session_email_expectations
	 *
	 * @param string $initial_status   Status the order starts in.
	 * @param bool   $send_to_customer Value returned by the customer filter.
	 * @param bool   $send_to_merchant Value returned by the merchant filter.
	 * @param int    $expected_emails  Number of emails expected.
	 * @return void
	 */
	public function test_expired_checkout_session_cancelled_order_emails( string $initial_status, bool $send_to_customer, bool $send_to_merchant, int $expected_emails ): void {
		$session_id = 'cs_test_emails_' . md5( $initial_status . (int) $send_to_customer . (int) $send_to_merchant );
		$this->create_checkout_session_order( $session_id, $initial_status );

		// The customer cancelled order email ships disabled, so opting in via the filter is not
		// enough on its own.
		$emails = WC()->mailer()->get_emails();
		$emails['WC_Email_Customer_Cancelled_Order']->enabled = 'yes';
		$emails['WC_Email_Cancelled_Order']->enabled          = 'yes';

		$customer_filter = $send_to_customer ? '__return_true' : '__return_false';
		$merchant_filter = $send_to_merchant ? '__return_true' : '__return_false';
		add_filter( 'wc_stripe_checkout_session_expired_should_send_cancelled_order_email_to_customer', $customer_filter );
		add_filter( 'wc_stripe_checkout_session_expired_should_send_cancelled_order_email_to_merchant', $merchant_filter );

		reset_phpmailer_instance();

		$this->mock_webhook_handler->process_checkout_session_failure( $this->build_checkout_session_notification( 'checkout.session.expired', $session_id ) );

		$sent = tests_retrieve_phpmailer_instance()->mock_sent;

		remove_filter( 'wc_stripe_checkout_session_expired_should_send_cancelled_order_email_to_customer', $customer_filter );
		remove_filter( 'wc_stripe_checkout_session_expired_should_send_cancelled_order_email_to_merchant', $merchant_filter );

		$this->assertCount( $expected_emails, $sent );

		// The suppression filters must not outlive the webhook.
		$this->assertTrue( (bool) apply_filters( 'woocommerce_email_enabled_customer_cancelled_order', true, null ) );
		$this->assertTrue( (bool) apply_filters( 'woocommerce_email_enabled_cancelled_order', true, null ) );
	}

	/**
	 * Provider for `test_process_webhook_refund_updated`.
	 *
	 * @return array
	 */
	public function provide_test_process_webhook_refund_updated() {
		// WooCommerce renders the price markup differently across supported versions (the bidi
		// class, `translate="no"`, and `dir="auto"` on the currency symbol appear in newer WC), so
		// those attributes are matched optionally to keep the assertion stable across WC L..L-2.
		return [
			'invalid refund status' => [
				'notification status' => 'invalid_status',
				'email triggered'     => false,
				'expected note'       => '',
			],
			'failed refund'         => [
				'notification status' => 'failed',
				'email triggered'     => true,
				'expected note'       => '/Refund failed for <span class="woocommerce-Price-amount amount"><bdi( class="woocommerce-Price-bidi")?><span class="woocommerce-Price-currencySymbol"( translate="no")?( dir="auto")?>&#36;<\/span>10.00<\/bdi><\/span> - Refund ID: refund_123 - Reason: Unknown reason Order status changed from Pending payment to Processing\./',
			],
			'canceled refund'       => [
				'notification status' => 'canceled',
				'email triggered'     => true,
				'expected note'       => '/Refund canceled for <span class="woocommerce-Price-amount amount"><bdi( class="woocommerce-Price-bidi")?><span class="woocommerce-Price-currencySymbol"( translate="no")?( dir="auto")?>&#36;<\/span>10.00<\/bdi><\/span> - Refund ID: refund_123 - Reason: Unknown reason Order status changed from Pending payment to Processing\./',
			],
		];
	}

	/**
	 * Test that `process_checkout_session_metadata` makes the correct API request on success.
	 *
	 * @return void
	 */
	public function test_process_checkout_session_metadata_success(): void {
		$checkout_session_id = 'cs_test_abc123';
		$metadata            = [
			'order_id'   => '100',
			'order_key'  => 'wc_order_abc',
			'signature'  => '100:abc',
			'tax_amount' => 10,
		];

		$request_captured = false;
		$pre_http_filter  = function ( $return_value, $parsed_args, $url ) use ( $checkout_session_id, $metadata, &$request_captured ) {
			$expected_url = WC_Stripe_API::ENDPOINT . 'checkout/sessions/' . $checkout_session_id;
			if ( $url !== $expected_url ) {
				return $return_value;
			}
			$request_captured = true;
			$this->assertEquals( 'POST', $parsed_args['method'] );
			$this->assertEquals( $metadata, $parsed_args['body']['metadata'] );
			return [
				'headers'  => [],
				'body'     => wp_json_encode( [ 'id' => $checkout_session_id ] ),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};

		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );

		$handler = new WC_Stripe_Webhook_Handler();
		$handler->process_checkout_session_metadata( $checkout_session_id, $metadata );

		remove_filter( 'pre_http_request', $pre_http_filter );

		$this->assertTrue( $request_captured, 'Expected the API request to be made.' );
	}

	/**
	 * Test that `process_checkout_session_metadata` throws an exception when the API returns an error response.
	 *
	 * @return void
	 */
	public function test_process_checkout_session_metadata_api_error_response(): void {
		$checkout_session_id = 'cs_test_abc123';
		$metadata            = [
			'order_id'   => '100',
			'order_key'  => 'wc_order_abc',
			'signature'  => '100:abc',
			'tax_amount' => 10,
		];

		$error_message   = 'No such checkout session.';
		$pre_http_filter = function () use ( $error_message ) {
			return [
				'headers'  => [],
				'body'     => wp_json_encode(
					[
						'error' => [
							'message' => $error_message,
						],
					]
				),
				'response' => [
					'code'    => 404,
					'message' => 'Not Found',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};

		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );

		$handler = new WC_Stripe_Webhook_Handler();
		$caught  = null;
		try {
			$handler->process_checkout_session_metadata( $checkout_session_id, $metadata );
		} catch ( Exception $e ) {
			$caught = $e;
		}

		remove_filter( 'pre_http_request', $pre_http_filter );

		$this->assertNotNull( $caught, 'Expected an exception to be thrown.' );
		$this->assertInstanceOf( \WC_Stripe_Exception::class, $caught, 'Expected an instance of WC_Stripe_Exception.' );
		$this->assertSame( $error_message, $caught->getMessage() );
	}

	/**
	 * Test that `process_payment_intent_metadata` updates the intent with the order description and metadata.
	 *
	 * @return void
	 */
	public function test_process_payment_intent_metadata_success(): void {
		$payment_intent_id = 'pi_test_abc123';

		$request = [
			'description' => 'Test Blog - Order 100',
			'metadata'    => [
				'order_id'   => '100',
				'order_key'  => 'wc_order_test123',
				'signature'  => '100:abc123hash',
				'tax_amount' => 250,
			],
		];

		$request_captured = false;
		$pre_http_filter  = function ( $return_value, $parsed_args, $url ) use ( $payment_intent_id, $request, &$request_captured ) {
			$expected_url = WC_Stripe_API::ENDPOINT . 'payment_intents/' . $payment_intent_id;
			if ( $url !== $expected_url ) {
				return $return_value;
			}
			$request_captured = true;
			$this->assertEquals( 'POST', $parsed_args['method'] );
			$this->assertIsArray( $parsed_args['body'] );
			$this->assertArrayHasKey( 'description', $parsed_args['body'] );
			$this->assertArrayHasKey( 'metadata', $parsed_args['body'] );
			$this->assertEquals( $request['description'], $parsed_args['body']['description'] );
			$this->assertEquals( $request['metadata'], $parsed_args['body']['metadata'] );
			return [
				'headers'  => [],
				'body'     => wp_json_encode( [ 'id' => $payment_intent_id ] ),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};

		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );

		$handler = new WC_Stripe_Webhook_Handler();
		$handler->process_payment_intent_metadata( $payment_intent_id, $request );

		remove_filter( 'pre_http_request', $pre_http_filter );

		$this->assertTrue( $request_captured, 'Expected the API request to be made.' );
	}

	/**
	 * Test that `process_payment_intent_metadata` throws an exception when the API returns an error response.
	 *
	 * @return void
	 */
	public function test_process_payment_intent_metadata_api_error_response(): void {
		$error_message   = 'No such payment intent.';
		$pre_http_filter = function () use ( $error_message ) {
			return [
				'headers'  => [],
				'body'     => wp_json_encode(
					[
						'error' => [
							'message' => $error_message,
						],
					]
				),
				'response' => [
					'code'    => 404,
					'message' => 'Not Found',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};

		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );

		$handler = new WC_Stripe_Webhook_Handler();
		$caught  = null;
		try {
			$handler->process_payment_intent_metadata( 'pi_test_abc123', [ 'metadata' => [ 'order_id' => '100' ] ] );
		} catch ( Exception $e ) {
			$caught = $e;
		}

		remove_filter( 'pre_http_request', $pre_http_filter );

		$this->assertNotNull( $caught, 'Expected an exception to be thrown.' );
		$this->assertInstanceOf( \WC_Stripe_Exception::class, $caught, 'Expected an instance of WC_Stripe_Exception.' );
		$this->assertSame( $error_message, $caught->getMessage() );
	}

	/**
	 * Test that `process_checkout_session` schedules the payment intent metadata job with the correct arguments.
	 *
	 * @return void
	 */
	public function test_process_checkout_session_schedules_payment_intent_metadata_job(): void {
		$checkout_session_id = 'cs_test_schedule123';

		// Create an order and associate it with the checkout session.
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		// Defensively clear any leftover session-specific cache entries.
		// handle_checkout_session_success() returns early without calling schedule_job()
		// when the per-session lock is present, which caused this test to intermittently
		// fail in CI under paratest/randomized ordering.
		WC_Stripe_Database_Cache::delete( 'checkout_session_lock_' . $checkout_session_id );
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		// Build the mock notification.
		$notification = (object) [
			'type' => 'checkout.session.completed',
			'data' => (object) [
				'object' => (object) [
					'id'             => $checkout_session_id,
					'payment_intent' => 'pi_test_abc',
					'amount_total'   => WC_Stripe_Helper::get_stripe_amount( (float) $order->get_total(), $order->get_currency() ),
					'currency'       => strtolower( $order->get_currency() ),
				],
			],
		];

		// Capture a fixed baseline before scheduling so the timestamp assertion can't race a 1-second rollover.
		$test_start_time = time();

		// The session flow now builds metadata via get_metadata_from_order(), which runs the
		// wc_stripe_intent_metadata filter. Register a sentinel to prove the filter is applied here too.
		$filter = function ( $metadata ) {
			$metadata['sentinel'] = 'applied';
			return $metadata;
		};
		add_filter( 'wc_stripe_intent_metadata', $filter );

		// Mock the action scheduler service.
		$mock_scheduler = $this->createMock( WC_Stripe_Action_Scheduler_Service::class );
		$scheduled_args = null;
		$mock_scheduler->expects( $this->once() )
			->method( 'schedule_job' )
			->with(
				$this->callback(
					function ( $timestamp ) use ( $test_start_time ) {
						$this->assertIsInt( $timestamp, 'Expected timestamp to be an integer.' );

						// The timestamp is captured between the test's start and now, so bound it on both sides
						// to assert it lands exactly 2 minutes out rather than some arbitrary point after.
						$current_time = time();
						$this->assertGreaterThanOrEqual( $test_start_time + 2 * MINUTE_IN_SECONDS, $timestamp, 'Expected timestamp to be at least 2 minutes in the future.' );
						$this->assertLessThanOrEqual( $current_time + 2 * MINUTE_IN_SECONDS, $timestamp, 'Expected timestamp to be at most 2 minutes in the future.' );

						return true;
					}
				),
				'wc_stripe_process_payment_intent_metadata',
				$this->callback(
					function ( $args ) use ( &$scheduled_args ) {
						$scheduled_args = $args;
						return isset( $args['payment_intent_id'] ) && isset( $args['request'] ) && is_array( $args['request'] );
					}
				)
			);

		// Rebuild mock webhook handler with necessary methods mocked.
		$this->mock_webhook_handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_intent_from_order', 'get_latest_charge_from_intent', 'process_response' ] )
			->getMock();

		// Include 'payment_method' to avoid undefined-property notice (phpunit converts notices/warnings to exceptions).
		$this->mock_webhook_handler->method( 'get_intent_from_order' )
			->willReturn( (object) array_merge( self::MOCK_PAYMENT_INTENT, [ 'payment_method' => null ] ) );

		$this->mock_webhook_handler->method( 'get_latest_charge_from_intent' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT['charges']['data'][0] );

		$this->mock_webhook_handler->method( 'process_response' );

		// Inject the mock action scheduler service.
		$prop = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'action_scheduler_service' );
		$prop->setAccessible( true );
		$prop->setValue( $this->mock_webhook_handler, $mock_scheduler );

		$this->mock_webhook_handler->process_checkout_session_success( $notification );

		// Verify the job is scheduled with the intent and the full payload snapshot.
		$this->assertNotNull( $scheduled_args );
		$this->assertEquals( 'pi_test_abc', $scheduled_args['payment_intent_id'] );
		$this->assertEquals( sprintf( '%1$s - Order %2$s', wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $order->get_order_number() ), $scheduled_args['request']['description'] );
		$this->assertEquals( $order->get_order_number(), $scheduled_args['request']['metadata']['order_id'] );
		$this->assertEquals( $order->get_order_key(), $scheduled_args['request']['metadata']['order_key'] );
		$this->assertNotEmpty( $scheduled_args['request']['metadata']['signature'] );
		$this->assertIsInt( $scheduled_args['request']['metadata']['tax_amount'] );

		// Adaptive Pricing transactions must carry the same order/customer identifiers as the standard flow.
		$this->assertEquals(
			trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() ),
			$scheduled_args['request']['metadata']['customer_name']
		);
		$this->assertEquals( $order->get_billing_email(), $scheduled_args['request']['metadata']['customer_email'] );
		$this->assertEquals( esc_url( get_site_url() ), $scheduled_args['request']['metadata']['site_url'] );
		$this->assertEquals( 'single', $scheduled_args['request']['metadata']['payment_type'] );

		// The wc_stripe_intent_metadata filter must run for session (Adaptive Pricing) transactions too.
		$this->assertEquals( 'applied', $scheduled_args['request']['metadata']['sentinel'] );

		remove_filter( 'wc_stripe_intent_metadata', $filter );
	}

	/**
	 * A signed checkout.session.completed must not mark an order paid when the Session's settlement
	 * amount/currency no longer matches the order total, while legitimate payments (including
	 * Adaptive Pricing local-currency purchases, where only presentment_details differ) still settle.
	 *
	 * @dataProvider provide_settlement_verification_cases
	 */
	public function test_handle_checkout_session_success_verifies_settlement_amount_and_currency(
		string $order_total,
		string $order_currency,
		$session_amount_total,
		?string $session_currency,
		?array $presentment_details,
		bool $expect_settled,
		string $initial_status = OrderStatus::PENDING,
		?array $currency_conversion = null
	): void {
		$checkout_session_id = 'cs_test_settle_' . md5( $order_total . $order_currency . (string) $session_amount_total . (string) $session_currency . $initial_status . wp_json_encode( $currency_conversion ) );

		$order = WC_Helper_Order::create_order();
		$order->set_currency( $order_currency );
		$order->set_total( $order_total );
		$order->set_status( $initial_status );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		// Clear per-session cache so handle_checkout_session_success() does not short-circuit on a
		// stale lock (flaky under paratest/randomized ordering).
		WC_Stripe_Database_Cache::delete( 'checkout_session_lock_' . $checkout_session_id );
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$effective_session_amount   = $session_amount_total;
		$effective_session_currency = $session_currency;

		$session_object = [
			'id'             => $checkout_session_id,
			'payment_intent' => 'pi_test_settle',
		];
		if ( null !== $session_amount_total ) {
			$session_object['amount_total'] = $session_amount_total;
		}
		if ( null !== $session_currency ) {
			$session_object['currency'] = $session_currency;
		}
		if ( null !== $presentment_details ) {
			$session_object['presentment_details'] = (object) $presentment_details;
		}
		if ( null !== $currency_conversion ) {
			$session_object['currency_conversion'] = (object) $currency_conversion;
			if ( array_key_exists( 'amount_total', $currency_conversion ) ) {
				$effective_session_amount = $currency_conversion['amount_total'];
			}
			if ( array_key_exists( 'source_currency', $currency_conversion ) ) {
				$effective_session_currency = $currency_conversion['source_currency'];
			}
		}

		$notification = (object) [
			'type' => 'checkout.session.completed',
			'data' => (object) [ 'object' => (object) $session_object ],
		];

		$this->mock_webhook_handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_intent_from_order', 'get_latest_charge_from_intent', 'process_response' ] )
			->getMock();

		// Include 'payment_method' to avoid an undefined-property notice (phpunit converts notices to exceptions).
		$this->mock_webhook_handler->method( 'get_intent_from_order' )
			->willReturn( (object) array_merge( self::MOCK_PAYMENT_INTENT, [ 'payment_method' => null ] ) );
		$this->mock_webhook_handler->method( 'get_latest_charge_from_intent' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT['charges']['data'][0] );

		// process_response is the call that runs payment_complete(). It must fire only when the
		// settlement figures match; a mismatch has to return before reaching it.
		$this->mock_webhook_handler->expects( $expect_settled ? $this->once() : $this->never() )
			->method( 'process_response' );

		// Keep the post-settlement metadata job off the real Action Scheduler in the settle case.
		$mock_scheduler = $this->createMock( WC_Stripe_Action_Scheduler_Service::class );
		$prop           = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'action_scheduler_service' );
		$prop->setAccessible( true );
		$prop->setValue( $this->mock_webhook_handler, $mock_scheduler );

		$received_order  = null;
		$received_count  = 0;
		$received_action = static function ( $webhook_type, $event, $order ) use ( &$received_order, &$received_count ) {
			++$received_count;
			$received_order = $order;
		};
		add_action( 'wc_stripe_webhook_received', $received_action, 10, 3 );
		try {
			$this->mock_webhook_handler->process_webhook( wp_json_encode( $notification ) );
		} finally {
			remove_action( 'wc_stripe_webhook_received', $received_action, 10 );
		}

		$this->assertSame( 1, $received_count, 'The received action should fire once for the processed event.' );
		$this->assertSame(
			$expect_settled ? $order->get_id() : null,
			$received_order instanceof WC_Order ? $received_order->get_id() : null,
			'A mismatched session must not expose a settled order to webhook callbacks.'
		);

		$notes          = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$mismatch_notes = array_filter(
			$notes,
			static function ( $note ) {
				return str_contains( $note->content, 'does not match the order total' );
			}
		);

		if ( $expect_settled ) {
			$this->assertEmpty( $mismatch_notes, 'A matching settlement must not add the mismatch note.' );
		} else {
			$this->assertNotEmpty( $mismatch_notes, 'A mismatched settlement must add a note explaining why the order was not marked paid.' );
			// On hold rather than pending: wc_cancel_unpaid_orders() would otherwise cancel the order
			// and restore its stock even though Stripe captured the payment.
			$this->assertTrue(
				wc_get_order( $order->get_id() )->has_status( OrderStatus::ON_HOLD ),
				'A mismatched settlement must leave the order on hold so it is not auto-cancelled as unpaid.'
			);

			// Settlement stops before the intent and charge are recorded on the order, so the note is
			// the only place an admin can pick up the identifiers needed to reconcile in Stripe.
			$mismatch_note = current( $mismatch_notes )->content;
			$this->assertStringContainsString( $checkout_session_id, $mismatch_note, 'The note must name the Checkout Session to reconcile against.' );
			$this->assertStringContainsString( 'pi_test_settle', $mismatch_note, 'The note must name the PaymentIntent to reconcile against.' );
			$this->assertStringContainsString(
				'href="https://dashboard.stripe.com/test/payments/pi_test_settle"',
				$mismatch_note,
				'The PaymentIntent must link to the Stripe dashboard.'
			);
			$this->assertStringContainsString( ' target="_blank"', $mismatch_note, 'The dashboard link must open in a new tab.' );
			$this->assertStringContainsString( ' rel="noopener noreferrer"', $mismatch_note, 'The dashboard link must specify that no opener or referrer details should be included.' );

			if ( null === $effective_session_amount ) {
				$this->assertStringContainsString( 'the Checkout Session settlement amount (unknown)', $mismatch_note, 'The note must mention that the Session amount is unknown.' );
			} elseif ( ! $effective_session_currency ) {
				$this->assertStringContainsString( sprintf( 'the Checkout Session settlement amount (unknown currency; Stripe amount: %1$d)', $effective_session_amount ), $mismatch_note, 'The note must mention that the Session currency is unknown and include the Stripe amount.' );
			} else {
				$this->assertStringContainsString( 'the Checkout Session settlement amount (' . strtoupper( $effective_session_currency ) . ' ' . WC_Stripe_Helper::get_woocommerce_amount_from_stripe_amount( $effective_session_amount, $effective_session_currency ) . ')', $mismatch_note, 'The note must mention the Session amount and currency.' );
			}
		}
	}

	/**
	 * Data provider for test_handle_checkout_session_success_verifies_settlement_amount_and_currency.
	 *
	 * @return array
	 */
	public function provide_settlement_verification_cases(): array {
		return [
			// Session amount and currency match the order — settle normally.
			'amount and currency match'    => [ '50.00', 'USD', 5000, 'usd', null, true ],
			// The Session amount is higher than the order total.
			'session amount higher'        => [ '50.00', 'USD', 6000, 'usd', null, false ],
			// The Session amount is lower than the order total.
			'session amount lower'         => [ '50.00', 'USD', 100, 'usd', null, false ],
			// Same settlement amount but the wrong currency must not settle.
			'currency mismatch'            => [ '50.00', 'USD', 5000, 'eur', null, false ],
			// Valid Adaptive Pricing: amount_total stays in the store currency; only presentment differs.
			'adaptive pricing presentment' => [
				'20.00',
				'USD',
				2000,
				'usd',
				[
					'presentment_currency' => 'eur',
					'presentment_amount'   => 1500,
				],
				true,
			],
			// An unverifiable Session (no amount_total) must not settle.
			'missing session amount_total' => [ '50.00', 'USD', null, 'usd', null, false ],
			// An unverifiable Session (no currency) must not settle.
			'missing session currency'     => [ '50.00', 'USD', 5000, '', null, false ],
			// An order already on hold (async payment flow) still has to record why it was refused;
			// update_status() alone would drop the note because the status does not change.
			'mismatch on an on-hold order' => [ '50.00', 'USD', 100, 'usd', null, false, OrderStatus::ON_HOLD ],
			// Legacy (pre-2025-03-31.basil) Adaptive Pricing shape: the buyer's currency is at the top
			// level and the store's total sits in currency_conversion, which must still settle.
			'legacy adaptive pricing'      => [
				'50.00',
				'USD',
				4300,
				'eur',
				null,
				true,
				OrderStatus::PENDING,
				[
					'source_currency' => 'usd',
					'amount_total'    => 5000,
				],
			],
			// The legacy shape must not settle a Session that collected more than the order.
			'legacy amount higher'         => [
				'50.00',
				'USD',
				6450,
				'eur',
				null,
				false,
				OrderStatus::PENDING,
				[
					'source_currency' => 'usd',
					'amount_total'    => 7500,
				],
			],
			// The legacy shape must not settle a Session that collected less than the order.
			'legacy amount lower'          => [
				'50.00',
				'USD',
				86,
				'eur',
				null,
				false,
				OrderStatus::PENDING,
				[
					'source_currency' => 'usd',
					'amount_total'    => 100,
				],
			],
			'legacy no amount_total'       => [
				'50.00',
				'USD',
				4300,
				'eur',
				null,
				false,
				OrderStatus::PENDING,
				[
					'source_currency' => 'usd',
					'amount_total'    => null,
				],
			],
			'legacy no currency'           => [
				'50.00',
				'USD',
				4300,
				'eur',
				null,
				false,
				OrderStatus::PENDING,
				[
					'source_currency' => '',
					'amount_total'    => 5000,
				],
			],
		];
	}

	/**
	 * The session's Stripe customer must be linked to the order and to the order's WP user,
	 * without overwriting an ID the user already has.
	 *
	 * @param bool    $order_has_user            Whether the order belongs to a WP user.
	 * @param ?string $existing_user_customer_id A Stripe customer ID already stored on that user, if any.
	 * @param ?string $expected_user_customer_id The user's Stripe customer ID after processing.
	 * @param bool    $user_lock_held            Whether another request holds the user attachment lock.
	 * @dataProvider provide_test_checkout_session_customer_attachment
	 */
	public function test_process_checkout_session_attaches_session_customer( bool $order_has_user, ?string $existing_user_customer_id, ?string $expected_user_customer_id, bool $user_lock_held = false ): void {
		$checkout_session_id = 'cs_test_customer123';
		$session_customer_id = 'cus_session_123';

		$user_id = 0;
		if ( $order_has_user ) {
			$user_id = self::factory()->user->create();
			if ( null !== $existing_user_customer_id ) {
				update_user_option( $user_id, '_stripe_customer_id', $existing_user_customer_id, false );
			}
			if ( $user_lock_held ) {
				add_option( 'wc_stripe_user_customer_lock_' . $user_id, time() . ':other-request', '', false );
			}
		}

		$order = WC_Helper_Order::create_order( $user_id );
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		WC_Stripe_Database_Cache::delete( 'checkout_session_lock_' . $checkout_session_id );
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$notification = (object) [
			'type' => 'checkout.session.completed',
			'data' => (object) [
				'object' => (object) [
					'id'             => $checkout_session_id,
					'payment_intent' => 'pi_test_abc',
					'customer'       => $session_customer_id,
					'amount_total'   => WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() ),
					'currency'       => strtolower( $order->get_currency() ),
				],
			],
		];

		$this->mock_webhook_handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_intent_from_order', 'get_latest_charge_from_intent', 'process_response' ] )
			->getMock();
		$this->mock_webhook_handler->method( 'get_intent_from_order' )
			->willReturn( (object) array_merge( self::MOCK_PAYMENT_INTENT, [ 'payment_method' => null ] ) );
		$this->mock_webhook_handler->method( 'get_latest_charge_from_intent' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT['charges']['data'][0] );

		$prop = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'action_scheduler_service' );
		$prop->setAccessible( true );
		$prop->setValue( $this->mock_webhook_handler, $this->createMock( WC_Stripe_Action_Scheduler_Service::class ) );

		$this->mock_webhook_handler->process_checkout_session_success( $notification );

		$this->assertSame(
			$session_customer_id,
			WC_Stripe_Order_Helper::get_instance()->get_stripe_customer_id( wc_get_order( $order->get_id() ) )
		);

		if ( $order_has_user ) {
			delete_option( 'wc_stripe_user_customer_lock_' . $user_id );
			$this->assertSame( $expected_user_customer_id, ( new WC_Stripe_Customer( $user_id ) )->get_id() );
		}
	}

	/**
	 * Data provider for `test_process_checkout_session_attaches_session_customer`.
	 *
	 * @return array
	 */
	public function provide_test_checkout_session_customer_attachment(): array {
		return [
			'guest order'                           => [
				'order_has_user'            => false,
				'existing_user_customer_id' => null,
				'expected_user_customer_id' => null,
			],
			'user without a Stripe customer'        => [
				'order_has_user'            => true,
				'existing_user_customer_id' => null,
				'expected_user_customer_id' => 'cus_session_123',
			],
			'user with an existing Stripe customer' => [
				'order_has_user'            => true,
				'existing_user_customer_id' => 'cus_existing_456',
				'expected_user_customer_id' => 'cus_existing_456',
			],
			'user attachment lock held elsewhere'   => [
				'order_has_user'            => true,
				'existing_user_customer_id' => null,
				'expected_user_customer_id' => '',
				'user_lock_held'            => true,
			],
		];
	}

	/**
	 * A malformed session customer must be ignored, not abort settlement.
	 *
	 * @param mixed $session_customer The `customer` value on the checkout session.
	 * @dataProvider provide_test_malformed_session_customer
	 */
	public function test_process_checkout_session_ignores_malformed_session_customer( $session_customer ): void {
		$checkout_session_id = 'cs_test_malformed_customer_' . md5( wp_json_encode( $session_customer ) );

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		WC_Stripe_Database_Cache::delete( 'checkout_session_lock_' . $checkout_session_id );
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$notification = (object) [
			'type' => 'checkout.session.completed',
			'data' => (object) [
				'object' => (object) [
					'id'             => $checkout_session_id,
					'payment_intent' => 'pi_test_abc',
					'customer'       => $session_customer,
					'amount_total'   => WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() ),
					'currency'       => strtolower( $order->get_currency() ),
				],
			],
		];

		$this->mock_webhook_handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_intent_from_order', 'get_latest_charge_from_intent', 'process_response' ] )
			->getMock();
		$this->mock_webhook_handler->method( 'get_intent_from_order' )
			->willReturn( (object) array_merge( self::MOCK_PAYMENT_INTENT, [ 'payment_method' => null ] ) );
		$this->mock_webhook_handler->method( 'get_latest_charge_from_intent' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT['charges']['data'][0] );
		$this->mock_webhook_handler->expects( $this->once() )->method( 'process_response' );

		$prop = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'action_scheduler_service' );
		$prop->setAccessible( true );
		$prop->setValue( $this->mock_webhook_handler, $this->createMock( WC_Stripe_Action_Scheduler_Service::class ) );

		$this->mock_webhook_handler->process_checkout_session_success( $notification );

		$this->assertEmpty( WC_Stripe_Order_Helper::get_instance()->get_stripe_customer_id( wc_get_order( $order->get_id() ) ) );
	}

	/**
	 * Data provider for `test_process_checkout_session_ignores_malformed_session_customer`.
	 *
	 * @return array
	 */
	public function provide_test_malformed_session_customer(): array {
		return [
			'object with array id' => [ (object) [ 'id' => [ 'cus_123' ] ] ],
			'object without id'    => [ (object) [ 'object' => 'customer' ] ],
			'array'                => [ [ 'cus_123' ] ],
			'integer'              => [ 123 ],
			'empty string'         => [ '' ],
		];
	}

	/**
	 * A lock abandoned by a crashed request must not block the attachment forever.
	 */
	public function test_attach_customer_to_user_reclaims_an_abandoned_lock(): void {
		$user_id     = self::factory()->user->create();
		$lock_option = 'wc_stripe_user_customer_lock_' . $user_id;
		add_option( $lock_option, ( time() - 2 * MINUTE_IN_SECONDS ) . ':crashed-request', '', false );

		$this->invoke_attach_customer_to_user( $user_id, 'cus_reclaimed' );

		$this->assertSame( 'cus_reclaimed', ( new WC_Stripe_Customer( $user_id ) )->get_id() );
		$this->assertNull( $this->read_user_customer_lock( $lock_option ), 'The reclaimed lock must be released afterwards.' );
	}

	/**
	 * Two requests can read the same expired lock. Only the one whose compare-and-swap lands
	 * may write the customer, and the loser's release must leave the winner's lock in place.
	 */
	public function test_attach_customer_to_user_loses_a_contested_stale_lock_reclaim(): void {
		global $wpdb;

		$user_id     = self::factory()->user->create();
		$lock_option = 'wc_stripe_user_customer_lock_' . $user_id;
		$rival_owner = time() . ':rival-request';
		add_option( $lock_option, ( time() - 2 * MINUTE_IN_SECONDS ) . ':crashed-request', '', false );

		// The rival reclaims the stale lock after this request has read it but before its swap runs.
		$rival_reclaims = static function ( $query ) use ( &$rival_reclaims, $wpdb, $lock_option, $rival_owner ) {
			if ( is_string( $query ) && 0 === stripos( ltrim( $query ), 'UPDATE' ) && false !== strpos( $query, $lock_option ) ) {
				remove_filter( 'query', $rival_reclaims );
				$wpdb->update( $wpdb->options, [ 'option_value' => $rival_owner ], [ 'option_name' => $lock_option ] );
			}
			return $query;
		};
		add_filter( 'query', $rival_reclaims );

		try {
			$this->invoke_attach_customer_to_user( $user_id, 'cus_loser' );
		} finally {
			remove_filter( 'query', $rival_reclaims );
		}

		$this->assertSame( '', ( new WC_Stripe_Customer( $user_id ) )->get_id(), 'The loser of the reclaim must not write the customer.' );
		$this->assertSame( $rival_owner, $this->read_user_customer_lock( $lock_option ), 'The loser must not release the rival\'s lock.' );

		delete_option( $lock_option );
	}

	/**
	 * Invokes the private user attachment routine on a real handler instance.
	 *
	 * @param int    $user_id     The WP user.
	 * @param string $customer_id The Stripe customer ID to attach.
	 */
	private function invoke_attach_customer_to_user( int $user_id, string $customer_id ): void {
		$method = new ReflectionMethod( WC_Stripe_Webhook_Handler::class, 'attach_customer_to_user' );
		$method->setAccessible( true );
		$method->invoke( $this->mock_webhook_handler, $user_id, $customer_id );
	}

	/**
	 * Reads the lock row straight from the database; the options cache may hold a stale seed value.
	 *
	 * @param string $lock_option The lock option name.
	 * @return string|null The stored owner value, or null when no lock row exists.
	 */
	private function read_user_customer_lock( string $lock_option ): ?string {
		global $wpdb;

		$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $lock_option ) );

		return is_string( $value ) ? $value : null;
	}

	/**
	 * Test that `process_checkout_session` does not schedule the metadata job when an exception is thrown during processing.
	 *
	 * @return void
	 */
	public function test_process_checkout_session_does_not_schedule_metadata_job_on_exception(): void {
		$checkout_session_id = 'cs_test_exception123';

		// Create an order and associate it with the checkout session.
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		// Build the mock notification.
		$notification = (object) [
			'type' => 'checkout.session.completed',
			'data' => (object) [
				'object' => (object) [
					'id'             => $checkout_session_id,
					'payment_intent' => 'pi_test_abc',
					'amount_total'   => WC_Stripe_Helper::get_stripe_amount( (float) $order->get_total(), $order->get_currency() ),
					'currency'       => strtolower( $order->get_currency() ),
				],
			],
		];

		// Mock the action scheduler service - it should not be called.
		$mock_scheduler = $this->createMock( WC_Stripe_Action_Scheduler_Service::class );
		$mock_scheduler->expects( $this->never() )->method( 'schedule_job' );

		// Rebuild mock webhook handler where process_response throws an exception.
		$this->mock_webhook_handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_intent_from_order', 'get_latest_charge_from_intent', 'process_response' ] )
			->getMock();

		// Include 'payment_method' to avoid undefined-property notice (phpunit converts notices/warnings to exceptions).
		$this->mock_webhook_handler->method( 'get_intent_from_order' )
			->willReturn( (object) array_merge( self::MOCK_PAYMENT_INTENT, [ 'payment_method' => null ] ) );

		$this->mock_webhook_handler->method( 'get_latest_charge_from_intent' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT['charges']['data'][0] );

		$this->mock_webhook_handler->method( 'process_response' )
			->willThrowException( new Exception( 'Test processing exception' ) );

		// Inject the mock action scheduler service.
		$prop = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'action_scheduler_service' );
		$prop->setAccessible( true );
		$prop->setValue( $this->mock_webhook_handler, $mock_scheduler );

		$this->mock_webhook_handler->process_checkout_session_success( $notification );

		// Needed to avoid flagging the test as `risky`. Actual assertions happen in the mock expectations above.
		$this->assertTrue( true );
	}

	/**
	 * Test that `process_checkout_session_success` sets the payment method title on the order.
	 *
	 * When adaptive pricing is used, payments go through checkout sessions and are finalised via
	 * the `checkout.session.completed` webhook. Without an explicit call to
	 * `set_payment_method_title_for_order()`, the order retains the gateway's default title
	 * ("Stripe") instead of the actual method name (e.g. "Credit / Debit Card" or "iDEAL").
	 *
	 * @dataProvider provider_checkout_session_payment_method_titles
	 *
	 * @param string $payment_method_type Stripe payment method type (e.g. 'card', 'ideal').
	 * @param string $expected_title      Expected WooCommerce payment method title on the order.
	 * @return void
	 */
	public function test_process_checkout_session_success_sets_payment_method_title( string $payment_method_type, string $expected_title ): void {
		$checkout_session_id = 'cs_test_title_' . $payment_method_type;

		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		$notification = (object) [
			'type' => 'checkout.session.completed',
			'data' => (object) [
				'object' => (object) [
					'id'             => $checkout_session_id,
					'payment_intent' => 'pi_test_abc',
					'amount_total'   => WC_Stripe_Helper::get_stripe_amount( (float) $order->get_total(), $order->get_currency() ),
					'currency'       => strtolower( $order->get_currency() ),
				],
			],
		];

		// Build a payment method object that mimics a Stripe expanded payment_method field.
		$payment_method_object = (object) [
			'id'   => 'pm_mock_' . $payment_method_type,
			'type' => $payment_method_type,
		];

		$mock_scheduler = $this->createMock( WC_Stripe_Action_Scheduler_Service::class );
		$mock_scheduler->expects( $this->once() )->method( 'schedule_job' );

		$this->mock_webhook_handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_intent_from_order', 'get_latest_charge_from_intent', 'process_response' ] )
			->getMock();

		$this->mock_webhook_handler->method( 'get_intent_from_order' )
			->willReturn( (object) array_merge( self::MOCK_PAYMENT_INTENT, [ 'payment_method' => $payment_method_object ] ) );

		$this->mock_webhook_handler->method( 'get_latest_charge_from_intent' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT['charges']['data'][0] );

		$this->mock_webhook_handler->method( 'process_response' );

		$prop = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'action_scheduler_service' );
		$prop->setAccessible( true );
		$prop->setValue( $this->mock_webhook_handler, $mock_scheduler );

		$this->mock_webhook_handler->process_checkout_session_success( $notification );

		$updated_order = wc_get_order( $order->get_id() );
		$this->assertEquals( $expected_title, $updated_order->get_payment_method_title() );
	}

	/**
	 * Data provider for `test_process_checkout_session_success_sets_payment_method_title`.
	 *
	 * @return array[]
	 */
	public function provider_checkout_session_payment_method_titles(): array {
		return [
			'card payment'   => [ WC_Stripe_Payment_Methods::CARD, 'Credit / Debit Card' ],
			'klarna payment' => [ WC_Stripe_Payment_Methods::KLARNA, 'Klarna' ],
			'ideal payment'  => [ WC_Stripe_Payment_Methods::IDEAL, 'iDEAL | Wero' ],
		];
	}

	/**
	 * Redirect-based APMs that are saved as SEPA tokens (Bancontact, iDEAL, Sofort) must not fatal in
	 * the Adaptive Pricing / Checkout Sessions webhook when the save-payment-method flag is set.
	 *
	 * Stripe returns the APM PaymentMethod (no `sepa_debit` child). The handler must convert it to the
	 * charge's `generated_sepa_debit` PaymentMethod before saving — and skip saving entirely when Stripe
	 * did not generate a reusable mandate — instead of passing a non-SEPA object to set_fingerprint().
	 *
	 * Regression for STRIPE-1205.
	 *
	 * @dataProvider provider_checkout_session_apm_sepa_save
	 *
	 * @param string  $payment_method_type   Redirect APM type (e.g. 'bancontact', 'ideal', 'sofort').
	 * @param ?string $generated_sepa_debit  The generated SEPA debit PM id on the charge, or null.
	 * @param bool    $expect_token_saved    Whether a SEPA token should be saved for the user.
	 * @return void
	 */
	public function test_process_checkout_session_success_saves_apm_as_sepa_token( string $payment_method_type, ?string $generated_sepa_debit, bool $expect_token_saved ): void {
		$checkout_session_id = 'cs_test_apm_' . $payment_method_type;
		$generated_pm_id     = 'pm_generated_sepa_' . $payment_method_type;

		$user_id = self::factory()->user->create();

		$order = WC_Helper_Order::create_order( $user_id );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order_helper->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order_helper->update_should_save_stripe_payment_method( $order, true );
		$order->save_meta_data();

		$notification = (object) [
			'type' => 'checkout.session.completed',
			'data' => (object) [
				'object' => (object) [
					'id'             => $checkout_session_id,
					'payment_intent' => 'pi_test_' . $payment_method_type,
					'amount_total'   => WC_Stripe_Helper::get_stripe_amount( (float) $order->get_total(), $order->get_currency() ),
					'currency'       => strtolower( $order->get_currency() ),
				],
			],
		];

		// The APM PaymentMethod as Stripe returns it: its own type, no sepa_debit child.
		$payment_method_object = (object) [
			'id'   => 'pm_mock_' . $payment_method_type,
			'type' => $payment_method_type,
		];

		// The charge exposes the reusable mandate (or null) via payment_method_details.<type>.generated_sepa_debit.
		$charge = (object) [
			'id'                     => 'ch_mock_' . $payment_method_type,
			'captured'               => true,
			'status'                 => 'succeeded',
			'payment_method_details' => (object) [
				$payment_method_type => (object) [
					'generated_sepa_debit' => $generated_sepa_debit,
				],
			],
		];

		// Intercept the generated SEPA PaymentMethod retrieval and return a SEPA-shaped object.
		$pre_http_filter = function ( $return_value, $parsed_args, $url ) use ( $generated_pm_id ) {
			if ( WC_Stripe_API::ENDPOINT . 'payment_methods/' . $generated_pm_id !== $url ) {
				return $return_value;
			}
			return [
				'headers'  => [],
				'body'     => wp_json_encode(
					[
						'id'         => $generated_pm_id,
						'type'       => WC_Stripe_Payment_Methods::SEPA_DEBIT,
						'customer'   => 'cus_mock_apm',
						'sepa_debit' => [
							'last4'       => '7061',
							'fingerprint' => 'Fxxxxxxxxxxxxxxx',
						],
					]
				),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};
		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );

		$mock_scheduler = $this->createMock( WC_Stripe_Action_Scheduler_Service::class );
		$mock_scheduler->expects( $this->once() )->method( 'schedule_job' );

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_intent_from_order', 'get_latest_charge_from_intent', 'process_response' ] )
			->getMock();

		$handler->method( 'get_intent_from_order' )
			->willReturn( (object) array_merge( self::MOCK_PAYMENT_INTENT, [ 'payment_method' => $payment_method_object ] ) );
		$handler->method( 'get_latest_charge_from_intent' )->willReturn( $charge );
		$handler->method( 'process_response' );

		$prop = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'action_scheduler_service' );
		$prop->setAccessible( true );
		$prop->setValue( $handler, $mock_scheduler );

		// Must not fatal.
		$handler->process_checkout_session_success( $notification );

		remove_filter( 'pre_http_request', $pre_http_filter );

		// The save flag is always cleared so webhook retries do not loop.
		$this->assertFalse( $order_helper->get_should_save_stripe_payment_method( wc_get_order( $order->get_id() ) ) );

		$tokens = WC_Payment_Tokens::get_customer_tokens( $user_id );
		if ( $expect_token_saved ) {
			$this->assertCount( 1, $tokens );
			$token = array_shift( $tokens );
			$this->assertInstanceOf( WC_Payment_Token_SEPA::class, $token );
			$this->assertSame( $generated_pm_id, $token->get_token() );
			$this->assertSame( '7061', $token->get_last4() );
		} else {
			$this->assertCount( 0, $tokens );
		}
	}

	/**
	 * Data provider for `test_process_checkout_session_success_saves_apm_as_sepa_token`.
	 *
	 * @return array[]
	 */
	public function provider_checkout_session_apm_sepa_save(): array {
		return [
			'bancontact with generated mandate' => [ WC_Stripe_Payment_Methods::BANCONTACT, 'pm_generated_sepa_bancontact', true ],
			'ideal with generated mandate'      => [ WC_Stripe_Payment_Methods::IDEAL, 'pm_generated_sepa_ideal', true ],
			'sofort with generated mandate'     => [ WC_Stripe_Payment_Methods::SOFORT, 'pm_generated_sepa_sofort', true ],
			'bancontact without mandate'        => [ WC_Stripe_Payment_Methods::BANCONTACT, null, false ],
		];
	}

	/**
	 * Test that `checkout.session.async_payment_succeeded` processes on-hold orders.
	 *
	 * @return void
	 */
	public function test_process_async_checkout_session_success_for_on_hold_order(): void {
		$checkout_session_id = 'cs_test_async_success_on_hold';

		// Create an order in on-hold status and associate it with the checkout session.
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::ON_HOLD );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save_meta_data();

		$notification = (object) [
			'type' => 'checkout.session.async_payment_succeeded',
			'data' => (object) [
				'object' => (object) [
					'id'             => $checkout_session_id,
					'payment_intent' => 'pi_test_async_success',
					'amount_total'   => WC_Stripe_Helper::get_stripe_amount( (float) $order->get_total(), $order->get_currency() ),
					'currency'       => strtolower( $order->get_currency() ),
				],
			],
		];

		$mock_scheduler = $this->createMock( WC_Stripe_Action_Scheduler_Service::class );
		$mock_scheduler->expects( $this->once() )
			->method( 'schedule_job' )
			->with(
				$this->isType( 'int' ),
				'wc_stripe_process_payment_intent_metadata',
				$this->callback(
					function ( $args ) {
						return isset( $args['payment_intent_id'] ) && isset( $args['request'] ) && is_array( $args['request'] );
					}
				)
			);

		$this->mock_webhook_handler->method( 'get_intent_from_order' )
			->willReturn( (object) array_merge( self::MOCK_PAYMENT_INTENT, [ 'payment_method' => null ] ) );

		$this->mock_webhook_handler->method( 'get_latest_charge_from_intent' )
			->willReturn( (object) self::MOCK_PAYMENT_INTENT['charges']['data'][0] );

		$prop = new ReflectionProperty( WC_Stripe_Webhook_Handler::class, 'action_scheduler_service' );
		$prop->setAccessible( true );
		$prop->setValue( $this->mock_webhook_handler, $mock_scheduler );

		$this->mock_webhook_handler->process_webhook( wp_json_encode( $notification ) );

		$updated_order = wc_get_order( $order->get_id() );
		$this->assertInstanceOf( WC_Order::class, $updated_order );
		$this->assertTrue( $updated_order->has_status( [ OrderStatus::PROCESSING, OrderStatus::COMPLETED ] ) );
	}

	/**
	 * Guards that events are processed only when their Stripe account matches the connected
	 * account, failing open on a missing or unknown account, in both live and test modes.
	 *
	 * @dataProvider provide_event_belongs_to_connected_account
	 *
	 * @param string      $mode              Plugin mode ('yes' test, 'no' live).
	 * @param string      $field             Event field carrying the account ('account' for Connect, 'context' for agentic).
	 * @param string|null $event_account     The account ID to place on the event, or null to omit it.
	 * @param string      $connected_account The connected account ID.
	 * @param bool        $expected          Whether the event should be allowed through.
	 */
	public function test_event_belongs_to_connected_account( string $mode, string $field, $event_account, string $connected_account, bool $expected ) {
		update_option(
			'woocommerce_stripe_settings',
			array_merge( (array) get_option( 'woocommerce_stripe_settings', [] ), [ 'testmode' => $mode ] )
		);

		$handler = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_connected_account_id' ] )
			->getMock();
		$handler->method( 'get_connected_account_id' )->willReturn( $connected_account );

		$event = (object) [
			'id'   => 'evt_mock_1234',
			'type' => 'payment_intent.succeeded',
		];
		if ( null !== $event_account ) {
			$event->$field = $event_account;
		}

		$method = new ReflectionMethod( WC_Stripe_Webhook_Handler::class, 'event_belongs_to_connected_account' );
		$method->setAccessible( true );

		$this->assertSame( $expected, $method->invoke( $handler, $event ) );
	}

	/**
	 * Provider for `test_event_belongs_to_connected_account`.
	 *
	 * @return array
	 */
	public function provide_event_belongs_to_connected_account() {
		return [
			'Connect: live mode, matching account is processed'    => [ 'no', 'account', 'acct_connected', 'acct_connected', true ],
			'Connect: live mode, mismatched account is skipped'    => [ 'no', 'account', 'acct_other', 'acct_connected', false ],
			'Connect: test mode, matching account is processed'    => [ 'yes', 'account', 'acct_connected', 'acct_connected', true ],
			'Connect: test mode, mismatched account is skipped'    => [ 'yes', 'account', 'acct_other', 'acct_connected', false ],
			'Agentic: matching context account is processed'       => [ 'yes', 'context', 'acct_connected', 'acct_connected', true ],
			'Agentic: mismatched context account is skipped'       => [ 'yes', 'context', 'acct_other', 'acct_connected', false ],
			'event without an account field is processed'          => [ 'no', 'account', null, 'acct_connected', true ],
			'event with an empty account field is processed'       => [ 'yes', 'account', '', 'acct_connected', true ],
			'unknown connected account fails open (live)'          => [ 'no', 'account', 'acct_other', '', true ],
			'unknown connected account fails open (test, agentic)' => [ 'yes', 'context', 'acct_other', '', true ],
		];
	}

	/**
	 * An unsigned request must not update the pending webhook count.
	 *
	 * @param string $mode                   Whether we are in live or test mode.
	 * @param mixed  $pending_webhooks_value Value placed on the forged event's `pending_webhooks` field.
	 * @dataProvider provide_unsigned_pending_webhooks_payloads_with_mode
	 */
	public function test_check_for_webhook_ignores_pending_webhooks_count_from_unsigned_request( string $mode, $pending_webhooks_value ) {
		$this->configure_webhook_secrets( 'test' === $mode ? 'yes' : 'no' );
		WC_Stripe_Webhook_State_Fixtures::delete_all_options();

		$status = $this->dispatch_unsigned_webhook( $this->build_webhook_event_body( [ 'pending_webhooks' => $pending_webhooks_value ] ) );

		$this->assertSame( 400, $status, 'An unsigned webhook should be rejected with a 400.' );
		$pending_webhooks_option_name = 'test' === $mode ? WC_Stripe_Webhook_State::OPTION_TEST_PENDING_WEBHOOKS : WC_Stripe_Webhook_State::OPTION_LIVE_PENDING_WEBHOOKS;
		$this->assertNull(
			WC_Stripe_Option_Inspector::read_option_as_string( $pending_webhooks_option_name ),
			'An unsigned webhook must not create the pending webhooks option.'
		);
		$this->assertSame( 0, WC_Stripe_Webhook_State::get_pending_webhooks_count() );
	}

	/**
	 * An unsigned request must not overwrite a count that a genuine webhook already established.
	 *
	 * @param string $mode                   Whether we are in live or test mode.
	 * @param mixed  $pending_webhooks_value Value placed on the forged event's `pending_webhooks` field.
	 * @dataProvider provide_unsigned_pending_webhooks_payloads_with_mode
	 */
	public function test_check_for_webhook_preserves_existing_pending_webhooks_count_on_unsigned_request( string $mode, $pending_webhooks_value ) {
		$this->configure_webhook_secrets( 'test' === $mode ? 'yes' : 'no' );
		WC_Stripe_Webhook_State_Fixtures::delete_all_options();
		$pending_webhooks_option_name = 'test' === $mode ? WC_Stripe_Webhook_State::OPTION_TEST_PENDING_WEBHOOKS : WC_Stripe_Webhook_State::OPTION_LIVE_PENDING_WEBHOOKS;
		update_option( $pending_webhooks_option_name, 7 );
		$before = WC_Stripe_Option_Inspector::read_option_as_string( $pending_webhooks_option_name );

		$this->dispatch_unsigned_webhook( $this->build_webhook_event_body( [ 'pending_webhooks' => $pending_webhooks_value ] ) );

		$this->assertSame(
			$before,
			WC_Stripe_Option_Inspector::read_option_as_string( $pending_webhooks_option_name ),
			'An unsigned webhook must leave an existing pending webhooks count untouched.'
		);
		$this->assertSame( 7, WC_Stripe_Webhook_State::get_pending_webhooks_count() );
	}

	/**
	 * Data provider covering the payload shapes an attacker controls on an unsigned request.
	 *
	 * @return array
	 */
	public function provide_unsigned_pending_webhooks_payloads_with_mode(): array {
		$payloads = [
			'plain integer'      => 42,
			'stringified digits' => '42',
			'empty array'        => [],
			'list array'         => [ 1, 2, 3 ],
			'nested array'       => [ 'nested' => [ 'deep' => 'value' ] ],
			'object'             => [ 'test' => 'value' ],
			'alphabetic string'  => 'abc',
			'negative integer'   => -1,
			'float'              => 1.5,
			'boolean true'       => true,
			'null'               => null,
		];

		return $this->interpolate_live_and_test_modes( $payloads, 'value' );
	}

	/**
	 * An unsigned request aimed at a store in either mode must not touch either mode's options.
	 *
	 * @param string $mode The mode to test. Either 'live' or 'test'.
	 * @dataProvider provide_live_and_test_modes
	 */
	public function test_check_for_webhook_ignores_pending_webhooks_count_from_unsigned_request_with_empty_options( string $mode ): void {
		$this->configure_webhook_secrets( 'test' === $mode ? 'yes' : 'no' );
		WC_Stripe_Webhook_State_Fixtures::delete_all_options();

		$this->dispatch_unsigned_webhook( $this->build_webhook_event_body( [ 'pending_webhooks' => 99 ] ) );

		$this->assertNull( WC_Stripe_Option_Inspector::read_option_as_string( WC_Stripe_Webhook_State::OPTION_LIVE_PENDING_WEBHOOKS ) );
		$this->assertNull( WC_Stripe_Option_Inspector::read_option_as_string( WC_Stripe_Webhook_State::OPTION_TEST_PENDING_WEBHOOKS ) );
	}

	/**
	 * Data provider that returns both live and test modes.
	 *
	 * @return array
	 */
	public function provide_live_and_test_modes(): array {
		return [
			'live mode' => [ 'live' ],
			'test mode' => [ 'test' ],
		];
	}

	/**
	 * Locks in that a real agentic `v1.delegated_checkout.*` payload is matched against the
	 * connected account via its top-level `context` field, processing on a match and skipping
	 * on a mismatch. Uses the committed sample event so reviewers can replay the same body.
	 */
	public function test_event_belongs_to_connected_account_reads_context_from_real_agentic_event() {
		$event         = json_decode( file_get_contents( __DIR__ . '/dummy-data/agentic_customize_checkout_event.json' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- This fixture is read from the local test tree, not a remote URL.
		$event_account = 'acct_sample_connected'; // The `context` value in the fixture.
		$reflection    = new ReflectionMethod( WC_Stripe_Webhook_Handler::class, 'event_belongs_to_connected_account' );
		$reflection->setAccessible( true );

		$this->assertSame( $event_account, $event->context, 'Fixture is expected to carry the account in `context`.' );

		$matching = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_connected_account_id' ] )
			->getMock();
		$matching->method( 'get_connected_account_id' )->willReturn( $event_account );
		$this->assertTrue( $reflection->invoke( $matching, $event ) );

		$mismatched = $this->getMockBuilder( WC_Stripe_Webhook_Handler::class )
			->onlyMethods( [ 'get_connected_account_id' ] )
			->getMock();
		$mismatched->method( 'get_connected_account_id' )->willReturn( 'acct_someone_else' );
		$this->assertFalse( $reflection->invoke( $mismatched, $event ) );
	}

	/**
	 * A correctly signed webhook correctly updates the pending webhook count and success timestamp, and the
	 * stored value is a plain integer regardless of whether Stripe sent it as one.
	 *
	 * @param string $mode The mode to test. Either 'live' or 'test'.
	 * @param int|string $pending_webhooks Value sent on the signed event.
	 * @param int        $expected         Expected value after processing.
	 * @dataProvider provide_signed_integer_pending_webhooks_with_mode
	 */
	public function test_check_for_webhook_stores_integer_pending_webhooks_count_from_signed_request( string $mode, $pending_webhooks, int $expected ): void {
		$this->configure_webhook_secrets( 'test' === $mode ? 'yes' : 'no' );
		WC_Stripe_Webhook_State_Fixtures::delete_all_options();

		$created = time();
		$status  = $this->dispatch_signed_webhook(
			$this->build_webhook_event_body(
				[
					'pending_webhooks' => $pending_webhooks,
					'created'          => $created,
				]
			)
		);

		$this->assertSame( 200, $status, 'A correctly signed webhook should be acknowledged with a 200.' );
		$this->assertSame( $expected, WC_Stripe_Webhook_State::get_pending_webhooks_count() );
		$pending_webhooks_option_name = 'test' === $mode ? WC_Stripe_Webhook_State::OPTION_TEST_PENDING_WEBHOOKS : WC_Stripe_Webhook_State::OPTION_LIVE_PENDING_WEBHOOKS;
		$this->assertSame(
			(string) $expected,
			WC_Stripe_Option_Inspector::read_option_as_string( $pending_webhooks_option_name ),
			'The stored value should be a plain integer, not the raw payload value.'
		);
		$this->assertSame( $created, WC_Stripe_Webhook_State::get_last_webhook_success_at() );
	}

	/**
	 * Data provider for {@see test_check_for_webhook_stores_integer_pending_webhooks_count_from_signed_request()}.
	 *
	 * @return array
	 */
	public function provide_signed_integer_pending_webhooks_with_mode(): array {
		$basic_test_cases = [
			'integer'             => [ 5, 5 ],
			'zero'                => [ 0, 0 ],
			'stringified integer' => [ '5', 5 ],
			'stringified zero'    => [ '0', 0 ],
			'large integer'       => [ 1234567890, 1234567890 ],
			'stringified large'   => [ '1234567890', 1234567890 ],
		];

		return $this->interpolate_live_and_test_modes( $basic_test_cases, 'array' );
	}

	/**
	 * A correctly signed webhook should ignore non-integer pending webhook counts.
	 *
	 * @param string $mode                   Whether we are in live or test mode.
	 * @param mixed  $pending_webhooks_value Value sent on the signed event.
	 * @dataProvider provide_signed_non_integer_pending_webhooks_with_mode
	 */
	public function test_check_for_webhook_ignores_non_integer_pending_webhooks_count_from_signed_request( string $mode, $pending_webhooks_value ): void {
		$this->configure_webhook_secrets( 'test' === $mode ? 'yes' : 'no' );
		WC_Stripe_Webhook_State_Fixtures::delete_all_options();
		$pending_webhooks_option_name = 'test' === $mode ? WC_Stripe_Webhook_State::OPTION_TEST_PENDING_WEBHOOKS : WC_Stripe_Webhook_State::OPTION_LIVE_PENDING_WEBHOOKS;

		$status = $this->dispatch_signed_webhook( $this->build_webhook_event_body( [ 'pending_webhooks' => $pending_webhooks_value ] ) );

		$this->assertSame( 200, $status );
		$this->assertNull(
			WC_Stripe_Option_Inspector::read_option_as_string( $pending_webhooks_option_name ),
			'A non-integer pending webhook count must not be written at all.'
		);
		$this->assertSame( 0, WC_Stripe_Webhook_State::get_pending_webhooks_count() );
	}

	/**
	 * Data provider for {@see test_check_for_webhook_ignores_non_integer_pending_webhooks_count_from_signed_request()}.
	 *
	 * @return array
	 */
	public function provide_signed_non_integer_pending_webhooks_with_mode(): array {
		$basic_test_cases = [
			'empty array'       => [],
			'list array'        => [ 1, 2, 3 ],
			'nested array'      => [ 'nested' => [ 'deep' => 'value' ] ],
			'object'            => [ 'test' => 'value' ],
			'alphabetic string' => 'abc',
			'negative integer'  => -1,
			'float'             => 1.5,
		];

		return $this->interpolate_live_and_test_modes( $basic_test_cases, 'value' );
	}

	/**
	 * A request that fails signature validation must not update the webhook state options.
	 * The failure timestamp and the error reason should be updated to track error states.
	 *
	 * @param string $failure_mode How the request should fail validation.
	 * @dataProvider provide_webhook_signature_failure_modes
	 */
	public function test_check_for_webhook_leaves_webhook_state_options_as_is_on_failed_signature( string $failure_mode ): void {
		$this->configure_webhook_secrets();
		WC_Stripe_Webhook_State_Fixtures::delete_all_options();
		$this->seed_webhook_state_options();

		$exempt = [
			WC_Stripe_Webhook_State::OPTION_LIVE_LAST_FAILURE_AT,
			WC_Stripe_Webhook_State::OPTION_LIVE_LAST_ERROR,
		];

		$start_time = time();
		$before     = $this->snapshot_webhook_state_options();
		$body       = $this->build_webhook_event_body( [ 'pending_webhooks' => [ 'test' => 'value' ] ] );

		$status   = $this->dispatch_webhook(
			'empty_body' === $failure_mode ? '' : $body,
			$this->build_failing_webhook_headers( $failure_mode, $body )
		);
		$end_time = time();

		$this->assertSame( 400, $status, 'A request that fails validation should be rejected with a 400.' );

		$after = $this->snapshot_webhook_state_options();

		foreach ( WC_Stripe_Webhook_State_Fixtures::get_all_option_names() as $option_name ) {
			if ( in_array( $option_name, $exempt, true ) ) {
				continue;
			}

			$this->assertSame(
				$before[ $option_name ],
				$after[ $option_name ],
				sprintf( 'Option %s changed while handling a request with a failed signature.', $option_name )
			);
		}

		$this->assertNotNull( $after[ WC_Stripe_Webhook_State::OPTION_LIVE_LAST_FAILURE_AT ] );
		$this->assertMatchesRegularExpression(
			'/^\d+$/',
			(string) $after[ WC_Stripe_Webhook_State::OPTION_LIVE_LAST_FAILURE_AT ],
			'The failure timestamp must be a plain integer generated by the plugin.'
		);
		$last_failure_time_as_int = (int) $after[ WC_Stripe_Webhook_State::OPTION_LIVE_LAST_FAILURE_AT ];
		$this->assertGreaterThanOrEqual( $start_time, $last_failure_time_as_int );
		$this->assertLessThanOrEqual( $end_time, $last_failure_time_as_int );

		$expected_webhook_error_code = null;
		switch ( $failure_mode ) {
			case 'missing_signature':
				$expected_webhook_error_code = WC_Stripe_Webhook_State::VALIDATION_FAILED_SIGNATURE_INVALID;
				break;
			case 'malformed_signature':
				$expected_webhook_error_code = WC_Stripe_Webhook_State::VALIDATION_FAILED_SIGNATURE_INVALID;
				break;
			case 'wrong_secret':
				$expected_webhook_error_code = WC_Stripe_Webhook_State::VALIDATION_FAILED_SIGNATURE_MISMATCH;
				break;
			case 'stale_timestamp':
				$expected_webhook_error_code = WC_Stripe_Webhook_State::VALIDATION_FAILED_TIMESTAMP_MISMATCH;
				break;
			case 'empty_headers':
				$expected_webhook_error_code = WC_Stripe_Webhook_State::VALIDATION_FAILED_EMPTY_HEADERS;
				break;
			case 'empty_body':
				$expected_webhook_error_code = WC_Stripe_Webhook_State::VALIDATION_FAILED_EMPTY_BODY;
				break;
			default:
				$this->fail( 'Unknown failure mode: ' . $failure_mode );
				break;
		}

		$this->assertSame(
			$expected_webhook_error_code,
			$after[ WC_Stripe_Webhook_State::OPTION_LIVE_LAST_ERROR ],
			'The error reason must be the expected validation constant.'
		);

		foreach ( WC_Stripe_Webhook_State_Fixtures::get_all_option_names() as $option_name ) {
			$this->assertIsScalar(
				get_option( $option_name, '' ),
				sprintf( 'Option %s holds a non-scalar value after a rejected request.', $option_name )
			);
		}
	}

	/**
	 * Data provider for {@see test_check_for_webhook_leaves_webhook_state_options_as_is_on_failed_signature()}.
	 *
	 * @return array
	 */
	public function provide_webhook_signature_failure_modes(): array {
		return [
			'missing signature header'      => [ 'missing_signature' ],
			'malformed signature header'    => [ 'malformed_signature' ],
			'signature from wrong secret'   => [ 'wrong_secret' ],
			'signature outside time window' => [ 'stale_timestamp' ],
			'empty headers'                 => [ 'empty_headers' ],
			'empty body'                    => [ 'empty_body' ],
		];
	}

	/**
	 * Inactive-mode deliveries share the endpoint URL but cannot validate against the active secret.
	 *
	 * @param string $mode            Store mode.
	 * @param mixed  $livemode        Event mode flag.
	 * @param int    $expected_status Expected HTTP response.
	 * @dataProvider provide_failed_webhook_modes
	 */
	public function test_check_for_webhook_acknowledges_only_explicit_inactive_mode_on_validation_failure( string $mode, $livemode, int $expected_status ): void {
		$this->configure_webhook_secrets( 'test' === $mode ? 'yes' : 'no' );
		WC_Stripe_Webhook_State_Fixtures::delete_all_options();

		$status = $this->dispatch_unsigned_webhook( $this->build_webhook_event_body( [ 'livemode' => $livemode ] ) );

		$this->assertSame( $expected_status, $status );
		$this->assertSame( 0, WC_Stripe_Webhook_State::get_last_webhook_success_at() );
	}

	/**
	 * @return array
	 */
	public function provide_failed_webhook_modes(): array {
		return [
			'live store, live event' => [ 'live', true, 400 ],
			'live store, test event' => [ 'live', false, 204 ],
			'test store, test event' => [ 'test', false, 400 ],
			'test store, live event' => [ 'test', true, 204 ],
		];
	}

	/**
	 * Inactive-mode events must not report failures or duplicates for the active connection.
	 *
	 * @param string $mode Store mode.
	 * @dataProvider provide_live_and_test_modes
	 */
	public function test_check_for_webhook_preserves_state_for_inactive_mode_with_duplicate_endpoints( string $mode ): void {
		$this->configure_webhook_secrets( 'test' === $mode ? 'yes' : 'no' );
		WC_Stripe_Webhook_State_Fixtures::delete_all_options();
		$this->seed_webhook_state_options();
		$before = $this->snapshot_webhook_state_options();

		$status = $this->with_duplicate_webhook_endpoints(
			function () use ( $mode ) {
				return $this->dispatch_unsigned_webhook( $this->build_webhook_event_body( [ 'livemode' => 'test' === $mode ] ) );
			}
		);

		$this->assertSame( 204, $status );
		$this->assertSame( $before, $this->snapshot_webhook_state_options() );
	}

	/**
	 * Only the `t` and `v1` entries of the signature header take part in validation, whatever else
	 * the header carries and whatever order its entries are in.
	 *
	 * @param string $header_template Header value, with `{timestamp}`, `{signature}` (signed with the store's
	 *                                secret) and `{other_signature}` (signed with another secret) placeholders.
	 * @param string $expected_result Expected validation result constant.
	 * @dataProvider provide_signature_header_formats
	 */
	public function test_validate_request_reads_timestamp_and_v1_signatures_from_header( string $header_template, string $expected_result ): void {
		$body = $this->build_webhook_event_body();

		$this->assertSame(
			$expected_result,
			( new WC_Stripe_Webhook_Handler() )->validate_request(
				[ 'STRIPE-SIGNATURE' => $this->build_signature_header( $header_template, $body ) ],
				$body,
				self::WEBHOOK_SECRET
			)
		);
	}

	/**
	 * Data provider for {@see test_validate_request_reads_timestamp_and_v1_signatures_from_header()}.
	 *
	 * @return array
	 */
	public function provide_signature_header_formats(): array {
		$debug_entries = self::SIGNATURE_DEBUG_ENTRIES;

		return [
			'timestamp and signature'                           => [ 't={timestamp},v1={signature}', WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED ],
			'test mode v0 entry'                                => [ 't={timestamp},v1={signature},v0={other_signature}', WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED ],
			'debug entries after the signatures'                => [ 't={timestamp},v1={signature},v0={other_signature},' . $debug_entries, WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED ],
			'debug entries without a v0 entry'                  => [ 't={timestamp},v1={signature},' . $debug_entries, WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED ],
			'debug entries before the signatures'               => [ $debug_entries . ',t={timestamp},v1={signature}', WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED ],
			'rolled secret, matching signature first'           => [ 't={timestamp},v1={signature},v1={other_signature},v0={other_signature}', WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED ],
			'rolled secret, matching signature last'            => [ 't={timestamp},v1={other_signature},v1={signature},v0={other_signature}', WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED ],
			'signature before the timestamp'                    => [ 'v1={signature},t={timestamp},v0={other_signature}', WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED ],
			'entry without a value'                             => [ 't={timestamp},v1={signature},unknown', WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED ],
			'debug entries with a signature for another secret' => [ 't={timestamp},v1={other_signature},' . $debug_entries, WC_Stripe_Webhook_State::VALIDATION_FAILED_SIGNATURE_MISMATCH ],
			'matching signature only in a non-v1 entry'         => [ 't={timestamp},v1={other_signature},v0={signature},payload={signature}', WC_Stripe_Webhook_State::VALIDATION_FAILED_SIGNATURE_MISMATCH ],
			'no v1 entry'                                       => [ 't={timestamp},v0={signature}', WC_Stripe_Webhook_State::VALIDATION_FAILED_SIGNATURE_INVALID ],
			'empty v1 entry'                                    => [ 't={timestamp},v1=', WC_Stripe_Webhook_State::VALIDATION_FAILED_SIGNATURE_INVALID ],
			'no timestamp entry'                                => [ 'v1={signature}', WC_Stripe_Webhook_State::VALIDATION_FAILED_SIGNATURE_INVALID ],
			'non-numeric timestamp'                             => [ 't=now,v1={signature}', WC_Stripe_Webhook_State::VALIDATION_FAILED_SIGNATURE_INVALID ],
			'asterisk as the signature'                         => [ 't={timestamp},v1=*', WC_Stripe_Webhook_State::VALIDATION_FAILED_SIGNATURE_MISMATCH ],
			'asterisk in the signature scheme'                  => [ 't={timestamp},v*={signature}', WC_Stripe_Webhook_State::VALIDATION_FAILED_SIGNATURE_INVALID ],
			'numeric entry whose name ends in t'                => [ 'secret=1,t={timestamp},v1={signature}', WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED ],
			'timestamp followed by other characters'            => [ 't={timestamp}abc,v1={signature}', WC_Stripe_Webhook_State::VALIDATION_FAILED_SIGNATURE_INVALID ],
		];
	}

	/**
	 * The timestamp is read from the `t` entry wherever it is in the header, and has to be within
	 * five minutes of now in either direction.
	 *
	 * Every signature here is valid for the header's own timestamp, so a request passes only when
	 * that exact timestamp was read, and fails on the timestamp alone.
	 *
	 * @param string $header_template  Header value with `{timestamp}`, `{signature}` and `{other_signature}` placeholders.
	 * @param int    $timestamp_offset Seconds between now and the header's timestamp; negative is in the past.
	 * @param string $expected_result  Expected validation result constant.
	 * @dataProvider provide_signature_header_timestamps
	 */
	public function test_validate_request_checks_timestamp_read_from_header( string $header_template, int $timestamp_offset, string $expected_result ): void {
		$body = $this->build_webhook_event_body();

		$this->assertSame(
			$expected_result,
			( new WC_Stripe_Webhook_Handler() )->validate_request(
				[ 'STRIPE-SIGNATURE' => $this->build_signature_header( $header_template, $body, $timestamp_offset ) ],
				$body,
				self::WEBHOOK_SECRET
			)
		);
	}

	/**
	 * Data provider for {@see test_validate_request_checks_timestamp_read_from_header()}.
	 *
	 * @return array
	 */
	public function provide_signature_header_timestamps(): array {
		$debug_entries = self::SIGNATURE_DEBUG_ENTRIES;
		$plain         = 't={timestamp},v1={signature}';
		$with_debug    = 't={timestamp},v1={signature},v0={other_signature},' . $debug_entries;
		$timestamp_end = $debug_entries . ',v1={signature},t={timestamp}';

		// The tolerance is five minutes. The offsets stay 15 seconds clear of it, because the clock can
		// move on between building the header and validating it.
		$inside_tolerance  = 5 * MINUTE_IN_SECONDS - 15;
		$outside_tolerance = 5 * MINUTE_IN_SECONDS + 15;

		return [
			'15 seconds inside the tolerance, in the past'                    => [ $plain, -$inside_tolerance, WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED ],
			'15 seconds inside the tolerance, in the future'                  => [ $plain, $inside_tolerance, WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED ],
			'15 seconds outside the tolerance, in the past'                   => [ $plain, -$outside_tolerance, WC_Stripe_Webhook_State::VALIDATION_FAILED_TIMESTAMP_MISMATCH ],
			'15 seconds outside the tolerance, in the future'                 => [ $plain, $outside_tolerance, WC_Stripe_Webhook_State::VALIDATION_FAILED_TIMESTAMP_MISMATCH ],
			'15 seconds inside the tolerance, with debug entries'             => [ $with_debug, -$inside_tolerance, WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED ],
			'15 seconds outside the tolerance, with debug entries'            => [ $with_debug, -$outside_tolerance, WC_Stripe_Webhook_State::VALIDATION_FAILED_TIMESTAMP_MISMATCH ],
			'15 seconds inside the tolerance, timestamp after other entries'  => [ $timestamp_end, -$inside_tolerance, WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED ],
			'15 seconds outside the tolerance, timestamp after other entries' => [ $timestamp_end, -$outside_tolerance, WC_Stripe_Webhook_State::VALIDATION_FAILED_TIMESTAMP_MISMATCH ],
		];
	}

	/**
	 * Stripe's debug entries in the signature header must not cause a valid delivery to be rejected.
	 */
	public function test_check_for_webhook_processes_delivery_with_debug_entries_in_signature_header(): void {
		$this->configure_webhook_secrets();
		WC_Stripe_Webhook_State_Fixtures::delete_all_options();

		$created = time() - 30;
		$body    = $this->build_webhook_event_body( [ 'created' => $created ] );

		$status = $this->dispatch_webhook(
			$body,
			[
				'USER-AGENT'       => 'Stripe/1.0 (+https://docs.stripe.com/webhooks)',
				'CONTENT-TYPE'     => 'application/json; charset=utf-8',
				'STRIPE-SIGNATURE' => $this->build_signature_header(
					't={timestamp},v1={signature},v0={other_signature},' . self::SIGNATURE_DEBUG_ENTRIES,
					$body
				),
			]
		);

		$this->assertSame( 200, $status );
		$this->assertSame( $created, WC_Stripe_Webhook_State::get_last_webhook_success_at() );
		$this->assertSame( 0, WC_Stripe_Webhook_State::get_last_webhook_failure_at() );
	}

	/**
	 * Fills in a signature header template, with signatures computed for the header's timestamp.
	 *
	 * @param string $header_template  Header value with `{timestamp}`, `{signature}` and `{other_signature}` placeholders.
	 * @param string $body             Raw request body the signatures are computed over.
	 * @param int    $timestamp_offset Seconds to move the header's timestamp away from now; negative is in the past.
	 * @return string
	 */
	private function build_signature_header( string $header_template, string $body, int $timestamp_offset = 0 ): string {
		$timestamp = time() + $timestamp_offset;

		return strtr(
			$header_template,
			[
				'{timestamp}'       => (string) $timestamp,
				'{signature}'       => hash_hmac( 'sha256', $timestamp . '.' . $body, self::WEBHOOK_SECRET ),
				'{other_signature}' => hash_hmac( 'sha256', $timestamp . '.' . $body, 'whsec_another_secret' ),
			]
		);
	}

	/**
	 * Ensure that duplicate webhook detection works for standard webhooks with a signature mismatch.
	 * This should return an HTTP 400 status and update the webhook state tracking.
	 *
	 * @param string $mode Whether we are in live or test mode.
	 * @dataProvider provide_live_and_test_modes
	 */
	public function test_check_for_webhook_reports_duplicate_webhooks_on_signature_mismatch( string $mode ): void {
		$this->configure_webhook_secrets( 'test' === $mode ? 'yes' : 'no' );
		WC_Stripe_Webhook_State_Fixtures::delete_all_options();
		$this->seed_webhook_state_options();

		$status = $this->with_duplicate_webhook_endpoints(
			function () {
				return $this->dispatch_unsigned_webhook( $this->build_webhook_event_body() );
			}
		);

		$this->assertSame( 400, $status, 'A signature mismatch on a store with duplicate endpoints should be reported to Stripe with a 400.' );
		$this->assertSame(
			WC_Stripe_Webhook_State::VALIDATION_FAILED_DUPLICATE_WEBHOOKS,
			WC_Stripe_Option_Inspector::read_option_as_string(
				'test' === $mode ? WC_Stripe_Webhook_State::OPTION_TEST_LAST_ERROR : WC_Stripe_Webhook_State::OPTION_LIVE_LAST_ERROR
			)
		);
	}

	/**
	 * Constructing the handler must survive webhook state options that are already corrupt, and
	 * repair the monitoring timestamp rather than leaving it to break the next read.
	 *
	 * WC_Stripe::init() constructs this handler on every request, so an unguarded read here is a
	 * site-wide fatal rather than just a broken webhook endpoint.
	 *
	 * @param mixed $corrupt_value Value written directly into the webhook state options.
	 * @dataProvider provide_corrupt_webhook_state_values
	 */
	public function test_constructor_survives_corrupt_webhook_state_options( $corrupt_value ) {
		$this->configure_webhook_secrets();
		WC_Stripe_Webhook_State_Fixtures::delete_all_options();
		WC_Stripe_Webhook_State_Fixtures::corrupt_all_options( $corrupt_value );

		new WC_Stripe_Webhook_Handler();

		$stored = WC_Stripe_Option_Inspector::read_option_as_string( WC_Stripe_Webhook_State::OPTION_LIVE_MONITORING_BEGAN_AT );

		$this->assertMatchesRegularExpression(
			'/^\d+$/',
			(string) $stored,
			'Bootstrap should have replaced the corrupt monitoring timestamp with a plain integer.'
		);
		$this->assertGreaterThan( 0, (int) $stored );
	}

	/**
	 * A signed webhook must still be processed when the options were already corrupt.
	 *
	 * @param mixed $corrupt_value Value written directly into the webhook state options.
	 * @dataProvider provide_corrupt_webhook_state_values
	 */
	public function test_check_for_webhook_survives_corrupt_webhook_state_options( $corrupt_value ) {
		$this->configure_webhook_secrets();
		WC_Stripe_Webhook_State_Fixtures::delete_all_options();
		WC_Stripe_Webhook_State_Fixtures::corrupt_all_options( $corrupt_value );

		$status = $this->dispatch_signed_webhook( $this->build_webhook_event_body( [ 'pending_webhooks' => 2 ] ) );

		$this->assertSame( 200, $status );
		$this->assertSame( 2, WC_Stripe_Webhook_State::get_pending_webhooks_count() );
	}

	/**
	 * Data provider for the corrupt-option handler tests.
	 *
	 * @return array
	 */
	public function provide_corrupt_webhook_state_values(): array {
		return WC_Stripe_Webhook_State_Fixtures::get_corrupt_value_cases();
	}

	/**
	 * Points the store's webhook secrets at the secret these tests sign with.
	 *
	 * @param string $testmode Value of the `testmode` setting.
	 */
	private function configure_webhook_secrets( string $testmode = 'no' ): void {
		$stripe_settings                        = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['webhook_secret']      = self::WEBHOOK_SECRET;
		$stripe_settings['test_webhook_secret'] = self::WEBHOOK_SECRET;
		$stripe_settings['testmode']            = $testmode;
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );
	}

	/**
	 * Builds a Stripe-shaped event body.
	 *
	 * `invoice.paid` is deliberately chosen: process_webhook() has no case for it, so the success
	 * path runs to completion without needing an order or any Stripe API calls.
	 *
	 * @param array $overrides Fields to merge onto the base event.
	 * @return string JSON encoded event.
	 */
	private function build_webhook_event_body( array $overrides = [] ): string {
		return wp_json_encode(
			array_merge(
				[
					'id'      => 'evt_test_123',
					'type'    => 'invoice.paid',
					'created' => time(),
				],
				$overrides
			)
		);
	}

	/**
	 * Helper function to temporarily mock the Stripe API to indicate two webhook endpoints exist.
	 * Runs $callback while that context is set up and removes the mock after running the callback.
	 *
	 * @param callable $callback Callback to run.
	 * @return mixed Whatever the callback returns.
	 */
	private function with_duplicate_webhook_endpoints( callable $callback ) {
		$webhook_url = WC_Stripe_Helper::get_webhook_url();

		$respond_with_duplicates = static function () use ( $webhook_url ) {
			return [
				'headers'  => [],
				'cookies'  => [],
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'body'     => wp_json_encode(
					[
						'data' => [
							[
								'id'  => 'we_duplicate_1',
								'url' => $webhook_url,
							],
							[
								'id'  => 'we_duplicate_2',
								'url' => $webhook_url,
							],
						],
					]
				),
			];
		};

		add_filter( 'pre_http_request', $respond_with_duplicates, 20 );

		try {
			return $callback();
		} finally {
			remove_filter( 'pre_http_request', $respond_with_duplicates, 20 );
		}
	}

	/**
	 * Dispatches a request through the real check_for_webhook() entry point with outbound HTTP
	 * blocked, so the duplicate-webhook lookup on the signature-mismatch branch cannot hit the
	 * network.
	 *
	 * @param string $body    Raw request body.
	 * @param array  $headers Request headers, keyed as Stripe sends them.
	 * @return int HTTP status code the handler terminated with.
	 */
	private function dispatch_webhook( string $body, array $headers ): int {
		if ( ! WC_Stripe_Webhook_Request_Simulator::can_simulate_headers() ) {
			$this->markTestSkipped( 'This SAPI defines getallheaders(), so request headers cannot be simulated via $_SERVER.' );
		}

		$block_http = static function () {
			return new WP_Error( 'no_http_in_tests', 'Outbound HTTP is blocked in this test.' );
		};
		add_filter( 'pre_http_request', $block_http );

		try {
			return WC_Stripe_Webhook_Request_Simulator::dispatch( new WC_Stripe_Webhook_Handler(), $body, $headers );
		} finally {
			remove_filter( 'pre_http_request', $block_http );
		}
	}

	/**
	 * Dispatches a request whose signature does not verify.
	 *
	 * @param string $body Raw request body.
	 * @return int HTTP status code the handler terminated with.
	 */
	private function dispatch_unsigned_webhook( string $body ): int {
		return $this->dispatch_webhook( $body, $this->build_failing_webhook_headers( 'wrong_secret', $body ) );
	}

	/**
	 * Dispatches a request signed with the store's configured webhook secret.
	 *
	 * @param string $body Raw request body.
	 * @return int HTTP status code the handler terminated with.
	 */
	private function dispatch_signed_webhook( string $body, string $secret = self::WEBHOOK_SECRET ): int {
		return $this->dispatch_webhook( $body, $this->build_signed_webhook_headers( $body, $secret ) );
	}

	/**
	 * Builds request headers carrying a valid signature for the given body and secret.
	 *
	 * @param string $body   Raw request body.
	 * @param string $secret Secret to sign with.
	 * @return array
	 */
	private function build_signed_webhook_headers( string $body, string $secret ): array {
		$timestamp = time();

		return [
			'USER-AGENT'       => 'Stripe/1.0 (+https://docs.stripe.com/webhooks)',
			'CONTENT-TYPE'     => 'application/json; charset=utf-8',
			'STRIPE-SIGNATURE' => 't=' . $timestamp . ',v1=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret ),
		];
	}

	/**
	 * Builds request headers that fail validation in the requested way.
	 *
	 * @param string $failure_mode One of the modes in {@see provide_webhook_signature_failure_modes()}.
	 * @param string $body         Raw request body, used when a signature still has to be computed.
	 * @param string $secret       Secret the request is signed with in the modes where the signature
	 *                             itself is meant to be correct, such as `stale_timestamp`.
	 * @return array
	 */
	private function build_failing_webhook_headers( string $failure_mode, string $body, string $secret = self::WEBHOOK_SECRET ): array {
		$headers = [
			'USER-AGENT'   => 'Stripe/1.0 (+https://docs.stripe.com/webhooks)',
			'CONTENT-TYPE' => 'application/json; charset=utf-8',
		];

		switch ( $failure_mode ) {
			case 'empty_headers':
				return [];
			case 'missing_signature':
				return $headers;
			case 'malformed_signature':
				$headers['STRIPE-SIGNATURE'] = 'not-a-signature';
				return $headers;
			case 'stale_timestamp':
				$timestamp                   = time() - 600;
				$headers['STRIPE-SIGNATURE'] = 't=' . $timestamp . ',v1=' . hash_hmac( 'sha256', $timestamp . '.' . $body, $secret );
				return $headers;
			case 'empty_body':
			case 'wrong_secret':
			default:
				$timestamp                   = time();
				$headers['STRIPE-SIGNATURE'] = 't=' . $timestamp . ',v1=' . hash_hmac( 'sha256', $timestamp . '.' . $body, 'whsec_attacker' );
				return $headers;
		}
	}

	/**
	 * Populates every webhook state option so the modification checks have real values to compare.
	 */
	private function seed_webhook_state_options(): void {
		$one_hour_ago = time() - HOUR_IN_SECONDS;

		update_option( WC_Stripe_Webhook_State::OPTION_LIVE_MONITORING_BEGAN_AT, $one_hour_ago );
		update_option( WC_Stripe_Webhook_State::OPTION_LIVE_LAST_SUCCESS_AT, $one_hour_ago + 60 );
		update_option( WC_Stripe_Webhook_State::OPTION_LIVE_LAST_FAILURE_AT, $one_hour_ago + 30 );
		update_option( WC_Stripe_Webhook_State::OPTION_LIVE_LAST_ERROR, WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED );
		update_option( WC_Stripe_Webhook_State::OPTION_LIVE_PENDING_WEBHOOKS, 4 );

		update_option( WC_Stripe_Webhook_State::OPTION_TEST_MONITORING_BEGAN_AT, $one_hour_ago );
		update_option( WC_Stripe_Webhook_State::OPTION_TEST_LAST_SUCCESS_AT, $one_hour_ago + 60 );
		update_option( WC_Stripe_Webhook_State::OPTION_TEST_LAST_FAILURE_AT, $one_hour_ago + 30 );
		update_option( WC_Stripe_Webhook_State::OPTION_TEST_LAST_ERROR, WC_Stripe_Webhook_State::VALIDATION_SUCCEEDED );
		update_option( WC_Stripe_Webhook_State::OPTION_TEST_PENDING_WEBHOOKS, 4 );
	}

	/**
	 * Reads every webhook state option straight from the database.
	 *
	 * @return array<string, string|null> Raw stored values keyed by option name.
	 */
	private function snapshot_webhook_state_options(): array {
		$snapshot = [];

		foreach ( WC_Stripe_Webhook_State_Fixtures::get_all_option_names() as $option_name ) {
			$snapshot[ $option_name ] = WC_Stripe_Option_Inspector::read_option_as_string( $option_name );
		}

		return $snapshot;
	}

	/**
	 * Helper method to interpolate test cases for live and test modes.
	 *
	 * @param array  $test_cases The test cases to interpolate.
	 * @param string $value_type The type of value to interpolate. Either 'value' or 'array'.
	 * @return array The interpolated test cases.
	 */
	private function interpolate_live_and_test_modes( array $test_cases, string $value_type ): array {
		$combined_test_cases = [];

		$interpolate_test = static function ( string $mode, $test_case ) use ( $value_type ) {
			if ( 'value' === $value_type ) {
				return [ $mode, $test_case ];
			}
			if ( 'array' === $value_type ) {
				return array_merge( [ $mode ], $test_case );
			}
			throw new InvalidArgumentException( 'Invalid value type: ' . $value_type ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		};

		foreach ( $test_cases as $description => $test_case ) {
			$combined_test_cases[ "[live] $description" ] = $interpolate_test( 'live', $test_case );
			$combined_test_cases[ "[test] $description" ] = $interpolate_test( 'test', $test_case );
		}

		return $combined_test_cases;
	}
}
