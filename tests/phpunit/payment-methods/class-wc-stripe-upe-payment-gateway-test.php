<?php

use Automattic\WooCommerce\Blocks\Utils\CartCheckoutUtils;
use Automattic\WooCommerce\Enums\OrderStatus;

/**
 * Unit tests for the UPE payment gateway
 */
class WC_Stripe_UPE_Payment_Gateway_Test extends WC_Mock_Stripe_API_Unit_Test_Case {
	/**
	 * Asserts the exact persisted marker without exposing a production getter only for tests.
	 *
	 * @var string
	 */
	private const ADAPTIVE_PRICING_AMOUNT_MISMATCH_OPTION = 'wc_stripe_adaptive_pricing_session_amount_mismatch_detected';

	/**
	 * The Stripe HTTP fake added by mock_paid_earlier_checkout_session().
	 *
	 * @var callable|null
	 */
	private $paid_session_http_filter = null;

	/**
	 * Mock UPE Gateway
	 *
	 * @var WC_Stripe_UPE_Payment_Gateway
	 */
	private $mock_gateway;

	/**
	 * Mock WC Stripe Customer
	 *
	 * @var WC_Stripe_Customer
	 */
	private $mock_stripe_customer;

	/**
	 * Array of available payment methods.
	 *
	 * @var array
	 */
	private $available_payment_methods;

	/**
	 * Mocked value of return_url.
	 *
	 * @var string
	 */
	const MOCK_RETURN_URL = 'test_url';

	/**
	 * The form `MOCK_RETURN_URL` takes after being passed through `wp_safe_redirect()` /
	 * `wp_sanitize_redirect()` — a leading `/` is prepended to scheme-less URLs.
	 *
	 * @var string
	 */
	const MOCK_RETURN_URL_AFTER_REDIRECT = '/test_url';

	/**
	 * Base template for Stripe card payment method.
	 */
	const MOCK_CARD_PAYMENT_METHOD_TEMPLATE = [
		'id'                            => 'pm_mock',
		'type'                          => WC_Stripe_Payment_Methods::CARD,
		WC_Stripe_Payment_Methods::CARD => [
			'brand'     => 'visa',
			'networks'  => [ 'preferred' => 'visa' ],
			'exp_month' => '7',
			'funding'   => 'credit',
			'last4'     => '4242',
		],
	];

	/**
	 * Base template for SEPA Direct Debit payment method.
	 */
	const MOCK_SEPA_PAYMENT_METHOD_TEMPLATE = [
		'type'                                => WC_Stripe_Payment_Methods::SEPA_DEBIT,
		'object'                              => 'payment_method',
		WC_Stripe_Payment_Methods::SEPA_DEBIT => [
			'last4'       => '7061',
			'fingerprint' => 'fp_mock',
		],
	];

	/**
	 * Base template for Stripe payment intent.
	 */
	const MOCK_CARD_PAYMENT_INTENT_TEMPLATE = [
		'id'                   => 'pi_mock',
		'object'               => 'payment_intent',
		'status'               => WC_Stripe_Intent_Status::SUCCEEDED,
		'last_payment_error'   => [],
		'client_secret'        => 'cs_mock',
		'charges'              => [
			'total_count' => 1,
			'data'        => [
				[
					'id'                     => 'ch_mock',
					'captured'               => true,
					'payment_method_details' => [],
					'status'                 => 'succeeded',
				],
			],
		],
		'payment_method_types' => [
			WC_Stripe_Payment_Methods::CARD,
			WC_Stripe_Payment_Methods::LINK,
		],
	];

	/**
	 * Base template for Wallet payment intent.
	 */
	const MOCK_WECHAT_PAY_PAYMENT_INTENT_TEMPLATE = [
		'id'                 => 'pi_mock',
		'object'             => 'payment_intent',
		'status'             => 'succeeded',
		'last_payment_error' => [],
		'client_secret'      => 'cs_mock',
		'charges'            => [
			'total_count' => 1,
			'data'        => [
				[
					'id'                     => 'ch_mock',
					'captured'               => true,
					'payment_method_details' => [],
					'status'                 => 'succeeded',
				],
			],
		],
	];

	/**
	 * Base template for Stripe payment intent.
	 */
	const MOCK_CARD_SETUP_INTENT_TEMPLATE = [
		'object'           => 'setup_intent',
		'status'           => WC_Stripe_Intent_Status::SUCCEEDED,
		'client_secret'    => 'cs_mock',
		'last_setup_error' => [],
	];

	/**
	 * Initial setup.
	 */
	public function set_up() {
		parent::set_up();

		update_option( WC_Stripe_Feature_Flags::AMAZON_PAY_FEATURE_FLAG_NAME, 'yes' );

		$upe_helper = new UPE_Test_Helper();
		$upe_helper->enable_upe();
		$upe_helper->reload_payment_gateways();

		$stripe_settings                               = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['sepa_tokens_for_ideal']      = 'yes';
		$stripe_settings['sepa_tokens_for_bancontact'] = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$this->mock_gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods(
				[
					'create_and_confirm_intent_for_off_session',
					'generate_payment_request',
					'get_latest_charge_from_intent',
					'get_return_url',
					'get_stripe_customer_id',
					'has_subscription',
					'maybe_process_pre_orders',
					'mark_order_as_pre_ordered',
					'is_pre_order_item_in_cart',
					'is_pre_order_product_charged_upfront',
					'prepare_order_source',
					'stripe_request',
					'get_stripe_customer_from_order',
					'display_order_fee',
					'display_order_payout',
					'get_intent_from_order',
					'has_pre_order_charged_upon_release',
					'has_pre_order',
					'is_pre_order_completed',
					'update_saved_payment_method_address',
				]
			)
			->getMock();

		$this->mock_gateway
			->method( 'get_return_url' )
			->will(
				$this->returnValue( self::MOCK_RETURN_URL )
			);

		$this->mock_gateway->intent_controller = $this->getMockBuilder( WC_Stripe_Intent_Controller::class )
			->onlyMethods( [ 'create_and_confirm_payment_intent', 'update_and_confirm_payment_intent', 'create_and_confirm_setup_intent' ] )
			->getMock();

		$this->mock_stripe_customer = $this->getMockBuilder( WC_Stripe_Customer::class )
			->disableOriginalConstructor()
			->onlyMethods(
				[
					'create_customer',
					'update_customer',
				]
			)
			->getMock();

		$this->mock_stripe_customer
			->method( 'create_customer' )
			->will(
				$this->returnValue( 'cus_mock' )
			);
		$this->mock_stripe_customer
			->method( 'update_customer' )
			->will(
				$this->returnValue( 'cus_mock' )
			);

		$order_helper = $this->createPartialMock(
			WC_Stripe_Order_Helper::class,
			[ 'lock_order_payment', 'unlock_order_payment' ]
		);

		$order_helper
			->method( 'lock_order_payment' )
			->will(
				$this->returnValue( false )
			);

		$order_helper->method( 'unlock_order_payment' );

		WC_Stripe_Order_Helper::set_instance( $order_helper );

		// Clear any notices left over from previous tests so per-test assertions
		// against wc_get_notices() are reliable.
		if ( function_exists( 'wc_clear_notices' ) ) {
			wc_clear_notices();
		}
	}

	public function tear_down() {
		if ( null !== $this->paid_session_http_filter ) {
			remove_filter( 'pre_http_request', $this->paid_session_http_filter );
		}
		WC_Stripe_Test_Helper::forget_database_cache_entries( 'paid_cart_' );
		delete_option( WC_Stripe_Feature_Flags::AMAZON_PAY_FEATURE_FLAG_NAME );
		delete_option( self::ADAPTIVE_PRICING_AMOUNT_MISMATCH_OPTION );
		delete_option( $this->get_payment_method_lock_option_name( 'pm_mock' ) );

		if ( WC()->session ) {
			$amount_mismatch_session_key = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Checkout_Session_Context::class, 'AMOUNT_MISMATCH_SESSION_KEY', 'string' );
			WC()->session->set( $amount_mismatch_session_key, null );
			// In-memory session data survives the per-test DB rollback.
			WC()->session->set( 'order_awaiting_payment', null );
		}

		// The tests in this file do not mock ALL the calls to the Stripe API, and as we use mocked API keys they trigger the 401 rate-limiter,
		// this is not a problem for these tests as they don't depend on the reponses.
		//
		// TODO: Remove this once we've mocked all calls to the Stripe API (either using the pre_http_request filter, or by using a mocked WC_Stripe_API class).
		WC_Stripe_Database_Cache::delete( WC_Stripe_API::INVALID_API_KEY_ERROR_COUNT_CACHE_KEY );

		parent::tear_down();
	}

	/**
	 * Helper function to ensure that scripts and styles are de-registered and de-queued.
	 *
	 * @param string[] $script_handles The script handles to clean up.
	 * @param string[] $style_handles  The style handles to clean up.
	 * @return void
	 */
	protected function clean_up_scripts( array $script_handles = [], array $style_handles = [] ): void {
		foreach ( $script_handles as $script_handle ) {
			wp_deregister_script( $script_handle );
			wp_dequeue_script( $script_handle );
		}

		foreach ( $style_handles as $style_handle ) {
			wp_deregister_style( $style_handle );
			wp_dequeue_style( $style_handle );
		}
	}

	/**
	 * Helper function to set $_POST vars for saved payment method.
	 */
	private function set_postvars_for_saved_payment_method() {
		$token = WC_Helper_Token::create_token( 'pm_mock' );
		$_POST = [
			'payment_method'                                             => WC_Stripe_UPE_Payment_Gateway::ID,
			'wc-' . WC_Stripe_UPE_Payment_Gateway::ID . '-payment-token' => (string) $token->get_id(),
		];
		return $token;
	}

	/**
	 * Convert response array to object.
	 */
	private function array_to_object( $array ) {
		return json_decode( wp_json_encode( $array ) );
	}

	/**
	 * Returns the database option name used to lock a PaymentMethod.
	 *
	 * @param string $payment_method_id Stripe PaymentMethod identifier.
	 * @return string
	 */
	private function get_payment_method_lock_option_name( string $payment_method_id ): string {
		$prefix = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_UPE_Payment_Gateway::class, 'PAYMENT_METHOD_LOCK_OPTION_PREFIX', 'string' );
		return $prefix . md5( $payment_method_id );
	}

	/**
	 * @dataProvider provide_setup_intent_order_associations
	 *
	 * @param bool        $order_exists     Whether the order should exist.
	 * @param string|null $stored_intent_id SetupIntent ID stored on the order.
	 * @param string      $returned_intent_id SetupIntent ID supplied on redirect.
	 * @param bool        $expected         Whether the redirect belongs to the order.
	 */
	public function test_is_order_associated_to_setup_intent( bool $order_exists, ?string $stored_intent_id, string $returned_intent_id, bool $expected ) {
		$order_id = 999999999;
		if ( $order_exists ) {
			$order = WC_Helper_Order::create_order();
			$order->set_billing_email( 'new-checkout-address@example.com' );
			$order->save();
			$order_id = $order->get_id();

			if ( null !== $stored_intent_id ) {
				WC_Stripe_Order_Helper::get_instance()->update_stripe_setup_intent_id( $order, $stored_intent_id );
				$order->save();
			}
		}

		$this->mock_gateway->expects( $this->never() )->method( 'stripe_request' );

		$method = new ReflectionMethod( WC_Stripe_UPE_Payment_Gateway::class, 'is_order_associated_to_setup_intent' );
		$method->setAccessible( true );

		$this->assertSame( $expected, $method->invoke( $this->mock_gateway, $order_id, $returned_intent_id ) );
	}

	/**
	 * @return array[]
	 */
	public function provide_setup_intent_order_associations(): array {
		return [
			'matching stored intent with changed order email' => [ true, 'seti_matching', 'seti_matching', true ],
			'different stored intent'                         => [ true, 'seti_stored', 'seti_returned', false ],
			'missing stored intent'                           => [ true, null, 'seti_returned', false ],
			'missing order'                                   => [ false, null, 'seti_returned', false ],
		];
	}

	/**
	 * Helper function to get amount, description, and metadata for Stripe requests.
	 *
	 * @param WC_Order $order Test WC Order.
	 *
	 * @return array
	 */
	private function get_order_details( $order ) {
		$total        = $order->get_total();
		$currency     = $order->get_currency();
		$order_id     = $order->get_id();
		$order_number = $order->get_order_number();
		$order_key    = $order->get_order_key();
		$total_tax    = $order->get_total_tax();
		$amount       = WC_Stripe_Helper::get_stripe_amount( $total, $currency );
		$description  = "Test Blog - Order $order_number";
		$metadata     = [
			'customer_name'              => 'Jeroen Sormani',
			'customer_email'             => 'admin@example.org',
			'site_url'                   => 'http://example.org',
			'order_id'                   => $order_number,
			'order_key'                  => $order_key,
			'payment_type'               => 'single',
			'signature'                  => sprintf( '%d:%s', $order->get_id(), md5( implode( '-', [ absint( $order->get_id() ), $order->get_order_key(), $order->get_customer_id(), $amount ] ) ) ),
			'tax_amount'                 => WC_Stripe_Helper::get_stripe_amount( $total_tax, strtolower( $currency ) ),
			'is_legacy_checkout_enabled' => 'no',
			'is_oc_enabled'              => 'no',
			'pmc_enabled'                => 'no',
		];
		return [ $amount, $description, $metadata, strtolower( $currency ) ];
	}

	/**
	 * Helper method to create a mock express checkout payment method.
	 *
	 * @param string $payment_method_id      The payment method ID.
	 * @param string $express_payment_method The express payment method type.
	 * @return object The mock express checkout payment method.
	 */
	private function get_mock_express_checkout_payment_method( string $payment_method_id, string $express_payment_method ): object {
		return (object) [
			'id'              => $payment_method_id,
			'object'          => 'payment_method',
			'billing_details' => [
				'address' => [
					'city'        => 'San Francisco',
					'country'     => 'US',
					'line1'       => '60 29th Street 343',
					'line2'       => '',
					'postal_code' => '94110',
					'state'       => 'CA',
				],
				'email'   => 'test.express.checkout@example.com',
				'name'    => 'Test Express Checkout',
				'phone'   => '+1234567890',
				'tax_id'  => null,
			],
			'type'            => 'card',
			'card'            => [
				'brand'       => 'visa',
				'last4'       => '4242',
				'country'     => 'US',
				'exp_month'   => '12',
				'exp_year'    => '2025',
				'funding'     => 'credit',
				'fingerprint' => 'FingerMOCK',
				'wallet'      => [
					'type'                  => $express_payment_method,
					$express_payment_method => [
						'type' => $express_payment_method,
					],
				],
			],
		];
	}

	/**
	 * @dataProvider get_upe_available_payment_methods_provider
	 */
	public function test_get_upe_available_payment_methods( $country, $available_payment_methods ) {
		$this->mock_payment_method_configurations( $available_payment_methods );
		$this->set_stripe_account_data( [ 'country' => $country ] ); // TODO: Verify if the country is actually changing in the gateway.
		$this->assertSame( $available_payment_methods, $this->mock_gateway->get_upe_available_payment_methods(), "Available payment methods are not the same for $country" );
	}

	/**
	 * Data provider for {@see test_get_upe_available_payment_methods()}.
	 *
	 * @return array[]
	 */
	public function get_upe_available_payment_methods_provider(): array {
		return [
			[
				'US',
				[
					WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_ACH::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Alipay::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Amazon_Pay::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_BLIK::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Klarna::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Affirm::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Afterpay_Clearpay::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Eps::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Bancontact::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Ideal::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Sepa::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_P24::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Multibanco::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Link::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Wechat_Pay::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Cash_App_Pay::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_ACSS::STRIPE_ID,
				],
			],
			[
				'NON_US',
				[
					WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_BLIK::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Eps::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Bancontact::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Ideal::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Sepa::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_P24::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Link::STRIPE_ID,
				],
			],
			[
				'PL',
				[
					WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_ACH::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_BLIK::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Klarna::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Eps::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Bancontact::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Ideal::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Sepa::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_P24::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Multibanco::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Link::STRIPE_ID,
				],
			],
		];
	}

	/**
	 * Tests for `get_upe_enabled_at_checkout_payment_method_ids`.
	 *
	 * @param array $available_methods The available payment methods.
	 * @param bool $oc_enabled Whether the OC feature is enabled.
	 * @param array $expected The expected payment method IDs.
	 * @return void
	 *
	 * @dataProvider provide_test_get_upe_enabled_at_checkout_payment_method_ids
	 */
	public function test_get_upe_enabled_at_checkout_payment_method_ids( $available_methods, $oc_enabled, $expected ) {
		$this->mock_gateway->oc_enabled = $oc_enabled;

		$this->mock_payment_method_configurations( $available_methods );

		$actual = $this->mock_gateway->get_upe_enabled_at_checkout_payment_method_ids();

		// Clean up.
		$this->mock_gateway->oc_enabled = false;

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Data provider for `test_get_upe_enabled_at_checkout_payment_method_ids`.
	 *
	 * @return array[]
	 */
	public function provide_test_get_upe_enabled_at_checkout_payment_method_ids() {
		return [
			'Default'    => [
				'available methods' => [
					WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Link::STRIPE_ID,
				],
				'OC enabled'        => false,
				'expected'          => [
					WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Link::STRIPE_ID,
				],
			],
			'OC enabled' => [
				'available methods (ignored)' => [
					WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Link::STRIPE_ID,
				],
				'OC enabled'                  => true,
				'expected'                    => [
					WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID,
					WC_Stripe_UPE_Payment_Method_Link::STRIPE_ID,
				],
			],
		];
	}

	/**
	 * CLASSIC CHECKOUT TESTS.
	 */

	/**
	 * Test payment fields HTML output.
	 */
	public function test_payment_fields_outputs_fields() {
		$this->mock_gateway->payment_fields();
		$this->expectOutputRegex( '/<div class="wc-stripe-upe-element" data-payment-method-type="card"><\/div>/' );
	}

	/**
	 * Test that payment_scripts registers the wc-stripe-upe-classic script with the correct version and dependencies.
	 *
	 * Because build/upe-classic.asset.php may not be present in test environments, we have conditional logic as follows:
	 *  - When build/upe-classic.asset.php exists, we verify the script version and dependencies from that file are used.
	 *  - When build/upe-classic.asset.php does not exist, we verify the fallback values are used.
	 */
	public function test_payment_scripts_registers_script_with_correct_version(): void {
		$asset_path = WC_STRIPE_PLUGIN_PATH . '/build/upe-classic.asset.php';

		// Determine the expected version without modifying any files: if the compiled asset file
		// is present (i.e. a build has been run), mirror the same logic used in payment_scripts().
		$expected_version      = WC_STRIPE_VERSION;
		$expected_dependencies = [ 'stripe', 'wc-checkout', 'jquery-blockui', 'wc-stripe-checkout-settings' ];
		if ( file_exists( $asset_path ) ) {
			$asset = require $asset_path;
			if ( is_array( $asset ) ) {
				if ( isset( $asset['version'] ) ) {
					$expected_version = $asset['version'];
				}
				if ( isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ) {
					$expected_dependencies = array_merge( $expected_dependencies, $asset['dependencies'] );
				}
			}
		} else {
			$expected_dependencies = array_merge( $expected_dependencies, [ 'wp-i18n' ] );
		}

		// Build a gateway mock that stubs javascript_params to avoid full WooCommerce/Stripe
		// account setup, which is not the subject of this test.
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods( [ 'javascript_params', 'get_return_url' ] )
			->getMock();
		$gateway->method( 'javascript_params' )->willReturn( [] );
		$gateway->method( 'get_return_url' )->willReturn( self::MOCK_RETURN_URL );
		$gateway->enabled = 'yes';

		// Make is_checkout() return true so payment_scripts() passes its page guard.
		add_filter( 'woocommerce_is_checkout', '__return_true' );

		$this->clean_up_scripts(
			[ 'stripe', 'wc-stripe-upe-classic', 'wc-stripe-checkout-settings' ],
			[ 'stripelink_styles', 'wc-stripe-upe-classic' ]
		);

		$gateway->payment_scripts();

		// The script should be registered with the version we derived above.
		$script_is_registered = wp_script_is( 'wc-stripe-upe-classic', 'registered' );
		$registered_script    = wp_scripts()->registered['wc-stripe-upe-classic'] ?? null;

		// Clean up registered scripts/styles and the filter so subsequent tests are not affected.
		remove_filter( 'woocommerce_is_checkout', '__return_true' );

		$this->clean_up_scripts(
			[ 'stripe', 'wc-stripe-upe-classic', 'wc-stripe-checkout-settings' ],
			[ 'stripelink_styles', 'wc-stripe-upe-classic' ]
		);

		$this->assertTrue( $script_is_registered, 'wc-stripe-upe-classic script is not registered' );
		$this->assertNotNull( $registered_script, 'wc-stripe-upe-classic script is not a valid object' );
		$this->assertSame( $expected_version, $registered_script->ver, 'wc-stripe-upe-classic script version is not the same as the expected version' );
		$this->assertSame( $expected_dependencies, $registered_script->deps, 'wc-stripe-upe-classic script dependencies are not the same as the expected dependencies' );
	}

	/**
	 * The bootstrap derives its readiness gate from `scriptDependencies`, so the
	 * localized list must match the build dependencies and precede early wallets.
	 */
	public function test_payment_scripts_localizes_script_dependencies(): void {
		$asset_path            = WC_STRIPE_PLUGIN_PATH . '/build/upe-classic.asset.php';
		$expected_dependencies = [];
		if ( file_exists( $asset_path ) ) {
			$asset = require $asset_path;
			if ( is_array( $asset ) && isset( $asset['dependencies'] ) && is_array( $asset['dependencies'] ) ) {
				$expected_dependencies = $asset['dependencies'];
			}
		}

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods( [ 'javascript_params', 'get_return_url' ] )
			->getMock();
		$gateway->method( 'javascript_params' )->willReturn(
			[
				'isOCEnabled'               => true,
				'showStripeDeveloperWidget' => true,
			]
		);
		$gateway->method( 'get_return_url' )->willReturn( self::MOCK_RETURN_URL );
		$gateway->enabled = 'yes';

		$express_helper = $this->createMock( WC_Stripe_Express_Checkout_Helper::class );
		$express_helper->method( 'is_page_supported' )->willReturn( true );
		$express_helper->method( 'should_show_express_checkout_button' )->willReturn( true );
		$express                          = $this->getMockBuilder( WC_Stripe_Express_Checkout_Element::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'javascript_params' ] )
			->getMock();
		$express->express_checkout_helper = $express_helper;
		$express->method( 'javascript_params' )->willReturn( [ 'button' => [ 'theme' => 'white' ] ] );

		$original_scripts = wp_scripts();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate script registration and printing state from other tests.
		$GLOBALS['wp_scripts'] = clone $original_scripts;
		// Registered dependencies are objects, so cloning only the registry would share their mutable state.
		foreach ( wp_scripts()->registered as $handle => $dependency ) {
			wp_scripts()->registered[ $handle ] = clone $dependency;
		}
		wp_scripts()->done = [];
		add_filter( 'woocommerce_is_checkout', '__return_true' );
		$this->clean_up_scripts( [ 'stripe', 'wc-stripe-upe-classic', 'wc-stripe-checkout-settings' ], [ 'stripelink_styles', 'wc-stripe-upe-classic' ] );
		$this->clean_up_scripts( [ 'wc_stripe_express_checkout' ] );

		$add_marker = static function ( $params ) {
			$params['extensionMarker'] = 'extension-value';
			return $params;
		};
		add_filter( 'wc_stripe_upe_params', $add_marker );

		try {
			WC_Frontend_Scripts::load_scripts();
			$express->scripts();
			$gateway->payment_scripts();
			$localized = wp_scripts()->get_data( 'wc-stripe-checkout-settings', 'data' );
			$this->assertContains( 'wc-stripe-checkout-settings', wp_scripts()->registered['wc_stripe_express_checkout']->deps );
			$this->assertIsString( $localized, 'wc_stripe_upe_params was not localized' );
			$this->assertStringContainsString( 'extension-value', $localized );
			$this->assertMatchesRegularExpression( '/var wc_stripe_upe_params = (\{.*\});/s', $localized );
			preg_match( '/var wc_stripe_upe_params = (\{.*\});/s', $localized, $matches );
			$params = json_decode( $matches[1], true );

			$this->assertArrayHasKey( 'scriptDependencies', $params );
			$this->assertSame( $expected_dependencies, $params['scriptDependencies'] );

			ob_start();
			wp_scripts()->do_items( [ 'wc_stripe_express_checkout', 'wc-stripe-upe-classic' ], 1 );
			$output = ob_get_clean();

			$this->assertSame( 1, substr_count( $output, 'var wc_stripe_upe_params = ' ) );
			$this->assertSame( 1, substr_count( $output, 'var wc_stripe_express_checkout_params = ' ) );
			$this->assertStringContainsString( 'extension-value', $output );
			$this->assertStringContainsString( 'var wc_stripe_express_checkout_params = {"button":{"theme":"white"}};', $output );
			$settings_position         = strpos( $output, 'var wc_stripe_upe_params = ' );
			$express_settings_position = strpos( $output, 'var wc_stripe_express_checkout_params = ' );
			$express_position          = strpos( $output, 'id="wc_stripe_express_checkout-js"' );
			$this->assertIsInt( $settings_position );
			$this->assertIsInt( $express_settings_position );
			$this->assertIsInt( $express_position );
			$this->assertLessThan( $express_position, $settings_position, 'Early wallets must receive filtered settings before initialization.' );
			$this->assertLessThan( $express_position, $express_settings_position, 'Express settings must be available before initialization.' );
		} finally {
			remove_filter( 'wc_stripe_upe_params', $add_marker );
			remove_filter( 'woocommerce_is_checkout', '__return_true' );
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Restore the script registry after printing the checkout bundles.
			$GLOBALS['wp_scripts'] = $original_scripts;
			$this->clean_up_scripts( [], [ 'stripelink_styles', 'wc-stripe-upe-classic', 'wc_stripe_express_checkout_style' ] );
		}
	}

	/**
	 * A wc_stripe_upe_params filter callback returning a non-array must not
	 * fatal payment_scripts(); the unfiltered params are used instead, without
	 * re-running the side-effectful javascript_params().
	 */
	public function test_payment_scripts_survives_non_array_upe_params_filter(): void {
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods( [ 'javascript_params', 'get_return_url' ] )
			->getMock();
		$gateway->expects( $this->once() )->method( 'javascript_params' )->willReturn( [ 'isCheckout' => true ] );
		$gateway->method( 'get_return_url' )->willReturn( self::MOCK_RETURN_URL );
		$gateway->enabled = 'yes';

		add_filter( 'woocommerce_is_checkout', '__return_true' );
		add_filter( 'wc_stripe_upe_params', '__return_null' );
		$this->clean_up_scripts( [ 'stripe', 'wc-stripe-upe-classic', 'wc-stripe-checkout-settings' ], [ 'stripelink_styles', 'wc-stripe-upe-classic' ] );

		$gateway->payment_scripts();
		$localized = wp_scripts()->get_data( 'wc-stripe-checkout-settings', 'data' );

		remove_filter( 'wc_stripe_upe_params', '__return_null' );
		remove_filter( 'woocommerce_is_checkout', '__return_true' );
		$this->clean_up_scripts( [ 'stripe', 'wc-stripe-upe-classic', 'wc-stripe-checkout-settings' ], [ 'stripelink_styles', 'wc-stripe-upe-classic' ] );

		$this->assertIsString( $localized, 'wc_stripe_upe_params was not localized' );
		preg_match( '/var wc_stripe_upe_params = (\{.*\});/s', $localized, $matches );
		$params = json_decode( $matches[1], true );

		// wp_localize_script() casts scalar values to strings.
		$this->assertSame( '1', $params['isCheckout'] );
		$this->assertArrayHasKey( 'scriptDependencies', $params );
	}

	/**
	 * Express and Blocks checkout must receive filtered settings without printing the classic runtime.
	 *
	 * @since x.x.x
	 * @return void
	 */
	public function test_shared_settings_can_print_without_classic_checkout(): void {
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->onlyMethods( [ 'javascript_params' ] )
			->getMock();
		$gateway->method( 'javascript_params' )->willReturn( [ 'key' => 'pk_test_example' ] );
		$gateway->enabled = 'yes';
		$filter           = static function ( $params ) {
			$params['locale'] = 'fr';
			return $params;
		};

		add_filter( 'woocommerce_is_checkout', '__return_true' );
		add_filter( 'wc_stripe_upe_params', $filter );
		$this->clean_up_scripts( [ 'stripe', 'wc-stripe-upe-classic', 'wc-stripe-checkout-settings' ] );

		try {
			$gateway->payment_scripts();
			ob_start();
			wp_scripts()->do_items( [ 'wc-stripe-checkout-settings' ] );
			$output = ob_get_clean();

			$this->assertStringContainsString( 'var wc_stripe_upe_params = ', $output );
			$this->assertStringContainsString( '"locale":"fr"', $output );
			$this->assertStringNotContainsString( 'src=', $output );
			$this->assertFalse( wp_script_is( 'wc-stripe-upe-classic', 'done' ) );
		} finally {
			remove_filter( 'woocommerce_is_checkout', '__return_true' );
			remove_filter( 'wc_stripe_upe_params', $filter );
			$this->clean_up_scripts( [ 'stripe', 'wc-stripe-upe-classic', 'wc-stripe-checkout-settings' ], [ 'stripelink_styles', 'wc-stripe-upe-classic' ] );
		}
	}

	/**
	 * The per-wallet Apple Pay and Google Pay flags must come from the method-specific check,
	 * not the any-method aggregate: when only another wallet's locations cover the page, the
	 * aggregate is true but Apple/Google Pay must still be reported as disabled.
	 *
	 * @param bool $apple_enabled What the helper reports for Apple Pay in this context.
	 * @param bool $google_enabled What the helper reports for Google Pay in this context.
	 *
	 * @dataProvider provide_apple_google_pay_enabled
	 */
	public function test_javascript_params_exposes_method_specific_apple_google_pay_flags( $apple_enabled, $google_enabled ) {
		$helper = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->onlyMethods( [ 'is_apple_pay_enabled', 'is_google_pay_enabled', 'is_amazon_pay_enabled', 'is_link_enabled', 'is_express_checkout_enabled' ] )
			->getMock();
		$helper->method( 'is_apple_pay_enabled' )->willReturn( $apple_enabled );
		$helper->method( 'is_google_pay_enabled' )->willReturn( $google_enabled );
		// Amazon Pay alone keeps the aggregate true regardless of Apple/Google Pay.
		$helper->method( 'is_amazon_pay_enabled' )->willReturn( true );
		$helper->method( 'is_link_enabled' )->willReturn( false );
		$helper->method( 'is_express_checkout_enabled' )->willReturn( true );

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods(
				[
					'get_return_url',
					'get_stripe_return_url',
					'is_changing_payment_method_for_subscription',
					'is_subscription_item_in_cart',
					'get_express_checkout_helper',
				]
			)
			->getMock();
		$gateway->method( 'get_return_url' )->willReturn( '' );
		$gateway->method( 'get_stripe_return_url' )->willReturn( '' );
		$gateway->method( 'is_changing_payment_method_for_subscription' )->willReturn( false );
		$gateway->method( 'is_subscription_item_in_cart' )->willReturn( false );
		$gateway->method( 'get_express_checkout_helper' )->willReturn( $helper );

		$this->set_stripe_account_data( [ 'country' => 'US' ] );

		$params = $gateway->javascript_params();

		$this->assertSame( $apple_enabled, $params['isApplePayEnabled'] );
		$this->assertSame( $google_enabled, $params['isGooglePayEnabled'] );
		$this->assertTrue( $params['isExpressCheckoutEnabled'] );
	}

	/**
	 * Data provider for {@see test_javascript_params_exposes_method_specific_apple_google_pay_flags()}.
	 *
	 * @return array<string, array{0: bool, 1: bool}>
	 */
	public function provide_apple_google_pay_enabled() {
		return [
			'neither'     => [ false, false ],
			'both'        => [ true, true ],
			'Apple only'  => [ true, false ],
			'Google only' => [ false, true ],
		];
	}

	/**
	 * The billing source for the deferred-payment flows is selected all-or-nothing:
	 * the order on a validated pay-for-order page (so guests still get full address
	 * details), otherwise the customer, with a wholesale fallback to the customer when
	 * the order has no usable billing email.
	 *
	 * @dataProvider provide_deferred_flow_billing_data_scenarios
	 *
	 * @param bool   $is_pay_for_order Whether the page is the validated pay-for-order endpoint.
	 * @param bool   $order_has_email  Whether the order carries a billing email.
	 * @param bool   $with_customer    Whether a customer is available as a source.
	 * @param string $expected_source  Expected source: 'order', 'customer', or 'none'.
	 */
	public function test_get_deferred_flow_billing_data( bool $is_pay_for_order, bool $order_has_email, bool $with_customer, string $expected_source ) {
		$order_billing    = [
			'name'    => 'Order Buyer',
			'email'   => 'order-buyer@example.com',
			'phone'   => '+15551234567',
			'address' => [
				'country'     => 'US',
				'line1'       => '123 Order St',
				'line2'       => 'Suite 5',
				'city'        => 'Orderville',
				'state'       => 'CA',
				'postal_code' => '90001',
			],
		];
		$customer_billing = [
			'name'    => 'Cust Omer',
			'email'   => 'customer@example.com',
			'phone'   => '+447700900000',
			'address' => [
				'country'     => 'GB',
				'line1'       => '999 Customer Ave',
				'line2'       => 'Flat 2',
				'city'        => 'London',
				'state'       => 'LND',
				'postal_code' => 'SW1A 2AA',
			],
		];

		// A bare (unsaved) order keeps the test free of the DB and of helper-seeded defaults.
		$order = new WC_Order();
		$order->set_billing_first_name( 'Order' );
		$order->set_billing_last_name( 'Buyer' );
		$order->set_billing_phone( $order_billing['phone'] );
		$order->set_billing_country( $order_billing['address']['country'] );
		$order->set_billing_address_1( $order_billing['address']['line1'] );
		$order->set_billing_address_2( $order_billing['address']['line2'] );
		$order->set_billing_city( $order_billing['address']['city'] );
		$order->set_billing_state( $order_billing['address']['state'] );
		$order->set_billing_postcode( $order_billing['address']['postal_code'] );
		if ( $order_has_email ) {
			$order->set_billing_email( $order_billing['email'] );
		}

		$customer = null;
		if ( $with_customer ) {
			$customer = new WC_Customer();
			$customer->set_billing_first_name( 'Cust' );
			$customer->set_billing_last_name( 'Omer' );
			$customer->set_billing_email( $customer_billing['email'] );
			$customer->set_billing_phone( $customer_billing['phone'] );
			$customer->set_billing_country( $customer_billing['address']['country'] );
			$customer->set_billing_address_1( $customer_billing['address']['line1'] );
			$customer->set_billing_address_2( $customer_billing['address']['line2'] );
			$customer->set_billing_city( $customer_billing['address']['city'] );
			$customer->set_billing_state( $customer_billing['address']['state'] );
			$customer->set_billing_postcode( $customer_billing['address']['postal_code'] );
		}

		$result = $this->mock_gateway->get_deferred_flow_billing_data( $is_pay_for_order, $order, $customer );

		switch ( $expected_source ) {
			case 'order':
				$this->assertSame( $order_billing, $result );
				break;
			case 'customer':
				// Asserting the whole array proves the fallback is all-or-nothing: no order field leaks in.
				$this->assertSame( $customer_billing, $result );
				break;
			default:
				$this->assertNull( $result );
		}
	}

	/**
	 * Data provider for test_get_deferred_flow_billing_data.
	 *
	 * @return array<string, array{0: bool, 1: bool, 2: bool, 3: string}>
	 */
	public function provide_deferred_flow_billing_data_scenarios(): array {
		return [
			'pay-for-order uses the order when it has an email'                    => [ true, true, true, 'order' ],
			'pay-for-order falls back to the customer when the order has no email' => [ true, false, true, 'customer' ],
			'change/add payment method uses the customer even with an order'       => [ false, true, true, 'customer' ],
			'returns null when neither order nor customer is usable'               => [ true, false, false, 'none' ],
		];
	}

	/**
	 * Test basic checkout process_payment flow with deferred intent.
	 *
	 * @dataProvider provide_process_payment_deferred_intent_returns_valid_response
	 */
	public function test_process_payment_deferred_intent_returns_valid_response( $post_vars ) {
		$customer_id = 'cus_mock';
		$order       = WC_Helper_Order::create_order();
		$currency    = $order->get_currency();
		$order_id    = $order->get_id();

		$mock_intent = (object) wp_parse_args(
			[
				'payment_method' => 'pm_mock',
				'charges'        => (object) [
					'data' => [
						(object) [
							'id'       => $order_id,
							'captured' => 'yes',
							'status'   => 'succeeded',
						],
					],
				],
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);

		$_POST = $post_vars;

		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $mock_intent );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		$this->mock_gateway
			->expects( $this->never() )
			->method( 'update_saved_payment_method_address' );

		$response = $this->mock_gateway->process_payment( $order_id );

		$this->assertEquals( 'success', $response['result'] );
		$this->assertEquals( self::MOCK_RETURN_URL, $response['redirect'] );
	}

	/**
	 * Provider for `test_process_payment_deferred_intent_returns_valid_response`.
	 */
	public function provide_process_payment_deferred_intent_returns_valid_response() {
		return [
			'with-payment-method'     => [
				[
					'payment_method'               => 'stripe',
					'wc-stripe-payment-method'     => 'pm_mock',
					'wc-stripe-confirmation-token' => '',
				],
			],
			'with-confirmation-token' => [
				[
					'payment_method'               => 'stripe',
					'wc-stripe-payment-method'     => '',
					'wc-stripe-confirmation-token' => 'ctoken_mock',
				],
			],
		];
	}

	/**
	 * Test that `process_payment` sets `order_awaiting_payment` in the session so WC core can
	 * clear the cart even when the payment's return redirect never reaches this session.
	 *
	 * @dataProvider provide_process_payment_sets_order_awaiting_payment_in_session
	 */
	public function test_process_payment_sets_order_awaiting_payment_in_session( $order_status, $expect_session_key_set, $is_pay_for_order = false ) {
		$order = WC_Helper_Order::create_order();
		$order->set_status( $order_status );
		$order->save();
		$order_id = $order->get_id();

		WC()->session->init();
		WC()->session->set( 'order_awaiting_payment', null );

		$mock_intent = (object) wp_parse_args(
			[
				'payment_method' => 'pm_mock',
				'charges'        => (object) [
					'data' => [
						(object) [
							'id'       => $order_id,
							'captured' => 'yes',
							'status'   => 'succeeded',
						],
					],
				],
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);

		$_POST = [
			'payment_method'               => 'stripe',
			'wc-stripe-payment-method'     => 'pm_mock',
			'wc-stripe-confirmation-token' => '',
		];

		$this->mock_gateway->intent_controller
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $mock_intent );

		$this->mock_gateway
			->method( 'get_stripe_customer_id' )
			->willReturn( 'cus_mock' );

		if ( $is_pay_for_order ) {
			do_action( 'woocommerce_before_pay_action', $order );
		}

		$this->mock_gateway->process_payment( $order_id );

		$expected = $expect_session_key_set ? $order_id : null;
		$this->assertSame( $expected, WC()->session->get( 'order_awaiting_payment' ) );
	}

	/**
	 * Provider for `test_process_payment_sets_order_awaiting_payment_in_session`.
	 */
	public function provide_process_payment_sets_order_awaiting_payment_in_session() {
		return [
			'order needing payment is marked awaiting payment'      => [ OrderStatus::PENDING, true ],
			'already-paid order is not marked'                      => [ OrderStatus::PROCESSING, false ],
			'pay-for-order request does not claim the session cart' => [ OrderStatus::PENDING, false, true ],
		];
	}

	/**
	 * Test that `process_payment` persists the session right after marking the order awaiting
	 * payment, so a hanging gateway request can't lose the key at shutdown.
	 */
	public function test_process_payment_saves_session_after_marking_order_awaiting_payment() {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		$order_id = $order->get_id();

		$session_data = [];
		$mock_session = $this->createMock( WC_Session_Handler::class );
		$mock_session->method( 'set' )->willReturnCallback(
			function ( $key, $value ) use ( &$session_data ) {
				$session_data[ $key ] = $value;
			}
		);
		$mock_session->expects( $this->once() )->method( 'save_data' );

		$mock_intent = (object) wp_parse_args(
			[
				'payment_method' => 'pm_mock',
				'charges'        => (object) [
					'data' => [
						(object) [
							'id'       => $order_id,
							'captured' => 'yes',
							'status'   => 'succeeded',
						],
					],
				],
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);

		$_POST = [
			'payment_method'               => 'stripe',
			'wc-stripe-payment-method'     => 'pm_mock',
			'wc-stripe-confirmation-token' => '',
		];

		$this->mock_gateway->intent_controller
		->method( 'create_and_confirm_payment_intent' )
			->willReturn( $mock_intent );

		$this->mock_gateway
			->method( 'get_stripe_customer_id' )
			->willReturn( 'cus_mock' );

		$original_session = WC()->session;
		WC()->session     = $mock_session;
		try {
			$this->mock_gateway->process_payment( $order_id );
		} finally {
			WC()->session = $original_session;
		}

		$this->assertSame( $order_id, $session_data['order_awaiting_payment'] );
	}

	/**
	 * An empty client payment method must fail before intent creation.
	 */
	public function test_process_payment_deferred_intent_rejects_empty_payment_method_before_intent_creation() {
		$order = WC_Helper_Order::create_order();

		$_POST = [
			'payment_method'               => 'stripe',
			'wc-stripe-payment-method'     => '',
			'wc-stripe-confirmation-token' => '',
		];

		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'create_and_confirm_payment_intent' );

		$this->mock_gateway
			->expects( $this->never() )
			->method( 'stripe_request' );

		try {
			$response = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			$_POST = [];
		}

		$this->assertSame( 'failure', $response['result'] );
	}

	/**
	 * Test SCA/3DS checkout process_payment flow with deferred intent.
	 *
	 * The response also carries the return URL for the client confirm.
	 *
	 * @return void
	 */
	public function test_process_payment_deferred_intent_with_required_action_returns_valid_response() {
		$customer_id = 'cus_mock';
		$order       = WC_Helper_Order::create_order();
		$order_id    = $order->get_id();

		$mock_intent = (object) wp_parse_args(
			[
				'status'         => WC_Stripe_Intent_Status::REQUIRES_ACTION,
				'data'           => [
					(object) [
						'id'       => $order_id,
						'captured' => 'yes',
						'status'   => 'succeeded',
					],
				],
				'payment_method' => 'pm_mock',
				'charges'        => (object) [
					'total_count' => 0, // Intents requiring SCA verification respond with no charges.
					'data'        => [],
				],
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);

		$_POST = [
			'payment_method'           => 'stripe',
			'wc-stripe-payment-method' => 'pm_mock',
		];

		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $mock_intent );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		// We only use this when handling mandates.
		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( null );

		$this->mock_gateway
			->expects( $this->never() )
			->method( 'update_saved_payment_method_address' );

		$response = $this->mock_gateway->process_payment( $order_id );

		$this->assertEquals( 'success', $response['result'] );
		// Older JS only parses a four-part hash, so the return URL is sent next to it.
		$this->assertMatchesRegularExpression( "/#wc-stripe-confirm-pi:{$order_id}:{$mock_intent->client_secret}:[^:]+$/", $response['redirect'] );

		wp_parse_str( (string) wp_parse_url( $response['stripe_confirm_return_url'] ?? '', PHP_URL_QUERY ), $query );
		$this->assertSame( (string) $order_id, $query['order_id'] ?? null );
		$this->assertSame( WC_Stripe_UPE_Payment_Gateway::ID, $query['wc_payment_method'] ?? null );
		$this->assertNotEmpty( $query['_wpnonce'] ?? null );
	}

	/**
	 * An ACH order awaiting microdeposits can stay open for days, so its checkout hold is extended.
	 */
	public function test_process_payment_extends_stock_hold_for_ach_order_awaiting_microdeposits() {
		global $wpdb;

		update_option( 'woocommerce_manage_stock', 'yes' );
		update_option( 'woocommerce_hold_stock_minutes', '60' );

		$product  = WC_Helper_Product::create_simple_product(
			true,
			[
				'manage_stock'   => true,
				'stock_quantity' => 4,
			]
		);
		$order    = WC_Helper_Order::create_order( 1, $product );
		$order_id = $order->get_id();

		// The hold the checkout places before the payment is processed.
		wc_reserve_stock_for_order( $order );

		$payment_method_id = 'pm_1MqLiJLkdIwHu7ixUEgbFdYF';
		$mock_intent       = (object) wp_parse_args(
			[
				'status'               => WC_Stripe_Intent_Status::REQUIRES_ACTION,
				'payment_method'       => $payment_method_id,
				'payment_method_types' => [ WC_Stripe_Payment_Methods::ACH ],
				'charges'              => (object) [
					'total_count' => 0,
					'data'        => [],
				],
				'next_action'          => (object) [
					'type'                      => 'verify_with_microdeposits',
					'verify_with_microdeposits' => (object) [ 'microdeposit_type' => 'descriptor_code' ],
				],
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);

		$_POST = [
			'payment_method'           => 'stripe_us_bank_account',
			'wc-stripe-payment-method' => $payment_method_id,
		];

		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $mock_intent );

		$this->mock_gateway
			->method( 'get_stripe_customer_id' )
			->willReturn( 'cus_mock' );

		// Only the lookup of the bank account and its attachment to the customer are answered. Any other
		// request is left to the test suite's handling of unmocked requests.
		$payment_method_url = 'https://api.stripe.com/v1/payment_methods/' . $payment_method_id;
		$stripe_response    = static function ( $preempt, $args, $url ) use ( $payment_method_id, $payment_method_url ) {
			$request = ( $args['method'] ?? '' ) . ' ' . $url;
			if ( ! in_array( $request, [ "GET $payment_method_url", "POST $payment_method_url/attach" ], true ) ) {
				return $preempt;
			}

			return [
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'body'     => wp_json_encode(
					[
						'id'   => $payment_method_id,
						'type' => WC_Stripe_Payment_Methods::ACH,
					]
				),
			];
		};
		add_filter( 'pre_http_request', $stripe_response, 10, 3 );

		try {
			$response = $this->mock_gateway->process_payment( $order_id );
		} finally {
			remove_filter( 'pre_http_request', $stripe_response );
			$_POST = [];
		}

		// Whole minutes: when a hold is extended WooCommerce keeps the first reservation's `timestamp`, so the
		// difference can run a second or two over.
		$hold_minutes = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT TIMESTAMPDIFF( MINUTE, `timestamp`, `expires` ) FROM {$wpdb->wc_reserved_stock} WHERE `order_id` = %d",
				$order_id
			)
		);

		$this->assertSame( 'success', $response['result'] );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $order_id )->get_status() );
		$this->assertSame( 10 * 24 * 60, (int) $hold_minutes );
	}

	/**
	 * A 3DS card payment must not be routed into the wallet/voucher client flow when the intent's
	 * `payment_method_types` also lists wallet/voucher methods, as happens under Optimized Checkout
	 * Suite where the intent lists every PMC-enabled method rather than the customer's selection.
	 *
	 * @param object|null $next_action               The intent's next_action.
	 * @param string      $expected_redirect_pattern  Regex the response redirect must match.
	 * @param bool        $expects_payment_method     Whether the response must expose `payment_method` for Blocks to save.
	 *
	 * @dataProvider provide_process_payment_deferred_intent_with_ocs_intent_types_uses_card_flow
	 */
	public function test_process_payment_deferred_intent_with_ocs_intent_types_uses_card_flow( $next_action, $expected_redirect_pattern, $expects_payment_method ) {
		$customer_id = 'cus_mock';
		$order       = WC_Helper_Order::create_order();
		$order_id    = $order->get_id();

		$mock_intent = (object) wp_parse_args(
			[
				'status'               => WC_Stripe_Intent_Status::REQUIRES_ACTION,
				'data'                 => [
					(object) [
						'id'       => $order_id,
						'captured' => 'yes',
						'status'   => 'succeeded',
					],
				],
				'payment_method'       => 'pm_mock',
				// The OCS shape: every PMC-enabled method, not just the selected one.
				'payment_method_types' => [
					WC_Stripe_Payment_Methods::CARD,
					WC_Stripe_Payment_Methods::LINK,
					WC_Stripe_Payment_Methods::MULTIBANCO,
					WC_Stripe_Payment_Methods::WECHAT_PAY,
					WC_Stripe_Payment_Methods::CASHAPP_PAY,
				],
				'charges'              => (object) [
					'total_count' => 0, // Intents requiring SCA verification respond with no charges.
					'data'        => [],
				],
				'next_action'          => $next_action,
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);

		$_POST = [
			'payment_method'           => 'stripe',
			'wc-stripe-payment-method' => 'pm_mock',
		];

		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $mock_intent );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		// We only use this when handling mandates.
		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( null );

		$response = $this->mock_gateway->process_payment( $order_id );

		$this->assertEquals( 'success', $response['result'] );
		$this->assertMatchesRegularExpression( $expected_redirect_pattern, $response['redirect'] );
		if ( $expects_payment_method ) {
			$this->assertSame( 'pm_mock', $response['payment_method'] ?? null );
		} else {
			$this->assertArrayNotHasKey( 'payment_method', $response );
		}
	}

	/**
	 * Provider for `test_process_payment_deferred_intent_with_ocs_intent_types_uses_card_flow`.
	 *
	 * @return array
	 */
	public function provide_process_payment_deferred_intent_with_ocs_intent_types_uses_card_flow() {
		return [
			'sdk-handled 3DS challenge' => [
				'next_action'               => (object) [ 'type' => 'use_stripe_sdk' ],
				'expected_redirect_pattern' => '/^#wc-stripe-confirm-pi:/',
				'expects_payment_method'    => true,
			],
			'hosted 3DS redirect'       => [
				'next_action'               => (object) [
					'type'            => 'redirect_to_url',
					'redirect_to_url' => (object) [ 'url' => 'https://hooks.stripe.com/redirect/authenticate/src_mock' ],
				],
				'expected_redirect_pattern' => '#^https://hooks\.stripe\.com/redirect/authenticate/src_mock$#',
				'expects_payment_method'    => false,
			],
		];
	}

	/**
	 * Test Wallet checkout process_payment flow with deferred intent.
	 *
	 * @param string $payment_method Payment method to test.
	 * @param bool $free_order Whether the order is free.
	 * @param bool $saved_token Whether the payment method is saved.
	 * @dataProvider provide_process_payment_deferred_intent_with_required_action_for_wallet_returns_valid_response
	 * @throws WC_Data_Exception When setting order payment method fails.
	 */
	public function test_process_payment_deferred_intent_with_required_action_for_wallet_returns_valid_response( $payment_method, $free_order = false, $saved_token = false ) {
		// The real lock, so the test can check it is released.
		WC_Stripe_Order_Helper::set_instance( null );

		$customer_id = 'cus_mock';
		$order       = WC_Helper_Order::create_order( 1, null, [ 'total' => $free_order ? 0 : 50 ] );
		$order_id    = $order->get_id();

		// Set payment gateway.
		$payment_gateways = WC()->payment_gateways->payment_gateways();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Method_Wechat_Pay::STRIPE_ID );
		$order->save();

		$mock_intent = (object) wp_parse_args(
			[
				'status'               => WC_Stripe_Intent_Status::REQUIRES_ACTION,
				'object'               => 'payment_intent',
				'data'                 => [
					(object) [
						'id'       => $order_id,
						'captured' => 'yes',
						'status'   => 'succeeded',
					],
				],
				'payment_method'       => 'pm_mock',
				// The OCS shape: other PMC-enabled methods listed alongside the selected wallet
				// must not route the payment away from the wallet flow.
				'payment_method_types' => [
					$payment_method,
					WC_Stripe_Payment_Methods::CARD,
					WC_Stripe_Payment_Methods::LINK,
				],
				'charges'              => (object) [
					'total_count' => 0, // Intents requiring SCA verification respond with no charges.
					'data'        => [],
				],
			],
			self::MOCK_WECHAT_PAY_PAYMENT_INTENT_TEMPLATE
		);

		$_POST = [
			'payment_method'           => 'stripe_' . $payment_method,
			'wc-stripe-payment-method' => 'pm_mock',
		];

		if ( $saved_token ) {
			$token = WC_Helper_Token::create_token( 'pm_mock' );
			$token->set_gateway_id( 'stripe_' . $payment_method );
			$token->save();

			$_POST[ 'wc-stripe_' . $payment_method . '-payment-token' ] = (string) $token->get_id();
		}

		$this->mock_gateway->intent_controller
			->expects( $free_order ? $this->never() : $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $mock_intent );

		$create_and_confirm_setup_intent_num_calls = $free_order && ! ( $saved_token && WC_Stripe_Payment_Methods::CASHAPP_PAY === $payment_method ) ? 1 : 0;
		$this->mock_gateway->intent_controller
			->expects( $this->exactly( $create_and_confirm_setup_intent_num_calls ) )
			->method( 'create_and_confirm_setup_intent' )
			->willReturn( $mock_intent );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		// We only use this when handling mandates.
		$this->mock_gateway
			->expects( $saved_token ? $this->never() : $this->once() )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( null );

		$this->mock_gateway
			->expects( $saved_token ? $this->once() : $this->never() )
			->method( 'update_saved_payment_method_address' );

		$response   = $this->mock_gateway->process_payment( $order_id );
		$return_url = self::MOCK_RETURN_URL;

		if ( $saved_token ) {
			$expected_redirect_url = '/' . self::MOCK_RETURN_URL . '/';
		} else {
			$expected_redirect_url = "/#wc-stripe-wallet-{$order_id}:{$payment_method}:{$mock_intent->object}:{$mock_intent->client_secret}:{$return_url}/";
		}

		$this->assertEquals( 'success', $response['result'] );
		$this->assertMatchesRegularExpression( $expected_redirect_url, $response['redirect'] );

		// Every way out, including the saved Cash App Pay free order, must release the payment lock.
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$this->assertFalse( $order_helper->lock_order_payment( $order ) );
		$order_helper->unlock_order_payment( $order );
	}

	/**
	 * Provider for `test_process_payment_deferred_intent_with_required_action_for_wallet_returns_valid_response`.
	 *
	 * @return array
	 */
	public function provide_process_payment_deferred_intent_with_required_action_for_wallet_returns_valid_response() {
		return [
			'wechat pay / default amount'  => [
				'payment method' => WC_Stripe_Payment_Methods::WECHAT_PAY,
			],
			'cashapp / default amount'     => [
				'payment method' => WC_Stripe_Payment_Methods::CASHAPP_PAY,
			],
			'cashapp / free'               => [
				'payment method' => WC_Stripe_Payment_Methods::CASHAPP_PAY,
				'free order'     => true,
			],
			'cashapp / free / saved token' => [
				'payment method' => WC_Stripe_Payment_Methods::CASHAPP_PAY,
				'free order'     => true,
				'saved token'    => true,
			],
		];
	}

	/**
	 * Exception handling of the process_payment flow with deferred intent.
	 *
	 * @dataProvider provide_process_payment_deferred_intent_handles_exception
	 */
	public function test_process_payment_deferred_intent_handles_exception( $post_vars ) {
		$payment_intent_id = 'pi_mock';
		$customer_id       = 'cus_mock';
		$order             = WC_Helper_Order::create_order();
		$currency          = $order->get_currency();
		$order_id          = $order->get_id();

		$mock_intent = (object) [
			'charges' => (object) [
				'data' => [
					(object) [
						'id'       => $order_id,
						'captured' => 'yes',
						'status'   => 'succeeded',
					],
				],
			],
		];

		$_POST = $post_vars;

		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willThrowException( new WC_Stripe_Exception( "It's a trap!" ) );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		$this->mock_gateway
			->expects( $this->never() )
			->method( 'update_saved_payment_method_address' );

		$response = $this->mock_gateway->process_payment( $order_id );

		$this->assertEquals( 'failure', $response['result'] );

		$processed_order = wc_get_order( $order_id );
		$this->assertEquals( OrderStatus::FAILED, $processed_order->get_status() );
	}

	/**
	 * Provider for `test_process_payment_deferred_intent_handles_exception`.
	 */
	public function provide_process_payment_deferred_intent_handles_exception() {
		return [
			'with-payment-method'     => [
				[
					'payment_method'               => 'stripe',
					'wc-stripe-payment-method'     => 'pm_mock',
					'wc-stripe-confirmation-token' => '',
				],
			],
			'with-confirmation-token' => [
				[
					'payment_method'               => 'stripe',
					'wc-stripe-payment-method'     => '',
					'wc-stripe-confirmation-token' => 'ctoken_mock',
				],
			],
		];
	}

	/**
	 * @dataProvider provide_process_payment_deferred_intent_bails_with_empty_payment_type
	 */
	public function test_process_payment_deferred_intent_bails_with_empty_payment_type( $post_vars ) {
		$payment_intent_id = 'pi_mock';
		$customer_id       = 'cus_mock';
		$order             = WC_Helper_Order::create_order();
		$currency          = $order->get_currency();
		$order_id          = $order->get_id();

		$mock_intent = (object) [
			'charges' => (object) [
				'data' => [
					(object) [
						'id'       => $order_id,
						'captured' => 'yes',
						'status'   => 'succeeded',
					],
				],
			],
		];

		$_POST = $post_vars;

		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'create_and_confirm_payment_intent' );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		$this->mock_gateway
			->expects( $this->never() )
			->method( 'update_saved_payment_method_address' );

		$response = $this->mock_gateway->process_payment( $order_id );

		$this->assertEquals( 'failure', $response['result'] );

		$processed_order = wc_get_order( $order_id );
		$this->assertEquals( OrderStatus::FAILED, $processed_order->get_status() );
	}

	/**
	 * Provider for `test_process_payment_deferred_intent_bails_with_empty_payment_type`.
	 */
	public function provide_process_payment_deferred_intent_bails_with_empty_payment_type() {
		return [
			'with-payment-method'     => [
				[
					'payment_method'               => '',
					'wc-stripe-payment-method'     => 'pm_mock',
					'wc-stripe-confirmation-token' => '',
				],
			],
			'with-confirmation-token' => [
				[
					'payment_method'               => '',
					'wc-stripe-payment-method'     => '',
					'wc-stripe-confirmation-token' => 'ctoken_mock',
				],
			],
		];
	}

	/**
	 * @dataProvider provide_process_payment_deferred_intent_bails_with_invalid_payment_type
	 */
	public function test_process_payment_deferred_intent_bails_with_invalid_payment_type( $post_vars ) {
		$payment_intent_id = 'pi_mock';
		$customer_id       = 'cus_mock';
		$order             = WC_Helper_Order::create_order();
		$currency          = $order->get_currency();
		$order_id          = $order->get_id();

		$mock_intent = (object) [
			'charges' => (object) [
				'data' => [
					(object) [
						'id'       => $order_id,
						'captured' => 'yes',
						'status'   => 'succeeded',
					],
				],
			],
		];

		$_POST = $post_vars;

		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'create_and_confirm_payment_intent' );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		$this->mock_gateway
			->expects( $this->never() )
			->method( 'update_saved_payment_method_address' );

		$response = $this->mock_gateway->process_payment( $order_id );

		$this->assertEquals( 'failure', $response['result'] );

		$processed_order = wc_get_order( $order_id );
		$this->assertEquals( OrderStatus::FAILED, $processed_order->get_status() );
	}

	/**
	 * Provider for `test_process_payment_deferred_intent_bails_with_invalid_payment_type`.
	 */
	public function provide_process_payment_deferred_intent_bails_with_invalid_payment_type() {
		return [
			'with-payment-method'     => [
				[
					'payment_method'               => 'some_invalid_type',
					'wc-stripe-payment-method'     => 'pm_mock',
					'wc-stripe-confirmation-token' => '',
				],
			],
			'with-confirmation-token' => [
				[
					'payment_method'               => 'some_invalid_type',
					'wc-stripe-payment-method'     => '',
					'wc-stripe-confirmation-token' => 'ctoken_mock',
				],
			],
		];
	}

	/**
	 * Test basic redirect payment processed correctly.
	 */
	public function test_process_redirect_payment_returns_valid_response() {
		$payment_intent_id = 'pi_mock';
		$payment_method_id = 'pm_mock';
		$customer_id       = 'cus_mock';
		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();

		list( $amount, $description, $metadata, $currency ) = $this->get_order_details( $order );
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$payment_method_mock                     = self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;
		$payment_method_mock['id']               = $payment_method_id;
		$payment_method_mock['customer']         = $customer_id;
		$payment_method_mock['card']['exp_year'] = intval( gmdate( 'Y' ) ) + 1;

		$payment_intent_mock                       = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$payment_intent_mock['id']                 = $payment_intent_id;
		$payment_intent_mock['amount']             = $amount;
		$payment_intent_mock['currency']           = $currency;
		$payment_intent_mock['last_payment_error'] = [];
		$payment_intent_mock['payment_method']     = $payment_method_mock;
		$payment_intent_mock['latest_charge']      = 'ch_mock';

		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( "payment_intents/$payment_intent_id?expand[]=payment_method" )
			->will(
				$this->returnValue(
					$this->array_to_object( $payment_intent_mock )
				)
			);

		$charge = [
			'id'                     => 'ch_mock',
			'captured'               => true,
			'status'                 => 'succeeded',
			'payment_method_details' => $payment_method_mock,
		];
		$this->mock_gateway
			->expects( $this->exactly( 3 ) )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( $this->array_to_object( $charge ) );

		$this->mock_gateway->process_upe_redirect_payment( $order_id, $payment_intent_id, false );

		$final_order  = wc_get_order( $order_id );
		$note         = wc_get_order_notes(
			[
				'order_id' => $order_id,
				'limit'    => 2,
			]
		)[1];
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$this->assertEquals( OrderStatus::PROCESSING, $final_order->get_status() );
		$this->assertEquals( 'Credit / Debit Card', $final_order->get_payment_method_title() );
		$this->assertEquals( $payment_intent_id, $order_helper->get_stripe_intent_id( $final_order ) );
		$this->assertTrue( (bool) $order_helper->get_stripe_upe_redirect_processed( $final_order ) );
		$this->assertMatchesRegularExpression( '/Charge ID: ch_mock/', $note->content );
	}

	/**
	 * Test redirect payment processed only runs once.
	 */
	public function test_process_redirect_payment_only_runs_once() {
		$payment_intent_id = 'pi_mock';
		$payment_method_id = 'pm_mock';
		$customer_id       = 'cus_mock';
		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();

		list( $amount, $description, $metadata, $currency ) = $this->get_order_details( $order );
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$payment_method_mock                     = self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;
		$payment_method_mock['id']               = $payment_method_id;
		$payment_method_mock['customer']         = $customer_id;
		$payment_method_mock['card']['exp_year'] = intval( gmdate( 'Y' ) ) + 1;

		$payment_intent_mock                       = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$payment_intent_mock['id']                 = $payment_intent_id;
		$payment_intent_mock['amount']             = $amount;
		$payment_intent_mock['currency']           = $currency;
		$payment_intent_mock['last_payment_error'] = [];
		$payment_intent_mock['payment_method']     = $payment_method_mock;
		$payment_intent_mock['latest_charge']      = 'ch_mock';

		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( "payment_intents/$payment_intent_id?expand[]=payment_method" )
			->will(
				$this->returnValue(
					$this->array_to_object( $payment_intent_mock )
				)
			);

		$charge = [
			'id'                     => 'ch_mock',
			'captured'               => true,
			'status'                 => 'succeeded',
			'payment_method_details' => $payment_method_mock,
		];
		$this->mock_gateway
			->expects( $this->exactly( 3 ) )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( $this->array_to_object( $charge ) );

		$this->mock_gateway->process_upe_redirect_payment( $order_id, $payment_intent_id, false );

		$success_order = wc_get_order( $order_id );
		$note          = wc_get_order_notes(
			[
				'order_id' => $order_id,
				'limit'    => 2,
			]
		)[1];
		$order_helper  = WC_Stripe_Order_Helper::get_instance();

		// assert successful order processing
		$this->assertEquals( OrderStatus::PROCESSING, $success_order->get_status() );
		$this->assertEquals( 'Credit / Debit Card', $success_order->get_payment_method_title() );
		$this->assertEquals( $payment_intent_id, $order_helper->get_stripe_intent_id( $success_order ) );
		$this->assertTrue( (bool) $order_helper->get_stripe_upe_redirect_processed( $success_order ) );
		$this->assertMatchesRegularExpression( '/Charge ID: ch_mock/', $note->content );

		// simulate an order getting marked as failed as if from a webhook
		$order->set_status( OrderStatus::FAILED );
		$order->save();

		// attempt to reprocess the order and confirm status is unchanged
		$this->mock_gateway->process_upe_redirect_payment( $order_id, $payment_intent_id, false );

		$final_order = wc_get_order( $order_id );

		$this->assertEquals( OrderStatus::FAILED, $final_order->get_status() );
	}

	/**
	 * Test locking for process redirect payment.
	 */
	public function test_process_redirect_payment_locks_order() {
		$payment_intent_id = 'pi_mock';
		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();

		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$order_helper = $this->createPartialMock(
			WC_Stripe_Order_Helper::class,
			[ 'lock_order_payment', 'unlock_order_payment' ]
		);

		$order_helper->expects( $this->once() )
			->method( 'lock_order_payment' )
			->will(
				$this->returnValue( true )
			);

		$order_helper->expects( $this->once() )
			->method( 'unlock_order_payment' );

		WC_Stripe_Order_Helper::set_instance( $order_helper );

		// Expect the process to bail early.
		$this->mock_gateway->expects( $this->never() )
			->method( 'stripe_request' )
			->with( "payment_intents/$payment_intent_id?expand[]=payment_method" );

		$this->mock_gateway->process_upe_redirect_payment( $order_id, $payment_intent_id, false );
	}

	/**
	 * verify_intent holds an order for review when its total rose above the authorized intent amount.
	 */
	public function test_verify_intent_after_checkout_rejects_intent_amount_below_order_total() {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PENDING );
		$order->save();
		$order_id = $order->get_id();

		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, 'pi_mock' );
		$order->save();

		$intent             = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$intent['id']       = 'pi_mock';
		$intent['currency'] = strtolower( $order->get_currency() );
		// Intent authorized for less than the current order total, i.e. the drift.
		$intent['amount'] = WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() ) - 500;

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods( [ 'get_intent_from_order', 'handle_intent_verification_success', 'get_return_url' ] )
			->getMock();
		$gateway->method( 'get_intent_from_order' )->willReturn( $this->array_to_object( $intent ) );
		$gateway->method( 'get_return_url' )->willReturn( self::MOCK_RETURN_URL );
		// The order must never reach settlement.
		$gateway->expects( $this->never() )->method( 'handle_intent_verification_success' );

		$exception = null;
		try {
			$gateway->verify_intent_after_checkout( $order );
		} catch ( WC_Stripe_Exception $e ) {
			$exception = $e;
		}

		$this->assertInstanceOf( WC_Stripe_Exception::class, $exception );
		$this->assertEquals( 'intent_order_mismatch', $exception->getMessage() );

		// The order is held for review with an explaining note, not left pending or settled.
		$held_order = wc_get_order( $order_id );
		$this->assertEquals( OrderStatus::ON_HOLD, $held_order->get_status() );
		$notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order_id ] ), 'content' );
		$this->assertNotEmpty( preg_grep( '/placed on hold for manual review/i', $notes ) );
	}

	/**
	 * A confirmation whose intent amount matches the order total still settles.
	 */
	public function test_verify_intent_after_checkout_settles_when_intent_amount_matches_order_total() {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, 'pi_mock' );
		$order->save();

		$intent             = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$intent['id']       = 'pi_mock';
		$intent['currency'] = strtolower( $order->get_currency() );
		$intent['amount']   = WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() );

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods( [ 'get_intent_from_order', 'handle_intent_verification_success', 'get_return_url' ] )
			->getMock();
		$gateway->method( 'get_intent_from_order' )->willReturn( $this->array_to_object( $intent ) );
		$gateway->method( 'get_return_url' )->willReturn( self::MOCK_RETURN_URL );
		$gateway->expects( $this->once() )->method( 'handle_intent_verification_success' );

		$gateway->verify_intent_after_checkout( $order );
	}

	/**
	 * Test checkout flow with setup intents.
	 */
	public function test_checkout_without_payment_uses_setup_intents() {
		$setup_intent_id   = 'seti_mock';
		$payment_method_id = 'pm_mock';
		$customer_id       = 'cus_mock';
		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();

		$order->set_total( 0 );
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$payment_method_mock                     = self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;
		$payment_method_mock['id']               = $payment_method_id;
		$payment_method_mock['customer']         = $customer_id;
		$payment_method_mock['card']['exp_year'] = intval( gmdate( 'Y' ) ) + 1;

		$setup_intent_mock                   = self::MOCK_CARD_SETUP_INTENT_TEMPLATE;
		$setup_intent_mock['id']             = $setup_intent_id;
		$setup_intent_mock['payment_method'] = $payment_method_mock;
		$setup_intent_mock['latest_charge']  = [];

		$this->mock_gateway->expects( $this->any() )
			->method( 'get_stripe_customer_from_order' )
			->with( wc_get_order( $order_id ) )
			->will(
				$this->returnValue( $this->mock_stripe_customer )
			);
		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( "setup_intents/$setup_intent_id?expand[]=payment_method&expand[]=latest_attempt" )
			->will(
				$this->returnValue(
					$this->array_to_object( $setup_intent_mock )
				)
			);

		$this->mock_gateway->process_upe_redirect_payment( $order_id, $setup_intent_id, true );

		$final_order  = wc_get_order( $order_id );
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$this->assertEquals( OrderStatus::PROCESSING, $final_order->get_status() );
		$this->assertEquals( $customer_id, $order_helper->get_stripe_customer_id( $final_order ) );
		$this->assertEquals( $payment_method_id, $order_helper->get_stripe_source_id( $final_order ) );
		$this->assertEquals( 'Credit / Debit Card', $final_order->get_payment_method_title() );
	}

	/**
	 * Test checkout flow while saving payment method.
	 */
	public function test_checkout_saves_payment_method_to_order() {
		$payment_intent_id = 'pi_mock';
		$payment_method_id = 'pm_mock';
		$customer_id       = 'cus_mock';
		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();

		list( $amount, $description, $metadata, $currency ) = $this->get_order_details( $order );
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$payment_method_mock                     = self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;
		$payment_method_mock['id']               = $payment_method_id;
		$payment_method_mock['customer']         = $customer_id;
		$payment_method_mock['card']['exp_year'] = intval( gmdate( 'Y' ) ) + 1;

		$payment_intent_mock                       = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$payment_intent_mock['id']                 = $payment_intent_id;
		$payment_intent_mock['amount']             = $amount;
		$payment_intent_mock['currency']           = $currency;
		$payment_intent_mock['last_payment_error'] = [];
		$payment_intent_mock['payment_method']     = $payment_method_mock;
		$payment_intent_mock['latest_charge']      = 'ch_mock';

		$this->mock_gateway->expects( $this->any() )
			->method( 'get_stripe_customer_from_order' )
			->with( wc_get_order( $order_id ) )
			->will(
				$this->returnValue( $this->mock_stripe_customer )
			);
		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( "payment_intents/$payment_intent_id?expand[]=payment_method" )
			->will(
				$this->returnValue(
					$this->array_to_object( $payment_intent_mock )
				)
			);

		$charge = [
			'id'                     => 'ch_mock',
			'captured'               => true,
			'status'                 => 'succeeded',
			'payment_method_details' => $payment_method_mock,
		];
		$this->mock_gateway
			->expects( $this->exactly( 3 ) )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( $this->array_to_object( $charge ) );

		$this->mock_gateway->process_upe_redirect_payment( $order_id, $payment_intent_id, true );

		$final_order  = wc_get_order( $order_id );
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$this->assertEquals( OrderStatus::PROCESSING, $final_order->get_status() );
		$this->assertEquals( $payment_intent_id, $order_helper->get_stripe_intent_id( $final_order ) );
		$this->assertEquals( $customer_id, $order_helper->get_stripe_customer_id( $final_order ) );
		$this->assertEquals( $payment_method_id, $order_helper->get_stripe_source_id( $final_order ) );
	}

	/**
	 * Test checkout flow while saving payment method with SEPA generated payment method.
	 */
	public function test_checkout_saves_sepa_generated_payment_method_to_order() {
		$payment_intent_id           = 'pi_mock';
		$payment_method_id           = 'pm_mock';
		$generated_payment_method_id = 'pm_gen_mock';
		$customer_id                 = 'cus_mock';
		$order                       = WC_Helper_Order::create_order();
		$order_id                    = $order->get_id();

		list( $amount, $description, $metadata, $currency ) = $this->get_order_details( $order );
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$payment_method_mock             = self::MOCK_SEPA_PAYMENT_METHOD_TEMPLATE;
		$payment_method_mock['id']       = $payment_method_id;
		$payment_method_mock['customer'] = $customer_id;

		$generated_payment_method_mock       = $payment_method_mock;
		$generated_payment_method_mock['id'] = $generated_payment_method_id;

		$payment_intent_mock                       = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$payment_intent_mock['id']                 = $payment_intent_id;
		$payment_intent_mock['amount']             = $amount;
		$payment_intent_mock['currency']           = $currency;
		$payment_intent_mock['last_payment_error'] = [];
		$payment_intent_mock['payment_method']     = $payment_method_mock;
		$payment_intent_mock['latest_charge']      = 'ch_mock';

		$this->mock_gateway->expects( $this->any() )
			->method( 'get_stripe_customer_from_order' )
			->with( wc_get_order( $order_id ) )
			->will(
				$this->returnValue( $this->mock_stripe_customer )
			);
		$this->mock_gateway->expects( $this->exactly( 2 ) )
			->method( 'stripe_request' )
			->willReturnOnConsecutiveCalls(
				$this->array_to_object( $payment_intent_mock ),
				$this->array_to_object( $generated_payment_method_mock )
			);

		$charge = [
			'id'                     => 'ch_mock',
			'captured'               => true,
			'status'                 => 'succeeded',
			'payment_method_details' => [
				'type'                                => WC_Stripe_Payment_Methods::BANCONTACT,
				WC_Stripe_Payment_Methods::BANCONTACT => [
					'generated_sepa_debit' => $generated_payment_method_id,
				],
			],
		];
		$this->mock_gateway
			->expects( $this->exactly( 3 ) )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( $this->array_to_object( $charge ) );

		$this->mock_gateway->process_upe_redirect_payment( $order_id, $payment_intent_id, true );

		$final_order  = wc_get_order( $order_id );
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$this->assertEquals( OrderStatus::PROCESSING, $final_order->get_status() );
		$this->assertEquals( $payment_intent_id, $order_helper->get_stripe_intent_id( $final_order ) );
		$this->assertEquals( $customer_id, $order_helper->get_stripe_customer_id( $final_order ) );
		$this->assertEquals( $generated_payment_method_id, $order_helper->get_stripe_source_id( $final_order ) );
	}

	/**
	 * handle_saving_payment_method() must enforce the per-method toggle when the resolved type is non-reusable.
	 *
	 * @dataProvider provider_handle_saving_payment_method_respects_per_method_toggle
	 */
	public function test_handle_saving_payment_method_respects_per_method_toggle( string $sepa_tokens_for_ideal, bool $expected_save ) {
		$stripe_settings                          = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['sepa_tokens_for_ideal'] = $sepa_tokens_for_ideal;
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		// Under OCS the save path resolves a *fresh* method instance from the Stripe-returned
		// type (so it reflects the current per-method toggle); that behavior lives on the OCS
		// gateway. The base gateway reuses its constructor-time instances, so exercise OCS here.
		$gateway = $this->getMockBuilder( WC_Stripe_OCS_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods( [ 'get_stripe_customer_id' ] )
			->getMock();

		$user_id = $this->factory()->user->create();
		$order   = WC_Helper_Order::create_order( $user_id );
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$payment_method_object = (object) [
			'id'         => 'pm_ideal_mock',
			'object'     => 'payment_method',
			'type'       => WC_Stripe_Payment_Methods::IDEAL,
			'customer'   => 'cus_mock',
			'sepa_debit' => (object) [
				'last4'       => '1234',
				'fingerprint' => 'fp_mock',
			],
		];

		$gateway->expects( $this->any() )
			->method( 'get_stripe_customer_id' )
			->willReturn( 'cus_mock' );

		$action_calls = 0;
		$listener     = function () use ( &$action_calls ) {
			++$action_calls;
		};
		add_action( 'woocommerce_stripe_add_payment_method', $listener );

		try {
			$gateway->handle_saving_payment_method( $order, $payment_method_object, WC_Stripe_Payment_Methods::IDEAL );
		} finally {
			remove_action( 'woocommerce_stripe_add_payment_method', $listener );
		}

		$this->assertSame( $expected_save ? 1 : 0, $action_calls );
	}

	/**
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function provider_handle_saving_payment_method_respects_per_method_toggle(): array {
		return [
			'iDEAL save toggle disabled — no token persisted' => [ 'no', false ],
			'iDEAL save toggle enabled — token persisted'     => [ 'yes', true ],
		];
	}

	/**
	 * Reusing a saved card never refreshes its wallet_type (create-time state),
	 * so a manually-saved card can't flip to a wallet brand.
	 *
	 * @dataProvider provider_handle_saving_payment_method_preserves_wallet_type
	 *
	 * @param string $initial_wallet_type wallet_type already stored on the saved token.
	 * @param string $new_wallet_type      wallet_type on the incoming payment method ('' for a plain card).
	 * @param string $expected_wallet_type wallet_type expected on the token after reuse (always the initial value).
	 */
	public function test_handle_saving_payment_method_preserves_wallet_type_on_reused_token( $initial_wallet_type, $new_wallet_type, $expected_wallet_type ) {
		$this->mock_gateway->oc_enabled = true;

		$user_id = $this->factory()->user->create();
		$order   = WC_Helper_Order::create_order( $user_id );
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		// An existing saved token for the same card, branded with the initial wallet type.
		$existing = new WC_Stripe_Payment_Token_CC();
		$existing->set_gateway_id( WC_Stripe_UPE_Payment_Gateway::ID );
		$existing->set_token( 'pm_existing' );
		$existing->set_card_type( 'visa' );
		$existing->set_last4( '4242' );
		$existing->set_expiry_month( '12' );
		$existing->set_expiry_year( '2030' );
		$existing->set_fingerprint( 'fp_match' );
		$existing->set_wallet_type( $initial_wallet_type );
		$existing->set_user_id( $user_id );
		$existing->save();

		$this->mock_gateway->expects( $this->any() )
			->method( 'get_stripe_customer_id' )
			->willReturn( 'cus_mock' );

		$card = [
			'exp_month'   => 12,
			'exp_year'    => 2030,
			'brand'       => 'visa',
			'last4'       => '4242',
			'fingerprint' => 'fp_match',
		];
		// A plain card carries no wallet object; a wallet payment nests its type under card.wallet.
		if ( '' !== $new_wallet_type ) {
			$card['wallet'] = (object) [ 'type' => $new_wallet_type ];
		}

		// The same card (matching fingerprint) tokenized again through the new method.
		$payment_method_object = (object) [
			'id'       => 'pm_reused',
			'object'   => 'payment_method',
			'type'     => WC_Stripe_Payment_Methods::CARD,
			'customer' => 'cus_mock',
			'card'     => (object) $card,
		];

		$this->mock_gateway->handle_saving_payment_method( $order, $payment_method_object, WC_Stripe_Payment_Methods::CARD );

		$refreshed = WC_Payment_Tokens::get( $existing->get_id() );
		$this->assertInstanceOf( WC_Stripe_Payment_Token_CC::class, $refreshed );
		// The reused token keeps its create-time wallet branding; only the Stripe id refreshes.
		$this->assertSame( $expected_wallet_type, $refreshed->get_wallet_type() );
		$this->assertSame( 'pm_reused', $refreshed->get_token() );
	}

	/**
	 * Provider: expected wallet_type always equals the initial — the incoming method's is ignored.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string}>
	 */
	public function provider_handle_saving_payment_method_preserves_wallet_type(): array {
		return [
			'plain card reused via apple pay stays plain'        => [ '', 'apple_pay', '' ],
			'plain card reused via google pay stays plain'       => [ '', 'google_pay', '' ],
			'plain card reused directly stays plain'             => [ '', '', '' ],
			'apple pay card reused directly stays apple'         => [ 'apple_pay', '', 'apple_pay' ],
			'apple pay card reused via google pay stays apple'   => [ 'apple_pay', 'google_pay', 'apple_pay' ],
			'apple pay card reused via apple pay stays apple'    => [ 'apple_pay', 'apple_pay', 'apple_pay' ],
			'google pay card reused via apple pay stays google'  => [ 'google_pay', 'apple_pay', 'google_pay' ],
			'google pay card reused directly stays google'       => [ 'google_pay', '', 'google_pay' ],
			'google pay card reused via google pay stays google' => [ 'google_pay', 'google_pay', 'google_pay' ],
		];
	}

	/**
	 * Test checkout flow while saving payment method with SEPA generated payment method AND setup intents.
	 */
	public function test_setup_intent_checkout_saves_sepa_generated_payment_method_to_order() {
		$setup_intent_id             = 'seti_mock';
		$payment_method_id           = 'pm_mock';
		$generated_payment_method_id = 'pm_gen_mock';
		$customer_id                 = 'cus_mock';
		$order                       = WC_Helper_Order::create_order();
		$order_id                    = $order->get_id();

		list( $amount, $description, $metadata ) = $this->get_order_details( $order );

		$order->set_total( 0 );
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$payment_method_mock             = self::MOCK_SEPA_PAYMENT_METHOD_TEMPLATE;
		$payment_method_mock['id']       = $payment_method_id;
		$payment_method_mock['customer'] = $customer_id;

		$generated_payment_method_mock       = $payment_method_mock;
		$generated_payment_method_mock['id'] = $generated_payment_method_id;

		$setup_intent_mock                   = self::MOCK_CARD_SETUP_INTENT_TEMPLATE;
		$setup_intent_mock['id']             = $setup_intent_id;
		$setup_intent_mock['payment_method'] = $payment_method_mock;
		$setup_intent_mock['latest_charge']  = [];
		$setup_intent_mock['latest_attempt'] = [
			'payment_method_details' => [
				'type'                                => WC_Stripe_Payment_Methods::BANCONTACT,
				WC_Stripe_Payment_Methods::BANCONTACT => [
					'generated_sepa_debit' => $generated_payment_method_id,
				],
			],
		];

		$this->mock_gateway->expects( $this->any() )
			->method( 'get_stripe_customer_from_order' )
			->with( wc_get_order( $order_id ) )
			->will(
				$this->returnValue( $this->mock_stripe_customer )
			);
		$this->mock_gateway->expects( $this->exactly( 2 ) )
			->method( 'stripe_request' )
			->willReturnOnConsecutiveCalls(
				$this->array_to_object( $setup_intent_mock ),
				$this->array_to_object( $generated_payment_method_mock )
			);

		$this->mock_gateway->process_upe_redirect_payment( $order_id, $setup_intent_id, true );

		$final_order  = wc_get_order( $order_id );
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$this->assertEquals( OrderStatus::PROCESSING, $final_order->get_status() );
		$this->assertEquals( $customer_id, $order_helper->get_stripe_customer_id( $final_order ) );
		$this->assertEquals( $generated_payment_method_id, $order_helper->get_stripe_source_id( $final_order ) );
	}

	/**
	 * Test errors on intent throw exceptions.
	 */
	public function test_intent_error_throws_exception() {
		$payment_intent_id = 'pi_mock';
		$setup_intent_id   = 'seti_mock';
		$payment_method_id = 'pm_mock';
		$customer_id       = 'cus_mock';
		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();

		list( $amount, $description, $metadata ) = $this->get_order_details( $order );

		$payment_intent_mock                       = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$payment_intent_mock['id']                 = $payment_intent_id;
		$payment_intent_mock['amount']             = $amount;
		$payment_intent_mock['last_payment_error'] = [ 'message' => 'Uh-oh, something went wrong...' ];

		$setup_intent_mock                     = self::MOCK_CARD_SETUP_INTENT_TEMPLATE;
		$setup_intent_mock['id']               = $setup_intent_id;
		$setup_intent_mock['last_setup_error'] = [ 'message' => 'Uh-oh, something went wrong...' ];

		$this->mock_gateway->expects( $this->exactly( 2 ) )
			->method( 'stripe_request' )
			->willReturnOnConsecutiveCalls(
				$this->array_to_object( $payment_intent_mock ),
				$this->array_to_object( $setup_intent_mock )
			);

		$exception = null;
		try {
			$this->mock_gateway->process_order_for_confirmed_intent( $order, $payment_intent_id, false );
		} catch ( WC_Stripe_Exception $e ) {
			// Test exception thrown.
			$exception = $e;
		}
		$this->assertMatchesRegularExpression( '/not able to process this payment./', $exception->getMessage() );

		$exception = null;
		$order->set_total( 0 );
		$order->save();
		try {
			$this->mock_gateway->process_order_for_confirmed_intent( $order, $setup_intent_id, false );
		} catch ( WC_Stripe_Exception $e ) {
			// Test exception thrown.
			$exception = $e;
		}
		$this->assertMatchesRegularExpression( '/not able to process this payment./', $exception->getMessage() );
	}

	/**
	 * Setup intent customers, and whether a user linked to `cus_mock` may save the intent's payment method.
	 *
	 * @return array
	 */
	public function provide_setup_intent_customers(): array {
		return [
			'own customer'     => [ 'cus_mock', 'cus_mock', true ],
			'another customer' => [ 'cus_mock', 'cus_other', false ],
			'no customer'      => [ 'cus_mock', null, false ],
			'user not linked'  => [ '', 'cus_other', false ],
		];
	}

	/**
	 * Builds the Stripe responses for saving a card from a setup intent.
	 *
	 * @param string|null $intent_customer_id Customer the setup intent was created for.
	 * @param bool        $should_save        Whether the card is expected to be saved.
	 */
	private function mock_setup_intent_requests( $intent_customer_id, bool $should_save ) {
		$payment_method_mock                     = self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;
		$payment_method_mock['id']               = 'pm_mock';
		$payment_method_mock['card']['exp_year'] = '2099';
		$payment_method_mock['billing_details']  = [ 'email' => 'new@example.com' ];

		$setup_intent_mock                   = self::MOCK_CARD_SETUP_INTENT_TEMPLATE;
		$setup_intent_mock['id']             = 'seti_mock';
		$setup_intent_mock['customer']       = $intent_customer_id;
		$setup_intent_mock['payment_method'] = 'pm_mock';
		$setup_intent_mock['latest_attempt'] = [
			'payment_method_details' => [ 'type' => WC_Stripe_Payment_Methods::CARD ],
		];

		$this->mock_gateway->expects( $this->exactly( $should_save ? 2 : 1 ) )
			->method( 'stripe_request' )
			->willReturnOnConsecutiveCalls(
				$this->array_to_object( $setup_intent_mock ),
				$this->array_to_object( $payment_method_mock )
			);
	}

	/**
	 * A token is only created from a setup intent that belongs to the user's Stripe customer.
	 *
	 * @dataProvider provide_setup_intent_customers
	 * @param string      $user_customer_id   Customer linked to the user.
	 * @param string|null $intent_customer_id Customer the setup intent was created for.
	 * @param bool        $should_save        Whether the token is expected to be created.
	 */
	public function test_create_token_from_setup_intent_requires_users_customer( $user_customer_id, $intent_customer_id, $should_save ) {
		$user = self::factory()->user->create_and_get();
		update_user_option( $user->ID, '_stripe_customer_id', $user_customer_id );

		$this->mock_setup_intent_requests( $intent_customer_id, $should_save );

		$token = $this->mock_gateway->create_token_from_setup_intent( 'seti_mock', $user );

		if ( $should_save ) {
			$this->assertInstanceOf( WC_Payment_Token::class, $token );
			$this->assertSame( 'pm_mock', $token->get_token() );
			$this->assertSame( $user->ID, $token->get_user_id() );
		} else {
			$this->assertNull( $token );
			$this->assertEmpty( WC_Payment_Tokens::get_customer_tokens( $user->ID ) );
		}
	}

	/** @dataProvider provide_setup_intent_customers */
	public function test_create_token_from_setup_intent_exposes_responses_only_after_success( $user_customer_id, $intent_customer_id, $should_save ): void {
		$user = self::factory()->user->create_and_get();
		update_user_option( $user->ID, '_stripe_customer_id', $user_customer_id );
		$this->mock_setup_intent_requests( $intent_customer_id, $should_save );

		$result = new stdClass();
		$token  = $this->mock_gateway->create_token_from_setup_intent( 'seti_mock', $user, null, $result );

		if ( $should_save ) {
			$this->assertInstanceOf( WC_Payment_Token::class, $token );
			$this->assertSame( 'seti_mock', $result->setup_intent->id );
			$this->assertSame( $token->get_token(), $result->setup_intent->payment_method );
			$this->assertSame( $token->get_token(), $result->payment_method->id );
			$this->assertSame( 'new@example.com', $result->payment_method->billing_details->email );
		} else {
			$this->assertNull( $token );
			$this->assertEquals( new stdClass(), $result );
		}
	}

	public function test_create_token_from_setup_intent_api_failure_leaves_result_empty(): void {
		$user = self::factory()->user->create_and_get();
		$this->mock_gateway->expects( $this->once() )->method( 'stripe_request' )
			->willReturn( new WP_Error( 'http_request_failed', 'Request timed out' ) );

		$result = new stdClass();
		$this->assertNull( $this->mock_gateway->create_token_from_setup_intent( 'seti_mock', $user, null, $result ) );
		$this->assertEquals( new stdClass(), $result );
	}

	/**
	 * Setup intent customers for a subscription payment method change, and whether the card may be saved.
	 *
	 * @return array
	 */
	public function provide_subscription_setup_intent_customers(): array {
		return [
			'user erased, intent for the subscription customer'             => [ '', 'cus_sub', true, 'cus_sub', true ],
			'user customer recreated, intent for the subscription customer' => [ 'cus_new', 'cus_sub', true, 'cus_sub', true ],
			'intent for the user customer'                                  => [ 'cus_new', 'cus_sub', true, 'cus_new', true ],
			'intent for another customer'                                   => [ 'cus_new', 'cus_sub', true, 'cus_other', false ],
			'subscription of another user'                                  => [ '', 'cus_sub', false, 'cus_sub', false ],
			'subscription without a customer'                               => [ '', '', true, 'cus_sub', false ],
		];
	}

	/**
	 * When a subscription's payment method changes, the setup intent may use the subscription's
	 * Stripe customer, but only for a subscription that belongs to the user.
	 *
	 * @dataProvider provide_subscription_setup_intent_customers
	 * @param string $user_customer_id         Customer linked to the user.
	 * @param string $subscription_customer_id Customer stored on the subscription.
	 * @param bool   $is_users_subscription    Whether the subscription belongs to the user.
	 * @param string $intent_customer_id       Customer the setup intent was created for.
	 * @param bool   $should_save              Whether the token is expected to be created.
	 */
	public function test_create_token_from_setup_intent_accepts_own_subscription_customer( $user_customer_id, $subscription_customer_id, $is_users_subscription, $intent_customer_id, $should_save ) {
		$user = self::factory()->user->create_and_get();
		update_user_option( $user->ID, '_stripe_customer_id', $user_customer_id );

		$subscription = new WC_Subscription();
		$subscription->set_customer_id( $is_users_subscription ? $user->ID : self::factory()->user->create() );
		$subscription->save();
		WC_Stripe_Order_Helper::get_instance()->update_stripe_customer_id( $subscription, $subscription_customer_id );
		$subscription->save();

		$this->mock_setup_intent_requests( $intent_customer_id, $should_save );

		$token = $this->mock_gateway->create_token_from_setup_intent( 'seti_mock', $user, $subscription );

		if ( $should_save ) {
			$this->assertInstanceOf( WC_Payment_Token::class, $token );
			$this->assertSame( $user->ID, $token->get_user_id() );
		} else {
			$this->assertNull( $token );
			$this->assertEmpty( WC_Payment_Tokens::get_customer_tokens( $user->ID ) );
		}
	}

	/**
	 * A payment method is only added from a setup intent that belongs to the user's Stripe customer.
	 *
	 * @dataProvider provide_setup_intent_customers
	 * @param string      $user_customer_id   Customer linked to the user.
	 * @param string|null $intent_customer_id Customer the setup intent was created for.
	 * @param bool        $should_save        Whether the payment method is expected to be added.
	 */
	public function test_add_payment_method_requires_users_customer( $user_customer_id, $intent_customer_id, $should_save ) {
		$user_id = self::factory()->user->create();
		update_user_option( $user_id, '_stripe_customer_id', $user_customer_id );
		wp_set_current_user( $user_id );

		$_POST['wc-stripe-setup-intent'] = 'seti_mock';

		$this->mock_setup_intent_requests( $intent_customer_id, $should_save );

		$result = $this->mock_gateway->add_payment_method();

		$this->assertSame( $should_save ? 'success' : 'failure', $result['result'] );
		$this->assertCount( $should_save ? 1 : 0, WC_Payment_Tokens::get_customer_tokens( $user_id ) );
	}

	/**
	 * The setup intent ID is posted by the browser, so it can name an intent that was never
	 * confirmed, and the payment method lookup can fail. Neither may reach the token creation.
	 *
	 * @dataProvider provide_unusable_setup_intent_payment_methods
	 * @param string|null $intent_payment_method   Payment method ID on the setup intent.
	 * @param mixed       $payment_method_response Response to the payment method lookup.
	 * @param int         $expected_request_count  Number of Stripe requests expected.
	 */
	public function test_add_payment_method_fails_without_a_supported_payment_method( $intent_payment_method, $payment_method_response, $expected_request_count ) {
		$user_id = self::factory()->user->create();
		update_user_option( $user_id, '_stripe_customer_id', 'cus_mock' );
		wp_set_current_user( $user_id );

		$setup_intent_mock                   = self::MOCK_CARD_SETUP_INTENT_TEMPLATE;
		$setup_intent_mock['id']             = 'seti_mock';
		$setup_intent_mock['customer']       = 'cus_mock';
		$setup_intent_mock['payment_method'] = $intent_payment_method;

		$this->mock_gateway->expects( $this->exactly( $expected_request_count ) )
			->method( 'stripe_request' )
			->willReturnCallback(
				function ( $path ) use ( $setup_intent_mock, $payment_method_response ) {
					if ( 'setup_intents/seti_mock' === $path ) {
						return $this->array_to_object( $setup_intent_mock );
					}

					$this->assertSame( 'payment_methods/pm_mock', $path );
					return $payment_method_response;
				}
			);

		$_POST['wc-stripe-setup-intent'] = 'seti_mock';
		try {
			$result = $this->mock_gateway->add_payment_method();
		} finally {
			$_POST = [];
		}

		$this->assertSame( [ 'result' => 'failure' ], $result );
		$this->assertCount( 0, WC_Payment_Tokens::get_customer_tokens( $user_id ) );
	}

	/**
	 * Provides setup intents whose payment method cannot be saved.
	 *
	 * @return array<string, array{string|null, mixed, int}>
	 */
	public function provide_unusable_setup_intent_payment_methods(): array {
		$stripe_error       = (object) [ 'error' => (object) [ 'message' => 'No such payment_method' ] ];
		$unsupported_method = (object) [
			'id'   => 'pm_mock',
			'type' => 'not_a_method',
		];

		return [
			'intent without a payment method' => [ null, null, 1 ],
			'lookup returns a Stripe error'   => [ 'pm_mock', $stripe_error, 2 ],
			'lookup returns a WP_Error'       => [ 'pm_mock', new WP_Error( 'stripe_api_outage', 'Unavailable' ), 2 ],
			'lookup returns nothing'          => [ 'pm_mock', null, 2 ],
			'type the gateway does not offer' => [ 'pm_mock', $unsupported_method, 2 ],
		];
	}

	/**
	 * A callback that throws after a 3DS or redirect charge must not stop the paid cart from
	 * being recorded, or the shopper's resubmit would charge the card again.
	 *
	 * @return void
	 */
	public function test_process_order_for_confirmed_intent_records_paid_cart_when_a_callback_throws(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_cart_hash( 'confirmed-intent-cart' );
		$order->save();

		list( $amount ) = $this->get_order_details( $order );

		$payment_intent_mock             = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$payment_intent_mock['amount']   = $amount;
		$payment_intent_mock['currency'] = strtolower( $order->get_currency() );

		$charge = $this->array_to_object(
			[
				'id'                     => 'ch_confirmed_intent_callback_throws',
				'captured'               => true,
				'status'                 => 'succeeded',
				'payment_method_details' => [ 'type' => WC_Stripe_Payment_Methods::CARD ],
			]
		);

		$this->mock_gateway->method( 'stripe_request' )->willReturn( $this->array_to_object( $payment_intent_mock ) );
		$this->mock_gateway->method( 'get_latest_charge_from_intent' )->willReturn( $charge );

		$throw_after_charge = static function () {
			throw new Exception( 'simulated lost response' );
		};
		add_action( 'wc_gateway_stripe_process_response', $throw_after_charge );

		$exception = null;
		try {
			$this->mock_gateway->process_order_for_confirmed_intent( $order, 'pi_mock', false );
		} catch ( Exception $e ) {
			$exception = $e;
		} finally {
			remove_action( 'wc_gateway_stripe_process_response', $throw_after_charge );
		}

		$resubmit = WC_Helper_Order::create_order( $order->get_customer_id() );
		$resubmit->set_cart_hash( 'confirmed-intent-cart' );
		$resubmit->set_billing_email( $order->get_billing_email() );
		$resubmit->save();

		try {
			$this->assertNotNull( $exception, 'The callback exception must still reach the caller.' );
			$this->assertSame( 'simulated lost response', $exception->getMessage() );

			$paid_order = WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( $resubmit );
			$this->assertInstanceOf( WC_Order::class, $paid_order );
			$this->assertSame( $order->get_id(), $paid_order->get_id() );
		} finally {
			WC_Stripe_Database_Cache::delete( 'paid_cart_' . WC_Stripe_Duplicate_Payment_Prevention::get_cart_key( $order ) );
		}
	}

	/**
	 * The shopper's return still records the paid cart when a webhook settled the order first,
	 * or a guest's resubmit of the same cart would not be sent to the paid order.
	 *
	 * @return void
	 */
	public function test_process_order_for_confirmed_intent_records_paid_cart_settled_by_another_request(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_cart_hash( 'confirmed-intent-settled-elsewhere' );
		$order->save();
		$returning_order = wc_get_order( $order->get_id() );

		list( $amount ) = $this->get_order_details( $order );

		$payment_intent_mock             = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$payment_intent_mock['amount']   = $amount;
		$payment_intent_mock['currency'] = strtolower( $order->get_currency() );

		$charge = $this->array_to_object(
			[
				'id'                     => 'ch_confirmed_intent_settled_elsewhere',
				'captured'               => true,
				'status'                 => 'succeeded',
				'payment_method_details' => [ 'type' => WC_Stripe_Payment_Methods::CARD ],
			]
		);

		$this->mock_gateway->method( 'stripe_request' )->willReturn( $this->array_to_object( $payment_intent_mock ) );
		$this->mock_gateway->method( 'get_latest_charge_from_intent' )->willReturn( $charge );

		try {
			// Settles the order like a webhook would; that path records no paid cart.
			$this->mock_gateway->process_response( $charge, wc_get_order( $order->get_id() ) );
			$this->mock_gateway->process_order_for_confirmed_intent( $returning_order, 'pi_mock', false );

			$resubmit = WC_Helper_Order::create_order( $order->get_customer_id() );
			$resubmit->set_cart_hash( 'confirmed-intent-settled-elsewhere' );
			$resubmit->set_billing_email( $order->get_billing_email() );
			$resubmit->save();

			$paid_order = WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( $resubmit );
			$this->assertInstanceOf( WC_Order::class, $paid_order );
			$this->assertSame( $order->get_id(), $paid_order->get_id() );
		} finally {
			WC_Stripe_Database_Cache::delete( 'paid_cart_' . WC_Stripe_Duplicate_Payment_Prevention::get_cart_key( $order ) );
		}
	}

	/**
	 * @since x.x.x
	 * @dataProvider provide_unconfirmed_intent_statuses
	 * @param string $status The intent state after a failed charge attempt.
	 */
	public function test_process_order_for_confirmed_intent_rejects_failed_charge( string $status ): void {
		$order              = WC_Helper_Order::create_order( 0 );
		list( $amount )     = $this->get_order_details( $order );
		$intent             = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$intent['amount']   = $amount;
		$intent['currency'] = strtolower( $order->get_currency() );
		$intent['status']   = $status;
		$charge             = (object) [
			'id'                     => 'ch_previous_decline',
			'captured'               => false,
			'status'                 => 'failed',
			'payment_method_details' => (object) [ 'type' => WC_Stripe_Payment_Methods::CARD ],
		];
		$this->mock_gateway->method( 'stripe_request' )->willReturn( $this->array_to_object( $intent ) );
		$this->mock_gateway->method( 'get_latest_charge_from_intent' )->willReturn( $charge );

		try {
			$this->mock_gateway->process_order_for_confirmed_intent( $order, 'pi_mock', false );
			$this->fail( 'Expected the previous decline to be rejected.' );
		} catch ( WC_Stripe_Exception $exception ) {
			$this->assertSame( 'Payment processing failed. Please retry.', $exception->getLocalizedMessage() );
		}

		$this->assertSame( OrderStatus::PENDING, $order->get_status() );
		$this->assertSame( '', $order->get_transaction_id() );
		$this->assertNull( $order->get_date_paid() );
		$this->assertFalse( $order->get_data_store()->get_stock_reduced( $order->get_id() ) );
	}

	public function provide_unconfirmed_intent_statuses(): array {
		return [
			'awaiting authentication' => [ WC_Stripe_Intent_Status::REQUIRES_ACTION ],
			'awaiting payment method' => [ WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD ],
		];
	}

	/**
	 * Test that customer-cancelled redirects throw WC_Stripe_Payment_Cancelled_Exception so
	 * the order is not permanently failed.
	 *
	 * @dataProvider provider_cancellation_error_codes
	 */
	public function test_intent_error_with_requires_payment_method_throws_cancellation_exception( $error_code ) {
		$payment_intent_id = 'pi_mock';
		$order             = WC_Helper_Order::create_order();

		list( $amount ) = $this->get_order_details( $order );

		$payment_intent_mock                       = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$payment_intent_mock['id']                 = $payment_intent_id;
		$payment_intent_mock['amount']             = $amount;
		$payment_intent_mock['status']             = WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD;
		$payment_intent_mock['last_payment_error'] = [
			'code'    => $error_code,
			'message' => 'Customer cancelled checkout on Klarna',
		];

		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( "payment_intents/$payment_intent_id?expand[]=payment_method" )
			->willReturn( $this->array_to_object( $payment_intent_mock ) );

		$exception = null;
		try {
			$this->mock_gateway->process_order_for_confirmed_intent( $order, $payment_intent_id, false );
		} catch ( WC_Stripe_Payment_Cancelled_Exception $e ) {
			$exception = $e;
		}

		$this->assertNotNull( $exception, 'Expected WC_Stripe_Payment_Cancelled_Exception to be thrown' );
		$this->assertInstanceOf( WC_Stripe_Payment_Cancelled_Exception::class, $exception );
		$this->assertStringContainsString( 'Customer cancelled checkout on Klarna', $exception->getMessage() );
	}

	public function provider_cancellation_error_codes() {
		return [
			'customer closed popup' => [ 'payment_method_customer_decline' ],
			'session expired'       => [ 'payment_intent_payment_attempt_expired' ],
		];
	}

	/**
	 * Test that a hard payment error (non-cancellation) still throws a generic WC_Stripe_Exception.
	 *
	 * @dataProvider provider_hard_payment_error_intent_statuses
	 */
	public function test_intent_hard_error_throws_generic_exception( $intent_status, $error_code ) {
		$payment_intent_id = 'pi_mock';
		$order             = WC_Helper_Order::create_order();

		list( $amount ) = $this->get_order_details( $order );

		$payment_intent_mock                       = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$payment_intent_mock['id']                 = $payment_intent_id;
		$payment_intent_mock['amount']             = $amount;
		$payment_intent_mock['status']             = $intent_status;
		$payment_intent_mock['last_payment_error'] = [
			'code'    => $error_code,
			'message' => 'Your card was declined.',
		];

		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( "payment_intents/$payment_intent_id?expand[]=payment_method" )
			->willReturn( $this->array_to_object( $payment_intent_mock ) );

		$exception = null;
		try {
			$this->mock_gateway->process_order_for_confirmed_intent( $order, $payment_intent_id, false );
		} catch ( WC_Stripe_Exception $e ) {
			$exception = $e;
		}

		$this->assertNotNull( $exception, 'Expected WC_Stripe_Exception to be thrown' );
		$this->assertNotInstanceOf( WC_Stripe_Payment_Cancelled_Exception::class, $exception );
		$this->assertMatchesRegularExpression( '/not able to process this payment\./', $exception->getMessage() );
	}

	public function provider_hard_payment_error_intent_statuses() {
		return [
			'succeeded status'                                          => [ WC_Stripe_Intent_Status::SUCCEEDED, 'card_declined' ],
			'canceled status'                                           => [ WC_Stripe_Intent_Status::CANCELED, 'card_declined' ],
			'processing status'                                         => [ WC_Stripe_Intent_Status::PROCESSING, 'card_declined' ],
			'requires_payment_method + card_declined'                   => [ WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD, 'card_declined' ],
			'requires_payment_method + payment_method_provider decline' => [ WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD, 'payment_method_provider_decline' ],
			'requires_payment_method + insufficient_funds'              => [ WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD, 'insufficient_funds' ],
		];
	}

	/**
	 * Test that a customer-cancelled redirect (e.g. Klarna popup closed) during
	 * process_upe_redirect_payment does NOT fail the order and redirects to checkout.
	 */
	public function test_process_upe_redirect_payment_cancellation_does_not_fail_order() {
		$payment_intent_id = 'pi_mock';
		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();

		list( $amount ) = $this->get_order_details( $order );

		$payment_intent_mock                       = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$payment_intent_mock['id']                 = $payment_intent_id;
		$payment_intent_mock['amount']             = $amount;
		$payment_intent_mock['status']             = WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD;
		$payment_intent_mock['last_payment_error'] = [
			'code'    => 'payment_method_customer_decline',
			'message' => 'Customer cancelled checkout on Klarna',
		];

		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( "payment_intents/$payment_intent_id?expand[]=payment_method" )
			->willReturn( $this->array_to_object( $payment_intent_mock ) );

		// Intercept wp_safe_redirect so that exit() is never reached, allowing assertions to run.
		$redirect_url = null;
		add_filter(
			'wp_redirect',
			function ( $location ) use ( &$redirect_url ) {
				$redirect_url = $location;
				throw new \RuntimeException( 'redirect_intercepted' );
			}
		);

		try {
			$this->mock_gateway->process_upe_redirect_payment( $order_id, $payment_intent_id, false );
			$this->fail( 'Expected redirect to be triggered' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}

		// Order must NOT be set to failed — the customer should be able to retry.
		$final_order = wc_get_order( $order_id );
		$this->assertNotEquals( OrderStatus::FAILED, $final_order->get_status() );

		// A 'notice' (not 'error') should be added so checkout remains retryable.
		$notices = wc_get_notices( 'notice' );
		$this->assertNotEmpty( $notices );

		// Should redirect back to the checkout URL, not to an error page.
		$this->assertSame( wc_get_checkout_url(), $redirect_url );
	}

	/**
	 * A step after the charge can throw before the order is marked paid. When Stripe already took
	 * the money, the redirect handler must keep the shopper on the order-received page and leave the
	 * order unfailed, even when an earlier attempt on the same order had failed it. Otherwise it fails
	 * the order and sends the shopper back to pay again. A refunded or disputed charge means the money
	 * went back, so that order fails as usual.
	 *
	 * Uses the real payment lock: it must stay held while Stripe is asked and while the order is
	 * written, or a webhook could pay the order in between and have that overwritten.
	 *
	 * @dataProvider provider_process_upe_redirect_payment_post_charge_failure
	 *
	 * @param string     $intent_status    The payment intent status Stripe reports.
	 * @param bool       $is_pay_for_order Whether the redirect comes from the pay-for-order page.
	 * @param bool       $payment_taken    Whether the order should be treated as paid.
	 * @param string     $initial_status   The order status before the redirect is processed.
	 * @param array|null $charge_response  What Stripe returns for the latest charge, or null when the intent has none.
	 */
	public function test_process_upe_redirect_payment_post_charge_failure( string $intent_status, bool $is_pay_for_order, bool $payment_taken, string $initial_status = OrderStatus::PENDING, ?array $charge_response = null ) {
		WC_Stripe_Order_Helper::set_instance( null );
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$intent_id = 'pi_post_charge_failure';
		$charge_id = 'ch_post_charge_failure';
		$order     = WC_Helper_Order::create_order();
		$order->set_status( $initial_status );
		$order->save();
		$order_id = $order->get_id();

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods( [ 'process_order_for_confirmed_intent' ] )
			->getMock();
		$gateway->expects( $this->once() )
			->method( 'process_order_for_confirmed_intent' )
			->willThrowException( new WC_Stripe_Exception( 'save_pm_failed', 'Could not save the payment method.' ) );

		$lock_during_lookup = '';
		$stripe_response    = function ( $preempt, $parsed_args, $url ) use ( $intent_id, $intent_status, $charge_id, $charge_response, $order_id, $order_helper, &$lock_during_lookup ) {
			if ( false !== strpos( $url, 'charges/' . $charge_id ) ) {
				$is_error = isset( $charge_response['error'] );
				return [
					'response' => [ 'code' => $is_error ? 404 : 200 ],
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => wp_json_encode(
						$is_error ? $charge_response : array_merge(
							[
								'id'     => $charge_id,
								'object' => 'charge',
							],
							$charge_response
						)
					),
				];
			}

			if ( false === strpos( $url, 'payment_intents/' . $intent_id ) ) {
				return $preempt;
			}

			$lock_during_lookup = $order_helper->get_order_existing_payment_lock( wc_get_order( $order_id ) );

			$intent = [
				'id'     => $intent_id,
				'object' => 'payment_intent',
				'status' => $intent_status,
			];
			if ( null !== $charge_response ) {
				$intent['latest_charge'] = $charge_id;
			}

			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode( $intent ),
			];
		};
		add_filter( 'pre_http_request', $stripe_response, 10, 3 );

		// The order note is written together with the recovery status, so record the lock at that point.
		$lock_during_write = '';
		$record_lock       = function ( $note_data ) use ( $order_id, $order_helper, &$lock_during_write ) {
			$lock_during_write = $order_helper->get_order_existing_payment_lock( wc_get_order( $order_id ) );
			return $note_data;
		};
		add_filter( 'woocommerce_new_order_note_data', $record_lock );

		// Intercept wp_safe_redirect so that exit() is never reached.
		$redirect_url = null;
		add_filter(
			'wp_redirect',
			function ( $location ) use ( &$redirect_url ) {
				$redirect_url = $location;
				throw new \RuntimeException( 'redirect_intercepted' );
			}
		);

		try {
			$gateway->process_upe_redirect_payment( $order_id, $intent_id, false, $is_pay_for_order );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_filter( 'pre_http_request', $stripe_response, 10 );
			remove_filter( 'woocommerce_new_order_note_data', $record_lock );
			remove_all_filters( 'wp_redirect' );
		}

		$final_order = wc_get_order( $order_id );
		$this->assertNotEmpty( $lock_during_lookup, 'The payment lock must be held while Stripe is asked.' );
		$this->assertSame( '', $order_helper->get_order_existing_payment_lock( $final_order ), 'The payment lock must be released afterwards.' );

		$notes      = wc_get_order_notes( [ 'order_id' => $order_id ] );
		$paid_notes = array_filter(
			$notes,
			function ( $note ) {
				return false !== strpos( $note->content, 'a step after the charge failed' );
			}
		);

		if ( $payment_taken ) {
			$this->assertNull( $redirect_url );
			$this->assertSame( OrderStatus::PENDING, $final_order->get_status() );
			$this->assertNotEmpty( $paid_notes );
			$this->assertNotEmpty( $lock_during_write, 'The payment lock must be held while the order is written.' );

			// The error message goes to the log only, never into an order note.
			foreach ( $notes as $note ) {
				$this->assertStringNotContainsString( 'Could not save the payment method', $note->content );
			}
		} else {
			$expected_url = $is_pay_for_order ? $final_order->get_checkout_payment_url() : wc_get_checkout_url();
			$this->assertSame( $expected_url, $redirect_url );
			$this->assertSame( OrderStatus::FAILED, $final_order->get_status() );
			$this->assertEmpty( $paid_notes );
		}
	}

	public function provider_process_upe_redirect_payment_post_charge_failure() {
		return [
			'succeeded'                               => [ WC_Stripe_Intent_Status::SUCCEEDED, false, true ],
			'requires_capture'                        => [ WC_Stripe_Intent_Status::REQUIRES_CAPTURE, false, true ],
			'succeeded, pay for order'                => [ WC_Stripe_Intent_Status::SUCCEEDED, true, true ],
			'processing'                              => [ WC_Stripe_Intent_Status::PROCESSING, false, false ],
			'requires_payment_method'                 => [ WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD, false, false ],
			'requires_payment_method, pay for order'  => [ WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD, true, false ],
			'succeeded, order failed earlier'         => [ WC_Stripe_Intent_Status::SUCCEEDED, false, true, OrderStatus::FAILED ],
			'requires_payment_method, failed earlier' => [ WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD, false, false, OrderStatus::FAILED ],
			'succeeded, charge refunded'              => [ WC_Stripe_Intent_Status::SUCCEEDED, false, false, OrderStatus::PENDING, [ 'refunded' => true ] ],
			'succeeded, charge disputed'              => [ WC_Stripe_Intent_Status::SUCCEEDED, false, false, OrderStatus::PENDING, [ 'disputed' => true ] ],
			// Stripe did take the money, so a failed charge lookup must not fail the order.
			'succeeded, charge lookup fails'          => [ WC_Stripe_Intent_Status::SUCCEEDED, false, true, OrderStatus::PENDING, [ 'error' => [ 'message' => 'No such charge' ] ] ],
		];
	}

	/**
	 * Helper: build an order linked to a Checkout Session and return the order plus the
	 * `checkout/sessions/{id}?expand[]=payment_intent` Stripe URL we expect the handler
	 * to fetch.
	 *
	 * @param string $session_id The Stripe Checkout Session id to attach.
	 * @return array{0: WC_Order, 1: string}
	 */
	private function create_order_with_checkout_session( string $session_id ): array {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		// update_stripe_checkout_session_id() only writes to in-memory meta;
		// persist it so the handler's wc_get_order() sees it.
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $session_id );
		$order->save();

		// Make sure no stale cache leaks across tests in this class.
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $session_id );

		return [ $order, 'checkout/sessions/' . $session_id . '?expand[]=payment_intent' ];
	}

	/**
	 * Helper: install a wp_redirect filter that captures the URL and bails out via
	 * a RuntimeException so the calling test can run assertions after the handler.
	 *
	 * @param string|null &$captured Out-param: receives the captured URL when triggered.
	 */
	private function intercept_wp_redirect( ?string &$captured ): void {
		add_filter(
			'wp_redirect',
			function ( $location ) use ( &$captured ) {
				$captured = $location;
				throw new \RuntimeException( 'redirect_intercepted' );
			}
		);
	}

	/**
	 * Store Checkout Session context that matches an order total for Checkout Session processing.
	 *
	 * @param string   $session_id Stripe Checkout Session id.
	 * @param WC_Order $order WooCommerce order.
	 * @param array    $overrides Context values to override.
	 * @return void
	 */
	private function store_checkout_session_context_for_order( string $session_id, WC_Order $order, array $overrides = [] ): void {
		WC()->session->init();

		$currency = $order->get_currency();

		WC_Stripe_Checkout_Session_Context::set_context(
			$session_id,
			array_merge(
				[
					'amount'   => WC_Stripe_Helper::get_stripe_amount( (float) $order->get_total(), $currency ),
					'currency' => strtolower( $currency ),
					'order_id' => 0,
				],
				$overrides
			)
		);
	}

	/**
	 * WooCommerce mutates this protected value during guest-to-user session migration.
	 *
	 * @param string $customer_id Customer ID to set on the current WC session.
	 * @return void
	 */
	private function set_wc_session_customer_id( string $customer_id ): void {
		$reflection = new ReflectionClass( WC()->session );
		$property   = $reflection->getProperty( '_customer_id' );
		$property->setAccessible( true );
		$property->setValue( WC()->session, $customer_id );
	}

	/**
	 * Assert that a Checkout Session processing failure is surfaced through Woo checkout notices.
	 *
	 * @param string $expected_message Expected notice message.
	 * @return void
	 */
	private function assert_checkout_session_failure_notice( string $expected_message ): void {
		$notices = wc_get_notices( 'error' );

		$this->assertNotEmpty( $notices );
		$this->assertSame( $expected_message, $notices[0]['notice'] );
	}

	/**
	 * Enables the settings Checkout Sessions require (PMC, Optimized Checkout, automatic capture).
	 *
	 * @return void
	 */
	private function enable_checkout_sessions(): void {
		$settings                               = WC_Stripe_Helper::get_stripe_settings();
		$settings['pmc_enabled']                = 'yes';
		$settings['optimized_checkout_element'] = 'yes';
		$settings['capture']                    = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
	}

	/**
	 * Test that the Checkout Sessions return URL carries the disambiguation params
	 * + the `wc_stripe_process_checkout_session_redirect_nonce` so the handler can
	 * recognise the customer return.
	 */
	public function test_process_payment_with_checkout_session_returns_disambiguation_url() {
		$this->enable_checkout_sessions();

		$_POST['wc_stripe_checkout_session_id'] = 'cs_test_disambig';
		$_POST['payment_method']                = WC_Stripe_UPE_Payment_Gateway::ID;
		$_POST['wc-stripe-payment-method']      = WC_Stripe_UPE_Payment_Gateway::ID;

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		$this->store_checkout_session_context_for_order( 'cs_test_disambig', $order );

		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			unset( $_POST['wc_stripe_checkout_session_id'], $_POST['payment_method'], $_POST['wc-stripe-payment-method'] );
		}

		$this->assertSame( 'success', $result['result'] );
		$this->assertNotEmpty( $result['redirect'] );

		$query        = [];
		$query_string = wp_parse_url( $result['redirect'], PHP_URL_QUERY );
		parse_str( is_string( $query_string ) ? $query_string : '', $query );

		$this->assertSame( '1', $query['wc_stripe_cs'] ?? null );
		$this->assertSame( WC_Stripe_UPE_Payment_Gateway::ID, $query['wc_payment_method'] ?? null );
		$this->assertSame( (string) $order->get_id(), $query['order_id'] ?? null );
		$this->assertNotEmpty( $query['_wpnonce'] ?? null );
		$this->assertSame( 1, wp_verify_nonce( $query['_wpnonce'], 'wc_stripe_process_checkout_session_redirect_nonce' ) );

		// The session id must have been linked to the order.
		$this->assertSame(
			'cs_test_disambig',
			WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( wc_get_order( $order->get_id() ) )
		);

		$context = WC_Stripe_Checkout_Session_Context::get_context( 'cs_test_disambig' );
		$this->assertIsArray( $context );
		$this->assertSame( $order->get_id(), $context['order_id'] );

		WC_Stripe_Checkout_Session_Context::delete_context( 'cs_test_disambig' );
	}

	/**
	 * Checkout Session payment processing requires context from the session creation request.
	 */
	public function test_process_payment_with_checkout_session_rejects_missing_context() {
		$this->enable_checkout_sessions();

		$session_id = 'cs_test_missing_context';
		wc_clear_notices();

		$original_stripe_settings            = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings                     = $original_stripe_settings;
		$stripe_settings['adaptive_pricing'] = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$_POST['wc_stripe_checkout_session_id'] = $session_id;
		$_POST['payment_method']                = WC_Stripe_UPE_Payment_Gateway::ID;
		$_POST['wc-stripe-payment-method']      = WC_Stripe_UPE_Payment_Gateway::ID;

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		try {
			$result                   = $this->mock_gateway->process_payment( $order->get_id() );
			$adaptive_pricing_setting = WC_Stripe_Helper::get_settings( null, 'adaptive_pricing' );
			$mismatch_detected        = WC_Stripe_Checkout_Session_Context::was_amount_mismatch_detected();
		} finally {
			WC_Stripe_Checkout_Session_Context::delete_context( $session_id );
			unset( $_POST['wc_stripe_checkout_session_id'], $_POST['payment_method'], $_POST['wc-stripe-payment-method'] );
			WC_Stripe_Helper::update_main_stripe_settings( $original_stripe_settings );
			delete_option( self::ADAPTIVE_PRICING_AMOUNT_MISMATCH_OPTION );
		}

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( WC_Stripe_Checkout_Session_Context::get_unavailable_message(), $result['message'] );
		$this->assertSame( 'yes', $adaptive_pricing_setting );
		$this->assertFalse( $mismatch_detected );
		$this->assert_checkout_session_failure_notice( WC_Stripe_Checkout_Session_Context::get_unavailable_message() );
		$this->assertEmpty(
			WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( wc_get_order( $order->get_id() ) )
		);

		wc_clear_notices();
	}

	/**
	 * A Checkout Session submitted on a store where Checkout Sessions are not available is refused before any processing.
	 *
	 * @dataProvider provide_checkout_sessions_unavailable_settings
	 * @param string $disabled_setting Setting to leave off so the feature is unavailable.
	 * @return void
	 */
	public function test_process_payment_with_checkout_session_refused_when_unavailable( string $disabled_setting ): void {
		$this->enable_checkout_sessions();

		$settings                      = WC_Stripe_Helper::get_stripe_settings();
		$settings[ $disabled_setting ] = 'no';
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		wc_clear_notices();

		$session_id                             = 'cs_test_unavailable';
		$_POST['wc_stripe_checkout_session_id'] = $session_id;
		$_POST['payment_method']                = WC_Stripe_UPE_Payment_Gateway::ID;
		$_POST['wc-stripe-payment-method']      = WC_Stripe_UPE_Payment_Gateway::ID;

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		// A fully valid context: the only reason this checkout fails is the gate.
		$this->store_checkout_session_context_for_order( $session_id, $order );

		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			WC_Stripe_Checkout_Session_Context::delete_context( $session_id );
			unset( $_POST['wc_stripe_checkout_session_id'], $_POST['payment_method'], $_POST['wc-stripe-payment-method'] );
		}

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( WC_Stripe_Checkout_Session_Context::get_unavailable_message(), $result['message'] );
		$this->assertEmpty(
			WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( wc_get_order( $order->get_id() ) )
		);

		wc_clear_notices();
	}

	/**
	 * Settings that each, when off, make Checkout Sessions unavailable.
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provide_checkout_sessions_unavailable_settings(): array {
		return [
			'PMC disabled'                => [ 'pmc_enabled' ],
			'Optimized Checkout disabled' => [ 'optimized_checkout_element' ],
			'manual capture'              => [ 'capture' ],
		];
	}

	/**
	 * A Checkout Session amount mismatch fails only that checkout: the Session is invalidated and the customer session is flagged.
	 */
	public function test_process_payment_with_checkout_session_rejects_amount_mismatch() {
		$this->enable_checkout_sessions();

		$session_id       = 'cs_test_amount_mismatch';
		$expected_message = 'The payment amount no longer matches the order total. Please refresh the page and try again.';
		wc_clear_notices();

		$original_stripe_settings            = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings                     = $original_stripe_settings;
		$stripe_settings['adaptive_pricing'] = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$_POST['wc_stripe_checkout_session_id'] = $session_id;
		$_POST['payment_method']                = WC_Stripe_UPE_Payment_Gateway::ID;
		$_POST['wc-stripe-payment-method']      = WC_Stripe_UPE_Payment_Gateway::ID;

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		$this->store_checkout_session_context_for_order( $session_id, $order, [ 'amount' => 100 ] );

		try {
			$result                     = $this->mock_gateway->process_payment( $order->get_id() );
			$adaptive_pricing_setting   = WC_Stripe_Helper::get_settings( null, 'adaptive_pricing' );
			$customer_mismatch_detected = WC_Stripe_Checkout_Session_Context::was_amount_mismatch_detected();
			$legacy_marker_option       = get_option( self::ADAPTIVE_PRICING_AMOUNT_MISMATCH_OPTION, 'no' );
			$remaining_context          = WC_Stripe_Checkout_Session_Context::get_context( $session_id );
		} finally {
			WC_Stripe_Checkout_Session_Context::delete_context( $session_id );
			unset( $_POST['wc_stripe_checkout_session_id'], $_POST['payment_method'], $_POST['wc-stripe-payment-method'] );
			WC_Stripe_Helper::update_main_stripe_settings( $original_stripe_settings );
			delete_option( self::ADAPTIVE_PRICING_AMOUNT_MISMATCH_OPTION );
			$amount_mismatch_session_key = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Checkout_Session_Context::class, 'AMOUNT_MISMATCH_SESSION_KEY', 'string' );
			WC()->session->set( $amount_mismatch_session_key, null );
		}

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( $expected_message, $result['message'] );
		$this->assertSame( 'yes', $adaptive_pricing_setting );
		$this->assertSame( 'no', $legacy_marker_option );
		$this->assertTrue( $customer_mismatch_detected );
		$this->assertNull( $remaining_context );
		$this->assert_checkout_session_failure_notice( $expected_message );
		$this->assertEmpty(
			WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( wc_get_order( $order->get_id() ) )
		);

		wc_clear_notices();
	}

	/**
	 * Checkout Session payment processing rejects sessions created by a different browser session.
	 */
	public function test_process_payment_with_checkout_session_rejects_other_owner() {
		$this->enable_checkout_sessions();

		$session_id = 'cs_test_other_owner';
		wc_clear_notices();

		$_POST['wc_stripe_checkout_session_id'] = $session_id;
		$_POST['payment_method']                = WC_Stripe_UPE_Payment_Gateway::ID;
		$_POST['wc-stripe-payment-method']      = WC_Stripe_UPE_Payment_Gateway::ID;

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		$this->store_checkout_session_context_for_order( $session_id, $order, [ 'owner_key' => 'session:another-customer' ] );

		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			WC_Stripe_Checkout_Session_Context::delete_context( $session_id );
			unset( $_POST['wc_stripe_checkout_session_id'], $_POST['payment_method'], $_POST['wc-stripe-payment-method'] );
		}

		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( WC_Stripe_Checkout_Session_Context::get_unavailable_message(), $result['message'] );
		$this->assert_checkout_session_failure_notice( WC_Stripe_Checkout_Session_Context::get_unavailable_message() );
		$this->assertEmpty(
			WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( wc_get_order( $order->get_id() ) )
		);

		wc_clear_notices();
	}

	/**
	 * Checkout Session ownership stays valid when Woo logs a guest in while processing checkout.
	 */
	public function test_process_payment_with_checkout_session_allows_guest_session_after_checkout_login() {
		$this->enable_checkout_sessions();

		$session_id = 'cs_test_guest_to_login';

		wc_clear_notices();
		wp_set_current_user( 0 );
		WC()->customer = new WC_Customer( 0, true );

		$_POST['wc_stripe_checkout_session_id'] = $session_id;
		$_POST['payment_method']                = WC_Stripe_UPE_Payment_Gateway::ID;
		$_POST['wc-stripe-payment-method']      = WC_Stripe_UPE_Payment_Gateway::ID;

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		$this->store_checkout_session_context_for_order( $session_id, $order );
		$guest_session_id = WC()->session->get_customer_id();

		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		WC()->customer = new WC_Customer( $user_id, true );
		$this->set_wc_session_customer_id( (string) $user_id );
		do_action( 'woocommerce_guest_session_to_user_id', $guest_session_id, (string) $user_id );

		try {
			$result  = $this->mock_gateway->process_payment( $order->get_id() );
			$notices = wc_get_notices( 'error' );
		} finally {
			WC_Stripe_Checkout_Session_Context::delete_context( $session_id );
			WC()->session->set( 'wc_stripe_migrated_guest_session_id', '' );
			$this->set_wc_session_customer_id( $guest_session_id );
			unset( $_POST['wc_stripe_checkout_session_id'], $_POST['payment_method'], $_POST['wc-stripe-payment-method'] );
			wp_set_current_user( 0 );
			wc_clear_notices();
		}

		$this->assertSame( 'success', $result['result'] );
		$this->assertEmpty( $notices );
		$this->assertSame(
			$session_id,
			WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( wc_get_order( $order->get_id() ) )
		);
	}

	/**
	 * Test that the early-return branch (order already paid) also returns the
	 * disambiguation URL so the handler can short-circuit cleanly on a refresh.
	 */
	public function test_process_payment_with_checkout_session_returns_disambiguation_url_for_already_paid_order() {
		$this->enable_checkout_sessions();

		$_POST['wc_stripe_checkout_session_id'] = 'cs_test_already_paid';
		$_POST['payment_method']                = WC_Stripe_UPE_Payment_Gateway::ID;
		$_POST['wc-stripe-payment-method']      = WC_Stripe_UPE_Payment_Gateway::ID;

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();

		// The order's own Session, already completed by the payment that settled it.
		$this->store_checkout_session_context_for_order( 'cs_test_already_paid', $order, [ 'order_id' => $order->get_id() ] );
		$this->mock_checkout_session_retrieval( 'cs_test_already_paid', 'complete' );

		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			WC_Stripe_Checkout_Session_Context::delete_context( 'cs_test_already_paid' );
			unset( $_POST['wc_stripe_checkout_session_id'], $_POST['payment_method'], $_POST['wc-stripe-payment-method'] );
		}

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( 'yes', $result['wc_stripe_checkout_session_already_paid'] ?? null );
		$query        = [];
		$query_string = wp_parse_url( $result['redirect'], PHP_URL_QUERY );
		parse_str( is_string( $query_string ) ? $query_string : '', $query );
		$this->assertSame( '1', $query['wc_stripe_cs'] ?? null );
		$this->assertSame( 1, wp_verify_nonce( $query['_wpnonce'] ?? '', 'wc_stripe_process_checkout_session_redirect_nonce' ) );
	}

	/**
	 * Helper: answer the Checkout Session retrieval with the given status.
	 *
	 * @param string $session_id     The Checkout Session id.
	 * @param string $session_status The status Stripe reports for it.
	 * @return void
	 */
	private function mock_checkout_session_retrieval( string $session_id, string $session_status ): void {
		$this->mock_gateway->method( 'stripe_request' )->willReturnCallback(
			function ( $path ) use ( $session_id, $session_status ) {
				if ( 'checkout/sessions/' . $session_id !== $path ) {
					return null;
				}

				return (object) [
					'id'     => $session_id,
					'status' => $session_status,
				];
			}
		);
	}

	/**
	 * A pending order that an earlier attempt already paid must not be paid again through the
	 * page's Checkout Session. The browser confirms the Session after a success response unless
	 * told not to, and a page on stale scripts ignores that flag, so the Session is expired too.
	 * The order is settled only after that: when the Session cannot be expired the request fails
	 * with the order still pending and the cart intact, so the retry resumes the same order.
	 *
	 * @dataProvider provide_checkout_session_retries_for_order_with_earlier_intent
	 *
	 * @param int $expected_lookups Cancellation-helper intent reads before the paid check.
	 * @param int $expected_cancels Cancellation requests before the paid check.
	 * @param array $scenario Context, ownership, and cancellation response overrides.
	 * @param string|null $intent_status       Status of the earlier PaymentIntent, or null when it cannot be retrieved.
	 * @param bool        $owns_session        Whether the current shopper owns a stored context for the Session.
	 * @param bool        $expire_succeeds     Whether Stripe confirms the Session as expired.
	 * @param string      $expected_result     Expected `result` of the checkout response.
	 * @param bool        $expect_already_paid Whether the response tells the browser not to confirm the Session.
	 * @param bool        $expect_linked       Whether the Session ends up linked to the order.
	 * @param string      $expected_status     Order status afterwards.
	 * @param array       $charge_flags        Extra fields on the earlier intent's charge, e.g. `refunded`.
	 * @param bool        $title_lookup_fails  Whether reading the charge for the payment method title throws.
	 * @param bool        $expect_settle_failure_note Whether the merchant is told the paid order could not be settled.
	 * @param bool        $cancel_succeeds Whether Stripe confirms cancellation of the earlier intent.
	 * @param bool        $same_session Whether the submitted Session is already linked to the order.
	 */
	public function test_process_payment_with_checkout_session_for_order_with_earlier_intent( int $expected_lookups, int $expected_cancels, ?string $intent_status, bool $owns_session, bool $expire_succeeds, string $expected_result, bool $expect_already_paid, bool $expect_linked, string $expected_status, array $charge_flags = [], bool $title_lookup_fails = false, bool $expect_settle_failure_note = false, bool $cancel_succeeds = true, bool $same_session = false, array $scenario = [] ) {
		$this->enable_checkout_sessions();
		wc_clear_notices();

		$session_id = 'cs_test_earlier_intent';

		$_POST['wc_stripe_checkout_session_id'] = $session_id;
		$_POST['payment_method']                = WC_Stripe_UPE_Payment_Gateway::ID;
		$_POST['wc-stripe-payment-method']      = WC_Stripe_UPE_Payment_Gateway::ID;

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		WC_Stripe_Order_Helper::get_instance()->add_payment_intent_to_order( 'pi_earlier_attempt', $order );

		// Core resets the title to the gateway's own each time it resumes a pending order.
		$order->set_payment_method_title( 'Stripe' );
		$order->save();

		if ( $same_session ) {
			WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $session_id );
			$order->save();
		}

		if ( $owns_session ) {
			$this->store_checkout_session_context_for_order( $session_id, $order, $scenario['context'] ?? [] );
		}

		$context_option = WC_Stripe_Database_Cache::CACHE_KEY_PREFIX . ( WC_Stripe_Mode::is_test() ? 'test_' : 'live_' )
			. WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Checkout_Session_Context::class, 'CONTEXT_CACHE_PREFIX', 'string' ) . md5( $session_id );
		if ( isset( $scenario['persisted_context']['order_id'] ) ) {
			$other_order                               = WC_Helper_Order::create_order();
			$scenario['persisted_context']['order_id'] = $other_order->get_id();
		}
		get_option( $context_option );

		list( $amount, , , $currency ) = $this->get_order_details( $order );

		$intent = null === $intent_status ? false : $this->array_to_object(
			array_merge(
				self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE,
				[
					'id'       => 'pi_earlier_attempt',
					'status'   => $intent_status,
					'amount'   => $amount,
					'currency' => $currency,
				]
			)
		);

		$intent_lookups  = 0;
		$cancel_calls    = 0;
		$session_lookups = 0;
		$this->mock_gateway->expects( $this->atLeastOnce() )->method( 'get_intent_from_order' )->willReturnCallback(
			function () use ( $intent, $expected_lookups, $expected_cancels, &$intent_lookups, &$cancel_calls ) {
				// The paid-intent check must follow the guard's lookup, which may observe a completed payment.
				$this->assertSame( $expected_lookups, $intent_lookups );
				$this->assertSame( $expected_cancels, $cancel_calls );
				return $intent;
			}
		);

		$charge = $this->array_to_object(
			array_merge(
				[
					'id'                     => 'ch_earlier_attempt',
					'captured'               => true,
					'status'                 => 'succeeded',
					'payment_method_details' => [ 'type' => WC_Stripe_Payment_Methods::CARD ],
				],
				$charge_flags
			)
		);

		$charge_lookups = 0;
		$this->mock_gateway
			->method( 'get_latest_charge_from_intent' )
			->willReturnCallback(
				function () use ( $charge, $title_lookup_fails, &$charge_lookups ) {
					++$charge_lookups;

					// The charge is read to rule out a reversed payment, then for the payment method
					// title, then to settle the order.
					if ( $title_lookup_fails && 2 === $charge_lookups ) {
						throw new WC_Stripe_Exception( 'charge lookup failed', 'Charge lookup failed.' );
					}

					return $charge;
				}
			);

		$this->mock_gateway->method( 'stripe_request' )->willReturnCallback(
			function ( $path, $params = null ) use ( $session_id, $intent, $cancel_succeeds, $scenario, $context_option, &$cancel_calls, &$intent_lookups, &$session_lookups ) {
				if ( 'checkout/sessions/' . $session_id === $path ) {
					++$session_lookups;
					if ( 1 === $session_lookups && array_key_exists( 'ownership', $scenario ) ) {
						if ( 'throws' === $scenario['ownership'] ) {
							throw new WC_Stripe_Exception( 'Session unavailable.' );
						}
						return $scenario['ownership'];
					}
					return (object) [
						'id'             => $session_id,
						'status'         => 'open',
						'payment_intent' => 'pi_earlier_attempt',
					];
				}
				if ( 'payment_intents/pi_earlier_attempt' === $path ) {
					++$intent_lookups;
					if ( ! empty( $scenario['initial_missing'] ) ) {
						return (object) [ 'error' => (object) [ 'code' => 'resource_missing' ] ];
					}
					if ( $intent_lookups > 1 && ! empty( $scenario['reread_unavailable'] ) ) {
						return null;
					}
					return $intent;
				}
				$this->assertSame( 'payment_intents/pi_earlier_attempt/cancel', $path );
				$this->assertSame( [], $params );
				++$cancel_calls;
				if ( isset( $scenario['cancel_status'] ) ) {
					$intent->status = $scenario['cancel_status'];
				}
				if ( ! empty( $scenario['remove_context'] ) ) {
					WC_Stripe_Checkout_Session_Context::delete_context( $session_id );
				}
				if ( array_key_exists( 'persisted_context', $scenario ) ) {
					global $wpdb;
					$stored = get_option( $context_option );
					if ( null === $scenario['persisted_context'] ) {
						$wpdb->delete( $wpdb->options, [ 'option_name' => $context_option ] );
					} else {
						$stored['data'] = array_merge( $stored['data'], $scenario['persisted_context'] );
						// Another request changes only persistence; this request still holds its preflight snapshot.
						$wpdb->update( $wpdb->options, [ 'option_value' => maybe_serialize( $stored ) ], [ 'option_name' => $context_option ] );
						if ( isset( $scenario['persisted_context']['order_id'] ) ) {
							$other_order = wc_get_order( $scenario['persisted_context']['order_id'] );
							WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $other_order, $session_id );
							$other_order->save();
						}
					}
				}
				if ( ! $cancel_succeeds ) {
					return (object) [ 'error' => (object) [ 'message' => 'Cancellation failed' ] ];
				}
				$intent->status = WC_Stripe_Intent_Status::CANCELED;
				return $intent;
			}
		);
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );

		$expire_requested = false;
		$pre_http_filter  = function ( $return_value, $parsed_args, $url ) use ( $session_id, $expire_succeeds, &$expire_requested ) {
			if ( WC_Stripe_API::ENDPOINT . 'checkout/sessions/' . $session_id . '/expire' !== $url ) {
				return $return_value;
			}

			$expire_requested = true;

			return [
				'response' => [
					'code'    => $expire_succeeds ? 200 : 400,
					'message' => $expire_succeeds ? 'OK' : 'Bad Request',
				],
				'body'     => wp_json_encode(
					$expire_succeeds
						? [
							'id'     => $session_id,
							'status' => 'expired',
						]
						: [ 'error' => [ 'message' => 'expire failed' ] ]
				),
			];
		};
		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );

		try {
			$result            = $this->mock_gateway->process_payment( $order->get_id() );
			$cart_is_empty     = WC()->cart->is_empty();
			$mismatch_detected = WC_Stripe_Checkout_Session_Context::was_amount_mismatch_detected();
			$remaining_context = WC_Stripe_Checkout_Session_Context::get_context( $session_id );
			$errors            = wc_get_notices( 'error' );
			if ( ! empty( $scenario['initial_missing'] ) ) {
				$this->assertFalse( $expire_requested );
			}
			if ( array_key_exists( 'persisted_context', $scenario ) ) {
				$lock_prefix = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Checkout_Session_Context::class, 'MUTATION_LOCK_OPTION_PREFIX', 'string' );
				$this->assertFalse( get_option( $lock_prefix . md5( $session_id ), false ) );
				$this->assertFalse( $expire_requested );
				$this->assertSame( $scenario['cancel_status'] ?? 'canceled', $intent->status );
				if ( isset( $scenario['persisted_context']['order_id'] ) ) {
					$this->assertSame( $scenario['persisted_context']['order_id'], $remaining_context['order_id'] );
					$this->assertSame( $session_id, WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( wc_get_order( $scenario['persisted_context']['order_id'] ) ) );
				}
			}
		} finally {
			remove_filter( 'pre_http_request', $pre_http_filter );
			WC_Stripe_Checkout_Session_Context::delete_context( $session_id );
			WC()->cart->empty_cart();
			$_POST = [];
			wc_clear_notices();
		}

		$processed_order = wc_get_order( $order->get_id() );
		$paid_method     = $this->mock_gateway->payment_methods[ $charge->payment_method_details->type ];

		$this->assertSame( $expected_lookups, $intent_lookups );
		$this->assertSame( $expected_cancels, $cancel_calls );
		if ( isset( $scenario['error'] ) ) {
			$this->assertStringContainsString( $scenario['error'], $errors[0]['notice'] );
		}
		if ( ! empty( $scenario['mismatch'] ) ) {
			$this->assertSame( ! $expect_already_paid, $mismatch_detected );
			if ( ! $expect_already_paid ) {
				$this->assertNull( $remaining_context );
			}
		}
		$this->assertSame( 'pi_earlier_attempt', $processed_order->get_meta( '_stripe_intent_id' ) );
		$this->assertSame( $expected_result, $result['result'] );
		$this->assertSame( $expect_already_paid ? 'yes' : null, $result['wc_stripe_checkout_session_already_paid'] ?? null );
		$this->assertSame( $expect_already_paid, $cart_is_empty );
		if ( $expect_already_paid ) {
			// No Session was used, so the shopper must not be sent through the Session return handler.
			$this->assertSame( self::MOCK_RETURN_URL, $result['redirect'] );
		}
		if ( $expect_already_paid ) {
			$this->assertTrue( $expire_requested );
		}
		$this->assertSame(
			$expect_linked ? $session_id : '',
			(string) WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( $processed_order )
		);
		$this->assertSame( $expected_status, $processed_order->get_status() );
		if ( $expect_already_paid ) {
			// The order must carry the title of the method that paid, as the normal return does,
			// unless the title could not be read, which must not fail the paid checkout.
			$this->assertSame(
				$title_lookup_fails ? 'Stripe' : $paid_method->get_title(),
				$processed_order->get_payment_method_title()
			);
		}

		$notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );

		if ( OrderStatus::PROCESSING === $expected_status && ! $title_lookup_fails ) {
			// Core writes this note, and sends the order emails, while the order is being settled,
			// so the title has to be in place by then.
			$this->assertContains( sprintf( 'Payment via %s (ch_earlier_attempt).', $paid_method->get_title() ), $notes );

			// A method other than cards is recorded under its own gateway ID, as the normal return does.
			$this->assertSame(
				$paid_method instanceof WC_Stripe_UPE_Payment_Method_CC ? WC_Stripe_UPE_Payment_Gateway::ID : $paid_method->id,
				$processed_order->get_payment_method()
			);
		}

		$settle_failure_notes = array_filter(
			$notes,
			function ( $note ) {
				return false !== strpos( $note, 'Stripe took the payment, but a step after the charge failed.' );
			}
		);
		$this->assertCount( $expect_settle_failure_note ? 1 : 0, $settle_failure_notes );
	}

	/**
	 * @return array
	 */
	public function provide_checkout_session_retries_for_order_with_earlier_intent(): array {
		return [
			'initial missing intent still blocks Session link'  => [ 1, 0, null, true, true, 'failure', false, false, OrderStatus::PENDING, [], false, false, true, false, [ 'initial_missing' => true ] ],
			'pending action canceled before linking'            => [ 1, 1, WC_Stripe_Intent_Status::REQUIRES_ACTION, true, true, 'success', false, true, OrderStatus::PENDING ],
			'unconfirmed intent canceled before link'           => [ 1, 1, WC_Stripe_Intent_Status::REQUIRES_CONFIRMATION, true, true, 'success', false, true, OrderStatus::PENDING ],
			'cancel failure prevents linking'                   => [ 2, 1, WC_Stripe_Intent_Status::REQUIRES_ACTION, true, true, 'failure', false, false, OrderStatus::PENDING, [], false, false, false ],
			'same session keeps its pending intent'             => [ 0, 0, WC_Stripe_Intent_Status::REQUIRES_ACTION, true, true, 'success', false, true, OrderStatus::PENDING, [], false, false, true, true ],
			'succeeded intent settles the order'                => [ 1, 0, WC_Stripe_Intent_Status::SUCCEEDED, true, true, 'success', true, false, OrderStatus::PROCESSING ],
			'processing intent is left to its webhook'          => [ 1, 0, WC_Stripe_Intent_Status::PROCESSING, true, true, 'success', true, false, OrderStatus::PENDING ],
			'declined intent does not block the retry'          => [ 1, 0, WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD, true, true, 'success', false, true, OrderStatus::PENDING ],
			'intent cannot be retrieved'                        => [ 1, 0, null, true, true, 'failure', false, false, OrderStatus::PENDING ],
			'paid, but Session is not the shopper\'s'           => [ 0, 0, WC_Stripe_Intent_Status::SUCCEEDED, false, true, 'failure', false, false, OrderStatus::PENDING ],
			'paid, but Session cannot be expired'               => [ 1, 0, WC_Stripe_Intent_Status::SUCCEEDED, true, false, 'failure', false, false, OrderStatus::PENDING ],
			'refunded charge does not block the retry'          => [ 1, 0, WC_Stripe_Intent_Status::SUCCEEDED, true, true, 'success', false, true, OrderStatus::PENDING, [ 'refunded' => true ] ],
			'disputed charge does not block the retry'          => [ 1, 0, WC_Stripe_Intent_Status::SUCCEEDED, true, true, 'success', false, true, OrderStatus::PENDING, [ 'disputed' => true ] ],
			'settled, but the title cannot be read'             => [ 1, 0, WC_Stripe_Intent_Status::SUCCEEDED, true, true, 'success', true, false, OrderStatus::PROCESSING, [], true ],
			// Settling only acts on an order whose payment method is the gateway's own, so the
			// method's own ID must not be on the order before it is settled.
			'non-card method also settles the order'            => [ 1, 0, WC_Stripe_Intent_Status::SUCCEEDED, true, true, 'success', true, false, OrderStatus::PROCESSING, [ 'payment_method_details' => [ 'type' => WC_Stripe_Payment_Methods::CASHAPP_PAY ] ] ],
			// Stripe already took the payment, so an error here would invite the shopper to pay again.
			'paid, but the order cannot be settled'             => [
				1,
				0,
				WC_Stripe_Intent_Status::SUCCEEDED,
				true,
				true,
				'success',
				true,
				false,
				OrderStatus::PENDING,
				[
					'captured' => false,
					'status'   => 'failed',
				],
				false,
				true,
			],
			'payment wins cancellation race'                    => [ 2, 1, 'requires_action', true, true, 'success', true, false, OrderStatus::PROCESSING, [], false, false, false, false, [ 'cancel_status' => 'succeeded' ] ],
			'cancellation succeeds despite error'               => [ 2, 1, 'requires_action', true, true, 'success', false, true, OrderStatus::PENDING, [], false, false, false, false, [ 'cancel_status' => 'canceled' ] ],
			'same session intent cannot be retrieved'           => [ 0, 0, null, true, true, 'failure', false, true, OrderStatus::PENDING, [], false, false, true, true, [] ],
			'same session legacy explicit null'                 => [
				1,
				1,
				'requires_action',
				true,
				true,
				'success',
				false,
				true,
				OrderStatus::PENDING,
				[],
				false,
				false,
				true,
				true,
				[
					'ownership' => (object) [
						'id'             => 'cs_test_earlier_intent',
						'payment_intent' => null,
					],
				],
			],
			'same session legacy different intent'              => [
				1,
				1,
				'requires_action',
				true,
				true,
				'success',
				false,
				true,
				OrderStatus::PENDING,
				[],
				false,
				false,
				true,
				true,
				[
					'ownership' => (object) [
						'id'             => 'cs_test_earlier_intent',
						'payment_intent' => 'pi_other',
					],
				],
			],
			'same session legacy cancel fails'                  => [
				2,
				1,
				'requires_action',
				true,
				true,
				'failure',
				false,
				true,
				OrderStatus::PENDING,
				[],
				false,
				false,
				false,
				true,
				[
					'ownership' => (object) [
						'id'             => 'cs_test_earlier_intent',
						'payment_intent' => null,
					],
				],
			],
			'unknown ownership throws'                          => [ 0, 0, 'requires_action', true, true, 'failure', false, true, OrderStatus::PENDING, [], false, false, true, true, [ 'ownership' => 'throws' ] ],
			'unknown ownership null'                            => [ 0, 0, 'requires_action', true, true, 'failure', false, true, OrderStatus::PENDING, [], false, false, true, true, [ 'ownership' => null ] ],
			'unknown ownership missing property'                => [ 0, 0, 'requires_action', true, true, 'failure', false, true, OrderStatus::PENDING, [], false, false, true, true, [ 'ownership' => (object) [ 'id' => 'cs_test_earlier_intent' ] ] ],
			'unknown ownership error'                           => [
				0,
				0,
				'requires_action',
				true,
				true,
				'failure',
				false,
				true,
				OrderStatus::PENDING,
				[],
				false,
				false,
				true,
				true,
				[
					'ownership' => (object) [
						'id'             => 'cs_test_earlier_intent',
						'error'          => (object) [],
						'payment_intent' => null,
					],
				],
			],
			'unknown ownership empty'                           => [
				0,
				0,
				'requires_action',
				true,
				true,
				'failure',
				false,
				true,
				OrderStatus::PENDING,
				[],
				false,
				false,
				true,
				true,
				[
					'ownership' => (object) [
						'id'             => 'cs_test_earlier_intent',
						'payment_intent' => '',
					],
				],
			],
			'unknown ownership malformed'                       => [
				0,
				0,
				'requires_action',
				true,
				true,
				'failure',
				false,
				true,
				OrderStatus::PENDING,
				[],
				false,
				false,
				true,
				true,
				[
					'ownership' => (object) [
						'id'             => 'cs_test_earlier_intent',
						'payment_intent' => 'seti_other',
					],
				],
			],
			'unknown ownership non-string'                      => [
				0,
				0,
				'requires_action',
				true,
				true,
				'failure',
				false,
				true,
				OrderStatus::PENDING,
				[],
				false,
				false,
				true,
				true,
				[
					'ownership' => (object) [
						'id'             => 'cs_test_earlier_intent',
						'payment_intent' => 123,
					],
				],
			],
			'unknown ownership still reconciles payment'        => [ 0, 0, 'succeeded', true, true, 'success', true, true, OrderStatus::PROCESSING, [], false, false, true, true, [ 'ownership' => null ] ],
			'missing replacement context preserves intent'      => [ 0, 0, 'requires_action', false, true, 'failure', false, false, OrderStatus::PENDING, [], false, false, true, false, [ 'error' => 'Please refresh the page' ] ],
			'invalid replacement foreign owner'                 => [
				0,
				0,
				'requires_action',
				true,
				true,
				'failure',
				false,
				false,
				OrderStatus::PENDING,
				[],
				false,
				false,
				true,
				false,
				[
					'context' => [ 'owner_key' => 'session:other' ],
					'error'   => 'Please refresh the page',
				],
			],
			'invalid replacement foreign order'                 => [
				0,
				0,
				'requires_action',
				true,
				true,
				'failure',
				false,
				false,
				OrderStatus::PENDING,
				[],
				false,
				false,
				true,
				false,
				[
					'context' => [ 'order_id' => 999999 ],
					'error'   => 'Please refresh the page',
				],
			],
			'invalid replacement amount mismatch'               => [
				0,
				0,
				'requires_action',
				true,
				true,
				'failure',
				false,
				false,
				OrderStatus::PENDING,
				[],
				false,
				false,
				true,
				false,
				[
					'context'  => [ 'amount' => 1 ],
					'error'    => 'amount no longer matches',
					'mismatch' => true,
				],
			],
			'invalid replacement currency mismatch'             => [
				0,
				0,
				'requires_action',
				true,
				true,
				'failure',
				false,
				false,
				OrderStatus::PENDING,
				[],
				false,
				false,
				true,
				false,
				[
					'context'  => [ 'currency' => 'xyz' ],
					'error'    => 'amount no longer matches',
					'mismatch' => true,
				],
			],
			'paid intent with changed Session amount'           => [
				0,
				0,
				'succeeded',
				true,
				true,
				'success',
				true,
				false,
				OrderStatus::PROCESSING,
				[],
				false,
				false,
				true,
				false,
				[
					'context'  => [ 'amount' => 1 ],
					'mismatch' => true,
				],
			],
			'persisted Session amount changed'                  => [
				1,
				1,
				'requires_action',
				true,
				true,
				'failure',
				false,
				false,
				OrderStatus::PENDING,
				[],
				false,
				false,
				true,
				false,
				[
					'persisted_context' => [ 'amount' => 1 ],
					'mismatch'          => true,
				],
			],
			'persisted Session currency changed'                => [
				1,
				1,
				'requires_action',
				true,
				true,
				'failure',
				false,
				false,
				OrderStatus::PENDING,
				[],
				false,
				false,
				true,
				false,
				[
					'persisted_context' => [ 'currency' => 'xyz' ],
					'mismatch'          => true,
				],
			],
			'persisted Session owner changed'                   => [
				1,
				1,
				'requires_action',
				true,
				true,
				'failure',
				false,
				false,
				OrderStatus::PENDING,
				[],
				false,
				false,
				true,
				false,
				[
					'persisted_context' => [
						'owner_key'  => 'other',
						'owner_keys' => [ 'other' ],
					],
				],
			],
			'persisted Session linked elsewhere'                => [ 1, 1, 'requires_action', true, true, 'failure', false, false, OrderStatus::PENDING, [], false, false, true, false, [ 'persisted_context' => [ 'order_id' => -1 ] ] ],
			'persisted Session deleted'                         => [ 1, 1, 'requires_action', true, true, 'failure', false, false, OrderStatus::PENDING, [], false, false, true, false, [ 'persisted_context' => null ] ],
			'paid intent cannot expire reassigned Session'      => [
				2,
				1,
				'requires_action',
				true,
				true,
				'failure',
				false,
				false,
				OrderStatus::PENDING,
				[],
				false,
				false,
				false,
				false,
				[
					'persisted_context' => [ 'order_id' => -1 ],
					'cancel_status'     => 'succeeded',
				],
			],
			'final validation rejects changed context'          => [ 1, 1, 'requires_action', true, true, 'failure', false, false, OrderStatus::PENDING, [], false, false, true, false, [ 'remove_context' => true ] ],
			'payment processes during cancellation'             => [ 2, 1, 'requires_action', true, true, 'success', true, false, OrderStatus::PENDING, [], false, false, false, false, [ 'cancel_status' => 'processing' ] ],
			'payment authorized during cancellation'            => [ 2, 1, 'requires_action', true, true, 'success', true, false, OrderStatus::ON_HOLD, [ 'captured' => false ], false, false, false, false, [ 'cancel_status' => 'requires_capture' ] ],
			'unreadable cancellation result blocks replacement' => [ 2, 1, 'requires_action', true, true, 'failure', false, false, OrderStatus::PENDING, [], false, false, false, false, [ 'reread_unavailable' => true ] ],
			'blocked cancellation still reconciles paid intent' => [
				2,
				1,
				'requires_action',
				true,
				true,
				'success',
				true,
				false,
				OrderStatus::PROCESSING,
				[],
				false,
				false,
				false,
				false,
				[
					'reread_unavailable' => true,
					'cancel_status'      => 'succeeded',
				],
			],

		];
	}

	/**
	 * An order that is already settled is not resumed by the next submission, so when its submitted
	 * Checkout Session cannot be expired the cart must go: left in place, it would create a new
	 * order and pay through the Session that is still open.
	 */
	public function test_process_payment_with_checkout_session_empties_cart_when_settled_order_session_stays_open() {
		$this->enable_checkout_sessions();
		wc_clear_notices();

		$session_id = 'cs_test_settled_order_open_session';

		$_POST['wc_stripe_checkout_session_id'] = $session_id;
		$_POST['payment_method']                = WC_Stripe_UPE_Payment_Gateway::ID;
		$_POST['wc-stripe-payment-method']      = WC_Stripe_UPE_Payment_Gateway::ID;

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();

		$this->store_checkout_session_context_for_order( $session_id, $order );
		// An open Session with no expire response mocked: the expire request fails.
		$this->mock_checkout_session_retrieval( $session_id, 'open' );
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );

		try {
			$result        = $this->mock_gateway->process_payment( $order->get_id() );
			$cart_is_empty = WC()->cart->is_empty();
		} finally {
			WC_Stripe_Checkout_Session_Context::delete_context( $session_id );
			WC()->cart->empty_cart();
			$_POST = [];
			wc_clear_notices();
		}

		$this->assertSame( 'failure', $result['result'] );
		$this->assertTrue( $cart_is_empty );
	}

	/**
	 * A saved token must win over a `wc_stripe_checkout_session_id` left in the classic checkout form
	 * by a previous Adaptive Pricing attempt. Checkout Sessions are confirmed client-side and the
	 * saved-token path never reaches that code, so routing there returns success for an uncharged order.
	 *
	 * @dataProvider provide_saved_payment_retry_checkout_session_states
	 *
	 * @param string $session_status The status returned by the Checkout Session retrieval.
	 * @param bool   $should_expire  Whether the open Session should be expired.
	 */
	public function test_process_payment_with_saved_token_ignores_submitted_checkout_session_id( string $session_status, bool $should_expire ) {
		$session_id = 'cs_test_saved_token_retry';
		$token      = $this->set_postvars_for_saved_payment_method();

		$_POST['wc_stripe_checkout_session_id'] = $session_id;

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $session_id );
		$order->save();
		$this->store_checkout_session_context_for_order( $session_id, $order, [ 'order_id' => $order->get_id() ] );

		$this->mock_gateway->method( 'stripe_request' )->willReturnCallback(
			function ( $path ) use ( $session_id, $session_status ) {
				if ( 'checkout/sessions/' . $session_id === $path ) {
					return (object) [
						'id'     => $session_id,
						'status' => $session_status,
					];
				}

				return null;
			}
		);

		$session_expired = false;
		$pre_http_filter = function ( $return_value, $parsed_args, $url ) use ( $session_id, $should_expire, &$session_expired ) {
			if ( WC_Stripe_API::ENDPOINT . 'checkout/sessions/' . $session_id . '/expire' !== $url ) {
				return $return_value;
			}

			$session_expired = true;
			if ( ! $should_expire ) {
				return $return_value;
			}

			return [
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'body'     => wp_json_encode(
					[
						'id'     => $session_id,
						'status' => 'expired',
					]
				),
			];
		};
		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );

		list( $amount ) = $this->get_order_details( $order );

		$payment_intent_mock = (object) array_merge(
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE,
			[
				'id'             => 'pi_mock',
				'amount'         => $amount,
				'payment_method' => $token->get_token(),
				'charges'        => (object) [
					'data' => [
						(object) [
							'id'       => 'ch_mock',
							'captured' => true,
							'status'   => 'succeeded',
						],
					],
				],
			]
		);

		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $payment_intent_mock );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( 'cus_mock' );

		$this->mock_gateway
			->method( 'get_latest_charge_from_intent' )
			->willReturn(
				$this->array_to_object(
					[
						'id'                     => 'ch_mock',
						'captured'               => true,
						'status'                 => 'succeeded',
						'payment_method_details' => $payment_intent_mock,
					]
				)
			);

		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_filter );
			WC_Stripe_Checkout_Session_Context::delete_context( $session_id );
			$_POST = [];
		}

		$this->assertSame( 'success', $result['result'] );
		$this->assertStringNotContainsString( 'wc_stripe_cs', (string) $result['redirect'] );
		$this->assertSame( $should_expire, $session_expired );
		$this->assertEmpty( WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( wc_get_order( $order->get_id() ) ) );
		$this->assertFalse( WC_Stripe_Helper::get_order_by_checkout_session_id( $session_id ) );
		$this->assertNull( WC_Stripe_Checkout_Session_Context::get_context( $session_id ) );
	}

	/**
	 * @return array<string,array{string,bool}>
	 */
	public function provide_saved_payment_retry_checkout_session_states(): array {
		return [
			'open Session is expired before retry' => [ 'open', true ],
			'already expired Session is unlinked'  => [ 'expired', false ],
		];
	}

	/**
	 * A saved-payment retry must fail closed if its existing Checkout Session cannot be retired.
	 *
	 * @dataProvider provide_unretireable_checkout_session_states
	 *
	 * @param string|null $session_status    The status returned by Session retrieval.
	 * @param string|null $expiration_status The status returned by Session expiration.
	 * @param bool        $retrieval_error   Whether Session retrieval throws.
	 */
	public function test_saved_payment_retry_fails_closed_when_checkout_session_cannot_be_retired( ?string $session_status, ?string $expiration_status, bool $retrieval_error ) {
		$session_id = 'cs_test_saved_token_retry_failure';
		$this->set_postvars_for_saved_payment_method();
		$_POST['wc_stripe_checkout_session_id'] = $session_id;

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $session_id );
		$order->save();
		$this->store_checkout_session_context_for_order( $session_id, $order, [ 'order_id' => $order->get_id() ] );

		$this->mock_gateway->method( 'stripe_request' )->willReturnCallback(
			function ( $path ) use ( $session_id, $session_status, $retrieval_error ) {
				if ( 'checkout/sessions/' . $session_id !== $path ) {
					return null;
				}

				if ( $retrieval_error ) {
					throw new WC_Stripe_Exception( 'retrieve failed' );
				}

				return (object) [
					'id'     => $session_id,
					'status' => $session_status,
				];
			}
		);

		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'create_and_confirm_payment_intent' );

		$pre_http_filter = function ( $return_value, $parsed_args, $url ) use ( $session_id, $expiration_status ) {
			if ( WC_Stripe_API::ENDPOINT . 'checkout/sessions/' . $session_id . '/expire' !== $url ) {
				return $return_value;
			}

			if ( null === $expiration_status ) {
				return [
					'response' => [
						'code'    => 400,
						'message' => 'Bad Request',
					],
					'body'     => wp_json_encode( [ 'error' => [ 'message' => 'expire failed' ] ] ),
				];
			}

			return [
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'body'     => wp_json_encode(
					[
						'id'     => $session_id,
						'status' => $expiration_status,
					]
				),
			];
		};
		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );

		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} catch ( WC_Stripe_Exception $e ) {
			$this->fail( 'The retirement failure should be returned as a standard payment failure.' );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_filter );
		}

		$this->assertSame( 'failure', $result['result'] );
		$this->assert_checkout_session_failure_notice(
			sprintf(
				'There was an error processing the payment: %s',
				WC_Stripe_Checkout_Session_Context::get_unavailable_message()
			)
		);

		$processed_order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::PENDING, $processed_order->get_status() );
		$this->assertSame( $session_id, WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( $processed_order ) );
		$this->assertIsArray( WC_Stripe_Checkout_Session_Context::get_context( $session_id ) );

		wc_clear_notices();
		WC_Stripe_Checkout_Session_Context::delete_context( $session_id );
		$_POST = [];
	}

	/**
	 * @return array<string,array{string|null,string|null,bool}>
	 */
	public function provide_unretireable_checkout_session_states(): array {
		return [
			'malformed Session'       => [ null, null, false ],
			'retrieval failure'       => [ null, null, true ],
			'expiration failure'      => [ 'open', null, false ],
			'expiration wrong status' => [ 'open', 'complete', false ],
		];
	}

	/**
	 * Sets up an order whose earlier Checkout Session is stored on it, and the $_POST vars for the next attempt.
	 *
	 * @param string $attempt        One of 'new_card', 'saved_card' or 'checkout_session'.
	 * @param string $old_session_id The Checkout Session stored on the order.
	 * @param string $new_session_id The Checkout Session submitted by a 'checkout_session' attempt.
	 * @return WC_Order
	 */
	private function create_order_with_earlier_checkout_session( string $attempt, string $old_session_id, string $new_session_id ): WC_Order {
		$this->enable_checkout_sessions();

		if ( 'saved_card' === $attempt ) {
			$this->set_postvars_for_saved_payment_method();
		} else {
			$_POST = [
				'payment_method'           => WC_Stripe_UPE_Payment_Gateway::ID,
				'wc-stripe-payment-method' => 'new_card' === $attempt ? 'pm_mock' : WC_Stripe_UPE_Payment_Gateway::ID,
			];
		}

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $old_session_id );
		$order->save();
		$this->store_checkout_session_context_for_order( $old_session_id, $order, [ 'order_id' => $order->get_id() ] );

		if ( 'checkout_session' === $attempt ) {
			$_POST['wc_stripe_checkout_session_id'] = $new_session_id;
			$this->store_checkout_session_context_for_order( $new_session_id, $order );
		}

		return $order;
	}

	/**
	 * Session-owned payments must keep retirement's notice; failed standalone cancellation must not retire the Session.
	 *
	 * @dataProvider provide_stored_session_intent_retries
	 * @param bool $owned Whether the stored Session owns the order's intent.
	 * @param bool $cancel_succeeds Whether standalone cancellation succeeds.
	 */
	public function test_checkout_session_retry_respects_stored_intent_ownership( bool $owned, bool $cancel_succeeds ): void {
		$old_session = 'cs_test_earlier';
		$new_session = 'cs_test_retry';
		$order       = $this->create_order_with_earlier_checkout_session( 'checkout_session', $old_session, $new_session );
		$intent_id   = $owned ? 'pi_earlier' : 'pi_legacy';
		WC_Stripe_Order_Helper::get_instance()->add_payment_intent_to_order( $intent_id, $order );
		$intent           = (object) [
			'id'     => $intent_id,
			'object' => 'payment_intent',
			'status' => 'requires_action',
		];
		$expected_before  = $owned ? 0 : ( $cancel_succeeds ? 1 : 2 );
		$expected_cancels = $owned ? 0 : 1;
		$before           = 0;
		$after            = 0;
		$cancels          = 0;
		$session_reads    = 0;
		$paid_checked     = false;
		$this->mock_gateway->method( 'get_intent_from_order' )->willReturnCallback(
			function () use ( $intent, $expected_before, $expected_cancels, &$before, &$cancels, &$paid_checked ) {
				$this->assertSame( $expected_before, $before );
				$this->assertSame( $expected_cancels, $cancels );
				$paid_checked = true;
				return $intent;
			}
		);
		$this->mock_gateway->method( 'stripe_request' )->willReturnCallback(
			function ( $path ) use ( $old_session, $owned, $cancel_succeeds, $intent_id, $intent, &$before, &$after, &$cancels, &$session_reads, &$paid_checked ) {
				if ( 'checkout/sessions/' . $old_session === $path ) {
					++$session_reads;
					return (object) [
						'id'             => $old_session,
						'status'         => $owned ? 'complete' : 'open',
						'payment_status' => 'unpaid',
						'payment_intent' => 'pi_earlier',
					];
				}
				if ( 'payment_intents/' . $intent_id === $path ) {
					if ( $paid_checked ) {
						++$after;
					} else {
						++$before;
					}
					return $intent;
				}
				$this->assertSame( 'payment_intents/' . $intent_id . '/cancel', $path );
				++$cancels;
				if ( ! $cancel_succeeds ) {
					return (object) [ 'error' => (object) [ 'message' => 'Cancel failed' ] ];
				}
				$intent->status = 'canceled';
				return $intent;
			}
		);
		$expires = 0;
		$filter  = function ( $result, $args, $url ) use ( $old_session, &$expires ) {
			if ( WC_Stripe_API::ENDPOINT . 'checkout/sessions/' . $old_session . '/expire' !== $url ) {
				return $result;
			}
			++$expires;
			return [
				'response' => [ 'code' => 200 ],
				'body'     => wp_json_encode(
					[
						'id'     => $old_session,
						'status' => 'expired',
					]
				),
			];
		};
		add_filter( 'pre_http_request', $filter, 10, 3 );
		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			remove_filter( 'pre_http_request', $filter );
			WC_Stripe_Checkout_Session_Context::delete_context( $old_session );
			WC_Stripe_Checkout_Session_Context::delete_context( $new_session );
			$_POST = [];
		}
		$proceed = ! $owned && $cancel_succeeds;
		$this->assertTrue( $paid_checked );
		$this->assertSame( $expected_before, $before );
		$this->assertSame( $owned ? 1 : 0, $after );
		$this->assertSame( $expected_cancels, $cancels );
		$this->assertSame( $owned || $proceed ? 2 : 1, $session_reads );
		$this->assertSame( $proceed ? 1 : 0, $expires );
		$this->assertSame( $proceed ? 'success' : 'failure', $result['result'] );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( $proceed ? $new_session : $old_session, WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( $order ) );
		if ( $owned ) {
			$this->assertStringContainsString( 'already being processed', wc_get_notices( 'notice' )[0]['notice'] );
			$notes = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );
			$this->assertNotEmpty(
				array_filter(
					$notes,
					static function ( $note ) {
						return false !== strpos( $note, 'still processing or already paid' );
					}
				)
			);
		}
	}

	public function provide_stored_session_intent_retries(): array {
		return [
			'Session owns pending intent' => [ true, true ],
			'legacy intent canceled'      => [ false, true ],
			'legacy cancel failed'        => [ false, false ],
		];
	}

	/**
	 * Mocks Stripe's answers for the earlier Checkout Session and its PaymentIntent.
	 *
	 * @param string      $session_id     The earlier Checkout Session ID.
	 * @param string      $session_status The session status, or 'missing' when Stripe doesn't know the session.
	 * @param string      $payment_status The session payment status.
	 * @param string|null $intent_status  The PaymentIntent status, or null when retrieving it fails.
	 * @return ArrayObject One entry per request for the earlier session.
	 */
	private function mock_earlier_checkout_session( string $session_id, string $session_status, string $payment_status, ?string $intent_status ): ArrayObject {
		$session_requests = new ArrayObject();
		$this->mock_gateway->method( 'stripe_request' )->willReturnCallback(
			function ( $path ) use ( $session_id, $session_status, $payment_status, $intent_status, $session_requests ) {
				if ( 'checkout/sessions/' . $session_id === $path ) {
					$session_requests[] = $path;
				}

				if ( 'checkout/sessions/' . $session_id === $path && 'missing' === $session_status ) {
					return (object) [ 'error' => (object) [ 'code' => 'resource_missing' ] ];
				}

				if ( 'checkout/sessions/' . $session_id === $path ) {
					return (object) [
						'id'             => $session_id,
						'status'         => $session_status,
						'payment_status' => $payment_status,
						'payment_intent' => 'pi_earlier',
					];
				}

				if ( 'payment_intents/pi_earlier' === $path ) {
					if ( null === $intent_status ) {
						throw new WC_Stripe_Exception( 'retrieve failed' );
					}

					return (object) [
						'id'     => 'pi_earlier',
						'status' => $intent_status,
					];
				}

				return null;
			}
		);

		return $session_requests;
	}

	/**
	 * A completed Checkout Session whose payment may still succeed must block any new payment for the order.
	 * Otherwise the new attempt replaces the stored session ID, the earlier payment can no longer be
	 * matched to the order, and the customer is charged twice.
	 *
	 * @dataProvider provide_blocked_retries_after_completed_checkout_session
	 *
	 * @param string      $attempt        The kind of new payment attempt.
	 * @param string      $payment_status The earlier session's payment status.
	 * @param string|null $intent_status  The earlier PaymentIntent status, or null when retrieving it fails.
	 */
	public function test_new_payment_is_blocked_while_earlier_checkout_session_may_be_paid( string $attempt, string $payment_status, ?string $intent_status ) {
		$old_session_id   = 'cs_test_earlier';
		$new_session_id   = 'cs_test_retry';
		$order            = $this->create_order_with_earlier_checkout_session( $attempt, $old_session_id, $new_session_id );
		$session_requests = $this->mock_earlier_checkout_session( $old_session_id, 'complete', $payment_status, $intent_status );

		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'create_and_confirm_payment_intent' );

		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			WC_Stripe_Checkout_Session_Context::delete_context( $old_session_id );
			WC_Stripe_Checkout_Session_Context::delete_context( $new_session_id );
			$_POST = [];
		}

		$notices = wc_get_notices( 'notice' );
		$errors  = wc_get_notices( 'error' );
		wc_clear_notices();

		$this->assertSame( 'failure', $result['result'] );
		$this->assertEmpty( $errors );
		$this->assertCount( 1, $notices );
		$this->assertStringStartsWith( 'A payment for this order is already being processed', $notices[0]['notice'] );

		$processed_order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::PENDING, $processed_order->get_status() );
		$this->assertSame( $old_session_id, WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( $processed_order ) );

		// Debug logs are often off, so the order note is how the merchant learns why the attempt didn't charge.
		$notes = wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$this->assertSame(
			'Stripe: a new payment attempt was blocked because the payment for Checkout Session cs_test_earlier is still processing or already paid. The customer was not charged again.',
			$notes[0]->content
		);
		$this->assertCount( 1, $session_requests, 'The earlier session must be retrieved from Stripe only once.' );
	}

	/**
	 * @return array<string,array{string,string,string|null}>
	 */
	public function provide_blocked_retries_after_completed_checkout_session(): array {
		return [
			'new card, earlier payment processing'    => [ 'new_card', 'unpaid', 'processing' ],
			'saved card, earlier payment processing'  => [ 'saved_card', 'unpaid', 'processing' ],
			'new session, earlier payment processing' => [ 'checkout_session', 'unpaid', 'processing' ],
			'new card, earlier payment needs action'  => [ 'new_card', 'unpaid', 'requires_action' ],
			'saved card, earlier payment uncaptured'  => [ 'saved_card', 'unpaid', 'requires_capture' ],
		];
	}

	/**
	 * A new payment attempt on an order whose earlier Checkout Session is already paid settles the order from
	 * that payment, instead of leaving it pending until the webhook or reconciliation arrives.
	 *
	 * @dataProvider provide_attempts_after_paid_checkout_session
	 *
	 * @param string $attempt  The kind of new payment attempt.
	 * @param string $scenario 'webhook_settled_first' when the webhook settles the order just before this request
	 *                         takes over, 'payment_callback_throws' when a payment-complete callback throws,
	 *                         'order_failed' when a later attempt left the order failed, or ''.
	 */
	public function test_new_payment_settles_order_paid_by_earlier_checkout_session( string $attempt, string $scenario ) {
		$order        = $this->create_order_with_earlier_checkout_session( $attempt, 'cs_test_earlier', 'cs_test_retry' );
		$expire_calls = $this->mock_paid_earlier_checkout_session( $order, $scenario );

		if ( 'order_failed' === $scenario ) {
			$order->set_status( OrderStatus::FAILED );
			$order->save();
		}

		// Stands in for another plugin's callback, which runs after the order is already marked paid.
		$throwing_callback = static function () {
			throw new Error( 'payment callback failed' );
		};
		if ( 'payment_callback_throws' === $scenario ) {
			add_action( 'woocommerce_payment_complete', $throwing_callback );
		}

		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'create_and_confirm_payment_intent' );

		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );

		try {
			$result        = $this->mock_gateway->process_payment( $order->get_id() );
			$cart_is_empty = WC()->cart->is_empty();
		} finally {
			WC()->cart->empty_cart();
			remove_action( 'woocommerce_payment_complete', $throwing_callback );
			remove_filter( 'pre_http_request', $this->paid_session_http_filter );
			WC_Stripe_Checkout_Session_Context::delete_context( 'cs_test_earlier' );
			WC_Stripe_Checkout_Session_Context::delete_context( 'cs_test_retry' );
			$_POST = [];
		}

		$notices = wc_get_notices();
		wc_clear_notices();

		$this->assertSame( 'success', $result['result'] );
		$this->assertEmpty( $notices );
		$this->assertStringContainsString( WC_Stripe_Duplicate_Payment_Prevention::REDIRECT_QUERY_ARG . '=1', $result['redirect'] );

		$settled_order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::PROCESSING, $settled_order->get_status() );
		$this->assertSame( 'ch_earlier', $settled_order->get_transaction_id() );

		// Settled here exactly once, so the note doesn't say "(via webhook)", and an order the webhook already
		// settled isn't settled again. A throwing payment callback stops the note, not the payment.
		$note_contents = wp_list_pluck( wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' );
		$charge_notes  = preg_grep( '/^Stripe charge complete \(Charge ID: ch_earlier\)$/', $note_contents );
		$settled_here  = in_array( $scenario, [ '', 'order_failed' ], true );
		$this->assertCount( $settled_here ? 1 : 0, $charge_notes );
		$this->assertEmpty( preg_grep( '/^Stripe: a new payment attempt was blocked/', $note_contents ) );

		// The checkout page confirms a submitted session after a success, so it must already be expired.
		if ( 'checkout_session' === $attempt ) {
			$this->assertSame( 'yes', $result['wc_stripe_checkout_session_already_paid'] ?? null );
			$this->assertSame( 1, $expire_calls->count() );
			$this->assertTrue( $cart_is_empty );
		}
	}

	/**
	 * @return array<string,array{string}>
	 */
	public function provide_attempts_after_paid_checkout_session(): array {
		return [
			'saved card'                          => [ 'saved_card', '' ],
			'new session'                         => [ 'checkout_session', '' ],
			'new session, webhook settled first'  => [ 'checkout_session', 'webhook_settled_first' ],
			'saved card, payment callback throws' => [ 'saved_card', 'payment_callback_throws' ],
			'new session, order failed'           => [ 'checkout_session', 'order_failed' ],
		];
	}

	/**
	 * When the earlier Checkout Session's payment can't settle the order here, the new attempt is still turned
	 * away without a charge and the order is left to the webhook and the merchant. In particular, the order
	 * must not be settled while the session the shopper just submitted can still take a payment.
	 *
	 * @dataProvider provide_paid_checkout_sessions_that_cannot_settle
	 *
	 * @param string $attempt         The kind of new payment attempt.
	 * @param string $problem         What stops settlement.
	 * @param string $expected_status The order status afterwards.
	 */
	public function test_new_payment_is_blocked_when_paid_earlier_checkout_session_cannot_settle_order( string $attempt, string $problem, string $expected_status ) {
		$order = $this->create_order_with_earlier_checkout_session( $attempt, 'cs_test_earlier', 'cs_test_retry' );
		$this->mock_paid_earlier_checkout_session( $order, $problem );
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );

		// A store that keeps pending orders away from automatic settlement.
		$status_filter = static function () {
			return [ OrderStatus::FAILED ];
		};
		if ( 'status_filter_excludes_pending' === $problem ) {
			add_filter( 'wc_stripe_allowed_payment_processing_statuses', $status_filter );
		}

		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'create_and_confirm_payment_intent' );

		try {
			$result        = $this->mock_gateway->process_payment( $order->get_id() );
			$cart_is_empty = WC()->cart->is_empty();
		} finally {
			remove_filter( 'wc_stripe_allowed_payment_processing_statuses', $status_filter );
			remove_filter( 'pre_http_request', $this->paid_session_http_filter );
			WC_Stripe_Checkout_Session_Context::delete_context( 'cs_test_earlier' );
			WC_Stripe_Checkout_Session_Context::delete_context( 'cs_test_retry' );
			WC()->cart->empty_cart();
			$_POST = [];
		}

		$notices = wc_get_notices( 'notice' );
		wc_clear_notices();

		$this->assertSame( 'failure', $result['result'] );
		$this->assertCount( 1, $notices );
		$this->assertStringStartsWith( 'A payment for this order is already being processed', $notices[0]['notice'] );

		$processed_order = wc_get_order( $order->get_id() );
		$is_paid         = OrderStatus::PROCESSING === $expected_status;
		$this->assertSame( $expected_status, $processed_order->get_status() );
		$this->assertSame( $is_paid ? 'ch_earlier' : '', $processed_order->get_transaction_id() );
		$this->assertSame( 'cs_test_earlier', WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( $processed_order ) );

		// A paid order isn't resumed by the next submission, so its cart must not stay payable through the
		// submitted session on a new order.
		$this->assertSame( $is_paid, $cart_is_empty );
	}

	/**
	 * @return array<string,array{string,string,string}>
	 */
	public function provide_paid_checkout_sessions_that_cannot_settle(): array {
		return [
			'amount does not match the order'                               => [ 'saved_card', 'amount_mismatch', OrderStatus::ON_HOLD ],
			'submitted session could not be expired'                        => [ 'checkout_session', 'submitted_session_open', OrderStatus::PENDING ],
			'webhook settled first, submitted session could not be expired' => [ 'checkout_session', 'webhook_settled_first,submitted_session_open', OrderStatus::PROCESSING ],
			'status filter excludes pending orders'                         => [ 'saved_card', 'status_filter_excludes_pending', OrderStatus::PENDING ],
		];
	}

	/**
	 * Mocks Stripe for an order whose earlier Checkout Session `cs_test_earlier` was paid, and whose new
	 * attempt may submit Checkout Session `cs_test_retry`, which is open.
	 *
	 * @param WC_Order $order   The order the earlier session paid.
	 * @param string   $problem A comma-separated mix of 'amount_mismatch', 'submitted_session_open' and
	 *                          'webhook_settled_first'. Anything else is a payment that settles the order.
	 * @return ArrayObject One entry per request to expire the submitted session.
	 */
	private function mock_paid_earlier_checkout_session( WC_Order $order, string $problem = '' ): ArrayObject {
		$currency = strtolower( $order->get_currency() );
		$amount   = WC_Stripe_Helper::get_stripe_amount( (float) $order->get_total(), $currency );
		$charge   = (object) [
			'id'                     => 'ch_earlier',
			'object'                 => 'charge',
			'payment_intent'         => 'pi_earlier',
			'amount'                 => $amount,
			'currency'               => $currency,
			'status'                 => 'succeeded',
			'captured'               => true,
			'paid'                   => true,
			'refunded'               => false,
			'amount_refunded'        => 0,
			'payment_method'         => 'pm_earlier',
			'payment_method_details' => (object) [
				'type' => 'card',
				'card' => (object) [
					'brand' => 'visa',
					'last4' => '4242',
				],
			],
		];
		$intent   = (object) [
			'id'              => 'pi_earlier',
			'object'          => 'payment_intent',
			'status'          => WC_Stripe_Intent_Status::SUCCEEDED,
			'amount'          => $amount,
			'amount_received' => $amount,
			'currency'        => $currency,
			'payment_method'  => (object) [
				'id'     => 'pm_earlier',
				'object' => 'payment_method',
				'type'   => 'card',
				'card'   => (object) [],
			],
			'latest_charge'   => $charge,
		];
		$session  = (object) [
			'id'             => 'cs_test_earlier',
			'object'         => 'checkout.session',
			'mode'           => 'payment',
			'status'         => 'complete',
			'payment_status' => 'paid',
			'payment_intent' => 'pi_earlier',
			'customer'       => null,
			'currency'       => $currency,
			'amount_total'   => 'amount_mismatch' === $problem ? $amount + 100 : $amount,
		];

		$this->mock_gateway->method( 'stripe_request' )->willReturnCallback(
			function ( $path ) use ( $session, $order, $problem ) {
				if ( 'checkout/sessions/cs_test_earlier' === $path ) {
					// The webhook can settle the order after this request read it, but before it takes the lock.
					if ( str_contains( $problem, 'webhook_settled_first' ) ) {
						wc_get_order( $order->get_id() )->payment_complete( 'ch_earlier' );
					}

					return clone $session;
				}

				if ( 'checkout/sessions/cs_test_retry' === $path ) {
					return (object) [
						'id'     => 'cs_test_retry',
						'status' => 'open',
					];
				}

				return null;
			}
		);

		$expire_calls    = new ArrayObject();
		$pre_http_filter = function ( $return_value, $parsed_args, $url ) use ( $problem, $expire_calls, $intent ) {
			if ( false === strpos( $url, 'api.stripe.com' ) ) {
				return $return_value;
			}

			// Settling fetches the session's PaymentIntent through WC_Stripe_API, not the gateway.
			if ( str_starts_with( $url, WC_Stripe_API::ENDPOINT . 'payment_intents/pi_earlier?' ) ) {
				return [
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'body'     => wp_json_encode( $intent ),
				];
			}

			if ( WC_Stripe_API::ENDPOINT . 'checkout/sessions/cs_test_retry/expire' === $url && ! str_contains( $problem, 'submitted_session_open' ) ) {
				$expire_calls[] = $url;
				return [
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'body'     => wp_json_encode(
						[
							'id'     => 'cs_test_retry',
							'status' => 'expired',
						]
					),
				];
			}

			// Anything else, including the expiry that fails, gets a Stripe error rather than a real request.
			return [
				'response' => [
					'code'    => 400,
					'message' => 'Bad Request',
				],
				'body'     => wp_json_encode( [ 'error' => [ 'message' => 'not mocked' ] ] ),
			];
		};
		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );
		$this->paid_session_http_filter = $pre_http_filter;

		return $expire_calls;
	}

	/**
	 * When Stripe can't tell whether the earlier payment failed, the new attempt is blocked with an error
	 * rather than the "already being processed" notice, which could mislead the shopper.
	 *
	 * @dataProvider provide_unknown_earlier_checkout_session_payments
	 *
	 * @param string $attempt        The kind of new payment attempt.
	 * @param mixed  $intent_response What Stripe returns for the earlier PaymentIntent, or 'throw'.
	 * @param string $intent_id      The PaymentIntent ID on the earlier session.
	 */
	public function test_new_payment_fails_closed_when_earlier_checkout_session_payment_is_unknown( string $attempt, $intent_response, string $intent_id ) {
		$old_session_id = 'cs_test_earlier';
		$new_session_id = 'cs_test_retry';
		$order          = $this->create_order_with_earlier_checkout_session( $attempt, $old_session_id, $new_session_id );

		$this->mock_gateway->method( 'stripe_request' )->willReturnCallback(
			function ( $path ) use ( $old_session_id, $intent_response, $intent_id ) {
				if ( 'checkout/sessions/' . $old_session_id === $path ) {
					return (object) [
						'id'             => $old_session_id,
						'status'         => 'complete',
						'payment_status' => 'unpaid',
						'payment_intent' => $intent_id,
					];
				}

				if ( 'payment_intents/pi_earlier' === $path && 'throw' === $intent_response ) {
					throw new WC_Stripe_Exception( 'retrieve failed' );
				}

				return 'payment_intents/pi_earlier' === $path ? $intent_response : null;
			}
		);

		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'create_and_confirm_payment_intent' );

		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			WC_Stripe_Checkout_Session_Context::delete_context( $old_session_id );
			WC_Stripe_Checkout_Session_Context::delete_context( $new_session_id );
			$_POST = [];
		}

		$notices = wc_get_notices( 'notice' );
		$errors  = wc_get_notices( 'error' );
		wc_clear_notices();

		$this->assertSame( 'failure', $result['result'] );
		$this->assertEmpty( $notices );
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( WC_Stripe_Checkout_Session_Context::get_unavailable_message(), $errors[0]['notice'] );

		$processed_order = wc_get_order( $order->get_id() );
		$this->assertSame( OrderStatus::PENDING, $processed_order->get_status() );
		$this->assertSame( $old_session_id, WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( $processed_order ) );
	}

	/**
	 * @return array<string,array{string,mixed,string}>
	 */
	public function provide_unknown_earlier_checkout_session_payments(): array {
		$stripe_error = (object) [ 'error' => (object) [ 'message' => 'No such payment_intent' ] ];

		return [
			'new card, intent request throws'      => [ 'new_card', 'throw', 'pi_earlier' ],
			'new card, intent request fails'       => [ 'new_card', new WP_Error( 'http_request_failed', 'timeout' ), 'pi_earlier' ],
			'saved card, Stripe returns an error'  => [ 'saved_card', $stripe_error, 'pi_earlier' ],
			'new session, Stripe returns an error' => [ 'checkout_session', $stripe_error, 'pi_earlier' ],
			'new session, session has no intent'   => [ 'checkout_session', null, '' ],
		];
	}

	/**
	 * A card retry may go ahead once the earlier session can no longer be paid, and it unlinks that session first.
	 * An open session is expired, a completed one counts only when its payment failed, and one that Stripe no
	 * longer knows (after switching modes or accounts) must not block the order for good.
	 *
	 * @dataProvider provide_card_retries_after_unpayable_checkout_session
	 *
	 * @param string $attempt        The kind of card retry.
	 * @param string $session_state  One of 'open', 'failed' or 'missing'.
	 */
	public function test_card_retry_replaces_earlier_checkout_session_that_cannot_be_paid( string $attempt, string $session_state ) {
		$old_session_id = 'cs_test_earlier';
		$order          = $this->create_order_with_earlier_checkout_session( $attempt, $old_session_id, '' );

		if ( 'failed' !== $session_state ) {
			$session_requests = $this->mock_earlier_checkout_session( $old_session_id, $session_state, 'unpaid', null );
		} else {
			$session_requests = $this->mock_earlier_checkout_session( $old_session_id, 'complete', 'unpaid', WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD );
		}

		$expire_requested = false;
		$pre_http_filter  = function ( $return_value, $parsed_args, $url ) use ( $old_session_id, &$expire_requested ) {
			if ( WC_Stripe_API::ENDPOINT . 'checkout/sessions/' . $old_session_id . '/expire' !== $url ) {
				return $return_value;
			}

			$expire_requested = true;
			return [
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'body'     => wp_json_encode(
					[
						'id'     => $old_session_id,
						'status' => 'expired',
					]
				),
			];
		};
		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );

		try {
			$this->mock_gateway->process_payment( $order->get_id() );
		} catch ( Exception $e ) {
			// The rest of the card flow is not mocked here; only the retirement decision matters.
			unset( $e );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_filter );
			$_POST = [];
		}

		$notices = wc_get_notices( 'notice' );
		$errors  = wc_get_notices( 'error' );
		wc_clear_notices();

		$this->assertEmpty( $notices, 'A retry after the earlier session can no longer be paid must not be turned away.' );
		foreach ( $errors as $error ) {
			$this->assertStringNotContainsString( WC_Stripe_Checkout_Session_Context::get_unavailable_message(), $error['notice'] );
		}
		$this->assertSame( 'open' === $session_state, $expire_requested );
		$this->assertCount( 1, $session_requests, 'The earlier session must be retrieved from Stripe only once.' );
		$this->assertSame( '', (string) WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( wc_get_order( $order->get_id() ) ) );
		$this->assertNull( WC_Stripe_Checkout_Session_Context::get_context( $old_session_id ) );
	}

	/**
	 * @return array<string,array{string,string}>
	 */
	public function provide_card_retries_after_unpayable_checkout_session(): array {
		return [
			'new card, earlier session open'      => [ 'new_card', 'open' ],
			'saved card, earlier session open'    => [ 'saved_card', 'open' ],
			'new card, earlier payment failed'    => [ 'new_card', 'failed' ],
			'saved card, earlier payment failed'  => [ 'saved_card', 'failed' ],
			'new card, earlier session missing'   => [ 'new_card', 'missing' ],
			'saved card, earlier session missing' => [ 'saved_card', 'missing' ],
		];
	}

	/**
	 * Expiring the earlier session makes Stripe send `checkout.session.expired`, often before it answers the
	 * expire request. That webhook must not cancel the order the new attempt is paying for: a payment through
	 * the new session would then land on a cancelled order, which its own webhook refuses to settle.
	 *
	 * The webhook runs inside the faked expire request, which is the earliest point Stripe can deliver it.
	 */
	public function test_expired_webhook_during_retirement_does_not_cancel_the_order() {
		// set_up() stubs the order payment lock for the whole class, but this race is decided by the real lock.
		// The next set_up() puts the stub back.
		WC_Stripe_Order_Helper::set_instance( null );

		$old_session_id = 'cs_test_earlier';
		$new_session_id = 'cs_test_retry';
		$order          = $this->create_order_with_earlier_checkout_session( 'checkout_session', $old_session_id, $new_session_id );
		$this->mock_earlier_checkout_session( $old_session_id, 'open', 'unpaid', null );

		$expired_event   = (object) [
			'type' => 'checkout.session.expired',
			'data' => (object) [ 'object' => (object) [ 'id' => $old_session_id ] ],
		];
		$pre_http_filter = function ( $return_value, $parsed_args, $url ) use ( $old_session_id, $expired_event ) {
			if ( WC_Stripe_API::ENDPOINT . 'checkout/sessions/' . $old_session_id . '/expire' !== $url ) {
				return $return_value;
			}

			( new WC_Stripe_Webhook_Handler() )->process_checkout_session_failure( $expired_event );

			return [
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'body'     => wp_json_encode(
					[
						'id'     => $old_session_id,
						'status' => 'expired',
					]
				),
			];
		};
		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );

		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_filter );
			WC_Stripe_Checkout_Session_Context::delete_context( $new_session_id );
			wc_clear_notices();
			$_POST = [];
		}

		$processed_order = wc_get_order( $order->get_id() );
		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( OrderStatus::PENDING, $processed_order->get_status() );
		$this->assertSame( $new_session_id, WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( $processed_order ) );
	}

	/**
	 * Only proof that the stored session can't take a payment on this store unlinks it. Any other Stripe
	 * error, or a live session Stripe can't find (test keys, or another live account), keeps it linked
	 * and blocks the new attempt.
	 *
	 * @dataProvider provide_earlier_checkout_sessions_not_proven_missing
	 *
	 * @param string $attempt        The kind of new payment attempt.
	 * @param string $old_session_id The Checkout Session stored on the order.
	 * @param string $error_code     The error code Stripe returns for that session, or '' for no answer at all (null).
	 * @param bool   $test_mode      Whether the store is in test mode.
	 */
	public function test_new_payment_keeps_earlier_checkout_session_not_proven_missing( string $attempt, string $old_session_id, string $error_code, bool $test_mode ) {
		$new_session_id = 'cs_test_retry';
		$order          = $this->create_order_with_earlier_checkout_session( $attempt, $old_session_id, $new_session_id );

		$settings             = WC_Stripe_Helper::get_stripe_settings();
		$settings['testmode'] = $test_mode ? 'yes' : 'no';
		WC_Stripe_Helper::update_main_stripe_settings( $settings );

		$session_requests = 0;
		$this->mock_gateway->method( 'stripe_request' )->willReturnCallback(
			function ( $path ) use ( $old_session_id, $error_code, &$session_requests ) {
				if ( 'checkout/sessions/' . $old_session_id !== $path ) {
					return null;
				}

				++$session_requests;
				return '' === $error_code ? null : (object) [ 'error' => (object) [ 'code' => $error_code ] ];
			}
		);

		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'create_and_confirm_payment_intent' );

		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			WC_Stripe_Checkout_Session_Context::delete_context( $old_session_id );
			WC_Stripe_Checkout_Session_Context::delete_context( $new_session_id );
			$_POST = [];
		}

		$errors = wc_get_notices( 'error' );
		wc_clear_notices();

		$this->assertSame( 'failure', $result['result'] );
		$this->assertCount( 1, $errors );
		$this->assertStringContainsString( WC_Stripe_Checkout_Session_Context::get_unavailable_message(), $errors[0]['notice'] );
		$this->assertSame( $old_session_id, WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( wc_get_order( $order->get_id() ) ) );
		// Each lookup can count against the invalid API key threshold, so an unclear answer must not trigger a second one.
		$this->assertSame( 1, $session_requests );
	}

	/**
	 * @return array<string,array{string,string,string,bool}>
	 */
	public function provide_earlier_checkout_sessions_not_proven_missing(): array {
		return [
			'new card, other Stripe error'           => [ 'new_card', 'cs_test_earlier', 'rate_limit', false ],
			'new session, other Stripe error'        => [ 'checkout_session', 'cs_test_earlier', 'rate_limit', false ],
			'saved card, live session in test mode'  => [ 'saved_card', 'cs_live_earlier', 'resource_missing', true ],
			'new session, live session in test mode' => [ 'checkout_session', 'cs_live_earlier', 'resource_missing', true ],
			'saved card, no answer from Stripe'      => [ 'saved_card', 'cs_test_earlier', '', false ],
			'new card, other live account'           => [ 'new_card', 'cs_live_earlier', 'resource_missing', false ],
		];
	}

	/**
	 * Resubmitting the session that is already stored on the order must not look it up, expire or unlink it.
	 */
	public function test_resubmitting_the_stored_checkout_session_skips_retirement() {
		$session_id = 'cs_test_same';
		$order      = $this->create_order_with_earlier_checkout_session( 'checkout_session', $session_id, $session_id );

		$requested_paths = [];
		$this->mock_gateway->method( 'stripe_request' )->willReturnCallback(
			function ( $path ) use ( &$requested_paths ) {
				$requested_paths[] = $path;
				return null;
			}
		);

		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			WC_Stripe_Checkout_Session_Context::delete_context( $session_id );
			wc_clear_notices();
			$_POST = [];
		}

		// Without a successful result, the assertions below would also pass for a submission rejected before retirement.
		$this->assertSame( 'success', $result['result'] );
		$this->assertNotContains( 'checkout/sessions/' . $session_id, $requested_paths );
		$this->assertSame( $session_id, WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( wc_get_order( $order->get_id() ) ) );
	}

	/**
	 * A new Checkout Session may replace the stored one once that one can no longer be paid: an open
	 * session is expired first, and a completed one is replaced only when its payment failed.
	 *
	 * @dataProvider provide_replaceable_earlier_checkout_sessions
	 *
	 * @param string      $session_status The earlier session's status.
	 * @param string|null $intent_status  The earlier PaymentIntent status.
	 * @param bool        $should_expire  Whether the earlier session must be expired.
	 */
	public function test_new_checkout_session_replaces_earlier_session_that_cannot_be_paid( string $session_status, ?string $intent_status, bool $should_expire ) {
		$old_session_id = 'cs_test_earlier';
		$new_session_id = 'cs_test_retry';
		$order          = $this->create_order_with_earlier_checkout_session( 'checkout_session', $old_session_id, $new_session_id );
		$this->mock_earlier_checkout_session( $old_session_id, $session_status, 'unpaid', $intent_status );

		$session_expired = false;
		$pre_http_filter = function ( $return_value, $parsed_args, $url ) use ( $old_session_id, &$session_expired ) {
			if ( WC_Stripe_API::ENDPOINT . 'checkout/sessions/' . $old_session_id . '/expire' !== $url ) {
				return $return_value;
			}

			$session_expired = true;
			return [
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'body'     => wp_json_encode(
					[
						'id'     => $old_session_id,
						'status' => 'expired',
					]
				),
			];
		};
		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );

		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_filter );
			WC_Stripe_Checkout_Session_Context::delete_context( $new_session_id );
			$_POST = [];
		}

		$this->assertSame( 'success', $result['result'] );
		$this->assertSame( $should_expire, $session_expired );
		$this->assertSame( $new_session_id, WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( wc_get_order( $order->get_id() ) ) );
		$this->assertNull( WC_Stripe_Checkout_Session_Context::get_context( $old_session_id ) );
	}

	/**
	 * @return array<string,array{string,string|null,bool}>
	 */
	public function provide_replaceable_earlier_checkout_sessions(): array {
		return [
			'open session is expired'                => [ 'open', null, true ],
			'completed session with failed payment'  => [ 'complete', WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD, false ],
			'completed session with canceled intent' => [ 'complete', WC_Stripe_Intent_Status::CANCELED, false ],
			'expired session'                        => [ 'expired', null, false ],
			'session missing on the account'         => [ 'missing', null, false ],
		];
	}

	/**
	 * Saving through the Adaptive Pricing / Checkout Sessions flow must persist the save-payment-method
	 * flag on the order without any server-side session update: saving is requested client-side via
	 * `checkout.confirm()`, and the Checkout Session update API does not accept `payment_method_options`.
	 *
	 * Part of STRIPE-1205.
	 *
	 * @dataProvider provide_checkout_session_save_payment_method_types
	 *
	 * @param string $payment_method_type The UPE payment method type selected at checkout.
	 */
	public function test_process_payment_with_checkout_session_persists_save_flag_without_session_update( string $payment_method_type ) {
		$this->enable_checkout_sessions();

		$session_id = 'cs_test_save_' . $payment_method_type;

		$_POST['wc_stripe_checkout_session_id'] = $session_id;
		$_POST['payment_method']                = WC_Stripe_UPE_Payment_Gateway::ID;
		$_POST['wc-stripe-payment-method']      = WC_Stripe_UPE_Payment_Gateway::ID;
		// Optimized Checkout reports 'card' as the gateway type; the real method is sent in `wc_stripe_selected_upe_payment_type`.
		$_POST['wc_stripe_selected_upe_payment_type'] = $payment_method_type;
		$_POST['wc-stripe-new-payment-method']        = 'true';

		// Saved cards must be enabled for the save-payment-method checkbox to take effect.
		$this->mock_gateway->saved_cards = true;

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_status( OrderStatus::PENDING );
		$order->save();

		$this->store_checkout_session_context_for_order( $session_id, $order );

		$session_update_called = false;
		$pre_http_filter       = function ( $return_value, $parsed_args, $url ) use ( $session_id, &$session_update_called ) {
			if ( WC_Stripe_API::ENDPOINT . 'checkout/sessions/' . $session_id === $url ) {
				$session_update_called = true;
			}
			return $return_value;
		};
		add_filter( 'pre_http_request', $pre_http_filter, 10, 3 );

		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			remove_filter( 'pre_http_request', $pre_http_filter );
			WC_Stripe_Checkout_Session_Context::delete_context( $session_id );
			unset(
				$_POST['wc_stripe_checkout_session_id'],
				$_POST['payment_method'],
				$_POST['wc-stripe-payment-method'],
				$_POST['wc_stripe_selected_upe_payment_type'],
				$_POST['wc-stripe-new-payment-method']
			);
		}

		$this->assertSame( 'success', $result['result'] );
		$this->assertFalse( $session_update_called, 'Saving a payment method must not trigger a checkout session update.' );

		// The save flag must be persisted so the webhook can save the payment method (or its generated SEPA mandate).
		$this->assertTrue(
			WC_Stripe_Order_Helper::get_instance()->get_should_save_stripe_payment_method( wc_get_order( $order->get_id() ) )
		);
	}

	/**
	 * Provides payment method types for the checkout session save-payment-method test.
	 *
	 * @return array[]
	 */
	public function provide_checkout_session_save_payment_method_types(): array {
		return [
			'redirect APM tokenized as SEPA (bancontact)' => [ WC_Stripe_Payment_Methods::BANCONTACT ],
			'method saved under its own type (card)'      => [ WC_Stripe_Payment_Methods::CARD ],
		];
	}

	/**
	 * Test the success short-circuit: an order already in `processing` status must
	 * not trigger any Stripe API call and must redirect to the clean order-received
	 * URL (stripping the disambiguation query args from the address bar).
	 */
	public function test_process_checkout_session_redirect_short_circuits_for_already_processed_order() {
		[ $order ] = $this->create_order_with_checkout_session( 'cs_test_short_circuit' );
		$order->set_status( OrderStatus::PROCESSING );
		$order->save();

		// stripe_request must NOT be called.
		$this->mock_gateway->expects( $this->never() )->method( 'stripe_request' );

		$captured = null;
		$this->intercept_wp_redirect( $captured );

		try {
			$this->mock_gateway->process_checkout_session_redirect( $order->get_id() );
			$this->fail( 'Expected redirect to be triggered' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}

		$this->assertSame( self::MOCK_RETURN_URL_AFTER_REDIRECT, $captured );
		$this->assertEquals( OrderStatus::PROCESSING, wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * Test the replay-protection short-circuit: a second invocation must be a no-op
	 * (no API call, no notice, no status change) and must redirect to the clean
	 * order-received URL.
	 */
	public function test_process_checkout_session_redirect_short_circuits_when_already_processed() {
		[ $order ] = $this->create_order_with_checkout_session( 'cs_test_replay' );

		WC_Stripe_Order_Helper::get_instance()->update_stripe_upe_redirect_processed( $order, true );
		$order->save();

		// stripe_request must NOT be called.
		$this->mock_gateway->expects( $this->never() )->method( 'stripe_request' );

		$captured = null;
		$this->intercept_wp_redirect( $captured );

		try {
			$this->mock_gateway->process_checkout_session_redirect( $order->get_id() );
			$this->fail( 'Expected redirect to be triggered' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}

		// No notices, no status change.
		$this->assertEmpty( wc_get_notices( 'error' ) );
		$this->assertEmpty( wc_get_notices( 'notice' ) );
		$this->assertEquals( OrderStatus::PENDING, wc_get_order( $order->get_id() )->get_status() );
		$this->assertSame( self::MOCK_RETURN_URL_AFTER_REDIRECT, $captured );
	}

	/**
	 * Test the success path: a `complete` Stripe Checkout Session must mark the
	 * replay flag, leave the order pending (the webhook will finalise it), and
	 * redirect to the clean order-received URL — stripping the disambiguation
	 * query args from the address bar.
	 *
	 * @dataProvider provider_checkout_session_complete_states
	 *
	 * @param string $payment_status `paid` (sync) or `unpaid` (async — Boleto/voucher).
	 */
	public function test_process_checkout_session_redirect_success_redirects_to_clean_url( string $payment_status ) {
		[ $order, $request_url ] = $this->create_order_with_checkout_session( 'cs_test_success_' . $payment_status );

		$session_mock = $this->array_to_object(
			[
				'id'             => 'cs_test_success_' . $payment_status,
				'status'         => 'complete',
				'payment_status' => $payment_status,
				'payment_intent' => [
					'id'                 => 'pi_mock_success',
					'last_payment_error' => null,
				],
			]
		);

		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( $request_url )
			->willReturn( $session_mock );

		$captured = null;
		$this->intercept_wp_redirect( $captured );

		try {
			$this->mock_gateway->process_checkout_session_redirect( $order->get_id() );
			$this->fail( 'Expected redirect to be triggered' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}

		$this->assertSame( self::MOCK_RETURN_URL_AFTER_REDIRECT, $captured );

		$final = wc_get_order( $order->get_id() );
		$this->assertEquals( OrderStatus::PENDING, $final->get_status() );
		$this->assertTrue( (bool) WC_Stripe_Order_Helper::get_instance()->get_stripe_upe_redirect_processed( $final ) );
		$this->assertEmpty( wc_get_notices( 'error' ) );
		$this->assertEmpty( wc_get_notices( 'notice' ) );
	}

	public function provider_checkout_session_complete_states(): array {
		return [
			'paid (sync)'             => [ 'paid' ],
			'unpaid (async / Boleto)' => [ 'unpaid' ],
		];
	}

	/**
	 * Test the recoverable-cancel path: an `open` session with a cancellation-coded
	 * intent error must add a 'notice'-type notice, leave the order pending, and
	 * redirect to the checkout URL.
	 *
	 * @dataProvider provider_checkout_session_cancellation_codes
	 *
	 * @param string $code Stripe error code that represents a customer-initiated cancel.
	 */
	public function test_process_checkout_session_redirect_cancel_redirects_to_checkout( string $code ) {
		[ $order, $request_url ] = $this->create_order_with_checkout_session( 'cs_test_cancel_' . $code );

		$session_mock = $this->array_to_object(
			[
				'id'             => 'cs_test_cancel_' . $code,
				'status'         => 'open',
				'payment_intent' => [
					'id'                 => 'pi_mock_cancel',
					'last_payment_error' => [
						'code'    => $code,
						'message' => 'Customer cancelled on the redirect provider',
					],
				],
			]
		);

		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( $request_url )
			->willReturn( $session_mock );

		$captured = null;
		$this->intercept_wp_redirect( $captured );

		try {
			$this->mock_gateway->process_checkout_session_redirect( $order->get_id() );
			$this->fail( 'Expected redirect to be triggered' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}

		$final = wc_get_order( $order->get_id() );
		$this->assertNotEquals( OrderStatus::FAILED, $final->get_status(), 'Cancel must NOT fail the order — customer should be able to retry.' );
		// Replay flag must NOT be set on cancel: the customer may retry on the same
		// order with a new Checkout Session and that return must still be processed.
		$this->assertFalse( (bool) WC_Stripe_Order_Helper::get_instance()->get_stripe_upe_redirect_processed( $final ) );

		$notices = wc_get_notices( 'notice' );
		$this->assertNotEmpty( $notices );

		$this->assertSame( wc_get_checkout_url(), $captured );
	}

	public function provider_checkout_session_cancellation_codes(): array {
		return [
			'customer decline'        => [ 'payment_method_customer_decline' ],
			'payment attempt expired' => [ 'payment_intent_payment_attempt_expired' ],
		];
	}

	/**
	 * Test the hard-failure path: an `open` session with a non-cancellation intent
	 * error must move the order to FAILED, add an 'error' notice with the Stripe
	 * message, and redirect to the checkout URL.
	 */
	public function test_process_checkout_session_redirect_hard_failure_marks_order_failed() {
		[ $order, $request_url ] = $this->create_order_with_checkout_session( 'cs_test_hard_fail' );

		$session_mock = $this->array_to_object(
			[
				'id'             => 'cs_test_hard_fail',
				'status'         => 'open',
				'payment_intent' => [
					'id'                 => 'pi_mock_hard_fail',
					'last_payment_error' => [
						'code'    => 'card_declined',
						'message' => 'Your card was declined.',
					],
				],
			]
		);

		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( $request_url )
			->willReturn( $session_mock );

		$captured = null;
		$this->intercept_wp_redirect( $captured );

		try {
			$this->mock_gateway->process_checkout_session_redirect( $order->get_id() );
			$this->fail( 'Expected redirect to be triggered' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}

		$final = wc_get_order( $order->get_id() );
		$this->assertEquals( OrderStatus::FAILED, $final->get_status() );
		// Replay flag must NOT be set on hard failure: the customer may retry on the
		// same order with a new Checkout Session and that return must still be processed.
		$this->assertFalse( (bool) WC_Stripe_Order_Helper::get_instance()->get_stripe_upe_redirect_processed( $final ) );

		$errors = wc_get_notices( 'error' );
		$this->assertNotEmpty( $errors );

		$this->assertSame( wc_get_checkout_url(), $captured );
	}

	/**
	 * Test the abandon-without-error path: an `open` session with no intent error
	 * (customer simply navigated back) is treated like a recoverable cancel.
	 */
	public function test_process_checkout_session_redirect_open_without_error_redirects_to_checkout() {
		[ $order, $request_url ] = $this->create_order_with_checkout_session( 'cs_test_abandon' );

		$session_mock = $this->array_to_object(
			[
				'id'             => 'cs_test_abandon',
				'status'         => 'open',
				'payment_intent' => null,
			]
		);

		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( $request_url )
			->willReturn( $session_mock );

		$captured = null;
		$this->intercept_wp_redirect( $captured );

		try {
			$this->mock_gateway->process_checkout_session_redirect( $order->get_id() );
			$this->fail( 'Expected redirect to be triggered' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}

		$final = wc_get_order( $order->get_id() );
		$this->assertNotEquals( OrderStatus::FAILED, $final->get_status() );
		$this->assertNotEmpty( wc_get_notices( 'notice' ) );
		$this->assertSame( wc_get_checkout_url(), $captured );
	}

	/**
	 * Test the expired-session path: an `expired` session is treated like a cancel.
	 */
	public function test_process_checkout_session_redirect_expired_session_redirects_to_checkout() {
		[ $order, $request_url ] = $this->create_order_with_checkout_session( 'cs_test_expired' );

		$session_mock = $this->array_to_object(
			[
				'id'     => 'cs_test_expired',
				'status' => 'expired',
			]
		);

		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( $request_url )
			->willReturn( $session_mock );

		$captured = null;
		$this->intercept_wp_redirect( $captured );

		try {
			$this->mock_gateway->process_checkout_session_redirect( $order->get_id() );
			$this->fail( 'Expected redirect to be triggered' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}

		$final = wc_get_order( $order->get_id() );
		$this->assertNotEquals( OrderStatus::FAILED, $final->get_status() );
		$this->assertNotEmpty( wc_get_notices( 'notice' ) );
		$this->assertSame( wc_get_checkout_url(), $captured );
	}

	/**
	 * Regression: an `expired` session that carries a stale `last_payment_error`
	 * with a hard-failure code (e.g. the customer tried a declined card earlier
	 * in the flow and then let the session expire) must NOT be treated as a
	 * hard failure. The order stays retryable; the customer gets a cancel notice.
	 */
	public function test_process_checkout_session_redirect_expired_with_stale_error_stays_retryable() {
		[ $order, $request_url ] = $this->create_order_with_checkout_session( 'cs_test_expired_with_error' );

		$session_mock = $this->array_to_object(
			[
				'id'             => 'cs_test_expired_with_error',
				'status'         => 'expired',
				'payment_intent' => [
					'id'                 => 'pi_mock_expired_with_error',
					'last_payment_error' => [
						'code'    => 'card_declined',
						'message' => 'Your card was declined.',
					],
				],
			]
		);

		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( $request_url )
			->willReturn( $session_mock );

		$captured = null;
		$this->intercept_wp_redirect( $captured );

		try {
			$this->mock_gateway->process_checkout_session_redirect( $order->get_id() );
			$this->fail( 'Expected redirect to be triggered' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}

		$final = wc_get_order( $order->get_id() );
		$this->assertNotEquals( OrderStatus::FAILED, $final->get_status() );
		$this->assertEmpty( wc_get_notices( 'error' ) );
		$this->assertNotEmpty( wc_get_notices( 'notice' ) );
		$this->assertSame( wc_get_checkout_url(), $captured );
	}

	/**
	 * Test the pay-for-order variant: cancel must redirect to the order pay URL,
	 * not the generic checkout URL.
	 */
	public function test_process_checkout_session_redirect_pay_for_order_redirects_to_order_pay_url() {
		[ $order, $request_url ] = $this->create_order_with_checkout_session( 'cs_test_pay_for_order' );

		$session_mock = $this->array_to_object(
			[
				'id'             => 'cs_test_pay_for_order',
				'status'         => 'open',
				'payment_intent' => [
					'id'                 => 'pi_mock_pfo',
					'last_payment_error' => [
						'code'    => 'payment_method_customer_decline',
						'message' => 'Customer cancelled',
					],
				],
			]
		);

		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( $request_url )
			->willReturn( $session_mock );

		$captured = null;
		$this->intercept_wp_redirect( $captured );

		try {
			$this->mock_gateway->process_checkout_session_redirect( $order->get_id(), true );
			$this->fail( 'Expected redirect to be triggered' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}

		$this->assertSame( $order->get_checkout_payment_url(), $captured );
	}

	/**
	 * Test the cancel-then-retry flow on the same order: after a cancelled return,
	 * the customer retries with a new Checkout Session on the same order. The second
	 * return (a success) must still be processed — i.e. the cancel path must NOT
	 * have armed the order-scoped replay flag, otherwise the retry's success return
	 * would be silently short-circuited.
	 */
	public function test_process_checkout_session_redirect_cancel_then_retry_success_is_processed() {
		[ $order, $cancel_request_url ] = $this->create_order_with_checkout_session( 'cs_test_retry_cancel' );

		// First return: the customer cancelled on the redirect provider.
		$cancel_session_mock = $this->array_to_object(
			[
				'id'             => 'cs_test_retry_cancel',
				'status'         => 'open',
				'payment_intent' => [
					'id'                 => 'pi_mock_retry_cancel',
					'last_payment_error' => [
						'code'    => 'payment_method_customer_decline',
						'message' => 'Customer cancelled on the redirect provider',
					],
				],
			]
		);

		// Second return: customer retried with a new Checkout Session on the same
		// order and paid successfully.
		$success_session_id   = 'cs_test_retry_success';
		$success_request_url  = 'checkout/sessions/' . $success_session_id . '?expand[]=payment_intent';
		$success_session_mock = $this->array_to_object(
			[
				'id'             => $success_session_id,
				'status'         => 'complete',
				'payment_status' => 'paid',
				'payment_intent' => [
					'id'                 => 'pi_mock_retry_success',
					'last_payment_error' => null,
				],
			]
		);

		$this->mock_gateway->expects( $this->exactly( 2 ) )
			->method( 'stripe_request' )
			->withConsecutive(
				[ $cancel_request_url ],
				[ $success_request_url ]
			)
			->willReturnOnConsecutiveCalls( $cancel_session_mock, $success_session_mock );

		// ----- First return: cancel -----
		$captured_cancel = null;
		$this->intercept_wp_redirect( $captured_cancel );

		try {
			$this->mock_gateway->process_checkout_session_redirect( $order->get_id() );
			$this->fail( 'Expected redirect to be triggered on cancel' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}

		// Cancel must bounce to /checkout and leave the order retryable.
		$this->assertSame( wc_get_checkout_url(), $captured_cancel );
		$after_cancel = wc_get_order( $order->get_id() );
		$this->assertNotEquals( OrderStatus::FAILED, $after_cancel->get_status() );
		$this->assertFalse( (bool) WC_Stripe_Order_Helper::get_instance()->get_stripe_upe_redirect_processed( $after_cancel ) );

		// Clear the cancel notice so we can assert cleanly on the retry.
		wc_clear_notices();

		// Simulate the customer retrying on the same order with a new Checkout Session.
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $after_cancel, $success_session_id );
		$after_cancel->save();
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $success_session_id );

		// ----- Second return: success -----
		$captured_success = null;
		$this->intercept_wp_redirect( $captured_success );

		try {
			$this->mock_gateway->process_checkout_session_redirect( $order->get_id() );
			$this->fail( 'Expected redirect to be triggered on retry success' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}

		// The retry's success return must have been processed — not short-circuited.
		$this->assertSame( self::MOCK_RETURN_URL_AFTER_REDIRECT, $captured_success );
		$final = wc_get_order( $order->get_id() );
		// Success path arms the replay flag so a refresh is a no-op.
		$this->assertTrue( (bool) WC_Stripe_Order_Helper::get_instance()->get_stripe_upe_redirect_processed( $final ) );
	}

	/**
	 * Test that a Stripe API failure (get_checkout_session_from_order returns null)
	 * leaves the order untouched and redirects to the clean order-received URL —
	 * the webhook will take over, and the redirect prevents an API-call loop on refresh.
	 */
	public function test_process_checkout_session_redirect_api_failure_redirects_to_clean_url() {
		[ $order, $request_url ] = $this->create_order_with_checkout_session( 'cs_test_api_fail' );

		// stripe_request throws — get_checkout_session_from_order should catch and return null.
		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( $request_url )
			->will( $this->throwException( new WC_Stripe_Exception( 'boom', 'API down' ) ) );

		$captured = null;
		$this->intercept_wp_redirect( $captured );

		try {
			$this->mock_gateway->process_checkout_session_redirect( $order->get_id() );
			$this->fail( 'Expected redirect to be triggered' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
		}

		$this->assertSame( self::MOCK_RETURN_URL_AFTER_REDIRECT, $captured );

		$final = wc_get_order( $order->get_id() );
		$this->assertEquals( OrderStatus::PENDING, $final->get_status() );
		// Replay flag must NOT be set so a later request (e.g. with cache primed) can still process.
		$this->assertFalse( (bool) WC_Stripe_Order_Helper::get_instance()->get_stripe_upe_redirect_processed( $final ) );
	}

	/**
	 * Test that an unknown order id is a safe no-op.
	 */
	public function test_process_checkout_session_redirect_handles_missing_order() {
		$this->mock_gateway->expects( $this->never() )->method( 'stripe_request' );

		// Should not throw, should not redirect.
		$this->mock_gateway->process_checkout_session_redirect( 999999999 );
		$this->assertEmpty( wc_get_notices( 'error' ) );
		$this->assertEmpty( wc_get_notices( 'notice' ) );
	}

	/**
	 * Test that the dispatcher is a no-op when guard conditions aren't met.
	 *
	 * These guards (missing `wc_stripe_cs`, wrong `wc_payment_method`, invalid
	 * nonce) all return before `is_order_received_page()` is evaluated, making
	 * them fully testable in PHPUnit without WordPress query-state setup.
	 *
	 * @dataProvider provider_dispatcher_invalid_requests
	 *
	 * @param array $get_params The $_GET parameters to set for the request.
	 */
	public function test_maybe_process_checkout_session_redirect_is_noop_for_invalid_request( array $get_params ) {
		$this->mock_gateway->expects( $this->never() )->method( 'stripe_request' );

		$_GET = array_merge( $_GET, $get_params );

		try {
			$this->mock_gateway->maybe_process_checkout_session_redirect();
		} finally {
			foreach ( array_keys( $get_params ) as $key ) {
				unset( $_GET[ $key ] );
			}
		}

		$this->assertEmpty( wc_get_notices( 'error' ) );
		$this->assertEmpty( wc_get_notices( 'notice' ) );
	}

	/**
	 * Data provider for dispatcher guard tests.
	 *
	 * @return array
	 */
	public function provider_dispatcher_invalid_requests(): array {
		return [
			'missing wc_stripe_cs'   => [ [] ],
			'wrong payment method'   => [
				[
					'wc_stripe_cs'      => '1',
					'wc_payment_method' => 'paypal',
				],
			],
			'invalid nonce'          => [
				[
					'wc_stripe_cs'      => '1',
					'wc_payment_method' => WC_Stripe_UPE_Payment_Gateway::ID,
					'_wpnonce'          => 'invalid_nonce_value',
				],
			],
			'missing nonce entirely' => [
				[
					'wc_stripe_cs'      => '1',
					'wc_payment_method' => WC_Stripe_UPE_Payment_Gateway::ID,
				],
			],
		];
	}

	/**
	 * Test order status corresponds with charge status.
	 */
	public function test_process_response_updates_order_by_charge_status() {
		$payment_method_id = 'pm_mock';
		$customer_id       = 'cus_mock';
		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();

		$payment_method_mock                     = self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;
		$payment_method_mock['id']               = $payment_method_id;
		$payment_method_mock['customer']         = $customer_id;
		$payment_method_mock['card']['exp_year'] = intval( gmdate( 'Y' ) ) + 1;

		$charge_mock                           = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE['charges']['data'][0];
		$charge_mock['payment_method_details'] = $payment_method_mock;

		// Test no charge captured.
		$charge_mock['captured'] = false;
		$charge_mock['id']       = 'ch_mock_1';
		$this->mock_gateway->process_response( $this->array_to_object( $charge_mock ), wc_get_order( $order_id ) );
		$test_order = wc_get_order( $order_id );

		$this->assertEquals( 'no', $test_order->get_meta( '_stripe_charge_captured', true ) );
		$this->assertEquals( $charge_mock['id'], $test_order->get_transaction_id() );
		$this->assertEquals( OrderStatus::ON_HOLD, $test_order->get_status() );

		// Test charge succeeds.
		$charge_mock['captured'] = true;
		$charge_mock['id']       = 'ch_mock_2';
		$this->mock_gateway->process_response( $this->array_to_object( $charge_mock ), wc_get_order( $order_id ) );
		$test_order = wc_get_order( $order_id );

		$this->assertEquals( 'yes', $test_order->get_meta( '_stripe_charge_captured', true ) );
		$this->assertEquals( OrderStatus::PROCESSING, $test_order->get_status() );

		// Test charge pending.
		$charge_mock['status'] = 'pending';
		$charge_mock['id']     = 'ch_mock_3';
		$this->mock_gateway->process_response( $this->array_to_object( $charge_mock ), wc_get_order( $order_id ) );
		$test_order = wc_get_order( $order_id );

		$this->assertEquals( 'yes', $test_order->get_meta( '_stripe_charge_captured', true ) );
		$this->assertEquals( $charge_mock['id'], $test_order->get_transaction_id() );
		$this->assertEquals( OrderStatus::ON_HOLD, $test_order->get_status() );

		// Test charge failed.
		$charge_mock['status'] = 'failed';
		$charge_mock['id']     = 'ch_mock_4';
		$exception             = null;
		try {
			$this->mock_gateway->process_response( $this->array_to_object( $charge_mock ), wc_get_order( $order_id ) );
		} catch ( WC_Stripe_Exception $e ) {
			// Test that exception is thrown.
			$exception = $e;
		}

		$note = wc_get_order_notes(
			[
				'order_id' => $order_id,
				'limit'    => 1,
			]
		)[0];
		$this->assertMatchesRegularExpression( '/Payment processing failed./', $note->content );
		$this->assertMatchesRegularExpression( '/Payment processing failed./', $exception->getLocalizedMessage() );
	}

	/**
	 * Test that the wc_gateway_stripe_process_payment_charge action is triggered when process_response() is called for synchronous payment paths.
	 */
	public function test_process_response_triggers_wc_gateway_stripe_process_payment_charge_action() {
		$payment_method_id = 'pm_mock';
		$customer_id       = 'cus_mock';
		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();

		$payment_method_mock                     = self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;
		$payment_method_mock['id']               = $payment_method_id;
		$payment_method_mock['customer']         = $customer_id;
		$payment_method_mock['card']['exp_year'] = intval( gmdate( 'Y' ) ) + 1;

		$charge_mock                           = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE['charges']['data'][0];
		$charge_mock['payment_method_details'] = $payment_method_mock;
		$charge_mock['captured']               = true;
		$charge_mock['status']                 = 'succeeded';
		$charge_mock['id']                     = 'ch_mock_success';

		$mock_action_process_payment = new MockAction();
		add_action(
			'wc_gateway_stripe_process_payment_charge',
			[ &$mock_action_process_payment, 'action' ]
		);

		$this->mock_gateway->process_response( $this->array_to_object( $charge_mock ), wc_get_order( $order_id ) );

		$final_order = wc_get_order( $order_id );

		// Test the action was called only once.
		$this->assertEquals( 1, $mock_action_process_payment->get_call_count() );

		// Test the order was processed successfully.
		$this->assertEquals( OrderStatus::PROCESSING, $final_order->get_status() );
		$this->assertEquals( 'yes', $final_order->get_meta( '_stripe_charge_captured', true ) );
		$this->assertEquals( $charge_mock['id'], $final_order->get_transaction_id() );
	}

	/**
	 * TESTS FOR SAVED PAYMENTS.
	 */

	/**
	 * Test basic checkout with saved payment method.
	 */
	public function test_process_payment_with_saved_method_returns_valid_response() {
		$token = $this->set_postvars_for_saved_payment_method();

		$_POST['payment_method']           = 'stripe';
		$_POST['wc-stripe-payment-method'] = 'pm_mock';

		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();
		$payment_intent_id = 'pi_mock';
		$payment_method_id = $token->get_token();
		$customer_id       = 'cus_mock';

		list( $amount ) = $this->get_order_details( $order );

		$payment_intent_mock = (object) array_merge(
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE,
			[
				'id'             => $payment_intent_id,
				'amount'         => $amount,
				'payment_method' => $payment_method_id,
				'charges'        => (object) [
					'data' => [
						(object) [
							'id'       => 'ch_mock',
							'captured' => true,
							'status'   => 'succeeded',
						],
					],
				],
			]
		);

		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $payment_intent_mock );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'update_saved_payment_method_address' )
			->with(
				$this->equalTo( $payment_method_id ),
				$this->callback(
					function ( $passed_order ) use ( $order ) {
						return $order->get_id() === $passed_order->get_id();
					}
				)
			);

		$charge = [
			'id'                     => 'ch_mock',
			'captured'               => true,
			'status'                 => 'succeeded',
			'payment_method_details' => $payment_intent_mock,
		];
		$this->mock_gateway
			->expects( $this->exactly( 2 ) )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( $this->array_to_object( $charge ) );

		$response     = $this->mock_gateway->process_payment( $order_id );
		$final_order  = wc_get_order( $order_id );
		$note         = wc_get_order_notes(
			[
				'order_id' => $order_id,
				'limit'    => 1,
			]
		)[0];
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$this->assertEquals( 'success', $response['result'] );
		$this->assertEquals( OrderStatus::PROCESSING, $final_order->get_status() );
		$this->assertEquals( $payment_intent_id, $order_helper->get_stripe_intent_id( $final_order ) );
		$this->assertEquals( $customer_id, $order_helper->get_stripe_customer_id( $final_order ) );
		$this->assertEquals( $payment_method_id, $order_helper->get_stripe_source_id( $final_order ) );
		$this->assertMatchesRegularExpression( '/Charge ID: ch_mock/', $note->content );
		$this->assertFalse( get_option( $this->get_payment_method_lock_option_name( $payment_method_id ), false ) );
	}

	/**
	 * A different order using the same PaymentMethod must not update its address or create an intent
	 * while the first order can still be confirmed with that address.
	 */
	public function test_process_payment_with_saved_method_rejects_concurrent_reuse() {
		$token = $this->set_postvars_for_saved_payment_method();

		$_POST['payment_method']           = 'stripe';
		$_POST['wc-stripe-payment-method'] = 'pm_mock';

		$order             = WC_Helper_Order::create_order();
		$payment_method_id = $token->get_token();
		$lock_option       = $this->get_payment_method_lock_option_name( $payment_method_id );
		$existing_owner    = time() . ':other-order';

		add_option( $lock_option, $existing_owner, '', false );

		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'create_and_confirm_payment_intent' );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( 'cus_mock' );

		$this->mock_gateway
			->expects( $this->never() )
			->method( 'update_saved_payment_method_address' );

		$response     = $this->mock_gateway->process_payment( $order->get_id() );
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$this->assertSame( 'failure', $response['result'] );
		// Classic checkout shows only notices, so the reason must be added as one.
		$this->assertSame( 1, wc_notice_count( 'error' ) );
		$this->assertSame( $existing_owner, get_option( $lock_option ) );
		$this->assertEmpty( $order_helper->get_order_existing_payment_lock( $order ) );
		$this->assertSame( OrderStatus::PENDING, wc_get_order( $order->get_id() )->get_status() );
	}

	/**
	 * A subscription payment-method change that needs confirmation must persist the
	 * SetupIntent ID before redirecting, so the return request can match it.
	 */
	public function test_change_subscription_payment_persists_setup_intent_id_before_redirect(): void {
		$subscription = new WC_Subscription( WC_Helper_Order::create_order()->get_id() );
		$subscription->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$subscription->save();

		$previous_wcs_get_subscription          = WC_Subscriptions::$wcs_get_subscription;
		WC_Subscriptions::$wcs_get_subscription = function () use ( $subscription ) {
			return $subscription;
		};

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->onlyMethods( [ 'prepare_payment_information_from_request', 'validate_selected_payment_method_type', 'stripe_request', 'process_setup_intent_for_order', 'get_redirect_url', 'get_return_url' ] )
			->getMock();
		$gateway->method( 'prepare_payment_information_from_request' )->willReturn(
			[
				'payment_method'               => 'pm_mock',
				'selected_payment_type'        => WC_Stripe_Payment_Methods::CARD,
				'payment_method_details'       => (object) [
					'id'   => 'pm_mock',
					'type' => 'card',
				],
				'save_payment_method_to_store' => false,
				'customer'                     => 'cus_mock',
				'token'                        => false,
			]
		);
		$gateway->method( 'stripe_request' )->willReturn(
			(object) [
				'id'   => 'pm_mock',
				'type' => 'card',
			]
		);
		$gateway->method( 'process_setup_intent_for_order' )->willReturn(
			(object) [
				'id'     => 'seti_mock',
				'status' => WC_Stripe_Intent_Status::REQUIRES_ACTION,
			]
		);
		$gateway->method( 'get_return_url' )->willReturn( 'https://example.org/return' );
		$gateway->method( 'get_redirect_url' )->willReturn( 'https://example.org/confirm' );

		// Intercept wp_safe_redirect so exit() is never reached and the assertions can run.
		add_filter(
			'wp_redirect',
			function () {
				throw new \RuntimeException( 'redirect_intercepted' );
			}
		);

		try {
			$gateway->process_change_subscription_payment_with_deferred_intent( $subscription->get_id() );
			$this->fail( 'Expected the confirmation redirect' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'redirect_intercepted', $e->getMessage() );
		} finally {
			remove_all_filters( 'wp_redirect' );
			WC_Subscriptions::$wcs_get_subscription = $previous_wcs_get_subscription;
		}

		$this->assertSame( 'seti_mock', WC_Stripe_Order_Helper::get_instance()->get_stripe_setup_intent_id( $subscription ) );
	}

	/**
	 * A stale PaymentMethod lock must be reclaimed so an abandoned request does not block checkout.
	 */
	public function test_process_payment_with_saved_method_reclaims_stale_lock() {
		$token = $this->set_postvars_for_saved_payment_method();

		$_POST['payment_method']           = 'stripe';
		$_POST['wc-stripe-payment-method'] = 'pm_mock';

		$order             = WC_Helper_Order::create_order();
		$payment_method_id = $token->get_token();
		$lock_option       = $this->get_payment_method_lock_option_name( $payment_method_id );
		$lock_ttl          = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_UPE_Payment_Gateway::class, 'PAYMENT_METHOD_LOCK_TTL', 'int' );
		$stale_owner       = ( time() - $lock_ttl - 1 ) . ':abandoned-request';

		add_option( $lock_option, $stale_owner, '', false );

		list( $amount ) = $this->get_order_details( $order );

		$payment_intent_mock = (object) array_merge(
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE,
			[
				'amount'         => $amount,
				'payment_method' => $payment_method_id,
				'charges'        => (object) [
					'data' => [
						(object) [
							'id'       => 'ch_mock',
							'captured' => true,
							'status'   => 'succeeded',
						],
					],
				],
			]
		);

		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $payment_intent_mock );

		$this->mock_gateway
			->method( 'get_stripe_customer_id' )
			->willReturn( 'cus_mock' );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'update_saved_payment_method_address' )
			->with(
				$this->equalTo( $payment_method_id ),
				$this->callback(
					function () use ( $lock_option, $stale_owner ) {
						$this->assertNotSame( $stale_owner, get_option( $lock_option ) );
						return true;
					}
				)
			);

		$this->mock_gateway
			->method( 'get_latest_charge_from_intent' )
			->willReturn(
				(object) [
					'id'       => 'ch_mock',
					'captured' => true,
					'status'   => 'succeeded',
				]
			);

		$response = $this->mock_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $response['result'] );
		$this->assertFalse( get_option( $lock_option, false ) );
	}

	/**
	 * When intent creation throws, the saved PaymentMethod lock must still be released.
	 */
	public function test_process_payment_with_saved_method_releases_lock_when_intent_creation_throws() {
		$token = $this->set_postvars_for_saved_payment_method();

		$_POST['payment_method']           = 'stripe';
		$_POST['wc-stripe-payment-method'] = 'pm_mock';

		$order             = WC_Helper_Order::create_order();
		$payment_method_id = $token->get_token();
		$lock_option       = $this->get_payment_method_lock_option_name( $payment_method_id );

		$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock' );
		$this->mock_gateway->method( 'update_saved_payment_method_address' );
		$this->mock_gateway->intent_controller
			->method( 'create_and_confirm_payment_intent' )
			->willThrowException( new WC_Stripe_Exception( 'intent failed', 'intent failed' ) );

		$response = $this->mock_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'failure', $response['result'] );
		$this->assertFalse( get_option( $lock_option, false ) );
	}

	/**
	 * The saved payment method address update must run before intent creation, so Stripe has the
	 * address before the charge is confirmed.
	 */
	public function test_process_payment_with_saved_method_updates_address_before_intent_creation() {
		$token = $this->set_postvars_for_saved_payment_method();

		$_POST['payment_method']           = 'stripe';
		$_POST['wc-stripe-payment-method'] = 'pm_mock';

		$order             = WC_Helper_Order::create_order();
		$payment_method_id = $token->get_token();
		list( $amount )    = $this->get_order_details( $order );

		$calls = [];

		$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock' );
		$this->mock_gateway
			->method( 'update_saved_payment_method_address' )
			->willReturnCallback(
				function () use ( &$calls ) {
					$calls[] = 'update_saved_payment_method_address';
				}
			);

		$payment_intent_mock = (object) array_merge(
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE,
			[
				'amount'         => $amount,
				'payment_method' => $payment_method_id,
				'charges'        => (object) [
					'data' => [
						(object) [
							'id'       => 'ch_mock',
							'captured' => true,
							'status'   => 'succeeded',
						],
					],
				],
			]
		);

		$this->mock_gateway->intent_controller
			->method( 'create_and_confirm_payment_intent' )
			->willReturnCallback(
				function () use ( &$calls, $payment_intent_mock ) {
					$calls[] = 'create_and_confirm_payment_intent';
					return $payment_intent_mock;
				}
			);

		$this->mock_gateway
			->method( 'get_latest_charge_from_intent' )
			->willReturn(
				(object) [
					'id'       => 'ch_mock',
					'captured' => true,
					'status'   => 'succeeded',
				]
			);

		$response = $this->mock_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $response['result'] );
		$this->assertSame( [ 'update_saved_payment_method_address', 'create_and_confirm_payment_intent' ], $calls );
	}

	/**
	 * Renewal cleanup must strip the Stripe setup intent, so it is not reused on renewal orders
	 * where get_order_by_setup_intent_id() could otherwise match the renewal.
	 */
	public function test_delete_renewal_meta_removes_setup_intent_id() {
		$order        = WC_Helper_Order::create_order();
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order_helper->update_stripe_intent_id( $order, 'pi_mock' );
		$order_helper->update_stripe_setup_intent_id( $order, 'seti_mock' );
		$order->save();

		$this->mock_gateway->delete_renewal_meta( $order );

		// Reload from the database: WooCommerce Subscriptions does not save the renewal after this filter.
		$stored_order = wc_get_order( $order->get_id() );
		$this->assertEmpty( $order_helper->get_stripe_intent_id( $stored_order ) );
		$this->assertEmpty( $order_helper->get_stripe_setup_intent_id( $stored_order ) );
	}

	/**
	 * Data WooCommerce Subscriptions copies between a subscription and its orders must never carry
	 * the setup intent ID, so a setup intent webhook cannot match and complete the new order.
	 *
	 * @param mixed $data     The data passed to the filter.
	 * @param mixed $expected The data the filter should return.
	 * @dataProvider provide_exclude_setup_intent_from_copied_data
	 */
	public function test_exclude_setup_intent_from_copied_data( $data, $expected ) {
		$this->assertSame( $expected, $this->mock_gateway->exclude_setup_intent_from_copied_data( $data ) );
	}

	/**
	 * Provides copied data with and without a setup intent ID.
	 *
	 * @return array
	 */
	public function provide_exclude_setup_intent_from_copied_data(): array {
		return [
			'setup intent removed, other meta kept' => [
				[
					'_stripe_setup_intent' => 'seti_mock',
					'_stripe_customer_id'  => 'cus_mock',
				],
				[ '_stripe_customer_id' => 'cus_mock' ],
			],
			'no setup intent'                       => [
				[ '_stripe_customer_id' => 'cus_mock' ],
				[ '_stripe_customer_id' => 'cus_mock' ],
			],
			'not an array'                          => [ null, null ],
		];
	}

	/**
	 * Test SCA 3DS flow with saved payment method.
	 */
	public function test_sca_checkout_with_saved_payment_method_redirects_client() {
		$token = $this->set_postvars_for_saved_payment_method();

		$_POST['payment_method']           = 'stripe';
		$_POST['wc-stripe-payment-method'] = 'pm_mock';

		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();
		$payment_intent_id = 'pi_mock';
		$payment_method_id = $token->get_token();
		$customer_id       = 'cus_mock';

		list( $amount ) = $this->get_order_details( $order );

		$payment_intent_mock = (object) array_merge(
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE,
			[
				'id'             => $payment_intent_id,
				'amount'         => $amount,
				'payment_method' => $payment_method_id,
				'status'         => WC_Stripe_Intent_Status::REQUIRES_ACTION,
				'charges'        => (object) [
					'data' => [
						(object) [
							'id'       => 'ch_mock',
							'captured' => true,
							'status'   => 'succeeded',
						],
					],
				],
			]
		);

		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $payment_intent_mock );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'update_saved_payment_method_address' )
			->with(
				$this->equalTo( $payment_method_id ),
				$this->callback(
					function ( $passed_order ) use ( $order ) {
						return $order->get_id() === $passed_order->get_id();
					}
				)
			);

		$charge = [
			'id'                     => 'ch_mock',
			'captured'               => true,
			'status'                 => 'succeeded',
			'payment_method_details' => $payment_intent_mock,
		];
		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( $this->array_to_object( $charge ) );

		$response      = $this->mock_gateway->process_payment( $order_id );
		$final_order   = wc_get_order( $order_id );
		$client_secret = $payment_intent_mock->client_secret;
		$order_helper  = WC_Stripe_Order_Helper::get_instance();

		$this->assertEquals( 'success', $response['result'] );
		$this->assertEquals( OrderStatus::PENDING, $final_order->get_status() ); // Order status should be pending until 3DS is completed.
		$this->assertEquals( $payment_intent_id, $order_helper->get_stripe_intent_id( $final_order ) );
		$this->assertEquals( $customer_id, $order_helper->get_stripe_customer_id( $final_order ) );
		$this->assertEquals( $payment_method_id, $order_helper->get_stripe_source_id( $final_order ) );
		$this->assertMatchesRegularExpression( "/#wc-stripe-confirm-pi:$order_id:$client_secret/", $response['redirect'] );
	}

	/**
	 * Test error state with fatal test during checkout with saved payment method.
	 */
	public function test_checkout_with_saved_payment_method_non_retryable_error_throws_exception() {
		$token = $this->set_postvars_for_saved_payment_method();

		$_POST['payment_method']           = 'stripe';
		$_POST['wc-stripe-payment-method'] = 'pm_mock';

		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();
		$payment_intent_id = 'pi_mock';
		$payment_method_id = $token->get_token();
		$customer_id       = 'cus_mock';

		$failed_payment_intent_mock = (object) [
			'error' => (object) [
				'type'           => 'completely_fatal_error',
				'code'           => '666',
				'message'        => 'Oh my god',
				'payment_intent' => (object) [
					'id'     => $payment_intent_id,
					'object' => 'payment_intent',
				],
			],
		];

		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $failed_payment_intent_mock );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'update_saved_payment_method_address' )
			->with(
				$this->equalTo( $payment_method_id ),
				$this->callback(
					function ( $passed_order ) use ( $order ) {
						return $order->get_id() === $passed_order->get_id();
					}
				)
			);

		$response     = $this->mock_gateway->process_payment( $order_id );
		$final_order  = wc_get_order( $order_id );
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$this->assertEquals( 'failure', $response['result'] );
		$this->assertEquals( OrderStatus::FAILED, $final_order->get_status() );
		$this->assertEquals( $payment_intent_id, $order_helper->get_stripe_intent_id( $final_order ) );
		$this->assertEquals( $payment_method_id, $order_helper->get_stripe_source_id( $final_order ) );
	}

	/**
	 * Tests retryable error during checkout using saved payment method.
	 */
	public function test_checkout_with_saved_payment_method_retries_error_when_possible() {
		$token = $this->set_postvars_for_saved_payment_method();

		$_POST['payment_method']           = 'stripe';
		$_POST['wc-stripe-payment-method'] = 'pm_mock';

		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();
		$payment_intent_id = 'pi_mock';
		$payment_method_id = $token->get_token();
		$customer_id       = 'cus_mock';

		list( $amount ) = $this->get_order_details( $order );

		$successful_payment_intent_mock = (object) array_merge(
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE,
			[
				'id'             => $payment_intent_id,
				'amount'         => $amount,
				'payment_method' => $payment_method_id,
				'charges'        => (object) [
					'data' => [
						(object) [
							'id'       => 'ch_mock',
							'captured' => true,
							'status'   => 'succeeded',
						],
					],
				],
			]
		);

		$failed_payment_intent_mock = (object) [
			'error' => (object) [
				'type'           => 'api_connection_error',
				'code'           => '501',
				'message'        => 'Owie server hurty',
				'payment_intent' => (object) [
					'id'     => $payment_intent_id,
					'object' => 'payment_intent',
				],
			],
		];

		$this->mock_gateway->intent_controller
			->expects( $this->exactly( 3 ) )
			->method( 'create_and_confirm_payment_intent' )
			->willReturnOnConsecutiveCalls(
				$failed_payment_intent_mock,
				$failed_payment_intent_mock,
				$successful_payment_intent_mock
			);

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'update_saved_payment_method_address' )
			->with(
				$this->equalTo( $payment_method_id ),
				$this->callback(
					function ( $passed_order ) use ( $order ) {
						return $order->get_id() === $passed_order->get_id();
					}
				)
			);

		$charge = [
			'id'                     => 'ch_mock',
			'captured'               => true,
			'status'                 => 'succeeded',
			'payment_method_details' => $failed_payment_intent_mock,
		];
		$this->mock_gateway
			->expects( $this->exactly( 4 ) )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( $this->array_to_object( $charge ) );

		$response     = $this->mock_gateway->process_payment( $order_id );
		$final_order  = wc_get_order( $order_id );
		$note         = wc_get_order_notes(
			[
				'order_id' => $order_id,
				'limit'    => 1,
			]
		)[0];
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$this->assertEquals( 'success', $response['result'] );
		$this->assertEquals( OrderStatus::PROCESSING, $final_order->get_status() );
		$this->assertEquals( $payment_intent_id, $order_helper->get_stripe_intent_id( $final_order ) );
		$this->assertEquals( $customer_id, $order_helper->get_stripe_customer_id( $final_order ) );
		$this->assertEquals( $payment_method_id, $order_helper->get_stripe_source_id( $final_order ) );
		$this->assertMatchesRegularExpression( '/Charge ID: ch_mock/', $note->content );
	}

	/**
	 * Tests that retryable error fails after 6 attempts.
	 */
	public function test_checkout_with_saved_payment_method_fails_after_six_attempts() {
		$token = $this->set_postvars_for_saved_payment_method();

		$_POST['payment_method']           = 'stripe';
		$_POST['wc-stripe-payment-method'] = 'pm_mock';

		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();
		$payment_intent_id = 'pi_mock';
		$payment_method_id = $token->get_token();
		$customer_id       = 'cus_mock';

		list( $amount ) = $this->get_order_details( $order );

		$successful_payment_intent_mock = (object) array_merge(
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE,
			[
				'id'             => $payment_intent_id,
				'amount'         => $amount,
				'payment_method' => $payment_method_id,
				'charges'        => (object) [
					'data' => [
						(object) [
							'id'       => 'ch_mock',
							'captured' => true,
							'status'   => 'succeeded',
						],
					],
				],
			]
		);

		$failed_payment_intent_mock = (object) [
			'error' => (object) [
				'type'           => 'invalid_request_error',
				'code'           => '404',
				'message'        => 'No such customer',
				'payment_intent' => (object) [
					'id'     => $payment_intent_id,
					'object' => 'payment_intent',
				],
			],
		];

		$this->mock_gateway->intent_controller
			->expects( $this->exactly( 6 ) )
			->method( 'create_and_confirm_payment_intent' )
			->willReturnOnConsecutiveCalls(
				$failed_payment_intent_mock,
				$failed_payment_intent_mock,
				$failed_payment_intent_mock,
				$failed_payment_intent_mock,
				$failed_payment_intent_mock,
				$failed_payment_intent_mock
			);

		$this->mock_gateway
			->expects( $this->any() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'update_saved_payment_method_address' )
			->with(
				$this->equalTo( $payment_method_id ),
				$this->callback(
					function ( $passed_order ) use ( $order ) {
						return $order->get_id() === $passed_order->get_id();
					}
				)
			);

		$response    = $this->mock_gateway->process_payment( $order_id );
		$final_order = wc_get_order( $order_id );

		$this->assertEquals( 'failure', $response['result'] );
		$this->assertEquals( OrderStatus::FAILED, $final_order->get_status() );
		$this->assertEquals( '', WC_Stripe_Order_Helper::get_instance()->get_stripe_customer_id( $final_order ) );
	}

	/**
	 * TESTS FOR SUBSCRIPTIONS.
	 */

	/**
	 * Test successful subscription renewal.
	 */
	public function test_subscription_renewal_is_successful() {
		$this->set_postvars_for_saved_payment_method();

		$payment_intent_id = 'pi_mock';
		$payment_method_id = 'pm_mock';
		$customer_id       = 'cus_mock';
		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();
		$prepared_source   = (object) [
			'token_id'       => false,
			'customer'       => $customer_id,
			'source'         => $payment_method_id,
			'source_object'  => (object) [],
			'payment_method' => null,
		];

		list( $amount, $description, $metadata ) = $this->get_order_details( $order );
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->update_meta_data( '_stripe_lock_payment', ( time() + MINUTE_IN_SECONDS ) ); // To assist with comparing expected order objects, set an existing lock.
		$order->save();

		$order = wc_get_order( $order_id );

		$payment_method_mock                     = self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;
		$payment_method_mock['id']               = $payment_method_id;
		$payment_method_mock['customer']         = $customer_id;
		$payment_method_mock['card']['exp_year'] = intval( gmdate( 'Y' ) ) + 1;

		$payment_intent_mock                       = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$payment_intent_mock['id']                 = $payment_intent_id;
		$payment_intent_mock['amount']             = $amount;
		$payment_intent_mock['last_payment_error'] = [];
		$payment_intent_mock['payment_method']     = $payment_method_mock;
		$payment_intent_mock['latest_charge']      = 'ch_mock';

		// Arrange: Make sure to check that an action we care about was called
		// by hooking into it.
		$mock_action_process_payment = new MockAction();
		add_action(
			'wc_gateway_stripe_process_payment_charge',
			[ &$mock_action_process_payment, 'action' ]
		);

		$this->mock_gateway->expects( $this->any() )
			->method( 'prepare_order_source' )
			->will(
				$this->returnValue( $prepared_source )
			);

		$this->mock_gateway->expects( $this->once() )
			->method( 'create_and_confirm_intent_for_off_session' )
			->with(
				$order,
				$prepared_source,
				$amount
			)
			->will(
				$this->returnValue(
					$this->array_to_object( $payment_intent_mock )
				)
			);

		$charge = [
			'id'                     => 'ch_mock',
			'captured'               => true,
			'status'                 => 'succeeded',
			'payment_method_details' => $payment_method_mock,
		];
		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( $this->array_to_object( $charge ) );

		$this->mock_gateway->process_subscription_payment( $amount, $order, false, false );

		$final_order = wc_get_order( $order_id );
		$note        = wc_get_order_notes(
			[
				'order_id' => $order_id,
				'limit'    => 1,
			]
		)[0];

		$this->assertEquals( OrderStatus::PROCESSING, $final_order->get_status() );
		$this->assertMatchesRegularExpression( '/Charge ID: ch_mock/', $note->content );
		// Assert: Our hook was called once.
		$this->assertEquals( 1, $mock_action_process_payment->get_call_count() );
		// Assert: Only our hook was called.
		$this->assertEquals( [ 'wc_gateway_stripe_process_payment_charge' ], $mock_action_process_payment->get_tags() );
	}

	/**
	 * Tests subscription renewal when authorization on payment method is required.
	 */
	public function test_subscription_renewal_checks_payment_method_authorization() {
		$this->set_postvars_for_saved_payment_method();

		$payment_intent_id = 'pi_mock';
		$payment_method_id = 'pm_mock';
		$customer_id       = 'cus_mock';
		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();
		$prepared_source   = (object) [
			'token_id'       => false,
			'customer'       => $customer_id,
			'source'         => $payment_method_id,
			'source_object'  => (object) [],
			'payment_method' => null,
		];

		list( $amount, $description, $metadata ) = $this->get_order_details( $order );
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->update_meta_data( '_stripe_lock_payment', ( time() + MINUTE_IN_SECONDS ) ); // To assist with comparing expected order objects, set an existing lock.
		$order->save();

		$order = wc_get_order( $order_id );

		$payment_method_mock                     = self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;
		$payment_method_mock['id']               = $payment_method_id;
		$payment_method_mock['customer']         = $customer_id;
		$payment_method_mock['card']['exp_year'] = intval( gmdate( 'Y' ) ) + 1;

		$payment_intent_mock                       = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$payment_intent_mock['id']                 = $payment_intent_id;
		$payment_intent_mock['amount']             = $amount;
		$payment_intent_mock['last_payment_error'] = [ 'message' => 'Transaction requires authentication.' ];
		$payment_intent_mock['payment_method']     = $payment_method_mock;
		$payment_intent_mock['last_charge']        = 'ch_mock';

		$error_response = [
			'error' => [
				'code'           => 'authentication_required',
				'message'        => 'Transaction requires authentication.',
				'payment_intent' => $payment_intent_mock,
			],
		];

		// Arrange: Make sure to check that an action we care about was called
		// by hooking into it.
		$mock_action_process_payment = new MockAction();
		add_action(
			'wc_gateway_stripe_process_payment_authentication_required',
			[ &$mock_action_process_payment, 'action' ]
		);

		$this->mock_gateway->expects( $this->any() )
			->method( 'prepare_order_source' )
			->will(
				$this->returnValue( $prepared_source )
			);

		$this->mock_gateway->expects( $this->once() )
			->method( 'create_and_confirm_intent_for_off_session' )
			->with(
				$order,
				$prepared_source,
				$amount
			)
			->will(
				$this->returnValue(
					$this->array_to_object( $error_response )
				)
			);

		$charge = [
			'id'                     => 'ch_mock',
			'captured'               => true,
			'status'                 => 'succeeded',
			'payment_method_details' => $payment_intent_mock,
		];
		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( $this->array_to_object( $charge ) );

		$this->mock_gateway->process_subscription_payment( $amount, $order, false, false );

		$final_order   = wc_get_order( $order_id );
		$note_contents = array_map(
			static function ( $note ) {
				return $note->content;
			},
			wc_get_order_notes( [ 'order_id' => $order_id ] )
		);

		$this->assertEquals( OrderStatus::FAILED, $final_order->get_status() );
		$this->assertEquals( 'ch_mock', $final_order->get_transaction_id() );
		$this->assertNotEmpty(
			preg_grep( '/pending/i', $note_contents ),
			'Failed asserting that an order note mentions the pending payment. Notes: ' . implode( ' | ', $note_contents )
		);
		// Assert: Our hook was called once.
		$this->assertEquals( 1, $mock_action_process_payment->get_call_count() );
		// Assert: Only our hook was called.
		$this->assertEquals( [ 'wc_gateway_stripe_process_payment_authentication_required' ], $mock_action_process_payment->get_tags() );
	}

	/**
	 * TESTS FOR PRE-ORDERS.
	 */

	/**
	 * Prepaid pre-orders require a usable charge before entering the pre-order lifecycle.
	 *
	 * @dataProvider provide_reused_intent_charge_states
	 * @param array  $charge_properties Refund or dispute state of the charge.
	 * @param string $expected_result Expected payment result.
	 */
	public function test_pre_order_payment_charge_validation( array $charge_properties, string $expected_result ) {
		$payment_intent_id = 'pi_mock';
		$payment_method_id = 'pm_mock';
		$customer_id       = 'cus_mock';
		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();

		list( $amount, $description, $metadata, $currency ) = $this->get_order_details( $order );
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$payment_method_mock                     = self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;
		$payment_method_mock['id']               = $payment_method_id;
		$payment_method_mock['customer']         = $customer_id;
		$payment_method_mock['card']['exp_year'] = intval( gmdate( 'Y' ) ) + 1;

		$payment_intent_mock                       = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$payment_intent_mock['id']                 = $payment_intent_id;
		$payment_intent_mock['amount']             = $amount;
		$payment_intent_mock['currency']           = $currency;
		$payment_intent_mock['last_payment_error'] = [];
		$payment_intent_mock['payment_method']     = $payment_method_mock;
		$payment_intent_mock['latest_charge']      = 'ch_mock';

		// Mock order has pre-order product.
		$this->mock_gateway->expects( $this->any() )
			->method( 'has_pre_order' )
			->with( $order_id )
			->will( $this->returnValue( true ) );

		// An order is supplied on the confirmation path, so the cart is not consulted.
		$this->mock_gateway->expects( $this->never() )
			->method( 'is_pre_order_item_in_cart' );

		$this->mock_gateway->expects( $this->once() )
			->method( 'is_pre_order_product_charged_upfront' )
			->will( $this->returnValue( true ) );

		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( "payment_intents/$payment_intent_id?expand[]=payment_method" )
			->will(
				$this->returnValue(
					$this->array_to_object( $payment_intent_mock )
				)
			);
		$this->mock_gateway->expects( $this->any() )
			->method( 'get_stripe_customer_from_order' )
			->with( wc_get_order( $order_id ) )
			->will(
				$this->returnValue( $this->mock_stripe_customer )
			);

		$this->mock_gateway->expects( $this->any() )
			->method( 'has_pre_order_charged_upon_release' )
			->with( wc_get_order( $order_id ) )
			->will( $this->returnValue( true ) );

		$this->mock_gateway->expects( 'success' === $expected_result ? $this->once() : $this->never() )
			->method( 'mark_order_as_pre_ordered' );

		$charge = array_merge(
			[
				'id'                     => 'ch_mock',
				'captured'               => true,
				'status'                 => 'succeeded',
				'payment_method_details' => $payment_method_mock,
			],
			$charge_properties
		);
		$this->mock_gateway
			->expects( $this->exactly( 'success' === $expected_result ? 3 : 2 ) )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( $this->array_to_object( $charge ) );

		if ( 'success' !== $expected_result ) {
			$this->expectException( WC_Stripe_Exception::class );
			$this->mock_gateway->process_order_for_confirmed_intent( $order, $payment_intent_id, false );
			return;
		}

		$this->mock_gateway->process_upe_redirect_payment( $order_id, $payment_intent_id, false );

		$final_order  = wc_get_order( $order_id );
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$this->assertEquals( 'Credit / Debit Card', $final_order->get_payment_method_title() );
		$this->assertEquals( $payment_method_id, $order_helper->get_stripe_source_id( $final_order ) );
		$this->assertEquals( $customer_id, $order_helper->get_stripe_customer_id( $final_order ) );
		$this->assertEquals( $payment_intent_id, $order_helper->get_stripe_intent_id( $final_order ) );
		$this->assertTrue( (bool) $order_helper->get_stripe_upe_redirect_processed( $final_order ) );
	}

	/**
	 * Pre-order with no required payment uses setup intents.
	 */
	public function test_pre_order_without_payment_uses_setup_intents() {
		$setup_intent_id   = 'seti_mock';
		$payment_method_id = 'pm_mock';
		$customer_id       = 'cus_mock';
		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();

		$order->set_total( 0 );
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$payment_method_mock                     = self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;
		$payment_method_mock['id']               = $payment_method_id;
		$payment_method_mock['customer']         = $customer_id;
		$payment_method_mock['card']['exp_year'] = intval( gmdate( 'Y' ) ) + 1;

		$setup_intent_mock                   = self::MOCK_CARD_SETUP_INTENT_TEMPLATE;
		$setup_intent_mock['id']             = $setup_intent_id;
		$setup_intent_mock['payment_method'] = $payment_method_mock;
		$setup_intent_mock['latest_charge']  = [];

		$this->mock_gateway->expects( $this->any() )
			->method( 'get_stripe_customer_from_order' )
			->with( wc_get_order( $order_id ) )
			->will(
				$this->returnValue( $this->mock_stripe_customer )
			);

		// Mock order has pre-order product.
		$this->mock_gateway->expects( $this->any() )
			->method( 'has_pre_order' )
			->will( $this->returnValue( true ) );

		// An order is supplied on the confirmation path, so the cart is not consulted.
		$this->mock_gateway->expects( $this->never() )
			->method( 'is_pre_order_item_in_cart' );

		$this->mock_gateway->expects( $this->once() )
			->method( 'is_pre_order_product_charged_upfront' )
			->will( $this->returnValue( false ) );

		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( "setup_intents/$setup_intent_id?expand[]=payment_method&expand[]=latest_attempt" )
			->will(
				$this->returnValue(
					$this->array_to_object( $setup_intent_mock )
				)
			);

		$this->mock_gateway->expects( $this->once() )
			->method( 'mark_order_as_pre_ordered' );

		$this->mock_gateway->process_upe_redirect_payment( $order_id, $setup_intent_id, true );

		$final_order  = wc_get_order( $order_id );
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$this->assertEquals( $payment_method_id, $order_helper->get_stripe_source_id( $final_order ) );
		$this->assertEquals( $customer_id, $order_helper->get_stripe_customer_id( $final_order ) );
		$this->assertTrue( (bool) $order_helper->get_stripe_upe_redirect_processed( $final_order ) );
	}

	/**
	 * Paying a released charge-upon-release pre-order from the pay page: the post-3DS
	 * confirmation runs outside the order-pay endpoint and must still record the payment.
	 */
	public function test_released_pre_order_confirmed_payment_intent_records_the_payment() {
		$payment_intent_id = 'pi_mock';
		$payment_method_id = 'pm_mock';
		$customer_id       = 'cus_mock';
		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();

		list( $amount, $description, $metadata, $currency ) = $this->get_order_details( $order );
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$payment_method_mock                     = self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;
		$payment_method_mock['id']               = $payment_method_id;
		$payment_method_mock['customer']         = $customer_id;
		$payment_method_mock['card']['exp_year'] = intval( gmdate( 'Y' ) ) + 1;

		$payment_intent_mock                       = self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE;
		$payment_intent_mock['id']                 = $payment_intent_id;
		$payment_intent_mock['amount']             = $amount;
		$payment_intent_mock['currency']           = $currency;
		$payment_intent_mock['last_payment_error'] = [];
		$payment_intent_mock['payment_method']     = $payment_method_mock;
		$payment_intent_mock['latest_charge']      = 'ch_mock';

		// Released charge-upon-release pre-order, no cart (pay page).
		$this->mock_gateway->method( 'has_pre_order' )->willReturn( true );
		$this->mock_gateway->method( 'is_pre_order_completed' )->willReturn( true );
		$this->mock_gateway->method( 'is_pre_order_item_in_cart' )->willReturn( false );
		$this->mock_gateway->method( 'is_pre_order_product_charged_upfront' )->willReturn( false );
		$this->mock_gateway->method( 'has_pre_order_charged_upon_release' )->willReturn( true );
		$this->mock_gateway->method( 'get_stripe_customer_from_order' )->willReturn( $this->mock_stripe_customer );

		$this->mock_gateway->expects( $this->once() )
			->method( 'stripe_request' )
			->with( "payment_intents/$payment_intent_id?expand[]=payment_method" )
			->willReturn( $this->array_to_object( $payment_intent_mock ) );

		$charge = [
			'id'                     => 'ch_mock',
			'captured'               => true,
			'status'                 => 'succeeded',
			'payment_method_details' => $payment_method_mock,
		];
		$this->mock_gateway->method( 'get_latest_charge_from_intent' )->willReturn( $this->array_to_object( $charge ) );

		$this->mock_gateway->expects( $this->never() )
			->method( 'mark_order_as_pre_ordered' );

		// Called outside the order-pay endpoint, as the wc-ajax and redirect handlers do.
		$this->mock_gateway->process_order_for_confirmed_intent( $order, $payment_intent_id, false );

		$final_order  = wc_get_order( $order_id );
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		$this->assertEquals( OrderStatus::PROCESSING, $final_order->get_status() );
		$this->assertEquals( 'ch_mock', $final_order->get_transaction_id() );
		$this->assertEquals( $payment_intent_id, $order_helper->get_stripe_intent_id( $final_order ) );
	}

	/**
	 * Once an order is supplied, payment eligibility comes from that order. The cart only speaks
	 * on the checkout page, where no order exists yet, and never on the pay-for-order page.
	 *
	 * @dataProvider provider_is_payment_needed_cart_precedence
	 *
	 * @param string|null $order_kind                   'released-pre-order', 'pre-order-being-placed', 'regular', or null for no order.
	 * @param bool        $cart_product_charged_upfront Charge timing of the pre-order product (in the cart, and on the order when one is supplied).
	 * @param bool        $on_pay_for_order_page        Whether the request is a valid pay-for-order endpoint request.
	 * @param bool        $expected                     Expected return value of is_payment_needed().
	 */
	public function test_is_payment_needed_consults_the_cart_only_without_an_order( $order_kind, $cart_product_charged_upfront, $on_pay_for_order_page, $expected ) {
		// $cart_product_charged_upfront doubles as the order product's charge timing: at checkout
		// the order mirrors the cart, which is why the answer is unchanged there.
		global $wp, $wp_query;

		$order_id = null;
		if ( null !== $order_kind ) {
			$order_id = WC_Helper_Order::create_order( 0 )->get_id();
		}

		$this->mock_gateway->method( 'has_pre_order' )->willReturn( in_array( $order_kind, [ 'released-pre-order', 'pre-order-being-placed' ], true ) );
		$this->mock_gateway->method( 'is_pre_order_completed' )->willReturn( 'released-pre-order' === $order_kind );
		// With an order supplied the cart must not be read at all; without one it is the only source.
		$this->mock_gateway->expects( null === $order_kind ? $this->atLeastOnce() : $this->never() )
			->method( 'is_pre_order_item_in_cart' )
			->willReturn( true );
		$this->mock_gateway->method( 'is_pre_order_product_charged_upfront' )->willReturn( $cart_product_charged_upfront );

		$original_get             = $_GET;
		$original_wp_query_vars   = $wp->query_vars;
		$original_query_vars      = $wp_query->query_vars;
		$original_current_user_id = get_current_user_id();

		if ( $on_pay_for_order_page ) {
			// A valid guest pay-for-order request; the order is deliberately not passed to
			// is_payment_needed() so only the endpoint exclusion keeps the cart out.
			$endpoint_order              = WC_Helper_Order::create_order( 0 );
			$wp->query_vars['order-pay'] = $endpoint_order->get_id();
			$wp_query->set( 'order-pay', $endpoint_order->get_id() );
			$_GET['pay_for_order'] = 'true';
			$_GET['key']           = $endpoint_order->get_order_key();
			wp_set_current_user( 0 );
		}

		try {
			$this->assertSame( $expected, $this->mock_gateway->is_payment_needed( $order_id ) );
		} finally {
			$_GET                 = $original_get;
			$wp->query_vars       = $original_wp_query_vars;
			$wp_query->query_vars = $original_query_vars;
			wp_set_current_user( $original_current_user_id );
		}
	}

	/**
	 * Data provider: order kind, cart product charge timing, pay-for-order request, expected result.
	 *
	 * @return array<string, array{0: string|null, 1: bool, 2: bool, 3: bool}>
	 */
	public function provider_is_payment_needed_cart_precedence() {
		return [
			'released pre-order, charge-upon-release pre-order in cart' => [ 'released-pre-order', false, false, true ],
			'regular order, charge-upon-release pre-order in cart'      => [ 'regular', false, false, true ],
			'pre-order being placed at checkout, charge upon release'   => [ 'pre-order-being-placed', false, false, false ],
			'pre-order being placed at checkout, charge upfront'        => [ 'pre-order-being-placed', true, false, true ],
			'no order, charge-upfront pre-order in cart'                => [ null, true, false, true ],
			'no order, charge-upon-release pre-order in cart'           => [ null, false, false, false ],
			'pay-for-order request without order id, pre-order in cart' => [ null, true, true, false ],
		];
	}

	/**
	 * Test if `display_order_fee` and `display_order_payout` are called when viewing an order on the admin panel.
	 *
	 * @return void
	 */
	public function test_fees_actions_are_called_on_order_admin_page() {
		$order = WC_Helper_Order::create_order();

		$this->mock_gateway->expects( $this->once() )
			->method( 'display_order_fee' )
			->with( $order->get_id() );

		$this->mock_gateway->expects( $this->once() )
			->method( 'display_order_payout' )
			->with( $order->get_id() );

		do_action( 'woocommerce_admin_order_totals_after_total', $order->get_id() );
	}

	/**
	 * Both deferred-intent paths must reject oversized totals without completing the order.
	 *
	 * @dataProvider provide_oversized_checkout_totals
	 */
	public function test_process_payment_rejects_oversized_total( string $total, bool $use_confirmation_token ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( 'USD' );
		$order->set_total( $total );
		$order->save();

		$_POST                          = [
			'payment_method'               => 'stripe',
			'wc-stripe-payment-method'     => $use_confirmation_token ? '' : 'pm_mock',
			'wc-stripe-confirmation-token' => $use_confirmation_token ? 'ctoken_mock' : '',
		];
		$this->mock_gateway->oc_enabled = $use_confirmation_token;
		$this->mock_gateway->intent_controller->expects( $this->never() )->method( 'create_and_confirm_setup_intent' );
		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'create_and_confirm_payment_intent' );

		$response = $this->mock_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'failure', $response['result'] );
		$this->assertSame( 1, wc_notice_count( 'error' ) );
		$this->assertStringContainsString( 'The amount is too large to process with this payment method.', wc_get_notices( 'error' )[0]['notice'] );
		$order = wc_get_order( $order->get_id() );
		$this->assertFalse( $order->is_paid() );
		$this->assertNull( $order->get_date_paid() );
		$this->assertSame( '', $order->get_transaction_id() );
		wc_clear_notices();
	}

	public function provide_oversized_checkout_totals(): array {
		return [
			'payment method, Stripe limit'     => [ '10000000000.00', false ],
			'confirmation token, Stripe limit' => [ '10000000000.00', true ],
			'payment method, zero wrap'        => [ '184467440737095520.00', false ],
			'payment method, small wrap'       => [ '184467440737095600.00', false ],
			'confirmation token, zero wrap'    => [ '184467440737095520.00', true ],
			'confirmation token, small wrap'   => [ '184467440737095600.00', true ],
		];
	}

	/**
	 * The payment fragment refresh must remain usable before an oversized payment is rejected.
	 *
	 * @dataProvider provide_oversized_checkout_totals
	 */
	public function test_oversized_total_does_not_abort_payment_fragment( string $total, bool $oc_enabled ): void {
		$this->set_stripe_account_data(
			[
				'country'          => 'US',
				'default_currency' => 'usd',
				'capabilities'     => [
					'card_payments'   => 'active',
					'klarna_payments' => 'active',
				],
			]
		);
		$this->mock_payment_method_configurations( [ 'card', 'klarna' ] );
		WC()->cart->set_total( $total );
		$gateway                   = WC_Stripe::get_instance()->get_main_stripe_gateway();
		$original_oc_enabled       = $gateway->oc_enabled;
		$gateway->oc_enabled       = $oc_enabled;
		$gateways                  = WC()->payment_gateways()->payment_gateways();
		$bacs_enabled              = $gateways['bacs']->enabled;
		$gateways['bacs']->enabled = 'yes';

		ob_start();
		try {
			woocommerce_checkout_payment();
			$html = ob_get_contents();
			$this->assertStringContainsString( 'payment_method_bacs', $html );
			$this->assertStringContainsString( 'woocommerce-process-checkout-nonce', $html );
		} finally {
			ob_end_clean();
			WC()->cart->empty_cart();
			$gateway->oc_enabled       = $original_oc_enabled;
			$gateways['bacs']->enabled = $bacs_enabled;
		}
	}

	/**
	 * @dataProvider provide_pending_payment_intent_retries
	 *
	 * @param string $status Earlier intent status.
	 * @param string $outcome Stripe lookup/cancellation outcome.
	 * @param string $flow Checkout request type.
	 * @param string $old_payment_type Earlier payment method type.
	 * @param bool $creation_fails Whether the first creation fails before returning an intent.
	 */
	public function test_process_payment_deferred_intent_with_existing_intent( string $status, string $outcome, string $flow = 'payment_method', string $old_payment_type = 'card', bool $creation_fails = false ) {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->set_payment_method_title( 'Original payment' );
		$order->update_meta_data( '_stripe_intent_id', 'pi_old' );
		$order->update_meta_data( '_stripe_source_id', 'pm_old' );
		$order->update_meta_data( '_stripe_upe_payment_type', $old_payment_type );
		$order->update_meta_data( '_stripe_customer_id', 'cus_mock' );
		$order->save();

		$old_intent                       = (object) wp_parse_args(
			[
				'id'                   => 'pi_old',
				'currency'             => strtolower( $order->get_currency() ),
				'payment_method'       => 'pm_mock',
				'status'               => $status,
				'amount'               => WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() ),
				'payment_method_types' => 'card' === $old_payment_type ? [ 'card', 'link' ] : [ $old_payment_type ],
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);
		$new_intent                       = clone $old_intent;
		$new_intent->id                   = 'pi_new';
		$new_intent->status               = WC_Stripe_Intent_Status::REQUIRES_ACTION;
		$new_intent->payment_method       = 'pm_mock';
		$new_intent->payment_method_types = [ 'card' ];

		$_POST = [
			'payment_method'           => 'stripe',
			'wc-stripe-payment-method' => 'pm_mock',
		];
		if ( 'saved_payment_method' === $flow ) {
			$this->set_postvars_for_saved_payment_method();
		} elseif ( 'payment_method' !== $flow ) {
			$_POST['wc-stripe-payment-method']     = '';
			$_POST['wc-stripe-confirmation-token'] = 'ctoken_mock';
		}
		if ( 'dpm' === $flow ) {
			$this->mock_gateway->oc_enabled = true;
			PMC_Test_Helper::enable_pmc( true );
			$this->mock_payment_method_configurations( [ 'card' ] );
		}

		$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock' );
		$raced_payment  = 0 === strpos( $outcome, 'raced_' );
		$missing_intent = 'lookup_missing' === $outcome;
		$proceed        = in_array( $outcome, [ 'success', 'reuse', 'timeout_canceled', 'lookup_missing', 'cancel_missing_canceled' ], true );
		$this->mock_gateway->expects( $proceed ? $this->any() : $this->never() )
			->method( 'get_intent_from_order' )
			->willReturn( $missing_intent || ( $raced_payment && 'raced_success' !== $outcome ) ? false : $old_intent );
		$cancel_calls   = 0;
		$intent_lookups = 0;
		$this->mock_gateway->method( 'stripe_request' )->willReturnCallback(
			function ( $path, $params = null ) use ( $order, $old_intent, $outcome, &$cancel_calls, &$intent_lookups ) {
				if ( 'payment_methods/pm_mock' === $path ) {
					return (object) self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;
				}
				if ( 'payment_intents/pi_old' === $path ) {
					++$intent_lookups;
					if ( 'reread_missing' === $outcome && $intent_lookups > 1 ) {
						return (object) [ 'error' => (object) [ 'code' => 'resource_missing' ] ];
					}
					if ( 'lookup_throws' === $outcome ) {
						throw new WC_Stripe_Exception( 'Lookup timed out.' );
					}
					if ( 'lookup_wrong_id' === $outcome ) {
						return (object) [
							'id'     => 'pi_other',
							'status' => 'requires_action',
						];
					}
					if ( 'lookup_no_error_code' === $outcome ) {
						return (object) [ 'error' => (object) [ 'message' => 'Not found' ] ];
					}
					if ( in_array( $outcome, [ 'lookup_error', 'lookup_missing' ], true ) ) {
						return (object) [ 'error' => (object) [ 'code' => 'lookup_missing' === $outcome ? 'resource_missing' : 'api_error' ] ];
					}
					if ( 'lookup_null' === $outcome ) {
						return null;
					}
					return $old_intent;
				}
				$this->assertSame( 'payment_intents/pi_old/cancel', $path );
				$this->assertSame( [], $params );
				++$cancel_calls;
				if ( 'throws' === $outcome ) {
					throw new WC_Stripe_Exception( 'Request timed out.' );
				}
				if ( 'timeout_canceled' === $outcome ) {
					$old_intent->status = WC_Stripe_Intent_Status::CANCELED;
					throw new WC_Stripe_Exception( 'Request timed out.' );
				}
				if ( 0 === strpos( $outcome, 'raced_' ) && 'raced_success' !== $outcome ) {
					$old_intent->status = substr( $outcome, strlen( 'raced_' ) );
					return (object) [ 'error' => (object) [ 'message' => 'Payment already submitted' ] ];
				}
				if ( 'raced_success' === $outcome ) {
					$old_intent->status = WC_Stripe_Intent_Status::SUCCEEDED;
					// A webhook may settle the original payment before the cancel response arrives.
					$fresh_order = wc_get_order( $order->get_id() );
					$fresh_order->payment_complete( 'ch_old' );
					return (object) [ 'error' => (object) [ 'message' => 'Payment already succeeded' ] ];
				}
				if ( in_array( $outcome, [ 'error', 'reread_missing' ], true ) ) {
					return (object) [ 'error' => (object) [ 'message' => 'Cancellation failed' ] ];
				}
				if ( 0 === strpos( $outcome, 'cancel_missing_' ) ) {
					if ( 'cancel_missing_canceled' === $outcome ) {
						$old_intent->status = WC_Stripe_Intent_Status::CANCELED;
					}
					return (object) [ 'error' => (object) [ 'code' => 'resource_missing' ] ];
				}
				if ( 'null' === $outcome ) {
					return null;
				}
				if ( 'wrong_id' === $outcome ) {
					return (object) [
						'id'     => 'pi_other',
						'status' => WC_Stripe_Intent_Status::CANCELED,
					];
				}
				if ( 'wrong_status' === $outcome ) {
					return $old_intent;
				}
				$old_intent->status = WC_Stripe_Intent_Status::CANCELED;
				return $old_intent;
			}
		);

		$reuse             = 'reuse' === $outcome;
		$creation_attempts = 0;
		$this->mock_gateway->intent_controller
			->expects( $proceed && ! $reuse ? $this->exactly( $creation_fails ? 2 : 1 ) : $this->never() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturnCallback(
				function ( $information ) use ( $order, $old_intent, $new_intent, $flow, $missing_intent, $creation_fails, &$creation_attempts ) {
					$this->assertSame( 'pi_old', wc_get_order( $order->get_id() )->get_meta( '_stripe_intent_id' ) );
					if ( ! $missing_intent ) {
						$this->assertSame( WC_Stripe_Intent_Status::CANCELED, $old_intent->status );
					}
					if ( $creation_fails && 1 === ++$creation_attempts ) {
						throw new WC_Stripe_Exception( 'Creation failed without an intent.' );
					}
					$this->assertSame( 'dpm' === $flow, ! empty( $information['automatic_payment_methods'] ) );
					return $new_intent;
				}
			);
		$this->mock_gateway->intent_controller
			->expects( $reuse ? $this->once() : $this->never() )
			->method( 'update_and_confirm_payment_intent' )
			->willReturn( $old_intent );

		// Use the real order lock to verify early failures release it.
		WC_Stripe_Order_Helper::set_instance( new WC_Stripe_Order_Helper() );
		try {
			if ( $creation_fails ) {
				$failed_response = $this->mock_gateway->process_payment( $order->get_id() );
				$failed_order    = wc_get_order( $order->get_id() );
				$this->assertSame( 'failure', $failed_response['result'] );
				$this->assertSame( 'pi_old', $failed_order->get_meta( '_stripe_intent_id' ) );
				$this->assertSame( OrderStatus::FAILED, $failed_order->get_status() );
				$this->assertEmpty( WC_Stripe_Order_Helper::get_instance()->get_order_existing_payment_lock( $failed_order ) );
			}
			$response = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			$_POST = [];
		}

		$processed_order = wc_get_order( $order->get_id() );
		$this->assertSame( $proceed ? 'success' : 'failure', $response['result'] );
		if ( ! $proceed ) {
			$this->assertSame( 'Original payment', $processed_order->get_payment_method_title() );
			$this->assertSame( 'pm_old', $processed_order->get_meta( '_stripe_source_id' ) );
			$this->assertSame( $old_payment_type, $processed_order->get_meta( '_stripe_upe_payment_type' ) );
			$this->assertSame( 'cus_mock', $processed_order->get_meta( '_stripe_customer_id' ) );
		}
		$this->assertSame( $proceed && ! $reuse ? 'pi_new' : 'pi_old', $processed_order->get_meta( '_stripe_intent_id' ) );
		$this->assertSame( 'raced_success' === $outcome ? OrderStatus::PROCESSING : ( $creation_fails ? OrderStatus::FAILED : OrderStatus::PENDING ), $processed_order->get_status() );
		$this->assertEmpty( WC_Stripe_Order_Helper::get_instance()->get_order_existing_payment_lock( $processed_order ) );
		$this->assertSame( $reuse || 0 === strpos( $outcome, 'lookup_' ) ? 0 : 1, $cancel_calls );
		if ( 'reread_missing' === $outcome || 0 === strpos( $outcome, 'cancel_missing_' ) ) {
			$this->assertSame( 'cancel_missing_canceled' === $outcome ? 3 : 2, $intent_lookups );
		}
	}

	/**
	 * Invalid replacement details must not retire the payment the shopper can still complete.
	 *
	 * @dataProvider provide_invalid_replacement_payments
	 * @param string $failure Replacement validation failure.
	 */
	public function test_invalid_replacement_preserves_original_payment( string $failure ): void {
		$order = WC_Helper_Order::create_order();
		$order->update_meta_data( '_stripe_intent_id', 'pi_old' );
		$order->update_meta_data( '_stripe_source_id', 'pm_old' );
		$order->update_meta_data( '_stripe_upe_payment_type', 'us_bank_account' );
		$order->update_meta_data( '_stripe_customer_id', 'cus_mock' );
		if ( 'minimum' === $failure ) {
			$order->set_total( '0.01' );
		}
		$order->save();

		$_POST                         = [
			'payment_method'           => 'stripe',
			'wc-stripe-payment-method' => 'pm_mock',
		];
		$payment_method                = $this->array_to_object( self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE );
		$payment_method->card->funding = 'prepaid';
		$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock' );
		$this->mock_gateway->expects( $this->once() )->method( 'stripe_request' )
			->with( 'payment_methods/pm_mock' )->willReturn( $payment_method );
		$this->mock_gateway->intent_controller->expects( $this->never() )->method( 'create_and_confirm_payment_intent' );
		if ( 'prepaid' === $failure ) {
			add_filter( 'wc_stripe_allow_prepaid_card', '__return_false' );
		}
		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			remove_filter( 'wc_stripe_allow_prepaid_card', '__return_false' );
			$_POST = [];
		}
		$this->assertSame( 'failure', $result['result'] );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'pi_old', $order->get_meta( '_stripe_intent_id' ) );
		$this->assertSame( 'pm_old', $order->get_meta( '_stripe_source_id' ) );
		$this->assertSame( 'us_bank_account', $order->get_meta( '_stripe_upe_payment_type' ) );
		$this->assertSame( 'cus_mock', $order->get_meta( '_stripe_customer_id' ) );
	}

	public function test_whitespace_confirmation_token_preserves_original_payment(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->set_payment_method_title( 'Original payment' );
		$order->update_meta_data( '_stripe_intent_id', 'pi_old' );
		$order->update_meta_data( '_stripe_source_id', 'pm_old' );
		$order->update_meta_data( '_stripe_upe_payment_type', 'us_bank_account' );
		$order->update_meta_data( '_stripe_customer_id', 'cus_mock' );
		$order->save();

		$_POST = [
			'payment_method'               => 'stripe',
			'wc-stripe-payment-method'     => '',
			'wc-stripe-confirmation-token' => '   ',
		];

		$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock' );
		$this->mock_gateway->expects( $this->never() )->method( 'stripe_request' );
		$this->mock_gateway->expects( $this->never() )->method( 'get_intent_from_order' );
		$this->mock_gateway->intent_controller->expects( $this->never() )->method( 'create_and_confirm_payment_intent' );
		$this->mock_gateway->intent_controller->expects( $this->never() )->method( 'update_and_confirm_payment_intent' );
		$this->mock_gateway->intent_controller->expects( $this->never() )->method( 'create_and_confirm_setup_intent' );

		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			$_POST = [];
		}

		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( OrderStatus::FAILED, $order->get_status() );
		$this->assertSame( 'Original payment', $order->get_payment_method_title() );
		$this->assertSame( 'pi_old', $order->get_meta( '_stripe_intent_id' ) );
		$this->assertSame( 'pm_old', $order->get_meta( '_stripe_source_id' ) );
		$this->assertSame( 'us_bank_account', $order->get_meta( '_stripe_upe_payment_type' ) );
		$this->assertSame( 'cus_mock', $order->get_meta( '_stripe_customer_id' ) );
	}

	/**
	 * @dataProvider provide_unusable_replacement_payment_methods
	 * @param mixed $response Stripe response for the replacement.
	 * @param bool $saved Whether the shopper selected a saved method.
	 */
	public function test_unusable_replacement_payment_method_preserves_original( $response, bool $saved ): void {
		if ( $saved ) {
			$this->set_postvars_for_saved_payment_method();
		} else {
			$_POST = [
				'payment_method'           => 'stripe',
				'wc-stripe-payment-method' => 'pm_mock',
			];
		}
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		$order->set_payment_method_title( 'Original payment' );
		$order->update_meta_data( '_stripe_intent_id', 'pi_old' );
		$order->update_meta_data( '_stripe_source_id', 'pm_old' );
		$order->update_meta_data( '_stripe_upe_payment_type', 'us_bank_account' );
		$order->update_meta_data( '_stripe_customer_id', 'cus_mock' );
		$order->save();

		$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock' );
		$this->mock_gateway->expects( $this->once() )->method( 'stripe_request' )
			->with( 'payment_methods/pm_mock' )->willReturn( $response );
		$this->mock_gateway->expects( $this->never() )->method( 'get_intent_from_order' );
		$this->mock_gateway->expects( $this->never() )->method( 'update_saved_payment_method_address' );
		$this->mock_gateway->intent_controller->expects( $this->never() )->method( 'create_and_confirm_payment_intent' );
		$this->mock_gateway->intent_controller->expects( $this->never() )->method( 'update_and_confirm_payment_intent' );
		$this->mock_gateway->intent_controller->expects( $this->never() )->method( 'create_and_confirm_setup_intent' );

		WC_Stripe_Order_Helper::set_instance( new WC_Stripe_Order_Helper() );
		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			$_POST = [];
		}
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 'failure', $result['result'] );
		$this->assertSame( OrderStatus::PENDING, $order->get_status() );
		$this->assertSame( 'Original payment', $order->get_payment_method_title() );
		$this->assertSame( 'pi_old', $order->get_meta( '_stripe_intent_id' ) );
		$this->assertSame( 'pm_old', $order->get_meta( '_stripe_source_id' ) );
		$this->assertSame( 'us_bank_account', $order->get_meta( '_stripe_upe_payment_type' ) );
		$this->assertSame( 'cus_mock', $order->get_meta( '_stripe_customer_id' ) );
		$this->assertEmpty( WC_Stripe_Order_Helper::get_instance()->get_order_existing_payment_lock( $order ) );
		$this->assertFalse( get_option( $this->get_payment_method_lock_option_name( 'pm_mock' ), false ) );
	}

	public function provide_unusable_replacement_payment_methods(): array {
		$responses = [
			'error'          => (object) [ 'error' => (object) [ 'code' => 'resource_missing' ] ],
			'null'           => null,
			'WP_Error'       => new WP_Error( 'http_request_failed', 'Unavailable' ),
			'array'          => [
				'id'   => 'pm_mock',
				'type' => 'card',
			],
			'string'         => 'unavailable',
			'missing ID'     => (object) [ 'type' => 'card' ],
			'wrong ID'       => (object) [
				'id'   => 'pm_other',
				'type' => 'card',
			],
			'missing type'   => (object) [ 'id' => 'pm_mock' ],
			'empty type'     => (object) [
				'id'   => 'pm_mock',
				'type' => '',
			],
			'nonstring type' => (object) [
				'id'   => 'pm_mock',
				'type' => [ 'card' ],
			],
			'false error'    => (object) [
				'id'    => 'pm_mock',
				'type'  => 'card',
				'error' => false,
			],
		];
		$cases     = [];
		foreach ( $responses as $name => $response ) {
			$cases[ 'new ' . $name ]   = [ $response, false ];
			$cases[ 'saved ' . $name ] = [ $response, true ];
		}
		return $cases;
	}

	/**
	 * @dataProvider provide_replacement_validation_exclusions
	 * @param string $payment_method_id Selected identifier.
	 * @param bool $stored_intent Whether an earlier intent is associated.
	 * @param bool $payment_needed Whether this order needs a payment.
	 */
	public function test_replacement_validation_preserves_existing_flows( string $payment_method_id, bool $stored_intent, bool $payment_needed ): void {
		$_POST = [
			'payment_method'           => 'stripe',
			'wc-stripe-payment-method' => $payment_method_id,
		];
		$order = WC_Helper_Order::create_order();
		$order->set_status( OrderStatus::PENDING );
		if ( ! $payment_needed ) {
			$order->set_total( 0 );
		}
		if ( $stored_intent ) {
			$order->update_meta_data( '_stripe_intent_id', 'pi_old' );
		}
		$order->save();
		$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock' );
		$this->mock_gateway->method( 'get_intent_from_order' )->willReturn( false );
		$this->mock_gateway->method( 'stripe_request' )->willReturnCallback(
			function ( $path ) use ( $payment_method_id ) {
				if ( 'payment_methods/' . $payment_method_id === $path ) {
					return (object) [ 'error' => (object) [ 'code' => 'resource_missing' ] ];
				}
				$this->assertSame( 'payment_intents/pi_old', $path );
				return (object) [
					'id'     => 'pi_old',
					'status' => 'canceled',
				];
			}
		);
		$intent = $this->array_to_object(
			array_merge(
				self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE,
				[
					'id'             => 'pi_new',
					'status'         => 'requires_action',
					'payment_method' => $payment_method_id,
				]
			)
		);
		$this->mock_gateway->intent_controller->expects( $payment_needed ? $this->once() : $this->never() )
			->method( 'create_and_confirm_payment_intent' )->willReturn( $intent );
		$this->mock_gateway->intent_controller->expects( $payment_needed ? $this->never() : $this->once() )
			->method( 'create_and_confirm_setup_intent' )->willReturn( (object) array_merge( self::MOCK_CARD_SETUP_INTENT_TEMPLATE, [ 'id' => 'seti_new' ] ) );
		$this->mock_gateway->intent_controller->expects( $this->never() )->method( 'update_and_confirm_payment_intent' );

		// Source preparation uses its own endpoint; the redundant PaymentMethods lookup above fails.
		$source_prepared    = false;
		$preparation_filter = function ( $response, $args, $url ) use ( $payment_method_id, &$source_prepared ) {
			if ( WC_Stripe_API::ENDPOINT . 'sources/src_mock' === $url ) {
				$source_prepared = true;
				return [
					'response' => [ 'code' => 200 ],
					'body'     => wp_json_encode(
						array_merge(
							self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE,
							[
								'id'     => $payment_method_id,
								'object' => 'source',
							]
						)
					),
				];
			}
			return $response;
		};
		add_filter( 'pre_http_request', $preparation_filter, 10, 3 );
		WC_Stripe_Order_Helper::set_instance( new WC_Stripe_Order_Helper() );
		try {
			$result = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			remove_filter( 'pre_http_request', $preparation_filter );
			$_POST = [];
		}
		$this->assertSame( 'src_mock' === $payment_method_id, $source_prepared );
		$this->assertSame( 'success', $result['result'] );
		$this->assertEmpty( WC_Stripe_Order_Helper::get_instance()->get_order_existing_payment_lock( wc_get_order( $order->get_id() ) ) );
	}

	public function provide_replacement_validation_exclusions(): array {
		return [
			'first attempt' => [ 'pm_mock', false, true ],
			'zero cost'     => [ 'pm_mock', true, false ],
			'legacy source' => [ 'src_mock', true, true ],
			'legacy card'   => [ 'card_mock', true, true ],
		];
	}

	public function provide_invalid_replacement_payments(): array {
		return [
			'prepaid card'   => [ 'prepaid' ],
			'minimum amount' => [ 'minimum' ],
		];
	}

	public function provide_pending_payment_intent_retries(): array {
		return [
			'3DS retry'                                           => [ 'requires_action', 'success' ],
			'unconfirmed retry'                                   => [ 'requires_confirmation', 'success' ],
			'ACH to card retry'                                   => [ 'requires_action', 'success', 'payment_method', 'us_bank_account' ],
			'confirmation token retry'                            => [ 'requires_action', 'success', 'confirmation_token' ],
			'saved method retry'                                  => [ 'requires_action', 'success', 'saved_payment_method' ],
			'DPM retry'                                           => [ 'requires_action', 'success', 'dpm' ],
			'compatible declined intent'                          => [ 'requires_payment_method', 'reuse' ],
			'missing intent'                                      => [ 'requires_action', 'lookup_missing' ],
			'token missing intent'                                => [ 'requires_action', 'lookup_missing', 'confirmation_token' ],
			'DPM missing intent'                                  => [ 'requires_action', 'lookup_missing', 'dpm' ],
			'missing intent creation fails then recovers'         => [ 'requires_action', 'lookup_missing', 'payment_method', 'card', true ],
			'token missing creation fails then recovers'          => [ 'requires_action', 'lookup_missing', 'confirmation_token', 'card', true ],
			'missing after cancellation'                          => [ 'requires_action', 'reread_missing' ],
			'token missing after cancellation'                    => [ 'requires_action', 'reread_missing', 'confirmation_token' ],
			'missing cancel with pending reread'                  => [ 'requires_action', 'cancel_missing_pending' ],
			'missing cancel with canceled reread'                 => [ 'requires_action', 'cancel_missing_canceled' ],
			'lookup timeout'                                      => [ 'requires_action', 'lookup_throws' ],
			'lookup wrong ID'                                     => [ 'requires_action', 'lookup_wrong_id' ],
			'lookup error without code'                           => [ 'requires_action', 'lookup_no_error_code' ],
			'token lookup error'                                  => [ 'requires_action', 'lookup_error', 'confirmation_token' ],
			'token lookup returned null'                          => [ 'requires_action', 'lookup_null', 'confirmation_token' ],
			'lookup error'                                        => [ 'requires_action', 'lookup_error' ],
			'lookup returned null'                                => [ 'requires_action', 'lookup_null' ],
			'ACH to card cancel failure'                          => [ 'requires_action', 'error', 'payment_method', 'us_bank_account' ],
			'ACH to token cancel failure'                         => [ 'requires_action', 'error', 'confirmation_token', 'us_bank_account' ],
			'cancel error'                                        => [ 'requires_action', 'error' ],
			'timeout after cancel succeeded'                      => [ 'requires_action', 'timeout_canceled' ],
			'token timeout after cancel'                          => [ 'requires_action', 'timeout_canceled', 'confirmation_token' ],
			'cancel timeout'                                      => [ 'requires_action', 'throws' ],
			'cancel returned null'                                => [ 'requires_action', 'null' ],
			'cancel returned wrong ID'                            => [ 'requires_action', 'wrong_id' ],
			'cancel not confirmed'                                => [ 'requires_action', 'wrong_status' ],
			'original payment won race'                           => [ 'requires_action', 'raced_success' ],
			'token cancellation race'                             => [ 'requires_action', 'raced_success', 'confirmation_token' ],
			'payment_method succeeded without webhook'            => [ 'requires_action', 'raced_succeeded', 'payment_method' ],
			'payment_method processing without webhook'           => [ 'requires_action', 'raced_processing', 'payment_method' ],
			'payment_method requires_capture without webhook'     => [ 'requires_action', 'raced_requires_capture', 'payment_method' ],
			'confirmation_token succeeded without webhook'        => [ 'requires_action', 'raced_succeeded', 'confirmation_token' ],
			'confirmation_token processing without webhook'       => [ 'requires_action', 'raced_processing', 'confirmation_token' ],
			'confirmation_token requires_capture without webhook' => [ 'requires_action', 'raced_requires_capture', 'confirmation_token' ],
		];
	}

	/**
	 * A Dynamic Payment Methods intent must never be reused on retry: `automatic_payment_methods`
	 * is create-time only, and Stripe fills the intent's `payment_method_types` from the merchant's
	 * configuration — so the compatibility check matches and the retry would send
	 * `payment_method_types` to an intent that was never created with them.
	 *
	 * @return void
	 */
	public function test_process_payment_intent_for_order_does_not_reuse_a_dynamic_payment_methods_intent() {
		$order = WC_Helper_Order::create_order();

		// An intent Stripe returned for a DPM create: it carries the full configuration list, so the
		// reuse compatibility check would consider it a match for a plain [ 'card' ] request.
		$existing_intent = (object) wp_parse_args(
			[
				'id'                   => 'pi_dpm_existing',
				'payment_method'       => 'pm_mock',
				'payment_method_types' => [ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::KLARNA ],
				'status'               => WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD,
				'amount'               => WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() ),
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);

		$this->mock_gateway->method( 'get_intent_from_order' )->willReturn( $existing_intent );
		$this->mock_gateway->method( 'stripe_request' )->willReturn( $existing_intent );

		// The retry must go to create, never to update: update would re-send payment_method_types.
		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'update_and_confirm_payment_intent' );
		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $existing_intent );

		$payment_information = [
			'payment_method_types'      => [ WC_Stripe_Payment_Methods::CARD ],
			'automatic_payment_methods' => true,
			'order'                     => $order,
		];

		$method = new ReflectionMethod( WC_Stripe_UPE_Payment_Gateway::class, 'process_payment_intent_for_order' );
		$method->setAccessible( true );
		$method->invoke( $this->mock_gateway, $order, $payment_information );
	}

	/**
	 * A non-DPM retry (express wallet, saved token) must not reuse a stored Dynamic Payment Methods
	 * intent: its confirm sends no `return_url`, which `allow_redirects: always` requires.
	 *
	 * @dataProvider provide_non_dpm_retry_payment_information
	 *
	 * @param array $payment_information The non-DPM retry request.
	 */
	public function test_process_payment_intent_for_order_does_not_reuse_a_stored_dynamic_payment_methods_intent_for_a_non_dpm_retry( array $payment_information ) {
		$order                        = WC_Helper_Order::create_order();
		$payment_information['order'] = $order;
		$existing_intent              = $this->get_declined_card_intent_fixture( $order, true );

		$new_intent = (object) wp_parse_args(
			[
				'id'                   => 'pi_new_card_only',
				'payment_method_types' => [ WC_Stripe_Payment_Methods::CARD ],
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);

		$this->mock_gateway->method( 'get_intent_from_order' )->willReturn( $existing_intent );
		$this->mock_gateway->method( 'stripe_request' )->willReturn( $existing_intent );

		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'update_and_confirm_payment_intent' );
		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $new_intent );

		$method = new ReflectionMethod( WC_Stripe_UPE_Payment_Gateway::class, 'process_payment_intent_for_order' );
		$method->setAccessible( true );
		$result = $method->invoke( $this->mock_gateway, $order, $payment_information );

		$this->assertSame( 'pi_new_card_only', $result->id );
		$this->assertSame( 'pi_new_card_only', WC_Stripe_Order_Helper::get_instance()->get_stripe_intent_id( wc_get_order( $order->get_id() ) ) );
	}

	/**
	 * Data provider for test_process_payment_intent_for_order_does_not_reuse_a_stored_dynamic_payment_methods_intent_for_a_non_dpm_retry.
	 *
	 * @return array
	 */
	public function provide_non_dpm_retry_payment_information(): array {
		return [
			'express wallet retry' => [
				[
					'payment_method_types'          => [ WC_Stripe_Payment_Methods::CARD ],
					'selected_payment_type'         => WC_Stripe_Payment_Methods::CARD,
					'is_using_saved_payment_method' => false,
				],
			],
			'saved card retry'     => [
				[
					'payment_method_types'          => [ WC_Stripe_Payment_Methods::CARD ],
					'selected_payment_type'         => WC_Stripe_Payment_Methods::CARD,
					'is_using_saved_payment_method' => true,
				],
			],
		];
	}

	/**
	 * Control for the test above: the same declined intent without Dynamic Payment Methods is still
	 * reused, so `automatic_payment_methods.enabled` is what blocks the reuse, not the fixture's shape.
	 */
	public function test_process_payment_intent_for_order_reuses_a_compatible_non_dynamic_payment_methods_intent() {
		$order           = WC_Helper_Order::create_order();
		$existing_intent = $this->get_declined_card_intent_fixture( $order, false );

		$payment_information = [
			'payment_method_types'          => [ WC_Stripe_Payment_Methods::CARD ],
			'selected_payment_type'         => WC_Stripe_Payment_Methods::CARD,
			'is_using_saved_payment_method' => false,
			'order'                         => $order,
		];

		$this->mock_gateway->method( 'get_intent_from_order' )->willReturn( $existing_intent );
		$this->mock_gateway->method( 'stripe_request' )->willReturn( $existing_intent );

		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'create_and_confirm_payment_intent' );
		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'update_and_confirm_payment_intent' )
			->with( $existing_intent, $this->anything() )
			->willReturn( $existing_intent );

		$method = new ReflectionMethod( WC_Stripe_UPE_Payment_Gateway::class, 'process_payment_intent_for_order' );
		$method->setAccessible( true );
		$result = $method->invoke( $this->mock_gateway, $order, $payment_information );

		$this->assertSame( 'pi_declined_card', $result->id );
	}

	/**
	 * The intent a declined card attempt leaves on the order: `card` is in its types, the amount
	 * matches and the status still allows confirmation, so the reuse checks accept it unless it is
	 * a Dynamic Payment Methods intent.
	 *
	 * @param WC_Order $order                   The order the intent belongs to.
	 * @param bool     $dynamic_payment_methods Whether the intent was created with `automatic_payment_methods`.
	 * @return stdClass
	 */
	private function get_declined_card_intent_fixture( WC_Order $order, bool $dynamic_payment_methods ): stdClass {
		return (object) wp_parse_args(
			[
				'id'                        => 'pi_declined_card',
				'payment_method'            => 'pm_mock',
				'payment_method_types'      => [ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::LINK ],
				'automatic_payment_methods' => $dynamic_payment_methods
					? (object) [
						'enabled'         => true,
						'allow_redirects' => 'always',
					]
					: null,
				'status'                    => WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD,
				'amount'                    => WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() ),
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);
	}

	/**
	 * A usable charge prevents double payment; a reversed charge must allow a new payment.
	 *
	 * @dataProvider provide_reused_intent_charge_states
	 * @param array  $charge_properties Current refund or dispute state of the charge.
	 * @param string $expected_result Whether the existing charge can settle the order.
	 * @return void
	 * @throws Exception If test fails.
	 */
	public function test_process_payment_reuses_successful_payment_intent( array $charge_properties, string $expected_result ) {
		$customer_id  = 'cus_mock';
		$order        = WC_Helper_Order::create_order();
		$order_id     = $order->get_id();
		$reuse_intent = 'success' === $expected_result;
		$order->set_status( OrderStatus::FAILED );
		$order->set_transaction_id( 'ch_reused' );
		$order->update_meta_data( '_stripe_intent_id', 'pi_mock' );
		if ( ! empty( $charge_properties['disputed'] ) ) {
			WC_Stripe_Order_Helper::get_instance()->set_stripe_status_final( $order, true );
		}
		$order->save();

		$mock_intent = (object) wp_parse_args(
			[
				'id'                   => 'pi_mock',
				'payment_method'       => 'pm_mock',
				'payment_method_types' => [ WC_Stripe_Payment_Methods::CARD ],
				'amount'               => WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() ),
				'currency'             => strtolower( $order->get_currency() ),
				'charges'              => (object) [
					'data' => [
						(object) array_merge(
							[
								'id'       => 'ch_reused',
								'captured' => true,
								'status'   => 'succeeded',
							],
							$charge_properties
						),
					],
				],
				'status'               => WC_Stripe_Intent_Status::SUCCEEDED,
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);

		$mock_payment_method = (object) self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;
		$this->mock_gateway->method( 'get_latest_charge_from_intent' )->willReturnCallback(
			static function ( $intent ) {
				return $intent->charges->data[0];
			}
		);
		$new_intent          = clone $mock_intent;
		$new_intent->id      = 'pi_new';
		$new_intent->charges = (object) [
			'data' => [
				(object) [
					'id'       => 'ch_new',
					'captured' => true,
					'status'   => 'succeeded',
					'refunded' => false,
					'disputed' => false,
				],
			],
		];

		$_POST = [
			'payment_method'           => 'stripe',
			'wc-stripe-payment-method' => 'pm_mock',
		];

		// Mock that we find an existing successful intent on the order
		$this->mock_gateway
			->expects( $this->exactly( $reuse_intent ? 1 : 2 ) )
			->method( 'get_intent_from_order' )
			->willReturn( $mock_intent );

		// Mock both the payment method retrieval and payment intent retrieval
		$this->mock_gateway
			->expects( $this->exactly( 3 ) )
			->method( 'stripe_request' )
			->withConsecutive(
				[ 'payment_methods/pm_mock' ],
				[ "payment_intents/{$mock_intent->id}", null, null, 'POST' ],
				[ "payment_intents/{$mock_intent->id}", null, null, 'POST' ]
			)
			->willReturnOnConsecutiveCalls(
				$mock_payment_method,
				$mock_intent,
				$mock_intent
			);

		$this->mock_gateway->intent_controller
			->expects( $reuse_intent ? $this->never() : $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->with(
				$this->callback(
					static function ( $information ) {
						return 'pm_mock' === $information['payment_method'];
					}
				)
			)
			->willReturn( $new_intent );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		$response = $this->mock_gateway->process_payment( $order_id );

		$this->assertSame( 'success', $response['result'] );
		$final_order = wc_get_order( $order_id );
		$this->assertTrue( $final_order->is_paid() );
		$this->assertSame( $reuse_intent ? 'ch_reused' : 'ch_new', $final_order->get_transaction_id() );
		$this->assertSame( $reuse_intent ? 'pi_mock' : 'pi_new', $final_order->get_meta( '_stripe_intent_id' ) );
	}

	/**
	 * Provider for `test_process_payment_reuses_successful_payment_intent`.
	 *
	 * @since x.x.x
	 * @return array
	 */
	public function provide_reused_intent_charge_states(): array {
		return [
			'valid charge'       => [
				[
					'refunded'        => false,
					'amount_refunded' => 0,
					'disputed'        => false,
				],
				'success',
			],
			'fully refunded'     => [
				[
					'refunded'        => true,
					'amount_refunded' => 5000,
				],
				'failure',
			],
			'partially refunded' => [
				[
					'refunded'        => false,
					'amount_refunded' => 100,
				],
				'success',
			],
			'disputed'           => [ [ 'disputed' => true ], 'failure' ],
		];
	}

	/**
	 * Test that a failed payment intent is not reused and a new one is created instead.
	 *
	 * @return void
	 * @throws Exception If test fails.
	 */
	public function test_process_payment_creates_new_intent_when_existing_intent_failed() {
		$customer_id = 'cus_mock';
		$order       = WC_Helper_Order::create_order();
		$order_id    = $order->get_id();

		$mock_payment_method = (object) self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;
		list( $amount )      = $this->get_order_details( $order );

		// Create a mock failed payment intent that would be attached to the order
		$mock_failed_intent = (object) wp_parse_args(
			[
				'id'                   => 'pi_mock_failed',
				'payment_method'       => 'pm_mock',
				'status'               => WC_Stripe_Intent_Status::CANCELED,
				'payment_method_types' => [ WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID ],
				'charges'              => (object) [
					'data' => [],
				],
				'amount'               => $amount,
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);

		// Create a mock successful payment intent that will be created
		$mock_success_intent = (object) wp_parse_args(
			[
				'id'                   => 'pi_mock_new',
				'payment_method'       => 'pm_mock',
				'status'               => WC_Stripe_Intent_Status::SUCCEEDED,
				'payment_method_types' => [ WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID ],
				'charges'              => (object) [
					'data' => [
						(object) [
							'id'       => 'ch_mock',
							'captured' => true,
							'status'   => 'succeeded',
						],
					],
				],
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);

		// Set the appropriate POST data for the payment request
		$_POST = [
			'payment_method'           => 'stripe',
			'wc-stripe-payment-method' => 'pm_mock',
		];

		// Save the failed intent ID to the order
		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, $mock_failed_intent->id );
		$order->save();

		// Mock that we find an existing failed intent on the order
		$this->mock_gateway
			->expects( $this->exactly( 2 ) )
			->method( 'get_intent_from_order' )
			->willReturn( $mock_failed_intent );

		// Mock both the payment method retrieval and payment intent retrieval
		$this->mock_gateway
			->expects( $this->exactly( 3 ) )
			->method( 'stripe_request' )
			->withConsecutive(
				[ 'payment_methods/pm_mock' ],
				[ "payment_intents/{$mock_failed_intent->id}", null, null, 'POST' ],
				[ "payment_intents/{$mock_failed_intent->id}", null, null, 'POST' ]
			)
			->willReturnOnConsecutiveCalls(
				$mock_payment_method,
				$mock_failed_intent,
				$mock_failed_intent
			);

		// We should create a new intent since the existing one failed
		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $mock_success_intent );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		$response = $this->mock_gateway->process_payment( $order_id );

		// Verify the response indicates success
		$this->assertEquals( 'success', $response['result'] );
	}

	/**
	 * Test for `process_payment` with a co-branded credit card and preferred brand set.
	 *
	 * @return void
	 * @throws Exception If test fails.
	 */
	public function test_process_payment_deferred_intent_with_co_branded_cc_and_preferred_brand() {
		$token = $this->set_postvars_for_saved_payment_method();

		$_POST['payment_method']           = 'stripe';
		$_POST['wc-stripe-payment-method'] = 'pm_mock';

		$order             = WC_Helper_Order::create_order();
		$order_id          = $order->get_id();
		$payment_intent_id = 'pi_mock';
		$payment_method_id = $token->get_token();
		$customer_id       = 'cus_mock';

		list( $amount ) = $this->get_order_details( $order );

		$payment_intent_mock = (object) array_merge(
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE,
			[
				'id'             => $payment_intent_id,
				'amount'         => $amount,
				'payment_method' => $payment_method_id,
				'charges'        => (object) [
					'data' => [
						(object) [
							'id'       => 'ch_mock',
							'captured' => true,
							'status'   => 'succeeded',
						],
					],
				],
			]
		);

		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $payment_intent_mock );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		$charge = [
			'id'       => 'ch_mock',
			'captured' => true,
			'status'   => 'succeeded',
		];
		$this->mock_gateway
			->expects( $this->exactly( 2 ) )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( $this->array_to_object( $charge ) );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'update_saved_payment_method_address' )
			->with(
				$this->equalTo( $payment_method_id ),
				$this->callback(
					function ( $passed_order ) use ( $order ) {
						return $order->get_id() === $passed_order->get_id();
					}
				)
			);

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'stripe_request' )
			->with(
				"payment_methods/$payment_method_id",
			)
			->will(
				$this->returnValue(
					$this->array_to_object( self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE )
				)
			);

		$response    = $this->mock_gateway->process_payment( $order_id );
		$final_order = wc_get_order( $order_id );
		$note        = wc_get_order_notes(
			[
				'order_id' => $order_id,
				'limit'    => 1,
			]
		)[0];

		$this->assertEquals( 'success', $response['result'] );
		$this->assertEquals( $payment_method_id, WC_Stripe_Order_Helper::get_instance()->get_stripe_source_id( $final_order ) );
		$this->assertMatchesRegularExpression( '/Charge ID: ch_mock/', $note->content );
	}

	/**
	 * Data provider for {@see test_process_payment_with_express_checkout_payment_method()}.
	 *
	 * @return array
	 */
	public function provide_test_process_payment_with_express_checkout_payment_method(): array {
		return [
			'Amazon Pay with OC enabled'  => [
				'express_payment_method'     => WC_Stripe_Payment_Methods::AMAZON_PAY,
				'payment_method_id'          => '',
				'confirmation_token_id'      => 'ctoken_mock789',
				'optimized_checkout_enabled' => true,
			],
			'Amazon Pay with OC disabled' => [
				'express_payment_method'     => WC_Stripe_Payment_Methods::AMAZON_PAY,
				'payment_method_id'          => '',
				'confirmation_token_id'      => 'ctoken_mock789',
				'optimized_checkout_enabled' => false,
			],
			'Apple Pay with OC enabled'   => [
				'express_payment_method'     => WC_Stripe_Payment_Methods::APPLE_PAY,
				'payment_method_id'          => 'pm_mock321',
				'confirmation_token_id'      => '',
				'optimized_checkout_enabled' => true,
			],
			'Apple Pay with OC disabled'  => [
				'express_payment_method'     => WC_Stripe_Payment_Methods::APPLE_PAY,
				'payment_method_id'          => 'pm_mock321',
				'confirmation_token_id'      => '',
				'optimized_checkout_enabled' => false,
			],
			'Google Pay with OC enabled'  => [
				'express_payment_method'     => WC_Stripe_Payment_Methods::GOOGLE_PAY,
				'payment_method_id'          => 'pm_mock123',
				'confirmation_token_id'      => '',
				'optimized_checkout_enabled' => true,
			],
			'Google Pay with OC disabled' => [
				'express_payment_method'     => WC_Stripe_Payment_Methods::GOOGLE_PAY,
				'payment_method_id'          => 'pm_mock123',
				'confirmation_token_id'      => '',
				'optimized_checkout_enabled' => false,
			],
			'Link with OC enabled'        => [
				'express_payment_method'     => WC_Stripe_Payment_Methods::LINK,
				'payment_method_id'          => '',
				'confirmation_token_id'      => 'ctoken_mock789',
				'optimized_checkout_enabled' => true,
			],
			'Link with OC disabled'       => [
				'express_payment_method'     => WC_Stripe_Payment_Methods::LINK,
				'payment_method_id'          => '',
				'confirmation_token_id'      => 'ctoken_mock789',
				'optimized_checkout_enabled' => false,
			],
		];
	}

	/**
	 * Test for `process_payment` with an express checkout payment method.
	 *
	 * @param string $express_payment_method     The express payment method.
	 * @param string $payment_method_id          The payment method ID.
	 * @param string $confirmation_token_id      The confirmation token ID.
	 * @param bool   $optimized_checkout_enabled Whether optimized checkout is enabled.
	 * @return void
	 *
	 * @dataProvider provide_test_process_payment_with_express_checkout_payment_method
	 */
	public function test_process_payment_with_express_checkout_payment_method( string $express_payment_method, string $payment_method_id, string $confirmation_token_id, bool $optimized_checkout_enabled ): void {
		$order         = WC_Helper_Order::create_order();
		$order_id      = $order->get_id();
		$customer_id   = 'cus_mock1234567890';
		$stripe_amount = WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() );

		$_POST['payment_method']               = 'stripe';
		$_POST['wc-stripe-confirmation-token'] = $confirmation_token_id;
		$_POST['wc-stripe-payment-method']     = $payment_method_id;
		$_POST['express_payment_type']         = $express_payment_method;

		$this->mock_gateway->oc_enabled = $optimized_checkout_enabled;

		$payment_method_pre_http_filter = null;
		if ( '' !== $payment_method_id ) {
			$payment_method_pre_http_filter = function ( $result, $args, $url ) use ( $payment_method_id, $express_payment_method ) {
				if ( 'payment_methods/' . $payment_method_id === $url ) {
					return $this->get_mock_express_checkout_payment_method( $payment_method_id, $express_payment_method );
				}
				return $result;
			};
			add_filter( 'pre_http_request', $payment_method_pre_http_filter, 10, 3 );
		}

		$mock_intent = (object) [
			'id'                   => 'pi_mock1234567890',
			'object'               => 'payment_intent',
			'amount'               => $stripe_amount,
			'amount_received'      => $stripe_amount,
			'currency'             => strtolower( $order->get_currency() ),
			'customer'             => 'cus_mock1234567890',
			'description'          => 'Test Store - Order ' . $order_id,
			'latest_charge'        => 'ch_mock1234567890',
			'payment_method'       => '' === $payment_method_id ? 'pm_mock1234' : $payment_method_id,
			'payment_method_types' => [ WC_Stripe_Payment_Methods::AMAZON_PAY === $express_payment_method ? WC_Stripe_Payment_Methods::AMAZON_PAY : WC_Stripe_Payment_Methods::CARD ],
			'status'               => 'succeeded',
			'created'              => time(),
		];

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->with(
				$this->callback(
					function ( $payment_information ) use ( $payment_method_id, $express_payment_method, $confirmation_token_id, $order_id ) {
						if ( '' === $confirmation_token_id ) {
							$this->assertArrayNotHasKey( 'confirmation_token', $payment_information );
						} else {
							$this->assertArrayHasKey( 'confirmation_token', $payment_information );
							$this->assertEquals( $confirmation_token_id, $payment_information['confirmation_token'] );
						}
						if ( '' === $payment_method_id ) {
							$this->assertArrayNotHasKey( 'payment_method', $payment_information );
						} else {
							$this->assertEquals( $payment_method_id, $payment_information['payment_method'] );
						}
						$this->assertInstanceOf( WC_Order::class, $payment_information['order'] );
						$this->assertEquals( $order_id, $payment_information['order']->get_id() );
						$expected_selected_payment_type = WC_Stripe_Payment_Methods::AMAZON_PAY === $express_payment_method ? WC_Stripe_Payment_Methods::AMAZON_PAY : WC_Stripe_Payment_Methods::CARD;
						$this->assertEquals( $expected_selected_payment_type, $payment_information['selected_payment_type'] );
						$this->assertIsArray( $payment_information['payment_method_types'] );
						$this->assertContains( $expected_selected_payment_type, $payment_information['payment_method_types'] );

						return true;
					}
				)
			)
			->willReturn( $mock_intent );

		$mock_charge = (object) [
			'id'       => 'ch_mock1234567890',
			'captured' => true,
			'status'   => 'succeeded',
		];

		$this->mock_gateway
			->expects( $this->exactly( 2 ) )
			->method( 'get_latest_charge_from_intent' )
			->willReturn( $mock_charge );

		$response = $this->mock_gateway->process_payment( $order_id );

		if ( null !== $payment_method_pre_http_filter ) {
			remove_filter( 'pre_http_request', $payment_method_pre_http_filter, 10 );
		}

		$this->assertIsArray( $response );
		$this->assertEquals( 'success', $response['result'] );
	}

	/**
	 * Manual capture must follow the confirmation token's real payment type, not the
	 * posted payment method, across classic, express, and optimized checkout.
	 *
	 * @since x.x.x
	 * @dataProvider provide_confirmation_token_capture_requests
	 */
	public function test_confirmation_token_capture_request( $optimized_checkout, $payment_method, $express_type, $token_type, $capture_setting ) {
		PMC_Test_Helper::enable_pmc( true );
		$this->mock_payment_method_configurations( [ 'card', 'link', 'amazon_pay' ] );

		$gateway_class = $optimized_checkout ? WC_Stripe_OCS_Payment_Gateway::class : WC_Stripe_UPE_Payment_Gateway::class;
		$gateway       = $this->getMockBuilder( $gateway_class )
			->onlyMethods( [ 'get_stripe_customer_id', 'has_subscription' ] )
			->getMock();
		$gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock' );
		$gateway->method( 'has_subscription' )->willReturn( false );
		$gateway->oc_enabled          = $optimized_checkout;
		$gateway->settings['capture'] = $capture_setting;
		// Gateway construction can disable PMC while reconciling the mocked account.
		PMC_Test_Helper::enable_pmc( true );

		$order = WC_Helper_Order::create_order();
		$_POST = [
			'payment_method'               => $payment_method,
			'wc-stripe-confirmation-token' => 'ctoken_mock',
		];
		if ( null !== $express_type ) {
			$_POST['express_payment_type'] = $express_type;
		}

		$controller = $this->getMockBuilder( WC_Stripe_Intent_Controller::class )
			->onlyMethods( [ 'get_gateway' ] )
			->getMock();
		$controller->method( 'get_gateway' )->willReturn( $gateway );

		$requests = [];
		$filter   = static function ( $preempt, $args, $url ) use ( &$requests ) {
			if ( WC_Stripe_API::ENDPOINT . 'payment_intents' !== $url ) {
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
			$prepare = new ReflectionMethod( WC_Stripe_UPE_Payment_Gateway::class, 'prepare_payment_information_from_request' );
			$prepare->setAccessible( true );
			$controller->create_and_confirm_payment_intent( $prepare->invoke( $gateway, $order ) );
		} finally {
			remove_filter( 'pre_http_request', $filter );
			$_POST = [];
		}

		$this->assertCount( 1, $requests );
		$request = $requests[0];
		$this->assertSame( 'ctoken_mock', $request['confirmation_token'] );
		$this->assertArrayNotHasKey( 'payment_method', $request );

		$uses_automatic_methods = $optimized_checkout && null === $express_type;
		$this->assertSame( $uses_automatic_methods, isset( $request['automatic_payment_methods'] ) );
		if ( $uses_automatic_methods ) {
			$this->assertArrayNotHasKey( 'payment_method_types', $request );
		} else {
			$this->assertContains( $token_type, $request['payment_method_types'] );
		}

		if ( 'no' === $capture_setting ) {
			$effective_capture = $request['payment_method_options'][ $token_type ]['capture_method'] ?? $request['capture_method'] ?? null;
			$this->assertSame( 'manual', $effective_capture, 'Capture must cover the token type even when it differs from the posted payment method.' );
			if ( 'amazon_pay' === $express_type ) {
				$this->assertArrayNotHasKey( 'capture_method', $request );
				$this->assertSame( 'manual', $request['payment_method_options']['amazon_pay']['capture_method'] );
			} else {
				$this->assertSame( 'manual', $request['capture_method'] );
			}
		} else {
			$this->assertArrayNotHasKey( 'capture_method', $request );
			$this->assertArrayNotHasKey( 'capture_method', $request['payment_method_options'][ $token_type ] ?? [] );
		}
	}

	/**
	 * Confirmation token flows, matched and mismatched token types, each with capture
	 * on and off.
	 *
	 * @since x.x.x
	 */
	public function provide_confirmation_token_capture_requests() {
		$flows = [
			'card checkout with Link token'    => [ false, 'stripe', null, 'link' ],
			'Link express with Link token'     => [ false, 'stripe', 'link', 'link' ],
			'Link express with card token'     => [ false, 'stripe_link', 'link', 'card' ],
			'Google Pay with mismatched type'  => [ false, 'stripe_link', 'google_pay', 'card' ],
			'optimized card with Link token'   => [ true, 'stripe', null, 'link' ],
			'optimized Link with card token'   => [ true, 'stripe_link', null, 'card' ],
			'optimized Amazon with card token' => [ true, 'stripe_amazon_pay', null, 'card' ],
			'Amazon express'                   => [ false, 'stripe', 'amazon_pay', 'amazon_pay' ],
			'optimized Amazon express'         => [ true, 'stripe', 'amazon_pay', 'amazon_pay' ],
		];

		foreach ( $flows as $name => $flow ) {
			foreach ( [ 'yes', 'no' ] as $capture_setting ) {
				yield $name . ' capture=' . $capture_setting => array_merge( $flow, [ $capture_setting ] );
			}
		}
	}

	/**
	 * Paid statuses for which WC core's payment_complete() skips set_transaction_id().
	 *
	 * @return array<string, array{0: string}>
	 */
	public function provide_paid_statuses_for_confirmation_token_backfill(): array {
		return [
			'processing' => [ OrderStatus::PROCESSING ],
			'completed'  => [ OrderStatus::COMPLETED ],
		];
	}

	/**
	 * Tests that the confirmation token flow persists the charge ID as the transaction ID even
	 * when the order is already in a paid status, where payment_complete() would otherwise skip it.
	 *
	 * @dataProvider provide_paid_statuses_for_confirmation_token_backfill
	 */
	public function test_process_payment_with_confirmation_token_backfills_missing_transaction_id( string $paid_status ) {
		$order = WC_Helper_Order::create_order();
		// An already-paid status makes WC core's payment_complete() skip set_transaction_id().
		$order->set_status( $paid_status );
		$order->save();
		$order_id = $order->get_id();

		$_POST['payment_method']               = 'stripe';
		$_POST['wc-stripe-confirmation-token'] = 'ctoken_mock789';
		$_POST['wc-stripe-payment-method']     = '';
		$_POST['express_payment_type']         = WC_Stripe_Payment_Methods::APPLE_PAY;

		$this->mock_gateway->oc_enabled = false;

		$stripe_amount = WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() );

		$mock_intent = (object) [
			'id'                   => 'pi_mock1234567890',
			'object'               => 'payment_intent',
			'amount'               => $stripe_amount,
			'currency'             => strtolower( $order->get_currency() ),
			'customer'             => 'cus_mock1234567890',
			'latest_charge'        => 'ch_mock1234567890',
			'payment_method'       => 'pm_mock1234',
			'payment_method_types' => [ WC_Stripe_Payment_Methods::CARD ],
			'status'               => 'succeeded',
			'created'              => time(),
		];

		$mock_charge = (object) [
			'id'       => 'ch_mock1234567890',
			'captured' => true,
			'status'   => 'succeeded',
		];

		$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock1234567890' );
		$this->mock_gateway->method( 'stripe_request' )->willReturn(
			(object) [
				'id'   => 'pm_mock1234',
				'type' => 'card',
			]
		);
		$this->mock_gateway->method( 'get_latest_charge_from_intent' )->willReturn( $mock_charge );
		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $mock_intent );

		// Before processing the order has no transaction ID.
		$this->assertSame( '', $order->get_transaction_id() );

		$response = $this->mock_gateway->process_payment( $order_id );

		$this->assertEquals( 'success', $response['result'] );

		$reloaded = wc_get_order( $order_id );
		$this->assertSame( 'ch_mock1234567890', $reloaded->get_transaction_id() );
	}

	/**
	 * The confirmation-token flow must persist the selected payment type to the database
	 * before the intent request: the level3 gate and webhooks fired by the confirmation
	 * read it while the request is still in flight.
	 */
	public function test_process_payment_with_confirmation_token_persists_payment_type_before_intent_request() {
		$order    = WC_Helper_Order::create_order();
		$order_id = $order->get_id();

		$_POST['payment_method']               = 'stripe';
		$_POST['wc-stripe-confirmation-token'] = 'ctoken_mock789';
		$_POST['wc-stripe-payment-method']     = '';
		$_POST['express_payment_type']         = WC_Stripe_Payment_Methods::AMAZON_PAY;

		$this->mock_gateway->oc_enabled = false;

		$stripe_amount = WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() );

		$mock_intent = (object) [
			'id'                   => 'pi_mock1234567890',
			'object'               => 'payment_intent',
			'amount'               => $stripe_amount,
			'currency'             => strtolower( $order->get_currency() ),
			'customer'             => 'cus_mock1234567890',
			'latest_charge'        => 'ch_mock1234567890',
			'payment_method'       => 'pm_mock1234',
			'payment_method_types' => [ WC_Stripe_Payment_Methods::AMAZON_PAY ],
			'status'               => 'succeeded',
			'created'              => time(),
		];

		$mock_charge = (object) [
			'id'       => 'ch_mock1234567890',
			'captured' => true,
			'status'   => 'succeeded',
		];

		$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock1234567890' );
		$this->mock_gateway->method( 'stripe_request' )->willReturn(
			(object) [
				'id'   => 'pm_mock1234',
				'type' => WC_Stripe_Payment_Methods::AMAZON_PAY,
			]
		);
		$this->mock_gateway->method( 'get_latest_charge_from_intent' )->willReturn( $mock_charge );

		$meta_at_request_time = null;
		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturnCallback(
				function () use ( &$meta_at_request_time, $order_id, $mock_intent ) {
					// A freshly loaded instance proves the gateway persisted the type, rather
					// than relying on the intent controller to write it during the request.
					$meta_at_request_time = wc_get_order( $order_id )->get_meta( '_stripe_upe_payment_type' );

					return $mock_intent;
				}
			);

		$response = $this->mock_gateway->process_payment( $order_id );

		$this->assertEquals( 'success', $response['result'] );
		$this->assertSame( WC_Stripe_Payment_Methods::AMAZON_PAY, $meta_at_request_time );
	}

	/**
	 * Malformed payment method IDs must be rejected before any Stripe request is sent.
	 *
	 * @param string $payment_method_id The malformed payment method ID.
	 * @dataProvider provide_malformed_payment_method_ids
	 */
	public function test_prepare_payment_information_rejects_malformed_payment_method_id_before_api_request( string $payment_method_id ) {
		$order         = WC_Helper_Order::create_order();
		$request_count = 0;
		$exception     = null;

		$_POST = [
			'payment_method'           => 'stripe_us_bank_account',
			'wc-stripe-payment-method' => $payment_method_id,
		];

		$count_requests = static function ( $preempt, $args, $url ) use ( &$request_count ) {
			++$request_count;
			return [
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'body'     => '{}',
			];
		};
		add_filter( 'pre_http_request', $count_requests, 10, 3 );

		$reflection = new \ReflectionClass( WC_Stripe_UPE_Payment_Gateway::class );
		$method     = $reflection->getMethod( 'prepare_payment_information_from_request' );
		$method->setAccessible( true );

		try {
			$method->invoke( $this->mock_gateway, $order );
		} catch ( WC_Stripe_Exception $caught_exception ) {
			$exception = $caught_exception;
		} finally {
			remove_filter( 'pre_http_request', $count_requests );
			$_POST = [];
		}

		// Assert the specific boundary rejection, not merely that some WC_Stripe_Exception was thrown.
		$this->assertInstanceOf( WC_Stripe_Exception::class, $exception );
		$this->assertStringContainsString( 'Invalid payment method ID in request', $exception->getMessage() );
		$this->assertSame( 0, $request_count );
	}

	/**
	 * The shopper-facing message must describe the missing payment details rather than blame the
	 * selected gateway, and must not name a cause: this guard is shared by every deferred-intent
	 * flow, so it also fires on Stripe.js failures, element remounts and tampered requests.
	 *
	 * @dataProvider provide_missing_payment_details
	 * @param string $confirmation_token Submitted confirmation token.
	 */
	public function test_prepare_payment_information_reports_missing_payment_details_without_naming_a_cause( string $confirmation_token ) {
		$order     = WC_Helper_Order::create_order();
		$exception = null;

		$_POST = [
			'payment_method'               => 'stripe',
			'wc-stripe-payment-method'     => '',
			'wc-stripe-confirmation-token' => $confirmation_token,
		];

		$reflection = new \ReflectionClass( WC_Stripe_UPE_Payment_Gateway::class );
		$method     = $reflection->getMethod( 'prepare_payment_information_from_request' );
		$method->setAccessible( true );

		try {
			$method->invoke( $this->mock_gateway, $order );
		} catch ( WC_Stripe_Exception $caught_exception ) {
			$exception = $caught_exception;
		} finally {
			$_POST = [];
		}

		$this->assertInstanceOf( WC_Stripe_Exception::class, $exception );
		$this->assertStringContainsString( 'Payment method ID is missing from the request', $exception->getMessage() );
		$this->assertSame(
			'Your payment details were not submitted. Please review the checkout form and try again.',
			$exception->getLocalizedMessage()
		);
	}

	public function provide_missing_payment_details(): array {
		return [
			'empty token'      => [ '' ],
			'whitespace token' => [ '   ' ],
		];
	}

	/**
	 * Provides prefix-compatible IDs containing URL structural characters.
	 *
	 * @return array<string, array{string}>
	 */
	public function provide_malformed_payment_method_ids(): array {
		return [
			'full repro payload' => [ '../setup_intents?payment_method_types[]=card&usage=on_session&metadata[p14]=1#' ],
			'path traversal'     => [ 'pm_1AbC/../setup_intents' ],
			'slash'              => [ 'pm_1AbC/extra' ],
			'dot'                => [ 'pm_1AbC.extra' ],
			'query delimiter'    => [ 'pm_1AbC?foo' ],
			'ampersand'          => [ 'pm_1AbC&foo' ],
			'equals'             => [ 'pm_1AbC=foo' ],
			'fragment'           => [ 'pm_1AbC#foo' ],
			'opening bracket'    => [ 'pm_1AbC[foo' ],
			'closing bracket'    => [ 'pm_1AbC]foo' ],
			'control byte'       => [ "pm_1AbC\nfoo" ],
		];
	}

	/**
	 * Malformed setup intent IDs must be rejected before any Stripe request is sent.
	 *
	 * @param string $setup_intent_id The malformed setup intent ID.
	 * @dataProvider provide_malformed_setup_intent_ids
	 */
	public function test_malformed_setup_intent_id_is_rejected_before_api_request( string $setup_intent_id ) {
		$order = WC_Helper_Order::create_order();
		wp_set_current_user( self::factory()->user->create() );

		$this->mock_gateway
			->expects( $this->never() )
			->method( 'stripe_request' );

		$reflection = new \ReflectionClass( WC_Stripe_UPE_Payment_Gateway::class );
		$method     = $reflection->getMethod( 'is_order_associated_to_setup_intent' );
		$method->setAccessible( true );

		$_POST = [ 'wc-stripe-setup-intent' => $setup_intent_id ];
		try {
			$add_payment_method_result = $this->mock_gateway->add_payment_method();
		} finally {
			$_POST = [];
		}

		$this->assertSame( [ 'result' => 'failure' ], $add_payment_method_result );
		$this->assertNull( $this->mock_gateway->create_token_from_setup_intent( $setup_intent_id, wp_get_current_user() ) );
		$this->assertFalse( $method->invoke( $this->mock_gateway, $order->get_id(), $setup_intent_id ) );
	}

	/**
	 * Provides setup intent IDs containing URL structural characters, or of another object type.
	 *
	 * @return array<string, array{string}>
	 */
	public function provide_malformed_setup_intent_ids(): array {
		return [
			'path traversal and fragment' => [ '../coupons/STAFF-90-OFF#' ],
			'traversal after a valid id'  => [ 'seti_1AbC/../../coupons/STAFF-90-OFF#' ],
			'sub-resource'                => [ 'seti_1AbC/cancel' ],
			'query delimiter'             => [ 'seti_1AbC?foo' ],
			'fragment'                    => [ 'seti_1AbC#foo' ],
			'another object type'         => [ 'pi_1AbC' ],
			'empty'                       => [ '' ],
		];
	}

	/**
	 * A valid PaymentMethod ID passes the boundary check and the ACH flow proceeds unchanged: the
	 * preliminary PaymentMethod lookup fires first, then the attach. This proves the security check
	 * does not break the checkout flow it protects.
	 */
	public function test_prepare_payment_information_allows_valid_ach_id_and_attaches_after_lookup() {
		$order = WC_Helper_Order::create_order();
		$pm_id = 'pm_1MqLiJLkdIwHu7ixUEgbFdYF';

		// Seed the Stripe customer so customer resolution makes no additional API call.
		$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_test123' );

		$_POST = [
			'payment_method'           => 'stripe_us_bank_account',
			'wc-stripe-payment-method' => $pm_id,
		];

		$requests = [];
		$capture  = static function ( $preempt, $args, $url ) use ( &$requests, $pm_id ) {
			$requests[] = $url;
			return [
				'response' => [
					'code'    => 200,
					'message' => 'OK',
				],
				'body'     => wp_json_encode(
					[
						'id'   => $pm_id,
						'type' => 'us_bank_account',
					]
				),
			];
		};
		add_filter( 'pre_http_request', $capture, 10, 3 );

		$reflection = new \ReflectionClass( WC_Stripe_UPE_Payment_Gateway::class );
		$method     = $reflection->getMethod( 'prepare_payment_information_from_request' );
		$method->setAccessible( true );

		$exception = null;
		try {
			$method->invoke( $this->mock_gateway, $order );
		} catch ( WC_Stripe_Exception $caught_exception ) {
			$exception = $caught_exception;
		} finally {
			remove_filter( 'pre_http_request', $capture, 10 );
			$_POST = [];
		}

		// The valid ID is accepted (no boundary rejection).
		$this->assertNull( $exception );

		// Exactly one lookup and one attach, in that order.
		$pm_calls = array_values(
			array_filter(
				$requests,
				static function ( $url ) {
					return false !== strpos( $url, 'payment_methods/' );
				}
			)
		);
		$this->assertCount( 2, $pm_calls );
		$this->assertSame( WC_Stripe_API::ENDPOINT . 'payment_methods/' . $pm_id, $pm_calls[0] );
		$this->assertSame( WC_Stripe_API::ENDPOINT . 'payment_methods/' . $pm_id . '/attach', $pm_calls[1] );
	}

	/**
	 * The confirmation token flow must still send Klarna's preferred_locale, so cross-border
	 * customers aren't routed through the Stripe account country's identity verification.
	 */
	public function test_prepare_payment_information_sets_klarna_preferred_locale_for_confirmation_token() {
		$order = WC_Helper_Order::create_order();
		$order->set_billing_country( 'FI' );
		$order->save();

		$this->mock_gateway->oc_enabled = true;

		$_POST = [
			'payment_method'               => 'stripe_klarna',
			'wc-stripe-confirmation-token' => 'ctoken_mock',
		];

		$locale_filter = static function () {
			return 'fi_FI';
		};
		add_filter( 'locale', $locale_filter );

		$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock' );

		$reflection = new \ReflectionClass( WC_Stripe_UPE_Payment_Gateway::class );
		$method     = $reflection->getMethod( 'prepare_payment_information_from_request' );
		$method->setAccessible( true );

		try {
			$payment_information = $method->invoke( $this->mock_gateway, $order );
		} finally {
			remove_filter( 'locale', $locale_filter );
			$_POST = [];
		}

		$this->assertSame( 'ctoken_mock', $payment_information['confirmation_token'] );
		$this->assertSame( 'fi-FI', $payment_information['payment_method_options'][ WC_Stripe_Payment_Methods::KLARNA ]['preferred_locale'] );
	}

	/**
	 * The base UPE gateway must keep the form-sent payment type and save flag untouched:
	 * unlike the OCS variant (covered in WC_Stripe_OCS_Payment_Gateway_Test), it performs no
	 * re-resolution against the Stripe-returned payment_method type.
	 */
	public function test_prepare_payment_information_base_gateway_keeps_form_sent_type(): void {
		$order             = WC_Helper_Order::create_order();
		$payment_method_id = 'pm_test_base_ideal';

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods( [ 'get_stripe_customer_id' ] )
			->getMock();
		$gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock' );

		// Real iDEAL method: reusable here because set_up() enables sepa_tokens_for_ideal, and its
		// retrievable type is SEPA — exactly the cross-type case this test exercises.
		$gateway->payment_methods[ WC_Stripe_Payment_Methods::IDEAL ] = new WC_Stripe_UPE_Payment_Method_Ideal();

		$_POST = [
			'payment_method'                     => 'stripe_ideal',
			'wc-stripe-payment-method'           => $payment_method_id,
			'wc-stripe_ideal-new-payment-method' => 'true',
		];

		// Stripe reports a different type (the SEPA token iDEAL converts to); the base gateway must ignore it.
		$payment_method_pre_http_filter = function ( $result, $args, $url ) use ( $payment_method_id ) {
			if ( false !== strpos( $url, 'payment_methods/' . $payment_method_id ) ) {
				return [
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'body'     => wp_json_encode(
						[
							'id'     => $payment_method_id,
							'object' => 'payment_method',
							'type'   => WC_Stripe_Payment_Methods::SEPA_DEBIT,
						]
					),
				];
			}
			return $result;
		};
		add_filter( 'pre_http_request', $payment_method_pre_http_filter, 10, 3 );

		$reflection = new \ReflectionClass( WC_Stripe_UPE_Payment_Gateway::class );
		$method     = $reflection->getMethod( 'prepare_payment_information_from_request' );
		$method->setAccessible( true );

		try {
			$payment_information = $method->invoke( $gateway, $order );
		} finally {
			remove_filter( 'pre_http_request', $payment_method_pre_http_filter, 10 );
			$_POST = [];
		}

		$this->assertSame( WC_Stripe_Payment_Methods::IDEAL, $payment_information['selected_payment_type'] );
		$this->assertTrue( $payment_information['save_payment_method_to_store'] );
	}

	/**
	 * Test for `filter_saved_payment_methods_list`
	 *
	 * @param bool $saved_cards Whether saved cards are enabled.
	 * @param array $item The list of saved payment methods.
	 * @param array $expected The expected list of saved payment methods.
	 * @return void
	 * @dataProvider provide_test_filter_saved_payment_methods_list
	 */
	public function test_filter_saved_payment_methods_list( $saved_cards, $item, $expected ) {
		$payment_token                   = $this->getMockBuilder( 'WC_Payment_Token_CC' )
			->disableOriginalConstructor()
			->getMock();
		$this->mock_gateway->saved_cards = $saved_cards;
		$list                            = $this->mock_gateway->filter_saved_payment_methods_list( $item, $payment_token );
		$this->assertSame( $expected, $list );
	}

	/**
	 * Provider for `test_filter_saved_payment_methods_list`
	 *
	 * @return array
	 */
	public function provide_test_filter_saved_payment_methods_list() {
		$item = [
			'brand'     => 'visa',
			'exp_month' => '7',
			'exp_year'  => '2099',
			'last4'     => '4242',
		];
		return [
			'Saved cards enabled'  => [
				'saved cards' => true,
				'item'        => $item,
				'expected'    => $item,
			],
			'Saved cards disabled' => [
				'saved cards' => false,
				'item'        => $item,
				'expected'    => [],
			],
		];
	}

	/**
	 * Test test_set_payment_method_title_for_order.
	 *
	 */
	public function test_set_payment_method_title_for_order() {
		$order = WC_Helper_Order::create_order();

		// Subscriptions - note that orders are used here as subscriptions. Subscriptions inherit all order methods so should suffice for testing.
		$mock_subscription_0 = WC_Helper_Order::create_order();
		$mock_subscription_1 = WC_Helper_Order::create_order();

		WC_Subscriptions_Helpers::$wcs_get_subscriptions_for_order = [ $mock_subscription_0, $mock_subscription_1 ];

		/**
		 * SEPA
		 */
		$this->mock_gateway->set_payment_method_title_for_order( $order, WC_Stripe_UPE_Payment_Method_Sepa::STRIPE_ID );

		$this->assertEquals( 'stripe_sepa_debit', $order->get_payment_method() );
		$this->assertEquals( 'SEPA Direct Debit', $order->get_payment_method_title() );

		$this->assertEquals( 'stripe_sepa_debit', $mock_subscription_0->get_payment_method() );
		$this->assertEquals( 'stripe_sepa_debit', $mock_subscription_0->get_payment_method() );

		/**
		 * iDEAL
		 */
		$this->mock_gateway->set_payment_method_title_for_order( $order, WC_Stripe_UPE_Payment_Method_Ideal::STRIPE_ID );

		$this->assertEquals( 'stripe_ideal', $order->get_payment_method() );
		$this->assertEquals( 'iDEAL | Wero', $order->get_payment_method_title() );

		// iDEAL subscriptions should be set to SEPA as it's the processing payment method of subscription payments for iDEAL.
		$this->assertEquals( 'stripe_sepa_debit', $mock_subscription_0->get_payment_method() );
		$this->assertEquals( 'stripe_sepa_debit', $mock_subscription_0->get_payment_method() );

		/**
		 * Cards
		 */
		$this->mock_gateway->set_payment_method_title_for_order( $order, WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID );

		// Cards should be set to `stripe`.
		$this->assertEquals( 'stripe', $order->get_payment_method() );
		$this->assertEquals( 'Credit / Debit Card', $order->get_payment_method_title() );

		$this->assertEquals( 'stripe', $mock_subscription_0->get_payment_method() );
		$this->assertEquals( 'stripe', $mock_subscription_0->get_payment_method() );

		/**
		 * Link
		 */
		$this->mock_gateway->set_payment_method_title_for_order( $order, WC_Stripe_UPE_Payment_Method_Link::STRIPE_ID );
		// Cards should be set to `stripe`.
		$this->assertEquals( 'stripe', $order->get_payment_method() );
		$this->assertEquals( 'Link', $order->get_payment_method_title() );

		$this->assertEquals( 'stripe', $mock_subscription_0->get_payment_method() );
		$this->assertEquals( 'stripe', $mock_subscription_0->get_payment_method() );
	}

	/**
	 * Test test_set_payment_method_title_for_order with ECE wallet PM.
	 */
	public function test_set_payment_method_title_for_order_ECE_title() {
		$order = WC_Helper_Order::create_order();

		// GOOGLE PAY
		$mock_ece_payment_method = (object) [
			'card' => (object) [
				'brand'  => 'visa',
				'wallet' => (object) [
					'type' => 'google_pay',
				],
			],
		];

		$this->mock_gateway->set_payment_method_title_for_order( $order, WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID, $mock_ece_payment_method );
		$this->assertEquals( 'Google Pay (Stripe)', $order->get_payment_method_title() );

		// APPLE PAY
		$mock_ece_payment_method->card->wallet->type = 'apple_pay';
		$this->mock_gateway->set_payment_method_title_for_order( $order, WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID, $mock_ece_payment_method );
		$this->assertEquals( 'Apple Pay (Stripe)', $order->get_payment_method_title() );

		// INVALID
		$mock_ece_payment_method->card->wallet->type = 'invalid';
		$this->mock_gateway->set_payment_method_title_for_order( $order, WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID, $mock_ece_payment_method );

		// Invalid wallet type should default to Credit / Debit Card.
		$this->assertEquals( 'Credit / Debit Card', $order->get_payment_method_title() );

		// NO WALLET
		unset( $mock_ece_payment_method->card->wallet->type );
		$this->mock_gateway->set_payment_method_title_for_order( $order, WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID, $mock_ece_payment_method );

		// No wallet type should default to Credit / Debit Card.
		$this->assertEquals( 'Credit / Debit Card', $order->get_payment_method_title() );
	}

	/**
	 * With Optimized Checkout enabled, a plain `card` payment must still resolve to the
	 * CC method's title and ID, not the generic Optimized Checkout fallback.
	 */
	public function test_set_payment_method_title_for_order_with_oc_enabled_keeps_card_title() {
		$init_oc_enabled                = $this->mock_gateway->oc_enabled;
		$this->mock_gateway->oc_enabled = true;

		$order = WC_Helper_Order::create_order();

		$this->mock_gateway->set_payment_method_title_for_order( $order, WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID );

		$this->assertEquals( 'stripe', $order->get_payment_method() );
		$this->assertEquals( 'Credit / Debit Card', $order->get_payment_method_title() );

		$this->mock_gateway->oc_enabled = $init_oc_enabled;
	}

	/**
	 * Test for `filter_my_account_my_orders_actions`.
	 *
	 * @param string $payment_method_title   The payment method title.
	 * @param bool   $has_checkout_session   Whether the order has a Stripe checkout session ID (hides Pay/Cancel).
	 * @param array  $expected_action_keys   The action keys that should remain after the filter.
	 * @return void
	 * @dataProvider filter_my_account_my_orders_actions_provider
	 */
	public function test_filter_my_account_my_orders_actions( $payment_method_title, $has_checkout_session, $expected_action_keys ) {
		add_filter(
			'woocommerce_is_order_received_page',
			function () {
				return true;
			}
		);

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method_title( $payment_method_title );
		$order->set_status( OrderStatus::PENDING );

		if ( $has_checkout_session ) {
			WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, 'cs_test_123' );
		}

		$actions = [
			'pay'    => [
				'url'        => $order->get_checkout_payment_url(),
				'name'       => 'Pay',
				'aria-label' => sprintf( 'Pay for order %s', $order->get_order_number() ),
			],
			'view'   => [
				'url'        => $order->get_view_order_url(),
				'name'       => 'View',
				'aria-label' => sprintf( 'View order %s', $order->get_order_number() ),
			],
			'cancel' => [
				'url'        => $order->get_cancel_order_url( wc_get_page_permalink( 'myaccount' ) ),
				'name'       => 'Cancel',
				'aria-label' => sprintf( 'Cancel order %s', $order->get_order_number() ),
			],
		];

		$actual = $this->mock_gateway->filter_my_account_my_orders_actions( $actions, $order );

		$this->assertEquals( $expected_action_keys, array_keys( $actual ) );
	}

	/**
	 * Data provider for `test_filter_my_account_my_orders_actions`.
	 *
	 * @return array
	 */
	public function filter_my_account_my_orders_actions_provider() {
		return [
			'Bacs (delayed confirmation)'                       => [
				'payment_method_title' => WC_Stripe_Payment_Methods::BACS_DEBIT_LABEL,
				'has_checkout_session' => false,
				'expected_action_keys' => [ 'view' ],
			],
			'Bacs (delayed confirmation) with checkout session' => [
				'payment_method_title' => WC_Stripe_Payment_Methods::BACS_DEBIT_LABEL,
				'has_checkout_session' => true,
				'expected_action_keys' => [ 'view' ],
			],
			'Card'                                              => [
				'payment_method_title' => WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID,
				'has_checkout_session' => false,
				'expected_action_keys' => [ 'pay', 'view', 'cancel' ],
			],
			'Card with checkout session'                        => [
				'payment_method_title' => WC_Stripe_UPE_Payment_Method_CC::STRIPE_ID,
				'has_checkout_session' => true,
				'expected_action_keys' => [ 'view' ],
			],
		];
	}

	/**
	 * Test that a successful payment intent is reused instead of creating a new one.
	 * This prevents duplicate charges when the shopper retries a payment after
	 * a successful charge but failed order completion.
	 *
	 * @dataProvider provide_successful_intent_retries
	 * @param string $change Change to the order after payment.
	 * @param bool $confirmation_token Whether to use the confirmation-token checkout path.
	 * @return void
	 * @throws Exception If test fails.
	 */
	public function test_process_payment_validates_successful_payment_intent_against_order( string $change, bool $confirmation_token ) {
		$customer_id = 'cus_mock';
		$order       = WC_Helper_Order::create_order();
		$order_id    = $order->get_id();

		$mock_intent = (object) wp_parse_args(
			[
				'amount'               => WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() ),
				'currency'             => strtolower( $order->get_currency() ),
				'id'                   => 'pi_mock',
				'payment_method'       => 'pm_mock',
				'payment_method_types' => [ WC_Stripe_Payment_Methods::CARD ],
				'charges'              => (object) [
					'data' => [
						(object) [
							'id'       => 'ch_reused_' . $order_id,
							'captured' => 'yes',
							'status'   => 'succeeded',
						],
					],
				],
				'status'               => WC_Stripe_Intent_Status::SUCCEEDED,
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);

		if ( 'total' === $change ) {
			$order->set_total( 60 );
		} elseif ( 'currency' === $change ) {
			$order->set_currency( 'EUR' );
		}
		$order->save();
		$matches = 'unchanged' === $change;
		$this->mock_gateway->method( 'get_latest_charge_from_intent' )->willReturn( $mock_intent->charges->data[0] );

		$mock_payment_method = (object) self::MOCK_CARD_PAYMENT_METHOD_TEMPLATE;

		$_POST = [
			'payment_method'               => 'stripe',
			'wc-stripe-payment-method'     => $confirmation_token ? '' : 'pm_mock',
			'wc-stripe-confirmation-token' => $confirmation_token ? 'ctoken_mock' : '',
		];

		// Mock that we find an existing successful intent on the order
		$this->mock_gateway
			->expects( $this->exactly( 1 ) )
			->method( 'get_intent_from_order' )
			->willReturn( $mock_intent );

		$this->mock_gateway
			->expects( $this->exactly( $confirmation_token && ! $matches ? 1 : 2 ) )
			->method( 'stripe_request' )
			->willReturnCallback(
				function ( $path ) use ( $mock_payment_method, $mock_intent ) {
					$this->assertContains( $path, [ 'payment_methods/pm_mock', 'payment_intents/pi_mock' ] );
					return 'payment_methods/pm_mock' === $path ? $mock_payment_method : $mock_intent;
				}
			);

		// We should never try to create a new intent since we have a successful one
		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'create_and_confirm_payment_intent' );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		$this->mock_gateway->intent_controller->expects( $this->never() )->method( 'update_and_confirm_payment_intent' );

		$response = $this->mock_gateway->process_payment( $order_id );

		$this->assertEquals( $matches ? 'success' : 'failure', $response['result'] );
		$order = wc_get_order( $order_id );
		$this->assertSame( $matches, (bool) $order->get_date_paid() );
		$this->assertSame( $matches ? 'processing' : 'failed', $order->get_status() );
		$this->assertSame( $matches ? 'ch_reused_' . $order_id : '', $order->get_transaction_id() );
	}

	/**
	 * Provides order changes for payment-method and confirmation-token retries.
	 *
	 * @since x.x.x
	 *
	 * @return array
	 */
	public function provide_successful_intent_retries(): array {
		return [
			'payment method, unchanged'            => [ 'unchanged', false ],
			'payment method, changed total'        => [ 'total', false ],
			'payment method, changed currency'     => [ 'currency', false ],
			'confirmation token, unchanged'        => [ 'unchanged', true ],
			'confirmation token, changed total'    => [ 'total', true ],
			'confirmation token, changed currency' => [ 'currency', true ],
		];
	}

	/**
	 * Test that a failed payment intent is not reused and a new one is created instead.
	 *
	 * @param bool $pmc_enabled Whether the payment method configurations are enabled.
	 * @param bool $setting_enabled Whether the optimized checkout setting is enabled.
	 * @param bool $expected The expected result of the `is_oc_enabled` method.
	 * @return void
	 *
	 * @dataProvider provide_test_is_oc_enabled
	 */
	public function test_is_oc_enabled( $pmc_enabled, $setting_enabled, $expected ) {
		if ( $pmc_enabled ) {
			PMC_Test_Helper::enable_pmc();

			// Mock the payment method configuration for the test, to avoid it being disabled by default.
			PMC_Test_Helper::cache_mocked_configuration();
		}

		if ( $setting_enabled ) {
			OC_Test_Helper::enable_oc();
		}

		// Reset the cached main gateway so that get_main_stripe_gateway() re-evaluates the
		// current settings and picks UPE vs. OCS based on them.
		$reflection = new ReflectionProperty( WC_Stripe::class, 'stripe_gateway' );
		$reflection->setAccessible( true );
		$reflection->setValue( WC_Stripe::get_instance(), null );

		$gateway = WC_Stripe::get_instance()->get_main_stripe_gateway();
		$actual  = $gateway->is_oc_enabled();

		// Clean up
		PMC_Test_Helper::disable_pmc();
		PMC_Test_Helper::delete_cached_configuration();
		OC_Test_Helper::disable_oc();
		$reflection->setValue( WC_Stripe::get_instance(), null );

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Data provider for `test_is_oc_enabled`.
	 *
	 * @return array[]
	 */
	public function provide_test_is_oc_enabled() {
		return [
			'Disabled (all disabled)' => [
				'pmc enabled'   => false,
				'setting value' => false,
				'expected'      => false,
			],
			'Disabled (pmc enabled)'  => [
				'pmc enabled'   => true,
				'setting value' => false,
				'expected'      => false,
			],
			'Enabled'                 => [
				'pmc enabled'   => true,
				'setting value' => true,
				'expected'      => true,
			],
		];
	}

	/**
	 * Test for `get_payment_method_instance`.
	 *
	 * @return void
	 */
	public function test_get_payment_method_instance() {
		$actual = $this->mock_gateway->get_payment_method_instance( WC_Stripe_Payment_Methods::CARD );
		$this->assertInstanceOf( WC_Stripe_UPE_Payment_Method_CC::class, $actual );
	}

	/**
	 * Test for `add_bnpl_debug_metadata`.
	 *
	 * @return void
	 */
	public function test_add_bnpl_debug_metadata() {
		$init_oc_enabled  = $this->mock_gateway->oc_enabled;
		$init_pmc_enabled = $this->mock_gateway->settings['pmc_enabled'] ?? null;

		$this->mock_gateway->oc_enabled              = true;
		$this->mock_gateway->settings['pmc_enabled'] = true;

		$order = WC_Helper_Order::create_order();

		$result = apply_filters( 'wc_stripe_intent_metadata', [], $order );

		// Reset all variables and filters.
		$this->mock_gateway->oc_enabled = $init_oc_enabled;
		if ( null === $init_pmc_enabled ) {
			unset( $this->mock_gateway->settings['pmc_enabled'] );
		} else {
			$this->mock_gateway->settings['pmc_enabled'] = $init_pmc_enabled ? 'yes' : 'no';
		}

		$this->assertArrayHasKey( 'is_legacy_checkout_enabled', $result );
		$this->assertArrayHasKey( 'is_oc_enabled', $result );
		$this->assertEquals( 'yes', $result['is_oc_enabled'] );
		$this->assertArrayHasKey( 'pmc_enabled', $result );
		$this->assertEquals( 'yes', $result['pmc_enabled'] );
	}

	/**
	 * Test that get_customer_id_for_order() correctly creates or updates customers with billing details.
	 *
	 * For guest users, billing details are retrieved from the order object.
	 * For logged-in users, billing details come from user meta (user email and user meta fields),
	 * with the order parameter available as a fallback when user data is missing.
	 *
	 * @dataProvider provide_get_customer_id_for_order_billing_details_test_cases
	 *
	 * @param string $scenario_name Description of the test scenario.
	 * @param bool   $is_guest Whether the order is for a guest user.
	 * @param string $existing_stripe_customer_id Existing Stripe customer ID for the user (empty for new customer).
	 * @param string $expected_customer_id Expected Stripe customer ID to be returned.
	 * @param string $api_url_pattern Pattern to match the API URL.
	 * @param array  $billing_data Billing data to set on the order (and user meta for logged-in users).
	 * @param array  $expected_customer_data Expected customer data in the API request.
	 *
	 * @return void
	 */
	public function test_get_customer_id_for_order_retrieves_billing_details_from_order( string $scenario_name, bool $is_guest, string $existing_stripe_customer_id, string $expected_customer_id, string $api_url_pattern, array $billing_data, array $expected_customer_data ) {
		// Create user if needed.
		$user_id     = 0;
		$customer_id = 0;
		$user_email  = '';
		if ( ! $is_guest ) {
			// For logged-in users, the code uses user email and user meta, not order data.
			// Set user email to match expected data, and set user meta to match order billing data.
			$user_email  = $billing_data['email'];
			$user_id     = wp_create_user( 'testuser_' . uniqid(), 'password', $user_email );
			$customer_id = $user_id;
			if ( ! empty( $existing_stripe_customer_id ) ) {
				update_user_option( $user_id, '_stripe_customer_id', $existing_stripe_customer_id );
			}
			// Set user meta to match the order billing data.
			// For logged-in users, user meta takes precedence over order data.
			update_user_meta( $user_id, 'billing_first_name', $billing_data['first_name'] );
			update_user_meta( $user_id, 'billing_last_name', $billing_data['last_name'] );
			update_user_meta( $user_id, 'billing_address_1', $billing_data['address_1'] );
			update_user_meta( $user_id, 'billing_address_2', $billing_data['address_2'] ?? '' );
			update_user_meta( $user_id, 'billing_city', $billing_data['city'] );
			update_user_meta( $user_id, 'billing_state', $billing_data['state'] );
			update_user_meta( $user_id, 'billing_postcode', $billing_data['postcode'] );
			update_user_meta( $user_id, 'billing_country', $billing_data['country'] );
		}

		// Create an order with specific billing details.
		$order = WC_Helper_Order::create_order( $customer_id );
		$order->set_billing_email( $billing_data['email'] );
		$order->set_billing_first_name( $billing_data['first_name'] );
		$order->set_billing_last_name( $billing_data['last_name'] );
		$order->set_billing_address_1( $billing_data['address_1'] );
		$order->set_billing_address_2( $billing_data['address_2'] ?? '' );
		$order->set_billing_city( $billing_data['city'] );
		$order->set_billing_state( $billing_data['state'] );
		$order->set_billing_postcode( $billing_data['postcode'] );
		$order->set_billing_country( $billing_data['country'] );
		$order->save();

		// Ensure no customer ID is set on the order.
		$order_helper = WC_Stripe_Order_Helper::get_instance();
		$order_helper->delete_stripe_customer_id( $order );

		// Mock the API request to verify billing details are used.
		$api_called    = false;
		$captured_args = null;

		$mock_http_filter = function ( $preempt, $parsed_args, $url ) use ( &$api_called, &$captured_args, $expected_customer_data, $api_url_pattern, $expected_customer_id ) {
			if ( preg_match( $api_url_pattern, $url ) ) {
				$api_called    = true;
				$captured_args = $parsed_args;

				// Return a mock successful response.
				return [
					'response' => [
						'code'    => 200,
						'message' => 'OK',
					],
					'headers'  => [ 'Content-Type' => 'application/json' ],
					'body'     => wp_json_encode(
						[
							'id'    => $expected_customer_id,
							'email' => $expected_customer_data['email'],
							'name'  => $expected_customer_data['name'],
						]
					),
				];
			}

			return $preempt;
		};

		add_filter( 'pre_http_request', $mock_http_filter, 10, 3 );

		// Create a mock gateway instance with specific methods mocked.
		// The mock inherits all methods from WC_Stripe_UPE_Payment_Gateway, including the private method we'll test.
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->onlyMethods( [ 'get_stripe_customer_id', 'get_user_from_order', 'is_valid_pay_for_order_endpoint' ] )
			->getMock();

		// Use reflection to access the private method on the mock instance.
		// The mock inherits the method from the parent class, so reflection works correctly.
		$reflection = new \ReflectionClass( $gateway );
		$method     = $reflection->getMethod( 'get_customer_id_for_order' );
		$method->setAccessible( true );

		$gateway->expects( $this->once() )
			->method( 'get_stripe_customer_id' )
			->with( $order )
			->willReturn( '' ); // No customer ID on order.

		if ( ! $is_guest ) {
			$user = get_user_by( 'id', $user_id );
		} else {
			$user     = new \WP_User();
			$user->ID = 0;
		}

		$gateway->expects( $this->once() )
			->method( 'get_user_from_order' )
			->with( $order )
			->willReturn( $user );

		$gateway->expects( $this->any() )
			->method( 'is_valid_pay_for_order_endpoint' )
			->willReturn( false );

		try {
			// Call the method.
			$result_customer_id = $method->invoke( $gateway, $order );

			// Verify the API was called and billing details were used.
			$this->assertTrue( $api_called, "Stripe API should have been called to {$scenario_name}." );
			$this->assertEquals( $expected_customer_id, $result_customer_id );

			// Verify the request body contains the expected billing details.
			// The body is passed as an array to wp_safe_remote_post, so we check it directly.
			if ( $captured_args && isset( $captured_args['body'] ) ) {
				$request_body = $captured_args['body'];
				// Ensure we have an array (wp_safe_remote_post receives body as array).
				$this->assertIsArray( $request_body, 'Request body should be an array.' );

				// Verify that the order object is NOT included in the API request (main purpose of this PR).
				$this->assertArrayNotHasKey( 'order', $request_body, 'Order object should not be included in the API request.' );

				// Verify billing details from the order are used in the customer creation/update request.
				$this->assertEquals( $expected_customer_data['email'], $request_body['email'] ?? '', 'Billing email should match order billing email.' );
				$this->assertEquals( $expected_customer_data['name'], $request_body['name'] ?? '', 'Billing name should match order billing name.' );

				// Verify address details are present and match the order.
				$this->assertArrayHasKey( 'address', $request_body, 'Request should include address data.' );
				$this->assertEquals( $expected_customer_data['address']['line1'], $request_body['address']['line1'] ?? '', 'Billing address line1 should match order.' );
				if ( ! empty( $expected_customer_data['address']['line2'] ) ) {
					$this->assertEquals( $expected_customer_data['address']['line2'], $request_body['address']['line2'] ?? '', 'Billing address line2 should match order.' );
				} else {
					// When line2 is empty, verify it's either not present or empty in the request body.
					$this->assertTrue(
						null === $request_body['address']['line2'] || '' === $request_body['address']['line2'],
						'Billing address line2 should be empty or not present when order has no line2.'
					);
				}

				$this->assertEquals( $expected_customer_data['address']['city'], $request_body['address']['city'] ?? '', 'Billing city should match order.' );
				$this->assertEquals( $expected_customer_data['address']['state'], $request_body['address']['state'] ?? '', 'Billing state should match order.' );
				$this->assertEquals( $expected_customer_data['address']['postal_code'], $request_body['address']['postal_code'] ?? '', 'Billing postal code should match order.' );
				$this->assertEquals( $expected_customer_data['address']['country'], $request_body['address']['country'] ?? '', 'Billing country should match order.' );
			}
		} finally {
			remove_filter( 'pre_http_request', $mock_http_filter );

			if ( $user_id > 0 ) {
				wp_delete_user( $user_id );
			}
		}
	}

	/**
	 * Data provider for test_get_customer_id_for_order_retrieves_billing_details_from_order.
	 *
	 * @return array Test cases.
	 */
	public function provide_get_customer_id_for_order_billing_details_test_cases() {
		return [
			'creating customer for guest user'     => [
				'scenario_name'               => 'create customer',
				'is_guest'                    => true,
				'existing_stripe_customer_id' => '',
				'expected_customer_id'        => 'cus_test123',
				'api_url_pattern'             => '#/v1/customers$#',
				'billing_data'                => [
					'email'      => 'test-billing@example.com',
					'first_name' => 'TestFirstName',
					'last_name'  => 'TestLastName',
					'address_1'  => '123 Test Street',
					'address_2'  => 'Apt 4B',
					'city'       => 'TestCity',
					'state'      => 'CA',
					'postcode'   => '90210',
					'country'    => 'US',
				],
				'expected_customer_data'      => [
					'email'       => 'test-billing@example.com',
					'name'        => 'TestFirstName TestLastName',
					'description' => 'Name: TestFirstName TestLastName, Guest',
					'address'     => [
						'line1'       => '123 Test Street',
						'line2'       => 'Apt 4B',
						'city'        => 'TestCity',
						'state'       => 'CA',
						'postal_code' => '90210',
						'country'     => 'US',
					],
				],
			],
			'updating customer for logged-in user' => [
				'scenario_name'               => 'update customer',
				'is_guest'                    => false,
				'existing_stripe_customer_id' => 'cus_existing123',
				'expected_customer_id'        => 'cus_existing123',
				'api_url_pattern'             => '#/v1/customers/cus_existing123$#',
				'billing_data'                => [
					'email'      => 'updated-billing@example.com',
					'first_name' => 'UpdatedFirstName',
					'last_name'  => 'UpdatedLastName',
					'address_1'  => '456 Updated Street',
					'address_2'  => '',
					'city'       => 'UpdatedCity',
					'state'      => 'NY',
					'postcode'   => '10001',
					'country'    => 'US',
				],
				// For logged-in users, user email and user meta are used (not order data).
				// The expected data should match what will be in user meta (set in the test).
				'expected_customer_data'      => [
					'email'   => 'updated-billing@example.com', // User email matches order email (set in test)
					'name'    => 'UpdatedFirstName UpdatedLastName',
					'address' => [
						'line1'       => '456 Updated Street',
						'line2'       => '',
						'city'        => 'UpdatedCity',
						'state'       => 'NY',
						'postal_code' => '10001',
						'country'     => 'US',
					],
				],
			],
		];
	}

	/**
	 * Test `get_excluded_payment_method_types` in various scenarios.
	 *
	 * @param array  $unsupported_methods        Unsupported payment methods from PMC.
	 * @param callable|null $filter_callback     Filter callback function or null.
	 * @param array  $expected_excluded          Payment methods expected to be excluded.
	 * @param array  $expected_not_excluded      Payment methods expected NOT to be excluded.
	 * @return void
	 * @dataProvider provide_test_get_excluded_payment_method_types
	 */
	public function test_get_excluded_payment_method_types( array $unsupported_methods, $filter_callback, array $expected_excluded, array $expected_not_excluded ) {
		$initial_settings = WC_Stripe_Helper::get_stripe_settings();
		$settings_base    = WC_Stripe_Helper::get_stripe_settings();

		// Set up settings with PMC enabled and test mode
		$settings = array_merge(
			$settings_base,
			[
				'pmc_enabled'          => 'yes',
				'testmode'             => 'yes',
				'test_publishable_key' => 'pk_test_1234567890',
				'test_secret_key'      => 'sk_test_1234567890',
				'test_connection_type' => 'connect',
			]
		);
		WC_Stripe_Helper::update_main_stripe_settings( $settings );

		// Build mock API response with unsupported enabled methods
		$pmc_data = (object) [
			'id'       => 'pmc_test',
			'parent'   => \WC_Stripe_Payment_Method_Configurations::TEST_MODE_CONFIGURATION_PARENT_ID,
			'active'   => true,
			'livemode' => false,
		];

		foreach ( $unsupported_methods as $method_id ) {
			$pmc_data->$method_id = (object) [
				'display_preference' => (object) [ 'value' => 'on' ],
			];
		}

		$mock_api_response = (object) [
			'data' => [ $pmc_data ],
		];

		$mock_api = $this->getMockBuilder( WC_Stripe_API::class )
			->disableOriginalConstructor()
			->getMock();

		$mock_api->method( 'get_payment_method_configurations' )
			->willReturn( $mock_api_response );

		$reflection = new \ReflectionClass( WC_Stripe_API::class );
		$property   = $reflection->getProperty( 'instance' );
		$property->setAccessible( true );
		$property->setValue( null, $mock_api );

		// Clear cache
		delete_option( \WC_Stripe_Payment_Method_Configurations::FETCH_COOLDOWN_OPTION_KEY );
		\WC_Stripe_Payment_Method_Configurations::clear_payment_method_configuration_cache();

		// Add filter if provided
		if ( null !== $filter_callback ) {
			add_filter( 'wc_stripe_ocs_non_excludable_payment_methods', $filter_callback );
		}

		// Create gateway instance and call method via reflection
		$gateway            = new WC_Stripe_UPE_Payment_Gateway();
		$reflection_gateway = new \ReflectionClass( WC_Stripe_UPE_Payment_Gateway::class );
		$method             = $reflection_gateway->getMethod( 'get_excluded_payment_method_types' );
		$method->setAccessible( true );

		$excluded_methods = $method->invoke( $gateway );

		// Cleanup
		if ( null !== $filter_callback ) {
			remove_filter( 'wc_stripe_ocs_non_excludable_payment_methods', $filter_callback );
		}
		WC_Stripe_Helper::update_main_stripe_settings( $initial_settings );
		$property->setValue( null, null );
		delete_option( \WC_Stripe_Payment_Method_Configurations::FETCH_COOLDOWN_OPTION_KEY );
		\WC_Stripe_Payment_Method_Configurations::clear_payment_method_configuration_cache();

		// Assertions.
		foreach ( $expected_excluded as $method_id ) {
			$this->assertContains(
				$method_id,
				$excluded_methods,
				"Expected method '{$method_id}' to be excluded."
			);
		}

		foreach ( $expected_not_excluded as $method_id ) {
			$this->assertNotContains(
				$method_id,
				$excluded_methods,
				"Expected method '{$method_id}' NOT to be excluded."
			);
		}

		// Amazon Pay should always be excluded
		$this->assertContains(
			WC_Stripe_Payment_Methods::AMAZON_PAY,
			$excluded_methods,
			'Amazon Pay should always be excluded.'
		);
	}

	/**
	 * Data provider for `test_get_excluded_payment_method_types`.
	 *
	 * @return array
	 */
	public function provide_test_get_excluded_payment_method_types(): array {
		return [
			'No filter, unsupported methods'                                     => [
				'unsupported_methods'   => [ 'fpx', 'naver_pay', 'paypal' ],
				'filter_callback'       => null,
				'expected_excluded'     => [ 'fpx', 'naver_pay', 'paypal', WC_Stripe_Payment_Methods::AMAZON_PAY ],
				'expected_not_excluded' => [],
			],
			'Filter with unsupported methods'                                    => [
				'unsupported_methods'   => [ 'fpx', 'naver_pay', 'abc' ],
				'filter_callback'       => function () {
					return [ 'abc' ];
				},
				'expected_excluded'     => [ 'fpx', 'naver_pay', WC_Stripe_Payment_Methods::AMAZON_PAY ],
				'expected_not_excluded' => [ 'abc' ],
			],
			'Filter with empty array'                                            => [
				'unsupported_methods'   => [ 'fpx', 'naver_pay' ],
				'filter_callback'       => function () {
					return [];
				},
				'expected_excluded'     => [ 'fpx', 'naver_pay', WC_Stripe_Payment_Methods::AMAZON_PAY ],
				'expected_not_excluded' => [],
			],
			'Filter with non-string values'                                      => [
				'unsupported_methods'   => [ 'fpx', 'naver_pay', 'paypal', 'abc' ],
				'filter_callback'       => function () {
					return [ 123, null, 'abc', [], 'valid_method' ];
				},
				'expected_excluded'     => [ 'fpx', 'naver_pay', 'paypal', WC_Stripe_Payment_Methods::AMAZON_PAY ],
				'expected_not_excluded' => [ 'abc', 'valid_method' ],
			],
			'Filter with methods already in NON_EXCLUDABLE_PAYMENT_METHOD_TYPES' => [
				'unsupported_methods'   => [ 'fpx', 'naver_pay', 'paypal' ],
				'filter_callback'       => function () {
					return [ 'link', 'apple_pay', 'abc' ];
				},
				'expected_excluded'     => [ 'fpx', 'naver_pay', 'paypal', WC_Stripe_Payment_Methods::AMAZON_PAY ],
				'expected_not_excluded' => [ 'link', 'apple_pay', 'abc' ],
			],
			'No unsupported methods'                                             => [
				'unsupported_methods'   => [],
				'filter_callback'       => null,
				'expected_excluded'     => [ WC_Stripe_Payment_Methods::AMAZON_PAY ],
				'expected_not_excluded' => [],
			],
			'Filter with duplicate values'                                       => [
				'unsupported_methods'   => [ 'fpx', 'naver_pay' ],
				'filter_callback'       => function () {
					return [ 'fpx', 'fpx', 'naver_pay' ];
				},
				'expected_excluded'     => [ WC_Stripe_Payment_Methods::AMAZON_PAY ],
				'expected_not_excluded' => [ 'fpx', 'naver_pay' ],
			],
		];
	}

	/**
	 * In wp-admin (block editor preview) no shopper country exists and the
	 * preview has no recompute path, so no country exclusions may be seeded.
	 *
	 * @return void
	 */
	public function test_get_country_excluded_payment_method_types_skips_admin() {
		set_current_screen( 'edit-post' );

		try {
			$gateway = new WC_Stripe_UPE_Payment_Gateway();
			$method  = new ReflectionMethod( $gateway, 'get_country_excluded_payment_method_types' );
			$method->setAccessible( true );

			$this->assertSame( [], $method->invoke( $gateway ) );
		} finally {
			set_current_screen( 'front' );
		}
	}

	/**
	 * Methods must be excluded when their get_available_billing_countries() list —
	 * including domestic-only and Klarna narrowing — omits the billing country.
	 *
	 * @param string      $billing_country Billing country supplied to the gateway.
	 * @param string[]    $enabled_methods Enabled-at-checkout method IDs.
	 * @param string[]    $expected        Expected excluded method IDs.
	 * @param string|null $account_country Stripe account country to mock, if needed.
	 * @param string|null $store_currency  Store currency to set, if needed.
	 * @return void
	 * @dataProvider provide_test_get_country_restricted_excluded_payment_method_types
	 */
	public function test_get_country_restricted_excluded_payment_method_types( string $billing_country, array $enabled_methods, array $expected, ?string $account_country = null, ?string $store_currency = null ) {
		$original_account = WC_Stripe::get_instance()->account;

		if ( null !== $account_country ) {
			$this->set_stripe_account_data( [ 'country' => $account_country ] );
		}

		if ( null !== $store_currency ) {
			update_option( 'woocommerce_currency', $store_currency );
		}

		try {
			$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
				->onlyMethods( [ 'get_upe_enabled_at_checkout_payment_method_ids' ] )
				->getMock();
			$gateway->method( 'get_upe_enabled_at_checkout_payment_method_ids' )->willReturn( $enabled_methods );

			$method = new ReflectionMethod( $gateway, 'get_country_restricted_excluded_payment_method_types' );
			$method->setAccessible( true );

			$this->assertSame( $expected, array_values( $method->invoke( $gateway, $billing_country ) ) );
		} finally {
			WC_Stripe::get_instance()->account = $original_account;
		}
	}

	/**
	 * The billing country seeding OC exclusions must come from the order on
	 * pay-for-order and from the session customer elsewhere.
	 *
	 * @param bool   $is_pay_for_order Whether the pay-for-order endpoint is active.
	 * @param string $order_country    Billing country set on the order.
	 * @param string $customer_country Billing country set on the session customer.
	 * @param string $expected         Expected resolved billing country.
	 * @return void
	 * @dataProvider provide_test_get_billing_country_for_checkout
	 */
	public function test_get_billing_country_for_checkout( bool $is_pay_for_order, string $order_country, string $customer_country, string $expected ) {
		$order = WC_Helper_Order::create_order();
		$order->set_billing_country( $order_country );
		$order->save();

		$previous_customer_country = WC()->customer->get_billing_country();
		set_query_var( 'order-pay', $order->get_id() );
		WC()->customer->set_billing_country( $customer_country );

		try {
			$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
				->onlyMethods( [ 'is_valid_pay_for_order_endpoint' ] )
				->getMock();
			$gateway->method( 'is_valid_pay_for_order_endpoint' )->willReturn( $is_pay_for_order );

			$method = new ReflectionMethod( $gateway, 'get_billing_country_for_checkout' );
			$method->setAccessible( true );

			$this->assertSame( $expected, $method->invoke( $gateway ) );
		} finally {
			set_query_var( 'order-pay', 0 );
			WC()->customer->set_billing_country( $previous_customer_country );
		}
	}

	/**
	 * Data provider for `test_get_billing_country_for_checkout`.
	 *
	 * @return array
	 */
	public function provide_test_get_billing_country_for_checkout(): array {
		return [
			'order country wins on pay-for-order'     => [ true, 'NL', 'DE', 'NL' ],
			'customer country used off pay-for-order' => [ false, 'NL', 'DE', 'DE' ],
			'empty order country stays empty'         => [ true, '', 'DE', '' ],
		];
	}

	/**
	 * Data provider for `test_get_country_restricted_excluded_payment_method_types`.
	 *
	 * @return array
	 */
	public function provide_test_get_country_restricted_excluded_payment_method_types(): array {
		return [
			'iDEAL excluded outside NL'          => [ 'US', [ 'card', 'ideal' ], [ 'ideal' ] ],
			'iDEAL kept in NL'                   => [ 'NL', [ 'card', 'ideal' ], [] ],
			'iDEAL kept for lowercase input'     => [ 'nl', [ 'card', 'ideal' ], [] ],
			'unknown country excludes iDEAL'     => [ '', [ 'card', 'ideal' ], [ 'ideal' ] ],
			'card never excluded'                => [ 'US', [ 'card' ], [] ],
			'Affirm excluded for CA, US account' => [ 'CA', [ 'card', 'affirm' ], [ 'affirm' ], 'US' ],
			'Affirm kept for US, US account'     => [ 'US', [ 'card', 'affirm' ], [], 'US' ],
			'Klarna excluded for SE, FR/EUR'     => [ 'SE', [ 'card', 'klarna' ], [ 'klarna' ], 'FR', 'EUR' ],
			'Klarna kept for DE, FR/EUR'         => [ 'DE', [ 'card', 'klarna' ], [], 'FR', 'EUR' ],
		];
	}

	/**
	 * Data provider for test_payment_scripts_enqueues_correct_assets.
	 *
	 * @return array[]
	 */
	public function provider_payment_scripts_enqueue_scenarios() {
		/*
		 * NOTE: The Amazon Pay payment method MUST be enabled for the express payment method to be detected as available.
		 */
		return [
			'Product page with ECE off, no Amazon Pay'            => [
				'page_type'                                 => 'product',
				'express_checkout'                          => 'no',
				'express_checkout_button_locations'         => [],
				'upe_checkout_experience_accepted_payments' => [ WC_Stripe_Payment_Methods::CARD ],
				'amazon_pay_button_locations'               => [],
				'expected_stripe'                           => true,
				'expected_upe_classic'                      => false,
			],
			'Cart page with ECE off, no Amazon Pay'               => [
				'page_type'                                 => 'cart',
				'express_checkout'                          => 'no',
				'express_checkout_button_locations'         => [],
				'upe_checkout_experience_accepted_payments' => [ WC_Stripe_Payment_Methods::CARD ],
				'amazon_pay_button_locations'               => [],
				'expected_stripe'                           => true,
				'expected_upe_classic'                      => false,
			],
			'Cart page with ECE on at cart'                       => [
				'page_type'                                 => 'cart',
				'express_checkout'                          => 'yes',
				'express_checkout_button_locations'         => [ 'cart' ],
				'upe_checkout_experience_accepted_payments' => [ WC_Stripe_Payment_Methods::CARD ],
				'amazon_pay_button_locations'               => [],
				'expected_stripe'                           => true,
				'expected_upe_classic'                      => false,
			],
			'Cart page with ECE off, Amazon Pay on at cart'       => [
				'page_type'                                 => 'cart',
				'express_checkout'                          => 'no',
				'express_checkout_button_locations'         => [],
				'upe_checkout_experience_accepted_payments' => [ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::AMAZON_PAY ],
				'amazon_pay_button_locations'               => [ 'cart' ],
				'expected_stripe'                           => true,
				'expected_upe_classic'                      => false,
			],
			'Product page with ECE on at product'                 => [
				'page_type'                                 => 'product',
				'express_checkout'                          => 'yes',
				'express_checkout_button_locations'         => [ 'product' ],
				'upe_checkout_experience_accepted_payments' => [ WC_Stripe_Payment_Methods::CARD ],
				'amazon_pay_button_locations'               => [],
				'expected_stripe'                           => true,
				'expected_upe_classic'                      => false,
			],
			'Product page with ECE off, Amazon Pay on at product' => [
				'page_type'                                 => 'product',
				'express_checkout'                          => 'no',
				'express_checkout_button_locations'         => [],
				'upe_checkout_experience_accepted_payments' => [ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::AMAZON_PAY ],
				'amazon_pay_button_locations'               => [ 'product' ],
				'expected_stripe'                           => true,
				'expected_upe_classic'                      => false,
			],
			'Checkout page with ECE off and Amazon Pay off'       => [
				'page_type'                                 => 'checkout',
				'express_checkout'                          => 'no',
				'express_checkout_button_locations'         => [],
				'upe_checkout_experience_accepted_payments' => [ WC_Stripe_Payment_Methods::CARD ],
				'amazon_pay_button_locations'               => [],
				'expected_stripe'                           => true,
				'expected_upe_classic'                      => true,
			],
		];
	}

	/**
	 * Test that payment_scripts() enqueues the correct assets based on page type and express checkout settings.
	 *
	 * @dataProvider provider_payment_scripts_enqueue_scenarios
	 *
	 * @param string $page_type                                 Page type: 'product', 'cart', or 'checkout'.
	 * @param string $express_checkout                          Express checkout enabled: 'yes' or 'no'.
	 * @param array  $express_checkout_button_locations         Express checkout button locations.
	 * @param array  $upe_checkout_experience_accepted_payments Enabled UPE payment methods.
	 * @param array  $amazon_pay_button_locations               Amazon Pay button locations.
	 * @param bool   $expected_stripe                           Whether 'stripe' script should be enqueued.
	 * @param bool   $expected_upe_classic                      Whether 'wc-stripe-upe-classic' script should be enqueued.
	 */
	public function test_payment_scripts_enqueues_correct_assets( $page_type, $express_checkout, $express_checkout_button_locations, $upe_checkout_experience_accepted_payments, $amazon_pay_button_locations, $expected_stripe, $expected_upe_classic ) {
		$product            = null;
		$is_cart_filter     = null;
		$is_checkout_filter = null;

		if ( 'product' === $page_type ) {
			$product = WC_Helper_Product::create_simple_product();
			$this->go_to( get_permalink( $product->get_id() ) );
		} elseif ( 'cart' === $page_type ) {
			$is_cart_filter = function () {
				return true;
			};
			add_filter( 'woocommerce_is_cart', $is_cart_filter );
		} elseif ( 'checkout' === $page_type ) {
			$is_checkout_filter = function () {
				return true;
			};
			add_filter( 'woocommerce_is_checkout', $is_checkout_filter );
		}

		$original_render_count                                     = $GLOBALS['wp_actions']['woocommerce_before_checkout_form'] ?? 0;
		$GLOBALS['wp_actions']['woocommerce_before_checkout_form'] = (int) ( 'checkout' === $page_type ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate the render signal between page fixtures.

		$original_settings = WC_Stripe_Helper::get_stripe_settings();

		$stripe_settings                                      = $original_settings;
		$stripe_settings['enabled']                           = 'yes';
		$stripe_settings['express_checkout']                  = $express_checkout;
		$stripe_settings['express_checkout_button_locations'] = $express_checkout_button_locations;
		$stripe_settings['upe_checkout_experience_accepted_payments'] = $upe_checkout_experience_accepted_payments;
		$stripe_settings['amazon_pay_button_locations']               = $amazon_pay_button_locations;
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		try {
			$gateway          = new WC_Stripe_UPE_Payment_Gateway();
			$gateway->enabled = 'yes';

			$this->clean_up_scripts(
				[ 'stripe', 'wc-stripe-upe-classic', 'wc-stripe-checkout-settings' ],
				[ 'stripelink_styles', 'wc-stripe-upe-classic' ]
			);

			$gateway->payment_scripts();

			$this->assertSame( $expected_stripe, wp_script_is( 'stripe', 'enqueued' ), 'Unexpected enqueue state for stripe JS.' );
			$this->assertSame( $expected_upe_classic, wp_script_is( 'wc-stripe-upe-classic', 'enqueued' ), 'Unexpected enqueue state for wc-stripe-upe-classic.' );
		} finally {
			$GLOBALS['wp_actions']['woocommerce_before_checkout_form'] = $original_render_count; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate the render signal between page fixtures.
			WC_Stripe_Helper::update_main_stripe_settings( $original_settings );

			$this->clean_up_scripts(
				[ 'stripe', 'wc-stripe-upe-classic', 'wc-stripe-checkout-settings' ],
				[ 'stripelink_styles', 'wc-stripe-upe-classic' ]
			);

			if ( $product ) {
				$product->delete( true );
			}

			if ( $is_checkout_filter ) {
				remove_filter( 'woocommerce_is_checkout', $is_checkout_filter );
			}

			if ( $is_cart_filter ) {
				remove_filter( 'woocommerce_is_cart', $is_cart_filter );
			}
		}
	}

	/**
	 * Settings must survive layout gating, including filters used by extensions on Blocks pages.
	 *
	 * @since x.x.x
	 * @dataProvider provide_checkout_script_layouts
	 * @param string $content Page content.
	 * @param bool   $is_checkout Whether WooCommerce identifies the page as checkout.
	 * @param string $endpoint Special checkout endpoint, if any.
	 * @param bool   $expected_classic Whether the classic runtime is required.
	 * @param bool   $is_cart Whether this is the configured cart page.
	 * @param bool   $form_rendered Whether the classic form has been rendered.
	 * @return void
	 */
	public function test_payment_scripts_for_checkout_layouts( $content, $is_checkout, $endpoint, $expected_classic, $is_cart = false, $form_rendered = false ): void {
		$original_render_count                                     = $GLOBALS['wp_actions']['woocommerce_before_checkout_form'] ?? 0;
		$GLOBALS['wp_actions']['woocommerce_before_checkout_form'] = (int) $form_rendered; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate the render signal between page fixtures.
		$original_account_page                                     = get_option( 'woocommerce_myaccount_page_id' );
		$original_cart_page                                        = get_option( 'woocommerce_cart_page_id' );
		$page = self::factory()->post->create(
			[
				'post_type'    => 'page',
				'post_content' => $content,
			]
		);
		if ( 'add-payment-method' === $endpoint ) {
			update_option( 'woocommerce_myaccount_page_id', $page );
		}
		if ( $is_cart ) {
			update_option( 'woocommerce_cart_page_id', $page );
		}
		$this->go_to( get_permalink( $page ) );
		$checkout_filter = static function () use ( $is_checkout ) {
			return $is_checkout;
		};
		$params_filter   = static function ( $params ) {
			$params['locale'] = 'fr';
			return $params;
		};
		add_filter( 'woocommerce_is_checkout', $checkout_filter );
		add_filter( 'wc_stripe_upe_params', $params_filter );
		if ( 'change_payment_method' === $endpoint ) {
			$_GET[ $endpoint ] = 123;
		} elseif ( $endpoint ) {
			$GLOBALS['wp']->query_vars[ $endpoint ] = 123;
		}

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->onlyMethods( [ 'javascript_params', 'should_skip_full_payment_scripts' ] )
			->getMock();
		$gateway->expects( $this->once() )->method( 'javascript_params' )->willReturn( [ 'key' => 'pk_test_example' ] );
		$gateway->expects( $this->once() )->method( 'should_skip_full_payment_scripts' )->willReturn( false );
		$gateway->enabled = 'yes';
		$this->clean_up_scripts( [ 'stripe', 'wc-stripe-upe-classic', 'wc-stripe-checkout-settings' ] );

		$cart_page_cache = null;
		if ( $is_cart && property_exists( CartCheckoutUtils::class, 'is_cart_page' ) ) {
			// WooCommerce's request cache survives navigation between fixtures in the same PHP process.
			$cart_page_cache = new ReflectionProperty( CartCheckoutUtils::class, 'is_cart_page' );
			$cart_page_cache->setAccessible( true );
			$original_cart_page_cache = $cart_page_cache->getValue();
			$cart_page_cache->setValue( null, null );
		}

		try {
			if ( $is_cart ) {
				$this->assertTrue( is_cart() );
			}
			$gateway->payment_scripts();
			$this->assertSame( $expected_classic, wp_script_is( 'wc-stripe-upe-classic', 'enqueued' ) );
			foreach ( [ 'wc-stripe-upe-classic', 'stripelink_styles' ] as $handle ) {
				$this->assertTrue( wp_style_is( $handle, 'registered' ) );
				$this->assertSame( $expected_classic, wp_style_is( $handle, 'enqueued' ), $handle );
			}
			$this->assertTrue( wp_script_is( 'wc-stripe-checkout-settings', 'enqueued' ) );
			$this->assertStringContainsString( '"locale":"fr"', wp_scripts()->get_data( 'wc-stripe-checkout-settings', 'data' ) );

			// Extensions can still explicitly request the real classic runtime on a custom page.
			wp_enqueue_script( 'wc-stripe-upe-classic' );
			$this->assertStringEndsWith( '/build/upe-classic.js', wp_scripts()->registered['wc-stripe-upe-classic']->src );
			$this->assertContains( 'wc-stripe-checkout-settings', wp_scripts()->registered['wc-stripe-upe-classic']->deps );
		} finally {
			$GLOBALS['wp_actions']['woocommerce_before_checkout_form'] = $original_render_count; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Isolate the render signal between page fixtures.
			update_option( 'woocommerce_myaccount_page_id', $original_account_page );
			if ( $is_cart ) {
				update_option( 'woocommerce_cart_page_id', $original_cart_page );
			}
			if ( $cart_page_cache ) {
				$cart_page_cache->setValue( null, $original_cart_page_cache );
			}
			remove_filter( 'woocommerce_is_checkout', $checkout_filter );
			remove_filter( 'wc_stripe_upe_params', $params_filter );
			if ( 'change_payment_method' === $endpoint ) {
				unset( $_GET[ $endpoint ] );
			} elseif ( $endpoint ) {
				unset( $GLOBALS['wp']->query_vars[ $endpoint ] );
			}
			$this->clean_up_scripts( [ 'stripe', 'wc-stripe-upe-classic', 'wc-stripe-checkout-settings' ], [ 'stripelink_styles', 'wc-stripe-upe-classic' ] );
		}
	}

	/**
	 * @since x.x.x
	 * @return array
	 */
	public function provide_checkout_script_layouts(): array {
		return [
			'Blocks cart on a custom page'      => [ '<!-- wp:woocommerce/cart /-->', false, '', false ],
			'Blocks checkout'                   => [ '<!-- wp:woocommerce/checkout /-->', true, '', false ],
			'Blocks checkout on custom page'    => [ '<!-- wp:woocommerce/checkout /-->', false, '', false ],
			'classic checkout'                  => [ '[woocommerce_checkout]', true, '', true, false, true ],
			'classic shortcode block'           => [ '<!-- wp:woocommerce/classic-shortcode {"shortcode":"checkout"} /-->', true, '', true, false, true ],
			'classic cart'                      => [ '[woocommerce_cart]', false, '', false, true ],
			'classic cart block'                => [ '<!-- wp:woocommerce/classic-shortcode {"shortcode":"cart"} /-->', false, '', false, true ],
			'default classic cart block'        => [ '<!-- wp:woocommerce/classic-shortcode /-->', false, '', false, true ],
			'nested classic cart block'         => [ '<!-- wp:group --><!-- wp:woocommerce/classic-shortcode {"shortcode":"cart"} /--><!-- /wp:group -->', false, '', false, true ],
			'checkout block on cart page'       => [ '<!-- wp:woocommerce/classic-shortcode {"shortcode":"cart"} /--><!-- wp:woocommerce/classic-shortcode {"shortcode":"checkout"} /-->', false, '', true, true, true ],
			'nested checkout with Blocks'       => [ '<!-- wp:woocommerce/cart /--><!-- wp:group --><!-- wp:woocommerce/classic-shortcode {"shortcode":"checkout"} /--><!-- /wp:group -->', false, '', true, false, true ],
			'Blocks with classic cart block'    => [ '<!-- wp:woocommerce/checkout /--><!-- wp:woocommerce/classic-shortcode {"shortcode":"cart"} /-->', true, '', false ],
			'mixed classic and Blocks'          => [ '<!-- wp:woocommerce/cart /-->[woocommerce_checkout]', true, '', true, false, true ],
			'unrendered checkout shortcode'     => [ '[woocommerce_checkout]', true, '', false ],
			'rendered checkout with stale post' => [ '<!-- wp:woocommerce/checkout /-->', true, '', true, false, true ],
			'pay for order on Blocks page'      => [ '<!-- wp:woocommerce/checkout /-->', true, 'order-pay', true ],
			'add payment method'                => [ '[woocommerce_my_account]', false, 'add-payment-method', true ],
			'subscription payment change'       => [ '<!-- wp:woocommerce/checkout /-->', true, 'change_payment_method', true ],
		];
	}

	/**
	 * The checkout client only runs Checkout Sessions on the Stripe.js version the
	 * plugin pins, so the params must carry that version name.
	 */
	public function test_javascript_params_exposes_the_pinned_stripe_js_version(): void {
		$gateway = $this->create_gateway_mock_for_javascript_params();

		$params = $gateway->javascript_params();

		$this->assertSame( WC_Stripe_Helper::get_stripe_js_version(), $params['stripeJsVersion'] );
	}

	/**
	 * Build a minimal gateway mock suitable for exercising `javascript_params()`.
	 *
	 * All instance methods that reach out to Stripe or WooCommerce infrastructure are
	 * stubbed; everything else (including `apply_filters`) runs for real so that
	 * filter-based behaviour can be asserted.
	 *
	 * @param string[] $additional_methods Further methods to stub, for the caller to configure.
	 * @return WC_Stripe_UPE_Payment_Gateway
	 */
	private function create_gateway_mock_for_javascript_params( array $additional_methods = [] ): WC_Stripe_UPE_Payment_Gateway {
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods(
				array_merge(
					[
						'get_return_url',
						'get_stripe_return_url',
						'is_changing_payment_method_for_subscription',
						'is_subscription_item_in_cart',
					],
					$additional_methods
				)
			)
			->getMock();

		$gateway->method( 'get_return_url' )->willReturn( '' );
		$gateway->method( 'get_stripe_return_url' )->willReturn( '' );
		$gateway->method( 'is_changing_payment_method_for_subscription' )->willReturn( false );
		$gateway->method( 'is_subscription_item_in_cart' )->willReturn( false );

		$this->set_stripe_account_data( [ 'country' => 'US' ] );

		return $gateway;
	}

	/**
	 * A card change must prefill the selected subscription's address without exposing another customer's details.
	 *
	 * @since x.x.x
	 * @dataProvider provide_subscription_billing_prefill
	 * @param string $scenario Subscription ownership or lookup result.
	 */
	public function test_javascript_params_prefills_subscription_billing( string $scenario ): void {
		$original_get          = $_GET;
		$original_user_id      = get_current_user_id();
		$original_customer     = WC()->customer;
		$original_subscription = WC_Subscriptions::$wcs_get_subscription;
		$owner_id              = self::factory()->user->create( [ 'role' => 'customer' ] );
		$current_user_id       = 'guest' === $scenario ? 0 : $owner_id;
		if ( 'other' === $scenario ) {
			$current_user_id = self::factory()->user->create( [ 'role' => 'customer' ] );
		}
		wp_set_current_user( $current_user_id );
		WC()->customer = new WC_Customer( $current_user_id );
		WC()->customer->set_billing_email( 'profile@example.com' );
		WC()->customer->set_billing_address_1( 'Profile street' );

		$subscription = new WC_Subscription( WC_Helper_Order::create_order( $owner_id )->get_id() );
		$subscription->set_billing_email( 'subscription@example.com' );
		$subscription->set_billing_address_1( 'Subscription street' );
		$subscription->save();
		$_GET['change_payment_method'] = $subscription->get_id();
		WC_Subscriptions::set_wcs_get_subscription(
			static function ( $id ) use ( $subscription, $scenario ) {
				return 'missing' !== $scenario && $subscription->get_id() === $id ? $subscription : false;
			}
		);
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->onlyMethods( [ 'is_changing_payment_method_for_subscription', 'is_subscription_item_in_cart' ] )
			->getMock();
		$gateway->method( 'is_changing_payment_method_for_subscription' )->willReturn( true );
		$gateway->method( 'is_subscription_item_in_cart' )->willReturn( false );
		$this->set_stripe_account_data( [ 'country' => 'US' ] );
		try {
			$params = $gateway->javascript_params();
			$this->assertSame( 'owner' === $scenario ? 'subscription@example.com' : 'profile@example.com', $params['customerBillingData']['email'] );
			$this->assertSame( 'owner' === $scenario ? 'Subscription street' : 'Profile street', $params['customerBillingData']['address']['line1'] );
		} finally {
			$_GET                                   = $original_get;
			WC()->customer                          = $original_customer;
			WC_Subscriptions::$wcs_get_subscription = $original_subscription;
			wp_set_current_user( $original_user_id );
		}
	}

	/**
	 * @since x.x.x
	 * @return array
	 */
	public function provide_subscription_billing_prefill(): array {
		return [
			'owner with a different profile address' => [ 'owner' ],
			'another customer'                       => [ 'other' ],
			'logged out'                             => [ 'guest' ],
			'subscription not found'                 => [ 'missing' ],
		];
	}

	/**
	 * @dataProvider provide_javascript_params_cart_totals
	 */
	public function test_javascript_params_for_cart_total( string $total, ?int $expected_amount ): void {
		$gateway        = $this->create_gateway_mock_for_javascript_params();
		$original_total = WC()->cart->get_total( '' );
		WC()->cart->set_total( $total );

		try {
			$params = $gateway->javascript_params();

			if ( null === $expected_amount ) {
				$this->assertSame( [], $params );
				return;
			}

			$this->assertSame( $expected_amount, $params['cartTotal'] );
			$this->assertSame( 0 < $expected_amount, $params['isPaymentNeeded'] );
		} finally {
			WC()->cart->set_total( $original_total );
		}
	}

	public function provide_javascript_params_cart_totals(): array {
		return [
			'normal total'       => [ '10.23', 1023 ],
			'zero total'         => [ '0', 0 ],
			'above Stripe limit' => [ '10000000000.00', null ],
			'integer wraparound' => [ '184467440737095520.00', null ],
		];
	}

	/**
	 * @dataProvider provide_javascript_params_order_totals
	 */
	public function test_javascript_params_for_order_total( string $total, string $currency, ?int $expected_amount, string $cart_total = '0' ): void {
		global $wp, $wp_query;

		$gateway = $this->create_gateway_mock_for_javascript_params();
		$order   = WC_Helper_Order::create_order( 0 );
		$order->set_currency( $currency );
		$order->set_total( $total );
		$order->save();

		$original_get                = $_GET;
		$original_wp_query_vars      = $wp->query_vars;
		$original_query_vars         = $wp_query->query_vars;
		$original_current_user_id    = get_current_user_id();
		$original_total              = WC()->cart->get_total( '' );
		$wp->query_vars['order-pay'] = $order->get_id();
		$wp_query->set( 'order-pay', $order->get_id() );
		$_GET['pay_for_order'] = 'true';
		$_GET['key']           = $order->get_order_key();
		wp_set_current_user( 0 );
		WC()->cart->set_total( $cart_total );

		try {
			$params = $gateway->javascript_params();

			if ( null === $expected_amount ) {
				$this->assertSame( [], $params );
				return;
			}

			$this->assertSame( $expected_amount, $params['cartTotal'] );
			$this->assertSame( 0 < $expected_amount, $params['isPaymentNeeded'] );
			$this->assertSame( $currency, $params['currency'] );
			if ( 0 === $expected_amount ) {
				// Orders that do not need payment are not valid pay-for-order endpoints.
				$this->assertArrayNotHasKey( 'orderId', $params );
			} else {
				$this->assertSame( $order->get_id(), $params['orderId'] );
			}
		} finally {
			$_GET                 = $original_get;
			$wp->query_vars       = $original_wp_query_vars;
			$wp_query->query_vars = $original_query_vars;
			wp_set_current_user( $original_current_user_id );
			WC()->cart->set_total( $original_total );
		}
	}

	public function provide_javascript_params_order_totals(): array {
		return [
			'normal total'                            => [ '10.23', 'USD', 1023 ],
			'zero total'                              => [ '0', 'USD', 0 ],
			'above Stripe limit'                      => [ '10000000000.00', 'USD', null ],
			'integer wraparound'                      => [ '184467440737095520.00', 'USD', null ],
			// is_payment_needed() converts using the store currency, even when the order currency differs.
			'payment needed conversion exceeds limit' => [ '10000000000', 'JPY', null ],
			// Paying an order must not depend on whatever is left in the session cart.
			'oversized session cart is ignored'       => [ '10.23', 'USD', 1023, '184467440737095520.00' ],
		];
	}

	/**
	 * Tests that order authorization data is localized only for a validated pay-for-order endpoint.
	 */
	public function test_javascript_params_localizes_order_key_only_for_valid_pay_for_order_endpoint(): void {
		global $wp, $wp_query;

		$gateway                     = $this->create_gateway_mock_for_javascript_params();
		$order                       = WC_Helper_Order::create_order( 0 );
		$original_get                = $_GET;
		$original_wp_query_vars      = $wp->query_vars;
		$original_query_vars         = $wp_query->query_vars;
		$original_current_user_id    = get_current_user_id();
		$wp->query_vars['order-pay'] = $order->get_id();
		$wp_query->set( 'order-pay', $order->get_id() );
		$_GET['pay_for_order'] = 'true';
		$_GET['key']           = $order->get_order_key();
		wp_set_current_user( 0 );

		try {
			$params = $gateway->javascript_params();

			$this->assertSame( $order->get_id(), $params['orderId'] );
			$this->assertSame( $order->get_order_key(), $params['orderKey'] );

			$_GET['key'] = 'wc_order_wrong_key';
			$params      = $gateway->javascript_params();

			$this->assertArrayNotHasKey( 'orderId', $params );
			$this->assertArrayNotHasKey( 'orderKey', $params );
		} finally {
			$_GET                 = $original_get;
			$wp->query_vars       = $original_wp_query_vars;
			$wp_query->query_vars = $original_query_vars;
			wp_set_current_user( $original_current_user_id );
		}
	}

	/**
	 * Tests that order-derived data is withheld from the pay-for-order page while WooCommerce
	 * still requires a guest to verify the order's billing email.
	 *
	 * @dataProvider provide_javascript_params_pay_for_order_email_verification
	 *
	 * @param bool        $is_registered_customer Whether the order belongs to the (logged-in) current user.
	 * @param bool        $within_grace_period    Whether the order is younger than WooCommerce's grace period.
	 * @param string|null $posted_email           Email posted to the verify-email form, or null for none.
	 * @param bool        $valid_nonce            Whether the posted verify-email nonce is valid.
	 * @param bool        $expect_order_data      Whether order-derived data should be localized.
	 * @param bool        $helper_available       Whether WooCommerce's email verification helper is callable.
	 */
	public function test_javascript_params_withholds_order_data_until_guest_email_is_verified(
		bool $is_registered_customer,
		bool $within_grace_period,
		?string $posted_email,
		bool $valid_nonce,
		bool $expect_order_data,
		bool $helper_available = true
	): void {
		global $wp, $wp_query;

		$original_get             = $_GET;
		$original_post            = $_POST;
		$original_wp_query_vars   = $wp->query_vars;
		$original_query_vars      = $wp_query->query_vars;
		$original_current_user_id = get_current_user_id();
		$original_customer        = WC()->customer;

		$user_id = $is_registered_customer ? self::factory()->user->create( [ 'role' => 'customer' ] ) : 0;
		wp_set_current_user( $user_id );

		$gateway = $this->create_gateway_mock_for_javascript_params( [ 'is_order_email_verification_helper_available' ] );
		$gateway->method( 'is_order_email_verification_helper_available' )->willReturn( $helper_available );
		$order = WC_Helper_Order::create_order( $user_id );
		if ( ! $within_grace_period ) {
			$order->set_date_created( time() - HOUR_IN_SECONDS );
			$order->save();
		}

		$wp->query_vars['order-pay'] = $order->get_id();
		$wp_query->set( 'order-pay', $order->get_id() );
		$_GET['pay_for_order'] = 'true';
		$_GET['key']           = $order->get_order_key();

		if ( null !== $posted_email ) {
			$_POST['email']            = $posted_email;
			$_POST['check_submission'] = $valid_nonce ? wp_create_nonce( 'wc_verify_email' ) : 'invalid';
		}

		// Without a session customer, any billing data in the params can only come from the order.
		WC()->customer = null;

		try {
			$params = $gateway->javascript_params();

			// Needed by the client after the form submits, and not order-derived.
			$this->assertTrue( $params['isOrderPay'] );
			$this->assertSame( $order->get_id(), $params['orderId'] );

			if ( $expect_order_data ) {
				$this->assertSame( $order->get_billing_email(), $params['customerBillingData']['email'] );
				$this->assertSame( $order->get_billing_country(), $params['customerData']['billing_country'] );
				$this->assertSame( $order->get_order_key(), $params['orderKey'] );
				$this->assertArrayHasKey( 'orderReturnURL', $params );
			} else {
				$this->assertArrayNotHasKey( 'customerBillingData', $params );
				$this->assertArrayNotHasKey( 'customerData', $params );
				$this->assertArrayNotHasKey( 'orderKey', $params );
				$this->assertArrayNotHasKey( 'orderReturnURL', $params );
			}
		} finally {
			$_GET                 = $original_get;
			$_POST                = $original_post;
			$wp->query_vars       = $original_wp_query_vars;
			$wp_query->query_vars = $original_query_vars;
			WC()->customer        = $original_customer;
			wp_set_current_user( $original_current_user_id );
		}
	}

	/**
	 * Data provider for {@see test_javascript_params_withholds_order_data_until_guest_email_is_verified()}.
	 *
	 * @return array<string, array{0: bool, 1: bool, 2: string|null, 3: bool, 4: bool, 5?: bool}>
	 */
	public function provide_javascript_params_pay_for_order_email_verification(): array {
		return [
			'guest, within grace period'                => [ false, true, null, false, true ],
			'guest, past grace period, no email'        => [ false, false, null, false, false ],
			'guest, past grace period, wrong email'     => [ false, false, 'someone-else@example.org', true, false ],
			'guest, past grace period, invalid nonce'   => [ false, false, 'admin@example.org', false, false ],
			'guest, past grace period, verified email'  => [ false, false, 'admin@example.org', true, true ],
			'registered customer viewing own order'     => [ true, false, null, false, true ],
			// Without WooCommerce's helper, guests are withheld even when they would pass,
			// but the order's own customer must still get the data the payment form needs.
			'helper missing, guest within grace period' => [ false, true, null, false, false, false ],
			'helper missing, guest with verified email' => [ false, false, 'admin@example.org', true, false, false ],
			'helper missing, registered customer'       => [ true, false, null, false, true, false ],
		];
	}

	/**
	 * Tests that `javascript_params()` handles the `wc_stripe_upe_permitted_font_domains` filter correctly.
	 *
	 * @dataProvider provide_test_javascript_params_permitted_font_domains
	 *
	 * @param mixed|null $filter_return     Value returned by the filter, or null to skip adding the filter entirely.
	 * @param bool       $expected_in_params Whether `permittedFontDomains` should be present in the params.
	 * @param mixed      $expected_value    Expected value of `permittedFontDomains` when present.
	 */
	public function test_javascript_params_permitted_font_domains( $filter_return, bool $expected_in_params, $expected_value ): void {
		$gateway = $this->create_gateway_mock_for_javascript_params();

		$filter_callback = null;
		if ( null !== $filter_return ) {
			$filter_callback = function () use ( $filter_return ) {
				return $filter_return;
			};
			add_filter( 'wc_stripe_upe_permitted_font_domains', $filter_callback );
		}

		$params = $gateway->javascript_params();

		if ( null !== $filter_callback ) {
			remove_filter( 'wc_stripe_upe_permitted_font_domains', $filter_callback );
		}

		if ( $expected_in_params ) {
			$this->assertArrayHasKey( 'permittedFontDomains', $params );
			$this->assertSame( $expected_value, $params['permittedFontDomains'] );
		} else {
			$this->assertArrayNotHasKey( 'permittedFontDomains', $params );
		}
	}

	/**
	 * Data provider for `test_javascript_params_permitted_font_domains`.
	 *
	 * @return array[]
	 */
	public function provide_test_javascript_params_permitted_font_domains(): array {
		return [
			'no filter hooked — key is omitted'                                        => [
				'filter_return'      => null,
				'expected_in_params' => false,
				'expected_value'     => null,
			],
			'filter returns empty array — key is omitted'                              => [
				'filter_return'      => [],
				'expected_in_params' => false,
				'expected_value'     => null,
			],
			'filter returns non-empty array — key is set'                              => [
				'filter_return'      => [ 'custom-fonts.example.com', 'fonts.mysite.com' ],
				'expected_in_params' => true,
				'expected_value'     => [ 'custom-fonts.example.com', 'fonts.mysite.com' ],
			],
			'filter returns non-array string — key is omitted'                         => [
				'filter_return'      => 'custom-fonts.example.com',
				'expected_in_params' => false,
				'expected_value'     => null,
			],
			'filter returns domain without dot (e.g. localhost) — key is omitted'      => [
				'filter_return'      => [ 'localhost' ],
				'expected_in_params' => false,
				'expected_value'     => null,
			],
			'filter returns domain starting with dot — key is omitted'                 => [
				'filter_return'      => [ '.example.com' ],
				'expected_in_params' => false,
				'expected_value'     => null,
			],
			'filter returns domain with single-char TLD — key is omitted'              => [
				'filter_return'      => [ 'example.c' ],
				'expected_in_params' => false,
				'expected_value'     => null,
			],
			'filter returns domain with trailing dot — key is omitted'                 => [
				'filter_return'      => [ 'example.' ],
				'expected_in_params' => false,
				'expected_value'     => null,
			],
			'filter returns array with non-string elements — non-strings are excluded' => [
				'filter_return'      => [ 'fonts.example.com', 42, null, true, 'type.mysite.org' ],
				'expected_in_params' => true,
				'expected_value'     => [ 'fonts.example.com', 'type.mysite.org' ],
			],
			'filter returns mixed valid and invalid domains — only valid are included' => [
				'filter_return'      => [ 'fonts.example.com', 'localhost', '.bad.com', 'good.fonts.io', 'also.bad.' ],
				'expected_in_params' => true,
				'expected_value'     => [ 'fonts.example.com', 'good.fonts.io' ],
			],
			'filter returns uppercase domain — stored as lowercase'                    => [
				'filter_return'      => [ 'Fonts.Example.COM' ],
				'expected_in_params' => true,
				'expected_value'     => [ 'fonts.example.com' ],
			],
			'filter returns domain with surrounding whitespace — stored trimmed'       => [
				'filter_return'      => [ '  fonts.example.com  ' ],
				'expected_in_params' => true,
				'expected_value'     => [ 'fonts.example.com' ],
			],
			'filter returns duplicate valid domains — deduplicated'                    => [
				'filter_return'      => [ 'fonts.example.com', 'fonts.example.com', 'FONTS.EXAMPLE.COM' ],
				'expected_in_params' => true,
				'expected_value'     => [ 'fonts.example.com' ],
			],
		];
	}

	/**
	 * Test for `expand_copy_button_markup`.
	 *
	 * @dataProvider provider_expand_copy_button_markup
	 *
	 * @param string $input    Input string with <number> tags.
	 * @param string $expected Expected output with copy button markup.
	 *
	 * @return void
	 */
	public function test_expand_copy_button_markup( $input, $expected ) {
		$actual = WC_Stripe_UPE_Payment_Gateway::expand_copy_button_markup( $input );
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * Data provider for `test_expand_copy_button_markup`.
	 *
	 * @return array[]
	 */
	public function provider_expand_copy_button_markup() {
		$copy_label = 'Copy to clipboard';
		return [
			'string with multiple number tags' => [
				'input'    => 'Use <number>4242 4242 4242 4242</number> and <number>AT611904300234573201</number>.',
				'expected' => 'Use <button type="button" class="wc-stripe-copy-test-number" aria-label="' . $copy_label . '" title="' . $copy_label . '"><i></i><span>4242 4242 4242 4242</span></button> and <button type="button" class="wc-stripe-copy-test-number" aria-label="' . $copy_label . '" title="' . $copy_label . '"><i></i><span>AT611904300234573201</span></button>.',
			],
			'string with number tag'           => [
				'input'    => '<strong>Test mode:</strong> use card <number>4242 4242 4242 4242</number> with any expiry.',
				'expected' => '<strong>Test mode:</strong> use card <button type="button" class="wc-stripe-copy-test-number" aria-label="' . $copy_label . '" title="' . $copy_label . '"><i></i><span>4242 4242 4242 4242</span></button> with any expiry.',
			],
			'string without number tag'        => [
				'input'    => '<strong>Test mode:</strong> use any 6-digit number.',
				'expected' => '<strong>Test mode:</strong> use any 6-digit number.',
			],
			'empty string'                     => [
				'input'    => '',
				'expected' => '',
			],
		];
	}

	/**
	 * Test that add_converted_currency_information returns unchanged total when no checkout session is associated with the order.
	 *
	 * @return void
	 */
	public function test_add_converted_currency_information_returns_unchanged_total_when_no_checkout_session(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$formatted_total = '$10.00';
		$result          = $this->mock_gateway->add_converted_currency_information( $formatted_total, $order );

		$this->assertEquals( $formatted_total, $result );
	}

	/**
	 * Test that add_converted_currency_information returns unchanged total when checkout session has no presentment details.
	 *
	 * @return void
	 */
	public function test_add_converted_currency_information_returns_unchanged_total_when_no_presentment_details(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_total( 20.00 );
		$order->save();

		$checkout_session_id = 'cs_test_no_presentment_1';
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );

		$checkout_session = $this->array_to_object(
			[
				'id'           => $checkout_session_id,
				'amount_total' => 2000,
			]
		);
		WC_Stripe_Database_Cache::set( 'checkout_session_' . $checkout_session_id, $checkout_session );

		$formatted_total = '$10.00';
		$result          = $this->mock_gateway->add_converted_currency_information( $formatted_total, $order );

		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$this->assertEquals( $formatted_total, $result );
	}

	/**
	 * Data provider for finished checkout session statuses, which can never gain presentment details.
	 *
	 * @return array<string, array{string}>
	 */
	public function provide_finished_checkout_session_statuses(): array {
		return [
			'complete' => [ 'complete' ],
			'expired'  => [ 'expired' ],
		];
	}

	/**
	 * A finished checkout session without presentment details is fetched from Stripe once per order,
	 * not again each time the cached session expires.
	 *
	 * @dataProvider provide_finished_checkout_session_statuses
	 *
	 * @param string $status The checkout session status.
	 * @return void
	 */
	public function test_add_converted_currency_information_fetches_finished_session_without_presentment_details_once( string $status ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$checkout_session_id = 'cs_test_no_presentment_' . $status;
		$order_helper        = WC_Stripe_Order_Helper::get_instance();
		$order_helper->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save();
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$this->mock_gateway
			->expects( $this->once() )
			->method( 'stripe_request' )
			->with( 'checkout/sessions/' . $checkout_session_id, [], null, 'GET' )
			->willReturn(
				$this->array_to_object(
					[
						'id'       => $checkout_session_id,
						'status'   => $status,
						'currency' => 'usd',
					]
				)
			);

		$formatted_total = '$20.00';
		$this->assertSame( $formatted_total, $this->mock_gateway->add_converted_currency_information( $formatted_total, $order ) );

		// Simulate the cached session expiring before the order is rendered again.
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );
		$reloaded_order = wc_get_order( $order->get_id() );

		$this->assertSame( $formatted_total, $this->mock_gateway->add_converted_currency_information( $formatted_total, $reloaded_order ) );
		$this->assertTrue( $order_helper->is_stripe_presentment_details_checked( $reloaded_order ) );
		$this->assertEmpty( $order_helper->get_stripe_presentment_currency( $reloaded_order ) );
		$this->assertEmpty( $order_helper->get_stripe_presentment_amount( $reloaded_order ) );
	}

	/**
	 * A finished checkout session read from the cache is checked without a Stripe request, and the order is
	 * flagged so the lookup is skipped after the cached copy expires.
	 *
	 * @dataProvider provide_finished_checkout_session_statuses
	 *
	 * @param string $status The checkout session status.
	 * @return void
	 */
	public function test_add_converted_currency_information_flags_cached_finished_session_without_stripe_request( string $status ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$checkout_session_id = 'cs_test_cached_no_presentment_' . $status;
		$order_helper        = WC_Stripe_Order_Helper::get_instance();
		$order_helper->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save();
		WC_Stripe_Database_Cache::set(
			'checkout_session_' . $checkout_session_id,
			$this->array_to_object(
				[
					'id'       => $checkout_session_id,
					'status'   => $status,
					'currency' => 'usd',
				]
			)
		);

		$this->mock_gateway
			->expects( $this->never() )
			->method( 'stripe_request' );

		try {
			$formatted_total = '$20.00';
			$this->assertSame( $formatted_total, $this->mock_gateway->add_converted_currency_information( $formatted_total, $order ) );

			WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );
			$reloaded_order = wc_get_order( $order->get_id() );

			$this->assertTrue( $order_helper->is_stripe_presentment_details_checked( $reloaded_order ) );
			$this->assertSame( $formatted_total, $this->mock_gateway->add_converted_currency_information( $formatted_total, $reloaded_order ) );
		} finally {
			WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );
		}
	}

	/**
	 * A replacement checkout session is still looked up after the previous session was found to have no
	 * presentment details, e.g. when a failed payment is retried with Adaptive Pricing in another currency.
	 *
	 * @return void
	 */
	public function test_add_converted_currency_information_looks_up_replacement_session_after_checked_session(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$first_session_id       = 'cs_test_no_presentment_first';
		$replacement_session_id = 'cs_test_presentment_replacement';
		$order_helper           = WC_Stripe_Order_Helper::get_instance();
		$order_helper->update_stripe_checkout_session_id( $order, $first_session_id );
		$order->save();
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $first_session_id );
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $replacement_session_id );

		$this->mock_gateway
			->expects( $this->exactly( 2 ) )
			->method( 'stripe_request' )
			->willReturnOnConsecutiveCalls(
				$this->array_to_object(
					[
						'id'       => $first_session_id,
						'status'   => 'complete',
						'currency' => 'usd',
					]
				),
				$this->array_to_object(
					[
						'id'                  => $replacement_session_id,
						'status'              => 'complete',
						'presentment_details' => [
							'presentment_amount'   => 1500,
							'presentment_currency' => 'eur',
						],
					]
				)
			);

		$formatted_total = '$10.00';
		$this->assertSame( $formatted_total, $this->mock_gateway->add_converted_currency_information( $formatted_total, $order ) );
		$this->assertTrue( $order_helper->is_stripe_presentment_details_checked( $order ) );

		$order_helper->update_stripe_checkout_session_id( $order, $replacement_session_id );
		$order->save();

		$expected_amount = WC_Stripe_Helper::get_woocommerce_amount_from_stripe_amount( 1500, 'eur' );
		$this->assertSame(
			'$10.00 (&euro; ' . $expected_amount . ' EUR)',
			$this->mock_gateway->add_converted_currency_information( $formatted_total, wc_get_order( $order->get_id() ) )
		);

		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $first_session_id );
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $replacement_session_id );
	}

	/**
	 * Data provider for checkout session lookups that must not stop later presentment lookups.
	 *
	 * @return array<string, array{array<string, mixed>|null}>
	 */
	public function provide_presentment_lookups_that_are_retried(): array {
		return [
			'open session'           => [
				[
					'id'     => 'cs_test_presentment_retry',
					'status' => 'open',
				],
			],
			'session status unknown' => [
				[
					'id' => 'cs_test_presentment_retry',
				],
			],
			'Stripe error response'  => [
				[
					'error' => [
						'message' => 'No such checkout.session',
					],
				],
			],
			'request exception'      => [ null ],
		];
	}

	/**
	 * Only a completed or expired session marks the order, so open sessions and failed lookups are retried.
	 *
	 * @dataProvider provide_presentment_lookups_that_are_retried
	 *
	 * @param array<string, mixed>|null $response The Stripe response, or null when the request throws.
	 * @return void
	 */
	public function test_add_converted_currency_information_retries_presentment_lookup_when_session_is_not_finished( ?array $response ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$checkout_session_id = 'cs_test_presentment_retry';
		$order_helper        = WC_Stripe_Order_Helper::get_instance();
		$order_helper->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order->save();
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$expectation = $this->mock_gateway
			->expects( $this->exactly( 2 ) )
			->method( 'stripe_request' );
		if ( null === $response ) {
			$expectation->willThrowException( new WC_Stripe_Exception( 'Connection error' ) );
		} else {
			$expectation->willReturn( $this->array_to_object( $response ) );
		}

		$formatted_total = '$20.00';
		$this->assertSame( $formatted_total, $this->mock_gateway->add_converted_currency_information( $formatted_total, $order ) );

		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );
		$reloaded_order = wc_get_order( $order->get_id() );

		$this->assertSame( $formatted_total, $this->mock_gateway->add_converted_currency_information( $formatted_total, $reloaded_order ) );
		$this->assertFalse( $order_helper->is_stripe_presentment_details_checked( $reloaded_order ) );

		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );
	}

	/**
	 * Data provider for page-context filters used by add_converted_currency_information.
	 *
	 * @return array<string, array{string}>
	 */
	public function provide_add_converted_currency_information_page_contexts(): array {
		return [
			'order received page' => [ 'woocommerce_is_order_received_page' ],
			'account page'        => [ 'woocommerce_is_account_page' ],
		];
	}

	/**
	 * Test that add_converted_currency_information appends the converted currency info when presentment details are present.
	 *
	 * @dataProvider provide_add_converted_currency_information_page_contexts
	 *
	 * @param string $page_context_filter The page-context filter to simulate.
	 * @return void
	 */
	public function test_add_converted_currency_information_appends_converted_currency_info( string $page_context_filter ): void {
		add_filter( $page_context_filter, '__return_true' );

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_total( 20.00 );
		$order->save();

		$checkout_session_id = 'cs_test_with_presentment_1';
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );

		$checkout_session = $this->array_to_object(
			[
				'id'                  => $checkout_session_id,
				'amount_total'        => 2000,
				'presentment_details' => [
					'presentment_amount'   => 1500,
					'presentment_currency' => 'eur',
				],
			]
		);
		WC_Stripe_Database_Cache::set( 'checkout_session_' . $checkout_session_id, $checkout_session );

		try {
			$formatted_total = '$10.00';
			$result          = $this->mock_gateway->add_converted_currency_information( $formatted_total, $order );
			$expected_amount = WC_Stripe_Helper::get_woocommerce_amount_from_stripe_amount( 1500, 'eur' );

			$this->assertEquals( '$10.00 (&euro; ' . $expected_amount . ' EUR)', $result );
		} finally {
			WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );
			remove_filter( $page_context_filter, '__return_true' );
		}
	}

	/**
	 * Test that add_currency_conversion_notice outputs nothing when no checkout session is associated with the order.
	 *
	 * @return void
	 */
	public function test_add_currency_conversion_notice_outputs_nothing_when_no_checkout_session(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		ob_start();
		$this->mock_gateway->add_currency_conversion_notice( $order );
		$output = ob_get_clean();

		$this->assertEmpty( $output );
	}

	/**
	 * Test that add_currency_conversion_notice outputs nothing when checkout session has no presentment details.
	 *
	 * @return void
	 */
	public function test_add_currency_conversion_notice_outputs_nothing_when_no_presentment_details(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_total( 20.00 );
		$order->save();

		$checkout_session_id = 'cs_test_no_presentment_3';
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );

		$checkout_session = $this->array_to_object(
			[
				'id'           => $checkout_session_id,
				'amount_total' => 2000,
			]
		);
		WC_Stripe_Database_Cache::set( 'checkout_session_' . $checkout_session_id, $checkout_session );

		ob_start();
		$this->mock_gateway->add_currency_conversion_notice( $order );
		$output = ob_get_clean();

		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$this->assertEmpty( $output );
	}

	/**
	 * Test that add_currency_conversion_notice outputs a notice with the correct converted amount and exchange rate.
	 *
	 * @return void
	 */
	public function test_add_currency_conversion_notice_outputs_notice_with_converted_amount_and_rate(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		// Set total to $20.00 USD (2000 cents) to match the mocked checkout session amount_total.
		$order->set_total( 20 );
		$order->save();

		$checkout_session_id = 'cs_test_with_presentment_3';
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );

		$checkout_session = $this->array_to_object(
			[
				'id'                  => $checkout_session_id,
				'amount_total'        => 2000,
				'presentment_details' => [
					'presentment_amount'   => 1500,
					'presentment_currency' => 'eur',
				],
			]
		);
		WC_Stripe_Database_Cache::set( 'checkout_session_' . $checkout_session_id, $checkout_session );

		ob_start();
		$this->mock_gateway->add_currency_conversion_notice( $order );
		$output = ob_get_clean();

		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		// 1500 EUR cents = 15.00 EUR; 15.00 / 20.00 (order total) = 0.750 exchange rate (always 3 decimal places).
		$expected_amount = '15.00';
		$expected_rate   = '0.750';

		$this->assertStringContainsString( '<p class="woocommerce-info" style="margin-top: 1em;">', $output );
		$this->assertStringContainsString( $expected_amount . ' EUR', $output );
		$this->assertStringContainsString( $expected_rate . ' EUR', $output );
		$this->assertStringContainsString( '</p>', $output );
	}

	/**
	 * Test that display_paid_by_customer_amount outputs nothing when no checkout session is associated with the order.
	 *
	 * @return void
	 */
	public function test_display_paid_by_customer_amount_outputs_nothing_when_no_checkout_session(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		ob_start();
		$this->mock_gateway->display_paid_by_customer_amount( $order->get_id() );
		$output = ob_get_clean();

		$this->assertEmpty( $output );
	}

	/**
	 * Test that display_paid_by_customer_amount outputs nothing when the checkout session has no presentment details.
	 *
	 * @return void
	 */
	public function test_display_paid_by_customer_amount_outputs_nothing_when_no_presentment_details(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$checkout_session_id = 'cs_test_paid_by_customer_no_presentment';
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		// The render method reloads the order by ID, so the session meta must be persisted.
		$order->save();

		$checkout_session = $this->array_to_object(
			[
				'id'           => $checkout_session_id,
				'amount_total' => 2000,
			]
		);
		WC_Stripe_Database_Cache::set( 'checkout_session_' . $checkout_session_id, $checkout_session );

		try {
			ob_start();
			$this->mock_gateway->display_paid_by_customer_amount( $order->get_id() );
			$output = ob_get_clean();

			$this->assertEmpty( $output );
		} finally {
			WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );
		}
	}

	/**
	 * Data provider for display_paid_by_customer_amount currency-code disambiguation.
	 *
	 * The store currency is USD ("$"). The code is only spelled out when the presentment
	 * currency shares that symbol (AUD is also "$"); BDT ("৳") stands on its own.
	 *
	 * @return array<string, array{string, string, bool}>
	 */
	public function provide_display_paid_by_customer_currency_code(): array {
		return [
			'shared symbol shows code'   => [ 'aud', 'AUD', true ],
			'distinct symbol hides code' => [ 'bdt', 'BDT', false ],
		];
	}

	/**
	 * Test that display_paid_by_customer_amount appends the currency code only when its symbol
	 * collides with the store currency's symbol.
	 *
	 * @dataProvider provide_display_paid_by_customer_currency_code
	 *
	 * @param string $presentment_currency The presentment currency code (lowercase).
	 * @param string $expected_code        The uppercase code that may be shown.
	 * @param bool   $expects_code         Whether the "(CODE)" suffix should be rendered.
	 * @return void
	 */
	public function test_display_paid_by_customer_amount_appends_code_only_on_symbol_collision( string $presentment_currency, string $expected_code, bool $expects_code ): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_currency( 'USD' );
		$order->set_total( 20.00 );
		$order->save();

		$checkout_session_id = 'cs_test_paid_by_customer_' . $presentment_currency;
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );
		// The render method reloads the order by ID, so the session meta must be persisted.
		$order->save();

		$checkout_session = $this->array_to_object(
			[
				'id'                  => $checkout_session_id,
				'amount_total'        => 2000,
				'presentment_details' => [
					'presentment_amount'   => 1500,
					'presentment_currency' => $presentment_currency,
				],
			]
		);
		WC_Stripe_Database_Cache::set( 'checkout_session_' . $checkout_session_id, $checkout_session );

		try {
			ob_start();
			$this->mock_gateway->display_paid_by_customer_amount( $order->get_id() );
			$output = ob_get_clean();

			$this->assertStringContainsString( 'stripe-paid-by-customer', $output );
			$this->assertStringContainsString( 'Paid by customer:', $output );
			$this->assertStringContainsString( '15.00', $output );

			if ( $expects_code ) {
				$this->assertStringContainsString( '(' . $expected_code . ')', $output );
			} else {
				$this->assertStringNotContainsString( $expected_code, $output );
			}
		} finally {
			WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );
		}
	}

	/**
	 * Test that add_converted_currency_information reads presentment data from order meta without making an API call.
	 *
	 * @return void
	 */
	public function test_add_converted_currency_information_reads_from_order_meta_without_api_call(): void {
		add_filter( 'woocommerce_is_order_received_page', '__return_true' );

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$checkout_session_id = 'cs_test_meta_presentment_1';
		$order_helper        = WC_Stripe_Order_Helper::get_instance();
		$order_helper->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order_helper->update_stripe_presentment_amount( $order, 1500 );
		$order_helper->update_stripe_presentment_currency( $order, 'eur' );

		// No checkout session is cached — if the code tries to fetch it, the test will fail.
		$formatted_total = '$10.00';
		$result          = $this->mock_gateway->add_converted_currency_information( $formatted_total, $order );

		$expected_amount = WC_Stripe_Helper::get_woocommerce_amount_from_stripe_amount( 1500, 'eur' );

		$this->assertEquals( '$10.00 (&euro; ' . $expected_amount . ' EUR)', $result );
	}

	/**
	 * Test that add_currency_conversion_notice reads presentment data from order meta without making an API call.
	 *
	 * @return void
	 */
	public function test_add_currency_conversion_notice_reads_from_order_meta_without_api_call(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$checkout_session_id = 'cs_test_meta_presentment_2';
		$order_helper        = WC_Stripe_Order_Helper::get_instance();
		$order_helper->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order_helper->update_stripe_presentment_amount( $order, 1500 );
		$order_helper->update_stripe_presentment_currency( $order, 'eur' );

		// No checkout session is cached — if the code tries to fetch it, the test will fail.
		ob_start();
		$this->mock_gateway->add_currency_conversion_notice( $order );
		$output = ob_get_clean();

		$expected_amount = WC_Stripe_Helper::get_woocommerce_amount_from_stripe_amount( 1500, 'eur' );

		// Rate is always formatted to exactly 3 decimal places; uses major-unit amounts.
		$expected_rate = wc_format_decimal( (float) $expected_amount / $order->get_total(), 3 );

		$this->assertStringContainsString( '<p class="woocommerce-info" style="margin-top: 1em;">', $output );
		$this->assertStringContainsString( $expected_amount . ' EUR', $output );
		$this->assertStringContainsString( $expected_rate . ' EUR', $output );
		$this->assertStringContainsString( '</p>', $output );
	}

	/**
	 * Tests for `should_upe_payment_method_show_save_option`.
	 *
	 * Verifies that the private method correctly hides the save option
	 * for card and link when Link is enabled, while leaving OC unaffected.
	 *
	 * @param string $payment_method_class The payment method class name.
	 * @param array  $enabled_methods      Enabled UPE payment method IDs.
	 * @param string $saved_cards          The 'saved_cards' setting value.
	 * @param bool   $expected             Expected result.
	 * @return void
	 *
	 * @dataProvider provide_test_should_upe_payment_method_show_save_option
	 */
	public function test_should_upe_payment_method_show_save_option( $payment_method_class, $enabled_methods, $saved_cards, $expected ) {
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_upe_enabled_payment_method_ids', 'is_saved_cards_enabled', 'is_subscription_item_in_cart', 'is_pre_order_charged_upon_release_in_cart' ] )
			->getMock();

		$gateway->method( 'get_upe_enabled_payment_method_ids' )
			->willReturn( $enabled_methods );

		$gateway->method( 'is_saved_cards_enabled' )
			->willReturn( 'yes' === $saved_cards );

		$gateway->method( 'is_subscription_item_in_cart' )
			->willReturn( false );

		$gateway->method( 'is_pre_order_charged_upon_release_in_cart' )
			->willReturn( false );

		$payment_method = new $payment_method_class();

		$method = new ReflectionMethod( WC_Stripe_UPE_Payment_Gateway::class, 'should_upe_payment_method_show_save_option' );
		$method->setAccessible( true );

		$actual = $method->invoke( $gateway, $payment_method );

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Data provider for `test_should_upe_payment_method_show_save_option`.
	 *
	 * @return array
	 */
	public function provide_test_should_upe_payment_method_show_save_option() {
		$card_and_link = [ WC_Stripe_Payment_Methods::CARD, WC_Stripe_Payment_Methods::LINK ];
		$card_only     = [ WC_Stripe_Payment_Methods::CARD ];

		return [
			'card — Link enabled, saved cards on — false'   => [
				'payment_method_class' => WC_Stripe_UPE_Payment_Method_CC::class,
				'enabled_methods'      => $card_and_link,
				'saved_cards'          => 'yes',
				'expected'             => false,
			],
			'card — Link disabled, saved cards on — true'   => [
				'payment_method_class' => WC_Stripe_UPE_Payment_Method_CC::class,
				'enabled_methods'      => $card_only,
				'saved_cards'          => 'yes',
				'expected'             => true,
			],
			'card — Link disabled, saved cards off — false' => [
				'payment_method_class' => WC_Stripe_UPE_Payment_Method_CC::class,
				'enabled_methods'      => $card_only,
				'saved_cards'          => 'no',
				'expected'             => false,
			],
			'link — Link enabled, saved cards on — false'   => [
				'payment_method_class' => WC_Stripe_UPE_Payment_Method_Link::class,
				'enabled_methods'      => $card_and_link,
				'saved_cards'          => 'yes',
				'expected'             => false,
			],
			'link — Link disabled, saved cards on — true'   => [
				'payment_method_class' => WC_Stripe_UPE_Payment_Method_Link::class,
				'enabled_methods'      => $card_only,
				'saved_cards'          => 'yes',
				'expected'             => true,
			],
			'OC — Link enabled, saved cards on — true'      => [
				'payment_method_class' => WC_Stripe_UPE_Payment_Method_OC::class,
				'enabled_methods'      => $card_and_link,
				'saved_cards'          => 'yes',
				'expected'             => true,
			],
			'OC — Link disabled, saved cards on — true'     => [
				'payment_method_class' => WC_Stripe_UPE_Payment_Method_OC::class,
				'enabled_methods'      => $card_only,
				'saved_cards'          => 'yes',
				'expected'             => true,
			],
		];
	}

	/**
	 * Creates an order with presentment data cached for email notice tests.
	 *
	 * @param string $checkout_session_id The checkout session ID to use.
	 * @return WC_Order
	 */
	private function create_order_with_presentment_email_data( string $checkout_session_id ): WC_Order {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_total( 20.00 );
		$order->save();

		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );

		$checkout_session = $this->array_to_object(
			[
				'id'                  => $checkout_session_id,
				'amount_total'        => 2000,
				'presentment_details' => [
					'presentment_amount'   => 1500,
					'presentment_currency' => 'eur',
				],
			]
		);
		WC_Stripe_Database_Cache::set( 'checkout_session_' . $checkout_session_id, $checkout_session );

		return $order;
	}

	/**
	 * Test that add_email_currency_conversion_notice outputs nothing when no checkout session is associated with the order.
	 *
	 * @return void
	 */
	public function test_add_email_currency_conversion_notice_outputs_nothing_when_no_checkout_session(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		ob_start();
		$this->mock_gateway->add_email_currency_conversion_notice( $order );
		$output = ob_get_clean();

		$this->assertEmpty( $output );
	}

	/**
	 * Test that add_email_currency_conversion_notice outputs nothing when checkout session has no presentment details.
	 *
	 * @return void
	 */
	public function test_add_email_currency_conversion_notice_outputs_nothing_when_no_presentment_details(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->save();

		$checkout_session_id = 'cs_test_no_presentment_email_1';
		WC_Stripe_Order_Helper::get_instance()->update_stripe_checkout_session_id( $order, $checkout_session_id );

		$checkout_session = $this->array_to_object(
			[
				'id'           => $checkout_session_id,
				'amount_total' => 2000,
			]
		);
		WC_Stripe_Database_Cache::set( 'checkout_session_' . $checkout_session_id, $checkout_session );

		ob_start();
		$this->mock_gateway->add_email_currency_conversion_notice( $order );
		$output = ob_get_clean();

		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$this->assertEmpty( $output );
	}

	/**
	 * Test that add_email_currency_conversion_notice outputs a div with the correct converted amount and exchange rate.
	 *
	 * @return void
	 */
	public function test_add_email_currency_conversion_notice_outputs_notice_with_converted_amount_and_rate(): void {
		$checkout_session_id = 'cs_test_with_presentment_email_1';
		$order               = $this->create_order_with_presentment_email_data( $checkout_session_id );

		ob_start();
		$this->mock_gateway->add_email_currency_conversion_notice( $order );
		$output = ob_get_clean();

		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$expected_amount = WC_Stripe_Helper::get_woocommerce_amount_from_stripe_amount( 1500, 'eur' );
		// Rate uses major-unit amounts and is always formatted to 3 decimal places.
		$expected_rate = wc_format_decimal( (float) $expected_amount / 20.00, 3 );

		$this->assertStringContainsString( '<div', $output );
		$this->assertStringContainsString( 'Currency Conversion', $output );
		$this->assertStringContainsString( $expected_amount . ' EUR', $output );
		$this->assertStringContainsString( $expected_rate . ' EUR', $output );
		$this->assertStringContainsString( '</div>', $output );
	}

	/**
	 * Test that add_email_currency_conversion_notice outputs a div with the correct converted amount and exchange rate for the merchant.
	 *
	 * @return void
	 */
	public function test_add_email_currency_conversion_notice_outputs_notice_with_converted_amount_and_rate_for_merchant(): void {
		$checkout_session_id = 'cs_test_with_presentment_email_merchant';
		$order               = $this->create_order_with_presentment_email_data( $checkout_session_id );

		ob_start();
		$this->mock_gateway->add_email_currency_conversion_notice( $order, true );
		$output = ob_get_clean();

		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$expected_amount = WC_Stripe_Helper::get_woocommerce_amount_from_stripe_amount( 1500, 'eur' );
		// Rate uses major-unit amounts and is always formatted to 3 decimal places.
		$expected_rate = wc_format_decimal( (float) $expected_amount / 20.00, 3 );

		$this->assertStringContainsString( '<div', $output );
		$this->assertStringContainsString( 'Adaptive Pricing Applied', $output );
		$this->assertStringContainsString( $expected_amount . ' EUR', $output );
		$this->assertStringContainsString( $expected_rate . ' EUR', $output );
		$this->assertStringContainsString( '</div>', $output );
	}

	/**
	 * Test that the wc_stripe_adaptive_pricing_email_notice_styles filter allows customising the notice colours.
	 *
	 * @return void
	 */
	public function test_add_email_currency_conversion_notice_respects_styles_filter(): void {
		$checkout_session_id = 'cs_test_with_presentment_email_styles';
		$order               = $this->create_order_with_presentment_email_data( $checkout_session_id );

		add_filter(
			'wc_stripe_adaptive_pricing_email_notice_styles',
			function () {
				return [
					'border-color'     => '#FF0000',
					'border-radius'    => '8px',
					'background-color' => '#FFFFFF',
				];
			}
		);

		ob_start();
		$this->mock_gateway->add_email_currency_conversion_notice( $order );
		$output = ob_get_clean();

		remove_all_filters( 'wc_stripe_adaptive_pricing_email_notice_styles' );
		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$this->assertStringContainsString( '#FF0000', $output );
		$this->assertStringContainsString( '8px', $output );
		$this->assertStringContainsString( '#FFFFFF', $output );
	}

	/**
	 * Test that add_email_currency_conversion_notice outputs plain text (no HTML) for plain-text emails.
	 *
	 * @return void
	 */
	public function test_add_email_currency_conversion_notice_outputs_plain_text_for_customer(): void {
		$checkout_session_id = 'cs_test_with_presentment_email_plain_customer';
		$order               = $this->create_order_with_presentment_email_data( $checkout_session_id );

		ob_start();
		$this->mock_gateway->add_email_currency_conversion_notice( $order, false, true );
		$output = ob_get_clean();

		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$this->assertStringNotContainsString( '<div', $output );
		$this->assertStringNotContainsString( '<p', $output );
		$this->assertStringContainsString( 'Currency Conversion', $output );
	}

	/**
	 * Test that set_cookie_on_current_request() does not set the cookie outside of checkout.
	 *
	 * @see https://github.com/woocommerce/woocommerce-gateway-stripe/issues/4875
	 *
	 * @param bool|null $checkout_constant Value for `WOOCOMMERCE_CHECKOUT`, or null to leave it undefined.
	 * @param bool      $customer_created  Whether `woocommerce_created_customer` has fired on this request.
	 * @param bool      $expects_cookie    Whether the logged-in cookie is expected to be swapped.
	 *
	 * @dataProvider provide_set_cookie_on_current_request_contexts
	 */
	public function test_set_cookie_on_current_request( bool $is_checkout, bool $customer_created, bool $expects_cookie ): void {
		$is_checkout_return = $is_checkout ? '__return_true' : '__return_false';
		add_filter( 'woocommerce_is_checkout', $is_checkout_return );

		if ( $customer_created ) {
			do_action( 'woocommerce_created_customer', 1, [], false );
		}

		$gateway = new WC_Stripe_UPE_Payment_Gateway();
		$gateway->set_cookie_on_current_request( 'test_cookie_value' );

		remove_filter( 'woocommerce_is_checkout', $is_checkout_return );

		if ( $expects_cookie ) {
			$this->assertSame( 'test_cookie_value', $_COOKIE[ LOGGED_IN_COOKIE ] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		} else {
			$this->assertArrayNotHasKey( LOGGED_IN_COOKIE, $_COOKIE );
		}
	}

	/**
	 * Data provider for {@see test_set_cookie_on_current_request()}.
	 *
	 * @return array<string, array{0: bool|null, 1: bool, 2: bool}>
	 */
	public function provide_set_cookie_on_current_request_contexts() {
		return [
			'not in checkout, no customer created' => [ false, false, false ],
			'not in checkout, customer registered' => [ false, true, false ],
			'in checkout, no customer created'     => [ true, false, false ],
			'in checkout, customer just created'   => [ true, true, true ],
		];
	}

	/**
	 * Test that add_email_currency_conversion_notice outputs plain text (no HTML) for plain-text admin emails.
	 *
	 * @return void
	 */
	public function test_add_email_currency_conversion_notice_outputs_plain_text_for_admin(): void {
		$checkout_session_id = 'cs_test_with_presentment_email_plain_admin';
		$order               = $this->create_order_with_presentment_email_data( $checkout_session_id );

		ob_start();
		$this->mock_gateway->add_email_currency_conversion_notice( $order, true, true );
		$output = ob_get_clean();

		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$this->assertStringNotContainsString( '<div', $output );
		$this->assertStringNotContainsString( '<p', $output );
		$this->assertStringContainsString( 'Adaptive Pricing Applied', $output );
	}

	// =========================================================================
	// Tests for get_tokens() — early return for non-logged-in users (10.6.0)
	// =========================================================================

	/**
	 * When no user is logged in, `get_tokens()` must return whatever `parent::get_tokens()`
	 * returns immediately, without trying to collect sub-gateway tokens (which would fail
	 * or produce incorrect results for guest sessions).
	 *
	 * @return void
	 */
	public function test_get_tokens_returns_parent_tokens_when_not_logged_in(): void {
		// Ensure no user is logged in.
		wp_set_current_user( 0 );

		// Enable OCS so the inner sub-gateway logic *would* run if the early-return
		// guard were absent.
		$this->mock_gateway->oc_enabled = true;

		$tokens = $this->mock_gateway->get_tokens();

		// For a guest session, parent::get_tokens() returns an empty array because
		// WooCommerce's get_customer_tokens() only returns tokens for logged-in users.
		$this->assertIsArray( $tokens );
		$this->assertEmpty( $tokens, 'get_tokens() should return no tokens for a guest user even when OCS is enabled.' );
	}

	/**
	 * Data provider for order currency conversion notice ECB sentence by billing country.
	 *
	 * @return array<string, array{billing_country: string, expect_ecb_sentence: bool}>
	 */
	public function provide_add_currency_conversion_notice_order_eea_matrix(): array {
		return [
			'EEA customer (Germany)'           => [
				[
					'billing_country'     => 'DE',
					'expect_ecb_sentence' => true,
				],
			],
			'non-EEA customer (United States)' => [
				[
					'billing_country'     => 'US',
					'expect_ecb_sentence' => false,
				],
			],
		];
	}

	/**
	 * @dataProvider provide_add_currency_conversion_notice_order_eea_matrix
	 *
	 * @param array{billing_country: string, expect_ecb_sentence: bool} $test_case Row from the matrix.
	 */
	public function test_add_currency_conversion_notice_ecb_sentence_by_order_country( array $test_case ): void {
		$billing_country     = $test_case['billing_country'];
		$expect_ecb_sentence = $test_case['expect_ecb_sentence'];

		$order = WC_Helper_Order::create_order();
		$order->set_payment_method( WC_Stripe_UPE_Payment_Gateway::ID );
		$order->set_total( 20 );
		$order->set_billing_country( $billing_country );
		$order->save();

		$checkout_session_id = sprintf( 'cs_test_order_ecb_mtx_%s', strtolower( $billing_country ) );
		$order_helper        = WC_Stripe_Order_Helper::get_instance();
		$order_helper->update_stripe_checkout_session_id( $order, $checkout_session_id );
		$order_helper->update_stripe_presentment_amount( $order, 1500 );
		$order_helper->update_stripe_presentment_currency( $order, 'eur' );

		ob_start();
		$this->mock_gateway->add_currency_conversion_notice( $order );
		$output = ob_get_clean();

		$ecb_needle = 'European Central Bank (ECB) interbank rate';
		if ( $expect_ecb_sentence ) {
			$this->assertStringContainsString( $ecb_needle, $output );
		} else {
			$this->assertStringNotContainsString( $ecb_needle, $output );
		}
	}

	/**
	 * Data provider for add_email_currency_conversion_notice ECB sentence: EEA vs non-EEA × customer vs admin × HTML vs plain text.
	 *
	 * @return array<string, array{billing_country: string, sent_to_admin: bool, plain_text: bool, expect_ecb_sentence: bool}>
	 */
	public function provide_add_email_currency_conversion_notice_ecb_matrix(): array {
		return [
			'customer HTML, EEA (France)'              => [
				[
					'billing_country'     => 'FR',
					'sent_to_admin'       => false,
					'plain_text'          => false,
					'expect_ecb_sentence' => true,
				],
			],
			'customer plain text, EEA (Netherlands)'   => [
				[
					'billing_country'     => 'NL',
					'sent_to_admin'       => false,
					'plain_text'          => true,
					'expect_ecb_sentence' => true,
				],
			],
			'customer HTML, non-EEA (Canada)'          => [
				[
					'billing_country'     => 'CA',
					'sent_to_admin'       => false,
					'plain_text'          => false,
					'expect_ecb_sentence' => false,
				],
			],
			'customer plain text, non-EEA (Australia)' => [
				[
					'billing_country'     => 'AU',
					'sent_to_admin'       => false,
					'plain_text'          => true,
					'expect_ecb_sentence' => false,
				],
			],
			'admin HTML, EEA (Germany)'                => [
				[
					'billing_country'     => 'DE',
					'sent_to_admin'       => true,
					'plain_text'          => false,
					'expect_ecb_sentence' => false,
				],
			],
			'admin plain text, EEA (Germany)'          => [
				[
					'billing_country'     => 'DE',
					'sent_to_admin'       => true,
					'plain_text'          => true,
					'expect_ecb_sentence' => false,
				],
			],
		];
	}

	/**
	 * Tests that `javascript_params()` includes `showStripeDeveloperWidget` only in test mode
	 * when the `wc_stripe_show_stripe_developer_widget` filter returns true.
	 *
	 * @dataProvider provide_test_javascript_params_stripe_developer_widget
	 *
	 * @param bool       $testmode           Whether the gateway is in test mode.
	 * @param mixed|null $filter_return       Value returned by the filter, or null to skip adding the filter.
	 * @param bool       $expected_in_params  Whether `showStripeDeveloperWidget` should be present in the params.
	 */
	public function test_javascript_params_stripe_developer_widget( bool $testmode, $filter_return, bool $expected_in_params ): void {
		$gateway           = $this->create_gateway_mock_for_javascript_params();
		$gateway->testmode = $testmode;

		$filter_callback = null;
		if ( null !== $filter_return ) {
			$filter_callback = function () use ( $filter_return ) {
				return $filter_return;
			};
			add_filter( 'wc_stripe_show_stripe_developer_widget', $filter_callback );
		}

		$params = $gateway->javascript_params();

		if ( null !== $filter_callback ) {
			remove_filter( 'wc_stripe_show_stripe_developer_widget', $filter_callback );
		}

		if ( $expected_in_params ) {
			$this->assertArrayHasKey( 'showStripeDeveloperWidget', $params );
			$this->assertTrue( $params['showStripeDeveloperWidget'] );
		} else {
			$this->assertArrayNotHasKey( 'showStripeDeveloperWidget', $params );
		}
	}

	/**
	 * Data provider for `test_javascript_params_stripe_developer_widget`.
	 *
	 * @return array[]
	 */
	public function provide_test_javascript_params_stripe_developer_widget(): array {
		return [
			'test mode, no filter hooked — key is omitted'     => [
				'testmode'           => true,
				'filter_return'      => null,
				'expected_in_params' => false,
			],
			'test mode, filter returns false — key is omitted' => [
				'testmode'           => true,
				'filter_return'      => false,
				'expected_in_params' => false,
			],
			'test mode, filter returns true — key is present'  => [
				'testmode'           => true,
				'filter_return'      => true,
				'expected_in_params' => true,
			],
			'live mode, filter returns true — key is omitted'  => [
				'testmode'           => false,
				'filter_return'      => true,
				'expected_in_params' => false,
			],
		];
	}

	/**
	 * @dataProvider provide_add_email_currency_conversion_notice_ecb_matrix
	 *
	 * @param array{billing_country: string, sent_to_admin: bool, plain_text: bool, expect_ecb_sentence: bool} $case Row from the matrix.
	 */
	public function test_add_email_currency_conversion_notice_ecb_sentence_by_context( array $case ): void {
		$billing_country     = $case['billing_country'];
		$sent_to_admin       = $case['sent_to_admin'];
		$plain_text          = $case['plain_text'];
		$expect_ecb_sentence = $case['expect_ecb_sentence'];

		$checkout_session_id = sprintf(
			'cs_test_ecb_mtx_%s_%d_%d',
			$billing_country,
			(int) $sent_to_admin,
			(int) $plain_text
		);
		$order               = $this->create_order_with_presentment_email_data( $checkout_session_id );
		$order->set_billing_country( $billing_country );
		$order->save();

		ob_start();
		$this->mock_gateway->add_email_currency_conversion_notice( $order, $sent_to_admin, $plain_text );
		$output = ob_get_clean();

		WC_Stripe_Database_Cache::delete( 'checkout_session_' . $checkout_session_id );

		$ecb_needle = 'European Central Bank (ECB) interbank rate';
		if ( $expect_ecb_sentence ) {
			$this->assertStringContainsString( $ecb_needle, $output );
		} else {
			$this->assertStringNotContainsString( $ecb_needle, $output );
		}
	}

	/**
	 * Test that APM payments include the full statement descriptor from local settings.
	 *
	 * @dataProvider provide_statement_descriptor_scenarios
	 *
	 * @param string $payment_method_post   The POST payment_method value (e.g. 'stripe_sepa_debit').
	 * @param string $local_descriptor      The locally configured statement descriptor.
	 * @param array  $account_data          The Stripe account data to mock.
	 * @param bool   $short_descriptor_on   Whether is_short_statement_descriptor_enabled is 'yes'.
	 * @param bool   $expect_full           Whether statement_descriptor should be set.
	 * @param bool   $expect_suffix         Whether statement_descriptor_suffix should be set.
	 * @param string $expected_value        The expected statement_descriptor value (if applicable).
	 */
	public function test_statement_descriptor_for_payment_types(
		string $payment_method_post,
		string $local_descriptor,
		array $account_data,
		bool $short_descriptor_on,
		bool $expect_full,
		bool $expect_suffix,
		string $expected_value
	) {
		$order       = WC_Helper_Order::create_order();
		$order_id    = $order->get_id();
		$customer_id = 'cus_mock';

		// SEPA billing-country validation requires a SEPA-zone country; DE works for all payment types.
		$order->set_billing_country( 'DE' );
		$order->save();

		// Configure the statement descriptor settings.
		$stripe_settings                         = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['statement_descriptor'] = $local_descriptor;
		$stripe_settings['is_short_statement_descriptor_enabled'] = $short_descriptor_on ? 'yes' : 'no';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		// Re-create mock gateway so it picks up updated settings.
		$this->mock_gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods(
				[
					'create_and_confirm_intent_for_off_session',
					'generate_payment_request',
					'get_latest_charge_from_intent',
					'get_return_url',
					'get_stripe_customer_id',
					'has_subscription',
					'maybe_process_pre_orders',
					'mark_order_as_pre_ordered',
					'is_pre_order_item_in_cart',
					'is_pre_order_product_charged_upfront',
					'prepare_order_source',
					'stripe_request',
					'get_stripe_customer_from_order',
					'display_order_fee',
					'display_order_payout',
					'get_intent_from_order',
					'has_pre_order_charged_upon_release',
					'has_pre_order',
					'update_saved_payment_method_address',
				]
			)
			->getMock();

		$this->mock_gateway->method( 'get_return_url' )->willReturn( self::MOCK_RETURN_URL );

		$this->mock_gateway->intent_controller = $this->getMockBuilder( WC_Stripe_Intent_Controller::class )
			->onlyMethods( [ 'create_and_confirm_payment_intent', 'update_and_confirm_payment_intent', 'create_and_confirm_setup_intent' ] )
			->getMock();

		// Mock account data for fallback scenarios.
		$this->set_stripe_account_data( $account_data );

		$_POST = [
			'payment_method'           => $payment_method_post,
			'wc-stripe-payment-method' => 'pm_mock',
		];

		$captured_payment_info = null;

		$mock_intent = (object) array_merge(
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE,
			[
				'payment_method' => 'pm_mock',
				'charges'        => (object) [
					'data' => [
						(object) [
							'id'       => 'ch_mock',
							'captured' => true,
							'status'   => 'succeeded',
						],
					],
				],
			]
		);

		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->with(
				$this->callback(
					function ( $payment_info ) use ( &$captured_payment_info ) {
						$captured_payment_info = $payment_info;
						return true;
					}
				)
			)
			->willReturn( $mock_intent );

		$this->mock_gateway
			->method( 'get_stripe_customer_id' )
			->willReturn( $customer_id );

		$this->mock_gateway
			->method( 'get_latest_charge_from_intent' )
			->willReturn(
				(object) [
					'id'                     => 'ch_mock',
					'captured'               => true,
					'status'                 => 'succeeded',
					'payment_method_details' => (object) [],
				]
			);

		$this->mock_gateway->process_payment( $order_id );

		$this->assertNotNull( $captured_payment_info, 'Payment info should have been captured.' );

		if ( $expect_full ) {
			$this->assertArrayHasKey( 'statement_descriptor', $captured_payment_info );
			$this->assertEquals( $expected_value, $captured_payment_info['statement_descriptor'] );
		} else {
			$this->assertArrayNotHasKey( 'statement_descriptor', $captured_payment_info );
		}

		if ( $expect_suffix ) {
			$this->assertArrayHasKey( 'statement_descriptor_suffix', $captured_payment_info );
		} else {
			$this->assertArrayNotHasKey( 'statement_descriptor_suffix', $captured_payment_info );
		}
	}

	/**
	 * Tests that get_address_data_for_payment_request includes the shipping phone, so it reaches
	 * the payment intent shipping object for risk decisioning (STRIPE-973).
	 *
	 * @dataProvider provide_test_get_address_data_for_payment_request_phone_cases
	 *
	 * @param string $phone        The order shipping phone.
	 * @param bool   $expect_phone Whether the shipping phone is expected in the address data.
	 */
	public function test_get_address_data_for_payment_request_includes_shipping_phone( string $phone, bool $expect_phone ) {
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

		$reflection = new \ReflectionClass( WC_Stripe_UPE_Payment_Gateway::class );
		$method     = $reflection->getMethod( 'get_address_data_for_payment_request' );
		$method->setAccessible( true );

		$address_data = $method->invoke( $this->mock_gateway, $order );

		if ( $expect_phone ) {
			$this->assertArrayHasKey( 'phone', $address_data, 'Shipping address data should include the shipping phone' );
			$this->assertEquals( $phone, $address_data['phone'], 'Shipping phone should match the order shipping phone' );
		} else {
			$this->assertArrayNotHasKey( 'phone', $address_data, 'Shipping address data should omit an empty phone' );
		}
	}

	/**
	 * Test that statement_descriptor is set in payment_information when using the intent update path.
	 *
	 * Note: The Stripe /confirm endpoint does not accept statement_descriptor, so the intent
	 * controller intentionally does not forward it. This test verifies the gateway still sets
	 * the value in payment_information for the update path.
	 */
	public function test_statement_descriptor_set_in_payment_info_on_intent_update() {
		$order    = WC_Helper_Order::create_order();
		$order_id = $order->get_id();

		// SEPA billing-country validation requires a SEPA-zone country.
		$order->set_billing_country( 'DE' );
		$order->save();

		// Configure a local statement descriptor.
		$stripe_settings                         = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['statement_descriptor'] = 'MY STORE NAME';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		// Re-create mock gateway to pick up settings.
		$this->mock_gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->setConstructorArgs( [] )
			->onlyMethods(
				[
					'create_and_confirm_intent_for_off_session',
					'generate_payment_request',
					'get_latest_charge_from_intent',
					'get_return_url',
					'get_stripe_customer_id',
					'has_subscription',
					'maybe_process_pre_orders',
					'mark_order_as_pre_ordered',
					'is_pre_order_item_in_cart',
					'is_pre_order_product_charged_upfront',
					'prepare_order_source',
					'stripe_request',
					'get_stripe_customer_from_order',
					'display_order_fee',
					'display_order_payout',
					'get_intent_from_order',
					'has_pre_order_charged_upon_release',
					'has_pre_order',
					'update_saved_payment_method_address',
				]
			)
			->getMock();

		$this->mock_gateway->method( 'get_return_url' )->willReturn( self::MOCK_RETURN_URL );

		$this->mock_gateway->intent_controller = $this->getMockBuilder( WC_Stripe_Intent_Controller::class )
			->onlyMethods( [ 'create_and_confirm_payment_intent', 'update_and_confirm_payment_intent', 'create_and_confirm_setup_intent' ] )
			->getMock();

		list( $amount ) = $this->get_order_details( $order );

		// Create an existing intent with requires_payment_method status and matching SEPA type/amount
		// so that get_existing_compatible_payment_intent returns it.
		$mock_existing_intent = (object) wp_parse_args(
			[
				'id'                   => 'pi_existing',
				'payment_method'       => 'pm_mock',
				'payment_method_types' => [ WC_Stripe_Payment_Methods::SEPA_DEBIT ],
				'status'               => WC_Stripe_Intent_Status::REQUIRES_PAYMENT_METHOD,
				'amount'               => $amount,
				'charges'              => (object) [
					'data' => [
						(object) [
							'id'       => 'ch_mock',
							'captured' => true,
							'status'   => 'succeeded',
						],
					],
				],
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);

		$mock_payment_method = (object) self::MOCK_SEPA_PAYMENT_METHOD_TEMPLATE;

		$_POST = [
			'payment_method'           => 'stripe_sepa_debit',
			'wc-stripe-payment-method' => 'pm_mock',
		];

		// Return the existing intent on both calls to get_intent_from_order.
		$this->mock_gateway
			->method( 'get_intent_from_order' )
			->willReturn( $mock_existing_intent );

		// Mock stripe_request for payment method retrieval and intent status check.
		$this->mock_gateway
			->method( 'stripe_request' )
			->willReturnCallback(
				function ( $path ) use ( $mock_payment_method, $mock_existing_intent ) {
					if ( strpos( $path, 'payment_methods/' ) === 0 ) {
						return $mock_payment_method;
					}
					if ( strpos( $path, 'payment_intents/' ) === 0 ) {
						return $mock_existing_intent;
					}
					return (object) [];
				}
			);

		$this->mock_gateway
			->method( 'get_stripe_customer_id' )
			->willReturn( 'cus_mock' );

		// The update path should be called (not create), and it should include statement_descriptor.
		$captured_payment_info = null;

		$mock_result_intent = (object) wp_parse_args(
			[
				'status' => WC_Stripe_Intent_Status::SUCCEEDED,
			],
			(array) $mock_existing_intent
		);

		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'update_and_confirm_payment_intent' )
			->with(
				$this->anything(),
				$this->callback(
					function ( $payment_info ) use ( &$captured_payment_info ) {
						$captured_payment_info = $payment_info;
						return true;
					}
				)
			)
			->willReturn( $mock_result_intent );

		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'create_and_confirm_payment_intent' );

		$this->mock_gateway
			->method( 'get_latest_charge_from_intent' )
			->willReturn(
				(object) [
					'id'                     => 'ch_mock',
					'captured'               => true,
					'status'                 => 'succeeded',
					'payment_method_details' => (object) [],
				]
			);

		$this->mock_gateway->process_payment( $order_id );

		$this->assertNotNull( $captured_payment_info, 'Payment info should have been captured via update path.' );
		$this->assertArrayHasKey( 'statement_descriptor', $captured_payment_info );
		$this->assertEquals( 'MY STORE NAME', $captured_payment_info['statement_descriptor'] );
		$this->assertArrayNotHasKey( 'statement_descriptor_suffix', $captured_payment_info );
	}

	/**
	 * Data provider for test_statement_descriptor_for_payment_types.
	 */
	public function provide_statement_descriptor_scenarios() {
		$account_with_descriptor    = [
			'country'  => 'US',
			'settings' => [
				'payments' => [
					'statement_descriptor' => 'ACME FROM STRIPE',
				],
			],
		];
		$account_without_descriptor = [
			'country' => 'US',
		];

		return [
			'APM with local descriptor'                    => [
				'payment_method_post' => 'stripe_sepa_debit',
				'local_descriptor'    => 'MY STORE NAME',
				'account_data'        => $account_with_descriptor,
				'short_descriptor_on' => false,
				'expect_full'         => true,
				'expect_suffix'       => false,
				'expected_value'      => 'MY STORE NAME',
			],
			'APM falls back to account descriptor'         => [
				'payment_method_post' => 'stripe_sepa_debit',
				'local_descriptor'    => '',
				'account_data'        => $account_with_descriptor,
				'short_descriptor_on' => false,
				'expect_full'         => true,
				'expect_suffix'       => false,
				'expected_value'      => 'ACME FROM STRIPE',
			],
			'APM with no descriptor anywhere'              => [
				'payment_method_post' => 'stripe_sepa_debit',
				'local_descriptor'    => '',
				'account_data'        => $account_without_descriptor,
				'short_descriptor_on' => false,
				'expect_full'         => false,
				'expect_suffix'       => false,
				'expected_value'      => '',
			],
			'Card with short descriptor enabled'           => [
				'payment_method_post' => 'stripe',
				'local_descriptor'    => 'MY STORE NAME',
				'account_data'        => $account_with_descriptor,
				'short_descriptor_on' => true,
				'expect_full'         => false,
				'expect_suffix'       => true,
				'expected_value'      => '',
			],
			'Card without short descriptor enabled'        => [
				'payment_method_post' => 'stripe',
				'local_descriptor'    => 'MY STORE NAME',
				'account_data'        => $account_with_descriptor,
				'short_descriptor_on' => false,
				'expect_full'         => false,
				'expect_suffix'       => false,
				'expected_value'      => '',
			],
			'APM descriptor is sanitized'                  => [
				'payment_method_post' => 'stripe_sepa_debit',
				'local_descriptor'    => '<b>MY "STORE"</b>',
				'account_data'        => $account_without_descriptor,
				'short_descriptor_on' => false,
				'expect_full'         => true,
				'expect_suffix'       => false,
				'expected_value'      => 'MY STORE',
			],
			'APM account fallback descriptor is sanitized' => [
				'payment_method_post' => 'stripe_sepa_debit',
				'local_descriptor'    => '',
				'account_data'        => [
					'country'  => 'US',
					'settings' => [
						'payments' => [
							'statement_descriptor' => '<div>ACME</div><style>.bad { display: none; }</style><script>alert("bad");</script>',
						],
					],
				],
				'short_descriptor_on' => false,
				'expect_full'         => true,
				'expect_suffix'       => false,
				'expected_value'      => 'ACME',
			],
		];
	}

	/**
	 * Data provider for test_get_address_data_for_payment_request_includes_shipping_phone.
	 *
	 * @return array
	 */
	public function provide_test_get_address_data_for_payment_request_phone_cases(): array {
		return [
			'phone present' => [ '+1 555-333-4444', true ],
			'phone empty'   => [ '', false ],
		];
	}

	/**
	 * Dynamic Payment Methods eligibility gate.
	 *
	 * @dataProvider provide_is_automatic_payment_methods_eligible
	 *
	 * @param bool        $oc_enabled           Whether Optimized Checkout is enabled.
	 * @param string      $pmc_enabled          The pmc_enabled setting value.
	 * @param string      $selected_type        The resolved payment method type.
	 * @param bool        $is_using_saved       Whether a saved token is used.
	 * @param bool        $has_subscription     Whether the order has a subscription.
	 * @param string|null $express_payment_type The express payment type, if any.
	 * @param bool        $expected             Expected eligibility.
	 * @param bool        $has_configuration    Whether a cached PMC is available.
	 */
	public function test_is_automatic_payment_methods_eligible( bool $oc_enabled, string $pmc_enabled, string $selected_type, bool $is_using_saved, bool $has_subscription, ?string $express_payment_type, bool $expected, bool $has_configuration = true ) {
		$this->mock_gateway->oc_enabled = $oc_enabled;

		// PMC::is_enabled() requires a connected account and pmc_enabled !== 'no'. Force these at read
		// time; writing them via update_main_stripe_settings() fires a sync hook that resets pmc_enabled.
		$settings_filter = function ( $settings ) use ( $pmc_enabled ) {
			$settings                         = is_array( $settings ) ? $settings : [];
			$settings['testmode']             = 'yes';
			$settings['test_publishable_key'] = 'pk_test_mock';
			$settings['test_secret_key']      = 'sk_test_mock';
			$settings['pmc_enabled']          = $pmc_enabled;
			return $settings;
		};
		add_filter( 'option_' . WC_Stripe_Helper::SETTINGS_OPTION, $settings_filter );

		if ( $has_configuration ) {
			PMC_Test_Helper::cache_mocked_configuration();
		} else {
			WC_Stripe_Payment_Method_Configurations::clear_payment_method_configuration_cache();
		}

		$method = new ReflectionMethod( WC_Stripe_UPE_Payment_Gateway::class, 'is_automatic_payment_methods_eligible' );
		$method->setAccessible( true );

		try {
			$this->assertSame(
				$expected,
				$method->invoke( $this->mock_gateway, $selected_type, $is_using_saved, $has_subscription, $express_payment_type )
			);
		} finally {
			remove_filter( 'option_' . WC_Stripe_Helper::SETTINGS_OPTION, $settings_filter );
			WC_Stripe_Payment_Method_Configurations::clear_payment_method_configuration_cache();
		}
	}

	/**
	 * Data provider for test_is_automatic_payment_methods_eligible.
	 *
	 * @return array
	 */
	public function provide_is_automatic_payment_methods_eligible(): array {
		$card = WC_Stripe_Payment_Methods::CARD;

		return [
			'eligible: OC + PMC, plain card'        => [ true, 'yes', $card, false, false, null, true, true ],
			'eligible: non-voucher redirect method' => [ true, 'yes', WC_Stripe_Payment_Methods::IDEAL, false, false, null, true, true ],
			'not eligible: OC disabled'             => [ false, 'yes', $card, false, false, null, false, true ],
			'not eligible: PMC disabled'            => [ true, 'no', $card, false, false, null, false, true ],
			'not eligible: PMC unavailable'         => [ true, 'yes', $card, false, false, null, false, false ],
			'not eligible: saved token'             => [ true, 'yes', $card, true, false, null, false, true ],
			'not eligible: subscription'            => [ true, 'yes', $card, false, true, null, false, true ],
			'not eligible: express payment'         => [ true, 'yes', $card, false, false, WC_Stripe_Payment_Methods::GOOGLE_PAY, false, true ],
			'not eligible: boleto voucher'          => [ true, 'yes', WC_Stripe_Payment_Methods::BOLETO, false, false, null, false, true ],
			'not eligible: cashapp delayed confirm' => [ true, 'yes', WC_Stripe_Payment_Methods::CASHAPP_PAY, false, false, null, false, true ],
		];
	}

	/**
	 * The order-received page may only clear the duplicate-charge record for the shopper holding the
	 * order key: the order ID in the URL is guessable, so a missing or wrong key must leave it intact.
	 * Revisiting an older confirmation must also leave a newer order's record intact.
	 *
	 * @dataProvider provide_order_received_keys
	 *
	 * @param string|null $key                  The `key` query arg, `valid` for the order's own key, or null when absent.
	 * @param bool        $expect_cleared       Whether the record should be cleared.
	 * @param bool        $newer_order_recorded Whether a newer order owns the paid-cart record.
	 *
	 * @return void
	 */
	public function test_maybe_clear_duplicate_payment_record_requires_order_key( ?string $key, bool $expect_cleared, bool $newer_order_recorded ): void {
		global $wp;

		$make_order = static function (): WC_Order {
			$order = new WC_Order();
			// WC 10.8+ blocks payment_complete() without checkout evidence.
			$order->set_created_via( 'checkout' );
			$order->set_cart_hash( 'cart-hash-order-received' );
			$order->set_billing_email( 'shopper@example.com' );
			$order->save();

			return $order;
		};

		$paid = $make_order();
		$paid->payment_complete();
		$paid = wc_get_order( $paid->get_id() );
		WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( $paid );
		$recorded_order = $paid;
		if ( $newer_order_recorded ) {
			$recorded_order = $make_order();
			$recorded_order->payment_complete();
			$recorded_order = wc_get_order( $recorded_order->get_id() );
			WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( $recorded_order );
		}
		$resend = $make_order();

		$wp->query_vars['order-received'] = (string) $paid->get_id();
		if ( null !== $key ) {
			$_GET['key'] = 'valid' === $key ? $paid->get_order_key() : $key;
		}
		add_filter( 'woocommerce_is_order_received_page', '__return_true' );

		try {
			WC_Stripe_Duplicate_Payment_Prevention::maybe_clear_duplicate_payment_record();

			$record = WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( $resend );
			if ( $expect_cleared ) {
				$this->assertNull( $record );
			} else {
				$this->assertInstanceOf( WC_Order::class, $record );
				$this->assertSame( $recorded_order->get_id(), $record->get_id() );
			}
		} finally {
			remove_filter( 'woocommerce_is_order_received_page', '__return_true' );
			unset( $wp->query_vars['order-received'], $_GET['key'] );
		}
	}

	/**
	 * Data provider for `test_maybe_clear_duplicate_payment_record_requires_order_key`.
	 *
	 * @return array<string, array{0: string|null, 1: bool, 2: bool}>
	 */
	public function provide_order_received_keys(): array {
		return [
			'valid key'                    => [ 'valid', true, false ],
			'wrong key'                    => [ 'wc_order_wrongkey', false, false ],
			'missing key'                  => [ null, false, false ],
			'valid key for an older order' => [ 'valid', false, true ],
		];
	}

	/**
	 * Builds a checkout order that matches the live session cart, so the duplicate-charge guard applies.
	 *
	 * @return WC_Order
	 */
	private function create_order_for_live_cart(): WC_Order {
		if ( is_null( WC()->cart ) ) {
			wc_load_cart();
		}
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );

		$order = WC_Helper_Order::create_order();
		$order->set_created_via( 'checkout' );
		$order->set_cart_hash( WC()->cart->get_cart_hash() );
		$order->set_billing_email( 'shopper@example.com' );
		$order->save();

		return $order;
	}

	/**
	 * A charge that succeeds but is followed by an exception (here from a third-party callback) must
	 * still record the paid cart, so a resubmit of the same cart is not charged again.
	 *
	 * @dataProvider provide_checkout_cart_identity_drift
	 * @param string $change The edit made before retrying checkout.
	 * @return void
	 */
	public function test_process_payment_records_paid_cart_when_later_processing_throws( string $change ): void {
		$order    = $this->create_order_for_live_cart();
		$order_id = $order->get_id();
		$coupon   = new WC_Coupon();
		if ( 'coupon' === $change ) {
			$coupon->set_code( 'duplicate-guard-coupon' );
			$coupon->set_discount_type( 'fixed_cart' );
			$coupon->set_amount( 1 );
			$coupon->set_usage_limit_per_user( 1 );
			$coupon->save();
			WC()->cart->apply_coupon( $coupon->get_code() );
			$order->set_cart_hash( WC()->cart->get_cart_hash() );
			$order->save();
		}

		$mock_intent = (object) wp_parse_args(
			[ 'payment_method' => 'pm_mock' ],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);
		$mock_charge = (object) [
			'id'                  => 'ch_mock',
			'captured'            => true,
			'status'              => 'succeeded',
			'paid'                => true,
			'currency'            => strtolower( $order->get_currency() ),
			'balance_transaction' => null,
		];

		$_POST = [
			'payment_method'               => 'stripe',
			'wc-stripe-payment-method'     => 'pm_mock',
			'wc-stripe-confirmation-token' => '',
		];

		$this->mock_gateway->intent_controller
			->expects( $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $mock_intent );
		$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock' );
		$this->mock_gateway->method( 'get_latest_charge_from_intent' )->willReturn( $mock_charge );

		$throw_after_payment = static function () {
			throw new Exception( 'Third-party callback failed.' );
		};
		add_action( 'wc_gateway_stripe_process_response', $throw_after_payment );

		try {
			$this->mock_gateway->process_payment( $order_id );
			$this->fail( 'Expected the callback exception to escape process_payment().' );
		} catch ( Exception $e ) {
			$this->assertSame( 'Third-party callback failed.', $e->getMessage() );
		} finally {
			remove_action( 'wc_gateway_stripe_process_response', $throw_after_payment );
		}

		$this->assertNotNull( wc_get_order( $order_id )->get_date_paid() );
		$original_cart_hash = WC()->cart->get_cart_hash();
		if ( 'coupon' === $change ) {
			WC()->cart->remove_coupon( $coupon->get_code() );
			WC()->cart->calculate_totals();
			$this->assertNotSame( $original_cart_hash, WC()->cart->get_cart_hash() );
		}

		$resend = WC_Helper_Order::create_order();
		$resend->set_created_via( 'checkout' );
		$resend->set_cart_hash( WC()->cart->get_cart_hash() );
		$resend->set_billing_email( 'email' === $change ? 'corrected@example.com' : 'shopper@example.com' );
		$resend->save();

		$result = $this->mock_gateway->process_payment( $resend->get_id() );
		$this->assertSame( 'success', $result['result'] );
		$this->assertStringContainsString( WC_Stripe_Duplicate_Payment_Prevention::REDIRECT_QUERY_ARG, $result['redirect'] );
		$this->assertTrue( wc_get_order( $resend->get_id() )->has_status( OrderStatus::CANCELLED ) );
		$this->assertSame( $order_id, WC_Stripe_Duplicate_Payment_Prevention::get_recent_paid_order( wc_get_order( $resend->get_id() ) )->get_id() );
	}

	/**
	 * Data provider for test_process_payment_records_paid_cart_when_later_processing_throws.
	 *
	 * @return array
	 */
	public function provide_checkout_cart_identity_drift(): array {
		return [
			'unchanged' => [ 'unchanged' ],
			'email'     => [ 'email' ],
			'coupon'    => [ 'coupon' ],
		];
	}

	/**
	 * A guest retry is redirected only in the paying session; another guest may buy the same items
	 * without being blocked or receiving the first guest's order details.
	 *
	 * @dataProvider provide_guest_resubmit_sessions
	 *
	 * @param string $current_session WC session customer ID of the resubmit.
	 * @param bool   $expect_redirect Whether the resubmit is redirected to the paid order.
	 *
	 * @return void
	 */
	public function test_process_payment_redirects_guest_resubmit_only_from_the_paying_session( string $current_session, bool $expect_redirect ): void {
		$original_session_id = (string) WC()->session->get_customer_id();
		$set_session_id      = static function ( string $customer_id ): void {
			$reflection = new ReflectionClass( WC()->session );
			$property   = $reflection->getProperty( '_customer_id' );
			$property->setAccessible( true );
			$property->setValue( WC()->session, $customer_id );
		};

		$paid = $this->create_order_for_live_cart();
		$paid->set_customer_id( 0 );
		$paid->payment_complete( 'ch_first' );
		$set_session_id( 't_guest_paid' );
		WC_Stripe_Duplicate_Payment_Prevention::prepare_cart_key( $paid, WC()->cart );
		WC_Stripe_Duplicate_Payment_Prevention::record_paid_order( wc_get_order( $paid->get_id() ) );

		$resend = WC_Helper_Order::create_order( 0 );
		$resend->set_created_via( 'checkout' );
		$resend->set_cart_hash( WC()->cart->get_cart_hash() );
		$resend->set_billing_email( 'shopper@example.com' );
		$resend->set_status( OrderStatus::PENDING );
		$resend->save();

		$_POST = [
			'payment_method'               => 'stripe',
			'wc-stripe-payment-method'     => 'pm_mock',
			'wc-stripe-confirmation-token' => '',
		];

		$this->mock_gateway->intent_controller
			->expects( $expect_redirect ? $this->never() : $this->once() )
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( (object) wp_parse_args( [ 'payment_method' => 'pm_mock' ], self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE ) );
		$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock' );
		$this->mock_gateway->method( 'get_latest_charge_from_intent' )->willReturn(
			(object) [
				'id'                  => 'ch_other_guest',
				'captured'            => true,
				'status'              => 'succeeded',
				'paid'                => true,
				'currency'            => strtolower( $resend->get_currency() ),
				'balance_transaction' => null,
			]
		);

		$empty_cart = static function () {
			WC()->cart->empty_cart();
		};
		add_action( 'wc_gateway_stripe_process_response', $empty_cart );
		try {
			$set_session_id( $current_session );
			$result = $this->mock_gateway->process_payment( $resend->get_id() );
		} finally {
			remove_action( 'wc_gateway_stripe_process_response', $empty_cart );
			$set_session_id( $original_session_id );
			$_POST = [];
			wc_clear_notices();
		}

		$resend = wc_get_order( $resend->get_id() );
		if ( $expect_redirect ) {
			$this->assertSame( 'success', $result['result'] );
			$this->assertStringContainsString( WC_Stripe_Duplicate_Payment_Prevention::REDIRECT_QUERY_ARG, $result['redirect'] );
			$this->assertTrue( $resend->has_status( OrderStatus::CANCELLED ) );
		} else {
			$this->assertSame( 'success', $result['result'] );
			$this->assertStringNotContainsString( WC_Stripe_Duplicate_Payment_Prevention::REDIRECT_QUERY_ARG, (string) ( $result['redirect'] ?? '' ) );
			$this->assertTrue( $resend->is_paid() );
			$this->assertTrue( WC()->cart->is_empty() );
			$this->assertSame( $resend->get_id(), WC_Stripe_Database_Cache::get( 'paid_cart_' . WC_Stripe_Duplicate_Payment_Prevention::get_cart_key( $resend ) )['order_id'] );
		}
	}

	/**
	 * Data provider for `test_process_payment_redirects_guest_resubmit_only_from_the_paying_session`.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function provide_guest_resubmit_sessions(): array {
		return [
			'same guest session'  => [ 't_guest_paid', true ],
			'other guest session' => [ 't_guest_other', false ],
		];
	}

	/**
	 * A submission turned away because the same cart or order is already being charged must show its
	 * message on both checkouts: Blocks reads `errorMessage`, classic reads the notice.
	 *
	 * @dataProvider provide_lock_contention_cases
	 *
	 * @param string $lock                 Which lock is held: `cart` (duplicate-charge guard) or `order`.
	 * @param bool   $is_store_api_request Whether the request is a Store API (Blocks) checkout.
	 *
	 * @return void
	 */
	public function test_process_payment_lock_contention_response_matches_checkout_type( string $lock, bool $is_store_api_request ): void {
		$cart_key = '';
		$owner    = null;
		if ( 'cart' === $lock ) {
			$order    = $this->create_order_for_live_cart();
			$cart_key = WC_Stripe_Duplicate_Payment_Prevention::prepare_cart_key( $order, WC()->cart );
			$owner    = WC_Stripe_Duplicate_Payment_Prevention::acquire_lock( $cart_key );
			$this->assertNotNull( $owner );
		} else {
			$order        = WC_Helper_Order::create_order();
			$order_helper = $this->createPartialMock( WC_Stripe_Order_Helper::class, [ 'lock_order_payment', 'unlock_order_payment' ] );
			$order_helper->method( 'lock_order_payment' )->willReturn( true );
			WC_Stripe_Order_Helper::set_instance( $order_helper );
			$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock' );
		}

		$_POST = [
			'payment_method'           => 'stripe',
			'wc-stripe-payment-method' => 'pm_mock',
		];

		$original_request_uri   = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		$_SERVER['REQUEST_URI'] = $is_store_api_request ? '/wp-json/wc/store/v1/checkout' : '/checkout/';
		wc_clear_notices();

		$this->mock_gateway->intent_controller
			->expects( $this->never() )
			->method( 'create_and_confirm_payment_intent' );

		try {
			$response = $this->mock_gateway->process_payment( $order->get_id() );
		} finally {
			if ( null !== $owner ) {
				WC_Stripe_Duplicate_Payment_Prevention::release_lock( $cart_key, $owner );
			}
			if ( null === $original_request_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $original_request_uri;
			}
		}

		$this->assertSame( 'failure', $response['result'] );
		if ( $is_store_api_request ) {
			$this->assertNotEmpty( $response['errorMessage'] ?? '' );
			$this->assertSame( 0, wc_notice_count( 'error' ) );
		} else {
			$this->assertNotEmpty( $response['message'] ?? '' );
			$this->assertSame( 1, wc_notice_count( 'error' ) );
		}
		wc_clear_notices();
	}

	/**
	 * Data provider for `test_process_payment_lock_contention_response_matches_checkout_type`.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public function provide_lock_contention_cases(): array {
		return [
			'cart lock, store api'  => [ 'cart', true ],
			'cart lock, classic'    => [ 'cart', false ],
			'order lock, store api' => [ 'order', true ],
			'order lock, classic'   => [ 'order', false ],
		];
	}

	/**
	 * On a BLIK retry, the earlier failed charge must not fail the order.
	 *
	 * @return void
	 */
	public function test_process_payment_blik_ignores_stale_charge_while_awaiting_approval(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( WC_Stripe_Currency_Code::POLISH_ZLOTY );
		$order->set_billing_country( WC_Stripe_Country_Code::POLAND );
		$order->save();

		$_POST = [
			'payment_method'           => 'stripe_blik',
			'wc-stripe-payment-method' => 'pm_mock',
			'wc-stripe-blik-code'      => '654321',
		];

		$mock_intent  = (object) wp_parse_args(
			[
				'status'               => WC_Stripe_Intent_Status::REQUIRES_ACTION,
				'payment_method'       => 'pm_mock',
				'payment_method_types' => [ WC_Stripe_Payment_Methods::BLIK ],
				'currency'             => 'pln',
				'latest_charge'        => 'py_failed_earlier_attempt',
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);
		$stale_charge = (object) [
			'id'              => 'py_failed_earlier_attempt',
			'status'          => 'failed',
			'captured'        => true,
			'paid'            => false,
			'failure_message' => 'The code passed wasn’t a valid BLIK code.',
		];

		$this->mock_gateway->intent_controller
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $mock_intent );
		$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock' );
		$this->mock_gateway->method( 'get_latest_charge_from_intent' )->willReturn( $stale_charge );

		$response = $this->mock_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $response['result'] );
		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::PENDING ) );
	}

	/**
	 * A BLIK retry on an order the earlier attempt left FAILED is returned to PENDING while the new
	 * intent waits for the shopper, so classic checkout does not keep showing a failed order.
	 *
	 * @return void
	 */
	public function test_process_payment_blik_retry_resets_failed_order_to_pending(): void {
		$order = WC_Helper_Order::create_order();
		$order->set_currency( WC_Stripe_Currency_Code::POLISH_ZLOTY );
		$order->set_billing_country( WC_Stripe_Country_Code::POLAND );
		$order->set_status( OrderStatus::FAILED );
		$order->save();

		$_POST = [
			'payment_method'           => 'stripe_blik',
			'wc-stripe-payment-method' => 'pm_mock',
			'wc-stripe-blik-code'      => '654321',
		];

		$mock_intent = (object) wp_parse_args(
			[
				'status'               => WC_Stripe_Intent_Status::REQUIRES_ACTION,
				'payment_method'       => 'pm_mock',
				'payment_method_types' => [ WC_Stripe_Payment_Methods::BLIK ],
				'currency'             => 'pln',
				'latest_charge'        => '',
			],
			self::MOCK_CARD_PAYMENT_INTENT_TEMPLATE
		);

		$this->mock_gateway->intent_controller
			->method( 'create_and_confirm_payment_intent' )
			->willReturn( $mock_intent );
		$this->mock_gateway->method( 'get_stripe_customer_id' )->willReturn( 'cus_mock' );
		$this->mock_gateway->method( 'get_latest_charge_from_intent' )->willReturn( null );

		$response = $this->mock_gateway->process_payment( $order->get_id() );

		$this->assertSame( 'success', $response['result'] );
		$this->assertTrue( wc_get_order( $order->get_id() )->has_status( OrderStatus::PENDING ) );
	}

	/**
	 * Legacy callbacks may distinguish this path by the absence of a second argument.
	 *
	 * @since x.x.x
	 *
	 * @dataProvider provide_deprecated_force_save_payment_results
	 * @param bool $force_save   Whether the callback forces saving.
	 * @param bool $requested    Whether the shopper requested saving.
	 * @param bool $using_saved  Whether an existing token is selected.
	 * @param bool $should_save  Whether verification should save the method.
	 */
	public function test_modify_successful_payment_result_preserves_deprecated_filter( bool $force_save, bool $requested, bool $using_saved, bool $should_save ): void {
		$order_id      = WC_Helper_Order::create_order()->get_id();
		$original_post = $_POST;
		$_POST         = [
			'payment_method'               => 'stripe',
			'wc-stripe-new-payment-method' => $requested ? 'true' : '',
			'wc-stripe-payment-token'      => $using_saved ? '123' : 'new',
		];
		$filter        = function ( $default, $context = null ) use ( $force_save ) {
			$this->assertSame( 1, func_num_args() );
			$this->assertFalse( $default );
			$this->assertNull( $context );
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
			$result = $this->mock_gateway->modify_successful_payment_result(
				[
					'result'              => 'success',
					'redirect'            => self::MOCK_RETURN_URL,
					'setup_intent_secret' => 'seti_secret_context_test',
				],
				$order_id
			);
		} finally {
			remove_filter( 'wc_stripe_force_save_source', $filter, 10 );
			remove_action( 'deprecated_hook_run', $capture_deprecation, 10 );
			$_POST = $original_post;
		}

		$this->assertSame( [ '', '9.6.0', 'This filter has no direct replacement in legacy payment flows.' ], $deprecation );
		$verification_url = rawurldecode( explode( ':', $result['redirect'], 2 )[1] );
		parse_str( (string) wp_parse_url( $verification_url, PHP_URL_QUERY ), $query );
		$this->assertSame( $should_save ? '1' : null, $query['save_payment_method'] ?? null );
	}

	public function provide_deprecated_force_save_payment_results(): array {
		return [
			'forced new method'     => [ true, false, false, true ],
			'not requested'         => [ false, false, false, false ],
			'requested new method'  => [ false, true, false, true ],
			'existing saved method' => [ true, true, true, false ],
		];
	}
}
