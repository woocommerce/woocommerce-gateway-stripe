<?php

/**
 * Class WC_Stripe_API
 *
 * @package WooCommerce/Stripe/WC_Stripe_API
 *
 * Class WC_Stripe_API tests.
 */
class WC_Stripe_API_Test extends WP_UnitTestCase {

	/**
	 * Secret key for test mode.
	 */
	const TEST_SECRET_KEY = 'sk_test_key_123';

	/**
	 * Secret key for live mode.
	 */
	const LIVE_SECRET_KEY = 'sk_live_key_123';

	/**
	 * The Stripe Connect instance in place before a test swaps in a mock.
	 *
	 * @var WC_Stripe_Connect|null
	 */
	private $original_connect;

	/**
	 * Setup environment for tests.
	 */
	public function set_up() {
		parent::set_up();

		$this->original_connect = woocommerce_gateway_stripe()->connect;

		$stripe_settings                    = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['enabled']         = 'yes';
		$stripe_settings['testmode']        = 'yes';
		$stripe_settings['secret_key']      = self::LIVE_SECRET_KEY;
		$stripe_settings['test_secret_key'] = self::TEST_SECRET_KEY;
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$this->clear_mode_caches();
	}

	/**
	 * Tear down environment after tests.
	 */
	public function tear_down() {
		$this->clear_mode_caches();

		// Clear any outage state recorded during the test run.
		delete_transient( WC_Stripe_API_Outage_Status::OUTAGE_TRANSIENT_KEY );

		// Clear any level3 rejection state recorded during the test run.
		delete_transient( 'wc_stripe_level3_not_allowed' );

		WC_Stripe_Helper::delete_main_stripe_settings();
		WC_Stripe_API::set_secret_key( null );

		woocommerce_gateway_stripe()->connect = $this->original_connect;
		WC_Stripe_Logger::$logger             = null;

		parent::tear_down();
	}

	/**
	 * Test get_secret_key and set_secret_key.
	 */
	public function test_set_secret_key() {
		$secret_key = 'sk_test_key';
		WC_Stripe_API::set_secret_key( $secret_key );

		$this->assertEquals( $secret_key, WC_Stripe_API::get_secret_key() );
	}

	/**
	 * Test WC_Stripe_API::set_secret_key_for_mode() with no parameter.
	 */
	public function test_set_secret_key_for_mode_no_parameter() {
		// Base test - current mode is test.
		WC_Stripe_API::set_secret_key_for_mode();

		$this->assertEquals( self::TEST_SECRET_KEY, WC_Stripe_API::get_secret_key() );

		// Enable live mode.
		$stripe_settings             = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['testmode'] = 'no';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		WC_Stripe_API::set_secret_key_for_mode();

		$this->assertEquals( self::LIVE_SECRET_KEY, WC_Stripe_API::get_secret_key() );
	}

	/**
	 * Test WC_Stripe_API::set_secret_key_for_mode() with mode parameters.
	 */
	public function test_set_secret_key_for_mode_with_parameter() {
		WC_Stripe_API::set_secret_key_for_mode( 'test' );
		$this->assertEquals( self::TEST_SECRET_KEY, WC_Stripe_API::get_secret_key() );

		WC_Stripe_API::set_secret_key_for_mode( 'live' );
		$this->assertEquals( self::LIVE_SECRET_KEY, WC_Stripe_API::get_secret_key() );

		// Invalid parameters will set the secret key to the current mode.
		WC_Stripe_API::set_secret_key_for_mode( 'invalid' );
		$this->assertEquals( self::TEST_SECRET_KEY, WC_Stripe_API::get_secret_key() );

		// Set the mode to live and test the invalid parameter.
		$stripe_settings             = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['testmode'] = 'no';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		WC_Stripe_API::set_secret_key_for_mode( 'invalid' );
		$this->assertEquals( self::LIVE_SECRET_KEY, WC_Stripe_API::get_secret_key() );
	}

	/**
	 * Test WC_Stripe_API::retrieve() when API keys are valid.
	 */
	public function test_retrieve_makes_api_call_when_api_keys_are_valid() {
		// Mock a successful API response
		add_filter( 'pre_http_request', [ $this, 'mock_successful_response' ] );

		// Call the retrieve method
		$result = WC_Stripe_API::retrieve( 'test_endpoint' );

		// Verify the result matches our mock response
		$this->assertEquals( 'success', $result );

		// Clean up
		remove_filter( 'pre_http_request', [ $this, 'mock_successful_response' ] );
	}

	/**
	 * Test WC_Stripe_API::retrieve() returns null without API call after raeching the max threshold.
	 */
	public function test_retrieve_returns_null_without_api_call_after_threshold() {
		$call_count = 0;

		$mock_unauthorized_filter = function () use ( &$call_count ) {
			$call_count++;
			return $this->mock_unauthorized_response();
		};
		// Mock HTTP to always return 401 and increment the counter.
		add_filter( 'pre_http_request', $mock_unauthorized_filter );

		$stripe_api_class = new ReflectionClass( WC_Stripe_API::class );
		$threshold        = $stripe_api_class->getConstant( 'INVALID_API_KEY_ERROR_COUNT_THRESHOLD' );

		// Call retrieve up to the threshold, each should make an HTTP call.
		for ( $i = 0; $i < $threshold; $i++ ) {
			WC_Stripe_API::retrieve( 'test_endpoint' );
		}
		$this->assertEquals( $threshold, $call_count, 'Should have made HTTP calls up to the threshold.' );

		// Now, the next call should NOT make an HTTP call, but return null immediately.
		$result = WC_Stripe_API::retrieve( 'test_endpoint' );
		$this->assertNull( $result, 'Expected null after reaching invalid API key threshold.' );
		$this->assertEquals( $threshold, $call_count, 'Should not make another HTTP call after threshold is reached.' );

		remove_filter( 'pre_http_request', $mock_unauthorized_filter );
		WC_Stripe_Database_Cache::delete( WC_Stripe_API::INVALID_API_KEY_ERROR_COUNT_CACHE_KEY );
	}

	/**
	 * Test WC_Stripe_API::retrieve() resets the invalid API key count on successful response.
	 */
	public function test_retrieve_resets_invalid_api_key_count_on_successful_response() {
		// 1. Mock a 401 response for the first call.
		add_filter( 'pre_http_request', [ $this, 'mock_unauthorized_response' ] );

		// First call: should set the cache count to 1.
		WC_Stripe_API::retrieve( 'test_endpoint' );
		$count = WC_Stripe_Database_Cache::get( WC_Stripe_API::INVALID_API_KEY_ERROR_COUNT_CACHE_KEY );
		$this->assertEquals( 1, $count, 'Cache count should be 1 after first 401.' );

		remove_filter( 'pre_http_request', [ $this, 'mock_unauthorized_response' ] );

		// 2. Mock a 200 response for the second call.
		add_filter( 'pre_http_request', [ $this, 'mock_successful_response' ] );

		// Second call: should delete the cache.
		WC_Stripe_API::retrieve( 'test_endpoint' );
		$count = WC_Stripe_Database_Cache::get( WC_Stripe_API::INVALID_API_KEY_ERROR_COUNT_CACHE_KEY );
		$this->assertNull( $count, 'Cache should be deleted after a successful response.' );

		remove_filter( 'pre_http_request', [ $this, 'mock_successful_response' ] );
	}

	/**
	 * Provide active and requested modes for invalid-key isolation tests.
	 *
	 * @return array
	 */
	public function provide_invalid_key_mode_test_cases(): array {
		return [
			'live request while test mode is active' => [ 'yes', 'live', 'test' ],
			'test request while live mode is active' => [ 'no', 'test', 'live' ],
		];
	}

	/**
	 * Invalid-key rate limiting and account invalidation must stay within the requested key's mode.
	 *
	 * @param string $testmode       The active test mode setting.
	 * @param string $requested_mode The mode whose key is used for the request.
	 * @param string $other_mode     The mode that must remain unaffected.
	 *
	 * @dataProvider provide_invalid_key_mode_test_cases
	 */
	public function test_retrieve_scopes_invalid_key_state_to_active_secret_key( string $testmode, string $requested_mode, string $other_mode ) {
		$stripe_settings             = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['testmode'] = $testmode;
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$requested_account = [ 'id' => "acct_$requested_mode" ];
		$other_account     = [ 'id' => "acct_$other_mode" ];
		WC_Stripe_Database_Cache::set_with_mode( WC_Stripe_Account::ACCOUNT_CACHE_KEY, $requested_account, HOUR_IN_SECONDS, $requested_mode );
		WC_Stripe_Database_Cache::set_with_mode( WC_Stripe_Account::ACCOUNT_CACHE_KEY, $other_account, HOUR_IN_SECONDS, $other_mode );
		WC_Stripe_API::set_secret_key_for_mode( $requested_mode );

		$unauthorized_response = [ $this, 'mock_unauthorized_response' ];
		add_filter( 'pre_http_request', $unauthorized_response );

		$stripe_api_class = new ReflectionClass( WC_Stripe_API::class );
		$threshold        = $stripe_api_class->getConstant( 'INVALID_API_KEY_ERROR_COUNT_THRESHOLD' );
		for ( $i = 0; $i < $threshold; $i++ ) {
			WC_Stripe_API::retrieve( 'test_endpoint' );
		}

		remove_filter( 'pre_http_request', $unauthorized_response );

		$this->assertSame( $threshold, WC_Stripe_Database_Cache::get_with_mode( WC_Stripe_API::INVALID_API_KEY_ERROR_COUNT_CACHE_KEY, $requested_mode ) );
		$this->assertNull( WC_Stripe_Database_Cache::get_with_mode( WC_Stripe_API::INVALID_API_KEY_ERROR_COUNT_CACHE_KEY, $other_mode ) );
		$this->assertNull( WC_Stripe_Database_Cache::get_with_mode( WC_Stripe_Account::ACCOUNT_CACHE_KEY, $requested_mode ) );
		$this->assertSame( $other_account, WC_Stripe_Database_Cache::get_with_mode( WC_Stripe_Account::ACCOUNT_CACHE_KEY, $other_mode ) );

		WC_Stripe_API::set_secret_key_for_mode( $other_mode );
		add_filter( 'pre_http_request', [ $this, 'mock_successful_response' ] );
		$result = WC_Stripe_API::retrieve( 'test_endpoint' );
		remove_filter( 'pre_http_request', [ $this, 'mock_successful_response' ] );

		$this->assertSame( 'success', $result );
	}

	/**
	 * Clear mode-specific caches used by these tests.
	 */
	private function clear_mode_caches(): void {
		foreach ( [ 'test', 'live' ] as $mode ) {
			WC_Stripe_Database_Cache::delete_with_mode( WC_Stripe_API::INVALID_API_KEY_ERROR_COUNT_CACHE_KEY, $mode );
			WC_Stripe_Database_Cache::delete_with_mode( WC_Stripe_Account::ACCOUNT_CACHE_KEY, $mode );
		}
	}

	/**
	 * Helper method to mock a successful API response.
	 */
	public function mock_successful_response() {
		return [
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'body'     => json_encode( 'success' ),
		];
	}

	/**
	 * Helper method to mock an unauthorized API response.
	 */
	public function mock_unauthorized_response() {
		return [
			'response' => [
				'code'    => 401,
				'message' => 'Unauthorized',
			],
			'body'     => json_encode( [ 'error' => 'invalid_api_key' ] ),
		];
	}

	/**
	 * Regression test for https://github.com/woocommerce/woocommerce-gateway-stripe/pull/5337
	 * We must not use wp_safe_remote_post(), as the calls can fail when the host's DNS resolution is flaky.
	 */
	public function test_request_does_not_use_safe_remote_http() {
		$captured_args = null;

		$capture_filter = function ( $return_value, $parsed_args ) use ( &$captured_args ) {
			$captured_args = $parsed_args;
			return $this->mock_successful_response();
		};
		add_filter( 'pre_http_request', $capture_filter, 10, 2 );

		try {
			WC_Stripe_API::request( [], 'test_endpoint', 'POST' );
		} finally {
			remove_filter( 'pre_http_request', $capture_filter, 10 );
		}

		$this->assertIsArray( $captured_args );
		$this->assertNotTrue(
			$captured_args['reject_unsafe_urls'] ?? false,
			'Stripe API POST requests must not set reject_unsafe_urls.'
		);
	}

	/**
	 * Regression test for https://github.com/woocommerce/woocommerce-gateway-stripe/pull/5337
	 * We must not use wp_safe_remote_get() as the calls can fail when the host's DNS resolution is flaky.
	 */
	public function test_retrieve_does_not_use_safe_remote_http() {
		$captured_args = null;

		$capture_filter = function ( $return_value, $parsed_args ) use ( &$captured_args ) {
			$captured_args = $parsed_args;
			return $this->mock_successful_response();
		};
		add_filter( 'pre_http_request', $capture_filter, 10, 2 );

		try {
			WC_Stripe_API::retrieve( 'test_endpoint' );
		} finally {
			remove_filter( 'pre_http_request', $capture_filter, 10 );
		}

		$this->assertIsArray( $captured_args );
		$this->assertNotTrue(
			$captured_args['reject_unsafe_urls'] ?? false,
			'Stripe API GET requests must not set reject_unsafe_urls.'
		);
	}

	/**
	 * Captures the outbound HTTP request (URL + args) made during $callback, without hitting Stripe.
	 *
	 * @param callable $callback Invokes the WC_Stripe_API method under test.
	 * @return array{url:?string,args:?array} The captured request.
	 */
	private function capture_stripe_request( callable $callback ): array {
		$captured = [
			'url'  => null,
			'args' => null,
		];

		$capture_filter = function ( $return_value, $parsed_args, $url ) use ( &$captured ) {
			$captured['url']  = $url;
			$captured['args'] = $parsed_args;
			return $this->mock_successful_response();
		};
		add_filter( 'pre_http_request', $capture_filter, 10, 3 );

		try {
			$callback();
		} finally {
			remove_filter( 'pre_http_request', $capture_filter, 10 );
		}

		return $captured;
	}

	/**
	 * Prefix-compatible values whose structural delimiters must be percent-encoded when concatenated
	 * into a Stripe API path, alongside valid IDs that must pass through unchanged (encoding no-op).
	 *
	 * All values take the default (payment_methods) branch, so a single provider drives every helper.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function provide_path_segment_encoding_ids(): array {
		return [
			'valid pm (encoding is a no-op)'          => [ 'pm_1MqLiJLkdIwHu7ixUEgbFdYF', 'pm_1MqLiJLkdIwHu7ixUEgbFdYF' ],
			'valid legacy card (encoding is a no-op)' => [ 'card_1AbCdEfGhIjKlMnO', 'card_1AbCdEfGhIjKlMnO' ],
			'path traversal to another API'           => [ 'pm_1AbC/../setup_intents', 'pm_1AbC%2F..%2Fsetup_intents' ],
			'extra path segment'                      => [ 'pm_1AbC/extra', 'pm_1AbC%2Fextra' ],
			'query delimiter'                         => [ 'pm_1AbC?foo=bar', 'pm_1AbC%3Ffoo%3Dbar' ],
			'ampersand and equals'                    => [ 'pm_1AbC&usage=on_session=1', 'pm_1AbC%26usage%3Don_session%3D1' ],
			'fragment'                                => [ 'pm_1AbC#/attach', 'pm_1AbC%23%2Fattach' ],
			'brackets'                                => [ 'pm_1AbC[0]', 'pm_1AbC%5B0%5D' ],
			'space (rawurlencode not urlencode)'      => [ 'pm_a b', 'pm_a%20b' ],
			'prefixless retargeting payload'          => [ '../setup_intents?payment_method_types[]=card&usage=on_session#', '..%2Fsetup_intents%3Fpayment_method_types%5B%5D%3Dcard%26usage%3Don_session%23' ],
		];
	}

	/**
	 * A payment method ID is concatenated into the Stripe path, so it must be encoded as a single
	 * segment: structural delimiters percent-encoded, valid IDs left byte-for-byte identical.
	 *
	 * @dataProvider provide_path_segment_encoding_ids
	 */
	public function test_get_payment_method_encodes_id_as_single_path_segment( string $id, string $encoded_id ) {
		$captured = $this->capture_stripe_request(
			function () use ( $id ) {
				WC_Stripe_API::get_payment_method( $id );
			}
		);

		$this->assertSame( WC_Stripe_API::ENDPOINT . 'payment_methods/' . $encoded_id, $captured['url'] );
	}

	/**
	 * get_payment_method routes src_ IDs to the Sources API, which must also encode them as one segment.
	 */
	public function test_get_payment_method_encodes_source_id_as_single_path_segment() {
		$captured = $this->capture_stripe_request(
			function () {
				WC_Stripe_API::get_payment_method( 'src_1AbC/../charges' );
			}
		);

		$this->assertSame( WC_Stripe_API::ENDPOINT . 'sources/src_1AbC%2F..%2Fcharges', $captured['url'] );
	}

	/**
	 * A pre-encoded value is treated as literal path data, not decoded: an embedded %2F becomes %252F,
	 * so it can never be re-interpreted as a path separator downstream.
	 */
	public function test_get_payment_method_does_not_decode_pre_encoded_input() {
		$captured = $this->capture_stripe_request(
			function () {
				WC_Stripe_API::get_payment_method( 'pm_a%2Fb' );
			}
		);

		$this->assertSame( WC_Stripe_API::ENDPOINT . 'payment_methods/pm_a%252Fb', $captured['url'] );
	}

	/**
	 * The update path — `payment_methods/{id}`.
	 *
	 * @dataProvider provide_path_segment_encoding_ids
	 */
	public function test_update_payment_method_encodes_id_as_single_path_segment( string $id, string $encoded_id ) {
		$captured = $this->capture_stripe_request(
			function () use ( $id ) {
				WC_Stripe_API::update_payment_method( $id );
			}
		);

		$this->assertSame( WC_Stripe_API::ENDPOINT . 'payment_methods/' . $encoded_id, $captured['url'] );
	}

	/**
	 * The default (PaymentMethod) attach path — `payment_methods/{id}/attach`. The src_ branch, which
	 * sends the value in the request body instead, is covered by the test below.
	 *
	 * @dataProvider provide_path_segment_encoding_ids
	 */
	public function test_attach_payment_method_to_customer_encodes_id_as_single_path_segment( string $id, string $encoded_id ) {
		$captured = $this->capture_stripe_request(
			function () use ( $id ) {
				WC_Stripe_API::attach_payment_method_to_customer( 'cus_123', $id );
			}
		);

		$this->assertSame( WC_Stripe_API::ENDPOINT . 'payment_methods/' . $encoded_id . '/attach', $captured['url'] );
	}

	/**
	 * For src_ IDs, attach sends the value in the request body (source=), not the path — so there is
	 * nothing to path-encode. Assert the ID never lands in the URL and is preserved intact in the body.
	 */
	public function test_attach_payment_method_to_customer_keeps_source_id_out_of_the_path() {
		$captured = $this->capture_stripe_request(
			function () {
				WC_Stripe_API::attach_payment_method_to_customer( 'cus_123', 'src_1AbC' );
			}
		);

		$this->assertSame( WC_Stripe_API::ENDPOINT . 'customers/cus_123/sources', $captured['url'] );

		$body        = $captured['args']['body'];
		$body_string = is_array( $body ) ? http_build_query( $body ) : (string) $body;
		$this->assertStringContainsString( 'src_1AbC', $body_string );
	}

	/**
	 * The default (PaymentMethod) detach path — `payment_methods/{id}/detach`. The src_ branch, which
	 * uses the Sources API instead, is covered by the test below.
	 *
	 * @dataProvider provide_path_segment_encoding_ids
	 */
	public function test_detach_payment_method_from_customer_encodes_id_as_single_path_segment( string $id, string $encoded_id ) {
		$captured = $this->capture_stripe_request(
			function () use ( $id ) {
				WC_Stripe_API::detach_payment_method_from_customer( 'cus_123', $id );
			}
		);

		$this->assertSame( WC_Stripe_API::ENDPOINT . 'payment_methods/' . $encoded_id . '/detach', $captured['url'] );
	}

	/**
	 * detach_payment_method_from_customer routes src_ IDs to the Sources API (DELETE) and encodes them.
	 */
	public function test_detach_payment_method_from_customer_encodes_source_id_as_single_path_segment() {
		$captured = $this->capture_stripe_request(
			function () {
				WC_Stripe_API::detach_payment_method_from_customer( 'cus_123', 'src_1AbC/../charges' );
			}
		);

		$this->assertSame( WC_Stripe_API::ENDPOINT . 'customers/cus_123/sources/src_1AbC%2F..%2Fcharges', $captured['url'] );
		$this->assertSame( 'DELETE', $captured['args']['method'] );
	}

	/**
	 * Logging must not expose credentials or change the response needed by the caller.
	 *
	 * @since x.x.x
	 * @dataProvider provide_response_logging_cases
	 */
	public function test_response_logging_redacts_secrets( $api_method, $api, $with_headers, $status, $logging_mode = 'settings' ) {
		$this->update_stripe_setting( 'logging', 'settings' === $logging_mode ? 'yes' : 'no' );
		$logging_filter = function ( $can_log, $log_level, $calling_class, $calling_function ) use ( $api_method ) {
			return 'debug' === $log_level && WC_Stripe_API::class === $calling_class && $api_method === $calling_function;
		};
		if ( 'filter' === $logging_mode ) {
			add_filter( 'wc_stripe_logger_can_log', $logging_filter, 10, 4 );
		}
		if ( 'verbose' === $logging_mode ) {
			add_filter( 'wc_stripe_is_verbose_debug_mode_enabled', '__return_true' );
		}

		$response_body    = (object) [
			'id'            => 'resource_123',
			'secret'        => 'whsec_example_webhook_signing_secret',
			'client_secret' => 'pi_example_secret_for_confirmation',
			'error'         => (object) [
				'code'           => 'card_declined',
				'type'           => 'card_error',
				'message'        => 'Your card was declined.',
				'payment_intent' => (object) [ 'client_secret' => 'pi_nested_secret_for_confirmation' ],
			],
			'data'          => [
				(object) [ 'secret' => 'pst_example_terminal_token' ],
				(object) [ 'client_secret' => null ],
				(object) [ 'secret' => '' ],
			],
			'address'       => (object) [ 'state' => 'California' ],
			'livemode'      => false,
			'amount'        => 1000,
		];
		$http_response    = [
			'headers'  => [ 'request-id' => 'req_example' ],
			'body'     => wp_json_encode( $response_body ),
			'response' => [ 'code' => $status ],
		];
		$http_filter      = function () use ( $http_response ) {
			return $http_response;
		};
		$logged_responses = [];
		$logger           = $this->createMock( WC_Logger::class );
		$logger->method( 'debug' )->willReturnCallback(
			function ( $message, $context ) use ( &$logged_responses ) {
				if ( 1 === preg_match( '/\A[a-f0-9-]+-\d{4,} Stripe API response:/', $message ) ) {
					$logged_responses[] = $context;
				}
			}
		);
		WC_Stripe_Logger::$logger = $logger;
		add_filter( 'pre_http_request', $http_filter );
		try {
			$result = 'retrieve' === $api_method
				? WC_Stripe_API::retrieve( $api )
				: WC_Stripe_API::request( [], $api, 'POST', $with_headers );
		} finally {
			remove_filter( 'pre_http_request', $http_filter );
			remove_filter( 'wc_stripe_logger_can_log', $logging_filter );
			if ( 'verbose' === $logging_mode ) {
				remove_filter( 'wc_stripe_is_verbose_debug_mode_enabled', '__return_true' );
			}
			WC_Stripe_Logger::$logger = null;
		}

		$this->assertEquals( $response_body, $with_headers ? $result['body'] : $result );
		if ( $with_headers ) {
			$this->assertSame( $http_response['headers'], $result['headers'] );
		}
		if ( 'disabled' === $logging_mode ) {
			$this->assertCount( 0, $logged_responses );
			return;
		}
		$this->assertCount( 1, $logged_responses );
		$this->assertSame( 'req_example', $logged_responses[0]['stripe_request_id'] );

		$expected_logged_body                  = json_decode( $http_response['body'], true );
		$expected_logged_body['secret']        = 'whsec_ex...secret';
		$expected_logged_body['client_secret'] = 'pi_examp...mation';
		$expected_logged_body['error']['payment_intent']['client_secret'] = 'pi_neste...mation';
		$expected_logged_body['data'][0]['secret']                        = 'pst_exam..._token';
		$expected_logged_body['address']                                  = '[REDACTED]';
		$this->assertSame( $expected_logged_body, $logged_responses[0]['response'] );
	}

	public function provide_response_logging_cases() {
		return [
			'webhook creation'       => [ 'request', 'webhook_endpoints', false, 200 ],
			'headers requested'      => [ 'request', 'webhook_endpoints', true, 200 ],
			'terminal token'         => [ 'request', 'terminal/connection_tokens', false, 200 ],
			'intent retrieval'       => [ 'retrieve', 'payment_intents/pi_example', false, 200 ],
			'request error object'   => [ 'request', 'payment_intents', false, 402 ],
			'retrieval error object' => [ 'retrieve', 'payment_intents/pi_example', false, 402 ],
			'request logging off'    => [ 'request', 'webhook_endpoints', false, 200, 'disabled' ],
			'retrieval logging off'  => [ 'retrieve', 'payment_intents/pi_example', false, 200, 'disabled' ],
			'verbose request'        => [ 'request', 'webhook_endpoints', false, 200, 'verbose' ],
			'verbose retrieval'      => [ 'retrieve', 'payment_intents/pi_example', false, 200, 'verbose' ],
			'filtered request'       => [ 'request', 'webhook_endpoints', false, 200, 'filter' ],
			'filtered retrieval'     => [ 'retrieve', 'payment_intents/pi_example', false, 200, 'filter' ],
		];
	}

	/**
	 * Log entries must not expose personal or payment details, and
	 * redacting them must not change what is sent to Stripe or returned to the caller.
	 *
	 * @dataProvider provide_personal_data_logging_cases
	 */
	public function test_logging_redacts_personal_data( string $api_method, int $status, bool $empty_body = false, bool $with_headers = false, string $logging = 'yes' ) {
		$this->update_stripe_setting( 'logging', $logging );

		$method = 'retrieve' === $api_method ? 'GET' : 'POST';
		$api    = 'retrieve' === $api_method ? 'payment_intents/pi_example' : 'payment_intents';

		// The legacy payment request translates its customer metadata keys.
		$translate = function ( $translation, $text, $domain ) {
			$translations = [
				'customer_name'  => 'nombre_del_cliente',
				'customer_email' => 'correo_del_cliente',
			];
			return 'woocommerce-gateway-stripe' === $domain ? ( $translations[ $text ] ?? $translation ) : $translation;
		};
		add_filter( 'gettext', $translate, 10, 3 );
		$translated_name  = __( 'customer_name', 'woocommerce-gateway-stripe' );
		$translated_email = __( 'customer_email', 'woocommerce-gateway-stripe' );

		$request          = [
			'amount'              => 1000,
			'currency'            => 'usd',
			'customer'            => 'cus_example',
			'description'         => 'Name: Jenny Rosen, Guest',
			'receipt_email'       => 'jenny.rosen@example.com',
			'shipping'            => [
				'name'    => 'Jenny Rosen',
				'phone'   => '+15555550123',
				'address' => [
					'line1'       => '510 Townsend St',
					'postal_code' => 'SW1A 1AA',
				],
			],
			'payment_method_data' => [
				'type'            => 'card',
				'billing_details' => [
					'name'  => 'Jenny Rosen',
					'email' => 'jenny.rosen@example.com',
				],
			],
			'mandate_data'        => [
				'customer_acceptance' => [
					'type'   => 'online',
					'online' => [ 'ip_address' => '203.0.113.7' ],
				],
			],
			'metadata'            => [
				'customer_name'   => 'Jenny Rosen',
				'customer_email'  => 'jenny.rosen@example.com',
				$translated_name  => 'Jenny Rosen',
				$translated_email => 'jenny.rosen@example.com',
				'order_id'        => '123',
			],
		];
		$expected_request = [
			'amount'              => 1000,
			'currency'            => 'usd',
			'customer'            => 'cus_example',
			'description'         => '[REDACTED]',
			'receipt_email'       => '[REDACTED]',
			'shipping'            => '[REDACTED]',
			'payment_method_data' => [
				'type'            => 'card',
				'billing_details' => '[REDACTED]',
			],
			'mandate_data'        => [
				'customer_acceptance' => [
					'type'   => 'online',
					'online' => [ 'ip_address' => '[REDACTED]' ],
				],
			],
			'metadata'            => [
				'customer_name'      => '[REDACTED]',
				'customer_email'     => '[REDACTED]',
				'nombre_del_cliente' => '[REDACTED]',
				'correo_del_cliente' => '[REDACTED]',
				'order_id'           => '123',
			],
		];

		$response_body     = (object) [
			'id'            => 'pi_example',
			'status'        => 'requires_payment_method',
			'amount'        => 1000,
			'currency'      => 'usd',
			'receipt_email' => 'jenny.rosen@example.com',
			'shipping'      => null,
			'customer'      => (object) [
				'id'          => 'cus_example',
				'name'        => 'Jenny Rosen',
				'email'       => 'jenny.rosen@example.com',
				'phone'       => '+15555550123',
				'description' => 'Name: Jenny Rosen, Guest',
				'address'     => (object) [ 'line1' => '510 Townsend St' ],
			],
			'metadata'      => (object) [
				'nombre_del_cliente' => 'Jenny Rosen',
				'order_id'           => '123',
			],
			'error'         => (object) [
				'type'           => 'card_error',
				'message'        => 'Your card was declined.',
				'payment_method' => (object) [
					'id'              => 'pm_example',
					'billing_details' => (object) [ 'name' => 'Jenny Rosen' ],
					'card'            => (object) [
						'brand'       => 'visa',
						'last4'       => '4242',
						'exp_month'   => 12,
						'exp_year'    => 2034,
						'fingerprint' => 'Xt5EWLLDS7FJjR1c',
					],
				],
			],
			'data'          => [
				(object) [
					'id'              => 'ch_example',
					'billing_details' => (object) [ 'email' => 'jenny.rosen@example.com' ],
				],
			],
		];
		$expected_response = [
			'id'            => 'pi_example',
			'status'        => 'requires_payment_method',
			'amount'        => 1000,
			'currency'      => 'usd',
			'receipt_email' => '[REDACTED]',
			'shipping'      => null,
			'customer'      => [
				'id'          => 'cus_example',
				'name'        => '[REDACTED]',
				'email'       => '[REDACTED]',
				'phone'       => '[REDACTED]',
				'description' => '[REDACTED]',
				'address'     => '[REDACTED]',
			],
			'metadata'      => [
				'nombre_del_cliente' => '[REDACTED]',
				'order_id'           => '123',
			],
			'error'         => [
				'type'           => 'card_error',
				'message'        => 'Your card was declined.',
				'payment_method' => [
					'id'              => 'pm_example',
					'billing_details' => '[REDACTED]',
					'card'            => [
						'brand'       => 'visa',
						'last4'       => '[REDACTED]',
						'exp_month'   => '[REDACTED]',
						'exp_year'    => '[REDACTED]',
						'fingerprint' => '[REDACTED]',
					],
				],
			],
			'data'          => [
				[
					'id'              => 'ch_example',
					'billing_details' => '[REDACTED]',
				],
			],
		];

		// A real HTTP response repeats the raw body inside the 'http_response' object.
		$raw_body                = $empty_body ? '' : wp_json_encode( $response_body );
		$requests_response       = new \WpOrg\Requests\Response();
		$requests_response->body = $raw_body;
		$requests_response->raw  = "HTTP/1.1 {$status}\r\n\r\n{$raw_body}";
		$http_response           = [
			'headers'       => new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( [ 'request-id' => 'req_example' ] ),
			'body'          => $raw_body,
			'response'      => [
				'code'    => $status,
				'message' => get_status_header_desc( $status ),
			],
			'cookies'       => [],
			'filename'      => null,
			'http_response' => new \WP_HTTP_Requests_Response( $requests_response ),
		];
		$expected_error_response = [
			'response' => $http_response['response'],
			'body'     => $empty_body ? null : $expected_response,
		];
		$is_failure              = 503 === $status || $empty_body;
		$sent_body               = null;
		$http_filter             = function ( $return_value, $parsed_args ) use ( $http_response, &$sent_body ) {
			$sent_body = $parsed_args['body'];
			return $http_response;
		};
		$logged                  = [];
		$logger                  = $this->createMock( WC_Logger::class );
		foreach ( [ 'debug', 'error' ] as $level ) {
			$logger->method( $level )->willReturnCallback(
				function ( $message, $context ) use ( &$logged, $level ) {
					$message                      = preg_replace( '/\A[a-f0-9-]+-\d{4,} /', '', $message );
					$logged[ "$level: $message" ] = $context;
				}
			);
		}
		WC_Stripe_Logger::$logger = $logger;
		add_filter( 'pre_http_request', $http_filter, 10, 2 );

		$result    = null;
		$exception = null;
		try {
			$result = 'retrieve' === $api_method
				? WC_Stripe_API::retrieve( $api )
				: WC_Stripe_API::request( $request, $api, 'POST', $with_headers );
		} catch ( WC_Stripe_Exception $e ) {
			$exception = $e;
		} finally {
			remove_filter( 'pre_http_request', $http_filter );
			remove_filter( 'gettext', $translate );
			WC_Stripe_Logger::$logger = null;
		}

		// Logged entries, limited to the request and response each one carries.
		$logged_request  = 'POST' === $method ? [ 'request' => $expected_request ] : [];
		$expected_logged = [];
		if ( 'yes' === $logging ) {
			$expected_logged[ "debug: Stripe API request: $method $api" ] = $logged_request;
		}
		if ( $is_failure ) {
			$expected_logged[ "error: Stripe API error: $method $api" ] = $logged_request + [ 'response' => $expected_error_response ];
		} elseif ( 401 === $status ) {
			$expected_logged[ "error: Stripe API error: $method $api returned a 401" ] = [ 'response' => $expected_response ];
		} elseif ( 'yes' === $logging ) {
			$expected_logged[ "debug: Stripe API response: $method $api" ] = [ 'response' => $expected_response ];
		}
		$this->assertSame( array_keys( $expected_logged ), array_keys( $logged ) );
		foreach ( $expected_logged as $entry => $expected_context ) {
			$this->assertSame( $expected_context, array_intersect_key( $logged[ $entry ], $expected_context ), $entry );
		}

		// Inspect the entire context, including any duplicate transport data.
		$output = print_r( $logged, true );
		foreach ( [ 'Jenny Rosen', 'jenny.rosen@example.com', '+15555550123', '510 Townsend St', 'SW1A 1AA', '203.0.113.7', 'Xt5EWLLDS7FJjR1c' ] as $personal_data ) {
			$this->assertStringNotContainsString( $personal_data, $output );
		}

		if ( 'POST' === $method ) {
			$this->assertSame( $request, $sent_body );
		}

		if ( $is_failure && 'POST' === $method ) {
			$this->assertInstanceOf( WC_Stripe_Exception::class, $exception );
			$this->assertSame( print_r( $http_response, true ), $exception->getMessage() );
			$this->assertSame(
				$empty_body
					? __( 'There was a problem sending a request to the Stripe API endpoint.', 'woocommerce-gateway-stripe' )
					: __( 'The Stripe API is temporarily unavailable. Please try again in a few minutes.', 'woocommerce-gateway-stripe' ),
				$exception->getLocalizedMessage()
			);
			return;
		}

		$this->assertNull( $exception );
		if ( $is_failure ) {
			$this->assertWPError( $result );
			$this->assertSame( 'stripe_api_outage', $result->get_error_code() );
		} elseif ( 401 === $status ) {
			$this->assertNull( $result );
		} elseif ( $with_headers ) {
			$this->assertEquals( $response_body, $result['body'] );
			$this->assertSame( $http_response['headers'], $result['headers'] );
		} else {
			$this->assertEquals( $response_body, $result );
		}
	}

	/**
	 * @dataProvider provide_filtered_card_requests
	 */
	public function test_logging_redacts_filtered_card_requests( array $card_request, array $redacted_card_request ) {
		$this->update_stripe_setting( 'logging', 'yes' );
		$request          = [ 'type' => 'card' ];
		$filtered_request = $request + $card_request;
		$request_filter   = function ( $body ) use ( $card_request ) {
			return $body + $card_request;
		};
		$logged_request   = null;
		$logger           = $this->createMock( WC_Logger::class );
		$logger->method( 'debug' )->willReturnCallback(
			function ( $message, $context ) use ( &$logged_request ) {
				if ( 1 === preg_match( '/\A[a-f0-9-]+-\d{4,} Stripe API request: POST payment_methods\z/', $message ) ) {
					$logged_request = $context['request'];
				}
			}
		);
		WC_Stripe_Logger::$logger = $logger;
		add_filter( 'wc_stripe_request_body', $request_filter );

		try {
			$captured = $this->capture_stripe_request(
				function () use ( $request ) {
					$this->assertSame( 'success', WC_Stripe_API::request( $request, 'payment_methods' ) );
				}
			);
		} finally {
			remove_filter( 'wc_stripe_request_body', $request_filter );
			WC_Stripe_Logger::$logger = null;
		}

		$this->assertSame( $request + $redacted_card_request, $logged_request );
		$this->assertSame( $filtered_request, $captured['args']['body'] );
	}

	public function test_logging_redacts_filtered_form_request_without_changing_http_body() {
		$this->update_stripe_setting( 'logging', 'yes' );
		$filtered_request = 'email=jenny%40example.com&billing_details%5Baddress%5D%5Bline1%5D=510+Townsend+St&card%5Bcvc%5D=123&amount=1000';
		$request_filter   = function () use ( $filtered_request ) {
			return $filtered_request;
		};
		$logged_request   = null;
		$logger           = $this->createMock( WC_Logger::class );
		$logger->method( 'debug' )->willReturnCallback(
			function ( $message, $context ) use ( &$logged_request ) {
				if ( 1 === preg_match( '/\A[a-f0-9-]+-\d{4,} Stripe API request: POST payment_methods\z/', $message ) ) {
					$logged_request = $context['request'];
				}
			}
		);
		WC_Stripe_Logger::$logger = $logger;
		add_filter( 'wc_stripe_request_body', $request_filter );

		try {
			$captured = $this->capture_stripe_request(
				function () {
					$this->assertSame( 'success', WC_Stripe_API::request( [], 'payment_methods' ) );
				}
			);
		} finally {
			remove_filter( 'wc_stripe_request_body', $request_filter );
			WC_Stripe_Logger::$logger = null;
		}

		$this->assertSame(
			'email=[REDACTED]&billing_details%5Baddress%5D%5Bline1%5D=[REDACTED]&card%5Bcvc%5D=[REDACTED]&amount=1000',
			$logged_request
		);
		$this->assertSame( $filtered_request, $captured['args']['body'] );
	}

	public function provide_filtered_card_requests() {
		$card          = [
			'number' => '4242424242424242',
			'cvc'    => '123',
		];
		$redacted_card = [
			'number' => '[REDACTED]',
			'cvc'    => '[REDACTED]',
		];

		return [
			'nested card'     => [
				[ 'card' => $card ],
				[ 'card' => $redacted_card ],
			],
			'deeper card'     => [
				[ 'payment_method_data' => [ 'card' => $card ] ],
				[ 'payment_method_data' => [ 'card' => $redacted_card ] ],
			],
			'bracket fields'  => [
				[
					'card[number]' => $card['number'],
					'card[cvc]'    => $card['cvc'],
				],
				[
					'card[number]' => '[REDACTED]',
					'card[cvc]'    => '[REDACTED]',
				],
			],
			'deeper brackets' => [
				[
					'payment_method_data[card][number]' => $card['number'],
					'payment_method_data[card][cvc]'    => $card['cvc'],
				],
				[
					'payment_method_data[card][number]' => '[REDACTED]',
					'payment_method_data[card][cvc]'    => '[REDACTED]',
				],
			],
			'mixed notation'  => [
				[ 'payment_method_data[card]' => $card ],
				[ 'payment_method_data[card]' => $redacted_card ],
			],
		];
	}

	public function provide_personal_data_logging_cases() {
		return [
			'request'                     => [ 'request', 200 ],
			'request with headers'        => [ 'request', 200, false, true ],
			'request, logging off'        => [ 'request', 200, false, false, 'no' ],
			'retrieval'                   => [ 'retrieve', 200 ],
			'unauthorized retrieval'      => [ 'retrieve', 401 ],
			'request outage'              => [ 'request', 503 ],
			'request outage, logging off' => [ 'request', 503, false, false, 'no' ],
			'retrieval outage'            => [ 'retrieve', 503 ],
			'request with empty response' => [ 'request', 200, true ],
		];
	}

	/**
	 * @dataProvider provide_outage_response_bodies
	 */
	public function test_outage_logging_preserves_response_body( string $method, string $raw_body, $expected_body, bool $truncated, int $status = 503 ) {
		$request                = [
			'email'  => 'jenny@example.com',
			'amount' => 1000,
		];
		$requests_response      = new \WpOrg\Requests\Response();
		$requests_response->raw = "HTTP/1.1 $status\r\n\r\n$raw_body";
		$response               = [
			'headers'       => [ 'request-id' => 'req_outage' ],
			'response'      => [
				'code'    => $status,
				'message' => get_status_header_desc( $status ),
			],
			'body'          => $raw_body,
			'cookies'       => [],
			'http_response' => new \WP_HTTP_Requests_Response( $requests_response ),
		];
		$original_response      = print_r( $response, true );
		$sent_body              = null;
		$http_filter            = function ( $preempt, $args ) use ( $response, &$sent_body ) {
			$sent_body = $args['body'];
			return $response;
		};
		$logged                 = null;
		$logger                 = $this->createMock( WC_Logger::class );
		$logger->expects( $this->once() )->method( 'error' )->willReturnCallback(
			function ( $message, $context ) use ( &$logged ) {
				$logged = $context;
			}
		);
		WC_Stripe_Logger::$logger = $logger;
		add_filter( 'pre_http_request', $http_filter, 10, 2 );

		$result    = null;
		$exception = null;
		try {
			$result = 'GET' === $method
				? WC_Stripe_API::retrieve( 'account' )
				: WC_Stripe_API::request( $request, 'account' );
		} catch ( WC_Stripe_Exception $e ) {
			$exception = $e;
		} finally {
			remove_filter( 'pre_http_request', $http_filter );
			WC_Stripe_Logger::$logger = null;
		}

		$expected_response = [
			'response' => $response['response'],
			'body'     => $expected_body,
		];
		if ( $truncated ) {
			$expected_response['body_truncated'] = true;
		}
		$this->assertSame( $expected_response, $logged['response'] );
		$this->assertSame( 'req_outage', $logged['stripe_request_id'] );
		$this->assertSame( $original_response, print_r( $response, true ) );
		$this->assertNotFalse( json_encode( $logged ) );

		if ( 'GET' === $method ) {
			$this->assertInstanceOf( WP_Error::class, $result );
			$this->assertSame( 'stripe_api_outage', $result->get_error_code() );
		} else {
			$this->assertInstanceOf( WC_Stripe_Exception::class, $exception );
			$this->assertSame( $original_response, $exception->getMessage() );
			$this->assertSame( $request, $sent_body );
			$this->assertSame(
				[
					'email'  => '[REDACTED]',
					'amount' => 1000,
				],
				$logged['request']
			);
		}
	}

	public function provide_outage_response_bodies(): array {
		$html  = '<html><body>Proxy firewall: upstream unavailable</body></html>';
		$cases = [
			'HTML outage'                => [ $html, $html, false ],
			'exact byte limit'           => [ str_repeat( 'x', 4096 ), str_repeat( 'x', 4096 ), false ],
			'truncated body'             => [ str_repeat( 'x', 4096 ) . 'y', str_repeat( 'x', 4096 ), true ],
			'truncated personal field'   => [ 'email=' . str_repeat( 'x', 4096 ), 'email=[REDACTED]', true ],
			'empty body'                 => [ '', null, false ],
			'JSON null'                  => [ 'null', null, false ],
			'JSON false'                 => [ 'false', false, false ],
			'JSON zero'                  => [ '0', 0, false ],
			'JSON empty string'          => [ '""', '', false ],
			'JSON object'                => [
				'{"email":"jenny@example.com","code":"api_error"}',
				[
					'email' => '[REDACTED]',
					'code'  => 'api_error',
				],
				false,
			],
			'JSON array'                 => [ '[{"email":"jenny@example.com"}]', [ [ 'email' => '[REDACTED]' ] ], false ],
			'JSON PayPal details'        => [
				'{"payment_method_details":{"type":"paypal","paypal":{"payer_email":"jenny@example.com","payer_name":"Jenny Rosen"}}}',
				[
					'payment_method_details' => [
						'type'   => 'paypal',
						'paypal' => [
							'payer_email' => '[REDACTED]',
							'payer_name'  => '[REDACTED]',
						],
					],
				],
				false,
			],
			'JSON beyond fallback limit' => [ '"' . str_repeat( 'x', 4097 ) . '"', str_repeat( 'x', 4097 ), false ],
			'internal server error'      => [ $html, $html, false, 500 ],
			'bad gateway'                => [ $html, $html, false, 502 ],
			'gateway timeout'            => [ $html, $html, false, 504 ],
		];
		$tests = [];
		foreach ( [ 'GET', 'POST' ] as $method ) {
			foreach ( $cases as $name => $case ) {
				$tests[ "$method $name" ] = array_merge( [ $method ], $case );
			}
		}
		return $tests;
	}

	/**
	 * @dataProvider provide_non_json_response_encodings
	 */
	public function test_outage_logging_scrubs_non_json_response_encoding( string $raw_body, string $expected_prefix, string $charset ) {
		update_option( 'blog_charset', $charset );
		$http_filter = function () use ( $raw_body ) {
			return [
				'response' => [ 'code' => 503 ],
				'body'     => $raw_body,
			];
		};
		$logger      = $this->createMock( WC_Logger::class );
		$logger->expects( $this->once() )->method( 'error' )->with(
			$this->anything(),
			$this->callback(
				function ( $context ) use ( $expected_prefix ) {
					$this->assertStringStartsWith( $expected_prefix, $context['response']['body'] );
					$this->assertSame( 1, preg_match( '//u', $context['response']['body'] ) );
					$this->assertNotFalse( json_encode( $context ) );
					return true;
				}
			)
		);
		WC_Stripe_Logger::$logger = $logger;
		add_filter( 'pre_http_request', $http_filter );
		try {
			WC_Stripe_API::retrieve( 'account' );
		} finally {
			remove_filter( 'pre_http_request', $http_filter );
			WC_Stripe_Logger::$logger = null;
		}
	}

	public function provide_non_json_response_encodings(): array {
		return [
			'split multibyte character' => [ str_repeat( 'x', 4095 ) . '€', str_repeat( 'x', 4095 ), 'UTF-8' ],
			'invalid UTF-8'             => [ "Proxy error: \xFF", 'Proxy error: ', 'UTF-8' ],
			'non-UTF-8 site'            => [ "Proxy error: \xFF", 'Proxy error: ', 'ISO-8859-1' ],
		];
	}

	/**
	 * Test WC_Stripe_API::log_error_response() as called from WC_Stripe_API::request() and WC_Stripe_API::retrieve().
	 *
	 * @param array|WP_Error $response     The mock response.
	 * @param string         $api          The API endpoint.
	 * @param string         $method       The HTTP method used for the request.
	 * @param array|null     $request_data The mock request data. Only used for POST requests.
	 * @dataProvider provide_test_log_error_response_tests
	 */
	public function test_log_error_response( $response, string $api, string $method, ?array $request_data = null ) {
		$expected_url = WC_Stripe_API::ENDPOINT . $api;

		$pre_http_filter = function ( $return_value, $parsed_args, $url ) use ( $response, $method, $expected_url ) {
			if ( $url !== $expected_url ) {
				return $return_value;
			}
			if ( ( $parsed_args['method'] ?? null ) !== $method ) {
				return $return_value;
			}

			return $response;
		};

		$mock_logger               = $this->createMock( \WC_Logger::class );
		\WC_Stripe_Logger::$logger = $mock_logger;

		$expected_data_keys = [
			'stripe_request_id',
			'response',
		];

		if ( 'POST' === $method ) {
			$expected_data_keys[] = 'idempotency_key';
			$expected_data_keys[] = 'request';
		}

		if (
			is_wp_error( $response ) &&
			'http_request_failed' === $response->get_error_code() &&
			// phpcs:ignore WordPress.WP.I18n.MissingArgDomain
			__( 'A valid URL was not provided.' ) === $response->get_error_message()
		) {
			$expected_data_keys[] = 'resolved_ip_address';
			$expected_data_keys[] = 'validation_details';
		}

		$expected_data_keys_callback = function ( $context ) use ( $expected_data_keys ) {
			$this->assertLessThanOrEqual( count( $context ), count( $expected_data_keys ) );
			foreach ( $expected_data_keys as $key ) {
				$this->assertArrayHasKey( $key, $context );
			}
			return true;
		};

		$mock_logger->expects( $this->once() )
			->method( 'error' )
			->with(
				$this->matchesRegularExpression( '/\A[a-f0-9-]+-\d{4,} ' . preg_quote( "Stripe API error: $method $api", '/' ) . '(?:; Possible DNS resolution problem for api\.stripe\.com)?\z/' ),
				$this->callback( $expected_data_keys_callback )
			);

		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );

		if ( 'GET' === $method ) {
			$result = WC_Stripe_API::retrieve( $api );
		} else {
			$caught_exception = null;
			try {
				$result = WC_Stripe_API::request( $request_data, $api, $method, false );
			} catch ( \WC_Stripe_Exception $stripe_exception ) {
				$caught_exception = $stripe_exception;
			}
		}

		// Clean up before we perform any assertions.
		remove_filter( 'pre_http_request', $pre_http_filter );
		\WC_Stripe_Logger::$logger = null;

		$is_outage = WC_Stripe_API_Outage_Status::is_outage_response( $response );

		if ( 'GET' === $method ) {
			$this->assertInstanceof( \WP_Error::class, $result );
			if ( $is_outage ) {
				$this->assertEquals( 'stripe_api_outage', $result->get_error_code() );
				$this->assertEquals( __( 'The Stripe API is temporarily unavailable. Please try again in a few minutes.', 'woocommerce-gateway-stripe' ), $result->get_error_message() );
			} else {
				$this->assertEquals( 'stripe_error', $result->get_error_code() );
				$this->assertEquals( __( 'There was a problem retrieving data from the Stripe API endpoint.', 'woocommerce-gateway-stripe' ), $result->get_error_message() );
			}
		} else {
			$this->assertInstanceof( \WC_Stripe_Exception::class, $caught_exception );
			$this->assertEquals( print_r( $response, true ), $caught_exception->getMessage() );
			if ( $is_outage ) {
				$this->assertEquals( __( 'The Stripe API is temporarily unavailable. Please try again in a few minutes.', 'woocommerce-gateway-stripe' ), $caught_exception->getLocalizedMessage() );
			} else {
				$this->assertEquals( __( 'There was a problem sending a request to the Stripe API endpoint.', 'woocommerce-gateway-stripe' ), $caught_exception->getLocalizedMessage() );
			}
		}
	}

	/**
	 * Data provider for {@see test_log_error_response()}.
	 *
	 * @return array
	 */
	public function provide_test_log_error_response_tests(): array {
		return [
			'generic error for GET account'                             => [
				'response' => new \WP_Error( 'mock_error', 'Mock Error' ),
				'api'      => 'account',
				'method'   => 'GET',
			],
			'generic error for POST account'                            => [
				'response'     => new \WP_Error( 'mock_error', 'Mock Error' ),
				'api'          => 'account',
				'method'       => 'POST',
				'request_data' => [ 'test' => 'test' ],
			],
			'general http_request_failed error for GET account'         => [
				'response' => new \WP_Error( 'http_request_failed', 'Mock Error' ),
				'api'      => 'account',
				'method'   => 'GET',
			],
			'general http_request_failed error for POST account'        => [
				'response'     => new \WP_Error( 'http_request_failed', 'Mock Error' ),
				'api'          => 'account',
				'method'       => 'POST',
				'request_data' => [ 'test' => 'test' ],
			],
			'URL validation http_request_failed error for GET account'  => [
				// phpcs:ignore WordPress.WP.I18n.MissingArgDomain
				'response' => new \WP_Error( 'http_request_failed', __( 'A valid URL was not provided.' ) ),
				'api'      => 'account',
				'method'   => 'GET',
			],
			'URL validation http_request_failed error for POST account' => [
				// phpcs:ignore WordPress.WP.I18n.MissingArgDomain
				'response'     => new \WP_Error( 'http_request_failed', __( 'A valid URL was not provided.' ) ),
				'api'          => 'account',
				'method'       => 'POST',
				'request_data' => [ 'test' => 'test' ],
			],
			'empty response body for GET account'                       => [
				'response' => [
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'body'     => '',
				],
				'api'      => 'account',
				'method'   => 'GET',
			],
			'empty response body for POST account'                      => [
				'response'     => [
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'body'     => '',
				],
				'api'          => 'account',
				'method'       => 'POST',
				'request_data' => [ 'test' => 'test' ],
			],
		];
	}

	public function provide_test_should_detach_payment_method_from_customer(): array {
		return [
			'test mode from non-admin context should detach'                                  => [
				'expected_return'        => true,
				'is_test_mode'           => true,
				'is_admin_request'       => false,
				'is_cron_request'        => false,
				'is_wc_sub_staging_site' => false,
			],
			'live mode from non-admin context should detach'                                  => [
				'expected_return'        => true,
				'is_test_mode'           => false,
				'is_admin_request'       => false,
				'is_cron_request'        => false,
				'is_wc_sub_staging_site' => false,
			],
			'test mode from admin context should detach'                                      => [
				'expected_return'        => true,
				'is_test_mode'           => true,
				'is_admin_request'       => true,
				'is_cron_request'        => false,
				'is_wc_sub_staging_site' => false,
			],
			'test mode from wp cron context should detach'                                    => [
				'expected_return'        => true,
				'is_test_mode'           => true,
				'is_admin_request'       => false,
				'is_cron_request'        => true,
				'is_wc_sub_staging_site' => false,
			],
			'live mode from admin context with no subscription staging site should detach'    => [
				'expected_return'        => true,
				'is_test_mode'           => false,
				'is_admin_request'       => true,
				'is_cron_request'        => false,
				'is_wc_sub_staging_site' => false,
			],
			'live mode from wp cron context with no subscription staging site should detach'  => [
				'expected_return'        => true,
				'is_test_mode'           => false,
				'is_admin_request'       => false,
				'is_cron_request'        => true,
				'is_wc_sub_staging_site' => false,
			],
			'live mode from admin context with subscription staging site should not detach'   => [
				'expected_return'        => false,
				'is_test_mode'           => false,
				'is_admin_request'       => true,
				'is_cron_request'        => false,
				'is_wc_sub_staging_site' => true,
			],
			'live mode from wp cron context with subscription staging site should not detach' => [
				'expected_return'        => false,
				'is_test_mode'           => false,
				'is_admin_request'       => false,
				'is_cron_request'        => true,
				'is_wc_sub_staging_site' => true,
			],
			// Ideally, we would test multiple environment types, but wp_get_environment_type() uses a
			// static variable that can't be modified between tests.
		];
	}

	/**
	 * @dataProvider provide_test_should_detach_payment_method_from_customer
	 */
	public function test_should_detach_payment_method_from_customer( bool $expected_return, bool $is_test_mode, bool $is_admin_request, bool $is_cron_request, bool $is_wc_sub_staging_site = false ) {
		$initial_test_mode = \WC_Stripe_Mode::is_test();

		$stripe_settings             = \WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['testmode'] = $is_test_mode ? 'yes' : 'no';
		\WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$initial_current_screen = null;
		$reset_current_screen   = false;

		if ( $is_admin_request ) {
			$initial_current_screen = $GLOBALS['current_screen'] ?? null;
			$reset_current_screen   = true;

			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$GLOBALS['current_screen'] = \WP_Screen::get( 'post.php' );
		}

		$cron_filter_return = $is_cron_request ? '__return_true' : '__return_false';
		add_filter( 'wp_doing_cron', $cron_filter_return, 10, 1 );

		require_once __DIR__ . '/helpers/class-wcs-staging.php';
		\WCS_Staging::set_is_duplicate_site( $is_wc_sub_staging_site );

		$result = \WC_Stripe_API::should_detach_payment_method_from_customer();

		// Reset the environment before running any assertions.
		if ( $reset_current_screen ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$GLOBALS['current_screen'] = $initial_current_screen;
		}

		if ( $initial_test_mode !== $is_test_mode ) {
			$stripe_settings             = \WC_Stripe_Helper::get_stripe_settings();
			$stripe_settings['testmode'] = $initial_test_mode ? 'yes' : 'no';
			\WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );
		}

		remove_filter( 'wp_doing_cron', $cron_filter_return, 10 );

		\WCS_Staging::set_is_duplicate_site( false );

		$this->assertEquals( $expected_return, $result );
	}

	/**
	 * Filter helper that returns a fixed wp_remote response.
	 *
	 * @param array|WP_Error $response The response to return.
	 * @return Closure
	 */
	private function return_response( $response ) {
		return function () use ( $response ) {
			return $response;
		};
	}

	/**
	 * A 5xx response from Stripe records an outage and surfaces a
	 * stripe_api_outage WP_Error from retrieve().
	 */
	public function test_retrieve_records_outage_on_5xx() {
		$response = [
			'response' => [
				'code'    => 503,
				'message' => 'Service Unavailable',
			],
			'headers'  => [],
			'body'     => '{"error":"service unavailable"}',
		];

		$filter = $this->return_response( $response );
		add_filter( 'pre_http_request', $filter );

		$result = WC_Stripe_API::retrieve( 'account' );

		remove_filter( 'pre_http_request', $filter );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertEquals( 'stripe_api_outage', $result->get_error_code() );
		$this->assertTrue( WC_Stripe_API_Outage_Status::is_in_outage() );
	}

	/**
	 * Tests that request() reports a response whose outcome is unknown with the inconclusive exception,
	 * so callers can retry with the same idempotency key.
	 *
	 * @dataProvider provide_inconclusive_responses
	 *
	 * @param array|\WP_Error $response The mocked HTTP response.
	 */
	public function test_request_throws_inconclusive_exception_when_the_outcome_is_unknown( $response ): void {
		$filter = $this->return_response( $response );
		add_filter( 'pre_http_request', $filter );

		try {
			$this->expectException( WC_Stripe_Inconclusive_Request_Exception::class );
			WC_Stripe_API::request( [ 'amount' => 100 ], 'payment_intents' );
		} finally {
			remove_filter( 'pre_http_request', $filter );
		}
	}

	/**
	 * Tests that an opted-in POST whose outcome is unknown is sent once more with the identical body and
	 * idempotency key, and that its second answer is returned.
	 *
	 * @dataProvider provide_resendable_responses
	 *
	 * @param array|\WP_Error $response The first HTTP response.
	 */
	public function test_request_resends_an_inconclusive_post_once_with_the_same_key( $response ): void {
		$sent     = [];
		$callback = function ( $preempt, $args ) use ( &$sent, $response ) {
			$sent[] = $args;

			return 1 === count( $sent ) ? $response : [
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'headers'  => [],
				'body'     => '{"id":"pi_123","object":"payment_intent"}',
			];
		};
		add_filter( 'pre_http_request', $callback, 10, 2 );

		try {
			$result = WC_Stripe_API::with_inconclusive_request_resend(
				function () {
					return WC_Stripe_API::request( [ 'amount' => 100 ], 'payment_intents' );
				}
			);
		} finally {
			remove_filter( 'pre_http_request', $callback, 10 );
		}

		$this->assertSame( 'pi_123', $result->id );
		$this->assertCount( 2, $sent );
		$this->assertNotEmpty( $sent[0]['headers']['Idempotency-Key'] );
		$this->assertSame( $sent[0]['headers']['Idempotency-Key'], $sent[1]['headers']['Idempotency-Key'] );
		$this->assertSame( $sent[0]['body'], $sent[1]['body'] );
	}

	/**
	 * Tests that a resend answered without the first request's outcome is reported as inconclusive, so
	 * the caller cannot retry with a new key. Stripe did answer, so an earlier outage flag is cleared.
	 *
	 * @dataProvider provide_resend_answers_without_an_outcome
	 *
	 * @param int    $code The HTTP status code of the second answer.
	 * @param string $body The body of the second answer.
	 */
	public function test_request_reports_a_resend_answered_without_an_outcome_as_inconclusive( int $code, string $body ): void {
		$sends    = 0;
		$callback = function () use ( &$sends, $code, $body ) {
			++$sends;

			if ( 1 === $sends ) {
				return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
			}

			return [
				'response' => [
					'code'    => $code,
					'message' => 'Error',
				],
				'headers'  => [],
				'body'     => $body,
			];
		};
		add_filter( 'pre_http_request', $callback );
		WC_Stripe_API_Outage_Status::record_outage();
		$caught = null;

		try {
			WC_Stripe_API::with_inconclusive_request_resend(
				function () {
					return WC_Stripe_API::request( [ 'amount' => 100 ], 'payment_intents' );
				}
			);
		} catch ( WC_Stripe_Exception $e ) {
			$caught = $e;
		} finally {
			remove_filter( 'pre_http_request', $callback );
			$in_outage = WC_Stripe_API_Outage_Status::is_in_outage();
			WC_Stripe_API_Outage_Status::record_success();
		}

		$this->assertInstanceOf( WC_Stripe_Inconclusive_Request_Exception::class, $caught );
		$this->assertSame( "Stripe API request POST payment_intents has no known outcome; the resend returned HTTP {$code}.", $caught->getMessage() );
		$this->assertSame( 2, $sends );
		$this->assertFalse( $in_outage );
	}

	/**
	 * Tests that the caller can stop a request right before it is sent.
	 *
	 * @dataProvider provide_can_send_answers
	 *
	 * @param bool[] $answers         Answers to whether the request may be sent, in order.
	 * @param int    $expected_sends  How many times the request should be sent.
	 * @param bool   $is_inconclusive Whether the outcome of the request is unknown.
	 */
	public function test_request_asks_the_caller_before_each_send( array $answers, int $expected_sends, bool $is_inconclusive ): void {
		$sends    = 0;
		$caught   = null;
		$callback = function () use ( &$sends ) {
			++$sends;
			return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		};
		$request  = function () {
			return WC_Stripe_API::request( [ 'amount' => 100 ], 'payment_intents' );
		};
		$can_send = function () use ( &$answers ) {
			return array_shift( $answers );
		};
		add_filter( 'pre_http_request', $callback );

		try {
			WC_Stripe_API::with_inconclusive_request_resend( $request, 0, $can_send );
		} catch ( WC_Stripe_Exception $e ) {
			$caught = $e;
		} finally {
			remove_filter( 'pre_http_request', $callback );
			WC_Stripe_API_Outage_Status::record_success();
		}

		$this->assertInstanceOf( WC_Stripe_Exception::class, $caught );
		$this->assertSame( $is_inconclusive, $caught instanceof WC_Stripe_Inconclusive_Request_Exception );
		$this->assertSame( $expected_sends, $sends );
		$this->assertSame( [], $answers );
	}

	/**
	 * Provides the caller's answers before each send.
	 *
	 * @return array<string, array{bool[], int, bool}>
	 */
	public function provide_can_send_answers(): array {
		return [
			'stopped before the first send' => [ [ false ], 0, false ],
			'stopped before the resend'     => [ [ true, false ], 1, true ],
			'never stopped'                 => [ [ true, true ], 2, true ],
		];
	}

	/**
	 * Tests that a proxy's error page stays out of the exception message, which some callers log or show.
	 */
	public function test_request_keeps_a_proxy_error_page_out_of_the_exception_message(): void {
		$filter = $this->return_response(
			[
				'response' => [
					'code'    => 520,
					'message' => 'Unknown Error',
				],
				'headers'  => [],
				'body'     => '<html>proxy error page</html>',
			]
		);
		add_filter( 'pre_http_request', $filter );

		try {
			$this->expectException( WC_Stripe_Inconclusive_Request_Exception::class );
			$this->expectExceptionMessageMatches( '/^Stripe API request POST payment_intents returned HTTP 520\.$/' );
			WC_Stripe_API::request( [ 'amount' => 100 ], 'payment_intents' );
		} finally {
			remove_filter( 'pre_http_request', $filter );
		}
	}

	/**
	 * Provides second answers that do not say what happened to the first request.
	 *
	 * @return array<string, array{int, string}>
	 */
	public function provide_resend_answers_without_an_outcome(): array {
		return [
			'first request still running'  => [ 409, '{"error":{"type":"idempotency_error","code":"idempotency_key_in_use","message":"There is currently another in-progress request using this Stripe-Idempotency-Key."}}' ],
			'request changed on resend'    => [ 400, '{"error":{"type":"idempotency_error","message":"Keys for idempotent requests can only be used with the same parameters they were first used with."}}' ],
			'rate limited'                 => [ 429, '{"error":{"type":"invalid_request_error","code":"rate_limit","message":"Too many requests."}}' ],
			'key revoked'                  => [ 401, '{"error":{"type":"invalid_request_error","message":"Invalid API Key provided."}}' ],
			'key lost its permission'      => [ 403, '{"error":{"type":"invalid_request_error","message":"The provided key does not have access."}}' ],
			'refused before the key check' => [ 400, '{"error":{"type":"invalid_request_error","code":"parameter_unknown","message":"Received unknown parameter."}}' ],
			'typed error with a 520'       => [ 520, '{"error":{"type":"api_error","message":"An unknown error occurred."}}' ],
		];
	}

	/**
	 * Tests that personal details in the first attempt's error are redacted when the resend is logged.
	 */
	public function test_request_redacts_the_first_error_when_logging_a_resend(): void {
		$sends    = 0;
		$callback = function () use ( &$sends ) {
			++$sends;

			return 1 === $sends ? new \WP_Error( 'http_request_failed', 'Failed: https://example.test/?email=jane%40example.test' ) : [
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'headers'  => [],
				'body'     => '{"id":"pi_123","object":"payment_intent"}',
			];
		};
		$logged   = [];
		$logger   = $this->createMock( WC_Logger::class );
		$logger->method( 'info' )->willReturnCallback(
			function ( $message, $context = [] ) use ( &$logged ) {
				$logged[] = $message . wp_json_encode( $context );
			}
		);
		add_filter( 'pre_http_request', $callback );
		add_filter( 'wc_stripe_logger_can_log', '__return_true' );
		WC_Stripe_Logger::$logger = $logger;

		try {
			WC_Stripe_API::with_inconclusive_request_resend(
				function () {
					return WC_Stripe_API::request( [ 'amount' => 100 ], 'payment_intents' );
				}
			);
		} finally {
			remove_filter( 'pre_http_request', $callback );
			remove_filter( 'wc_stripe_logger_can_log', '__return_true' );
			WC_Stripe_Logger::$logger = null;
		}

		$logged = implode( "\n", $logged );
		$this->assertStringContainsString( 'sending it once more', $logged );
		$this->assertStringContainsString( 'idempotency_key', $logged );
		$this->assertStringNotContainsString( 'jane', $logged );
	}

	/**
	 * Tests that an inconclusive request is not resent without the opt-in, that a GET is never resent,
	 * and that a second inconclusive answer still throws.
	 *
	 * @dataProvider provide_resend_limits
	 *
	 * @param bool   $opt_in         Whether the request runs inside with_inconclusive_request_resend().
	 * @param string $method         The HTTP method.
	 * @param int    $expected_sends How many times the request should be sent.
	 */
	public function test_request_resend_limits( bool $opt_in, string $method, int $expected_sends ): void {
		$sends    = 0;
		$callback = function () use ( &$sends ) {
			++$sends;

			return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		};
		add_filter( 'pre_http_request', $callback );

		$request = function () use ( $method ) {
			return WC_Stripe_API::request( [ 'amount' => 100 ], 'payment_intents', $method );
		};

		try {
			$this->expectException( WC_Stripe_Inconclusive_Request_Exception::class );
			$opt_in ? WC_Stripe_API::with_inconclusive_request_resend( $request ) : $request();
		} finally {
			remove_filter( 'pre_http_request', $callback );
			$this->assertSame( $expected_sends, $sends );
		}
	}

	/**
	 * Tests that a resend is sent only when it can finish by the caller's deadline.
	 *
	 * @dataProvider provide_resend_deadlines
	 *
	 * @param int $seconds_left   Seconds from now until the deadline.
	 * @param int $expected_sends How many times the request should be sent.
	 */
	public function test_request_resends_only_before_the_deadline( int $seconds_left, int $expected_sends ): void {
		$sends    = 0;
		$callback = function () use ( &$sends ) {
			++$sends;

			return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		};
		add_filter( 'pre_http_request', $callback );

		try {
			$this->expectException( WC_Stripe_Inconclusive_Request_Exception::class );
			WC_Stripe_API::with_inconclusive_request_resend(
				function () {
					return WC_Stripe_API::request( [ 'amount' => 100 ], 'payment_intents' );
				},
				time() + $seconds_left
			);
		} finally {
			remove_filter( 'pre_http_request', $callback );
			$this->assertSame( $expected_sends, $sends );
		}
	}

	/**
	 * Tests that a nested call keeps the earliest deadline.
	 *
	 * @dataProvider provide_nested_deadlines
	 *
	 * @param int $outer_seconds  Seconds until the outer deadline, or 0 for none.
	 * @param int $inner_seconds  Seconds until the inner deadline, or 0 for none.
	 * @param int $expected_sends How many times the nested request should be sent.
	 */
	public function test_nested_resend_keeps_the_earliest_deadline( int $outer_seconds, int $inner_seconds, int $expected_sends ): void {
		$sends    = 0;
		$callback = function () use ( &$sends ) {
			++$sends;

			return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		};
		add_filter( 'pre_http_request', $callback );

		try {
			$this->expectException( WC_Stripe_Inconclusive_Request_Exception::class );
			WC_Stripe_API::with_inconclusive_request_resend(
				function () use ( $inner_seconds ) {
					return WC_Stripe_API::with_inconclusive_request_resend(
						function () {
							return WC_Stripe_API::request( [ 'amount' => 100 ], 'payment_intents' );
						},
						$inner_seconds ? time() + $inner_seconds : 0
					);
				},
				$outer_seconds ? time() + $outer_seconds : 0
			);
		} finally {
			remove_filter( 'pre_http_request', $callback );
			$this->assertSame( $expected_sends, $sends );
		}
	}

	/**
	 * Tests that a nested call gives back the outer deadline, and that nothing is resent after the outer call.
	 *
	 * @dataProvider provide_nested_call_endings
	 *
	 * @param bool $inner_throws Whether the nested call ends with an exception.
	 */
	public function test_nested_resend_restores_the_outer_settings( bool $inner_throws ): void {
		$sends    = 0;
		$callback = function () use ( &$sends ) {
			++$sends;

			return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
		};
		$request  = function () use ( &$sends ): int {
			$sends = 0;
			try {
				WC_Stripe_API::request( [ 'amount' => 100 ], 'payment_intents' );
			} catch ( WC_Stripe_Inconclusive_Request_Exception $e ) {
				return $sends;
			}

			return 0;
		};
		add_filter( 'pre_http_request', $callback );

		try {
			$sends_in_outer_call = WC_Stripe_API::with_inconclusive_request_resend(
				function () use ( $request, $inner_throws ) {
					try {
						WC_Stripe_API::with_inconclusive_request_resend(
							function () use ( $inner_throws ) {
								if ( $inner_throws ) {
									throw new WC_Stripe_Exception( 'inner call failed' );
								}
							},
							time() + 60
						);
					} catch ( WC_Stripe_Exception $e ) {
						$this->assertTrue( $inner_throws );
					}

					return $request();
				},
				time() + 600
			);
			$sends_after         = $request();
		} finally {
			remove_filter( 'pre_http_request', $callback );
			WC_Stripe_API_Outage_Status::record_success();
		}

		$this->assertSame( 2, $sends_in_outer_call );
		$this->assertSame( 1, $sends_after );
	}

	/**
	 * Provides the ways a nested call can end.
	 *
	 * @return array<string, array{bool}>
	 */
	public function provide_nested_call_endings(): array {
		return [
			'returns' => [ false ],
			'throws'  => [ true ],
		];
	}

	/**
	 * Provides nested deadlines; the timeout leaves no room for a resend when 60 seconds are left.
	 *
	 * @return array<string, array{int, int, int}>
	 */
	public function provide_nested_deadlines(): array {
		return [
			'inner has no deadline'      => [ 60, 0, 1 ],
			'inner deadline is later'    => [ 60, 600, 1 ],
			'inner deadline is earlier'  => [ 600, 60, 1 ],
			'both leave room'            => [ 600, 500, 2 ],
			'only the inner has a limit' => [ 0, 60, 1 ],
		];
	}

	/**
	 * Provides deadlines with and without room for a resend.
	 *
	 * @return array<string, array{int, int}>
	 */
	public function provide_resend_deadlines(): array {
		return [
			'room for a resend'    => [ WC_Stripe_API::REQUEST_TIMEOUT + 60, 2 ],
			'no room for a resend' => [ WC_Stripe_API::REQUEST_TIMEOUT - 10, 1 ],
		];
	}

	/**
	 * Provides the cases where a request is sent once, or at most twice.
	 *
	 * @return array<string, array{bool, string, int}>
	 */
	public function provide_resend_limits(): array {
		return [
			'not opted in'                 => [ false, 'POST', 1 ],
			'GET is not resent'            => [ true, 'GET', 1 ],
			'second timeout is not resent' => [ true, 'POST', 2 ],
		];
	}

	/**
	 * Provides HTTP responses that leave the outcome of a Stripe request unknown.
	 *
	 * @return array<string, array{array|\WP_Error}>
	 */
	public function provide_inconclusive_responses(): array {
		return [
			'network failure' => [ new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) ],
			'5xx response'    => [
				[
					'response' => [
						'code'    => 500,
						'message' => 'Internal Server Error',
					],
					'headers'  => [],
					'body'     => '{"error":{"type":"api_error"}}',
				],
			],
			'empty body'      => [
				[
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'headers'  => [],
					'body'     => '',
				],
			],
			'proxy-only 5xx'  => [
				[
					'response' => [
						'code'    => 520,
						'message' => 'Web Server Returned an Unknown Error',
					],
					'headers'  => [],
					'body'     => '<html><body>520</body></html>',
				],
			],
		];
	}

	/**
	 * Provides inconclusive responses that Stripe did not store under the idempotency key, so a resend can learn the outcome.
	 *
	 * @return array<string, array{array|\WP_Error}>
	 */
	public function provide_resendable_responses(): array {
		$responses = $this->provide_inconclusive_responses();
		unset( $responses['5xx response'] );

		$responses['5xx from a gateway'] = [
			[
				'response' => [
					'code'    => 502,
					'message' => 'Bad Gateway',
				],
				'headers'  => [],
				'body'     => '<html><body>502 Bad Gateway</body></html>',
			],
		];

		$responses['5xx from a gateway with its own JSON error'] = [
			[
				'response' => [
					'code'    => 502,
					'message' => 'Bad Gateway',
				],
				'headers'  => [],
				'body'     => '{"error":"Bad Gateway"}',
			],
		];

		return array_merge( $responses, $this->provide_unreadable_responses() );
	}

	/**
	 * Provides answers that are not a JSON object, so they did not come from Stripe or were cut off.
	 *
	 * @return array<string, array{array}>
	 */
	public function provide_unreadable_responses(): array {
		$responses = [];
		foreach (
			[
				'HTML page with a 200' => [ 200, '<html><body>Please wait</body></html>' ],
				'cut-off JSON'         => [ 200, '{"id":"pi_123","object":"paym' ],
				'HTML page with a 403' => [ 403, '<html><body>Blocked</body></html>' ],
			] as $name => [ $code, $body ]
		) {
			$responses[ $name ] = [
				[
					'response' => [
						'code'    => $code,
						'message' => '',
					],
					'headers'  => [],
					'body'     => $body,
				],
			];
		}

		return $responses;
	}

	/**
	 * Tests that an unreadable answer to the resend is reported as unknown, and that callers that did not
	 * ask for a resend still get the decoded body.
	 *
	 * @dataProvider provide_unreadable_responses
	 *
	 * @param array $response The mocked HTTP response.
	 */
	public function test_unreadable_answer_is_unknown_only_inside_a_resend( array $response ): void {
		$sends    = 0;
		$callback = function () use ( &$sends, $response ) {
			++$sends;

			return $response;
		};
		$request  = function () {
			return WC_Stripe_API::request( [ 'amount' => 100 ], 'payment_intents' );
		};
		$caught   = null;
		add_filter( 'pre_http_request', $callback );

		try {
			$this->assertNull( $request() );
			$this->assertSame( 1, $sends );
			WC_Stripe_API::with_inconclusive_request_resend( $request );
		} catch ( WC_Stripe_Exception $e ) {
			$caught = $e;
		} finally {
			remove_filter( 'pre_http_request', $callback );
		}

		$this->assertInstanceOf( WC_Stripe_Inconclusive_Request_Exception::class, $caught );
		$this->assertSame( 3, $sends );
	}

	/**
	 * Tests that a card decline after a timeout is a final answer.
	 */
	public function test_card_decline_after_a_resend_is_returned(): void {
		$sends    = 0;
		$callback = function () use ( &$sends ) {
			++$sends;

			return 1 === $sends ? new \WP_Error( 'http_request_failed', 'Operation timed out' ) : [
				'response' => [
					'code'    => 402,
					'message' => 'Payment Required',
				],
				'headers'  => [],
				'body'     => '{"error":{"type":"card_error","code":"card_declined"}}',
			];
		};
		add_filter( 'pre_http_request', $callback );

		try {
			$result = WC_Stripe_API::with_inconclusive_request_resend(
				function () {
					return WC_Stripe_API::request( [ 'amount' => 100 ], 'payment_intents' );
				}
			);
		} finally {
			remove_filter( 'pre_http_request', $callback );
		}

		$this->assertSame( 'card_declined', $result->error->code );
		$this->assertSame( 2, $sends );
	}

	/**
	 * Tests that a 5xx carrying a Stripe error body is not resent: Stripe stores that answer under the
	 * idempotency key and would return it again. It is still reported as inconclusive.
	 *
	 * @testWith [500]
	 *           [520]
	 *
	 * @param int $code The HTTP status code.
	 */
	public function test_request_does_not_resend_a_5xx_that_stripe_stored( int $code ): void {
		$sends    = 0;
		$callback = function () use ( &$sends, $code ) {
			++$sends;

			return [
				'response' => [
					'code'    => $code,
					'message' => 'Internal Server Error',
				],
				'headers'  => [],
				'body'     => '{"error":{"type":"api_error","message":"An unknown error occurred"}}',
			];
		};
		add_filter( 'pre_http_request', $callback );

		try {
			$this->expectException( WC_Stripe_Inconclusive_Request_Exception::class );
			WC_Stripe_API::with_inconclusive_request_resend(
				function () {
					return WC_Stripe_API::request( [ 'amount' => 100 ], 'payment_intents' );
				}
			);
		} finally {
			remove_filter( 'pre_http_request', $callback );
			$this->assertSame( 1, $sends );
		}
	}

	/**
	 * A network failure (WP_Error from wp_remote_*) records an outage.
	 */
	public function test_retrieve_records_outage_on_network_error() {
		$filter = $this->return_response( new \WP_Error( 'http_request_failed', 'Connection refused' ) );
		add_filter( 'pre_http_request', $filter );

		$result = WC_Stripe_API::retrieve( 'account' );

		remove_filter( 'pre_http_request', $filter );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertEquals( 'stripe_api_outage', $result->get_error_code() );
		$this->assertTrue( WC_Stripe_API_Outage_Status::is_in_outage() );
	}

	/**
	 * A successful response clears any prior outage flag.
	 */
	public function test_retrieve_clears_outage_on_success() {
		WC_Stripe_API_Outage_Status::record_outage();
		$this->assertTrue( WC_Stripe_API_Outage_Status::is_in_outage() );

		$filter = $this->return_response(
			[
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'headers'  => [],
				'body'     => '{"id":"acct_123"}',
			]
		);
		add_filter( 'pre_http_request', $filter );

		WC_Stripe_API::retrieve( 'account' );

		remove_filter( 'pre_http_request', $filter );

		$this->assertFalse( WC_Stripe_API_Outage_Status::is_in_outage() );
	}

	/**
	 * A 4xx response is NOT an outage — Stripe is alive, just rejecting us.
	 * The transient should be cleared.
	 */
	public function test_retrieve_4xx_is_not_outage() {
		WC_Stripe_API_Outage_Status::record_outage();

		$filter = $this->return_response(
			[
				'response' => [
					'code'    => 400,
					'message' => 'Bad Request',
				],
				'headers'  => [],
				'body'     => '{"error":{"message":"bad request"}}',
			]
		);
		add_filter( 'pre_http_request', $filter );

		WC_Stripe_API::retrieve( 'account' );

		remove_filter( 'pre_http_request', $filter );

		$this->assertFalse( WC_Stripe_API_Outage_Status::is_in_outage() );
	}

	/**
	 * request() throws a WC_Stripe_Exception with the outage-specific
	 * localized message when Stripe responds with 5xx.
	 */
	public function test_request_throws_outage_exception_on_5xx() {
		$response = [
			'response' => [
				'code'    => 502,
				'message' => 'Bad Gateway',
			],
			'headers'  => [],
			'body'     => '{"error":"bad gateway"}',
		];

		$filter = $this->return_response( $response );
		add_filter( 'pre_http_request', $filter );

		$caught = null;
		try {
			WC_Stripe_API::request(
				[
					'amount'   => 100,
					'metadata' => [ 'order_id' => 1 ],
				],
				'charges',
				'POST',
				false
			);
		} catch ( \WC_Stripe_Exception $e ) {
			$caught = $e;
		}

		remove_filter( 'pre_http_request', $filter );

		$this->assertInstanceOf( \WC_Stripe_Exception::class, $caught );
		$this->assertEquals(
			__( 'The Stripe API is temporarily unavailable. Please try again in a few minutes.', 'woocommerce-gateway-stripe' ),
			$caught->getLocalizedMessage()
		);
		$this->assertTrue( WC_Stripe_API_Outage_Status::is_in_outage() );
	}

	/**
	 * A level3 rejection is cached account-wide (3-month transient) as before, EXCEPT when
	 * the request itself declares only non-level3 payment method types — there the rejection
	 * reflects that one request, and caching it would disable level3 for card payments too.
	 * The payment must go through either way, via the retry without level3.
	 *
	 * @param string[]|null $request_types    The payment_method_types the request carries, or null for none.
	 * @param string        $order_meta_type  The Stripe UPE payment type stored on the order, or '' for none.
	 * @param bool          $expect_transient Whether the rejection should set the account-wide transient.
	 * @dataProvider provide_test_request_with_level3_data_rejection_transient
	 */
	public function test_request_with_level3_data_skips_rejection_caching_for_non_level3_requests( $request_types, $order_meta_type, $expect_transient ) {
		// The level3 gate only applies to US-based stores.
		update_option( 'woocommerce_default_country', 'US:CA' );
		delete_transient( 'wc_stripe_level3_not_allowed' );

		$order = WC_Helper_Order::create_order();
		if ( '' !== $order_meta_type ) {
			WC_Stripe_Order_Helper::get_instance()->update_stripe_upe_payment_type( $order, $order_meta_type );
			$order->save_meta_data();
		}

		$request = [ 'amount' => 100 ];
		if ( null !== $request_types ) {
			$request['payment_method_types'] = $request_types;
		}

		$bodies_seen = [];
		$mock        = function ( $preempt, $parsed_args ) use ( &$bodies_seen ) {
			$bodies_seen[] = $parsed_args['body'];

			$body = isset( $parsed_args['body']['level3'] )
				? '{"error":{"code":"parameter_unknown","param":"level3","type":"invalid_request_error","message":"Received unknown parameter: level3"}}'
				: '{"id":"pi_mock"}';

			return [
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => $body,
			];
		};
		add_filter( 'pre_http_request', $mock, 10, 2 );

		$result = WC_Stripe_API::request_with_level3_data( $request, 'payment_intents', [ 'merchant_reference' => (string) $order->get_id() ], $order );

		remove_filter( 'pre_http_request', $mock, 10 );

		// The rejection must always trigger a retry without level3 so the payment goes through.
		$this->assertCount( 2, $bodies_seen );
		$this->assertArrayHasKey( 'level3', $bodies_seen[0] );
		$this->assertArrayNotHasKey( 'level3', $bodies_seen[1] );
		$this->assertSame( 'pi_mock', $result->id );

		$this->assertSame( $expect_transient, (bool) get_transient( 'wc_stripe_level3_not_allowed' ) );
	}

	/**
	 * Provider for {@see test_request_with_level3_data_skips_rejection_caching_for_non_level3_requests()}.
	 *
	 * Only combinations where the meta gate attaches level3 (card or absent meta) can reach
	 * the rejection.
	 *
	 * @return array
	 */
	public function provide_test_request_with_level3_data_rejection_transient() {
		return [
			'card request caches the rejection'          => [ [ WC_Stripe_Payment_Methods::CARD ], '', true ],
			'mixed types with card cache the rejection'  => [ [ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::KLARNA ], '', true ],
			'card meta caches the rejection'             => [ null, WC_Stripe_Payment_Methods::CARD, true ],
			// No declared types: ambiguous rejection keeps the pre-existing caching behavior.
			'no declared types cache the rejection'      => [ null, '', true ],
			'empty declared types cache the rejection'   => [ [], '', true ],
			'card-present request caches the rejection'  => [ [ WC_Stripe_Payment_Methods::CARD_PRESENT ], '', true ],
			// The fix: a mismatched flow that sent level3 for a request Stripe knows is
			// non-card must not disable level3 account-wide.
			'non-card request does not cache'            => [ [ WC_Stripe_Payment_Methods::SEPA_DEBIT ], '', false ],
			'non-card request with card meta skips too'  => [ [ WC_Stripe_Payment_Methods::AMAZON_PAY ], WC_Stripe_Payment_Methods::CARD, false ],
			// Filters run on the request before this point: unexpected non-string entries must
			// not count as declared types, so the rejection stays ambiguous and caches.
			'malformed types count as no declared types' => [ [ null, [ 'nested' ] ], '', true ],
		];
	}

	/**
	 * @param string   $testmode              The store's testmode setting.
	 * @param string[] $oauth_connected_modes The modes ('test' and/or 'live') connected via OAuth.
	 * @param string   $method                The HTTP method.
	 * @param string   $api                   The Stripe API endpoint.
	 * @param bool     $expect_stripped       Whether the fee fields should be removed from the sent body.
	 * @dataProvider provide_platform_fee_field_stripping_cases
	 */
	public function test_request_strips_platform_fee_fields( string $testmode, array $oauth_connected_modes, string $method, string $api, bool $expect_stripped ) {
		$this->update_stripe_setting( 'testmode', $testmode );
		$this->mock_oauth_connected_modes( $oauth_connected_modes );

		$non_fee_fields = [
			'amount'   => 1000,
			'currency' => 'usd',
			'metadata' => [ 'order_id' => '123' ],
		];
		$request        = array_merge(
			$non_fee_fields,
			[
				'application_fee_amount' => 100,
				'application_fee'        => 100,
			]
		);

		$captured = $this->capture_stripe_request(
			function () use ( $request, $api, $method ) {
				WC_Stripe_API::request( $request, $api, $method );
			}
		);

		$this->assertSame( $expect_stripped ? $non_fee_fields : $request, $captured['args']['body'] );
	}

	/**
	 * Provider for {@see test_request_strips_platform_fee_fields()}.
	 *
	 * @return array
	 */
	public function provide_platform_fee_field_stripping_cases(): array {
		return [
			'create intent, OAuth in test mode'  => [ 'yes', [ 'test' ], 'POST', 'payment_intents', true ],
			'update intent, OAuth in test mode'  => [ 'yes', [ 'test' ], 'POST', 'payment_intents/pi_123', true ],
			'confirm intent, OAuth in test mode' => [ 'yes', [ 'test' ], 'POST', 'payment_intents/pi_123/confirm', true ],
			'capture intent, OAuth in test mode' => [ 'yes', [ 'test' ], 'POST', 'payment_intents/pi_123/capture', true ],
			'create intent, OAuth in live mode'  => [ 'no', [ 'live' ], 'POST', 'payment_intents', true ],
			// The OAuth check must follow the store's active mode, not whichever mode happens to be OAuth-connected.
			'test mode, OAuth only in live mode' => [ 'yes', [ 'live' ], 'POST', 'payment_intents', false ],
			'live mode, OAuth only in test mode' => [ 'no', [ 'test' ], 'POST', 'payment_intents', false ],
			'not connected via OAuth'            => [ 'yes', [], 'POST', 'payment_intents', false ],
			'non-POST payment intent request'    => [ 'yes', [ 'test', 'live' ], 'GET', 'payment_intents/pi_123', false ],
			'setup intent request'               => [ 'yes', [ 'test', 'live' ], 'POST', 'setup_intents', false ],
			'charge request'                     => [ 'yes', [ 'test', 'live' ], 'POST', 'charges', false ],
		];
	}

	/**
	 * The plugin never sets fee fields itself, so they arrive through callers or the request body
	 * filters; stripping has to run after those filters or filter-added fields would reach Stripe.
	 */
	public function test_request_strips_platform_fee_fields_added_by_request_body_filter() {
		$this->mock_oauth_connected_modes( [ 'test' ] );

		$add_fee_field = function ( $request ) {
			$request['application_fee_amount'] = 250;
			return $request;
		};
		add_filter( 'wc_stripe_request_body', $add_fee_field );

		try {
			$captured = $this->capture_stripe_request(
				function () {
					WC_Stripe_API::request( [ 'amount' => 1000 ], 'payment_intents' );
				}
			);
		} finally {
			remove_filter( 'wc_stripe_request_body', $add_fee_field );
		}

		$this->assertSame( [ 'amount' => 1000 ], $captured['args']['body'] );
	}

	/**
	 * Without a Connect instance the OAuth state is unknown, so the request must be sent as-is
	 * rather than fataling.
	 */
	public function test_request_leaves_platform_fee_fields_when_connect_is_unavailable() {
		woocommerce_gateway_stripe()->connect = null;

		$request = [
			'amount'                 => 1000,
			'application_fee_amount' => 100,
		];

		$captured = $this->capture_stripe_request(
			function () use ( $request ) {
				WC_Stripe_API::request( $request, 'payment_intents' );
			}
		);

		$this->assertSame( $request, $captured['args']['body'] );
	}

	/**
	 * @param array    $fee_fields              The fee fields included in the request.
	 * @param string[] $expected_removed_fields The fields expected in the warning context.
	 * @dataProvider provide_platform_fee_field_warning_cases
	 */
	public function test_request_logs_warning_listing_removed_platform_fee_fields( array $fee_fields, array $expected_removed_fields ) {
		$this->update_stripe_setting( 'logging', 'yes' );
		$this->mock_oauth_connected_modes( [ 'test' ] );

		$mock_logger              = $this->createMock( WC_Logger::class );
		WC_Stripe_Logger::$logger = $mock_logger;
		$mock_logger->expects( $this->once() )
			->method( 'warning' )
			->with(
				$this->matchesRegularExpression( '/\A[a-f0-9-]+-\d{4,} Platform fee fields removed from Stripe API request\z/' ),
				$this->callback(
					function ( $context ) use ( $expected_removed_fields ) {
						$this->assertSame( 'payment_intents/pi_123', $context['api'] ?? null );
						$this->assertSame( 'POST', $context['method'] ?? null );
						$this->assertSame( $expected_removed_fields, $context['removed_fields'] ?? null );
						return true;
					}
				)
			);

		$captured = $this->capture_stripe_request(
			function () use ( $fee_fields ) {
				WC_Stripe_API::request( array_merge( [ 'amount' => 1000 ], $fee_fields ), 'payment_intents/pi_123' );
			}
		);

		$this->assertSame( [ 'amount' => 1000 ], $captured['args']['body'] );
	}

	/**
	 * Provider for {@see test_request_logs_warning_listing_removed_platform_fee_fields()}.
	 *
	 * @return array
	 */
	public function provide_platform_fee_field_warning_cases(): array {
		return [
			'both fee fields'             => [
				[
					'application_fee_amount' => 100,
					'application_fee'        => 100,
				],
				[ 'application_fee_amount', 'application_fee' ],
			],
			'only application_fee_amount' => [ [ 'application_fee_amount' => 100 ], [ 'application_fee_amount' ] ],
			'only application_fee'        => [ [ 'application_fee' => 100 ], [ 'application_fee' ] ],
			// A falsy fee is still a fee field and must not slip past the presence check.
			'zero application_fee_amount' => [ [ 'application_fee_amount' => 0 ], [ 'application_fee_amount' ] ],
		];
	}

	/**
	 * OAuth-connected stores send payment intent requests constantly, so only requests that actually
	 * carried fee fields should produce a warning.
	 */
	public function test_request_does_not_log_warning_when_no_platform_fee_fields_are_present() {
		$this->update_stripe_setting( 'logging', 'yes' );
		$this->mock_oauth_connected_modes( [ 'test' ] );

		$mock_logger              = $this->createMock( WC_Logger::class );
		WC_Stripe_Logger::$logger = $mock_logger;
		$mock_logger->expects( $this->never() )->method( 'warning' );

		$this->capture_stripe_request(
			function () {
				WC_Stripe_API::request( [ 'amount' => 1000 ], 'payment_intents' );
			}
		);
	}

	/**
	 * Replaces the Stripe Connect instance with one that reports an OAuth connection only for the given modes.
	 *
	 * @param string[] $oauth_connected_modes The modes ('test' and/or 'live') connected via OAuth.
	 */
	private function mock_oauth_connected_modes( array $oauth_connected_modes ): void {
		$connect_mock = $this->createPartialMock( WC_Stripe_Connect::class, [ 'is_connected_via_oauth' ] );
		$connect_mock->method( 'is_connected_via_oauth' )
			->willReturnCallback(
				function ( $mode ) use ( $oauth_connected_modes ) {
					return in_array( $mode, $oauth_connected_modes, true );
				}
			);

		woocommerce_gateway_stripe()->connect = $connect_mock;
	}

	/**
	 * @param string $key   The setting key.
	 * @param string $value The setting value.
	 */
	private function update_stripe_setting( string $key, string $value ): void {
		$stripe_settings         = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings[ $key ] = $value;
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );
	}
}
