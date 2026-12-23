import React from 'react';
import { __ } from '@wordpress/i18n';
import { Card, CheckboxControl } from '@wordpress/components';
import {
	useApplePayEnabledSettings,
	useGooglePayEnabledSettings,
} from 'wcstripe/data';
import CardBody from 'wcstripe/settings/card-body';
const ExpressCheckoutEnableSection = ( { wallet = null } ) => {
	const [ applePayEnabled, setApplePayEnabled ] =
		useApplePayEnabledSettings();

	const [ googlePayEnabled, setGooglePayEnabled ] =
		useGooglePayEnabledSettings();

	return (
		<Card className="express-checkout-settings">
			<CardBody>
				{ ( ! wallet || wallet === 'apple_pay' ) && (
					<CheckboxControl
						__nextHasNoMarginBottom
						checked={ applePayEnabled }
						onChange={ setApplePayEnabled }
						label={ __(
							'Enable Apple Pay',
							'woocommerce-gateway-stripe'
						) }
						help={ __(
							'When enabled, customers who have set up Apple Pay on a supported device will be able to pay with Apple Pay.',
							'woocommerce-gateway-stripe'
						) }
					/>
				) }
				{ ( ! wallet || wallet === 'google_pay' ) && (
					<CheckboxControl
						__nextHasNoMarginBottom
						checked={ googlePayEnabled }
						onChange={ setGooglePayEnabled }
						label={ __(
							'Enable Google Pay',
							'woocommerce-gateway-stripe'
						) }
						help={ __(
							'When enabled, customers who have set up Google Pay on a supported device will be able to pay with Google Pay.',
							'woocommerce-gateway-stripe'
						) }
					/>
				) }
			</CardBody>
		</Card>
	);
};

export default ExpressCheckoutEnableSection;
