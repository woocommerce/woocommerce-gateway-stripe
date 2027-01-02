import { findIndex } from 'lodash';
import {
	saveSettings,
	updateIsSavingSettings,
	saveOrderedPaymentMethodIds,
	updateIsSavingOrderedPaymentMethodIds,
} from '../actions';
import { dispatch, select } from '@wordpress/data';
import { apiFetch } from '@wordpress/data-controls';
import {
	PAYMENT_METHOD_CARD,
	PAYMENT_METHOD_EPS,
	PAYMENT_METHOD_BANCONTACT,
} from 'wcstripe/stripe-utils/constants';

jest.mock( '@wordpress/data' );
jest.mock( '@wordpress/data-controls' );

describe( 'Settings actions tests', () => {
	describe( 'saveSettings()', () => {
		beforeEach( () => {
			const noticesDispatch = {
				createSuccessNotice: jest.fn(),
				createErrorNotice: jest.fn(),
			};

			apiFetch.mockReset();
			apiFetch.mockImplementation( () => {} );
			dispatch.mockImplementation( ( storeName ) => {
				if ( storeName === 'core/notices' ) {
					return noticesDispatch;
				}

				return { invalidateResolutionForStoreSelector: () => null };
			} );
			select.mockImplementation( () => ( {
				getSettings: jest.fn().mockReturnValue( {} ),
			} ) );
		} );

		test( 'makes POST request with settings', () => {
			const settingsMock = {
				enabled_payment_method_ids: [ 'foo', 'bar' ],
			};

			select.mockReturnValue( {
				getSettings: () => settingsMock,
			} );

			apiFetch.mockReturnValue( 'api response' );

			const yielded = [ ...saveSettings() ];

			expect( apiFetch ).toHaveBeenCalledWith( {
				method: 'post',
				path: '/wc/v3/wc_stripe/settings',
				data: settingsMock,
			} );
			expect( yielded ).toContainEqual( 'api response' );
		} );

		test.each( [
			[ true, false ],
			[ false, true ],
			[ false, false ],
			[ true, true ],
		] )(
			'repeated wallet saves preserve the store and send rollback-compatible values (%s, %s)',
			( apple, google ) => {
				const settings = Object.freeze( {
					is_apple_pay_enabled: apple,
					is_google_pay_enabled: google,
					apple_pay_button_locations: Object.freeze( [
						'product',
						'cart',
					] ),
					google_pay_button_locations: Object.freeze( [
						'cart',
						'checkout',
					] ),
					is_express_checkout_enabled: false,
					express_checkout_button_locations: [],
				} );
				select.mockReturnValue( { getSettings: () => settings } );
				Array.from( saveSettings() );
				Array.from( saveSettings() );
				for ( const [ request ] of apiFetch.mock.calls ) {
					expect( request.data ).toEqual( {
						...settings,
						uses_wallet_fields: true,
						is_express_checkout_enabled: apple || google,
						express_checkout_button_locations: [
							'product',
							'cart',
							'checkout',
						],
					} );
				}
				expect( settings.is_express_checkout_enabled ).toBe( false );
				expect( settings.express_checkout_button_locations ).toEqual(
					[]
				);
				expect( settings ).not.toHaveProperty( 'uses_wallet_fields' );
			}
		);

		test.each( [
			'is_apple_pay_enabled',
			'is_google_pay_enabled',
			'apple_pay_button_locations',
			'google_pay_button_locations',
		] )( 'does not opt in when %s is missing', ( key ) => {
			const settings = {
				is_apple_pay_enabled: false,
				is_google_pay_enabled: false,
				apple_pay_button_locations: [],
				google_pay_button_locations: [],
				is_express_checkout_enabled: true,
			};
			delete settings[ key ];
			select.mockReturnValue( { getSettings: () => settings } );
			Array.from( saveSettings() );
			expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toBe( settings );
		} );

		test( 'accepts empty wallet locations and both wallets disabled', () => {
			const settings = {
				is_apple_pay_enabled: false,
				is_google_pay_enabled: false,
				apple_pay_button_locations: [],
				google_pay_button_locations: [],
			};
			select.mockReturnValue( { getSettings: () => settings } );
			Array.from( saveSettings() );
			expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
				...settings,
				uses_wallet_fields: true,
				is_express_checkout_enabled: false,
				express_checkout_button_locations: [],
			} );
		} );

		test( 'before saving sets isSaving to true, and after - to false', () => {
			apiFetch.mockReturnValue( 'api request' );

			const yielded = [ ...saveSettings() ];

			const apiRequestIndex = yielded.indexOf( 'api request' );

			const isSavingStartIndex = findIndex(
				yielded,
				updateIsSavingSettings( true, null )
			);

			const isSavingEndIndex = findIndex(
				yielded,
				updateIsSavingSettings( false, null )
			);

			expect( apiRequestIndex ).not.toEqual( -1 );
			expect( isSavingStartIndex ).toBeLessThan( apiRequestIndex );
			expect( isSavingEndIndex ).toBeGreaterThan( apiRequestIndex );
		} );

		test( 'displays success notice after saving', () => {
			// eslint-disable-next-line @typescript-eslint/no-unused-expressions
			[ ...saveSettings() ];

			expect(
				dispatch( 'core/notices' ).createSuccessNotice
			).toHaveBeenCalledWith( 'Settings saved.' );
		} );

		test( 'displays generic error notice when the error has no message', () => {
			const saveGenerator = saveSettings();

			apiFetch.mockImplementation( () => {
				throw new Error();
			} );

			// eslint-disable-next-line @typescript-eslint/no-unused-expressions
			[ ...saveGenerator ];

			expect(
				dispatch( 'core/notices' ).createErrorNotice
			).toHaveBeenCalledWith( 'Error saving settings.' );
			expect(
				dispatch( 'core/notices' ).createSuccessNotice
			).not.toHaveBeenCalled();
		} );

		test( 'appends the REST error message to the generic notice when one is present', () => {
			const saveGenerator = saveSettings();

			apiFetch.mockImplementation( () => {
				throw new Error(
					'Unable to update payment method configuration.'
				);
			} );

			// eslint-disable-next-line @typescript-eslint/no-unused-expressions
			[ ...saveGenerator ];

			expect(
				dispatch( 'core/notices' ).createErrorNotice
			).toHaveBeenCalledWith(
				'Error saving settings: Unable to update payment method configuration.'
			);
			expect(
				dispatch( 'core/notices' ).createSuccessNotice
			).not.toHaveBeenCalled();
		} );

		test( 'after throwing error, isSaving is reset', () => {
			const saveGenerator = saveSettings();

			apiFetch.mockImplementation( () => {
				saveGenerator.throw( 'Some error' );
			} );

			const yielded = [ ...saveGenerator ];

			expect(
				dispatch( 'core/notices' ).createErrorNotice
			).toHaveBeenCalled();
			expect( yielded ).toEqual(
				expect.arrayContaining( [
					expect.objectContaining( {
						type: 'SET_IS_SAVING_SETTINGS',
						isSaving: false,
					} ),
				] )
			);
		} );
	} );

	describe( 'saveOrderedPaymentMethodIds()', () => {
		beforeEach( () => {
			const noticesDispatch = {
				createSuccessNotice: jest.fn(),
				createErrorNotice: jest.fn(),
			};

			apiFetch.mockReset();
			apiFetch.mockImplementation( () => {} );
			dispatch.mockImplementation( ( storeName ) => {
				if ( storeName === 'core/notices' ) {
					return noticesDispatch;
				}

				return { invalidateResolutionForStoreSelector: () => null };
			} );
			select.mockImplementation( () => ( {
				getOrderedPaymentMethodIds: jest.fn(),
			} ) );
		} );

		test( 'makes POST request with ordered payment method list', () => {
			const orderedPaymentMethodIdsMock = {
				ordered_payment_method_ids: [
					PAYMENT_METHOD_CARD,
					PAYMENT_METHOD_BANCONTACT,
					PAYMENT_METHOD_EPS,
				],
			};

			select.mockReturnValue( {
				getOrderedPaymentMethodIds: () => orderedPaymentMethodIdsMock,
			} );

			apiFetch.mockReturnValue( 'api response' );

			const yielded = [ ...saveOrderedPaymentMethodIds() ];

			expect( apiFetch ).toHaveBeenCalledWith( {
				method: 'post',
				path: '/wc/v3/wc_stripe/settings/payment_method_order',
				data: {
					ordered_payment_method_ids: orderedPaymentMethodIdsMock,
				},
			} );
			expect( yielded ).toContainEqual( 'api response' );
		} );

		test( 'before saving sets isSavingOrderedPaymentMethodIds to true, and after - to false', () => {
			apiFetch.mockReturnValue( 'api request' );

			const yielded = [ ...saveOrderedPaymentMethodIds() ];

			const apiRequestIndex = yielded.indexOf( 'api request' );

			const isSavingOrderedPaymentMethodIdsStartIndex = findIndex(
				yielded,
				updateIsSavingOrderedPaymentMethodIds( true )
			);

			const isSavingOrderedPaymentMethodIdsEndIndex = findIndex(
				yielded,
				updateIsSavingOrderedPaymentMethodIds( false )
			);

			expect( apiRequestIndex ).not.toEqual( -1 );
			expect( isSavingOrderedPaymentMethodIdsStartIndex ).toBeLessThan(
				apiRequestIndex
			);
			expect( isSavingOrderedPaymentMethodIdsEndIndex ).toBeGreaterThan(
				apiRequestIndex
			);
		} );

		test( 'displays success notice after saving', () => {
			// eslint-disable-next-line @typescript-eslint/no-unused-expressions
			[ ...saveOrderedPaymentMethodIds() ];

			expect(
				dispatch( 'core/notices' ).createSuccessNotice
			).toHaveBeenCalledWith( 'Saved changed order.' );
		} );

		test( 'displays error notice if error is thrown', () => {
			const saveGenerator = saveOrderedPaymentMethodIds();

			apiFetch.mockImplementation( () => {
				saveGenerator.throw( 'Some error' );
			} );

			// eslint-disable-next-line @typescript-eslint/no-unused-expressions
			[ ...saveGenerator ];

			expect(
				dispatch( 'core/notices' ).createErrorNotice
			).toHaveBeenCalledWith( 'Error saving changed order.' );
			expect(
				dispatch( 'core/notices' ).createSuccessNotice
			).not.toHaveBeenCalled();
		} );

		test( 'after throwing error, isSavingOrderedPaymentMethodIds is reset', () => {
			const saveGenerator = saveOrderedPaymentMethodIds();

			apiFetch.mockImplementation( () => {
				saveGenerator.throw( 'Some error' );
			} );

			const yielded = [ ...saveGenerator ];

			expect(
				dispatch( 'core/notices' ).createErrorNotice
			).toHaveBeenCalled();
			expect( yielded ).toEqual(
				expect.arrayContaining( [
					expect.objectContaining( {
						type: 'SET_IS_SAVING_ORDERED_PAYMENT_METHOD_IDS',
						isSavingOrderedPaymentMethodIds: false,
					} ),
				] )
			);
		} );
	} );
} );
