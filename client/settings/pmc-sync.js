import {
	createContext,
	useCallback,
	useContext,
	useEffect,
	useRef,
	useState,
} from 'react';
import { isEqual } from 'lodash';
import { useSettings } from '../data';
import { useAccount } from '../data/account';
import { NAMESPACE, STORE_NAME } from '../data/constants';
import { useDispatch } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import { __, sprintf } from '@wordpress/i18n';

const endpoint = `${ NAMESPACE }/account/pmc-review`;
export const PMCSyncContext = createContext( {} );

export const usePMCSync = ( onResolved, hasUnsavedChanges ) => {
	const { settings, isLoading, isSaving } = useSettings();
	const { data, isLoading: isAccountLoading, isRefreshing } = useAccount();
	const accountId = data?.account?.id;
	const { updateSettings, updateSettingsValues } = useDispatch( STORE_NAME );
	const [ review, setReview ] = useState( null );
	const [ choices, setChoices ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ retry, setRetry ] = useState( 0 );
	const current = useRef();
	current.current = { settings, hasUnsavedChanges, accountId };
	const pending = useRef( false );

	const resolve = useCallback(
		async ( request ) => {
			if ( pending.current ) {
				return;
			}
			pending.current = true;
			setBusy( true );
			const before = current.current;
			try {
				const saved = await apiFetch( {
					path: endpoint,
					method: 'POST',
					data: request,
				} );
				const latest = current.current;
				if (
					latest.accountId !== before.accountId ||
					latest.settings.is_test_mode_enabled !==
						before.settings.is_test_mode_enabled
				) {
					return;
				}
				// Auto-resolution can overlap an edit before the disabled controls render. Only
				// refresh fields whose values still match the snapshot from the request start.
				if ( latest.hasUnsavedChanges ) {
					updateSettingsValues(
						Object.fromEntries(
							Object.entries( saved ).filter( ( [ key ] ) =>
								isEqual(
									latest.settings[ key ],
									before.settings[ key ]
								)
							)
						)
					);
				} else {
					updateSettings( saved );
				}
				onResolved( saved );
				setReview( null );
				setChoices( null );
				setError( '' );
			} catch ( e ) {
				setError( e.message );
				setReview( null );
				setChoices( null );
			} finally {
				pending.current = false;
				setBusy( false );
			}
		},
		[ updateSettings, updateSettingsValues, onResolved ]
	);

	useEffect( () => {
		setReview( null );
		setChoices( null );
		setError( '' );
		if (
			isLoading ||
			isAccountLoading ||
			! accountId ||
			isSaving ||
			isRefreshing ||
			settings.is_pmc_enabled
		) {
			return;
		}
		let cancelled = false;
		apiFetch( { path: endpoint } )
			.then( ( result ) => {
				if ( cancelled ) {
					return;
				}
				setReview( result );
				if (
					result.revision &&
					! result.differs &&
					! current.current.hasUnsavedChanges
				) {
					resolve( { source: 'stripe', revision: result.revision } );
				}
			} )
			.catch( ( e ) => {
				if ( ! cancelled ) {
					setError( e.message );
				}
			} );
		return () => {
			cancelled = true;
		};
	}, [
		isLoading,
		isAccountLoading,
		accountId,
		isSaving,
		isRefreshing,
		settings.is_pmc_enabled,
		settings.is_test_mode_enabled,
		retry,
		resolve,
	] );

	const differences = review?.differences || {};
	const initialChoices = () =>
		Object.fromEntries(
			Object.entries( differences ).map( ( [ id, difference ] ) => [
				id,
				difference.overridable ? difference.local : difference.stripe,
			] )
		);
	const startReview = () => {
		if ( hasUnsavedChanges || busy || isSaving ) {
			return;
		}
		setChoices( initialChoices() );
	};
	return {
		differences,
		choices,
		busy,
		error,
		hasUnsavedChanges,
		editing: choices !== null,
		startReview,
		cancel: () => setChoices( null ),
		refresh: () => setRetry( ( value ) => value + 1 ),
		setChoice: ( id, value ) => {
			if ( hasUnsavedChanges || busy || isSaving || pending.current ) {
				return;
			}
			setChoices( ( previous ) => ( {
				...( previous ?? initialChoices() ),
				[ id ]: value,
			} ) );
		},
		apply: () => {
			if ( choices && ! hasUnsavedChanges && ! isSaving ) {
				resolve( {
					source: 'custom',
					revision: review.revision,
					choices,
				} );
			}
		},
	};
};

export const usePMCSyncControl = (
	id,
	checked,
	onChange,
	disabled = false
) => {
	const {
		differences = {},
		choices,
		editing,
		busy,
		hasUnsavedChanges,
		setChoice,
	} = useContext( PMCSyncContext );
	const difference = differences[ id ];
	const blocked =
		busy ||
		( Object.keys( differences ).length > 0 &&
			( hasUnsavedChanges || ! difference || ! difference.overridable ) );
	const description = difference
		? sprintf(
				/* translators: %1$s: WooCommerce enabled state, %2$s: Stripe enabled state. */
				__(
					'WooCommerce: %1$s. Stripe: %2$s.',
					'woocommerce-gateway-stripe'
				),
				difference.local
					? __( 'Enabled', 'woocommerce-gateway-stripe' )
					: __( 'Disabled', 'woocommerce-gateway-stripe' ),
				difference.stripe
					? __( 'Enabled', 'woocommerce-gateway-stripe' )
					: __( 'Disabled', 'woocommerce-gateway-stripe' )
		  ) +
		  ( ! difference.overridable
				? ' ' +
				  __(
						'Stripe does not allow changing this method. Applying will use Stripe’s setting.',
						'woocommerce-gateway-stripe'
				  )
				: '' )
		: '';
	return {
		difference,
		description,
		editing,
		control: {
			checked: difference ? choices?.[ id ] ?? difference.local : checked,
			disabled: Boolean( blocked || ( disabled && ! difference ) ),
			onChange: ( value ) => {
				if ( blocked || ( disabled && ! difference ) ) {
					return;
				}
				if ( difference ) {
					setChoice( id, value );
				} else {
					onChange( value );
				}
			},
		},
	};
};
