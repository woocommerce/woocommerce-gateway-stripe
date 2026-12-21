import SectionCard from '../components/section-card';
import Subsection from '../components/subsection';
import {
	useSavedCards,
	useSepaTokensForBancontact,
	useSepaTokensForIdeal,
} from '../data';
import { PAYMENTS_AND_TRANSACTIONS_ID } from './section-ids';
import { __ } from '@wordpress/i18n';
import { ToggleControl } from '@wordpress/components';
import ManualCaptureControl from 'wcstripe/settings/payments-and-transactions-section/manual-capture-control';

const PaymentsAndTransactions = () => {
	const [ isSavedCardsEnabled, setIsSavedCardsEnabled ] = useSavedCards();
	const [ isSepaForIdealEnabled, setIsSepaForIdealEnabled ] =
		useSepaTokensForIdeal();
	const [ isSepaForBancontactEnabled, setIsSepaForBancontactEnabled ] =
		useSepaTokensForBancontact();

	return (
		<SectionCard
			id={ PAYMENTS_AND_TRANSACTIONS_ID }
			title={ __(
				'Payments and transactions',
				'woocommerce-gateway-stripe'
			) }
			description={ __(
				'Configure optional payment settings and transaction details.',
				'woocommerce-gateway-stripe'
			) }
		>
			<Subsection
				title={ __(
					'Payments settings',
					'woocommerce-gateway-stripe'
				) }
			>
				<ToggleControl
					__nextHasNoMarginBottom
					checked={ isSavedCardsEnabled }
					onChange={ setIsSavedCardsEnabled }
					label={ __(
						'Enable payments via saved cards',
						'woocommerce-gateway-stripe'
					) }
					help={ __(
						'If enabled, users will be able to pay with a saved card during checkout. Card details are saved on Stripe servers, not on your store.',
						'woocommerce-gateway-stripe'
					) }
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					checked={ isSepaForIdealEnabled }
					onChange={ setIsSepaForIdealEnabled }
					label={ __(
						'Enable saved iDEAL | Wero payments for repeat payments',
						'woocommerce-gateway-stripe'
					) }
					help={ __(
						'Let customers save iDEAL | Wero as a SEPA Direct Debit method for future purchases. Requires iDEAL | Wero to be enabled.',
						'woocommerce-gateway-stripe'
					) }
				/>
				<ToggleControl
					__nextHasNoMarginBottom
					checked={ isSepaForBancontactEnabled }
					onChange={ setIsSepaForBancontactEnabled }
					label={ __(
						'Enable saved Bancontact payments for repeat payments',
						'woocommerce-gateway-stripe'
					) }
					help={ __(
						'Let customers save Bancontact as a SEPA Direct Debit method for future purchases. Requires Bancontact to be enabled.',
						'woocommerce-gateway-stripe'
					) }
				/>
			</Subsection>
			<Subsection
				title={ __(
					'Transaction preferences',
					'woocommerce-gateway-stripe'
				) }
			>
				<ManualCaptureControl />
			</Subsection>
		</SectionCard>
	);
};

export default PaymentsAndTransactions;
