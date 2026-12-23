<?php

/**
 * Tests for the admin notices class.
 */
class WC_Stripe_Admin_Notices_Test extends WC_Mock_Stripe_API_Unit_Test_Case {
	use WC_Stripe_Tracks_Capture_Trait;

	/**
	 * The original value of the HPOS option.
	 *
	 * @var string
	 */
	private static $original_hpos_value;

	/**
	 * The original `WC_Stripe_Connect` instance, to be restored after tests.
	 *
	 * @var WC_Stripe_Connect
	 */
	private WC_Stripe_Connect $stripe_connect_original;

	/**
	 * @inheritDoc
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();
		require_once WC_STRIPE_PLUGIN_PATH . '/includes/admin/class-wc-stripe-admin-notices.php';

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
				'test' => 'test',
			]
		);

		// overriding the `WC_Stripe_Connect` in woocommerce_gateway_stripe(),
		$stripe_connect_mock = $this->createPartialMock(
			WC_Stripe_Connect::class,
			[ 'is_connected_via_oauth' ]
		);
		$stripe_connect_mock
			->expects( $this->any() )
			->method( 'is_connected_via_oauth' )
			->willReturn( true );

		$this->stripe_connect_original        = woocommerce_gateway_stripe()->connect;
		woocommerce_gateway_stripe()->connect = $stripe_connect_mock;
	}

	/**
	 * @inheritDoc
	 *
	 * @return void
	 */
	public function tear_down() {
		parent::tear_down();

		delete_option( 'wc_stripe_version' );
		delete_option( 'wc_stripe_show_ece_location_notice' );

		// Restoring the original `WC_Stripe_Connect` instance.
		woocommerce_gateway_stripe()->connect = $this->stripe_connect_original;
	}

	/**
	 * @inheritDoc
	 */
	public static function set_up_before_class() {
		parent::set_up_before_class();
		self::$original_hpos_value = get_option( 'woocommerce_custom_orders_table_enabled' );
	}

	/**
	 * @inheritDoc
	 */
	public static function tear_down_after_class() {
		parent::tear_down_after_class();
		update_option( 'woocommerce_custom_orders_table_enabled', self::$original_hpos_value );
	}

	/**
	 * Test that no notices are shown when the user is not an admin.
	 *
	 * @return void
	 */
	public function test_no_notices_are_shown_when_user_is_not_admin() {
		WC_Stripe_Helper::update_main_stripe_settings( [ 'enabled' => 'yes' ] );
		$notices = new WC_Stripe_Admin_Notices();
		ob_start();
		$notices->admin_notices();
		ob_end_clean();
		$this->assertCount( 0, $notices->notices );
	}

	/**
	 * Test that no notices are shown when Stripe is not enabled.
	 *
	 * @return void
	 */
	public function test_no_notices_are_shown_when_stripe_is_not_enabled() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		WC_Stripe_Helper::update_main_stripe_settings( [ 'enabled' => 'no' ] );
		$notices = new WC_Stripe_Admin_Notices();
		ob_start();
		$notices->admin_notices();
		ob_end_clean();
		$this->assertCount( 0, $notices->notices );
	}

	/**
	 * @dataProvider provide_oauth_deauthorization_notices
	 * @param array       $modes    Modes whose revocation was not confirmed.
	 * @param string      $section Settings section being viewed.
	 * @param string      $role    Current user's role.
	 * @param string|null $text    Expected warning text, or null if hidden.
	 */
	public function test_oauth_deauthorization_warning_survives_disconnection_and_reload( $modes, $section, $role, $text ) {
		$original_query = $_GET;
		$original_user  = get_current_user_id();
		wp_set_current_user( $this->factory->user->create( [ 'role' => $role ] ) );
		WC_Stripe_Helper::update_main_stripe_settings( [ 'enabled' => 'no' ] );
		update_option( 'wc_stripe_oauth_deauthorization_failed_modes', $modes );
		$_GET['page']    = 'wc-settings';
		$_GET['section'] = $section;

		try {
			// A fresh renderer on each page load must still see the persisted result.
			for ( $load = 0; $load < 2; ++$load ) {
				$notices = new WC_Stripe_Admin_Notices();
				ob_start();
				$notices->admin_notices();
				$output = ob_get_clean();
				remove_action( 'admin_notices', [ $notices, 'admin_notices' ] );
				remove_action( 'wp_loaded', [ $notices, 'hide_notices' ] );
				if ( null === $text ) {
					$this->assertArrayNotHasKey( 'oauth_deauthorization', $notices->notices );
				} else {
					$notice = $notices->notices['oauth_deauthorization'];
					$this->assertSame( 'notice notice-warning', $notice['class'] );
					$this->assertTrue( $notice['dismissible'] );
					$this->assertStringContainsString( $text, $output );
					$this->assertStringContainsString( 'These keys may still be active.', $output );
					$this->assertStringContainsString( 'Get support', $output );
					$this->assertStringContainsString( 'wc-stripe-hide-notice=oauth_deauthorization', $output );
				}
				$this->assertSame( $modes, get_option( 'wc_stripe_oauth_deauthorization_failed_modes' ) );
			}
		} finally {
			$_GET = $original_query;
			wp_set_current_user( $original_user );
		}
	}

	public function provide_oauth_deauthorization_notices() {
		return [
			'live keys'           => [ [ 'live' ], 'stripe', 'administrator', 'the live API keys were revoked' ],
			'test keys'           => [ [ 'test' ], 'stripe', 'administrator', 'the test API keys were revoked' ],
			'both modes'          => [ [ 'live', 'test' ], 'stripe', 'administrator', 'the live and test API keys were revoked' ],
			'no warning'          => [ [], 'stripe', 'administrator', null ],
			'unknown modes'       => [ [ 'invalid' ], 'stripe', 'administrator', null ],
			'other settings page' => [ [ 'live' ], 'other', 'administrator', null ],
			'without permissions' => [ [ 'live' ], 'stripe', 'subscriber', null ],
		];
	}

	public function test_dismissing_oauth_deauthorization_warning_clears_it_and_cleans_the_url() {
		$original_query = $_GET;
		$original_uri   = $_SERVER['REQUEST_URI'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Restored verbatim.
		$original_user  = get_current_user_id();
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		update_option( 'wc_stripe_oauth_deauthorization_failed_modes', [ 'live' ] );
		$_GET['wc-stripe-hide-notice']   = 'oauth_deauthorization';
		$_GET['_wc_stripe_notice_nonce'] = wp_create_nonce( 'wc_stripe_hide_notices_nonce' );
		$_SERVER['REQUEST_URI']          = '/wp-admin/admin.php?page=wc-settings&section=stripe&wc-stripe-hide-notice=oauth_deauthorization&_wc_stripe_notice_nonce=example';
		$redirected_to                   = '';
		$redirect                        = function ( $url ) use ( &$redirected_to ) {
			$redirected_to = $url;
			return false;
		};
		add_filter( 'wp_redirect', $redirect );
		$notices = new WC_Stripe_Admin_Notices();

		try {
			$notices->hide_notices();
			$this->assertFalse( get_option( 'wc_stripe_oauth_deauthorization_failed_modes' ) );
			$this->assertSame( '/wp-admin/admin.php?page=wc-settings&section=stripe', $redirected_to );
		} finally {
			remove_filter( 'wp_redirect', $redirect );
			remove_action( 'admin_notices', [ $notices, 'admin_notices' ] );
			remove_action( 'wp_loaded', [ $notices, 'hide_notices' ] );
			$_GET = $original_query;
			if ( null === $original_uri ) {
				unset( $_SERVER['REQUEST_URI'] );
			} else {
				$_SERVER['REQUEST_URI'] = $original_uri;
			}
			wp_set_current_user( $original_user );
		}
	}

	/**
	 * Test that notice rendering preserves external link attributes.
	 *
	 * @return void
	 */
	public function test_admin_notices_preserves_external_link_rel_attributes() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		$notices = new WC_Stripe_Admin_Notices();
		$notices->add_admin_notice(
			'external_link_notice',
			'notice notice-info',
			WC_Stripe_Helper::get_external_link( 'https://dashboard.stripe.com/customers/cus_123', 'Stripe customer page' ),
			false,
			[
				WC_Stripe_Helper::get_external_link( 'https://dashboard.stripe.com/logs/req_123', 'Stripe request log', 'button' ),
			]
		);

		ob_start();
		$notices->admin_notices();
		$output = ob_get_clean();

		$this->assertEqualHTML(
			'<div class="notice notice-info" style="position:relative;overflow: auto;"><p><a href="https://dashboard.stripe.com/customers/cus_123" target="_blank" rel="noopener noreferrer">Stripe customer page</a></p><a href="https://dashboard.stripe.com/logs/req_123" class="button" target="_blank" rel="noopener noreferrer">Stripe request log</a></div>',
			$output
		);
	}

	/**
	 * Test that the correct notices are shown in all scenarios.
	 *
	 * @param array $options_to_set         Options to set before running the test.
	 * @param bool $is_oauth_connected      Optional. Whether the account is connected via OAuth. Default true.
	 * @param array $expected_notices       Notices expected to be shown.
	 * @param string|false $expected_output Optional. If set, the output is expected to match this regex.
	 * @param array $query_params           Optional. Query parameters to set before running the test.
	 * @return void
	 *
	 * @dataProvider options_to_notices_map
	 */
	public function test_correct_stripe_notices_are_shown_in_all_scenarios(
		array $options_to_set,
		bool $is_oauth_connected = true,
		array $expected_notices = [],
		$expected_output = false,
		array $query_params = []
	) {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		foreach ( $query_params as $param => $value ) {
			$_GET[ $param ] = $value;
		}

		foreach ( $options_to_set as $option_name => $option_value ) {
			update_option( $option_name, $option_value );
		}

		if ( isset( $options_to_set['woocommerce_stripe_settings']['upe_checkout_experience_accepted_payments'] ) ) {
			$this->mock_payment_method_configurations( $options_to_set['woocommerce_stripe_settings']['upe_checkout_experience_accepted_payments'] );
		}

		if ( ! $is_oauth_connected ) {
			woocommerce_gateway_stripe()->connect = $this->createPartialMock(
				WC_Stripe_Connect::class,
				[ 'is_connected_via_oauth' ]
			);
			woocommerce_gateway_stripe()->connect
				->expects( $this->any() )
				->method( 'is_connected_via_oauth' )
				->willReturn( false );
		}

		$notices = new WC_Stripe_Admin_Notices();
		ob_start();
		$notices->admin_notices();

		// Displaying the style notice results in an early return.
		if ( ! in_array( 'style', $expected_notices, true ) ) {
			if ( WC_Stripe_Helper::is_wc_lt( WC_STRIPE_FUTURE_MIN_WC_VER ) ) {
				// This means a version support notice will be added.
				$expected_notices[] = 'wcver';
			}
		}

		if ( $expected_output ) {
			$this->assertMatchesRegularExpression( $expected_output, ob_get_contents() );
		}

		ob_end_clean();

		$this->assertCount( count( $expected_notices ), $notices->notices );
		foreach ( $expected_notices as $expected_notice ) {
			$this->assertArrayHasKey( $expected_notice, $notices->notices );
		}
	}

	/**
	 * Data provider for `test_correct_stripe_notices_are_shown_in_all_scenarios`.
	 *
	 * @return array
	 */
	public function options_to_notices_map(): array {
		return [
			'style notice is shown when the Stripe gateway is enabled'              => [
				[
					'woocommerce_stripe_settings' => [ 'enabled' => 'yes' ],
				],
				'is oauth connected' => true,
				[
					'style',
				],
			],
			[
				[
					'woocommerce_stripe_settings' => [
						'enabled'              => 'yes',
						'testmode'             => 'yes',
						'test_publishable_key' => 'pk_test_valid_test_key',
						'test_secret_key'      => 'sk_test_valid_test_key',
					],
					'wc_stripe_show_style_notice' => 'no',
					'wc_stripe_show_sca_notice'   => 'no',
					'home'                        => 'https://...',
				],
				'is oauth connected' => true,
				[
					'mode',
				],
				'/All transactions are simulated. Customers can\'t make real purchases through Stripe./',
				[
					'page'    => 'wc-settings',
					'section' => 'stripe',
				],
			],
			[
				[
					'woocommerce_stripe_settings' => [
						'enabled'        => 'yes',
						'three_d_secure' => 'yes',
					],
				],
				'is oauth connected' => true,
				[
					'3ds',
					'style',
				],
			],
			[
				[
					'woocommerce_stripe_settings' => [
						'enabled'        => 'yes',
						'three_d_secure' => 'yes',
					],
					'wc_stripe_show_3ds_notice'   => 'no',
				],
				'is oauth connected' => true,
				[
					'style',
				],
			],
			[
				[
					'woocommerce_stripe_settings' => [
						'enabled'         => 'yes',
						'three_d_secure'  => 'yes',
						'testmode'        => 'no',
						'publishable_key' => 'pk_live_valid_test_key',
						'secret_key'      => 'sk_live_valid_test_key',
					],
					'wc_stripe_show_style_notice' => 'no',
					'wc_stripe_show_sca_notice'   => 'no',
					'home'                        => 'https://...',
				],
				'is oauth connected' => true,
				[
					'3ds',
				],
				false,
				[
					'page'    => 'wc-settings',
					'section' => 'stripe',
				],
			],
			[
				[
					'woocommerce_stripe_settings' => [
						'enabled' => 'yes',
					],
					'wc_stripe_show_style_notice' => 'no',
					'wc_stripe_show_sca_notice'   => 'no',
					'home'                        => 'https://...',
				],
				'is oauth connected' => true,
				[
					'keys',
				],
				'/and use the \<strong\>Configure Connection\<\/strong\> button to reconnect/',
			],
			[
				[
					'woocommerce_stripe_settings' => [
						'enabled'         => 'yes',
						'testmode'        => 'no',
						'publishable_key' => 'pk_live_valid_test_key',
						'secret_key'      => 'sk_live_valid_test_key',
					],
					'wc_stripe_show_style_notice' => 'no',
					'wc_stripe_show_sca_notice'   => 'no',
					'home'                        => 'https://...',
				],
				'is oauth connected' => true,
				[],
				false,
				[
					'page'    => 'wc-settings',
					'section' => 'stripe',
				],
			],
			[
				[
					'woocommerce_stripe_settings' => [
						'enabled' => 'yes',
					],
					'wc_stripe_show_style_notice' => 'no',
					'wc_stripe_show_sca_notice'   => 'no',
					'home'                        => 'https://...',
				],
				'is oauth connected' => true,
				[
					'keys',
				],
				false,
				[
					'page' => 'wc-settings',
				],
				'/and use the \<strong\>Configure Connection\<\/strong\> button to reconnect/',
			],
			[
				[
					'woocommerce_stripe_settings' => [
						'enabled'              => 'yes',
						'testmode'             => 'yes',
						'test_publishable_key' => 'invalid test key',
						'test_secret_key'      => 'invalid test key',
					],
					'wc_stripe_show_style_notice' => 'no',
					'wc_stripe_show_sca_notice'   => 'no',
					'home'                        => 'https://...',
				],
				'is oauth connected' => true,
				[
					'keys',
				],
				'/Stripe is in test mode however your API keys may not be valid/',
			],
			[
				[
					'woocommerce_stripe_settings' => [
						'enabled'              => 'yes',
						'testmode'             => 'yes',
						'test_publishable_key' => 'pk_test_valid_test_key',
						'test_secret_key'      => 'sk_test_valid_test_key',
					],
					'wc_stripe_show_style_notice' => 'no',
					'wc_stripe_show_sca_notice'   => 'no',
					'home'                        => 'https://...',
				],
				'is oauth connected' => true,
				[
					'mode',
				],
				false,
				[
					'page'    => 'wc-settings',
					'section' => 'stripe',
				],
			],
			[
				[
					'woocommerce_stripe_settings' => [
						'enabled'         => 'yes',
						'testmode'        => 'no',
						'publishable_key' => 'invalid live key',
						'secret_key'      => 'invalid live key',
					],
					'wc_stripe_show_style_notice' => 'no',
					'wc_stripe_show_sca_notice'   => 'no',
					'home'                        => 'https://...',
				],
				'is oauth connected' => true,
				[
					'keys',
				],
				'/Stripe is in live mode however your API keys may not be valid/',
			],
			[
				[
					'woocommerce_stripe_settings' => [
						'enabled'         => 'yes',
						'testmode'        => 'no',
						'publishable_key' => 'pk_live_valid_test_key',
						'secret_key'      => 'sk_live_valid_test_key',
					],
					'wc_stripe_show_style_notice' => 'no',
					'wc_stripe_show_sca_notice'   => 'no',
					'home'                        => 'https://...',
				],
			],
			[
				[
					'woocommerce_stripe_settings' => [
						'enabled'         => 'yes',
						'testmode'        => 'no',
						'publishable_key' => 'pk_live_valid_test_key',
						'secret_key'      => 'sk_live_valid_test_key',
					],
					'wc_stripe_show_style_notice' => 'no',
					'wc_stripe_show_sca_notice'   => 'no',
				],
				'is oauth connected' => true,
				[
					'ssl',
				],
			],
			[
				[
					'woocommerce_stripe_settings' => [
						'enabled'         => 'yes',
						'testmode'        => 'no',
						'publishable_key' => 'pk_live_valid_test_key',
						'secret_key'      => 'sk_live_valid_test_key',
					],
					'wc_stripe_show_style_notice' => 'no',
					'home'                        => 'https://...',
				],
				'is oauth connected' => true,
				[
					'sca',
				],
			],
			[
				[
					'woocommerce_stripe_settings'        => [
						'enabled'        => 'yes',
						'testmode'       => 'no',
						'three_d_secure' => 'yes',
					],
					'wc_stripe_show_style_notice'        => 'no',
					'wc_stripe_show_changed_keys_notice' => 'yes',
				],
				'is oauth connected' => true,
				[
					'3ds',
					'keys',
					'ssl',
					'sca',
					'changed_keys',
				],
				'/and use the \<strong\>Configure Connection\<\/strong\> button to reconnect/',
			],
			[
				[
					'woocommerce_stripe_settings'        => [
						'enabled'  => 'yes',
						'testmode' => 'no',
					],
					'wc_stripe_show_style_notice'        => 'no',
					'wc_stripe_show_changed_keys_notice' => 'yes',
				],
				'is oauth connected' => true,
				[
					'keys',
					'ssl',
					'sca',
					'changed_keys',
				],
				'/and use the \<strong\>Configure Connection\<\/strong\> button to reconnect/',
			],
			[
				[
					'woocommerce_stripe_settings'        => [
						'enabled'         => 'yes',
						'testmode'        => 'no',
						'publishable_key' => 'pk_live_valid_test_key',
						'secret_key'      => 'sk_live_valid_test_key',
					],
					'wc_stripe_show_style_notice'        => 'no',
					'wc_stripe_show_changed_keys_notice' => 'yes',
				],
				'is oauth connected' => true,
				[
					'ssl',
					'sca',
					'changed_keys',
				],
			],
			[
				[
					'woocommerce_stripe_settings'        => [
						'enabled'         => 'yes',
						'testmode'        => 'no',
						'publishable_key' => 'pk_live_valid_test_key',
						'secret_key'      => 'sk_live_valid_test_key',
					],
					'wc_stripe_show_style_notice'        => 'no',
					'wc_stripe_show_changed_keys_notice' => 'yes',
					'home'                               => 'https://...',
				],
				'is oauth connected' => true,
				[
					'sca',
					'changed_keys',
				],
			],
			'changed key notice is shown when option is set and OAuth is connected' => [
				[
					'woocommerce_stripe_settings'        => [
						'enabled'         => 'yes',
						'testmode'        => 'no',
						'publishable_key' => 'pk_live_valid_test_key',
						'secret_key'      => 'sk_live_valid_test_key',
					],
					'wc_stripe_show_style_notice'        => 'no',
					'wc_stripe_show_changed_keys_notice' => 'yes',
					'home'                               => 'https://...',
					'wc_stripe_show_sca_notice'          => 'no',
				],
				'is oauth connected' => true,
				[
					'changed_keys',
				],
			],
			[
				[
					'woocommerce_stripe_settings' => [
						'enabled'         => 'yes',
						'testmode'        => 'no',
						'publishable_key' => 'pk_live_valid_test_key',
						'secret_key'      => 'sk_live_valid_test_key',
					],
					'wc_stripe_show_style_notice' => 'no',
					'home'                        => 'https://...',
					'wc_stripe_show_sca_notice'   => 'no',
				],
			],
			/* Note that currency notices are handled via test_currency_notices(). */
			'OAuth required notice'                                                 => [
				[
					'woocommerce_stripe_settings' => [
						'enabled'         => 'yes',
						'testmode'        => 'no',
						'publishable_key' => 'pk_live_valid_test_key',
						'secret_key'      => 'sk_live_valid_test_key',
					],
					'wc_stripe_show_style_notice' => 'no',
					'home'                        => 'https://...',
					'wc_stripe_show_sca_notice'   => 'no',
				],
				'is oauth connected' => false,
				/* We are not showing the oauth_required notice for the time being. */
				[],
			],
		];
	}

	/**
	 * The currency notice lists every enabled UPE payment method whose supported
	 * currencies don't include the store currency, and is suppressed on the Stripe
	 * settings page, once dismissed, or when Adaptive Pricing is active.
	 *
	 * @param bool        $is_stripe_settings_page                Whether the request is for the Stripe settings page.
	 * @param bool        $is_gateway_enabled                     Whether the Stripe gateway is enabled.
	 * @param string|null $dismiss_option                         Value for `wc_stripe_show_upe_payment_methods_notice`; null deletes the option.
	 * @param bool        $checkout_sessions_available            Whether the Stripe Checkout Sessions feature is available.
	 * @param string      $adaptive_pricing                       Value for the `adaptive_pricing` setting.
	 * @param string      $account_country                        The country of the connected account.
	 * @param string      $store_currency                         The store currency.
	 * @param string[]    $enabled_payment_method_ids             The IDs of the enabled payment methods.
	 * @param string[]    $expected_payment_method_ids_in_notice  The IDs of the payment methods that are expected in the notice.
	 * @param string[]    $additional_store_currencies             Additional currencies supplied by a multi-currency plugin.
	 *
	 * @dataProvider provide_test_currency_notices_scenarios
	 *
	 * @return void
	 */
	public function test_currency_notices(
		bool $is_stripe_settings_page,
		bool $is_gateway_enabled,
		?string $dismiss_option,
		bool $checkout_sessions_available,
		string $adaptive_pricing,
		string $account_country,
		string $store_currency,
		array $enabled_payment_method_ids,
		array $expected_payment_method_ids_in_notice,
		array $additional_store_currencies = []
	): void {
		$this->mock_payment_method_configurations( $enabled_payment_method_ids );

		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'enabled'                         => $is_gateway_enabled ? 'yes' : 'no',
				'testmode'                        => 'yes',
				'test_publishable_key'            => 'pk_test_valid_test_key',
				'test_secret_key'                 => 'sk_test_valid_test_key',
				'upe_checkout_experience_enabled' => 'yes',
				'connection_type'                 => 'connect',
				'pmc_enabled'                     => 'yes',
				'optimized_checkout_element'      => $checkout_sessions_available ? 'yes' : 'no',
				'capture'                         => 'yes',
				'adaptive_pricing'                => $adaptive_pricing,
			]
		);

		// Clear the cache while we are still in test mode to ensure the right values are cleared.
		WC_Stripe_Payment_Method_Configurations::clear_payment_method_configuration_cache();

		if ( null === $dismiss_option ) {
			delete_option( 'wc_stripe_show_upe_payment_methods_notice' );
		} else {
			update_option( 'wc_stripe_show_upe_payment_methods_notice', $dismiss_option );
		}

		$original_get = $_GET;
		if ( $is_stripe_settings_page ) {
			$_GET['page']    = 'wc-settings';
			$_GET['section'] = 'stripe';
		}

		$account_backup = WC_Stripe::get_instance()->account;
		$account        = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_account_country', 'get_cached_account_data' ] )
			->getMock();
		$account->method( 'get_account_country' )->willReturn( $account_country );
		$original_webhook_settings = WC_Stripe::get_instance()->webhook_settings;
		$webhook_settings          = $this->createMock( WC_Stripe_Webhook_Settings::class );
		$webhook_settings->method( 'is_webhook_enabled' )->willReturn( true );
		WC_Stripe::get_instance()->webhook_settings = $webhook_settings;
		$account->method( 'get_cached_account_data' )->willReturn( [ 'country' => $account_country ] );
		WC_Stripe::get_instance()->account = $account;

		$currency_filter             = static function () use ( $store_currency ) {
			return $store_currency;
		};
		$available_currencies_filter = static function ( $currencies ) use ( $additional_store_currencies ) {
			return array_merge( $currencies, $additional_store_currencies );
		};
		add_filter( 'woocommerce_currency', $currency_filter );
		add_filter( 'wc_stripe_available_store_currencies', $available_currencies_filter );

		// Force a fresh gateway so it picks up the mocked payment method configuration.
		$this->set_main_stripe_gateway( null );

		try {
			$notices = new WC_Stripe_Admin_Notices();
			$notices->payment_methods_check_environment();

			$expected_message = $this->build_expected_currency_notice_message( $expected_payment_method_ids_in_notice );

			if ( '' === $expected_message ) {
				$this->assertArrayNotHasKey( 'upe_payment_methods', $notices->notices );
			} else {
				$this->assertArrayHasKey( 'upe_payment_methods', $notices->notices );
				$this->assertSame( $expected_message, $notices->notices['upe_payment_methods']['message'] );
				$this->assertSame( 'notice notice-error', $notices->notices['upe_payment_methods']['class'] );
				$this->assertTrue( $notices->notices['upe_payment_methods']['dismissible'] );

				$this->assertNotEmpty( $notices->notices['upe_payment_methods']['actions'] );
				$this->assertCount( 1, $notices->notices['upe_payment_methods']['actions'] );
				$action                      = reset( $notices->notices['upe_payment_methods']['actions'] );
				$payment_method_settings_url = admin_url( 'admin.php?page=wc-settings&tab=checkout&section=stripe&panel=methods' );
				$this->assertStringContainsString( '<a href="' . esc_url( $payment_method_settings_url ) . '" class="button button-secondary" style="margin:1em 2em 0.5em 0;">Review Stripe payment method settings</a>', $action );
			}
		} finally {
			$this->set_main_stripe_gateway( null );
			remove_filter( 'woocommerce_currency', $currency_filter );
			remove_filter( 'wc_stripe_available_store_currencies', $available_currencies_filter );
			WC_Stripe::get_instance()->webhook_settings = $original_webhook_settings;
			WC_Stripe::get_instance()->account          = $account_backup;
			$_GET                                       = $original_get;
			delete_option( 'wc_stripe_show_upe_payment_methods_notice' );
			WC_Stripe_Payment_Method_Configurations::clear_payment_method_configuration_cache();
			WC_Stripe_Helper::delete_main_stripe_settings();
		}
	}

	/**
	 * Builds the currency notice message expected for a set of payment method IDs.
	 *
	 * @param string[] $expected_payment_method_ids_in_notice The IDs of the payment methods that are expected in the notice.
	 *
	 * @return string The expected message, or an empty string when no notice is expected.
	 */
	private function build_expected_currency_notice_message( array $expected_payment_method_ids_in_notice ): string {
		if ( [] === $expected_payment_method_ids_in_notice ) {
			return '';
		}

		$gateway = WC_Stripe::get_instance()->get_main_stripe_gateway();
		$message = '';

		foreach ( $expected_payment_method_ids_in_notice as $payment_method_id ) {
			$payment_method = $gateway->payment_methods[ $payment_method_id ];
			$message       .= sprintf(
				'%1$s is enabled - it requires store currency to be %2$s<br>',
				$payment_method->get_label(),
				implode( ', ', $payment_method->get_supported_currencies() )
			);
		}

		return $message;
	}

	/**
	 * Data provider for {@see test_currency_notices()}.
	 *
	 * @return array
	 */
	public function provide_test_currency_notices_scenarios(): array {
		return [
			'no notice when the Stripe gateway is disabled'                                => [
				'is stripe settings page'               => false,
				'is gateway enabled'                    => false,
				'dismiss option'                        => null,
				'checkout sessions available'           => true,
				'adaptive pricing'                      => 'no',
				'account country'                       => 'US',
				'store currency'                        => 'USD',
				'enabled payment method IDs'            => [
					WC_Stripe_Payment_Methods::CARD,
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::KLARNA,
				],
				'expected payment method IDs in notice' => [],
			],
			'methods that do not support the store currency are listed'                    => [
				'is stripe settings page'               => false,
				'is gateway enabled'                    => true,
				'dismiss option'                        => null,
				'checkout sessions available'           => true,
				'adaptive pricing'                      => 'no',
				'account country'                       => 'US',
				'store currency'                        => 'USD',
				'enabled payment method IDs'            => [
					WC_Stripe_Payment_Methods::CARD,
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::ALIPAY,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::KLARNA,
				],
				'expected payment method IDs in notice' => [
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::KLARNA,
				],
			],
			'additional store currencies prevent false notices'                            => [
				'is stripe settings page'               => false,
				'is gateway enabled'                    => true,
				'dismiss option'                        => null,
				'checkout sessions available'           => true,
				'adaptive pricing'                      => 'no',
				'account country'                       => 'US',
				'store currency'                        => 'USD',
				'enabled payment method IDs'            => [
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::IDEAL,
				],
				'expected payment method IDs in notice' => [],
				'additional store currencies'           => [ 'EUR' ],
			],
			'no notice when the store currency is empty'                                   => [
				'is stripe settings page'               => false,
				'is gateway enabled'                    => true,
				'dismiss option'                        => null,
				'checkout sessions available'           => true,
				'adaptive pricing'                      => 'no',
				'account country'                       => 'FR',
				'store currency'                        => '',
				'enabled payment method IDs'            => [
					WC_Stripe_Payment_Methods::CARD,
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::KLARNA,
				],
				'expected payment method IDs in notice' => [],
			],
			'no notice when every method supports the store currency'                      => [
				'is stripe settings page'               => false,
				'is gateway enabled'                    => true,
				'dismiss option'                        => null,
				'checkout sessions available'           => true,
				'adaptive pricing'                      => 'no',
				'account country'                       => 'FR',
				'store currency'                        => 'EUR',
				'enabled payment method IDs'            => [
					WC_Stripe_Payment_Methods::CARD,
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::KLARNA,
				],
				'expected payment method IDs in notice' => [],
			],
			'notice when a the store currency is not supported for the account country'    => [
				'is stripe settings page'               => false,
				'is gateway enabled'                    => true,
				'dismiss option'                        => null,
				'checkout sessions available'           => true,
				'adaptive pricing'                      => 'no',
				'account country'                       => 'US',
				'store currency'                        => 'EUR',
				'enabled payment method IDs'            => [
					WC_Stripe_Payment_Methods::CARD,
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::KLARNA,
				],
				'expected payment method IDs in notice' => [
					WC_Stripe_Payment_Methods::KLARNA, // US merchants can only offer Klarna for USD purchases.
				],
			],
			'card and Link are never flagged'                                              => [
				'is stripe settings page'               => false,
				'is gateway enabled'                    => true,
				'dismiss option'                        => null,
				'checkout sessions available'           => true,
				'adaptive pricing'                      => 'no',
				'account country'                       => 'US',
				'store currency'                        => 'AAA', // Invalid currency.
				'enabled payment method IDs'            => [
					WC_Stripe_Payment_Methods::CARD,
					WC_Stripe_Payment_Methods::LINK,
					WC_Stripe_Payment_Methods::BOLETO,
					WC_Stripe_Payment_Methods::OXXO,
				],
				'expected payment method IDs in notice' => [
					WC_Stripe_Payment_Methods::BOLETO,
					WC_Stripe_Payment_Methods::OXXO,
				],
			],
			'methods the gateway does not expose are skipped'                              => [
				// Giropay is only instantiated on order details/refund requests, so it is
				// enabled in the configuration but absent from the gateway's methods.
				'is stripe settings page'               => false,
				'is gateway enabled'                    => true,
				'dismiss option'                        => null,
				'checkout sessions available'           => true,
				'adaptive pricing'                      => 'no',
				'account country'                       => 'US',
				'store currency'                        => 'USD',
				'enabled payment method IDs'            => [
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::GIROPAY,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::KLARNA,
				],
				'expected payment method IDs in notice' => [
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::KLARNA,
				],
			],
			'no notice when no restricted method is enabled'                               => [
				'is stripe settings page'               => false,
				'is gateway enabled'                    => true,
				'dismiss option'                        => null,
				'checkout sessions available'           => true,
				'adaptive pricing'                      => 'no',
				'account country'                       => 'US',
				'store currency'                        => 'USD',
				'enabled payment method IDs'            => [
					WC_Stripe_Payment_Methods::CARD,
					WC_Stripe_Payment_Methods::LINK,
				],
				'expected payment method IDs in notice' => [],
			],
			'suppressed on the Stripe settings page'                                       => [
				'is stripe settings page'               => true,
				'is gateway enabled'                    => true,
				'dismiss option'                        => null,
				'checkout sessions available'           => true,
				'adaptive pricing'                      => 'no',
				'account country'                       => 'US',
				'store currency'                        => 'USD',
				'enabled payment method IDs'            => [
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::KLARNA,
				],
				'expected payment method IDs in notice' => [],
			],
			'suppressed once dismissed'                                                    => [
				'is stripe settings page'               => false,
				'is gateway enabled'                    => true,
				'dismiss option'                        => 'no',
				'checkout sessions available'           => true,
				'adaptive pricing'                      => 'no',
				'account country'                       => 'US',
				'store currency'                        => 'USD',
				'enabled payment method IDs'            => [
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::KLARNA,
				],
				'expected payment method IDs in notice' => [],
			],
			'shown while the dismiss option is yes'                                        => [
				'is stripe settings page'               => false,
				'is gateway enabled'                    => true,
				'dismiss option'                        => 'yes',
				'checkout sessions available'           => true,
				'adaptive pricing'                      => 'no',
				'account country'                       => 'US',
				'store currency'                        => 'USD',
				'enabled payment method IDs'            => [
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::KLARNA,
				],
				'expected payment method IDs in notice' => [
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::KLARNA,
				],
			],
			'suppressed when Adaptive Pricing is enabled'                                  => [
				'is stripe settings page'               => false,
				'is gateway enabled'                    => true,
				'dismiss option'                        => '',
				'checkout sessions available'           => true,
				'adaptive pricing'                      => 'yes',
				'account country'                       => 'US',
				'store currency'                        => 'USD',
				'enabled payment method IDs'            => [
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::KLARNA,
				],
				'expected payment method IDs in notice' => [],
			],
			'shown when Adaptive Pricing is enabled but Checkout Sessions are unavailable' => [
				'is stripe settings page'               => false,
				'is gateway enabled'                    => true,
				'dismiss option'                        => '',
				'checkout sessions available'           => false,
				'adaptive pricing'                      => 'yes',
				'account country'                       => 'US',
				'store currency'                        => 'USD',
				'enabled payment method IDs'            => [
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::KLARNA,
				],
				'expected payment method IDs in notice' => [
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::KLARNA,
				],
			],
			'shown when Adaptive Pricing is enabled but unavailable for the account'       => [
				'is stripe settings page'               => false,
				'is gateway enabled'                    => true,
				'dismiss option'                        => '',
				'checkout sessions available'           => true,
				'adaptive pricing'                      => 'yes',
				'account country'                       => 'IN',
				'store currency'                        => 'USD',
				'enabled payment method IDs'            => [
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::KLARNA,
				],
				'expected payment method IDs in notice' => [
					WC_Stripe_Payment_Methods::EPS,
					WC_Stripe_Payment_Methods::BANCONTACT,
					WC_Stripe_Payment_Methods::IDEAL,
					WC_Stripe_Payment_Methods::KLARNA,
				],
			],
		];
	}

	/**
	 * Test that the invalid keys notice is shown when account data is not valid.
	 *
	 * @return void
	 */
	public function test_invalid_keys_notice_is_shown_when_account_data_is_not_valid() {
		// We need to re-create the mock object to override the mocked 'get_cached_account_data' function.
		WC_Stripe::get_instance()->account = $this->getMockBuilder( 'WC_Stripe_Account' )
			->disableOriginalConstructor()
			->onlyMethods(
				[
					'get_cached_account_data',
				]
			)
			->getMock();
		WC_Stripe::get_instance()->account->method( 'get_cached_account_data' )->willReturn( null );

		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'enabled'         => 'yes',
				'testmode'        => 'no',
				'publishable_key' => 'pk_live_invalid_test_key',
				'secret_key'      => 'sk_live_invalid_test_secret',
			]
		);
		update_option( 'wc_stripe_show_style_notice', 'no' );
		update_option( 'wc_stripe_show_sca_notice', 'no' );
		update_option( 'wc_stripe_show_legacy_deprecation_notice', 'no' );
		update_option( 'home', 'https://...' );

		$notices = new WC_Stripe_Admin_Notices();
		ob_start();
		$notices->admin_notices();
		ob_end_clean();

		if ( WC_Stripe_Helper::is_wc_lt( WC_STRIPE_FUTURE_MIN_WC_VER ) ) {
			$this->assertCount( 2, $notices->notices );
			$this->assertArrayHasKey( 'wcver', $notices->notices );
		} else {
			$this->assertCount( 1, $notices->notices );
		}

		$this->assertArrayHasKey( 'keys', $notices->notices );
		$this->assertMatchesRegularExpression( '/Your customers cannot use Stripe on checkout/', $notices->notices['keys']['message'] );
	}

	/**
	 * Test for `subscription_check_detachment`.
	 *
	 * @return void
	 * @dataProvider provide_test_subscription_check_detachment
	 */
	public function test_subscription_check_detachment( $hpos_enabled, $theorder_global, $request_params, $post_globals ) {
		global $theorder;
		$original_order = $theorder;

		if ( count( $request_params ) > 0 ) {
			$_REQUEST = $request_params;
		}

		if ( count( $post_globals ) > 0 ) {
			foreach ( $post_globals as $key => $value ) {
				$GLOBALS[ $key ] = $value;
				if ( 'post' === $key && is_a( $value, 'WC_Subscription' ) ) {
					WC_Subscriptions::set_wcs_get_subscription(
						function ( $id ) use ( $value ) {
							return $value;
						}
					);
				}
			}
		}

		if ( $hpos_enabled ) {
			// Bypass the WooCommerce "orders out of sync" guard that prevents
			// toggling HPOS in test environments with leftover order data.
			// The guard is a `pre_update_option` filter at priority 999.
			$cot_ctrl = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class );
			remove_filter( 'pre_update_option', [ $cot_ctrl, 'process_pre_update_option' ], 999 );
			update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
			add_filter( 'pre_update_option', [ $cot_ctrl, 'process_pre_update_option' ], 999, 3 );
		} else {
			update_option( 'woocommerce_custom_orders_table_enabled', 'no' );
		}

		if ( ! is_null( $theorder_global ) ) {
			$theorder = $theorder_global;
		}

		// Mock response from Stripe API.
		$test_request = function () {
			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode(
					[
						'customer' => null,
					]
				),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		$notices = new WC_Stripe_Admin_Notices();
		$notices->subscription_check_detachment();

		$actual = $notices->notices;

		// Clean up.
		remove_filter( 'pre_http_request', $test_request, 10, 3 );

		unset( $_REQUEST );
		if ( count( $post_globals ) > 0 ) {
			foreach ( $post_globals as $key => $value ) {
				unset( $GLOBALS[ $key ] );
			}
			WC_Subscriptions::$wcs_get_subscription = null;
		}

		$theorder = $original_order;
		WC_Stripe_Database_Cache::delete( 'payment_method_for_source_src_123' );

		$this->assertCount( 1, $actual );
		$this->assertArrayHasKey( 'subscription_detached', $actual );
		$this->assertStringContainsString( 'The payment method for this subscription has been detached', $actual['subscription_detached']['message'] );
	}

	/**
	 * Provider for `test_subscription_check_detachment`.
	 *
	 * @return array
	 */
	public function provide_test_subscription_check_detachment() {
		$source_id = 'src_123';

		WC_Stripe_Database_Cache::delete( 'payment_method_for_source_' . $source_id );

		$subscription = new WC_Subscription();
		$subscription->set_id( 123 );
		$subscription->set_status( 'active' );
		$subscription->set_payment_method( 'stripe_klarna' );
		$subscription->save();

		$subscription->update_meta_data( '_stripe_source_id', $source_id );
		$subscription->save_meta_data();

		return [
			'HPOS enabled, theorder global' => [
				'hpos enabled'    => true,
				'theorder global' => $subscription,
				'request params'  => [
					'page' => 'wc-orders--shop_subscription',
					'id'   => $subscription->get_id(),
				],
				'post globals'    => [],
			],
			'HPOS disabled, post globals'   => [
				'hpos enabled'    => false,
				'theorder global' => null,
				'request params'  => [
					'page'   => 'wc-orders--shop_subscription',
					'id'     => $subscription->get_id(),
					'post'   => $subscription,
					'action' => 'edit',
				],
				'post globals'    => [
					'post' => $subscription,
				],
			],
		];
	}

	/**
	 * Test that subscription_detached notice is not shown when dismissed via post meta.
	 *
	 * @return void
	 */
	public function test_subscription_check_detachment_not_shown_when_dismissed() {
		$source_id    = 'src_123_dismissed';
		$meta_key     = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Admin_Notices::class, 'DETACHED_NOTICE_DISMISSED_META', 'string' );
		$subscription = new WC_Subscription();

		$subscription->set_id( 124 );
		$subscription->set_status( 'active' );
		$subscription->set_payment_method( 'stripe_klarna' );
		$subscription->save();
		$subscription->update_meta_data( '_stripe_source_id', $source_id );
		$subscription->update_meta_data( $meta_key, 'yes' );
		$subscription->save_meta_data();

		// Ensure HPOS is enabled so is_subscription_edit_page() recognises the request params.
		$cot_ctrl = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class );
		remove_filter( 'pre_update_option', [ $cot_ctrl, 'process_pre_update_option' ], 999 );
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		add_filter( 'pre_update_option', [ $cot_ctrl, 'process_pre_update_option' ], 999, 3 );

		$_REQUEST = [
			'page' => 'wc-orders--shop_subscription',
			'id'   => $subscription->get_id(),
		];

		global $theorder;
		$original_order = $theorder;
		$theorder       = $subscription;

		$test_request = function () {
			return [
				'response' => 200,
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'body'     => wp_json_encode(
					[
						'customer' => null,
					]
				),
			];
		};

		add_filter( 'pre_http_request', $test_request, 10, 3 );

		$notices = new WC_Stripe_Admin_Notices();
		$notices->subscription_check_detachment();

		remove_filter( 'pre_http_request', $test_request, 10, 3 );
		unset( $_REQUEST );
		$theorder = $original_order;
		WC_Stripe_Database_Cache::delete( 'payment_method_for_source_' . $source_id );

		$this->assertArrayNotHasKey( 'subscription_detached', $notices->notices );
		$this->assertSame( 'yes', $subscription->get_meta( $meta_key ) );
	}

	/**
	 * Test that the dismissed subscription_detached notice meta is cleared when the payment method is no longer detached.
	 *
	 * @return void
	 */
	public function test_subscription_check_detachment_clears_dismissed_meta_when_not_detached() {
		$source_id    = 'src_123_attached';
		$meta_key     = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Admin_Notices::class, 'DETACHED_NOTICE_DISMISSED_META', 'string' );
		$subscription = new WC_Subscription();

		$subscription->set_id( 125 );
		$subscription->set_status( 'active' );
		$subscription->set_payment_method( 'stripe_klarna' );
		$subscription->save();
		$subscription->update_meta_data( '_stripe_source_id', $source_id );
		$subscription->update_meta_data( $meta_key, 'yes' );
		$subscription->save_meta_data();

		WC_Stripe_Database_Cache::set(
			'payment_method_for_source_' . $source_id,
			(object) [ 'customer' => 'cus_123' ],
			HOUR_IN_SECONDS
		);

		// Ensure HPOS is enabled so is_subscription_edit_page() recognises the request params.
		$cot_ctrl = wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController::class );
		remove_filter( 'pre_update_option', [ $cot_ctrl, 'process_pre_update_option' ], 999 );
		update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
		add_filter( 'pre_update_option', [ $cot_ctrl, 'process_pre_update_option' ], 999, 3 );

		$_REQUEST = [
			'page' => 'wc-orders--shop_subscription',
			'id'   => $subscription->get_id(),
		];

		global $theorder;
		$original_order = $theorder;
		$theorder       = $subscription;

		$notices = new WC_Stripe_Admin_Notices();
		$notices->subscription_check_detachment();

		unset( $_REQUEST );
		$theorder = $original_order;
		WC_Stripe_Database_Cache::delete( 'payment_method_for_source_' . $source_id );

		$this->assertArrayNotHasKey( 'subscription_detached', $notices->notices );
		$this->assertSame( '', $subscription->get_meta( $meta_key ) );
	}

	/**
	 * Test that dismissing the subscription_detached notice sets the post meta.
	 *
	 * @param string $request_param The request parameter key for the subscription ID.
	 * @return void
	 * @dataProvider provide_hide_notices_subscription_detached_paths
	 */
	public function test_hide_notices_dismisses_subscription_detached_notice( $request_param ) {
		$admin_user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin_user );

		$subscription = new WC_Subscription();
		$subscription->set_status( 'active' );
		$subscription->save();

		WC_Subscriptions::set_wcs_get_subscription(
			function ( $id ) use ( $subscription ) {
				return $subscription;
			}
		);

		$_GET['wc-stripe-hide-notice']   = 'subscription_detached';
		$_GET['_wc_stripe_notice_nonce'] = wp_create_nonce( 'wc_stripe_hide_notices_nonce' );
		$_REQUEST[ $request_param ]      = $subscription->get_id();

		$notices = $this->create_admin_notices_instance();
		$notices->hide_notices();

		$meta_key = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Admin_Notices::class, 'DETACHED_NOTICE_DISMISSED_META', 'string' );

		try {
			$this->assertEquals( 'yes', $subscription->get_meta( $meta_key ) );
		} finally {
			WC_Subscriptions::$wcs_get_subscription = null;
			unset( $_GET['wc-stripe-hide-notice'], $_GET['_wc_stripe_notice_nonce'], $_REQUEST[ $request_param ] );
		}
	}

	/**
	 * Data provider for test_hide_notices_dismisses_subscription_detached_notice.
	 *
	 * @return array
	 */
	public function provide_hide_notices_subscription_detached_paths() {
		return [
			'HPOS path'     => [ 'id' ],
			'non-HPOS path' => [ 'post' ],
		];
	}

	/**
	 * Test that hide_notices does nothing for subscription_detached when no subscription ID param is present.
	 *
	 * @return void
	 */
	public function test_hide_notices_subscription_detached_no_param_does_nothing() {
		unset( $_REQUEST['post'], $_REQUEST['id'] );
		$admin_user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin_user );

		$subscription = new WC_Subscription();
		$subscription->set_status( 'active' );
		$subscription->save();

		$_GET['wc-stripe-hide-notice']   = 'subscription_detached';
		$_GET['_wc_stripe_notice_nonce'] = wp_create_nonce( 'wc_stripe_hide_notices_nonce' );

		$notices = $this->create_admin_notices_instance();
		$notices->hide_notices();

		try {
			$meta_key = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Admin_Notices::class, 'DETACHED_NOTICE_DISMISSED_META', 'string' );
			$this->assertEmpty( $subscription->get_meta( $meta_key ) );
		} finally {
			unset( $_GET['wc-stripe-hide-notice'], $_GET['_wc_stripe_notice_nonce'], $_REQUEST['post'], $_REQUEST['id'] );
		}
	}

	/**
	 * Test that hide_notices for subscription_detached with a non-existent subscription ID is a no-op.
	 *
	 * @return void
	 */
	public function test_hide_notices_subscription_detached_nonexistent_id_does_nothing() {
		unset( $_REQUEST['post'] );
		$admin_user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin_user );

		$subscription = new WC_Subscription();
		$subscription->set_status( 'active' );
		$subscription->save();

		$_GET['wc-stripe-hide-notice']   = 'subscription_detached';
		$_GET['_wc_stripe_notice_nonce'] = wp_create_nonce( 'wc_stripe_hide_notices_nonce' );
		$_REQUEST['id']                  = 999999; // Non-existent subscription.

		$notices = $this->create_admin_notices_instance();
		$notices->hide_notices();

		try {
			$meta_key = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Admin_Notices::class, 'DETACHED_NOTICE_DISMISSED_META', 'string' );
			$this->assertEmpty( $subscription->get_meta( $meta_key ) );
		} finally {
			unset( $_GET['wc-stripe-hide-notice'], $_GET['_wc_stripe_notice_nonce'], $_REQUEST['post'], $_REQUEST['id'] );
		}
	}

	/**
	 * Tests for `subscription_check_detachment_bulk_action`.
	 *
	 * @param array|null $request_params Request parameters to simulate.
	 * @param int $expected_count Expected number of notices.
	 * @param string $expected_content Expected content in the notice message.
	 * @return void
	 *
	 * @dataProvider provide_test_subscription_check_detachment_bulk_action
	 */
	public function test_subscription_check_detachment_bulk_action( $request_params, $subscriptions, $expected_count, $expected_content ) {
		if ( $request_params ) {
			$_REQUEST = $request_params;
		}

		if ( count( $subscriptions ) > 0 ) {
			WC_Subscriptions::set_wcs_get_subscription(
				function ( $id ) use ( $subscriptions ) {
					return $subscriptions[0];
				}
			);
		}

		$notices = new WC_Stripe_Admin_Notices();
		$notices->subscription_check_detachment_bulk_action();

		$actual = $notices->notices;

		// Clean up.
		unset( $_REQUEST );
		WC_Subscriptions::$wcs_get_subscription = null;

		$this->assertCount( $expected_count, $actual );

		if ( $expected_content ) {
			$this->assertArrayHasKey( 'subscription_detached_bulk_action', $actual );
			$this->assertStringContainsString( $expected_content, $actual['subscription_detached_bulk_action']['message'] );
			if ( count( $subscriptions ) > 0 ) {
				$this->assertStringContainsString( 'rel="noopener noreferrer"', $actual['subscription_detached_bulk_action']['message'] );
			}
		} else {
			$this->assertArrayNotHasKey( 'subscription_detached_bulk_action', $actual );
		}
	}

	/**
	 * Data provider for `test_subscription_check_detachment_bulk_action`.
	 *
	 * @return array
	 */
	public function provide_test_subscription_check_detachment_bulk_action() {
		$subscription = new WC_Subscription();
		$subscription->save();

		return [
			'detached subscription IDs, but not actual subscriptions' => [
				'request params'   => [ 'detached-subscriptions' => '123' ],
				'subscriptions'    => [],
				'expected count'   => 1,
				'expected content' => 'No detached subscriptions found.',
			],
			'detached subscription IDs, with actual subscriptions'    => [
				'request params'   => [ 'detached-subscriptions' => '123' ],
				'subscriptions'    => [ $subscription ],
				'expected count'   => 1,
				'expected content' => 'Below are the affected subscriptions and their update links:',
			],
			'no detached subscriptions'                               => [
				'request params'   => null,
				'subscriptions'    => [],
				'expected count'   => 0,
				'expected content' => '',
			],
		];
	}

	/**
	 * Creates a WC_Stripe_Admin_Notices instance with hooks removed to prevent side effects.
	 *
	 * @return WC_Stripe_Admin_Notices
	 */
	private function create_admin_notices_instance(): WC_Stripe_Admin_Notices {
		remove_all_actions( 'admin_notices' );
		remove_all_actions( 'wp_loaded' );
		remove_all_actions( 'woocommerce_stripe_updated' );
		return new WC_Stripe_Admin_Notices();
	}

	/**
	 * Test that {@see WC_Stripe_Admin_Notices::check_update_notices()} sets the ECE location notice flag correctly based on the previous version.
	 *
	 * @param string|null $previous_version Version to set as previous, or null to delete.
	 * @param string|null $initial_flag     Initial value for the notice option, or null to delete.
	 * @param string|false $expected        Expected option value after stripe_updated().
	 *
	 * @dataProvider provide_ece_location_flag_scenarios
	 */
	public function test_check_update_notices_sets_ece_location_flag( $previous_version, $initial_flag, $expected ) {
		if ( null === $previous_version ) {
			delete_option( 'wc_stripe_version' );
		} else {
			update_option( 'wc_stripe_version', $previous_version );
		}

		if ( null === $initial_flag ) {
			delete_option( 'wc_stripe_show_ece_location_notice' );
		} else {
			update_option( 'wc_stripe_show_ece_location_notice', $initial_flag );
		}

		WC_Stripe_Admin_Notices::check_update_notices( $previous_version );

		$this->assertSame( $expected, get_option( 'wc_stripe_show_ece_location_notice' ) );
	}

	/**
	 * Data provider for test_stripe_updated_sets_ece_location_flag.
	 *
	 * @return array
	 */
	public function provide_ece_location_flag_scenarios(): array {
		return [
			'affected version sets flag'                    => [ '10.2.0', null, 'yes' ],
			'affected version does not overwrite dismissal' => [ '10.2.0', 'no', 'no' ],
			'pre-affected version does not set flag'        => [ '10.0.0', null, false ],
			'post-fix version does not set flag'            => [ '10.4.0', null, false ],
			'fresh install does not set flag'               => [ null, null, false ],
		];
	}

	/**
	 * Test that check_express_checkout_location() shows or hides the notice based on settings.
	 *
	 * @param string|null $flag_value       Value for the notice option, or null to delete.
	 * @param array       $stripe_settings  Stripe settings to set.
	 * @param bool        $expect_notice    Whether the notice should be present.
	 *
	 * @dataProvider provide_ece_location_notice_scenarios
	 */
	public function test_ece_location_notice_display( $flag_value, array $stripe_settings, bool $expect_notice ) {
		if ( null === $flag_value ) {
			delete_option( 'wc_stripe_show_ece_location_notice' );
		} else {
			update_option( 'wc_stripe_show_ece_location_notice', $flag_value );
		}

		update_option( 'woocommerce_stripe_settings', $stripe_settings );

		$notices = $this->create_admin_notices_instance();
		$notices->check_express_checkout_location();

		if ( $expect_notice ) {
			$this->assertArrayHasKey( 'ece_location', $notices->notices );
		} else {
			$this->assertArrayNotHasKey( 'ece_location', $notices->notices );
		}
	}

	/**
	 * Data provider for test_ece_location_notice_display.
	 *
	 * @return array
	 */
	public function provide_ece_location_notice_scenarios(): array {
		$base_settings = [
			'enabled'          => 'yes',
			'express_checkout' => 'yes',
		];

		return [
			'shown when all criteria met (product+cart, no checkout)' => [
				'yes',
				array_merge( $base_settings, [ 'express_checkout_button_locations' => [ 'product', 'cart' ] ] ),
				true,
			],
			'not shown when express checkout disabled'                => [
				'yes',
				array_merge(
					$base_settings,
					[
						'express_checkout'                  => 'no',
						'express_checkout_button_locations' => [ 'product', 'cart' ],
					]
				),
				false,
			],
			'not shown when checkout already in locations'            => [
				'yes',
				array_merge( $base_settings, [ 'express_checkout_button_locations' => [ 'product', 'cart', 'checkout' ] ] ),
				false,
			],
			'not shown when product not in locations'                 => [
				'yes',
				array_merge( $base_settings, [ 'express_checkout_button_locations' => [ 'cart' ] ] ),
				false,
			],
			'shown when only another method has checkout'             => [
				'yes',
				array_merge(
					$base_settings,
					[
						'express_checkout_button_locations' => [ 'product', 'cart' ],
						'link_button_locations'             => [ 'checkout' ],
					]
				),
				true,
			],
			'not shown when notice dismissed'                         => [
				'no',
				array_merge( $base_settings, [ 'express_checkout_button_locations' => [ 'product', 'cart' ] ] ),
				false,
			],
			'not shown when flag never set'                           => [
				null,
				array_merge( $base_settings, [ 'express_checkout_button_locations' => [ 'product', 'cart' ] ] ),
				false,
			],
		];
	}

	/**
	 * Test that dismissing the ece_location notice sets the option to 'no'.
	 */
	public function test_hide_notices_dismisses_ece_location_notice() {
		$admin_user = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $admin_user );

		update_option( 'wc_stripe_show_ece_location_notice', 'yes' );

		$_GET['wc-stripe-hide-notice']   = 'ece_location';
		$_GET['_wc_stripe_notice_nonce'] = wp_create_nonce( 'wc_stripe_hide_notices_nonce' );

		$notices = $this->create_admin_notices_instance();
		$notices->hide_notices();

		$this->assertEquals( 'no', get_option( 'wc_stripe_show_ece_location_notice' ) );

		unset( $_GET['wc-stripe-hide-notice'], $_GET['_wc_stripe_notice_nonce'] );
	}

	/**
	 * Dismissing an Adaptive Pricing "now active" notice records a Tracks event for that notice.
	 *
	 * @dataProvider provide_ap_notices_to_dismiss
	 *
	 * @param string $notice_key Notice key in the dismiss link.
	 * @param string $option     Option that controls the notice.
	 * @param string $banner     Expected `banner` property of the event.
	 */
	public function test_hide_notices_records_tracks_event_for_ap_notices( string $notice_key, string $option, string $banner ): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		update_option( $option, 'yes' );

		$_GET['wc-stripe-hide-notice']   = $notice_key;
		$_GET['_wc_stripe_notice_nonce'] = wp_create_nonce( 'wc_stripe_hide_notices_nonce' );

		$this->start_capturing_tracks_events();
		$this->create_admin_notices_instance()->hide_notices();
		$this->stop_capturing_tracks_events();

		unset( $_GET['wc-stripe-hide-notice'], $_GET['_wc_stripe_notice_nonce'] );

		$this->assertSame( 'no', get_option( $option ) );
		$events = $this->get_captured_tracks_event_properties( 'wcadmin_wcstripe_ap_banner_dismissed' );
		$this->assertCount( 1, $events );
		$this->assertSame( $banner, $events[0]['banner'] );
	}

	/**
	 * Running the dismiss again (a refresh keeps the dismiss parameters in the URL) or dismissing a notice that
	 * is not shown records no event, so the event counts real dismissals only.
	 *
	 * @dataProvider provide_ap_notices_to_dismiss
	 *
	 * @param string $notice_key Notice key in the dismiss link.
	 * @param string $option     Option that controls the notice.
	 * @param string $banner     Expected `banner` property of the event.
	 */
	public function test_hide_notices_records_ap_tracks_event_only_when_notice_was_shown( string $notice_key, string $option, string $banner ): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		delete_option( $option );

		$_GET['wc-stripe-hide-notice']   = $notice_key;
		$_GET['_wc_stripe_notice_nonce'] = wp_create_nonce( 'wc_stripe_hide_notices_nonce' );

		$this->start_capturing_tracks_events();
		$notices = $this->create_admin_notices_instance();
		// Option missing: the notice was never shown.
		$notices->hide_notices();
		// Shown, dismissed, then the page is refreshed.
		update_option( $option, 'yes' );
		$notices->hide_notices();
		$notices->hide_notices();
		$this->stop_capturing_tracks_events();

		unset( $_GET['wc-stripe-hide-notice'], $_GET['_wc_stripe_notice_nonce'] );

		$this->assertSame( 'no', get_option( $option ) );
		$events = $this->get_captured_tracks_event_properties( 'wcadmin_wcstripe_ap_banner_dismissed' );
		$this->assertCount( 1, $events );
		$this->assertSame( $banner, $events[0]['banner'] );
	}

	/**
	 * Data provider for the Adaptive Pricing notice dismissal tests.
	 *
	 * @return array
	 */
	public function provide_ap_notices_to_dismiss(): array {
		return [
			'OCS and AP notice' => [ 'ocs_ap_banner', 'wc_stripe_show_ocs_ap_banner', 'ocs_ap' ],
			'AP only notice'    => [ 'ap_only_banner', 'wc_stripe_show_ap_only_banner', 'ap_only' ],
		];
	}

	/**
	 * The password cleanup notice is visible only to administrators and contains aggregate data.
	 *
	 * @dataProvider password_cleanup_count_provider
	 */
	public function test_express_checkout_password_cleanup_notice_visibility( int $user_count ): void {
		$complete_option = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Express_Checkout_Password_Cleanup::class, 'COMPLETE_OPTION', 'string' );
		$result_option   = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Express_Checkout_Password_Cleanup::class, 'RESULT_OPTION', 'string' );

		update_option( $complete_option, 'yes', false );
		update_option(
			$result_option,
			[
				'affected'   => true,
				'user_count' => $user_count,
			],
			false
		);

		try {
			wp_set_current_user( $this->factory->user->create( [ 'role' => 'shop_manager' ] ) );
			$notices = $this->create_admin_notices_instance();
			$notices->check_express_checkout_password_cleanup();
			$this->assertArrayNotHasKey( 'express_checkout_password_cleanup', $notices->notices );

			wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
			$notices = $this->create_admin_notices_instance();
			$notices->check_express_checkout_password_cleanup();
			$this->assertArrayHasKey( 'express_checkout_password_cleanup', $notices->notices );
			$message = $notices->notices['express_checkout_password_cleanup']['message'];
			$this->assertStringContainsString( 'removed account password data', $message );
			if ( $user_count > 0 ) {
				$this->assertStringContainsString( $user_count . ' customer account', $message );
			} else {
				$this->assertStringNotContainsString( 'customer accounts were identified', $message );
			}
		} finally {
			delete_option( $complete_option );
			delete_option( $result_option );
		}
	}

	public function password_cleanup_count_provider(): array {
		return [
			'no matching accounts' => [ 0 ],
			'one account'          => [ 1 ],
			'multiple accounts'    => [ 2 ],
		];
	}

	/**
	 * Dismissing the notice does not remove the retained cleanup state.
	 */
	public function test_hide_notices_dismisses_express_checkout_password_cleanup_notice(): void {
		$result_option    = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Express_Checkout_Password_Cleanup::class, 'RESULT_OPTION', 'string' );
		$dismissed_option = WC_Stripe_Test_Helper::get_class_const_value( WC_Stripe_Express_Checkout_Password_Cleanup::class, 'NOTICE_DISMISSED_OPTION', 'string' );

		update_option(
			$result_option,
			[
				'affected'   => true,
				'user_count' => 1,
			],
			false
		);
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'shop_manager' ] ) );
		$_GET['wc-stripe-hide-notice']   = 'express_checkout_password_cleanup';
		$_GET['_wc_stripe_notice_nonce'] = wp_create_nonce( 'wc_stripe_hide_notices_nonce' );

		try {
			$notices = $this->create_admin_notices_instance();
			$notices->hide_notices();
			$this->assertFalse( get_option( $dismissed_option ) );

			wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
			$_GET['_wc_stripe_notice_nonce'] = wp_create_nonce( 'wc_stripe_hide_notices_nonce' );
			$notices->hide_notices();

			$this->assertSame( 'yes', get_option( $dismissed_option ) );
			$this->assertSame(
				[
					'affected'   => true,
					'user_count' => 1,
				],
				get_option( $result_option )
			);
		} finally {
			delete_option( $result_option );
			delete_option( $dismissed_option );
			unset( $_GET['wc-stripe-hide-notice'], $_GET['_wc_stripe_notice_nonce'] );
		}
	}

	/**
	 * The outage notice should be shown when WC_Stripe_API_Outage_Status flags an outage.
	 */
	public function test_api_outage_notice_is_shown_when_in_outage() {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		WC_Stripe_API_Outage_Status::record_outage();

		$notices = new WC_Stripe_Admin_Notices();
		ob_start();
		$notices->admin_notices();
		ob_end_clean();

		$this->assertArrayHasKey( 'api_outage', $notices->notices );
		$this->assertMatchesRegularExpression( '/Stripe is temporarily unreachable/', $notices->notices['api_outage']['message'] );

		WC_Stripe_API_Outage_Status::record_success();
	}

	/**
	 * No outage notice when the flag isn't set.
	 */
	public function test_api_outage_notice_is_not_shown_when_no_outage() {
		WC_Stripe_API_Outage_Status::record_success();
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		$notices = new WC_Stripe_Admin_Notices();
		ob_start();
		$notices->admin_notices();
		ob_end_clean();

		$this->assertArrayNotHasKey( 'api_outage', $notices->notices );
	}

	/**
	 * The "couldn't connect" notice should be suppressed during an outage to
	 * avoid contradicting the outage notice.
	 */
	public function test_couldnt_connect_notice_is_suppressed_during_outage() {
		WC_Stripe::get_instance()->account = $this->getMockBuilder( 'WC_Stripe_Account' )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_cached_account_data' ] )
			->getMock();
		WC_Stripe::get_instance()->account->method( 'get_cached_account_data' )->willReturn( null );

		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'enabled'         => 'yes',
				'testmode'        => 'no',
				'publishable_key' => 'pk_live_valid_key',
				'secret_key'      => 'sk_live_valid_key',
			]
		);
		update_option( 'wc_stripe_show_style_notice', 'no' );
		update_option( 'wc_stripe_show_sca_notice', 'no' );
		update_option( 'wc_stripe_show_legacy_deprecation_notice', 'no' );

		WC_Stripe_API_Outage_Status::record_outage();

		$notices = new WC_Stripe_Admin_Notices();
		ob_start();
		$notices->admin_notices();
		ob_end_clean();

		$this->assertArrayHasKey( 'api_outage', $notices->notices );
		// The "couldn't connect" notice uses the 'keys' slug — make sure it's not present.
		if ( isset( $notices->notices['keys'] ) ) {
			$this->assertDoesNotMatchRegularExpression(
				'/Your customers cannot use Stripe on checkout/',
				$notices->notices['keys']['message']
			);
		}

		WC_Stripe_API_Outage_Status::record_success();
	}

	/**
	 * The outage notice is suppressed on local/development but kept on staging
	 * and production.
	 *
	 * @dataProvider provide_outage_notice_environment_gating
	 *
	 * @param string $environment_type Value returned by wp_get_environment_type().
	 * @param bool   $expect_notice    Whether the outage notice should be added.
	 */
	public function test_api_outage_notice_is_gated_by_environment( string $environment_type, bool $expect_notice ) {
		WC_Stripe_API_Outage_Status::record_outage();

		$notices = $this->getMockBuilder( WC_Stripe_Admin_Notices::class )
			->onlyMethods( [ 'get_environment_type' ] )
			->getMock();
		$notices->method( 'get_environment_type' )->willReturn( $environment_type );

		$notices->check_api_outage();

		$this->assertSame( $expect_notice, isset( $notices->notices['api_outage'] ) );

		WC_Stripe_API_Outage_Status::record_success();
	}

	/**
	 * @return array[] environment type => whether the notice should display.
	 */
	public function provide_outage_notice_environment_gating(): array {
		return [
			'local environment suppresses notice'       => [ 'local', false ],
			'development environment suppresses notice' => [ 'development', false ],
			'staging environment shows notice'          => [ 'staging', true ],
			'production environment shows notice'       => [ 'production', true ],
		];
	}

	/**
	 * Injects a (possibly mocked) main Stripe gateway into the singleton so
	 * check_ocs_ap_update_notices() reads our controlled OC/AP state.
	 *
	 * @param WC_Stripe_UPE_Payment_Gateway|null $gateway The gateway to inject, or null to reset.
	 *
	 * @return void
	 */
	private function set_main_stripe_gateway( $gateway ): void {
		$closure = Closure::bind(
			function () use ( $gateway ) {
				$this->stripe_gateway = $gateway;
			},
			woocommerce_gateway_stripe(),
			WC_Stripe::class
		);
		$closure();
	}

	/**
	 * The OCS/AP banner visibility options written by the 10.8 migration.
	 *
	 * @return string[]
	 */
	private function ocs_ap_banner_options(): array {
		return [
			'wc_stripe_show_ocs_ap_banner',
			'wc_stripe_show_ap_only_banner',
			'wc_stripe_show_ocs_only_banner',
		];
	}

	/**
	 * The OCS/AP "now active" notices show exactly one banner on a WooCommerce
	 * admin screen, gated by the per-banner option plus the OC/AP/India state,
	 * in priority order (OCS+AP > AP-only > OCS-only).
	 *
	 * @param bool        $is_oc_enabled    Whether Optimized Checkout is enabled.
	 * @param string      $adaptive_pricing The adaptive_pricing gateway option value.
	 * @param string      $account_country  The connected account country.
	 * @param array       $options          Banner visibility options to set.
	 * @param string|null $expected_slug    The notice slug expected, or null for none.
	 *
	 * @dataProvider provide_ocs_ap_update_notices
	 *
	 * @return void
	 */
	public function test_ocs_ap_update_notices_display(
		bool $is_oc_enabled,
		string $adaptive_pricing,
		string $account_country,
		array $options,
		$expected_slug
	): void {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		set_current_screen( 'woocommerce_page_wc-settings' );

		foreach ( $this->ocs_ap_banner_options() as $option ) {
			delete_option( $option );
		}
		foreach ( $options as $option => $value ) {
			update_option( $option, $value );
		}

		$account_backup = WC_Stripe::get_instance()->account;

		$account = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->getMock();
		$account->method( 'get_account_country' )->willReturn( $account_country );
		WC_Stripe::get_instance()->account = $account;

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'is_oc_enabled', 'get_option' ] )
			->getMock();
		$gateway->method( 'is_oc_enabled' )->willReturn( $is_oc_enabled );
		$gateway->method( 'get_option' )->willReturnCallback(
			static function ( $key ) use ( $adaptive_pricing ) {
				return 'adaptive_pricing' === $key ? $adaptive_pricing : 'no';
			}
		);
		$this->set_main_stripe_gateway( $gateway );

		try {
			$notices = new WC_Stripe_Admin_Notices();
			$notices->check_ocs_ap_update_notices();

			if ( null === $expected_slug ) {
				$this->assertCount( 0, $notices->notices );
			} else {
				$expected_notice_fragment = WC_Stripe_Admin_Notices_Test::get_expected_notice_fragment( $expected_slug );
				$this->assertCount( 1, $notices->notices );
				$this->assertArrayHasKey( $expected_slug, $notices->notices );
				$this->assertStringContainsString(
					$expected_notice_fragment,
					$notices->notices[ $expected_slug ]['message']
				);
				$this->assertTrue( $notices->notices[ $expected_slug ]['dismissible'] );
			}
		} finally {
			WC_Stripe::get_instance()->account = $account_backup;
			$this->set_main_stripe_gateway( null );
			foreach ( $this->ocs_ap_banner_options() as $option ) {
				delete_option( $option );
			}
		}
	}

	/**
	 * Get distinctive copy fragment for each OCS/AP notice slug.
	 *
	 * @param string $slug The notice slug.
	 *
	 * @return string The distinctive copy fragment.
	 */
	private static function get_expected_notice_fragment( string $slug ): string {
		$fragments = [
			'ocs_ap_banner'   => 'Stripe Optimized Checkout Suite and Adaptive Pricing are now active',
			'ap_only_banner'  => 'Stripe Adaptive Pricing is now active',
			'ocs_only_banner' => 'Stripe Optimized Checkout is now active',
		];
		if ( isset( $fragments[ $slug ] ) ) {
			return $fragments[ $slug ];
		}
		return '';
	}

	/**
	 * Data provider for `test_ocs_ap_update_notices_display`.
	 *
	 * @return array
	 */
	public function provide_ocs_ap_update_notices(): array {
		return [
			'OCS+AP: option yes + OC + AP + non-IN'   => [ true, 'yes', 'US', [ 'wc_stripe_show_ocs_ap_banner' => 'yes' ], 'ocs_ap_banner' ],
			'OCS+AP suppressed for IN account'        => [ true, 'yes', 'IN', [ 'wc_stripe_show_ocs_ap_banner' => 'yes' ], null ],
			'OCS+AP suppressed when OC disabled'      => [ false, 'yes', 'US', [ 'wc_stripe_show_ocs_ap_banner' => 'yes' ], null ],
			'OCS+AP suppressed when AP disabled'      => [ true, 'no', 'US', [ 'wc_stripe_show_ocs_ap_banner' => 'yes' ], null ],
			'OCS+AP suppressed when option no'        => [ true, 'yes', 'US', [ 'wc_stripe_show_ocs_ap_banner' => 'no' ], null ],
			'AP-only: option yes + OC + AP + non-IN'  => [ true, 'yes', 'US', [ 'wc_stripe_show_ap_only_banner' => 'yes' ], 'ap_only_banner' ],
			'AP-only suppressed for IN account'       => [ true, 'yes', 'IN', [ 'wc_stripe_show_ap_only_banner' => 'yes' ], null ],
			'OCS-only: option yes + OC + AP disabled' => [ true, 'no', 'US', [ 'wc_stripe_show_ocs_only_banner' => 'yes' ], 'ocs_only_banner' ],
			'OCS-only suppressed when AP enabled'     => [ true, 'yes', 'US', [ 'wc_stripe_show_ocs_only_banner' => 'yes' ], null ],
			'OCS-only suppressed when OC disabled'    => [ false, 'no', 'US', [ 'wc_stripe_show_ocs_only_banner' => 'yes' ], null ],
			'no banner when no option set'            => [ true, 'yes', 'US', [], null ],
			'priority: OCS+AP wins over AP-only'      => [
				true,
				'yes',
				'US',
				[
					'wc_stripe_show_ocs_ap_banner'  => 'yes',
					'wc_stripe_show_ap_only_banner' => 'yes',
				],
				'ocs_ap_banner',
			],
		];
	}

	/**
	 * The OCS/AP notices are not shown outside WooCommerce admin screens.
	 *
	 * @return void
	 */
	public function test_ocs_ap_update_notices_not_shown_off_wc_screens(): void {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		set_current_screen( 'dashboard' );

		update_option( 'wc_stripe_show_ocs_ap_banner', 'yes' );

		$account_backup = WC_Stripe::get_instance()->account;

		$account = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->getMock();
		$account->method( 'get_account_country' )->willReturn( 'US' );
		WC_Stripe::get_instance()->account = $account;

		$gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'is_oc_enabled', 'get_option' ] )
			->getMock();
		$gateway->method( 'is_oc_enabled' )->willReturn( true );
		$gateway->method( 'get_option' )->willReturn( 'yes' );
		$this->set_main_stripe_gateway( $gateway );

		try {
			$notices = new WC_Stripe_Admin_Notices();
			$notices->check_ocs_ap_update_notices();
			$this->assertCount( 0, $notices->notices );
		} finally {
			WC_Stripe::get_instance()->account = $account_backup;
			$this->set_main_stripe_gateway( null );
			delete_option( 'wc_stripe_show_ocs_ap_banner' );
		}
	}

	/**
	 * Dismissing an OCS/AP notice flips its visibility option to 'no'.
	 *
	 * @param string $slug   The notice slug passed to the dismissal handler.
	 * @param string $option The option expected to be set to 'no'.
	 *
	 * @dataProvider provide_ocs_ap_dismissals
	 *
	 * @return void
	 */
	public function test_hide_notices_dismisses_ocs_ap_banners( string $slug, string $option ): void {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		update_option( $option, 'yes' );

		$_GET['wc-stripe-hide-notice']   = $slug;
		$_GET['_wc_stripe_notice_nonce'] = wp_create_nonce( 'wc_stripe_hide_notices_nonce' );

		try {
			$notices = new WC_Stripe_Admin_Notices();
			$notices->hide_notices();
			$this->assertSame( 'no', get_option( $option ) );
		} finally {
			unset( $_GET['wc-stripe-hide-notice'], $_GET['_wc_stripe_notice_nonce'] );
			delete_option( $option );
		}
	}

	/**
	 * Data provider for `test_hide_notices_dismisses_ocs_ap_banners`.
	 *
	 * @return array
	 */
	public function provide_ocs_ap_dismissals(): array {
		return [
			'OCS+AP'   => [ 'ocs_ap_banner', 'wc_stripe_show_ocs_ap_banner' ],
			'AP-only'  => [ 'ap_only_banner', 'wc_stripe_show_ap_only_banner' ],
			'OCS-only' => [ 'ocs_only_banner', 'wc_stripe_show_ocs_only_banner' ],
		];
	}

	/**
	 * Dismissing a webhook notice clears only the dismissed mode's option and
	 * leaves the other mode's outstanding notice in place, so a live-mode
	 * warning is never cleared by dismissing a test-mode one.
	 *
	 * @param string $option_getter The WC_Stripe_Webhook_Settings static method that returns the per-mode option name.
	 * @param string $slug        The per-mode dismissal slug (e.g. webhook_missing_live).
	 * @param string $dismissed   The mode being dismissed.
	 * @param string $retained    The mode whose notice must remain.
	 *
	 * @dataProvider provide_webhook_notice_dismissals
	 *
	 * @return void
	 */
	public function test_hide_notices_dismisses_webhook_notice_per_mode( string $option_getter, string $slug, string $dismissed, string $retained ): void {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		$dismissed_option = call_user_func( [ WC_Stripe_Webhook_Settings::class, $option_getter ], $dismissed );
		$retained_option  = call_user_func( [ WC_Stripe_Webhook_Settings::class, $option_getter ], $retained );
		update_option( $dismissed_option, 'yes' );
		update_option( $retained_option, 'yes' );

		$_GET['wc-stripe-hide-notice']   = $slug;
		$_GET['_wc_stripe_notice_nonce'] = wp_create_nonce( 'wc_stripe_hide_notices_nonce' );

		try {
			$notices = new WC_Stripe_Admin_Notices();
			$notices->hide_notices();

			$this->assertFalse( get_option( $dismissed_option ) );
			$this->assertSame( 'yes', get_option( $retained_option ) );
		} finally {
			unset( $_GET['wc-stripe-hide-notice'], $_GET['_wc_stripe_notice_nonce'] );
			delete_option( $dismissed_option );
			delete_option( $retained_option );
		}
	}

	/**
	 * Data provider for `test_hide_notices_dismisses_webhook_notice_per_mode`.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
	 */
	public function provide_webhook_notice_dismissals(): array {
		return [
			'missing live'       => [ 'get_webhook_missing_notice_option', 'webhook_missing_live', 'live', 'test' ],
			'missing test'       => [ 'get_webhook_missing_notice_option', 'webhook_missing_test', 'test', 'live' ],
			'manual secret live' => [ 'get_webhook_manual_secret_notice_option', 'webhook_manual_secret_live', 'live', 'test' ],
			'manual secret test' => [ 'get_webhook_manual_secret_notice_option', 'webhook_manual_secret_test', 'test', 'live' ],
		];
	}

	/**
	 * A flagged webhook notice shows only for its own mode, and its message names
	 * that mode, since each mode has its own translatable string.
	 *
	 * @param string $option_getter The WC_Stripe_Webhook_Settings static method that returns the per-mode option name.
	 * @param string $slug_prefix   The notice slug without the mode suffix.
	 * @param string $mode          The flagged mode.
	 * @param string $other_mode    The mode that is not flagged.
	 *
	 * @dataProvider provide_webhook_notice_modes
	 *
	 * @return void
	 */
	public function test_webhook_notice_message_names_its_mode( string $option_getter, string $slug_prefix, string $mode, string $other_mode ): void {
		WC_Stripe_Helper::update_main_stripe_settings( [ 'enabled' => 'yes' ] );
		$option = call_user_func( [ WC_Stripe_Webhook_Settings::class, $option_getter ], $mode );
		update_option( $option, 'yes' );

		try {
			$notices = new WC_Stripe_Admin_Notices();
			$notices->stripe_check_environment();

			$this->assertArrayHasKey( $slug_prefix . $mode, $notices->notices );
			$this->assertArrayNotHasKey( $slug_prefix . $other_mode, $notices->notices );
			$this->assertStringContainsString( "{$mode}-mode webhook", $notices->notices[ $slug_prefix . $mode ]['message'] );
		} finally {
			delete_option( $option );
		}
	}

	/**
	 * Data provider for `test_webhook_notice_message_names_its_mode`.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: string}>
	 */
	public function provide_webhook_notice_modes(): array {
		return [
			'missing live'       => [ 'get_webhook_missing_notice_option', 'webhook_missing_', 'live', 'test' ],
			'missing test'       => [ 'get_webhook_missing_notice_option', 'webhook_missing_', 'test', 'live' ],
			'manual secret live' => [ 'get_webhook_manual_secret_notice_option', 'webhook_manual_secret_', 'live', 'test' ],
			'manual secret test' => [ 'get_webhook_manual_secret_notice_option', 'webhook_manual_secret_', 'test', 'live' ],
		];
	}

	/**
	 * @dataProvider provide_radar_blocked_renewals_notice_screens
	 *
	 * @param string $screen_id     The current admin screen.
	 * @param bool   $expect_notice Whether the notice is shown.
	 */
	public function test_radar_blocked_renewals_notice_is_shown_on_woocommerce_screens( string $screen_id, bool $expect_notice ): void {
		global $wc_order_types;

		$original_order_types = $wc_order_types;
		$original_screen      = $GLOBALS['current_screen'] ?? null;
		wc_register_order_type( 'shop_subscription', [ 'class_name' => 'WC_Subscription' ] );
		set_current_screen( $screen_id );
		update_option( 'wc_stripe_radar_blocked_renewals_scan_complete', 'yes' );

		try {
			$this->create_on_hold_subscription_flagged_for_radar_block();
			$this->create_on_hold_subscription_flagged_for_radar_block();

			$notices = new WC_Stripe_Admin_Notices();
			$notices->check_radar_blocked_renewals();

			if ( ! $expect_notice ) {
				$this->assertArrayNotHasKey( 'radar_blocked_renewals', $notices->notices );
				return;
			}

			$notice = $notices->notices['radar_blocked_renewals'];
			$this->assertStringContainsString( '2 subscriptions are on hold because Stripe Radar blocked their renewal payment, and no further payment was attempted.', $notice['message'] );
			$this->assertStringContainsString( 'copy the &quot;Customer payment page&quot; link', $notice['message'] );
			$this->assertTrue( $notice['dismissible'] );
			$this->assertStringContainsString( esc_url( WC_Stripe_Radar_Blocked_Renewals::get_list_table_url() ), $notice['actions'][0] );
		} finally {
			delete_option( 'wc_stripe_radar_blocked_renewals_scan_complete' );
			delete_option( 'wc_stripe_radar_blocked_renewals_notice_dismissed' );
			unregister_post_type( 'shop_subscription' );
			$wc_order_types            = $original_order_types;
			$GLOBALS['current_screen'] = $original_screen; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		}
	}

	public function provide_radar_blocked_renewals_notice_screens(): array {
		return [
			'WooCommerce settings' => [ 'woocommerce_page_wc-settings', true ],
			'dashboard'            => [ 'dashboard', false ],
		];
	}

	public function test_radar_blocked_renewals_notice_can_be_dismissed(): void {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		$_GET['wc-stripe-hide-notice']   = 'radar_blocked_renewals';
		$_GET['_wc_stripe_notice_nonce'] = wp_create_nonce( 'wc_stripe_hide_notices_nonce' );

		try {
			( new WC_Stripe_Admin_Notices() )->hide_notices();

			$this->assertSame( 'yes', get_option( 'wc_stripe_radar_blocked_renewals_notice_dismissed' ) );
		} finally {
			unset( $_GET['wc-stripe-hide-notice'], $_GET['_wc_stripe_notice_nonce'] );
			delete_option( 'wc_stripe_radar_blocked_renewals_notice_dismissed' );
		}
	}

	/**
	 * Stores a flagged subscription on hold. The test double keeps its status in memory, so the stored status is written directly.
	 *
	 * @return void
	 */
	private function create_on_hold_subscription_flagged_for_radar_block(): void {
		global $wpdb;

		$subscription = new WC_Subscription();
		$subscription->update_meta_data( WC_Stripe_Radar_Blocked_Renewals::RENEWAL_ORDER_META_KEY, 1 );
		$subscription->save();

		if ( WC_Stripe_Woo_Compat_Utils::is_custom_orders_table_enabled() ) {
			$wpdb->update( $wpdb->prefix . 'wc_orders', [ 'status' => 'wc-on-hold' ], [ 'id' => $subscription->get_id() ] );
		} else {
			$wpdb->update( $wpdb->posts, [ 'post_status' => 'wc-on-hold' ], [ 'ID' => $subscription->get_id() ] );
		}
	}
}
