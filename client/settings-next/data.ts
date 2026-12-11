/**
 * Typed entry point to the `wc/stripe` store for the rebuilt settings UI.
 *
 * The store and its hooks are JavaScript. Components in this tree import from here rather than from
 * `wcstripe/data` so that untyped values are cast in exactly one place, and so tests have a single
 * module to mock.
 */
import * as data from 'wcstripe/data';
import * as accountData from 'wcstripe/data/account';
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
