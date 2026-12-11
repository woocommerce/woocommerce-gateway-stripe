import type { ComponentProps } from 'react';
import { __ } from '@wordpress/i18n';
import type { Badge } from '@wordpress/ui';
import type { StripeAccountResponse } from 'wcstripe/types/account';

export type StripeMode = 'test' | 'live';

export interface StatusBadge {
	label: string;
	intent: NonNullable< ComponentProps< typeof Badge >[ 'intent' ] >;
}

// Mirrors `WC_Stripe_Webhook_State::get_webhook_status_code()`.
const WEBHOOK_STATUS_SUCCESS = 1;
const WEBHOOK_STATUS_NONE_RECEIVED = 2;

export const getCapabilityStatus = ( isEnabled?: boolean ): StatusBadge =>
	isEnabled
		? {
				label: __( 'Active', 'woocommerce-gateway-stripe' ),
				intent: 'none',
		  }
		: {
				label: __( 'Disabled', 'woocommerce-gateway-stripe' ),
				intent: 'high',
		  };

export const getWebhookStatus = ( {
	is_webhook_enabled: isWebhookEnabled,
	webhook_status_code: code,
}: StripeAccountResponse ): StatusBadge => {
	// Without a signing secret the plugin can't verify incoming events, so the status code says
	// nothing useful about whether webhooks work.
	if ( ! isWebhookEnabled ) {
		return {
			label: __( 'Not configured', 'woocommerce-gateway-stripe' ),
			intent: 'medium',
		};
	}
	if ( code === WEBHOOK_STATUS_SUCCESS ) {
		return {
			label: __( 'Working', 'woocommerce-gateway-stripe' ),
			intent: 'none',
		};
	}
	// A new connection hasn't received an event yet; that is expected, not a failure.
	if ( code === WEBHOOK_STATUS_NONE_RECEIVED || code === undefined ) {
		return {
			label: __( 'Waiting', 'woocommerce-gateway-stripe' ),
			intent: 'informational',
		};
	}
	return {
		label: __( 'Failing', 'woocommerce-gateway-stripe' ),
		intent: 'high',
	};
};

export const getSyncStatus = ( isPMCEnabled: boolean ): StatusBadge =>
	isPMCEnabled
		? {
				label: __( 'Enabled', 'woocommerce-gateway-stripe' ),
				intent: 'none',
		  }
		: {
				label: __( 'Disabled', 'woocommerce-gateway-stripe' ),
				intent: 'none',
		  };

/**
 * Whether the store has an OAuth connection for `mode`.
 *
 * The legacy test mode checkbox refuses to switch into a mode without one, because the gateway would
 * then run without keys for that mode and checkout would break.
 */
export const isModeConnected = (
	account: StripeAccountResponse,
	mode: StripeMode
): boolean => Boolean( account.oauth_connections?.[ mode ]?.connected );
