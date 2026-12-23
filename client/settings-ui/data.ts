/**
 * Typed entry point to the `wc/stripe` store for the rebuilt settings UI.
 *
 * The store and its hooks are JavaScript. Components in this tree import from here rather than from
 * `wcstripe/data` so that untyped values are cast in exactly one place, and so tests have a single
 * module to mock.
 */
import type { ComponentProps } from 'react';
import type { SnackbarList } from '@wordpress/components';
import * as data from 'wcstripe/data';
import * as accountData from 'wcstripe/data/account';
import * as wpData from '@wordpress/data';
// Registers the `core/notices` store. WooCommerce's admin app usually loads it, but that app doesn't run
// on the full-page settings screen, and importing it here makes `wp-notices` a script dependency.
import '@wordpress/notices';
import type { StripeSettings, OCLayout } from 'wcstripe/types/settings';
import type { StripeAccountResponse } from 'wcstripe/types/account';

export type SettingHook< T > = () => [ T, ( value: T ) => void ];

export interface UseSettingsResult {
	settings: StripeSettings;
	isLoading: boolean;
	isSaving: boolean;
	// Resolves to false when the request failed; the store has already shown an error notice.
	saveSettings: () => Promise< boolean >;
}

export interface UseAccountResult {
	data: StripeAccountResponse;
	isLoading: boolean;
	isRefreshing: boolean;
	refreshAccount: () => Promise< void >;
}

export const useSettings = data.useSettings as () => UseSettingsResult;
export const useAccount = accountData.useAccount as () => UseAccountResult;

export const useIsStripeEnabled =
	data.useIsStripeEnabled as SettingHook< boolean >;
export const useTestMode = data.useTestMode as SettingHook< boolean >;
export const useSavedCards = data.useSavedCards as SettingHook< boolean >;
export const useSepaTokensForIdeal =
	data.useSepaTokensForIdeal as SettingHook< boolean >;
export const useSepaTokensForBancontact =
	data.useSepaTokensForBancontact as SettingHook< boolean >;
export const useManualCapture = data.useManualCapture as SettingHook< boolean >;
export const useIsShortAccountStatementEnabled =
	data.useIsShortAccountStatementEnabled as SettingHook< boolean >;
export const useDebugLog = data.useDebugLog as SettingHook< boolean >;
export const useIsOCEnabled = data.useIsOCEnabled as SettingHook< boolean >;
export const useOCLayout = data.useOCLayout as SettingHook< OCLayout >;
export const useIsAdaptivePricingEnabled =
	data.useIsAdaptivePricingEnabled as SettingHook< boolean >;
export const useEnabledPaymentMethodIds =
	data.useEnabledPaymentMethodIds as SettingHook< string[] >;
export const useApplePayEnabledSettings =
	data.useApplePayEnabledSettings as SettingHook< boolean >;
export const useGooglePayEnabledSettings =
	data.useGooglePayEnabledSettings as SettingHook< boolean >;

export const useGetAvailablePaymentMethodIds =
	data.useGetAvailablePaymentMethodIds as () => string[];

// Read-only: Payment Method Configuration sync is decided server-side, not by a setting the merchant edits.
export const useIsPMCEnabled = data.useIsPMCEnabled as () => boolean;

interface NoticeActions {
	createSuccessNotice: ( message: string ) => void;
	createErrorNotice: ( message: string ) => void;
	removeNotice: ( id: string ) => void;
}

export const useNotices = () =>
	wpData.useDispatch( 'core/notices' ) as NoticeActions;

export type NoticeList = ComponentProps< typeof SnackbarList >[ 'notices' ];

export const useNoticeList = (): NoticeList =>
	wpData.useSelect(
		( select ) =>
			(
				select( 'core/notices' ) as { getNotices: () => NoticeList }
			 ).getNotices(),
		[]
	);

export const useAmazonPayEnabledSettings =
	data.useAmazonPayEnabledSettings as SettingHook< boolean >;

export interface UseOrderedPaymentMethodIdsResult {
	orderedPaymentMethodIds: string[];
}

// Only the stored order is exposed: reordering is not part of the rebuilt UI yet.
export const useGetOrderedPaymentMethodIds =
	data.useGetOrderedPaymentMethodIds as () => UseOrderedPaymentMethodIdsResult;
