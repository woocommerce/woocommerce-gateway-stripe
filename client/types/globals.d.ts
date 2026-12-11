/**
 * Values localized by `WC_Stripe_Settings_Controller::admin_scripts()`.
 *
 * `wp_localize_script()` casts scalars to strings, so booleans arrive as `'1'` or `''`.
 * Read them through `client/settings-next/params.ts` rather than directly.
 */
interface WCStripeSettingsParams {
	is_test_mode?: string;
	is_oc_available?: string;
	is_oc_offered?: string;
	is_oc_enabled?: string;
	oc_layout?: string;
	adaptive_pricing_unavailable_reason?: string | null;
	account_country?: string;
	plugin_version?: string;
	[ key: string ]: unknown;
}

interface Window {
	wc_stripe_settings_params?: WCStripeSettingsParams;
}

declare module '*.scss';
