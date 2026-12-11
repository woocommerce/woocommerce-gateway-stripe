import SectionCard from '../components/section-card';
import { useIsOCEnabled, useOCLayout } from '../data';
import { getBooleanParam } from '../params';
import { RadioControl, ToggleControl } from '@wordpress/components';
import { Link, Notice } from '@wordpress/ui';
import { createInterpolateElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import type { OCLayout } from 'wcstripe/types/settings';

const isOCLayout = ( value: string ): value is OCLayout =>
	value === 'accordion' || value === 'tabs';

const SmartCheckout = () => {
	const [ isOCEnabled, setIsOCEnabled ] = useIsOCEnabled();
	const [ layout, setLayout ] = useOCLayout();
	const isOCAvailable = getBooleanParam( 'is_oc_available' );

	return (
		<SectionCard
			id="wc-stripe-smart-checkout"
			title={ __(
				'Enable smart checkout',
				'woocommerce-gateway-stripe'
			) }
			isRecommended
			description={ createInterpolateElement(
				__(
					'Stripe uses AI to show each customer the most relevant payment methods you’ve enabled. <link>Learn more</link>',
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
				data-testid="optimized-checkout-element-checkbox"
				checked={ isOCEnabled }
				onChange={ setIsOCEnabled }
				disabled={ ! isOCAvailable }
				label={ __(
					'Dynamically display the most relevant payment methods you’ve enabled',
					'woocommerce-gateway-stripe'
				) }
			/>
			{ isOCEnabled && (
				<RadioControl
					label={ __( 'Layout', 'woocommerce-gateway-stripe' ) }
					selected={ layout }
					options={ [
						{
							label: __(
								'Accordion',
								'woocommerce-gateway-stripe'
							),
							value: 'accordion',
						},
						{
							label: __( 'Tabs', 'woocommerce-gateway-stripe' ),
							value: 'tabs',
						},
					] }
					onChange={ ( value: string ) => {
						if ( isOCLayout( value ) ) {
							setLayout( value );
						}
					} }
				/>
			) }
		</SectionCard>
	);
};

export default SmartCheckout;
