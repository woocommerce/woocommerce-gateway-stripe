import type { ComponentProps, ComponentType } from 'react';
import SectionCard from '../components/section-card';
import { useIsOCEnabled, useOCLayout } from '../data';
import { getBooleanParam } from '../params';
import { RadioControl, ToggleControl } from '@wordpress/components';
import { Link, Notice, Stack } from '@wordpress/ui';
import { createInterpolateElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import type { OCLayout } from 'wcstripe/types/settings';
import './smart-checkout.scss';

// Option descriptions shipped in @wordpress/components 28.5, which every supported WordPress version
// loads at runtime; the version installed for its types predates them.
type RadioControlProps = ComponentProps< typeof RadioControl >;
const RadioControlWithDescriptions = RadioControl as ComponentType<
	Omit< RadioControlProps, 'options' > & {
		options: Array<
			NonNullable< RadioControlProps[ 'options' ] >[ number ] & {
				description?: string;
			}
		>;
	}
>;

const isOCLayout = ( value: string ): value is OCLayout =>
	value === 'accordion' || value === 'tabs';

const SmartCheckout = () => {
	const [ isOCEnabled, setIsOCEnabled ] = useIsOCEnabled();
	const [ layout, setLayout ] = useOCLayout();
	const isOCAvailable = getBooleanParam( 'is_oc_available' );

	return (
		<SectionCard
			id="wc-stripe-smart-checkout"
			title={ __( 'Smart checkout', 'woocommerce-gateway-stripe' ) }
			isRecommended
			description={ createInterpolateElement(
				__(
					'Automatically display the most relevant payment methods for each customer with Stripe’s AI-driven Dynamic Payment Methods to optimize your checkout for conversions. <link>Learn more</link>',
					'woocommerce-gateway-stripe'
				),
				{
					link: (
						<Link
							href="https://woocommerce.com/document/stripe/admin-experience/optimized-checkout-suite/"
							openInNewTab
						/>
					),
				}
			) }
		>
			<Stack
				direction="column"
				gap="xl"
				className="wc-stripe-smart-checkout"
			>
				{ ! isOCAvailable && (
					<Notice.Root intent="warning">
						<Notice.Description>
							{ __(
								'Smart checkout is not currently available. Try reconnecting your account to Stripe. If that doesn’t work, contact our support team.',
								'woocommerce-gateway-stripe'
							) }
						</Notice.Description>
					</Notice.Root>
				) }
				<ToggleControl
					__nextHasNoMarginBottom
					data-testid="optimized-checkout-element-checkbox"
					checked={ isOCEnabled }
					onChange={ setIsOCEnabled }
					disabled={ ! isOCAvailable }
					label={ __(
						'Enable Smart Checkout to display payment methods',
						'woocommerce-gateway-stripe'
					) }
				/>
				{ isOCEnabled && (
					<RadioControlWithDescriptions
						label={ __(
							'Checkout layout',
							'woocommerce-gateway-stripe'
						) }
						selected={ layout }
						options={ [
							{
								label: __(
									'Accordion',
									'woocommerce-gateway-stripe'
								),
								value: 'accordion',
								description: __(
									'Payment methods stack vertically. Customers select one to expand it.',
									'woocommerce-gateway-stripe'
								),
							},
							{
								label: __(
									'Tabs',
									'woocommerce-gateway-stripe'
								),
								value: 'tabs',
								description: __(
									'Payment methods sit side by side. Customers select a tab to switch.',
									'woocommerce-gateway-stripe'
								),
							},
						] }
						onChange={ ( value: string ) => {
							if ( isOCLayout( value ) ) {
								setLayout( value );
							}
						} }
					/>
				) }
			</Stack>
		</SectionCard>
	);
};

export default SmartCheckout;
