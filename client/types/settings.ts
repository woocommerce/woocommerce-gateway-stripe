/**
 * Shape of `GET /wc/v3/wc_stripe/settings`.
 *
 * Only the fields the rebuilt settings UI reads are listed. The endpoint returns more, and the store keeps
 * the whole object so that `saveSettings()` can POST it back unchanged.
 */
export interface StripeSettings {
	is_stripe_enabled: boolean;
	is_test_mode_enabled: boolean;
	enabled_payment_method_ids: string[];
	available_payment_method_ids: string[];
	ordered_payment_method_ids: string[];
	is_express_checkout_enabled: boolean;
	is_apple_pay_enabled: boolean;
	is_google_pay_enabled: boolean;
	is_manual_capture_enabled: boolean;
	is_saved_cards_enabled: boolean;
	is_sepa_tokens_for_ideal_enabled: boolean;
	is_sepa_tokens_for_bancontact_enabled: boolean;
	is_short_statement_descriptor_enabled: boolean;
	is_debug_log_enabled: boolean;
	is_oc_enabled: boolean;
	is_ap_enabled: boolean;
	oc_layout: OCLayout;
	is_pmc_enabled: boolean;
	[ key: string ]: unknown;
}

export type OCLayout = 'accordion' | 'tabs';
