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
				'Choose how customers save payment details and when you capture payments.',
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
					checked={ isSepaForIdealEnabled }
					onChange={ setIsSepaForIdealEnabled }
					label={ __(
						'Enable payments via saved SEPA Direct Debit accounts for iDEAL | Wero',
						'woocommerce-gateway-stripe'
					) }
					help={ __(
						'If enabled, customers paying with iDEAL | Wero can save their account details as a SEPA Direct Debit mandate for future payments.',
						'woocommerce-gateway-stripe'
					) }
				/>
				<ToggleControl
					checked={ isSepaForBancontactEnabled }
					onChange={ setIsSepaForBancontactEnabled }
					label={ __(
						'Enable payments via saved SEPA Direct Debit accounts for Bancontact',
						'woocommerce-gateway-stripe'
					) }
					help={ __(
						'If enabled, customers paying with Bancontact can save their account details as a SEPA Direct Debit mandate for future payments.',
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
