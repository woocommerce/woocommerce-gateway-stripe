import { randomUUID } from 'crypto';
import { expect, test } from '@playwright/test';
import { payments } from '../../utils';
import { expectPaidExpressOrder, payWithNewLinkAccount } from './utils';

const { addProductToCartFromProductPageBySlug, emptyCart } = payments;

// Set by wc-stripe-e2e-checkout-fields.php: requests carrying the cookie get
// a required classic-API billing field ("E2E custom field").
const CUSTOM_FIELD_COOKIE = 'wc_stripe_e2e_required_custom_field';
const CUSTOM_FIELD_KEY = 'billing_e2e_custom_field';
const CUSTOM_FIELD_LABEL = 'E2E custom field';

// 4 minutes. The Link popup flow far exceeds the suite-default test timeout:
// opening the popup retries with backoff, and the signup, OTP, and close steps
// each carry long waits (close alone allows 90 seconds). Same budget as the
// other Link specs.
const LINK_TEST_TIMEOUT = 240 * 1000;

test.describe( 'express checkout with a required classic custom checkout field', () => {
	test.beforeEach( async ( { context, page, baseURL } ) => {
		await context.addCookies( [
			{ name: CUSTOM_FIELD_COOKIE, value: '1', url: baseURL },
		] );
		await emptyCart( page );
	} );

	const addProductToCart = async ( page ) => {
		await addProductToCartFromProductPageBySlug( page, 'beanie' );
	};

	test( 'completes the purchase on the block checkout, which cannot render the field @blocks @express-checkout', async ( {
		page,
	} ) => {
		test.setTimeout( LINK_TEST_TIMEOUT );
		await addProductToCart( page );
		await page.goto( '/checkout' );

		// The checkout block builds its form from the Additional Checkout
		// Fields API, so the classic-API field must not appear on it.
		await expect( page.locator( `#${ CUSTOM_FIELD_KEY }` ) ).toBeHidden();

		const payment = await payWithNewLinkAccount( page, true );
		await expectPaidExpressOrder( page, payment );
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

		const payment = await payWithNewLinkAccount( page, false );
		const order = await expectPaidExpressOrder( page, payment );
		expect(
			order.meta_data.find( ( meta ) => meta.key === CUSTOM_FIELD_KEY )
				?.value
		).toBe( fieldValue );
	} );
} );
