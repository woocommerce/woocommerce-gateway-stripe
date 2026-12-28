import React from 'react';
import ApplePayIcon from '../../payment-method-icons/apple-pay';
import GooglePayIcon from '../../payment-method-icons/google-pay';
import PaymentRequestIcon from '../../payment-method-icons/payment-request';
import ExpressCheckoutEnableSection from './express-checkout-enable-section';
import ExpressCheckoutSettingsSection from './express-checkout-settings-section';
import { __, sprintf } from '@wordpress/i18n';
import SettingsSection from 'wcstripe/settings/settings-section';
import SettingsLayout from 'wcstripe/settings/settings-layout';
import LoadableSettingsSection from 'wcstripe/settings/loadable-settings-section';
import SaveSettingsSection from 'wcstripe/settings/save-settings-section';
import './style.scss';

const walletLabels = {
	apple_pay: __( 'Apple Pay', 'woocommerce-gateway-stripe' ),
	google_pay: __( 'Google Pay', 'woocommerce-gateway-stripe' ),
};

const EnableDescription = ( { wallet } ) => {
	const Icon =
		{ apple_pay: ApplePayIcon, google_pay: GooglePayIcon }[ wallet ] ||
		PaymentRequestIcon;
	return (
		<>
			<div className="express-checkout-settings__icon">
				<Icon size="medium" />
			</div>
			<p>
				{ walletLabels[ wallet ]
					? sprintf(
							/* translators: %s: wallet name, Apple Pay or Google Pay. */
							__(
								'Decide how the %s button is displayed in your store.',
								'woocommerce-gateway-stripe'
							),
							walletLabels[ wallet ]
					  )
					: __(
							'Decide how Apple Pay and Google Pay buttons are displayed in your store.',
							'woocommerce-gateway-stripe'
					  ) }
			</p>
		</>
	);
};

const SettingsDescription = ( { wallet } ) => (
	<>
		<h2>{ __( 'Settings', 'woocommerce-gateway-stripe' ) }</h2>
		<p>
			{ walletLabels[ wallet ]
				? sprintf(
						/* translators: %s: wallet name, Apple Pay or Google Pay. */
						__(
							'Configure the display of the %s button on your store.',
							'woocommerce-gateway-stripe'
						),
						walletLabels[ wallet ]
				  )
				: __(
						'Configure the display of Apple Pay and Google Pay buttons on your store.',
						'woocommerce-gateway-stripe'
				  ) }
		</p>
	</>
);

const ExpressCheckoutPage = ( { wallet = null } ) => {
	return (
		<SettingsLayout>
			<SettingsSection
				Description={ () => <EnableDescription wallet={ wallet } /> }
			>
				<LoadableSettingsSection numLines={ 30 }>
					<ExpressCheckoutEnableSection wallet={ wallet } />
				</LoadableSettingsSection>
			</SettingsSection>

			<SettingsSection
				Description={ () => <SettingsDescription wallet={ wallet } /> }
			>
				<LoadableSettingsSection numLines={ 30 }>
					<ExpressCheckoutSettingsSection wallet={ wallet } />
				</LoadableSettingsSection>
			</SettingsSection>

			<SaveSettingsSection />
		</SettingsLayout>
	);
};

export default ExpressCheckoutPage;
