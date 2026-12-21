/**
 * Typed readers for `wc_stripe_settings_params`.
 *
 * `wp_localize_script()` turns PHP `true` into `'1'` and `false` into `''`, so a plain truthiness check
 * would treat the string `'0'` as true. These helpers keep that conversion in one place.
 */
const getParams = (): WCStripeSettingsParams =>
	window.wc_stripe_settings_params ?? {};

export const getBooleanParam = ( key: string ): boolean => {
	const value = getParams()[ key ];
	return value === '1' || value === true;
};

export const getStringParam = ( key: string ): string | null => {
	const value = getParams()[ key ];
	return typeof value === 'string' && value !== '' ? value : null;
};
