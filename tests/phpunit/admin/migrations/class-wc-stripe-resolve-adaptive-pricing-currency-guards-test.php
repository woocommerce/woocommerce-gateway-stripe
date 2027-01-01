<?php

/**
 * Unit tests for WC_Stripe_Resolve_Adaptive_Pricing_Currency_Guards.
 */
class WC_Stripe_Resolve_Adaptive_Pricing_Currency_Guards_Test extends WP_UnitTestCase {
	private const MIGRATION_OPTION = 'wc_stripe_resolved_adaptive_pricing_currency_guards';

	/**
	 * The account service to restore after each test.
	 *
	 * @var WC_Stripe_Account
	 */
	private $original_account;

	/**
	 * The logger to restore after each test.
	 *
	 * @var WC_Logger_Interface|null
	 */
	private $original_logger;

	public function set_up() {
		parent::set_up();
		$this->original_account = WC_Stripe::get_instance()->account;
		$this->original_logger  = WC_Stripe_Logger::$logger;
		delete_option( self::MIGRATION_OPTION );
		delete_option( WC_Stripe::SETTINGS_OPTION_NAME );
	}

	public function tear_down() {
		WC_Stripe::get_instance()->account = $this->original_account;
		WC_Stripe_Logger::$logger          = $this->original_logger;
		// The cache also lives in memory, which the database rollback does not reset.
		foreach ( [ 'live', 'test' ] as $mode ) {
			WC_Stripe_Database_Cache::delete_with_mode( WC_Stripe_Webhook_Settings::WEBHOOK_STATUS_CACHE_KEY, $mode );
		}
		parent::tear_down();
	}

	/**
	 * Adaptive Pricing must only be turned off for live stores that the currency guard was, or may have been, holding back.
	 *
	 * @dataProvider provide_migration_scenarios
	 *
	 * @param array  $settings_overrides        Settings that differ from an eligible live store. Null removes the key.
	 * @param array  $account_data              Stripe account data.
	 * @param string $store_currency            WooCommerce store currency.
	 * @param string $webhook_status            Cached webhook status.
	 * @param bool   $expect_disabled           Whether the migration should turn off Adaptive Pricing.
	 */
	public function test_migration_scenarios( array $settings_overrides, array $account_data, string $store_currency, string $webhook_status, bool $expect_disabled ): void {
		$settings = $this->seed_store( $settings_overrides, $account_data, $store_currency, $webhook_status );

		// Merchants need a record of why the setting changed, but only when it did.
		$logger = $this->createMock( WC_Logger::class );
		$logger->expects( $expect_disabled ? $this->once() : $this->never() )
			->method( 'error' )
			->with( $this->stringContains( 'Adaptive Pricing has been disabled' ) );
		WC_Stripe_Logger::$logger = $logger;

		( new WC_Stripe_Resolve_Adaptive_Pricing_Currency_Guards() )->maybe_migrate();

		$expected_settings = $settings;
		if ( $expect_disabled ) {
			$expected_settings['adaptive_pricing'] = 'no';
		}
		$this->assertSame( $expected_settings, get_option( WC_Stripe::SETTINGS_OPTION_NAME ) );
		$this->assertSame( 'yes', get_option( self::MIGRATION_OPTION ) );
	}

	/**
	 * Data provider for {@see test_migration_scenarios()}.
	 *
	 * @return array
	 */
	public function provide_migration_scenarios(): array {
		$defaults = [
			'settings_overrides' => [],
			'account_data'       => $this->get_account_data( [ 'eur' ] ),
			'store_currency'     => 'USD',
			'webhook_status'     => 'enabled',
			'expect_disabled'    => false,
		];

		$scenarios = [
			'store currency is not a settlement currency'                  => [
				'expect_disabled' => true,
			],
			'store currency matches none of several settlement currencies' => [
				'account_data'    => $this->get_account_data( [ 'eur', 'gbp' ] ),
				'expect_disabled' => true,
			],
			'default currency differs when external accounts are missing'  => [
				'account_data'    => [
					'country'          => 'DE',
					'default_currency' => 'eur',
				],
				'expect_disabled' => true,
			],
			// A mismatch cannot be ruled out, and would only surface once the account can be read again.
			'account cannot be read'                                       => [
				'account_data'    => [],
				'expect_disabled' => true,
			],
			'account cannot be read in test mode'                          => [
				'settings_overrides' => [ 'testmode' => 'yes' ],
				'account_data'       => [],
			],
			'store currency is the settlement currency'                    => [
				'account_data' => $this->get_account_data( [ 'usd' ] ),
			],
			'store currency is one of several settlement currencies'       => [
				'account_data' => $this->get_account_data( [ 'eur', 'usd' ] ),
			],
			'settlement currency is uppercase'                             => [
				'account_data' => $this->get_account_data( [ 'USD' ] ),
			],
			'default currency matches when external accounts are missing'  => [
				'account_data' => [
					'country'          => 'US',
					'default_currency' => 'usd',
				],
			],
			'Adaptive Pricing is already off'                              => [
				'settings_overrides' => [ 'adaptive_pricing' => 'no' ],
			],
			'Adaptive Pricing was never saved'                             => [
				'settings_overrides' => [ 'adaptive_pricing' => null ],
			],
			// Other restrictions can be lifted later, which would make Adaptive Pricing active despite the mismatch.
			'mismatch while webhooks are disabled'                         => [
				'webhook_status'  => 'disabled',
				'expect_disabled' => true,
			],
			'mismatch while manual capture is enabled'                     => [
				'settings_overrides' => [ 'capture' => 'no' ],
				'expect_disabled'    => true,
			],
			'mismatch while account country is unsupported'                => [
				'account_data'    => $this->get_account_data( [ 'inr' ], 'IN' ),
				'expect_disabled' => true,
			],
			'account has no settlement currencies'                         => [
				'account_data'    => $this->get_account_data( [] ),
				'expect_disabled' => true,
			],
			'matching currency while webhooks are disabled'                => [
				'account_data'   => $this->get_account_data( [ 'usd' ] ),
				'webhook_status' => 'disabled',
			],
			'matching currency while manual capture is enabled'            => [
				'settings_overrides' => [ 'capture' => 'no' ],
				'account_data'       => $this->get_account_data( [ 'usd' ] ),
			],
			'store is in test mode'                                        => [
				'settings_overrides' => [ 'testmode' => 'yes' ],
			],
		];

		return array_map(
			static function ( array $scenario ) use ( $defaults ): array {
				return array_merge( $defaults, $scenario );
			},
			$scenarios
		);
	}

	/**
	 * Merchants can turn Adaptive Pricing back on now that the guard is gone, and later
	 * updates must not undo that choice.
	 */
	public function test_later_merchant_opt_in_survives_rerun(): void {
		$settings  = $this->seed_store( [], $this->get_account_data( [ 'eur' ] ) );
		$migration = new WC_Stripe_Resolve_Adaptive_Pricing_Currency_Guards();

		$migration->maybe_migrate();
		$this->assertSame( 'no', get_option( WC_Stripe::SETTINGS_OPTION_NAME )['adaptive_pricing'] );

		update_option( WC_Stripe::SETTINGS_OPTION_NAME, $settings );
		$migration->maybe_migrate();

		$this->assertSame( $settings, get_option( WC_Stripe::SETTINGS_OPTION_NAME ) );
	}

	/**
	 * Option filters can reject a settings write, and the log must tell the merchant which state
	 * their store ended up in.
	 *
	 * @dataProvider provide_rejected_write_scenarios
	 *
	 * @param int    $rejected_writes   How many writes are rejected before one is accepted.
	 * @param int    $expected_attempts Expected number of writes.
	 * @param string $expected_ap       Expected Adaptive Pricing setting after migration.
	 * @param string $expected_log      Expected start of the logged message.
	 */
	public function test_rejected_settings_writes( int $rejected_writes, int $expected_attempts, string $expected_ap, string $expected_log ): void {
		$expected_settings                     = $this->seed_store( [], $this->get_account_data( [ 'eur' ] ) );
		$expected_settings['adaptive_pricing'] = $expected_ap;

		$logger = $this->createMock( WC_Logger::class );
		$logger->expects( $this->once() )
			->method( 'error' )
			->with( $this->stringContains( $expected_log ) );
		WC_Stripe_Logger::$logger = $logger;

		$attempts     = 0;
		$reject_write = static function ( $value, $old_value ) use ( &$attempts, $rejected_writes ) {
			++$attempts;
			return $attempts <= $rejected_writes ? $old_value : $value;
		};
		add_filter( 'pre_update_option_woocommerce_stripe_settings', $reject_write, PHP_INT_MAX, 2 );
		try {
			( new WC_Stripe_Resolve_Adaptive_Pricing_Currency_Guards() )->maybe_migrate();
		} finally {
			remove_filter( 'pre_update_option_woocommerce_stripe_settings', $reject_write, PHP_INT_MAX );
		}

		$this->assertSame( $expected_attempts, $attempts );
		$this->assertSame( $expected_settings, get_option( WC_Stripe::SETTINGS_OPTION_NAME ) );
		$this->assertSame( 'yes', get_option( self::MIGRATION_OPTION ) );
	}

	/**
	 * Data provider for {@see test_rejected_settings_writes()}.
	 *
	 * @return array
	 */
	public function provide_rejected_write_scenarios(): array {
		return [
			'first write is accepted'  => [
				'rejected_writes'   => 0,
				'expected_attempts' => 1,
				'expected_ap'       => 'no',
				'expected_log'      => 'Adaptive Pricing has been disabled',
			],
			'last attempt is accepted' => [
				'rejected_writes'   => 2,
				'expected_attempts' => 3,
				'expected_ap'       => 'no',
				'expected_log'      => 'Adaptive Pricing has been disabled',
			],
			'every write is rejected'  => [
				'rejected_writes'   => 3,
				'expected_attempts' => 3,
				'expected_ap'       => 'yes',
				'expected_log'      => 'Failed to disable Adaptive Pricing after 3 attempts',
			],
		];
	}

	/**
	 * Three migrations can change Adaptive Pricing in one update, so their order decides both the
	 * final setting and whether the merchant is told about it.
	 *
	 * @dataProvider provide_migration_order_scenarios
	 *
	 * @param string $previous_version        Version being updated from.
	 * @param string $adaptive_pricing        Adaptive Pricing setting before the update.
	 * @param string $optimized_checkout      Optimized Checkout setting before the update.
	 * @param bool   $has_mismatch_marker     Whether an amount mismatch had turned off Adaptive Pricing.
	 * @param int    $account_created         When the Stripe account was created.
	 * @param string $expected_ap             Expected Adaptive Pricing setting after the update.
	 * @param mixed  $expected_ocs_ap_banner  Expected Optimized Checkout and Adaptive Pricing banner option.
	 * @param mixed  $expected_ap_only_banner Expected Adaptive Pricing banner option.
	 */
	public function test_adaptive_pricing_migrations_run_in_order( string $previous_version, string $adaptive_pricing, string $optimized_checkout, bool $has_mismatch_marker, int $account_created, string $expected_ap, $expected_ocs_ap_banner, $expected_ap_only_banner ): void {
		$mismatch_option = 'wc_stripe_adaptive_pricing_session_amount_mismatch_detected';
		foreach ( [ $mismatch_option, 'wc_stripe_restored_adaptive_pricing_after_amount_mismatch', 'wc_stripe_ocs_ap_default_on_migration_ran', 'wc_stripe_show_ocs_ap_banner', 'wc_stripe_show_ap_only_banner' ] as $option ) {
			delete_option( $option );
		}
		$this->seed_store(
			[
				'adaptive_pricing'           => $adaptive_pricing,
				'optimized_checkout_element' => $optimized_checkout,
				'pmc_enabled'                => 'yes',
			],
			array_merge( $this->get_account_data( [ 'eur' ] ), [ 'created' => $account_created ] )
		);
		if ( $has_mismatch_marker ) {
			update_option( $mismatch_option, 'yes' );
		}

		// Take the callbacks from the update manager so that its ordering is what gets tested.
		$get_update_functions = new ReflectionMethod( WC_Stripe_Update_Manager::class, 'get_update_functions' );
		$get_update_functions->setAccessible( true );
		$migration_classes = [
			WC_Stripe_Restore_Adaptive_Pricing_After_Amount_Mismatch_Update::class,
			WC_Stripe_Resolve_Adaptive_Pricing_Currency_Guards::class,
			WC_Stripe_OCS_AP_Default_On_Update::class,
		];
		$migrations_run    = 0;
		foreach ( $get_update_functions->invoke( WC_Stripe_Update_Manager::get_instance() ) as $callback ) {
			if ( is_object( $callback[0] ) && in_array( get_class( $callback[0] ), $migration_classes, true ) ) {
				call_user_func( $callback, $previous_version );
				++$migrations_run;
			}
		}

		$this->assertSame( count( $migration_classes ), $migrations_run );
		$this->assertSame( $expected_ap, get_option( WC_Stripe::SETTINGS_OPTION_NAME )['adaptive_pricing'] );
		$this->assertSame( $expected_ocs_ap_banner, get_option( 'wc_stripe_show_ocs_ap_banner' ) );
		$this->assertSame( $expected_ap_only_banner, get_option( 'wc_stripe_show_ap_only_banner' ) );
		$this->assertFalse( get_option( $mismatch_option ) );
	}

	/**
	 * Data provider for {@see test_adaptive_pricing_migrations_run_in_order()}.
	 *
	 * @return array
	 */
	public function provide_migration_order_scenarios(): array {
		$defaults = [
			'previous_version'        => '10.7.0',
			'adaptive_pricing'        => 'yes',
			'optimized_checkout'      => 'yes',
			'has_mismatch_marker'     => false,
			'account_created'         => strtotime( '2025-01-01 UTC' ),
			'expected_ap'             => 'yes',
			'expected_ocs_ap_banner'  => 'no',
			'expected_ap_only_banner' => 'yes',
		];

		$scenarios = [
			'Adaptive Pricing was held back by the guard'   => [],
			'both features were off'                        => [
				'adaptive_pricing'        => 'no',
				'optimized_checkout'      => 'no',
				'expected_ocs_ap_banner'  => 'yes',
				'expected_ap_only_banner' => 'no',
			],
			'new account was held back by the guard'        => [
				'account_created'         => strtotime( '2026-12-01 UTC' ),
				'expected_ap'             => 'no',
				'expected_ap_only_banner' => 'no',
			],
			'mismatch restore before the default-on update' => [
				'adaptive_pricing'    => 'no',
				'has_mismatch_marker' => true,
			],
			'mismatch restore after the default-on update'  => [
				'previous_version'        => '10.8.5',
				'adaptive_pricing'        => 'no',
				'has_mismatch_marker'     => true,
				'expected_ap'             => 'no',
				'expected_ocs_ap_banner'  => false,
				'expected_ap_only_banner' => false,
			],
			'update from the default-on release'            => [
				'previous_version'        => '10.8.0',
				'expected_ap'             => 'no',
				'expected_ocs_ap_banner'  => false,
				'expected_ap_only_banner' => false,
			],
		];

		return array_map(
			static function ( array $scenario ) use ( $defaults ): array {
				return array_merge( $defaults, $scenario );
			},
			$scenarios
		);
	}

	/**
	 * Seeds a live store with Adaptive Pricing enabled, without calling the Stripe API.
	 *
	 * @param array  $settings_overrides Settings that differ from an eligible live store. Null removes the key.
	 * @param array  $account_data       Stripe account data.
	 * @param string $store_currency     WooCommerce store currency.
	 * @param string $webhook_status     Cached webhook status.
	 *
	 * @return array The stored settings.
	 */
	private function seed_store( array $settings_overrides, array $account_data, string $store_currency = 'USD', string $webhook_status = 'enabled' ): array {
		$settings = array_merge(
			[
				'testmode'                   => 'no',
				'capture'                    => 'yes',
				'adaptive_pricing'           => 'yes',
				'optimized_checkout_element' => 'yes',
				'webhook_data'               => [
					'id'     => 'we_live',
					'secret' => 'whsec_live',
				],
				'test_webhook_data'          => [
					'id'     => 'we_test',
					'secret' => 'whsec_test',
				],
				'merchant_extension_setting' => 'keep',
			],
			$settings_overrides
		);
		$settings = array_filter(
			$settings,
			static function ( $value ): bool {
				return null !== $value;
			}
		);

		// update_option() would apply new-install defaults to the settings under test.
		add_option( WC_Stripe::SETTINGS_OPTION_NAME, $settings );
		$this->assertSame( $settings, get_option( WC_Stripe::SETTINGS_OPTION_NAME ) );

		update_option( 'woocommerce_currency', $store_currency );

		foreach ( [ 'live', 'test' ] as $mode ) {
			WC_Stripe_Database_Cache::set_with_mode( WC_Stripe_Webhook_Settings::WEBHOOK_STATUS_CACHE_KEY, $webhook_status, HOUR_IN_SECONDS, $mode );
		}

		$this->mock_account( $account_data );

		return $settings;
	}

	/**
	 * Replaces the account service with one that returns the given data.
	 *
	 * @param array $account_data Stripe account data. Empty when the account cannot be read.
	 */
	private function mock_account( array $account_data ): void {
		$account = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_cached_account_data' ] )
			->getMock();
		$account->method( 'get_cached_account_data' )->willReturn( $account_data );
		WC_Stripe::get_instance()->account = $account;
	}

	/**
	 * Builds Stripe account data with one external account per settlement currency.
	 *
	 * @param string[] $currencies Settlement currencies.
	 * @param string   $country    Account country.
	 *
	 * @return array
	 */
	private function get_account_data( array $currencies, string $country = 'US' ): array {
		return [
			'country'           => $country,
			'external_accounts' => [
				'data' => array_map(
					static function ( string $currency ): array {
						return [ 'currency' => $currency ];
					},
					$currencies
				),
			],
		];
	}
}
