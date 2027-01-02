import { render, screen } from '@testing-library/react';
import AdaptivePricing from '../sections/adaptive-pricing';
import { useIsOCEnabled } from '../data';

jest.mock( '../data', () => ( {
	useIsAdaptivePricingEnabled: jest.fn( () => [ false, jest.fn() ] ),
	useIsOCEnabled: jest.fn(),
} ) );

const mockUseIsOCEnabled = useIsOCEnabled as jest.MockedFunction<
	typeof useIsOCEnabled
>;

const setup = ( isOCEnabled: boolean ) => {
	window.wc_stripe_settings_params = { is_oc_available: '1' };
	mockUseIsOCEnabled.mockReturnValue( [ isOCEnabled, jest.fn() ] );
	return render( <AdaptivePricing /> );
};

describe( 'AdaptivePricing', () => {
	afterEach( () => {
		delete window.wc_stripe_settings_params;
	} );

	it( 'explains the feature when it can be enabled', () => {
		setup( true );

		expect(
			screen.getByRole( 'checkbox', {
				name: 'Enable Adaptive Pricing for international customers',
			} )
		).toBeEnabled();
		expect(
			screen.getByText( /Let buyers pay in their local currency/ )
		).toBeInTheDocument();
	} );

	it( 'shows why it is unavailable instead of the explanation', () => {
		setup( false );

		expect(
			screen.getByRole( 'checkbox', {
				name: 'Enable Adaptive Pricing for international customers',
			} )
		).toBeDisabled();
		expect(
			screen.getByText(
				'Adaptive pricing is only available when smart checkout is enabled.'
			)
		).toBeInTheDocument();
		expect(
			screen.queryByText( /Let buyers pay in their local currency/ )
		).not.toBeInTheDocument();
	} );
} );
