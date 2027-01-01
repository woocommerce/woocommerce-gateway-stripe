import { getSharedStripeInstance } from '../../stripe-utils/shared-stripe-instance';
import { getStripeDevWidgetOptions } from '../../stripe-utils/get-stripe-dev-widget-options';

const normalizeAmount = ( amount, currencyDecimals ) => {
	const amountInMinorUnits = Number( amount ) * 10 ** currencyDecimals;
	const minorUnitAmount =
		currencyDecimals === 0
			? Math.trunc( amountInMinorUnits )
			: Math.round( amountInMinorUnits );

	// Stripe only accepts amounts divisible by ten for three-decimal currencies.
	return currencyDecimals === 3
		? minorUnitAmount - ( minorUnitAmount % 10 )
		: minorUnitAmount;
};

function mountPaymentMethodMessaging() {
	const container = document.querySelector( '.wc-stripe-bnpl-messaging' );
	const config = window.wc_stripe_payment_method_messaging;
	const key = config?.key;

	if ( ! container || ! key || ! config?.paymentMethodTypes?.length ) {
		return;
	}

	const variationsForm = window.jQuery?.(
		'.variations_form[data-product_variations]'
	);
	if ( variationsForm?.length ) {
		const variationId = variationsForm.find( 'input.variation_id' ).val();
		container.hidden = ! variationId || variationId === '0';
	}

	const stripe = getSharedStripeInstance( key, {
		locale: config.locale,
		...getStripeDevWidgetOptions(),
	} );

	const messaging = stripe.elements().create( 'paymentMethodMessaging', {
		amount: Number( config.amount ),
		currency: config.currency,
		paymentMethodTypes: config.paymentMethodTypes,
		...( config.countryCode && { countryCode: config.countryCode } ),
	} );

	messaging.mount( container );

	if ( ! variationsForm?.length ) {
		return;
	}

	variationsForm
		.on( 'found_variation.wcStripeMessaging', ( _event, variation ) => {
			container.hidden = false;
			messaging.update( {
				amount: normalizeAmount(
					variation.display_price,
					config.currencyDecimals
				),
			} );
		} )
		.on( 'reset_data.wcStripeMessaging', () => {
			container.hidden = true;
			messaging.update( { amount: Number( config.amount ) } );
		} );
}

mountPaymentMethodMessaging();
