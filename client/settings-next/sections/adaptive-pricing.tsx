import SectionCard from '../components/section-card';
import { useIsAdaptivePricingEnabled, useIsOCEnabled } from '../data';
import { getBooleanParam, getStringParam } from '../params';
import { getAdaptivePricingUnavailableText } from './adaptive-pricing-availability';
import { ToggleControl } from '@wordpress/components';
import { Link } from '@wordpress/ui';
import { createInterpolateElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

const AdaptivePricing = () => {
	const [ isEnabled, setIsEnabled ] = useIsAdaptivePricingEnabled();
	const [ isOCEnabled ] = useIsOCEnabled();
	const unavailableText = getAdaptivePricingUnavailableText(
		getStringParam( 'adaptive_pricing_unavailable_reason' ),
		getBooleanParam( 'is_oc_available' ),
		isOCEnabled
	);

	return (
		<SectionCard
			id="wc-stripe-adaptive-pricing"
			title={ __( 'Adaptive pricing', 'woocommerce-gateway-stripe' ) }
			isRecommended
			description={ createInterpolateElement(
				__(
					'Stripe detects each customer’s currency and lets them pay in it, using the local payment methods you’ve enabled. <link>Learn more</link>',
					'woocommerce-gateway-stripe'
				),
				{
					link: (
						<Link
							href="https://docs.stripe.com/payments/currencies/localize-prices/adaptive-pricing"
							openInNewTab
						/>
					),
				}
			) }
		>
			<ToggleControl
				checked={ isEnabled }
				onChange={ setIsEnabled }
				disabled={ unavailableText !== null }
				label={ __(
					'Let customers pay in their local currency',
					'woocommerce-gateway-stripe'
				) }
				help={ unavailableText ?? undefined }
			/>
		</SectionCard>
	);
};

export default AdaptivePricing;
