import { test, expect } from '@playwright/test';
import { admin, payments } from '../../../utils';

const { setupKlarnaCheckout, clickPlaceOrder, selectProductVariation } =
	payments;

test.describe( 'Klarna payment tests @shortcode', () => {
	test.beforeAll( async ( { browser } ) => {
		await test.step( 'Setup test environment', async () => {
			// Enable Klarna in admin
			await admin.togglePaymentMethod( browser, 'Klarna', true );
		} );
	} );

	test.describe.configure( { mode: 'parallel' } );

	test( 'customer can pay with Klarna @smoke', async ( { page } ) => {
		await setupKlarnaCheckout( page, 'shortcode' );
		await clickPlaceOrder( page );
		await expect( page ).toHaveURL( /.*(klarna\.com|stripe\.com)/ );
	} );

	test( 'updates product messaging to the selected variation amount', async ( {
		page,
	} ) => {
		await page.addInitScript( () => {
			window.wcStripeMessagingAmounts = { created: [], updates: [] };
			let stripeConstructor;
			Object.defineProperty( window, 'Stripe', {
				configurable: true,
				get: () => stripeConstructor,
				set: ( constructor ) => {
					stripeConstructor = function ( ...args ) {
						const stripe = Reflect.construct( constructor, args );
						const elements = stripe.elements.bind( stripe );
						stripe.elements = ( ...elementArgs ) => {
							const stripeElements = elements( ...elementArgs );
							const create =
								stripeElements.create.bind( stripeElements );
							stripeElements.create = ( type, options ) => {
								const element = create( type, options );
								if ( type !== 'paymentMethodMessaging' ) {
									return element;
								}
								window.wcStripeMessagingAmounts.created.push(
									options.amount
								);
								const update = element.update.bind( element );
								element.update = ( updateOptions ) => {
									window.wcStripeMessagingAmounts.updates.push(
										updateOptions.amount
									);
									return update( updateOptions );
								};
								return element;
							};
							return stripeElements;
						};
						return stripe;
					};
				},
			} );
		} );

		await page.goto( '/product/hoodie' );
		await selectProductVariation( page, 'color', 'Blue' );
		await selectProductVariation( page, 'Logo', 'Yes' );

		await expect
			.poll( () =>
				page.evaluate(
					() => window.wcStripeMessagingAmounts.updates.length
				)
			)
			.toBe( 1 );

		const amounts = await page.evaluate( () => {
			const config = window.wc_stripe_payment_method_messaging;
			const form = window.jQuery(
				'.variations_form[data-product_variations]'
			);
			const variationId = form.find( 'input.variation_id' ).val();
			const variation = form
				.data( 'product_variations' )
				.find(
					( item ) => String( item.variation_id ) === variationId
				);
			const amountInMinorUnits =
				Number( variation.display_price ) *
				10 ** config.currencyDecimals;
			let expectedAmount =
				config.currencyDecimals === 0
					? Math.trunc( amountInMinorUnits )
					: Math.round( amountInMinorUnits );
			if ( config.currencyDecimals === 3 ) {
				expectedAmount -= expectedAmount % 10;
			}

			return {
				initial: window.wcStripeMessagingAmounts.created[ 0 ],
				updated: window.wcStripeMessagingAmounts.updates[ 0 ],
				expected: expectedAmount,
			};
		} );
		expect( amounts.initial ).toBeGreaterThan( 0 );
		expect( amounts.updated ).toBe( amounts.expected );
	} );
} );
