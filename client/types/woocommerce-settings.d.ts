/**
 * `@woocommerce/settings` is a webpack external served by WooCommerce, so it has no installed types.
 * Only the calls the rebuilt settings UI makes are declared.
 */
declare module '@woocommerce/settings' {
	export function getSetting< T = unknown >( name: string, fallback?: T ): T;
}
