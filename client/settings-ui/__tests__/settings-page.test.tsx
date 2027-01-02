import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import SettingsPage from '../settings-page';
import { useNoticeList, useSettings } from '../data';
import type { StripeSettings } from 'wcstripe/types/settings';

jest.mock( '../data', () => {
	const setting = ( value: unknown ) => () => [ value, jest.fn() ];
	return {
		useSettings: jest.fn(),
		useAccount: jest.fn( () => ( { data: {} } ) ),
		useSavedCards: setting( true ),
		useSepaTokensForIdeal: setting( false ),
		useSepaTokensForBancontact: setting( false ),
		useIsShortAccountStatementEnabled: setting( false ),
		useIsOCEnabled: setting( true ),
		useOCLayout: setting( 'accordion' ),
		useIsAdaptivePricingEnabled: setting( false ),
		useNoticeList: jest.fn( () => [] ),
		useNotices: () => ( { removeNotice: jest.fn() } ),
	};
} );
// These cards have their own suites; mocking them keeps this test about the page shell.
jest.mock( '../sections/stripe-connection', () => () => null );
jest.mock( '../sections/payment-methods', () => () => null );
jest.mock(
	'wcstripe/settings/payments-and-transactions-section/manual-capture-control',
	() => () => null
);

const mockUseSettings = useSettings as jest.MockedFunction<
	typeof useSettings
>;

const mockSettings = (
	overrides: Partial< ReturnType< typeof useSettings > >
) =>
	mockUseSettings.mockReturnValue( {
		settings: { is_saved_cards_enabled: true } as StripeSettings,
		isLoading: false,
		isSaving: false,
		saveSettings: jest.fn().mockResolvedValue( true ),
		...overrides,
	} );

describe( 'SettingsPage', () => {
	it( 'renders the breadcrumb and the built sections', () => {
		mockSettings( {} );
		render(
			<SettingsPage paymentsUrl="admin.php?page=wc-settings&tab=checkout" />
		);

		expect(
			screen.getByRole( 'link', { name: 'Payments' } )
		).toHaveAttribute( 'href', 'admin.php?page=wc-settings&tab=checkout' );
		expect(
			screen.getByText( 'Payments and transactions' )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Customer bank statement' )
		).toBeInTheDocument();
		expect( screen.getByText( 'Smart checkout' ) ).toBeInTheDocument();
	} );

	it( 'names the page with a level-one heading', () => {
		mockSettings( {} );
		render( <SettingsPage paymentsUrl="#" /> );

		expect(
			screen.getByRole( 'heading', { level: 1, name: 'Stripe Settings' } )
		).toBeInTheDocument();
	} );

	// WooCommerce's admin app doesn't run on the full-page screen, so the page shows store notices itself.
	it( 'shows store notices as snackbars', () => {
		mockSettings( {} );
		( useNoticeList as jest.Mock ).mockReturnValue( [
			{ id: 'saved', content: 'Settings saved.' },
		] );
		render( <SettingsPage paymentsUrl="#" /> );

		// Snackbars are also announced through a live region, so match the visible copy only.
		expect(
			screen.getByText( 'Settings saved.', {
				selector: '.components-snackbar__content',
			} )
		).toBeInTheDocument();
	} );

	it( 'waits for settings before rendering sections', () => {
		mockSettings( { isLoading: true } );
		render( <SettingsPage paymentsUrl="#" /> );

		expect(
			screen.queryByText( 'Payments and transactions' )
		).not.toBeInTheDocument();
	} );

	it( 'disables Save until something changes', () => {
		mockSettings( {} );
		render( <SettingsPage paymentsUrl="#" /> );

		expect( screen.getByRole( 'button', { name: 'Save' } ) ).toBeDisabled();
	} );

	it( 'saves the settings when Save is clicked after a change', async () => {
		const saveSettings = jest.fn().mockResolvedValue( true );
		mockSettings( { saveSettings } );
		const { rerender } = render( <SettingsPage paymentsUrl="#" /> );

		mockSettings( {
			saveSettings,
			settings: { is_saved_cards_enabled: false } as StripeSettings,
		} );
		rerender( <SettingsPage paymentsUrl="#" /> );

		// user-event 13 clicks synchronously, so the save promise settles outside act() unless wrapped.
		await act( async () => {
			await userEvent.click(
				screen.getByRole( 'button', { name: 'Save' } )
			);
		} );
		expect( saveSettings ).toHaveBeenCalledTimes( 1 );
		expect( screen.getByRole( 'button', { name: 'Save' } ) ).toBeDisabled();
	} );
} );
