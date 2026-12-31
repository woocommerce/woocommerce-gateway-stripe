import { randomUUID } from 'crypto';
import { test as base, expect } from '@playwright/test';
import config from 'config';
import { api, payments, user } from '../../utils';
import { expectPaidExpressOrder, payWithNewLinkAccount } from './utils';

// Keep the disposable store's default automatic usernames: Woo hides that
// option from the settings API when Blocks is the default checkout.
const guestSettings = {
	woocommerce_enable_guest_checkout: 'yes',
	woocommerce_enable_signup_and_login_from_checkout: 'no',
	woocommerce_registration_generate_password: 'yes',
};
const accountRequiredSettings = {
	...guestSettings,
	woocommerce_enable_guest_checkout: 'no',
	woocommerce_enable_signup_and_login_from_checkout: 'yes',
};

const test = base.extend( {
	accountSettings: [ guestSettings, { option: true } ],
	storeAccountSettings: [
		async ( { accountSettings }, use ) => {
			const original = Object.fromEntries(
				await Promise.all(
					Object.keys( guestSettings ).map( async ( id ) => [
						id,
						await api.get.accountSetting( id ),
					] )
				)
			);
			try {
				for ( const [ id, value ] of Object.entries(
					accountSettings
				) ) {
					expect( await api.update.accountSetting( id, value ) ).toBe(
						value
					);
				}
				await use();
			} finally {
				// Fixture teardown also runs after a test timeout; a test-body finally
				// cannot reliably restore options after a timed-out wallet action.
				const restored = await Promise.allSettled(
					Object.entries( original ).map( async ( [ id, value ] ) => {
						expect(
							await api.update.accountSetting( id, value )
						).toBe( value );
					} )
				);
				if (
					restored.some( ( result ) => result.status === 'rejected' )
				) {
					throw new Error(
						`Could not restore account settings. Original values: ${ JSON.stringify(
							original
						) }`
					);
				}
			}
		},
		{ auto: true },
	],
} );

const scenarios = [
	{
		name: 'guest on the product page',
		path: '/product/beanie',
		product: true,
	},
	{ name: 'guest on the classic cart', path: '/cart-shortcode' },
	{ name: 'guest on the Blocks cart', path: '/cart', blocks: true },
	{
		name: 'logged-in customer on classic checkout',
		path: '/checkout-shortcode',
		loggedIn: true,
	},
	{
		name: 'logged-in customer on Blocks checkout',
		path: '/checkout',
		blocks: true,
		loggedIn: true,
	},
	{
		name: 'account required on classic checkout',
		path: '/checkout-shortcode',
		settings: accountRequiredSettings,
		createsAccount: true,
	},
	{
		name: 'account required on Blocks checkout',
		path: '/checkout',
		blocks: true,
		settings: accountRequiredSettings,
		createsAccount: true,
	},
	{
		name: 'guest on classic checkout without generated passwords',
		path: '/checkout-shortcode',
		settings: {
			...guestSettings,
			woocommerce_registration_generate_password: 'no',
		},
	},
];

for ( const scenario of scenarios ) {
	test.describe( scenario.name, () => {
		test.use( { accountSettings: scenario.settings ?? guestSettings } );

		const tags = scenario.blocks
			? '@blocks @express-checkout'
			: '@express-checkout';
		test( `completes a Link payment ${ tags }`, async ( { page } ) => {
			test.setTimeout( 240 * 1000 );
			let customerId = 0;
			if ( scenario.loggedIn ) {
				const username = `ece-${ randomUUID() }`;
				customerId = await api.create.customer( {
					...config.get( 'users.customer' ),
					...config.get( 'addresses.customer' ),
					username,
					email: `${ username }@example.com`,
				} );
				await user.login(
					page,
					username,
					config.get( 'users.customer.password' )
				);
			}
			await payments.emptyCart( page );
			if ( ! scenario.product ) {
				await payments.addProductToCartFromProductPageBySlug(
					page,
					'beanie'
				);
			}
			await page.goto( scenario.path );
			const payment = await payWithNewLinkAccount(
				page,
				scenario.blocks
			);
			const order = await expectPaidExpressOrder( page, payment );
			if ( scenario.createsAccount ) {
				expect( order.customer_id ).toBeGreaterThan( 0 );
				expect( order.billing.email ).toBe( payment.email );
			} else {
				expect( order.customer_id ).toBe( customerId );
			}
		} );
	} );
}
