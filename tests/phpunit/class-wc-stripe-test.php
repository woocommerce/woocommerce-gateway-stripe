<?php

/**
 * These tests make assertions against the class WC_Stripe.
 *
 * Class WC_Stripe_Test
 *
 * @package WooCommerce/Stripe/WC_Stripe
 */
class WC_Stripe_Test extends WC_Mock_Stripe_API_Unit_Test_Case {
	use WC_Stripe_Tracks_Capture_Trait;

	/** @dataProvider provide_initial_pmc_settings */
	public function test_pmc_defaults_only_for_new_settings( $existing, array $saved, $expected, bool $confirmation_flow = true ): void {
		update_option( WC_Stripe_Feature_Flags::PMC_SYNC_CONFIRMATION_FEATURE_FLAG_NAME, $confirmation_flow ? 'yes' : 'no' );
		$stripe = WC_Stripe::get_instance();
		$result = $stripe->gateway_settings_update( $saved, $existing );
		$this->assertSame( $expected, $result['pmc_enabled'] ?? null );
	}

	public function provide_initial_pmc_settings(): array {
		return [
			'fresh'              => [ false, [], 'yes' ],
			'explicitly off'     => [ false, [ 'pmc_enabled' => 'no' ], 'no' ],
			'existing pre-PMC'   => [ [], [], null ],
			'disconnected'       => [ [ 'pmc_enabled' => 'no' ], [ 'pmc_enabled' => 'no' ], 'no' ],
			'fresh, legacy flow' => [ false, [], null, false ],
		];
	}

	/**
	 * get_settings() returns the stored option as an array.
	 *
	 * @return void
	 */
	public function test_get_settings_returns_stored_option(): void {
		update_option( WC_Stripe::SETTINGS_OPTION_NAME, [ 'enabled' => 'yes' ] );

		// Compare against the stored option rather than the literal written
		// above: the pre_update_option filter merges defaults into the write.
		$updated_settings = WC_Stripe::get_instance()->get_settings();
		$this->assertSame(
			get_option( WC_Stripe::SETTINGS_OPTION_NAME ),
			$updated_settings
		);
		$this->assertSame( 'yes', $updated_settings['enabled'] );
	}

	/**
	 * get_settings() always returns an array, even when the option holds a non-array value.
	 *
	 * @return void
	 */
	public function test_get_settings_normalizes_non_array_option(): void {
		$force_scalar = static function () {
			return 'not-an-array';
		};
		add_filter( 'option_' . WC_Stripe::SETTINGS_OPTION_NAME, $force_scalar );

		try {
			$this->assertSame( [], WC_Stripe::get_instance()->get_settings() );
		} finally {
			remove_filter( 'option_' . WC_Stripe::SETTINGS_OPTION_NAME, $force_scalar );
		}
	}

	/**
	 * update_settings() writes through to the underlying option, asserted via
	 * get_option() so the test holds even if get_settings() grows a cache.
	 *
	 * @return void
	 */
	public function test_update_settings_persists_option(): void {
		WC_Stripe::get_instance()->update_settings( [ 'enabled' => 'yes' ] );
		$this->assertSame( 'yes', get_option( WC_Stripe::SETTINGS_OPTION_NAME )['enabled'] );

		WC_Stripe::get_instance()->update_settings( [ 'enabled' => 'no' ] );
		$this->assertSame( 'no', get_option( WC_Stripe::SETTINGS_OPTION_NAME )['enabled'] );
	}

	/**
	 * get_settings() reflects a raw update_option() write that bypasses
	 * update_settings() — the accessor introduces no divergent state.
	 *
	 * @return void
	 */
	public function test_get_settings_reflects_raw_option_write(): void {
		update_option( WC_Stripe::SETTINGS_OPTION_NAME, [ 'enabled' => 'no' ] );

		$this->assertSame( 'no', WC_Stripe::get_instance()->get_settings()['enabled'] );
	}

	/**
	 * Tests that the plugin constants are defined.
	 *
	 * @return void
	 */
	public function test_constants_defined() {
		$this->assertTrue( defined( 'WC_STRIPE_VERSION' ) );
		$this->assertTrue( defined( 'WC_STRIPE_MIN_PHP_VER' ) );
		$this->assertTrue( defined( 'WC_STRIPE_MIN_WC_VER' ) );
		$this->assertTrue( defined( 'WC_STRIPE_MAIN_FILE' ) );
		$this->assertTrue( defined( 'WC_STRIPE_PLUGIN_URL' ) );
		$this->assertTrue( defined( 'WC_STRIPE_PLUGIN_PATH' ) );
	}

	/**
	 * Legacy callbacks registered against the removed WC_Stripe_Payment_Request class via the
	 * `payment_request_configuration` property must resolve to a valid object, not fatal,
	 * and each call must log a deprecation so remaining third-party usage stays visible.
	 *
	 * @return void
	 */
	public function test_payment_request_configuration_legacy_callbacks_do_not_fatal() {
		$config = WC_Stripe::get_instance()->payment_request_configuration;

		$this->assertIsObject( $config, 'payment_request_configuration should be an object, not null.' );

		$legacy_methods = [
			'display_payment_request_button_html',
			'display_payment_request_button_separator_html',
		];

		foreach ( $legacy_methods as $method ) {
			$this->setExpectedDeprecated( "WC_Stripe_Payment_Request::{$method}" );
		}

		// Register the removed class's methods as hook callbacks the way a third party would.
		foreach ( $legacy_methods as $method ) {
			$this->assertTrue(
				is_callable( [ $config, $method ] ),
				"[ \$payment_request_configuration, '{$method}' ] should be a valid callback."
			);
			add_action( 'woocommerce_review_order_before_submit', [ $config, $method ] );
		}

		// No TypeError when the hook fires means the shim held.
		do_action( 'woocommerce_review_order_before_submit' );
		$this->assertTrue( true );

		// Any other removed method falls through to __call: no fatal, and still logged.
		$this->setExpectedDeprecated( 'WC_Stripe_Payment_Request::some_removed_method' );
		$this->assertNull( $config->some_removed_method() );

		foreach ( $legacy_methods as $method ) {
			remove_action( 'woocommerce_review_order_before_submit', [ $config, $method ] );
		}
	}

	/**
	 * Tests for `maybe_toggle_payment_methods`.
	 *
	 * @param array $active_gateways The active payment gateways.
	 * @param array $enabled_payment_method_ids The enabled payment method IDs.
	 * @param int $update_enable_payment_methods_calls The number of times `update_enabled_payment_methods` should be called.
	 * @return void
	 *
	 * @dataProvider provide_test_maybe_toggle_payment_methods
	 */
	public function test_maybe_toggle_payment_methods(
		$active_gateways,
		$enabled_payment_method_ids,
		$update_enable_payment_methods_calls
	) {
		$original_payment_gateways = WC()->payment_gateways->payment_gateways;

		// Mock the available payment gateways.
		WC()->payment_gateways->payment_gateways = $active_gateways;

		$upe_payment_gateway = $this->getMockBuilder( WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->getMock();

		$upe_payment_gateway->expects( $this->once() )
			->method( 'get_upe_enabled_payment_method_ids' )
			->willReturn( $enabled_payment_method_ids );

		$upe_payment_gateway->expects( $this->exactly( $update_enable_payment_methods_calls ) )
			->method( 'update_enabled_payment_methods' )
			->with( [ WC_Stripe_Payment_Methods::CARD ] );

		$wc_stripe = $this->getMockBuilder( WC_Stripe::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_main_stripe_gateway' ] )
			->getMock();

		$wc_stripe->method( 'get_main_stripe_gateway' )
			->willReturn( $upe_payment_gateway );

		$wc_stripe->maybe_toggle_payment_methods( WC()->payment_gateways );

		// Clean up.
		WC()->payment_gateways->payment_gateways = $original_payment_gateways;
	}

	/**
	 * Provider for `test_maybe_deactivate_payment_methods`.
	 *
	 * @return array
	 */
	public function provide_test_maybe_toggle_payment_methods() {
		return [
			'none active'                                 => [
				'active gateways'                     => [],
				'enabled payment method IDs'          => [
					WC_Stripe_Payment_Methods::CARD,
				],
				'update enable payment methods calls' => 0,
			],
			'affirm'                                      => [
				'active gateways'                     => [
					WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_AFFIRM => (object) [
						'id'      => WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_AFFIRM,
						'enabled' => 'yes',
					],
				],
				'enabled payment method IDs'          => [
					WC_Stripe_Payment_Methods::CARD,
					WC_Stripe_Payment_Methods::AFFIRM,
				],
				'update enable payment methods calls' => 1,
			],
			'klarna'                                      => [
				'active gateways'                     => [
					WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_KLARNA => (object) [
						'id'      => WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_KLARNA,
						'enabled' => 'yes',
					],
				],
				'enabled payment method IDs'          => [
					WC_Stripe_Payment_Methods::CARD,
					WC_Stripe_Payment_Methods::KLARNA,
				],
				'update enable payment methods calls' => 1,
			],
			'klarna and affirm active, but not on Stripe' => [
				'active gateways'                     => [
					WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_AFFIRM => (object) [
						'id'      => WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_AFFIRM,
						'enabled' => 'yes',
					],
					WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_KLARNA => (object) [
						'id'      => WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_KLARNA,
						'enabled' => 'yes',
					],
				],
				'enabled payment method IDs'          => [
					WC_Stripe_Payment_Methods::CARD,
				],
				'update enable payment methods calls' => 0,
			],
			'klarna and affirm active in both'            => [
				'active gateways'                     => [
					WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_AFFIRM => (object) [
						'id'      => WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_AFFIRM,
						'enabled' => 'yes',
					],
					WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_KLARNA => (object) [
						'id'      => WC_Stripe_Helper::OFFICIAL_PLUGIN_ID_KLARNA,
						'enabled' => 'yes',
					],
				],
				'enabled payment method IDs'          => [
					WC_Stripe_Payment_Methods::CARD,
					WC_Stripe_Payment_Methods::AFFIRM,
					WC_Stripe_Payment_Methods::KLARNA,
				],
				'update enable payment methods calls' => 1,
			],
			'amazon pay'                                  => [
				'active gateways'                     => [],
				'enabled payment method IDs'          => [
					WC_Stripe_Payment_Methods::CARD,
					WC_Stripe_Payment_Methods::AMAZON_PAY,
				],
				'update enable payment methods calls' => 0,
			],
		];
	}

	/**
	 * Tests for the 'install' method when it updates the main Stripe settings.
	 *
	 * @param array $stripe_settings    The initial Stripe settings.
	 * @param array $expected_settings  The expected Stripe settings after installation.
	 * @param bool  $live_webhook_fails Whether live-mode webhook configuration throws.
	 * @return void
	 *
	 * @dataProvider provide_test_install_settings
	 */
	public function test_install_settings_update( array $stripe_settings = [], array $expected_settings = [], bool $live_webhook_fails = false ): void {
		// This test asserts confirmation-flow behavior: install() leaves pmc_enabled untouched.
		PMC_Test_Helper::enable_confirmation_flow();

		// Activate the Stripe plugin.
		update_option( 'active_plugins', [ plugin_basename( WC_STRIPE_MAIN_FILE ) ] );

		// Set initial settings.
		WC_Stripe::get_instance()->update_settings( $stripe_settings );

		$wc_stripe = $this->getMockBuilder( WC_Stripe::class )
			->disableOriginalConstructor()
			->onlyMethods(
				[
					'update_plugin_version',
					'update_prb_location_settings',
					'migrate_to_new_checkout_experience',
				]
			)
			->getMock();

		$wc_stripe->webhook_settings = $this->createMock( WC_Stripe_Webhook_Settings::class );
		$wc_stripe->webhook_settings->expects( $this->exactly( 2 ) )
			->method( 'maybe_autoconfigure_webhooks' )->withConsecutive( [ 'live' ], [ 'test' ] )
			->willReturnCallback(
				static function ( $mode ) use ( $live_webhook_fails ) {
					if ( $live_webhook_fails && 'live' === $mode ) {
						throw new Exception( 'Live webhook configuration failed.' );
					}
					return null;
				}
			);
		$wc_stripe->install();

		$actual_settings = WC_Stripe::get_instance()->get_settings();
		foreach ( $expected_settings as $key => $value ) {
			if ( null == $value ) {
				$this->assertArrayNotHasKey( $key, $actual_settings );
			} else {
				$this->assertArrayHasKey( $key, $actual_settings );
				$this->assertSame( $value, $actual_settings[ $key ] );
			}
		}
	}

	/**
	 * Without the confirmation feature flag, the upgrade clears an explicit 'no' so sync
	 * eligibility is re-checked, and withholds the express checkout defaults from the next
	 * migration run.
	 */
	public function test_install_rechecks_pmc_eligibility_when_flag_off(): void {
		update_option( 'active_plugins', [ plugin_basename( WC_STRIPE_MAIN_FILE ) ] );
		WC_Stripe::get_instance()->update_settings( [ 'pmc_enabled' => 'no' ] );

		$wc_stripe                   = $this->getMockBuilder( WC_Stripe::class )
			->disableOriginalConstructor()
			->onlyMethods(
				[
					'update_plugin_version',
					'update_prb_location_settings',
					'migrate_to_new_checkout_experience',
				]
			)
			->getMock();
		$wc_stripe->webhook_settings = $this->createMock( WC_Stripe_Webhook_Settings::class );
		$wc_stripe->install();

		$settings = WC_Stripe::get_instance()->get_settings();
		$this->assertArrayNotHasKey( 'pmc_enabled', $settings );
		$this->assertSame( 'yes', $settings['skip_pmc_express_checkout_defaults'] );
	}

	/**
	 * Data provider for {@see test_install_settings_update()}.
	 *
	 * @return array
	 */
	public function provide_test_install_settings(): array {
		return [
			'live webhook failure does not skip test mode'             => [
				'stripe settings'    => [],
				'expected settings'  => [],
				'live webhook fails' => true,
			],
			'will not enable OCS by default due to PMC being disabled' => [
				'stripe settings'   => [
					'pmc_enabled' => 'no',
				],
				'expected settings' => [
					'pmc_enabled'                        => 'no',
					'optimized_checkout_element'         => null,
					'skip_pmc_express_checkout_defaults' => null,
				],
			],
			'will not enable OCS by default due to OCS being set'      => [
				'stripe settings'   => [
					'pmc_enabled'                => 'yes',
					'optimized_checkout_element' => 'no',
				],
				'expected settings' => [
					'pmc_enabled'                        => 'yes',
					'optimized_checkout_element'         => 'no',
					'skip_pmc_express_checkout_defaults' => null,
				],
			],
		];
	}

	/**
	 * Tests that the 'install' method sets the fresh install flag.
	 *
	 * @return void
	 */
	public function test_fresh_install_sets_correct_options(): void {
		update_option( 'active_plugins', [ plugin_basename( WC_STRIPE_MAIN_FILE ) ] );

		// Ensure the flags are not set.
		delete_option( 'wc_stripe_optimized_checkout_default_on' );
		delete_option( 'wc_stripe_amazon_pay_default_on' );

		$wc_stripe = $this->getMockBuilder( WC_Stripe::class )
			->disableOriginalConstructor()
			->onlyMethods(
				[
					'update_plugin_version',
					'update_prb_location_settings',
					'migrate_to_new_checkout_experience',
				]
			)
			->getMock();

		$wc_stripe->webhook_settings = $this->createMock( WC_Stripe_Webhook_Settings::class );
		$wc_stripe->webhook_settings->expects( $this->exactly( 2 ) )
			->method( 'maybe_autoconfigure_webhooks' )->withConsecutive( [ 'live' ], [ 'test' ] );
		$wc_stripe->install();

		$this->assertEquals( 'yes', get_option( 'wc_stripe_optimized_checkout_default_on' ) );
		$this->assertEquals( 'yes', get_option( 'wc_stripe_amazon_pay_default_on' ) );
	}

	/**
	 * A version change must record one plugin update event carrying the previous version and,
	 * when the store is connected, the account ID. A fresh install must record none.
	 *
	 * @param string|false $previous_version    The stored version before install() runs; false for a fresh install.
	 * @param array        $account_data        What the account service returns.
	 * @param bool         $expect_event        Whether the event must be recorded.
	 * @param string|null  $expected_account_id Expected account_id property, or null when it must be absent.
	 *
	 * @dataProvider provide_plugin_updated_tracks_event_scenarios
	 */
	public function test_install_records_plugin_updated_tracks_event( $previous_version, array $account_data, bool $expect_event, ?string $expected_account_id ): void {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		if ( false === $previous_version ) {
			delete_option( 'wc_stripe_version' );
		} else {
			update_option( 'wc_stripe_version', $previous_version );
		}

		$wc_stripe = $this->get_install_test_instance();
		$wc_stripe->account->method( 'get_cached_account_data' )->willReturn( $account_data );

		$this->start_capturing_tracks_events();
		$wc_stripe->install();
		$this->stop_capturing_tracks_events();

		$events = $this->get_captured_tracks_event_properties( 'wcadmin_wcstripe_plugin_updated' );

		if ( ! $expect_event ) {
			$this->assertSame( [], $events );
			return;
		}

		$this->assertCount( 1, $events );
		$this->assertSame( $previous_version, $events[0]['previous_version'] );
		$this->assertSame( WC_STRIPE_VERSION, $events[0]['stripe_version'] );
		$this->assertSame( $expected_account_id, $events[0]['account_id'] ?? null );
	}

	/**
	 * Data provider for {@see test_install_records_plugin_updated_tracks_event()}.
	 *
	 * @return array
	 */
	public function provide_plugin_updated_tracks_event_scenarios(): array {
		return [
			'update with a connected account'    => [
				'previous version'    => '10.0.0',
				'account data'        => [ 'id' => 'acct_123' ],
				'expect event'        => true,
				'expected account id' => 'acct_123',
			],
			'update without a connected account' => [
				'previous version'    => '10.0.0',
				'account data'        => [],
				'expect event'        => true,
				'expected account id' => null,
			],
			'downgrade'                          => [
				'previous version'    => '999.0.0',
				'account data'        => [ 'id' => 'acct_123' ],
				'expect event'        => true,
				'expected account id' => 'acct_123',
			],
			'fresh install'                      => [
				'previous version'    => false,
				'account data'        => [ 'id' => 'acct_123' ],
				'expect event'        => false,
				'expected account id' => null,
			],
		];
	}

	/**
	 * With tracking off, an update must neither record the event nor look the account up,
	 * since the lookup can call the Stripe API.
	 */
	public function test_install_skips_plugin_updated_tracks_event_when_tracking_is_disabled(): void {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		update_option( 'wc_stripe_version', '10.0.0' );
		delete_option( 'woocommerce_allow_tracking' );

		$wc_stripe = $this->get_install_test_instance();
		$wc_stripe->account->expects( $this->never() )->method( 'get_cached_account_data' );

		$wc_stripe->install();
	}

	/**
	 * Builds a WC_Stripe whose install() runs for real, with the side effects that need
	 * Stripe or unrelated settings stubbed out and a mocked account service.
	 *
	 * @return WC_Stripe&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function get_install_test_instance() {
		update_option( 'active_plugins', [ plugin_basename( WC_STRIPE_MAIN_FILE ) ] );

		$wc_stripe = $this->getMockBuilder( WC_Stripe::class )
			->disableOriginalConstructor()
			->onlyMethods(
				[
					'update_plugin_version',
					'update_prb_location_settings',
					'migrate_to_new_checkout_experience',
				]
			)
			->getMock();

		$wc_stripe->webhook_settings = $this->createMock( WC_Stripe_Webhook_Settings::class );
		$wc_stripe->account          = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_cached_account_data' ] )
			->getMock();

		return $wc_stripe;
	}

	/**
	 * Tests that update_prb_location_settings copies payment_request_button_locations to express_checkout_button_locations.
	 *
	 * @return void
	 */
	public function test_update_prb_location_settings_copies_existing_payment_request_locations(): void {
		$this->remove_gateway_settings_update_filter();

		// Set up settings with payment_request_button_locations but no express_checkout_button_locations.
		$stripe_settings = [
			'enabled'                          => 'yes',
			'payment_request_button_locations' => [ 'checkout' ],
		];
		update_option( 'woocommerce_stripe_settings', $stripe_settings );

		WC_Stripe::get_instance()->update_prb_location_settings();

		$updated_settings = get_option( 'woocommerce_stripe_settings' );
		$this->assertSame( [ 'checkout' ], $updated_settings['express_checkout_button_locations'] );
	}

	/**
	 * Tests that update_prb_location_settings falls back to filter defaults when no existing locations are set.
	 *
	 * @return void
	 */
	public function test_update_prb_location_settings_uses_filter_defaults_when_no_existing_locations(): void {
		$this->remove_gateway_settings_update_filter();

		// Set up settings with no location settings.
		$stripe_settings = [
			'enabled' => 'yes',
		];
		update_option( 'woocommerce_stripe_settings', $stripe_settings );

		WC_Stripe::get_instance()->update_prb_location_settings();

		$updated_settings = get_option( 'woocommerce_stripe_settings' );
		$this->assertContains( 'product', $updated_settings['express_checkout_button_locations'] );
		$this->assertContains( 'cart', $updated_settings['express_checkout_button_locations'] );
	}

	/**
	 * @dataProvider provide_saved_button_locations
	 * @param array|string $locations Saved button placements.
	 * @since x.x.x
	 */
	public function test_update_prb_location_settings_preserves_saved_selection( $locations ): void {
		$this->remove_gateway_settings_update_filter();
		$settings = [
			'express_checkout_button_locations' => $locations,
			'payment_request_button_locations'  => [ 'product', 'cart', 'checkout' ],
		];
		update_option( WC_Stripe::SETTINGS_OPTION_NAME, $settings );

		WC_Stripe::get_instance()->update_prb_location_settings();
		WC_Stripe::get_instance()->update_prb_location_settings();

		$this->assertSame( $settings, get_option( WC_Stripe::SETTINGS_OPTION_NAME ) );
	}

	public function provide_saved_button_locations(): array {
		return [
			'empty REST selection' => [ [] ],
			'empty form selection' => [ '' ],
			'custom selection'     => [ [ 'checkout' ] ],
		];
	}

	/**
	 * @dataProvider provide_upe_payment_selections
	 * @param array      $settings Existing payment-method settings.
	 * @param string[]   $expected Expected enabled methods.
	 * @since x.x.x
	 */
	public function test_enabling_upe_preserves_saved_payment_selection( array $settings, array $expected ): void {
		$previous                                    = array_merge( $settings, [ 'upe_checkout_experience_enabled' => 'no' ] );
		$settings['upe_checkout_experience_enabled'] = 'yes';

		$updated = WC_Stripe::get_instance()->gateway_settings_update( $settings, $previous );

		$this->assertSame( $expected, $updated['upe_checkout_experience_accepted_payments'] );
	}

	public function provide_upe_payment_selections(): array {
		return [
			'explicit empty selection' => [ [ 'upe_checkout_experience_accepted_payments' => [] ], [] ],
			'Link disabled'            => [ [ 'upe_checkout_experience_accepted_payments' => [ 'card', 'klarna' ] ], [ 'card', 'klarna' ] ],
			'no saved selection'       => [ [], [ 'card', 'link' ] ],
		];
	}

	/**
	 * Tests for `maybe_redirect_to_stripe_settings`.
	 *
	 * @return void
	 */
	public function test_maybe_redirect_to_stripe_settings(): void {
		$redirected_to      = '';
		$wp_redirect_filter = function ( string $url ) use ( &$redirected_to ) {
			$redirected_to = $url;

			// Throw exception to prevent exit() from being called after wp_safe_redirect().
			throw new \Exception();
		};

		// Add filter to catch redirects.
		add_filter( 'wp_redirect', $wp_redirect_filter );

		// Set the transient to trigger redirection.
		set_transient( 'wc_stripe_redirect_to_settings', true, 30 );

		// Simulate activation by setting the 'activate' GET parameter.
		$_GET['activate'] = 'true';

		try {
			WC_Stripe::get_instance()->maybe_redirect_to_stripe_settings();
		} catch ( \Exception $e ) {
			// Expected - this prevents exit() from killing the test.
			unset( $e );
		}

		$redirect_to_settings_transient = get_transient( 'wc_stripe_redirect_to_settings' );

		// Clean up.
		remove_filter( 'wp_redirect', $wp_redirect_filter );

		// Check that the transient has been deleted after redirection.
		$this->assertFalse( $redirect_to_settings_transient );

		// Check that the redirect location is the Stripe settings page.
		$this->assertStringContainsString( 'admin.php?page=wc-settings&tab=checkout&section=stripe', $redirected_to );
	}

	/**
	 * Removes the gateway_settings_update filter that merges defaults when saving settings.
	 *
	 * This filter adds default field values when saving settings for the first time,
	 * which interferes with tests that need to set specific settings without defaults.
	 *
	 * @return void
	 */
	private function remove_gateway_settings_update_filter(): void {
		remove_filter( 'pre_update_option_woocommerce_stripe_settings', [ WC_Stripe::get_instance(), 'gateway_settings_update' ] );
	}

	/**
	 * Tests the {@see WC_Stripe::add_gateways()} method.
	 *
	 * @param array  $payment_methods    The payment methods to add.
	 * @param array  $expected_gateways  The expected gateways.
	 * @param bool   $is_admin           Whether the test is running in the admin.
	 * @param bool   $oc_enabled         Whether the optimized checkout is enabled.
	 * @param string $edited_post_block  Block the edited post hosts: 'checkout', 'cart', 'none' (a non-Stripe post),
	 *                                   or '' for no edited post at all (e.g. the refund AJAX action).
	 * @return void
	 * @dataProvider provide_test_add_gateways
	 */
	public function test_add_gateways( array $payment_methods, array $expected_gateways, bool $is_admin = false, bool $oc_enabled = false, string $edited_post_block = '' ): void {
		$wc_stripe = $this->getMockBuilder( WC_Stripe::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_main_stripe_gateway' ] )
			->getMock();

		// add_gateways() keys OCS filtering off the instantiated gateway class, mirroring the
		// selection done in get_main_stripe_gateway(): the OCS gateway when OC is enabled.
		$main_gateway_class = $oc_enabled ? WC_Stripe_OCS_Payment_Gateway::class : WC_Stripe_UPE_Payment_Gateway::class;
		$mock_main_gateway  = $this->getMockBuilder( $main_gateway_class )
			->disableOriginalConstructor()
			->getMock();

		$mock_main_gateway->payment_methods = $payment_methods;

		$wc_stripe->method( 'get_main_stripe_gateway' )
			->willReturn( $mock_main_gateway );

		// The filter keys on the edited post ID in $_GET['post']. '' means no post is being edited.
		$post_content = [
			'checkout' => '<!-- wp:woocommerce/checkout /-->',
			'cart'     => '<!-- wp:woocommerce/cart /-->',
			'none'     => '<!-- wp:paragraph --><p>No Stripe blocks here.</p><!-- /wp:paragraph -->',
		];
		$initial_get  = $_GET;
		if ( '' !== $edited_post_block ) {
			$_GET['post'] = (string) self::factory()->post->create( [ 'post_content' => $post_content[ $edited_post_block ] ] );
		}

		// is_admin() reads the current screen; set an admin screen so the admin branch is exercised.
		$initial_current_screen = $GLOBALS['current_screen'] ?? null;
		if ( $is_admin ) {
			// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
			$GLOBALS['current_screen'] = \WP_Screen::get( 'post.php' );
		}

		try {
			$gateways = $wc_stripe->add_gateways( [] );
		} finally {
			$_GET = $initial_get;
			if ( $is_admin ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$GLOBALS['current_screen'] = $initial_current_screen;
			}
		}

		// First gateway should always be the main stripe gateway.
		$main_stripe_gateway = array_shift( $gateways );
		$this->assertEquals( $mock_main_gateway, $main_stripe_gateway );

		// Remaining gateways should be the expected "other" gateways.
		$this->assertEquals( count( $expected_gateways ), count( $gateways ) );
		foreach ( $expected_gateways as $expected_gateway ) {
			$this->assertContains( $expected_gateway, $gateways );
		}
	}

	/**
	 * Data provider for {@see test_add_gateways()}.
	 */
	public function provide_test_add_gateways(): array {
		$card_gateway = $this->getMockBuilder( \WC_Stripe_UPE_Payment_Gateway::class )
			->disableOriginalConstructor()
			->getMock();

		// Use real classes as the code tests for the specific class names.
		$link_gateway = new \WC_Stripe_UPE_Payment_Method_Link();

		$amazon_pay_gateway = new \WC_Stripe_UPE_Payment_Method_Amazon_Pay();

		$klarna_gateway = $this->getMockBuilder( \WC_Stripe_UPE_Payment_Method_Klarna::class )
			->disableOriginalConstructor()
			->getMock();
		$klarna_gateway->method( 'is_enabled_at_checkout' )->willReturn( true );

		$afterpay_clearpay_gateway = $this->getMockBuilder( \WC_Stripe_UPE_Payment_Method_Afterpay_Clearpay::class )
			->disableOriginalConstructor()
			->getMock();
		$afterpay_clearpay_gateway->method( 'is_enabled_at_checkout' )->willReturn( true );

		$sepa_gateway = $this->getMockBuilder( \WC_Stripe_UPE_Payment_Method_Sepa::class )
			->disableOriginalConstructor()
			->getMock();
		$sepa_gateway->method( 'is_enabled_at_checkout' )->willReturn( false );

		// All non-card methods, used by the regression guards that assert nothing is filtered.
		$all_methods  = [
			'card'              => $card_gateway,
			'afterpay_clearpay' => $afterpay_clearpay_gateway,
			'klarna'            => $klarna_gateway,
			'amazon_pay'        => $amazon_pay_gateway,
			'link'              => $link_gateway,
			'sepa_debit'        => $sepa_gateway,
		];
		$all_non_card = [ $afterpay_clearpay_gateway, $klarna_gateway, $amazon_pay_gateway, $link_gateway, $sepa_gateway ];

		return [
			'none active'                                                              => [
				'payment_methods'   => [],
				'expected_gateways' => [],
			],
			'none active admin'                                                        => [
				'payment_methods'   => [],
				'expected_gateways' => [],
				'is_admin'          => true,
			],
			'card only non-admin is filtered out'                                      => [
				'payment_methods'   => [
					'card' => $card_gateway,
				],
				'expected_gateways' => [],
			],
			'card only admin is filtered out'                                          => [
				'payment_methods'   => [
					'card' => $card_gateway,
				],
				'expected_gateways' => [],
				'is_admin'          => true,
			],
			'link correctly included non-admin'                                        => [
				'payment_methods'   => [
					'klarna' => $klarna_gateway,
					'link'   => $link_gateway,
				],
				'expected_gateways' => [ $klarna_gateway, $link_gateway ],
			],
			'link filtered out when editing the checkout page'                         => [
				'payment_methods'   => [
					'klarna' => $klarna_gateway,
					'link'   => $link_gateway,
				],
				'expected_gateways' => [ $klarna_gateway ],
				'is_admin'          => true,
				'oc_enabled'        => false,
				'edited_post_block' => 'checkout',
			],
			'amazon pay correctly included non-admin'                                  => [
				'payment_methods'   => [
					'afterpay_clearpay' => $afterpay_clearpay_gateway,
					'klarna'            => $klarna_gateway,
					'amazon_pay'        => $amazon_pay_gateway,
				],
				'expected_gateways' => [ $afterpay_clearpay_gateway, $klarna_gateway, $amazon_pay_gateway ],
			],
			'amazon pay filtered out when editing the cart page'                       => [
				'payment_methods'   => [
					'afterpay_clearpay' => $afterpay_clearpay_gateway,
					'klarna'            => $klarna_gateway,
					'amazon_pay'        => $amazon_pay_gateway,
				],
				'expected_gateways' => [ $afterpay_clearpay_gateway, $klarna_gateway ],
				'is_admin'          => true,
				'oc_enabled'        => false,
				'edited_post_block' => 'cart',
			],
			'card filtered out; amazon pay and link correctly included non-admin'      => [
				'payment_methods'   => [
					'card'              => $card_gateway,
					'afterpay_clearpay' => $afterpay_clearpay_gateway,
					'klarna'            => $klarna_gateway,
					'amazon_pay'        => $amazon_pay_gateway,
					'link'              => $link_gateway,
				],
				'expected_gateways' => [ $afterpay_clearpay_gateway, $klarna_gateway, $amazon_pay_gateway, $link_gateway ],
			],
			'card, amazon pay, and link filtered out when editing the checkout page'   => [
				'payment_methods'   => [
					'card'              => $card_gateway,
					'afterpay_clearpay' => $afterpay_clearpay_gateway,
					'klarna'            => $klarna_gateway,
					'amazon_pay'        => $amazon_pay_gateway,
					'link'              => $link_gateway,
				],
				'expected_gateways' => [ $afterpay_clearpay_gateway, $klarna_gateway ],
				'is_admin'          => true,
				'oc_enabled'        => false,
				'edited_post_block' => 'checkout',
			],
			'disabled-at-checkout methods filtered out when editing the checkout page' => [
				'payment_methods'   => [
					'card'              => $card_gateway,
					'afterpay_clearpay' => $afterpay_clearpay_gateway,
					'klarna'            => $klarna_gateway,
					'amazon_pay'        => $amazon_pay_gateway,
					'link'              => $link_gateway,
					'sepa_debit'        => $sepa_gateway,
				],
				// sepa is disabled at checkout, so it should be filtered out.
				'expected_gateways' => [ $afterpay_clearpay_gateway, $klarna_gateway ],
				'is_admin'          => true,
				'oc_enabled'        => false,
				'edited_post_block' => 'checkout',
			],
			'optimized checkout enabled when editing the checkout page'                => [
				'payment_methods'   => [
					'card'              => $card_gateway,
					'afterpay_clearpay' => $afterpay_clearpay_gateway,
					'klarna'            => $klarna_gateway,
					'amazon_pay'        => $amazon_pay_gateway,
					'link'              => $link_gateway,
				],
				'expected_gateways' => [],
				'is_admin'          => true,
				'oc_enabled'        => true,
				'edited_post_block' => 'checkout',
			],
			// Editing a non-Stripe post must not filter the gateway list; extensions reading it need every method.
			'link and amazon pay kept when editing a non-Stripe post'                  => [
				'payment_methods'   => [
					'afterpay_clearpay' => $afterpay_clearpay_gateway,
					'klarna'            => $klarna_gateway,
					'amazon_pay'        => $amazon_pay_gateway,
					'link'              => $link_gateway,
				],
				'expected_gateways' => [ $afterpay_clearpay_gateway, $klarna_gateway, $amazon_pay_gateway, $link_gateway ],
				'is_admin'          => true,
				'oc_enabled'        => false,
				'edited_post_block' => 'none',
			],
			// With OCS on, editing a non-Stripe post must still expose every non-card method to extensions.
			'optimized checkout keeps UPE methods when editing a non-Stripe post'      => [
				'payment_methods'   => $all_methods,
				'expected_gateways' => $all_non_card,
				'is_admin'          => true,
				'oc_enabled'        => true,
				'edited_post_block' => 'none',
			],
			// Regression guard: order-edit screens must never drop a gateway, or WooCommerce can't find the
			// gateway for refund processing. An order is a post without the Cart/Checkout block.
			'order edit screen keeps all gateways'                                     => [
				'payment_methods'   => $all_methods,
				'expected_gateways' => $all_non_card,
				'is_admin'          => true,
				'oc_enabled'        => true,
				'edited_post_block' => 'none',
			],
			// Regression guard: the refund AJAX action runs without an edited post; the full gateway list
			// must survive there too.
			'refund AJAX without an edited post keeps all gateways'                    => [
				'payment_methods'   => $all_methods,
				'expected_gateways' => $all_non_card,
				'is_admin'          => true,
				'oc_enabled'        => true,
				'edited_post_block' => '',
			],
		];
	}

	/**
	 * Test that the update_option_woocommerce_stripe_settings action triggers webhook reconfiguration when AP/OC is enabled.
	 *
	 * @param array|false $old_value   Previous option value.
	 * @param array       $new_value   New option value.
	 * @param bool        $expect_call Whether both webhook modes should be checked.
	 * @dataProvider provide_test_maybe_reconfigure_webhooks_after_adaptive_pricing_enabled
	 */
	public function test_maybe_reconfigure_webhooks_after_adaptive_pricing_enabled( $old_value, $new_value, $expect_call ) {
		$stripe                    = WC_Stripe::get_instance();
		$original_webhook_settings = $stripe->webhook_settings;

		$mock_webhook_settings = $this->getMockBuilder( \WC_Stripe_Webhook_Settings::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'maybe_autoconfigure_webhooks' ] )
			->getMock();
		$mock_webhook_settings->expects( $this->exactly( $expect_call ? 2 : 0 ) )
			->method( 'maybe_autoconfigure_webhooks' )
			->withConsecutive( [ 'live' ], [ 'test' ] );

		$stripe->webhook_settings = $mock_webhook_settings;

		try {
			do_action( 'update_option_woocommerce_stripe_settings', $old_value, $new_value, 'woocommerce_stripe_settings' );
		} finally {
			$stripe->webhook_settings = $original_webhook_settings;
		}
	}

	/**
	 * Tests that get_main_stripe_gateway() returns the OCS gateway when OCS is enabled
	 * and the base UPE gateway otherwise.
	 *
	 * @dataProvider provide_test_get_main_stripe_gateway
	 */
	public function test_get_main_stripe_gateway_returns_expected_class( array $settings, string $expected_class ): void {
		$original_settings = WC_Stripe_Helper::get_stripe_settings();
		$stripe            = WC_Stripe::get_instance();

		$reflection = new ReflectionClass( WC_Stripe::class );
		$property   = $reflection->getProperty( 'stripe_gateway' );
		$property->setAccessible( true );
		$previous_gateway = $property->getValue( $stripe );

		try {
			WC_Stripe_Helper::update_main_stripe_settings( $settings );
			$property->setValue( $stripe, null );

			$gateway = $stripe->get_main_stripe_gateway();

			$this->assertInstanceOf( $expected_class, $gateway );
		} finally {
			$property->setValue( $stripe, $previous_gateway );
			WC_Stripe_Helper::update_main_stripe_settings( $original_settings );
		}
	}

	/**
	 * Data provider for {@see self::test_get_main_stripe_gateway_returns_expected_class()}.
	 */
	public function provide_test_get_main_stripe_gateway(): array {
		return [
			'OCS disabled by setting' => [
				'settings'       => [
					'pmc_enabled'                => 'yes',
					'optimized_checkout_element' => 'no',
				],
				'expected_class' => WC_Stripe_UPE_Payment_Gateway::class,
			],
			'OCS setting missing'     => [
				'settings'       => [ 'pmc_enabled' => 'yes' ],
				'expected_class' => WC_Stripe_UPE_Payment_Gateway::class,
			],
			'OCS gated by pmc flag'   => [
				'settings'       => [
					'pmc_enabled'                => 'no',
					'optimized_checkout_element' => 'yes',
				],
				'expected_class' => WC_Stripe_UPE_Payment_Gateway::class,
			],
			'OCS enabled'             => [
				'settings'       => [
					'pmc_enabled'                => 'yes',
					'optimized_checkout_element' => 'yes',
				],
				'expected_class' => WC_Stripe_OCS_Payment_Gateway::class,
			],
		];
	}

	/**
	 * Data provider for maybe_reconfigure_webhooks_after_adaptive_pricing_enabled tests.
	 * Covers the update_option_woocommerce_stripe_settings hook behavior: reconfigure only when
	 * both AP and OC are enabled in the new value and at least one of them changed from the old value.
	 *
	 * @return array[] Old value, new value, whether reconfigure is expected, and scenario name.
	 */
	public function provide_test_maybe_reconfigure_webhooks_after_adaptive_pricing_enabled() {
		return [
			'AP and OC newly enabled'                            => [
				'old_value'   => [
					'adaptive_pricing'           => 'no',
					'optimized_checkout_element' => 'no',
				],
				'new_value'   => [
					'adaptive_pricing'           => 'yes',
					'optimized_checkout_element' => 'yes',
				],
				'expect_call' => true,
			],
			'AP newly enabled, OC already enabled'               => [
				'old_value'   => [
					'adaptive_pricing'           => 'no',
					'optimized_checkout_element' => 'yes',
				],
				'new_value'   => [
					'adaptive_pricing'           => 'yes',
					'optimized_checkout_element' => 'yes',
				],
				'expect_call' => true,
			],
			'OC newly enabled, AP already enabled'               => [
				'old_value'   => [
					'adaptive_pricing'           => 'yes',
					'optimized_checkout_element' => 'no',
				],
				'new_value'   => [
					'adaptive_pricing'           => 'yes',
					'optimized_checkout_element' => 'yes',
				],
				'expect_call' => true,
			],
			'AP and OC unchanged and both enabled'               => [
				'old_value'   => [
					'adaptive_pricing'           => 'yes',
					'optimized_checkout_element' => 'yes',
				],
				'new_value'   => [
					'adaptive_pricing'           => 'yes',
					'optimized_checkout_element' => 'yes',
				],
				'expect_call' => false,
			],
			'AP disabled in new value'                           => [
				'old_value'   => [
					'adaptive_pricing'           => 'yes',
					'optimized_checkout_element' => 'yes',
				],
				'new_value'   => [
					'adaptive_pricing'           => 'no',
					'optimized_checkout_element' => 'yes',
				],
				'expect_call' => false,
			],
			'OC disabled in new value'                           => [
				'old_value'   => [
					'adaptive_pricing'           => 'yes',
					'optimized_checkout_element' => 'yes',
				],
				'new_value'   => [
					'adaptive_pricing'           => 'yes',
					'optimized_checkout_element' => 'no',
				],
				'expect_call' => false,
			],
			'both disabled in new value'                         => [
				'old_value'   => [
					'adaptive_pricing'           => 'yes',
					'optimized_checkout_element' => 'yes',
				],
				'new_value'   => [
					'adaptive_pricing'           => 'no',
					'optimized_checkout_element' => 'no',
				],
				'expect_call' => false,
			],
			'old value not array, AP enabled in new value'       => [
				'old_value'   => false,
				'new_value'   => [
					'adaptive_pricing'           => 'yes',
					'optimized_checkout_element' => 'yes',
				],
				'expect_call' => true,
			],
			'old value not array, AP disabled in new value'      => [
				'old_value'   => false,
				'new_value'   => [
					'adaptive_pricing'           => 'no',
					'optimized_checkout_element' => 'yes',
				],
				'expect_call' => false,
			],
			'old value missing AP key, AP enabled in new value'  => [
				'old_value'   => [
					'optimized_checkout_element' => 'yes',
				],
				'new_value'   => [
					'adaptive_pricing'           => 'yes',
					'optimized_checkout_element' => 'yes',
				],
				'expect_call' => true,
			],
			'old value missing AP key, AP disabled in new value' => [
				'old_value'   => [
					'optimized_checkout_element' => 'yes',
				],
				'new_value'   => [
					'adaptive_pricing'           => 'no',
					'optimized_checkout_element' => 'yes',
				],
				'expect_call' => false,
			],
		];
	}

	/**
	 * Toggling the Adaptive Pricing setting marks the amount mismatch migration as
	 * complete, so a later plugin update cannot override the merchant's explicit choice.
	 *
	 * @param array|false $old_value              Previous option value passed by the hook.
	 * @param array|false $new_value              New option value passed by the hook.
	 * @param string|null $flag_before            Migration flag stored before the update; null when absent.
	 * @param string|null $amount_mismatch_before Amount mismatch option stored before the update; null when absent.
	 * @param bool        $expect_marked Whether the migration should be marked complete.
	 *
	 * @dataProvider provide_test_maybe_mark_adaptive_pricing_migration_complete
	 */
	public function test_maybe_mark_adaptive_pricing_migration_complete( $old_value, $new_value, ?string $flag_before, ?string $amount_mismatch_before, bool $expect_marked ): void {
		$flag_option = $this->get_adaptive_pricing_migration_flag_option_name();

		if ( null === $flag_before ) {
			delete_option( $flag_option );
		} else {
			update_option( $flag_option, $flag_before );
		}

		$amount_mismatch_option = WC_Stripe_Test_Helper::get_class_const_value(
			WC_Stripe_Restore_Adaptive_Pricing_After_Amount_Mismatch_Update::class,
			'AMOUNT_MISMATCH_OPTION',
			'string'
		);
		if ( null === $amount_mismatch_before ) {
			delete_option( $amount_mismatch_option );
		} else {
			update_option( $amount_mismatch_option, $amount_mismatch_before );
		}

		// mark_migration_complete() is a static call, so observe it through the
		// pre_update_option filter its update_option() always applies — the stored
		// value alone cannot distinguish "left at yes" from "redundantly re-written".
		$mark_migration_complete_calls = 0;
		$mark_migration_complete_spy   = function ( $value ) use ( &$mark_migration_complete_calls ) {
			++$mark_migration_complete_calls;
			return $value;
		};
		add_filter( 'pre_update_option_' . $flag_option, $mark_migration_complete_spy );

		try {
			do_action( 'update_option_' . WC_Stripe::SETTINGS_OPTION_NAME, $old_value, $new_value, WC_Stripe::SETTINGS_OPTION_NAME );
		} finally {
			remove_filter( 'pre_update_option_' . $flag_option, $mark_migration_complete_spy );
		}

		$this->assertSame( $expect_marked ? 1 : 0, $mark_migration_complete_calls );
		$this->assertSame(
			$expect_marked ? 'yes' : ( $flag_before ?? false ),
			get_option( $flag_option )
		);
		$this->assertSame(
			$expect_marked ? false : ( $amount_mismatch_before ?? false ),
			get_option( $amount_mismatch_option, false )
		);
	}

	/**
	 * Data provider for {@see test_maybe_mark_adaptive_pricing_migration_complete()}.
	 *
	 * @return array
	 */
	public function provide_test_maybe_mark_adaptive_pricing_migration_complete(): array {
		return [
			'AP enabled, migration incomplete'       => [
				'old_value'              => [ 'adaptive_pricing' => 'no' ],
				'new_value'              => [ 'adaptive_pricing' => 'yes' ],
				'flag_before'            => null,
				'amount_mismatch_before' => 'yes',
				'expect_marked'          => true,
			],
			'AP disabled, migration incomplete'      => [
				'old_value'              => [ 'adaptive_pricing' => 'yes' ],
				'new_value'              => [ 'adaptive_pricing' => 'no' ],
				'flag_before'            => null,
				'amount_mismatch_before' => 'yes',
				'expect_marked'          => true,
			],
			'AP set for the first time'              => [
				'old_value'              => [ 'enabled' => 'yes' ],
				'new_value'              => [ 'adaptive_pricing' => 'no' ],
				'flag_before'            => null,
				'amount_mismatch_before' => 'yes',
				'expect_marked'          => true,
			],
			'AP unchanged'                           => [
				'old_value'              => [ 'adaptive_pricing' => 'yes' ],
				'new_value'              => [ 'adaptive_pricing' => 'yes' ],
				'flag_before'            => null,
				'amount_mismatch_before' => 'yes',
				'expect_marked'          => false,
			],
			'new value missing the AP key'           => [
				'old_value'              => [ 'adaptive_pricing' => 'yes' ],
				'new_value'              => [ 'enabled' => 'yes' ],
				'flag_before'            => null,
				'amount_mismatch_before' => 'yes',
				'expect_marked'          => false,
			],
			'old value not an array'                 => [
				'old_value'              => false,
				'new_value'              => [ 'adaptive_pricing' => 'yes' ],
				'flag_before'            => null,
				'amount_mismatch_before' => 'yes',
				'expect_marked'          => false,
			],
			'new value not an array'                 => [
				'old_value'              => [ 'adaptive_pricing' => 'yes' ],
				'new_value'              => false,
				'flag_before'            => null,
				'amount_mismatch_before' => 'yes',
				'expect_marked'          => false,
			],
			'migration already complete, AP toggled' => [
				'old_value'              => [ 'adaptive_pricing' => 'no' ],
				'new_value'              => [ 'adaptive_pricing' => 'yes' ],
				'flag_before'            => 'yes',
				'amount_mismatch_before' => 'yes',
				'expect_marked'          => false,
			],
			'non-yes flag is treated as incomplete'  => [
				'old_value'              => [ 'adaptive_pricing' => 'no' ],
				'new_value'              => [ 'adaptive_pricing' => 'yes' ],
				'flag_before'            => 'no',
				'amount_mismatch_before' => 'yes',
				'expect_marked'          => true,
			],
			'AP enabled, migration not needed'       => [
				'old_value'              => [ 'adaptive_pricing' => 'no' ],
				'new_value'              => [ 'adaptive_pricing' => 'yes' ],
				'flag_before'            => null,
				'amount_mismatch_before' => null,
				'expect_marked'          => false,
			],
			'AP disabled, migration not needed'      => [
				'old_value'              => [ 'adaptive_pricing' => 'yes' ],
				'new_value'              => [ 'adaptive_pricing' => 'no' ],
				'flag_before'            => null,
				'amount_mismatch_before' => 'no',
				'expect_marked'          => false,
			],
		];
	}

	/**
	 * Helper: resolve the migration flag option name from the migration class's private const.
	 *
	 * @return string
	 */
	private function get_adaptive_pricing_migration_flag_option_name(): string {
		return WC_Stripe_Test_Helper::get_class_const_value(
			WC_Stripe_Restore_Adaptive_Pricing_After_Amount_Mismatch_Update::class,
			'MIGRATION_FLAG_OPTION',
			'string'
		);
	}

	/* -----------------------------------------------------------------
	 * Plugin initialization guards
	 *
	 * Cover the `if ( self::$instance === $this )` guard pattern added to
	 * WC_Stripe::__construct() and WC_Stripe::init() to prevent duplicate
	 * hook registration and collaborator re-instantiation when WC_Stripe is
	 * constructed more than once.
	 * ----------------------------------------------------------------- */

	/**
	 * The singleton accessor must keep returning the same instance.
	 */
	public function test_get_instance_returns_same_singleton_on_repeated_calls(): void {
		$this->assertSame( WC_Stripe::get_instance(), WC_Stripe::get_instance() );
	}

	/**
	 * Constructing a second WC_Stripe via `new` must not replace the singleton.
	 */
	public function test_direct_construction_does_not_replace_existing_singleton(): void {
		$first  = WC_Stripe::get_instance();
		$second = new WC_Stripe();

		$this->assertSame( $first, WC_Stripe::get_instance() );
		$this->assertNotSame( $first, $second );
	}

	/**
	 * The two admin_init hooks added in __construct()'s guarded block must
	 * only land on the first instance.
	 */
	public function test_admin_init_hooks_registered_only_for_first_instance(): void {
		$first = WC_Stripe::get_instance();

		$this->assertSame( 10, has_action( 'admin_init', [ $first, 'install' ] ) );
		$this->assertSame( 15, has_action( 'admin_init', [ $first, 'maybe_redirect_to_stripe_settings' ] ) );

		$second = new WC_Stripe();

		$this->assertFalse( has_action( 'admin_init', [ $second, 'install' ] ) );
		$this->assertFalse( has_action( 'admin_init', [ $second, 'maybe_redirect_to_stripe_settings' ] ) );

		// First instance's hooks remain at their original priorities.
		$this->assertSame( 10, has_action( 'admin_init', [ $first, 'install' ] ) );
		$this->assertSame( 15, has_action( 'admin_init', [ $first, 'maybe_redirect_to_stripe_settings' ] ) );
	}

	/**
	 * The rest_api_init guard at the end of __construct() must only register
	 * register_routes on the first instance.
	 */
	public function test_register_routes_hook_registered_only_for_first_instance(): void {
		$first = WC_Stripe::get_instance();

		$this->assertSame( 10, has_action( 'rest_api_init', [ $first, 'register_routes' ] ) );

		$second = new WC_Stripe();

		$this->assertFalse( has_action( 'rest_api_init', [ $second, 'register_routes' ] ) );
		$this->assertSame( 10, has_action( 'rest_api_init', [ $first, 'register_routes' ] ) );
	}

	/**
	 * Every hook added by the guarded blocks in init() must be registered on
	 * the first instance and must NOT be registered on a second instance.
	 *
	 * Single sweep test — failure messages identify the offending row.
	 */
	public function test_init_hooks_registered_only_for_first_instance(): void {
		$hooks = [
			[ 'woocommerce_payment_gateways', 'add_gateways', 10 ],
			[ 'pre_update_option_woocommerce_stripe_settings', 'gateway_settings_update', 10 ],
			[ 'woocommerce_rest_prepare_payment_gateway', 'mask_secrets_in_payment_gateway_response', 10 ],
			[ 'rest_request_before_callbacks', 'restrict_settings_option_rest_access', 10 ],
			[ 'plugin_action_links_' . plugin_basename( WC_STRIPE_MAIN_FILE ), 'plugin_action_links', 10 ],
			[ 'plugin_row_meta', 'plugin_row_meta', 10 ],
			[ 'update_option_woocommerce_gateway_order', 'set_stripe_gateways_in_list', 10 ],
			[ 'woocommerce_email_classes', 'add_emails', 20 ],
			[ 'init', 'init_express_checkout', 11 ],
			[ 'init', 'initialize_subscriptions_updater', 10 ],
			[ 'init', 'load_plugin_textdomain', 10 ],
			[ 'init', 'initialize_status_page', 15 ],
			[ 'init', 'initialize_apple_pay_registration', 10 ],
			[ 'woocommerce_init', 'initialize_agentic_commerce', 10 ],
			[ 'wc_payment_gateways_initialized', 'maybe_toggle_payment_methods', 10 ],
			[ 'update_option_woocommerce_stripe_settings', 'maybe_reconfigure_webhooks_after_adaptive_pricing_enabled', 10 ],
			[ 'update_option_woocommerce_stripe_settings', 'maybe_mark_adaptive_pricing_migration_complete', 10 ],
		];

		$first = WC_Stripe::get_instance();

		foreach ( $hooks as [ $hook, $callback, $priority ] ) {
			$this->assertSame(
				$priority,
				has_filter( $hook, [ $first, $callback ] ),
				"hook {$hook} -> {$callback} should be registered on the first instance at priority {$priority}"
			);
		}

		$second = new WC_Stripe();

		foreach ( $hooks as [ $hook, $callback, $priority ] ) {
			$this->assertFalse(
				has_filter( $hook, [ $second, $callback ] ),
				"hook {$hook} -> {$callback} should NOT be registered on the second instance"
			);
			$this->assertSame(
				$priority,
				has_filter( $hook, [ $first, $callback ] ),
				"hook {$hook} -> {$callback} on the first instance should remain at priority {$priority} after second construction"
			);
		}
	}

	/**
	 * The frontend-only billing-fields filter must follow the same guard.
	 */
	public function test_checkout_update_email_field_priority_filter_registered_only_for_first_instance_in_frontend(): void {
		$initial_screen = $GLOBALS['current_screen'] ?? null;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		$GLOBALS['current_screen'] = \WP_Screen::get( 'post.php' );

		try {
			$first = WC_Stripe::get_instance();

			$this->assertSame(
				50,
				has_filter( 'woocommerce_billing_fields', [ $first, 'checkout_update_email_field_priority' ] )
			);

			$second = new WC_Stripe();

			$this->assertFalse(
				has_filter( 'woocommerce_billing_fields', [ $second, 'checkout_update_email_field_priority' ] )
			);
			$this->assertSame(
				50,
				has_filter( 'woocommerce_billing_fields', [ $first, 'checkout_update_email_field_priority' ] )
			);
		} finally {
			if ( null !== $initial_screen ) {
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
				$GLOBALS['current_screen'] = $initial_screen;
			}
		}
	}

	/**
	 * Collaborator classes that init() instantiates inside guarded blocks must
	 * not be re-instantiated when a second WC_Stripe is constructed.
	 *
	 * Detection: count the callbacks registered on a hook unique to each
	 * collaborator before and after the second construction. The delta must
	 * be zero.
	 */
	public function test_collaborators_not_reinstantiated_on_second_construction(): void {
		// Hooks chosen because they are registered ONLY by the collaborator's
		// constructor / init_hooks() — so a duplicate instance bumps the count
		// by exactly 1.
		$collaborators = [
			'WC_Stripe_Webhook_Handler'                => [ 'woocommerce_api_wc_stripe', 10 ],
			'WC_Stripe_Order_Handler'                  => [ 'woocommerce_admin_order_totals_after_total', 10 ],
			'WC_Stripe_Payment_Tokens'                 => [ 'woocommerce_payment_methods_list_item', 10 ],
			'WC_Stripe_Intent_Controller'              => [ 'wc_ajax_wc_stripe_verify_intent', 10 ],
			'WC_Stripe_Checkout_Sessions_Ajax_Handler' => [ 'wc_ajax_wc_stripe_create_checkout_session', 10 ],
		];

		$before = [];
		foreach ( $collaborators as $class => [ $hook, $priority ] ) {
			$before[ $class ] = $this->count_hook_callbacks( $hook, $priority );
		}

		$wc_stripe_reflection = new ReflectionClass( WC_Stripe::class );
		$instance_reflection  = $wc_stripe_reflection->getProperty( 'instance' );
		$instance_reflection->setAccessible( true );
		$original_instance = $instance_reflection->getValue();
		$instance_reflection->setValue( null, null );

		try {
			$first = WC_Stripe::get_instance();

			$after_first = [];
			foreach ( $collaborators as $class => [ $hook, $priority ] ) {
				$after_first[ $class ] = $this->count_hook_callbacks( $hook, $priority );
				$this->assertGreaterThan( $before[ $class ], $after_first[ $class ], "{$class} should have been instantiated on the first instance" );
			}

			$second = new WC_Stripe();

			foreach ( $collaborators as $class => [ $hook, $priority ] ) {
				$after = $this->count_hook_callbacks( $hook, $priority );
				$this->assertSame(
					$after_first[ $class ] ?? -1,
					$after,
					"{$class} appears to have been re-instantiated: callback count on {$hook} (priority {$priority}) changed from {$before[ $class ]} to {$after}"
				);
			}
		} finally {
			// WordPress restores the old hooks after each test, so their owning instance must also be restored.
			$instance_reflection->setValue( null, $original_instance );
		}
	}

	/**
	 * Core collaborator constructors must not register hooks — only their
	 * register_hooks() method may, and the bootstrap calls it exactly once.
	 * A hook-registering constructor turns every stray instantiation into
	 * duplicated callbacks.
	 *
	 * @return void
	 */
	public function test_core_collaborator_constructors_do_not_register_hooks(): void {
		$cases = [
			'webhook handler'        => [ new WC_Stripe_Webhook_Handler(), 'woocommerce_api_wc_stripe', 'check_for_webhook' ],
			'order handler'          => [ new WC_Stripe_Order_Handler(), 'wp', 'maybe_process_redirect_order' ],
			'payment tokens'         => [ new WC_Stripe_Payment_Tokens(), 'woocommerce_payment_methods_list_item', 'get_account_saved_payment_methods_list_item' ],
			'apple pay registration' => [ new WC_Stripe_Apple_Pay_Registration(), 'admin_init', 'register_domain_on_domain_name_change' ],
			'connect'                => [ new WC_Stripe_Connect( new WC_Stripe_Connect_API() ), 'wc_stripe_refresh_connection', 'refresh_connection' ],
		];

		foreach ( $cases as $label => [ $instance, $hook, $callback ] ) {
			$this->assertFalse(
				has_action( $hook, [ $instance, $callback ] ),
				"{$label}: constructor must not register {$hook}"
			);

			$instance->register_hooks();

			$this->assertNotFalse(
				has_action( $hook, [ $instance, $callback ] ),
				"{$label}: register_hooks() must register {$hook}"
			);
		}
	}

	/**
	 * Daily cleanup routines must be scheduled via the public Action Scheduler contract hook.
	 *
	 * @return void
	 */
	public function test_daily_cleanups_registered_to_public_action_scheduler_hook(): void {
		$this->assertSame(
			10,
			has_action( 'action_scheduler_ensure_recurring_actions', [ WC_Stripe_Database_Cache::class, 'maybe_schedule_daily_async_cleanup' ] )
		);
		$this->assertSame(
			10,
			has_action( 'action_scheduler_ensure_recurring_actions', [ WC_Stripe_Option_Lock::class, 'maybe_schedule_daily_cleanup' ] )
		);
		$this->assertFalse(
			has_action( 'action_scheduler_run_recurring_actions_schedule_hook', [ WC_Stripe_Database_Cache::class, 'maybe_schedule_daily_async_cleanup' ] )
		);
		$this->assertFalse(
			has_action( 'action_scheduler_run_recurring_actions_schedule_hook', [ WC_Stripe_Option_Lock::class, 'maybe_schedule_daily_cleanup' ] )
		);
	}

	/**
	 * WooCommerce's payment gateway routes must not return the secret keys and webhook secrets as stored.
	 *
	 * @dataProvider provide_payment_gateways_rest_routes
	 *
	 * @param string $route The REST route to request.
	 * @return void
	 */
	public function test_payment_gateways_rest_routes_mask_secrets( string $route ): void {
		$secrets = $this->save_secret_settings();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'shop_manager' ] ) );

		// A logged-in browser session (cookie and REST nonce). API-key requests get a placeholder
		// from WC_Stripe_REST_Gateway_Settings_Protection instead, which runs after the mask.
		$GLOBALS['wp_rest_auth_cookie'] = true;
		$_SERVER['HTTP_X_WP_NONCE']     = wp_create_nonce( 'wp_rest' );
		try {
			$response = rest_do_request( new WP_REST_Request( 'GET', $route ) );
		} finally {
			unset( $GLOBALS['wp_rest_auth_cookie'], $_SERVER['HTTP_X_WP_NONCE'] );
		}
		$this->assertSame( 200, $response->get_status() );

		$data     = $response->get_data();
		$gateways = isset( $data['id'] ) ? [ $data ] : $data;
		$gateway  = current( wp_list_filter( $gateways, [ 'id' => WC_Stripe_UPE_Payment_Gateway::ID ] ) );

		foreach ( $secrets as $key => $secret ) {
			$this->assertSame( WC_Stripe_Helper::mask_key_value( $secret ), $gateway['settings'][ $key ]['value'] );
			$this->assertStringNotContainsString( $secret, wp_json_encode( $data ) );
		}
		$this->assertSame( 'pk_live_publishable', $gateway['settings']['publishable_key']['value'] );
	}

	/**
	 * Data provider for test_payment_gateways_rest_routes_mask_secrets.
	 *
	 * @return array
	 */
	public function provide_payment_gateways_rest_routes(): array {
		return [
			'v3 item'       => [ '/wc/v3/payment_gateways/stripe' ],
			'v3 collection' => [ '/wc/v3/payment_gateways' ],
			'v2 item'       => [ '/wc/v2/payment_gateways/stripe' ],
			'v2 collection' => [ '/wc/v2/payment_gateways' ],
		];
	}

	/**
	 * A secret field holding a value that is not a string must be blanked, not returned as stored.
	 *
	 * @return void
	 */
	public function test_payment_gateway_response_blanks_non_string_secrets(): void {
		$response = new WP_REST_Response(
			[
				'settings' => [
					'secret_key'      => [ 'value' => [ 'sk_live_' . str_repeat( 'a', 40 ) ] ],
					'test_secret_key' => [ 'value' => 12345678901234 ],
				],
			]
		);

		$data = WC_Stripe::get_instance()
			->mask_secrets_in_payment_gateway_response( $response, WC_Stripe::get_instance()->get_main_stripe_gateway() )
			->get_data();

		$this->assertSame( '', $data['settings']['secret_key']['value'] );
		$this->assertSame( '', $data['settings']['test_secret_key']['value'] );
	}

	/**
	 * A client that sends the masked secrets back must not overwrite the stored ones, and can still replace them.
	 *
	 * @return void
	 */
	public function test_payment_gateways_rest_update_keeps_secrets_sent_back_masked(): void {
		$secrets = $this->save_secret_settings();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'shop_manager' ] ) );

		$request = new WP_REST_Request( 'PUT', '/wc/v3/payment_gateways/stripe' );
		$request->set_param(
			'settings',
			array_merge(
				array_map( [ WC_Stripe_Helper::class, 'mask_key_value' ], $secrets ),
				[ 'test_webhook_secret' => 'whsec_replacement' ]
			)
		);
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );

		$secrets['test_webhook_secret'] = 'whsec_replacement';
		$this->assertEquals( $secrets, array_intersect_key( WC_Stripe::get_instance()->get_settings(), $secrets ) );
		foreach ( $secrets as $secret ) {
			$this->assertStringNotContainsString( $secret, wp_json_encode( $response->get_data() ) );
		}
	}

	/**
	 * The option that holds the secrets must not be readable through the `wc-admin/options` route, by any user.
	 *
	 * @dataProvider provide_settings_option_rest_reads
	 *
	 * @param string $role            The role of the user making the request.
	 * @param string $route           The REST route to request.
	 * @param string $options         The requested options.
	 * @param int    $expected_status The expected response status.
	 * @return void
	 */
	public function test_settings_option_rest_read_is_blocked( string $role, string $route, string $options, int $expected_status ): void {
		$secrets = $this->save_secret_settings();
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );

		$request = new WP_REST_Request( 'GET', $route );
		$request->set_query_params( [ 'options' => $options ] );
		$response = rest_do_request( $request );

		$this->assertSame( $expected_status, $response->get_status() );
		$this->assertStringNotContainsString( $secrets['secret_key'], wp_json_encode( $response->get_data() ) );
	}

	/**
	 * Data provider for test_settings_option_rest_read_is_blocked.
	 *
	 * @return array
	 */
	public function provide_settings_option_rest_reads(): array {
		return [
			'shop manager'                        => [ 'shop_manager', '/wc-admin/options', 'woocommerce_stripe_settings', 403 ],
			'shop manager, route in another case' => [ 'shop_manager', '/WC-Admin/Options', 'woocommerce_stripe_settings', 403 ],
			'shop manager, several options'       => [ 'shop_manager', '/wc-admin/options', 'woocommerce_demo_store,woocommerce_stripe_settings', 403 ],
			'shop manager, another option'        => [ 'shop_manager', '/wc-admin/options', 'woocommerce_demo_store', 200 ],
			'administrator'                       => [ 'administrator', '/wc-admin/options', 'woocommerce_stripe_settings', 403 ],
			'administrator, name in another case' => [ 'administrator', '/wc-admin/options', 'WooCommerce_Stripe_Settings', 403 ],
			'administrator, name with spaces'     => [ 'administrator', '/wc-admin/options', 'woocommerce_demo_store, woocommerce_stripe_settings', 403 ],
			'administrator, another option'       => [ 'administrator', '/wc-admin/options', 'woocommerce_demo_store', 200 ],
		];
	}

	/**
	 * The option that holds the secrets must not be writable through the `wc-admin/options` route, by any user.
	 *
	 * @dataProvider provide_settings_option_rest_writes
	 *
	 * @param string $role            The role of the user making the request.
	 * @param string $option          The option name sent in the body.
	 * @return void
	 */
	public function test_settings_option_rest_write_is_blocked( string $role, string $option ): void {
		$secrets = $this->save_secret_settings();
		wp_set_current_user( self::factory()->user->create( [ 'role' => $role ] ) );

		$request = new WP_REST_Request( 'POST', '/wc-admin/options' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( [ $option => [ 'secret_key' => 'sk_live_attacker' ] ] ) );
		$response = rest_do_request( $request );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( $secrets['secret_key'], WC_Stripe::get_instance()->get_settings()['secret_key'] );
	}

	/**
	 * Data provider for test_settings_option_rest_write_is_blocked.
	 *
	 * @return array
	 */
	public function provide_settings_option_rest_writes(): array {
		return [
			'shop manager'                        => [ 'shop_manager', 'woocommerce_stripe_settings' ],
			'administrator'                       => [ 'administrator', 'woocommerce_stripe_settings' ],
			'administrator, name in another case' => [ 'administrator', 'WooCommerce_Stripe_Settings' ],
			'administrator, name with spaces'     => [ 'administrator', ' woocommerce_stripe_settings ' ],
		];
	}

	/**
	 * Other options on the `wc-admin/options` route must still be writable.
	 *
	 * @return void
	 */
	public function test_other_option_rest_write_is_allowed(): void {
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'shop_manager' ] ) );

		$request = new WP_REST_Request( 'POST', '/wc-admin/options' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( [ 'woocommerce_demo_store' => 'yes' ] ) );
		$response = rest_do_request( $request );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( 'yes', get_option( 'woocommerce_demo_store' ) );
	}

	/**
	 * Helper: saves Stripe settings with all the secrets set, and reloads them in the registered gateway.
	 *
	 * @return array The saved secrets, keyed by setting name.
	 */
	private function save_secret_settings(): array {
		$secrets = [
			'secret_key'          => 'sk_live_' . str_repeat( 'a', 40 ),
			'test_secret_key'     => 'sk_test_' . str_repeat( 'b', 40 ),
			'webhook_secret'      => 'whsec_' . str_repeat( 'c', 40 ),
			'test_webhook_secret' => 'whsec_' . str_repeat( 'd', 40 ),
		];

		WC_Stripe::get_instance()->update_settings( array_merge( WC_Stripe::get_instance()->get_settings(), $secrets, [ 'publishable_key' => 'pk_live_publishable' ] ) );
		WC()->payment_gateways()->payment_gateways()[ WC_Stripe_UPE_Payment_Gateway::ID ]->init_settings();

		return $secrets;
	}

	/**
	 * Helper: count callbacks registered on `$hook` at `$priority`.
	 *
	 * @param string $hook     Hook name.
	 * @param int    $priority Priority level.
	 * @return int Number of registered callbacks at that priority.
	 */
	private function count_hook_callbacks( string $hook, int $priority ): int {
		global $wp_filter;

		if ( ! isset( $wp_filter[ $hook ] ) || ! isset( $wp_filter[ $hook ]->callbacks[ $priority ] ) ) {
			return 0;
		}

		return count( $wp_filter[ $hook ]->callbacks[ $priority ] );
	}
}
