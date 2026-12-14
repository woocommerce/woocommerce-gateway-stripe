import { getSetting } from '@woocommerce/settings';
import React, { useContext, useMemo } from 'react';
import styled from '@emotion/styled';
import clsx from 'clsx';
import { Icon as IconComponent, dragHandle } from '@wordpress/icons';
import { Reorder } from 'framer-motion';
import { PMCSyncContext } from '../pmc-sync';
import PaymentMethodsMap from '../../payment-methods-map';
import PaymentMethodDescription from './payment-method-description';
import PaymentMethod from './payment-method';
import getPaymentMethodUnavailableReason from 'utils/get-payment-method-unavailable-reason';
import {
	useGetOrderedPaymentMethodIds,
	useIsAdaptivePricingEnabled,
	useIsOCEnabled,
	useManualCapture,
} from 'wcstripe/data';
import { useAccount } from 'wcstripe/data/account';
import { PAYMENT_METHOD_UNAVAILABLE_REASONS } from 'wcstripe/stripe-utils/constants';
import { getFormattedPaymentMethodDescription } from 'wcstripe/settings/general-settings-section/get-formatted-payment-method-description';

const List = styled.ul`
	margin: 0;

	> li {
		margin: 0;
		padding: 16px 24px 14px 24px;

		@media ( min-width: 660px ) {
			padding: 24px 24px 24px 24px;
		}

		&:not( :last-child ) {
			box-shadow: inset 0 -1px 0 #e8eaeb;
		}

		&.expanded {
			box-shadow: none;
			padding-bottom: 0;
		}
	}

	> div {
		margin: 0;
		padding: 16px 24px 14px 24px;

		@media ( min-width: 660px ) {
			padding: 16px 24px 24px 24px;
		}

		&:not( :last-child ) {
			box-shadow: inset 0 -1px 0 #e8eaeb;
		}
	}
`;

const DraggableList = styled( Reorder.Group )`
	margin: 0;

	> li {
		margin: 0;
		padding: 16px 24px 14px 24px;
		background-color: #fff;
		cursor: grab;

		@media ( min-width: 660px ) {
			padding: 24px 24px 24px 24px;
		}

		&:not( :last-child ) {
			box-shadow: inset 0 -1px 0 #e8eaeb;
		}
	}
`;

const DraggableListElement = styled( Reorder.Item )`
	display: flex;
	flex-wrap: nowrap;
	gap: 16px;

	@media ( min-width: 660px ) {
		align-items: center;
	}

	&.has-overlay {
		position: relative;

		&:after {
			content: '';
			position: absolute;
			// adds some spacing for the borders, so that they're not part of the opacity
			top: 1px;
			bottom: 1px;
			// ensures that the info icon isn't part of the opacity
			left: 55px;
			right: 0;
			background: white;
			opacity: 0.5;
			pointer-events: none;
		}
	}

	svg.drag-handle {
		transform: rotate( 90deg );
	}
`;

const PaymentMethodWrapper = styled.div`
	display: flex;
	flex-direction: column;
	gap: 20px;

	@media ( min-width: 660px ) {
		flex-direction: row;
		flex-wrap: nowrap;
		align-items: center;
	}
`;

/**
 * Hook to sort the payment methods based on whether the payment method is supported by the store currency.
 * Unsupported payment methods are placed at the end of the list so irrelevant payment methods don't clutter the screen.
 *
 * @param {string[]} orderedPaymentMethodIds Ordered payment method IDs.
 * @return {string[]} Sorted payment method IDs.
 */
const usePaymentMethodsSortedByAvailability = ( orderedPaymentMethodIds ) => {
	const [ isAdaptivePricingEnabled ] = useIsAdaptivePricingEnabled();
	const [ isOCEnabled ] = useIsOCEnabled();
	const storeCurrencyCode = getSetting( 'currency' )?.code;
	const isAdaptivePricingSupported = isOCEnabled && isAdaptivePricingEnabled;

	const sortedPaymentMethodIds = useMemo( () => {
		const availablePaymentMethodIds = [];
		const pluginConflictPaymentMethodIds = [];
		const unavailablePaymentMethodIds = [];

		orderedPaymentMethodIds.forEach( ( paymentMethodId ) => {
			const unavailableReason = getPaymentMethodUnavailableReason( {
				paymentMethodId,
				storeCurrencyCode,
				isAdaptivePricingSupported,
			} );
			if ( unavailableReason === null ) {
				availablePaymentMethodIds.push( paymentMethodId );
			} else if (
				unavailableReason ===
				PAYMENT_METHOD_UNAVAILABLE_REASONS.OFFICIAL_PLUGIN_CONFLICT
			) {
				pluginConflictPaymentMethodIds.push( paymentMethodId );
			} else {
				unavailablePaymentMethodIds.push( paymentMethodId );
			}
		} );

		return [
			...availablePaymentMethodIds,
			...pluginConflictPaymentMethodIds,
			...unavailablePaymentMethodIds,
		];
	}, [
		isAdaptivePricingSupported,
		orderedPaymentMethodIds,
		storeCurrencyCode,
	] );

	return sortedPaymentMethodIds;
};

const GeneralSettingsSection = ( { isChangingDisplayOrder } ) => {
	const [ isManualCaptureEnabled ] = useManualCapture();
	const { orderedPaymentMethodIds, setOrderedPaymentMethodIds } =
		useGetOrderedPaymentMethodIds();
	const { data } = useAccount();

	const { differences = {} } = useContext( PMCSyncContext );
	const availablePaymentMethods = [
		...new Set( [
			...orderedPaymentMethodIds,
			...Object.keys( differences ).filter(
				( id ) =>
					! [
						'apple_pay',
						'google_pay',
						'link',
						'amazon_pay',
					].includes( id )
			),
		] ),
	];

	const onReorder = ( newOrderedPaymentMethodIds ) => {
		setOrderedPaymentMethodIds( newOrderedPaymentMethodIds );
	};

	const sortedPaymentMethodIds = usePaymentMethodsSortedByAvailability(
		availablePaymentMethods
	);

	return isChangingDisplayOrder ? (
		<DraggableList
			axis="y"
			values={ sortedPaymentMethodIds }
			onReorder={ onReorder }
		>
			{ sortedPaymentMethodIds.map( ( method ) => {
				const {
					Icon,
					label,
					allows_manual_capture: isAllowingManualCapture,
					supportsRecurring,
				} = PaymentMethodsMap[ method ] || {};

				// Skip if there are no mapped fields for the payment method.
				if ( ! Icon || ! label ) {
					return null;
				}

				return (
					<DraggableListElement
						key={ method }
						value={ method }
						className={ clsx( {
							'has-overlay':
								! isAllowingManualCapture &&
								isManualCaptureEnabled,
						} ) }
					>
						<IconComponent
							className="drag-handle"
							icon={ dragHandle }
							size="10"
						/>
						<PaymentMethodWrapper>
							<PaymentMethodDescription
								id={ method }
								Icon={ Icon }
								description={ getFormattedPaymentMethodDescription(
									method,
									data.account?.default_currency
								) }
								label={ label }
								supportsRecurring={ supportsRecurring }
							/>
						</PaymentMethodWrapper>
					</DraggableListElement>
				);
			} ) }
		</DraggableList>
	) : (
		<List>
			{ sortedPaymentMethodIds.map( ( method ) => (
				<PaymentMethod key={ method } method={ method } data={ data } />
			) ) }
		</List>
	);
};

export default GeneralSettingsSection;
