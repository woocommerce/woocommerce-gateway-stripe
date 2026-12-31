import { randomUUID } from 'crypto';
import { expect } from '@playwright/test';
import config from 'config';
import { verifyOrderChargedAmount } from './admin';

/**
 * Click the primary add to cart button for the current page.
 *
 * @param {Page}   page  Playwright page fixture.
 * @param {string} label The expected text for the "Add to cart" button.
 */
export async function clickAddToCartButton( page, label = 'Add to cart' ) {
	// Accessible name OR text: block themes append the product name, and a
	// selected WCS plan relabels the text "Sign up" while the stale
	// aria-label keeps "Add to cart".
	const addToCartButton = page
		.getByRole( 'button', { name: label } )
		.or( page.locator( 'button', { hasText: label } ) )
		.first();
	await expect( addToCartButton ).toBeEnabled();
	await addToCartButton.click();
}

export async function selectSubscriptionOption( page ) {
	// WCS 9 plans can coexist with one-time purchases, so these tests choose
	// the recurring option before adding the product to the cart.
	const addToCartForm = page.locator( 'form.cart' ).first();
	const subscriptionOption = addToCartForm.locator(
		'.wcsatt-options-prompt-label-subscription'
	);
	const subscriptionOptionInput = addToCartForm.locator(
		'input[name="subscribe-to-action-input"][value="yes"]'
	);

	await expect( subscriptionOption ).toBeVisible();
	await subscriptionOption.click();
	await expect( subscriptionOptionInput ).toBeChecked();
}

/**
 * Add an APFS subscription product to the cart from its product page.
 *
 * APFS products offer a one-time vs subscription choice, so pick the
 * subscription option before adding to the cart.
 *
 * @param {Page}   page      Playwright page fixture.
 * @param {number} productId The product ID.
 */
export async function addSubscriptionToCart( page, productId ) {
	await page.goto( `?p=${ productId }` );
	await selectSubscriptionOption( page );
	// Click the cart form's submit rather than matching the button copy: the
	// label varies with the WC/WCS combination ("Sign up" on WC <= 11.0,
	// "Add to cart" on 11.1) and with the store locale.
	const addToCartButton = page
		.locator( 'form.cart button[type="submit"]' )
		.first();
	await expect( addToCartButton ).toBeEnabled();
	await addToCartButton.click();
	await expect(
		page.getByText( 'has been added to your cart' )
	).toBeVisible();
}

/**
 * Empty the WC cart.
 * @param {Page} page Playwright page fixture.
 */
export async function emptyCart( page ) {
	await page.goto( '/cart-shortcode' );

	// Remove products if they exist
	if ( null !== ( await page.$$( '.remove' ) ) ) {
		let products = await page.$$( '.remove' );
		while ( products && 0 < products.length ) {
			for ( const product of products ) {
				await product.click();
			}
			products = await page.$$( '.remove' );
		}
	}

	// Remove coupons if they exist
	if ( null !== ( await page.$( '.woocommerce-remove-coupon' ) ) ) {
		await page.click( '.woocommerce-remove-coupon' );
	}

	// Match the text; classic and block themes wrap the notice differently.
	await expect(
		page.getByText( 'Your cart is currently empty.' ).first()
	).toBeVisible();
}

/**
 * Look a product up by slug through the Store API.
 *
 * Slugs are stable across sites, while sample-product IDs depend on import
 * order, and the slug filter is exact.
 *
 * @param {Page}   page Playwright page fixture.
 * @param {string} slug The product slug.
 * @returns {Promise<number>} The product ID.
 */
export async function getProductIdBySlug( page, slug ) {
	const response = await page.request.get(
		`/wp-json/wc/store/v1/products?slug=${ encodeURIComponent( slug ) }`
	);
	if ( ! response.ok() ) {
		throw new Error(
			`Failed to look up products: ${ response.status() } ${ response.statusText() }`
		);
	}
	const [ product ] = await response.json();
	if ( ! product ) {
		throw new Error(
			`Could not find product "${ slug }" via the Store API.`
		);
	}
	return product.id;
}

/**
 * Add a product to the cart from its product page and confirm it landed.
 *
 * The classic add-to-cart form reloads the page with a notice, while the
 * blockified Add to Cart with Options form adds in place and shows none, so
 * the Store API cart is the one signal both forms share. The quantity has to
 * grow, since the product may already be in the cart (a persistent cart from
 * an earlier run, or a second add in the same test) before the click.
 *
 * @param {Page}   page      Playwright page fixture.
 * @param {number} productId The product ID.
 * @param {string} label     The add-to-cart button label.
 */
export async function addProductToCartFromProductPageById(
	page,
	productId,
	label = 'Add to cart'
) {
	const quantityInCart = async () => {
		const cart = await page.request.get( '/wp-json/wc/store/v1/cart' );
		const item = ( await cart.json() ).items.find(
			( { id } ) => id === productId
		);
		return item ? item.quantity : 0;
	};

	await page.goto( `/?p=${ productId }` );
	const quantityBefore = await quantityInCart();
	await clickAddToCartButton( page, label );
	await expect.poll( quantityInCart ).toBeGreaterThan( quantityBefore );
}

/**
 * Add a product to the cart from its product page, looked up by slug.
 *
 * @param {Page}   page  Playwright page fixture.
 * @param {string} slug  The product slug.
 * @param {string} label The add-to-cart button label.
 */
export async function addProductToCartFromProductPageBySlug(
	page,
	slug,
	label = 'Add to cart'
) {
	await addProductToCartFromProductPageById(
		page,
		await getProductIdBySlug( page, slug ),
		label
	);
}

/**
 * Pick a variation attribute value on a variable product page.
 *
 * Classic themes render a labelled <select> per attribute, while the
 * blockified Add to Cart with Options form renders a radiogroup of pills.
 *
 * @param {Page}   page      Playwright page fixture.
 * @param {string} attribute The attribute label, e.g. `color`.
 * @param {string} value     The option label, e.g. `Blue`.
 */
export async function selectProductVariation( page, attribute, value ) {
	const select = page.getByRole( 'combobox', {
		name: attribute,
		exact: true,
	} );
	if ( await select.count() ) {
		await select.selectOption( value );
		return;
	}
	await page
		.getByRole( 'radiogroup', { name: attribute, exact: true } )
		.getByRole( 'radio', { name: value, exact: true } )
		.click();
}

/**
 * Set up cart with `lineItems` products.
 *
 * @param {Page} page Playwright page fixture.
 * @param {any} lineItems A 2D array of line items where each line item is an array
 * that contains the product slug as the first element, and the quantity as the second.
 * For example, if you want to add the products x2 "Hoodie" and x3 "Belt" then you can set this `lineItems` parameter like this:
 *
 * `[ [ "hoodie", 2 ], [ "belt", 3 ] ]`.
 *
 * Default value is 1 piece of `config.get( 'products.simple.slug' )`.
 */
export async function setupCart(
	page,
	lineItems = [ [ config.get( 'products.simple.slug' ), 1 ] ]
) {
	// The shop page's product grid and the header cart counter look different
	// under classic and block themes, so fill the cart through the Store API.
	// Cart writes need the nonce that any cart read returns.
	const cart = await page.request.get( '/wp-json/wc/store/v1/cart' );
	const nonce = cart.headers().nonce;

	for ( const [ productSlug, quantity ] of lineItems ) {
		const id = await getProductIdBySlug( page, productSlug );
		const added = await page.request.post(
			'/wp-json/wc/store/v1/cart/add-item',
			{ headers: { Nonce: nonce }, data: { id, quantity } }
		);
		if ( ! added.ok() ) {
			throw new Error(
				`Failed to add "${ productSlug }" to the cart: ${ added.status() } ${ await added.text() }`
			);
		}
	}
}

/**
 * Get the current cart total from the WooCommerce Store Cart API.
 *
 * Must be called before placing the order while the cart still has items.
 *
 * @param {Page} page Playwright page fixture.
 * @returns {Promise<string>} The cart total without currency symbol (e.g. "19.99").
 */
export async function getCartTotal( page ) {
	const response = await page.request.get( '/wp-json/wc/store/v1/cart' );
	if ( ! response.ok() ) {
		const responseText = await response.text();
		throw new Error(
			`Failed to fetch cart total: ${ response.status() } ${ response.statusText() } -- ${ responseText }`
		);
	}

	const { total_price: totalPrice, currency_minor_unit: minorUnit } = (
		await response.json()
	).totals;

	return ( parseInt( totalPrice, 10 ) / 10 ** minorUnit ).toFixed(
		minorUnit
	);
}

/**
 * Wait for Stripe iframe to be fully loaded and ready for interaction.
 * This helper addresses common race conditions with Stripe Elements.
 *
 * @param {Page} page Playwright page fixture.
 * @param {string} iframeSelector The selector for the Stripe iframe.
 * @param {number} timeout Maximum time to wait in milliseconds (default: 15000).
 * @returns {Promise<Frame>} The loaded Stripe frame.
 */
export async function waitForStripeReady(
	page,
	iframeSelector,
	timeout = 15000
) {
	// Wait for iframe to be present in the DOM.
	const frameHandle = await page.waitForSelector( iframeSelector, {
		state: 'attached',
		timeout,
	} );
	const stripeFrame = await frameHandle.contentFrame();

	if ( ! stripeFrame ) {
		throw new Error(
			`Could not get content frame for: ${ iframeSelector }`
		);
	}

	// Stripe iframes often keep background network activity and may never reach
	// "networkidle". Wait for the frame document instead.
	await stripeFrame.waitForSelector( 'body', {
		state: 'attached',
		timeout,
	} );

	// Additional wait for any loading indicators to disappear in parallel
	const loadingIndicators = [
		'.__PrivateStripeElementLoader',
		'.LightboxModalLoadingIndicator',
		'[data-testid="loading"]',
	];

	await Promise.all(
		loadingIndicators.map( ( indicator ) =>
			stripeFrame
				.locator( indicator )
				.waitFor( { state: 'hidden', timeout } )
				.catch( () => {} )
		)
	);

	return stripeFrame;
}

/**
 * Retry an async function with exponential backoff.
 * Useful for flaky operations like iframe interactions or API calls.
 *
 * @param {Function} fn The async function to retry.
 * @param {Object} options Retry configuration.
 * @param {number} options.maxRetries Maximum number of retries (default: 3).
 * @param {number} options.initialDelay Initial delay in milliseconds (default: 500).
 * @param {number} options.maxDelay Maximum delay in milliseconds (default: 5000).
 * @param {Function} options.shouldRetry Optional function to determine if error should trigger retry.
 * @returns {Promise<any>} The result of the function call.
 */
export async function retryWithBackoff( fn, options = {} ) {
	const {
		maxRetries = 3,
		initialDelay = 500,
		maxDelay = 5000,
		shouldRetry = () => true,
	} = options;

	let lastError;
	let delay = initialDelay;

	for ( let attempt = 0; attempt <= maxRetries; attempt++ ) {
		try {
			return await fn();
		} catch ( error ) {
			lastError = error;

			// Don't retry if we've exhausted attempts or if shouldRetry returns false
			if ( attempt === maxRetries || ! shouldRetry( error ) ) {
				break;
			}

			// Wait before retrying
			await new Promise( ( resolve ) => setTimeout( resolve, delay ) );

			// Exponential backoff with max delay cap
			delay = Math.min( delay * 2, maxDelay );
		}
	}

	throw lastError;
}

/**
 * Resolves the Stripe payment element frame on the default (blocks) checkout page.
 *
 * Stripe injects extra iframes alongside the payment element (bank details, the
 * ACH bank search results), so we require a visible frame to avoid picking the
 * wrong one.
 *
 * @param {Page} page Playwright page fixture.
 * @return {FrameLocator} The payment element frame.
 */
export async function getPaymentElementFrame( page ) {
	const paymentIframe = page
		.locator(
			'.wcstripe-payment-element iframe[name^="__privateStripeFrame"]'
		)
		.filter( { visible: true } )
		.first();
	await paymentIframe.waitFor( { state: 'visible', timeout: 10000 } );

	return paymentIframe.contentFrame();
}

/**
 * Fills in the credit card details on the default (blocks) checkout page.
 * @param {Page} page Playwright page fixture.
 * @param {Object} card The CC info in the format provided on the test-data.
 */
export async function fillCreditCardDetails( page, card ) {
	const form = await getPaymentElementFrame( page );

	await form.locator( '[name="number"]' ).fill( card.number );

	await form
		.locator( '[name="expiry"]' )
		.fill( card.expires.month + card.expires.year );

	await form.locator( '[name="cvc"]' ).fill( card.cvc );
}

/**
 * Fills in the credit card details on the shortcode checkout page.
 * @param {Page} page Playwright page fixture.
 * @param {Object} card The CC info in the format provided on the test-data.
 */
export async function fillCreditCardDetailsShortcode( page, card ) {
	// Stripe mounts helper iframes next to the card element, so a bare
	// `iframe` intermittently matched more than one; scope by src.
	const paymentIframe = page
		.locator(
			'.payment_method_stripe #wc-stripe-upe-form .wc-stripe-upe-element iframe[src*="elements-inner-payment"]'
		)
		.first();
	await paymentIframe.waitFor( { state: 'visible' } );
	await paymentIframe.scrollIntoViewIfNeeded();

	const stripeFrame = paymentIframe.contentFrame();

	await stripeFrame.locator( '[name="number"]' ).fill( card.number );
	await stripeFrame
		.locator( '[name="expiry"]' )
		.fill( card.expires.month + card.expires.year );
	await stripeFrame.locator( '[name="cvc"]' ).fill( card.cvc );
}

/**
 * Fills in the credit card details on the legacy experience default (blocks) checkout page.
 * @param {Page} page Playwright page fixture.
 * @param {Object} card The CC info in the format provided on the test-data.
 */
export async function fillCreditCardDetailsLegacy( page, card ) {
	await page
		.frameLocator(
			'#wc-stripe-card-number-element iframe[name^="__privateStripeFrame"]'
		)
		.locator( 'input[name="cardnumber"]' )
		.fill( card.number );
	await page
		.frameLocator(
			'#wc-stripe-card-expiry-element iframe[name^="__privateStripeFrame"]'
		)
		.locator( 'input[name="exp-date"]' )
		.fill( card.expires.month + card.expires.year );
	await page
		.frameLocator(
			'#wc-stripe-card-code-element iframe[name^="__privateStripeFrame"]'
		)
		.locator( 'input[name="cvc"]' )
		.fill( card.cvc );
}

/**
 * Fills in the credit card details on the legacy experience shortcode checkout page.
 * @param {Page} page Playwright page fixture.
 * @param {Object} card The CC info in the format provided on the test-data.
 */
export async function fillCreditCardDetailsShortcodeLegacy( page, card ) {
	const options = {
		multi: {
			cardNumber: {
				iFrame: '#stripe-card-element iframe[name^="__privateStripeFrame"]',
				selector: '[name="cardnumber"]',
			},
			cardExpiry: {
				iFrame: '#stripe-exp-element iframe[name^="__privateStripeFrame"]',
				selector: '[name="exp-date"]',
			},
			cardCvc: {
				iFrame: '#stripe-cvc-element iframe[name^="__privateStripeFrame"]',
				selector: '[name="cvc"]',
			},
		},
		upe: {
			iFrame: '#wc-stripe-upe-form iframe[name^="__privateStripeFrame"]',
			cardNumber: '[name="number"]',
			cardExpiry: '[name="expiry"]',
			cardCvc: '[name="cvc"]',
		},
	};

	const isVisible = async ( frame, selector ) => {
		return await frame.locator( selector ).isVisible( { timeout: 10000 } );
	};

	const getLocator = async (
		page,
		frameSelector,
		inputSelector,
		description
	) => {
		if ( ! ( await isVisible( page, frameSelector ) ) ) {
			throw new Error(
				`Could not find the credit card ${ description } frame using selector: ${ frameSelector }`
			);
		}

		const frameLocator = page.frameLocator( frameSelector );

		if ( ! ( await isVisible( frameLocator, inputSelector ) ) ) {
			throw new Error(
				`Could not find the credit card ${ description } form element using selector: ${ frameSelector } ${ inputSelector }`
			);
		}

		return frameLocator.locator( inputSelector );
	};

	let cardNumberLocator;
	let cardExpiryLocator;
	let cardCvcLocator;

	const isUPE = await page.isVisible( options.upe.iFrame, { timeout: 5000 } );
	if ( isUPE ) {
		// Wait for the iFrame to load.
		const frameElement = await page.waitForSelector( options.upe.iFrame );
		const frame = await frameElement.contentFrame();
		await frame.waitForLoadState( 'networkidle' );

		cardNumberLocator = await getLocator(
			page,
			options.upe.iFrame,
			options.upe.cardNumber,
			'number'
		);
		cardExpiryLocator = await getLocator(
			page,
			options.upe.iFrame,
			options.upe.cardExpiry,
			'expiration date'
		);
		cardCvcLocator = await getLocator(
			page,
			options.upe.iFrame,
			options.upe.cardCvc,
			'cvc'
		);
	} else {
		cardNumberLocator = await getLocator(
			page,
			options.multi.cardNumber.iFrame,
			options.multi.cardNumber.selector,
			'number'
		);
		cardExpiryLocator = await getLocator(
			page,
			options.multi.cardExpiry.iFrame,
			options.multi.cardExpiry.selector,
			'expiration date'
		);
		cardCvcLocator = await getLocator(
			page,
			options.multi.cardCvc.iFrame,
			options.multi.cardCvc.selector,
			'cvc'
		);
	}

	await cardNumberLocator.fill( card.number );
	await cardExpiryLocator.fill( card.expires.month + card.expires.year );
	await cardCvcLocator.fill( card.cvc );
}

/**
 * Every fixture address shares one billing email, and the plugin's duplicate-payment
 * guard refuses a checkout whose cart and email match another one in flight. Tests
 * running in parallel buy the same product, so each checkout gets its own email
 * unless the caller chose one.
 *
 * @param {Object|null} billingDetails The billing details in the format provided on the test-data.
 * @returns {Object|null} The billing details to enter.
 */
const withUniqueEmail = ( billingDetails ) => {
	if (
		billingDetails?.email !==
		config.get( 'addresses.customer.billing.email' )
	) {
		return billingDetails;
	}
	return {
		...billingDetails,
		email: `stripe-e2e-${ randomUUID() }@example.com`,
	};
};

/**
 * Go to the shortcode checkout page, enter the billing information, and select the payment gateway.
 * If billingDetails are empty, they're skipped.
 * @param {Page} page Playwright page fixture.
 * @param {Object} billingDetails The billing details in the format provided on the test-data.
 * @param {Object} options Optional checkout configuration.
 * @param {boolean} options.skipBillingCountry Skip the WooCommerce billing country field.
 */
export async function setupShortcodeCheckout(
	page,
	billingDetails = null,
	options = {}
) {
	billingDetails = withUniqueEmail( billingDetails );
	await page.goto( '/checkout-shortcode/' );

	if ( billingDetails ) {
		if ( ! options.skipBillingCountry ) {
			await page.selectOption(
				'#billing_country',
				billingDetails[ 'country_iso' ]
			);
		}

		if ( billingDetails[ 'state_iso' ] ) {
			await page.selectOption(
				'#billing_state',
				billingDetails[ 'state_iso' ]
			);
		}

		for ( const fieldName of Object.keys( billingDetails ) ) {
			if (
				[
					'state',
					'country',
					'state_iso',
					'country_iso',
					'company',
				].includes( fieldName )
			) {
				continue;
			}
			await page.fill(
				`#billing_${ fieldName }`,
				billingDetails[ fieldName ]
			);
		}
	}

	// Each billing-field change queues an update_checkout refresh that
	// overlays the order review; let any in-flight ones clear before clicking.
	await expect( page.locator( '.blockUI.blockOverlay' ) ).toHaveCount( 0, {
		timeout: 30000,
	} );

	await page.click( '.wc_payment_method.payment_method_stripe' );
}

/**
 * Go to the default (blocks) checkout page, enter the billing information, and select the payment gateway.
 * If billingDetails are empty, they're skipped.
 * @param {Page} page Playwright page fixture.
 * @param {Object} billingDetails The billing details in the format provided on the test-data.
 * @param {Object} options Optional checkout readiness configuration.
 * @param {string} options.paymentFrameSelector Wait for this optimized payment frame before entering customer data.
 * @param {number} options.timeout Payment frame readiness timeout.
 */
export async function setupBlocksCheckout(
	page,
	billingDetails = null,
	options = {}
) {
	billingDetails = withUniqueEmail( billingDetails );
	await page.goto( '/checkout/' );
	const stripeMethod = page.locator(
		"label[for='radio-control-wc-payment-method-options-stripe']"
	);
	// Wait for initial cart synchronization so checkout updates cannot reset customer input.
	if ( options.paymentFrameSelector ) {
		// A saved token can be selected initially, leaving the new-card frame hidden.
		await stripeMethod.click();
		await getOCPaymentFrame(
			page,
			options.paymentFrameSelector,
			options.timeout
		);
	}

	const fieldNameLabelMap = {
		first_name: 'First name',
		last_name: 'Last name',
		address_1: 'Address',
		address_2: 'Apartment, suite, etc. (optional)',
		city: 'City',
		suburb: 'Suburb', // used in Australia. This field is needed in BECS tests.
		phone: 'Phone (optional)',
		email: 'Email address',
	};

	if ( billingDetails ) {
		// Check if address form is collapsed (if Edit button exists)
		const editButton = page.locator(
			'#shipping-fields .wc-block-components-address-card__edit'
		);
		const isCollapsed = await editButton.isVisible();

		if ( isCollapsed ) {
			await editButton.click();
			// Wait for form to expand
			await page.waitForSelector( '#shipping-fields #shipping-country' );
		}

		// Make sure "Use same address for billing" is checked
		const sameAddressCheckbox = page.locator(
			'.wc-block-checkout__use-address-for-billing input[type="checkbox"]'
		);
		const isChecked = await sameAddressCheckbox.isChecked();
		if ( ! isChecked ) {
			await sameAddressCheckbox.click();
		}

		await page
			.getByLabel( 'Country/Region' )
			.selectOption( { label: billingDetails[ 'country' ] } );

		if ( billingDetails[ 'state' ] ) {
			await page
				.locator( '#shipping-state', { exact: true } )
				.selectOption( { label: billingDetails[ 'state' ] } );
		}

		// Expand the address 2 field.
		if ( ! isCollapsed ) {
			await page
				.locator(
					'.wc-block-components-address-form__address_2-toggle'
				)
				.click();
		}

		await page
			.locator( '#shipping-postcode' )
			.fill( billingDetails[ 'postcode' ] );

		for ( const fieldName of Object.keys( billingDetails ) ) {
			if (
				[
					'state',
					'country',
					'state_iso',
					'country_iso',
					'company',
					'postcode',
				].includes( fieldName )
			) {
				continue;
			}
			await page
				.getByLabel( fieldNameLabelMap[ fieldName ], { exact: true } )
				.fill( billingDetails[ fieldName ] );
		}
	}

	await stripeMethod.click();
}

/**
 * Select a payment method on the Blocks checkout and confirm it took.
 *
 * The payment options re-render while express checkout and totals settle, and
 * a click landing mid re-render is lost, so re-click until the radio is checked.
 *
 * @param {Page}   page      Playwright page fixture.
 * @param {string} gatewayId The gateway ID, e.g. `stripe_us_bank_account`.
 * @param {string} [title]   The title the option must show, e.g. `ACH Direct Debit`.
 */
export const selectBlocksPaymentMethod = async ( page, gatewayId, title ) => {
	const radio = page.locator(
		`#radio-control-wc-payment-method-options-${ gatewayId }`
	);
	const label = page.locator(
		`label[for='radio-control-wc-payment-method-options-${ gatewayId }']`
	);
	await label.waitFor( { state: 'visible' } );
	if ( title ) {
		await expect( label ).toContainText( title );
	}
	await retryWithBackoff( async () => {
		if ( ! ( await radio.isChecked() ) ) {
			// Bounded so a blocked click fails into the next retry.
			await label.click( { timeout: 5000 } );
		}
		await expect( radio ).toBeChecked( { timeout: 5000 } );
	} );
};

/**
 * Select a payment method on the shortcode checkout and confirm it took.
 *
 * Selecting a gateway triggers an update_checkout refresh that swaps the
 * payment fragment and re-checks the method selected when the request was
 * sent, reverting a click that races it. The refresh starts a beat after the
 * click, so wait for the overlay to appear (tolerating a missed fast cycle)
 * and clear, then verify the radio.
 *
 * @param {Page}   page      Playwright page fixture.
 * @param {string} gatewayId The gateway ID, e.g. `stripe_us_bank_account`.
 * @param {string} [title]   The title the option must show, e.g. `ACH Direct Debit`.
 */
export const selectShortcodePaymentMethod = async (
	page,
	gatewayId,
	title
) => {
	const radio = page.locator( `#payment_method_${ gatewayId }` );
	const label = page.locator( `label[for='payment_method_${ gatewayId }']` );
	const overlay = page.locator( '.blockUI.blockOverlay' ).first();
	await label.waitFor( { state: 'visible' } );
	if ( title ) {
		await expect( label ).toContainText( title );
	}
	await retryWithBackoff( async () => {
		if ( ! ( await radio.isChecked() ) ) {
			// Bounded so a blocked click fails into the next retry.
			await label.click( { timeout: 5000 } );
		}
		await overlay
			.waitFor( { state: 'visible', timeout: 5000 } )
			.catch( () => {} );
		await overlay.waitFor( { state: 'hidden' } );
		await expect( radio ).toBeChecked();
		await expect(
			page.locator( `.payment_box.payment_method_${ gatewayId }` )
		).toBeVisible();
	} );
};

/**
 * Set up the checkout page for ACH payment.
 * @param {Page} page Playwright page fixture.
 * @param {string} checkoutType The type of checkout ('blocks' or 'shortcode').
 */
export const setupACHCheckout = async ( page, checkoutType = 'blocks' ) => {
	await emptyCart( page );
	await setupCart( page );

	const rawIframeSelector = 'iframe[src*="elements-inner-payment"]';
	let iframeSelector;
	let paymentMethodContentSelector;

	if ( checkoutType === 'blocks' ) {
		paymentMethodContentSelector =
			'#radio-control-wc-payment-method-options-stripe_us_bank_account__content';
		iframeSelector = `${ paymentMethodContentSelector } ${ rawIframeSelector }`;

		await setupBlocksCheckout(
			page,
			config.get( 'addresses.customer.billing' )
		);

		await selectBlocksPaymentMethod(
			page,
			'stripe_us_bank_account',
			'ACH Direct Debit'
		);
	} else {
		paymentMethodContentSelector =
			'.wc_payment_method.payment_method_stripe_us_bank_account';
		iframeSelector = `${ paymentMethodContentSelector } ${ rawIframeSelector }`;

		await setupShortcodeCheckout(
			page,
			config.get( 'addresses.customer.billing' )
		);

		await selectShortcodePaymentMethod(
			page,
			'stripe_us_bank_account',
			'ACH Direct Debit'
		);
	}

	await expect( page.locator( paymentMethodContentSelector ) ).toBeVisible();
	await waitForStripeReady( page, iframeSelector );

	// Click "Test Institution" with retry logic
	await retryWithBackoff( async () => {
		const testInstitutionButton = page
			.frameLocator( iframeSelector )
			.getByTestId( 'featured-institution-default_oauth' )
			.first();

		await expect( testInstitutionButton ).toBeVisible();
		await testInstitutionButton.dispatchEvent( 'click' );
	} );
};

/**
 * Interact with the Stripe Elements iframe to fill in the bank details.
 * @param {Page} page Playwright page fixture.
 */
export const fillACHBankDetails = async ( page ) => {
	const frame = page
		.frameLocator( 'iframe[name^="__privateStripeFrame"]' )
		.first();

	// Stripe can leave the previous panel visible with disabled controls.
	const enabledButtons = frame.getByRole( 'button', { disabled: false } );
	const consentButton = frame
		.getByTestId( 'agree-button' )
		.and( enabledButtons )
		.filter( { visible: true } )
		.first();
	const guestButton = frame
		.getByTestId( 'pre-auth-networking-and-consent-guest' )
		.or( frame.getByTestId( 'link-not-now-button' ) )
		.and( enabledButtons )
		.filter( { visible: true } )
		.first();
	const continueButton = frame
		.getByTestId( 'continue-button' )
		.and( enabledButtons )
		.filter( { visible: true } )
		.first();

	// Use an anchored prefix to exclude disputed accounts in both test-bank layouts.
	const successAccount = frame
		.getByRole( 'radio', { name: /^Success ••••/ } )
		.or( frame.getByRole( 'button', { name: 'Success ••••' } ) );

	// Guest sign-in can precede bank consent. Handle one screen at a time so
	// an earlier waiter cannot click a control on a later screen.
	let previousControlId;
	for ( let step = 0; step < 4; step++ ) {
		await expect(
			successAccount
				.or( guestButton )
				.or( consentButton )
				.or( continueButton )
				.filter( { visible: true } )
				.first()
		).toBeVisible();
		if ( await successAccount.isVisible() ) {
			break;
		}
		let action = continueButton;
		if ( await guestButton.isVisible() ) {
			action = guestButton;
		} else if ( await consentButton.isVisible() ) {
			action = consentButton;
		}
		// Bind this wait to the chosen control, not the next guest-action variant.
		const controlId = await action.getAttribute( 'data-testid' );
		expect( controlId, 'ACH consent flow did not advance' ).not.toBe(
			previousControlId
		);
		previousControlId = controlId;
		const clickedControl = frame
			.getByTestId( controlId )
			.and( enabledButtons )
			.filter( { visible: true } )
			.first();
		await clickedControl.click();
		await expect( clickedControl ).toHaveCount( 0 );
	}

	// Select the success account; its radio may already be selected.
	await expect( successAccount ).toBeVisible();
	await successAccount.click();

	// Click Connect account button
	let button = frame
		.getByTestId( 'select-button' )
		.or( frame.getByRole( 'button', { name: 'Connect account' } ) );
	await expect( button ).toBeVisible();
	await button.click();

	// If link registration did not load when starting the flow, it will appear here.
	await Promise.race( [
		frame
			.getByTestId( 'link-not-now-button' )
			.waitFor( { state: 'visible' } )
			.then( async () => {
				await frame.getByTestId( 'link-not-now-button' ).click();
			} ),
		frame.getByTestId( 'done-button' ).waitFor( { state: 'visible' } ),
	] );

	// Click the done button with retry logic
	button = frame.getByTestId( 'done-button' );
	await expect( button ).toBeVisible();
	await button.click();
};

/**
 * Set up the checkout page for ACSS payment.
 *
 * @param {Page} page Playwright page fixture.
 * @param {string} checkoutType The type of checkout ('blocks' or 'shortcode').
 * @param {Object} blocksOptions Readiness options passed to setupBlocksCheckout().
 */
export const setupACSSCheckout = async (
	page,
	checkoutType = 'blocks',
	blocksOptions = {}
) => {
	await emptyCart( page );
	await setupCart( page );

	if ( checkoutType === 'blocks' ) {
		await setupBlocksCheckout(
			page,
			config.get( 'addresses.customer_canada.billing' ),
			blocksOptions
		);

		await selectBlocksPaymentMethod(
			page,
			'stripe_acss_debit',
			'Pre-Authorized Debit'
		);
	} else {
		await setupShortcodeCheckout(
			page,
			config.get( 'addresses.customer_canada.billing' )
		);

		await selectShortcodePaymentMethod(
			page,
			'stripe_acss_debit',
			'Pre-Authorized Debit'
		);

		// The element mounts into the swapped-in fragment only after a fresh
		// intent is created; submitting before that fails Stripe's validation
		// ("Please provide your full name."). Match the payment iframe, not
		// Stripe's earlier-loading helper iframes.
		await waitForStripeReady(
			page,
			'.payment_box.payment_method_stripe_acss_debit iframe[src*="elements-inner-payment"]',
			30000
		);
	}
};

/**
 * Set up the checkout page for Optimized Checkout (OC).
 *
 * @param {Page} page Playwright page fixture.
 * @param {string} checkoutType The type of checkout ('blocks' or 'shortcode').
 * @param {Object} options Optional configuration parameters.
 * @param {number} options.timeout Timeout in milliseconds for waiting operations (default: 10000).
 * @param {boolean} options.skipCartSetup Skip cart setup if it's already configured (default: false).
 * @param {Object} options.billingDetails Billing data in the test-data format.
 * @param {boolean} options.skipBillingCountry Skip the WooCommerce billing country field.
 * @returns {Promise<void>} Resolves when setup is complete.
 * @throws {Error} If iframe cannot be found or initialization fails.
 */
export const setupOptimizedCheckout = async (
	page,
	checkoutType = 'blocks',
	options = { timeout: 10000, skipCartSetup: false }
) => {
	if ( ! options.skipCartSetup ) {
		await emptyCart( page );
		await setupCart( page );
	}

	const selectors = {
		blocks: {
			iframe: '#radio-control-wc-payment-method-options-stripe__content iframe[name^="__privateStripeFrame"]',
			container:
				'#radio-control-wc-payment-method-options-stripe__content',
		},
		shortcode: {
			iframe: '#wc-stripe-upe-form .StripeElement iframe[name^="__privateStripeFrame"]',
			container: '#wc-stripe-upe-form',
		},
	};
	const billingDetails =
		options.billingDetails ?? config.get( 'addresses.customer.billing' );

	try {
		// Set up appropriate checkout type
		if ( checkoutType === 'blocks' ) {
			await setupBlocksCheckout( page, billingDetails, {
				paymentFrameSelector: selectors.blocks.iframe,
				timeout: options.timeout,
			} );
		} else {
			await setupShortcodeCheckout( page, billingDetails, options );
		}

		// Get the correct selectors for this checkout type
		const currentSelectors = selectors[ checkoutType ];
		if ( ! currentSelectors ) {
			throw new Error(
				`Invalid checkout type: ${ checkoutType }. Must be 'blocks' or 'shortcode'.`
			);
		}

		const paymentFrame = await getOCPaymentFrame(
			page,
			currentSelectors.iframe,
			options.timeout
		);

		// Optional for Adaptive Pricing, whose element renders differently
		// across flows; fillOCDetails() expands the Card row when needed.
		if ( options.cardSelectionOptional ) {
			await paymentFrame
				.locator(
					'[role="button"]:has-text("Card"), button:has-text("Card")'
				)
				.first()
				.click( { timeout: 5000 } )
				.catch( () => {} );
		} else {
			await paymentFrame.getByRole( 'button', { name: 'Card' } ).click();
		}
	} catch ( error ) {
		throw new Error(
			`Failed to set up Optimized Checkout: ${ error.message }`
		);
	}
};

/**
 * Interact with the Stripe Elements iframe to fill in the ACSS details.
 *
 * @param {Page} page Playwright page fixture.
 */
export const fillACSSDetails = async ( page ) => {
	const outerFrameElement = await page
		.locator( 'iframe[name^="__privateStripeFrame"]' )
		.first();

	// Stripe's bank account dialog opens only after the checkout request
	// round-trips and Stripe confirms the intent, which can take well over 5s.
	await expect( outerFrameElement ).toBeVisible( { timeout: 20000 } );

	const outerFrame = await outerFrameElement.contentFrame();
	const innerFrameElement = await outerFrame
		.locator( 'iframe[title="Link an ACSS Debit account"]' )
		.first();

	// Wait for the inner iframe to be present.
	await expect( innerFrameElement ).toBeVisible( { timeout: 20000 } );

	const innerFrame = await innerFrameElement.contentFrame();

	// Wait for Agree button to be visible.
	await expect(
		innerFrame.getByRole( 'button', { name: 'Agree' } )
	).toBeVisible();

	await page.waitForTimeout( 1000 );

	// Agree, simulate successful payment, and agree again.
	await innerFrame.getByRole( 'button', { name: 'Agree' } ).click();

	await innerFrame.getByText( 'Simulate successful' ).click();

	await innerFrame.getByRole( 'button', { name: 'Agree' } ).click();
};

/**
 * Handles the 3DS challenge on the checkout page.
 * @param {Page} page Playwright page fixture.
 * @param {string} action The action to take on the challenge modal.
 */
export async function handleCheckout3DSChallenge( page, action = 'authorize' ) {
	const outerFrameLocator = page
		.locator( 'iframe[name^="__privateStripeFrame"]' )
		.contentFrame()
		.first();
	const innerFrameLocator = outerFrameLocator.frameLocator(
		'iframe[name="stripe-challenge-frame"]'
	);

	// Wait for the challenge modal to be ready -- the inner frame is "visible"
	// and the loading indicator is hidden.
	await expect( innerFrameLocator.owner() ).toBeVisible();
	await expect(
		outerFrameLocator.locator( '.LightboxModalLoadingIndicator' )
	).toBeHidden();

	const buttonName = action === 'authorize' ? 'Complete' : 'Fail';
	await expect(
		innerFrameLocator.getByRole( 'button', { name: buttonName } )
	).toBeVisible();
	await innerFrameLocator.getByRole( 'button', { name: buttonName } ).click();

	if ( action === 'fail' ) {
		await expect( innerFrameLocator.owner() ).toBeHidden();
	}
}

/**
 * Ticks the "Save payment information" checkbox on the Blocks checkout.
 *
 * Under block themes the checkbox sits below the fold and the page is still
 * scrolling when Playwright aims a physical click, so the click lands beside
 * the checkbox and is lost without an error. A dispatched click cannot miss.
 *
 * @param {Page} page Playwright page fixture.
 */
export async function tickSavePaymentMethodBlocks( page ) {
	const checkbox = page.locator(
		'.wc-block-components-payment-methods__save-card-info input[type="checkbox"]'
	);
	// A dispatched click also lands on a hidden element, and the plugin hides
	// this checkbox when Link handles saving, so check a shopper could use it.
	await expect( checkbox ).toBeVisible();
	await expect( checkbox ).toBeEnabled();
	await checkbox.dispatchEvent( 'click' );
	await expect( checkbox ).toBeChecked();

	// Ticking triggers an elements.update() with setup_future_usage and the
	// payment element reloads; submitting while it reloads sends no payment
	// details. Wait for the selected method's own element, not Stripe's
	// earlier-loading helper iframes.
	const selectedMethodId = await page
		.locator(
			'input[name="radio-control-wc-payment-method-options"]:checked'
		)
		.getAttribute( 'id' );
	await waitForStripeReady(
		page,
		`#${ selectedMethodId }__content iframe[src*="elements-inner-payment"]`
	);
}

/**
 * This roundabout way of clicking the Place Order button is an
 * attempt to reduce the flakiness.
 * @param {Page} page Playwright page fixture.
 */
export async function clickPlaceOrder( page, label = 'Place order' ) {
	const placeOrderButton = page.getByRole( 'button', { name: label } );

	await expect( placeOrderButton ).toBeEnabled();

	// Dispatch a click event, instead of clicking the button directly,
	// to reduce "missed" clicks.
	await placeOrderButton.dispatchEvent( 'click' );

	// If we click the Place button too fast, we might sometimes get an error.
	// One way to handle this is to always wait a few seconds before clicking Place order.
	// But that would make the test flaky and slows down the test suite. So instead,
	// we check if the error message is present and if it is, we dispatch the click event again.
	const errorElement = page
		.getByLabel( 'Checkout' )
		.getByText( 'Your payment information is' );
	if ( await errorElement.isVisible() ) {
		await placeOrderButton.dispatchEvent( 'click' );
	}
}

/**
 * Error notices under both classic and block-theme markup.
 *
 * @param {Page} page Playwright page fixture.
 * @returns {import('@playwright/test').Locator} Locator matching all error notices.
 */
export function getErrorNotices( page ) {
	return page.locator(
		'.woocommerce-error, .wc-block-components-notice-banner.is-error'
	);
}

/**
 * Success notices under both classic and block-theme markup.
 *
 * @param {Page} page Playwright page fixture.
 * @returns {import('@playwright/test').Locator} Locator matching all success notices.
 */
export function getSuccessNotices( page ) {
	return page.locator(
		'.woocommerce-message, .wc-block-components-notice-banner.is-success'
	);
}

/**
 * Info notices under both classic and block-theme markup.
 *
 * @param {Page} page Playwright page fixture.
 * @returns {import('@playwright/test').Locator} Locator matching all info notices.
 */
export function getInfoNotices( page ) {
	return page.locator(
		'.woocommerce-info, .wc-block-components-notice-banner.is-info'
	);
}

/**
 * Handles the Cash App Pay payment on the checkout page.
 * @param {Page} page Playwright page fixture.
 */
export async function handleCheckoutCashAppPay(
	page,
	paymentElementSelector = '#wc-stripe_cashapp-upe-form'
) {
	await page.getByText( 'Cash App Pay' ).click();
	await expect(
		page
			.frameLocator(
				`${ paymentElementSelector } iframe[name^="__privateStripeFrame"]`
			)
			.locator( '.__PrivateStripeElementLoader' )
	).toBeHidden();
	await expect(
		page
			.frameLocator(
				`${ paymentElementSelector } iframe[name^="__privateStripeFrame"]`
			)
			.getByText( 'Cash App Pay selected.' )
	).toBeVisible();
	await clickPlaceOrder( page );

	// Expect a modal to appear
	const simulateScanButton = await page
		.locator( 'iframe[name^="__privateStripeFrame"]' )
		.contentFrame()
		.first()
		.frameLocator( 'iframe[title="QR Code Instructions"]' )
		.getByRole( 'button', { name: 'Simulate scan' } );

	const context = await page.context();
	const [ paymentPage ] = await Promise.all( [
		context.waitForEvent( 'page' ),
		simulateScanButton.dispatchEvent( 'click' ),
	] );

	await paymentPage.waitForLoadState();
	await paymentPage
		.getByRole( 'link', { name: 'Authorize Test Payment' } )
		.click();
}

/**
 * Resolves the visible Stripe iframe that renders the payment UI.
 *
 * Multiple visible frames can match the selector (e.g. Adaptive Pricing adds
 * a test-mode banner frame first), so pick by content, not position.
 *
 * @param {Page}   page           Playwright page fixture.
 * @param {string} iframeSelector Selector matching the container's Stripe iframes.
 * @param {number} timeout        How long to wait for the payment frame, in ms.
 * @return {FrameLocator} The payment frame.
 */
const getOCPaymentFrame = async ( page, iframeSelector, timeout = 10000 ) => {
	const candidates = page
		.locator( iframeSelector )
		.filter( { visible: true } );
	await candidates.first().waitFor( { state: 'visible', timeout } );

	const deadline = Date.now() + timeout;
	do {
		const count = await candidates.count();
		for ( let i = 0; i < count; i++ ) {
			const frame = candidates.nth( i ).contentFrame();
			const isPaymentUI = await frame
				.locator(
					'[name="number"], [role="button"]:has-text("Card"), button:has-text("Card")'
				)
				.first()
				.isVisible()
				.catch( () => false );
			if ( isPaymentUI ) {
				return frame;
			}
		}
		await page.waitForTimeout( 250 );
	} while ( Date.now() < deadline );

	// Fall back so the caller's own failure message names the missing field.
	return candidates.first().contentFrame();
};

/**
 * Ensure the Card method is the one selected in the Optimized Checkout (OC)
 * payment element, and return the element's iframe.
 *
 * @param {Page} page Playwright page fixture.
 * @param {string} checkoutType The type of checkout ('blocks' or 'shortcode').
 * @returns {Promise<FrameLocator>} The OC payment element frame.
 */
export const selectOCCardMethod = async ( page, checkoutType = 'blocks' ) => {
	const iframeSelector =
		checkoutType === 'blocks'
			? '#radio-control-wc-payment-method-options-stripe__content iframe[name^="__privateStripeFrame"]'
			: '#wc-stripe-upe-form .StripeElement iframe[name^="__privateStripeFrame"]';

	const paymentFrame = await getOCPaymentFrame( page, iframeSelector );

	// Expand the Card row if needed: the initial selection follows Stripe's
	// ranking and is not guaranteed to be Card.
	if ( ! ( await paymentFrame.locator( '[name="number"]' ).isVisible() ) ) {
		await paymentFrame
			.locator(
				'[role="button"]:has-text("Card"), button:has-text("Card")'
			)
			.first()
			.click();
	}

	return paymentFrame;
};

/**
 * Fill in the payment details for Optimized Checkout (OC).
 *
 * @param {Page} page Playwright page fixture.
 * @param {Object} card The CC info in the format provided on the test-data.
 * @param {string} checkoutType The type of checkout ('blocks' or 'shortcode').
 * @param {Object} options Optional payment details.
 * @param {string} options.billingCountry Country collected by Stripe.
 */
export const fillOCDetails = async (
	page,
	card,
	checkoutType = 'blocks',
	options = {}
) => {
	const paymentFrame = await selectOCCardMethod( page, checkoutType );

	// Fill in test card details
	await paymentFrame.locator( '[name="number"]' ).fill( card.number );
	await paymentFrame
		.locator( '[name="expiry"]' )
		.fill( card.expires.month + card.expires.year );
	await paymentFrame.locator( '[name="cvc"]' ).fill( card.cvc );

	if ( options.billingCountry ) {
		await paymentFrame
			.locator( '[name="country"]' )
			.selectOption( options.billingCountry );
	}

	// For emails Link doesn't recognize, it offers signup with "Save my
	// information" pre-checked, which requires a mobile number the tests
	// don't fill and blocks the payment; opt out instead. Best-effort:
	// mandatory-save flows (e.g. subscriptions) render the checkbox only
	// transiently before re-rendering without it, so it can disappear
	// between the check and the uncheck.
	const linkSaveInfo = paymentFrame.getByRole( 'checkbox', {
		name: 'Save my information for faster checkout',
	} );
	if (
		await linkSaveInfo.isChecked( { timeout: 5000 } ).catch( () => false )
	) {
		await linkSaveInfo.uncheck( { timeout: 5000 } ).catch( () => {} );
	}
};

/**
 * Fill BLIK payment details in the checkout form.
 * @param {import('@playwright/test').Page} page
 * @param {string} code (optional) 6-digit BLIK code to use. Defaults to '123456'.
 */
export const fillBLIKDetails = async ( page, code = '123456' ) => {
	// Assumes the BLIK code input has a label or placeholder containing 'BLIK code'.
	await page.getByLabel( /blik code/i ).fill( code );
};

/**
 * Set up the checkout page for BECS payment.
 *
 * @param {Page} page Playwright page fixture.
 * @param {string} checkoutType The type of checkout ('blocks' or 'shortcode').
 */
export const setupBECSCheckout = async ( page, checkoutType = 'blocks' ) => {
	await emptyCart( page );
	await setupCart( page );

	if ( checkoutType === 'blocks' ) {
		// On block checkout page for Australian address, there is no city, instead there are a suburbs.
		// In the backend we keep this suburb value in the city field.
		// In 'setupBlocksCheckout' we find the elemnts by their labels. As there is no city field on the block checkout page,
		// we remove the city field from the billing details to prevent the 'setupBlocksCheckout' from failing when waiting for the city field
		// and add the suburb value to the city field.
		const billingDetails = {
			...config.get( 'addresses.customer_australia.billing' ),
			suburb: config.get( 'addresses.customer_australia.billing' ).city,
		};
		delete billingDetails.city;

		await setupBlocksCheckout( page, billingDetails );

		// Select BECS in blocks checkout.
		const becsLabel = page
			.locator( 'label' )
			.filter( { hasText: 'BECS Direct Debit' } );
		await becsLabel.waitFor( { state: 'visible' } );
		await becsLabel.dispatchEvent( 'click' );
	} else {
		await setupShortcodeCheckout(
			page,
			config.get( 'addresses.customer_australia.billing' )
		);

		// Select BECS in shortcode checkout.
		const becsLabel = page.getByText( 'BECS Direct Debit' );
		await becsLabel.waitFor( { state: 'visible' } );
		await becsLabel.dispatchEvent( 'click' );
		const frameHandle = await page.waitForSelector(
			'.payment_method_stripe_au_becs_debit iframe[name^="__privateStripeFrame"]'
		);
		const stripeFrame = await frameHandle.contentFrame();

		// Wait for the BECS form fields to be available.
		await expect(
			stripeFrame.locator( '[name="auBankAccountNumber"]' )
		).toBeVisible( { timeout: 30000 } );
	}
};

/**
 * Interact with the Stripe Elements iframe to fill in the BECS details.
 *
 * @param {Page} page Playwright page fixture.
 */
export const fillBECSDetails = async ( page, checkoutType = 'blocks' ) => {
	let frameHandle;
	if ( checkoutType === 'shortcode' ) {
		frameHandle = await page.waitForSelector(
			'.wc_payment_method.payment_method_stripe_au_becs_debit iframe[src*="elements-inner-payment"]'
		);
	} else {
		frameHandle = await page.waitForSelector(
			'#radio-control-wc-payment-method-options-stripe_au_becs_debit__content iframe[src*="elements-inner-payment"]'
		);
	}

	const stripeFrame = await frameHandle.contentFrame();

	// Wait for the BECS form fields to be available.
	await expect(
		stripeFrame.locator( '[name="auBankAccountNumber"]' )
	).toBeVisible( { timeout: 30000 } );

	await stripeFrame
		.locator( '[name="auBankAccountNumber"]' )
		.fill( '000123456' );
	await stripeFrame.locator( '[name="auBsb"]' ).fill( '000000' );
};

/**
 * Set up the checkout page for Affirm payment.
 *
 * @param {Page} page Playwright page fixture.
 * @param {string} checkoutType The type of checkout ('blocks' or 'shortcode').
 */
export const setupAffirmCheckout = async ( page, checkoutType = 'blocks' ) => {
	// Affirm is only available when the price is above $50.
	const lineItems = [ [ config.get( 'products.simple.slug' ), 5 ] ];

	await emptyCart( page );
	await setupCart( page, lineItems );

	const isBlocks = checkoutType === 'blocks';

	// Fill billing details
	const billingDetails = config.get( 'addresses.customer.billing' );
	if ( isBlocks ) {
		await setupBlocksCheckout( page, billingDetails );
	} else {
		await setupShortcodeCheckout( page, billingDetails );
	}

	// Wait for the payment method selector to be available
	if ( isBlocks ) {
		await selectBlocksPaymentMethod( page, 'stripe_affirm', 'Affirm' );
		await expect(
			page
				.frameLocator(
					'#radio-control-wc-payment-method-options-stripe_affirm__content iframe[name^="__privateStripeFrame"]'
				)
				.getByTestId( 'next-action-text' )
		).toBeAttached();
	} else {
		await selectShortcodePaymentMethod( page, 'stripe_affirm', 'Affirm' );
		await expect(
			page
				.frameLocator(
					'.payment_method_stripe_affirm iframe[src*="elements-inner-payment"]'
				)
				.getByTestId( 'next-action-text' )
		).toBeAttached();
	}
};

/**
 * Set up the checkout page for Klarna payment.
 *
 * @param {Page} page Playwright page fixture.
 * @param {string} checkoutType The type of checkout ('blocks' or 'shortcode').
 */
export const setupKlarnaCheckout = async ( page, checkoutType = 'blocks' ) => {
	await emptyCart( page );
	await setupCart( page );

	const isBlocks = checkoutType === 'blocks';

	// Fill billing details
	const billingDetails = config.get( 'addresses.customer.billing' );
	if ( isBlocks ) {
		await setupBlocksCheckout( page, billingDetails );
	} else {
		await setupShortcodeCheckout( page, billingDetails );
	}

	// Wait for the payment method selector to be available
	if ( isBlocks ) {
		await selectBlocksPaymentMethod( page, 'stripe_klarna', 'Klarna' );
		await expect(
			page
				.frameLocator(
					'#radio-control-wc-payment-method-options-stripe_klarna__content iframe[name^="__privateStripeFrame"]'
				)
				.getByTestId( 'next-action-text' )
		).toBeVisible();
	} else {
		await selectShortcodePaymentMethod( page, 'stripe_klarna', 'Klarna' );
		await expect(
			page
				.frameLocator(
					'.payment_method_stripe_klarna iframe[src*="elements-inner-payment"]'
				)
				.getByTestId( 'next-action-text' )
		).toBeVisible();
	}
};

/**
 * Helper method to extract the order ID from a WooCommerce "Order received" page URL.
 * This is used to discover a recently purchased order ID from the order-received page URL.
 *
 * @param {string} url The order-received URL (e.g. `.../order-received/123/?key=...`).
 * @returns {string} The order ID.
 */
export const getOrderIdFromOrderReceivedUrl = ( url ) =>
	url.split( 'order-received/' )[ 1 ].split( '/' )[ 0 ];

export const waitForOrderReceivedPage = async ( page ) => {
	await page.waitForURL( '**/checkout/order-received/**' );

	// By role: only classic themes add `.entry-title` to the heading.
	await expect(
		page.getByRole( 'heading', { level: 1, name: 'Order received' } )
	).toBeVisible();
};

/**
 * Order total on the order received page, under both classic and block-theme markup.
 *
 * @param {Page} page Playwright page fixture.
 * @returns {import('@playwright/test').Locator} Locator matching the order total.
 */
export const getOrderReceivedTotal = ( page ) =>
	page.locator(
		'.woocommerce-order-overview__total, .wc-block-order-confirmation-summary-list-item:has-text("Total:")'
	);

/**
 * Wait for the order received page to load and optionally confirm the expected total amount was charged.
 *
 * @param {Browser} browser       Playwright browser fixture.
 * @param {Page}    page          Playwright page fixture.
 * @param {string}  expectedTotal The expected total amount of the order.
 */
export const waitForOrderReceivedPageAndConfirmExpectedTotal = async (
	browser,
	page,
	expectedTotal
) => {
	await waitForOrderReceivedPage( page );

	const orderId = getOrderIdFromOrderReceivedUrl( page.url() );

	await verifyOrderChargedAmount( browser, orderId, expectedTotal );
};
