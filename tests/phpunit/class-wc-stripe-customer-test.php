<?php

/**
 * These tests make assertions against the class WC_Stripe_Customer
 *
 * Class WC_Stripe_Customer_Test
 *
 * @package WooCommerce/Stripe/WC_Stripe_Customer
 */
class WC_Stripe_Customer_Test extends \WP_UnitTestCase {

	/**
	 * Order ID given to mock orders, so the checkout state can be keyed against it.
	 */
	private const MOCK_ORDER_ID = 4242;

	public function tear_down(): void {
		// The checkout state lives on the WC_Stripe singleton for the whole request, so drop it between tests.
		$property = new \ReflectionProperty( \WC_Stripe::class, 'checkout_state' );
		$property->setAccessible( true );
		$property->setValue( woocommerce_gateway_stripe(), null );

		parent::tear_down();
	}

	/**
	 * Helper method to create a mock WC_Order with billing data.
	 *
	 * @param array $billing_data          Billing data array with keys: email, first_name, last_name, address_1, address_2, city, state, postcode, country.
	 * @param bool  $is_store_api_checkout Whether the order is being paid through a Store API (block and express) checkout.
	 * @return \PHPUnit\Framework\MockObject\MockObject Mock WC_Order instance.
	 */
	private function create_mock_order( array $billing_data = [], bool $is_store_api_checkout = false ) {
		$default_billing_data = [
			'email'      => 'test@example.com',
			'first_name' => 'Test',
			'last_name'  => 'User',
			'phone'      => '',
			'address_1'  => '123 Test St',
			'address_2'  => '',
			'city'       => 'Test City',
			'state'      => 'CA',
			'postcode'   => '90210',
			'country'    => 'US',
		];

		$billing_data = wp_parse_args( $billing_data, $default_billing_data );

		$mock_order = $this->getMockBuilder( \WC_Order::class )
			->disableOriginalConstructor()
			->onlyMethods(
				[
					'get_billing_address_1',
					'get_billing_address_2',
					'get_billing_city',
					'get_billing_country',
					'get_billing_email',
					'get_billing_first_name',
					'get_billing_last_name',
					'get_billing_phone',
					'get_billing_postcode',
					'get_billing_state',
					'get_id',
				]
			)
			->getMock();

		$mock_order->method( 'get_id' )
			->willReturn( self::MOCK_ORDER_ID );

		$checkout_state = woocommerce_gateway_stripe()->get_checkout_state();
		if ( $is_store_api_checkout ) {
			$checkout_state->set_store_api_checkout( self::MOCK_ORDER_ID );
		}

		$mock_order->method( 'get_billing_email' )
			->willReturn( $billing_data['email'] );
		$mock_order->method( 'get_billing_first_name' )
			->willReturn( $billing_data['first_name'] );
		$mock_order->method( 'get_billing_last_name' )
			->willReturn( $billing_data['last_name'] );
		$mock_order->method( 'get_billing_phone' )
			->willReturn( $billing_data['phone'] );
		$mock_order->method( 'get_billing_address_1' )
			->willReturn( $billing_data['address_1'] );
		$mock_order->method( 'get_billing_address_2' )
			->willReturn( $billing_data['address_2'] );
		$mock_order->method( 'get_billing_city' )
			->willReturn( $billing_data['city'] );
		$mock_order->method( 'get_billing_state' )
			->willReturn( $billing_data['state'] );
		$mock_order->method( 'get_billing_postcode' )
			->willReturn( $billing_data['postcode'] );
		$mock_order->method( 'get_billing_country' )
			->willReturn( $billing_data['country'] );

		return $mock_order;
	}

	public function provide_test_validate_create_customer_request_cases(): array {
		return [
			'all fields present and required, no overrides'                                       => [
				'billing_fields'             => [],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => null,
				'expected_exception_string'  => null,
			],
			'all required fields present with Woo-level overrides to not require state and postcode' => [
				'billing_fields'             => [
					'state'    => '',
					'postcode' => '',
				],
				'woo_billing_fields'         => [
					'billing_state'    => false,
					'billing_postcode' => false,
				],
				'stripe_billing_fields'      => null,
				'expected_exception_message' => null,
				'expected_exception_string'  => null,
			],
			'all required fields present with Stripe-level overrides to not require state and postcode' => [
				'billing_fields'             => [
					'state'    => '',
					'postcode' => '',
				],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => [
					'state'       => false,
					'postal_code' => false,
				],
				'expected_exception_message' => null,
				'expected_exception_string'  => null,
			],
			'email is empty string'                                                               => [
				'billing_fields'             => [ 'email' => '' ],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: email',
				'expected_exception_string'  => 'Missing required customer field: email',
			],
			'email is whitespace string'                                                          => [
				'billing_fields'             => [ 'email' => '   	  ' ],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: email',
				'expected_exception_string'  => 'Missing required customer field: email',
			],
			'name is null'                                                                        => [
				'billing_fields'             => [
					'first_name' => null,
					'last_name'  => '',
				],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: name',
				'expected_exception_string'  => 'Missing required customer field: name',
			],
			'address line1 is empty string'                                                       => [
				'billing_fields'             => [ 'address_1' => '' ],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: address->line1',
				'expected_exception_string'  => 'Missing required customer field: address->line1',
			],
			'address city is empty string'                                                        => [
				'billing_fields'             => [ 'city' => '' ],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: address->city',
				'expected_exception_string'  => 'Missing required customer field: address->city',
			],
			'address city is whitespace string'                                                   => [
				'billing_fields'             => [ 'city' => '    ' ],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: address->city',
				'expected_exception_string'  => 'Missing required customer field: address->city',
			],
			'address country is empty string'                                                     => [
				'billing_fields'             => [ 'country' => '' ],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: address->country',
				'expected_exception_string'  => 'Missing required customer field: address->country',
			],
			'add payment method page with boolean, all fields present and required, no overrides' => [
				'billing_fields'             => [], // only email is required
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => null,
				'expected_exception_string'  => null,
				'current_context'            => true,
			],
			'add payment method page with context, all fields present and required, no overrides' => [
				'billing_fields'             => [], // only email is required
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => null,
				'expected_exception_string'  => null,
				'current_context'            => \WC_Stripe_Customer::CUSTOMER_CONTEXT_ADD_PAYMENT_METHOD,
			],
			'add payment method page with boolean, email is empty string'                         => [
				'billing_fields'             => [ 'email' => '' ],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: email',
				'expected_exception_string'  => 'Missing required customer field: email',
				'current_context'            => true,
			],
			'add payment method page with context, email is empty string'                         => [
				'billing_fields'             => [ 'email' => '' ],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: email',
				'expected_exception_string'  => 'Missing required customer field: email',
				'current_context'            => \WC_Stripe_Customer::CUSTOMER_CONTEXT_ADD_PAYMENT_METHOD,
			],
			'pay for order page, only email present and required, no overrides'                   => [
				'billing_fields'             => [], // only email is required
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => null,
				'expected_exception_string'  => null,
				'current_context'            => \WC_Stripe_Customer::CUSTOMER_CONTEXT_PAY_FOR_ORDER,
			],
			'pay for order page, only email is empty string'                                      => [
				'billing_fields'             => [ 'email' => '' ],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: email',
				'expected_exception_string'  => 'Missing required customer field: email',
				'current_context'            => \WC_Stripe_Customer::CUSTOMER_CONTEXT_PAY_FOR_ORDER,
			],
			'checkout session, only email present and required, no overrides'                     => [
				'billing_fields'             => [], // only email is required
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => null,
				'expected_exception_string'  => null,
				'current_context'            => \WC_Stripe_Customer::CUSTOMER_CONTEXT_CHECKOUT_SESSION,
			],
			'checkout session, only email is empty string'                                        => [
				'billing_fields'             => [ 'email' => '' ],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: email',
				'expected_exception_string'  => 'Missing required customer field: email',
				'current_context'            => \WC_Stripe_Customer::CUSTOMER_CONTEXT_CHECKOUT_SESSION,
			],
			'all fields present and required, no overrides, context is false'                     => [
				'billing_fields'             => [],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => null,
				'expected_exception_string'  => null,
				'current_context'            => false,
			],
			'Store API order, line2 required only via classic checkout fields and empty'          => [
				'billing_fields'             => [ 'address_2' => '' ],
				'woo_billing_fields'         => [ 'billing_address_2' => true ],
				'stripe_billing_fields'      => null,
				'expected_exception_message' => null,
				'expected_exception_string'  => null,
				'current_context'            => null,
				'is_store_api_checkout'      => true,
			],
			'classic checkout order, line2 required via classic checkout fields and empty'        => [
				'billing_fields'             => [ 'address_2' => '' ],
				'woo_billing_fields'         => [ 'billing_address_2' => true ],
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: address->line2',
				'expected_exception_string'  => 'Missing required customer field: address->line2',
				'current_context'            => null,
				'is_store_api_checkout'      => false,
			],
			'Store API SG order without city or state, both required via classic checkout fields' => [
				'billing_fields'             => [
					'country' => 'SG',
					'city'    => '',
					'state'   => '',
				],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => null,
				'expected_exception_string'  => null,
				'current_context'            => null,
				'is_store_api_checkout'      => true,
			],
			'classic checkout SG order without city, required via classic checkout fields'        => [
				'billing_fields'             => [
					'country' => 'SG',
					'city'    => '',
					'state'   => '',
				],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: address->city',
				'expected_exception_string'  => 'Missing required customer field: address->city',
				'current_context'            => null,
				'is_store_api_checkout'      => false,
			],
			'Store API GR order without state, required via classic checkout fields'              => [
				'billing_fields'             => [
					'country' => 'GR',
					'state'   => '',
				],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => null,
				'expected_exception_string'  => null,
				'current_context'            => null,
				'is_store_api_checkout'      => true,
			],
			'Store API US order without state, required by the US locale'                         => [
				'billing_fields'             => [ 'state' => '' ],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: address->state',
				'expected_exception_string'  => 'Missing required customer field: address->state',
				'current_context'            => null,
				'is_store_api_checkout'      => true,
			],
			'Store API order without state, not required via classic checkout fields'             => [
				'billing_fields'             => [ 'state' => '' ],
				'woo_billing_fields'         => [ 'billing_state' => false ],
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: address->state',
				'expected_exception_string'  => 'Missing required customer field: address->state',
				'current_context'            => null,
				'is_store_api_checkout'      => true,
			],
			'Store API SG order without city or state, customer has a saved US billing country'   => [
				'billing_fields'             => [
					'country' => 'SG',
					'city'    => '',
					'state'   => '',
				],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => null,
				'expected_exception_string'  => null,
				'current_context'            => null,
				'is_store_api_checkout'      => true,
				'saved_billing_fields'       => [ 'billing_country' => 'US' ],
			],
			'Store API SG order without city or state, order passed in the request args'          => [
				'billing_fields'             => [
					'country' => 'SG',
					'city'    => '',
					'state'   => '',
				],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => null,
				'expected_exception_string'  => null,
				'current_context'            => null,
				'is_store_api_checkout'      => true,
				'saved_billing_fields'       => [],
				'order_in_args'              => true,
			],
			'Store API order without city, locale field is required but hidden'                   => [
				'billing_fields'             => [
					'country' => 'SG',
					'city'    => '',
					'state'   => '',
				],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => null,
				'expected_exception_string'  => null,
				'current_context'            => null,
				'is_store_api_checkout'      => true,
				'saved_billing_fields'       => [],
				'order_in_args'              => false,
				'country_locale'             => [
					'SG' => [
						'city' => [
							'required' => true,
							'hidden'   => true,
						],
					],
				],
			],
			'Store API order without city, locale field is required and visible'                  => [
				'billing_fields'             => [
					'country' => 'SG',
					'city'    => '',
					'state'   => '',
				],
				'woo_billing_fields'         => null,
				'stripe_billing_fields'      => null,
				'expected_exception_message' => 'missing_required_customer_field: address->city',
				'expected_exception_string'  => 'Missing required customer field: address->city',
				'current_context'            => null,
				'is_store_api_checkout'      => true,
				'saved_billing_fields'       => [],
				'order_in_args'              => false,
				'country_locale'             => [
					'SG' => [
						'city' => [
							'required' => true,
							'hidden'   => false,
						],
					],
				],
			],
		];
	}

	/**
	 * Without an order there is no WooCommerce-validated address, so the classic checkout field set applies unchanged.
	 */
	public function test_create_customer_without_order_requires_classic_checkout_fields() {
		$require_address_2 = function ( $checkout_fields ) {
			$checkout_fields['billing']['billing_address_2']['required'] = true;
			return $checkout_fields;
		};
		add_filter( 'woocommerce_checkout_fields', $require_address_2 );

		$_POST = [
			'billing_email'      => 'test@example.com',
			'billing_first_name' => 'John',
			'billing_last_name'  => 'Doe',
			'billing_address_1'  => '123 Main St',
			'billing_address_2'  => '',
			'billing_city'       => 'Anytown',
			'billing_state'      => 'CA',
			'billing_postcode'   => '12345',
			'billing_country'    => 'US',
		];

		try {
			( new \WC_Stripe_Customer() )->create_customer();
			$this->fail( 'Expected exception not thrown' );
		} catch ( \WC_Stripe_Exception $exception ) {
			$this->assertSame( 'missing_required_customer_field: address->line2', $exception->getMessage() );
		} finally {
			remove_filter( 'woocommerce_checkout_fields', $require_address_2 );
			$_POST                                    = [];
			\WC_Checkout::instance()->checkout_fields = null;
		}
	}

	/**
	 * @dataProvider provide_test_validate_create_customer_request_cases
	 */
	public function test_validate_create_customer_request(
		array $billing_fields = [],
		?array $woo_billing_fields = null,
		?array $stripe_billing_fields = null,
		?string $expected_exception_message = null,
		?string $expected_exception_string = null,
		$current_context = null,
		bool $is_store_api_checkout = false,
		array $saved_billing_fields = [],
		bool $order_in_args = false,
		array $country_locale = []
	) {
		if ( true === $current_context || in_array( $current_context, \WC_Stripe_Customer::MINIMAL_BILLING_DETAILS_CONTEXTS, true ) ) {
			$default_billing_data = [
				'email'      => 'test@example.com',
				'first_name' => '',
				'last_name'  => '',
				'address_1'  => '',
				'city'       => '',
				'state'      => '',
				'postcode'   => '',
				'country'    => '',
			];
		} else {
			$default_billing_data = [
				'email'      => 'test@example.com',
				'first_name' => 'John',
				'last_name'  => 'Doe',
				'address_1'  => '123 Main St',
				'city'       => 'Anytown',
				'state'      => 'CA',
				'postcode'   => '12345',
				'country'    => 'US',
			];
		}

		$billing_data = wp_parse_args( $billing_fields, $default_billing_data );

		$woo_billing_fields_required = wp_parse_args(
			$woo_billing_fields ?? [],
			[
				'billing_email'      => true,
				'billing_first_name' => true,
				'billing_last_name'  => true,
				'billing_address_1'  => true,
				'billing_city'       => true,
				'billing_country'    => true,
				'billing_state'      => true,
				'billing_postcode'   => true,
			]
		);

		// Provide a default set of fields so these tests are not dependent on default WooCommerce configuration.
		$woo_checkout_fields_filter = function ( $checkout_fields ) use ( $woo_billing_fields_required ) {
			if ( ! isset( $checkout_fields['billing'] ) ) {
				return $checkout_fields;
			}

			foreach ( $woo_billing_fields_required as $field => $required ) {
				if ( ! isset( $checkout_fields['billing'][ $field ] ) ) {
					$checkout_fields['billing'][ $field ] = [
						'required' => $required,
					];
				} else {
					$checkout_fields['billing'][ $field ]['required'] = $required;
				}
			}

			return $checkout_fields;
		};
		add_filter( 'woocommerce_checkout_fields', $woo_checkout_fields_filter, 10, 1 );

		$stripe_billing_fields_filter = null;
		if ( null !== $stripe_billing_fields ) {
			$stripe_billing_fields_filter = function ( $required_fields ) use ( $stripe_billing_fields ) {
				foreach ( $stripe_billing_fields as $field => $required ) {
					if ( isset( $required_fields[ $field ] ) ) {
						$required_fields[ $field ] = $required;
					} elseif ( isset( $required_fields['address'][ $field ] ) ) {
						$required_fields['address'][ $field ] = $required;
					}
				}

				return $required_fields;
			};
			add_filter( 'wc_stripe_create_customer_required_fields', $stripe_billing_fields_filter, 10, 1 );
		}

		$country_locale_filter = null;
		if ( [] !== $country_locale ) {
			$country_locale_filter = function ( $locale ) use ( $country_locale ) {
				return array_replace_recursive( $locale, $country_locale );
			};
			add_filter( 'woocommerce_get_country_locale', $country_locale_filter );
			// WC_Countries memoizes the locale, so clear it for the filter to apply.
			WC()->countries->locale = [];
		}

		$mock_order = $this->create_mock_order( $billing_data, $is_store_api_checkout );

		$user_id = 0;
		if ( [] !== $saved_billing_fields ) {
			$user_id = self::factory()->user->create();
			foreach ( $saved_billing_fields as $meta_key => $meta_value ) {
				update_user_meta( $user_id, $meta_key, $meta_value );
			}
		}

		$args     = [];
		$customer = new \WC_Stripe_Customer( $user_id );

		$was_exception_thrown = false;

		$mock_customer_search_call = null;

		if ( ! empty( $billing_data['email'] ) && ( ! empty( $billing_data['first_name'] ) || ! empty( $billing_data['last_name'] ) ) ) {
			$mock_customer_search_call = function ( $return_value, $parsed_args, $url ) {
				if ( ! str_starts_with( $url, 'https://api.stripe.com/v1/customers/search' ) ) {
					return $return_value;
				}

				return [
					'response' => 200,
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => json_encode(
						[
							'data' => [],
						]
					),
				];
			};
			add_filter( 'pre_http_request', $mock_customer_search_call, 10, 3 );
		}

		$mock_create_customer_call = null;
		if ( null === $expected_exception_message ) {
			$mock_create_customer_call = function ( $return_value, $parsed_args, $url ) {
				if ( 'https://api.stripe.com/v1/customers' !== $url ) {
					return $return_value;
				}

				return [
					'response' => 200,
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => json_encode(
						[
							'id' => 'cus_123',
						]
					),
				];
			};
			add_filter( 'pre_http_request', $mock_create_customer_call, 10, 3 );
		}

		try {
			if ( $order_in_args ) {
				$customer->create_customer( [ 'order' => $mock_order ], $current_context );
			} else {
				$customer->create_customer( $args, $current_context, $mock_order );
			}
		} catch ( \WC_Stripe_Exception $stripe_exception ) {
			$was_exception_thrown = true;

			if ( null === $expected_exception_message ) {
				throw $stripe_exception;
			}
			$this->assertEquals( $expected_exception_message, $stripe_exception->getMessage() );
			$this->assertEquals( $expected_exception_string, $stripe_exception->getLocalizedMessage() );
		} finally {
			// Clean up the filter configuration.
			if ( null !== $mock_customer_search_call ) {
				remove_filter( 'pre_http_request', $mock_customer_search_call, 10 );
			}

			if ( null !== $mock_create_customer_call ) {
				remove_filter( 'pre_http_request', $mock_create_customer_call, 10 );
			}

			remove_filter( 'woocommerce_checkout_fields', $woo_checkout_fields_filter, 10 );

			if ( null !== $stripe_billing_fields_filter ) {
				remove_filter( 'wc_stripe_create_customer_required_fields', $stripe_billing_fields_filter, 10 );
			}

			if ( null !== $country_locale_filter ) {
				remove_filter( 'woocommerce_get_country_locale', $country_locale_filter );
				WC()->countries->locale = [];
			}

			// Reset checkout fields, otherwise they persist across test cases.
			\WC_Checkout::instance()->checkout_fields = null;
			// Reset WC Customer, otherwise it also persists across test cases.
			\WC()->customer = null;
		}

		if ( null !== $expected_exception_message && ! $was_exception_thrown ) {
			$this->fail( 'Expected exception not thrown' );
		}

		if ( null === $expected_exception_message ) {
			$this->assertFalse( $was_exception_thrown, 'No exception was thrown when no exception was expected' );
		}
	}

	/**
	 * Test that generate_customer_request falls back to order data when user meta is empty.
	 *
	 * This covers the race condition in issue #4697: during auto-account-creation flows,
	 * the user exists but billing meta hasn't been saved yet. The address fields should
	 * fall back to order data (or $_POST) instead of being empty.
	 */
	public function test_generate_customer_request_falls_back_to_order_when_user_meta_empty() {
		// Create a user with name but no billing address meta.
		$user_id = $this->factory->user->create( [ 'user_email' => 'test@example.com' ] );
		update_user_meta( $user_id, 'first_name', 'Test' );
		update_user_meta( $user_id, 'last_name', 'User' );
		wp_set_current_user( $user_id );

		$mock_order = $this->create_mock_order(
			[
				'address_1' => '123 Main St',
				'city'      => 'Springfield',
				'postcode'  => '62704',
				'country'   => 'US',
				'state'     => 'IL',
			]
		);

		$customer = new \WC_Stripe_Customer( $user_id );

		// Capture the args passed to the Stripe API via the filter.
		$captured_args  = null;
		$capture_filter = function ( $args ) use ( &$captured_args ) {
			$captured_args = $args;
			return $args;
		};
		add_filter( 'wc_stripe_create_customer_args', $capture_filter, 10, 1 );

		// Mock Stripe API calls to prevent real requests.
		$mock_http = function ( $return_value, $parsed_args, $url ) {
			if ( str_starts_with( $url, 'https://api.stripe.com/v1/customers' ) ) {
				return [
					'response' => 200,
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => json_encode( [ 'id' => 'cus_test_fallback' ] ),
				];
			}
			return $return_value;
		};
		add_filter( 'pre_http_request', $mock_http, 10, 3 );

		try {
			$customer->create_customer( [], null, $mock_order );

			$this->assertNotNull( $captured_args, 'Customer args should have been captured' );
			$this->assertEquals( '123 Main St', $captured_args['address']['line1'], 'line1 should fall back to order billing_address_1' );
			$this->assertEquals( 'Springfield', $captured_args['address']['city'], 'city should fall back to order billing_city' );
			$this->assertEquals( '62704', $captured_args['address']['postal_code'], 'postal_code should fall back to order billing_postcode' );
			$this->assertEquals( 'US', $captured_args['address']['country'], 'country should fall back to order billing_country' );
		} finally {
			remove_filter( 'wc_stripe_create_customer_args', $capture_filter, 10 );
			remove_filter( 'pre_http_request', $mock_http, 10 );
			wp_delete_user( $user_id );
		}
	}

	/**
	 * Test that generate_customer_request falls back to order data for name when user meta is empty.
	 *
	 * Same race condition as address (issue #4697): during auto-account creation,
	 * user meta for first/last name may not yet be saved.
	 */
	public function test_generate_customer_request_falls_back_to_order_for_name_when_user_meta_empty() {
		// Create a user with no name meta at all.
		$user_id = $this->factory->user->create( [ 'user_email' => 'test@example.com' ] );
		wp_set_current_user( $user_id );

		$mock_order = $this->create_mock_order(
			[
				'first_name' => 'Jane',
				'last_name'  => 'Doe',
			]
		);

		$customer = new \WC_Stripe_Customer( $user_id );

		$captured_args  = null;
		$capture_filter = function ( $args ) use ( &$captured_args ) {
			$captured_args = $args;
			return $args;
		};
		add_filter( 'wc_stripe_create_customer_args', $capture_filter, 10, 1 );

		$mock_http = function ( $return_value, $parsed_args, $url ) {
			if ( str_starts_with( $url, 'https://api.stripe.com/v1/customers' ) ) {
				return [
					'response' => 200,
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => json_encode( [ 'id' => 'cus_test_name_fallback' ] ),
				];
			}
			return $return_value;
		};
		add_filter( 'pre_http_request', $mock_http, 10, 3 );

		try {
			$customer->create_customer( [], null, $mock_order );

			$this->assertNotNull( $captured_args, 'Customer args should have been captured' );
			$this->assertEquals( 'Jane Doe', $captured_args['name'], 'name should fall back to order billing first/last name' );
			$this->assertStringContainsString( 'Jane', $captured_args['description'], 'description should contain the fallback first name' );
		} finally {
			remove_filter( 'wc_stripe_create_customer_args', $capture_filter, 10 );
			remove_filter( 'pre_http_request', $mock_http, 10 );
			wp_delete_user( $user_id );
		}
	}

	/**
	 * Test that generate_customer_request includes the billing phone so it reaches the Stripe
	 * customer object, where issuers and Stripe Radar can use it for risk decisioning (STRIPE-973).
	 *
	 * @dataProvider provide_test_generate_customer_request_phone_cases
	 *
	 * @param string $phone         The order billing phone.
	 * @param bool   $expect_phone  Whether the phone key is expected in the request.
	 */
	public function test_generate_customer_request_includes_billing_phone( string $phone, bool $expect_phone ) {
		$customer = new \WC_Stripe_Customer();

		$mock_order = $this->create_mock_order( [ 'phone' => $phone ] );

		$captured_args  = null;
		$capture_filter = function ( $args ) use ( &$captured_args ) {
			$captured_args = $args;
			return $args;
		};
		add_filter( 'wc_stripe_create_customer_args', $capture_filter, 10, 1 );

		$mock_http = function ( $return_value, $parsed_args, $url ) {
			if ( str_starts_with( $url, 'https://api.stripe.com/v1/customers' ) ) {
				return [
					'response' => 200,
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => json_encode( [ 'id' => 'cus_test_phone' ] ),
				];
			}
			return $return_value;
		};
		add_filter( 'pre_http_request', $mock_http, 10, 3 );

		try {
			$customer->create_customer( [], null, $mock_order );

			$this->assertNotNull( $captured_args, 'Customer args should have been captured' );
			if ( $expect_phone ) {
				$this->assertArrayHasKey( 'phone', $captured_args, 'Customer request should include the billing phone' );
				$this->assertEquals( $phone, $captured_args['phone'], 'phone should match the order billing phone' );
			} else {
				$this->assertArrayNotHasKey( 'phone', $captured_args, 'Customer request should omit an empty billing phone' );
			}
		} finally {
			remove_filter( 'wc_stripe_create_customer_args', $capture_filter, 10 );
			remove_filter( 'pre_http_request', $mock_http, 10 );
		}
	}

	/**
	 * Data provider for test_generate_customer_request_includes_billing_phone.
	 *
	 * @return array
	 */
	public function provide_test_generate_customer_request_phone_cases(): array {
		return [
			'phone present' => [ '+1 555-123-4567', true ],
			'phone empty'   => [ '', false ],
		];
	}

	/**
	 * Test that map_customer_data includes the billing phone and, when shipping is present, the
	 * shipping phone (STRIPE-973).
	 */
	public function test_map_customer_data_includes_billing_and_shipping_phone() {
		$order = new \WC_Order();
		$order->set_billing_first_name( 'Jane' );
		$order->set_billing_last_name( 'Doe' );
		$order->set_billing_email( 'jane@example.com' );
		$order->set_billing_phone( '+1 555-111-2222' );
		$order->set_shipping_first_name( 'Jane' );
		$order->set_shipping_last_name( 'Doe' );
		$order->set_shipping_address_1( '123 Ship St' );
		$order->set_shipping_city( 'Shipville' );
		$order->set_shipping_postcode( '90210' );
		$order->set_shipping_state( 'CA' );
		$order->set_shipping_country( 'US' );
		$order->set_shipping_phone( '+1 555-333-4444' );

		try {
			$data = \WC_Stripe_Customer::map_customer_data( $order );

			$this->assertEquals( '+1 555-111-2222', $data['phone'], 'Billing phone should be mapped to the customer phone' );
			$this->assertArrayHasKey( 'shipping', $data, 'Shipping should be mapped when a shipping postcode is present' );
			$this->assertEquals( '+1 555-333-4444', $data['shipping']['phone'], 'Shipping phone should be mapped to the shipping object' );
		} finally {
			$order->delete( true );
		}
	}

	/**
	 * Test that map_customer_data omits the shipping phone when none is set.
	 */
	public function test_map_customer_data_omits_empty_shipping_phone() {
		$order = new \WC_Order();
		$order->set_billing_first_name( 'Jane' );
		$order->set_billing_last_name( 'Doe' );
		$order->set_shipping_first_name( 'Jane' );
		$order->set_shipping_last_name( 'Doe' );
		$order->set_shipping_address_1( '123 Ship St' );
		$order->set_shipping_postcode( '90210' );

		try {
			$data = \WC_Stripe_Customer::map_customer_data( $order );

			$this->assertArrayHasKey( 'shipping', $data, 'Shipping should be mapped when a shipping postcode is present' );
			$this->assertArrayNotHasKey( 'phone', $data['shipping'], 'Shipping object should omit an empty phone' );
		} finally {
			$order->delete( true );
		}
	}

	/**
	 * A stale Stripe customer ID is recreated with the order, so a Store API order keeps its locale-based required fields.
	 */
	public function test_update_customer_recreates_stale_customer_with_order_required_fields() {
		$require_city = function ( $checkout_fields ) {
			$checkout_fields['billing']['billing_city']['required'] = true;
			return $checkout_fields;
		};
		add_filter( 'woocommerce_checkout_fields', $require_city );

		$mock_order = $this->create_mock_order(
			[
				'country' => 'SG',
				'city'    => '',
				'state'   => '',
			],
			true
		);

		$mock_api_calls = function ( $return_value, $parsed_args, $url ) {
			$responses = [
				'https://api.stripe.com/v1/customers/cus_stale' => [
					'error' => [
						'type'    => 'invalid_request_error',
						'message' => "No such customer: 'cus_stale'",
					],
				],
				'https://api.stripe.com/v1/customers'           => [ 'id' => 'cus_new' ],
				'https://api.stripe.com/v1/customers/cus_new'   => [ 'id' => 'cus_new' ],
			];

			if ( ! isset( $responses[ $url ] ) ) {
				return $return_value;
			}

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode( $responses[ $url ] ),
			];
		};
		add_filter( 'pre_http_request', $mock_api_calls, 10, 3 );

		$customer = new \WC_Stripe_Customer();
		$customer->set_id( 'cus_stale' );

		try {
			$this->assertSame( 'cus_new', $customer->update_customer( [], false, $mock_order ) );
		} finally {
			remove_filter( 'pre_http_request', $mock_api_calls, 10 );
			remove_filter( 'woocommerce_checkout_fields', $require_city );
			\WC_Checkout::instance()->checkout_fields = null;
		}
	}

	/**
	 * Test that order data is excluded from Stripe API requests when passed via $args['order'].
	 *
	 * This test verifies the fix for backwards compatibility: when order is passed via $args['order'],
	 * it should be extracted and used for billing data, but the 'order' key itself should not be
	 * sent to the Stripe API.
	 */
	public function test_order_excluded_from_stripe_api_when_passed_via_args() {
		$customer = new \WC_Stripe_Customer();

		$mock_order = $this->create_mock_order( [ 'address_2' => 'Apt 1' ] );

		$captured_create_request = null;
		$captured_update_request = null;

		// Mock for create_customer
		$mock_create_call = function ( $return_value, $parsed_args, $url ) use ( &$captured_create_request ) {
			if ( 'https://api.stripe.com/v1/customers' === $url ) {
				if ( isset( $parsed_args['body'] ) ) {
					$captured_create_request = is_array( $parsed_args['body'] ) ? $parsed_args['body'] : [];
					if ( ! is_array( $captured_create_request ) ) {
						parse_str( $captured_create_request, $captured_create_request );
					}
				}
				return [
					'response' => 200,
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => json_encode( [ 'id' => 'cus_123' ] ),
				];
			}
			if ( str_starts_with( $url, 'https://api.stripe.com/v1/customers/search' ) ) {
				return [
					'response' => 200,
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => json_encode( [ 'data' => [] ] ),
				];
			}
			return $return_value;
		};

		// Mock for update_customer
		$mock_update_call = function ( $return_value, $parsed_args, $url ) use ( &$captured_update_request ) {
			if ( 'https://api.stripe.com/v1/customers/cus_existing' === $url ) {
				if ( isset( $parsed_args['body'] ) ) {
					$captured_update_request = is_array( $parsed_args['body'] ) ? $parsed_args['body'] : [];
					if ( ! is_array( $captured_update_request ) ) {
						parse_str( $captured_update_request, $captured_update_request );
					}
				}
				return [
					'response' => 200,
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => json_encode( [ 'id' => 'cus_existing' ] ),
				];
			}
			return $return_value;
		};

		add_filter( 'pre_http_request', $mock_create_call, 10, 3 );

		try {
			// Test create_customer with $args['order']
			$args = [ 'order' => $mock_order ];
			$customer->create_customer( $args );

			$this->assertNotNull( $captured_create_request, 'Create request should have been captured' );
			$this->assertArrayNotHasKey( 'order', $captured_create_request, 'Order should not be sent to Stripe API in create_customer' );
		} finally {
			remove_filter( 'pre_http_request', $mock_create_call, 10 );
		}

		// Test update_customer with $args['order']
		$customer->set_id( 'cus_existing' );
		add_filter( 'pre_http_request', $mock_update_call, 10, 3 );

		try {
			$args = [ 'order' => $mock_order ];
			$customer->update_customer( $args );

			$this->assertNotNull( $captured_update_request, 'Update request should have been captured' );
			$this->assertArrayNotHasKey( 'order', $captured_update_request, 'Order should not be sent to Stripe API in update_customer' );
		} finally {
			remove_filter( 'pre_http_request', $mock_update_call, 10 );
		}
	}

	/**
	 * A guest checkout (user id 0) creates a fresh Stripe customer rather than
	 * reusing one matched by billing name + email.
	 *
	 * @return void
	 */
	public function test_guest_checkout_does_not_reuse_customer_by_name_and_email() {
		wp_set_current_user( 0 );

		$customer   = new \WC_Stripe_Customer(); // Guest: user id 0.
		$mock_order = $this->create_mock_order(
			[
				'email'      => 'victim@example.com',
				'first_name' => 'Jane',
				'last_name'  => 'Victim',
			]
		);

		$search_called = false;
		$update_called = false;
		$create_called = false;

		$spy = function ( $return_value, $parsed_args, $url ) use ( &$search_called, &$update_called, &$create_called ) {
			$method = $parsed_args['method'] ?? '';
			if ( 'GET' === $method && str_starts_with( $url, 'https://api.stripe.com/v1/customers/search' ) ) {
				$search_called = true;
				// Return a match so a regression would take the reuse branch.
				return [
					'response' => 200,
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => json_encode( [ 'data' => [ [ 'id' => 'cus_victim' ] ] ] ),
				];
			}
			if ( 'POST' === $method && 'https://api.stripe.com/v1/customers' === $url ) {
				$create_called = true;
				return [
					'response' => 200,
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => json_encode( [ 'id' => 'cus_fresh_guest' ] ),
				];
			}
			if ( 'POST' === $method && 'https://api.stripe.com/v1/customers/cus_victim' === $url ) {
				$update_called = true;
				return [
					'response' => 200,
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => json_encode( [ 'id' => 'cus_victim' ] ),
				];
			}
			return $return_value;
		};
		add_filter( 'pre_http_request', $spy, 10, 3 );

		try {
			$id = $customer->create_customer( [], null, $mock_order );

			$this->assertFalse( $search_called, 'Guest checkout must not query customers/search.' );
			$this->assertFalse( $update_called, 'Guest checkout must not overwrite a matched customer.' );
			$this->assertTrue( $create_called, 'Guest checkout must create a fresh customer.' );
			$this->assertSame( 'cus_fresh_guest', $id, 'The order must bind to the freshly created customer, not a matched one.' );
		} finally {
			remove_filter( 'pre_http_request', $spy, 10 );
		}
	}

	/**
	 * Builds a pre_http_request callback that answers Stripe payment_methods requests with the given body.
	 *
	 * @param array $body        The decoded response body to return.
	 * @param int   $status_code The HTTP status code to return.
	 * @return callable
	 */
	private function mock_payment_methods_http_response( array $body, int $status_code ): callable {
		return function ( $preempt, $parsed_args, $url ) use ( $body, $status_code ) {
			if ( false === strpos( $url, 'payment_methods' ) ) {
				return $preempt;
			}
			return [
				'headers'  => [],
				'body'     => wp_json_encode( $body ),
				'response' => [
					'code'    => $status_code,
					'message' => 'OK',
				],
			];
		};
	}

	/**
	 * A generic API error throws when requested and does not cache an empty list.
	 */
	public function test_get_all_payment_methods_throws_on_generic_error_when_requested() {
		$user_id = $this->factory->user->create();
		update_user_option( $user_id, '_stripe_customer_id', 'cus_generic_error_' . $user_id, false );
		$customer = new \WC_Stripe_Customer( $user_id );

		$mock_http = $this->mock_payment_methods_http_response(
			[
				'error' => [
					'code'    => 'rate_limit',
					'message' => 'Too many requests.',
					'type'    => 'api_error',
				],
			],
			429
		);
		add_filter( 'pre_http_request', $mock_http, 10, 3 );

		try {
			$this->expectException( \WC_Stripe_Exception::class );
			$customer->get_all_payment_methods( [], -1, true );
		} finally {
			remove_filter( 'pre_http_request', $mock_http, 10 );
			$this->assertFalse(
				get_transient( \WC_Stripe_Customer::PAYMENT_METHODS_TRANSIENT_KEY . '__all_cus_generic_error_' . $user_id ),
				'A generic API error must not cache an empty payment methods list.'
			);
		}
	}

	/**
	 * A missing customer returns and caches an empty list even with $throw_on_error.
	 */
	public function test_get_all_payment_methods_returns_empty_when_customer_missing_even_with_throw_on_error() {
		$user_id = $this->factory->user->create();
		update_user_option( $user_id, '_stripe_customer_id', 'cus_gone_' . $user_id, false );
		$customer = new \WC_Stripe_Customer( $user_id );

		$mock_http = $this->mock_payment_methods_http_response(
			[
				'error' => [
					'code'    => 'resource_missing',
					'message' => 'No such customer',
					'param'   => 'customer',
					'type'    => 'invalid_request_error',
				],
			],
			404
		);
		add_filter( 'pre_http_request', $mock_http, 10, 3 );

		try {
			$result = $customer->get_all_payment_methods( [], -1, true );
		} finally {
			remove_filter( 'pre_http_request', $mock_http, 10 );
		}

		$this->assertSame( [], $result );
		$this->assertSame(
			[],
			get_transient( \WC_Stripe_Customer::PAYMENT_METHODS_TRANSIENT_KEY . '__all_cus_gone_' . $user_id ),
			'A missing customer must cache the empty payment methods list.'
		);
	}

	/**
	 * By default a generic API error still returns an empty array.
	 */
	public function test_get_all_payment_methods_returns_empty_on_generic_error_by_default() {
		$user_id = $this->factory->user->create();
		update_user_option( $user_id, '_stripe_customer_id', 'cus_default_error_' . $user_id, false );
		$customer = new \WC_Stripe_Customer( $user_id );

		$mock_http = $this->mock_payment_methods_http_response(
			[
				'error' => [
					'code'    => 'rate_limit',
					'message' => 'Too many requests.',
					'type'    => 'api_error',
				],
			],
			429
		);
		add_filter( 'pre_http_request', $mock_http, 10, 3 );

		try {
			$result = $customer->get_all_payment_methods();
		} finally {
			remove_filter( 'pre_http_request', $mock_http, 10 );
		}

		$this->assertSame( [], $result );
	}

	/**
	 * is_no_such_customer_error() must recognize both error shapes Stripe returns for a
	 * missing customer and reject unrelated errors.
	 *
	 * @param object|null $error    The error object under test.
	 * @param bool        $expected Whether the error identifies a missing customer.
	 *
	 * @dataProvider provide_is_no_such_customer_error_cases
	 */
	public function test_is_no_such_customer_error( ?object $error, bool $expected ) {
		$customer = new \WC_Stripe_Customer();

		$this->assertSame( $expected, (bool) $customer->is_no_such_customer_error( $error ) );
	}

	/**
	 * Cases for test_is_no_such_customer_error.
	 *
	 * @return array[]
	 */
	public function provide_is_no_such_customer_error_cases(): array {
		return [
			'code and param pair' => [
				(object) [
					'code'  => 'resource_missing',
					'param' => 'customer',
				],
				true,
			],
			'message only'        => [
				(object) [
					'type'    => 'invalid_request_error',
					'message' => "No such customer: 'cus_123'",
				],
				true,
			],
			'unrelated error'     => [
				(object) [
					'code'    => 'card_declined',
					'param'   => 'card',
					'type'    => 'card_error',
					'message' => 'Your card was declined.',
				],
				false,
			],
			'no error'            => [ null, false ],
		];
	}

	/**
	 * Ensure that get_wc_customer() returns the WooCommerce customer object for the current user.
	 *
	 * @param int  $stripe_customer_user_id The user ID of the Stripe customer.
	 * @param int  $wc_customer_user_id     The user ID of the session WC_Customer.
	 * @param bool $expect_wc_customer      Whether the session WC_Customer is expected to be returned.
	 *
	 * @dataProvider provide_get_wc_customer_cases
	 */
	public function test_get_wc_customer( int $stripe_customer_user_id, int $wc_customer_user_id, bool $expect_wc_customer ) {
		$original_wc_customer = \WC()->customer;

		$wc_customer = $this->getMockBuilder( \WC_Customer::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_id' ] )
			->getMock();
		$wc_customer->method( 'get_id' )
			->willReturn( $wc_customer_user_id );

		\WC()->customer = $wc_customer;

		try {
			$customer = new \WC_Stripe_Customer();
			$customer->set_user_id( $stripe_customer_user_id );

			$method = new \ReflectionMethod( \WC_Stripe_Customer::class, 'get_wc_customer' );
			$method->setAccessible( true );

			$wc_customer_result = $method->invoke( $customer );

			if ( $expect_wc_customer ) {
				$this->assertSame( $wc_customer, $wc_customer_result );
			} else {
				$this->assertNull( $wc_customer_result );
			}
		} finally {
			\WC()->customer = $original_wc_customer;
		}
	}

	/**
	 * Cases for test_get_wc_customer.
	 *
	 * @return array[]
	 */
	public function provide_get_wc_customer_cases(): array {
		return [
			'same user'                            => [ 123, 123, true ],
			'guest session for guest customer'     => [ 0, 0, true ],
			'different user'                       => [ 123, 456, false ],
			'guest session for registered user'    => [ 123, 0, false ],
			'logged-in session for guest customer' => [ 0, 456, false ],
		];
	}

	public function test_get_wc_customer_returns_null_without_session_customer() {
		$original_wc_customer = \WC()->customer;
		\WC()->customer       = null;

		try {
			$method = new \ReflectionMethod( \WC_Stripe_Customer::class, 'get_wc_customer' );
			$method->setAccessible( true );

			$this->assertNull( $method->invoke( new \WC_Stripe_Customer() ) );
		} finally {
			\WC()->customer = $original_wc_customer;
		}
	}

	/**
	 * Data provider for {@see test_generate_customer_request_via_create_customer()}.
	 */
	public function provide_test_generate_customer_request_via_create_customer_cases(): array {
		$jane_doe_user_data       = [
			'ID'         => 12345,
			'user_email' => 'test-user@example.com',
			'user_login' => 'test_user',
		];
		$jane_doe_user_meta_data  = [
			'billing_first_name' => 'Jane',
			'billing_last_name'  => 'Doe',
			'billing_address_1'  => '321 Main St',
			'billing_address_2'  => 'Apt 4B',
			'billing_city'       => 'Anytown',
			'billing_state'      => 'CA',
			'billing_postcode'   => '98765',
			'billing_country'    => 'US',
		];
		$jane_doe_expected_fields = [
			'email'             => 'test-user@example.com',
			'description'       => 'Name: Jane Doe, Username: test_user',
			'name'              => 'Jane Doe',
			'metadata'          => [],
			'preferred_locales' => [ 'en-US' ],
			'address'           => [
				'line1'       => '321 Main St',
				'line2'       => 'Apt 4B',
				'postal_code' => '98765',
				'city'        => 'Anytown',
				'state'       => 'CA',
				'country'     => 'US',
			],
		];

		$john_smith_wc_customer_data = [
			'get_first_name'        => 'John',
			'get_last_name'         => 'Smith',
			'get_email'             => 'test-wc-customer@example.com',
			'get_username'          => 'test_wc_customer',
			'get_billing_address_1' => '123 Customer St',
			'get_billing_address_2' => 'Apt 3C',
			'get_billing_city'      => 'Testville',
			'get_billing_state'     => 'ON',
			'get_billing_postcode'  => 'ABC 123',
			'get_billing_country'   => 'CA',
		];
		$john_smith_expected_fields  = [
			'email'             => 'test-wc-customer@example.com',
			'description'       => 'Name: John Smith, Username: test_wc_customer',
			'name'              => 'John Smith',
			'metadata'          => [],
			'preferred_locales' => [ 'en-US' ],
			'address'           => [
				'line1'       => '123 Customer St',
				'line2'       => 'Apt 3C',
				'postal_code' => 'ABC 123',
				'city'        => 'Testville',
				'state'       => 'ON',
				'country'     => 'CA',
			],
		];

		$jack_cash_billing_data    = [
			'billing_email'      => 'test-billing@example.com',
			'billing_first_name' => 'Jack',
			'billing_last_name'  => 'Cash',
			'billing_address_1'  => '456 Test St',
			'billing_address_2'  => 'Apt 2D',
			'billing_city'       => 'Tester',
			'billing_state'      => 'NY',
			'billing_postcode'   => '12345',
			'billing_country'    => 'US',
		];
		$jack_cash_expected_fields = [
			'email'             => 'test-billing@example.com',
			'description'       => 'Name: Jack Cash, Guest',
			'name'              => 'Jack Cash',
			'metadata'          => [],
			'preferred_locales' => [ 'en-US' ],
			'address'           => [
				'line1'       => '456 Test St',
				'line2'       => 'Apt 2D',
				'postal_code' => '12345',
				'city'        => 'Tester',
				'state'       => 'NY',
				'country'     => 'US',
			],
		];

		return [
			'user_meta preferred, no WC_Customer - fields from user and user meta'              => [
				'preferred_source' => 'user_meta',
				'user_data'        => $jane_doe_user_data,
				'user_meta_data'   => $jane_doe_user_meta_data,
				'wc_customer_data' => null,
				'billing_data'     => null,
				'expected'         => $jane_doe_expected_fields,
			],
			'user_meta preferred, no WC_Customer - fields from user and user meta using fallback names from meta and email from billing data' => [
				'preferred_source' => 'user_meta',
				'user_data'        => array_merge( $jane_doe_user_data, [ 'user_email' => '' ] ),
				'user_meta_data'   => array_merge(
					$jane_doe_user_meta_data,
					[
						'first_name'         => 'Jennifer',
						'last_name'          => 'Fallback',
						'billing_first_name' => '',
						'billing_last_name'  => '',
					]
				),
				'wc_customer_data' => null,
				'billing_data'     => array_merge( $jack_cash_billing_data, [ 'billing_email' => 'test-fallback-billing-email@example.com' ] ),
				'expected'         => array_merge(
					$jane_doe_expected_fields,
					[
						'email'       => 'test-fallback-billing-email@example.com',
						'name'        => 'Jennifer Fallback',
						'description' => 'Name: Jennifer Fallback, Username: test_user',
					]
				),
			],
			'wc_customer preferred, no user - fields from WC_Customer'                          => [
				'preferred_source' => 'wc_customer',
				'user_data'        => null,
				'user_meta_data'   => null,
				'wc_customer_data' => $john_smith_wc_customer_data,
				'billing_data'     => null,
				'expected'         => $john_smith_expected_fields,
			],
			'wc_customer preferred, no user - fields from WC_Customer; fallback names and email from billing data' => [
				'preferred_source' => 'wc_customer',
				'user_data'        => null,
				'user_meta_data'   => null,
				'wc_customer_data' => array_merge(
					$john_smith_wc_customer_data,
					[
						'get_email'      => '',
						'get_first_name' => '',
						'get_last_name'  => '',
					]
				),
				'billing_data'     => [
					'billing_email'      => 'test-fallback-billing-email@example.com',
					'billing_first_name' => 'Joseph',
					'billing_last_name'  => 'Fallback',
				],
				'expected'         => array_merge(
					$john_smith_expected_fields,
					[
						'email'       => 'test-fallback-billing-email@example.com',
						'name'        => 'Joseph Fallback',
						'description' => 'Name: Joseph Fallback, Username: test_wc_customer',
					]
				),
			],
			'user_meta preferred, no user or WC_Customer - fields from billing data'            => [
				'preferred_source' => 'user_meta',
				'user_data'        => null,
				'user_meta_data'   => null,
				'wc_customer_data' => null,
				'billing_data'     => $jack_cash_billing_data,
				'expected'         => $jack_cash_expected_fields,
			],
			'user_meta preferred, data present across all sources, user fields take precedence' => [
				'preferred_source' => 'user_meta',
				'user_data'        => $jane_doe_user_data,
				'user_meta_data'   => $jane_doe_user_meta_data,
				'wc_customer_data' => $john_smith_wc_customer_data,
				'billing_data'     => $jack_cash_billing_data,
				'expected'         => $jane_doe_expected_fields,
			],
			'user_meta preferred, no user data present, wc_customer_data present, billing fields take precedence' => [
				'preferred_source' => 'user_meta',
				'user_data'        => null,
				'user_meta_data'   => null,
				'wc_customer_data' => $john_smith_wc_customer_data,
				'billing_data'     => $jack_cash_billing_data,
				'expected'         => $jack_cash_expected_fields,
			],
			'wc_customer preferred, data present across all sources, wc_customer fields take precedence' => [
				'preferred_source' => 'wc_customer',
				'user_data'        => $jane_doe_user_data,
				'user_meta_data'   => $jane_doe_user_meta_data,
				'wc_customer_data' => $john_smith_wc_customer_data,
				'billing_data'     => $jack_cash_billing_data,
				'expected'         => $john_smith_expected_fields,
			],
			'wc_customer preferred, no wc_customer data present, user data present, billing fields take precedence' => [
				'preferred_source' => 'wc_customer',
				'user_data'        => $jane_doe_user_data,
				'user_meta_data'   => $jane_doe_user_meta_data,
				'wc_customer_data' => null,
				'billing_data'     => $jack_cash_billing_data,
				'expected'         => $jack_cash_expected_fields,
			],
		];
	}

	/**
	 * Test the generate_customer_request() method via create_customer().
	 *
	 * @dataProvider provide_test_generate_customer_request_via_create_customer_cases
	 *
	 * @param string           $preferred_customer_source The preferred source of customer data.
	 * @param array|null       $user_data                 The user data.
	 * @param array|null       $user_meta_data            The user meta data.
	 * @param array|null       $wc_customer_data          The WC customer data.
	 * @param array|null       $billing_data              The billing data.
	 */
	public function test_generate_customer_request_via_create_customer( string $preferred_customer_source, ?array $user_data, ?array $user_meta_data, ?array $wc_customer_data, ?array $billing_data, array $expected ) {
		/** @var \WC_Stripe_Customer & \PHPUnit\Framework\MockObject\MockObject $stripe_customer */
		$stripe_customer = $this->getMockBuilder( \WC_Stripe_Customer::class )
			->disableOriginalConstructor()
			->onlyMethods(
				[
					'get_user',
					'get_wc_customer',
					'get_billing_data_field',
					'get_existing_customer',
				]
			)
			->getMock();
		/*
			* We really want to focus on testing generate_customer_request(), which is called early on in create_customer().
			* We thus want to stub out get_existing_customer(), as it is not always called, and then throw an exception from
			* within the 'wc_stripe_create_customer_args' filter, as that allows us to interrogate the data generated by generate_customer_request().
			*/
		$stripe_customer->method( 'get_existing_customer' )->willReturn( [] );

		$create_customer_args_filter = function ( $create_customer_args ) use ( $expected ) {
			$this->assertCount( count( $expected ), $create_customer_args );
			foreach ( $expected as $key => $value ) {
				$this->assertArrayHasKey( $key, $create_customer_args );
				$this->assertEquals( $value, $create_customer_args[ $key ] );
			}
			throw new \Exception( 'test_exception', 321 );
		};
		add_filter( 'wc_stripe_create_customer_args', $create_customer_args_filter, 10, 1 );

		$preferred_customer_source_filter = function ( $preferred_customer_source_arg ) use ( $preferred_customer_source ) {
			return $preferred_customer_source;
		};
		add_filter( 'wc_stripe_customer_data_preferred_source', $preferred_customer_source_filter, 10, 1 );

		$user_return_value = false;
		if ( is_array( $user_data ) ) {
			if ( ! isset( $user_data['ID'] ) ) {
				$user_data['ID'] = 12345;
			}
			$user_return_value = new \WP_User( (object) $user_data );
		}
		$stripe_customer->method( 'get_user' )->willReturn( $user_return_value );

		$user_meta_filter = null;
		if ( is_array( $user_meta_data ) ) {
			$user_meta_filter = function ( $user_meta_value, $user_id, $meta_key, $single ) use ( $user_meta_data ) {
				if ( $single && isset( $user_meta_data[ $meta_key ] ) ) {
					return $user_meta_data[ $meta_key ];
				}
				return $user_meta_value;
			};
			add_filter( 'get_user_metadata', $user_meta_filter, 10, 4 );
		}

		$wc_customer_return_value = null;
		if ( is_array( $wc_customer_data ) ) {
			$mock_wc_customer = $this->getMockBuilder( \WC_Customer::class )
				->disableOriginalConstructor()
				->onlyMethods( array_keys( $wc_customer_data ) )
				->getMock();

			foreach ( $wc_customer_data as $key => $value ) {
				$mock_wc_customer->method( $key )
					->willReturn( $value );
			}

			$wc_customer_return_value = $mock_wc_customer;
		}

		$stripe_customer->method( 'get_wc_customer' )
			->willReturn( $wc_customer_return_value );

		$billing_data_callback = function ( $field, $args ) use ( $billing_data ) {
			if ( is_array( $billing_data ) && isset( $billing_data[ $field ] ) ) {
				return $billing_data[ $field ];
			}
			return '';
		};

		$stripe_customer->method( 'get_billing_data_field' )
			->will( $this->returnCallback( $billing_data_callback ) );

		$caught_exception = null;
		try {
			$stripe_customer->create_customer( [] );
		} catch ( \Throwable $e ) {
			$caught_exception = $e;
		}

		// Perform all cleanup before assertions.

		if ( null !== $user_meta_filter ) {
			remove_filter( 'get_user_metadata', $user_meta_filter, 10 );
		}

		remove_filter( 'wc_stripe_customer_data_preferred_source', $preferred_customer_source_filter, 10 );

		remove_filter( 'wc_stripe_create_customer_args', $create_customer_args_filter, 10 );

		// Make sure we caught the expected exception.
		$this->assertInstanceOf( \Exception::class, $caught_exception );
		$this->assertEquals( 'test_exception', $caught_exception->getMessage() );
		$this->assertEquals( 321, $caught_exception->getCode() );
	}
}
