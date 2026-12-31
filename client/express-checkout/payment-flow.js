import jQuery from 'jquery';
import {
	getBillingAddressData,
	getErrorMessageFromNotice,
	getExpressCheckoutErrorMessage,
	getShippingAddressData,
	normalizeOrderData,
} from './utils';
import { __ } from '@wordpress/i18n';

/**
 * Handles exceptions thrown during the payment flow by extracting a human-readable
 * error message and calling the abort payment callback.
 *
 * @param {Object}   event        The Stripe express checkout event.
 * @param {Object}   exception    The error or exception that was thrown.
 * @param {Function} abortPayment Callback to abort the payment with an error message.
 * @return {*} The result of calling abortPayment.
 */
const handlePaymentFlowException = ( event, exception, abortPayment ) => {
	let errorMessage;

	if ( exception.code === 'rest_invalid_param' && exception.data?.params ) {
		// Concatenate all error messages from the params.
		const errorMessages = Object.values( exception.data.params );
		errorMessage = errorMessages.join( '\n' );
	} else if ( exception.message ) {
		errorMessage = exception.message;
	} else {
		const paymentDetailsErrorMessage =
			exception.payment_result?.payment_details.find(
				( detail ) => detail.key === 'errorMessage'
			)?.value;
		if ( paymentDetailsErrorMessage ) {
			errorMessage = paymentDetailsErrorMessage;
		}
	}

	if (
		exception.code === 'wc_stripe_express_checkout_missing_required_fields'
	) {
		// Field labels are plain text, not a notice: parsing them as HTML would
		// truncate the message at anything tag-like in a label.
		return abortPayment(
			event,
			getExpressCheckoutErrorMessage( errorMessage ),
			{
				linkToCheckout: exception.data?.link_to_checkout === true,
			}
		);
	}

	return abortPayment(
		event,
		getExpressCheckoutErrorMessage(
			getErrorMessageFromNotice( errorMessage )
		)
	);
};

const getUsableAddress = ( address ) =>
	address !== null &&
	typeof address === 'object' &&
	! Array.isArray( address )
		? address
		: {};

/**
 * Starts the address normalization request so it runs while Stripe tokenizes
 * the payment details: it reads only the wallet event, never the Stripe IDs.
 *
 * @param {Object} api   The WCStripeAPI instance.
 * @param {Object} event The Stripe express checkout event.
 * @return {Promise<Object>} The normalization response.
 */
const startAddressNormalization = ( api, event ) => {
	const request = Promise.resolve(
		api.expressCheckoutNormalizeAddress(
			getBillingAddressData( event ),
			getShippingAddressData( event )
		)
	);
	// A failed tokenization aborts before anything awaits this request, which
	// would leave its rejection unhandled. Callers still await `request` itself.
	request.catch( () => {} );
	return request;
};

/**
 * Creates or pays for an order using the Express Checkout payment data,
 * applying the normalized addresses before submission.
 *
 * @param {Object}  params
 * @param {Object}  params.api                      The WCStripeAPI instance.
 * @param {Object}  params.event                    The Stripe express checkout event.
 * @param {Promise} params.normalizedAddressPromise The in-flight address normalization request.
 * @param {string}  params.paymentMethodId          The Stripe payment method ID (manual flow).
 * @param {string}  params.confirmationTokenId      The Stripe confirmation token ID (token flow).
 * @param {number}  params.order                    The WooCommerce order ID when paying for an existing order.
 * @param {Object}  params.orderDetails             Additional order details (e.g. order key, billing email).
 * @return {Promise<{result: string, errorMessage: string|undefined, redirect: string}>} The order result.
 */
const processOrder = async ( {
	api,
	event,
	normalizedAddressPromise,
	paymentMethodId,
	confirmationTokenId,
	order = 0,
	orderDetails = {},
} ) => {
	let orderResponse;

	const normalizedOrderData = normalizeOrderData( {
		event,
		paymentMethodId,
		confirmationTokenId,
	} );

	const normalizedAddress = await normalizedAddressPromise;

	// Merge rather than replace: the response can carry no usable address at all,
	// and replacing with `undefined` would drop the keys from the Store API request
	normalizedOrderData.billing_address = {
		...normalizedOrderData.billing_address,
		...getUsableAddress( normalizedAddress?.billing_address ),
	};
	normalizedOrderData.shipping_address = {
		...normalizedOrderData.shipping_address,
		...getUsableAddress( normalizedAddress?.shipping_address ),
	};

	if ( order ) {
		orderResponse = await api.expressCheckoutECEPayForOrder(
			order,
			orderDetails,
			normalizedOrderData
		);
	} else {
		orderResponse =
			await api.expressCheckoutECECreateOrder( normalizedOrderData );
	}

	// Extract redirect URL from payment_details if redirect_url is empty
	let redirectUrl = orderResponse?.payment_result?.redirect_url;
	if ( ! redirectUrl ) {
		const redirectDetail =
			orderResponse?.payment_result?.payment_details?.find(
				( detail ) => detail.key === 'redirect'
			);
		redirectUrl = redirectDetail?.value || '';
	}

	return {
		result: orderResponse?.payment_result?.payment_status,
		errorMessage: orderResponse?.payment_result?.payment_details?.find(
			( detail ) => detail.key === 'errorMessage'
		)?.value,
		redirect: redirectUrl,
		returnUrl: orderResponse?.payment_result?.payment_details?.find(
			( detail ) => detail.key === 'stripe_confirm_return_url'
		)?.value,
	};
};

/**
 * Handles the Express Checkout payment flow using manual payment method creation.
 * Creates a Stripe payment method from the Elements, submits the order, then confirms
 * any pending payment intent.
 *
 * @param {Object}   params
 * @param {Object}   params.api             The WCStripeAPI instance.
 * @param {Object}   params.stripe          The Stripe.js instance.
 * @param {Object}   params.elements        The Stripe Elements instance.
 * @param {Function} params.completePayment Callback to complete the payment with a redirect URL.
 * @param {Function} params.abortPayment    Callback to abort the payment with an error message.
 * @param {Object}   params.event           The Stripe express checkout event.
 * @param {number}   params.order           The WooCommerce order ID when paying for an existing order.
 * @param {Object}   params.orderDetails    Additional order details.
 * @return {Promise<void>} Resolves when the payment flow has completed or been aborted.
 */
export const handleManualPaymentMethodFlow = async ( {
	api,
	stripe,
	elements,
	completePayment,
	abortPayment,
	event,
	order = 0,
	orderDetails = {},
} ) => {
	try {
		const normalizedAddressPromise = startAddressNormalization(
			api,
			event
		);

		const { paymentMethod, error } = await stripe.createPaymentMethod( {
			elements,
		} );

		if ( error ) {
			return abortPayment(
				event,
				getExpressCheckoutErrorMessage( error.message )
			);
		}

		// Kick off checkout processing step.
		const { result, errorMessage, redirect, returnUrl } =
			await processOrder( {
				api,
				event,
				normalizedAddressPromise,
				paymentMethodId: paymentMethod.id,
				order,
				orderDetails,
			} );

		if ( result !== 'success' ) {
			return abortPayment(
				event,
				getExpressCheckoutErrorMessage(
					getErrorMessageFromNotice( errorMessage )
				)
			);
		}

		const confirmationRequest = api.confirmIntent(
			redirect,
			null,
			returnUrl
		);

		// `true` means there is no intent to confirm.
		if ( confirmationRequest === true ) {
			completePayment( redirect );
		} else {
			const { request } = confirmationRequest;
			const redirectUrl = await request;

			completePayment( redirectUrl );
		}
	} catch ( e ) {
		return handlePaymentFlowException( event, e, abortPayment );
	}
};

/**
 * Handles the Express Checkout payment flow using a Stripe confirmation token.
 * Creates a confirmation token from the Elements, submits the order, then confirms
 * any pending payment intent.
 *
 * @param {Object}   params
 * @param {Object}   params.api             The WCStripeAPI instance.
 * @param {Object}   params.stripe          The Stripe.js instance.
 * @param {Object}   params.elements        The Stripe Elements instance.
 * @param {Function} params.completePayment Callback to complete the payment with a redirect URL.
 * @param {Function} params.abortPayment    Callback to abort the payment with an error message.
 * @param {Object}   params.event           The Stripe express checkout event.
 * @param {number}   params.order           The WooCommerce order ID when paying for an existing order.
 * @param {Object}   params.orderDetails    Additional order details.
 * @return {Promise<void>} Resolves when the payment flow has completed or been aborted.
 */
export const handleConfirmationTokenFlow = async ( {
	api,
	stripe,
	elements,
	completePayment,
	abortPayment,
	event,
	order = 0,
	orderDetails = {},
} ) => {
	try {
		const normalizedAddressPromise = startAddressNormalization(
			api,
			event
		);

		// Create a ConfirmationToken that we can use later to create and confirm the payment intent.
		const { error, confirmationToken } =
			await stripe.createConfirmationToken( {
				elements,
			} );

		if ( error ) {
			return abortPayment(
				event,
				getExpressCheckoutErrorMessage(
					getErrorMessageFromNotice( error.message )
				)
			);
		}

		const { result, errorMessage, redirect, returnUrl } =
			await processOrder( {
				api,
				event,
				normalizedAddressPromise,
				confirmationTokenId: confirmationToken.id,
				order,
				orderDetails,
			} );

		if ( result !== 'success' ) {
			return abortPayment(
				event,
				getExpressCheckoutErrorMessage(
					getErrorMessageFromNotice( errorMessage )
				)
			);
		}

		const confirmationRequest = api.confirmIntent(
			redirect,
			null,
			returnUrl
		);

		// `true` means there is no intent to confirm.
		if ( confirmationRequest === true ) {
			completePayment( redirect );
		} else {
			const { request } = confirmationRequest;
			const redirectUrl = await request;

			completePayment( redirectUrl );
		}
	} catch ( e ) {
		return handlePaymentFlowException( event, e, abortPayment );
	}
};

/**
 * Handles the Express Checkout payment flow for changing a subscription's payment method.
 * Creates a Stripe payment method from the Elements, populates the checkout form hidden
 * fields, and submits the form to let WooCommerce process the payment method change.
 *
 * @param {Object}   params
 * @param {Object}   params.stripe       The Stripe.js instance.
 * @param {Object}   params.elements     The Stripe Elements instance.
 * @param {Function} params.abortPayment Callback to abort the payment with an error message.
 * @param {Object}   params.event        The Stripe express checkout event.
 * @return {Promise<void>}  Resolves when the form has been submitted or the payment has been aborted.
 */
export const handleChangePaymentMethodFlow = async ( {
	stripe,
	elements,
	abortPayment,
	event,
} ) => {
	try {
		// Resolve the target form before talking to Stripe so we don't pay for an
		// API round-trip on shopper-facing pages where the form never renders.
		const form = jQuery( 'form#order_review, form.checkout' );
		if ( ! form.length ) {
			return abortPayment(
				event,
				__(
					'Could not find the checkout form.',
					'woocommerce-gateway-stripe'
				)
			);
		}

		const { paymentMethod, error } = await stripe.createPaymentMethod( {
			elements,
		} );

		if ( error ) {
			return abortPayment(
				event,
				getExpressCheckoutErrorMessage( error.message )
			);
		}

		// Populate the hidden fields that the UPE gateway expects.
		const paymentMethodInput = form.find(
			'input[name="wc-stripe-payment-method"]'
		);
		if ( paymentMethodInput.length ) {
			paymentMethodInput.val( paymentMethod.id );
		} else {
			form.append(
				jQuery( '<input>' )
					.attr( 'type', 'hidden' )
					.attr( 'name', 'wc-stripe-payment-method' )
					.val( paymentMethod.id )
			);
		}

		// Set the express checkout type so the backend knows this came from ECE.
		const expressTypeInput = form.find(
			'input[name="express_checkout_type"]'
		);
		if ( expressTypeInput.length ) {
			expressTypeInput.val( event.expressPaymentType ?? '' );
		} else {
			form.append(
				jQuery( '<input>' )
					.attr( 'type', 'hidden' )
					.attr( 'name', 'express_checkout_type' )
					.val( event.expressPaymentType ?? '' )
			);
		}

		// Ensure the payment method is set to stripe.
		const paymentGatewayInput = form.find(
			'input[name="payment_method"][value="stripe"]'
		);
		if ( paymentGatewayInput.length ) {
			paymentGatewayInput.prop( 'checked', true );
		}

		// Submit the form — the server-side handler processes the SetupIntent.
		form.trigger( 'submit' );
	} catch ( e ) {
		return handlePaymentFlowException( event, e, abortPayment );
	}
};
