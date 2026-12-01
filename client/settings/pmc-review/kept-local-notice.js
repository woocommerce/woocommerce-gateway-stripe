import React from 'react';
import InlineNotice from '../../components/inline-notice';
import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

const KeptLocalNotice = ( { isBusy, onReviewAgain } ) => (
	<InlineNotice
		className="wc-stripe-pmc-review__kept-local"
		status="info"
		isDismissible={ false }
	>
		{ __(
			'WooCommerce manages payment methods for this store, separately from Stripe.',
			'woocommerce-gateway-stripe'
		) }{ ' ' }
		<Button
			variant="link"
			isBusy={ isBusy }
			disabled={ isBusy }
			onClick={ onReviewAgain }
		>
			{ __(
				'Review differences with Stripe',
				'woocommerce-gateway-stripe'
			) }
		</Button>
	</InlineNotice>
);

export default KeptLocalNotice;
