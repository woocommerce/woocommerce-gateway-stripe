import { getDeepLinkedSectionId } from '../deep-link';

describe( 'getDeepLinkedSectionId', () => {
	it.each( [
		[ '?page=wc-settings&panel=methods', 'wc-stripe-payment-methods' ],
		[
			'?page=wc-settings&panel=settings',
			'wc-stripe-payments-and-transactions',
		],
		[ '?page=wc-settings&panel=agentic-commerce', null ],
		[ '?page=wc-settings', null ],
	] )( 'maps %s to %s', ( search, expected ) => {
		expect( getDeepLinkedSectionId( search ) ).toBe( expected );
	} );
} );
