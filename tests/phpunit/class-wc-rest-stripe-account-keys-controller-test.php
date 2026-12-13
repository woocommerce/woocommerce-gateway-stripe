<?php

/**
 * These tests make assertions against class WC_REST_Stripe_Account_Keys_Controller.
 *
 * @package WooCommerce/Stripe/WC_REST_Stripe_Account_Keys_Controller
 *
 * WC_REST_Stripe_Account_Keys_Controller unit tests.
 */
class WC_REST_Stripe_Account_Keys_Controller_Test extends WC_Mock_Stripe_API_Unit_Test_Case {
	use WC_Stripe_Tracks_Capture_Trait;

	/**
	 * Tested REST route.
	 */
	const ROUTE = '/wc/v3/wc_stripe/account_keys';

	/**
	 * The system under test.
	 *
	 * @var WC_REST_Stripe_Account_Keys_Controller
	 */
	private $controller;

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		parent::set_up();

		// Set the user so that we can pass the authentication.
		wp_set_current_user( 1 );

		// Setup existing keys
		$settings                         = WC_Stripe_Helper::get_stripe_settings();
		$settings['publishable_key']      = 'original-live-key-9999';
		$settings['secret_key']           = '';
		$settings['test_publishable_key'] = 'original-test-key-9999';
		$settings['test_secret_key']      = '';
		WC_Stripe_Helper::update_main_stripe_settings( $settings );

		$mock_account = $this->getMockBuilder( WC_Stripe_Account::class )
							->disableOriginalConstructor()
							->getMock();

		$this->controller = new WC_REST_Stripe_Account_Keys_Controller( $mock_account );
		$this->mock_payment_method_configurations(
			[
				WC_Stripe_Payment_Methods::CARD,
				WC_Stripe_Payment_Methods::LINK,
			]
		);
	}

	/** @dataProvider provide_first_key_pmc_states */
	public function test_first_keys_preserve_pmc_preference( string $pmc ): void {
		PMC_Test_Helper::enable_confirmation_flow();
		$settings = WC_Stripe_Helper::get_stripe_settings();
		foreach ( [ 'publishable_key', 'secret_key', 'test_publishable_key', 'test_secret_key' ] as $key ) {
			$settings[ $key ] = '';
		}
		$settings['pmc_enabled'] = $pmc;
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_param( 'test_publishable_key', 'pk_test_new' );
		$request->set_param( 'test_secret_key', 'sk_test_new' );
		$this->stripe_api->expects( $this->never() )->method( 'update_payment_method_configurations' );
		$this->controller->set_account_keys( $request );
		$this->assertSame( $pmc, WC_Stripe_Helper::get_stripe_settings()['pmc_enabled'] );
	}

	public function provide_first_key_pmc_states(): array {
		return [
			'fresh'        => [ 'yes' ],
			'disconnected' => [ 'no' ],
		];
	}

	public function test_get_account_keys_returns_status_code_200() {
		$request = new WP_REST_Request( 'GET', self::ROUTE );

		$response = $this->controller->get_account_keys( $request );
		$expected = [
			'test_publishable_key' => 'original-t**************************************************99',
			'test_secret_key'      => '',
			'test_webhook_secret'  => '',
			'publishable_key'      => 'original-l**************************************************99',
			'secret_key'           => '',
			'webhook_secret'       => '',
		];

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( $expected, $response->get_data() );
	}

	/**
	 * Test as if the user update publishable_keys, secret_key, webhook
	 */
	public function test_adding_keys_returns_status_code_200() {
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_param( 'publishable_key', 'pk_live-key-12345' );
		$request->set_param( 'secret_key', 'sk_live_secret-key-12345' );
		$request->set_param( 'webhook_secret', 'webhook-secret-12345' );

		$response = $this->controller->set_account_keys( $request );

		$this->assertEquals( 200, $response->get_status() );

		$settings = WC_Stripe_Helper::get_stripe_settings();

		$this->assertEquals( 'pk_live-key-12345', $settings['publishable_key'] );
		$this->assertEquals( 'sk_live_secret-key-12345', $settings['secret_key'] );
		$this->assertEquals( 'webhook-secret-12345', $settings['webhook_secret'] );

		// Other settings do not change and do not get erased.
		$this->assertEquals( 'original-test-key-9999', $settings['test_publishable_key'] );
	}

	/**
	 * Test as if the user update test publishable_keys, secret_key, webhook
	 */
	public function test_adding_test_keys_returns_status_code_200() {
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_param( 'test_publishable_key', 'pk_test-live-key-12345' );
		$request->set_param( 'test_secret_key', 'sk_test-secret-key-12345' );
		$request->set_param( 'test_webhook_secret', 'test-webhook-secret-12345' );

		$response = $this->controller->set_account_keys( $request );

		$this->assertEquals( 200, $response->get_status() );

		$settings = WC_Stripe_Helper::get_stripe_settings();

		$this->assertEquals( 'pk_test-live-key-12345', $settings['test_publishable_key'] );
		$this->assertEquals( 'sk_test-secret-key-12345', $settings['test_secret_key'] );
		$this->assertEquals( 'test-webhook-secret-12345', $settings['test_webhook_secret'] );

		// Other settings do not change and do not get erased.
		$this->assertEquals( 'original-live-key-9999', $settings['publishable_key'] );
	}

	/**
	 * A successful HTTP response alone does not mean the manual keys connected an account.
	 *
	 * @param string      $mode           Saved checkout mode.
	 * @param array       $account_data   Account lookup result after saving keys.
	 * @param bool        $disconnect     Whether the request removes all keys.
	 * @param array|false $expected_modes Outstanding warning, or false when dismissed.
	 * @dataProvider provide_manual_reconnection_revocation_warnings
	 */
	public function test_manual_reconnection_clears_revocation_warning_only_on_success( $mode, $account_data, $disconnect, $expected_modes ) {
		$settings             = WC_Stripe_Helper::get_stripe_settings();
		$settings['testmode'] = 'test' === $mode ? 'yes' : 'no';
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		$account = $this->getMockBuilder( WC_Stripe_Account::class )->disableOriginalConstructor()->getMock();
		$account->method( 'get_cached_account_data' )->willReturn( $account_data );
		$controller = new WC_REST_Stripe_Account_Keys_Controller( $account );
		$request    = new WP_REST_Request( 'POST', self::ROUTE );
		foreach ( [ 'publishable_key', 'secret_key', 'test_publishable_key', 'test_secret_key' ] as $key ) {
			$request->set_param( $key, '' );
		}
		if ( ! $disconnect ) {
			$prefix = 'test' === $mode ? 'test_' : '';
			$request->set_param( $prefix . 'publishable_key', 'pk_' . $mode . '_reconnected' );
			$request->set_param( $prefix . 'secret_key', 'sk_' . $mode . '_reconnected' );
		}

		update_option( 'wc_stripe_oauth_deauthorization_failed_modes', [ 'live', 'test' ] );
		try {
			$response = $controller->set_account_keys( $request );

			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( $account_data, $response->get_data() );
			$this->assertSame( $expected_modes, get_option( 'wc_stripe_oauth_deauthorization_failed_modes' ) );
		} finally {
			delete_option( 'wc_stripe_oauth_deauthorization_failed_modes' );
		}
	}

	public function provide_manual_reconnection_revocation_warnings() {
		return [
			'live connection succeeds'   => [ 'live', [ 'id' => 'acct_reconnected' ], false, false ],
			'test connection succeeds'   => [ 'test', [ 'id' => 'acct_reconnected' ], false, false ],
			'live connection fails'      => [ 'live', [], false, [ 'live', 'test' ] ],
			'test connection fails'      => [ 'test', [], false, [ 'live', 'test' ] ],
			'disconnect retains warning' => [ 'live', [ 'id' => 'acct_previous' ], true, [ 'live', 'test' ] ],
		];
	}

	/**
	 * Test updating only 1 property
	 */
	public function test_update_live_key_returns_status_code_200() {
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_param( 'publishable_key', 'pk_live-key-12345' );

		$response = $this->controller->set_account_keys( $request );

		$this->assertEquals( 200, $response->get_status() );

		$settings = WC_Stripe_Helper::get_stripe_settings();

		$this->assertEquals( 'pk_live-key-12345', $settings['publishable_key'] );
		// Other settings do not change and do not get erased.
		$this->assertEquals( 'original-test-key-9999', $settings['test_publishable_key'] );
	}

	/**
	 * Test updating a key to "", as if user deleting the key.
	 */
	public function test_setting_blank_live_key_returns_status_code_200() {
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_param( 'publishable_key', '' );

		$response = $this->controller->set_account_keys( $request );

		$this->assertEquals( 200, $response->get_status() );

		$settings = WC_Stripe_Helper::get_stripe_settings();

		$this->assertEquals( '', $settings['publishable_key'] );
		// Other settings do not change and do not get erased.
		$this->assertEquals( 'original-test-key-9999', $settings['test_publishable_key'] );
	}

	/**
	 * Changing keys preserves the last mirrored selections until the new account is reviewed.
	 * @return void
	 */
	public function test_changing_keys_preserves_payment_methods_until_review() {
		PMC_Test_Helper::enable_confirmation_flow();
		$this->mock_payment_method_configurations( [ 'card', 'sepa_debit' ], [] );
		// Default options
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'publishable_key'                                            => 'pk_live-key',
				'secret_key'                                                 => 'sk_live-key',
				'testmode'                                                   => 'no',
				'connection_type'                                            => 'connect',
				'pmc_enabled'                                                => 'yes',
				'upe_checkout_experience_accepted_payments'                  => [ 'card', 'sepa_debit' ],
				WC_Stripe_Feature_Flags::UPE_CHECKOUT_FEATURE_ATTRIBUTE_NAME => 'yes',
			]
		);

		// Build request params
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_param( 'publishable_key', 'pk_live-key-updated' );

		// Set initial payment methods
		$this->set_stripe_account_data( [ 'country' => 'US' ] );
		$this->mock_payment_method_configurations( [ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::LINK, WC_Stripe_Payment_Methods::SEPA, WC_Stripe_Payment_Methods::IDEAL ], [] );
		$this->stripe_api->expects( $this->never() )->method( 'update_payment_method_configurations' );

		$this->controller->set_account_keys( $request );
		$settings = WC_Stripe_Helper::get_stripe_settings();
		$this->assertSame( [ 'card', 'sepa_debit' ], $settings['upe_checkout_experience_accepted_payments'] );
		$this->assertSame( 'no', $settings['pmc_enabled'] );
	}

	/**
	 * Adding credentials for a previously unconfigured mode does not change which account the
	 * connected mode syncs with, so the confirmed state survives.
	 */
	public function test_adding_keys_for_new_mode_preserves_confirmed_sync(): void {
		PMC_Test_Helper::enable_confirmation_flow();
		$this->mock_payment_method_configurations( [ 'card' ] );
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'publishable_key'      => 'pk_live-key',
				'secret_key'           => 'sk_live-key',
				'testmode'             => 'no',
				'connection_type'      => 'connect',
				'pmc_enabled'          => 'yes',
				'test_publishable_key' => '',
				'test_secret_key'      => '',
			]
		);
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_param( 'test_publishable_key', 'pk_test_new' );
		$request->set_param( 'test_secret_key', 'sk_test_new' );
		$this->stripe_api->expects( $this->never() )->method( 'update_payment_method_configurations' );

		$this->controller->set_account_keys( $request );

		$this->assertSame( 'yes', WC_Stripe_Helper::get_stripe_settings()['pmc_enabled'] );
	}

	/**
	 * A key save racing a review resolution could be overwritten by the resolution's stale
	 * settings copy, so the save is rejected while the lock is held instead of interleaving.
	 */
	public function test_key_save_is_rejected_while_a_resolution_holds_the_lock(): void {
		PMC_Test_Helper::enable_confirmation_flow();
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'publishable_key' => 'pk_live-key',
				'secret_key'      => 'sk_live-key',
				'testmode'        => 'no',
				'pmc_enabled'     => 'yes',
			]
		);
		$webhooks = $this->createMock( WC_Stripe_Webhook_Settings::class );
		$webhooks->expects( $this->never() )->method( 'decommission_for_key_change' );
		$previous_webhooks                          = WC_Stripe::get_instance()->webhook_settings;
		WC_Stripe::get_instance()->webhook_settings = $webhooks;
		update_option( 'wc_stripe_pmc_sync_review_lock', time() . ':another-request', false );
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_param( 'publishable_key', 'pk_live-key-updated' );
		try {
			$result = $this->controller->set_account_keys( $request );
		} finally {
			delete_option( 'wc_stripe_pmc_sync_review_lock' );
			WC_Stripe::get_instance()->webhook_settings = $previous_webhooks;
		}
		$this->assertWPError( $result );
		$this->assertSame( 'pk_live-key', WC_Stripe_Helper::get_stripe_settings()['publishable_key'] );
	}

	/**
	 * Without the confirmation feature flag, changing keys resets the enabled payment methods
	 * to the card and Link defaults by writing to the Stripe configuration.
	 * @return void
	 */
	public function test_changing_keys_resets_payment_methods() {
		// Default options
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'publishable_key'                                            => 'pk_live-key',
				'secret_key'                                                 => 'sk_live-key',
				'testmode'                                                   => 'no',
				'connection_type'                                            => 'connect',
				'pmc_enabled'                                                => 'yes',
				WC_Stripe_Feature_Flags::UPE_CHECKOUT_FEATURE_ATTRIBUTE_NAME => 'yes',
			]
		);

		// Build request params
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_param( 'publishable_key', 'pk_live-key-updated' );

		// Set initial payment methods
		$this->set_stripe_account_data( [ 'country' => 'US' ] );
		$this->mock_payment_method_configurations( [ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::LINK, WC_Stripe_Payment_Methods::SEPA, WC_Stripe_Payment_Methods::IDEAL ], [] );
		$this->expect_payment_method_configurations_update( [ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::LINK ] );

		$this->controller->set_account_keys( $request );
	}

	/**
	 * Test the various API key validation methods.
	 *
	 * @param string $method     Controller method to call.
	 * @param string $param_name Request parameter name.
	 * @param string $value      The key value to validate.
	 * @param mixed  $expected   `true` on success or a `WP_Error` on failure.
	 * @return void
	 * @dataProvider provide_test_validate_api_key
	 */
	public function test_validate_api_key( string $method, string $param_name, string $value, $expected ) {
		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_param( $param_name, $value );

		$response = $this->controller->$method( $value, $request, $param_name );

		$this->assertEquals( $expected, $response, "Testing param: $value" );
	}

	/**
	 * Data provider for `test_validate_api_key`.
	 *
	 * @return array
	 */
	public function provide_test_validate_api_key(): array {
		$live_pk_error = new WP_Error( 400, 'The "Live Publishable Key" should start with "pk_live", enter the correct key.' );
		$live_sk_error = new WP_Error( 400, 'The "Live Secret Key" should start with "sk_live" or "rk_live", enter the correct key.' );
		$test_pk_error = new WP_Error( 400, 'The "Test Publishable Key" should start with "pk_test", enter the correct key.' );
		$test_sk_error = new WP_Error( 400, 'The "Test Secret Key" should start with "sk_test" or "rk_test", enter the correct key.' );

		return [
			// validate_publishable_key
			'live publishable: blank is valid'     => [ 'validate_publishable_key', 'publishable_key', '', true ],
			'live publishable: generic invalid'    => [ 'validate_publishable_key', 'publishable_key', 'asd', $live_pk_error ],
			'live publishable: pk_live is valid'   => [ 'validate_publishable_key', 'publishable_key', 'pk_live_123123', true ],
			'live publishable: sk_live is invalid' => [ 'validate_publishable_key', 'publishable_key', 'sk_live_123123', $live_pk_error ],
			'live publishable: rk_live is invalid' => [ 'validate_publishable_key', 'publishable_key', 'rk_live_123123', $live_pk_error ],
			'live publishable: pk_test is invalid' => [ 'validate_publishable_key', 'publishable_key', 'pk_test_123123', $live_pk_error ],

			// validate_secret_key
			'live secret: blank is valid'          => [ 'validate_secret_key', 'secret_key', '', true ],
			'live secret: generic invalid'         => [ 'validate_secret_key', 'secret_key', 'asd', $live_sk_error ],
			'live secret: pk_live is invalid'      => [ 'validate_secret_key', 'secret_key', 'pk_live_123123', $live_sk_error ],
			'live secret: sk_live is valid'        => [ 'validate_secret_key', 'secret_key', 'sk_live_123123', true ],
			'live secret: rk_live is valid'        => [ 'validate_secret_key', 'secret_key', 'rk_live_123123', true ],
			'live secret: sk_test is invalid'      => [ 'validate_secret_key', 'secret_key', 'sk_test_123123', $live_sk_error ],

			// validate_test_publishable_key
			'test publishable: blank is valid'     => [ 'validate_test_publishable_key', 'test_publishable_key', '', true ],
			'test publishable: generic invalid'    => [ 'validate_test_publishable_key', 'test_publishable_key', 'asd', $test_pk_error ],
			'test publishable: pk_test is valid'   => [ 'validate_test_publishable_key', 'test_publishable_key', 'pk_test_123123', true ],
			'test publishable: sk_test is invalid' => [ 'validate_test_publishable_key', 'test_publishable_key', 'sk_test_123123', $test_pk_error ],
			'test publishable: rk_test is invalid' => [ 'validate_test_publishable_key', 'test_publishable_key', 'rk_test_123123', $test_pk_error ],
			'test publishable: pk_live is invalid' => [ 'validate_test_publishable_key', 'test_publishable_key', 'pk_live_123123', $test_pk_error ],

			// validate_test_secret_key
			'test secret: blank is valid'          => [ 'validate_test_secret_key', 'test_secret_key', '', true ],
			'test secret: generic invalid'         => [ 'validate_test_secret_key', 'test_secret_key', 'asd', $test_sk_error ],
			'test secret: pk_test is invalid'      => [ 'validate_test_secret_key', 'test_secret_key', 'pk_test_123123', $test_sk_error ],
			'test secret: sk_test is valid'        => [ 'validate_test_secret_key', 'test_secret_key', 'sk_test_123123', true ],
			'test secret: rk_test is valid'        => [ 'validate_test_secret_key', 'test_secret_key', 'rk_test_123123', true ],
			'test secret: sk_live is invalid'      => [ 'validate_test_secret_key', 'test_secret_key', 'sk_live_123123', $test_sk_error ],
		];
	}

	/**
	 * Regression test for STRIPE-816: test_account_keys() must not use wp_safe_remote_*,
	 * which would trigger wp_http_validate_url() and fail when the host's DNS is flaky.
	 */
	public function test_test_account_keys_does_not_use_safe_remote_http() {
		$captured_args_by_url = [];

		$capture_filter = function ( $return_value, $parsed_args, $url ) use ( &$captured_args_by_url ) {
			$captured_args_by_url[ $url ] = $parsed_args;

			$body = 'https://api.stripe.com/v1/tokens' === $url
				? [ 'id' => 'tok_visa_test' ]
				: [
					'id'   => 'tok_visa_test',
					'type' => 'pii',
				];

			return [
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'body'     => json_encode( $body ),
			];
		};
		add_filter( 'pre_http_request', $capture_filter, 10, 3 );

		$request = new WP_REST_Request( 'POST', self::ROUTE . '/test' );
		$request->set_param( 'live_mode', true );
		$request->set_param( 'publishable', 'pk_live_test_123' );
		$request->set_param( 'secret', 'sk_live_test_123' );

		try {
			$this->controller->test_account_keys( $request );
		} finally {
			remove_filter( 'pre_http_request', $capture_filter, 10 );
		}

		$this->assertArrayHasKey( 'https://api.stripe.com/v1/tokens', $captured_args_by_url );
		$this->assertNotTrue(
			$captured_args_by_url['https://api.stripe.com/v1/tokens']['reject_unsafe_urls'] ?? false,
			'POST to https://api.stripe.com/v1/tokens must not set reject_unsafe_urls'
		);

		$get_url = 'https://api.stripe.com/v1/tokens/tok_visa_test';
		$this->assertArrayHasKey( $get_url, $captured_args_by_url );
		$this->assertNotTrue(
			$captured_args_by_url[ $get_url ]['reject_unsafe_urls'] ?? false,
			'GET to https://api.stripe.com/v1/tokens/{id} must not set reject_unsafe_urls'
		);
	}

	/**
	 * Webhook cleanup and the disconnect event need valid keys, so both must finish
	 * before a requested OAuth revocation.
	 */
	public function test_disconnect_decommissions_webhook_before_deauthorizing_connection() {
		$settings                         = WC_Stripe_Helper::get_stripe_settings();
		$settings['publishable_key']      = 'pk_live_old';
		$settings['secret_key']           = 'sk_live_old';
		$settings['connection_type']      = 'connect';
		$settings['testmode']             = 'no';
		$settings['webhook_data']         = [
			'id'     => 'wh_old',
			'secret' => 'sk_live_old',
		];
		$settings['webhook_secret']       = 'whsec_old';
		$settings['test_publishable_key'] = 'pk_test_old';
		$settings['test_secret_key']      = 'sk_test_old';
		$settings['test_connection_type'] = 'connect';
		$settings['test_webhook_data']    = [
			'id'     => 'wh_test_old',
			'secret' => 'sk_test_old',
		];
		$settings['test_webhook_secret']  = 'whsec_test_old';
		WC_Stripe_Helper::update_main_stripe_settings( $settings );

		$calls        = [];
		$mock_account = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->getMock();
		$mock_account->method( 'get_cached_account_data' )->willReturn( [ 'id' => 'acct_live_old' ] );
		$filter = function ( $preempt, $args, $url ) use ( &$calls ) {
			if ( ! in_array( $url, [ 'https://api.stripe.com/v1/webhook_endpoints/wh_old', 'https://api.stripe.com/v1/webhook_endpoints/wh_test_old' ], true ) ) {
				return $preempt;
			}
			$id = basename( $url );
			$this->assertSame( 'Basic ' . base64_encode( 'wh_old' === $id ? 'sk_live_old:' : 'sk_test_old:' ), $args['headers']['Authorization'] );
			if ( 'DELETE' === $args['method'] ) {
				$calls[] = $id;
			}
			return [
				'response' => [ 'code' => 200 ],
				'body'     => wp_json_encode(
					[
						'id'      => $id,
						'url'     => WC_Stripe_Helper::get_webhook_url(),
						'deleted' => 'DELETE' === $args['method'],
					]
				),
			];
		};

		$connect_mock = $this->getMockBuilder( WC_Stripe_Connect::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'deauthorize_oauth_connections', 'clear_caches_after_key_update' ] )
			->getMock();
		$connect_mock->expects( $this->once() )
			->method( 'deauthorize_oauth_connections' )
			->willReturnCallback(
				function () use ( &$calls ) {
					$events = $this->get_captured_tracks_event_properties( 'wcadmin_wcstripe_stripe_disconnected' );
					$this->assertCount( 1, $events );
					$this->assertSame( 'acct_live_old', $events[0]['account_id'] );
					$calls[] = 'deauthorize';
					return [
						'live' => true,
					];
				}
			);

		$original_connect                  = WC_Stripe::get_instance()->connect;
		WC_Stripe::get_instance()->connect = $connect_mock;
		$this->start_capturing_tracks_events();
		add_filter( 'pre_http_request', $filter, 10, 3 );

		try {
			$request = new WP_REST_Request( 'POST', self::ROUTE );
			$request->set_param( 'publishable_key', '' );
			$request->set_param( 'secret_key', '' );
			$request->set_param( 'test_publishable_key', '' );
			$request->set_param( 'test_secret_key', '' );
			$request->set_param( 'deauthorize_connection', true );

			$response = ( new WC_REST_Stripe_Account_Keys_Controller( $mock_account ) )->set_account_keys( $request );
			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( [ 'wh_old', 'wh_test_old', 'deauthorize' ], $calls );

			$saved_settings = WC_Stripe_Helper::get_stripe_settings();
			$this->assertSame( [], $saved_settings['webhook_data'] );
			$this->assertSame( '', $saved_settings['webhook_secret'] );
			$this->assertSame( [], $saved_settings['test_webhook_data'] );
			$this->assertSame( '', $saved_settings['test_webhook_secret'] );
		} finally {
			remove_filter( 'pre_http_request', $filter );
			WC_Stripe_API::set_secret_key( '' );
			$this->stop_capturing_tracks_events();
			WC_Stripe::get_instance()->connect = $original_connect;
		}
	}

	/**
	 * Asserts that disconnecting (emptying all keys) triggers OAuth deauthorization only
	 * when the request opts in via the deauthorize_connection param.
	 *
	 * @param bool|null $deauthorize_param Param value, or null to omit it from the request.
	 * @param int       $expected_calls    Expected deauthorize_oauth_connections() invocations.
	 *
	 * @dataProvider provide_disconnect_deauthorization
	 */
	public function test_disconnect_deauthorizes_connections_only_when_requested( $deauthorize_param, $expected_calls ) {
		$connect_mock = $this->getMockBuilder( WC_Stripe_Connect::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'deauthorize_oauth_connections', 'clear_caches_after_key_update' ] )
			->getMock();
		$connect_mock->expects( $this->exactly( $expected_calls ) )
			->method( 'deauthorize_oauth_connections' )
			->willReturn( [] );

		$original_connect                  = WC_Stripe::get_instance()->connect;
		WC_Stripe::get_instance()->connect = $connect_mock;

		try {
			$request = new WP_REST_Request( 'POST', self::ROUTE );
			$request->set_param( 'publishable_key', '' );
			$request->set_param( 'secret_key', '' );
			$request->set_param( 'webhook_secret', '' );
			$request->set_param( 'test_publishable_key', '' );
			$request->set_param( 'test_secret_key', '' );
			$request->set_param( 'test_webhook_secret', '' );
			if ( null !== $deauthorize_param ) {
				$request->set_param( 'deauthorize_connection', $deauthorize_param );
			}

			$response = $this->controller->set_account_keys( $request );
			$this->assertEquals( 200, $response->get_status() );
		} finally {
			WC_Stripe::get_instance()->connect = $original_connect;
		}
	}

	/**
	 * Provider for test_disconnect_deauthorizes_connections_only_when_requested.
	 */
	public function provide_disconnect_deauthorization() {
		return [
			'flag set'    => [ true, 1 ],
			'flag false'  => [ false, 0 ],
			'flag absent' => [ null, 0 ],
		];
	}

	/**
	 * @dataProvider provide_disconnect_revocation_results
	 * @param array $settings_overrides Changes to a store with both live and test keys.
	 * @param array $failures           Modes whose revocation fails.
	 * @param array $previous_modes     Outstanding warnings from earlier disconnects.
	 * @param array $expected_modes     Modes retained in the warning.
	 * @param array $expected_counts    Expected requests per mode, including retries.
	 * @param array $failure_body       JSON body returned for failed revocations.
	 */
	public function test_disconnect_retries_and_persists_unconfirmed_modes( $settings_overrides, $failures, $previous_modes, $expected_modes, $expected_counts, $failure_body = [ 'message' => 'Unavailable' ] ) {
		$settings = [
			'enabled'              => 'yes',
			'connection_type'      => 'connect',
			'publishable_key'      => 'pk_live_example',
			'secret_key'           => 'sk_live_example',
			'test_connection_type' => 'connect',
			'test_publishable_key' => 'pk_test_example',
			'test_secret_key'      => 'sk_test_example',
		];
		$settings = array_merge( $settings, $settings_overrides );
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		$this->set_stripe_account_data(
			[
				'id'      => 'acct_123',
				'country' => 'US',
			]
		);
		if ( $previous_modes ) {
			update_option( 'wc_stripe_oauth_deauthorization_failed_modes', $previous_modes );
		}

		$counts                            = [
			'live' => 0,
			'test' => 0,
		];
		$mock                              = function ( $preempt, $args, $url ) use ( &$counts, $failures, $settings, $failure_body ) {
			$this->assertStringEndsWith( '/stripe/account/deauthorize-by-key', $url );
			$body   = json_decode( $args['body'], true );
			$mode   = 0 === strpos( $body['secretKey'], 'sk_test_' ) ? 'test' : 'live';
			$prefix = 'test' === $mode ? 'test_' : '';
			$this->assertSame( 'acct_123', $body['accountId'] );
			$this->assertSame( $settings[ $prefix . 'secret_key' ], $body['secretKey'] );
			$this->assertArrayNotHasKey( 'platform', $body );
			$this->assertSame( $settings[ $prefix . 'secret_key' ], WC_Stripe_Helper::get_stripe_settings()[ $prefix . 'secret_key' ] );
			++$counts[ $mode ];
			$failed = in_array( $mode, $failures, true );
			return [
				'headers'  => [ 'content-type' => 'application/json' ],
				'response' => [ 'code' => $failed ? 503 : 200 ],
				'body'     => wp_json_encode( $failed ? $failure_body : [ 'accountId' => 'acct_123' ] ),
			];
		};
		$original_connect                  = WC_Stripe::get_instance()->connect;
		WC_Stripe::get_instance()->connect = new WC_Stripe_Connect( new WC_Stripe_Connect_API() );
		add_filter( 'pre_http_request', $mock, 10, 3 );

		try {
			$request = new WP_REST_Request( 'POST', self::ROUTE );
			foreach ( [ 'publishable_key', 'secret_key', 'test_publishable_key', 'test_secret_key', 'webhook_secret', 'test_webhook_secret' ] as $key ) {
				$request->set_param( $key, '' );
			}
			$request->set_param( 'deauthorize_connection', true );
			$response = $this->controller->set_account_keys( $request );

			$this->assertSame( 200, $response->get_status() );
			$this->assertSame( $expected_modes, get_option( 'wc_stripe_oauth_deauthorization_failed_modes', [] ) );
			$saved_settings = WC_Stripe_Helper::get_stripe_settings();
			$this->assertSame( 'no', $saved_settings['enabled'] );
			foreach ( [ 'live', 'test' ] as $mode ) {
				$prefix = 'test' === $mode ? 'test_' : '';
				$this->assertSame( '', $saved_settings[ $prefix . 'publishable_key' ] );
				$this->assertSame( '', $saved_settings[ $prefix . 'secret_key' ] );
				$this->assertSame( '', $saved_settings[ $prefix . 'connection_type' ] );
				$this->assertSame( $expected_counts[ $mode ], $counts[ $mode ] );
			}
		} finally {
			remove_filter( 'pre_http_request', $mock );
			WC_Stripe::get_instance()->connect = $original_connect;
		}
	}

	public function provide_disconnect_revocation_results() {
		$test_only = [
			'connection_type' => '',
			'publishable_key' => '',
			'secret_key'      => '',
			'testmode'        => 'yes',
		];
		$live_only = [
			'test_connection_type' => '',
			'test_publishable_key' => '',
			'test_secret_key'      => '',
			'testmode'             => 'no',
		];

		return [
			'both keys in live mode'       => [
				[ 'testmode' => 'no' ],
				[],
				[],
				[],
				[
					'live' => 1,
					'test' => 0,
				],
			],
			'both keys in test mode'       => [
				[ 'testmode' => 'yes' ],
				[],
				[],
				[],
				[
					'live' => 0,
					'test' => 1,
				],
			],
			'test keys only'               => [
				$test_only,
				[],
				[],
				[],
				[
					'live' => 0,
					'test' => 1,
				],
			],
			'live keys only'               => [
				$live_only,
				[],
				[],
				[],
				[
					'live' => 1,
					'test' => 0,
				],
			],
			'live failure in live mode'    => [
				[ 'testmode' => 'no' ],
				[ 'live' ],
				[],
				[ 'live' ],
				[
					'live' => 3,
					'test' => 0,
				],
			],
			'test failure in test mode'    => [
				[ 'testmode' => 'yes' ],
				[ 'test' ],
				[],
				[ 'test' ],
				[
					'live' => 0,
					'test' => 3,
				],
			],
			'manual live mode'             => [
				[
					'testmode'        => 'no',
					'connection_type' => '',
				],
				[],
				[],
				[],
				[
					'live' => 0,
					'test' => 0,
				],
			],
			'app live mode'                => [
				[
					'testmode'        => 'no',
					'connection_type' => 'app',
				],
				[],
				[],
				[],
				[
					'live' => 0,
					'test' => 0,
				],
			],
			'manual test mode'             => [
				[
					'testmode'             => 'yes',
					'test_connection_type' => '',
				],
				[],
				[],
				[],
				[
					'live' => 0,
					'test' => 0,
				],
			],
			'app test mode'                => [
				[
					'testmode'             => 'yes',
					'test_connection_type' => 'app',
				],
				[],
				[],
				[],
				[
					'live' => 0,
					'test' => 0,
				],
			],
			'test with manual live keys'   => [
				[
					'testmode'        => 'yes',
					'connection_type' => '',
				],
				[],
				[],
				[],
				[
					'live' => 0,
					'test' => 1,
				],
			],
			'test with app live keys'      => [
				[
					'testmode'        => 'yes',
					'connection_type' => 'app',
				],
				[],
				[],
				[],
				[
					'live' => 0,
					'test' => 1,
				],
			],
			'test-only failure'            => [
				$test_only,
				[ 'test' ],
				[],
				[ 'test' ],
				[
					'live' => 0,
					'test' => 3,
				],
			],
			'earlier warning is preserved' => [
				$test_only,
				[ 'test' ],
				[ 'live' ],
				[ 'live', 'test' ],
				[
					'live' => 0,
					'test' => 3,
				],
			],
			'malformed error body'         => [
				$live_only,
				[ 'live' ],
				[],
				[ 'live' ],
				[
					'live' => 3,
					'test' => 0,
				],
				[ 'Unavailable' ],
			],
			'new success retains warning'  => [
				[ 'testmode' => 'no' ],
				[],
				[ 'live' ],
				[ 'live' ],
				[
					'live' => 1,
					'test' => 0,
				],
			],
		];
	}

	/**
	 * A key update that is not a disconnect must never trigger deauthorization, even when
	 * the flag is (incorrectly) sent.
	 */
	public function test_key_update_with_deauthorize_flag_does_not_deauthorize() {
		$connect_mock = $this->getMockBuilder( WC_Stripe_Connect::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'deauthorize_oauth_connections', 'clear_caches_after_key_update' ] )
			->getMock();
		$connect_mock->expects( $this->never() )
			->method( 'deauthorize_oauth_connections' );

		$original_connect                  = WC_Stripe::get_instance()->connect;
		WC_Stripe::get_instance()->connect = $connect_mock;

		try {
			$request = new WP_REST_Request( 'POST', self::ROUTE );
			$request->set_param( 'publishable_key', 'pk_live-key-12345' );
			$request->set_param( 'secret_key', 'sk_live_secret-key-12345' );
			$request->set_param( 'deauthorize_connection', true );

			$response = $this->controller->set_account_keys( $request );
			$this->assertEquals( 200, $response->get_status() );
		} finally {
			WC_Stripe::get_instance()->connect = $original_connect;
		}
	}
	/**
	 * Disconnecting must report the account that was connected. The ID has to be read before the
	 * emptied keys are saved, because afterwards the store no longer resolves to any account.
	 */
	public function test_disconnecting_records_track_event_with_previously_connected_account_id() {
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'publishable_key'      => 'pk_live_123',
				'secret_key'           => 'sk_live_123',
				'test_publishable_key' => '',
				'test_secret_key'      => '',
				'testmode'             => 'no',
				'connection_type'      => 'connect',
			]
		);
		$controller = new WC_REST_Stripe_Account_Keys_Controller( $this->mock_account_resolving_by_saved_keys() );
		$this->start_capturing_tracks_events();

		$request = new WP_REST_Request( 'POST', self::ROUTE );
		foreach ( [ 'publishable_key', 'secret_key', 'test_publishable_key', 'test_secret_key' ] as $key ) {
			$request->set_param( $key, '' );
		}
		$response = $controller->set_account_keys( $request );

		$this->stop_capturing_tracks_events();

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( WC_Stripe_Helper::is_connected( 'live' ) );

		$events = $this->get_captured_tracks_event_properties( 'wcadmin_wcstripe_stripe_disconnected' );
		$this->assertCount( 1, $events );
		$event_properties = $events[0];
		$this->assertArrayHasKey( 'account_id', $event_properties );
		$this->assertSame( 'acct_live_123', $event_properties['account_id'] );
		$this->assertFalse( $event_properties['is_test_mode'] );
		$this->assertSame( 'connect', $event_properties['connection_type'] );
		$this->assertSame( WC_STRIPE_VERSION, $event_properties['stripe_version'] );
	}

	/**
	 * Replacing keys must report the account the new keys belong to, for the mode whose keys
	 * changed rather than the active mode, with one event per changed mode.
	 *
	 * @param string $testmode        Active mode setting before the request, 'yes' or 'no'.
	 * @param array  $request_params  Key fields submitted.
	 * @param array  $expected_events Expected [ is_test_mode, stripe_account_id ] pairs, oldest first.
	 *
	 * @dataProvider provide_keys_updated_track_event_scenarios
	 */
	public function test_updating_keys_records_track_event_with_newly_connected_account_id( string $testmode, array $request_params, array $expected_events ) {
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'publishable_key'      => 'pk_live_123',
				'secret_key'           => 'sk_live_123',
				'test_publishable_key' => 'pk_test_123',
				'test_secret_key'      => 'sk_test_123',
				'testmode'             => $testmode,
			]
		);
		$controller = new WC_REST_Stripe_Account_Keys_Controller( $this->mock_account_resolving_by_saved_keys() );
		$this->start_capturing_tracks_events();

		$request = new WP_REST_Request( 'POST', self::ROUTE );
		foreach ( $request_params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		$response = $controller->set_account_keys( $request );

		$this->stop_capturing_tracks_events();

		$this->assertSame( 200, $response->get_status() );

		$events = $this->get_captured_tracks_event_properties( 'wcadmin_wcstripe_stripe_keys_updated' );
		$this->assertCount( count( $expected_events ), $events );
		foreach ( $expected_events as $i => list( $expected_is_test_mode, $expected_account_id ) ) {
			$this->assertSame( $expected_is_test_mode, $events[ $i ]['is_test_mode'] );
			$this->assertSame( $expected_account_id, $events[ $i ]['account_id'] );
		}
	}

	/**
	 * @return array
	 */
	public function provide_keys_updated_track_event_scenarios(): array {
		return [
			'live keys replaced in live mode'              => [
				'no',
				[
					'publishable_key' => 'pk_live_456',
					'secret_key'      => 'sk_live_456',
				],
				[ [ false, 'acct_live_456' ] ],
			],
			'test keys replaced while live mode is active' => [
				'no',
				[
					'test_publishable_key' => 'pk_test_456',
					'test_secret_key'      => 'sk_test_456',
				],
				[ [ true, 'acct_test_456' ] ],
			],
			'both modes replaced in test mode'             => [
				'yes',
				[
					'publishable_key'      => 'pk_live_456',
					'secret_key'           => 'sk_live_456',
					'test_publishable_key' => 'pk_test_456',
					'test_secret_key'      => 'sk_test_456',
				],
				[ [ false, 'acct_live_456' ], [ true, 'acct_test_456' ] ],
			],
			'only a webhook secret submitted in test mode' => [
				'yes',
				[ 'test_webhook_secret' => 'whsec_test_456' ],
				[ [ true, 'acct_test_123' ] ],
			],
		];
	}

	/**
	 * Resolving an account for an event can be a Stripe request, so when the store has not opted
	 * into usage tracking the lookup for the changed mode must not happen at all.
	 */
	public function test_updating_keys_does_not_resolve_the_account_when_tracking_is_disabled() {
		delete_option( 'woocommerce_allow_tracking' );
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'publishable_key'      => 'pk_live_123',
				'secret_key'           => 'sk_live_123',
				'test_publishable_key' => 'pk_test_123',
				'test_secret_key'      => 'sk_test_123',
				'testmode'             => 'no',
			]
		);

		$looked_up_modes = [];
		$mock_account    = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->getMock();
		$mock_account->method( 'get_cached_account_data' )->willReturnCallback(
			function ( $mode = null ) use ( &$looked_up_modes ) {
				// A null mode means the active one, as in the real service.
				$looked_up_modes[] = $mode ?? ( WC_Stripe_Mode::is_test() ? 'test' : 'live' );
				return [ 'id' => 'acct_123' ];
			}
		);
		$controller = new WC_REST_Stripe_Account_Keys_Controller( $mock_account );

		$request = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_param( 'test_publishable_key', 'pk_test_456' );
		$request->set_param( 'test_secret_key', 'sk_test_456' );
		$response = $controller->set_account_keys( $request );

		$this->assertSame( 200, $response->get_status() );
		// The only lookup is the active (live) account the endpoint returns; the event-driven
		// lookup of the changed (test) mode must not happen.
		$this->assertSame( [ 'live' ], $looked_up_modes );
	}

	/**
	 * Account mock that, like the real service, resolves nothing once the keys for the mode are
	 * gone, and resolves 'acct_live_123' for saved secret key 'sk_live_123'.
	 *
	 * @return WC_Stripe_Account&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function mock_account_resolving_by_saved_keys() {
		$mock_account = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->getMock();
		$mock_account->method( 'get_cached_account_data' )->willReturnCallback(
			function ( $mode = null ) {
				if ( ! WC_Stripe_Helper::is_connected( $mode ) ) {
					return [];
				}

				$settings   = WC_Stripe_Helper::get_stripe_settings();
				$mode       = $mode ?? ( WC_Stripe_Mode::is_test() ? 'test' : 'live' );
				$secret_key = 'test' === $mode ? $settings['test_secret_key'] : $settings['secret_key'];

				return [ 'id' => str_replace( 'sk_', 'acct_', $secret_key ) ];
			}
		);

		return $mock_account;
	}

	/**
	 * Key changes must authenticate cleanup before the old account key is overwritten.
	 *
	 * @dataProvider provide_key_change_cleanup
	 */
	public function test_key_change_cleanup_authentication( $mode, $change, $legacy_secret, $failure ) {
		$prefix  = 'test' === $mode ? 'test_' : '';
		$old_key = 'sk_' . $mode . '_old';
		$new_key = 'same' === $change ? $old_key : ( 'remove' === $change ? '' : 'sk_' . $mode . '_new' );
		$data    = [
			'id'  => 'we_old',
			// Points at this site, so the guard confirms it as ours and deletes it.
			'url' => WC_Stripe_Helper::get_webhook_url(),
		];
		if ( null !== $legacy_secret ) {
			$data['secret'] = $legacy_secret;
		}
		$settings                               = WC_Stripe_Helper::get_stripe_settings();
		$settings[ $prefix . 'secret_key' ]     = $old_key;
		$settings[ $prefix . 'webhook_data' ]   = $data;
		$settings[ $prefix . 'webhook_secret' ] = 'whsec_old';
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		$requests   = [];
		$filter     = function ( $preempt, $args, $url ) use ( &$requests, $prefix, &$failure ) {
			if ( 'https://api.stripe.com/v1/webhook_endpoints/we_old' !== $url ) {
				return $preempt;
			}
			// Answer the guard's endpoint lookup; only the DELETE is recorded below.
			if ( 'GET' === $args['method'] ) {
				return [
					'response' => [ 'code' => 200 ],
					'body'     => wp_json_encode(
						[
							'id'  => 'we_old',
							'url' => WC_Stripe_Helper::get_webhook_url(),
						]
					),
				];
			}
			$requests[] = [ $args['method'], $args['headers']['Authorization'], WC_Stripe_Helper::get_stripe_settings()[ $prefix . 'secret_key' ] ];
			if ( 'exception' === $failure ) {
				throw new Exception( 'Network error' );
			}
			if ( 'rate_limit' === $failure ) {
				return [
					'response' => [ 'code' => 429 ],
					'body'     => wp_json_encode( [ 'error' => [ 'code' => 'rate_limit' ] ] ),
				];
			}
			return [
				'response' => [ 'code' => 200 ],
				'body'     => wp_json_encode( [ 'deleted' => true ] ),
			];
		};
		$account    = $this->getMockBuilder( WC_Stripe_Account::class )
			->setConstructorArgs( [ WC_Stripe::get_instance()->connect, WC_Stripe_API::class ] )
			->onlyMethods( [ 'get_cached_account_data', 'clear_cache' ] )->getMock();
		$controller = new WC_REST_Stripe_Account_Keys_Controller( $account );
		$request    = new WP_REST_Request( 'POST', self::ROUTE );
		$request->set_param( $prefix . 'secret_key', $new_key );
		add_filter( 'pre_http_request', $filter, 10, 3 );
		try {
			$response = $controller->set_account_keys( $request );
		} finally {
			remove_filter( 'pre_http_request', $filter );
			WC_Stripe_API::set_secret_key( '' );
		}
		$auth_key       = ! empty( $legacy_secret ) ? $legacy_secret : $old_key;
		$decommissioned = $new_key !== $auth_key;
		$this->assertSame( $decommissioned ? [ [ 'DELETE', 'Basic ' . base64_encode( $auth_key . ':' ), $old_key ] ] : [], $requests );
		if ( $failure && $decommissioned ) {
			$data['secret'] = $auth_key;
		}
		$stored = get_option( 'woocommerce_stripe_settings' );
		$this->assertSame( $new_key, $stored[ $prefix . 'secret_key' ] );
		$this->assertSame( $decommissioned && ! $failure ? [] : $data, $stored[ $prefix . 'webhook_data' ] );
		$this->assertSame( $decommissioned && ! $failure ? '' : 'whsec_old', $stored[ $prefix . 'webhook_secret' ] );
		$this->assertSame( 200, $response->get_status() );

		if ( $failure ) {
			$failure = false;
			add_filter( 'pre_http_request', $filter, 10, 3 );
			try {
				$controller->set_account_keys( $request );
			} finally {
				remove_filter( 'pre_http_request', $filter );
				WC_Stripe_API::set_secret_key( '' );
			}
			$this->assertCount( 2, $requests );
			$this->assertSame( 'Basic ' . base64_encode( $auth_key . ':' ), $requests[1][1] );
			$this->assertSame( [], get_option( 'woocommerce_stripe_settings' )[ $prefix . 'webhook_data' ] );
		}
	}

	public function provide_key_change_cleanup() {
		$cases = [];
		foreach ( [ 'live', 'test' ] as $mode ) {
			$cases[ $mode . ' replacement' ]             = [ $mode, 'replace', null, false ];
			$cases[ $mode . ' disconnect' ]              = [ $mode, 'remove', null, false ];
			$cases[ $mode . ' unchanged' ]               = [ $mode, 'same', null, false ];
			$cases[ $mode . ' failed disconnect' ]       = [ $mode, 'remove', null, 'exception' ];
			$cases[ $mode . ' failed cleanup' ]          = [ $mode, 'replace', null, 'exception' ];
			$cases[ $mode . ' legacy key' ]              = [ $mode, 'replace', 'sk_' . $mode . '_original', false ];
			$cases[ $mode . ' empty stored key' ]        = [ $mode, 'replace', '', false ];
			$cases[ $mode . ' empty key failure' ]       = [ $mode, 'replace', '', 'exception' ];
			$cases[ $mode . ' API rejection' ]           = [ $mode, 'replace', null, 'rate_limit' ];
			$cases[ $mode . ' empty key API rejection' ] = [ $mode, 'replace', '', 'rate_limit' ];
		}
		return $cases;
	}
	/**
	 * Manual setup must use the requested mode even when checkout uses the other mode.
	 *
	 * @dataProvider provide_webhook_setup_modes
	 */
	public function test_webhook_setup_uses_requested_mode( $mode ) {
		$settings                    = WC_Stripe_Helper::get_stripe_settings();
		$settings['testmode']        = 'live' === $mode ? 'yes' : 'no';
		$settings['secret_key']      = 'sk_live_current';
		$settings['test_secret_key'] = 'sk_test_current';
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		WC_Stripe_API::set_secret_key( '' );
		WC_Stripe::get_instance()->webhook_settings = new WC_Stripe_Webhook_Settings( WC_Stripe_API::class );
		$requests                                   = [];
		$filter                                     = function ( $preempt, $args, $url ) use ( &$requests ) {
			if ( 'https://api.stripe.com/v1/webhook_endpoints' !== $url ) {
				return $preempt;
			}
			$requests[] = [ $args['method'], $args['headers']['Authorization'] ];
			$body       = 'POST' === $args['method']
				? [
					'id'     => 'we_new',
					'url'    => WC_Stripe_Helper::get_webhook_url(),
					'secret' => 'whsec_new',
				]
				: [ 'data' => [] ];
			return [
				'response' => [ 'code' => 200 ],
				'body'     => wp_json_encode( $body ),
			];
		};

		$request = new WP_REST_Request( 'POST', self::ROUTE . '/webhook' );
		$request->set_param( 'live_mode', 'live' === $mode );
		add_filter( 'pre_http_request', $filter, 10, 3 );
		try {
			$response = $this->controller->configure_webhooks( $request );
			$this->assertSame( 200, $response->get_status() );
			$authorization = 'Basic ' . base64_encode( 'sk_' . $mode . '_current:' );
			$this->assertSame( [ [ 'POST', $authorization ], [ 'GET', $authorization ] ], $requests );
			$this->assertSame( 'live' === $mode ? 'sk_test_current' : 'sk_live_current', WC_Stripe_API::get_secret_key() );
		} finally {
			remove_filter( 'pre_http_request', $filter );
			WC_Stripe_API::set_secret_key( '' );
		}
	}

	public function provide_webhook_setup_modes() {
		return [
			'live' => [ 'live' ],
			'test' => [ 'test' ],
		];
	}

	/**
	 * A missing requested-mode key must not cause setup to use the active mode's key.
	 *
	 * @dataProvider provide_webhook_setup_modes
	 */
	public function test_webhook_setup_rejects_missing_requested_mode_key( $mode ) {
		$settings                    = WC_Stripe_Helper::get_stripe_settings();
		$settings['testmode']        = 'live' === $mode ? 'yes' : 'no';
		$settings['secret_key']      = 'live' === $mode ? '' : 'sk_live_current';
		$settings['test_secret_key'] = 'test' === $mode ? '' : 'sk_test_current';
		WC_Stripe_Helper::update_main_stripe_settings( $settings );

		$account          = $this->createMock( WC_Stripe_Account::class );
		$webhook_settings = $this->createMock( WC_Stripe_Webhook_Settings::class );
		$webhook_settings->expects( $this->never() )->method( 'maybe_autoconfigure_webhooks' );
		WC_Stripe::get_instance()->webhook_settings = $webhook_settings;
		$request                                    = new WP_REST_Request( 'POST', self::ROUTE . '/webhook' );
		$request->set_param( 'live_mode', 'live' === $mode );

		$controller = new WC_REST_Stripe_Account_Keys_Controller( $account );
		$response   = $controller->configure_webhooks( $request );

		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'Cannot configure webhooks: no Stripe API secret key is saved for the requested mode.', $response->get_data()['message'] );
	}
}
