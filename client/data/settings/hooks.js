import { useCallback } from 'react';
import { STORE_NAME } from '../constants';
import { useSelect, useDispatch } from '@wordpress/data';
import { PAYMENT_METHOD_AMAZON_PAY } from 'wcstripe/stripe-utils/constants';

const EMPTY_ARR = [];

const makeReadOnlySettingsHook =
	( fieldName, fieldDefaultValue = false ) =>
	() =>
		useSelect( ( select ) => {
			const { getSettings } = select( STORE_NAME );

			return getSettings()[ fieldName ] || fieldDefaultValue;
		}, [] );

const makeSettingsHook =
	( fieldName, fieldDefaultValue = false ) =>
	() => {
		const { updateSettingsValues } = useDispatch( STORE_NAME );

		const field = makeReadOnlySettingsHook(
			fieldName,
			fieldDefaultValue
		)();

		const handler = useCallback(
			( value ) =>
				updateSettingsValues( {
					[ fieldName ]: value,
				} ),
			[ updateSettingsValues ]
		);

		return [ field, handler ];
	};

export const useSettings = () => {
	const { saveSettings } = useDispatch( STORE_NAME );

	const settings = useSelect( ( select ) => {
		const { getSettings } = select( STORE_NAME );

		return getSettings();
	}, [] );

	const isLoading = useSelect( ( select ) => {
		const { hasFinishedResolution, isResolving } = select( STORE_NAME );

		return (
			isResolving( 'getSettings' ) ||
			! hasFinishedResolution( 'getSettings' )
		);
	}, [] );

	const isSaving = useSelect( ( select ) => {
		const { isSavingSettings } = select( STORE_NAME );

		return isSavingSettings();
	}, [] );

	return { settings, isLoading, isSaving, saveSettings };
};

export const useGetOrderedPaymentMethodIds = () => {
	const { saveOrderedPaymentMethodIds } = useDispatch( STORE_NAME );

	const { updateSettingsValues } = useDispatch( STORE_NAME );

	const orderedPaymentMethodIds = makeReadOnlySettingsHook(
		'ordered_payment_method_ids',
		EMPTY_ARR
	)();

	const isSaving = useSelect( ( select ) => {
		const { isSavingOrderedPaymentMethodIds } = select( STORE_NAME );

		return isSavingOrderedPaymentMethodIds();
	}, [] );

	const setOrderedPaymentMethodIds = useCallback(
		( value ) =>
			updateSettingsValues( {
				ordered_payment_method_ids: value,
			} ),
		[ updateSettingsValues ]
	);

	return {
		orderedPaymentMethodIds,
		isSaving,
		setOrderedPaymentMethodIds,
		saveOrderedPaymentMethodIds,
	};
};

export const useEnabledPaymentMethodIds = makeSettingsHook(
	'enabled_payment_method_ids',
	EMPTY_ARR
);
export const useApplePayEnabledSettings = makeSettingsHook(
	'is_apple_pay_enabled'
);
export const useApplePayLocations = makeSettingsHook(
	'apple_pay_button_locations',
	EMPTY_ARR
);
export const useGooglePayEnabledSettings = makeSettingsHook(
	'is_google_pay_enabled'
);
export const useGooglePayLocations = makeSettingsHook(
	'google_pay_button_locations',
	EMPTY_ARR
);
export const useExpressCheckoutEnabledSettings = makeSettingsHook(
	'is_express_checkout_enabled'
);
export const useExpressCheckoutButtonSize = makeSettingsHook(
	'express_checkout_button_size',
	''
);
export const useExpressCheckoutButtonType = makeSettingsHook(
	'express_checkout_button_type',
	''
);
export const useExpressCheckoutButtonTheme = makeSettingsHook(
	'express_checkout_button_theme',
	''
);
export const useApplePayButtonType = makeSettingsHook(
	'apple_pay_button_type',
	''
);
export const useApplePayButtonTheme = makeSettingsHook(
	'apple_pay_button_theme',
	''
);
export const useGooglePayButtonType = makeSettingsHook(
	'google_pay_button_type',
	''
);
export const useGooglePayButtonTheme = makeSettingsHook(
	'google_pay_button_theme',
	''
);
export const useExpressCheckoutLocations = makeSettingsHook(
	'express_checkout_button_locations',
	EMPTY_ARR
);
export const useAmazonPayEnabledSettings = () => {
	const [ enabledMethodIds, updateEnabledMethodIds ] =
		useEnabledPaymentMethodIds();
	const isAmazonPayEnabled = enabledMethodIds.includes(
		PAYMENT_METHOD_AMAZON_PAY
	);

	const updateIsAmazonPayEnabled = ( isEnabled ) => {
		if ( isEnabled ) {
			updateEnabledMethodIds( [
				...enabledMethodIds,
				PAYMENT_METHOD_AMAZON_PAY,
			] );
		} else {
			updateEnabledMethodIds( [
				...enabledMethodIds.filter(
					( id ) => id !== PAYMENT_METHOD_AMAZON_PAY
				),
			] );
		}
	};

	return [ isAmazonPayEnabled, updateIsAmazonPayEnabled ];
};
export const useAmazonPayLocations = makeSettingsHook(
	'amazon_pay_button_locations',
	EMPTY_ARR
);
export const useLinkLocations = makeSettingsHook(
	'link_button_locations',
	EMPTY_ARR
);
export const useIsStripeEnabled = makeSettingsHook( 'is_stripe_enabled' );
export const useTestMode = makeSettingsHook( 'is_test_mode_enabled' );
export const useSavedCards = makeSettingsHook( 'is_saved_cards_enabled' );
export const useSepaTokensForIdeal = makeSettingsHook(
	'is_sepa_tokens_for_ideal_enabled'
);
export const useSepaTokensForBancontact = makeSettingsHook(
	'is_sepa_tokens_for_bancontact_enabled'
);
export const useManualCapture = makeSettingsHook( 'is_manual_capture_enabled' );
export const useSeparateCardForm = makeSettingsHook(
	'is_separate_card_form_enabled'
);
export const useIsShortAccountStatementEnabled = makeSettingsHook(
	'is_short_statement_descriptor_enabled'
);
export const useDebugLog = makeSettingsHook( 'is_debug_log_enabled' );
export const useIsOCEnabled = makeSettingsHook( 'is_oc_enabled' );
export const useIsAdaptivePricingEnabled = makeSettingsHook( 'is_ap_enabled' );
export const useOCLayout = makeSettingsHook( 'oc_layout' );
export const useIsPMCEnabled = makeReadOnlySettingsHook(
	'is_pmc_enabled',
	false
);

export const useIndividualPaymentMethodSettings = makeSettingsHook(
	'individual_payment_method_settings',
	EMPTY_ARR
);

export const useGetAvailablePaymentMethodIds = makeReadOnlySettingsHook(
	'available_payment_method_ids',
	EMPTY_ARR
);

export const useGetSavingError = () => {
	return useSelect( ( select ) => {
		const { getSavingError } = select( STORE_NAME );

		return getSavingError();
	}, [] );
};
