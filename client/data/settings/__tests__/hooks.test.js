import { renderHook, act } from '@testing-library/react';
import {
	useEnabledPaymentMethodIds,
	useApplePayEnabledSettings,
	useGooglePayEnabledSettings,
	useApplePayLocations,
	useGooglePayLocations,
	useGetAvailablePaymentMethodIds,
	useSettings,
	useGetOrderedPaymentMethodIds,
	useExpressCheckoutEnabledSettings,
	useExpressCheckoutButtonTheme,
	useExpressCheckoutLocations,
	useExpressCheckoutButtonSize,
	useExpressCheckoutButtonType,
	useApplePayButtonType,
	useApplePayButtonTheme,
	useGooglePayButtonType,
	useGooglePayButtonTheme,
	useIsStripeEnabled,
	useTestMode,
	useSavedCards,
	useSeparateCardForm,
	useIsShortAccountStatementEnabled,
	useDebugLog,
	useManualCapture,
	useAmazonPayEnabledSettings,
	useAmazonPayLocations,
	useLinkLocations,
	useSepaTokensForIdeal,
	useSepaTokensForBancontact,
	useIsOCEnabled,
	useIsAdaptivePricingEnabled,
} from '../hooks';
import { STORE_NAME } from '../../constants';
import { useSelect, useDispatch } from '@wordpress/data';
import {
	PAYMENT_METHOD_CARD,
	PAYMENT_METHOD_EPS,
	PAYMENT_METHOD_BANCONTACT,
	PAYMENT_METHOD_AMAZON_PAY,
} from 'wcstripe/stripe-utils/constants';

jest.mock( '@wordpress/data' );

describe( 'Settings hooks tests', () => {
	let actions;
	let selectors;

	beforeEach( () => {
		actions = {};
		selectors = {};

		const selectMock = jest.fn( ( storeName ) => {
			return STORE_NAME === storeName ? selectors : {};
		} );
		useDispatch.mockImplementation( ( storeName ) => {
			return STORE_NAME === storeName ? actions : {};
		} );
		useSelect.mockImplementation( ( cb ) => {
			return cb( selectMock );
		} );
	} );

	describe( 'useGetAvailablePaymentMethodIds()', () => {
		test( 'returns the value of getSettings().available_payment_method_ids', () => {
			selectors = {
				getSettings: jest.fn( () => ( {
					available_payment_method_ids: [ PAYMENT_METHOD_CARD ],
				} ) ),
			};

			const { result } = renderHook( () =>
				useGetAvailablePaymentMethodIds()
			);

			expect( result.current ).toEqual( [ PAYMENT_METHOD_CARD ] );
		} );

		test( 'returns an empty array if setting is missing', () => {
			selectors = {
				getSettings: jest.fn( () => ( {} ) ),
			};

			const { result } = renderHook( () =>
				useGetAvailablePaymentMethodIds()
			);

			expect( result.current ).toEqual( [] );
		} );
	} );

	describe( 'useSettings()', () => {
		beforeEach( () => {
			actions = {
				saveSettings: jest.fn(),
			};

			selectors = {
				getSettings: jest.fn( () => ( { foo: 'bar' } ) ),
				hasFinishedResolution: jest.fn(),
				isResolving: jest.fn(),
				isSavingSettings: jest.fn(),
			};
		} );

		test( 'returns settings from selector', () => {
			const { settings, saveSettings } = useSettings();
			saveSettings( 'bar' );

			expect( settings ).toEqual( { foo: 'bar' } );
			expect( actions.saveSettings ).toHaveBeenCalledWith( 'bar' );
		} );

		test( 'returns isLoading = false when isResolving = false and hasFinishedResolution = true', () => {
			selectors.hasFinishedResolution.mockReturnValue( true );
			selectors.isResolving.mockReturnValue( false );

			const { isLoading } = useSettings();

			expect( isLoading ).toBeFalsy();
		} );

		test.each( [
			[ false, false ],
			[ true, false ],
			[ true, true ],
		] )(
			'returns isLoading = true when isResolving = %s and hasFinishedResolution = %s',
			( isResolving, hasFinishedResolution ) => {
				selectors.hasFinishedResolution.mockReturnValue(
					hasFinishedResolution
				);
				selectors.isResolving.mockReturnValue( isResolving );

				const { isLoading } = useSettings();

				expect( isLoading ).toBeTruthy();
			}
		);
	} );

	describe( 'useGetOrderedPaymentMethodIds()', () => {
		beforeEach( () => {
			actions = {
				updateSettingsValues: jest.fn(),
				saveOrderedPaymentMethodIds: jest.fn(),
			};

			selectors = {
				getSettings: jest.fn( () => ( {
					foo: 'bar',
					ordered_payment_method_ids: [
						PAYMENT_METHOD_CARD,
						PAYMENT_METHOD_EPS,
						PAYMENT_METHOD_BANCONTACT,
					],
				} ) ),
				isSavingOrderedPaymentMethodIds: jest.fn(),
			};
		} );

		test( 'returns orderedPaymentMethodIds from selector', () => {
			const { result } = renderHook( useGetOrderedPaymentMethodIds );
			const { orderedPaymentMethodIds, setOrderedPaymentMethodIds } =
				result.current;

			expect( orderedPaymentMethodIds ).toEqual( [
				PAYMENT_METHOD_CARD,
				PAYMENT_METHOD_EPS,
				PAYMENT_METHOD_BANCONTACT,
			] );

			setOrderedPaymentMethodIds( [
				PAYMENT_METHOD_BANCONTACT,
				PAYMENT_METHOD_CARD,
				PAYMENT_METHOD_EPS,
			] );
			expect( actions.updateSettingsValues ).toHaveBeenCalledWith( {
				ordered_payment_method_ids: [
					PAYMENT_METHOD_BANCONTACT,
					PAYMENT_METHOD_CARD,
					PAYMENT_METHOD_EPS,
				],
			} );
		} );
	} );

	const generatedHookExpectations = {
		useApplePayEnabledSettings: {
			hook: useApplePayEnabledSettings,
			storeKey: 'is_apple_pay_enabled',
			testedValue: true,
			fallbackValue: false,
		},
		useApplePayLocations: {
			hook: useApplePayLocations,
			storeKey: 'apple_pay_button_locations',
			testedValue: [ 'checkout' ],
			fallbackValue: [],
		},
		useGooglePayEnabledSettings: {
			hook: useGooglePayEnabledSettings,
			storeKey: 'is_google_pay_enabled',
			testedValue: true,
			fallbackValue: false,
		},
		useGooglePayLocations: {
			hook: useGooglePayLocations,
			storeKey: 'google_pay_button_locations',
			testedValue: [ 'checkout' ],
			fallbackValue: [],
		},
		useEnabledPaymentMethodIds: {
			hook: useEnabledPaymentMethodIds,
			storeKey: 'enabled_payment_method_ids',
			testedValue: [ 'foo', 'bar' ],
			fallbackValue: [],
		},
		useExpressCheckoutEnabledSettings: {
			hook: useExpressCheckoutEnabledSettings,
			storeKey: 'is_express_checkout_enabled',
			testedValue: true,
			fallbackValue: false,
		},
		useApplePayButtonType: {
			hook: useApplePayButtonType,
			storeKey: 'apple_pay_button_type',
			testedValue: 'book',
			fallbackValue: '',
		},
		useApplePayButtonTheme: {
			hook: useApplePayButtonTheme,
			storeKey: 'apple_pay_button_theme',
			testedValue: 'light',
			fallbackValue: '',
		},
		useGooglePayButtonType: {
			hook: useGooglePayButtonType,
			storeKey: 'google_pay_button_type',
			testedValue: 'book',
			fallbackValue: '',
		},
		useGooglePayButtonTheme: {
			hook: useGooglePayButtonTheme,
			storeKey: 'google_pay_button_theme',
			testedValue: 'light',
			fallbackValue: '',
		},
		useExpressCheckoutButtonSize: {
			hook: useExpressCheckoutButtonSize,
			storeKey: 'express_checkout_button_size',
			testedValue: 'large',
			fallbackValue: '',
		},
		useExpressCheckoutButtonType: {
			hook: useExpressCheckoutButtonType,
			storeKey: 'express_checkout_button_type',
			testedValue: '',
			fallbackValue: '',
		},
		useExpressCheckoutButtonTheme: {
			hook: useExpressCheckoutButtonTheme,
			storeKey: 'express_checkout_button_theme',
			testedValue: 'dark',
			fallbackValue: '',
		},
		useIsStripeEnabled: {
			hook: useIsStripeEnabled,
			storeKey: 'is_stripe_enabled',
			testedValue: true,
			fallbackValue: false,
		},
		useTestMode: {
			hook: useTestMode,
			storeKey: 'is_test_mode_enabled',
			testedValue: true,
			fallbackValue: false,
		},
		useSavedCards: {
			hook: useSavedCards,
			storeKey: 'is_saved_cards_enabled',
			testedValue: true,
			fallbackValue: false,
		},
		useSepaTokensForIdeal: {
			hook: useSepaTokensForIdeal,
			storeKey: 'is_sepa_tokens_for_ideal_enabled',
			testedValue: true,
			fallbackValue: false,
		},
		useSepaTokensForBancontact: {
			hook: useSepaTokensForBancontact,
			storeKey: 'is_sepa_tokens_for_bancontact_enabled',
			testedValue: true,
			fallbackValue: false,
		},
		useManualCapture: {
			hook: useManualCapture,
			storeKey: 'is_manual_capture_enabled',
			testedValue: true,
			fallbackValue: false,
		},
		useSeparateCardForm: {
			hook: useSeparateCardForm,
			storeKey: 'is_separate_card_form_enabled',
			testedValue: true,
			fallbackValue: false,
		},
		useIsShortAccountStatementEnabled: {
			hook: useIsShortAccountStatementEnabled,
			storeKey: 'is_short_statement_descriptor_enabled',
			testedValue: true,
			fallbackValue: false,
		},
		useDebugLog: {
			hook: useDebugLog,
			storeKey: 'is_debug_log_enabled',
			testedValue: true,
			fallbackValue: false,
		},
		useExpressCheckoutLocations: {
			hook: useExpressCheckoutLocations,
			storeKey: 'express_checkout_button_locations',
			testedValue: [ 'checkout', 'cart' ],
			fallbackValue: [],
		},
		useAmazonPayLocations: {
			hook: useAmazonPayLocations,
			storeKey: 'amazon_pay_button_locations',
			testedValue: [ 'checkout', 'cart' ],
			fallbackValue: [],
		},
		useLinkLocations: {
			hook: useLinkLocations,
			storeKey: 'link_button_locations',
			testedValue: [ 'checkout', 'cart' ],
			fallbackValue: [],
		},
		useIsOCEnabledSettings: {
			hook: useIsOCEnabled,
			storeKey: 'is_oc_enabled',
			testedValue: true,
			fallbackValue: false,
		},
		useIsAdaptivePricingEnabledSettings: {
			hook: useIsAdaptivePricingEnabled,
			storeKey: 'is_ap_enabled',
			testedValue: true,
			fallbackValue: false,
		},
	};

	describe.each( Object.entries( generatedHookExpectations ) )(
		'%s()',
		( hookName, { hook, storeKey, testedValue, fallbackValue } ) => {
			test( `returns the value of getSettings().${ storeKey }`, () => {
				selectors = {
					getSettings: jest.fn( () => ( {
						[ storeKey ]: testedValue,
					} ) ),
				};

				const { result } = renderHook( hook );
				const [ value ] = result.current;

				expect( value ).toEqual( testedValue );
			} );

			test( `returns ${ JSON.stringify(
				fallbackValue
			) } if setting is missing`, () => {
				selectors = {
					getSettings: jest.fn( () => ( {} ) ),
				};

				const { result } = renderHook( hook );
				const [ value ] = result.current;

				expect( value ).toEqual( fallbackValue );
			} );

			test( 'calls updateSettingsValues() on expected field with provided value', () => {
				actions = {
					updateSettingsValues: jest.fn(),
				};

				selectors = {
					getSettings: jest.fn( () => ( {} ) ),
				};

				const { result } = renderHook( hook );
				const [ , action ] = result.current;

				act( () => {
					action( testedValue );
				} );

				expect( actions.updateSettingsValues ).toHaveBeenCalledWith( {
					[ storeKey ]: testedValue,
				} );
			} );
		}
	);

	describe( 'useAmazonPayEnabledSettings()', () => {
		test( 'returns true when PAYMENT_METHOD_AMAZON_PAY is in enabled_payment_method_ids', () => {
			selectors = {
				getSettings: jest.fn( () => ( {
					enabled_payment_method_ids: [ PAYMENT_METHOD_AMAZON_PAY ],
				} ) ),
			};

			const { result } = renderHook( useAmazonPayEnabledSettings );
			const [ value ] = result.current;

			expect( value ).toBeTruthy();
		} );

		test( 'returns false when PAYMENT_METHOD_AMAZON_PAY is not in enabled_payment_method_ids', () => {
			selectors = {
				getSettings: jest.fn( () => ( {
					enabled_payment_method_ids: [ PAYMENT_METHOD_CARD ],
				} ) ),
			};

			const { result } = renderHook( useAmazonPayEnabledSettings );
			const [ value ] = result.current;

			expect( value ).toBeFalsy();
		} );

		test( 'updates enabled_payment_method_ids when enabling Amazon Pay', () => {
			actions = {
				updateSettingsValues: jest.fn(),
			};

			selectors = {
				getSettings: jest.fn( () => ( {
					enabled_payment_method_ids: [ PAYMENT_METHOD_CARD ],
				} ) ),
			};

			const { result } = renderHook( useAmazonPayEnabledSettings );
			const [ , action ] = result.current;

			act( () => {
				action( true );
			} );

			expect( actions.updateSettingsValues ).toHaveBeenCalledWith( {
				enabled_payment_method_ids: [
					PAYMENT_METHOD_CARD,
					PAYMENT_METHOD_AMAZON_PAY,
				],
			} );
		} );

		test( 'updates enabled_payment_method_ids when disabling Amazon Pay', () => {
			actions = {
				updateSettingsValues: jest.fn(),
			};

			selectors = {
				getSettings: jest.fn( () => ( {
					enabled_payment_method_ids: [
						PAYMENT_METHOD_CARD,
						PAYMENT_METHOD_AMAZON_PAY,
					],
				} ) ),
			};

			const { result } = renderHook( useAmazonPayEnabledSettings );
			const [ , action ] = result.current;

			act( () => {
				action( false );
			} );

			expect( actions.updateSettingsValues ).toHaveBeenCalledWith( {
				enabled_payment_method_ids: [ PAYMENT_METHOD_CARD ],
			} );
		} );
	} );
} );
