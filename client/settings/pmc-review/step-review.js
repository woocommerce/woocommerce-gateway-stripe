import React, { useState } from 'react';
import InlineNotice from '../../components/inline-notice';
import ConfirmationModal from '../../components/confirmation-modal';
import MethodLabel from './method-label';
import ManualCaptureHint from './manual-capture-hint';
import { getModeLabel, ReasonBadge, StatusBadge } from './badges';
import {
	Button,
	Card,
	CardBody,
	CardFooter,
	ToggleControl,
} from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { dateI18n } from '@wordpress/date';

const getStripeHeader = ( mode ) =>
	sprintf(
		/* translators: %s: "test mode" or "live mode". */
		__( 'Stripe (%s)', 'woocommerce-gateway-stripe' ),
		getModeLabel( mode )
	);

const LastSeen = ( { timestamp } ) => {
	if ( ! timestamp ) {
		return null;
	}
	return (
		<span className="wc-stripe-pmc-review__header-note">
			{ sprintf(
				/* translators: %s: a short date, e.g. "Nov 12". */
				__( 'Last seen %s', 'woocommerce-gateway-stripe' ),
				dateI18n( 'M j', timestamp * 1000 )
			) }
		</span>
	);
};

const OtherModeStatus = ( { value } ) =>
	value === null || value === undefined ? (
		<span className="wc-stripe-pmc-review__unknown">—</span>
	) : (
		<StatusBadge isOn={ value } />
	);

// Stripe App connections can read the configuration but not write it.
const isReadOnly = ( review ) => review.can_write_stripe === false;

const getLockedHelp = ( review, row ) => {
	if ( ! row.overridable ) {
		return __(
			'Stripe doesn’t allow changing this from your store.',
			'woocommerce-gateway-stripe'
		);
	}
	if ( isReadOnly( review ) ) {
		return __(
			'This connection can’t change Stripe’s settings.',
			'woocommerce-gateway-stripe'
		);
	}
	return undefined;
};

const Intro = ( { review } ) => (
	<div className="wc-stripe-pmc-review__intro">
		<h2>
			{ __(
				'Review your payment methods',
				'woocommerce-gateway-stripe'
			) }
		</h2>
		<p>
			{ __(
				'WooCommerce and your Stripe account normally share the same payment method settings, but right now they don’t match. Your customers might see different payment options from the ones you have selected.',
				'woocommerce-gateway-stripe'
			) }
		</p>
		<p>
			{ __(
				'Until you finish this review, checkout uses the payment methods saved in WooCommerce.',
				'woocommerce-gateway-stripe'
			) }
		</p>
		<p>
			{ __(
				'Below, choose which payment methods should be on. We preselected each one based on where we think it was last changed, so please double-check them. In the next step you can check exactly what will change before anything is saved.',
				'woocommerce-gateway-stripe'
			) }
		</p>
		{ isReadOnly( review ) && (
			<p>
				{ __(
					'This connection can only read your Stripe settings, not change them. You can use Stripe’s values in WooCommerce, or keep WooCommerce in charge of its own list.',
					'woocommerce-gateway-stripe'
				) }
			</p>
		) }
		{ review.mode_switched_from && (
			<InlineNotice status="info" isDismissible={ false }>
				{ sprintf(
					/* translators: 1: previous mode, 2: current mode, e.g. "test mode" and "live mode". */
					__(
						'You switched from %1$s to %2$s, so the saved payment methods came from %1$s. The extra column shows what %1$s had in Stripe, so you can compare.',
						'woocommerce-gateway-stripe'
					),
					getModeLabel( review.mode_switched_from ),
					getModeLabel( review.mode )
				) }
			</InlineNotice>
		) }
	</div>
);

const StepReview = ( {
	review,
	rows,
	isOn,
	onToggle,
	onContinue,
	onKeepLocal,
	error,
	isBusy,
	hasUnsavedChanges,
} ) => {
	const [ showAll, setShowAll ] = useState( false );
	const [ isConfirmingKeepLocal, setIsConfirmingKeepLocal ] =
		useState( false );
	const otherMode = review.mode_switched_from;

	const isHideable = ( row ) => row.reason === 'match' && ! row.differs;
	const hiddenCount = rows.filter( isHideable ).length;
	const visibleRows = showAll
		? rows
		: rows.filter( ( row ) => ! isHideable( row ) );

	return (
		<Card className="wc-stripe-pmc-review">
			<CardBody>
				<Intro review={ review } />
				<table className="wc-stripe-pmc-review__table widefat">
					<thead>
						<tr>
							<th>
								{ __(
									'Payment method',
									'woocommerce-gateway-stripe'
								) }
							</th>
							<th>
								{ __(
									'WooCommerce',
									'woocommerce-gateway-stripe'
								) }
							</th>
							<th>
								{ otherMode
									? getStripeHeader( review.mode )
									: __(
											'Stripe',
											'woocommerce-gateway-stripe'
									  ) }
							</th>
							{ otherMode && (
								<th>
									{ getStripeHeader( otherMode ) }
									<LastSeen
										timestamp={
											review.other_mode_synced_at
										}
									/>
								</th>
							) }
							<th>
								{ __(
									'Your choice',
									'woocommerce-gateway-stripe'
								) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ visibleRows.map( ( row ) => (
							<tr key={ row.id }>
								<td>
									<MethodLabel id={ row.id }>
										<ReasonBadge
											reason={ row.reason }
											mode={ review.mode }
										/>
										{ isOn( row ) && (
											<ManualCaptureHint id={ row.id } />
										) }
									</MethodLabel>
								</td>
								<td>
									<StatusBadge isOn={ row.local } />
								</td>
								<td>
									<StatusBadge isOn={ row.stripe } />
								</td>
								{ otherMode && (
									<td>
										<OtherModeStatus
											value={ row.other_mode_stripe }
										/>
									</td>
								) }
								<td>
									<ToggleControl
										__nextHasNoMarginBottom
										label={
											isOn( row )
												? __(
														'On',
														'woocommerce-gateway-stripe'
												  )
												: __(
														'Off',
														'woocommerce-gateway-stripe'
												  )
										}
										checked={ isOn( row ) }
										disabled={ Boolean(
											getLockedHelp( review, row )
										) }
										help={ getLockedHelp( review, row ) }
										onChange={ ( checked ) =>
											onToggle( row.id, checked )
										}
									/>
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
				{ hiddenCount > 0 && (
					<Button
						variant="link"
						onClick={ () => setShowAll( ! showAll ) }
					>
						{ showAll
							? __(
									'Hide unchanged payment methods',
									'woocommerce-gateway-stripe'
							  )
							: sprintf(
									/* translators: %d: number of hidden payment methods. */
									__(
										'Show unchanged payment methods (%d)',
										'woocommerce-gateway-stripe'
									),
									hiddenCount
							  ) }
					</Button>
				) }
				{ error && (
					<InlineNotice status="error" isDismissible={ false }>
						{ error }
					</InlineNotice>
				) }
			</CardBody>
			<CardFooter className="wc-stripe-pmc-review__footer">
				<p className="wc-stripe-pmc-review__footer-note">
					{ __(
						'Keeping WooCommerce in charge leaves its own list as it is and changes nothing in Stripe. From then on, the two stop sharing payment method settings.',
						'woocommerce-gateway-stripe'
					) }
				</p>
				<Button
					variant="secondary"
					isBusy={ isBusy }
					disabled={ isBusy || hasUnsavedChanges }
					onClick={ () => setIsConfirmingKeepLocal( true ) }
				>
					{ __(
						'Keep WooCommerce in charge',
						'woocommerce-gateway-stripe'
					) }
				</Button>
				<Button
					variant="primary"
					disabled={ isBusy }
					onClick={ onContinue }
				>
					{ __( 'Continue', 'woocommerce-gateway-stripe' ) }
				</Button>
			</CardFooter>
			{ isConfirmingKeepLocal && (
				<ConfirmationModal
					title={ __(
						'Keep WooCommerce in charge?',
						'woocommerce-gateway-stripe'
					) }
					onRequestClose={ () => setIsConfirmingKeepLocal( false ) }
					actions={
						<>
							<Button
								variant="secondary"
								onClick={ () =>
									setIsConfirmingKeepLocal( false )
								}
							>
								{ __( 'Cancel', 'woocommerce-gateway-stripe' ) }
							</Button>
							<Button
								variant="primary"
								onClick={ () => {
									setIsConfirmingKeepLocal( false );
									onKeepLocal();
								} }
							>
								{ __(
									'Keep WooCommerce in charge',
									'woocommerce-gateway-stripe'
								) }
							</Button>
						</>
					}
				>
					<p>
						{ __(
							'Checkout keeps using the payment methods saved in WooCommerce, and nothing changes in Stripe. From now on, changes made on either side stay on that side.',
							'woocommerce-gateway-stripe'
						) }
					</p>
					<p>
						{ __(
							'You can come back to this review at any time from the notice above the payment methods list.',
							'woocommerce-gateway-stripe'
						) }
					</p>
				</ConfirmationModal>
			) }
		</Card>
	);
};

export default StepReview;
