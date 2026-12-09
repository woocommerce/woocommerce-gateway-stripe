import React, { useCallback, useEffect, useRef, useState } from 'react';
import { isEqual } from 'lodash';
import InlineNotice from '../components/inline-notice';
import paymentMethodsMap from '../payment-methods-map';
import { useSettings } from '../data';
import { useAccount } from '../data/account';
import { NAMESPACE, STORE_NAME } from '../data/constants';
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { useDispatch } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';

const endpoint = `${ NAMESPACE }/account/pmc-review`;
const selections = ( methods = [] ) => [ ...methods ].sort();
const describe = ( selection ) =>
	[
		...selection.upe_checkout_experience_accepted_payments.map(
			( id ) => paymentMethodsMap[ id ]?.label || id
		),
		...( selection.express_checkout === 'yes'
			? [ 'Apple Pay / Google Pay' ]
			: [] ),
	].join( ', ' ) || __( 'None', 'woocommerce-gateway-stripe' );

const PMCSyncNotice = ( { onResolved, hasUnsavedChanges = false } ) => {
	const { settings, isLoading, isSaving } = useSettings();
	const { data, isLoading: isAccountLoading, isRefreshing } = useAccount();
	const hasAccount = Boolean( data?.account?.id );
	const { updateSettings, updateSettingsValues } = useDispatch( STORE_NAME );
	const [ review, setReview ] = useState( null );
	const [ error, setError ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ retry, setRetry ] = useState( 0 );

	const unsavedChanges = useRef( hasUnsavedChanges );
	unsavedChanges.current = hasUnsavedChanges;

	const resolve = useCallback(
		async ( source, revision ) => {
			setBusy( true );
			try {
				const saved = await apiFetch( {
					path: endpoint,
					method: 'POST',
					data: { source, revision },
				} );
				if ( unsavedChanges.current ) {
					// An edit made while the request was pending must survive: merge only
					// the fields resolution owns instead of replacing the whole form state.
					updateSettingsValues( {
						enabled_payment_method_ids:
							saved.enabled_payment_method_ids,
						available_payment_method_ids:
							saved.available_payment_method_ids,
						is_express_checkout_enabled:
							saved.is_express_checkout_enabled,
						is_pmc_enabled: saved.is_pmc_enabled,
					} );
				} else {
					updateSettings( saved );
				}
				onResolved( saved );
				setReview( null );
				setError( '' );
			} catch ( e ) {
				setError( e.message );
				setReview( null );
			} finally {
				setBusy( false );
			}
		},
		[ updateSettings, updateSettingsValues, onResolved ]
	);

	useEffect( () => {
		if (
			isLoading ||
			isAccountLoading ||
			! hasAccount ||
			isSaving ||
			isRefreshing ||
			settings.is_pmc_enabled
		) {
			setReview( null );
			return;
		}
		let cancelled = false;
		setReview( null );
		apiFetch( { path: endpoint } )
			.then( ( result ) => {
				if ( ! cancelled ) {
					setReview( result );
					if (
						result.revision &&
						! result.differs &&
						! unsavedChanges.current
					) {
						resolve( 'stripe', result.revision );
					}
					setError( '' );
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
		hasAccount,
		isSaving,
		isRefreshing,
		settings.is_pmc_enabled,
		settings.is_test_mode_enabled,
		retry,
		resolve,
	] );

	if (
		settings.is_pmc_enabled ||
		isLoading ||
		isAccountLoading ||
		! hasAccount
	) {
		return null;
	}

	if ( error ) {
		return (
			<InlineNotice
				status="warning"
				isDismissible={ false }
				spokenMessage={ error }
			>
				<p>{ error }</p>
				<Button
					variant="secondary"
					onClick={ () => setRetry( retry + 1 ) }
				>
					{ __( 'Refresh comparison', 'woocommerce-gateway-stripe' ) }
				</Button>
			</InlineNotice>
		);
	}
	if ( ! review?.differs ) {
		return null;
	}

	const dirty =
		hasUnsavedChanges ||
		! isEqual(
			selections( settings.enabled_payment_method_ids ),
			selections(
				review.local.upe_checkout_experience_accepted_payments.filter(
					( id ) =>
						settings.available_payment_method_ids?.includes( id )
				)
			)
		) ||
		settings.is_express_checkout_enabled !==
			( review.local.express_checkout === 'yes' );

	return (
		<InlineNotice
			status="warning"
			isDismissible={ false }
			spokenMessage={ __(
				'WooCommerce and the connected Stripe account have different payment methods enabled',
				'woocommerce-gateway-stripe'
			) }
		>
			<p>
				<strong>
					{ __(
						'WooCommerce and the connected Stripe account have different payment methods enabled',
						'woocommerce-gateway-stripe'
					) }
				</strong>
			</p>
			<p>
				{ __(
					'Checkout uses your saved WooCommerce selections until you choose.',
					'woocommerce-gateway-stripe'
				) }
			</p>
			<p>
				{ sprintf(
					/* translators: %s: enabled payment methods. */
					__( 'WooCommerce: %s', 'woocommerce-gateway-stripe' ),
					describe( review.local )
				) }
			</p>
			<p>
				{ sprintf(
					/* translators: %s: enabled payment methods. */
					__( 'Stripe: %s', 'woocommerce-gateway-stripe' ),
					describe( { ...review.stripe, express_checkout: 'no' } ) +
						( review.wallets.apple_pay ? ', Apple Pay' : '' ) +
						( review.wallets.google_pay ? ', Google Pay' : '' )
				) }
			</p>
			<p>
				{ __(
					'Use WooCommerce updates this Stripe configuration, including for other stores sharing it. Use Stripe updates this store.',
					'woocommerce-gateway-stripe'
				) }
			</p>
			{ dirty && (
				<p>
					{ __(
						'Save your changes before choosing.',
						'woocommerce-gateway-stripe'
					) }
				</p>
			) }
			<Button
				variant="primary"
				disabled={ busy || dirty || isSaving }
				onClick={ () => resolve( 'woocommerce', review.revision ) }
			>
				{ __( 'Use WooCommerce', 'woocommerce-gateway-stripe' ) }
			</Button>{ ' ' }
			<Button
				variant="secondary"
				disabled={ busy || dirty || isSaving }
				onClick={ () => resolve( 'stripe', review.revision ) }
			>
				{ __( 'Use Stripe', 'woocommerce-gateway-stripe' ) }
			</Button>
		</InlineNotice>
	);
};

export default PMCSyncNotice;
