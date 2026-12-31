<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thrown when we don't know whether Stripe carried out a request.
 *
 * Retry only with the same idempotency key, or the work may be done twice.
 *
 * @since x.x.x
 */
class WC_Stripe_Inconclusive_Request_Exception extends WC_Stripe_Exception {
}
