<?php

use Automattic\WooCommerce\Enums\OrderStatus;

/**
 * These tests assert various things about processing a renewal payment for a WooCommerce Subscription.
 *
 * The responses from HTTP requests are mocked using the WP filter `pre_http_request`.
 *
 * There are a few methods that need to be mocked in the class WC_Stripe_UPE_Payment_Gateway, which is
 * why that class is mocked even though the method under test is part of that class.
 *
 * @package     WooCommerce_Stripe/WC_Stripe_Subscription_Renewal
 *
 * WC_Stripe_Subscription_Renewal_Test
 */
class WC_Stripe_Subscription_Renewal_Test extends WP_UnitTestCase {
	/**
	 * System under test, and a mock object with some methods mocked for testing
	 *
	 * @var \WC_Stripe_UPE_Payment_Gateway
	 */
	private $wc_gateway_stripe;

	/**
	 * The statement descriptor we'll use in a test.
	 *
	 * @var string
	 */
	private $statement_descriptor;

	/**
	 * Sets up things all tests need.
	 */
	public function set_up() {
		parent::set_up();

		// Use the real helper so locks are persisted.
		WC_Stripe_Order_Helper::set_instance( null );

		// WC_Stripe_API::retrieve() returns null once the consecutive-401 counter reaches its
		// threshold, and earlier test class trip it with their mocked API keys.
		// TODO: The proper fix is to remove any non stubbed call to Stripe; which is also the
		// correct implementation for a phpunit test.
		WC_Stripe_Database_Cache::delete_with_mode( WC_Stripe_API::INVALID_API_KEY_ERROR_COUNT_CACHE_KEY, 'test' );
		WC_Stripe_Database_Cache::delete_with_mode( WC_Stripe_API::INVALID_API_KEY_ERROR_COUNT_CACHE_KEY, 'live' );

		$this->reset_gateway_mock();

		$this->statement_descriptor = 'This is a statement descriptor.';

		$stripe_settings = WC_Stripe_Helper::get_stripe_settings();
		// Disable UPE.
		$stripe_settings[ WC_Stripe_Feature_Flags::UPE_CHECKOUT_FEATURE_ATTRIBUTE_NAME ] = 'no';
		// Set statement descriptor.
		$stripe_settings['statement_descriptor'] = $this->statement_descriptor;
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );
	}

	/**
	 * Tears down the stuff we set up.
	 */
	public function tear_down() {
		// The tests in this file do not mock ALL the calls to the Stripe API, and as we use mocked API keys they trigger the 401 rate-limiter,
		// this is not a problem for these tests as they don't depend on the reponses.
		//
		// Delete the cached data before we delete the settings: the cache key depends on the current mode.
		//
		// TODO: Remove this once we've mocked all calls to the Stripe API (either using the pre_http_request filter, or by using a mocked WC_Stripe_API class).
		WC_Stripe_Database_Cache::delete( WC_Stripe_API::INVALID_API_KEY_ERROR_COUNT_CACHE_KEY );

		WC_Stripe_Helper::delete_main_stripe_settings();

		parent::tear_down();
	}

	/**
	 * Helper method to reset the gateway mock in {@see wc_gateway_stripe}.
	 *
	 * @param array $additional_methods Additional methods to mock.
	 */
	protected function reset_gateway_mock( array $additional_methods = [] ): void {
		$methods = array_merge( [ 'prepare_order_source', 'has_subscription' ], $additional_methods );

		$this->wc_gateway_stripe = $this->getMockBuilder( 'WC_Stripe_UPE_Payment_Gateway' )
			->disableOriginalConstructor()
			->onlyMethods( $methods )
			->getMock();

		// Mocked in order to get metadata[payment_type] = recurring in the HTTP request.
		$this->wc_gateway_stripe
			->method( 'has_subscription' )
			->willReturn( true );
	}

	/**
	 * Overall this test works like this:
	 *
	 * 1. Several things are set up or mocked.
	 * 2. A function that will mock an HTTP response for the payment_intents is created.
	 * 3. That same function has some assertions about the things we send to the
	 * payments_intents endpoint.
	 * 4. The function under test - `process_subscription_payment` - is called.
	 * 5. More assertions are made.
	 */
	public function test_renewal_successful() {
		// Arrange: Some variables we'll use later.
		$renewal_order                 = WC_Helper_Order::create_order();
		$amount                        = 20; // WC Subs sends an amount to be used, instead of using the order amount.
		$stripe_amount                 = WC_Stripe_Helper::get_stripe_amount( $amount );
		$currency                      = strtolower( $renewal_order->get_currency() );
		$customer                      = 'cus_123abc';
		$source                        = 'src_123abc';
		$should_retry                  = false;
		$previous_error                = false;
		$payments_intents_api_endpoint = 'https://api.stripe.com/v1/payment_intents';
		$urls_used                     = [];

		$renewal_order->set_payment_method( 'stripe' );

		// Arrange: Mock prepare_order_source() so that we have a customer and source.
		$this->wc_gateway_stripe
			->expects( $this->any() )
			->method( 'prepare_order_source' )
			->will(
				$this->returnValue(
					(object) [
						'token_id'       => false,
						'customer'       => $customer,
						'source'         => $source,
						'source_object'  => (object) [
							'type' => WC_Stripe_Payment_Methods::CARD,
						],
						'payment_method' => null,
					]
				)
			);

		// Arrange: Add filter that will return a mocked HTTP response for the payment_intent call.
		// Note: There are assertions in the callback function.
		$pre_http_request_response_callback = function (
			$preempt,
			$request_args,
			$url
		) use (
			$renewal_order,
			$stripe_amount,
			$currency,
			$customer,
			$source,
			$payments_intents_api_endpoint,
			&$urls_used
		) {
			// Add all urls to array so we can later make assertions about which endpoints were used.
			array_push( $urls_used, $url );

			// Continue without mocking the request if it's not the endpoint we care about.
			if ( $payments_intents_api_endpoint !== $url ) {
				return false;
			}

			// Assert: the request method is POST.
			$this->assertArrayHasKey( 'method', $request_args );
			$this->assertSame( 'POST', $request_args['method'] );

			// Assert: the request has a body.
			$this->assertArrayHasKey( 'body', $request_args );

			// Assert: the request body contains these values.
			$expected_request_body_values = [
				'source'               => $source,
				'amount'               => $stripe_amount,
				'currency'             => $currency,
				'payment_method_types' => [ WC_Stripe_Payment_Methods::CARD ],
				'customer'             => $customer,
				'off_session'          => 'true',
				'confirm'              => 'true',
				'confirmation_method'  => 'automatic',
				'capture_method'       => 'automatic',
			];
			foreach ( $expected_request_body_values as $key => $value ) {
				$this->assertArrayHasKey( $key, $request_args['body'] );
				$this->assertSame( $value, $request_args['body'][ $key ] );
			}

			// Assert: the request body contains these keys, without checking for their value.
			$expected_request_body_keys = [
				'description',
				'metadata',
			];
			foreach ( $expected_request_body_keys as $key ) {
				$this->assertArrayHasKey( $key, $request_args['body'] );
			}

			// Assert: the body metadata has these values.
			$order_id                 = (string) $renewal_order->get_id();
			$expected_metadata_values = [
				'order_id'     => $order_id,
				'payment_type' => 'recurring',
			];
			foreach ( $expected_metadata_values as $key => $value ) {
				$this->assertArrayHasKey( $key, $request_args['body']['metadata'] );
				$this->assertSame( $value, $request_args['body']['metadata'][ $key ] );
			}

			// Assert: the body metadata has these keys, without checking for their value.
			$expected_metadata_keys = [
				'customer_name',
				'customer_email',
				'site_url',
			];
			foreach ( $expected_metadata_keys as $key ) {
				$this->assertArrayHasKey( $key, $request_args['body']['metadata'] );
			}

			// Assert: the request body does not contains these keys.
			$expected_missing_request_body_keys = [
				'capture', // No need to capture with a payment intent.
				'expand[]',
			];
			foreach ( $expected_missing_request_body_keys as $key ) {
				$this->assertArrayNotHasKey( $key, $request_args['body'] );
			}

			// Arrange: return dummy content as the response.
			return [
				'headers'  => [],
				// Too bad we aren't dynamically setting things 'cus_123abc' when using this file.
				'body'     => file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		// Arrange: Make sure to check that an action we care about was called
		// by hooking into it.
		$mock_action_process_payment = new MockAction();
		add_action(
			'wc_gateway_stripe_process_payment_charge',
			[ &$mock_action_process_payment, 'action' ]
		);

		// Act: call process_subscription_payment().
		// We need to use `wc_gateway_stripe` here because we mocked this class earlier.
		$result = $this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, $should_retry, $previous_error );

		// Assert: nothing was returned.
		$this->assertEquals( $result, null );

		// Assert that we saved the payment intent to the order.
		$order_id   = $renewal_order->get_id();
		$order      = wc_get_order( $order_id );
		$order_data = WC_Stripe_Order_Helper::get_instance()->get_stripe_intent_id( $order );

		$this->assertEquals( $order_data, 'pi_123abc' );

		// Transaction ID was saved to order.
		$order_transaction_id = $order->get_transaction_id();
		$this->assertEquals( $order_transaction_id, 'ch_123abc' );

		// Assert: the order was marked as processing (this is done in process_response()).
		$this->assertEquals( $order->get_status(), OrderStatus::PROCESSING );

		// Assert: called payment intents.
		$this->assertTrue( in_array( $payments_intents_api_endpoint, $urls_used ) );

		// Assert: Our hook was called once.
		$this->assertEquals( 1, $mock_action_process_payment->get_call_count() );

		// Assert: Only our hook was called.
		$this->assertEquals( [ 'wc_gateway_stripe_process_payment_charge' ], $mock_action_process_payment->get_tags() );

		// Clean up.
		remove_filter( 'pre_http_request', [ $this, 'pre_http_request_response_success' ] );
	}

	/**
	 * @dataProvider provide_locked_subscription_renewal_payment_methods
	 */
	public function test_renewal_returns_without_charging_when_payment_lock_is_held( $gateway_id, $expected_api_endpoint ) {
		$renewal_order = WC_Helper_Order::create_order();
		$customer      = 'cus_123abc';
		$source        = 'src_123abc';
		$api_requests  = [];

		$renewal_order->set_payment_method( $gateway_id );
		$renewal_order->save();
		$initial_order_status = $renewal_order->get_status();

		$this->wc_gateway_stripe->id = $gateway_id;

		$this->wc_gateway_stripe
			->expects( $this->any() )
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => $customer,
					'source'         => $source,
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		// Another request holds the lock.
		$lock_name   = 'wc_stripe_order_payment_lock_' . $renewal_order->get_id();
		$other_owner = WC_Stripe_Option_Lock::acquire( $lock_name, 300 );

		// Default logging settings: the skip must log at error level.
		$previous_logger = WC_Stripe_Logger::$logger;
		$logged_errors   = [];
		$logger          = $this->getMockBuilder( WC_Logger::class )->disableOriginalConstructor()->getMock();
		$logger->method( 'error' )->willReturnCallback(
			function ( $message, $context = [] ) use ( &$logged_errors ) {
				$logged_errors[] = [
					'message' => $message,
					'context' => $context,
				];
			}
		);
		WC_Stripe_Logger::$logger = $logger;

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( $expected_api_endpoint, &$api_requests ) {
			if ( ! str_starts_with( $url, $expected_api_endpoint ) ) {
				return $preempt;
			}

			$api_requests[] = $url;

			if ( 'https://api.stripe.com/v1/charges' === $expected_api_endpoint ) {
				return [
					'headers'  => [],
					'body'     => wp_json_encode(
						[
							'id'                     => 'ch_123abc',
							'object'                 => 'charge',
							'captured'               => true,
							'status'                 => 'succeeded',
							'payment_method_details' => [
								'type' => WC_Stripe_Payment_Methods::CARD,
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
			}

			return [
				'headers'  => [],
				'body'     => file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		try {
			$this->assertNotNull( $other_owner, 'Expect a new lock to be acquired before we run the main test.' );

			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			WC_Stripe_Logger::$logger = $previous_logger;
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );

		$this->assertSame( [], $api_requests );
		// The skipped attempt must not free the other request's lock.
		$this->assertNull( WC_Stripe_Option_Lock::acquire( $lock_name, 300 ) );
		WC_Stripe_Option_Lock::release( $lock_name, $other_owner );
		$this->assertSame( $initial_order_status, $renewal_order->get_status() );

		$order_id = $renewal_order->get_id();
		$this->verify_error_logged_once( $logged_errors, "skipping duplicate renewal attempt for order {$order_id}" );

		$this->verify_expected_order_notes( $order_id, 'already in progress', 1 );
	}

	/**
	 * @since x.x.x
	 * @dataProvider provide_asynchronous_renewal_responses
	 * @param string $gateway_id     The renewal gateway.
	 * @param bool   $has_charge     Whether Stripe has created a pending charge.
	 * @param string $initial_status The order status before processing the response.
	 */
	public function test_renewal_requires_a_charge_to_put_order_on_hold( string $gateway_id, bool $has_charge, string $initial_status ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( $gateway_id );
		$order->set_status( $initial_status );
		$order->save();

		$this->reset_gateway_mock( [ 'create_and_confirm_intent_for_off_session', 'generate_payment_request' ] );
		$this->wc_gateway_stripe->id = $gateway_id;
		$this->wc_gateway_stripe->method( 'prepare_order_source' )->willReturn(
			(object) [
				'customer'      => 'cus_renewal',
				'source'        => 'src_renewal',
				'source_object' => (object) [ 'type' => WC_Stripe_Payment_Methods::SEPA_DEBIT ],
			]
		);
		$this->wc_gateway_stripe->method( 'generate_payment_request' )->willReturn(
			[
				'currency' => 'eur',
				'metadata' => [ 'order_id' => $order->get_id() ],
			]
		);
		$charge = (object) [
			'id'       => 'ch_renewal_pending',
			'object'   => 'charge',
			'captured' => true,
			'status'   => 'pending',
		];
		$this->wc_gateway_stripe->method( 'create_and_confirm_intent_for_off_session' )->willReturn(
			(object) [
				'id'      => 'pi_renewal_pending',
				'object'  => 'payment_intent',
				'status'  => 'processing',
				'charges' => (object) [ 'data' => $has_charge ? [ $charge ] : [] ],
			]
		);
		$api_response = function ( $preempt, $args, $url ) use ( $charge ) {
			if ( 'https://api.stripe.com/v1/charges' !== $url ) {
				return $preempt;
			}
			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [],
				'body'     => wp_json_encode( $charge ),
			];
		};
		add_filter( 'pre_http_request', $api_response, 10, 3 );

		$initial_notes      = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );
		$error_action_count = did_action( 'wc_gateway_stripe_process_payment_error' );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $order, false );
		} finally {
			remove_filter( 'pre_http_request', $api_response, 10 );
		}

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $has_charge ? OrderStatus::ON_HOLD : $initial_status, $order->get_status() );
		$this->assertSame( $has_charge ? $charge->id : '', $order->get_transaction_id() );
		$this->assertSame( $has_charge ? 'yes' : '', $order->get_meta( '_stripe_charge_captured' ) );
		$this->assertNull( $order->get_date_paid() );
		$this->assertSame( $error_action_count, did_action( 'wc_gateway_stripe_process_payment_error' ) );
		$notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );
		$this->assertStringNotContainsString( 'Stripe charge authorized', implode( '\n', $notes ) );
		if ( $has_charge ) {
			$this->assertStringContainsString( 'Stripe charge awaiting payment', implode( '\n', $notes ) );
		} else {
			$this->assertSame( $initial_notes, $notes );
		}
	}

	public function provide_asynchronous_renewal_responses(): array {
		return [
			'legacy SEPA charge'              => [ 'stripe_sepa', true, OrderStatus::PENDING ],
			'payment intent with charge'      => [ 'stripe', true, OrderStatus::PENDING ],
			'pending renewal awaiting charge' => [ 'stripe', false, OrderStatus::PENDING ],
			'failed renewal awaiting charge'  => [ 'stripe', false, OrderStatus::FAILED ],
			'held renewal awaiting charge'    => [ 'stripe', false, OrderStatus::ON_HOLD ],
		];
	}

	public function provide_locked_subscription_renewal_payment_methods() {
		return [
			'payment intents renewal' => [
				'stripe',
				'https://api.stripe.com/v1/payment_intents',
			],
			'legacy SEPA renewal'     => [
				'stripe_sepa',
				'https://api.stripe.com/v1/charges',
			],
		];
	}

	public function test_renewal_retry_acquires_the_lock_only_once() {
		$renewal_order                 = WC_Helper_Order::create_order();
		$customer                      = 'cus_123abc';
		$source                        = 'src_123abc';
		$payments_intents_api_endpoint = 'https://api.stripe.com/v1/payment_intents';
		$request_count                 = 0;

		$renewal_order->set_payment_method( 'stripe' );
		$renewal_order->save();

		$this->set_gateway_retry_interval( 0 );

		$this->wc_gateway_stripe
			->expects( $this->any() )
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => $customer,
					'source'         => $source,
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		// Spy on lock/unlock only; the rest of the helper runs real.
		$original_order_helper = WC_Stripe_Order_Helper::get_instance();

		$order_helper_spy = $this->getMockBuilder( WC_Stripe_Order_Helper::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'lock_order_payment', 'unlock_order_payment' ] )
			->getMock();
		$order_helper_spy->expects( $this->once() )
			->method( 'lock_order_payment' )
			->willReturnCallback( [ $original_order_helper, 'lock_order_payment' ] );
		$order_helper_spy->expects( $this->once() )
			->method( 'unlock_order_payment' )
			->willReturnCallback( [ $original_order_helper, 'unlock_order_payment' ] );

		$instance_property = new ReflectionProperty( WC_Stripe_Order_Helper::class, 'instance' );
		$instance_property->setAccessible( true );
		$instance_property->setValue( null, $order_helper_spy );

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( $payments_intents_api_endpoint, &$request_count ) {
			if ( $payments_intents_api_endpoint !== $url ) {
				return $preempt;
			}

			++$request_count;

			if ( 1 === $request_count ) {
				return [
					'headers'  => [],
					'body'     => wp_json_encode(
						[
							'error' => [
								'type'    => 'api_error',
								'message' => 'Temporary Stripe API error.',
							],
						]
					),
					'response' => [
						'code'    => 400,
						'message' => 'Bad Request',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}

			return [
				'headers'  => [],
				'body'     => file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, true, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			$instance_property->setValue( null, $original_order_helper );
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );

		$this->assertSame( 2, $request_count );
		$this->assertSame( OrderStatus::PROCESSING, $renewal_order->get_status() );
	}

	/**
	 * Non-card renewals run the retry loop on the UPE payment method instance, not the gateway,
	 * so the retry backoff state has to exist on the payment method too.
	 */
	public function test_renewal_retry_on_upe_payment_method_succeeds_after_retryable_error() {
		$renewal_order                 = WC_Helper_Order::create_order();
		$payments_intents_api_endpoint = 'https://api.stripe.com/v1/payment_intents';
		$request_count                 = 0;

		$renewal_order->set_payment_method( WC_Stripe_UPE_Payment_Method_Sepa::STRIPE_ID );
		$renewal_order->save();

		$this->wc_gateway_stripe
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => 'cus_123abc',
					'source'         => 'pm_123abc',
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::SEPA_DEBIT,
					],
					'payment_method' => null,
				]
			);

		// The payment method forwards gateway calls (prepare_order_source, intent creation) to the main gateway.
		$gateway_property = new ReflectionProperty( WC_Stripe::class, 'stripe_gateway' );
		$gateway_property->setAccessible( true );
		$original_gateway = $gateway_property->getValue( WC_Stripe::get_instance() );
		$gateway_property->setValue( WC_Stripe::get_instance(), $this->wc_gateway_stripe );

		// Skip the constructor: it registers hooks and reads settings that this test does not need.
		$payment_method     = ( new ReflectionClass( WC_Stripe_UPE_Payment_Method_Sepa::class ) )->newInstanceWithoutConstructor();
		$payment_method->id = WC_Stripe_UPE_Payment_Method_Sepa::STRIPE_ID;

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( $payments_intents_api_endpoint, &$request_count ) {
			if ( $payments_intents_api_endpoint !== $url ) {
				return $preempt;
			}

			++$request_count;

			if ( 1 === $request_count ) {
				return [
					'headers'  => [],
					'body'     => wp_json_encode(
						[
							'error' => [
								'type'    => 'api_error',
								'message' => 'Temporary Stripe API error.',
							],
						]
					),
					'response' => [
						'code'    => 400,
						'message' => 'Bad Request',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}

			return [
				'headers'  => [],
				'body'     => file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		try {
			$payment_method->process_subscription_payment( 20, $renewal_order, true, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			$gateway_property->setValue( WC_Stripe::get_instance(), $original_gateway );
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );

		$this->assertSame( 2, $request_count );
		$this->assertSame( OrderStatus::PROCESSING, $renewal_order->get_status() );
	}

	public function test_renewal_holds_payment_lock_until_response_is_processed() {
		$renewal_order = WC_Helper_Order::create_order();
		$customer      = 'cus_123abc';
		$source        = 'src_123abc';

		$renewal_order->set_payment_method( 'stripe' );
		$renewal_order->save();

		$this->wc_gateway_stripe
			->expects( $this->any() )
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => $customer,
					'source'         => $source,
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) {
			if ( 'https://api.stripe.com/v1/payment_intents' !== $url ) {
				return $preempt;
			}

			return [
				'headers'  => [],
				'body'     => file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};
		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		// Capture the lock while process_response() fires its hook.
		$order_helper           = WC_Stripe_Order_Helper::get_instance();
		$lock_during_processing = null;
		$capture_lock           = function () use ( $order_helper, $renewal_order, &$lock_during_processing ) {
			$lock_during_processing = $order_helper->get_order_existing_payment_lock( wc_get_order( $renewal_order->get_id() ) );
		};
		add_action( 'wc_gateway_stripe_process_payment_charge', $capture_lock );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_charge', $capture_lock );
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );

		$this->assertGreaterThan( time(), $lock_during_processing );
		$this->assertEmpty( $order_helper->get_order_existing_payment_lock( $renewal_order ) );
		$this->assertSame( OrderStatus::PROCESSING, $renewal_order->get_status() );
	}

	public function test_renewal_releases_lock_on_unexpected_error() {
		$renewal_order = WC_Helper_Order::create_order();

		$renewal_order->set_payment_method( 'stripe' );
		$renewal_order->save();

		$this->wc_gateway_stripe
			->expects( $this->any() )
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => 'cus_123abc',
					'source'         => 'src_123abc',
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		// Throw a non-Stripe exception after the lock is acquired.
		$thrower = function ( $preempt, $request_args, $url ) {
			if ( 'https://api.stripe.com/v1/payment_intents' === $url ) {
				throw new RuntimeException( 'Unexpected failure during the renewal charge.' );
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $thrower, 10, 3 );

		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$caught       = null;
		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} catch ( \Throwable $e ) {
			$caught = $e;
		} finally {
			remove_filter( 'pre_http_request', $thrower, 10 );
		}

		$this->assertInstanceOf( RuntimeException::class, $caught );
		$this->assertEmpty( $order_helper->get_order_existing_payment_lock( wc_get_order( $renewal_order->get_id() ) ) );
	}

	/**
	 * The lock is re-checked before the charge is attempted, so a lock that lapsed on the way in
	 * fails the renewal without ever calling Stripe.
	 *
	 * @dataProvider provide_payment_lock_expiry_before_charge_scenarios
	 */
	public function test_renewal_fails_without_charging_when_payment_lock_expires_before_the_charge( $lock_expired_when_attempt_starts, $expected_prepare_source_calls ) {
		$renewal_order                 = WC_Helper_Order::create_order();
		$payments_intents_api_endpoint = 'https://api.stripe.com/v1/payment_intents';
		$request_count                 = 0;

		$renewal_order->set_payment_method( 'stripe' );
		$renewal_order->save();

		$this->reset_gateway_mock( [ 'is_order_payment_lock_expired' ] );
		$this->set_gateway_retry_interval( 0 );

		$lock_expired = $lock_expired_when_attempt_starts;

		$this->wc_gateway_stripe
			->method( 'is_order_payment_lock_expired' )
			->willReturnCallback(
				function () use ( &$lock_expired ) {
					return $lock_expired;
				}
			);

		$this->wc_gateway_stripe
			->expects( $this->exactly( $expected_prepare_source_calls ) )
			->method( 'prepare_order_source' )
			->willReturnCallback(
				function () use ( &$lock_expired ) {
					// Update $lock_expired to mark the lock as expired for the next call.
					$lock_expired = true;

					return (object) [
						'token_id'       => false,
						'customer'       => 'cus_123abc',
						'source'         => 'src_123abc',
						'source_object'  => (object) [
							'type' => WC_Stripe_Payment_Methods::CARD,
						],
						'payment_method' => null,
					];
				}
			);

		// Note that is_order_payment_lock_expired() is mocked and ignores this value.
		$lock_expiry = (string) ( time() + 5 * MINUTE_IN_SECONDS );

		$order_helper_mock = $this->mock_owned_payment_lock_helper( $lock_expiry );

		$instance_property = new ReflectionProperty( WC_Stripe_Order_Helper::class, 'instance' );
		$instance_property->setAccessible( true );
		$original_instance = $instance_property->getValue();
		$instance_property->setValue( null, $order_helper_mock );

		// Default logging settings: the abandoned attempt must log at error level.
		$previous_logger = WC_Stripe_Logger::$logger;
		$logged_errors   = [];
		$logger          = $this->getMockBuilder( WC_Logger::class )->disableOriginalConstructor()->getMock();
		$logger->method( 'error' )->willReturnCallback(
			function ( $message, $context = [] ) use ( &$logged_errors ) {
				$logged_errors[] = [
					'message' => $message,
					'context' => $context,
				];
			}
		);
		WC_Stripe_Logger::$logger = $logger;

		$thrown_exception = null;
		$error_helper     = function ( $exception, $order ) use ( &$thrown_exception, $renewal_order ) {
			if ( $order && $order->get_id() === $renewal_order->get_id() ) {
				$thrown_exception = $exception;
			}
		};
		add_action( 'wc_gateway_stripe_process_payment_error', $error_helper, 10, 2 );

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( $payments_intents_api_endpoint, &$request_count ) {
			if ( $payments_intents_api_endpoint !== $url ) {
				return $preempt;
			}

			++$request_count;

			return [
				'headers'  => [],
				'body'     => file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, true, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_error', $error_helper, 10 );
			WC_Stripe_Logger::$logger = $previous_logger;
			$instance_property->setValue( null, $original_instance );
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );
		$order_id      = $renewal_order->get_id();

		$this->assertSame( 0, $request_count );
		$this->assertSame( OrderStatus::FAILED, $renewal_order->get_status() );

		$this->assertInstanceOf( WC_Stripe_Exception::class, $thrown_exception );
		$this->assertSame( "Failed to process renewal for order {$order_id}. The payment lock has expired.", $thrown_exception->getMessage() );
		$this->assertSame( 'The payment lock has expired.', $thrown_exception->getLocalizedMessage() );

		$this->verify_error_logged_once( $logged_errors, "abandoning renewal payment retries for order {$order_id} because the payment lock has expired", [ 'order_id' => $order_id ] );
		$this->verify_expected_order_notes( $order_id, 'abandoned renewal payment retries because the payment lock has expired', 1 );
	}

	public function provide_payment_lock_expiry_before_charge_scenarios() {
		return [
			'lock already expired when the attempt starts'  => [
				true,
				0,
			],
			'lock expires while preparing the order source' => [
				false,
				1,
			],
		];
	}

	public function test_renewal_stops_retrying_when_payment_lock_expires() {
		$renewal_order                 = WC_Helper_Order::create_order();
		$payments_intents_api_endpoint = 'https://api.stripe.com/v1/payment_intents';
		$request_count                 = 0;

		$renewal_order->set_payment_method( 'stripe' );
		$renewal_order->save();

		$this->reset_gateway_mock( [ 'is_order_payment_lock_expired' ] );
		$this->set_gateway_retry_interval( 0 );

		$lock_expired = false;
		$this->wc_gateway_stripe
			->method( 'is_order_payment_lock_expired' )
			->willReturnCallback(
				function () use ( &$lock_expired ) {
					return $lock_expired;
				}
			);

		$this->wc_gateway_stripe
			->expects( $this->any() )
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => 'cus_123abc',
					'source'         => 'src_123abc',
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		// Note that is_order_payment_lock_expired() is mocked and ignores this value.
		$lock_expiry = (string) ( time() + 5 * MINUTE_IN_SECONDS );

		$order_helper_mock = $this->mock_owned_payment_lock_helper( $lock_expiry );

		$instance_property = new ReflectionProperty( WC_Stripe_Order_Helper::class, 'instance' );
		$instance_property->setAccessible( true );
		$original_instance = $instance_property->getValue();
		$instance_property->setValue( null, $order_helper_mock );

		$previous_logger = WC_Stripe_Logger::$logger;
		$logged_errors   = [];
		$logger          = $this->getMockBuilder( WC_Logger::class )->disableOriginalConstructor()->getMock();
		$logger->method( 'error' )->willReturnCallback(
			function ( $message, $context = [] ) use ( &$logged_errors ) {
				$logged_errors[] = [
					'message' => $message,
					'context' => $context,
				];
			}
		);
		WC_Stripe_Logger::$logger = $logger;

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( $payments_intents_api_endpoint, &$request_count, &$lock_expired ) {
			if ( $payments_intents_api_endpoint !== $url ) {
				return $preempt;
			}

			++$request_count;
			// Mark the lock as expired for the next call to is_order_payment_lock_expired().
			$lock_expired = true;

			return [
				'headers'  => [],
				'body'     => wp_json_encode(
					[
						'error' => [
							'type'    => 'api_error',
							'message' => 'Temporary Stripe API error.',
						],
					]
				),
				'response' => [
					'code'    => 400,
					'message' => 'Bad Request',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, true, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			WC_Stripe_Logger::$logger = $previous_logger;
			$instance_property->setValue( null, $original_instance );
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );
		$order_id      = $renewal_order->get_id();

		$this->assertSame( 1, $request_count );
		$this->assertSame( OrderStatus::FAILED, $renewal_order->get_status() );

		$this->verify_error_logged_once( $logged_errors, "abandoning renewal payment retries for order {$order_id} because the payment lock has expired", [ 'order_id' => $order_id ] );

		$this->verify_expected_order_notes( $order_id, 'Sorry, we are unable to process the payment at this time. Reason: Temporary Stripe API error.', 1 );
		$this->verify_expected_order_notes( $order_id, 'abandoned renewal payment retries because the payment lock has expired', 0 );
	}

	public function test_renewal_stops_retrying_when_payment_lock_expires_during_backoff_sleep() {
		$renewal_order                 = WC_Helper_Order::create_order();
		$payments_intents_api_endpoint = 'https://api.stripe.com/v1/payment_intents';
		$request_count                 = 0;

		$renewal_order->set_payment_method( 'stripe' );
		$renewal_order->save();

		$this->reset_gateway_mock( [ 'is_order_payment_lock_expired' ] );
		$this->set_gateway_retry_interval( 0 );

		// Manually mark the lock as value for the first 3 calls to is_order_payment_lock_expired(),
		// and then mark it as expired for the 4th call.
		$this->wc_gateway_stripe
			->method( 'is_order_payment_lock_expired' )
			->willReturnOnConsecutiveCalls( false, false, false, true );

		$this->wc_gateway_stripe
			->expects( $this->any() )
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => 'cus_123abc',
					'source'         => 'src_123abc',
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		// Note that is_order_payment_lock_expired() is mocked and ignores this value.
		$lock_expiry = (string) ( time() + 5 * MINUTE_IN_SECONDS );

		$order_helper_mock = $this->mock_owned_payment_lock_helper( $lock_expiry );

		$instance_property = new ReflectionProperty( WC_Stripe_Order_Helper::class, 'instance' );
		$instance_property->setAccessible( true );
		$original_instance = $instance_property->getValue();
		$instance_property->setValue( null, $order_helper_mock );

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( $payments_intents_api_endpoint, &$request_count ) {
			if ( $payments_intents_api_endpoint !== $url ) {
				return $preempt;
			}

			++$request_count;

			return [
				'headers'  => [],
				'body'     => wp_json_encode(
					[
						'error' => [
							'type'    => 'api_error',
							'message' => 'Temporary Stripe API error.',
						],
					]
				),
				'response' => [
					'code'    => 400,
					'message' => 'Bad Request',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, true, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			$instance_property->setValue( null, $original_instance );
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );

		$this->assertSame( 1, $request_count );
		$this->assertSame( OrderStatus::FAILED, $renewal_order->get_status() );
	}

	/**
	 * Tests for the the protected is_order_payment_lock_expired() method.
	 *
	 * @dataProvider provide_is_order_payment_lock_expired_scenarios
	 *
	 * @param ?int $seconds_until_expiry The number of seconds until the lock expires, or null to set expiry to 0.
	 * @param bool $expect_expired       Whether the lock is expected to be expired.
	 */
	public function test_is_order_payment_lock_expired( ?int $seconds_until_expiry, bool $expect_expired ): void {
		$method = new ReflectionMethod( WC_Stripe_UPE_Payment_Gateway::class, 'is_order_payment_lock_expired' );
		$method->setAccessible( true );

		// null stands for "no expiry recorded", which the gateway represents as 0.
		$lock_expiry = null === $seconds_until_expiry ? 0 : time() + $seconds_until_expiry;

		$this->assertSame( $expect_expired, $method->invoke( $this->wc_gateway_stripe, $lock_expiry ) );
	}

	/**
	 * Tests that a renewal payment request that times out is sent once more with the same idempotency
	 * key while the payment lock can cover it, and not at all when it cannot.
	 *
	 * @dataProvider provide_inconclusive_renewal_lock_budgets
	 *
	 * @param int    $lock_seconds      Seconds left on the payment lock.
	 * @param int    $expected_requests Expected number of PaymentIntent requests.
	 * @param string $expected_status   Expected renewal order status.
	 */
	public function test_renewal_resends_a_timed_out_payment_request_with_the_same_key( int $lock_seconds, int $expected_requests, string $expected_status ): void {
		$renewal_order    = WC_Helper_Order::create_order();
		$idempotency_keys = [];

		$renewal_order->set_payment_method( 'stripe' );
		$renewal_order->save();

		$this->set_gateway_retry_interval( 0 );

		$this->wc_gateway_stripe
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => 'cus_123abc',
					'source'         => 'src_123abc',
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		// The renewal renews its lock before charging; the mock keeps the same expiry so the budget holds.
		$order_helper_mock = $this->mock_owned_payment_lock_helper( (string) ( time() + $lock_seconds ) );

		$instance_property = new ReflectionProperty( WC_Stripe_Order_Helper::class, 'instance' );
		$instance_property->setAccessible( true );
		$original_instance = $instance_property->getValue();
		$instance_property->setValue( null, $order_helper_mock );

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( &$idempotency_keys ) {
			if ( 'https://api.stripe.com/v1/payment_intents' !== $url ) {
				return $preempt;
			}

			$idempotency_keys[] = $request_args['headers']['Idempotency-Key'] ?? null;

			if ( 1 === count( $idempotency_keys ) ) {
				return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
			}

			return [
				'headers'  => [],
				'body'     => file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );
		// Keep the Level 3 fallback out of the request count.
		set_transient( 'wc_stripe_level3_not_allowed', true, MINUTE_IN_SECONDS );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, true, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			delete_transient( 'wc_stripe_level3_not_allowed' );
			$instance_property->setValue( null, $original_instance );
			WC_Stripe_API_Outage_Status::record_success();
		}

		$this->assertCount( $expected_requests, $idempotency_keys );
		$this->assertNotEmpty( $idempotency_keys[0] );
		$this->assertCount( 1, array_unique( $idempotency_keys ) );
		$this->assertSame( $expected_status, wc_get_order( $renewal_order->get_id() )->get_status() );
	}

	/**
	 * Provides payment lock budgets with and without room for a resend.
	 *
	 * @return array<string, array{int, int, string}>
	 */
	public function provide_inconclusive_renewal_lock_budgets(): array {
		return [
			'lock covers the resend'   => [ 5 * MINUTE_IN_SECONDS, 2, OrderStatus::PROCESSING ],
			'lock too short to resend' => [ WC_Stripe_API::REQUEST_TIMEOUT + 20, 1, OrderStatus::FAILED ],
		];
	}

	/**
	 * Data provider for {@see test_is_order_payment_lock_expired()}.
	 */
	public function provide_is_order_payment_lock_expired_scenarios(): array {
		return [
			'no expiry recorded'           => [ null, false ],
			'expired one second ago'       => [ -1, true ],
			'expires two seconds from now' => [ 2, false ],
			'expires in five minutes'      => [ 5 * MINUTE_IN_SECONDS, false ],
		];
	}

	/**
	 * Builds an order helper mock that hands out and renews a payment lock without touching the database.
	 *
	 * @param string $lock_expiry Unix timestamp the lock expires at, also after a renewal.
	 * @return WC_Stripe_Order_Helper&PHPUnit\Framework\MockObject\MockObject
	 */
	private function mock_owned_payment_lock_helper( string $lock_expiry ) {
		$order_helper_mock = $this->getMockBuilder( WC_Stripe_Order_Helper::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'lock_order_payment', 'get_order_existing_payment_lock', 'renew_order_payment_lock', 'unlock_order_payment' ] )
			->getMock();
		$order_helper_mock->method( 'lock_order_payment' )->willReturn( false );
		$order_helper_mock->method( 'get_order_existing_payment_lock' )->willReturn( (int) $lock_expiry );
		$order_helper_mock->method( 'renew_order_payment_lock' )->willReturn( (int) $lock_expiry );

		return $order_helper_mock;
	}

	/**
	 * Makes the gateway's prepare_order_source() return a chargeable card source.
	 *
	 * @param string $customer Stripe customer ID.
	 */
	private function mock_prepared_card_source( $customer = 'cus_123abc' ) {
		$this->wc_gateway_stripe
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => $customer,
					'source'         => 'src_123abc',
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);
	}

	/**
	 * Builds a pre_http_request response.
	 *
	 * @param array|string $body Response body, JSON-encoded when it is not already a string.
	 * @param int          $code HTTP status code.
	 * @return array
	 */
	private function build_mock_response( $body, $code = 200 ) {
		return [
			'headers'  => [],
			'body'     => is_string( $body ) ? $body : wp_json_encode( $body ),
			'response' => [
				'code'    => $code,
				'message' => 200 === $code ? 'OK' : 'Bad Request',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}

	/**
	 * Simulates another worker taking over the order's payment lock.
	 *
	 * @param WC_Order $renewal_order    The renewal order.
	 * @param string   $replacement_lock Lock value the other worker writes.
	 */
	private function replace_payment_lock( WC_Order $renewal_order, string $replacement_lock ): void {
		global $wpdb;
		$wpdb->update(
			$wpdb->options,
			[ 'option_value' => $replacement_lock ],
			[ 'option_name' => 'wc_stripe_order_payment_lock_' . $renewal_order->get_id() ]
		);
		$this->assertSame( $replacement_lock, $this->read_payment_lock( $renewal_order ), 'The renewal should hold the lock when another worker takes it over.' );
	}

	/**
	 * Reads the order's payment lock row, whoever holds it.
	 *
	 * @param WC_Order $renewal_order The renewal order.
	 * @return string The lock value, or an empty string when there is no lock.
	 */
	private function read_payment_lock( WC_Order $renewal_order ): string {
		global $wpdb;

		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'wc_stripe_order_payment_lock_' . $renewal_order->get_id() ) );
	}

	/**
	 * Removes the order's payment lock, whoever holds it.
	 *
	 * @param WC_Order $renewal_order The renewal order.
	 */
	private function clear_payment_lock( WC_Order $renewal_order ): void {
		WC_Stripe_Option_Lock::force_release( 'wc_stripe_order_payment_lock_' . $renewal_order->get_id() );
	}

	/**
	 * Tests that an active lock written only as order meta, by an older plugin version, still blocks a renewal.
	 *
	 * @dataProvider provide_active_legacy_payment_lock_suffixes
	 *
	 * @param string $suffix Text after the expiry timestamp in the lock value.
	 */
	public function test_renewal_honors_active_legacy_payment_lock( string $suffix ): void {
		$renewal_order = WC_Helper_Order::create_order();
		$legacy_lock   = ( time() + 5 * MINUTE_IN_SECONDS ) . $suffix;

		$renewal_order->set_payment_method( 'stripe' );
		$renewal_order->update_meta_data( '_stripe_lock_payment', $legacy_lock );
		$renewal_order->save();

		$this->wc_gateway_stripe->expects( $this->never() )->method( 'prepare_order_source' );

		$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );

		$renewal_order = wc_get_order( $renewal_order->get_id() );

		$this->assertSame( $legacy_lock, $renewal_order->get_meta( '_stripe_lock_payment', true ) );
		$this->assertSame( OrderStatus::PENDING, $renewal_order->get_status() );
	}

	/**
	 * Provides the text after the expiry in lock values an older plugin version writes.
	 *
	 * @return array<string, array{string}>
	 */
	public function provide_active_legacy_payment_lock_suffixes(): array {
		return [
			'bare timestamp'        => [ '' ],
			'timestamp with suffix' => [ '|pi_existing' ],
		];
	}

	/**
	 * Tests that a renewal takes over an expired payment lock.
	 *
	 * @dataProvider provide_stale_subscription_payment_locks
	 *
	 * @param string $stale_lock Expired lock value.
	 */
	public function test_renewal_replaces_stale_payment_lock( string $stale_lock ): void {
		$renewal_order = WC_Helper_Order::create_order();
		$caught        = null;

		$renewal_order->set_payment_method( 'stripe' );
		$renewal_order->update_meta_data( '_stripe_lock_payment', $stale_lock );
		$renewal_order->save();

		$this->wc_gateway_stripe
			->expects( $this->once() )
			->method( 'prepare_order_source' )
			->willThrowException( new RuntimeException( 'Reached renewal processing.' ) );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} catch ( RuntimeException $error ) {
			$caught = $error;
		}

		$this->assertInstanceOf( RuntimeException::class, $caught );
		$this->assertEmpty( WC_Stripe_Order_Helper::get_instance()->get_order_existing_payment_lock( wc_get_order( $renewal_order->get_id() ) ) );
	}

	/**
	 * Provides expired payment lock values a renewal may take over.
	 *
	 * @return array<string, array{string}>
	 */
	public function provide_stale_subscription_payment_locks(): array {
		return [
			'expired legacy lock' => [ ( time() - MINUTE_IN_SECONDS ) . '|pi_old' ],
		];
	}

	/**
	 * Tests that a renewal neither charges nor releases the lock once another worker has replaced it.
	 */
	public function test_renewal_does_not_start_or_release_payment_after_lock_is_replaced(): void {
		$renewal_order    = WC_Helper_Order::create_order();
		$replacement_lock = time() . ':other-worker';
		$request_count    = 0;

		$renewal_order->set_payment_method( 'stripe' );
		$renewal_order->save();

		// The lock changes hands while the source is being prepared.
		$this->wc_gateway_stripe
			->expects( $this->once() )
			->method( 'prepare_order_source' )
			->willReturnCallback(
				function () use ( $renewal_order, $replacement_lock ) {
					$this->replace_payment_lock( $renewal_order, $replacement_lock );

					return (object) [
						'token_id'       => false,
						'customer'       => 'cus_123abc',
						'source'         => 'src_123abc',
						'source_object'  => (object) [
							'type' => WC_Stripe_Payment_Methods::CARD,
						],
						'payment_method' => null,
					];
				}
			);

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( &$request_count ) {
			if ( str_starts_with( $url, 'https://api.stripe.com/v1/' ) ) {
				++$request_count;
				return new WP_Error( 'unexpected_stripe_request', 'No Stripe request was expected.' );
			}

			return $preempt;
		};
		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );
		$current_lock  = $this->read_payment_lock( $renewal_order );
		$this->clear_payment_lock( $renewal_order );

		$this->assertSame( 0, $request_count );
		$this->assertSame( OrderStatus::PENDING, $renewal_order->get_status() );
		$this->assertSame( $replacement_lock, $current_lock );
	}

	/**
	 * Tests that no charge is sent when a wc_stripe_use_default_customer_source listener replaces the lock.
	 */
	public function test_renewal_does_not_start_payment_when_fallback_filter_replaces_lock(): void {
		$renewal_order    = WC_Helper_Order::create_order();
		$replacement_lock = time() . ':other-worker';
		$request_count    = 0;

		$this->mock_prepared_card_source();

		$use_default_source_filter = function ( $use_default_source ) use ( $renewal_order, $replacement_lock ) {
			$this->replace_payment_lock( $renewal_order, $replacement_lock );

			return $use_default_source;
		};

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( &$request_count ) {
			if ( str_starts_with( $url, 'https://api.stripe.com/v1/' ) ) {
				++$request_count;
				return new WP_Error( 'unexpected_stripe_request', 'No Stripe request was expected after the lock changed.' );
			}

			return $preempt;
		};
		$previous_error                     = (object) [
			'type'    => 'invalid_request_error',
			'message' => 'No such source: src_old',
		];

		add_filter( 'wc_stripe_use_default_customer_source', $use_default_source_filter );
		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, $previous_error );
		} finally {
			remove_filter( 'wc_stripe_use_default_customer_source', $use_default_source_filter );
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			$this->clear_payment_lock( $renewal_order );
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );

		$this->assertSame( 0, $request_count );
		$this->assertSame( OrderStatus::PENDING, $renewal_order->get_status() );
	}

	/**
	 * Tests that a successful charge response is not recorded when another worker took the lock during the request.
	 */
	public function test_successful_payment_is_not_recorded_when_lock_is_replaced_during_stripe_request(): void {
		$renewal_order      = WC_Helper_Order::create_order();
		$replacement_lock   = time() . ':other-worker';
		$request_count      = 0;
		$error_hook_count   = 0;
		$success_hook_count = 0;

		$this->mock_prepared_card_source();

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( &$request_count, $renewal_order, $replacement_lock ) {
			if ( 'https://api.stripe.com/v1/payment_intents' !== $url ) {
				return $preempt;
			}

			++$request_count;
			$this->replace_payment_lock( $renewal_order, $replacement_lock );

			return $this->build_mock_response( file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ) );
		};

		$error_hook   = function () use ( &$error_hook_count ) {
			++$error_hook_count;
		};
		$success_hook = function () use ( &$success_hook_count ) {
			++$success_hook_count;
		};
		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );
		add_action( 'wc_gateway_stripe_process_payment_error', $error_hook );
		add_action( 'wc_gateway_stripe_process_payment_charge', $success_hook );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_error', $error_hook );
			remove_action( 'wc_gateway_stripe_process_payment_charge', $success_hook );
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );
		$current_lock  = $this->read_payment_lock( $renewal_order );
		$this->clear_payment_lock( $renewal_order );

		$this->assertSame( 1, $request_count );
		// Stripe may have taken the payment, so the payment error hook must not fire.
		$this->assertSame( 0, $error_hook_count );
		$this->assertSame( 0, $success_hook_count );
		$this->assertSame( OrderStatus::PENDING, $renewal_order->get_status() );
		$this->assertSame( '', $renewal_order->get_transaction_id() );
		$this->assertSame( $replacement_lock, $current_lock );
	}

	/**
	 * Tests that a payment error does not fail the order once another worker has replaced the lock.
	 *
	 * @dataProvider provide_payment_lock_replacement_points
	 *
	 * @param bool $replace_during_request Whether the lock is replaced during the Stripe request rather than by an error listener.
	 */
	public function test_payment_error_does_not_fail_order_after_payment_lock_is_replaced( bool $replace_during_request ): void {
		$renewal_order    = WC_Helper_Order::create_order();
		$replacement_lock = time() . ':other-worker';
		$request_count    = 0;
		$error_hook_count = 0;

		$this->mock_prepared_card_source();

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( &$request_count, $renewal_order, $replacement_lock, $replace_during_request ) {
			if ( 'https://api.stripe.com/v1/payment_intents' !== $url ) {
				return $preempt;
			}

			++$request_count;
			if ( $replace_during_request ) {
				$this->replace_payment_lock( $renewal_order, $replacement_lock );
			}

			return $this->build_mock_response(
				[
					'error' => [
						'type'    => 'card_error',
						'code'    => 'card_declined',
						'message' => 'Mock card declined error',
					],
				],
				400
			);
		};
		$error_hook                         = function () use ( &$error_hook_count, $replace_during_request, $renewal_order, $replacement_lock ) {
			++$error_hook_count;
			if ( ! $replace_during_request ) {
				$this->replace_payment_lock( $renewal_order, $replacement_lock );
			}
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );
		add_action( 'wc_gateway_stripe_process_payment_error', $error_hook, 10, 2 );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_error', $error_hook, 10 );
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );
		$current_lock  = $this->read_payment_lock( $renewal_order );
		$this->clear_payment_lock( $renewal_order );

		$this->assertSame( 1, $request_count );
		$this->assertSame( 1, $error_hook_count );
		$this->assertSame( OrderStatus::PENDING, $renewal_order->get_status() );
		$this->assertSame( $replacement_lock, $current_lock );

		// No status change means no retry, so the order says why the renewal stopped.
		$note_contents = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $renewal_order->get_id() ] ), 'content' );
		$this->assertStringContainsString( 'another attempt to process this payment had started', implode( "\n", $note_contents ) );
	}

	/**
	 * Provides the points at which another worker replaces the lock.
	 *
	 * @return array<string, array{bool}>
	 */
	public function provide_payment_lock_replacement_points(): array {
		return [
			'replaced during the request'   => [ true ],
			'replaced by an error listener' => [ false ],
		];
	}

	/**
	 * Tests that the ownership re-check after a payment error keeps unsaved metadata an error listener added.
	 */
	public function test_payment_error_hook_unsaved_metadata_is_preserved_across_lock_recheck(): void {
		$renewal_order = WC_Helper_Order::create_order();

		$this->mock_prepared_card_source();

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) {
			if ( 'https://api.stripe.com/v1/payment_intents' !== $url ) {
				return $preempt;
			}

			return $this->build_mock_response(
				[
					'error' => [
						'type'    => 'card_error',
						'code'    => 'card_declined',
						'message' => 'Mock card declined error',
					],
				],
				400
			);
		};
		$error_hook                         = function ( $exception, $order ) use ( $renewal_order ) {
			if ( $order->get_id() === $renewal_order->get_id() ) {
				$order->update_meta_data( '_listener_unsaved_meta', 'preserved' );
			}
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );
		add_action( 'wc_gateway_stripe_process_payment_error', $error_hook, 10, 2 );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_error', $error_hook, 10 );
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );

		$this->assertSame( OrderStatus::FAILED, $renewal_order->get_status() );
		$this->assertSame( 'preserved', $renewal_order->get_meta( '_listener_unsaved_meta', true ) );
	}

	/**
	 * Tests that a Radar-blocked renewal does not fail the order when another worker took the lock during the Radar lookup.
	 */
	public function test_radar_lookup_does_not_fail_order_after_payment_lock_is_replaced(): void {
		$renewal_order    = WC_Helper_Order::create_order();
		$replacement_lock = time() . ':other-worker';
		$request_count    = 0;
		$error_hook_count = 0;
		$radar_hook_count = 0;

		$this->mock_prepared_card_source();

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( &$request_count, $renewal_order, $replacement_lock ) {
			if ( 'https://api.stripe.com/v1/payment_intents' === $url ) {
				++$request_count;
				return $this->build_mock_response( file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_radar_blocked.json' ), 402 );
			}

			if ( str_starts_with( $url, 'https://api.stripe.com/v1/charges/' ) ) {
				++$request_count;
				$this->replace_payment_lock( $renewal_order, $replacement_lock );

				return $this->build_mock_response( file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_charge_radar_blocked.json' ) );
			}

			return $preempt;
		};
		$error_hook                         = function () use ( &$error_hook_count ) {
			++$error_hook_count;
		};
		$radar_hook                         = function () use ( &$radar_hook_count ) {
			++$radar_hook_count;
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );
		add_action( 'wc_gateway_stripe_process_payment_error', $error_hook, 10, 2 );
		add_action( 'wc_stripe_subscription_renewal_blocked_by_radar', $radar_hook, 10, 3 );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_error', $error_hook, 10 );
			remove_action( 'wc_stripe_subscription_renewal_blocked_by_radar', $radar_hook, 10 );
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );
		$current_lock  = $this->read_payment_lock( $renewal_order );
		$this->clear_payment_lock( $renewal_order );

		$this->assertSame( 2, $request_count );
		$this->assertSame( 1, $error_hook_count );
		$this->assertSame( 0, $radar_hook_count );
		$this->assertSame( OrderStatus::PENDING, $renewal_order->get_status() );
		$this->assertSame( $replacement_lock, $current_lock );
	}

	/**
	 * Tests that a charge response is not recorded when the lock cannot be renewed before response handling.
	 */
	public function test_renewal_does_not_record_payment_when_response_lease_cannot_be_renewed(): void {
		$renewal_order    = WC_Helper_Order::create_order();
		$error_hook_count = 0;

		$renewal_order->set_payment_method( 'stripe' );
		$renewal_order->save();

		$this->mock_prepared_card_source();

		$real_order_helper = WC_Stripe_Order_Helper::get_instance();
		$order_helper_mock = $this->getMockBuilder( WC_Stripe_Order_Helper::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'renew_order_payment_lock' ] )
			->getMock();
		// Renewing works before the charge, right before the request and before saving the intent, then fails before the response.
		$renewals = 0;
		$order_helper_mock->expects( $this->exactly( 4 ) )
			->method( 'renew_order_payment_lock' )
			->willReturnCallback(
				function ( $order ) use ( $real_order_helper, &$renewals ) {
					return 3 <= $renewals++ ? null : $real_order_helper->renew_order_payment_lock( $order );
				}
			);

		WC_Stripe_Order_Helper::set_instance( $order_helper_mock );

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) {
			if ( 'https://api.stripe.com/v1/payment_intents' !== $url ) {
				return $preempt;
			}

			return $this->build_mock_response( file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ) );
		};
		$error_hook                         = function () use ( &$error_hook_count ) {
			++$error_hook_count;
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );
		add_action( 'wc_gateway_stripe_process_payment_error', $error_hook );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );

			$renewal_order = wc_get_order( $renewal_order->get_id() );
			// Stripe may have taken the payment, so the payment error hook must not fire.
			$this->assertSame( 0, $error_hook_count );
			$this->assertSame( OrderStatus::PENDING, $renewal_order->get_status() );
			$this->assertSame( '', $renewal_order->get_transaction_id() );
			// The payment Stripe accepted is still visible to the merchant.
			$note_contents = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $renewal_order->get_id() ] ), 'content' );
			$this->assertStringContainsString( 'https://dashboard.stripe.com/test/payments/pi_123abc', implode( "\n", $note_contents ) );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_error', $error_hook );
			WC_Stripe_Order_Helper::set_instance( $real_order_helper );
		}
	}

	/**
	 * Tests that a renewal whose saved PaymentIntent already took the payment is not charged again:
	 * a succeeded intent is recorded on the order, one still in progress is left for the webhook,
	 * and one that failed lets the renewal charge.
	 *
	 * @dataProvider provide_saved_renewal_intents
	 *
	 * @param string $intent_status        Status of the PaymentIntent saved on the order.
	 * @param int    $expected_charges     Expected number of new PaymentIntent requests.
	 * @param string $expected_status      Expected renewal order status.
	 * @param string $expected_transaction Expected transaction id.
	 * @param string $expected_note        Text expected in an order note, or empty for none.
	 * @param bool   $charge_lookup_fails  Whether Stripe fails to return the intent's charge.
	 */
	public function test_renewal_is_not_charged_again_when_its_saved_intent_took_the_payment( string $intent_status, int $expected_charges, string $expected_status, string $expected_transaction, string $expected_note, bool $charge_lookup_fails = false ): void {
		$renewal_order = $this->create_renewal_order_with_saved_intent();

		$this->mock_prepared_card_source();

		$saved_intent           = json_decode( file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ), true );
		$saved_intent['status'] = $intent_status;
		$new_charges            = 0;
		if ( $charge_lookup_fails ) {
			// Without embedded charges, the lookup has to fetch the charge from Stripe.
			unset( $saved_intent['charges'] );
			$saved_intent['latest_charge'] = 'ch_unreadable';
		}

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( $saved_intent, &$new_charges ) {
			if ( 0 === strpos( $url, 'https://api.stripe.com/v1/payment_intents/pi_123abc' ) ) {
				return $this->build_mock_response( wp_json_encode( $saved_intent ) );
			}

			if ( 0 === strpos( $url, 'https://api.stripe.com/v1/charges/ch_unreadable' ) ) {
				return $this->build_mock_response(
					wp_json_encode(
						[
							'error' => [
								'type'    => 'api_error',
								'message' => 'Temporary Stripe API error.',
							],
						]
					)
				);
			}

			if ( 'https://api.stripe.com/v1/payment_intents' !== $url ) {
				return $preempt;
			}

			++$new_charges;
			return $this->build_mock_response( file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ) );
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );
		// Keep the Level 3 fallback out of the request count.
		set_transient( 'wc_stripe_level3_not_allowed', true, MINUTE_IN_SECONDS );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			delete_transient( 'wc_stripe_level3_not_allowed' );
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );
		$note_contents = implode( "\n", wp_list_pluck( wc_get_order_notes( [ 'order_id' => $renewal_order->get_id() ] ), 'content' ) );

		$this->assertSame( $expected_charges, $new_charges );
		$this->assertSame( $expected_status, $renewal_order->get_status() );
		$this->assertSame( $expected_transaction, $renewal_order->get_transaction_id() );
		if ( '' !== $expected_note ) {
			$this->assertStringContainsString( $expected_note, $note_contents );
			$this->assertStringContainsString( 'https://dashboard.stripe.com/test/payments/pi_123abc', $note_contents );
		}
	}

	/**
	 * Provides saved PaymentIntent statuses and how the renewal should treat them.
	 *
	 * @return array<string, array{0: string, 1: int, 2: string, 3: string, 4: string, 5?: bool}>
	 */
	public function provide_saved_renewal_intents(): array {
		return [
			'unreadable charge is not charged' => [ WC_Stripe_Intent_Status::SUCCEEDED, 0, OrderStatus::PENDING, '', 'its details could not be read', true ],
			'succeeded is recorded'            => [ WC_Stripe_Intent_Status::SUCCEEDED, 0, OrderStatus::PROCESSING, 'ch_123abc', 'recorded instead of charging the customer again' ],
			'processing is left to Stripe'     => [ WC_Stripe_Intent_Status::PROCESSING, 0, OrderStatus::PENDING, '', 'is still in progress in Stripe' ],
			'failed intent is charged'         => [ WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD, 1, OrderStatus::PROCESSING, 'ch_123abc', '' ],
		];
	}

	/**
	 * Runs a renewal against a saved PaymentIntent and reports what it did.
	 *
	 * @param WC_Order      $renewal_order   The order instance the renewal is given.
	 * @param array         $intent_response Response body for the saved PaymentIntent lookup.
	 * @param int           $intent_code     HTTP status code for the saved PaymentIntent lookup.
	 * @param callable|null $on_intent_read  Runs while the saved PaymentIntent is being read.
	 * @param callable|null $on_new_charge   Runs while a new PaymentIntent is being created.
	 * @return array{new_charges: int, charge_hooks: int, notes: string, order: WC_Order}
	 */
	private function run_renewal_with_saved_intent( WC_Order $renewal_order, array $intent_response, int $intent_code = 200, ?callable $on_intent_read = null, ?callable $on_new_charge = null ): array {
		$new_charges  = 0;
		$charge_hooks = 0;

		$this->mock_prepared_card_source();

		$http_callback = function ( $preempt, $request_args, $url ) use ( $intent_response, $intent_code, $on_intent_read, $on_new_charge, &$new_charges ) {
			if ( 0 === strpos( $url, 'https://api.stripe.com/v1/payment_intents/' ) ) {
				if ( $on_intent_read ) {
					$on_intent_read();
				}
				return $this->build_mock_response( $intent_response, $intent_code );
			}

			if ( 'https://api.stripe.com/v1/payment_intents' !== $url ) {
				return $preempt;
			}

			++$new_charges;
			if ( $on_new_charge ) {
				$on_new_charge();
			}
			return $this->build_mock_response( file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ) );
		};
		$charge_hook   = function () use ( &$charge_hooks ) {
			++$charge_hooks;
		};

		add_filter( 'pre_http_request', $http_callback, 10, 3 );
		add_action( 'wc_gateway_stripe_process_payment_charge', $charge_hook );
		// Keep the Level 3 fallback out of the request count.
		set_transient( 'wc_stripe_level3_not_allowed', true, MINUTE_IN_SECONDS );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $http_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_charge', $charge_hook );
			delete_transient( 'wc_stripe_level3_not_allowed' );
		}

		return [
			'new_charges'  => $new_charges,
			'charge_hooks' => $charge_hooks,
			'notes'        => implode( "\n", wp_list_pluck( wc_get_order_notes( [ 'order_id' => $renewal_order->get_id() ] ), 'content' ) ),
			'order'        => wc_get_order( $renewal_order->get_id() ),
		];
	}

	/**
	 * Tests that a renewal given an order loaded before another worker paid finds that worker's PaymentIntent.
	 *
	 * @dataProvider provide_whether_first_payment_was_recorded
	 *
	 * @param bool $recorded              Whether the other worker also recorded its payment on the order.
	 * @param int  $expected_charge_hooks How often this renewal should run the charge hook.
	 */
	public function test_renewal_with_stale_order_finds_payment_saved_by_another_worker( bool $recorded, int $expected_charge_hooks ): void {
		$order = $this->create_renewal_order_with_saved_intent( '' );

		$stale_order  = wc_get_order( $order->get_id() );
		$other_worker = wc_get_order( $order->get_id() );
		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $other_worker, 'pi_123abc' );
		$other_worker->save();
		if ( $recorded ) {
			$other_worker->payment_complete( 'ch_123abc' );
		}

		$result = $this->run_renewal_with_saved_intent(
			$stale_order,
			json_decode( file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ), true )
		);

		$this->assertSame( 0, $result['new_charges'] );
		$this->assertSame( $expected_charge_hooks, $result['charge_hooks'] );
		$this->assertSame( OrderStatus::PROCESSING, $result['order']->get_status() );
		$this->assertSame( 'ch_123abc', $result['order']->get_transaction_id() );
	}

	/**
	 * Provides whether the first worker recorded its payment.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function provide_whether_first_payment_was_recorded(): array {
		return [
			'only the intent was saved' => [ false, 1 ],
			'payment was recorded'      => [ true, 0 ],
		];
	}

	/**
	 * Tests that a renewal charges again only when Stripe says the saved PaymentIntent does not exist.
	 *
	 * @dataProvider provide_failed_saved_intent_lookups
	 *
	 * @param int    $code             HTTP status code of the lookup.
	 * @param array  $error            Stripe error returned by the lookup.
	 * @param int    $expected_charges Expected number of new charges.
	 * @param string $expected_status  Expected order status.
	 */
	public function test_renewal_is_not_charged_when_its_saved_intent_cannot_be_read( int $code, array $error, int $expected_charges, string $expected_status ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, 'pi_saved' );
		$order->save();

		$result = $this->run_renewal_with_saved_intent( $order, [ 'error' => $error ], $code );

		$this->assertSame( $expected_charges, $result['new_charges'] );
		$this->assertSame( $expected_status, $result['order']->get_status() );
		if ( 0 === $expected_charges ) {
			$this->assertStringContainsString( 'its earlier payment pi_saved could not be read', $result['notes'] );
		}
	}

	/**
	 * Provides failed lookups of a saved PaymentIntent.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public function provide_failed_saved_intent_lookups(): array {
		return [
			'rate limited'          => [
				429,
				[
					'type'    => 'invalid_request_error',
					'code'    => 'rate_limit',
					'message' => 'Too many requests.',
				],
				0,
				OrderStatus::FAILED,
			],
			'intent does not exist' => [
				404,
				[
					'type'    => 'invalid_request_error',
					'code'    => 'resource_missing',
					'message' => 'No such payment_intent.',
				],
				1,
				OrderStatus::PROCESSING,
			],
		];
	}

	/**
	 * Tests that a saved payment is not recorded once another worker owns the lock.
	 */
	public function test_saved_payment_is_not_recorded_when_lock_is_replaced_during_its_lookup(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, 'pi_123abc' );
		$order->save();
		$replacement_lock = time() . ':other-worker';

		$result       = $this->run_renewal_with_saved_intent(
			$order,
			json_decode( file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ), true ),
			200,
			function () use ( $order, $replacement_lock ) {
				$this->replace_payment_lock( $order, $replacement_lock );
			}
		);
		$current_lock = $this->read_payment_lock( $result['order'] );
		$this->clear_payment_lock( $order );

		$this->assertSame( 0, $result['new_charges'] );
		$this->assertSame( 0, $result['charge_hooks'] );
		$this->assertSame( OrderStatus::PENDING, $result['order']->get_status() );
		$this->assertSame( '', $result['order']->get_transaction_id() );
		$this->assertStringContainsString( 'the result was not saved to this order', $result['notes'] );
		$this->assertSame( $replacement_lock, $current_lock );
	}

	/**
	 * Tests which PaymentIntent stays on the order when the lock is taken over during the Stripe request.
	 *
	 * @dataProvider provide_new_owner_intents
	 *
	 * @param string $earlier_intent   Failed intent already on the order, or an empty string.
	 * @param string $new_owner_intent Intent the new owner saves, or an empty string when it saved none.
	 * @param bool   $new_owner_done   Whether the new owner has released the lock again.
	 * @param string $expected_intent  Intent expected on the order afterwards, or an empty string for none.
	 * @param string $expected_status  Order status expected afterwards.
	 */
	public function test_takeover_during_stripe_request_keeps_the_new_owners_intent( string $earlier_intent, string $new_owner_intent, bool $new_owner_done, string $expected_intent, string $expected_status ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		if ( '' !== $earlier_intent ) {
			WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, $earlier_intent );
		}
		$order->save();
		$replacement_lock = time() . ':other-worker';

		$result = $this->run_renewal_with_saved_intent(
			$order,
			[
				'id'     => $earlier_intent,
				'object' => 'payment_intent',
				'status' => WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD,
			],
			200,
			null,
			function () use ( $order, $replacement_lock, $new_owner_intent, $new_owner_done ) {
				$this->replace_payment_lock( $order, $replacement_lock );
				if ( '' !== $new_owner_intent ) {
					$new_owner = wc_get_order( $order->get_id() );
					WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $new_owner, $new_owner_intent );
					$new_owner->save();
				}
				if ( $new_owner_done ) {
					$this->clear_payment_lock( $order );
				}
			}
		);
		$this->clear_payment_lock( $order );

		$this->assertSame( 1, $result['new_charges'] );
		$this->assertSame( '' === $expected_intent ? [] : [ $expected_intent ], array_values( wp_list_pluck( $result['order']->get_meta( '_stripe_intent_id', false ), 'value' ) ) );
		$this->assertSame( $expected_status, $result['order']->get_status() );
		// A payment that was not saved stays noted, so that the next renewal looks for it.
		$this->assertCount( 'pi_123abc' === $expected_intent ? 0 : 1, $result['order']->get_meta( '_stripe_unconfirmed_payment', false ) );
	}

	/**
	 * Provides the PaymentIntent a new lock owner has saved.
	 *
	 * @return array<string, array{string, string, bool, string, string}>
	 */
	public function provide_new_owner_intents(): array {
		return [
			'new owner saved the first intent'     => [ '', 'pi_new_owner', false, 'pi_new_owner', OrderStatus::PENDING ],
			'new owner replaced an earlier intent' => [ 'pi_earlier', 'pi_new_owner', false, 'pi_new_owner', OrderStatus::PENDING ],
			'new owner has saved none yet'         => [ '', '', false, '', OrderStatus::PENDING ],
			'new owner saved none, one had failed' => [ 'pi_earlier', '', false, '', OrderStatus::PENDING ],
			'new owner saved one and is done'      => [ 'pi_earlier', 'pi_new_owner', true, 'pi_new_owner', OrderStatus::PENDING ],
			'new owner saved none and is done'     => [ 'pi_earlier', '', true, 'pi_123abc', OrderStatus::PROCESSING ],
		];
	}

	/**
	 * Tests that no charge is sent when a filter on the request itself lets another worker take the lock.
	 *
	 * @dataProvider provide_request_filters
	 *
	 * @param string $filter Filter that runs while the charge request is being built.
	 */
	public function test_renewal_is_not_charged_when_a_request_filter_loses_the_lock( string $filter ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->save();
		$replacement_lock = time() . ':other-worker';
		$error_hooks      = 0;

		$lose_lock  = function ( $request ) use ( $order, $replacement_lock ) {
			$this->replace_payment_lock( $order, $replacement_lock );
			return $request;
		};
		$error_hook = function () use ( &$error_hooks ) {
			++$error_hooks;
		};
		add_filter( $filter, $lose_lock );
		add_action( 'wc_gateway_stripe_process_payment_error', $error_hook );

		try {
			$result = $this->run_renewal_with_saved_intent( $order, [] );
		} finally {
			remove_filter( $filter, $lose_lock );
			remove_action( 'wc_gateway_stripe_process_payment_error', $error_hook );
			$current_lock = $this->read_payment_lock( $order );
			$this->clear_payment_lock( $order );
		}

		$this->assertSame( 0, $result['new_charges'] );
		$this->assertSame( 0, $error_hooks );
		$this->assertSame( OrderStatus::PENDING, $result['order']->get_status() );
		$this->assertStringContainsString( 'was not charged because another attempt', $result['notes'] );
		$this->assertSame( $replacement_lock, $current_lock );
	}

	/**
	 * Provides filters that run third-party code while the charge request is being built.
	 *
	 * @return array<string, array{string}>
	 */
	public function provide_request_filters(): array {
		return [
			'create intent filter' => [ 'wc_stripe_generate_create_intent_request' ],
			'API body filter'      => [ 'wc_stripe_request_body' ],
		];
	}

	/**
	 * Tests that a charge Stripe never answered is not reported as failed, or sent again, once another worker has the lock.
	 */
	public function test_unanswered_charge_is_not_reported_failed_after_a_takeover(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->save();
		$this->mock_prepared_card_source();
		$requests    = 0;
		$error_hooks = 0;

		$http_callback = function ( $preempt, $request_args, $url ) use ( $order, &$requests ) {
			if ( 'https://api.stripe.com/v1/payment_intents' !== $url ) {
				return $preempt;
			}
			++$requests;
			$this->replace_payment_lock( $order, time() . ':other-worker' );
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		};
		$error_hook    = function () use ( &$error_hooks ) {
			++$error_hooks;
		};
		add_filter( 'pre_http_request', $http_callback, 10, 3 );
		add_action( 'wc_gateway_stripe_process_payment_error', $error_hook );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $http_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_error', $error_hook );
			$this->clear_payment_lock( $order );
			WC_Stripe_API_Outage_Status::record_success();
		}

		$notes = implode( "\n", wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ) );
		$this->assertSame( 1, $requests );
		$this->assertSame( 0, $error_hooks );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $order->get_id() )->get_status() );
		$this->assertStringContainsString( 'we do not know whether this renewal payment went through', $notes );
	}

	/**
	 * Tests that the lock is renewed between a slow error listener and marking the order failed.
	 */
	public function test_renewal_renews_the_lock_before_recording_a_failure(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->save();
		$this->mock_prepared_card_source();
		$lock_in_listener = '';
		$lock_when_failed = '';

		$http_callback = function ( $preempt, $request_args, $url ) {
			return 'https://api.stripe.com/v1/payment_intents' !== $url ? $preempt : $this->build_mock_response(
				[
					'error' => [
						'type'    => 'card_error',
						'code'    => 'card_declined',
						'message' => 'Mock card declined error',
					],
				],
				400
			);
		};
		$listener      = function () use ( $order, &$lock_in_listener ) {
			$lock_in_listener = $this->read_payment_lock( $order );
		};
		$failed        = function () use ( $order, &$lock_when_failed ) {
			$lock_when_failed = $this->read_payment_lock( $order );
		};
		add_filter( 'pre_http_request', $http_callback, 10, 3 );
		add_action( 'wc_gateway_stripe_process_payment_error', $listener );
		add_action( 'woocommerce_order_status_failed', $failed );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $http_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_error', $listener );
			remove_action( 'woocommerce_order_status_failed', $failed );
		}

		$this->assertNotEmpty( $lock_in_listener );
		$this->assertNotEmpty( $lock_when_failed );
		$this->assertNotSame( $lock_in_listener, $lock_when_failed );
	}

	/**
	 * Tests that a renewal Stripe already charged is not marked failed when the payment cannot be recorded.
	 */
	public function test_paid_renewal_is_not_failed_when_its_payment_cannot_be_recorded(): void {
		$order       = $this->create_renewal_order_with_saved_intent();
		$error_hooks = 0;
		$error_hook  = function () use ( &$error_hooks ) {
			++$error_hooks;
		};
		add_action( 'wc_gateway_stripe_process_payment_error', $error_hook );

		// An earlier settlement of the same charge died and left its lock behind.
		$transaction_lock = 'wc_stripe_transaction_lock_ch_123abc';
		$owner            = WC_Stripe_Option_Lock::acquire( $transaction_lock, 5 * MINUTE_IN_SECONDS );

		try {
			$result = $this->run_renewal_with_saved_intent(
				$order,
				json_decode( file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ), true )
			);
		} finally {
			WC_Stripe_Option_Lock::release( $transaction_lock, (string) $owner );
			remove_action( 'wc_gateway_stripe_process_payment_error', $error_hook );
		}

		$this->assertIsString( $owner );
		$this->assertSame( 0, $result['new_charges'] );
		$this->assertSame( 0, $error_hooks );
		$this->assertSame( OrderStatus::PENDING, $result['order']->get_status() );
		$this->assertStringContainsString( 'could not be recorded on this order', $result['notes'] );
		$this->assertStringNotContainsString( 'recorded instead of charging', $result['notes'] );
	}

	/**
	 * Tests that the renewed lock, not the original one, is released when response handling throws.
	 */
	public function test_renewal_releases_renewed_lock_when_response_processing_throws(): void {
		$renewal_order       = WC_Helper_Order::create_order();
		$lock_during_request = null;
		$renewed_lock        = null;
		$caught              = null;

		$renewal_order->set_payment_method( 'stripe' );
		$renewal_order->save();

		$this->mock_prepared_card_source();

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( $renewal_order, &$lock_during_request ) {
			if ( 'https://api.stripe.com/v1/payment_intents' !== $url ) {
				return $preempt;
			}

			$lock_during_request = $this->read_payment_lock( $renewal_order );

			return $this->build_mock_response( file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ) );
		};

		$throw_during_processing = function () use ( $renewal_order, &$renewed_lock ) {
			$renewed_lock = $this->read_payment_lock( $renewal_order );
			throw new RuntimeException( 'Response-processing listener failed.' );
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );
		add_action( 'wc_gateway_stripe_process_payment_charge', $throw_during_processing );

		try {
			try {
				$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
			} catch ( Throwable $e ) {
				$caught = $e;
			}

			$this->assertInstanceOf( RuntimeException::class, $caught );
			$this->assertNotEmpty( $lock_during_request );
			$this->assertNotEmpty( $renewed_lock );
			$this->assertNotSame( $lock_during_request, $renewed_lock );
			$this->assertSame( '', $this->read_payment_lock( $renewal_order ) );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_charge', $throw_during_processing );
		}
	}

	public function test_renewal_sepa_success_processes_charge_response() {
		$renewal_order         = WC_Helper_Order::create_order();
		$customer              = 'cus_123abc';
		$source                = 'src_123abc';
		$charges_api           = 'https://api.stripe.com/v1/charges';
		$requested             = [];
		$lock_during_request   = null;
		$processing_started_at = time();

		$renewal_order->set_payment_method( 'stripe_sepa' );
		$renewal_order->save();

		$this->wc_gateway_stripe->id = 'stripe_sepa';

		$this->wc_gateway_stripe
			->expects( $this->any() )
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => $customer,
					'source'         => $source,
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::SEPA,
					],
					'payment_method' => null,
				]
			);

		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( $charges_api, &$requested, $renewal_order, $order_helper, &$lock_during_request ) {
			if ( ! str_starts_with( $url, $charges_api ) ) {
				return $preempt;
			}

			$requested[]         = $url;
			$lock_during_request = $order_helper->get_order_existing_payment_lock( wc_get_order( $renewal_order->get_id() ) );

			return [
				'headers'  => [],
				'body'     => wp_json_encode(
					[
						'id'                     => 'ch_123abc',
						'object'                 => 'charge',
						'captured'               => true,
						'paid'                   => true,
						'status'                 => 'succeeded',
						'currency'               => strtolower( $renewal_order->get_currency() ),
						'payment_method_details' => [
							'type' => WC_Stripe_Payment_Methods::SEPA,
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

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
		}

		// The gateway stamps the lock while processing, so the ceiling is the clock after the call, not before it.
		$processing_finished_at = time();

		$renewal_order = wc_get_order( $renewal_order->get_id() );

		$this->assertNotEmpty( $requested );
		$this->assertGreaterThan( $processing_started_at, (int) $lock_during_request );
		$this->assertLessThanOrEqual( $processing_finished_at + 5 * MINUTE_IN_SECONDS, (int) $lock_during_request );
		$this->assertSame( OrderStatus::PROCESSING, $renewal_order->get_status() );
		$this->assertEmpty( $order_helper->get_order_existing_payment_lock( $renewal_order ) );
	}

	/**
	 * Tests that a SEPA response that is a list is not recorded as a charge.
	 */
	public function test_renewal_rejects_list_shaped_sepa_response(): void {
		$renewal_order          = WC_Helper_Order::create_order();
		$processed_charge_count = 0;
		$caught                 = null;

		$renewal_order->set_payment_method( 'stripe_sepa' );
		$renewal_order->save();

		$this->wc_gateway_stripe->id = 'stripe_sepa';
		$this->wc_gateway_stripe
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => 'cus_123abc',
					'source'         => 'src_123abc',
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::SEPA,
					],
					'payment_method' => null,
				]
			);

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) {
			if ( ! str_starts_with( $url, 'https://api.stripe.com/v1/charges' ) ) {
				return $preempt;
			}

			return [
				'headers'  => [],
				'body'     => wp_json_encode( [] ),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};
		$capture_processed_charge           = function () use ( &$processed_charge_count ) {
			++$processed_charge_count;
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );
		add_action( 'wc_gateway_stripe_process_payment_charge', $capture_processed_charge );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} catch ( \Throwable $e ) {
			$caught = $e;
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_charge', $capture_processed_charge );
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );

		$this->assertNull( $caught, 'A malformed Stripe response should be rejected without leaking an error from process_response().' );
		$this->assertSame( 0, $processed_charge_count );
		$this->assertSame( OrderStatus::FAILED, $renewal_order->get_status() );
		$this->assertSame( '', $renewal_order->get_transaction_id() );
		$this->assertEmpty( WC_Stripe_Order_Helper::get_instance()->get_order_existing_payment_lock( $renewal_order ) );
	}

	/**
	 * Tests that a paid renewal with no readable charge gets a note and is not reported as failed.
	 *
	 * @dataProvider provide_succeeded_intents_without_a_readable_charge
	 *
	 * @param string|null $latest_charge The intent's latest_charge, or null for none.
	 */
	public function test_renewal_stops_when_succeeded_intent_has_no_charge( ?string $latest_charge ): void {
		$renewal_order          = WC_Helper_Order::create_order();
		$processed_charge_count = 0;
		$error_hook_count       = 0;

		$renewal_order->set_payment_method( 'stripe' );
		$renewal_order->save();

		$this->wc_gateway_stripe
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => 'cus_123abc',
					'source'         => 'src_123abc',
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		$intent_response                    = json_decode( file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ), true );
		$intent_response['charges']['data'] = [];
		unset( $intent_response['latest_charge'] );
		if ( null !== $latest_charge ) {
			$intent_response['latest_charge'] = $latest_charge;
		}

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( $intent_response ) {
			if ( 0 === strpos( $url, 'https://api.stripe.com/v1/charges/' ) ) {
				return [
					'headers'  => [],
					'body'     => wp_json_encode(
						[
							'error' => [
								'type'    => 'invalid_request_error',
								'message' => 'No such charge.',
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
			}

			if ( 'https://api.stripe.com/v1/payment_intents' !== $url ) {
				return $preempt;
			}

			return [
				'headers'  => [],
				'body'     => wp_json_encode( $intent_response ),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};
		$capture_processed_charge           = function () use ( &$processed_charge_count ) {
			++$processed_charge_count;
		};
		$error_hook                         = function () use ( &$error_hook_count ) {
			++$error_hook_count;
		};

		$previous_logger = WC_Stripe_Logger::$logger;
		$logged_errors   = [];
		$logger          = $this->getMockBuilder( WC_Logger::class )->disableOriginalConstructor()->getMock();
		$logger->method( 'error' )->willReturnCallback(
			function ( $message ) use ( &$logged_errors ) {
				$logged_errors[] = (string) $message;
			}
		);
		WC_Stripe_Logger::$logger = $logger;

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );
		add_action( 'wc_gateway_stripe_process_payment_charge', $capture_processed_charge );
		add_action( 'wc_gateway_stripe_process_payment_error', $error_hook );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_charge', $capture_processed_charge );
			remove_action( 'wc_gateway_stripe_process_payment_error', $error_hook );
			WC_Stripe_Logger::$logger = $previous_logger;
		}

		// The intent carries its client secret, so it must not reach the log.
		$this->assertStringNotContainsString( 'pi_123abc_secret_123abc', implode( "\n", $logged_errors ) );

		$renewal_order = wc_get_order( $renewal_order->get_id() );

		$note_contents = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $renewal_order->get_id() ] ), 'content' );

		// A PaymentIntent must not be recorded as a charge; the merchant gets a note instead.
		$this->assertSame( 0, $processed_charge_count );
		// Stripe reported success, so listeners must not be told the payment failed.
		$this->assertSame( 0, $error_hook_count );
		$this->assertSame( '', $renewal_order->get_transaction_id() );
		$this->assertSame( OrderStatus::PENDING, $renewal_order->get_status() );
		$this->assertStringContainsString( 'its details could not be read', implode( "\n", $note_contents ) );
		// The note links the intent so the merchant can find the payment.
		$this->assertStringContainsString( 'https://dashboard.stripe.com/test/payments/pi_123abc', implode( "\n", $note_contents ) );
	}

	/**
	 * Provides succeeded intents whose charge is missing or cannot be read.
	 *
	 * @return array<string, array{string|null}>
	 */
	public function provide_succeeded_intents_without_a_readable_charge(): array {
		return [
			'no charge at all'           => [ null ],
			'charge cannot be looked up' => [ 'ch_missing' ],
		];
	}

	/**
	 * Tests that a response object that is not a Stripe Charge is never passed to process_response().
	 */
	public function test_renewal_rejects_non_charge_object_response(): void {
		$renewal_order          = WC_Helper_Order::create_order();
		$processed_charge_count = 0;

		$renewal_order->set_payment_method( 'stripe_sepa' );
		$renewal_order->save();

		$this->wc_gateway_stripe->id = 'stripe_sepa';
		$this->wc_gateway_stripe
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => 'cus_123abc',
					'source'         => 'src_123abc',
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::SEPA,
					],
					'payment_method' => null,
				]
			);

		// Has an id, but is not a charge.
		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) {
			if ( ! str_starts_with( $url, 'https://api.stripe.com/v1/charges' ) ) {
				return $preempt;
			}

			return [
				'headers'  => [],
				'body'     => wp_json_encode(
					[
						'id'     => 'pi_123abc',
						'object' => 'payment_intent',
						'status' => 'succeeded',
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
		$capture_processed_charge           = function () use ( &$processed_charge_count ) {
			++$processed_charge_count;
		};

		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );
		add_action( 'wc_gateway_stripe_process_payment_charge', $capture_processed_charge );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_charge', $capture_processed_charge );
		}

		$renewal_order = wc_get_order( $renewal_order->get_id() );

		$this->assertSame( 0, $processed_charge_count );
		$this->assertSame( OrderStatus::FAILED, $renewal_order->get_status() );
		$this->assertSame( '', $renewal_order->get_transaction_id() );
		$this->assertEmpty( WC_Stripe_Order_Helper::get_instance()->get_order_existing_payment_lock( $renewal_order ) );
		// The merchant sees why the renewal failed.
		$note_contents = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $renewal_order->get_id() ] ), 'content' );
		$this->assertStringContainsString( 'Stripe did not return a charge', implode( "\n", $note_contents ) );
	}

	private function set_gateway_retry_interval( $retry_interval ) {
		$reflection = new ReflectionProperty( WC_Stripe_Payment_Gateway::class, 'retry_interval' );
		$reflection->setAccessible( true );
		$reflection->setValue( $this->wc_gateway_stripe, $retry_interval );
	}

	/**
	 * Verifies that exactly one captured error log entry contains the given text and context values.
	 *
	 * @param array  $logged_errors    Entries captured from the mocked logger, each with 'message' and 'context' keys.
	 * @param string $expected_message Text the log message must contain.
	 * @param array  $expected_context Context keys and the values the matching entry must carry for them.
	 */
	private function verify_error_logged_once( array $logged_errors, string $expected_message, array $expected_context = [] ): void {
		$matching_errors = array_values(
			array_filter(
				$logged_errors,
				function ( $entry ) use ( $expected_message ) {
					return str_contains( $entry['message'], $expected_message );
				}
			)
		);

		$this->assertCount( 1, $matching_errors, sprintf( 'Expected exactly one error log entry containing "%s".', $expected_message ) );

		foreach ( $expected_context as $key => $value ) {
			$this->assertArrayHasKey( $key, $matching_errors[0]['context'] );
			$this->assertSame( $value, $matching_errors[0]['context'][ $key ] );
		}
	}

	/**
	 * Verifies the order notes contain the given text the expected number of times.
	 *
	 * @param int    $order_id       The order whose notes to check.
	 * @param string $expected_text  Text the note must contain.
	 * @param int    $expected_count How many notes are expected to match.
	 */
	private function verify_expected_order_notes( int $order_id, string $expected_text, int $expected_count ): void {
		$matching_notes = array_filter(
			wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order_id ] ), 'content' ),
			function ( $content ) use ( $expected_text ) {
				return str_contains( $content, $expected_text );
			}
		);

		$this->assertCount( $expected_count, $matching_notes, sprintf( 'Expected %d order note(s) containing "%s".', $expected_count, $expected_text ) );
	}

	/**
	 * Overall this test works like this:
	 *
	 * 1. Several things are set up or mocked.
	 * 2. A function that will mock an HTTP response for the payment_intents is created.
	 * 3. That same function has some assertions about the things we send to the
	 * payments_intents endpoint.
	 * 4. The function under test - `process_subscription_payment` - is called.
	 * 5. More assertions are made.
	 */
	public function test_renewal_authorization_required() {
		// Arrange: Some variables we'll use later.
		$renewal_order                 = WC_Helper_Order::create_order();
		$amount                        = 20;
		$stripe_amount                 = WC_Stripe_Helper::get_stripe_amount( $amount );
		$currency                      = strtolower( $renewal_order->get_currency() );
		$customer                      = 'cus_123abc';
		$source                        = 'src_123abc';
		$should_retry                  = false;
		$previous_error                = false;
		$payments_intents_api_endpoint = 'https://api.stripe.com/v1/payment_intents';
		$urls_used                     = [];

		// Arrange: Mock prepare_order_source() so that we have a customer and source.
		$this->wc_gateway_stripe
			->expects( $this->any() )
			->method( 'prepare_order_source' )
			->will(
				$this->returnValue(
					(object) [
						'token_id'       => false,
						'customer'       => $customer,
						'source'         => $source,
						'source_object'  => (object) [
							'type' => WC_Stripe_Payment_Methods::CARD,
						],
						'payment_method' => null,
					]
				)
			);

		// Arrange: Add filter that will return a mocked HTTP response for the payment_intent call.
		$pre_http_request_response_callback = function (
			$preempt,
			$request_args,
			$url
		) use (
			$renewal_order,
			$stripe_amount,
			$currency,
			$customer,
			$source,
			$payments_intents_api_endpoint,
			&$urls_used
		) {
			// Add all urls to array so we can later make assertions about which endpoints were used.
			array_push( $urls_used, $url );

			// Continue without mocking the request if it's not the endpoint we care about.
			if ( $payments_intents_api_endpoint !== $url ) {
				return false;
			}

			// Arrange: return dummy content as the response.
			return [
				'headers'  => [],
				// Too bad we aren't dynamically setting things 'cus_123abc' when using this file.
				'body'     => file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_authentication_required.json' ),
				'response' => [
					'code'    => 402,
					'message' => 'Payment Required',
				],
				'cookies'  => [],
				'filename' => null,
			];
		};
		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		// Arrange: Make sure to check that an action we care about was called
		// by hooking into it.
		$mock_action_process_payment = new MockAction();
		add_action(
			'wc_gateway_stripe_process_payment_authentication_required',
			[ &$mock_action_process_payment, 'action' ]
		);

		// Act: call process_subscription_payment().
		// We need to use `wc_gateway_stripe` here because we mocked this class earlier.
		$result = $this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, $should_retry, $previous_error );

		// Assert: nothing was returned.
		$this->assertEquals( $result, null );

		// Assert that we saved the payment intent to the order.
		$order_id             = $renewal_order->get_id();
		$order                = wc_get_order( $order_id );
		$order_data           = WC_Stripe_Order_Helper::get_instance()->get_stripe_intent_id( $order );
		$order_transaction_id = $order->get_transaction_id();

		// Intent was saved to order even though there was an error in the response body.
		$this->assertEquals( $order_data, 'pi_123abc' );

		// Transaction ID was saved to order.
		$this->assertEquals( $order_transaction_id, 'ch_123abc' );

		// Assert: the order was marked as failed.
		$this->assertEquals( $order->get_status(), OrderStatus::FAILED );

		// Assert: called payment intents.
		$this->assertTrue( in_array( $payments_intents_api_endpoint, $urls_used ) );

		// Assert: Our hook was called once.
		$this->assertEquals( 1, $mock_action_process_payment->get_call_count() );

		// Assert: Only our hook was called.
		$this->assertEquals( [ 'wc_gateway_stripe_process_payment_authentication_required' ], $mock_action_process_payment->get_tags() );

		// Clean up.
		remove_filter( 'pre_http_request', [ $this, 'pre_http_request_response_success' ] );
	}

	/**
	 * Tests that the customer is still asked to authenticate when the charge cannot be read.
	 *
	 * @dataProvider provide_authentication_required_responses_without_a_readable_charge
	 *
	 * @param mixed $latest_charge           The intent's latest_charge value.
	 * @param array $charge_lookup_responses Responses returned, in order, for charge lookups.
	 */
	public function test_renewal_authorization_required_without_a_readable_charge( $latest_charge, array $charge_lookup_responses ): void {
		$payments_intents_api_endpoint = 'https://api.stripe.com/v1/payment_intents';
		$charges_api_base              = 'https://api.stripe.com/v1/charges/';
		$renewal_order                 = WC_Helper_Order::create_order();
		$renewal_order->set_transaction_id( 'ch_previous' );
		$renewal_order->save();

		$this->wc_gateway_stripe
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => 'cus_123abc',
					'source'         => 'src_123abc',
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		$body = json_decode( file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_authentication_required.json' ), true );
		unset( $body['error']['charge'], $body['error']['payment_intent']['charges'] );
		$body['error']['payment_intent']['latest_charge'] = $latest_charge;

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( $payments_intents_api_endpoint, $charges_api_base, $body, &$charge_lookup_responses ) {
			if ( $payments_intents_api_endpoint === $url ) {
				return [
					'headers'  => [],
					'body'     => wp_json_encode( $body ),
					'response' => [
						'code'    => 402,
						'message' => 'Payment Required',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}

			if ( 0 === strpos( $url, $charges_api_base ) ) {
				return array_shift( $charge_lookup_responses ) ?? $preempt;
			}

			return $preempt;
		};

		$mock_action_process_payment = new MockAction();
		add_action( 'wc_gateway_stripe_process_payment_authentication_required', [ &$mock_action_process_payment, 'action' ] );
		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_authentication_required', [ &$mock_action_process_payment, 'action' ] );
		}

		$order         = wc_get_order( $renewal_order->get_id() );
		$note_contents = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $renewal_order->get_id() ] ), 'content' );

		$this->assertSame( 1, $mock_action_process_payment->get_call_count() );
		$this->assertSame( OrderStatus::FAILED, $order->get_status() );
		$this->assertSame( 'ch_previous', $order->get_transaction_id() );
		$this->assertStringContainsString( 'Stripe payment awaiting authentication by user.', implode( "\n", $note_contents ) );
	}

	/**
	 * Provides authentication-required responses whose charge cannot be read.
	 *
	 * @return array<string, array{mixed, array}>
	 */
	public function provide_authentication_required_responses_without_a_readable_charge(): array {
		$charge_response = [
			'headers'  => [],
			'body'     => wp_json_encode(
				[
					'id'     => 'ch_123abc',
					'object' => 'charge',
				]
			),
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
			'filename' => null,
		];
		$error_response  = [
			'headers'  => [],
			'body'     => wp_json_encode(
				[
					'error' => [
						'type'    => 'invalid_request_error',
						'message' => 'No such charge.',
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

		// Saving the intent reads the charge first; the renewal code reads it again.
		return [
			'response has no charge'     => [ null, [] ],
			'first charge lookup fails'  => [ 'ch_123abc', [ $error_response, $error_response ] ],
			'second charge lookup fails' => [ 'ch_123abc', [ $charge_response, $error_response ] ],
		];
	}

	/**
	 * Tests that a repeated attempt still asks for authentication when the charge cannot be read.
	 */
	public function test_renewal_repeated_attempt_after_authentication_required_without_charge(): void {
		$renewal_order    = WC_Helper_Order::create_order();
		$intent_url       = 'https://api.stripe.com/v1/payment_intents/pi_123abc';
		$confirm_requests = 0;

		WC_Stripe_Order_Helper::get_instance()->add_payment_intent_to_order( 'pi_123abc', $renewal_order );
		$renewal_order->save();

		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( $intent_url, &$confirm_requests ) {
			if ( 'https://api.stripe.com/v1/payment_intents' === $url ) {
				++$confirm_requests;
				return $preempt;
			}

			if ( 0 !== strpos( $url, $intent_url ) ) {
				return $preempt;
			}

			return [
				'headers'  => [],
				'body'     => wp_json_encode(
					[
						'id'                 => 'pi_123abc',
						'object'             => 'payment_intent',
						'status'             => 'requires_payment_method',
						'last_payment_error' => [ 'code' => 'authentication_required' ],
						'latest_charge'      => null,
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

		$mock_action_process_payment = new MockAction();
		add_action( 'wc_gateway_stripe_process_payment_authentication_required', [ &$mock_action_process_payment, 'action' ] );
		add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		try {
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
			remove_action( 'wc_gateway_stripe_process_payment_authentication_required', [ &$mock_action_process_payment, 'action' ] );
		}

		$note_contents = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $renewal_order->get_id() ] ), 'content' );

		$this->assertSame( 0, $confirm_requests );
		$this->assertSame( 1, $mock_action_process_payment->get_call_count() );
		$this->assertSame( OrderStatus::FAILED, wc_get_order( $renewal_order->get_id() )->get_status() );
		$this->assertStringContainsString( 'Stripe payment awaiting authentication by user.', implode( "\n", $note_contents ) );
	}

	/**
	 * Tests that the charge lookup uses the class's own method, or else the main gateway's.
	 */
	public function test_renewal_charge_lookup_keeps_a_class_override(): void {
		$intent = (object) [
			'object'  => 'payment_intent',
			'charges' => (object) [
				'data' => [
					(object) [
						'id'     => 'ch_from_intent',
						'object' => 'charge',
					],
				],
			],
		];

		$with_override    = new class() {
			use WC_Stripe_Subscriptions_Trait;

			/**
			 * Returns a fixed charge so the test can tell which lookup ran.
			 *
			 * @param object $intent The intent.
			 * @return object
			 */
			public function get_latest_charge_from_intent( $intent ) {
				return (object) [
					'id'     => 'ch_from_override',
					'object' => 'charge',
				];
			}
		};
		$without_override = new class() {
			use WC_Stripe_Subscriptions_Trait;
		};

		$lookup = new ReflectionMethod( $with_override, 'get_latest_charge_for_subscription_renewal' );
		$lookup->setAccessible( true );
		$this->assertSame( 'ch_from_override', $lookup->invoke( $with_override, $intent )->id );

		$lookup = new ReflectionMethod( $without_override, 'get_latest_charge_for_subscription_renewal' );
		$lookup->setAccessible( true );
		$this->assertSame( 'ch_from_intent', $lookup->invoke( $without_override, $intent )->id );
	}

	/**
	 * On a Radar-blocked renewal we cancel the pending retry and clear the
	 * subscription's payment_retry date so WC Subscriptions doesn't fire another
	 * charge for Radar to block. The subscription's own on-hold transition is
	 * left to core's payment_failed() — the trait used to do it here too, but it
	 * was a same-status no-op and on-hold is the one transition that does NOT
	 * cancel the scheduled retry (see STRIPE-1110).
	 */
	public function test_renewal_radar_blocked_cancels_pending_retry() {
		// Arrange.
		$renewal_order                 = WC_Helper_Order::create_order();
		$customer                      = 'cus_123abc';
		$source                        = 'src_123abc';
		$payments_intents_api_endpoint = 'https://api.stripe.com/v1/payment_intents';
		$charges_api_base              = 'https://api.stripe.com/v1/charges/';

		$this->wc_gateway_stripe
			->expects( $this->any() )
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => $customer,
					'source'         => $source,
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		// Mock subscription with a payment_retry already scheduled (mimics what
		// core's payment_failed() call leaves behind by the time the trait runs).
		$mock_subscription = new WC_Subscription();
		$mock_subscription->update_status( OrderStatus::ON_HOLD );
		$mock_subscription->set_mock_date( 'payment_retry', time() + HOUR_IN_SECONDS );
		WC_Subscriptions_Helpers::$wcs_get_subscriptions_for_renewal_order = [ $mock_subscription ];

		// Mock retry store: a pending retry is registered against the renewal order.
		$pending_retry                      = new WCS_Retry( 'pending' );
		WCS_Retry_Manager::$mock_last_retry = $pending_retry;

		// Mock HTTP: PI confirm returns a Radar-blocked card_declined error; the
		// subsequent charge fetch returns a charge with outcome.type === 'blocked'.
		$pre_http_request_callback = function (
			$preempt,
			$request_args,
			$url
		) use (
			$payments_intents_api_endpoint,
			$charges_api_base
		) {
			if ( $payments_intents_api_endpoint === $url ) {
				return [
					'headers'  => [],
					'body'     => file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_radar_blocked.json' ),
					'response' => [
						'code'    => 402,
						'message' => 'Payment Required',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}

			if ( strpos( $url, $charges_api_base ) === 0 ) {
				return [
					'headers'  => [],
					'body'     => file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_charge_radar_blocked.json' ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}

			return false;
		};

		add_filter( 'pre_http_request', $pre_http_request_callback, 10, 3 );

		try {
			// Act.
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );

			// Assert: the renewal order itself is marked as failed.
			$order = wc_get_order( $renewal_order->get_id() );
			$this->assertSame( OrderStatus::FAILED, $order->get_status() );

			// Assert: the pending retry was transitioned to cancelled.
			$this->assertSame( 'cancelled', $pending_retry->get_status() );

			// Assert: the subscription's payment_retry date was cleared.
			$this->assertSame( 0, $mock_subscription->get_date( 'payment_retry' ) );

			// Assert: a Radar note was attached to the subscription.
			$subscription_notes = $mock_subscription->get_captured_notes();
			$this->assertNotEmpty( $subscription_notes );
			$this->assertStringContainsString( 'Stripe Radar blocked payment for the saved payment method', $subscription_notes[0] );
			$this->assertStringContainsString( 'The automatic retry has been cancelled', $subscription_notes[0] );
		} finally {
			// Clean up.
			remove_filter( 'pre_http_request', $pre_http_request_callback );
			WC_Subscriptions_Helpers::$wcs_get_subscriptions_for_renewal_order = null;
			WCS_Retry_Manager::mock_reset();
		}
	}

	/**
	 * Charge outcome, whether a retry is running, whether a retry rule is left, whether the order keeps its retry rule, and the expected note.
	 *
	 * @return array
	 */
	public function provide_renewal_decline_retry_rule_cases(): array {
		return [
			'Radar block hides the retry rule'    => [ 'blocked', false, true, false, 'No automatic retry was scheduled' ],
			'Radar block during a running retry'  => [ 'blocked', true, true, false, 'No automatic retry was scheduled' ],
			'Radar block on the last retry'       => [ 'blocked', true, false, false, '' ],
			'issuer decline keeps the retry rule' => [ 'issuer_declined', false, true, true, null ],
		];
	}

	/**
	 * A Radar block hides only this order's retry rule, and only while the order moves
	 * to failed, so Subscriptions sends the renewal invoice instead of a retry notice.
	 *
	 * @dataProvider provide_renewal_decline_retry_rule_cases
	 *
	 * @param string      $charge_outcome_type   The outcome.type of the declined charge.
	 * @param bool        $is_running_retry      Whether this attempt is a retry, which keeps its payment_retry date until it finishes.
	 * @param bool        $has_rule_left         Whether Subscriptions has a retry rule left for this attempt.
	 * @param bool        $expect_rule_kept      Whether the order's retry rule stays visible during the status change.
	 * @param string|null $expected_note_suffix  Text the Radar note must contain, '' for a Radar note without a retry suffix, or null for no Radar note.
	 */
	public function test_renewal_decline_retry_rule_during_failed_status_change( string $charge_outcome_type, bool $is_running_retry, bool $has_rule_left, bool $expect_rule_kept, ?string $expected_note_suffix ) {
		// Arrange.
		$renewal_order = WC_Helper_Order::create_order();
		$other_order   = WC_Helper_Order::create_order();
		$order_id      = $renewal_order->get_id();

		$this->wc_gateway_stripe
			->expects( $this->any() )
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => 'cus_123abc',
					'source'         => 'src_123abc',
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		$subscription = new WC_Subscription();
		if ( $is_running_retry ) {
			$subscription->set_mock_date( 'payment_retry', time() );
			WCS_Retry_Manager::$mock_last_retry = new WCS_Retry( 'processing' );
		}
		WC_Subscriptions_Helpers::$wcs_get_subscriptions_for_renewal_order = [ $subscription ];

		$charge                = json_decode( file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_charge_radar_blocked.json' ) );
		$charge->outcome->type = $charge_outcome_type;
		$charge_body           = wp_json_encode( $charge );

		$pre_http_request_callback = function ( $preempt, $request_args, $url ) use ( $charge_body ) {
			if ( 'https://api.stripe.com/v1/payment_intents' === $url ) {
				return [
					'headers'  => [],
					'body'     => file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_radar_blocked.json' ),
					'response' => [
						'code'    => 402,
						'message' => 'Payment Required',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}

			if ( strpos( $url, 'https://api.stripe.com/v1/charges/' ) === 0 ) {
				return [
					'headers'  => [],
					'body'     => $charge_body,
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}

			return false;
		};
		add_filter( 'pre_http_request', $pre_http_request_callback, 10, 3 );

		// Any non-null value stands in for a retry rule.
		$rule          = $has_rule_left ? new stdClass() : null;
		$rules_on_fail = null;
		$on_failed     = function ( $failed_order_id ) use ( $rule, $other_order, &$rules_on_fail ) {
			$rules_on_fail = [
				'own'   => apply_filters( 'wcs_get_retry_rule', $rule, 0, $failed_order_id ),
				'other' => apply_filters( 'wcs_get_retry_rule', $rule, 0, $other_order->get_id() ),
			];
		};
		// Subscriptions checks the rule at priority 9 to decide whether to hold back the invoice.
		add_action( 'woocommerce_order_status_failed', $on_failed, 9 );

		try {
			// Act.
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );

			// Assert.
			$this->assertNotNull( $rules_on_fail, 'The renewal order never moved to failed.' );
			$this->assertSame( $expect_rule_kept ? $rule : null, $rules_on_fail['own'] );
			$this->assertSame( $rule, $rules_on_fail['other'] );
			$this->assertSame( $rule, apply_filters( 'wcs_get_retry_rule', $rule, 0, $order_id ), 'The retry rule filter outlived the status change.' );

			$notes = implode( "\n", wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order_id ] ), 'content' ) );
			if ( null === $expected_note_suffix ) {
				$this->assertStringNotContainsString( 'Stripe Radar blocked', $notes );
			} elseif ( '' === $expected_note_suffix ) {
				$this->assertStringContainsString( 'Stripe Radar blocked', $notes );
				$this->assertStringNotContainsString( 'The automatic retry has been cancelled', $notes );
				$this->assertStringNotContainsString( 'No automatic retry was scheduled', $notes );
			} else {
				$this->assertStringContainsString( $expected_note_suffix, $notes );
			}
		} finally {
			remove_action( 'woocommerce_order_status_failed', $on_failed, 9 );
			remove_filter( 'pre_http_request', $pre_http_request_callback );
			WC_Subscriptions_Helpers::$wcs_get_subscriptions_for_renewal_order = null;
			WCS_Retry_Manager::mock_reset();
		}
	}

	/**
	 * A Radar-blocked renewal fires the hook with the order, error response, and reason.
	 */
	public function test_renewal_radar_blocked_fires_action_hook() {
		// Arrange.
		$renewal_order                 = WC_Helper_Order::create_order();
		$customer                      = 'cus_123abc';
		$source                        = 'src_123abc';
		$payments_intents_api_endpoint = 'https://api.stripe.com/v1/payment_intents';
		$charges_api_base              = 'https://api.stripe.com/v1/charges/';

		$this->wc_gateway_stripe
			->expects( $this->any() )
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => $customer,
					'source'         => $source,
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		$mock_subscription = new WC_Subscription();
		$mock_subscription->update_status( OrderStatus::ON_HOLD );
		WC_Subscriptions_Helpers::$wcs_get_subscriptions_for_renewal_order = [ $mock_subscription ];

		$pre_http_request_callback = function (
			$preempt,
			$request_args,
			$url
		) use (
			$payments_intents_api_endpoint,
			$charges_api_base
		) {
			if ( $payments_intents_api_endpoint === $url ) {
				return [
					'headers'  => [],
					'body'     => file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_radar_blocked.json' ),
					'response' => [
						'code'    => 402,
						'message' => 'Payment Required',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}

			if ( strpos( $url, $charges_api_base ) === 0 ) {
				return [
					'headers'  => [],
					'body'     => file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_charge_radar_blocked.json' ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}

			return false;
		};

		add_filter( 'pre_http_request', $pre_http_request_callback, 10, 3 );

		$hook_args = [];
		$listener  = function ( $order, $response, $radar_reason ) use ( &$hook_args ) {
			$hook_args[] = [ $order, $response, $radar_reason ];
		};
		add_action( 'wc_stripe_subscription_renewal_blocked_by_radar', $listener, 10, 3 );

		try {
			// Act.
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );

			// Assert: the hook fired exactly once with the expected arguments.
			$this->assertCount( 1, $hook_args );
			$this->assertSame( $renewal_order->get_id(), $hook_args[0][0]->get_id() );
			$this->assertNotEmpty( $hook_args[0][1]->error );
			$this->assertSame( 'highest_risk_level', $hook_args[0][2] );
		} finally {
			// Clean up.
			remove_action( 'wc_stripe_subscription_renewal_blocked_by_radar', $listener, 10 );
			remove_filter( 'pre_http_request', $pre_http_request_callback );
			WC_Subscriptions_Helpers::$wcs_get_subscriptions_for_renewal_order = null;
			WCS_Retry_Manager::mock_reset();
		}
	}

	/**
	 * A listener that throws must not leave the renewal order perpetually locked: the payment
	 * lock is released before the hook fires, so a misbehaving listener cannot strand the order.
	 */
	public function test_renewal_radar_blocked_unlocks_order_when_listener_throws() {
		// Arrange.
		$renewal_order                 = WC_Helper_Order::create_order();
		$customer                      = 'cus_123abc';
		$source                        = 'src_123abc';
		$payments_intents_api_endpoint = 'https://api.stripe.com/v1/payment_intents';
		$charges_api_base              = 'https://api.stripe.com/v1/charges/';

		$this->wc_gateway_stripe
			->expects( $this->any() )
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => $customer,
					'source'         => $source,
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		$mock_subscription = new WC_Subscription();
		$mock_subscription->update_status( OrderStatus::ON_HOLD );
		WC_Subscriptions_Helpers::$wcs_get_subscriptions_for_renewal_order = [ $mock_subscription ];

		$pre_http_request_callback = function (
			$preempt,
			$request_args,
			$url
		) use (
			$payments_intents_api_endpoint,
			$charges_api_base
		) {
			if ( $payments_intents_api_endpoint === $url ) {
				return [
					'headers'  => [],
					'body'     => file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_radar_blocked.json' ),
					'response' => [
						'code'    => 402,
						'message' => 'Payment Required',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}

			if ( strpos( $url, $charges_api_base ) === 0 ) {
				return [
					'headers'  => [],
					'body'     => file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_charge_radar_blocked.json' ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'cookies'  => [],
					'filename' => null,
				];
			}

			return false;
		};

		add_filter( 'pre_http_request', $pre_http_request_callback, 10, 3 );

		$listener = function () {
			throw new Exception( 'Listener failure.' );
		};
		add_action( 'wc_stripe_subscription_renewal_blocked_by_radar', $listener, 10, 3 );

		try {
			// Act: the throwing listener is caught internally, so the call returns without error.
			$this->wc_gateway_stripe->process_subscription_payment( 20, $renewal_order, false, false );

			// Assert: the payment lock was released despite the listener throwing.
			$order_helper = WC_Stripe_Order_Helper::get_instance();
			$this->assertEmpty( $order_helper->get_order_existing_payment_lock( $renewal_order ) );
		} finally {
			// Clean up.
			remove_action( 'wc_stripe_subscription_renewal_blocked_by_radar', $listener, 10 );
			remove_filter( 'pre_http_request', $pre_http_request_callback );
			WC_Subscriptions_Helpers::$wcs_get_subscriptions_for_renewal_order = null;
			WCS_Retry_Manager::mock_reset();
		}
	}

	public function test_missing_customer() {
		$renewal_order = WC_Helper_Order::create_order();
		$source        = 'src_123abc';

		// Mock prepare_order_source() to return a missing customer.
		$this->wc_gateway_stripe
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => null,
					'source'         => $source,
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		$thrown_exception = null;
		$error_helper     = function ( $exception, $order ) use ( &$thrown_exception, $renewal_order ) {
			if ( $order && $order->get_id() === $renewal_order->get_id() ) {
				$thrown_exception = $exception;
			}
		};

		\add_action( 'wc_gateway_stripe_process_payment_error', $error_helper, 10, 2 );

		// Process via the mocked gateway.
		$this->wc_gateway_stripe->process_subscription_payment( $renewal_order->get_total(), $renewal_order, false, false );

		\remove_action( 'wc_gateway_stripe_process_payment_error', $error_helper, 10 );

		$this->assertEquals( \Automattic\WooCommerce\Enums\OrderStatus::FAILED, $renewal_order->get_status() );
		$this->assertInstanceOf( \WC_Stripe_Exception::class, $thrown_exception );

		$expected_raw_error       = 'Failed to process renewal for order ' . $renewal_order->get_id() . '. Stripe customer id is missing in the order';
		$expected_localized_error = __( 'Customer not found', 'woocommerce-gateway-stripe' );

		$this->assertEquals( $expected_raw_error, $thrown_exception->getMessage() );
		$this->assertEquals( $expected_localized_error, $thrown_exception->getLocalizedMessage() );
	}

	public function test_payment_intent_returns_non_retryable_error() {
		$renewal_order = WC_Helper_Order::create_order();
		$source        = 'src_123abc';
		$customer      = 'cus_123abc';

		// Mock prepare_order_source() to return a valid customer.
		$this->wc_gateway_stripe
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => $customer,
					'source'         => $source,
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		$mock_error = (object) [
			'error' => (object) [
				'type'    => 'card_error',
				'code'    => 'card_declined',
				'message' => 'Mock card declined error',
			],
		];

		// Arrange: Add filter that will return a mocked HTTP response for the payment_intent call.
		// Note: There are assertions in the callback function.
		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( $mock_error ) {
			if ( 'https://api.stripe.com/v1/payment_intents' !== $url ) {
				return $preempt;
			}

			return [
				'headers'  => [],
				'body'     => json_encode( $mock_error ),
				'response' => [
					'code'    => 400,
					'message' => 'Bad Request',
				],
			];
		};
		\add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		$thrown_exception = null;
		$error_helper     = function ( $exception, $order ) use ( &$thrown_exception, $renewal_order ) {
			if ( $order && $order->get_id() === $renewal_order->get_id() ) {
				$thrown_exception = $exception;
			}
		};
		\add_action( 'wc_gateway_stripe_process_payment_error', $error_helper, 10, 2 );

		$this->wc_gateway_stripe->process_subscription_payment( $renewal_order->get_total(), $renewal_order, false, false );

		\remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );
		\remove_action( 'wc_gateway_stripe_process_payment_error', $error_helper, 10 );

		$this->assertEquals( \Automattic\WooCommerce\Enums\OrderStatus::FAILED, $renewal_order->get_status() );
		$this->assertInstanceOf( \WC_Stripe_Exception::class, $thrown_exception );

		$expected_raw_error       = print_r( $mock_error, true );
		$expected_localized_error = __( 'The card was declined.', 'woocommerce-gateway-stripe' );

		$this->assertEquals( $expected_raw_error, $thrown_exception->getMessage() );
		$this->assertEquals( $expected_localized_error, $thrown_exception->getLocalizedMessage() );
	}

	/**
	 * The failure order note links the Stripe request log URL with target="_blank" so the
	 * merchant does not navigate away from the order screen when opening it.
	 *
	 * @dataProvider provide_test_failed_renewal_note_links_request_log_url_in_new_tab
	 */
	public function test_failed_renewal_note_links_request_log_url_in_new_tab( $mock_error_data, $expected_note_template ) {
		$renewal_order   = WC_Helper_Order::create_order();
		$request_log_url = 'https://dashboard.stripe.com/acct_123abc/test/logs/req_123abc?t=123&span=456';

		// Mock prepare_order_source() to return a valid customer.
		$this->wc_gateway_stripe
			->method( 'prepare_order_source' )
			->willReturn(
				(object) [
					'token_id'       => false,
					'customer'       => 'cus_123abc',
					'source'         => 'src_123abc',
					'source_object'  => (object) [
						'type' => WC_Stripe_Payment_Methods::CARD,
					],
					'payment_method' => null,
				]
			);

		$mock_error = (object) [
			'error' => (object) array_merge( $mock_error_data, [ 'request_log_url' => $request_log_url ] ),
		];

		// Arrange: Add filter that will return a mocked HTTP response for the payment_intent call.
		$pre_http_request_response_callback = function ( $preempt, $request_args, $url ) use ( $mock_error ) {
			if ( 'https://api.stripe.com/v1/payment_intents' !== $url ) {
				return $preempt;
			}

			return [
				'headers'  => [],
				'body'     => json_encode( $mock_error ),
				'response' => [
					'code'    => 400,
					'message' => 'Bad Request',
				],
			];
		};
		\add_filter( 'pre_http_request', $pre_http_request_response_callback, 10, 3 );

		$this->wc_gateway_stripe->process_subscription_payment( $renewal_order->get_total(), $renewal_order, false, false );

		\remove_filter( 'pre_http_request', $pre_http_request_response_callback, 10 );

		// The fixture URL's "&" locks in the escaping: esc_url() encodes it as "&#038;"
		// in the href, esc_html() as "&amp;" in the link text.
		$expected_href = 'https://dashboard.stripe.com/acct_123abc/test/logs/req_123abc?t=123&#038;span=456';
		$expected_text = 'https://dashboard.stripe.com/acct_123abc/test/logs/req_123abc?t=123&amp;span=456';

		$expected_note = sprintf(
			$expected_note_template,
			'<a href="' . $expected_href . '" target="_blank" rel="noopener noreferrer">' . $expected_text . '</a>'
		);
		$note_contents = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $renewal_order->get_id() ] ), 'content' );

		$this->assertContains( $expected_note, $note_contents );
	}

	/**
	 * Data provider for `test_failed_renewal_note_links_request_log_url_in_new_tab`.
	 *
	 * @return array
	 */
	public function provide_test_failed_renewal_note_links_request_log_url_in_new_tab() {
		return [
			'invalid mandate'                        => [
				[
					'type'    => 'invalid_request_error',
					'code'    => 'payment_intent_mandate_invalid',
					'message' => 'Only active mandates can be used with PaymentIntents.',
				],
				'The mandate used for this renewal payment is invalid. You may need to bring the customer back to your store and ask them to resubmit their payment information. %s',
			],
			'non-retryable card decline'             => [
				[
					'type'    => 'card_error',
					'code'    => 'card_declined',
					'message' => 'Mock card declined error',
				],
				'The card was declined. %s',
			],
			'retryable error with retries exhausted' => [
				[
					'type'    => 'api_error',
					'message' => 'Mock API error',
				],
				'Sorry, we are unable to process the payment at this time. Reason: Mock API error %s',
			],
		];
	}

	/**
	 * Tests that a renewal does nothing when the order is already paid.
	 */
	public function test_paid_renewal_order_is_left_alone(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->save();

		$stale_order = wc_get_order( $order->get_id() );
		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, 'pi_123abc' );
		$order->payment_complete( 'ch_123abc' );

		// A failed lookup must not mark the paid order as failed.
		$result = $this->run_renewal_with_saved_intent(
			$stale_order,
			[
				'error' => [
					'type'    => 'invalid_request_error',
					'code'    => 'rate_limit',
					'message' => 'Too many requests.',
				],
			],
			429
		);

		$this->assertSame( 0, $result['new_charges'] );
		$this->assertSame( OrderStatus::PROCESSING, $result['order']->get_status() );
	}

	/**
	 * Tests that an earlier payment for another total puts the order on hold.
	 *
	 * @dataProvider provide_payments_that_do_not_match_the_order
	 *
	 * @param array $changes Values that differ from the order.
	 */
	public function test_earlier_payment_that_does_not_match_the_order_puts_it_on_hold( array $changes ): void {
		$order = $this->create_renewal_order_with_saved_intent();

		$result = $this->run_renewal_with_saved_intent( $order, array_merge( $this->get_successful_intent(), $changes ) );

		$this->assertSame( 0, $result['new_charges'] );
		$this->assertSame( 0, $result['charge_hooks'] );
		$this->assertSame( OrderStatus::ON_HOLD, $result['order']->get_status() );
		$this->assertStringContainsString( 'does not match the order total', $result['notes'] );
	}

	/**
	 * Provides payment values that differ from the order.
	 *
	 * @return array<string, array{array<string, int|string>}>
	 */
	public function provide_payments_that_do_not_match_the_order(): array {
		return [
			'other amount'   => [ [ 'amount' => 1900 ] ],
			'other currency' => [ [ 'currency' => 'eur' ] ],
		];
	}

	/**
	 * Tests that a transaction ID alone does not count as a recorded payment.
	 *
	 * @dataProvider provide_orders_with_the_transaction_id
	 *
	 * @param string $status                Order status before the renewal.
	 * @param int    $expected_charge_hooks How often the payment should be recorded.
	 * @param string $expected_status       Order status after the renewal.
	 */
	public function test_transaction_id_alone_does_not_count_as_paid( string $status, int $expected_charge_hooks, string $expected_status ): void {
		$order = $this->create_renewal_order_with_saved_intent();
		$order->set_transaction_id( 'ch_123abc' );
		$order->set_status( $status );
		$order->save();

		$result = $this->run_renewal_with_saved_intent( $order, $this->get_successful_intent() );

		$this->assertSame( 0, $result['new_charges'] );
		$this->assertSame( $expected_charge_hooks, $result['charge_hooks'] );
		$this->assertSame( $expected_status, $result['order']->get_status() );
	}

	/**
	 * Provides orders that already hold the transaction ID.
	 *
	 * @return array<string, array{string, int, string}>
	 */
	public function provide_orders_with_the_transaction_id(): array {
		return [
			'pending order is recorded'   => [ OrderStatus::PENDING, 1, OrderStatus::PROCESSING ],
			'failed order is recorded'    => [ OrderStatus::FAILED, 1, OrderStatus::PROCESSING ],
			'on-hold order is left as is' => [ OrderStatus::ON_HOLD, 0, OrderStatus::ON_HOLD ],
		];
	}

	/**
	 * Tests that a payment ID is cleared before a new charge only when that payment can no longer succeed.
	 *
	 * @dataProvider provide_unpaid_intent_statuses
	 *
	 * @param string $intent_status   Status of the saved payment.
	 * @param string $expected_intent Payment ID on the order while the new charge is sent.
	 */
	public function test_failed_payment_id_is_cleared_before_a_new_charge( string $intent_status, string $expected_intent ): void {
		$order            = $this->create_renewal_order_with_saved_intent();
		$intent_at_charge = null;

		$this->run_renewal_with_saved_intent(
			$order,
			array_merge( $this->get_successful_intent(), [ 'status' => $intent_status ] ),
			200,
			null,
			function () use ( $order, &$intent_at_charge ) {
				$intent_at_charge = (string) wc_get_order( $order->get_id() )->get_meta( '_stripe_intent_id' );
			}
		);

		$this->assertSame( $expected_intent, $intent_at_charge );
	}

	/**
	 * Provides the status of a saved payment that did not take money.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function provide_unpaid_intent_statuses(): array {
		return [
			'failed'               => [ WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD, '' ],
			'canceled'             => [ WC_Stripe_Intent_Status::CANCELED, '' ],
			'waiting for customer' => [ WC_Stripe_Intent_Status::REQUIRES_ACTION, 'pi_123abc' ],
		];
	}

	/**
	 * Tests that a renewal looks for a payment whose answer was lost before it charges again.
	 *
	 * @dataProvider provide_payments_with_a_lost_answer
	 *
	 * @param array|null $payment          Payment Stripe lists for the customer, or null for none.
	 * @param bool       $is_same_order    Whether that payment carries this order's signature.
	 * @param int        $lookup_code      HTTP status code of the lookup.
	 * @param int        $expected_charges Expected number of charges in the second renewal.
	 * @param string     $expected_status  Expected order status.
	 * @param string     $expected_note    Text expected in an order note, or empty for none.
	 * @param int        $age              Seconds since the lost payment was sent.
	 * @param bool       $has_more         Whether Stripe has more payments than it listed.
	 */
	public function test_renewal_finds_a_payment_whose_answer_was_lost( ?array $payment, bool $is_same_order, int $lookup_code, int $expected_charges, string $expected_status, string $expected_note, int $age = 3600, bool $has_more = false ): void {
		$order = $this->create_renewal_order_with_saved_intent( '' );

		$signature   = '';
		$lookup_urls = [];
		$is_lost     = true;
		$lose_answer = function ( $preempt, $request_args, $url ) use ( &$signature, &$is_lost ) {
			if ( ! $is_lost || 'https://api.stripe.com/v1/payment_intents' !== $url ) {
				return $preempt;
			}
			$signature = $request_args['body']['metadata']['signature'];
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		};
		$list        = function ( $preempt, $request_args, $url ) use ( $payment, $is_same_order, $lookup_code, $has_more, &$signature, &$lookup_urls ) {
			if ( 0 !== strpos( $url, 'https://api.stripe.com/v1/payment_intents?' ) ) {
				return $preempt;
			}
			$lookup_urls[] = $url;
			if ( 200 !== $lookup_code ) {
				return $this->build_mock_response(
					[
						'error' => [
							'type'    => 'invalid_request_error',
							'code'    => 'rate_limit',
							'message' => 'Too many requests.',
						],
					],
					$lookup_code
				);
			}
			if ( null !== $payment ) {
				$payment['metadata'] = [ 'signature' => $is_same_order ? $signature : '1:another-order' ];
			}
			return $this->build_mock_response(
				[
					'object'   => 'list',
					'has_more' => $has_more,
					'data'     => null === $payment ? [] : [ $payment ],
				]
			);
		};
		add_filter( 'pre_http_request', $list, 20, 3 );
		add_filter( 'pre_http_request', $lose_answer, 20, 3 );

		try {
			$this->run_renewal_with_saved_intent( $order, [] );
			$is_lost = false;
			WC_Stripe_API_Outage_Status::record_success();
			$this->age_unconfirmed_payment( $order, $age );
			$result = $this->run_renewal_with_saved_intent( wc_get_order( $order->get_id() ), [] );
		} finally {
			remove_filter( 'pre_http_request', $list, 20 );
			remove_filter( 'pre_http_request', $lose_answer, 20 );
			WC_Stripe_API_Outage_Status::record_success();
		}

		$this->assertCount( 1, $lookup_urls );
		$this->assertStringContainsString( 'customer=cus_123abc', $lookup_urls[0] );
		$this->assertSame( $expected_charges, $result['new_charges'] );
		$this->assertSame( $expected_status, $result['order']->get_status() );
		if ( '' !== $expected_note ) {
			$this->assertStringContainsString( $expected_note, $result['notes'] );
		}
		if ( null !== $payment && $is_same_order ) {
			$this->assertSame( 'pi_123abc', $result['order']->get_meta( '_stripe_intent_id' ) );
		}
		if ( 0 === $expected_charges && null !== $payment ) {
			$this->assertSame( [], $result['order']->get_meta( '_stripe_unconfirmed_payment', false ), 'A payment that was found needs no further lookup.' );
		}
	}

	/**
	 * Tests that a payment is found when it is not on the first page of the customer's payments.
	 */
	public function test_renewal_finds_a_lost_payment_on_a_later_page(): void {
		$order = $this->create_renewal_order_with_saved_intent( '' );
		$this->add_unconfirmed_payment_from_another_process( $order );

		$urls = [];
		$list = function ( $preempt, $request_args, $url ) use ( &$urls ) {
			if ( 0 !== strpos( $url, 'https://api.stripe.com/v1/payment_intents?' ) ) {
				return $preempt;
			}
			$urls[]  = $url;
			$is_last = false !== strpos( $url, 'starting_after=pi_other' );

			return $this->build_mock_response(
				[
					'object'   => 'list',
					'has_more' => ! $is_last,
					'data'     => [
						$is_last
							? array_merge( $this->get_successful_intent(), [ 'metadata' => [ 'signature' => 'lost' ] ] )
							: [
								'id'     => 'pi_other',
								'object' => 'payment_intent',
								'status' => WC_Stripe_Intent_Status::SUCCEEDED,
							],
					],
				]
			);
		};
		add_filter( 'pre_http_request', $list, 20, 3 );

		try {
			$result = $this->run_renewal_with_saved_intent( wc_get_order( $order->get_id() ), [] );
		} finally {
			remove_filter( 'pre_http_request', $list, 20 );
		}

		$this->assertCount( 2, $urls );
		$this->assertSame( 0, $result['new_charges'] );
		$this->assertSame( OrderStatus::PROCESSING, $result['order']->get_status() );
	}

	/**
	 * Tests that a renewal sees a payment that another process sent after this order was loaded.
	 *
	 * With HPOS data caching on, reading the meta of the loaded order again still returns the old values.
	 */
	public function test_renewal_with_cached_order_finds_a_payment_sent_by_another_process(): void {
		$previous_hpos    = get_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		$previous_caching = get_option( 'woocommerce_hpos_datastore_caching_enabled', 'no' );
		add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		update_option( 'woocommerce_hpos_datastore_caching_enabled', 'yes' );

		$list = function ( $preempt, $request_args, $url ) {
			return 0 !== strpos( $url, 'https://api.stripe.com/v1/payment_intents?' ) ? $preempt : $this->build_mock_response(
				[
					'object'   => 'list',
					'has_more' => false,
					'data'     => [ array_merge( $this->get_successful_intent(), [ 'metadata' => [ 'signature' => 'lost' ] ] ) ],
				]
			);
		};
		add_filter( 'pre_http_request', $list, 20, 3 );

		try {
			$this->assertTrue( WC_Stripe_Woo_Compat_Utils::is_custom_orders_table_enabled() );
			$order = wc_get_order( $this->create_renewal_order_with_saved_intent( '' )->get_id() );
			$order->read_meta_data( true );
			$this->add_unconfirmed_payment_from_another_process( $order );

			$result = $this->run_renewal_with_saved_intent( $order, [] );
		} finally {
			remove_filter( 'pre_http_request', $list, 20 );
			update_option( 'woocommerce_hpos_datastore_caching_enabled', $previous_caching );
			update_option( 'woocommerce_custom_orders_table_enabled', $previous_hpos );
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}

		$this->assertSame( 0, $result['new_charges'] );
		$this->assertStringContainsString( 'recorded instead of charging the customer again', $result['notes'] );
	}

	/**
	 * Notes a payment on an order straight in the database, which this request's caches cannot see.
	 *
	 * @param WC_Order $order The order.
	 */
	private function add_unconfirmed_payment_from_another_process( WC_Order $order ): void {
		global $wpdb;

		$is_hpos = WC_Stripe_Woo_Compat_Utils::is_custom_orders_table_enabled();
		$wpdb->insert(
			$is_hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta,
			[
				( $is_hpos ? 'order_id' : 'post_id' ) => $order->get_id(),
				'meta_key'                            => '_stripe_unconfirmed_payment', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'                          => maybe_serialize( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					[
						'customer'  => 'cus_123abc',
						'signature' => 'lost',
						'time'      => time() - HOUR_IN_SECONDS,
					]
				),
			]
		);
	}

	/**
	 * Provides what Stripe lists for a customer after an answer was lost.
	 *
	 * @return array<string, array{array|null, bool, int, int, string, string}>
	 */
	public function provide_payments_with_a_lost_answer(): array {
		$paid        = $this->get_successful_intent();
		$in_progress = array_merge( $paid, [ 'status' => WC_Stripe_Intent_Status::PROCESSING ] );
		$declined    = array_merge( $paid, [ 'status' => WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD ] );

		return [
			'paid: recorded'                  => [ $paid, true, 200, 0, OrderStatus::PROCESSING, 'recorded instead of charging the customer again' ],
			'in progress: left to Stripe'     => [ $in_progress, true, 200, 0, OrderStatus::FAILED, 'is still in progress in Stripe' ],
			'declined: charged'               => [ $declined, true, 200, 1, OrderStatus::PROCESSING, '' ],
			'none: charged'                   => [ null, true, 200, 1, OrderStatus::PROCESSING, '' ],
			'paid for another order: charged' => [ $paid, false, 200, 1, OrderStatus::PROCESSING, '' ],
			'lookup failed: not charged'      => [ null, true, 429, 0, OrderStatus::FAILED, 'could not check' ],
			'none, just sent: not charged'    => [ null, true, 200, 0, OrderStatus::FAILED, 'may still be in progress', 60 ],
			'none, but list is cut off'       => [ null, true, 200, 0, OrderStatus::FAILED, 'could not check', 3600, true ],
		];
	}

	/**
	 * Tests that a charge with a known result leaves nothing to look up later.
	 *
	 * @dataProvider provide_known_charge_results
	 *
	 * @param array $response Stripe's answer.
	 * @param int   $code     HTTP status code.
	 */
	public function test_known_charge_result_leaves_nothing_to_look_up( array $response, int $code ): void {
		$order          = $this->create_renewal_order_with_saved_intent( '' );
		$noted_at_start = 0;
		$answer         = function ( $preempt, $request_args, $url ) use ( $order, $response, $code, &$noted_at_start ) {
			if ( 'https://api.stripe.com/v1/payment_intents' !== $url ) {
				return $preempt;
			}
			$noted_at_start = count( wc_get_order( $order->get_id() )->get_meta( '_stripe_unconfirmed_payment', false ) );
			return $this->build_mock_response( $response, $code );
		};
		add_filter( 'pre_http_request', $answer, 20, 3 );

		try {
			$result = $this->run_renewal_with_saved_intent( $order, [] );
		} finally {
			remove_filter( 'pre_http_request', $answer, 20 );
		}

		$this->assertSame( 1, $noted_at_start );
		$this->assertCount( 0, $result['order']->get_meta( '_stripe_unconfirmed_payment', false ) );
	}

	/**
	 * Provides Stripe answers that settle what happened to a charge.
	 *
	 * @return array<string, array{array, int}>
	 */
	public function provide_known_charge_results(): array {
		return [
			'paid'     => [ $this->get_successful_intent(), 200 ],
			'declined' => [
				[
					'error' => [
						'type'    => 'card_error',
						'code'    => 'card_declined',
						'message' => 'Mock card declined error',
					],
				],
				402,
			],
		];
	}

	/**
	 * Makes the payments noted on an order look older.
	 *
	 * @param WC_Order $order The order.
	 * @param int      $age   Seconds since the payments were sent.
	 */
	private function age_unconfirmed_payment( WC_Order $order, int $age ): void {
		$order = wc_get_order( $order->get_id() );
		foreach ( $order->get_meta( '_stripe_unconfirmed_payment', false ) as $meta ) {
			$order->update_meta_data( '_stripe_unconfirmed_payment', array_merge( $meta->value, [ 'time' => time() - $age ] ), $meta->id );
		}
		$order->save_meta_data();
	}

	/**
	 * Tests that a charge stopped before it was sent does not hold back the next renewal.
	 */
	public function test_unsent_charge_does_not_block_the_next_renewal(): void {
		$order     = $this->create_renewal_order_with_saved_intent( '' );
		$lose_lock = function ( $request ) use ( $order ) {
			$this->replace_payment_lock( $order, time() . ':other-worker' );
			return $request;
		};
		add_filter( 'wc_stripe_request_body', $lose_lock );

		try {
			$first = $this->run_renewal_with_saved_intent( $order, [] );
		} finally {
			remove_filter( 'wc_stripe_request_body', $lose_lock );
			$this->clear_payment_lock( $order );
		}
		$second = $this->run_renewal_with_saved_intent( wc_get_order( $order->get_id() ), [] );

		$this->assertSame( 0, $first['new_charges'] );
		$this->assertSame( 1, $second['new_charges'] );
		$this->assertSame( OrderStatus::PROCESSING, $second['order']->get_status() );
	}

	/**
	 * Tests that an order cancelled during the lookup is not marked as paid.
	 */
	public function test_cancelled_order_is_not_marked_as_paid(): void {
		$order = $this->create_renewal_order_with_saved_intent();

		$result = $this->run_renewal_with_saved_intent(
			$order,
			$this->get_successful_intent(),
			200,
			function () use ( $order ) {
				wc_get_order( $order->get_id() )->update_status( OrderStatus::CANCELLED );
			}
		);

		$this->assertSame( 0, $result['new_charges'] );
		$this->assertSame( 0, $result['charge_hooks'] );
		$this->assertSame( OrderStatus::CANCELLED, $result['order']->get_status() );
		$this->assertStringContainsString( 'was not recorded', $result['notes'] );
	}

	/**
	 * Tests that a partly refunded payment puts the order on hold.
	 */
	public function test_partly_refunded_payment_puts_the_order_on_hold(): void {
		$intent = $this->get_successful_intent();
		$intent['charges']['data'][0]['amount_refunded'] = 500;

		$result = $this->run_renewal_with_saved_intent( $this->create_renewal_order_with_saved_intent(), $intent );

		$this->assertSame( 0, $result['new_charges'] );
		$this->assertSame( 0, $result['charge_hooks'] );
		$this->assertSame( OrderStatus::ON_HOLD, $result['order']->get_status() );
		$this->assertStringContainsString( 'partly refunded', $result['notes'] );
	}

	/**
	 * Creates an unpaid renewal order whose total matches the successful payment fixture.
	 *
	 * @param string $intent_id Payment ID to save on the order, or an empty string for none.
	 * @return WC_Order
	 */
	private function create_renewal_order_with_saved_intent( string $intent_id = 'pi_123abc' ): WC_Order {
		$intent = $this->get_successful_intent();
		$order  = WC_Helper_Order::create_order();
		$order->set_payment_method( 'stripe' );
		$order->set_currency( strtoupper( $intent['currency'] ) );
		$order->set_total( (string) ( $intent['amount'] / 100 ) );
		if ( '' !== $intent_id ) {
			WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, $intent_id );
		}
		$order->save();

		return $order;
	}

	/**
	 * Returns the successful payment fixture.
	 *
	 * @return array<string, mixed>
	 */
	private function get_successful_intent(): array {
		return json_decode( file_get_contents( __DIR__ . '/dummy-data/subscription_renewal_response_success.json' ), true );
	}
}
