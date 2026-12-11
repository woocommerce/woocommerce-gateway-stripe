import SectionCard from '../components/section-card';
import { Link, Stack } from '@wordpress/ui';
import { __ } from '@wordpress/i18n';

const SUPPORT_URL =
	'https://woocommerce.com/my-account/contact-support/?select=stripe';

const getGuides = () => [
	{
		href: 'https://woocommerce.com/document/stripe/setup-and-configuration/stripe-webhooks/',
		label: __( 'Setting up webhooks', 'woocommerce-gateway-stripe' ),
	},
	{
		href: 'https://woocommerce.com/document/stripe/troubleshooting/',
		label: __( 'Troubleshooting', 'woocommerce-gateway-stripe' ),
	},
	{
		href: 'https://woocommerce.com/document/stripe/troubleshooting/payment-methods-not-showing/',
		label: __(
			'Payment methods not showing at checkout',
			'woocommerce-gateway-stripe'
		),
	},
	{
		href: 'https://woocommerce.com/document/stripe/setup-and-configuration/connecting-to-stripe/',
		label: __(
			'Connecting or reconnecting to Stripe',
			'woocommerce-gateway-stripe'
		),
	},
];

const HelpAndResources = () => (
	<SectionCard
		id="wc-stripe-help"
		title={ __( 'Help and resources', 'woocommerce-gateway-stripe' ) }
		description={ __(
			'Get answers from our guides, or contact support if you’re stuck.',
			'woocommerce-gateway-stripe'
		) }
		headerAction={
			<Link href={ SUPPORT_URL } openInNewTab>
				{ __( 'Contact support', 'woocommerce-gateway-stripe' ) }
			</Link>
		}
	>
		<Stack
			direction="column"
			gap="sm"
			render={ <ul /> }
			className="wc-stripe-settings-next__link-list"
		>
			{ getGuides().map( ( guide ) => (
				<li key={ guide.href }>
					<Link href={ guide.href } openInNewTab>
						{ guide.label }
					</Link>
				</li>
			) ) }
		</Stack>
	</SectionCard>
);

export default HelpAndResources;
