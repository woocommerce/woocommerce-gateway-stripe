<?php

/**
 * These tests make assertions against class WC_Stripe_Logger.
 *
 * Class WC_Stripe_Logger_Test.
 */
class WC_Stripe_Logger_Test extends WP_UnitTestCase {
	private $original_server;

	private $original_logger;

	private $original_request_id;

	private $original_sequence;

	public function set_up(): void {
		parent::set_up();

		$this->original_server     = $_SERVER;
		$this->original_logger     = WC_Stripe_Logger::$logger;
		$this->original_request_id = $this->get_private_static_property( 'request_id' );
		$this->original_sequence   = $this->get_private_static_property( 'sequence' );
		$_SERVER                   = [];
		WC_Stripe_Logger::$logger  = null;
		$this->reset_request_state();
	}

	public function tear_down(): void {
		$_SERVER                  = $this->original_server;
		WC_Stripe_Logger::$logger = $this->original_logger;
		$this->set_private_static_property( 'request_id', $this->original_request_id );
		$this->set_private_static_property( 'sequence', $this->original_sequence );

		parent::tear_down();
	}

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
			->with(
				$this->callback(
					static function ( $message ) use ( $mock_message ) {
						return is_string( $message ) && preg_match( '/^[0-9a-f-]{36}-\d{4} ' . preg_quote( $mock_message, '/' ) . '$/', $message );
					}
				),
				$this->isType( 'array' )
			);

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

	/**
	 * @dataProvider provide_additional_personal_data_fields
	 */
	public function test_redaction_masks_additional_personal_data_fields( string $field, string $value ) {
		$details  = [
			$field => $value,
			'id'   => 'pm_example',
		];
		$redacted = [
			$field => '[REDACTED]',
			'id'   => 'pm_example',
		];
		$data     = [
			'array'  => $details,
			'object' => (object) $details,
			'empty'  => [ $field => '' ],
			'null'   => [ $field => null ],
			'form'   => 'details%5B' . $field . '%5D=' . rawurlencode( $value ) . '&' . $field . '=&status=failed',
		];
		$original = wp_json_encode( $data );

		$this->assertSame(
			[
				'array'  => $redacted,
				'object' => $redacted,
				'empty'  => [ $field => '' ],
				'null'   => [ $field => null ],
				'form'   => 'details%5B' . $field . '%5D=[REDACTED]&' . $field . '=&status=failed',
			],
			WC_Stripe_Logger::redact_sensitive_data( $data )
		);
		$this->assertSame( $original, wp_json_encode( $data ) );
	}

	public function provide_additional_personal_data_fields(): array {
		return [
			'IBAN suffix'     => [ 'iban_last4', '1234' ],
			'payer email'     => [ 'payer_email', 'jenny@example.com' ],
			'payer name'      => [ 'payer_name', 'Jenny Rosen' ],
			'cardholder name' => [ 'cardholder_name', 'Jenny Rosen' ],
			'first name'      => [ 'first_name', 'Jenny' ],
			'last name'       => [ 'last_name', 'Rosen' ],
		];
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

	/**
	 * @dataProvider provide_all_logger_methods
	 * @param string $logger_method Logger method to test.
	 */
	public function test_each_severity_formats_and_adds_request_context( string $logger_method ): void {
		$stripe_settings            = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['logging'] = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );
		$_SERVER['REQUEST_URI']  = '/checkout?secret=query';
		$_SERVER['HTTP_REFERER'] = 'https://shop.example/previous?secret=referrer';

		$mock_logger = $this->getMockBuilder( WC_Logger::class )->getMock();
		$mock_logger->expects( $this->once() )
			->method( $logger_method )
			->with(
				$this->callback(
					static function ( $message ) {
						return is_string( $message ) && (bool) preg_match( '/^[0-9a-f-]{36}-0001 sample$/', $message );
					}
				),
				$this->callback(
					function ( $context ) use ( $logger_method ) {
						$this->assertSame( home_url( '/' ) . 'checkout', $context['request_url'] );
						$this->assertSame( 'https://shop.example/previous', $context['referrer_url'] );
						$this->assertSame( WC_Stripe_Logger::LOG_CONTEXT['source'], $context['source'] );
						$this->assertSame( WC_Stripe_Logger::LOG_CONTEXT['stripe_version'], $context['stripe_version'] );
						$this->assertSame( WC_Stripe_Logger::LOG_CONTEXT['stripe_api_version'], $context['stripe_api_version'] );
						$this->assertSame( in_array( $logger_method, [ 'emergency', 'alert', 'critical', 'error', 'warning' ], true ), $context['backtrace'] ?? false );
						return true;
					}
				)
			);
		WC_Stripe_Logger::$logger = $mock_logger;

		call_user_func( [ WC_Stripe_Logger::class, $logger_method ], 'sample' );
	}

	public function provide_all_logger_methods(): array {
		return [
			'emergency' => [ 'emergency' ],
			'alert'     => [ 'alert' ],
			'critical'  => [ 'critical' ],
			'error'     => [ 'error' ],
			'warning'   => [ 'warning' ],
			'notice'    => [ 'notice' ],
			'info'      => [ 'info' ],
			'debug'     => [ 'debug' ],
		];
	}

	/**
	 * @dataProvider provide_message_scenarios
	 * @param string|null $message          Message passed to the public logger method.
	 * @param string      $expected_message Expected message after formatting.
	 */
	public function test_error_formats_nullable_messages( ?string $message, string $expected_message ): void {
		$mock_logger = $this->getMockBuilder( WC_Logger::class )->getMock();
		$mock_logger->expects( $this->once() )->method( 'error' )->with(
			$this->callback(
				static function ( $formatted_message ) use ( $expected_message ) {
					return is_string( $formatted_message ) && (bool) preg_match( '/^[0-9a-f-]{36}-0001 ' . preg_quote( $expected_message, '/' ) . '$/', $formatted_message );
				}
			),
			$this->isType( 'array' )
		);
		WC_Stripe_Logger::$logger = $mock_logger;

		WC_Stripe_Logger::error( $message );
	}

	public function provide_message_scenarios(): array {
		return [
			'null'   => [ null, '' ],
			'empty'  => [ '', '' ],
			'normal' => [ 'sample', 'sample' ],
		];
	}

	public function test_all_severities_share_request_id_and_increment_sequence(): void {
		$stripe_settings            = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['logging'] = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$messages    = [];
		$mock_logger = $this->getMockBuilder( WC_Logger::class )->getMock();
		foreach ( $this->provide_all_logger_methods() as $method_data ) {
			$method = $method_data[0];
			$mock_logger->expects( $this->once() )
				->method( $method )
				->with(
					$this->callback(
						function ( $message ) use ( &$messages ) {
							$messages[] = $message;
							return true;
						}
					),
					$this->isType( 'array' )
				);
		}
		WC_Stripe_Logger::$logger = $mock_logger;

		foreach ( array_keys( $this->provide_all_logger_methods() ) as $method ) {
			call_user_func( [ WC_Stripe_Logger::class, $method ], 'sample' );
		}

		$this->assertCount( 8, $messages );
		$prefix = substr( $messages[0], 0, - strlen( '0001 sample' ) );
		foreach ( $messages as $index => $message ) {
			$this->assertSame( $prefix . sprintf( '%04d sample', $index + 1 ), $message );
		}
	}

	public function test_gated_log_call_does_not_advance_sequence(): void {
		$stripe_settings = WC_Stripe_Helper::get_stripe_settings();
		unset( $stripe_settings['logging'] );
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );
		add_filter( 'wc_stripe_logger_can_log', '__return_false' );

		$mock_logger = $this->getMockBuilder( WC_Logger::class )->getMock();
		$mock_logger->expects( $this->never() )->method( 'warning' );
		$mock_logger->expects( $this->once() )->method( 'emergency' )->with( $this->stringContains( '-0001 allowed' ), $this->isType( 'array' ) );
		WC_Stripe_Logger::$logger = $mock_logger;

		WC_Stripe_Logger::warning( 'gated' );
		remove_filter( 'wc_stripe_logger_can_log', '__return_false' );
		WC_Stripe_Logger::emergency( 'allowed' );
	}

	public function test_caller_context_overrides_request_defaults_and_backtrace_merge_is_preserved(): void {
		$stripe_settings            = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['logging'] = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$mock_logger = $this->getMockBuilder( WC_Logger::class )->getMock();
		$mock_logger->expects( $this->once() )->method( 'error' )->with(
			$this->stringContains( ' caller' ),
			$this->callback(
				function ( $context ) {
					$this->assertSame( 'caller-url', $context['request_url'] );
					$this->assertSame( 'caller-referrer', $context['referrer_url'] );
					$this->assertTrue( $context['backtrace'] );
					$this->assertSame( 'caller-value', $context['custom'] );
					return true;
				}
			)
		);
		WC_Stripe_Logger::$logger = $mock_logger;

		WC_Stripe_Logger::error(
			'caller',
			[
				'request_url'  => 'caller-url',
				'referrer_url' => 'caller-referrer',
				'backtrace'    => false,
				'custom'       => 'caller-value',
			]
		);
	}

	public function test_request_urls_use_configured_origin_and_remove_secrets(): void {
		$stripe_settings            = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['logging'] = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );
		$home_filter = static function () {
			return 'https://user:password@store.example:8443/wordpress/?wc-ajax=checkout&home-secret=discard';
		};
		add_filter( 'home_url', $home_filter );
		$_SERVER['HTTP_HOST']    = 'attacker.example';
		$_SERVER['REQUEST_URI']  = '/wordpress/order%2Fdetail?token=query-secret#fragment-secret';
		$_SERVER['HTTP_REFERER'] = 'http://user:password@ref.example:8080/path?token=ref-secret#frag';

		$context = $this->log_and_capture_context();
		remove_filter( 'home_url', $home_filter );

		$this->assertSame( 'https://store.example:8443/wordpress/order%2Fdetail', $context['request_url'] );
		$this->assertSame( 'http://ref.example:8080/path', $context['referrer_url'] );
		$this->assertStringNotContainsString( 'attacker.example', $context['request_url'] );
		$this->assertStringNotContainsString( 'secret', $context['request_url'] . $context['referrer_url'] );
	}

	/**
	 * @dataProvider provide_route_query_scenarios
	 * @param string $query          Raw route query parameters.
	 * @param string $expected_query Safe query string retained in logs.
	 */
	public function test_request_urls_preserve_only_known_route_parameters( string $query, string $expected_query ): void {
		$home_filter = static function () {
			return 'https://user:password@store.example:8443/wordpress/?wc-ajax=checkout&home-secret=discard';
		};
		add_filter( 'home_url', $home_filter );
		$_SERVER['REQUEST_URI']  = '/wordpress/order%2Fdetail?' . $query . '#request-fragment';
		$_SERVER['HTTP_REFERER'] = 'http://user:password@ref.example:8080/previous%2Fpage?' . $query . '#referrer-fragment';

		$context = $this->log_and_capture_context();
		remove_filter( 'home_url', $home_filter );

		$this->assertSame( 'https://store.example:8443/wordpress/order%2Fdetail' . $expected_query, $context['request_url'] );
		$this->assertSame( 'http://ref.example:8080/previous%2Fpage' . $expected_query, $context['referrer_url'] );
	}

	/**
	 * @dataProvider provide_non_string_clean_url_results
	 * @param mixed $clean_url_result Value returned by WordPress's clean_url filter.
	 */
	public function test_non_string_clean_url_results_produce_empty_context_urls( $clean_url_result ): void {
		$_SERVER['REQUEST_URI']  = '/checkout?wc-ajax=checkout';
		$_SERVER['HTTP_REFERER'] = 'https://referrer.example/previous?wc-api=wc_stripe';
		$captured_context        = [];
		$mock_logger             = $this->getMockBuilder( WC_Logger::class )->getMock();
		$mock_logger->expects( $this->once() )->method( 'error' )->with(
			$this->anything(),
			$this->callback(
				static function ( $context ) use ( &$captured_context ) {
					$captured_context = $context;
					return true;
				}
			)
		);
		WC_Stripe_Logger::$logger = $mock_logger;
		$filter                   = static function () use ( $clean_url_result ) {
			return $clean_url_result;
		};
		add_filter( 'clean_url', $filter, 10, 3 );

		try {
			WC_Stripe_Logger::error( 'capture' );
		} finally {
			remove_filter( 'clean_url', $filter, 10 );
		}

		$this->assertSame( '', $captured_context['request_url'] );
		$this->assertSame( '', $captured_context['referrer_url'] );
	}

	public function provide_non_string_clean_url_results(): array {
		return [
			'null'   => [ null ],
			'array'  => [ [] ],
			'object' => [ new stdClass() ],
		];
	}

	public function test_real_handlers_store_sanitized_context_and_shared_sequence(): void {
		global $wpdb;

		$source                   = 'stripe-logger-test-' . wp_generate_uuid4();
		$file_handler             = new Automattic\WooCommerce\Internal\Admin\Logging\LogHandlerFileV2();
		$db_handler               = new WC_Log_Handler_DB();
		$logger                   = new WC_Logger( [ $file_handler, $db_handler ], 'debug' );
		WC_Stripe_Logger::$logger = $logger;

		$stripe_settings            = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['logging'] = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );
		$_SERVER['REQUEST_URI']  = '/shop/checkout?wc-ajax=checkout&token=do-not-log#fragment-secret';
		$_SERVER['HTTP_REFERER'] = 'https://user:password@referrer.example:8443/previous?wc-api=wc_stripe&token=do-not-log#fragment-secret';
		$this->set_private_static_property( 'sequence', 9998 );
		$home_filter = static function () {
			return 'https://user:home-password@store.example:8443/wordpress/?token=home-secret';
		};
		add_filter( 'home_url', $home_filter );

		$null_filter = static function ( $message, $level, $context ) use ( $source ) {
			return ( $context['source'] ?? '' ) === $source && false !== strpos( $message, 'suppressed' ) ? null : $message;
		};
		try {
			WC_Stripe_Logger::info(
				"first line\nsecond line",
				[
					'source' => $source,
					'custom' => 'info-value',
				]
			);
			WC_Stripe_Logger::error(
				'charge failed',
				[
					'source' => $source,
					'custom' => 'error-value',
				]
			);

			add_filter( 'woocommerce_logger_log_message', $null_filter, 10, 4 );
			WC_Stripe_Logger::info( 'suppressed', [ 'source' => $source ] );
			remove_filter( 'woocommerce_logger_log_message', $null_filter, 10 );

			$files = wc_get_container()->get( Automattic\WooCommerce\Internal\Admin\Logging\FileV2\FileController::class )->get_files( [ 'source' => $source ] );
			$this->assertIsArray( $files );
			$this->assertCount( 1, $files );
			$this->assertSame( $source, $files[0]->get_source() );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- The test inspects WooCommerce's stored log output.
			$file_contents = file_get_contents( $files[0]->get_path() );

			$db_rows = $wpdb->get_results(
				$wpdb->prepare( "SELECT source, message, context FROM {$wpdb->prefix}woocommerce_log WHERE source = %s ORDER BY log_id ASC", $source ),
				ARRAY_A
			);
			$this->assertCount( 2, $db_rows );
			$request_id = $this->get_private_static_property( 'request_id' );
			$this->assertSame( 10001, $this->get_private_static_property( 'sequence' ) );
			$this->assertSame( $source, $db_rows[0]['source'] );
			$this->assertSame( $source, $db_rows[1]['source'] );
			$this->assertSame( $request_id . '-9999 first line' . "\n" . 'second line', $db_rows[0]['message'] );
			$this->assertSame( $request_id . '-10000 charge failed', $db_rows[1]['message'] );
			$this->assertStringNotContainsString( 'suppressed', $file_contents );
			$this->assertStringNotContainsString( 'do-not-log', $file_contents );
			$this->assertStringNotContainsString( 'fragment-secret', $file_contents );
			$this->assertStringNotContainsString( 'password', $file_contents );
			$this->assertStringContainsString( $request_id . '-9999 first line' . "\n" . 'second line', $file_contents );
			$this->assertStringContainsString( $request_id . '-10000 charge failed', $file_contents );

			preg_match_all( '/CONTEXT: (\{[^\r\n]*\})/', $file_contents, $matches );
			$this->assertCount( 2, $matches[1] );
			$file_contexts = array_map(
				static function ( $json ) {
					return json_decode( $json, true );
				},
				$matches[1]
			);
			$db_contexts   = array_map(
				static function ( $row ) {
					return json_decode( $row['context'], true );
				},
				$db_rows
			);

			$contexts = [
				[ $file_contexts[0], 'info-value', false ],
				[ $db_contexts[0], 'info-value', false ],
				[ $file_contexts[1], 'error-value', true ],
				[ $db_contexts[1], 'error-value', true ],
			];
			foreach ( $contexts as [ $context, $custom_value, $has_backtrace ] ) {
				$this->assertSame( WC_Stripe_Logger::LOG_CONTEXT['stripe_version'], $context['stripe_version'] );
				$this->assertSame( WC_Stripe_Logger::LOG_CONTEXT['stripe_api_version'], $context['stripe_api_version'] );
				$this->assertSame( 'https://store.example:8443/shop/checkout?wc-ajax=checkout', $context['request_url'] );
				$this->assertSame( 'https://referrer.example:8443/previous?wc-api=wc_stripe', $context['referrer_url'] );
				$this->assertSame( $custom_value, $context['custom'] );
				$this->assertSame( $has_backtrace, isset( $context['backtrace'] ) );
				if ( $has_backtrace ) {
					$this->assertNotEmpty( $context['backtrace'] );
				}
			}
		} finally {
			remove_filter( 'woocommerce_logger_log_message', $null_filter, 10 );
			remove_filter( 'home_url', $home_filter );
			$file_handler->clear( $source, true );
			$db_handler->clear( $source );
		}
	}

	public function provide_route_query_scenarios(): array {
		return [
			'checkout ajax'                  => [ 'wc-ajax=checkout', '?wc-ajax=checkout' ],
			'order review ajax'              => [ 'wc-ajax=update_order_review', '?wc-ajax=update_order_review' ],
			'create setup intent'            => [ 'wc-ajax=wc_stripe_create_setup_intent', '?wc-ajax=wc_stripe_create_setup_intent' ],
			'create session ajax'            => [ 'wc-ajax=wc_stripe_create_checkout_session', '?wc-ajax=wc_stripe_create_checkout_session' ],
			'update session ajax'            => [ 'wc-ajax=wc_stripe_update_checkout_session', '?wc-ajax=wc_stripe_update_checkout_session' ],
			'create intent ajax'             => [ 'wc-ajax=wc_stripe_create_payment_intent', '?wc-ajax=wc_stripe_create_payment_intent' ],
			'update intent ajax'             => [ 'wc-ajax=wc_stripe_update_payment_intent', '?wc-ajax=wc_stripe_update_payment_intent' ],
			'init setup intent'              => [ 'wc-ajax=wc_stripe_init_setup_intent', '?wc-ajax=wc_stripe_init_setup_intent' ],
			'update order status'            => [ 'wc-ajax=wc_stripe_update_order_status', '?wc-ajax=wc_stripe_update_order_status' ],
			'update failed order'            => [ 'wc-ajax=wc_stripe_update_failed_order', '?wc-ajax=wc_stripe_update_failed_order' ],
			'confirm change payment'         => [ 'wc-ajax=wc_stripe_confirm_change_payment', '?wc-ajax=wc_stripe_confirm_change_payment' ],
			'verify intent ajax'             => [ 'wc-ajax=wc_stripe_verify_intent', '?wc-ajax=wc_stripe_verify_intent' ],
			'express cart details'           => [ 'wc-ajax=wc_stripe_get_cart_details', '?wc-ajax=wc_stripe_get_cart_details' ],
			'express shipping options'       => [ 'wc-ajax=wc_stripe_get_shipping_options', '?wc-ajax=wc_stripe_get_shipping_options' ],
			'express normalize address'      => [ 'wc-ajax=wc_stripe_normalize_address', '?wc-ajax=wc_stripe_normalize_address' ],
			'express update shipping'        => [ 'wc-ajax=wc_stripe_update_shipping_method', '?wc-ajax=wc_stripe_update_shipping_method' ],
			'express add to cart'            => [ 'wc-ajax=wc_stripe_add_to_cart', '?wc-ajax=wc_stripe_add_to_cart' ],
			'express selected product'       => [ 'wc-ajax=wc_stripe_get_selected_product_data', '?wc-ajax=wc_stripe_get_selected_product_data' ],
			'express clear cart'             => [ 'wc-ajax=wc_stripe_clear_cart', '?wc-ajax=wc_stripe_clear_cart' ],
			'express log errors'             => [ 'wc-ajax=wc_stripe_log_errors', '?wc-ajax=wc_stripe_log_errors' ],
			'express checkout nonces'        => [ 'wc-ajax=wc_stripe_get_express_checkout_nonces', '?wc-ajax=wc_stripe_get_express_checkout_nonces' ],
			'wc api'                         => [ 'wc-api=wc_stripe', '?wc-api=wc_stripe' ],
			'encoded rest route'             => [ 'rest_route=%2Fwc%2Fstore%2Fv1%2Fcheckout', '?rest_route=/wc/store/v1/checkout' ],
			'known routes and secret'        => [ 'wc-ajax=checkout&token=secret&wc-api=wc_stripe', '?wc-ajax=checkout&wc-api=wc_stripe' ],
			'unknown route values'           => [ 'wc-ajax=other&wc-api=other&rest_route=%2Fwc%2Fstore%2Fv1%2Fcart', '' ],
			'array values'                   => [ 'wc-ajax%5B%5D=checkout&wc-api%5B%5D=wc_stripe&rest_route%5B%5D=%2Fwc%2Fstore%2Fv1%2Fcheckout', '' ],
			'encoded injection value'        => [ 'wc-ajax=checkout%26token%3Dsecret', '' ],
			'duplicate allowed then unknown' => [ 'wc-ajax=checkout&wc-ajax=unknown', '' ],
			'duplicate unknown then allowed' => [ 'wc-ajax=unknown&wc-ajax=checkout', '?wc-ajax=checkout' ],
			'wrong case key'                 => [ 'WC-ajax=checkout', '' ],
			'wrong case value'               => [ 'wc-ajax=Checkout', '' ],
			'padded value'                   => [ 'wc-ajax=%20checkout', '' ],
			'rest route trailing slash'      => [ 'rest_route=%2Fwc%2Fstore%2Fv1%2Fcheckout%2F', '' ],
			'no route query'                 => [ '', '' ],
		];
	}

	/**
	 * @dataProvider provide_malformed_server_url_scenarios
	 * @param array  $server       Server values for the request.
	 * @param string $request_url  Expected current URL.
	 * @param string $referrer_url Expected referrer URL.
	 */
	public function test_missing_and_malformed_server_urls_are_empty( array $server, string $request_url, string $referrer_url ): void {
		$stripe_settings            = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['logging'] = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );
		$_SERVER = $server;
		$context = $this->log_and_capture_context();
		$this->assertSame( $request_url, $context['request_url'] );
		$this->assertSame( $referrer_url, $context['referrer_url'] );
	}

	public function provide_malformed_server_url_scenarios(): array {
		return [
			'missing headers'      => [ [], '', '' ],
			'non-string headers'   => [
				[
					'REQUEST_URI'  => [ '/checkout' ],
					'HTTP_REFERER' => new stdClass(),
				],
				'',
				'',
			],
			'unsupported referrer' => [
				[
					'REQUEST_URI'  => '/checkout',
					'HTTP_REFERER' => 'ftp://ref.example/path?secret=yes',
				],
				home_url( '/' ) . 'checkout',
				'',
			],
			'network path'         => [ [ 'REQUEST_URI' => '//attacker.example/path' ], '', '' ],
			'malformed port'       => [ [ 'HTTP_REFERER' => 'https://ref.example:99999/path' ], '', '' ],
			'malformed referrer'   => [ [ 'HTTP_REFERER' => "\x00 malformed" ], '', '' ],
		];
	}

	public function test_simulated_request_gets_new_id_and_resets_sequence(): void {
		$stripe_settings            = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['logging'] = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$messages    = [];
		$mock_logger = $this->getMockBuilder( WC_Logger::class )->getMock();
		$mock_logger->expects( $this->exactly( 2 ) )->method( 'info' )->with(
			$this->callback(
				function ( $message ) use ( &$messages ) {
					$messages[] = $message;
					return true;
				}
			),
			$this->isType( 'array' )
		);
		WC_Stripe_Logger::$logger = $mock_logger;

		WC_Stripe_Logger::info( 'first' );
		$this->reset_request_state();
		WC_Stripe_Logger::info( 'second' );

		$this->assertMatchesRegularExpression( '/^[0-9a-f-]{36}-0001 first$/', $messages[0] );
		$this->assertMatchesRegularExpression( '/^[0-9a-f-]{36}-0001 second$/', $messages[1] );
		$this->assertNotSame( substr( $messages[0], 0, 36 ), substr( $messages[1], 0, 36 ) );
	}

	private function log_and_capture_context(): array {
		$stripe_settings            = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['logging'] = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );
		$captured_context = [];
		$mock_logger      = $this->getMockBuilder( WC_Logger::class )->getMock();
		$mock_logger->expects( $this->once() )->method( 'info' )->with(
			$this->anything(),
			$this->callback(
				function ( $context ) use ( &$captured_context ) {
					$captured_context = $context;
					return true;
				}
			)
		);
		WC_Stripe_Logger::$logger = $mock_logger;
		WC_Stripe_Logger::info( 'capture' );
		return $captured_context;
	}

	private function reset_request_state(): void {
		$this->set_private_static_property( 'request_id', '' );
		$this->set_private_static_property( 'sequence', 0 );
	}

	private function get_private_static_property( string $property ) {
		$reflection = new ReflectionProperty( WC_Stripe_Logger::class, $property );
		$reflection->setAccessible( true );
		return $reflection->getValue();
	}

	private function set_private_static_property( string $property, $value ): void {
		$reflection = new ReflectionProperty( WC_Stripe_Logger::class, $property );
		$reflection->setAccessible( true );
		$reflection->setValue( null, $value );
	}
}
