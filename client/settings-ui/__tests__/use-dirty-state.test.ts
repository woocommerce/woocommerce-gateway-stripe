import { act, renderHook } from '@testing-library/react';
import { useDirtyState } from '../hooks/use-dirty-state';
import type { StripeSettings } from 'wcstripe/types/settings';

const makeSettings = ( overrides: Partial< StripeSettings > = {} ) =>
	( { is_saved_cards_enabled: true, ...overrides } ) as StripeSettings;

describe( 'useDirtyState', () => {
	it( 'is clean until settings change after loading', () => {
		const loaded = makeSettings();
		const { result, rerender } = renderHook(
			( { settings, isLoading } ) => useDirtyState( settings, isLoading ),
			{ initialProps: { settings: makeSettings(), isLoading: true } }
		);
		expect( result.current.isDirty ).toBe( false );

		rerender( { settings: loaded, isLoading: false } );
		expect( result.current.isDirty ).toBe( false );

		rerender( {
			settings: makeSettings( { is_saved_cards_enabled: false } ),
			isLoading: false,
		} );
		expect( result.current.isDirty ).toBe( true );
	} );

	it( 'becomes clean again after markClean', () => {
		const { result, rerender } = renderHook(
			( { settings } ) => useDirtyState( settings, false ),
			{ initialProps: { settings: makeSettings() } }
		);
		rerender( {
			settings: makeSettings( { is_saved_cards_enabled: false } ),
		} );
		expect( result.current.isDirty ).toBe( true );

		act( () => result.current.markClean() );
		expect( result.current.isDirty ).toBe( false );
	} );

	it( 'is clean when an edit is reverted', () => {
		const { result, rerender } = renderHook(
			( { settings } ) => useDirtyState( settings, false ),
			{ initialProps: { settings: makeSettings() } }
		);
		rerender( {
			settings: makeSettings( { is_saved_cards_enabled: false } ),
		} );
		rerender( { settings: makeSettings() } );
		expect( result.current.isDirty ).toBe( false );
	} );
} );
