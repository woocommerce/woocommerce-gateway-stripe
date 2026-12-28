<?php

use Automattic\WooCommerce\Enums\ProductType;

/**
 * These tests make assertions against class WC_Stripe_Express_Checkout_Ajax_Handler.
 *
 * @package WooCommerce/Stripe/WC_Stripe_Express_Checkout_Ajax_Handler
 *
 * WC_Stripe_Express_Checkout_Ajax_Handler_Test class.
 */
class WC_Stripe_Express_Checkout_Ajax_Handler_Test extends WP_UnitTestCase {

	/**
	 * Express checkout helper instance.
	 *
	 * @var WC_Stripe_Express_Checkout_Helper
	 */
	private $express_checkout_helper;

	/**
	 * Ajax handler instance.
	 *
	 * @var WC_Stripe_Express_Checkout_Ajax_Handler
	 */
	private $ajax_handler;

	public function set_up() {
		parent::set_up();

		$stripe_settings                         = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['enabled']              = 'yes';
		$stripe_settings['testmode']             = 'yes';
		$stripe_settings['test_publishable_key'] = 'pk_test_key';
		$stripe_settings['test_secret_key']      = 'sk_test_key';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		// Mock all methods in WC_Stripe_Express_Checkout_Helper except the constructor
		// and is_product_available_for_purchase(), as we want to call the real
		// product availability implementation.
		$mocked_methods = array_values(
			array_diff(
				get_class_methods( WC_Stripe_Express_Checkout_Helper::class ),
				[ '__construct', 'is_product_available_for_purchase' ]
			)
		);

		$this->express_checkout_helper = $this->getMockBuilder( WC_Stripe_Express_Checkout_Helper::class )
			->disableOriginalConstructor()
			->onlyMethods( $mocked_methods )
			->getMock();
		$this->ajax_handler            = new WC_Stripe_Express_Checkout_Ajax_Handler( $this->express_checkout_helper );
	}

	/**
	 * Test modify_country_locale_for_express_checkout method.
	 *
	 * @dataProvider provide_test_modify_country_locale_for_express_checkout
	 */
	public function test_modify_country_locale_for_express_checkout( $is_express_context, $base_locale, $expected_state_required ) {
		$this->express_checkout_helper->expects( $this->any() )
			->method( 'is_express_checkout_context' )
			->willReturn( $is_express_context );

		$result = $this->ajax_handler->modify_country_locale_for_express_checkout( $base_locale );

		$this->assertEquals( $expected_state_required, $result['AF']['state']['required'] );
		// Countries with states should remain unchanged.
		$this->assertTrue( $result['US']['state']['required'] );
	}

	/**
	 * Data provider for test_modify_country_locale_for_express_checkout.
	 *
	 * @return array
	 */
	public function provide_test_modify_country_locale_for_express_checkout() {
		$base_locale = [
			'US' => [
				'state' => [
					'required' => true,
				],
			],
			'GB' => [
				'state' => [
					'required' => true,
				],
			],
			'AF' => [
				'state' => [
					'required' => true,
				],
			],
			'RO' => [
				'state' => [
					'required' => true,
				],
			],
		];

		return [
			'Not express checkout context - locale unchanged'                         => [
				'is_express_context'      => false,
				'input_locale'            => $base_locale,
				'expected_state_required' => true,
			],
			'Express checkout context - locale modified for countries without states' => [
				'is_express_context'      => true,
				'input_locale'            => $base_locale,
				'expected_state_required' => false,
			],
		];
	}

	/**
	 * The on-demand nonce endpoint must return a verifiable nonce for every
	 * wc-ajax action and Store API request the express checkout client can send.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ajax_get_express_checkout_nonces_returns_verifiable_nonces() {
		Ajax_Test_Helper::init_hooks();

		$start_time = time();
		try {
			ob_start();
			$this->ajax_handler->ajax_get_express_checkout_nonces();
			$output = ob_get_clean();

			$response = json_decode( $output, true );
		} finally {
			Ajax_Test_Helper::remove_hooks();
		}
		$end_time = time();

		$this->assertIsArray( $response );
		$this->assertTrue( $response['success'] );

		$expected_actions = [
			'shipping'                      => 'wc-stripe-express-checkout-shipping',
			'normalize_address'             => 'wc-stripe-express-checkout-normalize-address',
			'get_cart_details'              => 'wc-stripe-get-cart-details',
			'update_shipping'               => 'wc-stripe-update-shipping-method',
			'add_to_cart'                   => 'wc-stripe-add-to-cart',
			'get_selected_product_data'     => 'wc-stripe-get-selected-product-data',
			'clear_cart'                    => 'wc-stripe-clear-cart',
			// A cached product page prints these two, so the first Store API write
			// needs fresh copies from here.
			'wc_store_api'                  => 'wc_store_api',
			'wc_store_api_express_checkout' => 'wc_store_api_express_checkout',
		];

		foreach ( $expected_actions as $key => $action ) {
			$this->assertNotFalse( wp_verify_nonce( $response['data'][ $key ] ?? '', $action ), "Nonce '{$key}' must verify against '{$action}'." );
		}

		// The only non-nonce entry: WooCommerce Blocks uses it to order Store API nonces.
		$this->assertGreaterThanOrEqual( $start_time, $response['data']['wc_store_api_timestamp'] );
		$this->assertLessThanOrEqual( $end_time, $response['data']['wc_store_api_timestamp'] );
	}

	/**
	 * Test ajax_add_to_cart returns the same error for missing and unavailable products.
	 *
	 * @dataProvider provide_unavailable_product_scenarios
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ajax_add_to_cart_rejects_unavailable_products( $scenario ) {
		Ajax_Test_Helper::init_hooks();
		$product = $this->create_product_for_availability_scenario( $scenario );

		$cart_product = WC_Helper_Product::create_simple_product(
			true,
			[ 'sku' => 'CART-' . $scenario ]
		);

		try {
			$security_nonce       = wp_create_nonce( 'wc-stripe-add-to-cart' );
			$_REQUEST['security'] = $security_nonce;
			$_POST['security']    = $security_nonce;
			$_POST['product_id']  = $product ? $product->get_id() : 0;
			$_POST['qty']         = 1;

			WC()->session->init();
			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $cart_product->get_id() );

			ob_start();
			$this->ajax_handler->ajax_add_to_cart();
			$output = ob_get_clean();

			$response = json_decode( $output, true );
			$cart_ids = array_values( wp_list_pluck( WC()->cart->get_cart(), 'product_id' ) );
		} finally {
			WC()->cart->empty_cart();
			Ajax_Test_Helper::remove_hooks();
			unset( $_POST['product_id'], $_POST['qty'], $_POST['security'], $_REQUEST['security'] );
		}

		$this->assertIsArray( $response );
		$this->assertArrayHasKey( 'success', $response );
		$this->assertFalse( $response['success'] );
		$this->assertArrayHasKey( 'data', $response );
		$this->assertSame( 'This product is not available for purchase.', $response['data']['message'] );
		$this->assertSame( [ $cart_product->get_id() ], $cart_ids, 'Validation must not empty the existing cart.' );
	}

	/**
	 * Test ajax_get_selected_product_data returns the same error for missing and unavailable products.
	 *
	 * @dataProvider provide_unavailable_product_scenarios
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ajax_get_selected_product_data_rejects_unavailable_products( $scenario ) {
		Ajax_Test_Helper::init_hooks();
		$product = $this->create_product_for_availability_scenario( $scenario );

		try {
			$security_nonce       = wp_create_nonce( 'wc-stripe-get-selected-product-data' );
			$_REQUEST['security'] = $security_nonce;
			$_POST['security']    = $security_nonce;
			$_POST['product_id']  = $product ? $product->get_id() : 0;
			$_POST['qty']         = 1;

			WC()->session->init();

			ob_start();
			$this->ajax_handler->ajax_get_selected_product_data();
			$output = ob_get_clean();

			$response = json_decode( $output, true );
		} finally {
			Ajax_Test_Helper::remove_hooks();
			unset( $_POST['product_id'], $_POST['qty'], $_POST['security'], $_REQUEST['security'] );
		}

		$this->assertSame(
			[ 'error' => 'This product is not available for purchase.' ],
			$response
		);
	}

	/**
	 * Data provider for unavailable product requests.
	 *
	 * @return array
	 */
	public function provide_unavailable_product_scenarios() {
		return [
			'missing product'    => [ 'missing' ],
			'draft product'      => [ 'draft' ],
			'pending product'    => [ 'pending' ],
			'private product'    => [ 'private' ],
			'password protected' => [ 'password-protected' ],
		];
	}

	/**
	 * Test ajax_add_to_cart returns success for a published catalog-hidden product.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ajax_add_to_cart_returns_success_for_catalog_hidden_product() {
		Ajax_Test_Helper::init_hooks();

		$product = WC_Helper_Product::create_simple_product();
		$product->set_catalog_visibility( 'hidden' );
		$product->save();

		$this->express_checkout_helper->expects( $this->once() )
			->method( 'supported_product_types' )
			->willReturn( [ ProductType::SIMPLE ] );

		$display_items = [
			'displayItems' => [
				[
					'label'  => $product->get_name(),
					'amount' => 1000,
				],
			],
			'total'        => [
				'label'  => 'Total',
				'amount' => 1000,
			],
		];

		$this->express_checkout_helper->expects( $this->once() )
			->method( 'build_display_items' )
			->willReturn( $display_items );

		try {
			$security_nonce       = wp_create_nonce( 'wc-stripe-add-to-cart' );
			$_REQUEST['security'] = $security_nonce;
			$_POST['security']    = $security_nonce;
			$_POST['product_id']  = $product->get_id();
			$_POST['qty']         = 1;

			WC()->session->init();
			WC()->cart->empty_cart();

			ob_start();
			$this->ajax_handler->ajax_add_to_cart();
			$output = ob_get_clean();
		} finally {
			WC()->cart->empty_cart();
			Ajax_Test_Helper::remove_hooks();
			unset( $_POST['product_id'], $_POST['qty'], $_POST['security'], $_REQUEST['security'] );
		}

		$response = json_decode( $output, true );

		$this->assertIsArray( $response );
		$this->assertSame( 'success', $response['result'] );
		$this->assertSame( $display_items['displayItems'], $response['displayItems'] );
		$this->assertSame( $display_items['total'], $response['total'] );
	}

	/**
	 * Test ajax_add_to_cart applies woocommerce_add_to_cart_validation exactly once.
	 *
	 * WooCommerce fires this filter in the callers of WC_Cart::add_to_cart() — WC_AJAX,
	 * WC_Form_Handler, the Store API — never inside add_to_cart() itself, so the explicit
	 * call here is the only one on this path. A second one would run third-party validators
	 * twice, against two different cart states.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ajax_add_to_cart_applies_validation_filter_once() {
		Ajax_Test_Helper::init_hooks();

		$product = WC_Helper_Product::create_simple_product();

		$this->express_checkout_helper->method( 'supported_product_types' )
			->willReturn( [ ProductType::SIMPLE ] );
		$this->express_checkout_helper->method( 'build_display_items' )
			->willReturn(
				[
					'displayItems' => [],
					'total'        => [
						'label'  => 'Total',
						'amount' => 1000,
					],
				]
			);

		// Record the arguments too: a bare call count could also be satisfied by an unrelated
		// firing, e.g. WC_Cart_Session::get_cart_from_session() restoring a stored cart.
		$calls   = [];
		$counter = static function ( $passed, $filtered_product_id = null, $filtered_qty = null ) use ( &$calls ) {
			$calls[] = [ $filtered_product_id, $filtered_qty ];
			return $passed;
		};

		add_filter( 'woocommerce_add_to_cart_validation', $counter, 10, 3 );

		try {
			$security_nonce       = wp_create_nonce( 'wc-stripe-add-to-cart' );
			$_REQUEST['security'] = $security_nonce;
			$_POST['security']    = $security_nonce;
			$_POST['product_id']  = $product->get_id();
			$_POST['qty']         = 1;

			WC()->session->init();
			WC()->cart->empty_cart();

			ob_start();
			$this->ajax_handler->ajax_add_to_cart();
			$output = ob_get_clean();

			$cart_count = WC()->cart->get_cart_contents_count();
		} finally {
			remove_filter( 'woocommerce_add_to_cart_validation', $counter );
			WC()->cart->empty_cart();
			Ajax_Test_Helper::remove_hooks();
			unset( $_POST['product_id'], $_POST['qty'], $_POST['security'], $_REQUEST['security'] );
		}

		$response = json_decode( $output, true );

		$this->assertSame( 'success', $response['result'], 'The add must succeed so the whole path is exercised.' );
		$this->assertSame( 1, $cart_count );
		$this->assertCount( 1, $calls, 'woocommerce_add_to_cart_validation must run exactly once per add.' );
		$this->assertSame( [ $product->get_id(), 1 ], $calls[0], 'The single call must be the handler\'s own, carrying the requested product and quantity.' );
	}

	/**
	 * Test ajax_get_selected_product_data returns data for a published catalog-hidden product.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ajax_get_selected_product_data_returns_catalog_hidden_product() {
		Ajax_Test_Helper::init_hooks();

		$product = WC_Helper_Product::create_simple_product();
		$product->set_catalog_visibility( 'hidden' );
		$product->save();

		$this->express_checkout_helper->method( 'is_invalid_subscription_product' )->willReturn( false );
		$this->express_checkout_helper->method( 'get_product_price' )->willReturn( 10.0 );
		$this->express_checkout_helper->method( 'get_taxes_like_cart' )->willReturn( [] );
		$this->express_checkout_helper->method( 'get_total_label' )->willReturn( 'Total' );

		try {
			$security_nonce       = wp_create_nonce( 'wc-stripe-get-selected-product-data' );
			$_REQUEST['security'] = $security_nonce;
			$_POST['security']    = $security_nonce;
			$_POST['product_id']  = $product->get_id();
			$_POST['qty']         = 1;

			WC()->session->init();

			ob_start();
			$this->ajax_handler->ajax_get_selected_product_data();
			$output = ob_get_clean();

			$response = json_decode( $output, true );
		} finally {
			Ajax_Test_Helper::remove_hooks();
			unset( $_POST['product_id'], $_POST['qty'], $_POST['security'], $_REQUEST['security'] );
		}

		$this->assertArrayHasKey( 'displayItems', $response, 'response: ' . wp_json_encode( $response ) );
		$this->assertSame( $product->get_name(), $response['displayItems'][0]['label'] );
		$this->assertSame( 1000, $response['displayItems'][0]['amount'] );
	}

	/**
	 * Test ajax_get_selected_product_data prices the variation the posted attributes select.
	 *
	 * @dataProvider provide_posted_variation_attributes
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 *
	 * @param array<string, string> $attributes      Posted attributes, as the variation form sends them.
	 * @param int                   $expected_amount Expected line amount in cents.
	 */
	public function test_ajax_get_selected_product_data_matches_posted_variation( array $attributes, int $expected_amount ) {
		Ajax_Test_Helper::init_hooks();

		$product = WC_Helper_Product::create_variation_product_with_non_ascii_attributes();

		$this->express_checkout_helper->method( 'is_invalid_subscription_product' )->willReturn( false );
		$this->express_checkout_helper->method( 'get_product_price' )->willReturnCallback(
			static function ( $priced_product ) {
				return (float) $priced_product->get_price();
			}
		);
		$this->express_checkout_helper->method( 'get_taxes_like_cart' )->willReturn( [] );
		$this->express_checkout_helper->method( 'get_total_label' )->willReturn( 'Total' );

		try {
			$security_nonce       = wp_create_nonce( 'wc-stripe-get-selected-product-data' );
			$_REQUEST['security'] = $security_nonce;
			$_POST['security']    = $security_nonce;
			$_POST['product_id']  = $product->get_id();
			$_POST['qty']         = 1;
			$_POST['attributes']  = wp_slash( $attributes );

			WC()->session->init();

			ob_start();
			$this->ajax_handler->ajax_get_selected_product_data();
			$output = ob_get_clean();

			$response = json_decode( $output, true );
		} finally {
			Ajax_Test_Helper::remove_hooks();
			unset( $_POST['product_id'], $_POST['qty'], $_POST['attributes'], $_POST['security'], $_REQUEST['security'] );
		}

		$this->assertArrayHasKey( 'displayItems', $response, 'response: ' . wp_json_encode( $response ) );
		$this->assertSame( $expected_amount, $response['displayItems'][0]['amount'] );
	}

	/**
	 * Data provider for {@see test_ajax_get_selected_product_data_matches_posted_variation()}.
	 *
	 * @return array<string, array{array<string, string>, int}>
	 */
	public function provide_posted_variation_attributes() {
		return [
			'percent-encoded global term slug' => [
				[
					'attribute_pa_shade' => '%e7%b6%a0',
					'attribute_label'    => '大',
				],
				2000,
			],
			'custom value with quotes'         => [
				[
					'attribute_pa_shade' => '%e7%b6%a0',
					'attribute_label'    => '5" wide',
				],
				3000,
			],
		];
	}

	/**
	 * Test ajax_add_to_cart adds the variation selected by a percent-encoded global term slug.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ajax_add_to_cart_matches_percent_encoded_term_slug() {
		Ajax_Test_Helper::init_hooks();

		$product = WC_Helper_Product::create_variation_product_with_non_ascii_attributes();

		$this->express_checkout_helper->method( 'build_display_items' )->willReturn( [] );

		try {
			$security_nonce       = wp_create_nonce( 'wc-stripe-add-to-cart' );
			$_REQUEST['security'] = $security_nonce;
			$_POST['security']    = $security_nonce;
			$_POST['product_id']  = $product->get_id();
			$_POST['qty']         = 1;
			$_POST['attributes']  = [
				'attribute_pa_shade' => '%e7%b6%a0',
				'attribute_label'    => '大',
			];

			WC()->session->init();
			WC()->cart->empty_cart();

			ob_start();
			$this->ajax_handler->ajax_add_to_cart();
			ob_get_clean();

			$cart_item = current( WC()->cart->get_cart() );
		} finally {
			Ajax_Test_Helper::remove_hooks();
			unset( $_POST['product_id'], $_POST['qty'], $_POST['attributes'], $_POST['security'], $_REQUEST['security'] );
		}

		$this->assertIsArray( $cart_item );
		$this->assertSame( '20', $cart_item['data']->get_price() );
	}

	/**
	 * Test public products retain WooCommerce's exact remaining-stock feedback.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ajax_get_selected_product_data_preserves_remaining_stock_message() {
		Ajax_Test_Helper::init_hooks();

		$product = WC_Helper_Product::create_simple_product(
			true,
			[
				'manage_stock'   => true,
				'stock_quantity' => 7,
			]
		);

		$this->express_checkout_helper->method( 'is_invalid_subscription_product' )->willReturn( false );

		try {
			$security_nonce       = wp_create_nonce( 'wc-stripe-get-selected-product-data' );
			$_REQUEST['security'] = $security_nonce;
			$_POST['security']    = $security_nonce;
			$_POST['product_id']  = $product->get_id();
			$_POST['qty']         = 8;

			WC()->session->init();

			ob_start();
			$this->ajax_handler->ajax_get_selected_product_data();
			$output = ob_get_clean();

			$response = json_decode( $output, true );
		} finally {
			Ajax_Test_Helper::remove_hooks();
			unset( $_POST['product_id'], $_POST['qty'], $_POST['security'], $_REQUEST['security'] );
		}

		$this->assertStringContainsString( $product->get_name(), $response['error'] );
		$this->assertStringContainsString( '(7 remaining)', $response['error'] );
	}

	/**
	 * Test ajax_add_to_cart honors WooCommerce validation before mutating the cart.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ajax_add_to_cart_honors_woocommerce_validation() {
		Ajax_Test_Helper::init_hooks();

		$product      = WC_Helper_Product::create_simple_product();
		$cart_product = WC_Helper_Product::create_simple_product(
			true,
			[ 'sku' => 'CART-VALIDATION' ]
		);
		$validation   = static function () {
			wc_add_notice( 'Rejected by WooCommerce validation.', 'error' );
			return false;
		};

		add_filter( 'woocommerce_add_to_cart_validation', $validation );

		try {
			$security_nonce       = wp_create_nonce( 'wc-stripe-add-to-cart' );
			$_REQUEST['security'] = $security_nonce;
			$_POST['security']    = $security_nonce;
			$_POST['product_id']  = $product->get_id();
			$_POST['qty']         = 1;

			WC()->session->init();
			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $cart_product->get_id() );

			ob_start();
			$this->ajax_handler->ajax_add_to_cart();
			$output = ob_get_clean();

			$response = json_decode( $output, true );
			$cart_ids = array_values( wp_list_pluck( WC()->cart->get_cart(), 'product_id' ) );
		} finally {
			remove_filter( 'woocommerce_add_to_cart_validation', $validation );
			WC()->cart->empty_cart();
			Ajax_Test_Helper::remove_hooks();
			unset( $_POST['product_id'], $_POST['qty'], $_POST['security'], $_REQUEST['security'] );
		}

		$this->assertFalse( $response['success'] );
		$this->assertSame( 'Rejected by WooCommerce validation.', $response['data']['message'] );
		$this->assertSame( [ $cart_product->get_id() ], $cart_ids );
	}

	/**
	 * Test ajax_get_selected_product_data taxes the full computed line total (quantity x price + add-ons),
	 * and shows no tax for a non-taxable product.
	 *
	 * The preview must tax the same amount it shows as the line item, matching how WooCommerce taxes
	 * quantity and add-on cost folded into the cart-item price; a tax-exempt product must show no tax.
	 *
	 * @dataProvider provide_full_line_tax_scenarios
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ajax_get_selected_product_data_taxes_full_line( $qty, $addon_value, $taxable, $expected_tax_base, $stubbed_tax, $expected_item_amount, $expected_tax_amount, $expected_total_amount ) {
		Ajax_Test_Helper::init_hooks();
		update_option( 'woocommerce_calc_taxes', 'yes' ); // WC_Product::is_taxable() requires taxes enabled.

		$product = WC_Helper_Product::create_simple_product();
		if ( ! $taxable ) {
			$product->set_tax_status( 'none' );
			$product->save();
		}

		$this->express_checkout_helper->method( 'is_invalid_subscription_product' )->willReturn( false );
		$this->express_checkout_helper->method( 'get_product_price' )->willReturn( 10.0 );
		$this->express_checkout_helper->method( 'get_total_label' )->willReturn( 'Total' );

		if ( $taxable ) {
			$this->express_checkout_helper->expects( $this->once() )
				->method( 'get_taxes_like_cart' )
				->with( $this->anything(), $expected_tax_base )
				->willReturn( [ $stubbed_tax ] );
		} else {
			$this->express_checkout_helper->expects( $this->never() )->method( 'get_taxes_like_cart' );
		}

		try {
			$security_nonce       = wp_create_nonce( 'wc-stripe-get-selected-product-data' );
			$_REQUEST['security'] = $security_nonce;
			$_POST['security']    = $security_nonce;
			$_POST['product_id']  = $product->get_id();
			$_POST['qty']         = $qty;
			$_POST['addon_value'] = $addon_value;

			WC()->session->init();

			ob_start();
			$this->ajax_handler->ajax_get_selected_product_data();
			$output = ob_get_clean();

			$response = json_decode( $output, true );
		} finally {
			Ajax_Test_Helper::remove_hooks();
			unset( $_POST['product_id'], $_POST['qty'], $_POST['addon_value'], $_POST['security'], $_REQUEST['security'] );
		}

		$this->assertIsArray( $response );
		$this->assertArrayHasKey( 'displayItems', $response, 'response: ' . wp_json_encode( $response ) );
		$this->assertSame( $expected_item_amount, $response['displayItems'][0]['amount'] );

		// Match the tax line by label rather than position, so this is robust to item ordering and
		// can assert a non-taxable product shows no tax line at all.
		$tax_items = array_values(
			array_filter(
				$response['displayItems'],
				static function ( $item ) {
					return isset( $item['label'] ) && __( 'Tax', 'woocommerce-gateway-stripe' ) === $item['label'];
				}
			)
		);
		if ( null !== $expected_tax_amount ) {
			$this->assertCount( 1, $tax_items, 'Exactly one tax line should be shown.' );
			$this->assertSame( $expected_tax_amount, $tax_items[0]['amount'] );
		} else {
			$this->assertCount( 0, $tax_items, 'A non-taxable product must show no tax line.' );
		}
		$this->assertSame( $expected_total_amount, $response['total']['amount'] );
	}

	/**
	 * Data provider for test_ajax_get_selected_product_data_taxes_full_line.
	 *
	 * Product price is stubbed at $10. Columns: quantity, posted add-on value, whether the product is
	 * taxable, expected tax base passed to get_taxes_like_cart() (null when it is skipped), the stubbed
	 * tax it returns (null when skipped), then expected line-item / tax / total amounts in minor units.
	 * A null expected tax means no tax line should be shown.
	 *
	 * @return array
	 */
	public function provide_full_line_tax_scenarios() {
		return [
			'multiple quantity, no add-on'        => [ 3, 0, true, 30.0, 3.0, 3000, 300, 3300 ],
			'single quantity with taxable add-on' => [ 1, 5, true, 15.0, 1.5, 1500, 150, 1650 ],
			'non-taxable product shows no tax'    => [ 1, 5, false, null, null, 1500, null, 1500 ],
		];
	}

	/**
	 * Test ajax_add_to_cart preserves decimal quantities on stores that allow them.
	 *
	 * Stores that sell by fractional units (e.g. fabric by the metre) enable decimal
	 * quantities by filtering `woocommerce_stock_amount`. The express checkout
	 * add-to-cart handler must route the posted quantity through wc_stock_amount()
	 * so those fractional values are kept rather than truncated to an integer.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ajax_add_to_cart_preserves_decimal_quantity() {
		Ajax_Test_Helper::init_hooks();

		// Simulate a decimal-quantity plugin: swap the default integer stock-amount
		// filter for a float one. This mirrors what such plugins actually do
		// (remove_filter intval / add_filter floatval).
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		$product = WC_Helper_Product::create_simple_product();

		$this->express_checkout_helper->expects( $this->once() )
			->method( 'supported_product_types' )
			->willReturn( [ ProductType::SIMPLE ] );

		$this->express_checkout_helper->expects( $this->once() )
			->method( 'build_display_items' )
			->willReturn(
				[
					'displayItems' => [],
					'total'        => [
						'label'  => 'Total',
						'amount' => 0,
					],
				]
			);

		$cart_quantity = null;
		$cart_count    = 0;
		$output        = '';

		try {
			$security_nonce       = wp_create_nonce( 'wc-stripe-add-to-cart' );
			$_REQUEST['security'] = $security_nonce;
			$_POST['security']    = $security_nonce;
			$_POST['product_id']  = $product->get_id();
			$_POST['qty']         = '0.25';

			WC()->session->init();
			WC()->cart->empty_cart();

			ob_start();
			$this->ajax_handler->ajax_add_to_cart();
			$output = ob_get_clean();

			$cart_items    = WC()->cart->get_cart();
			$cart_count    = count( $cart_items );
			$first_item    = reset( $cart_items );
			$cart_quantity = $first_item ? $first_item['quantity'] : null;
		} finally {
			remove_filter( 'woocommerce_stock_amount', 'floatval' );
			add_filter( 'woocommerce_stock_amount', 'intval' );
			WC()->cart->empty_cart();
			Ajax_Test_Helper::remove_hooks();
			unset( $_POST['product_id'], $_POST['qty'], $_POST['security'], $_REQUEST['security'] );
		}

		$this->assertSame( 1, $cart_count, 'Exactly one item should be added to the cart. Handler output: ' . $output );
		$this->assertEqualsWithDelta( 0.25, $cart_quantity, 0.0001, 'Decimal quantity should be preserved, not truncated to an integer.' );
	}

	/**
	 * Test ajax_add_to_cart does not add a zero/negative quantity. wc_stock_amount()
	 * (unlike the previous absint()) can return a non-positive value, so the handler
	 * clamps it to zero, which WooCommerce then declines to add to the cart.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ajax_add_to_cart_does_not_add_non_positive_quantity() {
		Ajax_Test_Helper::init_hooks();

		$product = WC_Helper_Product::create_simple_product();

		$this->express_checkout_helper->method( 'supported_product_types' )
			->willReturn( [ ProductType::SIMPLE ] );
		$this->express_checkout_helper->method( 'build_display_items' )
			->willReturn(
				[
					'displayItems' => [],
					'total'        => [
						'label'  => 'Total',
						'amount' => 0,
					],
				]
			);

		$cart_count = null;

		try {
			$security_nonce       = wp_create_nonce( 'wc-stripe-add-to-cart' );
			$_REQUEST['security'] = $security_nonce;
			$_POST['security']    = $security_nonce;
			$_POST['product_id']  = $product->get_id();
			$_POST['qty']         = '-1';

			WC()->session->init();
			WC()->cart->empty_cart();

			ob_start();
			$this->ajax_handler->ajax_add_to_cart();
			ob_get_clean();

			$cart_count = WC()->cart->get_cart_contents_count();
		} finally {
			WC()->cart->empty_cart();
			Ajax_Test_Helper::remove_hooks();
			unset( $_POST['product_id'], $_POST['qty'], $_POST['security'], $_REQUEST['security'] );
		}

		$this->assertSame( 0, $cart_count, 'A non-positive quantity should be clamped to zero and not added to the cart.' );
	}

	/**
	 * Test ajax_get_selected_product_data keeps a decimal quantity in its price math.
	 *
	 * This handler feeds the express-checkout button preview ($total = $qty * $price),
	 * so a truncated quantity would show the wrong amount.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ajax_get_selected_product_data_preserves_decimal_quantity() {
		Ajax_Test_Helper::init_hooks();

		// Simulate a decimal-quantity plugin (see note in the add-to-cart test above).
		remove_filter( 'woocommerce_stock_amount', 'intval' );
		add_filter( 'woocommerce_stock_amount', 'floatval' );

		$product = WC_Helper_Product::create_simple_product();

		$this->express_checkout_helper->method( 'is_invalid_subscription_product' )->willReturn( false );
		$this->express_checkout_helper->method( 'get_product_price' )->willReturn( 10.0 );
		$this->express_checkout_helper->method( 'get_taxes_like_cart' )->willReturn( [] );
		$this->express_checkout_helper->method( 'get_total_label' )->willReturn( 'Total' );

		try {
			$security_nonce       = wp_create_nonce( 'wc-stripe-get-selected-product-data' );
			$_REQUEST['security'] = $security_nonce;
			$_POST['security']    = $security_nonce;
			$_POST['product_id']  = $product->get_id();
			$_POST['qty']         = '0.25';

			WC()->session->init();

			ob_start();
			$this->ajax_handler->ajax_get_selected_product_data();
			$output = ob_get_clean();

			$response = json_decode( $output, true );
		} finally {
			remove_filter( 'woocommerce_stock_amount', 'floatval' );
			add_filter( 'woocommerce_stock_amount', 'intval' );
			Ajax_Test_Helper::remove_hooks();
			unset( $_POST['product_id'], $_POST['qty'], $_POST['security'], $_REQUEST['security'] );
		}

		// 0.25 x $10 = $2.50 = 250 minor units; a truncated quantity would yield 0.
		$this->assertIsArray( $response );
		$this->assertArrayHasKey( 'displayItems', $response, 'response: ' . wp_json_encode( $response ) );
		$this->assertSame( 250, $response['displayItems'][0]['amount'] );
	}

	/**
	 * Test ajax_get_selected_product_data clamps a zero/negative quantity to zero, so the
	 * preview total can never go negative.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ajax_get_selected_product_data_clamps_non_positive_quantity() {
		Ajax_Test_Helper::init_hooks();

		$product = WC_Helper_Product::create_simple_product();

		$this->express_checkout_helper->method( 'is_invalid_subscription_product' )->willReturn( false );
		$this->express_checkout_helper->method( 'get_product_price' )->willReturn( 10.0 );
		$this->express_checkout_helper->method( 'get_taxes_like_cart' )->willReturn( [] );
		$this->express_checkout_helper->method( 'get_total_label' )->willReturn( 'Total' );

		try {
			$security_nonce       = wp_create_nonce( 'wc-stripe-get-selected-product-data' );
			$_REQUEST['security'] = $security_nonce;
			$_POST['security']    = $security_nonce;
			$_POST['product_id']  = $product->get_id();
			$_POST['qty']         = '-1';

			WC()->session->init();

			ob_start();
			$this->ajax_handler->ajax_get_selected_product_data();
			$output = ob_get_clean();

			$response = json_decode( $output, true );
		} finally {
			Ajax_Test_Helper::remove_hooks();
			unset( $_POST['product_id'], $_POST['qty'], $_POST['security'], $_REQUEST['security'] );
		}

		// -1 is clamped to 0, so the preview shows $0 rather than a negative amount.
		$this->assertIsArray( $response );
		$this->assertArrayHasKey( 'displayItems', $response, 'response: ' . wp_json_encode( $response ) );
		$this->assertSame( 0, $response['displayItems'][0]['amount'] );
		$this->assertSame( 0, $response['total']['amount'] );
	}

	/**
	 * Create a product matching an unavailable storefront scenario.
	 *
	 * @param string $scenario Product availability scenario.
	 * @return WC_Product|false
	 */
	private function create_product_for_availability_scenario( $scenario ) {
		if ( 'missing' === $scenario ) {
			return false;
		}

		$product = WC_Helper_Product::create_simple_product();

		if ( 'password-protected' === $scenario ) {
			$product->set_post_password( 'secret' );
		} else {
			$product->set_status( $scenario );
		}

		$product->save();

		return $product;
	}

	/**
	 * Builds an ajax handler backed by a helper that only stubs
	 * is_express_checkout_context(), so the real state/postcode normalization runs.
	 *
	 * @param bool $is_express_context Value is_express_checkout_context() should return.
	 *
	 * @return WC_Stripe_Express_Checkout_Ajax_Handler
	 */
	private function get_ajax_handler_with_real_normalization( $is_express_context ) {
		$helper = $this->createPartialMock(
			WC_Stripe_Express_Checkout_Helper::class,
			[ 'is_express_checkout_context' ]
		);
		$helper->method( 'is_express_checkout_context' )->willReturn( $is_express_context );

		return new WC_Stripe_Express_Checkout_Ajax_Handler( $helper );
	}

	/**
	 * The update-customer route normalizes a redacted Apple Pay / Google Pay
	 * shipping address (long state name + truncated postcode) so the Store API
	 * doesn't reject it, and registers the postcode-validation bypass.
	 */
	public function test_tokenized_cart_normalizes_redacted_shipping_address_on_update_customer() {
		$ajax_handler = $this->get_ajax_handler_with_real_normalization( true );

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/update-customer' );
		$request->set_param(
			'shipping_address',
			[
				'country'  => 'CA',
				'state'    => 'Ontario',
				'postcode' => 'E2L',
				'city'     => 'Toronto',
			]
		);

		try {
			$result = $ajax_handler->tokenized_cart_store_api_address_normalization( null, null, $request );

			$shipping = $request->get_param( 'shipping_address' );

			$this->assertNull( $result );
			$this->assertSame( 'ON', $shipping['state'] );
			// Padded with `0`, not `*`, so it survives WC_Validation::is_postcode()'s char check.
			$this->assertSame( 'E2L000', $shipping['postcode'] );
			$this->assertSame(
				10,
				has_filter( 'woocommerce_validate_postcode', [ $ajax_handler, 'maybe_skip_postcode_validation' ] )
			);
			// Root-cause guard: a `*`-padded value would fail before the bypass filter runs.
			$this->assertTrue( WC_Validation::is_postcode( $shipping['postcode'], 'CA' ) );
		} finally {
			remove_filter( 'woocommerce_validate_postcode', [ $ajax_handler, 'maybe_skip_postcode_validation' ], 10 );
		}
	}

	/**
	 * Outside an express checkout context the request is left untouched and the
	 * postcode-validation bypass is not registered.
	 */
	public function test_tokenized_cart_leaves_request_untouched_when_not_express_context() {
		$ajax_handler = $this->get_ajax_handler_with_real_normalization( false );

		$address = [
			'country'  => 'CA',
			'state'    => 'Ontario',
			'postcode' => 'E2L',
		];
		$request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/update-customer' );
		$request->set_param( 'shipping_address', $address );

		$result = $ajax_handler->tokenized_cart_store_api_address_normalization( null, null, $request );

		$this->assertNull( $result );
		$this->assertSame( $address, $request->get_param( 'shipping_address' ) );
		$this->assertFalse(
			has_filter( 'woocommerce_validate_postcode', [ $ajax_handler, 'maybe_skip_postcode_validation' ] )
		);
	}

	/**
	 * On routes other than update-customer the postcode is not padded and the
	 * validation bypass is not registered (the location is already set by then).
	 */
	public function test_tokenized_cart_does_not_pad_postcode_on_other_routes() {
		$ajax_handler = $this->get_ajax_handler_with_real_normalization( true );

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/select-shipping-rate' );
		$request->set_param(
			'shipping_address',
			[
				'country'  => 'CA',
				'state'    => 'Ontario',
				'postcode' => 'E2L',
			]
		);

		$ajax_handler->tokenized_cart_store_api_address_normalization( null, null, $request );

		$shipping = $request->get_param( 'shipping_address' );

		// State is still normalized, but the redacted postcode is left as-is.
		$this->assertSame( 'ON', $shipping['state'] );
		$this->assertSame( 'E2L', $shipping['postcode'] );
		$this->assertFalse(
			has_filter( 'woocommerce_validate_postcode', [ $ajax_handler, 'maybe_skip_postcode_validation' ] )
		);
	}

	/**
	 * The shipping rate lookup runs the address filter, so a store can supply a
	 * region the wallet does not send and get that region's shipping zone.
	 */
	public function test_tokenized_cart_runs_address_filter_on_update_customer() {
		$ajax_handler = $this->get_ajax_handler_with_real_normalization( true );

		$sent_address = [
			'country'  => 'GR',
			'state'    => '',
			'postcode' => '19009',
			'city'     => 'Rafina',
		];
		$request      = new WP_REST_Request( 'POST', '/wc/store/v1/cart/update-customer' );
		$request->set_param( 'shipping_address', $sent_address );

		$filter_arguments = [];
		add_filter(
			'wc_stripe_express_checkout_normalize_address',
			function ( $normalized_data, $data ) use ( &$filter_arguments ) {
				$filter_arguments[]                           = [ $normalized_data, $data ];
				$normalized_data['shipping_address']['state'] = 'I';
				return $normalized_data;
			},
			10,
			2
		);

		$ajax_handler->tokenized_cart_store_api_address_normalization( null, null, $request );

		$this->assertSame(
			[ [ [ 'shipping_address' => $sent_address ], [ 'shipping_address' => $sent_address ] ] ],
			$filter_arguments
		);
		$this->assertSame(
			array_merge( $sent_address, [ 'state' => 'I' ] ),
			$request->get_param( 'shipping_address' )
		);
	}

	/**
	 * The filter sees the redacted postcode the wallet sent, and the padding
	 * that lets a redacted postcode through validation applies to its result.
	 */
	public function test_tokenized_cart_pads_postcode_after_address_filter() {
		$ajax_handler = $this->get_ajax_handler_with_real_normalization( true );

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/update-customer' );
		$request->set_param(
			'shipping_address',
			[
				'country'  => 'CA',
				'state'    => 'Ontario',
				'postcode' => 'E2L',
			]
		);

		$filtered_postcode = null;
		add_filter(
			'wc_stripe_express_checkout_normalize_address',
			function ( $normalized_data ) use ( &$filtered_postcode ) {
				$filtered_postcode                               = $normalized_data['shipping_address']['postcode'];
				$normalized_data['shipping_address']['postcode'] = 'K1A';
				return $normalized_data;
			}
		);

		$ajax_handler->tokenized_cart_store_api_address_normalization( null, null, $request );

		$this->assertSame( 'E2L', $filtered_postcode );
		$this->assertSame( 'K1A000', $request->get_param( 'shipping_address' )['postcode'] );
	}

	/**
	 * Before payment the wallet sends every address field, with the street and
	 * name fields empty. Those empty fields must reach the Store API unchanged,
	 * and a callback must still be able to clear a field with an empty string.
	 *
	 * @param array $sent_address     Shipping address as the client sends it.
	 * @param array $filtered_fields  Fields the filter callback changes.
	 * @param array $expected_address Shipping address expected on the request.
	 *
	 * @dataProvider provide_redacted_shipping_addresses
	 */
	public function test_tokenized_cart_filters_redacted_shipping_address( $sent_address, $filtered_fields, $expected_address ) {
		$ajax_handler = $this->get_ajax_handler_with_real_normalization( true );

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/update-customer' );
		$request->set_param( 'shipping_address', $sent_address );

		add_filter(
			'wc_stripe_express_checkout_normalize_address',
			function ( $normalized_data ) use ( $filtered_fields ) {
				$normalized_data['shipping_address'] = array_merge( $normalized_data['shipping_address'], $filtered_fields );
				return $normalized_data;
			}
		);

		$ajax_handler->tokenized_cart_store_api_address_normalization( null, null, $request );

		$this->assertSame( $expected_address, $request->get_param( 'shipping_address' ) );
	}

	/**
	 * Data provider for test_tokenized_cart_filters_redacted_shipping_address.
	 *
	 * @return array
	 */
	public function provide_redacted_shipping_addresses() {
		$redacted_address = [
			'first_name' => '',
			'last_name'  => '',
			'company'    => '',
			'address_1'  => '',
			'address_2'  => '',
			'city'       => 'Rafina',
			'state'      => '',
			'postcode'   => '19009',
			'country'    => 'GR',
		];

		return [
			'callback changes nothing'                     => [
				'sent_address'     => $redacted_address,
				'filtered_fields'  => [],
				'expected_address' => $redacted_address,
			],
			'callback adds the region'                     => [
				'sent_address'     => $redacted_address,
				'filtered_fields'  => [ 'state' => 'I' ],
				'expected_address' => array_merge( $redacted_address, [ 'state' => 'I' ] ),
			],
			'callback clears a field with an empty string' => [
				'sent_address'     => $redacted_address,
				'filtered_fields'  => [ 'city' => '' ],
				'expected_address' => array_merge( $redacted_address, [ 'city' => '' ] ),
			],
			'truncated UK postcode is still padded'        => [
				'sent_address'     => array_merge(
					$redacted_address,
					[
						'city'     => 'London',
						'postcode' => 'N1',
						'country'  => 'GB',
					]
				),
				'filtered_fields'  => [],
				'expected_address' => array_merge(
					$redacted_address,
					[
						'city'     => 'London',
						'postcode' => 'N1 000',
						'country'  => 'GB',
					]
				),
			],
		];
	}

	/**
	 * Sends the wallet's redacted shipping address through the real Store API
	 * update-customer route, so the filtered address is the one WooCommerce
	 * validates and prices shipping for.
	 *
	 * @param array       $sent_fields      Fields that differ from the redacted Greek address.
	 * @param array       $filtered_fields  Fields the filter callback changes.
	 * @param int         $expected_status  Expected response status.
	 * @param array       $expected_fields  Shipping address fields expected in the response.
	 * @param string|null $expected_rate    Name of the shipping rate expected in the response.
	 *
	 * @dataProvider provide_update_customer_requests
	 */
	public function test_update_customer_request_prices_shipping_for_filtered_address( $sent_fields, $filtered_fields, $expected_status, $expected_fields, $expected_rate ) {
		$attica_zone = new WC_Shipping_Zone();
		$attica_zone->set_zone_name( 'Attica' );
		$attica_zone->add_location( 'GR:I', 'state' );
		$attica_zone->save();
		$this->add_flat_rate( $attica_zone, 'Attica rate' );
		$this->add_flat_rate( new WC_Shipping_Zone( 0 ), 'Fallback rate' );

		$this->get_ajax_handler_with_real_normalization( true )->init();
		add_filter(
			'wc_stripe_express_checkout_normalize_address',
			function ( $normalized_data ) use ( $filtered_fields ) {
				$normalized_data['shipping_address'] = array_merge( $normalized_data['shipping_address'], $filtered_fields );
				return $normalized_data;
			}
		);

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/update-customer' );
		$request->set_header( 'Nonce', wp_create_nonce( 'wc_store_api' ) );
		$request->set_param(
			'shipping_address',
			array_merge(
				[
					'first_name' => '',
					'last_name'  => '',
					'company'    => '',
					'address_1'  => '',
					'address_2'  => '',
					'city'       => 'Rafina',
					'state'      => '',
					'postcode'   => '19009',
					'country'    => 'GR',
				],
				$sent_fields
			)
		);

		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( WC_Helper_Product::create_simple_product()->get_id() );

		try {
			$response = rest_do_request( $request );
			$cart     = json_decode( wp_json_encode( $response->get_data() ), true );
		} finally {
			WC()->cart->empty_cart();
		}

		$this->assertSame( $expected_status, $response->get_status() );

		if ( 200 !== $expected_status ) {
			return;
		}

		$this->assertSame( $expected_fields, array_intersect_key( $cart['shipping_address'], $expected_fields ) );
		$this->assertSame( [ $expected_rate ], array_column( $cart['shipping_rates'][0]['shipping_rates'], 'name' ) );
	}

	/**
	 * Data provider for test_update_customer_request_prices_shipping_for_filtered_address.
	 *
	 * @return array
	 */
	public function provide_update_customer_requests() {
		return [
			'no region gets the fallback zone'        => [
				'sent_fields'     => [],
				'filtered_fields' => [],
				'expected_status' => 200,
				'expected_fields' => [ 'state' => '' ],
				'expected_rate'   => 'Fallback rate',
			],
			'callback region code gets its zone'      => [
				'sent_fields'     => [],
				'filtered_fields' => [ 'state' => 'I' ],
				'expected_status' => 200,
				'expected_fields' => [
					'city'     => 'Rafina',
					'state'    => 'I',
					'postcode' => '19009',
				],
				'expected_rate'   => 'Attica rate',
			],
			'callback region name gets its zone'      => [
				'sent_fields'     => [],
				'filtered_fields' => [ 'state' => 'Attica' ],
				'expected_status' => 200,
				'expected_fields' => [ 'state' => 'I' ],
				'expected_rate'   => 'Attica rate',
			],
			'callback clears the city'                => [
				'sent_fields'     => [],
				'filtered_fields' => [ 'city' => '' ],
				'expected_status' => 200,
				'expected_fields' => [
					'city'  => '',
					'state' => '',
				],
				'expected_rate'   => 'Fallback rate',
			],
			'callback region that does not exist'     => [
				'sent_fields'     => [],
				'filtered_fields' => [ 'state' => 'ZZ' ],
				'expected_status' => 400,
				'expected_fields' => [],
				'expected_rate'   => null,
			],
			'truncated UK postcode passes validation' => [
				'sent_fields'     => [
					'city'     => 'London',
					'postcode' => 'N1',
					'country'  => 'GB',
				],
				'filtered_fields' => [],
				'expected_status' => 200,
				'expected_fields' => [
					'postcode' => 'N1 000',
					'country'  => 'GB',
				],
				'expected_rate'   => 'Fallback rate',
			],
		];
	}

	/**
	 * Adds a flat rate shipping method to a zone.
	 *
	 * @param WC_Shipping_Zone $zone  Shipping zone.
	 * @param string           $title Rate name.
	 *
	 * @return void
	 */
	private function add_flat_rate( WC_Shipping_Zone $zone, $title ) {
		$instance_id = $zone->add_shipping_method( 'flat_rate' );
		update_option(
			"woocommerce_flat_rate_{$instance_id}_settings",
			[
				'title'      => $title,
				'tax_status' => 'none',
				'cost'       => '5',
			]
		);
	}

	/**
	 * Routes other than update-customer receive an address the client already
	 * passed through the filter, so running it again would apply it twice.
	 *
	 * @param string $route Store API route.
	 *
	 * @dataProvider provide_routes_that_skip_the_address_filter
	 */
	public function test_tokenized_cart_skips_address_filter_on_other_routes( $route ) {
		$ajax_handler = $this->get_ajax_handler_with_real_normalization( true );

		$address = [
			'country' => 'GR',
			'state'   => '',
		];
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_param( 'shipping_address', $address );

		$filter = new MockAction();
		add_filter( 'wc_stripe_express_checkout_normalize_address', [ $filter, 'filter' ] );

		$ajax_handler->tokenized_cart_store_api_address_normalization( null, null, $request );

		$this->assertSame( 0, $filter->get_call_count() );
		$this->assertSame( $address, $request->get_param( 'shipping_address' ) );
	}

	/**
	 * Data provider for test_tokenized_cart_skips_address_filter_on_other_routes.
	 *
	 * @return array
	 */
	public function provide_routes_that_skip_the_address_filter() {
		return [
			'checkout'             => [ '/wc/store/v1/checkout' ],
			'pay for order'        => [ '/wc/store/v1/checkout/123' ],
			'select shipping rate' => [ '/wc/store/v1/cart/select-shipping-rate' ],
		];
	}

	/**
	 * A callback can return anything. The malformed parts of its result are
	 * dropped and the sent values kept, so the rate lookup still works.
	 *
	 * @param mixed $filter_result    Value the filter callback returns.
	 * @param array $expected_address Shipping address expected on the request.
	 *
	 * @dataProvider provide_malformed_address_filter_results
	 */
	public function test_tokenized_cart_keeps_sent_address_when_filter_result_is_malformed( $filter_result, $expected_address ) {
		$ajax_handler = $this->get_ajax_handler_with_real_normalization( true );

		$request = new WP_REST_Request( 'POST', '/wc/store/v1/cart/update-customer' );
		$request->set_param(
			'shipping_address',
			[
				'country'  => 'GR',
				'state'    => '',
				'postcode' => '19009',
			]
		);

		add_filter(
			'wc_stripe_express_checkout_normalize_address',
			function () use ( $filter_result ) {
				return $filter_result;
			}
		);

		$ajax_handler->tokenized_cart_store_api_address_normalization( null, null, $request );

		$this->assertSame( $expected_address, $request->get_param( 'shipping_address' ) );
		$this->assertNull( $request->get_param( 'billing_address' ) );
	}

	/**
	 * Data provider for test_tokenized_cart_keeps_sent_address_when_filter_result_is_malformed.
	 *
	 * @return array
	 */
	public function provide_malformed_address_filter_results() {
		$sent_address = [
			'country'  => 'GR',
			'state'    => '',
			'postcode' => '19009',
		];

		return [
			'not an array'                          => [
				'filter_result'    => null,
				'expected_address' => $sent_address,
			],
			'address is not an array'               => [
				'filter_result'    => [ 'shipping_address' => 'I' ],
				'expected_address' => $sent_address,
			],
			'address is missing'                    => [
				'filter_result'    => [],
				'expected_address' => $sent_address,
			],
			'non-string field keeps the sent value' => [
				'filter_result'    => [
					'shipping_address' => [
						'country'  => 'GR',
						'state'    => [ 'I' ],
						'postcode' => 19009,
					],
				],
				'expected_address' => $sent_address,
			],
			'removed field keeps the sent value'    => [
				'filter_result'    => [
					'shipping_address' => [
						'country' => 'GR',
						'state'   => 'I',
					],
				],
				'expected_address' => array_merge( $sent_address, [ 'state' => 'I' ] ),
			],
			'address the request did not carry'     => [
				'filter_result'    => [
					'shipping_address' => $sent_address,
					'billing_address'  => [
						'country' => 'GR',
						'state'   => 'I',
					],
				],
				'expected_address' => $sent_address,
			],
		];
	}

	/**
	 * Test maybe_skip_postcode_validation.
	 *
	 * @param bool   $valid    Incoming validity.
	 * @param string $postcode Postcode under validation.
	 * @param string $country  Country code.
	 * @param bool   $expected Expected validity.
	 *
	 * @dataProvider provide_test_maybe_skip_postcode_validation
	 */
	public function test_maybe_skip_postcode_validation( $valid, $postcode, $country, $expected ) {
		$this->assertSame(
			$expected,
			$this->ajax_handler->maybe_skip_postcode_validation( $valid, $postcode, $country )
		);
	}

	/**
	 * Data provider for test_maybe_skip_postcode_validation.
	 *
	 * @return array
	 */
	public function provide_test_maybe_skip_postcode_validation() {
		return [
			'CA redacted padded postcode bypasses validation'   => [
				'valid'    => false,
				'postcode' => 'E2L000',
				'country'  => 'CA',
				'expected' => true,
			],
			'GB redacted padded postcode bypasses validation'   => [
				'valid'    => false,
				'postcode' => 'N1 000',
				'country'  => 'GB',
				'expected' => true,
			],
			'CA real postcode keeps original (invalid) result'  => [
				'valid'    => false,
				'postcode' => 'K1A 0B1',
				'country'  => 'CA',
				'expected' => false,
			],
			'CA real postcode keeps original (valid) result'    => [
				'valid'    => true,
				'postcode' => 'K1A 0B1',
				'country'  => 'CA',
				'expected' => true,
			],
			'Other country is unaffected even when ending in 0' => [
				'valid'    => false,
				'postcode' => '12340',
				'country'  => 'US',
				'expected' => false,
			],
		];
	}


	/**
	 * The deprecated cart details endpoint is still reachable by third-party scripts, so a
	 * cart total Stripe cannot charge must answer with an error instead of a fatal.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_ajax_get_cart_details_rejects_oversized_total() {
		$this->setExpectedDeprecated( 'WC_Stripe_Express_Checkout_Ajax_Handler::ajax_get_cart_details' );
		Ajax_Test_Helper::init_hooks();
		$ajax_handler = new WC_Stripe_Express_Checkout_Ajax_Handler( new WC_Stripe_Express_Checkout_Helper() );

		$product = WC_Helper_Product::create_simple_product();
		$product->set_regular_price( '184467440737095520.00' );
		$product->set_price( '184467440737095520.00' );
		$product->save();

		try {
			$security_nonce       = wp_create_nonce( 'wc-stripe-get-cart-details' );
			$_REQUEST['security'] = $security_nonce;
			$_POST['security']    = $security_nonce;

			WC()->session->init();
			WC()->cart->empty_cart();
			WC()->cart->add_to_cart( $product->get_id() );

			ob_start();
			$ajax_handler->ajax_get_cart_details();
			$output = ob_get_clean();

			$response = json_decode( $output, true );
		} finally {
			WC()->cart->empty_cart();
			Ajax_Test_Helper::remove_hooks();
			unset( $_POST['security'], $_REQUEST['security'] );
		}

		$this->assertIsArray( $response );
		$this->assertFalse( $response['success'] );
		$this->assertSame( 'The amount is too large to process with this payment method.', $response['data']['message'] );
	}
}
