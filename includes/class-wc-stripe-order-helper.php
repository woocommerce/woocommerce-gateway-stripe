<?php

use Automattic\WooCommerce\Checkout\Helpers\ReserveStockException;
use Automattic\WooCommerce\Enums\OrderStatus;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * WC_Stripe_Order_Helper class.
 */
class WC_Stripe_Order_Helper {
	/**
	 * Meta key for Stripe currency.
	 *
	 * @var string
	 */
	private const META_STRIPE_CURRENCY = '_stripe_currency';

	/**
	 * Meta key for Stripe fee.
	 *
	 * @var string
	 */
	private const META_STRIPE_FEE = '_stripe_fee';

	/**
	 * Meta key for Stripe fee (legacy version).
	 *
	 * @var string
	 */
	private const LEGACY_META_STRIPE_FEE = 'Stripe Fee';

	/**
	 * Meta key for Stripe net.
	 *
	 * @var string
	 */
	private const META_STRIPE_NET = '_stripe_net';

	/**
	 * Meta key for Stripe net (legacy version).
	 *
	 * @var string
	 */
	private const LEGACY_META_STRIPE_NET = 'Net Revenue From Stripe';

	/**
	 * Meta key for Stripe source ID.
	 *
	 * @var string
	 */
	private const META_STRIPE_SOURCE_ID = '_stripe_source_id';

	/**
	 * Meta key for Stripe refund ID.
	 *
	 * @var string
	 */
	private const META_STRIPE_REFUND_ID = '_stripe_refund_id';

	/**
	 * Meta key for Stripe intent ID.
	 *
	 * @var string
	 */
	private const META_STRIPE_INTENT_ID = '_stripe_intent_id';

	/**
	 * Meta key for a payment sent to Stripe whose result is not known yet.
	 *
	 * @var string
	 */
	private const META_STRIPE_UNCONFIRMED_PAYMENT = '_stripe_unconfirmed_payment';

	/**
	 * Meta key for Stripe setup intent ID.
	 *
	 * @var string
	 */
	private const META_STRIPE_SETUP_INTENT = '_stripe_setup_intent';

	/**
	 * Meta key for Stripe checkout session ID.
	 *
	 * @var string
	 */
	private const META_STRIPE_CHECKOUT_SESSION_ID = '_stripe_checkout_session_id';

	/**
	 * Refund meta flag marking a refund that records the authorization a partial capture released.
	 *
	 * @since x.x.x
	 * @var string
	 */
	private const META_STRIPE_RELEASED_AUTHORIZATION = '_stripe_released_authorization';

	/**
	 * Meta key for whether the payment method should be saved to the store after checkout session payment.
	 *
	 * @var string
	 */
	private const META_STRIPE_SHOULD_SAVE_PAYMENT_METHOD = '_stripe_should_save_payment_method_to_store';

	/**
	 * Meta key for Stripe presentment currency.
	 *
	 * @var string
	 */
	private const META_STRIPE_PRESENTMENT_CURRENCY = '_stripe_presentment_currency';

	/**
	 * Meta key for Stripe presentment amount.
	 *
	 * @var string
	 */
	private const META_STRIPE_PRESENTMENT_AMOUNT = '_stripe_presentment_amount';

	/**
	 * Meta key holding the ID of the finished (completed or expired) checkout session that was checked and found to have no presentment details.
	 *
	 * @var string
	 */
	private const META_STRIPE_PRESENTMENT_DETAILS_CHECKED_SESSION_ID = '_stripe_presentment_details_checked_session_id';

	/**
	 * Meta key flagging the amounts for which an Adaptive Pricing order note was added.
	 *
	 * @var string
	 */
	private const META_STRIPE_ADAPTIVE_PRICING_NOTE_AMOUNTS = '_stripe_adaptive_pricing_note_amounts';

	/**
	 * Meta key for Stripe customer ID.
	 *
	 * @var string
	 */
	private const META_STRIPE_CUSTOMER_ID = '_stripe_customer_id';

	/**
	 * Meta key for Stripe card ID.
	 *
	 * @var string
	 */
	private const META_STRIPE_CARD_ID = '_stripe_card_id';

	/**
	 * Meta key for Stripe mandate ID.
	 *
	 * @var string
	 */
	private const META_STRIPE_MANDATE_ID = '_stripe_mandate_id';

	/**
	 * Meta key for the Stripe Multibanco data.
	 *
	 * @var string
	 */
	private const META_STRIPE_MULTIBANCO_DATA = '_stripe_multibanco';

	/**
	 * Meta key for the Stripe refund status.
	 *
	 * @var string
	 */
	private const META_STRIPE_REFUND_STATUS = '_stripe_refund_status';

	/**
	 * Meta key for the Stripe card brand.
	 *
	 * @var string
	 */
	private const META_STRIPE_CARD_BRAND = '_stripe_card_brand';

	/**
	 * Meta key for Stripe charge captured.
	 *
	 * @var string
	 */
	private const META_STRIPE_CHARGE_CAPTURED = '_stripe_charge_captured';

	/**
	 * Meta key for Stripe status final.
	 *
	 * @var string
	 */
	private const META_STRIPE_STATUS_FINAL = '_stripe_status_final';

	/**
	 * Meta key for a cancelled order's returned payment.
	 *
	 * @var string
	 */
	private const META_STRIPE_REFUNDED_AFTER_CANCELLATION = '_stripe_refunded_after_cancellation';

	/**
	 * Meta key for Stripe refund failure reason.
	 *
	 * @var string
	 */
	private const META_STRIPE_REFUND_FAILURE_REASON = '_stripe_refund_failure_reason';

	/**
	 * Meta key for Stripe UPE payment type.
	 *
	 * @var string
	 */
	private const META_STRIPE_UPE_PAYMENT_TYPE = '_stripe_upe_payment_type';

	/**
	 * Meta key for Stripe UPE waiting for redirect.
	 *
	 * @var string
	 */
	private const META_STRIPE_UPE_WAITING_FOR_REDIRECT = '_stripe_upe_waiting_for_redirect';

	/**
	 * Meta key for Stripe UPE redirect processed.
	 *
	 * @var string
	 */
	private const META_STRIPE_UPE_REDIRECT_PROCESSED = '_stripe_upe_redirect_processed';

	/**
	 * Meta key for payment awaiting action.
	 *
	 * @var string
	 */
	private const META_STRIPE_PAYMENT_AWAITING_ACTION = '_stripe_payment_awaiting_action';

	/**
	 * Meta key for lock payment to prevent multiple simultaneous payment attempts.
	 *
	 * @var string
	 */
	private const META_STRIPE_LOCK_PAYMENT = '_stripe_lock_payment';

	/**
	 * Meta key for lock refund to prevent multiple simultaneous refund attempts.
	 *
	 * @var string
	 */
	private const META_STRIPE_LOCK_REFUND = '_stripe_lock_refund';

	/**
	 * Option name prefix of the atomic order payment lock; the order ID completes it.
	 *
	 * @since x.x.x
	 * @var string
	 */
	private const PAYMENT_LOCK_OPTION_PREFIX = 'wc_stripe_order_payment_lock_';

	/**
	 * Seconds after which an order payment lock is treated as abandoned.
	 *
	 * @since x.x.x
	 * @var int
	 */
	private const PAYMENT_LOCK_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Meta key for the In-Person Payments channel.
	 *
	 * Stores the ipp_channel value from Stripe PaymentIntent metadata.
	 * Used to identify POS terminal payments (e.g. 'mobile_pos', 'mobile_store_management').
	 *
	 * @var string
	 */
	private const META_STRIPE_IPP_CHANNEL = '_stripe_ipp_channel';

	/**
	 * Stripe's fixed 10-day window for ACH microdeposit verification, in minutes.
	 *
	 * @see https://docs.stripe.com/payments/ach-direct-debit
	 *
	 * @var int
	 */
	private const ACH_MICRODEPOSIT_BANK_VERIFICATION_WINDOW_MINUTES = 10 * 24 * 60;

	/**
	 * Singleton instance of the class.
	 *
	 * @var null|WC_Stripe_Order_Helper
	 */
	private static ?WC_Stripe_Order_Helper $instance = null;

	/**
	 * Owner tokens and expiry timestamps of the order payment locks this request holds, keyed by order ID.
	 *
	 * Static, so a lock taken through one helper instance can be released through another.
	 *
	 * @since x.x.x
	 * @var array<int, array{owner: string, expiry: int}>
	 */
	private static array $payment_lock_owners = [];

	/**
	 * Gets the singleton instance of the class.
	 *
	 * @return WC_Stripe_Order_Helper
	 */
	public static function get_instance(): self {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Sets the singleton instance of the class.
	 *
	 * @param WC_Stripe_Order_Helper|null $instance
	 * @return void
	 */
	public static function set_instance( ?self $instance ) {
		self::$instance = $instance;
	}

	/**
	 * Gets the Stripe currency for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order $order
	 * @return string $currency
	 */
	public function get_stripe_currency( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_CURRENCY );
	}

	/**
	 * Updates the Stripe currency for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order $order
	 * @param string $currency
	 */
	public function update_stripe_currency( WC_Order $order, string $currency ) {
		return $this->update_order_meta( $order, self::META_STRIPE_CURRENCY, $currency );
	}

	/**
	 * Gets the Stripe fee for order. With legacy check.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return string $amount
	 */
	public function get_stripe_fee( ?WC_Order $order = null ) {
		$amount = $this->get_order_meta( $order, self::META_STRIPE_FEE );

		// If not found let's check for legacy name.
		if ( empty( $amount ) ) {
			$amount = $this->get_order_meta( $order, self::LEGACY_META_STRIPE_FEE );

			// If found update to new name.
			if ( $amount ) {
				$this->update_stripe_fee( $order, $amount );
			}
		}

		return $amount;
	}

	/**
	 * Updates the Stripe fee for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @param float $amount
	 */
	public function update_stripe_fee( ?WC_Order $order = null, float $amount = 0.0 ) {
		return $this->update_order_meta( $order, self::META_STRIPE_FEE, $amount );
	}

	/**
	 * Deletes the Stripe fee for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 */
	public function delete_stripe_fee( ?WC_Order $order = null ) {
		if ( is_null( $order ) ) {
			return false;
		}

		$order->delete_meta_data( self::META_STRIPE_FEE );
		$order->delete_meta_data( self::LEGACY_META_STRIPE_FEE );
	}

	/**
	 * Gets the Stripe net for order. With legacy check.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return string $amount
	 */
	public function get_stripe_net( ?WC_Order $order = null ) {
		$amount = $this->get_order_meta( $order, self::META_STRIPE_NET );

		// If not found let's check for legacy name.
		if ( empty( $amount ) ) {
			$amount = $this->get_order_meta( $order, self::LEGACY_META_STRIPE_NET );

			// If found update to new name.
			if ( $amount ) {
				$this->update_stripe_net( $order, $amount );
			}
		}

		return $amount;
	}

	/**
	 * Updates the Stripe net for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @param float $amount
	 */
	public function update_stripe_net( ?WC_Order $order = null, float $amount = 0.0 ) {
		return $this->update_order_meta( $order, self::META_STRIPE_NET, $amount );
	}

	/**
	 * Deletes the Stripe net for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 */
	public function delete_stripe_net( ?WC_Order $order = null ) {
		if ( is_null( $order ) ) {
			return false;
		}

		$order->delete_meta_data( self::META_STRIPE_NET );
		$order->delete_meta_data( self::LEGACY_META_STRIPE_NET );
	}

	/**
	 * Gets the Stripe source for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return false|string|null
	 */
	public function get_stripe_source_id( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_SOURCE_ID );
	}

	/**
	 * Updates the Stripe source for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @param string $source_id
	 * @return false|void
	 */
	public function update_stripe_source_id( ?WC_Order $order = null, string $source_id = '' ) {
		return $this->update_order_meta( $order, self::META_STRIPE_SOURCE_ID, $source_id );
	}

	/**
	 * Deletes the Stripe source for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return false|void
	 */
	public function delete_stripe_source_id( ?WC_Order $order = null ) {
		return $this->delete_order_meta( $order, self::META_STRIPE_SOURCE_ID );
	}

	/**
	 * Updates the Stripe refund for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return false|string|null
	 */
	public function get_stripe_refund_id( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_REFUND_ID );
	}

	/**
	 * Updates the Stripe refund for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @param string $refund_id
	 * @return false|void
	 */
	public function update_stripe_refund_id( ?WC_Order $order = null, string $refund_id = '' ) {
		return $this->update_order_meta( $order, self::META_STRIPE_REFUND_ID, $refund_id );
	}

	/**
	 * Deletes the Stripe refund for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return false|void
	 */
	public function delete_stripe_refund_id( ?WC_Order $order = null ) {
		return $this->delete_order_meta( $order, self::META_STRIPE_REFUND_ID );
	}

	/**
	 * Gets the Stripe refund ID stored on a refund record.
	 *
	 * The parent order's `_stripe_refund_id` only tracks the most recent refund, so
	 * per-refund reconciliation must read the ID from the refund record itself.
	 *
	 * @since 10.9.0
	 *
	 * @param WC_Order_Refund|null $refund
	 * @return false|string|null
	 */
	public function get_stripe_refund_id_for_refund( ?WC_Order_Refund $refund = null ) {
		if ( null === $refund ) {
			return false;
		}

		return $refund->get_meta( self::META_STRIPE_REFUND_ID, true );
	}

	/**
	 * Stores the Stripe refund ID on a refund record.
	 *
	 * Does not persist; callers must save the refund. `WC_Order_Refund` has no
	 * `transaction_id` in WooCommerce core, so meta is the only portable storage.
	 *
	 * @since 10.9.0
	 *
	 * @param WC_Order_Refund|null $refund
	 * @param string $refund_id
	 * @return false|void
	 */
	public function update_stripe_refund_id_for_refund( ?WC_Order_Refund $refund = null, string $refund_id = '' ) {
		if ( null === $refund ) {
			return false;
		}

		$refund->update_meta_data( self::META_STRIPE_REFUND_ID, $refund_id );
	}

	/**
	 * Deletes the Stripe refund ID from a refund record.
	 *
	 * Does not persist; callers must save the refund.
	 *
	 * @since 10.9.0
	 *
	 * @param WC_Order_Refund|null $refund
	 * @return false|void
	 */
	public function delete_stripe_refund_id_for_refund( ?WC_Order_Refund $refund = null ) {
		if ( null === $refund ) {
			return false;
		}

		$refund->delete_meta_data( self::META_STRIPE_REFUND_ID );
	}

	/**
	 * Flags a refund as the record of a partial capture's released authorization. Does not persist.
	 *
	 * @since x.x.x
	 * @param WC_Order_Refund $refund The refund to flag.
	 * @return void
	 */
	public function mark_refund_as_released_authorization( WC_Order_Refund $refund ): void {
		$refund->update_meta_data( self::META_STRIPE_RELEASED_AUTHORIZATION, 'yes' );
	}

	/**
	 * Whether a refund records a partial capture's released authorization rather than returned money.
	 *
	 * @since x.x.x
	 * @param WC_Order_Refund $refund The refund to check.
	 * @return bool
	 */
	public function is_released_authorization_refund( WC_Order_Refund $refund ): bool {
		return 'yes' === $refund->get_meta( self::META_STRIPE_RELEASED_AUTHORIZATION );
	}

	/**
	 * Returns the order's refund records that carry their own Stripe refund ID.
	 *
	 * @since 10.9.0
	 *
	 * @param WC_Order $order
	 * @return WC_Order_Refund[]
	 */
	public function get_refunds_with_stripe_refund_ids( WC_Order $order ): array {
		return array_filter(
			$order->get_refunds(),
			function ( $refund ) {
				return ! empty( $this->get_stripe_refund_id_for_refund( $refund ) );
			}
		);
	}

	/**
	 * Deletes the Stripe refund ID from each of the order's refund records.
	 *
	 * Unlike the single-record methods, this persists each deletion — as a bulk
	 * operation over records it looked up itself, callers have nothing to save.
	 *
	 * @since 10.9.0
	 *
	 * @param WC_Order $order
	 * @return void
	 */
	public function delete_stripe_refund_ids_from_refunds( WC_Order $order ): void {
		foreach ( $this->get_refunds_with_stripe_refund_ids( $order ) as $refund ) {
			$this->delete_stripe_refund_id_for_refund( $refund );
			$refund->save_meta_data();
		}
	}

	/**
	 * Gets the Stripe intent for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return false|string|null
	 */
	public function get_stripe_intent_id( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_INTENT_ID );
	}

	/**
	 * Updates the Stripe intent for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @param string $intent_id
	 * @return false|void
	 */
	public function update_stripe_intent_id( ?WC_Order $order = null, string $intent_id = '' ) {
		return $this->update_order_meta( $order, self::META_STRIPE_INTENT_ID, $intent_id );
	}

	/**
	 * Deletes the Stripe intent for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return false|void
	 */
	public function delete_stripe_intent_id( ?WC_Order $order = null ) {
		return $this->delete_order_meta( $order, self::META_STRIPE_INTENT_ID );
	}

	/**
	 * Notes on the order that a payment is about to be sent to Stripe.
	 *
	 * @since x.x.x
	 * @internal Not part of the public API; it can change without notice.
	 *
	 * @param WC_Order $order       The order that is being paid.
	 * @param string   $customer_id The Stripe customer ID.
	 * @param string   $signature   The order signature in the payment's metadata.
	 * @return array{customer: string, signature: string, time: int}|null The saved note, or null when the payment could not be found by it.
	 */
	public function add_unconfirmed_payment( WC_Order $order, string $customer_id, string $signature ): ?array {
		if ( '' === $customer_id || '' === $signature ) {
			return null;
		}

		$payment = [
			'customer'  => $customer_id,
			'signature' => $signature,
			'time'      => time(),
		];
		$this->add_order_meta_multi( $order, self::META_STRIPE_UNCONFIRMED_PAYMENT, $payment );
		$order->save_meta_data();

		return $payment;
	}

	/**
	 * Returns the payments sent to Stripe whose result is not known.
	 *
	 * @since x.x.x
	 * @internal Not part of the public API; it can change without notice.
	 *
	 * @param WC_Order $order The order.
	 * @return array<int, array{customer: string, signature: string, time: int}>
	 */
	public function get_unconfirmed_payments( WC_Order $order ): array {
		return array_values(
			array_filter(
				$this->get_order_meta_multi( $order, self::META_STRIPE_UNCONFIRMED_PAYMENT ),
				function ( $payment ) {
					return is_array( $payment ) && isset( $payment['customer'], $payment['signature'], $payment['time'] );
				}
			)
		);
	}

	/**
	 * Removes the note once the result of its payment is known.
	 *
	 * @since x.x.x
	 * @internal Not part of the public API; it can change without notice.
	 *
	 * @param WC_Order                                                      $order   The order.
	 * @param array{customer: string, signature: string, time: int}|null $payment The note to remove.
	 * @return void
	 */
	public function delete_unconfirmed_payment( WC_Order $order, ?array $payment ): void {
		if ( null === $payment ) {
			return;
		}

		$order->delete_meta_data_value( self::META_STRIPE_UNCONFIRMED_PAYMENT, $payment );
		$order->save_meta_data();
	}

	/**
	 * Removes the notes of a payment that was found in Stripe and saved on the order.
	 *
	 * @since x.x.x
	 * @internal Not part of the public API; it can change without notice.
	 *
	 * @param WC_Order $order  The order.
	 * @param stdClass $intent The PaymentIntent that was found.
	 * @return void
	 */
	public function delete_unconfirmed_payments_for_intent( WC_Order $order, stdClass $intent ): void {
		foreach ( $this->get_unconfirmed_payments( $order ) as $payment ) {
			if ( ( $intent->metadata->signature ?? '' ) === $payment['signature'] ) {
				$this->delete_unconfirmed_payment( $order, $payment );
			}
		}
	}

	/**
	 * Puts an order on hold when part of its payment was already refunded in Stripe.
	 *
	 * @since x.x.x
	 * @internal Not part of the public API; it can change without notice.
	 *
	 * @param WC_Order      $order  The order.
	 * @param object|string $charge The charge that paid for it.
	 * @param stdClass      $intent The PaymentIntent of the charge.
	 * @return bool Whether the order was put on hold.
	 */
	public function maybe_hold_order_for_partial_refund( WC_Order $order, $charge, stdClass $intent ): bool {
		if ( ! is_object( $charge ) || empty( $charge->amount_refunded ) || ! empty( $charge->refunded ) ) {
			return false;
		}

		$order->update_status(
			OrderStatus::ON_HOLD,
			sprintf(
				/* translators: %s is a link to the payment in the Stripe dashboard. */
				__( 'Stripe: payment %s for this order succeeded, but it was partly refunded. Please review this order.', 'woocommerce-gateway-stripe' ),
				WC_Stripe_Helper::get_external_link( WC_Stripe_Helper::get_transaction_url_for_id( $intent->id, empty( $intent->livemode ) ), $intent->id )
			)
		);

		return true;
	}

	/**
	 * Gets the Stripe setup intent for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return false|string|null
	 */
	public function get_stripe_setup_intent_id( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_SETUP_INTENT );
	}

	/**
	 * Updates the Stripe setup intent for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @param string $intent_id
	 * @return false|void
	 */
	public function update_stripe_setup_intent_id( ?WC_Order $order = null, string $intent_id = '' ) {
		return $this->update_order_meta( $order, self::META_STRIPE_SETUP_INTENT, $intent_id );
	}

	/**
	 * Deletes the Stripe setup intent for order.
	 *
	 * @since 11.3.0
	 *
	 * @param WC_Order|null $order
	 * @return false|void
	 */
	public function delete_stripe_setup_intent_id( ?WC_Order $order = null ) {
		return $this->delete_order_meta( $order, self::META_STRIPE_SETUP_INTENT );
	}

	/**
	 * Gets the Stripe checkout session ID for order.
	 *
	 * @since 10.5.0
	 *
	 * @param WC_Order|null $order
	 * @return false|string|null
	 */
	public function get_stripe_checkout_session_id( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_CHECKOUT_SESSION_ID );
	}

	/**
	 * Updates the Stripe checkout session ID for order.
	 *
	 * @since 10.5.0
	 *
	 * @param WC_Order|null $order
	 * @param string $checkout_session_id
	 * @return false|void
	 */
	public function update_stripe_checkout_session_id( ?WC_Order $order = null, string $checkout_session_id = '' ) {
		return $this->update_order_meta( $order, self::META_STRIPE_CHECKOUT_SESSION_ID, $checkout_session_id );
	}

	/**
	 * Deletes the Stripe checkout session ID for an order.
	 *
	 * @since 11.1.0
	 *
	 * @param WC_Order|null $order
	 * @return false|void
	 */
	public function delete_stripe_checkout_session_id( ?WC_Order $order = null ) {
		return $this->delete_order_meta( $order, self::META_STRIPE_CHECKOUT_SESSION_ID );
	}

	/**
	 * Gets whether the payment method should be saved to the store after a checkout session payment.
	 *
	 * @param WC_Order|null $order
	 * @return bool
	 */
	public function get_should_save_stripe_payment_method( ?WC_Order $order = null ): bool {
		return wc_string_to_bool( $this->get_order_meta( $order, self::META_STRIPE_SHOULD_SAVE_PAYMENT_METHOD ) );
	}

	/**
	 * Sets the flag indicating the payment method should be saved to the store after a checkout session payment.
	 *
	 * @param WC_Order|null $order
	 */
	public function update_should_save_stripe_payment_method( ?WC_Order $order = null, bool $value = false ): void {
		$this->update_order_meta( $order, self::META_STRIPE_SHOULD_SAVE_PAYMENT_METHOD, wc_bool_to_string( $value ) );
	}

	/**
	 * Clears the flag indicating the payment method should be saved to the store after a checkout session payment.
	 *
	 * @param WC_Order|null $order
	 */
	public function delete_should_save_stripe_payment_method( ?WC_Order $order = null ): void {
		$this->delete_order_meta( $order, self::META_STRIPE_SHOULD_SAVE_PAYMENT_METHOD );
	}

	/**
	 * Gets the Stripe presentment currency for order.
	 *
	 * @since 10.5.0
	 *
	 * @param WC_Order|null $order
	 * @return false|string|null
	 */
	public function get_stripe_presentment_currency( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_PRESENTMENT_CURRENCY );
	}

	/**
	 * Updates the Stripe presentment currency for order.
	 *
	 * @since 10.5.0
	 *
	 * @param WC_Order|null $order
	 * @param string $presentment_currency
	 * @return false|void
	 */
	public function update_stripe_presentment_currency( ?WC_Order $order = null, string $presentment_currency = '' ) {
		return $this->update_order_meta( $order, self::META_STRIPE_PRESENTMENT_CURRENCY, strtolower( $presentment_currency ) );
	}

	/**
	 * Gets the Stripe presentment amount for order.
	 *
	 * @since 10.5.0
	 *
	 * @param WC_Order|null $order
	 * @return false|string|null
	 */
	public function get_stripe_presentment_amount( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_PRESENTMENT_AMOUNT );
	}

	/**
	 * Updates the Stripe presentment amount for order.
	 *
	 * @since 10.5.0
	 *
	 * @param WC_Order|null $order
	 * @param int           $presentment_amount Stripe minor-unit integer (e.g. 7800 for $78.00)
	 * @return false|void
	 */
	public function update_stripe_presentment_amount( ?WC_Order $order = null, int $presentment_amount = 0 ) {
		return $this->update_order_meta( $order, self::META_STRIPE_PRESENTMENT_AMOUNT, $presentment_amount );
	}

	/**
	 * Checks whether the order's current checkout session was already checked for presentment details.
	 *
	 * The stored value is the ID of the checked session, so the check only applies to that session: after a failed
	 * payment the order can be linked to a new session, which may have presentment details and must still be looked up.
	 *
	 * @since x.x.x
	 *
	 * @param WC_Order|null $order
	 * @return bool
	 */
	public function is_stripe_presentment_details_checked( ?WC_Order $order = null ): bool {
		$checked_session_id = $this->get_order_meta( $order, self::META_STRIPE_PRESENTMENT_DETAILS_CHECKED_SESSION_ID );
		if ( ! is_string( $checked_session_id ) || '' === $checked_session_id ) {
			return false;
		}

		return $checked_session_id === $this->get_stripe_checkout_session_id( $order );
	}

	/**
	 * Records that the order's current checkout session was checked and has no presentment details.
	 *
	 * @since x.x.x
	 *
	 * @param WC_Order|null $order
	 * @return void
	 */
	public function set_stripe_presentment_details_checked( ?WC_Order $order = null ): void {
		$checkout_session_id = $this->get_stripe_checkout_session_id( $order );
		if ( ! is_string( $checkout_session_id ) || '' === $checkout_session_id ) {
			return;
		}

		$this->update_order_meta( $order, self::META_STRIPE_PRESENTMENT_DETAILS_CHECKED_SESSION_ID, $checkout_session_id );
	}

	/**
	 * Indicates whether an Adaptive Pricing order note was already added to the order for the specified presentment currency and amount.
	 *
	 * @since 11.3.0
	 *
	 * @param WC_Order|null $order    The order to check.
	 * @param string        $currency The presentment currency.
	 * @param string        $amount   The presentment amount as a string.
	 * @return bool
	 */
	public function is_stripe_adaptive_pricing_note_recorded( ?WC_Order $order, string $currency = '', string $amount = '' ): bool {
		$expected_note = $this->normalize_adaptive_pricing_note_amount( $currency, $amount );
		if ( null === $expected_note ) {
			return false;
		}

		$notes = $this->get_order_meta_multi( $order, self::META_STRIPE_ADAPTIVE_PRICING_NOTE_AMOUNTS );

		return in_array( $expected_note, $notes, true );
	}

	/**
	 * Adds a record for an Adaptive Pricing order note for the specified presentment currency and amount.
	 *
	 * @since 11.3.0
	 *
	 * @param WC_Order|null $order    The order to add the record to.
	 * @param string        $currency The presentment currency.
	 * @param string        $amount   The presentment amount as a string.
	 * @return void
	 */
	public function add_stripe_adaptive_pricing_note_record( ?WC_Order $order = null, string $currency = '', string $amount = '' ): void {
		$expected_note = $this->normalize_adaptive_pricing_note_amount( $currency, $amount );
		if ( null === $expected_note ) {
			return;
		}

		if ( $this->is_stripe_adaptive_pricing_note_recorded( $order, $currency, $amount ) ) {
			return;
		}

		$this->add_order_meta_multi( $order, self::META_STRIPE_ADAPTIVE_PRICING_NOTE_AMOUNTS, $expected_note );
	}

	/**
	 * Helper function to normalize an Adaptive Pricing note amount.
	 *
	 * @since 11.3.0
	 *
	 * @param string $currency The presentment currency.
	 * @param string $amount   The presentment amount as a string.
	 * @return ?string The normalized amount. The value will be `null` when the currency or amount is invalid.
	*/
	protected function normalize_adaptive_pricing_note_amount( string $currency, string $amount ): ?string {
		if ( '' === $currency || '' === $amount ) {
			return null;
		}

		return strtoupper( $currency ) . '::' . $amount;
	}

	/**
	 * Gets the Stripe customer ID for an order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return false|string|null
	 */
	public function get_stripe_customer_id( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_CUSTOMER_ID );
	}

	/**
	 * Updates the Stripe customer ID for an order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @param string $customer_id
	 * @return false|void
	 */
	public function update_stripe_customer_id( ?WC_Order $order = null, string $customer_id = '' ) {
		return $this->update_order_meta( $order, self::META_STRIPE_CUSTOMER_ID, $customer_id );
	}

	/**
	 * Deletes the Stripe customer ID for an order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return false|void
	 */
	public function delete_stripe_customer_id( ?WC_Order $order = null ) {
		return $this->delete_order_meta( $order, self::META_STRIPE_CUSTOMER_ID );
	}

	/**
	 * Gets the Stripe card for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return false|string|null
	 */
	public function get_stripe_card_id( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_CARD_ID );
	}

	/**
	 * Deletes the Stripe card for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return false|void
	 */
	public function delete_stripe_card_id( ?WC_Order $order = null ) {
		return $this->delete_order_meta( $order, self::META_STRIPE_CARD_ID );
	}

	/**
	 * Gets the Stripe mandate ID for order.
	 *
	 * @since 10.1.0
	 *
	 * @param WC_Order|null $order
	 * @return false|string|null
	 */
	public function get_stripe_mandate_id( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_MANDATE_ID );
	}

	/**
	 * Updates the Stripe mandate ID for an order.
	 *
	 * @since 10.1.0
	 *
	 * @param WC_Order|null $order
	 * @param string $mandate_id
	 * @return false|void
	 */
	public function update_stripe_mandate_id( ?WC_Order $order = null, string $mandate_id = '' ) {
		return $this->update_order_meta( $order, self::META_STRIPE_MANDATE_ID, $mandate_id );
	}

	/**
	 * Gets the Stripe Multibanco data for order.
	 *
	 * @since 10.1.0
	 *
	 * @param WC_Order|null $order
	 * @return false|string|null
	 */
	public function get_stripe_multibanco_data( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_MULTIBANCO_DATA );
	}

	/**
	 * Updates the Stripe Multibanco data for an order.
	 *
	 * @since 10.1.0
	 *
	 * @param WC_Order|null $order
	 * @param array $multibanco_data
	 * @return false|void
	 */
	public function update_stripe_multibanco_data( ?WC_Order $order = null, array $multibanco_data = [] ) {
		return $this->update_order_meta( $order, self::META_STRIPE_MULTIBANCO_DATA, $multibanco_data );
	}

	/**
	 * Updates the Stripe refund status for an order.
	 *
	 * @since 10.1.0
	 *
	 * @param WC_Order|null $order
	 * @param string $status
	 * @return false|void
	 */
	public function update_stripe_refund_status( ?WC_Order $order = null, string $status = '' ) {
		return $this->update_order_meta( $order, self::META_STRIPE_REFUND_STATUS, $status );
	}

	/**
	 * Updates the Stripe card brand for an order.
	 *
	 * @since 10.1.0
	 *
	 * @param WC_Order|null $order
	 * @param string $brand
	 * @return false|void
	 */
	public function update_stripe_card_brand( ?WC_Order $order = null, string $brand = '' ) {
		return $this->update_order_meta( $order, self::META_STRIPE_CARD_BRAND, $brand );
	}

	/**
	 * Gets the Stripe refund failure reason for order.
	 *
	 * @since 10.1.0
	 *
	 * @param WC_Order|null $order
	 * @return false|string|null
	 */
	public function get_stripe_refund_failure_reason( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_REFUND_FAILURE_REASON );
	}

	/**
	 * Updates the Stripe mandate ID for an order.
	 *
	 * @since 10.1.0
	 *
	 * @param WC_Order|null $order
	 * @param string $failure_reason
	 * @return false|void
	 */
	public function update_stripe_refund_failure_reason( ?WC_Order $order = null, string $failure_reason = '' ) {
		return $this->update_order_meta( $order, self::META_STRIPE_REFUND_FAILURE_REASON, $failure_reason );
	}

	/**
	 * Deletes the Stripe refund failure reason for an order.
	 *
	 * @since 10.1.0
	 *
	 * @param WC_Order|null $order
	 * @return false|void
	 */
	public function delete_stripe_refund_failure_reason( ?WC_Order $order = null ) {
		return $this->delete_order_meta( $order, self::META_STRIPE_REFUND_FAILURE_REASON );
	}

	/**
	 * Gets whether charge was captured for order.
	 *
	 * @since 10.1.0
	 *
	 * @param WC_Order|null $order The order to get the meta from.
	 * @return false|string|null
	 */
	public function get_stripe_charge_captured( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_CHARGE_CAPTURED );
	}

	/**
	 * Checks if charge was captured for order.
	 *
	 * @since 10.1.0
	 *
	 * @param WC_Order|null $order
	 * @return bool
	 */
	public function is_stripe_charge_captured( ?WC_Order $order = null ): bool {
		return wc_string_to_bool( $this->get_stripe_charge_captured( $order ) );
	}

	/**
	 * Checks whether the order's charge was explicitly recorded as authorize-only ('no').
	 *
	 * Deliberately false when the flag was never recorded (''): capture and void flows act on
	 * this state by moving or releasing money, so an unknown state must not qualify — only a
	 * charge Stripe was seen to leave uncaptured. Contrast is_stripe_charge_captured(), which
	 * folds missing into false.
	 *
	 * @since 10.9.0
	 *
	 * @param WC_Order|null $order The order to check.
	 * @return bool
	 */
	public function is_stripe_charge_authorized_only( ?WC_Order $order = null ): bool {
		return 'no' === $this->get_stripe_charge_captured( $order );
	}

	/**
	 * Sets whether charge was captured for order.
	 *
	 * @since 10.1.0
	 *
	 * @param WC_Order $order The order to add the metadata to.
	 * @param bool $captured  Whether the charge was captured.
	 *
	 * @return void
	 */
	public function set_stripe_charge_captured( WC_Order $order, bool $captured = true ): void {
		$this->update_order_meta( $order, self::META_STRIPE_CHARGE_CAPTURED, wc_bool_to_string( $captured ) );
	}

	/**
	 * Records the captured state carried by a Stripe charge on the order.
	 *
	 * This is the single writer of the captured flag for every code path that receives a
	 * charge object — a checkout response (process_response()), a webhook payload
	 * (payment_intent.processing, charge.succeeded, charge.captured, charge.refunded), or
	 * an on-demand API fetch (refund-time resolution, charge ID recovery). Refund and
	 * capture flows read the flag to tell a refundable charge from a voidable
	 * pre-authorization.
	 *
	 * Some payment methods create their charge only after checkout, so a webhook payload or
	 * an API fetch may be the first — and only — chance to record the flag.
	 *
	 * Does not persist the order; callers decide when to save.
	 *
	 * @since 10.9.0
	 *
	 * @param WC_Order $order The order to record the captured state on.
	 * @param object|string|null $charge The received Stripe charge (or charge-shaped webhook payload).
	 * @return bool|null The recorded captured state, or null when the charge carries none.
	 */
	public function sync_stripe_charge_captured( WC_Order $order, $charge ): ?bool {
		if ( ! is_object( $charge ) || ! isset( $charge->captured ) ) {
			return null;
		}

		$captured = (bool) $charge->captured;
		$this->set_stripe_charge_captured( $order, $captured );

		return $captured;
	}

	/**
	 * Checks if stripe status is final for order.
	 *
	 * @since 10.1.0
	 *
	 * @param WC_Order|null $order
	 * @return bool
	 */
	public function is_stripe_status_final( ?WC_Order $order = null ): bool {
		return wc_string_to_bool( $this->get_order_meta( $order, self::META_STRIPE_STATUS_FINAL ) );
	}

	/**
	 * Sets whether stripe status is final for order.
	 *
	 * @since 10.1.0
	 *
	 * @param WC_Order $order The order to add the metadata to.
	 * @param bool $is_final  Whether the stripe status is final.
	 *
	 * @return void
	 */
	public function set_stripe_status_final( WC_Order $order, bool $is_final = true ): void {
		$this->update_order_meta( $order, self::META_STRIPE_STATUS_FINAL, wc_bool_to_string( $is_final ) );
	}

	/**
	 * A false refund marker must not block legitimate checkout callbacks.
	 *
	 * @since 11.1.2
	 * @param WC_Order $order The order to check.
	 * @return bool
	 */
	public function is_refunded_after_cancellation( WC_Order $order ): bool {
		return wc_string_to_bool(
			$this->get_order_meta( $order, self::META_STRIPE_REFUNDED_AFTER_CANCELLATION ) ?? ''
		);
	}

	/**
	 * Gets the Stripe UPE payment type for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return false|string|null
	 */
	public function get_stripe_upe_payment_type( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_UPE_PAYMENT_TYPE );
	}

	/**
	 * Updates the Stripe UPE payment type for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @param string $payment_type
	 * @return false|void
	 */
	public function update_stripe_upe_payment_type( ?WC_Order $order = null, string $payment_type = '' ) {
		return $this->update_order_meta( $order, self::META_STRIPE_UPE_PAYMENT_TYPE, $payment_type );
	}

	/**
	 * Gets the Stripe UPE waiting for redirect for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return bool|null
	 */
	public function get_stripe_upe_waiting_for_redirect( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_UPE_WAITING_FOR_REDIRECT );
	}

	/**
	 * Updates the Stripe UPE waiting for redirect for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @param bool $waiting_for_redirect
	 * @return false|void
	 */
	public function update_stripe_upe_waiting_for_redirect( ?WC_Order $order = null, bool $waiting_for_redirect = false ) {
		return $this->update_order_meta( $order, self::META_STRIPE_UPE_WAITING_FOR_REDIRECT, $waiting_for_redirect );
	}

	/**
	 * Deletes the Stripe UPE waiting for redirect for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return false|void
	 */
	public function delete_stripe_upe_waiting_for_redirect( ?WC_Order $order = null ) {
		return $this->delete_order_meta( $order, self::META_STRIPE_UPE_WAITING_FOR_REDIRECT );
	}

	/**
	 * Gets the Stripe UPE redirect processed for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @return bool|null
	 */
	public function get_stripe_upe_redirect_processed( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_UPE_REDIRECT_PROCESSED );
	}

	/**
	 * Whether a settlement path has already finished with this order.
	 *
	 * A paid status covers the webhook and redirect paths; the redirect-processed flag
	 * covers a confirmed intent whose status transition is still pending.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	public function is_order_payment_settled( WC_Order $order ): bool {
		return $order->has_status( [ OrderStatus::PROCESSING, OrderStatus::COMPLETED, OrderStatus::ON_HOLD ] )
			|| (bool) $this->get_stripe_upe_redirect_processed( $order );
	}

	/**
	 * Records that Stripe took the payment but a step after the charge failed.
	 *
	 * A shopper who retries after a failed attempt pays on the same order, and WooCommerce keeps
	 * it failed until the payment is recorded. Left failed, the order-received page reports a
	 * decline and offers to pay again, and nothing that completes pending orders picks it up.
	 *
	 * @since x.x.x
	 * @param WC_Order $order The order Stripe took the payment for.
	 */
	public function record_failure_after_charge( WC_Order $order ): void {
		// The error stays in the log only: it can hold Stripe data, and order notes are kept forever while logs expire.
		$note = __( 'Stripe took the payment, but a step after the charge failed. The payment was not charged again. Please review this order, and see the Stripe logs (WooCommerce > Status > Logs) for details.', 'woocommerce-gateway-stripe' );

		if ( $order->has_status( OrderStatus::FAILED ) ) {
			// The caller's copy was loaded before the charge, and a webhook may have paid the order
			// before the caller took the payment lock. Writing pending from that copy would undo it.
			// Callers must hold the lock, so nothing can pay the order between this read and the write.
			$order = $this->get_uncached_order( $order ) ?? $order;
		}

		if ( $order->has_status( OrderStatus::FAILED ) ) {
			$order->update_status( OrderStatus::PENDING, $note );
			$this->schedule_payment_status_check( $order );
			return;
		}

		$order->add_order_note( $note );
	}

	/**
	 * Asks the order reconciliation to complete the order from Stripe later.
	 *
	 * Pending orders get this check when the payment is submitted, but an order that was failed then
	 * doesn't, and the webhook can hit the charge lock left by the failed attempt and give up.
	 * Callers run inside an exception handler, so a scheduling failure is only logged.
	 *
	 * @since x.x.x
	 * @param WC_Order $order The order moved back to pending.
	 */
	private function schedule_payment_status_check( WC_Order $order ): void {
		$order_reconciliation = WC_Stripe::get_instance()->get_order_reconciliation();
		if ( null === $order_reconciliation ) {
			return;
		}

		try {
			$order_reconciliation->schedule_order_check( $order );
		} catch ( Throwable $e ) {
			WC_Stripe_Logger::error(
				'Could not schedule a Stripe payment status check.',
				[
					'order_id'      => $order->get_id(),
					'error_message' => $e->getMessage(),
				]
			);
		}
	}

	/**
	 * Updates the Stripe UPE redirect processed for order.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order|null $order
	 * @param bool $redirect_processed
	 * @return false|void
	 */
	public function update_stripe_upe_redirect_processed( ?WC_Order $order = null, bool $redirect_processed = false ) {
		return $this->update_order_meta( $order, self::META_STRIPE_UPE_REDIRECT_PROCESSED, $redirect_processed );
	}

	/**
	 * Gets the In-Person Payments channel for the order.
	 *
	 * @since 10.6.0
	 *
	 * @param WC_Order|null $order
	 * @return false|string|null
	 */
	public function get_stripe_ipp_channel( ?WC_Order $order = null ) {
		return $this->get_order_meta( $order, self::META_STRIPE_IPP_CHANNEL );
	}

	/**
	 * Updates the In-Person Payments channel for the order.
	 *
	 * @since 10.6.0
	 *
	 * @param WC_Order|null $order
	 * @param string $channel The IPP channel value (e.g. 'mobile_pos', 'mobile_store_management').
	 * @return false|void
	 */
	public function update_stripe_ipp_channel( ?WC_Order $order = null, string $channel = '' ) {
		return $this->update_order_meta( $order, self::META_STRIPE_IPP_CHANNEL, $channel );
	}

	/**
	 * Adds payment intent id and order note to order if payment intent is not already saved
	 *
	 * @since 10.0.0
	 *
	 * @param string $payment_intent_id The payment intent ID to add to the order.
	 * @param $order WC_Order
	 */
	public function add_payment_intent_to_order( string $payment_intent_id, WC_Order $order ): void {
		$old_intent_id = $order->get_meta( self::META_STRIPE_INTENT_ID );

		if ( $old_intent_id === $payment_intent_id ) {
			return;
		}

		$order->add_order_note(
			sprintf(
			/* translators: $1%s payment intent ID */
				__( 'Stripe payment intent created (Payment Intent ID: %1$s)', 'woocommerce-gateway-stripe' ),
				$payment_intent_id
			)
		);

		$order->update_meta_data( self::META_STRIPE_INTENT_ID, $payment_intent_id );
		$order->save();
	}

	/**
	 * Adds metadata to the order to indicate that the payment is awaiting action.
	 *
	 * This meta is primarily used to prevent orders from being cancelled by WooCommerce's hold stock settings.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order $order The order to add the metadata to.
	 * @param bool     $save  Whether to save the order after adding the metadata.
	 *
	 * @return void
	 */
	public function set_payment_awaiting_action( WC_Order $order, bool $save = true ): void {
		$this->update_order_meta( $order, self::META_STRIPE_PAYMENT_AWAITING_ACTION, wc_bool_to_string( true ) );

		if ( $save ) {
			$order->save();
		}
	}

	/**
	 * Checks if the order is awaiting action for payment.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order $order The order to check.
	 * @return bool
	 */
	public function is_payment_awaiting_action( WC_Order $order ): bool {
		return wc_string_to_bool( $order->get_meta( self::META_STRIPE_PAYMENT_AWAITING_ACTION, true ) );
	}

	/**
	 * Removes the metadata from the order that was used to indicate that the payment was awaiting action.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order $order The order to remove the metadata from.
	 * @param bool     $save  Whether to save the order after removing the metadata.
	 *
	 * @return void
	 */
	public function remove_payment_awaiting_action( WC_Order $order, bool $save = true ): void {
		$order->delete_meta_data( self::META_STRIPE_PAYMENT_AWAITING_ACTION );

		if ( $save ) {
			$order->save();
		}
	}

	/**
	 * Extends the checkout stock hold of an ACH order awaiting microdeposit verification to Stripe's window.
	 *
	 * The order can stay pending for up to 10 days, and once the store's hold expires its stock can be sold again.
	 *
	 * @since x.x.x
	 *
	 * @param WC_Order $order               The order being paid.
	 * @param object   $intent              The PaymentIntent or SetupIntent confirmed for the order.
	 * @param string   $payment_method_type The Stripe payment method type the order is paid with.
	 * @return void
	 */
	public function maybe_extend_stock_hold_for_ach_microdeposit_verification( WC_Order $order, object $intent, string $payment_method_type ): void {
		// The hold is sized for the 10-day window of ACH microdeposit verification, so nothing else is extended.
		if ( WC_Stripe_Payment_Methods::ACH !== $payment_method_type || 'verify_with_microdeposits' !== ( $intent->next_action->type ?? '' ) ) {
			return;
		}

		/**
		 * Filters how long stock is held for an ACH order while the customer verifies their bank account
		 * with microdeposits. The store's own hold still applies when it is longer.
		 *
		 * @since x.x.x
		 *
		 * @param int      $verification_hold_minutes Minutes to hold the stock for. Defaults to Stripe's 10-day
		 *                                            verification window. Zero or less leaves the store's hold
		 *                                            as it is.
		 * @param WC_Order $order                     The order awaiting verification.
		 */
		$verification_hold_minutes = apply_filters( 'wc_stripe_ach_microdeposit_stock_hold_minutes', self::ACH_MICRODEPOSIT_BANK_VERIFICATION_WINDOW_MINUTES, $order );
		$verification_hold_minutes = is_numeric( $verification_hold_minutes ) ? (int) $verification_hold_minutes : self::ACH_MICRODEPOSIT_BANK_VERIFICATION_WINDOW_MINUTES;
		if ( $verification_hold_minutes <= 0 ) {
			return;
		}

		$hold_was_extended = false;
		$extend_hold       = static function ( $store_hold_minutes ) use ( $verification_hold_minutes, &$hold_was_extended ) {
			// Judged as the integer WooCommerce casts the filtered value to. Zero means the store does not hold stock.
			if ( ! is_numeric( $store_hold_minutes ) || (int) $store_hold_minutes <= 0 ) {
				return $store_hold_minutes;
			}

			// The store's own hold is kept when it is already long enough.
			if ( (int) $store_hold_minutes >= $verification_hold_minutes ) {
				return $store_hold_minutes;
			}

			$hold_was_extended = true;

			return $verification_hold_minutes;
		};

		add_filter( 'woocommerce_order_hold_stock_minutes', $extend_hold );

		try {
			$this->reserve_stock_for_order_with_retry( $order );

			// WooCommerce notes the length of the hold on the order, but not the reason for it.
			if ( $hold_was_extended ) {
				$order->add_order_note(
					sprintf(
						/* translators: %d is a number of minutes. */
						_n(
							'The Stripe gateway requested a stock hold of %d minute for this order while the customer verifies their bank account for ACH Direct Debit, which can take up to 10 days.',
							'The Stripe gateway requested a stock hold of %d minutes for this order while the customer verifies their bank account for ACH Direct Debit, which can take up to 10 days.',
							$verification_hold_minutes,
							'woocommerce-gateway-stripe'
						),
						$verification_hold_minutes
					)
				);
			}
		} catch ( Throwable $error ) {
			// The intent is already confirmed, so the checkout must not fail over the hold.
			// Logged as an error so it is recorded on stores that have not turned logging on.
			WC_Stripe_Logger::error(
				"Could not extend the stock hold for order {$order->get_id()} while it awaits ACH microdeposit verification.",
				[
					'order_id'      => $order->get_id(),
					'intent_id'     => $intent->id ?? '',
					'error_code'    => $error instanceof ReserveStockException ? $error->getErrorCode() : $error->getCode(),
					'error_message' => $error->getMessage(),
					'hold_minutes'  => $verification_hold_minutes,
				]
			);
			$order->add_order_note( __( 'The Stripe gateway could not extend the stock hold for this order while the customer verifies their bank account for ACH Direct Debit. The items may be sold to other customers before the payment completes.', 'woocommerce-gateway-stripe' ) );
		} finally {
			remove_filter( 'woocommerce_order_hold_stock_minutes', $extend_hold );
		}
	}

	/**
	 * Runs WooCommerce's stock reservation for the order, once more if it fails with
	 * `woocommerce_product_not_enough_stock`.
	 *
	 * WooCommerce raises that error for a real shortage and also for a hold that is repeated unchanged, and
	 * removes the order's holds either way. The retry starts without them, so it fails only when the stock
	 * is really gone.
	 *
	 * @since x.x.x
	 *
	 * @param WC_Order $order The order to reserve stock for.
	 * @return void
	 *
	 * @throws ReserveStockException When the stock cannot be reserved.
	 */
	private function reserve_stock_for_order_with_retry( WC_Order $order ): void {
		try {
			wc_reserve_stock_for_order( $order );
		} catch ( ReserveStockException $error ) {
			if ( 'woocommerce_product_not_enough_stock' !== $error->getErrorCode() ) {
				throw $error;
			}

			wc_reserve_stock_for_order( $order );
		}
	}

	/**
	 * Returns the payment intent or setup intent ID from a given order object.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order $order The order to fetch the Stripe intent from.
	 *
	 * @return string|bool  The intent ID if found, false otherwise.
	 */
	public function get_intent_id_from_order( WC_Order $order ) {
		$intent_id = $order->get_meta( self::META_STRIPE_INTENT_ID );

		if ( ! $intent_id ) {
			$intent_id = $order->get_meta( self::META_STRIPE_SETUP_INTENT );
		}

		return $intent_id ?? false;
	}

	/**
	 * Get owner details.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order $order
	 * @return object $details
	 */
	public function get_owner_details( WC_Order $order ): object {
		$billing_first_name = $order->get_billing_first_name();
		$billing_last_name  = $order->get_billing_last_name();

		$details = [];

		$name  = $billing_first_name . ' ' . $billing_last_name;
		$email = $order->get_billing_email();
		$phone = $order->get_billing_phone();

		if ( ! empty( $phone ) ) {
			$details['phone'] = $phone;
		}

		if ( ! empty( $name ) ) {
			$details['name'] = $name;
		}

		if ( ! empty( $email ) ) {
			$details['email'] = $email;
		}

		$details['address']['line1']       = $order->get_billing_address_1();
		$details['address']['line2']       = $order->get_billing_address_2();
		$details['address']['state']       = $order->get_billing_state();
		$details['address']['city']        = $order->get_billing_city();
		$details['address']['postal_code'] = $order->get_billing_postcode();
		$details['address']['country']     = $order->get_billing_country();

		/** This filter is documented in includes/abstracts/abstract-wc-stripe-payment-gateway.php. */
		return (object) apply_filters( 'wc_stripe_owner_details', $details, $order );
	}

	/**
	 * Checks if the given payment intent is valid for the order.
	 * This checks the currency, amount, and payment method types.
	 * The function will log a critical error if there is a mismatch.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order      $order                 The order to check.
	 * @param object|string $intent                The payment intent to check, can either be an object or an intent ID.
	 * @param string|null   $selected_payment_type The selected payment type, which is generally applicable for updates. If null, we will use the stored payment type for the order.
	 *
	 * @throws Exception Throws an exception if the intent is not valid for the order.
	 */
	public function validate_intent_for_order( WC_Order $order, $intent, ?string $selected_payment_type = null ): void {
		$intent_id = null;
		if ( is_string( $intent ) ) {
			$intent_id       = $intent;
			$is_setup_intent = substr( $intent_id, 0, 4 ) === 'seti';
			if ( $is_setup_intent ) {
				$intent = WC_Stripe_API::retrieve( 'setup_intents/' . $intent_id . '?expand[]=payment_method' );
			} else {
				$intent = WC_Stripe_API::retrieve( 'payment_intents/' . $intent_id . '?expand[]=payment_method' );
			}
		}

		if ( ! is_object( $intent ) ) {
			throw new Exception( __( "We're not able to process this request. Please try again later.", 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		if ( null === $intent_id ) {
			$intent_id = $intent->id ?? null;
		}

		// Make sure we actually fetched the intent.
		if ( ! empty( $intent->error ) ) {
			WC_Stripe_Logger::error(
				'Error: failed to fetch requested Stripe intent',
				[
					'intent_id' => $intent_id,
					'error'     => $intent->error,
				]
			);
			throw new Exception( __( "We're not able to process this request. Please try again later.", 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		if ( null === $selected_payment_type ) {
			$selected_payment_type = $this->get_stripe_upe_payment_type( $order );
		}

		// If we don't have a selected payment type, that implies we have no stored value and a new payment type is permitted.
		$is_valid_payment_type = empty( $selected_payment_type ) || ( ! empty( $intent->payment_method_types ) && in_array( $selected_payment_type, $intent->payment_method_types, true ) );
		$order_currency        = strtolower( $order->get_currency() );
		$order_amount          = WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() );
		$order_intent_id       = self::get_intent_id_from_order( $order );

		if ( 'payment_intent' === $intent->object ) {
			$is_valid = $order_currency === $intent->currency
				&& $is_valid_payment_type
				&& $order_amount === $intent->amount
				&& ( ! $order_intent_id || $order_intent_id === $intent->id );
		} else {
			// Setup intents don't have an amount or currency.
			$is_valid = $is_valid_payment_type
				&& ( ! $order_intent_id || $order_intent_id === $intent->id );
		}

		// Return early if we have a valid intent.
		if ( $is_valid ) {
			return;
		}

		$permitted_payment_types = implode( '/', $intent->payment_method_types );
		WC_Stripe_Logger::critical(
			"Error: Invalid payment intent for order. Intent: {$intent->currency} {$intent->amount} via {$permitted_payment_types}, Order: {$order_currency} {$order_amount} {$selected_payment_type}",
			[
				'order_id'                    => $order->get_id(),
				'intent_id'                   => $intent->id,
				'intent_currency'             => $intent->currency,
				'intent_amount'               => $intent->amount,
				'intent_payment_method_types' => $intent->payment_method_types,
				'selected_payment_type'       => $selected_payment_type,
				'order_currency'              => $order->get_currency(),
				'order_total'                 => $order->get_total(),
			]
		);

		throw new Exception( __( "We're not able to process this request. Please try again later.", 'woocommerce-gateway-stripe' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Holds an order for reconciliation when Stripe has taken a payment that no longer matches it.
	 *
	 * @since 11.1.2
	 *
	 * @param WC_Order $order  The order being settled.
	 * @param object   $intent The successful PaymentIntent from Stripe.
	 * @return bool Whether settlement may proceed.
	 */
	public function validate_successful_intent_or_hold_order( WC_Order $order, object $intent ): bool {
		try {
			$this->validate_intent_for_order( $order, $intent, '' );
			return true;
		} catch ( Exception $e ) {
			$intent_amount = isset( $intent->amount, $intent->currency )
				? strtoupper( $intent->currency ) . ' ' . WC_Stripe_Helper::get_woocommerce_amount_from_stripe_amount( $intent->amount, $intent->currency )
				: __( 'unknown amount', 'woocommerce-gateway-stripe' );
			$order->add_order_note(
				sprintf(
					/* translators: 1) PaymentIntent ID 2) payment amount and currency 3) order total and currency. */
					__( 'Stripe PaymentIntent %1$s (%2$s) does not match this order (%3$s). The order is on hold for manual review.', 'woocommerce-gateway-stripe' ),
					$intent->id ?? '',
					$intent_amount,
					$order->get_currency() . ' ' . $order->get_total()
				)
			);
			// The payment needs manual reconciliation before the order can be fulfilled.
			$order->update_status( OrderStatus::ON_HOLD );
			return false;
		}
	}


	/**
	 * Whether the succeeded PaymentIntent settled for the order's amount.
	 *
	 * Returns true when there is no comparable amount to check: setup intents and intents that omit
	 * the amount. A currency difference is only expected for an Adaptive Pricing checkout paid in a
	 * presentment currency, which handle_checkout_session_success() validates against the order
	 * instead; that case returns true, but any other currency mismatch is anomalous (a third-party
	 * filter supplying the order id, or the order currency changing after the intent was created) and
	 * returns false so the caller holds the order rather than settling it unchecked.
	 *
	 * @since 11.1.2
	 *
	 * @param WC_Order $order  The order being settled.
	 * @param object   $intent The succeeded PaymentIntent.
	 * @return bool
	 */
	public function intent_amount_matches_order( WC_Order $order, $intent ): bool {
		// Only a PaymentIntent carries an amount to compare; other objects (setup intents) have none.
		if ( 'payment_intent' !== ( $intent->object ?? '' ) || ! isset( $intent->amount ) ) {
			return true;
		}

		$order_currency  = strtolower( $order->get_currency() );
		$intent_currency = strtolower( (string) ( $intent->currency ?? '' ) );

		if ( '' !== $intent_currency && $order_currency !== $intent_currency ) {
			return $this->is_adaptive_pricing_intent( $intent );
		}

		return WC_Stripe_Helper::get_stripe_amount( $order->get_total(), $order->get_currency() ) === (int) $intent->amount;
	}

	/**
	 * Whether the intent is an Adaptive Pricing checkout, settled in the buyer's presentment currency.
	 *
	 * @since 11.1.2
	 *
	 * @param object $intent The PaymentIntent.
	 * @return bool
	 */
	private function is_adaptive_pricing_intent( $intent ): bool {
		$checkout_type = $intent->metadata->checkout_type ?? '';
		return WC_Stripe_Checkout_Sessions_Ajax_Handler::ADAPTIVE_PRICING_CHECKOUT_TYPE === $checkout_type;
	}

	/**
	 * Logs, notes, and holds an order whose PaymentIntent settled for a different amount than its total.
	 *
	 * @since 11.1.2
	 *
	 * @param WC_Order $order  The order to hold.
	 * @param object   $intent The succeeded PaymentIntent whose amount did not match.
	 * @return void
	 */
	public function hold_order_for_amount_mismatch( WC_Order $order, $intent ): void {
		$settled_amount   = isset( $intent->amount ) ? (int) $intent->amount : null;
		$settled_currency = isset( $intent->currency ) ? strtolower( (string) $intent->currency ) : '';
		$intent_id        = isset( $intent->id ) ? (string) $intent->id : '';
		$order_display    = strtoupper( $order->get_currency() ) . ' ' . $order->get_total();

		if ( null === $settled_amount ) {
			$settled_display = __( 'unknown', 'woocommerce-gateway-stripe' );
		} elseif ( '' === $settled_currency ) {
			/* translators: 1) Stripe numeric amount, e.g. '1500'. */
			$settled_display = sprintf( __( 'unknown currency; Stripe amount: %1$d', 'woocommerce-gateway-stripe' ), $settled_amount );
		} else {
			$settled_display = strtoupper( $settled_currency ) . ' ' . WC_Stripe_Helper::get_woocommerce_amount_from_stripe_amount( $settled_amount, $settled_currency );
		}

		WC_Stripe_Logger::error( sprintf( 'Order %1$d held for review: Stripe settled %2$s but the order total is %3$s. PaymentIntent: %4$s.', $order->get_id(), $settled_display, $order_display, $intent_id ) );

		$reference = '';
		if ( '' !== $intent_id ) {
			$reference = ' ' . sprintf(
				/* translators: 1) opening anchor tag linking to the Stripe dashboard, 2) Stripe PaymentIntent ID, 3) closing anchor tag */
				__( 'PaymentIntent: %1$s%2$s%3$s.', 'woocommerce-gateway-stripe' ),
				'<a href="' . esc_url( WC_Stripe_Helper::get_transaction_url_for_id( $intent_id, empty( $intent->livemode ) ) ) . '" target="_blank" rel="noopener noreferrer">',
				esc_html( $intent_id ),
				'</a>'
			);
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1) settled amount and currency 2) expected order total and currency */
				__( 'Stripe payment was not marked complete: the settled amount (%1$s) does not match the order total (%2$s). The order was placed on hold for manual review.', 'woocommerce-gateway-stripe' ),
				$settled_display,
				$order_display
			) . $reference
		);

		if ( ! $order->has_status( OrderStatus::ON_HOLD ) ) {
			$order->update_status( OrderStatus::ON_HOLD );
		}
	}

	/**
	 * Checks if the order is using a Stripe payment method.
	 *
	 * @since 10.0.0
	 *
	 * @param $order WC_Order The order to check.
	 * @return bool
	 */
	public function is_stripe_gateway_order( WC_Order $order ): bool {
		return WC_Stripe_UPE_Payment_Gateway::ID === substr( (string) $order->get_payment_method(), 0, 6 );
	}

	/**
	 * Validates that the order meets the minimum order amount
	 * set by Stripe.
	 *
	 * @since 10.0.0
	 * @param WC_Order $order
	 */
	public function validate_minimum_order_amount( WC_Order $order ): void {
		if ( $order->get_total() * 100 < WC_Stripe_Helper::get_minimum_amount() ) {
			/* translators: 1) amount (including currency symbol) */
			throw new WC_Stripe_Exception( 'Did not meet minimum amount', sprintf( __( 'Sorry, the minimum allowed order total is %1$s to use this payment method.', 'woocommerce-gateway-stripe' ), wc_price( WC_Stripe_Helper::get_minimum_amount() / 100 ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}
	}

	/**
	 * Locks an order for payment intent processing for 5 minutes.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order $order  The order that is being paid.
	 * @return bool            A flag that indicates whether the order is already locked.
	 */
	public function lock_order_payment( WC_Order $order ): bool {
		if ( $this->is_order_payment_locked( $order ) ) {
			// If the order is already locked, return true.
			return true;
		}

		// Another request may reclaim the row from the second its TTL runs out, and the holder still
		// counts the expiry second itself as locked. Ending one second early, measured before
		// acquiring, keeps the two from overlapping.
		$expiry = time() + self::PAYMENT_LOCK_TTL - 1;

		// Two requests can both pass the check above. Only one of them can insert the option row.
		$owner = WC_Stripe_Option_Lock::acquire( self::PAYMENT_LOCK_OPTION_PREFIX . $order->get_id(), self::PAYMENT_LOCK_TTL );
		if ( null === $owner ) {
			return true;
		}

		self::$payment_lock_owners[ $order->get_id() ] = [
			'owner'  => $owner,
			'expiry' => $expiry,
		];

		return false;
	}

	/**
	 * Unlocks an order for processing by payment intents.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order $order The order that is being unlocked.
	 */
	public function unlock_order_payment( WC_Order $order ): void {
		// Without an owner token from this request there is no row to release, so a request that
		// never got the lock can't free the row for a third one. Owners are tracked per request,
		// not per call, so a nested caller in the holding request would still release it. An
		// abandoned lock expires after its TTL. Released before the meta save below, so a failing
		// save can't keep the row.
		$order_id = $order->get_id();
		if ( isset( self::$payment_lock_owners[ $order_id ] ) ) {
			WC_Stripe_Option_Lock::release( self::PAYMENT_LOCK_OPTION_PREFIX . $order_id, self::$payment_lock_owners[ $order_id ]['owner'] );
			unset( self::$payment_lock_owners[ $order_id ] );
		}

		// Clears a lock left by an older plugin version, which only wrote the meta. Any caller
		// clears it, whether it held that lock or not.
		$order->delete_meta_data( self::META_STRIPE_LOCK_PAYMENT );
		$order->save_meta_data();
	}

	/**
	 * Restarts the time limit of the payment lock this request holds.
	 *
	 * Call this before each charge and before saving its result, as the steps between them can outlast the lock.
	 *
	 * @since x.x.x
	 *
	 * @param WC_Order $order The order that is being paid.
	 * @return int|null The new expiry timestamp, or null when this request no longer holds the lock.
	 */
	public function renew_order_payment_lock( WC_Order $order ): ?int {
		$order_id = $order->get_id();
		$owner    = self::$payment_lock_owners[ $order_id ]['owner'] ?? null;
		if ( null === $owner ) {
			return null;
		}

		// One second early, like in lock_order_payment().
		$expiry    = time() + self::PAYMENT_LOCK_TTL - 1;
		$new_owner = WC_Stripe_Option_Lock::refresh( self::PAYMENT_LOCK_OPTION_PREFIX . $order_id, $owner );
		if ( null === $new_owner ) {
			return null;
		}

		self::$payment_lock_owners[ $order_id ] = [
			'owner'  => $new_owner,
			'expiry' => $expiry,
		];

		return $expiry;
	}

	/**
	 * Whether another process took over the payment lock. Renews the lock when it is still held.
	 *
	 * @since x.x.x
	 *
	 * @param WC_Order $order The order that is being paid.
	 * @return bool
	 */
	public function has_lost_order_payment_lock( WC_Order $order ): bool {
		return isset( self::$payment_lock_owners[ $order->get_id() ] ) && null === $this->renew_order_payment_lock( $order );
	}

	/**
	 * Reads the order from storage, past the copies this request has cached.
	 *
	 * @since 11.3.0
	 * @internal Not part of the public API; it can change without notice.
	 *
	 * @param WC_Order $order The order to read again.
	 * @return WC_Order|null The stored order, or null when it no longer exists.
	 */
	public function get_uncached_order( WC_Order $order ): ?WC_Order {
		clean_post_cache( $order->get_id() );
		// This runs while settling payments, so a change in WooCommerce's internals must not stop the order from being read.
		try {
			if ( class_exists( \Automattic\WooCommerce\Caches\OrderCache::class ) ) {
				wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order->get_id() );
			}
			// With HPOS data caching on, the raw order row has its own cache. The method is internal to WooCommerce, so it's only called when present.
			$data_store_class = 'Automattic\\WooCommerce\\Internal\\DataStores\\Orders\\OrdersTableDataStore';
			$data_store       = class_exists( $data_store_class ) ? wc_get_container()->get( $data_store_class ) : null;
			if ( is_object( $data_store ) && is_callable( [ $data_store, 'clear_cached_data' ] ) ) {
				$data_store->clear_cached_data( [ $order->get_id() ] );
			}
		} catch ( Throwable $e ) {
			WC_Stripe_Logger::warning( 'Unable to clear the order caches before reading the order again.', [ 'order_id' => $order->get_id() ] );
		}
		$stored_order = wc_get_order( $order->get_id() );

		return $stored_order instanceof WC_Order ? $stored_order : null;
	}

	/**
	 * Retrieves the existing lock for an order.
	 *
	 * Only sees locks held by this request, or written by an older plugin version. Locks held by
	 * other requests are refused when acquiring.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order $order The order to retrieve the lock for
	 * @return int|string The lock expiry timestamp, or an empty string when there is no lock.
	 */
	public function get_order_existing_payment_lock( WC_Order $order ) {
		// Requests still running an older plugin version during a deploy lock with the meta only.
		$order->read_meta_data( true );
		$legacy_expiry = (int) $order->get_meta( self::META_STRIPE_LOCK_PAYMENT, true );

		$own_expiry = self::$payment_lock_owners[ $order->get_id() ]['expiry'] ?? 0;

		$expiry = max( $legacy_expiry, $own_expiry );

		return $expiry > 0 ? $expiry : '';
	}

	/**
	 * Locks an order for refund processing for 5 minutes.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order $order  The order that is being refunded.
	 * @return bool            A flag that indicates whether the order is already locked.
	 */
	public function lock_order_refund( WC_Order $order ): bool {
		if ( $this->is_order_refund_locked( $order ) ) {
			// If the order is already locked, return true.
			return true;
		}

		$new_lock = time() + 5 * MINUTE_IN_SECONDS;

		$order->update_meta_data( self::META_STRIPE_LOCK_REFUND, $new_lock );
		$order->save_meta_data();

		return false;
	}

	/**
	 * Retrieves the existing refund lock for an order.
	 *
	 * @since 10.0.0
	 *
	 * @param $order WC_Order The order to retrieve the lock for
	 * @return mixed
	 */
	public function get_order_existing_refund_lock( WC_Order $order ) {
		$order->read_meta_data( true );
		return $order->get_meta( self::META_STRIPE_LOCK_REFUND, true );
	}

	/**
	 * Unlocks an order for processing refund.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order $order The order that is being unlocked.
	 */
	public function unlock_order_refund( WC_Order $order ): void {
		$order->delete_meta_data( self::META_STRIPE_LOCK_REFUND );
		$order->save_meta_data();
	}

	/**
	 * Checks if an order is locked for payment processing.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order $order The order to check the lock for
	 * @return bool
	 */
	protected function is_order_payment_locked( WC_Order $order ): bool {
		$existing_lock = $this->get_order_existing_payment_lock( $order );
		if ( $existing_lock ) {
			$expiration = (int) $existing_lock;

			// If the lock is still active, return true.
			if ( time() <= $expiration ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Checks if an order is locked for refund.
	 *
	 * @since 10.0.0
	 *
	 * @param WC_Order $order The order to check the lock for
	 * @return bool
	 */
	protected function is_order_refund_locked( WC_Order $order ): bool {
		$existing_lock = $this->get_order_existing_refund_lock( $order );
		if ( $existing_lock ) {
			$expiration = (int) $existing_lock;

			// If the lock is still active, return true.
			if ( time() <= $expiration ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Helper function to get order meta data. The goal of the function is to reduce boilerplate in the helper due to `null` checks everywhere.
	 *
	 * @param WC_Order|null $order The order to get meta for.
	 * @param string $key The meta key to get.
	 * @return false|string|null
	 */
	protected function get_order_meta( ?WC_Order $order, string $key ) {
		if ( null === $order ) {
			return false;
		}

		return $order->get_meta( $key, true );
	}

	/**
	 * Helper function to update order meta data. The goal of the function is to reduce boilerplate in the helper due to `null` checks everywhere.
	 *
	 * @param WC_Order|null $order The order to update meta for.
	 * @param string $key The meta key to update.
	 * @param mixed $value The meta value to set.
	 * @return false|void
	 */
	protected function update_order_meta( ?WC_Order $order, string $key, $value ) {
		if ( null === $order ) {
			return false;
		}

		$order->update_meta_data( $key, $value );
	}

	/**
	 * Helper function to delete an order meta data. The goal of the function is to reduce boilerplate in the helper due to `null` checks everywhere.
	 *
	 * @param WC_Order|null $order The order to delete meta for.
	 * @param string $key The meta key to delete.
	 * @return false|void
	 */
	protected function delete_order_meta( ?WC_Order $order, string $key ) {
		if ( null === $order ) {
			return false;
		}

		$order->delete_meta_data( $key );
	}

	/**
	 * Helper function to get an array of order meta data that is intended to accumulate over time. The goal of the function is
	 * to reduce boilerplate in the helper due to `null` checks everywhere.
	 *
	 * @since 11.3.0
	 *
	 * @param WC_Order|null $order The order to get meta for.
	 * @param string        $key   The meta key to get.
	 * @return array An array of values. The array will be empty when the meta key is not set, or the value was filtered to be a non-array.
	 */
	protected function get_order_meta_multi( ?WC_Order $order, string $key ): array {
		if ( null === $order ) {
			return [];
		}

		$items = $order->get_meta( $key, false );
		if ( ! is_array( $items ) || [] === $items ) {
			return [];
		}

		// phpcs:ignore Generic.Commenting.DocComment.MissingShort
		/** @var WC_Meta_Data[] $item_meta_values */
		$item_meta_values = array_filter(
			$items,
			function ( $item ) {
				return $item instanceof WC_Meta_Data;
			}
		);

		// phpcs:ignore Generic.Commenting.DocComment.MissingShort
		/** @var mixed[] $item_values */
		$item_values = array_map(
			function ( $item_meta_value ) {
				// @phpstan-ignore property.notFound (Order meta items have a value property)
				return $item_meta_value->value;
			},
			$item_meta_values
		);

		return array_values( $item_values );
	}

	/**
	 * Helper function to add an item to an array of order meta data that is intended to accumulate over time. The goal of the function is
	 * to reduce boilerplate in the helper due to `null` checks everywhere.
	 *
	 * @since 11.3.0
	 *
	 * @param WC_Order|null $order The order to add meta for.
	 * @param string        $key   The meta key to add a value to.
	 * @param mixed         $value The meta value to add.
	 * @return void
	 */
	protected function add_order_meta_multi( ?WC_Order $order, string $key, $value ): void {
		if ( null === $order ) {
			return;
		}

		$order->add_meta_data( $key, $value, false );
	}
}
