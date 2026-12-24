<?php
/**
 * Reconciles pending Stripe orders against the current Stripe account.
 *
 * @package WooCommerce\Stripe
 */

use Automattic\WooCommerce\Enums\OrderStatus;

defined( 'ABSPATH' ) || exit;

/**
 * Checks pending Stripe orders against Stripe when their webhooks don't settle them, and settles them.
 *
 * @since 11.3.0
 * @internal Not part of the public API; it can change without notice.
 */
class WC_Stripe_Order_Reconciliation {
	public const ORDER_HOOK   = 'wc_stripe_reconcile_order_payment';
	public const GROUP        = 'woocommerce-gateway-stripe';
	public const STARTED_META = '_stripe_reconciliation_started';
	public const DELAYED_META = '_stripe_reconciliation_delayed';

	/**
	 * This is a fallback for missed webhooks, so it waits until a normal delivery, and Stripe's first
	 * retries, would have settled the order. Orders known to use a method that confirms days later start
	 * at DELAYED_CHECK_INTERVAL instead; Adaptive Pricing orders don't store their type, so they always
	 * get this first check, which also tells which window applies.
	 */
	public const FIRST_CHECK_DELAY = 30 * MINUTE_IN_SECONDS;

	/**
	 * Methods that confirm while the customer is at checkout (cards, wallets, redirects, BNPL) can't
	 * succeed after their authorization window, the longest being Affirm's 12 hours, or after an
	 * Adaptive Pricing Checkout Session expires (24 hours by default).
	 */
	public const IMMEDIATE_CHECK_INTERVAL = 6 * HOUR_IN_SECONDS;
	public const IMMEDIATE_MAX_AGE        = DAY_IN_SECONDS;

	/**
	 * Bank debits confirm in 3 to 7 business days, plus up to 10 days of microdeposit verification
	 * for ACH and ACSS. Vouchers confirm up to about 15 days after checkout (OXXO's default 5-day
	 * expiry plus Stripe's 10-day confirmation window).
	 */
	public const DELAYED_CHECK_INTERVAL = DAY_IN_SECONDS;
	public const DELAYED_MAX_AGE        = 21 * DAY_IN_SECONDS;

	/**
	 * The order needs no further checks: it was settled, put on hold, Stripe says it can't be paid, or
	 * settling a verified payment failed and needs the merchant.
	 */
	private const RESULT_DONE = 'done';

	/**
	 * Stripe may still complete the payment, or the check could not run, so a later check is worthwhile.
	 */
	private const RESULT_RETRY = 'retry';

	/**
	 * Reasons a check stops for good: the Checkout Session or the PaymentIntent can't be paid, Stripe has no
	 * such object for the current account and mode, or the charge can't settle the order.
	 */
	private const STOP_SESSION = 'session';
	private const STOP_INTENT  = 'intent';
	private const STOP_MISSING = 'missing';
	private const STOP_CHARGE  = 'charge';

	/**
	 * States of a Checkout Session or PaymentIntent: it holds the customer's money, it may still be paid,
	 * or it never will be.
	 */
	private const STATE_PAID    = 'paid';
	private const STATE_PENDING = 'pending';
	private const STATE_FINAL   = 'final';

	/**
	 * Gateway used to settle charge responses.
	 *
	 * @var WC_Stripe_Payment_Gateway
	 */
	private $gateway;

	/**
	 * Existing webhook settlement routines.
	 *
	 * @var WC_Stripe_Webhook_Handler
	 */
	private $webhook_handler;

	public function __construct( WC_Stripe_Payment_Gateway $gateway, WC_Stripe_Webhook_Handler $webhook_handler ) {
		$this->gateway         = $gateway;
		$this->webhook_handler = $webhook_handler;
	}

	/**
	 * Remove all pending checks, when the plugin is deactivated.
	 *
	 * @since 11.3.0
	 */
	public static function unschedule(): void {
		if ( ! did_action( 'action_scheduler_init' ) || ! function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}

		as_unschedule_all_actions( self::ORDER_HOOK, null, self::GROUP ); // @phpstan-ignore argument.type (null removes matching jobs regardless of their arguments)
	}

	/**
	 * Register the check callback, and the hooks that schedule checks after payment processing.
	 *
	 * @since 11.3.0
	 */
	public function register_hooks(): void {
		add_action( self::ORDER_HOOK, [ $this, 'reconcile_order_payment' ], 10, 2 );

		// Classic checkout and classic pay-for-order.
		add_filter( 'woocommerce_payment_successful_result', [ $this, 'schedule_after_classic_payment' ], 10, 2 );

		// Blocks checkout, Blocks pay-for-order and express checkout.
		// - WooCommerce calls the gateway at priority 999.
		// - The plugin's own handlers run up to 10000.
		// By 10001, the plugin's own handlers have run and the result is final.
		add_action( 'woocommerce_rest_checkout_process_payment_with_context', [ $this, 'schedule_after_store_api_payment' ], 10001, 2 );

		// Off-session renewals that Stripe charges later, after a pre-debit notification. Other renewals
		// settle during the renewal request, or fail and are paid through pay-for-order.
		add_action( 'wc_gateway_stripe_process_payment_subscription_charge_attempt_delayed', [ $this, 'schedule_after_delayed_renewal_charge' ], 10, 2 );
	}

	/**
	 * Schedule a check after a successful classic payment, if the order is still waiting for Stripe.
	 *
	 * @since 11.3.0
	 * @param mixed $result   Result of the gateway's process_payment().
	 * @param mixed $order_id Order that was paid for.
	 * @return mixed The result, unchanged.
	 */
	public function schedule_after_classic_payment( $result, $order_id ) {
		if ( is_array( $result ) && 'success' === ( $result['result'] ?? '' ) ) {
			$this->schedule_order_check_safely( $order_id );
		}

		return $result;
	}

	/**
	 * Schedule a check after a successful Store API payment, if the order is still waiting for Stripe.
	 *
	 * @since 11.3.0
	 * @param mixed $context Payment context, holding the order.
	 * @param mixed $result  Payment result.
	 */
	public function schedule_after_store_api_payment( $context, $result ): void {
		// Both objects expose their fields through __get() only, so isset() and ?? can't be used on them.
		if ( ! $context instanceof \Automattic\WooCommerce\StoreApi\Payments\PaymentContext
			|| ! $result instanceof \Automattic\WooCommerce\StoreApi\Payments\PaymentResult
			|| 'success' !== $result->status // @phpstan-ignore property.protected (readable through PaymentResult::__get())
		) {
			return;
		}

		$this->schedule_order_check_safely( $context->order ); // @phpstan-ignore property.protected (readable through PaymentContext::__get())
	}

	/**
	 * Schedule a check for a renewal that Stripe charges at a later date.
	 *
	 * The order stays pending until Stripe attempts the charge at `completes_at`, so the checks start then.
	 *
	 * @since 11.3.0
	 * @param mixed $response      PaymentIntent returned for the renewal.
	 * @param mixed $renewal_order Renewal order.
	 */
	public function schedule_after_delayed_renewal_charge( $response, $renewal_order ): void {
		$completes_at = is_object( $response ) ? ( $response->processing->card->customer_notification->completes_at ?? 0 ) : 0;
		$charge_at    = max( time(), is_numeric( $completes_at ) ? (int) $completes_at : 0 );

		try {
			$this->schedule_checks( $renewal_order, $charge_at, $charge_at + self::FIRST_CHECK_DELAY );
		} catch ( Throwable $exception ) {
			WC_Stripe_Logger::error(
				'Could not schedule a Stripe payment status check for a delayed renewal: ' . $this->get_loggable_message( $exception ),
				[ 'order_id' => $renewal_order instanceof WC_Order ? $renewal_order->get_id() : 0 ]
			);
		}
	}

	/**
	 * Schedule a delayed status check for an order whose payment was handed over to Stripe.
	 *
	 * Called once payment processing has returned. Orders that were settled during the request, for
	 * example card payments confirmed on the spot, are no longer eligible and get no check.
	 * A new payment attempt on the same order starts the checks over, possibly with another method.
	 *
	 * @since 11.3.0
	 * @param mixed $order Order or order ID.
	 */
	public function schedule_order_check( $order ): void {
		$this->schedule_checks( $order, time(), null );
	}

	/**
	 * Start the checks of an order's payment attempt.
	 *
	 * @param mixed    $order          Order or order ID.
	 * @param int      $started_at     When the payment attempt's window starts.
	 * @param int|null $first_check_at When to check first, or null to pick it from the payment method type.
	 */
	private function schedule_checks( $order, int $started_at, ?int $first_check_at ): void {
		if ( ! WC_Stripe_Feature_Flags::is_order_reconciliation_enabled() || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		$order = $this->resolve_order( $order );
		if ( ! $order || ! $this->is_waiting_for_stripe( $order ) ) {
			return;
		}
		if ( ! $this->allows_settlement_while_pending( $order ) ) {
			$this->log_settlement_not_allowed( 'No payment status check was scheduled for the order.', [ 'order_id' => $order->get_id() ] );
			return;
		}

		$order->update_meta_data( self::STARTED_META, (string) $started_at );
		$order->delete_meta_data( self::DELAYED_META );
		$order->save_meta_data();

		if ( null === $first_check_at ) {
			$first_check_at = $started_at + ( $this->is_delayed_payment( $order ) ? self::DELAYED_CHECK_INTERVAL : self::FIRST_CHECK_DELAY );
		}

		// The new attempt's timing replaces a check queued for an earlier one, which may be days out.
		$args = [ 'order_id' => $order->get_id() ];
		as_unschedule_all_actions( self::ORDER_HOOK, $args, self::GROUP );
		as_schedule_single_action( $first_check_at, self::ORDER_HOOK, $args, self::GROUP );
	}

	/**
	 * Whether a check with these arguments is already queued or running.
	 *
	 * Used instead of Action Scheduler's `unique` flag: before Action Scheduler 4.0.0, `unique` ignored
	 * the arguments and allowed one pending action per hook and group, so stores on older releases
	 * would only ever have one order checked at a time.
	 *
	 * @param array $args Arguments of the check.
	 * @return bool
	 */
	private function has_pending_check( array $args ): bool {
		return function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( self::ORDER_HOOK, $args, self::GROUP );
	}

	/**
	 * Schedule a check from a checkout hook, without letting a failure reach the customer.
	 *
	 * These hooks run while the customer waits for the checkout response, and the Store API turns any
	 * exception thrown there into a checkout error. The payment has already been processed, so a
	 * missing safety-net check must never cost the order.
	 *
	 * @param mixed $order Order or order ID.
	 */
	private function schedule_order_check_safely( $order ): void {
		try {
			$this->schedule_order_check( $order );
		} catch ( Throwable $exception ) {
			WC_Stripe_Logger::error(
				'Could not schedule a Stripe payment status check: ' . $this->get_loggable_message( $exception ),
				[ 'order_id' => $order instanceof WC_Order ? $order->get_id() : ( is_scalar( $order ) ? absint( $order ) : 0 ) ]
			);
		}
	}

	/**
	 * Queue an immediate, one-off status check requested by the merchant.
	 *
	 * The extra argument keeps it apart from the scheduled check of the same order, so a pending
	 * scheduled check doesn't block it. Only another queued manual check does.
	 *
	 * @since 11.3.0
	 * @param mixed $order Order or order ID.
	 */
	public function enqueue_order( $order ): bool {
		if ( ! WC_Stripe_Feature_Flags::is_order_reconciliation_enabled() || ! function_exists( 'as_enqueue_async_action' ) ) {
			return false;
		}

		$order = $this->resolve_order( $order );
		if ( ! $order || ! $this->is_eligible_order( $order ) ) {
			return false;
		}

		$args = [
			'order_id' => $order->get_id(),
			'manual'   => true,
		];
		if ( $this->has_pending_check( $args ) ) {
			return false;
		}

		return (bool) as_enqueue_async_action( self::ORDER_HOOK, $args, self::GROUP );
	}

	/**
	 * Process an Action Scheduler job, or a manual check of one order from the order screen.
	 *
	 * Scheduled checks reschedule themselves while Stripe may still complete the payment, until the
	 * payment method's window has passed. Manual checks run once and leave any scheduled check in place.
	 *
	 * @since 11.3.0
	 * @param mixed $order_id
	 * @param mixed $is_manual
	 */
	public function reconcile_order_payment( $order_id = 0, $is_manual = false ): void {
		// The callback stays registered while the feature is off: Action Scheduler marks actions
		// without a callback as failed, so checks queued before it was turned off end here instead.
		if ( ! WC_Stripe_Feature_Flags::is_order_reconciliation_enabled() ) {
			return;
		}

		$order = $this->resolve_order( $order_id );
		if ( ! $order || ! $this->is_waiting_for_stripe( $order ) ) {
			return;
		}
		if ( ! $this->allows_settlement_while_pending( $order ) ) {
			$this->log_settlement_not_allowed( 'The payment status check ended without asking Stripe.', [ 'order_id' => $order->get_id() ] );
			return;
		}
		$order_id = $order->get_id();

		$outcome = $this->check_order_payment( $order );
		if ( true === $is_manual ) {
			if ( self::RESULT_RETRY === $outcome['result'] ) {
				$this->add_manual_retry_note( $order, $outcome['stripe_status'] );
			} elseif ( '' !== $outcome['stop'] ) {
				$this->add_manual_stop_note( $order, $outcome['stop'] );
			}
			return;
		}
		if ( self::RESULT_RETRY !== $outcome['result'] ) {
			return;
		}

		$stripe_reported_status = '' !== $outcome['stripe_status'];
		$next_check             = $this->get_next_check_time( $order, $stripe_reported_status );
		if ( null === $next_check ) {
			WC_Stripe_Logger::warning(
				$stripe_reported_status
					? 'Gave up on reconciling a pending Stripe order: Stripe did not confirm the payment within its payment method\'s confirmation window.'
					: 'Gave up on reconciling a pending Stripe order: Stripe could not be reached for the longest payment window.',
				[
					'order_id'      => $order_id,
					'started'       => $this->get_checks_started_at( $order ),
					'delayed'       => $this->is_delayed_payment( $order ),
					'stripe_status' => $outcome['stripe_status'],
				]
			);
			return;
		}

		// No has_pending_check() here: this action is still running, so it would count as the pending check.
		as_schedule_single_action( $next_check, self::ORDER_HOOK, [ 'order_id' => $order_id ], self::GROUP );
	}

	/**
	 * Check the order against Stripe and settle it when Stripe has a verified payment for it.
	 *
	 * Holds the order payment lock for the whole check, so it never runs alongside a webhook
	 * or the order-received redirect settling the same order.
	 *
	 * @param WC_Order $order Eligible order to check.
	 * @return array The outcome, see outcome().
	 */
	private function check_order_payment( WC_Order $order ): array {
		$order_id     = $order->get_id();
		$order_helper = WC_Stripe_Order_Helper::get_instance();

		// Whoever holds the lock is settling or about to; a later check sees the outcome.
		if ( $order_helper->lock_order_payment( $order ) ) {
			return $this->retry( 'Another request is processing the payment.', $order_id, '' );
		}

		try {
			$session_id       = $this->get_checkout_session_id( $order );
			$stored_intent_id = $this->get_intent_id( $order );
			$intent_id        = $stored_intent_id;
			$session          = null;
			$intent           = null;
			$session_missing  = false;

			if ( $session_id ) {
				// One request for everything settling needs: the session, its PaymentIntent and the charge.
				$session = $this->request_stripe_object(
					add_query_arg(
						[
							'expand' => [
								'payment_intent.payment_method',
								'payment_intent.latest_charge',
							],
						],
						'checkout/sessions/' . rawurlencode( $session_id )
					)
				);
				if ( '' !== $stored_intent_id && 'resource_missing' === ( $session->error->code ?? '' ) ) {
					WC_Stripe_Logger::debug(
						'Reconciliation found no Checkout Session for the current account and mode, and checks the PaymentIntent of a later payment attempt instead.',
						[
							'order_id'   => $order_id,
							'session_id' => $session_id,
							'intent_id'  => $stored_intent_id,
						]
					);
					$session         = null;
					$session_missing = true;
				} elseif ( ! is_object( $session ) || isset( $session->error ) ) {
					return $this->get_request_error_result( $session, $order_id, $session_id );
				}
			}

			if ( $session ) {
				$session_intent = null;
				if ( is_object( $session->payment_intent ?? null ) ) {
					$session_intent = $session->payment_intent;

					// The session request expanded the session to avoid round trips,
					// but settlement uses the webhook handler and it expects an ID.
					$session->payment_intent = $session_intent->id ?? '';
				}
				$session_intent_id = $this->normalize_stripe_id( $session->payment_intent ?? null );

				// Only payments without a Checkout Session store their own PaymentIntent ID, so a different one
				// comes from another payment attempt on the same order, for example through pay-for-order.
				$has_other_intent = '' !== $stored_intent_id && $stored_intent_id !== $session_intent_id;

				$session_state = $this->get_checkout_session_state( $session, $session_id );
				if ( self::STATE_PENDING === $session_state ) {
					// A session that can still be paid is followed, unless a later payment attempt was verifiably paid.
					$other_intent = $has_other_intent ? $this->get_settleable_payment_intent( $stored_intent_id ) : null;
					if ( null === $other_intent ) {
						$session_status = (string) ( $session->status ?? '' );
						return $this->retry( 'The Checkout Session is not paid yet (status: ' . $session_status . ').', $order_id, $session_id, $session_status );
					}

					WC_Stripe_Logger::warning(
						'Reconciliation settles an order through the PaymentIntent of a later payment attempt, but its Checkout Session is still open. Check that the customer does not pay twice.',
						[
							'order_id'   => $order_id,
							'session_id' => $session_id,
							'intent_id'  => $stored_intent_id,
						]
					);
					$session = null;
					$intent  = $other_intent;
				} elseif ( self::STATE_FINAL === $session_state ) {
					if ( ! $has_other_intent ) {
						return $this->stop( 'The Checkout Session can no longer be paid.', $order_id, $session_id, self::STOP_SESSION );
					}

					WC_Stripe_Logger::debug(
						'Reconciliation found a Checkout Session that can no longer be paid, and checks the PaymentIntent of a later payment attempt instead.',
						[
							'order_id'   => $order_id,
							'session_id' => $session_id,
							'intent_id'  => $stored_intent_id,
						]
					);
					$session = null;
				} else {
					if ( $has_other_intent ) {
						// Both may have been paid. Settling follows the session, which holds a verified payment;
						// the other PaymentIntent is left for the merchant to look at.
						WC_Stripe_Logger::warning(
							'Reconciliation settles an order through its Checkout Session, but the order also has another PaymentIntent. Check whether the customer paid twice.',
							[
								'order_id'          => $order_id,
								'session_id'        => $session_id,
								'session_intent_id' => $session_intent_id,
								'other_intent_id'   => $stored_intent_id,
							]
						);
					}
					$intent_id = $session_intent_id;
					$intent    = $session_intent;
				}
			}

			// We process everything through intents. If there is no intent ID, there's nothing to do here.
			if ( '' === $intent_id ) {
				return $this->outcome( self::RESULT_DONE );
			}

			if ( null === $intent ) {
				$intent = $this->request_payment_intent( $intent_id );
				if ( ! is_object( $intent ) || isset( $intent->error ) ) {
					return $this->get_request_error_result( $intent, $order_id, $intent_id );
				}
			}

			// Store a flag against the order for delayed payments.
			$this->maybe_mark_delayed_payment( $order, $intent );

			$intent_state = $this->get_payment_intent_state( $intent, $intent_id );
			if ( self::STATE_FINAL === $intent_state ) {
				return $this->stop( 'The PaymentIntent can no longer be paid.', $order_id, $intent_id, self::STOP_INTENT );
			}
			if ( self::STATE_PENDING === $intent_state ) {
				$intent_status = (string) ( $intent->status ?? '' );
				return $this->retry( 'The PaymentIntent is not paid yet (status: ' . $intent_status . ').', $order_id, $intent_id, $intent_status );
			}

			// The gateway helper can't take an expanded charge, and is only needed when Stripe didn't expand it.
			$charge = is_object( $intent->latest_charge ?? null )
				? $intent->latest_charge
				: $this->gateway->get_latest_charge_from_intent( $intent );
			if ( ! is_object( $charge ) ) {
				return $this->retry( 'The latest charge of the PaymentIntent could not be loaded.', $order_id, $intent_id );
			}
			if ( ! $this->is_valid_charge( $charge, $intent ) ) {
				return $this->stop( 'The latest charge cannot settle the order, for example because it was refunded or disputed.', $order_id, $intent_id, self::STOP_CHARGE );
			}

			$fresh_order = $this->resolve_order( $order_id );
			if ( ! $fresh_order || ! $this->is_waiting_for_stripe( $fresh_order ) ) {
				WC_Stripe_Logger::debug(
					'Reconciliation stopped: the order changed while Stripe was being queried and no longer needs a check.',
					[
						'order_id' => $order_id,
						'status'   => $fresh_order ? $fresh_order->get_status() : 'not found',
					]
				);
				return $this->outcome( self::RESULT_DONE );
			}
			if ( ! $this->allows_settlement_while_pending( $fresh_order ) ) {
				$this->log_settlement_not_allowed(
					'Reconciliation found a verified Stripe payment but left the order pending.',
					[
						'order_id'  => $order_id,
						'intent_id' => $intent_id,
					]
				);
				return $this->outcome( self::RESULT_DONE );
			}

			// A new payment attempt replaced the IDs while Stripe was being queried; check the new ones next time.
			if ( ! $this->stripe_ids_match( $fresh_order, $session_id, $stored_intent_id ) ) {
				return $this->retry( 'The order got a new payment attempt during the check.', $order_id, $intent_id );
			}

			if ( $session_missing ) {
				// Warned only when settling, so a pending intent doesn't repeat it on every check. The session may
				// still have been paid on the other account or mode, which this check can't see.
				WC_Stripe_Logger::warning(
					'Reconciliation settles an order through the PaymentIntent of a later payment attempt, but its Checkout Session no longer exists for the current account and mode. Check that the customer does not pay twice.',
					[
						'order_id'   => $order_id,
						'session_id' => $session_id,
						'intent_id'  => $intent_id,
					]
				);
			}

			// Both settle through the webhook code, which also holds the order when the payment doesn't match it.
			try {
				if ( $session ) {
					$this->webhook_handler->process_checkout_session_payment( $fresh_order, $session, '', $intent, $charge );
				} else {
					$this->webhook_handler->process_reconciled_payment( $fresh_order, $charge );
				}
			} catch ( WC_Stripe_Transaction_Locked_Exception $exception ) {
				// Not a failure: another request may be recording this charge, or an earlier attempt still holds
				// the lock. Holding the order could hide a payment that's being recorded right now.
				return $this->retry( 'Another request holds the lock on the charge.', $order_id, $intent_id );
			} catch ( Throwable $exception ) {
				// Stripe already verified the payment, so retrying would most likely fail the same way (for
				// example a charge recorded on another order) and repeat the notes added before the failure.
				// Not just Exception: settlement runs other plugins' callbacks, for example on payment completion.
				$this->report_settlement_failure( $order_id, $intent_id, $exception );
				return $this->outcome( self::RESULT_DONE );
			}
			$this->report_settlement( $order_id, $intent_id, $charge );
			return $this->outcome( self::RESULT_DONE );
		} catch ( Throwable $exception ) {
			// Not just Exception: an Error escaping to Action Scheduler would fail the action and end the order's checks.
			WC_Stripe_Logger::error(
				'Reconciliation failed for order ' . $order_id . ': ' . $this->get_loggable_message( $exception ),
				[
					'order_id'  => $order_id,
					'exception' => get_class( $exception ),
				]
			);
			return $this->outcome( self::RESULT_RETRY );
		} finally {
			// Unlocking can save the order (HPOS saves after a meta change), so it must not use the copy loaded
			// before settlement: save callbacks would see it pending, and HPOS sync would copy it to the posts table.
			$order_helper->unlock_order_payment( $this->resolve_order( $order_id ) ?? $order );
		}
	}

	/**
	 * Settle an unpaid order from its stored Checkout Session, when a new payment attempt finds it paid.
	 *
	 * Without this, a shopper who pays again before the webhook arrives is turned away, and the order stays
	 * pending until the webhook or a scheduled check settles it. Unlike a scheduled check, this runs in the
	 * shopper's request while the caller holds the order payment lock, and anything short of a verified
	 * payment is left to the webhook rather than retried or put on hold.
	 *
	 * @since x.x.x
	 * @internal Used by the gateway when a new payment attempt finds the order's Checkout Session paid.
	 *
	 * @param WC_Order $order   The order being paid, as read before the lock.
	 * @param object   $session The Checkout Session stored on the order, with its PaymentIntent as an ID.
	 * @return bool True when the order is paid afterwards, including when a webhook paid it first.
	 */
	public function settle_paid_checkout_session( WC_Order $order, object $session ): bool {
		$order_id           = $order->get_id();
		$session_id         = $this->get_checkout_session_id( $order );
		$intent_id          = $this->normalize_stripe_id( $session->payment_intent ?? null );
		$log_context        = [
			'order_id'   => $order_id,
			'session_id' => $session_id,
			'intent_id'  => $intent_id,
		];
		$settlement_started = false;

		try {
			if ( '' === $session_id || self::STATE_PAID !== $this->get_checkout_session_state( $session, $session_id ) ) {
				WC_Stripe_Logger::info( 'Order not settled at checkout: the stored Checkout Session is not a completed payment session.', $log_context );
				return false;
			}

			$intent = $this->request_payment_intent( $intent_id );
			$charge = is_object( $intent ) ? ( $intent->latest_charge ?? null ) : null;
			if (
				! is_object( $intent )
				|| isset( $intent->error )
				|| self::STATE_PAID !== $this->get_payment_intent_state( $intent, $intent_id )
				|| ! is_object( $charge )
				|| ! $this->is_valid_charge( $charge, $intent )
			) {
				WC_Stripe_Logger::info( 'Order not settled at checkout: the payment of its Checkout Session could not be verified.', $log_context );
				return false;
			}

			$fresh_order = $this->resolve_order( $order_id );
			if ( ! $fresh_order ) {
				return false;
			}

			// The webhook settled the order before the caller took the lock.
			if ( $fresh_order->is_paid() ) {
				return true;
			}

			// Unlike a scheduled check, failed orders are accepted too: the webhook settles them, and a failed
			// later attempt does not undo the payment of the earlier session.
			$is_unpaid = $fresh_order->has_status( [ OrderStatus::PENDING, OrderStatus::FAILED ] ) && ! $fresh_order->get_date_paid();
			if ( ! $is_unpaid || $session_id !== $this->get_checkout_session_id( $fresh_order ) ) {
				WC_Stripe_Logger::info( 'Order not settled at checkout: it changed while Stripe was being queried.', $log_context + [ 'status' => $fresh_order->get_status() ] );
				return false;
			}

			/** This filter is documented in includes/class-wc-stripe-webhook-handler.php. */
			$allowed_statuses = apply_filters( 'wc_stripe_allowed_payment_processing_statuses', [ OrderStatus::PENDING, OrderStatus::FAILED ], $fresh_order );
			if ( ! is_array( $allowed_statuses ) || ! $fresh_order->has_status( $allowed_statuses ) ) {
				WC_Stripe_Logger::debug( 'Order not settled at checkout: the wc_stripe_allowed_payment_processing_statuses filter does not allow settling it in its current status.', $log_context + [ 'status' => $fresh_order->get_status() ] );
				return false;
			}

			// Settlement saves a requested card for the order's user, or the logged-in user when the order has
			// none. In the shopper's request that can be someone else paying a guest order, so it is left to the webhook.
			if ( 0 === $fresh_order->get_user_id() && WC_Stripe_Order_Helper::get_instance()->get_should_save_stripe_payment_method( $fresh_order ) ) {
				WC_Stripe_Logger::info( 'Order not settled at checkout: a guest order asks to save the payment method.', $log_context );
				return false;
			}

			$settlement_started = true;
			$this->webhook_handler->process_checkout_session_payment( $fresh_order, $session, '', $intent, $charge );
		} catch ( Throwable $exception ) {
			// Not just exceptions: settlement runs other plugins' payment callbacks. The order is left as it is,
			// and the webhook or a scheduled check settles it later.
			WC_Stripe_Logger::error( 'Settling the paid Checkout Session at checkout failed: ' . $this->get_loggable_message( $exception ), $log_context );

			// A callback that throws after the order was marked paid must not turn the shopper away.
			if ( ! $settlement_started ) {
				return false;
			}
		}

		// An amount mismatch puts the order on hold instead, which must not be shown as a success.
		$settled_order = $this->resolve_order( $order_id );
		$is_settled    = $settled_order && $settled_order->is_paid();

		WC_Stripe_Logger::info(
			$is_settled ? 'Order settled at checkout from its paid Checkout Session.' : 'Order not settled at checkout: settlement did not mark it paid.',
			$log_context + [ 'status' => $settled_order ? $settled_order->get_status() : 'not found' ]
		);

		return $is_settled;
	}

	/**
	 * Decide whether a failed Stripe lookup is worth retrying.
	 *
	 * A missing object, for example from the other mode or a different account, never appears later.
	 * Any other error may be temporary.
	 *
	 * @param object|null $response  Decoded Stripe response, or null when it wasn't an object.
	 * @param int         $order_id  Order being checked, for the log.
	 * @param string      $stripe_id ID of the Stripe object that was requested, for the log.
	 * @return array The outcome, see outcome().
	 */
	private function get_request_error_result( ?object $response, int $order_id, string $stripe_id ): array {
		if ( null !== $response && 'resource_missing' === ( $response->error->code ?? '' ) ) {
			// Stripe's message tells a mode mismatch ("a similar object exists in test mode") apart from a deleted object.
			return $this->stop( 'The Stripe object no longer exists for the current account and mode.', $order_id, $stripe_id, self::STOP_MISSING, (string) ( $response->error->message ?? '' ) );
		}

		return $this->retry( 'Stripe returned an error (' . (string) ( $response->error->code ?? 'no response' ) . ').', $order_id, $stripe_id );
	}

	/**
	 * The outcome of a check.
	 *
	 * @param string $result        One of the RESULT_* constants.
	 * @param string $stripe_status For a retry, the status Stripe reported, if the check got that far.
	 * @param string $stop          When the checks stop for good, one of the STOP_* constants.
	 * @return array{result: string, stripe_status: string, stop: string}
	 */
	private function outcome( string $result, string $stripe_status = '', string $stop = '' ): array {
		return [
			'result'        => $result,
			'stripe_status' => $stripe_status,
			'stop'          => $stop,
		];
	}

	/**
	 * Log why the order wasn't settled yet.
	 *
	 * Debug level: most of these are expected while a payment is still in progress. The message
	 * doesn't promise another check: manual checks never reschedule, and a scheduled one may be the last.
	 *
	 * @param string $reason        Why the order wasn't settled now.
	 * @param int    $order_id      Order being checked.
	 * @param string $stripe_id     ID of the Stripe object involved, if any.
	 * @param string $stripe_status Status Stripe reported for that object, if the check got that far.
	 * @return array A retry outcome, so callers can return it directly.
	 */
	private function retry( string $reason, int $order_id, string $stripe_id, string $stripe_status = '' ): array {
		WC_Stripe_Logger::debug(
			'Reconciliation left the order pending for now: ' . $reason,
			[
				'order_id'  => $order_id,
				'stripe_id' => $stripe_id,
			]
		);

		return $this->outcome( self::RESULT_RETRY, $stripe_status );
	}

	/**
	 * Record that a check, not a webhook, settled the order.
	 *
	 * The note tells the merchant that the webhook didn't do its job, which is the first sign of a
	 * broken webhook setup. Settlement can also stop short, for example when the Checkout Session
	 * amount doesn't match and the order is held for review instead; blaming the webhook then would
	 * point the merchant at the wrong problem. Every settled outcome (paid, authorized, pre-ordered)
	 * records the charge as the order's transaction, so that is what tells them apart.
	 *
	 * Charges that Stripe Radar holds for manual review are the exception: settlement records the charge
	 * but leaves the order pending, expecting the review.opened webhook to put it on hold. That webhook
	 * is missing too, so the check puts the order on hold itself, unless custom code opted out of review
	 * status changes the same way it would for the webhook.
	 *
	 * @param int    $order_id  Order that was settled. Read again, because callbacks during settlement can save
	 *                          their own copy of the order, leaving the one settlement received out of date.
	 * @param string $intent_id PaymentIntent that settled it.
	 * @param object $charge    The PaymentIntent's verified latest charge.
	 */
	private function report_settlement( int $order_id, string $intent_id, object $charge ): void {
		$charge_id       = (string) ( $charge->id ?? '' );
		$order           = $this->resolve_order( $order_id );
		$is_radar_review = $order && $order->has_status( OrderStatus::PENDING ) && $charge_id === $order->get_transaction_id() && 'manual_review' === ( $charge->outcome->type ?? '' );
		if ( $is_radar_review ) {
			$notification = $this->get_review_notification( $charge, $intent_id );

			/** This filter is documented in includes/class-wc-stripe-webhook-handler.php. */
			if ( ! apply_filters( 'wc_stripe_webhook_review_change_order_status', true, $order, $notification ) ) {
				$order->add_order_note( __( 'Stripe Radar is reviewing this payment. The order was left pending, because custom code asked to skip status changes for reviews.', 'woocommerce-gateway-stripe' ) );
				WC_Stripe_Logger::info(
					'Reconciliation left a Radar-reviewed order pending, because wc_stripe_webhook_review_change_order_status returned false.',
					[
						'order_id'  => $order_id,
						'intent_id' => $intent_id,
						'charge_id' => $charge_id,
					]
				);
				return;
			}

			// Settlement already stored the status to restore after the review, so review.closed (or the
			// merchant) can complete the order; putting it on hold here must not replace that status.
			$order->update_status(
				OrderStatus::ON_HOLD,
				__( 'Stripe Radar is reviewing this payment, so the order was placed on hold. Review the payment in your Stripe Dashboard. If webhooks are not reaching this site, update the order manually once the review is closed.', 'woocommerce-gateway-stripe' )
			);
		}

		if ( $order && $order->has_status( OrderStatus::ON_HOLD ) && $charge_id !== $order->get_transaction_id() ) {
			// Settlement refused a payment that doesn't match the order, and held the order instead.
			WC_Stripe_Logger::info(
				'Reconciliation found a Stripe payment that does not match the order; the order is held for review.',
				[
					'order_id'  => $order_id,
					'intent_id' => $intent_id,
					'charge_id' => $charge_id,
				]
			);
			return;
		}

		if ( ! $order || $order->has_status( OrderStatus::PENDING ) || $charge_id !== $order->get_transaction_id() ) {
			WC_Stripe_Logger::warning(
				'Reconciliation found a Stripe payment, but settling it did not record it on the order.',
				[
					'order_id'  => $order_id,
					'intent_id' => $intent_id,
					'charge_id' => $charge_id,
					'status'    => $order ? $order->get_status() : '',
				]
			);
			return;
		}

		$order->add_order_note( __( 'A Stripe payment status check updated this order, because no webhook did. If this happens often, check the webhook status in the Stripe settings.', 'woocommerce-gateway-stripe' ) );
		WC_Stripe_Logger::info(
			'Reconciliation settled a pending Stripe order.',
			[
				'order_id'  => $order_id,
				'intent_id' => $intent_id,
				'status'    => $order->get_status(),
			]
		);
	}

	/**
	 * Record that a verified Stripe payment could not be settled, and end the checks.
	 *
	 * A pending order is put on hold, on scheduled checks too: the checks stop with a paid charge, so the
	 * merchant has to follow up, and a pending order could still be cancelled as unpaid. An order that is
	 * no longer pending was settled before the failure, for example when a payment completion callback
	 * threw, and only gets the log.
	 *
	 * @param int       $order_id  Order being settled. Read again, because settlement may have saved another copy.
	 * @param string    $intent_id PaymentIntent that should have settled it.
	 * @param Throwable $exception What settlement threw.
	 */
	private function report_settlement_failure( int $order_id, string $intent_id, Throwable $exception ): void {
		$order = $this->resolve_order( $order_id );
		WC_Stripe_Logger::error(
			'Reconciliation found a Stripe payment but could not settle the order: ' . $this->get_loggable_message( $exception ),
			[
				'order_id'  => $order_id,
				'intent_id' => $intent_id,
				'exception' => get_class( $exception ),
				'status'    => $order ? $order->get_status() : 'not found',
			]
		);

		if ( $order && $order->has_status( OrderStatus::PENDING ) ) {
			$order->update_status(
				OrderStatus::ON_HOLD,
				sprintf(
					/* translators: %s: Stripe PaymentIntent ID. */
					__( 'Stripe payment status check: Stripe confirmed payment %s, but the order could not be updated with it, so it was placed on hold. Review the payment in your Stripe Dashboard and the Stripe logs, then update the order manually.', 'woocommerce-gateway-stripe' ),
					$intent_id
				)
			);
		}
	}

	/**
	 * An exception's message that is safe to log.
	 *
	 * @param Throwable $exception The exception to log.
	 * @return string
	 */
	private function get_loggable_message( Throwable $exception ): string {
		// The plugin's own exceptions often carry a print_r() of the Stripe object as their message,
		// which includes the customer's billing details. Their localized message is the readable reason.
		if ( $exception instanceof WC_Stripe_Exception ) {
			return $exception->getLocalizedMessage();
		}

		return $exception->getMessage();
	}

	/**
	 * Tell the merchant why a check they requested didn't settle the order.
	 *
	 * Manual checks don't reschedule themselves, so without a note the only trace would be a debug log.
	 * Scheduled checks stay silent to keep order notes short.
	 *
	 * @param WC_Order $order         Order that was checked.
	 * @param string   $stripe_status Status Stripe reported, or an empty string when the check didn't get that far.
	 */
	private function add_manual_retry_note( WC_Order $order, string $stripe_status ): void {
		if ( '' !== $stripe_status ) {
			$order->add_order_note(
				sprintf(
					/* translators: %s: payment status reported by Stripe, for example "processing". */
					__( 'Stripe payment status check: Stripe has not confirmed this payment yet (status: %s). Check again later, or look the payment up in your Stripe Dashboard.', 'woocommerce-gateway-stripe' ),
					$stripe_status
				)
			);
			return;
		}

		$order->add_order_note( __( 'Stripe payment status check: the payment status could not be confirmed right now, because Stripe could not be reached or the order was being updated. Check again later.', 'woocommerce-gateway-stripe' ) );
	}

	/**
	 * Tell the merchant why a check they requested found nothing Stripe will pay for this order.
	 *
	 * The stop itself is only logged, and the order keeps its status, so without a note the merchant
	 * would see their re-check do nothing.
	 *
	 * @param WC_Order $order Order that was checked.
	 * @param string   $stop  Why the checks stopped, one of the STOP_* constants.
	 */
	private function add_manual_stop_note( WC_Order $order, string $stop ): void {
		switch ( $stop ) {
			case self::STOP_SESSION:
				$note = __( 'Stripe payment status check: the Stripe Checkout Session for this order can no longer be paid, for example because it expired. The order was not paid through it; the customer needs to pay again.', 'woocommerce-gateway-stripe' );
				break;
			case self::STOP_INTENT:
				$note = __( 'Stripe payment status check: the Stripe payment for this order was canceled, so it can no longer be paid. The customer needs to pay again.', 'woocommerce-gateway-stripe' );
				break;
			case self::STOP_MISSING:
				$note = __( 'Stripe payment status check: Stripe has no record of this payment for the connected account and mode. Check that the store is connected to the Stripe account and mode (live or test) the order was paid with.', 'woocommerce-gateway-stripe' );
				break;
			default:
				$note = __( 'Stripe payment status check: the Stripe payment for this order was refunded, disputed, or does not cover the full amount, so the order was not updated. Review the payment in your Stripe Dashboard.', 'woocommerce-gateway-stripe' );
		}

		$order->add_order_note( $note );
	}

	/**
	 * End the checks of an order that Stripe will not pay, and log why.
	 *
	 * Logged as a warning because the order stays pending, and the merchant may need to follow up.
	 *
	 * @param string $reason         Why the order can't be settled.
	 * @param int    $order_id       Order being checked.
	 * @param string $stripe_id      ID of the Stripe object that settled the question.
	 * @param string $kind           One of the STOP_* constants, for the merchant's note on manual checks.
	 * @param string $stripe_message Stripe's error message, if the reason came from an API error.
	 * @return array A stop outcome, so callers can return it directly.
	 */
	private function stop( string $reason, int $order_id, string $stripe_id, string $kind, string $stripe_message = '' ): array {
		$context = [
			'order_id'  => $order_id,
			'stripe_id' => $stripe_id,
		];
		if ( '' !== $stripe_message ) {
			$context['stripe_message'] = $stripe_message;
		}

		WC_Stripe_Logger::warning( 'Stopped reconciling a pending Stripe order: ' . $reason, $context );

		return $this->outcome( self::RESULT_DONE, '', $kind );
	}

	/**
	 * Hooks, Action Scheduler and the order list pass orders as objects, or as IDs in integers or strings.
	 *
	 * Order objects are read again from the database too: hooks can pass a copy loaded before the payment
	 * ran, while the gateway saved the session or intent ID and the new status on another copy. The Store
	 * API's payment context is one, and its order would look unpaid and unlinked.
	 *
	 * IDs are validated before calling wc_get_order(), which falls back to the order on the current
	 * admin screen when given false, and returns refunds as well as orders.
	 *
	 * @since 11.3.0
	 * @param mixed $order Order or order ID.
	 * @return WC_Order|null The current order, or null when the reference doesn't point to a saved order.
	 */
	public function resolve_order( $order ): ?WC_Order {
		if ( $order instanceof WC_Order ) {
			$order = $order->get_id();
		}

		// Not absint(): it turns true into 1 and -42 into 42, which would point at an unrelated order.
		$order_id = 0;
		if ( is_int( $order ) ) {
			$order_id = $order;
		} elseif ( is_string( $order ) && ctype_digit( $order ) ) {
			$order_id = (int) $order;
		}
		if ( $order_id <= 0 ) {
			return null;
		}

		// Bypass the request cache: an unlocked request may have cancelled or paid the order meanwhile.
		clean_post_cache( $order_id );
		if ( class_exists( \Automattic\WooCommerce\Caches\OrderCache::class ) ) {
			wc_get_container()->get( \Automattic\WooCommerce\Caches\OrderCache::class )->remove( $order_id );
		}
		$order = wc_get_order( $order_id );
		return $order instanceof WC_Order ? $order : null;
	}

	/**
	 * When to check the order next, based on how long its payment method can take to confirm.
	 *
	 * The payment method's window only ends the checks when the last check got a status from Stripe.
	 * A check that couldn't reach Stripe (an outage, throttled keys, the order lock) says nothing about the
	 * payment, which may well have succeeded, so those keep going up to the longest window, once a day
	 * after the payment method's own window. The last check lands exactly when a window closes, so a
	 * payment confirmed just before the deadline is still picked up.
	 *
	 * @param WC_Order $order                  Order that is still pending after a check.
	 * @param bool     $stripe_reported_status Whether the last check got the payment's status from Stripe.
	 * @return int|null Timestamp of the next check, or null when the window has passed.
	 */
	private function get_next_check_time( WC_Order $order, bool $stripe_reported_status ): ?int {
		$is_delayed      = $this->is_delayed_payment( $order );
		$started_at      = $this->get_checks_started_at( $order );
		$window_deadline = $started_at + ( $is_delayed ? self::DELAYED_MAX_AGE : self::IMMEDIATE_MAX_AGE );
		$deadline        = $stripe_reported_status ? $window_deadline : $started_at + self::DELAYED_MAX_AGE;
		$now             = time();
		if ( $now >= $deadline ) {
			return null;
		}

		$interval = $is_delayed || $now >= $window_deadline ? self::DELAYED_CHECK_INTERVAL : self::IMMEDIATE_CHECK_INTERVAL;
		return min( $now + $interval, $deadline );
	}

	/**
	 * When the checks of the current payment attempt started.
	 *
	 * Falls back to the order creation date for orders whose checks weren't scheduled at checkout,
	 * for example ones created before this feature.
	 *
	 * @param WC_Order $order Order being checked.
	 * @return int Timestamp.
	 */
	private function get_checks_started_at( WC_Order $order ): int {
		$started = absint( $order->get_meta( self::STARTED_META, true ) );
		if ( $started ) {
			return $started;
		}

		$created = $order->get_date_created();
		return $created ? $created->getTimestamp() : time();
	}

	/**
	 * Whether the order is paid with a method that confirms days after checkout.
	 *
	 * Payments the plugin creates a PaymentIntent for store the payment method type on the order. Checkout
	 * Session payments don't, so a check also records what the PaymentIntent reported (see maybe_mark_delayed_payment()).
	 *
	 * @param WC_Order $order Order being checked.
	 * @return bool
	 */
	private function is_delayed_payment( WC_Order $order ): bool {
		return 'yes' === $order->get_meta( self::DELAYED_META, true )
			|| in_array( WC_Stripe_Order_Helper::get_instance()->get_stripe_upe_payment_type( $order ), WC_Stripe_Payment_Methods::DELAYED_NOTIFICATION_PAYMENT_METHODS, true );
	}

	/**
	 * Remember that the PaymentIntent uses a method that confirms days later.
	 *
	 * Stored on the order so a later check that can't reach Stripe still uses the longer window.
	 *
	 * The reconciliation keeps its own flag instead of filling in `_stripe_upe_payment_type` for
	 * Adaptive Pricing orders: the webhook handler, the voucher payment methods and several helpers
	 * read that meta to decide how to process an order, and none of them expect it on Adaptive Pricing
	 * orders. Filling it in from here would change their behaviour for those orders.
	 *
	 * @param WC_Order $order  Order being checked.
	 * @param object   $intent PaymentIntent from Stripe, with its payment method expanded.
	 */
	private function maybe_mark_delayed_payment( WC_Order $order, object $intent ): void {
		$type = is_object( $intent->payment_method ?? null ) ? ( $intent->payment_method->type ?? '' ) : '';
		if ( ! in_array( $type, WC_Stripe_Payment_Methods::DELAYED_NOTIFICATION_PAYMENT_METHODS, true ) || 'yes' === $order->get_meta( self::DELAYED_META, true ) ) {
			return;
		}

		$order->update_meta_data( self::DELAYED_META, 'yes' );
		$order->save_meta_data();
	}

	/**
	 * Whether the order is still waiting for a Stripe payment that can be looked up.
	 *
	 * An order with a paid date was settled once even if its status is still pending, and settling it
	 * again would repeat the payment side effects. An order without a session or intent ID never
	 * reached Stripe, so there is nothing to look up. Subscriptions are WC_Order objects too, but their
	 * payments are taken on renewal orders, so only regular orders are checked.
	 *
	 * @since 11.3.0
	 * @param WC_Order $order Order to check.
	 * @return bool
	 */
	public function is_eligible_order( WC_Order $order ): bool {
		return $this->is_waiting_for_stripe( $order ) && $this->allows_settlement_while_pending( $order );
	}

	/**
	 * Whether the order is a pending, unpaid Stripe order with a session or intent to look up.
	 *
	 * @param WC_Order $order Order to check.
	 * @return bool
	 */
	private function is_waiting_for_stripe( WC_Order $order ): bool {
		return 'shop_order' === $order->get_type()
			&& $order->has_status( OrderStatus::PENDING )
			&& ! $order->get_date_paid()
			&& WC_Stripe_Order_Helper::get_instance()->is_stripe_gateway_order( $order )
			&& ( $this->get_checkout_session_id( $order ) || $this->get_intent_id( $order ) );
	}

	/**
	 * Whether the store lets a payment settle this order while it's pending.
	 *
	 * Webhooks skip orders whose status the filter leaves out, so a check that settled them anyway
	 * would override that choice. Only `pending` is looked for: callbacks also add statuses such as
	 * `on-hold` for vouchers, and those orders still aren't checked.
	 *
	 * Doesn't log, because the order screens call it on every render; see log_settlement_not_allowed().
	 *
	 * @param WC_Order $order A pending Stripe order.
	 * @return bool
	 */
	private function allows_settlement_while_pending( WC_Order $order ): bool {
		/** This filter is documented in includes/class-wc-stripe-webhook-handler.php. */
		$allowed_statuses = apply_filters(
			'wc_stripe_allowed_payment_processing_statuses',
			[ OrderStatus::PENDING, OrderStatus::FAILED ],
			$order
		);

		return is_array( $allowed_statuses ) && in_array( OrderStatus::PENDING, $allowed_statuses, true );
	}

	/**
	 * Log that the status filter kept a check from running or settling, which would otherwise leave no trace.
	 *
	 * @param string $message What the filter prevented.
	 * @param array  $context Log context, with at least the order ID.
	 */
	private function log_settlement_not_allowed( string $message, array $context ): void {
		WC_Stripe_Logger::debug(
			$message . ' The wc_stripe_allowed_payment_processing_statuses filter does not allow settling this order while it is pending.',
			$context
		);
	}

	/**
	 * The Checkout Session ID stored on the order.
	 *
	 * @param WC_Order $order Order to read from.
	 * @return string The trimmed ID, or an empty string when there is none.
	 */
	private function get_checkout_session_id( WC_Order $order ): string {
		return $this->normalize_stripe_id( WC_Stripe_Order_Helper::get_instance()->get_stripe_checkout_session_id( $order ) );
	}

	/**
	 * The PaymentIntent ID stored on the order.
	 *
	 * @param WC_Order $order Order to read from.
	 * @return string The trimmed ID, or an empty string when there is none.
	 */
	private function get_intent_id( WC_Order $order ): string {
		return $this->normalize_stripe_id( WC_Stripe_Order_Helper::get_instance()->get_stripe_intent_id( $order ) );
	}

	/**
	 * Order meta can hold anything, so only non-empty strings count as IDs.
	 *
	 * @param mixed $value Value read from order meta.
	 * @return string
	 */
	private function normalize_stripe_id( $value ): string {
		return is_string( $value ) && '' !== trim( $value ) ? trim( $value ) : '';
	}

	/**
	 * Fetch a Stripe object with the keys of the current mode.
	 *
	 * @param string $endpoint API path, including any query string.
	 * @return object|null The decoded response, which can be a Stripe error object, or null when Stripe
	 *                     couldn't be reached, the keys are throttled after repeated 401s, or the response isn't an object.
	 */
	private function request_stripe_object( string $endpoint ): ?object {
		// retrieve() stops calling Stripe after repeated 401s, so revoked keys don't keep every pending
		// order's checks hitting the API. It returns null while throttled, and a WP_Error when Stripe
		// can't be reached; both mean "try again later", not a Stripe object.
		$response = WC_Stripe_API::retrieve( $endpoint );
		return is_object( $response ) && ! is_wp_error( $response ) ? $response : null;
	}

	/**
	 * Build the review.opened event that the missing Radar webhook would have carried.
	 *
	 * Callbacks of wc_stripe_webhook_review_change_order_status read the review from that event. When Stripe
	 * can't return the review, a minimal one built from the charge keeps those reads from failing.
	 *
	 * @param object $charge    Charge under review.
	 * @param string $intent_id PaymentIntent of the charge.
	 * @return object A Stripe event with the review as its data object.
	 */
	private function get_review_notification( object $charge, string $intent_id ): object {
		$review_id = is_string( $charge->review ?? null ) ? $charge->review : '';
		$review    = null;
		if ( '' !== $review_id ) {
			$review = $this->request_stripe_object( 'reviews/' . rawurlencode( $review_id ) );
		}

		if ( null === $review || isset( $review->error ) ) {
			$review = (object) [
				'id'             => $review_id,
				'object'         => 'review',
				'charge'         => (string) ( $charge->id ?? '' ),
				'payment_intent' => $intent_id,
				'reason'         => '',
				'open'           => true,
			];
		}

		return (object) [
			'type' => 'review.opened',
			'data' => (object) [ 'object' => $review ],
		];
	}

	/**
	 * Fetch a PaymentIntent with everything settling needs: its payment method and its latest charge.
	 *
	 * @param string $intent_id PaymentIntent ID.
	 * @return object|null See request_stripe_object().
	 */
	private function request_payment_intent( string $intent_id ): ?object {
		return $this->request_stripe_object(
			add_query_arg(
				[
					'expand' => [
						'payment_method',
						'latest_charge',
					],
				],
				'payment_intents/' . rawurlencode( $intent_id )
			)
		);
	}

	/**
	 * A PaymentIntent from a later payment attempt that can settle the order while its Checkout Session is still open.
	 *
	 * Only a paid intent with a verified charge counts. Anything else, including errors from Stripe, means
	 * the check keeps following the session, which can still be paid; the intent never ends the checks.
	 *
	 * @param string $intent_id PaymentIntent ID stored on the order.
	 * @return object|null The PaymentIntent, or null when it can't settle the order.
	 */
	private function get_settleable_payment_intent( string $intent_id ): ?object {
		$intent = $this->request_payment_intent( $intent_id );
		if ( ! is_object( $intent ) || isset( $intent->error ) || self::STATE_PAID !== $this->get_payment_intent_state( $intent, $intent_id ) ) {
			return null;
		}

		$charge = $intent->latest_charge ?? null;
		return is_object( $charge ) && $this->is_valid_charge( $charge, $intent ) ? $intent : null;
	}

	/**
	 * Where the order's Checkout Session stands.
	 *
	 * - Paid: this order's completed payment session, naming its PaymentIntent. That alone never settles
	 *   the order: its PaymentIntent and charge are verified as well.
	 * - Final: expired, or not an order's payment session at all, so it never will be paid.
	 * - Pending: open, or complete and still waiting for its PaymentIntent.
	 *
	 * @param object $session    Checkout Session from Stripe.
	 * @param string $session_id Session ID stored on the order.
	 * @return string One of the STATE_* constants.
	 */
	private function get_checkout_session_state( object $session, string $session_id ): string {
		if ( 'checkout.session' !== ( $session->object ?? '' )
			|| ( $session->id ?? '' ) !== $session_id
			|| 'payment' !== ( $session->mode ?? '' )
			|| 'expired' === ( $session->status ?? '' )
		) {
			return self::STATE_FINAL;
		}

		$has_intent = is_string( $session->payment_intent ?? null ) && '' !== $session->payment_intent;
		return 'complete' === ( $session->status ?? '' ) && $has_intent ? self::STATE_PAID : self::STATE_PENDING;
	}

	/**
	 * Where the PaymentIntent stands.
	 *
	 * - Paid: the one requested, and it holds the customer's money: succeeded, or authorized and
	 *   waiting for a manual capture.
	 * - Final: canceled, or not the one requested.
	 * - Pending: it needs an action, a payment method or more time (async payment methods).
	 *
	 * @param object $intent    PaymentIntent from Stripe.
	 * @param string $intent_id ID that was requested.
	 * @return string One of the STATE_* constants.
	 */
	private function get_payment_intent_state( object $intent, string $intent_id ): string {
		if ( 'payment_intent' !== ( $intent->object ?? '' )
			|| ( $intent->id ?? '' ) !== $intent_id
			|| WC_Stripe_Intent_Status::CANCELED === ( $intent->status ?? '' )
		) {
			return self::STATE_FINAL;
		}

		return in_array( $intent->status ?? '', [ WC_Stripe_Intent_Status::SUCCEEDED, WC_Stripe_Intent_Status::REQUIRES_CAPTURE ], true )
			? self::STATE_PAID
			: self::STATE_PENDING;
	}

	/**
	 * Whether the charge proves the intent was paid in full, so it can settle the order.
	 *
	 * Any refund or dispute rules it out: those orders need the merchant, not an automatic paid status.
	 * The charge must belong to the intent and match its amount and currency. A succeeded intent needs a
	 * captured, paid charge for the full amount; an authorized intent needs an uncaptured charge.
	 *
	 * @param object $charge Latest charge of the intent.
	 * @param object $intent PaymentIntent in the paid state.
	 * @return bool
	 */
	private function is_valid_charge( object $charge, object $intent ): bool {
		if ( 'charge' !== ( $charge->object ?? '' ) || empty( $charge->id ) || ! is_string( $charge->id ) ) {
			return false;
		}

		if ( ( $charge->payment_intent ?? '' ) !== ( $intent->id ?? '' )
			|| 'succeeded' !== ( $charge->status ?? '' )
			|| ! empty( $charge->refunded )
			|| ! empty( $charge->amount_refunded )
			|| ! empty( $charge->disputed )
			|| (int) ( $charge->amount ?? -1 ) !== (int) ( $intent->amount ?? -2 )
			|| strtolower( (string) ( $charge->currency ?? '' ) ) !== strtolower( (string) ( $intent->currency ?? '' ) )
		) {
			return false;
		}

		if ( WC_Stripe_Intent_Status::SUCCEEDED === ( $intent->status ?? '' ) ) {
			return true === ( $charge->captured ?? false )
				&& true === ( $charge->paid ?? false )
				&& (int) ( $intent->amount_received ?? -1 ) === (int) ( $intent->amount ?? -2 );
		}

		return WC_Stripe_Intent_Status::REQUIRES_CAPTURE === ( $intent->status ?? '' )
			&& false === ( $charge->captured ?? true );
	}

	/**
	 * Whether the order still carries the session and intent IDs the check started with.
	 *
	 * A new payment attempt during the Stripe lookups replaces them, and the fetched objects would then
	 * belong to the previous attempt.
	 *
	 * @param WC_Order $order            Order re-read after the Stripe lookups.
	 * @param string   $session_id       Session ID read at the start of the check.
	 * @param string   $stored_intent_id Intent ID read at the start of the check.
	 * @return bool
	 */
	private function stripe_ids_match( WC_Order $order, string $session_id, string $stored_intent_id ): bool {
		$current_session_id = $this->get_checkout_session_id( $order );
		$current_intent_id  = $this->get_intent_id( $order );

		return $session_id === $current_session_id && $stored_intent_id === $current_intent_id;
	}
}
