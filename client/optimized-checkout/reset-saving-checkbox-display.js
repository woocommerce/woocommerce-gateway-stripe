import { HIDE_SAVE_CHECKBOX_CLASS } from 'wcstripe/optimized-checkout/handle-display-of-saving-checkbox';

/**
 * Remove the Stripe-specific class from the body element.
 *
 * This allows callers to remove the Stripe-specific class from the body element,
 * which should occur when another payment gateway is selected.
 *
 * @see handleDisplayOfSavingCheckbox()
 */
export const resetSavingCheckboxDisplay = () => {
	document.body.classList.remove( HIDE_SAVE_CHECKBOX_CLASS );
};
