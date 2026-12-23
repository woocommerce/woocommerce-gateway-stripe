import type { ComponentType, ReactNode } from 'react';
import interpolateComponents from '@automattic/interpolate-components';
import {
	useAmazonPayEnabledSettings,
	useApplePayEnabledSettings,
	useEnabledPaymentMethodIds,
	useGetAvailablePaymentMethodIds,
	useGooglePayEnabledSettings,
} from '../../data';
import { getBooleanParam } from '../../params';
import PaymentMethodRow from './payment-method-row';
import {
	isToggleDisabled,
	toggleId,
	type GetUnavailableReason,
	type PaymentMethodIconProps,
} from './helpers';
import { ToggleControl } from '@wordpress/components';
import { Link, VisuallyHidden } from '@wordpress/ui';
import { __, sprintf } from '@wordpress/i18n';
import { addQueryArgs } from '@wordpress/url';
import AmazonPayTaxesBillingAddressNotice from 'wcstripe/components/amazon-pay-taxes-billing-address-notice';
import PaymentMethodMissingCurrencyPill from 'wcstripe/components/payment-method-missing-currency-pill';
import PaymentMethodRequiresCardMethodPill from 'wcstripe/components/payment-method-requires-card-method-pill';
import PaymentMethodUnavailableDueTaxSetupPill from 'wcstripe/components/payment-method-unavailable-due-tax-setup-pill';
import AmazonPayIcon from 'wcstripe/payment-method-icons/amazon-pay';
import ApplePayIcon from 'wcstripe/payment-method-icons/apple-pay';
import GooglePayIcon from 'wcstripe/payment-method-icons/google-pay';
import LinkIcon from 'wcstripe/payment-method-icons/link';
import {
	PAYMENT_METHOD_AMAZON_PAY,
	PAYMENT_METHOD_APPLE_PAY_GOOGLE_PAY,
	PAYMENT_METHOD_LINK,
	PAYMENT_METHOD_UNAVAILABLE_REASONS,
} from 'wcstripe/stripe-utils/constants';

const STRIPE_TERMS_URL = 'https://stripe.com/legal/ssa';

/* eslint-disable jsx-a11y/anchor-has-content -- interpolateComponents fills the anchors' text. */
const externalLink = ( href: string ) => (
	<a target="_blank" rel="noreferrer" href={ href } />
);
/* eslint-enable jsx-a11y/anchor-has-content */

// The strings are the legacy screen's, `{{tag}}` syntax included, so existing translations carry over.
const interpolateLinks = (
	mixedString: string,
	links: Record< string, string >
): ReactNode =>
	interpolateComponents( {
		mixedString,
		components: Object.fromEntries(
			Object.entries( links ).map( ( [ name, href ] ) => [
				name,
				externalLink( href ),
			] )
		),
	} );

const getCustomizeUrl = ( area: string ) =>
	addQueryArgs( window.location.href, { area } );

interface ExpressCheckoutRowProps {
	area: string;
	label: string;
	Icon: ComponentType< PaymentMethodIconProps >;
	isEnabled: boolean;
	onChange: ( isEnabled: boolean ) => void;
	isDisabled: boolean;
	badges?: ReactNode;
	description: ReactNode;
}

const ExpressCheckoutRow = ( {
	area,
	label,
	Icon,
	isEnabled,
	onChange,
	isDisabled,
	badges,
	description,
}: ExpressCheckoutRowProps ) => (
	<PaymentMethodRow
		className={ `wc-stripe-payment-methods__row--${ area }` }
		control={
			<ToggleControl
				__nextHasNoMarginBottom
				label={ <VisuallyHidden>{ label }</VisuallyHidden> }
				checked={ isEnabled }
				onChange={ onChange }
				disabled={ isDisabled }
			/>
		}
		label={ label }
		badges={ badges }
		description={ description }
		icon={ <Icon size="medium" alt={ label } /> }
		action={
			<Link
				href={ getCustomizeUrl( area ) }
				aria-label={ sprintf(
					/* translators: %s: an express checkout method name, e.g. Apple Pay. */
					__( 'Customize %s', 'woocommerce-gateway-stripe' ),
					label
				) }
			>
				{ __( 'Customize', 'woocommerce-gateway-stripe' ) }
			</Link>
		}
	/>
);

interface ExpressCheckoutsProps {
	getUnavailableReason: GetUnavailableReason;
}

/**
 * Apple Pay, Google Pay, Link and Amazon Pay, toggled and gated exactly as in the legacy
 * `client/settings/payment-request-section/`.
 */
const ExpressCheckouts = ( {
	getUnavailableReason,
}: ExpressCheckoutsProps ) => {
	const [ isApplePayEnabled, setIsApplePayEnabled ] =
		useApplePayEnabledSettings();
	const [ isGooglePayEnabled, setIsGooglePayEnabled ] =
		useGooglePayEnabledSettings();
	const [ isAmazonPayEnabled, setIsAmazonPayEnabled ] =
		useAmazonPayEnabledSettings();
	const [ enabledMethodIds, setEnabledMethodIds ] =
		useEnabledPaymentMethodIds();
	const availableMethodIds = useGetAvailablePaymentMethodIds();

	// Apple Pay and Google Pay share one availability check: both ride on the card payment method.
	const walletReason = getUnavailableReason(
		PAYMENT_METHOD_APPLE_PAY_GOOGLE_PAY
	);
	const linkReason = getUnavailableReason( PAYMENT_METHOD_LINK );
	const amazonPayReason = getUnavailableReason( PAYMENT_METHOD_AMAZON_PAY );
	const isLinkEnabled = enabledMethodIds.includes( PAYMENT_METHOD_LINK );

	const walletDescription = __(
		'Boost sales by offering a fast, simple, and secure checkout experience.',
		'woocommerce-gateway-stripe'
	);
	const requiresCardPill = ( label: string ) =>
		walletReason ===
			PAYMENT_METHOD_UNAVAILABLE_REASONS.REQUIRES_CARD_METHOD && (
			<PaymentMethodRequiresCardMethodPill label={ label } />
		);

	const applePayLabel = __( 'Apple Pay', 'woocommerce-gateway-stripe' );
	const googlePayLabel = __( 'Google Pay', 'woocommerce-gateway-stripe' );
	const linkLabel = __( 'Link by Stripe', 'woocommerce-gateway-stripe' );
	const amazonPayLabel = __( 'Amazon Pay', 'woocommerce-gateway-stripe' );

	return (
		<>
			<AmazonPayTaxesBillingAddressNotice
				areTaxesBasedOnBillingAddress={ getBooleanParam(
					'taxes_based_on_billing'
				) }
			/>
			<ul className="wc-stripe-payment-methods__list">
				<ExpressCheckoutRow
					area="apple_pay"
					label={ applePayLabel }
					Icon={ ApplePayIcon }
					isEnabled={ isApplePayEnabled }
					onChange={ setIsApplePayEnabled }
					isDisabled={ isToggleDisabled(
						walletReason,
						isApplePayEnabled
					) }
					badges={ requiresCardPill( applePayLabel ) }
					description={
						<>
							{ walletDescription }{ ' ' }
							{ interpolateLinks(
								__(
									"By enabling Apple Pay, you agree to {{stripeLink}}Stripe{{/stripeLink}} and {{providerLink}}Apple{{/providerLink}}'s terms of use.",
									'woocommerce-gateway-stripe'
								),
								{
									stripeLink: STRIPE_TERMS_URL,
									providerLink:
										'https://developer.apple.com/apple-pay/acceptable-use-guidelines-for-websites/',
								}
							) }
						</>
					}
				/>
				<ExpressCheckoutRow
					area="google_pay"
					label={ googlePayLabel }
					Icon={ GooglePayIcon }
					isEnabled={ isGooglePayEnabled }
					onChange={ setIsGooglePayEnabled }
					isDisabled={ isToggleDisabled(
						walletReason,
						isGooglePayEnabled
					) }
					badges={ requiresCardPill( googlePayLabel ) }
					description={
						<>
							{ walletDescription }{ ' ' }
							{ interpolateLinks(
								__(
									"By enabling Google Pay, you agree to {{stripeLink}}Stripe{{/stripeLink}} and {{providerLink}}Google{{/providerLink}}'s terms of use.",
									'woocommerce-gateway-stripe'
								),
								{
									stripeLink: STRIPE_TERMS_URL,
									providerLink:
										'https://androidpay.developers.google.com/terms/sellertos',
								}
							) }
						</>
					}
				/>
				<ExpressCheckoutRow
					area="link"
					label={ linkLabel }
					Icon={ LinkIcon }
					isEnabled={ isLinkEnabled }
					onChange={ ( isEnabled ) =>
						setEnabledMethodIds(
							toggleId(
								enabledMethodIds,
								PAYMENT_METHOD_LINK,
								isEnabled
							)
						)
					}
					isDisabled={ isToggleDisabled( linkReason, isLinkEnabled ) }
					badges={
						linkReason ===
							PAYMENT_METHOD_UNAVAILABLE_REASONS.REQUIRES_CARD_METHOD && (
							<PaymentMethodRequiresCardMethodPill
								label={ linkLabel }
							/>
						)
					}
					description={ interpolateLinks(
						__(
							'Link autofills your customers’ payment and shipping details to ' +
								'deliver an easy and seamless checkout experience. ' +
								'New checkout experience needs to be enabled for Link. ' +
								'By enabling this feature, you agree to the ' +
								'{{stripeLinkTerms}}Link by Stripe terms{{/stripeLinkTerms}}, ' +
								'and {{privacyPolicy}}Privacy Policy{{/privacyPolicy}}.',
							'woocommerce-gateway-stripe'
						),
						{
							stripeLinkTerms: 'https://link.com/terms',
							privacyPolicy: 'https://link.com/privacy',
						}
					) }
				/>
				{ /* The server lists Amazon Pay only when the account and store can offer it. */ }
				{ availableMethodIds.includes( PAYMENT_METHOD_AMAZON_PAY ) && (
					<ExpressCheckoutRow
						area="amazon_pay"
						label={ amazonPayLabel }
						Icon={ AmazonPayIcon }
						isEnabled={ isAmazonPayEnabled }
						onChange={ setIsAmazonPayEnabled }
						isDisabled={ isToggleDisabled(
							amazonPayReason,
							isAmazonPayEnabled
						) }
						badges={
							<>
								{ amazonPayReason ===
									PAYMENT_METHOD_UNAVAILABLE_REASONS.UNSUPPORTED_CURRENCY && (
									<PaymentMethodMissingCurrencyPill
										id={ PAYMENT_METHOD_AMAZON_PAY }
										label={ amazonPayLabel }
									/>
								) }
								{ amazonPayReason ===
									PAYMENT_METHOD_UNAVAILABLE_REASONS.TAX_BASED_ON_BILLING_ADDRESS && (
									<PaymentMethodUnavailableDueTaxSetupPill
										label={ amazonPayLabel }
									/>
								) }
							</>
						}
						description={ interpolateLinks(
							__(
								'Enhance sales by providing a quick, straightforward, and secure checkout experience. ' +
									'By activating this feature, you accept the terms of use ' +
									'for {{stripeLink}}Stripe{{/stripeLink}} and {{amazonLink}}Amazon{{/amazonLink}}.',
								'woocommerce-gateway-stripe'
							),
							{
								stripeLink: STRIPE_TERMS_URL,
								amazonLink:
									'https://stripe.com/legal/amazon-pay',
							}
						) }
					/>
				) }
			</ul>
		</>
	);
};

export default ExpressCheckouts;
