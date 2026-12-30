import { reloadPage } from 'wcstripe/utils/navigation';

/**
 * Respect the server's retry budget across cart responses and checkout reloads.
 *
 * @param {Object}   sessionData Embedded Checkout Session data.
 * @param {Function} retry       Requests a native checkout update.
 * @return {Function} Cancels a pending retry.
 */
export const scheduleCheckoutSessionRetry = ( sessionData, retry ) => {
	if ( sessionData?.fallback ) {
		reloadPage();
		return () => {};
	}
	if ( sessionData?.status !== 'error' || ! sessionData?.retry_after ) {
		return () => {};
	}
	const timeout = setTimeout(
		retry,
		Math.max( 0, sessionData.retry_after * 1000 - Date.now() )
	);
	return () => clearTimeout( timeout );
};
