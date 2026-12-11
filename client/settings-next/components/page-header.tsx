import { Breadcrumb, Stack } from '@wordpress/ui';
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

interface PageHeaderProps {
	paymentsUrl: string;
	isDirty: boolean;
	isSaving: boolean;
	isLoading: boolean;
	onSave: () => void;
}

const PageHeader = ( {
	paymentsUrl,
	isDirty,
	isSaving,
	isLoading,
	onSave,
}: PageHeaderProps ) => (
	<Stack
		direction="row"
		justify="space-between"
		align="center"
		gap="md"
		className="wc-stripe-settings-next__header"
	>
		<Breadcrumb.Root>
			<Breadcrumb.LinkItem href={ paymentsUrl }>
				{ __( 'Payments', 'woocommerce-gateway-stripe' ) }
			</Breadcrumb.LinkItem>
			<Breadcrumb.CurrentItem>
				{ __( 'Stripe Settings', 'woocommerce-gateway-stripe' ) }
			</Breadcrumb.CurrentItem>
		</Breadcrumb.Root>
		{ /* WooCommerce core clears its own unsaved-changes prompt when an element with the `submit` class is clicked. */ }
		<div className="submit">
			<Button
				variant="primary"
				isBusy={ isSaving }
				disabled={ isLoading || isSaving || ! isDirty }
				onClick={ onSave }
			>
				{ __( 'Save', 'woocommerce-gateway-stripe' ) }
			</Button>
		</div>
	</Stack>
);

export default PageHeader;
