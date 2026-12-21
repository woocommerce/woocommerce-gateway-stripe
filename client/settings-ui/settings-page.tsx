import SaveButton from './components/save-button';
import Snackbars from './components/snackbars';
import { useAccount, useSettings } from './data';
import { useDeepLinkScroll } from './hooks/use-deep-link-scroll';
import { getDeepLinkedSectionId } from './deep-link';
import { useDirtyState } from './hooks/use-dirty-state';
import { useUnsavedChangesWarning } from './hooks/use-unsaved-changes-warning';
import AdaptivePricing from './sections/adaptive-pricing';
import CustomerBankStatement from './sections/customer-bank-statement';
import HelpAndResources from './sections/help-and-resources';
import PaymentMethodsSection from './sections/payment-methods';
import PaymentsAndTransactions from './sections/payments-and-transactions';
import PlaceholderSection from './sections/placeholder-section';
import { NEXT_STEPS_ID, TEST_CHECKOUT_ID } from './sections/section-ids';
import SmartCheckout from './sections/smart-checkout';
import StripeConnection from './sections/stripe-connection';
import { Page } from '@wordpress/admin-ui';
import { __ } from '@wordpress/i18n';
import { Breadcrumb, Stack } from '@wordpress/ui';
import './style.scss';

interface SettingsPageProps {
	paymentsUrl: string;
}

const SettingsPage = ( { paymentsUrl }: SettingsPageProps ) => {
	const { settings, isLoading, isSaving, saveSettings } = useSettings();
	const { isDirty, markClean } = useDirtyState( settings, isLoading );
	useUnsavedChangesWarning( isDirty );

	const { isLoading: isAccountLoading } = useAccount();
	useDeepLinkScroll(
		getDeepLinkedSectionId( window.location.search ),
		! isLoading && ! isAccountLoading
	);

	const onSave = async () => {
		if ( await saveSettings() ) {
			markClean();
		}
	};

	return (
		<>
			<Page
				className="wc-stripe-settings-next"
				ariaLabel={ __(
					'Stripe Settings',
					'woocommerce-gateway-stripe'
				) }
				breadcrumbs={
					<Breadcrumb.Root>
						<Breadcrumb.LinkItem href={ paymentsUrl }>
							{ __( 'Payments', 'woocommerce-gateway-stripe' ) }
						</Breadcrumb.LinkItem>
						<Breadcrumb.CurrentItem render={ <h1 /> }>
							{ __(
								'Stripe Settings',
								'woocommerce-gateway-stripe'
							) }
						</Breadcrumb.CurrentItem>
					</Breadcrumb.Root>
				}
				actions={
					<SaveButton
						isDirty={ isDirty }
						isSaving={ isSaving }
						isLoading={ isLoading }
						onSave={ onSave }
					/>
				}
				showSidebarToggle={ false }
				hasPadding
			>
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
						<StripeConnection />
						<PaymentMethodsSection />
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
			</Page>
			<Snackbars />
		</>
	);
};

export default SettingsPage;
