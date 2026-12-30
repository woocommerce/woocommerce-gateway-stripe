<?php

/**
 * Tests for native WooCommerce Checkout Session synchronization.
 */
class WC_Stripe_Checkout_Session_Manager_Test extends WP_UnitTestCase {
	/**
	 * Reset cart and session state used by the manager.
	 */
	public function set_up(): void {
		parent::set_up();
		WC()->session->init();
		WC()->session->set( 'wc_stripe_checkout_session', null );
		WC()->cart->empty_cart();
		$this->set_store_api_sync_requested( false );
	}

	/**
	 * Clean up the active Checkout Session context between tests.
	 */
	public function tear_down(): void {
		$record = WC()->session->get( 'wc_stripe_checkout_session' );
		if ( is_array( $record ) && ! empty( $record['session_id'] ) ) {
			WC_Stripe_Checkout_Session_Context::delete_context( $record['session_id'] );
		}

		WC()->session->set( 'wc_stripe_checkout_session', null );
		WC()->cart->empty_cart();
		$this->set_store_api_sync_requested( false );
		parent::tear_down();
	}

	/**
	 * Get a reflection for the store_api_sync_requested property.
	 *
	 * @return ReflectionProperty
	 */
	private function get_store_api_sync_requested_reflection(): ReflectionProperty {
		$property = new ReflectionProperty( WC_Stripe_Checkout_Session_Lifecycle::class, 'store_api_sync_requested' );
		$property->setAccessible( true );

		return $property;
	}

	/**
	 * Set the store_api_sync_requested property value.
	 *
	 * @param bool $requested The value to set for the flag.
	 * @return void
	 */
	private function set_store_api_sync_requested( bool $requested ): void {
		$this->get_store_api_sync_requested_reflection()->setValue( null, $requested );
	}

	/**
	 * Read the value of the store_api_sync_requested property.
	 *
	 * @return bool
	 */
	private function is_store_api_sync_requested(): bool {
		return (bool) $this->get_store_api_sync_requested_reflection()->getValue();
	}

	/**
	 * Make the store eligible for Adaptive Pricing.
	 *
	 * @return callable Restores the settings, transients, and services this changed.
	 */
	private function enable_adaptive_pricing(): callable {
		$original_settings = WC_Stripe_Helper::get_stripe_settings();
		$original_account  = WC_Stripe::get_instance()->account;

		// Write the full set rather than merging onto whatever is stored: otherwise settings written
		// from a set_up_before_class() elsewhere in the suite are committed outside the per-test
		// transaction and survive into this test.
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'adaptive_pricing'           => 'yes',
				'optimized_checkout_element' => 'yes',
				'pmc_enabled'                => 'yes',
				'capture'                    => 'yes',
				'testmode'                   => 'yes',
				'test_publishable_key'       => 'pk_test_1234567890',
				'test_secret_key'            => 'sk_test_1234567890',
				'test_connection_type'       => 'connect',
				'webhook_data'               => [
					'id'     => 'we_live',
					'secret' => 'whsec_live',
				],
				'test_webhook_data'          => [
					'id'     => 'we_test',
					'secret' => 'whsec_test',
				],
			]
		);

		// should_render_optimized_checkout() requires a connected store and resolved PMC ID.
		WC_Stripe_Payment_Method_Configurations::clear_payment_method_configuration_cache();
		PMC_Test_Helper::cache_mocked_configuration();

		$reflection = new ReflectionProperty( WC_Stripe::class, 'stripe_gateway' );
		$reflection->setAccessible( true );
		$reflection->setValue( WC_Stripe::get_instance(), null );

		$webhook_status_cache_key = WC_Stripe_Webhook_Settings::WEBHOOK_STATUS_CACHE_KEY;
		// is_webhook_enabled() short-circuits on a cached status, so we don't hit the Stripe API here.
		WC_Stripe_Database_Cache::set_with_mode( $webhook_status_cache_key, 'enabled', HOUR_IN_SECONDS, 'live' );
		WC_Stripe_Database_Cache::set_with_mode( $webhook_status_cache_key, 'enabled', HOUR_IN_SECONDS, 'test' );

		$account = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_cached_account_data' ] )
			->getMock();
		$account->method( 'get_cached_account_data' )->willReturn( [ 'country' => 'US' ] );
		WC_Stripe::get_instance()->account = $account;

		// The cart-eligibility loop reads these doubles, which have no default value.
		WC_Subscriptions_Product::set_is_subscription( false );
		WC_Subscriptions_Product::set_subscription_product_ids( [] );
		WC_Pre_Orders_Product::set_is_pre_order_charged_upon_release( false );
		WC_Deposits_Product_Manager::set_deposits_enabled( false );

		return function () use ( $original_settings, $original_account, $reflection, $webhook_status_cache_key ): void {
			WC_Stripe_Payment_Method_Configurations::clear_payment_method_configuration_cache();
			WC_Stripe_Helper::update_main_stripe_settings( $original_settings );
			WC_Stripe_Database_Cache::delete_with_mode( $webhook_status_cache_key, 'live' );
			WC_Stripe_Database_Cache::delete_with_mode( $webhook_status_cache_key, 'test' );
			WC_Stripe::get_instance()->account = $original_account;
			WC_Subscriptions_Product::set_is_subscription( false );
			WC_Subscriptions_Product::set_subscription_product_ids( [] );
			WC_Pre_Orders_Product::set_is_pre_order_charged_upon_release( false );
			WC_Deposits_Product_Manager::set_deposits_enabled( false );
			$reflection->setValue( WC_Stripe::get_instance(), null );
		};
	}

	/**
	 * Extract the JSON payload the classic fragment carries.
	 *
	 * @param string $fragment_html Classic fragment markup.
	 * @return string
	 */
	private function get_fragment_session_data( string $fragment_html ): string {
		preg_match( '/data-checkout-session="([^"]*)"/', $fragment_html, $matches );

		return html_entity_decode( $matches[1] ?? '', ENT_QUOTES );
	}

	/**
	 * Creation stores identifiers in the WooCommerce session and reuses them while totals are unchanged.
	 */
	public function test_synchronize_creates_and_reuses_session_for_unchanged_cart(): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 12.34 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$request_count = 0;
		$session_id    = 'cs_test_native_create';
		$mock_request  = static function ( $return_value, $parsed_args, $url ) use ( &$request_count, $session_id ) {
			if ( 'https://api.stripe.com/v1/checkout/sessions' !== $url ) {
				return $return_value;
			}

			++$request_count;
			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode(
					(object) [
						'id'            => $session_id,
						'client_secret' => 'cs_test_native_secret',
					]
				),
			];
		};
		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		try {
			$manager = new WC_Stripe_Checkout_Session_Manager();
			$created = $manager->synchronize();
			$reused  = $manager->synchronize();
		} finally {
			remove_filter( 'pre_http_request', $mock_request, 10 );
		}

		$this->assertSame( 1, $request_count );
		$this->assertSame( $session_id, $created['session_id'] );
		$this->assertSame( 'cs_test_native_secret', $created['client_secret'] );
		$this->assertIsString( $created['revision'] );
		$this->assertNotSame( '', $created['revision'] );
		$this->assertSame( $created, $reused );

		$context = WC_Stripe_Checkout_Session_Context::get_context( $session_id );
		$this->assertIsArray( $context );
		$this->assertSame(
			WC_Stripe_Helper::get_stripe_amount( (float) WC()->cart->get_total( 'edit' ), get_woocommerce_currency() ),
			$context['amount']
		);
	}

	/**
	 * A retained record must not reuse an earlier order's session or a session whose context
	 * is gone, even when a new cart has exactly the same total.
	 *
	 * @since x.x.x
	 * @dataProvider provide_stale_session_contexts
	 * @param bool $linked_to_order Whether the original context is linked to an order instead of missing.
	 */
	public function test_synchronize_replaces_stale_context_once_after_cart_is_refilled( bool $linked_to_order ): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 10 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$requested_urls = [];
		$mock_request   = $this->mock_finished_session_stripe( [], null, $requested_urls );
		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		try {
			$manager = new WC_Stripe_Checkout_Session_Manager();
			$initial = $manager->synchronize();

			if ( $linked_to_order ) {
				WC_Stripe_Checkout_Session_Context::mark_linked_to_order( $initial['session_id'], wc_create_order() );
			} else {
				WC_Stripe_Checkout_Session_Context::delete_context( $initial['session_id'] );
			}
			$original_context = WC_Stripe_Checkout_Session_Context::get_context( $initial['session_id'] );

			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $product->get_id(), 1 );
			WC()->cart->calculate_totals();

			$replacement = $manager->synchronize();
			$reused      = $manager->synchronize();

			$this->assertNotSame( $initial['session_id'], $replacement['session_id'] );
			$this->assertNotSame( $initial['client_secret'], $replacement['client_secret'] );
			$this->assertSame( 'success', $replacement['status'] );
			$this->assertSame( $replacement, $reused );
			$this->assertSame( $replacement, $manager->get_current_data() );
			$this->assertSame(
				[
					'POST https://api.stripe.com/v1/checkout/sessions',
					'POST https://api.stripe.com/v1/checkout/sessions',
				],
				$requested_urls
			);
			$this->assertSame( $original_context, WC_Stripe_Checkout_Session_Context::get_context( $initial['session_id'] ) );
			$this->assertSame( 0, WC_Stripe_Checkout_Session_Context::get_context( $replacement['session_id'] )['order_id'] );
		} finally {
			remove_filter( 'pre_http_request', $mock_request, 10 );
			WC_Stripe_Checkout_Session_Context::delete_context( 'cs_test_finished_1' );
			WC_Stripe_Checkout_Session_Context::delete_context( 'cs_test_finished_2' );
		}
	}

	public function provide_stale_session_contexts(): array {
		return [
			'missing context'         => [ false ],
			'context linked to order' => [ true ],
		];
	}

	/**
	 * Stripe expires a session 24 hours after creation while the record can outlive it, so an
	 * unchanged cart must get a new session once Stripe's expiry has passed, and keep reusing one
	 * that is still live. A record stored before expires_at was tracked is never assumed expired,
	 * however old its context is.
	 *
	 * @dataProvider provide_synchronize_expiry_data
	 *
	 * @param int|null $expires_at_offset     Seconds from now that the first session expires at, or null when Stripe's response omits it.
	 * @param int      $expected_create_count Number of sessions created across both synchronizations.
	 * @param int      $context_age           Seconds to backdate the first session's context creation by.
	 */
	public function test_synchronize_recreates_session_only_once_it_has_expired( ?int $expires_at_offset, int $expected_create_count, int $context_age = 0 ): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 10 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$create_count = 0;
		$mock_request = static function ( $return_value, $parsed_args, $url ) use ( &$create_count, $expires_at_offset ) {
			if ( ! str_starts_with( $url, 'https://api.stripe.com/v1/checkout/sessions' ) ) {
				return $return_value;
			}

			if ( 'https://api.stripe.com/v1/checkout/sessions' !== $url ) {
				// Only creates are expected; anything else (e.g. an update) fails the assertions below.
				return new WP_Error( 'unexpected_request', "Unexpected Stripe request: $url" );
			}

			++$create_count;
			$body = [
				'id'            => "cs_test_expiry_{$create_count}",
				'client_secret' => "cs_test_expiry_secret_{$create_count}",
			];
			if ( null !== $expires_at_offset ) {
				$body['expires_at'] = 1 === $create_count ? time() + $expires_at_offset : time() + DAY_IN_SECONDS;
			}

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode( (object) $body ),
			];
		};
		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		try {
			$manager = new WC_Stripe_Checkout_Session_Manager();
			$manager->synchronize();

			if ( $context_age > 0 ) {
				$context               = WC_Stripe_Checkout_Session_Context::get_context( 'cs_test_expiry_1' );
				$context['created_at'] = time() - $context_age;
				WC_Stripe_Checkout_Session_Context::set_context( 'cs_test_expiry_1', $context );
			}

			$second = $manager->synchronize();
		} finally {
			remove_filter( 'pre_http_request', $mock_request, 10 );
			WC_Stripe_Checkout_Session_Context::delete_context( 'cs_test_expiry_1' );
			WC_Stripe_Checkout_Session_Context::delete_context( 'cs_test_expiry_2' );
		}

		$this->assertSame( $expected_create_count, $create_count );
		$this->assertSame( "cs_test_expiry_{$expected_create_count}", $second['session_id'] );
		$this->assertSame( 'success', $second['status'] );
	}

	/**
	 * Data provider for test_synchronize_recreates_session_only_once_it_has_expired().
	 *
	 * @return array
	 */
	public function provide_synchronize_expiry_data(): array {
		return [
			'expired session is recreated'        => [ -1, 2 ],
			'live session is reused'              => [ HOUR_IN_SECONDS, 1 ],
			'record without expires_at is reused' => [ null, 1, DAY_IN_SECONDS + 1 ],
		];
	}

	/**
	 * Mock Stripe Checkout Sessions: creates hand out sequential IDs, updates fail with the given
	 * error, and a lookup answers with the given status.
	 *
	 * @param array       $update_error   Stripe error body returned for an update.
	 * @param string|null $lookup         Status a lookup reports, 'missing' for a 404, or null for a failed request.
	 * @param array       $requested_urls Receives every Checkout Session request as "METHOD url", in order.
	 * @return callable The pre_http_request filter callback.
	 */
	private function mock_finished_session_stripe( array $update_error, ?string $lookup, array &$requested_urls ): callable {
		$create_count = 0;

		return static function ( $return_value, $parsed_args, $url ) use ( $update_error, $lookup, &$requested_urls, &$create_count ) {
			if ( ! str_starts_with( $url, 'https://api.stripe.com/v1/checkout/sessions' ) ) {
				return $return_value;
			}

			$method           = strtoupper( (string) ( $parsed_args['method'] ?? 'GET' ) );
			$requested_urls[] = "$method $url";

			if ( 'GET' === $method ) {
				if ( null === $lookup ) {
					return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
				}

				$is_missing = 'missing' === $lookup;
				$body       = $is_missing
					? [
						'error' => [
							'type'    => 'invalid_request_error',
							'code'    => 'resource_missing',
							'message' => 'No such checkout.session',
						],
					]
					: [
						'id'     => 'cs_test_finished_1',
						'status' => $lookup,
					];

				return [
					'response' => [ 'code' => $is_missing ? 404 : 200 ],
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => wp_json_encode( $body ),
				];
			}

			if ( 'https://api.stripe.com/v1/checkout/sessions' !== $url ) {
				return [
					'response' => [ 'code' => 400 ],
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => wp_json_encode( [ 'error' => $update_error ] ),
				];
			}

			++$create_count;

			return [
				'response' => [ 'code' => 200 ],
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode(
					[
						'id'            => "cs_test_finished_{$create_count}",
						'client_secret' => "cs_test_finished_secret_{$create_count}",
						'expires_at'    => time() + DAY_IN_SECONDS,
					]
				),
			];
		};
	}

	/**
	 * Stripe rejects updates to a finished session with the same generic error as a bad parameter,
	 * so a rejected update recreates the session only when a lookup says it is finished; any other
	 * answer keeps the session and surfaces the error as before.
	 *
	 * @dataProvider provide_rejected_update_data
	 *
	 * @param string      $error_type      Stripe error type of the rejected update.
	 * @param string|null $lookup          What a lookup of the session answers.
	 * @param bool        $expect_lookup   Whether the session should be looked up.
	 * @param bool        $expect_recreate Whether a new session should be created.
	 */
	public function test_rejected_update_recreates_session_only_when_stripe_reports_it_finished( string $error_type, ?string $lookup, bool $expect_lookup, bool $expect_recreate ): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 10 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$requested_urls = [];
		$mock_request   = $this->mock_finished_session_stripe(
			[
				'type'    => $error_type,
				'message' => 'This Checkout Session is no longer active and cannot be updated.',
			],
			$lookup,
			$requested_urls
		);
		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		$result    = null;
		$exception = null;
		try {
			$manager = new WC_Stripe_Checkout_Session_Manager();
			$manager->synchronize();

			try {
				$result = $manager->update_session( 'cs_test_finished_1' );
			} catch ( WC_Stripe_Exception $e ) {
				$exception = $e;
			}
		} finally {
			remove_filter( 'pre_http_request', $mock_request, 10 );
			WC_Stripe_Checkout_Session_Context::delete_context( 'cs_test_finished_1' );
			WC_Stripe_Checkout_Session_Context::delete_context( 'cs_test_finished_2' );
		}

		$expected_urls = [
			'POST https://api.stripe.com/v1/checkout/sessions',
			'POST https://api.stripe.com/v1/checkout/sessions/cs_test_finished_1',
		];
		if ( $expect_lookup ) {
			$expected_urls[] = 'GET https://api.stripe.com/v1/checkout/sessions/cs_test_finished_1';
		}
		if ( $expect_recreate ) {
			$expected_urls[] = 'POST https://api.stripe.com/v1/checkout/sessions';
		}
		$this->assertSame( $expected_urls, $requested_urls );

		if ( $expect_recreate ) {
			$this->assertNull( $exception );
			$this->assertSame( 'cs_test_finished_2', $result['session_id'] );
			$this->assertSame( 'success', $result['status'] );
		} else {
			$this->assertInstanceOf( WC_Stripe_Exception::class, $exception );
			$this->assertSame( 'cs_test_finished_1', WC()->session->get( 'wc_stripe_checkout_session' )['session_id'] );
		}
	}

	/**
	 * Data provider for test_rejected_update_recreates_session_only_when_stripe_reports_it_finished().
	 *
	 * @return array
	 */
	public function provide_rejected_update_data(): array {
		return [
			'expired session is recreated'       => [ 'invalid_request_error', 'expired', true, true ],
			'completed session is recreated'     => [ 'invalid_request_error', 'complete', true, true ],
			'missing session is recreated'       => [ 'invalid_request_error', 'missing', true, true ],
			'open session keeps the error'       => [ 'invalid_request_error', 'open', true, false ],
			'failed lookup keeps the error'      => [ 'invalid_request_error', null, true, false ],
			'non-request error skips the lookup' => [ 'api_error', 'expired', false, false ],
		];
	}

	/**
	 * We must create checkout sessions using the merchant's Payment Method Configuration ID.
	 *
	 * @param string|null $configuration_id The cached PMC ID, or null when PMC is disabled or unavailable.
	 *
	 * @dataProvider provide_create_session_payment_method_configuration_data
	 */
	public function test_create_session_with_payment_method_configuration( ?string $configuration_id ): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 12.34 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		WC_Stripe_Payment_Method_Configurations::clear_payment_method_configuration_cache();
		if ( null === $configuration_id ) {
			PMC_Test_Helper::disable_pmc();
		} else {
			PMC_Test_Helper::enable_pmc( true );
			PMC_Test_Helper::cache_mocked_configuration( $configuration_id );
		}

		$captured_create = null;
		$capture_body    = static function ( $request, $api ) use ( &$captured_create ) {
			if ( 'checkout/sessions' === $api ) {
				$captured_create = $request;
			}
			return $request;
		};
		$mock_response   = static function ( $return_value, $parsed_args, $url ) {
			if ( 'https://api.stripe.com/v1/checkout/sessions' !== $url ) {
				return $return_value;
			}

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode(
					(object) [
						'id'            => 'cs_test_pmc',
						'client_secret' => 'cs_test_pmc_secret',
					]
				),
			];
		};
		add_filter( 'wc_stripe_request_body', $capture_body, 10, 2 );
		add_filter( 'pre_http_request', $mock_response, 10, 3 );

		try {
			( new WC_Stripe_Checkout_Session_Manager() )->create_session();
		} finally {
			remove_filter( 'wc_stripe_request_body', $capture_body, 10 );
			remove_filter( 'pre_http_request', $mock_response, 10 );
			WC_Stripe_Payment_Method_Configurations::clear_payment_method_configuration_cache();
			$product->delete( true );
			WC()->cart->empty_cart();
		}

		$this->assertIsArray( $captured_create );
		if ( null === $configuration_id ) {
			$this->assertArrayNotHasKey( 'payment_method_configuration', $captured_create );
		} else {
			$this->assertArrayHasKey( 'payment_method_configuration', $captured_create );
			$this->assertSame( $configuration_id, $captured_create['payment_method_configuration'] );
		}
	}

	/**
	 * Data provider for {@see test_create_session_with_payment_method_configuration()}.
	 *
	 * @return array
	 */
	public function provide_create_session_payment_method_configuration_data(): array {
		return [
			'configuration available'   => [ 'pmc_test_123' ],
			'configuration unavailable' => [ null ],
		];
	}

	/**
	 * Test that we correctly supply the logged-in user state to the `wc_stripe_checkout_session_payment_intent_data`
	 * filter, and correctly include saved payment method options for logged-in shoppers.
	 *
	 * @dataProvider provide_payment_intent_data_filter_context_data
	 *
	 * @param bool $logged_in Whether the shopper is logged in when the session is created.
	 */
	public function test_create_session_passes_login_context_to_payment_intent_data_filter( bool $logged_in ): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 12.34 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$original_customer = WC()->customer;
		if ( $logged_in ) {
			$user_id = self::factory()->user->create();
			wp_set_current_user( $user_id );
			WC()->customer = new WC_Customer( $user_id );
		}

		$captured_context = null;
		$captured_request = null;
		$save_for_guests  = static function ( $payment_intent_data, $context ) use ( &$captured_context ) {
			$captured_context = $context;
			if ( ! $context['is_shopper_logged_in'] ) {
				$payment_intent_data['setup_future_usage'] = 'off_session';
			}
			return $payment_intent_data;
		};
		$capture_body     = static function ( $request, $api ) use ( &$captured_request ) {
			if ( 'checkout/sessions' === $api ) {
				$captured_request = $request;
			}
			return $request;
		};
		$mock_response    = static function ( $return_value, $parsed_args, $url ) {
			if ( false !== strpos( $url, '/v1/customers' ) ) {
				$body = [ 'id' => 'cus_test_filter_context' ];
			} elseif ( 'https://api.stripe.com/v1/checkout/sessions' === $url ) {
				$body = [
					'id'            => 'cs_test_filter_context',
					'client_secret' => 'cs_test_filter_context_secret',
				];
			} else {
				return $return_value;
			}

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode( (object) $body ),
			];
		};
		add_filter( 'wc_stripe_checkout_session_payment_intent_data', $save_for_guests, 10, 2 );
		add_filter( 'wc_stripe_request_body', $capture_body, 10, 2 );
		add_filter( 'pre_http_request', $mock_response, 10, 3 );

		try {
			( new WC_Stripe_Checkout_Session_Manager() )->create_session();
		} finally {
			remove_filter( 'wc_stripe_checkout_session_payment_intent_data', $save_for_guests, 10 );
			remove_filter( 'wc_stripe_request_body', $capture_body, 10 );
			remove_filter( 'pre_http_request', $mock_response, 10 );
			wp_set_current_user( 0 );
			WC()->customer = $original_customer;
			$product->delete( true );
			WC()->cart->empty_cart();
		}

		$this->assertSame( [ 'is_shopper_logged_in' => $logged_in ], $captured_context );
		$this->assertIsArray( $captured_request );
		$this->assertSame( $logged_in, isset( $captured_request['saved_payment_method_options'] ) );
		$this->assertSame( $logged_in ? null : 'off_session', $captured_request['payment_intent_data']['setup_future_usage'] ?? null );
	}

	/**
	 * Data provider for {@see test_create_session_passes_login_context_to_payment_intent_data_filter()}.
	 *
	 * @return array
	 */
	public function provide_payment_intent_data_filter_context_data(): array {
		return [
			'guest'     => [ false ],
			'logged in' => [ true ],
		];
	}

	/**
	 * Test that build_payment_intent_data() handles bad outputs from the filters that it supports.
	 *
	 * @dataProvider provide_build_payment_intent_data
	 *
	 * @param callable|null $metadata_filter    Callback for wc_stripe_payment_metadata, or null to leave it unfiltered.
	 * @param callable|null $intent_data_filter Callback for wc_stripe_checkout_session_payment_intent_data, or null to leave it unfiltered.
	 * @param array         $expected           Expected payment_intent_data, without the required metadata keys, which are always added.
	 */
	public function test_build_payment_intent_data( ?callable $metadata_filter, ?callable $intent_data_filter, array $expected ): void {
		if ( null !== $metadata_filter ) {
			add_filter( 'wc_stripe_payment_metadata', $metadata_filter );
		}
		if ( null !== $intent_data_filter ) {
			add_filter( 'wc_stripe_checkout_session_payment_intent_data', $intent_data_filter );
		}

		try {
			$payment_intent_data = ( new WC_Stripe_Checkout_Session_Manager() )->build_payment_intent_data();
		} finally {
			if ( null !== $metadata_filter ) {
				remove_filter( 'wc_stripe_payment_metadata', $metadata_filter );
			}
			if ( null !== $intent_data_filter ) {
				remove_filter( 'wc_stripe_checkout_session_payment_intent_data', $intent_data_filter );
			}
		}

		$expected['metadata'] = array_merge(
			$expected['metadata'],
			[
				'site_url'      => esc_url_raw( get_site_url() ),
				'checkout_type' => WC_Stripe_Checkout_Session_Manager::ADAPTIVE_PRICING_CHECKOUT_TYPE,
			]
		);

		$this->assertEquals( $expected, $payment_intent_data );
	}

	/**
	 * Data provider for {@see test_build_payment_intent_data()}.
	 *
	 * @return array
	 */
	public function provide_build_payment_intent_data(): array {
		$default = [ 'metadata' => [ 'payment_type' => 'single' ] ];

		return [
			'no filters'                                        => [ null, null, $default ],
			'metadata filter adds a field'                      => [
				static function ( $metadata ) {
					return array_merge( $metadata, [ 'source' => 'test' ] );
				},
				null,
				[
					'metadata' => [
						'payment_type' => 'single',
						'source'       => 'test',
					],
				],
			],
			'metadata filter returns a non-array'               => [
				static function () {
					return 'invalid';
				},
				null,
				$default,
			],
			'metadata filter drops required fields'             => [
				static function () {
					return [ 'source' => 'test' ];
				},
				null,
				[ 'metadata' => [ 'source' => 'test' ] ],
			],
			'intent data filter adds a field'                   => [
				null,
				static function ( $payment_intent_data ) {
					$payment_intent_data['statement_descriptor_suffix'] = 'TEST';
					return $payment_intent_data;
				},
				[
					'metadata'                    => [ 'payment_type' => 'single' ],
					'statement_descriptor_suffix' => 'TEST',
				],
			],
			'intent data filter returns a non-array'            => [
				null,
				static function () {
					return null;
				},
				$default,
			],
			'intent data filter drops metadata'                 => [
				null,
				static function () {
					return [ 'description' => 'Test order' ];
				},
				[
					'description' => 'Test order',
					'metadata'    => [ 'payment_type' => 'single' ],
				],
			],
			'intent data filter returns non-array metadata'     => [
				null,
				static function ( $payment_intent_data ) {
					$payment_intent_data['metadata'] = 'invalid';
					return $payment_intent_data;
				},
				$default,
			],
			'intent data filter overwrites required metadata'   => [
				null,
				static function () {
					return [
						'metadata' => [
							'site_url'      => 'https://example.org',
							'checkout_type' => 'other',
							'source'        => 'test',
						],
					];
				},
				[ 'metadata' => [ 'source' => 'test' ] ],
			],
			'intent data filter sees already-filtered metadata' => [
				static function ( $metadata ) {
					return array_merge( $metadata, [ 'source' => 'metadata_filter' ] );
				},
				static function ( $payment_intent_data ) {
					$payment_intent_data['metadata']['seen_source'] = $payment_intent_data['metadata']['source'] ?? '';
					return $payment_intent_data;
				},
				[
					'metadata' => [
						'payment_type' => 'single',
						'source'       => 'metadata_filter',
						'seen_source'  => 'metadata_filter',
					],
				],
			],
		];
	}

	/**
	 * A later native cart total updates the server-owned session and increments its embedded revision.
	 */
	public function test_synchronize_updates_existing_session_after_cart_total_changes(): void {
		$product       = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 10 ] );
		$cart_item_key = WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$session_id       = 'cs_test_native_update';
		$requested_urls   = [];
		$captured_updates = [];
		$capture_body     = static function ( $request, $api ) use ( &$captured_updates, $session_id ) {
			if ( "checkout/sessions/$session_id" === $api ) {
				$captured_updates[] = $request;
			}
			return $request;
		};
		$mock_request     = static function ( $return_value, $parsed_args, $url ) use ( &$requested_urls, $session_id ) {
			if ( ! str_starts_with( $url, 'https://api.stripe.com/v1/checkout/sessions' ) ) {
				return $return_value;
			}

			$requested_urls[] = $url;
			$body             = [ 'id' => $session_id ];
			if ( 'https://api.stripe.com/v1/checkout/sessions' === $url ) {
				$body['client_secret'] = 'cs_test_native_secret';
			}

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode( (object) $body ),
			];
		};
		add_filter( 'wc_stripe_request_body', $capture_body, 10, 2 );
		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		try {
			$manager = new WC_Stripe_Checkout_Session_Manager();
			$created = $manager->synchronize();

			WC()->cart->set_quantity( $cart_item_key, 2 );
			WC()->cart->calculate_totals();
			$updated = $manager->synchronize();
		} finally {
			remove_filter( 'wc_stripe_request_body', $capture_body, 10 );
			remove_filter( 'pre_http_request', $mock_request, 10 );
		}

		$this->assertCount( 2, $requested_urls );
		$this->assertStringEndsWith( "/v1/checkout/sessions/$session_id", $requested_urls[1] );
		$this->assertNotSame( '', $updated['revision'] );
		$this->assertNotSame( $created['revision'], $updated['revision'], 'An update must issue a new revision token.' );
		$this->assertSame( $session_id, $updated['session_id'] );
		$this->assertCount( 1, $captured_updates );

		$expected_amount = WC_Stripe_Helper::get_stripe_amount( (float) WC()->cart->get_total( 'edit' ), get_woocommerce_currency() );
		$this->assertSame( $expected_amount, $captured_updates[0]['line_items'][0]['price_data']['unit_amount'] );
		$this->assertSame( 1, $captured_updates[0]['line_items'][0]['quantity'] );
	}

	/**
	 * A context that no longer matches the cart must be repaired, whatever left it behind. It is the
	 * value validate_for_order() enforces, so a stale one fails the order with an amount mismatch.
	 */
	public function test_synchronize_repairs_a_context_that_drifted_from_the_cart(): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 23.04 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$session_id     = 'cs_test_drifted_context';
		$requested_urls = [];
		$mock_request   = static function ( $return_value, $parsed_args, $url ) use ( &$requested_urls, $session_id ) {
			if ( ! str_starts_with( $url, 'https://api.stripe.com/v1/checkout/sessions' ) ) {
				return $return_value;
			}

			$requested_urls[] = $url;
			$body             = [ 'id' => $session_id ];
			if ( 'https://api.stripe.com/v1/checkout/sessions' === $url ) {
				$body['client_secret'] = 'cs_test_drifted_secret';
			}

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode( (object) $body ),
			];
		};
		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		try {
			$manager = new WC_Stripe_Checkout_Session_Manager();
			$manager->synchronize();

			// Reproduce the drift seen in production: the context holds an amount the cart no
			// longer has, while the cart itself is unchanged and the session looks healthy.
			$context           = WC_Stripe_Checkout_Session_Context::get_context( $session_id );
			$context['amount'] = 5020;
			WC_Stripe_Checkout_Session_Context::set_context( $session_id, $context );

			$manager->synchronize();
		} finally {
			remove_filter( 'pre_http_request', $mock_request, 10 );
		}

		$this->assertCount( 2, $requested_urls, 'A drifted context must trigger a Stripe update.' );
		$this->assertStringEndsWith( "/v1/checkout/sessions/$session_id", $requested_urls[1] );

		$expected_amount = WC_Stripe_Helper::get_stripe_amount( (float) WC()->cart->get_total( 'edit' ), get_woocommerce_currency() );
		$repaired        = WC_Stripe_Checkout_Session_Context::get_context( $session_id );
		$this->assertSame( $expected_amount, $repaired['amount'] );
	}

	/**
	 * Run synchronize() across a login-state transition with the Stripe API mocked.
	 *
	 * Synchronizes once in the starting state, flips the login state (using a
	 * freshly created user), then synchronizes twice more to cover both the
	 * recreation and the subsequent reuse of the new session.
	 *
	 * @param bool          $start_logged_in Whether the first synchronization happens while logged in.
	 * @param string        $prefix          Fixture prefix for the mocked Stripe identifiers.
	 * @param callable|null $seed            Optional callback to seed a pre-existing record once the cart totals are known.
	 * @return array The three synchronize() results, the captured create requests, and the create count.
	 */
	private function run_synchronize_login_transition( bool $start_logged_in, string $prefix, ?callable $seed = null ): array {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 42 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		if ( null !== $seed ) {
			$seed();
		}

		$user_id           = self::factory()->user->create();
		$create_count      = 0;
		$captured_creates  = [];
		$original_customer = WC()->customer;
		$capture_body      = static function ( $request, $api ) use ( &$captured_creates ) {
			if ( 'checkout/sessions' === $api ) {
				$captured_creates[] = $request;
			}
			return $request;
		};
		$mock_request      = static function ( $return_value, $parsed_args, $url ) use ( &$create_count, $prefix ) {
			if ( false !== strpos( $url, '/v1/customers' ) ) {
				return [
					'response' => 200,
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => wp_json_encode( (object) [ 'id' => "cus_{$prefix}" ] ),
				];
			}

			if ( 'https://api.stripe.com/v1/checkout/sessions' !== $url ) {
				return $return_value;
			}

			++$create_count;
			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode(
					(object) [
						'id'            => "cs_test_{$prefix}_{$create_count}",
						'client_secret' => "cs_test_{$prefix}_secret_{$create_count}",
					]
				),
			];
		};

		$log_in  = static function () use ( $user_id ) {
			wp_set_current_user( $user_id );
			WC()->customer = new WC_Customer( $user_id );
		};
		$log_out = static function () use ( $original_customer ) {
			wp_set_current_user( 0 );
			WC()->customer = $original_customer;
		};

		add_filter( 'wc_stripe_request_body', $capture_body, 10, 2 );
		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		try {
			if ( $start_logged_in ) {
				$log_in();
			} else {
				$log_out();
			}

			$manager = new WC_Stripe_Checkout_Session_Manager();
			$before  = $manager->synchronize();

			if ( $start_logged_in ) {
				$log_out();
			} else {
				$log_in();
			}

			$after        = $manager->synchronize();
			$still_reused = $manager->synchronize();
		} finally {
			remove_filter( 'wc_stripe_request_body', $capture_body, 10 );
			remove_filter( 'pre_http_request', $mock_request, 10 );
			wp_set_current_user( 0 );
			WC()->customer = $original_customer;
			WC_Stripe_Checkout_Session_Context::delete_context( "cs_test_{$prefix}_1" );
			WC_Stripe_Checkout_Session_Context::delete_context( "cs_test_{$prefix}_2" );
		}

		return [ $before, $after, $still_reused, $captured_creates, $create_count ];
	}

	/**
	 * A guest-created session cannot accept savePaymentMethod, so a login must recreate it
	 * rather than reuse the migrated guest one.
	 */
	public function test_synchronize_recreates_session_when_guest_logs_in(): void {
		[ $as_guest, $after_login, $still_reused, $captured_creates, $create_count ] =
			$this->run_synchronize_login_transition( false, 'login_transition' );

		$this->assertSame( 2, $create_count, 'The login must trigger exactly one session recreation.' );
		$this->assertCount( 2, $captured_creates );

		$this->assertArrayNotHasKey( 'saved_payment_method_options', $captured_creates[0] );
		$this->assertArrayNotHasKey( 'customer', $captured_creates[0] );
		$this->assertSame( 'always', $captured_creates[0]['customer_creation'], 'A guest session must ask Stripe to create a Customer at confirmation.' );
		$this->assertFalse( $as_guest['save_payment_method_enabled'] );

		$this->assertSame( [ 'payment_method_save' => 'enabled' ], $captured_creates[1]['saved_payment_method_options'] );
		$this->assertSame( 'cus_login_transition', $captured_creates[1]['customer'] );
		$this->assertArrayNotHasKey( 'customer_creation', $captured_creates[1], 'An attached customer must not also request customer creation.' );
		$this->assertSame( 'cs_test_login_transition_2', $after_login['session_id'] );
		$this->assertTrue( $after_login['save_payment_method_enabled'] );

		$this->assertSame( $after_login, $still_reused, 'An unchanged login state must keep reusing the recreated session.' );
	}

	/**
	 * The inverse transition: logging out must also recreate the session.
	 */
	public function test_synchronize_recreates_session_when_user_logs_out(): void {
		[ $while_logged_in, $after_logout, $still_reused, $captured_creates, $create_count ] =
			$this->run_synchronize_login_transition( true, 'logout_transition' );

		$this->assertSame( 2, $create_count, 'The logout must trigger exactly one session recreation.' );
		$this->assertCount( 2, $captured_creates );
		$this->assertTrue( $while_logged_in['save_payment_method_enabled'] );
		$this->assertArrayNotHasKey( 'customer_creation', $captured_creates[0] );
		$this->assertArrayNotHasKey( 'saved_payment_method_options', $captured_creates[1] );
		$this->assertArrayNotHasKey( 'customer', $captured_creates[1] );
		$this->assertSame( 'always', $captured_creates[1]['customer_creation'] );
		$this->assertSame( 'cs_test_logout_transition_2', $after_logout['session_id'] );
		$this->assertFalse( $after_logout['save_payment_method_enabled'] );

		$this->assertSame( $after_logout, $still_reused, 'An unchanged logged-out state must keep reusing the recreated session.' );
	}

	/**
	 * A record written before the save flag existed omits the key entirely. A guest must
	 * keep reusing it, and a login must recreate it rather than reuse it in a state that
	 * cannot save a payment method.
	 */
	public function test_synchronize_self_heals_legacy_record_without_save_flag(): void {
		$seed = static function (): void {
			WC()->session->set(
				'wc_stripe_checkout_session',
				[
					'session_id'    => 'cs_test_legacy_record',
					'client_secret' => 'cs_test_legacy_secret',
					'revision'      => 'legacy-revision',
					'status'        => 'success',
					'message'       => '',
				]
			);

			$currency = get_woocommerce_currency();
			WC_Stripe_Checkout_Session_Context::set_context(
				'cs_test_legacy_record',
				[
					'amount'   => WC_Stripe_Helper::get_stripe_amount( (float) WC()->cart->get_total( 'edit' ), $currency ),
					'currency' => strtolower( $currency ),
				]
			);
		};

		try {
			[ $as_guest, $after_login, $still_reused, $captured_creates, $create_count ] =
				$this->run_synchronize_login_transition( false, 'legacy_heal', $seed );
		} finally {
			WC_Stripe_Checkout_Session_Context::delete_context( 'cs_test_legacy_record' );
		}

		$this->assertSame( 'cs_test_legacy_record', $as_guest['session_id'], 'A guest must keep reusing the legacy record.' );
		$this->assertFalse( $as_guest['save_payment_method_enabled'] );

		$this->assertSame( 1, $create_count, 'The login must recreate the legacy session exactly once.' );
		$this->assertSame( [ 'payment_method_save' => 'enabled' ], $captured_creates[0]['saved_payment_method_options'] );
		$this->assertSame( 'cs_test_legacy_heal_1', $after_login['session_id'] );
		$this->assertTrue( $after_login['save_payment_method_enabled'] );

		$this->assertSame( $after_login, $still_reused, 'An unchanged login state must keep reusing the recreated session.' );
	}

	/**
	 * Stripe only accepts excluded_payment_method_types at creation, and the list follows the
	 * billing country, so a changed list must recreate the session for a method hidden for the
	 * earlier country (e.g. iDEAL) to surface. An equal list in another order, or a record stored
	 * before the list was tracked, must keep reusing the session. The replaced session must stop
	 * being linkable to an order, or a page still holding it could pay the cart a second time.
	 *
	 * @dataProvider provide_synchronize_exclusions_data
	 *
	 * @param string[] $later_exclusions      Exclusions the gateway reports on the second synchronization.
	 * @param bool     $legacy_record         Whether a record without stored exclusions exists beforehand.
	 * @param int      $expected_create_count Number of sessions created across both synchronizations.
	 */
	public function test_synchronize_recreates_session_only_when_exclusions_change( array $later_exclusions, bool $legacy_record, int $expected_create_count ): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 42 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		if ( $legacy_record ) {
			WC()->session->set(
				'wc_stripe_checkout_session',
				[
					'session_id'    => 'cs_test_exclusions_legacy',
					'client_secret' => 'cs_test_exclusions_legacy_secret',
					'revision'      => 'legacy-revision',
					'status'        => 'success',
				]
			);
			WC_Stripe_Checkout_Session_Context::store_for_cart(
				'cs_test_exclusions_legacy',
				[
					'amount'   => WC_Stripe_Helper::get_stripe_amount( (float) WC()->cart->get_total( 'edit' ), get_woocommerce_currency() ),
					'currency' => strtolower( get_woocommerce_currency() ),
				]
			);
		}

		$exclusions = [ 'ideal', 'amazon_pay' ];
		$gateway    = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_excluded_payment_method_types' ] )
			->getMock();
		$gateway->method( 'get_excluded_payment_method_types' )->willReturnCallback(
			static function () use ( &$exclusions ): array {
				return $exclusions;
			}
		);
		$gateway_property = new ReflectionProperty( WC_Stripe::class, 'stripe_gateway' );
		$gateway_property->setAccessible( true );
		$original_gateway = $gateway_property->getValue( WC_Stripe::get_instance() );
		$gateway_property->setValue( WC_Stripe::get_instance(), $gateway );

		$captured_creates = [];
		$capture_body     = static function ( $request, $api ) use ( &$captured_creates ) {
			if ( 'checkout/sessions' === $api ) {
				$captured_creates[] = $request;
			}
			return $request;
		};
		$mock_request     = static function ( $return_value, $parsed_args, $url ) use ( &$captured_creates ) {
			if ( 'https://api.stripe.com/v1/checkout/sessions' !== $url ) {
				return $return_value;
			}
			$count = count( $captured_creates );
			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode(
					(object) [
						'id'            => "cs_test_exclusions_{$count}",
						'client_secret' => "cs_test_exclusions_secret_{$count}",
					]
				),
			];
		};
		add_filter( 'wc_stripe_request_body', $capture_body, 10, 2 );
		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		try {
			$manager    = new WC_Stripe_Checkout_Session_Manager();
			$before     = $manager->synchronize();
			$exclusions = $later_exclusions;
			$after      = $manager->synchronize();

			$creates_after_change     = count( $captured_creates );
			$repeated                 = $manager->synchronize();
			$first_session_is_retired = null === WC_Stripe_Checkout_Session_Context::get_context( (string) $before['session_id'] );
		} finally {
			remove_filter( 'wc_stripe_request_body', $capture_body, 10 );
			remove_filter( 'pre_http_request', $mock_request, 10 );
			$gateway_property->setValue( WC_Stripe::get_instance(), $original_gateway );
			foreach ( [ 'cs_test_exclusions_legacy', 'cs_test_exclusions_1', 'cs_test_exclusions_2' ] as $session_id ) {
				WC_Stripe_Checkout_Session_Context::delete_context( $session_id );
			}
		}

		$this->assertSame( $expected_create_count, $creates_after_change );
		$this->assertCount( $expected_create_count, $captured_creates, 'An unchanged list must keep reusing the session it was last synchronized to.' );
		$this->assertSame( $after, $repeated );
		$this->assertSame( 2 === $expected_create_count, $first_session_is_retired );
		if ( 2 === $expected_create_count ) {
			$this->assertSame( $later_exclusions, $captured_creates[1]['excluded_payment_method_types'] );
			$this->assertSame( 'cs_test_exclusions_2', $after['session_id'] );
		} else {
			$this->assertSame( $before, $after );
		}
	}

	/**
	 * @return array
	 */
	public function provide_synchronize_exclusions_data(): array {
		return [
			'country-restricted method becomes available' => [ [ 'amazon_pay' ], false, 2 ],
			'same exclusions in a different order'        => [ [ 'amazon_pay', 'ideal' ], false, 1 ],
			'legacy record without stored exclusions'     => [ [ 'amazon_pay' ], true, 0 ],
		];
	}

	/**
	 * Classic checkout refreshes arrive as wc-ajax requests against the home URL, so is_checkout()
	 * is false. Eligibility must still resolve or the fragment never carries a usable session.
	 */
	public function test_classic_fragment_synchronizes_without_page_context(): void {
		$this->assertFalse( is_checkout(), 'This test is only meaningful without checkout page context.' );

		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 25 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$session_id = 'cs_test_classic_fragment';
		$restore    = $this->enable_adaptive_pricing();

		$mock_request = static function ( $return_value, $parsed_args, $url ) use ( $session_id ) {
			if ( 'https://api.stripe.com/v1/checkout/sessions' !== $url ) {
				return $return_value;
			}

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode(
					(object) [
						'id'            => $session_id,
						'client_secret' => 'cs_test_classic_secret',
					]
				),
			];
		};
		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		try {
			$lifecycle = new WC_Stripe_Checkout_Session_Lifecycle();
			$fragments = $lifecycle->add_classic_fragment( [] );
		} finally {
			remove_filter( 'pre_http_request', $mock_request, 10 );
			$restore();
		}

		$this->assertArrayHasKey( '#wc-stripe-checkout-session-data', $fragments );

		$data = json_decode( $this->get_fragment_session_data( $fragments['#wc-stripe-checkout-session-data'] ), true );
		$this->assertIsArray( $data );
		$this->assertArrayHasKey( 'session_id', $data );
		$this->assertSame( $session_id, $data['session_id'] );
		$this->assertArrayHasKey( 'client_secret', $data );
		$this->assertSame( 'cs_test_classic_secret', $data['client_secret'] );
		$this->assertSame( 'success', $data['status'] );
	}

	/**
	 * Lifecycle hooks expose a stable classic fragment and Store API contract.
	 */
	public function test_lifecycle_registers_native_checkout_contracts(): void {
		$manager = $this->getMockBuilder( WC_Stripe_Checkout_Session_Manager::class )
			->onlyMethods( [ 'get_current_data' ] )
			->getMock();
		$manager->method( 'get_current_data' )->willReturn(
			[
				'session_id'    => 'cs_test_embedded',
				'client_secret' => 'cs_test_embedded_secret',
				'revision'      => 'rev_embedded',
				'status'        => 'success',
				'message'       => '',
			]
		);

		$lifecycle = new WC_Stripe_Checkout_Session_Lifecycle( $manager );
		$lifecycle->init_classic_hooks();

		ob_start();
		$lifecycle->render_classic_placeholder();
		$html = ob_get_clean();

		$this->assertStringContainsString( 'id="wc-stripe-checkout-session-data"', $html );
		$this->assertStringContainsString( 'cs_test_embedded_secret', html_entity_decode( $html ) );
		$this->assertNotFalse( has_filter( 'woocommerce_update_order_review_fragments', [ $lifecycle, 'add_classic_fragment' ] ) );

		$schema = WC_Stripe_Checkout_Session_Lifecycle::get_store_api_schema();
		$this->assertSame( [ 'session_id', 'client_secret', 'revision', 'status', 'message', 'save_payment_method_enabled', 'retry_after', 'fallback' ], array_keys( $schema ) );

		remove_action( 'woocommerce_review_order_after_payment', [ $lifecycle, 'render_classic_placeholder' ] );
		remove_filter( 'woocommerce_update_order_review_fragments', [ $lifecycle, 'add_classic_fragment' ], 20 );
	}

	public function test_classic_fragment_reports_stripe_api_error(): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 25 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$restore = $this->enable_adaptive_pricing();

		$mock_request = static function ( $return_value, $parsed_args, $url ) {
			if ( ! str_starts_with( $url, 'https://api.stripe.com/v1/checkout/sessions' ) ) {
				return $return_value;
			}

			return [
				'response' => [
					'code'    => 402,
					'message' => 'Payment Required',
				],
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode(
					(object) [
						'error' => (object) [
							'type'    => 'card_error',
							'message' => 'Checkout Session creation was declined.',
						],
					]
				),
			];
		};
		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		$original_logger = WC_Stripe_Logger::$logger;
		$mock_logger     = $this->createMock( WC_Logger::class );
		$mock_logger->expects( $this->once() )
			->method( 'error' )
			->with(
				$this->matchesRegularExpression( '/\A[a-f0-9-]+-\d{4,} Native classic checkout session synchronization failed\.\z/' ),
				$this->callback(
					static function ( $context ): bool {
						return 'Checkout Session creation was declined.' === ( $context['error_message'] ?? '' );
					}
				)
			);
		WC_Stripe_Logger::$logger = $mock_logger;

		try {
			$lifecycle = new WC_Stripe_Checkout_Session_Lifecycle();
			$fragments = $lifecycle->add_classic_fragment( [] );
		} finally {
			WC_Stripe_Logger::$logger = $original_logger;
			remove_filter( 'pre_http_request', $mock_request, 10 );
			$restore();
		}

		$this->assertArrayHasKey( '#wc-stripe-checkout-session-data', $fragments );
		$data = json_decode( $this->get_fragment_session_data( $fragments['#wc-stripe-checkout-session-data'] ), true );
		$this->assertSame( 'error', $data['status'] );
		// The raw Stripe message is log-only; shoppers get the curated message.
		$this->assertSame( WC_Stripe_Checkout_Session_Manager::get_runtime_error_message(), $data['message'] );
		$this->assertSame( '', $data['session_id'] );
		$this->assertSame( '', $data['client_secret'] );

		// Confirm that the error was written to the session data.
		$record = WC()->session->get( 'wc_stripe_checkout_session' );
		$this->assertSame( 'error', $record['status'] );
	}

	public function test_classic_fragment_skips_synchronization_when_the_cart_is_empty(): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 25 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$restore       = $this->enable_adaptive_pricing();
		$session_id    = 'cs_test_emptied_cart';
		$request_count = 0;
		$mock_request  = static function ( $return_value, $parsed_args, $url ) use ( &$request_count, $session_id ) {
			if ( ! str_starts_with( $url, 'https://api.stripe.com/v1/checkout/sessions' ) ) {
				return $return_value;
			}

			++$request_count;
			return [
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode(
					(object) [
						'id'            => $session_id,
						'client_secret' => 'cs_test_emptied_cart_secret',
					]
				),
			];
		};
		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		$original_logger = WC_Stripe_Logger::$logger;
		$mock_logger     = $this->createMock( WC_Logger::class );
		$mock_logger->expects( $this->never() )->method( 'error' );
		WC_Stripe_Logger::$logger = $mock_logger;

		$expired_fragments = [ 'form.woocommerce-checkout' => '<div class="woocommerce-error">Session expired</div>' ];

		try {
			$manager   = WC_Stripe_Checkout_Session_Manager::get_instance();
			$lifecycle = new WC_Stripe_Checkout_Session_Lifecycle( $manager );
			$lifecycle->add_classic_fragment( [] );

			WC()->cart->empty_cart();
			$current   = $manager->get_current_data();
			$fragments = $lifecycle->add_classic_fragment( $expired_fragments );

			$this->assertSame( $current, $manager->get_current_data() );
		} finally {
			WC_Stripe_Logger::$logger = $original_logger;
			remove_filter( 'pre_http_request', $mock_request, 10 );
			$restore();
		}

		$this->assertSame( 1, $request_count, 'Only initial call should call Stripe; an empty cart should not call Stripe.' );
		$this->assertSame( $expired_fragments, $fragments );
	}

	public function test_store_api_data_clears_the_session_when_the_cart_is_empty(): void {
		$restore = $this->enable_adaptive_pricing();
		$record  = [
			'session_id'    => 'cs_test_store_api_empty_cart',
			'client_secret' => 'cs_test_store_api_empty_cart_secret',
			'revision'      => 'rev_1',
			'status'        => 'success',
		];
		WC()->session->set( 'wc_stripe_checkout_session', $record );

		$manager         = WC_Stripe_Checkout_Session_Manager::get_instance();
		$current         = $manager->get_current_data();
		$original_logger = WC_Stripe_Logger::$logger;
		$mock_logger     = $this->createMock( WC_Logger::class );
		$mock_logger->expects( $this->never() )->method( 'error' );
		WC_Stripe_Logger::$logger = $mock_logger;

		try {
			$this->assertSame( 'uninitialized', WC_Stripe_Checkout_Session_Lifecycle::get_store_api_data()['status'] );
			$this->assertNull( WC()->session->get( 'wc_stripe_checkout_session' ) );
		} finally {
			WC_Stripe_Logger::$logger = $original_logger;
			$restore();
		}
	}

	/**
	 * @dataProvider provide_sync_retry_paths
	 * @param bool $classic Use classic fragments instead of Store API responses.
	 * @param bool $recover Let the first retry succeed.
	 */
	public function test_sync_failures_back_off_then_recover_or_fall_back( bool $classic, bool $recover ): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 25 ] );
		$key     = WC()->cart->add_to_cart( $product->get_id() );
		WC()->cart->calculate_totals();
		$restore  = $this->enable_adaptive_pricing();
		$requests = 0;
		$fail     = false;
		add_filter(
			'pre_http_request',
			static function ( $response, $args, $url ) use ( &$requests, &$fail ) {
				if ( false === strpos( $url, '/checkout/sessions' ) ) {
					return $response;
				}
				++$requests;
				return [
					'response' => [ 'code' => $fail ? 503 : 200 ],
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => wp_json_encode(
						$fail
						? [
							'error' => [
								'type'    => 'api_error',
								'message' => 'Temporary outage',
							],
						]
						: [
							'id'            => 'cs_test_retry',
							'client_secret' => 'cs_test_retry_secret',
						]
					),
				];
			},
			10,
			3
		);
		$manager   = WC_Stripe_Checkout_Session_Manager::get_instance();
		$lifecycle = new WC_Stripe_Checkout_Session_Lifecycle( $manager );
		$sync      = function () use ( $classic, $lifecycle ): array {
			if ( ! $classic ) {
				return WC_Stripe_Checkout_Session_Lifecycle::get_store_api_data();
			}
			$fragments = $lifecycle->add_classic_fragment( [] );
			return json_decode( $this->get_fragment_session_data( $fragments['#wc-stripe-checkout-session-data'] ), true );
		};
		try {
			$initial = $manager->synchronize();
			WC()->cart->set_quantity( $key, 2 );
			$fail = true;
			for ( $attempt = 1; $attempt <= ( $recover ? 1 : 3 ); ++$attempt ) {
				$failed = $sync();
				$this->assertSame( 'error', $failed['status'] );
				$this->assertSame( $initial['revision'], $failed['revision'] );
				$this->assertGreaterThanOrEqual( time() + 2 ** $attempt - 1, $failed['retry_after'] );
				for ( $response = 0; $response < 5; ++$response ) {
					$this->assertSame( $failed, $sync() );
				}
				$this->assertSame( 1 + $attempt, $requests );
				$record                = WC()->session->get( 'wc_stripe_checkout_session' );
				$record['retry_after'] = time() - 1;
				WC()->session->set( 'wc_stripe_checkout_session', $record );
			}
			if ( $recover ) {
				$fail      = false;
				$recovered = $sync();
				$this->assertSame( 'success', $recovered['status'] );
				$this->assertNotSame( $initial['revision'], $recovered['revision'] );
				$this->assertSame( 0, $recovered['retry_after'] );
				$this->assertFalse( $recovered['fallback'] );
				$this->assertSame( $recovered, $sync() );
				$this->assertSame( 3, $requests );
			} else {
				$this->assertTrue( $sync()['fallback'] );
				$this->assertSame( 4, $requests );
				$this->assertFalse( WC_Stripe_Helper::is_adaptive_pricing_supported() );
				$this->assertSame( 1, wc_notice_count( 'notice' ) );
			}
		} finally {
			wc_clear_notices();
			$restore();
		}
	}

	public function provide_sync_retry_paths(): array {
		return [
			'classic recovery' => [ true, true ],
			'classic fallback' => [ true, false ],
			'blocks recovery'  => [ false, true ],
			'blocks fallback'  => [ false, false ],
		];
	}

	public function test_empty_cart_discards_retry_state_but_preserves_linked_order_context(): void {
		$manager = WC_Stripe_Checkout_Session_Manager::get_instance();
		WC()->session->set(
			'wc_stripe_checkout_session',
			[
				'session_id'    => 'cs_test_linked',
				'sync_attempts' => 3,
			]
		);
		WC_Stripe_Checkout_Session_Context::set_context( 'cs_test_linked', [ 'order_id' => 123 ] );
		WC()->cart->empty_cart();
		$this->assertNull( WC()->session->get( 'wc_stripe_checkout_session' ) );
		$this->assertFalse( $manager->has_failed() );
		$this->assertSame( 123, WC_Stripe_Checkout_Session_Context::get_context( 'cs_test_linked' )['order_id'] );
		WC_Stripe_Checkout_Session_Context::delete_context( 'cs_test_linked' );
	}

	public function test_missing_cart_discards_the_stored_record(): void {
		$cart = WC()->cart;
		WC()->session->set(
			'wc_stripe_checkout_session',
			[
				'status'        => 'error',
				'sync_attempts' => 3,
			]
		);
		WC()->cart = null;
		try {
			$this->assertSame( 'uninitialized', WC_Stripe_Checkout_Session_Lifecycle::get_store_api_data()['status'] );
			$this->assertNull( WC()->session->get( 'wc_stripe_checkout_session' ) );
		} finally {
			WC()->cart = $cart;
		}
	}

	public function test_store_api_data_stays_uninitialized_until_sync_is_requested(): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 25 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$restore       = $this->enable_adaptive_pricing();
		$request_count = 0;
		$mock_request  = static function ( $return_value, $parsed_args, $url ) use ( &$request_count ) {
			if ( ! str_starts_with( $url, 'https://api.stripe.com/v1/checkout/sessions' ) ) {
				return $return_value;
			}

			++$request_count;
			return $return_value;
		};
		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		try {
			$data = WC_Stripe_Checkout_Session_Lifecycle::get_store_api_data();
		} finally {
			remove_filter( 'pre_http_request', $mock_request, 10 );
			$restore();
		}

		$this->assertSame( 0, $request_count );
		$this->assertSame( 'uninitialized', $data['status'] );
		$this->assertSame( '', $data['session_id'] );
		$this->assertSame( '', $data['client_secret'] );
		$this->assertSame( '', $data['revision'] );
	}

	public function test_store_api_data_creates_the_session_when_sync_is_requested(): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 25 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$restore       = $this->enable_adaptive_pricing();
		$session_id    = 'cs_test_store_api_sync';
		$request_count = 0;
		$mock_request  = static function ( $return_value, $parsed_args, $url ) use ( &$request_count, $session_id ) {
			if ( 'https://api.stripe.com/v1/checkout/sessions' !== $url ) {
				return $return_value;
			}

			++$request_count;
			return [
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode(
					(object) [
						'id'            => $session_id,
						'client_secret' => 'cs_test_store_api_secret',
					]
				),
			];
		};
		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		try {
			$initial_data = WC_Stripe_Checkout_Session_Lifecycle::get_store_api_data();

			WC_Stripe_Checkout_Session_Lifecycle::request_store_api_sync( [ 'action' => 'sync' ] );
			$this->assertTrue( $this->is_store_api_sync_requested() );

			$data = WC_Stripe_Checkout_Session_Lifecycle::get_store_api_data();
		} finally {
			remove_filter( 'pre_http_request', $mock_request, 10 );
			$restore();
		}

		$this->assertSame( 1, $request_count );
		$this->assertSame( 'uninitialized', $initial_data['status'] );
		$this->assertSame( '', $initial_data['session_id'] );
		$this->assertSame( '', $initial_data['client_secret'] );
		$this->assertSame( '', $initial_data['revision'] );

		$this->assertSame( 'success', $data['status'] );
		$this->assertSame( $session_id, $data['session_id'] );
		$this->assertSame( 'cs_test_store_api_secret', $data['client_secret'] );
		$this->assertIsString( $data['revision'] );
		$this->assertNotSame( '', $data['revision'] );
	}

	/**
	 * Only valid sync requests should trigger synchronization.
	 *
	 * @dataProvider provide_store_api_sync_requests
	 *
	 * @param array $request_data             Extension request data.
	 * @param bool  $adaptive_pricing_enabled Whether Adaptive Pricing is enabled.
	 * @param bool  $expected_flag_value      The expected value of the store_api_sync_requested property.
	 */
	public function test_request_store_api_sync_only_handles_valid_sync_requests( array $request_data, bool $adaptive_pricing_enabled, bool $expected_flag_value ): void {
		$restore = null;
		if ( $adaptive_pricing_enabled ) {
			$restore = $this->enable_adaptive_pricing();
		}

		try {
			WC_Stripe_Checkout_Session_Lifecycle::request_store_api_sync( $request_data );
		} finally {
			if ( null !== $restore ) {
				$restore();
			}
		}

		$this->assertSame( $expected_flag_value, $this->is_store_api_sync_requested() );
	}

	/**
	 * Data provider for {@see test_request_store_api_sync_only_handles_valid_sync_requests()}.
	 *
	 * @return array[]
	 */
	public function provide_store_api_sync_requests(): array {
		return [
			'sync request on an eligible store'   => [ [ 'action' => 'sync' ], true, true ],
			'sync request on an ineligible store' => [ [ 'action' => 'sync' ], false, false ],
			'unrelated action'                    => [ [ 'action' => 'refresh' ], true, false ],
			'no action'                           => [ [], true, false ],
		];
	}

	public function test_store_api_data_reports_failure_when_adaptive_pricing_gets_disabled(): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 25 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$request_count = 0;
		$mock_request  = static function ( $return_value, $parsed_args, $url ) use ( &$request_count ) {
			if ( ! str_starts_with( $url, 'https://api.stripe.com/v1/checkout/sessions' ) ) {
				return $return_value;
			}

			++$request_count;
			return $return_value;
		};
		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		try {
			// Set flag to true to mock the session having been set up previously.
			$this->set_store_api_sync_requested( true );
			$data = WC_Stripe_Checkout_Session_Lifecycle::get_store_api_data();
		} finally {
			remove_filter( 'pre_http_request', $mock_request, 10 );
		}

		$this->assertSame( 0, $request_count );
		$this->assertSame( 'error', $data['status'] );
		$this->assertSame( WC_Stripe_Checkout_Session_Manager::get_runtime_error_message(), $data['message'] );
	}

	public function test_store_api_data_reports_stripe_api_error(): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 25 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$restore = $this->enable_adaptive_pricing();

		$mock_request = static function ( $return_value, $parsed_args, $url ) {
			if ( ! str_starts_with( $url, 'https://api.stripe.com/v1/checkout/sessions' ) ) {
				return $return_value;
			}

			return [
				'response' => [
					'code'    => 402,
					'message' => 'Payment Required',
				],
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode(
					(object) [
						'error' => (object) [
							'type'    => 'invalid_request_error',
							'message' => 'Checkout Session creation was rejected.',
						],
					]
				),
			];
		};
		add_filter( 'pre_http_request', $mock_request, 10, 3 );

		$original_logger = WC_Stripe_Logger::$logger;
		$mock_logger     = $this->createMock( WC_Logger::class );
		$mock_logger->expects( $this->once() )
			->method( 'error' )
			->with(
				$this->matchesRegularExpression( '/\A[a-f0-9-]+-\d{4,} Native Store API checkout session synchronization failed\.\z/' ),
				$this->callback(
					static function ( $context ): bool {
						return 'Checkout Session creation was rejected.' === ( $context['error_message'] ?? '' );
					}
				)
			);
		WC_Stripe_Logger::$logger = $mock_logger;

		try {
			WC_Stripe_Checkout_Session_Lifecycle::request_store_api_sync( [ 'action' => 'sync' ] );
			$data = WC_Stripe_Checkout_Session_Lifecycle::get_store_api_data();
		} finally {
			WC_Stripe_Logger::$logger = $original_logger;
			remove_filter( 'pre_http_request', $mock_request, 10 );
			$restore();
		}

		$this->assertSame( 'error', $data['status'] );
		$this->assertSame( WC_Stripe_Checkout_Session_Manager::get_runtime_error_message(), $data['message'] );
		$this->assertSame( '', $data['client_secret'] );
	}

	/**
	 * Replace the manager singleton instance for testing purposes.
	 *
	 * @param WC_Stripe_Checkout_Session_Manager|null $manager Manager to install, or null so get_instance() rebuilds a real one.
	 * @return void
	 */
	private function set_manager_instance( ?WC_Stripe_Checkout_Session_Manager $manager ): void {
		$property = new ReflectionProperty( WC_Stripe_Checkout_Session_Manager::class, 'instance' );
		$property->setAccessible( true );
		$property->setValue( null, $manager );
	}

	/**
	 * Build a manager instance where synchronize() will fail with the given throwable,
	 * while mark_failed() should still be run.
	 *
	 * @param Throwable $error Error synchronize() should throw.
	 * @return WC_Stripe_Checkout_Session_Manager
	 */
	private function get_manager_with_failing_synchronize( Throwable $error ): WC_Stripe_Checkout_Session_Manager {
		$manager = $this->getMockBuilder( WC_Stripe_Checkout_Session_Manager::class )
			->onlyMethods( [ 'synchronize' ] )
			->getMock();
		$manager->method( 'synchronize' )->willReturnCallback(
			static function () use ( $error ): void {
				throw $error;
			}
		);

		return $manager;
	}

	/**
	 * Build a logger double that requires the expected log message to be logged.
	 *
	 * @param string    $expected_log_message Log entry that should be logged.
	 * @param Throwable $error                Error whose raw message content must appear in the log context.
	 * @return WC_Logger
	 */
	private function get_logger_expecting_error( string $expected_log_message, Throwable $error ): WC_Logger {
		$mock_logger = $this->createMock( WC_Logger::class );
		$mock_logger->expects( $this->once() )
			->method( 'error' )
			->with(
				$this->matchesRegularExpression( '/\A[a-f0-9-]+-\d{4,} ' . preg_quote( $expected_log_message, '/' ) . '\z/' ),
				$this->callback(
					static function ( $context ) use ( $error ): bool {
						return $error->getMessage() === ( $context['error_message'] ?? '' );
					}
				)
			);

		return $mock_logger;
	}

	/**
	 * The classic fragment error handling must limit messages returned to callers while logging details.
	 *
	 * @dataProvider provide_synchronization_failures
	 *
	 * @param Throwable   $error                   Error that should be thrown and handled.
	 * @param string|null $expected_public_message Expected shopper-facing message, or null for the generic runtime error message.
	 */
	public function test_classic_fragment_handles_errors( Throwable $error, ?string $expected_public_message ): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 25 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$expected_message = $expected_public_message ?? WC_Stripe_Checkout_Session_Manager::get_runtime_error_message();
		$restore          = $this->enable_adaptive_pricing();

		$original_logger          = WC_Stripe_Logger::$logger;
		WC_Stripe_Logger::$logger = $this->get_logger_expecting_error( 'Native classic checkout session synchronization failed.', $error );

		try {
			$lifecycle = new WC_Stripe_Checkout_Session_Lifecycle( $this->get_manager_with_failing_synchronize( $error ) );
			$fragments = $lifecycle->add_classic_fragment( [] );
		} finally {
			WC_Stripe_Logger::$logger = $original_logger;
			$restore();
		}

		$this->assertArrayHasKey( '#wc-stripe-checkout-session-data', $fragments );
		$data = json_decode( $this->get_fragment_session_data( $fragments['#wc-stripe-checkout-session-data'] ), true );
		$this->assertSame( 'error', $data['status'] );
		$this->assertSame( $expected_message, $data['message'] );
		foreach ( $data as $value ) {
			if ( is_scalar( $value ) ) {
				$this->assertStringNotContainsString( $error->getMessage(), (string) $value );
			}
		}

		// The persisted record feeds later renders, so the masking must hold there too.
		$record = WC()->session->get( 'wc_stripe_checkout_session' );
		$this->assertSame( $expected_message, $record['message'] );
	}

	/**
	 * The Store API error handling must limit messages returned to callers while logging details.
	 *
	 * @dataProvider provide_synchronization_failures
	 *
	 * @param Throwable   $error                   Error that should be thrown and handled.
	 * @param string|null $expected_public_message Expected shopper-facing message, or null for the generic runtime error message.
	 */
	public function test_store_api_data_handles_errors( Throwable $error, ?string $expected_public_message ): void {
		$product = WC_Helper_Product::create_simple_product( true, [ 'regular_price' => 25 ] );
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$expected_message = $expected_public_message ?? WC_Stripe_Checkout_Session_Manager::get_runtime_error_message();
		$restore          = $this->enable_adaptive_pricing();
		$this->set_store_api_sync_requested( true );
		$this->set_manager_instance( $this->get_manager_with_failing_synchronize( $error ) );

		$original_logger          = WC_Stripe_Logger::$logger;
		WC_Stripe_Logger::$logger = $this->get_logger_expecting_error( 'Native Store API checkout session synchronization failed.', $error );

		try {
			$data = WC_Stripe_Checkout_Session_Lifecycle::get_store_api_data();
		} finally {
			WC_Stripe_Logger::$logger = $original_logger;
			$this->set_manager_instance( null );
			$restore();
		}

		$this->assertSame( 'error', $data['status'] );
		$this->assertSame( $expected_message, $data['message'] );
		foreach ( $data as $value ) {
			if ( is_scalar( $value ) ) {
				$this->assertStringNotContainsString( $error->getMessage(), (string) $value );
			}
		}
	}

	/**
	 * Data provider for the error handling tests.
	 *
	 * @return array[]
	 */
	public function provide_synchronization_failures(): array {
		return [
			'PHP engine error is logged and masked'                               => [
				new TypeError( 'WC_Stripe_Checkout_Session_Manager::build_line_items(): Argument #1 ($cart_context) must be of type array, null given, called in /var/www/html/wp-content/plugins/woocommerce-gateway-stripe/includes/class-wc-stripe-checkout-session-manager.php on line 123' ),
				null,
			],
			'standard Exception is logged and masked'                             => [
				new Exception( 'SQLSTATE[HY000] [2002] Connection refused in /var/www/html/wp-content/plugins/some-plugin/includes/class-db.php:87' ),
				null,
			],
			'Localised WC_Stripe_Exception is logged and shows localized message' => [
				new WC_Stripe_Exception( 'Array ( [body] => raw Stripe response dump )', 'There was a problem sending a request to the Stripe API endpoint.' ),
				'There was a problem sending a request to the Stripe API endpoint.',
			],
		];
	}
}
