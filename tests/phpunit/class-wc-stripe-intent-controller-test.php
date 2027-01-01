<?php

/**
 * These tests make assertions against class WC_Stripe_Intent_Controller
 */
class WC_Stripe_Intent_Controller_Test extends WP_UnitTestCase {
	/**
	 * Mocked controller under test.
	 *
	 * @var WC_Stripe_Intent_Controller
	 */
	private $mock_controller;

	/**
	 * Gateway
	 *
	 * @var WC_Stripe_UPE_Payment_Gateway
	 */
	private $gateway;

	/**
	 * Order
	 *
	 * @var WC_Order
	 */
	private $order;

	/**
	 * Sets up things all tests need.
	 */
	public function set_up() {
		parent::set_up();

		$this->order = WC_Helper_Order::create_order();
		$this->create_gateway_and_controller();
	}

	/**
	 * Creates the mocked gateway and controller under test.
	 *
	 * The gateway snapshots the main Stripe settings in its constructor, so tests that
	 * change those settings must call this again for the new values to take effect.
	 */
	private function create_gateway_and_controller() {
		$mock_account = $this->getMockBuilder( 'WC_Stripe_Account' )
			->disableOriginalConstructor()
			->getMock();

		$this->gateway         = $this->getMockBuilder( 'WC_Stripe_UPE_Payment_Gateway' )
			->setConstructorArgs( [ $mock_account ] )
			->onlyMethods( [ 'maybe_process_upe_redirect', 'has_subscription', 'get_upe_enabled_at_checkout_payment_method_ids' ] )
			->getMock();
		$this->mock_controller = $this->getMockBuilder( 'WC_Stripe_Intent_Controller' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_gateway' ] )
			->getMock();
		$this->mock_controller->expects( $this->any() )
			->method( 'get_gateway' )
			->willReturn( $this->gateway );
		$this->gateway->expects( $this->any() )
			->method( 'has_subscription' )
			->willReturn( true );
	}

	/**
	 * Test that the capture method is correctly set in the intent based on the settings.
	 *
	 * @param ?string $capture_setting   The value of the `capture` setting (null = not set, 'yes', or 'no').
	 * @param string  $expected_method   The expected `capture_method` in the request ('automatic' or 'manual').
	 * @return void
	 * @dataProvider provide_test_capture_method
	 */
	public function test_capture_method( ?string $capture_setting, string $expected_method ) {
		$this->gateway->method( 'get_upe_enabled_at_checkout_payment_method_ids' )->willReturn( [ WC_Stripe_Payment_Methods::BLIK ] );

		if ( null !== $capture_setting ) {
			$this->gateway->settings['capture'] = $capture_setting;
		}

		$test_request = function ( $preempt, $parsed_args, $url ) use ( $expected_method ) {
			$this->assertArrayHasKey( 'capture_method', $parsed_args['body'] );
			$this->assertEquals( $expected_method, $parsed_args['body']['capture_method'] );

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode(
					[
						'id'            => 1,
						'client_secret' => '123',
					]
				),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		$this->mock_controller->create_payment_intent( $this->order->get_id(), WC_Stripe_Payment_Methods::BLIK );
	}

	/**
	 * Data provider for `test_capture_method`.
	 *
	 * @return array
	 */
	public function provide_test_capture_method(): array {
		return [
			'default (no setting) uses automatic' => [ null, 'automatic' ],
			'capture=no uses manual'              => [ 'no', 'manual' ],
			'capture=yes uses automatic'          => [ 'yes', 'automatic' ],
		];
	}

	/**
	 * Test that create_payment_intent uses the correct currency.
	 *
	 * @param string|null $order_currency   Currency to set on the order, or null to skip passing an order.
	 * @param string      $global_currency  Currency returned by the woocommerce_currency filter.
	 * @param string      $expected_currency Expected currency in the Stripe API request.
	 *
	 * @see https://github.com/woocommerce/woocommerce-gateway-stripe/issues/4925
	 * @dataProvider provide_create_payment_intent_currency_data
	 */
	public function test_create_payment_intent_chooses_currency( $order_currency, $global_currency, $expected_currency ) {
		$this->gateway->method( 'get_upe_enabled_at_checkout_payment_method_ids' )->willReturn( [ WC_Stripe_Payment_Methods::BLIK ] );

		$order_id = null;

		if ( null !== $order_currency ) {
			$this->order->set_currency( $order_currency );
			$this->order->save();
			$order_id = $this->order->get_id();
		}

		$currency_callback = function () use ( $global_currency ) {
			return $global_currency;
		};
		add_filter( 'woocommerce_currency', $currency_callback );

		$test_request = function ( $preempt, $parsed_args, $url ) use ( $expected_currency ) {
			$this->assertEquals( $expected_currency, $parsed_args['body']['currency'] );

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode(
					[
						'id'            => 1,
						'client_secret' => '123',
					]
				),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		$this->mock_controller->create_payment_intent( $order_id, WC_Stripe_Payment_Methods::BLIK );

		remove_filter( 'woocommerce_currency', $currency_callback );
	}

	/**
	 * Data provider for test_create_payment_intent_chooses_currency.
	 *
	 * @return array[] [ order_currency, global_currency, expected_currency ]
	 */
	public function provide_create_payment_intent_currency_data() {
		return [
			'uses order currency when order exists' => [ 'USD', 'CAD', 'usd' ],
			'uses global currency without order'    => [ null, 'EUR', 'eur' ],
		];
	}

	/**
	 * Test that intents can only be created upfront for payment methods that do not support deferred intent creation.
	 *
	 * @param string|null $payment_method_type The requested payment method type.
	 * @dataProvider provide_unsupported_create_payment_intent_types
	 */
	public function test_create_payment_intent_rejects_deferred_or_invalid_payment_method_types( $payment_method_type ) {
		$this->gateway->method( 'get_upe_enabled_at_checkout_payment_method_ids' )->willReturn( [ WC_Stripe_Payment_Methods::CARD ] );

		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Unable to process your request.' );

		$this->mock_controller->create_payment_intent( $this->order->get_id(), $payment_method_type );
	}

	/**
	 * Data provider for test_create_payment_intent_rejects_deferred_or_invalid_payment_method_types.
	 *
	 * @return array[]
	 */
	public function provide_unsupported_create_payment_intent_types() {
		return [
			'card supports deferred intent creation' => [ WC_Stripe_Payment_Methods::CARD ],
			'missing payment method type'            => [ null ],
			'unknown payment method type'            => [ 'unknown' ],
		];
	}

	/**
	 * Test authorization for AJAX PaymentIntent creation against an existing order.
	 *
	 * @param string $payment_method_type Payment method requested by the caller.
	 * @param string $order_customer      Whether the order belongs to a guest or registered customer.
	 * @param string $current_customer    Whether the caller is a guest, the owner, or another customer.
	 * @param string $order_key_state     Whether the request includes no key, the correct key, or a wrong key.
	 * @param bool   $needs_payment       Whether the order still needs payment.
	 * @param bool   $expected_success    Whether intent creation should be allowed.
	 * @dataProvider provide_create_payment_intent_ajax_authorization_data
	 */
	public function test_create_payment_intent_ajax_authorization(
		string $payment_method_type,
		string $order_customer,
		string $current_customer,
		string $order_key_state,
		bool $needs_payment,
		bool $expected_success
	): void {
		$owner_id = $this->factory->user->create( [ 'role' => 'customer' ] );
		$other_id = $this->factory->user->create( [ 'role' => 'customer' ] );

		$order = WC_Helper_Order::create_order( 'guest' === $order_customer ? 0 : $owner_id );
		if ( ! $needs_payment ) {
			$order->set_status( 'completed' );
			$order->save();
		}

		switch ( $current_customer ) {
			case 'owner':
				$current_user_id = $owner_id;
				break;
			case 'other':
				$current_user_id = $other_id;
				break;
			case 'guest':
			default:
				$current_user_id = 0;
				break;
		}

		$order_key = null;
		if ( 'correct' === $order_key_state ) {
			$order_key = $order->get_order_key();
		} elseif ( 'wrong' === $order_key_state ) {
			$order_key = 'wc_order_wrong_key';
		}

		$controller = $this->getMockBuilder( WC_Stripe_Intent_Controller::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'create_payment_intent' ] )
			->getMock();

		$create_intent_expectation = $controller
			->expects( $expected_success ? $this->once() : $this->never() )
			->method( 'create_payment_intent' )
			->with( $order->get_id(), $payment_method_type );

		if ( $expected_success ) {
			$create_intent_expectation->willReturn(
				[
					'id'            => 'pi_authorized',
					'client_secret' => 'pi_authorized_secret',
				]
			);
		}

		$original_session = WC()->session;
		$session          = $this->getMockBuilder( WC_Session_Handler::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_customer_id' ] )
			->getMock();
		$session->method( 'get_customer_id' )
			->willReturn( $current_user_id > 0 ? (string) $current_user_id : 't_guest_session' );

		$notes_before  = count( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
		$status_before = $order->get_status();

		wp_set_current_user( $current_user_id );
		WC()->session = $session;

		try {
			$response = $this->run_create_payment_intent_ajax_request(
				$controller,
				$order->get_id(),
				$payment_method_type,
				$order_key
			);
		} finally {
			WC()->session = $original_session;
			wp_set_current_user( 0 );
		}

		$this->assertSame( $expected_success, $response['success'] );
		$this->assertSame( $expected_success ? [ 'pi_authorized' ] : [], $session->get( 'wc_stripe_created_payment_intent_ids', [] ) );

		if ( $expected_success ) {
			$this->assertSame( 'pi_authorized', $response['data']['id'] );
			return;
		}

		$this->assertSame(
			'Unable to process your request. Please reload the page and try again.',
			$response['data']['error']['message']
		);

		$final_order = wc_get_order( $order->get_id() );
		$this->assertSame( '', WC_Stripe_Order_Helper::get_instance()->get_stripe_intent_id( $final_order ) );
		$this->assertSame( $status_before, $final_order->get_status() );
		$this->assertSame( $notes_before, count( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) ) );
	}

	/**
	 * Data provider for AJAX PaymentIntent order authorization.
	 *
	 * @return array[]
	 */
	public function provide_create_payment_intent_ajax_authorization_data(): array {
		$scenarios = [
			//                                                              current, owner, order_key, needs_payment, should_succeed
			'guest cannot use a foreign guest order without its key'    => [ 'guest', 'guest', 'none', true, false ],
			'guest can use a guest order with its key'                  => [ 'guest', 'guest', 'correct', true, true ],
			'guest cannot use a guest order with the wrong key'         => [ 'guest', 'guest', 'wrong', true, false ],
			'guest cannot use a registered customer order with its key' => [ 'owner', 'guest', 'correct', true, false ],
			'other customer cannot use the owner order without its key' => [ 'owner', 'other', 'none', true, false ],
			'other customer cannot use the owner order with its key'    => [ 'owner', 'other', 'correct', true, false ],
			'owner can use their order without its key'                 => [ 'owner', 'owner', 'none', true, true ],
			'owner can use their order with its key'                    => [ 'owner', 'owner', 'correct', true, true ],
			'owner cannot use their order with the wrong key'           => [ 'owner', 'owner', 'wrong', true, false ],
			'owner cannot use an order that no longer requires payment' => [ 'owner', 'owner', 'correct', false, false ],
		];

		$data = [];
		foreach ( [ WC_Stripe_Payment_Methods::BLIK, WC_Stripe_Payment_Methods::ACSS_DEBIT ] as $payment_method_type ) {
			foreach ( $scenarios as $scenario_name => $scenario ) {
				$data[ $payment_method_type . ': ' . $scenario_name ] = array_merge( [ $payment_method_type ], $scenario );
			}
		}

		return $data;
	}

	/**
	 * Test that a missing order is rejected before PaymentIntent creation.
	 *
	 * @param string $payment_method_type Payment method requested by the caller.
	 * @dataProvider provide_nondeferred_payment_method_types
	 */
	public function test_create_payment_intent_ajax_rejects_missing_order( string $payment_method_type ): void {
		$controller = $this->getMockBuilder( WC_Stripe_Intent_Controller::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'create_payment_intent' ] )
			->getMock();
		$controller->expects( $this->never() )
			->method( 'create_payment_intent' );

		$response = $this->run_create_payment_intent_ajax_request(
			$controller,
			999999999,
			$payment_method_type,
			null
		);

		$this->assertFalse( $response['success'] );
		$this->assertSame(
			'Unable to process your request. Please reload the page and try again.',
			$response['data']['error']['message']
		);
	}

	/**
	 * Non-deferred payment methods that create their intents before checkout submission.
	 *
	 * @return array[]
	 */
	public function provide_nondeferred_payment_method_types(): array {
		return [
			'BLIK'       => [ WC_Stripe_Payment_Methods::BLIK ],
			'ACSS Debit' => [ WC_Stripe_Payment_Methods::ACSS_DEBIT ],
		];
	}

	/**
	 * Test that unsupported payment methods remain rejected after order authorization succeeds.
	 *
	 * @param string|null $payment_method_type Payment method requested by the caller.
	 * @dataProvider provide_unsupported_create_payment_intent_types
	 */
	public function test_create_payment_intent_ajax_rejects_deferred_or_invalid_payment_method_types( $payment_method_type ): void {
		$this->gateway->method( 'get_upe_enabled_at_checkout_payment_method_ids' )
			->willReturn( [ WC_Stripe_Payment_Methods::CARD ] );

		$http_request_count = 0;
		$count_http_request = static function () use ( &$http_request_count ) {
			++$http_request_count;
			return false;
		};
		add_filter( 'pre_http_request', $count_http_request );

		wp_set_current_user( 1 );
		try {
			$response = $this->run_create_payment_intent_ajax_request(
				$this->mock_controller,
				$this->order->get_id(),
				$payment_method_type,
				$this->order->get_order_key()
			);
		} finally {
			wp_set_current_user( 0 );
			remove_filter( 'pre_http_request', $count_http_request );
		}

		$this->assertFalse( $response['success'] );
		$this->assertSame( 0, $http_request_count );
		$this->assertSame( '', WC_Stripe_Order_Helper::get_instance()->get_stripe_intent_id( $this->order ) );
	}

	/**
	 * Run the PaymentIntent AJAX handler and decode its JSON response.
	 *
	 * @param WC_Stripe_Intent_Controller $controller          Controller under test.
	 * @param int                         $order_id             Order ID supplied by the caller.
	 * @param string|null                 $payment_method_type Payment method supplied by the caller.
	 * @param string|null                 $order_key           Order key supplied by the caller.
	 * @return array
	 */
	private function run_create_payment_intent_ajax_request(
		WC_Stripe_Intent_Controller $controller,
		int $order_id,
		$payment_method_type,
		?string $order_key
	): array {
		$original_post    = $_POST;
		$original_request = $_REQUEST;
		$request_data     = [
			'stripe_order_id'     => $order_id,
			'payment_method_type' => $payment_method_type,
			'_ajax_nonce'         => wp_create_nonce( 'wc_stripe_create_payment_intent_nonce' ),
		];

		if ( null !== $order_key ) {
			$request_data['order_key'] = $order_key;
		}

		$_POST    = $request_data;
		$_REQUEST = $request_data;

		Ajax_Test_Helper::init_hooks();
		$buffer_level = ob_get_level();
		ob_start();

		try {
			$controller->create_payment_intent_ajax();
			$output = ob_get_clean();
		} finally {
			while ( ob_get_level() > $buffer_level ) {
				ob_end_clean();
			}
			Ajax_Test_Helper::remove_hooks();
			$_POST    = $original_post;
			$_REQUEST = $original_request;
		}

		$response = json_decode( $output, true );
		$this->assertIsArray( $response );

		return $response;
	}

	/**
	 * Test that setup intents can only be created upfront for payment methods that do not support deferred intent creation.
	 *
	 * @param string|null $payment_method_type The requested payment method type.
	 * @dataProvider provide_unsupported_init_setup_intent_types
	 */
	public function test_init_setup_intent_rejects_deferred_or_invalid_payment_method_types( $payment_method_type ) {
		$this->expectException( Exception::class );
		$this->expectExceptionMessage( 'Unable to process your request.' );

		$this->mock_controller->init_setup_intent( $payment_method_type );
	}

	/**
	 * Data provider for test_init_setup_intent_rejects_deferred_or_invalid_payment_method_types.
	 *
	 * @return array[]
	 */
	public function provide_unsupported_init_setup_intent_types() {
		return [
			'card supports deferred intent creation' => [ WC_Stripe_Payment_Methods::CARD ],
			'missing payment method type'            => [ null ],
			'unknown payment method type'            => [ 'unknown' ],
		];
	}

	/**
	 * Test that create_payment_intent includes the bank statement descriptor for non-card
	 * payment methods that create their intent upfront (non-deferred, e.g. ACSS Debit and BLIK).
	 *
	 * @param string|null $payment_method_type The payment method type requested for the intent.
	 * @param string      $local_descriptor    The locally configured statement descriptor.
	 * @param array       $account_data        The Stripe account data to mock.
	 * @param string|null $expected_descriptor The expected statement_descriptor in the request, or null if it must not be set.
	 *
	 * @dataProvider provide_create_payment_intent_statement_descriptor_data
	 */
	public function test_create_payment_intent_statement_descriptor( $payment_method_type, $local_descriptor, $account_data, $expected_descriptor ) {
		$stripe_settings                         = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['statement_descriptor'] = $local_descriptor;
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$this->create_gateway_and_controller();

		$this->gateway->method( 'get_upe_enabled_at_checkout_payment_method_ids' )->willReturn( [ $payment_method_type ] );

		$request_body = null;
		$test_request = function ( $preempt, $parsed_args ) use ( &$request_body ) {
			$request_body = $parsed_args['body'];

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode(
					[
						'id'            => 'pi_mock',
						'client_secret' => 'cs_mock',
					]
				),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		$original_account = WC_Stripe::get_instance()->account;
		try {
			WC_Stripe::get_instance()->account = $this->getMockBuilder( 'WC_Stripe_Account' )
				->disableOriginalConstructor()
				->onlyMethods( [ 'get_cached_account_data' ] )
				->getMock();
			WC_Stripe::get_instance()->account->method( 'get_cached_account_data' )->willReturn( $account_data );

			$this->mock_controller->create_payment_intent( $this->order->get_id(), $payment_method_type );
		} finally {
			WC_Stripe::get_instance()->account = $original_account;
		}

		$this->assertIsArray( $request_body, 'The payment intent creation request should have been made.' );

		if ( null === $expected_descriptor ) {
			$this->assertArrayNotHasKey( 'statement_descriptor', $request_body );
		} else {
			$this->assertArrayHasKey( 'statement_descriptor', $request_body );
			$this->assertSame( $expected_descriptor, $request_body['statement_descriptor'] );
		}
	}

	/**
	 * Data provider for test_create_payment_intent_statement_descriptor.
	 *
	 * @return array[] [ payment_method_type, local_descriptor, account_data, expected_descriptor ]
	 */
	public function provide_create_payment_intent_statement_descriptor_data() {
		$account_with_descriptor = [
			'settings' => [
				'payments' => [
					'statement_descriptor' => 'ACCOUNT DESCRIPTOR',
				],
			],
		];

		return [
			'blik uses the local descriptor'          => [ WC_Stripe_UPE_Payment_Method_BLIK::STRIPE_ID, 'WOO STORE', $account_with_descriptor, 'WOO STORE' ],
			'acss falls back to account descriptor'   => [ WC_Stripe_UPE_Payment_Method_ACSS::STRIPE_ID, '', $account_with_descriptor, 'ACCOUNT DESCRIPTOR' ],
			'no descriptor available leaves it unset' => [ WC_Stripe_UPE_Payment_Method_BLIK::STRIPE_ID, '', [], null ],
		];
	}

	/**
	 * Test for `update_and_confirm_payment_intent` method.
	 *
	 * @param array $payment_information Payment information.
	 * @param object $payment_intent Payment intent.
	 * @param string|null $expected Expected result.
	 * @param string|null $expected_exception Expected exception.
	 * @return void
	 * @dataProvider provide_test_update_and_confirm_payment_intent
	 * @throws WC_Stripe_Exception If invalid payment method type is passed.
	 */
	public function test_update_and_confirm_payment_intent( $payment_information, $payment_intent, $expected = null, $expected_exception = null ) {
		$payment_information = array_merge( $payment_information, [ 'order' => $this->order ] );

		if ( $expected_exception ) {
			$this->expectException( $expected_exception );
		}

		$test_request = function () use ( $payment_intent ) {
			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode( $payment_intent ),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		$actual = $this->mock_controller->update_and_confirm_payment_intent( $payment_intent, $payment_information );
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * Provider for `test_update_and_confirm_payment_intent` method.
	 *
	 * @return array
	 */
	public function provide_test_update_and_confirm_payment_intent() {
		$payment_information_missing_params = [
			'capture_method'               => 'automatic',
			'shipping'                     => [],
			'selected_payment_type'        => WC_Stripe_Payment_Methods::CARD,
			'payment_method_types'         => [ WC_Stripe_Payment_Methods::CARD ],
			'level3'                       => [
				'line_items' => [
					[
						'product_code'        => '123',
						'product_description' => 'test',
						'unit_cost'           => 100,
						'quantity'            => 1,
					],
				],
			],
			'save_payment_method_to_store' => true,
		];

		$payment_information_regular = array_merge(
			$payment_information_missing_params,
			[
				'payment_method' => 'pm_123',
			]
		);

		$payment_intent_regular = [ 'id' => 'pi_123' ];
		$payment_intent_error   = (object) array_merge(
			$payment_intent_regular,
			[
				'error' => (object) [
					'message' => 'error',
				],
			]
		);
		return [
			'missing params'       => [
				'payment information' => $payment_information_missing_params,
				'payment intent'      => (object) $payment_intent_regular,
				'expected'            => null,
				'expected exception'  => WC_Stripe_Exception::class,
			],
			'payment intent error' => [
				'payment information' => $payment_information_regular,
				'payment intent'      => $payment_intent_error,
				'expected'            => $payment_intent_error,
			],
			'success'              => [
				'payment information' => $payment_information_regular,
				'payment intent'      => (object) $payment_intent_regular,
				'expected'            => (object) $payment_intent_regular,
			],
		];
	}

	/**
	 * Level3 data is card-only: the controller must persist the selected payment type to the
	 * order before the intent request so the level3 gate can exclude non-card methods.
	 *
	 * @param string|null $selected_payment_type The selected payment type posted with the confirmation token.
	 * @param string[]    $payment_method_types  The payment method types the request carries.
	 * @param bool        $expect_level3         Whether the outgoing request should carry level3 data.
	 * @dataProvider provide_test_confirmation_token_level3
	 */
	public function test_create_and_confirm_payment_intent_with_confirmation_token_gates_level3( $selected_payment_type, $payment_method_types, $expect_level3 ) {
		// The level3 gate only applies to US-based stores.
		update_option( 'woocommerce_default_country', 'US:CA' );

		$payment_information = $this->get_confirmation_token_payment_information( $selected_payment_type, $payment_method_types );
		// A null/empty selected type must not be written (nor fatal), leaving the meta empty.
		$expected_meta = is_string( $selected_payment_type ) ? $selected_payment_type : '';

		$requests_seen = [];
		$test_request  = function ( $preempt, $parsed_args, $url ) use ( &$requests_seen, $expected_meta ) {
			if ( false !== strpos( $url, 'payment_intents' ) ) {
				// The save must precede the request: webhooks triggered by the confirmation can
				// arrive while this call is still in flight and read the order from the database.
				$this->assertSame( $expected_meta, wc_get_order( $this->order->get_id() )->get_meta( '_stripe_upe_payment_type' ) );
				$requests_seen[] = $parsed_args['body'];
			}

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode( [ 'id' => 'pi_mock' ] ),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		$this->mock_controller->create_and_confirm_payment_intent( $payment_information );

		$this->assertCount( 1, $requests_seen );
		if ( $expect_level3 ) {
			$this->assertArrayHasKey( 'level3', $requests_seen[0] );
		} else {
			$this->assertArrayNotHasKey( 'level3', $requests_seen[0] );
		}
		// The in-memory order is what the level3 gate reads during this request; the freshly
		// loaded instance proves the type was also persisted for parallel requests (e.g. webhooks).
		$this->assertSame( $expected_meta, $this->order->get_meta( '_stripe_upe_payment_type' ) );
		$this->assertSame( $expected_meta, wc_get_order( $this->order->get_id() )->get_meta( '_stripe_upe_payment_type' ) );
	}

	/**
	 * Same as the create case: the confirm call on an existing intent must not carry level3
	 * data for non-card methods.
	 *
	 * @param string|null $selected_payment_type The selected payment type posted with the confirmation token.
	 * @param string[]    $payment_method_types  The payment method types the request carries.
	 * @param bool        $expect_level3         Whether the outgoing request should carry level3 data.
	 * @dataProvider provide_test_confirmation_token_level3
	 */
	public function test_update_and_confirm_payment_intent_with_confirmation_token_gates_level3( $selected_payment_type, $payment_method_types, $expect_level3 ) {
		// The level3 gate only applies to US-based stores.
		update_option( 'woocommerce_default_country', 'US:CA' );

		$payment_information = $this->get_confirmation_token_payment_information( $selected_payment_type, $payment_method_types );
		$payment_intent      = (object) [ 'id' => 'pi_mock' ];
		// A null/empty selected type must not be written (nor fatal), leaving the meta empty.
		$expected_meta = is_string( $selected_payment_type ) ? $selected_payment_type : '';

		$requests_seen = [];
		$test_request  = function ( $preempt, $parsed_args, $url ) use ( &$requests_seen, $expected_meta ) {
			if ( false !== strpos( $url, 'payment_intents/pi_mock/confirm' ) ) {
				// The save must precede the request: webhooks triggered by the confirmation can
				// arrive while this call is still in flight and read the order from the database.
				$this->assertSame( $expected_meta, wc_get_order( $this->order->get_id() )->get_meta( '_stripe_upe_payment_type' ) );
				$requests_seen[] = $parsed_args['body'];
			}

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode( [ 'id' => 'pi_mock' ] ),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		$this->mock_controller->update_and_confirm_payment_intent( $payment_intent, $payment_information );

		$this->assertCount( 1, $requests_seen );
		if ( $expect_level3 ) {
			$this->assertArrayHasKey( 'level3', $requests_seen[0] );
		} else {
			$this->assertArrayNotHasKey( 'level3', $requests_seen[0] );
		}
		// The in-memory order is what the level3 gate reads during this request; the freshly
		// loaded instance proves the type was also persisted for parallel requests (e.g. webhooks).
		$this->assertSame( $expected_meta, $this->order->get_meta( '_stripe_upe_payment_type' ) );
		$this->assertSame( $expected_meta, wc_get_order( $this->order->get_id() )->get_meta( '_stripe_upe_payment_type' ) );
	}

	/**
	 * Capture method on payment_information and the top-level capture_method expected
	 * in the confirm request: manual sends manual, automatic and method-level send none.
	 *
	 * @since x.x.x
	 * @dataProvider provide_confirmation_token_capture_methods
	 */
	public function test_confirmation_token_capture_method_on_retry( $capture_method, $expected_capture_method ) {
		$payment_information = $this->get_confirmation_token_payment_information( 'card', [ 'card', 'link' ] );
		if ( null !== $capture_method ) {
			$payment_information['capture_method'] = $capture_method;
		}

		$requests = [];
		$filter   = static function ( $preempt, $args, $url ) use ( &$requests ) {
			if ( WC_Stripe_API::ENDPOINT . 'payment_intents/pi_mock/confirm' !== $url ) {
				return $preempt;
			}
			$requests[] = $args['body'];
			return [
				'response' => [ 'code' => 200 ],
				'body'     => wp_json_encode( [ 'id' => 'pi_mock' ] ),
			];
		};
		add_filter( 'pre_http_request', $filter, 10, 3 );
		try {
			$this->mock_controller->update_and_confirm_payment_intent( (object) [ 'id' => 'pi_mock' ], $payment_information );
		} finally {
			remove_filter( 'pre_http_request', $filter );
		}

		$this->assertCount( 1, $requests );
		$this->assertSame( 'ctoken_mock', $requests[0]['confirmation_token'] );
		$this->assertSame( $expected_capture_method, $requests[0]['capture_method'] ?? null );
	}

	/**
	 * @since x.x.x
	 */
	public function provide_confirmation_token_capture_methods() {
		return [
			'manual capture'       => [ 'manual', 'manual' ],
			'automatic capture'    => [ 'automatic', null ],
			'method-level capture' => [ null, null ],
		];
	}

	/**
	 * Provider for the confirmation-token level3 gating tests.
	 *
	 * @return array
	 */
	public function provide_test_confirmation_token_level3() {
		return [
			'amazon_pay does not get level3'       => [ WC_Stripe_Payment_Methods::AMAZON_PAY, [ WC_Stripe_Payment_Methods::AMAZON_PAY ], false ],
			// Link's selected type depends on the gateway: OCS resolves it from the payment method
			// object as 'link', while base UPE maps ECE Link submissions to 'card' (the intent then
			// carries [card, link], which Stripe accepts level3 for).
			'link (OCS) does not get level3'       => [ WC_Stripe_Payment_Methods::LINK, [ WC_Stripe_Payment_Methods::LINK ], false ],
			'link (base UPE) keeps level3 as card' => [ WC_Stripe_Payment_Methods::CARD, [ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::LINK ], true ],
			'card keeps level3'                    => [ WC_Stripe_Payment_Methods::CARD, [ WC_Stripe_Payment_Methods::CARD ], true ],
			// Unknown selected types must not fatal; the gate then falls back to its legacy card
			// default. The request still carries a concrete type, as real payloads always do.
			'empty type keeps level3'              => [ '', [ WC_Stripe_Payment_Methods::CARD ], true ],
			'null type keeps level3'               => [ null, [ WC_Stripe_Payment_Methods::CARD ], true ],
		];
	}

	/**
	 * Payment information mirroring what the ECE confirmation-token flow prepares: a confirmation
	 * token instead of a payment method ID, and no UPE payment type persisted on the order yet.
	 *
	 * @param string|null $selected_payment_type The selected payment type.
	 * @param string[]    $payment_method_types  The payment method types for the request.
	 * @return array
	 */
	private function get_confirmation_token_payment_information( $selected_payment_type, $payment_method_types ) {
		return [
			'amount'                        => 100,
			'confirmation_token'            => 'ctoken_mock',
			'currency'                      => WC_Stripe_Currency_Code::UNITED_STATES_DOLLAR,
			'customer'                      => 'cus_mock',
			'level3'                        => [
				'line_items' => [
					[
						'product_code'        => 'ABC123',
						'product_description' => 'Test Product',
						'unit_cost'           => 100,
						'quantity'            => 1,
					],
				],
			],
			'metadata'                      => [ '_stripe_metadata' => '123' ],
			'order'                         => $this->order,
			'shipping'                      => [],
			'selected_payment_type'         => $selected_payment_type,
			'payment_method_types'          => $payment_method_types,
			'return_url'                    => 'https://example.com/return',
			'is_using_saved_payment_method' => false,
			'save_payment_method_to_store'  => false,
			'has_subscription'              => false,
		];
	}

	/**
	 * Test for setting the `setup_future_usage` parameter in the
	 *  create_and_confirm_payment_intent intent creation request.
	 */
	public function test_intent_creation_request_setup_future_usage() {
		$payment_information = [
			'amount'                        => 100,
			'capture_method'                => 'automatic',
			'currency'                      => WC_Stripe_Currency_Code::UNITED_STATES_DOLLAR,
			'customer'                      => 'cus_mock',
			'level3'                        => [
				'line_items' => [
					[
						'product_code'        => 'ABC123',
						'product_description' => 'Test Product',
						'unit_cost'           => 100,
						'quantity'            => 1,
					],
				],
			],
			'metadata'                      => [ '_stripe_metadata' => '123' ],
			'order'                         => $this->order,
			'payment_method'                => 'pm_mock',
			'shipping'                      => [],
			'selected_payment_type'         => WC_Stripe_Payment_Methods::CARD,
			'payment_method_types'          => [ WC_Stripe_Payment_Methods::CARD ],
			'is_using_saved_payment_method' => false,
		];

		$payment_information['save_payment_method_to_store'] = true;
		$payment_information['has_subscription']             = false;
		$this->check_setup_future_usage_off_session( $payment_information );

		// If order has subscription, setup_future_usage should be off_session,
		// regardless of save_payment_method_to_store, which may be false
		// if using an already saved payment method.
		$payment_information['save_payment_method_to_store'] = false;
		$payment_information['has_subscription']             = true;
		$this->check_setup_future_usage_off_session( $payment_information );
	}

	private function check_setup_future_usage_off_session( $payment_information ) {
		$test_request = function ( $preempt, $parsed_args, $url ) {
			$this->assertEquals( 'off_session', $parsed_args['body']['setup_future_usage'] );

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode( [] ),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		$this->mock_controller->create_and_confirm_payment_intent( $payment_information );
	}

	/**
	 * Test presence of idempotency key when sending the payment intent request.
	 */
	public function test_idempotency_key_for_create_and_confirm_payment_intent() {
		$payment_information = [
			'amount'                        => 100,
			'capture_method'                => 'automatic',
			'currency'                      => WC_Stripe_Currency_Code::UNITED_STATES_DOLLAR,
			'customer'                      => 'cus_mock',
			'level3'                        => [
				'line_items' => [
					[
						'product_code'        => 'ABC123',
						'product_description' => 'Test Product',
						'unit_cost'           => 100,
						'quantity'            => 1,
					],
				],
			],
			'metadata'                      => [ '_stripe_metadata' => '123' ],
			'order'                         => $this->order,
			'payment_method'                => 'pm_mock',
			'shipping'                      => [],
			'selected_payment_type'         => WC_Stripe_Payment_Methods::CARD,
			'payment_method_types'          => [ WC_Stripe_Payment_Methods::CARD ],
			'is_using_saved_payment_method' => false,
			'save_payment_method_to_store'  => true,
		];

		$test_request = function ( $preempt, $parsed_args, $url ) {
			$this->assertNotEmpty( $parsed_args['headers']['Idempotency-Key'] );

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode( [] ),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		$this->mock_controller->create_and_confirm_payment_intent( $payment_information );
	}

	/**
	 * When the Dynamic Payment Methods flag is set, the request drops payment_method_types in favour
	 * of automatic_payment_methods, carries the exclusion list, and includes the return_url that
	 * allow_redirects requires.
	 */
	public function test_create_and_confirm_payment_intent_with_automatic_payment_methods() {
		$excluded = [ WC_Stripe_Payment_Methods::AMAZON_PAY, 'konbini' ];

		$payment_information                                  = $this->get_base_payment_information();
		$payment_information['automatic_payment_methods']     = true;
		$payment_information['excluded_payment_method_types'] = $excluded;
		$payment_information['return_url']                    = 'https://example.com/return';

		$test_request = function ( $preempt, $parsed_args, $url ) use ( $excluded ) {
			$body = $parsed_args['body'];

			$this->assertArrayNotHasKey( 'payment_method_types', $body );
			$this->assertSame(
				[
					'enabled'         => 'true',
					'allow_redirects' => 'always',
				],
				$body['automatic_payment_methods']
			);
			$this->assertSame( $excluded, $body['excluded_payment_method_types'] );
			$this->assertSame( 'https://example.com/return', $body['return_url'] );

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode( [] ),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		$this->mock_controller->create_and_confirm_payment_intent( $payment_information );
	}

	/**
	 * Dynamic Payment Methods intents always include `card`, and Stripe rejects a full
	 * statement_descriptor on them, so it is dropped there and kept otherwise.
	 *
	 * @param bool $automatic_payment_methods Whether the intent uses Dynamic Payment Methods.
	 * @param bool $expect_descriptor         Whether statement_descriptor must be sent.
	 *
	 * @dataProvider provide_statement_descriptor_with_automatic_payment_methods_data
	 *
	 * @return void
	 */
	public function test_create_and_confirm_payment_intent_statement_descriptor_with_automatic_payment_methods( bool $automatic_payment_methods, bool $expect_descriptor ): void {
		$payment_information                          = $this->get_base_payment_information();
		$payment_information['selected_payment_type'] = WC_Stripe_Payment_Methods::KLARNA;
		$payment_information['payment_method_types']  = [ WC_Stripe_Payment_Methods::KLARNA ];
		$payment_information['statement_descriptor']  = 'MY STORE';
		$payment_information['return_url']            = 'https://example.com/return';
		if ( $automatic_payment_methods ) {
			$payment_information['automatic_payment_methods'] = true;
		}

		$test_request = function ( $preempt, $parsed_args, $url ) use ( $expect_descriptor ) {
			$body = $parsed_args['body'];

			if ( $expect_descriptor ) {
				$this->assertSame( 'MY STORE', $body['statement_descriptor'] );
			} else {
				$this->assertArrayNotHasKey( 'statement_descriptor', $body );
			}

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode( [] ),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		$this->mock_controller->create_and_confirm_payment_intent( $payment_information );
	}

	/**
	 * Data provider for test_create_and_confirm_payment_intent_statement_descriptor_with_automatic_payment_methods.
	 *
	 * @return array<string, array{0: bool, 1: bool}>
	 */
	public function provide_statement_descriptor_with_automatic_payment_methods_data(): array {
		return [
			'dynamic payment methods' => [ true, false ],
			'explicit method types'   => [ false, true ],
		];
	}

	/**
	 * Without the flag, the request keeps the explicit payment_method_types list and sends no
	 * automatic_payment_methods.
	 */
	public function test_create_and_confirm_payment_intent_without_automatic_payment_methods() {
		$payment_information = $this->get_base_payment_information();

		$test_request = function ( $preempt, $parsed_args, $url ) {
			$body = $parsed_args['body'];

			$this->assertSame( [ WC_Stripe_Payment_Methods::CARD ], $body['payment_method_types'] );
			$this->assertArrayNotHasKey( 'automatic_payment_methods', $body );
			$this->assertArrayNotHasKey( 'excluded_payment_method_types', $body );

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode( [] ),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		$this->mock_controller->create_and_confirm_payment_intent( $payment_information );
	}

	/**
	 * `use_stripe_sdk` from the payment information must be forwarded on the payment intent
	 * request: without it, an intent confirmed with a return_url (the Dynamic Payment Methods
	 * shape) gets a hosted redirect next action for 3DS instead of the SDK-handled modal.
	 *
	 * @param string|null $use_stripe_sdk The value in the payment information, null when not set.
	 *
	 * @dataProvider provide_create_and_confirm_payment_intent_use_stripe_sdk
	 */
	public function test_create_and_confirm_payment_intent_forwards_use_stripe_sdk( $use_stripe_sdk ) {
		$payment_information                              = $this->get_base_payment_information();
		$payment_information['automatic_payment_methods'] = true;
		$payment_information['return_url']                = 'https://example.com/return';

		if ( null !== $use_stripe_sdk ) {
			$payment_information['use_stripe_sdk'] = $use_stripe_sdk;
		}

		$test_request = function ( $preempt, $parsed_args, $url ) use ( $use_stripe_sdk ) {
			$body = $parsed_args['body'];

			if ( null === $use_stripe_sdk ) {
				$this->assertArrayNotHasKey( 'use_stripe_sdk', $body );
			} else {
				$this->assertSame( $use_stripe_sdk, $body['use_stripe_sdk'] );
			}

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode( [] ),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		$this->mock_controller->create_and_confirm_payment_intent( $payment_information );
	}

	/**
	 * Provider for `test_create_and_confirm_payment_intent_forwards_use_stripe_sdk`.
	 *
	 * @return array
	 */
	public function provide_create_and_confirm_payment_intent_use_stripe_sdk() {
		return [
			'forwarded when set'   => [ 'true' ],
			'omitted when not set' => [ null ],
		];
	}

	/**
	 * When using Dynamic Payment Methods, we must specify the merchant's Payment Method Configuration.
	 *
	 * @param bool        $automatic_payment_methods Whether the intent uses Dynamic Payment Methods.
	 * @param string|null $configuration_id          The cached PMC ID, or null when PMC is disabled or unavailable.
	 * @param string|null $expected_configuration_id The expected payment_method_configuration, or null when it must be omitted.
	 *
	 * @dataProvider provide_create_and_confirm_payment_intent_payment_method_configuration_data
	 *
	 * @return void
	 */
	public function test_create_and_confirm_payment_intent_payment_method_configuration( bool $automatic_payment_methods, ?string $configuration_id, ?string $expected_configuration_id ): void {
		WC_Stripe_Payment_Method_Configurations::clear_payment_method_configuration_cache();
		if ( null === $configuration_id ) {
			PMC_Test_Helper::disable_pmc();
		} else {
			PMC_Test_Helper::enable_pmc( true );
			PMC_Test_Helper::cache_mocked_configuration( $configuration_id );
		}

		$payment_information = $this->get_base_payment_information();
		if ( $automatic_payment_methods ) {
			$payment_information['automatic_payment_methods'] = true;
			$payment_information['return_url']                = 'https://example.com/return';
		}

		$captured_body = null;
		$test_request  = function ( $preempt, $parsed_args, $url ) use ( &$captured_body ) {
			if ( false !== strpos( $url, 'payment_intents' ) ) {
				$captured_body = $parsed_args['body'];
			}

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode( [] ),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		try {
			$this->mock_controller->create_and_confirm_payment_intent( $payment_information );
		} finally {
			remove_filter( 'pre_http_request', $test_request, 10 );
			WC_Stripe_Payment_Method_Configurations::clear_payment_method_configuration_cache();
		}

		$this->assertIsArray( $captured_body );
		if ( null === $expected_configuration_id ) {
			$this->assertArrayNotHasKey( 'payment_method_configuration', $captured_body );
		} else {
			$this->assertArrayHasKey( 'payment_method_configuration', $captured_body );
			$this->assertSame( $expected_configuration_id, $captured_body['payment_method_configuration'] );
		}
	}

	/**
	 * Data provider for test_create_and_confirm_payment_intent_payment_method_configuration.
	 *
	 * @return array<string, array{0: bool, 1: string|null, 2: string|null}>
	 */
	public function provide_create_and_confirm_payment_intent_payment_method_configuration_data(): array {
		return [
			'dynamic payment methods with configuration'    => [ true, 'pmc_test_123', 'pmc_test_123' ],
			'dynamic payment methods without configuration' => [ true, null, null ],
			'explicit method types with configuration'      => [ false, 'pmc_test_123', null ],
		];
	}

	/**
	 * Minimal valid payment information for a card create_and_confirm_payment_intent request.
	 *
	 * @return array
	 */
	private function get_base_payment_information() {
		return [
			'amount'                        => 100,
			'capture_method'                => 'automatic',
			'currency'                      => WC_Stripe_Currency_Code::UNITED_STATES_DOLLAR,
			'customer'                      => 'cus_mock',
			'level3'                        => [],
			'metadata'                      => [ '_stripe_metadata' => '123' ],
			'order'                         => $this->order,
			'payment_method'                => 'pm_mock',
			'shipping'                      => [],
			'selected_payment_type'         => WC_Stripe_Payment_Methods::CARD,
			'payment_method_types'          => [ WC_Stripe_Payment_Methods::CARD ],
			'is_using_saved_payment_method' => false,
			'save_payment_method_to_store'  => false,
			'has_subscription'              => false,
		];
	}

	/**
	 * Test for create_and_confirm_setup_intent method.
	 */
	public function test_create_and_confirm_setup_intent() {
		$payment_information = [
			'payment_method'        => 'pm_mock',
			'customer'              => 'cus_mock',
			'selected_payment_type' => WC_Stripe_Payment_Methods::CARD,
			'payment_method_types'  => [ WC_Stripe_Payment_Methods::CARD ],
			'return_url'            => 'https://example.com/return',
			'order'                 => $this->order,
			'use_stripe_sdk'        => 'true',
		];

		$test_request = function ( $preempt, $parsed_args, $url ) {
			// Verify the request is made to the setup_intents endpoint
			$this->assertStringContainsString( 'setup_intents', $url );

			// Verify required parameters
			$this->assertEquals( 'pm_mock', $parsed_args['body']['payment_method'] );
			$this->assertEquals( 'cus_mock', $parsed_args['body']['customer'] );
			$this->assertEquals( 'true', $parsed_args['body']['confirm'] );
			$this->assertEquals( 'true', $parsed_args['body']['use_stripe_sdk'] );
			// Return URL should not be included for card payment.
			$this->assertArrayNotHasKey( 'return_url', $parsed_args['body'] );

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode(
					[
						'id'            => 'seti_mock',
						'client_secret' => 'secret_mock',
						'status'        => 'succeeded',
					]
				),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );
		$result = $this->mock_controller->create_and_confirm_setup_intent( $payment_information );

		$this->assertEquals( 'seti_mock', $result->id );
		$this->assertEquals( 'secret_mock', $result->client_secret );
		$this->assertEquals( 'succeeded', $result->status );
	}

	/**
	 * Test that SEPA setup intents include mandate data.
	 */
	public function test_create_and_confirm_setup_intent_with_sepa() {
		$payment_information = [
			'payment_method'        => 'pm_mock',
			'customer'              => 'cus_mock',
			'selected_payment_type' => WC_Stripe_Payment_Methods::SEPA_DEBIT,
			'payment_method_types'  => [ WC_Stripe_Payment_Methods::SEPA_DEBIT ],
			'return_url'            => 'https://example.com/return',
			'order'                 => $this->order,
			'use_stripe_sdk'        => 'true',
		];

		$test_request = function ( $preempt, $parsed_args, $url ) {
			// Verify mandate data is included for SEPA
			$this->assertArrayHasKey( 'mandate_data', $parsed_args['body'] );

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode(
					[
						'id'            => 'seti_mock',
						'client_secret' => 'secret_mock',
						'status'        => 'succeeded',
					]
				),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );
		$result = $this->mock_controller->create_and_confirm_setup_intent( $payment_information );

		$this->assertEquals( 'seti_mock', $result->id );
	}

	/**
	 * Test that Boleto setup intents have delayed confirmation.
	 */
	public function test_create_and_confirm_setup_intent_with_boleto() {
		$payment_information = [
			'payment_method'        => 'pm_mock',
			'customer'              => 'cus_mock',
			'selected_payment_type' => WC_Stripe_Payment_Methods::BOLETO,
			'payment_method_types'  => [ WC_Stripe_Payment_Methods::BOLETO ],
			'return_url'            => 'https://example.com/return',
			'order'                 => $this->order,
			'use_stripe_sdk'        => 'true',
		];

		$test_request = function ( $preempt, $parsed_args, $url ) {
			// Verify confirmation is delayed for Boleto
			$this->assertEquals( 'false', $parsed_args['body']['confirm'] );
			// Return URL should not be included when confirm is false
			$this->assertArrayNotHasKey( 'return_url', $parsed_args['body'] );

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode(
					[
						'id'            => 'seti_mock',
						'client_secret' => 'secret_mock',
						'status'        => 'requires_confirmation',
					]
				),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );
		$result = $this->mock_controller->create_and_confirm_setup_intent( $payment_information );

		$this->assertEquals( 'requires_confirmation', $result->status );
	}

	/**
	 * Test error handling in setup intent creation.
	 */
	public function test_create_and_confirm_setup_intent_error() {
		$payment_information = [
			'payment_method'        => 'pm_mock',
			'customer'              => 'cus_mock',
			'selected_payment_type' => WC_Stripe_Payment_Methods::CARD,
			'payment_method_types'  => [ WC_Stripe_Payment_Methods::CARD ],
			'return_url'            => 'https://example.com/return',
			'order'                 => $this->order,
			'use_stripe_sdk'        => 'true',
		];

		$test_request = function ( $preempt, $parsed_args, $url ) {
			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode(
					[
						'error' => [
							'message' => 'Invalid payment method',
						],
					]
				),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		$this->expectException( WC_Stripe_Exception::class );
		$this->mock_controller->create_and_confirm_setup_intent( $payment_information );
	}

	/**
	 * Test mandate options for card payment method in setup intent for subscription.
	 */
	public function test_mandate_options_for_card_setup_intent_for_subscription() {
		// create a subscription
		$subscription = new WC_Subscription();
		$subscription->set_status( 'active' );
		$subscription->set_total( 100 );
		$subscription->set_currency( 'USD' );
		$subscription->set_customer_id( 'cus_mock' );
		$subscription->set_payment_method( 'pm_mock' );
		$subscription->save();

		WC_Subscriptions_Switcher::$cart_contains_switches         = false;
		WC_Subscriptions_Helpers::$wcs_get_subscriptions_for_order = [ $subscription ];

		// Manually add the subscription filter that would normally be added by maybe_init_subscriptions()
		add_filter( 'wc_stripe_generate_create_intent_request', [ $this->gateway, 'add_subscription_information_to_intent' ], 10, 4 );

		$payment_information = [
			'payment_method'        => 'pm_mock',
			'customer'              => 'cus_mock',
			'selected_payment_type' => WC_Stripe_Payment_Methods::CARD,
			'payment_method_types'  => [ WC_Stripe_Payment_Methods::CARD ],
			'return_url'            => 'https://example.com/return',
			'order'                 => $subscription,
			'use_stripe_sdk'        => 'true',
		];

		$test_request = function ( $preempt, $parsed_args, $url ) {
			// Verify card mandate options are present
			$this->assertArrayHasKey( 'payment_method_options', $parsed_args['body'] );
			$this->assertArrayHasKey( WC_Stripe_Payment_Methods::CARD, $parsed_args['body']['payment_method_options'] );

			// Verify mandate options for card include currency
			$this->assertArrayHasKey( 'mandate_options', $parsed_args['body']['payment_method_options'][ WC_Stripe_Payment_Methods::CARD ] );
			$this->assertArrayHasKey( 'currency', $parsed_args['body']['payment_method_options'][ WC_Stripe_Payment_Methods::CARD ]['mandate_options'] );

			// Verify currency matches order currency
			$this->assertEquals(
				strtolower( $this->order->get_currency() ),
				$parsed_args['body']['payment_method_options'][ WC_Stripe_Payment_Methods::CARD ]['mandate_options']['currency']
			);

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode(
					[
						'id'            => 'seti_mock',
						'client_secret' => 'secret_mock',
						'status'        => 'succeeded',
					]
				),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );
		$result = $this->mock_controller->create_and_confirm_setup_intent( $payment_information );

		$this->assertEquals( 'succeeded', $result->status );
	}

	/**
	 * Test that rate limiting works after a failed attempt.
	 */
	public function test_rate_limiting_on_consecutive_failed_calls() {
		Ajax_Test_Helper::init_hooks();

		wp_set_current_user( 1 );
		$_POST['wc-stripe-payment-method'] = 'pm_test_123';
		$_POST['wc-stripe-payment-type']   = WC_Stripe_Payment_Methods::CARD;
		// First call with invalid nonce - should fail and trigger rate limiting
		$_POST['_ajax_nonce'] = 'invalid_nonce';

		ob_start();
		$this->mock_controller->create_and_confirm_setup_intent_ajax();
		$output   = ob_get_clean();
		$response = json_decode( $output, true );
		$this->assertFalse( $response['success'] );
		$this->assertArrayHasKey( 'error', $response['data'] );
		$this->assertEquals( 'Unable to verify your request. Please refresh the page and try again.', $response['data']['error']['message'] );

		// Second call should fail due to rate limiting, regardless of nonce.
		$_POST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_create_and_confirm_setup_intent_nonce' );

		ob_start();
		$this->mock_controller->create_and_confirm_setup_intent_ajax();
		$output = ob_get_clean();

		$response = json_decode( $output, true );
		$this->assertFalse( $response['success'] );
		$this->assertArrayHasKey( 'error', $response['data'] );
		$this->assertEquals( 'You cannot add a new payment method so soon after the previous one.', $response['data']['error']['message'] );

		Ajax_Test_Helper::remove_hooks();
	}

	/**
	 * Create a subscription and configure the wcs_get_subscription mock to return it.
	 *
	 * @param int $owner_id User ID who owns the subscription.
	 * @return WC_Subscription
	 */
	private function create_mock_subscription( int $owner_id ): WC_Subscription {
		$subscription = new WC_Subscription();
		$subscription->set_customer_id( $owner_id );
		$subscription->set_status( 'active' );
		$subscription->save();

		WC_Subscriptions::set_wcs_get_subscription(
			function ( $id ) use ( $subscription ) {
				return ( (int) $id === $subscription->get_id() ) ? $subscription : false;
			}
		);

		return $subscription;
	}

	/**
	 * The Stripe error message of a failed intent is written to the log, and the shopper gets a notice.
	 *
	 * @since x.x.x
	 * @dataProvider provide_failed_intents_with_error
	 *
	 * @param float  $order_total     Order total; 0 makes the handler retrieve a setup intent.
	 * @param string $intent_type     Stripe object type of the intent.
	 * @param string $error_field     Field that carries the error on that object.
	 * @param array  $error           The error Stripe returns in that field.
	 * @param string $expected_log    Text expected after the log line's prefix.
	 * @param string $expected_notice Expected shopper notice.
	 */
	public function test_update_failed_order_logs_the_stripe_error_message( float $order_total, string $intent_type, string $error_field, array $error, string $expected_log, string $expected_notice = "We're not able to process this payment. Please try again later." ): void {
		wp_set_current_user( 0 );
		Ajax_Test_Helper::init_hooks();
		$original_post    = $_POST;
		$original_request = $_REQUEST;
		$order            = WC_Helper_Order::create_order( 0 );
		$intent_id        = 'payment_intent' === $intent_type ? 'pi_declined' : 'seti_declined';
		$order->set_payment_method( 'stripe' );
		$order->set_total( $order_total );
		$order->update_meta_data( '_stripe_intent_id', $intent_id );
		$order->save();

		$intent          = [
			'id'         => $intent_id,
			'object'     => $intent_type,
			'status'     => 'requires_payment_method',
			$error_field => $error,
		];
		$api_response    = function ( $preempt, $args, $url ) use ( $intent, $intent_id ) {
			if ( false === strpos( $url, '/' . $intent_id ) ) {
				return $preempt;
			}
			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [],
				'body'     => wp_json_encode( $intent ),
			];
		};
		$logged          = [];
		$log_listener    = function ( $message ) use ( &$logged ) {
			$logged[] = $message;
			return $message;
		};
		$notices         = [];
		$notice_listener = function ( $message ) use ( &$notices ) {
			$notices[] = $message;
			return $message;
		};
		add_filter( 'pre_http_request', $api_response, 10, 3 );
		add_filter( 'woocommerce_logger_log_message', $log_listener );
		add_filter( 'woocommerce_add_error', $notice_listener );
		$_POST                   = [
			'order_id'  => $order->get_id(),
			'intent_id' => $intent_id,
		];
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_failed_order_nonce' );

		ob_start();
		try {
			$this->mock_controller->update_failed_order_ajax();
		} finally {
			ob_end_clean();
			remove_filter( 'pre_http_request', $api_response, 10 );
			remove_filter( 'woocommerce_logger_log_message', $log_listener );
			remove_filter( 'woocommerce_add_error', $notice_listener );
			Ajax_Test_Helper::remove_hooks();
			$_POST    = $original_post;
			$_REQUEST = $original_request;
		}

		// The logger prefixes each entry with a request ID, so only the end of the entry is compared.
		// WooCommerce runs the filter once per log handler, so the same entry can be captured more than once.
		$logged_entries_with_expected_message = array_filter(
			$logged,
			function ( $logged_entry ) use ( $expected_log ) {
				return str_ends_with( $logged_entry, 'Error when processing payment: ' . $expected_log );
			}
		);
		$this->assertNotEmpty( $logged_entries_with_expected_message );
		$this->assertContains( $expected_notice, $notices );
		$this->assertSame( 'failed', wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * Data provider for {@see test_update_failed_order_logs_the_stripe_error_message()}.
	 *
	 * @since x.x.x
	 */
	public function provide_failed_intents_with_error(): array {
		$message = 'Your card was declined.';
		$error   = [
			'code'    => 'card_declined',
			'message' => $message,
		];

		$error_without_message = [
			'code'    => 'card_declined',
			'message' => null,
		];

		$error_without_message_and_code = [
			'type' => 'card_error',
		];

		return [
			'mapped card decline'                    => [ 10.0, 'payment_intent', 'last_payment_error', [ 'type' => 'card_error' ] + $error, $message, 'The card was declined.' ],
			'non-card error'                         => [ 10.0, 'payment_intent', 'last_payment_error', [ 'type' => 'api_error' ] + $error, $message ],
			'payment intent with last_payment_error' => [ 10.0, 'payment_intent', 'last_payment_error', $error, $message ],
			'payment intent with error'              => [ 10.0, 'payment_intent', 'error', $error, $message ],
			'setup intent with last_setup_error'     => [ 0.0, 'setup_intent', 'last_setup_error', $error, $message ],
			'setup intent with error'                => [ 0.0, 'setup_intent', 'error', $error, $message ],
			'error without a message'                => [ 10.0, 'payment_intent', 'last_payment_error', $error_without_message, 'card_declined' ],
			'error without a message and code'       => [ 10.0, 'payment_intent', 'last_payment_error', $error_without_message_and_code, 'no message' ],
		];
	}

	/**
	 * @since x.x.x
	 * @dataProvider provide_unpaid_failed_order_requests
	 * @param bool   $has_failed_charge Whether an earlier attempt produced a declined charge.
	 * @param string $capture_setting   Automatic or manual capture setting.
	 */
	public function test_update_failed_order_does_not_authorize_unpaid_order( bool $has_failed_charge, string $capture_setting ): void {
		wp_set_current_user( 0 );
		Ajax_Test_Helper::init_hooks();
		$original_post    = $_POST;
		$original_request = $_REQUEST;
		$order            = WC_Helper_Order::create_order( 0 );
		$intent_id        = 'pi_unpaid';
		$order->set_payment_method( 'stripe' );
		$order->update_meta_data( '_stripe_intent_id', $intent_id );
		$order->save();
		$this->gateway->settings['capture'] = $capture_setting;

		$intent       = [
			'id'                 => $intent_id,
			'object'             => 'payment_intent',
			'status'             => 'requires_action',
			'last_payment_error' => null,
			'error'              => null,
			'latest_charge'      => $has_failed_charge ? 'ch_declined' : null,
		];
		$api_response = function ( $preempt, $args, $url ) use ( $intent, $intent_id ) {
			if ( false !== strpos( $url, 'charges/ch_declined' ) ) {
				return [
					'response' => [ 'code' => 200 ],
					'headers'  => [],
					'body'     => wp_json_encode(
						[
							'id'       => 'ch_declined',
							'captured' => false,
							'status'   => 'failed',
						]
					),
				];
			}
			if ( false === strpos( $url, 'payment_intents/' . $intent_id ) ) {
				return $preempt;
			}
			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [],
				'body'     => wp_json_encode( $intent ),
			];
		};
		add_filter( 'pre_http_request', $api_response, 10, 3 );
		$_POST                   = [
			'order_id'  => $order->get_id(),
			'intent_id' => $intent_id,
		];
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_failed_order_nonce' );

		ob_start();
		try {
			$this->mock_controller->update_failed_order_ajax();
		} finally {
			ob_end_clean();
			remove_filter( 'pre_http_request', $api_response, 10 );
			Ajax_Test_Helper::remove_hooks();
			$_POST    = $original_post;
			$_REQUEST = $original_request;
		}

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'failed', $order->get_status() );
		$this->assertSame( '', $order->get_transaction_id() );
		$this->assertSame( '', $order->get_meta( '_stripe_charge_captured' ) );
		$this->assertNull( $order->get_date_paid() );
		$this->assertFalse( $order->get_data_store()->get_stock_reduced( $order->get_id() ) );
		foreach ( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) as $note ) {
			$this->assertStringNotContainsString( 'Stripe charge authorized', $note->content );
		}
	}

	public function provide_unpaid_failed_order_requests(): array {
		return [
			'no charge, automatic capture'     => [ false, 'yes' ],
			'no charge, manual capture'        => [ false, 'no' ],
			'failed charge, automatic capture' => [ true, 'yes' ],
			'failed charge, manual capture'    => [ true, 'no' ],
		];
	}

	/**
	 * Test that update_order_status_ajax does not fail the order when a customer cancels the payment
	 * (e.g. closes the Klarna popup), and returns an appropriate JSON error response.
	 */
	public function test_update_order_status_ajax_cancellation_does_not_fail_order() {
		Ajax_Test_Helper::init_hooks();

		$order    = WC_Helper_Order::create_order();
		$order_id = $order->get_id();

		$intent_id = 'pi_mock_cancel';
		$order->update_meta_data( '_stripe_intent_id', $intent_id );
		$order->save();

		$gateway = $this->getMockBuilder( 'WC_Stripe_UPE_Payment_Gateway' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'process_order_for_confirmed_intent' ] )
			->getMock();

		$gateway->expects( $this->once() )
			->method( 'process_order_for_confirmed_intent' )
			->willThrowException( new WC_Stripe_Payment_Cancelled_Exception( 'Customer cancelled checkout on Klarna' ) );

		$controller = $this->getMockBuilder( 'WC_Stripe_Intent_Controller' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_gateway' ] )
			->getMock();

		$controller->expects( $this->any() )
			->method( 'get_gateway' )
			->willReturn( $gateway );

		$_POST['order_id']       = $order_id;
		$_POST['intent_id']      = $intent_id;
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_order_status_nonce' );

		ob_start();
		$controller->update_order_status_ajax();
		$output   = ob_get_clean();
		$response = json_decode( $output, true );

		// Response must indicate failure so the frontend can show a message.
		$this->assertFalse( $response['success'] );
		$this->assertArrayHasKey( 'error', $response['data'] );
		$this->assertStringContainsString( 'cancelled', strtolower( $response['data']['error']['message'] ) );

		// Order must NOT be set to failed — the customer should be able to retry.
		$final_order = wc_get_order( $order_id );
		$this->assertNotEquals( 'failed', $final_order->get_status() );

		Ajax_Test_Helper::remove_hooks();
	}

	/**
	 * A request whose intent_id does not match the order's stored intent (an attacker replaying a
	 * valid generic guest nonce against a victim order_id) must be rejected before any order
	 * mutation: the order is not set to failed and no note is added to it.
	 */
	public function test_update_order_status_ajax_intent_mismatch_does_not_fail_order() {
		Ajax_Test_Helper::init_hooks();

		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_stripe_intent_id', 'pi_victim_real' );
		$order->set_status( 'completed' );
		$order->save();
		$order_id = $order->get_id();

		$gateway = $this->getMockBuilder( 'WC_Stripe_UPE_Payment_Gateway' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'process_order_for_confirmed_intent' ] )
			->getMock();

		// A mismatch is rejected before processing starts, so the gateway is never asked to process.
		$gateway->expects( $this->never() )
			->method( 'process_order_for_confirmed_intent' );

		$controller = $this->getMockBuilder( 'WC_Stripe_Intent_Controller' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_gateway' ] )
			->getMock();

		$controller->expects( $this->any() )
			->method( 'get_gateway' )
			->willReturn( $gateway );

		$notes_before = count( wc_get_order_notes( [ 'order_id' => $order_id ] ) );

		// Valid generic guest nonce, victim order_id, attacker-supplied unrelated intent_id.
		$_POST['order_id']       = $order_id;
		$_POST['intent_id']      = 'pi_attacker_unrelated';
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_order_status_nonce' );

		ob_start();
		$controller->update_order_status_ajax();
		$output   = ob_get_clean();
		$response = json_decode( $output, true );

		$this->assertFalse( $response['success'] );

		// The victim order must be untouched: still completed, and no spam note added.
		$final_order = wc_get_order( $order_id );
		$this->assertEquals( 'completed', $final_order->get_status() );
		$this->assertSame( $notes_before, count( wc_get_order_notes( [ 'order_id' => $order_id ] ) ) );

		Ajax_Test_Helper::remove_hooks();
	}

	/**
	 * A genuine payment failure raised once gateway processing has begun must still fail the order.
	 * This guards the $processing_started flag from suppressing legitimate payment-failure handling.
	 */
	public function test_update_order_status_ajax_payment_failure_still_fails_order() {
		Ajax_Test_Helper::init_hooks();

		$order     = WC_Helper_Order::create_order();
		$intent_id = 'pi_matches_order';
		$order->update_meta_data( '_stripe_intent_id', $intent_id );
		$order->save();
		$order_id = $order->get_id();

		$gateway = $this->getMockBuilder( 'WC_Stripe_UPE_Payment_Gateway' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'process_order_for_confirmed_intent' ] )
			->getMock();

		$gateway->expects( $this->once() )
			->method( 'process_order_for_confirmed_intent' )
			->willThrowException( new WC_Stripe_Exception( 'processing_error', 'Your card was declined.' ) );

		$controller = $this->getMockBuilder( 'WC_Stripe_Intent_Controller' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_gateway' ] )
			->getMock();

		$controller->expects( $this->any() )
			->method( 'get_gateway' )
			->willReturn( $gateway );

		$_POST['order_id']       = $order_id;
		$_POST['intent_id']      = $intent_id;
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_order_status_nonce' );

		ob_start();
		$controller->update_order_status_ajax();
		$output   = ob_get_clean();
		$response = json_decode( $output, true );

		$this->assertFalse( $response['success'] );
		$this->assertEquals( 'failed', wc_get_order( $order_id )->get_status() );

		Ajax_Test_Helper::remove_hooks();
	}

	/**
	 * An error raised after the payment succeeded must send the shopper to the order-received page,
	 * not show an error that makes them pay again. An error before the payment returns a message
	 * instead of a fatal error, and a non-Stripe exception leaves the order pending as before.
	 *
	 * @param bool       $paid_before_error Whether the order is paid when the exception is thrown.
	 * @param \Throwable $exception         The exception thrown by process_order_for_confirmed_intent().
	 * @param bool       $expect_success    Whether the response is a success.
	 * @param string     $expected_status   The order status after the request.
	 *
	 * @dataProvider provide_update_order_status_errors
	 *
	 * @return void
	 */
	public function test_update_order_status_ajax_handles_errors_by_payment_state( bool $paid_before_error, \Throwable $exception, bool $expect_success, string $expected_status ): void {
		Ajax_Test_Helper::init_hooks();

		$order     = WC_Helper_Order::create_order();
		$intent_id = 'pi_matches_order';
		$order->update_meta_data( '_stripe_intent_id', $intent_id );
		$order->save();
		$order_id = $order->get_id();

		$gateway = $this->getMockBuilder( 'WC_Stripe_UPE_Payment_Gateway' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'process_order_for_confirmed_intent' ] )
			->getMock();

		$gateway->expects( $this->once() )
			->method( 'process_order_for_confirmed_intent' )
			->willReturnCallback(
				function ( $order ) use ( $paid_before_error, $exception ) {
					if ( $paid_before_error ) {
						$order->payment_complete( 'ch_paid_before_error' );
					}
					throw $exception;
				}
			);

		$_POST['order_id']       = $order_id;
		$_POST['intent_id']      = $intent_id;
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_order_status_nonce' );

		try {
			ob_start();
			$this->build_controller_with_gateway( $gateway )->update_order_status_ajax();
			$response = json_decode( ob_get_clean(), true );

			$this->assertSame( $expect_success, $response['success'] );
			if ( $expect_success ) {
				$this->assertStringContainsString( 'order-received', $response['data']['return_url'] );
			} else {
				$this->assertSame( "We're not able to process this payment. Please try again later.", $response['data']['error']['message'] );
			}
			$this->assertSame( $expected_status, wc_get_order( $order_id )->get_status() );
		} finally {
			unset( $_POST['order_id'], $_POST['intent_id'], $_REQUEST['_ajax_nonce'] );
			Ajax_Test_Helper::remove_hooks();
		}
	}

	/**
	 * Data provider for test_update_order_status_ajax_handles_errors_by_payment_state.
	 *
	 * @return array<string, array{0: bool, 1: \Throwable, 2: bool, 3: string}>
	 */
	public function provide_update_order_status_errors(): array {
		return [
			'plain exception after payment'  => [ true, new Exception( 'callback failed' ), true, 'processing' ],
			'stripe exception after payment' => [ true, new WC_Stripe_Exception( 'callback failed', 'Callback failed.' ), true, 'processing' ],
			'plain exception before payment' => [ false, new Exception( 'unexpected' ), false, 'pending' ],
		];
	}

	/**
	 * Builds a controller whose gateway is mocked so process_order_for_confirmed_intent can be
	 * asserted against without hitting Stripe. Mirrors the setup of the sibling AJAX tests.
	 *
	 * @param WC_Stripe_UPE_Payment_Gateway $gateway The mocked gateway to return from get_gateway().
	 * @return WC_Stripe_Intent_Controller
	 */
	private function build_controller_with_gateway( $gateway ) {
		$controller = $this->getMockBuilder( 'WC_Stripe_Intent_Controller' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_gateway' ] )
			->getMock();

		$controller->expects( $this->any() )
			->method( 'get_gateway' )
			->willReturn( $gateway );

		return $controller;
	}

	/**
	 * When a concurrent request (e.g. the deferred webhook) has already moved the order to a
	 * terminal status, the AJAX handler must skip re-processing and return the thank-you URL.
	 *
	 * @param string $status A status that indicates the order was already settled elsewhere.
	 * @dataProvider provide_already_settled_statuses
	 */
	public function test_update_order_status_ajax_skips_when_order_already_settled( string $status ) {
		Ajax_Test_Helper::init_hooks();

		$order     = WC_Helper_Order::create_order();
		$intent_id = 'pi_already_settled';
		$order->update_meta_data( '_stripe_intent_id', $intent_id );
		$order->set_status( $status );
		$order->save();
		$order_id = $order->get_id();

		$gateway = $this->getMockBuilder( 'WC_Stripe_UPE_Payment_Gateway' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'process_order_for_confirmed_intent' ] )
			->getMock();

		// Already settled by another request; this one must not process it again.
		$gateway->expects( $this->never() )
			->method( 'process_order_for_confirmed_intent' );

		$controller = $this->build_controller_with_gateway( $gateway );

		$_POST['order_id']       = $order_id;
		$_POST['intent_id']      = $intent_id;
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_order_status_nonce' );

		ob_start();
		$controller->update_order_status_ajax();
		$response = json_decode( ob_get_clean(), true );

		$this->assertIsArray( $response );
		$this->assertTrue( $response['success'] );
		$this->assertArrayHasKey( 'return_url', $response['data'] );

		Ajax_Test_Helper::remove_hooks();
	}

	/**
	 * Data provider of statuses that mean the order was already settled by a concurrent request.
	 *
	 * @return array
	 */
	public function provide_already_settled_statuses(): array {
		return [
			'processing' => [ 'processing' ],
			'completed'  => [ 'completed' ],
			'on-hold'    => [ 'on-hold' ],
		];
	}

	/**
	 * When the redirect handler has already processed this order (flag set), the AJAX handler must
	 * skip re-processing even if the status guard has not caught up yet.
	 */
	public function test_update_order_status_ajax_skips_when_redirect_already_processed() {
		Ajax_Test_Helper::init_hooks();

		$order     = WC_Helper_Order::create_order();
		$intent_id = 'pi_redirect_processed';
		$order->update_meta_data( '_stripe_intent_id', $intent_id );
		$order->set_status( 'pending' );
		$order->save();
		$order_id = $order->get_id();

		// The helper's meta setter only stages the value; persist it so the handler's fresh
		// order load sees the flag.
		WC_Stripe_Order_Helper::get_instance()->update_stripe_upe_redirect_processed( $order, true );
		$order->save();

		$gateway = $this->getMockBuilder( 'WC_Stripe_UPE_Payment_Gateway' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'process_order_for_confirmed_intent' ] )
			->getMock();

		$gateway->expects( $this->never() )
			->method( 'process_order_for_confirmed_intent' );

		$controller = $this->build_controller_with_gateway( $gateway );

		$_POST['order_id']       = $order_id;
		$_POST['intent_id']      = $intent_id;
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_order_status_nonce' );

		ob_start();
		$controller->update_order_status_ajax();
		$response = json_decode( ob_get_clean(), true );

		$this->assertIsArray( $response );
		$this->assertTrue( $response['success'] );
		$this->assertArrayHasKey( 'return_url', $response['data'] );

		Ajax_Test_Helper::remove_hooks();
	}

	/**
	 * A request that finds the order already locked by another in-flight request must skip
	 * processing AND leave the existing lock intact — releasing the winner's lock would defeat
	 * the mutual exclusion the lock exists to provide.
	 */
	public function test_update_order_status_ajax_skips_and_preserves_existing_lock() {
		Ajax_Test_Helper::init_hooks();

		$order     = WC_Helper_Order::create_order();
		$intent_id = 'pi_locked';
		$order->update_meta_data( '_stripe_intent_id', $intent_id );
		$order->set_status( 'pending' );
		$order->save();
		$order_id = $order->get_id();

		// Simulate the concurrent request already holding the lock.
		$lock_name   = 'wc_stripe_order_payment_lock_' . $order_id;
		$other_owner = WC_Stripe_Option_Lock::acquire( $lock_name, 300 );
		$this->assertNotNull( $other_owner );

		$gateway = $this->getMockBuilder( 'WC_Stripe_UPE_Payment_Gateway' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'process_order_for_confirmed_intent' ] )
			->getMock();

		$gateway->expects( $this->never() )
			->method( 'process_order_for_confirmed_intent' );

		$controller = $this->build_controller_with_gateway( $gateway );

		$_POST['order_id']       = $order_id;
		$_POST['intent_id']      = $intent_id;
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_order_status_nonce' );

		ob_start();
		$controller->update_order_status_ajax();
		$response = json_decode( ob_get_clean(), true );

		$this->assertIsArray( $response );
		$this->assertTrue( $response['success'] );
		$this->assertArrayHasKey( 'return_url', $response['data'] );

		// The winner's lock must survive this losing request.
		$this->assertNull( WC_Stripe_Option_Lock::acquire( $lock_name, 300 ) );

		WC_Stripe_Option_Lock::release( $lock_name, $other_owner );
		Ajax_Test_Helper::remove_hooks();
	}

	/**
	 * The post-lock re-check must catch a concurrent request that settled the order
	 * between the initial settled-check and the lock acquisition, and skip processing.
	 */
	public function test_update_order_status_ajax_rechecks_settlement_after_locking() {
		Ajax_Test_Helper::init_hooks();

		$order     = WC_Helper_Order::create_order();
		$intent_id = 'pi_toctou';
		$order->update_meta_data( '_stripe_intent_id', $intent_id );
		$order->set_status( 'pending' );
		$order->save();
		$order_id = $order->get_id();

		// Settle the order from "another request" at the seam between the two checks.
		$order_helper = $this->createPartialMock(
			WC_Stripe_Order_Helper::class,
			[ 'lock_order_payment' ]
		);
		$order_helper->expects( $this->once() )
			->method( 'lock_order_payment' )
			->willReturnCallback(
				function () use ( $order_id ) {
					$concurrent = wc_get_order( $order_id );
					$concurrent->set_status( 'processing' );
					$concurrent->save();

					return false; // Lock acquired.
				}
			);
		WC_Stripe_Order_Helper::set_instance( $order_helper );

		$gateway = $this->getMockBuilder( 'WC_Stripe_UPE_Payment_Gateway' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'process_order_for_confirmed_intent' ] )
			->getMock();

		// The fresh post-lock read must see the settlement and skip re-processing.
		$gateway->expects( $this->never() )
			->method( 'process_order_for_confirmed_intent' );

		$controller = $this->build_controller_with_gateway( $gateway );

		$_POST['order_id']       = $order_id;
		$_POST['intent_id']      = $intent_id;
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_order_status_nonce' );

		try {
			ob_start();
			$controller->update_order_status_ajax();
			$response = json_decode( ob_get_clean(), true );
		} finally {
			WC_Stripe_Order_Helper::set_instance( null );
		}

		$this->assertIsArray( $response );
		$this->assertTrue( $response['success'] );
		$this->assertArrayHasKey( 'return_url', $response['data'] );

		// The re-check path must release the lock it acquired.
		$this->assertEmpty( WC_Stripe_Order_Helper::get_instance()->get_order_existing_payment_lock( wc_get_order( $order_id ) ) );

		Ajax_Test_Helper::remove_hooks();
	}

	/**
	 * On the happy path the handler acquires the lock, processes once, and releases the lock so a
	 * legitimate later retry (or the webhook) is not blocked by a stale lock.
	 */
	public function test_update_order_status_ajax_releases_lock_after_processing() {
		Ajax_Test_Helper::init_hooks();

		$order     = WC_Helper_Order::create_order();
		$intent_id = 'pi_happy_path';
		$order->update_meta_data( '_stripe_intent_id', $intent_id );
		$order->set_status( 'pending' );
		$order->save();
		$order_id = $order->get_id();

		$gateway = $this->getMockBuilder( 'WC_Stripe_UPE_Payment_Gateway' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'process_order_for_confirmed_intent' ] )
			->getMock();

		$gateway->expects( $this->once() )
			->method( 'process_order_for_confirmed_intent' );

		$controller = $this->build_controller_with_gateway( $gateway );

		$_POST['order_id']       = $order_id;
		$_POST['intent_id']      = $intent_id;
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_order_status_nonce' );

		ob_start();
		$controller->update_order_status_ajax();
		$response = json_decode( ob_get_clean(), true );

		$this->assertIsArray( $response );
		$this->assertTrue( $response['success'] );
		$this->assertArrayHasKey( 'return_url', $response['data'] );

		// Lock must be released after processing completes.
		$this->assertEmpty( WC_Stripe_Order_Helper::get_instance()->get_order_existing_payment_lock( wc_get_order( $order_id ) ) );

		Ajax_Test_Helper::remove_hooks();
	}

	/**
	 * A genuine processing failure must still release the lock, otherwise a stale 5-minute lock
	 * would block the customer's retry and the webhook fallback.
	 */
	public function test_update_order_status_ajax_releases_lock_after_processing_failure() {
		Ajax_Test_Helper::init_hooks();

		$order     = WC_Helper_Order::create_order();
		$intent_id = 'pi_failure';
		$order->update_meta_data( '_stripe_intent_id', $intent_id );
		$order->set_status( 'pending' );
		$order->save();
		$order_id = $order->get_id();

		$gateway = $this->getMockBuilder( 'WC_Stripe_UPE_Payment_Gateway' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'process_order_for_confirmed_intent' ] )
			->getMock();

		$gateway->expects( $this->once() )
			->method( 'process_order_for_confirmed_intent' )
			->willThrowException( new WC_Stripe_Exception( 'processing_error', 'Your card was declined.' ) );

		$controller = $this->build_controller_with_gateway( $gateway );

		$_POST['order_id']       = $order_id;
		$_POST['intent_id']      = $intent_id;
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_order_status_nonce' );

		ob_start();
		$controller->update_order_status_ajax();
		$response = json_decode( ob_get_clean(), true );

		$this->assertIsArray( $response );
		$this->assertFalse( $response['success'] );
		$this->assertEquals( 'failed', wc_get_order( $order_id )->get_status() );

		// Even on failure the lock must be released.
		$this->assertEmpty( WC_Stripe_Order_Helper::get_instance()->get_order_existing_payment_lock( wc_get_order( $order_id ) ) );

		Ajax_Test_Helper::remove_hooks();
	}

	/**
	 * A step after the charge can fail before the order is marked paid, while Stripe has already
	 * taken the money. The handler must detect the captured payment, send the shopper to the
	 * order-received page, leave the order unfailed (even when an earlier attempt on the same order
	 * had failed it), add a note for the merchant, and release the lock on this exception path too.
	 *
	 * @dataProvider provider_unpaid_order_statuses
	 *
	 * @param string $initial_status The order status before the payment is confirmed.
	 */
	public function test_update_order_status_ajax_treats_captured_intent_as_paid_when_order_unpaid( string $initial_status ) {
		Ajax_Test_Helper::init_hooks();

		$order     = WC_Helper_Order::create_order();
		$intent_id = 'pi_captured_order_unpaid';
		$order->update_meta_data( '_stripe_intent_id', $intent_id );
		$order->set_status( $initial_status );
		$order->save();
		$order_id = $order->get_id();

		$gateway = $this->getMockBuilder( 'WC_Stripe_UPE_Payment_Gateway' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'process_order_for_confirmed_intent' ] )
			->getMock();

		// The charge succeeded at Stripe, but a post-charge step (e.g. saving the payment method)
		// throws before the order is marked paid.
		$gateway->expects( $this->once() )
			->method( 'process_order_for_confirmed_intent' )
			->willThrowException( new WC_Stripe_Exception( 'save_pm_failed', 'Could not save the payment method.' ) );

		$controller = $this->getMockBuilder( 'WC_Stripe_Intent_Controller' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_gateway' ] )
			->getMock();
		$controller->method( 'get_gateway' )->willReturn( $gateway );

		// Stripe reports the payment intent as succeeded.
		$intent_requests = 0;
		$stripe_response = function ( $preempt, $parsed_args, $url ) use ( $intent_id, &$intent_requests ) {
			if ( false === strpos( $url, 'payment_intents/' . $intent_id ) ) {
				return $preempt;
			}
			++$intent_requests;

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode(
					[
						'id'     => $intent_id,
						'object' => 'payment_intent',
						'status' => WC_Stripe_Intent_Status::SUCCEEDED,
					]
				),
			];
		};
		add_filter( 'pre_http_request', $stripe_response, 10, 3 );

		$_POST['order_id']       = $order_id;
		$_POST['intent_id']      = $intent_id;
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_order_status_nonce' );

		try {
			ob_start();
			$controller->update_order_status_ajax();
			$response = json_decode( ob_get_clean(), true );

			$this->assertSame( 1, $intent_requests );
			$this->assertTrue( $response['success'] );
			$this->assertStringContainsString( 'order-received', $response['data']['return_url'] );

			$fresh = wc_get_order( $order_id );
			// The paid order must not be failed; it stays pending for the webhook to finalize.
			$this->assertSame( 'pending', $fresh->get_status() );

			// The merchant is told the payment went through but a later step failed.
			$notes          = wc_get_order_notes( [ 'order_id' => $order_id ] );
			$matching_notes = array_filter(
				$notes,
				function ( $note ) {
					return false !== strpos( $note->content, 'a step after the charge failed' );
				}
			);
			$this->assertNotEmpty( $matching_notes );

			// The error message goes to the log only, never into an order note.
			foreach ( $notes as $note ) {
				$this->assertStringNotContainsString( 'save_pm_failed', $note->content );
				$this->assertStringNotContainsString( 'Could not save the payment method', $note->content );
			}

			// The lock is released on this exception path too.
			$this->assertEmpty( WC_Stripe_Order_Helper::get_instance()->get_order_existing_payment_lock( $fresh ) );
		} finally {
			remove_filter( 'pre_http_request', $stripe_response, 10 );
			unset( $_POST['order_id'], $_POST['intent_id'], $_REQUEST['_ajax_nonce'] );
			Ajax_Test_Helper::remove_hooks();
		}
	}


	public function provider_unpaid_order_statuses() {
		return [
			'pending'                   => [ 'pending' ],
			'failed by earlier attempt' => [ 'failed' ],
		];
	}
	/**
	 * Test that confirm_change_payment rejects requests from users who do not own the subscription.
	 */
	public function test_confirm_change_payment_rejects_non_owner() {
		Ajax_Test_Helper::init_hooks();

		$owner        = $this->factory->user->create( [ 'role' => 'customer' ] );
		$subscription = $this->create_mock_subscription( $owner );

		// Log in as a different user.
		$non_owner = $this->factory->user->create( [ 'role' => 'customer' ] );
		wp_set_current_user( $non_owner );

		$_POST['order_id']       = $subscription->get_id();
		$_POST['intent_id']      = 'seti_mock_123';
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_order_status_nonce' );

		ob_start();
		$this->mock_controller->confirm_change_payment_from_setup_intent_ajax();
		$output   = ob_get_clean();
		$response = json_decode( $output, true );

		$this->assertFalse( $response['success'] );
		$this->assertStringContainsString( 'permission', strtolower( $response['data']['error']['message'] ) );

		WC_Subscriptions::set_wcs_get_subscription( null );
		Ajax_Test_Helper::remove_hooks();
	}

	/**
	 * Test that confirm_change_payment allows the subscription owner to proceed past the ownership check.
	 */
	public function test_confirm_change_payment_allows_owner(): void {
		Ajax_Test_Helper::init_hooks();

		$owner        = $this->factory->user->create( [ 'role' => 'customer' ] );
		$subscription = $this->create_mock_subscription( $owner );

		wp_set_current_user( $owner );

		$_POST['order_id']       = $subscription->get_id();
		$_POST['intent_id']      = 'seti_mock_123';
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_order_status_nonce' );

		ob_start();
		$this->mock_controller->confirm_change_payment_from_setup_intent_ajax();
		$output   = ob_get_clean();
		$response = json_decode( $output, true );

		// Should not fail with a permission error.
		if ( ! $response['success'] ) {
			$this->assertStringNotContainsString( 'permission', strtolower( $response['data']['error']['message'] ) );
		}

		WC_Subscriptions::set_wcs_get_subscription( null );
		Ajax_Test_Helper::remove_hooks();
	}

	public function test_confirm_change_payment_succeeds_when_token_relink_finds_no_match() {
		Ajax_Test_Helper::init_hooks();

		$owner        = $this->factory->user->create( [ 'role' => 'customer' ] );
		$subscription = $this->create_mock_subscription( $owner );
		wp_set_current_user( $owner );

		// A confirmed token whose Stripe id is deliberately NOT among the user's
		// saved tokens, so replace_subscription_payment_token() finds no match.
		$token = new WC_Stripe_Payment_Token_CC();
		$token->set_gateway_id( WC_Stripe_UPE_Payment_Gateway::ID );
		$token->set_token( 'pm_unsaved' );
		$token->set_card_type( 'visa' );
		$token->set_last4( '4242' );
		$token->set_expiry_month( '12' );
		$token->set_expiry_year( '2030' );

		$gateway = $this->getMockBuilder( 'WC_Stripe_UPE_Payment_Gateway' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'create_token_from_setup_intent' ] )
			->getMock();
		$gateway->expects( $this->once() )
			->method( 'create_token_from_setup_intent' )
			->willReturn( $token );

		$controller = $this->getMockBuilder( 'WC_Stripe_Intent_Controller' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_upe_gateway' ] )
			->getMock();
		$controller->expects( $this->any() )
			->method( 'get_upe_gateway' )
			->willReturn( $gateway );

		$_POST['order_id']       = $subscription->get_id();
		$_POST['intent_id']      = 'seti_mock_123';
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_order_status_nonce' );

		ob_start();
		$controller->confirm_change_payment_from_setup_intent_ajax();
		$output   = ob_get_clean();
		$response = json_decode( $output, true );

		$this->assertTrue( $response['success'], 'A display-only token-relink miss must not fail an authenticated change.' );

		WC_Subscriptions::set_wcs_get_subscription( null );
		Ajax_Test_Helper::remove_hooks();
	}

	/**
	 * @dataProvider provide_confirm_change_payment_customer_ids
	 *
	 * @param string $user_customer_id         Stripe customer ID stored on the user profile.
	 * @param string $subscription_customer_id Stripe customer ID stored on the subscription.
	 * @param string $expected_customer_id     Stripe customer ID the subscription must end up with.
	 */
	public function test_confirm_change_payment_keeps_subscription_customer_id( string $user_customer_id, string $subscription_customer_id, string $expected_customer_id ): void {
		Ajax_Test_Helper::init_hooks();

		$owner = $this->factory->user->create( [ 'role' => 'customer' ] );
		if ( '' !== $user_customer_id ) {
			update_user_option( $owner, '_stripe_customer_id', $user_customer_id, false );
		}

		$subscription = $this->create_mock_subscription( $owner );
		WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $subscription, $subscription_customer_id );
		$subscription->save();
		wp_set_current_user( $owner );

		$token = new WC_Stripe_Payment_Token_CC();
		$token->set_gateway_id( WC_Stripe_UPE_Payment_Gateway::ID );
		$token->set_token( 'pm_new_card' );
		$token->set_card_type( 'visa' );
		$token->set_last4( '3184' );
		$token->set_expiry_month( '12' );
		$token->set_expiry_year( '2030' );

		$gateway = $this->getMockBuilder( 'WC_Stripe_UPE_Payment_Gateway' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'create_token_from_setup_intent' ] )
			->getMock();
		$gateway->method( 'create_token_from_setup_intent' )->willReturn( $token );

		$controller = $this->getMockBuilder( 'WC_Stripe_Intent_Controller' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_upe_gateway' ] )
			->getMock();
		$controller->method( 'get_upe_gateway' )->willReturn( $gateway );

		$_POST['order_id']       = $subscription->get_id();
		$_POST['intent_id']      = 'seti_mock_123';
		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'wc_stripe_update_order_status_nonce' );

		try {
			ob_start();
			$controller->confirm_change_payment_from_setup_intent_ajax();
			$response = json_decode( ob_get_clean(), true );

			$this->assertTrue( $response['success'] );

			// Reload from the database to prove the values were persisted, not only set on the object.
			$saved_subscription = new WC_Subscription( $subscription->get_id() );
			$order_helper       = WC_Stripe_Order_Helper::get_instance();
			$this->assertSame( $expected_customer_id, $order_helper->get_stripe_customer_id( $saved_subscription ) );
			$this->assertSame( 'pm_new_card', $order_helper->get_stripe_source_id( $saved_subscription ) );
		} finally {
			unset( $_POST['order_id'], $_POST['intent_id'], $_REQUEST['_ajax_nonce'] );
			WC_Subscriptions::set_wcs_get_subscription( null );
			Ajax_Test_Helper::remove_hooks();
		}
	}

	/**
	 * Provides the user and subscription customer IDs a change-payment confirmation can start from.
	 *
	 * @return array
	 */
	public function provide_confirm_change_payment_customer_ids(): array {
		return [
			'subscription only, e.g. created in wp-admin or imported' => [ '', 'cus_subscription', 'cus_subscription' ],
			'user and subscription differ'                            => [ 'cus_user', 'cus_subscription', 'cus_subscription' ],
			'user and subscription match'                             => [ 'cus_same', 'cus_same', 'cus_same' ],
			'user only, customer created during the change'           => [ 'cus_user', '', 'cus_user' ],
		];
	}

	/**
	 * Mocks the Stripe API for update_intent() with a stored intent and a new one submitted on retry.
	 *
	 * @param array      $old_intent    The stored intent's fields.
	 * @param array      $new_intent    The submitted intent's fields.
	 * @param array|null $cancel_result The cancel response, or null to echo a cancelled intent.
	 * @return ArrayObject Log of requests as "METHOD path" strings, filled in as requests are made.
	 */
	private function mock_retry_intents( array $old_intent, array $new_intent, ?array $cancel_result = null ): ArrayObject {
		$requests = new ArrayObject();
		$amount   = WC_Stripe_Helper::get_stripe_amount( $this->order->get_total(), $this->order->get_currency() );
		$defaults = [
			'object'               => 'payment_intent',
			'currency'             => strtolower( $this->order->get_currency() ),
			'amount'               => $amount,
			'payment_method_types' => [ WC_Stripe_Payment_Methods::BLIK ],
			'metadata'             => new stdClass(),
		];
		$old      = array_merge( $defaults, [ 'id' => 'pi_old' ], $old_intent );
		$new      = array_merge( $defaults, [ 'id' => 'pi_new' ], $new_intent );

		add_filter(
			'pre_http_request',
			function ( $preempt, $parsed_args, $url ) use ( $requests, $old, $new, $cancel_result ) {
				$path = (string) wp_parse_url( $url, PHP_URL_PATH );
				$requests->append( $parsed_args['method'] . ' ' . $path );

				if ( false !== strpos( $path, 'payment_intents/pi_old/cancel' ) ) {
					$body = $cancel_result ?? array_merge( $old, [ 'status' => WC_Stripe_Intent_Status::CANCELED ] );
				} elseif ( false !== strpos( $path, 'payment_intents/pi_old' ) ) {
					$body = $old;
				} elseif ( false !== strpos( $path, 'payment_intents/pi_new' ) ) {
					$body = $new;
				} else {
					$body = [ 'id' => 'cus_mock' ];
				}

				return [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => wp_json_encode( $body ),
				];
			},
			10,
			3
		);

		return $requests;
	}

	/**
	 * A retry with a new intent replaces the stored one only when that is safe.
	 *
	 * @dataProvider provide_update_intent_retry_cases
	 *
	 * @param array      $old_intent       The stored intent's fields.
	 * @param array      $new_intent       The submitted intent's fields (`order_key` of `self` means this order).
	 * @param array|null $cancel_result    The cancel response, or null for a successful cancel.
	 * @param bool       $expect_replaced  Whether the order ends up with the new intent.
	 * @param bool       $expect_cancelled Whether the stored intent is cancelled.
	 * @return void
	 */
	public function test_update_intent_replaces_stale_intent_on_retry( array $old_intent, array $new_intent, ?array $cancel_result, bool $expect_replaced, bool $expect_cancelled ): void {
		if ( 'self' === ( $new_intent['metadata']['order_key'] ?? '' ) ) {
			$new_intent['metadata']['order_key'] = $this->order->get_order_key();
		}

		// Avoids creating a Stripe customer in update_intent().
		$user_id = self::factory()->user->create();
		update_user_option( $user_id, '_stripe_customer_id', 'cus_mock', false );
		wp_set_current_user( $user_id );

		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order_helper->update_stripe_intent_id( $this->order, 'pi_old' );
		$this->order->save();

		$requests = $this->mock_retry_intents( $old_intent, $new_intent, $cancel_result );

		$thrown = false;
		try {
			$result = $this->mock_controller->update_intent( 'pi_new', $this->order->get_id(), false, WC_Stripe_Payment_Methods::BLIK );
			$this->assertTrue( $result['success'] );
		} catch ( Exception $e ) {
			$thrown = true;
		}

		$this->assertSame( ! $expect_replaced, $thrown );
		$stored = $order_helper->get_stripe_intent_id( wc_get_order( $this->order->get_id() ) );
		$this->assertSame( $expect_replaced ? 'pi_new' : 'pi_old', $stored );
		$this->assertSame( $expect_cancelled, in_array( 'POST /v1/payment_intents/pi_old/cancel', $requests->getArrayCopy(), true ) );
		$this->assertCount( 1, array_keys( $requests->getArrayCopy(), 'GET /v1/payment_intents/pi_new', true ) );
	}

	/**
	 * Data provider for `test_update_intent_replaces_stale_intent_on_retry`.
	 *
	 * @return array
	 */
	public function provide_update_intent_retry_cases(): array {
		$unconfirmed = [ 'status' => WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD ];

		return [
			'failed attempt is cancelled and replaced'   => [ [ 'status' => WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD ], $unconfirmed, null, true, true ],
			'pending action is cancelled and replaced'   => [ [ 'status' => WC_Stripe_Intent_Status::REQUIRES_ACTION ], $unconfirmed, null, true, true ],
			'already cancelled is replaced'              => [ [ 'status' => WC_Stripe_Intent_Status::CANCELED ], $unconfirmed, null, true, false ],
			'new intent for this order is replaced'      => [
				[ 'status' => WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD ],
				array_merge( $unconfirmed, [ 'metadata' => [ 'order_key' => 'self' ] ] ),
				null,
				true,
				true,
			],
			'succeeded intent is kept'                   => [ [ 'status' => WC_Stripe_Intent_Status::SUCCEEDED ], $unconfirmed, null, false, false ],
			'processing intent is kept'                  => [ [ 'status' => WC_Stripe_Intent_Status::PROCESSING ], $unconfirmed, null, false, false ],
			'authorized intent is kept'                  => [ [ 'status' => WC_Stripe_Intent_Status::REQUIRES_CAPTURE ], $unconfirmed, null, false, false ],
			'failed cancel keeps the stored intent'      => [
				[ 'status' => WC_Stripe_Intent_Status::REQUIRES_ACTION ],
				$unconfirmed,
				[ 'error' => [ 'message' => 'Cannot cancel.' ] ],
				false,
				true,
			],
			'confirmed new intent is rejected'           => [ [ 'status' => WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD ], [ 'status' => WC_Stripe_Intent_Status::REQUIRES_ACTION ], null, false, false ],
			'new intent of another order is rejected'    => [
				[ 'status' => WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD ],
				array_merge( $unconfirmed, [ 'metadata' => [ 'order_key' => 'wc_order_other' ] ] ),
				null,
				false,
				false,
			],
			'new intent with another amount is rejected' => [
				[ 'status' => WC_Stripe_Intent_Status::REQUIRES_ACTION ],
				array_merge( $unconfirmed, [ 'amount' => 1 ] ),
				null,
				false,
				false,
			],
			'new intent for another type is rejected'    => [
				[ 'status' => WC_Stripe_Intent_Status::REQUIRES_ACTION ],
				array_merge( $unconfirmed, [ 'payment_method_types' => [ WC_Stripe_Payment_Methods::CARD ] ] ),
				null,
				false,
				false,
			],
		];
	}

	/**
	 * A retry with a new intent whose amount went stale (the total changed after it was created) replaces the stored
	 * intent only when this shopper's session created the new one.
	 *
	 * @dataProvider provide_update_intent_retry_amount_cases
	 *
	 * @param int  $amount_change      How far the new intent's amount is from the order total.
	 * @param bool $created_in_session Whether this shopper's session created the new intent.
	 * @param bool $expect_replaced    Whether the order ends up with the new intent.
	 * @return void
	 */
	public function test_update_intent_replaces_stored_intent_with_a_stale_new_intent( int $amount_change, bool $created_in_session, bool $expect_replaced ): void {
		// Avoids creating a Stripe customer in update_intent().
		$user_id = self::factory()->user->create();
		update_user_option( $user_id, '_stripe_customer_id', 'cus_mock', false );
		wp_set_current_user( $user_id );

		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order_helper->update_stripe_intent_id( $this->order, 'pi_old' );
		$this->order->save();

		$order_amount = WC_Stripe_Helper::get_stripe_amount( $this->order->get_total(), $this->order->get_currency() );
		$requests     = $this->mock_retry_intents(
			[ 'status' => WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD ],
			[
				'status' => WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD,
				'amount' => $order_amount + $amount_change,
			]
		);

		$original_session = WC()->session;
		WC()->session     = new WC_Session_Handler();
		if ( $created_in_session ) {
			WC()->session->set( 'wc_stripe_created_payment_intent_ids', [ 'pi_new' ] );
		}

		$exception = null;
		try {
			$this->mock_controller->update_intent( 'pi_new', $this->order->get_id(), false, WC_Stripe_Payment_Methods::BLIK );
		} catch ( Exception $e ) {
			$exception = $e;
		} finally {
			WC()->session = $original_session;
		}

		if ( $expect_replaced ) {
			$this->assertNull( $exception );
		} else {
			$this->assertInstanceOf( Exception::class, $exception );
			$this->assertSame( "We're not able to process this request. Please try again later.", $exception->getMessage() );
		}
		$this->assertSame( $expect_replaced ? 'pi_new' : 'pi_old', $order_helper->get_stripe_intent_id( wc_get_order( $this->order->get_id() ) ) );
		$this->assertSame( $expect_replaced, in_array( 'POST /v1/payment_intents/pi_old/cancel', $requests->getArrayCopy(), true ) );
	}

	/**
	 * Data provider for `test_update_intent_replaces_stored_intent_with_a_stale_new_intent`.
	 *
	 * @return array
	 */
	public function provide_update_intent_retry_amount_cases(): array {
		return [
			'stale amount, own intent is replaced'        => [ 500, true, true ],
			'stale amount, foreign intent is rejected'    => [ 500, false, false ],
			'matching amount, own intent is replaced'     => [ 0, true, true ],
			'matching amount, unknown intent is replaced' => [ 0, false, true ],
		];
	}

	/**
	 * A retry that reuses the intent keeps its customer, since Stripe can't change it.
	 *
	 * @dataProvider provide_update_intent_customer_cases
	 *
	 * @param bool   $is_guest               Whether the shopper is a guest.
	 * @param string $intent_order_key       The order_key in the intent metadata: 'self' for this order, 'foreign' for another.
	 * @param bool   $expect_customer_param  Whether the update request sends `customer`.
	 * @param bool   $expect_create_customer Whether a new Stripe customer is created.
	 * @return void
	 */
	public function test_update_intent_keeps_customer_already_on_intent( bool $is_guest, string $intent_order_key, bool $expect_customer_param, bool $expect_create_customer ): void {
		if ( ! $is_guest ) {
			$user_id = self::factory()->user->create();
			update_user_option( $user_id, '_stripe_customer_id', 'cus_mock', false );
			wp_set_current_user( $user_id );
		} else {
			wp_set_current_user( 0 );
			// The foreign-key case falls through to creating a fresh guest customer; relax the required
			// billing fields so that path runs without a full checkout billing set in the test.
			add_filter( 'wc_stripe_create_customer_required_fields', '__return_empty_array' );
		}

		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $this->order, 'pi_same' );
		$this->order->save();

		$intent = [
			'id'                   => 'pi_same',
			'object'               => 'payment_intent',
			'status'               => WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD,
			'currency'             => strtolower( $this->order->get_currency() ),
			'amount'               => WC_Stripe_Helper::get_stripe_amount( $this->order->get_total(), $this->order->get_currency() ),
			'payment_method_types' => [ WC_Stripe_Payment_Methods::BLIK ],
			'customer'             => $is_guest ? 'cus_first_attempt' : 'cus_mock',
			'metadata'             => [
				'order_key' => 'self' === $intent_order_key ? $this->order->get_order_key() : 'wc_order_foreign_key',
			],
		];

		$update_body      = null;
		$created_customer = false;
		add_filter(
			'pre_http_request',
			function ( $preempt, $parsed_args, $url ) use ( $intent, &$update_body, &$created_customer ) {
				$path = (string) wp_parse_url( $url, PHP_URL_PATH );
				$body = null;
				if ( '/v1/payment_intents/pi_same' === $path ) {
					$body = $intent;
					if ( 'POST' === $parsed_args['method'] ) {
						$update_body = $parsed_args['body'];
					}
				}
				if ( '/v1/customers/cus_mock' === $path ) {
					$body = [ 'id' => 'cus_mock' ];
				}
				if ( 'POST' === $parsed_args['method'] && '/v1/customers' === $path ) {
					$created_customer = true;
					$body             = [ 'id' => 'cus_new' ];
				}

				if ( null === $body ) {
					return $preempt;
				}

				return [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => wp_json_encode( $body ),
				];
			},
			10,
			3
		);

		$result = $this->mock_controller->update_intent( 'pi_same', $this->order->get_id(), false, WC_Stripe_Payment_Methods::BLIK );

		$this->assertTrue( $result['success'] );
		$this->assertIsArray( $update_body );
		$this->assertSame( $expect_customer_param, isset( $update_body['customer'] ) );
		$this->assertSame( $expect_create_customer, $created_customer );
	}

	/**
	 * A shopper paying with a method without deferred intents gets a customer whose required fields follow the order,
	 * so an order paid through the Store API is not rejected for a field only the classic checkout requires.
	 * That holds for a guest and for a logged-in shopper whose stored customer is missing in Stripe and gets recreated.
	 *
	 * @dataProvider provide_update_intent_customer_required_fields_cases
	 *
	 * @param bool $has_missing_stored_customer Whether the shopper is logged in with a stored customer ID that Stripe does not know.
	 * @param bool $is_store_api_checkout       Whether the order is being paid through the Store API.
	 * @param bool $expect_success              Whether the intent update succeeds.
	 * @return void
	 */
	public function test_update_intent_creates_customer_with_order_required_fields( bool $has_missing_stored_customer, bool $is_store_api_checkout, bool $expect_success ): void {
		if ( $has_missing_stored_customer ) {
			$user_id = self::factory()->user->create();
			update_user_option( $user_id, '_stripe_customer_id', 'cus_missing', false );
			wp_set_current_user( $user_id );
		} else {
			wp_set_current_user( 0 );
		}

		add_filter(
			'woocommerce_checkout_fields',
			function ( $checkout_fields ) {
				$checkout_fields['billing']['billing_address_2']['required'] = true;
				return $checkout_fields;
			}
		);
		// Previously cached fields would bypass this test's required-field filter.
		WC_Checkout::instance()->checkout_fields = null;

		$this->order->set_billing_address_2( '' );
		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $this->order, 'pi_same' );
		$this->order->save();

		if ( $is_store_api_checkout ) {
			woocommerce_gateway_stripe()->get_checkout_state()->set_store_api_checkout( $this->order->get_id() );
		}

		$intent = [
			'id'                   => 'pi_same',
			'object'               => 'payment_intent',
			'status'               => WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD,
			'currency'             => strtolower( $this->order->get_currency() ),
			'amount'               => WC_Stripe_Helper::get_stripe_amount( $this->order->get_total(), $this->order->get_currency() ),
			'payment_method_types' => [ WC_Stripe_Payment_Methods::BLIK ],
			'metadata'             => new stdClass(),
		];

		$created_customer = false;
		add_filter(
			'pre_http_request',
			function ( $preempt, $parsed_args, $url ) use ( $intent, &$created_customer ) {
				$path = (string) wp_parse_url( $url, PHP_URL_PATH );
				$body = null;
				if ( 'POST' === $parsed_args['method'] && '/v1/customers' === $path ) {
					$created_customer = true;
					$body             = [ 'id' => 'cus_new' ];
				}
				if ( '/v1/customers/cus_missing' === $path ) {
					$body = [
						'error' => [
							'type'    => 'invalid_request_error',
							'code'    => 'resource_missing',
							'message' => "No such customer: 'cus_missing'",
						],
					];
				}
				if ( '/v1/customers/cus_new' === $path ) {
					$body = [ 'id' => 'cus_new' ];
				}
				if ( '/v1/payment_intents/pi_same' === $path ) {
					$body = $intent;
				}
				if ( null === $body ) {
					return $preempt;
				}

				return [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => wp_json_encode( $body ),
				];
			},
			10,
			3
		);

		$thrown_message = null;
		try {
			$result = $this->mock_controller->update_intent( 'pi_same', $this->order->get_id(), false, WC_Stripe_Payment_Methods::BLIK );
			$this->assertTrue( $result['success'] );
		} catch ( WC_Stripe_Exception $stripe_exception ) {
			$thrown_message = $stripe_exception->getMessage();
		} finally {
			WC_Checkout::instance()->checkout_fields = null;
			// The checkout state lives on the WC_Stripe singleton for the whole request, so drop it between tests.
			$checkout_state = new ReflectionProperty( WC_Stripe::class, 'checkout_state' );
			$checkout_state->setAccessible( true );
			$checkout_state->setValue( woocommerce_gateway_stripe(), null );
		}

		$this->assertSame( $expect_success ? null : 'missing_required_customer_field: address->line2', $thrown_message );
		$this->assertSame( $expect_success, $created_customer );
	}

	/**
	 * Data provider for `test_update_intent_creates_customer_with_order_required_fields`.
	 *
	 * @return array
	 */
	public function provide_update_intent_customer_required_fields_cases(): array {
		return [
			'guest, Store API payment skips the classic-only required field'                   => [ false, true, true ],
			'guest, classic payment keeps the classic-only required field'                     => [ false, false, false ],
			'missing stored customer, Store API payment skips the classic-only required field' => [ true, true, true ],
			'missing stored customer, classic payment keeps the classic-only required field'   => [ true, false, false ],
		];
	}

	/**
	 * Data provider for `test_update_intent_keeps_customer_already_on_intent`.
	 *
	 * @return array
	 */
	public function provide_update_intent_customer_cases(): array {
		return [
			'guest reuses the intent customer when the order_key matches'    => [ true, 'self', false, false ],
			'guest gets a new customer when the intent order_key is foreign' => [ true, 'foreign', true, true ],
			'logged-in keeps the stored customer'                            => [ false, 'self', true, false ],
		];
	}

	/**
	 * Records whether any Stripe API call is made, preempting it so no real request goes out.
	 *
	 * @param bool $called Set to true by reference when api.stripe.com is contacted.
	 * @return void
	 */
	private function spy_on_stripe_requests( bool &$called ): void {
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( &$called ) {
				if ( false !== strpos( (string) $url, 'api.stripe.com' ) ) {
					$called = true;
					return [
						'response' => [ 'code' => 200 ],
						'headers'  => [ 'Content-Type' => 'application/json' ],
						'body'     => wp_json_encode( [ 'error' => [ 'message' => 'unexpected call in test' ] ] ),
					];
				}
				return $preempt;
			},
			10,
			3
		);
	}

	/**
	 * A payment intent stored on another order is refused before any Stripe call, and the order keeps no intent.
	 *
	 * @return void
	 */
	public function test_update_intent_rejects_a_payment_intent_linked_to_another_order(): void {
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$other_order  = WC_Helper_Order::create_order();
		$order_helper->update_stripe_intent_id( $other_order, 'pi_shared' );
		$other_order->save();

		$stripe_called = false;
		$this->spy_on_stripe_requests( $stripe_called );

		$threw = false;
		try {
			$this->mock_controller->update_intent( 'pi_shared', $this->order->get_id(), false, WC_Stripe_Payment_Methods::BLIK );
		} catch ( Exception $e ) {
			$threw = true;
		}

		$this->assertTrue( $threw, 'update_intent should refuse an intent already linked to another order.' );
		$this->assertFalse( $stripe_called, 'The cross-order check must reject before any Stripe call.' );
		$this->assertSame( '', $order_helper->get_stripe_intent_id( wc_get_order( $this->order->get_id() ) ) );

		// The lock must be released on rejection, or the shopper is locked out of retrying for its TTL.
		$owner = WC_Stripe_Option_Lock::acquire( 'wc_stripe_intent_lock_pi_shared', 60 );
		$this->assertIsString( $owner, 'The per-intent lock should be free after a rejected update_intent().' );
		WC_Stripe_Option_Lock::release( 'wc_stripe_intent_lock_pi_shared', $owner );
	}

	/**
	 * A setup intent stored on another order (in _stripe_setup_intent) is refused before any Stripe call.
	 *
	 * @return void
	 */
	public function test_update_intent_rejects_a_setup_intent_linked_to_another_order(): void {
		$other_order = WC_Helper_Order::create_order();
		$other_order->update_meta_data( '_stripe_setup_intent', 'seti_shared' );
		$other_order->save();

		$stripe_called = false;
		$this->spy_on_stripe_requests( $stripe_called );

		$threw = false;
		try {
			$this->mock_controller->update_intent( 'seti_shared', $this->order->get_id(), false, WC_Stripe_Payment_Methods::BLIK );
		} catch ( Exception $e ) {
			$threw = true;
		}

		$this->assertTrue( $threw, 'update_intent should refuse a setup intent already linked to another order.' );
		$this->assertFalse( $stripe_called, 'The cross-order check must reject before any Stripe call.' );

		// The lock must be released on rejection, or the shopper is locked out of retrying for its TTL.
		$owner = WC_Stripe_Option_Lock::acquire( 'wc_stripe_intent_lock_seti_shared', 60 );
		$this->assertIsString( $owner, 'The per-intent lock should be free after a rejected update_intent().' );
		WC_Stripe_Option_Lock::release( 'wc_stripe_intent_lock_seti_shared', $owner );
	}

	/**
	 * While the per-intent lock is held, a second update_intent() for that intent is refused before any Stripe call.
	 *
	 * @return void
	 */
	public function test_update_intent_rejects_when_the_intent_lock_is_held(): void {
		$lock_name = 'wc_stripe_intent_lock_pi_locked';
		$owner     = WC_Stripe_Option_Lock::acquire( $lock_name, 5 * MINUTE_IN_SECONDS );
		$this->assertIsString( $owner );

		$stripe_called = false;
		$this->spy_on_stripe_requests( $stripe_called );

		$threw = false;
		try {
			$this->mock_controller->update_intent( 'pi_locked', $this->order->get_id(), false, WC_Stripe_Payment_Methods::BLIK );
		} catch ( Exception $e ) {
			$threw = true;
		} finally {
			WC_Stripe_Option_Lock::release( $lock_name, $owner );
		}

		$this->assertTrue( $threw, 'update_intent should refuse while the intent lock is held.' );
		$this->assertFalse( $stripe_called, 'A held intent lock must reject before any Stripe call.' );
	}

	/**
	 * An intent created before the order total changed (a shipping or coupon change after the payment element loaded)
	 * is brought to the order total, but only when it is this shopper's own intent and nobody has tried to pay it yet.
	 *
	 * @dataProvider provide_update_intent_stale_amount_cases
	 *
	 * @param bool   $created_in_session Whether this shopper's session created the intent.
	 * @param string $status             The intent's status.
	 * @param bool   $same_currency      Whether the intent is in the order's currency.
	 * @param bool   $expect_success     Whether the update succeeds.
	 * @return void
	 */
	public function test_update_intent_with_a_stale_amount( bool $created_in_session, string $status, bool $same_currency, bool $expect_success ): void {
		// Avoids creating a Stripe customer in update_intent().
		$user_id = self::factory()->user->create();
		update_user_option( $user_id, '_stripe_customer_id', 'cus_mock', false );
		wp_set_current_user( $user_id );

		$order_amount = WC_Stripe_Helper::get_stripe_amount( $this->order->get_total(), $this->order->get_currency() );
		$intent       = [
			'id'                   => 'pi_stale',
			'object'               => 'payment_intent',
			'status'               => $status,
			'currency'             => $same_currency ? strtolower( $this->order->get_currency() ) : 'xxx',
			'amount'               => $order_amount + 500,
			'payment_method_types' => [ WC_Stripe_Payment_Methods::BLIK ],
			'metadata'             => new stdClass(),
		];

		$update_body = null;
		add_filter(
			'pre_http_request',
			function ( $preempt, $parsed_args, $url ) use ( $intent, &$update_body ) {
				$path = (string) wp_parse_url( $url, PHP_URL_PATH );
				if ( '/v1/payment_intents/pi_stale' === $path ) {
					$body = $intent;
					if ( 'POST' === $parsed_args['method'] ) {
						$update_body = $parsed_args['body'];
					}
				} elseif ( '/v1/customers/cus_mock' === $path ) {
					$body = [ 'id' => 'cus_mock' ];
				} else {
					return $preempt;
				}

				return [
					'response' => [ 'code' => 200 ],
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => wp_json_encode( $body ),
				];
			},
			10,
			3
		);

		$original_session = WC()->session;
		WC()->session     = new WC_Session_Handler();
		if ( $created_in_session ) {
			WC()->session->set( 'wc_stripe_created_payment_intent_ids', [ 'pi_other', 'pi_stale' ] );
		}

		$exception = null;
		try {
			$this->mock_controller->update_intent( 'pi_stale', $this->order->get_id(), false, WC_Stripe_Payment_Methods::BLIK );
		} catch ( Exception $e ) {
			$exception = $e;
		} finally {
			WC()->session = $original_session;
		}

		if ( $expect_success ) {
			$this->assertNull( $exception );
		} else {
			$this->assertInstanceOf( Exception::class, $exception );
			$this->assertSame( "We're not able to process this request. Please try again later.", $exception->getMessage() );
		}
		if ( $expect_success ) {
			$this->assertSame( $order_amount, (int) $update_body['amount'] );
		} else {
			$this->assertNull( $update_body, 'A rejected intent must not be updated.' );
		}
	}

	/**
	 * Data provider for `test_update_intent_with_a_stale_amount`.
	 *
	 * @return array
	 */
	public function provide_update_intent_stale_amount_cases(): array {
		$unpaid = WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD;

		return [
			'own unpaid intent is brought to the order total' => [ true, $unpaid, true, true ],
			'intent from another session is rejected'         => [ false, $unpaid, true, false ],
			'own intent awaiting authorization is rejected'   => [ true, WC_Stripe_Intent_Status::REQUIRES_ACTION, true, false ],
			'own intent in another currency is rejected'      => [ true, $unpaid, false, false ],
		];
	}

	/**
	 * Malformed intent IDs must be rejected before any Stripe request is sent.
	 *
	 * @dataProvider provide_malformed_intent_ids
	 * @param mixed $intent_id The malformed intent ID.
	 * @return void
	 */
	public function test_update_intent_rejects_malformed_intent_id_before_api_request( $intent_id ): void {
		$requests = $this->mock_retry_intents( [], [] );

		$thrown = false;
		try {
			$this->mock_controller->update_intent( $intent_id, $this->order->get_id(), false, WC_Stripe_Payment_Methods::BLIK );
		} catch ( Exception $e ) {
			$thrown = true;
		}

		$this->assertTrue( $thrown );
		$this->assertCount( 0, $requests );
	}

	/**
	 * Data provider for `test_update_intent_rejects_malformed_intent_id_before_api_request`.
	 *
	 * @return array
	 */
	public function provide_malformed_intent_ids(): array {
		return [
			'path traversal and fragment' => [ '../coupons/STAFF-90-OFF#' ],
			'traversal after a valid id'  => [ 'pi_new/../../coupons/STAFF-90-OFF#' ],
			'setup intent traversal'      => [ 'seti_new/../../coupons/STAFF-90-OFF#' ],
			'sub-resource'                => [ 'pi_new/cancel' ],
			'query delimiter'             => [ 'pi_new?limit=1' ],
			'fragment'                    => [ 'pi_new#' ],
			'control byte'                => [ "pi_new\n" ],
			'another object type'         => [ 'cus_new' ],
			'not a string'                => [ [ 'pi_new' ] ],
		];
	}
}
