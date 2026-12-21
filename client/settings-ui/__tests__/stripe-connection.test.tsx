import { render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import StripeConnection from '../sections/stripe-connection';
import { STRIPE_CONNECTION_ID } from '../sections/section-ids';
import { useAccount, useIsPMCEnabled, useNotices, useTestMode } from '../data';
import type { StripeAccountResponse } from 'wcstripe/types/account';
import { recordEvent } from 'wcstripe/tracking';

jest.mock( '../data', () => ( {
	useAccount: jest.fn(),
	useTestMode: jest.fn(),
	useIsPMCEnabled: jest.fn(),
	useNotices: jest.fn(),
} ) );
jest.mock( 'wcstripe/tracking', () => ( { recordEvent: jest.fn() } ) );
jest.mock( 'wcstripe/settings/payment-settings/account-keys-modal', () => ( {
	AccountKeysModal: ( { type }: { type: string } ) => (
		<div data-testid="account-keys-modal">{ type }</div>
	),
} ) );
jest.mock(
	'wcstripe/settings/payment-settings/disconnect-stripe-confirmation-modal',
	() => () => <div data-testid="disconnect-modal" />
);

const mockUseAccount = useAccount as jest.MockedFunction< typeof useAccount >;
const mockUseTestMode = useTestMode as jest.MockedFunction<
	typeof useTestMode
>;
const mockUseIsPMCEnabled = useIsPMCEnabled as jest.MockedFunction<
	typeof useIsPMCEnabled
>;
const mockUseNotices = useNotices as jest.MockedFunction< typeof useNotices >;

const connectedAccount: StripeAccountResponse = {
	account: {
		id: 'acct_123',
		email: 'merchant@example.com',
		charges_enabled: true,
		payouts_enabled: true,
	},
	testmode: false,
	is_webhook_enabled: true,
	webhook_status_code: 1,
	webhook_status_message: 'The most recent live webhook was processed.',
	oauth_connections: {
		live: { connected: true, type: 'connect' },
		test: { connected: true, type: 'connect' },
	},
};

const setTestMode = jest.fn();
const refreshAccount = jest.fn().mockResolvedValue( undefined );
const createSuccessNotice = jest.fn();

const setup = ( {
	isTestMode = false,
	data = connectedAccount,
	isLoading = false,
	isPMCEnabled = true,
}: {
	isTestMode?: boolean;
	data?: StripeAccountResponse;
	isLoading?: boolean;
	isPMCEnabled?: boolean;
} = {} ) => {
	mockUseTestMode.mockReturnValue( [ isTestMode, setTestMode ] );
	mockUseAccount.mockReturnValue( {
		data,
		isLoading,
		isRefreshing: false,
		refreshAccount,
	} );
	mockUseIsPMCEnabled.mockReturnValue( isPMCEnabled );
	mockUseNotices.mockReturnValue( {
		createSuccessNotice,
		createErrorNotice: jest.fn(),
		removeNotice: jest.fn(),
	} );
	return render( <StripeConnection /> );
};

const getStatus = ( label: string ) =>
	screen.getByText( label ).closest( 'li' ) as HTMLElement;

describe( 'StripeConnection', () => {
	beforeEach( () => {
		jest.clearAllMocks();
	} );

	it( 'shows the live mode, account identity and statuses', () => {
		const { container } = setup();

		expect(
			container.querySelector( `#${ STRIPE_CONNECTION_ID }` )
		).not.toBeNull();
		expect( screen.getByText( 'Live mode' ) ).toBeInTheDocument();
		expect(
			within(
				screen.getByText( 'Live mode' ).parentElement as HTMLElement
			).getByText( 'Active' )
		).toBeInTheDocument();
		expect(
			screen.getByText( /Your store is accepting real payments/ )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'merchant@example.com' )
		).toBeInTheDocument();
		expect( screen.getByText( 'acct_123' ) ).toBeInTheDocument();
		expect(
			within( getStatus( 'Payments' ) ).getByText( 'Active' )
		).toBeInTheDocument();
		expect(
			within( getStatus( 'Payouts' ) ).getByText( 'Active' )
		).toBeInTheDocument();
		expect(
			within( getStatus( 'Webhooks' ) ).getByText( 'Working' )
		).toBeInTheDocument();
		expect(
			within( getStatus( 'Sync' ) ).getByText( 'Enabled' )
		).toBeInTheDocument();
	} );

	it( 'switches to test mode when a test account is connected', async () => {
		setup();

		await userEvent.click(
			screen.getByRole( 'button', { name: 'Switch to test mode' } )
		);

		expect( setTestMode ).toHaveBeenCalledWith( true );
		expect(
			screen.queryByTestId( 'account-keys-modal' )
		).not.toBeInTheDocument();
	} );

	it.each( [
		[ 'test', false ],
		[ 'live', true ],
	] )(
		'opens the %s connection flow instead of switching when that mode is not connected',
		async ( targetMode, isTestMode ) => {
			setup( {
				isTestMode,
				data: {
					...connectedAccount,
					testmode: isTestMode,
					oauth_connections: {
						live: { connected: isTestMode === false },
						test: { connected: isTestMode === true },
					},
				},
			} );

			await userEvent.click(
				screen.getByRole( 'button', {
					name: `Switch to ${ targetMode } mode`,
				} )
			);

			expect( setTestMode ).not.toHaveBeenCalled();
			expect(
				screen.getByTestId( 'account-keys-modal' )
			).toHaveTextContent( targetMode );
		}
	);

	it( 'flags a mode change that has not been saved yet', () => {
		setup( { isTestMode: true } );

		expect( screen.getByText( 'Test mode' ) ).toBeInTheDocument();
		expect( screen.getByText( 'Unsaved' ) ).toBeInTheDocument();
		expect(
			screen.getByText( /Save your changes to switch your store/ )
		).toBeInTheDocument();
	} );

	it( 'refreshes the account from the Manage connection menu', async () => {
		setup();

		// The E2E helpers open this menu by the legacy label.
		await userEvent.click(
			screen.getByLabelText( /Edit details or disconnect/ )
		);
		await userEvent.click(
			screen.getByRole( 'menuitem', { name: 'Refresh account details' } )
		);

		expect( refreshAccount ).toHaveBeenCalled();
		expect( createSuccessNotice ).toHaveBeenCalledWith(
			'Account details reloaded successfully.'
		);
	} );

	it( 'opens the keys modal for the current mode and tracks reconnects', async () => {
		setup( {
			data: {
				...connectedAccount,
				oauth_connections: { live: { connected: false } },
			},
		} );

		await userEvent.click(
			screen.getByRole( 'button', { name: /Manage connection/ } )
		);
		await userEvent.click(
			screen.getByRole( 'menuitem', { name: 'Configure connection' } )
		);

		expect( screen.getByTestId( 'account-keys-modal' ) ).toHaveTextContent(
			'live'
		);
		expect( recordEvent ).toHaveBeenCalledWith(
			'wcstripe_reconnect_button_click',
			{ source: 'stripe_connection_card', mode: 'live' }
		);
	} );

	it( 'opens the disconnect confirmation', async () => {
		setup();

		await userEvent.click(
			screen.getByRole( 'button', { name: /Manage connection/ } )
		);
		await userEvent.click(
			screen.getByRole( 'menuitem', { name: 'Disconnect' } )
		);

		expect( screen.getByTestId( 'disconnect-modal' ) ).toBeInTheDocument();
	} );

	it( 'reports problems with capabilities and webhooks', () => {
		setup( {
			isPMCEnabled: false,
			data: {
				...connectedAccount,
				account: {
					...connectedAccount.account,
					charges_enabled: false,
				},
				webhook_status_code: 3,
				webhook_status_message: 'Warning: the webhook failed.',
			},
		} );

		expect(
			within( getStatus( 'Payments' ) ).getByText( 'Disabled' )
		).toBeInTheDocument();
		expect(
			within( getStatus( 'Webhooks' ) ).getByText( 'Failing' )
		).toBeInTheDocument();
		expect(
			within( getStatus( 'Sync' ) ).getByText( 'Disabled' )
		).toBeInTheDocument();
		expect(
			screen.getByText( /missing business information/ )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Warning: the webhook failed.' )
		).toBeInTheDocument();
	} );

	it( 'collapses account details but keeps account problems in view', () => {
		const { container } = setup( {
			data: {
				...connectedAccount,
				account: {
					...connectedAccount.account,
					payouts_enabled: false,
				},
			},
		} );

		const details = container.querySelector( 'details' ) as HTMLElement;
		expect( details ).not.toHaveAttribute( 'open' );
		expect(
			within( details ).getByText( 'Account details' )
		).toBeInTheDocument();
		expect(
			within( details ).getByText( 'merchant@example.com' )
		).toBeInTheDocument();
		expect(
			within( details ).queryByText( /missing business information/ )
		).not.toBeInTheDocument();
		expect(
			screen.getByText( /missing business information/ )
		).toBeVisible();
	} );

	it( 'explains when the account could not be loaded', () => {
		setup( { data: { testmode: false, account: {} } } );

		expect(
			screen.getByText( /We couldn’t connect to your account/ )
		).toBeInTheDocument();
		expect( screen.queryByText( 'Payments' ) ).not.toBeInTheDocument();
	} );

	it( 'disables switching while the account loads', () => {
		setup( { isLoading: true, data: {} } );

		expect(
			screen.getByRole( 'button', { name: 'Switch to test mode' } )
		).toBeDisabled();
		expect(
			screen.getByText( 'Loading account details…' )
		).toBeInTheDocument();
	} );
} );
