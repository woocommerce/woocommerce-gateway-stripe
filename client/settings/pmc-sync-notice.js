import React, { useContext } from 'react';
import { caution } from '@wordpress/icons';
import InlineNotice from '../components/inline-notice';
import { PMCSyncContext } from './pmc-sync';
import { Button, Icon } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';

const PMCSyncNotice = () => {
	const {
		differences = {},
		editing,
		busy,
		error,
		hasUnsavedChanges,
		startReview,
		apply,
		cancel,
		refresh,
	} = useContext( PMCSyncContext );
	const count = Object.keys( differences ).length;
	const heading = sprintf(
		/* translators: %d: number of differing payment methods. */
		_n(
			'Your store and Stripe account have different settings for %d payment method',
			'Your store and Stripe account have different settings for %d payment methods',
			count,
			'woocommerce-gateway-stripe'
		),
		count
	);
	if ( error ) {
		return (
			<InlineNotice
				status="warning"
				isDismissible={ false }
				spokenMessage={ error || heading }
			>
				<p>{ error }</p>
				<Button
					variant="secondary"
					disabled={ busy }
					onClick={ refresh }
				>
					{ __( 'Refresh comparison', 'woocommerce-gateway-stripe' ) }
				</Button>
			</InlineNotice>
		);
	}
	if ( ! count ) {
		return null;
	}
	return (
		<InlineNotice
			status="warning"
			isDismissible={ false }
			spokenMessage={ error || heading }
		>
			<p className="wc-stripe-pmc-notice__heading">
				<Icon icon={ caution } size={ 20 } />
				<strong>{ heading }</strong>
			</p>
			<p>
				{ __(
					'Checkout uses your store’s settings, so you could miss out on payments you want to accept or accept payments you meant to turn off. Resolve these differences before making further changes.',
					'woocommerce-gateway-stripe'
				) }
			</p>
			{ hasUnsavedChanges && (
				<p>
					{ editing
						? __(
								'Cancel this review and save your other changes before reviewing differences again.',
								'woocommerce-gateway-stripe'
						  )
						: __(
								'Save your changes before reviewing differences.',
								'woocommerce-gateway-stripe'
						  ) }
				</p>
			) }
			{ editing ? (
				<>
					<p>
						{ __(
							'Choose which differing payment methods to enable in the lists below, including Express checkouts. Apply your choices to both your store and Stripe. Other stores sharing this Stripe configuration are also affected.',
							'woocommerce-gateway-stripe'
						) }
					</p>
					<Button
						variant="primary"
						isBusy={ busy }
						disabled={ busy || hasUnsavedChanges }
						onClick={ apply }
					>
						{ __( 'Apply choices', 'woocommerce-gateway-stripe' ) }
					</Button>{ ' ' }
					<Button
						variant="tertiary"
						disabled={ busy }
						onClick={ cancel }
					>
						{ __( 'Cancel', 'woocommerce-gateway-stripe' ) }
					</Button>
				</>
			) : (
				<Button
					variant="primary"
					disabled={ busy || hasUnsavedChanges }
					onClick={ startReview }
				>
					{ __( 'Review differences', 'woocommerce-gateway-stripe' ) }
				</Button>
			) }
		</InlineNotice>
	);
};
export default PMCSyncNotice;
