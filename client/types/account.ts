/**
 * Shape of `GET /wc/v3/wc_stripe/account`.
 *
 * `account` is the cached Stripe account object, which is empty when the store has no keys or the
 * account fetch failed, so every field on it is optional.
 */
export interface StripeAccountObject {
	id?: string;
	email?: string;
	charges_enabled?: boolean;
	payouts_enabled?: boolean;
	default_currency?: string;
	business_profile?: { name?: string | null };
	settings?: {
		dashboard?: { display_name?: string | null };
		payments?: { statement_descriptor?: string | null };
		card_payments?: { statement_descriptor_prefix?: string | null };
	};
}

export interface StripeOAuthConnection {
	connected?: boolean;
	// `connect` or `app` for OAuth connections; empty when the keys were entered manually.
	type?: string;
	// Only set for `app` connections, whose keys expire.
	expired?: boolean;
}

export interface StripeAccountResponse {
	account?: StripeAccountObject;
	testmode?: boolean;
	webhook_status_code?: number;
	webhook_status_message?: string;
	webhook_url?: string;
	is_webhook_enabled?: boolean;
	oauth_connections?: {
		test?: StripeOAuthConnection;
		live?: StripeOAuthConnection;
	};
}
