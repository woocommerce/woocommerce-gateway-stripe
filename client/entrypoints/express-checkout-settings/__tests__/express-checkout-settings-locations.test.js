import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import ExpressCheckoutEnableSection from '../express-checkout-enable-section';
import ExpressCheckoutSettingsSection from '../express-checkout-settings-section';
import ExpressCheckoutButtonPreview from '../express-checkout-button-preview';
import ExpressCheckoutPreview from 'wcstripe/settings/express-checkout-preview';
import {
	useApplePayEnabledSettings,
	useGooglePayEnabledSettings,
	useGooglePayLocations,
	useApplePayLocations,
} from 'wcstripe/data';

jest.mock( 'wcstripe/data', () => ( {
	useApplePayEnabledSettings: jest.fn(),
	useGooglePayEnabledSettings: jest
		.fn()
		.mockReturnValue( [ false, jest.fn() ] ),
	useApplePayLocations: jest.fn(),
	useGooglePayLocations: jest.fn().mockReturnValue( [ [], jest.fn() ] ),
	useApplePayButtonType: jest.fn().mockReturnValue( [ 'buy' ] ),
	useExpressCheckoutButtonSize: jest.fn().mockReturnValue( [ 'default' ] ),
	useApplePayButtonTheme: jest.fn().mockReturnValue( [ 'dark' ] ),
	useGooglePayButtonType: jest.fn().mockReturnValue( [ 'donate' ] ),
	useGooglePayButtonTheme: jest.fn().mockReturnValue( [ 'light-outline' ] ),
	useEnabledPaymentMethodIds: jest.fn().mockReturnValue( [ [] ] ),
} ) );

jest.mock( 'wcstripe/data/account/hooks', () => ( {
	useAccount: jest.fn().mockReturnValue( { data: {} } ),
} ) );
jest.mock( 'wcstripe/data/account-keys/hooks', () => ( {
	useAccountKeys: jest.fn().mockReturnValue( {} ),
	useAccountKeysPublishableKey: jest.fn().mockReturnValue( [ '' ] ),
	useAccountKeysTestPublishableKey: jest.fn().mockReturnValue( [ '' ] ),
} ) );

jest.mock( 'wcstripe/settings/express-checkout-preview', () =>
	jest.fn( () => null )
);
jest.mock( '../express-checkout-button-preview' );
ExpressCheckoutButtonPreview.mockImplementation( () => '<></>' );

jest.mock( '../utils/utils', () => ( {
	getPaymentRequestData: jest.fn().mockReturnValue( {
		publishableKey: 'pk_test_123',
		accountId: '0001',
		locale: 'en',
	} ),
} ) );
jest.mock( '@woocommerce/blocks-checkout', () => {}, { virtual: true } );

const getMockExpressCheckoutEnabledSettings = (
	isEnabled,
	updateIsExpressCheckoutEnabledHandler
) => [ isEnabled, updateIsExpressCheckoutEnabledHandler ];

const getMockExpressCheckoutLocations = (
	isCheckoutEnabled,
	isProductPageEnabled,
	isCartEnabled,
	updateExpressCheckoutLocationsHandler
) => [
	[
		isCheckoutEnabled && 'checkout',
		isProductPageEnabled && 'product',
		isCartEnabled && 'cart',
	].filter( Boolean ),
	updateExpressCheckoutLocationsHandler,
];

describe( 'ExpressCheckoutSettingsSection', () => {
	const globalValues = global.wc_stripe_express_checkout_settings_params;

	beforeEach( () => {
		useApplePayEnabledSettings.mockReturnValue(
			getMockExpressCheckoutEnabledSettings( true, jest.fn() )
		);

		useApplePayLocations.mockReturnValue(
			getMockExpressCheckoutLocations( true, true, true, jest.fn() )
		);

		global.wc_stripe_express_checkout_settings_params = {
			...globalValues,
			key: 'pk_test_123',
			locale: 'en',
		};
	} );

	afterEach( () => {
		jest.clearAllMocks();
		global.wc_stripe_express_checkout_settings_params = globalValues;
	} );

	it( 'should enable express checkout locations when express checkout is enabled', () => {
		render( <ExpressCheckoutSettingsSection /> );

		const [ checkoutCheckbox, productPageCheckbox, cartCheckbox ] =
			screen.getAllByRole( 'checkbox' );

		expect( checkoutCheckbox ).not.toBeDisabled();
		expect( checkoutCheckbox ).toBeChecked();
		expect( productPageCheckbox ).not.toBeDisabled();
		expect( productPageCheckbox ).toBeChecked();
		expect( cartCheckbox ).not.toBeDisabled();
		expect( cartCheckbox ).toBeChecked();
	} );

	it( 'should trigger an action to save the checked locations when un-checking the location checkboxes', async () => {
		const updateExpressCheckoutLocationsHandler = jest.fn();
		useApplePayEnabledSettings.mockReturnValue( [ true, jest.fn() ] );
		useApplePayLocations.mockReturnValue(
			getMockExpressCheckoutLocations(
				true,
				true,
				true,
				updateExpressCheckoutLocationsHandler
			)
		);

		render( <ExpressCheckoutSettingsSection /> );

		// Uncheck each checkbox, and verify them what kind of action should have been called
		await userEvent.click(
			within(
				screen.getByRole( 'group', { name: 'Apple Pay' } )
			).getByRole( 'checkbox', { name: 'Product page' } )
		);

		expect(
			updateExpressCheckoutLocationsHandler
		).toHaveBeenLastCalledWith( [ 'checkout', 'cart' ] );

		await userEvent.click(
			within(
				screen.getByRole( 'group', { name: 'Apple Pay' } )
			).getByRole( 'checkbox', { name: 'Checkout' } )
		);

		expect(
			updateExpressCheckoutLocationsHandler
		).toHaveBeenLastCalledWith( [ 'product', 'cart' ] );

		await userEvent.click(
			within(
				screen.getByRole( 'group', { name: 'Apple Pay' } )
			).getByRole( 'checkbox', { name: 'Cart' } )
		);

		expect(
			updateExpressCheckoutLocationsHandler
		).toHaveBeenLastCalledWith( [ 'checkout', 'product' ] );
	} );

	it( 'should trigger an action to save the checked locations when checking the location checkboxes', async () => {
		const updateExpressCheckoutLocationsHandler = jest.fn();
		useApplePayEnabledSettings.mockReturnValue( [ true, jest.fn() ] );
		useApplePayLocations.mockReturnValue(
			getMockExpressCheckoutLocations(
				false,
				false,
				false,
				updateExpressCheckoutLocationsHandler
			)
		);

		render( <ExpressCheckoutSettingsSection /> );

		await userEvent.click(
			within(
				screen.getByRole( 'group', { name: 'Apple Pay' } )
			).getByRole( 'checkbox', { name: 'Cart' } )
		);

		expect(
			updateExpressCheckoutLocationsHandler
		).toHaveBeenLastCalledWith( [ 'cart' ] );

		await userEvent.click(
			within(
				screen.getByRole( 'group', { name: 'Apple Pay' } )
			).getByRole( 'checkbox', { name: 'Product page' } )
		);

		expect(
			updateExpressCheckoutLocationsHandler
		).toHaveBeenLastCalledWith( [ 'product' ] );

		await userEvent.click(
			within(
				screen.getByRole( 'group', { name: 'Apple Pay' } )
			).getByRole( 'checkbox', { name: 'Checkout' } )
		);

		expect(
			updateExpressCheckoutLocationsHandler
		).toHaveBeenLastCalledWith( [ 'checkout' ] );
	} );
	it( 'keeps Google Pay placements independent of Apple Pay', async () => {
		const setGoogle = jest.fn();
		const setApple = jest.fn();
		useApplePayEnabledSettings.mockReturnValue( [ false, jest.fn() ] );
		useGooglePayEnabledSettings.mockReturnValue( [ true, jest.fn() ] );
		useApplePayLocations.mockReturnValue( [ [ 'product' ], setApple ] );
		useGooglePayLocations.mockReturnValue( [ [ 'cart' ], setGoogle ] );
		render( <ExpressCheckoutSettingsSection /> );
		const apple = within(
			screen.getByRole( 'group', { name: 'Apple Pay' } )
		);
		const google = within(
			screen.getByRole( 'group', { name: 'Google Pay' } )
		);
		expect(
			apple.getByRole( 'checkbox', { name: 'Product page' } )
		).toBeDisabled();
		expect(
			google.getByRole( 'checkbox', { name: 'Cart' } )
		).toBeChecked();
		await userEvent.click(
			google.getByRole( 'checkbox', { name: 'Checkout' } )
		);
		expect( setGoogle ).toHaveBeenCalledWith( [ 'cart', 'checkout' ] );
		expect( setApple ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'heading', { name: 'Apple Pay eligibility' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'heading', { name: 'Google Pay eligibility' } )
		).toBeInTheDocument();
	} );
	it.each( [
		[ 'apple_pay', 'Apple Pay', 'Google Pay', 'applePay', 'googlePay' ],
		[ 'google_pay', 'Google Pay', 'Apple Pay', 'googlePay', 'applePay' ],
	] )(
		'customizes only %s on its own page',
		async ( wallet, label, otherLabel, previewKey, otherPreviewKey ) => {
			const setApple = jest.fn();
			const setGoogle = jest.fn();
			useApplePayEnabledSettings.mockReturnValue( [ true, setApple ] );
			useGooglePayEnabledSettings.mockReturnValue( [ true, setGoogle ] );
			render(
				<>
					<ExpressCheckoutEnableSection wallet={ wallet } />
					<ExpressCheckoutSettingsSection wallet={ wallet } />
				</>
			);
			expect(
				screen.getByRole( 'group', { name: label } )
			).toBeInTheDocument();
			expect(
				screen.queryByRole( 'group', { name: otherLabel } )
			).not.toBeInTheDocument();
			expect(
				screen.getByRole( 'heading', {
					name: `${ label } eligibility`,
				} )
			).toBeInTheDocument();
			expect(
				screen.queryByRole( 'heading', {
					name: `${ otherLabel } eligibility`,
				} )
			).not.toBeInTheDocument();
			expect(
				screen.queryByRole( 'checkbox', {
					name: `Enable ${ otherLabel }`,
				} )
			).not.toBeInTheDocument();
			const props = ExpressCheckoutPreview.mock.calls.at( -1 )[ 0 ];
			expect( props.paymentMethods[ previewKey ] ).toBe( 'always' );
			expect( props.paymentMethods[ otherPreviewKey ] ).toBe( 'never' );
			expect( props.errorMessage ).toContain( `the ${ label } button` );
			await userEvent.click(
				screen.getByRole( 'checkbox', { name: `Enable ${ label }` } )
			);
			expect(
				wallet === 'apple_pay' ? setApple : setGoogle
			).toHaveBeenCalledWith( false );
			expect(
				wallet === 'apple_pay' ? setGoogle : setApple
			).not.toHaveBeenCalled();
		}
	);
} );
