import type { ComponentType } from 'react';
import PaymentMethodsMap from 'wcstripe/payment-methods-map';
import {
	BNPL_METHODS,
	PAYMENT_METHOD_UNAVAILABLE_REASONS,
} from 'wcstripe/stripe-utils/constants';

export interface PaymentMethodIconProps {
	size?: 'small' | 'medium';
	alt?: string;
}

export interface PaymentMethodConfig {
	id: string;
	label: string;
	description: string;
	Icon: ComponentType< PaymentMethodIconProps >;
	allows_manual_capture?: boolean;
	supportsRecurring?: boolean;
}

export type UnavailableReason =
	| ( typeof PAYMENT_METHOD_UNAVAILABLE_REASONS )[ keyof typeof PAYMENT_METHOD_UNAVAILABLE_REASONS ]
	| null;

export type GetUnavailableReason = ( id: string ) => UnavailableReason;

const methodsMap = PaymentMethodsMap as unknown as Record<
	string,
	PaymentMethodConfig | undefined
>;

/**
 * Returns the display config for a payment method, or null when the method has no icon or label.
 *
 * The stored order also carries ids that are rendered elsewhere (Link, Amazon Pay) or that the
 * frontend does not know yet; the legacy list skips those the same way.
 */
export const getPaymentMethodConfig = (
	id: string
): PaymentMethodConfig | null => {
	const config = methodsMap[ id ];
	return config?.Icon && config?.label ? config : null;
};

const bnplMethodIds: readonly string[] = BNPL_METHODS;

export const isBnplMethod = ( id: string ): boolean =>
	bnplMethodIds.includes( id );

/**
 * Moves methods the store cannot offer to the end of the list, keeping the stored order within each
 * group, so irrelevant methods don't push usable ones out of view. Plugin conflicts come before other
 * reasons because the merchant can resolve them from this screen's context. Mirrors the legacy
 * `usePaymentMethodsSortedByAvailability()` in `client/settings/general-settings-section/payment-methods-list.js`.
 */
export const sortByAvailability = (
	ids: string[],
	getUnavailableReason: GetUnavailableReason
): string[] => {
	const available: string[] = [];
	const pluginConflict: string[] = [];
	const unavailable: string[] = [];

	ids.forEach( ( id ) => {
		const reason = getUnavailableReason( id );
		if ( reason === null ) {
			available.push( id );
		} else if (
			reason ===
			PAYMENT_METHOD_UNAVAILABLE_REASONS.OFFICIAL_PLUGIN_CONFLICT
		) {
			pluginConflict.push( id );
		} else {
			unavailable.push( id );
		}
	} );

	return [ ...available, ...pluginConflict, ...unavailable ];
};

/**
 * Splits the stored order into the checkout and buy-now-pay-later tabs, dropping ids without a
 * display config. BNPL methods appear only in their own tab.
 */
export const groupPaymentMethodIds = (
	orderedIds: string[]
): { checkout: string[]; bnpl: string[] } => {
	const listed = orderedIds.filter(
		( id ) => getPaymentMethodConfig( id ) !== null
	);
	return {
		checkout: listed.filter( ( id ) => ! isBnplMethod( id ) ),
		bnpl: listed.filter( isBnplMethod ),
	};
};

/**
 * An unavailable method stays toggleable while it is enabled, so the merchant can still turn it off.
 */
export const isToggleDisabled = (
	unavailableReason: UnavailableReason,
	isEnabled: boolean
): boolean => unavailableReason !== null && ! isEnabled;

export const toggleId = (
	ids: string[],
	id: string,
	isEnabled: boolean
): string[] => {
	const withoutId = ids.filter( ( existing ) => existing !== id );
	return isEnabled ? [ ...withoutId, id ] : withoutId;
};
