import { render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import ExpressCheckoutSettingsSection from '../express-checkout-settings-section';
import {
	useApplePayEnabledSettings,
	useApplePayLocations,
	useApplePayButtonType,
	useGooglePayButtonType,
	useGooglePayButtonTheme,
	useExpressCheckoutButtonSize,
	useApplePayButtonTheme,
} from 'wcstripe/data';
import ExpressCheckoutPreview from 'wcstripe/settings/express-checkout-preview';
import ExpressCheckoutButtonPreview from 'wcstripe/entrypoints/express-checkout-settings/express-checkout-button-preview';

const realPathToA11yModule =
	'@wordpress/components/node_modules/@wordpress/a11y';

jest.mock( realPathToA11yModule, () => ( {
	...jest.requireActual( realPathToA11yModule ),
	speak: jest.fn(),
} ) );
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
jest.mock( '@woocommerce/blocks-checkout', () => {}, { virtual: true } );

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
		useApplePayButtonType.mockReturnValue( [ 'buy', jest.fn() ] );
		useApplePayButtonTheme.mockReturnValue( [ 'dark', jest.fn() ] );
		useGooglePayButtonType.mockReturnValue( [ 'donate', jest.fn() ] );
		useGooglePayButtonTheme.mockReturnValue( [
			'light-outline',
			jest.fn(),
		] );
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

	it( 'renders settings with defaults', () => {
		render( <ExpressCheckoutSettingsSection wallet="apple_pay" /> );

		// confirm settings headings.
		expect(
			screen.queryByRole( 'heading', { name: 'Call to action' } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'heading', { name: 'Appearance' } )
		).toBeInTheDocument();

		// confirm radio button groups displayed.
		const [ ctaRadio, sizeRadio, themeRadio ] =
			screen.queryAllByRole( 'radio' );

		expect( ctaRadio ).toBeInTheDocument();
		expect( sizeRadio ).toBeInTheDocument();
		expect( themeRadio ).toBeInTheDocument();

		// confirm default values.
		expect( screen.getByLabelText( 'Buy' ) ).toBeChecked();
		expect( screen.getByLabelText( 'Default (48 px)' ) ).toBeChecked();
		expect( screen.getByLabelText( /Dark/ ) ).toBeChecked();

		// The size is shared with the Link and Amazon Pay tabs.
		expect(
			screen.getByText(
				/This size applies to all express checkout buttons/i
			)
		).toBeInTheDocument();
	} );

	it.each( [
		[ 'apple_pay', 'Enable Apple Pay to see the preview.' ],
		[ 'google_pay', 'Enable Google Pay to see the preview.' ],
	] )(
		'passes a wallet-specific disabled preview message for %s',
		( wallet, disabledMessage ) => {
			useApplePayEnabledSettings.mockReturnValue( [ false, jest.fn() ] );
			render( <ExpressCheckoutSettingsSection wallet={ wallet } /> );

			expect( ExpressCheckoutPreview.mock.calls.at( -1 )[ 0 ] ).toEqual(
				expect.objectContaining( {
					isExpressCheckoutEnabled: false,
					disabledMessage,
				} )
			);
		}
	);

	it( 'triggers the hooks when the settings are being interacted with', async () => {
		const setButtonTypeMock = jest.fn();
		const setButtonSizeMock = jest.fn();
		const setButtonThemeMock = jest.fn();

		useApplePayButtonType.mockReturnValue( [ 'buy', setButtonTypeMock ] );
		useExpressCheckoutButtonSize.mockReturnValue( [
			'default',
			setButtonSizeMock,
		] );
		useApplePayButtonTheme.mockReturnValue( [
			'dark',
			setButtonThemeMock,
		] );
		useApplePayEnabledSettings.mockReturnValue( [ true, jest.fn() ] );

		render( <ExpressCheckoutSettingsSection wallet="apple_pay" /> );

		expect( setButtonTypeMock ).not.toHaveBeenCalled();
		expect( setButtonSizeMock ).not.toHaveBeenCalled();
		expect( setButtonThemeMock ).not.toHaveBeenCalled();

		await userEvent.click( screen.getByLabelText( /Light/ ) );

		expect( setButtonThemeMock ).toHaveBeenCalledWith( 'light' );

		await userEvent.click( screen.getByLabelText( 'Book' ) );

		expect( setButtonTypeMock ).toHaveBeenCalledWith( 'book' );

		await userEvent.click( screen.getByLabelText( 'Large (56 px)' ) );

		expect( setButtonSizeMock ).toHaveBeenCalledWith( 'large' );
	} );

	it( 'shows the appearance override notice when an override is in effect', () => {
		global.wc_stripe_express_checkout_settings_params.is_button_style_overridden = true;

		render( <ExpressCheckoutSettingsSection wallet="apple_pay" /> );

		expect( screen.getByText( /may be overridden/ ) ).toBeInTheDocument();
	} );

	it( 'hides the appearance override notice when there is no override', () => {
		global.wc_stripe_express_checkout_settings_params.is_button_style_overridden = false;

		render( <ExpressCheckoutSettingsSection wallet="apple_pay" /> );

		expect(
			screen.queryByText( /may be overridden/ )
		).not.toBeInTheDocument();
	} );
	it.each( [
		[
			'apple_pay',
			'Buy',
			/Dark/,
			'buy',
			'dark',
			useApplePayButtonType,
			useApplePayButtonTheme,
			useGooglePayButtonType,
			useGooglePayButtonTheme,
		],
		[
			'google_pay',
			'Donate',
			/Outline/,
			'donate',
			'light-outline',
			useGooglePayButtonType,
			useGooglePayButtonTheme,
			useApplePayButtonType,
			useApplePayButtonTheme,
		],
	] )(
		'uses only %s appearance settings and preview',
		async (
			wallet,
			label,
			themeLabel,
			buttonType,
			theme,
			typeHook,
			themeHook,
			otherTypeHook,
			otherThemeHook
		) => {
			const setType = jest.fn();
			const setTheme = jest.fn();
			const setOtherType = jest.fn();
			const setOtherTheme = jest.fn();
			typeHook.mockReturnValue( [ buttonType, setType ] );
			themeHook.mockReturnValue( [ theme, setTheme ] );
			otherTypeHook.mockReturnValue( [ 'default', setOtherType ] );
			otherThemeHook.mockReturnValue( [ 'light', setOtherTheme ] );
			render( <ExpressCheckoutSettingsSection wallet={ wallet } /> );
			expect( screen.getByLabelText( label ) ).toBeChecked();
			expect( screen.getByLabelText( themeLabel ) ).toBeChecked();
			expect( ExpressCheckoutPreview.mock.calls.at( -1 )[ 0 ] ).toEqual(
				expect.objectContaining( {
					buttonType,
					theme,
					size: 'default',
				} )
			);
			await userEvent.click( screen.getByLabelText( 'Book' ) );
			await userEvent.click( screen.getByLabelText( /Light/ ) );
			expect( setType ).toHaveBeenCalledWith( 'book' );
			expect( setTheme ).toHaveBeenCalledWith( 'light' );
			expect( setOtherType ).not.toHaveBeenCalled();
			expect( setOtherTheme ).not.toHaveBeenCalled();
		}
	);

	it( 'shows separate appearance controls and previews on the combined page with one shared size', () => {
		render( <ExpressCheckoutSettingsSection /> );
		expect( screen.getAllByLabelText( 'Buy' )[ 0 ] ).toBeChecked();
		expect( screen.getAllByLabelText( 'Donate' )[ 1 ] ).toBeChecked();
		expect( screen.getAllByLabelText( /Dark/ )[ 0 ] ).toBeChecked();
		expect( screen.getAllByLabelText( /Outline/ )[ 1 ] ).toBeChecked();
		expect( screen.getAllByLabelText( 'Default (48 px)' ) ).toHaveLength(
			1
		);
		expect(
			screen.queryByText( /The button label and theme apply to both/ )
		).not.toBeInTheDocument();
		const previews = ExpressCheckoutPreview.mock.calls.map(
			( [ props ] ) => props
		);
		expect( previews ).toEqual( [
			expect.objectContaining( { buttonType: 'buy', theme: 'dark' } ),
			expect.objectContaining( {
				buttonType: 'donate',
				theme: 'light-outline',
			} ),
		] );
	} );
} );
