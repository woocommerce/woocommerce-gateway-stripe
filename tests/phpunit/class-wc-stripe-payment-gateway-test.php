<?php

use PHPUnit\Framework\MockObject\MockObject;

/**
 * These tests make assertions against abstract class WC_Stripe_Payment_Gateway
 */
class WC_Stripe_Payment_Gateway_Test extends WC_Mock_Stripe_API_Unit_Test_Case {
	/**
	 * Stripe Gateway under test.
	 *
	 * @var WC_Stripe_UPE_Payment_Gateway
	 */
	private $gateway;

	/**
	 * Sets up things all tests need.
	 */
	public function set_up() {
		parent::set_up();

		$this->gateway = new WC_Stripe_UPE_Payment_Gateway();

		$this->mock_payment_method_configurations( [ WC_Stripe_Payment_Methods::CARD ] );
	}

	/**
	 * Test when `send_failed_order_email()` sends the admin failed order email itself.
	 *
	 * Pending and on-hold to failed are skipped because WooCommerce sends the email on those
	 * transitions; failed to failed is skipped because the email was sent when the order first failed.
	 *
	 * @dataProvider provide_send_failed_order_email_expectations
	 *
	 * @param array $status_update   The status update passed to the method.
	 * @param int   $expected_emails Number of admin failed order emails expected.
	 * @return void
	 */
	public function test_send_failed_order_email( array $status_update, int $expected_emails ): void {
		$order = WC_Helper_Order::create_order();

		// Make sure WooCommerce's own transition hooks are registered, as they are on a real request.
		WC()->mailer();

		$failed_order_emails = 0;
		$count_emails        = function ( $sent, $email_id ) use ( &$failed_order_emails ) {
			if ( 'failed_order' === $email_id ) {
				++$failed_order_emails;
			}
		};
		add_action( 'woocommerce_email_sent', $count_emails, 10, 2 );

		try {
			$this->gateway->send_failed_order_email( $order->get_id(), $status_update );
		} finally {
			remove_action( 'woocommerce_email_sent', $count_emails, 10 );
		}

		$this->assertSame( $expected_emails, $failed_order_emails );
	}

	/**
	 * Provider for `test_send_failed_order_email`.
	 *
	 * @return array
	 */
	public function provide_send_failed_order_email_expectations(): array {
		return [
			'no status update'  => [ [], 1 ],
			'pending to failed' => [
				[
					'from' => 'pending',
					'to'   => 'failed',
				],
				0,
			],
			'on-hold to failed' => [
				[
					'from' => 'on-hold',
					'to'   => 'failed',
				],
				0,
			],
			'failed to failed'  => [
				[
					'from' => 'failed',
					'to'   => 'failed',
				],
				0,
			],
		];
	}

	/**
	 * Legacy source callbacks retain their customer context and can still disable forced saving.
	 *
	 * @since x.x.x
	 */
	public function test_prepare_source_preserves_deprecated_filter_context(): void {
		$original_post = $_POST;
		$_POST         = [ 'stripe_token' => 'pm_context_test' ];
		$customer      = null;
		$filter        = function ( $force_save, $context ) use ( &$customer ) {
			$this->assertTrue( $force_save );
			$customer = $context;
			return false;
		};
		$api_filter    = function ( $preempt, $args, $url ) {
			return false !== strpos( $url, 'customers/cus_context_test' )
				? $this->build_response( [ 'id' => 'cus_context_test' ] )
				: $preempt;
		};

		$deprecation         = [];
		$capture_deprecation = function ( $hook, $replacement, $version, $message ) use ( &$deprecation ) {
			if ( 'wc_stripe_force_save_source' === $hook ) {
				$deprecation = [ $replacement, $version, $message ];
			}
		};

		add_filter( 'wc_stripe_force_save_source', $filter, 10, 2 );
		add_filter( 'pre_http_request', $api_filter, 10, 3 );
		add_action( 'deprecated_hook_run', $capture_deprecation, 10, 4 );
		$this->setExpectedDeprecated( 'wc_stripe_force_save_source' );

		try {
			$source = $this->gateway->prepare_source( 0, true, 'cus_context_test' );
		} finally {
			remove_filter( 'wc_stripe_force_save_source', $filter, 10 );
			remove_filter( 'pre_http_request', $api_filter, 10 );
			remove_action( 'deprecated_hook_run', $capture_deprecation, 10 );
			$_POST = $original_post;
		}

		$this->assertSame( [ '', '9.6.0', 'This filter has no direct replacement in legacy payment flows.' ], $deprecation );
		$this->assertInstanceOf( WC_Stripe_Customer::class, $customer );
		$this->assertSame( 'cus_context_test', $customer->get_id() );
		$this->assertSame( 'pm_context_test', $source->source );
	}

	/**
	 * Legacy intent callbacks retain their source ID and control future-use setup.
	 *
	 * @since x.x.x
	 *
	 * @dataProvider provide_deprecated_force_save_values
	 * @param bool $force_save Whether the callback forces saving.
	 */
	public function test_generate_create_intent_request_preserves_deprecated_filter( bool $force_save ): void {
		$original_post = $_POST;
		$_POST         = [];
		$gateway       = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->onlyMethods( [ 'generate_payment_request' ] )
			->getMock();
		$gateway->method( 'generate_payment_request' )->willReturn(
			[
				'description' => 'Legacy payment request',
				'metadata'    => [],
				'capture'     => 'true',
			]
		);

		$source = (object) [
			'customer' => 'cus_context_test',
			'source'   => 'pm_context_test',
		];
		$filter = function ( $default, $source_id ) use ( $force_save ) {
			$this->assertFalse( $default );
			$this->assertSame( 'pm_context_test', $source_id );
			return $force_save;
		};

		$deprecation         = [];
		$capture_deprecation = function ( $hook, $replacement, $version, $message ) use ( &$deprecation ) {
			if ( 'wc_stripe_force_save_source' === $hook ) {
				$deprecation = [ $replacement, $version, $message ];
			}
		};

		add_filter( 'wc_stripe_force_save_source', $filter, 10, 2 );
		add_action( 'deprecated_hook_run', $capture_deprecation, 10, 4 );
		$this->setExpectedDeprecated( 'wc_stripe_force_save_source' );

		try {
			$request = $gateway->generate_create_intent_request( WC_Helper_Order::create_order(), $source );
		} finally {
			remove_filter( 'wc_stripe_force_save_source', $filter, 10 );
			remove_action( 'deprecated_hook_run', $capture_deprecation, 10 );
			$_POST = $original_post;
		}

		$this->assertSame( [ '', '9.6.0', 'This filter has no direct replacement in legacy payment flows.' ], $deprecation );
		$this->assertIsArray( $request['metadata'] ?? null );
		if ( $force_save ) {
			$this->assertArrayHasKey( 'setup_future_usage', $request );
			$this->assertSame( 'off_session', $request['setup_future_usage'] );
			$this->assertArrayHasKey( 'save_payment_method', $request['metadata'] );
			$this->assertSame( 'true', $request['metadata']['save_payment_method'] );
		} else {
			$this->assertArrayNotHasKey( 'setup_future_usage', $request );
			$this->assertArrayNotHasKey( 'save_payment_method', $request['metadata'] );
		}
	}

	public function provide_deprecated_force_save_values(): array {
		return [
			'force saving'    => [ true ],
			'do not force it' => [ false ],
		];
	}

	/**
	 * Helper function to update test order meta data
	 */
	private function updateOrderMeta( $order, $key, $value ) {
		$order->update_meta_data( $key, $value );
	}

	/**
	 * Helper to build a mocked successful HTTP response for the Stripe API from a body array.
	 *
	 * @param array $body The response body to JSON-encode.
	 * @return array A pre-empted `pre_http_request` response.
	 */
	private function build_response( array $body ) {
		return [
			'headers'  => [],
			'body'     => wp_json_encode( $body ),
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
		];
	}

	/**
	 * Tests false is returned if payment intent is not set in the order.
	 */
	public function test_default_get_payment_intent_from_order() {
		$order  = WC_Helper_Order::create_order();
		$intent = $this->gateway->get_intent_from_order( $order );
		$this->assertFalse( $intent );
	}

	/**
	 * Tests if payment intent is fetched from Stripe API.
	 */
	public function test_success_get_payment_intent_from_order() {
		$order = WC_Helper_Order::create_order();

		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, 'pi_123' );

		$expected_intent = (object) [ 'id' => 'pi_123' ];
		$callback        = function ( $preempt, $request_args, $url ) use ( $expected_intent ) {
			$response = [
				'headers'  => [],
				'body'     => wp_json_encode( $expected_intent ),
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
			];

			$this->assertEquals( 'GET', $request_args['method'] );
			$this->assertStringEndsWith( 'payment_intents/pi_123?expand[]=payment_method', $url );

			return $response;
		};

		add_filter( 'pre_http_request', $callback, 10, 3 );

		$intent = $this->gateway->get_intent_from_order( $order );
		$this->assertEquals( $expected_intent, $intent );

		remove_filter( 'pre_http_request', $callback );
	}

	/**
	 * Tests if false is returned when error is returned from Stripe API.
	 */
	public function test_error_get_payment_intent_from_order() {
		$order = WC_Helper_Order::create_order();

		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, 'pi_123' );

		$response_error = (object) [
			'error' => [
				'code'    => 'resource_missing',
				'message' => 'error_message',
			],
		];
		$callback       = function ( $preempt, $request_args, $url ) use ( $response_error ) {
			$response = [
				'headers'  => [],
				'body'     => wp_json_encode( $response_error ),
				'response' => [
					'code'    => 404,
					'message' => 'ERR',
				],
			];

			$this->assertEquals( 'GET', $request_args['method'] );
			$this->assertStringEndsWith( 'payment_intents/pi_123?expand[]=payment_method', $url );

			return $response;
		};

		add_filter( 'pre_http_request', $callback, 10, 3 );

		$intent = $this->gateway->get_intent_from_order( $order );
		$this->assertFalse( $intent );

		remove_filter( 'pre_http_request', $callback );
		\WC_Stripe_Database_Cache::delete( \WC_Stripe_API::INVALID_API_KEY_ERROR_COUNT_CACHE_KEY );
	}

	/**
	 * Test for `are_keys_set`.
	 *
	 * @param bool   $testmode       Whether the gateway is in test mode.
	 * @param string $publishable_key The publishable key.
	 * @param string $secret_key      The secret key.
	 * @param bool   $expected        Whether the keys should be considered set.
	 * @return void
	 * @dataProvider provide_test_are_keys_set
	 */
	public function test_are_keys_set( bool $testmode, string $publishable_key, string $secret_key, bool $expected ) {
		$this->gateway->testmode        = $testmode;
		$this->gateway->publishable_key = $publishable_key;
		$this->gateway->secret_key      = $secret_key;

		$this->assertSame( $expected, $this->gateway->are_keys_set() );
	}

	/**
	 * Data provider for `test_are_keys_set`.
	 *
	 * @return array
	 */
	public function provide_test_are_keys_set(): array {
		return [
			'test mode with valid keys'   => [ true, 'pk_test_key', 'sk_test_key', true ],
			'test mode with invalid keys' => [ true, 'pk_invalid_key', 'sk_invalid_key', false ],
			'live mode with valid keys'   => [ false, 'pk_live_key', 'sk_live_key', true ],
			'live mode with invalid keys' => [ false, 'pk_invalid_key', 'sk_invalid_key', false ],
		];
	}

	public function test_is_available_returns_true_in_live_mode_with_ssl() {
		$this->gateway->testmode        = false;
		$this->gateway->enabled         = 'yes';
		$this->gateway->publishable_key = 'pk_live_key';
		$this->gateway->secret_key      = 'sk_live_key';

		// Mocking the card payment method to be available and enabled, as UPE checks for that in is_available().
		$mocked_card_pm = $this->getMockBuilder( WC_Stripe_UPE_Payment_Method_CC::class )
			->disableOriginalConstructor()
			->getMock();

		$mocked_card_pm->method( 'is_available' )
			->willReturn( true );

		$mocked_card_pm->method( 'is_enabled' )
			->willReturn( true );

		$this->gateway->payment_methods = [
			WC_Stripe_Payment_Methods::CARD => $mocked_card_pm,
		];

		// Using this to manipulate is_ssl().
		$_SERVER['HTTPS'] = 'on';

		$this->assertTrue( $this->gateway->is_available() );
	}

	public function test_is_available_returns_false_in_live_mode_with_no_ssl() {
		$this->gateway->testmode        = false;
		$this->gateway->enabled         = 'yes';
		$this->gateway->publishable_key = 'pk_live_key';
		$this->gateway->secret_key      = 'sk_live_key';

		// Using this to manipulate is_ssl().
		$_SERVER['HTTPS'] = false;

		$this->assertFalse( $this->gateway->is_available() );
	}

	public function test_is_available_returns_true_in_test_mode_with_no_ssl() {
		$this->gateway->testmode        = true;
		$this->gateway->enabled         = 'yes';
		$this->gateway->publishable_key = 'pk_test_key';
		$this->gateway->secret_key      = 'sk_test_key';

		// Mocking the card payment method to be available and enabled, as UPE checks for that in is_available().
		$mocked_card_pm = $this->getMockBuilder( WC_Stripe_UPE_Payment_Method_CC::class )
			->disableOriginalConstructor()
			->getMock();

		$mocked_card_pm->method( 'is_available' )
			->willReturn( true );

		$mocked_card_pm->method( 'is_enabled' )
			->willReturn( true );

		$this->gateway->payment_methods = [
			WC_Stripe_Payment_Methods::CARD => $mocked_card_pm,
		];

		// Using this to manipulate is_ssl().
		$_SERVER['HTTPS'] = false;

		$this->assertTrue( $this->gateway->is_available() );
	}

	/**
	 * Tests for `needs_setup` method.
	 *
	 * @param bool   $is_test_mode         Whether the gateway is in test mode.
	 * @param string $test_publishable_key Test publishable key.
	 * @param string $test_secret_key      Test secret key.
	 * @param string $publishable_key      Live publishable key.
	 * @param string $secret_key           Live secret key.
	 * @param bool   $expected             Expected result.
	 * @return void
	 * @dataProvider provide_test_needs_setup
	 */
	public function test_needs_setup( $is_test_mode, $test_publishable_key, $test_secret_key, $publishable_key, $secret_key, $expected ) {
		$stripe_settings                         = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['enabled']              = 'yes';
		$stripe_settings['testmode']             = $is_test_mode ? 'yes' : 'no';
		$stripe_settings['test_publishable_key'] = $test_publishable_key;
		$stripe_settings['test_secret_key']      = $test_secret_key;
		$stripe_settings['publishable_key']      = $publishable_key;
		$stripe_settings['secret_key']           = $secret_key;
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$gateway = new WC_Stripe_UPE_Payment_Gateway();
		$this->assertSame( $expected, $gateway->needs_setup() );
	}

	/**
	 * Provider for `test_needs_setup` method.
	 *
	 * @return array[]
	 */
	public function provide_test_needs_setup() {
		return [
			'test mode, missing keys' => [
				'is test mode'         => true,
				'test_publishable_key' => null,
				'test_secret_key'      => null,
				'publishable_key'      => null,
				'secret_key'           => null,
				'expected'             => true,
			],
			'test mode, filled keys'  => [
				'is test mode'         => true,
				'test_publishable_key' => 'pk_test_key',
				'test_secret_key'      => 'sk_test_key',
				'publishable_key'      => null,
				'secret_key'           => null,
				'expected'             => false,
			],
			'live mode, missing keys' => [
				'is test mode'         => false,
				'test_publishable_key' => null,
				'test_secret_key'      => null,
				'publishable_key'      => null,
				'secret_key'           => null,
				'expected'             => true,
			],
			'live mode, filled keys'  => [
				'is test mode'         => false,
				'test_publishable_key' => null,
				'test_secret_key'      => null,
				'publishable_key'      => 'pk_live_key',
				'secret_key'           => 'sk_live_key',
				'expected'             => false,
			],
		];
	}

	/**
	 * Create a partial mock for WC_Stripe_UPE_Payment_Gateway class.
	 *
	 * @param array $methods Method names that need to be mocked.
	 * @return MockObject|WC_Stripe_UPE_Payment_Gateway
	 */
	private function get_partial_mock_for_gateway( array $methods = [] ) {
		return $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->onlyMethods( $methods )
			->getMock();
	}

	public function test_get_balance_transaction_id_from_charge() {
		$expected_balance_transaction_id = 'txn_test123';
		$balance_transaction_object      = (object) [
			'id' => $expected_balance_transaction_id,
		];

		$charge_expanded = (object) [
			'id'                  => 'ch_test123',
			'balance_transaction' => $balance_transaction_object,
		];
		$this->assertEquals( $expected_balance_transaction_id, $this->gateway->get_balance_transaction_id_from_charge( $charge_expanded ) );

		$charge_non_expanded = (object) [
			'id'                  => 'ch_test123',
			'balance_transaction' => $expected_balance_transaction_id,
		];
		$this->assertEquals( $expected_balance_transaction_id, $this->gateway->get_balance_transaction_id_from_charge( $charge_non_expanded ) );

		/**
		 * ------------------------------------
		 * Test invalid cases.
		 * ------------------------------------
		 */
		$charge_no_balance_transaction_id = (object) [
			'id' => 'ch_test123',
		];
		$this->assertEquals( null, $this->gateway->get_balance_transaction_id_from_charge( $charge_no_balance_transaction_id ) );

		$charge_no_balance_transaction = (object) [
			'id'                  => 'ch_test123',
			'balance_transaction' => null,
		];
		$this->assertEquals( null, $this->gateway->get_balance_transaction_id_from_charge( $charge_no_balance_transaction ) );

		$charge_no_balance_transaction_object = (object) [
			'id'                  => 'ch_test123',
			'balance_transaction' => (object) [],
		];
		$this->assertEquals( null, $this->gateway->get_balance_transaction_id_from_charge( $charge_no_balance_transaction_object ) );

		$this->assertEquals( null, $this->gateway->get_balance_transaction_id_from_charge( null ) );
	}

	public function provide_test_render_subscription_payment_method_cases(): array {
		return [
			'VISA card ending in 4242'                => [
				'payment_method_type'   => 'card',
				'payment_method_fields' => [
					'brand' => 'visa',
					'last4' => '4242',
				],
				'expected_result'       => 'Via Visa card ending in 4242',
			],
			'MasterCard ending in 1234'               => [
				'payment_method_type'   => 'card',
				'payment_method_fields' => [
					'brand' => 'mastercard',
					'last4' => '1234',
				],
				// Derive the brand label from WooCommerce so the assertion tracks
				// the running WC version (it relabelled 'mastercard' from
				// 'MasterCard' to 'Mastercard'), matching the plugin's own use of
				// wc_get_credit_card_type_label() to render the title.
				'expected_result'       => sprintf( 'Via %s card ending in 1234', wc_get_credit_card_type_label( 'mastercard' ) ),
			],
			'American Express card ending in 5678'    => [
				'payment_method_type'   => 'card',
				'payment_method_fields' => [
					'brand' => 'amex',
					'last4' => '5678',
				],
				'expected_result'       => 'Via Amex card ending in 5678',
			],
			'JCB card ending in 9012'                 => [
				'payment_method_type'   => 'card',
				'payment_method_fields' => [
					'brand' => 'jcb',
					'last4' => '9012',
				],
				'expected_result'       => 'Via JCB card ending in 9012',
			],
			'Unknown card type ending in 0000'        => [
				'payment_method_type'   => 'card',
				'payment_method_fields' => [
					'brand' => 'dummy',
					'last4' => '0000',
				],
				'expected_result'       => 'Via Dummy card ending in 0000',
			],
			'Google Pay card ending in 4040'          => [
				'payment_method_type'   => 'card',
				'payment_method_fields' => [
					'brand'  => 'visa',
					'last4'  => '4040',
					'wallet' => [ 'type' => 'google_pay' ],
				],
				'expected_result'       => 'Via Google Pay (Visa) ending in 4040',
			],
			'Apple Pay card ending in 4444'           => [
				'payment_method_type'   => 'card',
				'payment_method_fields' => [
					'brand'  => 'mastercard',
					'last4'  => '4444',
					'wallet' => [ 'type' => 'apple_pay' ],
				],
				'expected_result'       => sprintf( 'Via Apple Pay (%s) ending in 4444', wc_get_credit_card_type_label( 'mastercard' ) ),
			],
			'Link wallet card stays bare'             => [
				'payment_method_type'   => 'card',
				'payment_method_fields' => [
					'brand'  => 'visa',
					'last4'  => '1881',
					'wallet' => [ 'type' => 'link' ],
				],
				'expected_result'       => 'Via Visa card ending in 1881',
			],
			'SEPA Debit ending in 1234'               => [
				'payment_method_type'   => 'sepa_debit',
				'payment_method_fields' => [
					'last4' => '1234',
				],
				'expected_result'       => 'Via SEPA Direct Debit ending in 1234',
			],
			'Cash App Pay with cashtag TEST321'       => [
				'payment_method_type'   => 'cashapp',
				'payment_method_fields' => [
					'cashtag' => 'TEST321',
				],
				'expected_result'       => 'Via Cash App Pay (TEST321)',
			],
			'Stripe Link with email test@example.com' => [
				'payment_method_type'   => 'link',
				'payment_method_fields' => [
					'email' => 'test@example.com',
				],
				'expected_result'       => 'Via Stripe Link (test@example.com)',
			],
			'ACH checking ending in 1357'             => [
				'payment_method_type'   => 'us_bank_account',
				'payment_method_fields' => [
					'account_type' => 'checking',
					'last4'        => '1357',
				],
				'expected_result'       => 'Via Checking Account ending in 1357',
			],
			'ACH savings ending in 2468'              => [
				'payment_method_type'   => 'us_bank_account',
				'payment_method_fields' => [
					'account_type' => 'savings',
					'last4'        => '2468',
				],
				'expected_result'       => 'Via Savings Account ending in 2468',
			],
			'BECS Debit ending in 3579'               => [
				'payment_method_type'   => 'au_becs_debit',
				'payment_method_fields' => [
					'last4' => '3579',
				],
				'expected_result'       => 'BECS Direct Debit ending in 3579',
			],
			'ACSS Debit ending in 4680'               => [
				'payment_method_type'   => 'acss_debit',
				'payment_method_fields' => [
					'bank_name' => 'Test Bank',
					'last4'     => '4680',
				],
				'expected_result'       => 'Via Test Bank ending in 4680',
			],
			'BACS Debit ending in 5791'               => [
				'payment_method_type'   => 'bacs_debit',
				'payment_method_fields' => [
					'last4' => '5791',
				],
				'expected_result'       => 'Via Bacs Direct Debit ending in (5791)',
			],
			'Amazon Pay with email test@example.com'  => [
				'payment_method_type'   => 'amazon_pay',
				'payment_method_fields' => [],
				'expected_result'       => 'Via Amazon Pay (test@example.com)',
				'additional_fields'     => [
					'billing_details' => [
						'email' => 'test@example.com',
					],
				],
			],
			'Unknown payment method'                  => [
				'payment_method_type'   => 'unknown',
				'payment_method_fields' => [],
				'expected_result'       => 'N/A',
			],
			'Payment method with customer mismatch'   => [
				'payment_method_type'   => 'card',
				'payment_method_fields' => [
					'brand' => 'visa',
					'last4' => '9753',
				],
				'expected_result'       => 'N/A',
				'additional_fields'     => [
					'customer' => 'cus_other',
				],
			],
		];
	}

	/**
	 * Tests for Card brand and last 4 digits are displayed correctly for subscription.
	 *
	 * @see WC_Stripe_Subscriptions_Trait::maybe_render_subscription_payment_method()
	 * @dataProvider provide_test_render_subscription_payment_method_cases
	 */
	public function test_render_subscription_payment_method( string $payment_method_type, array $payment_method_fields, string $expected_result, ?array $additional_fields = null ) {
		$mock_subscription = WC_Helper_Order::create_order(); // We can use an order as a subscription.
		$mock_subscription->set_payment_method( 'stripe' );

		static $mock_payment_method_id_counter = 0;
		++$mock_payment_method_id_counter;

		$id_suffix              = isset( $payment_method_fields['last4'] ) ? $payment_method_fields['last4'] : (string) $mock_payment_method_id_counter;
		$mock_payment_method_id = 'pm_mock' . $payment_method_type . '_' . $id_suffix;

		$mock_subscription->update_meta_data( '_stripe_source_id', $mock_payment_method_id );
		$mock_subscription->update_meta_data( '_stripe_customer_id', 'cus_mock' );
		$mock_subscription->save();

		$mock_payment_method_data                         = [
			'id'       => $mock_payment_method_id,
			'type'     => $payment_method_type,
			'customer' => 'cus_mock',
		];
		$mock_payment_method_data[ $payment_method_type ] = $payment_method_fields;

		if ( is_array( $additional_fields ) ) {
			$mock_payment_method_data = array_merge( $mock_payment_method_data, $additional_fields );
		}

		$expected_url = '/v1/payment_methods/' . $mock_payment_method_id;

		// Mock the Stripe API payment method response
		$mock_payment_method_api = function ( $preempt, $request_args, $url ) use ( $expected_url, $mock_payment_method_data ) {
			if ( str_ends_with( $url, $expected_url ) ) {
				$response = [
					'headers'  => [],
					'body'     => wp_json_encode( $mock_payment_method_data ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				];
				return $response;
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $mock_payment_method_api, 10, 3 );

		$result = $this->gateway->maybe_render_subscription_payment_method( 'N/A', $mock_subscription );

		remove_filter( 'pre_http_request', $mock_payment_method_api );

		$this->assertEquals( $expected_result, $result );
	}

	/**
	 * When a saved token backs the subscription's PaymentMethod, its pinned wallet_type
	 * is authoritative over the live PaymentMethod's wallet, so the subscription row matches
	 * the saved-token list.
	 *
	 * @see WC_Stripe_Subscriptions_Trait::maybe_render_subscription_payment_method()
	 * @dataProvider provide_test_render_subscription_prefers_saved_token_wallet_type
	 *
	 * @param string $token_wallet_type   wallet_type pinned on the saved token.
	 * @param string $live_wallet_type    wallet type reported by the live Stripe PaymentMethod.
	 * @param string $expected_result     Expected rendered row text.
	 */
	public function test_render_subscription_prefers_saved_token_wallet_type( string $token_wallet_type, string $live_wallet_type, string $expected_result ) {
		$user_id           = $this->factory()->user->create();
		$payment_method_id = 'pm_mock_shared_card';

		$mock_subscription = WC_Helper_Order::create_order( $user_id );
		$mock_subscription->set_payment_method( 'stripe' );
		$mock_subscription->update_meta_data( '_stripe_source_id', $payment_method_id );
		$mock_subscription->update_meta_data( '_stripe_customer_id', 'cus_mock' );
		$mock_subscription->save();

		// Saved token for the same card, pinned to $token_wallet_type.
		$token = new WC_Stripe_Payment_Token_CC();
		$token->set_gateway_id( WC_Stripe_UPE_Payment_Gateway::ID );
		$token->set_token( $payment_method_id );
		$token->set_card_type( 'visa' );
		$token->set_last4( '4242' );
		$token->set_expiry_month( '12' );
		$token->set_expiry_year( '2030' );
		$token->set_wallet_type( $token_wallet_type );
		$token->set_user_id( $user_id );
		$token->save();

		$card_fields = [
			'brand' => 'visa',
			'last4' => '4242',
		];
		if ( '' !== $live_wallet_type ) {
			$card_fields['wallet'] = [ 'type' => $live_wallet_type ];
		}

		$mock_payment_method_data = [
			'id'       => $payment_method_id,
			'type'     => WC_Stripe_Payment_Methods::CARD,
			'customer' => 'cus_mock',
			'card'     => $card_fields,
		];

		$expected_url            = '/v1/payment_methods/' . $payment_method_id;
		$mock_payment_method_api = function ( $preempt, $request_args, $url ) use ( $expected_url, $mock_payment_method_data ) {
			if ( str_ends_with( $url, $expected_url ) ) {
				return [
					'headers'  => [],
					'body'     => wp_json_encode( $mock_payment_method_data ),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				];
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $mock_payment_method_api, 10, 3 );

		$result = $this->gateway->maybe_render_subscription_payment_method( 'N/A', $mock_subscription );

		remove_filter( 'pre_http_request', $mock_payment_method_api );

		$this->assertEquals( $expected_result, $result );
	}

	/**
	 * Data provider for test_render_subscription_prefers_saved_token_wallet_type.
	 *
	 * @return array[]
	 */
	public function provide_test_render_subscription_prefers_saved_token_wallet_type(): array {
		return [
			'pinned bare card wins over live wallet' => [ '', 'google_pay', 'Via Visa card ending in 4242' ],
			'pinned wallet wins over bare live card' => [ 'google_pay', '', 'Via Google Pay (Visa) ending in 4242' ],
			'pinned wallet matches live wallet'      => [ 'apple_pay', 'apple_pay', 'Via Apple Pay (Visa) ending in 4242' ],
		];
	}

	/**
	 * Tests zero amount refunds.
	 */
	public function test_process_refund_on_zero_amount() {
		$order = WC_Helper_Order::create_order();
		$order->set_transaction_id( 'ch_123' ); // Set the charge ID as transaction ID
		$this->updateOrderMeta( $order, '_stripe_charge_captured', 'yes' );
		$order->save();
		$order_id = $order->get_id();

		$result = $this->gateway->process_refund( $order_id, 0 );
		$this->assertSame( true, $result );
	}

	/**
	 * Tests that a failed captured-state lookup surfaces the lookup error instead of
	 * being treated as an uncaptured charge (which would suggest a manual refund for
	 * money Stripe may still hold).
	 */
	public function test_process_refund_fails_when_captured_state_cannot_be_resolved() {
		$order = WC_Helper_Order::create_order();
		$order->set_transaction_id( 'ch_123' );
		$order->save();
		$order_id = $order->get_id();

		// No captured flag recorded, so process_refund resolves it by fetching the charge.
		$callback = function ( $preempt, $request_args, $url ) {
			if ( strpos( $url, 'charges/ch_123' ) !== false ) {
				return $this->build_response(
					[
						'error' => (object) [
							'type'    => 'invalid_request_error',
							'message' => 'No such charge: ch_123',
						],
					]
				);
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $callback, 10, 3 );

		$result = $this->gateway->process_refund( $order_id, 10.00 );

		remove_filter( 'pre_http_request', $callback );

		$this->assertWPError( $result );
		$this->assertSame( 'stripe_error', $result->get_error_code() );
		// The lookup failure itself reaches the merchant, not uncaptured-charge guidance.
		$this->assertStringContainsString( 'No such charge: ch_123', $result->get_error_message() );

		// Nothing was recorded from the failed resolution: the flag stays unwritten so a
		// later attempt resolves again instead of trusting a fabricated value.
		$this->assertSame( '', wc_get_order( $order_id )->get_meta( '_stripe_charge_captured' ) );
	}

	/**
	 * Tests that process_refund rejects negative amounts without contacting Stripe.
	 * WC_Stripe_Helper::get_stripe_amount() strips the sign, so an unguarded negative
	 * amount would refund the absolute value instead of failing.
	 *
	 * @dataProvider provide_test_process_refund_fails_on_negative_amount
	 * @param string $captured_meta Stored _stripe_charge_captured value ('' = never recorded).
	 */
	public function test_process_refund_fails_on_negative_amount( string $captured_meta ) {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( 'USD' );
		$order->set_transaction_id( 'ch_123' );
		if ( '' !== $captured_meta ) {
			$this->updateOrderMeta( $order, '_stripe_charge_captured', $captured_meta );
		}
		$order->save();
		$order_id = $order->get_id();

		$requested_urls = [];

		$callback = function ( $preempt, $request_args, $url ) use ( &$requested_urls ) {
			$requested_urls[] = $url;
			return $preempt;
		};

		add_filter( 'pre_http_request', $callback, 10, 3 );

		$result = $this->gateway->process_refund( $order_id, -10 );

		remove_filter( 'pre_http_request', $callback );

		$this->assertWPError( $result );
		$this->assertSame( 'stripe_error', $result->get_error_code() );
		$this->assertStringContainsString( 'must be greater than or equal to zero', $result->get_error_message() );

		// No request reached Stripe: an unguarded -10 would have refunded +10, and a
		// missing captured flag must not trigger the charge lookup for a doomed refund.
		$this->assertSame( [], $requested_urls );
	}

	/**
	 * Data provider for test_process_refund_fails_on_negative_amount.
	 *
	 * @return array[]
	 */
	public function provide_test_process_refund_fails_on_negative_amount(): array {
		return [
			'captured charge'               => [ 'yes' ],
			'authorize-only charge'         => [ 'no' ],
			'captured state never recorded' => [ '' ],
			'unexpected stored value'       => [ 'maybe' ],
		];
	}

	/**
	 * Tests successful refund processing with a positive amount.
	 */
	public function test_process_refund_success() {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( 'USD' );
		$order->set_transaction_id( 'ch_123' );
		$order->update_meta_data( '_stripe_charge_captured', 'yes' );
		$order->save();
		$order_id = $order->get_id();

		// Mock the Stripe API refund response
		$callback = function ( $preempt, $request_args, $url ) {
			if ( strpos( $url, 'refunds' ) !== false ) {
				$response = [
					'headers'  => [],
					'body'     => wp_json_encode(
						[
							'id'       => 're_123',
							'object'   => 'refund',
							'amount'   => 1000, // $10.00
							'currency' => 'usd',
							'charge'   => 'ch_123',
							'status'   => 'succeeded',
						]
					),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				];
				return $response;
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $callback, 10, 3 );

		$result = $this->gateway->process_refund( $order_id, 10.00, 'Customer requested' );
		$this->assertTrue( $result );

		// A direct call with no WC refund record (e.g. voiding via cancel_payment) must not fatal.
		$this->assertCount( 0, wc_get_order( $order_id )->get_refunds() );

		remove_filter( 'pre_http_request', $callback );
	}

	/**
	 * Tests that process_refund stores the Stripe refund ID on the WC refund record.
	 */
	public function test_process_refund_stores_refund_id_on_refund_record() {
		$refund_meta_key = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Order_Helper::class, 'META_STRIPE_REFUND_ID', 'string' );

		$order = WC_Helper_Order::create_order();
		$order->set_currency( 'USD' );
		$order->set_transaction_id( 'ch_123' );
		$order->update_meta_data( '_stripe_charge_captured', 'yes' );
		$order->save();
		$order_id = $order->get_id();

		// WC core creates and saves the refund record before invoking the gateway.
		$refund = wc_create_refund(
			[
				'order_id' => $order_id,
				'amount'   => 10.00,
				'reason'   => 'Customer requested',
			]
		);
		$this->assertNotWPError( $refund );

		$callback = function ( $preempt, $request_args, $url ) {
			if ( strpos( $url, 'refunds' ) !== false ) {
				return $this->build_response(
					[
						'id'       => 're_123',
						'object'   => 'refund',
						'amount'   => 1000,
						'currency' => 'usd',
						'charge'   => 'ch_123',
						'status'   => 'succeeded',
					]
				);
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $callback, 10, 3 );

		$result = $this->gateway->process_refund( $order_id, 10.00, 'Customer requested' );
		$this->assertTrue( $result );

		remove_filter( 'pre_http_request', $callback );

		$reloaded_refund = wc_get_order( $refund->get_id() );
		$this->assertSame( 're_123', $reloaded_refund->get_meta( $refund_meta_key ) );
		$this->assertSame( 're_123', WC_Stripe_Order_Helper::get_instance()->get_stripe_refund_id( wc_get_order( $order_id ) ) );
	}

	/**
	 * Tests that multiple partial refunds each keep their own Stripe refund ID.
	 */
	public function test_process_refund_multiple_refunds_keep_distinct_ids() {
		$refund_meta_key = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Order_Helper::class, 'META_STRIPE_REFUND_ID', 'string' );

		$order = WC_Helper_Order::create_order();
		$order->set_currency( 'USD' );
		$order->set_transaction_id( 'ch_123' );
		$order->update_meta_data( '_stripe_charge_captured', 'yes' );
		$order->save();
		$order_id = $order->get_id();

		$mock_refund_id     = 're_1';
		$mock_refund_amount = 500;

		$callback = function ( $preempt, $request_args, $url ) use ( &$mock_refund_id, &$mock_refund_amount ) {
			if ( strpos( $url, 'refunds' ) !== false ) {
				return $this->build_response(
					[
						'id'       => $mock_refund_id,
						'object'   => 'refund',
						'amount'   => $mock_refund_amount,
						'currency' => 'usd',
						'charge'   => 'ch_123',
						'status'   => 'succeeded',
					]
				);
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $callback, 10, 3 );

		$wc_refund_1 = wc_create_refund(
			[
				'order_id' => $order_id,
				'amount'   => 5.00,
			]
		);
		$this->assertNotWPError( $wc_refund_1 );
		$this->assertTrue( $this->gateway->process_refund( $order_id, 5.00 ) );

		$mock_refund_id     = 're_2';
		$mock_refund_amount = 700;

		$wc_refund_2 = wc_create_refund(
			[
				'order_id' => $order_id,
				'amount'   => 7.00,
			]
		);
		$this->assertNotWPError( $wc_refund_2 );
		$this->assertTrue( $this->gateway->process_refund( $order_id, 7.00 ) );

		remove_filter( 'pre_http_request', $callback );

		$this->assertSame( 're_1', wc_get_order( $wc_refund_1->get_id() )->get_meta( $refund_meta_key ) );
		$this->assertSame( 're_2', wc_get_order( $wc_refund_2->get_id() )->get_meta( $refund_meta_key ) );
		$this->assertSame( 're_2', WC_Stripe_Order_Helper::get_instance()->get_stripe_refund_id( wc_get_order( $order_id ) ) );
	}

	/**
	 * Tests that a refund record whose amount does not match the Stripe response is left untagged.
	 */
	public function test_process_refund_skips_refund_record_on_amount_mismatch() {
		$refund_meta_key = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Order_Helper::class, 'META_STRIPE_REFUND_ID', 'string' );

		$order = WC_Helper_Order::create_order();
		$order->set_currency( 'USD' );
		$order->set_transaction_id( 'ch_123' );
		$order->update_meta_data( '_stripe_charge_captured', 'yes' );
		$order->save();
		$order_id = $order->get_id();

		// Record for a different amount than what Stripe reports refunded.
		$refund = wc_create_refund(
			[
				'order_id' => $order_id,
				'amount'   => 5.00,
			]
		);
		$this->assertNotWPError( $refund );

		$callback = function ( $preempt, $request_args, $url ) {
			if ( strpos( $url, 'refunds' ) !== false ) {
				return $this->build_response(
					[
						'id'       => 're_123',
						'object'   => 'refund',
						'amount'   => 1000,
						'currency' => 'usd',
						'charge'   => 'ch_123',
						'status'   => 'succeeded',
					]
				);
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $callback, 10, 3 );

		$result = $this->gateway->process_refund( $order_id, 10.00 );
		$this->assertTrue( $result );

		remove_filter( 'pre_http_request', $callback );

		$this->assertSame( '', wc_get_order( $refund->get_id() )->get_meta( $refund_meta_key ) );
		$this->assertSame( 're_123', WC_Stripe_Order_Helper::get_instance()->get_stripe_refund_id( wc_get_order( $order_id ) ) );
	}

	/**
	 * Tests that process_refund recovers a missing charge ID from the stored payment intent.
	 */
	public function test_process_refund_recovers_missing_charge_id_from_intent() {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( 'USD' );
		// No transaction ID, but the intent is present.
		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, 'pi_123' );
		$order->save();
		$order_id = $order->get_id();

		$callback = function ( $preempt, $request_args, $url ) {
			if ( strpos( $url, 'payment_intents/pi_123' ) !== false ) {
				return $this->build_response(
					[
						'id'            => 'pi_123',
						'object'        => 'payment_intent',
						'status'        => 'succeeded',
						'latest_charge' => 'ch_123',
					]
				);
			}
			if ( strpos( $url, 'charges/ch_123' ) !== false ) {
				return $this->build_response(
					[
						'id'       => 'ch_123',
						'object'   => 'charge',
						'captured' => true,
						'status'   => 'succeeded',
					]
				);
			}
			if ( strpos( $url, 'refunds' ) !== false ) {
				return $this->build_response(
					[
						'id'       => 're_123',
						'object'   => 'refund',
						'amount'   => 1000,
						'currency' => 'usd',
						'charge'   => 'ch_123',
						'status'   => 'succeeded',
					]
				);
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $callback, 10, 3 );

		$result = $this->gateway->process_refund( $order_id, 10.00, 'Customer requested' );
		$this->assertTrue( $result );

		// The recovered charge ID is persisted on the order.
		$reloaded = wc_get_order( $order_id );
		$this->assertSame( 'ch_123', $reloaded->get_transaction_id() );

		remove_filter( 'pre_http_request', $callback );
	}

	/**
	 * Tests that process_refund returns false when the charge ID can't be recovered.
	 */
	public function test_process_refund_returns_false_when_charge_id_unrecoverable() {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( 'USD' );
		$order->save();
		$order_id = $order->get_id();

		$result = $this->gateway->process_refund( $order_id, 10.00, 'Customer requested' );
		$this->assertFalse( $result );
	}

	/**
	 * Tests that process_refund returns false when the intent is present but the
	 * charge lookup blows up — `get_latest_charge_from_intent()` throws,
	 * `recover_charge_id_from_intent()` returns '', and process_refund bails
	 * gracefully instead of letting the exception escape.
	 */
	public function test_process_refund_returns_false_when_intent_charge_lookup_throws() {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( 'USD' );
		// No transaction ID, intent present — triggers the recover path.
		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, 'pi_456' );
		$order->save();
		$order_id = $order->get_id();

		$callback = function ( $preempt, $request_args, $url ) {
			if ( strpos( $url, 'payment_intents/pi_456' ) !== false ) {
				return $this->build_response(
					[
						'id'            => 'pi_456',
						'object'        => 'payment_intent',
						'status'        => 'succeeded',
						'latest_charge' => 'ch_456',
					]
				);
			}
			if ( strpos( $url, 'charges/ch_456' ) !== false ) {
				// Stripe-style error response — get_charge_object() throws on this.
				return $this->build_response(
					[
						'error' => (object) [
							'type'    => 'invalid_request_error',
							'message' => 'No such charge: ch_456',
						],
					]
				);
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $callback, 10, 3 );

		$result = $this->gateway->process_refund( $order_id, 10.00, 'Customer requested' );
		$this->assertFalse( $result );

		// The transaction ID stays empty because the recover path bailed.
		$reloaded = wc_get_order( $order_id );
		$this->assertSame( '', (string) $reloaded->get_transaction_id() );

		remove_filter( 'pre_http_request', $callback );
	}

	/**
	 * Tests that process_refund voids pre-authorization on cancel (uncaptured charge).
	 */
	public function test_process_refund_voids_pre_auth_on_cancel() {
		$order = WC_Helper_Order::create_order();

		$order->set_transaction_id( 'ch_123' );
		$this->updateOrderMeta( $order, '_stripe_charge_captured', 'no' );
		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, 'pi_123' );
		$order->save();
		$order_id = $order->get_id();

		// Mock the Stripe API to simulate a successful void/cancel
		$callback = function ( $preempt, $request_args, $url ) {
			// Simulate a PaymentIntent cancel or charge refund for pre-auth
			if ( strpos( $url, 'payment_intents' ) !== false || strpos( $url, 'cancel' ) !== false ) {
				$response = [
					'headers'  => [],
					'body'     => wp_json_encode(
						[
							'id'            => 'pi_123',
							'object'        => 'payment_intent',
							'status'        => 'requires_capture',
							'latest_charge' => 'ch_123',
						]
					),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				];
				return $response;
			}
			if ( strpos( $url, 'charges' ) !== false ) {
				$response = [
					'headers'  => [],
					'body'     => wp_json_encode(
						[
							'id'      => 'ch_123',
							'object'  => 'charge',
							'status'  => 'succeeded',
							'refunds' => [
								'data' => [
									[
										'id'     => 're_123',
										'amount' => 1000,
										'status' => 'succeeded',
									],
								],
							],
						]
					),
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
				];
				return $response;
			}
			return $preempt;
		};
		add_filter( 'pre_http_request', $callback, 10, 3 );

		// Should not return early, should attempt to void pre-auth
		$result = $this->gateway->process_refund( $order_id );

		// For uncaptured charges, process_refund returns false if refund was initiated by changing order status
		$this->assertFalse( $result );

		remove_filter( 'pre_http_request', $callback );
	}

	/**
	 * Tests that process_refund reconciles a missing captured flag from the charge itself.
	 * Async-confirmed orders (e.g. ACH microdeposits) never write the meta at checkout,
	 * and treating that as "not captured" used to silently skip the refund request.
	 */
	public function test_process_refund_reconciles_missing_captured_meta_from_charge() {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( 'USD' );
		// Transaction ID back-filled by the async completion webhooks; captured meta never written.
		$order->set_transaction_id( 'py_123' );
		$order->save();
		$order_id = $order->get_id();

		$callback = function ( $preempt, $request_args, $url ) {
			if ( strpos( $url, 'charges/py_123' ) !== false ) {
				return $this->build_response(
					[
						'id'       => 'py_123',
						'object'   => 'charge',
						'captured' => true,
						'status'   => 'succeeded',
					]
				);
			}
			if ( strpos( $url, 'refunds' ) !== false ) {
				return $this->build_response(
					[
						'id'       => 're_123',
						'object'   => 'refund',
						'amount'   => 1000,
						'currency' => 'usd',
						'charge'   => 'py_123',
						'status'   => 'succeeded',
					]
				);
			}
			return $preempt;
		};

		add_filter( 'pre_http_request', $callback, 10, 3 );

		$result = $this->gateway->process_refund( $order_id, 10.00, 'Customer requested' );
		$this->assertTrue( $result );

		remove_filter( 'pre_http_request', $callback );

		// The reconciled captured state is persisted for subsequent refund paths.
		$this->assertSame( 'yes', wc_get_order( $order_id )->get_meta( '_stripe_charge_captured' ) );
	}

	/**
	 * Tests for `payment_icons`.
	 *
	 * @param bool   $optimized_checkout_enabled Whether Optimized Checkout is enabled.
	 * @param mixed  $filter                     The filter to apply.
	 * @param array  $expected                   The expected result.
	 * @return void
	 *
	 * @dataProvider provide_test_payment_icons
	 */
	public function test_payment_icons( $optimized_checkout_enabled, $filter, $expected ) {
		if ( $optimized_checkout_enabled ) {
			OC_Test_Helper::enable_oc();
		}

		if ( $filter ) {
			add_filter( 'wc_stripe_payment_icons', $filter );
		}

		$gateway = new WC_Stripe_UPE_Payment_Gateway();
		$actual  = $gateway->payment_icons();
		// Clean up
		OC_Test_Helper::disable_oc();
		if ( $filter ) {
			remove_filter( 'wc_stripe_payment_icons', $filter );
		}

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Provider for `test_payment_icons`.
	 *
	 * @return array[]
	 */
	public function provide_test_payment_icons() {
		$mocked_filter = function () {
			return [];
		};

		return [
			'default'                    => [
				'optimized checkout enabled' => false,
				'filter'                     => null,
				'expected'                   => [
					'us_bank_account' => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/bank-debit.svg" class="stripe-ach-icon stripe-icon" alt="ACH" />',
					'acss_debit'      => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/bank-debit.svg" class="stripe-ach-icon stripe-icon" alt="Pre-Authorized Debit" />',
					'alipay'          => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/alipay.svg" class="stripe-alipay-icon stripe-icon" alt="Alipay" />',
					'au_becs_debit'   => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/bank-debit.svg" class="stripe-ach-icon stripe-icon" alt="BECS Direct Debit" />',
					'blik'            => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/blik.svg" class="stripe-blik-icon stripe-icon" alt="BLIK" />',
					'wechat_pay'      => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/wechat.svg" class="stripe-wechat-icon stripe-icon" alt="Wechat Pay" />',
					'bancontact'      => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/bancontact.svg" class="stripe-bancontact-icon stripe-icon" alt="Bancontact" />',
					'ideal'           => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/ideal-wero.svg" class="stripe-ideal-icon stripe-icon" alt="' . esc_attr__( 'iDEAL | Wero', 'woocommerce-gateway-stripe' ) . '" />',
					'p24'             => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/p24.svg" class="stripe-p24-icon stripe-icon" alt="P24" />',
					'giropay'         => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/giropay.svg" class="stripe-giropay-icon stripe-icon" alt="giropay" />',
					'klarna'          => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/klarna.svg" class="stripe-klarna-icon stripe-icon" alt="Klarna" />',
					'affirm'          => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/affirm.svg" class="stripe-affirm-icon stripe-icon" alt="Affirm" />',
					'eps'             => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/eps.svg" class="stripe-eps-icon stripe-icon" alt="EPS" />',
					'multibanco'      => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/multibanco.svg" class="stripe-multibanco-icon stripe-icon" alt="Multibanco" />',
					'sofort'          => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/sofort.svg" class="stripe-sofort-icon stripe-icon" alt="Sofort" />',
					'sepa'            => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/sepa.svg" class="stripe-sepa-icon stripe-icon" alt="SEPA" />',
					'boleto'          => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/boleto.svg" class="stripe-boleto-icon stripe-icon" alt="Boleto" />',
					'oxxo'            => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/oxxo.svg" class="stripe-oxxo-icon stripe-icon" alt="OXXO" />',
					'cards'           => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/cards.svg" class="stripe-cards-icon stripe-icon" alt="Credit / Debit Card" />',
					'cashapp'         => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/cashapp.svg" class="stripe-cashapp-icon stripe-icon" alt="Cash App Pay" />',
				],
			],
			'Optimized Checkout enabled' => [
				'optimized checkout enabled' => true,
				'filter'                     => null,
				'expected'                   => [
					'us_bank_account' => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/bank-debit.svg" class="stripe-ach-icon stripe-icon" alt="ACH" />',
					'acss_debit'      => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/bank-debit.svg" class="stripe-ach-icon stripe-icon" alt="Pre-Authorized Debit" />',
					'alipay'          => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/alipay.svg" class="stripe-alipay-icon stripe-icon" alt="Alipay" />',
					'au_becs_debit'   => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/bank-debit.svg" class="stripe-ach-icon stripe-icon" alt="BECS Direct Debit" />',
					'blik'            => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/blik.svg" class="stripe-blik-icon stripe-icon" alt="BLIK" />',
					'wechat_pay'      => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/wechat.svg" class="stripe-wechat-icon stripe-icon" alt="Wechat Pay" />',
					'bancontact'      => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/bancontact.svg" class="stripe-bancontact-icon stripe-icon" alt="Bancontact" />',
					'ideal'           => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/ideal-wero.svg" class="stripe-ideal-icon stripe-icon" alt="' . esc_attr__( 'iDEAL | Wero', 'woocommerce-gateway-stripe' ) . '" />',
					'p24'             => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/p24.svg" class="stripe-p24-icon stripe-icon" alt="P24" />',
					'giropay'         => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/giropay.svg" class="stripe-giropay-icon stripe-icon" alt="giropay" />',
					'klarna'          => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/klarna.svg" class="stripe-klarna-icon stripe-icon" alt="Klarna" />',
					'affirm'          => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/affirm.svg" class="stripe-affirm-icon stripe-icon" alt="Affirm" />',
					'eps'             => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/eps.svg" class="stripe-eps-icon stripe-icon" alt="EPS" />',
					'multibanco'      => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/multibanco.svg" class="stripe-multibanco-icon stripe-icon" alt="Multibanco" />',
					'sofort'          => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/sofort.svg" class="stripe-sofort-icon stripe-icon" alt="Sofort" />',
					'sepa'            => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/sepa.svg" class="stripe-sepa-icon stripe-icon" alt="SEPA" />',
					'boleto'          => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/boleto.svg" class="stripe-boleto-icon stripe-icon" alt="Boleto" />',
					'oxxo'            => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/oxxo.svg" class="stripe-oxxo-icon stripe-icon" alt="OXXO" />',
					'cards'           => '',
					'cashapp'         => '<img src="' . WC_STRIPE_PLUGIN_URL . '/assets/images/cashapp.svg" class="stripe-cashapp-icon stripe-icon" alt="Cash App Pay" />',
				],
			],
			'filter applied'             => [
				'optimized checkout enabled' => false,
				'filter'                     => $mocked_filter,
				'expected'                   => [],
			],
		];
	}

	/**
	 * Test that non-retryable error codes return false
	 *
	 * @dataProvider non_retryable_error_codes_provider
	 */
	public function test_non_retryable_error_codes_return_false( $error_code ) {
		$error       = new \stdClass();
		$error->code = $error_code;
		$error->type = 'invalid_request_error';

		$result = $this->gateway->is_retryable_error( $error );

		$this->assertFalse( $result, "Error code '{$error_code}' should not be retryable" );
	}

	/**
	 * Data provider for non-retryable error codes
	 */
	public function non_retryable_error_codes_provider() {
		return [
			'payment_intent_mandate_invalid'   => [ 'payment_intent_mandate_invalid' ],
			'charge_exceeds_transaction_limit' => [ 'charge_exceeds_transaction_limit' ],
			'amount_too_small'                 => [ 'amount_too_small' ],
			'card_declined'                    => [ 'card_declined' ],
			'payment_method_provider_decline'  => [ 'payment_method_provider_decline' ],
		];
	}

	/**
	 * Test that retryable error types return true
	 *
	 * @dataProvider retryable_error_types_provider
	 */
	public function test_retryable_error_types_return_true( $error_type ) {
		$error       = new \stdClass();
		$error->type = $error_type;

		$result = $this->gateway->is_retryable_error( $error );

		$this->assertTrue( $result, "Error type '{$error_type}' should be retryable" );
	}

	/**
	 * Data provider for retryable error types
	 */
	public function retryable_error_types_provider() {
		return [
			'invalid_request_error' => [ 'invalid_request_error' ],
			'idempotency_error'     => [ 'idempotency_error' ],
			'rate_limit_error'      => [ 'rate_limit_error' ],
			'api_connection_error'  => [ 'api_connection_error' ],
			'api_error'             => [ 'api_error' ],
		];
	}

	/**
	 * Test that invalid_request_error with non-blocked error codes returns true
	 *
	 * This explicitly tests the case where we have an invalid_request_error type
	 * with an error code that is NOT in the non-retryable codes list.
	 */
	public function test_invalid_request_error_with_non_blocked_code_is_retryable() {
		$error       = new \stdClass();
		$error->type = 'invalid_request_error';
		$error->code = 'non_existent_code';

		$result = $this->gateway->is_retryable_error( $error );

		$this->assertTrue( $result, 'invalid_request_error with non-blocked code should be retryable' );
	}

	/**
	 * Tests for the `disable_subscription_edit_for_india` method.
	 *
	 * @param bool   $is_subscription            Whether the order is a subscription.
	 * @param bool   $is_subscriptions_edit_page Whether the current page is the subscriptions edit page.
	 * @param bool   $has_parent_order           Whether the subscription has a parent order.
	 * @param string $parent_mandate_id          The mandate ID of the parent order (if applicable).
	 * @param array  $payment_method             The payment method data to mock.
	 * @param bool   $expected                   The expected result.
	 * @return void
	 * @dataProvider provide_test_disable_subscription_edit_for_india
	 * @see \WC_Stripe_Subscriptions_Trait::disable_subscription_edit_for_india()
	 */
	public function test_disable_subscription_edit_for_india(
		bool $is_subscription,
		bool $is_subscriptions_edit_page,
		bool $has_parent_order,
		string $parent_mandate_id,
		array $payment_method,
		bool $expected
	): void {
		$subscription = new \WC_Subscription();
		$subscription->update_meta_data( '_stripe_source_id', $payment_method['id'] ?? '' );
		$subscription->save_meta_data();
		$subscription->save();

		if ( $has_parent_order ) {
			$order = WC_Helper_Order::create_order();
			if ( $parent_mandate_id ) {
				$order->update_meta_data( '_stripe_mandate_id', $parent_mandate_id );
				$order->save_meta_data();
			}
			$subscription->set_parent_id( $order->get_id() );
			$subscription->save();
		}

		WC_Subscriptions_Helpers::$wcs_is_subscription = $is_subscription;

		if ( $is_subscriptions_edit_page ) {
			$_REQUEST = [
				'post'   => $subscription,
				'action' => 'edit',
			];
		}

		// Mock response from Stripe API using request arguments.
		$mock_request = function ( $preempt, $parsed_args, $url ) use ( $payment_method ) {
			if ( ! str_starts_with( $url, 'https://api.stripe.com/v1/payment_methods/' ) ) {
				return $preempt;
			}

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => json_encode( $payment_method ),
			];
		};

		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		$actual = $this->gateway->disable_subscription_edit_for_india( true, $subscription );

		// Clean up.
		if ( ! empty( $payment_method['id'] ) ) {
			\WC_Stripe_Database_Cache::delete( 'payment_method_for_source_' . $payment_method['id'] );
		}
		remove_filter( 'pre_http_request', $mock_request, 10, 3 );
		WC_Subscriptions_Helpers::$wcs_is_subscription = null;
		unset( $_REQUEST );

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Data provider for `test_disable_subscription_edit_for_india` method.
	 *
	 * @return array
	 */
	public function provide_test_disable_subscription_edit_for_india(): array {
		return [
			'not a subscription'               => [
				'is subscription'   => false,
				'edit page'         => false,
				'has parent order'  => true,
				'parent mandate ID' => 'mandate_123',
				'payment method'    => [
					'id'   => 'pm_789',
					'type' => 'card',
					'card' => [
						'country' => 'IN',
					],
				],
				'expected'          => true,
			],
			'not subscriptions edit page'      => [
				'is subscription'   => true,
				'edit page'         => false,
				'has parent order'  => true,
				'parent mandate ID' => 'mandate_123',
				'payment method'    => [
					'id'   => 'pm_789',
					'type' => 'card',
					'card' => [
						'country' => 'IN',
					],
				],
				'expected'          => true,
			],
			'missing parent order'             => [
				'is subscription'   => true,
				'edit page'         => true,
				'has parent order'  => false,
				'parent mandate ID' => '',
				'payment method'    => [],
				'expected'          => true,
			],
			'parent order lacks mandate ID'    => [
				'is subscription'   => true,
				'edit page'         => true,
				'has parent order'  => true,
				'parent mandate ID' => '',
				'payment method'    => [],
				'expected'          => true,
			],
			'missing payment method ID meta'   => [
				'is subscription'   => true,
				'edit page'         => true,
				'has parent order'  => true,
				'parent mandate ID' => 'mandate_123',
				'payment method'    => [],
				'expected'          => true,
			],
			'payment method is sepa debit'     => [
				'is subscription'   => true,
				'edit page'         => true,
				'has parent order'  => true,
				'parent mandate ID' => 'mandate_123',
				'payment method'    => [
					'id'         => 'pm_123',
					'type'       => 'sepa_debit',
					'sepa_debit' => [
						'amount_type'     => '',
						'supported_types' => [],
					],
				],
				'expected'          => true,
			],
			'method is card, but not indian'   => [
				'is subscription'   => true,
				'edit page'         => true,
				'has parent order'  => true,
				'parent mandate ID' => 'mandate_123',
				'payment method'    => [
					'id'   => 'pm_456',
					'type' => 'card',
					'card' => [
						'country' => 'US',
					],
				],
				'expected'          => true,
			],
			'method is indian card'            => [
				'is subscription'   => true,
				'edit page'         => true,
				'has parent order'  => true,
				'parent mandate ID' => 'mandate_123',
				'payment method'    => [
					'id'   => 'pm_789',
					'type' => 'card',
					'card' => [
						'country' => 'IN',
					],
				],
				'expected'          => false,
			],
			'method is indian Google Pay card' => [
				'is subscription'   => true,
				'edit page'         => true,
				'has parent order'  => true,
				'parent mandate ID' => 'mandate_123',
				'payment method'    => [
					'id'     => 'pm_789',
					'type'   => 'card',
					'card'   => [
						'country' => 'IN',
					],
					'wallet' => [
						'type' => 'google_pay',
					],
				],
				'expected'          => false,
			],
		];
	}

	/**
	 * @dataProvider provide_update_fees_scenarios
	 */
	public function test_update_fees( $existing_fee, $existing_net, $api_fee, $api_net, $replace, $expected_fee, $expected_net ) {
		$order        = WC_Helper_Order::create_order();
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		if ( 0 !== $existing_fee ) {
			$order_helper->update_stripe_fee( $order, $existing_fee );
		}
		if ( 0 !== $existing_net ) {
			$order_helper->update_stripe_net( $order, $existing_net );
		}

		// Mock the Stripe API balance transaction response.
		$mock_response = [
			'headers'  => [],
			'body'     => wp_json_encode(
				[
					'fee'      => $api_fee,
					'net'      => $api_net,
					'currency' => 'usd',
				]
			),
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
		];

		$filter = function () use ( $mock_response ) {
			return $mock_response;
		};
		add_filter( 'pre_http_request', $filter );

		$this->gateway->update_fees( $order, 'txn_test123', $replace );

		remove_filter( 'pre_http_request', $filter );

		$this->assertEquals( $expected_fee, (float) $order_helper->get_stripe_fee( $order ) );
		$this->assertEquals( $expected_net, (float) $order_helper->get_stripe_net( $order ) );
	}

	/**
	 * Tests that update_fees leaves existing meta intact when the API returns an error.
	 */
	public function test_update_fees_with_api_error_leaves_meta_unchanged() {
		$order        = WC_Helper_Order::create_order();
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$order_helper->update_stripe_fee( $order, 1.50 );
		$order_helper->update_stripe_net( $order, 48.50 );

		$mock_response = [
			'headers'  => [],
			'body'     => wp_json_encode(
				[
					'error' => [
						'type'    => 'invalid_request_error',
						'message' => 'No such balance transaction',
					],
				]
			),
			'response' => [
				'code'    => 404,
				'message' => 'Not Found',
			],
		];

		$filter = function () use ( $mock_response ) {
			return $mock_response;
		};
		add_filter( 'pre_http_request', $filter );

		$this->gateway->update_fees( $order, 'txn_invalid', true );

		remove_filter( 'pre_http_request', $filter );

		$this->assertEquals( 1.50, (float) $order_helper->get_stripe_fee( $order ) );
		$this->assertEquals( 48.50, (float) $order_helper->get_stripe_net( $order ) );
	}

	public function provide_update_fees_scenarios() {
		// API fee/net values are in cents (Stripe smallest denomination).
		// format_balance_fee() converts to dollars (divides by 100 for USD).
		// Existing and expected values are in dollars (already formatted).
		return [
			'add mode - refund adjusts existing fees'       => [
				'existing_fee' => 1.50,
				'existing_net' => 48.50,
				'api_fee'      => -30,
				'api_net'      => -970,
				'replace'      => false,
				'expected_fee' => 1.20,
				'expected_net' => 38.80,
			],
			'replace mode - capture replaces existing fees' => [
				'existing_fee' => 1.50,
				'existing_net' => 48.50,
				'api_fee'      => 75,
				'api_net'      => 2425,
				'replace'      => true,
				'expected_fee' => 0.75,
				'expected_net' => 24.25,
			],
			'replace mode - works with no existing fees'    => [
				'existing_fee' => 0,
				'existing_net' => 0,
				'api_fee'      => 50,
				'api_net'      => 950,
				'replace'      => true,
				'expected_fee' => 0.50,
				'expected_net' => 9.50,
			],
			'add mode - first time fee setting'             => [
				'existing_fee' => 0,
				'existing_net' => 0,
				'api_fee'      => 100,
				'api_net'      => 4900,
				'replace'      => false,
				'expected_fee' => 1.00,
				'expected_net' => 49.00,
			],
		];
	}

	/**
	 * @dataProvider provide_test_display_order_currency_cases
	 *
	 * @param string $order_currency                   The order currency.
	 * @param string $stripe_currency                  The Stripe currency.
	 * @param bool   $expect_stripe_currency_in_output Whether the Stripe currency is expected in the output.
	 */
	public function test_display_order_fee( string $order_currency, string $stripe_currency, bool $expect_stripe_currency_in_output ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( $order_currency );
		$order->save();

		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order_helper->update_stripe_fee( $order, '0.59' );
		$order_helper->update_stripe_currency( $order, $stripe_currency );
		$order->save();

		ob_start();
		$this->gateway->display_order_fee( $order->get_id() );
		$output = ob_get_clean();

		if ( $expect_stripe_currency_in_output ) {
			$this->assertStringContainsString( ' ' . $stripe_currency, $output );
		} else {
			$this->assertStringNotContainsString( $stripe_currency, $output );
		}
	}

	/**
	 * @dataProvider provide_test_display_order_currency_cases
	 *
	 * @param string $order_currency                   The order currency.
	 * @param string $stripe_currency                  The Stripe currency.
	 * @param bool   $expect_stripe_currency_in_output Whether the Stripe currency is expected in the output.
	 */
	public function test_display_order_payout( string $order_currency, string $stripe_currency, bool $expect_stripe_currency_in_output ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( $order_currency );
		$order->save();

		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order_helper->update_stripe_net( $order, '19.41' );
		$order_helper->update_stripe_currency( $order, $stripe_currency );
		$order->save();

		ob_start();
		$this->gateway->display_order_payout( $order->get_id() );
		$output = ob_get_clean();

		if ( $expect_stripe_currency_in_output ) {
			$this->assertStringContainsString( ' ' . $stripe_currency, $output );
		} else {
			$this->assertStringNotContainsString( $stripe_currency, $output );
		}
	}

	/**
	 * Data provider for {@see test_display_order_fee()} and {@see test_display_order_payout()}.
	 *
	 * @return array
	 */
	public function provide_test_display_order_currency_cases() {
		return [
			'same currency'      => [ 'USD', 'USD', false ],
			'different currency' => [ 'USD', 'EUR', true ],
		];
	}

	/**
	 * display_order_fee() returns early and outputs nothing when the order does not exist.
	 */
	public function test_display_order_fee_invalid_order_returns_early() {
		ob_start();
		$this->gateway->display_order_fee( 999999 );
		$output = ob_get_clean();

		$this->assertEmpty( $output );
	}

	/**
	 * display_order_payout() returns early and outputs nothing when the order does not exist.
	 */
	public function test_display_order_payout_invalid_order_returns_early() {
		ob_start();
		$this->gateway->display_order_payout( 999999 );
		$output = ob_get_clean();

		$this->assertEmpty( $output );
	}

	/**
	 * Tests that generate_payment_request includes the shipping phone in the shipping object so it
	 * reaches Stripe for risk decisioning (STRIPE-973).
	 *
	 * @dataProvider provide_test_generate_payment_request_shipping_phone_cases
	 *
	 * @param string $phone        The order shipping phone.
	 * @param bool   $expect_phone Whether the shipping phone is expected in the request.
	 */
	public function test_generate_payment_request_includes_shipping_phone( string $phone, bool $expect_phone ) {
		$order = WC_Helper_Order::create_order();
		$order->set_shipping_first_name( 'Jane' );
		$order->set_shipping_last_name( 'Doe' );
		$order->set_shipping_address_1( '123 Ship St' );
		$order->set_shipping_city( 'Shipville' );
		$order->set_shipping_state( 'CA' );
		$order->set_shipping_postcode( '90210' );
		$order->set_shipping_country( 'US' );
		$order->set_shipping_phone( $phone );
		$order->save();

		$prepared_payment_method = (object) [
			'customer'       => 'cus_123',
			'source'         => null,
			'payment_method' => 'pm_123',
		];

		$post_data = $this->gateway->generate_payment_request( $order, $prepared_payment_method );

		$this->assertArrayHasKey( 'shipping', $post_data, 'Shipping should be included when a shipping postcode is present' );
		if ( $expect_phone ) {
			$this->assertArrayHasKey( 'phone', $post_data['shipping'], 'Shipping object should include the shipping phone' );
			$this->assertEquals( $phone, $post_data['shipping']['phone'], 'Shipping phone should match the order shipping phone' );
		} else {
			$this->assertArrayNotHasKey( 'phone', $post_data['shipping'], 'Shipping object should omit an empty phone' );
		}
	}

	/**
	 * Data provider for test_generate_payment_request_includes_shipping_phone.
	 *
	 * @return array
	 */
	public function provide_test_generate_payment_request_shipping_phone_cases(): array {
		return [
			'phone present' => [ '+1 555-333-4444', true ],
			'phone empty'   => [ '', false ],
		];
	}

	/**
	 * @since x.x.x
	 * @dataProvider provide_invalid_authorization_responses
	 * @param array|null $response Stripe response that cannot authorize an order.
	 */
	public function test_process_response_rejects_invalid_authorizations( ?array $response ): void {
		$order    = WC_Helper_Order::create_order( 0 );
		$response = null === $response ? null : (object) $response;

		try {
			$this->gateway->process_response( $response, $order );
			$this->fail( 'Expected an invalid authorization to be rejected.' );
		} catch ( WC_Stripe_Exception $exception ) {
			$this->assertSame( 'invalid_charge_response', $exception->getMessage() );
			$this->assertSame( 'Payment processing failed. Please retry.', $exception->getLocalizedMessage() );
		}

		$this->assertSame( 'pending', $order->get_status() );
		$this->assertSame( '', $order->get_transaction_id() );
		$this->assertNull( $order->get_date_paid() );
		$this->assertSame( '', $order->get_meta( '_stripe_charge_captured' ) );
		$this->assertFalse( $order->get_data_store()->get_stock_reduced( $order->get_id() ) );
		$this->assertFalse( get_option( 'wc_stripe_transaction_lock_' . ( $response->id ?? '' ) ) );
		$notes = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$this->assertSame( $response->outcome->seller_message ?? 'Payment processing failed. Please retry.', $notes[0]->content );
	}

	/**
	 * @since x.x.x
	 */
	public function test_authorized_charge_can_be_captured_by_staff_status_change(): void {
		$order = WC_Helper_Order::create_order( 0 );
		$order->set_payment_method( 'stripe' );
		$order->update_meta_data( '_stripe_intent_id', 'pi_authorized' );
		$order->save();
		$charge           = $this->build_succeeded_charge( 'ch_authorized' );
		$charge->captured = false;
		$this->gateway->process_response( $charge, $order );
		$this->assertSame( 'on-hold', $order->get_status() );
		$this->assertSame( 'no', $order->get_meta( '_stripe_charge_captured' ) );
		$this->assertNull( $order->get_date_paid() );

		$capture_requests = 0;
		$api_response     = function ( $preempt, $args, $url ) use ( $charge, &$capture_requests ) {
			if ( false === strpos( $url, 'payment_intents/pi_authorized' ) ) {
				return $preempt;
			}
			$is_capture = false !== strpos( $url, '/capture' );
			if ( $is_capture ) {
				++$capture_requests;
				$this->assertSame( 'POST', $args['method'] );
			}
			$response_charge           = clone $charge;
			$response_charge->captured = $is_capture;
			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [],
				'body'     => wp_json_encode(
					[
						'id'      => 'pi_authorized',
						'status'  => $is_capture ? 'succeeded' : 'requires_capture',
						'charges' => [ 'data' => [ $response_charge ] ],
					]
				),
			];
		};
		add_filter( 'pre_http_request', $api_response, 10, 3 );
		try {
			$order->update_status( 'processing' );
		} finally {
			remove_filter( 'pre_http_request', $api_response, 10 );
		}

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 1, $capture_requests );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( 'yes', $order->get_meta( '_stripe_charge_captured' ) );
		$this->assertSame( $charge->id, $order->get_transaction_id() );
		$this->assertNotNull( $order->get_date_paid() );
	}

	public function provide_invalid_authorization_responses(): array {
		return [
			'no charge'                 => [ null ],
			'awaiting authentication'   => [
				[
					'id'            => 'pi_action',
					'status'        => 'requires_action',
					'client_secret' => 'pi_action_secret_test',
				],
			],
			'processing intent'         => [
				[
					'id'     => 'pi_processing',
					'status' => 'processing',
				],
			],
			'succeeded intent'          => [
				[
					'id'     => 'pi_succeeded',
					'status' => 'succeeded',
				],
			],
			'failed uncaptured charge'  => [
				[
					'id'       => 'ch_failed',
					'captured' => false,
					'status'   => 'failed',
					'outcome'  => (object) [ 'seller_message' => 'The bank declined the payment.' ],
				],
			],
			'pending uncaptured charge' => [
				[
					'id'       => 'ch_pending',
					'captured' => false,
					'status'   => 'pending',
				],
			],
			'missing charge status'     => [
				[
					'id'       => 'ch_missing',
					'captured' => false,
				],
			],
			'unknown charge status'     => [
				[
					'id'       => 'ch_unknown',
					'captured' => false,
					'status'   => 'unknown',
				],
			],
			'null captured flag'        => [
				[
					'id'       => 'ch_null',
					'captured' => null,
					'status'   => 'succeeded',
				],
			],
		];
	}

	/**
	 * Builds the minimal succeeded charge `process_response()` needs, keeping the fee lookup and token
	 * update branches out of the path.
	 *
	 * @param string $charge_id The Stripe charge ID.
	 * @return object
	 */
	private function build_succeeded_charge( string $charge_id ) {
		return (object) [
			'id'       => $charge_id,
			'captured' => true,
			'status'   => 'succeeded',
		];
	}

	public function test_process_response_recovers_fraud_flags_after_webhook_arrives_before_payment_ids_are_saved(): void {
		$order                  = WC_Helper_Order::create_order();
		$charge                 = $this->build_succeeded_charge( 'ch_early_fraud_webhook' );
		$charge->payment_intent = 'pi_early_fraud_webhook';
		$charge->outcome        = (object) [ 'risk_level' => 'elevated' ];
		$charge->fraud_details  = (object) [ 'stripe_report' => 'fraudulent' ];

		$this->assertEmpty( $order->get_transaction_id() );
		$this->assertEmpty( WC_Stripe_Order_Helper::get_instance()->get_stripe_intent_id( $order ) );

		$notification = (object) [
			'type' => 'charge.succeeded',
			'data' => (object) [ 'object' => $charge ],
		];
		$handler      = new WC_Stripe_Webhook_Handler();
		$handler->process_webhook( wp_json_encode( $notification ) );

		$this->assertNull( WC_Stripe_Order_Helper::get_instance()->get_raw_order_transaction_fraud_and_risk_flags( wc_get_order( $order->get_id() ) ) );

		$this->gateway->process_response( $charge, $order );

		$updated_order = wc_get_order( $order->get_id() );
		$flags         = WC_Stripe_Order_Helper::get_instance()->get_raw_order_transaction_fraud_and_risk_flags( $updated_order );
		$this->assertSame( $charge->id, $updated_order->get_transaction_id() );
		$this->assertNotNull( $flags );
		$this->assertSame( $charge->id, $flags->get_charge_id() );
		$this->assertSame( 'elevated', $flags->get_risk_level() );
		$this->assertSame( 'fraudulent', $flags->get_stripe_risk_report() );
	}

	public function test_process_response_recovers_retry_fraud_flags_after_webhook_arrives_before_charge_id_is_saved(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( 'failed' );
		$order->set_transaction_id( 'ch_failed_async_attempt' );
		$order->save();
		WC_Stripe_Order_Helper::get_instance()->set_order_transaction_fraud_flags(
			$order,
			(object) [
				'id'      => 'ch_failed_async_attempt',
				'outcome' => (object) [ 'risk_level' => 'normal' ],
			]
		);

		$charge                         = $this->build_succeeded_charge( 'ch_successful_card_retry' );
		$charge->payment_intent         = 'pi_successful_card_retry';
		$charge->payment_method_details = (object) [ 'type' => 'card' ];
		$charge->outcome                = (object) [ 'risk_level' => 'elevated' ];
		$charge->fraud_details          = (object) [ 'stripe_report' => 'fraudulent' ];
		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, $charge->payment_intent );
		$order->save();

		$notification = (object) [
			'type' => 'charge.succeeded',
			'data' => (object) [ 'object' => $charge ],
		];
		$handler      = new WC_Stripe_Webhook_Handler();
		$handler->process_webhook( wp_json_encode( $notification ) );

		$updated_order = wc_get_order( $order->get_id() );
		$flags         = WC_Stripe_Order_Helper::get_instance()->get_raw_order_transaction_fraud_and_risk_flags( $updated_order );
		$this->assertSame( $order->get_id(), WC_Stripe_Helper::get_order_by_intent_id( $charge->payment_intent )->get_id() );
		$this->assertSame( 'ch_failed_async_attempt', $updated_order->get_transaction_id() );
		$this->assertNotNull( $flags );
		$this->assertSame( 'ch_failed_async_attempt', $flags->get_charge_id() );
		$this->assertSame( 'normal', $flags->get_risk_level() );

		$this->gateway->process_response( $charge, $order );

		$updated_order = wc_get_order( $order->get_id() );
		$flags         = WC_Stripe_Order_Helper::get_instance()->get_raw_order_transaction_fraud_and_risk_flags( $updated_order );
		$this->assertSame( $charge->id, $updated_order->get_transaction_id() );
		$this->assertNotNull( $flags );
		$this->assertSame( $charge->id, $flags->get_charge_id() );
		$this->assertSame( 'elevated', $flags->get_risk_level() );
		$this->assertSame( 'fraudulent', $flags->get_stripe_risk_report() );
	}

	/**
	 * A succeeded charge can have its funds reversed without changing its status.
	 *
	 * @since x.x.x
	 * @dataProvider provide_reversed_charges
	 * @param array $charge_properties Refund or dispute state returned by Stripe.
	 */
	public function test_process_response_rejects_reversed_charges( array $charge_properties ): void {
		$product = WC_Helper_Product::create_simple_product();
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();
		$order  = WC_Helper_Order::create_order( 1, $product );
		$charge = (object) array_merge(
			(array) $this->build_succeeded_charge( 'ch_reversed' ),
			[
				'object'          => 'charge',
				'paid'            => true,
				'amount'          => 5000,
				'refunded'        => false,
				'amount_refunded' => 0,
				'disputed'        => false,
			],
			$charge_properties
		);

		$payment_complete = new MockAction();
		$process_charge   = new MockAction();
		$process_response = new MockAction();
		add_action( 'woocommerce_payment_complete', [ $payment_complete, 'action' ] );
		add_action( 'wc_gateway_stripe_process_payment_charge', [ $process_charge, 'action' ] );
		add_action( 'wc_gateway_stripe_process_response', [ $process_response, 'action' ] );

		$exception = null;
		try {
			$this->gateway->process_response( $charge, $order );
		} catch ( WC_Stripe_Exception $e ) {
			$exception = $e;
		} finally {
			remove_action( 'woocommerce_payment_complete', [ $payment_complete, 'action' ] );
			remove_action( 'wc_gateway_stripe_process_payment_charge', [ $process_charge, 'action' ] );
			remove_action( 'wc_gateway_stripe_process_response', [ $process_response, 'action' ] );
		}

		$this->assertInstanceOf( WC_Stripe_Exception::class, $exception );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pending', $order->get_status() );
		$this->assertNull( $order->get_date_paid() );
		$this->assertEmpty( $order->get_transaction_id() );
		$this->assertEmpty( $order->get_meta( '_stripe_charge_captured', true ) );
		$this->assertEmpty( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
		$this->assertSame( 10, wc_get_product( $product->get_id() )->get_stock_quantity() );
		$this->assertSame( 0, $payment_complete->get_call_count() );
		$this->assertSame( 0, $process_charge->get_call_count() );
		$this->assertSame( 0, $process_response->get_call_count() );
	}

	/**
	 * Provider for `test_process_response_rejects_reversed_charges`.
	 *
	 * @since x.x.x
	 * @return array
	 */
	public function provide_reversed_charges(): array {
		return [
			'fully refunded'                    => [
				[
					'refunded'        => true,
					'amount_refunded' => 5000,
				],
			],
			'refund flag without amount'        => [ [ 'refunded' => true ] ],
			'disputed'                          => [ [ 'disputed' => true ] ],
			'refunded and disputed'             => [
				[
					'refunded' => true,
					'disputed' => true,
				],
			],
			'released uncaptured authorization' => [
				[
					'captured' => false,
					'refunded' => true,
				],
			],
		];
	}

	/**
	 * An empty ID cannot identify a shared transaction, so processing must continue without attempting
	 * a transaction lock.
	 *
	 * @dataProvider provide_empty_transaction_ids
	 *
	 * @param string|null $transaction_id The empty transaction ID.
	 * @return void
	 */
	public function test_process_response_skips_transaction_lock_for_empty_transaction_id( $transaction_id ) {
		global $wpdb;

		$order              = WC_Helper_Order::create_order();
		$response           = (object) [
			'id'       => $transaction_id,
			'captured' => true,
			'status'   => 'succeeded',
		];
		$stop_at_processing = static function () {
			throw new RuntimeException( 'Response processing reached.' );
		};

		add_action( 'wc_gateway_stripe_process_payment_charge', $stop_at_processing, 10, 0 );

		try {
			try {
				$this->gateway->process_response( $response, $order );
				$this->fail( 'Expected charge processing to be reached.' );
			} catch ( RuntimeException $exception ) {
				$this->assertSame( 'Response processing reached.', $exception->getMessage() );
			}

			// The lock option name is the prefix plus the transaction ID, so locking on an empty ID would
			// write the bare prefix and block every other transaction that also arrives without an ID.
			$this->assertNull(
				$wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'wc_stripe_transaction_lock_' ) ),
				'No transaction lock should be taken out when the transaction ID is empty.'
			);
		} finally {
			remove_action( 'wc_gateway_stripe_process_payment_charge', $stop_at_processing );
		}
	}

	/**
	 * Locks the fieldset > p.woocommerce-SavedPaymentMethods-saveNew structure the
	 * empty-box hide rule in client/classic/upe/style.scss depends on.
	 *
	 * @param bool $force_checked Whether saving is mandatory (e.g. subscription in cart):
	 *                            the checkbox renders pre-checked and its wrapper hidden
	 *                            so the shopper cannot opt out.
	 * @dataProvider provide_test_save_payment_method_checkbox
	 */
	public function test_save_payment_method_checkbox_renders_hideable_fieldset_wrapper( bool $force_checked ) {
		ob_start();
		$this->gateway->save_payment_method_checkbox( $force_checked );
		$output = ob_get_clean();

		$this->assertMatchesRegularExpression( '/^\s*<fieldset[^>]*>\s*<p class="form-row woocommerce-SavedPaymentMethods-saveNew/', $output );

		if ( $force_checked ) {
			$this->assertStringContainsString( '<fieldset style="display: none;">', $output );
			$this->assertStringContainsString( 'checked', $output );
		} else {
			$this->assertStringNotContainsString( '<fieldset style="display: none;">', $output );
			$this->assertStringNotContainsString( 'checked', $output );
		}
	}

	/**
	 * Provides transaction IDs that cannot be used as lock keys.
	 *
	 * @return array
	 */
	public function provide_empty_transaction_ids(): array {
		return [
			'null'         => [ null ],
			'empty string' => [ '' ],
		];
	}

	/**
	 * Reproduces the reported race: a second worker enters `process_response()` while the first is
	 * inside the window between the ownership lookup and the transaction ID write. The charge may be
	 * linked to only one order, and the loser has to stay payable rather than complete against someone
	 * else's payment.
	 *
	 * @dataProvider provide_order_storage
	 *
	 * @param bool $use_hpos Whether to run against HPOS or legacy post storage.
	 * @return void
	 */
	public function test_process_response_denies_an_order_racing_for_a_locked_charge( bool $use_hpos ) {
		$previous_hpos_setting = get_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		$new_hpos_setting      = $use_hpos ? 'yes' : 'no';

		try {
			// Allow HPOS to be toggled regardless of database state.
			add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );

			if ( $new_hpos_setting !== $previous_hpos_setting ) {
				update_option( 'woocommerce_custom_orders_table_enabled', $new_hpos_setting );
			}

			$second_order = WC_Helper_Order::create_order();
			$charge       = $this->build_succeeded_charge( 'ch_race_' . $new_hpos_setting );
			$lock_name    = 'wc_stripe_transaction_lock_' . $charge->id;

			// The first worker is inside the window: holding the lock, transaction ID not yet written.
			$lock_owner = WC_Stripe_Option_Lock::acquire( $lock_name, 5 * MINUTE_IN_SECONDS );
			$this->assertIsString( $lock_owner );

			$exception = null;
			try {
				$this->gateway->process_response( $charge, $second_order );
			} catch ( WC_Stripe_Exception $e ) {
				$exception = $e;
			}

			$this->assertInstanceOf( WC_Stripe_Exception::class, $exception );

			$second_order = wc_get_order( $second_order->get_id() );
			$this->assertEmpty( $second_order->get_transaction_id() );
			$this->assertFalse( $second_order->is_paid() );
		} finally {
			if ( isset( $lock_owner ) ) {
				WC_Stripe_Option_Lock::release( $lock_name, $lock_owner );
			}
			if ( $new_hpos_setting !== $previous_hpos_setting ) {
				update_option( 'woocommerce_custom_orders_table_enabled', $previous_hpos_setting );
			}
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}
	}

	/**
	 * Runs a test against HPOS and legacy post storage.
	 *
	 * @return array
	 */
	public function provide_order_storage(): array {
		return [
			'HPOS'           => [ true ],
			'legacy storage' => [ false ],
		];
	}

	/**
	 * Runs a test against legacy post storage, HPOS, and HPOS with its data caching on.
	 *
	 * @return array
	 */
	public function provide_order_storage_with_data_caching(): array {
		return [
			'HPOS'                   => [ true, false ],
			'HPOS with data caching' => [ true, true ],
			'legacy storage'         => [ false, false ],
		];
	}

	/**
	 * Recording the same charge again must not repeat the payment or add its fees twice.
	 *
	 * @dataProvider provide_repeated_charge_recordings
	 * @param string $second_charge_id The charge recorded second.
	 * @param int    $expected_notes   Expected "Stripe charge complete" notes.
	 * @param float  $expected_fee     Expected Stripe fee on the order.
	 * @param float  $expected_net     Expected Stripe net on the order.
	 * @return void
	 */
	public function test_process_response_is_idempotent_for_the_owning_order( string $second_charge_id, int $expected_notes, float $expected_fee, float $expected_net ) {
		$order = WC_Helper_Order::create_order();

		// Each recording fetches the charge's balance transaction to add its fee and net.
		$balance_transaction = function ( $preempt, $args, $url ) {
			return false !== strpos( $url, 'balance/history/' )
				? $this->build_response(
					[
						'fee'      => 150,
						'net'      => 4850,
						'currency' => 'usd',
					]
				)
				: $preempt;
		};

		$payment_complete_calls = 0;
		$count_payment_complete = static function () use ( &$payment_complete_calls ) {
			++$payment_complete_calls;
		};

		add_filter( 'pre_http_request', $balance_transaction, 10, 3 );
		add_action( 'woocommerce_payment_complete', $count_payment_complete );

		try {
			$this->gateway->process_response( $this->build_charge_with_fees( 'ch_idempotent' ), $order );
			$this->gateway->process_response( $this->build_charge_with_fees( $second_charge_id ), wc_get_order( $order->get_id() ) );
		} finally {
			remove_filter( 'pre_http_request', $balance_transaction, 10 );
			remove_action( 'woocommerce_payment_complete', $count_payment_complete );
		}

		$order        = wc_get_order( $order->get_id() );
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$notes        = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$charge_notes = array_filter(
			$notes,
			static function ( $note ) {
				return false !== strpos( $note->content, 'Stripe charge complete' );
			}
		);

		$this->assertSame( 'ch_idempotent', $order->get_transaction_id() );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( 1, $payment_complete_calls );
		$this->assertCount( $expected_notes, $charge_notes );
		$this->assertSame( $expected_fee, (float) $order_helper->get_stripe_fee( $order ) );
		$this->assertSame( $expected_net, (float) $order_helper->get_stripe_net( $order ) );
	}

	/**
	 * @return array
	 */
	public function provide_repeated_charge_recordings(): array {
		return [
			'the same charge is recorded once'                     => [ 'ch_idempotent', 1, 1.5, 48.5 ],
			'a different charge on a paid order is still recorded' => [ 'ch_second', 2, 3.0, 97.0 ],
		];
	}

	/**
	 * A charge another request already settled is skipped, even though this request cached the order as Pending.
	 *
	 * The database is written directly so this request's post and order caches keep the Pending copy,
	 * like the deferred webhook job that loads the order before the shopper's return settles it.
	 *
	 * @dataProvider provide_order_storage_with_data_caching
	 * @param bool $use_hpos         Whether to run against HPOS or legacy post storage.
	 * @param bool $use_data_caching Whether WooCommerce's HPOS data caching is on.
	 * @return void
	 */
	public function test_process_response_skips_a_charge_another_request_settled( bool $use_hpos, bool $use_data_caching ) {
		global $wpdb;

		$previous_hpos_setting  = get_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		$previous_data_caching  = get_option( 'woocommerce_hpos_datastore_caching_enabled', 'no' );
		$new_hpos_setting       = $use_hpos ? 'yes' : 'no';
		$payment_complete_calls = 0;
		$count_payment_complete = static function () use ( &$payment_complete_calls ) {
			++$payment_complete_calls;
		};

		try {
			// Allow HPOS to be toggled regardless of database state.
			add_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
			add_action( 'woocommerce_payment_complete', $count_payment_complete );

			if ( $new_hpos_setting !== $previous_hpos_setting ) {
				update_option( 'woocommerce_custom_orders_table_enabled', $new_hpos_setting );
			}
			update_option( 'woocommerce_hpos_datastore_caching_enabled', $use_data_caching ? 'yes' : 'no' );

			$order     = WC_Helper_Order::create_order();
			$order_id  = $order->get_id();
			$charge_id = 'ch_settled_elsewhere';
			$order     = wc_get_order( $order_id );

			if ( $use_hpos ) {
				$wpdb->update(
					$wpdb->prefix . 'wc_orders',
					[
						'status'         => 'wc-processing',
						'transaction_id' => $charge_id,
					],
					[ 'id' => $order_id ]
				);
			} else {
				$wpdb->update( $wpdb->posts, [ 'post_status' => 'wc-processing' ], [ 'ID' => $order_id ] );
				// Clears only the meta cache; the cached post keeps the Pending status.
				update_post_meta( $order_id, '_transaction_id', $charge_id );
			}

			$this->gateway->process_response( $this->build_succeeded_charge( $charge_id ), $order );

			$this->assertSame( 0, $payment_complete_calls );
			$this->assertSame( [], wc_get_order_notes( [ 'order_id' => $order_id ] ) );
		} finally {
			remove_action( 'woocommerce_payment_complete', $count_payment_complete );
			update_option( 'woocommerce_hpos_datastore_caching_enabled', $previous_data_caching );
			if ( $new_hpos_setting !== $previous_hpos_setting ) {
				update_option( 'woocommerce_custom_orders_table_enabled', $previous_hpos_setting );
			}
			remove_filter( 'wc_allow_changing_orders_storage_while_sync_is_pending', '__return_true' );
		}
	}

	/**
	 * An order linked to a charge but not paid yet must still settle when the charge succeeds.
	 *
	 * Authorized, pending and manual-review charges link the order first and settle on a later delivery.
	 *
	 * @dataProvider provide_unsettled_first_recordings
	 * @param array $first_charge Charge properties for the first delivery.
	 * @return void
	 */
	public function test_process_response_settles_a_linked_order_that_is_not_paid_yet( array $first_charge ) {
		$order                  = WC_Helper_Order::create_order();
		$payment_complete_calls = 0;
		$count_payment_complete = static function () use ( &$payment_complete_calls ) {
			++$payment_complete_calls;
		};

		add_action( 'woocommerce_payment_complete', $count_payment_complete );

		try {
			$this->gateway->process_response( (object) array_merge( (array) $this->build_succeeded_charge( 'ch_settles_later' ), $first_charge ), $order );
			$linked_order = wc_get_order( $order->get_id() );
			$this->assertSame( 'ch_settles_later', $linked_order->get_transaction_id() );
			$this->assertFalse( $linked_order->is_paid() );

			$this->gateway->process_response( $this->build_succeeded_charge( 'ch_settles_later' ), wc_get_order( $order->get_id() ) );
		} finally {
			remove_action( 'woocommerce_payment_complete', $count_payment_complete );
		}

		$order = wc_get_order( $order->get_id() );
		$this->assertTrue( $order->is_paid() );
		$this->assertSame( 'ch_settles_later', $order->get_transaction_id() );
		$this->assertSame( 1, $payment_complete_calls );
	}

	/**
	 * @return array
	 */
	public function provide_unsettled_first_recordings(): array {
		return [
			'authorized, not captured' => [ [ 'captured' => false ] ],
			'pending async charge'     => [ [ 'status' => 'pending' ] ],
			'held for manual review'   => [ [ 'outcome' => (object) [ 'type' => 'manual_review' ] ] ],
		];
	}

	/**
	 * Builds a succeeded charge whose balance transaction carries a fee.
	 *
	 * @param string $charge_id The charge ID.
	 * @return object
	 */
	private function build_charge_with_fees( string $charge_id ) {
		$charge                      = $this->build_succeeded_charge( $charge_id );
		$charge->balance_transaction = 'txn_' . $charge_id;
		return $charge;
	}

	/**
	 * A request that fails before persisting the transaction-to-order mapping must not release the lock.
	 * @return void
	 */
	public function test_process_response_pre_persistence_failure_retains_the_lock() {
		$first_order        = WC_Helper_Order::create_order();
		$competing_order    = WC_Helper_Order::create_order();
		$charge             = $this->build_succeeded_charge( 'ch_owner_failure' );
		$lock_name          = 'wc_stripe_transaction_lock_' . $charge->id;
		$processing_failure = static function () {
			throw new RuntimeException( 'Stop before the transaction ID is persisted.' );
		};

		add_action( 'wc_gateway_stripe_process_payment_charge', $processing_failure );

		try {
			try {
				$this->gateway->process_response( $charge, $first_order );
				$this->fail( 'Expected charge processing to fail before persisting the transaction ID.' );
			} catch ( RuntimeException $exception ) {
				$this->assertSame( 'Stop before the transaction ID is persisted.', $exception->getMessage() );
			}

			$this->assertNull( WC_Stripe_Option_Lock::acquire( $lock_name, 5 * MINUTE_IN_SECONDS ), 'A failed request must retain the lock until its lease expires.' );
			try {
				$this->gateway->process_response( $charge, $competing_order );
				$this->fail( 'Expected the competing order to be denied.' );
			} catch ( WC_Stripe_Exception $exception ) {
				$this->assertEmpty( $competing_order->get_transaction_id() );
			}
		} finally {
			remove_action( 'wc_gateway_stripe_process_payment_charge', $processing_failure );
			WC_Stripe_Option_Lock::force_release( $lock_name );
		}
	}

	/**
	 * The lock is released once the charge is linked, so from that point the persisted transaction
	 * ID is what has to keep a second order out.
	 *
	 * @return void
	 */
	public function test_process_response_rejects_a_second_order_once_the_charge_is_linked() {
		$first_order  = WC_Helper_Order::create_order();
		$second_order = WC_Helper_Order::create_order();
		$third_order  = WC_Helper_Order::create_order();
		$charge       = $this->build_succeeded_charge( 'ch_linked' );
		$lock_name    = 'wc_stripe_transaction_lock_' . $charge->id;

		$this->gateway->process_response( $charge, $first_order );

		// Nothing is holding the lock any more, so the rejection below cannot come from the lock.
		$lock_owner = WC_Stripe_Option_Lock::acquire( $lock_name, 5 * MINUTE_IN_SECONDS );
		$this->assertIsString( $lock_owner );
		WC_Stripe_Option_Lock::release( $lock_name, $lock_owner );

		$exception = null;
		try {
			$this->gateway->process_response( $charge, $second_order );
		} catch ( WC_Stripe_Exception $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( WC_Stripe_Exception::class, $exception );

		$second_order = wc_get_order( $second_order->get_id() );
		$this->assertEmpty( $second_order->get_transaction_id() );
		$this->assertFalse( $second_order->is_paid() );

		// The persisted mapping makes releasing the rejected request's lock safe and avoids blocking the
		// order that already owns the transaction until the lock expires.
		$lock_owner = WC_Stripe_Option_Lock::acquire( $lock_name, 5 * MINUTE_IN_SECONDS );
		$this->assertIsString( $lock_owner );
		WC_Stripe_Option_Lock::release( $lock_name, $lock_owner );
	}

	/**
	 * Data provider for test_save_payment_method_checkbox_renders_hideable_fieldset_wrapper.
	 *
	 * @return array
	 */
	public function provide_test_save_payment_method_checkbox(): array {
		return [
			'default'      => [ false ],
			'force saving' => [ true ],
		];
	}

	/**
	 * Captures every Stripe API request body sent while the callable runs.
	 *
	 * @param callable $run The code under test.
	 * @return array[] One entry per request: [ 'url' => string, 'method' => string, 'body' => array ].
	 */
	private function capture_stripe_requests( callable $run, string $payment_method_customer = 'cus_mock' ): array {
		$requests = [];
		$callback = function ( $preempt, $request_args, $url ) use ( &$requests, $payment_method_customer ) {
			$requests[]    = [
				'url'    => $url,
				'method' => $request_args['method'],
				'body'   => $request_args['body'],
			];
			$response_body = 'GET' === $request_args['method']
				? [
					'id'       => 'pm_mock',
					'customer' => $payment_method_customer,
				]
				: [ 'id' => 'pm_mock' ];

			return $this->build_response( $response_body );
		};

		add_filter( 'pre_http_request', $callback, 10, 3 );
		$run();
		remove_filter( 'pre_http_request', $callback );

		return $requests;
	}

	/**
	 * The saved method's name, email, and phone identify the original cardholder and must not be
	 * rewritten from the order; only the address (needed for AVS) is sent.
	 */
	public function test_update_saved_payment_method_address_writes_only_the_billing_address() {
		$order = WC_Helper_Order::create_order();
		$order->set_billing_first_name( 'Someone' );
		$order->set_billing_last_name( 'Else' );
		$order->set_billing_email( 'someone.else@example.org' );
		$order->set_billing_phone( '555-00000' );
		$order->set_billing_address_1( 'WooAddress' );
		$order->set_billing_address_2( 'Unit 4' );
		$order->set_billing_city( 'WooCity' );
		$order->set_billing_state( 'NY' );
		$order->set_billing_postcode( '12345' );
		$order->set_billing_country( 'US' );
		WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $order, 'cus_mock' );
		$order->save();

		$requests = $this->capture_stripe_requests(
			function () use ( $order ) {
				$this->gateway->update_saved_payment_method_address( 'pm_123', $order );
			}
		);

		$this->assertCount( 2, $requests );
		$this->assertStringEndsWith( '/payment_methods/pm_123', $requests[0]['url'] );
		$this->assertSame( 'GET', $requests[0]['method'] );
		$this->assertStringEndsWith( '/payment_methods/pm_123', $requests[1]['url'] );
		$this->assertSame( 'POST', $requests[1]['method'] );
		$this->assertSame(
			[
				'billing_details' => [
					'address' => [
						'city'        => 'WooCity',
						'country'     => 'US',
						'line1'       => 'WooAddress',
						'line2'       => 'Unit 4',
						'postal_code' => '12345',
						'state'       => 'NY',
					],
				],
			],
			$requests[1]['body']
		);
	}

	/**
	 * The deprecated method still updates the address, through the new method.
	 *
	 * @return void
	 */
	public function test_deprecated_update_saved_payment_method_still_updates_the_address(): void {
		$this->setExpectedDeprecated( 'WC_Stripe_Payment_Gateway::update_saved_payment_method' );

		$order = WC_Helper_Order::create_order();
		$order->set_billing_address_1( 'WooAddress' );
		$order->set_billing_country( 'US' );
		WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $order, 'cus_mock' );
		$order->save();

		$requests = $this->capture_stripe_requests(
			function () use ( $order ) {
				$this->gateway->update_saved_payment_method( 'pm_123', $order );
			}
		);

		$this->assertCount( 2, $requests );
		$this->assertSame( 'POST', $requests[1]['method'] );
		$this->assertSame( 'WooAddress', $requests[1]['body']['billing_details']['address']['line1'] );
	}

	/**
	 * A PaymentMethod the caller already retrieved is trusted for the ownership check, so
	 * checkout does not make a second API request.
	 */
	public function test_update_saved_payment_method_address_reuses_the_given_payment_method() {
		$order = WC_Helper_Order::create_order();
		$order->set_billing_address_1( 'WooAddress' );
		$order->set_billing_country( 'US' );
		WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $order, 'cus_mock' );
		$order->save();

		$payment_method = (object) [
			'id'       => 'pm_123',
			'customer' => 'cus_mock',
		];

		$requests = $this->capture_stripe_requests(
			function () use ( $order, $payment_method ) {
				$this->gateway->update_saved_payment_method_address( 'pm_123', $order, $payment_method );
			}
		);

		$this->assertCount( 1, $requests );
		$this->assertStringEndsWith( '/payment_methods/pm_123', $requests[0]['url'] );
		$this->assertSame( 'POST', $requests[0]['method'] );
	}

	/**
	 * A PaymentMethod attached to another Stripe customer must not be changed.
	 */
	public function test_update_saved_payment_method_address_skips_customer_mismatch() {
		$order = WC_Helper_Order::create_order();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $order, 'cus_order' );
		$order->save();

		$requests = $this->capture_stripe_requests(
			function () use ( $order ) {
				$this->gateway->update_saved_payment_method_address( 'pm_123', $order );
			},
			'cus_other'
		);

		$this->assertCount( 1, $requests );
		$this->assertStringEndsWith( '/payment_methods/pm_123', $requests[0]['url'] );
		$this->assertSame( 'GET', $requests[0]['method'] );
	}

	/**
	 * @dataProvider provide_update_saved_payment_method_address_skips
	 */
	public function test_update_saved_payment_method_address_skips_the_stripe_write( string $payment_method_id, bool $clear_address ) {
		$order = WC_Helper_Order::create_order();
		$order->set_billing_address_1( 'WooAddress' );
		$order->set_billing_address_2( 'Unit 4' );
		$order->set_billing_city( 'WooCity' );
		$order->set_billing_state( 'NY' );
		$order->set_billing_postcode( '12345' );
		$order->set_billing_country( 'US' );

		if ( $clear_address ) {
			$order->set_billing_address_1( '' );
			$order->set_billing_address_2( '' );
			$order->set_billing_city( '' );
			$order->set_billing_state( '' );
			$order->set_billing_postcode( '' );
			$order->set_billing_country( '' );
		}

		$order->save();

		$requests = $this->capture_stripe_requests(
			function () use ( $payment_method_id, $order ) {
				$this->gateway->update_saved_payment_method_address( $payment_method_id, $order );
			}
		);

		$this->assertSame( [], $requests );
	}

	/**
	 * Data provider for test_update_saved_payment_method_address_skips_the_stripe_write.
	 *
	 * @return array
	 */
	public function provide_update_saved_payment_method_address_skips(): array {
		return [
			'legacy source id'         => [ 'src_123', false ],
			'order without an address' => [ 'pm_123', true ],
		];
	}
}
