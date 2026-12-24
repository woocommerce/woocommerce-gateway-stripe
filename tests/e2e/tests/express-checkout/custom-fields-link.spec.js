import { randomUUID } from 'crypto';
import { expect, test } from '@playwright/test';
import config from 'config';
import { api, payments } from '../../utils';
import {
	fillLinkCardDetails,
	fillLinkShippingAddress,
	getLinkPayButton,
	openLinkPopup,
	signUpForLink,
} from './utils';

const {
	addProductToCartFromProductPageBySlug,
	emptyCart,
	waitForOrderReceivedPage,
} = payments;

// Set by wc-stripe-e2e-checkout-fields.php: requests carrying the cookie get
// a required classic-API billing field ("E2E custom field").
const CUSTOM_FIELD_COOKIE = 'wc_stripe_e2e_required_custom_field';
const CUSTOM_FIELD_KEY = 'billing_e2e_custom_field';
const CUSTOM_FIELD_LABEL = 'E2E custom field';

// Same fixture, opted into separately: a required field in the shipping
// fieldset ("E2E custom shipping field").
const CUSTOM_SHIPPING_FIELD_COOKIE =
	'wc_stripe_e2e_required_custom_shipping_field';
const CUSTOM_SHIPPING_FIELD_KEY = 'shipping_e2e_custom_field';
const CUSTOM_SHIPPING_FIELD_LABEL = 'E2E custom shipping field';

// 4 minutes. The Link popup flow far exceeds the suite-default test timeout:
// opening the popup retries with backoff, and the signup, OTP, and close steps
// each carry long waits (close alone allows 90 seconds). Same budget as the
// other Link specs.
const LINK_TEST_TIMEOUT = 240 * 1000;

const addProductToCart = async ( page ) => {
	await addProductToCartFromProductPageBySlug( page, 'beanie' );
};

const payWithNewLinkAccount = async ( page, isBlockPage ) => {
	const { content: popup, waitForClose } = await openLinkPopup(
		page,
		isBlockPage
	);
	// A unique address per run: Link sandbox keeps accounts around, and an
	// already-enrolled email would flip the signup flow into a login flow.
	await signUpForLink(
		popup,
		`wc-stripe-link-e2e-${ randomUUID() }@example.com`,
		config.get( 'addresses.customer.billing.phone' )
	);
	await fillLinkShippingAddress(
		popup,
		config.get( 'addresses.customer.shipping' )
	);
	await fillLinkCardDetails( popup, config.get( 'cards.basic' ) );

	await Promise.all( [ waitForClose(), getLinkPayButton( popup ).click() ] );
};

test.describe( 'express checkout with a required classic custom checkout field', () => {
	test.beforeEach( async ( { context, page, baseURL } ) => {
		await context.addCookies( [
			{ name: CUSTOM_FIELD_COOKIE, value: '1', url: baseURL },
		] );
		await emptyCart( page );
	} );

	test( 'completes the purchase on the block checkout, which cannot render the field @blocks @express-checkout', async ( {
		page,
	} ) => {
		test.setTimeout( LINK_TEST_TIMEOUT );
		await addProductToCart( page );
		await page.goto( '/checkout' );

		// The checkout block builds its form from the Additional Checkout
		// Fields API, so the classic-API field must not appear on it.
		await expect( page.locator( `#${ CUSTOM_FIELD_KEY }` ) ).toBeHidden();

		await payWithNewLinkAccount( page, true );
		await waitForOrderReceivedPage( page );
	} );

	test( 'refuses the purchase on the classic checkout while the field is empty @express-checkout', async ( {
		page,
	} ) => {
		test.setTimeout( LINK_TEST_TIMEOUT );
		await addProductToCart( page );
		await page.goto( '/checkout-shortcode' );

		await expect( page.locator( `#${ CUSTOM_FIELD_KEY }` ) ).toBeVisible();

		await payWithNewLinkAccount( page, false );

		await expect(
			page.getByText( `${ CUSTOM_FIELD_LABEL } is a required field.` )
		).toBeVisible( { timeout: 30 * 1000 } );
		expect( page.url() ).not.toContain( 'order-received' );
	} );

	test( 'records the field value on the order placed from the classic checkout @express-checkout', async ( {
		page,
	} ) => {
		test.setTimeout( LINK_TEST_TIMEOUT );
		const fieldValue = `e2e-value-${ randomUUID() }`;
		await addProductToCart( page );
		await page.goto( '/checkout-shortcode' );

		await page.locator( `#${ CUSTOM_FIELD_KEY }` ).fill( fieldValue );

		await payWithNewLinkAccount( page, false );
		await waitForOrderReceivedPage( page );

		const orderId = page.url().match( /order-received\/(\d+)/ )[ 1 ];
		const order = await api.get.order( orderId );
		expect(
			order.meta_data.find( ( meta ) => meta.key === CUSTOM_FIELD_KEY )
				?.value
		).toBe( fieldValue );
	} );
} );

test.describe( 'express checkout with a required classic custom shipping field', () => {
	test.beforeEach( async ( { context, page, baseURL } ) => {
		await context.addCookies( [
			{ name: CUSTOM_SHIPPING_FIELD_COOKIE, value: '1', url: baseURL },
		] );
		await emptyCart( page );
	} );

	test( 'completes the purchase on the classic checkout when not shipping to a different address @express-checkout', async ( {
		page,
	} ) => {
		test.setTimeout( LINK_TEST_TIMEOUT );
		await addProductToCart( page );
		await page.goto( '/checkout-shortcode' );

		// The shipping section stays collapsed, so the shopper is never shown
		// the field even though the form still submits its blank input.
		await expect(
			page.locator( '#ship-to-different-address-checkbox' )
		).not.toBeChecked();
		await expect(
			page.locator( `#${ CUSTOM_SHIPPING_FIELD_KEY }` )
		).toBeHidden();

		await payWithNewLinkAccount( page, false );
		await waitForOrderReceivedPage( page );

		const orderId = page.url().match( /order-received\/(\d+)/ )[ 1 ];
		const order = await api.get.order( orderId );
		expect(
			order.meta_data.some(
				( meta ) => meta.key === CUSTOM_SHIPPING_FIELD_KEY
			)
		).toBe( false );
	} );

	test( 'refuses the purchase on the classic checkout when shipping to a different address and the field is empty @express-checkout', async ( {
		page,
	} ) => {
		test.setTimeout( LINK_TEST_TIMEOUT );
		await addProductToCart( page );
		await page.goto( '/checkout-shortcode' );

		// Expand the shipping section so the shipping fields are visible and required.
		await page.locator( '#ship-to-different-address-checkbox' ).check();
		await expect(
			page.locator( `#${ CUSTOM_SHIPPING_FIELD_KEY }` )
		).toBeVisible();

		await payWithNewLinkAccount( page, false );

		await expect(
			page.getByText(
				`${ CUSTOM_SHIPPING_FIELD_LABEL } is a required field.`
			)
		).toBeVisible( { timeout: 30 * 1000 } );
		expect( page.url() ).not.toContain( 'order-received' );
	} );
} );
