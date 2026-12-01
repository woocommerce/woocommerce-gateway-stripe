/* global wc_stripe_settings_params */
import React, { useContext, useState } from 'react';
import { getQuery, updateQueryString } from '@woocommerce/navigation';
import styled from '@emotion/styled';
import { isEmpty, isEqual } from 'lodash';
import SettingsLayout from '../settings-layout';
import PmcReviewTable, { KeptLocalNotice, usePmcReview } from '../pmc-review';
import PaymentSettingsPanel from '../payment-settings';
import PaymentMethodsPanel from '../payment-methods';
import AgenticCommerceSection from '../agentic-commerce';
import SaveSettingsSection from '../save-settings-section';
import { useEnabledPaymentMethodIds, useSettings } from '../../data';
import { Button, TabPanel } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { useEffect } from '@wordpress/element';
import { useAccount } from 'wcstripe/data/account';
import InlineNotice from 'wcstripe/components/inline-notice';
import OCToggleContext from 'wcstripe/settings/oc-toggle/context';
import { getPromotionalBannerType } from 'wcstripe/settings/payment-settings/promotional-banner/get-promotional-banner-type';
import ExitSurveyModal, {
	isCooldownActive,
} from 'wcstripe/components/exit-survey-modal';

const StyledTabPanel = styled( TabPanel )`
	.components-tab-panel__tabs {
		border-bottom: 1px solid #c3c4c7;
		margin-bottom: 32px;
	}
`;

const getTabs = ( isAgenticCommerceEnabled ) => [
	{
		name: 'methods',
		title: __( 'Payment Methods', 'woocommerce-gateway-stripe' ),
	},
	{
		name: 'settings',
		title: __( 'Settings', 'woocommerce-gateway-stripe' ),
	},
	...( isAgenticCommerceEnabled
		? [
				{
					name: 'agentic-commerce',
					title: __(
						'Agentic Commerce',
						'woocommerce-gateway-stripe'
					),
				},
		  ]
		: [] ),
];

const SettingsManager = () => {
	const isAgenticCommerceEnabled =
		wc_stripe_settings_params?.is_agentic_commerce_enabled; // eslint-disable-line camelcase

	const { settings, isLoading } = useSettings();
	const [ initialSettings, setInitialSettings ] = useState( settings );
	const { data } = useAccount();
	const { isOCEnabled, setIsOCEnabled } = useContext( OCToggleContext );
	const [ enabledPaymentMethodIds ] = useEnabledPaymentMethodIds();
	const promotionalBannerType = getPromotionalBannerType(
		data,
		isOCEnabled,
		enabledPaymentMethodIds
	);
	const initialBannerState = promotionalBannerType !== null;
	const [ showPromotionalBanner, setShowPromotionalBanner ] =
		useState( initialBannerState );

	useEffect( () => {
		if (
			( isLoading || isEmpty( initialSettings ) ) &&
			! isEmpty( settings )
		) {
			setInitialSettings( settings );
		}
	}, [ isLoading, settings, initialSettings ] );

	const [ showExitSurvey, setShowExitSurvey ] = useState( false );
	const hasUnsavedChanges = ! isEqual( settings, initialSettings );
	const pmcReview = usePmcReview( {
		onResolved: setInitialSettings,
		hasUnsavedChanges,
	} );
	// A merchant who chose to keep WooCommerce in charge gets the regular list, not the review.
	const isPmcKeptLocal = Boolean( pmcReview.review?.kept_local );
	const isPmcReviewPending =
		Boolean( pmcReview.review?.differs ) && ! isPmcKeptLocal;
	// The review table shows its own errors; without it, the error would otherwise go unseen.
	const showPmcError = Boolean( pmcReview.error ) && ! isPmcReviewPending;

	const onSettingsSave = () => {
		// Show exit survey if Stripe was just disabled.
		if (
			initialSettings.is_stripe_enabled &&
			! settings.is_stripe_enabled &&
			// eslint-disable-next-line camelcase
			typeof wc_stripe_settings_params !== 'undefined' &&
			! isCooldownActive(
				// eslint-disable-next-line camelcase
				wc_stripe_settings_params.exit_survey_last_shown
			)
		) {
			setShowExitSurvey( true );
		}

		setInitialSettings( settings );
	};

	const onSaveChanges = ( key, value ) => {
		setInitialSettings( {
			...initialSettings,
			[ key ]: value,
		} );
	};

	// This grabs the "panel" URL query string value to allow for opening a specific tab.
	const { panel } = getQuery();

	const updatePanelUri = ( tabName ) => {
		updateQueryString( { panel: tabName }, '/', getQuery() );
	};

	const tabs = getTabs( isAgenticCommerceEnabled );

	const getInitialTab = () => {
		const requestedTab = tabs.find( ( { name } ) => name === panel );

		return requestedTab ? requestedTab.name : 'methods';
	};

	return (
		<SettingsLayout>
			{ showPmcError && (
				<InlineNotice
					status="warning"
					isDismissible={ false }
					spokenMessage={ pmcReview.error }
				>
					<p>{ pmcReview.error }</p>
					<Button variant="secondary" onClick={ pmcReview.refresh }>
						{ __(
							'Refresh comparison',
							'woocommerce-gateway-stripe'
						) }
					</Button>
				</InlineNotice>
			) }
			{ showExitSurvey && (
				<ExitSurveyModal
					trigger="settings_disable"
					surveyParams={
						// eslint-disable-next-line camelcase
						wc_stripe_settings_params
					}
					onRequestClose={ () => setShowExitSurvey( false ) }
				/>
			) }
			<StyledTabPanel
				className="wc-stripe-account-settings-panel"
				initialTabName={ getInitialTab() }
				tabs={ tabs }
				onSelect={ updatePanelUri }
			>
				{ ( tab ) => (
					<div data-testid={ `${ tab.name }-tab` }>
						{ tab.name === 'settings' && (
							<PaymentSettingsPanel
								showPromotionalBanner={ showPromotionalBanner }
								setShowPromotionalBanner={
									setShowPromotionalBanner
								}
								promotionalBannerType={ promotionalBannerType }
								isOCEnabled={ isOCEnabled }
								setIsOCEnabled={ setIsOCEnabled }
							/>
						) }
						{ tab.name === 'methods' && isPmcReviewPending && (
							<PmcReviewTable
								{ ...pmcReview }
								hasUnsavedChanges={ hasUnsavedChanges }
							/>
						) }
						{ tab.name === 'methods' && isPmcKeptLocal && (
							<KeptLocalNotice
								isBusy={ pmcReview.isBusy }
								onReviewAgain={ pmcReview.reviewAgain }
							/>
						) }
						{ tab.name === 'methods' && ! isPmcReviewPending && (
							<PaymentMethodsPanel
								onSaveChanges={ onSaveChanges }
								showPromotionalBanner={ showPromotionalBanner }
								setShowPromotionalBanner={
									setShowPromotionalBanner
								}
								promotionalBannerType={ promotionalBannerType }
								isOCEnabled={ isOCEnabled }
								setIsOCEnabled={ setIsOCEnabled }
							/>
						) }
						{ tab.name === 'agentic-commerce' && (
							<AgenticCommerceSection />
						) }
						{ tab.name !== 'agentic-commerce' &&
							! (
								tab.name === 'methods' && isPmcReviewPending
							) && (
								<SaveSettingsSection
									onSettingsSave={ onSettingsSave }
								/>
							) }
					</div>
				) }
			</StyledTabPanel>
		</SettingsLayout>
	);
};

export default SettingsManager;
