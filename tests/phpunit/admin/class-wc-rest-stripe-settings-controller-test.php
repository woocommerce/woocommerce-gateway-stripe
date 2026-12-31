<?php

use Automattic\WooCommerce\Blocks\Package;

/**
 * Class WC_REST_Stripe_Settings_Controller_Test
 *
 * WC_REST_Stripe_Settings_Controller_Test unit tests.
 */
class WC_REST_Stripe_Settings_Controller_Test extends WC_Mock_Stripe_API_Unit_Test_Case {
	use WC_Stripe_Tracks_Capture_Trait;

	/**
	 * Tested REST route.
	 */
	const SETTINGS_ROUTE = '/wc/v3/wc_stripe/settings';

	/**
	 * Controller instance
	 *
	 * @var WC_REST_Stripe_Settings_Controller
	 */
	private $controller;

	/**
	 * UPE test helper instance.
	 *
	 * @var UPE_Test_Helper
	 */
	private $upe_helper;

	/**
	 * Gateway instance that the controller uses.
	 *
	 * @var WC_Stripe_UPE_Payment_Gateway
	 */
	private static $gateway;

	/**
	 * Enable UPE and store gateway instance.
	 *
	 * We are doing this here because if we did it in set_up(), the method body would get called before every single test
	 * however the REST controller is instantiated only once. If we reloaded gateways then, WC()->payment_gateways()
	 * would contain another gateway instance than the controller.
	 *
	 * @see UPE_Test_Utils::reload_payment_gateways()
	 *
	 * @return void
	 * @throws Exception
	 */
	public static function set_up_before_class(): void {
		parent::set_up_before_class();

		$upe_helper = new UPE_Test_Helper();

		// Enable Amazon Pay
		update_option( WC_Stripe_Feature_Flags::AMAZON_PAY_FEATURE_FLAG_NAME, 'yes' );

		$upe_helper->enable_upe();
		$upe_helper->reload_payment_gateways();

		self::$gateway = WC()->payment_gateways()->payment_gateways()[ WC_Stripe_UPE_Payment_Gateway::ID ];
	}

	/**
	 * Pre-test setup
	 */
	public function set_up() {
		global $wp_rest_server;
		$wp_rest_server = null;

		parent::set_up();

		$this->upe_helper = new UPE_Test_Helper();

		// Ensure API keys are present so WC_Stripe_Payment_Method_Configurations::is_enabled()
		// returns true. Without them, PMC-reliant tests fall back to the legacy DB path.
		$settings                         = WC_Stripe_Helper::get_stripe_settings();
		$settings['publishable_key']      = 'pk_live_1234567890';
		$settings['secret_key']           = 'sk_live_1234567890';
		$settings['test_publishable_key'] = 'pk_test_1234567890';
		$settings['test_secret_key']      = 'sk_test_1234567890';
		$settings['pmc_enabled']          = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $settings );

		// Reload the shared gateway instance's in-memory settings so they carry
		// the keys injected above. Otherwise a test that saves a gateway option
		// (e.g. disabling the gateway) flushes the stale in-memory settings back
		// to the DB and wipes the keys, disconnecting the account mid-request.
		$this->get_gateway()->init_settings();

		$this->controller = new WC_REST_Stripe_Settings_Controller( $this->get_gateway() );

		add_action( 'rest_api_init', [ $this, 'deregister_wc_blocks_rest_api' ], 5 );

		// Set the user so that we can pass the authentication.
		wp_set_current_user( 1 );
	}

	public function tear_down() {
		parent::tear_down();

		delete_option( WC_Stripe_Feature_Flags::AMAZON_PAY_FEATURE_FLAG_NAME );
	}

	/**
	 * @dataProvider stripe_payment_method_configurations_provider
	 */
	public function test_get_stripe_payment_method_configurations_settings( $enabled_payment_method_ids, $disabled_payment_method_ids ) {
		$this->mock_payment_method_configurations( $enabled_payment_method_ids, $disabled_payment_method_ids );

		$response = $this->controller->get_settings();
		$this->assertEquals( 200, $response->get_status() );
		foreach ( $enabled_payment_method_ids as $payment_method ) {
			$this->assertContains( $payment_method, $response->get_data()['enabled_payment_method_ids'] );
		}
		foreach ( $disabled_payment_method_ids as $payment_method ) {
			$this->assertNotContains( $payment_method, $response->get_data()['enabled_payment_method_ids'] );
		}
	}

	/**
	 * Test that the update_settings method updates the payment method configurations settings.
	 */
	public function test_update_stripe_payment_method_configurations_settings() {
		// Set up initial state with only card enabled
		$this->mock_payment_method_configurations( [ 'card' ], [ 'amazon_pay', 'google_pay', 'apple_pay' ] );

		// Set pmc_enabled to yes to prevent migration
		$stripe_settings                = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['pmc_enabled'] = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$this->expect_payment_method_configurations_update( [ 'amazon_pay', 'card' ] );

		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( 'enabled_payment_method_ids', [ 'amazon_pay', 'card' ] );
		$request->set_param( 'is_upe_enabled', true );

		$response = $this->controller->update_settings( $request );
		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * Test that a 502 response is returned when the PMC update fails.
	 *
	 * When the Stripe API doesn't accept a payment method configuration
	 * update, the settings endpoint must return an HTTP 502 error. The
	 * other settings must still be applied.
	 */
	public function test_update_settings_returns_502_when_pmc_update_fails() {
		// Set up initial state with only card enabled.
		$this->mock_payment_method_configurations( [ 'card' ], [ 'amazon_pay' ] );

		// Set pmc_enabled to yes to prevent migration.
		$stripe_settings                = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['enabled']     = 'yes';
		$stripe_settings['pmc_enabled'] = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		// Mock the API to return a Stripe error on PMC update.
		$this->stripe_api->expects( $this->once() )
			->method( 'update_payment_method_configurations' )
			->willReturn(
				(object) [
					'error' => (object) [
						'type'    => 'invalid_request_error',
						'message' => 'Invalid configuration.',
					],
				]
			);

		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( 'enabled_payment_method_ids', [ 'amazon_pay', 'card' ] );
		$request->set_param( 'is_upe_enabled', true );
		$request->set_param( 'is_stripe_enabled', false );

		$response = $this->controller->update_settings( $request );
		$this->assertEquals( 502, $response->get_status() );
		$this->assertEquals( 'Unable to update payment method configuration.', $response->get_data()['message'] );

		// The failure must not block the other settings: disabling the gateway
		// still went through.
		$this->assertSame( 'no', WC_Stripe_Helper::get_settings( null, 'enabled' ) );
	}

	/**
	 * Test that the PMC update is skipped when enabled_payment_method_ids is absent.
	 *
	 * When the request does not include enabled_payment_method_ids, the settings
	 * endpoint must not call the Stripe PMC API.
	 */
	public function test_update_settings_skips_pmc_update_when_payment_method_ids_absent() {
		// No enabled_payment_method_ids param — PMC update must be skipped entirely.
		$this->stripe_api->expects( $this->never() )
			->method( 'update_payment_method_configurations' );

		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( 'is_upe_enabled', true );
		// Intentionally omit enabled_payment_method_ids.

		$response = $this->controller->update_settings( $request );
		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * Test mode cannot be turned off unless a live account is connected.
	 *
	 * @param bool   $live_connected  Whether live API keys are present.
	 * @param string $expected_option The expected `testmode` option value after the request.
	 *
	 * @dataProvider disable_test_mode_requires_live_connection_provider
	 */
	public function test_disable_test_mode_requires_live_connection( bool $live_connected, string $expected_option ) {
		// Start in test mode.
		$this->get_gateway()->update_option( 'testmode', 'yes' );

		$settings = WC_Stripe_Helper::get_stripe_settings();
		if ( $live_connected ) {
			$settings['publishable_key'] = 'pk_live_1234567890';
			$settings['secret_key']      = 'sk_live_1234567890';
		} else {
			$settings['publishable_key'] = '';
			$settings['secret_key']      = '';
		}
		WC_Stripe_Helper::update_main_stripe_settings( $settings );

		// Attempt to turn test mode off (switch to live).
		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( 'is_test_mode_enabled', false );
		$response = rest_do_request( $request );

		// The request always succeeds; only the saved value differs (soft clamp).
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( $expected_option, $this->get_gateway()->get_option( 'testmode' ) );
	}

	/**
	 * Data provider for `test_disable_test_mode_requires_live_connection`.
	 *
	 * @return array
	 */
	public function disable_test_mode_requires_live_connection_provider(): array {
		return [
			'live connected: switches to live mode' => [ true, 'no' ],
			'live disconnected: stays in test mode' => [ false, 'yes' ],
		];
	}

	/**
	 * Test mode cannot be turned on unless a test account is connected.
	 *
	 * @param bool   $test_connected  Whether test API keys are present.
	 * @param string $expected_option The expected `testmode` option value after the request.
	 *
	 * @dataProvider enable_test_mode_requires_test_connection_provider
	 */
	public function test_enable_test_mode_requires_test_connection( bool $test_connected, string $expected_option ) {
		// Start in live mode.
		$this->get_gateway()->update_option( 'testmode', 'no' );

		$settings = WC_Stripe_Helper::get_stripe_settings();
		if ( $test_connected ) {
			$settings['test_publishable_key'] = 'pk_test_1234567890';
			$settings['test_secret_key']      = 'sk_test_1234567890';
		} else {
			$settings['test_publishable_key'] = '';
			$settings['test_secret_key']      = '';
		}
		WC_Stripe_Helper::update_main_stripe_settings( $settings );

		// Attempt to turn test mode on (switch to test).
		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( 'is_test_mode_enabled', true );
		$response = rest_do_request( $request );

		// The request always succeeds; only the saved value differs (soft clamp).
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( $expected_option, $this->get_gateway()->get_option( 'testmode' ) );
	}

	/**
	 * Data provider for `test_enable_test_mode_requires_test_connection`.
	 *
	 * @return array
	 */
	public function enable_test_mode_requires_test_connection_provider(): array {
		return [
			'test connected: switches to test mode' => [ true, 'yes' ],
			'test disconnected: stays in live mode' => [ false, 'no' ],
		];
	}

	/**
	 * When a single request toggles the mode and changes payment methods, the PMC update must
	 * target the initial mode, i.e. the update should run before the mode is switched.
	 *
	 * @param bool $start_in_test_mode Whether the store starts in test mode.
	 *
	 * @dataProvider provide_test_live_mode_switches
	 */
	public function test_update_settings_updates_pmc_before_switching_mode( bool $start_in_test_mode ): void {
		$this->get_gateway()->update_option( 'testmode', $start_in_test_mode ? 'yes' : 'no' );
		$initial_pmc_id = 'pmc_abcdef_' . ( $start_in_test_mode ? 'test' : 'live' );
		$this->mock_payment_method_configurations( [ 'card' ], [ 'amazon_pay' ], $initial_pmc_id );

		$is_test_mode_during_pmc_update = null;
		$this->stripe_api->expects( $this->once() )
			->method( 'update_payment_method_configurations' )
			->with( $this->equalTo( $initial_pmc_id ) )
			->willReturnCallback(
				function () use ( &$is_test_mode_during_pmc_update ) {
					$is_test_mode_during_pmc_update = WC_Stripe_Mode::is_test();
					return (object) [];
				}
			);

		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( 'enabled_payment_method_ids', [ 'amazon_pay', 'card' ] );
		$request->set_param( 'is_upe_enabled', true );
		$request->set_param( 'is_test_mode_enabled', ! $start_in_test_mode );

		$response = $this->controller->update_settings( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame( $start_in_test_mode, $is_test_mode_during_pmc_update );
		$this->assertSame( ! $start_in_test_mode, WC_Stripe_Mode::is_test() );
	}

	/**
	 * Switching mode must drop the in-memory PMC so later reads in the same request resolve the
	 * new mode's configuration instead of the one loaded for the previous mode.
	 *
	 * @param bool $start_in_test_mode Whether the store starts in test mode.
	 *
	 * @dataProvider provide_test_live_mode_switches
	 */
	public function test_update_settings_clears_in_memory_pmc_when_switching_mode( bool $start_in_test_mode ): void {
		$this->get_gateway()->update_option( 'testmode', $start_in_test_mode ? 'yes' : 'no' );

		WC_Stripe_Database_Cache::set_with_mode( WC_Stripe_Payment_Method_Configurations::CONFIGURATION_CACHE_KEY, (object) [ 'id' => 'pmc_test' ], HOUR_IN_SECONDS, 'test' );
		WC_Stripe_Database_Cache::set_with_mode( WC_Stripe_Payment_Method_Configurations::CONFIGURATION_CACHE_KEY, (object) [ 'id' => 'pmc_live' ], HOUR_IN_SECONDS, 'live' );

		// Load the starting mode's PMC into memory.
		$this->assertSame( $start_in_test_mode ? 'pmc_test' : 'pmc_live', WC_Stripe_Payment_Method_Configurations::get_configuration_id() );

		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( 'is_test_mode_enabled', ! $start_in_test_mode );

		$response = $this->controller->update_settings( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame( $start_in_test_mode ? 'pmc_live' : 'pmc_test', WC_Stripe_Payment_Method_Configurations::get_configuration_id() );
	}

	/**
	 * Data provider for the mode switch tests.
	 *
	 * @see test_update_settings_updates_pmc_before_switching_mode()
	 * @see test_update_settings_clears_in_memory_pmc_when_switching_mode()
	 *
	 * @return array
	 */
	public function provide_test_live_mode_switches(): array {
		return [
			'test to live' => [ true ],
			'live to test' => [ false ],
		];
	}

	/**
	 * Sending the current mode back must not touch the in-memory PMC.
	 *
	 * @param bool $is_test_mode Whether the store is, and stays, in test mode.
	 *
	 * @dataProvider provide_unchanged_modes
	 */
	public function test_update_settings_keeps_in_memory_pmc_when_mode_unchanged( bool $is_test_mode ): void {
		$this->get_gateway()->update_option( 'testmode', $is_test_mode ? 'yes' : 'no' );

		$primary_configuration = new ReflectionProperty( WC_Stripe_Payment_Method_Configurations::class, 'primary_configuration' );
		$primary_configuration->setAccessible( true );
		$cached_pmc = (object) [ 'id' => 'pmc_in_memory' ];
		$primary_configuration->setValue( null, $cached_pmc );

		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( 'is_test_mode_enabled', $is_test_mode );

		$response = $this->controller->update_settings( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame( $is_test_mode, WC_Stripe_Mode::is_test() );
		$this->assertSame( $cached_pmc, $primary_configuration->getValue() );
	}

	/**
	 * Data provider for {@see test_update_settings_keeps_in_memory_pmc_when_mode_unchanged()}.
	 *
	 * @return array
	 */
	public function provide_unchanged_modes(): array {
		return [
			'stays in test mode' => [ true ],
			'stays in live mode' => [ false ],
		];
	}

	/**
	 * Tests for boolean fields.
	 *
	 * @param string $rest_key    REST API key.
	 * @param string $option_name Option name.
	 * @param bool   $inverse     Whether the option is inverse of the REST key.
	 * @dataProvider boolean_field_provider
	 */
	public function test_boolean_fields( string $rest_key, string $option_name, bool $inverse = false ): void {
		// It returns option value under expected key with HTTP code 200.
		$this->get_gateway()->update_option( $option_name, 'yes' );
		$response = $this->rest_get_settings();
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( $inverse ? false : true, $response->get_data()[ $rest_key ] );

		// When option is "yes", return true (or if $inverse, false).
		$this->get_gateway()->update_option( $option_name, 'yes' );
		$this->assertEquals( $inverse ? false : true, $this->rest_get_settings()->get_data()[ $rest_key ] );

		// When option is "no", return false (or if $inverse, true).
		$this->get_gateway()->update_option( $option_name, 'no' );
		$this->assertEquals( $inverse ? true : false, $this->rest_get_settings()->get_data()[ $rest_key ] );

		// Update if new value is boolean.
		$this->get_gateway()->update_option( $option_name, $inverse ? 'yes' : 'no' );

		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( $rest_key, true );
		$response = rest_do_request( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( $inverse ? 'no' : 'yes', $this->get_gateway()->get_option( $option_name ) );

		// Do not update if rest key not present in update request.
		$status_before_request = $this->get_gateway()->get_option( $option_name );

		$request  = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$response = rest_do_request( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( $status_before_request, $this->get_gateway()->get_option( $option_name ) );

		// Return HTTP code 400 if REST value is not boolean.
		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( $rest_key, 'foo' );
		$response = rest_do_request( $request );
		$this->assertEquals( 400, $response->get_status() );
	}

	/**
	 * Tests for enum fields.
	 *
	 * @param string       $rest_key             REST API key.
	 * @param string       $option_name          Option name.
	 * @param string|array $original_valid_value Original valid value.
	 * @param string|array $new_valid_value      New valid value.
	 * @param string|array $new_invalid_value    New invalid value.
	 * @param bool         $is_upe_enabled       Whether UPE is enabled.
	 *
	 * @dataProvider enum_field_provider
	 */
	public function test_enum_fields( $rest_key, $option_name, $original_valid_value, $new_valid_value, $new_invalid_value, $is_upe_enabled = true ) {
		WC_Stripe::get_instance()->account = $this->getMockBuilder( 'WC_Stripe_Account' )
			->disableOriginalConstructor()
			->onlyMethods(
				[
					'get_cached_account_data',
				]
			)
			->getMock();
		WC_Stripe::get_instance()->account->method( 'get_cached_account_data' )->willReturn(
			[
				'capabilities' => [
					'bancontact_payments' => 'active',
					'card_payments'       => 'active',
					'eps_payments'        => 'active',
					'alipay_payments'     => 'active',
					'ideal_payments'      => 'active',
					'p24_payments'        => 'active',
					'sepa_debit_payments' => 'active',
					'boleto_payments'     => 'active',
					'oxxo_payments'       => 'active',
					'link_payments'       => 'active',
				],
			]
		);
		// It returns option value under expected key with HTTP code 200.
		$this->get_gateway()->update_option( $option_name, $original_valid_value );
		$response = $this->rest_get_settings();
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( $original_valid_value, $response->get_data()[ $rest_key ] );

		// Test update works for values within enum.
		$this->get_gateway()->update_option( $option_name, $original_valid_value );

		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( 'is_upe_enabled', $is_upe_enabled );
		$request->set_param( $rest_key, $new_valid_value );
		$response = rest_do_request( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( $new_valid_value, $this->get_gateway()->get_option( $option_name ) );

		// Do not update if rest key not present in update request.
		$this->get_gateway()->update_option( $option_name, $original_valid_value );

		$status_before_request = $this->get_gateway()->get_option( $option_name );
		$request->set_param( 'is_upe_enabled', $is_upe_enabled );
		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		rest_do_request( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( $status_before_request, $this->get_gateway()->get_option( $option_name ) );

		// Test update fails and returns HTTP code 400 for values outside of enum.
		$this->get_gateway()->update_option( $option_name, $original_valid_value );

		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( 'is_upe_enabled', $is_upe_enabled );
		$request->set_param( $rest_key, $new_invalid_value );

		$response = rest_do_request( $request );

		$this->assertEquals( 400, $response->get_status() );
		$this->assertEquals( $original_valid_value, $this->get_gateway()->get_option( $option_name ) );
	}

	public function test_get_settings_returns_available_payment_method_ids() {
		$expected_method_ids = [
			WC_Stripe_Payment_Methods::CARD,
			WC_Stripe_Payment_Methods::ACH,
			WC_Stripe_Payment_Methods::ALIPAY,
			WC_Stripe_Payment_Methods::AMAZON_PAY,
			WC_Stripe_Payment_Methods::KLARNA,
			WC_Stripe_Payment_Methods::AFFIRM,
			WC_Stripe_Payment_Methods::AFTERPAY_CLEARPAY,
			WC_Stripe_Payment_Methods::EPS,
			WC_Stripe_Payment_Methods::BANCONTACT,
			WC_Stripe_Payment_Methods::BOLETO,
			WC_Stripe_Payment_Methods::IDEAL,
			WC_Stripe_Payment_Methods::OXXO,
			WC_Stripe_Payment_Methods::SEPA_DEBIT,
			WC_Stripe_Payment_Methods::P24,
			WC_Stripe_Payment_Methods::MULTIBANCO,
			// 'link', // Link is excluded as it is a express method.
			WC_Stripe_Payment_Methods::WECHAT_PAY,
			WC_Stripe_Payment_Methods::CASHAPP_PAY,
			WC_Stripe_Payment_Methods::ACSS_DEBIT,
		];
		$this->mock_payment_method_configurations( $expected_method_ids, [] );

		$response             = $this->rest_get_settings();
		$available_method_ids = $response->get_data()['available_payment_method_ids'];

		$this->assertEquals(
			$expected_method_ids,
			$available_method_ids
		);
		$this->assertNotContains( WC_Stripe_Payment_Methods::BACS_DEBIT, $available_method_ids );
	}

	public function test_get_settings_returns_ordered_payment_method_ids() {
		WC_Stripe::get_instance()->account = $this->getMockBuilder( 'WC_Stripe_Account' )
													->disableOriginalConstructor()
													->onlyMethods(
														[
															'get_cached_account_data',
															'get_account_country',
														]
													)
													->getMock();

		WC_Stripe::get_instance()->account->method( 'get_cached_account_data' )->willReturn(
			[
				'country'      => 'US',
				'capabilities' => [],
			]
		);

		WC_Stripe::get_instance()->account->method( 'get_account_country' )->willReturn( 'US' );

		// Link and Amazon Pay are excluded as they are express methods only.
		$expected_method_ids = [
			WC_Stripe_Payment_Methods::CARD,
			WC_Stripe_Payment_Methods::ACH,
			WC_Stripe_Payment_Methods::ALIPAY,
			WC_Stripe_Payment_Methods::KLARNA,
			WC_Stripe_Payment_Methods::AFFIRM,
			WC_Stripe_Payment_Methods::AFTERPAY_CLEARPAY,
			WC_Stripe_Payment_Methods::EPS,
			WC_Stripe_Payment_Methods::BANCONTACT,
			WC_Stripe_Payment_Methods::BOLETO,
			WC_Stripe_Payment_Methods::IDEAL,
			WC_Stripe_Payment_Methods::OXXO,
			WC_Stripe_Payment_Methods::SEPA_DEBIT,
			WC_Stripe_Payment_Methods::P24,
			WC_Stripe_Payment_Methods::MULTIBANCO,
			WC_Stripe_Payment_Methods::WECHAT_PAY,
			WC_Stripe_Payment_Methods::CASHAPP_PAY,
			WC_Stripe_Payment_Methods::ACSS_DEBIT,
		];
		$this->mock_payment_method_configurations( $expected_method_ids, [] );

		$response           = $this->rest_get_settings();
		$ordered_method_ids = $response->get_data()['ordered_payment_method_ids'];

		$this->assertEquals(
			$expected_method_ids,
			$ordered_method_ids
		);
		$this->assertNotContains( WC_Stripe_Payment_Methods::BACS_DEBIT, $ordered_method_ids );
	}

	public function test_get_settings_fails_if_user_cannot_manage_woocommerce() {
		$cb = $this->create_can_manage_woocommerce_cap_override( false );
		add_filter( 'user_has_cap', $cb );
		$request  = new WP_REST_Request( 'GET', self::SETTINGS_ROUTE );
		$response = rest_do_request( $request );
		$this->assertEquals( 403, $response->get_status() );
		remove_filter( 'user_has_cap', $cb );

		$cb = $this->create_can_manage_woocommerce_cap_override( true );
		add_filter( 'user_has_cap', $cb );
		$request  = new WP_REST_Request( 'GET', self::SETTINGS_ROUTE );
		$response = rest_do_request( $request );
		$this->assertEquals( 200, $response->get_status() );
		remove_filter( 'user_has_cap', $cb );
	}

	public function test_update_settings_fails_if_user_cannot_manage_woocommerce() {
		$cb = $this->create_can_manage_woocommerce_cap_override( false );
		add_filter( 'user_has_cap', $cb );
		$response = rest_do_request( new WP_REST_Request( 'POST', self::SETTINGS_ROUTE ) );
		$this->assertEquals( 403, $response->get_status() );
		remove_filter( 'user_has_cap', $cb );

		$cb = $this->create_can_manage_woocommerce_cap_override( true );
		add_filter( 'user_has_cap', $cb );
		$response = rest_do_request( new WP_REST_Request( 'POST', self::SETTINGS_ROUTE ) );
		$this->assertEquals( 200, $response->get_status() );
		remove_filter( 'user_has_cap', $cb );
	}

	/**
	 * Tests that Apple Pay and Google Pay can be enabled in the PMC
	 * when payment request is enabled, and card is enabled.
	 */
	public function test_update_settings_enables_apple_pay_google_pay() {
		// Before the update: card and CashApp are enabled, Apple Pay and Google Pay are disabled
		$this->mock_payment_method_configurations(
			[ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::CASHAPP_PAY ],
			[ WC_Stripe_Payment_Methods::APPLE_PAY, WC_Stripe_Payment_Methods::GOOGLE_PAY ]
		);

		// After the update: card, Apple Pay, and Google Pay are enabled, CashApp is disabled
		$this->expect_payment_method_configurations_update(
			[ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::APPLE_PAY, WC_Stripe_Payment_Methods::GOOGLE_PAY ],
			[ WC_Stripe_Payment_Methods::CASHAPP_PAY ]
		);
		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		// Disable CashApp, keep card enabled.
		$request->set_param( 'enabled_payment_method_ids', [ WC_Stripe_Payment_Methods::CARD ] );
		$request->set_param( 'is_upe_enabled', true );
		// Enable Apple Pay and Google Pay.
		$request->set_param( 'is_express_checkout_enabled', true );

		$response = $this->controller->update_settings( $request );
		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * Tests that Apple Pay and Google Pay can only be enabled in the PMC
	 * when payment request is enabled, and card is enabled.
	 */
	public function test_update_settings_enforces_apple_pay_google_pay_requires_card() {
		// Before the update: card, Apple Pay, and Google Pay are enabled, CashApp is disabled
		$this->mock_payment_method_configurations(
			[ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::APPLE_PAY, WC_Stripe_Payment_Methods::GOOGLE_PAY ],
			[ WC_Stripe_Payment_Methods::CASHAPP_PAY ]
		);

		// After the update: CashApp is enabled, card, Apple Pay, and Google Pay are disabled
		$this->expect_payment_method_configurations_update(
			[ WC_Stripe_Payment_Methods::CASHAPP_PAY ],
			[ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::APPLE_PAY, WC_Stripe_Payment_Methods::GOOGLE_PAY ]
		);

		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		// Disable card, enable CashApp.
		$request->set_param( 'enabled_payment_method_ids', [ WC_Stripe_Payment_Methods::CASHAPP_PAY ] );
		$request->set_param( 'is_upe_enabled', true );
		// Enable Apple Pay and Google Pay -- this will be ignored because card is disabled
		$request->set_param( 'is_express_checkout_enabled', true );

		$response = $this->controller->update_settings( $request );
		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * Tests that omitting `enabled_payment_method_ids` from the payload does not
	 * trigger a runtime error when `is_express_checkout_enabled` is also set.
	 */
	public function test_update_settings_accepts_partial_payload_without_enabled_payment_method_ids() {
		$this->mock_payment_method_configurations(
			[ WC_Stripe_Payment_Methods::CARD ],
			[ WC_Stripe_Payment_Methods::APPLE_PAY, WC_Stripe_Payment_Methods::GOOGLE_PAY ]
		);

		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( 'is_upe_enabled', true );
		$request->set_param( 'is_express_checkout_enabled', true );

		$response = $this->controller->update_settings( $request );
		$this->assertEquals( 200, $response->get_status() );
	}

	/**
	 * Tests for the dismiss notice endpoint.
	 *
	 * @param array $request_params    The request parameters.
	 * @param array $expected_options  The expected options to have been updated.
	 * @param array $expected_response The expected response.
	 * @return void
	 *
	 * @dataProvider provide_test_dismiss_notice
	 */
	public function test_dismiss_notice( array $request_params, array $expected_options, array $expected_response ) {
		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE . '/notice' );
		foreach ( $request_params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$updated_stripe_options = [];

		$pre_update_filter = function ( $value, $option_name ) use ( &$updated_stripe_options ) {
			if ( str_starts_with( $option_name, 'wc_stripe_' ) ) {
				$updated_stripe_options[ $option_name ] = $value;
			}
			return $value;
		};
		add_filter( 'pre_update_option', $pre_update_filter, 10, 2 );

		try {
			$response = rest_do_request( $request );

			$this->assertEquals( count( $expected_options ), count( $updated_stripe_options ) );

			foreach ( $expected_options as $option_name => $option_value ) {
				$notice_option = get_option( $option_name );
				$this->assertEquals( $option_value, $notice_option );

				$this->assertArrayHasKey( $option_name, $updated_stripe_options );
				$this->assertEquals( $option_value, $updated_stripe_options[ $option_name ] );
			}

			$this->assertEquals( 200, $response->get_status() );
			$this->assertEquals( $expected_response, $response->get_data() );
		} finally {
			remove_filter( 'pre_update_option', $pre_update_filter, 10 );
		}
	}

	/**
	 * Provider for {@see test_dismiss_notice()}.
	 *
	 * @return array
	 */
	public function provide_test_dismiss_notice() {
		$supported_options = [
			'wc_stripe_show_customization_notice'       => 'wc_stripe_show_customization_notice',
			'wc_stripe_show_optimized_checkout_notice'  => 'wc_stripe_show_optimized_checkout_notice',
			'wc_stripe_show_bnpl_promotion_banner'      => 'wc_stripe_show_bnpl_promotion_banner',
			'wc_stripe_show_oc_promotion_banner'        => 'wc_stripe_show_oc_promotion_banner',
			'wc_stripe_show_ocs_ap_banner'              => 'wc_stripe_show_ocs_ap_banner',
			'wc_stripe_show_ap_only_banner'             => 'wc_stripe_show_ap_only_banner',
			'wc_stripe_show_ocs_only_banner'            => 'wc_stripe_show_ocs_only_banner',
			'wc_stripe_show_stripe_first_method_notice' => 'wc_stripe_show_stripe_first_method_notice',
			'wc_stripe_show_stripe_tax_banner'          => 'wc_stripe_show_stripe_tax_banner',
		];

		$dismissed_result = [
			'result' => 'notice dismissed',
		];

		$test_cases = [
			'empty request'             => [
				'request params'    => [],
				'expected options'  => [],
				'expected response' => [],
			],
			'unsupported request param' => [
				'request params'    => [
					'wc_stripe_test_notice' => 'no',
				],
				'expected options'  => [],
				'expected response' => [],
			],
		];

		foreach ( $supported_options as $request_param => $option_name ) {
			$test_cases[ 'dismiss ' . $request_param . ' notice' ]               = [
				'request params'    => [ $request_param => 'no' ],
				'expected options'  => [ $option_name => 'no' ],
				'expected response' => $dismissed_result,
			];
			$test_cases[ 'dismiss ' . $request_param . ' with empty parameter' ] = [
				'request params'    => [ $request_param => '' ],
				'expected options'  => [ $option_name => 'no' ],
				'expected response' => $dismissed_result,
			];
		}

		$test_cases['dismiss multiple notices'] = [
			'request params'    => [
				'wc_stripe_show_customization_notice'       => 'no',
				'wc_stripe_show_optimized_checkout_notice'  => 'no',
				'wc_stripe_show_stripe_first_method_notice' => 'no',
				'wc_stripe_show_stripe_tax_banner'          => 'no',
			],
			'expected options'  => [
				'wc_stripe_show_customization_notice'       => 'no',
				'wc_stripe_show_optimized_checkout_notice'  => 'no',
				'wc_stripe_show_stripe_first_method_notice' => 'no',
				'wc_stripe_show_stripe_tax_banner'          => 'no',
			],
			'expected response' => $dismissed_result,
		];

		$test_cases['dismiss multiple notices with mixed values'] = [
			'request params'    => [
				'wc_stripe_show_customization_notice'       => 'no',
				'wc_stripe_show_optimized_checkout_notice'  => '',
				'wc_stripe_show_stripe_first_method_notice' => 'no',
				'wc_stripe_show_stripe_tax_banner'          => '',
			],
			'expected options'  => [
				'wc_stripe_show_customization_notice'       => 'no',
				'wc_stripe_show_optimized_checkout_notice'  => 'no',
				'wc_stripe_show_stripe_first_method_notice' => 'no',
				'wc_stripe_show_stripe_tax_banner'          => 'no',
			],
			'expected response' => $dismissed_result,
		];

		return $test_cases;
	}

	/**
	 * Tests for moving Stripe gateways to the top via REST endpoint.
	 */
	public function test_set_stripe_gateways_first() {
		update_option(
			'woocommerce_gateway_order',
			[
				'affirm'      => '0',
				'woopayments' => '1',
				'amazon_pay'  => '2',
				'stripe_sepa' => '3',
				'stripe'      => '4',
				'stripe_eps'  => '5',
				'cod'         => '6',
				'paypal'      => '7',
			]
		);

		$request  = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE . '/set_stripe_gateways_first' );
		$response = rest_do_request( $request );

		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( [ 'result' => 'Stripe moved to first position' ], $response->get_data() );
		$this->assertSame(
			[
				'stripe_sepa' => '0',
				'stripe'      => '1',
				'stripe_eps'  => '2',
				'affirm'      => '3',
				'woopayments' => '4',
				'amazon_pay'  => '5',
				'cod'         => '6',
				'paypal'      => '7',
			],
			get_option( 'woocommerce_gateway_order', [] )
		);
	}

	/**
	 * @dataProvider is_express_checkout_enabled_provider
	 */
	public function test_is_express_checkout_enabled( $is_enabled, $enabled_payment_method_ids, $disabled_payment_method_ids ) {
		$this->mock_payment_method_configurations(
			$enabled_payment_method_ids,
			$disabled_payment_method_ids
		);
		$request  = new WP_REST_Request( 'GET', self::SETTINGS_ROUTE );
		$response = $this->controller->get_settings( $request );
		$this->assertEquals( 200, $response->get_status() );
		$this->assertEquals( $is_enabled, $response->get_data()['is_express_checkout_enabled'] );
	}

	public function is_express_checkout_enabled_provider() {
		return [
			[ true, [ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::GOOGLE_PAY ], [] ],
			[ false, [], [ WC_Stripe_Payment_Methods::GOOGLE_PAY, WC_Stripe_Payment_Methods::APPLE_PAY, WC_Stripe_Payment_Methods::LINK, WC_Stripe_Payment_Methods::AMAZON_PAY ] ],
		];
	}

	/**
	 * Webhook credentials written by the settings hook must survive subsequent gateway saves.
	 *
	 * @dataProvider provide_webhook_reconfiguration_toggles
	 */
	public function test_oc_settings_preserve_reconfigured_webhooks( $oc_enabled, $ap_enabled ) {
		$settings                               = WC_Stripe_Helper::get_stripe_settings();
		$settings['optimized_checkout_element'] = $oc_enabled;
		$settings['adaptive_pricing']           = $ap_enabled;
		foreach ( [ 'live', 'test' ] as $mode ) {
			$prefix                                 = 'test' === $mode ? 'test_' : '';
			$settings[ $prefix . 'webhook_data' ]   = [ 'id' => 'we_' . $mode . '_old' ];
			$settings[ $prefix . 'webhook_secret' ] = 'whsec_' . $mode . '_old';
		}
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		$this->get_gateway()->init_settings();

		$webhook_settings = $this->createMock( WC_Stripe_Webhook_Settings::class );
		$webhook_settings->expects( $this->exactly( 2 ) )
			->method( 'maybe_autoconfigure_webhooks' )->withConsecutive( [ 'live' ], [ 'test' ] )
			->willReturnCallback(
				static function ( $mode ) {
					$prefix                                 = 'test' === $mode ? 'test_' : '';
					$settings                               = WC_Stripe_Helper::get_stripe_settings();
					$settings[ $prefix . 'webhook_data' ]   = [ 'id' => 'we_' . $mode . '_new' ];
					$settings[ $prefix . 'webhook_secret' ] = 'whsec_' . $mode . '_new';
					WC_Stripe_Helper::update_main_stripe_settings( $settings );
					return null;
				}
			);
		WC_Stripe::get_instance()->webhook_settings = $webhook_settings;

		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_body_params(
			[
				'is_oc_enabled' => true,
				'is_ap_enabled' => true,
				'oc_layout'     => 'tabs',
			]
		);
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$stored = WC_Stripe_Helper::get_stripe_settings();
		$this->assertSame( 'tabs', $stored['optimized_checkout_layout'] );
		foreach ( [ 'live', 'test' ] as $mode ) {
			$prefix = 'test' === $mode ? 'test_' : '';
			$this->assertSame( 'we_' . $mode . '_new', $stored[ $prefix . 'webhook_data' ]['id'] );
			$this->assertSame( 'whsec_' . $mode . '_new', $stored[ $prefix . 'webhook_secret' ] );
		}
	}

	public function provide_webhook_reconfiguration_toggles() {
		return [
			'enable AP with OC enabled' => [ 'yes', 'no' ],
			'enable OC with AP enabled' => [ 'no', 'yes' ],
		];
	}

	/**
	 * Turning Optimized Checkout or Adaptive Pricing on or off records the matching Tracks event,
	 * and saving the same value again records nothing.
	 *
	 * @dataProvider provide_oc_ap_toggle_tracks_events
	 *
	 * @param string      $rest_key       REST API key.
	 * @param string      $option_name    Gateway option name.
	 * @param string      $initial_value  Option value before the request.
	 * @param bool        $new_value      Value sent in the request.
	 * @param string|null $expected_event Prefixed Tracks event name, or null when no event is expected.
	 */
	public function test_oc_ap_toggle_records_tracks_event( string $rest_key, string $option_name, string $initial_value, bool $new_value, ?string $expected_event ): void {
		$this->get_gateway()->update_option( $option_name, $initial_value );

		$this->start_capturing_tracks_events();
		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( $rest_key, $new_value );
		$response = rest_do_request( $request );
		$this->stop_capturing_tracks_events();

		$this->assertSame( 200, $response->get_status() );

		$all_toggle_events = [];
		foreach ( [ 'wcstripe_oc_enabled', 'wcstripe_oc_disabled', 'wcstripe_ap_enabled', 'wcstripe_ap_disabled' ] as $event_name ) {
			$events = $this->get_captured_tracks_event_properties( 'wcadmin_' . $event_name );
			if ( ! empty( $events ) ) {
				$all_toggle_events[ 'wcadmin_' . $event_name ] = $events;
			}
		}

		if ( null === $expected_event ) {
			$this->assertSame( [], $all_toggle_events );
			return;
		}

		$this->assertSame( [ $expected_event ], array_keys( $all_toggle_events ) );
		$this->assertCount( 1, $all_toggle_events[ $expected_event ] );

		$logged_event = reset( $all_toggle_events[ $expected_event ] );
		$this->assertSame( 'settings_rest_api', $logged_event['source'] );
		$this->assertSame( WC_STRIPE_VERSION, $logged_event['stripe_version'] );
		$this->assertSame( 1, $logged_event['is_test_mode'] );
	}

	/**
	 * Data provider for `test_oc_ap_toggle_records_tracks_event`.
	 *
	 * @return array
	 */
	public function provide_oc_ap_toggle_tracks_events(): array {
		return [
			'OC turned on'  => [ 'is_oc_enabled', 'optimized_checkout_element', 'no', true, 'wcadmin_wcstripe_oc_enabled' ],
			'OC turned off' => [ 'is_oc_enabled', 'optimized_checkout_element', 'yes', false, 'wcadmin_wcstripe_oc_disabled' ],
			'OC unchanged'  => [ 'is_oc_enabled', 'optimized_checkout_element', 'yes', true, null ],
			'AP turned on'  => [ 'is_ap_enabled', 'adaptive_pricing', 'no', true, 'wcadmin_wcstripe_ap_enabled' ],
			'AP turned off' => [ 'is_ap_enabled', 'adaptive_pricing', 'yes', false, 'wcadmin_wcstripe_ap_disabled' ],
			'AP unchanged'  => [ 'is_ap_enabled', 'adaptive_pricing', 'no', false, null ],
		];
	}

	/**
	 * Data provider for `test_boolean_fields`.
	 *
	 * @return array
	 */
	public function boolean_field_provider(): array {
		return [
			'is_stripe_enabled'                     => [ 'is_stripe_enabled', 'enabled' ],
			'is_oc_enabled'                         => [ 'is_oc_enabled', 'optimized_checkout_element' ],
			'is_ap_enabled'                         => [ 'is_ap_enabled', 'adaptive_pricing' ],
			'is_manual_capture_enabled'             => [ 'is_manual_capture_enabled', 'capture', true ],
			'is_saved_cards_enabled'                => [ 'is_saved_cards_enabled', 'saved_cards' ],
			'is_separate_card_form_enabled'         => [ 'is_separate_card_form_enabled', 'inline_cc_form', true ],
			'is_short_statement_descriptor_enabled' => [
				'is_short_statement_descriptor_enabled',
				'is_short_statement_descriptor_enabled',
			],
			'is_debug_log_enabled'                  => [ 'is_debug_log_enabled', 'logging' ],
		];
	}

	public function stripe_payment_method_configurations_provider() {
		return [
			'amazon_pay' => [ [], [ 'amazon_pay' ] ],
			'card'       => [ [], [ 'card', 'link' ] ],
		];
	}

	/**
	 * The deprecated per-method size params still update the (now shared) size, whichever
	 * method's param is sent.
	 *
	 * @dataProvider provide_legacy_button_size_params
	 *
	 * @param string $legacy_param The deprecated per-method size param name.
	 * @return void
	 */
	public function test_legacy_button_size_params_update_shared_size( string $legacy_param ) {
		// Start from a known size so the assertions prove a real change, not a pre-set value.
		$this->get_gateway()->update_option( 'express_checkout_button_size', 'small' );

		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( 'is_upe_enabled', true );
		$request->set_param( $legacy_param, 'large' );

		$response = rest_do_request( $request );
		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame( 'large', $this->get_gateway()->get_option( 'express_checkout_button_size' ) );
		// The per-method options stay in step so a rollback shows the same size.
		$this->assertSame( 'large', $this->get_gateway()->get_option( 'link_button_size' ) );
		$this->assertSame( 'large', $this->get_gateway()->get_option( 'amazon_pay_button_size' ) );

		// GET keeps exposing the deprecated fields, aliased to the shared size.
		$data = $this->rest_get_settings()->get_data();
		$this->assertSame( 'large', $data['link_button_size'] );
		$this->assertSame( 'large', $data['amazon_pay_button_size'] );
	}

	/**
	 * Data provider for test_legacy_button_size_params_update_shared_size.
	 *
	 * @return array
	 */
	public function provide_legacy_button_size_params(): array {
		return [
			'link'       => [ 'link_button_size' ],
			'amazon_pay' => [ 'amazon_pay_button_size' ],
		];
	}

	/**
	 * When both the shared and a deprecated size param are present, the shared one wins.
	 *
	 * @return void
	 */
	public function test_shared_button_size_param_wins_over_legacy_alias() {
		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( 'is_upe_enabled', true );
		$request->set_param( 'express_checkout_button_size', 'small' );
		$request->set_param( 'amazon_pay_button_size', 'large' );
		$request->set_param( 'link_button_size', 'large' );

		$response = rest_do_request( $request );
		$this->assertEquals( 200, $response->get_status() );
		$this->assertSame( 'small', $this->get_gateway()->get_option( 'express_checkout_button_size' ) );
		$this->assertSame( 'small', $this->get_gateway()->get_option( 'amazon_pay_button_size' ) );
		$this->assertSame( 'small', $this->get_gateway()->get_option( 'link_button_size' ) );
	}

	/**
	 * Each method's locations are stored in its own option, so a rollback to a version
	 * that reads those options directly keeps the merchant's choices, and GET returns
	 * the same flat lists.
	 *
	 * @return void
	 */
	public function test_express_checkout_button_locations_are_stored_per_method() {
		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( 'is_upe_enabled', true );
		$request->set_param( 'express_checkout_button_locations', [ 'product', 'cart' ] );
		$request->set_param( 'link_button_locations', [ 'product', 'checkout' ] );
		$request->set_param( 'amazon_pay_button_locations', [ 'product' ] );

		$response = rest_do_request( $request );
		$this->assertEquals( 200, $response->get_status() );

		$gateway = $this->get_gateway();
		$this->assertSame( [ 'product', 'cart' ], $gateway->get_option( 'express_checkout_button_locations' ) );
		$this->assertSame( [ 'product', 'checkout' ], $gateway->get_option( 'link_button_locations' ) );
		$this->assertSame( [ 'product' ], $gateway->get_option( 'amazon_pay_button_locations' ) );

		$data = $this->rest_get_settings()->get_data();
		$this->assertSame( [ 'product', 'cart' ], $data['express_checkout_button_locations'] );
		$this->assertSame( [ 'product', 'checkout' ], $data['link_button_locations'] );
		$this->assertSame( [ 'product' ], $data['amazon_pay_button_locations'] );
	}

	/**
	 * Saving one method's locations leaves the other methods' options alone, and an
	 * emptied list disables that method without touching the others.
	 *
	 * @return void
	 */
	public function test_express_checkout_button_locations_partial_update_keeps_other_methods() {
		$settings                          = WC_Stripe_Helper::get_stripe_settings();
		$settings['link_button_locations'] = [ 'checkout' ];
		unset( $settings['amazon_pay_button_locations'] );
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		// The gateway caches settings on load; reload so the removed key is really absent.
		$gateway = $this->get_gateway();
		$gateway->init_settings();

		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_param( 'is_upe_enabled', true );
		$request->set_param( 'express_checkout_button_locations', [] );

		$response = rest_do_request( $request );
		$this->assertEquals( 200, $response->get_status() );

		$this->assertSame( [ 'checkout' ], $gateway->get_option( 'link_button_locations' ) );

		$data = $this->rest_get_settings()->get_data();
		$this->assertSame( [], $data['express_checkout_button_locations'] );
		$this->assertSame( [ 'checkout' ], $data['link_button_locations'] );
		// Amazon Pay was never saved, so it keeps the default placement.
		$this->assertSame( [ 'product', 'cart' ], $data['amazon_pay_button_locations'] );
	}

	/**
	 * Data provider for `test_enum_fields`.
	 *
	 * @return array
	 */
	public function enum_field_provider() {
		return [
			'express_checkout_button_theme' => [
				'express_checkout_button_theme',
				'express_checkout_button_theme',
				'dark',
				'light',
				'foo',
			],
			'express_checkout_button_size'  => [
				'express_checkout_button_size',
				'express_checkout_button_size',
				'default',
				'large',
				'foo',
			],
			'express_checkout_button_type'  => [
				'express_checkout_button_type',
				'express_checkout_button_type',
				'buy',
				'book',
				'foo',
			],
			'apple_pay_button_type'         => [ 'apple_pay_button_type', 'apple_pay_button_type', 'buy', 'book', 'foo' ],
			'apple_pay_button_theme'        => [ 'apple_pay_button_theme', 'apple_pay_button_theme', 'dark', 'light', 'foo' ],
			'google_pay_button_type'        => [ 'google_pay_button_type', 'google_pay_button_type', 'buy', 'book', 'foo' ],
			'google_pay_button_theme'       => [ 'google_pay_button_theme', 'google_pay_button_theme', 'dark', 'light', 'foo' ],
			'optimized_checkout_layout'     => [
				'oc_layout',
				'optimized_checkout_layout',
				'accordion',
				'tabs',
				'foo',
				true, // is_upe_enabled
			],
		];
	}

	/**
	 * @param bool $can_manage_woocommerce
	 *
	 * @return Closure
	 */
	private function create_can_manage_woocommerce_cap_override( $can_manage_woocommerce ) {
		return function ( $allcaps ) use ( $can_manage_woocommerce ) {
			$allcaps['manage_woocommerce'] = $can_manage_woocommerce;

			return $allcaps;
		};
	}

	/**
	 * Deregister WooCommerce Blocks REST routes to prevent _doing_it_wrong() notices
	 * after calls to rest_do_request().
	 */
	public function deregister_wc_blocks_rest_api() {
		try {
			if ( ! class_exists( 'Automattic\WooCommerce\Blocks\Package' ) ) {
				throw new Exception( 'This is not WC Blocks >= 2.6.0. Skipping to `catch` block!' );
			}

			/* For WooCommerce Blocks >= 2.6.0: */
			$wc_blocks_rest_api = Package::container()->get( RestApi::class );
			remove_action( 'rest_api_init', [ $wc_blocks_rest_api, 'register_rest_routes' ] );
		} catch ( Exception $e ) {
			/* For WooCommerce Blocks < 2.6.0: */
			remove_action( 'rest_api_init', [ RestApi::class, 'register_rest_routes' ] );
		}
	}

	/**
	 * @return WP_REST_Response
	 */
	private function rest_get_settings() {
		$request = new WP_REST_Request( 'GET', self::SETTINGS_ROUTE );

		return $this->controller->get_settings( $request );
	}

	/**
	 * @return WC_Stripe_UPE_Payment_Gateway
	 */
	private function get_gateway() {
		return self::$gateway;
	}
	/**
	 * An ordinary save cannot overwrite the selections a pending reconciliation is applying.
	 */
	public function test_settings_save_waits_for_resolution(): void {
		PMC_Test_Helper::enable_confirmation_flow();
		$before = WC_Stripe_Helper::get_stripe_settings();
		update_option( 'wc_stripe_pmc_sync_review_lock', time() . ':resolution', false );
		try {
			$result = $this->controller->update_settings( new WP_REST_Request( 'POST', self::SETTINGS_ROUTE ) );
			$this->assertWPError( $result );
			$this->assertSame( 'wc_stripe_settings_busy', $result->get_error_code() );
			$this->assertSame( $before, WC_Stripe_Helper::get_stripe_settings() );
		} finally {
			delete_option( 'wc_stripe_pmc_sync_review_lock' );
		}
	}

	/**
	 * A repeated full-object save must not let combined echoes undo individual choices.
	 *
	 * @since x.x.x
	 * @dataProvider wallet_save_provider
	 */
	public function test_wallet_save_precedence( ?bool $flag, array $expected_enabled, array $expected_locations ): void {
		$settings = WC_Stripe_Helper::get_stripe_settings();
		$settings = array_merge(
			$settings,
			[
				'pmc_enabled'                       => 'no',
				'express_checkout'                  => 'yes',
				'express_checkout_button_locations' => [ 'product', 'cart' ],
			]
		);
		unset( $settings['apple_pay_enabled'], $settings['google_pay_enabled'], $settings['apple_pay_button_locations'], $settings['google_pay_button_locations'] );
		WC_Stripe::get_instance()->update_settings( $settings );
		$this->get_gateway()->init_settings();
		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		foreach ( [
			'is_express_checkout_enabled'       => false,
			'express_checkout_button_locations' => [ 'cart' ],
			'is_apple_pay_enabled'              => true,
			'is_google_pay_enabled'             => false,
			'apple_pay_button_locations'        => [ 'product' ],
			'google_pay_button_locations'       => [],
			'link_button_locations'             => [ 'checkout' ],
		] as $key => $value ) {
			$request->set_param( $key, $value );
		}
		if ( null !== $flag ) {
			$request->set_param( 'uses_wallet_fields', $flag );
		}
		for ( $i = 0; $i < 2; ++$i ) {
			$this->assertSame( 200, rest_do_request( $request )->get_status() );
			$data = $this->controller->get_settings()->get_data();
			$this->assertSame( $expected_enabled, [ $data['is_apple_pay_enabled'], $data['is_google_pay_enabled'] ] );
			$this->assertSame( $expected_locations, [ $data['apple_pay_button_locations'], $data['google_pay_button_locations'] ] );
			$this->assertSame( [ 'checkout' ], $data['link_button_locations'] );
			$this->assertArrayNotHasKey( 'uses_wallet_fields', $data );
		}
	}

	public function wallet_save_provider(): array {
		return [
			'modern'              => [ true, [ true, false ], [ [ 'product' ], [] ] ],
			'legacy false flag'   => [ false, [ false, false ], [ [ 'cart' ], [ 'cart' ] ] ],
			'legacy missing flag' => [ null, [ false, false ], [ [ 'cart' ], [ 'cart' ] ] ],
		];
	}

	public function test_unchanged_wallet_save_does_not_seed_keys_or_apply_legacy_echoes(): void {
		$settings                                      = WC_Stripe_Helper::get_stripe_settings();
		$settings['pmc_enabled']                       = 'no';
		$settings['express_checkout']                  = 'yes';
		$settings['express_checkout_button_locations'] = [ 'product', 'cart' ];
		$keys = [ 'apple_pay_enabled', 'google_pay_enabled', 'apple_pay_button_locations', 'google_pay_button_locations' ];
		foreach ( $keys as $key ) {
			unset( $settings[ $key ] );
			$this->assertArrayNotHasKey( $key, $this->get_gateway()->get_form_fields() );
		}
		WC_Stripe::get_instance()->update_settings( $settings );
		$this->get_gateway()->init_settings();
		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_body_params(
			[
				'uses_wallet_fields'                => true,
				'is_apple_pay_enabled'              => true,
				'is_google_pay_enabled'             => true,
				'apple_pay_button_locations'        => [ 'cart', 'product' ],
				'google_pay_button_locations'       => [ 'product', 'cart' ],
				'is_express_checkout_enabled'       => false,
				'express_checkout_button_locations' => [],
			]
		);
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$saved = WC_Stripe_Helper::get_stripe_settings();
		foreach ( $keys as $key ) {
			$this->assertArrayNotHasKey( $key, $saved );
		}
		$this->assertSame( 'yes', $saved['express_checkout'] );
		$this->assertSame( [ 'product', 'cart' ], $saved['express_checkout_button_locations'] );
	}

	/**
	 * Omitting a sibling or echoing a legacy aggregate must not turn on that sibling.
	 *
	 * @since x.x.x
	 * @dataProvider wallet_pmc_request_provider
	 */
	public function test_wallet_pmc_save( array $params, array $enabled ): void {
		$this->mock_payment_method_configurations( [ 'card', 'apple_pay' ], [ 'google_pay' ] );
		$this->expect_payment_method_configurations_update( $enabled, array_diff( [ 'card', 'apple_pay', 'google_pay' ], $enabled ) );
		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_body_params(
			array_merge(
				[
					'enabled_payment_method_ids' => [ 'card' ],
					'is_upe_enabled'             => true,
				],
				$params
			)
		);
		$this->assertSame( 200, $this->controller->update_settings( $request )->get_status() );
	}

	public function wallet_pmc_request_provider(): array {
		return [
			'keep omitted wallets'        => [ [], [ 'card', 'apple_pay' ] ],
			'legacy true keeps split'     => [ [ 'is_express_checkout_enabled' => true ], [ 'card', 'apple_pay' ] ],
			'legacy false overrides echo' => [
				[
					'is_express_checkout_enabled' => false,
					'is_apple_pay_enabled'        => true,
				],
				[ 'card' ],
			],
			'Google only'                 => [
				[
					'uses_wallet_fields'          => true,
					'is_express_checkout_enabled' => false,
					'is_apple_pay_enabled'        => false,
					'is_google_pay_enabled'       => true,
				],
				[ 'card', 'google_pay' ],
			],
			'both'                        => [ [ 'is_google_pay_enabled' => true ], [ 'card', 'apple_pay', 'google_pay' ] ],
			'neither'                     => [ [ 'is_apple_pay_enabled' => false ], [ 'card' ] ],
			'card prerequisite'           => [
				[
					'enabled_payment_method_ids' => [],
					'is_apple_pay_enabled'       => true,
					'is_google_pay_enabled'      => true,
				],
				[],
			],
		];
	}

	public function test_failed_wallet_enable_still_saves_wallet_locations(): void {
		$this->get_gateway()->update_option( 'express_checkout_button_locations', [ 'product', 'cart' ] );
		$this->mock_payment_method_configurations( [ 'card', 'apple_pay' ], [ 'google_pay' ] );
		$this->stripe_api->method( 'update_payment_method_configurations' )->willReturn( (object) [ 'error' => (object) [ 'message' => 'Rejected' ] ] );
		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_body_params(
			[
				'uses_wallet_fields'         => true,
				'enabled_payment_method_ids' => [ 'card' ],
				'is_upe_enabled'             => true,
				'is_apple_pay_enabled'       => false,
				'is_google_pay_enabled'      => true,
				'apple_pay_button_locations' => [ 'checkout' ],
				'apple_pay_button_theme'     => 'light',
			]
		);
		$this->assertSame( 502, $this->controller->update_settings( $request )->get_status() );
		$settings = WC_Stripe_Helper::get_stripe_settings();
		$this->assertSame( 'yes', $settings['apple_pay_enabled'] );
		$this->assertSame( 'no', $settings['google_pay_enabled'] );
		$this->assertSame( [ 'checkout' ], $settings['apple_pay_button_locations'] );
		$this->assertSame( [ 'product', 'cart' ], $settings['google_pay_button_locations'] );
		$this->assertSame( 'light', $settings['apple_pay_button_theme'] );
	}

	/**
	 * @since x.x.x
	 * @dataProvider wallet_appearance_save_provider
	 */
	public function test_wallet_appearance_save( string $attribute, array $overrides, array $params, array $expected_overrides, string $expected_shared ): void {
		$settings                                  = WC_Stripe::get_instance()->get_settings();
		$settings['express_checkout_button_type']  = 'buy';
		$settings['express_checkout_button_theme'] = 'dark';
		$settings['express_checkout_button_size']  = 'large';
		$other_attribute                           = 'type' === $attribute ? 'theme' : 'type';
		$other_value                               = 'type' === $attribute ? 'light' : 'book';
		foreach ( [ 'apple_pay', 'google_pay' ] as $wallet ) {
			$key = $wallet . '_button_' . $attribute;
			unset( $settings[ $key ] );
			if ( array_key_exists( $wallet, $overrides ) ) {
				$settings[ $key ] = $overrides[ $wallet ];
			}
			$settings[ $wallet . '_button_' . $other_attribute ] = $other_value;
			$this->assertArrayNotHasKey( $key, $this->get_gateway()->get_form_fields() );
		}
		WC_Stripe::get_instance()->update_settings( $settings );
		$this->get_gateway()->init_settings();

		$data = $this->rest_get_settings()->get_data();
		foreach ( [ 'apple_pay', 'google_pay' ] as $wallet ) {
			$this->assertSame( $overrides[ $wallet ] ?? $settings[ 'express_checkout_button_' . $attribute ], $data[ $wallet . '_button_' . $attribute ] );
		}

		$request = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_body_params( $params );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$saved = WC_Stripe::get_instance()->get_settings();
		$data  = $this->rest_get_settings()->get_data();
		foreach ( [ 'apple_pay', 'google_pay' ] as $wallet ) {
			$key = $wallet . '_button_' . $attribute;
			if ( array_key_exists( $wallet, $expected_overrides ) ) {
				$this->assertSame( $expected_overrides[ $wallet ], $saved[ $key ] );
			} else {
				$this->assertArrayNotHasKey( $key, $saved );
			}
			$this->assertSame( $expected_overrides[ $wallet ] ?? $expected_shared, $data[ $key ] );
			$this->assertSame( $other_value, $saved[ $wallet . '_button_' . $other_attribute ] );
		}
		$this->assertSame( $expected_shared, $saved[ 'express_checkout_button_' . $attribute ] );
		$this->assertSame( 'large', $data['express_checkout_button_size'] );
		$this->assertSame( 'large', $data['link_button_size'] );
		$this->assertSame( 'large', $data['amazon_pay_button_size'] );
	}

	public function wallet_appearance_save_provider(): array {
		$cases = [];
		foreach ( [
			'type'  => [ 'buy', 'book', 'donate' ],
			'theme' => [ 'dark', 'light', 'light-outline' ],
		] as $attribute => $values ) {
			list( $original, $apple_value, $google_value ) = $values;
			$legacy                                        = 'express_checkout_button_' . $attribute;
			$apple                                    = 'apple_pay_button_' . $attribute;
			$google                                   = 'google_pay_button_' . $attribute;
			$overrides                                = [
				'apple_pay'  => $apple_value,
				'google_pay' => $google_value,
			];
			$cases[ $attribute . ': missing fields' ] = [ $attribute, $overrides, [], $overrides, $original ];
			$cases[ $attribute . ': unchanged modern save' ]   = [
				$attribute,
				[],
				[
					'uses_wallet_fields' => true,
					$legacy              => $apple_value,
					$apple               => $original,
					$google              => $original,
				],
				[],
				$original,
			];
			$cases[ $attribute . ': independent modern save' ] = [
				$attribute,
				[],
				[
					'uses_wallet_fields' => true,
					$legacy              => $google_value,
					$apple               => $apple_value,
					$google              => $google_value,
				],
				$overrides,
				$original,
			];
			$cases[ $attribute . ': Apple-only save' ]         = [ $attribute, [ 'google_pay' => $google_value ], [ $apple => $apple_value ], $overrides, $original ];
			$cases[ $attribute . ': Google-only save' ]        = [ $attribute, [ 'apple_pay' => $apple_value ], [ $google => $google_value ], $overrides, $original ];
			$cases[ $attribute . ': repeat modern save' ]      = [
				$attribute,
				[ 'apple_pay' => $apple_value ],
				[
					'uses_wallet_fields' => true,
					$legacy              => $google_value,
					$apple               => $apple_value,
					$google              => $original,
				],
				[ 'apple_pay' => $apple_value ],
				$original,
			];
			$cases[ $attribute . ': unchanged legacy save' ]   = [
				$attribute,
				$overrides,
				[
					$legacy => $original,
					$apple  => $apple_value,
					$google => $google_value,
				],
				$overrides,
				$original,
			];
			$cases[ $attribute . ': changed legacy save' ]     = [
				$attribute,
				$overrides,
				[
					$legacy => $apple_value,
					$apple  => $apple_value,
					$google => $google_value,
				],
				[],
				$apple_value,
			];
			$cases[ $attribute . ': explicit legacy save' ]    = [
				$attribute,
				$overrides,
				[
					'uses_wallet_fields' => false,
					$legacy              => $google_value,
					$apple               => $apple_value,
					$google              => $google_value,
				],
				[],
				$google_value,
			];
		}
		return $cases;
	}

	public function test_full_settings_save_does_not_seed_wallet_appearance(): void {
		$settings                = WC_Stripe::get_instance()->get_settings();
		$settings['pmc_enabled'] = 'no';
		$keys                    = [ 'apple_pay_button_type', 'apple_pay_button_theme', 'google_pay_button_type', 'google_pay_button_theme' ];
		foreach ( $keys as $key ) {
			unset( $settings[ $key ] );
		}
		WC_Stripe::get_instance()->update_settings( $settings );
		$this->get_gateway()->init_settings();
		$data                         = $this->rest_get_settings()->get_data();
		$data['uses_wallet_fields']   = true;
		$data['is_debug_log_enabled'] = ! $data['is_debug_log_enabled'];
		$request                      = new WP_REST_Request( 'POST', self::SETTINGS_ROUTE );
		$request->set_body_params( $data );
		$this->assertSame( 200, rest_do_request( $request )->get_status() );
		$saved = WC_Stripe::get_instance()->get_settings();
		foreach ( $keys as $key ) {
			$this->assertArrayNotHasKey( $key, $saved );
		}
		$this->assertSame( $data['is_debug_log_enabled'] ? 'yes' : 'no', $saved['logging'] );
	}
}
