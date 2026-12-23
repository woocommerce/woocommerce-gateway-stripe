import { __ } from '@wordpress/i18n';

/**
 * Explains why Adaptive Pricing can't be turned on, or returns null when it can.
 *
 * Mirrors the legacy settings screen so merchants see the same reasons in both UIs while the flag is
 * being rolled out. The reason codes come from `WC_Stripe_Settings_Controller::admin_scripts()`.
 */
export const getAdaptivePricingUnavailableText = (
	reason: string | null,
	isOCAvailable: boolean,
	isOCEnabled: boolean
): string | null => {
	if ( ! isOCAvailable || ! isOCEnabled ) {
		return __(
			'Adaptive pricing is only available when smart checkout is enabled.',
			'woocommerce-gateway-stripe'
		);
	}

	switch ( reason ) {
		case null:
			return null;
		case 'account-country':
			return __(
				'Adaptive pricing is not available in your country.',
				'woocommerce-gateway-stripe'
			);
		case 'no-settlement-currencies':
			return __(
				'We cannot identify which settlement currencies are available for your account.',
				'woocommerce-gateway-stripe'
			);
		case 'store-currency-not-settlement-currency':
			return __(
				'Adaptive pricing is unavailable as your account does not support settlement in your store currency.',
				'woocommerce-gateway-stripe'
			);
		case 'webhooks-disabled':
			return __(
				'Adaptive pricing requires working webhooks. Your Stripe webhooks are currently disabled, so it can’t be enabled.',
				'woocommerce-gateway-stripe'
			);
		case 'manual-capture':
			return __(
				'Adaptive pricing requires automatic capture. It’s unavailable while "Issue an authorization on checkout, and capture later" is enabled.',
				'woocommerce-gateway-stripe'
			);
		default:
			return __(
				'Adaptive pricing is currently unavailable.',
				'woocommerce-gateway-stripe'
			);
	}
};
