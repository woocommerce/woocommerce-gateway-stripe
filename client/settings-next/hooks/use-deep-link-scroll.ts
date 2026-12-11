import { useEffect } from 'react';

// Long enough for account data, icons and WooCommerce's notices to settle on a slow admin.
const SETTLE_WINDOW_MS = 3000;
const USER_INPUT_EVENTS = [ 'wheel', 'touchstart', 'keydown', 'mousedown' ];

/**
 * Scrolls to `sectionId` once `isReady`, and keeps it in place while the layout settles.
 *
 * Cards above the target (and WooCommerce's header and notices) keep growing after the first render
 * as their data arrives, so a single scroll lands short. Re-scrolling on resize fixes that, but must
 * stop as soon as the merchant scrolls or types, or the page would fight them.
 */
export const useDeepLinkScroll = (
	sectionId: string | null,
	isReady: boolean
): void => {
	useEffect( () => {
		if ( ! sectionId || ! isReady ) {
			return;
		}

		const scroll = () =>
			document
				.getElementById( sectionId )
				?.scrollIntoView( { block: 'start' } );

		const frame = window.requestAnimationFrame( scroll );
		const observer =
			typeof ResizeObserver === 'undefined'
				? null
				: new ResizeObserver( scroll );
		observer?.observe( document.body );

		const stop = () => {
			observer?.disconnect();
			USER_INPUT_EVENTS.forEach( ( event ) =>
				window.removeEventListener( event, stop )
			);
		};
		USER_INPUT_EVENTS.forEach( ( event ) =>
			window.addEventListener( event, stop, { passive: true } )
		);
		const timeout = window.setTimeout( stop, SETTLE_WINDOW_MS );

		return () => {
			window.cancelAnimationFrame( frame );
			window.clearTimeout( timeout );
			stop();
		};
	}, [ sectionId, isReady ] );
};
