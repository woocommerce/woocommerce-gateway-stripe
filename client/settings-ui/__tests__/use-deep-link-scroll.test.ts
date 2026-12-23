import { renderHook } from '@testing-library/react';
import { useDeepLinkScroll } from '../hooks/use-deep-link-scroll';

describe( 'useDeepLinkScroll', () => {
	let target: HTMLElement;

	beforeEach( () => {
		jest.useFakeTimers();
		jest.spyOn( window, 'requestAnimationFrame' ).mockImplementation(
			( callback ) => {
				callback( 0 );
				return 0;
			}
		);
		target = document.createElement( 'div' );
		target.id = 'target';
		target.scrollIntoView = jest.fn();
		document.body.appendChild( target );
	} );

	afterEach( () => {
		target.remove();
		jest.useRealTimers();
	} );

	it( 'waits until the page is ready', () => {
		const { rerender } = renderHook(
			( { isReady } ) => useDeepLinkScroll( 'target', isReady ),
			{ initialProps: { isReady: false } }
		);
		expect( target.scrollIntoView ).not.toHaveBeenCalled();

		rerender( { isReady: true } );
		expect( target.scrollIntoView ).toHaveBeenCalledWith( {
			block: 'start',
		} );
	} );

	it( 'does nothing without a deep link', () => {
		renderHook( () => useDeepLinkScroll( null, true ) );
		expect( target.scrollIntoView ).not.toHaveBeenCalled();
	} );
} );
