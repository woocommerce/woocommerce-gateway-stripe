import type { ReactNode } from 'react';
import clsx from 'clsx';
import { Stack, Text } from '@wordpress/ui';

interface PaymentMethodRowProps {
	control: ReactNode;
	label: string;
	badges?: ReactNode;
	description?: ReactNode;
	icon?: ReactNode;
	action?: ReactNode;
	isMuted?: boolean;
	className?: string;
}

/**
 * Shared layout for one row of the payment methods card: the control on the left, name, badges and
 * description in the middle, and the method's icon on the right.
 */
const PaymentMethodRow = ( {
	control,
	label,
	badges,
	description,
	icon,
	action,
	isMuted = false,
	className,
}: PaymentMethodRowProps ) => (
	<li
		className={ clsx(
			'wc-stripe-payment-methods__row',
			{ 'wc-stripe-payment-methods__row--muted': isMuted },
			className
		) }
	>
		<div className="wc-stripe-payment-methods__control">{ control }</div>
		<Stack
			direction="column"
			gap="xs"
			className="wc-stripe-payment-methods__details"
		>
			<Stack direction="row" align="center" gap="sm" wrap="wrap">
				<Text
					variant="heading-md"
					className="wc-stripe-payment-methods__label"
				>
					{ label }
				</Text>
				{ badges }
			</Stack>
			{ description && (
				<Text
					variant="body-md"
					className="wc-stripe-payment-methods__description"
				>
					{ description }
				</Text>
			) }
			{ action }
		</Stack>
		{ icon && (
			<div className="wc-stripe-payment-methods__icon" aria-hidden>
				{ icon }
			</div>
		) }
	</li>
);

export default PaymentMethodRow;
