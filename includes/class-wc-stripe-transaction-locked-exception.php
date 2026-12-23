<?php
/**
 * WooCommerce Stripe Transaction Locked Exception Class
 *
 * Signals that the charge's transaction lock is held, so the charge could not be recorded on the order now.
 * Another request may be recording it, but a failed attempt also keeps the lock until its lease ends, so
 * callers should check the order again later rather than assume it gets paid or treat this as a failure.
 *
 * @since x.x.x
 * @internal Not part of the public API; it can change without notice.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WC_Stripe_Transaction_Locked_Exception extends WC_Stripe_Exception {}
