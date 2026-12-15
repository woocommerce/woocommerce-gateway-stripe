import type { ReactNode } from 'react';
import { Badge, Card, Stack, Text } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';

interface SectionCardProps {
	id?: string;
	title: string;
	description?: ReactNode;
	isRecommended?: boolean;
	children?: ReactNode;
}

const SectionCard = ( {
	id,
	title,
	description,
	isRecommended = false,
	children,
}: SectionCardProps ) => (
	<Card.Root id={ id } className="wc-stripe-settings-next__card">
		<Card.Header>
			<Stack direction="column" gap="xs">
				<Stack
					direction="row"
					justify="space-between"
					align="center"
					gap="md"
				>
					<Card.Title>{ title }</Card.Title>
					{ isRecommended && (
						<Badge intent="none">
							{ __(
								'Recommended',
								'woocommerce-gateway-stripe'
							) }
						</Badge>
					) }
				</Stack>
				{ description && (
					<Text
						variant="body-md"
						className="wc-stripe-settings-next__muted"
					>
						{ description }
					</Text>
				) }
			</Stack>
		</Card.Header>
		{ children && <Card.Content>{ children }</Card.Content> }
	</Card.Root>
);

export default SectionCard;
