import { info } from '@wordpress/icons';
import PaymentMethodRow from './payment-method-row';
import {
	getPaymentMethodConfig,
	isToggleDisabled,
	type UnavailableReason,
} from './helpers';
import { ToggleControl } from '@wordpress/components';
import { Icon, Tooltip, VisuallyHidden } from '@wordpress/ui';
import { __, sprintf } from '@wordpress/i18n';
import PaymentMethodCapabilityStatusPill from 'wcstripe/components/payment-method-capability-status-pill';
import PaymentMethodMissingCurrencyPill from 'wcstripe/components/payment-method-missing-currency-pill';
import PaymentMethodUnavailableDueConflictPill from 'wcstripe/components/payment-method-unavailable-due-conflict-pill';
import RecurringPaymentIcon from 'wcstripe/components/recurring-payment-icon';
import { getFormattedPaymentMethodDescription } from 'wcstripe/settings/general-settings-section/get-formatted-payment-method-description';
import { PAYMENT_METHOD_UNAVAILABLE_REASONS } from 'wcstripe/stripe-utils/constants';

interface PaymentMethodItemProps {
	id: string;
	isEnabled: boolean;
	onToggle: ( id: string, isEnabled: boolean ) => void;
	unavailableReason: UnavailableReason;
	isManualCaptureEnabled: boolean;
	accountDefaultCurrency?: string;
}

const PaymentMethodItem = ( {
	id,
	isEnabled,
	onToggle,
	unavailableReason,
	isManualCaptureEnabled,
	accountDefaultCurrency,
}: PaymentMethodItemProps ) => {
	const config = getPaymentMethodConfig( id );
	if ( ! config ) {
		return null;
	}
	const { label, Icon: MethodIcon, supportsRecurring } = config;

	const isDisabled = isToggleDisabled( unavailableReason, isEnabled );
	// Checkout skips methods that can't capture later while manual capture is on, so the toggle is replaced
	// by an explanation rather than letting the merchant enable something shoppers would never see.
	const isBlockedByManualCapture =
		isManualCaptureEnabled && ! config.allows_manual_capture;

	const control = isBlockedByManualCapture ? (
		<Tooltip.Root>
			<Tooltip.Trigger
				className="wc-stripe-payment-methods__blocked-trigger"
				aria-label={ sprintf(
					/* translators: %s: a payment method name. */
					__(
						'%s cannot be enabled at checkout. Click to expand.',
						'woocommerce-gateway-stripe'
					),
					label
				) }
			>
				<Icon
					icon={ info }
					size={ 20 }
					className="wc-stripe-payment-methods__blocked-icon"
				/>
			</Tooltip.Trigger>
			<Tooltip.Popup>
				{ sprintf(
					/* translators: %s: a payment method name. */
					__(
						'%s is not available to your customers when the "manual capture" setting is enabled.',
						'woocommerce-gateway-stripe'
					),
					label
				) }
			</Tooltip.Popup>
		</Tooltip.Root>
	) : (
		<ToggleControl
			__nextHasNoMarginBottom
			label={ <VisuallyHidden>{ label }</VisuallyHidden> }
			checked={ isEnabled }
			disabled={ isDisabled }
			onChange={ ( checked: boolean ) => onToggle( id, checked ) }
		/>
	);

	return (
		<PaymentMethodRow
			className={ `wc-stripe-payment-methods__row--${ id }` }
			control={ control }
			label={ label }
			isMuted={ isBlockedByManualCapture }
			badges={
				<>
					{ supportsRecurring && <RecurringPaymentIcon /> }
					{ unavailableReason ===
						PAYMENT_METHOD_UNAVAILABLE_REASONS.UNSUPPORTED_CURRENCY && (
						<PaymentMethodMissingCurrencyPill
							id={ id }
							label={ label }
						/>
					) }
					<PaymentMethodCapabilityStatusPill
						id={ id }
						label={ label }
					/>
					{ unavailableReason ===
						PAYMENT_METHOD_UNAVAILABLE_REASONS.OFFICIAL_PLUGIN_CONFLICT && (
						<PaymentMethodUnavailableDueConflictPill
							label={ label }
						/>
					) }
				</>
			}
			description={ getFormattedPaymentMethodDescription(
				id,
				accountDefaultCurrency
			) }
			icon={ <MethodIcon size="medium" alt={ label } /> }
		/>
	);
};

export default PaymentMethodItem;
