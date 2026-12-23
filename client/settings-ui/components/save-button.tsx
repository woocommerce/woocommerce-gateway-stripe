import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

interface SaveButtonProps {
	isDirty: boolean;
	isSaving: boolean;
	isLoading: boolean;
	onSave: () => void;
}

const SaveButton = ( {
	isDirty,
	isSaving,
	isLoading,
	onSave,
}: SaveButtonProps ) => (
	<Button
		variant="primary"
		isBusy={ isSaving }
		disabled={ isLoading || isSaving || ! isDirty }
		onClick={ onSave }
	>
		{ __( 'Save', 'woocommerce-gateway-stripe' ) }
	</Button>
);

export default SaveButton;
