<?php

use Automattic\WooCommerce\Enums\ProductTaxStatus;

/**
 * These tests make assertions against class WC_Stripe_Express_Checkout_Helper.
 *
 * @package WooCommerce/Stripe/WC_Stripe_Express_Checkout_Helper
 *
 * WC_Stripe_Express_Checkout_Helper_Test class.
 */
class WC_Stripe_Express_Checkout_Helper_Test extends WP_UnitTestCase {
	/**
	 * Instance of shipping zone.
	 *
	 * @var WC_Shipping_Zone
	 */
	private $shipping_zone;

	/**
	 * Instance of shipping method.
	 *
	 * @var WC_Shipping_Method
	 */
	private $shipping_method;

	/**
	 * List of products.
	 *
	 * @var array Products used in tests.
	 */
	private $products;

	/**
	 * Set up.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$stripe_settings                         = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['enabled']              = 'yes';
		$stripe_settings['testmode']             = 'yes';
		$stripe_settings['test_publishable_key'] = 'pk_test_key';
		$stripe_settings['test_secret_key']      = 'sk_test_key';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );
	}

	/**
	 * Tear down.
	 *
	 * @return void
	 */
	public function tear_down() {
		if ( $this->shipping_zone ) {
			delete_option( $this->shipping_method->get_instance_option_key() );
			$this->shipping_zone->delete();
		}

		delete_option( 'woocommerce_calc_taxes' );
		delete_option( 'woocommerce_tax_based_on' );

		parent::tear_down();
	}

	/**
	 * Set up shipping methods.
	 *
	 * @return void
	 */
	public function set_up_shipping_methods() {
		// Add a shipping zone.
		$this->shipping_zone = new WC_Shipping_Zone();
		$this->shipping_zone->set_zone_name( 'Worldwide' );
		$this->shipping_zone->set_zone_order( 1 );
		$this->shipping_zone->save();

		$flat_rate_id          = $this->shipping_zone->add_shipping_method( 'flat_rate' );
		$this->shipping_method = WC_Shipping_Zones::get_shipping_method( $flat_rate_id );
		$option_key            = $this->shipping_method->get_instance_option_key();
		$options['cost']       = '5';
		update_option( $option_key, $options );
	}

	/**
	 * Test should_show_express_checkout_button, tax logic.
	 *
	 * @param array  $cart_contents Cart contents.
	 * @param bool   $is_pay_for_order Whether this is a Pay for Order page.
	 * @param bool   $taxes_enabled Whether taxes are enabled.
	 * @param string $tax_based_on Tax based on setting.
	 * @param mixed  $filter_value Value for the filter `wc_stripe_should_hide_express_checkout_button_based_on_tax_setup`.
	 * @param bool   $expected Expected result of `should_show_express_checkout_button`.
	 * @return void
	 *
	 * @dataProvider provide_test_hides_ece_if_cannot_compute_taxes
	 */
	public function test_hides_ece_if_cannot_compute_taxes(
		$cart_contents,
		$is_pay_for_order,
		$taxes_enabled,
		$tax_based_on,
		$filter_value,
		$expected
	): void {
		$this->set_up_shipping_methods();
		$this->create_products_for_test_hides_ece_if_cannot_compute_taxes();

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->getMock();

		if ( ! is_null( $filter_value ) ) {
			add_filter(
				'wc_stripe_should_hide_express_checkout_button_based_on_tax_setup',
				function () use ( $filter_value ) {
					return $filter_value;
				}
			);
		} else {
			remove_filter( 'wc_stripe_should_hide_express_checkout_button_based_on_tax_setup', '__return_true' );
		}

		$wc_stripe_ece_helper_mock = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->onlyMethods( [ 'is_product', 'allowed_items_in_cart', 'should_show_ece_on_cart_page', 'should_show_ece_on_checkout_page' ] )
			->setConstructorArgs( [ $gateway ] )
			->getMock();

		$wc_stripe_ece_helper_mock->method( 'is_product' )->willReturn( false );
		$wc_stripe_ece_helper_mock->method( 'allowed_items_in_cart' )->willReturn( true );
		$wc_stripe_ece_helper_mock->method( 'should_show_ece_on_cart_page' )->willReturn( true );
		$wc_stripe_ece_helper_mock->method( 'should_show_ece_on_checkout_page' )->willReturn( true );
		$wc_stripe_ece_helper_mock->testmode = true;
		$is_checkout_filter                  = function () {
			return true;
		};
		add_filter( 'woocommerce_is_checkout', $is_checkout_filter );

		// Ensure that the 'stripe' gateway is available.
		$original_gateways                         = WC()->payment_gateways()->payment_gateways;
		WC()->payment_gateways()->payment_gateways = [
			'stripe' => new WC_Stripe_UPE_Payment_Gateway(),
		];

		if ( $is_pay_for_order ) {
			$_GET['pay_for_order'] = 1;
		}

		update_option( 'woocommerce_calc_taxes', $taxes_enabled ? 'yes' : 'no' ); // Should be overriden by product tax status.
		update_option( 'woocommerce_tax_based_on', $tax_based_on );

		WC()->session->init();
		WC()->cart->empty_cart();

		foreach ( $cart_contents as $product_key ) {
			$product = $this->products[ $product_key ];
			WC()->cart->add_to_cart( $product->get_id(), 1 );
		}

		$this->assertEquals( $expected, $wc_stripe_ece_helper_mock->should_show_express_checkout_button() );

		// Restore original settings.
		unset( $_GET['pay_for_order'] );
		WC()->cart->empty_cart();
		WC()->session->cleanup_sessions();
		WC()->payment_gateways()->payment_gateways = $original_gateways;
		remove_filter( 'woocommerce_is_checkout', $is_checkout_filter );

		update_option( 'woocommerce_calc_taxes', 'yes' );
	}

	/**
	 * Create products for test_hides_ece_if_cannot_compute_taxes.
	 *
	 * @return void
	 */
	private function create_products_for_test_hides_ece_if_cannot_compute_taxes(): void {
		if (
			isset( $this->products['virtual_nontaxable'] ) &&
			isset( $this->products['virtual_taxable'] ) &&
			isset( $this->products['shippable_taxable'] )
		) {
			return;
		}

		$virtual_nontaxable_product = WC_Helper_Product::create_simple_product();
		$virtual_nontaxable_product->set_virtual( true );
		$virtual_nontaxable_product->set_tax_status( ProductTaxStatus::NONE );
		$virtual_nontaxable_product->save();

		$virtual_taxable_product = WC_Helper_Product::create_simple_product();
		$virtual_taxable_product->set_virtual( true );
		$virtual_taxable_product->set_tax_status( ProductTaxStatus::TAXABLE );
		$virtual_taxable_product->save();

		$shippable_taxable_product = WC_Helper_Product::create_simple_product();
		$shippable_taxable_product->set_virtual( false );
		$shippable_taxable_product->set_tax_status( ProductTaxStatus::TAXABLE );
		$shippable_taxable_product->save();
		$this->products = [
			'virtual_nontaxable' => $virtual_nontaxable_product,
			'virtual_taxable'    => $virtual_taxable_product,
			'shippable_taxable'  => $shippable_taxable_product,
		];
	}

	/**
	 * Provider for `test_hides_ece_if_cannot_compute_taxes`.
	 *
	 * @return array
	 */
	public function provide_test_hides_ece_if_cannot_compute_taxes(): array {
		$hide = false;
		$show = true;
		return [
			'Hide if cart has virtual product and tax is based on billing address.'         => [
				'cart contents'    => [ 'virtual_taxable', 'virtual_nontaxable' ],
				'is pay for order' => false,
				'taxes enabled'    => true,
				'tax based on'     => 'billing',
				'filter value'     => null,
				'expected'         => $hide,
			],
			'Do not hide if cart has virtual product and tax is based on billing address, but taxes are now disabled.' => [
				'cart contents'    => [ 'virtual_taxable', 'virtual_nontaxable' ],
				'is pay for order' => false,
				'taxes enabled'    => false,
				'tax based on'     => 'billing',
				'filter value'     => null,
				'expected'         => $show,
			],
			'Do not hide if cart has virtual product and tax is based on billing address, but filter forces to show.' => [
				'cart contents'    => [ 'virtual_taxable', 'virtual_nontaxable' ],
				'is pay for order' => false,
				'taxes enabled'    => true,
				'tax based on'     => 'billing',
				'filter value'     => false,
				'expected'         => $show,
			],
			'Do not hide if Pay for Order page.'                                            => [
				'cart contents'    => [ 'virtual_taxable' ],
				'is pay for order' => true,
				'taxes enabled'    => true,
				'tax based on'     => 'billing',
				'filter value'     => null,
				'expected'         => $show,
			],
			'Do not hide if taxes are not enabled.'                                         => [
				'cart contents'    => [ 'virtual_nontaxable' ],
				'is pay for order' => false,
				'taxes enabled'    => false,
				'tax based on'     => 'billing',
				'filter value'     => null,
				'expected'         => $show,
			],
			'Do not hide if cart has virtual product and tax is based on shipping address.' => [
				'cart contents'    => [ 'virtual_taxable', 'virtual_nontaxable' ],
				'is pay for order' => false,
				'taxes enabled'    => true,
				'tax based on'     => 'shipping',
				'filter value'     => null,
				'expected'         => $show,
			],
			'Do not hide if taxes are not based on customer billing or shipping address.'   => [
				'cart contents'    => [ 'virtual_taxable' ],
				'is pay for order' => false,
				'taxes enabled'    => true,
				'tax based on'     => 'base',
				'filter value'     => null,
				'expected'         => $show,
			],
			'Do not hide if cart requires shipping.'                                        => [
				'cart contents'    => [ 'shippable_taxable' ],
				'is pay for order' => false,
				'taxes enabled'    => true,
				'tax based on'     => 'billing',
				'filter value'     => null,
				'expected'         => $show,
			],
		];
	}

	/**
	 * Build a helper mock + the world (cart, filters, gateways) used by both
	 * `test_shows_ece_if_stripe_gateway_available` and `test_hides_ece_if_stripe_gateway_unavailable`.
	 *
	 * Returns the mock plus a teardown callback that restores everything mutated here. A fresh
	 * helper instance per test is required because `should_show_express_checkout_button()` memoizes
	 * its result, so the two scenarios cannot share the same instance.
	 *
	 * @return array{0: \PHPUnit\Framework\MockObject\MockObject, 1: callable}
	 */
	private function set_up_stripe_gateway_availability_scenario(): array {
		$this->set_up_shipping_methods();

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->getMock();

		$wc_stripe_ece_helper_mock = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->setConstructorArgs( [ $gateway ] )
			->onlyMethods( [ 'is_product', 'allowed_items_in_cart', 'should_show_ece_on_cart_page', 'should_show_ece_on_checkout_page' ] )
			->getMock();

		$wc_stripe_ece_helper_mock->method( 'is_product' )->willReturn( false );
		$wc_stripe_ece_helper_mock->method( 'allowed_items_in_cart' )->willReturn( true );
		$wc_stripe_ece_helper_mock->method( 'should_show_ece_on_cart_page' )->willReturn( true );
		$wc_stripe_ece_helper_mock->method( 'should_show_ece_on_checkout_page' )->willReturn( true );
		$wc_stripe_ece_helper_mock->testmode = true;

		$is_checkout_filter = function () {
			return true;
		};
		add_filter( 'woocommerce_is_checkout', $is_checkout_filter );

		$original_gateways = WC()->payment_gateways()->payment_gateways;

		// Add a non-taxable product to the cart.
		$product = WC_Helper_Product::create_simple_product();
		$product->set_virtual( false );
		$product->set_tax_status( ProductTaxStatus::NONE );
		$product->save();

		WC()->session->init();
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( $product->get_id(), 1 );

		$teardown = function () use ( $original_gateways, $is_checkout_filter ) {
			WC()->session->cleanup_sessions();
			WC()->cart->empty_cart();
			WC()->payment_gateways()->payment_gateways = $original_gateways;
			remove_filter( 'woocommerce_is_checkout', $is_checkout_filter );
		};

		return [ $wc_stripe_ece_helper_mock, $teardown ];
	}

	/**
	 * Test should_show_express_checkout_button when the Stripe gateway is in the
	 * list of available gateways.
	 *
	 * @return void
	 */
	public function test_shows_ece_if_stripe_gateway_available(): void {
		[ $helper, $teardown ] = $this->set_up_stripe_gateway_availability_scenario();

		WC()->payment_gateways()->payment_gateways = [
			'stripe'        => new WC_Stripe_UPE_Payment_Gateway(),
			'stripe_alipay' => new WC_Stripe_UPE_Payment_Method_Alipay(),
		];

		try {
			$this->assertTrue( $helper->should_show_express_checkout_button() );
		} finally {
			$teardown();
		}
	}

	/**
	 * Test should_show_express_checkout_button when the Stripe gateway is missing
	 * from the list of available gateways.
	 *
	 * @return void
	 */
	public function test_hides_ece_if_stripe_gateway_unavailable(): void {
		[ $helper, $teardown ] = $this->set_up_stripe_gateway_availability_scenario();

		WC()->payment_gateways()->payment_gateways = [
			'stripe_alipay' => new WC_Stripe_UPE_Payment_Method_Alipay(),
		];

		try {
			$this->assertFalse( $helper->should_show_express_checkout_button() );
		} finally {
			$teardown();
		}
	}

	/**
	 * Test should_show_express_checkout_button, free trial logic.
	 *
	 * @return void
	 */
	public function test_shows_ece_if_free_trial_requires_shipping(): void {
		$this->set_up_shipping_methods();

		$mock_gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->getMock();

		$wc_stripe_ece_helper_mock = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->setConstructorArgs( [ $mock_gateway ] )
			->onlyMethods( [ 'is_product', 'get_product', 'allowed_items_in_cart', 'should_show_ece_on_cart_page', 'should_show_ece_on_checkout_page' ] )
			->getMock();

		$wc_stripe_ece_helper_mock->method( 'is_product' )->willReturn( true );
		$wc_stripe_ece_helper_mock->method( 'allowed_items_in_cart' )->willReturn( true );
		$wc_stripe_ece_helper_mock->method( 'should_show_ece_on_cart_page' )->willReturn( true );
		$wc_stripe_ece_helper_mock->method( 'should_show_ece_on_checkout_page' )->willReturn( true );
		$wc_stripe_ece_helper_mock->testmode = true;

		$is_checkout_filter = function () {
			return true;
		};
		add_filter( 'woocommerce_is_checkout', $is_checkout_filter );

		// Ensure that the 'stripe' gateway is available.
		$original_gateways                         = WC()->payment_gateways()->payment_gateways;
		WC()->payment_gateways()->payment_gateways = [
			'stripe' => new WC_Stripe_UPE_Payment_Gateway(),
		];

		update_option( 'woocommerce_calc_taxes', 'no' );

		// Should show for free virtual products.
		$virtual_product = WC_Helper_Product::create_simple_product();
		$virtual_product->set_virtual( true );
		$virtual_product->set_tax_status( 'none' );
		$virtual_product->set_price( 0 );
		$virtual_product->save();

		WC()->session->init();
		WC()->cart->empty_cart();

		WC()->cart->add_to_cart( $virtual_product->get_id(), 1 );
		$wc_stripe_ece_helper_mock
			->method( 'get_product' )
			->willReturn( $virtual_product );

		$this->assertTrue( $wc_stripe_ece_helper_mock->should_show_express_checkout_button() );

		// Should show for free product requiring shipping.
		$shippable_product = WC_Helper_Product::create_simple_product();
		$shippable_product->set_virtual( false );
		$shippable_product->set_tax_status( 'none' );
		$shippable_product->save();

		WC()->session->init();
		WC()->cart->empty_cart();

		WC()->cart->add_to_cart( $shippable_product->get_id(), 1 );
		$wc_stripe_ece_helper_mock
			->method( 'get_product' )
			->willReturn( $shippable_product );

		$this->assertTrue( $wc_stripe_ece_helper_mock->should_show_express_checkout_button() );

		// Restore original settings.
		WC()->cart->empty_cart();
		WC()->session->cleanup_sessions();
		WC()->payment_gateways()->payment_gateways = $original_gateways;
		remove_filter( 'woocommerce_is_checkout', $is_checkout_filter );

		update_option( 'woocommerce_calc_taxes', 'yes' );
	}

	/**
	 * Test for get_checkout_data().
	 *
	 * @return void
	 */
	public function test_get_checkout_data(): void {
		// Local setup
		update_option( 'woocommerce_checkout_phone_field', 'optional' );
		update_option( 'woocommerce_default_country', 'US' );
		update_option( 'woocommerce_currency', 'USD' );
		WC()->cart->empty_cart();

		$this->set_up_shipping_methods();

		$wc_stripe_ece_helper = new WC_Stripe_Express_Checkout_Helper();
		$checkout_data        = $wc_stripe_ece_helper->get_checkout_data();

		$this->assertNotEmpty( $checkout_data['url'] );
		$this->assertEquals( 'usd', $checkout_data['currency_code'] );
		$this->assertEquals( 'US', $checkout_data['country_code'] );
		$this->assertEquals( 'no', $checkout_data['needs_shipping'] );
		$this->assertFalse( $checkout_data['needs_payer_phone'] );
		$this->assertArrayHasKey( 'id', $checkout_data['default_shipping_option'] );
		$this->assertArrayHasKey( 'displayName', $checkout_data['default_shipping_option'] );
		$this->assertArrayHasKey( 'amount', $checkout_data['default_shipping_option'] );
		$this->assertArrayHasKey( 'display_prices_with_tax', $checkout_data );
	}

	/**
	 * Test that get_checkout_data() emits display_prices_with_tax based on the tax display setting.
	 *
	 * @param string $tax_display_cart Tax display cart option value.
	 * @param bool   $expected         Expected display_prices_with_tax value.
	 *
	 * @return void
	 *
	 * @dataProvider provide_test_get_checkout_data_display_prices_with_tax
	 */
	public function test_get_checkout_data_display_prices_with_tax( string $tax_display_cart, bool $expected ): void {
		update_option( 'woocommerce_tax_display_cart', $tax_display_cart );

		$wc_stripe_ece_helper = new WC_Stripe_Express_Checkout_Helper();
		$checkout_data        = $wc_stripe_ece_helper->get_checkout_data();

		$this->assertSame( $expected, $checkout_data['display_prices_with_tax'] );
	}

	/**
	 * Provider for test_get_checkout_data_display_prices_with_tax.
	 *
	 * @return array
	 */
	public function provide_test_get_checkout_data_display_prices_with_tax(): array {
		return [
			'prices displayed including tax' => [
				'tax display cart' => 'incl',
				'expected'         => true,
			],
			'prices displayed excluding tax' => [
				'tax display cart' => 'excl',
				'expected'         => false,
			],
		];
	}

	/**
	 * Test for get_checkout_data(), no shipping zones.
	 *
	 * This is in a separate test, to avoid problems with cached data.
	 *
	 * @return void
	 */
	public function test_get_checkout_data_no_shipping_zones(): void {
		// When no shipping zones are set up, the default shipping option should be empty.
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->getMock();

		$wc_stripe_ece_helper = new WC_Stripe_Express_Checkout_Helper();
		$checkout_data        = $wc_stripe_ece_helper->get_checkout_data();
		$this->assertEmpty( $checkout_data['default_shipping_option'] );
	}

	/**
	 * Test for is_authentication_required().
	 *
	 * @return void
	 */
	public function test_is_authentication_required(): void {
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->getMock();

		$wc_stripe_ece_helper_mock = $this->createPartialMock(
			WC_Stripe_Express_Checkout_Helper::class,
			[
				'is_account_creation_possible',
			],
			[ $gateway ]
		);
		$wc_stripe_ece_helper_mock->method( 'is_account_creation_possible' )
			->willReturnOnConsecutiveCalls( true, false );

		// Guest checkout is enabled.
		update_option( 'woocommerce_enable_guest_checkout', 'yes' );
		$this->assertFalse( $wc_stripe_ece_helper_mock->is_authentication_required() );

		// Guest checkout is disabled, and account creation is possible.
		update_option( 'woocommerce_enable_guest_checkout', 'no' );
		$this->assertFalse( $wc_stripe_ece_helper_mock->is_authentication_required() );

		// Guest checkout is disabled, and account creation is not possible.
		update_option( 'woocommerce_enable_guest_checkout', 'no' );
		$this->assertTrue( $wc_stripe_ece_helper_mock->is_authentication_required() );
	}

	/**
	 * Test for is_account_creation_possible().
	 *
	 * @return void
	 */
	public function test_is_account_creation_possible(): void {
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->getMock();

		$wc_stripe_ece_helper_mock = $this->createPartialMock(
			WC_Stripe_Express_Checkout_Helper::class,
			[
				'has_subscription_product',
			],
			[ $gateway ]
		);
		$wc_stripe_ece_helper_mock->method( 'has_subscription_product' )
			->willReturn( false );

		// Account creation on checkout is enabled.
		update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'yes' );
		$this->assertTrue( $wc_stripe_ece_helper_mock->is_account_creation_possible() );

		// Account creation on checkout is disabled.
		update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' );
		$this->assertFalse( $wc_stripe_ece_helper_mock->is_account_creation_possible() );

		// Account creation on checkout is enabled for subscriptions, but no subscription in cart.
		update_option( 'woocommerce_enable_signup_from_checkout_for_subscriptions', 'yes' );
		$this->assertFalse( $wc_stripe_ece_helper_mock->is_account_creation_possible() );

		//. Tests for when a subscription product is in the cart.
		$wc_stripe_ece_helper_mock2 = $this->createPartialMock(
			WC_Stripe_Express_Checkout_Helper::class,
			[
				'has_subscription_product',
			],
			[ $gateway ]
		);
		$wc_stripe_ece_helper_mock2->method( 'has_subscription_product' )
			->willReturn( true );

		// Account creation on checkout is disabled.
		update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' );
		update_option( 'woocommerce_enable_signup_from_checkout_for_subscriptions', 'no' );
		$this->assertFalse( $wc_stripe_ece_helper_mock2->is_account_creation_possible() );

		// Account creation on checkout is enabled for subscriptions, with subscription in cart.
		update_option( 'woocommerce_enable_signup_and_login_from_checkout', 'no' );
		update_option( 'woocommerce_enable_signup_from_checkout_for_subscriptions', 'yes' );
		$this->assertTrue( $wc_stripe_ece_helper_mock2->is_account_creation_possible() );
	}

	/**
	 * Test for `get_normalized_postal_code`.
	 *
	 * @param string $postal_code Postal code.
	 * @param string $country Country code.
	 * @param string $expected Expected normalized postal code.
	 * @return void
	 * @dataProvider provide_test_get_normalized_postal_code
	 */
	public function test_get_normalized_postal_code( $postal_code, $country, $expected ): void {
		$wc_stripe_ece_helper = new WC_Stripe_Express_Checkout_Helper();
		$this->assertEquals( $expected, $wc_stripe_ece_helper->get_normalized_postal_code( $postal_code, $country ) );
	}

	/**
	 * Provider for `test_get_normalized_postal_code`.
	 *
	 * @return array
	 */
	public function provide_test_get_normalized_postal_code(): array {
		return [
			'GB country'           => [
				'postal code' => 'SW1A 1AA',
				'country'     => 'GB',
				'expected'    => 'SW1A 1AA',
			],
			'GB country, redacted' => [
				'postal code' => 'SW1A',
				'country'     => 'GB',
				'expected'    => 'SW1A 000',
			],
			'CA country'           => [
				'postal code' => 'K1A   ',
				'country'     => 'CA',
				'expected'    => 'K1A000',
			],
			'US country'           => [
				'postal code' => '12345',
				'country'     => 'US',
				'expected'    => '12345',
			],
		];
	}

	/**
	 * Test for `get_payment_method_title_suffix`
	 *
	 * @return void
	 */
	public function test_get_payment_method_title_suffix(): void {
		$actual = WC_Stripe_Express_Checkout_Helper::get_payment_method_title_suffix();

		$this->assertEquals( ' (Stripe)', $actual );
	}

	/**
	 * Test is_express_checkout_context method.
	 *
	 * @return void
	 *
	 * @dataProvider provide_test_is_express_checkout_context
	 */
	public function test_is_express_checkout_context( $is_store_api, $has_express_header, $has_nonce_header, $nonce_valid, $expected ): void {
		$helper = $this->createPartialMock(
			WC_Stripe_Express_Checkout_Helper::class,
			[ 'is_request_to_store_api' ]
		);

		$helper->method( 'is_request_to_store_api' )
			->willReturn( $is_store_api );

		// Set up $_SERVER superglobal for headers
		$original_server = $_SERVER;

		if ( $has_express_header ) {
			$_SERVER['HTTP_X_WCSTRIPE_EXPRESS_CHECKOUT'] = 'true';
		} else {
			unset( $_SERVER['HTTP_X_WCSTRIPE_EXPRESS_CHECKOUT'] );
		}

		if ( $has_nonce_header ) {
			if ( $nonce_valid ) {
				$_SERVER['HTTP_X_WCSTRIPE_EXPRESS_CHECKOUT_NONCE'] = wp_create_nonce( 'wc_store_api_express_checkout' );
			} else {
				$_SERVER['HTTP_X_WCSTRIPE_EXPRESS_CHECKOUT_NONCE'] = 'invalid_nonce';
			}
		} else {
			unset( $_SERVER['HTTP_X_WCSTRIPE_EXPRESS_CHECKOUT_NONCE'] );
		}

		$result = $helper->is_express_checkout_context();
		$this->assertEquals( $expected, $result );

		// Restore original $_SERVER
		$_SERVER = $original_server;
	}

	/**
	 * Data provider for test_is_express_checkout_context.
	 *
	 * @return array
	 */
	public function provide_test_is_express_checkout_context(): array {
		return [
			'Not Store API request'                                  => [
				'is_store_api'       => false,
				'has_express_header' => true,
				'has_nonce_header'   => true,
				'nonce_valid'        => true,
				'expected'           => false,
			],
			'Store API request but no express checkout header'       => [
				'is_store_api'       => true,
				'has_express_header' => false,
				'has_nonce_header'   => true,
				'nonce_valid'        => true,
				'expected'           => false,
			],
			'Store API request but no nonce header'                  => [
				'is_store_api'       => true,
				'has_express_header' => true,
				'has_nonce_header'   => false,
				'nonce_valid'        => false,
				'expected'           => false,
			],
			'Store API request and express header but invalid nonce' => [
				'is_store_api'       => true,
				'has_express_header' => true,
				'has_nonce_header'   => true,
				'nonce_valid'        => false,
				'expected'           => false,
			],
			'All conditions met - valid express checkout context'    => [
				'is_store_api'       => true,
				'has_express_header' => true,
				'has_nonce_header'   => true,
				'nonce_valid'        => true,
				'expected'           => true,
			],
		];
	}

	/**
	 * Test is_request_to_store_api method.
	 *
	 * @return void
	 *
	 * @dataProvider provide_test_is_request_to_store_api
	 */
	public function test_is_request_to_store_api( $rest_route, $expected ): void {
		$helper = new WC_Stripe_Express_Checkout_Helper();

		// Set up global WP query vars
		$original_wp = $GLOBALS['wp'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['wp'] = (object) [
			'query_vars' => [
				'rest_route' => $rest_route,
			],
		];

		$result = $helper->is_request_to_store_api();
		$this->assertEquals( $expected, $result );

		// Restore original global
		if ( $original_wp ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$GLOBALS['wp'] = $original_wp;
		} else {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			unset( $GLOBALS['wp'] );
		}
	}

	/**
	 * Data provider for test_is_request_to_store_api.
	 *
	 * @return array
	 */
	public function provide_test_is_request_to_store_api(): array {
		return [
			'No rest_route set'        => [
				'rest_route' => '',
				'expected'   => false,
			],
			'Store API checkout route' => [
				'rest_route' => '/wc/store/v1/checkout',
				'expected'   => true,
			],
			'Store API cart route'     => [
				'rest_route' => '/wc/store/v1/cart',
				'expected'   => true,
			],
			'Store API cart sub-route' => [
				'rest_route' => '/wc/store/v1/cart/update-customer',
				'expected'   => true,
			],
			'Non-Store API route'      => [
				'rest_route' => '/wp/v2/posts',
				'expected'   => false,
			],
		];
	}

	/**
	 * Test for `get_stripe_currency_decimals`.
	 *
	 * @param string $currency Currency code.
	 * @param int    $expected Expected number of decimals.
	 * @return void
	 *
	 * @dataProvider provide_test_get_stripe_currency_decimals
	 */
	public function test_get_stripe_currency_decimals( $currency, $expected ): void {
		update_option( 'woocommerce_currency', $currency );

		$actual = WC_Stripe_Express_Checkout_Helper::get_stripe_currency_decimals();
		$this->assertEquals( $expected, $actual );
	}

	/**
	 * Provider for `test_get_stripe_currency_decimals`.
	 *
	 * @return array
	 */
	public function provide_test_get_stripe_currency_decimals(): array {
		return [
			// No decimal currencies - should return 0
			'Japanese Yen (no decimals)'      => [
				'currency' => 'JPY',
				'expected' => 0,
			],
			// Three decimal currencies - should return 3
			'Bahraini Dinar (three decimals)' => [
				'currency' => 'BHD',
				'expected' => 3,
			],
			// Default currencies - should return 2
			'US Dollar (default)'             => [
				'currency' => 'USD',
				'expected' => 2,
			],
			'Euro (default)'                  => [
				'currency' => 'EUR',
				'expected' => 2,
			],
		];
	}

	/**
	 * Tests for `get_booking_ids_from_cart`.
	 *
	 * @param array $cart_contents Cart contents.
	 * @param array $expected Expected booking IDs.
	 * @return void
	 *
	 * @dataProvider provide_test_get_booking_ids_from_cart
	 */
	public function test_get_booking_ids_from_cart( $cart_contents, $expected ): void {
		WC()->session->init();
		WC()->cart->empty_cart();

		WC()->cart->cart_contents = $cart_contents;

		$helper = new WC_Stripe_Express_Checkout_Helper();
		$actual = $helper->get_booking_ids_from_cart();

		// Clean up.
		WC()->session->cleanup_sessions();
		WC()->cart->empty_cart();

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Provider for `test_get_booking_ids_from_cart`.
	 *
	 * @return array
	 */
	public function provide_test_get_booking_ids_from_cart(): array {
		$product_1 = WC_Helper_Product::create_simple_product();
		$product_1->save();

		$product_2 = WC_Helper_Product::create_simple_product();
		$product_2->save();

		$product_3 = WC_Helper_Product::create_simple_product();
		$product_3->save();

		return [
			'no products'                                      => [
				'cart contents' => [],
				'expected'      => [],
			],
			'single product'                                   => [
				'cart contents' => [
					[
						'product_id' => $product_1->get_id(),
						'booking'    => [
							'_booking_id' => $product_1->get_id(),
						],
					],
				],
				'expected'      => [
					$product_1->get_id(),
				],
			],
			'multiple products'                                => [
				'cart contents' => [
					[
						'product_id' => $product_1->get_id(),
						'booking'    => [
							'_booking_id' => $product_1->get_id(),
						],
					],
					[
						'product_id' => $product_2->get_id(),
						'booking'    => [
							'_booking_id' => $product_2->get_id(),
						],
					],
				],
				'expected'      => [
					$product_1->get_id(),
					$product_2->get_id(),
				],
			],
			'multiple products, same ID'                       => [
				'cart contents' => [
					[
						'product_id' => $product_1->get_id(),
						'booking'    => [
							'_booking_id' => $product_1->get_id(),
						],
					],
					[
						'product_id' => $product_1->get_id(),
						'booking'    => [
							'_booking_id' => $product_1->get_id(),
						],
					],
				],
				'expected'      => [
					$product_1->get_id(),
				],
			],
			'mixed products (booking data not always present)' => [
				'cart contents' => [
					[
						'product_id' => $product_1->get_id(),
						'booking'    => [
							'_booking_id' => $product_1->get_id(),
						],
					],
					[
						'product_id' => $product_2->get_id(),
					],
					[
						'product_id' => $product_3->get_id(),
						'booking'    => [
							'_booking_id' => $product_3->get_id(),
						],
					],
				],
				'expected'      => [
					$product_1->get_id(),
					$product_3->get_id(),
				],
			],
		];
	}

	/**
	 * Test for has_free_trial().
	 *
	 * @param bool            $is_product Whether is product page.
	 * @param \WC_Order|null  $product Product on product page.
	 * @param int             $trial_length Trial length of the product.
	 * @param bool            $is_checkout Whether is checkout page.
	 * @param bool            $cart_contains_free_trial Whether cart contains a product with free trial.
	 * @param bool            $expected Expected result.
	 * @return void
	 * @dataProvider provide_test_has_free_trial
	 */
	public function test_has_free_trial( $is_product, $product, $trial_length, $is_checkout, $cart_contains_free_trial, $expected ) {
		$is_checkout_filter = function () use ( $is_checkout ) {
			return $is_checkout;
		};
		add_filter( 'woocommerce_is_checkout', $is_checkout_filter );

		WC_Subscriptions_Cart::set_cart_contains_free_trial( $cart_contains_free_trial );

		WC_Subscriptions_Product::set_is_subscription( true );

		WC_Subscriptions_Product::set_trial_length( $trial_length );

		$helper = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->onlyMethods( [ 'is_product', 'get_product' ] )
			->getMock();

		$helper->method( 'is_product' )
			->willReturn( $is_product );

		$helper->method( 'get_product' )
			->willReturn( $product );

		$actual = $helper->has_free_trial();

		remove_filter( 'woocommerce_is_checkout', $is_checkout_filter );
		WC_Subscriptions_Cart::set_cart_contains_free_trial( false );
		WC_Subscriptions_Product::set_is_subscription( false );
		WC_Subscriptions_Product::set_trial_length( 0 );

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Provider for `test_has_free_trial`.
	 *
	 * @return array
	 */
	public function provide_test_has_free_trial(): array {
		$subscription = new WC_Subscription();

		$subscription_with_trial = new WC_Subscription();
		$subscription_with_trial->update_meta_data( 'subscription_trial_length', 14 );
		$subscription_with_trial->save_meta_data();

		return [
			'product page, missing product'       => [
				'is_product'               => true,
				'product'                  => null,
				'trial length'             => 0,
				'is checkout'              => false,
				'cart contains free trial' => false,
				'expected'                 => false,
			],
			'product page, no free trial'         => [
				'is_product'               => true,
				'product'                  => $subscription,
				'trial length'             => 0,
				'is checkout'              => false,
				'cart contains free trial' => false,
				'expected'                 => false,
			],
			'product page, with free trial'       => [
				'is_product'               => true,
				'product'                  => $subscription_with_trial,
				'trial length'             => 14,
				'is checkout'              => false,
				'cart contains free trial' => false,
				'expected'                 => true,
			],
			'cart/checkout page, no free trial'   => [
				'is_product'               => false,
				'product'                  => $subscription,
				'trial length'             => 0,
				'is checkout'              => true,
				'cart contains free trial' => false,
				'expected'                 => false,
			],
			'cart/checkout page, with free trial' => [
				'is_product'               => false,
				'product'                  => $subscription_with_trial,
				'trial length'             => 14,
				'is checkout'              => true,
				'cart contains free trial' => true,
				'expected'                 => true,
			],
		];
	}

	/**
	 * Tests for `is_cart`.
	 *
	 * @return void
	 */
	public function test_is_cart(): void {
		add_filter( 'woocommerce_is_cart', '__return_true' );

		$helper = new WC_Stripe_Express_Checkout_Helper();

		$actual = $helper->is_cart();

		// Clean up.
		remove_filter( 'woocommerce_is_cart', '__return_true' );

		$this->assertTrue( $actual );

		$actual = $helper->is_cart();

		$this->assertFalse( $actual );
	}

	/**
	 * Tests for `is_product_available_for_purchase`.
	 *
	 * @param callable $get_product Function to get a product.
	 * @param bool     $expected    Expected availability.
	 * @return void
	 *
	 * @dataProvider provide_test_is_product_available_for_purchase
	 */
	public function test_is_product_available_for_purchase( callable $get_product, bool $expected ): void {
		// Unpublished products are purchasable by users who can edit them, so run as an
		// admin to prove the explicit status check is what rejects them.
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );

		$product = $get_product();

		$helper = new WC_Stripe_Express_Checkout_Helper();
		// There have been some changes to WC_Product->is_purchasable() between WooCommerce 11.1-11.4,
		// which directly impact the behaviour of the code under test. To pass across these versions, we need
		// to check whether our product is purchasable in addition to our expectation.
		$expected = $expected && $product->is_purchasable();

		$this->assertSame( $expected, $helper->is_product_available_for_purchase( $product ) );
	}

	/**
	 * Data provider for {@see test_is_product_available_for_purchase()}.
	 *
	 * @return array
	 */
	public function provide_test_is_product_available_for_purchase(): array {
		$test_cases = $this->get_product_availability_scenarios();
		return array_map(
			function ( $scenario ) {
				// Drop the product type from the data.
				return [ $scenario[0], $scenario[1] ];
			},
			$test_cases
		);
	}

	/**
	 * Test for `get_product` when called from a product page shortcode.
	 *
	 * @param callable $get_product Function to get a product.
	 * @param bool     $expect_product Whether to expect a product.
	 * @return void
	 * @dataProvider provide_test_shortcode_get_product_checks_product_availability
	 */
	public function test_shortcode_get_product_checks_product_availability( callable $get_product, bool $expect_product ): void {
		global $post, $wp_query;

		$initial_post     = $post;
		$initial_wp_query = $wp_query;

		try {
			$product    = $get_product();
			$product_id = $product->get_id();

			// Mock $post and $wp_query to simulate a product page shortcode on a non-product page.
			$post     = new WP_Post(
				(object) [
					'ID'           => 99999,
					'post_content' => sprintf( '[product_page id="%d"]', $product_id ),
				]
			);
			$wp_query = $this->getMockBuilder( WP_Query::class )
				->disableOriginalConstructor()
				->onlyMethods( [ 'is_singular' ] )
				->getMock();
			$wp_query->method( 'is_singular' )
				->willReturnCallback(
					function ( $post_types ) {
						// Ensure that we return false when we receive is_singular( [ 'product' ] ), which is what is_product() calls.
						if ( is_array( $post_types ) && in_array( 'product', $post_types ) && 1 === count( $post_types ) ) {
							return false;
						}
						return true;
					}
				);

			// There have been some changes to WC_Product->is_purchasable() between WooCommerce 11.1-11.4,
			// which directly impact the behaviour of the code under test. To pass across these versions, we need
			// to check whether our product is purchasable in addition to our expectation.
			$expect_product = $expect_product && $product->is_purchasable();

			$helper          = new WC_Stripe_Express_Checkout_Helper();
			$fetched_product = $helper->get_product();

			if ( ! $expect_product ) {
				$this->assertFalse( $fetched_product );
			} else {
				$this->assertInstanceOf( WC_Product::class, $fetched_product );
				$this->assertSame( $product->get_id(), $fetched_product->get_id() );
			}
		} finally {
			$post     = $initial_post;
			$wp_query = $initial_wp_query;
		}
	}

	/**
	 * Data provider for {@see test_shortcode_get_product_checks_product_availability()}.
	 *
	 * @return array
	 */
	public function provide_test_shortcode_get_product_checks_product_availability(): array {
		$test_cases = $this->get_product_availability_scenarios();
		return array_map(
			function ( $scenario ) {
				// Only simple products are supported by the product_page shortcode.
				return [ $scenario[0], $scenario[1] && 'simple' === $scenario[2] ];
			},
			$test_cases
		);
	}

	/**
	 * Helper function to provide product availability scenarios, which are returned as a nested array of callable functions.
	 *
	 * The outer array is keyed by product type (simple or variation).
	 * The inner array is keyed by product scenario (published, catalog-hidden, draft, pending, private, password-protected, no-price).
	 * The values are the callable functions that create the product along with whether the product is purchasable.
	 *
	 * @return array
	 */
	private function get_product_availability_scenarios(): array {
		// Use dynamic functions to ensure that the products are created while the test is running.
		$build_variation_and_parent = function (): array {
			$parent = WC_Helper_Product::create_variation_product();
			// WooCommerce defers syncing the parent's price until shutdown; without it the
			// parent has no price and is never purchasable.
			WC_Product_Variable::sync( $parent );
			$parent    = wc_get_product( $parent->get_id() );
			$variation = wc_get_product( $parent->get_children()[0] );

			return [ $parent, $variation ];
		};

		$published_simple_product = function () {
			return WC_Helper_Product::create_simple_product();
		};

		$published_simple_product_with_parent = function () {
			$parent_product = WC_Helper_Product::create_simple_product();
			$simple_product = WC_Helper_Product::create_simple_product();
			$simple_product->set_parent_id( $parent_product->get_id() );
			$simple_product->save();
			return $simple_product;
		};

		$published_simple_product_with_draft_parent = function () {
			$parent_product = WC_Helper_Product::create_simple_product();
			$parent_product->set_status( 'draft' );
			$parent_product->save();
			$simple_product = WC_Helper_Product::create_simple_product();
			$simple_product->set_parent_id( $parent_product->get_id() );
			$simple_product->save();

			return $simple_product;
		};

		// Note that this case forces the child product to be purchasable. WooCommerce treats any product with a
		// non-published parent as not purchasable, so we want to force it to be sellable so we can test
		// our code that checks the child product type.
		$sellable_simple_product_with_draft_parent = function () use ( $published_simple_product_with_draft_parent ) {
			$simple_product = $published_simple_product_with_draft_parent();

			add_filter(
				'woocommerce_is_purchasable',
				function ( $is_purchasable, $product ) use ( $simple_product ) {
					if ( $product->get_id() === $simple_product->get_id() ) {
						return true;
					}
					return $is_purchasable;
				},
				10,
				2
			);

			return $simple_product;
		};

		$catalog_hidden_simple_product = function () {
			$product = WC_Helper_Product::create_simple_product();
			$product->set_catalog_visibility( 'hidden' );
			$product->save();
			return $product;
		};

		$draft_simple_product = function () {
			$product = WC_Helper_Product::create_simple_product();
			$product->set_status( 'draft' );
			$product->save();
			return $product;
		};

		$pending_simple_product = function () {
			$product = WC_Helper_Product::create_simple_product();
			$product->set_status( 'pending' );
			$product->save();
			return $product;
		};

		$private_simple_product = function () {
			$product = WC_Helper_Product::create_simple_product();
			$product->set_status( 'private' );
			$product->save();
			return $product;
		};

		$password_protected_simple_product = function () {
			$product = WC_Helper_Product::create_simple_product();
			$product->set_post_password( 'secret' );
			$product->save();
			return $product;
		};

		$no_price_simple_product = function () {
			$product = WC_Helper_Product::create_simple_product();
			$product->set_regular_price( '' );
			$product->set_price( '' );
			$product->save();
			return $product;
		};

		$basic_variation = function () use ( $build_variation_and_parent ) {
			return $build_variation_and_parent()[1];
		};

		$private_variation = function () use ( $build_variation_and_parent ) {
			$product = $build_variation_and_parent()[1];
			$product->set_status( 'private' );
			$product->save();
			return $product;
		};

		$draft_variation = function () use ( $build_variation_and_parent ) {
			$product = $build_variation_and_parent()[1];
			$product->set_status( 'draft' );
			$product->save();
			return $product;
		};

		$variation_with_no_price = function () use ( $build_variation_and_parent ) {
			$variation = $build_variation_and_parent()[1];
			$variation->set_regular_price( '' );
			$variation->set_price( '' );
			$variation->save();
			return $variation;
		};

		$variation_with_draft_parent = function () use ( $build_variation_and_parent ) {
			[ $draft_variable, $variation ] = $build_variation_and_parent();
			$draft_variable->set_status( 'draft' );
			$draft_variable->save();
			return $variation;
		};

		$variation_with_password_protected_parent = function () use ( $build_variation_and_parent ) {
			[ $password_protected_variable, $variation ] = $build_variation_and_parent();
			$password_protected_variable->set_post_password( 'secret' );
			$password_protected_variable->save();
			return $variation;
		};

		return [
			'published simple product'                   => [ $published_simple_product, true, 'simple' ],
			'published simple product with parent'       => [ $published_simple_product_with_parent, true, 'simple' ],
			'published simple product with draft parent' => [ $published_simple_product_with_draft_parent, true, 'simple' ],
			'sellable simple product with draft parent'  => [ $sellable_simple_product_with_draft_parent, true, 'simple' ],
			'catalog-hidden simple product'              => [ $catalog_hidden_simple_product, true, 'simple' ],
			'draft simple product'                       => [ $draft_simple_product, false, 'simple' ],
			'pending simple product'                     => [ $pending_simple_product, false, 'simple' ],
			'private simple product'                     => [ $private_simple_product, false, 'simple' ],
			'password-protected simple product'          => [ $password_protected_simple_product, false, 'simple' ],
			'no-price simple product'                    => [ $no_price_simple_product, false, 'simple' ],
			'published variation'                        => [ $basic_variation, true, 'variation' ],
			'private variation'                          => [ $private_variation, false, 'variation' ],
			'draft variation'                            => [ $draft_variation, false, 'variation' ],
			'variation with no price'                    => [ $variation_with_no_price, false, 'variation' ],
			'variation with draft parent'                => [ $variation_with_draft_parent, false, 'variation' ],
			'variation with password-protected parent'   => [ $variation_with_password_protected_parent, false, 'variation' ],
		];
	}

	/**
	 * Tests for `get_button_locations`.
	 *
	 * @param string $express_checkout_type Express checkout type.
	 * @param array  $settings              Settings array.
	 * @param array  $expected              Expected locations.
	 * @return void
	 *
	 * @dataProvider provide_test_get_button_locations
	 */
	public function test_get_button_locations( string $express_checkout_type, array $settings = [], $expected = [] ): void {
		$helper                  = new WC_Stripe_Express_Checkout_Helper();
		$helper->stripe_settings = $settings;

		$actual = $helper->get_button_locations( $express_checkout_type );

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Without a type, the Apple Pay / Google Pay locations are returned,
	 * preserving the pre-unification no-argument behavior.
	 *
	 * @return void
	 */
	public function test_get_button_locations_defaults_to_apple_pay_google_pay(): void {
		$helper                  = new WC_Stripe_Express_Checkout_Helper();
		$helper->stripe_settings = [
			'express_checkout_button_locations' => [ 'product' ],
			'link_button_locations'             => [ 'checkout' ],
		];

		$this->assertSame( [ 'product' ], $helper->get_button_locations() );
	}

	/**
	 * Non-string entries are skipped and repeated locations deduplicated, so stored
	 * values with junk in them cannot fatal.
	 *
	 * @return void
	 */
	public function test_get_button_locations_skips_malformed_entries(): void {
		$helper                  = new WC_Stripe_Express_Checkout_Helper();
		$helper->stripe_settings = [
			'express_checkout_button_locations' => [ 'product', 'product', '', 5, [ 'cart' ] ],
		];

		$this->assertSame( [ 'product' ], $helper->get_button_locations( 'apple_pay_google_pay' ) );
	}

	/**
	 * A method whose option was never saved keeps the default placement, while one
	 * whose option is present but empty stays disabled everywhere, without affecting
	 * the other methods.
	 *
	 * @param array $settings Per-method location options.
	 * @param array $expected Expected locations per method.
	 * @return void
	 *
	 * @dataProvider provide_get_button_locations_partial_settings
	 */
	public function test_get_button_locations_with_partial_settings( array $settings, array $expected ): void {
		$helper                  = new WC_Stripe_Express_Checkout_Helper();
		$helper->stripe_settings = $settings;

		foreach ( $expected as $method => $locations ) {
			$this->assertSame( $locations, $helper->get_button_locations( $method ), $method );
		}
	}

	/**
	 * Provider for `test_get_button_locations_with_partial_settings`.
	 *
	 * @return array
	 */
	public function provide_get_button_locations_partial_settings(): array {
		return [
			'nothing saved: every method on the default locations'                     => [
				'settings' => [],
				'expected' => [
					'apple_pay_google_pay' => [ 'product', 'cart' ],
					'link'                 => [ 'product', 'cart' ],
					'amazon_pay'           => [ 'product', 'cart' ],
				],
			],
			'only Link saved: the other methods keep their defaults'                   => [
				'settings' => [ 'link_button_locations' => [ 'checkout' ] ],
				'expected' => [
					'apple_pay_google_pay' => [ 'product', 'cart' ],
					'link'                 => [ 'checkout' ],
					'amazon_pay'           => [ 'product', 'cart' ],
				],
			],
			'empty array disables only that method'                                    => [
				'settings' => [
					'express_checkout_button_locations' => [],
					'link_button_locations'             => [ 'cart' ],
				],
				'expected' => [
					'apple_pay_google_pay' => [],
					'link'                 => [ 'cart' ],
					'amazon_pay'           => [ 'product', 'cart' ],
				],
			],
			'empty string (WooCommerce emptied multiselect) disables only that method' => [
				'settings' => [
					'express_checkout_button_locations' => '',
					'amazon_pay_button_locations'       => '',
				],
				'expected' => [
					'apple_pay_google_pay' => [],
					'link'                 => [ 'product', 'cart' ],
					'amazon_pay'           => [],
				],
			],
		];
	}

	/**
	 * Provider for `test_get_button_locations`.
	 *
	 * @return array
	 */
	public function provide_test_get_button_locations(): array {
		$per_method = [
			'express_checkout_button_locations' => [ 'product', 'cart' ],
			'link_button_locations'             => [ 'product', 'cart', 'checkout' ],
			'amazon_pay_button_locations'       => [ 'product' ],
		];

		return [
			'all methods saved: apple_pay_google_pay locations'       => [
				'express checkout type' => 'apple_pay_google_pay',
				'settings'              => $per_method,
				'expected'              => [ 'product', 'cart' ],
			],
			'all methods saved: link locations'                       => [
				'express checkout type' => 'link',
				'settings'              => $per_method,
				'expected'              => [ 'product', 'cart', 'checkout' ],
			],
			'all methods saved: amazon_pay locations'                 => [
				'express checkout type' => 'amazon_pay',
				'settings'              => $per_method,
				'expected'              => [ 'product' ],
			],
			'express_checkout alias resolves to apple_pay_google_pay' => [
				'express checkout type' => 'express_checkout',
				'settings'              => $per_method,
				'expected'              => [ 'product', 'cart' ],
			],
			// Each method falls back to the default placement until its own option is saved.
			'apple pay / google pay, settings exists'                 => [
				'express checkout type' => 'apple_pay_google_pay',
				'settings'              => [ 'express_checkout_button_locations' => [ 'checkout', 'cart' ] ],
				'expected'              => [ 'checkout', 'cart' ],
			],
			'apple pay / google pay, settings exists, invalid array'  => [
				'express checkout type' => 'apple_pay_google_pay',
				'settings'              => [ 'express_checkout_button_locations' => 'invalid_value' ],
				'expected'              => [],
			],
			'apple pay / google pay, settings do not exist'           => [
				'express checkout type' => 'apple_pay_google_pay',
				'settings'              => [],
				'expected'              => [ 'product', 'cart' ],
			],
			'link, settings exists'                                   => [
				'express checkout type' => 'link',
				'settings'              => [ 'link_button_locations' => [ 'cart' ] ],
				'expected'              => [ 'cart' ],
			],
			'amazon pay, settings exists'                             => [
				'express checkout type' => 'amazon_pay',
				'settings'              => [ 'amazon_pay_button_locations' => [ 'checkout' ] ],
				'expected'              => [ 'checkout' ],
			],
			'link, settings do not exist'                             => [
				'express checkout type' => 'link',
				'settings'              => [],
				'expected'              => [ 'product', 'cart' ],
			],
		];
	}

	/**
	 * Test that OPC detection logic works correctly.
	 *
	 * @dataProvider provide_opc_detection_scenarios
	 *
	 * @param bool  $is_opc Whether the page is detected as One Page Checkout.
	 * @param array $button_locations Button location settings.
	 * @param bool  $expected Expected result for should_show_express_checkout_button.
	 *
	 * @return void
	 */
	public function test_opc_detection_logic( $is_opc, $button_locations, $expected ): void {
		$stripe_settings                                      = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['express_checkout_button_locations'] = $button_locations;
		$stripe_settings['amazon_pay_button_locations']       = $button_locations;
		$stripe_settings['link_button_locations']             = $button_locations;
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->getMock();

		$wc_stripe_ece_helper_mock = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->setConstructorArgs( [ $gateway ] )
			->onlyMethods( [ 'is_one_page_checkout', 'is_product', 'is_checkout', 'allowed_items_in_cart', 'get_product' ] )
			->getMock();

		// Create a mock product.
		$product         = WC_Helper_Product::create_simple_product();
		$is_product_page = $is_opc || in_array( 'product', $button_locations, true );

		// Mock the methods.
		$wc_stripe_ece_helper_mock->method( 'is_one_page_checkout' )->willReturn( $is_opc );
		$wc_stripe_ece_helper_mock->method( 'is_product' )->willReturn( $is_product_page );
		$wc_stripe_ece_helper_mock->method( 'is_checkout' )->willReturn( false );
		$wc_stripe_ece_helper_mock->method( 'allowed_items_in_cart' )->willReturn( true );
		$wc_stripe_ece_helper_mock->method( 'get_product' )->willReturn( $is_product_page ? $product : false );

		// Manually set the properties that would be set in the constructor.
		$wc_stripe_ece_helper_mock->stripe_settings = $stripe_settings;
		$wc_stripe_ece_helper_mock->testmode        = true;

		// Ensure that the 'stripe' gateway is available.
		$original_gateways                         = WC()->payment_gateways()->payment_gateways;
		WC()->payment_gateways()->payment_gateways = [
			'stripe' => new WC_Stripe_UPE_Payment_Gateway(),
		];

		// Test the actual OPC logic in should_show_express_checkout_button.
		$result = $wc_stripe_ece_helper_mock->should_show_express_checkout_button();

		$this->assertEquals( $expected, $result );

		// Restore original gateways.
		WC()->payment_gateways()->payment_gateways = $original_gateways;
	}

	/**
	 * Data provider for OPC detection scenarios.
	 *
	 * @return array
	 */
	public function provide_opc_detection_scenarios(): array {
		return [
			'OPC with checkout enabled'     => [ true, [ 'checkout' ], true ],
			'Non-OPC with checkout enabled' => [ false, [ 'checkout' ], true ],
			'OPC with checkout disabled'    => [ true, [ 'product' ], false ],
			'OPC with both enabled'         => [ true, [ 'checkout', 'product' ], true ],
		];
	}

	/**
	 * Test that the express checkout button is shown or hidden when Amazon Pay is the only enabled method.
	 *
	 * @param bool   $taxes_enabled Whether taxes are enabled.
	 * @param string $tax_based_on  The tax based on option.
	 * @param bool   $expected      Expected result.
	 * @return void
	 * @dataProvider provide_test_should_show_express_checkout_button_with_amazon_pay_only
	 */
	public function test_should_show_express_checkout_button_with_amazon_pay_only( bool $taxes_enabled, string $tax_based_on, bool $expected ): void {
		update_option( 'woocommerce_calc_taxes', $taxes_enabled ? 'yes' : 'no' );
		update_option( 'woocommerce_tax_based_on', $tax_based_on );

		$helper = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->onlyMethods( [ 'is_amazon_pay_enabled', 'is_apple_google_pay_enabled', 'is_link_enabled' ] )
			->getMock();

		$helper->method( 'is_amazon_pay_enabled' )->willReturn( true );
		$helper->method( 'is_apple_google_pay_enabled' )->willReturn( false );
		$helper->method( 'is_link_enabled' )->willReturn( false );
		$helper->testmode = true;

		$original_gateways                         = WC()->payment_gateways()->payment_gateways;
		WC()->payment_gateways()->payment_gateways = [
			'stripe' => new WC_Stripe_UPE_Payment_Gateway(),
		];

		$result = $helper->should_show_express_checkout_button();

		// Restore original gateways.
		WC()->payment_gateways()->payment_gateways = $original_gateways;

		$this->assertEquals( $expected, $result );
	}

	/**
	 * Verify `should_show_express_checkout_button()` only evaluates its guards once per
	 * action context within a single request, regardless of how many times callers ask.
	 *
	 * @return void
	 */
	public function test_should_show_express_checkout_button_memoizes_within_request() {
		$helper = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->onlyMethods( [ 'compute_should_show_express_checkout_button' ] )
			->getMock();

		// The wrapped compute must run exactly once even though the outer method is
		// invoked twice — proves the memoization wrapper is hit on the second call.
		$helper->expects( $this->once() )
			->method( 'compute_should_show_express_checkout_button' )
			->willReturn( true );

		$first  = $helper->should_show_express_checkout_button();
		$second = $helper->should_show_express_checkout_button();

		$this->assertTrue( $first );
		$this->assertTrue( $second );
	}

	/**
	 * Verify the cache is keyed by `woocommerce_after_add_to_cart_form` action context.
	 * The OPC-product branch of `compute_should_show_express_checkout_button()` reads
	 * `doing_action()`, so callers inside vs. outside the action must each get their own
	 * computed answer.
	 *
	 * @return void
	 */
	public function test_should_show_express_checkout_button_cache_is_action_keyed() {
		$helper = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->onlyMethods( [ 'compute_should_show_express_checkout_button' ] )
			->getMock();

		// Two distinct action contexts → two compute invocations expected (one per key).
		$helper->expects( $this->exactly( 2 ) )
			->method( 'compute_should_show_express_checkout_button' )
			->willReturn( true );

		// Outside the action.
		$helper->should_show_express_checkout_button();

		// Inside the action.
		global $wp_current_filter;
		$wp_current_filter[] = 'woocommerce_after_add_to_cart_form';
		try {
			$helper->should_show_express_checkout_button();
		} finally {
			array_pop( $wp_current_filter );
		}
	}

	/**
	 * Data provider for {@see test_should_show_express_checkout_button_with_amazon_pay_only()}.
	 *
	 * @return array
	 */
	public function provide_test_should_show_express_checkout_button_with_amazon_pay_only(): array {
		return [
			'taxes enabled, billing address'   => [ true, 'billing', false ],
			'taxes disabled, billing address'  => [ false, 'billing', true ],
			'taxes enabled, shipping address'  => [ true, 'shipping', true ],
			'taxes disabled, shipping address' => [ false, 'shipping', true ],
		];
	}

	/**
	 * Data provider for {@see test_amazon_pay_is_available()}.
	 *
	 * @return array
	 */
	public function provide_test_amazon_pay_is_available(): array {
		return [
			'payment method enabled, US account, USD currency'  => [ true, 'US', 'USD', true ],
			'payment method disabled, US account, USD currency' => [ false, 'US', 'USD', false ],
			'payment method enabled, US account, EUR currency'  => [ true, 'US', 'EUR', false ],
			'payment method enabled, AT account, EUR currency'  => [ true, 'AT', 'EUR', true ],
			'payment method disabled, AT account, EUR currency' => [ false, 'AT', 'EUR', false ],
			'payment method enabled, AT account, USD currency'  => [ true, 'AT', 'USD', true ],
			'payment method enabled, BE account, CAD currency'  => [ true, 'BE', 'CAD', false ],
			'payment method enabled, CA account, USD currency'  => [ true, 'CA', 'USD', false ],
			'payment method enabled, DE account, HKD currency'  => [ true, 'DE', 'HKD', true ],
			'payment method enabled, HU account, HUF currency'  => [ true, 'HU', 'HUF', false ],
			'payment method enabled, IE account, ZAR currency'  => [ true, 'IE', 'ZAR', true ],
			'payment method enabled, IT account, JPY currency'  => [ true, 'IT', 'JPY', true ],
			'payment method enabled, LU account, EUR currency'  => [ true, 'LU', 'EUR', true ],
			'payment method enabled, NL account, EUR currency'  => [ true, 'NL', 'EUR', true ],
			'payment method enabled, PT account, EUR currency'  => [ true, 'PT', 'EUR', true ],
			'payment method enabled, ES account, EUR currency'  => [ true, 'ES', 'EUR', true ],
			'payment method enabled, SE account, EUR currency'  => [ true, 'SE', 'EUR', true ],
		];
	}

	/**
	 * Test the `is_amazon_pay_enabled()` method.
	 *
	 * @param bool   $payment_method_enabled Whether the payment method is enabled.
	 * @param string $account_country        The country code for the Stripe account.
	 * @param string $currency               The currency of the store.
	 * @param bool   $expected_availability  The expected availability.
	 * @dataProvider provide_test_amazon_pay_is_available
	 */
	public function test_amazon_pay_is_available(
		bool $payment_method_enabled,
		string $account_country,
		string $currency,
		bool $expected_availability
	): void {
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_upe_enabled_payment_method_ids' ] )
			->getMock();

		$payment_method_ids = [ \WC_Stripe_Payment_Methods::CARD, \WC_Stripe_Payment_Methods::KLARNA ];
		if ( $payment_method_enabled ) {
			$payment_method_ids[] = \WC_Stripe_Payment_Methods::AMAZON_PAY;
		}
		$gateway->method( 'get_upe_enabled_payment_method_ids' )
			->willReturn( $payment_method_ids );

		$inject_gateway = \Closure::bind(
			function ( $gateway ) {
				$this->stripe_gateway = $gateway;
			},
			\WC_Stripe::get_instance(),
			\WC_Stripe::class
		);
		$inject_gateway( $gateway );

		$mock_helper = $this->getMockBuilder( \WC_Stripe_Express_Checkout_Helper::class )
			->onlyMethods( [ 'is_product', 'is_checkout', 'is_cart' ] )
			->getMock();

		$mock_helper->method( 'is_product' )->willReturn( false );
		$mock_helper->method( 'is_checkout' )->willReturn( false );
		$mock_helper->method( 'is_cart' )->willReturn( false );

		$mock_account = $this->createMock( \WC_Stripe_Account::class );
		$mock_account->method( 'get_account_country' )
			->willReturn( $account_country );

		$stripe_instance          = \WC_Stripe::get_instance();
		$initial_account          = $stripe_instance->account;
		$stripe_instance->account = $mock_account;

		$currency_filter = function () use ( $currency ) {
			return $currency;
		};
		add_filter( 'woocommerce_currency', $currency_filter );

		$result = $mock_helper->is_amazon_pay_enabled();

		// Reset account and filters before asserting.
		$stripe_instance->account = $initial_account;
		remove_filter( 'woocommerce_currency', $currency_filter );
		$inject_gateway( null );

		if ( $expected_availability ) {
			$this->assertTrue( $result, 'Amazon Pay should be enabled' );
		} else {
			$this->assertFalse( $result, 'Amazon Pay should be disabled' );
		}
	}

	/**
	 * Test is_normalized_state method.
	 *
	 * @param string $state State value.
	 * @param string $country Country code.
	 * @param bool   $expected Expected result.
	 * @return void
	 * @dataProvider provide_test_is_normalized_state
	 */
	public function test_is_normalized_state( string $state, string $country, bool $expected ): void {
		$wc_stripe_ece_helper = new WC_Stripe_Express_Checkout_Helper();
		$this->assertEquals( $expected, $wc_stripe_ece_helper->is_normalized_state( $state, $country ) );
	}

	/**
	 * Provider for `test_is_normalized_state`.
	 *
	 * @return array
	 */
	public function provide_test_is_normalized_state(): array {
		return [
			'US state code CA is normalized'                           => [
				'state'    => 'CA',
				'country'  => 'US',
				'expected' => true,
			],
			'US state full name California is not normalized'          => [
				'state'    => 'California',
				'country'  => 'US',
				'expected' => false,
			],
			'AU state code NSW is normalized'                          => [
				'state'    => 'NSW',
				'country'  => 'AU',
				'expected' => true,
			],
			'AU state full name New South Wales is not normalized'     => [
				'state'    => 'New South Wales',
				'country'  => 'AU',
				'expected' => false,
			],
			'CA province code BC is normalized'                        => [
				'state'    => 'BC',
				'country'  => 'CA',
				'expected' => true,
			],
			'CA province full name British Columbia is not normalized' => [
				'state'    => 'British Columbia',
				'country'  => 'CA',
				'expected' => false,
			],
			'Empty state returns false'                                => [
				'state'    => '',
				'country'  => 'US',
				'expected' => false,
			],
			'Country without states returns false'                     => [
				'state'    => 'SomeState',
				'country'  => 'DE',
				'expected' => false,
			],
		];
	}

	/**
	 * Test get_normalized_state_from_pr_states method.
	 *
	 * This test ensures that the Payment Request API state mapping file is loaded correctly
	 * and state normalization works as expected.
	 *
	 * @param string $state State value from Payment Request API.
	 * @param string $country Country code.
	 * @param string $expected Expected normalized state code.
	 * @return void
	 * @dataProvider provide_test_get_normalized_state_from_pr_states
	 */
	public function test_get_normalized_state_from_pr_states( string $state, string $country, string $expected ): void {
		$wc_stripe_ece_helper = new WC_Stripe_Express_Checkout_Helper();
		$this->assertEquals( $expected, $wc_stripe_ece_helper->get_normalized_state_from_pr_states( $state, $country ) );
	}

	/**
	 * Provider for `test_get_normalized_state_from_pr_states`.
	 *
	 * @return array
	 */
	public function provide_test_get_normalized_state_from_pr_states(): array {
		return [
			'US state California normalizes to CA'                          => [
				'state'    => 'California',
				'country'  => 'US',
				'expected' => 'CA',
			],
			'US state New York normalizes to NY'                            => [
				'state'    => 'New York',
				'country'  => 'US',
				'expected' => 'NY',
			],
			'US state code CA stays CA'                                     => [
				'state'    => 'CA',
				'country'  => 'US',
				'expected' => 'CA',
			],
			'AU state New South Wales normalizes to NSW'                    => [
				'state'    => 'New South Wales',
				'country'  => 'AU',
				'expected' => 'NSW',
			],
			'AU state Queensland normalizes to QLD'                         => [
				'state'    => 'Queensland',
				'country'  => 'AU',
				'expected' => 'QLD',
			],
			'CA province British Columbia normalizes to BC'                 => [
				'state'    => 'British Columbia',
				'country'  => 'CA',
				'expected' => 'BC',
			],
			'CA province French name Colombie-Britannique normalizes to BC' => [
				'state'    => 'Colombie-Britannique',
				'country'  => 'CA',
				'expected' => 'BC',
			],
			'BR state São Paulo normalizes to SP'                           => [
				'state'    => 'São Paulo',
				'country'  => 'BR',
				'expected' => 'SP',
			],
			'Unknown state returns original value'                          => [
				'state'    => 'UnknownState',
				'country'  => 'US',
				'expected' => 'UnknownState',
			],
			'Country without PR states returns original value'              => [
				'state'    => 'SomeState',
				'country'  => 'DE',
				'expected' => 'SomeState',
			],
			'Case insensitive matching for US state'                        => [
				'state'    => 'california',
				'country'  => 'US',
				'expected' => 'CA',
			],
			'Case insensitive matching for AU state'                        => [
				'state'    => 'new south wales',
				'country'  => 'AU',
				'expected' => 'NSW',
			],
			'ES Basque name Gipuzkoa normalizes to SS'                      => [
				'state'    => 'Gipuzkoa',
				'country'  => 'ES',
				'expected' => 'SS',
			],
			'ES Castilian name Guipúzcoa normalizes to SS'                  => [
				'state'    => 'Guipúzcoa',
				'country'  => 'ES',
				'expected' => 'SS',
			],
			'ES Basque name Bizkaia normalizes to BI'                       => [
				'state'    => 'Bizkaia',
				'country'  => 'ES',
				'expected' => 'BI',
			],
			'ES Basque name Araba normalizes to VI'                         => [
				'state'    => 'Araba',
				'country'  => 'ES',
				'expected' => 'VI',
			],
			'ES Basque name Nafarroa normalizes to NA'                      => [
				'state'    => 'Nafarroa',
				'country'  => 'ES',
				'expected' => 'NA',
			],
			'ES case insensitive Basque name GIPUZKOA normalizes to SS'     => [
				'state'    => 'GIPUZKOA',
				'country'  => 'ES',
				'expected' => 'SS',
			],
			'ES Catalan name Alacant normalizes to A'                       => [
				'state'    => 'Alacant',
				'country'  => 'ES',
				'expected' => 'A',
			],
			'ES Catalan name Castelló normalizes to CS'                     => [
				'state'    => 'Castelló',
				'country'  => 'ES',
				'expected' => 'CS',
			],
			'ES Catalan name València normalizes to V'                      => [
				'state'    => 'València',
				'country'  => 'ES',
				'expected' => 'V',
			],
			'ES Catalan name Illes Balears normalizes to PM'                => [
				'state'    => 'Illes Balears',
				'country'  => 'ES',
				'expected' => 'PM',
			],
			'ES Castilian alt Orense normalizes to OR'                      => [
				'state'    => 'Orense',
				'country'  => 'ES',
				'expected' => 'OR',
			],
			'ES Castilian alt La Coruña normalizes to C'                    => [
				'state'    => 'La Coruña',
				'country'  => 'ES',
				'expected' => 'C',
			],
			'ES Castilian alt Lérida normalizes to L'                       => [
				'state'    => 'Lérida',
				'country'  => 'ES',
				'expected' => 'L',
			],
			'ES Castilian alt Gerona normalizes to GI'                      => [
				'state'    => 'Gerona',
				'country'  => 'ES',
				'expected' => 'GI',
			],
			'ES Aragonese name Osca normalizes to HU'                       => [
				'state'    => 'Osca',
				'country'  => 'ES',
				'expected' => 'HU',
			],
			'ES case insensitive BIZKAIA normalizes to BI'                  => [
				'state'    => 'BIZKAIA',
				'country'  => 'ES',
				'expected' => 'BI',
			],
			'IT straight apostrophe L\'Aquila normalizes to AQ'             => [
				'state'    => "L'Aquila",
				'country'  => 'IT',
				'expected' => 'AQ',
			],
			'IT curly apostrophe L’Aquila normalizes to AQ'                 => [
				'state'    => "L\u{2019}Aquila",
				'country'  => 'IT',
				'expected' => 'AQ',
			],
		];
	}

	/**
	 * Test get_normalized_state method.
	 *
	 * This is the main state normalization method that combines PR states and WC states lookup.
	 *
	 * @param string $state State value.
	 * @param string $country Country code.
	 * @param string $expected Expected normalized state code.
	 * @return void
	 * @dataProvider provide_test_get_normalized_state
	 */
	public function test_get_normalized_state( string $state, string $country, string $expected ): void {
		$wc_stripe_ece_helper = new WC_Stripe_Express_Checkout_Helper();
		$this->assertEquals( $expected, $wc_stripe_ece_helper->get_normalized_state( $state, $country ) );
	}

	/**
	 * Provider for `test_get_normalized_state`.
	 *
	 * @return array
	 */
	public function provide_test_get_normalized_state(): array {
		return [
			'Already normalized US state code stays unchanged' => [
				'state'    => 'CA',
				'country'  => 'US',
				'expected' => 'CA',
			],
			'US state full name normalizes to code'            => [
				'state'    => 'California',
				'country'  => 'US',
				'expected' => 'CA',
			],
			'Empty state returns empty'                        => [
				'state'    => '',
				'country'  => 'US',
				'expected' => '',
			],
			'AU state full name normalizes to code'            => [
				'state'    => 'New South Wales',
				'country'  => 'AU',
				'expected' => 'NSW',
			],
			'CA province full name normalizes to code'         => [
				'state'    => 'British Columbia',
				'country'  => 'CA',
				'expected' => 'BC',
			],
			'Unknown state returns original value'             => [
				'state'    => 'UnknownState',
				'country'  => 'US',
				'expected' => 'UnknownState',
			],
		];
	}

	/**
	 * Bulgarian provinces from Apple Pay and Google Pay normalize to WooCommerce codes.
	 *
	 * The wallets send the province as free text in Bulgarian or English, and the translated WooCommerce
	 * state names cannot be relied on to match it.
	 *
	 * @param string $state    State value from the wallet.
	 * @param string $expected Expected WooCommerce state code.
	 * @return void
	 * @dataProvider provide_bulgarian_wallet_states
	 */
	public function test_get_normalized_state_maps_bulgarian_provinces( string $state, string $expected ): void {
		$wc_stripe_ece_helper = new WC_Stripe_Express_Checkout_Helper();
		$this->assertSame( $expected, $wc_stripe_ece_helper->get_normalized_state( $state, 'BG' ) );
	}

	/**
	 * Provider for `test_get_normalized_state_maps_bulgarian_provinces`.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function provide_bulgarian_wallet_states(): array {
		return [
			'Sofia City in Bulgarian capitals'    => [ 'СОФИЯ', 'BG-22' ],
			'Sofia City in Bulgarian'             => [ 'София', 'BG-22' ],
			'Sofia City with the city suffix'     => [ 'София-град', 'BG-22' ],
			'Sofia City as English province name' => [ 'Sofia City Province', 'BG-22' ],
			'Sofia Province in Bulgarian'         => [ 'Софийска област', 'BG-23' ],
			'Sofia Province in English'           => [ 'Sofia Province', 'BG-23' ],
			'Plovdiv in Bulgarian'                => [ 'Пловдив', 'BG-16' ],
			'Plovdiv as English province name'    => [ 'Plovdiv Province', 'BG-16' ],
			'Veliko Tarnovo in Bulgarian'         => [ 'Велико Търново', 'BG-04' ],
			'Yambol in English'                   => [ 'Yambol', 'BG-28' ],
			'Already normalized code'             => [ 'BG-03', 'BG-03' ],
			'Unknown value is returned unchanged' => [ 'Unknown Province', 'Unknown Province' ],
		];
	}

	/**
	 * Every WooCommerce state code for Bulgaria has a wallet mapping.
	 *
	 * @return void
	 */
	public function test_bulgarian_express_checkout_states_cover_woocommerce_states(): void {
		$wc_state_codes      = array_keys( WC()->countries->get_states( 'BG' ) );
		$express_state_codes = array_keys( WC_Stripe_Express_Checkout_Button_States::STATES['BG'] );

		sort( $wc_state_codes );
		sort( $express_state_codes );

		$this->assertSame( $wc_state_codes, $express_state_codes );
	}

	/**
	 * Billing and shipping addresses with Bulgarian provinces are normalized before Store API validation.
	 *
	 * @return void
	 */
	public function test_normalize_state_with_bulgarian_address_data(): void {
		$wc_stripe_ece_helper = new WC_Stripe_Express_Checkout_Helper();

		$result = $wc_stripe_ece_helper->normalize_state(
			[
				'billing_address'  => [
					'country' => 'BG',
					'state'   => 'СОФИЯ',
				],
				'shipping_address' => [
					'country' => 'BG',
					'state'   => 'Varna Province',
				],
			]
		);

		$this->assertSame( 'BG-22', $result['billing_address']['state'] );
		$this->assertSame( 'BG-03', $result['shipping_address']['state'] );
	}

	/**
	 * Test normalize_state method with address data.
	 *
	 * This tests the full normalization flow with billing and shipping addresses.
	 *
	 * @return void
	 */
	public function test_normalize_state_with_address_data(): void {
		$wc_stripe_ece_helper = new WC_Stripe_Express_Checkout_Helper();

		$data = [
			'billing_address'  => [
				'country' => 'US',
				'state'   => 'California',
			],
			'shipping_address' => [
				'country' => 'AU',
				'state'   => 'New South Wales',
			],
		];

		$result = $wc_stripe_ece_helper->normalize_state( $data );

		$this->assertEquals( 'CA', $result['billing_address']['state'] );
		$this->assertEquals( 'NSW', $result['shipping_address']['state'] );
	}

	/**
	 * Test that maybe_restore_recurring_chosen_shipping_methods() skips free-trial recurring
	 * carts and only restores shipping methods for non-free-trial recurring carts in a mixed cart.
	 *
	 * Covers the early-return branch at the top of the recurring-cart loop:
	 * when recurring_cart_contains_free_trial() returns true, shipping restoration is skipped
	 * via `continue` for that cart, but still runs for carts without a free trial.
	 *
	 * @return void
	 */
	public function test_maybe_restore_recurring_chosen_shipping_methods_skips_free_trial_cart(): void {
		// Create a free-trial subscription product and a regular (non-subscription) product.
		$free_trial_product = WC_Helper_Product::create_simple_product();
		$free_trial_product->save();

		$regular_product = WC_Helper_Product::create_simple_product();
		$regular_product->save();

		// Make only the free-trial product a subscription and give it a trial period.
		// The regular product is not in the list, so is_subscription() returns false for it,
		// which causes recurring_cart_contains_free_trial() to return false for that cart.
		WC_Subscriptions_Product::set_subscription_product_ids( [ $free_trial_product->get_id() ] );
		WC_Subscriptions_Product::set_is_subscription( false );
		WC_Subscriptions_Product::set_trial_length( 7 );

		// Build a recurring cart whose single item is a subscription with a free trial.
		// get_shipping_packages() must never be called — the loop continues past this cart.
		$free_trial_recurring_cart = $this->getMockBuilder( WC_Cart::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_cart', 'get_shipping_packages' ] )
			->getMock();
		$free_trial_recurring_cart->method( 'get_cart' )->willReturn(
			[
				[ 'data' => $free_trial_product ],
			]
		);
		$free_trial_recurring_cart->expects( $this->never() )->method( 'get_shipping_packages' );

		// Build a recurring cart whose single item is a regular product (no trial).
		// get_shipping_packages() is called once, returning one package at index 0.
		$no_trial_recurring_cart = $this->getMockBuilder( WC_Cart::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_cart', 'get_shipping_packages' ] )
			->getMock();
		$no_trial_recurring_cart->method( 'get_cart' )->willReturn(
			[
				[ 'data' => $regular_product ],
			]
		);
		$no_trial_recurring_cart->method( 'get_shipping_packages' )->willReturn( [ [] ] );

		// Inject both recurring carts and initialise the session.
		WC()->session->init();
		WC()->session->set( 'chosen_shipping_methods', [] );
		WC()->cart->recurring_carts = [
			'sub_freetrial' => $free_trial_recurring_cart,
			'sub_no_trial'  => $no_trial_recurring_cart,
		];

		// Tell WC_Subscriptions_Cart that the overall cart contains a free trial.
		WC_Subscriptions_Cart::set_cart_contains_free_trial( true );

		$helper = new WC_Stripe_Express_Checkout_Helper();

		// cart_contains_free_trial() must return true for the mixed cart.
		$cart_contains_free_trial = new ReflectionMethod( WC_Stripe_Express_Checkout_Helper::class, 'cart_contains_free_trial' );
		$cart_contains_free_trial->setAccessible( true );
		$this->assertTrue( $cart_contains_free_trial->invoke( $helper ) );

		// Previous shipping methods were recorded for both recurring cart keys.
		$previous_chosen_methods = [
			'sub_freetrial' => 'flat_rate:1',
			'sub_no_trial'  => 'flat_rate:1',
		];

		$helper->maybe_restore_recurring_chosen_shipping_methods( $previous_chosen_methods );

		$chosen = WC()->session->get( 'chosen_shipping_methods', [] );

		// The non-free-trial cart's shipping method must be restored.
		$this->assertArrayHasKey( 'sub_no_trial', $chosen, 'Shipping method must be restored for the non-free-trial recurring cart.' );
		$this->assertSame( 'flat_rate:1', $chosen['sub_no_trial'] );

		// The free-trial cart's shipping method must NOT be restored.
		$this->assertArrayNotHasKey( 'sub_freetrial', $chosen, 'Shipping method must not be restored for the free-trial recurring cart.' );

		// Clean up.
		WC()->cart->recurring_carts = [];
		WC()->session->set( 'chosen_shipping_methods', [] );
		WC_Subscriptions_Cart::set_cart_contains_free_trial( false );
		WC_Subscriptions_Product::set_subscription_product_ids( [] );
		WC_Subscriptions_Product::set_is_subscription( false );
		WC_Subscriptions_Product::set_trial_length( 0 );
	}

	/**
	 * Test normalize_state method when states are already normalized.
	 *
	 * @return void
	 */
	public function test_normalize_state_with_already_normalized_states(): void {
		$wc_stripe_ece_helper = new WC_Stripe_Express_Checkout_Helper();

		$data = [
			'billing_address'  => [
				'country' => 'US',
				'state'   => 'CA',
			],
			'shipping_address' => [
				'country' => 'AU',
				'state'   => 'NSW',
			],
		];

		$result = $wc_stripe_ece_helper->normalize_state( $data );

		$this->assertEquals( 'CA', $result['billing_address']['state'] );
		$this->assertEquals( 'NSW', $result['shipping_address']['state'] );
	}

	/**
	 * Tests for `get_link_button_height`.
	 *
	 * @param array  $settings Settings array.
	 * @param string $expected Expected height.
	 * @return void
	 *
	 * @dataProvider provide_test_get_link_button_height
	 */
	public function test_get_link_button_height( array $settings, string $expected ): void {
		$helper                  = new WC_Stripe_Express_Checkout_Helper();
		$helper->stripe_settings = $settings;

		$actual = $helper->get_link_button_height();

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Provider for `test_get_link_button_height`.
	 *
	 * @return array
	 */
	public function provide_test_get_link_button_height(): array {
		// Link shares the single express checkout button size.
		return [
			'small'                          => [
				'settings' => [ 'express_checkout_button_size' => 'small' ],
				'expected' => '40',
			],
			'default'                        => [
				'settings' => [ 'express_checkout_button_size' => 'default' ],
				'expected' => '48',
			],
			'large'                          => [
				'settings' => [ 'express_checkout_button_size' => 'large' ],
				'expected' => '56',
			],
			'not set'                        => [
				'settings' => [],
				'expected' => '48',
			],
			'unknown value'                  => [
				'settings' => [ 'express_checkout_button_size' => 'unknown' ],
				'expected' => '48',
			],
			'ignores legacy per-method size' => [
				'settings' => [
					'express_checkout_button_size' => 'large',
					'link_button_size'             => 'small',
				],
				'expected' => '56',
			],
		];
	}

	/**
	 * Tests for `get_amazon_pay_button_height`.
	 *
	 * @param array  $settings Settings array.
	 * @param string $expected Expected height.
	 * @return void
	 *
	 * @dataProvider provide_test_get_amazon_pay_button_height
	 */
	public function test_get_amazon_pay_button_height( array $settings, string $expected ): void {
		$helper                  = new WC_Stripe_Express_Checkout_Helper();
		$helper->stripe_settings = $settings;

		$actual = $helper->get_amazon_pay_button_height();

		$this->assertSame( $expected, $actual );
	}

	/**
	 * Provider for `test_get_amazon_pay_button_height`.
	 *
	 * @return array
	 */
	public function provide_test_get_amazon_pay_button_height(): array {
		// Amazon Pay shares the single express checkout button size.
		return [
			'small'                          => [
				'settings' => [ 'express_checkout_button_size' => 'small' ],
				'expected' => '40',
			],
			'default'                        => [
				'settings' => [ 'express_checkout_button_size' => 'default' ],
				'expected' => '48',
			],
			'large'                          => [
				'settings' => [ 'express_checkout_button_size' => 'large' ],
				'expected' => '56',
			],
			'not set'                        => [
				'settings' => [],
				'expected' => '48',
			],
			'unknown value'                  => [
				'settings' => [ 'express_checkout_button_size' => 'unknown' ],
				'expected' => '48',
			],
			'ignores legacy per-method size' => [
				'settings' => [
					'express_checkout_button_size' => 'small',
					'amazon_pay_button_size'       => 'large',
				],
				'expected' => '40',
			],
		];
	}

	/**
	 * Test for `is_change_payment_method_page`.
	 *
	 * @param int|null $query_arg            Value of $_GET['change_payment_method'] (null = unset).
	 * @param bool     $wcs_is_subscription  Mock return value for wcs_is_subscription().
	 * @param bool     $expected             Expected return value.
	 * @return void
	 *
	 * @dataProvider provide_test_is_change_payment_method_page
	 */
	public function test_is_change_payment_method_page( $query_arg, $wcs_is_subscription, $expected ) {
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->getMock();
		$helper  = new WC_Stripe_Express_Checkout_Helper( $gateway );

		if ( null !== $query_arg ) {
			$_GET['change_payment_method'] = $query_arg;
		}
		WC_Subscriptions_Helpers::$wcs_is_subscription = $wcs_is_subscription;

		$this->assertSame( $expected, $helper->is_change_payment_method_page() );

		unset( $_GET['change_payment_method'] );
		WC_Subscriptions_Helpers::$wcs_is_subscription = null;
	}

	/**
	 * Provider for `test_is_change_payment_method_page`.
	 *
	 * @return array[]
	 */
	public function provide_test_is_change_payment_method_page() {
		return [
			'query arg missing'                        => [
				'query_arg'           => null,
				'wcs_is_subscription' => true,
				'expected'            => false,
			],
			'query arg set, wcs_is_subscription true'  => [
				'query_arg'           => 123,
				'wcs_is_subscription' => true,
				'expected'            => true,
			],
			'query arg set, wcs_is_subscription false' => [
				'query_arg'           => 123,
				'wcs_is_subscription' => false,
				'expected'            => false,
			],
		];
	}

	/**
	 * Test that `should_show_express_checkout_button` dispatches to the change-payment
	 * branch and respects the basic gating (connection, SSL, gateway, ECE enablement).
	 *
	 * @param bool $is_connected    Whether the Stripe account is connected.
	 * @param bool $stripe_gateway  Whether the 'stripe' gateway is available.
	 * @param bool $ece_enabled     Whether ECE is enabled.
	 * @param bool $show_on_change_payment_location Whether ECE should show on the change-payment location.
	 * @param bool $expected        Expected result.
	 * @return void
	 *
	 * @dataProvider provide_test_should_show_express_checkout_button_change_payment
	 */
	public function test_should_show_express_checkout_button_change_payment(
		$is_connected,
		$stripe_gateway,
		$ece_enabled,
		$show_on_change_payment_location,
		$expected
	) {
		$_GET['change_payment_method']                 = 123;
		WC_Subscriptions_Helpers::$wcs_is_subscription = true;

		// Toggle connection by clearing the test keys (set_up populates them).
		if ( ! $is_connected ) {
			$stripe_settings                         = WC_Stripe_Helper::get_stripe_settings();
			$stripe_settings['test_publishable_key'] = '';
			$stripe_settings['test_secret_key']      = '';
			WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );
		}

		$original_gateways                         = WC()->payment_gateways()->payment_gateways;
		WC()->payment_gateways()->payment_gateways = $stripe_gateway
			? [ 'stripe' => new WC_Stripe_UPE_Payment_Gateway() ]
			: [];

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->getMock();
		$helper  = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->onlyMethods( [ 'is_express_checkout_enabled', 'should_show_ece_on_change_payment_method_location' ] )
			->setConstructorArgs( [ $gateway ] )
			->getMock();
		$helper->method( 'is_express_checkout_enabled' )->willReturn( $ece_enabled );
		$helper->method( 'should_show_ece_on_change_payment_method_location' )->willReturn( $show_on_change_payment_location );
		$helper->testmode = true; // Skip SSL gating.

		try {
			$this->assertSame( $expected, $helper->should_show_express_checkout_button() );
		} finally {
			WC()->payment_gateways()->payment_gateways = $original_gateways;
			unset( $_GET['change_payment_method'] );
			WC_Subscriptions_Helpers::$wcs_is_subscription = null;
		}
	}

	/**
	 * Provider for `test_should_show_express_checkout_button_change_payment`.
	 *
	 * @return array[]
	 */
	public function provide_test_should_show_express_checkout_button_change_payment() {
		return [
			'all checks pass'                            => [
				'is_connected'                    => true,
				'stripe_gateway'                  => true,
				'ece_enabled'                     => true,
				'show_on_change_payment_location' => true,
				'expected'                        => true,
			],
			'not connected'                              => [
				'is_connected'                    => false,
				'stripe_gateway'                  => true,
				'ece_enabled'                     => true,
				'show_on_change_payment_location' => true,
				'expected'                        => false,
			],
			'stripe gateway missing'                     => [
				'is_connected'                    => true,
				'stripe_gateway'                  => false,
				'ece_enabled'                     => true,
				'show_on_change_payment_location' => true,
				'expected'                        => false,
			],
			'ECE disabled'                               => [
				'is_connected'                    => true,
				'stripe_gateway'                  => true,
				'ece_enabled'                     => false,
				'show_on_change_payment_location' => true,
				'expected'                        => false,
			],
			'should not show on change-payment location' => [
				'is_connected'                    => true,
				'stripe_gateway'                  => true,
				'ece_enabled'                     => true,
				'show_on_change_payment_location' => false,
				'expected'                        => false,
			],
		];
	}

	/**
	 * Happy path: when the user has a stripe-gateway token whose `token` matches
	 * the new payment method ID, it gets attached to the subscription.
	 *
	 * @return void
	 */
	public function test_replace_subscription_payment_token_attaches_matching_token(): void {
		$user_id = $this->factory->user->create( [ 'role' => 'customer' ] );
		$token   = WC_Helper_Token::create_token( 'pm_new_card_123', $user_id );

		$subscription = new WC_Subscription();
		$subscription->set_customer_id( $user_id );
		$subscription->set_payment_method( 'stripe' );
		$subscription->save();

		$result = WC_Stripe_Express_Checkout_Helper::replace_subscription_payment_token( $subscription, 'pm_new_card_123' );

		$this->assertTrue( $result );
		$attached_ids = array_values( $subscription->get_payment_tokens() );
		$this->assertSame( [ $token->get_id() ], $attached_ids );
	}

	/**
	 * Stale tokens left attached to the subscription by the previous payment method
	 * are cleared so My Account renders only the new card.
	 *
	 * @return void
	 */
	public function test_replace_subscription_payment_token_drops_stale_tokens(): void {
		$user_id   = $this->factory->user->create( [ 'role' => 'customer' ] );
		$old_token = WC_Helper_Token::create_token( 'pm_old_visa', $user_id );
		$new_token = WC_Helper_Token::create_token( 'pm_new_card_456', $user_id );

		$subscription = new WC_Subscription();
		$subscription->set_customer_id( $user_id );
		$subscription->set_payment_method( 'stripe' );
		$subscription->save();
		// Attach the stale token after save() so the data store has a valid
		// post ID to write `_payment_tokens` against.
		$subscription->add_payment_token( $old_token );

		$result = WC_Stripe_Express_Checkout_Helper::replace_subscription_payment_token( $subscription, 'pm_new_card_456' );

		$this->assertTrue( $result );
		$attached_ids = array_values( $subscription->get_payment_tokens() );
		$this->assertSame( [ $new_token->get_id() ], $attached_ids );
	}

	/**
	 * When no user token matches the payment method ID, the subscription is left
	 * untouched and the helper returns false.
	 *
	 * @return void
	 */
	public function test_replace_subscription_payment_token_returns_false_when_no_match(): void {
		$user_id   = $this->factory->user->create( [ 'role' => 'customer' ] );
		$old_token = WC_Helper_Token::create_token( 'pm_old_visa', $user_id );

		$subscription = new WC_Subscription();
		$subscription->set_customer_id( $user_id );
		$subscription->set_payment_method( 'stripe' );
		$subscription->save();
		$subscription->add_payment_token( $old_token );

		$result = WC_Stripe_Express_Checkout_Helper::replace_subscription_payment_token( $subscription, 'pm_unknown' );

		$this->assertFalse( $result );
		$attached_ids = array_values( $subscription->get_payment_tokens() );
		$this->assertSame( [ $old_token->get_id() ], $attached_ids );
	}

	/**
	 * Guard cases: empty payment method ID, missing user, non-WC_Order argument.
	 *
	 * @return void
	 */
	public function test_replace_subscription_payment_token_noop_for_invalid_input(): void {
		$subscription = new WC_Subscription();
		$subscription->set_customer_id( 0 );
		$subscription->save();

		// Empty payment method ID.
		$this->assertFalse(
			WC_Stripe_Express_Checkout_Helper::replace_subscription_payment_token( $subscription, '' )
		);

		// Subscription with no user.
		$this->assertFalse(
			WC_Stripe_Express_Checkout_Helper::replace_subscription_payment_token( $subscription, 'pm_anything' )
		);

		// Non-WC_Order argument.
		$this->assertFalse(
			WC_Stripe_Express_Checkout_Helper::replace_subscription_payment_token( null, 'pm_anything' )
		);
	}

	/**
	 * Helper to attach a Stripe CC token to a user.
	 */
	private function attach_stripe_token( int $user_id, string $pm_id ): WC_Payment_Token_CC {
		$token = new WC_Payment_Token_CC();
		$token->set_user_id( $user_id );
		$token->set_gateway_id( WC_Stripe_UPE_Payment_Gateway::ID );
		$token->set_token( $pm_id );
		$token->set_card_type( 'visa' );
		$token->set_last4( '4242' );
		$token->set_expiry_month( '12' );
		$token->set_expiry_year( '2030' );
		$token->save();
		return $token;
	}

	/**
	 * Replacing a subscription's payment token must leave exactly the matching
	 * token attached — the previous token (e.g. a Visa added before the change-
	 * payment flow) has to be removed, not appended-to. Guards against the
	 * regression Malith called out on PR #5284: `delete_meta_data('_payment_tokens')`
	 * is a no-op (WC marks the key as internal), so an `add_payment_token()` on top
	 * would silently leave the stale token in place and My Account would render it.
	 */
	public function test_replace_subscription_payment_token_replaces_existing_token() {
		$user_id      = self::factory()->user->create();
		$old_token    = $this->attach_stripe_token( $user_id, 'pm_old' );
		$new_token    = $this->attach_stripe_token( $user_id, 'pm_new' );
		$subscription = new WC_Subscription();
		$subscription->set_customer_id( $user_id );
		$subscription->save(); // Persist before add_payment_token — otherwise it writes to post_id=0 and is lost.
		$subscription->add_payment_token( $old_token );

		$result = WC_Stripe_Express_Checkout_Helper::replace_subscription_payment_token( $subscription, 'pm_new' );

		$this->assertTrue( $result );
		$tokens = $subscription->get_payment_tokens();
		$this->assertSame( [ $new_token->get_id() ], $tokens );
	}

	/**
	 * If no saved token matches the supplied Stripe payment-method ID, the
	 * helper must report false and leave the subscription's tokens untouched.
	 */
	public function test_replace_subscription_payment_token_noop_when_no_match() {
		$user_id      = self::factory()->user->create();
		$old_token    = $this->attach_stripe_token( $user_id, 'pm_old' );
		$subscription = new WC_Subscription();
		$subscription->set_customer_id( $user_id );
		$subscription->save(); // Persist before add_payment_token — otherwise it writes to post_id=0 and is lost.
		$subscription->add_payment_token( $old_token );

		$result = WC_Stripe_Express_Checkout_Helper::replace_subscription_payment_token( $subscription, 'pm_does_not_exist' );

		$this->assertFalse( $result );
		$this->assertSame( [ $old_token->get_id() ], $subscription->get_payment_tokens() );
	}

	/**
	 * Guard clauses: a non-order argument, an empty payment-method ID, or a
	 * subscription with no associated user must all short-circuit to false.
	 *
	 * @dataProvider provide_replace_subscription_payment_token_invalid_inputs
	 */
	public function test_replace_subscription_payment_token_invalid_inputs( $subscription_or_factory, $payment_method_id ) {
		$subscription = is_callable( $subscription_or_factory )
			? $subscription_or_factory( $this )
			: $subscription_or_factory;
		$this->assertFalse(
			WC_Stripe_Express_Checkout_Helper::replace_subscription_payment_token( $subscription, $payment_method_id )
		);
	}

	public function provide_replace_subscription_payment_token_invalid_inputs() {
		return [
			'non-order'        => [
				'subscription'      => 'not an order',
				'payment_method_id' => 'pm_xxx',
			],
			'empty pm id'      => [
				'subscription'      => function () {
					return new WC_Subscription();
				},
				'payment_method_id' => '',
			],
			'no user on order' => [
				'subscription'      => function () {
					return new WC_Subscription();
				},
				'payment_method_id' => 'pm_xxx',
			],
		];
	}

	/**
	 * The cart snapshot is for bootstrapping the cart/checkout button render only;
	 * outside those pages there is no button to render, so it must be absent.
	 *
	 * @return void
	 */
	public function test_get_cart_render_data_returns_null_when_not_cart_or_checkout(): void {
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 1 );

		$helper = new WC_Stripe_Express_Checkout_Helper();

		$this->assertNull( $helper->get_cart_render_data() );

		WC()->cart->empty_cart();
	}

	/**
	 * An empty cart has nothing to charge, so no snapshot is emitted and the client
	 * keeps its existing AJAX fallback rather than rendering a stale button.
	 *
	 * @return void
	 */
	public function test_get_cart_render_data_returns_null_for_empty_cart(): void {
		add_filter( 'woocommerce_is_cart', '__return_true' );
		WC()->cart->empty_cart();

		$helper = new WC_Stripe_Express_Checkout_Helper();
		$data   = $helper->get_cart_render_data();

		remove_filter( 'woocommerce_is_cart', '__return_true' );

		$this->assertNull( $data );
	}

	/**
	 * A populated cart on a cart/checkout page bootstraps the render payload so the
	 * button can paint without the initial cart-details fetch. The total must match
	 * the live cart total the AJAX path would have returned.
	 *
	 * @return void
	 */
	public function test_get_cart_render_data_returns_snapshot_for_populated_cart(): void {
		update_option( 'woocommerce_currency', 'USD' );
		update_option( 'woocommerce_checkout_phone_field', 'required' );
		add_filter( 'woocommerce_is_cart', '__return_true' );

		WC()->cart->empty_cart();
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( 25 );
		$product->set_price( 25 );
		$product->save();
		WC()->cart->add_to_cart( $product->get_id(), 2 );
		WC()->cart->calculate_totals();

		$expected_total = (int) WC_Stripe_Helper::get_stripe_amount( WC()->cart->get_total( false ) );

		$helper = new WC_Stripe_Express_Checkout_Helper();
		$data   = $helper->get_cart_render_data();

		remove_filter( 'woocommerce_is_cart', '__return_true' );
		WC()->cart->empty_cart();

		$this->assertIsArray( $data );
		$this->assertGreaterThan( 0, $data['total'] );
		$this->assertSame( $expected_total, $data['total'] );
		$this->assertSame( 'usd', $data['currency'] );
		$this->assertTrue( $data['requestPhone'] );
		$this->assertIsBool( $data['requestShipping'] );
		$this->assertIsArray( $data['displayItems'] );
	}

	/**
	 * The bootstrapped total must round, not truncate, a non-integer minor-unit
	 * value handed back by the `wc_stripe_calculated_total` filter; a bare (int)
	 * cast would drop a minor unit and undercharge the first-paint preview.
	 *
	 * @return void
	 */
	public function test_get_cart_render_data_rounds_fractional_total(): void {
		add_filter( 'woocommerce_is_cart', '__return_true' );
		$fractional_total = static function () {
			return 1500.6;
		};
		add_filter( 'wc_stripe_calculated_total', $fractional_total );

		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 1 );
		WC()->cart->calculate_totals();

		$helper = new WC_Stripe_Express_Checkout_Helper();
		$data   = $helper->get_cart_render_data();

		remove_filter( 'wc_stripe_calculated_total', $fractional_total );
		remove_filter( 'woocommerce_is_cart', '__return_true' );
		WC()->cart->empty_cart();

		$this->assertSame( 1501, $data['total'] );
	}

	/**
	 * A zero total with no free trial means nothing to charge now, so the snapshot
	 * is withheld — matching the client's zero-total hide. A virtual product avoids
	 * any shipping cost that would otherwise lift the total above zero.
	 *
	 * @return void
	 */
	public function test_get_cart_render_data_returns_null_for_zero_total_without_free_trial(): void {
		add_filter( 'woocommerce_is_cart', '__return_true' );

		WC()->cart->empty_cart();
		$product = WC_Helper_Product::create_simple_product();
		$product->set_virtual( true );
		$product->set_regular_price( 0 );
		$product->set_price( 0 );
		$product->save();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		$helper = new WC_Stripe_Express_Checkout_Helper();
		$data   = $helper->get_cart_render_data();

		remove_filter( 'woocommerce_is_cart', '__return_true' );
		WC()->cart->empty_cart();

		$this->assertNull( $data );
	}

	/**
	 * Building the render-time cart snapshot must not define WOOCOMMERCE_CART: the
	 * snapshot is built during full checkout page renders, and the constant makes
	 * core's is_cart() return true for the rest of the request, breaking every
	 * is_cart() consumer on the checkout page.
	 *
	 * @return void
	 */
	public function test_get_cart_render_data_does_not_define_woocommerce_cart(): void {
		if ( defined( 'WOOCOMMERCE_CART' ) ) {
			$this->markTestSkipped( 'WOOCOMMERCE_CART already defined by an earlier test in this process; cannot assert.' );
		}

		add_filter( 'woocommerce_is_checkout', '__return_true' );

		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id(), 1 );
		WC()->cart->calculate_totals();

		$helper = new WC_Stripe_Express_Checkout_Helper();
		$data   = $helper->get_cart_render_data();

		remove_filter( 'woocommerce_is_checkout', '__return_true' );
		WC()->cart->empty_cart();

		$this->assertIsArray( $data );
		$this->assertFalse( defined( 'WOOCOMMERCE_CART' ) );
	}

	/**
	 * Build a helper mock for a product page request whose only remaining guard of interest in
	 * `should_show_express_checkout_button()` is the variation stock check.
	 *
	 * @param WC_Product $product The product returned for the current product page.
	 * @return \PHPUnit\Framework\MockObject\MockObject&WC_Stripe_Express_Checkout_Helper
	 */
	private function create_product_page_ece_helper( WC_Product $product ) {
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->getMock();

		$methods_to_mock = [
			'is_product'                       => true,
			'is_one_page_checkout'             => false,
			'is_checkout'                      => false,
			'is_cart'                          => false,
			'allowed_items_in_cart'            => true,
			'get_product'                      => $product,
			'is_product_supported'             => true,
			'should_show_ece_on_product_pages' => true,
			'is_express_checkout_enabled'      => true,
		];

		$helper = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->setConstructorArgs( [ $gateway ] )
			->onlyMethods( array_keys( $methods_to_mock ) )
			->getMock();

		$helper->testmode = true;

		foreach ( $methods_to_mock as $method => $return_value ) {
			$helper->method( $method )
				->willReturn( $return_value );
		}

		return $helper;
	}

	/**
	 * Run `should_show_express_checkout_button()` with the Stripe gateway available and taxes
	 * disabled, to ensure we are testing the stock check only.
	 *
	 * @param WC_Stripe_Express_Checkout_Helper $helper The helper under test.
	 * @return bool
	 */
	private function should_show_ece_with_stripe_gateway( $helper ): bool {
		update_option( 'woocommerce_calc_taxes', 'no' );

		$original_gateways                         = WC()->payment_gateways()->payment_gateways;
		WC()->payment_gateways()->payment_gateways = [
			'stripe' => new WC_Stripe_UPE_Payment_Gateway(),
		];

		try {
			return $helper->should_show_express_checkout_button();
		} finally {
			WC()->payment_gateways()->payment_gateways = $original_gateways;
		}
	}

	/**
	 * A cart total Stripe cannot charge must not fatal the cart/checkout page render; the
	 * client falls back to the Store API cart and checkout rejects the order on submit.
	 *
	 * @return void
	 */
	public function test_get_cart_render_data_returns_null_for_oversized_total(): void {
		add_filter( 'woocommerce_is_cart', '__return_true' );
		WC()->cart->empty_cart();
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '100000000000000000' );
		$product->set_price( '100000000000000000' );
		$product->save();
		WC()->cart->add_to_cart( $product->get_id(), 1 );
		WC()->cart->calculate_totals();

		try {
			$this->assertNull( ( new WC_Stripe_Express_Checkout_Helper() )->get_cart_render_data() );
		} finally {
			remove_filter( 'woocommerce_is_cart', '__return_true' );
			WC()->cart->empty_cart();
		}
	}

	/**
	 * Test that ECE on a variable product page is hidden only when no available variation is in stock,
	 * for both the `WC_Product_Variation[]` and the legacy array shapes of `get_available_variations()`.
	 *
	 * @dataProvider provide_test_should_show_express_checkout_button_variation_stock
	 *
	 * @param string  $product_type    The product type reported by the product.
	 * @param mixed[] $variation_stock Stock state per variation; `null` means the array shape has no `is_in_stock` key.
	 * @param string  $variations_type Whether variations are returned as 'objects' or legacy 'arrays'.
	 * @param bool    $expected        Expected result.
	 * @return void
	 */
	public function test_should_show_express_checkout_button_variation_stock(
		string $product_type,
		array $variation_stock,
		string $variations_type,
		bool $expected
	): void {
		$variations = array_map(
			function ( $is_in_stock ) use ( $variations_type ) {
				if ( 'arrays' === $variations_type ) {
					return null === $is_in_stock ? [ 'variation_id' => 1 ] : [ 'is_in_stock' => $is_in_stock ];
				}

				$variation = $this->getMockBuilder( WC_Product_Variation::class )
					->onlyMethods( [ 'is_in_stock' ] )
					->getMock();
				$variation->method( 'is_in_stock' )
					->willReturn( $is_in_stock );
				return $variation;
			},
			$variation_stock
		);

		$product = $this->getMockBuilder( WC_Product_Variable::class )
			->onlyMethods( [ 'get_type', 'get_available_variations' ] )
			->getMock();
		$product->method( 'get_type' )
			->willReturn( $product_type );
		$product->expects( $this->once() )
			->method( 'get_available_variations' )
			->with( 'objects' )
			->willReturn( $variations );

		$helper = $this->create_product_page_ece_helper( $product );

		$this->assertSame( $expected, $this->should_show_ece_with_stripe_gateway( $helper ) );
	}

	/**
	 * Data provider for {@see test_should_show_express_checkout_button_variation_stock()}.
	 *
	 * @return array
	 */
	public function provide_test_should_show_express_checkout_button_variation_stock(): array {
		return [
			'variable, objects, all out of stock'          => [ 'variable', [ false, false ], 'objects', false ],
			'variable, objects, last in stock'             => [ 'variable', [ false, true ], 'objects', true ],
			'variable, objects, all in stock'              => [ 'variable', [ true, true ], 'objects', true ],
			'variable, no available variations'            => [ 'variable', [], 'objects', false ],
			'variable, arrays, all out of stock'           => [ 'variable', [ false, false ], 'arrays', false ],
			'variable, arrays, last in stock'              => [ 'variable', [ false, true ], 'arrays', true ],
			'variable, arrays, missing is_in_stock key'    => [ 'variable', [ null ], 'arrays', false ],
			'variable subscription, objects, out of stock' => [ 'variable-subscription', [ false ], 'objects', false ],
			'variable subscription, objects, in stock'     => [ 'variable-subscription', [ false, true ], 'objects', true ],
			'variable subscription, arrays, in stock'      => [ 'variable-subscription', [ true ], 'arrays', true ],
		];
	}

	/**
	 * Test that the variation stock check stops at the first in-stock variation.
	 *
	 * @return void
	 */
	public function test_should_show_express_checkout_button_stops_at_first_in_stock_variation(): void {
		$in_stock = $this->getMockBuilder( WC_Product_Variation::class )
			->onlyMethods( [ 'is_in_stock' ] )
			->getMock();
		$in_stock->expects( $this->once() )
			->method( 'is_in_stock' )
			->willReturn( true );

		$never_checked = $this->getMockBuilder( WC_Product_Variation::class )
			->onlyMethods( [ 'is_in_stock' ] )
			->getMock();
		$never_checked->expects( $this->never() )
			->method( 'is_in_stock' );

		$product = $this->getMockBuilder( WC_Product_Variable::class )
			->onlyMethods( [ 'get_type', 'get_available_variations' ] )
			->getMock();
		$product->method( 'get_type' )
			->willReturn( 'variable' );
		$product->method( 'get_available_variations' )
			->willReturn( [ $in_stock, $never_checked ] );

		$helper = $this->create_product_page_ece_helper( $product );

		$this->assertTrue( $this->should_show_ece_with_stripe_gateway( $helper ) );
	}

	/**
	 * Test the variation stock check against a real variable product, so it stays correct against
	 * what WooCommerce's `get_available_variations( 'objects' )` actually returns.
	 *
	 * @dataProvider provide_test_should_show_express_checkout_button_real_variable_product
	 *
	 * @param int  $in_stock_count Number of variations to leave in stock.
	 * @param bool $expected       Expected result.
	 * @return void
	 */
	public function test_should_show_express_checkout_button_real_variable_product( int $in_stock_count, bool $expected ): void {
		$product = WC_Helper_Product::create_variation_product();

		foreach ( $product->get_children() as $index => $variation_id ) {
			$variation = wc_get_product( $variation_id );
			$variation->set_stock_status( $index < $in_stock_count ? 'instock' : 'outofstock' );
			$variation->save();
		}

		$product = wc_get_product( $product->get_id() );
		$helper  = $this->create_product_page_ece_helper( $product );

		$this->assertSame( $expected, $this->should_show_ece_with_stripe_gateway( $helper ) );
	}

	/**
	 * Data provider for {@see test_should_show_express_checkout_button_real_variable_product()}.
	 *
	 * @return array
	 */
	public function provide_test_should_show_express_checkout_button_real_variable_product(): array {
		return [
			'all variations out of stock' => [ 0, false ],
			'one variation in stock'      => [ 1, true ],
		];
	}

	/**
	 * @dataProvider provide_product_prices_for_product_data
	 *
	 * @param string   $price           Product price.
	 * @param int|null $expected_amount Converted total, or null when no product data must be returned.
	 */
	public function test_get_product_data_for_price( string $price, ?int $expected_amount ): void {
		update_option( 'woocommerce_calc_taxes', 'no' );
		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( $price );
		$product->set_price( $price );
		$product->save();

		$mock_gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->getMock();
		$helper       = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->setConstructorArgs( [ $mock_gateway ] )
			->onlyMethods( [ 'is_product', 'get_product' ] )
			->getMock();
		$helper->method( 'is_product' )->willReturn( true );
		$helper->method( 'get_product' )->willReturn( $product );

		$data = $helper->get_product_data();

		if ( null === $expected_amount ) {
			$this->assertFalse( $data );
			return;
		}

		$this->assertSame( $expected_amount, $data['total']['amount'] );
		$this->assertSame( $expected_amount, $data['displayItems'][0]['amount'] );
	}

	public function provide_product_prices_for_product_data(): array {
		return [
			'normal price'       => [ '10.23', 1023 ],
			'above Stripe limit' => [ '10000000000.00', null ],
			'integer wraparound' => [ '184467440737095520.00', null ],
		];
	}

	/**
	 * A product URL carries a non-ASCII global attribute term by name or by its encoded slug; variations store the slug.
	 *
	 * @dataProvider provide_url_values_for_global_attribute_term
	 *
	 * @param string $shade Value of the attribute in the query string, as PHP decodes it.
	 */
	public function test_get_product_data_matches_variation_preselected_in_url( string $shade ): void {
		update_option( 'woocommerce_calc_taxes', 'no' );
		$product = WC_Helper_Product::create_variation_product_with_non_ascii_attributes();

		$mock_gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->getMock();
		$helper       = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->setConstructorArgs( [ $mock_gateway ] )
			->onlyMethods( [ 'is_product', 'get_product' ] )
			->getMock();
		$helper->method( 'is_product' )->willReturn( true );
		$helper->method( 'get_product' )->willReturn( $product );

		$_GET['attribute_pa_shade'] = $shade;
		$_GET['attribute_label']    = '大';
		try {
			$data = $helper->get_product_data();
		} finally {
			unset( $_GET['attribute_pa_shade'], $_GET['attribute_label'] );
		}

		$this->assertSame( 2000, $data['displayItems'][0]['amount'] );
	}

	/**
	 * Data provider for {@see test_get_product_data_matches_variation_preselected_in_url()}.
	 *
	 * @return array<string, array{string}>
	 */
	public function provide_url_values_for_global_attribute_term(): array {
		return [
			'term name'                                => [ '綠' ],
			'encoded slug, as in variation permalinks' => [ '%e7%b6%a0' ],
		];
	}

	/**
	 * Legacy-only location edits must still apply after split settings have been saved.
	 *
	 * @since x.x.x
	 * @dataProvider split_location_provider
	 */
	public function test_split_wallet_locations( array $settings, array $apple, array $google ): void {
		$helper                  = new WC_Stripe_Express_Checkout_Helper();
		$helper->stripe_settings = $settings;
		$this->assertSame( $apple, $helper->get_button_locations( 'apple_pay' ) );
		$this->assertSame( $google, $helper->get_button_locations( 'google_pay' ) );
		$this->assertEqualsCanonicalizing( array_unique( array_merge( $apple, $google ) ), $helper->get_button_locations() );
	}

	public function split_location_provider(): array {
		return [
			'default'                 => [ [], [ 'product', 'cart' ], [ 'product', 'cart' ] ],
			'emptied multiselect'     => [ [ 'express_checkout_button_locations' => '' ], [], [] ],
			'partial pair'            => [ [ 'apple_pay_button_locations' => [] ], [ 'product', 'cart' ], [ 'product', 'cart' ] ],
			'split'                   => [
				[
					'express_checkout_button_locations' => [ 'product', 'checkout' ],
					'apple_pay_button_locations'        => [ 'product' ],
					'google_pay_button_locations'       => [ 'checkout' ],
				],
				[ 'product' ],
				[ 'checkout' ],
			],
			'legacy adds location'    => [
				[
					'express_checkout_button_locations' => [ 'product', 'checkout', 'change_payment_method' ],
					'apple_pay_button_locations'        => [ 'product' ],
					'google_pay_button_locations'       => [ 'checkout' ],
				],
				[ 'product', 'change_payment_method' ],
				[ 'checkout', 'change_payment_method' ],
			],
			'legacy removes location' => [
				[
					'express_checkout_button_locations' => [ 'product' ],
					'apple_pay_button_locations'        => [ 'product' ],
					'google_pay_button_locations'       => [ 'checkout' ],
				],
				[ 'product' ],
				[],
			],
			'disjoint legacy'         => [
				[
					'express_checkout_button_locations' => [ 'cart' ],
					'apple_pay_button_locations'        => [ 'product' ],
					'google_pay_button_locations'       => [ 'checkout' ],
				],
				[ 'cart' ],
				[ 'cart' ],
			],
		];
	}

	/**
	 * Each storefront context must use its own wallet placement and honor gateway vetoes.
	 *
	 * @since x.x.x
	 * @dataProvider wallet_context_provider
	 */
	public function test_split_wallet_context( string $context, string $location, bool $veto ): void {
		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )->disableOriginalConstructor()->getMock();
		$gateway->method( 'is_express_checkout_enabled' )->willReturn( ! $veto );
		$gateway->method( 'is_apple_pay_enabled' )->willReturn( true );
		$gateway->method( 'is_google_pay_enabled' )->willReturn( true );
		$methods          = [ 'is_product', 'is_cart', 'is_checkout', 'is_one_page_checkout', 'is_change_payment_method_page' ];
		$helper           = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )->disableOriginalConstructor()->onlyMethods( $methods )->getMock();
		$gateway_property = new ReflectionProperty( WC_Stripe_Express_Checkout_Helper::class, 'gateway' );
		$gateway_property->setAccessible( true );
		$gateway_property->setValue( $helper, $gateway );
		foreach ( $methods as $method ) {
			$helper->method( $method )->willReturn( $method === $context );
		}
		$helper->stripe_settings = [
			'express_checkout_button_locations' => [ $location ],
			'apple_pay_button_locations'        => [ $location ],
			'google_pay_button_locations'       => [],
		];
		$this->assertSame( ! $veto, $helper->is_apple_pay_enabled() );
		$this->assertFalse( $helper->is_google_pay_enabled() );
		$this->assertSame( ! $veto, $helper->is_apple_google_pay_enabled() );
	}

	public function wallet_context_provider(): array {
		$cases = [];
		foreach ( [
			'is_product'                    => 'product',
			'is_cart'                       => 'cart',
			'is_checkout'                   => 'checkout',
			'is_one_page_checkout'          => 'checkout',
			'is_change_payment_method_page' => 'change_payment_method',
		] as $context => $location ) {
			$cases[ $context ]           = [ $context, $location, false ];
			$cases[ $context . ' veto' ] = [ $context, $location, true ];
		}
		return $cases;
	}
	/**
	 * @since x.x.x
	 * @dataProvider wallet_button_settings_provider
	 */
	public function test_wallet_button_settings( array $overrides, array $expected ): void {
		$helper                  = new WC_Stripe_Express_Checkout_Helper();
		$helper->stripe_settings = array_merge(
			[
				'express_checkout_button_type'  => 'book',
				'express_checkout_button_theme' => 'light',
			],
			$overrides
		);
		$button                  = $helper->get_button_settings();
		$this->assertSame( 'book', $button['type'] );
		$this->assertSame( 'light', $button['theme'] );
		foreach ( [ 'apple_pay', 'google_pay' ] as $wallet ) {
			if ( isset( $expected[ $wallet ] ) ) {
				$this->assertSame( $expected[ $wallet ], $button[ $wallet ] );
			} else {
				$this->assertArrayNotHasKey( $wallet, $button );
			}
		}
	}

	public function wallet_button_settings_provider(): array {
		return [
			'legacy settings only'                     => [ [], [] ],
			'empty or invalid optional values inherit' => [
				[
					'apple_pay_button_type'   => '',
					'apple_pay_button_theme'  => null,
					'google_pay_button_type'  => false,
					'google_pay_button_theme' => [],
				],
				[],
			],
			'sparse overrides'                         => [
				[
					'apple_pay_button_type'   => 'default',
					'google_pay_button_theme' => 'dark',
				],
				[
					'apple_pay'  => [ 'type' => 'default' ],
					'google_pay' => [ 'theme' => 'dark' ],
				],
			],
			'independent overrides'                    => [
				[
					'apple_pay_button_type'   => 'donate',
					'apple_pay_button_theme'  => 'light-outline',
					'google_pay_button_type'  => 'buy',
					'google_pay_button_theme' => 'dark',
				],
				[
					'apple_pay'  => [
						'type'  => 'donate',
						'theme' => 'light-outline',
					],
					'google_pay' => [
						'type'  => 'buy',
						'theme' => 'dark',
					],
				],
			],
		];
	}
}
