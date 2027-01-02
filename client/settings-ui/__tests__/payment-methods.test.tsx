import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import PaymentMethodsSection from '../sections/payment-methods';
import {
	useAmazonPayEnabledSettings,
	useApplePayEnabledSettings,
	useEnabledPaymentMethodIds,
	useGetAvailablePaymentMethodIds,
	useGetOrderedPaymentMethodIds,
	useManualCapture,
} from '../data';

jest.mock( '../data', () => ( {
	useAccount: jest.fn( () => ( {
		data: { account: { default_currency: 'usd' } },
		isRefreshing: false,
	} ) ),
	useGetOrderedPaymentMethodIds: jest.fn(),
	useEnabledPaymentMethodIds: jest.fn(),
	useGetAvailablePaymentMethodIds: jest.fn(),
	useManualCapture: jest.fn(),
	useIsOCEnabled: jest.fn( () => [ false, jest.fn() ] ),
	useIsAdaptivePricingEnabled: jest.fn( () => [ false, jest.fn() ] ),
	useApplePayEnabledSettings: jest.fn(),
	useGooglePayEnabledSettings: jest.fn( () => [ false, jest.fn() ] ),
	useAmazonPayEnabledSettings: jest.fn(),
} ) );

// These legacy components read the store directly; their own tests cover them.
jest.mock(
	'wcstripe/components/payment-method-capability-status-pill',
	() => () => null
);
jest.mock(
	'wcstripe/components/payment-method-missing-currency-pill',
	() => () => 'Requires currency'
);
jest.mock(
	'wcstripe/components/amazon-pay-taxes-billing-address-notice',
	() => () => null
);

// The @woocommerce/settings mock reads `wcSettings` from the global scope, as the real API does.
const testGlobals = globalThis as typeof globalThis & {
	wcSettings?: Record< string, unknown >;
};

const mockHook = ( hook: unknown, value: unknown ) =>
	( hook as jest.Mock ).mockReturnValue( value );

const setup = ( {
	ordered = [ 'card', 'klarna', 'blik', 'cashapp', 'affirm' ],
	enabled = [ 'card' ],
	available = [ 'card', 'link', 'amazon_pay' ],
	isManualCaptureEnabled = false,
}: {
	ordered?: string[];
	enabled?: string[];
	available?: string[];
	isManualCaptureEnabled?: boolean;
} = {} ) => {
	const setEnabled = jest.fn();
	const setApplePay = jest.fn();
	const setAmazonPay = jest.fn();
	mockHook( useGetOrderedPaymentMethodIds, {
		orderedPaymentMethodIds: ordered,
	} );
	mockHook( useEnabledPaymentMethodIds, [ enabled, setEnabled ] );
	mockHook( useGetAvailablePaymentMethodIds, available );
	mockHook( useManualCapture, [ isManualCaptureEnabled, jest.fn() ] );
	mockHook( useApplePayEnabledSettings, [ true, setApplePay ] );
	mockHook( useAmazonPayEnabledSettings, [ false, setAmazonPay ] );
	render( <PaymentMethodsSection /> );
	return { setEnabled, setApplePay, setAmazonPay };
};

describe( 'PaymentMethodsSection', () => {
	// jsdom has no ResizeObserver; the @wordpress/ui tab list uses one to position its indicator.
	beforeAll( () => {
		global.ResizeObserver = class {
			observe() {}
			unobserve() {}
			disconnect() {}
		};
	} );

	beforeEach( () => {
		testGlobals.wcSettings = { currency: { code: 'USD' } };
		window.wc_stripe_settings_params = { is_card_method_enabled: true };
	} );

	afterEach( () => {
		delete testGlobals.wcSettings;
		delete window.wc_stripe_settings_params;
	} );

	it( 'lists non-BNPL methods on the first tab, available ones first', () => {
		setup();

		expect(
			within( screen.getByRole( 'tabpanel' ) ).getAllByRole( 'checkbox' )
		).toHaveLength( 3 );
		expect(
			screen.getByRole( 'checkbox', { name: 'Credit card / debit card' } )
		).toBeChecked();
		expect( screen.queryByText( 'Klarna' ) ).not.toBeInTheDocument();

		// BLIK only accepts PLN, so it sinks below Cash App Pay despite its stored position.
		const rows = screen
			.getAllByRole( 'listitem' )
			.map( ( item ) => item.className );
		expect(
			rows.findIndex( ( c ) => c.includes( '--cashapp' ) )
		).toBeLessThan( rows.findIndex( ( c ) => c.includes( '--blik' ) ) );
		expect(
			screen.getByRole( 'checkbox', { name: 'BLIK' } )
		).toBeDisabled();
		expect( screen.getByText( 'Requires currency' ) ).toBeInTheDocument();
	} );

	it( 'adds and removes ids from the enabled list', () => {
		const { setEnabled } = setup();

		userEvent.click(
			screen.getByRole( 'checkbox', { name: 'Cash App Pay' } )
		);
		expect( setEnabled ).toHaveBeenLastCalledWith( [ 'card', 'cashapp' ] );

		userEvent.click(
			screen.getByRole( 'checkbox', { name: 'Credit card / debit card' } )
		);
		expect( setEnabled ).toHaveBeenLastCalledWith( [] );
	} );

	it( 'keeps an unavailable but enabled method toggleable so it can be turned off', () => {
		setup( { enabled: [ 'card', 'blik' ] } );

		const blik = screen.getByRole( 'checkbox', { name: 'BLIK' } );
		expect( blik ).toBeEnabled();
		expect( blik ).toBeChecked();
	} );

	it( 'replaces the toggle with an explanation when manual capture blocks a method', () => {
		setup( { isManualCaptureEnabled: true } );

		expect(
			screen.queryByRole( 'checkbox', { name: 'Cash App Pay' } )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'button', {
				name: 'Cash App Pay cannot be enabled at checkout. Click to expand.',
			} )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'checkbox', { name: 'Credit card / debit card' } )
		).toBeInTheDocument();
	} );

	it( 'lists BNPL methods on their own tab', () => {
		setup();

		userEvent.click(
			screen.getByRole( 'tab', { name: 'Buy now, pay later' } )
		);

		expect(
			screen.getByRole( 'checkbox', { name: 'Klarna' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'checkbox', { name: 'Affirm' } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'checkbox', { name: 'Cash App Pay' } )
		).not.toBeInTheDocument();
	} );

	it( 'toggles express checkouts and links to their settings', () => {
		const { setEnabled, setApplePay, setAmazonPay } = setup();

		userEvent.click(
			screen.getByRole( 'tab', { name: 'Express checkouts' } )
		);

		userEvent.click(
			screen.getByRole( 'checkbox', { name: 'Apple Pay' } )
		);
		expect( setApplePay ).toHaveBeenCalledWith( false );

		userEvent.click(
			screen.getByRole( 'checkbox', { name: 'Link by Stripe' } )
		);
		expect( setEnabled ).toHaveBeenLastCalledWith( [ 'card', 'link' ] );

		userEvent.click(
			screen.getByRole( 'checkbox', { name: 'Amazon Pay' } )
		);
		expect( setAmazonPay ).toHaveBeenCalledWith( true );

		expect(
			screen.getByRole( 'link', { name: 'Customize Google Pay' } )
		).toHaveAttribute(
			'href',
			expect.stringContaining( 'area=google_pay' )
		);
	} );

	it( 'hides Amazon Pay when the account cannot offer it', () => {
		setup( { available: [ 'card', 'link' ] } );

		userEvent.click(
			screen.getByRole( 'tab', { name: 'Express checkouts' } )
		);

		expect(
			screen.queryByRole( 'checkbox', { name: 'Amazon Pay' } )
		).not.toBeInTheDocument();
	} );

	it( 'disables wallets and Link when cards are off', () => {
		window.wc_stripe_settings_params = { is_card_method_enabled: false };
		setup();

		userEvent.click(
			screen.getByRole( 'tab', { name: 'Express checkouts' } )
		);

		// Apple Pay stays enabled because it is on, so it can be turned off.
		expect(
			screen.getByRole( 'checkbox', { name: 'Apple Pay' } )
		).toBeEnabled();
		expect(
			screen.getByRole( 'checkbox', { name: 'Google Pay' } )
		).toBeDisabled();
		expect(
			screen.getByRole( 'checkbox', { name: 'Link by Stripe' } )
		).toBeDisabled();
	} );
} );
