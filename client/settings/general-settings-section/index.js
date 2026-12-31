import React, { useContext, useEffect, useState } from 'react';
import styled from '@emotion/styled';
import clsx from 'clsx';
import LoadableSettingsSection from '../loadable-settings-section';
import { PMCSyncContext } from '../pmc-sync';
import SectionHeading from './section-heading';
import SectionFooter from './section-footer';
import PaymentMethodsList from './payment-methods-list';
import { Card, VisuallyHidden } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { useAccount } from 'wcstripe/data/account';
import { useGetOrderedPaymentMethodIds, useIsPMCEnabled } from 'wcstripe/data';
import './styles.scss';

const AccountRefreshingOverlay = styled.div`
	position: relative;
	&.has-overlay {
		animation: loading-fade 1.6s ease-in-out infinite;

		&:after {
			position: absolute;
			top: 0;
			left: 0;
			width: 100%;
			height: 100%;
			content: ' ';
			background: white;
			opacity: 0.4;
		}
	}
`;

const GeneralSettingsSection = ( { onSaveChanges } ) => {
	const { editing } = useContext( PMCSyncContext );
	const [ isChangingDisplayOrder, setIsChangingDisplayOrder ] =
		useState( false );
	const { isRefreshing } = useAccount();
	const { orderedPaymentMethodIds, setOrderedPaymentMethodIds } =
		useGetOrderedPaymentMethodIds();
	const isPMCEnabled = useIsPMCEnabled();

	const [ initialOrder, setInitialOrder ] = useState( [] );
	useEffect( () => {
		if ( editing ) {
			setIsChangingDisplayOrder( false );
		}
	}, [ editing ] );

	const onChangeDisplayOrder = ( isChanging, data = null ) => {
		if ( isChanging ) {
			// Store the initial order before entering reorder mode
			setInitialOrder( [ ...orderedPaymentMethodIds ] );
		} else if ( ! data ) {
			// This is a cancel action - restore the initial order
			if ( initialOrder.length > 0 ) {
				setOrderedPaymentMethodIds( initialOrder );
			}
			setInitialOrder( [] );
		} else {
			// This is a save action
			onSaveChanges( 'ordered_payment_method_ids', data );
			setInitialOrder( [] );
		}

		setIsChangingDisplayOrder( isChanging );
	};

	return (
		<>
			<Card>
				<LoadableSettingsSection numLines={ 30 }>
					<fieldset
						className="wc-stripe-pmc-settings"
						disabled={ editing }
					>
						<SectionHeading
							isChangingDisplayOrder={ isChangingDisplayOrder }
							onChangeDisplayOrder={ onChangeDisplayOrder }
						/>
					</fieldset>
					{ isRefreshing && (
						<VisuallyHidden>
							{ __(
								'Updating payment methods information, please wait.',
								'woocommerce-gateway-stripe'
							) }
						</VisuallyHidden>
					) }
					<AccountRefreshingOverlay
						className={ clsx( {
							'has-overlay': isRefreshing,
						} ) }
					>
						<PaymentMethodsList
							isChangingDisplayOrder={ isChangingDisplayOrder }
							onSaveChanges={ onSaveChanges }
							onCancel={ () => onChangeDisplayOrder( false ) }
						/>
					</AccountRefreshingOverlay>
					{ ! isPMCEnabled && <SectionFooter /> }
				</LoadableSettingsSection>
			</Card>
		</>
	);
};

export default GeneralSettingsSection;
