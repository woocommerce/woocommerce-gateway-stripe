import { randomUUID } from 'crypto';
import { test, expect } from '@playwright/test';
import config from 'config';
import { api, payments } from '../../../utils';
import {
	fillLinkPaymentDetails,
	getLinkPayButton,
	openLinkPopup,
	signUpForLink,
} from '../../express-checkout/utils';

const { waitForOrderReceivedPage } = payments;

let productId;

test.beforeAll( async () => {
	productId = await api.create.product( {
		name: 'Pay for order non-Stripe gateway product',
		type: 'simple',
		regular_price: '10',
		virtual: true,
	} );
} );

test.afterAll( async () => {
	if ( productId ) {
		await api.deletePost.product( productId );
	}
} );

const createPendingOrder = ( orderedProductId, email ) => {
	const billing = config.get( 'addresses.customer.billing' );
	return api.create.order( {
		status: 'pending',
		set_paid: false,
		billing: {
			first_name: billing.first_name,
			last_name: billing.last_name,
			address_1: billing.address_1,
			city: billing.city,
			state: billing.state_iso,
			postcode: billing.postcode,
			country: billing.country_iso,
			email: email ?? billing.email,
			phone: billing.phone,
		},
		line_items: [ { product_id: orderedProductId, quantity: 1 } ],
	} );
};

const openOrderPayPage = ( page, order ) =>
	page.goto(
		`/checkout/order-pay/${ order.id }/?pay_for_order=true&key=${ order.order_key }`
	);

// Stripe's submit handler must leave the shared form alone when another gateway is selected.
test( 'customer can pay for an order with a non-Stripe gateway @shortcode', async ( {
	page,
	context,
	baseURL,
} ) => {
	// The e2e mu-plugin registers the non-Stripe gateway only when this cookie is set.
	await context.addCookies( [
		{ name: 'wc_stripe_e2e_mock_gateway', value: '1', url: baseURL },
	] );

	const order = await createPendingOrder( productId );
	await openOrderPayPage( page, order );

	await page.locator( 'label[for="payment_method_e2e_mock"]' ).click();
	await page.locator( '#place_order' ).click();

	await waitForOrderReceivedPage( page );
	expect( ( await api.get.order( order.id ) ).status ).toBe( 'processing' );
} );

test( 'customer can pay with Link for a physical order without a saved shipping address @shortcode @express-checkout', async ( {
	page,
} ) => {
	test.setTimeout( 240 * 1000 );
	const physicalProductId = await api.create.product( {
		name: 'Pay for order physical product',
		type: 'simple',
		regular_price: '10',
		virtual: false,
	} );

	try {
		const email = `wc-stripe-link-order-pay-${ randomUUID() }@example.com`;
		const order = await createPendingOrder( physicalProductId, email );
		expect( order.shipping.country ).toBe( '' );

		await openOrderPayPage( page, order );
		const { content: popup, waitForClose } = await openLinkPopup( page );
		await signUpForLink( popup, email, order.billing.phone );
		// Use a different state and postcode in Link to exercise the location guard.
		await fillLinkPaymentDetails(
			popup,
			config.get( 'cards.basic' ),
			config.get( 'addresses.customer.shipping' )
		);
		await Promise.all( [
			waitForClose(),
			getLinkPayButton( popup ).click(),
		] );

		await waitForOrderReceivedPage( page );
		const paidOrder = await api.get.order( order.id );
		expect( paidOrder.status ).toBe( 'processing' );
		expect( paidOrder.payment_method ).toBe( 'stripe' );
		expect( paidOrder.total ).toBe( order.total );
		expect( paidOrder.shipping ).toMatchObject( {
			address_1: order.billing.address_1,
			city: order.billing.city,
			state: order.billing.state,
			postcode: order.billing.postcode,
			country: order.billing.country,
		} );
	} finally {
		await api.deletePost.product( physicalProductId );
	}
} );
