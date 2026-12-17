import { randomUUID } from 'crypto';
import { test, expect } from '@playwright/test';
import config from 'config';
import { payments, api } from '../../../utils';

const {
	setupOptimizedCheckout,
	selectOCCardMethod,
	fillOCDetails,
	clickPlaceOrder,
	handleCheckout3DSChallenge,
	getCartTotal,
	getOrderIdFromOrderReceivedUrl,
	waitForOrderReceivedPageAndConfirmExpectedTotal,
} = payments;

test.describe( 'Optimized Checkout payment tests @blocks', () => {
	test( 'customer can pay with Optimized Checkout @smoke', async ( {
		page,
		browser,
	} ) => {
		await setupOptimizedCheckout( page, 'blocks', {
			billingDetails: {
				...config.get( 'addresses.customer.billing' ),
				email: `stripe-e2e-${ randomUUID() }@example.com`,
			},
		} );
		await fillOCDetails( page, config.get( 'cards.basic' ) );

		const expectedTotal = await getCartTotal( page );

		await clickPlaceOrder( page );

		await waitForOrderReceivedPageAndConfirmExpectedTotal(
			browser,
			page,
			expectedTotal
		);
	} );

	test( 'customer can pay with a SCA card in Optimized Checkout @smoke', async ( {
		page,
		browser,
	} ) => {
		await setupOptimizedCheckout( page, 'blocks', {
			billingDetails: {
				...config.get( 'addresses.customer.billing' ),
				email: `stripe-e2e-${ randomUUID() }@example.com`,
			},
		} );
		const paymentFrame = await selectOCCardMethod( page );
		// The redirect check below proves nothing unless Stripe offers a wallet for this cart.
		await expect(
			paymentFrame.getByRole( 'button', { name: 'Cash App Pay' } )
		).toBeVisible();
		await fillOCDetails( page, config.get( 'cards.3ds' ) );

		const expectedTotal = await getCartTotal( page );
		const [ response ] = await Promise.all( [
			page.waitForResponse(
				( checkoutResponse ) =>
					checkoutResponse.request().method() === 'POST' &&
					checkoutResponse.url().includes( '/wc/store/v1/checkout' )
			),
			clickPlaceOrder( page ),
		] );

		// A card must use SDK authentication even when the PMC includes wallets.
		// The Store API's URL escaping empties `redirect_url` for this hash, so read
		// the `redirect` detail, as the Blocks client does.
		const { payment_result: paymentResult } = await response.json();
		expect(
			paymentResult.payment_details.find(
				( { key } ) => key === 'redirect'
			)?.value
		).toMatch( /^#wc-stripe-confirm-pi:/ );
		await handleCheckout3DSChallenge( page );
		await waitForOrderReceivedPageAndConfirmExpectedTotal(
			browser,
			page,
			expectedTotal
		);

		const orderId = getOrderIdFromOrderReceivedUrl( page.url() );
		expect( ( await api.get.order( orderId ) ).status ).toBe(
			'processing'
		);
	} );
} );
