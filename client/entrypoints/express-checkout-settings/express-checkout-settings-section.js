/* global wc_stripe_express_checkout_settings_params */
import React from 'react';
import ExpressCheckoutPreview from 'wcstripe/settings/express-checkout-preview';
import ExpressCheckoutSimulator from 'wcstripe/settings/express-checkout-simulator';
import {
	buildBaseChecks,
	buildCardMethodCheck,
	buildLocations,
} from 'wcstripe/settings/express-checkout-simulator/build-checks';
import {
	ExpressCheckoutAppearanceOverrideNotice,
	ExpressCheckoutButtonSizeControl,
	ExpressCheckoutLocationsControl,
	getExpressCheckoutLocationKeys,
} from 'wcstripe/settings/express-checkout-customize';
import { Card, RadioControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import {
	useApplePayEnabledSettings,
	useGooglePayEnabledSettings,
	useApplePayLocations,
	useGooglePayLocations,
	useApplePayButtonType,
	useGooglePayButtonType,
	useExpressCheckoutButtonSize,
	useApplePayButtonTheme,
	useGooglePayButtonTheme,
	useEnabledPaymentMethodIds,
} from 'wcstripe/data';
import { PAYMENT_METHOD_CARD } from 'wcstripe/stripe-utils/constants';
import CardBody from 'wcstripe/settings/card-body';
import LoadableAccountSection from 'wcstripe/settings/loadable-account-section';

const buttonActionOptions = [
	{
		label: __( 'Only icon', 'woocommerce-gateway-stripe' ),
		value: 'default',
	},
	{
		label: __( 'Buy', 'woocommerce-gateway-stripe' ),
		value: 'buy',
	},
	{
		label: __( 'Donate', 'woocommerce-gateway-stripe' ),
		value: 'donate',
	},
	{
		label: __( 'Book', 'woocommerce-gateway-stripe' ),
		value: 'book',
	},
];

const buttonThemeOptions = [
	{
		label: __( 'Dark', 'woocommerce-gateway-stripe' ),
		description: __(
			'Recommended for white or light-colored backgrounds with high contrast.',
			'woocommerce-gateway-stripe'
		),
		value: 'dark',
	},
	{
		label: __( 'Light', 'woocommerce-gateway-stripe' ),
		description: __(
			'Recommended for dark or colored backgrounds with high contrast.',
			'woocommerce-gateway-stripe'
		),
		value: 'light',
	},
	{
		label: __( 'Outline', 'woocommerce-gateway-stripe' ),
		description: __(
			'Recommended for white or light-colored backgrounds with insufficient contrast.',
			'woocommerce-gateway-stripe'
		),
		value: 'light-outline',
	},
];

const ExpressCheckoutSettingsSection = ( {
	wallet: selectedWallet = null,
} ) => {
	const [ applePayButtonType, setApplePayButtonType ] =
		useApplePayButtonType();
	const [ googlePayButtonType, setGooglePayButtonType ] =
		useGooglePayButtonType();
	const [ size, setSize ] = useExpressCheckoutButtonSize();
	const [ applePayTheme, setApplePayTheme ] = useApplePayButtonTheme();
	const [ googlePayTheme, setGooglePayTheme ] = useGooglePayButtonTheme();
	const isButtonStyleOverridden =
		!! wc_stripe_express_checkout_settings_params?.is_button_style_overridden; // eslint-disable-line camelcase
	// eslint-disable-next-line camelcase
	const previewParams = wc_stripe_express_checkout_settings_params;
	// eslint-disable-next-line camelcase
	const isSubscriptionsActive = !! previewParams?.is_subscriptions_active;

	const [ applePayEnabled ] = useApplePayEnabledSettings();
	const [ googlePayEnabled ] = useGooglePayEnabledSettings();
	const [ applePayLocations, setApplePayLocations ] = useApplePayLocations();
	const [ googlePayLocations, setGooglePayLocations ] =
		useGooglePayLocations();
	const [ enabledMethodIds ] = useEnabledPaymentMethodIds();
	const wallets = [
		{
			id: 'apple_pay',
			label: __( 'Apple Pay', 'woocommerce-gateway-stripe' ),
			heading: __( 'Show Apple Pay on', 'woocommerce-gateway-stripe' ),
			eligibility: __(
				'Apple Pay eligibility',
				'woocommerce-gateway-stripe'
			),
			enabled: applePayEnabled,
			locations: applePayLocations,
			onChange: setApplePayLocations,
			buttonType: applePayButtonType,
			setButtonType: setApplePayButtonType,
			theme: applePayTheme,
			setTheme: setApplePayTheme,
		},
		{
			id: 'google_pay',
			label: __( 'Google Pay', 'woocommerce-gateway-stripe' ),
			heading: __( 'Show Google Pay on', 'woocommerce-gateway-stripe' ),
			eligibility: __(
				'Google Pay eligibility',
				'woocommerce-gateway-stripe'
			),
			enabled: googlePayEnabled,
			locations: googlePayLocations,
			onChange: setGooglePayLocations,
			buttonType: googlePayButtonType,
			setButtonType: setGooglePayButtonType,
			theme: googlePayTheme,
			setTheme: setGooglePayTheme,
		},
	];

	const visibleWallets = wallets.filter(
		( wallet ) => ! selectedWallet || wallet.id === selectedWallet
	);

	return (
		<Card className="express-checkout-settings">
			<CardBody>
				<ExpressCheckoutAppearanceOverrideNotice
					isOverridden={ isButtonStyleOverridden }
				/>
				{ visibleWallets.map( ( wallet ) => (
					<fieldset key={ wallet.id } aria-label={ wallet.label }>
						<ExpressCheckoutLocationsControl
							heading={ wallet.heading }
							methodEnabled={ wallet.enabled }
							locations={ wallet.locations }
							onChange={ wallet.onChange }
							showChangePaymentMethod={ isSubscriptionsActive }
						/>
					</fieldset>
				) ) }
				<h4>{ __( 'Appearance', 'woocommerce-gateway-stripe' ) }</h4>
				<ExpressCheckoutButtonSizeControl
					size={ size }
					onChange={ setSize }
				/>
				{ visibleWallets.map( ( wallet ) => (
					<div key={ wallet.id }>
						{ ! selectedWallet && <h4>{ wallet.label }</h4> }
						<RadioControl
							label={ __(
								'Theme',
								'woocommerce-gateway-stripe'
							) }
							selected={ wallet.theme }
							options={ buttonThemeOptions }
							onChange={ wallet.setTheme }
						/>
						<h4>
							{ __(
								'Call to action',
								'woocommerce-gateway-stripe'
							) }
						</h4>
						<RadioControl
							className="payment-method-settings__cta-selection"
							label={ __(
								'Call to action',
								'woocommerce-gateway-stripe'
							) }
							help={ __(
								'Select a button label that fits best with the flow of purchase or payment experience on your store.',
								'woocommerce-gateway-stripe'
							) }
							selected={ wallet.buttonType }
							options={ buttonActionOptions }
							onChange={ wallet.setButtonType }
						/>
						<p>{ __( 'Preview', 'woocommerce-gateway-stripe' ) }</p>
						<LoadableAccountSection numLines={ 7 }>
							<ExpressCheckoutPreview
								params={ previewParams }
								paymentMethodTypes={ [ PAYMENT_METHOD_CARD ] }
								paymentMethods={ {
									link: 'never',
									googlePay:
										wallet.id === 'google_pay' &&
										wallet.enabled
											? 'always'
											: 'never',
									applePay:
										wallet.id === 'apple_pay' &&
										wallet.enabled
											? 'always'
											: 'never',
									amazonPay: 'never',
									klarna: 'never',
								} }
								buttonType={ wallet.buttonType }
								theme={ wallet.theme }
								size={ size }
								requireExpressCheckoutEnabled
								isExpressCheckoutEnabled={ wallet.enabled }
								disabledMessage={ sprintf(
									/* translators: %s: wallet name (Apple Pay or Google Pay). */
									__(
										'Enable %s to see the preview.',
										'woocommerce-gateway-stripe'
									),
									wallet.label
								) }
								errorMessage={ sprintf(
									/* translators: %s: wallet name (Apple Pay or Google Pay). */
									__(
										'Failed to preview the %s button. Ensure your store uses HTTPS on a publicly available domain and your device and browser support this wallet.',
										'woocommerce-gateway-stripe'
									),
									wallet.label
								) }
							/>
						</LoadableAccountSection>
					</div>
				) ) }
				{ visibleWallets.map( ( wallet ) => (
					<ExpressCheckoutSimulator
						key={ wallet.id }
						heading={ wallet.eligibility }
						checks={ [
							...buildBaseChecks( {
								params: previewParams,
								methodEnabled: wallet.enabled,
								methodLabel: wallet.label,
							} ),
							buildCardMethodCheck( {
								isCardEnabled:
									enabledMethodIds.includes(
										PAYMENT_METHOD_CARD
									),
								methodLabel: wallet.label,
							} ),
						] }
						locations={ buildLocations(
							getExpressCheckoutLocationKeys( {
								includeChangePaymentMethod:
									isSubscriptionsActive,
							} ),
							wallet.locations
						) }
					/>
				) ) }
			</CardBody>
		</Card>
	);
};

export default ExpressCheckoutSettingsSection;
