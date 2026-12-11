import { useMemo, type ReactNode } from 'react';
import clsx from 'clsx';
import SectionCard from '../../components/section-card';
import {
	useAccount,
	useEnabledPaymentMethodIds,
	useGetOrderedPaymentMethodIds,
	useManualCapture,
} from '../../data';
import { PAYMENT_METHODS_ID } from '../section-ids';
import ExpressCheckouts from './express-checkouts';
import PaymentMethodItem from './payment-method-item';
import {
	groupPaymentMethodIds,
	sortByAvailability,
	toggleId,
	type GetUnavailableReason,
} from './helpers';
import { useUnavailableReasonGetter } from './use-unavailable-reason';
import { __ } from '@wordpress/i18n';
import { createInterpolateElement } from '@wordpress/element';
import { Link, Tabs, Text, VisuallyHidden } from '@wordpress/ui';
import './style.scss';

const TAB_CHECKOUT = 'checkout';
const TAB_BNPL = 'bnpl';
const TAB_EXPRESS = 'express';

interface PaymentMethodListProps {
	ids: string[];
	getUnavailableReason: GetUnavailableReason;
	emptyMessage: string;
}

const PaymentMethodList = ( {
	ids,
	getUnavailableReason,
	emptyMessage,
}: PaymentMethodListProps ) => {
	const [ enabledMethodIds, setEnabledMethodIds ] =
		useEnabledPaymentMethodIds();
	const [ isManualCaptureEnabled ] = useManualCapture();
	const { data } = useAccount();

	if ( ids.length === 0 ) {
		return (
			<Text variant="body-md" className="wc-stripe-settings-next__muted">
				{ emptyMessage }
			</Text>
		);
	}

	return (
		<ul className="wc-stripe-payment-methods__list">
			{ ids.map( ( id ) => (
				<PaymentMethodItem
					key={ id }
					id={ id }
					isEnabled={ enabledMethodIds.includes( id ) }
					onToggle={ ( methodId, isEnabled ) =>
						setEnabledMethodIds(
							toggleId( enabledMethodIds, methodId, isEnabled )
						)
					}
					unavailableReason={ getUnavailableReason( id ) }
					isManualCaptureEnabled={ isManualCaptureEnabled }
					accountDefaultCurrency={ data.account?.default_currency }
				/>
			) ) }
		</ul>
	);
};

const PanelDescription = ( { children }: { children: ReactNode } ) => (
	<Text
		variant="body-md"
		render={ <p /> }
		className="wc-stripe-payment-methods__panel-description"
	>
		{ children }
	</Text>
);

const PaymentMethodsSection = () => {
	const { orderedPaymentMethodIds } = useGetOrderedPaymentMethodIds();
	const { isRefreshing } = useAccount();
	const getUnavailableReason = useUnavailableReasonGetter();

	const { checkout, bnpl } = useMemo( () => {
		const groups = groupPaymentMethodIds( orderedPaymentMethodIds );
		return {
			checkout: sortByAvailability(
				groups.checkout,
				getUnavailableReason
			),
			bnpl: sortByAvailability( groups.bnpl, getUnavailableReason ),
		};
	}, [ orderedPaymentMethodIds, getUnavailableReason ] );

	return (
		<SectionCard
			id={ PAYMENT_METHODS_ID }
			title={ __( 'Payment methods', 'woocommerce-gateway-stripe' ) }
		>
			{ isRefreshing && (
				<VisuallyHidden>
					{ __(
						'Updating payment methods information, please wait.',
						'woocommerce-gateway-stripe'
					) }
				</VisuallyHidden>
			) }
			<div
				className={ clsx( 'wc-stripe-payment-methods', {
					'is-refreshing': isRefreshing,
				} ) }
				aria-busy={ isRefreshing }
			>
				<Tabs.Root defaultValue={ TAB_CHECKOUT }>
					<Tabs.List className="wc-stripe-payment-methods__tabs">
						<Tabs.Tab value={ TAB_CHECKOUT }>
							{ __(
								'Payments accepted on checkout',
								'woocommerce-gateway-stripe'
							) }
						</Tabs.Tab>
						<Tabs.Tab value={ TAB_BNPL }>
							{ __(
								'Buy now, pay later',
								'woocommerce-gateway-stripe'
							) }
						</Tabs.Tab>
						<Tabs.Tab value={ TAB_EXPRESS }>
							{ __(
								'Express checkouts',
								'woocommerce-gateway-stripe'
							) }
						</Tabs.Tab>
					</Tabs.List>
					<Tabs.Panel value={ TAB_CHECKOUT }>
						<PanelDescription>
							{ __(
								'Add and edit payments available to customers at checkout. Based on their device type, location, and purchase history, your customers will only see the most relevant payment methods.',
								'woocommerce-gateway-stripe'
							) }
						</PanelDescription>
						<PaymentMethodList
							ids={ checkout }
							getUnavailableReason={ getUnavailableReason }
							emptyMessage={ __(
								'No payment methods are available for your Stripe account.',
								'woocommerce-gateway-stripe'
							) }
						/>
					</Tabs.Panel>
					<Tabs.Panel value={ TAB_BNPL }>
						<PanelDescription>
							{ __(
								'Let customers split purchases into smaller payments while you get paid upfront.',
								'woocommerce-gateway-stripe'
							) }
						</PanelDescription>
						<PaymentMethodList
							ids={ bnpl }
							getUnavailableReason={ getUnavailableReason }
							emptyMessage={ __(
								'No buy now, pay later methods are available for your Stripe account.',
								'woocommerce-gateway-stripe'
							) }
						/>
					</Tabs.Panel>
					<Tabs.Panel value={ TAB_EXPRESS }>
						<PanelDescription>
							{ createInterpolateElement(
								__(
									'Let your customers use their favorite express payment methods and digital wallets for faster, more secure checkouts across different parts of your store. <link>Learn more</link>',
									'woocommerce-gateway-stripe'
								),
								{
									link: (
										<Link
											href="https://woocommerce.com/document/stripe/customer-experience/express-checkouts/"
											openInNewTab
										/>
									),
								}
							) }
						</PanelDescription>
						<ExpressCheckouts
							getUnavailableReason={ getUnavailableReason }
						/>
					</Tabs.Panel>
				</Tabs.Root>
			</div>
		</SectionCard>
	);
};

export default PaymentMethodsSection;
