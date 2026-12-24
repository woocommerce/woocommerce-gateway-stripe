import React from 'react';
import { act, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { PMCSyncContext, usePMCSync, usePMCSyncControl } from '../pmc-sync';
import PaymentMethodCheckbox from '../general-settings-section/payment-method-checkbox';
import Notice from '../pmc-sync-notice';
import {
	useSettings,
	useEnabledPaymentMethodIds,
	useManualCapture,
} from '../../data';
import { useAccount } from '../../data/account';
import { ToggleControl } from '@wordpress/components';
import { useDispatch } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';

jest.mock( '../../data', () => ( {
	useSettings: jest.fn(),
	useEnabledPaymentMethodIds: jest.fn(),
	useManualCapture: jest.fn(),
} ) );
jest.mock( '../../data/account', () => ( { useAccount: jest.fn() } ) );
jest.mock( '@wordpress/api-fetch', () => jest.fn() );

const local = {
	upe_checkout_experience_accepted_payments: [ 'card' ],
	express_checkout: 'no',
};
const review = {
	differences: {
		klarna: { local: false, stripe: true, overridable: true },
		google_pay: { local: false, stripe: true, overridable: true },
	},
	differs: true,
	revision: 'revision',
	configuration_id: 'pmc_example',
	local,
	stripe: {
		upe_checkout_experience_accepted_payments: [ 'card', 'klarna' ],
		express_checkout: 'yes',
	},
	wallets: { apple_pay: false, google_pay: true },
};
const settings = {
	is_pmc_enabled: false,
	enabled_payment_method_ids: [ 'card' ],
	available_payment_method_ids: [ 'card', 'klarna' ],
	is_express_checkout_enabled: false,
};
const updateSettings = jest.fn();
const updateSettingsValues = jest.fn();

const Wallets = () => {
	const apple = usePMCSyncControl( 'apple_pay', false, jest.fn() );
	const { control } = usePMCSyncControl( 'google_pay', false, jest.fn() );
	return (
		<>
			<ToggleControl
				__nextHasNoMarginBottom
				label="Apple Pay"
				{ ...apple.control }
			/>
			<ToggleControl
				__nextHasNoMarginBottom
				label="Google Pay"
				{ ...control }
			/>
		</>
	);
};
const PMCSyncNotice = ( {
	onResolved,
	hasUnsavedChanges = false,
	showControls = false,
	klarnaDisabled = false,
} ) => {
	const sync = usePMCSync( onResolved, hasUnsavedChanges );
	return (
		<PMCSyncContext.Provider value={ sync }>
			<Notice />
			{ showControls && (
				<>
					<PaymentMethodCheckbox
						id="klarna"
						label="Klarna"
						isAllowingManualCapture
						disabled={ klarnaDisabled }
					/>
					<PaymentMethodCheckbox
						id="card"
						label="Card"
						isAllowingManualCapture
					/>
					<Wallets />
				</>
			) }
		</PMCSyncContext.Provider>
	);
};

beforeEach( () => {
	jest.clearAllMocks();
	apiFetch.mockReset();
	useEnabledPaymentMethodIds.mockReturnValue( [ [ 'card' ], jest.fn() ] );
	useManualCapture.mockReturnValue( [ false ] );
	useSettings.mockReturnValue( {
		settings,
		isLoading: false,
		isSaving: false,
	} );
	useAccount.mockReturnValue( { data: { account: { id: 'acct_example' } } } );
	useDispatch.mockReturnValue( { updateSettings, updateSettingsValues } );
	apiFetch.mockResolvedValue( review );
} );

it( 'does not compare during active sync', () => {
	useSettings.mockReturnValue( {
		settings: { ...settings, is_pmc_enabled: true },
	} );
	render( <PMCSyncNotice onResolved={ jest.fn() } /> );
	expect( apiFetch ).not.toHaveBeenCalled();
} );

it.each( [
	[ 'missing account data', {} ],
	[ 'a disconnected account', { data: { account: null } } ],
	[ 'an empty account', { data: { account: {} } } ],
	[
		'an account that is still loading',
		{ data: { account: { id: 'acct_example' } }, isLoading: true },
	],
] )( 'does not compare or show a notice for %s', ( label, account ) => {
	useAccount.mockReturnValue( account );
	const { container } = render( <PMCSyncNotice onResolved={ jest.fn() } /> );
	expect( apiFetch ).not.toHaveBeenCalled();
	expect( container ).toBeEmptyDOMElement();
} );

it( 'hides an existing comparison error when the account disconnects', async () => {
	apiFetch.mockRejectedValueOnce( { message: 'Unable to compare.' } );
	const onResolved = jest.fn();
	const { container, rerender } = render(
		<PMCSyncNotice onResolved={ onResolved } />
	);
	expect(
		await screen.findByText( 'Unable to compare.', { selector: 'p' } )
	).toBeInTheDocument();

	useAccount.mockReturnValue( { data: { account: null } } );
	rerender( <PMCSyncNotice onResolved={ onResolved } /> );
	expect( container ).toBeEmptyDOMElement();
	expect( apiFetch ).toHaveBeenCalledTimes( 1 );
} );

it( 'ignores a pending comparison after the account disconnects', async () => {
	let finishComparison;
	apiFetch.mockReturnValueOnce(
		new Promise( ( resolve ) => {
			finishComparison = resolve;
		} )
	);
	const onResolved = jest.fn();
	const { container, rerender } = render(
		<PMCSyncNotice onResolved={ onResolved } />
	);

	useAccount.mockReturnValue( { data: { account: null } } );
	rerender( <PMCSyncNotice onResolved={ onResolved } /> );
	await act( async () => {
		finishComparison( { ...review, differs: false, stripe: local } );
	} );
	expect( container ).toBeEmptyDOMElement();
	expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	expect( updateSettings ).not.toHaveBeenCalled();
} );

it( 'stages inline choices without changing saved settings and applies both sections together', async () => {
	const saved = {
		...settings,
		enabled_payment_method_ids: [ 'card', 'klarna' ],
		is_pmc_enabled: true,
	};
	const onResolved = jest.fn();
	apiFetch.mockResolvedValueOnce( review ).mockResolvedValueOnce( saved );
	render( <PMCSyncNotice onResolved={ onResolved } showControls /> );
	await screen.findByText(
		'Your store and Stripe account have different settings for 2 payment methods',
		{ selector: 'strong' }
	);
	expect( screen.getByRole( 'checkbox', { name: 'Klarna' } ) ).toBeEnabled();
	userEvent.click(
		screen.getByRole( 'button', { name: 'Review differences' } )
	);
	userEvent.click( screen.getByRole( 'checkbox', { name: 'Klarna' } ) );
	expect( screen.getByRole( 'checkbox', { name: 'Klarna' } ) ).toBeChecked();
	expect( screen.getByRole( 'checkbox', { name: 'Card' } ) ).toBeDisabled();
	expect(
		screen.getByRole( 'checkbox', { name: 'Google Pay' } )
	).not.toBeChecked();
	expect( updateSettings ).not.toHaveBeenCalled();
	expect(
		useEnabledPaymentMethodIds.mock.results[ 0 ].value[ 1 ]
	).not.toHaveBeenCalled();
	userEvent.click( screen.getByRole( 'button', { name: 'Apply choices' } ) );
	await waitFor( () => expect( onResolved ).toHaveBeenCalledWith( saved ) );
	expect( apiFetch ).toHaveBeenLastCalledWith(
		expect.objectContaining( {
			method: 'POST',
			data: {
				source: 'custom',
				revision: 'revision',
				choices: { klarna: true, google_pay: false },
			},
		} )
	);
} );

it.each( [ false, true ] )(
	'starts a review from a differing toggle even when checkout availability disables it (%s)',
	async ( klarnaDisabled ) => {
		render(
			<PMCSyncNotice
				onResolved={ jest.fn() }
				showControls
				klarnaDisabled={ klarnaDisabled }
			/>
		);
		await screen.findByRole( 'button', { name: 'Review differences' } );
		const toggle = screen.getByRole( 'checkbox', { name: 'Klarna' } );
		expect( toggle ).toBeEnabled();
		userEvent.click( toggle );
		expect( toggle ).toBeChecked();
		expect(
			screen.getByRole( 'button', { name: 'Apply choices' } )
		).toBeEnabled();
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect(
			useEnabledPaymentMethodIds.mock.results[ 0 ].value[ 1 ]
		).not.toHaveBeenCalled();
		userEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		expect( toggle ).not.toBeChecked();
		expect( toggle ).toBeEnabled();
		userEvent.click( toggle );
		userEvent.click(
			screen.getByRole( 'button', { name: 'Apply choices' } )
		);
		await waitFor( () =>
			expect( apiFetch ).toHaveBeenLastCalledWith(
				expect.objectContaining( {
					method: 'POST',
					data: {
						source: 'custom',
						revision: 'revision',
						choices: { klarna: true, google_pay: false },
					},
				} )
			)
		);
	}
);

it( 'applies independent Apple Pay and Google Pay choices', async () => {
	apiFetch.mockResolvedValueOnce( {
		...review,
		differences: {
			apple_pay: { local: false, stripe: true, overridable: true },
			google_pay: { local: true, stripe: false, overridable: true },
		},
	} );
	render( <PMCSyncNotice onResolved={ jest.fn() } showControls /> );
	await screen.findByRole( 'button', { name: 'Review differences' } );
	userEvent.click( screen.getByRole( 'checkbox', { name: 'Apple Pay' } ) );
	expect(
		screen.getByRole( 'checkbox', { name: 'Google Pay' } )
	).toBeChecked();
	userEvent.click( screen.getByRole( 'checkbox', { name: 'Google Pay' } ) );
	expect(
		screen.getByRole( 'checkbox', { name: 'Apple Pay' } )
	).toBeChecked();
	userEvent.click( screen.getByRole( 'button', { name: 'Apply choices' } ) );
	await waitFor( () =>
		expect( apiFetch ).toHaveBeenLastCalledWith(
			expect.objectContaining( {
				method: 'POST',
				data: {
					source: 'custom',
					revision: 'revision',
					choices: { apple_pay: true, google_pay: false },
				},
			} )
		)
	);
} );

it( 'cancels staged choices without saving or changing checkout', async () => {
	render( <PMCSyncNotice onResolved={ jest.fn() } showControls /> );
	userEvent.click(
		await screen.findByRole( 'button', { name: 'Review differences' } )
	);
	userEvent.click( screen.getByRole( 'checkbox', { name: 'Klarna' } ) );
	userEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
	expect(
		screen.getByRole( 'checkbox', { name: 'Klarna' } )
	).not.toBeChecked();
	expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	expect( updateSettings ).not.toHaveBeenCalled();
} );

it( 'uses the Stripe value for a locked difference and counts only that wallet', async () => {
	apiFetch.mockResolvedValueOnce( {
		...review,
		differences: {
			google_pay: {
				local: false,
				stripe: true,
				overridable: false,
			},
		},
	} );
	render( <PMCSyncNotice onResolved={ jest.fn() } showControls /> );
	await screen.findByText(
		'Your store and Stripe account have different settings for 1 payment method',
		{ selector: 'strong' }
	);
	userEvent.click(
		screen.getByRole( 'button', { name: 'Review differences' } )
	);
	expect(
		screen.getByRole( 'checkbox', { name: 'Google Pay' } )
	).toBeChecked();
	expect(
		screen.getByRole( 'checkbox', { name: 'Google Pay' } )
	).toBeDisabled();
} );

it( 'requires existing form edits to be saved before starting a review', async () => {
	render(
		<PMCSyncNotice
			onResolved={ jest.fn() }
			hasUnsavedChanges
			showControls
		/>
	);
	expect(
		await screen.findByRole( 'button', { name: 'Review differences' } )
	).toBeDisabled();
	expect( screen.getByRole( 'checkbox', { name: 'Klarna' } ) ).toBeDisabled();
	expect(
		screen.getByText( 'Save your changes before reviewing differences.' )
	).toBeInTheDocument();
} );

it( 'blocks further payment-method edits and duplicate submissions during Apply', async () => {
	let finish;
	apiFetch.mockResolvedValueOnce( review ).mockImplementationOnce(
		() =>
			new Promise( ( resolve ) => {
				finish = resolve;
			} )
	);
	render( <PMCSyncNotice onResolved={ jest.fn() } showControls /> );
	userEvent.click(
		await screen.findByRole( 'button', { name: 'Review differences' } )
	);
	userEvent.click( screen.getByRole( 'button', { name: 'Apply choices' } ) );
	expect( screen.getByRole( 'checkbox', { name: 'Klarna' } ) ).toBeDisabled();
	expect(
		screen.getByRole( 'checkbox', { name: 'Google Pay' } )
	).toBeDisabled();
	expect(
		screen.getByRole( 'button', { name: 'Apply choices' } )
	).toBeDisabled();
	await act( async () => finish( { ...settings, is_pmc_enabled: true } ) );
	expect( apiFetch ).toHaveBeenCalledTimes( 2 );
} );

it( 'refreshes a stale comparison instead of reporting success', async () => {
	apiFetch
		.mockResolvedValueOnce( review )
		.mockRejectedValueOnce( { message: 'Refresh the comparison.' } )
		.mockResolvedValueOnce( review );
	const onResolved = jest.fn();
	render( <PMCSyncNotice onResolved={ onResolved } /> );
	userEvent.click(
		await screen.findByRole( 'button', { name: 'Review differences' } )
	);
	userEvent.click( screen.getByRole( 'button', { name: 'Apply choices' } ) );
	userEvent.click(
		await screen.findByRole( 'button', { name: 'Refresh comparison' } )
	);
	await screen.findByRole( 'button', { name: 'Review differences' } );
	expect( onResolved ).not.toHaveBeenCalled();
} );

it( 'preserves payment-method edits made while automatic matching resolution is pending', async () => {
	let finish;
	apiFetch
		.mockResolvedValueOnce( { ...review, differences: {}, differs: false } )
		.mockImplementationOnce(
			() =>
				new Promise( ( resolve ) => {
					finish = resolve;
				} )
		);
	const onResolved = jest.fn();
	const { rerender } = render( <PMCSyncNotice onResolved={ onResolved } /> );
	await waitFor( () => expect( apiFetch ).toHaveBeenCalledTimes( 2 ) );
	useSettings.mockReturnValue( {
		settings: {
			...settings,
			enabled_payment_method_ids: [ 'card', 'klarna' ],
		},
	} );
	rerender( <PMCSyncNotice onResolved={ onResolved } hasUnsavedChanges /> );
	await act( async () => finish( { ...settings, is_pmc_enabled: true } ) );
	expect( updateSettings ).not.toHaveBeenCalled();
	expect( updateSettingsValues ).toHaveBeenCalledWith(
		expect.not.objectContaining( {
			enabled_payment_method_ids: expect.anything(),
		} )
	);
} );
