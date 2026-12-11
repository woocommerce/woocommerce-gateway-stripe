import { useCallback, useEffect, useRef, useState } from 'react';
import type { StripeSettings } from 'wcstripe/types/settings';

const serialize = ( settings: StripeSettings ): string =>
	JSON.stringify( settings );

/**
 * Tracks whether the settings in the store differ from the last loaded or saved version.
 *
 * The store has no notion of a "saved" copy: edits are written straight into `getSettings()`. A serialized
 * snapshot is cheap here because the settings object is small, flat JSON.
 */
export const useDirtyState = (
	settings: StripeSettings,
	isLoading: boolean
): { isDirty: boolean; markClean: () => void } => {
	const snapshot = useRef< string | null >( null );
	const [ , forceRender ] = useState( 0 );

	useEffect( () => {
		if ( ! isLoading && snapshot.current === null ) {
			snapshot.current = serialize( settings );
			forceRender( ( n ) => n + 1 );
		}
	}, [ isLoading, settings ] );

	const markClean = useCallback( () => {
		snapshot.current = serialize( settings );
		forceRender( ( n ) => n + 1 );
	}, [ settings ] );

	const isDirty =
		snapshot.current !== null && snapshot.current !== serialize( settings );

	return { isDirty, markClean };
};
