import { getAdaptivePricingUnavailableText } from '../sections/adaptive-pricing-availability';

describe( 'getAdaptivePricingUnavailableText', () => {
	it( 'is available when smart checkout is on and there is no reason', () => {
		expect(
			getAdaptivePricingUnavailableText( null, true, true )
		).toBeNull();
	} );

	it.each( [
		[ 'smart checkout unavailable', null, false, true ],
		[ 'smart checkout off', null, true, false ],
		[ 'a known reason', 'manual-capture', true, true ],
		[ 'an unknown reason', 'something-new', true, true ],
	] )(
		'explains why when %s',
		( _label, reason, isOCAvailable, isOCEnabled ) => {
			expect(
				getAdaptivePricingUnavailableText(
					reason,
					isOCAvailable,
					isOCEnabled
				)
			).toEqual( expect.any( String ) );
		}
	);
} );
