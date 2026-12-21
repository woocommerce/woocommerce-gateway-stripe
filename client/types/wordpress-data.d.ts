/**
 * `@wordpress/data` 6.x ships no type declarations. Declare only what the rebuilt settings UI uses;
 * callers cast the result in `client/settings-next/data.ts`.
 */
declare module '@wordpress/data' {
	export function useDispatch( storeName: string ): unknown;
	export function useSelect< T >(
		mapSelect: ( select: ( storeName: string ) => unknown ) => T,
		deps: unknown[]
	): T;
}
