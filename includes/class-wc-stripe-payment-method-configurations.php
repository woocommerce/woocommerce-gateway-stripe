<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class WC_Stripe_Payment_Method_Configurations
 */
class WC_Stripe_Payment_Method_Configurations {

	/**
	 * The primary configuration.
	 *
	 * @var object|null
	 */
	private static $primary_configuration = null;

	/**
	 * The test mode configuration parent ID.
	 *
	 * @var string|null
	 */
	public const TEST_MODE_CONFIGURATION_PARENT_ID = 'pmc_1LEKjBGX8lmJQndTBOzjqxSa';

	/**
	 * The live mode configuration parent ID.
	 *
	 * @var string|null
	 */
	public const LIVE_MODE_CONFIGURATION_PARENT_ID = 'pmc_1LEKjAGX8lmJQndTk2ziRchV';

	/**
	 * The payment method configuration cache key.
	 *
	 * @var string
	 */
	public const CONFIGURATION_CACHE_KEY = 'payment_method_configuration';

	/**
	 * The payment method configuration cache expiration (TTL).
	 *
	 * @var int
	 */
	public const CONFIGURATION_CACHE_EXPIRATION = 20 * MINUTE_IN_SECONDS;

	/**
	 * The payment method configuration fetch cooldown option key.
	 */
	public const FETCH_COOLDOWN_OPTION_KEY = 'wcstripe_payment_method_config_fetch_cooldown';

	/**
	 * The cache key tracking whether the latest PMC fetch failed during the active cooldown window.
	 *
	 * @since 11.3.0
	 * @version 11.3.0
	 * @var string
	 */
	public const FETCH_FAILURE_COOLDOWN_CACHE_KEY = 'payment_method_config_fetch_failure_cooldown';

	/**
	 * Option row backing the lock that serializes confirmation-flow settings writers.
	 *
	 * @var string
	 */
	private const SYNC_SETTINGS_LOCK_OPTION = 'wc_stripe_pmc_sync_review_lock';

	/**
	 * Covers both the configuration fetch and update (each allows 70 seconds), plus local saves.
	 *
	 * @var int
	 */
	private const SYNC_SETTINGS_LOCK_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Get the merchant payment method configuration in Stripe.
	 *
	 * @param bool $force_refresh Whether to force a refresh of the payment method configuration from Stripe.
	 * @return object|null
	 */
	private static function get_primary_configuration( $force_refresh = false ) {
		// Only allow fetching payment configuration once per minute.
		// Even when $force_refresh is true, we will not fetch the configuration from Stripe more than once per minute.
		$raw_cooldown   = get_option( self::FETCH_COOLDOWN_OPTION_KEY, 0 );
		$fetch_cooldown = is_numeric( $raw_cooldown ) ? (int) $raw_cooldown : 0;
		$is_in_cooldown = $fetch_cooldown > time();
		if ( ! $force_refresh || $is_in_cooldown ) {
			$cached_primary_configuration = self::get_payment_method_configuration_from_cache();
			if ( $cached_primary_configuration ) {
				self::sync_payment_methods_to_settings( $cached_primary_configuration );
				return $cached_primary_configuration;
			}

			if ( null !== WC_Stripe_Database_Cache::get( self::FETCH_FAILURE_COOLDOWN_CACHE_KEY ) ) {
				return null;
			}

			// Intentionally fall through to fetching the data from Stripe if we don't have it locally,
			// even when $force_refresh == false and/or $is_in_cooldown is true, unless a prior fetch
			// in this cooldown window failed.
			// We _need_ the payment method configuration for things to work as expected,
			// so we will fetch it if we don't have anything locally.
		}

		update_option( self::FETCH_COOLDOWN_OPTION_KEY, time() + MINUTE_IN_SECONDS );
		WC_Stripe_Database_Cache::delete( self::FETCH_FAILURE_COOLDOWN_CACHE_KEY );

		return self::get_payment_method_configuration_from_stripe();
	}

	/**
	 * Get the payment method configuration from cache.
	 *
	 * @return object|null
	 */
	private static function get_payment_method_configuration_from_cache() {
		if ( null !== self::$primary_configuration ) {
			return self::$primary_configuration;
		}

		$cached_primary_configuration = WC_Stripe_Database_Cache::get( self::CONFIGURATION_CACHE_KEY );
		if ( false === $cached_primary_configuration || null === $cached_primary_configuration ) {
			return null;
		}

		self::$primary_configuration = $cached_primary_configuration;
		return self::$primary_configuration;
	}

	/**
	 * Checks whether a payment method configuration is currently available in cache.
	 *
	 * @since 11.3.0
	 * @version 11.3.0
	 *
	 * @return bool
	 */
	public static function has_cached_configuration(): bool {
		return null !== self::get_payment_method_configuration_from_cache();
	}

	/**
	 * Clear the payment method configuration from cache.
	 *
	 * @return void
	 */
	public static function clear_payment_method_configuration_cache() {
		self::clear_in_memory_payment_method_configuration_cache();
		WC_Stripe_Database_Cache::delete( self::CONFIGURATION_CACHE_KEY );
		WC_Stripe_Database_Cache::delete( self::FETCH_FAILURE_COOLDOWN_CACHE_KEY );
	}

	/**
	 * Clear the in-memory payment method configuration cache.
	 * Used when we switch between test and live modes, as we
	 * don't need to invalidate the database cache.
	 * Most callers should call {@see clear_payment_method_configuration_cache()} instead.
	 *
	 * @since 11.1.0
	 */
	public static function clear_in_memory_payment_method_configuration_cache(): void {
		self::$primary_configuration = null;
	}

	/**
	 * Cache the payment method configuration.
	 *
	 * @param object|array $configuration The payment method configuration to set in cache.
	 */
	private static function set_payment_method_configuration_cache( $configuration ) {
		self::$primary_configuration = $configuration;
		WC_Stripe_Database_Cache::set( self::CONFIGURATION_CACHE_KEY, $configuration, self::CONFIGURATION_CACHE_EXPIRATION );
		WC_Stripe_Database_Cache::delete( self::FETCH_FAILURE_COOLDOWN_CACHE_KEY );
		self::sync_payment_methods_to_settings( $configuration );
	}

	/**
	 * Keep the fallback selections current without overwriting edits awaiting migration.
	 *
	 * @since 11.3.0
	 * @version 11.3.0
	 * @param mixed $configuration Payment method configuration returned by Stripe.
	 */
	private static function sync_payment_methods_to_settings( $configuration ): void {
		$settings = WC_Stripe_Helper::get_stripe_settings();
		if ( 'yes' !== ( $settings['pmc_enabled'] ?? '' ) || ! is_object( $configuration ) || is_wp_error( $configuration )
			|| ! empty( $configuration->error )
			|| WC_Stripe_Mode::is_live() !== ( $configuration->livemode ?? null )
			|| ! in_array( $configuration->card->display_preference->value ?? null, [ 'on', 'off' ], true ) ) {
			return;
		}

		$enabled_methods = [];
		foreach ( (array) $configuration as $id => $method ) {
			if ( 'on' === ( $method->display_preference->value ?? null ) ) {
				$enabled_methods[] = $id;
			}
		}
		$express_checkout = array_intersect( [ WC_Stripe_Payment_Methods::APPLE_PAY, WC_Stripe_Payment_Methods::GOOGLE_PAY ], $enabled_methods ) ? 'yes' : 'no';
		$enabled_methods  = array_values( array_intersect( array_keys( WC_Stripe_UPE_Payment_Gateway::UPE_AVAILABLE_METHODS ), $enabled_methods ) );
		$saved_methods    = (array) ( $settings['upe_checkout_experience_accepted_payments'] ?? [ WC_Stripe_Payment_Methods::CARD ] );
		sort( $enabled_methods );
		sort( $saved_methods );

		$wallet_settings = [];
		$apple_enabled   = 'on' === ( $configuration->apple_pay->display_preference->value ?? null );
		$google_enabled  = 'on' === ( $configuration->google_pay->display_preference->value ?? null );
		$is_split        = in_array( $settings['apple_pay_enabled'] ?? null, [ 'yes', 'no' ], true ) && in_array( $settings['google_pay_enabled'] ?? null, [ 'yes', 'no' ], true );
		if ( $is_split || $apple_enabled !== $google_enabled ) {
			$wallet_settings = [
				'apple_pay_enabled'  => $apple_enabled ? 'yes' : 'no',
				'google_pay_enabled' => $google_enabled ? 'yes' : 'no',
			];
		}

		$wallets_changed = false;
		foreach ( $wallet_settings as $key => $value ) {
			$wallets_changed = $wallets_changed || ( $settings[ $key ] ?? null ) !== $value;
		}

		if ( $enabled_methods === $saved_methods && ( $settings['express_checkout'] ?? '' ) === $express_checkout && ! $wallets_changed ) {
			return;
		}

		$settings = array_merge( $settings, $wallet_settings );
		$settings['upe_checkout_experience_accepted_payments'] = $enabled_methods;
		$settings['express_checkout']                          = $express_checkout;
		WC_Stripe_Helper::update_main_stripe_settings( $settings );
	}

	/**
	 * Get the payment method configuration from Stripe.
	 *
	 * @return object|null
	 */
	private static function get_payment_method_configuration_from_stripe() {
		$is_test_mode = WC_Stripe_Mode::is_test();

		$preselected_pmc = self::get_preselected_pmc( $is_test_mode );

		if ( null !== $preselected_pmc['pmc_id'] ) {
			if ( null !== $preselected_pmc['error'] ) {
				WC_Stripe_Logger::error(
					'Error retrieving preselected Payment Method Configuration',
					[
						'pmc_id' => $preselected_pmc['pmc_id'],
						'error'  => $preselected_pmc['error'],
					]
				);
			} elseif ( ! empty( $preselected_pmc['configuration'] ) ) {
				self::set_payment_method_configuration_cache( $preselected_pmc['configuration'] );
				return $preselected_pmc['configuration'];
			}
			// A pinned PMC is authoritative under the confirmation flow, so lookup results
			// must not fall through to a different configuration. A failed retrieval is
			// retryable after the cooldown — checkout serves the mirrored selections meanwhile —
			// while only a response that confirms the pin is unusable disables sync durably.
			if ( WC_Stripe_Feature_Flags::is_pmc_sync_confirmation_enabled() ) {
				if ( null !== $preselected_pmc['error'] ) {
					WC_Stripe_Database_Cache::set( self::FETCH_FAILURE_COOLDOWN_CACHE_KEY, true, MINUTE_IN_SECONDS );
				} else {
					self::disable_payment_method_configuration_sync();
				}
				return null;
			}
			// If the preselected Payment Method Configuration is not found, we continue with the default logic below.
		}

		$result = WC_Stripe_API::get_instance()->get_payment_method_configurations();

		// `WC_Stripe_API::get_payment_method_configurations()` returns null on invalid keys,
		// WP_Error on transport failures, and an object with `->error` set on Stripe API errors.
		// Bail without mutating pmc_enabled or the stored fallback ID when the response is failed or malformed.
		$configurations = is_object( $result ) && ! is_wp_error( $result ) && empty( $result->error )
			? ( $result->data ?? null )
			: null;

		if ( ! is_array( $configurations ) || ! self::are_all_configuration_objects( $configurations ) ) {
			WC_Stripe_Logger::error(
				'Error retrieving Payment Method Configurations',
				[
					'response'    => $result,
					'stripe_mode' => $is_test_mode ? 'test' : 'live',
				]
			);
			WC_Stripe_Database_Cache::set( self::FETCH_FAILURE_COOLDOWN_CACHE_KEY, true, MINUTE_IN_SECONDS );
			return null;
		}

		[
			'pmc'    => $pmc,
			'reason' => $reason,
		] = self::select_platform_or_fallback_pmc( $configurations );

		if ( null === $pmc ) {
			// If we can't find a usable Payment Method Configuration, disable Payment Method Configuration sync.
			WC_Stripe_Logger::error(
				'No usable Payment Method Configuration found; disabling Payment Method Configuration sync',
				[
					'reason'      => $reason,
					'stripe_mode' => $is_test_mode ? 'test' : 'live',
				]
			);
			self::disable_payment_method_configuration_sync();
			return null;
		}

		self::set_payment_method_configuration_cache( $pmc );
		return $pmc;
	}

	/**
	 * Checks whether every member of a Stripe configuration list response is an object with a configuration ID.
	 *
	 * @param array $configurations List entries returned by Stripe.
	 * @return bool
	 */
	private static function are_all_configuration_objects( array $configurations ): bool {
		foreach ( $configurations as $configuration ) {
			$configuration_id = is_object( $configuration ) ? ( $configuration->id ?? null ) : null;
			if ( ! is_string( $configuration_id ) || '' === trim( $configuration_id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Gets the merchant-selected Payment Method Configuration when the preselect filter is set.
	 *
	 * @param bool $is_test_mode Whether the site is in test mode.
	 * @return array {
	 *     @type string|null $pmc_id        The preselected Payment Method Configuration ID.
	 *     @type mixed       $configuration The retrieved Payment Method Configuration, if available.
	 *     @type mixed       $error         The normalized retrieval error, if any.
	 * }
	 */
	private static function get_preselected_pmc( bool $is_test_mode ): array {
		/**
		 * Allows merchants to specify the ID of a Payment Method Configuration to use. This makes it possible for
		 * merchants to create configurations for specific sites, e.g. when they operate sites in different countries
		 * with different local payment methods.
		 *
		 * @since 10.1.0
		 *
		 * @param string|null $preselected_pmc_id The ID of the Payment Method Configuration to use. Null by default, but a string value may be returned.
		 * @param bool        $is_test_mode       Whether the site is in test mode.
		 */
		$preselected_pmc_id = apply_filters( 'wc_stripe_preselect_payment_method_configuration', null, $is_test_mode );

		if ( ! is_string( $preselected_pmc_id ) || ! str_starts_with( $preselected_pmc_id, 'pmc_' ) ) {
			return [
				'pmc_id'        => null,
				'configuration' => null,
				'error'         => null,
			];
		}

		$response = WC_Stripe_API::retrieve( 'payment_method_configurations/' . $preselected_pmc_id );
		$error    = null;
		if ( is_wp_error( $response ) ) {
			$error = $response;
		} elseif ( is_object( $response ) && ! empty( $response->error ) ) {
			$error = $response->error;
		}

		return [
			'pmc_id'        => $preselected_pmc_id,
			'configuration' => null === $error ? $response : null,
			'error'         => $error,
		];
	}

	/**
	 * Selects a usable Payment Method Configuration from a Stripe configurations list:
	 * the platform-child PMC if present, otherwise the fallback PMC.
	 *
	 * @param array $configurations The list of payment method configurations returned from Stripe.
	 * @param bool  $persist        Whether selection may update the stored fallback-PMC bookkeeping.
	 *                              A read-only comparison must not.
	 * @return array {
	 *     @type object|null $pmc    The selected Payment Method Configuration, or null if none is usable.
	 *     @type string|null $reason The reason for the selection (or for not finding one).
	 * }
	 */
	private static function select_platform_or_fallback_pmc( array $configurations, bool $persist = true ): array {
		$is_test_mode     = WC_Stripe_Mode::is_test();
		$fallback_pmc_key = $is_test_mode ? 'woocommerce_stripe_pmc_fallback_id_test' : 'woocommerce_stripe_pmc_fallback_id_live';

		// When connecting to the WooCommerce Platform account a new payment method configuration is created for the merchant.
		// This new payment method configuration has the WooCommerce Platform payment method configuration as parent, and inherits it's default payment methods.
		foreach ( $configurations as $configuration ) {
			// The API returns data for the corresponding mode of the api keys used, so we'll get either test or live PMCs, but never both.
			if ( ( $configuration->parent ?? null ) && ( self::LIVE_MODE_CONFIGURATION_PARENT_ID === $configuration->parent || self::TEST_MODE_CONFIGURATION_PARENT_ID === $configuration->parent ) ) {
				if ( $persist ) {
					delete_option( $fallback_pmc_key );
				}
				return [
					'pmc'    => $configuration,
					'reason' => 'platform_child_used',
				];
			}
		}

		WC_Stripe_Logger::warning( 'Did not find Payment Method Configuration that inherits from the WooCommerce platform' );

		[
			'pmc'    => $fallback_pmc,
			'reason' => $fallback_reason,
		] = self::get_fallback_payment_method_configuration( $configurations, $persist );

		if ( null !== $fallback_pmc ) {
			WC_Stripe_Logger::debug(
				'Using fallback Payment Method Configuration',
				[
					'pmc_id'      => $fallback_pmc->id,
					'reason'      => $fallback_reason,
					'name'        => $fallback_pmc->name ?? null,
					'livemode'    => $fallback_pmc->livemode ?? null,
					'stripe_mode' => $is_test_mode ? 'test' : 'live',
					'option_name' => $fallback_pmc_key,
				]
			);
		}

		return [
			'pmc'    => $fallback_pmc,
			'reason' => $fallback_reason,
		];
	}

	/**
	 * Given the list of payment method configurations returned from Stripe,
	 * find the fallback Payment Method Configuration to use.
	 *
	 * @param array $payment_method_configurations The list of payment method configurations returned from Stripe.
	 * @param bool  $persist                       Whether the stored fallback-PMC bookkeeping may be updated.
	 * @return array {
	 *     @type object|null $pmc    The fallback Payment Method Configuration.
	 *     @type string      $reason The reason for using the fallback Payment Method Configuration.
	 * }
	 */
	private static function get_fallback_payment_method_configuration( array $payment_method_configurations, bool $persist = true ): array {
		$active_non_child_payment_method_configurations = array_filter(
			$payment_method_configurations,
			function ( $configuration ) {
				if ( $configuration->parent ?? null ) {
					return false;
				}
				return isset( $configuration->active ) && $configuration->active;
			}
		);

		$is_test_mode     = WC_Stripe_Mode::is_test();
		$fallback_pmc_key = $is_test_mode ? 'woocommerce_stripe_pmc_fallback_id_test' : 'woocommerce_stripe_pmc_fallback_id_live';
		$fallback_pmc_id  = get_option( $fallback_pmc_key );
		$fallback_pmc     = null;

		if ( [] === $active_non_child_payment_method_configurations ) {
			if ( $fallback_pmc_id && $persist ) {
				WC_Stripe_Logger::debug(
					'No eligible Payment Method Configurations returned from Stripe; deleting fallback ID option',
					[
						'fallback_pmc_id' => $fallback_pmc_id,
						'stripe_mode'     => $is_test_mode ? 'test' : 'live',
						'option_name'     => $fallback_pmc_key,
					]
				);
				delete_option( $fallback_pmc_key );
			}

			return [
				'pmc'    => null,
				'reason' => 'no_eligible_pmcs',
			];
		}

		if ( $fallback_pmc_id ) {
			foreach ( $active_non_child_payment_method_configurations as $configuration ) {
				if ( $configuration->id === $fallback_pmc_id ) {
					return [
						'pmc'    => $configuration,
						'reason' => 'existing_fallback_pmc_used',
					];
				}
			}

			// If we get here and don't have our fallback yet, we need to delete the fallback ID option.
			if ( $persist ) {
				WC_Stripe_Logger::debug(
					'Fallback Payment Method Configuration not returned from Stripe, deleting fallback ID option',
					[
						'fallback_pmc_id' => $fallback_pmc_id,
						'stripe_mode'     => $is_test_mode ? 'test' : 'live',
						'option_name'     => $fallback_pmc_key,
					]
				);
				delete_option( $fallback_pmc_key );
			}
			$fallback_pmc_id = null;
		}

		$fallback_reason = null;
		// If we only have one remaining PMC, it should be the fallback, so we don't need to check for default PMCs.
		if ( 1 === count( $active_non_child_payment_method_configurations ) ) {
			$fallback_pmc    = reset( $active_non_child_payment_method_configurations );
			$fallback_reason = 'only_pmc_used';
		}

		if ( ! $fallback_pmc ) {
			$default_payment_method_configurations = array_filter(
				$active_non_child_payment_method_configurations,
				function ( $configuration ) {
					return isset( $configuration->default ) && $configuration->default;
				}
			);

			if ( 1 === count( $default_payment_method_configurations ) ) {
				// Use reset() as array_filter() preserves keys.
				$fallback_pmc    = reset( $default_payment_method_configurations );
				$fallback_reason = 'only_default_pmc_used';
			}
		}

		if ( $fallback_pmc ) {
			WC_Stripe_Logger::debug(
				'Updating Payment Method Configuration fallback',
				[
					'pmc_id'      => $fallback_pmc->id,
					'reason'      => $fallback_reason,
					'name'        => $fallback_pmc->name ?? null,
					'livemode'    => $fallback_pmc->livemode ?? null,
					'stripe_mode' => $is_test_mode ? 'test' : 'live',
					'option_name' => $fallback_pmc_key,
				]
			);
			if ( $persist ) {
				update_option( $fallback_pmc_key, $fallback_pmc->id );
			}

			return [
				'pmc'    => $fallback_pmc,
				'reason' => $fallback_reason,
			];
		}

		return [
			'pmc'    => null,
			'reason' => 'no_fallback_pmc_found',
		];
	}

	/**
	 * Get the WooCommerce Platform payment method configuration id.
	 *
	 * @return string
	 */
	public static function get_parent_configuration_id() {
		return WC_Stripe_Mode::is_test() ? self::TEST_MODE_CONFIGURATION_PARENT_ID : self::LIVE_MODE_CONFIGURATION_PARENT_ID;
	}

	/**
	 * Get the current payment method configuration ID.
	 *
	 * @return string|null The payment method configuration ID when settings sync is enabled and we have a PMC. Null otherwise.
	 */
	public static function get_configuration_id(): ?string {
		if ( ! self::is_enabled() ) {
			return null;
		}

		$primary_configuration = self::get_primary_configuration();
		if ( ! self::is_enabled() || ! $primary_configuration || empty( $primary_configuration->id ) ) {
			return null;
		}

		return (string) $primary_configuration->id;
	}

	/**
	 * Get the UPE available payment method IDs.
	 *
	 * @return array
	 */
	public static function get_upe_available_payment_method_ids() {
		// Bail if the payment method configurations API is not enabled.
		if ( ! self::is_enabled() ) {
			return [];
		}

		$available_payment_method_ids          = [];
		$merchant_payment_method_configuration = self::get_primary_configuration();

		if ( $merchant_payment_method_configuration ) {
			foreach ( $merchant_payment_method_configuration as $payment_method_id => $payment_method ) {
				if ( isset( $payment_method->display_preference->value ) && isset( WC_Stripe_UPE_Payment_Gateway::UPE_AVAILABLE_METHODS[ $payment_method_id ] ) ) {
					$available_payment_method_ids[] = $payment_method_id;
				}
			}
		}

		return $available_payment_method_ids;
	}

	/**
	 * Get the enabled payment method IDs in the PMC that are not supported in the plugin.
	 *
	 * @return string[] List of payment method IDs that are enabled in the PMC but not supported in the plugin.
	 */
	public static function get_unsupported_enabled_payment_method_ids_in_pmc(): array {
		// Bail if the payment method configurations API is not enabled.
		if ( ! self::is_enabled() ) {
			return [];
		}

		$unsupported_payment_method_ids        = [];
		$merchant_payment_method_configuration = self::get_primary_configuration();

		if ( $merchant_payment_method_configuration ) {
			foreach ( (array) $merchant_payment_method_configuration as $payment_method_id => $payment_method ) {
				if ( isset( WC_Stripe_UPE_Payment_Gateway::UPE_AVAILABLE_METHODS[ $payment_method_id ] ) ) {
					continue;
				}

				if ( isset( $payment_method->display_preference->value ) && 'on' === $payment_method->display_preference->value ) {
					$unsupported_payment_method_ids[] = $payment_method_id;
				}
			}
		}

		return $unsupported_payment_method_ids;
	}

	/**
	 * Preserve combined-setting writes from older clients and rolled-back versions.
	 * A partial wallet pair cannot distinguish an intentional split from a stray default.
	 *
	 * @since x.x.x
	 * @param array $settings Settings snapshot owned by the caller.
	 * @return array<string, bool|null> Null preserves each caller's absent-option default.
	 */
	public static function get_saved_wallet_settings( array $settings ): array {
		$combined = $settings['express_checkout'] ?? null;
		$apple    = $settings['apple_pay_enabled'] ?? null;
		$google   = $settings['google_pay_enabled'] ?? null;

		if ( ! in_array( $combined, [ 'yes', 'no' ], true ) ) {
			return [
				'apple_pay'  => null,
				'google_pay' => null,
			];
		}
		if ( 'no' === $combined ) {
			return [
				'apple_pay'  => false,
				'google_pay' => false,
			];
		}
		if ( ! in_array( $apple, [ 'yes', 'no' ], true ) || ! in_array( $google, [ 'yes', 'no' ], true ) || ( 'no' === $apple && 'no' === $google ) ) {
			return [
				'apple_pay'  => true,
				'google_pay' => true,
			];
		}

		return [
			'apple_pay'  => 'yes' === $apple,
			'google_pay' => 'yes' === $google,
		];
	}

	/**
	 * Get the UPE enabled payment method IDs stored in local plugin settings.
	 *
	 * @param bool $include_express_checkout Whether to include Apple Pay and Google Pay when express checkout is enabled locally.
	 * @return array
	 */
	private static function get_saved_upe_enabled_payment_method_ids( bool $include_express_checkout = false ): array {
		$stripe_settings = WC_Stripe_Helper::get_stripe_settings();
		$saved_methods   = $stripe_settings['upe_checkout_experience_accepted_payments'] ?? null;
		// The confirmation flow honors a stored empty list as a real (mirrored) selection; the legacy behavior keeps card as a floor.
		if ( is_array( $saved_methods ) && ( ! empty( $saved_methods ) || WC_Stripe_Feature_Flags::is_pmc_sync_confirmation_enabled() ) ) {
			$enabled_methods = $saved_methods;
		} else {
			$enabled_methods = [ WC_Stripe_Payment_Methods::CARD ];
		}

		if ( $include_express_checkout ) {
			foreach ( self::get_saved_wallet_settings( $stripe_settings ) as $wallet => $enabled ) {
				if ( true === $enabled && ! in_array( $wallet, $enabled_methods, true ) ) {
					$enabled_methods[] = $wallet;
				}
			}
		}

		return $enabled_methods;
	}

	/**
	 * Get the UPE enabled payment method IDs.
	 *
	 * @param bool $force_refresh Whether to force a refresh of the payment method configuration from Stripe.
	 * @return array
	 */
	public static function get_upe_enabled_payment_method_ids( $force_refresh = false ) {
		// If the payment method configurations API is not enabled, we fallback to the enabled payment methods stored in the DB.
		if ( ! self::is_enabled() ) {
			return self::get_saved_upe_enabled_payment_method_ids();
		}

		// Migrate payment methods from DB to Stripe PMC if needed
		self::maybe_migrate_payment_methods_from_db_to_pmc();

		$merchant_payment_method_configuration = self::get_primary_configuration( $force_refresh );
		if ( ! $merchant_payment_method_configuration ) {
			// The fetch may have disabled sync, so re-read before including wallets.
			return self::get_saved_upe_enabled_payment_method_ids( self::is_enabled() );
		}

		$enabled_payment_method_ids = [];
		foreach ( $merchant_payment_method_configuration as $payment_method_id => $payment_method ) {
			if ( isset( $payment_method->display_preference->value ) && 'on' === $payment_method->display_preference->value ) {
				$enabled_payment_method_ids[] = $payment_method_id;
			}
		}

		return $enabled_payment_method_ids;
	}

	/**
	 * Update the payment method configuration.
	 *
	 * @param array $enabled_payment_method_ids
	 * @param array $available_payment_method_ids
	 * @return true|\WP_Error True on success, WP_Error on failure.
	 */
	public static function update_payment_method_configuration( $enabled_payment_method_ids, $available_payment_method_ids ) {
		$payment_method_configuration         = self::get_primary_configuration();
		$updated_payment_method_configuration = [];
		$newly_enabled_methods                = [];
		$newly_disabled_methods               = [];

		if ( ! $payment_method_configuration ) {
			WC_Stripe_Logger::error( 'No primary payment method configuration found while updating payment method configuration' );
			return new WP_Error( 'pmc_not_found', __( 'No primary payment method configuration found.', 'woocommerce-gateway-stripe' ) );
		}

		foreach ( $available_payment_method_ids as $stripe_id ) {
			$will_enable = in_array( $stripe_id, $enabled_payment_method_ids, true );

			if ( 'on' === ( $payment_method_configuration->$stripe_id->display_preference->value ?? null ) && ! $will_enable ) {
				$newly_disabled_methods[] = $stripe_id;
			}

			if ( 'off' === ( $payment_method_configuration->$stripe_id->display_preference->value ?? null ) && $will_enable ) {
				$newly_enabled_methods[] = $stripe_id;
			}

			$updated_payment_method_configuration[ $stripe_id ] = [
				'display_preference' => [
					'preference' => in_array( $stripe_id, $enabled_payment_method_ids, true ) ? 'on' : 'off',
				],
			];
		}

		$response = WC_Stripe_API::get_instance()->update_payment_method_configurations(
			$payment_method_configuration->id,
			$updated_payment_method_configuration
		);
		if ( ! empty( $response->error ) ) {
			WC_Stripe_Logger::error(
				'Unable to update Payment Method Configuration',
				[
					'pmc_id'        => $payment_method_configuration->id,
					'configuration' => $updated_payment_method_configuration,
					'response'      => $response,
				]
			);
			return new WP_Error( 'pmc_update_failed', __( 'Unable to update payment method configuration.', 'woocommerce-gateway-stripe' ) );
		}

		self::set_payment_method_configuration_cache( $response );

		self::record_payment_method_settings_event( $newly_enabled_methods, $newly_disabled_methods );

		return true;
	}

	/**
	 * Record tracks events for each payment method that was enabled or disabled.
	 *
	 * @param array $enabled_methods An array of payment method ids that were enabled.
	 * @param array $disabled_methods An array of payment method ids that were disabled.
	 *
	 * @return void
	 */
	public static function record_payment_method_settings_event( $enabled_methods, $disabled_methods ) {
		if ( ! function_exists( 'wc_admin_record_tracks_event' ) ) {
			return;
		}

		// Get the default event properties once and then re-use in the loops below.
		$default_event_properties = WC_Stripe_Tracks::get_default_event_properties();

		// Track the events for both arrays.
		array_map(
			function ( $id ) use ( $default_event_properties ) {
				wc_admin_record_tracks_event(
					'wcstripe_payment_method_settings_enabled',
					array_merge( $default_event_properties, [ 'payment_method' => $id ] )
				);
			},
			$enabled_methods
		);
		array_map(
			function ( $id ) use ( $default_event_properties ) {
				wc_admin_record_tracks_event(
					'wcstripe_payment_method_settings_disabled',
					array_merge( $default_event_properties, [ 'payment_method' => $id ] )
				);
			},
			$disabled_methods
		);
	}

	/**
	 * Check if the payment method configurations API can be used to store enabled payment methods.
	 * This requires the Stripe account to be connected to Stripe.
	 *
	 * With the sync confirmation feature flag enabled, an absent flag means the merchant has not
	 * confirmed which side wins yet, which is not a licence to sync: it reads as disabled here,
	 * matching every other reader of the setting ({@see WC_Stripe_Feature_Flags::is_oc_available()},
	 * {@see WC_Stripe_Helper}, the status report and the OCS/AP migration). Without the feature
	 * flag, the legacy rule applies: anything but an explicit 'no' allows sync, and the migration
	 * sets the flag on first use.
	 *
	 * Marked impure because the answer can change mid-request: a fetch that finds no usable
	 * configuration calls {@see self::disable_payment_method_configuration_sync()}, so callers
	 * that re-check after fetching are not re-reading a value static analysis can fold away.
	 *
	 * @phpstan-impure
	 * @return bool
	 */
	public static function is_enabled() {
		// Bail if account is not connected.
		if ( ! WC_Stripe_Helper::is_connected() ) {
			return false;
		}

		$stripe_settings = WC_Stripe_Helper::get_stripe_settings();

		if ( WC_Stripe_Feature_Flags::is_pmc_sync_confirmation_enabled() ) {
			return 'yes' === ( $stripe_settings['pmc_enabled'] ?? '' );
		}

		// If we have the pmc_enabled flag, and it is set to no, we should not use the payment method configurations API.
		// We only disable the PMC if the flag is set to no explicitly, an empty value means the migration has not been attempted yet.
		if ( isset( $stripe_settings['pmc_enabled'] ) && 'no' === $stripe_settings['pmc_enabled'] ) {
			return false;
		}

		return true;
	}

	/**
	 * Re-evaluates whether the merchant has a usable Payment Method Configuration in Stripe and
	 * updates the `pmc_enabled` setting accordingly.
	 *
	 * Fetches directly from Stripe, bypassing the configuration cache, so an explicit caller (e.g. the
	 * "Refresh account details" admin action) forces a reconciliation. On transport or Stripe API
	 * errors `pmc_enabled` is left untouched so a transient failure can't flip the merchant into the
	 * DB-only fallback path.
	 *
	 * Selection follows the same precedence as the normal fetch path: the
	 * `wc_stripe_preselect_payment_method_configuration` filter takes priority, then the
	 * platform-child PMC, then the fallback PMC.
	 *
	 * With the sync confirmation feature flag enabled, different selections require merchant
	 * review; equal selections still require fresh verification. Without the flag, finding a
	 * usable configuration resumes synchronization by running the DB-to-PMC migration.
	 *
	 * @return void
	 */
	public static function refresh_pmc_availability() {
		// Re-arm the cooldown instead of clearing it: this admin action triggers a forced settings
		// re-fetch (get_upe_enabled_payment_method_ids( true )), which would otherwise bypass the PMC
		// we cache below and make a redundant Stripe call — one that, on a transient failure, could
		// flip pmc_enabled to 'no' and undo the protection this method provides.
		update_option( self::FETCH_COOLDOWN_OPTION_KEY, time() + MINUTE_IN_SECONDS );
		WC_Stripe_Database_Cache::delete( self::FETCH_FAILURE_COOLDOWN_CACHE_KEY );

		$usable_pmc   = null;
		$is_test_mode = WC_Stripe_Mode::is_test();

		$preselected_pmc = self::get_preselected_pmc( $is_test_mode );
		if ( null !== $preselected_pmc['pmc_id'] ) {
			// A pinned PMC is authoritative during refresh, so lookup failures must not fall
			// through to a different PMC or the DB-only fallback path.
			if ( null !== $preselected_pmc['error'] || ! is_object( $preselected_pmc['configuration'] ) ) {
				WC_Stripe_Logger::warning(
					'Skipping PMC availability refresh: preselected Payment Method Configuration could not be retrieved',
					[
						'pmc_id' => $preselected_pmc['pmc_id'],
						'error'  => $preselected_pmc['error'],
					]
				);
				WC_Stripe_Database_Cache::set( self::FETCH_FAILURE_COOLDOWN_CACHE_KEY, true, MINUTE_IN_SECONDS );
				return;
			}
			$usable_pmc = $preselected_pmc['configuration'];
		}

		if ( null === $usable_pmc ) {
			$api_response = WC_Stripe_API::get_instance()->get_payment_method_configurations();

			// `WC_Stripe_API::get_payment_method_configurations()` returns null on invalid keys,
			// WP_Error on transport failures, and an object with `->error` set on Stripe API errors.
			// Bail without mutating pmc_enabled so a transient failure can't flip the merchant into
			// the DB-only fallback path.
			if ( ! is_object( $api_response ) || is_wp_error( $api_response ) || ! empty( $api_response->error ) ) {
				WC_Stripe_Logger::warning(
					'Skipping PMC availability refresh because the Stripe API call failed',
					[ 'response' => $api_response ]
				);
				WC_Stripe_Database_Cache::set( self::FETCH_FAILURE_COOLDOWN_CACHE_KEY, true, MINUTE_IN_SECONDS );
				return;
			}

			$configurations = is_array( $api_response->data ?? null ) ? $api_response->data : [];

			[ 'pmc' => $usable_pmc ] = self::select_platform_or_fallback_pmc( $configurations );
		}

		if ( ! $usable_pmc ) {
			WC_Stripe_Logger::warning(
				'No usable Payment Method Configuration found during account refresh; disabling Payment Method Configuration sync',
				[ 'stripe_mode' => $is_test_mode ? 'test' : 'live' ]
			);
			self::disable_payment_method_configuration_sync();
			return;
		}

		self::set_payment_method_configuration_cache( $usable_pmc );

		if ( WC_Stripe_Feature_Flags::is_pmc_sync_confirmation_enabled() ) {
			return;
		}

		$stripe_settings    = WC_Stripe_Helper::get_stripe_settings();
		$previous_pmc_state = $stripe_settings['pmc_enabled'] ?? '';

		if ( 'yes' === $previous_pmc_state ) {
			return;
		}

		if ( 'no' === $previous_pmc_state ) {
			// Reset the flag so the migration's is_enabled() short-circuit doesn't block it.
			// The migration will set 'yes' once it finishes.
			unset( $stripe_settings['pmc_enabled'] );
			WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );
		}

		self::maybe_migrate_payment_methods_from_db_to_pmc();
	}

	/**
	 * Migrates the payment methods from the DB option to PMC if needed.
	 *
	 * Inert when the sync confirmation feature flag is enabled: local selections are then never
	 * pushed to Stripe without the merchant confirming the comparison first
	 * ({@see self::resolve_sync_review()}).
	 *
	 * @param bool $force_migration Whether to force the migration.
	 */
	public static function maybe_migrate_payment_methods_from_db_to_pmc( $force_migration = false ) {
		if ( WC_Stripe_Feature_Flags::is_pmc_sync_confirmation_enabled() ) {
			return;
		}

		$stripe_settings = WC_Stripe_Helper::get_stripe_settings();

		// Skip if PMC is not enabled.
		if ( ! self::is_enabled() ) {
			return;
		}

		// Skip if migration already done (pmc_enabled is set) and we are not forcing the migration.
		if ( ! empty( $stripe_settings['pmc_enabled'] ) && ! $force_migration ) {
			return;
		}

		// Skip if there is no PMC available
		$merchant_payment_method_configuration = self::get_primary_configuration();
		if ( ! $merchant_payment_method_configuration ) {
			return;
		}

		$enabled_payment_methods = [];

		if ( isset( $stripe_settings['upe_checkout_experience_accepted_payments'] ) &&
				! empty( $stripe_settings['upe_checkout_experience_accepted_payments'] ) ) {
			$enabled_payment_methods = array_merge(
				$enabled_payment_methods,
				$stripe_settings['upe_checkout_experience_accepted_payments']
			);
		}

		// Add default express checkout methods to the list if express checkout is enabled
		if (
			! empty( $stripe_settings['express_checkout'] ) &&
			'yes' === $stripe_settings['express_checkout'] &&
			'yes' !== ( $stripe_settings['skip_pmc_express_checkout_defaults'] ?? 'no' )
		) {
			// Fetching the PMC can mirror Stripe over local settings; use the pre-fetch snapshot.
			foreach ( self::get_saved_wallet_settings( $stripe_settings ) as $wallet => $enabled ) {
				if ( true === $enabled ) {
					$enabled_payment_methods[] = $wallet;
				}
			}

			// If Amazon Pay should be defaulted on, and the account country and currency are supported, enable Amazon Pay.
			if ( 'yes' === get_option( 'wc_stripe_amazon_pay_default_on' ) && WC_Stripe_UPE_Payment_Method_Amazon_Pay::is_amazon_pay_available_for_account_country() && in_array( get_woocommerce_currency(), WC_Stripe_UPE_Payment_Method_Amazon_Pay::get_amazon_pay_supported_currencies(), true ) ) {
				$enabled_payment_methods[] = WC_Stripe_Payment_Methods::AMAZON_PAY;
			}
		}

		// Update the PMC if there are locally enabled payment methods
		if ( ! empty( $enabled_payment_methods ) ) {
			// Get all available payment method IDs from the configuration.
			// We explicitly disable all payment methods that are not in the enabled_payment_methods array
			$available_payment_method_ids = [];
			foreach ( $merchant_payment_method_configuration as $payment_method_id => $payment_method ) {
				if ( isset( $payment_method->display_preference ) ) {
					$available_payment_method_ids[] = $payment_method_id;
				}

				// Add all payment methods enabled in the PMC that are not enabled locally.
				if (
					! in_array( $payment_method_id, $enabled_payment_methods, true ) &&
					isset( $payment_method->display_preference->value ) && 'on' === $payment_method->display_preference->value
				) {
					$enabled_payment_methods[] = $payment_method_id;
				}
			}

			WC_Stripe_Logger::error(
				'Switching to Stripe-hosted payment method configuration',
				[
					'pmc_id'                       => $merchant_payment_method_configuration->id,
					'enabled_payment_methods'      => $enabled_payment_methods,
					'available_payment_method_ids' => $available_payment_method_ids,
				]
			);

			self::update_payment_method_configuration(
				$enabled_payment_methods,
				$available_payment_method_ids
			);
		}

		$stripe_settings = WC_Stripe::get_instance()->get_settings();

		// If there is no payment method order defined, set it to the default order
		if ( empty( $stripe_settings['stripe_upe_payment_method_order'] ) ) {
			$stripe_settings['stripe_upe_payment_method_order'] = array_keys( WC_Stripe_UPE_Payment_Gateway::UPE_AVAILABLE_METHODS );
		}

		// Mark migration as complete in stripe settings
		$stripe_settings['pmc_enabled'] = 'yes';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );
		self::sync_payment_methods_to_settings( self::get_payment_method_configuration_from_cache() );
	}

	/**
	 * Fingerprint of the connection the review was built against.
	 *
	 * @since x.x.x
	 * @version x.x.x
	 * @return string
	 */
	private static function connection_context(): string {
		$settings = WC_Stripe_Helper::get_stripe_settings();
		$prefix   = 'yes' === ( $settings['testmode'] ?? 'no' ) ? 'test_' : '';
		return hash( 'sha256', (string) wp_json_encode( [ get_current_blog_id(), $prefix, $settings[ $prefix . 'publishable_key' ] ?? '', $settings[ $prefix . 'secret_key' ] ?? '' ] ) );
	}

	/**
	 * Confirmation requires a complete configuration for the current Stripe mode.
	 *
	 * @since x.x.x
	 * @version x.x.x
	 * @param mixed $configuration Stripe response.
	 * @phpstan-assert-if-true \stdClass $configuration
	 */
	private static function is_valid_configuration( $configuration ): bool {
		return is_object( $configuration ) && ! is_wp_error( $configuration ) && empty( $configuration->error )
			&& is_string( $configuration->id ?? null ) && str_starts_with( $configuration->id, 'pmc_' )
			&& true === ( $configuration->active ?? false )
			&& ( ! WC_Stripe_Mode::is_test() ) === ( $configuration->livemode ?? null )
			&& in_array( $configuration->card->display_preference->value ?? null, [ 'on', 'off' ], true );
	}

	/**
	 * Normalizes the locally saved selections for comparison.
	 *
	 * @since x.x.x
	 * @version x.x.x
	 * @param array $settings Stripe settings array.
	 * @return array
	 */
	private static function local_selections( array $settings ): array {
		$methods = $settings['upe_checkout_experience_accepted_payments'] ?? [ WC_Stripe_Payment_Methods::CARD ];
		if ( ! is_array( $methods ) ) {
			// Checkout serves card for an invalid stored value ({@see self::get_saved_upe_enabled_payment_method_ids()}),
			// so the review must compare — and "Use WooCommerce" must write — card, not an empty selection.
			$methods = [ WC_Stripe_Payment_Methods::CARD ];
		}
		$methods = array_values( array_intersect( array_keys( WC_Stripe_UPE_Payment_Gateway::UPE_AVAILABLE_METHODS ), array_filter( $methods, 'is_string' ) ) );
		sort( $methods );
		$wallets = self::get_saved_wallet_settings( $settings );
		$default = 'yes' === ( $settings['express_checkout'] ?? 'yes' );
		$apple   = $wallets['apple_pay'] ?? $default;
		$google  = $wallets['google_pay'] ?? $default;
		return [
			'upe_checkout_experience_accepted_payments' => $methods,
			'express_checkout'                          => $apple || $google ? 'yes' : 'no',
			'apple_pay_enabled'                         => $apple ? 'yes' : 'no',
			'google_pay_enabled'                        => $google ? 'yes' : 'no',
		];
	}

	/**
	 * Normalizes a Stripe configuration's selections for comparison.
	 *
	 * @since x.x.x
	 * @version x.x.x
	 * @param object $configuration Payment method configuration returned by Stripe.
	 * @return array
	 */
	private static function configuration_selections( object $configuration ): array {
		$methods = [];
		foreach ( (array) $configuration as $id => $method ) {
			if ( 'on' === ( $method->display_preference->value ?? null ) ) {
				$methods[] = $id;
			}
		}
		return self::local_selections(
			[
				'upe_checkout_experience_accepted_payments' => $methods,
				'express_checkout'                          => array_intersect( [ 'apple_pay', 'google_pay' ], $methods ) ? 'yes' : 'no',
				'apple_pay_enabled'                         => in_array( 'apple_pay', $methods, true ) ? 'yes' : 'no',
				'google_pay_enabled'                        => in_array( 'google_pay', $methods, true ) ? 'yes' : 'no',
			]
		);
	}

	/**
	 * Bypass cached discovery without changing selection bookkeeping.
	 *
	 * @since x.x.x
	 * @version x.x.x
	 * @return \stdClass|WP_Error
	 */
	private static function retrieve_review_configuration() {
		$preselected = self::get_preselected_pmc( WC_Stripe_Mode::is_test() );
		if ( null !== $preselected['pmc_id'] ) {
			$configuration = $preselected['configuration'];
		} else {
			$response = WC_Stripe_API::get_instance()->get_payment_method_configurations();
			if ( ! is_object( $response ) || is_wp_error( $response ) || ! empty( $response->error ) || ! is_array( $response->data ?? null ) ) {
				return new WP_Error( 'pmc_unavailable', __( 'Unable to compare payment methods with Stripe. Please try again.', 'woocommerce-gateway-stripe' ), [ 'status' => 502 ] );
			}
			// An inactive platform child would win selection ahead of an active one and then fail
			// validation on every retry, so only active configurations are review candidates.
			$candidates = array_values(
				array_filter(
					$response->data,
					function ( $configuration ) {
						return is_object( $configuration ) && true === ( $configuration->active ?? false );
					}
				)
			);
			// An unconfirmed comparison must not change which fallback normal discovery uses.
			[ 'pmc' => $configuration ] = self::select_platform_or_fallback_pmc( $candidates, false );
		}
		if ( ! self::is_valid_configuration( $configuration ) ) {
			return new WP_Error( 'pmc_unavailable', __( 'No usable Stripe payment method configuration is available.', 'woocommerce-gateway-stripe' ), [ 'status' => 502 ] );
		}
		return $configuration;
	}

	/**
	 * Builds the comparison payload shown to the merchant.
	 *
	 * @since x.x.x
	 * @version x.x.x
	 * @param object $configuration Validated payment method configuration.
	 * @param array  $settings      Stripe settings array.
	 * @return array
	 */
	private static function review_data( object $configuration, array $settings ): array {
		$local       = self::local_selections( $settings );
		$stripe      = self::configuration_selections( $configuration );
		$wallets     = [
			'apple_pay'  => 'on' === ( $configuration->apple_pay->display_preference->value ?? null ),
			'google_pay' => 'on' === ( $configuration->google_pay->display_preference->value ?? null ),
		];
		$differences = [];
		foreach ( array_merge( array_keys( WC_Stripe_UPE_Payment_Gateway::UPE_AVAILABLE_METHODS ), [ 'apple_pay', 'google_pay' ] ) as $id ) {
			$is_wallet = in_array( $id, [ 'apple_pay', 'google_pay' ], true );
			$local_on  = $is_wallet ? 'yes' === $local[ $id . '_enabled' ] : in_array( $id, $local['upe_checkout_experience_accepted_payments'], true );
			$stripe_on = $is_wallet ? 'yes' === $stripe[ $id . '_enabled' ] : in_array( $id, $stripe['upe_checkout_experience_accepted_payments'], true );
			if ( $local_on === $stripe_on ) {
				continue;
			}
			$display            = $configuration->$id->display_preference ?? null;
			$differences[ $id ] = [
				'local'       => $local_on,
				'stripe'      => $stripe_on,
				'overridable' => null !== $display && false !== ( $display->overridable ?? true ),
			];
		}
		return [
			'configuration_id' => $configuration->id ?? '',
			'local'            => $local,
			'stripe'           => $stripe,
			'wallets'          => $wallets,
			'differences'      => $differences,
			'differs'          => $local !== $stripe,
			// Proves the merchant acted on the comparison they were shown; it is recomputed and
			// compared server-side, never trusted, so it needs no keyed digest. Per-method
			// `overridable` is re-checked against Stripe before each write instead of being bound
			// here, where an unrelated flip would only invalidate a review the merchant can act on.
			'revision'         => hash( 'sha256', (string) wp_json_encode( [ self::connection_context(), $configuration->id ?? '', $local, $stripe, $wallets ] ) ),
		];
	}

	/**
	 * Compare persisted local choices without adopting the remote configuration.
	 *
	 * @since x.x.x
	 * @version x.x.x
	 * @return array|WP_Error
	 */
	public static function get_sync_review() {
		try {
			$result = self::build_sync_review();
		} catch ( WC_Stripe_Exception $e ) {
			// WC_Stripe_API::request() throws on empty responses; surface a REST error, not a 500.
			WC_Stripe_Logger::error( 'Stripe transport error while building the PMC sync review', [ 'error' => $e->getMessage() ] );
			return new WP_Error( 'pmc_unavailable', __( 'Unable to compare payment methods with Stripe. Please try again.', 'woocommerce-gateway-stripe' ), [ 'status' => 502 ] );
		}
		return is_wp_error( $result ) ? $result : $result['review'];
	}

	/**
	 * Builds the comparison and keeps the configuration it was derived from, so a caller that
	 * goes on to write to Stripe does not have to fetch the same configuration a second time.
	 *
	 * @since x.x.x
	 * @version x.x.x
	 * @return array{review: array, configuration: \stdClass|null}|WP_Error
	 */
	private static function build_sync_review() {
		// Without the feature flag, synchronization resumes through the migration instead of a review.
		if ( ! WC_Stripe_Feature_Flags::is_pmc_sync_confirmation_enabled() || self::is_enabled() || ! WC_Stripe_Helper::is_connected() ) {
			return [
				'review'        => [ 'differs' => false ],
				'configuration' => null,
			];
		}
		$context       = self::connection_context();
		$configuration = self::retrieve_review_configuration();
		if ( is_wp_error( $configuration ) ) {
			return $configuration;
		}
		$settings = WC_Stripe::get_instance()->get_settings();
		if ( self::connection_context() !== $context || self::is_enabled() ) {
			return new WP_Error( 'pmc_changed', __( 'Payment settings changed. Refresh the comparison and try again.', 'woocommerce-gateway-stripe' ), [ 'status' => 409 ] );
		}
		return [
			'review'        => self::review_data( $configuration, $settings ),
			'configuration' => $configuration,
		];
	}

	/**
	 * Resolve a reviewed difference, then activate synchronization after verification.
	 *
	 * @since x.x.x
	 * @version x.x.x
	 * @param string $source Either woocommerce or stripe.
	 * @param string $revision Revision returned by get_sync_review().
	 * @param array|null $choices Final enabled states for each differing method when source is custom.
	 * @return true|WP_Error
	 */
	public static function resolve_sync_review( string $source, string $revision, ?array $choices = null ) {
		// Two concurrent resolutions can both pass the revision check and commit each other's
		// stale copy, so the fetch-write-commit sequence runs under the settings lock.
		$lock_owner = self::acquire_sync_settings_lock();
		if ( null === $lock_owner ) {
			return new WP_Error( 'pmc_changed', __( 'Payment settings changed. Refresh the comparison and try again.', 'woocommerce-gateway-stripe' ), [ 'status' => 409 ] );
		}
		try {
			return self::commit_sync_review( $source, $revision, $choices, $lock_owner );
		} catch ( WC_Stripe_Exception $e ) {
			// WC_Stripe_API::request() throws on empty responses; surface a REST error, not a 500.
			WC_Stripe_Logger::error( 'Stripe transport error while resolving the PMC sync review', [ 'error' => $e->getMessage() ] );
			return new WP_Error( 'pmc_unavailable', __( 'Unable to update payment methods with Stripe. Synchronization remains off. Please try again.', 'woocommerce-gateway-stripe' ), [ 'status' => 502 ] );
		} finally {
			self::release_sync_settings_lock( $lock_owner );
		}
	}

	/**
	 * Takes the lock that serializes confirmation-flow settings writers: a review resolution and
	 * a credential save both rewrite the whole settings option, so an interleaved pair could
	 * commit a stale copy — restoring replaced keys or enabling sync against a changed account.
	 *
	 * @since x.x.x
	 * @version x.x.x
	 * @return string|null The lock owner token, or null when another writer holds the lock.
	 */
	public static function acquire_sync_settings_lock(): ?string {
		$owner = WC_Stripe_Option_Lock::acquire( self::SYNC_SETTINGS_LOCK_OPTION, self::SYNC_SETTINGS_LOCK_TTL );
		if ( null !== $owner ) {
			// Bootstrap may have read settings before the previous writer released its lock.
			wp_cache_delete( WC_Stripe::SETTINGS_OPTION_NAME, 'options' );
			wp_cache_delete( 'alloptions', 'options' );
		}
		return $owner;
	}

	/**
	 * Releases the confirmation-flow settings lock.
	 *
	 * @since x.x.x
	 * @version x.x.x
	 * @param string $lock_owner The owner token returned by {@see self::acquire_sync_settings_lock()}.
	 */
	public static function release_sync_settings_lock( string $lock_owner ): void {
		WC_Stripe_Option_Lock::release( self::SYNC_SETTINGS_LOCK_OPTION, $lock_owner );
	}

	/**
	 * Coordinate settings writers before they read settings or exchange credentials.
	 *
	 * @since x.x.x
	 * @template T
	 * @param callable(): T $write Settings operation.
	 * @return T|WP_Error
	 */
	public static function with_sync_settings_lock( callable $write ) {
		if ( ! WC_Stripe_Feature_Flags::is_pmc_sync_confirmation_enabled() ) {
			return $write();
		}
		$owner = self::acquire_sync_settings_lock();
		if ( null === $owner ) {
			return new WP_Error( 'wc_stripe_settings_busy', __( 'Another payment settings update is in progress. Please try again.', 'woocommerce-gateway-stripe' ), [ 'status' => 409 ] );
		}
		try {
			return $write();
		} finally {
			self::release_sync_settings_lock( $owner );
		}
	}

	/**
	 * A stalled request must not write after another request reclaimed its lease.
	 *
	 * @since x.x.x
	 * @param string $owner Lock owner.
	 * @param int    $remaining Seconds reserved for the next operation.
	 * @return bool
	 */
	private static function owns_sync_settings_lock( string $owner, int $remaining = 0 ): bool {
		// Bypass this request's option cache to observe another writer's takeover.
		wp_cache_delete( self::SYNC_SETTINGS_LOCK_OPTION, 'options' );
		return get_option( self::SYNC_SETTINGS_LOCK_OPTION ) === $owner
			&& time() - (int) strtok( $owner, ':' ) + $remaining < self::SYNC_SETTINGS_LOCK_TTL;
	}

	/**
	 * Builds the review, applies the chosen side, and verifies before enabling synchronization.
	 *
	 * @since x.x.x
	 * @version x.x.x
	 * @param string $source Either woocommerce or stripe.
	 * @param string $revision Revision returned by get_sync_review().
	 * @param array|null $choices Final enabled states for each differing method when source is custom.
	 * @param string $lock_owner Lock owner.
	 * @return true|WP_Error
	 */
	private static function commit_sync_review( string $source, string $revision, ?array $choices, string $lock_owner ) {
		$result = self::build_sync_review();
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$review        = $result['review'];
		$configuration = $result['configuration'];
		if ( null === $configuration || ! in_array( $source, [ 'woocommerce', 'stripe', 'custom' ], true ) || empty( $review['revision'] ) || ! hash_equals( $review['revision'], $revision ) ) {
			return new WP_Error( 'pmc_changed', __( 'Payment settings changed. Refresh the comparison and try again.', 'woocommerce-gateway-stripe' ), [ 'status' => 409 ] );
		}
		$context  = self::connection_context();
		$expected = $review[ 'woocommerce' === $source ? 'local' : 'stripe' ];
		if ( 'custom' === $source ) {
			if ( null === $choices || array_diff_key( $review['differences'], $choices ) || array_diff_key( $choices, $review['differences'] ) || count( array_filter( $choices, 'is_bool' ) ) !== count( $choices ) ) {
				return new WP_Error( 'pmc_invalid_choices', __( 'Choose an enabled or disabled state for every differing payment method.', 'woocommerce-gateway-stripe' ), [ 'status' => 400 ] );
			}
			foreach ( $choices as $id => $enabled ) {
				if ( in_array( $id, [ 'apple_pay', 'google_pay' ], true ) ) {
					$expected[ $id . '_enabled' ] = $enabled ? 'yes' : 'no';
				} else {
					$methods = array_values( array_diff( $expected['upe_checkout_experience_accepted_payments'], [ $id ] ) );
					if ( $enabled ) {
						$methods[] = $id;
					}
					sort( $methods );
					$expected['upe_checkout_experience_accepted_payments'] = $methods;
				}
			}
			$expected['express_checkout'] = 'yes' === $expected['apple_pay_enabled'] || 'yes' === $expected['google_pay_enabled'] ? 'yes' : 'no';
		}
		if ( 'woocommerce' === $source || 'custom' === $source ) {
			$enabled = $expected['upe_checkout_experience_accepted_payments'];
			foreach ( [ 'apple_pay', 'google_pay' ] as $wallet ) {
				if ( 'yes' === $expected[ $wallet . '_enabled' ] ) {
					$enabled[] = $wallet;
				}
			}
			$payload = [];
			foreach ( array_merge( array_keys( WC_Stripe_UPE_Payment_Gateway::UPE_AVAILABLE_METHODS ), [ 'apple_pay', 'google_pay' ] ) as $id ) {
				$preference = in_array( $id, $enabled, true ) ? 'on' : 'off';
				$display    = $configuration->$id->display_preference ?? null;
				if ( ( $display->value ?? 'off' ) === $preference ) {
					continue;
				}
				if ( null === $display || false === ( $display->overridable ?? true ) ) {
					if ( ( $display->value ?? 'off' ) !== $preference ) {
						/* translators: %s: payment method ID. */
						return new WP_Error( 'pmc_method_unavailable', sprintf( __( 'Stripe cannot apply the WooCommerce selection for %s. Change that selection or use Stripe’s settings.', 'woocommerce-gateway-stripe' ), $id ), [ 'status' => 409 ] );
					}
					continue;
				}
				$payload[ $id ] = [ 'display_preference' => [ 'preference' => $preference ] ];
			}
			if ( $payload ) {
				if ( ! self::owns_sync_settings_lock( $lock_owner, 80 ) ) {
					return new WP_Error( 'pmc_changed', __( 'Payment settings changed. Refresh the comparison and try again.', 'woocommerce-gateway-stripe' ), [ 'status' => 409 ] );
				}
				$configuration = WC_Stripe_API::get_instance()->update_payment_method_configurations( $configuration->id, $payload );
			}
		}
		$rejected = [];
		foreach ( $payload ?? [] as $id => $preference ) {
			if ( ( $configuration->$id->display_preference->value ?? null ) !== $preference['display_preference']['preference'] ) {
				$rejected[] = $id;
			}
		}
		if ( $rejected || ! self::is_valid_configuration( $configuration ) || $review['configuration_id'] !== $configuration->id || self::configuration_selections( $configuration ) !== $expected ) {
			return new WP_Error( 'pmc_verification_failed', __( 'Stripe could not apply all selected payment methods. Synchronization remains off. Refresh the comparison or use Stripe’s settings.', 'woocommerce-gateway-stripe' ) . ( $rejected ? ' ' . implode( ', ', $rejected ) : '' ), [ 'status' => 502 ] );
		}
		$settings = WC_Stripe::get_instance()->get_settings();
		if ( ! self::owns_sync_settings_lock( $lock_owner ) || self::connection_context() !== $context || self::local_selections( $settings ) !== $review['local'] || self::is_enabled() ) {
			return new WP_Error( 'pmc_changed', __( 'Payment settings changed. Refresh the comparison and try again.', 'woocommerce-gateway-stripe' ), [ 'status' => 409 ] );
		}
		// The merged array always differs here (pmc_enabled flips to 'yes'), so a false return is
		// a genuine persistence failure, not update_option()'s unchanged-value short-circuit.
		if ( ! WC_Stripe::get_instance()->update_settings( array_merge( $settings, $expected, [ 'pmc_enabled' => 'yes' ] ) ) ) {
			return new WP_Error( 'pmc_save_failed', __( 'The selection could not be saved. Refresh the comparison and try again; Stripe may already reflect your choice.', 'woocommerce-gateway-stripe' ), [ 'status' => 502 ] );
		}
		self::set_payment_method_configuration_cache( $configuration );
		update_option( self::FETCH_COOLDOWN_OPTION_KEY, time() + MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Disables the payment method configuration sync by setting pmc_enabled to 'no' in the Stripe settings.
	 * This is called when no Payment Method Configuration is found that inherits from the WooCommerce Platform.
	 */
	private static function disable_payment_method_configuration_sync() {
		$stripe_settings                = WC_Stripe_Helper::get_stripe_settings();
		$stripe_settings['pmc_enabled'] = 'no';
		WC_Stripe_Helper::update_main_stripe_settings( $stripe_settings );
		WC_Stripe_Database_Cache::delete( self::FETCH_FAILURE_COOLDOWN_CACHE_KEY );
	}
}
