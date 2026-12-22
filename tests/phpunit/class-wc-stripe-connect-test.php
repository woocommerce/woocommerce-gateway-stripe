<?php

/**
 * Tests for the WC_Stripe_Connect class.
 *
 * @package WooCommerce/Stripe/WC_Stripe_Connect
 */
class WC_Stripe_Connect_Test extends WC_Mock_Stripe_API_Unit_Test_Case {
	use WC_Stripe_Tracks_Capture_Trait;

	/**
	 * @var WC_Stripe_Connect
	 */
	private $connect;

	/** @var WC_Stripe_Webhook_Settings&\PHPUnit\Framework\MockObject\MockObject */
	private $webhook_settings;

	/**
	 * The account instance registered on the plugin before this test replaced it.
	 *
	 * @var WC_Stripe_Account
	 */
	private $previous_account;

	/**
	 * REQUEST_URI as the test bootstrap left it, restored in tear_down().
	 *
	 * @var string|null
	 */
	private $original_request_uri;

	/**
	 * @inheritDoc
	 */
	public function set_up() {
		parent::set_up();

		$this->previous_account = WC_Stripe::get_instance()->account;

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Snapshot restored verbatim in tear_down(); unslashing or sanitizing here would restore a different value than the bootstrap set.
		$this->original_request_uri = $_SERVER['REQUEST_URI'] ?? null;

		// The settings-update filter merges defaults when saving settings, which would
		// inject `optimized_checkout_element` / `adaptive_pricing` defaults and obscure
		// the Connect consumer's explicit writes.
		remove_filter( 'pre_update_option_woocommerce_stripe_settings', [ WC_Stripe::get_instance(), 'gateway_settings_update' ] );

		$api_mock               = $this->getMockBuilder( WC_Stripe_Connect_API::class )->disableOriginalConstructor()->getMock();
		$this->connect          = new WC_Stripe_Connect( $api_mock );
		$this->webhook_settings = $this->getMockBuilder( WC_Stripe_Webhook_Settings::class )
			->setConstructorArgs( [ WC_Stripe_API::class ] )
			->onlyMethods( [ 'maybe_autoconfigure_webhooks', 'is_webhook_enabled' ] )->getMock();
		$this->webhook_settings->method( 'is_webhook_enabled' )->willReturn( true );
		WC_Stripe::get_instance()->webhook_settings = $this->webhook_settings;

		delete_option( 'wc_stripe_optimized_checkout_default_on' );
		WC_Stripe_Helper::update_main_stripe_settings( [] );

		// This suite covers the confirmation flow; legacy-behavior tests opt out explicitly.
		PMC_Test_Helper::enable_confirmation_flow();
	}

	/**
	 * @inheritDoc
	 */
	public function tear_down() {
		WC_Stripe::get_instance()->account = $this->previous_account;

		// PHPUnit runs with backupGlobals disabled, so a REQUEST_URI left pointing at
		// wp-admin leaks into every later test in the process: wp_validate_redirect()
		// resolves schemeless relative redirects against dirname( REQUEST_URI ).
		if ( null === $this->original_request_uri ) {
			unset( $_SERVER['REQUEST_URI'] );
		} else {
			$_SERVER['REQUEST_URI'] = $this->original_request_uri;
		}

		delete_option( 'wc_stripe_optimized_checkout_default_on' );
		delete_option( 'wc_stripe_oauth_failed_attempts' );
		WC_Stripe_Helper::update_main_stripe_settings( [] );

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( 'wc_stripe_refresh_connection', [], WC_Stripe_Action_Scheduler_Service::GROUP_ID );
		}

		parent::tear_down();
	}

	/**
	 * Installation persists settings before OAuth. First-connection defaults must
	 * still apply without overwriting saved preferences or bypassing AP eligibility.
	 *
	 * @param bool        $marker_set      Whether the OCS install marker is set before save.
	 * @param string      $type            Connection type ('connect' or 'app').
	 * @param string      $account_country Country of the connected Stripe account.
	 * @param string      $expected_oc     Expected value of optimized_checkout_element after save.
	 * @param string      $expected_ap     Expected value of adaptive_pricing after save.
	 * @param string|null $expected_event  Prefixed AP default Tracks event name, or null when none is expected.
	 * @param string|null $expected_reason Expected `reason` property of the event, or null when none is expected.
	 * @param array       $preferences     Preferences saved before the first connection.
	 * @param bool        $webhook_enabled Whether the configured webhook is enabled.
	 *
	 * @dataProvider provide_save_stripe_keys_defaults_ocs_for_new_installs
	 */
	public function test_save_stripe_keys_defaults_ocs_and_adaptive_pricing_for_new_installs( bool $marker_set, string $type, string $account_country, string $expected_oc, string $expected_ap, ?string $expected_event, ?string $expected_reason, array $preferences = [], bool $webhook_enabled = true ): void {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );

		$account = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_cached_account_data', 'clear_cache' ] )
			->getMock();
		$account->method( 'get_cached_account_data' )->willReturn( [ 'country' => $account_country ] );
		WC_Stripe::get_instance()->account = $account;

		$this->webhook_settings = $this->getMockBuilder( WC_Stripe_Webhook_Settings::class )
			->setConstructorArgs( [ WC_Stripe_API::class ] )
			->onlyMethods( [ 'maybe_autoconfigure_webhooks', 'is_webhook_enabled' ] )->getMock();
		$this->webhook_settings->method( 'is_webhook_enabled' )->willReturn( $webhook_enabled );
		WC_Stripe::get_instance()->webhook_settings = $this->webhook_settings;

		$this->mock_payment_method_configurations( [ 'klarna' ], [ 'card', 'link', 'apple_pay', 'google_pay' ] );
		$this->stripe_api->expects( $this->never() )->method( 'update_payment_method_configurations' );

		$result                 = new stdClass();
		$result->publishableKey = 'pk_test_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$result->secretKey      = 'sk_test_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		if ( 'app' === $type ) {
			$result->refreshToken = 'rt_test_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		$method = new ReflectionMethod( WC_Stripe_Connect::class, 'save_stripe_keys' );
		$method->setAccessible( true );
		$stripe = WC_Stripe::get_instance();
		add_filter( 'pre_update_option_woocommerce_stripe_settings', [ $stripe, 'gateway_settings_update' ], 10, 2 );
		try {
			delete_option( WC_Stripe::SETTINGS_OPTION_NAME );
			delete_option( 'wc_stripe_version' );
			update_option( 'active_plugins', [ plugin_basename( WC_STRIPE_MAIN_FILE ) ] );
			$stripe->install();
			$installed_settings = $stripe->get_settings();
			$this->assertSame( 'yes', $installed_settings['upe_checkout_experience_enabled'] );
			$this->assertSame( 'yes', get_option( 'wc_stripe_optimized_checkout_default_on' ) );
			$stripe->update_settings( array_merge( $installed_settings, $preferences ) );
			if ( ! $marker_set ) {
				delete_option( 'wc_stripe_optimized_checkout_default_on' );
			}
			$this->start_capturing_tracks_events();
			$method->invoke( $this->connect, $result, $type, 'test' );
		} finally {
			$this->stop_capturing_tracks_events();
			remove_filter( 'pre_update_option_woocommerce_stripe_settings', [ $stripe, 'gateway_settings_update' ] );
		}

		$settings = WC_Stripe_Helper::get_stripe_settings();

		$ap_default_events = array_merge(
			$this->get_captured_tracks_event_properties( 'wcadmin_wcstripe_ap_default_enabled' ),
			$this->get_captured_tracks_event_properties( 'wcadmin_wcstripe_ap_default_skipped' )
		);
		if ( null === $expected_event ) {
			$this->assertSame( [], $ap_default_events );
		} else {
			$events = $this->get_captured_tracks_event_properties( $expected_event );
			$this->assertCount( 1, $ap_default_events );
			$this->assertCount( 1, $events );
			$this->assertSame( 'connect', $events[0]['source'] );
			$this->assertSame( $expected_reason, $events[0]['reason'] ?? null );
		}

		$this->assertSame( $expected_oc, $settings['optimized_checkout_element'] ?? '' );
		$this->assertSame( $expected_ap, $settings['adaptive_pricing'] ?? '' );
		$this->assertSame( 'yes', $settings['pmc_enabled'] );
		$this->assertSame( [ 'klarna' ], WC_Stripe_Payment_Method_Configurations::get_upe_enabled_payment_method_ids() );
		$this->assertSame( 'no', WC_Stripe_Helper::get_stripe_settings()['express_checkout'] );

		// Marker is always consumed, even when not applied.
		$this->assertEquals( false, get_option( 'wc_stripe_optimized_checkout_default_on' ) );
	}

	/**
	 * @return array
	 */
	public function provide_save_stripe_keys_defaults_ocs_for_new_installs(): array {
		return [
			'marker set + connect type defaults both OCS and Adaptive Pricing' => [
				'marker_set'      => true,
				'type'            => 'connect',
				'account_country' => 'US',
				'expected_oc'     => 'yes',
				'expected_ap'     => 'yes',
				'expected_event'  => 'wcadmin_wcstripe_ap_default_enabled',
				'expected_reason' => null,
			],
			'marker set + connect type + India account defaults OCS only'      => [
				'marker_set'      => true,
				'type'            => 'connect',
				'account_country' => 'IN',
				'expected_oc'     => 'yes',
				'expected_ap'     => '',
				'expected_event'  => 'wcadmin_wcstripe_ap_default_skipped',
				'expected_reason' => 'account-country',
			],
			'marker set + app type leaves both unset'                          => [
				'marker_set'      => true,
				'type'            => 'app',
				'account_country' => 'US',
				'expected_oc'     => '',
				'expected_ap'     => '',
				'expected_event'  => null,
				'expected_reason' => null,
			],
			'no marker + connect type leaves both unset'                       => [
				'marker_set'      => false,
				'type'            => 'connect',
				'account_country' => 'US',
				'expected_oc'     => '',
				'expected_ap'     => '',
				'expected_event'  => null,
				'expected_reason' => null,
			],
			'explicit AP off preserves OCS onboarding default'                 => [
				true,
				'connect',
				'US',
				'yes',
				'no',
				null,
				null,
				[ 'adaptive_pricing' => 'no' ],
			],
			'explicit OCS off and AP on are preserved'                         => [
				true,
				'connect',
				'US',
				'no',
				'yes',
				null,
				null,
				[
					'optimized_checkout_element' => 'no',
					'adaptive_pricing'           => 'yes',
				],
			],
			'explicit OCS and AP off are preserved'                            => [
				true,
				'connect',
				'US',
				'no',
				'no',
				null,
				null,
				[
					'optimized_checkout_element' => 'no',
					'adaptive_pricing'           => 'no',
				],
			],
			'disabled webhook prevents AP default'                             => [
				true,
				'connect',
				'US',
				'yes',
				'',
				'wcadmin_wcstripe_ap_default_skipped',
				'webhooks-disabled',
				[],
				false,
			],
			'manual capture prevents AP default'                               => [
				true,
				'connect',
				'US',
				'yes',
				'',
				'wcadmin_wcstripe_ap_default_skipped',
				'manual-capture',
				[ 'capture' => 'no' ],
			],
		];
	}

	/**
	 * @dataProvider provide_reconnect_preferences
	 * @param array  $preferences   Existing saved preferences.
	 * @param string $previous_mode Mode with previously configured credentials.
	 * @param array  $account_data  Account data, empty when credentials have expired.
	 * @param string $type          Connection type ('connect' or 'app').
	 * @since x.x.x
	 */
	public function test_reconnect_preserves_existing_preferences( array $preferences, string $previous_mode = 'test', array $account_data = [ 'country' => 'US' ], string $type = 'connect' ): void {
		if ( ! empty( $account_data ) ) {
			$account_data['capabilities'] = [ 'card_payments' => 'active' ];
		}
		$this->mock_stripe_account( $account_data );
		$enabled_payment_method_ids  = $preferences['upe_checkout_experience_accepted_payments'] ?? [ 'card' ];
		$disabled_payment_method_ids = [];
		// Matching PMC preferences isolates reconnect persistence from Stripe's authoritative wallet settings.
		foreach ( [ 'apple_pay', 'google_pay' ] as $wallet ) {
			if ( array_key_exists( $wallet . '_enabled', $preferences ) ) {
				if ( 'yes' === $preferences[ $wallet . '_enabled' ] ) {
					$enabled_payment_method_ids[] = $wallet;
				} else {
					$disabled_payment_method_ids[] = $wallet;
				}
			}
		}
		$this->mock_payment_method_configurations( $enabled_payment_method_ids, $disabled_payment_method_ids );
		$prefix   = 'test' === $previous_mode ? 'test_' : '';
		$settings = array_merge(
			[
				'testmode'                  => 'test' === $previous_mode ? 'yes' : 'no',
				$prefix . 'publishable_key' => 'pk_' . $previous_mode . '_previous',
				$prefix . 'secret_key'      => 'sk_' . $previous_mode . '_previous',
				'pmc_enabled'               => 'connect' === $type ? 'yes' : 'no',
			],
			$preferences
		);
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
		update_option( 'wc_stripe_optimized_checkout_default_on', 'yes' );
		add_filter( 'pre_update_option_woocommerce_stripe_settings', [ WC_Stripe::get_instance(), 'gateway_settings_update' ], 10, 2 );

		// Synchronization survives a reconnect only when the credentials it was verified against
		// are unchanged: same connection type, same mode, same publishable key. The live-previous
		// case connects a test key for the first time, so those selections await review and the
		// PMC is never read, which is also why nothing mirrors it into the settings below.
		$sync_preserved = 'connect' === $type && 'test' === $previous_mode;

		try {
			for ( $attempt = 0; $attempt < 2; $attempt++ ) {
				$this->invoke_save_stripe_keys( 'pk_test_previous', 'sk_test_previous', 'test', $type );
				$snapshots = [ 'OAuth' => WC_Stripe_Helper::get_stripe_settings() ];
				// A settings-page reload constructs the gateway from persisted options.
				$controller = new WC_REST_Stripe_Settings_Controller( new WC_Stripe_UPE_Payment_Gateway() );
				$response   = $controller->get_settings();
				$this->assertSame( 200, $response->get_status() );
				$this->assertSame( $sync_preserved, $response->get_data()['is_pmc_enabled'] );
				$snapshots['GET'] = WC_Stripe_Helper::get_stripe_settings();
				foreach ( $snapshots as $stage => $saved ) {
					foreach ( [ 'apple_pay_enabled', 'google_pay_enabled', 'apple_pay_button_locations', 'google_pay_button_locations', 'upe_checkout_experience_accepted_payments', 'express_checkout_button_locations', 'express_checkout_button_type', 'express_checkout_button_theme', 'express_checkout_button_size', 'optimized_checkout_element', 'adaptive_pricing' ] as $key ) {
						if ( array_key_exists( $key, $preferences ) ) {
							$this->assertSame( $preferences[ $key ], $saved[ $key ], $stage . ': ' . $key );
						} elseif ( $sync_preserved && 'upe_checkout_experience_accepted_payments' === $key && ( 'GET' === $stage || array_key_exists( $key, $saved ) ) ) {
							// The active PMC may be read during reconnect; the settings GET always reads and persists it.
							$this->assertSame( [ 'card' ], $saved[ $key ], $stage . ': ' . $key );
						} else {
							$this->assertArrayNotHasKey( $key, $saved, $stage . ': ' . $key );
						}
					}
				}
				foreach ( [ 'apple_pay_button_locations', 'google_pay_button_locations', 'express_checkout_button_locations', 'express_checkout_button_type', 'express_checkout_button_theme', 'express_checkout_button_size' ] as $key ) {
					if ( array_key_exists( $key, $preferences ) ) {
						$this->assertSame( $preferences[ $key ], $response->get_data()[ $key ], $key );
					}
				}
				foreach ( [ 'apple_pay', 'google_pay' ] as $wallet ) {
					if ( array_key_exists( $wallet . '_enabled', $preferences ) ) {
						$this->assertSame( 'yes' === $preferences[ $wallet . '_enabled' ], $response->get_data()[ 'is_' . $wallet . '_enabled' ], $wallet );
					}
				}
				if ( array_key_exists( 'upe_checkout_experience_accepted_payments', $preferences ) ) {
					$this->assertEqualsCanonicalizing(
						$preferences['upe_checkout_experience_accepted_payments'],
						$response->get_data()['enabled_payment_method_ids']
					);
				}
				$this->assertSame( 'yes' === ( $preferences['optimized_checkout_element'] ?? '' ), $response->get_data()['is_oc_enabled'] );
				$this->assertSame( 'yes' === ( $preferences['adaptive_pricing'] ?? '' ), $response->get_data()['is_ap_enabled'] );
				$this->assertFalse( get_option( 'wc_stripe_optimized_checkout_default_on' ) );
			}
		} finally {
			remove_filter( 'pre_update_option_woocommerce_stripe_settings', [ WC_Stripe::get_instance(), 'gateway_settings_update' ] );
		}
	}

	public function test_disconnected_store_keeps_local_selections_on_reconnect(): void {
		$this->mock_stripe_account( [ 'country' => 'US' ] );
		$this->mock_payment_method_configurations( [ 'card', 'link' ], [ 'klarna' ] );
		$this->stripe_api->expects( $this->never() )->method( 'update_payment_method_configurations' );
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'pmc_enabled'                               => 'no',
				'upe_checkout_experience_accepted_payments' => [ 'klarna' ],
			]
		);
		$this->invoke_save_stripe_keys( 'pk_test_previous', 'sk_test_previous' );
		$this->assertSame( 'no', WC_Stripe_Helper::get_stripe_settings()['pmc_enabled'] );
		$this->assertSame( [ 'klarna' ], WC_Stripe_Payment_Method_Configurations::get_upe_enabled_payment_method_ids() );
	}

	/**
	 * A retained settings row without the flag identifies a store whose choices predate the
	 * confirmation flow; a first connection must not decide for it — the flag stays absent so
	 * the comparison flow runs. Only a brand-new row receives 'yes', via the creation seed.
	 */
	public function test_first_connection_leaves_unset_pmc_preference_to_the_row(): void {
		$this->mock_stripe_account( [ 'country' => 'US' ] );
		$this->mock_payment_method_configurations( [ 'card' ] );
		$this->stripe_api->expects( $this->never() )->method( 'update_payment_method_configurations' );
		WC_Stripe_Helper::update_main_stripe_settings( [ 'upe_checkout_experience_accepted_payments' => [ 'klarna' ] ] );

		$this->invoke_save_stripe_keys( 'pk_test_first', 'sk_test_first' );

		$settings = WC_Stripe_Helper::get_stripe_settings();
		$this->assertArrayNotHasKey( 'pmc_enabled', $settings );
		$this->assertSame( [ 'klarna' ], $settings['upe_checkout_experience_accepted_payments'] );
	}

	/**
	 * The scheduled App OAuth token refresh re-saves the same account's keys with type `app`;
	 * it must not revoke a synchronization state the merchant already confirmed.
	 */
	public function test_app_oauth_renewal_preserves_confirmed_sync(): void {
		$this->mock_stripe_account( [ 'country' => 'US' ] );
		$this->mock_payment_method_configurations( [ 'card' ] );
		$this->stripe_api->expects( $this->never() )->method( 'update_payment_method_configurations' );
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'pmc_enabled'          => 'yes',
				'testmode'             => 'yes',
				'test_publishable_key' => 'pk_test_same',
				'test_secret_key'      => 'sk_test_before_refresh',
				'test_connection_type' => 'app',
			]
		);

		$this->invoke_save_stripe_keys( 'pk_test_same', 'sk_test_refreshed', 'test', 'app' );

		$this->assertSame( 'yes', WC_Stripe_Helper::get_stripe_settings()['pmc_enabled'] );
	}

	/**
	 * Without the confirmation feature flag, a Connect OAuth enables sync and force-runs the
	 * DB-to-PMC migration, writing to Stripe. The gateway instantiation that precedes the forced
	 * run already mirrored the fetched configuration over the saved list, so the push reflects
	 * the mirrored selections.
	 */
	public function test_save_stripe_keys_migrates_to_pmc_when_confirmation_flag_off(): void {
		update_option( WC_Stripe_Feature_Flags::PMC_SYNC_CONFIRMATION_FEATURE_FLAG_NAME, 'no' );
		$this->mock_stripe_account( [ 'country' => 'US' ] );
		$this->mock_payment_method_configurations( [ 'card' ], [ 'klarna' ] );
		$this->expect_payment_method_configurations_update( [ 'card' ], [ 'klarna' ] );
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'upe_checkout_experience_accepted_payments' => [ 'card', 'klarna' ],
				'express_checkout'                          => 'no',
			]
		);

		$this->invoke_save_stripe_keys( 'pk_test_123', 'sk_test_123' );

		$this->assertSame( 'yes', WC_Stripe_Helper::get_stripe_settings()['pmc_enabled'] );
	}

	public function provide_reconnect_preferences(): array {
		$cases = [
			'missing settings stay missing'            => [ [ 'upe_checkout_experience_enabled' => 'yes' ] ],
			'previous live connection'                 => [ [ 'upe_checkout_experience_enabled' => 'yes' ], 'live' ],
			'expired credentials without account data' => [
				[
					'upe_checkout_experience_enabled' => 'yes',
					'test_secret_key'                 => 'sk_test_expired',
					'test_connection_type'            => 'app',
					'test_refresh_token'              => 'rt_test_expired',
				],
				'test',
				[],
			],
			'explicit empty and off'                   => [
				[
					'upe_checkout_experience_accepted_payments' => [],
					'express_checkout_button_locations'         => [],
					'optimized_checkout_element'                => 'no',
					'adaptive_pricing'                          => 'no',
				],
			],
			'custom selections'                        => [
				[
					'upe_checkout_experience_accepted_payments' => [ 'card', 'klarna' ],
					'express_checkout_button_locations'         => [ 'checkout' ],
					'express_checkout_button_type'              => 'donate',
					'express_checkout_button_theme'             => 'light-outline',
					'express_checkout_button_size'              => 'large',
					'optimized_checkout_element'                => 'no',
					'adaptive_pricing'                          => 'no',
				],
			],
			'saved split-wallet preferences'           => [
				[
					'upe_checkout_experience_accepted_payments' => [ 'card' ],
					'express_checkout'                          => 'yes',
					'apple_pay_enabled'                         => 'yes',
					'google_pay_enabled'                        => 'no',
					'apple_pay_button_locations'                => [ 'product' ],
					'google_pay_button_locations'               => [ 'cart', 'checkout' ],
					'express_checkout_button_locations'         => [ 'product', 'cart', 'checkout' ],
				],
			],
		];
		foreach ( [ 'missing settings stay missing', 'custom selections', 'saved split-wallet preferences' ] as $name ) {
			$cases[ 'app: ' . $name ] = [ $cases[ $name ][0], 'test', [ 'country' => 'US' ], 'app' ];
		}
		return $cases;
	}

	/**
	 * When the OAuth return URL carries an invalid nonce, the merchant must be
	 * redirected back to the settings page with an explicit error marker.
	 */
	public function test_maybe_handle_redirect_redirects_with_error_on_invalid_nonce(): void {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		set_current_screen( 'dashboard' ); // Makes is_admin() return true.

		$_GET['wcs_stripe_code']  = 'ac_123';
		$_GET['wcs_stripe_state'] = 'state_123';
		$_GET['wcs_stripe_mode']  = 'live';
		$_GET['_wpnonce']         = 'invalid-nonce';
		$_SERVER['REQUEST_URI']   = '/wp-admin/admin.php?page=wc-settings&tab=checkout&section=stripe&wcs_stripe_code=ac_123&wcs_stripe_state=state_123&wcs_stripe_mode=live&_wpnonce=invalid-nonce';

		$redirected_to      = '';
		$wp_redirect_filter = function ( string $url ) use ( &$redirected_to ) {
			$redirected_to = $url;

			// Throw to prevent exit() from being called after wp_safe_redirect().
			throw new \Exception();
		};
		add_filter( 'wp_redirect', $wp_redirect_filter );

		try {
			$this->connect->maybe_handle_redirect();
		} catch ( \Exception $e ) {
			unset( $e );
		}

		remove_filter( 'wp_redirect', $wp_redirect_filter );

		$this->assertStringContainsString( 'wc_stripe_connect_error=expired_nonce', $redirected_to );
		$this->assertStringNotContainsString( 'wcs_stripe_code', $redirected_to );
		$this->assertStringNotContainsString( 'wcs_stripe_state', $redirected_to );

		unset(
			$_GET['wcs_stripe_code'],
			$_GET['wcs_stripe_state'],
			$_GET['wcs_stripe_mode'],
			$_GET['_wpnonce']
		);
	}

	/**
	 * The OAuth return handler must report the error code on failure and, on success or on a failure
	 * that left the store connected, the account the store ends up with, along with the mode and
	 * connection type of the request.
	 *
	 * @param bool        $exchange_fails      WCC rejects the OAuth code, so no keys are saved.
	 * @param bool        $webhook_setup_fails Keys are saved, but configuring the webhook throws.
	 * @param string      $expected_event      Expected prefixed Tracks event name.
	 * @param string|null $expected_account_id Expected account_id property, or null when it must be absent.
	 * @param string|null $expected_error_code Expected error_code property, or null when it must be absent.
	 *
	 * @dataProvider provide_oauth_return_track_event_scenarios
	 */
	public function test_maybe_handle_redirect_records_account_on_tracks_event( bool $exchange_fails, bool $webhook_setup_fails, string $expected_event, ?string $expected_account_id, ?string $expected_error_code ): void {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		set_current_screen( 'dashboard' ); // Makes is_admin() return true.
		$wc_stripe       = WC_Stripe::get_instance();
		$initial_account = $wc_stripe->account;
		$this->mock_account_resolving_by_saved_keys( $webhook_setup_fails );
		$exchange_result = $exchange_fails ? new WP_Error( 'oauth_failed', 'Exchange failed' ) : $this->get_mock_oauth_test_keys();

		$this->start_capturing_tracks_events();
		$redirected_to = $this->handle_oauth_return( $exchange_result );
		$this->stop_capturing_tracks_events();

		$wc_stripe->account = $initial_account;

		// A redirect proves the real return path ran to completion before the event was captured.
		$this->assertNotSame( '', $redirected_to );
		if ( $exchange_fails || $webhook_setup_fails ) {
			$this->assertStringNotContainsString( 'wc_stripe_connected=true', $redirected_to );
		} else {
			$this->assertStringContainsString( 'wc_stripe_connected=true', $redirected_to );
		}

		$events = $this->get_captured_tracks_event_properties( $expected_event );
		$this->assertCount( 1, $events );
		$event_properties = $events[0];
		$this->assertSame( $expected_account_id, $event_properties['account_id'] ?? null );
		$this->assertSame( $expected_error_code, $event_properties['error_code'] ?? null );
		$this->assertTrue( $event_properties['is_test_mode'] );
		$this->assertSame( 'connect', $event_properties['connection_type'] );
		$this->assertSame( WC_STRIPE_VERSION, $event_properties['stripe_version'] );
	}

	/**
	 * With tracking off, the OAuth return must not look the account up. A failed key exchange
	 * is used because nothing else on that path touches the account service.
	 */
	public function test_maybe_handle_redirect_does_not_resolve_the_account_when_tracking_is_disabled(): void {
		wp_set_current_user( $this->factory->user->create( [ 'role' => 'administrator' ] ) );
		set_current_screen( 'dashboard' ); // Makes is_admin() return true.
		delete_option( 'woocommerce_allow_tracking' );

		$wc_stripe       = WC_Stripe::get_instance();
		$initial_account = $wc_stripe->account;

		$account = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_cached_account_data' ] )
			->getMock();
		$account->expects( $this->never() )->method( 'get_cached_account_data' );
		$wc_stripe->account = $account;

		$redirected_to = $this->handle_oauth_return( new WP_Error( 'oauth_failed', 'Exchange failed' ) );

		$wc_stripe->account = $initial_account;

		$this->assertNotSame( '', $redirected_to );
	}

	/**
	 * @return array
	 */
	public function provide_oauth_return_track_event_scenarios(): array {
		return [
			'connected'                           => [ false, false, 'wcadmin_wcstripe_stripe_connected', 'acct_123', null ],
			'exchange failed, nothing connected'  => [ true, false, 'wcadmin_wcstripe_stripe_connect_error', null, 'oauth_failed' ],
			'keys saved but webhook setup failed' => [ false, true, 'wcadmin_wcstripe_stripe_connect_error', 'acct_123', 'wc_stripe_webhook_error' ],
		];
	}

	/**
	 * Installs an account mock that, like the real service, resolves an account only while keys
	 * for the mode are saved, so the OAuth return can be observed taking the store from
	 * disconnected to connected.
	 *
	 * @param bool $webhook_setup_fails Whether maybe_autoconfigure_webhooks() should throw.
	 */
	private function mock_account_resolving_by_saved_keys( bool $webhook_setup_fails ): void {
		$account = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_cached_account_data', 'clear_cache' ] )
			->getMock();
		$account->method( 'get_cached_account_data' )->willReturnCallback(
			function ( $mode = null ) {
				return WC_Stripe_Helper::is_connected( $mode ) ? [
					'id'      => 'acct_123',
					'country' => 'US',
				] : [];
			}
		);
		if ( $webhook_setup_fails ) {
			$this->webhook_settings->method( 'maybe_autoconfigure_webhooks' )->willThrowException( new Exception( 'Webhook setup failed' ) );
		}

		WC_Stripe::get_instance()->account = $account;
	}

	/**
	 * @return stdClass A minimal successful WCC key-exchange result for test mode.
	 */
	private function get_mock_oauth_test_keys(): stdClass {
		$keys                 = new stdClass();
		$keys->publishableKey = 'pk_test_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$keys->secretKey      = 'sk_test_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		return $keys;
	}

	/**
	 * Runs the OAuth return handler for a test-mode connection whose WCC key exchange yields
	 * $exchange_result, and returns the URL the handler redirected to.
	 *
	 * @param stdClass|WP_Error $exchange_result What get_stripe_oauth_keys() returns.
	 * @return string
	 */
	private function handle_oauth_return( $exchange_result ): string {
		$api_mock = $this->getMockBuilder( WC_Stripe_Connect_API::class )->disableOriginalConstructor()->getMock();
		$api_mock->method( 'get_stripe_oauth_keys' )->willReturn( $exchange_result );
		$connect = new WC_Stripe_Connect( $api_mock );

		WC_Stripe_Database_Cache::set_with_mode( 'oauth_connect_state', 'state_123', HOUR_IN_SECONDS, 'test' );
		$_GET['wcs_stripe_code']  = 'ac_123';
		$_GET['wcs_stripe_state'] = 'state_123';
		$_GET['wcs_stripe_mode']  = 'test';
		$_GET['_wpnonce']         = wp_create_nonce( 'wcs_stripe_connected' );
		$_SERVER['REQUEST_URI']   = '/wp-admin/admin.php?page=wc-settings&tab=checkout&section=stripe';

		$redirected_to      = '';
		$wp_redirect_filter = function ( string $url ) use ( &$redirected_to ) {
			$redirected_to = $url;

			// Throw to prevent exit() from being called after wp_safe_redirect().
			throw new \Exception();
		};
		add_filter( 'wp_redirect', $wp_redirect_filter );

		try {
			$connect->maybe_handle_redirect();
		} catch ( \Exception $e ) {
			unset( $e );
		}

		remove_filter( 'wp_redirect', $wp_redirect_filter );
		unset( $_GET['wcs_stripe_code'], $_GET['wcs_stripe_state'], $_GET['wcs_stripe_mode'], $_GET['_wpnonce'] );

		return $redirected_to;
	}

	/**
	 * Asserts that save_stripe_keys() decommissions the webhook configured on the
	 * previously connected account before saving the new keys, clearing the stored
	 * webhook data/secret for the connected mode.
	 *
	 * @dataProvider provide_legacy_webhook_secrets
	 */
	public function test_save_stripe_keys_decommissions_previous_webhook_before_saving( $legacy_secret, $fails, $expected_secret ) {
		$previous_webhook_data = [
			'id'  => 'wh_old',
			'url' => 'https://old.example.com',
		];
		if ( null !== $legacy_secret ) {
			$previous_webhook_data['secret'] = $legacy_secret;
		}

		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'testmode'             => 'yes',
				'test_secret_key'      => 'sk_test_old_account',
				'test_publishable_key' => 'pk_test_old',
				'test_webhook_data'    => $previous_webhook_data,
				'test_webhook_secret'  => 'whsec_old',
				'pmc_enabled'          => 'yes',
			]
		);

		$expected_webhook_data           = $previous_webhook_data;
		$expected_webhook_data['secret'] = $expected_secret;
		$this->mock_stripe_account();
		$requests = $this->capture_webhook_cleanup( $fails );

		if ( $fails ) {
			$this->webhook_settings->method( 'maybe_autoconfigure_webhooks' )->willThrowException( new Exception( 'Network error' ) );
		}

		$this->invoke_save_stripe_keys( 'pk_test_123', 'sk_test_123' );
		$this->assertSame( [ [ 'wh_old', $expected_secret, 'sk_test_old_account' ] ], $requests->calls );

		$settings = WC_Stripe_Helper::get_stripe_settings();
		$this->assertSame( $fails ? $expected_webhook_data : [], $settings['test_webhook_data'] );
		$this->assertSame( $fails ? 'whsec_old' : '', $settings['test_webhook_secret'] );
		$this->assertSame( 'sk_test_123', $settings['test_secret_key'] );
	}

	public function provide_legacy_webhook_secrets() {
		return [
			'without stored key'               => [ null, false, 'sk_test_old_account' ],
			'legacy matching key'              => [ 'sk_test_old_account', false, 'sk_test_old_account' ],
			'legacy different key'             => [ 'sk_test_original_account', false, 'sk_test_original_account' ],
			'failed cleanup and configuration' => [ null, true, 'sk_test_old_account' ],
			'empty stored key'                 => [ '', false, 'sk_test_old_account' ],
			'empty key with failed cleanup'    => [ '', true, 'sk_test_old_account' ],
		];
	}

	/**
	 * New OAuth credentials must not inherit a manual signing secret or an expired
	 * webhook API key, even when the old endpoint still exists in the same account.
	 *
	 * @dataProvider provide_oauth_webhook_replacement_cases
	 */
	public function test_oauth_replaces_webhooks_for_new_credentials( string $path, bool $expired_key, string $type = 'connect' ): void {
		$mode     = 'live' === $path ? 'live' : 'test';
		$prefix   = 'test' === $mode ? 'test_' : '';
		$old_key  = 'sk_' . $mode . '_old';
		$new_key  = 'sk_' . $mode . '_new';
		$old_auth = 'Basic ' . base64_encode( $old_key . ':' );
		$new_auth = 'Basic ' . base64_encode( $new_key . ':' );
		$endpoint = [
			'id'             => 'we_old',
			'url'            => WC_Stripe_Helper::get_webhook_url(),
			'enabled_events' => WC_Stripe_Webhook_Settings::WEBHOOK_EVENTS,
			'api_version'    => WC_Stripe_API::STRIPE_API_VERSION,
			'status'         => 'enabled',
		];
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'testmode'                 => 'test' === $path ? 'yes' : 'no',
				'pmc_enabled'              => 'yes',
				$prefix . 'secret_key'     => $old_key,
				$prefix . 'webhook_secret' => 'whsec_old',
				$prefix . 'webhook_data'   => $expired_key ? [
					'id'             => 'we_old',
					'url'            => $endpoint['url'],
					'secret'         => $old_key,
					'signing_secret' => 'whsec_old',
				] : [],
			]
		);
		$this->mock_stripe_account();
		$webhook_settings                           = new WC_Stripe_Webhook_Settings( WC_Stripe_API::class );
		WC_Stripe::get_instance()->webhook_settings = $webhook_settings;
		$requests                                   = [];
		$filter                                     = static function ( $preempt, $args, $url ) use ( &$requests, $old_auth, $endpoint ) {
			if ( false === strpos( $url, WC_Stripe_API::ENDPOINT . 'webhook_endpoints' ) ) {
				return $preempt;
			}
			$requests[] = [ $args['method'], $url, $args['headers']['Authorization'] ];
			if ( $old_auth === $args['headers']['Authorization'] ) {
				$body = [ 'error' => [ 'code' => 'api_key_expired' ] ];
			} elseif ( 'POST' === $args['method'] || 'we_new' === basename( $url ) ) {
				$body = array_merge(
					$endpoint,
					[
						'id'     => 'we_new',
						'secret' => 'whsec_new',
					]
				);
			} elseif ( 'webhook_endpoints' === basename( $url ) ) {
				$body = [ 'data' => [] ];
			} else {
				$body = $endpoint;
			}
			return [
				'response' => [ 'code' => isset( $body['error'] ) ? 401 : 200 ],
				'body'     => wp_json_encode( $body ),
			];
		};
		add_filter( 'pre_http_request', $filter, 10, 3 );
		try {
			if ( 'dual-fetch' === $path ) {
				$method = new ReflectionMethod( WC_Stripe_Connect::class, 'save_oauth_test_keys_alongside_live' );
				$method->setAccessible( true );
				$method->invoke(
					$this->connect,
					(object) [
						'testPublishableKey' => 'pk_test_new',
						'testSecretKey'      => $new_key,
					]
				);
			} else {
				$this->invoke_save_stripe_keys( 'pk_' . $mode . '_new', $new_key, $mode, $type );
			}

			$settings = WC_Stripe_Helper::get_stripe_settings();
			$this->assertSame( 'we_new', $settings[ $prefix . 'webhook_data' ]['id'] ?? null );
			$this->assertSame( 'whsec_new', $settings[ $prefix . 'webhook_secret' ] );
			$this->assertArrayNotHasKey( 'secret', $settings[ $prefix . 'webhook_data' ] );
			$this->assertContains( [ 'POST', WC_Stripe_API::ENDPOINT . 'webhook_endpoints', $new_auth ], $requests );
			if ( $expired_key ) {
				$this->assertSame( [ 'GET', WC_Stripe_API::ENDPOINT . 'webhook_endpoints/we_old', $old_auth ], $requests[0] );
				$this->assertNotContains( 'DELETE', array_column( $requests, 0 ) );
			}

			WC_Stripe_Database_Cache::delete_with_mode( WC_Stripe_Webhook_Settings::WEBHOOK_STATUS_CACHE_KEY, $mode );
			$this->assertTrue( $webhook_settings->is_webhook_enabled( $mode ) );
			$this->assertSame( [ 'GET', WC_Stripe_API::ENDPOINT . 'webhook_endpoints/we_new', $new_auth ], end( $requests ) );
		} finally {
			remove_filter( 'pre_http_request', $filter, 10 );
			WC_Stripe_Database_Cache::delete_with_mode( WC_Stripe_Webhook_Settings::WEBHOOK_STATUS_CACHE_KEY, $mode );
			WC_Stripe_API::set_secret_key( '' );
		}
	}

	public function provide_oauth_webhook_replacement_cases(): array {
		return [
			'live manual setup'  => [ 'live', false ],
			'test manual setup'  => [ 'test', false ],
			'dual manual setup'  => [ 'dual-fetch', false ],
			'live expired key'   => [ 'live', true ],
			'test expired key'   => [ 'test', true ],
			'dual expired key'   => [ 'dual-fetch', true ],
			'app live reconnect' => [ 'live', true, 'app' ],
			'app test reconnect' => [ 'test', true, 'app' ],
		];
	}

	/**
	 * A failed cleanup retains credentials for retry, but verbose OAuth logs must mask them.
	 *
	 * @dataProvider provide_webhook_log_modes
	 */
	public function test_failed_webhook_cleanup_redacts_retained_key_in_verbose_log( $mode ) {
		$prefix         = 'test' === $mode ? 'test_' : '';
		$old_key        = 'sk_' . $mode . '_old_account';
		$new_key        = 'sk_' . $mode . '_new_account';
		$signing_secret = 'whsec_retained_webhook_signing_secret';
		$other_prefix   = 'test' === $mode ? '' : 'test_';
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'testmode'                     => 'test' === $mode ? 'yes' : 'no',
				$prefix . 'secret_key'         => $old_key,
				$prefix . 'webhook_data'       => [
					'id'             => 'we_old',
					'secret'         => '',
					'signing_secret' => $signing_secret,
				],
				$other_prefix . 'webhook_data' => [ 'signing_secret' => 'whsec_other_mode_signing_secret' ],
				'refresh_token'                => 'rt_live_example_refresh_token',
				'test_refresh_token'           => 'rt_test_example_refresh_token',
				'pmc_enabled'                  => 'yes',
			]
		);

		$this->mock_stripe_account();
		$requests = $this->capture_webhook_cleanup( true, $mode );
		$this->webhook_settings->method( 'maybe_autoconfigure_webhooks' )->willThrowException( new Exception( 'Network error' ) );

		$logged_options = [];
		$logger         = $this->createMock( WC_Logger::class );
		$logger->method( 'debug' )->willReturnCallback(
			function ( $message, $context ) use ( &$logged_options ) {
				if ( 1 === preg_match( '/\A[a-f0-9-]+-\d{4,} OAuth: Plugin settings updated\z/', $message ) ) {
					$logged_options[] = $context['options'];
				}
			}
		);
		$previous_logger          = WC_Stripe_Logger::$logger;
		WC_Stripe_Logger::$logger = $logger;
		add_filter( 'wc_stripe_is_verbose_debug_mode_enabled', '__return_true' );

		try {
			$this->invoke_save_stripe_keys( 'pk_' . $mode . '_new_account', $new_key, $mode );
		} finally {
			remove_filter( 'wc_stripe_is_verbose_debug_mode_enabled', '__return_true' );
			WC_Stripe_Logger::$logger = $previous_logger;
			WC_Stripe_API::set_secret_key( '' );
		}

		$settings = WC_Stripe_Helper::get_stripe_settings();
		$this->assertSame( [ [ 'we_old', $old_key, $old_key ] ], $requests->calls );
		$this->assertSame( $old_key, $settings[ $prefix . 'webhook_data' ]['secret'] );
		$this->assertCount( 1, $logged_options );
		$this->assertSame( WC_Stripe_Connect::redact_string( $old_key ), $logged_options[0][ $prefix . 'webhook_data' ]['secret'] );
		$this->assertStringNotContainsString( $old_key, wp_json_encode( $logged_options[0] ) );
		$this->assertSame( $signing_secret, $settings[ $prefix . 'webhook_data' ]['signing_secret'] );
		$this->assertSame( WC_Stripe_Connect::redact_string( $signing_secret ), $logged_options[0][ $prefix . 'webhook_data' ]['signing_secret'] );
		$this->assertSame( WC_Stripe_Connect::redact_string( 'whsec_other_mode_signing_secret' ), $logged_options[0][ $other_prefix . 'webhook_data' ]['signing_secret'] );
		foreach ( [ 'refresh_token', 'test_refresh_token' ] as $key ) {
			$this->assertSame( WC_Stripe_Connect::redact_string( $settings[ $key ] ), $logged_options[0][ $key ] );
			$this->assertStringNotContainsString( $settings[ $key ], wp_json_encode( $logged_options[0] ) );
		}
	}

	public function provide_webhook_log_modes() {
		return [
			'live' => [ 'live' ],
			'test' => [ 'test' ],
		];
	}

	/**
	 * Live onboarding must delete the old test webhook with the old test key.
	 *
	 * @dataProvider provide_cleanup_failures
	 */
	public function test_dual_fetch_decommissions_test_webhook_with_previous_key( $fails, $legacy_secret ) {
		$webhook_data = [ 'id' => 'we_old_test' ];
		if ( null !== $legacy_secret ) {
			$webhook_data['secret'] = $legacy_secret;
		}
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'testmode'          => 'no',
				'test_secret_key'   => 'sk_test_old',
				'test_webhook_data' => $webhook_data,
			]
		);
		$this->mock_stripe_account();
		$requests = $this->capture_webhook_cleanup( $fails );

		if ( $fails ) {
			$this->webhook_settings->method( 'maybe_autoconfigure_webhooks' )->willThrowException( new Exception( 'Network error' ) );
		}
		$result = (object) [
			'testPublishableKey' => 'pk_test_new',
			'testSecretKey'      => 'sk_test_new',
		];
		$method = new ReflectionMethod( WC_Stripe_Connect::class, 'save_oauth_test_keys_alongside_live' );
		$method->setAccessible( true );
		$method->invoke( $this->connect, $result );
		$this->assertSame( [ [ 'we_old_test', 'sk_test_old', 'sk_test_old' ] ], $requests->calls );
		$settings = WC_Stripe_Helper::get_stripe_settings();
		$this->assertSame( 'sk_test_new', $settings['test_secret_key'] );
		$this->assertSame(
			$fails ? [
				'id'     => 'we_old_test',
				'secret' => 'sk_test_old',
			] : [],
			$settings['test_webhook_data']
		);
		$this->assertSame( 'no', $settings['testmode'] );
	}

	public function provide_cleanup_failures() {
		return [
			'success'           => [ false, null ],
			'failure'           => [ true, null ],
			'empty key'         => [ false, '' ],
			'empty key failure' => [ true, '' ],
		];
	}

	/**
	 * On a live + connect onboarding, when the Connect server additionally returns the
	 * account's test keys (testPublishableKey/testSecretKey), save_stripe_keys() must
	 * persist them under the test_ prefix and configure the test webhook WITHOUT flipping
	 * testmode. When those fields are absent (old server / test-fetch failed), only the
	 * live environment is written and no notices are raised.
	 *
	 * @param bool $with_test_keys Whether the OAuth result carries the test key fields.
	 *
	 * @dataProvider provide_dual_fetch_cases
	 */
	public function test_save_stripe_keys_persists_test_keys_alongside_live( bool $with_test_keys ): void {
		$configured_modes  = [];
		$keys_at_configure = [];

		$account = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_cached_account_data', 'clear_cache' ] )
			->getMock();
		$account->method( 'get_cached_account_data' )->willReturn( [ 'country' => 'US' ] );
		$this->webhook_settings->method( 'maybe_autoconfigure_webhooks' )->willReturnCallback(
			function ( $mode ) use ( &$configured_modes, &$keys_at_configure ) {
				$configured_modes[]         = $mode;
				$settings                   = WC_Stripe_Helper::get_stripe_settings();
				$keys_at_configure[ $mode ] = $settings[ 'test' === $mode ? 'test_secret_key' : 'secret_key' ];
			}
		);
		WC_Stripe::get_instance()->account = $account;

		$result                 = new stdClass();
		$result->publishableKey = 'pk_live_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$result->secretKey      = 'sk_live_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		if ( $with_test_keys ) {
			$result->testPublishableKey = 'pk_test_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$result->testSecretKey      = 'sk_test_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		$method = new ReflectionMethod( WC_Stripe_Connect::class, 'save_stripe_keys' );
		$method->setAccessible( true );
		$method->invoke( $this->connect, $result, 'connect', 'live' );

		$settings = WC_Stripe_Helper::get_stripe_settings();

		// Live is always saved; testmode never flips on a live onboarding.
		$this->assertSame( 'sk_live_123', $settings['secret_key'] );
		$this->assertSame( 'no', $settings['testmode'] );
		$this->assertContains( 'live', $configured_modes );

		if ( $with_test_keys ) {
			$this->assertSame( 'sk_test_123', $settings['test_secret_key'] );
			$this->assertSame( 'pk_test_123', $settings['test_publishable_key'] );
			$this->assertSame( 'connect', $settings['test_connection_type'] );
			$this->assertContains( 'test', $configured_modes );
			// The test webhook must be created against the test account, i.e. with the
			// test secret key active — not the live key.
			$this->assertSame( 'sk_test_123', $keys_at_configure['test'] );
		} else {
			// Default gateway config injects test_secret_key with an empty string, so the
			// key exists but must not hold a real test key value.
			$this->assertEmpty( $settings['test_secret_key'] ?? '' );
			$this->assertNotContains( 'test', $configured_modes );
		}
	}

	/**
	 * @dataProvider provide_refresh_preservation_cases
	 */
	public function test_refresh_preserves_settings_and_webhooks( string $mode, ?string $legacy_key ): void {
		$prefix   = 'test' === $mode ? 'test_' : '';
		$settings = [
			'enabled'                         => 'no',
			'testmode'                        => 'test' === $mode ? 'yes' : 'no',
			'pmc_enabled'                     => 'no',
			'upe_checkout_experience_enabled' => 'no',
			'optimized_checkout_element'      => 'no',
			'adaptive_pricing'                => 'no',
			'title'                           => 'Merchant title',
			'publishable_key'                 => 'pk_live_old',
			'secret_key'                      => 'rk_live_old',
			'refresh_token'                   => 'rt_live_old',
			'connection_type'                 => 'app',
			'test_publishable_key'            => 'pk_test_old',
			'test_secret_key'                 => 'rk_test_old',
			'test_refresh_token'              => 'rt_test_old',
			'test_connection_type'            => 'app',
			'webhook_secret'                  => 'whsec_manual_live',
			'test_webhook_secret'             => 'whsec_manual_test',
			'account_id'                      => 'acct_legacy_live',
			'test_account_id'                 => 'acct_legacy_test',
		];
		foreach ( [ '', 'test_' ] as $webhook_prefix ) {
			$settings[ $webhook_prefix . 'webhook_data' ] = [
				'id'             => 'we_' . $webhook_prefix . 'existing',
				'url'            => WC_Stripe_Helper::get_webhook_url(),
				'signing_secret' => 'whsec_generated',
			];
		}
		if ( null !== $legacy_key ) {
			$settings[ $prefix . 'webhook_data' ]['secret'] = 'duplicate' === $legacy_key ? $settings[ $prefix . 'secret_key' ] : $legacy_key;
		}
		WC_Stripe::get_instance()->update_settings( $settings );
		update_option( 'wc_stripe_optimized_checkout_default_on', 'yes' );
		update_option( 'wc_stripe_' . $prefix . 'oauth_failed_attempts', 3 );
		update_option( 'wc_stripe_' . $prefix . 'oauth_last_failed_at', 123 );
		WC_Stripe_Database_Cache::set( WC_Stripe_API::INVALID_API_KEY_ERROR_COUNT_CACHE_KEY, 5 );
		WC_Stripe_API::set_secret_key( $settings[ $prefix . 'secret_key' ] );
		$this->mock_stripe_account()->expects( $this->once() )->method( 'clear_cache' );
		$this->webhook_settings->expects( $this->never() )->method( 'maybe_autoconfigure_webhooks' );

		$expected                                = $settings;
		$expected['title']                       = 'Edited during token exchange';
		$expected[ $prefix . 'publishable_key' ] = 'pk_' . $mode . '_new';
		$expected[ $prefix . 'secret_key' ]      = 'rk_' . $mode . '_new';
		$expected[ $prefix . 'refresh_token' ]   = 'rt_' . $mode . '_new';
		if ( 'duplicate' === $legacy_key ) {
			unset( $expected[ $prefix . 'webhook_data' ]['secret'] );
		}
		$api = $this->getMockBuilder( WC_Stripe_Connect_API::class )->disableOriginalConstructor()->getMock();
		$api->expects( $this->once() )->method( 'refresh_stripe_app_oauth_keys' )->with( 'rt_' . $mode . '_old', $mode )->willReturnCallback(
			static function () use ( $settings, $mode ) {
				$settings['title'] = 'Edited during token exchange';
				WC_Stripe::get_instance()->update_settings( $settings );
				return (object) [
					'publishableKey' => 'pk_' . $mode . '_new',
					'secretKey'      => 'rk_' . $mode . '_new',
					'refreshToken'   => 'rt_' . $mode . '_new',
				];
			}
		);
		$requests = [];
		$filter   = static function ( $preempt, $args, $url ) use ( &$requests ) {
			$requests[] = $url;
			return $preempt;
		};
		add_filter( 'pre_http_request', $filter, 1, 3 );
		$before = time();
		try {
			( new WC_Stripe_Connect( $api ) )->refresh_connection();
			$this->assertSame( $expected, WC_Stripe_Helper::get_stripe_settings() );
			$this->assertSame( [], $requests );
			$this->assertSame( 'rk_' . $mode . '_new', WC_Stripe_API::get_secret_key() );
			$this->assertSame( 'yes', get_option( 'wc_stripe_optimized_checkout_default_on' ) );
			$this->assertSame( 0, get_option( 'wc_stripe_' . $prefix . 'oauth_failed_attempts' ) );
			$this->assertSame( '', get_option( 'wc_stripe_' . $prefix . 'oauth_last_failed_at' ) );
			$this->assertGreaterThanOrEqual( $before, get_option( 'wc_stripe_' . $prefix . 'oauth_updated_at' ) );
			$this->assertNull( WC_Stripe_Database_Cache::get( WC_Stripe_API::INVALID_API_KEY_ERROR_COUNT_CACHE_KEY ) );
			$this->assertGreaterThanOrEqual( $before + 55 * MINUTE_IN_SECONDS, as_next_scheduled_action( 'wc_stripe_refresh_connection', [], WC_Stripe_Action_Scheduler_Service::GROUP_ID ) );
		} finally {
			remove_filter( 'pre_http_request', $filter, 1 );
			WC_Stripe_API::set_secret_key( '' );
		}
	}

	/**
	 * Successful rotation diagnostics must be opt-in and must not expose credentials.
	 *
	 * @since x.x.x
	 * @dataProvider provide_refresh_logging_cases
	 */
	public function test_refresh_logs_rotated_key_only_in_verbose_mode( string $mode, bool $verbose ): void {
		$prefix        = 'test' === $mode ? 'test_' : '';
		$old_key       = 'rk_' . $mode . '_credential_before_rotation';
		$new_key       = 'rk_' . $mode . '_new_credential_for_logging_test';
		$refresh_token = 'rt_' . $mode . '_refresh_token_for_logging_test';
		WC_Stripe::get_instance()->update_settings(
			[
				'enabled'                   => 'no',
				'logging'                   => 'yes',
				'testmode'                  => 'test' === $mode ? 'yes' : 'no',
				$prefix . 'secret_key'      => $old_key,
				$prefix . 'refresh_token'   => 'rt_old',
				$prefix . 'connection_type' => 'app',
			]
		);
		WC_Stripe_API::set_secret_key( $old_key );
		$this->mock_stripe_account();
		$api = $this->getMockBuilder( WC_Stripe_Connect_API::class )->disableOriginalConstructor()->getMock();
		$api->method( 'refresh_stripe_app_oauth_keys' )->willReturn(
			(object) [
				'publishableKey' => 'pk_' . $mode . '_new',
				'secretKey'      => $new_key,
				'refreshToken'   => $refresh_token,
			]
		);
		$logged_entries = [];
		$logger         = $this->createMock( WC_Logger::class );
		$logger->method( 'debug' )->willReturnCallback(
			static function ( $message, $context ) use ( &$logged_entries ) {
				if ( 1 === preg_match( '/\A[a-f0-9-]+-\d{4,} OAuth: Refreshed account keys\z/', $message ) ) {
					$logged_entries[] = $context;
				}
			}
		);
		$previous_logger          = WC_Stripe_Logger::$logger;
		WC_Stripe_Logger::$logger = $logger;
		$verbose_filter           = $verbose ? '__return_true' : '__return_false';
		add_filter( 'wc_stripe_is_verbose_debug_mode_enabled', $verbose_filter );
		try {
			( new WC_Stripe_Connect( $api ) )->refresh_connection();
		} finally {
			remove_filter( 'wc_stripe_is_verbose_debug_mode_enabled', $verbose_filter );
			WC_Stripe_Logger::$logger = $previous_logger;
			WC_Stripe_API::set_secret_key( '' );
		}

		$this->assertCount( $verbose ? 1 : 0, $logged_entries );
		if ( $verbose ) {
			$this->assertSame( 'rk_' . $mode . '_...g_test', $logged_entries[0]['current_stripe_api_key'] );
			$this->assertSame( $mode, $logged_entries[0]['connect_mode'] );
			$this->assertSame( 'app', $logged_entries[0]['connect_type'] );
			$logged_json = wp_json_encode( $logged_entries );
			$this->assertStringNotContainsString( $old_key, $logged_json );
			$this->assertStringNotContainsString( $new_key, $logged_json );
			$this->assertStringNotContainsString( $refresh_token, $logged_json );
		}
	}

	public function provide_refresh_logging_cases(): array {
		return [
			'live verbose' => [ 'live', true ],
			'live regular' => [ 'live', false ],
			'test verbose' => [ 'test', true ],
			'test regular' => [ 'test', false ],
		];
	}

	public function provide_refresh_preservation_cases(): array {
		$cases = [];
		foreach ( [ 'live', 'test' ] as $mode ) {
			$cases[ $mode . ' current format' ]              = [ $mode, null ];
			$cases[ $mode . ' duplicate credential' ]        = [ $mode, 'duplicate' ];
			$cases[ $mode . ' retained account credential' ] = [ $mode, 'rk_old_account' ];
		}
		return $cases;
	}

	/**
	 * @dataProvider provide_invalid_refresh_responses
	 */
	public function test_invalid_refresh_response_preserves_credentials( $response ): void {
		$settings = [
			'testmode'        => 'no',
			'publishable_key' => 'pk_live_old',
			'secret_key'      => 'rk_live_old',
			'refresh_token'   => 'rt_live_old',
			'connection_type' => 'app',
		];
		WC_Stripe::get_instance()->update_settings( $settings );
		$this->webhook_settings->expects( $this->never() )->method( 'maybe_autoconfigure_webhooks' );
		$this->mock_stripe_account()->expects( $this->never() )->method( 'clear_cache' );
		$api = $this->getMockBuilder( WC_Stripe_Connect_API::class )->disableOriginalConstructor()->getMock();
		$api->method( 'refresh_stripe_app_oauth_keys' )->willReturn( $response );
		( new WC_Stripe_Connect( $api ) )->refresh_connection();
		$this->assertSame( $settings, WC_Stripe_Helper::get_stripe_settings() );
		$this->assertSame( 1, get_option( 'wc_stripe_oauth_failed_attempts' ) );
		$this->assertTrue( as_has_scheduled_action( 'wc_stripe_refresh_connection', [], WC_Stripe_Action_Scheduler_Service::GROUP_ID ) );
	}

	public function provide_invalid_refresh_responses(): array {
		return [
			'non-object'                => [ null ],
			'missing refreshToken'      => [
				(object) [
					'publishableKey' => 'pk_new',
					'secretKey'      => 'rk_new',
				],
			],
			'empty secretKey'           => [
				(object) [
					'publishableKey' => 'pk_new',
					'secretKey'      => '',
					'refreshToken'   => 'rt_new',
				],
			],
			'non-string publishableKey' => [
				(object) [
					'publishableKey' => [],
					'secretKey'      => 'rk_new',
					'refreshToken'   => 'rt_new',
				],
			],
		];
	}

	/**
	 * @dataProvider provide_refresh_listener_cases
	 */
	public function test_refresh_skips_connection_listeners_only_during_its_settings_write( string $mode, bool $throw ): void {
		$prefix = 'test' === $mode ? 'test_' : '';
		WC_Stripe::get_instance()->update_settings(
			[
				'enabled'                   => 'no',
				'testmode'                  => 'test' === $mode ? 'yes' : 'no',
				$prefix . 'publishable_key' => 'pk_old',
				$prefix . 'secret_key'      => 'rk_old',
				$prefix . 'refresh_token'   => 'rt_old',
				$prefix . 'connection_type' => 'app',
			]
		);
		$this->mock_stripe_account();
		$api = $this->getMockBuilder( WC_Stripe_Connect_API::class )->disableOriginalConstructor()->getMock();
		$api->method( 'refresh_stripe_app_oauth_keys' )->willReturn(
			(object) [
				'publishableKey' => 'pk_new',
				'secretKey'      => 'rk_new',
				'refreshToken'   => 'rt_new',
			]
		);
		$apple_pay = $this->getMockBuilder( WC_Stripe_Apple_Pay_Registration::class )
			->onlyMethods( [ 'register_domain_if_configured' ] )->getMock();
		$apple_pay->expects( $this->once() )->method( 'register_domain_if_configured' );
		$apple_pay_callback = [ $apple_pay, 'register_domain_on_updated_settings' ];
		$sync_callback      = [ WC_Stripe_Remote_Config_Scheduler::class, 'maybe_sync_on_connection_change' ];
		$had_sync_callback  = has_action( 'update_option_woocommerce_stripe_settings', $sync_callback );
		add_action( 'update_option_woocommerce_stripe_settings', $sync_callback, 10, 2 );
		add_action( 'update_option_woocommerce_stripe_settings', $apple_pay_callback, 11, 2 );
		as_unschedule_all_actions( WC_Stripe_Remote_Config_Scheduler::SYNC_ACTION, [], WC_Stripe_Remote_Config_Scheduler::SCHEDULER_GROUP );

		$observed_writes = 0;
		$observer        = function () use ( &$observed_writes, $throw ) {
			++$observed_writes;
			$this->assertTrue( WC_Stripe_Connect::is_refreshing_connection() );
			if ( is_multisite() ) {
				switch_to_blog( get_current_blog_id() + 1 );
				try {
					$this->assertFalse( WC_Stripe_Connect::is_refreshing_connection() );
				} finally {
					restore_current_blog();
				}
			}
			if ( $throw ) {
				throw new RuntimeException( 'Settings listener failed' );
			}
		};
		add_action( 'update_option_woocommerce_stripe_settings', $observer, 20 );
		try {
			try {
				( new WC_Stripe_Connect( $api ) )->refresh_connection();
				$this->assertFalse( $throw );
			} catch ( RuntimeException $e ) {
				$this->assertTrue( $throw );
				$this->assertSame( 'Settings listener failed', $e->getMessage() );
			}
			remove_action( 'update_option_woocommerce_stripe_settings', $observer, 20 );
			$this->assertSame( 1, $observed_writes );
			$this->assertFalse( WC_Stripe_Connect::is_refreshing_connection() );
			$this->assertFalse( as_has_scheduled_action( WC_Stripe_Remote_Config_Scheduler::SYNC_ACTION, [], WC_Stripe_Remote_Config_Scheduler::SCHEDULER_GROUP ) );
			$this->assertSame( 'rk_new', WC_Stripe_API::get_secret_key() );

			$settings                           = WC_Stripe_Helper::get_stripe_settings();
			$settings[ $prefix . 'secret_key' ] = 'rk_reconnected';
			WC_Stripe::get_instance()->update_settings( $settings );
			$this->assertTrue( as_has_scheduled_action( WC_Stripe_Remote_Config_Scheduler::SYNC_ACTION, [], WC_Stripe_Remote_Config_Scheduler::SCHEDULER_GROUP ) );
		} finally {
			remove_action( 'update_option_woocommerce_stripe_settings', $observer, 20 );
			remove_action( 'update_option_woocommerce_stripe_settings', $apple_pay_callback, 11 );
			if ( false === $had_sync_callback ) {
				remove_action( 'update_option_woocommerce_stripe_settings', $sync_callback, 10 );
			}
			as_unschedule_all_actions( WC_Stripe_Remote_Config_Scheduler::SYNC_ACTION, [], WC_Stripe_Remote_Config_Scheduler::SCHEDULER_GROUP );
			WC_Stripe_API::set_secret_key( '' );
		}
	}

	public function provide_refresh_listener_cases(): array {
		return [
			'live refresh'   => [ 'live', false ],
			'test refresh'   => [ 'test', false ],
			'live exception' => [ 'live', true ],
			'test exception' => [ 'test', true ],
		];
	}

	/**
	 * A dead refresh token must stop the 55-minute refresh loop immediately
	 * and clear the account cache so the merchant is prompted to reconnect, rather than burning
	 * the full 10-attempt retry budget. A transient failure, or a failure from an older Connect Server that forwards no Stripe
	 * error code, must keep rescheduling as before.
	 *
	 * @param object|string $error_data         The `data` payload carried by the WCC WP_Error.
	 * @param bool          $expect_rescheduled  Whether the refresh should be rescheduled.
	 * @param int           $expect_clear_cache  Expected number of account cache clears.
	 *
	 * @dataProvider provide_refresh_connection_terminal_handling
	 */
	public function test_refresh_connection_stops_retrying_on_terminal_error( $error_data, bool $expect_rescheduled, int $expect_clear_cache ): void {
		// App OAuth live connection so refresh_connection() proceeds past its guard.
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'testmode'        => 'no',
				'publishable_key' => 'pk_live_123',
				'secret_key'      => 'sk_live_123',
				'connection_type' => 'app',
				'refresh_token'   => 'rt_live_123',
			]
		);
		delete_option( 'wc_stripe_oauth_failed_attempts' );
		as_unschedule_all_actions( 'wc_stripe_refresh_connection', [], WC_Stripe_Action_Scheduler_Service::GROUP_ID );

		// Mirror WC_Stripe_Connect_API::request(): the Stripe error code (when the Connect
		// Server forwards one) rides in the WP_Error's data payload.
		$error    = new WP_Error( 'wcc_server_error_response', 'Error', $error_data );
		$api_mock = $this->getMockBuilder( WC_Stripe_Connect_API::class )->disableOriginalConstructor()->getMock();
		$api_mock->method( 'refresh_stripe_app_oauth_keys' )->willReturn( $error );

		$account = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'clear_cache' ] )
			->getMock();
		$account->expects( $this->exactly( $expect_clear_cache ) )->method( 'clear_cache' );
		WC_Stripe::get_instance()->account = $account;

		$connect = new WC_Stripe_Connect( $api_mock );
		$connect->refresh_connection();

		$this->assertSame(
			$expect_rescheduled,
			(bool) as_has_scheduled_action( 'wc_stripe_refresh_connection', [], WC_Stripe_Action_Scheduler_Service::GROUP_ID )
		);
	}

	/**
	 * @return array
	 */
	public function provide_dual_fetch_cases(): array {
		return [
			'server returns test keys'        => [ true ],
			'server omits test keys (legacy)' => [ false ],
		];
	}

	/**
	 * @return array
	 */
	public function provide_refresh_connection_terminal_handling(): array {
		return [
			'terminal invalid_grant stops retrying and clears cache'  => [
				'error_data'         => (object) [ 'stripe_error_code' => 'invalid_grant' ],
				'expect_rescheduled' => false,
				'expect_clear_cache' => 1,
			],
			'transient failure from old server (no code) reschedules' => [
				'error_data'         => '',
				'expect_rescheduled' => true,
				'expect_clear_cache' => 0,
			],
		];
	}

	/**
	 * A failed reconnect must not dismiss an earlier revocation warning, even when keys were saved.
	 *
	 * @param string $type    OAuth connection type.
	 * @param string $mode    Connection mode.
	 * @param string $outcome Key exchange or setup outcome.
	 * @dataProvider provide_reconnection_revocation_warning_outcomes
	 */
	public function test_reconnection_clears_revocation_warning_only_on_success( $type, $mode, $outcome ) {
		$this->mock_stripe_account();
		if ( 'webhook_error' === $outcome ) {
			$this->webhook_settings->method( 'maybe_autoconfigure_webhooks' )->willThrowException( new Exception( 'Webhook setup failed' ) );
		}

		$keys = [
			'publishableKey' => 'pk_' . $mode . '_reconnected',
			'secretKey'      => 'sk_' . $mode . '_reconnected',
			'refreshToken'   => 'rt_' . $mode . '_reconnected',
		];
		if ( 'invalid_credentials' === $outcome ) {
			unset( $keys['secretKey'] );
		}
		$exchange_result = 'exchange_error' === $outcome ? new WP_Error( 'oauth_failed', 'Exchange failed' ) : (object) $keys;
		$api_mock        = $this->getMockBuilder( WC_Stripe_Connect_API::class )->disableOriginalConstructor()->getMock();
		$api_mock->expects( $this->once() )->method( 'get_stripe_oauth_keys' )->with( 'code_123', $type, $mode )->willReturn( $exchange_result );
		$connect = new WC_Stripe_Connect( $api_mock );

		WC_Stripe_Database_Cache::set_with_mode( 'oauth_connect_state', 'state_123', HOUR_IN_SECONDS, $mode );
		update_option( 'wc_stripe_oauth_deauthorization_failed_modes', [ 'live', 'test' ] );
		try {
			$result = $connect->connect_oauth( 'state_123', 'code_123', $type, $mode );

			$this->assertSame( 'success' !== $outcome, is_wp_error( $result ) );
			$this->assertSame( 'success' === $outcome ? false : [ 'live', 'test' ], get_option( 'wc_stripe_oauth_deauthorization_failed_modes' ) );
		} finally {
			delete_option( 'wc_stripe_oauth_deauthorization_failed_modes' );
		}
	}

	public function provide_reconnection_revocation_warning_outcomes() {
		return [
			'live Connect success'  => [ 'connect', 'live', 'success' ],
			'test Connect success'  => [ 'connect', 'test', 'success' ],
			'live App success'      => [ 'app', 'live', 'success' ],
			'test App success'      => [ 'app', 'test', 'success' ],
			'exchange failure'      => [ 'connect', 'test', 'exchange_error' ],
			'invalid credentials'   => [ 'connect', 'test', 'invalid_credentials' ],
			'webhook setup failure' => [ 'app', 'test', 'webhook_error' ],
		];
	}

	/**
	 * Automatic token refresh must not act as the merchant dismissing a revocation warning.
	 */
	public function test_automatic_refresh_preserves_revocation_warning() {
		$this->mock_stripe_account();
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'testmode'             => 'yes',
				'test_publishable_key' => 'pk_test_previous',
				'test_secret_key'      => 'sk_test_previous',
				'test_connection_type' => 'app',
				'test_refresh_token'   => 'rt_test_previous',
			]
		);
		$api_mock = $this->getMockBuilder( WC_Stripe_Connect_API::class )->disableOriginalConstructor()->getMock();
		$api_mock->expects( $this->once() )->method( 'refresh_stripe_app_oauth_keys' )->with( 'rt_test_previous', 'test' )->willReturn(
			(object) [
				'publishableKey' => 'pk_test_refreshed',
				'secretKey'      => 'sk_test_refreshed',
				'refreshToken'   => 'rt_test_refreshed',
			]
		);
		$connect = new WC_Stripe_Connect( $api_mock );
		update_option( 'wc_stripe_oauth_deauthorization_failed_modes', [ 'live', 'test' ] );
		try {
			$connect->refresh_connection();

			$this->assertSame( 'sk_test_refreshed', WC_Stripe_Helper::get_stripe_settings()['test_secret_key'] );
			$this->assertSame( [ 'live', 'test' ], get_option( 'wc_stripe_oauth_deauthorization_failed_modes' ) );
		} finally {
			delete_option( 'wc_stripe_oauth_deauthorization_failed_modes' );
		}
	}

	/**
	 * Asserts that deauthorize_oauth_connections() revokes only the Connect
	 * connection.
	 *
	 * @param array $settings         Stripe settings to store before the call.
	 * @param array $account_data     Cached account data returned for both modes.
	 * @param array $expected_calls   Expected [ account_id, secret_key ] tuples, in order.
	 * @param array $expected_results Revocation results by mode.
	 *
	 * @dataProvider provide_deauthorize_oauth_connections
	 */
	public function test_deauthorize_oauth_connections( $settings, $account_data, $expected_calls, $expected_results ) {
		$this->set_stripe_account_data( $account_data );
		WC_Stripe_Helper::update_main_stripe_settings( $settings );

		$api_mock = $this->getMockBuilder( WC_Stripe_Connect_API::class )->disableOriginalConstructor()->getMock();
		$connect  = new WC_Stripe_Connect( $api_mock );

		$calls = [];
		$api_mock->expects( $this->exactly( count( $expected_calls ) ) )
			->method( 'deauthorize_account' )
			->willReturnCallback(
				function ( $account_id, $secret_key ) use ( &$calls ) {
					$calls[] = [ $account_id, $secret_key ];
					return [ 'accountId' => $account_id ];
				}
			);

		$results = $connect->deauthorize_oauth_connections();

		$this->assertSame( $expected_calls, $calls );
		$this->assertSame( $expected_results, $results );
	}

	/**
	 * Provider for test_deauthorize_oauth_connections.
	 */
	public function provide_deauthorize_oauth_connections() {
		$both_modes = [
			'connection_type'      => 'connect',
			'secret_key'           => 'sk_live_abc',
			'test_connection_type' => 'connect',
			'test_secret_key'      => 'sk_test_abc',
		];

		return [
			'both keys in live mode revoke only live'            => [
				array_merge( $both_modes, [ 'testmode' => 'no' ] ),
				[ 'id' => 'acct_123' ],
				[ [ 'acct_123', 'sk_live_abc' ] ],
				[ 'live' => true ],
			],
			'both keys in test mode revoke only test'            => [
				array_merge( $both_modes, [ 'testmode' => 'yes' ] ),
				[ 'id' => 'acct_123' ],
				[ [ 'acct_123', 'sk_test_abc' ] ],
				[ 'test' => true ],
			],
			'live keys only in live mode'                        => [
				[
					'connection_type' => 'connect',
					'secret_key'      => 'sk_live_abc',
					'testmode'        => 'no',
				],
				[ 'id' => 'acct_123' ],
				[ [ 'acct_123', 'sk_live_abc' ] ],
				[ 'live' => true ],
			],
			'test keys only in test mode'                        => [
				[
					'test_connection_type' => 'connect',
					'test_secret_key'      => 'sk_test_abc',
					'testmode'             => 'yes',
				],
				[ 'id' => 'acct_123' ],
				[ [ 'acct_123', 'sk_test_abc' ] ],
				[ 'test' => true ],
			],
			'app connections are not revocable'                  => [
				array_merge(
					$both_modes,
					[
						'connection_type'      => 'app',
						'test_connection_type' => 'app',
					]
				),
				[ 'id' => 'acct_123' ],
				[],
				[],
			],
			'manual keys have no connection'                     => [
				[
					'secret_key'      => 'sk_live_abc',
					'test_secret_key' => 'sk_test_abc',
				],
				[ 'id' => 'acct_123' ],
				[],
				[],
			],
			'missing live key does not fall back to test'        => [
				array_merge(
					$both_modes,
					[
						'secret_key' => '',
						'testmode'   => 'no',
					]
				),
				[ 'id' => 'acct_123' ],
				[],
				[ 'live' => false ],
			],
			'missing test key does not fall back to live'        => [
				array_merge(
					$both_modes,
					[
						'test_secret_key' => '',
						'testmode'        => 'yes',
					]
				),
				[ 'id' => 'acct_123' ],
				[],
				[ 'test' => false ],
			],
			'missing live account id does not fall back to test' => [
				$both_modes,
				[],
				[],
				[ 'live' => false ],
			],
		];
	}

	public function test_deauthorize_oauth_connections_does_not_fall_back_to_test_after_live_failure() {
		$this->set_stripe_account_data( [ 'id' => 'acct_123' ] );
		WC_Stripe_Helper::update_main_stripe_settings(
			[
				'connection_type'      => 'connect',
				'secret_key'           => 'sk_live_abc',
				'test_connection_type' => 'connect',
				'test_secret_key'      => 'sk_test_abc',
			]
		);

		$api_mock = $this->getMockBuilder( WC_Stripe_Connect_API::class )->disableOriginalConstructor()->getMock();
		$api_mock->expects( $this->once() )
			->method( 'deauthorize_account' )
			->with( 'acct_123', 'sk_live_abc' )
			->willReturn( new WP_Error( 'wcc_server_error', 'Failed to deauthorize account.' ) );

		$connect = new WC_Stripe_Connect( $api_mock );
		$this->assertSame( [ 'live' => false ], $connect->deauthorize_oauth_connections() );
	}

	/**
	 * Test-key persistence must not be coupled to live-webhook success. When
	 * maybe_autoconfigure_webhooks('live') throws (e.g. Stripe rejects webhook creation on the
	 * connected account), save_stripe_keys() still surfaces the webhook WP_Error, but
	 * the dual-fetched test keys must already be persisted.
	 */
	public function test_save_stripe_keys_persists_test_keys_even_when_live_webhook_fails(): void {
		$account = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_cached_account_data', 'clear_cache' ] )
			->getMock();
		$account->method( 'get_cached_account_data' )->willReturn( [ 'country' => 'US' ] );
		$this->webhook_settings->method( 'maybe_autoconfigure_webhooks' )->willReturnCallback(
			function ( $mode ) {
				if ( 'live' === $mode ) {
					throw new Exception( 'not permitted to configure webhook endpoints on a connected account' );
				}
			}
		);
		WC_Stripe::get_instance()->account = $account;

		$result                     = new stdClass();
		$result->publishableKey     = 'pk_live_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$result->secretKey          = 'sk_live_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$result->testPublishableKey = 'pk_test_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$result->testSecretKey      = 'sk_test_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$method = new ReflectionMethod( WC_Stripe_Connect::class, 'save_stripe_keys' );
		$method->setAccessible( true );
		$return = $method->invoke( $this->connect, $result, 'connect', 'live' );

		// The live-webhook failure is still surfaced to the caller.
		$this->assertInstanceOf( WP_Error::class, $return );

		// ...but the dual-fetched test keys were persisted regardless of it.
		$settings = WC_Stripe_Helper::get_stripe_settings();
		$this->assertSame( 'sk_test_123', $settings['test_secret_key'] );
		$this->assertSame( 'pk_test_123', $settings['test_publishable_key'] );
		$this->assertSame( 'connect', $settings['test_connection_type'] );
	}

	/**
	 * The test webhook setup during dual-fetch is best-effort: when
	 * maybe_autoconfigure_webhooks('test') throws, the failure is swallowed so it cannot abort the
	 * live onboarding. The live keys, the live webhook, and the dual-fetched test keys
	 * must all still be persisted, and save_stripe_keys() must not surface a WP_Error.
	 */
	public function test_save_stripe_keys_persists_all_keys_when_only_test_webhook_fails(): void {
		$configured_modes = [];

		$account = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_cached_account_data', 'clear_cache' ] )
			->getMock();
		$account->method( 'get_cached_account_data' )->willReturn( [ 'country' => 'US' ] );
		// Only the test webhook fails; the live webhook must still be configured.
		$this->webhook_settings->method( 'maybe_autoconfigure_webhooks' )->willReturnCallback(
			function ( $mode ) use ( &$configured_modes ) {
				$configured_modes[] = $mode;
				if ( 'test' === $mode ) {
					throw new Exception( 'not permitted to configure webhook endpoints on a connected account' );
				}
			}
		);
		WC_Stripe::get_instance()->account = $account;

		$result                     = new stdClass();
		$result->publishableKey     = 'pk_live_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$result->secretKey          = 'sk_live_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$result->testPublishableKey = 'pk_test_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$result->testSecretKey      = 'sk_test_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		$method = new ReflectionMethod( WC_Stripe_Connect::class, 'save_stripe_keys' );
		$method->setAccessible( true );
		$return = $method->invoke( $this->connect, $result, 'connect', 'live' );

		$this->assertSame( [ 'test', 'live' ], $configured_modes );

		// A swallowed test-webhook failure must not surface as an error from the live flow.
		$this->assertNotInstanceOf( WP_Error::class, $return );

		$settings = WC_Stripe_Helper::get_stripe_settings();

		// Live environment is fully saved despite the test-webhook failure.
		$this->assertSame( 'sk_live_123', $settings['secret_key'] );
		$this->assertSame( 'no', $settings['testmode'] );

		// The dual-fetched test keys are persisted; the webhook failure happens after the
		// settings write, so it does not roll them back.
		$this->assertSame( 'sk_test_123', $settings['test_secret_key'] );
		$this->assertSame( 'pk_test_123', $settings['test_publishable_key'] );
		$this->assertSame( 'connect', $settings['test_connection_type'] );
	}


	private function capture_webhook_cleanup( bool $fails, string $mode = 'test' ): object {
		$requests = (object) [ 'calls' => [] ];
		add_filter(
			'pre_http_request',
			function ( $preempt, $args, $url ) use ( $requests, $fails, $mode ) {
				if ( false === strpos( $url, '/webhook_endpoints/' ) ) {
					return $preempt;
				}
				if ( 'GET' === $args['method'] ) {
					return [
						'response' => [ 'code' => 200 ],
						'body'     => wp_json_encode( [ 'url' => WC_Stripe_Helper::get_webhook_url() ] ),
					];
				}
				$requests->calls[] = [ basename( $url ), WC_Stripe_API::get_secret_key(), WC_Stripe_Helper::get_stripe_settings()[ 'test' === $mode ? 'test_secret_key' : 'secret_key' ] ];
				if ( $fails ) {
					throw new Exception( 'Network error' );
				}
				return [
					'response' => [ 'code' => 200 ],
					'body'     => wp_json_encode( [ 'deleted' => true ] ),
				];
			},
			10,
			3
		);
		return $requests;
	}

	/**
	 * Ensure that partial key returns are validated correctly.
	 *
	 * @param array  $result_fields OAuth result properties.
	 * @param string $type          Connection type ('connect' or 'app').
	 *
	 * @dataProvider provide_save_stripe_keys_invalid_credentials
	 */
	public function test_save_stripe_keys_returns_invalid_credentials_error( array $result_fields, string $type ): void {
		$wc_stripe       = WC_Stripe::get_instance();
		$initial_account = $wc_stripe->account;

		$account = $this->mock_stripe_account();
		$this->webhook_settings->expects( $this->never() )->method( 'maybe_autoconfigure_webhooks' );

		$method = new ReflectionMethod( WC_Stripe_Connect::class, 'save_stripe_keys' );
		$method->setAccessible( true );
		$return = $method->invoke( $this->connect, (object) $result_fields, $type, 'test' );

		$wc_stripe->account = $initial_account;

		$this->assertInstanceOf( WP_Error::class, $return );
		$this->assertSame( 'invalid_credentials', $return->get_error_code() );
		$this->assertSame( 'Invalid credentials received from WooCommerce Connect server', $return->get_error_message() );

		$settings = WC_Stripe_Helper::get_stripe_settings();
		$this->assertArrayNotHasKey( 'test_secret_key', $settings );
	}

	/**
	 * Data provider for {@see test_save_stripe_keys_returns_invalid_credentials_error()}.
	 *
	 * @return array
	 */
	public function provide_save_stripe_keys_invalid_credentials(): array {
		return [
			'connect, missing publishable key' => [ [ 'secretKey' => 'sk_test_123' ], 'connect' ],
			'connect, missing secret key'      => [ [ 'publishableKey' => 'pk_test_123' ], 'connect' ],
			'app, missing refresh token'       => [
				[
					'publishableKey' => 'pk_test_123',
					'secretKey'      => 'sk_test_123',
				],
				'app',
			],
		];
	}

	/**
	 * Ensure that webhook configuration failures are logged correctly.
	 *
	 * @param string $type Connection type ('connect' or 'app').
	 * @param string $mode Connection mode ('live' or 'test').
	 *
	 * @dataProvider provide_save_stripe_keys_webhook_failure_cases
	 */
	public function test_save_stripe_keys_logs_webhook_configuration_failure( string $type, string $mode ): void {
		$wc_stripe       = WC_Stripe::get_instance();
		$initial_account = $wc_stripe->account;

		$account = $this->mock_stripe_account();
		$this->webhook_settings->method( 'maybe_autoconfigure_webhooks' )->willThrowException( new Exception( 'webhook endpoint unreachable' ) );

		$logged_errors = [];
		$mock_logger   = $this->createMock( WC_Logger::class );
		$mock_logger->method( 'error' )->willReturnCallback(
			function ( $message, $context ) use ( &$logged_errors ) {
				$logged_errors[] = [ $message, $context ];
			}
		);

		$original_logger          = WC_Stripe_Logger::$logger;
		WC_Stripe_Logger::$logger = $mock_logger;

		$result                 = new stdClass();
		$result->publishableKey = 'pk_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$result->secretKey      = 'sk_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$result->refreshToken   = 'rt_123'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase

		try {
			$method = new ReflectionMethod( WC_Stripe_Connect::class, 'save_stripe_keys' );
			$method->setAccessible( true );
			$return = $method->invoke( $this->connect, $result, $type, $mode );
		} finally {
			WC_Stripe_Logger::$logger = $original_logger;
			$wc_stripe->account       = $initial_account;
		}

		$this->assertInstanceOf( WP_Error::class, $return );
		$this->assertSame( 'wc_stripe_webhook_error', $return->get_error_code() );
		$this->assertSame( 'webhook endpoint unreachable', $return->get_error_message() );

		$webhook_errors = array_values(
			array_filter(
				$logged_errors,
				function ( $entry ) {
					return 1 === preg_match( '/\A[a-f0-9-]+-\d{4,} OAuth: Failed to configure webhooks after saving keys\z/', $entry[0] );
				}
			)
		);
		$this->assertCount( 1, $webhook_errors );

		$context = $webhook_errors[0][1];
		$this->assertSame( 'webhook endpoint unreachable', $context['exception_message'] );
		$this->assertSame( $mode, $context['mode'] );
		$this->assertSame( $type, $context['connection_type'] );
	}

	/**
	 * Data provider for {@see test_save_stripe_keys_logs_webhook_configuration_failure()}.
	 *
	 * @return array
	 */
	public function provide_save_stripe_keys_webhook_failure_cases(): array {
		return [
			'connect, live' => [ 'connect', 'live' ],
			'connect, test' => [ 'connect', 'test' ],
			'app, live'     => [ 'app', 'live' ],
			'app, test'     => [ 'app', 'test' ],
		];
	}

	/**
	 * Builds a WC_Stripe_Account mock with the methods save_stripe_keys() relies on, and
	 * registers it on the plugin instance.
	 *
	 * @param array $account_data Cached account data.
	 * @return WC_Stripe_Account&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function mock_stripe_account( array $account_data = [ 'country' => 'US' ] ) {
		$account = $this->getMockBuilder( WC_Stripe_Account::class )
			->disableOriginalConstructor()
			->onlyMethods( [ 'get_cached_account_data', 'clear_cache' ] )
			->getMock();
		$account->method( 'get_cached_account_data' )->willReturn( $account_data );

		WC_Stripe::get_instance()->account = $account;

		return $account;
	}

	/**
	 * Invokes the private save_stripe_keys() with a minimal OAuth result.
	 *
	 * @param string $publishable_key The publishable key to save.
	 * @param string $secret_key      The secret key to save.
	 * @param string $mode            The mode to connect to.
	 * @param string $type            Connection type ('connect' or 'app').
	 */
	private function invoke_save_stripe_keys( $publishable_key, $secret_key, $mode = 'test', $type = 'connect' ) {
		$result                 = new stdClass();
		$result->publishableKey = $publishable_key; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		$result->secretKey      = $secret_key; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		if ( 'app' === $type ) {
			$result->refreshToken = 'rt_test_refreshed'; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
		}

		$method = new ReflectionMethod( WC_Stripe_Connect::class, 'save_stripe_keys' );
		$method->setAccessible( true );
		$method->invoke( $this->connect, $result, $type, $mode );
	}
	/**
	 * Contention must be detected before exchanging a one-use code or rotating a refresh token.
	 */
	public function test_oauth_contention_does_not_exchange_credentials(): void {
		$api = $this->createMock( WC_Stripe_Connect_API::class );
		$api->expects( $this->never() )->method( 'get_stripe_oauth_keys' );
		$api->expects( $this->never() )->method( 'refresh_stripe_app_oauth_keys' );
		$connect = new WC_Stripe_Connect( $api );
		update_option( 'wc_stripe_pmc_sync_review_lock', time() . ':resolution', false );
		try {
			$result = $connect->connect_oauth( 'state', 'code' );
			$this->assertWPError( $result );
			$this->assertSame( 'wc_stripe_settings_busy', $result->get_error_code() );
			$connect->refresh_connection();
			$this->assertNotFalse( as_next_scheduled_action( 'wc_stripe_refresh_connection', [], WC_Stripe_Action_Scheduler_Service::GROUP_ID ) );
		} finally {
			delete_option( 'wc_stripe_pmc_sync_review_lock' );
		}
	}
}
