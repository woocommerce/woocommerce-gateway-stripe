import SectionCard from '../components/section-card';
import { useAccount, useIsShortAccountStatementEnabled } from '../data';
import { CUSTOMER_BANK_STATEMENT_ID } from './section-ids';
import { CheckboxControl } from '@wordpress/components';
import { InputControl, Link, Stack, Text } from '@wordpress/ui';
import { createInterpolateElement } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import StatementPreview from 'wcstripe/settings/payments-and-transactions-section/statement-preview';

const STRIPE_PUBLIC_SETTINGS_URL =
	'https://dashboard.stripe.com/settings/public';

const settingsLinkDescription = ( text: string ) =>
	createInterpolateElement( text, {
		link: <Link href={ STRIPE_PUBLIC_SETTINGS_URL } openInNewTab />,
	} );

const CustomerBankStatement = () => {
	const { data } = useAccount();
	const [ isShortEnabled, setIsShortEnabled ] =
		useIsShortAccountStatementEnabled();

	const fullDescriptor =
		data.account?.settings?.payments?.statement_descriptor ?? '';
	const shortDescriptor =
		data.account?.settings?.card_payments?.statement_descriptor_prefix ??
		'';
	// Stripe requires at least one Latin character after the prefix, so the preview uses the first character
	// of the prefix, matching what the gateway sends.
	const shortSuffix = shortDescriptor.charAt( 0 );

	return (
		<SectionCard
			id={ CUSTOMER_BANK_STATEMENT_ID }
			title={ __(
				'Customer bank statement',
				'woocommerce-gateway-stripe'
			) }
			description={ __(
				'Choose what customers see on their bank statements. A recognizable name helps avoid disputes and chargebacks.',
				'woocommerce-gateway-stripe'
			) }
		>
			<Stack direction="column" gap="lg">
				<InputControl
					label={ __(
						'Full bank statement',
						'woocommerce-gateway-stripe'
					) }
					value={ fullDescriptor }
					readOnly
					details={ settingsLinkDescription(
						__(
							'Change this in your <link>Stripe account settings</link>.',
							'woocommerce-gateway-stripe'
						)
					) }
				/>
				<CheckboxControl
					checked={ isShortEnabled }
					onChange={ setIsShortEnabled }
					label={ __(
						'Add customer order number to the bank statement',
						'woocommerce-gateway-stripe'
					) }
					help={ __(
						'When enabled, we’ll include the order number for card and express checkout transactions.',
						'woocommerce-gateway-stripe'
					) }
				/>
				{ isShortEnabled && (
					<InputControl
						label={ __(
							'Shortened customer bank statement',
							'woocommerce-gateway-stripe'
						) }
						value={ shortDescriptor }
						readOnly
						details={ settingsLinkDescription(
							__(
								'We’ll combine the shortened descriptor with the order number. Change it in your <link>Stripe account settings</link>.',
								'woocommerce-gateway-stripe'
							)
						) }
					/>
				) }
				<Stack direction="column" gap="sm">
					<Text
						variant="body-sm"
						className="wc-stripe-settings-next__eyebrow"
					>
						{ __( 'Preview', 'woocommerce-gateway-stripe' ) }
					</Text>
					<div className="wc-stripe-settings-next__statement-previews">
						{ isShortEnabled && (
							<StatementPreview
								icon="creditCard"
								title={ __(
									'Cards & Express Checkouts',
									'woocommerce-gateway-stripe'
								) }
								text={ `${ shortDescriptor }* ${ shortSuffix } #123456` }
							/>
						) }
						<StatementPreview
							icon="bank"
							title={
								isShortEnabled
									? __(
											'All other payment methods',
											'woocommerce-gateway-stripe'
									  )
									: __(
											'All payment methods',
											'woocommerce-gateway-stripe'
									  )
							}
							text={ fullDescriptor || shortDescriptor }
						/>
					</div>
				</Stack>
			</Stack>
		</SectionCard>
	);
};

export default CustomerBankStatement;
