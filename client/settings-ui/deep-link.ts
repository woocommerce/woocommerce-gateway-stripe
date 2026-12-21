import {
	PAYMENT_METHODS_ID,
	PAYMENTS_AND_TRANSACTIONS_ID,
} from './sections/section-ids';

/**
 * Maps the legacy `?panel=` tab names to sections on the single-page layout.
 *
 * The command palette, onboarding redirects and E2E helpers all link to `panel=methods` and
 * `panel=settings`, and those links have to keep landing somewhere sensible.
 */
const PANEL_TO_SECTION: Record< string, string > = {
	methods: PAYMENT_METHODS_ID,
	settings: PAYMENTS_AND_TRANSACTIONS_ID,
};

export const getDeepLinkedSectionId = ( search: string ): string | null => {
	const panel = new URLSearchParams( search ).get( 'panel' );
	return panel ? ( PANEL_TO_SECTION[ panel ] ?? null ) : null;
};
