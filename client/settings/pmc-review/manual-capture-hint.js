import React from 'react';
import { Icon, info } from '@wordpress/icons';
import paymentMethodsMap from '../../payment-methods-map';
import { getMethodLabel } from './method-label';
import { VisuallyHidden } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { useManualCapture } from 'wcstripe/data';
import Tooltip from 'wcstripe/components/tooltip';

// Methods outside the map are wallets and express methods, which the regular list does not
// restrict under manual capture either.
const isBlockedByManualCapture = ( id ) =>
	Boolean( paymentMethodsMap[ id ] ) &&
	! paymentMethodsMap[ id ].allows_manual_capture;

const ManualCaptureHint = ( { id } ) => {
	const [ isManualCaptureEnabled ] = useManualCapture();

	if ( ! isManualCaptureEnabled || ! isBlockedByManualCapture( id ) ) {
		return null;
	}

	const text = sprintf(
		/* translators: %s: a payment method name. */
		__(
			'%s is not available to your customers when the "manual capture" setting is enabled.',
			'woocommerce-gateway-stripe'
		),
		getMethodLabel( id )
	);

	return (
		<Tooltip content={ text }>
			<span className="wc-stripe-pmc-review__capture-hint">
				<Icon icon={ info } size={ 20 } />
				<VisuallyHidden>{ text }</VisuallyHidden>
			</span>
		</Tooltip>
	);
};

export default ManualCaptureHint;
