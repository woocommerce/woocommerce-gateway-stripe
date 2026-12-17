import { NAMESPACE, STORE_NAME } from '../constants';
import ACTION_TYPES from './action-types';
import { dispatch, select } from '@wordpress/data';
import { __ } from '@wordpress/i18n';
import { apiFetch } from '@wordpress/data-controls';

export function updateSettingsValues( payload ) {
	return {
		type: ACTION_TYPES.SET_SETTINGS_VALUES,
		payload,
	};
}

export function updateSettings( data ) {
	return {
		type: ACTION_TYPES.SET_SETTINGS,
		data,
	};
}

export function updateIsSavingSettings( isSaving, error ) {
	return {
		type: ACTION_TYPES.SET_IS_SAVING_SETTINGS,
		isSaving,
		error,
	};
}

export function updateIsSavingOrderedPaymentMethodIds(
	isSavingOrderedPaymentMethodIds
) {
	return {
		type: ACTION_TYPES.SET_IS_SAVING_ORDERED_PAYMENT_METHOD_IDS,
		isSavingOrderedPaymentMethodIds,
	};
}

export function* saveSettings() {
	let error = null;
	try {
		const settings = select( STORE_NAME ).getSettings();
		let payload = settings;
		if (
			typeof settings.is_apple_pay_enabled === 'boolean' &&
			typeof settings.is_google_pay_enabled === 'boolean' &&
			Array.isArray( settings.apple_pay_button_locations ) &&
			Array.isArray( settings.google_pay_button_locations )
		) {
			// Older servers need the combined values when this tab survives a rollback.
			// Keep the flag out of the store so a GET echo never opts an old client in.
			payload = {
				...settings,
				uses_wallet_fields: true,
				is_express_checkout_enabled:
					settings.is_apple_pay_enabled ||
					settings.is_google_pay_enabled,
				express_checkout_button_locations: [
					...new Set( [
						...settings.apple_pay_button_locations,
						...settings.google_pay_button_locations,
					] ),
				],
			};
		}

		yield updateIsSavingSettings( true, null );

		yield apiFetch( {
			path: `${ NAMESPACE }/settings`,
			method: 'post',
			data: payload,
		} );

		// when the settings are saved, the "test mode" flag might have changed.
		// In that case, we also need to fetch the "account" data again, to make sure we have it up to date.
		yield dispatch( STORE_NAME ).invalidateResolutionForStoreSelector(
			'getAccountData'
		);

		yield dispatch( 'core/notices' ).createSuccessNotice(
			__( 'Settings saved.', 'woocommerce-gateway-stripe' )
		);
	} catch ( e ) {
		error = e;
		// Append the REST error detail (e.g. a Payment Method Configuration
		// update rejected by Stripe) after the generic message so the merchant
		// sees both the outcome and the reason.
		yield dispatch( 'core/notices' ).createErrorNotice(
			e?.message
				? __( 'Error saving settings:', 'woocommerce-gateway-stripe' ) +
						' ' +
						e.message
				: __( 'Error saving settings.', 'woocommerce-gateway-stripe' )
		);
	} finally {
		yield updateIsSavingSettings( false, error );
	}

	return error === null;
}

export function* saveOrderedPaymentMethodIds() {
	try {
		const orderedPaymentMethodIds =
			select( STORE_NAME ).getOrderedPaymentMethodIds();

		yield updateIsSavingOrderedPaymentMethodIds( true );

		yield apiFetch( {
			path: `${ NAMESPACE }/settings/payment_method_order`,
			method: 'post',
			data: {
				ordered_payment_method_ids: orderedPaymentMethodIds,
			},
		} );

		yield dispatch( 'core/notices' ).createSuccessNotice(
			__( 'Saved changed order.', 'woocommerce-gateway-stripe' )
		);
	} catch ( e ) {
		yield dispatch( 'core/notices' ).createErrorNotice(
			__( 'Error saving changed order.', 'woocommerce-gateway-stripe' )
		);
	} finally {
		yield updateIsSavingOrderedPaymentMethodIds( false );
	}
}
