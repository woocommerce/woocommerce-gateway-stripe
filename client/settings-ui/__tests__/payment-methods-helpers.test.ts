import {
	groupPaymentMethodIds,
	isToggleDisabled,
	sortByAvailability,
	toggleId,
	type UnavailableReason,
} from '../sections/payment-methods/helpers';

describe( 'groupPaymentMethodIds', () => {
	it( 'splits BNPL methods into their own group, keeping the stored order', () => {
		expect(
			groupPaymentMethodIds( [
				'klarna',
				'card',
				'affirm',
				'sepa_debit',
				'afterpay_clearpay',
			] )
		).toEqual( {
			checkout: [ 'card', 'sepa_debit' ],
			bnpl: [ 'klarna', 'affirm', 'afterpay_clearpay' ],
		} );
	} );

	it( 'drops ids that are rendered elsewhere or unknown', () => {
		expect(
			groupPaymentMethodIds( [ 'card', 'link', 'amazon_pay', 'nope' ] )
		).toEqual( { checkout: [ 'card' ], bnpl: [] } );
	} );
} );

describe( 'sortByAvailability', () => {
	it( 'puts plugin conflicts after available methods and other reasons last', () => {
		const reasons: Record< string, UnavailableReason > = {
			blik: 'unsupported_currency',
			klarna: 'official_plugin_conflict',
		};
		expect(
			sortByAvailability(
				[ 'blik', 'klarna', 'card', 'eps' ],
				( id ) => reasons[ id ] ?? null
			)
		).toEqual( [ 'card', 'eps', 'klarna', 'blik' ] );
	} );
} );

describe( 'isToggleDisabled', () => {
	it.each( [
		[ 'available and off', null, false, false ],
		[ 'available and on', null, true, false ],
		[ 'unavailable and off', 'unsupported_currency', false, true ],
		[
			'unavailable but on, so it can be turned off',
			'unsupported_currency',
			true,
			false,
		],
	] as const )(
		'is correct when %s',
		( _label, reason, isEnabled, expected ) => {
			expect( isToggleDisabled( reason, isEnabled ) ).toBe( expected );
		}
	);
} );

describe( 'toggleId', () => {
	it( 'appends an enabled id once', () => {
		expect( toggleId( [ 'card' ], 'eps', true ) ).toEqual( [
			'card',
			'eps',
		] );
		expect( toggleId( [ 'card', 'eps' ], 'eps', true ) ).toEqual( [
			'card',
			'eps',
		] );
	} );

	it( 'removes a disabled id', () => {
		expect( toggleId( [ 'card', 'eps' ], 'eps', false ) ).toEqual( [
			'card',
		] );
	} );
} );
