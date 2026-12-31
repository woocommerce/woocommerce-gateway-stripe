import { test, expect } from '@playwright/test';
import { admin, payments } from '../../utils';

// With Adaptive Pricing, Blocks overwrites an address typed before its initial cart sync; this frame renders after it.
const OC_BLOCKS_FRAME =
	'#radio-control-wc-payment-method-options-stripe__content iframe[name^="__privateStripeFrame"]';

test.describe( 'ACSS under Optimized Checkout @acss-oc', () => {
	test.afterAll( async ( { browser } ) => {
		// AP must be disabled while OC still exposes its settings control.
		await admin.initializeAdaptivePricing( browser, false );
		await admin.initializeOptimizedCheckout( browser, false );
	} );

	for ( const adaptivePricing of [ false, true ] ) {
		test.describe( `Adaptive Pricing ${
			adaptivePricing ? 'on' : 'off'
		}`, () => {
			test.beforeEach( async ( { browser } ) => {
				// Re-establish the mode on retries as well as the first attempt.
				if ( ! adaptivePricing ) {
					await admin.initializeOptimizedCheckout( browser, true );
				}
				await admin.initializeAdaptivePricing(
					browser,
					adaptivePricing
				);
			} );

			for ( const checkoutType of [ 'shortcode', 'blocks' ] ) {
				test( `customer can pay with ACSS @${ checkoutType }`, async ( {
					page,
				} ) => {
					await payments.setupACSSCheckout( page, checkoutType, {
						paymentFrameSelector: OC_BLOCKS_FRAME,
					} );

					// A successful ordinary checkout must not mask OC or PMC being unavailable.
					const mode = await page.evaluate( ( type ) => {
						const settings =
							type === 'blocks'
								? window.wc.wcSettings.getSetting(
										'stripe_data'
								  )
								: window.wc_stripe_upe_params;
						// Classic localization converts booleans to '1' or ''; Blocks keeps booleans.
						return {
							oc: !! settings.isOCEnabled,
							ap: !! settings.isAdaptivePricingEnabled,
							pmc: settings.paymentMethodConfigurationId,
						};
					}, checkoutType );
					expect( mode ).toEqual( {
						oc: true,
						ap: adaptivePricing,
						pmc: expect.stringMatching( /\S/ ),
					} );

					// Blocks shows this once the ACSS intent exists; an earlier submit carries no payment details.
					await expect(
						page.getByText(
							'After submission, you will need to authorize the payment with your bank.'
						)
					).toBeVisible();
					await payments.clickPlaceOrder( page );
					await payments.fillACSSDetails( page );
					await payments.waitForOrderReceivedPage( page );
				} );
			}
		} );
	}
} );
