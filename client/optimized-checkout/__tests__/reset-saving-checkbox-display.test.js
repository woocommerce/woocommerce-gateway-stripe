import { HIDE_SAVE_CHECKBOX_CLASS } from 'wcstripe/optimized-checkout/handle-display-of-saving-checkbox';
import { resetSavingCheckboxDisplay } from 'wcstripe/optimized-checkout/reset-saving-checkbox-display';

describe( 'resetSavingCheckboxDisplay', () => {
	afterEach( () => {
		document.body.className = '';
	} );

	it( 'Removes the hide class from the body', () => {
		document.body.classList.add( HIDE_SAVE_CHECKBOX_CLASS );

		resetSavingCheckboxDisplay();

		expect(
			document.body.classList.contains( HIDE_SAVE_CHECKBOX_CLASS )
		).toBe( false );
	} );

	it( 'Leaves other body classes in place', () => {
		document.body.classList.add( HIDE_SAVE_CHECKBOX_CLASS, 'other-class' );

		resetSavingCheckboxDisplay();

		expect( document.body.classList.contains( 'other-class' ) ).toBe(
			true
		);
	} );
} );
