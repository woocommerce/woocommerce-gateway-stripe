import { useEffect } from 'react';

/**
 * Asks the browser to confirm leaving the page while there are unsaved changes.
 *
 * WooCommerce's own settings form has a similar prompt, but it only watches native form inputs, which
 * the React controls here don't touch.
 */
export const useUnsavedChangesWarning = ( isDirty: boolean ): void => {
	useEffect( () => {
		if ( ! isDirty ) {
			return;
		}

		const onBeforeUnload = ( event: BeforeUnloadEvent ) => {
			event.preventDefault();
			// Older browsers only show the prompt when returnValue is set.
			event.returnValue = '';
		};

		window.addEventListener( 'beforeunload', onBeforeUnload );
		return () =>
			window.removeEventListener( 'beforeunload', onBeforeUnload );
	}, [ isDirty ] );
};
