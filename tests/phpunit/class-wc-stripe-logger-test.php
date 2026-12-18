<?php

/**
 * These tests make assertions against class WC_Stripe_Logger.
 *
 * Class WC_Stripe_Logger_Test.
 */
class WC_Stripe_Logger_Test extends WP_UnitTestCase {
	/**
	 * Test for `can_log`.
	 *
	 * @return void
	 */
	public function test_can_log() {
		$this->assertFalse( WC_Stripe_Logger::can_log() );

		$stripe_settings            = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['logging'] = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$this->assertTrue( WC_Stripe_Logger::can_log() );
	}

	/**
	 * Tests {@see WC_Stripe_Logger::can_log()} calls the 'wc_stripe_logger_can_log' filter
	 * with the correct arguments.
	 *
	 * @dataProvider provide_log_level_inputs
	 * @param string|null $log_level_input The log level to test.
	 * @return void
	 */
	public function test_can_log_calls_filter_correctly( ?string $log_level_input = null ): void {
		$stripe_settings = WC_Stripe_Helper::get_stripe_settings();
		unset( $stripe_settings['logging'] );
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$captured_can_log          = null;
		$captured_log_level        = null;
		$captured_calling_class    = null;
		$captured_calling_function = null;

		$filter = function ( $can_log, $log_level, $calling_class, $calling_function ) use ( &$captured_can_log, &$captured_calling_class, &$captured_calling_function, &$captured_log_level ) {
			$captured_can_log          = $can_log;
			$captured_calling_class    = $calling_class;
			$captured_calling_function = $calling_function;
			$captured_log_level        = $log_level;

			return $can_log;
		};
		add_filter( 'wc_stripe_logger_can_log', $filter, 10, 4 );

		$result = WC_Stripe_Logger::can_log( $log_level_input );

		remove_filter( 'wc_stripe_logger_can_log', $filter, 10 );

		$this->assertFalse( $result );
		$this->assertFalse( $captured_can_log );
		$this->assertEquals( $log_level_input, $captured_log_level );
		$this->assertEquals( self::class, $captured_calling_class );
		$this->assertEquals( __FUNCTION__, $captured_calling_function );
	}

	/**
	 * Provides the log level inputs for the {@see test_can_log_calls_filter_correctly()} test.
	 *
	 * @return array The log level inputs.
	 */
	public function provide_log_level_inputs(): array {
		return [
			'null'    => [ null ],
			'warning' => [ 'warning' ],
			'notice'  => [ 'notice' ],
			'info'    => [ 'info' ],
			'debug'   => [ 'debug' ],
		];
	}

	/**
	 * Tests {@see WC_Stripe_Logger::can_log()} correctly normalizes the value returned
	 * from the 'wc_stripe_logger_can_log' filter.
	 *
	 * @dataProvider provide_log_level_and_filter_return_scenarios
	 * @param string|null $log_level_input     The log level to test.
	 * @param mixed       $filter_return_value The value to return from the 'wc_stripe_logger_can_log' filter.
	 * @param bool        $expected_result     The expected result of the can_log() call.
	 * @return void
	 */
	public function test_can_log_normalizes_filter_return_value( ?string $log_level_input, $filter_return_value, bool $expected_result ): void {
		$stripe_settings = WC_Stripe_Helper::get_stripe_settings();
		unset( $stripe_settings['logging'] );
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$filter = function ( $can_log ) use ( $filter_return_value ) {
			return $filter_return_value;
		};
		add_filter( 'wc_stripe_logger_can_log', $filter, 10, 1 );

		$result = WC_Stripe_Logger::can_log( $log_level_input );

		remove_filter( 'wc_stripe_logger_can_log', $filter, 10 );

		$this->assertEquals( $expected_result, $result );
	}

	/**
	 * Provides the log level and filter values for the {@see test_can_log_normalizes_filter_return_value()} test.
	 *
	 * @return array The log level inputs and filter return values.
	 */
	public function provide_log_level_and_filter_return_scenarios(): array {
		return [
			'null log level, null filter'          => [ null, null, false ],
			'null log level, 0 filter'             => [ null, 0, false ],
			'null log level, [ true ] filter'      => [ null, [ true ], false ],
			'warning log level, false filter'      => [ 'warning', false, false ],
			'warning log level, 1 filter'          => [ 'warning', 1, false ],
			'notice log level, true filter'        => [ 'notice', true, true ],
			"notice log level, '0' filter"         => [ 'notice', '0', false ],
			"info log level, 'false' filter"       => [ 'info', 'false', false ],
			"info log level, 'true' filter"        => [ 'info', 'true', false ],
			'debug log level, empty string filter' => [ 'debug', '', false ],
			"debug log level, '1' filter"          => [ 'debug', '1', false ],
			'debug log level, array filter'        => [ 'debug', [], false ],
		];
	}

	/**
	 * Tests that the logger methods which call {@see WC_Stripe_Logger::can_log()} trigger
	 * the wc_stripe_logger_can_log filter as expected.
	 *
	 * @dataProvider provide_logger_methods_that_call_can_log
	 * @param string $logger_method The logger method to test.
	 * @return void
	 */
	public function test_logger_methods_call_filter_correctly( string $logger_method ): void {
		$stripe_settings = WC_Stripe_Helper::get_stripe_settings();
		unset( $stripe_settings['logging'] );
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$captured_can_log          = null;
		$captured_log_level        = null;
		$captured_calling_class    = null;
		$captured_calling_function = null;

		$filter = function ( $can_log, $log_level, $calling_class, $calling_function ) use ( &$captured_can_log, &$captured_calling_class, &$captured_calling_function, &$captured_log_level ) {
			$captured_can_log          = $can_log;
			$captured_calling_class    = $calling_class;
			$captured_calling_function = $calling_function;
			$captured_log_level        = $log_level;

			return true;
		};
		add_filter( 'wc_stripe_logger_can_log', $filter, 10, 4 );

		$mock_message = 'test message: ' . $logger_method;

		$mock_logger = $this->getMockBuilder( WC_Logger::class )->getMock();
		$mock_logger->expects( $this->once() )
			->method( $logger_method )
			->with( $mock_message, $this->isType( 'array' ) );

		WC_Stripe_Logger::$logger = $mock_logger;

		call_user_func( [ WC_Stripe_Logger::class, $logger_method ], $mock_message );

		remove_filter( 'wc_stripe_logger_can_log', $filter, 10 );
		WC_Stripe_Logger::$logger = null;

		$this->assertFalse( $captured_can_log );
		$this->assertEquals( $logger_method, $captured_log_level );
		$this->assertEquals( self::class, $captured_calling_class );
		$this->assertEquals( __FUNCTION__, $captured_calling_function );
	}

	/**
	 * Provides the logger methods that call {@see WC_Stripe_Logger::can_log()}.
	 * Data provider for {@see test_logger_methods_call_filter_correctly()}.
	 *
	 * @return array The logger methods.
	 */
	public function provide_logger_methods_that_call_can_log(): array {
		return [
			'warning' => [ 'warning' ],
			'notice'  => [ 'notice' ],
			'info'    => [ 'info' ],
			'debug'   => [ 'debug' ],
		];
	}
	public function test_redaction_handles_object_properties_and_cycles_without_mutation() {
		$data        = new class() {
			protected $email = 'private@example.com';
			public $child;
		};
		$data->child = $data;
		$redacted    = WC_Stripe_Logger::redact_sensitive_data( $data );
		$this->assertSame( '[REDACTED]', $redacted["\0*\0email"] );
		$this->assertStringNotContainsString( 'private@example.com', print_r( $redacted, true ) );
		$this->assertSame( $data, $data->child );
		$this->assertSame( 'private@example.com', ( (array) $data )["\0*\0email"] );

		$array          = [ 'email' => 'private@example.com' ];
		$array['child'] = &$array;
		$this->assertStringNotContainsString( 'private@example.com', print_r( WC_Stripe_Logger::redact_sensitive_data( $array ), true ) );
		$this->assertSame( 'private@example.com', $array['email'] );
	}

	public function test_redaction_masks_non_public_card_properties_without_mutation() {
		$card = new class() {
			protected $number = '4242424242424242';
			private $cvc      = '123';
			public $brand     = 'visa';
			public $cvc_check = 'pass';
		};

		$original                                        = (array) $card;
		$expected                                        = $original;
		$expected["\0*\0number"]                         = '[REDACTED]';
		$expected[ "\0" . get_class( $card ) . "\0cvc" ] = '[REDACTED]';

		$this->assertSame( [ 'card' => $expected ], WC_Stripe_Logger::redact_sensitive_data( [ 'card' => $card ] ) );
		$this->assertSame( $original, (array) $card );
	}

	/**
	 * @dataProvider provide_credential_masks
	 */
	public function test_credential_mask_compatibility( string $value, string $expected ) {
		$this->assertSame( $expected, WC_Stripe_Logger::redact_string( $value ) );

		$context = [
			'code'          => $value,
			'state'         => $value,
			'_wpnonce'      => $value,
			'client_secret' => $value,
			'email'         => 'private@example.com',
		];
		$normal  = WC_Stripe_Logger::redact_sensitive_data( $context );
		$this->assertSame( $value, $normal['code'] );
		$this->assertSame( $value, $normal['state'] );
		$this->assertSame( $value, $normal['_wpnonce'] );
		$this->assertSame( $expected, $normal['client_secret'] );
		$this->assertSame( '[REDACTED]', $normal['email'] );
	}

	public function provide_credential_masks() {
		return [
			'nonce'  => [ '1234567890', '123...890' ],
			'secret' => [ 'pi_example_secret_for_confirmation', 'pi_examp...mation' ],
			'short'  => [ '123', '[REDACTED]' ],
		];
	}

	/**
	 * Personal and payment details are replaced in full, credentials stay partially masked,
	 * and the redacted copy leaves the given data untouched.
	 *
	 * @dataProvider provide_redact_sensitive_data_cases
	 */
	public function test_redact_sensitive_data_replaces_personal_data( $data, $expected ) {
		$original = wp_json_encode( $data );

		$this->assertSame( $expected, WC_Stripe_Logger::redact_sensitive_data( $data ) );
		$this->assertSame( $original, wp_json_encode( $data ) );
	}

	public function provide_redact_sensitive_data_cases() {
		return [
			'form credentials'   => [
				'client_secret=pi_example_secret_for_confirmation&amount=1000&secret_key=123',
				'client_secret=pi_examp...mation&amount=1000&secret_key=[REDACTED]',
			],
			'form personal data' => [
				'email=jenny%40example.com&amount=1000&phone=%2B15555550123&client_secret=pi_example_secret_for_confirmation',
				'email=[REDACTED]&amount=1000&phone=[REDACTED]&client_secret=pi_examp...mation',
			],
			'form nested fields' => [
				'billing_details%5Baddress%5D%5Bline1%5D=510+Townsend+St&metadata[customer_email]=jenny%40example.com',
				'billing_details%5Baddress%5D%5Bline1%5D=[REDACTED]&metadata[customer_email]=[REDACTED]',
			],
			'form card fields'   => [
				'payment_method_data%5Bcard%5D%5Bnumber%5D=4242424242424242&card[cvc]=123&card[brand]=visa&card[cvc_check]=pass&number=42',
				'payment_method_data%5Bcard%5D%5Bnumber%5D=[REDACTED]&card[cvc]=[REDACTED]&card[brand]=visa&card[cvc_check]=pass&number=42',
			],
			'form repeated keys' => [
				'email=jenny%40example.com&email=other%40example.com&currency=usd',
				'email=[REDACTED]&email=[REDACTED]&currency=usd',
			],
			'form empty fields'  => [
				'email=&card%5Bcvc%5D=&code=card_declined&state=failed',
				'email=&card%5Bcvc%5D=&code=card_declined&state=failed',
			],
			'form unrelated'     => [
				'not_email=jenny%40example.com&metadata[order_ref]=INV%2F42&amount=1000',
				'not_email=jenny%40example.com&metadata[order_ref]=INV%2F42&amount=1000',
			],
			'form encoded keys'  => [
				'%65mail=jenny%40example.com&%6Eame=Jenny+Rosen',
				'%65mail=[REDACTED]&%6Eame=[REDACTED]',
			],
			'URL personal data'  => [
				'https://example.com/?amount=1000&email=jenny%40example.com#return',
				'https://example.com/?amount=1000&email=[REDACTED]#return',
			],
			'URL first field'    => [
				'https://example.com/?client_secret=pi_example_secret_for_confirmation#return',
				'https://example.com/?client_secret=pi_examp...mation#return',
			],
			'URL later field'    => [
				'https://example.com/?amount=1000&client_secret=pi_example_secret_for_confirmation',
				'https://example.com/?amount=1000&client_secret=pi_examp...mation',
			],
			'empty credential'   => [
				'client_secret=&amount=1000',
				'client_secret=&amount=1000',
			],
			'different key'      => [
				'not_client_secret=example&amount=1000',
				'not_client_secret=example&amount=1000',
			],
			'verified owner'     => [
				(object) [
					'id'    => 'src_example',
					'owner' => (object) [
						'verified_email'   => 'jenny.rosen@example.com',
						'verified_phone'   => '+15555550123',
						'verified_address' => (object) [
							'line1'       => '510 Townsend St',
							'postal_code' => '94103',
						],
					],
				],
				[
					'id'    => 'src_example',
					'owner' => [
						'verified_email'   => '[REDACTED]',
						'verified_phone'   => '[REDACTED]',
						'verified_address' => '[REDACTED]',
					],
				],
			],
			'unverified owner'   => [
				[
					'id'    => 'src_example',
					'owner' => [
						'verified_email'   => null,
						'verified_phone'   => null,
						'verified_address' => null,
					],
				],
				[
					'id'    => 'src_example',
					'owner' => [
						'verified_email'   => null,
						'verified_phone'   => null,
						'verified_address' => null,
					],
				],
			],
			'scalar value'       => [
				[
					'id'    => 'cus_example',
					'email' => 'jenny.rosen@example.com',
				],
				[
					'id'    => 'cus_example',
					'email' => '[REDACTED]',
				],
			],
			'structured value'   => [
				[ 'billing_details' => [ 'address' => [ 'city' => 'San Francisco' ] ] ],
				[ 'billing_details' => '[REDACTED]' ],
			],
			'nested objects'     => [
				(object) [
					'number' => 42,
					'card'   => (object) [
						'number'    => '4242424242424242',
						'cvc'       => '123',
						'cvc_check' => 'pass',
						'brand'     => 'visa',
						'last4'     => '4242',
						'exp_month' => 12,
					],
				],
				[
					'number' => 42,
					'card'   => [
						'number'    => '[REDACTED]',
						'cvc'       => '[REDACTED]',
						'cvc_check' => 'pass',
						'brand'     => 'visa',
						'last4'     => '[REDACTED]',
						'exp_month' => '[REDACTED]',
					],
				],
			],
			'list of objects'    => [
				[ 'data' => [ (object) [ 'name' => 'Jenny Rosen' ], (object) [ 'name' => null ] ] ],
				[ 'data' => [ [ 'name' => '[REDACTED]' ], [ 'name' => null ] ] ],
			],
			'empty values'       => [
				[
					'card'     => [
						'number' => null,
						'cvc'    => '',
					],
					'phone'    => '',
					'shipping' => null,
					'address'  => [],
				],
				[
					'card'     => [
						'number' => null,
						'cvc'    => '',
					],
					'phone'    => '',
					'shipping' => null,
					'address'  => [],
				],
			],
			'credential and PII' => [
				[
					'client_secret' => 'pi_example_secret_for_confirmation',
					'description'   => 'Name: Jenny Rosen, Guest',
				],
				[
					'client_secret' => 'pi_examp...mation',
					'description'   => '[REDACTED]',
				],
			],
			'other known fields' => [
				[
					'id'                   => 'pm_example',
					'tax_id'               => '000.000.000-00',
					'dob'                  => [
						'day'   => 1,
						'month' => 2,
						'year'  => 1990,
					],
					'cashtag'              => '$jennyrosen',
					'verified_name'        => 'Jenny Rosen',
					'dynamic_last4'        => '4242',
					'shipping_address_zip' => '94103',
					'query'                => "name:'Jenny Rosen' AND email:'jenny.rosen@example.com'",
				],
				[
					'id'                   => 'pm_example',
					'tax_id'               => '[REDACTED]',
					'dob'                  => '[REDACTED]',
					'cashtag'              => '[REDACTED]',
					'verified_name'        => '[REDACTED]',
					'dynamic_last4'        => '[REDACTED]',
					'shipping_address_zip' => '[REDACTED]',
					'query'                => '[REDACTED]',
				],
			],
		];
	}
}
