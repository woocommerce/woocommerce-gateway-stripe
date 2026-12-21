import type { ReactNode } from 'react';
import { Stack } from '@wordpress/ui';

interface SubsectionProps {
	title: string;
	children: ReactNode;
}

/**
 * Groups related controls under the small uppercase label used throughout the design
 * (for example "PAYMENTS SETTINGS" and "TRANSACTION PREFERENCES").
 */
const Subsection = ( { title, children }: SubsectionProps ) => (
	<Stack
		direction="column"
		gap="md"
		className="wc-stripe-settings-next__subsection"
	>
		<h3 className="wc-stripe-settings-next__eyebrow">{ title }</h3>
		{ children }
	</Stack>
);

export default Subsection;
