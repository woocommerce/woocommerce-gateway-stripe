import SectionCard from '../components/section-card';
import { Link, Stack, Text } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';

const SUPPORT_URL =
	'https://woocommerce.com/my-account/contact-support/?select=stripe';

const getGuides = () => [
	{
		href: 'https://woocommerce.com/document/stripe/setup-and-configuration/stripe-webhooks/',
		label: __( 'Fix webhook issues', 'woocommerce-gateway-stripe' ),
	},
	{
		href: 'https://woocommerce.com/document/stripe/troubleshooting/',
		label: __( 'Troubleshooting guide', 'woocommerce-gateway-stripe' ),
	},
	{
		href: 'https://woocommerce.com/document/stripe/setup-and-configuration/additional-payment-methods/',
		label: __(
			'Payment methods not showing',
			'woocommerce-gateway-stripe'
		),
	},
	{
		href: 'https://woocommerce.com/document/stripe/setup-and-configuration/connecting-to-stripe/',
		label: __(
			'Connect or reconnect your Stripe account',
			'woocommerce-gateway-stripe'
		),
	},
];

const HelpAndResources = () => (
	<SectionCard
		id="wc-stripe-help"
		title={ __( 'Help and resources', 'woocommerce-gateway-stripe' ) }
	>
		<Stack direction="column" gap="xl">
			<Stack direction="column" gap="sm">
				<Stack direction="column" gap="xs">
					<Text variant="heading-md" render={ <h3 /> }>
						{ __(
							'Contact WooCommerce support',
							'woocommerce-gateway-stripe'
						) }
					</Text>
					<Text
						variant="body-sm"
						render={ <p /> }
						className="wc-stripe-settings-next__muted"
					>
						{ __(
							'Get help with your Stripe connection, orders, and checkout.',
							'woocommerce-gateway-stripe'
						) }
					</Text>
				</Stack>
				<div>
					<Link href={ SUPPORT_URL } openInNewTab>
						{ __(
							'Contact support',
							'woocommerce-gateway-stripe'
						) }
					</Link>
				</div>
			</Stack>
			<Stack direction="column" gap="md">
				<Text variant="heading-md" render={ <h3 /> }>
					{ __( 'Guides', 'woocommerce-gateway-stripe' ) }
				</Text>
				<ul className="wc-stripe-settings-next__link-list">
					{ getGuides().map( ( guide ) => (
						<li key={ guide.href }>
							<Link href={ guide.href } openInNewTab>
								{ guide.label }
							</Link>
						</li>
					) ) }
				</ul>
			</Stack>
		</Stack>
	</SectionCard>
);

export default HelpAndResources;
