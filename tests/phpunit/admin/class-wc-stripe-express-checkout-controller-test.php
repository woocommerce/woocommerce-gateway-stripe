<?php

/**
 * WC_Stripe_Express_Checkout_Controller_Test class
 *
 * @package WooCommerce_Stripe/Tests/WP_UnitTestCase
 */
class WC_Stripe_Express_Checkout_Controller_Test extends WP_UnitTestCase {
	/**
	 * The controller instance.
	 *
	 * @var WC_Stripe_Express_Checkout_Controller
	 */
	protected WC_Stripe_Express_Checkout_Controller $controller;

	/**
	 * Test suite set up.
	 *
	 * @inheritDoc
	 */
	public function setUp(): void {
		parent::setUp();

		// Setup existing keys
		$settings                         = WC_Stripe_Helper::get_stripe_settings();
		$settings['publishable_key']      = 'original-live-key-9999';
		$settings['secret_key']           = '';
		$settings['test_publishable_key'] = 'original-test-key-9999';
		$settings['test_secret_key']      = '';
		WC_Stripe_Helper::update_main_stripe_settings( $settings );

		require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-express-checkout-controller.php';
		$this->controller = new WC_Stripe_Express_Checkout_Controller();
	}

	/**
	 * Tests for `admin_scripts` method.
	 *
	 * @return void
	 */
	public function test_admin_scripts(): void {
		$this->controller->admin_scripts();

		$this->assertTrue( wp_script_is( 'wc-stripe-express-checkout-settings', 'registered' ) );
		$this->assertTrue( wp_script_is( 'wc-stripe-express-checkout-settings', 'enqueued' ) );
		$this->assertTrue( wp_style_is( 'wc-stripe-express-checkout-settings', 'registered' ) );
		$this->assertTrue( wp_style_is( 'wc-stripe-express-checkout-settings', 'enqueued' ) );
	}

	/**
	 * The settings page simulator relies on these gate params being localized; assert they ship.
	 *
	 * @return void
	 */
	public function test_admin_scripts_localizes_simulator_gate_params(): void {
		$this->controller->admin_scripts();

		$data = wp_scripts()->get_data( 'wc-stripe-express-checkout-settings', 'data' );

		$this->assertIsString( $data );
		$this->assertStringContainsString( 'is_account_connected', $data );
		$this->assertStringContainsString( 'is_https', $data );
		$this->assertStringContainsString( 'is_test_mode', $data );
	}

	/**
	 * Tests for `admin_options` method.
	 *
	 * @return void
	 */
	public function test_admin_options(): void {
		ob_start();
		$this->controller->admin_options();
		$output = ob_get_clean();

		$this->assertStringContainsString( 'wc-admin-header', $output );
		$this->assertStringContainsString( 'wc-stripe-express-checkout-settings', $output );
	}
	/**
	 * The same assets serve separate wallet pages while old bookmarks remain usable.
	 *
	 * @since x.x.x
	 * @dataProvider wallet_page_provider
	 */
	public function test_wallet_page_context( string $area, string $wallet, string $heading ): void {
		$previous_get = $_GET;
		try {
			$_GET['area'] = $area;
			ob_start();
			$this->controller->admin_options();
			$output = ob_get_clean();
			$this->assertStringContainsString( 'data-wallet="' . $wallet . '"', $output );
			$this->assertStringContainsString( $heading, $output );
		} finally {
			$_GET = $previous_get;
		}
	}

	public function wallet_page_provider(): array {
		return [
			'Apple Pay'               => [ 'apple_pay', 'apple_pay', 'Customize Apple Pay' ],
			'Google Pay'              => [ 'google_pay', 'google_pay', 'Customize Google Pay' ],
			'legacy combined'         => [ 'express_checkout', '', 'Customize express checkouts' ],
			'legacy payment requests' => [ 'payment_requests', '', 'Customize express checkouts' ],
		];
	}
}
