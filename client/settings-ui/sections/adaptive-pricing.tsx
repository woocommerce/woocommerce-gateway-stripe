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
		>
			<ToggleControl
				__nextHasNoMarginBottom
				checked={ isEnabled }
				onChange={ setIsEnabled }
				disabled={ unavailableText !== null }
				label={ __(
					'Enable Adaptive Pricing for international customers',
					'woocommerce-gateway-stripe'
				) }
				// When the toggle is disabled, the reason replaces the pitch: it's what the merchant needs to act on.
				help={
					unavailableText ??
					createInterpolateElement(
						__(
							'Let buyers pay in their local currency. Your settlement matches the price you set. <link>Learn more</link>',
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
					)
				}
			/>
		</SectionCard>
	);
};

export default AdaptivePricing;
