import { useEffect } from 'react';
import PageHeader from './components/page-header';
import { useSettings } from './data';
import { getDeepLinkedSectionId } from './deep-link';
import { useDirtyState } from './hooks/use-dirty-state';
import { useUnsavedChangesWarning } from './hooks/use-unsaved-changes-warning';
import AdaptivePricing from './sections/adaptive-pricing';
import CustomerBankStatement from './sections/customer-bank-statement';
import HelpAndResources from './sections/help-and-resources';
import PaymentsAndTransactions from './sections/payments-and-transactions';
import PlaceholderSection from './sections/placeholder-section';
import {
	NEXT_STEPS_ID,
	PAYMENT_METHODS_ID,
	STRIPE_CONNECTION_ID,
	TEST_CHECKOUT_ID,
} from './sections/section-ids';
import SmartCheckout from './sections/smart-checkout';
import { __ } from '@wordpress/i18n';
import { Stack } from '@wordpress/ui';
import './style.scss';

interface SettingsPageProps {
	paymentsUrl: string;
}

const SettingsPage = ( { paymentsUrl }: SettingsPageProps ) => {
	const { settings, isLoading, isSaving, saveSettings } = useSettings();
	const { isDirty, markClean } = useDirtyState( settings, isLoading );
	useUnsavedChangesWarning( isDirty );

	useEffect( () => {
		if ( isLoading ) {
			return;
		}
		const sectionId = getDeepLinkedSectionId( window.location.search );
		if ( sectionId ) {
			document
				.getElementById( sectionId )
				?.scrollIntoView( { block: 'start' } );
		}
	}, [ isLoading ] );

	const onSave = async () => {
		if ( await saveSettings() ) {
			markClean();
		}
	};

	return (
		<div className="wc-stripe-settings-next">
			<PageHeader
				paymentsUrl={ paymentsUrl }
				isDirty={ isDirty }
				isSaving={ isSaving }
				isLoading={ isLoading }
				onSave={ onSave }
			/>
			{ /* Sections read settings defaults until the first fetch resolves, so they wait for it rather than flash wrong values. */ }
			{ ! isLoading && (
				<Stack
					direction="column"
					gap="xl"
					className="wc-stripe-settings-next__sections"
				>
					<PlaceholderSection
						id={ NEXT_STEPS_ID }
						title={ __(
							'Next steps',
							'woocommerce-gateway-stripe'
						) }
					/>
					<PlaceholderSection
						id={ STRIPE_CONNECTION_ID }
						title={ __(
							'Stripe connection',
							'woocommerce-gateway-stripe'
						) }
					/>
					<PlaceholderSection
						id={ PAYMENT_METHODS_ID }
						title={ __(
							'Payment methods',
							'woocommerce-gateway-stripe'
						) }
					/>
					<PaymentsAndTransactions />
					<CustomerBankStatement />
					<SmartCheckout />
					<AdaptivePricing />
					<PlaceholderSection
						id={ TEST_CHECKOUT_ID }
						title={ __(
							'Test your checkout',
							'woocommerce-gateway-stripe'
						) }
					/>
					<HelpAndResources />
				</Stack>
			) }
		</div>
	);
};

export default SettingsPage;
