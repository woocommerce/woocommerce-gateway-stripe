import { useEffect } from 'react';

// Long enough for account data, icons and WooCommerce's notices to settle on a slow admin.
const SETTLE_WINDOW_MS = 3000;
const USER_INPUT_EVENTS = [ 'wheel', 'touchstart', 'keydown', 'mousedown' ];

/**
 * Scrolls to `sectionId` once `isReady`, and keeps it in place while the layout settles.
 *
 * Cards above the target keep growing after the first render as their data arrives, so a single scroll
 * lands short. Re-scrolling whenever the list of cards resizes fixes that, but must stop as soon as the
 * merchant scrolls or types, or the page would fight them. The list is watched rather than the document
 * because the page scrolls inside a fixed-height container, so the document never grows.
 */
export const useDeepLinkScroll = (
	sectionId: string | null,
	isReady: boolean
): void => {
	useEffect( () => {
		if ( ! sectionId || ! isReady ) {
			return;
		}

		const target = document.getElementById( sectionId );
		if ( ! target ) {
			return;
		}

		const scroll = () => target.scrollIntoView( { block: 'start' } );

		const frame = window.requestAnimationFrame( scroll );
		const observer =
			typeof ResizeObserver === 'undefined'
				? null
				: new ResizeObserver( scroll );
		observer?.observe( target.parentElement ?? target );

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
