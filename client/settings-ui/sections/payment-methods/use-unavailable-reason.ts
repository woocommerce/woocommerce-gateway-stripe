import { getSetting } from '@woocommerce/settings';
import { useCallback } from 'react';
import { useIsAdaptivePricingEnabled, useIsOCEnabled } from '../../data';
import type { GetUnavailableReason, UnavailableReason } from './helpers';
import getPaymentMethodUnavailableReason from 'wcstripe/utils/get-payment-method-unavailable-reason';

/**
 * Returns a function that explains why a payment method can't be offered, using the same inputs as the
 * legacy `usePaymentMethodUnavailableReason()` hook. It returns a function rather than a value so a list
 * can sort by availability without calling a hook per row.
 */
export const useUnavailableReasonGetter = (): GetUnavailableReason => {
	const [ isOCEnabled ] = useIsOCEnabled();
	const [ isAdaptivePricingEnabled ] = useIsAdaptivePricingEnabled();
	const isAdaptivePricingSupported = isOCEnabled && isAdaptivePricingEnabled;
	const storeCurrencyCode =
		getSetting< { code?: string } | undefined >( 'currency' )?.code ?? null;

	return useCallback(
		( paymentMethodId: string ) =>
			getPaymentMethodUnavailableReason( {
				paymentMethodId,
				storeCurrencyCode,
				isAdaptivePricingSupported,
			} ) as UnavailableReason,
		[ storeCurrencyCode, isAdaptivePricingSupported ]
	);
};
