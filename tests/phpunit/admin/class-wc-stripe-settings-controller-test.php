<?php

/**
 * This test makes assertions against the class WC_Stripe_Settings_Controller.
 *
 * @package WooCommerce_Stripe/Tests/WC_Stripe_Settings_Controller
 *
 * WC_Stripe_Settings_Controller unit tests.
 */
class WC_Stripe_Settings_Controller_Test extends WP_UnitTestCase {
	/**
	 * @var WC_Stripe_Settings_Controller
	 */
	private $controller;

	/**
	 * @var WC_Stripe_Account
	 */
	private $account;

	/**
	 * @var WC_Stripe_UPE_Payment_Gateway
	 */
	private $gateway;

	public function set_up() {
		parent::set_up();

		$this->account = $this->getMockBuilder( 'WC_Stripe_Account' )
									->disableOriginalConstructor()
									->getMock();

		require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-settings-controller.php';
		$this->gateway    = new WC_Stripe_UPE_Payment_Gateway();
		$this->controller = new WC_Stripe_Settings_Controller( $this->account, $this->gateway );
	}

	public function tear_down() {
		WC_Stripe_Helper::delete_main_stripe_settings();

		parent::tear_down();
	}

	/**
	 * Should print a placeholder div with id 'wc-stripe-account-settings-container'
	 */
	public function test_admin_options_when_stripe_is_connected() {
		$stripe_settings                         = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['enabled']              = 'yes';
		$stripe_settings['testmode']             = 'yes';
		$stripe_settings['test_publishable_key'] = 'pk_test_key';
		$stripe_settings['test_secret_key']      = 'sk_test_key';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		ob_start();
		$this->controller->admin_options( $this->gateway );
		$output = ob_get_clean();
		$this->assertStringMatchesFormat( '%aid="wc-stripe-account-settings-container"%a', $output );
	}

	/**
	 * Should print a placeholder div with id 'wc-stripe-new-account-container'
	 */
	public function test_admin_options_when_stripe_is_not_connected() {
		$stripe_settings                         = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['enabled']              = 'yes';
		$stripe_settings['testmode']             = 'yes';
		$stripe_settings['test_publishable_key'] = '';
		$stripe_settings['test_secret_key']      = '';
		$stripe_settings['publishable_key']      = '';
		$stripe_settings['secret_key']           = '';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		ob_start();
		$this->controller->admin_options( $this->gateway );
		$output = ob_get_clean();
		$this->assertStringMatchesFormat( '%aid="wc-stripe-new-account-container"%a', $output );
	}

	public function test_ajax_get_oauth_url_reports_expired_session_for_invalid_nonce() {
		$request_backup = $_REQUEST;
		$post_backup    = $_POST;

		try {
			$_REQUEST['nonce'] = 'invalid';
			$_POST['nonce']    = 'invalid';

			$response = $this->get_ajax_oauth_response();
		} finally {
			$_REQUEST = $request_backup;
			$_POST    = $post_backup;
		}

		$this->assertFalse( $response['success'] );
		$this->assertSame(
			'Your session has expired. Please reload the page and try again.',
			$response['data']['message']
		);
	}

	/**
	 * @dataProvider provide_oauth_connect_server_error_codes
	 */
	public function test_ajax_get_oauth_url_replaces_connect_server_errors_with_a_safe_message( string $error_code ) {
		$request_backup = $_REQUEST;
		$post_backup    = $_POST;
		$connect_backup = WC_Stripe::get_instance()->connect;

		try {
			wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

			$nonce             = wp_create_nonce( 'wc_stripe_get_oauth_url' );
			$_REQUEST['nonce'] = $nonce;
			$_POST['nonce']    = $nonce;
			$_POST['mode']     = 'test';

			$connect = $this->getMockBuilder( WC_Stripe_Connect::class )
				->disableOriginalConstructor()
				->onlyMethods( [ 'get_oauth_url' ] )
				->getMock();
			$connect->expects( $this->once() )
				->method( 'get_oauth_url' )
				->with( '', 'test' )
				->willReturn( new WP_Error( $error_code, 'Technical transport error.' ) );
			WC_Stripe::get_instance()->connect = $connect;

			$response = $this->get_ajax_oauth_response();
		} finally {
			WC_Stripe::get_instance()->connect = $connect_backup;
			wp_set_current_user( 0 );
			$_REQUEST = $request_backup;
			$_POST    = $post_backup;
		}

		$this->assertFalse( $response['success'] );
		$this->assertSame(
			'An issue occurred generating a connection to Stripe. Please try again.',
			$response['data']['message']
		);
	}

	public function provide_oauth_connect_server_error_codes(): array {
		return [
			'server error'          => [ 'wcc_server_error' ],
			'invalid content type'  => [ 'wcc_server_error_content_type' ],
			'empty response'        => [ 'wcc_server_empty_response' ],
			'server error response' => [ 'wcc_server_error_response' ],
		];
	}

	/**
	 * Test if `display_order_fee` and `display_order_payout` are called when viewing an order on the admin panel.
	 *
	 * @return void
	 */
	public function test_add_buttons_action_is_called_on_order_admin_page() {
		$order = WC_Helper_Order::create_order();

		$intent_id = 'pi_mock';
		WC_Stripe_Order_Helper::get_instance()->update_stripe_intent_id( $order, $intent_id );
		$order->save_meta_data();

		$intent = (object) [
			'id'     => 'pi_123',
			'status' => WC_Stripe_Intent_Status::REQUIRES_CAPTURE,
		];

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->onlyMethods( [ 'get_intent_from_order' ] )
			->getMock();

		$gateway->expects( $this->once() )
			->method( 'get_intent_from_order' )
			->with( $order )
			->willReturn( $intent );

		$controller = new WC_Stripe_Settings_Controller( $this->account, $gateway );

		ob_start();
		$controller->hide_refund_button_for_uncaptured_orders( $order );
		$output = ob_get_clean();
		$this->assertStringMatchesFormat( '%aclass="button button-disabled"%a', $output );
	}

	/**
	 * @dataProvider provide_test_admin_scripts_checkout_sessions_country_restrictions
	 */
	public function test_admin_scripts_sets_checkout_sessions_availability_with_country_restrictions(
		string $account_country,
		bool $is_checkout_sessions_feature_available,
		bool $expected_checkout_sessions_availability,
		?string $expected_adaptive_pricing_unavailable_reason = null
	): void {
		global $current_tab, $current_section;

		$wp_scripts_backup = $GLOBALS['wp_scripts'];

		try {
			// Avoid stacked `wp_localize_script` output from prior data-provider runs breaking JSON extraction.
			$GLOBALS['wp_scripts'] = new WP_Scripts();

			$current_tab     = 'checkout';
			$current_section = 'stripe';

			// is_checkout_sessions_available() requires PMC, OC, and automatic capture all enabled;
			// toggle PMC to drive the feature on/off for this data-provider row.
			$stripe_settings                               = WC_Stripe_Helper::get_stripe_settings();
			$stripe_settings['pmc_enabled']                = $is_checkout_sessions_feature_available ? 'yes' : 'no';
			$stripe_settings['optimized_checkout_element'] = 'yes';
			$stripe_settings['capture']                    = 'yes';
			$stripe_settings['testmode']                   = 'yes';
			WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

			$account = $this->getMockBuilder( WC_Stripe_Account::class )
				->disableOriginalConstructor()
				->getMock();
			$account->method( 'get_account_country' )->willReturn( $account_country );
			// Adaptive Pricing availability now also depends on webhooks; enable them so this test
			// isolates the country-restriction logic it covers.
			$original_webhook_settings = WC_Stripe::get_instance()->webhook_settings;
			$webhook_settings          = $this->createMock( WC_Stripe_Webhook_Settings::class );
			$webhook_settings->method( 'is_webhook_enabled' )->willReturn( true );
			WC_Stripe::get_instance()->webhook_settings = $webhook_settings;

			$stripe_singleton_account_backup   = WC_Stripe::get_instance()->account;
			WC_Stripe::get_instance()->account = $account;

			$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
				->disableOriginalConstructor()
				->onlyMethods(
					[
						'get_upe_enabled_payment_method_ids',
						'is_oc_enabled',
						'is_in_test_mode',
						'get_validated_option',
						'get_option',
					]
				)
				->getMock();
			$gateway->method( 'get_upe_enabled_payment_method_ids' )->willReturn( [] );
			$gateway->method( 'is_oc_enabled' )->willReturn( false );
			$gateway->method( 'is_in_test_mode' )->willReturn( false );
			$gateway->method( 'get_validated_option' )->with( 'optimized_checkout_layout' )->willReturn( 'accordion' );
			$gateway->method( 'get_option' )->willReturn( 'no' );

			$controller = new WC_Stripe_Settings_Controller( $account, $gateway );

			$controller->admin_scripts( 'woocommerce_page_wc-settings' );

			$localized_data = wp_scripts()->get_data( 'woocommerce_stripe_admin', 'data' );
			$this->assertIsString( $localized_data );
			$this->assertMatchesRegularExpression(
				'/wc_stripe_settings_params\s*=\s*(\{.*\});/s',
				$localized_data
			);
			preg_match( '/wc_stripe_settings_params\s*=\s*(\{.*\});/s', $localized_data, $matches );
			$params = json_decode( $matches[1], true );

			$this->assertIsArray( $params );
			$expected_cs_param = $expected_checkout_sessions_availability ? '1' : '';
			$this->assertSame( $expected_cs_param, $params['is_cs_available'] );
			$this->assertSame(
				$expected_adaptive_pricing_unavailable_reason,
				$params['adaptive_pricing_unavailable_reason']
			);
			$this->assertSame(
				WC_Stripe_Helper::get_available_store_currencies(),
				$params['available_store_currencies']
			);
			$this->assertSame( 'accordion', $params['oc_layout'] );
		} finally {
			if ( isset( $original_webhook_settings ) ) {
				WC_Stripe::get_instance()->webhook_settings = $original_webhook_settings;
			}
			if ( isset( $stripe_singleton_account_backup ) ) {
				WC_Stripe::get_instance()->account = $stripe_singleton_account_backup;
			}
			$GLOBALS['wp_scripts'] = $wp_scripts_backup;
			unset( $current_tab, $current_section );
		}
	}

	public function provide_test_admin_scripts_checkout_sessions_country_restrictions(): array {
		return [
			'US account + feature available'   => [ 'US', true, true, null ],
			'IN account + feature available'   => [ 'IN', true, false, 'account-country' ],
			'DE account + feature available'   => [ 'DE', true, true, null ],
			'US account + feature unavailable' => [ 'US', false, false, 'disabled' ],
		];
	}

	private function get_ajax_oauth_response(): array {
		Ajax_Test_Helper::init_hooks();

		try {
			ob_start();
			$this->controller->ajax_get_oauth_url();
			$output = ob_get_clean();
		} finally {
			Ajax_Test_Helper::remove_hooks();
		}

		return json_decode( $output, true );
	}

	/**
	 * The rebuilt UI takes over the main Stripe section as a full page, once keys exist and its bundle is built.
	 *
	 * @param bool   $flag_enabled     Whether the new settings UI flag is on.
	 * @param string $section          The current WooCommerce settings section.
	 * @param bool   $has_keys         Whether API keys are saved.
	 * @param bool   $expect_full_page Whether the full-page UI is expected.
	 *
	 * @dataProvider provide_test_full_page_settings_ui
	 */
	public function test_full_page_settings_ui( bool $flag_enabled, string $section, bool $has_keys, bool $expect_full_page ): void {
		global $current_tab, $current_section;

		$stripe_settings                         = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['testmode']             = 'yes';
		$stripe_settings['test_publishable_key'] = $has_keys ? 'pk_test_key' : '';
		$stripe_settings['test_secret_key']      = $has_keys ? 'sk_test_key' : '';
		$stripe_settings['publishable_key']      = '';
		$stripe_settings['secret_key']           = '';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$current_tab     = 'checkout';
		$current_section = $section;
		$filter          = $flag_enabled ? '__return_true' : '__return_false';
		add_filter( 'wc_stripe_new_settings_ui_enabled', $filter );
		$created_asset = $this->ensure_new_settings_ui_asset_exists();

		try {
			ob_start();
			$this->controller->admin_options( $this->gateway );
			$admin_options_output = ob_get_clean();

			ob_start();
			$this->controller->render_full_page_settings_ui();
			$full_page_output = ob_get_clean();

			$body_class        = $this->controller->add_full_page_body_class( 'existing-class' );
			$is_connected_page = $this->controller->maybe_disconnect_full_page_settings_ui( true );
		} finally {
			remove_filter( 'wc_stripe_new_settings_ui_enabled', $filter );
			$this->maybe_remove_new_settings_ui_asset( $created_asset );
			unset( $current_tab, $current_section );
		}

		// The container renders exactly once: outside WooCommerce's settings form for the full page, inside it otherwise.
		$this->assertSame( $expect_full_page, str_contains( $full_page_output, 'id="wc-stripe-account-settings-container"' ) );
		$this->assertSame( $expect_full_page, str_contains( $full_page_output, 'data-payments-url=' ) );
		$this->assertSame( $expect_full_page, '' === $admin_options_output );
		$this->assertSame( $expect_full_page, str_contains( $body_class, 'wc-stripe-settings-full-page' ) );
		$this->assertStringContainsString( 'existing-class', $body_class );
		$this->assertSame( ! $expect_full_page, $is_connected_page );

		if ( ! $expect_full_page ) {
			$expected_container = $has_keys ? 'wc-stripe-account-settings-container' : 'wc-stripe-new-account-container';
			$this->assertStringContainsString( 'id="' . $expected_container . '"', $admin_options_output );
		}
	}

	public function provide_test_full_page_settings_ui(): array {
		return [
			'flag off'                       => [ false, 'stripe', true, false ],
			'flag on, main Stripe section'   => [ true, 'stripe', true, true ],
			'flag on, legacy method section' => [ true, 'stripe_sepa', true, false ],
			// Onboarding isn't part of the rebuilt UI yet, so stores without keys keep the framed connect screen.
			'flag on, no keys'               => [ true, 'stripe', false, false ],
		];
	}

	/**
	 * WooCommerce reconnects any core settings screen that reaches its callback unconnected, so ours must run later.
	 */
	public function test_full_page_settings_ui_stays_disconnected_after_woocommerce_reconnects_core_pages(): void {
		global $current_tab, $current_section;

		$stripe_settings                         = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['testmode']             = 'yes';
		$stripe_settings['test_publishable_key'] = 'pk_test_key';
		$stripe_settings['test_secret_key']      = 'sk_test_key';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );

		$current_tab     = 'checkout';
		$current_section = 'stripe';
		add_filter( 'wc_stripe_new_settings_ui_enabled', '__return_true' );
		$created_asset = $this->ensure_new_settings_ui_asset_exists();
		// Stands in for wc_admin_connect_core_pages(), which WooCommerce registers at the default priority
		// but only loads in wp-admin.
		$reconnect = static function () {
			return true;
		};
		add_filter( 'woocommerce_navigation_is_connected_page', $reconnect );

		try {
			$is_connected_page = apply_filters( 'woocommerce_navigation_is_connected_page', false, false );
		} finally {
			remove_filter( 'woocommerce_navigation_is_connected_page', $reconnect );
			remove_filter( 'wc_stripe_new_settings_ui_enabled', '__return_true' );
			$this->maybe_remove_new_settings_ui_asset( $created_asset );
			unset( $current_tab, $current_section );
		}

		$this->assertFalse( $is_connected_page );
	}

	/**
	 * Hook-provided values pass through untouched when they aren't the expected type.
	 */
	public function test_add_full_page_body_class_ignores_non_string_classes(): void {
		$this->assertNull( $this->controller->add_full_page_body_class( null ) );
	}

	/**
	 * Enqueues exactly one settings bundle, with the localized params on whichever one loads.
	 *
	 * @param bool   $flag_enabled    Whether the new settings UI flag is on.
	 * @param string $expected_handle The handle expected to be enqueued.
	 * @param string $other_handle    The handle expected not to be enqueued.
	 *
	 * @dataProvider provide_test_admin_scripts_enqueues_one_settings_bundle
	 */
	public function test_admin_scripts_enqueues_one_settings_bundle( bool $flag_enabled, string $expected_handle, string $other_handle ): void {
		global $current_tab, $current_section;

		$wp_scripts_backup     = $GLOBALS['wp_scripts'];
		$GLOBALS['wp_scripts'] = new WP_Scripts();
		$current_tab           = 'checkout';
		$current_section       = 'stripe';
		$filter                = $flag_enabled ? '__return_true' : '__return_false';
		add_filter( 'wc_stripe_new_settings_ui_enabled', $filter );
		$created_asset = $this->ensure_new_settings_ui_asset_exists();

		try {
			$this->controller->admin_scripts( 'woocommerce_page_wc-settings' );

			$this->assertTrue( wp_script_is( $expected_handle, 'enqueued' ) );
			$this->assertFalse( wp_script_is( $other_handle, 'enqueued' ) );
			// Third-party code may depend on the legacy handle, so it stays registered either way.
			$this->assertTrue( wp_script_is( 'woocommerce_stripe_admin', 'registered' ) );
			$this->assertStringContainsString(
				'wc_stripe_settings_params',
				(string) wp_scripts()->get_data( $expected_handle, 'data' )
			);
		} finally {
			remove_filter( 'wc_stripe_new_settings_ui_enabled', $filter );
			$this->maybe_remove_new_settings_ui_asset( $created_asset );
			$GLOBALS['wp_scripts'] = $wp_scripts_backup;
			unset( $current_tab, $current_section );
		}
	}

	public function provide_test_admin_scripts_enqueues_one_settings_bundle(): array {
		return [
			'flag off' => [ false, 'woocommerce_stripe_admin', 'wc-stripe-settings' ],
			'flag on'  => [ true, 'wc-stripe-settings', 'woocommerce_stripe_admin' ],
		];
	}

	/**
	 * The controller only loads the new UI when its bundle is built, and CI may run PHPUnit without
	 * building assets, so tests provide a stand-in asset file when there isn't one.
	 *
	 * @return bool Whether a stand-in file was created.
	 */
	private function ensure_new_settings_ui_asset_exists(): bool {
		$path = WC_STRIPE_PLUGIN_PATH . '/build/stripe-settings.asset.php';
		if ( file_exists( $path ) ) {
			return false;
		}
		wp_mkdir_p( dirname( $path ) );
		file_put_contents( $path, "<?php return [ 'dependencies' => [], 'version' => 'test' ];" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		return true;
	}

	private function maybe_remove_new_settings_ui_asset( bool $created ): void {
		if ( $created ) {
			wp_delete_file( WC_STRIPE_PLUGIN_PATH . '/build/stripe-settings.asset.php' );
		}
	}
}
