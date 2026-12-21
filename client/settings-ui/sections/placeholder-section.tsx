import SectionCard from '../components/section-card';
import { Text } from '@wordpress/ui';

interface PlaceholderSectionProps {
	id: string;
	title: string;
}

/**
 * Stands in for a design section that hasn't been built yet, so the page layout and anchors are complete
 * while the flag is off by default. Remove each use as its section lands.
 */
const PlaceholderSection = ( { id, title }: PlaceholderSectionProps ) => (
	<SectionCard id={ id } title={ title }>
		<Text variant="body-sm" className="wc-stripe-settings-next__muted">
			Not built yet.
		</Text>
	</SectionCard>
);

export default PlaceholderSection;
