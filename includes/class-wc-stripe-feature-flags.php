<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WC_Stripe_Feature_Flags {
	public const UPE_CHECKOUT_FEATURE_ATTRIBUTE_NAME = 'upe_checkout_experience_enabled';

	/**
	 * Feature flag for Amazon Pay.
	 *
	 * @var string
	 * @deprecated This feature flag will be removed in version 10.5.0. Amazon Pay is permanently enabled as of version 10.4.0.
	 */
	public const AMAZON_PAY_FEATURE_FLAG_NAME = '_wcstripe_feature_amazon_pay';

	/**
	 * Feature flag for Stripe Checkout Sessions.
	 *
	 * @var string
	 * @since 10.4.0
	 *
	 * @deprecated This feature flag will be removed in version 10.8.0. Stripe Checkout Sessions is available as of version 10.6.0.
	 */
	public const CHECKOUT_SESSIONS_FEATURE_FLAG_NAME = '_wcstripe_feature_stripe_checkout_sessions';

	/**
	 * Feature flag for Agentic Commerce.
	 *
	 * @var string
	 * @since 10.5.0
	 */
	public const AGENTIC_COMMERCE_FEATURE_FLAG_NAME = '_wcstripe_feature_agentic_commerce';

	/**
	 * Feature flag for expanding Optimized Checkout Suite in legacy checkout.
	 *
	 * @var string
	 * @since 10.6.0
	 */
	protected const EXPAND_OPTIMIZED_CHECKOUT_IN_LEGACY_CHECKOUT_FEATURE_FLAG_NAME = '_wcstripe_feature_expand_ocs_legacy_checkout';

	/**
	 * Feature flag for the WordPress Abilities API integration.
	 *
	 * @var string
	 * @since 10.8.0
	 */
	public const ABILITIES_FEATURE_FLAG_NAME = '_wcstripe_feature_abilities';

	/**
	 * Feature flag for checking pending Stripe orders against Stripe when their webhooks don't arrive.
	 *
	 * On by default on purpose: the checks are a safety net for missed webhooks, so every store should get
	 * them without opting in. The flag lets a patch release turn them off quickly if they cause problems.
	 *
	 * @var string
	 * @since 11.3.0
	 */
	public const ORDER_RECONCILIATION_FEATURE_FLAG_NAME = '_wcstripe_feature_order_reconciliation';

	/**
	 * Feature flag for tracking Stripe events and processing the ones Stripe failed to deliver.
	 *
	 * @var string
	 * @since 11.3.0
	 */
	public const EVENT_RECONCILIATION_FEATURE_FLAG_NAME = '_wcstripe_feature_event_reconciliation';

	/**
	 * Feature flag for the Payment Method Configuration sync confirmation flow.
	 *
	 * Off by default: the legacy behavior (synchronization resumes by migrating local selections
	 * to Stripe without confirmation) is kept until this flag is enabled explicitly. When enabled,
	 * fresh installs adopt the account's configuration on first connection without writing to
	 * Stripe, and existing stores keep their saved selections until the merchant confirms the
	 * comparison.
	 *
	 * @var string
	 * @since x.x.x
	 */
	public const PMC_SYNC_CONFIRMATION_FEATURE_FLAG_NAME = '_wcstripe_feature_pmc_sync_confirmation';

	/**
	 * Map of feature flag option names => their default "yes"/"no" value.
	 * This single source of truth makes it easier to maintain our dev tools.
	 *
	 * @var array
	 */
	protected static $feature_flags = [
		'_wcstripe_feature_upe'                                              => 'yes',
		self::AMAZON_PAY_FEATURE_FLAG_NAME                                   => 'no',
		self::CHECKOUT_SESSIONS_FEATURE_FLAG_NAME                            => 'no',
		self::AGENTIC_COMMERCE_FEATURE_FLAG_NAME                             => 'no',
		self::EXPAND_OPTIMIZED_CHECKOUT_IN_LEGACY_CHECKOUT_FEATURE_FLAG_NAME => 'no',
		self::ABILITIES_FEATURE_FLAG_NAME                                    => 'no',
		self::ORDER_RECONCILIATION_FEATURE_FLAG_NAME                         => 'yes', // On by default on purpose, see the constant.
		self::EVENT_RECONCILIATION_FEATURE_FLAG_NAME                         => 'no',
		self::PMC_SYNC_CONFIRMATION_FEATURE_FLAG_NAME                        => 'no',
	];

	/**
	 * Retrieve all defined feature flags with their default values.
	 * Note: This method is intended for use in the dev tools.
	 *
	 * @return array
	 */
	public static function get_all_feature_flags_with_defaults() {
		return self::$feature_flags;
	}

	/**
	 * Retrieve the default value for a specific feature flag.
	 *
	 * @param string $flag
	 * @return string
	 */
	public static function get_option_with_default( $flag ) {
		$default = isset( self::$feature_flags[ $flag ] ) ? self::$feature_flags[ $flag ] : 'no';
		return get_option( $flag, $default );
	}

	/**
	 * Feature flag to control Amazon Pay feature availability.
	 *
	 * @return bool
	 * @deprecated 10.9.0 Amazon Pay is permanently enabled as of version 10.4.0.
	 */
	public static function is_amazon_pay_available() {
		wc_deprecated_function( __METHOD__, '10.9.0' );
		return true;
	}

	/**
	 * Feature flag to control the availability of Stripe Checkout Sessions.
	 *
	 * @deprecated 10.9.0 Stripe Checkout Sessions is permanently available as of version 10.6.0. This method will be removed in a future release.
	 * @return bool
	 * @since 10.4.0
	 */
	public static function is_checkout_sessions_available() {
		wc_deprecated_function( __METHOD__, '10.9.0', 'WC_Stripe_Helper::is_checkout_sessions_available()' );
		return WC_Stripe_Helper::is_checkout_sessions_available();
	}

	/**
	 * Checks whether Stripe ECE (Express Checkout Element) feature flag is enabled.
	 * Express checkout buttons are rendered with either ECE or PRB depending on this feature flag.
	 *
	 * @return bool
	 *
	 * @deprecated 10.0.0 ECE is always enabled. This method will be removed in a future release.
	 */
	public static function is_stripe_ece_enabled() {
		return true;
	}

	/**
	 * Checks whether UPE "preview" feature flag is enabled.
	 * This allows the merchant to enable/disable UPE checkout.
	 *
	 * @return bool
	 *
	 * @deprecated 10.1.0 UPE is always enabled. This method will be removed in a future release.
	 */
	public static function is_upe_preview_enabled() {
		return true;
	}

	/**
	 * Checks whether UPE is enabled.
	 *
	 * @return bool
	 *
	 * @deprecated 10.0.0 UPE is always enabled. This method will be removed in a future release.
	 */
	public static function is_upe_checkout_enabled() {
		return true;
	}

	/**
	 * Whether the Optimized Checkout Suite should be expanded in legacy checkout.
	 *
	 * @return bool True if the Optimized Checkout Suite should be expanded in legacy checkout, false otherwise.
	 * @since 10.6.0
	 */
	public static function should_expand_ocs_in_legacy_checkout(): bool {
		if ( ! self::is_oc_offered() ) {
			return false;
		}

		// Check if Optimized Checkout Suite is enabled.
		$stripe_settings = WC_Stripe_Helper::get_stripe_settings();
		if ( 'yes' !== ( $stripe_settings['optimized_checkout_element'] ?? 'no' ) ) {
			return false;
		}

		$feature_flag_enabled = 'yes' === self::get_option_with_default( self::EXPAND_OPTIMIZED_CHECKOUT_IN_LEGACY_CHECKOUT_FEATURE_FLAG_NAME );

		/**
		 * Filter to control whether the Optimized Checkout Suite should be expanded in the legacy checkout.
		 *
		 * @since 10.6.0
		 * @param bool $always_expand_ocs_in_legacy_checkout Whether the Optimized Checkout Suite should be expanded in the legacy checkout.
		 */
		return (bool) apply_filters( 'wc_stripe_expand_ocs_in_legacy_checkout', $feature_flag_enabled );
	}

	/**
	 * Whether the Optimized Checkout (OC) feature is available for this merchant.
	 *
	 * Reflects the local feature-flag/checks only. Deliberately does
	 * NOT consult remote-config. Returning false here means the feature is hidden
	 * entirely.
	 *
	 * @return bool
	 */
	public static function is_oc_available() {
		$stripe_settings = WC_Stripe_Helper::get_stripe_settings();
		$pmc_enabled     = $stripe_settings['pmc_enabled'] ?? 'no';

		if ( 'yes' !== $pmc_enabled ) {
			return false;
		}

		/**
		 * Filter to control the availability of the Optimized Checkout feature.
		 *
		 * @since 9.6.0
		 * @deprecated This filter will be removed in version 9.9.0. No replacement will be provided as the Optimized Checkout feature will be permanently enabled.
		 * @param bool   $default_value  The default value for the feature flag.
		 * @param string $default_pmc    The default value of the 'pmc_enabled' setting passed to the filter.
		 * @param string $pmc_enabled    The actual value of the 'pmc_enabled' setting.
		 */
		return (bool) apply_filters(
			'wc_stripe_is_optimized_checkout_available',
			true,
			'yes',
			$pmc_enabled
		);
	}

	/**
	 * Whether the OC feature is currently offered to shoppers / operational at runtime.
	 *
	 * False when {@see self::is_oc_available()} is false, OR when a high-severity
	 * issue warrants disabling Optimized Checkout remotely. When this returns false
	 * but `is_oc_available()` returns true, the feature has been remotely disabled.
	 *
	 * Use for: customer-facing checkout rendering, payment-method registration,
	 * runtime path gating. Do NOT use for admin settings UI rendering - use
	 * `is_oc_available()` so remotely-disabled features still show their settings
	 * section in a disabled state.
	 */
	public static function is_oc_offered(): bool {
		if ( ! self::is_oc_available() ) {
			return false;
		}

		return (bool) WC_Stripe_Remote_Config::get_instance()->resolve( 'optimized_checkout', true );
	}

	/**
	 * Whether the WordPress Abilities API integration is enabled.
	 *
	 * Default-off during rollout. Merchants, integrators, and developers
	 * can opt in via the `wc_stripe_abilities_enabled` filter.
	 *
	 * @since 10.8.0
	 * @return bool True if enabled, false otherwise.
	 */
	public static function is_abilities_enabled(): bool {
		$is_abilities_enabled = 'yes' === self::get_option_with_default( self::ABILITIES_FEATURE_FLAG_NAME );

		/**
		 * Filter whether Stripe's Abilities API registrations are active.
		 *
		 * Composes with the `_wcstripe_feature_abilities` option: pass the
		 * option-derived bool through this filter to flip the result
		 * regardless of the stored option value.
		 *
		 * @since 10.8.0
		 *
		 * @param bool $enabled Whether to register Stripe abilities.
		 */
		return (bool) apply_filters( 'wc_stripe_abilities_enabled', $is_abilities_enabled );
	}

	/**
	 * Whether Agentic Commerce product feed is enabled.
	 *
	 * @since 10.5.0
	 * @return bool True if enabled, false otherwise.
	 */
	public static function is_agentic_commerce_enabled(): bool {
		$is_agentic_commerce_enabled = 'yes' === self::get_option_with_default( self::AGENTIC_COMMERCE_FEATURE_FLAG_NAME );

		/**
		 * Filter to control the availability of the Agentic Commerce feature.
		 *
		 * @since 10.5.0
		 * @param bool $enabled Whether Agentic Commerce is enabled. Default false.
		 */
		return (bool) apply_filters(
			'wc_stripe_is_agentic_commerce_enabled',
			$is_agentic_commerce_enabled
		);
	}

	/**
	 * Whether pending Stripe orders are checked against Stripe, automatically and from the order screens.
	 *
	 * On by default, see ORDER_RECONCILIATION_FEATURE_FLAG_NAME.
	 *
	 * @since 11.3.0
	 * @return bool True if enabled, false otherwise.
	 */
	public static function is_order_reconciliation_enabled(): bool {
		return 'yes' === self::get_option_with_default( self::ORDER_RECONCILIATION_FEATURE_FLAG_NAME );
	}

	/**
	 * Whether Stripe events are tracked, and the ones Stripe failed to deliver are processed.
	 *
	 * @since 11.3.0
	 *
	 * @return bool True if enabled, false otherwise.
	 */
	public static function is_event_reconciliation_enabled(): bool {
		return 'yes' === self::get_option_with_default( self::EVENT_RECONCILIATION_FEATURE_FLAG_NAME );
	}

	/**
	 * Whether the Payment Method Configuration sync confirmation flow is enabled.
	 *
	 * Default-off during rollout. Merchants, integrators, and developers
	 * can opt in via the `wc_stripe_pmc_sync_confirmation_enabled` filter.
	 *
	 * @since x.x.x
	 * @return bool True if enabled, false otherwise.
	 */
	public static function is_pmc_sync_confirmation_enabled(): bool {
		$is_confirmation_enabled = 'yes' === self::get_option_with_default( self::PMC_SYNC_CONFIRMATION_FEATURE_FLAG_NAME );

		/**
		 * Filter whether the Payment Method Configuration sync confirmation flow is active.
		 *
		 * Composes with the `_wcstripe_feature_pmc_sync_confirmation` option: the
		 * option-derived bool is passed through this filter, so a callback can flip
		 * the result regardless of the stored option value.
		 *
		 * @since x.x.x
		 *
		 * @param bool $enabled Whether the confirmation flow is enabled.
		 */
		return (bool) apply_filters( 'wc_stripe_pmc_sync_confirmation_enabled', $is_confirmation_enabled );
	}
}
