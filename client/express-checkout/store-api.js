import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { getExpressCheckoutData } from 'wcstripe/express-checkout/utils';

/*
 * The logic in this file is complex for two reasons:
 *  - The nonces in the page markup may be stale, generally due to full-page caching for guest shoppers.
 *  - We can get fresh Store API nonces from responses to Store API requests, but we need an explicit (re)fetch
 *     of the express checkout nonce in that case, as the server code treats an invalid express checkout nonce
 *     as a normal checkout request.
 */

/**
 * Nonces from HTTP responses from after the initial page render. These nonces
 * are preferred over the render-time nonces in the page data, as the render-time
 * nonces can be stale due to full-page caching or due to the Store API logging
 * the shopper in during the checkout process.
 */
const refreshedNonces = {};

let refreshNonces = null;

let warnedAboutMissingRefresher = false;

/**
 * Whether the known express checkout nonce is likely stale. This flag is updated
 * when the Store API nonce is renewed without the express checkout nonce, and
 * only a refresh that started after the latest such renewal can clear it.
 */
let expressCheckoutNonceStale = false;

/**
 * Bumped every time the express checkout nonce is marked stale. A refresh that
 * started before the latest bump may return the previous session's nonces
 * (e.g. the guest's, after a checkout logged the shopper in), so it must not
 * clear the flag.
 */
let staleGenerationVersion = 0;

/**
 * Bumped whenever a new express checkout nonce is stored, so a request can tell
 * whether an update arrived while it was in flight.
 */
let expressCheckoutNonceVersion = 0;

/**
 * The invalid-nonce rejection for a stale nonce when that occurs.
 */
let staleNonceRejection = null;

/**
 * The most recently queued refresh, until it settles.
 */
let pendingRefresh = null;

/**
 * Whether `pendingRefresh` already sent its request, so its result may predate
 * a session change that happened since.
 */
let pendingRefreshStarted = false;

/**
 * Queues a nonce bundle fetch behind the refresh in flight, if any.
 *
 * Never rejects: callers check `expressCheckoutNonceStale` afterwards.
 *
 * @return {Promise<void>} Settles once the refresh finished or failed.
 */
const queueNonceRefresh = () => {
	const refresh = ( pendingRefresh ?? Promise.resolve() )
		.then( async () => {
			if ( pendingRefresh === refresh ) {
				pendingRefreshStarted = true;
			}
			const startGenerationVersion = staleGenerationVersion;
			const startVersion = expressCheckoutNonceVersion;

			// Without a refresher the stale flag can never clear, so
			// express checkout requests will remain blocked. Warn developers
			// when this is the case.
			if ( ! refreshNonces && ! warnedAboutMissingRefresher ) {
				warnedAboutMissingRefresher = true;
				// eslint-disable-next-line no-console
				console.error(
					'WooCommerce Stripe: no nonce refresher is registered via setStoreApiNonceRefresher(), so express checkout requests will be blocked.'
				);
			}

			await refreshNonces?.();

			if (
				startGenerationVersion === staleGenerationVersion &&
				startVersion !== expressCheckoutNonceVersion
			) {
				expressCheckoutNonceStale = false;
				staleNonceRejection = null;
			}
		} )
		.catch( () => {} );

	pendingRefresh = refresh;
	pendingRefreshStarted = false;
	refresh.then( () => {
		if ( pendingRefresh === refresh ) {
			pendingRefresh = null;
		}
	} );

	return refresh;
};

/**
 * Marks the express checkout nonce stale and makes sure a refresh that hasn't
 * sent its request yet is queued to replace it.
 */
const markExpressCheckoutNonceStale = () => {
	expressCheckoutNonceStale = true;
	staleGenerationVersion++;

	if ( ! pendingRefresh || pendingRefreshStarted ) {
		queueNonceRefresh();
	}
};

/**
 * Waits until the newest queued refresh settled, following refreshes queued
 * while waiting, or starts one if there is none.
 *
 * @return {Promise<void>} Settles once the refreshes finished or failed.
 */
const awaitNonceRefresh = async () => {
	await ( pendingRefresh ?? queueNonceRefresh() );

	while ( expressCheckoutNonceStale && pendingRefresh ) {
		await pendingRefresh;
	}
};

const getNonceError = () =>
	staleNonceRejection?.clone() ?? {
		code: 'wc_stripe_express_checkout_stale_nonce',
		message: __(
			'Your session could not be verified. Please refresh the page and try again.',
			'woocommerce-gateway-stripe'
		),
	};

/**
 * Registers how to fetch a fresh nonce bundle. The fetch needs the
 * page's `WCStripeAPI`, which this module can't reach on its own.
 *
 * Every bundle that sends express checkout Store API requests MUST call this
 * function to supply a nonce refresher, otherwise stale nonces can't be replaced.
 *
 * @param {Function} refresher Returns a promise that settles once the fresh
 *                             nonces went through `rememberStoreApiNonces()`.
 */
export const setStoreApiNonceRefresher = ( refresher ) => {
	refreshNonces = refresher;
};

/**
 * Remembers the Store API nonces found in a nonce map, ignoring the keys it
 * doesn't carry.
 *
 * @param {Object} nonces Nonce map, e.g. the on-demand nonce bundle.
 */
export const rememberStoreApiNonces = ( nonces ) => {
	if ( nonces?.wc_store_api ) {
		const knownStoreApiNonce =
			refreshedNonces.wc_store_api ??
			getExpressCheckoutData( 'nonce' )?.wc_store_api;

		refreshedNonces.wc_store_api = nonces.wc_store_api;
		// Always replaced together: a timestamp describes one specific nonce.
		refreshedNonces.wc_store_api_timestamp = nonces.wc_store_api_timestamp;

		if (
			nonces.wc_store_api !== knownStoreApiNonce &&
			! nonces.wc_store_api_express_checkout
		) {
			markExpressCheckoutNonceStale();
		}
	}

	// We only update the nonces and the express checkout version.
	if ( nonces?.wc_store_api_express_checkout ) {
		refreshedNonces.wc_store_api_express_checkout =
			nonces.wc_store_api_express_checkout;
		expressCheckoutNonceVersion++;
	}
};

const rememberNonceFromHeaders = ( headers ) => {
	if ( typeof headers?.get !== 'function' ) {
		return;
	}

	rememberStoreApiNonces( {
		wc_store_api: headers.get( 'Nonce' ),
		// `undefined` when the header is missing, never `null`: the Blocks nonce
		// middleware reads `null` as older than any nonce it already holds.
		wc_store_api_timestamp: headers.get( 'Nonce-Timestamp' ) ?? undefined,
	} );
};

const isInvalidNonceError = async ( error ) => {
	if ( error?.status !== 403 ) {
		return false;
	}

	try {
		// Cloned so the caller can still read the body when there is no retry.
		const body = await error.clone().json();
		return body?.code === 'woocommerce_rest_invalid_nonce';
	} catch ( e ) {
		return false;
	}
};

const sendRequest = async ( options, expressCheckoutContext ) => {
	const nonces = {
		...getExpressCheckoutData( 'nonce' ),
		...refreshedNonces,
	};

	// When loaded, the WooCommerce Blocks nonce middleware replaces the `Nonce`
	// header of every Store API write with the value it holds, which on a
	// cached page is as stale as the printed one. Synced on every send, not
	// when a nonce is learned, because the middleware can load afterwards. The
	// timestamp lets it keep its own nonce when that one is newer.
	if ( refreshedNonces.wc_store_api ) {
		apiFetch.setNonce?.( {
			Nonce: refreshedNonces.wc_store_api,
			'Nonce-Timestamp': refreshedNonces.wc_store_api_timestamp,
		} );
	}

	let response;
	try {
		response = await apiFetch( {
			...options,
			parse: false,
			headers: {
				Nonce: nonces.wc_store_api,
				...( expressCheckoutContext
					? {
							'X-WCSTRIPE-EXPRESS-CHECKOUT': 'true',
							'X-WCSTRIPE-EXPRESS-CHECKOUT-NONCE':
								nonces.wc_store_api_express_checkout,
					  }
					: {} ),
				...options.headers,
			},
		} );
	} catch ( error ) {
		// With `parse: false` an error response is thrown as is, and it carries
		// a fresh nonce just like a successful one.
		rememberNonceFromHeaders( error?.headers );
		throw error;
	}

	rememberNonceFromHeaders( response.headers );

	return response;
};

/**
 * Sends a Store API request with the freshest nonces known, retrying once
 * when the Store API rejects the nonce.
 *
 * Resolves with the raw response and rejects with the raw error response
 * (`parse: false`), since the nonces travel in the response headers.
 *
 * @param {Object}  options                        Options to pass to `apiFetch`.
 * @param {Object}  context                        Request context.
 * @param {boolean} context.expressCheckoutContext Whether to flag the request as an express
 *                                                 checkout one, which turns on the server-side
 *                                                 wallet address handling.
 * @return {Promise<Response>} The Store API response.
 */
export const storeApiFetch = async (
	options,
	{ expressCheckoutContext = false } = {}
) => {
	// When the express checkout nonce is stale, we need to wait for the refresh to complete,
	// as we need the new express checkout nonce to send a valid request.
	if ( expressCheckoutContext && expressCheckoutNonceStale ) {
		await awaitNonceRefresh();

		if ( expressCheckoutNonceStale ) {
			throw getNonceError();
		}
	}

	const sentExpressCheckoutNonceVersion = expressCheckoutNonceVersion;
	const sentStaleGenerationVersion = staleGenerationVersion;

	try {
		return await sendRequest( options, expressCheckoutContext );
	} catch ( error ) {
		if ( ! ( await isInvalidNonceError( error ) ) ) {
			throw error;
		}

		// The rejection includes a fresh Store API nonce, so the express
		// checkout nonce has to be fetched, unless one arrived in the meantime
		// or a refresh was already arranged since the request went out (usually
		// by the rejection's own `Nonce` header).
		if (
			expressCheckoutNonceVersion === sentExpressCheckoutNonceVersion &&
			staleGenerationVersion === sentStaleGenerationVersion
		) {
			markExpressCheckoutNonceStale();
		}

		if ( expressCheckoutNonceStale ) {
			staleNonceRejection = error.clone();
			await awaitNonceRefresh();
		}

		// If we didn't get a valid express checkout nonce from the refresh above,
		// throw an error to ensure we don't send a request with an invalid nonce.
		if ( expressCheckoutContext && expressCheckoutNonceStale ) {
			throw error;
		}

		// Resending is safe even for a checkout: the Store API checks the nonce
		// before it runs the route, so the rejected request changed nothing.
		return sendRequest( options, expressCheckoutContext );
	}
};
